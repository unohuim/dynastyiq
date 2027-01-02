<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\NhlGame;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/** Curate saved game facts in the public-page worker, independently of forecast contributors. */
final class NhlPublicGamePlayerContext
{
    public const VERSION = 'public_player_context_v2';

    /** Read prepared sources only; lineup selection is the existing authoritative, validated reader. */
    public function prepare(NhlGame $game): array
    {
        $out = ['version' => self::VERSION, 'prepared_at' => now('UTC')->toIso8601String(),
            'lineups' => [], 'windows' => [], 'milestones' => [], 'milestone_status' => 'not_prepared', 'career_status' => 'not_prepared'];
        if (! app(NhlResearchFacts::class)->available() || ! app(NhlPlayerPregameTrends::class)->available()) {
            return $out;
        }
        $lineups = app(NhlAnticipatedLineupPayload::class)->build($game->game_date, (int) $game->nhl_game_id, true)['anticipated_lineups'];
        $players = [];
        foreach ($lineups as $lineup) {
            $side = (int) ($lineup['team_id'] ?? 0) === (int) $game->away_team_id ? 'away' : 'home';
            if ((int) ($lineup['team_id'] ?? 0) !== (int) $game->{$side.'_team_id'}
                || (int) ($lineup['nhl_game_id'] ?? 0) !== (int) $game->nhl_game_id) {
                continue;
            }
            $out['lineups'][$side] = Arr::only($lineup, ['team_id', 'team_abbrev', 'last_observed_at', 'prediction_revision_id']);
            $out['lineups'][$side]['player_ids'] = [];
            foreach ($lineup['players'] ?? [] as $player) {
                $id = (int) ($player['nhl_player_id'] ?? 0);
                if ($id <= 0 || ! in_array($player['lineup_role'] ?? '', ['forward', 'defense', 'goalie'], true)) {
                    continue;
                }
                $players[$id] = ['id' => $id, 'name' => $player['player_name'], 'side' => $side,
                    'team_id' => (int) $lineup['team_id'], 'team' => $lineup['team_abbrev'], 'goalie' => $player['lineup_role'] === 'goalie'];
                $out['lineups'][$side]['player_ids'][] = $id;
            }
        }
        if (count($players) > 44) {
            throw new \DomainException('Public game player context exceeds two bounded NHL lineups.');
        }
        $facts = app(NhlResearchFacts::class)->presentationRows(
            (int) $game->nhl_game_id,
            ['player_trends', 'pregame_stories', 'player_milestones']
        )['facts'];
        $latest = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $game->nhl_game_id)
            ->whereIn('version', NhlPlayerPregameTrends::VERSIONS)
            ->select(['id', 'version', 'source_cutoff_at', 'cohort_hash'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY version ORDER BY source_cutoff_at DESC, admitted_at DESC, id DESC) AS preference');
        $metadata = DB::table(NhlPlayerPregameTrends::TABLE.' as t')->joinSub(DB::query()->fromSub($latest, 'heads')->where('preference', 1), 'h', fn ($j) => $j
            ->on('t.version', '=', 'h.version')->on('t.source_cutoff_at', '=', 'h.source_cutoff_at')->on('t.cohort_hash', '=', 'h.cohort_hash'))
            ->where('t.nhl_game_id', $game->nhl_game_id)->whereIn('t.nhl_player_id', array_keys($players))
            ->limit(133)->get(['t.nhl_player_id', 't.team_id', 't.version', 't.status', 't.source_cutoff_at', 't.updated_at', 't.completed_at']);
        $values = $trendEvidence = $milestoneEvidence = [];
        foreach ($facts as $fact) {
            $player = $players[(int) $fact->nhl_subject_id] ?? null;
            if ($player === null || $fact->state !== 'confirmed') {
                continue;
            }
            $version = match ($fact->producer) {
                'player_trends' => NhlPlayerPregameTrends::VERSION,
                'pregame_stories' => NhlPlayerPregameTrends::STORY_VERSION,
                default => NhlPlayerPregameTrends::MILESTONE_VERSION,
            };
            $meta = $metadata->first(fn ($m): bool => (int) $m->nhl_player_id === $player['id'] && $m->version === $version);
            $data = json_decode($fact->data, true, flags: JSON_THROW_ON_ERROR);
            if ($meta === null || ! in_array($meta->status, ['complete', 'partial'], true)
                || (int) $meta->team_id !== $player['team_id'] || (int) ($data['team_id'] ?? 0) !== $player['team_id']
                || ! CarbonImmutable::parse($meta->source_cutoff_at, 'UTC')->eq(CarbonImmutable::parse($fact->data_cutoff_at, 'UTC'))
                || CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->isFuture()
                || $game->start_time_utc === null || CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->gte($game->start_time_utc)) {
                continue;
            }
            $context = ['player_id' => $player['id'], 'side' => $player['side'], 'name' => $player['name'], 'team' => $player['team'],
                'cutoff_at' => CarbonImmutable::parse($fact->data_cutoff_at, 'UTC')->toIso8601String(),
                'fact_id' => $fact->fact_id, 'revision' => (int) $fact->revision];
            if ($fact->producer === 'player_milestones') {
                $milestoneEvidence[$player['id']] = $data;
                if (($data['freshness'] ?? '') !== 'prepared' || ($data['milestones_available'] ?? true) !== true) {
                    continue;
                }
                foreach ($data['milestones'] ?? [] as $item) {
                    if ((($item['scope'] ?? '') === 'career_total' ? ($data['career']['metrics'][$item['metric']]['confirmed'] ?? false) : ($data['comparisons'][$item['metric']]['current']['confirmed'] ?? false)) === true
                        && ($item['status'] ?? '') === 'approaching' && ($item['distance'] ?? 0) > 0) {
                        $out['milestones'][] = [...$context, ...Arr::only($item, ['milestone_id', 'metric', 'scope', 'action', 'target', 'current_total', 'distance', 'reference_season_ids'])];
                    }
                }
                continue;
            }
            $baseline = $data['baseline'] ?? $data['baseline_definition'] ?? [];
            foreach ($this->catalog() as $key => $definition) {
                if ($definition['producer'] !== $fact->producer || $definition['goalie'] !== $player['goalie']
                    || $fact->fact_key !== 'player:'.$player['id'].':'.$definition['family']) {
                    continue;
                }
                $comparisons = $data['comparisons'] ?? [];
                if ($definition['field'] === 'gsax' && ($data['gsax']['confirmed'] ?? false) === true) {
                    $comparisons = $data['gsax']['comparisons'] ?? [];
                }
                foreach ($comparisons as $comparison) {
                    if (($comparison['metric'] ?? '') !== $definition['field'] || ! in_array($comparison['window'] ?? '', ['last_5', 'last_10', 'last_20'], true)) {
                        continue;
                    }
                    $value = app(NhlDashboardTrendCards::class)->comparison($comparison, $definition, $baseline);
                    $trendEvidence[$comparison['window']][$player['id']][$key] = [
                        'metric' => $key, 'label' => $definition['label'], 'reason' => $value === null ? ($comparison['unavailable_reason'] ?? 'comparison_evidence_incomplete') : null,
                    ];
                    if ($value === null) {
                        continue;
                    }
                    foreach (['sample', 'historical_sample', 'season_sample'] as $sample) {
                        $value[$sample] = is_array($value[$sample] ?? null) ? Arr::only($value[$sample], ['games', 'missing_games', 'toi_seconds', 'team_seconds']) : null;
                    }
                    $values[$comparison['window']][$definition['category']][$key][] = [...$context, ...$value,
                        'metric' => $key, 'label' => $definition['label'], 'baseline' => Arr::only(
                            $baseline,
                            ['quarter', 'historical_weight', 'season_weight', 'season_through_gp', 'historical_season_ids']
                        )];
                }
            }
        }
        foreach (['last_5', 'last_10', 'last_20'] as $window) {
            $groups = [];
            foreach (['opportunity', 'shooting', 'production', 'goalies'] as $category) {
                $groups[$category] = $this->select($values[$window][$category] ?? []);
            }
            $out['windows'][$window] = ['groups' => $groups, 'initial' => $this->initial($groups)];
        }
        $out['availability'] = ['season_milestones' => $this->milestoneAvailability($players, $milestoneEvidence, false),
            'career_milestones' => $this->milestoneAvailability($players, $milestoneEvidence, true), 'trending' => []];
        foreach (['milestone_status' => 'season_milestones', 'career_status' => 'career_milestones'] as $status => $section) {
            $coverage = $out['availability'][$section];
            $prepared = array_filter($milestoneEvidence, fn ($data): bool => ($data['freshness'] ?? '') === 'prepared'
                && ($data['milestones_available'] ?? true) === true
                && ($section !== 'career_milestones' || is_array($data['career'] ?? null)));
            $out[$status] = count($out['lineups']) === 2 && count($players) > 0 && $coverage['assessed_players'] === count($players)
                ? 'assessed' : ($prepared === [] ? 'not_prepared' : 'incomplete');
        }
        foreach (['last_5', 'last_10', 'last_20'] as $window) {
            $issues = [];
            $confirmed = $comparisons = 0;
            foreach ($players as $id => $player) {
                $evidence = $trendEvidence[$window][$id] ?? [];
                $passing = array_filter($evidence, fn ($m): bool => $m['reason'] === null);
                $confirmed += $passing !== [] ? 1 : 0;
                $comparisons += count($passing);
                $missing = array_values(array_filter($evidence, fn ($m): bool => $m['reason'] !== null));
                if ($passing === [] || $missing !== []) {
                    $issues[] = $this->playerIssue($player, $missing ?: [['metric' => null, 'reason' => 'no_confirmed_comparisons']]);
                }
            }
            $out['availability']['trending'][$window] = ['expected_players' => count($players), 'confirmed_players' => $confirmed,
                'comparison_count' => $comparisons, 'issues' => $issues];
        }
        usort($out['milestones'], fn ($a, $b): int => [$a['distance'], $a['player_id'], $a['milestone_id']] <=> [$b['distance'], $b['player_id'], $b['milestone_id']]);
        return $out;
    }

