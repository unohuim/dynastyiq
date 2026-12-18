<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Build bounded report output from completed stored facts; never import or predict. */
class CommunityNotificationReport
{
    private int $unavailable = 0;
    /** Reuse canonical xG score precedence, coverage and rookie eligibility. */
    public function __construct(private readonly NhlStatsDashboardPayload $stats, private readonly ProspectEligibilityService $rookies, private readonly NhlDashboardPayload $dashboard)
    {
    }

    /** @return array<string,mixed> Public report body snapshotted at the explicit send time. */
    public function build(array $config, CarbonImmutable $at): array
    {
        $this->unavailable = 0;
        $definition = CommunityNotificationCatalog::reports()[$config['report_key']] ?? null;
        if ($definition === null) {
            throw new RuntimeException('This report type is no longer available. Edit the notification first.');
        }
        $day = $at->setTimezone($config['timezone'])->startOfDay();
        $season = (string) DB::table('nhl_games')->where('game_type', 2)->whereDate('game_date', '<=', $day->toDateString())
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->value('season_id');
        if ($season === '') {
            throw new RuntimeException('No stored NHL regular-season games are available for this report.');
        }
        $window = $this->window($config, $day, $season);
        $rows = str_starts_with($config['report_key'], 'injuries.') ? $this->injuries($config, $window, $at, $season)
            : ($config['entity'] === 'line' ? $this->lines($config, $window, $season) : $this->players($config, $window, $season));
        $label = $definition['label'].' · '.CommunityNotificationCatalog::AGGREGATIONS[$config['aggregation']];

        return ['title' => $config['name'], 'report' => $label, 'period' => $config['report_key'] === 'injuries.current' ? 'Current reported injuries · '.$at->setTimezone($config['timezone'])->toDateTimeString() : $window['label'],
            'season_id' => $season, 'timezone' => $config['timezone'], 'generated_at' => $at->toIso8601String(),
            'rows' => $rows->take(10)->values()->all(), 'note' => (str_starts_with($config['report_key'], 'injuries.') ? 'Stored availability evidence' : 'Completed regular-season games · stored DIQ facts')
                .($this->unavailable > 0 ? ' · '.$this->unavailable.' entities excluded: required facts unavailable.' : '')];
    }

    /** @return array<string,mixed> Inclusive calendar boundaries; recent-game windows are per entity. */
    public function window(array $config, CarbonImmutable $day, string $season): array
    {
        $key = $config['time_window'];
        $from = CarbonImmutable::parse(substr($season, 0, 4).'-07-01', $day->timezone);
        $to = $day;
        $count = match ($key) { 'last_5_games' => 5, 'last_10_games' => 10, 'last_20_games' => 20, default => null };
        if ($key === 'last_night') {
            $from = $to = $day->subDay();
        } elseif ($key === 'month') {
            $from = $day->startOfMonth();
        } elseif ($key === 'week') {
            $from = $day->startOfWeek(1);
        } elseif (in_array($key, ['rolling_days', 'rolling_7_days'], true)) {
            $from = $day->subDays(($key === 'rolling_7_days' ? 7 : (int) $config['rolling_days']) - 1);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'games' => $count,
            'label' => (CommunityNotificationCatalog::WINDOWS[$key] ?? $key).($key === 'rolling_days' ? ' ('.$config['rolling_days'].')' : '')
                .' · '.$from->toDateString().' → '.$to->toDateString()];
    }

