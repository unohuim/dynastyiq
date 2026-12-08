<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlGameSummary;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\User;
use App\Support\Stats\StatsPayloadAssembler;
use Illuminate\Support\Facades\DB;
use App\Events\FantraxLeagueCreated;
use App\Events\FantraxLeagueUpdated;
use App\Jobs\SyncFantraxLeagueJob;
use App\Traits\HasAPITrait;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

class FantraxLeagueService
{
    use HasAPITrait;

    /**
     * Read the current provider scoring period and viewer-owned matchups without persisting or syncing.
     *
     * @param array<int,array<string,mixed>> $teams Authorized viewer-scoped team metadata.
     * @return array<string,mixed>
     */
    public function currentMatchup(PlatformLeague $league, array $teams, bool $includeScores = true): array
    {
        $payload = $this->matchupApi($league, 'league_info', ['excludePlayerInfo' => 'true']);
        if (! is_array($payload) || ! is_array($payload['scoringPeriods'] ?? null)
            || ! is_array($payload['matchups'] ?? null)) {
            throw new \DomainException('Fantrax scoring periods or matchups are unavailable.');
        }

        $now = CarbonImmutable::now();
        $current = [];
        foreach ($payload['scoringPeriods'] as $period) {
            if (! is_array($period) || ! (is_int($period['number'] ?? null)
                    || (is_string($period['number'] ?? null) && ctype_digit($period['number'])))
                || (int) $period['number'] < 1) {
                throw new \DomainException('Fantrax scoring period identity is unavailable.');
            }
            foreach (['startDate', 'endDate'] as $key) {
                if (! is_string($period[$key] ?? null)
                    || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/', $period[$key])) {
                    throw new \DomainException('Fantrax scoring period timezone is unavailable.');
                }
            }
            $start = CarbonImmutable::parse($period['startDate']);
            $end = CarbonImmutable::parse($period['endDate']);
            if ($start->greaterThan($end)) {
                throw new \DomainException('Fantrax scoring period dates are inconsistent.');
            }
            if ($now->betweenIncluded($start, $end)) {
                $current[] = ['number' => (int) $period['number'], 'start_at' => $period['startDate'], 'end_at' => $period['endDate']];
            }
        }
        if (count($current) > 1) {
            throw new \DomainException('Fantrax current scoring period is ambiguous.');
        }
        $result = ['league_id' => $league->id, 'fetched_at' => $now->toIso8601String(),
            'points_based' => in_array(data_get($payload, 'scoringSystem.type'), ['POINTS_BASED', 'HEAD_TO_HEAD_POINTS_BASED'], true),
            'period' => $current[0] ?? null, 'matchups' => [], 'message' => null];
        if ($current === []) {
            return [...$result, 'message' => 'There is no current scoring period.'];
        }
        $byId = collect($teams)->keyBy(fn (array $team): string => (string) $team['id']);
        $owned = $byId->filter(fn (array $team): bool => (bool) ($team['owned_by_me'] ?? false));
        if ($owned->isEmpty()) {
            return [...$result, 'message' => 'No active team is linked to your account in this league.'];
        }
        foreach ($payload['matchups'] as $group) {
            if (! is_array($group) || (string) ($group['period'] ?? '') !== (string) $current[0]['number']) {
                continue;
            }
            if (! is_array($group['matchupList'] ?? null)) {
                throw new \DomainException('Fantrax current matchup list is unavailable.');
            }
            foreach ($group['matchupList'] as $pair) {
                if (! is_array($pair)) {
                    throw new \DomainException('Fantrax matchup is malformed.');
                }
                $sides = [];
                foreach (['away', 'home'] as $side) {
                    $raw = $pair[$side] ?? null;
                    if (! is_array($raw)) {
                        throw new \DomainException('Fantrax matchup side is unavailable.');
                    }
                    $id = is_scalar($raw['id'] ?? null) ? (string) $raw['id'] : '';
                    $tbd = ($raw['TBD'] ?? false) === true;
                    if (! $tbd && ! $byId->has($id)) {
                        continue 2; // Never borrow another division's team or guess a missing identity.
                    }
                    $team = $tbd ? null : $byId->get($id);
                    $sides[$side] = $team === null ? ['id' => null, 'name' => null, 'tbd' => true] : [
                        'id' => $team['id'], 'name' => $team['name'], 'tbd' => false,
                        'owned_by_me' => (bool) ($team['owned_by_me'] ?? false),
                        'owner_avatar_url' => $team['owner_avatar_url'] ?? null,
                        'owner_avatar_urls' => $team['owner_avatar_urls'] ?? [],
                    ];
                }
                if (($sides['away']['owned_by_me'] ?? false) || ($sides['home']['owned_by_me'] ?? false)) {
                    $result['matchups'][] = $sides;
                }
            }
        }

        $result['message'] = $result['matchups'] === [] ? 'No matchup is available for your team in this scoring period.' : null;
        if ($includeScores && $result['matchups'] !== []) {
            try {
                $scores = $this->matchupApi($league, 'matchup_scores', ['period' => $current[0]['number']]);
                if ((string) ($scores['period'] ?? '') !== (string) $current[0]['number'] || ! is_array($scores['matchups'] ?? null)) {
                    throw new \DomainException('Fantrax score period does not match.');
                }
                foreach ($result['matchups'] as &$pair) {
                    $matches = collect($scores['matchups'])->filter(fn ($score): bool => is_array($score)
                        && (string) data_get($score, 'away.teamId', '') === (string) ($pair['away']['id'] ?? '')
                        && (string) data_get($score, 'home.teamId', '') === (string) ($pair['home']['id'] ?? ''))->values();
                    if ($matches->count() !== 1) {
                        continue;
                    }
                    $score = $matches[0];
                    foreach (['away', 'home'] as $side) {
                        foreach (['score', 'gamesPlayed', 'categoryWins', 'categoryLosses', 'categoryTies'] as $key) {
                            $pair[$side][$key] = $this->matchupNumber($score[$side][$key] ?? null);
                        }
                    }
                    $pair['categories'] = collect($score['categories'] ?? [])->filter(fn ($row) => is_array($row))
                        ->map(fn (array $row): array => ['name' => (string) ($row['name'] ?? ''),
                            'short_name' => (string) ($row['shortName'] ?? ''), 'group' => (string) ($row['group'] ?? ''),
                            'away' => $this->matchupCategory($row['away'] ?? []),
                            'home' => $this->matchupCategory($row['home'] ?? [])])->values()->all();
                }
                unset($pair);
                $result['scores_available'] = true;
            } catch (\Throwable) {
                $result['scores_available'] = false;
                $result['score_message'] = 'Current scores could not be refreshed. Please retry.';
            }
        }

        return $result;
    }