    /** Describe saved evidence per player/statistic without calculating missing counts or rejecting valid targets. */
    private function milestoneAvailability(array $players, array $evidence, bool $career): array
    {
        $issues = [];
        $assessed = 0;
        foreach ($players as $id => $player) {
            $data = $evidence[$id] ?? null;
            $metrics = $career ? ($player['goalie'] ? NhlPlayerCareerMilestones::GOALIES : array_diff(NhlPlayerCareerMilestones::SKATERS, ['h', 'b']))
                : ($player['goalie'] ? NhlPlayerPregameMilestones::GOALIES : NhlPlayerPregameMilestones::SKATERS);
            $missing = [];
            foreach ($metrics as $metric) {
                $value = $career ? ($data['career']['metrics'][$metric] ?? null) : ($data['comparisons'][$metric]['current'] ?? null);
                $reason = $data === null ? 'saved_player_assessment_missing'
                    : (($data['freshness'] ?? '') !== 'prepared' ? 'replacement_pending'
                        : (($data['milestones_available'] ?? true) !== true ? 'public_evidence_limit'
                            : ($value === null ? ($career ? 'saved_career_assessment_missing' : 'metric_assessment_missing')
                                : (($value['confirmed'] ?? false) === true ? null : ($value['reason'] ?? 'counting_evidence_incomplete')))));
                if ($reason !== null) {
                    $missing[] = ['metric' => $metric, 'reason' => $reason];
                }
            }
            if (! $career && $missing === [] && ($data['complete'] ?? false) !== true) {
                $missing[] = ['metric' => null, 'reason' => 'historical_evidence_incomplete'];
            }
            if ($missing === []) {
                $assessed++;
            } else {
                $issues[] = [...$this->playerIssue($player, $missing), 'source_issue_count' => (int) ($data['source_issue_count'] ?? 0)];
            }
        }
        return ['expected_players' => count($players), 'assessed_players' => $assessed, 'issues' => $issues];
    }

