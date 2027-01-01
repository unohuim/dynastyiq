<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RefreshNhlGameCorrectionsJob;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Durable, per-dataset verification decisions shared by both NHL monitor tiers. */
class NhlGameVerificationSchedules
{
    public const TABLE = 'nhl_game_verification_schedules';

    /** Bump only the affected rule when its verification criteria change. */
    private const RULES = [
        'schedule' => 1, 'pbp' => 1, 'boxscore' => 1, 'shifts' => 1, 'players' => 1, 'arenas' => 1,
        'shot_facts' => 1, 'game_summaries' => 1, 'on_ice' => 1, 'units' => 1,
    ];

    /** Run in canonical order. Each provider has a separate durable success and retry boundary. */
    public const PROVIDERS = ['schedule', 'pbp', 'boxscore', 'shifts'];

    /** Skip both retiring and refreshing games until the operational migration exists. */
    public function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Check for due work in SQL before sending a season lease across the network. */
    public function waitingScope(string $monitorTable, string $dataset): \Closure
    {
        return function ($query) use ($monitorTable, $dataset): void {
            $inventory = DB::table('nhl_games')->selectRaw('1')
                ->whereColumn('nhl_games.season_id', $monitorTable.'.season_id')
                ->whereColumn('nhl_games.game_type', $monitorTable.'.game_type')
                ->whereIn('nhl_games.game_state', ['OFF', 'FINAL']);
            $query->where('status', '<>', 'monitoring')
                ->orWhereRaw("CAST(pending_games AS TEXT) NOT IN ('[]', '{}')")
                ->orWhereExists($this->due($inventory, $dataset));
        };
    }

    /** Restrict the caller's completed-game inventory without transferring verified games to workers. */
    public function due(Builder $games, string $dataset): Builder
    {
        // Let the correction finish all claimed feeds before a monitor reads the game.
        $games->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(self::TABLE.' as active_refresh')
            ->whereColumn('active_refresh.nhl_game_id', 'nhl_games.nhl_game_id')
            ->where('active_refresh.lease_expires_at', '>', now()));

