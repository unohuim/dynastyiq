<?php

declare(strict_types=1);

namespace App\Services;

/** Prepared metric/window/strength health over the existing canonical pregame rows. */
class NhlPregameHygiene
{
    public const VERSION = 3;

    private array $metricFamilies = [];

    /** Resolve the small presentation lookup once for a bounded audit page. */
    public function __construct()
    {
        foreach ($this->families() as $key => $definition) {
            foreach ($definition['keys'] as $metric) {
                $this->metricFamilies[$metric] = $key;
            }
        }
    }

    /** These are presentation families; the builder still defines required metrics and windows. */
    public function families(): array
    {
        return [
            'attempts' => ['name' => 'Shot attempts', 'keys' => ['sat', 'sat_per_60', 'sat_for', 'sat_against', 'sat_for_per_game', 'sat_against_per_game']],
            'shots' => ['name' => 'Shots on goal', 'keys' => ['sog', 'sog_per_game', 'sog_per_60', 'sog_for', 'sog_against']],
            'scoring' => ['name' => 'Goals & points', 'keys' => ['goals', 'assists', 'points', 'goals_per_60', 'goals_for', 'goals_against', 'goals_for_per_game', 'goals_against_per_game']],
            'conversion' => ['name' => 'Shooting & saves', 'keys' => ['shooting_pct', 'sog_per_sat_pct', 'save_pct', 'on_ice_shooting_pct', 'on_ice_save_pct', 'pdo']],
            'possession' => ['name' => 'On-ice possession', 'keys' => ['corsi_for', 'corsi_against', 'corsi_pct', 'corsi_for_per_60', 'corsi_against_per_60']],
            'participation' => ['name' => 'Goal participation · IPP', 'keys' => ['ipp']],
            'usage' => ['name' => 'Ice time & usage', 'keys' => ['games', 'toi_seconds', 'individual_missing_games', 'usable_games']],
            'record' => ['name' => 'Team records', 'keys' => ['wins', 'win_pct']],
            'schedule' => ['name' => 'Travel & rest', 'keys' => []],
        ];
    }

    /** Check one expected normalized value, never reading history or rebuilding it here. */
    public function observe(
        array &$state,
        string $area,
        string $window,
        string $strength,
        string $metric,
        bool $present,
        ?float $value,
        array $data,
        object $game,
        object $parent,
        array $references,
        array $dependency = [],
    ): void {
        $family = $this->metricFamilies[$metric] ?? ($window === 'pregame' ? 'schedule' : 'usage');
        $area = $window === 'pregame' ? 'travel' : $area;
        $historyBlocked = (float) ($data['individual_missing_games'] ?? 0) > 0;
        $blocked = $historyBlocked || ($dependency['state'] ?? null) === 'blocked';
        $quality = isset($parent->hygiene_error) ? 'fail' : $this->quality($metric, $present, $value, $data, $historyBlocked);
        $calculationChecked = $quality === 'pass';
        if ($quality === 'pass' && ($dependency['state'] ?? 'unknown') !== 'pass') {
            $quality = 'unknown';
        }
        $detail = ['game_id' => (int) $game->nhl_game_id, 'date' => (string) $game->game_date,
            'source_model_id' => (int) $parent->model_run_id, 'team_id' => (int) $parent->nhl_team_id,
            'player_id' => $parent->nhl_player_id ?? null, 'window' => $window, 'strength' => $strength, 'metric' => $metric,
            'calculation_checked' => $calculationChecked, 'dependency' => $dependency,
            ...(! isset($parent->hygiene_error) ? [] : ['parent_error' => $parent->hygiene_error])];
        $this->record($state, $area, $family, $window, $strength, $present, $quality, $blocked, $detail);
        if ($quality === 'fail' || ! $present || ($dependency['state'] ?? null) === 'recalculate') {
            $this->candidate($state, $detail, $area, $blocked);
        }
        if ($window === 'pregame' || $value === null || ($data['games'] ?? 0) <= 0
            || in_array($metric, ['games', 'toi_seconds', 'individual_missing_games', 'usable_games'], true)) {
            return;
        }
        foreach (['league' => 'averages', 'rankings' => 'comparisons'] as $referenceArea => $referenceFamily) {
            $exists = $references[$referenceArea.'_present'] ?? false;
            $valid = $references[$referenceArea.'_valid'] ?? false;
            $referenceProof = ($references['dependency_verified'] ?? false) && ($dependency['state'] ?? null) === 'pass';
            $referenceDependency = $references['dependency'] ?? $dependency;
            $referenceBlocked = $blocked || ($referenceDependency['state'] ?? null) === 'blocked';
            $this->record($state, $referenceArea, $referenceFamily, $window, $strength, $exists,
                ! $exists || $referenceBlocked ? 'unknown' : (! $valid ? 'fail' : ($referenceProof ? 'pass' : 'unknown')), $referenceBlocked,
                [...$detail, 'calculation_checked' => $valid, 'dependency' => $referenceDependency]);
            if (! $exists || ! $valid || ($referenceDependency['state'] ?? null) === 'recalculate') {
                $this->candidate($state, $detail, $referenceArea, $referenceBlocked);
            }
        }
    }

