<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\BuildNhlPregameContextDayBatchJob;
use App\Jobs\BuildNhlPregameContextDayJob;
use App\Jobs\BuildNhlPregameContextGameJob;
use App\Jobs\CalculateNhlPregameContextLeagueMetricsJob;
use App\Jobs\CalculateNhlPregameContextRunDayLeagueAveragesJob;
use App\Jobs\CalculateNhlPregameLeagueBatchJob;
use App\Jobs\CompareNhlPregameContextRunDayJob;
use App\Jobs\LoadNhlPregameContextRunJob;
use App\Jobs\PrepareNhlPregameContextRunJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\NhlPregameContextRunDay;
use App\Models\NhlPregameContextRunGame;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Coordinates durable, date-ordered pregame-context work without queue flooding. */
class NhlPregameContextOrchestrator
{
    public const RESULTS_PIPELINE = 'results_league_v2';

    public const CHECKPOINT_PIPELINE = 'results_league_v3';

    public const THREE_STAGE_PIPELINE = 'results_league_v1';

    private const DISPATCH_PAGE_SIZE = 12;

    /** Wake active checkpointed builds independently of their queue continuation chain. */
    public function recoverActiveRuns(): void
    {
        NhlPregameContextRun::query()
            ->whereIn('status', [NhlPregameContextRun::STATUS_QUEUED, NhlPregameContextRun::STATUS_RUNNING, NhlPregameContextRun::STATUS_PAUSING])
            ->where('options->pipeline_version', self::CHECKPOINT_PIPELINE)
            ->select(['id', 'status'])->chunkById(100, function (Collection $runs): void {
                foreach ($runs as $run) {
                    if ($run->status === NhlPregameContextRun::STATUS_QUEUED) {
                        PrepareNhlPregameContextRunJob::dispatch($run->id);
                    } else {
                        LoadNhlPregameContextRunJob::dispatch($run->id);
                    }
                }
            });
    }

    /** Keep a bounded wakeup even when a loader loses a lock or its queue delivery is interrupted. */
    private function scheduleRecovery(int $runId): void
    {
        if (! NhlPregameContextRun::query()->whereKey($runId)->whereIn('status', ['running', 'pausing'])->exists()) {
            return;
        }
        $key = 'pregame-recovery-watchdog:'.$runId;
        if (! Cache::add($key, true, 30)) {
            return;
        }
        try {
            LoadNhlPregameContextRunJob::dispatch($runId)->delay(now()->addSeconds(30));
        } catch (\Throwable $exception) {
            Cache::forget($key);

            throw $exception;
        }
    }

    /** Serialize a new build and preserve its run history. */
    public function queueBackfill(
        array $seasons,
        ?int $modelId = null,
        ?int $createdBy = null,
        array $runOptions = [],
        bool $rejectActive = true,
    ): ?NhlPregameContextRun {
        $admission = ($runOptions['trigger'] ?? null) === 'prediction' && count($runOptions['game_ids'] ?? []) === 1
            ? 'nhl-pregame-context-admission:'.$modelId.':'.$runOptions['game_ids'][0] : 'nhl-pregame-context-admission';
        $lock = Cache::lock($admission, 30);
        if (! $lock->get()) {
            if ($rejectActive) {
                throw ValidationException::withMessages(['season_ids' => 'Another context build is being queued. Please retry.']);
            }

            return null;
        }

        try {
            return DB::transaction(function () use ($seasons, $modelId, $createdBy, $runOptions, $rejectActive): ?NhlPregameContextRun {
                if (isset($runOptions['replaces_run_id'])) {
                    $latest = NhlPregameContextRun::latestForModel((int) $modelId);
                    abort_unless($latest !== null && (int) $latest->id === (int) $runOptions['replaces_run_id'],
                        409, 'The current run changed. Review it before confirming replacement.');
                }
                if (isset($runOptions['diagnosis_run_id'])) {
                    $latest = NhlPregameContextRun::latestForModel((int) $modelId);
                    abort_unless($latest !== null && (int) $latest->id === (int) $runOptions['diagnosis_run_id'],
                        409, 'The current run changed. Refresh the diagnoses before repairing.');
                }
                $active = NhlPregameContextRun::query()
                    ->whereIn('status', [
                        NhlPregameContextRun::STATUS_QUEUED,
                        NhlPregameContextRun::STATUS_RUNNING,
                        NhlPregameContextRun::STATUS_PAUSING,
                        NhlPregameContextRun::STATUS_PAUSED,
                    ])
                    ->where('model_run_id', $modelId)
                    ->where(function ($query) use ($seasons): void {
                        foreach ($seasons as $season) {
                            $query->orWhereJsonContains('season_ids', $season);
                        }
                    })->when(($runOptions['trigger'] ?? null) === 'prediction', fn ($query) => $query
                    ->where(fn ($scope) => $scope->whereExists(fn ($work) => $work->selectRaw('1')->from('nhl_pregame_context_run_games as work')
                        ->whereColumn('work.run_id', 'nhl_pregame_context_runs.id')->whereIn('work.nhl_game_id', $runOptions['game_ids'] ?? [])
                        ->whereNotIn('work.state', ['complete', 'stopped', 'failed']))
                        ->orWhere(fn ($pending) => $pending->where('status', NhlPregameContextRun::STATUS_QUEUED)
                            ->whereJsonContains('options->game_ids', (int) $runOptions['game_ids'][0]))))
                    ->exists();
                if ($active) {
                    if ($rejectActive) {
                        throw ValidationException::withMessages(['season_ids' => 'A context build is already active for one of these seasons.']);
                    }

                    return null;
                }

                $build = NhlPregameContextRun::query()->create([
                    'model_run_id' => $modelId,
                    'action' => NhlPregameContextRun::ACTION_BACKFILL,
                    'status' => NhlPregameContextRun::STATUS_QUEUED,
                    'season_ids' => $seasons,
                    ...(\Illuminate\Support\Facades\Schema::hasColumn('nhl_pregame_context_runs', 'pregame_requested_at') ? [
                        'pregame_requested_at' => now('UTC'),
                        'pregame_timing_scope' => ($runOptions['trigger'] ?? null) === 'prediction'
                            || isset($runOptions['target_date']) ? 'full_inputs' : 'context',
                    ] : []),
                    'created_by' => $createdBy,
                    'options' => array_merge([
                        'context_version' => NhlPregameContextBuilder::VERSION,
                    ], $modelId === null ? [] : ['model_run_id' => $modelId], $runOptions),
                ]);
                PrepareNhlPregameContextRunJob::dispatch($build->id);

                return $build;
            });
        } finally {
            $lock->release();
        }
    }

    /** Queue the same Train-and-Test context build used by the model's manual action. */
    public function queueModelBackfill(
        NhlModelRun $model,
        ?int $createdBy = null,
        array $runOptions = [],
        bool $rejectActive = true,
    ): ?NhlPregameContextRun {
        $seasons = $model->pregameContextSeasonIds();
        if ($seasons === []) {
            if ($rejectActive) {
                throw ValidationException::withMessages(['season_ids' => 'This model has no seasons to build.']);
            }

            return null;
        }

        return $this->queueBackfill($seasons, $model->id, $createdBy, array_merge($runOptions, $this->workspaceOptions($model), [
            'train_season_ids' => array_map('strval', $model->train_season_ids ?? []),
            'pipeline_version' => self::CHECKPOINT_PIPELINE,
        ]), $rejectActive);
    }

    /** Fill missing context in this model's Test or prediction season, retaining Train only as input. */
    public function queueModelUpdate(
        NhlModelRun $model,
        ?int $createdBy = null,
        array $runOptions = [],
        bool $rejectActive = true,
    ): ?NhlPregameContextRun {
        $season = $model->pregameUpdateSeasonId();
        if ($season === null) {
            if ($rejectActive) {
                throw ValidationException::withMessages(['season_ids' => 'This model has no Test or prediction season to update.']);
            }

            return null;
        }

        return $this->queueBackfill([$season], $model->id, $createdBy, array_merge($runOptions, $this->workspaceOptions($model), [
            'only_missing' => true,
            'train_season_ids' => array_map('strval', $model->train_season_ids ?? []),
            'pipeline_version' => self::CHECKPOINT_PIPELINE,
        ]), $rejectActive);
    }

    /** Repair missing historical context across this model's Train and Test without a full rebuild. */
    public function queueModelRepair(NhlModelRun $model, ?int $createdBy = null, array $runOptions = []): NhlPregameContextRun
    {
        $seasons = $model->pregameContextSeasonIds();
        if ($seasons === []) {
            throw ValidationException::withMessages(['season_ids' => 'This model has no seasons to repair.']);
        }

        return $this->queueBackfill($seasons, $model->id, $createdBy, array_merge($runOptions, $this->workspaceOptions($model), [
            'trigger' => 'manual_repair',
            'only_missing' => ! (bool) ($runOptions['hygiene_pipeline'] ?? false) || empty($runOptions['game_ids']),
            'source_preflight' => true,
            'train_season_ids' => array_map('strval', $model->train_season_ids ?? []),
            'pipeline_version' => self::CHECKPOINT_PIPELINE,
        ]));
    }

