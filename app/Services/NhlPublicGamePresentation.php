<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Arr;

/** Shared allowlists at public game boundaries; engine records retain their full evidence. */
final class NhlPublicGamePresentation
{
    /** Filter newly built or already cached player presentation without changing game/live identities. */
    public function game(array $game): array
    {
        foreach (['away', 'home'] as $side) {
            foreach (['lineup', 'display_lineup'] as $field) {
                if (is_array($game[$side][$field] ?? null)) {
                    $game[$side][$field] = $this->lineup($game[$side][$field]);
                }
            }
            if (is_array($game[$side]['predictions'] ?? null)) {
                $game[$side]['predictions'] = array_map($this->player(...), $game[$side]['predictions']);
            }
        }
        foreach ($game['preview_analysis']['teams'] ?? [] as $side => $team) {
            foreach ($team['contributors'] ?? [] as $index => $player) {
                if (is_array($player['opportunity_trends'] ?? null)) {
                    $game['preview_analysis']['teams'][$side]['contributors'][$index]['opportunity_trends'] = $this->trends($player['opportunity_trends']);
                }
            }
        }
        return $game;
    }

    /** Preserve visible projection values and compact strength totals, never bucket trees or coefficients. */
    public function player(array $player): array
    {
        $out = Arr::only($player, ['nhl_player_id', 'player_id', 'player_name', 'line_key', 'lineup_role', 'position',
            'projection_source', 'model_run_id', 'toi_seconds', 'game_projected_toi_seconds',
            'projected_sat', 'projected_sog', 'projected_goals', 'projected_sat_per_60', 'projected_sog_per_60', 'projected_goals_per_60']);
        foreach (['EV', 'PP', 'PK'] as $strength) {
            if (is_array($player['strengths'][$strength] ?? null)) {
                $out['strengths'][$strength] = Arr::only($player['strengths'][$strength], ['sat', 'sog', 'goals', 'seconds', 'share']);
            }
        }
        return $out;
    }

    /** Preserve public assignments, sources and revision metadata without embedding provider/raw evidence. */
    private function lineup(array $lineup): array
    {
        $out = Arr::only($lineup, ['nhl_game_id', 'team_id', 'team_abbrev', 'evidence_status', 'manual_override', 'source_count',
            'first_observed_at', 'last_observed_at', 'prediction_source', 'prediction_revision_id', 'predicted_at']);
        $out['players'] = collect($lineup['players'] ?? [])->map(fn ($p): array => Arr::only(
            (array) $p,
            ['player_id', 'nhl_player_id', 'player_name', 'lineup_role', 'line_key', 'slot_index', 'power_play_unit', 'penalty_kill_unit', 'resolution_status']
        ))->all();
        $out['sources'] = collect($lineup['sources'] ?? [])->map(fn ($s): array => Arr::only(
            (array) $s,
            ['source_id', 'name', 'handle', 'post_url', 'published_at', 'observed_at']
        ))->all();
        return $out;
    }

    /** Retain rendered samples, descriptions and played partners; omit calculation histories and unused unit evidence. */
    private function trends(array $trends): array
    {
        $out = Arr::only($trends, ['available', 'cutoff_at']);
        if (is_array($trends['baseline'] ?? null)) {
            $out['baseline'] = Arr::only($trends['baseline'], ['quarter', 'historical_weight', 'season_weight', 'season_through_gp', 'historical_season_ids']);
        }
        $out['comparisons'] = [];
        foreach ($trends['comparisons'] ?? [] as $row) {
            $value = Arr::only($row, ['window', 'metric', 'unit', 'recent', 'baseline', 'signed_change',
                'percentage_change', 'percentage_point_change', 'unavailable_reason']);
            foreach (['sample', 'historical_sample', 'season_sample'] as $sample) {
                $value[$sample] = is_array($row[$sample] ?? null) ? Arr::only($row[$sample], ['games', 'toi_seconds', 'team_seconds', 'missing_games']) : null;
            }
            $out['comparisons'][] = $value;
        }
        foreach ($trends['findings'] ?? [] as $family => $findings) {
            $out['findings'][$family] = array_map(fn ($f): array => [...Arr::only($f, ['key', 'text']),
                'evidence' => Arr::only($f['evidence'] ?? [], ['window', 'metric', 'strength', 'field'])], $findings);
        }
        foreach ($trends['deployment']['recent'] ?? [] as $window => $data) {
            foreach ($data['partners'] ?? [] as $strength => $players) {
                $out['deployment']['recent'][$window]['partners'][$strength] = array_map(fn ($p): array => Arr::only($p, ['player_id', 'name', 'shared_seconds']), $players);
            }
            foreach ($data['most_used_groups'] ?? [] as $strength => $groups) {
                $out['deployment']['recent'][$window]['most_used_groups'][$strength] = array_map(fn ($g): array => [
                    ...Arr::only($g, ['group_type', 'shared_seconds']),
                    'other_members' => array_map(fn ($p): array => Arr::only($p, ['player_id', 'name']), $g['other_members'] ?? [])], $groups);
            }
        }
        return $out;
    }
}