    /** Check known arithmetic and bounds; unsupported checks stay unconfirmed. */
    public function quality(string $metric, bool $present, ?float $value, array $data, bool $blocked = false): string
    {
        if (! $present) {
            return 'fail';
        }
        if ($blocked || ! isset($data['games']) && ! in_array($metric,
            ['days_rest', 'opponent_days_rest', 'back_to_back', 'games_last_4_days', 'games_last_7_days', 'three_in_four',
                'games_including_target_last_7_days', 'third_in_seven', 'fourth_in_seven', 'back_to_back_fourth_in_seven',
                'days_on_road', 'travel_km_since_last_game', 'travel_mi_since_last_game', 'travel_km_last_7_days'], true)) {
            return 'unknown';
        }
        if ($value === null) {
            $denominator = match ($metric) {
                'sat_per_60', 'sog_per_60', 'goals_per_60', 'corsi_for_per_60', 'corsi_against_per_60' => 'toi_seconds',
                'shooting_pct' => array_key_exists('sog', $data) ? 'sog' : 'sog_for',
                'sog_per_sat_pct' => 'sat_for',
                'sog_per_game' => 'games',
                default => null,
            };
            if ($denominator !== null && isset($data[$denominator]) && (float) $data[$denominator] === 0.0) {
                return 'pass';
            }
            if (($data['games'] ?? 0) > 0 && ($denominator !== null && ($data[$denominator] ?? 0) > 0
                || in_array($metric, ['sat', 'sog', 'goals', 'assists', 'points', 'toi_seconds', 'wins', 'goals_for', 'goals_against',
                    'sat_for', 'sat_against', 'sog_for', 'sog_against', 'corsi_for', 'corsi_against'], true))) {
                return 'fail';
            }
            return isset($data['games']) && (float) $data['games'] === 0.0 ? 'pass' : 'unknown';
        }
        if (! is_finite($value) || $value < 0 || (str_ends_with($metric, '_pct') || $metric === 'ipp') && $value > 100
            || $metric === 'pdo' && $value > 200) {
            return 'fail';
        }
        $ratios = [
            'sat_per_60' => ['sat', 'toi_seconds', 3600], 'sog_per_60' => ['sog', 'toi_seconds', 3600],
            'sog_per_game' => ['sog', 'games', 1],
            'goals_per_60' => ['goals', 'toi_seconds', 3600], 'corsi_for_per_60' => ['corsi_for', 'toi_seconds', 3600],
            'corsi_against_per_60' => ['corsi_against', 'toi_seconds', 3600], 'shooting_pct' => [isset($data['goals']) ? 'goals' : 'goals_for', isset($data['sog']) ? 'sog' : 'sog_for', 100],
            'sog_per_sat_pct' => ['sog_for', 'sat_for', 100], 'goals_for_per_game' => ['goals_for', 'games', 1],
            'goals_against_per_game' => ['goals_against', 'games', 1], 'sat_for_per_game' => ['sat_for', 'games', 1],
            'sat_against_per_game' => ['sat_against', 'games', 1], 'win_pct' => ['wins', 'games', 100],
        ];
        if (isset($ratios[$metric])) {
            [$numerator, $denominator, $factor] = $ratios[$metric];
            if (! isset($data[$numerator], $data[$denominator]) || ! is_numeric($data[$numerator])
                || ! is_numeric($data[$denominator]) || $data[$denominator] <= 0) {
                return 'unknown';
            }

            return abs($value - round($factor * $data[$numerator] / $data[$denominator], 4)) <= 0.0002 ? 'pass' : 'fail';
        }
        if ($metric === 'corsi_pct' && isset($data['corsi_for'], $data['corsi_against'])
            && is_numeric($data['corsi_for']) && is_numeric($data['corsi_against'])) {
            $total = $data['corsi_for'] + $data['corsi_against'];

            return $total > 0 ? (abs($value - round(100 * $data['corsi_for'] / $total, 4)) <= 0.0002 ? 'pass' : 'fail') : 'unknown';
        }
        // These counts have a nonnegative stored-value check. On-ice ratios without
        // retained denominators cannot be certified from this normalized window.
        return in_array($metric, ['games', 'toi_seconds', 'sat', 'sog', 'goals', 'assists', 'points', 'corsi_for', 'corsi_against',
            'wins', 'goals_for', 'goals_against', 'sat_for', 'sat_against', 'sog_for', 'sog_against', 'usable_games', 'individual_missing_games',
            'days_rest', 'opponent_days_rest', 'back_to_back', 'games_last_4_days', 'games_last_7_days', 'three_in_four',
            'games_including_target_last_7_days', 'third_in_seven', 'fourth_in_seven', 'back_to_back_fourth_in_seven',
            'days_on_road', 'travel_km_since_last_game', 'travel_mi_since_last_game', 'travel_km_last_7_days'], true)
            ? 'pass' : 'unknown';
    }

