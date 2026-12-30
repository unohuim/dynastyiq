<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NhlPregameContextRunStopped;
use App\Models\NhlPregameContextRun;
use App\Models\NhlPregameContextRunDay;
use App\Models\NhlPregameContextRunGame;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Calculates independent league baselines from results, then attaches context comparisons. */
class NhlPregameLeagueResults
{
    public const FINALIZING_ENTITY_CURSOR = PHP_INT_MAX;

    /** Reuse the context metric definitions while reading only raw results for league peers. */
    public function __construct(private NhlPregameContextBuilder $builder)
    {
    }

    /** Admit matching completed populations before dispatching any league work for a prediction repair. */
    public function reuseDayReferences(NhlPregameContextRun $run, NhlPregameContextRunDay $day): bool
    {
        if (data_get($run->options, 'trigger') !== 'prediction') {
            return false;
        }
        $references = [];
        $complete = true;
        $cutoffs = $this->cutoffs($run, $day);
        foreach ($cutoffs as $game) {
            foreach (['team', 'player'] as $entityType) {
                $reference = $this->findReference($run, $day, $game, $entityType);
                if ($reference === null) {
                    $complete = false;
                } else {
                    $references[$game->start_time_utc][$entityType] = $reference;
                }
            }
        }
        DB::transaction(function () use ($run, $day, $references, $complete, $cutoffs): void {
            $owner = NhlPregameContextRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            $options = $owner->options ?? [];
            foreach ($references as $cutoff => $populations) {
                $options['prediction_league_references'][$cutoff] = array_replace(
                    $options['prediction_league_references'][$cutoff] ?? [], $populations
                );
            }
            $owner->update(['options' => $options]);
            $run->setRawAttributes($owner->getAttributes(), true);
            if ($complete && $cutoffs !== [] && $day->league_state === 'pending') {
                $day->update(['league_state' => 'complete', 'league_cursor' => count($cutoffs) * 2,
                    'league_entity_cursor' => 0, 'league_completed_at' => now()]);
            }
        });

        return $complete && $cutoffs !== [];
    }

    /** Source identity excludes participants and game identity but preserves every historical boundary. */
    private function referenceSource(NhlPregameContextRun $run, object $game): ?string
    {
        if ($run->model_run_id === null) {
            return null;
        }
        foreach (data_get($run->options, 'prediction_evidence', []) as $evidence) {
            if (($evidence['cutoff_at'] ?? null) !== (string) $game->start_time_utc
                || ! isset($evidence['history_identity']['model'], $evidence['history_identity']['results'], $evidence['history_identity']['version'])) {
                continue;
            }
            $seasons = array_map('strval', $run->season_ids ?? []);
            sort($seasons);
            $schedule = DB::table('nhl_games')->where('season_id', $game->season_id)->where('game_type', 2)
                ->where('start_time_utc', '>=', $game->start_time_utc)->orderBy('start_time_utc')->orderBy('nhl_game_id')
                ->get(['nhl_game_id', 'season_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id']);
            return hash('sha256', json_encode(['version' => 1,
                'player_shot_metrics_version' => NhlPregameContextBuilder::PLAYER_SHOT_METRICS_VERSION,
                'model_id' => $run->model_run_id,
                'cutoff' => (string) $game->start_time_utc,
                'seasons' => $seasons, 'schedule' => $schedule->all(),
                'history' => \Illuminate\Support\Arr::except($evidence['history_identity'], ['game']),
                'train' => data_get($run->options, 'train_season_ids', [])], JSON_THROW_ON_ERROR));
        }

        return null;
    }

    /** Cache names are scoped to immutable average identities, never merely to calendar dates. */
    private function peerKey(int $averageId): string
    {
        return 'nhl:pregame:comparison-peers:v1:'.$averageId;
    }

    /** Name one complete source-owned league population. */
    private function populationKey(int $runId, int $dayId, string $cutoff, string $entityType): string
    {
        return 'nhl:pregame:comparison-population:v1:'.hash('sha256', json_encode([$runId, $dayId, $cutoff, $entityType], JSON_THROW_ON_ERROR));
    }

    /** Preserve bounded finalized peer groups before normal SQL peer cleanup removes them. */
    private function cachePeerGroups(NhlPregameContextRun $run, object $game, string $entityType, iterable $averages): void
    {
        $source = $this->referenceSource($run, $game);
        if ($source === null) {
            return;
        }
        foreach ($averages as $average) {
            $peers = DB::table('nhl_pregame_context_league_peers')->where('league_average_id', $average->id)
                ->orderBy('entity_id')->get(['entity_id', 'value', 'league_rank'])
                ->mapWithKeys(fn ($row): array => [(int) $row->entity_id => [(string) $row->value, (int) $row->league_rank]])->all();
            if (count($peers) !== (int) $average->rank_population) {
                throw new \RuntimeException('Completed league reference has an incomplete rank population.');
            }
            if (! Cache::put($this->peerKey((int) $average->id), ['source' => $source, 'peers' => $peers,
                'checksum' => hash('sha256', serialize($peers))],
                now()->addHours(max(1, (int) config('nhl-pregame.league_reference_hours', 24)) + 1))) {
                throw new \RuntimeException('Unable to retain the completed league ranking reference.');
            }
        }
    }

