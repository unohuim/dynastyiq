<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\BuildNhlPreparedPredictionInputsJob;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Retained source snapshots and guarded recovery within existing prepared-input storage. */
final class NhlPreparedPredictionHistory
{
    /** Immutable fitted parents may be shared within one operation, never across requests. */
    private array $referenceSnapshots = [];

    /** Resolve immutable source evidence through the exact saved reference lineage. */
    public function snapshot(int $id): array
    {
        $sources = [];
        $visited = [];
        while ($id > 0) {
            if (isset($visited[$id])) {
                throw new DomainException('Prepared history contains a cyclic reference.');
            }
            $visited[$id] = true;
            $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
            if ($build === null) {
                throw new DomainException('Prepared history has lost its reference.');
            }
            if (data_get(json_decode($build->metadata ?? '{}', true), 'history_snapshot')) {
                $saved = $build->kind === 'reference' ? ($this->referenceSnapshots[$id] ??= app(NhlPreparedPredictionStorage::class)->get($id, 'history_snapshot', 'sources'))
                    : app(NhlPreparedPredictionStorage::class)->get($id, 'history_snapshot', 'sources');
                foreach ($saved['sources'] as $game => $source) {
                    $source['game'] = (object) $source['game'];
                    $sources[$game] ??= $source;
                }
            }
            $id = (int) $build->reference_id;
        }

        return $sources;
    }

    /** A completed Train snapshot fixes membership as well as the contents of its games. */
    public function versions(int $id, array $live): array
    {
        $saved = $this->snapshot($id);
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        if ($build->kind === 'reference' && data_get(json_decode($build->metadata ?? '{}', true), 'history_snapshot')) {
            return $saved;
        }
        $versions = array_replace($live, $saved);
        $metadata = json_decode($build->metadata ?? '{}', true);
        $membership = isset($metadata['history_snapshot'])
            ? app(NhlPreparedPredictionStorage::class)->get($id, 'history_snapshot', 'sources')['membership'] ?? null : null;
        if ($saved !== [] && $membership !== null) {
            $known = array_fill_keys($membership, true);
            $last = max(array_map(fn ($s): array => [(string) $s['game']->start_time_utc, (int) $s['game']->nhl_game_id], $saved));
            foreach ($live as $game => $source) {
                if (! isset($known[$game]) && ! isset($saved[$game])
                    && [(string) $source['game']->start_time_utc, (int) $game] <= $last) {
                    unset($versions[$game]);
                }
            }
        }
        uasort($versions, fn ($a, $b): int => [(string) $a['game']->start_time_utc, (int) $a['game']->nhl_game_id]
            <=> [(string) $b['game']->start_time_utc, (int) $b['game']->nhl_game_id]);

        return $versions;
    }

    /** Freeze each newly committed population page before later maintenance can revise its inputs. */
    public function pinConsumed(int $id, array $state, array $sources, array $ids, array $metadata): array
    {
        if ($ids === [] || isset($metadata['history_snapshot']) && DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->value('kind') === 'reference'
            || ($metadata['allow_historical_refresh'] ?? false)) {
            return $metadata;
        }
        $selected = array_intersect_key($sources, array_flip($ids));
        $requests = $this->retainedFacts($state, $selected);
        $own = isset($metadata['history_snapshot'])
            ? app(NhlPreparedPredictionStorage::class)->get($id, 'history_snapshot', 'sources')
            : ['sources' => [], 'membership' => array_keys($sources)];
        foreach ($selected as $game => $source) {
            $source['facts'] = $requests[$game];
            $own['sources'][$game] = $source;
        }
        app(NhlPreparedPredictionStorage::class)->put($id, 'history_snapshot', 'sources', $own);
        $metadata['history_snapshot'] = ['captured_at' => $metadata['history_snapshot']['captured_at'] ?? now()->toIso8601String(),
            'games' => count($own['sources'])];

        return $metadata;
    }

