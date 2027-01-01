<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\NhlDiscoveryJob;
use App\Models\NhlGameImportRun;
use App\Models\NhlPregameContextRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Coordinate confirmed per-game maintenance through existing source, fact and import pathways. */
class NhlPregameSourceRepairs
{
    public const AUDIT_VERSION = 2;

    /** Coalesce one confirmed repair per game without importing anything during the HTTP request. */
    public function admitAutomaticRepair(int $gameId, int $sourceId, int $userId, array $finding): NhlGameImportRun
    {
        return app(NhlSatPregameWorkspace::class)->healthCache()->lock('pregame-health-source-repair:'.$gameId, 30)
            ->block(1, function () use ($gameId, $sourceId, $userId, $finding): NhlGameImportRun {
                $active = NhlGameImportRun::where('payload->pregame_repair_game_id', $gameId)
                    ->where(fn ($query) => $query->whereIn('status', ['queued', 'running', 'paused', 'pausing', 'cancelling'])
                        ->orWhereIn('payload->game_repair->status', ['queued', 'checking', 'waiting'])
                        ->orWhere(fn ($waiting) => $waiting->where('status', 'completed')->where('payload->auto_process', true)
                            ->whereNull('payload->processing_started_at')->whereExists(fn ($stages) => $stages->selectRaw('1')
                                ->from('nhl_import_progress')->whereColumn('nhl_import_progress.run_id', 'nhl_game_import_runs.id')
                                ->where('status', 'scheduled'))))->latest('id')->first();
                if ($active !== null) {
                    $this->attachFinding($active->id, $finding);
                    return $active;
                }
                return DB::transaction(function () use ($gameId, $sourceId, $userId, $finding): NhlGameImportRun {
                    $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
                    $run = NhlGameImportRun::create(['action' => 'repair', 'mode' => 'date', 'status' => 'running',
                        'start_date' => $game->game_date, 'end_date' => $game->game_date, 'date_count' => 1,
                        'queued_jobs' => 1, 'created_by' => $userId, 'payload' => ['pregame_repair_game_id' => $gameId,
                            'pregame_health_source_model_id' => $sourceId, 'game_repair' => ['automatic' => true,
                                'status' => 'queued', 'phase' => 'assessment', 'cursor' => 0, 'checks' => [],
                                'requests' => [$finding], 'actions' => [], 'attempted' => [], 'dispatched_at' => now()->toIso8601String()]]]);
                    DB::afterCommit(fn () => \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($run->id, 0));
                    return $run;
                });
            });
    }

    /** Choose the narrowest existing repair only after current source and fact checks are published. */
    public function advanceAutomaticRepair(int $runId, string $generation, ?int $checkCycle = null): bool
    {
        $run = NhlGameImportRun::find($runId);
        $repair = data_get($run?->payload, 'game_repair');
        if ($run?->status !== 'running' || ! ($repair['automatic'] ?? false)
            || ($checkCycle !== null && (int) ($repair['check_cycle'] ?? 0) !== $checkCycle)
            || (string) data_get($run->payload, 'run_control.generation', 'initial') !== $generation
            || ! in_array($repair['status'], ['queued', 'checking', 'waiting'], true)) {
            return false;
        }
        $gameId = (int) $run->payload['pregame_repair_game_id'];
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if (! $game || ! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
            $this->finishAutomaticRepair($runId, $generation, 'attention', 'The completed game is unavailable.');
            return false;
        }
        $pending = $repair['pending_repair'] ?? null;
        if ($pending !== null) {
            $state = $pending['tier'] === 1
                ? app(NhlTierOneHealth::class)->cache()->get('nhl-tier-one-repair:'.$gameId)
                : app(NhlTierTwoFactHealth::class)->repairState($gameId, $pending['dataset']);
            if (($state['id'] ?? null) !== $pending['id'] || in_array($state['status'] ?? null, ['failed', 'cancelled'], true)) {
                $this->finishAutomaticRepair($runId, $generation, 'attention', $state['error'] ?? 'The selected repair failed or its checkpoint is unavailable. Inspect its findings.');
                return false;
            }
            if ($state['status'] === 'running' && isset($state['updated_at'])
                && $state['updated_at'] < now()->subMinutes(15)->toIso8601String()) {
                $this->finishAutomaticRepair($runId, $generation, 'attention', 'The selected repair has not reported completion within its expected run window. Inspect its worker and findings.');
                return false;
            }
            if ($state['status'] !== 'completed') {
                $this->updateAutomaticRepair($runId, $generation, ['status' => 'waiting', 'dispatched_at' => now()->toIso8601String()]);
                return true;
            }
            $this->updateAutomaticRepair($runId, $generation, ['status' => 'queued', 'phase' => 'assessment', 'cursor' => 0,
                'check_cycle' => (int) ($repair['check_cycle'] ?? 0) + 1,
                'checks' => [], 'pending_repair' => null, 'dispatched_at' => now()->toIso8601String()]);
            \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($runId, 0);
            return false;
        }
        if (count($repair['checks']) !== count(NhlTierOneHealth::SOURCES) + count(NhlTierTwoFactHealth::TYPES)) {
            return false;
        }
        $badSources = collect($repair['checks'])->where('tier', 1)->where('passed', false);
        $badFacts = collect($repair['checks'])->where('tier', 2)->where('passed', false);
        $candidate = $badSources->first(fn ($check) =>
            ! in_array($this->automaticAttemptKey($check), $repair['attempted'], true)
            && in_array($check['dataset'], NhlTierOneHealth::REPAIRABLE, true));
        $candidate ??= $badFacts->first(fn ($check) => ($check['repairable'] ?? false)
            && ! in_array($this->automaticAttemptKey($check), $repair['attempted'], true));
        if ($candidate === null) {
            $passed = $badSources->isEmpty() && $badFacts->isEmpty();
            $this->finishAutomaticRepair($runId, $generation, $passed ? 'passed' : 'attention', $passed ? null
                : 'Checks still need attention. Inspect the failed source or fact below; unchanged evidence is not retried indefinitely.');
            return false;
        }
        $season = (string) $game->season_id;
        try {
            if ($candidate['tier'] === 1) {
                $health = app(NhlTierOneHealth::class);
                $assessment = $health->cache()->get($health->key($season, 2));
                $state = $health->repair($season, 2, (string) ($assessment['id'] ?? ''), $gameId, $candidate['dataset']);
            } else {
                $state = app(NhlTierTwoFactHealth::class)->admitRepair($season, 2, $candidate['dataset'], $gameId, $candidate['checked_at']);
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            // A concurrent checker may have replaced the published finding after this round.
            if (in_array($error->getStatusCode(), [409, 422], true) && (int) ($repair['admission_rechecks'] ?? 0) < 2) {
                $this->updateAutomaticRepair($runId, $generation, ['status' => 'queued', 'phase' => 'assessment', 'cursor' => 0,
                    'check_cycle' => (int) ($repair['check_cycle'] ?? 0) + 1, 'checks' => [],
                    'admission_rechecks' => (int) ($repair['admission_rechecks'] ?? 0) + 1,
                    'dispatched_at' => now()->toIso8601String()]);
                \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($runId, 0);
            } else {
                $this->finishAutomaticRepair($runId, $generation, 'attention', 'Repair admission changed repeatedly. Inspect the current source and fact findings.');
            }
            return false;
        }
        if (! $state) {
            $this->finishAutomaticRepair($runId, $generation, 'attention', 'Repair admission changed. Inspect the current source and fact findings.');
            return false;
        }
        $action = ['tier' => $candidate['tier'], 'dataset' => $candidate['dataset'], 'id' => $state['id']];
        $this->updateAutomaticRepair($runId, $generation, ['status' => 'waiting',
            'phase' => $candidate['tier'] === 1 ? 'source_repair' : 'fact_repair', 'pending_repair' => $action,
            'actions' => [...$repair['actions'], $action], 'attempted' => [...$repair['attempted'], $this->automaticAttemptKey($candidate)],
            'dispatched_at' => now()->toIso8601String()]);
        return true;
    }

    /** Related summary/unit/on-ice repairs share one canonical graph rebuild and attempt allowance. */
    private function automaticAttemptKey(array $check): string
    {
        return $check['tier'].':'.($check['tier'] === 2 && $check['dataset'] !== 'shot_facts' ? 'on_ice' : $check['dataset']);
    }

    /** Preserve independently appended reasons while advancing only this generation's repair checkpoint. */
    private function updateAutomaticRepair(int $runId, string $generation, array $changes, ?string $status = null, ?int $checkCycle = null): void
    {
        DB::transaction(function () use ($runId, $generation, $changes, $status, $checkCycle): void {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'running' || ! data_get($run->payload, 'game_repair.automatic', false)
                || (string) data_get($run->payload, 'run_control.generation', 'initial') !== $generation
                || ($checkCycle !== null && (int) data_get($run->payload, 'game_repair.check_cycle', 0) !== $checkCycle)) {
                return;
            }
            $payload = $run->payload;
            $payload['game_repair'] = [...$payload['game_repair'], ...$changes];
            $run->update(['payload' => $payload, ...($status === null ? [] : ['status' => $status])]);
        });
    }

