<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Reconcile imported official career totals, then combine closed seasons with verified cutoff-bounded appearances. */
final class NhlPlayerCareerMilestones
{
    public const VERSION = 'career_milestones_v1';
    public const SKATERS = ['gp', 'g', 'a', 'pts', 'sog', 'ppp', 'h', 'b'];
    public const GOALIES = ['gp', 'wins', 'so', 'sv'];

    /** Read the existing canonical NHL landing identity; never fetch providers or infer seasons from the local schedule. */
    public function evidence(int $playerId, string $season, bool $goalie): array
    {
        $row = DB::table('player_external_identities as i')->join('players as p', 'p.id', '=', 'i.player_id')
            ->where('p.nhl_id', $playerId)->where('i.provider', 'nhl')->where('i.provider_player_id', (string) $playerId)
            ->first(['i.id', 'i.last_seen_at', 'i.raw_payload->playerId as source_player_id',
                'i.raw_payload->careerTotals->regularSeason as career', 'i.raw_payload->seasonTotals as seasons']);
        try {
            $career = json_decode($row?->career ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $seasons = json_decode($row?->seasons ?? '[]', true, flags: JSON_THROW_ON_ERROR);
            $result = $this->reconcile(is_array($career) ? $career : [], is_array($seasons) ? $seasons : [], $season, $goalie);
        } catch (\JsonException $error) {
            $result = $this->unavailable($goalie, 'career_payload_unreadable');
        }
        if ($row === null || (int) $row->source_player_id !== $playerId || $row->last_seen_at === null) {
            $result = $this->unavailable($goalie, 'career_identity_unverified');
        }
        $result += ['source' => 'nhl_player_landing', 'source_identity_id' => $row === null ? null : (int) $row->id,
            'source_observed_at' => $row?->last_seen_at === null ? null : \Carbon\CarbonImmutable::parse($row->last_seen_at, 'UTC')->toIso8601String()];
        // A repeat import of unchanged totals does not invalidate completed work merely because last_seen changed.
        $result['identity'] = hash('sha256', json_encode([self::VERSION, $playerId, $season, $goalie,
            $result['source_identity_id'], $result['history_season_ids'], $result['metrics']], JSON_THROW_ON_ERROR));
        return $result;
    }

    /** Require whole-career GP and per-statistic agreement; ambiguous aggregate/split populations remain unavailable. */
    public function reconcile(array $career, array $seasons, string $targetSeason, bool $goalie): array
    {
        $rows = array_values(array_filter($seasons, fn ($r): bool => is_array($r) && ($r['leagueAbbrev'] ?? '') === 'NHL' && ($r['gameTypeId'] ?? null) === 2));
        if (count($seasons) > 500 || $rows === [] || ! $this->integer($career['gamesPlayed'] ?? null)) {
            return $this->unavailable($goalie, 'career_population_unverified');
        }
        $identities = [];
        $unique = [];
        foreach ($rows as $r) {
            $season = (string) ($r['season'] ?? '');
            if (! preg_match('/^\d{8}$/', $season) || (int) substr($season, 4) !== (int) substr($season, 0, 4) + 1
                || $season > $targetSeason || ! $this->integer($r['gamesPlayed'] ?? null)) {
                return $this->unavailable($goalie, 'career_population_unverified');
            }
            $identity = json_encode([$season, $r['sequence'] ?? null, $r['teamName']['default'] ?? null]);
            if (isset($identities[$identity]) && $identities[$identity] !== $r) {
                return $this->unavailable($goalie, 'career_split_identity_conflict');
            }
            $identities[$identity] = $r;
            $unique[$identity] = $r;
        }
        $rows = array_values($unique);
        if (array_sum(array_column($rows, 'gamesPlayed')) !== $career['gamesPlayed']) {
            return $this->unavailable($goalie, 'career_games_do_not_reconcile');
        }
        $historical = array_values(array_filter($rows, fn ($r): bool => (string) $r['season'] < $targetSeason));
        $current = array_values(array_filter($rows, fn ($r): bool => (string) $r['season'] === $targetSeason));
        $out = ['version' => self::VERSION, 'history_season_ids' => array_values(array_unique(array_map(fn ($r): string => (string) $r['season'], $historical))), 'metrics' => []];
        sort($out['history_season_ids']);
        foreach ($goalie ? self::GOALIES : self::SKATERS as $metric) {
            $source = $this->value($career, $metric);
            $values = array_map(fn ($r): ?int => $this->value($r, $metric), $rows);
            $reason = in_array($metric, ['h', 'b'], true) ? 'career_statistic_not_in_source'
                : ($source === null || in_array(null, $values, true) ? 'career_statistic_missing'
                    : (array_sum($values) !== $source ? 'career_statistic_does_not_reconcile' : null));
            if (in_array($metric, ['g', 'a', 'pts'], true) && ($reason === null)) {
                foreach ([$career, ...$rows] as $r) {
                    if (! $this->integer($r['goals'] ?? null) || ! $this->integer($r['assists'] ?? null)
                        || ! $this->integer($r['points'] ?? null) || $r['goals'] + $r['assists'] !== $r['points']) {
                        $reason = 'career_scoring_identity_conflict';
                    }
                }
            }
            $out['metrics'][$metric] = ['confirmed' => $reason === null, 'prior_seasons_total' => $reason === null ? array_sum(array_map(fn ($r): int => $this->value($r, $metric), $historical)) : null,
                'source_career_total' => $source, 'source_current_season_total' => $reason === null ? array_sum(array_map(fn ($r): int => $this->value($r, $metric), $current)) : null,
                'reason' => $reason];
        }
        return $out;
    }

    /** Preserve missing and unsupported source statistics as null, independently per metric. */
    private function unavailable(bool $goalie, string $reason): array
    {
        return ['version' => self::VERSION, 'history_season_ids' => [], 'metrics' => array_fill_keys(
            $goalie ? self::GOALIES : self::SKATERS,
            ['confirmed' => false, 'prior_seasons_total' => null, 'source_career_total' => null, 'source_current_season_total' => null, 'reason' => $reason]
        )];
    }

    /** Official shots faced minus goals allowed is saves; never infer wins or shutouts from other totals. */
    private function value(array $row, string $metric): ?int
    {
        if ($metric === 'sv') {
            return $this->integer($row['shotsAgainst'] ?? null) && $this->integer($row['goalsAgainst'] ?? null) && $row['shotsAgainst'] >= $row['goalsAgainst']
                ? $row['shotsAgainst'] - $row['goalsAgainst'] : null;
        }
        $field = ['gp' => 'gamesPlayed', 'g' => 'goals', 'a' => 'assists', 'pts' => 'points', 'sog' => 'shots',
            'ppp' => 'powerPlayPoints', 'wins' => 'wins', 'so' => 'shutouts'][$metric] ?? null;
        return $field !== null && $this->integer($row[$field] ?? null) ? $row[$field] : null;
    }

    /** Provider JSON counts must be nonnegative integral values, not rounded rates or fabricated defaults. */
    private function integer(mixed $value): bool
    {
        return is_int($value) && $value >= 0;
    }

    /** The target-season aggregate above is audit evidence only; cutoff-bounded verified games supply the current count. */
    public function combine(array $evidence, array $current, int $player, string $season, bool $goalie, string $cutoff): array
    {
        $metrics = $items = [];
        foreach ($evidence['metrics'] as $metric => $source) {
            $now = $current['metrics'][$metric] ?? [];
            $population = $current['metrics']['gp'] ?? [];
            $snapshotGp = $evidence['metrics']['gp']['source_current_season_total'] ?? null;
            $conflict = ($population['confirmed'] ?? false) && $snapshotGp !== null
                && ($population['total'] < $snapshotGp || ($population['total'] === $snapshotGp && ($now['confirmed'] ?? false)
                    && $source['confirmed'] && $now['total'] !== $source['source_current_season_total']));
            $confirmed = $source['confirmed'] && ($now['confirmed'] ?? false) === true && ($population['confirmed'] ?? false) === true && ! $conflict;
            $total = $confirmed ? $source['prior_seasons_total'] + $now['total'] : null;
            $previous = $confirmed ? $source['prior_seasons_total'] + $now['previous_total'] : null;
            $metrics[$metric] = [...$source, 'confirmed' => $confirmed, 'total' => $total, 'previous_total' => $previous,
                'season_total' => $confirmed ? $now['total'] : null, 'latest_game_id' => $confirmed ? $now['latest_game_id'] : null,
                'reason' => ! $source['confirmed'] ? $source['reason'] : ($conflict ? 'career_current_season_conflict' : (! $confirmed ? 'career_current_season_unverified' : null))];
            if (! $confirmed) {
                continue;
            }
            [$step, $distance] = $goalie ? match ($metric) {
                'gp' => [50, 1], 'wins' => [10, 1], 'so' => [5, 1], 'sv' => [1000, 50]
            }
            : [100, $metric === 'gp' ? 1 : 3];
            foreach (app(NhlPlayerPregameMilestones::class)->targets($previous, $total, $step, $distance) as $target) {
                $items[] = ['milestone_id' => implode(':', ['nhl', $player, 2, 'career', $metric, 'career_total', 'round', '', $target]),
                    'metric' => $metric, 'scope' => 'career_total', 'reference_season_ids' => $evidence['history_season_ids'], 'action' => null,
                    'target' => $target, 'current_total' => $total, 'previous_total' => $previous, 'distance' => max(0, $target - $total),
                    'status' => $total < $target ? 'approaching' : ($total === $target ? 'reached' : 'passed'),
                    'trigger_game_id' => $previous < $target && $total >= $target ? $now['latest_game_id'] : null];
            }
        }
        return ['version' => self::VERSION, 'history_scope' => 'official_regular_season_career', 'counting_method' => 'closed_seasons_plus_verified_target_season', 'target_season_id' => $season, 'cutoff_at' => $cutoff, 'source' => $evidence['source'],
            'source_identity_id' => $evidence['source_identity_id'], 'source_observed_at' => $evidence['source_observed_at'],
            'history_season_ids' => $evidence['history_season_ids'], 'supported_metrics' => $goalie ? self::GOALIES : array_values(array_diff(self::SKATERS, ['h', 'b'])),
            'complete' => collect($metrics)->except(['h', 'b'])->every(fn ($m): bool => $m['confirmed']), 'metrics' => $metrics, 'milestones' => $items];
    }
}