    /** Read only official participants, retaining per-player/per-team recent-game denominators. */
    private function players(array $config, array $window, string $season): Collection
    {
        $query = DB::table('nhl_boxscores as b')->join('nhl_games as g', 'g.nhl_game_id', '=', 'b.nhl_game_id')
            ->leftJoin('players as p', 'p.nhl_id', '=', 'b.nhl_player_id')
            ->leftJoin('nhl_teams as t', 't.nhl_id', '=', 'b.nhl_team_id')
            ->leftJoin('nhl_game_summaries as s', fn ($join) => $join->on('s.nhl_game_id', '=', 'b.nhl_game_id')->on('s.nhl_player_id', '=', 'b.nhl_player_id'))
            ->where('g.season_id', $season)->where('g.game_type', 2)->whereIn('g.game_state', ['OFF', 'FINAL'])
            ->whereBetween('g.game_date', [$window['from'], $window['to']])->where('b.toi_seconds', '>', 0)
            ->orderByDesc('g.game_date')->orderByDesc('g.nhl_game_id');
        $key = $config['report_key'];
        if (str_starts_with($key, 'goalies.')) {
            $query->where('b.position', 'G');
        } elseif ($key !== 'top_performers') {
            $query->where('b.position', '<>', 'G');
        }
        $rows = $query->get(['b.nhl_game_id', 'b.nhl_player_id', 'b.nhl_team_id', 'b.player_name', 'b.position', 'b.toi_seconds',
            'b.goals', 'b.assists', 'b.points', 'b.sog', 'b.hits', 'b.blocks', 'b.power_play_goals', 'b.power_play_assists',
            'b.short_handed_goals', 'b.saves', 'b.shots_against', 'b.goals_against', 'p.full_name', 'p.head_shot_url', 't.abbrev',
            'g.game_date', 's.id as summary_id', 's.sat', 's.so', 's.goalie_decision']);
        $this->requireFactsForCompletedGames($rows, $window, $season);
        $rows = $this->filterPlayers($rows, $config);
        if ($key === 'top_performers' && $config['time_window'] === 'last_night') {
            $games = \App\Models\NhlGame::whereIn('nhl_game_id', $rows->pluck('nhl_game_id')->unique())->get();
            return collect($this->dashboard->rankReportPerformers($rows, $games))->map(fn (array $row): array => [
                'id' => (string) $row['nhl_player_id'], 'name' => $row['name'], 'value' => null,
                'detail' => $row['goalie'] ? $row['saves'].' saves · '.number_format(100 * (float) $row['save_percentage'], 1).'% SV'
                    : $row['goals'].' G · '.$row['assists'].' A · '.$row['points'].' PTS',
            ]);
        }
        $identity = $config['entity'] === 'team' ? 'nhl_team_id' : 'nhl_player_id';
        $groups = $rows->groupBy($identity)->map(function (Collection $group) use ($window): Collection {
            $games = $group->pluck('nhl_game_id')->unique()->take($window['games'] ?? PHP_INT_MAX);
            return $group->whereIn('nhl_game_id', $games)->values();
        });
        $ids = $groups->flatten(1)->pluck('nhl_game_id')->unique()->values()->all();
        $ice = in_array($key, ['advanced.corsi', 'advanced.cf_pct'], true) && $config['entity'] === 'player'
            ? DB::table('nhl_player_game_strength_summaries')->whereIn('nhl_game_id', $ids)->where('strength', 'EV')->get()->keyBy(fn ($row) => $row->nhl_player_id.':'.$row->nhl_game_id) : collect();
        $expected = $config['entity'] === 'player' && in_array($key, ['advanced.xgf', 'goalies.gsax', 'top_performers'], true)
            ? $this->stats->reportExpectations($season, $ids, $window['to'], $key !== 'advanced.xgf') : collect();
        [$teamFor, $teamAgainst] = $config['entity'] === 'team' && str_starts_with($key, 'advanced.')
            ? $this->stats->teamExpectationsForGames($season, $ids, $window['to'], 2, true) : [collect(), collect()];
        $penalties = $key === 'leaders.penalties' ? DB::table('play_by_plays')->whereIn('nhl_game_id', $ids)->whereNull('withdrawn_at')->where('type_desc_key', 'penalty')
            ->get(['nhl_game_id', 'committed_by_player_id'])->countBy(fn ($row) => $row->committed_by_player_id.':'.$row->nhl_game_id) : collect();
        $pbpGames = $key === 'leaders.penalties' ? DB::table('play_by_plays')->whereIn('nhl_game_id', $ids)->whereNull('withdrawn_at')->distinct()->pluck('nhl_game_id')->flip() : collect();
        $durations = $config['entity'] === 'team' && ($config['aggregation'] === 'per_60' || $key === 'advanced.toi') ? $this->durations($ids) : collect();
        $unavailable = 0;
        $ranked = $groups->map(function (Collection $group, $id) use ($config, $key, $ice, $expected, $teamFor, $teamAgainst, $penalties, $pbpGames, $durations, &$unavailable): ?array {
            $first = $group->first();
            $goalie = $first->position === 'G';
            $gp = $group->pluck('nhl_game_id')->unique()->count();
            $toi = $group->sum('toi_seconds');
            if ($config['entity'] === 'team' && ($config['aggregation'] === 'per_60' || $key === 'advanced.toi')) {
                $seconds = $group->pluck('nhl_game_id')->unique()->map(fn ($game) => $durations->get($game));
                $toi = $seconds->contains(null) ? 0 : $seconds->sum();
            }
            $metric = substr($key, strpos($key, '.') + 1);
            $value = match ($metric) {
                'goals' => $group->sum('goals'), 'assists' => $group->sum('assists'), 'points' => $group->sum('points'),
                'sog' => $group->sum('sog'), 'sat' => $group->contains(fn ($row) => $row->sat === null) ? null : $group->sum('sat'),
                'ppp' => $group->sum('power_play_goals') + $group->sum('power_play_assists'), 'ppg' => $group->sum('power_play_goals'),
                'pkg' => $group->sum('short_handed_goals'), 'hits' => $group->sum('hits'), 'blocks' => $group->sum('blocks'),
                'penalties' => $group->contains(fn ($row) => ! $pbpGames->has($row->nhl_game_id)) ? null : $group->sum(fn ($row) => $penalties->get($row->nhl_player_id.':'.$row->nhl_game_id, 0)),
                'toi' => $toi, 'points_per_game' => $group->sum('points') / max(1, $gp),
                'gaa' => $toi > 0 ? $group->sum('goals_against') * 3600 / $toi : null,
                'sv_pct' => $group->sum('shots_against') > 0 ? 100 * $group->sum('saves') / $group->sum('shots_against') : null,
                'wins' => $group->contains(fn ($row) => $row->summary_id === null) ? null : $group->whereIn('goalie_decision', ['W', 'OTW', 'SOW'])->count(),
                'shutouts' => $group->contains(fn ($row) => $row->so === null) ? null : $group->sum('so'),
                default => null,
            };
            if (in_array($metric, ['corsi', 'cf_pct', 'xgf', 'gsax'], true) || $key === 'top_performers') {
                $source = $config['entity'] === 'team' ? $group->unique('nhl_game_id') : $group;
                $parts = $source->map(function ($row) use ($config, $metric, $key, $ice, $expected, $teamFor, $teamAgainst) {
                    $pair = $row->nhl_player_id.':'.$row->nhl_game_id;
                    if ($config['entity'] === 'team') {
                        $for = $teamFor->get($row->nhl_game_id.':'.$row->nhl_team_id);
                        $against = $teamAgainst->get($row->nhl_game_id.':'.$row->nhl_team_id);
                        return $metric === 'xgf' ? ($for && (int) $for->attempts === (int) $for->scored ? $for->xg : null)
                            : ($for && $against ? [(float) $for->ev_sat, (float) $against->ev_sat] : null);
                    }
                    if ($metric === 'xgf') {
                        return $expected->get($pair)?->xgf;
                    }
                    if ($metric === 'gsax' || ($key === 'top_performers' && $row->position === 'G')) {
                        $faced = $expected->get($pair);
                        return $faced && $faced->xga !== null && (int) $faced->shots_on_goal === (int) $row->shots_against
                            && (int) $faced->goals_against === (int) $row->goals_against ? (float) $faced->xga - $row->goals_against : null;
                    }
                    $strength = $ice->get($pair);
                    return $strength ? [(float) $strength->satf, (float) $strength->sata] : null;
                });
                if ($key === 'top_performers' && ! $goalie) {
                    $value = max($group->sum('points') / 3, $group->sum('goals') / 2);
                } elseif ($parts->contains(null)) {
                    $value = null;
                } elseif (in_array($metric, ['corsi', 'cf_pct'], true)) {
                    $cf = $parts->sum(fn ($part) => $part[0]);
                    $ca = $parts->sum(fn ($part) => $part[1]);
                    $value = $metric === 'corsi' ? $cf - $ca : ($cf + $ca > 0 ? 100 * $cf / ($cf + $ca) : null);
                } else {
                    $value = $parts->sum();
                }
            }
            if ($value === null || ($config['aggregation'] === 'per_60' && $toi <= 0)) {
                $unavailable++;
                return null;
            }
            if (! in_array($metric, ['gaa', 'sv_pct', 'cf_pct', 'points_per_game'], true) && $key !== 'top_performers') {
                $value = match ($config['aggregation']) { 'averages' => $value / max(1, $gp), 'per_60' => $value * 3600 / $toi, default => $value };
            }
            $name = $config['entity'] === 'team' ? ($first->abbrev ?: 'Team '.$id) : ($first->full_name ?: $first->player_name);
            $detail = $key === 'top_performers' ? ($goalie ? $group->sum('saves').' saves · '.round((float) $value, 2).' GSAx' : $group->sum('goals').' G · '.$group->sum('assists').' A · '.$group->sum('points').' PTS') : $this->format((float) $value, $metric, $config['aggregation']);
            return ['id' => (string) $id, 'name' => $name, 'value' => round((float) $value, 3), 'detail' => $detail, 'games' => $gp];
        })->filter();
        if ($ranked->isEmpty() && $unavailable > 0) {
            throw new RuntimeException('The stored facts needed by this report are incomplete. Repair the relevant game facts first.');
        }
        $this->unavailable = $unavailable;
        return $ranked->sortBy([['value', $key === 'goalies.gaa' ? 'asc' : 'desc'], ['name', 'asc']])->values();
    }

