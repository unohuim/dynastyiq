<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\NhlPregameContextRunDay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Present one shared facts inventory over existing source-owned records without reparenting them. */
class NhlSatPregameWorkspace
{
    /** Delivery-local context; durable parent checkpoints live in the existing health cache. */
    private ?array $metricAssessment = null;

    private ?NhlPregameDependencies $assessmentDependencies = null;

    private int $metricPagesRemaining = 16;

    private int $metricPageLimit = 16;

    private float $assessmentStartedAt = 0;
    /** Shared small snapshots must be readable by both app and queue servers. */
    public function healthCache(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store((string) config('nhl-pregame.health_cache_store', 'database'));
    }

    /** Invalidate the shared summary when either explicit source definition changes. */
    public function healthKey(NhlModelRun $pilot): string
    {
        return 'sat-pregame-health:v5:'.$pilot->id.':'.sha1(json_encode([
            array_map(fn ($source): array => [(int) $source->id, $source->train_season_ids, $this->sourceSeasons($source)], $this->sources($pilot)),
            NhlPregameContextBuilder::VERSION,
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
        $cache->forever($key.':state', [...$state, 'status' => 'queued', 'updated_at' => now()->toIso8601String()]);
        try {
            \App\Jobs\RefreshNhlSatPregameHealthJob::dispatch((int) $pilot->id, $key);
        } catch (\Throwable $error) {
            $this->healthRefreshFailed($pilot);
            throw $error;
        }

        return true;
    }

    /** Health publication must not turn successfully committed maintenance into a failed import. */
    public function afterMaintenance(int $modelId, ?int $gameId = null): void
    {
        try {
            $model = NhlModelRun::find($modelId);
            $pilot = $this->pilot();
            if ($model !== null && $pilot !== null && in_array((int) $model->id, $this->sourceIds($pilot), true)) {
                $run = NhlPregameContextRun::latestForModel($modelId);
                $ids = $gameId === null && $run !== null ? $run->games()->pluck('nhl_game_id')->all() : array_filter([$gameId]);
                $this->invalidateHealthGames($ids);
                $this->queueHealthRefresh($pilot, true);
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

        $this->assessmentDependencies = app(NhlPregameDependencies::class);
        $this->metricPageLimit = max(1, min(32, (int) config('nhl-pregame.health_entity_page_size', 16)));
        $this->metricPagesRemaining = $this->metricPageLimit;
        $this->assessmentStartedAt = (float) now()->format('U.u');
        try {
            return (bool) $cache->lock($key.':lock', 240)->get(function () use ($cache, $key, $pilot): bool {
                $cache->forever($key.':state', [...$cache->get($key.':state', []), 'status' => 'building', 'updated_at' => now()->toIso8601String()]);
                $dependencies = $this->assessmentDependencies;
                $checkpoint = $cache->get($key.':checkpoint', []);
                if (($checkpoint['observation_version'] ?? null) !== 1 || ($checkpoint['hygiene_version'] ?? null) !== NhlPregameHygiene::VERSION) {
                    $checkpoint = [
                        'observation_version' => 1,
                        'hygiene_version' => NhlPregameHygiene::VERSION,
                        'ids' => [], 'offset' => 0, 'observed' => [], 'aggregate' => [],
                        'epoch' => (int) $cache->get($key.':input-epoch', 0), 'turn' => 0,
                    ];
                }
                $current = $this->inventoryGames($pilot)->orderBy('game_date', data_get($pilot->run_config, 'pregame_hygiene.enabled') ? 'desc' : 'asc')
                    ->orderBy('nhl_game_id')->pluck('nhl_game_id')->map(fn ($id): int => (int) $id)->all();
                $dirty = array_intersect_key($cache->get($key.':dirty', []), array_flip($current));
                if (array_intersect(array_slice($checkpoint['ids'], 0, $checkpoint['offset']), array_keys($dirty)) !== []) {
                    // Recombine current observations; unchanged per-game checks remain cached.
                    $checkpoint['offset'] = 0;
                    $checkpoint['aggregate'] = [];
                }
                $checkpoint['epoch'] = (int) $cache->get($key.':input-epoch', 0);
                if (array_diff($checkpoint['ids'], $current) !== []) {
                    $checkpoint['offset'] = 0;
                    $checkpoint['aggregate'] = [];
                }
                $prefix = array_slice($checkpoint['ids'], 0, $checkpoint['offset']);
                $checkpoint['ids'] = [...$prefix, ...array_values(array_diff($current, $prefix))];
                $checkpoint['observed'] = array_intersect_key($checkpoint['observed'], array_flip($current));
                $checkpoint['turn']++;
                $priority = $dirty !== [] && ($checkpoint['turn'] % 2 === 0 || $checkpoint['offset'] >= count($current));
                $completed = false;
                for ($reused = 0; $reused < 25; $reused++) {
                    $id = $priority ? (int) array_key_first($dirty) : ($checkpoint['ids'][$checkpoint['offset']] ?? null);
                    if ($id === null) {
                        break;
                    }
                    $token = $this->healthObservationToken($pilot, $id);
                    $observationKey = $key.':observation-v1:'.$id;
                    $observation = $cache->get($observationKey);
                    $audited = ! is_array($observation) || ($observation['token'] ?? null) !== $token;
                    if ($audited) {
                        $generation = $dependencies->generation();
                        $epoch = (int) $cache->get($key.':input-epoch', 0);
                        $this->metricAssessment = ['key' => $observationKey.':metrics', 'token' => $token, 'state_key' => $key.':state'];
                        $page = $this->dataHealthPage($pilot, ['scope_game_ids' => [$id]]);
                        $untrackedChange = $generation !== $dependencies->generation() && $epoch === (int) $cache->get($key.':input-epoch', 0);
                        if ($untrackedChange || $token !== $this->healthObservationToken($pilot, $id)) {
                            $cache->forget($observationKey.':metrics');
                            $cache->forever($key.':checkpoint', $checkpoint);
                            return false;
                        }
                        if (! empty($page['game_pending'])) {
                            $cache->forever($key.':checkpoint', $checkpoint);
                            return false;
                        }
                        $contribution = $page['contribution'];
                        foreach ($contribution as &$section) {
                            if (is_array($section)) {
                                $budget = 12;
                                $this->boundHealthSamples($section, $budget);
                            }
                        }
                        unset($section);
                        $observation = ['token' => $token, 'contribution' => $contribution];
                        if (! $cache->put($observationKey, $observation, now()->addDays(14))) {
                            throw new \RuntimeException('Unable to save the game health checkpoint.');
                        }
                        $cache->forget($observationKey.':metrics');
                    }
                    $checkpoint['observed'][$id] = true;
                    if (isset($dirty[$id])) {
                        $expected = $dirty[$id];
                        $cache->lock($key.':dirty-lock', 30)->block(3, function () use ($cache, $key, $id, $expected): void {
                            $pending = $cache->get($key.':dirty', []);
                            if (($pending[$id] ?? null) === $expected) {
                                unset($pending[$id]);
                                $cache->put($key.':dirty', $pending, now()->addDays(14));
                            }
                        });
                    }
                    if (! $priority) {
                        $this->mergeHealthContribution($checkpoint['aggregate'], $observation['contribution']);
                        $checkpoint['offset']++;
                    }
                    if ($priority || $audited) {
                        break;
                    }
                }
                $remainingDirty = array_intersect_key($cache->get($key.':dirty', []), array_flip($current));
                if ($checkpoint['offset'] >= count($current) && $remainingDirty === []) {
                    $epoch = (int) $cache->get($key.':input-epoch', 0);
                    if ($checkpoint['epoch'] !== $epoch) {
                        // Recombine cached observations; never throw away unrelated game checks.
                        $checkpoint['epoch'] = $epoch;
                        $checkpoint['offset'] = 0;
                        $checkpoint['aggregate'] = [];
                    } else {
                        $completed = true;
                    }
                }
                if (! $completed) {
                    $partial = app(NhlPregameHygiene::class)->summarize($checkpoint['aggregate']['hygiene'] ?? []);
                    $staleAggregate = array_intersect(array_slice($checkpoint['ids'], 0, $checkpoint['offset']), array_keys($remainingDirty)) !== [];
                    if ($staleAggregate) {
                        $checkpoint['epoch'] = (int) $cache->get($key.':input-epoch', 0);
                        $checkpoint['offset'] = 0;
                        $checkpoint['aggregate'] = [];
                        $partial = app(NhlPregameHygiene::class)->summarize([]);
                    }
                    $cache->forever($key.':checkpoint', $checkpoint);
                    $cache->forever($key.':hygiene', [...$partial, 'complete_pct' => null, 'confirmed_pct' => null, 'error_pct' => null,
                        'assessed_games' => $checkpoint['offset'], 'eligible_games' => count($current),
                        'assessment_complete' => false, 'checked_at' => now()->toIso8601String()]);
                    return false;
                }
                $page = $this->dataHealthPage($pilot, [...$checkpoint['aggregate'], 'scope_game_ids' => $checkpoint['ids'],
                    'aggregate_only' => true, 'offset' => count($current)]);
                $payload = $this->buildPayload($pilot, $this->coverage($pilot, $page['health']));
                if ($checkpoint['epoch'] !== (int) $cache->get($key.':input-epoch', 0)) {
                    $cache->forever($key.':checkpoint', $checkpoint);
                    return false;
                }
                $cache->forever($key, $payload);
                $cache->forget($key.':hygiene');
                $cache->forget($key.':checkpoint');
                $cache->forever($key.':state', ['status' => 'available', 'updated_at' => now()->toIso8601String()]);

                return true;
            });
        } finally {
            $this->metricAssessment = null;
            $this->assessmentDependencies = null;
        }
    }

    /** Coalesce exact changed games; cache tokens fence both concurrent audit pages and cached observations. */
    public function invalidateHealthGames(array $ids): void
    {
        $pilot = $this->pilot();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($pilot === null || $ids === []) {
            return;
        }
        $cache = $this->healthCache();
        $key = $this->healthKey($pilot);
        $cache->lock($key.':dirty-lock', 30)->block(3, function () use ($cache, $key, $ids): void {
            $token = (string) \Illuminate\Support\Str::uuid();
            foreach (array_chunk($ids, 500) as $chunk) {
                $cache->putMany(array_fill_keys(array_map(fn ($id): string => 'pregame-health-input:'.$id, $chunk), $token), now()->addDays(14));
            }
            $pending = $cache->get($key.':dirty', []);
            // The directly repaired game comes first; changed histories retain exact consumer identities.
            $cache->put($key.':dirty', array_fill_keys($ids, $token) + $pending, now()->addDays(14));
            $cache->add($key.':input-epoch', 0, now()->addYears(10));
            $cache->increment($key.':input-epoch');
        });
    }

    /** Compare small saved context metadata, not expensive statistical values. */
    private function healthObservationToken(NhlModelRun $pilot, int $gameId): string
    {
        $parts = [NhlPregameHygiene::VERSION, $this->healthCache()->get('pregame-health-input:'.$gameId)];
        foreach (['team', 'player'] as $entity) {
            $parts[] = (array) DB::table('nhl_'.$entity.'_game_pregame_contexts')->whereIn('model_run_id', $this->sourceIds($pilot))
                ->where('nhl_game_id', $gameId)->selectRaw('COUNT(*) AS record_count, MAX(updated_at) AS updated')->first();
        }
        $parts[] = DB::table('nhl_pregame_context_run_games as work')->join('nhl_pregame_context_runs as owner', 'owner.id', '=', 'work.run_id')
            ->whereIn('owner.model_run_id', $this->sourceIds($pilot))->where('work.nhl_game_id', $gameId)->orderBy('work.id')
            ->get(['work.state', 'work.snapshot_completed_at', 'work.comparisons_completed_at'])->toArray();
        if (\Illuminate\Support\Facades\Schema::hasTable('nhl_pregame_workstream_goals')) {
            $date = DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('game_date');
            $parts[] = $date === null ? ['missing_game' => true] : DB::table('nhl_pregame_workstream_goals')->whereIn('model_run_id', $this->sourceIds($pilot))
                ->whereNotNull('dirty_from')->whereDate('dirty_from', '<=', $date)->orderBy('id')->pluck('dirty_from', 'id')->all();
        }
        return hash('sha256', serialize($parts));
    }

    /** Bound cached diagnostic examples across a game, retaining every numeric check count. */
    private function boundHealthSamples(array &$state, int &$budget): void
    {
        foreach ($state as $key => &$value) {
            if (! is_array($value)) {
                continue;
            }
            if ($key === 'samples') {
                $value = array_slice($value, 0, max(0, $budget));
                $budget -= count($value);
            } else {
                $this->boundHealthSamples($value, $budget);
            }
        }
    }

    /** Merge cached game observations without rescanning their histories or averaging percentages. */
    private function mergeHealthContribution(array &$aggregate, array $part): void
    {
        $merge = function (array &$target, array $source) use (&$merge): void {
            foreach ($source as $key => $value) {
                if ($key === 'samples') {
                    $target[$key] = array_slice([...(array) ($target[$key] ?? []), ...$value], 0, isset($source['window']) ? 3 : 10);
                } elseif (in_array($key, ['latest_date', 'latest_context'], true)) {
                    $target[$key] = max($target[$key] ?? '', $value ?? '') ?: null;
                } elseif (is_array($value)) {
                    if (in_array($key, ['repairs', 'supported', 'population_unknown'], true)) {
                        $target[$key] = array_replace_recursive($target[$key] ?? [], $value);
                    } else {
                        $target[$key] ??= [];
                        $merge($target[$key], $value);
                    }
                } elseif (is_int($value) || is_float($value)) {
                    $target[$key] = ($target[$key] ?? 0) + $value;
                } else {
                    $target[$key] = $value;
                }
            }
        };
        $merge($aggregate, $part);
    }

    /** Retain both the last published summary and resumable audit progress after failure. */
    public function healthRefreshFailed(NhlModelRun $pilot): void
    {
        if (! self::isPilot($pilot) || $this->pilot()?->id !== $pilot->id) {
            return;
        }
        $this->healthCache()->forever($this->healthKey($pilot).':state', [
            ...$this->healthCache()->get($this->healthKey($pilot).':state', []), 'status' => 'failed',
            'last_failure_at' => now()->toIso8601String(),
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
        $payload['inventory'] ??= ['label' => 'Shared Pregame facts', 'read_only_union' => true,
            'primary_source_id' => (int) $pilot->id, 'sources' => array_map(fn ($source): array => [
                'id' => (int) $source->id, 'name' => $source->name, 'role' => $source->id === $pilot->id ? 'base' : 'supplement',
                'available' => true, 'team_snapshots' => null, 'player_snapshots' => null], $this->sources($pilot))];
        $payload['health_snapshot'] = ['available' => $saved !== null, 'status' => $state['status'] ?? ($saved === null ? 'pending' : 'available'),
            'checked_at' => $saved['counts_checked_at'] ?? null, 'message' => $state['message'] ?? null,
            'last_failure_at' => $state['last_failure_at'] ?? null, 'current_game_id' => $state['current_game_id'] ?? null,
            'checked_entities' => $state['checked_entities'] ?? null,
            'refresh_url' => route('admin.nhl-sat-models.workspace.health.refresh')];
        $partialHygiene = $cache->get($key.':hygiene');
        if (is_array($partialHygiene) && ($partialHygiene['checked_at'] ?? '') > ($saved['counts_checked_at'] ?? '')) {
            $payload['data_health']['hygiene'] = $partialHygiene;
        }
        if (isset($payload['data_health']['hygiene']) && ($payload['data_health']['hygiene']['version'] ?? null) !== NhlPregameHygiene::VERSION) {
            $payload['data_health']['hygiene'] = app(NhlPregameHygiene::class)->unconfirmedLegacy($payload['data_health']['hygiene']);
        }
        try {
            $inventory = $this->tierOneInventory($pilot, $saved);
            $payload['tier_one'] = app(NhlTierOneHealth::class)->inventorySummary($inventory);
            if ($inventory === null) {
                $payload['tier_one']['message'] = 'Prepare or refresh the health summary to establish its shared game scope. This does not rebuild Pregame context.';
            }
        } catch (\Throwable $error) {
            report($error);
            $payload['tier_one'] = ['available' => false, 'message' => 'Tier 1 health is temporarily unavailable. Shared Pregame figures remain available.'];
        }
        try {
            $payload['tier_two'] = app(NhlTierTwoFactHealth::class)->inventorySummary($inventory ?? null);
        } catch (\Throwable $error) {
            report($error);
            $payload['tier_two'] = ['available' => false, 'message' => 'Tier 2 health is temporarily unavailable. Existing Pregame figures remain available.'];
        }
        unset($payload['tier_one_inventory']);
        $payload['prepared_inputs'] = array_map(fn ($source): array => app(NhlPreparedPredictionInputs::class)->summary($source), $this->sources($pilot));

        return $payload;
    }

    /** Resolve exact completed game identities from the prepared scope; legacy reads use indexed metadata only. */
    public function tierOneInventory(?NhlModelRun $pilot = null, ?array $saved = null): ?array
    {
        $pilot ??= $this->pilot();
        if ($pilot === null) {
            return null;
        }
        $saved ??= $this->healthCache()->get($this->healthKey($pilot));
        if ($saved === null) {
            return null;
        }
        if (array_key_exists('tier_one_inventory', $saved)) {
            $inventory = $saved['tier_one_inventory'];
            $expected = data_get($saved, 'data_health.completeness.eligible_games', collect($saved['coverage'] ?? [])->sum('games'));

            return array_sum(array_map('count', $inventory)) === $expected ? $inventory : null;
        }
        // Older published summaries have counts but no ID manifest. Do not invalidate them.
        $games = $this->inventoryGames($pilot)->get(['nhl_game_id', 'season_id']);
        $groups = $games->groupBy('season_id');
        $counts = collect($saved['coverage'] ?? []);
        if ($counts->sum('games') !== $games->count() || $counts->contains(fn ($season): bool =>
            (int) $season['games'] !== $groups->get($season['season'], collect())->count())) {
            return null;
        }

        return $groups->map(fn ($group): array => $group->pluck('nhl_game_id')->unique()->values()->all())->all();
    }

    /** Live task/worker state is independent of cached historical completeness. */
    public function activity(?int $timingRunId = null, int $timingPage = 1): array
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

        $activities = array_map(fn ($source): array => ['source_id' => (int) $source->id, 'name' => $source->name,
            ...app(NhlPregameWorkerActivity::class)->snapshot($source)], $this->sources($pilot));
        $primaryActivity = $activities[0];
        unset($primaryActivity['source_id'], $primaryActivity['name']);
        $goals = app(NhlPregameWorkstreams::class)->payload($pilot);
        $executions = collect($activities)->flatMap(fn ($activity) => $activity['workers'])
            ->merge(collect($goals['areas'] ?? [])->flatMap(fn ($area) => $area['workers']))
            ->sortByDesc('started_at')->unique(fn ($worker): string => $worker['server'].':'.$worker['pid'])->values();
        $observed = collect($activities)->every(fn ($activity): bool => $activity['available']);
        $layerActivity = ['sources' => app(NhlPregameWorkerActivity::class)->sourceSnapshot()];
        foreach (['inputs', 'calculated', 'stored'] as $layer) {
            $layerActivity[$layer] = ['available' => $observed, 'shared' => true,
                'workers' => $executions->filter(fn ($worker): bool => ! in_array($worker['pool'] ?? null, ['coordination', 'sources'], true)
                    && ($layer === 'calculated' || ($worker['pool'] ?? null) !== 'league'))->values()->all()];
        }
        $recentImportIds = DB::table('nhl_game_import_runs')->orderByDesc('id')->limit(200)->select('id');
        $sourceImports = DB::table('nhl_game_import_runs')->whereIn('id', DB::query()->fromSub($recentImportIds, 'recent')->select('id'))
            ->whereIn('payload->pregame_health_source_model_id', $this->sourceIds($pilot))->orderByDesc('id')->limit(20)
            ->get(['id', 'status', 'start_date', 'queued_jobs', 'last_error', 'updated_at', 'payload->pregame_repair_game_id as game_id'])->all();

        try {
            $playerTrends = app(NhlPlayerPregameTrends::class)->summary();
        } catch (\Throwable $error) {
            report($error);
            $playerTrends = ['available' => false, 'games' => [], 'reason' => 'Optional trend activity is unavailable.'];
        }

        return ['source_id' => (int) $pilot->id, 'inventory_activity' => $activities, 'layer_activity' => $layerActivity, 'source_imports' => $sourceImports,
            'build_timings' => $this->buildTimings($timingRunId, $timingPage),
            'player_trends' => $playerTrends,
            'prepared_inputs' => array_map(fn ($source): array => app(NhlPreparedPredictionInputs::class)->summary($source), $this->sources($pilot)),
            'run' => $progress, 'workers' => $workers, 'workstreams' => $streams,
            'limits' => self::limits($pilot), 'goals_url' => route('admin.nhl-sat-models.workspace.goals'),
            'workers_url' => route('admin.nhl-sat-models.workspace.workers'), 'inspector_url' => route('admin.nhl-sat-models.workspace.inspect'),
            'automation' => ['enabled' => (bool) $schedule?->enabled,
                'settings_url' => route('admin.nhl-sat-models.context.auto-sync.show', $pilot),
                'toggle_url' => route('admin.nhl-sat-models.context.auto-sync.toggle', $pilot)],
            'workstream_goals' => $goals,
            'worker_fleet' => app(NhlPregameWorkerActivity::class)->fleet($executions
                ->merge($layerActivity['sources']['workers'] ?? [])->values()->all()),
            'worker_activity' => $primaryActivity];
    }

    /** Read bounded timing evidence independently of cached health; never prepare data from this read. */
    public function buildTimings(?int $selectedId = null, int $page = 1): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('nhl_pregame_context_runs', 'pregame_requested_at')) {
            return ['available' => false, 'reason' => 'Install the Pregame timing migration.', 'runs' => [], 'selected' => null, 'games' => []];
        }
        $pilot = $this->pilot();
        if ($pilot === null) {
            return ['available' => false, 'reason' => 'Pregame sources are unavailable.', 'runs' => [], 'selected' => null, 'games' => []];
        }
        $sourceIds = $this->sourceIds($pilot);
        $runs = NhlPregameContextRun::query()->whereIn('model_run_id', $sourceIds)->orderByDesc('id')->limit(20)
            ->get(['id', 'model_run_id', 'status', 'created_at', 'pregame_requested_at', 'pregame_completed_at', 'pregame_timing_scope', 'total_games']);
        $run = $selectedId === null ? $runs->first() : NhlPregameContextRun::query()
            ->whereIn('model_run_id', $sourceIds)->findOrFail($selectedId);
        if ($run === null) {
            return ['available' => true, 'runs' => [], 'selected' => null, 'games' => []];
        }
        $at = \Carbon\CarbonImmutable::now('UTC');
        $seconds = static fn ($start, $end): ?int => $start === null ? null : (int) max(0,
            \Carbon\CarbonImmutable::parse($start, 'UTC')->diffInSeconds(\Carbon\CarbonImmutable::parse($end, 'UTC'), false));
        $counts = $run->games()->selectRaw('COUNT(*) as total, COUNT(pregame_completed_at) as completed')->first();
        $completed = (int) $counts->completed;
        $total = (int) $counts->total;
        $elapsed = $seconds($run->pregame_requested_at, $run->pregame_completed_at ?? $at);
        $page = max(1, min($page, max(1, (int) ceil($total / 50))));
        $rows = DB::table('nhl_pregame_context_run_games as work')->leftJoin('nhl_games as game', 'game.nhl_game_id', '=', 'work.nhl_game_id')
            ->leftJoin('nhl_prepared_prediction_builds as input', 'input.id', '=', 'work.prepared_input_build_id')
            ->leftJoin('nhl_prepared_prediction_builds as population', 'population.id', '=', 'input.reference_id')
            ->where('work.run_id', $run->id)->orderBy('work.sequence')->orderBy('work.id')->offset(($page - 1) * 50)->limit(50)
            ->get(['work.nhl_game_id', 'work.game_date', 'work.state', 'work.last_error', 'work.pregame_requested_at',
                'work.pregame_completed_at', 'work.prepared_input_build_id', 'work.snapshot_completed_at', 'work.comparisons_completed_at',
                'game.home_team_abbrev', 'game.away_team_abbrev', 'input.phase as input_phase', 'input.status as input_status',
                'input.last_error as input_error', 'population.phase as population_phase']);
        $games = $rows->map(function ($row) use ($run, $seconds, $at): array {
            $status = $row->pregame_requested_at === null ? 'unavailable' : ($row->pregame_completed_at !== null ? 'completed'
                : ($row->input_status === 'failed' ? 'failed' : match ($row->state) {
                    'complete' => 'waiting', 'pending', 'ready' => 'queued', 'processing' => 'running', default => $row->state,
                }));
            $stage = $row->pregame_completed_at !== null ? 'Complete' : ($row->pregame_requested_at === null ? 'Timing unavailable'
                : ($row->input_status === 'waiting' ? 'Waiting for shared preparation · '.($row->population_phase ?? 'pregame')
                    : ($row->input_phase ?? ($row->comparisons_completed_at !== null && $run->pregame_timing_scope === 'full_inputs'
                        ? 'Waiting for final input admission' : ($row->snapshot_completed_at !== null ? 'Comparisons' : 'Context')))));

            return ['game_id' => (int) $row->nhl_game_id, 'date' => $row->game_date,
                'matchup' => ($row->away_team_abbrev ?? '?').' @ '.($row->home_team_abbrev ?? '?'),
                'status' => $status, 'stage' => $stage, 'requested_at' => $row->pregame_requested_at === null ? null
                    : \Carbon\CarbonImmutable::parse($row->pregame_requested_at)->toIso8601String(),
                'completed_at' => $row->pregame_completed_at === null ? null : \Carbon\CarbonImmutable::parse($row->pregame_completed_at)->toIso8601String(),
                'elapsed_seconds' => $seconds($row->pregame_requested_at, $row->pregame_completed_at ?? $at),
                'input_build_id' => $row->prepared_input_build_id, 'error' => $row->input_error ?? $row->last_error];
        })->all();

        return ['available' => true, 'observed_at' => $at->toIso8601String(), 'runs' => $runs->map(fn ($item): array => [
            'id' => (int) $item->id, 'source_id' => (int) $item->model_run_id, 'status' => $item->status,
            'requested_at' => ($item->pregame_requested_at ?? $item->created_at)?->toIso8601String(),
            'scope' => $item->pregame_timing_scope])->all(),
            'selected' => ['id' => (int) $run->id, 'scope' => $run->pregame_timing_scope,
                'status' => $run->pregame_requested_at === null ? 'unavailable' : ($run->pregame_completed_at !== null ? 'completed'
                    : ($run->status === 'completed' ? 'preparing' : $run->status)),
                'requested_at' => $run->pregame_requested_at?->toIso8601String(),
                'completed_at' => $run->pregame_completed_at?->toIso8601String(), 'elapsed_seconds' => $elapsed,
                'completed_games' => $run->pregame_requested_at === null ? null : $completed, 'total_games' => $total,
                'average_seconds' => $elapsed !== null && $completed > 0 ? round($elapsed / $completed, 1) : null,
                'provisional' => $run->pregame_completed_at === null],
            'games' => $games, 'page' => $page, 'pages' => max(1, (int) ceil($total / 50)), 'page_size' => 50];
    }

    /** Match the explicitly approved historical pilot, never the newest or default model. */
    public static function isPilot(NhlModelRun $model): bool
    {
        $name = preg_replace('/[^a-z0-9]/', '', strtolower((string) $model->name));
        $expected = preg_replace('/[^a-z0-9]/', '', strtolower((string) config('nhl-pregame.workspace_model_name', 'Sep2026')));

        return $name === $expected && $model->model_family === 'sat' && $model->workflow_stage === 'training';
    }

    /** Ambiguous or absent pilot configuration disables pilot actions rather than choosing production. */
    public function pilot(): ?NhlModelRun
    {
        $models = NhlModelRun::query()->where('model_family', 'sat')->where('workflow_stage', 'training')
            ->get()->filter(fn ($model) => self::isPilot($model));

        return $models->count() === 1 ? $models->first() : null;
    }

    /** Resolve only explicitly named sources; ambiguity never chooses the newest production model. */
    private function sources(NhlModelRun $primary): array
    {
        $expected = preg_replace('/[^a-z0-9]/', '', strtolower((string) config('nhl-pregame.workspace_supplemental_model_name', 'sat_v2')));
        $matches = NhlModelRun::query()->where('model_family', 'sat')->where('workflow_stage', 'training')
            ->where('id', '!=', $primary->id)->get()->filter(fn ($model): bool =>
                preg_replace('/[^a-z0-9]/', '', strtolower((string) $model->name)) === $expected);

        return $matches->count() === 1 ? [$primary, $matches->first()] : [$primary];
    }

    /** Preserve all source seasons, including a production source's prediction season. */
    private function sourceSeasons(NhlModelRun $source): array
    {
        return collect($source->pregameContextSeasonIds())->push($source->projectionSeasonId())->filter()->unique()->sort()->values()->all();
    }

    /** Source identity is provenance, not a Train/Test classification. */
    private function sourceIds(NhlModelRun $primary): array
    {
        return array_map(fn ($source): int => (int) $source->id, $this->sources($primary));
    }

    /** Scope execution observations to the same explicit sources as the shared facts view. */
    public function observedModelIds(): array
    {
        $pilot = $this->pilot();

        return $pilot === null ? [] : $this->sourceIds($pilot);
    }

    /** Filter a bounded telemetry batch to games in the shared facts universe without scanning history. */
    public function observedGameIds(array $gameIds): array
    {
        $pilot = $this->pilot();

        return $pilot === null ? [] : $this->inventoryGames($pilot, false)->whereIn('nhl_game_id', $gameIds)->pluck('nhl_game_id')->all();
    }

    /** Deduplicate snapshot identities only when their explicit cutoffs match. */
    private function contexts(string $entity, NhlModelRun $primary): \Illuminate\Database\Query\Builder
    {
        $table = 'nhl_'.$entity.'_game_pregame_contexts';
        return DB::table($table.' as context')->whereIn('context.model_run_id', $this->sourceIds($primary))
            ->where('context.context_version', NhlPregameContextBuilder::VERSION)
            ->where(function ($query) use ($table, $entity, $primary): void {
                $query->where('context.model_run_id', $primary->id)->orWhereNotExists(function ($base) use ($table, $entity, $primary): void {
                    $base->selectRaw('1')->from($table.' as base')->where('base.model_run_id', $primary->id)
                        ->where('base.context_version', NhlPregameContextBuilder::VERSION)
                        ->whereColumn('base.nhl_game_id', 'context.nhl_game_id')->whereColumn('base.nhl_team_id', 'context.nhl_team_id')
                        ->whereColumn('base.source_cutoff_at', 'context.source_cutoff_at');
                    if ($entity === 'player') {
                        $base->whereColumn('base.nhl_player_id', 'context.nhl_player_id');
                    }
                });
            });
    }

    /** Coverage includes source-defined seasons and any additional games with stored source facts. */
    private function inventoryGames(NhlModelRun $primary, bool $completedOnly = true): \Illuminate\Database\Query\Builder
    {
        $sources = $this->sources($primary);
        $seasons = collect($sources)->flatMap(fn ($source) => $this->sourceSeasons($source))->unique()->values()->all();
        $ids = array_map(fn ($source): int => (int) $source->id, $sources);
        return DB::table('nhl_games')->when($completedOnly, fn ($query) => $query->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL']))
            ->where(function ($query) use ($seasons, $ids): void {
                $query->whereIn('season_id', $seasons);
                foreach (['team', 'player'] as $entity) {
                    $query->orWhereExists(fn ($context) => $context->selectRaw('1')->from('nhl_'.$entity.'_game_pregame_contexts as stored')
                        ->whereIn('stored.model_run_id', $ids)->where('stored.context_version', NhlPregameContextBuilder::VERSION)
                        ->whereColumn('stored.nhl_game_id', 'nhl_games.nhl_game_id'));
                }
            });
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
        $facts['seasons'] = array_map(fn (array $season): array => [...$season,
            'scope' => 'Season', 'season_label' => substr((string) $season['season'], 0, 4).'–'.substr((string) $season['season'], 6, 2),
            'missing' => max(0, (int) $season['games'] - (int) $season['covered'])], $facts['seasons']);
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
                    'detail' => $season['covered'].' / '.$season['games'].' completed games have both team snapshots in the shared inventory. Player and metric completeness are checked separately.',
                    'maintenance_model_id' => $season['maintenance_model_id'] ?? null];
            }
        }
        $goals = app(NhlPregameWorkstreams::class)->payload($pilot);
        foreach ($goals['areas'] as $area) {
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
        $data = $facts['data_health']['completeness'];
        $health = $data['partial_games'] + $data['missing_games'] > 0 ? 'attention'
            : ($data['eligible_games'] === 0 || $data['unknown_games'] > 0 ? 'incomplete' : 'recorded');
        $history = NhlPregameContextRun::query()->where('model_run_id', $pilot->id)->orderByDesc('id')->limit(10)->get()
            ->map(fn ($item) => $this->progress($item));

        $blocked = $run === null ? collect() : DB::table('nhl_pregame_context_run_games')
            ->where('run_id', $run->id)->where('state', 'blocked')->orderBy('game_date')->orderBy('nhl_game_id')
            ->limit(101)->get(['nhl_game_id', 'game_date', 'last_error']);

        $schedule = \App\Models\ScheduledProcess::query()->where('key', ScheduledProcessManager::pregameContextKey($pilot->id))->first();

        return ['automation' => ['enabled' => (bool) $schedule?->enabled,
                'settings_url' => route('admin.nhl-sat-models.context.auto-sync.show', $pilot),
                'toggle_url' => route('admin.nhl-sat-models.context.auto-sync.toggle', $pilot)],
            'data_health' => $facts['data_health'], 'inventory' => $facts['inventory'], 'tier_one_inventory' => $facts['tier_one_inventory'],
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

    /** Count the logical union without copying rows or treating model roles as coverage boundaries. */
    private function coverage(NhlModelRun $pilot, array $health): array
    {
        $sources = $this->sources($pilot);
        $contexts = $this->contexts('team', $pilot);
        $covered = (clone $contexts)->join('nhl_games as game', 'game.nhl_game_id', '=', 'context.nhl_game_id')
            ->where(fn ($query) => $query->whereColumn('context.nhl_team_id', 'game.home_team_id')->orWhereColumn('context.nhl_team_id', 'game.away_team_id'))
            ->select('context.nhl_game_id')->groupBy('context.nhl_game_id')
            ->groupByRaw("COALESCE(CAST(context.source_cutoff_at AS TEXT), 'unknown-' || CAST(context.model_run_id AS TEXT))")
            ->havingRaw('COUNT(DISTINCT context.nhl_team_id) >= 2');
        // Freshness covers every stored game state; completeness retains its completed-game population.
        $health['latest_context_date'] = DB::table('nhl_games')->whereIn('nhl_game_id', clone $covered)->max('game_date');
        if (isset($health['layers'])) {
            $health['layers']['stored']['latest_context_date'] = $health['latest_context_date'];
            $health['completeness'] = $health['layers']['stored'];
            $latestSources = $this->inventoryGames($pilot, false)->where(function ($query): void {
                foreach (['nhl_boxscores', 'play_by_plays', 'nhl_shifts', 'nhl_shot_attempts_facts', 'nhl_player_game_strength_summaries'] as $table) {
                    $query->orWhereExists(fn ($source) => $source->selectRaw('1')->from($table.' as evidence')
                        ->whereColumn('evidence.nhl_game_id', 'nhl_games.nhl_game_id'));
                }
            });
            $health['layers']['sources']['latest_context_date'] = $latestSources->max('game_date');
            foreach (['inputs', 'calculated'] as $layer) {
                $latest = $this->inventoryGames($pilot, false)->whereIn('nhl_game_id', clone $covered)
                    ->where(function ($query) use ($pilot, $layer): void {
                        foreach (['team', 'player'] as $entity) {
                            $query->orWhereExists(function ($metric) use ($pilot, $layer, $entity): void {
                                $metric->selectRaw('1')->from('nhl_'.$entity.'_game_pregame_context_metrics as metric')
                                    ->join('nhl_'.$entity.'_game_pregame_contexts as parent', 'parent.id', '=', 'metric.'.$entity.'_context_id')
                                    ->whereIn('parent.model_run_id', $this->sourceIds($pilot))->where('parent.context_version', NhlPregameContextBuilder::VERSION)
                                    ->whereColumn('parent.nhl_game_id', 'nhl_games.nhl_game_id')->whereNotNull('metric.value');
                                if ($layer === 'inputs') {
                                    $metric->where('metric.metric_key', 'games');
                                }
                            });
                        }
                    });
                $health['layers'][$layer]['latest_context_date'] = $latest->max('game_date');
            }
        }
        $games = $this->inventoryGames($pilot);
        $seasonIds = collect($sources)->flatMap(fn ($source) => $this->sourceSeasons($source))
            ->merge((clone $games)->distinct()->pluck('season_id'))->unique()->sort()->values();
        $seasons = [];
        foreach ($seasonIds as $season) {
            $seasonGames = (clone $games)->where('season_id', $season);
            $owner = collect($sources)->first(fn ($source) => in_array((string) $season, $this->sourceSeasons($source), true));
            $seasons[] = ['season' => (string) $season, 'games' => (clone $seasonGames)->count(),
                'covered' => (clone $seasonGames)->whereIn('nhl_game_id', clone $covered)->count(),
                'maintenance_model_id' => $owner?->id];
        }
        $coveredDates = (clone $games)->whereIn('nhl_game_id', clone $covered)->select('game_date')
            ->selectRaw('COUNT(*) AS covered')->groupBy('game_date')->get()->keyBy('game_date');
        $dates = (clone $games)->select('game_date')->selectRaw('COUNT(*) AS games')->groupBy('game_date')
            ->orderBy('game_date')->get()->map(fn ($date): array => ['date' => $date->game_date,
                'games' => (int) $date->games, 'covered' => (int) ($coveredDates->get($date->game_date)?->covered ?? 0)])->all();
        $sourceRows = array_map(function ($source) use ($pilot, $contexts): array {
            return ['id' => (int) $source->id, 'name' => $source->name, 'role' => $source->id === $pilot->id ? 'base' : 'supplement', 'available' => true,
                'team_snapshots' => (clone $contexts)->where('context.model_run_id', $source->id)->count(),
                'player_snapshots' => $this->contexts('player', $pilot)->where('context.model_run_id', $source->id)->count()];
        }, $sources);
        if (count($sources) === 1) {
            $sourceRows[] = ['id' => null, 'name' => config('nhl-pregame.workspace_supplemental_model_name', 'sat_v2'),
                'role' => 'supplement', 'available' => false, 'team_snapshots' => null, 'player_snapshots' => null];
        }
        return ['data_health' => $health, 'dates' => $dates, 'seasons' => $seasons,
            'tier_one_inventory' => (clone $games)->get(['nhl_game_id', 'season_id'])->groupBy('season_id')
                ->map(fn ($group): array => $group->pluck('nhl_game_id')->unique()->values()->all())->all(),
            'teams' => (clone $contexts)->count(), 'players' => $this->contexts('player', $pilot)->count(),
            'inventory' => ['label' => 'Shared Pregame facts', 'sources' => $sourceRows, 'primary_source_id' => (int) $pilot->id,
                'latest_saved_date' => (clone $contexts)->max('context.game_date'), 'read_only_union' => true],
            'cutoff' => ($cutoff = (clone $contexts)->max('context.source_cutoff_at')) === null ? null : \Carbon\CarbonImmutable::parse($cutoff, 'UTC')->toIso8601String(),
            'checked_at' => now()->toIso8601String()];
    }

    /** Stable factual identity; unknown cutoffs never merge two unrelated source snapshots. */
    private function cutoffKey(object $row): string
    {
        return $row->source_cutoff_at === null ? 'unknown-'.$row->model_run_id : (string) $row->source_cutoff_at;
    }

    /** Retain source parents and prefer Sep2026 only for identical snapshot identities. */
    private function preferredContexts(\Illuminate\Support\Collection $rows, string $entity, NhlModelRun $primary): \Illuminate\Support\Collection
    {
        return $rows->sortBy(fn ($row): int => (int) $row->model_run_id === (int) $primary->id ? 0 : 1)
            ->unique(fn ($row): string => implode('|', [$row->nhl_game_id, $row->nhl_team_id,
                $entity === 'player' ? $row->nhl_player_id : '', $this->cutoffKey($row)]))->values();
    }

    /** Check normalized-row presence with indexed EXISTS, preserving any supplemental row's owner. */
    private function withMetricPresence(\Illuminate\Support\Collection $rows, string $entity, NhlModelRun $primary, array $sources): \Illuminate\Support\Collection
    {
        $table = 'nhl_'.$entity.'_game_pregame_contexts';
        $foreign = $entity === 'player' ? 'player_context_id' : 'team_context_id';
        $exists = fn ($query) => $query->selectRaw('1')->from('nhl_'.$entity.'_game_pregame_context_metrics as metric')
            ->whereColumn('metric.'.$foreign, 'context.id');
        $present = DB::table($table.' as context')->whereIn('context.id', $rows->pluck('id'))
            ->whereExists($exists)->pluck('context.id')->flip();
        $sameTraining = count($sources) < 2 || collect($sources[0]->train_season_ids ?? [])->map('strval')->sort()->values()->all()
            === collect($sources[1]->train_season_ids ?? [])->map('strval')->sort()->values()->all();
        $compatible = DB::table($table.' as context')->whereIn('context.id', $rows->where('model_run_id', '!=', $primary->id)->pluck('id'))
            ->whereExists(function ($query) use ($entity, $foreign, $sameTraining): void {
                $query->selectRaw('1')->from('nhl_'.$entity.'_game_pregame_context_metrics as metric')->whereColumn('metric.'.$foreign, 'context.id');
                if (! $sameTraining) {
                    $query->whereNotIn('metric.window_key', ['train', 'venue_train', 'opponent_train']);
                }
            })->pluck('context.id')->flip();
        $preferred = $this->preferredContexts($rows, $entity, $primary);
        foreach ($preferred as $row) {
            $row->has_metrics = $present->has($row->id);
            $row->metric_run_id = null;
            $row->metric_source_id = null;
            if ($row->has_metrics || $row->source_cutoff_at === null) {
                continue;
            }
            $donor = $rows->first(fn ($candidate): bool => (int) $candidate->model_run_id !== (int) $primary->id
                && $candidate->nhl_game_id === $row->nhl_game_id && $candidate->nhl_team_id === $row->nhl_team_id
                && ($entity !== 'player' || $candidate->nhl_player_id === $row->nhl_player_id)
                && $candidate->source_cutoff_at === $row->source_cutoff_at && $compatible->has($candidate->id));
            if ($donor !== null) {
                $row->has_metrics = true;
                $row->metric_run_id = $donor->run_id;
                $row->metric_source_id = $donor->model_run_id;
            }
        }
        return $preferred;
    }

    /** Resume independently committed parents within the configured entity and elapsed-time budgets. */
    private function metricCompleteness(
        string $entity,
        \Illuminate\Support\Collection $rows,
        \Illuminate\Support\Collection $selected,
        NhlModelRun $primary,
        array $sources,
        array $shapes,
        ?object $game = null,
        ?array &$hygiene = null,
    ): array {
        if ($this->metricAssessment === null || $game === null || $hygiene === null) {
            return $this->metricCompletenessForRows($entity, $rows, $selected, $primary, $sources, $shapes, $game, $hygiene);
        }
        $cache = $this->healthCache();
        $context = $this->metricAssessment;
        $saved = $cache->get($context['key'], []);
        if (($saved['token'] ?? null) !== $context['token']) {
            $saved = ['token' => $context['token'], 'parents' => []];
        }
        $result = array_fill_keys(['missing_rows', 'unavailable_values', 'history_gaps', 'input_unknown',
            'input_windows', 'value_gaps', 'reference_gaps', 'reference_unknown'], 0);
        $result['issues'] = $result['layer_issues'] = [];
        foreach ($selected as $parent) {
            $identity = hash('sha256', serialize([$entity, $parent->id, $parent->model_run_id,
                $parent->nhl_team_id, $parent->nhl_player_id ?? null, $parent->source_cutoff_at]));
            if (! isset($saved['parents'][$identity])) {
                if ($this->metricPagesRemaining <= 0
                    || ($this->metricPagesRemaining < $this->metricPageLimit && (float) now()->format('U.u') - $this->assessmentStartedAt >= 15)) {
                    return ['assessment_pending' => true];
                }
                $this->metricPagesRemaining--;
                $parentHygiene = [];
                $available = $rows->filter(fn ($row): bool => (int) $row->nhl_team_id === (int) $parent->nhl_team_id
                    && ($entity === 'team' || (int) $row->nhl_player_id === (int) $parent->nhl_player_id));
                $coverage = $this->metricCompletenessForRows($entity, $available, collect([$parent]),
                    $primary, $sources, $shapes, $game, $parentHygiene);
                $budget = 12;
                $this->boundHealthSamples($parentHygiene, $budget);
                $saved['parents'][$identity] = ['coverage' => $coverage, 'hygiene' => $parentHygiene];
                if (! $cache->put($context['key'], $saved, now()->addDays(14))) {
                    throw new \RuntimeException('Unable to save the player health checkpoint.');
                }
                $cache->forever($context['state_key'], [...$cache->get($context['state_key'], []),
                    'current_game_id' => (int) $game->nhl_game_id, 'checked_entities' => count($saved['parents']),
                    'updated_at' => now()->toIso8601String()]);
            }
            $part = $saved['parents'][$identity];
            foreach ($result as $key => $value) {
                if ($key === 'issues') {
                    $result[$key] = [...$value, ...$part['coverage'][$key]];
                } elseif ($key === 'layer_issues') {
                    foreach ($part['coverage'][$key] as $reason => $details) {
                        $result[$key][$reason] = [...($result[$key][$reason] ?? []), ...$details];
                    }
                } else {
                    $result[$key] += $part['coverage'][$key];
                }
            }
            $this->mergeHealthContribution($hygiene, $part['hygiene']);
        }

        return $result;
    }

    /** Measure required stored rows with compact SQL masks for one bounded parent population. */
    private function metricCompletenessForRows(
        string $entity,
        \Illuminate\Support\Collection $rows,
        \Illuminate\Support\Collection $selected,
        NhlModelRun $primary,
        array $sources,
        array $shapes,
        ?object $game = null,
        ?array &$hygiene = null,
    ): array {
        if ($selected->isEmpty()) {
            return ['missing_rows' => 0, 'unavailable_values' => 0, 'issues' => [], 'layer_issues' => [], 'history_gaps' => 0,
                'input_unknown' => 0, 'input_windows' => 0, 'value_gaps' => 0, 'reference_gaps' => 0, 'reference_unknown' => 0];
        }
        $bits = [];
        foreach ($shapes as $shape) {
            foreach ($shape as $strengths) {
                foreach ($strengths as $values) {
                    foreach (array_keys($values) as $key) {
                        if (! isset($bits[$key])) {
                            if (count($bits) >= 62) {
                                throw new \RuntimeException('Pregame metric coverage exceeds its bounded integer schema.');
                            }
                            $bits[$key] = 1 << count($bits);
                        }
                    }
                }
            }
        }
        $case = 'CASE metric_key';
        $bindings = [];
        foreach ($bits as $key => $bit) {
            $case .= ' WHEN ? THEN '.$bit;
            $bindings[] = $key;
        }
        $case .= ' ELSE 0 END';
        $foreign = $entity === 'player' ? 'player_context_id' : 'team_context_id';
        $metadata = array_keys($bits);
        $query = DB::table('nhl_'.$entity.'_game_pregame_context_metrics')->whereIn($foreign, $rows->pluck('id'))
            ->where('measure_key', 'value')->select([$foreign, 'window_key', 'strength'])
            ->selectRaw('SUM('.$case.') AS present_mask', $bindings)
            ->selectRaw('SUM(CASE WHEN value IS NULL THEN '.$case.' ELSE 0 END) AS null_mask', $bindings)
            ->groupBy($foreign, 'window_key', 'strength');
        $reference = "value IS NOT NULL AND sample_games > 0 AND window_key <> 'pregame' AND metric_key NOT IN ('games','toi_seconds','individual_missing_games','usable_games')";
        $query->selectRaw('SUM(CASE WHEN '.$reference.' AND rank_population IS NULL AND league_average IS NULL THEN 1 ELSE 0 END) AS reference_unknown')
            ->selectRaw('SUM(CASE WHEN '.$reference.' AND (rank_population IS NOT NULL OR league_average IS NOT NULL) AND '
                .'(rank_population IS NULL OR rank_population <= 0 OR league_average IS NULL OR league_rank IS NULL OR league_rank < 1 OR league_rank > rank_population OR signed_difference IS NULL OR absolute_difference IS NULL '
                .'OR (league_average <> 0 AND percentage_difference IS NULL)) THEN 1 ELSE 0 END) AS reference_gaps');
        foreach (['league_present' => 'league_average IS NOT NULL',
            'league_valid' => 'league_average IS NOT NULL AND rank_population > 0',
            'rankings_present' => 'league_rank IS NOT NULL OR signed_difference IS NOT NULL',
            'rankings_valid' => 'league_average IS NOT NULL AND rank_population > 0 AND league_rank BETWEEN 1 AND rank_population '
                .'AND ABS(signed_difference - (value - league_average)) <= 0.0002 '
                .'AND ABS(absolute_difference - ABS(value - league_average)) <= 0.0002 '
                .'AND (league_average = 0 AND percentage_difference IS NULL OR league_average <> 0 '
                .'AND ABS(percentage_difference - 100 * (value - league_average) / NULLIF(ABS(league_average), 0)) <= 0.001)'] as $name => $condition) {
            $query->selectRaw('SUM(CASE WHEN '.$condition.' THEN '.$case.' ELSE 0 END) AS '.$name, $bindings);
        }
        foreach ($metadata as $key) {
            $query->selectRaw('MAX(CASE WHEN metric_key = ? THEN value END) AS '.$key, [$key]);
        }
        $parents = $rows->keyBy('id');
        $definitions = collect($sources)->mapWithKeys(fn ($source): array => [(int) $source->id =>
            implode(',', collect($source->train_season_ids ?? [])->map('strval')->unique()->sort()->all())]);
        $identity = fn ($row): string => implode('|', [$row->nhl_game_id, $row->nhl_team_id,
            $entity === 'player' ? $row->nhl_player_id : '', $this->cutoffKey($row)]);
        $definition = fn ($window, $row): string => in_array($window, ['train', 'venue_train', 'opponent_train'], true)
            ? $definitions->get($row->model_run_id, '') : 'rolling';
        $groups = [];
        $records = $query->get()->sortBy(fn ($metric): int => (int) $parents[$metric->{$foreign}]->model_run_id === (int) $primary->id ? 0 : 1);
        foreach ($records as $metric) {
            $parent = $parents[$metric->{$foreign}];
            $key = $identity($parent).'|'.$metric->window_key.'|'.$metric->strength.'|'.$definition($metric->window_key, $parent);
            $group = $groups[$key] ?? ['present' => 0, 'nonnull' => 0, 'values' => []];
            $group['present'] |= (int) $metric->present_mask;
            $group['nonnull'] |= (int) $metric->present_mask & ~((int) $metric->null_mask);
            foreach ($metadata as $name) {
                // A numeric base value, including zero, takes precedence over the supplement.
                $group['values'][$name] ??= $metric->{$name};
                if ($metric->{$name} !== null && ! isset($group['checks'][$name])) {
                    $group['checks'][$name]['dependency_parent'] = $parent;
                    foreach (['league_present', 'league_valid', 'rankings_present', 'rankings_valid'] as $check) {
                        $group['checks'][$name][$check] = ((int) $metric->{$check} & $bits[$name]) !== 0;
                    }
                }
            }
            $group['reference_unknown'] ??= (int) $metric->reference_unknown;
            $group['reference_gaps'] ??= (int) $metric->reference_gaps;
            $groups[$key] = $group;
        }
        $issues = [];
        $layerIssues = [];
        $missingRows = 0;
        $unavailable = 0;
        $historyGaps = $inputUnknown = $inputWindows = $valueGaps = $referenceGaps = $referenceUnknown = 0;
        $hygieneChecker = $game !== null && $hygiene !== null ? app(NhlPregameHygiene::class) : null;
        $dependencies = $hygieneChecker !== null ? ($this->assessmentDependencies ?? app(NhlPregameDependencies::class)) : null;
        $manifests = [];
        foreach ($selected as $parent) {
            foreach ($shapes[$parent->model_run_id] as $window => $strengths) {
                foreach ($strengths as $strength => $values) {
                    $group = $groups[$identity($parent).'|'.$window.'|'.$strength.'|'.$definition($window, $parent)]
                        ?? ['present' => 0, 'nonnull' => 0, 'values' => []];
                    $expected = array_sum(array_intersect_key($bits, $values));
                    $missing = $expected & ~$group['present'];
                    $data = $group['values'];
                    if ($game !== null && $hygiene !== null) {
                        foreach ($values as $name => $unused) {
                            $origin = $group['checks'][$name]['dependency_parent'] ?? $parent;
                            $manifestKey = $origin->model_run_id.'|'.($origin->id ?? 0);
                            if (! array_key_exists($manifestKey, $manifests)) {
                                $source = collect($sources)->first(fn ($source): bool => (int) $source->id === (int) $origin->model_run_id);
                                $manifests[$manifestKey] = $dependencies->manifest($origin, $entity, array_map('strval', $source?->train_season_ids ?? []));
                            }
                            $proof = $dependencies->proof($manifests[$manifestKey], $entity, $window, $strength, $name, $game);
                            $references = $group['checks'][$name] ?? [];
                            unset($references['dependency_parent']);
                            $referenceProof = ($references['league_present'] ?? false) || ($references['rankings_present'] ?? false)
                                ? $dependencies->referenceProof($origin, $entity, $window, $strength, $name, $game)
                                : ['state' => 'unknown', 'reason' => 'League peer dependency evidence is not recorded', 'sources' => []];
                            $references['dependency_verified'] = $referenceProof['state'] === 'pass';
                            $references['dependency'] = $referenceProof;
                            $hygieneChecker->observe($hygiene, $entity === 'team' ? 'teams' : ($parent->hygiene_area ?? 'players'),
                                $window, $strength, $name, ($group['present'] & $bits[$name]) !== 0,
                                isset($data[$name]) ? (is_numeric($data[$name]) ? (float) $data[$name] : NAN) : null,
                                $data, $game, $origin, $references, $proof);
                        }
                        if ($entity === 'player') {
                            $hygieneChecker->unsupported($hygiene, $parent->hygiene_area ?? 'players',
                                $window, $strength, $values, $game, $parent);
                        }
                    }
                    $requiredValues = $bits['games'] ?? 0;
                    if (($data['games'] ?? 0) > 0) {
                        $counts = ['games', 'toi_seconds', 'sat', 'sog', 'goals', 'assists', 'points', 'individual_missing_games',
                            'usable_games', 'corsi_for', 'corsi_against', 'wins', 'goals_for', 'goals_against', 'sat_for', 'sat_against', 'sog_for', 'sog_against',
                            'win_pct', 'goals_for_per_game', 'goals_against_per_game', 'sat_for_per_game', 'sat_against_per_game'];
                        $requiredValues |= array_sum(array_intersect_key($bits, array_flip($counts), $values));
                        if (($data['toi_seconds'] ?? 0) > 0) {
                            $requiredValues |= array_sum(array_intersect_key($bits,
                                array_flip(['sat_per_60', 'sog_per_60', 'goals_per_60', 'corsi_for_per_60', 'corsi_against_per_60']), $values));
                        }
                        if (($data['sog'] ?? $data['sog_for'] ?? 0) > 0) {
                            $requiredValues |= $bits['shooting_pct'] ?? 0;
                        }
                        if (($data['corsi_for'] ?? 0) + ($data['corsi_against'] ?? 0) > 0) {
                            $requiredValues |= $bits['corsi_pct'] ?? 0;
                        }
                    }
                    if ($window === 'pregame') {
                        $requiredValues = 0;
                        $history = $groups[$identity($parent).'|l20|ALL|rolling']['values']['games'] ?? 0;
                        if ($history > 0) {
                            $requiredValues |= array_sum(array_intersect_key($bits,
                                array_flip(['days_rest', 'travel_km_since_last_game', 'travel_mi_since_last_game'])));
                        }
                        if ($history > ($data['games_last_7_days'] ?? 0)) {
                            $requiredValues |= $bits['travel_km_last_7_days'] ?? 0;
                        }
                    }
                    $nulls = $requiredValues & $expected & ~$group['nonnull'] & $group['present'];
                    $historyGap = ($data['individual_missing_games'] ?? 0) > 0;
                    if ($window !== 'pregame') {
                        $inputWindows++;
                        $inputUnknown += (int) (! isset($data['games']) || ($strength !== 'ALL' && ! isset($data['individual_missing_games'])));
                    }
                    $historyGaps += (int) $historyGap;
                    $valueGaps += substr_count(decbin($nulls), '1');
                    $referenceGaps += (int) ($group['reference_gaps'] ?? 0);
                    $referenceUnknown += (int) ($group['reference_unknown'] ?? 0);
                    $missingRows += substr_count(decbin($missing), '1');
                    $unavailable += substr_count(decbin($nulls), '1') + (int) $historyGap;
                    if ($missing !== 0 || $nulls !== 0 || $historyGap || ($group['reference_gaps'] ?? 0) || ($group['reference_unknown'] ?? 0)) {
                        $detail = ['entity' => $entity, 'team_id' => (int) $parent->nhl_team_id,
                            'source_model_id' => (int) $parent->model_run_id,
                            'player_id' => $entity === 'player' ? (int) $parent->nhl_player_id : null,
                            'window' => $window, 'strength' => $strength,
                            'missing_metrics' => array_keys(array_filter($bits, fn ($bit): bool => ($missing & $bit) !== 0)),
                            'unavailable_metrics' => array_keys(array_filter($bits, fn ($bit): bool => ($nulls & $bit) !== 0)),
                            'missing_history_games' => (int) ($data['individual_missing_games'] ?? 0),
                            'reference_gaps' => (int) ($group['reference_gaps'] ?? 0), 'reference_unknown' => (int) ($group['reference_unknown'] ?? 0)];
                        if (count($issues) < 6) {
                            $issues[] = $detail;
                        }
                        foreach (['rows' => $missing !== 0, 'values' => $nulls !== 0 || $historyGap, 'history' => $historyGap,
                            'references' => ($group['reference_gaps'] ?? 0) > 0, 'unknown_references' => ($group['reference_unknown'] ?? 0) > 0] as $kind => $affected) {
                            if ($affected && count($layerIssues[$kind] ?? []) < 6) {
                                $layerIssues[$kind][] = $detail;
                            }
                        }
                    }
                }
            }
        }

        $dependencies?->flushRequests();

        return ['missing_rows' => $missingRows, 'unavailable_values' => $unavailable, 'issues' => $issues, 'layer_issues' => $layerIssues,
            'history_gaps' => $historyGaps, 'input_unknown' => $inputUnknown, 'input_windows' => $inputWindows,
            'value_gaps' => $valueGaps, 'reference_gaps' => $referenceGaps, 'reference_unknown' => $referenceUnknown];
    }

    /** Read import presence for an explicit page; integrity details come from the canonical source auditor. */
    private function sourceEvidence(\Illuminate\Support\Collection $games): \Illuminate\Support\Collection
    {
        $query = DB::table('nhl_games as game')->whereIn('game.nhl_game_id', $games->pluck('nhl_game_id'))->select('game.nhl_game_id');
        foreach (['boxscores' => 'nhl_boxscores', 'play_by_play' => 'play_by_plays', 'shifts' => 'nhl_shifts',
            'shot_facts' => 'nhl_shot_attempts_facts', 'on_ice' => 'nhl_player_game_strength_summaries'] as $key => $table) {
            $query->selectRaw('EXISTS (SELECT 1 FROM '.$table.' AS evidence WHERE evidence.nhl_game_id = game.nhl_game_id) AS '.$key);
        }

        return $query->get()->keyBy('nhl_game_id');
    }

    /** Reuse published Tier 1/2 evidence; hygiene must not repeat raw-source audits. */
    private function preparedSourceFindings(\Illuminate\Support\Collection $games): array
    {
        $one = app(NhlTierOneHealth::class);
        $two = app(NhlTierTwoFactHealth::class);
        $dependencies = app(NhlPregameDependencies::class);
        $seasons = [];
        $result = [];
        foreach ($games as $game) {
            $season = (string) $game->season_id;
            $seasons[$season] ??= [
                'one' => $one->cache()->get($one->key($season, 2), []),
                'two' => $two->cache()->get($two->key($season, 2), []),
            ];
            foreach (['one' => NhlTierOneHealth::SOURCES, 'two' => NhlTierTwoFactHealth::TYPES] as $tier => $types) {
                foreach ($types as $type) {
                    $finding = $tier === 'one'
                        ? ($seasons[$season][$tier]['rows'][$game->nhl_game_id]['sources'][$type] ?? null)
                        : ($seasons[$season][$tier]['rows'][$game->nhl_game_id][$type] ?? null);
                    if ($dependencies->verified($finding, $one->cache()->get('pregame-dependency-change:'.$game->nhl_game_id))) {
                        continue;
                    }
                    $failed = $finding !== null && ($finding['quality'] === 'fail' || $finding['coverage'] !== 'complete');
                    $result[$game->nhl_game_id][] = ['code' => $failed ? 'prepared_source_gaps' : 'source_assessment_unknown',
                        'detail' => 'Tier '.($tier === 'one' ? '1' : '2').' '.$type.($failed
                            ? ' has a recorded source/fact issue. Inspect that tier before repairing values.'
                            : ' has no confirmed prepared check. Its dedicated checker owns this assessment.'),
                        'evidence' => ['tier' => $tier === 'one' ? 1 : 2, 'dataset' => $type,
                            'coverage' => $finding['coverage'] ?? 'unknown', 'quality' => $finding['quality'] ?? 'unchecked']];
                }
            }
        }

        return $result;
    }

    /** Accumulate independent layer evidence; unknown is not missing and each game/date is counted once. */
    private function recordLayer(array &$layers, string $key, object $game, string $state, bool $observed, array $reasons, array $sourceIds): void
    {
        $layers[$key] ??= ['counts' => ['complete' => 0, 'partial' => 0, 'missing' => 0, 'unknown' => 0], 'dates' => [], 'latest_date' => null, 'reasons' => []];
        $layer = &$layers[$key];
        $layer['counts'][$state]++;
        $layer['dates'][$game->game_date] ??= ['complete' => 0, 'partial' => 0, 'missing' => 0, 'unknown' => 0];
        $layer['dates'][$game->game_date][$state]++;
        if ($observed) {
            $layer['latest_date'] = max($layer['latest_date'] ?? '', $game->game_date);
        }
        foreach ($reasons as $reason => $details) {
            $layer['reasons'][$reason] ??= ['games' => 0, 'samples' => []];
            $entry = &$layer['reasons'][$reason];
            $entry['games']++;
            if (collect($entry['samples'])->where('status', $state)->count() < 10) {
                $owners = collect($details)->pluck('source_model_id')->filter()->unique()->values()->all();
                $entry['samples'][] = ['game_id' => (int) $game->nhl_game_id, 'date' => $game->game_date,
                    'status' => $state, 'layer' => $key, 'source_model_ids' => $owners ?: $sourceIds, 'details' => array_slice($details, 0, 6)];
            }
        }
    }

    /** Publish comparable counts and boundaries without mixing layers or treating unknown evidence as absent data. */
    private function layerSummary(array $layer): array
    {
        $counts = $layer['counts'] ?? ['complete' => 0, 'partial' => 0, 'missing' => 0, 'unknown' => 0];
        $dates = $layer['dates'] ?? [];
        ksort($dates);
        $total = array_sum($counts);
        $through = null;
        foreach ($dates as $date => $row) {
            if ($row['partial'] + $row['missing'] + $row['unknown'] > 0) {
                break;
            }
            $through = $date;
        }

        return ['complete_games' => $counts['complete'], 'partial_games' => $counts['partial'], 'missing_games' => $counts['missing'],
            'unknown_games' => $counts['unknown'], 'eligible_games' => $total,
            'complete_pct' => $total === 0 ? null : floor(1000 * $counts['complete'] / $total) / 10,
            'partial_days' => collect($dates)->filter(fn ($row): bool => $row['partial'] > 0)->count(),
            'missing_days' => collect($dates)->filter(fn ($row): bool => $row['missing'] > 0)->count(),
            'unknown_days' => collect($dates)->filter(fn ($row): bool => $row['unknown'] > 0)->count(),
            'incomplete_days' => collect($dates)->filter(fn ($row): bool => $row['partial'] + $row['missing'] > 0)->count(),
            'complete_through' => $through, 'latest_context_date' => $layer['latest_date'] ?? null, 'reasons' => $layer['reasons'] ?? []];
    }

    /** Audit the combined inventory in bounded pages; source roles never partition factual coverage. */
    private function dataHealthPage(NhlModelRun $pilot, array $checkpoint): array
    {
        $sources = $this->sources($pilot);
        $sourceIds = array_map(fn ($source): int => (int) $source->id, $sources);
        $newestFirst = (bool) data_get($pilot->run_config, 'pregame_hygiene.enabled');
        $games = $this->inventoryGames($pilot)
            ->when(isset($checkpoint['scope_game_ids']), fn ($query) => $query->whereIn('nhl_game_id', $checkpoint['scope_game_ids']))
            ->orderBy('game_date', $newestFirst ? 'desc' : 'asc')->orderBy('nhl_game_id')
            ->get(['nhl_game_id', 'game_date', 'season_id', 'start_time_utc', 'home_team_id', 'away_team_id']);
        $goalsAvailable = \Illuminate\Support\Facades\Schema::hasTable('nhl_pregame_workstream_goals');
        $goals = $goalsAvailable ? DB::table('nhl_pregame_workstream_goals')->whereIn('model_run_id', $sourceIds)
            ->orderBy('model_run_id')->orderBy('area')->get(['model_run_id', 'area', 'generation', 'dirty_from']) : collect();
        $latestRuns = NhlPregameContextRun::query()->whereIn('model_run_id', $sourceIds)->selectRaw('model_run_id, MAX(id) AS id')->groupBy('model_run_id')->orderBy('model_run_id')->get();
        $population = sha1($games->toJson().$goals->toJson().($newestFirst ? 'hygiene-live-audit' : $latestRuns->toJson()).NhlPregameHygiene::VERSION);
        if (! isset($checkpoint['aggregate_only']) && ($checkpoint['population'] ?? null) !== $population) {
            $scope = $checkpoint['scope_game_ids'] ?? null;
            $checkpoint = [];
            if ($scope !== null) {
                $checkpoint['scope_game_ids'] = $scope;
            }
        }
        $dates = $checkpoint['dates'] ?? [];
        $totals = $checkpoint['totals'] ?? ['complete' => 0, 'incomplete' => 0, 'unverified' => 0];
        $reasons = $checkpoint['reasons'] ?? [];
        $layers = $checkpoint['layers'] ?? [];
        $hygiene = $checkpoint['hygiene'] ?? [];
        $shapes = [];
        foreach (['team', 'player'] as $entity) {
            foreach ($sources as $source) {
                $shapes[$entity][$source->id] = app(NhlPregameContextBuilder::class)
                    ->storedMetricShape($entity === 'player', $source->train_season_ids ?? []);
            }
        }
        $latestContext = $checkpoint['latest_context'] ?? null;
        $offset = (int) ($checkpoint['offset'] ?? 0);
        $batch = $games->slice($offset, 1);
        $ids = $batch->pluck('nhl_game_id');
        $sourceEvidence = $this->sourceEvidence($batch);
        $sourceFindings = $this->preparedSourceFindings($batch);
        $raw = [];
        foreach (['team', 'player'] as $entity) {
            $raw[$entity] = DB::table('nhl_'.$entity.'_game_pregame_contexts')->whereIn('model_run_id', $sourceIds)
                ->where('context_version', NhlPregameContextBuilder::VERSION)->whereIn('nhl_game_id', $ids)->orderBy('id')
                ->get(['id', 'model_run_id', 'nhl_game_id', 'nhl_team_id', 'opponent_team_id', 'source_cutoff_at', 'run_id', 'game_date', 'venue', ...($entity === 'player' ? ['nhl_player_id', 'team_context_id'] : [])]);
        }
        $teams = $this->withMetricPresence($raw['team'], 'team', $pilot, $sources)->groupBy('nhl_game_id');
        $players = $this->withMetricPresence($raw['player'], 'player', $pilot, $sources)->groupBy('nhl_game_id');
        $summaries = DB::table('nhl_game_summaries as summary')->leftJoin('players as player', 'player.nhl_id', '=', 'summary.nhl_player_id')
            ->whereIn('summary.nhl_game_id', $ids)->where('summary.toi', '>', 0)
            ->get(['summary.nhl_game_id', 'summary.nhl_team_id', 'summary.nhl_player_id', 'player.is_goalie'])->groupBy('nhl_game_id');
        $official = DB::table('nhl_boxscores as summary')->leftJoin('players as player', 'player.nhl_id', '=', 'summary.nhl_player_id')
            ->whereIn('summary.nhl_game_id', $ids)->where('summary.toi_seconds', '>', 0)
            ->get(['summary.nhl_game_id', 'summary.nhl_team_id', 'summary.nhl_player_id', 'player.is_goalie'])->groupBy('nhl_game_id');
        $ownerIds = $raw['team']->pluck('run_id')->merge($raw['player']->pluck('run_id'))->filter()->unique();
        $latestIds = DB::table('nhl_pregame_context_run_games as candidate')->join('nhl_pregame_context_runs as source_run', 'source_run.id', '=', 'candidate.run_id')
            ->whereIn('source_run.model_run_id', $sourceIds)->whereIn('candidate.nhl_game_id', $ids)
            ->selectRaw('MAX(candidate.id)')->groupBy('candidate.nhl_game_id', 'source_run.model_run_id');
        $work = DB::table('nhl_pregame_context_run_games as work')->join('nhl_pregame_context_runs as run', 'run.id', '=', 'work.run_id')
            ->whereIn('run.model_run_id', $sourceIds)->whereIn('work.nhl_game_id', $ids)
            ->where(fn ($query) => $query->whereIn('work.run_id', $ownerIds)->orWhereIn('work.id', $latestIds))
            ->orderBy('work.id')->get(['work.run_id', 'work.nhl_game_id', 'work.state', 'work.readiness', 'work.comparisons_completed_at', 'run.model_run_id'])
            ->groupBy('nhl_game_id');
        $runEvidence = DB::table('nhl_pregame_context_runs')->whereIn('id', $ownerIds)
            ->get(['id', 'options->workstream_pipeline as workstream_pipeline', 'options->source_audit_version as source_audit_version'])->keyBy('id');
        foreach ($batch as $game) {
            $id = (int) $game->nhl_game_id;
            $groups = $teams->get($id, collect())->groupBy(fn ($row): string => $this->cutoffKey($row))
                ->sortByDesc(fn ($rows): int => $rows->where('model_run_id', $pilot->id)->count());
            $group = $groups->first(fn ($rows): bool => $rows->contains('nhl_team_id', $game->home_team_id) && $rows->contains('nhl_team_id', $game->away_team_id)) ?? $groups->first() ?? collect();
            $cutoff = $group->isEmpty() ? null : $this->cutoffKey($group->first());
            $teamRows = $group->whereIn('nhl_team_id', [$game->home_team_id, $game->away_team_id]);
            $hasTeams = $teamRows->contains('nhl_team_id', $game->home_team_id) && $teamRows->contains('nhl_team_id', $game->away_team_id);
            if ($hasTeams) {
                $latestContext = max($latestContext ?? '', $game->game_date);
            }
            $expected = $summaries->get($id, collect())->merge($official->get($id, collect()))
                ->unique(fn ($row): string => $row->nhl_team_id.'|'.$row->nhl_player_id)->values();
            $playerRows = $players->get($id, collect())->filter(fn ($row): bool => $this->cutoffKey($row) === $cutoff);
            $missingPlayers = $expected->isEmpty() || ! $expected->contains('nhl_team_id', $game->home_team_id) || ! $expected->contains('nhl_team_id', $game->away_team_id)
                || $expected->contains(fn ($summary): bool => ! $playerRows->contains(fn ($row): bool => $row->nhl_player_id === $summary->nhl_player_id && $row->nhl_team_id === $summary->nhl_team_id));
            $selected = $teamRows->values()->merge($playerRows->values());
            $missingMetrics = $selected->contains(fn ($row): bool => ! $row->has_metrics);
            $gaps = [];
            $inputReasons = $calculationReasons = [];
            $inputWindows = $inputUnknown = 0;
            $calculationUnknown = false;
            $participantUnknown = $expected->isEmpty();
            if (! $hasTeams) {
                $gaps['team_context'] = [];
            }
            if ($missingPlayers) {
                $gaps['player_context'] = [];
            }
            foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
                $goalies = $expected->filter(fn ($row): bool => $row->nhl_team_id === $teamId && (bool) $row->is_goalie);
                if ($goalies->isEmpty()) {
                    $participantUnknown = true;
                } elseif ($goalies->contains(fn ($goalie): bool => ! $playerRows->contains('nhl_player_id', $goalie->nhl_player_id))) {
                    $gaps['goalie_context'] = [];
                }
            }
            if ($participantUnknown) {
                $hygiene['population_unknown'][$id] = true;
            }
            $participantKeys = $expected->map(fn ($row): string => $row->nhl_team_id.'|'.$row->nhl_player_id)->flip();
            $requiredPlayerRows = $playerRows->filter(fn ($row): bool => $participantKeys->has($row->nhl_team_id.'|'.$row->nhl_player_id));
            foreach ($requiredPlayerRows as $row) {
                $participant = $expected->first(fn ($candidate): bool => $candidate->nhl_player_id === $row->nhl_player_id
                    && $candidate->nhl_team_id === $row->nhl_team_id);
                $row->hygiene_area = $participant?->is_goalie ? 'goalies' : 'players';
                if (! $raw['team']->contains(fn ($team): bool => $team->id === $row->team_context_id
                    && $team->model_run_id === $row->model_run_id && $team->nhl_game_id === $id
                    && $team->nhl_team_id === $row->nhl_team_id && $team->source_cutoff_at === $row->source_cutoff_at)) {
                    $row->hygiene_error = 'Player snapshot has no matching same-source team parent';
                }
            }
            foreach (['team' => $teamRows, 'player' => $requiredPlayerRows] as $entity => $selectedRows) {
                $selectedRows = $selectedRows->values();
                $owner = collect($sources)->first(fn ($source): bool => in_array((string) $game->season_id, $this->sourceSeasons($source), true)) ?? $pilot;
                $required = $entity === 'team' ? collect([(object) ['nhl_team_id' => $game->away_team_id],
                    (object) ['nhl_team_id' => $game->home_team_id]]) : $expected;
                foreach ($required as $participant) {
                    if (! $selectedRows->contains(fn ($row): bool => $row->nhl_team_id === $participant->nhl_team_id
                        && ($entity === 'team' || $row->nhl_player_id === $participant->nhl_player_id))) {
                        $selectedRows->push((object) ['id' => null, 'model_run_id' => $owner->id, 'nhl_game_id' => $id,
                            'nhl_team_id' => $participant->nhl_team_id, 'nhl_player_id' => $participant->nhl_player_id ?? null,
                            'source_cutoff_at' => $cutoff ?? $game->start_time_utc,
                            'hygiene_area' => ($participant->is_goalie ?? false) ? 'goalies' : 'players']);
                    }
                }
                foreach ($selectedRows as $row) {
                    $opponent = (int) $row->nhl_team_id === (int) $game->home_team_id ? $game->away_team_id : $game->home_team_id;
                    if ($row->id !== null && (int) $row->opponent_team_id !== (int) $opponent) {
                        $row->hygiene_error = 'Snapshot opponent does not match this game';
                    }
                    if ($row->source_cutoff_at === null || $game->start_time_utc === null || $row->source_cutoff_at > $game->start_time_utc) {
                        $row->hygiene_error = 'Snapshot cutoff is missing or after the scheduled game start';
                    }
                }
                $availableRows = $raw[$entity]->where('nhl_game_id', $id)
                    ->filter(fn ($row): bool => $this->cutoffKey($row) === $cutoff);
                $coverage = $this->metricCompleteness($entity, $availableRows, $selectedRows, $pilot, $sources, $shapes[$entity], $game, $hygiene);
                if (! empty($coverage['assessment_pending'])) {
                    return ['complete' => false, 'game_pending' => true];
                }
                if ($coverage['missing_rows'] > 0) {
                    $gaps['metric_rows'] = array_merge($gaps['metric_rows'] ?? [], $coverage['layer_issues']['rows'] ?? []);
                    $calculationReasons['metric_rows'] = array_merge($calculationReasons['metric_rows'] ?? [], $coverage['layer_issues']['rows'] ?? []);
                }
                $inputWindows += $coverage['input_windows'];
                $inputUnknown += $coverage['input_unknown'];
                if ($coverage['history_gaps'] > 0) {
                    $inputReasons['history_sources'] = array_merge($inputReasons['history_sources'] ?? [], $coverage['layer_issues']['history'] ?? []);
                }
                if ($coverage['value_gaps'] > 0 || $coverage['history_gaps'] > 0) {
                    $calculationReasons['metric_values'] = array_merge($calculationReasons['metric_values'] ?? [], $coverage['layer_issues']['values'] ?? []);
                }
                if ($coverage['reference_gaps'] > 0) {
                    $calculationReasons['comparisons'] = array_merge($calculationReasons['comparisons'] ?? [], $coverage['layer_issues']['references'] ?? []);
                }
                if ($coverage['reference_unknown'] > 0) {
                    $calculationUnknown = true;
                    $calculationReasons['comparison_evidence'] = array_merge($calculationReasons['comparison_evidence'] ?? [], $coverage['layer_issues']['unknown_references'] ?? []);
                }
            }
            $hasAnySnapshot = $raw['team']->contains('nhl_game_id', $id) || $raw['player']->contains('nhl_game_id', $id);
            $sourceIdsForGame = collect($sources)->filter(fn ($source): bool => in_array((string) $game->season_id, $this->sourceSeasons($source), true))->pluck('id')->take(1)->all();
            $sourceIdsForGame = $sourceIdsForGame ?: ($selected->pluck('model_run_id')->unique()->values()->all() ?: [(int) $pilot->id]);
            $presence = (array) $sourceEvidence->get($id);
            unset($presence['nhl_game_id']);
            $sourceReasons = [];
            $absentSources = array_keys(array_filter($presence, fn ($present): bool => ! $present));
            if ($absentSources !== []) {
                $sourceReasons['source_presence'] = [['missing_sources' => $absentSources]];
            }
            foreach ($sourceFindings[$id] ?? [] as $finding) {
                $sourceReasons[$finding['code']] = [['description' => $finding['detail'], 'evidence' => $finding['evidence'],
                    'repair' => NhlPregameSourceRepairs::definitions()[$finding['code']]['repair'] ?? null]];
            }
            $observedSource = collect($presence)->contains(fn ($present): bool => (bool) $present);
            $sourceState = ! $observedSource ? 'missing' : ($sourceReasons ? 'partial' : 'complete');
            if ($absentSources === [] && $sourceReasons !== []
                && array_diff(array_keys($sourceReasons), ['source_assessment_unknown']) === []) {
                $sourceState = 'unknown';
            }
            $this->recordLayer($layers, 'sources', $game, $sourceState,
                $observedSource, $sourceReasons, $sourceIdsForGame);
            if ($inputUnknown > 0 || $inputWindows === 0 || $participantUnknown || $missingPlayers || ! $hasTeams) {
                $inputReasons['input_evidence'] = [];
            }
            $this->recordLayer($layers, 'inputs', $game, isset($inputReasons['history_sources']) ? 'partial'
                : ($inputReasons ? 'unknown' : 'complete'), $inputWindows > 0, $inputReasons, $sourceIdsForGame);
            if ($missingPlayers || ! $hasTeams) {
                $calculationReasons['calculation_context'] = [];
            }
            $knownCalculationGap = isset($calculationReasons['calculation_context']) || isset($calculationReasons['metric_rows']) || isset($calculationReasons['metric_values']) || isset($calculationReasons['comparisons']);
            $this->recordLayer($layers, 'calculated', $game, ! $hasAnySnapshot ? 'missing' : ($knownCalculationGap ? 'partial'
                : ($calculationUnknown || $participantUnknown ? 'unknown' : 'complete')), $selected->contains(fn ($row): bool => $row->has_metrics), $calculationReasons, $sourceIdsForGame);
            if ($participantUnknown) {
                $gaps['participant_evidence'] = [];
            }
            $storageGaps = array_diff_key($gaps, ['participant_evidence' => true]);
            $dataState = ! $hasAnySnapshot ? 'missing' : ($storageGaps ? 'partial' : ($participantUnknown ? 'unknown' : 'complete'));
            $this->recordLayer($layers, 'stored', $game, $dataState, $hasAnySnapshot, $gaps, $sourceIdsForGame);
            $owners = $selected->pluck('run_id')->merge($selected->pluck('metric_run_id'))->filter()->unique();
            $contributing = $selected->pluck('model_run_id')->merge($selected->pluck('metric_source_id'))->filter()->unique();
            $checks = $work->get($id, collect());
            $blocked = $contributing->contains(fn ($model): bool => $checks->where('model_run_id', $model)->last()?->state === 'blocked');
            $state = 'unverified';
            $failures = [];
            if (! $hasTeams) {
                $failures[] = 'team_context';
            }
            if ($missingPlayers) {
                $failures[] = 'player_context';
            }
            if ($missingMetrics) {
                $failures[] = 'metric_presence';
            }
            if ($blocked) {
                $failures[] = 'source_warning';
            }
            if ($failures !== []) {
                $state = 'incomplete';
            } else {
                // Field-level supplements are usable facts, but do not certify all combined windows.
                $verified = $owners->isNotEmpty() && $selected->pluck('metric_run_id')->filter()->isEmpty();
                foreach ($owners as $owner) {
                    $check = $checks->firstWhere('run_id', $owner);
                    $readiness = json_decode($check?->readiness ?? '{}', true);
                    $options = $runEvidence->get($owner);
                    if (! empty($readiness['incomplete_player_ids']) || ! empty($readiness['source_diagnostics'])) {
                        $state = 'incomplete';
                        $failures[] = 'source_warning';
                        break;
                    }
                    $verified = $verified && $check?->state === 'complete' && $check?->comparisons_completed_at !== null
                        && in_array($options?->workstream_pipeline, [true, 1, '1', 'true'], true)
                        && (int) ($options?->source_audit_version ?? 0) >= NhlPregameSourceRepairs::AUDIT_VERSION;
                }
                $outdated = $goals->contains(fn ($goal): bool => $contributing->contains($goal->model_run_id) && $goal->dirty_from !== null && $game->game_date >= $goal->dirty_from);
                if ($state !== 'incomplete' && $verified && ! $outdated) {
                    $state = 'complete';
                } elseif ($state !== 'incomplete') {
                    $failures[] = $outdated ? 'source_outdated' : 'verification';
                }
            }
            foreach (array_unique($failures) as $reason) {
                $reasons[$reason] ??= ['games' => 0, 'samples' => []];
                $reasons[$reason]['games']++;
                if (count($reasons[$reason]['samples']) < 10) {
                    $repairSources = $contributing->isEmpty() ? collect($sources)->filter(fn ($source): bool =>
                        in_array((string) $game->season_id, $this->sourceSeasons($source), true))->pluck('id') : $contributing;
                    $reasons[$reason]['samples'][] = ['game_id' => $id, 'date' => $game->game_date, 'source_model_ids' => $repairSources->values()->all()];
                }
            }
            $totals[$state]++;
            $dates[$game->game_date] ??= ['complete' => 0, 'incomplete' => 0, 'unverified' => 0];
            $dates[$game->game_date][$state]++;
        }
        $nextOffset = min($games->count(), $offset + 1);
        if ($nextOffset < $games->count()) {
            $partial = app(NhlPregameHygiene::class)->summarize($hygiene);
            return ['complete' => false, 'hygiene' => [...$partial, 'complete_pct' => null, 'confirmed_pct' => null, 'error_pct' => null,
                'assessed_games' => $nextOffset, 'eligible_games' => $games->count(), 'assessment_complete' => false,
                'checked_at' => now()->toIso8601String()], 'checkpoint' => ['population' => $population, 'offset' => $nextOffset,
                'dates' => $dates, 'totals' => $totals, 'reasons' => $reasons, 'latest_context' => $latestContext,
                'layers' => $layers, 'hygiene' => $hygiene]];
        }
        ksort($dates);
        $through = null;
        foreach ($dates as $date => $counts) {
            if ($counts['incomplete'] > 0 || $counts['unverified'] > 0) {
                break;
            }
            $through = $date;
        }
        $layerSummaries = [];
        foreach (['sources', 'inputs', 'calculated', 'stored'] as $layer) {
            $layerSummaries[$layer] = $this->layerSummary($layers[$layer] ?? []);
        }
        return ['complete' => true, 'contribution' => ['hygiene' => $hygiene, 'dates' => $dates, 'totals' => $totals,
            'reasons' => $reasons, 'latest_context' => $latestContext, 'layers' => $layers],
            'health' => ['scope' => 'Shared Pregame facts · completed regular-season games',
            'completeness' => $layerSummaries['stored'], 'layers' => $layerSummaries,
            'hygiene' => [...app(NhlPregameHygiene::class)->summarize($hygiene), 'assessed_games' => $games->count(),
                'eligible_games' => $games->count(), 'assessment_complete' => true, 'checked_at' => now()->toIso8601String()],
            'eligible_games' => $games->count(), 'complete_games' => $totals['complete'], 'incomplete_games' => $totals['incomplete'], 'unverified_games' => $totals['unverified'],
            'fully_complete_pct' => $games->isEmpty() || $totals['unverified'] > 0 ? null : round(100 * $totals['complete'] / $games->count(), 1),
            'confirmed_complete_pct' => $games->isEmpty() ? null : round(100 * $totals['complete'] / $games->count(), 1),
            'complete_through' => $through, 'latest_context_date' => $latestContext, 'latest_results_included' => null,
            'results_evidence' => 'Source snapshots do not store an explicit results-through boundary.',
            'incomplete_days' => collect($dates)->filter(fn ($counts): bool => $counts['incomplete'] > 0)->count(),
            'unverified_days' => collect($dates)->filter(fn ($counts): bool => $counts['unverified'] > 0 && $counts['incomplete'] === 0)->count(),
            'total_days' => count($dates), 'reasons' => $reasons, 'checked_at' => now()->toIso8601String()]];
    }

    /** Admit a targeted repair only for a game/source in the displayed saved layer findings. */
    public function completenessRepairSource(int $gameId, int $sourceId, string $checkedAt, string $layer = 'stored'): NhlModelRun
    {
        $payload = $this->payload();
        abort_unless(($payload['counts_checked_at'] ?? null) === $checkedAt, 409, 'The health assessment changed. Refresh the findings before rebuilding.');
        abort_unless(in_array($layer, ['sources', 'inputs', 'calculated', 'stored'], true), 422, 'Choose a valid health layer.');
        $reasons = data_get($payload, 'data_health.layers.'.$layer.'.reasons', $layer === 'stored' ? data_get($payload, 'data_health.completeness.reasons', []) : []);
        $samples = collect($reasons)->flatMap(fn ($reason) => $reason['samples']);
        abort_unless($samples->contains(fn ($sample): bool => (int) $sample['game_id'] === $gameId
            && in_array($sourceId, $sample['source_model_ids'], true)), 422, 'Choose an affected game and source from the displayed completeness findings.');
        $pilot = $this->pilot();
        abort_unless($pilot !== null && in_array($sourceId, $this->sourceIds($pilot), true), 409, 'The Pregame sources changed. Refresh the findings.');

        return NhlModelRun::findOrFail($sourceId);
    }

    /** Explicitly repair one displayed source game through the existing single-game discovery and Full import pipeline. */
    public function queueSourceRepair(int $gameId, int $sourceId, ?int $userId, ?array $finding = null): \App\Models\NhlGameImportRun
    {
        return $this->healthCache()->lock('pregame-health-source-repair:'.$gameId, 30)->block(1, function () use ($gameId, $sourceId, $userId, $finding) {
            $active = \App\Models\NhlGameImportRun::query()->where('payload->pregame_repair_game_id', $gameId)
                ->where(fn ($query) => $query->whereIn('status', ['queued', 'running', 'paused', 'pausing', 'cancelling'])
                    ->orWhereIn('payload->game_repair->status', ['queued', 'checking'])
                    ->orWhere(fn ($waiting) => $waiting->where('status', 'completed')->where('payload->auto_process', true)
                        ->whereNull('payload->processing_started_at')->whereExists(fn ($stages) => $stages->selectRaw('1')
                            ->from('nhl_import_progress')->whereColumn('nhl_import_progress.run_id', 'nhl_game_import_runs.id')
                            ->where('status', 'scheduled'))))->latest('id')->first();
            if ($active !== null) {
                if ($finding !== null) {
                    app(NhlPregameSourceRepairs::class)->attachFinding($active->id, $finding);
                }
                return $active;
            }
            $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(['game_date']);
            $run = DB::transaction(function () use ($game, $gameId, $sourceId, $userId, $finding) {
                $run = \App\Models\NhlGameImportRun::create(['action' => 'discover', 'mode' => 'date', 'status' => 'queued',
                    'start_date' => $game->game_date, 'end_date' => $game->game_date, 'date_count' => 1, 'queued_jobs' => 1,
                    'created_by' => $userId, 'payload' => ['auto_process' => true, 'pregame_repair_game_id' => $gameId,
                        'pregame_health_source_model_id' => $sourceId]]);
                if ($finding !== null) {
                    app(NhlPregameSourceRepairs::class)->attachFinding($run->id, $finding);
                }
                DB::afterCommit(fn () => \App\Jobs\NhlDiscoveryJob::dispatch($game->game_date, $game->game_date, $run->id));

                return $run;
            });

            return $run;
        });
    }

    /** Read a bounded per-game fact union, retaining source parents and explicit window definitions. */
    public function inspect(int $gameId, string $entity, ?string $metric = null): array
    {
        $pilot = $this->pilot();
        abort_if($pilot === null, 409, 'Sep2026 base source is unavailable.');
        $sources = $this->sources($pilot);
        $player = $entity === 'player';
        $table = $player ? 'nhl_player_game_pregame_contexts' : 'nhl_team_game_pregame_contexts';
        $foreign = $player ? 'player_context_id' : 'team_context_id';
        $contexts = DB::table($table)->whereIn('model_run_id', $this->sourceIds($pilot))->where('nhl_game_id', $gameId)
            ->where('context_version', NhlPregameContextBuilder::VERSION)->orderBy('id')
            ->get(['id', 'model_run_id', 'nhl_team_id', ...($player ? ['nhl_player_id'] : []), 'source_cutoff_at']);
        $definitions = [];
        $case = 'CASE context.model_run_id';
        $bindings = [];
        foreach ($sources as $source) {
            $seasons = collect($source->train_season_ids ?? [])->map('strval')->unique()->sort()->values()->all();
            $signature = sha1(json_encode($seasons, JSON_THROW_ON_ERROR));
            $definitions[$signature] = $seasons;
            $case .= ' WHEN ? THEN ?';
            $bindings[] = (int) $source->id;
            $bindings[] = $signature;
        }
        $case .= " ELSE 'unknown' END";
        $base = DB::table($player ? 'nhl_player_game_pregame_context_metrics as metric' : 'nhl_team_game_pregame_context_metrics as metric')
            ->join($table.' as context', 'context.id', '=', 'metric.'.$foreign)->whereIn('context.id', $contexts->pluck('id'))
            ->when($metric !== null, fn ($query) => $query->where('metric.metric_key', $metric))
            ->select(['metric.*', 'context.model_run_id as source_model_id', 'context.nhl_game_id', 'context.nhl_team_id',
                'context.source_cutoff_at', ...($player ? ['context.nhl_player_id'] : [])])
            ->selectRaw("CASE WHEN metric.window_key IN ('train','venue_train','opponent_train') THEN ".$case." ELSE 'rolling' END AS window_definition_key", $bindings)
            ->selectRaw('CASE WHEN context.model_run_id = ? THEN 0 ELSE 1 END AS source_priority', [$pilot->id])
            ->selectRaw("COALESCE(CAST(context.source_cutoff_at AS TEXT), 'unknown-' || CAST(context.model_run_id AS TEXT)) AS cutoff_identity");
        $partition = 'nhl_game_id, nhl_team_id, '.($player ? 'nhl_player_id, ' : '').'cutoff_identity, metric_key, window_key, strength, measure_key, window_definition_key';
        $ranked = DB::query()->fromSub($base, 'facts')->select('facts.*')->selectRaw('ROW_NUMBER() OVER (PARTITION BY '.$partition
            .' ORDER BY CASE WHEN value IS NULL THEN 1 ELSE 0 END, source_priority, id) AS source_preference');
        $metrics = DB::query()->fromSub($ranked, 'selected')->where('source_preference', 1)->orderBy($foreign)
            ->orderBy('metric_key')->orderBy('window_key')->orderBy('strength')->orderBy('measure_key')->limit(201)->get();
        foreach ($metrics as $metric) {
            $metric->window_season_ids = $definitions[$metric->window_definition_key] ?? null;
        }
        return ['source_model_id' => (int) $pilot->id, 'source_models' => array_map(fn ($source): array => ['id' => (int) $source->id, 'name' => $source->name], $sources),
            'contexts' => $contexts, 'metrics' => $metrics->take(200)->values(), 'truncated' => $metrics->count() > 200,
            'entity' => $entity, 'game_id' => $gameId];
    }

    /** Read a validated focused game's saved cause and upstream checks without auditing or dispatching work. */
    public function prerequisiteEvidence(string $season, int $gameId): array
    {
        $pilot = $this->pilot();
        $run = $pilot === null ? null : NhlPregameContextRun::latestForModel((int) $pilot->id);
        $work = $run === null ? null : DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->where('nhl_game_id', $gameId)->first(['last_error', 'readiness->source_recovery->original_error as prior_error']);
        $one = app(NhlTierOneHealth::class);
        $two = app(NhlTierTwoFactHealth::class);
        $sources = $one->cache()->get($one->key($season, 2), [])['rows'][$gameId]['sources'] ?? [];
        $facts = $two->cache()->get($two->key($season, 2), [])['rows'][$gameId] ?? [];
        $changed = $one->cache()->get('pregame-dependency-change:'.$gameId);
        $checks = [];
        foreach ([1 => NhlTierOneHealth::SOURCES, 2 => NhlTierTwoFactHealth::TYPES] as $tier => $datasets) {
            foreach ($datasets as $dataset) {
                $finding = ($tier === 1 ? $sources : $facts)[$dataset] ?? null;
                $checks[] = ['tier' => $tier, 'dataset' => $dataset, 'game_id' => $gameId,
                    'coverage' => $finding['coverage'] ?? null, 'quality' => $finding['quality'] ?? null,
                    'checked_at' => $finding['checked_at'] ?? null,
                    'verified' => app(NhlPregameDependencies::class)->verified($finding, $changed),
                    'stale' => $changed !== null && (empty($finding['checked_at']) || strtotime($finding['checked_at']) <= strtotime($changed)),
                    'issues' => array_slice($finding['issues'] ?? [], 0, 5)];
            }
        }

        return ['game_id' => $gameId, 'run_id' => $run?->id, 'original_error' => $work->last_error ?? $work->prior_error ?? null,
            'checks' => $checks, 'evidence_token' => hash('sha256', json_encode([$pilot?->id, $run?->id, $gameId, $changed, $checks], JSON_THROW_ON_ERROR)),
            'pregame' => $pilot === null ? null : app(NhlPregameWorkstreams::class)->gameRepairProgress($pilot, $gameId)];
    }
}
