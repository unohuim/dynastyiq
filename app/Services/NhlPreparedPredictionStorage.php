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
        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $parts = str_split($encoded, self::PART_BYTES);
        $key = hash('sha256', $slot);
        $old = DB::table(self::LINKS)->where('build_id', $buildId)->where('role', $role)->where('slot', $key)
            ->pluck('component_hash')->all();
        $links = [];
        foreach ($parts as $part => $payload) {
            $hash = hash('sha256', $payload);
            DB::table(self::COMPONENTS)->insertOrIgnore(['hash' => $hash, 'payload' => $payload,
                'bytes' => strlen($payload), 'created_at' => now()]);
            $links[] = ['build_id' => $buildId, 'role' => $role, 'slot' => $key, 'part' => $part,
                'entity_id' => $entity, 'source_game_id' => $sourceGame, 'boundary' => $boundary, 'component_hash' => $hash];
        }
        DB::table(self::LINKS)->upsert($links, ['build_id', 'role', 'slot', 'part'],
            ['entity_id', 'source_game_id', 'boundary', 'component_hash']);
        DB::table(self::LINKS)->where('build_id', $buildId)->where('role', $role)->where('slot', $key)
            ->where('part', '>=', count($parts))->delete();
        // Replaced checkpoint content is not research history. Keep only content still referenced.
        if ($role === 'checkpoint' && $old !== []) {
            $obsolete = array_values(array_diff($old, array_column($links, 'component_hash')));
            foreach (array_chunk($obsolete, 100) as $chunk) {
                DB::table(self::COMPONENTS)->whereIn('hash', $chunk)->whereNotExists(fn ($query) => $query
                    ->selectRaw('1')->from(self::LINKS)->whereColumn('component_hash', self::COMPONENTS.'.hash'))->delete();
            }
        }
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

    /** Read only requested players while keeping global reference components intact. */
    public function state(int $buildId, array $paths, ?array $players = null, ?array $teams = null): array
    {
        $state = [];
        $selected = [];
        $requests = [];
        foreach ($paths as $path) {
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
        $values = $this->many($requests);
        foreach ($selected as $name => $path) {
            $value = $values[$name];
            $target = &$state;
            foreach ($path as $key) {
                $target = &$target[$key];
            }
            $target = $value;
            unset($target);
        }

        return $state;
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
