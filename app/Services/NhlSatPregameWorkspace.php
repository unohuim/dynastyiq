<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\NhlPregameContextRunDay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Read model-owned evidence through one shared-workspace pilot without changing prediction ownership. */
class NhlSatPregameWorkspace
{
    /** Shared small snapshots must be readable by both app and queue servers. */
    public function healthCache(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store((string) config('nhl-pregame.health_cache_store', 'database'));
    }

    /** Keep model-defined Train/Test and context-version changes isolated. */
    public function healthKey(NhlModelRun $pilot): string
    {
        return 'sat-pregame-health:v2:'.$pilot->id.':'.sha1(json_encode([
            $pilot->pregameContextSeasonIds(), $pilot->target_season_id, NhlPregameContextBuilder::VERSION,
            NhlPregameSourceRepairs::AUDIT_VERSION,
        ], JSON_THROW_ON_ERROR));
    }

    /** Queue coalesced audits only from explicit actions, maintenance or the scheduler. */
    public function queueHealthRefresh(?NhlModelRun $pilot = null, bool $force = false): bool
    {
        $pilot ??= $this->pilot();
        if ($pilot === null || ! self::isPilot($pilot) || $this->pilot()?->id !== $pilot->id) {
            return false;
        }
        $cache = $this->healthCache();
        $key = $this->healthKey($pilot);
        $state = $cache->get($key.':state', []);
        if (in_array($state['status'] ?? null, ['queued', 'building'], true)
            && ($state['updated_at'] ?? '') > now()->subMinutes(5)->toIso8601String()) {
            return false;
        }
        $saved = $cache->get($key);
        if (! $force && ($saved['counts_checked_at'] ?? '') > now()->subMinute()->toIso8601String()) {
            return false;
        }
        $cache->forever($key.':state', ['status' => 'queued', 'updated_at' => now()->toIso8601String()]);
        try {
            \App\Jobs\RefreshNhlSatPregameHealthJob::dispatch((int) $pilot->id, $key);
        } catch (\Throwable $error) {
            $this->healthRefreshFailed($pilot);
            throw $error;
        }

        return true;
    }