    /** Only opted-in Sep2026 maintenance runs receive workspace-specific concurrency. */
    private function workspaceOptions(NhlModelRun $model): array
    {
        return NhlSatPregameWorkspace::isPilot($model) && is_array(data_get($model->run_config, 'pregame_workspace'))
            ? ['workspace_concurrency' => NhlSatPregameWorkspace::limits($model)] : [];
    }

    /** Production and preexisting unconfigured runs retain the original global limits. */
    private function workspaceLimits(NhlPregameContextRun $run): array
    {
        $defaults = ['league' => max(1, (int) config('nhl-pregame.league_concurrency', 4)),
            'context' => max(1, (int) config('nhl-pregame.context_concurrency', 2))];
        if (! is_array(data_get($run->options, 'workspace_concurrency'))) {
            return $defaults;
        }
        $model = NhlModelRun::query()->find($run->model_run_id);

        return $model !== null && NhlSatPregameWorkspace::isPilot($model) ? NhlSatPregameWorkspace::limits($model) : $defaults;
    }

    /** Queue a shared, explicitly scoped date dependency for the current prediction lineups. */
    public function queuePredictionContexts(NhlModelRun $model, array $evidence, array $lineups, ?array $preparedCoverage = null, bool $urgent = false): ?NhlPregameContextRun
    {
        $gaps = [];
        foreach ($evidence as $gameId => $values) {
            $coverage = $preparedCoverage[$gameId] ?? app(NhlCustomGameForecast::class)->contextCoverage((int) $model->id, (int) $gameId, $values);
            if ($coverage['ready']) {
                unset($evidence[$gameId]);
            } else {
                $gaps[$gameId] = $coverage;
            }
        }
        $ids = array_map('intval', array_keys($evidence));
        if ($ids === []) {
            return null;
        }
        $seasons = DB::table('nhl_games')->whereIn('nhl_game_id', $ids)->distinct()->pluck('season_id')->map(fn ($id): string => (string) $id)->all();

        return $this->queueBackfill($seasons, (int) $model->id, null, [
            'trigger' => 'prediction', 'urgent' => $urgent, 'game_ids' => $ids, 'prediction_evidence' => $evidence,
            'prediction_context_gaps' => $gaps,
            'prediction_participants' => array_intersect_key($lineups, $evidence),
            'train_season_ids' => array_map('strval', $model->train_season_ids ?? []),
            'pipeline_version' => self::CHECKPOINT_PIPELINE,
        ], false);
    }

    /** Stop claiming pages, then pause once the already-claimed work is terminal. */
    public function pauseModelBackfill(NhlModelRun $model): NhlPregameContextRun
    {
        $run = $this->latestModelRun($model);
        $status = DB::transaction(function () use ($run): string {
            $fresh = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->findOrFail($run->id);
            if ($fresh->status === NhlPregameContextRun::STATUS_QUEUED) {
                $fresh->update(['status' => NhlPregameContextRun::STATUS_PAUSED]);
            } elseif ($fresh->status === NhlPregameContextRun::STATUS_RUNNING) {
                $fresh->update(['status' => NhlPregameContextRun::STATUS_PAUSING]);
            } elseif (! in_array($fresh->status, [
                NhlPregameContextRun::STATUS_PAUSING,
                NhlPregameContextRun::STATUS_PAUSED,
            ], true)) {
                throw ValidationException::withMessages(['pregame' => 'This Pregame build cannot be paused in its current state.']);
            }

            return (string) $fresh->fresh()->status;
        });

        if ($status === NhlPregameContextRun::STATUS_PAUSING) {
            LoadNhlPregameContextRunJob::dispatch($run->id);
        }

        return $run->fresh();
    }

    /** Resume a paused run from its durable game work rows. */
    public function resumeModelBackfill(NhlModelRun $model): NhlPregameContextRun
    {
        $run = $this->latestModelRun($model);
        if (data_get($run->options, 'workstream_pipeline')) {
            return app(NhlPregameWorkstreams::class)->resume($run);
        }
        $nextStatus = DB::transaction(function () use ($run): string {
            $fresh = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->findOrFail($run->id);
            if (! in_array($fresh->status, [NhlPregameContextRun::STATUS_PAUSED, NhlPregameContextRun::STATUS_PAUSING], true)
                && ! ($fresh->status === NhlPregameContextRun::STATUS_FAILED
                    && in_array(data_get($fresh->options, 'pipeline_version'), [self::RESULTS_PIPELINE, self::CHECKPOINT_PIPELINE], true))) {
                throw ValidationException::withMessages(['pregame' => 'Only a paused or pausing Pregame build can be resumed.']);
            }

            $this->recoverExpiredDayClaims($fresh);

            if ($fresh->status === NhlPregameContextRun::STATUS_FAILED) {
                $busy = $fresh->days()->where(fn ($query) => $query->where('context_state', 'processing')
                    ->orWhere('league_state', 'processing'))->exists();
                if ($busy) {
                    throw ValidationException::withMessages(['pregame' => 'Wait until claimed batches finish before retrying.']);
                }
                $fresh->games()->whereIn('state', ['failed', 'processing'])->update(['state' => 'ready', 'last_error' => null]);
                $fresh->days()->where('context_state', 'failed')->update(['context_state' => 'pending', 'last_error' => null, 'failed_games' => 0]);
                $fresh->days()->where('league_state', 'failed')->update(['league_state' => 'pending', 'last_error' => null]);
                $fresh->update(['last_error' => null]);
            }
            if ($fresh->status !== NhlPregameContextRun::STATUS_PAUSING) {
                $this->upgradePausedRun($fresh);
            }

            $nextStatus = (int) $fresh->total_games > 0
                ? NhlPregameContextRun::STATUS_RUNNING
                : NhlPregameContextRun::STATUS_QUEUED;
            $fresh->update(['status' => $nextStatus]);
            $this->refreshRunCounts($fresh);

            return $nextStatus;
        });

        if ($nextStatus === NhlPregameContextRun::STATUS_QUEUED) {
            PrepareNhlPregameContextRunJob::dispatch($run->id);
        } else {
            try {
                Cache::store('redis')->forget(NhlPregameContextRun::stopSignalKey($run->id));
            } catch (\Throwable) {
                // A paused run has no stop signal unless an external cache failure occurred.
            }
            LoadNhlPregameContextRunJob::dispatch($run->id);
        }

        return $run->fresh();
    }

