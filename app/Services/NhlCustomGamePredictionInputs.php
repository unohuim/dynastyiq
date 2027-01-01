<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlExpectedGoalsModel;
use App\Models\NhlModelRun;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Bounded historical result reader and chronological, model-owned custom-engine input builder. */
class NhlCustomGamePredictionInputs
{
    private array $filter = [];

    private array $metadata = [];

    private array $train = [];

    private array $seasons = [];

    private array $recent = [];

    private array $league = [];

    /** Frozen strength-specific Train profile references, shared by checkpoint and replay paths. */
    private array $conversionReferences = [];

    private array $teamTrain = [];

    /** Retained EV Train counts for every team's skaters, independent of the selected lineup. */
    private array $teamTrainBuckets = [];

    private array $teamSeason = [];

    private array $teamRecent = [];

    /** Prior-season PK attempts allowed during PP, pooled by opponent for bounded defense history. */
    private array $pkDefenseSeasons = [];

    private array $trainOpponents = [];

    private array $pastAllowances = [];

    private array $allowanceSources = [];

    private string $bucketExpression = '';

    private array $forecastWork = [];

    private ?array $forecastPlayerIds = null;

    private bool $useSavedPlayerAggregates = false;

    /** Source cutoffs keep future fallback bucket counts aligned with saved totals. */
    private array $forecastPlayerCutoffs = [];

    /** Players lacking a same-season snapshot retain the existing chronological fallback ladder. */
    private array $forecastRawPlayers = [];

    /** Batched latest committed source rows for an operational slate cutoff. */
    private array $futureSnapshots = [];

    private ?int $durableBuildId = null;

    private bool $preparedReading = false;

    /** Published identities observed for this worker delivery; never a serialized source cache. */
    private array $durableSources = [];

    private array $preparedConfidence = [];

    private array $preparedGoalieConfidence = [];

    /** Export existing accumulators as partitionable data, never one serialized reader object.
     * @return array<string,mixed>
     */
    public function checkpointState(): array
    {
        $state = array_intersect_key(get_object_vars($this), get_class_vars(self::class));
        unset($state['durableSources']);
        if ($this->durableBuildId !== null && ($this->forecastWork['targets'] ?? null) === []) {
            // Each completed game already owns its immutable allowance component.
            unset($state['pastAllowances'], $state['allowanceSources']);
        }
        if (($state['forecastWork']['defense'] ?? null) instanceof NhlCustomGameDefense) {
            $state['forecastWork']['defense'] = $state['forecastWork']['defense']->checkpointState();
        }

        return $state;
    }

    /** Restore accumulated counts/cursors without replaying completed history.
     * @param  array<string,mixed>  $state
     */
    public function restoreCheckpointState(array $state): void
    {
        foreach (['history', 'training', 'targets', 'historical_games'] as $key) {
            if (isset($state['forecastWork'][$key])) {
                $state['forecastWork'][$key] = array_map(fn ($row): object => (object) $row, $state['forecastWork'][$key]);
            }
        }
        if (is_array($state['forecastWork']['defense'] ?? null)) {
            $defense = new NhlCustomGameDefense;
            $defense->restoreCheckpointState($state['forecastWork']['defense']);
            $state['forecastWork']['defense'] = $defense;
        }
        if (($state['forecastWork'] ?? []) !== []) {
            $state['forecastWork']['contexts'] ??= [];
        }
        foreach (array_intersect_key($state, get_class_vars(self::class)) as $field => $value) {
            $this->{$field} = $value;
        }
    }

    /** Begin worker-only preparation using the existing equations and an optional committed predecessor. */
    public function beginDurablePreparation(int $buildId, int $modelId, string $season, string $cutoff, ?array $state = null): void
    {
        if ($state === null) {
            $this->prepare($modelId, $season);
            $defense = new NhlCustomGameDefense;
            $defense->beginFit();
        } else {
            $this->restoreCheckpointState($state);
            $defense = $this->forecastWork['defense'];
        }
        $this->durableBuildId = $buildId;
        $this->preparedReading = false;
        $this->useSavedPlayerAggregates = false;
        $this->forecastPlayerIds = null;
        $this->forecastPlayerCutoffs = $this->forecastRawPlayers = $this->futureSnapshots = [];
        $this->metadata['as_of'] = $cutoff;
        $this->metadata['prediction_season'] = $season;
        $after = $state['metadata']['prepared_history_cursor'] ?? null;
        $history = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('season_id', '>=', min($this->metadata['train_seasons']))->where('season_id', '<=', $season)
            ->where('start_time_utc', '<', $cutoff)
            ->when($after !== null, fn ($query) => $query->where(fn ($cursor) => $cursor
                ->where('start_time_utc', '>', $after[0])->orWhere(fn ($tie) => $tie
                ->where('start_time_utc', $after[0])->where('nhl_game_id', '>', $after[1]))))
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get()->all();
        $this->forecastWork = ['phase' => $state === null ? 'collect' : 'history', 'cursor' => 0,
            'defense' => $defense, 'history' => $history, 'historical_games' => [],
            'training' => $state === null ? array_values(array_filter($history,
                fn ($game): bool => in_array((string) $game->season_id, $this->metadata['train_seasons'], true))) : [],
            'targets' => [], 'lineups' => [], 'contexts' => [], 'inputs' => [], 'errors' => [],
            'history_sources' => $state['forecastWork']['history_sources'] ?? []];
    }

    /**
     * Reconcile a mutable draft against published per-game identities without discarding collected facts.
     *
     * @param array<int,array{game:object,fit:string,history:string,pending:bool,revision:string}> $sources
     * @return bool Whether dependent histories/diagnostics were reset.
     */
    public function reconcileDurableSources(int $buildId, bool $reference, array $sources, bool $fitReady = false, bool $historyCompatible = true): bool
    {
        $this->durableBuildId = $buildId;
        $this->durableSources = $sources;
        $work = &$this->forecastWork;
        $work['durable_reference'] = $reference;
        $work['collected_train'] ??= [];
        $work['fit_sources'] ??= [];
        $work['history_sources'] ??= [];
        $training = array_filter($sources, fn ($row): bool => in_array((string) $row['game']->season_id, $this->metadata['train_seasons'], true));
        if (! in_array($work['phase'], ['reduce', 'fit'], true)) {
            $work['training'] = array_values(array_map(fn ($row): object => $row['game'], $training));
        }
        $work['collected_train'] = array_intersect_key($work['collected_train'], $training);
        $fitSources = array_map(fn ($row): string => $row['fit'], $training);
        $reset = false;
        if (! isset($work['reconciliation_version'])) {
            $work['reconciliation_version'] = 1;
            if ($reference && $fitReady) {
                $work['collected_train'] = $work['fit_sources'] = $fitSources;
            } elseif ($reference) {
                // Legacy partial aggregates have no per-game proof. Reuse their immutable game facts.
                $work['phase'] = 'collect';
                $work['cursor'] = 0;
            }
            if (($fitReady || ! $reference) && $work['history_sources'] === []) {
                if (! $historyCompatible) {
                    $this->resetDurableHistory();
                    $work = &$this->forecastWork;
                    $work['history_replays'] = (int) ($work['history_replays'] ?? 0) + 1;
                    $reset = true;
                } else {
                    $boundary = $this->metadata['prepared_history_cursor'] ?? null;
                    foreach ($sources as $id => $source) {
                        if ($boundary !== null && [(string) $source['game']->start_time_utc, $id] <= $boundary) {
                            $work['history_sources'][$id] = $source['history'];
                        }
                    }
                }
            }
        }
        $fitChanged = $reference && $work['fit_sources'] !== [] && $work['fit_sources'] !== $fitSources;
        $historyChanged = false;
        $affected = [];
        foreach ($work['history_sources'] as $id => $hash) {
            if (! isset($sources[$id]) || $sources[$id]['history'] !== $hash) {
                $historyChanged = true;
                $affected[(int) $id] = true;
            }
        }
        // A late imported earlier game also changes every subsequent chronological window.
        $boundary = $this->metadata['prepared_history_cursor'] ?? null;
        foreach ($sources as $id => $source) {
            if ($boundary !== null && ! isset($work['history_sources'][$id])
                && [(string) $source['game']->start_time_utc, $id] <= $boundary) {
                $historyChanged = true;
                $affected[(int) $id] = true;
            }
        }
        if (($historyChanged || $fitChanged) && ! in_array($work['phase'], ['collect', 'reduce', 'fit'], true)) {
            if ($fitChanged) {
                foreach ($work['fit_sources'] as $gameId => $hash) {
                    if (($fitSources[$gameId] ?? null) !== $hash) {
                        $affected[(int) $gameId] = true;
                    }
                }
                foreach ($fitSources as $gameId => $hash) {
                    if (! isset($work['fit_sources'][$gameId])) {
                        $affected[(int) $gameId] = true;
                    }
                }
            }
            $before = null;
            foreach (array_keys($affected) as $gameId) {
                $game = $sources[$gameId]['game'] ?? DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
                $oldTime = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $buildId)
                    ->where('role', 'history_global')->where('source_game_id', $gameId)->value('boundary');
                $time = $game->start_time_utc ?? $oldTime;
                if ($time === null) {
                    throw new DomainException('A changed historical game lacks the ordering needed for safe replay.');
                }
                $time = $oldTime === null ? $time : min($time, $oldTime);
                $point = [(string) $time, (int) $gameId];
                $before = $before === null || $point < $before ? $point : $before;
            }
            $this->resetDurableHistory($before, $fitChanged);
            $work = &$this->forecastWork;
            $work['history_rewind'] = ['source_game_ids' => array_keys($affected),
                'resume_boundary' => $this->metadata['prepared_history_cursor'] ?? null, 'fit_changed' => $fitChanged];
            $work['history_replays'] = (int) ($work['history_replays'] ?? 0) + 1;
            if ($fitChanged) {
                $work['phase'] = 'collect';
                $work['cursor'] = count($work['collected_train']);
            }
            $reset = true;
        }
        if ($work['phase'] === 'history' || $work['phase'] === 'complete') {
            $remaining = array_filter($sources, fn ($row, $id): bool => ! isset($work['history_sources'][$id]), ARRAY_FILTER_USE_BOTH);
            $work['history'] = array_values(array_map(fn ($row): object => $row['game'], $remaining));
            $work['cursor'] = 0;
            if ($remaining !== []) {
                $work['phase'] = 'history';
            }
        }

