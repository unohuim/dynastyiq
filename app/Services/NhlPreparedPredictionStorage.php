<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Immutable content parts and build-owned links; reusable data has no cache expiry. */
final class NhlPreparedPredictionStorage
{
    public const BUILDS = 'nhl_prepared_prediction_builds';
    public const LINKS = 'nhl_prepared_prediction_links';
    public const COMPONENTS = 'nhl_prepared_prediction_components';
    public const SOURCES = 'nhl_prepared_prediction_sources';
    private const PART_BYTES = 262144;

    private ?bool $installed = null;

    /** Serialize build writes without excluding foreign-key readers of its unchanged identity. */
    public static function buildLock(): string|bool
    {
        return DB::getDriverName() === 'pgsql' ? 'for no key update' : true;
    }

    /** Reattach only byte-identical retained components; missing evidence aborts the recovery transaction. */
    public function reattachRetained(int $buildId, string $role, array $records): void
    {
        $links = $expected = [];
        foreach ($records as $record) {
            $slot = hash('sha256', $record['slot']);
            $parts = str_split(json_encode($record['value'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::PART_BYTES);
            foreach ($parts as $part => $payload) {
                $hash = hash('sha256', $payload);
                $expected[$hash] = $payload;
                $links[] = ['build_id' => $buildId, 'role' => $role, 'slot' => $slot, 'part' => $part,
                    'entity_id' => $record['entity'] ?? null, 'source_game_id' => $record['source_game'] ?? null,
                    'boundary' => $record['boundary'] ?? null, 'component_hash' => $hash];
            }
        }
        foreach (array_chunk(array_keys($expected), 250) as $page) {
            $saved = DB::table(self::COMPONENTS)->whereIn('hash', $page)->get()->keyBy('hash');
            foreach ($page as $hash) {
                $row = $saved->get($hash);
                if ($row === null || $row->payload !== $expected[$hash] || (int) $row->bytes !== strlen($expected[$hash])) {
                    throw new DomainException('Retained '.$role.' evidence is missing or corrupt; recovery was not applied.');
                }
            }
        }
        foreach (array_chunk($links, 250) as $page) {
            $existing = DB::table(self::LINKS)->where('build_id', $buildId)->where('role', $role)
                ->whereIn('slot', array_column($page, 'slot'))->get()->keyBy(fn ($row): string => $row->slot.':'.$row->part);
            foreach ($page as $link) {
                $prior = $existing->get($link['slot'].':'.$link['part']);
                if ($prior !== null && ($prior->component_hash !== $link['component_hash']
                    || (string) $prior->boundary !== (string) $link['boundary']
                    || $prior->entity_id !== $link['entity_id'] || $prior->source_game_id !== $link['source_game_id'])) {
                    throw new DomainException('Existing '.$role.' evidence conflicts with retained recovery.');
                }
            }
            DB::table(self::LINKS)->insertOrIgnore($page);
        }
    }

    /** A deployment without the complete additive schema cannot certify ready Pregame inputs. */
    public function available(): bool
    {
        return $this->installed ??= Schema::hasTable(self::BUILDS) && Schema::hasTable(self::LINKS)
            && Schema::hasTable(self::COMPONENTS) && Schema::hasTable(self::SOURCES)
            && Schema::hasColumn(self::SOURCES, 'pending_token');
    }

    /** Store ASCII JSON parts, sharing identical content across games and checkpoint deliveries. */
    public function put(int $buildId, string $role, string $slot, mixed $value, ?int $entity = null, ?string $boundary = null, ?int $sourceGame = null): void
    {
        $this->putMany($buildId, $role, [['slot' => $slot, 'value' => $value,
            'entity' => $entity, 'boundary' => $boundary, 'source_game' => $sourceGame]]);
    }

    /**
     * Atomically persist logical records with bounded set-based writes and identical JSON identities.
     *
     * @param array<int,array{slot:string,value:mixed,entity?:?int,boundary?:?string,source_game?:?int}> $records
     */
    public function putMany(int $buildId, string $role, array $records): void
    {
        if ($records === []) {
            return;
        }
        $encoded = [];
        foreach ($records as $record) {
            $slot = hash('sha256', $record['slot']);
            if (isset($encoded[$slot])) {
                throw new DomainException('A prepared component batch contains a repeated slot.');
            }
            $encoded[$slot] = ['record' => $record, 'parts' => str_split(
                json_encode($record['value'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::PART_BYTES)];
        }
        DB::transaction(function () use ($buildId, $role, $encoded): void {
            foreach (array_chunk($encoded, 100, true) as $records) {
                $old = $role === 'checkpoint' ? DB::table(self::LINKS)->where('build_id', $buildId)
                    ->where('role', $role)->whereIn('slot', array_keys($records))->pluck('component_hash')->all() : [];
                $links = $components = [];
                foreach ($records as $slot => ['record' => $record, 'parts' => $parts]) {
                    foreach ($parts as $part => $payload) {
                        $hash = hash('sha256', $payload);
                        $components[$hash] = ['hash' => $hash, 'payload' => $payload,
                            'bytes' => strlen($payload), 'created_at' => now()];
                        $links[] = ['build_id' => $buildId, 'role' => $role, 'slot' => $slot, 'part' => $part,
                            'entity_id' => $record['entity'] ?? null, 'source_game_id' => $record['source_game'] ?? null,
                            'boundary' => $record['boundary'] ?? null, 'component_hash' => $hash];
                    }
                }
                ksort($components);
                foreach (array_chunk(array_values($components), 25) as $page) {
                    DB::table(self::COMPONENTS)->insertOrIgnore($page);
                }
                foreach (array_chunk($links, 100) as $page) {
                    DB::table(self::LINKS)->upsert($page, ['build_id', 'role', 'slot', 'part'],
                        ['entity_id', 'source_game_id', 'boundary', 'component_hash']);
                }
                DB::table(self::LINKS)->where('build_id', $buildId)->where('role', $role)
                    ->where(function ($query) use ($records): void {
                        foreach ($records as $slot => $record) {
                            $query->orWhere(fn ($item) => $item->where('slot', $slot)->where('part', '>=', count($record['parts'])));
                        }
                    })->delete();
                // Checkpoint replacement may reclaim only content without any surviving owner.
                $obsolete = array_values(array_diff($old, array_column($links, 'component_hash')));
                sort($obsolete);
                foreach (array_chunk($obsolete, 100) as $page) {
                    DB::table(self::COMPONENTS)->whereIn('hash', $page)->whereNotExists(fn ($query) => $query
                        ->selectRaw('1')->from(self::LINKS)->whereColumn('component_hash', self::COMPONENTS.'.hash'))->delete();
                }
            }
        });
    }

    /** Verify every content part before restoring one logical component. */
    public function get(int $buildId, string $role, string $slot): mixed
    {
        return $this->many(['value' => ['build_id' => $buildId, 'role' => $role, 'slot' => hash('sha256', $slot)]])['value'];
    }

    /** Batch known component identities so reading a lineup never performs one query per metric. */
    public function many(array $requests): array
    {
        $values = [];
        foreach (array_chunk($requests, 200, true) as $page) {
            $groups = [];
            foreach ($page as $request) {
                $groups[$request['build_id'].'|'.$request['role']][] = $request['slot'];
            }
            $query = DB::table(self::LINKS.' as link')->join(self::COMPONENTS.' as component', 'component.hash', '=', 'link.component_hash');
            $query->where(function ($where) use ($groups): void {
                foreach ($groups as $key => $slots) {
                    [$build, $role] = explode('|', $key, 2);
                    $where->orWhere(fn ($group) => $group->where('link.build_id', (int) $build)
                        ->where('link.role', $role)->whereIn('link.slot', $slots));
                }
            });
            $rows = $query->orderBy('link.part')->get(['link.build_id', 'link.role', 'link.slot',
                'link.part', 'link.component_hash', 'component.payload', 'component.bytes'])
                ->groupBy(fn ($row): string => $row->build_id.'|'.$row->role.'|'.$row->slot);
            foreach ($page as $name => $request) {
                $key = $request['build_id'].'|'.$request['role'].'|'.$request['slot'];
                $values[$name] = $this->decode($rows->get($key, collect()));
            }
        }

        return $values;
    }

    /** Refuse missing or corrupt parts instead of substituting statistical zeros. */
    private function decode(\Illuminate\Support\Collection $parts): mixed
    {
        if ($parts->isEmpty()) {
            throw new DomainException('A prepared prediction component is missing.');
        }
        $body = '';
        foreach ($parts as $index => $part) {
            if ((int) $part->part !== $index || strlen($part->payload) !== (int) $part->bytes
                || hash('sha256', $part->payload) !== $part->component_hash) {
                throw new DomainException('A prepared prediction component failed its integrity check.');
            }
            $body .= $part->payload;
        }

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Partition accumulated reader state by player/season so unchanged players share content. */
    public function checkpoint(int $buildId, array $state): array
    {
        $paths = [];
        $leaves = [];
        foreach ($state as $field => $value) {
            $depth = match ($field) {
                'train', 'recent', 'trainOpponents', 'forecastPlayerIds', 'forecastPlayerCutoffs', 'forecastRawPlayers', 'forecastWork',
                    'preparedConfidence', 'preparedGoalieConfidence' => 1,
                'seasons' => 2,
                'teamRecent', 'teamTrainBuckets' => 1,
                'teamSeason', 'pkDefenseSeasons' => 2,
                default => 0,
            };
            $this->partition([$field], $value, $depth, $paths, $leaves);
        }
        $existing = DB::table(self::LINKS)->where('build_id', $buildId)->where('role', 'checkpoint')
            ->get(['id', 'slot', 'part', 'component_hash'])->keyBy(fn ($row): string => $row->slot.':'.$row->part);
        $retained = [];
        $links = $components = $obsolete = [];
        foreach ($leaves as [$path, $value]) {
            $slot = hash('sha256', json_encode($path, JSON_THROW_ON_ERROR));
            foreach (str_split(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::PART_BYTES) as $part => $payload) {
                $key = $slot.':'.$part;
                $retained[$key] = true;
                $hash = hash('sha256', $payload);
                $prior = $existing->get($key);
                if ($prior?->component_hash === $hash) {
                    continue;
                }
                $components[$hash] = ['hash' => $hash, 'payload' => $payload, 'bytes' => strlen($payload), 'created_at' => now()];
                $links[] = ['build_id' => $buildId, 'role' => 'checkpoint', 'slot' => $slot, 'part' => $part, 'component_hash' => $hash];
                if ($prior !== null) {
                    $obsolete[] = $prior->component_hash;
                }
            }
        }
        foreach (array_chunk(array_values($components), 25) as $page) {
            DB::table(self::COMPONENTS)->insertOrIgnore($page);
        }
        foreach (array_chunk($links, 300) as $page) {
            DB::table(self::LINKS)->upsert($page, ['build_id', 'role', 'slot', 'part'], ['component_hash']);
        }
        $removed = $existing->reject(fn ($row, $key): bool => isset($retained[$key]));
        foreach ($removed->pluck('id')->chunk(300) as $ids) {
            DB::table(self::LINKS)->whereIn('id', $ids)->delete();
        }
        $obsolete = array_values(array_unique([...$obsolete, ...$removed->pluck('component_hash')->all()]));
        sort($obsolete);
        foreach (array_chunk($obsolete, 100) as $page) {
            DB::table(self::COMPONENTS)->whereIn('hash', $page)->whereNotExists(fn ($query) => $query
                ->selectRaw('1')->from(self::LINKS)->whereColumn('component_hash', self::COMPONENTS.'.hash'))->delete();
        }

        return $paths;
    }

    /** Read selected evidence; preparation can omit allowances already owned by saved game boundaries. */
    public function state(int $buildId, array $paths, ?array $players = null, ?array $teams = null, bool $includeHistoricalAllowances = true): array
    {
        $state = [];
        $selected = [];
        $requests = [];
        foreach ($paths as $path) {
            if (! $includeHistoricalAllowances && in_array($path[0], ['pastAllowances', 'allowanceSources'], true)) {
                continue;
            }
            if ($players !== null && (in_array($path[0], ['pastAllowances', 'allowanceSources', 'futureSnapshots'], true)
                || ($path[0] === 'forecastWork' && ($path[1] ?? null) !== 'defense'))) {
                continue;
            }
            $team = match ($path[0]) {
                'teamRecent', 'teamTrainBuckets' => $path[1] ?? null,
                'pkDefenseSeasons' => $path[2] ?? null,
                default => null,
            };
            if ($teams !== null && $team !== null && ! in_array((int) $team, $teams, true)) {
                continue;
            }
            $player = match ($path[0]) {
                'train', 'recent', 'trainOpponents', 'forecastPlayerIds', 'forecastPlayerCutoffs', 'forecastRawPlayers',
                    'preparedConfidence', 'preparedGoalieConfidence' => $path[1] ?? null,
                'seasons' => $path[2] ?? null,
                default => null,
            };
            if ($players !== null && $player !== null && ! in_array((int) $player, $players, true)) {
                continue;
            }
            $name = count($selected);
            $selected[$name] = $path;
            $requests[$name] = ['build_id' => $buildId, 'role' => 'checkpoint',
                'slot' => hash('sha256', json_encode($path, JSON_THROW_ON_ERROR))];
        }
        // Do not retain a second complete decoded checkpoint while assembling the restored state.
        foreach (array_chunk($requests, 25, true) as $page) {
            $values = $this->many($page);
            foreach ($values as $name => $value) {
                $target = &$state;
                foreach ($selected[$name] as $key) {
                    $target = &$target[$key];
                }
                $target = $value;
                unset($target);
            }
            unset($values, $value);
        }

        return $state;
    }

    /**
     * Retain an immutable resume point using existing component payloads, not another full state copy.
     * Only changed field versions need new links; the small manifest owns the complete restore map.
     *
     * @param array<int,array<int|string>> $paths
     * @param array<int,string> $historySources
     * @param array<int,string> $fitSources
     */
    public function retainHistoryCheckpoint(int $buildId, array $paths, object $game, array $historySources, array $fitSources, string $definition): void
    {
        if ($historySources === []) {
            return;
        }
        $current = DB::table(self::LINKS)->where('build_id', $buildId)->where('role', 'checkpoint')
            ->orderBy('part')->get(['slot', 'part', 'component_hash'])->groupBy('slot');
        $versions = $restore = [];
        foreach ($paths as $path) {
            if (in_array($path[0], ['pastAllowances', 'allowanceSources'], true)) {
                continue;
            }
            $slot = hash('sha256', json_encode($path, JSON_THROW_ON_ERROR));
            $parts = $current->get($slot);
            if ($parts === null || $parts->isEmpty()) {
                throw new DomainException('A history resume point lacks a checkpoint field.');
            }
            $version = hash('sha256', json_encode([$slot, $parts->pluck('component_hash')->all()], JSON_THROW_ON_ERROR));
            $versions[$version] = $parts;
            $restore[] = ['path' => $path, 'slot' => $version];
        }
        $existing = [];
        foreach (array_chunk(array_keys($versions), 200) as $page) {
            foreach (DB::table(self::LINKS)->where('build_id', $buildId)->where('role', 'history_state')
                ->whereIn('slot', $page)->where('part', 0)->pluck('slot') as $slot) {
                $existing[$slot] = true;
            }
        }
        $links = [];
        foreach ($versions as $slot => $parts) {
            if (isset($existing[$slot])) {
                continue;
            }
            foreach ($parts as $part) {
                $links[] = ['build_id' => $buildId, 'role' => 'history_state', 'slot' => $slot,
                    'part' => (int) $part->part, 'component_hash' => $part->component_hash];
            }
        }
        foreach (array_chunk($links, 300) as $page) {
            DB::table(self::LINKS)->insertOrIgnore($page);
        }
        $this->put($buildId, 'history_checkpoint', 'game:'.$game->nhl_game_id, [
            'version' => 'history_checkpoint_v1', 'definition' => $definition,
            'boundary' => [(string) $game->start_time_utc, (int) $game->nhl_game_id],
            'history_count' => count($historySources), 'history_hash' => $this->historyIdentity($historySources),
            'fit_hash' => $this->historyIdentity($fitSources), 'paths' => $restore,
        ], (int) $game->nhl_game_id, (string) $game->start_time_utc, (int) $game->nhl_game_id);
    }

    /**
     * Restore only this draft's verified prefix strictly before the earliest affected game.
     * Pending, inserted, removed, reordered or corrected prefix sources cannot certify an old snapshot.
     *
     * @param array<int,array<string,mixed>> $sources
     * @param array<int,string> $fitSources
     * @param array{string,int} $before
     * @return array<string,mixed>|null
     */
    public function historyCheckpointBefore(int $buildId, array $sources, array $fitSources, array $before): ?array
    {
        $build = DB::table(self::BUILDS)->find($buildId);
        if ($build === null || $build->stale || ! in_array($build->status, ['queued', 'running', 'waiting'], true)) {
            return null;
        }
        $rows = DB::table(self::LINKS)->where('build_id', $buildId)->where('role', 'history_checkpoint')->where('part', 0)
            ->where(fn ($q) => $q->where('boundary', '<', $before[0])
                ->orWhere(fn ($tie) => $tie->where('boundary', $before[0])->where('entity_id', '<', $before[1])))
            ->orderByDesc('boundary')->orderByDesc('entity_id')->get(['slot', 'boundary', 'entity_id']);
        foreach ($rows as $row) {
            $manifest = $this->many(['value' => ['build_id' => $buildId, 'role' => 'history_checkpoint', 'slot' => $row->slot]])['value'];
            $boundary = [(string) $row->boundary, (int) $row->entity_id];
            if (($manifest['version'] ?? null) !== 'history_checkpoint_v1' || ($manifest['definition'] ?? null) !== $build->definition_hash
                || ($manifest['boundary'] ?? null) !== $boundary || ($manifest['fit_hash'] ?? null) !== $this->historyIdentity($fitSources)) {
                continue;
            }
            $prefix = [];
            $pending = false;
            foreach ($sources as $id => $source) {
                if ([(string) $source['game']->start_time_utc, (int) $id] <= $boundary) {
                    $prefix[$id] = $source['history'];
                    $pending = $pending || $source['pending'];
                }
            }
            if ($pending || count($prefix) !== ($manifest['history_count'] ?? null)
                || $this->historyIdentity($prefix) !== ($manifest['history_hash'] ?? null)) {
                continue;
            }
            $requests = [];
            foreach ($manifest['paths'] as $index => $field) {
                $requests[$index] = ['build_id' => $buildId, 'role' => 'history_state', 'slot' => $field['slot']];
            }
            $values = $this->many($requests);
            $state = [];
            foreach ($manifest['paths'] as $index => $field) {
                $target = &$state;
                foreach ($field['path'] as $key) {
                    $target = &$target[$key];
                }
                $target = $values[$index];
                unset($target);
            }
            if ($this->historyIdentity($state['forecastWork']['history_sources'] ?? []) !== $this->historyIdentity($prefix)
                || $this->historyIdentity($state['forecastWork']['fit_sources'] ?? []) !== $this->historyIdentity($fitSources)
                || ($state['metadata']['prepared_history_cursor'] ?? null) !== $boundary) {
                throw new DomainException('A history resume manifest disagrees with its complete state.');
            }

            return $state;
        }

        return null;
    }

    /** Stable semantic map identity; JSON key order cannot masquerade as a source correction. */
    private function historyIdentity(array $sources): string
    {
        ksort($sources, SORT_NUMERIC);

        return hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR));
    }

    /** Persist known structural partitions without coercing an empty array into missing state. */
    private function partition(array $path, mixed $value, int $depth, array &$paths, array &$leaves): void
    {
        if ($depth > 0 && is_array($value) && $value !== []) {
            foreach ($value as $key => $child) {
                $this->partition([...$path, $key], $child, $depth - 1, $paths, $leaves);
            }
            return;
        }
        $leaves[] = [$path, $value];
        $paths[] = $path;
    }
}