    /** A successful operation is only successful when its fresh checks pass. */
    private function finishAutomaticRepair(int $runId, string $generation, string $state, ?string $error): void
    {
        $this->updateAutomaticRepair($runId, $generation, ['status' => $state, 'error' => $error,
            'current_dataset' => null, 'checked_at' => now()->toIso8601String()], 'completed');
    }

    /** Preserve a failed coordinator's evidence without declaring the underlying data repaired. */
    public function automaticRepairFailed(int $runId, string $generation, ?int $checkCycle = null): void
    {
        $this->updateAutomaticRepair($runId, $generation, ['status' => 'attention',
            'error' => 'Automatic repair could not continue. Inspect the current source and fact findings.',
            'current_dataset' => null, 'checked_at' => now()->toIso8601String()], 'completed', $checkCycle);
    }

    /** Retain bounded, server-validated reasons on the canonical import instead of a second run ledger. */
    public function attachFinding(int $runId, array $finding): void
    {
        DB::transaction(function () use ($runId, $finding): void {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            $payload = $run->payload ?? [];
            $repair = $payload['game_repair'] ?? ['status' => 'waiting_import', 'cursor' => 0, 'checks' => [], 'requests' => []];
            $repair['requests'] = collect([...$repair['requests'], $finding])->unique(fn ($row) => json_encode($row))->take(20)->values()->all();
            $payload['game_repair'] = $repair;
            $run->update(['payload' => $payload]);
        });
    }

    /** Import completion explicitly hands off checks, regardless of monitor Play/Pause settings. */
    public function queueGameRecheck(int $runId): void
    {
        DB::transaction(function () use ($runId): void {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->first();
            $payload = $run?->payload ?? [];
            $repair = $payload['game_repair'] ?? null;
            if ($run?->status !== 'completed' || empty($payload['post_process_enrichment_completed_at']) || $repair === null
                || in_array($repair['status'], ['passed', 'attention', 'failed'], true)
                || ($repair['dispatched_at'] ?? '') > now()->subMinutes(3)->toIso8601String()) {
                return;
            }
            $repair['status'] = 'queued';
            $repair['dispatched_at'] = now()->toIso8601String();
            $payload['game_repair'] = $repair;
            $run->update(['payload' => $payload]);
            DB::afterCommit(fn () => \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($runId, (int) $repair['cursor']));
        });
    }

    /** Recover an interrupted queue handoff using existing scheduled health maintenance, never page reads. */
    public function dispatchGameRechecks(): void
    {
        NhlGameImportRun::where('status', 'running')->where('payload->game_repair->automatic', true)
            ->whereIn('payload->game_repair->status', ['queued', 'checking', 'waiting'])
            ->where('payload->game_repair->dispatched_at', '<=', now()->subMinutes(3)->toIso8601String())
            ->orderBy('id')->limit(50)->get()->each(function ($run): void {
                $generation = (string) data_get($run->payload, 'run_control.generation', 'initial');
                $this->updateAutomaticRepair($run->id, $generation, ['dispatched_at' => now()->toIso8601String()]);
                if (data_get($run->payload, 'game_repair.phase') === 'assessment') {
                    \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($run->id, (int) data_get($run->payload, 'game_repair.cursor'));
                } else {
                    \App\Jobs\AdvanceNhlAutomaticGameRepairJob::dispatch($run->id);
                }
            });
        NhlGameImportRun::query()->where('status', 'completed')->whereNotNull('payload->post_process_enrichment_completed_at')
            ->whereIn('payload->game_repair->status', ['waiting_import', 'queued', 'checking'])
            ->where(fn ($query) => $query->whereNull('payload->game_repair->dispatched_at')
                ->orWhere('payload->game_repair->dispatched_at', '<=', now()->subMinutes(3)->toIso8601String()))
            ->orderBy('id')->limit(50)->pluck('id')->each(fn ($id) => $this->queueGameRecheck((int) $id));
    }