    /** Stop one run, mark unfinished game rows, and fence its queued and active jobs. */
    public function stopModelBackfill(NhlModelRun $model): NhlPregameContextRun
    {
        $run = $this->latestModelRun($model);
        if (data_get($run->options, 'workstream_pipeline')) {
            return app(NhlPregameWorkstreams::class)->requestStop($run);
        }
        $activeStatuses = [
            NhlPregameContextRun::STATUS_QUEUED,
            NhlPregameContextRun::STATUS_RUNNING,
            NhlPregameContextRun::STATUS_PAUSING,
            NhlPregameContextRun::STATUS_PAUSED,
        ];
        if (! in_array($run->status, $activeStatuses, true)) {
            throw ValidationException::withMessages(['pregame' => 'This Pregame build is not active.']);
        }

        try {
            Cache::store('redis')->put(NhlPregameContextRun::stopSignalKey($run->id), true, now()->addDays(7));
        } catch (\Throwable) {
            // The durable run status still fences queued jobs if Redis is unavailable.
        }

        try {
            DB::transaction(function () use ($run, $activeStatuses): void {
                $fresh = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->findOrFail($run->id);
                if (! in_array($fresh->status, $activeStatuses, true)) {
                    throw ValidationException::withMessages(['pregame' => 'This Pregame build is no longer active.']);
                }

                $fresh->update(['status' => NhlPregameContextRun::STATUS_STOPPED]);
                NhlPregameContextRunGame::query()->where('run_id', $fresh->id)
                    ->whereNotIn('state', [
                        NhlPregameContextRunGame::STATE_COMPLETE,
                        NhlPregameContextRunGame::STATE_BLOCKED,
                        NhlPregameContextRunGame::STATE_FAILED,
                        NhlPregameContextRunGame::STATE_STOPPED,
                    ])
                    ->update(['state' => NhlPregameContextRunGame::STATE_STOPPED, 'updated_at' => now()]);
                NhlPregameContextRunDay::query()->where('run_id', $fresh->id)
                    ->where(function ($query): void {
                        $query->whereIn('context_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING])
                            ->orWhereIn('league_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING]);
                    })
                    ->update([
                        'context_state' => DB::raw("CASE WHEN context_state IN ('pending', 'processing') THEN 'stopped' ELSE context_state END"),
                        'league_state' => DB::raw("CASE WHEN league_state IN ('pending', 'processing') THEN 'stopped' ELSE league_state END"),
                        'updated_at' => now(),
                    ]);
                if (in_array(data_get($fresh->options, 'pipeline_version'), [self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE, self::CHECKPOINT_PIPELINE], true)) {
                    NhlPregameContextRunDay::query()->where('run_id', $fresh->id)
                        ->whereIn('comparison_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING])
                        ->update(['comparison_state' => NhlPregameContextRunDay::STATE_STOPPED, 'updated_at' => now()]);
                }
                $this->refreshRunCounts($fresh);
            });
        } catch (\Throwable $exception) {
            try {
                Cache::store('redis')->forget(NhlPregameContextRun::stopSignalKey($run->id));
            } catch (\Throwable) {
                // Preserve the original database transition error.
            }

            throw $exception;
        }

        return $run->fresh();
    }

    /** Upgrade only a fully paused batched run; retain every completed context and game row. */
    private function upgradePausedRun(NhlPregameContextRun $run): void
    {
        $previousPipeline = data_get($run->options, 'pipeline_version');
        if (! in_array($previousPipeline, ['game_day_batch_v1', self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE], true)) {
            return;
        }
        $busy = NhlPregameContextRunDay::query()->where('run_id', $run->id)
            ->where(fn ($query) => $query->where('context_state', NhlPregameContextRunDay::STATE_PROCESSING)
                ->orWhere('league_state', NhlPregameContextRunDay::STATE_PROCESSING)
                ->orWhere('comparison_state', NhlPregameContextRunDay::STATE_PROCESSING))->exists();
        if ($busy) {
            throw ValidationException::withMessages(['pregame' => 'Wait until claimed Pregame work finishes before resuming.']);
        }
        $options = $run->options ?? [];
        $options['pipeline_version'] = self::CHECKPOINT_PIPELINE;
        $run->update(['options' => $options]);
        // Completed dates have already consumed their peers; never reset their averages or comparisons.
        NhlPregameContextRunDay::query()->where('run_id', $run->id)
            ->where(function ($query) use ($previousPipeline): void {
                $query->where('context_state', '<>', 'complete')->orWhere('league_state', '<>', 'complete');
                if ($previousPipeline === self::THREE_STAGE_PIPELINE) {
                    $query->orWhere('comparison_state', '<>', 'complete');
                }
            })
            ->update([
                'context_state' => NhlPregameContextRunDay::STATE_PENDING,
                'context_started_at' => null, 'context_completed_at' => null,
                'league_cursor' => 0, 'league_entity_cursor' => 0,
                'league_state' => NhlPregameContextRunDay::STATE_PENDING,
                'league_started_at' => null, 'league_completed_at' => null,
                'comparison_state' => NhlPregameContextRunDay::STATE_PENDING,
                'comparison_started_at' => null, 'comparison_completed_at' => null,
                'updated_at' => now(),
            ]);
    }

    /** Find the latest context run owned by the selected SAT model. */
    private function latestModelRun(NhlModelRun $model): NhlPregameContextRun
    {
        $run = NhlPregameContextRun::latestForModel($model->id);
        if ($run === null || (int) $run->model_run_id !== (int) $model->id) {
            throw ValidationException::withMessages(['pregame' => 'This model has no Pregame build to control.']);
        }

        return $run;
    }

    /** Materialize durable game work rows for a queued context run. */
    public function prepare(NhlPregameContextRun $run): void
    {
        if ($run->status !== NhlPregameContextRun::STATUS_QUEUED) {
            return;
        }

        $options = $run->options ?? [];
        $sourceAudit = app(NhlPregameSourceRepairs::class)->audit($run);
        $sourceGaps = (int) data_get($run->options, 'source_audit_version') === NhlPregameSourceRepairs::AUDIT_VERSION
            ? array_map(fn (array $issues): array => array_column($issues, 'detail'), $sourceAudit)
            : app(NhlPregameSourceRepairs::class)->gaps($run);
        $explicitGames = data_get($options, 'game_ids');
        $today = now('America/Toronto')->toDateString();
        $targetDate = data_get($options, 'target_date');
        $futureNeeded = $futureReady = [];
        if ($explicitGames === null && (bool) data_get($options, 'only_missing', false) && $run->model_run_id !== null) {
            $model = NhlModelRun::query()->findOrFail($run->model_run_id);
            $asOf = \Carbon\CarbonImmutable::now('UTC');
            foreach (DB::table('nhl_games')->whereIn('season_id', $run->season_ids)->where('game_type', 2)
                ->whereDate('game_date', $targetDate ?? $today)->whereNotIn('game_state', ['OFF', 'FINAL'])->get() as $game) {
                try {
                    $service = app(NhlCustomGameForecast::class);
                    $evidence = $service->contextEvidence($model, $game, null, $asOf);
                    $playerIds = array_values(array_unique(array_merge(array_keys($evidence['players']),
                        array_filter($evidence['starters'] ?? []))));
                    $shotCoverage = DB::table('nhl_player_game_pregame_contexts as shot_context')
                        ->where('shot_context.model_run_id', $model->id)->where('shot_context.nhl_game_id', $game->nhl_game_id)
                        ->where('shot_context.context_version', NhlPregameContextBuilder::VERSION)
                        ->where('shot_context.source_cutoff_at', $evidence['cutoff_at'])
                        ->whereIn('shot_context.nhl_player_id', $playerIds)
                        ->whereIn('shot_context.nhl_team_id', $evidence['team_ids'])
                        ->tap(fn ($query) => app(NhlPregameContextBuilder::class)
                            ->wherePlayerShotMetricsPresent($query, 'shot_context.id'))
                        ->distinct()->count('shot_context.nhl_player_id');
                    if ($service->contextReady((int) $model->id, (int) $game->nhl_game_id, $evidence)
                        && $playerIds !== [] && $shotCoverage === count($playerIds)) {
                        $futureReady[] = $game->nhl_game_id;

                        continue;
                    }
                    $options['prediction_evidence'][$game->nhl_game_id] = $evidence;
                    $options['prediction_participants'][$game->nhl_game_id] = $evidence['participants'];
                } catch (\DomainException) {
                    // Keep the game selected: missing lineup evidence must be visibly blocked by its job.
                }
                $futureNeeded[] = $game->nhl_game_id;
            }
        }
        $query = DB::table('nhl_games')->whereIn('game_type', $explicitGames === null ? [2] : [1, 2, 3])
            ->whereIn('season_id', $run->season_ids)
            ->when($explicitGames !== null, fn ($query) => $query->whereIn('nhl_game_id', $explicitGames),
                fn ($query) => $query->where(fn ($state) => $state->whereIn('game_state', ['OFF', 'FINAL'])
                    ->when((bool) data_get($options, 'only_missing', false), fn ($current) => $current->orWhereDate('game_date', $targetDate ?? $today))))
            ->when($futureReady !== [], fn ($query) => $query->whereNotIn('nhl_game_id', $futureReady))
            ->when($targetDate !== null, fn ($query) => $query->whereDate('game_date', $targetDate))
            ->when($run->start_date !== null, fn ($query) => $query->whereDate('game_date', '>=', $run->start_date))
            ->when($run->end_date !== null, fn ($query) => $query->whereDate('game_date', '<=', $run->end_date));

        if ((bool) data_get($run->options, 'only_missing', false)) {
            $contextVersion = (string) data_get($run->options, 'context_version', NhlPregameContextBuilder::VERSION);
            $modelRunId = $run->model_run_id;
            $query->where(function ($missing) use ($contextVersion, $modelRunId, $futureNeeded, $run, $sourceGaps): void {
                $missing->where(function ($teamMissing) use ($contextVersion, $modelRunId): void {
                    foreach (['home', 'away'] as $index => $side) {
                        $method = $index === 0 ? 'whereNotExists' : 'orWhereNotExists';
                        $teamMissing->{$method}(function ($teamContext) use ($contextVersion, $side, $modelRunId): void {
                            $teamContext->selectRaw('1')
                                ->from('nhl_team_game_pregame_contexts as team_context')
                                ->whereColumn('team_context.nhl_game_id', 'nhl_games.nhl_game_id')
                                ->whereColumn('team_context.nhl_team_id', 'nhl_games.'.$side.'_team_id')
                                ->where('team_context.context_version', $contextVersion)
                                ->where('team_context.model_run_id', $modelRunId)
                                ->whereExists(function ($metric): void {
                                    $metric->selectRaw('1')->from('nhl_team_game_pregame_context_metrics as stored_metric')
                                        ->whereColumn('stored_metric.team_context_id', 'team_context.id');
                                });
                        });
                    }
                });
                $missing->orWhereNotExists(function ($summary): void {
                    $summary->selectRaw('1')
                        ->from('nhl_game_summaries as game_summary')
                        ->whereColumn('game_summary.nhl_game_id', 'nhl_games.nhl_game_id')
                        ->where(function ($teams): void {
                            $teams->whereColumn('game_summary.nhl_team_id', 'nhl_games.home_team_id')
                                ->orWhereColumn('game_summary.nhl_team_id', 'nhl_games.away_team_id');
                        });
                });
                $missing->orWhereExists(function ($summary) use ($contextVersion, $modelRunId): void {
                    $summary->selectRaw('1')
                        ->from('nhl_game_summaries as game_summary')
                        ->whereColumn('game_summary.nhl_game_id', 'nhl_games.nhl_game_id')
                        ->where(function ($teams): void {
                            $teams->whereColumn('game_summary.nhl_team_id', 'nhl_games.home_team_id')
                                ->orWhereColumn('game_summary.nhl_team_id', 'nhl_games.away_team_id');
                        })
                        ->whereNotExists(function ($playerContext) use ($contextVersion, $modelRunId): void {
                            $playerContext->selectRaw('1')
                                ->from('nhl_player_game_pregame_contexts as player_context')
                                ->whereColumn('player_context.nhl_game_id', 'game_summary.nhl_game_id')
                                ->whereColumn('player_context.nhl_player_id', 'game_summary.nhl_player_id')
                                ->whereColumn('player_context.nhl_team_id', 'game_summary.nhl_team_id')
                                ->where('player_context.context_version', $contextVersion)
                                ->where('player_context.model_run_id', $modelRunId)
                                ->tap(fn ($query) => app(NhlPregameContextBuilder::class)
                                    ->wherePlayerShotMetricsPresent($query, 'player_context.id'))
                                ->whereExists(function ($metric): void {
                                    $metric->selectRaw('1')->from('nhl_player_game_pregame_context_metrics as stored_metric')
                                        ->whereColumn('stored_metric.player_context_id', 'player_context.id');
                                });
                        });
                });
                if ($futureNeeded !== []) {
                    $missing->orWhereIn('nhl_games.nhl_game_id', $futureNeeded);
                }
                if ($sourceGaps !== []) {
                    $missing->orWhereIn('nhl_games.nhl_game_id', array_keys($sourceGaps));
                }
                // Finalized games replace earlier anticipated snapshots with actual participants.
                $missing->orWhere(function ($finished) use ($contextVersion, $modelRunId): void {
                    $finished->whereIn('nhl_games.game_state', ['OFF', 'FINAL'])
                        ->whereExists(function ($players) use ($contextVersion, $modelRunId): void {
                            $players->selectRaw('1')->from('nhl_player_game_pregame_contexts as anticipated_context')
                                ->whereColumn('anticipated_context.nhl_game_id', 'nhl_games.nhl_game_id')
                                ->where('anticipated_context.model_run_id', $modelRunId)
                                ->where('anticipated_context.context_version', $contextVersion)
                                ->whereIn('anticipated_context.participant_source', [
                                    'anticipated_lineup', 'projected_roster', 'last_known_lineup',
                                    'provided_roster', 'historical_participants', 'anticipated_goalie',
                                ]);
                        });
                });
                $missing->orWhereExists(function ($work) use ($contextVersion, $modelRunId): void {
                    $work->selectRaw('1')->from('nhl_pregame_context_run_games as unfinished')
                        ->join('nhl_team_game_pregame_contexts as partial_context', function ($join): void {
                            $join->on('partial_context.run_id', '=', 'unfinished.run_id')
                                ->on('partial_context.nhl_game_id', '=', 'unfinished.nhl_game_id');
                        })
                        ->whereColumn('unfinished.nhl_game_id', 'nhl_games.nhl_game_id')
                        ->where('partial_context.model_run_id', $modelRunId)
                        ->where('partial_context.context_version', $contextVersion)
                        ->where('unfinished.state', '!=', NhlPregameContextRunGame::STATE_COMPLETE);
                });
                $dirtyFrom = data_get($run->options, 'source_dirty_from');
                if (is_string($dirtyFrom)) {
                    $missing->orWhere('nhl_games.start_time_utc', '>', $dirtyFrom);
                }
                if (data_get($run->options, 'workstream_pipeline')) {
                    $missing->orWhereExists(function ($players) use ($contextVersion, $modelRunId): void {
                        $players->selectRaw('1')->from('nhl_player_game_pregame_contexts as audit_player')
                            ->whereColumn('audit_player.nhl_game_id', 'nhl_games.nhl_game_id')
                            ->where('audit_player.model_run_id', $modelRunId)->where('audit_player.context_version', $contextVersion)
                            ->where(fn ($incomplete) => $incomplete->whereNull('audit_player.metrics->individual_strength_version')
                                ->orWhereExists(fn ($metric) => $metric->selectRaw('1')->from('nhl_player_game_pregame_context_metrics as audit_metric')
                                    ->whereColumn('audit_metric.player_context_id', 'audit_player.id')
                                    ->where('audit_metric.metric_key', 'individual_missing_games')->where('audit_metric.value', '>', 0)
                                    ->whereNotIn('audit_metric.window_key', ['train', 'venue_train', 'opponent_train'])));
                    });
                }
            });
        }

        $games = $query->orderBy('game_date')
            ->orderBy('start_time_utc')
            ->orderBy('nhl_game_id')
            ->get(['nhl_game_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id', 'game_state']);

        $blockers = [];
        if ((bool) data_get($options, 'source_preflight', false)) {
            // Batch source-presence checks; do not calculate histories or change imported facts.
            foreach ($games->chunk(500) as $batch) {
                $summaries = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $batch->pluck('nhl_game_id'))
                    ->select('nhl_game_id', 'nhl_team_id')->distinct()->get()->groupBy('nhl_game_id');
                foreach ($batch as $game) {
                    $reasons = [];
                    if ($game->start_time_utc === null) {
                        $reasons[] = 'Missing scheduled start time';
                    }
                    foreach (['home', 'away'] as $side) {
                        $team = $game->{$side.'_team_id'};
                        if ($team === null || (int) $team <= 0) {
                            $reasons[] = 'Missing '.$side.' team identity';
                        } elseif (in_array($game->game_state, ['OFF', 'FINAL'], true)
                            && ! $summaries->get($game->nhl_game_id, collect())->contains('nhl_team_id', $team)) {
                            $reasons[] = 'Missing '.$side.' player summaries (team '.$team.')';
                        }
                    }
                    if ($reasons === []) {
                        $reasons = $sourceGaps[(int) $game->nhl_game_id] ?? [];
                    }
                    if ($reasons !== []) {
                        $blockers[(int) $game->nhl_game_id] = $reasons;
                    }
                }
            }
        }

        DB::transaction(function () use ($run, $games, $options, $blockers, $sourceAudit): void {
            $fresh = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->findOrFail($run->id);
            if ($fresh->status !== NhlPregameContextRun::STATUS_QUEUED) {
                return;
            }

            $now = now();
            $rows = $games->values()->map(fn (object $game, int $index): array => [
                'run_id' => $fresh->id,
                'nhl_game_id' => $game->nhl_game_id,
                'game_date' => $game->game_date,
                'sequence' => $index + 1,
                ...($fresh->pregame_requested_at === null ? [] : ['pregame_requested_at' => $fresh->pregame_requested_at]),
                'state' => isset($blockers[$game->nhl_game_id]) ? NhlPregameContextRunGame::STATE_BLOCKED : NhlPregameContextRunGame::STATE_PENDING,
                ...((bool) data_get($options, 'source_preflight', false) ? [
                    'readiness' => json_encode(['source_blockers' => $blockers[$game->nhl_game_id] ?? [], 'source_diagnostics' => $sourceAudit[$game->nhl_game_id] ?? []], JSON_THROW_ON_ERROR),
                    'last_error' => isset($blockers[$game->nhl_game_id]) ? implode('; ', $blockers[$game->nhl_game_id]) : null,
                ] : []),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('nhl_pregame_context_run_games')->upsert(
                    $chunk,
                    ['run_id', 'nhl_game_id'],
                    ['game_date', 'sequence', 'updated_at']
                );
            }

            if (in_array(data_get($fresh->options, 'pipeline_version'), ['game_day_batch_v1', self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE, self::CHECKPOINT_PIPELINE], true)) {
                $dayRows = collect($rows)->groupBy('game_date')->map(fn (Collection $dateRows, string $date): array => [
                    'run_id' => $fresh->id,
                    'game_date' => $date,
                    'context_state' => $dateRows->every(fn (array $row): bool => $row['state'] === 'blocked') ? 'complete' : 'pending',
                    'league_state' => $dateRows->every(fn (array $row): bool => $row['state'] === 'blocked') ? 'complete' : 'pending',
                    'game_count' => $dateRows->count(),
                    'blocked_games' => $dateRows->where('state', 'blocked')->count(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all();
                foreach (array_chunk($dayRows, 500) as $chunk) {
                    DB::table('nhl_pregame_context_run_days')->upsert(
                        $chunk,
                        ['run_id', 'game_date'],
                        ['game_count', 'updated_at']
                    );
                }
                if ((bool) data_get($options, 'source_preflight', false)) {
                    $options['source_blocked_days'] = collect($dayRows)->where('game_count', '>', 0)
                        ->filter(fn (array $day): bool => $day['blocked_games'] === $day['game_count'])->count();
                }
            }

            $fresh->update([
                'status' => $rows === [] ? NhlPregameContextRun::STATUS_COMPLETED : NhlPregameContextRun::STATUS_RUNNING,
                'options' => array_merge($fresh->options ?? [], $options, [
                    'up_to_date' => $rows === [] && (bool) data_get($fresh->options, 'only_missing', false),
                ]),
                'total_games' => count($rows),
                'blocked_games' => count($blockers),
                'last_error' => null,
                ...($rows === [] && $fresh->pregame_requested_at !== null ? ['pregame_completed_at' => $now] : []),
            ]);
            if (data_get($fresh->options, 'trigger') === 'prediction') {
                foreach ($fresh->days()->get() as $day) {
                    app(NhlPregameLeagueResults::class)->reuseDayReferences($fresh, $day);
                }
            }
        });

        if (data_get($run->options, 'workstream_pipeline') && in_array($run->fresh()->status, ['running', 'completed'], true)) {
            app(NhlPregameWorkstreams::class)->seed($run->fresh());
        } elseif ($run->fresh()->status === NhlPregameContextRun::STATUS_RUNNING) {
            LoadNhlPregameContextRunJob::dispatch($run->id);
        }
    }

    /** Claim and dispatch one bounded page from the earliest unfinished date. */
    public function load(int $runId): void
    {
        $run = NhlPregameContextRun::query()->find($runId);
        if (data_get($run?->options, 'workstream_pipeline')) {
            app(NhlPregameWorkstreams::class)->coordinate((int) $run->model_run_id);

            return;
        }
        if (in_array(data_get($run?->options, 'pipeline_version'), ['game_day_batch_v1', self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE, self::CHECKPOINT_PIPELINE], true)) {
            $this->loadDayBatch($runId);
            $this->announceCompletedPredictionDay($runId);

            return;
        }

        $lock = Cache::lock("nhl-pregame-context-run-loader:{$runId}", 30);
        if (! $lock->get()) {
            return;
        }

        try {
            $work = DB::transaction(function () use ($runId): array {
                $run = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->find($runId);
                if ($run === null || ! in_array($run->status, [
                    NhlPregameContextRun::STATUS_RUNNING,
                    NhlPregameContextRun::STATUS_PAUSING,
                ], true)) {
                    return ['game_ids' => [], 'finalize_date' => null];
                }

                if ($run->status === NhlPregameContextRun::STATUS_PAUSING) {
                    $hasProcessingGames = NhlPregameContextRunGame::query()->where('run_id', $runId)
                        ->where('state', NhlPregameContextRunGame::STATE_PROCESSING)->exists();
                    $hasProcessingBenchmarks = collect(data_get($run->options, 'league_benchmarks', []))
                        ->contains(fn (mixed $status): bool => $status === 'processing');

                    if (! $hasProcessingGames && ! $hasProcessingBenchmarks) {
                        $this->refreshRunCounts($run);
                        $run->update(['status' => NhlPregameContextRun::STATUS_PAUSED]);
                    }

                    return ['game_ids' => [], 'finalize_date' => null];
                }

                $dates = NhlPregameContextRunGame::query()->where('run_id', $runId)
                    ->distinct()->orderBy('game_date')->pluck('game_date');
                $date = null;
                foreach ($dates as $candidateDate) {
                    if (data_get($run->options, 'league_benchmarks.'.$candidateDate) !== 'complete') {
                        $date = (string) $candidateDate;
                        break;
                    }
                }

                if ($date === null) {
                    $this->refreshRunCounts($run);
                    $run->update(['status' => NhlPregameContextRun::STATUS_COMPLETED, 'current_game_date' => null]);
                    app(NhlSatPregameWorkspace::class)->afterMaintenance((int) $run->model_run_id);

                    return ['game_ids' => [], 'finalize_date' => null];
                }

                $dateWork = NhlPregameContextRunGame::query()->where('run_id', $runId)->whereDate('game_date', $date);
                $hasPending = (clone $dateWork)->whereIn('state', [
                    NhlPregameContextRunGame::STATE_PENDING,
                    NhlPregameContextRunGame::STATE_READY,
                ])->exists();
                $hasProcessing = (clone $dateWork)->where('state', NhlPregameContextRunGame::STATE_PROCESSING)->exists();

                if (! $hasPending && ! $hasProcessing) {
                    if (data_get($run->options, 'league_benchmarks.'.$date) === 'processing') {
                        return ['game_ids' => [], 'finalize_date' => null];
                    }

                    $options = $run->options ?? [];
                    data_set($options, 'league_benchmarks.'.$date, 'processing');
                    $run->update(['options' => $options, 'current_game_date' => $date]);

                    return ['game_ids' => [], 'finalize_date' => $date];
                }

                $run->update(['current_game_date' => $date]);
                NhlPregameContextRunGame::query()
                    ->where('run_id', $runId)
                    ->whereDate('game_date', $date)
                    ->where('state', NhlPregameContextRunGame::STATE_PENDING)
                    ->update(['state' => NhlPregameContextRunGame::STATE_READY, 'updated_at' => now()]);

                $work = NhlPregameContextRunGame::query()
                    ->where('run_id', $runId)
                    ->whereDate('game_date', $date)
                    ->where('state', NhlPregameContextRunGame::STATE_READY)
                    ->orderBy('sequence')
                    ->lockForUpdate()
                    ->limit(self::DISPATCH_PAGE_SIZE)
                    ->get();

                if ($work->isEmpty()) {
                    $this->refreshRunCounts($run);

                    return ['game_ids' => [], 'finalize_date' => null];
                }

                $ids = $work->pluck('nhl_game_id')->map(fn (mixed $id): int => (int) $id)->all();
                NhlPregameContextRunGame::query()
                    ->where('run_id', $runId)
                    ->whereIn('nhl_game_id', $ids)
                    ->update([
                        'state' => NhlPregameContextRunGame::STATE_PROCESSING,
                        'attempts' => DB::raw('attempts + 1'),
                        'started_at' => now(),
                        'updated_at' => now(),
                    ]);
                $this->refreshRunCounts($run);

                return ['game_ids' => $ids, 'finalize_date' => null];
            });

            foreach ($work['game_ids'] as $gameId) {
                BuildNhlPregameContextGameJob::dispatch($runId, $gameId);
            }
            if ($work['finalize_date'] !== null) {
                CalculateNhlPregameContextLeagueMetricsJob::dispatch($runId, $work['finalize_date']);
            }
        } finally {
            $lock->release();
        }
        $this->announceCompletedPredictionDay($runId);
    }

    /** Identify a fully committed date, including league comparisons and unblocked selected games. */
    public function isContextDayComplete(int $runId, string $date): bool
    {
        if (! $this->isScalarContextDayComplete($runId, $date)) {
            return false;
        }
        $run = NhlPregameContextRun::query()->find($runId);
        $model = NhlModelRun::query()->find($run->model_run_id);
        if ($model === null) {
            return false;
        }
        $games = DB::table('nhl_games')->whereIn('nhl_game_id', $run->games()->whereDate('game_date', $date)->select('nhl_game_id'))->get();

        return $games->every(fn ($game) => app(NhlPregameEngineInputs::class)->ready($model, $game));
    }

    /** Scalar snapshots and comparisons can finish before final engine inputs are published. */
    private function isScalarContextDayComplete(int $runId, string $date): bool
    {
        $run = NhlPregameContextRun::query()->find($runId);
        if ($run === null || ! in_array($run->status, ['running', 'pausing', 'paused', 'completed'], true)) {
            return false;
        }
        $games = $run->games()->whereDate('game_date', $date);
        if (! (clone $games)->exists() || (clone $games)->where('state', '<>', 'complete')->exists()) {
            return false;
        }
        $pipeline = data_get($run->options, 'pipeline_version');
        if (! in_array($pipeline, ['game_day_batch_v1', self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE, self::CHECKPOINT_PIPELINE], true)) {
            return data_get($run->options, 'league_benchmarks.'.$date) === 'complete';
        }

        return $run->days()->whereDate('game_date', $date)->where('context_state', 'complete')->where('league_state', 'complete')
            ->when($pipeline === self::THREE_STAGE_PIPELINE, fn ($query) => $query->where('comparison_state', 'complete'))->exists();
    }

    /** Publication of complete engine inputs rechecks the existing daily readiness event. */
    public function engineInputsPublished(int $modelId, int $gameId): void
    {
        foreach (DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $modelId)->where('nhl_game_id', $gameId)
            ->distinct()->pluck('run_id') as $runId) {
            $this->announceCompletedPredictionDay((int) $runId);
        }
    }

    /** Bind unfinished full-build timing to the exact input admitted from its context. */
    public function bindPreparedTiming(int $buildId): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('nhl_pregame_context_run_games', 'prepared_input_build_id')) {
            return;
        }
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);
        if ($build === null || $build->kind !== 'engine' || $build->stale) {
            return;
        }
        $owners = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $build->model_run_id)
            ->where('nhl_game_id', $build->nhl_game_id)->pluck('run_id')->all();
        $runs = NhlPregameContextRun::query()->where('model_run_id', $build->model_run_id)
            ->where('pregame_timing_scope', 'full_inputs')->whereNotNull('pregame_requested_at')
            ->whereNull('pregame_completed_at')->whereNotIn('status', ['stopped', 'failed', 'paused', 'pausing'])
            ->whereHas('games', fn ($q) => $q->where('nhl_game_id', $build->nhl_game_id)->whereNull('pregame_completed_at'))->get();
        foreach ($runs as $run) {
            $requestedCutoff = data_get($run->options, 'prediction_evidence.'.$build->nhl_game_id.'.cutoff_at');
            if (! in_array($run->id, $owners) && ($requestedCutoff === null
                || ! \Carbon\CarbonImmutable::parse($requestedCutoff, 'UTC')->equalTo(\Carbon\CarbonImmutable::parse($build->source_cutoff_at)))) {
                continue;
            }
            DB::transaction(function () use ($run, $build): void {
                NhlPregameContextRun::query()->whereKey($run->id)->lockForUpdate()->first();
                NhlPregameContextRunGame::query()->where('run_id', $run->id)->where('nhl_game_id', $build->nhl_game_id)
                    ->whereNull('pregame_completed_at')->whereNotNull('pregame_requested_at')
                    ->update(['prepared_input_build_id' => $build->id]);
            });
        }
        if ($build->status === 'prepared') {
            $this->recordPreparedTiming($buildId);
        }
    }

    /** Commit timing after input publication, outside the calculation's preparation-row lock. */
    public function recordPreparedTiming(int $buildId): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('nhl_pregame_context_run_games', 'prepared_input_build_id')) {
            return;
        }
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);
        if ($build === null || $build->kind !== 'engine' || $build->status !== 'prepared'
            || $build->stale || $build->published_at === null) {
            return;
        }
        $runs = NhlPregameContextRunGame::query()->where('prepared_input_build_id', $buildId)
            ->whereNull('pregame_completed_at')->pluck('run_id')->unique();
        foreach ($runs as $runId) {
            DB::transaction(function () use ($runId, $buildId, $build): void {
                $run = NhlPregameContextRun::query()->whereKey($runId)->lockForUpdate()->first();
                if ($run === null || $run->pregame_timing_scope !== 'full_inputs') {
                    return;
                }
                foreach ($run->games()->where('prepared_input_build_id', $buildId)->whereNull('pregame_completed_at')
                    ->whereNotNull('pregame_requested_at')->get() as $game) {
                    $at = \Carbon\CarbonImmutable::parse($build->published_at)->max($game->pregame_requested_at);
                    $game->update(['pregame_completed_at' => $at]);
                }
                $this->refreshPregameTiming($run);
            });
        }
    }

    /** Finish only the explicitly requested scope; scalar completion cannot finish a full build. */
    public function refreshPregameTiming(NhlPregameContextRun $run): void
    {
        if ($run->pregame_requested_at === null || $run->pregame_completed_at !== null) {
            return;
        }
        if ($run->pregame_timing_scope === 'context') {
            $games = $run->games()->where('state', 'complete')->whereNotNull('pregame_requested_at')
                ->whereNull('pregame_completed_at')->whereNotNull('completed_at');
            if (in_array(data_get($run->options, 'pipeline_version'), [self::CHECKPOINT_PIPELINE, self::THREE_STAGE_PIPELINE, self::RESULTS_PIPELINE], true)) {
                $games->whereNotNull('comparisons_completed_at');
            }
            $games->update(['pregame_completed_at' => DB::raw('COALESCE(comparisons_completed_at, completed_at)')]);
        }
        $counts = $run->games()->selectRaw('COUNT(*) as total, COUNT(pregame_completed_at) as completed, MAX(pregame_completed_at) as ended')->first();
        if ((int) $counts->total === (int) $run->total_games && (int) $counts->total === (int) $counts->completed
            && ((int) $counts->total > 0 || $run->status === 'completed')) {
            NhlPregameContextRun::query()->whereKey($run->id)->whereNull('pregame_completed_at')
                ->update(['pregame_completed_at' => $counts->ended ?? now('UTC')]);
        }
    }

    /** Readiness notices coalesce at queue admission without blocking unrelated historical dates. */
    private function announceCompletedPredictionDay(int $runId): void
    {
        $date = now('America/Toronto')->toDateString();
        $run = NhlPregameContextRun::query()->find($runId);
        if ($run?->model_run_id !== null && in_array($run->status, ['running', 'pausing', 'paused', 'completed'], true)) {
            // A requested repair may commit after midnight or belong to an earlier game date.
            $requested = array_map('intval', array_keys(data_get($run->options, 'prediction_evidence', [])));
            foreach ($run->games()->whereIn('nhl_game_id', $requested)->whereDate('game_date', '<>', $date)
                ->where('state', 'complete')->whereNotNull('comparisons_completed_at')->get() as $game) {
                \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $run->model_run_id, (int) $game->nhl_game_id,
                    data_get($run->options, 'prediction_evidence.'.$game->nhl_game_id.'.cutoff_at'), false,
                    (bool) data_get($run->options, 'urgent', false));
            }
        }
        if ($run?->model_run_id !== null && $this->isScalarContextDayComplete($runId, $date)) {
            foreach ($run->games()->whereDate('game_date', $date)->pluck('nhl_game_id') as $gameId) {
                \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $run->model_run_id, (int) $gameId);
            }
            if (! $this->isContextDayComplete($runId, $date)) {
                return;
            }
            $event = new \App\Events\NhlPregameContextDayCompleted($runId, (int) $run->model_run_id, $date);
            try {
                event($event);
            } catch (\Throwable $error) {
                // Queue publication failed; a later loader notice must be able to try again.
                Cache::forget($event->predictionTriggerKey());
                throw $error;
            }
        }
    }

    /** Claim bounded context-day and independent league-average work for new model runs. */
    private function loadDayBatch(int $runId): void
    {
        $lock = Cache::lock("nhl-pregame-context-run-loader:{$runId}", 30);
        if (! $lock->get()) {
            $this->scheduleRecovery($runId);

            return;
        }

        try {
            $claimed = DB::transaction(function () use ($runId): array {
                $run = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->find($runId);
                if ($run === null || ! in_array($run->status, [NhlPregameContextRun::STATUS_RUNNING, NhlPregameContextRun::STATUS_PAUSING], true)) {
                    return ['context' => [], 'league' => [], 'comparison' => []];
                }

                $this->recoverExpiredDayClaims($run);

                $checkpointed = data_get($run->options, 'pipeline_version') === self::CHECKPOINT_PIPELINE;
                $leagueFirst = $checkpointed || data_get($run->options, 'pipeline_version') === self::RESULTS_PIPELINE;
                $independent = $leagueFirst || data_get($run->options, 'pipeline_version') === self::THREE_STAGE_PIPELINE;
                $activeComparisons = $independent && ! $leagueFirst ? NhlPregameContextRunDay::query()->where('run_id', $runId)
                    ->where('comparison_state', NhlPregameContextRunDay::STATE_PROCESSING)->count() : 0;
                $activeContextCount = NhlPregameContextRunDay::query()->where('run_id', $runId)
                    ->where('context_state', NhlPregameContextRunDay::STATE_PROCESSING)->count();
                $activeLeagueCount = NhlPregameContextRunDay::query()->where('run_id', $runId)
                    ->where('league_state', NhlPregameContextRunDay::STATE_PROCESSING)->count();

                if ($run->status === NhlPregameContextRun::STATUS_PAUSING) {
                    if ($activeContextCount === 0 && $activeLeagueCount === 0 && $activeComparisons === 0) {
                        $this->refreshRunCounts($run);
                        $run->update(['status' => NhlPregameContextRun::STATUS_PAUSED]);
                    }

                    return ['context' => [], 'league' => [], 'comparison' => []];
                }

                // A worker with stale code can seed game rows without creating day rows.
                // An empty day query must never mean that the selected games are finished.
                $missingDays = NhlPregameContextRunGame::query()->where('run_id', $runId)
                    ->whereNotExists(function ($day): void {
                        $day->selectRaw('1')->from('nhl_pregame_context_run_days as run_day')
                            ->whereColumn('run_day.run_id', 'nhl_pregame_context_run_games.run_id')
                            ->whereColumn('run_day.game_date', 'nhl_pregame_context_run_games.game_date');
                    })->exists();
                $noDaysForSelectedGames = (int) $run->total_games > 0
                    && ! NhlPregameContextRunDay::query()->where('run_id', $runId)->exists();
                if ($missingDays || $noDaysForSelectedGames) {
                    $this->refreshRunCounts($run);
                    $run->update([
                        'status' => NhlPregameContextRun::STATUS_FAILED,
                        'last_error' => 'Pregame game-day work is missing. Reload all projections workers, then start Build Pregame again.',
                    ]);

                    return ['context' => [], 'league' => [], 'comparison' => []];
                }

                $limits = $this->workspaceLimits($run);
                $contextDays = collect();
                $availableSlots = max(0, ($independent ? $limits['context'] : 2) - $activeContextCount);
                if ($availableSlots > 0) {
                    $contextDays = NhlPregameContextRunDay::query()->where('run_id', $runId)
                        ->where('context_state', NhlPregameContextRunDay::STATE_PENDING)
                        ->when($leagueFirst, fn ($query) => $query->where('league_state', NhlPregameContextRunDay::STATE_COMPLETE))
                        ->orderBy('game_date')->limit($availableSlots)->lockForUpdate()->get();
                    foreach ($contextDays as $day) {
                        $day->update([
                            'context_state' => NhlPregameContextRunDay::STATE_PROCESSING,
                            'attempts' => DB::raw('attempts + 1'),
                            'context_started_at' => $checkpointed ? ($day->context_started_at ?? now()) : now(),
                            ...($checkpointed ? $this->dayLease('context') : []),
                        ]);
                        if ($checkpointed) {
                            continue;
                        }
                        NhlPregameContextRunGame::query()->where('run_id', $runId)->whereDate('game_date', $day->game_date)
                            ->whereIn('state', [NhlPregameContextRunGame::STATE_PENDING, NhlPregameContextRunGame::STATE_READY])
                            ->update([
                                'state' => NhlPregameContextRunGame::STATE_PROCESSING,
                                'attempts' => DB::raw('attempts + 1'),
                                'started_at' => now(),
                                'updated_at' => now(),
                            ]);
                    }
                }

                $leagueDays = [];
                $availableLeagueSlots = max(0, ($independent ? $limits['league'] : 2) - $activeLeagueCount);
                // Bound transient peer storage while allowing configured worker concurrency.
                $lookahead = max($limits['league'], (int) config('nhl-pregame.league_lookahead_days', 8));
                $preparedDays = $checkpointed ? NhlPregameContextRunDay::query()->where('run_id', $runId)
                    ->where('context_state', '<>', 'complete')->where(fn ($query) => $query->whereIn('league_state', ['complete', 'processing'])
                    ->orWhere('league_cursor', '>', 0)->orWhere('league_entity_cursor', '>', 0))->count() : 0;
                while ($availableLeagueSlots > 0) {
                    $leagueDay = NhlPregameContextRunDay::query()->where('run_id', $runId)
                        ->when(! $independent, fn ($query) => $query->where('context_state', NhlPregameContextRunDay::STATE_COMPLETE))
                        ->where('league_state', NhlPregameContextRunDay::STATE_PENDING)
                        ->when($checkpointed && $preparedDays >= $lookahead, fn ($query) => $query->where(fn ($partial) => $partial->where('league_cursor', '>', 0)->orWhere('league_entity_cursor', '>', 0)))
                        ->when(! $independent, fn ($query) => $query->whereNotExists(function ($priorDay) use ($runId): void {
                            $priorDay->selectRaw('1')->from('nhl_pregame_context_run_days as prior_day')
                                ->whereColumn('prior_day.run_id', 'nhl_pregame_context_run_days.run_id')
                                ->whereColumn('prior_day.game_date', '<', 'nhl_pregame_context_run_days.game_date')
                                ->where('prior_day.run_id', $runId)
                                ->where('prior_day.context_state', '<>', NhlPregameContextRunDay::STATE_COMPLETE);
                        }))
                        ->orderBy('game_date')->lockForUpdate()->first();
                    if ($leagueDay !== null) {
                        $leagueDay->update([
                            'league_state' => NhlPregameContextRunDay::STATE_PROCESSING,
                            'league_started_at' => $checkpointed ? ($leagueDay->league_started_at ?? now()) : now(),
                            ...($checkpointed ? $this->dayLease('league') : []),
                        ]);
                        if ($checkpointed && (int) $leagueDay->league_cursor === 0) {
                            $preparedDays++;
                        }
                        $leagueDays[] = (int) $leagueDay->id;
                        $availableLeagueSlots--;
                    } else {
                        break;
                    }
                }

                $comparisonDays = [];
                $comparisonSlots = $independent && ! $leagueFirst ? max(0, max(1, (int) config('nhl-pregame.comparison_concurrency', 2)) - $activeComparisons) : 0;
                if ($comparisonSlots > 0) {
                    $ready = NhlPregameContextRunDay::query()->where('run_id', $runId)
                        ->where('context_state', NhlPregameContextRunDay::STATE_COMPLETE)
                        ->where('league_state', NhlPregameContextRunDay::STATE_COMPLETE)
                        ->where('comparison_state', NhlPregameContextRunDay::STATE_PENDING)
                        ->orderBy('game_date')->limit($comparisonSlots)->lockForUpdate()->get();
                    foreach ($ready as $day) {
                        $day->update(['comparison_state' => NhlPregameContextRunDay::STATE_PROCESSING, 'comparison_started_at' => now()]);
                        $comparisonDays[] = (int) $day->id;
                    }
                }

                $unfinished = NhlPregameContextRunDay::query()->where('run_id', $runId)
                    ->where(function ($query) use ($independent, $leagueFirst): void {
                        $query->whereIn('context_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING])
                            ->orWhereIn('league_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING]);
                        if ($independent && ! $leagueFirst) {
                            $query->orWhereIn('comparison_state', [NhlPregameContextRunDay::STATE_PENDING, NhlPregameContextRunDay::STATE_PROCESSING]);
                        }
                    })->exists();
                if (! $unfinished) {
                    $this->refreshRunCounts($run);
                    $unfinishedGames = NhlPregameContextRunGame::query()->where('run_id', $runId)
                        ->whereNotIn('state', [NhlPregameContextRunGame::STATE_COMPLETE, NhlPregameContextRunGame::STATE_BLOCKED])
                        ->exists();
                    $accountedGames = (int) $run->completed_games + (int) $run->blocked_games;
                    if ($unfinishedGames || $accountedGames !== (int) $run->total_games) {
                        $run->update([
                            'status' => NhlPregameContextRun::STATUS_FAILED,
                            'last_error' => 'Pregame day progress does not match the selected games. Reload all projections workers, then start Build Pregame again.',
                        ]);
                    } else {
                        $run->update(['status' => NhlPregameContextRun::STATUS_COMPLETED, 'current_game_date' => null]);
                        app(NhlSatPregameWorkspace::class)->afterMaintenance((int) $run->model_run_id);
                    }
                }
                if ($independent && $unfinished) {
                    $this->refreshRunCounts($run);
                }

                return [
                    'context' => $contextDays->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
                    'league' => $leagueDays,
                    'comparison' => $comparisonDays,
                    'claims' => $checkpointed ? NhlPregameContextRunDay::query()
                        ->whereIn('id', array_merge($contextDays->pluck('id')->all(), $leagueDays))
                        ->get(['id', 'league_claim_token', 'context_claim_token'])->keyBy('id')->all() : [],
                ];
            });

            $checkpointed = data_get(NhlPregameContextRun::query()->find($runId)?->options, 'pipeline_version') === self::CHECKPOINT_PIPELINE;
            foreach ($claimed['league'] as $dayId) {
                if ($checkpointed) {
                    CalculateNhlPregameLeagueBatchJob::dispatch($runId, $dayId, $claimed['claims'][$dayId]->league_claim_token);
                } else {
                    CalculateNhlPregameContextRunDayLeagueAveragesJob::dispatch($runId, $dayId);
                }
            }
            foreach ($claimed['context'] as $dayId) {
                if ($checkpointed) {
                    BuildNhlPregameContextDayBatchJob::dispatch($runId, $dayId, $claimed['claims'][$dayId]->context_claim_token);
                } else {
                    BuildNhlPregameContextDayJob::dispatch($runId, $dayId);
                }
            }
            foreach ($claimed['comparison'] as $dayId) {
                CompareNhlPregameContextRunDayJob::dispatch($runId, $dayId);
            }
        } finally {
            $lock->release();
        }
        $this->scheduleRecovery($runId);
    }

    /** Check one immutable delivery token; an expired or replaced delivery cannot commit. */
    public function ownsDayClaim(int $runId, int $dayId, string $stage, ?string $token): bool
    {
        if (! in_array($stage, ['league', 'context'], true)) {
            return false;
        }

        return NhlPregameContextRunDay::query()->whereKey($dayId)->where('run_id', $runId)
            ->where($stage.'_state', 'processing')->where($stage.'_claim_token', $token)
            ->when($token !== null, fn ($query) => $query->where($stage.'_claim_expires_at', '>', now()))->exists();
    }

    /** Give an unchanged, still-owned delivery its full execution lease after queue waiting. */
    public function startDayClaim(int $runId, int $dayId, string $stage, ?string $token): bool
    {
        if (! in_array($stage, ['league', 'context'], true)) {
            return false;
        }

        return DB::transaction(function () use ($runId, $dayId, $stage, $token): bool {
            $run = NhlPregameContextRun::query()->whereKey($runId)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->first();
            if ($run === null || data_get($run->options, 'pipeline_version') !== self::CHECKPOINT_PIPELINE
                || ! in_array($run->status, ['running', 'pausing'], true)
                || ! $this->ownsDayClaim($runId, $dayId, $stage, $token)) {
                return false;
            }
            NhlPregameContextRunDay::query()->whereKey($dayId)->where('run_id', $runId)
                ->where($stage.'_claim_token', $token)->update([
                    $stage.'_claim_expires_at' => $this->dayLease($stage)[$stage.'_claim_expires_at'],
                    'updated_at' => now(),
                ]);

            return true;
        });
    }

    /** Retry only a genuine timeout, fencing its old delivery and retaining all committed work. */
    public function retryTimedOutDay(int $runId, int $dayId, string $stage, ?string $token, \Throwable $exception): bool
    {
        if (! $exception instanceof TimeoutExceededException || ! in_array($stage, ['league', 'context'], true)) {
            return false;
        }
        $retry = DB::transaction(function () use ($runId, $dayId, $stage, $token, $exception): bool {
            $run = NhlPregameContextRun::query()->whereKey($runId)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->first();
            if ($run === null || data_get($run->options, 'pipeline_version') !== self::CHECKPOINT_PIPELINE
                || ! in_array($run->status, ['running', 'pausing'], true)
                || ! $this->ownsDayClaim($runId, $dayId, $stage, $token)) {
                return false;
            }
            $day = NhlPregameContextRunDay::query()->whereKey($dayId)->firstOrFail();
            $game = $stage === 'context' ? $run->games()->whereDate('game_date', $day->game_date)
                ->where('state', 'processing')->orderBy('sequence')->first() : null;
            $checkpoint = $stage === 'league'
                ? implode(':', [$day->league_cursor, $day->league_entity_cursor, $day->league_seconds])
                : ($game === null ? 'cleanup' : $game->nhl_game_id.':'.($game->snapshot_completed_at === null ? 'snapshot' : 'comparisons'));
            $key = $stage.':'.$dayId;
            $options = $run->options ?? [];
            $previous = $options['timeout_retries'][$key] ?? [];
            $attempts = ($previous['checkpoint'] ?? null) === $checkpoint ? (int) ($previous['attempts'] ?? 0) : 0;
            if ($attempts >= max(0, (int) config('nhl-pregame.timeout_retries', 3))) {
                return false;
            }
            $options['timeout_retries'][$key] = ['checkpoint' => $checkpoint, 'attempts' => $attempts + 1];
            $run->update(['options' => $options]);
            $day->update([$stage.'_state' => 'pending', $stage.'_claim_token' => (string) Str::uuid(),
                $stage.'_claim_expires_at' => null,
                'last_error' => mb_strimwidth('Automatic timeout retry '.($attempts + 1).': '.$exception->getMessage(), 0, 2000)]);

            return true;
        });
        if ($retry) {
            LoadNhlPregameContextRunJob::dispatch($runId)
                ->delay(now()->addSeconds(max(1, (int) config('nhl-pregame.timeout_retry_delay_seconds', 10))));
        }

        return $retry;
    }

    /** Clear a recovered checkpoint's consecutive-timeout budget under the caller's parent run lock. */
    public function clearDayTimeoutRetries(NhlPregameContextRun $run, int $dayId, string $stage): void
    {
        $options = $run->options ?? [];
        $key = $stage.':'.$dayId;
        if (! isset($options['timeout_retries'][$key])) {
            return;
        }
        unset($options['timeout_retries'][$key]);
        if ($options['timeout_retries'] === []) {
            unset($options['timeout_retries']);
        }
        $run->update(['options' => $options]);
    }

    /** Create a delivery fence with enough time for queue wait, bounded execution, and cleanup. */
    private function dayLease(string $stage): array
    {
        $timeout = $stage === 'league' ? (new CalculateNhlPregameLeagueBatchJob(0, 0))->timeout
            : (new BuildNhlPregameContextDayBatchJob(0, 0))->timeout;

        return [$stage.'_claim_token' => (string) Str::uuid(),
            $stage.'_claim_expires_at' => now()->addSeconds($timeout + max(60, (int) config('nhl-pregame.claim_grace_seconds', 120)))];
    }

    /** Reclaim abandoned checkpoint work under the parent fence without discarding committed pages. */
    private function recoverExpiredDayClaims(NhlPregameContextRun $run): void
    {
        if (data_get($run->options, 'pipeline_version') !== self::CHECKPOINT_PIPELINE) {
            return;
        }
        foreach (['league', 'context'] as $stage) {
            NhlPregameContextRunDay::query()->where('run_id', $run->id)->where($stage.'_state', 'processing')
                ->where(function ($query) use ($stage): void {
                    $query->where($stage.'_claim_expires_at', '<=', now())
                        ->orWhere(fn ($legacy) => $legacy->whereNull($stage.'_claim_token')
                            ->where('updated_at', '<=', now()->subSeconds(1800 + max(60, (int) config('nhl-pregame.claim_grace_seconds', 120)))));
                })->update([$stage.'_state' => 'pending', $stage.'_claim_token' => (string) Str::uuid(),
                    $stage.'_claim_expires_at' => null, 'updated_at' => now()]);
        }
    }

    /** Mark an independently calculated day benchmark as complete. */
    public function markRunDayLeagueComplete(int $runId, int $runDayId): void
    {
        NhlPregameContextRunDay::query()->where('run_id', $runId)->whereKey($runDayId)
            ->where('league_state', NhlPregameContextRunDay::STATE_PROCESSING)
            ->update([
                'league_state' => NhlPregameContextRunDay::STATE_COMPLETE,
                'league_completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    /** Mark the final comparison stage complete after its bounded writes succeed. */
    public function markRunDayComparisonsComplete(int $runId, int $runDayId): void
    {
        NhlPregameContextRunDay::query()->where('run_id', $runId)->whereKey($runDayId)
            ->where('comparison_state', NhlPregameContextRunDay::STATE_PROCESSING)->update([
                'comparison_state' => NhlPregameContextRunDay::STATE_COMPLETE,
                'comparison_completed_at' => now(), 'updated_at' => now(),
            ]);
    }

    /** Mark day-level league comparisons complete before advancing the run. */
    public function markLeagueBenchmarksComplete(int $runId, string $gameDate): void
    {
        DB::transaction(function () use ($runId, $gameDate): void {
            $run = NhlPregameContextRun::query()->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->find($runId);
            if ($run === null || ! in_array($run->status, [
                NhlPregameContextRun::STATUS_RUNNING,
                NhlPregameContextRun::STATUS_PAUSING,
            ], true)) {
                return;
            }

            $options = $run->options ?? [];
            data_set($options, 'league_benchmarks.'.$gameDate, 'complete');
            $run->update(['options' => $options]);
        });
    }

    /** Update cached counters from durable work rows. */
    public function refreshRunCounts(NhlPregameContextRun $run): void
    {
        $recovery = DB::connection()->getQueryGrammar()->wrap('readiness->source_recovery->pending');
        $counts = NhlPregameContextRunGame::query()->where('run_id', $run->id)
            ->selectRaw('SUM(CASE WHEN state = ? THEN 1 ELSE 0 END) as ready_games', [NhlPregameContextRunGame::STATE_READY])
            ->selectRaw('SUM(CASE WHEN state = ? THEN 1 ELSE 0 END) as processing_games', [NhlPregameContextRunGame::STATE_PROCESSING])
            ->selectRaw('SUM(CASE WHEN state = ? THEN 1 ELSE 0 END) as completed_games', [NhlPregameContextRunGame::STATE_COMPLETE])
            ->selectRaw("SUM(CASE WHEN state = ? OR (state NOT IN ('complete', 'failed', 'stopped') AND CAST({$recovery} AS VARCHAR(8)) IN ('true', '1')) THEN 1 ELSE 0 END) as blocked_games", [NhlPregameContextRunGame::STATE_BLOCKED])
            ->selectRaw('SUM(CASE WHEN state = ? THEN 1 ELSE 0 END) as failed_games', [NhlPregameContextRunGame::STATE_FAILED])
            ->first();

        $run->update([
            'ready_games' => (int) ($counts->ready_games ?? 0),
            'processing_games' => (int) ($counts->processing_games ?? 0),
            'completed_games' => (int) ($counts->completed_games ?? 0),
            'blocked_games' => (int) ($counts->blocked_games ?? 0),
            'failed_games' => (int) ($counts->failed_games ?? 0),
        ]);
        $this->refreshPregameTiming($run);
    }
}
