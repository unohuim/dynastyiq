<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NhlPregameContextDataUnavailable;
use App\Exceptions\NhlPregameContextRunStopped;
use App\Jobs\CoordinateNhlPregameWorkstreamsJob;
use App\Jobs\WorkNhlPregameWorkstreamTaskJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\NhlPregameContextRunDay;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Durable, pilot-only goals and independent task admission over existing statistical storage. */
class NhlPregameWorkstreams
{
    public const AREAS = ['players' => 'Players', 'teams' => 'Teams', 'goalies' => 'Goalies',
        'league' => 'League averages', 'rankings' => 'Rankings', 'travel' => 'Travel'];
    private const GOALS = 'nhl_pregame_workstream_goals';
    private const TASKS = 'nhl_pregame_workstream_tasks';
    private const INVENTORY_ERROR = 'Workstream task inventory is incomplete. Start a fresh missing-context repair.';

    /** A rolling deployment can still inspect legacy work before the human runs migrations. */
    public function available(): bool
    {
        return Schema::hasTable(self::GOALS) && Schema::hasTable(self::TASKS);
    }

    /** Enrol explicit maintenance goals only for the unique approved historical pilot. */
    public function enrol(NhlModelRun $model): void
    {
        abort_unless($this->available(), 409, 'Run the Pregame workstream migrations before using area controls.');
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        abort_unless($pilot !== null && (int) $pilot->id === (int) $model->id, 409, 'Sep2026 pilot source is unavailable.');
        foreach (self::AREAS as $area => $name) {
            DB::table(self::GOALS)->insertOrIgnore(['model_run_id' => $model->id, 'area' => $area,
                'worker_limit' => 1, 'context_version' => NhlPregameContextBuilder::VERSION,
                'scope_hash' => $this->scopeHash($model),
                'status' => 'assessing', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Start missing-context maintenance without touching valid games or active legacy runs. */
    public function repair(
        NhlModelRun $model,
        ?int $userId = null,
        array $gameIds = [],
        ?int $replacesRunId = null,
        ?int $expectedRunId = null,
        bool $hygiene = false,
    ): NhlPregameContextRun {
        $this->enrol($model);
        $goals = DB::table(self::GOALS)->where('model_run_id', $model->id)->get();
        $dirty = $goals->whereNotNull('dirty_from')->min('dirty_from');
        $run = app(NhlPregameContextOrchestrator::class)->queueModelRepair($model, $userId, [
            'workstream_pipeline' => true, 'source_dirty_from' => $dirty,
            ...($hygiene ? ['hygiene_pipeline' => true] : []),
            'repair_sources' => $userId !== null && ! $hygiene,
            'source_audit_version' => $userId !== null && ! $hygiene ? NhlPregameSourceRepairs::AUDIT_VERSION : null,
            ...($replacesRunId === null ? [] : ['replaces_run_id' => $replacesRunId]),
            ...($expectedRunId === null ? [] : ['diagnosis_run_id' => $expectedRunId]),
            ...($gameIds === [] ? [] : ['game_ids' => $gameIds]),
            'goal_generations' => $goals->pluck('generation', 'area')->all(),
        ]);
        DB::table(self::GOALS)->where('model_run_id', $model->id)->update(['run_id' => $run->id,
            'status' => 'queued', 'last_error' => null, 'updated_at' => now()]);

        return $run;
    }

    /** Explicitly queue one verified game's existing recovery pathway without restarting active maintenance. */
    public function requestGameRepair(NhlModelRun $model, int $gameId, ?int $userId): NhlPregameContextRun
    {
        abort_unless((int) app(NhlSatPregameWorkspace::class)->pilot()?->id === (int) $model->id,
            409, 'The historical Pregame source changed. Refresh before recalculating.');
        return app(NhlSatPregameWorkspace::class)->healthCache()->lock('pregame-explicit-game-repair:'.$gameId, 30)
            ->block(1, function () use ($model, $gameId, $userId): NhlPregameContextRun {
                $progress = $this->gameRepairProgress($model, $gameId);
                $run = NhlPregameContextRun::latestForModel((int) $model->id);
                if (in_array($progress['status'], ['queued', 'running', 'completed'], true)) {
                    abort_if($run === null, 409, 'The calculation owner changed. Refresh this game.');
                    return $run;
                }
                abort_unless($progress['can_recalculate'], 409, $progress['reason'] ?? 'This game cannot be recalculated yet.');
                if ($run === null || ! in_array($run->status, ['queued', 'running', 'pausing', 'paused'], true)) {
                    return $this->repair($model, $userId, [$gameId], hygiene: true);
                }
                DB::transaction(function () use ($run, $gameId, $userId): void {
                    $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                    abort_unless($owner->status === 'running'
                        && (int) NhlPregameContextRun::latestForModel((int) $owner->model_run_id)?->id === (int) $owner->id,
                        409, 'Maintenance changed. Refresh this game before recalculating.');
                    $options = $owner->options ?? [];
                    $existing = $options['requested_game_repairs'][(string) $gameId] ?? null;
                    if ($existing === null || ($existing['status'] ?? 'queued') === 'failed') {
                        $options['requested_game_repairs'][(string) $gameId] = [
                            'status' => 'queued', 'requested_at' => now()->toIso8601String(), 'requested_by' => $userId];
                    }
                    $owner->update(['options' => $options]);
                    DB::afterCommit(fn () => CoordinateNhlPregameWorkstreamsJob::dispatch((int) $owner->model_run_id));
                });
                return $run->fresh();
            });
    }

    /** Read only this game's current checkpoints and its date prerequisite; never assess or dispatch. */
    public function gameRepairProgress(NhlModelRun $model, int $gameId): array
    {
        $run = NhlPregameContextRun::latestForModel((int) $model->id);
        $base = ['run_id' => $run?->id, 'status' => 'ready', 'can_recalculate' => true,
            'phase' => 'Ready to recalculate', 'completed_tasks' => 0, 'total_tasks' => 0,
            'workers' => 0, 'progress' => null, 'last_activity_at' => null, 'reason' => null];
        if (! $this->available()) {
            return [...$base, 'status' => 'unavailable', 'can_recalculate' => false, 'phase' => 'Calculation unavailable', 'reason' => 'Pregame workstream storage is unavailable.'];
        }
        $season = DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('season_id');
        if (! in_array((string) $season, $model->pregameContextSeasonIds(), true)) {
            return [...$base, 'status' => 'unavailable', 'can_recalculate' => false,
                'phase' => 'Different source ownership',
                'reason' => 'This game is outside the historical Pregame source. Its source ownership is retained.'];
        }
        $work = $run === null ? null : DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->where('nhl_game_id', $gameId)->first();
        $changed = app(NhlTierOneHealth::class)->cache()->get('pregame-dependency-change:'.$gameId);
        if ($work?->state === 'complete' && $work->snapshot_completed_at !== null && $work->comparisons_completed_at !== null
            && ($changed === null || \Carbon\CarbonImmutable::parse($work->comparisons_completed_at)->gt(\Carbon\CarbonImmutable::parse($changed)))) {
            return [...$base, 'status' => 'completed', 'can_recalculate' => false,
                'phase' => 'Pregame context and comparisons saved', 'last_activity_at' => $work->updated_at === null ? null
                    : \Carbon\CarbonImmutable::parse($work->updated_at, 'UTC')->toIso8601String()];
        }
        if ($run === null || ! in_array($run->status, ['queued', 'running', 'pausing', 'paused'], true)) {
            if ($run?->status === 'failed') {
                return [...$base, 'status' => 'failed', 'phase' => 'Calculation failed', 'reason' => $run->last_error ?? 'The calculation owner failed. Retry this game.'];
            }
            $request = data_get($run?->options, 'requested_game_repairs.'.$gameId);
            if (($request['status'] ?? null) === 'failed') {
                return [...$base, 'status' => 'failed', 'phase' => 'Calculation admission failed', 'reason' => $request['error'] ?? 'Calculation admission failed.'];
            }
            return $work?->state === 'failed' ? [...$base, 'status' => 'failed', 'phase' => 'Calculation failed', 'reason' => $work->last_error] : $base;
        }
        if (in_array($run->status, ['pausing', 'paused'], true) || ! data_get($run->options, 'workstream_pipeline')) {
            return [...$base, 'status' => 'paused', 'can_recalculate' => false,
                'phase' => 'Existing maintenance needs attention',
                'reason' => 'Resume or finish the existing maintenance before recalculating this game.'];
        }
        if ($run->status === 'queued' || ! data_get($run->options, 'workstream_seeded')) {
            $selected = data_get($run->options, 'game_ids', []);
            if ($selected !== [] && ! in_array($gameId, array_map('intval', $selected), true)) {
                return [...$base, 'can_recalculate' => false, 'phase' => 'Waiting for existing maintenance',
                    'reason' => 'This game is outside active maintenance. Finish or stop that maintenance first.'];
            }
            return [...$base, 'status' => 'queued', 'can_recalculate' => false, 'phase' => 'Preparing maintenance tasks'];
        }
        if ($work === null) {
            return [...$base, 'can_recalculate' => false, 'phase' => 'Waiting for existing maintenance',
                'reason' => 'This game is outside active maintenance. Finish or stop that maintenance first.'];
        }
        $tasks = DB::table(self::TASKS)->where(self::TASKS.'.run_id', $run->id)
            ->join('nhl_pregame_context_run_days as day', 'day.id', '=', self::TASKS.'.run_day_id')
            ->join(self::GOALS.' as goal', 'goal.id', '=', self::TASKS.'.goal_id')
            ->where(fn ($query) => $query->where(self::TASKS.'.nhl_game_id', $gameId)
                ->orWhere(fn ($date) => $date->whereNull(self::TASKS.'.nhl_game_id')->where(self::TASKS.'.kind', 'date')
                    ->whereDate('day.game_date', $work->game_date)->whereNotIn(self::TASKS.'.state', ['complete', 'blocked'])))
            ->orderBy(self::TASKS.'.id')->limit(20)->get([self::TASKS.'.*', 'goal.area', 'goal.worker_limit']);
        $working = $tasks->filter(fn ($task) => $task->state === 'working' && $task->lease_expires_at > now()->toDateTimeString());
        $claimed = $tasks->whereIn('state', ['working', 'claimed'])->isNotEmpty();
        $request = data_get($run->options, 'requested_game_repairs.'.$gameId);
        $requested = $request !== null && ($request['status'] ?? 'queued') === 'queued';
        $readiness = json_decode($work->readiness ?? '{}', true);
        $recovering = ! empty($readiness['source_recovery']['pending']);
        $failed = $tasks->first(fn ($task) => $task->state === 'failed'
            || $recovering && $task->kind === 'reference' && $task->state === 'blocked');
        $pending = $tasks->whereIn('state', ['pending', 'claimed', 'working'])->isNotEmpty();
        $unallocated = $tasks->where('state', 'pending');
        $unallocated = $unallocated->isNotEmpty() && $unallocated->every(fn ($task) => (int) $task->worker_limit === 0);
        $lastActivity = $tasks->max('updated_at') ?? $work->updated_at;
        if ($requested && strtotime($request['requested_at']) > strtotime($lastActivity ?? '1970-01-01')) {
            $lastActivity = $request['requested_at'];
        }
        $status = $requested ? 'queued' : ($working->isNotEmpty() ? 'running'
            : ($failed || $work->state === 'failed' || ($request['status'] ?? null) === 'failed' ? 'failed' : ($pending ? 'queued' : 'ready')));
        return [...$base, 'status' => $status, 'can_recalculate' => in_array($status, ['ready', 'failed'], true) && ! $claimed,
            'phase' => $requested ? 'Waiting for recovery admission' : ($recovering && empty($readiness['source_recovery']['references_ready'])
                ? 'Preparing league comparisons' : ($status === 'ready' ? 'Ready to recalculate' : 'Calculating pregame values')),
            'completed_tasks' => $requested ? 0 : $tasks->where('state', 'complete')->count(), 'total_tasks' => $requested ? 0 : $tasks->count(),
            'workers' => $working->count(), 'progress' => $requested ? null : data_get($readiness, 'source_recovery.league.progress'),
            'last_activity_at' => $lastActivity === null ? null : \Carbon\CarbonImmutable::parse($lastActivity, 'UTC')->toIso8601String(),
            'reason' => $status === 'failed' ? ($request['error'] ?? $failed?->last_error ?? $work->last_error ?? 'Inspect this game’s failed calculation.')
                : ($unallocated ? 'Worker allocation is 0 for the pending work. Increase its allocation in Tier 3 to continue.' : null)];
    }

    /** Identify older pilot area repairs which cannot adopt the corrected source audit by resuming. */
    public static function isOutdatedRepair(NhlPregameContextRun $run): bool
    {
        return in_array($run->status, ['queued', 'running', 'pausing', 'paused', 'failed'], true)
            && $run->created_by !== null
            && data_get($run->options, 'trigger') === 'manual_repair'
            && (bool) data_get($run->options, 'workstream_pipeline')
            && (! data_get($run->options, 'repair_sources') || (int) data_get($run->options, 'source_audit_version') < NhlPregameSourceRepairs::AUDIT_VERSION);
    }

    /** Replace only the explicitly confirmed outdated pilot run, retaining its committed data and history. */
    public function replaceOutdated(NhlModelRun $model, int $expectedRunId, int $userId): NhlPregameContextRun
    {
        abort_unless($this->available(), 409, 'Run the Pregame workstream migrations before replacing a repair.');
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        abort_unless($pilot !== null && (int) $pilot->id === (int) $model->id, 409, 'Sep2026 pilot source is unavailable.');
        $lock = Cache::lock('pregame-replace-outdated:'.$model->id, 120);
        abort_unless($lock->get(), 409, 'A replacement is already being requested. Refresh the current run status.');
        try {
            $run = NhlPregameContextRun::latestForModel((int) $model->id);
            if ($run !== null && (int) data_get($run->options, 'replaces_run_id') === $expectedRunId) {
                return $run;
            }
            abort_unless($run !== null && (int) $run->id === $expectedRunId, 409, 'The current run changed. Review it before confirming replacement.');
            abort_unless(self::isOutdatedRepair($run), 409, 'This run does not require replacement. Refresh its status before continuing.');
            if (in_array($run->status, ['queued', 'running', 'pausing', 'paused'], true)) {
                // Commit Stop before child cleanup; never hold a parent transaction across the replacement.
                $this->requestStop($run);
            }
            return $this->repair($model, $userId, [], $expectedRunId);
        } finally {
            $lock->release();
        }
    }

    /** Live limits change future admissions; claimed work finishes its bounded page. */
    public function allocate(NhlModelRun $model, array $limits): void
    {
        if (array_diff(array_keys(self::AREAS), array_keys($limits)) !== [] || array_diff(array_keys($limits), array_keys(self::AREAS)) !== []
            || collect($limits)->contains(fn ($value): bool => ! is_int($value) || $value < 0 || $value > 25) || array_sum($limits) > 25) {
            throw ValidationException::withMessages(['areas' => 'Set all six area limits from 0 to 25, with at most 25 total workers.']);
        }
        $this->enrol($model);
        DB::transaction(function () use ($model, $limits): void {
            DB::table(self::GOALS)->where('model_run_id', $model->id)->orderBy('id')->lockForUpdate()->get(['id']);
            foreach (self::AREAS as $area => $name) {
                DB::table(self::GOALS)->where('model_run_id', $model->id)->where('area', $area)
                    ->update(['worker_limit' => $limits[$area], 'updated_at' => now()]);
            }
        });
        CoordinateNhlPregameWorkstreamsJob::dispatch((int) $model->id);
    }

    /** Opt the existing pilot goals into persistent, newest-first metric maintenance. */
    public function configureHygiene(NhlModelRun $model, array $limits, bool $start = false): void
    {
        $this->allocate($model, $limits);
        $latest = NhlPregameContextRun::latestForModel((int) $model->id);
        DB::transaction(function () use ($model, $latest, $limits, $start): void {
            $locked = NhlModelRun::whereKey($model->id)->lockForUpdate()->firstOrFail();
            $config = $locked->run_config ?? [];
            $config['pregame_hygiene'] = ['enabled' => true, 'version' => NhlPregameHygiene::VERSION];
            if ($start && array_sum($limits) > 0 && $latest?->status === 'stopped') {
                $config['pregame_hygiene']['restart_after_run_id'] = (int) $latest->id;
                $config['pregame_hygiene']['restart_after_run_updated_at'] = $latest->updated_at?->format('Y-m-d H:i:s.u');
            }
            // Operational allocation is not a new statistical model revision.
            $locked->timestamps = false;
            $locked->update(['run_config' => $config]);
        });
        if (array_sum($limits) > 0) {
            app(NhlSatPregameWorkspace::class)->queueHealthRefresh($model);
        }
        if ($start && array_sum($limits) > 0 && $latest !== null && data_get($latest->options, 'workstream_pipeline')
            && in_array($latest->status, ['paused', 'pausing'], true)) {
            $this->resume($latest);
        } elseif ($start && $latest?->status === 'stopped') {
            $this->maintainHygiene($model);
        }
    }

    /** Select bounded repair candidates from prepared evidence, retaining legacy work and source ownership. */
    private function maintainHygiene(NhlModelRun $model): void
    {
        $allGoals = DB::table(self::GOALS)->where('model_run_id', $model->id)->get();
        $goals = $allGoals->where('worker_limit', '>', 0);
        if ($goals->isEmpty()) {
            return;
        }
        $workspace = app(NhlSatPregameWorkspace::class);
        $cache = $workspace->healthCache();
        $saved = $cache->get($workspace->healthKey($model), []);
        $workspace->queueHealthRefresh($model);
        $partial = $cache->get($workspace->healthKey($model).':hygiene');
        $evidence = is_array($partial) && ($partial['checked_at'] ?? '') > ($saved['counts_checked_at'] ?? '')
            ? $partial : data_get($saved, 'data_health.hygiene');
        if (! is_array($evidence) || ($evidence['version'] ?? null) !== NhlPregameHygiene::VERSION) {
            return;
        }
        $enabled = $goals->pluck('area')->all();
        $generation = sha1(json_encode([$allGoals->sortBy('area')->pluck('generation', 'area')->all(),
            app(NhlPregameDependencies::class)->generation()], JSON_THROW_ON_ERROR));
        $selected = [];
        $attempts = [];
        $hasCandidates = false;
        $dependencyRepairs = app(NhlPregameDependencies::class)->repairCandidates($model, $enabled);
        foreach (collect([...$dependencyRepairs, ...($evidence['repairs'] ?? [])])
            ->unique(fn ($candidate): string => $candidate['source_model_id'].'|'.$candidate['game_id'])
            ->sortByDesc(fn ($candidate): string => $candidate['date'].'|'.$candidate['game_id']) as $candidate) {
            if ((int) $candidate['source_model_id'] !== (int) $model->id || array_intersect($enabled, array_keys($candidate['areas'])) === []) {
                continue;
            }
            $hasCandidates = true;
            $key = 'pregame-hygiene-attempt:'.$model->id.':'.$candidate['game_id'].':'.$generation;
            $prior = $cache->get($key, []);
            if (($prior['attempts'] ?? 0) >= 3 || ($prior['queued_at'] ?? '') > now()->subMinutes(15)->toIso8601String()) {
                continue;
            }
            $selected[] = (int) $candidate['game_id'];
            $attempts[$key] = (int) ($prior['attempts'] ?? 0) + 1;
            if (count($selected) === 10) {
                break;
            }
        }
        if ($selected === []) {
            $key = 'pregame-hygiene-dirty:'.$model->id.':'.$generation;
            $prior = $cache->get($key, []);
            if (! app(NhlPregameDependencies::class)->available() && ! $hasCandidates && $goals->contains(fn ($goal): bool => $goal->dirty_from !== null)
                && ($prior['attempts'] ?? 0) < 3 && ($prior['queued_at'] ?? '') <= now()->subMinutes(15)->toIso8601String()) {
                $this->repair($model, hygiene: true);
                $cache->put($key, ['attempts' => (int) ($prior['attempts'] ?? 0) + 1,
                    'queued_at' => now()->toIso8601String()], now()->addDays(30));
            }
            return;
        }
        $this->repair($model, gameIds: $selected, hygiene: true);
        foreach ($attempts as $key => $attempt) {
            $cache->put($key, ['attempts' => $attempt, 'queued_at' => now()->toIso8601String()], now()->addDays(30));
        }
    }

    /** A later Stop/update revokes the earlier explicit restart permission. */
    private function hygieneRestartAuthorized(NhlModelRun $model, NhlPregameContextRun $run): bool
    {
        return (int) data_get($model->run_config, 'pregame_hygiene.restart_after_run_id') === (int) $run->id
            && data_get($model->run_config, 'pregame_hygiene.restart_after_run_updated_at') === $run->updated_at?->format('Y-m-d H:i:s.u');
    }

    /** Materialize small independently owned tasks after existing source preflight. */
    public function seed(NhlPregameContextRun $run): void
    {
        if (! in_array($run->status, ['running', 'completed'], true) || data_get($run->options, 'workstream_seeded')
            || (int) NhlPregameContextRun::latestForModel((int) $run->model_run_id)?->id !== (int) $run->id) {
            return;
        }
        $model = NhlModelRun::findOrFail($run->model_run_id);
        $this->enrol($model);
        if (! app(NhlPregameSourceRepairs::class)->ready($run)) {
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $model->id);
            return;
        }
        $run->refresh();
        $goals = DB::table(self::GOALS)->where('model_run_id', $model->id)->pluck('id', 'area');
        $days = DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->pluck('id', 'game_date');
        $games = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->orderBy('id');
        $games->chunkById(100, function ($rows) use ($run, $goals, $days): void {
            $tasks = [];
            foreach ($rows as $game) {
                foreach (['teams', 'players', 'goalies', 'travel', 'rankings'] as $area) {
                    $tasks[] = ['goal_id' => $goals[$area], 'run_id' => $run->id, 'run_day_id' => $days[$game->game_date],
                        'nhl_game_id' => $game->nhl_game_id, 'unit_key' => 'game:'.$game->nhl_game_id, 'kind' => 'game',
                        'state' => $game->state === 'blocked' ? 'blocked' : 'pending', 'last_error' => $game->last_error,
                        'created_at' => now(), 'updated_at' => now()];
                }
            }
            DB::table(self::TASKS)->insertOrIgnore($tasks);
        });
        foreach ($days as $date => $dayId) {
            $ready = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('game_date', $date)->where('state', '!=', 'blocked')->exists();
            foreach (['league' => 'date', 'rankings' => 'cleanup'] as $area => $kind) {
                DB::table(self::TASKS)->insertOrIgnore(['goal_id' => $goals[$area], 'run_id' => $run->id, 'run_day_id' => $dayId,
                    'unit_key' => $kind.':'.$date, 'kind' => $kind,
                    'state' => $ready ? 'pending' : ($kind === 'cleanup' ? 'complete' : 'blocked'),
                    'last_error' => $ready ? null : 'All selected games on this date need source data.',
                    'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table(self::GOALS)->where('model_run_id', $model->id)->update(['run_id' => $run->id, 'updated_at' => now()]);
        $run->update(['options' => array_merge($run->options ?? [], ['workstream_seeded' => true])]);
        CoordinateNhlPregameWorkstreamsJob::dispatch((int) $model->id);
    }

    /** Reconcile enrolled goals periodically, including worker loss and newly committed sources. */
    public function tick(): void
    {
        if (! $this->available()) {
            return;
        }
        foreach (DB::table(self::GOALS)->distinct()->pluck('model_run_id') as $id) {
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $id);
        }
    }

    /** Invalidate dependent historical cutoffs after committed source changes; never dispatch per player. */
    public function sourcesChanged(string $season, ?string $from = null): void
    {
        if (! $this->available()) {
            return;
        }
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        if ($pilot === null || ! in_array($season, $pilot->pregameContextSeasonIds(), true)) {
            return;
        }
        if (data_get($pilot->run_config, 'pregame_hygiene.enabled') && app(NhlPregameDependencies::class)->available()) {
            // Exact import notifications invalidate manifests; season-cache refreshes merely wake assessment.
            app(NhlSatPregameWorkspace::class)->queueHealthRefresh($pilot);
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $pilot->id);

            return;
        }
        $from ??= substr($season, 0, 4).'-09-01 00:00:00';
        DB::update('UPDATE '.self::GOALS.' SET dirty_from = CASE WHEN dirty_from IS NULL OR dirty_from > ? THEN ? ELSE dirty_from END,
            generation = generation + 1, status = ?, updated_at = ? WHERE model_run_id = ?', [$from, $from, 'outdated', now(), $pilot->id]);
        if (DB::table(self::GOALS)->where('model_run_id', $pilot->id)->exists()) {
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $pilot->id);
        }
    }

    /** Claim only ready tasks within each live area limit, preserving legacy processing ownership. */
    public function coordinate(int $modelId): void
    {
        if (! $this->available()) {
            return;
        }
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        if ($pilot === null || (int) $pilot->id !== $modelId) {
            return;
        }
        $lock = Cache::lock('pregame-goal-coordinate:'.$modelId, 120);
        if (! $lock->get()) {
            return;
        }
        try {
            $definition = DB::table(self::GOALS)->where('model_run_id', $modelId)->first();
            if ($definition !== null && ($definition->scope_hash !== $this->scopeHash($pilot)
                || $definition->context_version !== NhlPregameContextBuilder::VERSION)) {
                $seasons = $pilot->pregameContextSeasonIds();
                if ($seasons !== []) {
                    $this->sourcesChanged($seasons[0]);
                }
                DB::table(self::GOALS)->where('model_run_id', $modelId)->update([
                    'scope_hash' => $this->scopeHash($pilot), 'context_version' => NhlPregameContextBuilder::VERSION]);
            }
            $run = NhlPregameContextRun::latestForModel($modelId);
            if ($run === null || ! data_get($run->options, 'workstream_pipeline')) {
                if ($run !== null && in_array($run->status, ['queued', 'running', 'pausing', 'paused'], true)) {
                    return;
                }
                if (($run?->status !== 'stopped' || $this->hygieneRestartAuthorized($pilot, $run))
                    && data_get($pilot->run_config, 'pregame_hygiene.enabled')) {
                    $this->maintainHygiene($pilot);
                    return;
                }
                if ($run?->status !== 'stopped' && DB::table(self::GOALS)->where('model_run_id', $modelId)
                    ->where(fn ($goal) => $goal->whereNotNull('dirty_from')->orWhereNull('run_id'))->exists()) {
                    $this->repair($pilot);
                }
                return;
            }
            if ($run->status === 'queued') {
                return;
            }
            if ($run->status === 'stopped') {
                if ($this->hygieneRestartAuthorized($pilot, $run)) {
                    $this->maintainHygiene($pilot);
                    return;
                }
                $this->stop($run);
                $this->refreshGoals($run);
                return;
            }
            if (! data_get($run->options, 'workstream_seeded') && data_get($run->options, 'repair_sources')) {
                $sources = app(NhlPregameSourceRepairs::class);
                if (in_array($run->status, ['pausing', 'paused'], true)) {
                    if ($sources->control($run, 'pause') && $run->status === 'pausing') {
                        $run->update(['status' => 'paused']);
                    }
                    return;
                }
                if ($run->status === 'running' && ! $sources->ready($run)) {
                    return;
                }
                $run->refresh();
            }
            if (! data_get($run->options, 'workstream_seeded')) {
                $this->seed($run);
            }
            $expected = $this->expectedTaskCount($run);
            if ($this->tasks($run)->count() !== $expected) {
                $run->update(['status' => 'failed', 'last_error' => self::INVENTORY_ERROR,
                    'options' => array_merge($run->options ?? [], ['workstream_inventory_failed' => true])]);
                $this->refreshGoals($run->fresh());
                return;
            }
            $this->recoverInventoryCountFailure($run);
            $this->recover($run);
            if ($run->status === 'pausing' && ! $this->tasks($run)->whereIn('state', ['claimed', 'working'])->exists()) {
                $run->update(['status' => 'paused']);
            }
            if (in_array($run->status, ['running', 'pausing'], true)) {
                if ($run->status === 'running') {
                    $this->recheckVerifiedSources($run);
                }
                $this->blockDependents($run);
                if ($run->status === 'running') {
                    foreach (DB::table(self::GOALS)->where('model_run_id', $modelId)->orderBy('id')->get() as $goal) {
                        $newestFirst = data_get($run->options, 'hygiene_pipeline') || data_get($pilot->run_config, 'pregame_hygiene.enabled');
                        $deliveries = DB::transaction(function () use ($goal, $run, $newestFirst, $pilot): array {
                            if (! NhlPregameContextRun::whereKey($run->id)->where('status', 'running')->exists()) {
                                return [];
                            }
                            $current = DB::table(self::GOALS)->where('id', $goal->id)->lockForUpdate()->first();
                            $active = DB::table(self::TASKS)->where('goal_id', $goal->id)->where('run_id', $run->id)
                                ->whereIn('state', ['claimed', 'working'])->count();
                            $slots = max(0, (int) $current->worker_limit - $active);
                            $deliveries = [];
                            $ready = $this->ready($run, $goal);
                            if ($goal->area === 'league') {
                                $ready->orderByRaw("CASE WHEN t.kind = 'reference' THEN 0 WHEN t.kind = 'date' AND t.run_day_id IN
                                    (SELECT run_day_id FROM ".self::TASKS." WHERE run_id = ? AND kind = 'reference' AND state = 'pending') THEN 1 ELSE 2 END", [$run->id]);
                            }
                            if (data_get($pilot->run_config, 'prepared_prediction_inputs.build_enabled')
                                && app(NhlPreparedPredictionInputs::class)->testSeasonRequested($pilot)
                                && $pilot->target_season_id !== null && in_array($goal->area, ['league', 'rankings'], true)) {
                                $ready->orderByRaw('CASE WHEN EXISTS (SELECT 1 FROM nhl_pregame_context_run_games AS pilot_game '
                                    .'JOIN nhl_games AS target ON target.nhl_game_id = pilot_game.nhl_game_id '
                                    .'JOIN nhl_pregame_context_run_days AS priority_day ON priority_day.id = t.run_day_id '
                                    .'WHERE pilot_game.run_id = t.run_id AND priority_day.run_id = t.run_id '
                                    .'AND pilot_game.game_date = priority_day.game_date '
                                    .'AND target.season_id = ?) THEN 0 ELSE 1 END', [$pilot->target_season_id]);
                            }
                            if ($newestFirst) {
                                $ready->orderByDesc(DB::table('nhl_pregame_context_run_days as priority_day')
                                    ->whereColumn('priority_day.id', 't.run_day_id')->select('priority_day.game_date'));
                            }
                            foreach ($ready->orderBy('t.id')->limit($slots)->lockForUpdate()->get('t.*') as $task) {
                                if ($task->kind === 'reference' && $this->tasks($run)->where('run_day_id', $task->run_day_id)
                                    ->whereIn('state', ['claimed', 'working'])->exists()) {
                                    continue;
                                }
                                $token = (string) Str::uuid();
                                DB::table(self::TASKS)->where('id', $task->id)->update(['state' => 'claimed', 'claim_token' => $token,
                                    'lease_expires_at' => now()->addMinutes(30), 'attempts' => DB::raw('attempts + 1'), 'updated_at' => now()]);
                                $deliveries[] = [$task->id, $token];
                            }
                            return $deliveries;
                        });
                        foreach ($deliveries as [$id, $token]) {
                            WorkNhlPregameWorkstreamTaskJob::dispatch((int) $id, $token);
                        }
                    }
                }
                $this->finishRun($run);
            }
            $this->refreshGoals($run->fresh());
            $changed = DB::table(self::GOALS)->where('model_run_id', $modelId)->whereNotNull('dirty_from')->where('worker_limit', '>', 0)->get()
                ->contains(fn ($goal): bool => (int) $goal->generation !== (int) data_get($run->options, 'goal_generations.'.$goal->area, -1));
            if (in_array($run->fresh()->status, ['completed', 'failed'], true)) {
                if (data_get($pilot->run_config, 'pregame_hygiene.enabled')) {
                    $this->maintainHygiene($pilot);
                } elseif ($changed) {
                    $this->repair($pilot);
                }
            }
        } finally {
            $lock->release();
        }
    }

    /** Count original units plus explicitly isolated source-recovery populations. */
    private function expectedTaskCount(NhlPregameContextRun $run): int
    {
        return 5 * (int) $run->total_games + 2 * $run->days()->count()
            + $this->tasks($run)->where('kind', 'reference')->count();
    }

    /** Recover only an intact latest pilot run falsely failed by inventory counting, preserving all task checkpoints. */
    private function recoverInventoryCountFailure(NhlPregameContextRun $run): void
    {
        if ($run->status !== 'failed' || $run->last_error !== self::INVENTORY_ERROR
            || ! data_get($run->options, 'workstream_inventory_failed') || ! data_get($run->options, 'workstream_seeded')) {
            return;
        }
        $recovered = DB::transaction(function () use ($run): bool {
            $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($owner->status !== 'failed' || $owner->last_error !== self::INVENTORY_ERROR
                || ! data_get($owner->options, 'workstream_inventory_failed')
                || (int) NhlPregameContextRun::latestForModel((int) $owner->model_run_id)?->id !== (int) $owner->id
                || $this->tasks($owner)->count() !== $this->expectedTaskCount($owner)
                || $this->tasks($owner)->whereIn('state', ['failed', 'stopped'])->exists()
                || $owner->games()->whereIn('state', ['failed', 'stopped'])->exists()) {
                return false;
            }
            $options = $owner->options;
            unset($options['workstream_inventory_failed']);
            $owner->update(['status' => 'running', 'last_error' => null, 'options' => $options]);

            return true;
        });
        $run->refresh();
        if ($recovered) {
            app(NhlSatPregameWorkspace::class)->afterMaintenance((int) $run->model_run_id);
        }
    }

    /** Reassess a bounded set of legacy exclusions after upstream verification, without restarting the run. */
    public function recheckVerifiedSources(NhlPregameContextRun $run): int
    {
        $pilot = app(NhlSatPregameWorkspace::class)->pilot();
        if ($pilot === null || (int) $pilot->id !== (int) $run->model_run_id || $run->fresh()->status !== 'running'
            || ! data_get($run->options, 'workstream_seeded') || ! data_get($run->options, 'workstream_pipeline')
            || (int) NhlPregameContextRun::latestForModel((int) $pilot->id)?->id !== (int) $run->id) {
            return 0;
        }
        $one = app(NhlTierOneHealth::class);
        $two = app(NhlTierTwoFactHealth::class);
        $dependencies = app(NhlPregameDependencies::class);
        $assessments = [];
        $admitted = 0;
        $requests = array_filter(data_get($run->fresh()->options, 'requested_game_repairs', []),
            fn (array $request): bool => ($request['status'] ?? 'queued') === 'queued');
        $requestedIds = array_map('intval', array_keys($requests));
        $blocked = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->where(fn ($query) => $query->where(fn ($automatic) => $automatic->where('state', 'blocked')->where('updated_at', '<', now()->subMinute()))
                ->orWhereIn('nhl_game_id', $requestedIds))
            ->orderByRaw($requestedIds === [] ? 'id ASC' : 'CASE WHEN nhl_game_id IN ('.implode(',', $requestedIds).') THEN 0 ELSE 1 END')
            ->orderBy('updated_at')->orderBy('id')->limit(4)->get();
        foreach ($blocked as $work) {
            $requested = isset($requests[(string) $work->nhl_game_id]);
            DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->where('state', 'blocked')
                ->update(['updated_at' => now()]);
            $game = DB::table('nhl_games')->where('nhl_game_id', $work->nhl_game_id)->first();
            if ($game === null || ! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
                if ($requested) {
                    $this->failRequestedGameRepair($run, (int) $work->nhl_game_id, 'The completed game is no longer available for calculation.');
                }
                continue;
            }
            $season = (string) $game->season_id;
            $assessments[$season] ??= [
                $one->cache()->get($one->key($season, 2), []),
                $two->cache()->get($two->key($season, 2), []),
            ];
            [$sources, $facts] = $assessments[$season];
            $changed = $one->cache()->get('pregame-dependency-change:'.$work->nhl_game_id);
            $verified = true;
            foreach (NhlTierOneHealth::SOURCES as $source) {
                $verified = $verified && $dependencies->verified($sources['rows'][$work->nhl_game_id]['sources'][$source] ?? null, $changed);
            }
            foreach (NhlTierTwoFactHealth::TYPES as $fact) {
                $verified = $verified && $dependencies->verified($facts['rows'][$work->nhl_game_id][$fact] ?? null, $changed);
                if (in_array($two->repairState((int) $work->nhl_game_id, $fact)['status'] ?? null, ['queued', 'running'], true)) {
                    $verified = false;
                }
            }
            $token = hash('sha256', 'source-recovery-v1|'.$work->nhl_game_id.'|'.($changed ?? 'legacy'));
            $readiness = json_decode($work->readiness ?? '{}', true);
            if (! $verified) {
                if ($requested) {
                    $this->failRequestedGameRepair($run, (int) $work->nhl_game_id, 'Tier 1 or Tier 2 verification changed. Refresh and repair those prerequisites first.');
                }
                continue;
            }
            if ((! $requested && ($readiness['source_recovery']['token'] ?? null) === $token)
                || in_array($one->cache()->get('nhl-tier-one-repair:'.$work->nhl_game_id)['status'] ?? null, ['queued', 'running'], true)
                || DB::table('nhl_import_progress')->where('game_id', (string) $work->nhl_game_id)->where('status', 'running')->exists()) {
                continue;
            }
            $audit = app(NhlPregameSourceRepairs::class)->auditGames(collect([$game]));
            if ($audit !== []) {
                if ($requested) {
                    $this->failRequestedGameRepair($run, (int) $work->nhl_game_id,
                        (string) data_get($audit, $work->nhl_game_id.'.0.detail', 'The source readiness audit still needs attention. Inspect this game’s Tier 1 and Tier 2 findings.'));
                }
                continue;
            }
            $admitted += DB::transaction(function () use ($run, $work, $token, $one, $changed, $requested): int {
                $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                $current = DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->lockForUpdate()->first();
                $day = NhlPregameContextRunDay::where('run_id', $run->id)->whereDate('game_date', $work->game_date)->firstOrFail();
                if ($owner->status !== 'running' || (! $requested && $current->state !== 'blocked')
                    || (int) NhlPregameContextRun::latestForModel((int) $run->model_run_id)?->id !== (int) $run->id
                    || $one->cache()->get('pregame-dependency-change:'.$work->nhl_game_id) !== $changed
                    || $this->tasks($run)->where('run_day_id', $day->id)->whereIn('state', ['claimed', 'working'])->exists()) {
                    return 0;
                }
                $request = data_get($owner->options, 'requested_game_repairs.'.$work->nhl_game_id);
                if ($requested && $current->state === 'complete' && $current->snapshot_completed_at !== null
                    && $current->comparisons_completed_at !== null && $request !== null
                    && strtotime($current->comparisons_completed_at) >= strtotime($request['requested_at'])
                    && ($changed === null || \Carbon\CarbonImmutable::parse($current->comparisons_completed_at)->gt(\Carbon\CarbonImmutable::parse($changed)))) {
                    $options = $owner->options ?? [];
                    unset($options['requested_game_repairs'][(string) $work->nhl_game_id]);
                    $owner->update(['options' => $options]);
                    return 0;
                }
                $readiness = json_decode($current->readiness ?? '{}', true);
                if (! $requested && ($readiness['source_recovery']['token'] ?? null) === $token) {
                    return 0;
                }
                unset($readiness['comparison_progress'], $readiness['incomplete_player_ids']);
                $readiness['source_recovery'] = ['token' => $token, 'pending' => true, 'references_ready' => false,
                    'excluded_at_seed' => ! empty($readiness['source_blockers']) || ! empty($readiness['source_recovery']['excluded_at_seed']),
                    'original_error' => $work->last_error ?? data_get($readiness, 'source_recovery.original_error'), 'verified_at' => now()->toIso8601String(),
                    'league' => ['cursor' => 0, 'entity_cursor' => 0, 'seconds' => 0]];
                DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->update([
                    'state' => 'pending', 'readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                $this->tasks($run)->where('nhl_game_id', $work->nhl_game_id)->where('kind', 'game')->update([
                    'state' => 'blocked', 'cursor' => 0, 'completed_units' => 0, 'total_units' => null,
                    'attempts' => 0, 'claim_token' => null, 'lease_expires_at' => null,
                    'started_at' => null, 'completed_at' => null, 'server' => null, 'worker_pid' => null,
                    'last_error' => 'Waiting for verified source recovery references.', 'updated_at' => now()]);
                $league = DB::table(self::GOALS)->where('model_run_id', $run->model_run_id)->where('area', 'league')->value('id');
                DB::table(self::TASKS)->upsert([['run_id' => $run->id, 'goal_id' => $league, 'run_day_id' => $day->id,
                    'nhl_game_id' => $work->nhl_game_id, 'unit_key' => 'reference:'.$work->nhl_game_id, 'kind' => 'reference',
                    'state' => 'pending', 'cursor' => 0, 'completed_units' => 0, 'attempts' => 0,
                    'claim_token' => null, 'lease_expires_at' => null, 'last_error' => null, 'completed_at' => null,
                    'created_at' => now(), 'updated_at' => now()]], ['run_id', 'goal_id', 'unit_key'],
                    ['state', 'cursor', 'completed_units', 'attempts', 'claim_token', 'lease_expires_at', 'last_error', 'completed_at', 'updated_at']);
                $this->tasks($run)->where('run_day_id', $day->id)->where('kind', 'cleanup')->whereIn('state', ['blocked', 'complete'])
                    ->update(['state' => 'pending', 'last_error' => null, 'completed_at' => null, 'updated_at' => now()]);
                $day->update(['context_state' => 'pending', 'context_completed_at' => null]);
                if ($requested) {
                    $options = $owner->options ?? [];
                    unset($options['requested_game_repairs'][(string) $work->nhl_game_id]);
                    $owner->update(['options' => $options]);
                }
                if (! app(NhlPregameLeagueResults::class)->hasOriginalCutoffs($run, $day)) {
                    $this->tasks($run)->where('run_day_id', $day->id)->where('kind', 'date')->where('state', 'blocked')
                        ->update(['state' => 'complete', 'last_error' => null, 'completed_at' => now(), 'updated_at' => now()]);
                    $day->update(['league_state' => 'complete', 'league_completed_at' => now()]);
                }

                return 1;
            });
        }

        return $admitted;
    }

    /** Persist an explicit admission failure without retrying it or rewriting unrelated tasks. */
    private function failRequestedGameRepair(NhlPregameContextRun $run, int $gameId, string $error): void
    {
        DB::transaction(function () use ($run, $gameId, $error): void {
            $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $options = $owner->options ?? [];
            $request = $options['requested_game_repairs'][(string) $gameId] ?? null;
            if ($owner->status !== 'running' || $request === null || ($request['status'] ?? 'queued') !== 'queued') {
                return;
            }
            $options['requested_game_repairs'][(string) $gameId] = [...$request, 'status' => 'failed',
                'error' => mb_substr($error, 0, 500)];
            $owner->update(['options' => $options]);
        });
    }

    /** Read dependency-ready work without counting claimed jobs as executing workers. */
    private function ready(NhlPregameContextRun $run, object $goal): Builder
    {
        $query = DB::table(self::TASKS.' as t')->where('t.run_id', $run->id)->where('t.goal_id', $goal->id)->where('t.state', 'pending');
        if ($goal->area === 'league') {
            $query->where(fn ($tasks) => $tasks->where('t.kind', '<>', 'reference')->orWhereExists(
                fn ($date) => $date->selectRaw('1')->from(self::TASKS.' as original')->whereColumn('original.run_id', 't.run_id')
                    ->whereColumn('original.run_day_id', 't.run_day_id')->where('original.kind', 'date')->whereIn('original.state', ['complete', 'blocked'])));
        }
        if (in_array($goal->area, ['players', 'goalies', 'travel'], true)) {
            $query->whereExists(fn ($dep) => $dep->selectRaw('1')->from(self::TASKS.' as d')->join(self::GOALS.' as g', 'g.id', '=', 'd.goal_id')
                ->whereColumn('d.run_id', 't.run_id')->whereColumn('d.nhl_game_id', 't.nhl_game_id')->where('g.area', 'teams')->where('d.state', 'complete'));
        }
        if ($goal->area === 'rankings') {
            $query->whereNotExists(fn ($reference) => $reference->selectRaw('1')->from(self::TASKS.' as recovery')
                ->whereColumn('recovery.run_id', 't.run_id')->whereColumn('recovery.run_day_id', 't.run_day_id')
                ->where('recovery.kind', 'reference')->where('recovery.state', '<>', 'complete'));
            $query->where(function ($kinds): void {
                $kinds->where(function ($games): void {
                    $games->where('t.kind', 'game')->whereNotExists(fn ($dep) => $dep->selectRaw('1')->from(self::TASKS.' as d')
                        ->join(self::GOALS.' as g', 'g.id', '=', 'd.goal_id')->whereColumn('d.run_id', 't.run_id')
                        ->whereColumn('d.nhl_game_id', 't.nhl_game_id')->whereIn('g.area', ['teams', 'players', 'goalies', 'travel'])->where('d.state', '!=', 'complete'))
                        ->whereExists(fn ($dep) => $dep->selectRaw('1')->from(self::TASKS.' as d')->join(self::GOALS.' as g', 'g.id', '=', 'd.goal_id')
                            ->whereColumn('d.run_id', 't.run_id')->whereColumn('d.run_day_id', 't.run_day_id')->where('g.area', 'league')->where('d.state', 'complete')
                            ->where(fn ($reference) => $reference->where('d.kind', 'date')->orWhereColumn('d.nhl_game_id', 't.nhl_game_id')));
                })->orWhere(function ($cleanup): void {
                    $cleanup->where('t.kind', 'cleanup')->whereNotExists(fn ($dep) => $dep->selectRaw('1')->from(self::TASKS.' as d')
                        ->whereColumn('d.run_id', 't.run_id')->whereColumn('d.run_day_id', 't.run_day_id')
                        ->whereColumn('d.goal_id', 't.goal_id')->where('d.kind', 'game')->where('d.state', '!=', 'complete'));
                });
            });
        }
        return $query;
    }

    /** Execute one canonical page with rollback if Stop or a replacement lease wins. */
    public function execute(int $taskId, string $token): void
    {
        $task = DB::table(self::TASKS)->where('id', $taskId)->where('claim_token', $token)->where('state', 'claimed')->first();
        if ($task === null || $task->lease_expires_at < now()->toDateTimeString()) {
            return;
        }
        $run = NhlPregameContextRun::findOrFail($task->run_id);
        if (! in_array($run->status, ['running', 'pausing'], true)) {
            DB::table(self::TASKS)->where('id', $taskId)->where('claim_token', $token)->where('state', 'claimed')
                ->update(['state' => $run->status === 'stopped' ? 'stopped' : 'pending', 'claim_token' => null,
                    'lease_expires_at' => null, 'updated_at' => now()]);
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $run->model_run_id);
            return;
        }
        $started = DB::table(self::TASKS)->where('id', $taskId)->where('claim_token', $token)->where('state', 'claimed')
            ->where('lease_expires_at', '>', now())->update(['state' => 'working',
            'server' => gethostname() ?: 'unknown', 'worker_pid' => getmypid(), 'started_at' => now(),
            'lease_expires_at' => now()->addSeconds(420), 'updated_at' => now()]);
        if ($started !== 1) {
            return;
        }
        $goal = DB::table(self::GOALS)->where('id', $task->goal_id)->first();
        try {
            DB::transaction(function () use ($task, $taskId, $token, $run, $goal): void {
                $check = fn (): bool => ! $this->owns($taskId, $token, $run->id);
                $day = NhlPregameContextRunDay::findOrFail($task->run_day_id);
                $results = app(NhlPregameLeagueResults::class);
                $page = ['complete' => false, 'processed' => 0, 'cursor' => $task->cursor, 'total' => null];
                if ($task->kind === 'reference') {
                    $page['complete'] = $results->buildRecoveryAverages($run, $day, (int) $task->nhl_game_id, $check);
                } elseif ($goal->area === 'league') {
                    $page['complete'] = $results->buildNextAverages($run, $day, $check);
                    $page['completed_units'] = (int) data_get($day->workstreamGroupProgress, 'completed', 0);
                    $page['total'] = data_get($day->workstreamGroupProgress, 'total');
                } elseif ($task->kind === 'cleanup') {
                    $page['complete'] = ! $results->releaseDayPeerPage($run, $day, $check);
                } elseif ($goal->area === 'rankings') {
                    $page['complete'] = $results->attachGameComparisonsPage($run, $day, (int) $task->nhl_game_id, $check);
                } else {
                    $page = app(NhlPregameContextBuilder::class)->buildAreaPage($run, (int) $task->nhl_game_id,
                        $goal->area, (int) $task->cursor, $check);
                }
                $owner = NhlPregameContextRun::query()->whereKey($run->id)->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
                if (! in_array($owner->status, ['running', 'pausing'], true) || ! $this->owns($taskId, $token, $run->id)) {
                    throw new NhlPregameContextRunStopped('Workstream task lost its execution authority.');
                }
                DB::table(self::TASKS)->where('id', $taskId)->where('claim_token', $token)->update([
                    'state' => $page['complete'] ? 'complete' : 'pending', 'cursor' => $page['cursor'],
                    'completed_units' => $page['completed_units'] ?? ((int) $task->completed_units + $page['processed']), 'total_units' => $page['total'],
                    'claim_token' => null, 'lease_expires_at' => null, 'attempts' => 0, 'last_error' => null,
                    'completed_at' => $page['complete'] ? now() : null, 'updated_at' => now(),
                ]);
                if (! empty($page['incomplete_player_ids'])) {
                    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                        ->where('nhl_game_id', $task->nhl_game_id)->lockForUpdate()->first();
                    $readiness = json_decode($work->readiness ?? '{}', true);
                    $readiness['incomplete_player_ids'] = array_values(array_unique(array_merge(
                        $readiness['incomplete_player_ids'] ?? [], $page['incomplete_player_ids'])));
                    DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->update([
                        'readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                }
                if ($page['complete'] && $task->kind === 'reference') {
                    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                        ->where('nhl_game_id', $task->nhl_game_id)->lockForUpdate()->first();
                    $readiness = json_decode($work->readiness ?? '{}', true);
                    $readiness['source_recovery']['references_ready'] = true;
                    DB::table('nhl_pregame_context_run_games')->where('id', $work->id)
                        ->update(['readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    $this->tasks($run)->where('nhl_game_id', $task->nhl_game_id)->where('kind', 'game')->where('state', 'blocked')
                        ->update(['state' => 'pending', 'last_error' => null, 'updated_at' => now()]);
                } elseif ($page['complete'] && $goal->area === 'league') {
                    $day->update(['league_state' => 'complete', 'league_completed_at' => now()]);
                } elseif ($page['complete'] && $task->kind === 'cleanup') {
                    $day->update(['context_state' => 'complete', 'context_completed_at' => now()]);
                } elseif ($page['complete'] && $goal->area === 'rankings') {
                    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                        ->where('nhl_game_id', $task->nhl_game_id)->lockForUpdate()->first();
                    $readiness = json_decode($work->readiness ?? '{}', true);
                    if (! empty($readiness['source_recovery']['pending'])) {
                        $readiness['source_recovery']['pending'] = false;
                        $readiness['source_recovery']['completed_at'] = now()->toIso8601String();
                        unset($readiness['source_blockers'], $readiness['source_diagnostics']);
                        DB::afterCommit(fn () => app(NhlSatPregameWorkspace::class)->afterMaintenance((int) $run->model_run_id, (int) $task->nhl_game_id));
                    }
                    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('nhl_game_id', $task->nhl_game_id)
                        ->update(['state' => 'complete', 'snapshot_completed_at' => now(), 'comparisons_completed_at' => now(),
                            'completed_at' => now(), 'last_error' => null, 'readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                    if (data_get(NhlModelRun::query()->find($run->model_run_id)?->run_config, 'prepared_prediction_inputs.build_enabled', false)) {
                        $cutoff = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $run->model_run_id)
                            ->where('nhl_game_id', $task->nhl_game_id)->where('context_version', NhlPregameContextBuilder::VERSION)->value('source_cutoff_at');
                        \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $run->model_run_id, (int) $task->nhl_game_id, $cutoff)->afterCommit();
                    }
                    if (! $this->tasks($run)->where('run_day_id', $task->run_day_id)->where('kind', 'game')->where('state', '<>', 'complete')->exists()) {
                        $this->tasks($run)->where('run_day_id', $task->run_day_id)->where('kind', 'cleanup')->where('state', 'blocked')
                            ->update(['state' => 'pending', 'last_error' => null, 'updated_at' => now()]);
                    }
                }
            });
        } catch (NhlPregameContextDataUnavailable $error) {
            $this->failTask($taskId, $token, $error->getMessage(), 'blocked');
        } catch (NhlPregameContextRunStopped) {
            DB::table(self::TASKS)->where('id', $taskId)->where('claim_token', $token)->update([
                'state' => $run->fresh()->status === 'stopped' ? 'stopped' : 'pending', 'claim_token' => null,
                'lease_expires_at' => null, 'updated_at' => now()]);
        } finally {
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $run->model_run_id);
        }
    }

    /** Fence every commit by durable task lease and the owning run's lifecycle. */
    private function owns(int $id, string $token, int $runId): bool
    {
        try {
            if (Cache::store('redis')->get(NhlPregameContextRun::stopSignalKey($runId))) {
                return false;
            }
        } catch (Throwable) {
            // Durable status and task leases remain authoritative if cache is unavailable.
        }
        return DB::table(self::TASKS.' as task')->join('nhl_pregame_context_runs as run', 'run.id', '=', 'task.run_id')
            ->where('task.id', $id)->where('task.claim_token', $token)->where('task.state', 'working')
            ->where('task.lease_expires_at', '>', now())->where('run.id', $runId)->whereIn('run.status', ['running', 'pausing'])
            ->whereNotExists(fn ($bad) => $bad->selectRaw('1')->from('nhl_pregame_context_run_games as game')
                ->whereColumn('game.run_id', 'task.run_id')->whereColumn('game.nhl_game_id', 'task.nhl_game_id')
                ->whereIn('game.state', ['failed', 'blocked', 'stopped']))->exists();
    }

    /** Resume unfinished checkpoints; verified source blockers are reconsidered by the coordinator. */
    public function resume(NhlPregameContextRun $run): NhlPregameContextRun
    {
        if (data_get($run->options, 'repair_sources') && ! data_get($run->options, 'workstream_seeded')
            && in_array($run->status, ['paused', 'pausing'], true)) {
            $run->update(['status' => 'running']);
            app(NhlPregameSourceRepairs::class)->control($run, 'resume');
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $run->model_run_id);
            return $run->fresh();
        }
        if ($this->tasks($run)->count() !== $this->expectedTaskCount($run)) {
            throw ValidationException::withMessages(['pregame' => 'Task inventory is incomplete. Start a fresh missing-context repair.']);
        }
        if (! in_array($run->status, ['paused', 'pausing', 'failed'], true)) {
            throw ValidationException::withMessages(['pregame' => 'This workstream run cannot be resumed.']);
        }
        DB::transaction(function () use ($run): void {
            $run = NhlPregameContextRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $failed = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('state', 'failed')->pluck('nhl_game_id');
            $failedDays = $this->tasks($run)->where('state', 'failed')->pluck('run_day_id');
            $this->tasks($run)->where(function ($tasks) use ($failed, $failedDays): void {
                $tasks->where('state', 'failed')->orWhere(function ($blocked) use ($failed, $failedDays): void {
                    $blocked->where('state', 'blocked')->where(fn ($dependants) => $dependants->whereIn('nhl_game_id', $failed)
                        ->orWhere(fn ($cleanup) => $cleanup->where('kind', 'cleanup')->whereIn('run_day_id', $failedDays)));
                });
            })->update(['state' => 'pending', 'attempts' => 0, 'claim_token' => null, 'lease_expires_at' => null, 'last_error' => null, 'updated_at' => now()]);
            DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->whereIn('nhl_game_id', $failed)
                ->update(['state' => 'pending', 'last_error' => null, 'updated_at' => now()]);
            $run->update(['status' => 'running', 'last_error' => null]);
        });
        CoordinateNhlPregameWorkstreamsJob::dispatch((int) $run->model_run_id);
        return $run->fresh();
    }

    /** Revoke all unfinished task authority immediately after the parent Stop has committed. */
    public function requestStop(NhlPregameContextRun $run): NhlPregameContextRun
    {
        try {
            Cache::store('redis')->put(NhlPregameContextRun::stopSignalKey($run->id), true, now()->addDays(7));
        } catch (Throwable) {
            // The committed parent status is sufficient to fence writes.
        }
        $changed = NhlPregameContextRun::whereKey($run->id)->whereIn('status', ['queued', 'running', 'pausing', 'paused'])
            ->update(['status' => 'stopped', 'current_game_date' => null, 'updated_at' => now()]);
        if ($changed !== 1) {
            throw ValidationException::withMessages(['pregame' => 'This workstream run is no longer active.']);
        }
        // Parent fencing commits before child cleanup, avoiding a parent/child lock-order cycle.
        $this->stop($run);
        return $run->fresh();
    }

    /** Idempotently clear unfinished task/game/day activity while preserving committed snapshots. */
    public function stop(NhlPregameContextRun $run): void
    {
        if (! NhlPregameContextRun::whereKey($run->id)->where('status', 'stopped')->exists()) {
            return;
        }
        app(NhlPregameSourceRepairs::class)->control($run, 'cancel');
        $this->tasks($run)->whereIn('state', ['pending', 'claimed', 'working'])->update(['state' => 'stopped',
            'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->whereNotIn('state', ['complete', 'blocked'])
            ->update(['state' => 'stopped', 'updated_at' => now()]);
        foreach (['context_state', 'league_state'] as $stage) {
            DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->whereIn($stage, ['pending', 'processing'])
                ->update([$stage => 'stopped', 'updated_at' => now()]);
        }
        app(NhlPregameContextOrchestrator::class)->refreshRunCounts($run->fresh());
        DB::table(self::GOALS)->where('model_run_id', $run->model_run_id)->where('run_id', $run->id)
            ->update(['status' => 'stopped', 'updated_at' => now()]);
    }

    /** Recover interrupted deliveries with a bounded retry budget; keep explicit errors visible. */
    public function failed(int $id, string $token, Throwable $error): void
    {
        $task = DB::table(self::TASKS)->where('id', $id)->where('claim_token', $token)->first();
        if ($task === null) {
            return;
        }
        if ($error instanceof \Illuminate\Queue\TimeoutExceededException && $task->attempts < 3) {
            DB::table(self::TASKS)->where('id', $id)->where('claim_token', $token)->update([
                'state' => 'pending', 'claim_token' => null, 'lease_expires_at' => null, 'last_error' => $error->getMessage(), 'updated_at' => now()]);
        } else {
            $this->failTask($id, $token, $error->getMessage(), 'failed');
        }
        $run = NhlPregameContextRun::find($task->run_id);
        if ($run !== null) {
            CoordinateNhlPregameWorkstreamsJob::dispatch((int) $run->model_run_id);
        }
    }

    /** Fail one task/game/date without blocking unrelated games or erasing completed context. */
    private function failTask(int $id, string $token, string $error, string $state): void
    {
        DB::transaction(function () use ($id, $token, $error, $state): void {
            $task = DB::table(self::TASKS)->where('id', $id)->where('claim_token', $token)->lockForUpdate()->first();
            if ($task === null) {
                return;
            }
            DB::table(self::TASKS)->where('id', $id)->update(['state' => $state, 'claim_token' => null,
                'lease_expires_at' => null, 'last_error' => Str::limit($error, 1800), 'updated_at' => now()]);
            $games = DB::table('nhl_pregame_context_run_games')->where('run_id', $task->run_id)
                ->whereNotIn('state', ['complete', 'blocked']);
            if ($task->nhl_game_id !== null) {
                $games->where('nhl_game_id', $task->nhl_game_id);
            } else {
                $date = DB::table('nhl_pregame_context_run_days')->where('id', $task->run_day_id)->value('game_date');
                $games->where('game_date', $date);
            }
            $games->update(['state' => $state, 'last_error' => Str::limit($error, 1800), 'updated_at' => now()]);
        });
    }

    /** Recover leases only after expiration, including queued deliveries lost during deployments. */
    private function recover(NhlPregameContextRun $run): void
    {
        $expired = $this->tasks($run)->whereIn('state', ['claimed', 'working'])->where('lease_expires_at', '<', now())->limit(100)->get();
        foreach ($expired as $task) {
            if ($task->attempts >= 3) {
                $this->failTask((int) $task->id, $task->claim_token, 'Worker lease expired repeatedly; inspect this task before retrying.', 'failed');
            } else {
                DB::table(self::TASKS)->where('id', $task->id)->where('claim_token', $task->claim_token)->where('lease_expires_at', '<', now())
                    ->update(['state' => 'pending', 'claim_token' => null, 'lease_expires_at' => null,
                        'last_error' => 'Worker lease expired; resuming its committed checkpoint.', 'updated_at' => now()]);
            }
        }
    }

    /** Propagate explicit source/task failures only to dependent unfinished work. */
    private function blockDependents(NhlPregameContextRun $run): void
    {
        $this->tasks($run)->where('state', 'pending')->whereNotNull('nhl_game_id')
            ->whereIn('nhl_game_id', DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                ->whereIn('state', ['blocked', 'failed', 'stopped'])->select('nhl_game_id'))
            ->update(['state' => 'blocked', 'last_error' => 'A source or prerequisite task needs repair for this game.', 'updated_at' => now()]);
        $days = $this->tasks($run)->where('kind', 'game')->whereIn('state', ['blocked', 'failed', 'stopped'])->distinct()->pluck('run_day_id');
        $this->tasks($run)->where('kind', 'cleanup')->where('state', 'pending')->whereIn('run_day_id', $days)
            ->update(['state' => 'blocked', 'last_error' => 'Ranking references are retained until the blocked game tasks are repaired.', 'updated_at' => now()]);
    }

    /** Retry only unfinished affected tasks and their dependants, preserving completed pages and other games. */
    public function repairArea(NhlModelRun $model, string $area, ?int $userId = null): NhlPregameContextRun
    {
        $this->enrol($model);
        $run = NhlPregameContextRun::latestForModel((int) $model->id);
        if ($run === null || ! data_get($run->options, 'workstream_pipeline') || $run->status === 'stopped') {
            return $this->repair($model, $userId);
        }
        $goal = DB::table(self::GOALS)->where('model_run_id', $model->id)->where('area', $area)->first();
        $affected = $this->tasks($run)->where('goal_id', $goal->id)->whereIn('state', ['blocked', 'failed'])->get();
        if ($affected->isEmpty()) {
            if (in_array($run->status, ['running', 'queued', 'pausing', 'paused'], true)) {
                throw ValidationException::withMessages(['area' => 'This area already has pending work. Adjust its allocation or resume the active run.']);
            }
            return $this->repair($model, $userId);
        }
        $sourceBlocked = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->whereIn('game_date', DB::table('nhl_pregame_context_run_days')->whereIn('id', $affected->pluck('run_day_id'))->select('game_date'))
            ->whereJsonLength('readiness->source_blockers', '>', 0)->exists();
        if ($sourceBlocked) {
            if (in_array($run->status, ['running', 'queued', 'pausing', 'paused'], true)) {
                throw ValidationException::withMessages(['area' => 'Source-blocked games need a fresh source assessment after the current maintenance run finishes.']);
            }
            return $this->repair($model, $userId);
        }
        DB::transaction(function () use ($run, $affected): void {
            $owner = NhlPregameContextRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (in_array($owner->status, ['stopped', 'pausing', 'paused'], true)) {
                throw ValidationException::withMessages(['area' => 'Resume maintenance before repairing an individual area.']);
            }
            $days = $affected->pluck('run_day_id')->unique();
            $games = $affected->whereNotNull('nhl_game_id')->pluck('nhl_game_id');
            if ($affected->contains('kind', 'date')) {
                $games = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                    ->whereIn('game_date', DB::table('nhl_pregame_context_run_days')->whereIn('id', $days)->select('game_date'))
                    ->whereIn('state', ['failed', 'blocked'])->pluck('nhl_game_id');
            }
            $this->tasks($run)->whereIn('state', ['blocked', 'failed'])->where(function ($tasks) use ($days, $games): void {
                $tasks->whereIn('nhl_game_id', $games)->orWhere(fn ($date) => $date->whereNull('nhl_game_id')->whereIn('run_day_id', $days));
            })->update(['state' => 'pending', 'claim_token' => null, 'lease_expires_at' => null, 'attempts' => 0,
                'last_error' => null, 'updated_at' => now()]);
            DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->whereIn('nhl_game_id', $games)
                ->whereIn('state', ['failed', 'blocked'])->update(['state' => 'pending', 'last_error' => null, 'updated_at' => now()]);
            $owner->update(['status' => 'running', 'last_error' => null]);
        });
        CoordinateNhlPregameWorkstreamsJob::dispatch((int) $model->id);
        return $run->fresh();
    }

    /** Complete only when every selected task has reached a terminal outcome. */
    private function finishRun(NhlPregameContextRun $run): void
    {
        app(NhlPregameContextOrchestrator::class)->refreshRunCounts($run);
        $finished = DB::transaction(function () use ($run): bool {
            $owner = NhlPregameContextRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $requested = collect(data_get($owner->options, 'requested_game_repairs', []))
                ->contains(fn ($request) => ($request['status'] ?? 'queued') === 'queued');
            if (! in_array($owner->status, ['running', 'pausing'], true) || $requested
                || $this->tasks($owner)->whereIn('state', ['pending', 'claimed', 'working'])->exists()) {
                return false;
            }
            $failed = $this->tasks($owner)->where('state', 'failed')->exists();
            $accounted = (int) $owner->completed_games + (int) $owner->blocked_games + (int) $owner->failed_games;
            if ($accounted !== (int) $owner->total_games) {
                $owner->update(['status' => 'failed', 'last_error' => 'Workstream outcomes do not account for every selected game. Investigate task completion before retrying.']);
                return false;
            }
            $owner->update(['status' => $failed ? 'failed' : 'completed', 'current_game_date' => null,
                'last_error' => $failed ? 'A workstream task failed. View issues for the specific task and repair action.' : null]);
            return true;
        });
        if ($finished) {
            app(NhlSatPregameWorkspace::class)->afterMaintenance((int) $run->model_run_id);
        }
    }

    /** Publish goal status from actual tasks, limits and source generations rather than decorated run bars. */
    private function refreshGoals(NhlPregameContextRun $run): void
    {
        $hasGames = DB::table('nhl_games')->whereIn('season_id', $run->season_ids)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->exists();
        foreach (DB::table(self::GOALS)->where('model_run_id', $run->model_run_id)->get() as $goal) {
            $counts = $this->tasks($run)->where('goal_id', $goal->id)->selectRaw('state, COUNT(*) AS qty')->groupBy('state')->pluck('qty', 'state');
            $remaining = (int) $counts->get('pending', 0) + (int) $counts->get('claimed', 0);
            $status = $counts->get('working', 0) > 0 ? 'working'
                : ($counts->get('failed', 0) > 0 || $counts->get('blocked', 0) > 0 ? 'blocked'
                    : ($remaining > 0 ? ((int) $goal->worker_limit === 0 || $run->status === 'paused' ? 'paused'
                        : ($this->ready($run, $goal)->exists() || $counts->get('claimed', 0) > 0 ? 'queued' : 'waiting')) : 'complete'));
            if ($run->status === 'stopped') {
                $this->tasks($run)->where('goal_id', $goal->id)->whereIn('state', ['pending', 'claimed', 'working'])
                    ->update(['state' => 'stopped', 'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
                $status = 'stopped';
            }
            $values = ['status' => $status, 'last_error' => null, 'checked_at' => now(), 'updated_at' => now()];
            if ($run->status === 'failed' && $remaining > 0) {
                $values['status'] = 'blocked';
                $values['last_error'] = $run->last_error;
            }
            if (! $hasGames && $counts->sum() === 0) {
                $values['status'] = 'unassessed';
                $values['last_error'] = 'No completed schedule games are available in these seasons. Import the schedule and results before assessing context.';
            }
            if ($run->status === 'completed' && (int) $goal->generation === (int) data_get($run->options, 'goal_generations.'.$goal->area, -1)) {
                $values['dirty_from'] = null;
            }
            DB::table(self::GOALS)->where('id', $goal->id)->where('generation', $goal->generation)->update($values);
        }
    }

    /** Keep all task reads explicitly attached to an existing parent run. */
    private function tasks(NhlPregameContextRun $run): Builder
    {
        return DB::table(self::TASKS)->where('run_id', $run->id);
    }

    /** Freeze model-defined Train/Test ownership independently of operational allocation changes. */
    private function scopeHash(NhlModelRun $model): string
    {
        $training = array_values(array_unique(array_map('strval', $model->train_season_ids ?? [])));
        sort($training);
        return hash('sha256', json_encode([$model->pregameContextSeasonIds(),
            $training, $model->target_season_id,
            NhlPregameContextBuilder::VERSION], JSON_THROW_ON_ERROR));
    }

    /** Read health and active workers for the six independently managed areas without creating work. */
    public function payload(NhlModelRun $model): array
    {
        if (! $this->available()) {
            return ['available' => false, 'areas' => []];
        }
        $goals = DB::table(self::GOALS)->where('model_run_id', $model->id)->get()->keyBy('area');
        $latest = NhlPregameContextRun::latestForModel((int) $model->id);
        $areas = [];
        foreach (self::AREAS as $area => $name) {
            $goal = $goals->get($area);
            $counts = $goal === null ? collect() : DB::table(self::TASKS)->where('goal_id', $goal->id)->where('run_id', $goal->run_id)
                ->selectRaw('state, COUNT(*) AS qty')->groupBy('state')->pluck('qty', 'state');
            $workers = $goal === null ? collect() : DB::table(self::TASKS.' as task')
                ->join('nhl_pregame_context_run_days as day', 'day.id', '=', 'task.run_day_id')
                ->leftJoin('nhl_pregame_context_run_games as game', fn ($join) => $join->on('game.run_id', '=', 'task.run_id')
                    ->on('game.nhl_game_id', '=', 'task.nhl_game_id'))
                ->where('task.goal_id', $goal->id)->where('task.run_id', $goal->run_id)
                ->where('task.state', 'working')->where('task.lease_expires_at', '>', now())->orderBy('task.id')->limit(25)->get([
                    'task.*', 'day.game_date', 'day.league_cursor', 'day.league_entity_cursor', 'game.readiness as game_readiness',
                ])->map(function ($task) use ($area, $name): array {
                    $progress = null;
                    if ($task->total_units > 0) {
                        $progress = ['percent' => min(100, round(100 * $task->completed_units / $task->total_units, 1)),
                            'label' => $task->completed_units.' / '.$task->total_units
                                .($area === 'league' && $task->kind === 'date' ? ' comparison groups finalized' : ' entities processed')];
                    } elseif ($area === 'league') {
                        $recovery = json_decode($task->game_readiness ?? '{}', true)['source_recovery']['league'] ?? [];
                        $cursor = $task->kind === 'reference' ? (int) ($recovery['cursor'] ?? 0) : (int) $task->league_cursor;
                        $entityCursor = $task->kind === 'reference' ? (int) ($recovery['entity_cursor'] ?? 0) : (int) $task->league_entity_cursor;
                        $progress = ['percent' => null, 'label' => $cursor.' league populations completed · '
                            .($entityCursor === PHP_INT_MAX ? 'finalizing metric groups' : 'reading peer histories')];
                    }
                    return ['job_id' => 'workstream-task-'.$task->id, 'run_id' => (int) $task->run_id,
                        'task_id' => (int) $task->id, 'task' => match ($task->kind) {
                            'cleanup' => 'Releasing completed ranking references',
                            'reference' => 'Preparing repaired game references',
                            default => 'Updating '.strtolower($name),
                        },
                        'game_id' => $task->nhl_game_id, 'game_date' => $task->game_date, 'pool' => $area,
                        'server' => $task->server, 'pid' => $task->worker_pid, 'attempt' => (int) $task->attempts,
                        'queue' => 'projections', 'state' => 'running',
                        'started_at' => \Carbon\CarbonImmutable::parse($task->started_at, 'UTC')->toIso8601String(), 'work_progress' => $progress];
                });
            $remaining = (int) $counts->get('pending', 0) + (int) $counts->get('claimed', 0) + (int) $counts->get('working', 0);
            $expired = $workers->isEmpty() && (int) $counts->get('working', 0) > 0;
            $state = $goal?->status ?? 'unassessed';
            if ($workers->isNotEmpty()) {
                $state = 'working';
            } elseif ($latest?->status === 'stopped' && $goal !== null) {
                $state = 'stopped';
            } elseif ($goal !== null && ($latest?->status === 'paused' || ((int) $goal->worker_limit === 0 && $remaining > 0))) {
                $state = 'paused';
            } elseif ($expired || $counts->get('failed', 0) > 0 || $counts->get('blocked', 0) > 0) {
                $state = 'blocked';
            } elseif ($goal?->dirty_from) {
                $state = 'outdated';
            } elseif ($state === 'working') {
                $state = $remaining > 0 ? 'queued' : 'complete';
            }
            $blockers = $goal === null ? collect() : DB::table(self::TASKS.' as task')
                ->join('nhl_pregame_context_run_days as day', 'day.id', '=', 'task.run_day_id')
                ->leftJoin('nhl_pregame_context_run_games as work', fn ($join) => $join->on('work.run_id', '=', 'task.run_id')->on('work.nhl_game_id', '=', 'task.nhl_game_id'))
                ->where('task.goal_id', $goal->id)->where('task.run_id', $goal->run_id)
                ->whereIn('task.state', ['blocked', 'failed'])->orderBy('task.id')->limit(51)
                ->get(['task.id', 'task.nhl_game_id', 'task.last_error', 'task.state', 'day.game_date', 'work.readiness'])
                ->map(function ($task): object {
                    $task->diagnoses = data_get(json_decode($task->readiness ?? '{}', true), 'source_diagnostics', []);
                    unset($task->readiness);

                    return $task;
                });
            $areas[] = ['key' => $area, 'name' => $name, 'goal' => 'Keep '.strtolower($name).' context complete for this model’s Train and Test seasons.',
                'worker_limit' => (int) ($goal->worker_limit ?? 1), 'enrolled' => $goal !== null,
                'state' => $state, 'outdated' => $goal?->dirty_from !== null,
                'last_error' => $expired ? 'An execution lease expired. The coordinator will recover its committed checkpoint.' : $goal?->last_error,
                'counts' => $counts->all(), 'total' => (int) $counts->sum(), 'completed' => (int) $counts->get('complete', 0),
                'remaining' => $remaining,
                'workers' => $workers->all(), 'checked_at' => $goal?->checked_at,
                'blockers' => $blockers->take(50)->all(), 'blockers_truncated' => $blockers->count() > 50];
        }
        return ['available' => true, 'areas' => $areas, 'repair_activity' => $this->repairActivity($latest),
            'hygiene_enabled' => (bool) data_get($model->run_config, 'pregame_hygiene.enabled'), 'legacy_active' => $latest !== null
            && ! data_get($latest->options, 'workstream_pipeline') && in_array($latest->status, ['queued', 'running', 'pausing', 'paused'], true)];
    }

    /** Read bounded repair task evidence for the existing live activity payload, without admitting work. */
    private function repairActivity(?NhlPregameContextRun $run): array
    {
        if ($run === null || ! data_get($run->options, 'workstream_pipeline')) {
            return ['available' => false, 'run_id' => $run?->id, 'run_status' => $run?->status, 'run_reason' => $run?->last_error,
                'games' => [], 'tasks' => [], 'truncated' => false];
        }
        $games = DB::table('nhl_pregame_context_run_games as game')->where('game.run_id', $run->id)
            ->where(fn ($scope) => $scope->whereIn('game.state', ['blocked', 'failed'])
                ->orWhereNotNull('game.readiness->source_recovery->token')
                ->orWhereExists(fn ($tasks) => $tasks->selectRaw('1')->from(self::TASKS.' as task')
                    ->whereColumn('task.run_id', 'game.run_id')->whereColumn('task.nhl_game_id', 'game.nhl_game_id')
                    ->whereIn('task.state', ['blocked', 'failed'])))
            ->orderByRaw("CASE WHEN game.state IN ('blocked', 'failed') THEN 0 ELSE 1 END")
            ->orderBy('game.id')->limit(101)->get(['game.nhl_game_id', 'game.game_date', 'game.state', 'game.last_error',
                'game.snapshot_completed_at', 'game.comparisons_completed_at', 'game.readiness', 'game.updated_at']);
        $selected = $games->take(100);
        $tasks = DB::table(self::TASKS.' as task')->join(self::GOALS.' as goal', 'goal.id', '=', 'task.goal_id')
            ->join('nhl_pregame_context_run_days as day', 'day.id', '=', 'task.run_day_id')->where('task.run_id', $run->id)
            ->where(fn ($scope) => $scope->whereIn('task.nhl_game_id', $selected->pluck('nhl_game_id'))
                ->orWhere(fn ($date) => $date->whereNull('task.nhl_game_id')->whereIn('day.game_date', $selected->pluck('game_date')->unique())))
            ->orderBy('task.id')->limit(1001)->get(['task.id', 'task.nhl_game_id', 'task.kind', 'task.state', 'task.last_error',
                'task.completed_units', 'task.total_units', 'task.updated_at', 'goal.area', 'goal.worker_limit',
                'day.game_date', 'day.league_cursor', 'day.league_entity_cursor']);

        return ['available' => true, 'run_id' => (int) $run->id, 'run_status' => $run->status, 'run_reason' => $run->last_error,
            'games' => $selected->map(fn ($game): array => ['game_id' => (int) $game->nhl_game_id, 'game_date' => $game->game_date,
                'state' => $game->state, 'reason' => $game->last_error,
                'context_saved' => $game->snapshot_completed_at !== null && $game->comparisons_completed_at !== null,
                'progress' => data_get(json_decode($game->readiness ?? '{}', true), 'source_recovery.league.progress'),
                'references_ready' => (bool) data_get(json_decode($game->readiness ?? '{}', true), 'source_recovery.references_ready', false),
                'recovering' => (bool) data_get(json_decode($game->readiness ?? '{}', true), 'source_recovery.pending', false),
                'last_activity' => $game->updated_at,
            ])->values()->all(),
            'tasks' => $tasks->take(1000)->map(function ($task) use ($tasks): array {
                $reason = $task->last_error;
                $prerequisites = [];
                if ($task->kind === 'reference' && $task->state === 'pending') {
                    $date = $tasks->first(fn ($row): bool => $row->kind === 'date' && $row->game_date === $task->game_date);
                    if ($date !== null && ! in_array($date->state, ['complete', 'blocked'], true)) {
                        $reason = 'Waiting for '.$task->game_date.' league references (task #'.$date->id.').';
                        $prerequisites[] = (int) $date->id;
                    }
                }
                return ['task_id' => (int) $task->id, 'area' => $task->area,
                    'kind' => $task->kind, 'game_id' => $task->nhl_game_id === null ? null : (int) $task->nhl_game_id,
                    'game_date' => $task->game_date, 'state' => $task->state, 'reason' => $reason,
                    'worker_limit' => (int) $task->worker_limit, 'completed' => (int) $task->completed_units,
                    'total' => $task->total_units === null ? null : (int) $task->total_units,
                    'prerequisite_task_ids' => $prerequisites,
                    'last_activity_at' => $task->updated_at === null ? null : \Carbon\CarbonImmutable::parse($task->updated_at, 'UTC')->toIso8601String(),
                    'progress_label' => $task->kind === 'date' && ((int) $task->league_cursor > 0 || (int) $task->league_entity_cursor > 0)
                        ? (int) $task->league_cursor.' comparison sets complete · '
                            .((int) $task->league_entity_cursor === PHP_INT_MAX
                                ? ($task->total_units !== null ? (int) $task->completed_units.' / '.(int) $task->total_units.' comparison groups finalized' : 'finalizing values')
                                : 'reading prior games') : null,
                ];
            })->all(), 'truncated' => $games->count() > 100 || $tasks->count() > 1000];
    }
}