    /** Verify one dataset per delivery; durable cursors fence duplicate and superseded deliveries. */
    public function verifyGameRepair(int $runId, int $cursor, ?string $generation = null, ?int $checkCycle = null): void
    {
        $run = NhlGameImportRun::find($runId);
        $generation ??= (string) data_get($run?->payload, 'run_control.generation', 'initial');
        $repair = data_get($run?->payload, 'game_repair');
        $checkCycle ??= (int) ($repair['check_cycle'] ?? 0);
        $automatic = (bool) ($repair['automatic'] ?? false);
        if (($automatic ? $run?->status !== 'running' : ($run?->status !== 'completed' || ! data_get($run->payload, 'post_process_enrichment_completed_at')))
            || (string) data_get($run->payload, 'run_control.generation', 'initial') !== $generation
            || (int) ($repair['check_cycle'] ?? 0) !== $checkCycle
            || ($automatic && ($repair['phase'] ?? null) !== 'assessment')
            || ! in_array($repair['status'] ?? null, ['queued', 'checking'], true) || (int) $repair['cursor'] !== $cursor) {
            return;
        }
        $gameId = (int) data_get($run->payload, 'pregame_repair_game_id');
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('game_type', 2)
            ->whereIn('game_state', ['FINAL', 'OFF'])->first();
        if ($game === null) {
            $this->gameRecheckFailed($runId, $cursor, 'The completed game is no longer available for verification.', $generation, $checkCycle);
            return;
        }
        $steps = [...NhlTierOneHealth::SOURCES, ...NhlTierTwoFactHealth::TYPES];
        $dataset = $steps[$cursor] ?? null;
        if ($dataset === null) {
            return;
        }
        $claimed = DB::transaction(function () use ($runId, $cursor, $dataset, $generation, $checkCycle): bool {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            $payload = $run->payload;
            if ((int) data_get($payload, 'game_repair.cursor') === $cursor
                && (string) data_get($payload, 'run_control.generation', 'initial') === $generation
                && (int) data_get($payload, 'game_repair.check_cycle', 0) === $checkCycle
                && in_array(data_get($payload, 'game_repair.status'), ['queued', 'checking'], true)) {
                $payload['game_repair']['status'] = 'checking';
                $payload['game_repair']['current_dataset'] = $dataset;
                $run->update(['payload' => $payload]);
                return true;
            }
            return false;
        });
        if (! $claimed) {
            return;
        }
        if ($cursor < count(NhlTierOneHealth::SOURCES)) {
            $row = app(NhlTierOneHealth::class)->assessGame($game, onlySource: $dataset);
            app(NhlTierOneHealth::class)->publishSources((string) $game->season_id, 2, [$gameId => $row]);
            $finding = $row['sources'][$dataset];
        } else {
            $finding = app(NhlTierTwoFactAudit::class)->assess($gameId, $dataset);
            app(NhlTierTwoFactHealth::class)->publish((string) $game->season_id, 2, $dataset, $finding);
        }
        $result = ['tier' => $cursor < count(NhlTierOneHealth::SOURCES) ? 1 : 2, 'dataset' => $dataset,
            'repairable' => (bool) ($finding['repairable'] ?? false),
            'passed' => ($finding['coverage'] ?? null) === 'complete' && ($finding['quality'] ?? null) === 'pass',
            'checked_at' => $finding['checked_at'] ?? now()->toIso8601String(),
            'issues' => array_slice([...($finding['issues'] ?? []), ...($finding['unchecked'] ?? []), ...($finding['blockers'] ?? [])], 0, 5)];
        DB::transaction(function () use ($runId, $cursor, $steps, $result, $generation, $automatic, $checkCycle): void {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->firstOrFail();
            $payload = $run->payload;
            $repair = $payload['game_repair'];
            if ((int) $repair['cursor'] !== $cursor || ! in_array($repair['status'], ['queued', 'checking'], true)
                || (int) ($repair['check_cycle'] ?? 0) !== $checkCycle
                || (string) data_get($payload, 'run_control.generation', 'initial') !== $generation) {
                return;
            }
            $repair['checks'][] = $result;
            $repair['cursor'] = $cursor + 1;
            $done = $repair['cursor'] === count($steps);
            $repair['status'] = $done ? ($automatic ? 'queued' : (collect($repair['checks'])->every('passed', true) ? 'passed' : 'attention')) : 'checking';
            if ($done && $automatic) {
                $repair['phase'] = 'deciding';
            }
            $repair['current_dataset'] = null;
            $repair['checked_at'] = now()->toIso8601String();
            $repair['dispatched_at'] = now()->toIso8601String();
            $payload['game_repair'] = $repair;
            $run->update(['payload' => $payload]);
            if (! $done) {
                DB::afterCommit(fn () => \App\Jobs\VerifyNhlPregameGameRepairJob::dispatch($runId, $cursor + 1));
            } elseif ($automatic) {
                DB::afterCommit(fn () => \App\Jobs\AdvanceNhlAutomaticGameRepairJob::dispatch($runId));
            }
        });
    }

    /** A failed delivery stays visible and cannot overwrite a later checkpoint. */
    public function gameRecheckFailed(int $runId, int $cursor, string $message, ?string $generation = null, ?int $checkCycle = null): void
    {
        DB::transaction(function () use ($runId, $cursor, $message, $generation, $checkCycle): void {
            $run = NhlGameImportRun::whereKey($runId)->lockForUpdate()->first();
            $payload = $run?->payload ?? [];
            if ((int) data_get($payload, 'game_repair.cursor', -1) !== $cursor
                || ($checkCycle !== null && (int) data_get($payload, 'game_repair.check_cycle', 0) !== $checkCycle)
                || ($generation !== null && (string) data_get($payload, 'run_control.generation', 'initial') !== $generation)
                || ! in_array(data_get($payload, 'game_repair.status'), ['queued', 'checking'], true)) {
                return;
            }
            $payload['game_repair']['status'] = 'failed';
            $payload['game_repair']['error'] = mb_substr($message, 0, 500);
            $run->update(['payload' => $payload, ...(($payload['game_repair']['automatic'] ?? false) ? ['status' => 'failed'] : [])]);
        });
    }

    /** Project later passing checks without modifying the original repair, its requests or worker checkpoints. */
    private function reconcileChecks(array $repair, array $findings, ?string $changed): array
    {
        $previous = array_column($repair['checks'], null, 'dataset');
        $stopped = CarbonImmutable::parse($repair['checked_at']);
        $dependencies = app(NhlPregameDependencies::class);
        $latest = $stopped;
        $lastChecked = $repair['checked_at'];
        $checks = [];
        foreach ([...NhlTierOneHealth::SOURCES, ...NhlTierTwoFactHealth::TYPES] as $dataset) {
            $check = $previous[$dataset] ?? null;
            $finding = $findings[$dataset] ?? [];
            if (! $check || empty($finding['checked_at']) || ($finding['blocked'] ?? false)
                || ! $dependencies->verified($finding, $changed)) {
                return $repair;
            }
            $checked = CarbonImmutable::parse($finding['checked_at']);
            // A passing sibling may already be retired. Only failures need a strictly newer check.
            if ($checked->lt(CarbonImmutable::parse($check['checked_at'] ?? $repair['checked_at']))
                || (! $check['passed'] && $checked->lte($stopped))) {
                return $repair;
            }
            $checks[] = [...$check, 'passed' => true, 'issues' => [], 'repairable' => false, 'checked_at' => $finding['checked_at']];
            if ($checked->gt($latest)) {
                $latest = $checked;
                $lastChecked = $finding['checked_at'];
            }
        }

        return [...$repair, 'status' => 'passed', 'checks' => $checks, 'checked_at' => $lastChecked, 'error' => null];
    }

