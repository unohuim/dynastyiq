<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Optional, evidence-bound PROP-003 descriptions prepared outside prediction and HTTP reads. */
class NhlPregameStoryFacts
{
    public const VERSION = NhlPlayerPregameTrends::STORY_VERSION;
    public const PRODUCER = 'pregame_stories';
    public const PRODUCTION = ['g', 'a', 'pts', 'ppp', 'h', 'b'];

    /** Reuse resolved lineups, including goalies and previously selected players now removed. */
    public function participants(object $game, array $record, CarbonImmutable $cutoff): array
    {
        $players = $record['players'];
        $scratches = DB::table('nhl_current_lineups as c')->join('nhl_lineup_observation_players as p', 'p.nhl_lineup_observation_id', '=', 'c.nhl_lineup_observation_id')
            ->where('c.nhl_game_id', $game->nhl_game_id)->where('p.lineup_role', 'scratch')->whereNotNull('p.nhl_player_id')
            ->where('c.last_observed_at', '<=', $cutoff)->get(['c.team_id', 'c.evidence_status', 'c.last_observed_at', 'p.nhl_player_id',
                'p.player_name', 'p.lineup_role', 'p.line_key', 'p.slot_index']);
        foreach ($scratches as $scratch) {
            $record['lineups'][$scratch->team_id]['players'][] = (array) $scratch;
        }
        foreach ($record['lineups'] ?? [] as $team => $lineup) {
            foreach ($lineup['players'] ?? [] as $p) {
                $id = (int) ($p['nhl_player_id'] ?? 0);
                if ($id > 0) {
                    $players[$id] ??= ['team' => (int) $team, 'role' => $p['lineup_role'] === 'goalie' ? 'G' : 'F',
                        'name' => $p['player_name'] ?? (string) $id];
                }
            }
        }
        // Previously published expected returns must be explicitly superseded when a lineup removes them.
        $old = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $game->nhl_game_id)
            ->where('version', self::VERSION)->where('source_cutoff_at', '<=', $cutoff)
            ->orderByDesc('source_cutoff_at')->orderByDesc('id')->limit(300)->get();
        foreach ($old->unique('nhl_player_id') as $previous) {
            $players[$previous->nhl_player_id] ??= ['team' => (int) $previous->team_id, 'role' => 'absent', 'name' => $previous->player_name];
        }
        foreach ($players as $id => &$player) {
            $lineup = $record['lineups'][$player['team']] ?? [];
            $slot = collect($lineup['players'] ?? [])->firstWhere('nhl_player_id', (int) $id);
            $current = ['lineup_role' => $slot['lineup_role'] ?? ($player['role'] === 'absent' ? 'not_selected' : 'unknown'),
                'line_key' => $slot['line_key'] ?? $player['line_key'] ?? null, 'slot_index' => $slot['slot_index'] ?? null,
                'power_play_unit' => $slot['power_play_unit'] ?? null, 'penalty_kill_unit' => $slot['penalty_kill_unit'] ?? null,
                'source' => $lineup['prediction_source'] ?? 'unavailable', 'evidence_status' => $lineup['evidence_status'] ?? 'projected',
                'observed_at' => $lineup['last_observed_at'] ?? null];
            if ($current['observed_at'] !== null && CarbonImmutable::parse($current['observed_at'], 'UTC')->gt($cutoff)) {
                $current = ['lineup_role' => 'unknown', 'line_key' => null, 'power_play_unit' => null, 'penalty_kill_unit' => null,
                    'source' => 'unavailable_at_cutoff', 'evidence_status' => 'projected', 'observed_at' => null];
            }
            $saved = $old->firstWhere('nhl_player_id', (int) $id);
            $prior = json_decode($saved?->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR);
            $previous = $prior['admission']['current'] ?? null;
            $signature = hash('sha256', json_encode([$player['team'], $current], JSON_THROW_ON_ERROR));
            // Keep the original before/after pair on repeated admission of the same observation.
            if (($prior['admission']['signature'] ?? null) === $signature) {
                $previous = $prior['admission']['previous'] ?? null;
            }
            $player['admission'] = ['current' => $current, 'previous' => $previous, 'signature' => $signature,
                'role' => $player['role'], 'team_owner' => (int) min(array_keys(array_filter(
                    $players,
                    fn ($p): bool => (int) $p['team'] === (int) $player['team']
                ))) === (int) $id];
        }
        unset($player);
        foreach ($players as $id => &$player) {
            $slot = $player['admission']['current'];
            $displaced = [];
            foreach ($old->unique('nhl_player_id') as $previous) {
                if ((int) $previous->nhl_player_id === (int) $id || (int) $previous->team_id !== (int) $player['team']) {
                    continue;
                }
                $before = json_decode($previous->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['admission']['current'] ?? [];
                $now = $players[$previous->nhl_player_id]['admission']['current'] ?? [];
                if ($slot['line_key'] !== null && ($slot['slot_index'] ?? null) !== null
                    && ($before['line_key'] ?? null) === $slot['line_key'] && ($before['slot_index'] ?? null) === $slot['slot_index']
                    && (($now['line_key'] ?? null) !== $slot['line_key'] || ($now['slot_index'] ?? null) !== $slot['slot_index'])) {
                    $displaced[] = (int) $previous->nhl_player_id;
                }
            }
            $saved = $old->firstWhere('nhl_player_id', (int) $id);
            $prior = json_decode($saved?->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['admission'] ?? [];
            $player['admission']['displaced_player_ids'] = ($prior['signature'] ?? null) === $player['admission']['signature']
                ? ($prior['displaced_player_ids'] ?? $displaced) : $displaced;
        }
        unset($player);

        return $players;
    }

    /** Observe this player's optional supporting evidence so newly saved canonical context wakes only affected rows. */
    public function supportIdentity(object $row): string
    {
        $parents = DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', $row->nhl_game_id)
            ->where('nhl_player_id', $row->nhl_player_id)->where('nhl_team_id', $row->team_id)
            ->where('source_cutoff_at', $row->source_cutoff_at)->where('context_version', NhlPregameContextBuilder::VERSION)
            ->orderBy('id')->get(['id']);
        $metrics = DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $parents->pluck('id'))
            ->whereIn('window_key', ['l3', 'l5', 'l10', 'l20'])->where('strength', 'ALL')->where('measure_key', 'value')
            ->whereIn('metric_key', ['games', 'sog', 'sog_per_game'])->orderBy('player_context_id')->orderBy('window_key')->orderBy('metric_key')
            ->get(['player_context_id', 'window_key', 'metric_key', 'value']);
        $manifests = DB::table('nhl_pregame_dependency_manifests')->where('nhl_game_id', $row->nhl_game_id)
            ->where('entity_type', 'player')->where('entity_id', $row->nhl_player_id)->where('source_cutoff_at', $row->source_cutoff_at)
            ->orderBy('id')->get(['id', 'context_signature', 'is_stale', 'calculated_at', 'updated_at']);
        $identity = DB::table('player_external_identities')->where('provider', 'nhl')->where('provider_player_id', (string) $row->nhl_player_id)
            ->where('updated_at', '<=', $row->source_cutoff_at)->first(['id', 'updated_at']);
        $injury = DB::table('nhl_player_injury_observations')->where('nhl_player_id', $row->nhl_player_id)
            ->where('fetched_at', '<=', $row->source_cutoff_at)->orderByDesc('id')->first(['id', 'meaning_hash']);

        return hash('sha256', json_encode([$parents->all(), $metrics->all(), $manifests->all(), $identity, $injury], JSON_THROW_ON_ERROR));
    }