    /** Only named public player identity and bounded metric reason codes reach the saved presentation. */
    private function playerIssue(array $player, array $metrics): array
    {
        return ['player_id' => $player['id'], 'name' => $player['name'], 'team' => $player['team'], 'metrics' => $metrics];
    }

    /** Share the existing validated metric vocabulary; no new rates or trend detector. */
    private function catalog(): array
    {
        $out = app(NhlDashboardTrendCards::class)->catalog();
        foreach ($out as &$d) {
            $d['producer'] = in_array($d['family'], ['usage', 'shots'], true) ? 'player_trends' : 'pregame_stories';
            $d['goalie'] = $d['position'] === 'goalies';
            $d['category'] = match ($d['family']) {
                'usage' => 'opportunity', 'shots' => 'shooting', default => $d['family']
            };
        }
        unset($d);
        return $out;
    }

    /** Rank within each metric, then round-robin metrics; retain one observation per player/category. */
    private function select(array $metrics): array
    {
        $priority = array_flip(['trend_EV_share_pct', 'trend_PP_toi_per_game', 'trend_EV_toi_per_game', 'trend_PP_share_pct',
            'trend_EV_sog_per_60', 'trend_EV_sat_per_60', 'production_pts', 'production_g', 'production_a', 'production_ppp',
            'production_h', 'production_b', 'goalie_save_pct', 'goalie_gaa', 'goalie_gsax', 'goalie_win_pct', 'goalie_sv', 'goalie_sa', 'goalie_ga']);
        uksort($metrics, fn ($a, $b): int => ($priority[$a] ?? PHP_INT_MAX) <=> ($priority[$b] ?? PHP_INT_MAX) ?: strcmp($a, $b));
        foreach ($metrics as &$rows) {
            usort($rows, fn ($a, $b): int => (abs($b['delta']) <=> abs($a['delta']))
                ?: ($b['sample']['games'] <=> $a['sample']['games']) ?: ($a['player_id'] <=> $b['player_id']));
        }
        unset($rows);
        $out = $seen = [];
        for ($i = 0; $i < 44; $i++) {
            foreach ($metrics as $rows) {
                $row = $rows[$i] ?? null;
                if ($row !== null && $row['delta'] != 0 && ! isset($seen[$row['player_id']])) {
                    $out[] = $row;
                    $seen[$row['player_id']] = true;
                }
            }
        }
        return $out;
    }

    /** Balance teams and categories without comparing raw seconds, percentages and goal rates. */
    private function initial(array $groups): array
    {
        $out = [];
        foreach (['away', 'home'] as $side) {
            $seen = [];
            for ($i = 0; $i < 44 && count($seen) < 3; $i++) {
                foreach ($groups as $rows) {
                    $rows = array_values(array_filter($rows, fn ($r): bool => $r['side'] === $side));
                    $row = $rows[$i] ?? null;
                    if ($row !== null && count($seen) < 3 && ! isset($seen[$row['player_id']])) {
                        $out[] = $row;
                        $seen[$row['player_id']] = true;
                    }
                }
            }
        }
        return $out;
    }
}