    /** Health publication must not turn successfully committed maintenance into a failed import. */
    public function afterMaintenance(int $modelId): void
    {
        try {
            $model = NhlModelRun::find($modelId);
            if ($model !== null) {
                $this->queueHealthRefresh($model, true);
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    /** One bounded audit page per delivery; publish only an entirely checked replacement. */
    public function advanceHealthRefresh(NhlModelRun $pilot): bool
    {
        if (! self::isPilot($pilot) || $this->pilot()?->id !== $pilot->id) {
            return true;
        }
        $cache = $this->healthCache();
        $key = $this->healthKey($pilot);

        return (bool) $cache->lock($key.':lock', 240)->get(function () use ($cache, $key, $pilot): bool {
            $cache->forever($key.':state', ['status' => 'building', 'updated_at' => now()->toIso8601String()]);
            $page = $this->dataHealthPage($pilot, $cache->get($key.':checkpoint', []));
            if (! $page['complete']) {
                $cache->forever($key.':checkpoint', $page['checkpoint']);

                return false;
            }
            $payload = $this->buildPayload($pilot, $this->coverage($pilot, $page['health']));
            $cache->forever($key, $payload);
            $cache->forget($key.':checkpoint');
            $cache->forever($key.':state', ['status' => 'available', 'updated_at' => now()->toIso8601String()]);

            return true;
        });
    }

    /** Retain both the last published summary and resumable audit progress after failure. */
    public function healthRefreshFailed(NhlModelRun $pilot): void
    {
        if (! self::isPilot($pilot) || $this->pilot()?->id !== $pilot->id) {
            return;
        }
        $this->healthCache()->forever($this->healthKey($pilot).':state', ['status' => 'failed',
            'updated_at' => now()->toIso8601String(), 'message' => 'The health summary refresh failed. Retry the health refresh.']);
    }

    /** HTTP reads never audit history or queue work, including on a cold cache. */
    public function payload(): array
    {
        $pilot = $this->pilot();
        if ($pilot === null) {
            return ['source' => null, 'worker_activity' => ['available' => false, 'workers' => []], 'health' => 'unavailable',
                'issues' => [['title' => 'Sep2026 source unavailable', 'detail' => 'Exactly one historical pilot is required.']],
                'workstreams' => [], 'workers' => [], 'coverage' => [], 'history' => [], 'run' => null];
        }
        $key = $this->healthKey($pilot);
        $cache = $this->healthCache();
        $saved = $cache->get($key);
        $state = $cache->get($key.':state', []);
        $payload = $saved ?? ['source' => ['id' => (int) $pilot->id, 'name' => $pilot->name,
            'train' => $pilot->train_season_ids, 'test' => $pilot->target_season_id], 'health' => 'unavailable',
            'data_health' => [], 'issues' => [], 'coverage' => [], 'dates' => [], 'snapshots' => [],
            'workstreams' => [], 'workers' => [], 'history' => [], 'run' => null];
        $payload['health_snapshot'] = ['available' => $saved !== null, 'status' => $state['status'] ?? ($saved === null ? 'pending' : 'available'),
            'checked_at' => $saved['counts_checked_at'] ?? null, 'message' => $state['message'] ?? null,
            'refresh_url' => route('admin.nhl-sat-models.workspace.health.refresh')];

        return $payload;
    }

    /** Live task/worker state is independent of cached historical completeness. */
    public function activity(): array
    {
        $pilot = $this->pilot();
        if ($pilot === null) {
            return [];
        }
        $run = NhlPregameContextRun::latestForModel((int) $pilot->id);
        $workers = [];
        if ($run !== null) {
            $days = NhlPregameContextRunDay::query()->where('run_id', $run->id)
                ->where(fn ($query) => $query->where('league_state', 'processing')->orWhere('context_state', 'processing'))
                ->orderBy('game_date')->limit(100)->get(['id', 'game_date', 'league_state', 'context_state',
                    'league_claim_expires_at', 'context_claim_expires_at', 'league_started_at', 'context_started_at', 'updated_at']);
            foreach ($days as $day) {
                foreach (['league', 'context'] as $stage) {
                    if ($day->{$stage.'_state'} !== 'processing') {
                        continue;
                    }
                    $expires = $day->{$stage.'_claim_expires_at'};
                    $workers[] = ['key' => $day->id.'-'.$stage, 'stage' => $stage, 'date' => $day->game_date->format('Y-m-d'),
                        'state' => $expires !== null && $expires->isPast() ? 'expired' : 'claimed',
                        'started_at' => $day->{$stage.'_started_at'}?->toIso8601String(),
                        'last_activity' => $day->updated_at?->toIso8601String(), 'expires_at' => $expires?->toIso8601String()];
                }
            }
        }
        $progress = $this->progress($run, false);
        $saved = $this->healthCache()->get($this->healthKey($pilot), []);
        $streams = array_map(function (array $stream) use ($workers, $progress, $run): array {
            $stage = $stream['stage'];
            return [...$stream, 'active_claims' => collect($workers)->where('stage', $stage)->count(),
                'state' => $run?->status ?? 'no_run', 'completed_days' => data_get($progress, 'stages.'.$stage),
                'total_days' => data_get($progress, 'stages.total')];
        }, $saved['workstreams'] ?? []);
        $schedule = \App\Models\ScheduledProcess::query()->where('key', ScheduledProcessManager::pregameContextKey($pilot->id))->first();

        return ['source_id' => (int) $pilot->id, 'run' => $progress, 'workers' => $workers, 'workstreams' => $streams,
            'limits' => self::limits($pilot), 'goals_url' => route('admin.nhl-sat-models.workspace.goals'),
            'workers_url' => route('admin.nhl-sat-models.workspace.workers'), 'inspector_url' => route('admin.nhl-sat-models.workspace.inspect'),
            'automation' => ['enabled' => (bool) $schedule?->enabled,
                'settings_url' => route('admin.nhl-sat-models.context.auto-sync.show', $pilot),
                'toggle_url' => route('admin.nhl-sat-models.context.auto-sync.toggle', $pilot)],
            'workstream_goals' => app(NhlPregameWorkstreams::class)->payload($pilot),
            'worker_activity' => app(NhlPregameWorkerActivity::class)->snapshot($pilot)];
    }

    /** Match the explicitly approved historical pilot, never the newest or default model. */
    public static function isPilot(NhlModelRun $model): bool
    {
        $name = preg_replace('/[^a-z0-9]/', '', strtolower((string) $model->name));
        $expected = preg_replace('/[^a-z0-9]/', '', strtolower((string) config('nhl-pregame.workspace_model_name', 'Sep2026')));

        return $name === $expected && $model->model_family === 'sat'
            && $model->workflow_stage === 'training' && (string) $model->target_season_id === '20252026';
    }

    /** Ambiguous or absent pilot configuration disables pilot actions rather than choosing production. */
    public function pilot(): ?NhlModelRun
    {
        $models = NhlModelRun::query()->where('model_family', 'sat')->where('workflow_stage', 'training')
            ->where('target_season_id', '20252026')->get()->filter(fn ($model) => self::isPilot($model));

        return $models->count() === 1 ? $models->first() : null;
    }

    /** Reuse configured stage limits only for the approved pilot. */
    public static function limits(NhlModelRun $model): array
    {
        $limits = ['league' => max(1, (int) config('nhl-pregame.league_concurrency', 4)),
            'context' => max(1, (int) config('nhl-pregame.context_concurrency', 2))];
        if (! self::isPilot($model)) {
            return $limits;
        }
        foreach ($limits as $stage => $default) {
            $limits[$stage] = max(1, min(25, (int) data_get($model->run_config, 'pregame_workspace.'.$stage, $default)));
        }

        return $limits;
    }

    /** Explicit, small run progress contract shared by Vue actions and polls. */
    public function progress(?NhlPregameContextRun $run, bool $details = true): ?array
    {
        if ($run === null) {
            return null;
        }

        $processed = (int) $run->completed_games + (int) $run->blocked_games + (int) $run->failed_games;
        $excluded = (int) $run->blocked_games;
        if (data_get($run->options, 'repair_sources') && ! data_get($run->options, 'source_repairs_complete')) {
            $excluded = $details ? collect(app(NhlPregameSourceRepairs::class)->rows($run))->where('state', 'failed')->count() : null;
            $processed = $excluded === null ? null : (int) $run->completed_games + (int) $run->failed_games + $excluded;
        }
        $total = (int) $run->total_games;
        $percent = $processed === null ? null : ($total > 0 ? round(min(100, 100 * $processed / $total), 1)
            : ($run->status === 'completed' ? 100.0 : null));

        return ['id' => (int) $run->id, 'status' => $run->status, 'completed' => (int) $run->completed_games,
            'replaceable_outdated_repair' => NhlPregameWorkstreams::isOutdatedRepair($run),
            'replaces_run_id' => data_get($run->options, 'replaces_run_id'),
            'rebuilt_pct' => $total > 0 ? round(100 * (int) $run->completed_games / $total, 1) : ($run->status === 'completed' ? 100.0 : null),
            'blocked' => $excluded, 'unfinished' => $processed === null ? null : max(0, $total - $processed),
            'incomplete_games' => $details ? $run->games()->whereJsonLength('readiness->incomplete_player_ids', '>', 0)->count() : null,
            'processed' => $processed, 'progress_pct' => $percent, 'created_at' => $run->created_at?->toIso8601String(),
            'source_blocked_days' => data_get($run->options, 'repair_sources') && ! data_get($run->options, 'source_repairs_complete')
                ? 0 : (int) data_get($run->options, 'source_blocked_days', 0),
            'total' => (int) $run->total_games, 'excluded' => $excluded,
            'failed' => (int) $run->failed_games, 'error' => $run->last_error,
            'updated_at' => $run->updated_at?->toIso8601String(), 'stages' => $run->stageProgress(),
            'up_to_date' => (bool) data_get($run->options, 'up_to_date', false),
            'retryable' => $run->status === 'failed' && ! data_get($run->options, 'workstream_inventory_failed') && in_array(data_get($run->options, 'pipeline_version'),
                [NhlPregameContextOrchestrator::RESULTS_PIPELINE, NhlPregameContextOrchestrator::CHECKPOINT_PIPELINE], true)];
    }

    /** Assemble the audited snapshot on a worker, never during an HTTP read. */
    private function buildPayload(NhlModelRun $pilot, array $facts): array
    {
        $run = NhlPregameContextRun::latestForModel($pilot->id);
        // Decorate outside the count cache so existing cached observations gain explicit scope immediately.
        $facts['seasons'] = array_map(function (array $season) use ($pilot): array {
            $id = (string) $season['season'];
            $roles = [];
            if (in_array($id, array_map('strval', $pilot->train_season_ids ?? []), true)) {
                $roles[] = 'Train';
            }
            if ($id === (string) $pilot->target_season_id) {
                $roles[] = 'Test';
            }

            return [...$season, 'scope' => implode(' + ', $roles),
                'season_label' => substr($id, 0, 4).'–'.substr($id, 6, 2),
                'missing' => max(0, (int) $season['games'] - (int) $season['covered'])];
        }, $facts['seasons']);
        $days = $run === null ? collect() : NhlPregameContextRunDay::query()->where('run_id', $run->id)
            ->where(fn ($q) => $q->whereIn('league_state', ['processing', 'failed'])
                ->orWhereIn('context_state', ['processing', 'failed'])->orWhereNotNull('last_error'))
            ->orderBy('game_date')->limit(100)->get();
        $workers = [];
        foreach ($days as $day) {
            foreach (['league', 'context'] as $stage) {
                if ($day->{$stage.'_state'} !== 'processing') {
                    continue;
                }
                $expires = $day->{$stage.'_claim_expires_at'};
                $workers[] = ['key' => $day->id.'-'.$stage, 'stage' => $stage, 'date' => $day->game_date->format('Y-m-d'),
                    'state' => $expires !== null && $expires->isPast() ? 'expired' : 'claimed',
                    'started_at' => $day->{$stage.'_started_at'}?->toIso8601String(),
                    'last_activity' => $day->updated_at?->toIso8601String(),
                    'expires_at' => $expires?->toIso8601String()];
            }
        }
        $diagnoses = $run === null ? [] : app(NhlPregameSourceRepairs::class)->diagnoses($run);
        $issues = array_map(fn (array $diagnosis): array => ['title' => $diagnosis['title'].' · '.$diagnosis['game_count'].' games',
            'detail' => $diagnosis['detail'], 'source_code' => $diagnosis['code']], $diagnoses);
        if ($run !== null && NhlPregameWorkstreams::isOutdatedRepair($run)) {
            $issues[] = ['title' => 'Outdated repair #'.$run->id,
                'detail' => 'This older run retains its original repair settings. Replace it to stop unfinished work and start the corrected source repair. Saved snapshots are retained.'];
        }
        if ($run?->last_error || $run?->status === 'failed') {
            $issues[] = ['title' => 'Latest maintenance needs attention', 'detail' => $run->last_error ?: 'The latest maintenance run failed. Inspect its history before retrying.'];
        }
        if ((int) $run?->blocked_games > 0 && $diagnoses === []) {
            $issues[] = ['title' => $run->blocked_games.' excluded games', 'detail' => 'Source readiness excluded these games from the latest maintenance run. Inspect coverage before rebuilding.'];
        }
        if ((int) $run?->failed_games > 0) {
            $issues[] = ['title' => $run->failed_games.' failed games', 'detail' => 'Retry unfinished work after reviewing the source error.'];
        }
        $incomplete = $run === null ? collect() : DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->whereJsonLength('readiness->incomplete_player_ids', '>', 0)->orderBy('game_date')->limit(51)
            ->get(['nhl_game_id', 'game_date', 'readiness'])->map(fn ($work) => [
                'game_id' => (int) $work->nhl_game_id, 'date' => $work->game_date,
                'player_ids' => data_get(json_decode($work->readiness, true), 'incomplete_player_ids', []),
            ]);
        if ($incomplete->isNotEmpty()) {
            $issues[] = ['title' => 'Incomplete recent player windows',
                'detail' => 'Snapshots retain usable metrics. Some recent windows are unavailable because historical sources are missing; inspect the affected games and repair the actual source games.'];
        }
        if (collect($workers)->contains('state', 'expired')) {
            $issues[] = ['title' => 'Expired work claims', 'detail' => 'A delivery has not renewed its claim. Existing scheduled recovery can reclaim it; no worker process is stopped here.'];
        }
        foreach ($facts['seasons'] as $season) {
            if ($season['covered'] < $season['games']) {
                $issues[] = ['title' => $season['scope'].' · '.$season['season_label'].' — '.$season['missing']
                    .' game'.($season['missing'] === 1 ? '' : 's').' missing pregame context',
                    'detail' => $season['covered'].' / '.$season['games'].' completed games have both team snapshots. Player and metric completeness require separate inspection.'];
            }
        }
        $health = $issues !== [] ? 'attention' : ($facts['teams'] === 0 ? 'incomplete' : 'recorded');
        $goals = app(NhlPregameWorkstreams::class)->payload($pilot);
        foreach ($goals['areas'] as $area) {
            if ($area['remaining'] > 0 && $health === 'recorded') {
                $health = 'incomplete';
            }
            if (in_array($area['state'], ['blocked', 'outdated'], true) || ! empty($area['last_error']) || $area['blockers'] !== []) {
                $areaError = $area['last_error'] ?? $area['blockers'][0]->last_error ?? '';
                $sourceRelated = $diagnoses !== [] && (in_array($areaError, [
                    'A source or prerequisite task needs repair for this game.',
                    'All selected games on this date need source data.',
                ], true) || collect($diagnoses)->flatMap(fn (array $diagnosis) => $diagnosis['games'])
                    ->contains(fn (array $game): bool => is_string($game['detail']) && $game['detail'] !== ''
                        && str_contains($areaError, $game['detail'])));
                if (! $sourceRelated) {
                    $issues[] = ['title' => $area['name'].' needs attention', 'detail' => $area['last_error']
                        ?? $area['blockers'][0]->last_error ?? 'Source data changed; the goal is waiting for its next maintenance tasks.'];
                }
                $health = 'attention';
            }
        }
        $progress = $this->progress($run);
        $streams = [];
        foreach ([['players', 'Player context', 'context', 'Player form, usage and opponent history'],
            ['teams', 'Team context', 'context', 'Team performance and opponent context'],
            ['goalies', 'Goalie context', 'context', 'Goalie history within player snapshots'],
            ['league', 'League averages', 'league', 'Results-based league reference populations'],
            ['rankings', 'Rankings & deltas', 'context', 'Comparisons attached during context processing'],
            ['travel', 'Schedule & travel', 'context', 'Schedule evidence maintained with team snapshots']] as [$key, $name, $stage, $description]) {
            $activeClaims = collect($workers)->where('stage', $stage)->count();
            $activity = $run?->status ?? 'no_run';
            if ((int) data_get($progress, 'stages.total') > 0
                && data_get($progress, 'stages.'.$stage) === data_get($progress, 'stages.total')) {
                $activity = 'completed';
            } elseif ($activeClaims > 0 && $activity === 'running') {
                $activity = 'running';
            } elseif ($stage === 'context' && $activity === 'running' && $activeClaims === 0
                && data_get($progress, 'stages.league') < data_get($progress, 'stages.total')) {
                $activity = 'waiting';
            }
            $streams[] = ['key' => $key, 'name' => $name, 'stage' => $stage, 'description' => $description,
                'state' => $activity, 'active_claims' => $activeClaims,
                'completed_days' => data_get($progress, 'stages.'.$stage), 'total_days' => data_get($progress, 'stages.total'),
                'snapshot_count' => match ($key) { 'players' => $facts['players'], 'teams', 'travel' => $facts['teams'], default => null },
                'note' => $key === 'goalies' ? 'No separate goalie processing pool or verified goalie coverage count is recorded.'
                    : ($stage === 'context' ? 'Shares context claims with the other context workstreams; do not add these counts together.' : 'League references are prepared before each context date.')];
        }
        $history = NhlPregameContextRun::query()->where('model_run_id', $pilot->id)->orderByDesc('id')->limit(10)->get()
            ->map(fn ($item) => $this->progress($item));

        $blocked = $run === null ? collect() : DB::table('nhl_pregame_context_run_games')
            ->where('run_id', $run->id)->where('state', 'blocked')->orderBy('game_date')->orderBy('nhl_game_id')
            ->limit(101)->get(['nhl_game_id', 'game_date', 'last_error']);

        $schedule = \App\Models\ScheduledProcess::query()->where('key', ScheduledProcessManager::pregameContextKey($pilot->id))->first();

        return ['automation' => ['enabled' => (bool) $schedule?->enabled,
                'settings_url' => route('admin.nhl-sat-models.context.auto-sync.show', $pilot),
                'toggle_url' => route('admin.nhl-sat-models.context.auto-sync.toggle', $pilot)],
            'data_health' => $facts['data_health'],
            'source' => ['id' => (int) $pilot->id, 'name' => $pilot->name, 'train' => $pilot->train_season_ids,
                'test' => $pilot->target_season_id], 'health' => $health, 'issues' => $issues,
            'workstreams' => $streams, 'workers' => $workers,
            'workstream_goals' => $goals, 'goals_url' => route('admin.nhl-sat-models.workspace.goals'),
            'incomplete_contexts' => $incomplete->take(50)->all(), 'incomplete_contexts_truncated' => $incomplete->count() > 50,
            'source_repairs' => $run === null ? [] : app(NhlPregameSourceRepairs::class)->rows($run),
            'diagnoses' => $diagnoses,
            'worker_activity' => app(NhlPregameWorkerActivity::class)->snapshot($pilot), 'coverage' => $facts['seasons'], 'dates' => $facts['dates'] ?? [],
            'snapshots' => ['players' => $facts['players'], 'teams' => $facts['teams']],
            'source_cutoff_at' => $facts['cutoff'], 'counts_checked_at' => $facts['checked_at'],
            'last_activity' => $run?->updated_at?->toIso8601String(), 'run' => $progress,
            'limits' => self::limits($pilot), 'history' => $history->all(),
            'blocked_games' => $blocked->take(100)->values()->all(), 'blocked_games_truncated' => $blocked->count() > 100,
            'repair_url' => route('admin.nhl-sat-models.workspace.repair'),
            'replace_url' => route('admin.nhl-sat-models.workspace.replace'),
            'inspector_url' => route('admin.nhl-sat-models.workspace.inspect'),
            'workers_url' => route('admin.nhl-sat-models.workspace.workers')];
    }

    /** Historical coverage counts are observations, never inferred full metric readiness. */
    private function coverage(NhlModelRun $pilot, array $health): array
    {
        $seasons = [];
        $contexts = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $pilot->id)
            ->where('context_version', NhlPregameContextBuilder::VERSION);
        $covered = (clone $contexts)->select('nhl_game_id')->groupBy('nhl_game_id')
            ->havingRaw('COUNT(DISTINCT nhl_team_id) >= 2');
        foreach ($pilot->pregameContextSeasonIds() as $season) {
            $games = DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL']);
            $seasons[] = ['season' => $season, 'games' => (clone $games)->count(),
                'covered' => (clone $games)->whereIn('nhl_game_id', clone $covered)->count()];
        }

        $testGames = DB::table('nhl_games')->where('season_id', $pilot->target_season_id)
            ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL']);
        $coveredDates = (clone $testGames)->whereIn('nhl_game_id', clone $covered)->select('game_date')
            ->selectRaw('COUNT(*) AS covered')->groupBy('game_date')->get()->keyBy('game_date');
        $dates = (clone $testGames)->select('game_date')->selectRaw('COUNT(*) AS games')->groupBy('game_date')
            ->orderBy('game_date')->get()->map(fn ($date): array => ['date' => $date->game_date,
                'games' => (int) $date->games, 'covered' => (int) ($coveredDates->get($date->game_date)?->covered ?? 0)])->all();

        return ['data_health' => $health, 'dates' => $dates, 'seasons' => $seasons, 'teams' => (clone $contexts)->count(),
            'players' => DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $pilot->id)
                ->where('context_version', NhlPregameContextBuilder::VERSION)->count(),
            'cutoff' => ($cutoff = (clone $contexts)->max('source_cutoff_at')) === null ? null : \Carbon\CarbonImmutable::parse($cutoff, 'UTC')->toIso8601String(), 'checked_at' => now()->toIso8601String()];
    }

    /** Summarize saved data independently of the latest maintenance selection or terminal counters. */
    private function dataHealthPage(NhlModelRun $pilot, array $checkpoint): array
    {
        $games = DB::table('nhl_games')->whereIn('season_id', $pilot->pregameContextSeasonIds())
            ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->orderBy('game_date')->orderBy('nhl_game_id')->get(['nhl_game_id', 'game_date', 'home_team_id', 'away_team_id']);
        $goalsAvailable = \Illuminate\Support\Facades\Schema::hasTable('nhl_pregame_workstream_goals');
        $generations = $goalsAvailable ? DB::table('nhl_pregame_workstream_goals')->where('model_run_id', $pilot->id)
            ->orderBy('area')->get(['area', 'generation', 'dirty_from'])->toJson() : '';
        $population = sha1($games->toJson().$generations.NhlPregameContextRun::latestForModel((int) $pilot->id)?->id);
        if (($checkpoint['population'] ?? null) !== $population) {
            $checkpoint = [];
        }
        $dates = $checkpoint['dates'] ?? [];
        $totals = $checkpoint['totals'] ?? ['complete' => 0, 'incomplete' => 0, 'unverified' => 0];
        $latestContext = $checkpoint['latest_context'] ?? null;
        $offset = (int) ($checkpoint['offset'] ?? 0);
        $dirtyFrom = $goalsAvailable
            ? DB::table('nhl_pregame_workstream_goals')->where('model_run_id', $pilot->id)->min('dirty_from') : null;
        foreach ($games->slice($offset, 100)->chunk(100) as $batch) {
            $ids = $batch->pluck('nhl_game_id');
            $teams = DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $pilot->id)
                ->where('context_version', NhlPregameContextBuilder::VERSION)->whereIn('nhl_game_id', $ids)
                ->get(['nhl_game_id', 'nhl_team_id', 'run_id'])->groupBy('nhl_game_id');
            $playerRuns = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $pilot->id)
                ->where('context_version', NhlPregameContextBuilder::VERSION)->whereIn('nhl_game_id', $ids)
                ->select('nhl_game_id', 'run_id')->distinct()->get()->groupBy('nhl_game_id');
            $missingPlayers = DB::table('nhl_game_summaries as summary')->whereIn('summary.nhl_game_id', $ids)->where('summary.toi', '>', 0)
                ->whereNotExists(fn ($context) => $context->selectRaw('1')->from('nhl_player_game_pregame_contexts as context')
                    ->where('context.model_run_id', $pilot->id)->where('context.context_version', NhlPregameContextBuilder::VERSION)
                    ->whereColumn('context.nhl_game_id', 'summary.nhl_game_id')->whereColumn('context.nhl_player_id', 'summary.nhl_player_id')
                    ->whereColumn('context.nhl_team_id', 'summary.nhl_team_id'))
                ->distinct()->pluck('summary.nhl_game_id')->flip();
            $summaryTeams = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $ids)->where('toi', '>', 0)
                ->select('nhl_game_id', 'nhl_team_id')->distinct()->get()->groupBy('nhl_game_id');
            $missingMetrics = collect();
            foreach (['team' => 'team_context_id', 'player' => 'player_context_id'] as $entity => $foreign) {
                $missingMetrics = $missingMetrics->merge(DB::table('nhl_'.$entity.'_game_pregame_contexts as context')
                    ->where('context.model_run_id', $pilot->id)->where('context.context_version', NhlPregameContextBuilder::VERSION)
                    ->whereIn('context.nhl_game_id', $ids)
                    ->whereNotExists(fn ($metric) => $metric->selectRaw('1')->from('nhl_'.$entity.'_game_pregame_context_metrics as metric')
                        ->whereColumn('metric.'.$foreign, 'context.id'))->distinct()->pluck('context.nhl_game_id'));
            }
            $missingMetrics = $missingMetrics->flip();
            $ownerIds = $teams->flatten(1)->pluck('run_id')->merge($playerRuns->flatten(1)->pluck('run_id'))->filter()->unique();
            $latestIds = DB::table('nhl_pregame_context_run_games as candidate')
                ->join('nhl_pregame_context_runs as source_run', 'source_run.id', '=', 'candidate.run_id')
                ->where('source_run.model_run_id', $pilot->id)->whereIn('candidate.nhl_game_id', $ids)
                ->selectRaw('MAX(candidate.id)')->groupBy('candidate.nhl_game_id');
            $work = DB::table('nhl_pregame_context_run_games as work')->join('nhl_pregame_context_runs as run', 'run.id', '=', 'work.run_id')
                ->where('run.model_run_id', $pilot->id)->whereIn('work.nhl_game_id', $ids)
                ->where(fn ($query) => $query->whereIn('work.run_id', $ownerIds)->orWhereIn('work.id', $latestIds))
                ->orderBy('work.id')->get(['work.run_id', 'work.nhl_game_id', 'work.state', 'work.readiness',
                    'work.comparisons_completed_at'])->groupBy('nhl_game_id');
            $runEvidence = DB::table('nhl_pregame_context_runs')->whereIn('id', $ownerIds)->get([
                'id', 'options->workstream_pipeline as workstream_pipeline', 'options->source_audit_version as source_audit_version',
            ])->keyBy('id');
            foreach ($batch as $game) {
                $id = (int) $game->nhl_game_id;
                $teamRows = $teams->get($id, collect());
                $hasTeams = $teamRows->contains('nhl_team_id', $game->home_team_id) && $teamRows->contains('nhl_team_id', $game->away_team_id);
                if ($hasTeams) {
                    $latestContext = max($latestContext ?? '', $game->game_date);
                }
                $owners = $teamRows->pluck('run_id')->merge($playerRuns->get($id, collect())->pluck('run_id'))->unique();
                $checks = $work->get($id, collect());
                $latest = $checks->last();
                $state = 'unverified';
                if (! $hasTeams || $missingPlayers->has($id) || $missingMetrics->has($id) || $latest?->state === 'blocked'
                    || ! $summaryTeams->get($id, collect())->contains('nhl_team_id', $game->home_team_id)
                    || ! $summaryTeams->get($id, collect())->contains('nhl_team_id', $game->away_team_id)) {
                    $state = 'incomplete';
                } elseif ($playerRuns->get($id, collect())->isNotEmpty()) {
                    $verified = true;
                    foreach ($owners as $owner) {
                        $check = $checks->firstWhere('run_id', $owner);
                        $readiness = json_decode($check?->readiness ?? '{}', true);
                        $options = $runEvidence->get($owner);
                        if (! empty($readiness['incomplete_player_ids']) || ! empty($readiness['source_diagnostics'])) {
                            $state = 'incomplete';
                            break;
                        }
                        // Older or partial checkpoints cannot certify metric and comparison completeness.
                        $verified = $verified && $check?->state === 'complete' && $check?->comparisons_completed_at !== null
                            && in_array($options?->workstream_pipeline, [true, 1, '1', 'true'], true)
                            && (int) ($options?->source_audit_version ?? 0) >= NhlPregameSourceRepairs::AUDIT_VERSION;
                    }
                    if ($state !== 'incomplete' && $verified && ($dirtyFrom === null || $game->game_date < $dirtyFrom)) {
                        $state = 'complete';
                    }
                }
                $totals[$state]++;
                $dates[$game->game_date] ??= ['complete' => 0, 'incomplete' => 0, 'unverified' => 0];
                $dates[$game->game_date][$state]++;
            }
        }
        $nextOffset = min($games->count(), $offset + 100);
        if ($nextOffset < $games->count()) {
            return ['complete' => false, 'checkpoint' => ['population' => $population, 'offset' => $nextOffset, 'dates' => $dates,
                'totals' => $totals, 'latest_context' => $latestContext]];
        }
        $through = null;
        foreach ($dates as $date => $counts) {
            if ($counts['incomplete'] > 0 || $counts['unverified'] > 0) {
                break;
            }
            $through = $date;
        }
        return ['complete' => true, 'health' => [
            'scope' => 'Model Train and Test · completed regular-season games',
            'eligible_games' => $games->count(), 'complete_games' => $totals['complete'],
            'incomplete_games' => $totals['incomplete'], 'unverified_games' => $totals['unverified'],
            'fully_complete_pct' => $games->isEmpty() || $totals['unverified'] > 0 ? null : round(100 * $totals['complete'] / $games->count(), 1),
            'confirmed_complete_pct' => $games->isEmpty() ? null : round(100 * $totals['complete'] / $games->count(), 1),
            'complete_through' => $through, 'latest_context_date' => $latestContext,
            'latest_results_included' => null,
            'results_evidence' => 'Saved snapshots do not record an explicit results-through date; the statistical cutoff alone cannot verify it.',
            'incomplete_days' => collect($dates)->filter(fn (array $counts): bool => $counts['incomplete'] > 0)->count(),
            'unverified_days' => collect($dates)->filter(fn (array $counts): bool => $counts['unverified'] > 0 && $counts['incomplete'] === 0)->count(),
            'total_days' => count($dates), 'checked_at' => now()->toIso8601String(),
        ]];
    }

    /** Inspect one existing game and one entity population with bounded, explicit metric rows. */
    public function inspect(int $gameId, string $entity): array
    {
        $pilot = $this->pilot();
        abort_if($pilot === null, 409, 'Sep2026 pilot source is unavailable.');
        $player = $entity === 'player';
        $table = $player ? 'nhl_player_game_pregame_contexts' : 'nhl_team_game_pregame_contexts';
        $foreign = $player ? 'player_context_id' : 'team_context_id';
        $contexts = DB::table($table)->where('model_run_id', $pilot->id)->where('nhl_game_id', $gameId)
            ->where('context_version', NhlPregameContextBuilder::VERSION)->orderBy('id')->limit(50)
            ->get(['id', 'nhl_team_id', ...($player ? ['nhl_player_id'] : []), 'source_cutoff_at']);
        $metrics = DB::table($player ? 'nhl_player_game_pregame_context_metrics' : 'nhl_team_game_pregame_context_metrics')
            ->whereIn($foreign, $contexts->pluck('id'))->orderBy($foreign)->orderBy('metric_key')
            ->orderBy('window_key')->orderBy('strength')->orderBy('measure_key')->limit(201)->get();

        return ['source_model_id' => (int) $pilot->id, 'contexts' => $contexts, 'metrics' => $metrics->take(200)->values(),
            'truncated' => $metrics->count() > 200, 'entity' => $entity, 'game_id' => $gameId];
    }
}