    /** Accumulate fixed-size metric cells and bounded actionable samples. */
    private function record(
        array &$state,
        string $area,
        string $family,
        string $window,
        string $strength,
        bool $present,
        string $quality,
        bool $blocked,
        array $detail,
    ): void {
        $cell = &$state['areas'][$area]['families'][$family]['cells'][$window.'|'.$strength];
        $cell ??= ['window' => $window, 'strength' => $strength, 'total' => 0, 'present' => 0,
            'pass' => 0, 'fail' => 0, 'unknown' => 0, 'blocked' => 0, 'calculation_checked' => 0, 'samples' => []];
        $cell['total']++;
        $cell['present'] += (int) $present;
        $cell[$quality === 'pass' ? 'pass' : ($quality === 'fail' ? 'fail' : 'unknown')]++;
        $cell['blocked'] += (int) $blocked;
        $cell['calculation_checked'] = ($cell['calculation_checked'] ?? 0) + (int) ($detail['calculation_checked'] ?? false);
        if (! $present || $quality !== 'pass') {
            $cause = match (true) {
                isset($detail['parent_error']) => $detail['parent_error'],
                ! empty($detail['unsupported']) => 'Builder support required',
                ! $present => 'Missing metric row',
                $quality === 'fail' => 'Stored arithmetic or bounds failed',
                ! empty($detail['dependency']['reason']) => $detail['dependency']['reason'],
                $blocked => 'Historical source facts are incomplete',
                default => 'Quality proof unavailable',
            };
            $cell['samples'][] = [...$detail, 'cause' => $cause, 'quality' => $quality];
            usort($cell['samples'], fn ($a, $b): int => (int) ($a['unsupported'] ?? false) <=> (int) ($b['unsupported'] ?? false));
            $cell['samples'] = array_slice($cell['samples'], 0, 3);
        }
    }

    /** Repair only the owner of saved evidence; shared reads never switch model ownership. */
    private function candidate(array &$state, array $detail, string $area, bool $blocked): void
    {
        if ($blocked) {
            return;
        }
        $key = $detail['source_model_id'].'|'.$detail['game_id'];
        $state['repairs'][$key] ??= ['game_id' => $detail['game_id'], 'date' => $detail['date'],
            'source_model_id' => $detail['source_model_id'], 'areas' => []];
        $state['repairs'][$key]['areas'][$area] = true;
    }