    /** Calculate one bounded player's categories using shared canonical extraction and window selection. */
    public function calculate(object $row): array
    {
        $trends = app(NhlPlayerPregameTrends::class);
        extract($trends->selection($row), EXTR_SKIP);
        $admission = json_decode($row->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['admission'] ?? [];
        $selected = $historical->merge($season)->merge(collect($windows)->flatten(1))->merge($history->take(3))
            ->unique('nhl_game_id')->values();
        $sourceIds = $selected->merge($history->take(20))->unique('nhl_game_id')->pluck('nhl_game_id')->map('intval')->all();
        $issues = [];
        $proven = $this->proof($selected, 'game_summaries', false, $issues);
        $goalie = ($admission['role'] ?? null) === 'G';
        $categories = [];
        if (! $goalie) {
            $categories['production'] = $this->comparisons($windows, $historical, $season, $definition, false, $proven);
            $categories['shot_volume'] = $this->savedShots($row, $history, $issues);
            $sourceIds = array_values(array_unique([...$sourceIds, ...$categories['shot_volume']['source_game_ids']]));
            $candidates = $history->take(3);
            $without = $candidates->pluck('nhl_game_id')->all();
            $base = $this->sample($historical->whereNotIn('nhl_game_id', $without), 'sog');
            $segment = $this->sample($season->whereNotIn('nhl_game_id', $without), 'sog');
            $baseline = $trends->blend($base, $segment, $definition);
            $runs = [];
            foreach (['sog', ...self::PRODUCTION] as $metric) {
                $historySample = $this->sample($historical->whereNotIn('nhl_game_id', $without), $metric);
                $seasonSample = $this->sample($season->whereNotIn('nhl_game_id', $without), $metric);
                $reference = $trends->blend($historySample, $seasonSample, $definition);
                $runs['above_baseline_'.$metric] = [...$this->run($candidates, $metric, $reference, 3),
                    'baseline_samples' => ['historical' => $historySample, 'season' => $seasonSample]];
            }
            $runs['multi_point'] = $this->run($candidates, 'pts', 1.0, 3);
            $scoringProof = $this->proof($candidates, 'pbp', true, $issues);
            $goals = $this->scorerRuns($candidates, (int) $row->nhl_player_id);
            $validGoals = ! collect($goals)->contains(fn ($r): bool => $r['reason'] === 'goal_population_incomplete');
            $categories['streaks'] = ['confirmed' => $proven && $scoringProof && $validGoals, 'runs' => [...$runs, ...$goals],
                'baseline' => ['value' => $baseline, 'historical_sample' => $base, 'season_sample' => $segment,
                    'frozen_before_game_ids' => array_map('intval', $without)],
                'window' => 'consecutive_appearances', 'reason' => $proven && $scoringProof && $validGoals ? null : 'source_checks_unavailable'];
        } else {
            $categories['goalies'] = $this->comparisons($windows, $historical, $season, $definition, true, $proven);
            $categories['goalies']['gsax'] = $this->goalieExpectations($row, $selected, $windows, $historical, $season, $definition, $issues);
            if (($categories['goalies']['gsax']['confirmed'] ?? false) !== true) {
                $categories['goalies']['gsax']['comparisons'] = [];
            }
        }
        $player = DB::table('players')->where('nhl_id', $row->nhl_player_id)->first();
        $categories['availability'] = $this->availability($row, $game, $admission, $player, $cutoff);
        $categories['calendar'] = $this->calendar($player, $game, $cutoff);
        if ($admission['team_owner'] ?? false) {
            $team = $this->teamSpecialTeams($game, (int) $row->team_id, $cutoff, $issues);
            $categories['special_teams'] = $team;
            $sourceIds = array_values(array_unique([...$sourceIds, ...$team['source_game_ids']]));
        }
        $identity = $trends->sourceIdentity($sourceIds);
        $pending = collect($identity)->contains(fn ($s): bool => $s['pending_token'] !== null);
        if ($pending) {
            foreach (['production', 'shot_volume', 'streaks', 'goalies', 'special_teams'] as $key) {
                if (isset($categories[$key])) {
                    $categories[$key]['confirmed'] = false;
                    $categories[$key]['reason'] = 'awaiting_source_verification';
                }
            }
        }
        return ['version' => self::VERSION, 'admission' => $admission, 'player_id' => (int) $row->nhl_player_id,
            'team_id' => (int) $row->team_id, 'team_game_number' => $prior->count() + 1,
            'baseline' => [...$definition, 'historical_season_ids' => $seasons], 'categories' => $categories,
            'source_game_ids' => $sourceIds, 'source_identity' => $identity, 'support_identity' => $this->supportIdentity($row),
            'source_issues' => array_slice(array_values(array_unique($issues, SORT_REGULAR)), 0, 50),
            'complete' => ! $pending && ! in_array(false, array_column($categories, 'confirmed'), true),
            'limits' => ['descriptive_only' => true, 'prediction_dependency' => false,
                'recent_periods' => 'team_games', 'streak_periods' => 'appearances', 'historical_knowledge' => 'corrected_stored_history']];
    }

    /** Pool the actual denominator; never average percentages or turn absent source fields into zero. */
    public function sample(Collection $rows, string $metric): array
    {
        $fields = match ($metric) {
            'save_pct' => ['sv', 'sa'], 'gaa' => ['ga', 'toi'], 'win_pct' => ['goalie_decision'],
            default => [$metric],
        };
        $invalid = $rows->filter(fn ($r): bool => ($r->missing_summary ?? false)
            || ($metric === 'win_pct' && ! in_array($r->goalie_decision ?? null, [null, 'W', 'OTW', 'SOW', 'L', 'OTL', 'SOL'], true))
            || collect($fields)->contains(fn ($f): bool => ($f === 'goalie_decision' ? ! property_exists($r, $f) : ! isset($r->{$f})) || ($f !== 'goalie_decision'
                && (! is_numeric($r->{$f}) || ! is_finite((float) $r->{$f}) || $r->{$f} < 0))));
        if (in_array($metric, ['save_pct', 'gaa', 'sv', 'sa', 'ga'], true)) {
            $invalid = $rows->filter(fn ($r): bool => $invalid->containsStrict($r) || ! isset($r->sv, $r->ga, $r->sa)
                || (int) $r->sv + (int) $r->ga !== (int) $r->sa);
        }
        $numerator = match ($metric) {
            'save_pct' => $rows->sum('sv'), 'gaa' => $rows->sum('ga'),
            'win_pct' => $rows->filter(fn ($r): bool => in_array($r->goalie_decision ?? '', ['W', 'OTW', 'SOW'], true))->count(),
            default => $rows->sum($metric),
        };
        $denominator = match ($metric) {
            'save_pct' => $rows->sum('sa'), 'gaa' => $rows->sum('toi'), default => $rows->count()
        };
        $value = $invalid->isEmpty() && $denominator > 0
            ? round($numerator / $denominator * ($metric === 'save_pct' || $metric === 'win_pct' ? 100 : ($metric === 'gaa' ? 3600 : 1)), 6) : null;

        return ['games' => $rows->count(), 'numerator' => $numerator, 'denominator' => $denominator,
            'missing_games' => $invalid->count(), 'value' => $value];
    }

    /** Produce independent comparisons with the approved baseline, all sample counts and signed differences. */
    public function comparisons(array $windows, Collection $history, Collection $season, array $definition, bool $goalie, bool $proven): array
    {
        $metrics = $goalie ? ['sv', 'sa', 'ga', 'save_pct', 'gaa', 'win_pct'] : self::PRODUCTION;
        $out = [];
        foreach ($windows as $window => $rows) {
            foreach ($metrics as $metric) {
                $a = $this->sample($history, $metric);
                $b = $this->sample($season, $metric);
                $recent = $this->sample($rows, $metric);
                $baseline = app(NhlPlayerPregameTrends::class)->blend($a, $b, $definition);
                $delta = $recent['value'] !== null && $baseline !== null ? round($recent['value'] - $baseline, 6) : null;
                $out[] = ['metric' => $metric, 'window' => $window,
                    'unit' => in_array($metric, ['save_pct', 'win_pct'], true) ? 'percent_0_100' : ($metric === 'gaa' ? 'goals_per_60_minutes' : 'per_appearance'),
                    'recent' => $recent['value'], 'baseline' => $baseline, 'signed_change' => $delta,
                    'percentage_change' => $delta !== null && $baseline != 0 ? round(100 * $delta / abs($baseline), 4) : null,
                    'percentage_point_change' => in_array($metric, ['save_pct', 'win_pct'], true) ? $delta : null,
                    'sample' => $recent, 'historical_sample' => $a, 'season_sample' => $b,
                    'reason' => $recent['missing_games'] > 0 ? 'missing_source_inputs' : ($recent['games'] === 0 ? 'no_recent_appearance'
                        : ($recent['value'] === null ? 'zero_exposure' : ($baseline === null ? 'baseline_component_unavailable' : null)))];
            }
        }
        return ['confirmed' => $proven, 'comparisons' => $out, 'reason' => $proven ? null : 'source_checks_unavailable'];
    }

    /** A confirmed streak requires every selected appearance; missing results interrupt it. */
    public function run(Collection $rows, string $metric, ?float $baseline, int $minimum): array
    {
        $evidence = [];
        $length = 0;
        $unknown = $baseline === null;
        foreach ($rows->take($minimum) as $r) {
            $value = $r->{$metric} ?? null;
            $valid = ! ($r->missing_summary ?? false) && is_numeric($value) && is_finite((float) $value) && $value >= 0;
            $evidence[] = ['game_id' => (int) $r->nhl_game_id, 'value' => $valid ? (float) $value : null];
            if (! $valid) {
                $unknown = true;
                break;
            }
            if ($baseline === null || $value <= $baseline) {
                break;
            }
            $length++;
        }
        return ['qualifies' => ! $unknown && $length >= $minimum, 'length_at_least' => $length,
            'minimum' => $minimum, 'baseline' => $baseline, 'evidence' => $evidence,
            'reason' => $baseline === null ? 'baseline_component_unavailable' : ($unknown ? 'missing_source_inputs' : ($rows->count() < $minimum ? 'insufficient_sample' : null))];
    }

    /** Official first/last goals include overtime, exclude shootout and verify the entire goal population. */
    public function scorerRuns(Collection $rows, int $playerId): array
    {
        $out = [];
        foreach (['first_scorer', 'last_scorer'] as $key) {
            $evidence = [];
            $length = 0;
            $unknown = false;
            foreach ($rows->take(2) as $row) {
                $game = DB::table('nhl_games')->where('nhl_game_id', $row->nhl_game_id)->first();
                $goals = DB::table('play_by_plays')->where('nhl_game_id', $row->nhl_game_id)->where('type_desc_key', 'goal')
                    ->where(fn ($q) => $q->whereNull('period_type')->orWhere('period_type', '<>', 'SO'))
                    ->orderBy('period')->orderBy('seconds_in_period')->orderBy('sort_order')->orderBy('nhl_event_id')->get();
                $total = (int) $game->home_team_score + (int) $game->away_team_score - ($game->period_type === 'SO' ? 1 : 0);
                $valid = $game->home_team_score !== null && $game->away_team_score !== null && $goals->count() === $total
                    && $goals->unique('nhl_event_id')->count() === $goals->count()
                    && $goals->every(fn ($g): bool => (int) $g->scoring_player_id > 0 && $g->seconds_in_period !== null
                        && (int) $g->period > 0 && (int) $g->seconds_in_period >= 0 && ! empty($g->nhl_event_id));
                $goal = $key === 'first_scorer' ? $goals->first() : $goals->last();
                $evidence[] = ['game_id' => (int) $row->nhl_game_id, 'event_id' => $valid ? $goal?->nhl_event_id : null,
                    'scorer_player_id' => $valid && $goal !== null ? (int) $goal->scoring_player_id : null];
                if (! $valid) {
                    $unknown = true;
                    break;
                }
                if ((int) ($goal?->scoring_player_id ?? 0) !== $playerId) {
                    break;
                }
                $length++;
            }
            $out[$key] = ['qualifies' => ! $unknown && $length >= 2, 'length_at_least' => $length, 'minimum' => 2,
                'evidence' => $evidence, 'reason' => $unknown ? 'goal_population_incomplete' : ($rows->count() < 2 ? 'insufficient_sample' : null)];
        }
        return $out;
    }

    /** Read canonical rolling SOG rows; this extension never makes a competing full-game rolling calculator. */
    public function savedShots(object $row, Collection $history, array &$issues): array
    {
        $target = DB::table('nhl_games')->where('nhl_game_id', $row->nhl_game_id)->first();
        $home = $target !== null && (int) $target->home_team_id === (int) $row->team_id;
        $parents = DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', $row->nhl_game_id)
            ->where('nhl_player_id', $row->nhl_player_id)->where('nhl_team_id', $row->team_id)
            ->where('opponent_team_id', $home ? $target?->away_team_id : $target?->home_team_id)
            ->where('game_date', $target?->game_date)->where('venue', $home ? 'home' : 'away')
            ->where('context_version', NhlPregameContextBuilder::VERSION)->where('source_cutoff_at', $row->source_cutoff_at)
            ->orderByDesc('id')->limit(5)->get();
        $canonical = app(NhlPregameDependencies::class);
        $admission = json_decode($row->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['admission'] ?? [];
        $anticipated = $target !== null && in_array($target->game_state, ['FUT', 'PRE'], true)
            && (int) $target->game_type === 2 && $target->start_time_utc !== null && $target->game_date !== null
            && (int) $target->home_team_id > 0 && (int) $target->away_team_id > 0 && $target->home_team_id !== $target->away_team_id
            && in_array((int) $row->team_id, [(int) $target->home_team_id, (int) $target->away_team_id], true)
            && isset($admission['signature'])
            && ! in_array($admission['current']['lineup_role'] ?? 'unknown', ['scratch', 'not_selected', 'unknown'], true);
        $sourceIds = [];
        $out = [];
        $prepared = [];
        foreach ($parents as $parent) {
            $manifest = DB::table('nhl_pregame_dependency_manifests')->where('model_run_id', $parent->model_run_id)
                ->where('nhl_game_id', $row->nhl_game_id)->where('entity_type', 'player')->where('entity_id', $row->nhl_player_id)
                ->where('source_cutoff_at', $parent->source_cutoff_at)->where('context_signature', $canonical->signature($parent))
                ->where('is_stale', false)->whereNotNull('calculated_at')->first();
            if ($manifest === null) {
                continue;
            }
            $metrics = DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $parent->id)
                ->whereIn('window_key', ['l3', 'l5', 'l10', 'l20'])->where('strength', 'ALL')->where('measure_key', 'value')
                ->whereIn('metric_key', ['games', 'sog', 'sog_per_game'])->orderBy('metric_key')->get()->groupBy('window_key');
            $prepared[] = [$parent, $manifest, $metrics];
        }
        foreach (['l3' => 3, 'l5' => 5, 'l10' => 10, 'l20' => 20] as $key => $n) {
            $values = [];
            foreach ($prepared as [$parent, $manifest, $metrics]) {
                // This is the canonical proof algorithm with demand/repair side effects explicitly disabled.
                $proof = $canonical->proof($manifest, 'player', $key, 'ALL', 'sog_per_game', $parent, false, $anticipated);
                if ($proof['state'] !== 'pass') {
                    foreach ($proof['sources'] as $source) {
                        $issues[] = ['game_id' => $source['game_id'], 'tier' => $source['tier'],
                            'dataset' => $source['dataset'], 'reason' => 'source_checks_incomplete_or_stale'];
                    }
                    continue;
                }
                $dictionary = json_decode($manifest->source_game_ids, true, flags: JSON_THROW_ON_ERROR);
                $positions = json_decode($manifest->windows, true, flags: JSON_THROW_ON_ERROR)[$key] ?? [];
                foreach ($positions as $position) {
                    if (isset($dictionary[$position])) {
                        $sourceIds[] = (int) $dictionary[$position];
                    }
                }
                $m = $metrics->get($key, collect())->pluck('value', 'metric_key')->all();
                if (count($m) === 3 && is_numeric($m['games']) && (int) $m['games'] === count($positions)) {
                    $values[] = $m;
                }
            }
            $unique = array_unique(array_map(fn ($v): string => json_encode($v, JSON_THROW_ON_ERROR), $values));
            $m = count($unique) === 1 ? $values[0] : null;
            $valid = $m !== null && is_numeric($m['games']) && is_numeric($m['sog'])
                && $m['games'] >= 0 && $m['sog'] >= 0 && $m['games'] <= $n
                && ($m['games'] == 0 ? ($m['sog'] == 0 && $m['sog_per_game'] === null)
                    : (is_numeric($m['sog_per_game']) && abs((float) $m['sog'] / (float) $m['games'] - (float) $m['sog_per_game']) < 0.00011));
            $out[$key] = ['games' => $valid ? (int) $m['games'] : null, 'sog' => $valid ? (int) $m['sog'] : null,
                'sog_per_game' => $valid && $m['sog_per_game'] !== null ? (float) $m['sog_per_game'] : null, 'confirmed' => $valid,
                'reason' => ! $valid ? (count($unique) > 1 ? 'conflicting_saved_context' : 'matching_saved_context_unavailable') : ($m['games'] == 0 ? 'no_prior_appearance' : null)];
        }
        return ['confirmed' => ! in_array(false, array_column($out, 'confirmed'), true), 'windows' => $out,
            'source_game_ids' => array_values(array_unique($sourceIds)), 'window_type' => 'appearances', 'reason' => in_array(false, array_column($out, 'confirmed'), true) ? 'matching_saved_context_unavailable' : null];
    }

    /** Saved health proof must be passing and no older than the persisted source it certifies. */
    public function proof(Collection $rows, string $dataset, bool $tierOne, array &$issues): bool
    {
        $owner = $tierOne ? app(NhlTierOneHealth::class) : app(NhlTierTwoFactHealth::class);
        $table = match ($dataset) {
            'pbp' => 'play_by_plays', 'schedule' => 'nhl_games', 'shot_facts' => 'nhl_shot_attempts_facts', default => 'nhl_game_summaries'
        };
        $fresh = DB::table($table)->whereIn('nhl_game_id', $rows->pluck('nhl_game_id'))->groupBy('nhl_game_id')
            ->selectRaw('nhl_game_id, MAX(updated_at) as newest')->pluck('newest', 'nhl_game_id');
        $valid = true;
        foreach ($rows->groupBy('season_id') as $season => $games) {
            $checks = $owner->cache()->get($owner->key((string) $season, 2), []);
            foreach ($games as $game) {
                $check = $checks['rows'][$game->nhl_game_id][$tierOne ? 'sources' : $dataset] ?? [];
                if ($tierOne) {
                    $check = $check[$dataset] ?? [];
                }
                $ok = ($check['coverage'] ?? '') === 'complete' && ($check['quality'] ?? '') === 'pass'
                    && isset($check['checked_at'], $fresh[$game->nhl_game_id])
                    && CarbonImmutable::parse($check['checked_at'])->gte(CarbonImmutable::parse($fresh[$game->nhl_game_id], 'UTC'));
                if (! $ok) {
                    $valid = false;
                    $issues[] = ['game_id' => (int) $game->nhl_game_id, 'dataset' => $dataset, 'tier' => $tierOne ? 1 : 2,
                        'reason' => 'source_checks_incomplete_or_stale'];
                }
            }
        }
        return $valid;
    }

    /** Team opportunity rates use the earlier current season, never include the recent three in their baseline. */
    public function teamSpecialTeams(object $game, int $teamId, CarbonImmutable $cutoff, array &$issues): array
    {
        $games = DB::table('nhl_games')->where('season_id', $game->season_id)->where('game_type', 2)
            ->whereIn('game_state', ['OFF', 'FINAL'])->where('start_time_utc', '<', $cutoff)
            ->where(fn ($q) => $q->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId))
            ->orderByDesc('start_time_utc')->orderByDesc('nhl_game_id')->get();
        $recent = $games->take(3);
        $earlier = $games->slice(3);
        $measure = function (Collection $rows) use ($teamId): array {
            $pp = $ppg = $pk = $pga = $scoringGames = $missing = 0;
            foreach ($rows as $r) {
                $side = (int) $r->home_team_id === $teamId ? 'home' : 'away';
                $opponent = $side === 'home' ? 'away' : 'home';
                $fields = [$side.'_pp_goals', $side.'_pp_opportunities', $opponent.'_pp_goals', $opponent.'_pp_opportunities'];
                $bad = collect($fields)->contains(fn ($f): bool => $r->{$f} === null || $r->{$f} < 0)
                    || $r->{$side.'_pp_goals'} > $r->{$side.'_pp_opportunities'} || $r->{$opponent.'_pp_goals'} > $r->{$opponent.'_pp_opportunities'};
                $missing += (int) $bad;
                $pp += (int) $r->{$side.'_pp_opportunities'};
                $ppg += (int) $r->{$side.'_pp_goals'};
                $pk += (int) $r->{$opponent.'_pp_opportunities'};
                $pga += (int) $r->{$opponent.'_pp_goals'};
                $scoringGames += (int) ($r->{$side.'_pp_goals'} > 0);
            }
            return ['games' => $rows->count(), 'pp_goals' => $ppg, 'pp_opportunities' => $pp, 'sh_opportunities' => $pk,
                'pp_goals_against' => $pga, 'pp_scoring_games' => $scoringGames, 'missing_games' => $missing,
                'pp_pct' => $pp > 0 && $missing === 0 ? round(100 * $ppg / $pp, 6) : null,
                'pk_pct' => $pk > 0 && $missing === 0 ? round(100 * (1 - $pga / $pk), 6) : null,
                'sh_opportunities_per_game' => $rows->isNotEmpty() && $missing === 0 ? round($pk / $rows->count(), 6) : null];
        };
        $a = $measure($recent);
        $b = $measure($earlier);
        $enough = $a['games'] === 3 && $b['games'] >= 10 && $a['missing_games'] === 0 && $b['missing_games'] === 0;
        $proof = $this->proof($games, 'schedule', true, $issues);
        $ppDelta = $a['pp_pct'] !== null && $b['pp_pct'] !== null ? $a['pp_pct'] - $b['pp_pct'] : null;
        $pkDelta = $a['pk_pct'] !== null && $b['pk_pct'] !== null ? $a['pk_pct'] - $b['pk_pct'] : null;
        return ['confirmed' => $proof && $a['missing_games'] === 0 && $b['missing_games'] === 0,
            'team_id' => $teamId, 'recent' => $a, 'baseline' => $b, 'window' => 'last_3_team_games',
            'pp_percentage_point_change' => $ppDelta, 'pk_percentage_point_change' => $pkDelta,
            'hot_pp' => $enough && $ppDelta !== null && $ppDelta >= 5 && $a['pp_opportunities'] >= 6 && $a['pp_scoring_games'] >= 2,
            'cold_pk' => $enough && $pkDelta !== null && $pkDelta <= -5 && $a['sh_opportunities'] >= 6,
            'penalty_pressure' => $enough && ($a['sh_opportunities_per_game'] >= 4
                || $a['sh_opportunities_per_game'] >= $b['sh_opportunities_per_game'] + 1),
            'reason' => ! $proof ? 'source_checks_unavailable' : (! $enough ? 'insufficient_sample' : null),
            'source_game_ids' => $games->pluck('nhl_game_id')->map('intval')->all()];
    }