    /** Read the latest fifty requested games across drawers and maintenance runs, without executing checks. */
    public function gameRepairRows(): array
    {
        $ids = DB::table('nhl_game_import_runs')->whereNotNull('payload->game_repair')
            ->selectRaw("MAX(id) AS id")->groupBy('payload->pregame_repair_game_id')->orderByDesc('id')->limit(50)->pluck('id');
        $runs = NhlGameImportRun::whereIn('id', $ids)->orderByDesc('id')->get();
        $progress = DB::table('nhl_import_progress')->whereIn('run_id', $ids)->groupBy('run_id')
            ->selectRaw("run_id, COUNT(*) AS total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed,
                MIN(CASE WHEN status = 'running' THEN import_type ELSE NULL END) AS stage")->get()->keyBy('run_id');
        $games = DB::table('nhl_games')->whereIn('nhl_game_id', $runs->map(fn ($run) => data_get($run->payload, 'pregame_repair_game_id')))
            ->get()->keyBy('nhl_game_id');
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        $contextRun = $pilot === null ? null : NhlPregameContextRun::latestForModel((int) $pilot->id);
        $contexts = $contextRun === null ? collect() : DB::table('nhl_pregame_context_run_games')->where('run_id', $contextRun->id)
            ->whereIn('nhl_game_id', $games->keys())->get(['nhl_game_id', 'state', 'readiness', 'comparisons_completed_at', 'snapshot_completed_at'])->keyBy('nhl_game_id');
        $failedContextGames = $contextRun === null || ! data_get($contextRun->options, 'workstream_pipeline') ? collect()
            : DB::table('nhl_pregame_workstream_tasks')->where('run_id', $contextRun->id)->whereIn('nhl_game_id', $games->keys())
                ->where(fn ($task) => $task->where('state', 'failed')->orWhere(fn ($reference) => $reference->where('kind', 'reference')->where('state', 'blocked')))
                ->distinct()->pluck('nhl_game_id')->flip();
        $changes = app(NhlTierOneHealth::class)->cache()->many($games->keys()->map(fn ($id): string => 'pregame-dependency-change:'.$id)->all());

        $candidates = [];
        foreach ($runs as $run) {
            $id = (int) data_get($run->payload, 'pregame_repair_game_id');
            $game = $games->get($id);
            $repair = $run->payload['game_repair'];
            if ($run->status === 'completed' && ! $run->last_error && $repair['status'] === 'attention'
                && (($repair['automatic'] ?? false) || ! empty($run->payload['post_process_enrichment_completed_at']))
                && (empty($repair['error']) || str_starts_with($repair['error'], 'Checks still need attention.'))
                && ! empty($repair['checked_at']) && collect($repair['checks'])->containsStrict('passed', false)
                && (int) $game?->game_type === 2 && in_array($game->game_state, ['FINAL', 'OFF'], true)) {
                $candidates[$id] = (string) $game->season_id;
            }
        }
        $published = app(NhlGameVerificationSchedules::class)->publishedFindings($candidates);

        return $runs->map(function ($run) use ($progress, $games, $contexts, $contextRun, $changes, $failedContextGames, $published): array {
            $id = (int) data_get($run->payload, 'pregame_repair_game_id');
            $repair = $run->payload['game_repair'];
            $game = $games->get($id);
            $imported = $run->status === 'completed' && data_get($run->payload, 'post_process_enrichment_completed_at') !== null;
            $automatic = (bool) ($repair['automatic'] ?? false);
            $context = $contexts->get($id);
            $readiness = json_decode($context?->readiness ?? '{}', true);
            $contextComplete = $context?->state === 'complete' && $context->snapshot_completed_at !== null && $context->comparisons_completed_at !== null;
            $changed = $changes['pregame-dependency-change:'.$id] ?? null;
            if (isset($published[$id])) {
                $repair = $this->reconcileChecks($repair, $published[$id], $changed);
            }
            $contextComplete = $contextComplete && ($changed === null
                || \Carbon\CarbonImmutable::parse($context->comparisons_completed_at)->gt(\Carbon\CarbonImmutable::parse($changed)));
            $state = $automatic || $imported ? $repair['status'] : $run->status;
            if (! $automatic && ! $imported && $run->status === 'completed') {
                $state = ! data_get($run->payload, 'processing_started_at') && (int) ($progress->get($run->id)?->total ?? 0) > 0
                    && (int) ($progress->get($run->id)?->completed ?? 0) < (int) $progress->get($run->id)->total ? 'queued' : 'attention';
            }
            return ['game_id' => $id, 'season' => (string) $game?->season_id, 'date' => $game?->game_date,
                'matchup' => ($game?->away_team_abbrev ?? '?').' @ '.($game?->home_team_abbrev ?? '?'),
                'import_run_id' => (int) $run->id, 'status' => $state, 'imported' => $imported,
                'automatic' => $automatic, 'phase' => $repair['phase'] ?? null, 'actions' => $repair['actions'] ?? [],
                'pregame' => $context === null ? null : ['run_id' => (int) $contextRun->id,
                    'state' => $failedContextGames->has($id) ? 'failed' : ($contextComplete ? 'complete' : ($context->state === 'complete' ? 'awaiting_assessment' : $context->state)),
                    'run_status' => $contextRun->status,
                    'recovering' => (bool) data_get($readiness, 'source_recovery.pending', false),
                    'references_ready' => (bool) data_get($readiness, 'source_recovery.references_ready', false),
                    'progress' => data_get($readiness, 'source_recovery.league.progress')],
                'completed_stages' => (int) ($progress->get($run->id)?->completed ?? 0),
                'total_stages' => (int) ($progress->get($run->id)?->total ?? 0),
                'current_stage' => $automatic || $imported ? ($repair['current_dataset'] ?? null) : ($progress->get($run->id)?->stage),
                'requests' => $repair['requests'], 'checks' => $repair['checks'],
                'checked_at' => $repair['checked_at'] ?? null, 'error' => $run->last_error ?? $repair['error']
                    ?? (! $automatic && ! $imported && $state === 'attention' ? 'Discovery finished without a completed Full import. Inspect this game’s import stages.' : null)];
        })->all();
    }

    /** Preserve the source-gap contract while retaining structured evidence for the workspace. */
    public function gaps(NhlPregameContextRun $run): array
    {
        if ((int) data_get($run->options, 'source_audit_version') === 1) {
            return $this->legacyGaps($run);
        }
        return array_map(fn (array $issues): array => array_column($issues, 'detail'), $this->audit($run));
    }

    /** Audit actual source games in bounded batches; dashboard reads use the persisted findings. */
    public function audit(NhlPregameContextRun $run): array
    {
        if (! data_get($run->options, 'workstream_pipeline') || ! data_get($run->options, 'repair_sources')
            || (int) data_get($run->options, 'source_audit_version') !== self::AUDIT_VERSION) {
            return [];
        }
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        if ($pilot === null || (int) $pilot->id !== (int) $run->model_run_id) {
            return [];
        }
        $games = DB::table('nhl_games')->whereIn('season_id', $run->season_ids)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])
            ->when(data_get($run->options, 'game_ids') !== null, fn ($query) => $query->whereIn('nhl_game_id', data_get($run->options, 'game_ids')))
            ->when($run->start_date !== null, fn ($query) => $query->whereDate('game_date', '>=', $run->start_date))
            ->when($run->end_date !== null, fn ($query) => $query->whereDate('game_date', '<=', $run->end_date))
            ->orderBy('nhl_game_id')->get(['nhl_game_id', 'home_team_id', 'away_team_id']);

        $issues = [];
        foreach ($games->chunk(250) as $batch) {
            $issues += $this->auditGames($batch);
        }