        return $reset;
    }

    /** A fit is reusable only while its complete recorded Train manifest still matches published inputs. */
    public function durableFitCurrent(): bool
    {
        if (! ($this->forecastWork['durable_reference'] ?? false)) {
            return true;
        }
        $train = array_filter($this->durableSources, fn ($row): bool => in_array((string) $row['game']->season_id, $this->metadata['train_seasons'], true));

        return ! array_filter($train, fn ($row): bool => $row['pending'])
            && ($this->forecastWork['fit_sources'] ?? []) === array_map(fn ($row): string => $row['fit'], $train);
    }

    /** Restore a compact seed or a verified immutable parent without copying its entire checkpoint. */
    private function durableHistorySeed(): array
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        $seed = $storage->get($this->durableBuildId, 'history_seed', 'base');
        if (! isset($seed['base_build_id'])) {
            return $seed;
        }
        $base = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($seed['base_build_id']);
        if ($base === null || $base->stale || $base->status !== 'prepared' || $base->checkpoint === null) {
            throw new DomainException('The chronological replay seed is no longer a verified prepared reference.');
        }

        return $storage->state((int) $base->id, json_decode($base->checkpoint, true, flags: JSON_THROW_ON_ERROR));
    }

    /** Restore only dependent chronological state; immutable game facts and Train contributions remain owned. */
    private function resetDurableHistory(?array $before = null, bool $fitChanged = false): void
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        $seed = $before === null || $fitChanged ? null : $storage->historyCheckpointBefore((int) $this->durableBuildId,
            $this->durableSources, $this->forecastWork['fit_sources'] ?? [], $before);
        $restoredPrefix = $seed !== null;
        $seed ??= $this->durableHistorySeed();
        $work = $this->forecastWork;
        $defense = $work['defense'];
        $id = $this->durableBuildId;
        $sources = $this->durableSources;
        $this->restoreCheckpointState($seed);
        $this->durableBuildId = $id;
        $this->durableSources = $sources;
        $this->forecastWork = $work;
        $this->forecastWork['defense'] = $defense;
        $this->metadata['defense_fit'] = $defense->snapshot();
        $this->forecastWork['phase'] = 'history';
        $this->forecastWork['cursor'] = 0;
        $this->forecastWork['history_sources'] = $seed['forecastWork']['history_sources'] ?? [];
        if (! ($work['durable_reference'] ?? false) && $this->forecastWork['history_sources'] === []) {
            $boundary = $seed['metadata']['prepared_history_cursor'] ?? null;
            foreach ($sources as $gameId => $source) {
                if ($boundary !== null && [(string) $source['game']->start_time_utc, $gameId] <= $boundary) {
                    $this->forecastWork['history_sources'][$gameId] = $source['history'];
                }
            }
        }
        if (! $restoredPrefix) {
            unset($this->metadata['source_quality_gaps']);
        }
        DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)
            ->whereIn('role', ['player_history', 'history_global', 'game_allowance', 'history_checkpoint'])
            ->when($before !== null, fn ($q) => $q->where(fn ($range) => $range->where('boundary', '>', $before[0])
                ->orWhere(fn ($tie) => $tie->where('boundary', $before[0])->whereRaw('COALESCE(source_game_id, entity_id) >= ?', [$before[1]]))))
            ->delete();
    }

    /** Collect verified games independently, then reduce their retained contributions in canonical order. */
    private function advanceDurableCollection(int $size): void
    {
        $work = &$this->forecastWork;
        $storage = app(NhlPreparedPredictionStorage::class);
        $pending = $page = [];
        $stored = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $this->durableBuildId)
            ->where('role', 'train_contribution')->where('part', 0)->pluck('entity_id')->flip()->all();
        foreach ($work['training'] as $game) {
            $id = (int) $game->nhl_game_id;
            $source = $this->durableSources[$id];
            if ($source['pending']) {
                $pending[] = $id;
            } elseif ((($work['collected_train'][$id] ?? null) !== $source['fit'] || ! isset($stored[$id])) && count($page) < $size) {
                $page[] = $game;
            }
        }
        if ($page !== []) {
            $records = array_values(iterator_to_array($this->trainingDefenseRecords($page), false));
            $versions = app(NhlPreparedPredictionInputs::class)->sourceVersions($this->durableBuildId, array_column($page, 'nhl_game_id'));
            $writes = [];
            foreach ($page as $index => $game) {
                $id = (int) $game->nhl_game_id;
                if ($versions[$id]['pending'] ?? true) {
                    throw new \App\Exceptions\NhlPreparedSourcePending($id);
                }
                $work['collected_train'][$id] = $versions[$id]['fit'];
                $stored[$id] = true;
                $this->durableSources[$id] = $versions[$id];
                $writes[] = ['slot' => 'train:'.$id, 'value' => ['fit' => $versions[$id]['fit'], 'revision' => $versions[$id]['revision'],
                    'records' => array_slice($records, $index * 2, 2)], 'entity' => $id,
                    'boundary' => (string) $game->start_time_utc, 'source_game' => $id];
                $work['consumed_source_game_ids'][] = $id;
            }
            $storage->putMany($this->durableBuildId, 'train_contribution', $writes);
        }
        $current = [];
        foreach ($work['training'] as $game) {
            $id = (int) $game->nhl_game_id;
            if (isset($stored[$id]) && ($work['collected_train'][$id] ?? null) === $this->durableSources[$id]['fit'] && ! $this->durableSources[$id]['pending']) {
                $current[$id] = $work['collected_train'][$id];
            }
        }
        $work['cursor'] = count($current);
        if (count($current) === count($work['training'])) {
            $work['fit_sources'] = $current;
            $work['defense']->beginFit();
            $work['fit_rebuilds'] = (int) ($work['fit_rebuilds'] ?? 0) + 1;
            $work['phase'] = 'reduce';
            $work['cursor'] = 0;
        } elseif ($page === []) {
            $work['waiting_source_game_ids'] = $pending;
        }
    }

    /** Reduce retained game contributions using the existing order and equations; no historical source scan. */
    private function advanceDurableReduction(int $size): void
    {
        $work = &$this->forecastWork;
        $page = array_slice($work['training'], $work['cursor'], $size);
        $requests = [];
        foreach ($page as $game) {
            $requests[$game->nhl_game_id] = ['build_id' => $this->durableBuildId, 'role' => 'train_contribution',
                'slot' => hash('sha256', 'train:'.$game->nhl_game_id)];
        }
        $records = app(NhlPreparedPredictionStorage::class)->many($requests);
        foreach ($page as $game) {
            $record = $records[$game->nhl_game_id];
            if ($record['fit'] !== $work['fit_sources'][$game->nhl_game_id]) {
                throw new DomainException('Retained Train contribution revision does not match its fit manifest.');
            }
            $work['defense']->collectFit($record['records']);
        }
        $work['cursor'] += count($page);
        if ($work['cursor'] >= count($work['training'])) {
            $work['phase'] = 'fit';
            $work['cursor'] = 0;
        }
    }

    /** Refresh conversion/confidence provenance while retaining a separately matched Train fit. */
    public function refreshDurableReference(int $modelId, string $season): void
    {
        $previous = $this->metadata;
        $this->prepare($modelId, $season);
        $this->metadata = array_replace($previous, $this->metadata);
        $this->preparedConfidence = $this->preparedGoalieConfidence = [];
    }

    /** Reuse a matching fitted defense without carrying corrected accumulated player/team history. */
    public function fitOnlyCheckpointState(): array
    {
        $state = (new self)->checkpointState();
        foreach (['filter', 'bucketExpression', 'conversionReferences'] as $key) {
            $state[$key] = $this->{$key};
        }
        $state['metadata'] = array_diff_key($this->metadata,
            ['prepared_history_cursor' => true, 'latest_result_date' => true, 'source_quality_gaps' => true]);
        $state['forecastWork'] = ['defense' => $this->forecastWork['defense']->checkpointState()];

        return $state;
    }

    /** Compact immutable player history at an actual appearance boundary, separate from frozen Train. */
    public function durablePlayerState(int $id): array
    {
        $seasons = [];
        foreach ($this->seasons as $season => $players) {
            if (! in_array((string) $season, $this->metadata['train_seasons'], true) && isset($players[$id])) {
                $seasons[$season] = $players[$id];
            }
        }

        return ['seasons' => $seasons, 'recent' => $this->recent[$id] ?? []];
    }

    /** Expose saved past-opponent values to the durable writer without recalculating them. */
    public function durableAllowance(int $gameId): array
    {
        return ['values' => $this->pastAllowances[$gameId], 'sources' => $this->allowanceSources[$gameId] ?? []];
    }

    /** Compare a retained vocabulary's actual input values with a corrected game's current sources. */
    public function retainedFactsMatch(object $game, array $facts): bool
    {
        return $this->rawRecords([$game])[(int) $game->nhl_game_id] == $facts;
    }

    /** Prepare missing unread game facts inside the explicitly requested Pregame recovery only. */
    public function canonicalGameFacts(array $games): array
    {
        return $this->rawRecords($games);
    }

    /** Reconstruct committed accumulators from immutable facts using the adopted equations only. */
    public function advanceRetainedGame(object $game, array $record, string $history): void
    {
        $id = (int) $game->nhl_game_id;
        $this->pastAllowances[$id] = $this->allowances($game, $this->forecastWork['defense']);
        $this->advance($game, $record, in_array((string) $game->season_id, $this->metadata['train_seasons'], true));
        $this->forecastWork['history_sources'][$id] = $history;
        $this->metadata['prepared_history_cursor'] = [(string) $game->start_time_utc, $id];
        $this->metadata['latest_result_date'] = (string) $game->game_date;
    }

    /** Retained per-game allowances are no longer needed in the reconstruction's transient memory. */
    public function releaseRetainedAllowances(): void
    {
        $this->pastAllowances = $this->allowanceSources = [];
    }

    /** Share chronological team/league state at an actual source boundary, never a later target outcome. */
    public function durableGlobalState(): array
    {
        return ['teamSeason' => $this->teamSeason, 'teamRecent' => $this->teamRecent,
            'pkDefenseSeasons' => $this->pkDefenseSeasons,
            'metadata' => array_intersect_key($this->metadata, array_flip(['prepared_history_cursor', 'latest_result_date']))];
    }

    /** Resolve a current lineup from committed history; this method never advances historical games. */
    public function preparedPredictionInput(
        object $game,
        array $record,
        string $cutoff,
        int $referenceId,
        NhlPreparedPredictionInputs $prepared,
        ?string $historicalCutoff = null,
        bool $allowEmptyTeams = false
    ): array {
        $this->durableBuildId = null;
        $this->preparedReading = true;
        $this->useSavedPlayerAggregates = true;
        $asOf = CarbonImmutable::parse($cutoff, 'UTC');
        [$contexts, $fallback] = $this->preparedContexts((int) $this->metadata['model_id'], $game, $record, $asOf);
        $game->future_context_fallback = $fallback;
        $game->prediction_cutoff_at = $fallback ? $asOf->format('Y-m-d H:i:s')
            : (string) $contexts['teams'][$game->nhl_game_id][$game->away_team_id]->source_cutoff_at;
        $cutoffs = [];
        foreach (array_keys($record['players']) as $id) {
            $cutoffs[$id] = isset($this->forecastPlayerCutoffs[$id])
                ? CarbonImmutable::createFromTimestampUTC($this->forecastPlayerCutoffs[$id])->toDateTimeString()
                : ($historicalCutoff ?? $cutoff);
            if ($historicalCutoff !== null) {
                $cutoffs[$id] = min($cutoffs[$id], $historicalCutoff);
            }
        }
        $prepared->primePlayerHistories($referenceId, $cutoffs);
        $referenceGames = [];
        foreach ($record['players'] as $id => $player) {
            $history = $prepared->playerHistory($referenceId, (int) $id, $cutoffs[$id]);
            if ($history !== null) {
                foreach (array_keys($this->seasons) as $season) {
                    if (! in_array((string) $season, $this->metadata['train_seasons'], true)) {
                        unset($this->seasons[$season][$id]);
                    }
                }
                foreach ($history['seasons'] as $season => $values) {
                    $this->seasons[$season][$id] = $values;
                }
                $this->recent[$id] = $history['recent'];
            } else {
                $this->forecastRawPlayers[$id] = true;
            }
            foreach (array_slice($this->recent[$id] ?? [], -10) as $appearance) {
                $referenceGames[(int) $appearance['game_id']] = true;
            }
        }
        $prepared->primeHistoricalAllowances($referenceId, array_keys($referenceGames));
        foreach (array_keys($referenceGames) as $id) {
            $allowance = $prepared->historicalAllowance($referenceId, $id);
            if ($allowance !== null) {
                $this->pastAllowances[$id] = $allowance['values'];
                $this->allowanceSources[$id] = $allowance['sources'];
            }
        }
        $this->metadata['context_mode'] = $fallback ? 'latest_available' : 'exact_game';
        $this->metadata['as_of'] = $cutoff;
        $this->metadata['context_run_ids'] = collect($contexts['teams'][$game->nhl_game_id])->pluck('run_id')->filter()->unique()->values()->all();

        return $this->input($game, $record, $contexts, $this->allowances($game, $this->forecastWork['defense']),
            $this->forecastWork['defense'], true, $allowEmptyTeams);
    }

    /** Select committed context for the full roster without replaying its historical aggregates. */
    public function preparedContextFreshness(int $modelId, object $game, array $record, string $cutoff): array
    {
        [$contexts, $fallback] = $this->preparedContexts($modelId, $game, $record, CarbonImmutable::parse($cutoff, 'UTC'));

        return ['context_source_date' => $this->contextSourceDate($game, $record, $contexts),
            'context_refresh_needed' => $fallback, 'context_mode' => $fallback ? 'latest_available' : 'exact_game',
            'context_run_ids' => collect($contexts['teams'][$game->nhl_game_id])->pluck('run_id')->filter()->unique()->values()->all()];
    }

    /** Share exact/fallback selection between numeric assembly and publication provenance. */
    private function preparedContexts(int $modelId, object $game, array $record, CarbonImmutable $asOf): array
    {
        $this->metadata['model_id'] = $modelId;
        $this->forecastPlayerCutoffs = $this->forecastRawPlayers = [];
        $this->loadFutureSnapshots($modelId, [$game], [$game->nhl_game_id => $record], $asOf);
        try {
            return [$this->storedPredictionContexts($game, $record, $asOf), false];
        } catch (DomainException) {
            return [$this->futurePredictionContexts($game, $record, $asOf), true];
        }
    }

    /** Derive the oldest selected saved-context date using the same rules as numeric input assembly. */
    private function contextSourceDate(object $game, array $record, array $contexts): ?string
    {
        return collect($contexts['teams'][$game->nhl_game_id] ?? [])
            ->concat(collect(array_intersect_key($contexts['players'][$game->nhl_game_id] ?? [], $record['players']))
                ->reject(fn ($row, $id): bool => isset($this->forecastRawPlayers[$id])))
            ->filter(fn ($row): bool => $row->id !== null && ! empty($row->game_date))
            ->map(fn ($row): string => min(
                CarbonImmutable::parse($row->game_date)->toDateString(),
                CarbonImmutable::parse($row->source_cutoff_at, 'UTC')->setTimezone('America/Toronto')->toDateString(),
            ))->min() ?? $this->metadata['latest_result_date'] ?? null;
    }

    /** Build individual confidence evidence once beside the matching frozen reference revision. */
    public function prepareConfidenceEvidence(int $afterId = 0, int $limit = 25): array
    {
        $limit = max(1, min(50, $limit));
        $rows = DB::table('players')->where('nhl_id', '>', $afterId)->orderBy('nhl_id')->limit($limit + 1)
            ->get(['nhl_id', 'is_goalie', 'position', 'pos_type']);
        $ids = $rows->take($limit);
        $confidence = app(NhlSatModelPredictionService::class);
        $isGoalie = fn ($row): bool => $row->is_goalie || $row->position === 'G' || $row->pos_type === 'G';
        $this->preparedConfidence += $confidence->confidenceScores($this->metadata['model_id'],
            $ids->reject($isGoalie)->pluck('nhl_id')->map('intval')->all())->all();
        $this->preparedGoalieConfidence += $confidence->goalieConfidenceBuckets($this->metadata['model_id'],
            $ids->filter($isGoalie)->pluck('nhl_id')->map('intval')->all(), $this->filter['keys']);

        return ['cursor' => (int) ($ids->last()->nhl_id ?? $afterId), 'processed' => $ids->count(), 'complete' => $rows->count() <= $limit];
    }

    /** Resolve an existing common cutoff before selecting a durable population, without hashing history. */
    public function preparedContextBoundary(int $modelId, object $game, array $record, CarbonImmutable $asOf): string
    {
        $this->metadata['model_id'] = $modelId;
        try {
            $contexts = $this->storedPredictionContexts($game, $record, $asOf);

            return (string) $contexts['teams'][$game->nhl_game_id][$game->away_team_id]->source_cutoff_at;
        } catch (DomainException) {
            return $asOf->toDateTimeString();
        }
    }

    /** Resolve one model universe and freeze its Train bucket mapping before reading Test. */
    public function prepare(int $modelId, ?string $predictionSeason = null): array
    {
        $this->forecastPlayerCutoffs = $this->forecastRawPlayers = [];
        $model = NhlModelRun::query()->findOrFail($modelId);
        $training = array_map('strval', (array) $model->train_season_ids);
        $season = $predictionSeason ?? $model->target_season_id;
        if ($predictionSeason !== null && $model->status !== NhlModelRun::STATUS_COMPLETE) {
            throw new DomainException('Requested-date prediction requires a complete SAT model.');
        }
        if ($model->model_family !== 'sat' || ! $season || $training === []) {
            throw new DomainException('A SAT model with explicit Train and Test seasons is required.');
        }
        sort($training);
        $reference = config('nhl-custom-prediction.reference_train_seasons');
        if (! is_array($reference)) {
            throw new DomainException('Load the new custom prediction configuration before preparing inputs.');
        }
        sort($reference);
        if (($predictionSeason === null && $training !== $reference) || max($training) >= (string) $season) {
            throw new DomainException('The frozen v1 coefficients require the documented 2022-23 through 2024-25 Train seasons.');
        }
        $run = DB::table('nhl_pregame_context_runs')->where('model_run_id', $modelId)
            ->where('status', 'completed')->orderByDesc('id')->first();
        if (! $run && $predictionSeason === null) {
            throw new DomainException('Build the model-owned pregame context before running custom predictions.');
        }
        if ($predictionSeason === null && DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->whereNull('start_time_utc')->exists()) {
            throw new DomainException('Repair Test games without a scheduled start cutoff before replaying.');
        }
        $this->filter = app(NhlPregameContextBuilder::class)->evaluationBucketFilter($modelId, $training);
        if ($this->filter['keys'] === []) {
            throw new DomainException('The model has no retained Train-confidence >= 0.50 buckets.');
        }
        $bucketModel = new \App\Models\NhlExpectedGoalsModel(['feature_config' => $this->filter['feature_config']]);
        $this->bucketExpression = app(NhlSatModelEntityProfileBuilder::class)->modelBucketKeySql($bucketModel, 'f');
        $this->conversionReferences = $this->profileConversionReferences($model, $training);
        $this->metadata = ['model_id' => $modelId, 'model_name' => $model->name,
            'train_seasons' => $training, 'test_season' => (string) $model->target_season_id,
            'prediction_season' => $predictionSeason,
            'coefficient_reference_train_seasons' => $reference,
            'coefficients_transferred' => $training !== $reference,
            'context_version' => NhlPregameContextBuilder::VERSION, 'context_run_id' => $run?->id,
            'bucket_filter' => $this->filter,
            'conversion_profile_sources' => $this->conversionReferences['provenance']];

        return $this->metadata;
    }

    /** Compact source identity invalidates prepared inputs after evaluation or skater-profile publication. */
    public static function conversionProfileIdentity(NhlModelRun $model): array
    {
        return [
            'freshness' => data_get($model->metrics, 'profile_freshness.skater_offense'),
            'active_build' => in_array('skater_offense', data_get($model->metrics, 'profile_build.profile_types', []), true)
                ? array_intersect_key(data_get($model->metrics, 'profile_build', []), array_flip(['id', 'status'])) : null,
            'evaluations' => NhlExpectedGoalsModel::query()->where('model_run_id', $model->id)
                ->whereIn('prediction_target', ['shot_on_goal', 'goal'])->whereNotNull('trained_at')
                ->orderBy('id')->get()->map(fn (NhlExpectedGoalsModel $evaluation): array => NhlSatModelEntityProfileBuilder::probabilitySources($evaluation, null)['sat'])->all(),
        ];
    }

    /**
     * Pool committed offensive Train profiles once; unavailable or stale sources preserve raw fallback.
     *
     * @param  array<int, string>  $training
     * @return array<string, mixed>
     */
    private function profileConversionReferences(NhlModelRun $model, array $training): array
    {
        $identity = self::conversionProfileIdentity($model);
        $unavailable = static fn (string $reason): array => ['buckets' => [], 'strengths' => [],
            'provenance' => ['source' => 'raw_train_fallback', 'reason' => $reason, 'identity' => $identity]];
        $freshness = $identity['freshness'];
        if ($identity['active_build'] !== null && ($identity['active_build']['status'] ?? null) !== 'complete') {
            return $unavailable('skater_profile_build_not_complete');
        }
        if (! is_array($freshness) || ($freshness['outdated'] ?? true) !== false
            || empty($freshness['build_id']) || empty($freshness['profiled_at'])) {
            return $unavailable('missing_or_stale_skater_profiles');
        }
        $sat = NhlExpectedGoalsModel::query()->where('model_run_id', $model->id)
            ->where('prediction_target', 'shot_on_goal')->whereNotNull('trained_at')
            ->find($this->filter['sat_model_id']);
        $models = NhlExpectedGoalsModel::query()->where('model_run_id', $model->id)
            ->where('prediction_target', 'goal')->whereNotNull('trained_at')->whereHas('buckets')
            ->orderByDesc('trained_at')->orderByDesc('id')->get();
        $version = $model->model_version.'__run_'.$model->id;
        $metadataMatches = static fn (NhlExpectedGoalsModel $candidate): bool => data_get($candidate->feature_config, 'sample_mode') === 'sog'
            && in_array(data_get($candidate->feature_config, 'workflow_action'), [null, 'eval_sog'], true);
        $sog = $models->first(fn ($candidate): bool => $candidate->version === $version && $metadataMatches($candidate))
            ?? $models->first($metadataMatches)
            ?? $models->first(fn ($candidate): bool => $candidate->version === $version)
            ?? $models->first();
        if ($sat === null || $sog === null) {
            return $unavailable('missing_evaluated_models');
        }
        $sources = NhlSatModelEntityProfileBuilder::probabilitySources($sat, $sog);
        if (($freshness['probability_sources'] ?? null) != $sources) {
            return $unavailable('evaluation_revision_mismatch');
        }
        $totals = [];
        $invalid = false;
        DB::table('nhl_sat_model_entity_profile_buckets')->where('model_run_id', $model->id)
            ->where('profile_type', 'skater_offense')->where('game_type', 2)
            ->whereIn('strength', ['ev', 'pp', 'pk'])->whereIn('matched_bucket_key', $this->filter['keys'])
            ->chunkById(500, function ($rows) use (&$totals, &$invalid, $training, $sat, $sog, $sources): bool {
                foreach ($rows as $row) {
                    $seasons = json_decode($row->source_season_ids, true);
                    if (is_array($seasons)) {
                        $seasons = array_map('strval', $seasons);
                        sort($seasons);
                    }
                    $metadata = json_decode($row->metadata ?? '{}', true);
                    if ($seasons !== $training || (int) $row->sat_expected_goals_model_id !== (int) $sat->id
                        || (int) $row->sog_expected_goals_model_id !== (int) $sog->id
                        || ($metadata['probability_sources'] ?? null) != $sources || $row->profiled_at === null) {
                        $invalid = true;

                        return false;
                    }
                    foreach (['source_sat', 'source_sog', 'expected_sog', 'expected_goals'] as $field) {
                        if (! is_numeric($row->{$field}) || ! is_finite((float) $row->{$field}) || $row->{$field} < 0) {
                            $invalid = true;

                            return false;
                        }
                    }
                    // Expected sums are rounded to four decimals in the profile writer.
                    if ($row->source_sog > $row->source_sat || $row->expected_sog > $row->source_sat + 0.0001
                        || $row->expected_goals > $row->source_sog + 0.0001) {
                        $invalid = true;

                        return false;
                    }
                    $lane = strtoupper($row->strength);
                    foreach (['source_sat', 'source_sog', 'expected_sog', 'expected_goals'] as $field) {
                        $totals[$lane][$row->matched_bucket_key][$field] =
                            ($totals[$lane][$row->matched_bucket_key][$field] ?? 0) + (float) $row->{$field};
                    }
                }

                return true;
            });
        if (self::conversionProfileIdentity($model->fresh()) !== $identity) {
            return $unavailable('profile_sources_changed_during_load');
        }
        if ($invalid) {
            return $unavailable('profile_row_provenance_or_counts_mismatch');
        }
        if ($totals === []) {
            return $unavailable('missing_strength_profile_rows');
        }
        $references = ['buckets' => $totals, 'strengths' => [], 'provenance' => [
            'source' => 'smoothed_train_profiles', 'identity' => $identity, 'probability_sources' => $sources,
            'train_seasons' => $training, 'profile_type' => 'skater_offense']];
        foreach ($totals as $lane => $buckets) {
            foreach (['source_sat', 'source_sog', 'expected_sog', 'expected_goals'] as $field) {
                $references['strengths'][$lane][$field] = array_sum(array_column($buckets, $field));
            }
        }

        return $references;
    }

    /** Predict any scheduled state from prior results and supplied or anticipated lineup identities. */
    public function forecasts(int $modelId, string $date, array $lineups = [], ?Closure $progress = null): Generator
    {
        $this->useSavedPlayerAggregates = false;
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            || ! CarbonImmutable::hasFormatWithModifiers($date, 'Y-m-d')
            || CarbonImmutable::createFromFormat('!Y-m-d', $date)->format('Y-m-d') !== $date) {
            throw new DomainException('A real prediction date in YYYY-MM-DD format is required.');
        }
        $targets = DB::table('nhl_games')->where('game_date', $date)->orderBy('start_time_utc')->orderBy('nhl_game_id')->get();
        if ($targets->isEmpty()) {
            return;
        }
        if ($targets->pluck('season_id')->unique()->count() !== 1) {
            throw new DomainException('Prediction games require one season per requested date.');
        }
        $this->prepare($modelId, (string) $targets->first()->season_id);
        $this->train = $this->seasons = $this->recent = $this->league = [];
        $this->teamTrainBuckets = $this->teamTrain = $this->teamSeason = $this->teamRecent = $this->pkDefenseSeasons = [];
        $this->trainOpponents = $this->pastAllowances = $this->allowanceSources = [];
        $asOf = CarbonImmutable::now('UTC');
        $cutoff = fn (object $g): CarbonImmutable => $g->start_time_utc
            ? CarbonImmutable::parse($g->start_time_utc, 'UTC')->min($asOf) : $asOf;
        foreach ($targets as $target) {
            $target->prediction_cutoff_at = $cutoff($target)->format('Y-m-d H:i:s');
        }
        $latestCutoff = $targets->map($cutoff)->sort()->last();
        $history = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('season_id', '>=', min($this->metadata['train_seasons']))
            ->where('season_id', '<=', $this->metadata['prediction_season'])
            ->whereNotIn('nhl_game_id', $targets->pluck('nhl_game_id'))
            ->where('start_time_utc', '<', $latestCutoff)->orderBy('start_time_utc')->orderBy('nhl_game_id')
            ->get(['nhl_game_id', 'season_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
                'home_team_abbrev', 'away_team_abbrev', 'home_pp_goals', 'away_pp_goals',
                'home_pp_opportunities', 'away_pp_opportunities'])->all();
        $defense = new NhlCustomGameDefense;
        $training = array_values(array_filter($history, fn (object $g): bool => in_array((string) $g->season_id, $this->metadata['train_seasons'], true)));
        $progress?->__invoke('Fitting frozen Train defensive buckets.');
        $defense->fit($this->trainingDefenseRecords($training));
        $this->metadata['defense_fit'] = $defense->snapshot();
        $this->metadata['selected_games'] = $targets->count();
        $this->metadata['as_of'] = $asOf->toIso8601String();
        $events = [...$history, ...$targets->all()];
        usort($events, fn (object $a, object $b): int => [$a->prediction_cutoff_at ?? $a->start_time_utc, $a->nhl_game_id]
            <=> [$b->prediction_cutoff_at ?? $b->start_time_utc, $b->nhl_game_id]);
        $targetIds = array_fill_keys($targets->pluck('nhl_game_id')->all(), true);
        $processed = 0;
        foreach (array_chunk($events, (int) config('nhl-custom-prediction.batch_games')) as $batch) {
            $prior = array_values(array_filter($batch, fn (object $g): bool => ! isset($targetIds[$g->nhl_game_id])));
            $records = $prior === [] ? [] : $this->records($prior);
            foreach ($batch as $game) {
                if (! isset($targetIds[$game->nhl_game_id])) {
                    $this->pastAllowances[$game->nhl_game_id] = $this->allowances($game, $defense);
                    $this->advance($game, $records[$game->nhl_game_id], in_array((string) $game->season_id, $this->metadata['train_seasons'], true));
                    if (++$processed % 500 === 0) {
                        $progress?->__invoke($processed.' prior games processed.');
                    }

                    continue;
                }
                try {
                    $record = $lineups[$game->nhl_game_id] ?? $this->anticipatedParticipants($game);
                    $contexts = $this->predictionContexts($game, $record, $cutoff($game));
                    $allowances = $this->allowances($game, $defense);
                    $input = $this->input($game, $record, $contexts, $allowances, $defense, true);
                    $input['history_available_at'] = $cutoff($game)->toIso8601String();
                    yield ['game' => $game, 'input' => $input, 'error' => null];
                } catch (DomainException $exception) {
                    yield ['game' => $game, 'input' => null, 'error' => $exception->getMessage()];
                }
            }
        }
    }

    /** Freeze the selected operational game; date-wide selection remains an explicit compatibility option. */
    public function beginQueuedForecast(int $modelId, string $date, array $lineups, ?int $gameId = null): void
    {
        $this->useSavedPlayerAggregates = true;
        $this->forecastPlayerCutoffs = $this->forecastRawPlayers = [];
        $asOf = CarbonImmutable::now('UTC');
        $targets = DB::table('nhl_games')->where('game_date', $date)
            ->when($gameId !== null, fn ($query) => $query->where('nhl_game_id', $gameId))
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get();
        if ($targets->isEmpty() || $targets->pluck('season_id')->unique()->count() !== 1) {
            throw new DomainException('A prediction date must identify games in one season.');
        }
        $this->prepare($modelId, (string) $targets->first()->season_id);
        $this->train = $this->seasons = $this->recent = $this->league = [];
        $this->teamTrainBuckets = $this->teamTrain = $this->teamSeason = $this->teamRecent = $this->pkDefenseSeasons = [];
        $this->trainOpponents = $this->pastAllowances = $this->allowanceSources = [];
        $this->forecastPlayerIds = [];
        $contexts = [];
        $errors = [];
        $snapshotCutoff = null;
        $contextModes = [];
        foreach ($targets as $target) {
            $record = $lineups[$target->nhl_game_id] ?? ['players' => []];
            if (($record['players'] ?? []) === []) {
                $errors[$target->nhl_game_id] = 'No skater lineup is available.';

                continue;
            }
            $cutoff = $target->start_time_utc === null
                ? ($date < $asOf->setTimezone('America/Toronto')->toDateString()
                    ? CarbonImmutable::parse($date, 'America/Toronto')->startOfDay()->utc() : $asOf)
                : $asOf->min(CarbonImmutable::parse($target->start_time_utc, 'UTC'));
            if ($snapshotCutoff !== $cutoff->toIso8601String()) {
                $this->loadFutureSnapshots($modelId, $targets->all(), $lineups, $cutoff);
                $snapshotCutoff = $cutoff->toIso8601String();
            }
            try {
                $context = $this->storedPredictionContexts($target, $record, $cutoff);
                $fallback = false;
            } catch (DomainException) {
                $context = $this->futurePredictionContexts($target, $record, $cutoff);
                $fallback = true;
            }
            $target->future_context_fallback = $fallback;
            $contexts[$target->nhl_game_id] = $context;
            $contextModes[$target->nhl_game_id] = $fallback ? 'latest_available' : 'exact_game';
            $parent = $context['teams'][$target->nhl_game_id][$target->away_team_id];
            $target->prediction_cutoff_at = $fallback ? $cutoff->format('Y-m-d H:i:s') : (string) $parent->source_cutoff_at;
            foreach (array_keys($record['players']) as $id) {
                $this->forecastPlayerIds[$id] = true;
            }
        }
        $history = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->where('season_id', '>=', min($this->metadata['train_seasons']))
            ->where('season_id', '<=', (string) $targets->first()->season_id)
            ->where('game_date', '<', $date)->whereNotNull('start_time_utc')
            ->where('start_time_utc', '<', $asOf)
            ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get()->all();
        $defense = new NhlCustomGameDefense;
        $defense->beginFit();
        $this->forecastWork = ['phase' => 'collect', 'cursor' => 0, 'defense' => $defense,
            'historical_games' => $this->compactHistoryGames($history),
            'history' => $history, 'training' => array_values(array_filter($history,
                fn (object $game): bool => in_array((string) $game->season_id, $this->metadata['train_seasons'], true))),
            'targets' => $targets->all(), 'lineups' => $lineups, 'contexts' => $contexts,
            'inputs' => [], 'errors' => $errors];
        $runIds = [];
        foreach ($contexts as $context) {
            foreach ($context['teams'] as $teams) {
                foreach ($teams as $team) {
                    if ($team->run_id !== null) {
                        $runIds[(int) $team->run_id] = true;
                    }
                }
            }
        }
        $this->metadata['context_run_ids'] = array_keys($runIds);
        $this->metadata['context_run_id'] = count($runIds) === 1 ? array_key_first($runIds) : null;
        $this->metadata['selected_games'] = $targets->count();
        $this->metadata['as_of'] = $asOf->toIso8601String();
        $modes = array_unique(array_values($contextModes));
        $this->metadata['context_mode'] = count($modes) === 1 ? reset($modes) : 'mixed';
        $this->metadata['latest_result_date'] = $history === [] ? null : max(array_column($history, 'game_date'));
    }

    /** Bind reusable opponent references to actual model/history evidence, independently of a roster. */
    public function setHistoricalReferenceIdentity(string $identity): void
    {
        $this->metadata['historical_reference_identity'] = $identity;
    }

    /** Retain only reusable history and target context, not calculated input objects or prior target errors. */
    public function retainPreparedHistory(): void
    {
        if ($this->forecastWork === []) {
            return;
        }
        $this->forecastWork['phase'] = 'targets';
        $this->forecastWork['cursor'] = 0;
        $this->forecastWork['inputs'] = $this->forecastWork['errors'] = [];
    }

    /** Replace target identities while retaining completed personal, team, league and fitted evidence.
     * @param  array<int,array<string,mixed>>  $lineups
     */
    public function refreshQueuedForecastTargets(array $lineups): void
    {
        if (! in_array($this->forecastWork['phase'] ?? null, ['targets', 'complete'], true)) {
            throw new DomainException('Historical preparation must finish before refreshing target inputs.');
        }
        $known = $this->forecastPlayerIds ?? [];
        $added = [];
        $selected = [];
        $contextModes = [$this->metadata['context_mode']];
        foreach ($this->forecastWork['targets'] as $index => $previous) {
            $id = (int) $previous->nhl_game_id;
            $record = $lineups[$id] ?? null;
            if ($record === null || ($record['players'] ?? []) === []) {
                throw new DomainException('No skater lineup is available for the updated target.');
            }
            $game = DB::table('nhl_games')->where('nhl_game_id', $id)->first();
            if ($game === null) {
                throw new DomainException('The prediction game no longer exists.');
            }
            $cutoff = CarbonImmutable::parse($previous->prediction_cutoff_at, 'UTC');
            $game->prediction_cutoff_at = $previous->prediction_cutoff_at;
            $old = $this->forecastWork['contexts'][$id];
            $oldCutoffs = $this->forecastPlayerCutoffs;
            $oldRaw = $this->forecastRawPlayers;
            $this->loadFutureSnapshots((int) $this->metadata['model_id'], [$game], [$id => $record], $cutoff);
            try {
                $context = $this->storedPredictionContexts($game, $record, $cutoff);
                $contextModes[] = 'exact_game';
            } catch (DomainException) {
                $context = $this->futurePredictionContexts($game, $record, $cutoff);
                $contextModes[] = 'latest_available';
            }
            foreach ($old['teams'][$id] as $team => $saved) {
                if (in_array((int) $team, [(int) $game->away_team_id, (int) $game->home_team_id], true)) {
                    $context['teams'][$id][$team] = $saved;
                }
            }
            foreach ($record['players'] as $playerId => $player) {
                $selected[$playerId] = true;
                if (isset($known[$playerId], $old['players'][$id][$playerId])) {
                    $context['players'][$id][$playerId] = $old['players'][$id][$playerId];
                    unset($this->forecastPlayerCutoffs[$playerId], $this->forecastRawPlayers[$playerId]);
                    if (isset($oldCutoffs[$playerId])) {
                        $this->forecastPlayerCutoffs[$playerId] = $oldCutoffs[$playerId];
                    }
                    if (isset($oldRaw[$playerId])) {
                        $this->forecastRawPlayers[$playerId] = true;
                    }
                } elseif (! isset($known[$playerId])) {
                    $added[(int) $playerId] = true;
                }
                $this->forecastPlayerIds[$playerId] = true;
            }
            // Keep prepared participants available if a later roster returns to an earlier selection.
            $context['players'][$id] += $old['players'][$id];
            $game->future_context_fallback = true;
            $this->forecastWork['targets'][$index] = $game;
            $this->forecastWork['contexts'][$id] = $context;
        }
        $this->forecastWork['lineups'] = $lineups;
        $this->forecastWork['inputs'] = $this->forecastWork['errors'] = [];
        $this->forecastWork['cursor'] = 0;
        $this->forecastWork['added_player_ids'] = array_keys($added);
        if (! isset($this->forecastWork['historical_games'])) {
            $history = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
                ->where('season_id', '>=', min($this->metadata['train_seasons']))
                ->where('season_id', '<=', $this->metadata['prediction_season'])
                ->where('game_date', '<', $this->forecastWork['targets'][0]->game_date)
                ->where('start_time_utc', '<', $this->metadata['as_of'])
                ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get()->all();
            $this->forecastWork['historical_games'] = $this->compactHistoryGames($history);
        }
        $this->forecastWork['added_player_games'] = $added === [] ? []
            : $this->playerHistoryGames(array_keys($added), $this->forecastWork['historical_games'] ?? []);
        $this->forecastWork['phase'] = $added === [] ? 'targets' : 'player_history';
        $runs = [];
        foreach ($this->forecastWork['targets'] as $target) {
            $context = $this->forecastWork['contexts'][$target->nhl_game_id];
            foreach ($context['teams'][$target->nhl_game_id] as $row) {
                if ($row->run_id !== null) {
                    $runs[(int) $row->run_id] = true;
                }
            }
            foreach (array_keys($lineups[$target->nhl_game_id]['players']) as $playerId) {
                $row = $context['players'][$target->nhl_game_id][$playerId];
                if (($row->run_id ?? null) !== null) {
                    $runs[(int) $row->run_id] = true;
                }
            }
        }
        $this->metadata['context_run_ids'] = array_keys($runs);
        $this->metadata['context_run_id'] = count($runs) === 1 ? array_key_first($runs) : null;
        $contextModes = array_unique($contextModes);
        $this->metadata['context_mode'] = count($contextModes) === 1 ? reset($contextModes) : 'mixed';
        $this->metadata['roster_refresh'] = ['reused_players' => count(array_intersect_key($known, $selected)),
            'added_players' => array_keys($added)];
    }

    /** Retain only source identities and ordering needed for a later added-player read.
     * @param  array<int,object>  $games
     * @return array<int,object>
     */
    private function compactHistoryGames(array $games): array
    {
        return array_map(fn (object $game): object => (object) array_intersect_key((array) $game,
            array_flip(['nhl_game_id', 'season_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
                'home_pp_opportunities', 'away_pp_opportunities', 'home_pp_goals', 'away_pp_goals'])), $games);
    }

    /** Select only appearances by added players from the frozen historical population.
     * @param  array<int,int>  $playerIds
     * @param  array<int,object>  $games
     * @return array<int,object>
     */
    protected function playerHistoryGames(array $playerIds, array $games): array
    {
        $ids = DB::table('nhl_game_summaries')->whereIn('nhl_game_id', array_column($games, 'nhl_game_id'))
            ->whereIn('nhl_player_id', $playerIds)->where('toi', '>', 0)->distinct()->pluck('nhl_game_id')->all();

        return array_values(array_filter($games, fn (object $game): bool => in_array($game->nhl_game_id, $ids)));
    }

    /** Read only added-player counts/exposure; retained players and global aggregates are untouched.
     * @param  array<int,object>  $games
     * @param  array<int,int>  $playerIds
     * @return array<int,array<string,mixed>>
     */
    protected function playerRecords(array $games, array $playerIds): array
    {
        $ids = array_column($games, 'nhl_game_id');
        $records = array_fill_keys($ids, ['source' => false, 'players' => []]);
        foreach (DB::table('nhl_game_summaries as s')->join('players as p', 'p.nhl_id', '=', 's.nhl_player_id')
            ->whereIn('s.nhl_game_id', $ids)->whereIn('s.nhl_player_id', $playerIds)->where('s.toi', '>', 0)
            ->get(['s.nhl_game_id', 's.nhl_team_id', 's.nhl_player_id', 'p.full_name', 'p.position', 'p.pos_type']) as $row) {
            $records[$row->nhl_game_id]['players'][$row->nhl_player_id] = ['id' => (int) $row->nhl_player_id,
                'team' => (int) $row->nhl_team_id, 'name' => $row->full_name,
                'role' => $row->position === 'D' || $row->pos_type === 'D' ? 'D' : 'F',
                'seconds' => [], 'counts' => [], 'unclassified' => false];
        }
        foreach (DB::table('nhl_player_game_strength_summaries')->whereIn('nhl_game_id', $ids)
            ->whereIn('nhl_player_id', $playerIds)->get(['nhl_game_id', 'nhl_player_id', 'strength', 'toi']) as $row) {
            if (isset($records[$row->nhl_game_id]['players'][$row->nhl_player_id])) {
                $records[$row->nhl_game_id]['players'][$row->nhl_player_id]['seconds'][$row->strength] = (float) $row->toi;
            }
        }
        $source = DB::table('nhl_shot_attempts_facts as f')->whereIn('f.nhl_game_id', $ids)->where('f.is_shot_attempt', true)
            ->whereIn('f.event_type', ['shot-on-goal', 'goal', 'missed-shot', 'blocked-shot'])
            ->where(fn ($q) => $q->whereNull('f.period_type')->orWhere('f.period_type', '<>', 'SO'))
            ->where(fn ($q) => $q->whereNull('f.is_empty_net')->orWhere('f.is_empty_net', false));
        foreach ((clone $source)->distinct()->pluck('f.nhl_game_id') as $id) {
            $records[$id]['source'] = true;
        }
        $classified = $source->whereIn('f.shooter_player_id', $playerIds)
            ->select(['f.nhl_game_id', 'f.team_id', 'f.shooter_player_id', 'f.event_type'])
            ->selectRaw("CASE WHEN UPPER(f.strength) IN ('EV','PP','PK') THEN UPPER(f.strength) ELSE UPPER(f.strength_bucket) END as lane")
            ->selectRaw($this->bucketExpression.' as bucket_key');
        $rows = DB::query()->fromSub($classified, 'attempts')
            ->where(fn ($q) => $q->whereIn('bucket_key', $this->filter['keys'])->orWhereNull('lane')->orWhereNotIn('lane', ['EV', 'PP', 'PK']))
            ->groupBy('nhl_game_id', 'team_id', 'shooter_player_id', 'lane', 'bucket_key')
            ->select(['nhl_game_id', 'team_id', 'shooter_player_id', 'lane', 'bucket_key'])
            ->selectRaw("COUNT(*) sat, SUM(CASE WHEN event_type IN ('shot-on-goal','goal') THEN 1 ELSE 0 END) sog, SUM(CASE WHEN event_type='goal' THEN 1 ELSE 0 END) goals")->get();
        foreach ($rows as $row) {
            if (! isset($records[$row->nhl_game_id]['players'][$row->shooter_player_id])) {
                continue;
            }
            $player = &$records[$row->nhl_game_id]['players'][$row->shooter_player_id];
            if (! in_array($row->lane, ['EV', 'PP', 'PK'], true) || (int) $row->team_id !== $player['team']) {
                $player['unclassified'] = true;
            } else {
                $player['counts'][$row->lane][$row->bucket_key] = ['sat' => (int) $row->sat,
                    'sog' => (int) $row->sog, 'goals' => (int) $row->goals];
            }
            unset($player);
        }

        return $records;
    }

    /** Keep immutable historical opponent references outside the selected roster's rolling retention. */
    private function historicalAllowanceKey(int $gameId): string
    {
        $identity = $this->metadata['historical_reference_identity'] ?? hash('sha256', json_encode([
            $this->metadata['model_id'], $this->metadata['train_seasons'], $this->metadata['as_of'] ?? null,
        ], JSON_THROW_ON_ERROR));

        return 'nhl:custom-history-allowance:v1:'.$identity.':'.$gameId;
    }

    /** Publish only already-calculated references; do not refit or change any allowance.
     * @param  array<int,int>  $gameIds
     */
    private function saveHistoricalAllowances(array $gameIds): void
    {
        $entries = [];
        foreach ($gameIds as $gameId) {
            $entries[$this->historicalAllowanceKey((int) $gameId)] = ['values' => $this->pastAllowances[$gameId],
                'sources' => $this->allowanceSources[$gameId] ?? []];
        }
        if (! Cache::putMany($entries, max(300, (int) config('nhl-custom-prediction.preparation_seconds', 21600)))) {
            throw new \RuntimeException('Unable to retain historical defensive references.');
        }
    }

    /** Restore added-player references, with bounded source-only recovery if an older cache expired. */
    private function advanceAddedPlayerReferences(int $size, NhlCustomGameDefense $defense): void
    {
        $work = &$this->forecastWork;
        $game = $work['added_reference_games'][$work['cursor']] ?? null;
        if ($game === null) {
            $work['phase'] = 'targets';
            $work['cursor'] = 0;
            unset($work['added_reference_games'], $work['reference_replay']);

            return;
        }
        $cached = Cache::get($this->historicalAllowanceKey((int) $game->nhl_game_id));
        if (is_array($cached) && isset($cached['values'], $cached['sources'])) {
            $this->pastAllowances[$game->nhl_game_id] = $cached['values'];
            $this->allowanceSources[$game->nhl_game_id] = $cached['sources'];
            $work['cursor']++;

            return;
        }
        if (! isset($work['reference_replay'])) {
            $selected = [];
            foreach ([$game->home_team_id, $game->away_team_id] as $team) {
                $recent = 0;
                foreach (array_reverse($work['historical_games']) as $past) {
                    if ($past->start_time_utc >= $game->start_time_utc
                        || ! in_array((int) $team, [(int) $past->home_team_id, (int) $past->away_team_id], true)) {
                        continue;
                    }
                    if ($recent++ < 20 || (string) $past->season_id === (string) ((int) $game->season_id - 10001)) {
                        $selected[$past->nhl_game_id] = true;
                    }
                }
            }
            $work['reference_replay'] = ['cursor' => 0, 'recent' => [], 'pk' => [],
                'games' => array_values(array_filter($work['historical_games'], fn ($past): bool => isset($selected[$past->nhl_game_id])))];
        }
        $replay = &$work['reference_replay'];
        $page = array_slice($replay['games'], $replay['cursor'], $size);
        $reader = clone $this;
        $reader->teamRecent = $replay['recent'];
        $reader->pkDefenseSeasons = $replay['pk'];
        if ($page !== []) {
            $records = $reader->records($page);
            foreach ($page as $past) {
                $reader->advanceTeams($past, $records[$past->nhl_game_id], false);
            }
        }
        $replay['cursor'] += count($page);
        $replay['recent'] = $reader->teamRecent;
        $replay['pk'] = $reader->pkDefenseSeasons;
        if ($replay['cursor'] >= count($replay['games'])) {
            $this->pastAllowances[$game->nhl_game_id] = $reader->allowances($game, $defense);
            $this->allowanceSources[$game->nhl_game_id] = $reader->allowanceSources[$game->nhl_game_id] ?? [];
            $this->saveHistoricalAllowances([(int) $game->nhl_game_id]);
            unset($work['reference_replay']);
            $work['cursor']++;
        }
    }

    /** Advance Train collection, fitting, history or one target without a season-sized job. */
    public function advanceQueuedForecast(): array
    {
        if ($this->forecastWork === []) {
            throw new DomainException('Initialize queued prediction inputs before advancing them.');
        }
        $work = &$this->forecastWork;
        $defense = $work['defense'];
        $size = max(1, (int) config('nhl-custom-prediction.batch_games', 25));
        if ($this->durableBuildId !== null && $work['phase'] === 'history') {
            $size = min($size, max(1, (int) config('nhl-custom-prediction.history_batch_games', 5)));
        }
        $work['waiting_source_game_ids'] = $work['consumed_source_game_ids'] = [];
        $reference = $this->durableBuildId !== null && ($work['durable_reference'] ?? false);
        if ($reference && $work['phase'] === 'collect') {
            $this->advanceDurableCollection($size);
        } elseif ($reference && $work['phase'] === 'reduce') {
            $this->advanceDurableReduction($size);
        } elseif ($work['phase'] === 'player_history') {
            $page = array_slice($work['added_player_games'], $work['cursor'], $size);
            if ($page !== []) {
                $records = $this->playerRecords($page, $work['added_player_ids']);
                foreach ($page as $game) {
                    $this->advancePlayers($game, $records[$game->nhl_game_id],
                        in_array((string) $game->season_id, $this->metadata['train_seasons'], true), false);
                }
            }
            $work['cursor'] += count($page);
            if ($work['cursor'] >= count($work['added_player_games'])) {
                $ids = [];
                foreach ($work['added_player_ids'] as $playerId) {
                    foreach (array_slice($this->recent[$playerId] ?? [], -10) as $appearance) {
                        $ids[$appearance['game_id']] = true;
                    }
                }
                $work['added_reference_games'] = array_values(array_filter($work['historical_games'],
                    fn (object $game): bool => isset($ids[$game->nhl_game_id])));
                $work['phase'] = 'player_references';
                $work['cursor'] = 0;
                unset($work['added_player_games']);
            }
        } elseif ($work['phase'] === 'player_references') {
            $this->advanceAddedPlayerReferences($size, $defense);
        } elseif ($work['phase'] === 'collect') {
            $page = array_slice($work['training'], $work['cursor'], $size);
            $defense->collectFit($this->trainingDefenseRecords($page));
            $work['cursor'] += count($page);
            if ($work['cursor'] >= count($work['training'])) {
                $work['phase'] = 'fit';
                $work['cursor'] = 0;
                unset($work['training']);
            }
        } elseif ($work['phase'] === 'fit') {
            if ($defense->finishFitPage(max(1, (int) config('nhl-custom-prediction.fit_bucket_batch', 8)))) {
                $this->metadata['defense_fit'] = $defense->snapshot();
                $work['phase'] = 'history';
            }
        } elseif ($work['phase'] === 'history') {
            if ($reference && ! $this->durableFitCurrent()) {
                $work['waiting_source_game_ids'] = array_keys(array_filter($this->durableSources,
                    fn ($source): bool => $source['pending'] && in_array((string) $source['game']->season_id, $this->metadata['train_seasons'], true)));
                if ($work['waiting_source_game_ids'] === []) {
                    $work['phase'] = 'collect';
                }

                return $this->durableProgress();
            }
            $page = array_slice($work['history'], $work['cursor'], $size);
            if ($this->durableBuildId !== null) {
                $ready = [];
                foreach ($page as $game) {
                    if ($this->durableSources[$game->nhl_game_id]['pending'] ?? true) {
                        $work['waiting_source_game_ids'] = [(int) $game->nhl_game_id];
                        break;
                    }
                    $ready[] = $game;
                }
                $page = $ready;
                if ($page !== []) {
                    $work['waiting_source_game_ids'] = [];
                }
            }
            $processed = 0;
            $started = hrtime(true);
            $budget = max(1, (int) config('nhl-custom-prediction.history_page_seconds', 10)) * 1_000_000_000;
            if ($page !== []) {
                $records = $this->records($page);
                $versions = $this->durableBuildId === null ? [] : app(NhlPreparedPredictionInputs::class)
                    ->sourceVersions($this->durableBuildId, array_column($page, 'nhl_game_id'));
                foreach ($page as $game) {
                    $this->pastAllowances[$game->nhl_game_id] = $this->allowances($game, $defense);
                    $this->advance($game, $records[$game->nhl_game_id], in_array((string) $game->season_id, $this->metadata['train_seasons'], true));
                    if ($this->durableBuildId !== null) {
                        if ($versions[$game->nhl_game_id]['pending'] ?? true) {
                            throw new \App\Exceptions\NhlPreparedSourcePending((int) $game->nhl_game_id);
                        }
                        $work['history_sources'][$game->nhl_game_id] = $versions[$game->nhl_game_id]['history'];
                        $work['consumed_source_game_ids'][] = (int) $game->nhl_game_id;
                        $this->metadata['prepared_history_cursor'] = [(string) $game->start_time_utc, (int) $game->nhl_game_id];
                        $this->metadata['latest_result_date'] = (string) $game->game_date;
                        app(NhlPreparedPredictionInputs::class)->saveHistoryBoundary($this->durableBuildId, $this, $game,
                            array_map('intval', array_keys($records[$game->nhl_game_id]['players'])));
                    }
                    $processed++;
                    // Yield only after a complete historical boundary; the enclosing build transaction commits its checkpoint.
                    if ($this->durableBuildId !== null && hrtime(true) - $started >= $budget) {
                        break;
                    }
                }
                if ($this->durableBuildId === null) {
                    $this->saveHistoricalAllowances(array_column($page, 'nhl_game_id'));
                }
                $this->pruneForecastReferences();
            }
            $work['cursor'] += $processed;
            if ($work['cursor'] >= count($work['history']) && $work['waiting_source_game_ids'] === []) {
                $work['phase'] = 'targets';
                $work['cursor'] = 0;
                unset($work['history']);
            }
        } elseif ($work['phase'] === 'targets') {
            $target = $work['targets'][$work['cursor']] ?? null;
            if ($target !== null && ! isset($work['errors'][$target->nhl_game_id])) {
                try {
                    // Later games may use earlier completed games on this date; a target never uses itself.
                    $reader = clone $this;
                    $earlier = DB::table('nhl_games')->whereDate('game_date', $target->game_date)
                        ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
                        ->where('nhl_game_id', '<>', $target->nhl_game_id)
                        ->where('start_time_utc', '<', $target->prediction_cutoff_at)
                        ->orderBy('start_time_utc')->orderBy('nhl_game_id')->get()->all();
                    if ($earlier !== []) {
                        $records = $reader->records($earlier);
                        foreach ($earlier as $game) {
                            $reader->pastAllowances[$game->nhl_game_id] = $reader->allowances($game, $defense);
                            $reader->advance($game, $records[$game->nhl_game_id], false);
                        }
                    }
                    $allowances = $reader->allowances($target, $defense);
                    $work['inputs'][$target->nhl_game_id] = $reader->input($target, $work['lineups'][$target->nhl_game_id],
                        $work['contexts'][$target->nhl_game_id], $allowances, $defense, true);
                } catch (DomainException $error) {
                    $work['errors'][$target->nhl_game_id] = $error->getMessage();
                }
            }
            $work['cursor']++;
            if ($work['cursor'] >= count($work['targets'])) {
                $work['phase'] = 'complete';
            }
        }

        return $this->durableProgress();
    }

    /** Expose committed work counters without treating queued allocations as executing workers. */
    private function durableProgress(): array
    {
        $work = $this->forecastWork;
        $changed = [];
        foreach ($this->durableSources as $id => $source) {
            if ((isset($work['collected_train'][$id]) && $work['collected_train'][$id] !== $source['fit'])
                || (isset($work['history_sources'][$id]) && $work['history_sources'][$id] !== $source['history'])) {
                $changed[$id] = true;
            }
        }

        return ['complete' => $work['phase'] === 'complete', 'phase' => $work['phase'], 'cursor' => ($this->durableBuildId !== null && $work['phase'] === 'history') ? count($work['history_sources'] ?? []) : $work['cursor'],
            'inputs' => $work['inputs'], 'errors' => $work['errors'], 'metadata' => $this->metadata,
            'waiting_source_game_ids' => $work['waiting_source_game_ids'] ?? [],
            'consumed_source_game_ids' => $work['consumed_source_game_ids'] ?? [],
            'progress' => ['collected_games' => count($work['collected_train'] ?? []),
                'history_games' => count($work['history_sources'] ?? []),
                'pending_games' => count(array_filter($this->durableSources, fn ($source): bool => $source['pending'])),
                'changed_games' => count($changed),
                'fit_rebuilds' => $work['fit_rebuilds'] ?? 0, 'history_replays' => $work['history_replays'] ?? 0,
                'history_rewind' => $work['history_rewind'] ?? null]];
    }

    /** Read saved model-owned context and same-game player links; never calculate it in the request. */
    private function storedPredictionContexts(object $game, array $record, CarbonImmutable $asOf): array
    {
        $teams = self::futureContextQuery('nhl_team_game_pregame_contexts', (int) $this->metadata['model_id'], $asOf)
            ->where('nhl_game_id', $game->nhl_game_id)->whereDate('game_date', $game->game_date)->where('context_version', NhlPregameContextBuilder::VERSION)
            ->get()->keyBy('nhl_team_id')->all();
        $identities = $record['players'];
        foreach ($record['starters'] ?? [] as $team => $id) {
            if ($id !== null) {
                $identities[$id] = ['team' => (int) $team];
            }
        }
        $players = self::futureContextQuery('nhl_player_game_pregame_contexts', (int) $this->metadata['model_id'], $asOf)
            ->where('nhl_game_id', $game->nhl_game_id)->whereDate('game_date', $game->game_date)->where('context_version', NhlPregameContextBuilder::VERSION)
            ->whereIn('nhl_player_id', array_keys($identities))->get()->keyBy('nhl_player_id')->all();
        if (count($teams) !== 2 || ! isset($teams[$game->away_team_id], $teams[$game->home_team_id])
            || count($players) !== count($identities)) {
            throw new DomainException('Saved pregame context is incomplete for the selected lineup.');
        }
        foreach ($teams as $team) {
            if ((string) $team->source_cutoff_at !== (string) reset($teams)->source_cutoff_at) {
                throw new DomainException('Saved team context cutoffs differ.');
            }
            $team->evidence_source = 'saved_model_snapshot';
        }

        foreach ($identities as $id => $identity) {
            $player = $players[$id];
            $team = $teams[$identity['team']] ?? null;
            if ($team === null || (int) $player->team_context_id !== (int) $team->id
                || (string) $player->source_cutoff_at !== (string) $team->source_cutoff_at) {
                throw new DomainException('Saved player context does not match its team cutoff.');
            }
        }

        return ['teams' => [$game->nhl_game_id => $teams], 'players' => [$game->nhl_game_id => $players]];
    }

    /** Limit reusable rows to committed, same-model evidence already available today.
     */
    private static function futureContextQuery(string $table, int $modelId, CarbonImmutable $asOf): \Illuminate\Database\Query\Builder
    {
        return DB::table($table)->where('model_run_id', $modelId)
            ->where('context_version', NhlPregameContextBuilder::VERSION)
            ->where('game_date', '<=', $asOf->setTimezone('America/Toronto')->toDateString())
            ->where('source_cutoff_at', '<=', $asOf)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('nhl_pregame_context_run_games as work')
                ->whereColumn('work.run_id', $table.'.run_id')
                ->whereColumn('work.nhl_game_id', $table.'.nhl_game_id')
                ->where('work.state', 'complete')->whereNotNull('work.comparisons_completed_at'));
    }

    /** Invalidate operational inputs from bounded commit markers rather than scanning every context metric row. */
    public static function futureContextIdentity(int $modelId, array $teamIds = []): array
    {
        $commit = DB::table('nhl_pregame_context_run_games as work')
            ->join('nhl_pregame_context_runs as runs', 'runs.id', '=', 'work.run_id')
            ->where('runs.model_run_id', $modelId)->where('work.state', 'complete')
            ->whereNotNull('work.comparisons_completed_at')
            ->whereDate('work.game_date', '<=', now('America/Toronto')->toDateString())
            ->when($teamIds !== [], fn ($query) => $query->whereExists(fn ($source) => $source
                ->selectRaw('1')->from('nhl_games as context_game')->whereColumn('context_game.nhl_game_id', 'work.nhl_game_id')
                ->where(fn ($teams) => $teams->whereIn('context_game.away_team_id', $teamIds)->orWhereIn('context_game.home_team_id', $teamIds))))
            ->selectRaw('COUNT(*) AS games, MAX(work.id) AS latest_id, MAX(work.comparisons_completed_at) AS committed_at')->first();

        return ['calculation_date' => now('America/Toronto')->toDateString(), 'commit' => $commit];
    }

    /** Select at most one row per slate entity in two batched queries, preserving original source identities. */
    private function loadFutureSnapshots(int $modelId, array $targets, array $lineups, CarbonImmutable $asOf): void
    {
        $teamIds = $playerIds = [];
        foreach ($targets as $target) {
            $teamIds[] = (int) $target->away_team_id;
            $teamIds[] = (int) $target->home_team_id;
            foreach (array_keys($lineups[$target->nhl_game_id]['players'] ?? []) as $id) {
                $playerIds[] = (int) $id;
            }
        }
        foreach (['teams' => ['nhl_team_game_pregame_contexts', 'nhl_team_id', $teamIds],
            'players' => ['nhl_player_game_pregame_contexts', 'nhl_player_id', $playerIds]] as $key => [$table, $entity, $ids]) {
            $ranked = self::futureContextQuery($table, $modelId, $asOf)->whereIn($entity, array_unique($ids))
                ->select($table.'.*')->selectRaw('ROW_NUMBER() OVER (PARTITION BY '.$entity
                    .' ORDER BY source_cutoff_at DESC, id DESC) AS snapshot_order');
            $this->futureSnapshots[$key] = DB::query()->fromSub($ranked, 'snapshots')->where('snapshot_order', 1)
                ->get()->keyBy($entity)->all();
        }
        $this->futureSnapshots['seasons'] = DB::table('nhl_games')
            ->whereIn('nhl_game_id', array_column($this->futureSnapshots['players'], 'nhl_game_id'))
            ->pluck('season_id', 'nhl_game_id')->all();
    }

    /** Reuse personal/team history only; upcoming schedule and opponent bindings belong to this target. */
    private function futurePredictionContexts(object $game, array $record, CarbonImmutable $asOf): array
    {
        $contexts = ['teams' => [$game->nhl_game_id => []], 'players' => [$game->nhl_game_id => []]];
        foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
            $opponent = $venue === 'away' ? $game->home_team_id : $game->away_team_id;
            $context = isset($this->futureSnapshots['teams'][$team]) ? clone $this->futureSnapshots['teams'][$team] : null;
            $context ??= (object) ['id' => null, 'run_id' => null, 'nhl_game_id' => null,
                'game_date' => null, 'source_cutoff_at' => $asOf->format('Y-m-d H:i:s'), 'metrics' => '{}'];
            $context->evidence_source = $context->id === null ? 'prior_results_fallback' : 'latest_available_model_snapshot';
            // Never carry head-to-head samples, ranks or schedule evidence from another opponent/game.
            $context->opponent_metrics = '{}';
            $context->ranks = '{}';
            $context->schedule_metrics = json_encode(app(NhlPregameContextBuilder::class)
                ->predictionScheduleEvidence($game, (int) $team, (int) $opponent, $venue), JSON_THROW_ON_ERROR);
            $contexts['teams'][$game->nhl_game_id][$team] = $context;
        }
        foreach ($record['players'] as $id => $player) {
            $context = isset($this->futureSnapshots['players'][$id]) ? clone $this->futureSnapshots['players'][$id] : null;
            $sourceSeason = $context === null ? null : ($this->futureSnapshots['seasons'][$context->nhl_game_id] ?? null);
            if ($context === null || (string) $sourceSeason !== (string) $game->season_id) {
                $this->forecastRawPlayers[$id] = true;
            } else {
                $this->forecastPlayerCutoffs[$id] = CarbonImmutable::parse($context->source_cutoff_at, 'UTC')->timestamp;
            }
            $context ??= (object) ['id' => null, 'team_context_id' => null, 'nhl_game_id' => null,
                'source_cutoff_at' => $asOf->format('Y-m-d H:i:s'), 'metrics' => '{}'];
            $context->opponent_metrics = '{}';
            $context->ranks = '{}';
            $metrics = json_decode($context->metrics, true, 512, JSON_THROW_ON_ERROR);
            foreach (['all', 'EV', 'PP', 'PK'] as $lane) {
                $windows = $lane === 'all' ? ($metrics['all'] ?? []) : ($metrics['strength'][$lane] ?? []);
                $windows = array_filter($windows, fn (string $window): bool => ! str_starts_with($window, 'opponent_')
                    && ! str_starts_with($window, 'venue_'), ARRAY_FILTER_USE_KEY);
                if ($lane === 'all') {
                    $metrics['all'] = $windows;
                } elseif (isset($metrics['strength'][$lane])) {
                    $metrics['strength'][$lane] = $windows;
                }
            }
            $context->metrics = json_encode($metrics, JSON_THROW_ON_ERROR);
            $contexts['players'][$game->nhl_game_id][$id] = $context;
        }

        return $contexts;
    }

    /** Keep only allowance references still used by the selected players' rolling windows. */
    private function pruneForecastReferences(): void
    {
        if ($this->durableBuildId !== null && ($this->forecastWork['targets'] ?? null) === []) {
            // saveHistoryBoundary persisted every processed game's allowance in this transaction.
            $this->pastAllowances = $this->allowanceSources = [];

            return;
        }
        $ids = [];
        foreach ($this->recent as $appearances) {
            foreach ($appearances as $appearance) {
                $ids[$appearance['game_id']] = true;
            }
        }
        $this->pastAllowances = array_intersect_key($this->pastAllowances, $ids);
        $this->allowanceSources = array_intersect_key($this->allowanceSources, $ids);
    }

    /**
     * Resolve verified rosters and the established healthy projected/prior-lineup fallback.
     *
     * @param  string|null  $teamAbbrev  Restrict a lineup read to one participating team.
     * @return array<string,array>
     */
    public function anticipatedParticipants(
        object $game,
        bool $storedBoxscore = false,
        array $rosterOverrides = [],
        ?string $teamAbbrev = null
    ): array {
        $record = ['players' => [], 'starters' => [], 'lineup_sources' => [], 'lineups' => []];
        foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
            $abbrev = $game->{$venue.'_team_abbrev'};
            if ($teamAbbrev !== null && mb_strtoupper($teamAbbrev) !== $abbrev) {
                continue;
            }
            $lineup = app(NhlAnticipatedLineupPayload::class)->forGameTeam((int) $game->nhl_game_id, $abbrev, false);
            $roster = collect($lineup['players'] ?? [])->values()->all();
            $ids = $lineup === null ? null : app(NhlLineupPlayerResolver::class)->verifiedLineupIds(
                collect($lineup['players'] ?? [])->values()->all(), null, (int) $game->game_type
            );
            $source = 'anticipated_lineup';
            $availability = app(NhlLineupAvailability::class);
            if (! $storedBoxscore && ($availability->errors($game, $abbrev, $roster) !== [] || ($ids !== null && count($ids) !== 18))) {
                $ids = null;
            }
            if ($storedBoxscore) {
                $roster = app(NhlGameLineupProjectionBuilder::class)->boxscoreRoster((int) $game->nhl_game_id, (int) $team);
                $ids = array_column($roster, 'nhl_player_id');
                $source = 'historical_participants';
            } elseif (array_key_exists($venue, $rosterOverrides)) {
                $ids = array_values(array_unique(array_map('intval', $rosterOverrides[$venue])));
                $source = 'provided_roster';
                $availabilityErrors = $availability->errors($game, $abbrev, array_map(fn ($id): array => ['nhl_player_id' => $id], $ids));
                if ($availabilityErrors !== []) {
                    throw new DomainException(implode(' ', $availabilityErrors));
                }
            }
            if ($ids === null) {
                $version = DB::table('nhl_player_toi_projections')->where('target_season_id', $game->season_id)
                    ->orderByDesc('updated_at')->value('projection_version');
                $roster = app(NhlGameLineupProjectionBuilder::class)->projectedRosterPreview((string) $game->season_id, (string) $version, $abbrev);
                $ids = array_column($roster, 'nhl_player_id');
                $source = 'projected_roster';
            }
            if (count($ids) < 18 && ! $storedBoxscore && $source !== 'provided_roster') {
                $previous = DB::table('nhl_games')->where('start_time_utc', '<', $game->start_time_utc ?: now('UTC'))
                    ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
                    ->where(fn ($q) => $q->where('home_team_id', $team)->orWhere('away_team_id', $team))
                    ->orderByDesc('start_time_utc')->value('nhl_game_id');
                $roster = $previous ? app(NhlGameLineupProjectionBuilder::class)->boxscoreRoster((int) $previous, (int) $team) : [];
                $ids = array_column($roster, 'nhl_player_id');
                $source = 'last_known_lineup';
            }
            if (! $storedBoxscore) {
                $currentIds = DB::table('players')->where('team_abbrev', $abbrev)
                    ->whereIn('nhl_id', $ids)->pluck('nhl_id')->all();
                $blocked = $availability->blocked($game, $abbrev)->pluck('nhl_player_id')->all();
                $ids = array_values(array_diff(array_intersect($ids, $currentIds), $blocked));
            }
            $players = DB::table('players')->whereIn('nhl_id', $ids)->get(['nhl_id', 'full_name', 'position', 'pos_type'])->keyBy('nhl_id');
            $reported = collect($roster)->keyBy('nhl_player_id');
            if ($ids === []) {
                throw new DomainException('Resolved lineup identities are required before filling statistical inputs.');
            }
            $defenseSlots = collect($ids)->filter(function ($id) use ($reported, $players): bool {
                $role = $reported->get($id)['lineup_role'] ?? null;
                $player = $players->get($id);

                return $role === 'defense' || ($role === null && ($player?->pos_type ?: $player?->position) === 'D');
            })->count();
            if (! $storedBoxscore && (count(array_unique($ids)) !== 18 || $defenseSlots !== 6)) {
                throw new DomainException('A complete injury-eligible roster of 12 forwards and 6 defensemen is required for '.$abbrev.'.');
            }
            $snapshot = [];
            $slots = [];
            foreach (array_unique($ids) as $id) {
                $player = $players->get($id);
                $evidence = (array) $reported->get($id, []);
                $position = $player?->pos_type ?: ($player?->position ?? $evidence['position'] ?? $evidence['lineup_role'] ?? null);
                if ((int) $id <= 0 || ($player === null && $evidence === []) || $position === null || in_array($position, ['G', 'goalie'], true)) {
                    throw new DomainException('Resolved skater identity and position evidence are required.');
                }
                $role = $evidence['lineup_role'] ?? (in_array($position, ['D', 'defense'], true) ? 'defense' : 'forward');
                $offset = count(array_filter($snapshot, fn ($p): bool => $p['lineup_role'] === $role));
                $size = $role === 'defense' ? 2 : 3;
                $line = $evidence['line_key'] ?? (($role === 'defense' ? 'D' : 'F').(intdiv($offset, $size) + 1));
                $slots[$line] = ($slots[$line] ?? 0) + 1;
                $snapshot[] = ['player_id' => $evidence['player_id'] ?? null, 'nhl_player_id' => (int) $id, 'player_name' => $player?->full_name ?? $evidence['player_name'],
                    'lineup_role' => $role, 'line_key' => $line, 'slot_index' => $evidence['slot_index'] ?? $slots[$line],
                    'position' => $position, 'resolution_status' => 'resolved',
                    'power_play_unit' => $evidence['power_play_unit'] ?? null, 'penalty_kill_unit' => $evidence['penalty_kill_unit'] ?? null];
                $record['players'][(int) $id] = ['id' => (int) $id, 'team' => (int) $team,
                    'name' => $player?->full_name ?? $evidence['player_name'] ?? (string) $id,
                    'role' => in_array($position, ['D', 'defense'], true) ? 'D' : 'F', 'line_key' => $line];
            }
            $record['lineup_sources'][$team] = $source;
            if ($storedBoxscore) {
                $record['starters'][$team] = DB::table('nhl_game_summaries')->where('nhl_game_id', $game->nhl_game_id)
                    ->where('nhl_team_id', $team)->where('goalie_started', true)->value('nhl_player_id');
            } else {
                $starter = app(NhlStartingGoalieSelector::class)->select((int) $game->nhl_game_id, $abbrev, (string) $game->season_id);
                $record['starters'][$team] = $starter['nhl_player_id'] ?? null;
            }
            $starterId = $record['starters'][$team] ?? null;
            if ($starterId !== null) {
                $snapshot[] = ['nhl_player_id' => (int) $starterId,
                    'player_name' => DB::table('players')->where('nhl_id', $starterId)->value('full_name') ?? (string) $starterId,
                    'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => 1, 'position' => 'G', 'is_starter' => true];
            }
            if (! $storedBoxscore) {
                $pair = app(NhlStartingGoalieSelector::class)->withGoaliePair($game, $abbrev,
                    array_merge($snapshot, collect($roster ?? [])->where('lineup_role', 'goalie')->values()->all()),
                    $starter ?? null);
                $snapshot = $pair;
                $record['starters'][$team] = (int) collect($pair)->where('lineup_role', 'goalie')->firstWhere('slot_index', 1)['nhl_player_id'];
            }
            $record['lineups'][$team] = ['nhl_game_id' => (int) $game->nhl_game_id, 'team_abbrev' => $abbrev,
                'manual_override' => $source === 'anticipated_lineup' && (bool) ($lineup['manual_override'] ?? false),
                'first_observed_at' => $source === 'anticipated_lineup' ? ($lineup['first_observed_at'] ?? null) : null,
                'last_observed_at' => $source === 'anticipated_lineup' ? ($lineup['last_observed_at'] ?? null) : null,
                'prediction_source' => $source, 'evidence_status' => $source === 'historical_participants' ? 'official' : ($source === 'anticipated_lineup' ? ($lineup['evidence_status'] ?? 'reported') : 'projected'),
                'players' => $snapshot, 'sources' => $source === 'anticipated_lineup' ? collect($lineup['sources'] ?? [])->values()->all() : [],
                'source_count' => $source === 'anticipated_lineup' ? ($lineup['source_count'] ?? 0) : 0];
        }

        return $record;
    }

    /** Calculate transient model-owned team evidence without creating context rows or target results. */
    private function predictionContexts(object $game, array $record, CarbonImmutable $cutoff): array
    {
        $contexts = ['teams' => [], 'players' => []];
        foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
            $opponent = $venue === 'away' ? $game->home_team_id : $game->away_team_id;
            $evidence = app(NhlPregameContextBuilder::class)->predictionTeamEvidence($game, $cutoff,
                ['team_id' => (int) $team, 'opponent_id' => (int) $opponent, 'venue' => $venue], $this->metadata['train_seasons']);
            $contexts['teams'][$game->nhl_game_id][$team] = (object) ['id' => null, 'source_cutoff_at' => $game->prediction_cutoff_at ?? $game->start_time_utc,
                'metrics' => json_encode($evidence['metrics'], JSON_THROW_ON_ERROR),
                'schedule_metrics' => json_encode($evidence['schedule'], JSON_THROW_ON_ERROR)];
            foreach ($record['players'] as $id => $player) {
                if ($player['team'] === (int) $team) {
                    $contexts['players'][$game->nhl_game_id][$id] = (object) ['id' => null, 'team_context_id' => null,
                        'source_cutoff_at' => $game->prediction_cutoff_at ?? $game->start_time_utc];
                }
            }
        }

        return $contexts;
    }

    /** Initialize the same historical reader for bounded, resumable season work.
     * @param  list<int>  $gameIds  Frozen Test membership, not an outcome-based selection.
     */
    public function beginSeasonReplay(int $modelId, array $gameIds): void
    {
        $this->prepare($modelId);
        $this->useSavedPlayerAggregates = false;
        // Retired Train-only players still enter league/team pools, but need no personal replay state.
        $this->forecastPlayerIds = DB::table('nhl_game_summaries as s')->join('players as p', 'p.nhl_id', '=', 's.nhl_player_id')
            ->whereIn('s.nhl_game_id', $gameIds)->where('s.toi', '>', 0)->where('p.is_goalie', false)
            ->where(fn ($query) => $query->whereNull('p.position')->orWhere('p.position', '<>', 'G'))
            ->distinct()->pluck('s.nhl_player_id')->flip()->all();
        $this->train = $this->seasons = $this->recent = $this->league = [];
        $this->teamTrainBuckets = $this->teamTrain = $this->teamSeason = $this->teamRecent = $this->pkDefenseSeasons = [];
        $this->trainOpponents = $this->pastAllowances = $this->allowanceSources = [];
        $games = DB::table('nhl_games')->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])
            ->whereNotNull('start_time_utc')->where(function ($query) use ($gameIds): void {
                $query->whereIn('season_id', $this->metadata['train_seasons'])->orWhereIn('nhl_game_id', $gameIds);
            })->orderBy('start_time_utc')->orderBy('nhl_game_id')->get([
                'nhl_game_id', 'season_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
                'home_team_abbrev', 'away_team_abbrev', 'home_team_score', 'away_team_score',
                'home_pp_goals', 'away_pp_goals', 'home_pp_opportunities', 'away_pp_opportunities',
            ])->all();
        $defense = new NhlCustomGameDefense;
        $defense->beginFit();
        $this->forecastWork = ['phase' => 'collect', 'cursor' => 0, 'contexts' => [], 'defense' => $defense,
            'training' => array_values(array_filter($games, fn ($game): bool => in_array((string) $game->season_id, $this->metadata['train_seasons'], true))),
            'replay_games' => $games, 'pending_history' => [], 'test_ids' => array_fill_keys($gameIds, true)];
        $this->metadata['selected_games'] = count($gameIds);
    }

    /** Save each Test forecast before its result can enter subsequent history.
     * @param  Closure(array<string,mixed>):void  $save  Idempotent run/game publication boundary.
     * @return array{complete:bool,phase:string,cursor:int}
     */
    public function advanceSeasonReplay(Closure $save): array
    {
        $work = &$this->forecastWork;
        $defense = $work['defense'];
        if ($work['phase'] === 'collect') {
            $page = array_slice($work['training'], $work['cursor'], max(1, (int) config('nhl-custom-prediction.batch_games', 25)));
            $defense->collectFit($this->trainingDefenseRecords($page));
            $work['cursor'] += count($page);
            if ($work['cursor'] >= count($work['training'])) {
                unset($work['training']);
                $work['phase'] = 'fit';
                $work['cursor'] = 0;
            }
        } elseif ($work['phase'] === 'fit') {
            if ($defense->finishFitPage(max(1, (int) config('nhl-custom-prediction.fit_bucket_batch', 8)))) {
                $this->metadata['defense_fit'] = $defense->snapshot();
                $work['phase'] = 'replay';
            }
        } elseif ($work['phase'] === 'replay') {
            $game = $work['replay_games'][$work['cursor']] ?? null;
            if ($game === null) {
                $work['phase'] = 'complete';
            } else {
                // Daily pregame snapshots cannot consume same-day outcomes whose completion time is unproven.
                foreach ($work['pending_history'] as $pending) {
                    if (substr((string) ($pending['game']->game_date ?? $pending['game']->start_time_utc), 0, 10)
                        < substr((string) ($game->game_date ?? $game->start_time_utc), 0, 10)) {
                        $this->pastAllowances[$pending['game']->nhl_game_id] = $pending['allowances'];
                        $this->advance($pending['game'], $pending['record'], $pending['train']);
                    }
                }
                // Train totals are separate; only LSeason and Test season accumulators can be consumed by Test inputs.
                $this->seasons = array_intersect_key($this->seasons, array_fill_keys([
                    (string) ((int) $this->metadata['test_season'] - 10001), $this->metadata['test_season'],
                ], true));
                $this->pruneForecastReferences();
                $work['pending_history'] = array_values(array_filter($work['pending_history'],
                    fn ($pending): bool => substr((string) ($pending['game']->game_date ?? $pending['game']->start_time_utc), 0, 10)
                        >= substr((string) ($game->game_date ?? $game->start_time_utc), 0, 10)));
                $record = $this->records([$game])[$game->nhl_game_id];
                $allowances = $this->allowances($game, $defense);
                $isTest = isset($work['test_ids'][$game->nhl_game_id]);
                if ($isTest) {
                    $contexts = $this->contexts([$game]);
                    $input = null;
                    $error = null;
                    try {
                        $input = $this->input($game, $record, $contexts, $allowances, $defense);
                    } catch (DomainException $exception) {
                        $error = $exception->getMessage();
                    }
                    $save(['game' => $game, 'input' => $input, 'error' => $error, 'actual' => $record['actual'],
                        'player_actual' => $record['player_actual'] ?? [], 'participants' => $record['players'],
                        'actual_clocks' => $record['reg_clocks'] ?? []]);
                }
                $work['pending_history'][] = ['game' => $game, 'record' => $record, 'allowances' => $allowances, 'train' => ! $isTest];
                $work['cursor']++;
                if ($work['cursor'] >= count($work['replay_games'])) {
                    $work['phase'] = 'complete';
                }
            }
        }

        return ['complete' => $work['phase'] === 'complete', 'phase' => $work['phase'], 'cursor' => $work['cursor']];
    }

    /** Forecast before advancing history; excluded targets still become past evidence afterwards. */
    public function games(?string $from = null, ?string $to = null): Generator
    {
        $this->useSavedPlayerAggregates = false;
        if ($this->metadata === []) {
            throw new DomainException('Prepare the model before requesting game inputs.');
        }
        $this->train = $this->seasons = $this->recent = $this->league = [];
        $this->teamTrainBuckets = $this->teamTrain = $this->teamSeason = $this->teamRecent = $this->pkDefenseSeasons = [];
        $this->trainOpponents = $this->pastAllowances = $this->allowanceSources = [];
        $query = DB::table('nhl_games')->whereIn('season_id', [...$this->metadata['train_seasons'], $this->metadata['test_season']])
            ->where('game_type', 2)->whereIn('game_state', ['OFF', 'FINAL'])->whereNotNull('start_time_utc');
        if ($to !== null) {
            $query->where(fn ($scope) => $scope->whereIn('season_id', $this->metadata['train_seasons'])->orWhere('game_date', '<=', $to));
        }
        $games = $query->orderBy('start_time_utc')->orderBy('nhl_game_id')->get([
            'nhl_game_id', 'season_id', 'game_date', 'start_time_utc', 'home_team_id', 'away_team_id',
            'home_team_abbrev', 'away_team_abbrev', 'home_team_score', 'away_team_score',
            'home_pp_goals', 'away_pp_goals', 'home_pp_opportunities', 'away_pp_opportunities',
        ])->all();
        $defense = new NhlCustomGameDefense;
        $trainingGames = array_values(array_filter($games, fn (object $game): bool => in_array((string) $game->season_id, $this->metadata['train_seasons'], true)));
        $defense->fit($this->trainingDefenseRecords($trainingGames));
        $this->metadata['defense_fit'] = $defense->snapshot();
        $this->metadata['selected_games'] = count(array_filter($games, fn (object $game): bool => (string) $game->season_id === $this->metadata['test_season']
            && ($from === null || $game->game_date >= $from) && ($to === null || $game->game_date <= $to)));
        foreach (array_chunk($games, (int) config('nhl-custom-prediction.batch_games')) as $batch) {
            $records = $this->records($batch);
            $contexts = $this->contexts($batch);
            foreach ($batch as $game) {
                $record = $records[$game->nhl_game_id];
                $isTest = (string) $game->season_id === $this->metadata['test_season'];
                $allowances = $this->allowances($game, $defense);
                if ($isTest && ($from === null || $game->game_date >= $from) && ($to === null || $game->game_date <= $to)) {
                    try {
                        $input = $this->input($game, $record, $contexts, $allowances, $defense);
                        yield ['game' => $game, 'input' => $input, 'actual' => $record['actual'],
                            'player_actual' => $record['player_actual'] ?? [], 'error' => null];
                    } catch (DomainException $exception) {
                        yield ['game' => $game, 'input' => null, 'actual' => $record['actual'],
                            'player_actual' => $record['player_actual'] ?? [], 'error' => $exception->getMessage()];
                    }
                }
                $this->pastAllowances[$game->nhl_game_id] = $allowances;
                $this->advance($game, $record, ! $isTest);
            }
        }
    }

    /** Return the frozen source definition, including the fitted Train allowances once initialized. */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /** Fit only Train source games; Test facts never enter the defensive model. */
    private function trainingDefenseRecords(array $games): Generator
    {
        foreach (array_chunk($games, (int) config('nhl-custom-prediction.batch_games')) as $batch) {
            $records = $this->records($batch);
            foreach ($batch as $game) {
                foreach ([$game->home_team_id, $game->away_team_id] as $id) {
                    $other = $id === $game->home_team_id ? $game->away_team_id : $game->home_team_id;
                    yield ['team' => (int) $id, 'opponent' => (int) $other,
                        'valid' => $records[$game->nhl_game_id]['valid'],
                        'clock' => $records[$game->nhl_game_id]['clocks'][$id] ?? [],
                        'counts' => $records[$game->nhl_game_id]['counts'][$id] ?? []];
                }
            }
        }
    }

    /** Read a bounded game batch, with separate actual regulation counts and full-history exposure. */
    protected function records(array $games): array
    {
        $records = $this->durableBuildId === null ? $this->rawRecords($games)
            : app(NhlPreparedPredictionInputs::class)->gameFacts($this->durableBuildId, $games, $this->filter,
                fn (array $missing): array => $this->rawRecords($missing), $this->bucketExpression);
        if ($this->durableBuildId !== null) {
            foreach ($records as $id => $record) {
                if (! $record['valid']) {
                    $this->metadata['source_quality_gaps'][(int) $id] = ! $record['source']
                        ? ['dataset' => 'shot_facts', 'reason' => 'Historical shot-attempt facts are missing.']
                        : (($record['unclassified'] ?? false) || ($record['missing_period'] ?? false)
                            ? ['dataset' => 'shot_facts', 'reason' => 'Historical attempts have missing period or strength classification.']
                            : ['dataset' => 'on_ice', 'reason' => 'Historical EV/PP/PK regulation clocks do not cover the game.']);
                }
            }
        }

        return $records;
    }

    /** Canonical source aggregation, called only by legacy replay or explicit preparation workers. */
    protected function rawRecords(array $games): array
    {
        $ids = array_map(fn (object $game): int => (int) $game->nhl_game_id, $games);
        $records = array_fill_keys($ids, ['players' => [], 'counts' => [], 'clocks' => [],
            'reg_clocks' => [], 'actual' => [], 'source' => false, 'valid' => false,
            'unmatched_shooter' => false, 'unclassified' => false, 'missing_period' => false]);
        $summaries = DB::table('nhl_game_summaries as s')->join('players as p', 'p.nhl_id', '=', 's.nhl_player_id')
            ->whereIn('s.nhl_game_id', $ids)->where('s.toi', '>', 0)
            ->get(['s.nhl_game_id', 's.nhl_team_id', 's.nhl_player_id', 's.goalie_started',
                'p.full_name', 'p.position', 'p.pos_type', 'p.is_goalie']);
        foreach ($summaries as $row) {
            $goalie = $row->is_goalie || $row->position === 'G' || $row->pos_type === 'G';
            if ($goalie) {
                if ($row->goalie_started) {
                    $records[$row->nhl_game_id]['starters'][$row->nhl_team_id] = (int) $row->nhl_player_id;
                }

                continue;
            }
            $records[$row->nhl_game_id]['players'][$row->nhl_player_id] = [
                'id' => (int) $row->nhl_player_id, 'team' => (int) $row->nhl_team_id,
                'name' => $row->full_name, 'role' => $row->position === 'D' || $row->pos_type === 'D' ? 'D' : 'F',
                'seconds' => [], 'counts' => [], 'unclassified' => false,
            ];
        }
        foreach (DB::table('nhl_player_game_strength_summaries')->whereIn('nhl_game_id', $ids)
            ->get(['nhl_game_id', 'nhl_player_id', 'strength', 'toi']) as $row) {
            if (isset($records[$row->nhl_game_id]['players'][$row->nhl_player_id])) {
                $records[$row->nhl_game_id]['players'][$row->nhl_player_id]['seconds'][$row->strength] = (float) $row->toi;
            }
        }
        $source = DB::table('nhl_shot_attempts_facts as f')->whereIn('f.nhl_game_id', $ids)
            ->where('f.is_shot_attempt', true)->whereIn('f.event_type', ['shot-on-goal', 'goal', 'missed-shot', 'blocked-shot'])
            ->where(fn ($query) => $query->whereNull('f.period_type')->orWhere('f.period_type', '<>', 'SO'))
            ->where(fn ($query) => $query->whereNull('f.is_empty_net')->orWhere('f.is_empty_net', false));
        foreach ((clone $source)->distinct()->pluck('f.nhl_game_id') as $id) {
            $records[$id]['source'] = true;
        }
        $classified = (clone $source)->select(['f.nhl_game_id', 'f.team_id', 'f.shooter_player_id', 'f.event_type', 'f.period'])
            ->selectRaw("CASE WHEN UPPER(f.strength) IN ('EV','PP','PK') THEN UPPER(f.strength) ELSE UPPER(f.strength_bucket) END as lane")
            ->selectRaw($this->bucketExpression.' as bucket_key');
        $ppGoals = DB::table('nhl_shot_attempts_facts as f')->whereIn('f.nhl_game_id', $ids)
            ->where('f.event_type', 'goal')
            ->where(fn ($query) => $query->whereNull('f.period_type')->orWhere('f.period_type', '<>', 'SO'))
            ->whereRaw("CASE WHEN UPPER(f.strength) IN ('EV','PP','PK') THEN UPPER(f.strength) ELSE UPPER(f.strength_bucket) END = 'PP'")
            ->groupBy('f.nhl_game_id', 'f.team_id')->get(['f.nhl_game_id', 'f.team_id', DB::raw('COUNT(*) goals')]);
        foreach ($ppGoals as $row) {
            $records[$row->nhl_game_id]['official_pp_goals'][$row->team_id] = (int) $row->goals;
        }
        $grouped = DB::query()->fromSub($classified, 'e')
            ->where(fn ($query) => $query->whereIn('bucket_key', $this->filter['keys'])->orWhereNull('lane')->orWhereNotIn('lane', ['EV', 'PP', 'PK']))
            ->groupBy('nhl_game_id', 'team_id', 'shooter_player_id', 'lane', 'bucket_key')
            ->select(['nhl_game_id', 'team_id', 'shooter_player_id', 'lane', 'bucket_key'])
            ->selectRaw("COUNT(*) sat, SUM(CASE WHEN event_type IN ('shot-on-goal','goal') THEN 1 ELSE 0 END) sog, SUM(CASE WHEN event_type='goal' THEN 1 ELSE 0 END) goals")
            ->selectRaw('SUM(CASE WHEN period IS NULL THEN 1 ELSE 0 END) missing_period')
            ->selectRaw("SUM(CASE WHEN period<=3 THEN 1 ELSE 0 END) reg_sat, SUM(CASE WHEN period<=3 AND event_type IN ('shot-on-goal','goal') THEN 1 ELSE 0 END) reg_sog, SUM(CASE WHEN period<=3 AND event_type='goal' THEN 1 ELSE 0 END) reg_goals");
        foreach ($grouped->get() as $row) {
            $record = &$records[$row->nhl_game_id];
            $record['missing_period'] = $record['missing_period'] || (int) $row->missing_period > 0;
            if (! in_array($row->lane, ['EV', 'PP', 'PK'], true)) {
                $record['unclassified'] = true;
                if (isset($record['players'][$row->shooter_player_id])) {
                    $record['players'][$row->shooter_player_id]['unclassified'] = true;
                }
                unset($record);

                continue;
            }
            foreach (['sat', 'sog', 'goals'] as $field) {
                $record['counts'][$row->team_id][$row->lane][$row->bucket_key][$field]
                    = ($record['counts'][$row->team_id][$row->lane][$row->bucket_key][$field] ?? 0) + (int) $row->{$field};
                $record['actual'][$row->team_id][$row->lane][$field]
                    = ($record['actual'][$row->team_id][$row->lane][$field] ?? 0) + (int) $row->{'reg_'.$field};
            }
            if (isset($record['players'][$row->shooter_player_id])
                && $record['players'][$row->shooter_player_id]['team'] === (int) $row->team_id) {
                $record['players'][$row->shooter_player_id]['counts'][$row->lane][$row->bucket_key]
                    = ['sat' => (int) $row->sat, 'sog' => (int) $row->sog, 'goals' => (int) $row->goals];
                $record['player_actual'][$row->shooter_player_id][$row->lane][$row->bucket_key]
                    = ['sat' => (int) $row->reg_sat, 'sog' => (int) $row->reg_sog, 'goals' => (int) $row->reg_goals];
            } else {
                $record['unmatched_shooter'] = true;
            }
            unset($record);
        }
        if (DB::connection()->getDriverName() !== 'pgsql') {
            throw new DomainException('The custom historical clock reader requires PostgreSQL range unions.');
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $clocks = DB::select("WITH lanes AS (
            SELECT us.nhl_game_id, us.team_id,
                CASE WHEN u.unit_type IN ('PP','PK') THEN u.unit_type ELSE 'EV' END lane,
                range_agg(int4range(GREATEST(us.start_game_seconds,0),us.end_game_seconds,'[)')) spans,
                range_agg(int4range(LEAST(GREATEST(us.start_game_seconds,0),3600),LEAST(us.end_game_seconds,3600),'[)')) reg_spans
            FROM nhl_unit_shifts us JOIN nhl_units u ON u.id=us.unit_id
            WHERE us.nhl_game_id IN ($placeholders) AND u.unit_type IN ('F','D','PP','PK')
                AND us.end_game_seconds>GREATEST(us.start_game_seconds,0)
            GROUP BY 1,2,3)
            SELECT nhl_game_id,team_id,lane,
                (SELECT COALESCE(SUM(upper(span)-lower(span)),0) FROM unnest(spans) span) seconds,
                (SELECT COALESCE(SUM(upper(span)-lower(span)),0) FROM unnest(reg_spans) span) reg_seconds
            FROM lanes", $ids);
        foreach ($clocks as $row) {
            $records[$row->nhl_game_id]['clocks'][$row->team_id][$row->lane] = (float) $row->seconds;
            $records[$row->nhl_game_id]['reg_clocks'][$row->team_id][$row->lane] = (float) $row->reg_seconds;
        }
        foreach ($games as $game) {
            $record = &$records[$game->nhl_game_id];
            $record['valid'] = $record['source'] && ! $record['unclassified'] && ! $record['missing_period'];
            foreach ([$game->home_team_id, $game->away_team_id] as $team) {
                $record['valid'] = $record['valid'] && abs(array_sum($record['reg_clocks'][$team] ?? []) - 3600) <= 1;
            }
            unset($record);
        }

        return $records;
    }

    /** Fetch only the current model/version contexts for this bounded Test batch. */
    protected function contexts(array $games): array
    {
        $ids = array_map(fn (object $game): int => (int) $game->nhl_game_id,
            array_values(array_filter($games, fn (object $game): bool => (string) $game->season_id === $this->metadata['test_season'])));
        $contexts = ['teams' => [], 'players' => []];
        if ($ids === []) {
            return $contexts;
        }
        foreach (DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->metadata['model_id'])
            ->where('context_version', $this->metadata['context_version'])->whereIn('nhl_game_id', $ids)
            ->get(['id', 'nhl_game_id', 'nhl_team_id', 'source_cutoff_at', 'schedule_metrics', 'metrics']) as $row) {
            $contexts['teams'][$row->nhl_game_id][$row->nhl_team_id] = $row;
        }
        foreach (DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->metadata['model_id'])
            ->where('context_version', $this->metadata['context_version'])->whereIn('nhl_game_id', $ids)
            ->get(['id', 'nhl_game_id', 'nhl_player_id', 'nhl_team_id', 'team_context_id', 'source_cutoff_at']) as $row) {
            $contexts['players'][$row->nhl_game_id][$row->nhl_player_id] = $row;
        }

        return $contexts;
    }

    /** Resolve defensive history fallbacks without discarding measured zero-attempt windows. */
    private function allowances(object $game, NhlCustomGameDefense $defense): array
    {
        $out = [];
        foreach ([$game->home_team_id, $game->away_team_id] as $team) {
            foreach (['EV', 'PP', 'PK'] as $lane) {
                foreach ($this->filter['keys'] as $key) {
                    try {
                        $resolved = $defense->resolveAllowance((int) $team, $lane, $key,
                            match ($lane) {
                                'EV' => array_slice($this->teamRecent[$team] ?? [], -20),
                                'PK' => array_values($this->pkDefenseSeasons[(string) ((int) $game->season_id - 10001)][$team] ?? []),
                                default => null,
                            });
                        $out[$team][$lane][$key] = $resolved['value'];
                        $this->allowanceSources[$game->nhl_game_id][$team][$lane][$key] = $resolved['source'];
                    } catch (DomainException) {
                        $out[$team][$lane][$key] = null;
                    }
                }
            }
        }

        return $out;
    }

    /** Supply inputs from prior history only; the target record contributes lineup identities and integrity checks. */
    private function input(object $game, array $record, array $contexts, array $allowances, NhlCustomGameDefense $defense, bool $prospective = false, bool $allowEmptyTeams = false): array
    {
        if (! $prospective && (! $record['valid'] || $record['unmatched_shooter'])) {
            throw new DomainException('Target source facts, regulation clocks or shooter identities are incomplete.');
        }
        $confidence = app(NhlSatModelPredictionService::class);
        $skaterConfidence = $this->preparedReading ? collect($this->preparedConfidence)
            : $confidence->confidenceScores($this->metadata['model_id'], array_keys($record['players']));
        $goalieIds = array_values(array_unique(array_map('intval', array_filter($record['starters'] ?? []))));
        $goalieConfidence = $this->preparedReading ? $this->preparedGoalieConfidence
            : $confidence->goalieConfidenceBuckets($this->metadata['model_id'], $goalieIds, $this->filter['keys']);
        $input = ['game_id' => (int) $game->nhl_game_id, 'source_cutoff_at' => $game->prediction_cutoff_at ?? $game->start_time_utc,
            'retained_bucket_keys' => $this->filter['keys'],
            'conversion_profile_sources' => $this->conversionReferences['provenance'] ?? null,
            'conversion_profile_references' => array_intersect_key($this->conversionReferences, array_flip(['buckets', 'strengths'])),
            'teams' => [], 'league_usage_seconds' => [], 'league_pk_probability' => $this->leaguePk((string) $game->season_id)];
        if ($prospective) {
            $input['context_source_date'] = $this->contextSourceDate($game, $record, $contexts);
            $input['context_refresh_needed'] = (bool) ($game->future_context_fallback ?? false);
        }
        foreach (['EV', 'PP', 'PK'] as $lane) {
            $reference = $this->league[$lane] ?? [];
            if (($reference['games'] ?? 0) <= 0 || ($reference['seconds'] ?? 0) <= 0) {
                throw new DomainException('Train player exposure is unavailable.');
            }
            $input['league_usage_seconds'][$lane] = $reference['seconds'] / $reference['games'];
        }
        foreach (['away' => $game->away_team_id, 'home' => $game->home_team_id] as $venue => $team) {
            $opponent = $venue === 'away' ? $game->home_team_id : $game->away_team_id;
            $context = $contexts['teams'][$game->nhl_game_id][$team] ?? null;
            $this->assertCutoff($context, $game);
            $schedule = json_decode($context->schedule_metrics, true, 512, JSON_THROW_ON_ERROR);
            if (! is_bool($schedule['back_to_back'] ?? null) || ! is_int($schedule['games_including_target_last_7_days'] ?? null)) {
                throw new DomainException('Schedule classification is unavailable.');
            }
            $teamTrain = $this->teamTrain[$team] ?? [];
            $shareDenominator = ($teamTrain['own_opps'] ?? 0) + ($teamTrain['opponent_opps'] ?? 0);
            $shareSource = 'team_train';
            if ($shareDenominator <= 0) {
                $teamTrain = ['own_opps' => array_sum(array_column($this->teamTrain, 'own_opps')),
                    'opponent_opps' => array_sum(array_column($this->teamTrain, 'opponent_opps'))];
                $shareDenominator = $teamTrain['own_opps'] + $teamTrain['opponent_opps'];
                $shareSource = 'league_train';
                if ($shareDenominator <= 0) {
                    throw new DomainException('Train league opportunity evidence is unavailable.');
                }
            }
            $recent = array_slice($this->teamRecent[$team] ?? [], -10);
            $allowed = $recent !== [] && ! in_array(null, array_column($recent, 'opponent_opps'), true)
                ? array_sum(array_column($recent, 'opponent_opps')) / count($recent) : null;
            $five = array_slice($this->teamRecent[$team] ?? [], -5);
            $allowedSource = 'last_5';
            $ppAllowed = $five !== [] && ! in_array(false, array_column($five, 'valid'), true)
                ? array_sum(array_column($five, 'pp_allowed')) / count($five) : null;
            if ($ppAllowed === null) {
                $history = $this->teamTrain[$team] ?? [];
                $allowedSource = 'team_train';
                if (($history['pp_allowed_games'] ?? 0) <= 0) {
                    $history = ['pp_allowed' => array_sum(array_column($this->teamTrain, 'pp_allowed')),
                        'pp_allowed_games' => array_sum(array_column($this->teamTrain, 'pp_allowed_games'))];
                    $allowedSource = 'league_train';
                }
                if (($history['pp_allowed_games'] ?? 0) <= 0) {
                    throw new DomainException('Train league PP goal history is unavailable.');
                }
                $ppAllowed = $history['pp_allowed'] / $history['pp_allowed_games'];
            }
            $side = ['id' => (int) $team, 'abbrev' => $venue === 'away' ? $game->away_team_abbrev : $game->home_team_abbrev,
                'context_id' => $context->id === null ? null : (int) $context->id, 'starting_goalie_id' => $record['starters'][$team] ?? null,
                'goalie_confidence_buckets' => isset($record['starters'][$team])
                    ? ($goalieConfidence[(int) $record['starters'][$team]] ?? []) : null,
                'lineup' => $record['lineups'][$team] ?? null,
                'lineup_source' => $record['lineup_sources'][$team] ?? 'historical_participants', 'schedule' => $schedule,
                'context_provenance' => ['game_id' => isset($context->nhl_game_id) ? (int) $context->nhl_game_id : null,
                    'source_cutoff_at' => $context->source_cutoff_at],
                'context_source' => $context->evidence_source ?? ($prospective ? 'transient_prior_results' : 'saved_model_snapshot'),
                'team_metrics' => json_decode($context->metrics, true, 512, JSON_THROW_ON_ERROR),
                'train_opportunity_share' => $teamTrain['own_opps'] / $shareDenominator,
                'train_opportunity_share_source' => $shareSource,
                'pk_opportunities_l10' => $allowed,
                'pp_allowed_l5' => $ppAllowed, 'pp_allowed_source' => $allowedSource,
                'pk_probability' => $this->teamPk((int) $team, (string) $game->season_id),
                'pp_offense_l20' => 0.0, 'pp_offense_sources' => [], 'players' => []];
            foreach ($record['players'] as $id => $player) {
                if ($player['team'] !== (int) $team) {
                    continue;
                }
                $playerContext = $contexts['players'][$game->nhl_game_id][$id] ?? null;
                $this->assertCutoff($playerContext, $game);
                if (! ($game->future_context_fallback ?? false) && (int) $playerContext->team_context_id !== (int) $context->id) {
                    throw new DomainException('Player context does not reference this team context.');
                }
                $prepared = ['context_provenance' => ['game_id' => $playerContext->nhl_game_id ?? null,
                    'source_cutoff_at' => $playerContext->source_cutoff_at,
                    'team_context_id' => $playerContext->team_context_id,
                    'source' => isset($this->forecastRawPlayers[$id]) ? 'prior_results_fallback'
                        : (($game->future_context_fallback ?? false) ? 'latest_available_model_snapshot' : 'saved_model_snapshot')],
                    'name' => $player['name'], 'role' => $player['role'], 'context_id' => $playerContext->id === null ? null : (int) $playerContext->id,
                    'confidence_score' => $skaterConfidence->get((int) $id),
                    'line_key' => $player['line_key'] ?? null,
                    'usage' => [], 'complete' => [], 'buckets' => [], 'history' => []];
                foreach (['EV', 'PP', 'PK'] as $lane) {
                    $sources = $this->sources((int) $id, $lane, (string) $game->season_id, $playerContext);
                    if ($lane === 'PP') {
                        $ppSources = $sources;
                    }
                    $t = $sources['train'];
                    $ten = $sources['last_10'];
                    $usage = $ten !== null && $ten['games'] > 0 ? $ten['seconds'] / $ten['games'] : null;
                    $validRate = $t !== null && $ten !== null && $t['seconds'] > 0 && $ten['seconds'] > 0;
                    $prepared['usage'][$lane] = $usage;
                    $prepared['complete'][$lane] = $usage !== null && ($usage === 0.0 || $validRate);
                    foreach ($sources as $window => $values) {
                        $prepared['history'][$lane][$window] = $values === null ? null
                            : ['games' => $values['games'], 'seconds' => $values['seconds'],
                                'sat' => $values['totals']['sat'] ?? array_sum(array_column($values['buckets'], 'sat')),
                                'sog' => $values['totals']['sog'] ?? array_sum(array_column($values['buckets'], 'sog')),
                                'goals' => $values['totals']['goals'] ?? array_sum(array_column($values['buckets'], 'goals'))];
                    }
                    foreach ($this->filter['keys'] as $key) {
                        $league = $this->league[$lane];
                        $trainRate = $t !== null && $t['seconds'] > 0 ? 3600 * ($t['buckets'][$key]['sat'] ?? 0) / $t['seconds'] : 0.0;
                        $recentRate = $ten !== null && $ten['seconds'] > 0 ? 3600 * ($ten['buckets'][$key]['sat'] ?? 0) / $ten['seconds'] : 0.0;
                        $trainWeight = (float) config('nhl-custom-prediction.train_rate_weight');
                        $rate = $validRate ? $trainWeight * $trainRate + (1 - $trainWeight) * $recentRate
                            : 3600 * ($league['buckets'][$key]['sat'] ?? 0) / $league['seconds'];
                        if ($rate <= 0) {
                            continue;
                        }
                        $reference = $validRate ? $this->defensiveReference((int) $id, $lane, $key, $trainRate, $recentRate, $defense)
                            : ['value' => 1.0, 'sources' => ['league_train' => 1.0]];
                        $allowance = $allowances[$opponent][$lane][$key] ?? null;
                        if ($allowance === null || $reference === null) {
                            throw new DomainException('A required defensive allowance/reference is unavailable.');
                        }
                        $sogWindow = match ($lane) {
                            'EV' => 'last_20', 'PP' => 'last_5', 'PK' => 'train'
                        };
                        $sogSource = $sources[$sogWindow];
                        $goalSource = $lane === 'PP' ? $sources['season_to_date'] : ($this->train[$id][$lane] ?? null);
                        $evGoal = $lane === 'EV' ? $this->evGoalConversion(
                            $goalSource,
                            $this->teamTrainBuckets[$team] ?? [],
                            $league,
                            $key,
                        ) : null;
                        $prepared['buckets'][$lane][$key] = ['sat_per_60' => $rate,
                            'defense_allowance' => $allowance, 'defense_reference' => $reference['value'],
                            'defense_allowance_source' => $this->allowanceSources[$game->nhl_game_id][$opponent][$lane][$key],
                            'defense_reference_sources' => $reference['sources'],
                            'sog_probability' => $this->conversion($sogSource, $league, $key, 'sog', 'sat', $lane),
                            'goal_probability' => $evGoal['probability'] ?? $this->conversion($goalSource, $league, $key, 'goals', 'sog', $lane),
                            'sog_source' => ($sogSource['buckets'][$key]['sat'] ?? 0) > 0
                                ? $sogWindow : $this->leagueConversionSource($lane, $key, 'sat', $league),
                            'goal_source' => $evGoal['source'] ?? (($goalSource['buckets'][$key]['sog'] ?? 0) > 0
                                ? ($lane === 'PK' ? 'train_player_bucket' : 'season_to_date')
                                : $this->leagueConversionSource($lane, $key, 'sog', $league)),
                            'personal_sog_sample' => $sogSource['buckets'][$key]['sat'] ?? null,
                            'personal_goal_sample' => $goalSource['buckets'][$key]['sog'] ?? null,
                            'source' => $validRate ? 'train_l10' : 'train_league_fallback'];
                        if ($evGoal !== null) {
                            $prepared['buckets'][$lane][$key]['goal_conversion'] = $evGoal['evidence'];
                        }
                    }
                }
                // PK is processed last; PP allocation must keep its own PP source windows.
                $sources = $ppSources;
                $twenty = $sources['last_20'];
                $goalSource = 'last_20';
                if ($twenty === null || $twenty['games'] <= 0) {
                    $twenty = $sources['train'];
                    $goalSource = 'player_train';
                }
                if ($twenty === null || $twenty['games'] <= 0) {
                    $twenty = $this->league['PP'] ?? null;
                    $goalSource = 'league_train';
                }
                if ($twenty === null || $twenty['games'] <= 0) {
                    throw new DomainException('Train league player PP goal history is unavailable.');
                }
                $side['pp_offense_sources'][$id] = $goalSource;
                $prepared['pp_goals_per_game'] = ($twenty['totals']['goals']
                    ?? array_sum(array_column($twenty['buckets'], 'goals'))) / $twenty['games'];
                $prepared['pp_goals_source'] = $goalSource;
                $side['pp_offense_l20'] += $prepared['pp_goals_per_game'];
                $side['players'][$id] = $prepared;
            }
            if ($side['players'] === [] && ! $allowEmptyTeams) {
                throw new DomainException('No skater lineup is available.');
            }
            $input['teams'][$venue] = $side;
        }

        return $input;
    }

    /** Match current snapshot provenance to the target cutoff exactly. */
    private function assertCutoff(?object $context, object $game): void
    {
        $cutoff = $game->prediction_cutoff_at ?? $game->start_time_utc;
        if (($game->future_context_fallback ?? false) && $context !== null && $context->source_cutoff_at
            && CarbonImmutable::parse($context->source_cutoff_at, 'UTC')->lte(CarbonImmutable::parse($cutoff, 'UTC'))) {
            return;
        }
        if (! $context || ! $cutoff || ! $context->source_cutoff_at
            || CarbonImmutable::parse($context->source_cutoff_at, 'UTC')->timestamp
            !== CarbonImmutable::parse($cutoff, 'UTC')->timestamp) {
            throw new DomainException('A current model-owned pregame snapshot is missing or has a different cutoff.');
        }
    }

    /** Pool exposure before computing rates, retaining zero-strength appearances. */
    private function pool(array $records, string $lane, bool $raw = false): ?array
    {
        if ($records === []) {
            return null;
        }
        $out = ['games' => 0, 'seconds' => 0.0, 'buckets' => []];
        foreach ($records as $record) {
            if (! ($record['valid'][$lane] ?? false)) {
                return null;
            }
            $this->merge($out, $record, $lane, ! $this->useSavedPlayerAggregates || $raw);
        }

        return $out;
    }

    /** Aggregate a valid appearance without averaging individual percentages. */
    private function merge(array &$target, array $record, string $lane, bool $includeAggregates = true): void
    {
        if ($includeAggregates) {
            $target['games'] = ($target['games'] ?? 0) + 1;
            $target['seconds'] = ($target['seconds'] ?? 0) + ($record['seconds'][$lane] ?? 0);
        }
        foreach ($record['counts'][$lane] ?? [] as $key => $values) {
            foreach (['sat', 'sog', 'goals'] as $metric) {
                $target['buckets'][$key][$metric] = ($target['buckets'][$key][$metric] ?? 0) + $values[$metric];
            }
        }
        $target['buckets'] ??= [];
    }

    /** LSeason and season-to-date with incomplete source appearances remain unavailable. */
    private function sources(int $id, string $lane, string $season, ?object $context = null): array
    {
        $previous = $this->seasons[(string) ((int) $season - 10001)][$id][$lane] ?? null;
        $current = $this->seasons[$season][$id][$lane] ?? null;

        $sources = ['train' => $this->train[$id][$lane] ?? null,
            'last_game' => $this->pool(array_slice($this->recent[$id] ?? [], -1), $lane, isset($this->forecastRawPlayers[$id])),
            'last_5' => $this->pool(array_slice($this->recent[$id] ?? [], -5), $lane, isset($this->forecastRawPlayers[$id])),
            'last_10' => $this->pool(array_slice($this->recent[$id] ?? [], -10), $lane, isset($this->forecastRawPlayers[$id])),
            'last_20' => $this->pool(array_slice($this->recent[$id] ?? [], -20), $lane, isset($this->forecastRawPlayers[$id])),
            'last_season' => ($previous['missing'] ?? true) ? null : $previous,
            'season_to_date' => ($current['missing'] ?? true) ? null : $current];

        if (! $this->useSavedPlayerAggregates || isset($this->forecastRawPlayers[$id])) {
            return $sources;
        }

        $metrics = json_decode($context->metrics ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        if (($metrics['individual_strength_version'] ?? null) !== 1) {
            throw new DomainException('Saved individual-strength pregame aggregates are unavailable.');
        }
        foreach ($sources as $window => $source) {
            $values = $metrics['strength'][$lane][$window] ?? null;
            $sources[$window] = $this->savedPlayerSource($values, $source, $window);
        }

        return $sources;
    }

    /** Reuse exact saved counts/exposure; only per-bucket counts are assembled by this reader. */
    private function savedPlayerSource(?array $values, ?array $source, string $window): ?array
    {
        if ($values === null) {
            throw new DomainException('Saved individual-strength pregame window '.$window.' is unavailable.');
        }
        foreach (['games', 'toi_seconds', 'sat', 'sog', 'goals', 'individual_missing_games'] as $field) {
            if (! array_key_exists($field, $values)) {
                throw new DomainException('Saved individual-strength pregame window '.$window.' is incomplete.');
            }
        }
        if ($values['games'] === 0 || ($window !== 'train' && $values['individual_missing_games'] > 0)) {
            return null;
        }
        foreach (['games', 'toi_seconds', 'sat', 'sog', 'goals', 'individual_missing_games'] as $field) {
            if (! is_numeric($values[$field]) || ! is_finite((float) $values[$field]) || $values[$field] < 0) {
                throw new DomainException('Saved individual-strength pregame window '.$window.' has invalid counts.');
            }
        }
        if ($source === null) {
            throw new DomainException('Bucket history does not support saved pregame window '.$window.'.');
        }

        return ['games' => (int) $values['games'], 'seconds' => (float) $values['toi_seconds'],
            'totals' => array_intersect_key($values, array_flip(['sat', 'sog', 'goals'])),
            'buckets' => $source['buckets']];
    }

    /**
     * Use retained Train SAT, not SOG or saved overall totals, to weight EV bucket conversion.
     *
     * @param  array<string, mixed>|null  $personal  Raw personal Train buckets, independent of saved aggregate exposure.
     * @param  array<string, mixed>  $team  All eligible skaters' Train buckets for the upcoming team.
     * @param  array<string, mixed>  $league  Frozen retained EV Train reference.
     * @return array{probability: float, source: string, evidence: array<string, mixed>}
     */
    private function evGoalConversion(?array $personal, array $team, array $league, string $key): array
    {
        $rule = config('nhl-custom-prediction.ev_goal_conversion');
        $minimum = $rule['minimum_train_sat'] ?? null;
        $blend = $rule['low_volume_weights'] ?? [];
        if (! is_int($minimum) || $minimum < 1 || ! is_array($blend) || count($blend) !== 3
            || array_diff(['player', 'team', 'league'], array_keys($blend)) !== []) {
            throw new DomainException('Configure the EV Train bucket reliability rule before predicting.');
        }
        foreach ($blend as $weight) {
            if (! is_numeric($weight) || ! is_finite((float) $weight) || $weight < 0 || $weight > 1) {
                throw new DomainException('EV bucket reliability weights must be finite probabilities.');
            }
        }
        if (abs(array_sum($blend) - 1.0) > 0.000000001) {
            throw new DomainException('EV bucket reliability weights must sum to one.');
        }

        $sat = (int) ($personal['buckets'][$key]['sat'] ?? 0);
        $rates = [
            'player' => $this->conversion($personal, $league, $key, 'goals', 'sog'),
            'team' => $this->conversion($team, $league, $key, 'goals', 'sog'),
            'league' => $this->conversion(null, $league, $key, 'goals', 'sog'),
        ];
        $weights = $sat >= $minimum ? ['player' => 1.0, 'team' => 0.0, 'league' => 0.0] : $blend;
        $probability = 0.0;
        foreach ($weights as $component => $weight) {
            $probability += $weight * $rates[$component];
        }
        $source = $sat < $minimum ? 'train_player_team_league_blend'
            : ((($personal['buckets'][$key]['sog'] ?? 0) > 0) ? 'train_player_bucket'
                : $this->leagueConversionSource('EV', $key, 'sog', $league));

        return ['probability' => $probability, 'source' => $source,
            'evidence' => ['train_sat' => $sat, 'minimum_train_sat' => $minimum,
                'weights' => $weights, 'probabilities' => $rates,
                'league_source' => $this->leagueConversionSource('EV', $key, 'sog', $league)]];
    }

    /** Personal observed zeros are supported; only missing denominators reach league fallback. */
    private function conversion(?array $source, array $league, string $key, string $numerator, string $denominator, string $lane = 'EV'): float
    {
        if (($source['buckets'][$key][$denominator] ?? 0) > 0) {
            return ($source['buckets'][$key][$numerator] ?? 0) / $source['buckets'][$key][$denominator];
        }
        $profile = $this->profileConversion($lane, $key, $denominator, ($league['buckets'][$key][$denominator] ?? 0) <= 0);
        if ($profile !== null) {
            return $profile['probability'];
        }
        if (($league['buckets'][$key][$denominator] ?? 0) > 0) {
            return ($league['buckets'][$key][$numerator] ?? 0) / $league['buckets'][$key][$denominator];
        }
        if ($denominator === 'sat') {
            throw new DomainException('The matching Train league bucket SAT denominator is unavailable.');
        }
        $den = array_sum(array_column($league['buckets'], $denominator));
        if ($den <= 0) {
            throw new DomainException('Train league conversion denominator is unavailable.');
        }

        return array_sum(array_column($league['buckets'], $numerator)) / $den;
    }

    /** Resolve only the matching strength; goal-only pooled fallback mirrors the existing raw ladder. */
    private function profileConversion(string $lane, string $key, string $denominator, bool $allowStrength = true): ?array
    {
        $field = $denominator === 'sat' ? 'source_sat' : 'source_sog';
        $expected = $denominator === 'sat' ? 'expected_sog' : 'expected_goals';
        $bucket = $this->conversionReferences['buckets'][$lane][$key] ?? [];
        if (($bucket[$field] ?? 0) > 0) {
            return ['probability' => min(1.0, $bucket[$expected] / $bucket[$field]),
                'source' => 'smoothed_train_league_bucket'];
        }
        $strength = $this->conversionReferences['strengths'][$lane] ?? [];
        if ($allowStrength && $denominator === 'sog' && ($strength[$field] ?? 0) > 0) {
            return ['probability' => min(1.0, $strength[$expected] / $strength[$field]),
                'source' => 'smoothed_train_league_strength'];
        }

        return null;
    }

    /** Archive the actual fallback used, including raw fallback when that profile denominator is absent. */
    private function leagueConversionSource(string $lane, string $key, string $denominator, array $league): string
    {
        return $this->profileConversion($lane, $key, $denominator, ($league['buckets'][$key][$denominator] ?? 0) <= 0)['source']
            ?? ((($league['buckets'][$key][$denominator] ?? 0) > 0) ? 'train_league_bucket' : 'train_league_strength');
    }

    /** Weight the two source-window defensive references by their offensive rate contributions. */
    private function defensiveReference(int $id, string $lane, string $key, float $trainRate, float $recentRate, NhlCustomGameDefense $defense): ?array
    {
        $trainSum = $trainSeconds = 0.0;
        $trainSources = $recentSources = [];
        foreach ($this->trainOpponents[$id][$lane] ?? [] as $opponent => $seconds) {
            if ($seconds <= 0) {
                continue;
            }
            $resolved = $defense->resolveAllowance((int) $opponent, $lane, $key);
            $trainSum += $seconds * $resolved['value'];
            $trainSeconds += $seconds;
            $trainSources[$resolved['source']] = ($trainSources[$resolved['source']] ?? 0) + $seconds;
        }
        $recentSum = $recentSeconds = 0.0;
        foreach (array_slice($this->recent[$id] ?? [], -10) as $record) {
            $seconds = $record['seconds'][$lane] ?? 0;
            if ($seconds <= 0) {
                continue;
            }
            $value = $this->pastAllowances[$record['game_id']][$record['opponent']][$lane][$key] ?? null;
            $source = $this->allowanceSources[$record['game_id']][$record['opponent']][$lane][$key] ?? null;
            if ($value === null) {
                $resolved = $defense->resolveAllowance((int) $record['opponent'], $lane, $key);
                $value = $resolved['value'];
                $source = $resolved['source'];
            }
            $recentSum += $seconds * $value;
            $recentSeconds += $seconds;
            $recentSources[$source] = ($recentSources[$source] ?? 0) + $seconds;
        }
        if ($trainSeconds <= 0 || $recentSeconds <= 0 || $trainRate + $recentRate <= 0) {
            return null;
        }

        $weight = (float) config('nhl-custom-prediction.train_rate_weight');
        $totalRate = $weight * $trainRate + (1 - $weight) * $recentRate;
        $sources = [];
        foreach ([[$trainSources, $trainSeconds, $weight * $trainRate],
            [$recentSources, $recentSeconds, (1 - $weight) * $recentRate]] as [$counts, $seconds, $rate]) {
            foreach ($counts as $source => $time) {
                $sources[$source] = ($sources[$source] ?? 0) + $rate * $time / $seconds / $totalRate;
            }
        }

        return ['value' => ($weight * $trainRate * $trainSum / $trainSeconds
            + (1 - $weight) * $recentRate * $recentSum / $recentSeconds) / $totalRate, 'sources' => $sources];
    }

    /** PK success is opponent PP goals/opportunities; start the target season from Train only. */
    private function teamPk(int $team, string $season): float
    {
        $row = $this->teamSeason[$season][$team] ?? [];
        if (($row['pk_opps'] ?? 0) <= 0) {
            $row = $this->teamTrain[$team] ?? [];
        }
        if (($row['pk_opps'] ?? 0) <= 0) {
            return $this->leaguePk($season);
        }

        return 1 - $row['official_pp_allowed'] / $row['pk_opps'];
    }

    /** Pool the league PK numerator and denominator, never team percentages. */
    private function leaguePk(string $season): float
    {
        $rows = $this->teamSeason[$season] ?? [];
        if (array_sum(array_column($rows, 'pk_opps')) <= 0) {
            $rows = $this->teamTrain;
        }
        $opportunities = array_sum(array_column($rows, 'pk_opps'));
        if ($opportunities <= 0) {
            throw new DomainException('League PK reference is unavailable.');
        }

        return 1 - array_sum(array_column($rows, 'official_pp_allowed')) / $opportunities;
    }

    /** Advance all player and team histories only after the two-sided target input has been yielded. */
    private function advance(object $game, array $record, bool $isTrain): void
    {
        $this->advancePlayers($game, $record, $isTrain);
        $this->advanceTeams($game, $record, $isTrain);
    }

    /** Advance personal counts without rebuilding unchanged players or global references. */
    private function advancePlayers(object $game, array $record, bool $isTrain, bool $includeGlobal = true): void
    {
        foreach ($record['players'] as $id => $player) {
            $keepPersonal = ($this->forecastPlayerIds === null || isset($this->forecastPlayerIds[$id]))
                && (! isset($this->forecastPlayerCutoffs[$id])
                    || CarbonImmutable::parse($game->start_time_utc, 'UTC')->timestamp < $this->forecastPlayerCutoffs[$id]);
            $opponent = $player['team'] === (int) $game->home_team_id ? (int) $game->away_team_id : (int) $game->home_team_id;
            $current = [...$player, 'game_id' => $game->nhl_game_id, 'opponent' => $opponent, 'valid' => []];
            foreach (['EV', 'PP', 'PK'] as $lane) {
                $current['valid'][$lane] = $record['source'] && $player['seconds'] !== [] && ! $player['unclassified']
                    && (($player['seconds'][$lane] ?? 0) > 0 || array_sum(array_column($player['counts'][$lane] ?? [], 'sat')) === 0);
                if ($includeGlobal && $isTrain && $current['valid'][$lane]) {
                    $this->league[$lane] ??= ['games' => 0, 'seconds' => 0.0, 'buckets' => []];
                    $this->merge($this->league[$lane], $current, $lane);
                    if ($lane === 'EV') {
                        $this->teamTrainBuckets[$player['team']] ??= ['buckets' => []];
                        $this->merge($this->teamTrainBuckets[$player['team']], $current, $lane, false);
                    }
                }
                if (! $keepPersonal) {
                    continue;
                }
                $target = &$this->seasons[$game->season_id][$id][$lane];
                $target ??= ['games' => 0, 'seconds' => 0.0, 'buckets' => [], 'missing' => false];
                $target['missing'] = $target['missing'] || ! $current['valid'][$lane];
                if ($current['valid'][$lane]) {
                    $this->merge($target, $current, $lane, ! $this->useSavedPlayerAggregates || isset($this->forecastRawPlayers[$id]));
                    if ($isTrain) {
                        $this->train[$id][$lane] ??= ['games' => 0, 'seconds' => 0.0, 'buckets' => []];
                        $this->merge($this->train[$id][$lane], $current, $lane, ! $this->useSavedPlayerAggregates || isset($this->forecastRawPlayers[$id]));
                        $this->trainOpponents[$id][$lane][$opponent]
                            = ($this->trainOpponents[$id][$lane][$opponent] ?? 0) + ($player['seconds'][$lane] ?? 0);
                    }
                }
                unset($target);
            }
            if ($keepPersonal) {
                $this->recent[$id][] = $current;
                if (count($this->recent[$id]) > 20) {
                    array_shift($this->recent[$id]);
                }
            }
        }
    }

    /** Advance only source team timelines for ordinary replay or added-player reference recovery. */
    private function advanceTeams(object $game, array $record, bool $isTrain): void
    {
        foreach (['home' => $game->home_team_id, 'away' => $game->away_team_id] as $venue => $team) {
            $other = $venue === 'home' ? $game->away_team_id : $game->home_team_id;
            $own = $venue === 'home' ? $game->home_pp_opportunities : $game->away_pp_opportunities;
            $opponent = $venue === 'home' ? $game->away_pp_opportunities : $game->home_pp_opportunities;
            $officialAllowed = $venue === 'home' ? $game->away_pp_goals : $game->home_pp_goals;
            if ($officialAllowed === null && $record['source']) {
                $officialAllowed = $record['official_pp_goals'][$other] ?? 0;
            }
            $ppAllowed = array_sum(array_column($record['counts'][$other]['PP'] ?? [], 'goals'));
            $entry = ['opponent' => (int) $other, 'valid' => $record['valid'],
                'clock' => $record['clocks'][$team] ?? [], 'against' => $record['counts'][$other] ?? [],
                'own_opps' => $own === null ? null : (int) $own,
                'opponent_opps' => $opponent === null ? null : (int) $opponent, 'pp_allowed' => $ppAllowed];
            $prior = &$this->pkDefenseSeasons[$game->season_id][$team][$other];
            $prior ??= ['opponent' => (int) $other, 'valid' => true, 'clock' => ['PP' => 0.0], 'against' => ['PK' => []]];
            $ppSeconds = $record['clocks'][$team]['PP'] ?? null;
            $prior['valid'] = $prior['valid'] && $record['valid'] && is_numeric($ppSeconds) && $ppSeconds >= 0;
            $prior['clock']['PP'] += is_numeric($ppSeconds) ? (float) $ppSeconds : 0.0;
            foreach ($record['counts'][$other]['PK'] ?? [] as $key => $counts) {
                $prior['against']['PK'][$key]['sat'] = ($prior['against']['PK'][$key]['sat'] ?? 0) + $counts['sat'];
            }
            unset($prior);
            $this->teamRecent[$team][] = $entry;
            if (count($this->teamRecent[$team]) > 20) {
                array_shift($this->teamRecent[$team]);
            }
            if ($own !== null && $opponent !== null) {
                $this->teamSeason[$game->season_id][$team] ??= ['own_opps' => 0, 'opponent_opps' => 0, 'official_pp_allowed' => 0, 'pk_opps' => 0];
                $this->teamSeason[$game->season_id][$team]['own_opps'] += $own;
                $this->teamSeason[$game->season_id][$team]['opponent_opps'] += $opponent;
                if ($officialAllowed !== null) {
                    $this->teamSeason[$game->season_id][$team]['official_pp_allowed'] += $officialAllowed;
                    $this->teamSeason[$game->season_id][$team]['pk_opps'] += $opponent;
                }
                if ($isTrain) {
                    $this->teamTrain[$team] ??= ['own_opps' => 0, 'opponent_opps' => 0, 'official_pp_allowed' => 0, 'pk_opps' => 0];
                    $this->teamTrain[$team]['own_opps'] += $own;
                    $this->teamTrain[$team]['opponent_opps'] += $opponent;
                    if ($record['valid']) {
                        $this->teamTrain[$team]['pp_allowed'] = ($this->teamTrain[$team]['pp_allowed'] ?? 0) + $ppAllowed;
                        $this->teamTrain[$team]['pp_allowed_games'] = ($this->teamTrain[$team]['pp_allowed_games'] ?? 0) + 1;
                    }
                    if ($officialAllowed !== null) {
                        $this->teamTrain[$team]['official_pp_allowed'] += $officialAllowed;
                        $this->teamTrain[$team]['pk_opps'] += $opponent;
                    }
                }
            }
        }
    }
}