    /** Verified provider biography only; first observed local game never becomes a career debut. */
    public function calendar(?object $player, object $game, CarbonImmutable $cutoff): array
    {
        $identity = $player === null ? null : DB::table('player_external_identities')->where('player_id', $player->id)
            ->where('provider', 'nhl')->where('provider_player_id', (string) $player->nhl_id)
            ->where('updated_at', '<=', $cutoff)->first(['id', 'raw_payload', 'updated_at']);
        $raw = json_decode($identity?->raw_payload ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $dob = $raw['birthDate'] ?? null;
        $validDob = $this->validDate($dob) && $dob < $game->game_date;
        $birthday = $validDob && substr($dob, 5) === substr($game->game_date, 5);
        $city = $raw['birthCity']['default'] ?? null;
        $country = $raw['birthCountry'] ?? null;
        $city = is_string($city) && trim($city) !== '' ? $city : null;
        $country = is_string($country) && trim($country) !== '' ? $country : null;
        $debut = $raw['nhlDebutDate'] ?? null;
        $validDebut = $this->validDate($debut) && $debut < $game->game_date;
        return ['confirmed' => true, 'birthday' => $validDob ? $birthday : null,
            'birthday_age' => $birthday ? (int) substr($game->game_date, 0, 4) - (int) substr($dob, 0, 4) : null,
            'hometown' => is_string($city) && $city !== '' ? $city : null,
            'birth_country' => is_string($country) && $country !== '' ? $country : null,
            'debut_anniversary' => $validDebut ? substr($debut, 5) === substr($game->game_date, 5) : null,
            'debut_date' => $validDebut ? $debut : null,
            'hometown_game' => null, 'home_country_game' => null,
            'evidence' => $identity === null ? [] : ['source' => 'nhl_player_landing', 'identity_id' => (int) $identity->id,
                'observed_at' => $identity->updated_at],
            'unavailable' => array_filter(['birthday' => ! $validDob ? 'verified_birthdate_unavailable' : null,
                'hometown' => empty($city) ? 'verified_hometown_unavailable' : null,
                'birth_country' => empty($country) ? 'verified_country_unavailable' : null,
                'anniversary' => ! $validDebut ? 'verified_anniversary_unavailable' : null,
                'venue_connection' => 'verified_venue_location_unavailable'])];
    }

    /** Reject impossible provider calendar dates rather than normalize them to a different day. */
    private function validDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /** Lineup evidence describes selection and role; estimates and missing injury reports are not clearance. */
    public function availability(object $row, object $game, array $admission, ?object $player, CarbonImmutable $cutoff): array
    {
        $current = $admission['current'] ?? [];
        $previous = $admission['previous'] ?? null;
        $selected = ! in_array($current['lineup_role'] ?? 'unknown', ['scratch', 'not_selected', 'unknown'], true);
        $injury = DB::table('nhl_player_injury_observations')->where('nhl_player_id', $row->nhl_player_id)
            ->where('fetched_at', '<=', $cutoff)->orderByDesc('fetched_at')->orderByDesc('id')->first();
        $supportedOut = $injury !== null && $injury->availability === 'out'
            && in_array($injury->evidence_level, ['reported', 'corroborated', 'confirmed_unavailable'], true);
        $priorOut = DB::table('nhl_player_injury_observations')->where('nhl_player_id', $row->nhl_player_id)
            ->where('availability', 'out')->whereIn('evidence_level', ['reported', 'corroborated', 'confirmed_unavailable'])
            ->where('fetched_at', '<=', $cutoff)->orderByDesc('fetched_at')->orderByDesc('id')->first(['id', 'fetched_at']);
        $alreadyReturned = $priorOut !== null && DB::table('nhl_game_summaries as s')->join('nhl_games as g', 'g.nhl_game_id', '=', 's.nhl_game_id')
            ->where('s.nhl_player_id', $row->nhl_player_id)->where('s.toi', '>', 0)->where('g.game_type', 2)
            ->whereIn('g.game_state', ['OFF', 'FINAL'])->where('g.start_time_utc', '>', $priorOut->fetched_at)
            ->where('g.start_time_utc', '<', $cutoff)->exists();
        $lineupConfirmed = in_array($current['evidence_status'] ?? '', ['official', 'confirmed', 'confirmed_available'], true);
        $return = $injury === null ? 'unknown' : ($priorOut === null || $alreadyReturned ? 'not_returning' : ($selected && ! $supportedOut ? ($lineupConfirmed ? 'confirmed' : 'expected')
            : (($previous !== null && ! in_array($previous['lineup_role'], ['scratch', 'not_selected', 'unknown'], true)) ? 'withdrawn' : 'unavailable')));
        $trade = $player === null ? null : DB::table('nhl_player_transactions')->where('player_id', $player->id)
            ->where('transaction_type', 'trade')->where('transaction_date', '<=', $cutoff->toDateString())
            ->where('transaction_date', '>=', substr($game->season_id, 0, 4).'-09-01')->where('created_at', '<=', $cutoff)
            ->orderByDesc('transaction_date')->orderByDesc('id')->first(['id', 'transaction_date', 'from_team', 'to_team', 'source']);
        $changed = $previous !== null && collect(['lineup_role', 'line_key', 'power_play_unit', 'penalty_kill_unit'])
            ->contains(fn ($key): bool => ($previous[$key] ?? null) !== ($current[$key] ?? null));
        return ['confirmed' => true, 'selection' => $current['lineup_role'] ?? 'unknown', 'old_role' => $previous,
            'new_role' => $current, 'role_changed' => $changed, 'return_status' => $return,
            'displaced_player_ids' => $admission['displaced_player_ids'] ?? [],
            'affected_stats' => ['toi', 'ev_share', 'pp_share', 'sat', 'sog', 'g'],
            'evidence_state' => $lineupConfirmed ? 'confirmed' : 'projected',
            'injury_evidence' => $injury === null ? null : ['prior_out_observation_id' => $priorOut?->id, 'observation_id' => (int) $injury->id,
                'availability' => $injury->availability, 'evidence_level' => $injury->evidence_level, 'observed_at' => $injury->fetched_at],
            'trade' => $trade === null ? null : (array) $trade,
            'reason' => ($current['lineup_role'] ?? 'unknown') === 'unknown' ? 'lineup_evidence_unavailable' : null];
    }

    /** GSAx stays tied to a declared score model; incomplete scoring never becomes zero expected goals. */
    public function goalieExpectations(object $row, Collection $selected, array $windows, Collection $history, Collection $season, array $definition, array &$issues): array
    {
        $model = DB::table('nhl_expected_goals_models')->where('prediction_target', 'goal')->where('status', 'published')->whereNotNull('published_at')->where('published_at', '<=', $row->source_cutoff_at)
            ->orderByDesc('id')->first(['id', 'feature_config']);
        if ($model === null || $selected->isEmpty()) {
            return ['comparisons' => [], 'model_id' => $model?->id, 'reason' => 'scored_goal_model_unavailable'];
        }
        $stats = app(NhlStatsDashboardPayload::class);
        $ids = $selected->pluck('nhl_game_id')->all();
        $scores = DB::table('nhl_shot_attempts_facts as f')->whereIn('f.nhl_game_id', $ids)->where('f.goalie_player_id', $row->nhl_player_id)
            ->where('f.is_shot_attempt', true)->where(fn ($q) => $q->whereNull('f.period_type')->orWhere('f.period_type', '<>', 'SO'))
            ->where(fn ($q) => $q->whereNull('f.is_empty_net')->orWhere('f.is_empty_net', false))
            ->join('nhl_expected_goals_models as m', fn ($join) => $join->where('m.id', $model->id))
            ->leftJoinSub($stats->scoredGoalPredictions((int) $model->id, $ids), 'p', fn ($join) => $join
                ->on('p.shot_attempt_fact_id', '=', 'f.id')->where('p.expected_goals_model_id', $model->id))
            ->groupBy('f.nhl_game_id')->selectRaw('f.nhl_game_id, COUNT(*) as attempts, COUNT(p.xg) as scored,
                SUM(CASE WHEN f.is_shot_on_goal THEN 1 ELSE 0 END) as sa, SUM(CASE WHEN f.is_goal THEN 1 ELSE 0 END) as ga,
                SUM('.$stats->historicalGoalExpectation().') as xga')->get()->keyBy('nhl_game_id');
        $annotate = function (Collection $rows) use ($scores): Collection {
            return $rows->map(function ($r) use ($scores): object {
                $copy = clone $r;
                $score = $scores->get($r->nhl_game_id);
                $copy->gsax = $score !== null && (int) $score->attempts === (int) $score->scored
                    && (int) $score->sa === (int) $r->sa && (int) $score->ga === (int) $r->ga ? (float) $score->xga - (int) $r->ga : null;
                return $copy;
            });
        };
        $proof = $this->proof($selected, 'shot_facts', false, $issues);
        $a = $this->signedSample($annotate($history));
        $b = $this->signedSample($annotate($season));
        $out = [];
        $complete = $proof;
        foreach ($windows as $key => $rows) {
            $recent = $this->signedSample($annotate($rows));
            $base = app(NhlPlayerPregameTrends::class)->blend($a, $b, $definition);
            $complete = $complete && $recent['missing_games'] === 0;
            $out[] = ['window' => $key, 'metric' => 'gsax', 'unit' => 'goals_saved_above_expected_per_appearance',
                'recent' => $recent['value'], 'baseline' => $base,
                'signed_change' => $recent['value'] !== null && $base !== null ? $recent['value'] - $base : null,
                'sample' => $recent, 'historical_sample' => $a, 'season_sample' => $b];
        }
        return ['confirmed' => $complete && ($definition['historical_weight'] == 0 || $a['missing_games'] === 0)
                && ($definition['season_weight'] == 0 || $b['missing_games'] === 0),
            'model_id' => (int) $model->id, 'comparisons' => $out,
            'reason' => ! $proof ? 'source_checks_unavailable' : (! $complete || $a['missing_games'] > 0 || $b['missing_games'] > 0 ? 'incomplete_scored_history' : null)];
    }

    /** Negative GSAx is a valid value, unlike a negative count. */
    private function signedSample(Collection $rows): array
    {
        $missing = $rows->filter(fn ($r): bool => ! isset($r->gsax) || ! is_numeric($r->gsax) || ! is_finite((float) $r->gsax))->count();
        return ['games' => $rows->count(), 'missing_games' => $missing,
            'value' => $rows->isNotEmpty() && $missing === 0 ? round($rows->sum('gsax') / $rows->count(), 6) : null];
    }

    /** Publish stable category keys from the latest saved cohort; never compute facts on a partner read. */
    public function publish(int $gameId): void
    {
        $registry = app(NhlResearchFacts::class);
        if (! $registry->available()) {
            return;
        }
        $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)->where('producer', self::PRODUCER)->first();
        $rows = app(NhlPlayerPregameTrends::class)->inspect($gameId, self::VERSION);
        if ($rows['cutoff'] === null || ($scope?->data_cutoff_at !== null
            && CarbonImmutable::parse($scope->data_cutoff_at)->gt(CarbonImmutable::parse($rows['cutoff'])))) {
            return;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(['game_date']);
        $facts = $sources = $teams = [];
        $complete = count($rows['players']) > 0 && count($rows['players']) === $rows['expected_players'];
        foreach ($rows['players'] as $player) {
            $p = $player['payload'];
            $sources[] = [$player['id'], $player['generation'], $player['status']];
            if (($p['version'] ?? null) !== self::VERSION || ! is_array($p['categories'] ?? null)
                || ! isset($p['baseline']) || ($p['player_id'] ?? null) !== $player['player_id'] || ($p['team_id'] ?? null) !== $player['team_id']) {
                $complete = false;
                continue;
            }
            $complete = $complete && $player['status'] === 'complete' && ($p['complete'] ?? false);
            if (! in_array($player['status'], ['complete', 'partial'], true)) {
                continue;
            }
            $sources[] = hash('sha256', json_encode($p, JSON_THROW_ON_ERROR));
            foreach ($p['categories'] ?? [] as $category => $data) {
                if (! in_array($category, ['production', 'shot_volume', 'streaks', 'goalies', 'availability', 'calendar', 'special_teams'], true)
                    || ($data['confirmed'] ?? false) !== true) {
                    continue;
                }
                if ($category === 'special_teams') {
                    $teams[$player['team_id']] = $data;
                    $subject = 'team';
                    $subjectId = $player['team_id'];
                } else {
                    $subject = 'player';
                    $subjectId = $player['player_id'];
                }
                $facts[] = ['fact_key' => $subject.':'.$subjectId.':'.$category, 'kind' => 'pregame_'.$category,
                    'subject_type' => $subject, 'nhl_subject_id' => $subjectId,
                    'state' => $category === 'availability' ? $data['evidence_state'] : 'confirmed',
                    'data' => ['category' => $category, 'game_date' => $game->game_date, 'team_id' => $player['team_id'],
                        'player_name' => $subject === 'player' ? $player['name'] : null, 'baseline_definition' => $p['baseline'],
                        'cutoff_at' => CarbonImmutable::parse($rows['cutoff'])->toIso8601String(), ...$data]];
            }
        }
        foreach ($teams as $teamId => $team) {
            foreach ($teams as $opponentId => $opponent) {
                if ($teamId === $opponentId) {
                    continue;
                }
                // Publish an evaluated matchup value even when false so a former story is explicitly superseded.
                $facts[] = ['fact_key' => 'team:'.$teamId.':special_teams_matchup', 'kind' => 'special_teams_matchup',
                    'subject_type' => 'team', 'nhl_subject_id' => (int) $teamId, 'state' => 'confirmed',
                    'data' => ['category' => 'special_teams_matchup', 'game_date' => $game->game_date,
                        'team_id' => (int) $teamId, 'opponent_team_id' => (int) $opponentId,
                        'qualifies' => $team['hot_pp'] && $opponent['cold_pk'] && $opponent['penalty_pressure'],
                        'power_play' => $team, 'opponent_penalty_kill' => $opponent]];
            }
        }
        $publication = $registry->publish($gameId, self::PRODUCER, (int) ($scope?->generation ?? 0), [
            'status' => $complete ? 'complete' : 'partial', 'source_version' => hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR)),
            'rule_version' => self::VERSION, 'data_cutoff_at' => CarbonImmutable::parse($rows['cutoff'])->toIso8601String(), 'facts' => $facts]);
        if (! $publication['replayed']) {
            DB::afterCommit(fn () => app(NhlDashboardTrendCards::class)->request());
        }
        app(NhlPlayerPregameTrends::class)->notifyPublicPregame($gameId);
    }
}