    /** Apply the same rookie eligibility used by public Leaders; never infer rookie status from age alone. */
    private function filterPlayers(Collection $rows, array $config): Collection
    {
        if ($config['entity'] !== 'player') {
            return $rows;
        }
        $position = $config['position'];
        if ($position !== 'all') {
            $rows = $rows->filter(fn ($row) => match ($position) {
                'G' => $row->position === 'G', 'D' => $row->position === 'D', 'skater' => $row->position !== 'G',
                'F' => in_array($row->position, ['F', 'C', 'L', 'R', 'LW', 'RW'], true),
                'winger' => in_array($row->position, ['L', 'R', 'LW', 'RW'], true), default => $row->position === $position,
            });
        }
        if ($config['rookie_status'] !== 'all') {
            $ids = $this->rookies->eligibleNhlPlayerIds($rows->pluck('nhl_player_id')->filter()->unique()->all(), for_drafting: false);
            $rows = $rows->filter(fn ($row) => in_array((int) $row->nhl_player_id, $ids, true) === ($config['rookie_status'] === 'rookie'));
        }
        return $rows->values();
    }

    /** Aggregate persisted forward-line facts without counting a player as a separate line. */
    private function lines(array $config, array $window, string $season): Collection
    {
        $rows = DB::table('nhl_unit_game_summaries as s')->join('nhl_games as g', 'g.nhl_game_id', '=', 's.nhl_game_id')
            ->join('nhl_units as u', 'u.id', '=', 's.unit_id')->where('u.unit_type', 'F')->where('g.season_id', $season)
            ->where('g.game_type', 2)->whereIn('g.game_state', ['OFF', 'FINAL'])->whereBetween('g.game_date', [$window['from'], $window['to']])
            ->where('s.toi', '>', 0)->orderByDesc('g.game_date')->orderByDesc('g.nhl_game_id')->get(['s.*']);
        $this->requireFactsForCompletedGames($rows, $window, $season);
        $members = DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')->whereIn('up.unit_id', $rows->pluck('unit_id')->unique())
            ->orderBy('p.id')->get(['up.unit_id', 'p.full_name'])->groupBy('unit_id');
        $ranked = $rows->groupBy('unit_id')->map(function (Collection $group, $id) use ($config, $window, $members): ?array {
            $group = $group->take($window['games'] ?? PHP_INT_MAX);
            $toi = $group->sum('toi');
            $cf = $group->sum('satf');
            $ca = $group->sum('sata');
            $metric = substr($config['report_key'], 6);
            $value = match ($metric) { 'goals' => $group->sum('gf'), 'corsi' => $cf - $ca, 'corsi_pct' => $cf + $ca > 0 ? 100 * $cf / ($cf + $ca) : null, 'shifts' => $group->sum('shifts'), 'toi' => $toi, default => null };
            if ($value === null || $toi <= 0 || $members->get($id, collect())->count() !== 3) {
                $this->unavailable++;
                return null;
            }
            if ($metric !== 'corsi_pct') {
                $value = match ($config['aggregation']) { 'averages' => $value / $group->count(), 'per_60' => $value * 3600 / $toi, default => $value };
            }
            return ['id' => (string) $id, 'name' => $group->first()->team_abbrev.' · '.$members[$id]->pluck('full_name')->join(' / '), 'value' => round($value, 3), 'detail' => $this->format($value, $metric, $config['aggregation']), 'games' => $group->count()];
        })->filter()->sortBy([['value', 'desc'], ['name', 'asc']])->values();
        if ($ranked->isEmpty() && $this->unavailable > 0) {
            throw new RuntimeException('The stored facts needed by this report are incomplete. Repair the relevant game facts first.');
        }

        return $ranked;
    }