    /** Required discussed dimensions without builder support stay explicitly unavailable. */
    public function unsupported(
        array &$state,
        string $area,
        string $window,
        string $strength,
        array $existing,
        object $game,
        object $parent,
    ): void {
        foreach (array_keys($existing) as $key) {
            $state['supported'][$area][$key] = true;
        }
        $required = $area === 'players' ? ['toi_share_pct' => 'usage', 'sat_per_game' => 'attempts',
            'sog_per_game' => 'shots', 'goals_per_game' => 'scoring', 'points_per_game' => 'scoring']
            : ($area === 'goalies' ? ['goalie_save_pct' => 'conversion', 'goalie_xga' => 'conversion', 'goalie_gsax' => 'conversion'] : []);
        foreach ($required as $metric => $family) {
            if (array_key_exists($metric, $existing)) {
                continue;
            }
            $detail = ['game_id' => (int) $game->nhl_game_id, 'date' => (string) $game->game_date,
                'source_model_id' => (int) $parent->model_run_id, 'team_id' => (int) $parent->nhl_team_id,
                'player_id' => $parent->nhl_player_id ?? null, 'window' => $window, 'strength' => $strength,
                'metric' => $metric, 'unsupported' => true];
            $this->record($state, $area, $family, $window, $strength, false, 'unknown', false, $detail);
        }
    }

    /** Turn worker-prepared counts into a compact display without any historical query. */
    public function summarize(array $state): array
    {
        $areas = [];
        foreach (NhlPregameWorkstreams::AREAS as $area => $name) {
            $families = [];
            foreach ($state['areas'][$area]['families'] ?? [] as $key => $family) {
                $cells = array_values($family['cells']);
                $families[] = ['key' => $key, 'name' => $this->families()[$key]['name']
                    ?? ($key === 'averages' ? 'League reference values' : 'Ranks & differences'),
                    ...$this->counts($cells), 'cells' => $cells];
            }
            $areas[] = ['key' => $area, 'name' => $area === 'players' ? 'Skaters' : $name,
                ...$this->counts($families), 'families' => $families,
                'not_captured' => array_values(array_diff_key(match ($area) {
                    'players' => ['toi_share_pct' => 'TOI share', 'sat_per_game' => 'SAT/GP', 'sog_per_game' => 'SOG/GP',
                        'goals_per_game' => 'G/GP', 'points_per_game' => 'PTS/GP'],
                    'goalies' => ['goalie_save_pct' => 'Individual goalie SV%', 'goalie_xga' => 'Individual goalie xGA', 'goalie_gsax' => 'Individual goalie GSAx'],
                    default => [],
                }, $state['supported'][$area] ?? []))];
        }

        $counts = $this->counts($areas);
        if (! empty($state['population_unknown'])) {
            $counts['complete_pct'] = $counts['confirmed_pct'] = $counts['error_pct'] = null;
        }

        return ['version' => self::VERSION, ...$counts, 'areas' => $areas,
            'population_unknown_games' => count($state['population_unknown'] ?? []),
            'repairs' => array_values($state['repairs'] ?? []),
            'quality_scope' => 'Confirmed requires supported calculation checks and verified Tier 1/2 dependencies. Calculation checked alone is not confirmation.'];
    }

    /** Retain old completeness while withdrawing confirmations that did not check upstream evidence. */
    public function unconfirmedLegacy(array $summary): array
    {
        foreach (['areas', 'families', 'cells'] as $children) {
            if (isset($summary[$children])) {
                $summary[$children] = array_map(fn ($row): array => $this->unconfirmedLegacy($row), $summary[$children]);
            }
        }
        $summary['calculation_checked'] = (int) ($summary['pass'] ?? 0);
        $summary['unknown'] = (int) ($summary['unknown'] ?? 0) + (int) ($summary['pass'] ?? 0);
        $summary['pass'] = 0;
        $summary['confirmed_pct'] = null;
        $summary['dependency_upgrade_pending'] = true;
        $summary['quality_scope'] = 'Dependency confirmation is being updated. Existing values and completeness are retained; refresh assessment prepares the new checks.';

        return $summary;
    }

    /** All percentages use required checks, never an average of percentages. */
    private function counts(array $rows): array
    {
        $result = array_fill_keys(['total', 'present', 'pass', 'fail', 'unknown', 'blocked', 'calculation_checked'], 0);
        foreach ($rows as $row) {
            foreach ($result as $key => $value) {
                $result[$key] += (int) ($row[$key] ?? 0);
            }
        }
        foreach (['complete_pct' => 'present', 'confirmed_pct' => 'pass', 'error_pct' => 'fail'] as $key => $count) {
            $result[$key] = $result['total'] > 0 ? floor(1000 * $result[$count] / $result['total']) / 10 : null;
        }

        return $result;
    }
}