    /** Publish a reusable population only after every independent group has committed its cache entry. */
    private function cachePopulation(NhlPregameContextRun $run, NhlPregameContextRunDay $day, object $game, string $entityType): void
    {
        $source = $this->referenceSource($run, $game);
        if ($source === null) {
            return;
        }
        $averages = DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)
            ->where('run_day_id', $day->id)->where('source_cutoff_at', $game->start_time_utc)->where('entity_type', $entityType)
            ->orderBy('id')->get(['id', 'rank_population', 'league_average', 'metric_key', 'window_key', 'strength']);
        foreach ($averages as $average) {
            if (! Cache::has($this->peerKey((int) $average->id))) {
                throw new \RuntimeException('A completed league ranking reference is missing.');
            }
        }
        if (! Cache::put($this->populationKey($run->id, $day->id, (string) $game->start_time_utc, $entityType),
            ['source' => $source, 'average_ids' => $averages->pluck('id')->all()],
            now()->addHours(max(1, (int) config('nhl-pregame.league_reference_hours', 24))))) {
            throw new \RuntimeException('Unable to publish the completed league ranking reference.');
        }
    }

    /** Find a complete matching source population without recalculating any player or team history. */
    private function findReference(NhlPregameContextRun $run, NhlPregameContextRunDay $day, object $game, string $entityType): ?array
    {
        $source = $this->referenceSource($run, $game);
        if ($source === null) {
            return null;
        }
        $candidates = DB::table('nhl_pregame_context_league_averages as average')
            ->join('nhl_pregame_context_runs as owner', 'owner.id', '=', 'average.run_id')
            ->join('nhl_pregame_context_run_days as day', 'day.id', '=', 'average.run_day_id')
            ->where('average.model_run_id', $run->model_run_id)->whereDate('average.game_date', $day->game_date)
            ->where('average.source_cutoff_at', $game->start_time_utc)->where('average.entity_type', $entityType)
            ->where('owner.id', '<', $run->id)->where('owner.status', 'completed')->where('day.league_state', 'complete')
            ->distinct()->orderByDesc('average.run_id')->limit(8)->get(['average.run_id', 'average.run_day_id']);
        foreach ($candidates as $candidate) {
            $key = $this->populationKey((int) $candidate->run_id, (int) $candidate->run_day_id, (string) $game->start_time_utc, $entityType);
            $manifest = Cache::get($key);
            if (! is_array($manifest) || ($manifest['source'] ?? null) !== $source || ! is_array($manifest['average_ids'] ?? null)) {
                continue;
            }
            $complete = true;
            foreach ($manifest['average_ids'] as $averageId) {
                if (! Cache::has($this->peerKey((int) $averageId))) {
                    $complete = false;
                    break;
                }
            }
            if ($complete) {
                return ['run_id' => (int) $candidate->run_id, 'run_day_id' => (int) $candidate->run_day_id,
                    'source' => $source, 'average_ids' => $manifest['average_ids']];
            }
        }

        return null;
    }

    /** Aggregate league peers without requiring any saved pregame context. */
    public function buildAverages(NhlPregameContextRun $run, NhlPregameContextRunDay $day, ?Closure $isStopped = null): void
    {
        foreach ($this->cutoffs($run, $day) as $game) {
            foreach (['team', 'player'] as $entityType) {
                $groups = [];
                foreach ($this->builder->leagueResultRows($run, $game, $entityType, $isStopped) as $row) {
                    $key = implode('|', [$row['metric_key'], $row['window_key'], $row['strength']]);
                    if (! isset($groups[$key])) {
                        $groups[$key] = ['metric_key' => $row['metric_key'], 'window_key' => $row['window_key'],
                            'strength' => $row['strength'], 'sum' => 0.0, 'count' => 0];
                    }
                    $groups[$key]['sum'] += $row['value'];
                    $groups[$key]['count']++;
                }
                $timestamp = now()->toDateTimeString();
                $rows = [];
                foreach ($groups as $group) {
                    $rows[] = ['run_id' => $run->id, 'model_run_id' => $run->model_run_id,
                        'run_day_id' => $day->id, 'game_date' => $day->game_date->format('Y-m-d'),
                        'source_cutoff_at' => $game->start_time_utc, 'entity_type' => $entityType,
                        'metric_key' => $group['metric_key'], 'window_key' => $group['window_key'],
                        'strength' => $group['strength'], 'league_average' => $group['sum'] / $group['count'],
                        'rank_population' => $group['count'], 'created_at' => $timestamp, 'updated_at' => $timestamp];
                }
                $this->assertActive($isStopped);
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('nhl_pregame_context_league_averages')->upsert($chunk,
                        ['run_id', 'source_cutoff_at', 'entity_type', 'metric_key', 'window_key', 'strength'],
                        ['league_average', 'rank_population', 'updated_at']);
                }
            }
        }
    }

    /** Attach ranks and deltas inside context work using the completed league averages. */
    public function attachComparisons(NhlPregameContextRun $run, NhlPregameContextRunDay $day, ?Closure $isStopped = null): void
    {
        foreach ($this->cutoffs($run, $day) as $game) {
            foreach (['team', 'player'] as $entityType) {
                $contextTable = 'nhl_'.$entityType.'_game_pregame_contexts';
                $metricTable = 'nhl_'.$entityType.'_game_pregame_context_metrics';
                $foreignKey = $entityType.'_context_id';
                $entityKey = 'nhl_'.$entityType.'_id';
                $contexts = DB::table($contextTable)->where('run_id', $run->id)
                    ->where('model_run_id', $run->model_run_id)->where('source_cutoff_at', $game->start_time_utc)
                    ->whereDate('game_date', $day->game_date)->where('context_version', NhlPregameContextBuilder::VERSION);
                if (! (clone $contexts)->exists()) {
                    continue;
                }

                $temporaryTable = 'pregame_peers_'.bin2hex(random_bytes(8));
                DB::statement("CREATE TEMPORARY TABLE {$temporaryTable} (entity_id BIGINT NOT NULL, metric_key VARCHAR(80) NOT NULL, window_key VARCHAR(32) NOT NULL, strength VARCHAR(8) NOT NULL, value DECIMAL(18,6) NOT NULL)");
                try {
                    $buffer = [];
                    foreach ($this->builder->leagueResultRows($run, $game, $entityType, $isStopped) as $row) {
                        $buffer[] = $row;
                        if (count($buffer) >= 500) {
                            $this->assertActive($isStopped);
                            DB::table($temporaryTable)->insert($buffer);
                            $buffer = [];
                        }
                    }
                    if ($buffer !== []) {
                        DB::table($temporaryTable)->insert($buffer);
                    }
                    DB::statement("CREATE INDEX {$temporaryTable}_lookup ON {$temporaryTable} (metric_key, window_key, strength, value, entity_id)");

                    DB::table($metricTable)->whereIn($foreignKey, (clone $contexts)->select('id'))->update([
                        'league_average_id' => null, 'league_average' => null, 'league_rank' => null,
                        'rank_population' => null, 'signed_difference' => null, 'absolute_difference' => null,
                        'percentage_difference' => null,
                    ]);
                    $rank = DB::table($temporaryTable.' as peer')->selectRaw('COUNT(*) + 1')
                        ->whereColumn('peer.metric_key', 'metric.metric_key')->whereColumn('peer.window_key', 'metric.window_key')
                        ->whereColumn('peer.strength', 'metric.strength')->whereColumn('peer.value', '>', 'metric.value')
                        ->whereColumn('peer.entity_id', '<>', 'context.'.$entityKey);
                    $rows = DB::table($metricTable.' as metric')
                        ->join($contextTable.' as context', 'context.id', '=', 'metric.'.$foreignKey)
                        ->join('nhl_pregame_context_league_averages as average', function ($join) use ($run, $day, $game, $entityType): void {
                            $join->on('average.metric_key', '=', 'metric.metric_key')->on('average.window_key', '=', 'metric.window_key')
                                ->on('average.strength', '=', 'metric.strength')->where('average.run_id', $run->id)
                                ->where('average.run_day_id', $day->id)->where('average.source_cutoff_at', $game->start_time_utc)
                                ->where('average.entity_type', $entityType);
                        })
                        ->whereIn('context.id', (clone $contexts)->select('id'))
                        ->where('metric.measure_key', 'value')->whereNotNull('metric.value')
                        ->whereExists(function ($peer) use ($temporaryTable, $entityKey): void {
                            $peer->selectRaw('1')->from($temporaryTable.' as population')
                                ->whereColumn('population.entity_id', 'context.'.$entityKey)
                                ->whereColumn('population.metric_key', 'metric.metric_key')
                                ->whereColumn('population.window_key', 'metric.window_key')
                                ->whereColumn('population.strength', 'metric.strength');
                        })
                        ->select(['metric.'.$foreignKey, 'metric.metric_key', 'metric.window_key', 'metric.strength',
                            'metric.value', 'average.id as league_average_id', 'average.league_average', 'average.rank_population'])
                        ->selectSub($rank, 'league_rank')->orderBy('metric.id');
                    $updates = [];
                    $timestamp = now()->toDateTimeString();
                    foreach ($rows->cursor() as $row) {
                        $average = (float) $row->league_average;
                        $difference = (float) $row->value - $average;
                        $updates[] = [$foreignKey => $row->{$foreignKey}, 'metric_key' => $row->metric_key,
                            'window_key' => $row->window_key, 'strength' => $row->strength, 'measure_key' => 'value',
                            'value' => $row->value, 'league_average_id' => $row->league_average_id,
                            'league_average' => $average, 'league_rank' => $row->league_rank,
                            'rank_population' => $row->rank_population, 'signed_difference' => $difference,
                            'absolute_difference' => abs($difference),
                            'percentage_difference' => $average == 0.0 ? null : 100 * $difference / abs($average),
                            'created_at' => $timestamp, 'updated_at' => $timestamp];
                        if (count($updates) >= 300) {
                            $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
                            $updates = [];
                        }
                    }
                    if ($updates !== []) {
                        $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
                    }
                } finally {
                    DB::statement("DROP TABLE IF EXISTS {$temporaryTable}");
                }
            }
        }
    }

    /**
     * Build one cutoff/entity population and checkpoint its reusable peer values atomically.
     *
     * @return bool True when all populations for the date have been committed.
     */
    public function buildNextAverages(NhlPregameContextRun $run, NhlPregameContextRunDay $day, ?Closure $isStopped = null): bool
    {
        $day->workstreamGroupProgress = null;
        $cutoffs = $this->cutoffs($run, $day);
        $cursor = (int) $day->league_cursor;
        if ($cursor >= count($cutoffs) * 2) {
            return true;
        }
        $game = $cutoffs[intdiv($cursor, 2)];
        $entityType = $cursor % 2 === 0 ? 'team' : 'player';
        $reference = data_get($run->options, 'prediction_league_references.'.$game->start_time_utc.'.'.$entityType);
        if (is_array($reference) && (int) $day->league_entity_cursor === 0) {
            DB::transaction(function () use ($run, $day, $cursor, $isStopped): void {
                $owner = NhlPregameContextRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
                $this->assertActive($isStopped);
                if (! in_array($owner->status, ['running', 'pausing'], true)) {
                    throw new NhlPregameContextRunStopped('Pregame work is no longer active.');
                }
                $updated = $this->advanceLeagueCheckpoint($day, $cursor, 0, ['league_cursor' => $cursor + 1]);
                if ($updated !== 1) {
                    throw new NhlPregameContextRunStopped('The league checkpoint has changed.');
                }
            });

            return $cursor + 1 >= count($cutoffs) * 2;
        }
        if ((int) $day->league_entity_cursor === self::FINALIZING_ENTITY_CURSOR) {
            return $this->finalizeNextPopulation($run, $day, $game, $entityType, count($cutoffs) * 2, $isStopped);
        }
        $pageSize = $entityType === 'team' ? 8 : max(1, (int) config('nhl-pregame.league_entity_page_size', 32));
        $entities = $this->builder->leagueEntities($run, $game, $entityType, (int) $day->league_entity_cursor, $pageSize + 1);
        $populationComplete = $entities->count() <= $pageSize;
        $entities = $entities->take($pageSize);
        $reused = $entityType === 'player' && $cursor >= 3
            ? $this->unchangedPlayerRows($run, $day, $cutoffs[intdiv($cursor, 2) - 1], $game, $entities)
            : null;
        $reusedIds = $reused === null ? [] : (clone $reused)->distinct()->pluck('peer.entity_id')->all();
        $freshLimit = max(1, (int) config('nhl-pregame.player_batch_size', 8));
        $fresh = $entities->whereNotIn('entity_id', $reusedIds)->values();
        if ($entityType === 'player' && $fresh->count() > $freshLimit) {
            $boundary = (int) $fresh[$freshLimit]->entity_id;
            $entities = $entities->filter(fn (object $entity): bool => (int) $entity->entity_id < $boundary);
            $populationComplete = false;
        }
        $freshEntities = $entities->whereNotIn('entity_id', $reusedIds);
        $started = hrtime(true);
        $temporaryTable = 'pregame_peers_'.bin2hex(random_bytes(8));
        try {
            DB::transaction(function () use ($run, $day, $game, $entityType, $isStopped, $temporaryTable, $cursor, $started, $entities, $freshEntities, $reused, $reusedIds, $cutoffs, $populationComplete): void {
                $this->assertActive($isStopped);
                if ((int) $day->league_entity_cursor === 0) {
                    DB::table('nhl_pregame_context_league_peers')->whereIn('league_average_id',
                        DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)
                            ->where('run_day_id', $day->id)->where('source_cutoff_at', $game->start_time_utc)
                            ->where('entity_type', $entityType)->select('id'))->delete();
                }
                DB::statement("CREATE TEMPORARY TABLE {$temporaryTable} (entity_id BIGINT NOT NULL, metric_key VARCHAR(80) NOT NULL, window_key VARCHAR(32) NOT NULL, strength VARCHAR(8) NOT NULL, value DECIMAL(18,6) NOT NULL)");
                if ($reused !== null) {
                    DB::table($temporaryTable)->insertUsing(['entity_id', 'metric_key', 'window_key', 'strength', 'value'],
                        (clone $reused)->whereIn('peer.entity_id', $entities->pluck('entity_id')->all()));
                    app(NhlPregameDependencies::class)->inheritPopulation($run, $cutoffs[intdiv($cursor, 2) - 1], $game, $entityType,
                        array_values(array_intersect($reusedIds, $entities->pluck('entity_id')->all())));
                }
                $buffer = [];
                foreach ($this->builder->leagueResultRows($run, $game, $entityType, $isStopped, $freshEntities) as $row) {
                    $buffer[] = $row;
                    if (count($buffer) >= 2000) {
                        $this->assertActive($isStopped);
                        DB::table($temporaryTable)->insert($buffer);
                        $buffer = [];
                    }
                }
                if ($buffer !== []) {
                    DB::table($temporaryTable)->insert($buffer);
                }
                $this->assertActive($isStopped);
                $groups = DB::table($temporaryTable)->select(['metric_key', 'window_key', 'strength'])
                    ->selectRaw('AVG(value) AS league_average, COUNT(*) AS rank_population')
                    ->groupBy('metric_key', 'window_key', 'strength')->get();
                $timestamp = now()->toDateTimeString();
                $rows = $groups->map(fn (object $group): array => [
                    'run_id' => $run->id, 'model_run_id' => $run->model_run_id, 'run_day_id' => $day->id,
                    'game_date' => $day->game_date->format('Y-m-d'), 'source_cutoff_at' => $game->start_time_utc,
                    'entity_type' => $entityType, 'metric_key' => $group->metric_key, 'window_key' => $group->window_key,
                    'strength' => $group->strength, 'league_average' => $group->league_average,
                    'rank_population' => $group->rank_population, 'created_at' => $timestamp, 'updated_at' => $timestamp,
                ])->all();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('nhl_pregame_context_league_averages')->insertOrIgnore($chunk);
                }
                $averages = DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)
                    ->where('run_day_id', $day->id)->where('source_cutoff_at', $game->start_time_utc)
                    ->where('entity_type', $entityType);
                $peers = DB::table($temporaryTable.' as peer')->joinSub((clone $averages)->select(['id', 'metric_key', 'window_key', 'strength']), 'average', function ($join): void {
                    $join->on('average.metric_key', '=', 'peer.metric_key')->on('average.window_key', '=', 'peer.window_key')
                        ->on('average.strength', '=', 'peer.strength');
                })->select(['average.id', 'peer.entity_id', 'peer.value'])
                    ->selectRaw('0 AS league_rank');
                // Replayed deterministic pages replace the same peer instead of failing on a duplicate key.
                DB::statement('INSERT INTO nhl_pregame_context_league_peers (league_average_id, entity_id, value, league_rank) '
                    .$peers->whereRaw('1 = 1')->toSql()
                    .' ON CONFLICT (league_average_id, entity_id) DO UPDATE SET value = EXCLUDED.value, league_rank = EXCLUDED.league_rank',
                    $peers->getBindings());
                $this->assertActive($isStopped);
                if ($populationComplete) {
                    // Zero denotes an unpublished group while its complete peer population is ranked.
                    (clone $averages)->update(['rank_population' => 0]);
                }
                $owner = NhlPregameContextRun::query()->whereKey($run->id)->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
                if (! in_array($owner->status, [NhlPregameContextRun::STATUS_RUNNING, NhlPregameContextRun::STATUS_PAUSING], true)) {
                    throw new NhlPregameContextRunStopped('Pregame work is no longer active.');
                }
                $this->assertActive($isStopped);
                $updated = $this->advanceLeagueCheckpoint($day, $cursor, (int) $day->league_entity_cursor, [
                    'league_entity_cursor' => $populationComplete ? self::FINALIZING_ENTITY_CURSOR : (int) $entities->last()->entity_id,
                ], round((hrtime(true) - $started) / 1e9, 3));
                if ($updated !== 1) {
                    throw new NhlPregameContextRunStopped('The league checkpoint has changed.');
                }
            });
        } finally {
            DB::statement("DROP TABLE IF EXISTS {$temporaryTable}");
        }

        return false;
    }

    /** Reuse prior-cutoff player values only when both their history and matchup are unchanged. */
    private function unchangedPlayerRows(NhlPregameContextRun $run, NhlPregameContextRunDay $day, object $previous, object $game, \Illuminate\Support\Collection $entities): ?\Illuminate\Database\Query\Builder
    {
        if ($entities->isEmpty()) {
            return null;
        }
        $changedTeams = DB::table('nhl_games')->where('game_type', 2)->where('season_id', $game->season_id)
            ->where('start_time_utc', '>=', $previous->start_time_utc)->where('start_time_utc', '<', $game->start_time_utc)
            ->get(['home_team_id', 'away_team_id'])
            ->flatMap(fn (object $row): array => [$row->home_team_id, $row->away_team_id])->unique()->all();
        $unchanged = $entities->whereNotIn('nhl_team_id', $changedTeams)
            ->filter(fn (object $row): bool => $row->latest_appearance_at < $previous->start_time_utc)->pluck('entity_id');
        if ($unchanged->isEmpty()) {
            return null;
        }

        return DB::table('nhl_pregame_context_league_peers as peer')
            ->join('nhl_pregame_context_league_averages as average', 'average.id', '=', 'peer.league_average_id')
            ->where('average.run_id', $run->id)->where('average.run_day_id', $day->id)
            ->where('average.source_cutoff_at', $previous->start_time_utc)->where('average.entity_type', 'player')
            ->whereIn('peer.entity_id', $unchanged)
            ->select(['peer.entity_id', 'average.metric_key', 'average.window_key', 'average.strength', 'peer.value']);
    }

    /** Finalize a bounded set of complete metric populations in a separately committed delivery. */
    private function finalizeNextPopulation(NhlPregameContextRun $run, NhlPregameContextRunDay $day, object $game, string $entityType, int $populationCount, ?Closure $isStopped): bool
    {
        $started = hrtime(true);

        return DB::transaction(function () use ($run, $day, $game, $entityType, $populationCount, $isStopped, $started): bool {
            $this->assertActive($isStopped);
            $averages = DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)
                ->where('run_day_id', $day->id)->where('source_cutoff_at', $game->start_time_utc)->where('entity_type', $entityType);
            $ids = (clone $averages)->where('rank_population', 0)->orderBy('id')
                ->limit(max(1, (int) config('nhl-pregame.league_rank_group_page_size', 8)))->pluck('id');
            if ($ids->isNotEmpty()) {
                $this->finalizePopulation((clone $averages)->whereIn('id', $ids));
                $this->cachePeerGroups($run, $game, $entityType, (clone $averages)->whereIn('id', $ids)->get());
            }
            $more = (clone $averages)->where('rank_population', 0)->exists();
            // Transfer this committed page's current-population counts to the owning task ledger.
            $total = (clone $averages)->count();
            $remaining = (clone $averages)->where('rank_population', 0)->count();
            $day->workstreamGroupProgress = ['completed' => $total - $remaining, 'total' => $total];
            if (isset($day->source_recovery_game_id)) {
                $day->source_recovery_progress = ['stage' => 'finalizing', 'entity' => $entityType,
                    'completed' => $total - $remaining, 'total' => $total, 'updated_at' => now()->toIso8601String()];
            }
            if (! $more) {
                $this->cachePopulation($run, $day, $game, $entityType);
            }
            $owner = NhlPregameContextRun::query()->whereKey($run->id)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
            if (! in_array($owner->status, ['running', 'pausing'], true)) {
                throw new NhlPregameContextRunStopped('Pregame work is no longer active.');
            }
            $this->assertActive($isStopped);
            $updated = $this->advanceLeagueCheckpoint($day, (int) $day->league_cursor, self::FINALIZING_ENTITY_CURSOR, [
                'league_cursor' => $more ? $day->league_cursor : (int) $day->league_cursor + 1,
                'league_entity_cursor' => $more ? self::FINALIZING_ENTITY_CURSOR : 0,
            ], round((hrtime(true) - $started) / 1e9, 3));
            if ($updated !== 1) {
                throw new NhlPregameContextRunStopped('The league checkpoint has changed.');
            }

            return ! $more && (int) $day->league_cursor + 1 >= $populationCount;
        });
    }

    /** Rank only the supplied complete metric groups; ties retain descending competition rank. */
    private function finalizePopulation(\Illuminate\Database\Query\Builder $averages): void
    {
        (clone $averages)->whereNotExists(fn ($query) => $query->selectRaw('1')->from('nhl_pregame_context_league_peers as peer')
            ->whereColumn('peer.league_average_id', 'nhl_pregame_context_league_averages.id'))->delete();
        $ids = (clone $averages)->select('id');
        $population = DB::table('nhl_pregame_context_league_peers')->whereIn('league_average_id', $ids);
        $groups = (clone $population)->select('league_average_id')->selectRaw('AVG(value) AS league_average, COUNT(*) AS rank_population')->groupBy('league_average_id');
        DB::update('UPDATE nhl_pregame_context_league_averages AS average SET league_average = totals.league_average, rank_population = totals.rank_population, updated_at = ? FROM ('.$groups->toSql().') AS totals WHERE average.id = totals.league_average_id', [now()->toDateTimeString(), ...$groups->getBindings()]);
        $ranks = (clone $population)->select(['league_average_id', 'entity_id'])
            ->selectRaw('RANK() OVER (PARTITION BY league_average_id ORDER BY value DESC) AS league_rank');
        DB::update('UPDATE nhl_pregame_context_league_peers AS peer SET league_rank = ranked.league_rank FROM ('.$ranks->toSql().') AS ranked WHERE peer.league_average_id = ranked.league_average_id AND peer.entity_id = ranked.entity_id', $ranks->getBindings());
    }

    /**
     * Commit one referenced-comparison page and its cursor together, retaining old snapshots.
     * The caller fences the worker claim; cancellation checks happen at page boundaries.
     */
    public function attachGameComparisonsPage(NhlPregameContextRun $run, NhlPregameContextRunDay $day, int $gameId, ?Closure $isStopped = null): bool
    {
        return DB::transaction(function () use ($run, $day, $gameId, $isStopped): bool {
            $this->assertActive($isStopped);
            $work = NhlPregameContextRunGame::query()->where('run_id', $run->id)
                ->where('nhl_game_id', $gameId)->lockForUpdate()->firstOrFail();
            $readiness = $work->readiness ?? [];
            $progress = $readiness['comparison_progress'] ?? ['version' => 1, 'completed_types' => [], 'after_metric_ids' => []];
            if (! is_array($progress) || ($progress['version'] ?? null) !== 1
                || ! is_array($progress['completed_types'] ?? null) || ! is_array($progress['after_metric_ids'] ?? null)
                || ! array_is_list($progress['completed_types'])
                || count(array_unique($progress['completed_types'])) !== count($progress['completed_types'])
                || array_diff($progress['completed_types'], ['team', 'player']) !== []) {
                throw new \RuntimeException('Unsupported pregame comparison progress.');
            }
            foreach (['team', 'player'] as $type) {
                if (in_array($type, $progress['completed_types'], true)) {
                    continue;
                }
                $cursor = $progress['after_metric_ids'][$type] ?? 0;
                if (! is_int($cursor) || $cursor < 0) {
                    throw new \RuntimeException('Invalid pregame comparison cursor.');
                }
                $page = ['after_id' => $cursor,
                    'limit' => max(1, min(1000, (int) config('nhl-pregame.comparison_metric_page_size', 300)))];
                // The page transaction's final check fences every write; no per-metric status reads.
                if (! $this->attachReferencedComparisons($run, $gameId, $type, null, $page)) {
                    // Non-reference populations already use one set-based PostgreSQL operation.
                    $this->attachUnreferencedComparisons($run, $day, $gameId, null, [$type]);
                    $progress['completed_types'][] = $type;
                    break;
                }
                $progress['after_metric_ids'][$type] = $page['last_id'];
                if ($page['complete']) {
                    $progress['completed_types'][] = $type;
                }
                if ($page['processed'] > 0) {
                    break;
                }
            }
            $this->assertActive($isStopped);
            $readiness['comparison_progress'] = $progress;
            $work->update(['readiness' => $readiness]);

            return count($progress['completed_types']) === 2;
        });
    }

    /** Attach one game's comparisons using persisted peers; never rebuild league histories. */
    public function attachGameComparisons(NhlPregameContextRun $run, NhlPregameContextRunDay $day, int $gameId, ?Closure $isStopped = null): void
    {
        $types = [];
        foreach (['team', 'player'] as $entityType) {
            if (! $this->attachReferencedComparisons($run, $gameId, $entityType, $isStopped)) {
                $types[] = $entityType;
            }
        }
        $this->attachUnreferencedComparisons($run, $day, $gameId, $isStopped, $types);
    }

    /** Preserve the existing set-based path for populations without retained references. */
    private function attachUnreferencedComparisons(NhlPregameContextRun $run, NhlPregameContextRunDay $day, int $gameId, ?Closure $isStopped, array $types): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->attachGameComparisonsInDatabase($run, $day, $gameId, $isStopped, $types);

            return;
        }
        foreach ($types as $entityType) {
            $contextTable = 'nhl_'.$entityType.'_game_pregame_contexts';
            $metricTable = 'nhl_'.$entityType.'_game_pregame_context_metrics';
            $foreignKey = $entityType.'_context_id';
            $entityKey = 'nhl_'.$entityType.'_id';
            $contexts = DB::table($contextTable)->where('run_id', $run->id)->where('model_run_id', $run->model_run_id)
                ->where('nhl_game_id', $gameId)->where('context_version', NhlPregameContextBuilder::VERSION);
            $this->assertActive($isStopped);
            DB::table($metricTable)->whereIn($foreignKey, (clone $contexts)->select('id'))->update([
                'league_average_id' => null, 'league_average' => null, 'league_rank' => null, 'rank_population' => null,
                'signed_difference' => null, 'absolute_difference' => null, 'percentage_difference' => null,
            ]);
            $rank = DB::table('nhl_pregame_context_league_peers as peer')->selectRaw('COUNT(*) + 1')
                ->whereColumn('peer.league_average_id', 'average.id')->whereColumn('peer.value', '>', 'metric.value')
                ->whereColumn('peer.entity_id', '<>', 'context.'.$entityKey);
            $rows = DB::table($metricTable.' as metric')->join($contextTable.' as context', 'context.id', '=', 'metric.'.$foreignKey)
                ->join('nhl_pregame_context_league_averages as average', function ($join) use ($run, $day, $entityType): void {
                    $join->on('average.metric_key', '=', 'metric.metric_key')->on('average.window_key', '=', 'metric.window_key')
                        ->on('average.strength', '=', 'metric.strength')->on('average.source_cutoff_at', '=', 'context.source_cutoff_at')
                        ->where('average.run_id', $run->id)->where('average.run_day_id', $day->id)->where('average.entity_type', $entityType);
                })
                ->join('nhl_pregame_context_league_peers as own_peer', function ($join) use ($entityKey): void {
                    $join->on('own_peer.league_average_id', '=', 'average.id')->on('own_peer.entity_id', '=', 'context.'.$entityKey);
                })
                ->whereIn('context.id', (clone $contexts)->select('id'))->where('metric.measure_key', 'value')->whereNotNull('metric.value')
                ->select(['metric.'.$foreignKey, 'metric.metric_key', 'metric.window_key', 'metric.strength', 'metric.value',
                    'average.id as league_average_id', 'average.league_average', 'average.rank_population'])
                ->selectRaw('CASE WHEN own_peer.value = metric.value THEN own_peer.league_rank ELSE ('.$rank->toSql().') END AS league_rank', $rank->getBindings())
                ->orderBy('metric.id');
            $timestamp = now()->toDateTimeString();
            $updates = [];
            foreach ($rows->cursor() as $row) {
                $average = (float) $row->league_average;
                $difference = (float) $row->value - $average;
                $updates[] = [$foreignKey => $row->{$foreignKey}, 'metric_key' => $row->metric_key,
                    'window_key' => $row->window_key, 'strength' => $row->strength, 'measure_key' => 'value', 'value' => $row->value,
                    'league_average_id' => $row->league_average_id, 'league_average' => $average, 'league_rank' => $row->league_rank,
                    'rank_population' => $row->rank_population, 'signed_difference' => $difference, 'absolute_difference' => abs($difference),
                    'percentage_difference' => $average == 0.0 ? null : 100 * $difference / abs($average),
                    'created_at' => $timestamp, 'updated_at' => $timestamp];
                if (count($updates) >= 300) {
                    $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
                    $updates = [];
                }
            }
            if ($updates !== []) {
                $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
            }
        }
    }

    /**
     * Compare only newly owned contexts; an optional page receives its durable cursor.
     *
     * @param array{after_id:int,limit:int,last_id?:int,complete?:bool,processed?:int}|null $page
     * @return bool Whether this population has a retained reference.
     */
    private function attachReferencedComparisons(NhlPregameContextRun $run, int $gameId, string $entityType, ?Closure $isStopped, ?array &$page = null): bool
    {
        $contextTable = 'nhl_'.$entityType.'_game_pregame_contexts';
        $metricTable = 'nhl_'.$entityType.'_game_pregame_context_metrics';
        $foreignKey = $entityType.'_context_id';
        $contexts = DB::table($contextTable)->where('run_id', $run->id)->where('model_run_id', $run->model_run_id)
            ->where('nhl_game_id', $gameId)->where('context_version', NhlPregameContextBuilder::VERSION);
        $cutoffs = (clone $contexts)->distinct()->pluck('source_cutoff_at');
        if ($cutoffs->isEmpty()) {
            if ($page !== null) {
                $page += ['last_id' => $page['after_id'], 'complete' => true, 'processed' => 0];
            }
            return true;
        }
        if ($cutoffs->count() !== 1) {
            throw new \RuntimeException('A game comparison cannot mix historical cutoffs.');
        }
        $cutoff = (string) $cutoffs->first();
        $reference = data_get($run->options, 'prediction_league_references.'.$cutoff.'.'.$entityType);
        if (! is_array($reference)) {
            return false;
        }
        $averages = DB::table('nhl_pregame_context_league_averages')->whereIn('id', $reference['average_ids'])
            ->where('model_run_id', $run->model_run_id)->where('run_id', $reference['run_id'])
            ->where('run_day_id', $reference['run_day_id'])->where('source_cutoff_at', $cutoff)->where('entity_type', $entityType)
            ->get()->keyBy(fn ($row): string => implode('|', [$row->metric_key, $row->window_key, $row->strength]));
        if ($averages->count() !== count($reference['average_ids'])) {
            throw new \RuntimeException('The saved league comparison reference is no longer available.');
        }
        $query = DB::table($metricTable.' as metric')->join($contextTable.' as context', 'context.id', '=', 'metric.'.$foreignKey)
            ->whereIn('context.id', (clone $contexts)->select('id'))
            ->select(['metric.id as comparison_metric_id', 'metric.'.$foreignKey, 'metric.metric_key', 'metric.window_key', 'metric.strength', 'metric.measure_key',
                'metric.value', 'context.nhl_'.$entityType.'_id as entity_id']);
        if ($page !== null) {
            $found = $query->where('metric.id', '>', $page['after_id'])->orderBy('metric.id')->limit($page['limit'] + 1)->get();
            $rows = $found->take($page['limit']);
            $page += ['last_id' => $rows->isEmpty() ? $page['after_id'] : (int) $rows->last()->comparison_metric_id,
                'complete' => $found->count() <= $page['limit'], 'processed' => $rows->count()];
        } else {
            $rows = $query->orderBy('metric.metric_key')->orderBy('metric.window_key')
                ->orderBy('metric.strength')->orderBy('metric.id')->lazy(300);
        }
        $updates = [];
        $lastId = null;
        $peers = [];
        $timestamp = now()->toDateTimeString();
        foreach ($rows as $metric) {
            $average = $averages->get(implode('|', [$metric->metric_key, $metric->window_key, $metric->strength]));
            if ($average !== null && $lastId !== (int) $average->id) {
                $cached = Cache::get($this->peerKey((int) $average->id));
                if (! is_array($cached) || ($cached['source'] ?? null) !== $reference['source']
                    || ! is_array($cached['peers'] ?? null) || count($cached['peers']) !== (int) $average->rank_population
                    || ($cached['checksum'] ?? null) !== hash('sha256', serialize($cached['peers']))) {
                    throw new \RuntimeException('The retained league rank population is unavailable; retry reference preparation.');
                }
                $peers = $cached['peers'];
                $lastId = (int) $average->id;
            }
            $rank = $difference = $percentage = null;
            $known = $average !== null && $metric->measure_key === 'value' && $metric->value !== null
                && isset($peers[(int) $metric->entity_id]);
            if ($known) {
                [$value, $savedRank] = $peers[(int) $metric->entity_id];
                $rank = (float) $value === (float) $metric->value ? $savedRank : 1;
                if ((float) $value !== (float) $metric->value) {
                    foreach ($peers as $id => [$peerValue]) {
                        if ((int) $id !== (int) $metric->entity_id && (float) $peerValue > (float) $metric->value) {
                            $rank++;
                        }
                    }
                }
                $difference = (float) $metric->value - (float) $average->league_average;
                $percentage = (float) $average->league_average == 0.0 ? null : 100 * $difference / abs((float) $average->league_average);
            }
            $updates[] = [$foreignKey => $metric->{$foreignKey}, 'metric_key' => $metric->metric_key,
                'window_key' => $metric->window_key, 'strength' => $metric->strength, 'measure_key' => $metric->measure_key,
                'value' => $metric->value, 'league_average_id' => $known ? $average->id : null,
                'league_average' => $known ? $average->league_average : null, 'league_rank' => $rank,
                'rank_population' => $known ? $average->rank_population : null, 'signed_difference' => $difference,
                'absolute_difference' => $difference === null ? null : abs($difference), 'percentage_difference' => $percentage,
                'created_at' => $timestamp, 'updated_at' => $timestamp];
            if (count($updates) >= 300) {
                $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
                $updates = [];
            }
        }
        if ($updates !== []) {
            $this->writeComparisons($metricTable, $foreignKey, $updates, $isStopped);
        }

        return true;
    }

    /** Update comparison fields in place instead of clearing and round-tripping every metric through PHP. */
    private function attachGameComparisonsInDatabase(NhlPregameContextRun $run, NhlPregameContextRunDay $day, int $gameId, ?Closure $isStopped, array $types = ['team', 'player']): void
    {
        foreach ($types as $entityType) {
            $this->assertActive($isStopped);
            $contexts = 'nhl_'.$entityType.'_game_pregame_contexts';
            $metrics = 'nhl_'.$entityType.'_game_pregame_context_metrics';
            $foreignKey = $entityType.'_context_id';
            $entityKey = 'nhl_'.$entityType.'_id';
            DB::update("WITH comparisons AS (
                SELECT metric.id, average.id AS average_id, average.league_average,
                    average.rank_population, own_peer.entity_id AS peer_id,
                    CASE WHEN own_peer.value = metric.value THEN own_peer.league_rank
                        ELSE (SELECT COUNT(*) + 1 FROM nhl_pregame_context_league_peers peer
                            WHERE peer.league_average_id = average.id AND peer.value > metric.value
                                AND peer.entity_id <> context.{$entityKey}) END AS league_rank,
                    metric.value - average.league_average AS difference
                FROM {$metrics} metric
                JOIN {$contexts} context ON context.id = metric.{$foreignKey}
                LEFT JOIN nhl_pregame_context_league_averages average ON average.metric_key = metric.metric_key
                    AND average.window_key = metric.window_key AND average.strength = metric.strength
                    AND average.source_cutoff_at = context.source_cutoff_at
                    AND average.run_id = ? AND average.run_day_id = ? AND average.entity_type = ?
                    AND metric.measure_key = 'value' AND metric.value IS NOT NULL
                LEFT JOIN nhl_pregame_context_league_peers own_peer ON own_peer.league_average_id = average.id
                    AND own_peer.entity_id = context.{$entityKey}
                WHERE context.run_id = ? AND context.model_run_id IS NOT DISTINCT FROM ? AND context.nhl_game_id = ?
                    AND context.context_version = ?
            ) UPDATE {$metrics} metric SET
                league_average_id = CASE WHEN comparison.peer_id IS NOT NULL THEN comparison.average_id END,
                league_average = CASE WHEN comparison.peer_id IS NOT NULL THEN comparison.league_average END,
                league_rank = CASE WHEN comparison.peer_id IS NOT NULL THEN comparison.league_rank END,
                rank_population = CASE WHEN comparison.peer_id IS NOT NULL THEN comparison.rank_population END,
                signed_difference = CASE WHEN comparison.peer_id IS NOT NULL THEN comparison.difference END,
                absolute_difference = CASE WHEN comparison.peer_id IS NOT NULL THEN ABS(comparison.difference) END,
                percentage_difference = CASE WHEN comparison.peer_id IS NOT NULL
                    THEN 100 * comparison.difference / NULLIF(ABS(comparison.league_average), 0) END,
                updated_at = ?
            FROM comparisons comparison WHERE metric.id = comparison.id", [
                $run->id, $day->id, $entityType, $run->id, $run->model_run_id, $gameId,
                NhlPregameContextBuilder::VERSION, now()->toDateTimeString(),
            ]);
        }
    }

    /** Discard transient ranking references after every game for the date has committed. */
    public function releaseDayPeers(NhlPregameContextRunDay $day): void
    {
        DB::table('nhl_pregame_context_league_peers')->whereIn('league_average_id',
            DB::table('nhl_pregame_context_league_averages')->where('run_day_id', $day->id)->select('id'))->delete();
    }

    /** Delete a bounded peer page without holding the parent run lock during the expensive delete. */
    public function releaseDayPeerPage(NhlPregameContextRun $run, NhlPregameContextRunDay $day, ?Closure $isStopped = null): bool
    {
        $limit = max(1, (int) config('nhl-pregame.peer_cleanup_page_size', 10000));
        // The run/cutoff prefix reuses the existing average-group index; no schema change is needed.
        $averages = DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)
            ->where('run_day_id', $day->id)
            ->select('id');
        $page = DB::table('nhl_pregame_context_league_peers')->whereIn('league_average_id', $averages)
            ->limit($limit)->select(['league_average_id', 'entity_id']);

        return DB::transaction(function () use ($run, $day, $page, $limit, $isStopped): bool {
            $this->assertActive($isStopped);
            $deleted = DB::getDriverName() === 'pgsql'
                ? DB::delete('DELETE FROM nhl_pregame_context_league_peers AS peer USING ('.$page->toSql().') AS page '
                    .'WHERE peer.league_average_id = page.league_average_id AND peer.entity_id = page.entity_id', $page->getBindings())
                : DB::table('nhl_pregame_context_league_peers')->whereRaw('(league_average_id, entity_id) IN ('.$page->toSql().')', $page->getBindings())->delete();
            $owner = NhlPregameContextRun::query()->whereKey($run->id)
                ->lock(DB::getDriverName() === 'pgsql' ? 'for no key update' : true)->firstOrFail();
            if (! in_array($owner->status, ['running', 'pausing'], true)) {
                throw new NhlPregameContextRunStopped('Pregame work is no longer active.');
            }
            $this->assertActive($isStopped);
            app(NhlPregameContextOrchestrator::class)->clearDayTimeoutRetries($owner, $day->id, 'context');

            return $deleted === $limit;
        });
    }

    /** Obtain each distinct scheduled cutoff from run games, independently of saved context. */
    private function cutoffs(NhlPregameContextRun $run, NhlPregameContextRunDay $day): array
    {
        if (isset($day->source_recovery_game_id)) {
            $game = DB::table('nhl_games')->where('nhl_game_id', $day->source_recovery_game_id)->first();

            return $game === null ? [] : [$this->builder->contextGame($run, $game)];
        }
        return DB::table('nhl_games as game')->join('nhl_pregame_context_run_games as work', 'work.nhl_game_id', '=', 'game.nhl_game_id')
            ->where('work.run_id', $run->id)->whereDate('work.game_date', $day->game_date)
            ->when((bool) data_get($run->options, 'source_preflight', false),
                fn ($query) => $query->where(fn ($source) => $source
                    ->whereJsonLength('work.readiness->source_blockers', 0)->orWhereNull('work.readiness->source_blockers'))
                    ->where(fn ($source) => $source->whereNull('work.readiness->source_recovery->excluded_at_seed')
                        ->orWhere('work.readiness->source_recovery->excluded_at_seed', false)))
            ->where(fn ($query) => $query->whereNotNull('game.start_time_utc')
                ->orWhereIn('game.nhl_game_id', array_keys(data_get($run->options, 'prediction_evidence', []))))
            ->orderBy('game.start_time_utc')->orderBy('game.nhl_game_id')
            ->get(['game.nhl_game_id', 'game.season_id', 'game.game_date', 'game.start_time_utc'])
            ->map(fn (object $game): object => $this->builder->contextGame($run, $game))
            ->unique('start_time_utc')->values()->all();
    }

    /** Existing date populations remain frozen when a formerly excluded game becomes usable. */
    public function hasOriginalCutoffs(NhlPregameContextRun $run, NhlPregameContextRunDay $day): bool
    {
        return $this->cutoffs($run, $day) !== [];
    }

    /** Advance one repaired game's reference population without moving the original date cursor. */
    public function buildRecoveryAverages(NhlPregameContextRun $run, NhlPregameContextRunDay $day, int $gameId, ?Closure $isStopped = null): bool
    {
        $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('nhl_game_id', $gameId)->first();
        $readiness = json_decode($work->readiness ?? '{}', true);
        $recovery = $readiness['source_recovery'] ?? [];
        if (empty($recovery['pending']) || empty($recovery['token'])) {
            throw new NhlPregameContextRunStopped('The source recovery checkpoint is no longer active.');
        }
        $isolated = clone $day;
        $isolated->source_recovery_game_id = $gameId;
        $isolated->source_recovery_token = $recovery['token'];
        $isolated->league_cursor = $recovery['league']['cursor'] ?? 0;
        $isolated->league_entity_cursor = $recovery['league']['entity_cursor'] ?? 0;

        return $this->buildNextAverages($run, $isolated, $isStopped);
    }

    /**
     * Compare and advance either an original date checkpoint or a fenced game-recovery checkpoint.
     *
     * @param array<string,int> $values
     */
    private function advanceLeagueCheckpoint(NhlPregameContextRunDay $day, int $cursor, int $entityCursor, array $values, float $seconds = 0): int
    {
        if (! isset($day->source_recovery_game_id)) {
            if ($seconds > 0) {
                $values['league_seconds'] = DB::raw('league_seconds + '.$seconds);
            }

            return NhlPregameContextRunDay::query()->whereKey($day->id)->where('league_cursor', $cursor)
                ->where('league_entity_cursor', $entityCursor)->update($values);
        }
        $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $day->run_id)
            ->where('nhl_game_id', $day->source_recovery_game_id)->lockForUpdate()->first();
        $readiness = json_decode($work->readiness ?? '{}', true);
        $recovery = $readiness['source_recovery'] ?? [];
        $league = $recovery['league'] ?? [];
        if ($work === null || empty($recovery['pending']) || ($recovery['token'] ?? null) !== $day->source_recovery_token
            || (int) ($league['cursor'] ?? 0) !== $cursor || (int) ($league['entity_cursor'] ?? 0) !== $entityCursor) {
            return 0;
        }
        $readiness['source_recovery']['league'] = [
            ...$league,
            'cursor' => $values['league_cursor'] ?? $cursor,
            'entity_cursor' => $values['league_entity_cursor'] ?? $entityCursor,
            'seconds' => (float) ($league['seconds'] ?? 0) + $seconds,
            'progress' => $day->source_recovery_progress ?? ['stage' => 'histories',
                'entity' => $cursor % 2 === 0 ? 'team' : 'player', 'after_id' => $values['league_entity_cursor'] ?? $entityCursor,
                'updated_at' => now()->toIso8601String()],
        ];

        return DB::table('nhl_pregame_context_run_games')->where('id', $work->id)
            ->update(['readiness' => json_encode($readiness, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
    }

    /** Persist one bounded comparison page, preserving entity metric values and sample counts. */
    private function writeComparisons(string $table, string $foreignKey, array $rows, ?Closure $isStopped): void
    {
        $this->assertActive($isStopped);
        DB::table($table)->upsert($rows, [$foreignKey, 'metric_key', 'window_key', 'strength', 'measure_key'], [
            'league_average_id', 'league_average', 'league_rank', 'rank_population', 'signed_difference',
            'absolute_difference', 'percentage_difference', 'updated_at',
        ]);
    }

    /** Check cancellation between bounded units instead of querying cancellation per metric row. */
    private function assertActive(?Closure $isStopped): void
    {
        if ($isStopped !== null && $isStopped()) {
            throw new NhlPregameContextRunStopped('The Pregame context run was stopped.');
        }
    }
}