        return $issues;
    }

    /** Reuse source integrity checks for an explicitly bounded read-only health page, without admitting imports. */
    public function auditGames(\Illuminate\Support\Collection $games): array
    {
        if ($games->count() > 250) {
            throw new \InvalidArgumentException('Source health requires at most 250 explicitly selected games.');
        }
        $issues = [];
        $unusedGoalies = [];
        $isUnusedGoalie = static function (int $gameId, int $playerId, int $toi) use (&$unusedGoalies): bool {
            return $toi === 1 && in_array($playerId,
                $unusedGoalies[$gameId] ??= ImportNhlShifts::verifiedUnusedGoalieIds($gameId), true);
        };
        $add = static function (int $id, string $code, string $detail, array $evidence = []) use (&$issues): void {
            $issues[$id] ??= [];
            foreach ($issues[$id] as &$issue) {
                if ($issue['code'] === $code) {
                    $issue['affected_records']++;
                    if (count($issue['evidence']) < 5) {
                        $issue['evidence'][] = $evidence;
                    }
                    return;
                }
            }
            $issues[$id][] = ['code' => $code, 'detail' => $detail, 'affected_records' => 1, 'evidence' => [$evidence]];
        };
        foreach ($games->chunk(250) as $batch) {
            $ids = $batch->pluck('nhl_game_id');
            $boxscores = DB::table('nhl_boxscores as box')->leftJoin('players as player', 'player.nhl_id', '=', 'box.nhl_player_id')
                ->whereIn('box.nhl_game_id', $ids)->get(['box.nhl_game_id', 'box.nhl_team_id', 'box.nhl_player_id', 'box.toi_seconds', 'player.is_goalie', 'player.pos_type'])->groupBy('nhl_game_id');
            $summaries = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $ids)
                ->get(['nhl_game_id', 'nhl_team_id', 'nhl_player_id', 'toi'])->groupBy('nhl_game_id');
            foreach ($batch as $game) {
                foreach (['home', 'away'] as $side) {
                    $teamId = (int) $game->{$side.'_team_id'};
                    $box = $boxscores->get($game->nhl_game_id, collect())->where('nhl_team_id', $teamId);
                    $goalies = $box->filter(fn ($row): bool => ($row->is_goalie || $row->pos_type === 'G') && $row->toi_seconds > 0
                        && ! $isUnusedGoalie((int) $game->nhl_game_id, (int) $row->nhl_player_id, (int) $row->toi_seconds));
                    $known = $summaries->get($game->nhl_game_id, collect())->where('nhl_team_id', $teamId);
                    if ($box->isEmpty() || $goalies->isEmpty() || $goalies->contains(fn ($goalie): bool => ! $known->contains(
                        fn ($summary): bool => (int) $summary->nhl_player_id === (int) $goalie->nhl_player_id && $summary->toi > 0))) {
                        $add((int) $game->nhl_game_id, 'boxscore_participants', 'Official boxscore or active goalie participation is missing for the '.$side.' team.',
                            ['team_id' => $teamId, 'side' => $side, 'boxscore_rows' => $box->count(), 'active_goalie_ids' => $goalies->pluck('nhl_player_id')->all(),
                                'positive_toi_summary_ids' => $known->where('toi', '>', 0)->pluck('nhl_player_id')->all()]);
                    }
                }
            }
            $withoutFacts = DB::table('nhl_games as game')->whereIn('game.nhl_game_id', $ids)
                ->whereNotExists(fn ($facts) => $facts->selectRaw('1')->from('nhl_shot_attempts_facts as fact')
                    ->whereColumn('fact.nhl_game_id', 'game.nhl_game_id')->where('fact.is_shot_attempt', true)
                    ->where(fn ($period) => $period->whereNull('fact.period_type')->orWhere('fact.period_type', '!=', 'SO')))
                ->pluck('game.nhl_game_id');
            foreach ($withoutFacts as $id) {
                $add((int) $id, 'shot_facts', 'Missing shot-attempt facts for this historical game.', ['shot_attempt_facts' => 0]);
            }
            $shiftSecondsByPlayer = DB::table('nhl_shifts')->whereIn('nhl_game_id', $ids)
                ->groupBy('nhl_game_id', 'nhl_player_id')->selectRaw('nhl_game_id, nhl_player_id, SUM(shift_end_seconds - shift_start_seconds) AS seconds')
                ->get()->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
            $exposureByPlayer = DB::table('nhl_player_game_strength_summaries')->whereIn('nhl_game_id', $ids)
                ->get(['nhl_game_id', 'nhl_player_id', 'strength', 'toi'])
                ->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id.':'.$row->strength);
            $exposureByAppearance = $exposureByPlayer->groupBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
            $withoutExposure = DB::table('nhl_game_summaries as summary')->leftJoin('players as player', 'player.nhl_id', '=', 'summary.nhl_player_id')->whereIn('summary.nhl_game_id', $ids)->where('summary.toi', '>', 0)
                ->whereNotExists(fn ($exposure) => $exposure->selectRaw('1')->from('nhl_player_game_strength_summaries as strength')
                    ->whereColumn('strength.nhl_game_id', 'summary.nhl_game_id')->whereColumn('strength.nhl_player_id', 'summary.nhl_player_id')->where('strength.toi', '>', 0))
                ->get(['summary.nhl_game_id', 'summary.nhl_player_id', 'summary.toi', 'player.full_name']);
            foreach ($withoutExposure as $row) {
                if ($isUnusedGoalie((int) $row->nhl_game_id, (int) $row->nhl_player_id, (int) $row->toi)) {
                    continue;
                }
                $shiftSeconds = (int) ($shiftSecondsByPlayer->get($row->nhl_game_id.':'.$row->nhl_player_id)?->seconds ?? 0);
                $add((int) $row->nhl_game_id, $shiftSeconds > 0 ? 'strength_exposure' : 'missing_shifts',
                    $shiftSeconds > 0 ? 'Player shifts exist but strength/on-ice exposure is missing.' : 'A positive-TOI participant has no usable imported shift interval.',
                    ['player_id' => (int) $row->nhl_player_id, 'player_name' => $row->full_name, 'summary_toi_seconds' => (int) $row->toi, 'imported_shift_seconds' => $shiftSeconds]);
            }
            $badStrength = DB::table('nhl_shot_attempts_facts as fact')->join('play_by_plays as play', 'play.id', '=', 'fact.play_by_play_id')
                ->leftJoin('players as player', 'player.nhl_id', '=', 'fact.shooter_player_id')->whereIn('fact.nhl_game_id', $ids)
                ->whereNull('play.withdrawn_at')->where('fact.is_shot_attempt', true)
                ->where(fn ($period) => $period->whereNull('fact.period_type')->orWhere('fact.period_type', '!=', 'SO'))
                ->whereExists(fn ($summary) => $summary->selectRaw('1')->from('nhl_game_summaries as summary')
                    ->whereColumn('summary.nhl_game_id', 'fact.nhl_game_id')->whereColumn('summary.nhl_player_id', 'fact.shooter_player_id')->where('summary.toi', '>', 0))
                ->where(fn ($mismatch) => $mismatch->whereNotExists(fn ($exposure) => $exposure->selectRaw('1')->from('nhl_player_game_strength_summaries as strength')
                    ->whereColumn('strength.nhl_game_id', 'fact.nhl_game_id')->whereColumn('strength.nhl_player_id', 'fact.shooter_player_id')
                    ->whereRaw("strength.strength = CASE WHEN UPPER(fact.strength) IN ('EV', 'PP', 'PK') THEN UPPER(fact.strength) ELSE UPPER(fact.strength_bucket) END")
                    ->where('strength.toi', '>', 0))
                    ->orWhereColumn('fact.strength', '<>', 'play.strength')
                    ->orWhere('play.metadata->penalty_state->quality', 'unknown'))
                ->orderBy('fact.nhl_game_id')
                ->get(['fact.nhl_game_id', 'fact.shooter_player_id', 'fact.strength', 'fact.team_id', 'play.id as event_id', 'play.nhl_event_id', 'play.situation_code', 'play.metadata', 'player.is_goalie', 'player.pos_type', 'player.full_name']);
            $sourceTimeline = null;
            $sourceGameId = null;
            foreach ($badStrength as $row) {
                $game = $batch->firstWhere('nhl_game_id', $row->nhl_game_id);
                if ($sourceGameId !== (int) $row->nhl_game_id) {
                    $sourceGameId = (int) $row->nhl_game_id;
                    $sourceTimeline = NhlPenaltyTimeline::inspectGame($sourceGameId);
                }
                $state = $sourceTimeline?->forEvent((int) $row->event_id);
                $expected = ($state['quality'] ?? null) === 'pass' ? ($state['teams'][(int) $row->team_id] ?? null) : null;
                $penaltyShot = app(NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($row);
                if ($penaltyShot) {
                    // Penalty shots deliberately have no normal event-unit participation.
                    continue;
                }
                if ($expected === null) {
                    $add((int) $row->nhl_game_id, 'shot_strength', 'Penalty history does not confirm this attempt’s strength.',
                        ['player_id' => (int) $row->shooter_player_id, 'player_name' => $row->full_name,
                            'event_id' => (int) $row->event_id, 'nhl_event_id' => $row->nhl_event_id,
                            'stored_strength' => $row->strength, 'issues' => $state['issues'] ?? ['penalty_history_unconfirmed']]);
                    continue;
                }
                $exposure = (int) ($exposureByPlayer->get($row->nhl_game_id.':'.$row->shooter_player_id.':'.strtoupper((string) $row->strength))?->toi ?? 0);
                if ($exposure > 0 && $expected === strtoupper((string) $row->strength)) {
                    continue;
                }
                $code = $expected !== strtoupper((string) $row->strength) ? 'shot_strength'
                    : (($row->is_goalie || $row->pos_type === 'G') ? 'goalie_strength' : 'strength_mismatch');
                $add((int) $row->nhl_game_id, $code, match ($code) {
                    'shot_strength' => 'Stored shot strength disagrees with the penalty timeline.',
                    'goalie_strength' => 'A goalie attempt has no matching goalie exposure at that strength.',
                    default => 'Shot strength lacks matching player exposure; source timing needs verification.',
                }, ['player_id' => (int) $row->shooter_player_id, 'player_name' => $row->full_name, 'event_id' => (int) $row->event_id,
                    'nhl_event_id' => $row->nhl_event_id === null ? null : (int) $row->nhl_event_id, 'situation_code' => $row->situation_code,
                    'stored_strength' => $row->strength, 'penalty_strength' => $expected,
                    'manpower_strength' => app(NhlPbpEventNormalizer::class)->manpowerStrength($row->situation_code, (int) $row->team_id,
                        (int) $game->home_team_id, (int) $game->away_team_id), 'matching_exposure_seconds' => $exposure,
                    'available_strength_seconds' => $exposureByAppearance->get($row->nhl_game_id.':'.$row->shooter_player_id, collect())->pluck('toi', 'strength')->all()]);
            }
        }
        return $issues;
    }

    /** Retain version-one validation for already-admitted repairs without silently upgrading their scope. */
    private function legacyGaps(NhlPregameContextRun $run): array
    {
        if (! data_get($run->options, 'workstream_pipeline') || ! data_get($run->options, 'repair_sources')
            || (int) data_get($run->options, 'source_audit_version') !== 1) {
            return [];
        }
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        if ($pilot === null || (int) $pilot->id !== (int) $run->model_run_id) {
            return [];
        }
        $games = DB::table('nhl_games')->whereIn('season_id', $run->season_ids)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])
            ->when(data_get($run->options, 'game_ids') !== null, fn ($query) => $query->whereIn('nhl_game_id', data_get($run->options, 'game_ids')))
            ->when($run->start_date !== null, fn ($query) => $query->whereDate('game_date', '>=', $run->start_date))
            ->when($run->end_date !== null, fn ($query) => $query->whereDate('game_date', '<=', $run->end_date))
            ->orderBy('nhl_game_id')->pluck('nhl_game_id');
        $gaps = [];
        foreach ($games->chunk(250) as $ids) {
            $withoutFacts = DB::table('nhl_games as game')->whereIn('game.nhl_game_id', $ids)
                ->whereNotExists(fn ($facts) => $facts->selectRaw('1')->from('nhl_shot_attempts_facts as fact')
                    ->whereColumn('fact.nhl_game_id', 'game.nhl_game_id')->where('fact.is_shot_attempt', true)
                    ->where(fn ($period) => $period->whereNull('fact.period_type')->orWhere('fact.period_type', '!=', 'SO')))
                ->pluck('game.nhl_game_id');
            foreach ($withoutFacts as $id) {
                $gaps[(int) $id][] = 'Missing shot-attempt facts for this historical game.';
            }
            $withoutExposure = DB::table('nhl_game_summaries as summary')->whereIn('summary.nhl_game_id', $ids)->where('summary.toi', '>', 0)
                ->whereNotExists(fn ($exposure) => $exposure->selectRaw('1')->from('nhl_player_game_strength_summaries as strength')
                    ->whereColumn('strength.nhl_game_id', 'summary.nhl_game_id')->whereColumn('strength.nhl_player_id', 'summary.nhl_player_id'))
                ->get(['summary.nhl_game_id', 'summary.nhl_player_id', 'summary.toi']);
            $unusedGoalies = [];
            foreach ($withoutExposure as $row) {
                if ((int) $row->toi === 1 && in_array((int) $row->nhl_player_id,
                    $unusedGoalies[$row->nhl_game_id] ??= ImportNhlShifts::verifiedUnusedGoalieIds((int) $row->nhl_game_id), true)) {
                    continue;
                }
                $message = 'Missing player strength/on-ice summaries for this historical game.';
                if (! in_array($message, $gaps[(int) $row->nhl_game_id] ?? [], true)) {
                    $gaps[(int) $row->nhl_game_id][] = $message;
                }
            }
            $badStrength = DB::table('nhl_shot_attempts_facts as fact')->whereIn('fact.nhl_game_id', $ids)
                ->where('fact.is_shot_attempt', true)
                ->where(fn ($period) => $period->whereNull('fact.period_type')->orWhere('fact.period_type', '!=', 'SO'))
                ->whereExists(fn ($summary) => $summary->selectRaw('1')->from('nhl_game_summaries as summary')
                    ->whereColumn('summary.nhl_game_id', 'fact.nhl_game_id')->whereColumn('summary.nhl_player_id', 'fact.shooter_player_id')->where('summary.toi', '>', 0))
                ->whereNotExists(fn ($exposure) => $exposure->selectRaw('1')->from('nhl_player_game_strength_summaries as strength')
                    ->whereColumn('strength.nhl_game_id', 'fact.nhl_game_id')->whereColumn('strength.nhl_player_id', 'fact.shooter_player_id')
                    ->whereRaw("strength.strength = CASE WHEN UPPER(fact.strength) IN ('EV', 'PP', 'PK') THEN UPPER(fact.strength) ELSE UPPER(fact.strength_bucket) END")
                    ->where('strength.toi', '>', 0))
                ->distinct()->pluck('fact.nhl_game_id');
            foreach ($badStrength as $id) {
                $gaps[(int) $id][] = 'Shot strength lacks matching player exposure in this historical game.';
            }
        }
        return $gaps;
    }

    /** Stable diagnoses and the exact canonical repair sequence visible to an administrator. */
    public static function definitions(): array
    {
        return [
            'boxscore_participants' => ['title' => 'Missing official participants',
                'detail' => 'One or both teams lack a usable boxscore or a matching active goalie summary.',
                'repair' => 'Import the official boxscore and play-by-play, then rebuild shot facts, on-ice exposure and dependent pregame context.'],
            'shot_facts' => ['title' => 'Missing shot facts', 'detail' => 'Shot attempts have not been materialized for these source games.',
                'repair' => 'Import the source game and rebuild shot facts and on-ice summaries before rebuilding dependent context.'],
            'shot_strength' => ['title' => 'Incorrect shot strength', 'detail' => 'Stored EV/PP/PK strength disagrees with the skater counts in the event.',
                'repair' => 'Reimport play-by-play using skater-only strength, then rebuild shot facts, on-ice summaries and dependent context.'],
            'goalie_strength' => ['title' => 'Missing goalie strength exposure', 'detail' => 'A goalie attempt is assigned to a strength with no corresponding goalie ice time.',
                'repair' => 'Rebuild goalie exposure across team PP/PK boundaries, then rebuild dependent context. Full import also refreshes the supporting event and shift sources.'],
            'strength_exposure' => ['title' => 'Missing player on-ice exposure', 'detail' => 'The player has imported shift time but no positive strength summary.',
                'repair' => 'Rebuild units, event links and on-ice strength summaries from the game sources, then rebuild dependent context.'],
            'missing_shifts' => ['title' => 'Missing player shift intervals', 'detail' => 'A participant has positive official time but no usable shift interval, including very short appearances.',
                'repair' => 'Import the game and its shift sources, then rebuild on-ice summaries and dependent context. If the provider still omits the interval, this stays blocked with the recorded evidence.'],
            'strength_mismatch' => ['title' => 'Shot and exposure disagree', 'detail' => 'A shot cannot be matched to player exposure at its stored strength. The precise source timing cause is unconfirmed.',
                'repair' => 'Refresh the game sources and rebuild facts and on-ice summaries. Verify the mismatch afterwards; an unresolved provider disagreement stays visible.'],
            'source_assessment' => ['title' => 'Source assessment required', 'detail' => 'The previous run recorded a source error without the newer diagnostic evidence.',
                'repair' => 'Assess the actual source games with the current audit and repair its findings. Older active runs must be explicitly replaced first.'],
        ];
    }

    /** Group persisted findings once per cause, keeping reads cheap and each affected game discoverable. */
    public function diagnoses(NhlPregameContextRun $run): array
    {
        $groups = [];
        foreach (DB::table('nhl_pregame_context_run_games as work')->join('nhl_games as game', 'game.nhl_game_id', '=', 'work.nhl_game_id')->where('work.run_id', $run->id)
            ->where(fn ($query) => $query->where('work.state', 'blocked')->orWhereJsonLength('work.readiness->source_diagnostics', '>', 0))
            ->orderBy('work.game_date')->orderBy('work.nhl_game_id')->get(['work.nhl_game_id', 'work.game_date', 'work.readiness', 'work.last_error',
                'game.home_team_id', 'game.away_team_id', 'game.home_team_abbrev', 'game.away_team_abbrev']) as $row) {
            $readiness = json_decode($row->readiness ?? '{}', true);
            $findings = $readiness['source_diagnostics'] ?? [];
            if ($findings === []) {
                $findings = [['code' => 'source_assessment', 'detail' => $row->last_error,
                    'affected_records' => 1, 'evidence' => []]];
            }
            foreach ($findings as $finding) {
                $code = array_key_exists($finding['code'], self::definitions()) ? $finding['code'] : 'source_assessment';
                $groups[$code] ??= ['code' => $code, ...self::definitions()[$code], 'game_ids' => [], 'games' => []];
                if (in_array((int) $row->nhl_game_id, $groups[$code]['game_ids'], true)) {
                    continue;
                }
                $groups[$code]['game_ids'][] = (int) $row->nhl_game_id;
                $groups[$code]['games'][] = ['game_id' => (int) $row->nhl_game_id, 'date' => $row->game_date,
                    'matchup' => ($row->away_team_abbrev ?: $row->away_team_id).' @ '.($row->home_team_abbrev ?: $row->home_team_id),
                    'detail' => $finding['detail'], 'evidence' => $finding['evidence'],
                    'affected_records' => $finding['affected_records'],
                    'import_run_id' => data_get($readiness, 'source_repair.import_run_id'),
                    'verified_at' => data_get($readiness, 'source_repair.verified_at')];
            }
        }
        return array_values(array_map(function (array $group) use ($run): array {
            $group['game_count'] = count($group['game_ids']);
            $group['action'] = 'repair_sources';
            $group['run_id'] = (int) $run->id;
            return $group;
        }, $groups));
    }

    /** Persist one linked discovery per excluded game; replay never creates a second child. */
    public function begin(NhlPregameContextRun $run): void
    {
        if (! data_get($run->options, 'repair_sources') || data_get($run->options, 'source_repairs_complete')) {
            return;
        }
        $ids = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->whereJsonLength('readiness->source_blockers', '>', 0)->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            DB::transaction(function () use ($run, $id): void {
                $parent = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                if ($parent->status !== 'running') {
                    return;
                }
                $game = DB::table('nhl_pregame_context_run_games')->where('id', $id)->lockForUpdate()->first();
                $readiness = json_decode($game->readiness ?? '{}', true);
                if (isset($readiness['source_repair']['import_run_id'])) {
                    $child = NhlGameImportRun::find($readiness['source_repair']['import_run_id']);
                    if ($child?->status === 'queued' && ! isset($readiness['source_repair']['dispatched_at'])) {
                        $this->dispatchDiscovery($game, $child);
                    }
                    return;
                }
                $child = NhlGameImportRun::create(['action' => 'discover', 'mode' => 'date', 'status' => 'queued',
                    'start_date' => $game->game_date, 'end_date' => $game->game_date, 'date_count' => 1, 'queued_jobs' => 1,
                    'created_by' => $parent->created_by, 'payload' => ['auto_process' => true,
                        'pregame_repair_game_id' => (int) $game->nhl_game_id, 'pregame_repair_run_id' => $parent->id]]);
                $readiness['source_repair'] = ['import_run_id' => $child->id];
                DB::table('nhl_pregame_context_run_games')->where('id', $id)->update([
                    'readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                $this->dispatchDiscovery($game, $child);
            });
        }
    }

    /** Record queue handoff only after publication; interrupted handoff may safely replay the same child. */
    private function dispatchDiscovery(object $game, NhlGameImportRun $child): void
    {
        DB::afterCommit(function () use ($game, $child): void {
            NhlDiscoveryJob::dispatch($game->game_date, $game->game_date, $child->id);
            DB::table('nhl_pregame_context_run_games')->where('id', $game->id)
                ->update(['readiness->source_repair->dispatched_at' => now()->toIso8601String()]);
        });
    }

    /** Wait for canonical Full completion, then admit context using the repaired historical sources. */
    public function ready(NhlPregameContextRun $run): bool
    {
        if (! data_get($run->options, 'repair_sources') || data_get($run->options, 'source_repairs_complete')) {
            return true;
        }
        if ($run->status === 'completed' && (int) $run->total_games === 0) {
            return true;
        }
        $this->begin($run);
        $rows = $this->rows($run);
        if (collect($rows)->contains(fn ($row) => in_array($row['state'], ['queued', 'discovering', 'importing', 'paused'], true))) {
            return false;
        }
        $audit = collect($rows)->contains('imported', true) ? $this->audit($run) : [];
        $currentAudit = (int) data_get($run->options, 'source_audit_version') === self::AUDIT_VERSION;
        $remainingGaps = $currentAudit ? array_map(fn (array $issues): array => array_column($issues, 'detail'), $audit)
            : (collect($rows)->contains('imported', true) ? $this->gaps($run) : []);
        DB::transaction(function () use ($run, $rows, $remainingGaps, $audit, $currentAudit): void {
            $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($owner->status !== 'running') {
                return;
            }
            foreach ($rows as $row) {
                $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('nhl_game_id', $row['game_id'])->first();
                $readiness = json_decode($work->readiness ?? '{}', true);
                if ($row['imported'] && DB::table('nhl_game_summaries')->where('nhl_game_id', $row['game_id'])
                    ->distinct()->count('nhl_team_id') < 2) {
                    $row['imported'] = false;
                    $row['error'] = 'Full import finished without player summaries for both teams.';
                    $readiness['source_repair']['error'] = $row['error'];
                }
                if ($row['imported'] && isset($remainingGaps[$row['game_id']])) {
                    $row['imported'] = false;
                    $row['error'] = implode(' ', $remainingGaps[$row['game_id']]);
                    $readiness['source_repair']['error'] = $row['error'];
                }
                $readiness['source_repair']['original_diagnostics'] ??= $readiness['source_diagnostics'] ?? [];
                $readiness['source_diagnostics'] = $audit[$row['game_id']] ?? [];
                $readiness['source_repair']['verified_at'] = $currentAudit ? now()->toIso8601String() : null;
                $readiness['source_repair']['verified'] = $currentAudit ? $row['imported'] : null;
                $readiness['source_blockers'] = $row['imported'] ? [] : [$row['error']];
                DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->update([
                    'state' => $row['imported'] ? 'pending' : 'blocked', 'last_error' => $row['error'],
                    'readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }
            $blockedDays = 0;
            foreach ($owner->days()->get() as $day) {
                $ready = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                    ->where('game_date', $day->game_date)->where('state', '!=', 'blocked')->exists();
                $day->update(['league_state' => $ready ? 'pending' : 'complete', 'context_state' => $ready ? 'pending' : 'complete']);
                $blockedDays += $ready ? 0 : 1;
            }
            $owner->update(['options' => array_merge($owner->options ?? [], ['source_repairs_complete' => true,
                'source_blocked_days' => $blockedDays])]);
        });
        return $run->fresh()->status === 'running';
    }

    /** Relay parent maintenance controls only to its own linked import children. */
    public function control(NhlPregameContextRun $run, string $action): bool
    {
        $settled = true;
        $children = NhlGameImportRun::where('payload->pregame_repair_run_id', $run->id)->get();
        foreach ($children as $child) {
            $control = app(NhlGameImportRunControl::class);
            if ($action === 'pause' && in_array($child->status, ['queued', 'running'], true)) {
                $child = $control->pause($child->id);
            } elseif ($action === 'resume' && in_array($child->status, ['paused', 'pausing'], true)) {
                $child = $control->resume($child->id);
            } elseif ($action === 'cancel' && in_array($child->status, ['queued', 'running', 'paused', 'pausing', 'cancelling'], true)) {
                $child = $control->cancel($child->id);
            } elseif ($action === 'resume' && $child->status === 'completed' && ! data_get($child->payload, 'processing_started_at')) {
                app(DiscoveredGameProcessing::class)->start($child->id);
            }
            $settled = $settled && ! in_array($control->settledStatus($child), ['running', 'queued', 'pausing', 'cancelling'], true);
        }
        return $settled;
    }

    /** Read per-game source and context progress without starting work or modifying import records. */
    public function rows(NhlPregameContextRun $run): array
    {
        $games = DB::table('nhl_pregame_context_run_games as work')->join('nhl_games as game', 'game.nhl_game_id', '=', 'work.nhl_game_id')
            ->where('work.run_id', $run->id)->whereNotNull('work.readiness->source_repair')
            ->orderBy('work.game_date')->orderBy('work.nhl_game_id')->get(['work.*', 'game.home_team_id', 'game.away_team_id']);
        $children = NhlGameImportRun::where('payload->pregame_repair_run_id', $run->id)->get()->keyBy('id');
        $progress = DB::table('nhl_import_progress')->whereIn('run_id', $children->keys())
            ->selectRaw("run_id, COUNT(*) AS qty, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS finished,
                MIN(CASE WHEN status = 'running' THEN import_type ELSE NULL END) AS current_stage")
            ->groupBy('run_id')->get()->keyBy('run_id');
        $teams = DB::table('nhl_teams')->pluck('abbrev', 'nhl_id');
        $rows = [];
        foreach ($games as $game) {
            $readiness = json_decode($game->readiness ?? '{}', true);
            $child = $children->get(data_get($readiness, 'source_repair.import_run_id'));
            $imported = $child?->status === 'completed' && data_get($child->payload, 'post_process_enrichment_completed_at') !== null;
            $state = $game->state === 'complete' ? 'repaired' : ($imported ? 'building_context' : 'queued');
            $error = null;
            if ($child === null) {
                $state = 'failed';
                $error = 'The linked game import is missing. Retry this game.';
            } elseif (in_array($child->status, ['failed', 'cancelled'], true)) {
                $state = 'failed';
                $error = $child->last_error ?: 'Game import '.$child->status.'.';
            } elseif (in_array($child->status, ['pausing', 'paused', 'cancelling'], true)) {
                $state = 'paused';
            } elseif (! $imported && $child->status === 'completed') {
                if (! data_get($child->payload, 'processing_started_at') && (int) ($progress->get($child->id)?->qty ?? 0) > 0) {
                    $state = 'queued';
                } else {
                    $state = 'failed';
                    $error = 'Discovery did not produce a completed Full import for this game. Check source availability or overlapping imports.';
                }
            } elseif (! $imported && $child->status === 'running') {
                $state = data_get($child->payload, 'processing_started_at') ? 'importing' : 'discovering';
            }
            if ($imported && in_array($game->state, ['failed', 'blocked'], true) && data_get($run->options, 'source_repairs_complete')) {
                $state = 'failed';
                $error = $game->last_error;
            }
            $rows[] = ['game_id' => (int) $game->nhl_game_id, 'date' => $game->game_date,
                'matchup' => ($teams[$game->away_team_id] ?? $game->away_team_id).' @ '.($teams[$game->home_team_id] ?? $game->home_team_id),
                'import_run_id' => $child?->id, 'state' => $state, 'imported' => $imported, 'error' => $error,
                'completed_stages' => (int) ($progress->get($child?->id)?->finished ?? 0),
                'total_stages' => (int) ($progress->get($child?->id)?->qty ?? 0),
                'source_verified' => data_get($readiness, 'source_repair.verified'),
                'verified_at' => data_get($readiness, 'source_repair.verified_at'),
                'current_stage' => $progress->get($child?->id)?->current_stage
                    ?? (data_get($child?->payload, 'post_process_enrichment_started_at') && ! $imported ? 'enrichment' : null)];
        }
        return $rows;
    }
}