        return $games->whereNotExists(function (Builder $verified) use ($dataset): void {
            $verified->selectRaw('1')->from(self::TABLE.' as verification')
                ->whereColumn('verification.nhl_game_id', 'nhl_games.nhl_game_id')
                ->where('verification.dataset', $dataset)
                ->where('verification.rule_version', self::RULES[$dataset])
                ->whereNotNull('verification.checked_at')
                ->where(fn (Builder $q) => $q->whereNull('verification.next_check_at')
                    ->orWhere('verification.next_check_at', '>', now()));
        });
    }

    /**
     * Adopt prior published checks in one bounded season, without re-auditing old games.
     * Never replace a newer result, a changed rule or an explicit invalidation with legacy evidence.
     */
    public function adopt(Builder $games, string $season, int $type, string $dataset): void
    {
        $missing = (clone $games)->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(self::TABLE.' as v')
            ->whereColumn('v.nhl_game_id', 'nhl_games.nhl_game_id')->where('v.dataset', $dataset))->pluck('nhl_game_id');
        if ($missing->isEmpty()) {
            return;
        }

        $one = in_array($dataset, NhlTierOneHealth::SOURCES, true);
        $health = $one ? app(NhlTierOneHealth::class) : app(NhlTierTwoFactHealth::class);
        $saved = $health->cache()->get($health->key($season, $type), []);
        $changes = [];
        foreach ($missing->chunk(200) as $group) {
            $keys = $group->map(fn ($id) => 'pregame-dependency-change:'.$id)->values()->all();
            $changes += $health->cache()->many($keys);
        }
        $rows = [];
        foreach ($missing as $id) {
            $prior = $saved['rows'][$id] ?? [];
            $finding = $one ? ($prior['sources'][$dataset] ?? []) : ($prior[$dataset] ?? []);
            $checked = $finding === [] ? null : ($finding['checked_at'] ?? $prior['checked_at'] ?? null);
            if ($checked) {
                $finding['checked_at'] = $checked;
            }
            $changed = $changes['pregame-dependency-change:'.$id] ?? null;
            $passed = $checked && ($finding['coverage'] ?? null) === 'complete'
                && ($finding['quality'] ?? null) === 'pass' && (! $changed || strtotime($checked) > strtotime($changed));
            $rows[] = [
                'nhl_game_id' => $id, 'dataset' => $dataset, 'rule_version' => 1,
                'checked_at' => $checked, 'next_check_at' => $passed ? null : now(),
                'finding' => $checked ? json_encode($finding, JSON_THROW_ON_ERROR) : null,
            ];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table(self::TABLE)->insertOrIgnore($chunk);
        }
    }

    /** Persist the latest result for an independent fact audit. */
    public function record(int $id, string $dataset, array $finding): void
    {
        $this->recordPage($id, [$dataset => $finding]);
    }

    /** A successful check retires only its dataset. Outstanding findings retry after the repair cooldown. */
    public function recordPage(int $id, array $findings): void
    {
        $findings = array_filter($findings, fn ($finding) => ! empty($finding['checked_at']));
        if ($findings === [] || ! $this->available()
            || ! DB::table('nhl_games')->where('nhl_game_id', $id)->whereIn('game_state', ['FINAL', 'OFF'])->exists()) {
            return;
        }
        DB::table(self::TABLE)->insertOrIgnore(array_map(
            fn (string $dataset): array => ['nhl_game_id' => $id, 'dataset' => $dataset],
            array_keys($findings)
        ));
        foreach ($findings as $dataset => $finding) {
            $passed = ($finding['coverage'] ?? null) === 'complete' && ($finding['quality'] ?? null) === 'pass';
            DB::table(self::TABLE)->where('nhl_game_id', $id)->where('dataset', $dataset)
                ->where(fn (Builder $q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', $finding['checked_at']))
                ->where(fn (Builder $q) => $q->whereNull('invalidated_at')->orWhere('invalidated_at', '<=', $finding['checked_at']))
                ->update([
                    'checked_at' => $finding['checked_at'],
                    'finding' => json_encode($finding, JSON_THROW_ON_ERROR),
                    'rule_version' => self::RULES[$dataset],
                    'next_check_at' => $passed ? null : now()->addMinutes(15),
                ]);
        }
    }

    /** Remember changes even during Pause. Resume can claim only the affected game. */
    public function invalidate(int $id, array $datasets): void
    {
        if (! $this->available()) {
            return;
        }
        DB::table(self::TABLE)->insertOrIgnore(array_map(
            fn (string $dataset): array => ['nhl_game_id' => $id, 'dataset' => $dataset],
            $datasets
        ));
        DB::table(self::TABLE)->where('nhl_game_id', $id)->whereIn('dataset', $datasets)
            ->update(['next_check_at' => now(), 'invalidated_at' => now()->format('Y-m-d\TH:i:s.vP')]);
    }

    /**
     * Remember new finals before they age out of the discovery window, even while paused.
     * Games already older than seven days never acquire a retroactive provider refresh.
     */
    public function dispatchCorrections(): void
    {
        if (! $this->available()) {
            return;
        }
        $this->restoreAfterCacheClear();
        $now = now();
        $recent = DB::table('nhl_games')->whereIn('game_state', ['FINAL', 'OFF'])
            ->whereBetween('game_date', [$now->copy()->subDays(7)->toDateString(), $now->toDateString()])
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from(self::TABLE.' as s')
                ->whereColumn('s.nhl_game_id', 'nhl_games.nhl_game_id')->where('dataset', 'day7:schedule'))
            ->orderByDesc('game_date')->limit(50)->get(['nhl_game_id', 'game_date', 'start_time_utc']);
        foreach ($recent as $game) {
            $date = Carbon::parse($game->game_date);
            $start = $game->start_time_utc ? Carbon::parse($game->start_time_utc, 'UTC') : $date;
            $due = $start->greaterThan($now->copy()->subDay())
                ? $now->copy()->addDays(7)
                : $date->addDays(7)->endOfDay();
            DB::table(self::TABLE)->insertOrIgnore(array_map(fn (string $source): array => [
                'nhl_game_id' => $game->nhl_game_id, 'dataset' => 'day7:'.$source, 'refresh_due_at' => $due,
            ], self::PROVIDERS));
        }

        $due = DB::table(self::TABLE.' as s')->join('nhl_games as g', 'g.nhl_game_id', '=', 's.nhl_game_id')
            ->join('nhl_tier_one_source_monitors as m', function ($join): void {
                $join->on('m.season_id', '=', 'g.season_id')->on('m.game_type', '=', 'g.game_type')
                    ->whereRaw("substr(s.dataset, 1, 5) = 'day7:' AND substr(s.dataset, 6) = m.source");
            })
            ->where('m.is_enabled', true)->whereIn('g.game_state', ['FINAL', 'OFF'])
            ->where('s.refresh_due_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('s.lease_expires_at')->orWhere('s.lease_expires_at', '<=', $now))
            ->orderBy('s.refresh_due_at')->orderBy('s.nhl_game_id')->orderBy('s.dataset')->limit(40)
            ->get(['s.nhl_game_id', 's.dataset'])->groupBy('nhl_game_id');

        // Never split a game across deliveries at the page boundary.
        if ($due->sum(fn ($sources) => $sources->count()) === 40) {
            $due->pop();
        }
        foreach ($due as $gameId => $sources) {
            $token = (string) Str::uuid();
            $claimed = DB::table(self::TABLE)->where('nhl_game_id', $gameId)->whereIn('dataset', $sources->pluck('dataset'))
                ->where('refresh_due_at', '<=', $now)
                ->where(fn ($q) => $q->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<=', $now))
                ->update(['refresh_token' => $token, 'lease_expires_at' => $now->copy()->addMinutes(15)]);
            if ($claimed) {
                RefreshNhlGameCorrectionsJob::dispatch((int) $gameId, $token);
            }
        }
    }

    /** Recover prepared season views after a cache flush without re-running any game checks. */
    private function restoreAfterCacheClear(): void
    {
        foreach ([app(NhlTierOneHealth::class), app(NhlTierTwoFactHealth::class)] as $health) {
            $one = $health instanceof NhlTierOneHealth;
            $table = $one ? 'nhl_tier_one_source_monitors' : 'nhl_tier_two_fact_monitors';
            $scopes = DB::table($table)->distinct()->get(['season_id', 'game_type']);
            foreach ($scopes as $scope) {
                $key = $health->key($scope->season_id, (int) $scope->game_type);
                $cache = $health->cache();
                // The small companion key keeps the scheduler from reading whole season blobs every minute.
                if ($cache->get($key.':restored')) {
                    continue;
                }
                $cache->lock($key.':lock', 120)->get(function () use ($cache, $key, $health, $scope, $one): void {
                    if (! $cache->has($key)) {
                        $rows = $this->storedRows($scope->season_id, (int) $scope->game_type, $one);
                        if ($rows !== []) {
                            $cache->forever($key, $one ? $health->restoredPublication($scope->season_id, (int) $scope->game_type, $rows)
                                : ['rows' => $rows]);
                        }
                    }
                    $cache->forever($key.':restored', true);
                });
            }
        }
    }

    /**
     * Read published regular-season checks without adopting or refreshing them.
     *
     * @param array<int, string> $gameSeasons Season IDs keyed by NHL game ID.
     * @return array<int, array<string, array>> Findings keyed by game ID and dataset.
     */
    public function publishedFindings(array $gameSeasons): array
    {
        if ($gameSeasons === []) {
            return [];
        }

        $findings = [];
        if ($this->available()) {
            $rows = DB::table(self::TABLE)->whereIn('nhl_game_id', array_keys($gameSeasons))
                ->whereIn('dataset', array_keys(self::RULES))
                ->get(['nhl_game_id', 'dataset', 'finding', 'checked_at', 'next_check_at', 'rule_version']);
            foreach ($rows as $row) {
                $current = (int) $row->rule_version === self::RULES[$row->dataset]
                    && $row->next_check_at === null && $row->checked_at && $row->finding;
                $findings[$row->nhl_game_id][$row->dataset] = $current
                    ? json_decode($row->finding, true, flags: JSON_THROW_ON_ERROR) : [];
            }
        }

        // During adoption, load each missing tier at most once per season and retain only the requested games.
        foreach ([1 => NhlTierOneHealth::SOURCES, 2 => NhlTierTwoFactHealth::TYPES] as $tier => $datasets) {
            $missing = [];
            foreach ($gameSeasons as $id => $season) {
                if (array_diff($datasets, array_keys($findings[$id] ?? []))) {
                    $missing[$season][] = $id;
                }
            }
            foreach ($missing as $season => $ids) {
                $health = $tier === 1 ? app(NhlTierOneHealth::class) : app(NhlTierTwoFactHealth::class);
                $saved = $health->cache()->get($health->key((string) $season, 2))['rows'] ?? [];
                foreach ($ids as $id) {
                    $published = $tier === 1 ? ($saved[$id]['sources'] ?? []) : ($saved[$id] ?? []);
                    // The left side includes explicitly invalidated datasets, which must stay unverified.
                    $findings[$id] = ($findings[$id] ?? []) + array_intersect_key($published, array_flip($datasets));
                }
                unset($saved);
            }
        }

        return $findings;
    }

    /** Reconstruct the existing read contract from the last independently published findings. */
    public function storedRows(string $season, int $type, bool $one): array
    {
        if (! $this->available()) {
            return [];
        }
        $items = DB::table(self::TABLE.' as v')->join('nhl_games as g', 'v.nhl_game_id', '=', 'g.nhl_game_id')
            ->where('g.season_id', $season)->where('g.game_type', $type)->whereIn('g.game_state', ['OFF', 'FINAL'])
            ->whereIn('v.dataset', $one ? NhlTierOneHealth::SOURCES : NhlTierTwoFactAudit::TYPES)
            ->whereNotNull('v.finding')->orderBy('v.nhl_game_id')
            ->get(['v.*', 'g.game_date', 'g.away_team_abbrev', 'g.home_team_abbrev']);
        $rows = [];
        foreach ($items as $item) {
            $id = (int) $item->nhl_game_id;
            $finding = json_decode($item->finding, true, flags: JSON_THROW_ON_ERROR);
            if (! $one) {
                $rows[$id][$item->dataset] = $finding;
                continue;
            }
            $rows[$id] ??= ['game_id' => $id, 'date' => $item->game_date, 'away' => $item->away_team_abbrev,
                'home' => $item->home_team_abbrev, 'importing' => false, 'checked_at' => $item->checked_at, 'sources' => []];
            $rows[$id]['checked_at'] = max($rows[$id]['checked_at'], $item->checked_at);
            $rows[$id]['sources'][$item->dataset] = $finding;
        }

        return $rows;
    }

    /** Process the claimed sources once, independently checkpointing partial success. */
    public function refresh(int $gameId, string $token): void
    {
        foreach (self::PROVIDERS as $source) {
            DB::transaction(function () use ($gameId, $token, $source): void {
                $claim = DB::table(self::TABLE)->where('nhl_game_id', $gameId)->where('dataset', 'day7:'.$source)
                    ->where('refresh_token', $token)->where('lease_expires_at', '>', now());
                if (! (clone $claim)->lockForUpdate()->first()) {
                    return;
                }
                $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->whereIn('game_state', ['FINAL', 'OFF'])->first();
                $release = ['refresh_token' => null, 'lease_expires_at' => null];
                if (! $game || ! DB::table('nhl_tier_one_source_monitors')->where('season_id', $game->season_id)
                    ->where('game_type', $game->game_type)->where('source', $source)->where('is_enabled', true)->exists()
                    || DB::table('nhl_import_progress')->where('game_id', (string) $gameId)->where('status', 'running')->exists()) {
                    $claim->update($release);

                    return;
                }
                $changed = match ($source) {
                    'schedule' => app(NhlScheduleRefresh::class)->refreshCompletedGame($game),
                    'pbp' => app(ImportNHLPlayByPlay::class)->refreshCompletedGame($gameId),
                    'boxscore' => app(ImportNhlBoxscore::class)->refreshCompletedGame($gameId),
                    'shifts' => app(ImportNhlShifts::class)->refreshCompletedGame($gameId),
                };
                if (! $claim->where('lease_expires_at', '>', now())->update([...$release, 'refreshed_at' => now(), 'refresh_due_at' => null, 'last_error' => null])) {
                    throw new \RuntimeException('The NHL correction lease expired.');
                }
                $this->invalidate($gameId, array_keys(self::RULES));
                if ($changed) {
                    DB::afterCommit(fn () => app(NhlPregameDependencies::class)->changed($gameId));
                }
            });
        }
    }

    /** Retain successful sources and back off failed or interrupted claims, capped at one day. */
    public function failed(int $gameId, string $token): void
    {
        $claim = DB::table(self::TABLE)->where('nhl_game_id', $gameId)->where('refresh_token', $token);
        $failures = 1 + (int) $claim->max('failures');
        $claim->update([
            'failures' => $failures, 'last_error' => 'Final NHL correction check failed. Inspect Horizon.',
            'refresh_due_at' => now()->addMinutes(min(1440, 15 * (2 ** min(7, $failures - 1)))),
            'refresh_token' => null, 'lease_expires_at' => null,
        ]);
    }
}