    /** An unimported completed slate is unavailable data, not a factual empty leaderboard. */
    private function requireFactsForCompletedGames(Collection $rows, array $window, string $season): void
    {
        if ($rows->isEmpty() && DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->whereBetween('game_date', [$window['from'], $window['to']])->exists()) {
            throw new RuntimeException('The stored facts needed by this report are incomplete. Repair the relevant game facts first.');
        }
    }

    /** Current injury inventory or explicitly observed available-after-injury evidence, never inferred removal. */
    private function injuries(array $config, array $window, CarbonImmutable $at, string $season): Collection
    {
        $returned = $config['report_key'] === 'injuries.returned';
        $table = $returned ? 'nhl_player_injury_observations' : 'nhl_player_injuries';
        $query = DB::table($table.' as i')->leftJoin('players as p', 'p.id', '=', 'i.player_id')->whereNotNull('i.nhl_player_id');
        if ($returned) {
            $from = CarbonImmutable::parse($window['from'], $config['timezone'])->utc();
            $until = CarbonImmutable::parse($window['to'], $config['timezone'])->endOfDay()->utc()->min($at);
            $query->where('i.availability', 'available')->whereBetween('i.fetched_at', [$from, $until])
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('nhl_player_injury_observations as old')
                    ->whereColumn('old.player_id', 'i.player_id')->whereColumn('old.provider', 'i.provider')
                    ->whereColumn('old.fetched_at', '<', 'i.fetched_at')->whereIn('old.availability', ['out', 'questionable'])
                    ->whereNotExists(fn ($newer) => $newer->selectRaw('1')->from('nhl_player_injury_observations as middle')
                        ->whereColumn('middle.player_id', 'i.player_id')->whereColumn('middle.provider', 'i.provider')
                        ->whereColumn('middle.fetched_at', '>', 'old.fetched_at')->whereColumn('middle.fetched_at', '<', 'i.fetched_at')))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('nhl_player_injuries as current')->whereColumn('current.player_id', 'i.player_id')->whereIn('current.availability', ['out', 'questionable']));
        } else {
            $query->whereIn('i.availability', ['out', 'questionable', 'unknown']);
        }
        $rows = $this->filterPlayers($query->get(['i.*', 'p.full_name']), $config);
        if ($returned && $window['games'] !== null && $rows->isNotEmpty()) {
            $cutoffs = DB::table('nhl_boxscores as b')->join('nhl_games as g', 'g.nhl_game_id', '=', 'b.nhl_game_id')
                ->whereIn('b.nhl_player_id', $rows->pluck('nhl_player_id')->unique())->where('b.toi_seconds', '>', 0)
                ->where('g.season_id', $season)->where('g.game_type', 2)->whereIn('g.game_state', ['OFF', 'FINAL'])
                ->whereDate('g.game_date', '<=', $window['to'])->orderByDesc('g.game_date')->orderByDesc('g.nhl_game_id')
                ->get(['b.nhl_player_id', 'g.game_date'])->groupBy('nhl_player_id')
                ->map(fn ($games) => $games->take($window['games'])->last()->game_date);
            $rows = $rows->filter(fn ($row) => $cutoffs->has($row->nhl_player_id)
                && CarbonImmutable::parse($row->fetched_at, 'UTC')->greaterThanOrEqualTo(CarbonImmutable::parse($cutoffs[$row->nhl_player_id], $config['timezone'])->utc()));
        }
        if ($returned) {
            $rows = $rows->sortByDesc('fetched_at');
        }
        return $rows->unique('nhl_player_id')->sortBy('player_name')->map(fn ($row) => ['name' => ($row->full_name ?: $row->player_name).' · '.$row->team_abbrev, 'value' => null,
            'detail' => $returned ? 'Reported available · '.$row->status_text : $row->availability.' · '.$row->status_text])->values();
    }

    /** Use the same completed-game duration convention as the public team statistics. */
    private function durations(array $ids): Collection
    {
        $ends = DB::table('play_by_plays')->whereIn('nhl_game_id', $ids)->whereNull('withdrawn_at')->where('period_type', 'OT')->whereIn('type_desc_key', ['goal', 'game-end', 'period-end'])
            ->groupBy('nhl_game_id')->selectRaw('nhl_game_id, MAX(seconds_in_game) AS elapsed')->get()->keyBy('nhl_game_id');
        return DB::table('nhl_games')->whereIn('nhl_game_id', $ids)->get()->mapWithKeys(function ($game) use ($ends): array {
            $outcome = is_string($game->game_outcome) ? json_decode($game->game_outcome, true) : (array) $game->game_outcome;
            $last = $outcome['lastPeriodType'] ?? $game->period_type;
            $regulation = (int) ($game->max_regulation_periods ?: 3) * 1200;
            $seconds = match ($last) { 'REG' => $regulation, 'SO' => $regulation + 300, 'OT' => $ends->get($game->nhl_game_id)?->elapsed, default => null };
            return [$game->nhl_game_id => $seconds !== null && $seconds >= $regulation && $seconds <= $regulation + 300 ? $seconds : null];
        });
    }

    /** Native ratios are calculated from pooled exposure; percentage displays use percentage points. */
    private function format(float $value, string $metric, string $aggregation): string
    {
        if (in_array($metric, ['sv_pct', 'cf_pct', 'corsi_pct'], true)) {
            return number_format($value, 2).'%';
        }
        if ($metric === 'toi') {
            return number_format($value / 60, 2).' min'.($aggregation === 'averages' ? '/GP' : '');
        }
        return number_format($value, in_array($metric, ['gaa', 'gsax', 'xgf', 'points_per_game'], true) || $aggregation !== 'totals' ? 2 : 0)
            .match ($aggregation) { 'averages' => in_array($metric, ['gaa', 'sv_pct', 'points_per_game'], true) ? '' : '/GP', 'per_60' => '/60', default => '' };
    }
}
