<?php

declare(strict_types=1);

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Model-independent season milestones over verified saved counting statistics. */
class NhlPlayerPregameMilestones
{
    public const VERSION = 'player_milestones_v1';
    public const PRODUCER = 'player_milestones';
    public const SKATERS = ['g', 'a', 'pts', 'h', 'b', 'ppp'];
    public const GOALIES = ['wins', 'so', 'gp', 'sv'];

    /** Observe only schedule, participant coverage and this player's counting evidence. */
    public function supportIdentity(object $row): string
    {
        return $this->inputs($row)['identity'];
    }

    /** Calculate once for matching player/season/cutoff/source evidence, not once per upcoming opponent. */
    public function calculate(object $row): array
    {
        $input = $this->inputs($row);
        $key = 'nhl:pregame:milestone-totals:v1:'.$input['identity'];
        $totals = Cache::remember($key, 86400, fn (): array => $this->totals($input));
        $metrics = $input['goalie'] ? self::GOALIES : self::SKATERS;
        $current = $totals[$input['season']] ?? $this->emptySeason($metrics, 'season_schedule_unavailable');
        $previousSeason = (string) ((int) $input['season'] - 10001);
        $items = $comparisons = [];
        foreach ($metrics as $metric) {
            $value = $current['metrics'][$metric];
            $prior = $totals[$previousSeason]['metrics'][$metric] ?? ['confirmed' => false, 'total' => null, 'games' => 0, 'reason' => 'season_schedule_unavailable'];
            if ($prior['confirmed'] && $prior['games'] === 0) {
                $prior = [...$prior, 'confirmed' => false, 'total' => null, 'previous_total' => null, 'reason' => 'no_prior_appearances'];
            }
            $best = [];
            foreach ($totals as $season => $sample) {
                if ((string) $season < $input['season'] && $sample['metrics'][$metric]['confirmed'] && $sample['metrics'][$metric]['games'] > 0) {
                    $best[(string) $season] = $sample['metrics'][$metric]['total'];
                }
            }
            $comparisons[$metric] = ['current' => $value, 'last_season' => ['season_id' => $previousSeason, ...$prior],
                'best_verified' => ['total' => $best === [] ? null : max($best), 'season_ids' => array_map('strval', array_keys($best)),
                    'best_season_ids' => $best === [] ? [] : array_map('strval', array_keys($best, max($best))),
                    'unverified_season_ids' => array_values(array_filter($input['seasons'], fn ($s): bool => $s < $input['season'] && ! ($totals[$s]['metrics'][$metric]['confirmed'] ?? false))),
                    'scope' => 'verified_stored_seasons_not_career']];
            if (! $value['confirmed']) {
                continue;
            }
            $step = $input['goalie'] ? (in_array($metric, ['wins', 'so'], true) ? 5 : null) : 10;
            if ($step !== null) {
                foreach ($this->targets($value['previous_total'], $value['total'], $step, $input['goalie'] ? 1 : 2) as $target) {
                    $items[] = $this->item((int) $row->nhl_player_id, $input['season'], $metric, $target, 'season_total', [], $value);
                }
            }
            $distance = $input['goalie'] ? 1 : 3;
            if ($prior['confirmed'] && $prior['games'] > 0) {
                $items = [...$items, ...$this->highs((int) $row->nhl_player_id, $input['season'], $metric, (int) $prior['total'], 'last_season', [$previousSeason], $value, $distance)];
            }
            if ($best !== []) {
                $items = [...$items, ...$this->highs((int) $row->nhl_player_id, $input['season'], $metric, (int) max($best), 'best_verified_seasons', array_keys($best), $value, $distance)];
            }
        }
        $career = app(NhlPlayerCareerMilestones::class)->combine($input['career'], $current, (int) $row->nhl_player_id, $input['season'], $input['goalie'], $input['cutoff']);
        $items = [...$items, ...$career['milestones']];
        unset($career['milestones']);
        $issues = [];
        foreach ($totals as $sample) {
            $issues = [...$issues, ...$sample['issues']];
        }
        $issues = array_values(array_unique($issues, SORT_REGULAR));
        return ['version' => self::VERSION, 'admission' => json_decode($row->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['admission'] ?? [], 'player_id' => (int) $row->nhl_player_id, 'team_id' => (int) $row->team_id,
            'position' => $input['position'], 'position_group' => $input['position_group'], 'season_id' => $input['season'], 'cutoff_at' => $input['cutoff'], 'comparisons' => $comparisons, 'career' => $career, 'milestones' => $items,
            'source_issues' => array_slice($issues, 0, 50), 'source_issue_count' => count($issues),
            'source_game_ids' => $input['source_game_ids'], 'source_identity' => [], 'support_identity' => $input['identity'],
            'complete' => collect($current['metrics'])->only($metrics)->every(fn ($m): bool => $m['confirmed']) && $issues === [],
            'limits' => ['game_type' => 2, 'model_independent' => true, 'prediction_dependency' => false,
                'history_scope' => 'verified_stored_seasons_not_career', 'participant_coverage_scope' => 'stored_season_schedule', 'historical_knowledge' => 'corrected_stored_history',
                'history_truncated' => $input['truncated'], 'achievement_window' => 'latest_completed_appearance', 'career_rule_version' => NhlPlayerCareerMilestones::VERSION, 'career_coverage_independent' => true]];
    }

    /** Positive round targets nearby or crossed in the latest completed appearance. */
    public function targets(int $previous, int $current, int $step, int $distance): array
    {
        $targets = [];
        // One game cannot legitimately cross an unbounded number of season milestones.
        if ($current < $previous || $current - $previous > 100) {
            return [];
        }
        for ($target = (intdiv($previous, $step) + 1) * $step; $target <= $current; $target += $step) {
            $targets[] = $target;
        }
        $next = (intdiv($current, $step) + 1) * $step;
        if ($next - $current <= $distance) {
            $targets[] = $next;
        }
        return $targets;
    }

    /** Tying and passing a prior-season high are distinct logical occurrences. */
    private function highs(int $player, string $season, string $metric, int $high, string $scope, array $references, array $value, int $distance): array
    {
        $out = [];
        foreach (['match' => $high, 'pass' => $high + 1] as $action => $target) {
            if ($target <= 0) {
                continue;
            }
            $crossed = $value['previous_total'] < $target && $value['total'] >= $target;
            if ($crossed || ($target > $value['total'] && $target - $value['total'] <= $distance)) {
                $out[] = $this->item($player, $season, $metric, $target, $scope, $references, $value, $action);
            }
        }
        return $out;
    }

    /** A semantic identifier is shared across game appearances; game-scoped registry IDs remain independent. */
    private function item(int $player, string $season, string $metric, int $target, string $scope, array $references, array $value, ?string $action = null): array
    {
        $references = array_map('strval', $references);
        sort($references);
        return ['milestone_id' => implode(':', ['nhl', $player, 2, $season, $metric, $scope, $action ?? 'round', $scope === 'last_season' ? implode('-', $references) : '', $target]),
            'metric' => $metric, 'scope' => $scope, 'reference_season_ids' => $references, 'action' => $action,
            'target' => $target, 'current_total' => $value['total'], 'previous_total' => $value['previous_total'],
            'distance' => max(0, $target - $value['total']),
            'status' => $value['total'] < $target ? 'approaching' : ($value['total'] === $target ? 'reached' : 'passed'),
            'trigger_game_id' => $value['total'] >= $target ? $value['latest_game_id'] : null];
    }

    /** Read bounded evidence without any attempt, shift, bucket, model or Pregame-history query. */
    private function inputs(object $row): array
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $row->nhl_game_id)->first(['season_id', 'game_type']);
        if ($game === null || (int) $game->game_type !== 2) {
            throw new \DomainException('Milestones require a regular-season target game.');
        }
        $boundary = CarbonImmutable::parse($row->source_cutoff_at, 'UTC')->utc();
        if ($boundary->isFuture()) {
            throw new \DomainException('Milestone cutoff cannot be in the future.');
        }
        $cutoff = $boundary->toIso8601String();
        $seasons = DB::table('nhl_games')->where('game_type', 2)->where('season_id', '<=', $game->season_id)->distinct()
            ->orderByDesc('season_id')->limit(26)->pluck('season_id')->map('strval')->all();
        $truncated = count($seasons) > 25;
        $seasons = array_slice($seasons, 0, 25);
        $receipts = [];
        foreach ($seasons as $season) {
            $receipts[$season] = $this->seasonReceipt($season, $cutoff, (string) $game->season_id);
        }
        $ids = collect($receipts)->flatMap(fn ($r): array => array_keys($r['games']))->values()->all();
        $boxes = DB::table('nhl_boxscores')->where('nhl_player_id', $row->nhl_player_id)->whereIn('nhl_game_id', $ids)
            ->orderBy('nhl_game_id')->get(['nhl_game_id', 'nhl_team_id', 'position', 'toi_seconds', 'goals', 'assists', 'points', 'hits', 'blocks',
                'power_play_goals', 'power_play_assists', 'sog', 'saves', 'goals_against', 'shots_against', 'updated_at'])->keyBy('nhl_game_id');
        $summaries = DB::table('nhl_game_summaries')->where('nhl_player_id', $row->nhl_player_id)->whereIn('nhl_game_id', $ids)
            ->orderBy('nhl_game_id')->get(['nhl_game_id', 'nhl_team_id', 'toi', 'g', 'a', 'pts', 'h', 'b', 'ppp', 'sog', 'sv', 'so', 'goalie_decision', 'updated_at'])->keyBy('nhl_game_id');
        $player = DB::table('players')->where('nhl_id', $row->nhl_player_id)->first(['position', 'pos_type', 'is_goalie']);
        $goalie = ($player?->position === 'G') || (bool) $player?->is_goalie;
        $career = app(NhlPlayerCareerMilestones::class)->evidence((int) $row->nhl_player_id, (string) $game->season_id, $goalie);
        $identity = hash('sha256', json_encode([self::VERSION, NhlPlayerCareerMilestones::VERSION, $career['identity'], (int) $row->nhl_player_id, (string) $game->season_id, $cutoff, $goalie, $player?->position, $player?->pos_type,
            array_map(fn ($r): string => $r['identity'], $receipts), $boxes->all(), $summaries->all()], JSON_THROW_ON_ERROR));
        return ['identity' => $identity, 'career' => $career, 'season' => (string) $game->season_id, 'cutoff' => $cutoff, 'seasons' => $seasons,
            'receipts' => $receipts, 'boxes' => $boxes, 'summaries' => $summaries, 'goalie' => $goalie, 'position' => $player?->position,
            'position_group' => $goalie ? 'G' : (in_array($player?->pos_type, ['F', 'D'], true) ? $player->pos_type : ($player?->position === 'D' ? 'D' : 'F')),
            'source_game_ids' => $boxes->keys()->merge($summaries->keys())->unique()->map('intval')->values()->all(), 'truncated' => $truncated];
    }

    /** Shared roster/season coverage proof; unrelated quality failures are not statistic dependencies. */
    private function seasonReceipt(string $season, string $cutoff, string $currentSeason): array
    {
        $all = DB::table('nhl_games')->where('season_id', $season)->where('game_type', 2)->orderBy('nhl_game_id')
            ->get(['nhl_game_id', 'game_date', 'game_state', 'start_time_utc', 'home_team_id', 'away_team_id', 'home_team_score', 'away_team_score', 'period_type', 'game_outcome']);
        $games = $all->filter(fn ($g): bool => ! in_array($g->game_state, ['PPD', 'CNCL'], true)
            && (in_array($g->game_state, ['OFF', 'FINAL'], true) || $g->game_date < substr($cutoff, 0, 10))
            && ($g->start_time_utc === null ? $g->game_date < substr($cutoff, 0, 10) : CarbonImmutable::parse($g->start_time_utc, 'UTC')->lt(CarbonImmutable::parse($cutoff))));
        $footprint = DB::table('nhl_boxscores')->whereIn('nhl_game_id', $games->pluck('nhl_game_id'))
            ->groupBy('nhl_game_id', 'nhl_team_id')->selectRaw('nhl_game_id, nhl_team_id, COUNT(*) AS records, MAX(updated_at) AS newest, SUM(goals) AS goals')->get()->groupBy('nhl_game_id');
        $owner = app(NhlTierOneHealth::class);
        $checks = $owner->cache()->get($owner->key($season, 2), [])['rows'] ?? [];
        $issues = $proof = [];
        foreach ($games as $g) {
            $check = $checks[$g->nhl_game_id]['sources']['boxscore'] ?? [];
            $newest = $footprint->get($g->nhl_game_id, collect())->max('newest');
            $valid = ($check['coverage'] ?? '') === 'complete' && in_array($check['quality'] ?? '', ['pass', 'fail'], true) && ($check['unchecked'] ?? []) === []
                && isset($check['checked_at'], $check['records'], $newest)
                && (int) $check['records'] === (int) $footprint->get($g->nhl_game_id, collect())->sum('records') && CarbonImmutable::parse($check['checked_at'])->gte(CarbonImmutable::parse($newest, 'UTC'));
            $reason = ! in_array($g->game_state, ['OFF', 'FINAL'], true) || $g->start_time_utc === null || (int) $g->home_team_id <= 0 || (int) $g->away_team_id <= 0 || $g->home_team_id === $g->away_team_id ? 'completed_schedule_unverified'
                : (! $valid ? 'participant_coverage_unverified' : null);
            if ($reason !== null) {
                $issues[] = ['tier' => 1, 'dataset' => $reason === 'completed_schedule_unverified' ? 'schedule' : 'boxscore', 'game_id' => (int) $g->nhl_game_id, 'reason' => $reason];
            }
            $proof[$g->nhl_game_id] = ['valid' => $reason === null];
        }
        $closed = $season === $currentSeason || ! $all->contains(fn ($g): bool => ! in_array($g->game_state, ['OFF', 'FINAL', 'PPD', 'CNCL'], true));
        $out = ['games' => $games->keyBy('nhl_game_id')->all(), 'footprint' => $footprint->all(), 'proof' => $proof,
            'issues' => $issues, 'closed' => $closed, 'unfinished_game_id' => $all->first(fn ($g): bool => ! in_array($g->game_state, ['OFF', 'FINAL', 'PPD', 'CNCL'], true))?->nhl_game_id, 'present' => $all->isNotEmpty()];
        $out['identity'] = hash('sha256', json_encode([$out, $cutoff], JSON_THROW_ON_ERROR));
        return $out;
    }

    /** Confirm each statistic independently against matching imported player rows. */
    private function totals(array $input): array
    {
        $metrics = $input['goalie'] ? self::GOALIES : self::SKATERS;
        $out = [];
        foreach ($input['receipts'] as $season => $receipt) {
            $seasonMetrics = ! $input['goalie'] && (string) $season === $input['season'] ? [...$metrics, 'gp', 'sog'] : $metrics;
            $sample = $this->emptySeason($seasonMetrics, 'no_prior_appearances');
            $ids = array_keys($receipt['games']);
            $boxes = $input['boxes']->only($ids);
            $summaries = $input['summaries']->only($ids);
            $appearances = $boxes->filter(fn ($b): bool => $b->toi_seconds > 0)->sortBy(fn ($b): string => $receipt['games'][$b->nhl_game_id]->start_time_utc.':'.$b->nhl_game_id);
            foreach ($seasonMetrics as $metric) {
                $missing = $receipt['issues'];
                $values = [];
                if (! $receipt['closed']) {
                    $missing[] = ['tier' => 1, 'dataset' => 'schedule', 'game_id' => $receipt['unfinished_game_id'], 'reason' => 'prior_season_not_finished'];
                }
                foreach ($summaries as $id => $s) {
                    if ($s->toi > 0 && (! isset($boxes[$id]) || $boxes[$id]->toi_seconds === null || $boxes[$id]->toi_seconds <= 0)) {
                        $missing[] = ['tier' => 1, 'dataset' => 'boxscore', 'game_id' => (int) $id, 'reason' => isset($boxes[$id]) ? 'participant_time_conflicting' : 'participant_boxscore_missing'];
                    }
                }
                foreach ($boxes as $id => $box) {
                    if ($box->toi_seconds === null || $box->toi_seconds < 0
                        || ($box->toi_seconds == 0 && ($box->goals > 0 || $box->assists > 0 || $box->points > 0 || $box->saves > 0))) {
                        $missing[] = ['tier' => 1, 'dataset' => 'boxscore', 'game_id' => (int) $id, 'reason' => 'participant_time_conflicting'];
                    }
                }
                foreach ($appearances as $id => $box) {
                    $summary = $summaries->get($id);
                    $g = $receipt['games'][$id];
                    $v = $this->value($metric, $box, $summary, $g, $receipt['footprint'][$id] ?? collect());
                    if ($v === null || $v > 100) {
                        $missing[] = ['tier' => 2, 'dataset' => 'game_summaries', 'game_id' => (int) $id, 'reason' => 'counting_stat_missing_or_conflicting', 'metric' => $metric];
                    } else {
                        $values[$id] = $v;
                    }
                }
                $total = array_sum($values);
                $last = array_key_last($values);
                $sample['metrics'][$metric] = ['confirmed' => $missing === [], 'total' => $missing === [] ? $total : null,
                    'previous_total' => $missing === [] ? $total - ($last === null ? 0 : $values[$last]) : null,
                    'games' => $appearances->count(), 'latest_game_id' => $last, 'reason' => $missing === [] ? null : 'counting_evidence_incomplete'];
                if (in_array($metric, $metrics, true)) {
                    $sample['issues'] = [...$sample['issues'], ...$missing];
                }
            }
            $sample['issues'] = array_values(array_unique($sample['issues'], SORT_REGULAR));
            $out[(string) $season] = $sample;
        }
        return $out;
    }

    /** Validate only the requested official counting fields; never infer a goalie win from team score. */
    private function value(string $metric, object $box, ?object $s, object $game, Collection $teams): ?int
    {
        if ($s === null || (int) $s->nhl_team_id !== (int) $box->nhl_team_id || $s->toi === null || $s->toi <= 0
            || ! in_array((int) $box->nhl_team_id, [(int) $game->home_team_id, (int) $game->away_team_id], true)) {
            return null;
        }
        $field = ['g' => 'goals', 'a' => 'assists', 'pts' => 'points', 'h' => 'hits', 'b' => 'blocks', 'sog' => 'sog', 'sv' => 'saves'][$metric] ?? null;
        if ($field !== null) {
            if (! isset($box->$field, $s->$metric) || ! is_numeric($s->$metric) || ! is_numeric($box->$field) || $box->$field < 0 || (int) $s->$metric !== (int) $box->$field) {
                return null;
            }
            if (in_array($metric, ['g', 'a', 'pts'], true)) {
                if ((int) $box->points !== (int) $box->goals + (int) $box->assists) {
                    return null;
                }
                $side = (int) $box->nhl_team_id === (int) $game->home_team_id ? 'home' : 'away';
                $score = $game->{$side.'_team_score'};
                $shootout = $game->period_type === 'SO' || data_get(json_decode($game->game_outcome ?? '{}', true), 'lastPeriodType') === 'SO';
                $shootoutCredit = $shootout && $score > $game->{($side === 'home' ? 'away' : 'home').'_team_score'} ? 1 : 0;
                if ($score === null || (int) ($teams->firstWhere('nhl_team_id', $box->nhl_team_id)?->goals ?? -1) !== $score - $shootoutCredit) {
                    return null;
                }
            }
            return (int) $box->$field;
        }
        return match ($metric) {
            'ppp' => isset($s->ppp, $box->power_play_goals, $box->power_play_assists) && $box->power_play_goals >= 0 && $box->power_play_assists >= 0 && (int) $s->ppp === (int) $box->power_play_goals + (int) $box->power_play_assists
                && $box->power_play_goals <= $box->goals && $box->power_play_assists <= $box->assists ? (int) $s->ppp : null,
            'gp' => 1,
            'wins' => in_array($s->goalie_decision, ['W', 'OTW', 'SOW', 'L', 'OTL', 'SOL', 'ND'], true) ? (int) in_array($s->goalie_decision, ['W', 'OTW', 'SOW'], true) : null,
            'so' => isset($s->so, $box->goals_against) && in_array((int) $s->so, [0, 1], true) && ($s->so == 0 || $box->goals_against == 0) ? (int) $s->so : null,
            default => null,
        };
    }

    /** Missing schedule/appearances is explicit; a verified season with no appearances may total zero. */
    private function emptySeason(array $metrics, string $reason): array
    {
        return ['metrics' => array_fill_keys($metrics, ['confirmed' => false, 'total' => null, 'previous_total' => null, 'games' => 0, 'latest_game_id' => null, 'reason' => $reason]), 'issues' => []];
    }

    /** Publish saved player bundles, including explicit freshness while a replacement is pending. */
    public function publish(int $gameId): void
    {
        $registry = app(NhlResearchFacts::class);
        if (! $registry->available()) {
            return;
        }
        $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)->where('producer', self::PRODUCER)->first();
        $saved = app(NhlPlayerPregameTrends::class)->inspect($gameId, self::VERSION);
        if ($saved['cutoff'] === null || ($scope?->data_cutoff_at !== null && CarbonImmutable::parse($scope->data_cutoff_at)->gt(CarbonImmutable::parse($saved['cutoff'])))) {
            return;
        }
        $facts = $sources = [];
        $complete = $saved['players'] !== [] && count($saved['players']) === $saved['expected_players'];
        foreach ($saved['players'] as $player) {
            $p = $player['payload'];
            $complete = $complete && $player['status'] === 'complete' && ($p['complete'] ?? false);
            $sources[] = [$player['id'], $player['generation'], $player['status'], $p['support_identity'] ?? null];
            if (($p['version'] ?? '') !== self::VERSION || ($p['player_id'] ?? null) !== $player['player_id'] || ($p['team_id'] ?? null) !== $player['team_id']
                || ! is_array($p['comparisons'] ?? null) || ! is_array($p['milestones'] ?? null) || ! is_array($p['source_game_ids'] ?? null)
                || ! isset($p['season_id'], $p['cutoff_at'], $p['complete'], $p['source_issue_count'], $p['limits'])) {
                $complete = false;
                continue;
            }
            $pending = ! in_array($player['status'], ['complete', 'partial'], true);
            $facts[] = ['fact_key' => 'player:'.$player['player_id'].':milestones', 'kind' => 'player_milestones',
                'subject_type' => 'player', 'nhl_subject_id' => $player['player_id'], 'state' => 'confirmed',
                'data' => ['player_name' => $player['name'], 'team_id' => $player['team_id'], 'season_id' => $p['season_id'],
                    'position' => $p['position'] ?? null, 'position_group' => $p['position_group'] ?? null,
                    'cutoff_at' => $p['cutoff_at'], 'freshness' => $pending ? 'replacement_pending' : 'prepared',
                    'complete' => ! $pending && $p['complete'], 'comparisons' => $p['comparisons'], 'career' => $p['career'] ?? null, 'milestones' => $p['milestones'],
                    'source_game_count' => count($p['source_game_ids']), 'source_issue_count' => $p['source_issue_count'],
                    'limits' => $p['limits']]];
        }
        foreach ($facts as &$fact) {
            if (strlen(json_encode($fact['data'], JSON_THROW_ON_ERROR)) > 15000) {
                $fact['data']['milestones'] = [];
                $fact['data']['milestones_available'] = false;
                $fact['data']['reason'] = 'public_evidence_limit';
                $fact['data']['complete'] = false;
                $complete = false;
            }
        }
        unset($fact);
        $registry->publish($gameId, self::PRODUCER, (int) ($scope?->generation ?? 0), ['status' => $complete ? 'complete' : 'partial',
            'source_version' => hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR)), 'rule_version' => self::VERSION,
            'data_cutoff_at' => CarbonImmutable::parse($saved['cutoff'])->utc()->toIso8601String(), 'facts' => $facts]);
        app(NhlPlayerPregameTrends::class)->notifyPublicPregame($gameId);
    }
}
