<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Retain exact historical dependencies and feed bounded upstream checks from hygiene. */
class NhlPregameDependencies
{
    private const TABLE = 'nhl_pregame_dependency_manifests';

    private array $evidence = [];

    private array $changes = [];

    private array $proofs = [];

    private array $references = [];

    private ?string $referenceParent = null;

    private ?bool $schemaAvailable = null;

    private array $monitorTables = [];

    private array $monitors = [];

    private array $demands = [];

    private array $repairStates = [];

    /** Allow rolling-deployment reads before the operator applies the migration. */
    public function available(): bool
    {
        return $this->schemaAvailable ??= Schema::hasTable(self::TABLE);
    }

    /** Compact each window to positions in one distinct source-game dictionary. */
    public function pack(array $windows): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_values($windows))));
        sort($ids, SORT_NUMERIC);
        $positions = array_flip($ids);

        return ['source_game_ids' => $ids, 'windows' => array_map(
            fn (array $games): array => array_values(array_map(fn ($id): int => $positions[$id], array_unique($games))), $windows)];
    }

    /** Select only dependencies actually read by a metric, never unrelated arena checks. */
    public function requirements(string $entity, string $strength, string $metric, string $window): array
    {
        if ($window === 'pregame') {
            return [1 => str_contains($metric, 'travel_') || $metric === 'days_on_road' ? ['schedule', 'arenas'] : ['schedule']];
        }
        if ($entity === 'team') {
            return [1 => ['schedule', 'boxscore'], 2 => in_array($metric,
                ['sat_for', 'sat_against', 'sat_for_per_game', 'sat_against_per_game', 'corsi_pct', 'sog_per_sat_pct'], true) ? ['shot_facts'] : []];
        }

        return $strength === 'ALL' ? [1 => ['schedule', 'boxscore', 'pbp', 'players'], 2 => ['game_summaries']]
            : [1 => ['schedule', 'boxscore', 'pbp', 'shifts', 'players'], 2 => ['shot_facts', 'game_summaries', 'on_ice']];
    }

    /** Bind proof to source ownership, statistical cutoff and the exact context calculation. */
    public function signature(object $parent): string
    {
        $cutoff = isset($parent->source_cutoff_at)
            ? \Carbon\CarbonImmutable::parse($parent->source_cutoff_at)->utc()->format('Y-m-d H:i:s') : null;

        return hash('sha256', json_encode([(int) ($parent->run_id ?? 0), $cutoff, (int) ($parent->nhl_game_id ?? 0),
            (int) ($parent->nhl_team_id ?? 0), (int) ($parent->nhl_player_id ?? 0),
            $parent->context_version ?? NhlPregameContextBuilder::VERSION], JSON_THROW_ON_ERROR));
    }

    /** Train definitions are explicit and order-independent, never replaced by the current production model. */
    private function definition(object $parent, array $training): string
    {
        $training = array_values(array_unique(array_map('strval', $training)));
        sort($training);

        return hash('sha256', json_encode([$training, (int) ($parent->opponent_team_id ?? 0),
            $parent->venue ?? null, NhlPregameContextBuilder::VERSION], JSON_THROW_ON_ERROR));
    }

    /** Upsert grouped metadata after a canonical calculation or a metadata-only reconstruction. */
    public function store(object $parent, string $entity, array $training, array $windows, bool $calculated, ?string $startedAt = null, ?array $calculatedWindows = null): void
    {
        if (! $this->available()) {
            return;
        }
        $id = (int) ($entity === 'player' ? $parent->nhl_player_id : $parent->nhl_team_id);
        $definition = $this->definition($parent, $training);
        $key = hash('sha256', implode('|', [$parent->model_run_id, $parent->nhl_game_id, $entity, $id]));
        $calculatedTimes = $calculated ? array_fill_keys($calculatedWindows ?? array_keys($windows), $startedAt ?? now()->toIso8601String()) : [];
        // Area tasks deliberately preserve other fields; retain their proof with their own calculation time.
        if ($calculatedWindows !== null) {
            $prior = DB::table(self::TABLE)->where('manifest_key', $key)->first();
            if ($prior !== null && $prior->definition_hash === $definition && $prior->source_cutoff_at === (string) $parent->source_cutoff_at) {
                $oldIds = json_decode($prior->source_game_ids, true, flags: JSON_THROW_ON_ERROR);
                $oldWindows = json_decode($prior->windows, true, flags: JSON_THROW_ON_ERROR);
                $oldTimes = json_decode($prior->calculated_windows, true, flags: JSON_THROW_ON_ERROR);
                foreach ($oldWindows as $window => $positions) {
                    if (! in_array($window, $calculatedWindows, true)) {
                        $windows[$window] = array_map(fn ($position): int => $oldIds[$position], $positions);
                        if (isset($oldTimes[$window])) {
                            $calculatedTimes[$window] = $oldTimes[$window];
                        }
                    }
                }
            }
        }
        $packed = $this->pack($windows);
        $row = ['manifest_key' => $key, 'model_run_id' => $parent->model_run_id, 'run_id' => $parent->run_id ?? null,
            'entity_type' => $entity, 'entity_id' => $id, 'nhl_game_id' => $parent->nhl_game_id,
            'game_date' => $parent->game_date, 'source_cutoff_at' => $parent->source_cutoff_at,
            'definition_hash' => $definition, 'context_signature' => $this->signature($parent),
            'source_game_ids' => json_encode($packed['source_game_ids'], JSON_THROW_ON_ERROR),
            'windows' => json_encode($packed['windows'], JSON_THROW_ON_ERROR),
            'calculated_windows' => json_encode($calculatedTimes, JSON_THROW_ON_ERROR),
            'calculated_at' => $calculated ? ($startedAt ?? now()->toIso8601String()) : null,
            'is_stale' => count($calculatedTimes) < count($windows), 'created_at' => now(), 'updated_at' => now()];
        DB::table(self::TABLE)->upsert([$row], ['manifest_key'], array_diff(array_keys($row), ['manifest_key', 'created_at']));
    }

    /** Load/backfill just one parent's source identities inside a bounded background audit page. */
    public function manifest(object $parent, string $entity, array $training): ?object
    {
        if (! $this->available() || empty($parent->id)) {
            return null;
        }
        $key = hash('sha256', implode('|', [$parent->model_run_id, $parent->nhl_game_id, $entity,
            $entity === 'player' ? $parent->nhl_player_id : $parent->nhl_team_id]));
        $row = DB::table(self::TABLE)->where('manifest_key', $key)->first();
        if ($row === null || $row->context_signature !== $this->signature($parent) || $row->definition_hash !== $this->definition($parent, $training)) {
            return DB::transaction(function () use ($parent, $entity, $training, $key): ?object {
                // Match the builder's lock order: context first, then its compact lineage.
                $current = DB::table('nhl_'.$entity.'_game_pregame_contexts')->where('id', $parent->id)->lockForUpdate()->first();
                if ($current === null || $this->signature($current) !== $this->signature($parent)) {
                    return null;
                }
                $latest = DB::table(self::TABLE)->where('manifest_key', $key)->first();
                if ($latest !== null && $latest->context_signature === $this->signature($current)
                    && $latest->definition_hash === $this->definition($current, $training)) {
                    return $latest;
                }
                $windows = app(NhlPregameContextBuilder::class)->dependencyWindows($current, $entity, $training);
                $this->store($current, $entity, $training, $windows, false);

                return DB::table(self::TABLE)->where('manifest_key', $key)->first();
            }, 3);
        }

        return $row;
    }

    /**
     * Check published upstream evidence; unknown proof never becomes a pass.
     *
     * @param bool $requestRepairs False for optional background observations that must not enqueue source demands.
     * @param bool $anticipatedParticipant Only trusted canonical admission may supply validated future schedule/participant evidence.
     */
    public function proof(?object $manifest, string $entity, string $window, string $strength, string $metric, object $target, bool $requestRepairs = true, bool $anticipatedParticipant = false): array
    {
        if ($manifest === null) {
            return ['state' => 'unknown', 'reason' => 'Dependency evidence is not recorded', 'sources' => []];
        }
        $windows = json_decode($manifest->windows, true, flags: JSON_THROW_ON_ERROR);
        $ids = json_decode($manifest->source_game_ids, true, flags: JSON_THROW_ON_ERROR);
        if (! array_key_exists($window, $windows)) {
            return ['state' => 'unknown', 'reason' => 'This window has no matching dependency evidence', 'sources' => []];
        }
        $needed = array_map(fn ($position): int => $ids[$position], $windows[$window]);
        // The target's verified participant/schedule evidence is needed even for an empty history.
        $needed[] = (int) $target->nhl_game_id;
        $uncached = array_diff(array_unique($needed), array_keys($this->changes));
        if ($uncached !== []) {
            $keys = array_map(fn ($id): string => 'pregame-dependency-change:'.$id, array_values($uncached));
            $changes = app(NhlTierOneHealth::class)->cache()->many($keys);
            foreach ($uncached as $id) {
                $this->changes[$id] = $changes['pregame-dependency-change:'.$id] ?? null;
            }
        }
        $requirements = $this->requirements($entity, $strength, $metric, $window);
        $memo = (int) $requestRepairs.':'.(int) $anticipatedParticipant.'|'.$manifest->id.'|'.$target->nhl_game_id.'|'.$window.'|'.$strength.'|'.json_encode($requirements);
        if (isset($this->proofs[$memo])) {
            return $this->proofs[$memo];
        }
        $repairKeys = [];
        foreach (array_unique($needed) as $gameId) {
            foreach ($requirements as $tier => $datasets) {
                foreach ($datasets as $dataset) {
                    $key = $tier === 1 ? 'nhl-tier-one-repair:'.$gameId
                        : 'nhl-tier-two-repair:'.$gameId.':'.($dataset === 'shot_facts' ? 'shots' : 'on-ice');
                    if (! array_key_exists($key, $this->repairStates)) {
                        $repairKeys[$key] = true;
                    }
                }
            }
        }
        foreach (array_chunk(array_keys($repairKeys), 500) as $keys) {
            $states = app(NhlTierOneHealth::class)->cache()->many($keys);
            foreach ($keys as $key) {
                $this->repairStates[$key] = $states[$key] ?? [];
            }
        }
        $calculatedAt = json_decode($manifest->calculated_windows, true, flags: JSON_THROW_ON_ERROR)[$window] ?? null;
        $blocked = [];
        $stale = false;
        foreach (array_unique($needed) as $gameId) {
            foreach ($requirements as $tier => $datasets) {
                foreach ($datasets as $dataset) {
                    // Target-game outcomes are never dependencies of its pregame values.
                    if ($gameId === (int) $target->nhl_game_id && ($anticipatedParticipant
                        || ($dataset !== 'schedule' && $dataset !== 'boxscore'))) {
                        continue;
                    }
                    $finding = $this->finding($gameId, $tier, $dataset);
                    $changed = $this->changedAt($gameId);
                    if ($gameId !== (int) $target->nhl_game_id && $calculatedAt !== null
                        && $changed !== null && strtotime($changed) >= strtotime($calculatedAt)) {
                        $stale = true;
                    }
                    if ($this->verified($finding, $changed)) {
                        continue;
                    }
                    $request = $requestRepairs ? $this->request($tier, $dataset, $gameId, $target, $window, $strength, (int) $manifest->id)
                        : 'unconfirmed';
                    $blocked[] = ['tier' => $tier, 'dataset' => $dataset, 'game_id' => $gameId,
                        'state' => $request, 'quality' => $finding['quality'] ?? 'unchecked'];
                }
            }
        }
        $pending = $calculatedAt === null || $stale;

        return $this->proofs[$memo] = ['state' => $blocked !== [] ? 'blocked' : ($pending ? 'recalculate' : 'pass'),
            'reason' => $blocked !== [] ? 'Required Tier 1/2 evidence is not verified'
                : ($pending ? 'Dependencies verified; calculation needs matching evidence' : 'Dependencies verified'),
            'sources' => array_slice($blocked, 0, 3)];
    }

    /** Compare source-generation boundaries, treating same-second races conservatively. */
    public function verified(?array $finding, ?string $changedAt): bool
    {
        return ($finding['coverage'] ?? null) === 'complete' && ($finding['quality'] ?? null) === 'pass'
            && ($changedAt === null || isset($finding['checked_at']) && strtotime($finding['checked_at']) > strtotime($changedAt));
    }

    /** Retain one union of source-game identities per league population, not one row per peer metric. */
    public function population(object $run, object $game, string $entity, array $windows, array $entityIds, string $startedAt): void
    {
        if (! $this->available()) {
            return;
        }
        $key = hash('sha256', implode('|', ['league', $run->id, $game->start_time_utc, $entity]));
        // League jobs already own a population checkpoint; this lock also protects overlapping retries.
        app(NhlTierOneHealth::class)->cache()->lock('pregame-dependency-population:'.$key, 30)->block(5,
            function () use ($key, $run, $game, $entity, $windows, $entityIds, $startedAt): void {
                $prior = DB::table(self::TABLE)->where('manifest_key', $key)->first();
                if ($prior !== null) {
                    $ids = json_decode($prior->source_game_ids, true, flags: JSON_THROW_ON_ERROR);
                    foreach (json_decode($prior->windows, true, flags: JSON_THROW_ON_ERROR) as $window => $positions) {
                        $windows[$window] = array_values(array_unique([...(array) ($windows[$window] ?? []),
                            ...array_map(fn ($position): int => $ids[$position], $positions)]));
                    }
                    $entityIds = array_values(array_unique([...$entityIds, ...json_decode($prior->entity_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR)]));
                    if (strtotime($prior->calculated_at) < strtotime($startedAt)) {
                        $startedAt = $prior->calculated_at;
                    }
                }
                $packed = $this->pack($windows);
                $row = ['manifest_key' => $key, 'model_run_id' => $run->model_run_id, 'run_id' => $run->id,
                    'entity_type' => 'league_'.$entity, 'entity_id' => 0, 'nhl_game_id' => $game->nhl_game_id,
                    'game_date' => $game->game_date, 'source_cutoff_at' => $game->start_time_utc,
                    'definition_hash' => hash('sha256', json_encode(data_get($run->options, 'train_season_ids', []), JSON_THROW_ON_ERROR)),
                    'context_signature' => $key, 'source_game_ids' => json_encode($packed['source_game_ids'], JSON_THROW_ON_ERROR),
                    'windows' => json_encode($packed['windows'], JSON_THROW_ON_ERROR),
                    'calculated_windows' => json_encode(array_fill_keys(array_keys($windows), $startedAt), JSON_THROW_ON_ERROR),
                    'entity_ids' => json_encode(array_values($entityIds), JSON_THROW_ON_ERROR),
                    'calculated_at' => $startedAt, 'is_stale' => $prior?->is_stale ?? false,
                    'created_at' => now(), 'updated_at' => now()];
                DB::table(self::TABLE)->upsert([$row], ['manifest_key'], array_diff(array_keys($row), ['manifest_key', 'created_at']));
            });
    }

    /** Carry lineage with explicitly reused unchanged peer values; missing older lineage stays unknown. */
    public function inheritPopulation(object $run, object $previous, object $game, string $entity, array $entityIds): void
    {
        if (! $this->available() || $entityIds === []) {
            return;
        }
        $key = hash('sha256', implode('|', ['league', $run->id, $previous->start_time_utc, $entity]));
        $source = DB::table(self::TABLE)->where('manifest_key', $key)->first();
        if ($source === null) {
            return;
        }
        $known = json_decode($source->entity_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $entityIds = array_values(array_intersect($entityIds, $known));
        if ($entityIds === []) {
            return;
        }
        $ids = json_decode($source->source_game_ids, true, flags: JSON_THROW_ON_ERROR);
        $windows = array_map(fn ($positions): array => array_map(fn ($position): int => $ids[$position], $positions),
            json_decode($source->windows, true, flags: JSON_THROW_ON_ERROR));
        // Retain the older calculation boundary, never relabel reused values as newly calculated.
        $this->population($run, $game, $entity, $windows, $entityIds, $source->calculated_at);
    }

    /** Verify the actual saved reference's peer lineage; a target player's good history cannot certify the league. */
    public function referenceProof(object $parent, string $entity, string $window, string $strength, string $metric, object $game): array
    {
        $unknown = ['state' => 'unknown', 'reason' => 'League peer dependency evidence is not recorded', 'sources' => []];
        if (! $this->available() || empty($parent->id) || $window === 'pregame') {
            return $unknown;
        }
        $key = $entity.'|'.$parent->id;
        if ($this->referenceParent !== $key) {
            $this->referenceParent = $key;
            $this->references = [];
            $foreign = $entity === 'player' ? 'player_context_id' : 'team_context_id';
            $rows = DB::table('nhl_'.$entity.'_game_pregame_context_metrics as metric')
                ->join('nhl_pregame_context_league_averages as reference', 'reference.id', '=', 'metric.league_average_id')
                ->where('metric.'.$foreign, $parent->id)->where('metric.measure_key', 'value')
                ->select(['metric.metric_key', 'metric.window_key', 'metric.strength', 'reference.id', 'reference.run_id', 'reference.source_cutoff_at', 'reference.rank_population'])->get();
            foreach ($rows->groupBy(fn ($row): string => $row->run_id.'|'.$row->source_cutoff_at) as $population) {
                $first = $population->first();
                $populationKey = hash('sha256', implode('|', ['league', $first->run_id, $first->source_cutoff_at, $entity]));
                $manifest = DB::table(self::TABLE)->where('manifest_key', $populationKey)->first();
                if ($manifest === null) {
                    continue;
                }
                $known = json_decode($manifest->entity_ids ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $placeholders = implode(',', array_fill(0, count($known), '?')) ?: 'NULL';
                $counts = DB::table('nhl_pregame_context_league_peers')->whereIn('league_average_id', $population->pluck('id'))
                    ->select('league_average_id')->selectRaw('COUNT(*) AS total, SUM(CASE WHEN entity_id IN ('.$placeholders.') THEN 1 ELSE 0 END) AS known', $known)
                    ->groupBy('league_average_id')->get()->keyBy('league_average_id');
                foreach ($population as $row) {
                    $count = $counts->get($row->id);
                    $this->references[$row->window_key.'|'.$row->strength.'|'.$row->metric_key] = $count === null
                        || (int) $count->total !== (int) $row->rank_population || (int) $count->known !== (int) $count->total
                        ? $unknown : $this->proof($manifest, $entity, $row->window_key, $row->strength, $row->metric_key, $game);
                }
            }
        }

        return $this->references[$window.'|'.$strength.'|'.$metric] ?? $unknown;
    }

    /** Read source evidence once per season per background page. */
    private function finding(int $gameId, int $tier, string $dataset): ?array
    {
        $season = substr((string) $gameId, 0, 4).((int) substr((string) $gameId, 0, 4) + 1);
        $key = $tier.':'.$season;
        $service = $tier === 1 ? app(NhlTierOneHealth::class) : app(NhlTierTwoFactHealth::class);
        $this->evidence[$key] ??= $service->cache()->get($service->key($season, 2), []);

        return $tier === 1 ? ($this->evidence[$key]['rows'][$gameId]['sources'][$dataset] ?? null)
            : ($this->evidence[$key]['rows'][$gameId][$dataset] ?? null);
    }

    /** Prioritize exact verified-source waits of an active urgent build on existing enabled monitors. */
    public function requestPreparedSources(int $buildId, ?int $targetGameId = null): void
    {
        if (! app(NhlPreparedPredictionStorage::class)->available()) {
            return;
        }
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($buildId);
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if ($build === null || $build->stale || ! ($metadata['urgent'] ?? false)
            || ! in_array($build->kind, ['reference', 'pregame'], true)
            || ! in_array($build->status, ['queued', 'running', 'waiting'], true)) {
            return;
        }
        $model = \App\Models\NhlModelRun::find($build->model_run_id);
        if ($model === null || $model->status !== 'complete' || $model->train_season_ids === [] || $model->train_season_ids === null
            || app(NhlPreparedPredictionInputs::class)->definition($model) !== $build->definition_hash) {
            return;
        }
        $targetGameId ??= $build->nhl_game_id ?? DB::table(NhlPreparedPredictionStorage::BUILDS)
            ->where('reference_id', $buildId)->where('kind', 'pregame')->where('stale', false)
            ->where('metadata->urgent', true)->whereIn('status', ['queued', 'running', 'waiting'])
            ->orderByDesc('id')->value('nhl_game_id');
        $target = $targetGameId === null ? null : DB::table('nhl_games')->where('nhl_game_id', $targetGameId)->first();
        if ($target === null || max($model->train_season_ids) >= $target->season_id) {
            return;
        }
        $ownsTarget = $build->kind === 'pregame' ? (int) $build->nhl_game_id === (int) $target->nhl_game_id
            : DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $buildId)
                ->where('model_run_id', $build->model_run_id)->where('kind', 'pregame')->where('stale', false)
                ->where('nhl_game_id', $target->nhl_game_id)->where('metadata->urgent', true)
                ->whereIn('status', ['queued', 'running', 'waiting'])->exists();
        if (! $ownsTarget) {
            return;
        }
        $ids = array_values(array_unique(array_map('intval', $metadata['waiting_source_game_ids'] ?? [])));
        if ($ids === []) {
            return;
        }
        sort($ids, SORT_NUMERIC);
        // Rotate bounded requests: a persistent first-page failure cannot hide later source games.
        $cache = app(NhlTierOneHealth::class)->cache();
        $key = 'pregame-prepared-demand-turn:'.$buildId;
        $cache->add($key, 0, now()->addDays(7));
        $offset = (((int) $cache->increment($key) - 1) * 10) % count($ids);
        $ids = array_slice([...array_slice($ids, $offset), ...array_slice($ids, 0, $offset)], 0, 10);
        $sources = DB::table('nhl_games as game')->join(NhlPreparedPredictionStorage::SOURCES.' as source',
            'source.nhl_game_id', '=', 'game.nhl_game_id')->whereIn('game.nhl_game_id', $ids)
            ->whereNotNull('source.pending_token')->where('game.game_type', 2)->whereIn('game.game_state', ['OFF', 'FINAL'])
            ->where('game.start_time_utc', '<', $build->source_cutoff_at)
            ->whereBetween('game.season_id', [min($model->train_season_ids), $build->season_id])
            ->get(['game.nhl_game_id', 'source.changed_at']);
        $datasets = [1 => NhlTierOneHealth::SOURCES, 2 => NhlTierTwoFactHealth::TYPES];
        $needed = [1 => [], 2 => []];
        foreach ($sources as $source) {
            foreach ($datasets as $tier => $types) {
                foreach ($types as $type) {
                    $finding = $this->finding((int) $source->nhl_game_id, $tier, $type);
                    if (! $this->verified($finding, $source->changed_at)) {
                        $this->request($tier, $type, (int) $source->nhl_game_id, $target, 'prepared', 'ALL', $buildId);
                        $needed[$tier][$type] = true;
                    }
                }
            }
        }
        $this->flushRequests();
        DB::afterCommit(function () use ($needed): void {
            foreach ([1 => NhlTierOneMonitoring::class, 2 => NhlTierTwoFactHealth::class] as $tier => $service) {
                if ($needed[$tier] !== []) {
                    try {
                        app($service)->dispatchDue(array_keys($needed[$tier]));
                    } catch (\Throwable $error) {
                        // Durable priority survives a missed queue notification; the existing scheduler retries.
                        report($error);
                    }
                }
            }
        });
    }

    /** One coalesced demand per source game; existing controls and repair admission still own execution. */
    private function request(int $tier, string $dataset, int $gameId, object $target, string $window, string $strength, int $manifestId): string
    {
        $model = $tier === 1 ? \App\Models\NhlTierOneSourceMonitor::class : \App\Models\NhlTierTwoFactMonitor::class;
        $this->monitorTables[$tier] ??= $tier === 1 ? app(NhlTierOneMonitoring::class)->available() : app(NhlTierTwoFactHealth::class)->available();
        if (! $this->monitorTables[$tier]) {
            return 'unavailable';
        }
        $season = substr((string) $gameId, 0, 4).((int) substr((string) $gameId, 0, 4) + 1);
        $scope = $tier.'|'.$dataset.'|'.$season;
        if (! array_key_exists($scope, $this->monitors)) {
            $this->monitors[$scope] = $model::where($tier === 1 ? 'source' : 'fact_type', $dataset)
                ->where('season_id', $season)->where('game_type', 2)->first();
        }
        $row = $this->monitors[$scope];
        if ($row === null || ! $row->is_enabled) {
            return 'paused';
        }
        $demand = &$this->demands[$scope][$gameId];
        $demand ??= ['requested_for' => (string) $target->game_date, 'consumers' => []];
        $demand['requested_for'] = max($demand['requested_for'], (string) $target->game_date);
        $demand['consumers'][$manifestId.'|'.$target->nhl_game_id.'|'.$window.'|'.$strength] = true;

        $cache = app(NhlTierOneHealth::class)->cache();
        $key = $tier === 1 ? 'nhl-tier-one-repair:'.$gameId
            : 'nhl-tier-two-repair:'.$gameId.':'.($dataset === 'shot_facts' ? 'shots' : 'on-ice');
        $repair = $this->repairStates[$key] ??= $cache->get($key, []);

        return in_array($repair['status'] ?? null, ['queued', 'running'], true) ? 'repairing'
            : (($repair['status'] ?? null) === 'completed' ? 'awaiting_verification' : 'queued');
    }

    /** Publish at most ten new game demands per scope/page, preserving change tokens and live controls. */
    public function flushRequests(): void
    {
        foreach ($this->demands as $scope => $demands) {
            $monitor = $this->monitors[$scope];
            uasort($demands, fn ($a, $b): int => strcmp($b['requested_for'], $a['requested_for'])
                ?: count($b['consumers']) <=> count($a['consumers']));
            DB::transaction(function () use ($monitor, $demands): void {
                $row = $monitor::whereKey($monitor->id)->lockForUpdate()->first();
                if ($row === null || ! $row->is_enabled) {
                    return;
                }
                $pending = $row->pending_games ?? [];
                foreach (array_slice($demands, 0, 10, true) as $gameId => $demand) {
                    $existing = $pending[$gameId] ?? null;
                    if ($existing === null) {
                        $pending[$gameId] = ['token' => (string) \Illuminate\Support\Str::uuid(),
                            'requested_at' => now()->toIso8601String(), 'requested_for' => $demand['requested_for'],
                            'blocked_windows' => count($demand['consumers'])];
                    } else {
                        $pending[$gameId] = [...(is_array($existing) ? $existing : ['token' => $existing]),
                            'requested_for' => max(is_array($existing) ? ($existing['requested_for'] ?? '') : '', $demand['requested_for']),
                            'blocked_windows' => max(is_array($existing) ? ($existing['blocked_windows'] ?? 0) : 0, count($demand['consumers']))];
                    }
                }
                if ($pending !== ($row->pending_games ?? [])) {
                    $row->fill(['pending_games' => $pending, 'next_check_at' => now()])->save();
                }
            }, 3);
        }
        $this->demands = [];
    }

    /** Give pending-demand seasons priority while reserving every fifth admission for ordinary scopes. */
    public function scopeOrder(string $scope): string
    {
        $cache = app(NhlTierOneHealth::class)->cache();
        $key = 'pregame-demand-scope:'.$scope;
        $cache->add($key, 0, now()->addDays(7));

        return $cache->increment($key) % 5 === 0 ? 'id - id'
            : "CASE WHEN CAST(pending_games AS TEXT) LIKE '%requested_for%' THEN 0 ELSE 1 END";
    }

    /** Route only exact active prediction dependencies to existing urgent check capacity. */
    public function preparedCheckQueue(array $pending): string
    {
        if ($pending === [] || ! app(NhlPreparedPredictionStorage::class)->available()) {
            return 'games-processing';
        }
        $ids = array_fill_keys(array_map('intval', array_keys($pending)), true);
        $builds = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('stale', false)
            ->whereIn('kind', ['reference', 'pregame'])->whereIn('status', ['queued', 'running', 'waiting'])
            ->where('metadata->urgent', true)->select(['id', 'metadata'])->orderBy('id');
        foreach ($builds->lazyById(100) as $build) {
            $metadata = json_decode($build->metadata, true, flags: JSON_THROW_ON_ERROR);
            foreach ($metadata['waiting_source_game_ids'] ?? [] as $gameId) {
                if (isset($ids[(int) $gameId])) {
                    return 'pregame-urgent';
                }
            }
        }

        return 'games-processing';
    }

    /** Advance independently of sweep cursors, which deliberately do not count dirty pages. */
    public function nextPending(string $scope, array $pending, int $limit): array
    {
        $cache = app(NhlTierOneHealth::class)->cache();
        $key = 'pregame-demand-turn:'.$scope;
        $cache->add($key, 0, now()->addDays(7));

        return $this->pending($pending, $limit, (int) $cache->increment($key));
    }

    /** A reserved sweep page also yields the source/dataset lease so other due seasons can enter. */
    public function yieldScope(string $scope): bool
    {
        return (int) app(NhlTierOneHealth::class)->cache()->get('pregame-demand-turn:'.$scope, 1) % 5 === 0;
    }

    /** Reserve a normal cursor page every fifth delivery so dependency requests cannot starve regular scans. */
    public function pending(array $pending, int $limit, int $processed): array
    {
        if ($processed % 5 === 0) {
            return [];
        }
        uasort($pending, fn ($a, $b): int => strcmp(is_array($b) ? ($b['requested_for'] ?? '') : '',
            is_array($a) ? ($a['requested_for'] ?? '') : '')
            ?: (is_array($b) ? ($b['blocked_windows'] ?? 0) : 0) <=> (is_array($a) ? ($a['blocked_windows'] ?? 0) : 0));

        return array_slice($pending, 0, $limit, true);
    }

    /** Priority annotations cannot erase a real source change or force a duplicate in-flight check. */
    public function samePendingVersion(mixed $current, mixed $claimed): bool
    {
        return (is_array($current) ? ($current['token'] ?? null) : $current)
            === (is_array($claimed) ? ($claimed['token'] ?? null) : $claimed);
    }

    /** Persist an import generation before rechecks; invalidation is exact, not an entire season rebuild. */
    public function changed(int $gameId): void
    {
        app(NhlPreparedPredictionInputs::class)->sourcesChanged($gameId);
        $cache = app(NhlTierOneHealth::class)->cache();
        $cache->forever('pregame-dependency-change:'.$gameId, now()->toIso8601String());
        $cache->add('pregame-dependency-generation', 0, now()->addYears(10));
        $cache->increment('pregame-dependency-generation');
        if ($this->available()) {
            DB::table(self::TABLE)->where('is_stale', false)->whereJsonContains('source_game_ids', $gameId)
                ->update(['is_stale' => true, 'updated_at' => now()]);
        }
        $this->invalidateHealthConsumers($gameId);
    }

    /** Dirty exact observed consumers without discarding unrelated completed health observations. */
    private function invalidateHealthConsumers(int $gameId): void
    {
        try {
            $workspace = app(NhlSatPregameWorkspace::class);
            $modelIds = $workspace->observedModelIds();
            $ids = [$gameId];
            if ($this->available()) {
                $consumers = DB::table(self::TABLE)->whereIn('model_run_id', $modelIds)->whereJsonContains('source_game_ids', $gameId)
                    ->get(['nhl_game_id', 'source_cutoff_at', 'entity_type']);
                $ids = [...$ids, ...$consumers->pluck('nhl_game_id')->filter()->all()];
                $cutoffs = $consumers->filter(fn ($row): bool => str_starts_with($row->entity_type, 'league_'))->pluck('source_cutoff_at')->filter()->unique();
                if ($cutoffs->isNotEmpty()) {
                    $ids = [...$ids, ...DB::table('nhl_team_game_pregame_contexts')->whereIn('model_run_id', $modelIds)
                        ->whereIn('source_cutoff_at', $cutoffs)->distinct()->pluck('nhl_game_id')->all()];
                }
            }
            $workspace->invalidateHealthGames($ids);
        } catch (\Throwable $error) {
            // Observability failure cannot turn a committed import into a failed business job.
            report($error);
        }
    }

    /** Fence bounded audits against a committed source correction during the page. */
    public function generation(): int
    {
        return (int) app(NhlTierOneHealth::class)->cache()->get('pregame-dependency-generation', 0);
    }

    /** Return the shared mutation boundary; a missing old boundary alone does not manufacture proof. */
    private function changedAt(int $gameId): ?string
    {
        if (! array_key_exists($gameId, $this->changes)) {
            $this->changes[$gameId] = app(NhlTierOneHealth::class)->cache()->get('pregame-dependency-change:'.$gameId);
        }

        return $this->changes[$gameId];
    }

    /** Wake prepared health after verification, leaving failed repairs blocked and calculations independently scheduled. */
    public function published(int $gameId): void
    {
        $this->evidence = [];
        $consumers = $this->available() && DB::table(self::TABLE)->whereJsonContains('source_game_ids', $gameId)->exists();
        DB::afterCommit(function () use ($gameId, $consumers): void {
            try {
                $workspace = app(NhlSatPregameWorkspace::class);
                $season = DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('season_id');
                if ($season !== null) {
                    $one = app(NhlTierOneHealth::class);
                    $two = app(NhlTierTwoFactHealth::class);
                    $sources = $one->cache()->get($one->key((string) $season, 2), [])['rows'][$gameId]['sources'] ?? [];
                    $facts = $two->cache()->get($two->key((string) $season, 2), [])['rows'][$gameId] ?? [];
                    ksort($sources);
                    ksort($facts);
                    $changed = $one->cache()->get('pregame-dependency-change:'.$gameId);
                    $proof = fn ($row): array => [$row['coverage'] ?? null, $row['quality'] ?? null, $this->verified($row, $changed)];
                    $signature = hash('sha256', serialize([array_map($proof, $sources), array_map($proof, $facts)]));
                    $key = 'pregame-health-proof:'.$gameId;
                    if ($one->cache()->get($key) !== $signature) {
                        if (count($sources) === 6 && count($facts) === 4
                            && collect([...array_values($sources), ...array_values($facts)])
                                ->every(fn ($row): bool => $proof($row) === ['complete', 'pass', true])) {
                            app(NhlPreparedPredictionInputs::class)->sourceReady($gameId, (string) $season);
                        }
                        $one->cache()->put($key, $signature, now()->addDays(14));
                        $this->invalidateHealthConsumers($gameId);
                        if (app(NhlPreparedPredictionStorage::class)->available()) {
                            $waiting = DB::table(NhlPreparedPredictionStorage::BUILDS)
                                ->where('stale', false)->where('status', 'waiting')->where('phase', 'sources')
                                ->where('metadata->urgent', true)
                                ->whereJsonContains('metadata->waiting_source_game_ids', $gameId)
                                ->orderBy('id')->limit(10)->pluck('id');
                            foreach ($waiting as $buildId) {
                                $this->requestPreparedSources((int) $buildId);
                            }
                        }
                    }
                }
                $pilot = $workspace->pilot();
                $run = $pilot === null ? null : \App\Models\NhlPregameContextRun::latestForModel((int) $pilot->id);
                $blocked = $run?->status === 'running' && data_get($run->options, 'workstream_seeded')
                    && data_get($run->options, 'workstream_pipeline')
                    && DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                        ->where('nhl_game_id', $gameId)->where('state', 'blocked')->exists();
                if ($consumers || $blocked) {
                    $workspace->queueHealthRefresh();
                }
                if ($pilot !== null && ($blocked || $consumers && data_get($pilot->run_config, 'pregame_hygiene.enabled'))) {
                    \App\Jobs\CoordinateNhlPregameWorkstreamsJob::dispatch((int) $pilot->id);
                }
            } catch (\Throwable $error) {
                // Notification is advisory; periodic maintenance recovers it without failing a source check.
                report($error);
            }
        });
    }

    /** Revisit only known waiting consumers in bounded newest-first pages, independent of a full health scan. */
    public function repairCandidates(object $model, array $enabled): array
    {
        if (! $this->available()) {
            return [];
        }
        $generation = $this->generation();
        $cache = app(NhlTierOneHealth::class)->cache();
        $key = 'pregame-dependency-cursor:'.$model->id;
        $cursor = $cache->get($key);
        $query = DB::table(self::TABLE)->where('model_run_id', $model->id)->whereIn('entity_type', ['player', 'team'])->where('is_stale', true);
        if (is_array($cursor)) {
            $query->where(fn ($query) => $query->where('game_date', '<', $cursor['date'])
                ->orWhere(fn ($query) => $query->where('game_date', $cursor['date'])->where('id', '<', $cursor['id'])));
        }
        $rows = $query->orderByDesc('game_date')->orderByDesc('id')->limit(10)->get();
        $last = $rows->last();
        $last === null ? $cache->forget($key) : $cache->put($key, ['date' => $last->game_date, 'id' => $last->id], now()->addDays(7));
        $candidates = [];
        foreach ($rows as $manifest) {
            $entity = $manifest->entity_type;
            $parent = DB::table('nhl_'.$entity.'_game_pregame_contexts')->where('model_run_id', $model->id)
                ->where('nhl_game_id', $manifest->nhl_game_id)->where($entity === 'team' ? 'nhl_team_id' : 'nhl_player_id', $manifest->entity_id)
                ->where('context_version', NhlPregameContextBuilder::VERSION)->first();
            if ($parent === null || $this->signature($parent) !== $manifest->context_signature) {
                continue;
            }
            $isGoalie = $entity === 'player' && DB::table('players')->where('nhl_id', $manifest->entity_id)->value('is_goalie');
            $area = $entity === 'team' ? 'teams' : ($isGoalie ? 'goalies' : 'players');
            if (! in_array($area, $enabled, true) && ! ($entity === 'team' && in_array('travel', $enabled, true))) {
                continue;
            }
            $game = (object) ['nhl_game_id' => $manifest->nhl_game_id, 'game_date' => $manifest->game_date];
            foreach (array_keys(json_decode($manifest->windows, true, flags: JSON_THROW_ON_ERROR)) as $window) {
                $windowArea = $window === 'pregame' ? 'travel' : $area;
                if (! in_array($windowArea, $enabled, true)) {
                    continue;
                }
                $proof = $this->proof($manifest, $entity, $window, $entity === 'team' ? 'ALL' : 'EV',
                    $window === 'pregame' ? 'travel_km_last_7_days' : ($entity === 'team' ? 'sat_for' : 'sat_per_60'), $game);
                if ($proof['state'] !== 'recalculate') {
                    continue;
                }
                $id = (int) $manifest->nhl_game_id;
                $candidates[$id] ??= ['game_id' => $id, 'date' => $manifest->game_date, 'source_model_id' => (int) $model->id, 'areas' => []];
                $candidates[$id]['areas'][$windowArea] = true;
            }
        }
        $this->flushRequests();

        return $generation === $this->generation() ? array_values($candidates) : [];
    }
}