    /** Locate immutable game facts without consulting or changing live source publications. */
    public function retainedFacts(array $state, array $versions, bool $allowEquivalent = false): array
    {
        $storage = app(NhlPreparedPredictionStorage::class);
        $vocabulary = hash('sha256', json_encode([$state['filter']['keys'], $state['bucketExpression']], JSON_THROW_ON_ERROR));
        $requests = [];
        foreach ($versions as $id => $source) {
            if ($source['pending']) {
                throw new DomainException('Cannot freeze unverified source game '.$id.'.');
            }
            $revision = $source['revision'] === '00000000-0000-0000-0000-000000000000' ? 'initial' : $source['revision'];
            $requests[$id] = hash('sha256', $vocabulary.':'.$id.':'.$revision);
        }
        $owners = [];
        foreach (array_chunk(array_values($requests), 400) as $page) {
            foreach (DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'game_facts')->where('part', 0)
                ->whereIn('slot', $page)->orderBy('id')->get(['build_id', 'slot']) as $row) {
                $owners[$row->slot] ??= (int) $row->build_id;
            }
        }
        $out = [];
        foreach ($requests as $id => $slot) {
            if (! isset($owners[$slot])) {
                if (! $allowEquivalent) {
                    throw new DomainException('Retained game facts are unavailable for '.$id.'.');
                }
                $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'game_facts')->where('entity_id', $id)
                    ->where('part', 0)->orderBy('id')->get(['build_id', 'slot']);
                $reader = new NhlCustomGamePredictionInputs;
                $reader->restoreCheckpointState($state);
                foreach ($links as $link) {
                    $fact = $storage->many(['fact' => ['build_id' => (int) $link->build_id,
                        'role' => 'game_facts', 'slot' => $link->slot]])['fact'];
                    if ($reader->retainedFactsMatch($versions[$id]['game'], $fact)) {
                        $slot = $link->slot;
                        $owners[$slot] = (int) $link->build_id;
                        break;
                    }
                }
                if (! isset($owners[$slot])) {
                    throw new DomainException('The corrected source game '.$id.' differs from retained facts. Recovery was not applied.');
                }
            }
            $out[$id] = ['build_id' => $owners[$slot], 'role' => 'game_facts', 'slot' => $slot];
        }

        return $out;
    }

    /** Pin a verified fitted reference before history starts; later repairs belong to a later pass. */
    public function freeze(int $id, array $state, array $versions, string $signature, bool $allowEquivalent = false): bool
    {
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        if (isset($metadata['history_snapshot']) || ($metadata['allow_historical_refresh'] ?? false)) {
            return isset($metadata['history_snapshot']);
        }
        if ($build->kind !== 'reference' || ($state['forecastWork']['fit_sources'] ?? []) === []
            || array_map(fn ($s): string => $s['fit'], $versions) !== $state['forecastWork']['fit_sources']) {
            return false;
        }
        try {
            $requests = $this->retainedFacts($state, $versions, $allowEquivalent);
        } catch (DomainException $e) {
            if ($allowEquivalent) {
                throw $e;
            }

            return false;
        }
        foreach ($versions as $game => &$source) {
            $source['facts'] = $requests[$game];
        }
        unset($source);
        app(NhlPreparedPredictionStorage::class)->put($id, 'history_snapshot', 'sources',
            ['definition' => $build->definition_hash, 'signature' => $signature, 'sources' => $versions]);
        $metadata['history_snapshot'] = ['captured_at' => now()->toIso8601String(), 'games' => count($versions)];
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);

        return true;
    }

    /** Inspect frozen ownership without locking or changing any running preparation record. */
    public function covers(object $build, object $game): bool
    {
        $snapshot = $this->snapshot((int) $build->id);
        $covered = isset($snapshot[$game->nhl_game_id]);
        if (! $covered && $snapshot !== [] && (int) $game->game_type === 2) {
            $seasons = array_map(fn ($s): string => (string) $s['game']->season_id, $snapshot);
            $last = max(array_map(fn ($s): string => (string) $s['game']->start_time_utc, $snapshot));
            $covered = ($build->kind !== 'reference' || (string) $game->season_id >= min($seasons)) && (string) $game->season_id <= max($seasons)
                && (string) $game->start_time_utc <= $last;
        }
        if (! $covered) {
            return false;
        }
        return true;
    }

    /** Append one deferred correction while the caller owns only this build's short write lock. */
    public function defer(object $build, object $game): bool
    {
        if (! $this->covers($build, $game)) {
            return false;
        }
        $metadata = json_decode($build->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $metadata['deferred_source_game_ids'] = array_values(array_unique([
            ...($metadata['deferred_source_game_ids'] ?? []), (int) $game->nhl_game_id]));
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $build->id)->update([
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);

        return true;
    }

    /**
     * Restore deleted boundary links only when their exact expected payloads still exist.
     * The normal execution fence and row transaction protect the current worker and all saved progress.
     */
    public function recover(int $id, int $throughGame): array
    {
        $job = new BuildNhlPreparedPredictionInputsJob($id, true);
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 900);
        if (! $lock->get()) {
            throw new DomainException('The build is executing a page. Retry recovery after that page commits.');
        }
        try {
            return DB::transaction(function () use ($id, $throughGame): array {
                $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->lock(NhlPreparedPredictionStorage::buildLock())->first();
                if ($build === null || $build->stale || $build->kind !== 'reference'
                    || ! in_array($build->status, ['queued', 'running'], true) || $build->claim_token !== null) {
                    throw new DomainException('Only an unclaimed active reference can recover retained history.');
                }
                $storage = app(NhlPreparedPredictionStorage::class);
                $inputs = app(NhlPreparedPredictionInputs::class);
                $model = \App\Models\NhlModelRun::findOrFail($build->model_run_id);
                if ($inputs->definition($model) !== $build->definition_hash) {
                    throw new DomainException('The recovery model definition changed.');
                }
                $state = $storage->state($id, json_decode($build->checkpoint, true, flags: JSON_THROW_ON_ERROR), includeHistoricalAllowances: false);
                $versions = $inputs->sourceVersions($id);
                if (! isset($versions[$throughGame])) {
                    throw new DomainException('The requested recovery boundary is outside this reference.');
                }
                $target = $versions[$throughGame]['game'];
                $boundary = [(string) $target->start_time_utc, $throughGame];
                if (($state['metadata']['prepared_history_cursor'] ?? []) >= $boundary) {
                    return ['build_id' => $id, 'processed' => count($state['forecastWork']['history_sources']), 'restored' => 0];
                }
                $signature = $inputs->currentSourceSignature($id);
                $unread = array_filter($versions, fn ($source): bool => [(string) $source['game']->start_time_utc,
                    (int) $source['game']->nhl_game_id] > $boundary);
                $factReader = app(NhlCustomGamePredictionInputs::class);
                $factReader->restoreCheckpointState($state);
                foreach (array_chunk($unread, 25, true) as $page) {
                    $inputs->gameFacts($id, array_map(fn ($source): object => $source['game'], $page), $state['filter'],
                        fn (array $games): array => $factReader->canonicalGameFacts($games), $state['bucketExpression']);
                }
                unset($factReader, $unread);
                $verified = $inputs->sourceVersions($id);
                foreach ($versions as $game => $source) {
                    if (! isset($verified[$game]) || $verified[$game]['pending']
                        || $verified[$game]['history'] !== $source['history'] || $verified[$game]['fit'] !== $source['fit']) {
                        throw new DomainException('Source game '.$game.' changed while unread facts were prepared. Committed history was retained.');
                    }
                }
                if (! $this->freeze($id, $state, $versions, $signature, true)) {
                    throw new DomainException('The retained fit does not match this recovery.');
                }
                $sources = $this->snapshot($id);
                $reader = new NhlCustomGamePredictionInputs;
                $reader->restoreCheckpointState($state);
                $reader->reconcileDurableSources($id, true, $sources);
                unset($state);
                $writes = [];
                $flush = function () use (&$writes, $storage, $id): void {
                    foreach ($writes as $role => $records) {
                        $storage->reattachRetained($id, $role, array_values($records));
                    }
                    $writes = [];
                };
                $retain = function (string $role, array $records) use (&$writes): void {
                    foreach ($records as $record) {
                        $writes[$role][$record['slot']] = $record;
                    }
                };
                $restored = 0;
                $consumed = $reader->checkpointState()['forecastWork']['history_sources'];
                $remaining = array_filter($sources, fn ($s, $game): bool => ! isset($consumed[$game])
                    && [(string) $s['game']->start_time_utc, (int) $game] <= $boundary, ARRAY_FILTER_USE_BOTH);
                foreach (array_chunk($remaining, 25, true) as $page) {
                    $requests = array_map(fn ($s): array => $s['facts'], $page);
                    $facts = $storage->many($requests);
                    foreach ($page as $game => $source) {
                        $reader->advanceRetainedGame($source['game'], $facts[$game], $source['history']);
                        $inputs->saveHistoryBoundary($id, $reader, $source['game'], array_map('intval', array_keys($facts[$game]['players'])), $retain);
                        $reader->releaseRetainedAllowances();
                        $restored++;
                    }
                    $flush();
                }
                $reader->reconcileDurableSources($id, true, $sources);
                $state = $reader->checkpointState();
                $paths = $storage->checkpoint($id, $state);
                $storage->retainHistoryCheckpoint($id, $paths, $target, $state['forecastWork']['history_sources'],
                    $state['forecastWork']['fit_sources'], $build->definition_hash);
                $fresh = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
                $metadata = json_decode($fresh->metadata ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $metadata['retained_history_recovery'] = ['through_game' => $throughGame, 'restored' => $restored,
                    'completed_at' => now()->toIso8601String()];
                unset($metadata['source_reconciliation_pending'], $metadata['waiting_source_game_ids']);
                DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
                    'checkpoint' => json_encode($paths, JSON_THROW_ON_ERROR), 'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
                    'cursor' => count($state['forecastWork']['history_sources']), 'total' => count($sources),
                    'status' => 'running', 'phase' => 'history', 'source_signature' => $signature, 'last_error' => null, 'updated_at' => now()]);

                return ['build_id' => $id, 'processed' => count($state['forecastWork']['history_sources']),
                    'remaining' => count($sources) - count($state['forecastWork']['history_sources']), 'restored' => $restored];
            });
        } finally {
            $lock->release();
        }
    }
}
