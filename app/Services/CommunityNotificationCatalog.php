<?php

declare(strict_types=1);

namespace App\Services;

/** Shared form/validation vocabulary; no report queries, calculations or delivery execution. */
final class CommunityNotificationCatalog
{
    public const WINDOWS = [
        'last_night' => 'Last night only', 'season' => 'Current season', 'month' => 'This month',
        'rolling_days' => 'Rolling past days', 'week' => 'This week (Mon–Sun)',
        'rolling_7_days' => 'Rolling past 7 days', 'last_5_games' => 'Past 5 games',
        'last_10_games' => 'Past 10 games', 'last_20_games' => 'Past 20 games',
    ];

    public const AGGREGATIONS = ['totals' => 'Totals', 'averages' => 'Averages', 'per_60' => 'Totals / 60'];

    public const ENTITIES = ['player' => 'Players', 'team' => 'Teams', 'line' => 'Lines'];

    public const POSITIONS = [
        'all' => 'All positions', 'F' => 'Forwards', 'D' => 'Defensemen', 'G' => 'Goalies',
        'skater' => 'Skaters', 'winger' => 'Wingers', 'C' => 'Centers',
    ];

    public const ROOKIES = ['all' => 'All players', 'rookie' => 'Rookies only', 'non_rookie' => 'Non-rookies only'];

    /** @return array<string,array<string,mixed>> Stable report definitions, not computed report output. */
    public static function reports(): array
    {
        $reports = [];
        $add = static function (string $key, string $label, string $group, array $entities, array $positions, array $aggregations, bool $rookies = false) use (&$reports): void {
            $reports[$key] = compact('key', 'label', 'group', 'entities', 'positions', 'aggregations', 'rookies');
        };
        $skaters = ['all', 'F', 'D', 'skater', 'winger', 'C'];
        $allPositions = array_keys(self::POSITIONS);
        $allAggregations = array_keys(self::AGGREGATIONS);
        $add('top_performers', 'Top Performers', 'Top Performers', ['player'], $allPositions, ['totals']);
        foreach ([
            'goals' => 'Top Goals', 'assists' => 'Top Assists', 'sog' => 'Top SOG', 'sat' => 'Top SAT',
            'ppp' => 'Top PPP', 'ppg' => 'Top PPG', 'pkg' => 'Top PKG', 'hits' => 'Top Hits',
            'blocks' => 'Top Blocks', 'penalties' => 'Top Penalties',
        ] as $key => $label) {
            $add('leaders.'.$key, $label, 'Scoring & activity leaders', ['player', 'team'], $skaters, $allAggregations);
        }
        foreach (['goals' => 'Goals', 'corsi' => 'Corsi', 'corsi_pct' => 'Corsi %', 'shifts' => 'Shifts', 'toi' => 'TOI'] as $key => $label) {
            $add('lines.'.$key, 'Top Lines · '.$label, 'Lines', ['line'], ['all'], $key === 'corsi_pct' ? ['averages'] : $allAggregations);
        }
        foreach (['current' => 'Current Injuries', 'returned' => 'Returns from Injury'] as $key => $label) {
            $add('injuries.'.$key, $label, 'Injuries', ['player'], $allPositions, ['totals']);
        }
        foreach (['gaa' => 'GAA', 'sv_pct' => 'SV%', 'shutouts' => 'Shutouts', 'wins' => 'Wins', 'gsax' => 'Saves Above Expected'] as $key => $label) {
            $add('goalies.'.$key, 'Top Goalies · '.$label, 'Goalies', ['player'], ['G'], in_array($key, ['gaa', 'sv_pct'], true) ? ['averages'] : $allAggregations);
        }
        foreach (['goals' => 'Goals', 'assists' => 'Assists', 'points' => 'Points', 'sog' => 'SOG', 'sat' => 'SAT'] as $key => $label) {
            $add('rookies.'.$key, 'Rookie Leaders · '.$label, 'Rookies', ['player'], $skaters, $allAggregations, true);
        }
        foreach (['points_per_game' => 'PTS/GP', 'xgf' => 'xGF', 'corsi' => 'Corsi', 'cf_pct' => 'CF%', 'toi' => 'TOI'] as $key => $label) {
            $add('advanced.'.$key, 'Advanced Leaders · '.$label, 'Advanced', $key === 'points_per_game' ? ['player'] : ['player', 'team'], $skaters, in_array($key, ['points_per_game', 'cf_pct'], true) ? ['averages'] : $allAggregations);
        }

        return $reports;
    }

    /** @return array<string,mixed> Explicit common options shared with Vue. */
    public static function payload(): array
    {
        return [
            'reports' => array_values(self::reports()), 'windows' => self::WINDOWS,
            'aggregations' => self::AGGREGATIONS, 'entities' => self::ENTITIES,
            'positions' => self::POSITIONS, 'rookies' => self::ROOKIES,
            'default_timezone' => 'America/Toronto',
        ];
    }
}