    /** Read only the configured Fantrax matchup endpoints with an identified application client. */
    private function matchupApi(PlatformLeague $league, string $endpoint, array $query): array
    {
        $url = $this->getApiUrl('fantrax', $endpoint,
            ['leagueId' => rawurlencode((string) $league->platform_league_id)], $query);
        $data = Http::withUserAgent('DynastyIQ/1.0')->connectTimeout(5)->timeout(20)->acceptJson()->get($url)->throw()->json();
        if (! is_array($data)) {
            throw new \DomainException('Fantrax matchup response is not JSON.');
        }

        return $data;
    }

    /** Preserve missing values as null, including provider omissions that are not explicit zeroes. */
    private function matchupNumber(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** Return only display-safe numeric category evidence, never provider HTML. */
    private function matchupCategory(mixed $row): array
    {
        $row = is_array($row) ? $row : [];

        return ['value' => $this->matchupNumber($row['value'] ?? null),
            'display' => is_scalar($row['display'] ?? null) ? strip_tags((string) $row['display']) : null,
            'points' => $this->matchupNumber($row['points'] ?? null),
            'outcome' => in_array($row['outcome'] ?? null, ['WIN', 'LOSS', 'TIE'], true) ? $row['outcome'] : null];
    }

    /**
     * Return provider period performance, or explicitly labelled local scores for its historical rosters.
     *
     * @param array<int,array<string,mixed>> $teams Viewer-scoped canonical team metadata.
     * @return array<string,mixed>
     */
    public function matchupPlayers(PlatformLeague $league, array $teams, int $period, string $awayId, string $homeId): array
    {
        $current = $this->currentMatchup($league, $teams, false);
        $pair = collect($current['matchups'])->first(fn (array $row): bool =>
            (string) ($row['away']['id'] ?? '') === $awayId && (string) ($row['home']['id'] ?? '') === $homeId);
        abort_unless(($current['period']['number'] ?? null) === $period && $pair !== null, 404);
        $selection = ['league_id' => $league->id, 'period' => $period, 'away_team_id' => $awayId, 'home_team_id' => $homeId,
            'points_based' => $current['points_based']];
        $provided = $this->providerMatchupPlayers($league, $selection, $pair);
        if ($provided['status'] === 'available') {
            return [...$provided, 'source' => 'fantrax'];
        }

        return $this->localMatchupPlayers($league, $selection, $pair, $current['period']);
    }

    /** Read public provider player totals without cookies or a browser session. */
    private function providerMatchupPlayers(PlatformLeague $league, array $selection, array $pair): array
    {
        ['period' => $period, 'away_team_id' => $awayId, 'home_team_id' => $homeId] = $selection;
        $message = ['status' => 'unavailable', 'message' => 'Player performance could not be loaded. Please retry.'];
        $body = ['msgs' => [['method' => 'getLiveScoringStats', 'data' => [
            'leagueId' => (string) $league->platform_league_id, 'date' => CarbonImmutable::now('America/Toronto')->toDateString(),
            'period' => (string) $period, 'viewType' => '2', 'playerViewType' => '2', 'sppId' => '-1', 'newView' => 'True',
            'matchupId' => $awayId.'_'.$homeId,
        ]]]];
        try {
            $raw = Http::withUserAgent('DynastyIQ/1.0')->connectTimeout(5)->timeout(20)->acceptJson()
                ->post('https://www.fantrax.com/fxpa/req?'.http_build_query(['leagueId' => $league->platform_league_id]), $body)
                ->throw()->json();
            $accessError = data_get($raw, 'pageError.code') ?? data_get($raw, 'responses.0.data.pageError.code');
            if (in_array($accessError, ['WARNING_NOT_LOGGED_IN', 'NOT_MEMBER_OF_LEAGUE'], true)) {
                return [...$selection, 'status' => 'unavailable',
                    'message' => 'Player performance is not available from Fantrax’s API for this league.'];
            }
            if (! is_array($raw) || data_get($raw, 'pageError') !== null) {
                return [...$selection, ...$message];
            }
            $data = data_get($raw, 'responses.0.data');
            if (! is_array($data) || (string) data_get($data, 'displayedSelections.period') !== (string) $period
                || (string) data_get($data, 'displayedSelections.viewTypeId') !== '2'
                || ! is_array(data_get($data, 'statsPerTeam.allTeamsStats'))
                || ! is_array($data['scorerMap'] ?? null) || ! is_array($data['scoringCategoriesPerGroup'] ?? null)) {
                return [...$selection, 'status' => 'unavailable', 'message' => 'Fantrax did not return player totals for this scoring period.'];
            }
            $identities = $this->matchupScorers($data['scorerMap']);
            $sides = [];
            foreach (['away' => $awayId, 'home' => $homeId] as $side => $teamId) {
                $groups = [];
                $stats = data_get($data, 'statsPerTeam.allTeamsStats.'.$teamId.'.ACTIVE.statsMap');
                if (! is_array($stats)) {
                    return [...$selection, 'status' => 'unavailable', 'message' => 'Fantrax has not provided both teams’ period performance.'];
                }
                foreach ($stats as $id => $earned) {
                    if (! str_starts_with((string) $id, '_') && (! isset($identities[$id]) || ! is_array($earned) || ! is_array($earned['object2'] ?? null))) {
                        return [...$selection, 'status' => 'unavailable', 'message' => 'Fantrax has incomplete player identity or period-stat evidence.'];
                    }
                }
                foreach (['2010' => 'Skaters', '2020' => 'Goalies'] as $groupId => $label) {
                    $columns = collect($data['scoringCategoriesPerGroup'][$groupId] ?? [])->filter(fn ($row) => is_array($row) && isset($row['id']))
                        ->map(fn (array $row): array => ['key' => (string) $row['id'],
                            'label' => (string) ($row['shortName'] ?? $row['name'] ?? ''), 'name' => (string) ($row['name'] ?? '')])->values()->all();
                    $players = [];
                    foreach ($stats as $id => $earned) {
                        if (str_starts_with((string) $id, '_') || ($identities[$id]['group'] ?? null) !== (string) $groupId
                            || ($selection['points_based'] && is_numeric($earned['object1'] ?? null) && (float) $earned['object1'] === 0.0)) {
                            continue;
                        }
                        $scorer = $identities[$id]['scorer'];
                        $values = [];
                        foreach ($stats[$id]['object2'] ?? [] as $cell) {
                            if (is_array($cell) && isset($cell['scipId'])) {
                                $values[(string) $cell['scipId']] = ['value' => $this->matchupNumber($cell['av'] ?? null),
                                    'display' => is_scalar($cell['sv'] ?? null) ? strip_tags((string) $cell['sv']) : null,
                                    'points' => $this->matchupNumber($cell['fpts'] ?? null)];
                            }
                        }
                        $players[] = ['fantrax_player_id' => (string) $id, 'name' => (string) ($scorer['name'] ?? ''),
                            'position' => (string) ($scorer['posShortNames'] ?? ''), 'nhl_team' => (string) ($scorer['teamShortName'] ?? ''),
                            'fantasy_points' => $this->matchupNumber($stats[$id]['object1'] ?? null), 'stats' => $values];
                    }
                    usort($players, fn (array $a, array $b): int => ($b['fantasy_points'] ?? -INF) <=> ($a['fantasy_points'] ?? -INF));
                    $groups[] = ['key' => (string) $groupId, 'name' => $label, 'columns' => $columns, 'players' => $players];
                }
                $sides[$side] = ['id' => $teamId, 'name' => $pair[$side]['name'], 'groups' => $groups];
            }

            return [...$selection, 'status' => 'available', 'fetched_at' => CarbonImmutable::now()->toIso8601String(), 'teams' => $sides];
        } catch (\Throwable) {
            return [...$selection, ...$message];
        }
    }

    /**
     * Calculate NHL period performance only for recorded membership intervals, not present-day rosters.
     * This is a read-only comparison and never replaces Fantrax's official matchup score.
     *
     * @param array<string,mixed> $selection
     * @param array<string,array<string,mixed>> $pair
     * @param array<string,mixed> $period
     * @return array<string,mixed>
     */
    private function localMatchupPlayers(PlatformLeague $league, array $selection, array $pair, array $period): array
    {
        $start = CarbonImmutable::parse($period['start_at']);
        $end = CarbonImmutable::parse($period['end_at']);
        $categories = app(PlatformLeagueScoringCategoryService::class)->payloadRows($league);
        if ($categories === []) {
            return [...$selection, 'status' => 'unavailable', 'message' => 'League scoring rules are not available for local calculation.'];
        }
        $columns = collect($categories)->map(fn (array $category, int $index): array => [
            'key' => 'category_'.$index,
            'label' => $category['short'] ?? $category['label'] ?? $category['name'] ?? 'Stat',
            'name' => $category['label'] ?? $category['name'] ?? 'Stat',
            'formula' => trim((string) ($category['stat_key'] ?? ''))
                ?: (trim((string) ($category['auto_stat_key'] ?? '')) ?: ($category['formula'] ?? null)),
            'fantasy_scoring_category' => true,
            'fantasy_weight' => $category['value'] ?? null,
            'position_values' => $category['position_values'] ?? [],
            'normalized_group' => $category['normalized_group'] ?? $category['group'] ?? $category['provider_group'] ?? '',
            'is_supported' => (bool) ($category['is_supported'] ?? false),
        ])->all();
        $memberships = DB::table('platform_roster_memberships as m')
            ->join('platform_teams as t', 't.id', '=', 'm.platform_team_id')
            ->join('players as p', 'p.id', '=', 'm.player_id')
            ->where('t.platform_league_id', $league->id)->where('m.platform', 'fantrax')
            ->whereIn('t.platform_team_id', [$selection['away_team_id'], $selection['home_team_id']])
            ->where('m.starts_at', '<=', $end->utc())
            ->where(fn ($query) => $query->whereNull('m.ends_at')->orWhere('m.ends_at', '>', $start->utc()))
            ->select('m.*', 't.platform_team_id as provider_team_id', 'p.nhl_id')->get();
        if (collect([$selection['away_team_id'], $selection['home_team_id']])->contains(
            fn (string $teamId): bool => ! $memberships->contains('provider_team_id', $teamId)
        )) {
            return [...$selection, 'status' => 'unavailable', 'message' => 'Roster history is not available for this scoring period.'];
        }
        $summaries = NhlGameSummary::query()->with(['game', 'player'])
            ->whereIn('nhl_player_id', $memberships->pluck('nhl_id')->filter()->unique())
            ->whereHas('game', fn ($query) => $query->whereBetween('game_date', [$start->toDateString(), $end->toDateString()]))
            ->get();
        $sides = [];
        foreach (['away', 'home'] as $side) {
            $teamId = $selection[$side.'_team_id'];
            $roster = $memberships->where('provider_team_id', $teamId);
            $eligible = $summaries->filter(function (NhlGameSummary $summary) use ($roster, $start, $end): bool {
                $playedAt = $summary->game->start_time_utc
                    ? CarbonImmutable::parse($summary->game->start_time_utc, 'UTC')
                    : CarbonImmutable::parse($summary->game->game_date->toDateString(), $start->timezone);
                return $playedAt->betweenIncluded($start, $end) && $roster->contains(fn (object $membership): bool =>
                    (int) $membership->nhl_id === (int) $summary->nhl_player_id
                    && $playedAt->greaterThanOrEqualTo(CarbonImmutable::parse($membership->starts_at, 'UTC'))
                    && ($membership->ends_at === null || $playedAt->lessThan(CarbonImmutable::parse($membership->ends_at, 'UTC'))));
            });
            $groups = [];
            foreach (['2010' => 'Skaters', '2020' => 'Goalies'] as $groupId => $label) {
                $goalie = (string) $groupId === '2020';
                $groupColumns = array_values(array_filter($columns, fn (array $column): bool =>
                    str_contains(strtoupper($column['normalized_group']), 'GOALIE') === $goalie));
                $players = [];
                foreach ($eligible->groupBy('nhl_player_id') as $playerId => $games) {
                    $player = $games->first()->player;
                    if (! $player || (bool) $player->is_goalie !== $goalie) {
                        continue;
                    }
                    if ($goalie) {
                        $games = $games->filter(fn (NhlGameSummary $game): bool => (int) $game->toi > 0
                            || (int) $game->sa > 0 || $game->goalie_decision !== null);
                        if ($games->isEmpty()) {
                            continue;
                        }
                    }
                    $totals = $this->matchupGameTotals($games);
                    $row = app(StatsPayloadAssembler::class)->scoreFantasyStats([
                        ...$totals, 'pos' => $goalie ? 'G' : $player->position, 'pos_type' => $player->pos_type, 'is_goalie' => $goalie,
                    ], $groupColumns);
                    $points = $selection['points_based'] ? $row['fantasy_pts'] : null;
                    if ($selection['points_based'] ? $points !== null && (float) $points === 0.0
                        : ! collect($groupColumns)->contains(fn (array $column): bool => is_numeric($row[$column['key']] ?? null) && (float) $row[$column['key']] !== 0.0)) {
                        continue;
                    }
                    $membership = $roster->first(fn (object $member): bool => (int) $member->nhl_id === (int) $playerId);
                    $players[] = ['player_id' => $player->id, 'nhl_player_id' => (int) $playerId,
                        'fantrax_player_id' => $membership->platform_player_id ?? (string) $player->id,
                        'name' => $player->full_name ?: trim($player->first_name.' '.$player->last_name), 'position' => $goalie ? 'G' : $player->position,
                        'nhl_team' => $player->team_abbrev, 'fantasy_points' => $points,
                        'points_complete' => $row['fantasy_pts_complete'],
                        'stats' => collect($groupColumns)->mapWithKeys(fn (array $column): array =>
                            [$column['key'] => ['value' => $row[$column['key']] ?? null,
                                'display' => is_numeric($row[$column['key']] ?? null) && preg_match('/^(?:ev_|pp_|pk_)?sv_pct$/', (string) $column['formula'])
                                    ? number_format((float) $row[$column['key']], 3, '.', '') : null]])->all()];
                }
                usort($players, fn (array $a, array $b): int => ($b['fantasy_points'] ?? -INF) <=> ($a['fantasy_points'] ?? -INF)
                    ?: strcmp($a['name'], $b['name']));
                $groups[] = ['key' => (string) $groupId, 'name' => $label,
                    'columns' => array_map(fn (array $column): array => array_intersect_key($column, array_flip(['key', 'label', 'name'])), $groupColumns),
                    'players' => $players];
            }
            $sides[$side] = ['id' => $teamId, 'name' => $pair[$side]['name'], 'groups' => $groups];
        }

        return [...$selection, 'status' => 'available', 'source' => 'diq_calculated',
            'fetched_at' => CarbonImmutable::now()->toIso8601String(), 'teams' => $sides];
    }

    /**
     * Aggregate saved game counts and recompute rates from their period denominators.
     *
     * @param \Illuminate\Support\Collection<int,NhlGameSummary> $games
     * @return array<string,mixed>
     */
    private function matchupGameTotals(\Illuminate\Support\Collection $games): array
    {
        $totals = [];
        foreach ($games as $game) {
            foreach ($game->getAttributes() as $key => $value) {
                if (is_numeric($value) && ! in_array($key, ['id', 'nhl_game_id', 'nhl_player_id', 'nhl_team_id'], true)) {
                    $totals[$key] = ($totals[$key] ?? 0) + (float) $value;
                }
            }
        }
        foreach (array_keys($totals) as $key) {
            if ($games->contains(fn (NhlGameSummary $game): bool => ! is_numeric($game->getRawOriginal($key)))) {
                $totals[$key] = null;
            }
        }
        $totals['gp'] = $games->count();
        $totals['wins'] = $games->whereIn('goalie_decision', ['W', 'OTW', 'SOW'])->count();
        $totals['losses'] = $games->where('goalie_decision', 'L')->count();
        $totals['ot_losses'] = $games->whereIn('goalie_decision', ['OTL', 'SOL'])->count();
        $totals['starts'] = $games->where('goalie_started', true)->count();
        $totals['quality_starts'] = $games->where('quality_start', true)->count();
        $totals['really_bad_starts'] = $games->where('really_bad_start', true)->count();
        $totals['hits'] = $totals['h'] ?? null;
        $totals['blocks'] = $totals['b'] ?? null;
        $totals['saves'] = $totals['sv'] ?? null;
        $totals['toi_seconds'] = $totals['toi'] ?? null;
        $totals['sv_pct'] = ($totals['sa'] ?? 0) > 0 && is_numeric($totals['sv'] ?? null) ? $totals['sv'] / $totals['sa'] : null;
        $totals['gaa'] = ($totals['toi'] ?? 0) > 0 && is_numeric($totals['ga'] ?? null) ? 3600 * $totals['ga'] / $totals['toi'] : null;
        $totals['fow_percentage'] = ($totals['fot'] ?? 0) > 0 && is_numeric($totals['fow'] ?? null) ? 100 * $totals['fow'] / $totals['fot'] : null;
        foreach (['' => '', 'ev' => 'ev_', 'pp' => 'pp_', 'pk' => 'pk_'] as $prefix => $alias) {
            $totals[$prefix.'sog_p'] = ($totals[$prefix.'sog'] ?? 0) > 0 && is_numeric($totals[$prefix.'g'] ?? null) ? 100 * $totals[$prefix.'g'] / $totals[$prefix.'sog'] : null;
            if ($prefix !== '') {
                $totals[$alias.'sv_pct'] = ($totals[$prefix.'sa'] ?? 0) > 0 && is_numeric($totals[$prefix.'sv'] ?? null) ? $totals[$prefix.'sv'] / $totals[$prefix.'sa'] : null;
            }
        }

        return $totals;
    }

    /** Resolve provider identities independently of current lineup status; earned rows decide participation. */
    private function matchupScorers(array $map): array
    {
        $identities = [];
        foreach ($map as $teams) {
            foreach (is_array($teams) ? $teams : [] as $groups) {
                foreach (['2010', '2020'] as $group) {
                    foreach (is_array($groups[$group] ?? null) ? $groups[$group] : [] as $entry) {
                        $scorer = is_array($entry) ? ($entry['scorer'] ?? null) : null;
                        if (is_array($scorer) && is_string($scorer['scorerId'] ?? null) && ! empty($scorer['name'])) {
                            $identities[$scorer['scorerId']] = ['group' => $group, 'scorer' => $scorer];
                        }
                    }
                }
            }
        }

        return $identities;
    }

    /**
     * Upsert Fantrax leagues, teams, and user↔team assignments.
     *
     * Expected $leagues item shape (Fantrax):
     * [
     *   'leagueId'   => string,
     *   'leagueName' => string|null,
     *   'leagueLogoUrl' => string|null,
     *   'teamId'     => string,
     *   'teamName'   => string|null,
     *   'teamShortName' => string|null,
     *   'teamLogoUrl' => string|null,
     *   'sport'      => string|null,  // ignored; we canonicalize to "hockey"
     * ]
     */
    public function upsertLeaguesForUser(User $user, array $leagues): void
    {
        $now = now();

        foreach ($this->normalizeLeaguePayloads($leagues) as $payload) {
            $platformLeague = null;
            $team   = null;

            // 1) League + Team inside a small transaction
            DB::transaction(function () use ($payload, $now, &$platformLeague, &$team): void {
                // League (unique: platform + platform_league_id)
                $leagueValues = [
                    'name' => $payload['leagueName'] ?? 'Unnamed League',
                    'sport' => 'hockey', // canonical fallback
                    'synced_at' => $now,
                ];
                $leagueLogoUrl = $this->logoUrl($payload, 'league');

                if ($leagueLogoUrl !== null) {
                    $leagueValues['logo_url'] = $leagueLogoUrl;
                }

                $platformLeague = PlatformLeague::updateOrCreate(
                    [
                        'platform'           => 'fantrax',
                        'platform_league_id' => (string) ($payload['leagueId'] ?? ''),
                    ],
                    $leagueValues
                );


                // Team (unique: league_id + platform_team_id)
                $teamValues = [
                    'name' => $payload['teamName'] ?? 'Unnamed Team',
                    'short_name' => $payload['teamShortName'] ?? null,
                    'synced_at' => $now,
                ];
                $teamLogoUrl = $this->logoUrl($payload, 'team');
                $providerTeamId = (string) ($payload['teamId'] ?? '');

                if ($teamLogoUrl !== null) {
                    $teamValues['logo_url'] = $teamLogoUrl;
                }

                $team = PlatformTeam::updateOrCreate(
                    [
                        'platform_league_id'        => $platformLeague->id,
                        'platform_team_id' => $providerTeamId,
                    ],
                    $teamValues
                );
            });



            // Fire only after the transaction above has committed
            if ($platformLeague?->wasRecentlyCreated) {
                DB::afterCommit(function () use ($platformLeague): void {
                    event(new FantraxLeagueCreated($platformLeague->id));
                });

            }
            // elseif ($platformLeague?->wasChanged()) {
            //     DB::afterCommit(function () use ($platformLeague): void {
            //         event(new FantraxLeagueUpdated($platformLeague->id));
            //     });

            // }


            // 2) User ↔ Team assignment outside txn (so failures don't roll back league/team)
            if ($platformLeague && $team) {
                $keys = [
                    'user_id'   => $user->id,
                    'platform_league_id' => $platformLeague->id,
                ];

                $pivot = [
                    'team_id'    => $team->id,
                    'is_active'  => true,
                    'extras'     => json_encode(['provider' => 'fantrax']),
                    'synced_at'  => $now,
                    'updated_at' => $now,
                ];

                $updated = DB::table('league_user_teams')->where($keys)->update($pivot);

                if ($updated === 0) {
                    $nextSortOrder = (int) DB::table('league_user_teams')
                        ->where('user_id', $user->id)
                        ->max('sort_order') + 1;

                    DB::table('league_user_teams')->insert(
                        $keys + $pivot + ['sort_order' => $nextSortOrder, 'created_at' => $now]
                    );
                }

                SyncFantraxLeagueJob::dispatch((int) $platformLeague->id, (int) $user->id);
            }
        }

    }

    /**
     * Normalize Fantrax flat and nested user-league payloads into league/team rows.
     *
     * @param array<int,array<string,mixed>> $leagues
     * @return array<int,array<string,mixed>>
     */
    private function normalizeLeaguePayloads(array $leagues): array
    {
        $normalized = [];

        foreach ($leagues as $item) {
            $leagueTeams = $item['leaguesTeams'] ?? null;

            if (is_array($leagueTeams)) {
                foreach ($leagueTeams as $team) {
                    if (! is_array($team)) {
                        continue;
                    }

                    $normalized[] = [
                        'leagueId' => $team['leagueId'] ?? null,
                        'leagueName' => $team['league'] ?? null,
                        'leagueLogoUrl' => $item['leagueLogoUrl'] ?? $item['leagueLogo'] ?? null,
                        'teamId' => $team['teamId'] ?? null,
                        'teamName' => $team['team'] ?? null,
                        'teamShortName' => $team['teamShortName'] ?? $team['shortName'] ?? null,
                        'teamLogoUrl' => $team['teamLogo'] ?? $team['teamLogoUrl'] ?? $team['logoUrl128'] ?? $team['logoUrl'] ?? null,
                        'sport' => $item['sport'] ?? $item['sportId'] ?? null,
                    ];
                }

                continue;
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * Find a Fantrax logo URL from known league or team payload keys.
     *
     * @param array<string,mixed> $payload
     */
    private function logoUrl(array $payload, string $scope): ?string
    {
        $keys = $scope === 'league'
            ? ['leagueLogoUrl', 'leagueLogoURL', 'leagueLogo', 'logoUrl', 'logoURL', 'logo_url', 'avatarUrl', 'avatar_url', 'imageUrl', 'image_url', 'iconUrl', 'icon_url']
            : ['teamLogoUrl', 'teamLogoURL', 'teamLogo', 'logoUrl', 'logoURL', 'logo_url', 'avatarUrl', 'avatar_url', 'imageUrl', 'image_url', 'iconUrl', 'icon_url'];

        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_string($value) && filled($value)) {
                return $value;
            }
        }

        return null;
    }
}
