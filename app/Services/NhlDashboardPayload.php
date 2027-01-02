<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RefreshNhlDashboardTopPlayersJob;
use App\Models\NhlGame;
use App\Models\NhlPlayerInjury;
use App\Models\NhlPlayerTransaction;
use App\Models\Player;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Assemble bounded public dashboard facts without using fantasy or prediction data. */
class NhlDashboardPayload
{
    /** Reuse the homepage's exact performer qualification and ordering without loading editorial feeds. */
    public function rankReportPerformers(Collection $rows, Collection $games): array
    {
        return $this->performers($rows, $games);
    }

    /** Inject the shared, cached NHL editorial reader. */
    public function __construct(private readonly NhlDashboardNews $news)
    {
    }

    /**
     * Return the dashboard's editorial cards and current local NHL facts.
     *
     * @param array{top_games?:int|string|null,top_start?:string|null,top_end?:string|null} $topFilters Validated public filters.
     * @return array<string,mixed>
     */
    public function build(string $query = '', array $topFilters = []): array
    {
        $slate = Carbon::now('America/Toronto');
        if ($slate->hour < 11) {
            $slate->subDay();
        }
        $date = $slate->toDateString();
        $facts = Cache::remember('nhl:dashboard:facts:v11:'.$date, 300, fn (): array => $this->facts($date));
        $stories = $this->news->feed();
        $articles = collect($stories['items']);

        $topDate = Carbon::now('America/Toronto');
        if ($topDate->hour < 3) {
            $topDate->subDay();
        }
        $filters = ['games' => (int) ($topFilters['top_games'] ?? 5),
            'start' => $topFilters['top_start'] ?? null, 'end' => $topFilters['top_end'] ?? null];
        $rawFilters = ['games' => 5, 'start' => null, 'end' => null];
        $topKey = $this->topPlayersCacheKey($topDate->toDateString(), $rawFilters);
        $top = Cache::get($topKey);
        if (! is_array($top)) {
            // Retain any already-published cards from the previous reader without recalculation.
            $top = Cache::get(str_replace(':v3:', ':v2:', $topKey));
        }
        $fresh = is_array($top) && is_int($top['prepared_epoch'] ?? null) && $top['prepared_epoch'] > now()->timestamp - 300;
        if (! $fresh) {
            $this->queueTopPlayersRefresh($topDate->toDateString(), $rawFilters);
        }
        if (! is_array($top)) {
            $top = ['date' => $topDate->toDateString(), 'last_night_date' => $facts['performance_date'], 'filters' => $filters, 'boards' => []];
        }
        $top['filters'] = $filters;
        $top['preparation_status'] = Cache::has($topKey.':error') ? 'failed' : ($fresh ? 'ready' : (empty($top['boards']) ? 'preparing' : 'refreshing'));
        $trends = app(NhlDashboardTrendCards::class)->read($topDate->toDateString(), $filters['games']);
        $top['boards']['trending'] = $trends['cards'];
        unset($trends['cards']);
        $top['trends'] = $trends;
        $hour = Carbon::now('America/Toronto')->hour;
        $top['default_tab'] = $filters['start'] !== null || isset($topFilters['top_games'])
            ? 'trending' : ($hour >= 3 && $hour < 11 ? 'last_night' : 'tonight');

        return [
            'top_players' => $top,
            ...$facts, 'featured' => $articles->take(3)->values()->all(),
            'headlines' => $articles->slice(3)->values()->all(),
            'news_unavailable' => $stories['unavailable'], 'news_updated_at' => $stories['updated_at'],
            'query' => $query, 'search' => $query !== '' ? $this->search($query, $articles) : null,
            'links' => ['news' => 'https://www.nhl.com/news',
                'line_combinations' => route('stats.units.index', ['date' => $facts['performance_date'], 'sum' => 0, 'pos' => ['F']]),
                'stats' => route('stats.index'), 'transactions' => route('transactions.index'),
                'injuries' => route('injuries.index'), 'games' => route('games.index')],
        ];
    }

    /** Stable public cache identity; source work and visitor reads share only this prepared result. */
    public function topPlayersCacheKey(string $date, array $filters): string
    {
        return 'nhl:dashboard:top-players:v3:'.$date.':'.hash('sha256', json_encode($filters));
    }

    /** Admit background preparation without waiting for a build lock or running source queries. */
    public function queueTopPlayersRefresh(?string $date = null, array $filters = ['games' => 5, 'start' => null, 'end' => null]): void
    {
        if ($date === null) {
            $at = Carbon::now('America/Toronto');
            $date = ($at->hour < 3 ? $at->subDay() : $at)->toDateString();
        }
        $key = $this->topPlayersCacheKey($date, $filters);
        if (Cache::has($key.':error') || ! Cache::add($key.':requested', true, 300)) {
            return;
        }
        try {
            RefreshNhlDashboardTopPlayersJob::dispatch($date, $filters);
        } catch (\Throwable $exception) {
            Cache::forget($key.':requested');
            $this->failTopPlayersPreparation($date, $filters);
            report($exception);
        }
    }

    /**
     * Advance one completed game's saved expectations, then atomically replace the card bundle.
     * Request handlers never call this method. Each committed page survives subsequent releases.
     *
     * @return bool Whether the complete replacement has been published.
     */
    public function advanceTopPlayersPreparation(string $date, array $filters): bool
    {
        $key = $this->topPlayersCacheKey($date, $filters);
        $work = Cache::get($key.':work');
        if (! is_array($work)) {
            $ids = $this->topPlayers($date, $filters, selectionOnly: true)['game_ids'];
            $work = ['ids' => $ids, 'cursor' => 0, 'model' => $this->topPlayerGoalModel($ids)];
            Cache::put($key.':work', $work, 86400);
            return false;
        }
        // Cursor counts completed games, not the original collection's numeric keys.
        // Normalize legacy checkpoints without dropping their committed game pages or cursor.
        if (! array_is_list($work['ids'])) {
            $work['ids'] = array_values($work['ids']);
            Cache::put($key.':work', $work, 86400);
        }
        if ($work['cursor'] < count($work['ids'])) {
            $id = $work['ids'][$work['cursor']];
            $values = DB::transaction(function () use ($id, $work): array {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement("SET LOCAL statement_timeout = '8s'");
                }
                return $work['model'] === null ? [collect(), collect()] : $this->topPlayerExpectations([$id], $work['model']);
            });
            Cache::put($key.':game:'.$id, [$values[0]->all(), $values[1]->all()], 86400);
            $work['cursor']++;
            Cache::put($key.':work', $work, 86400);
            return false;
        }
        $expected = $faced = [];
        foreach ($work['ids'] as $index => $id) {
            $page = Cache::get($key.':game:'.$id);
            if (! is_array($page)) {
                $work['cursor'] = $index;
                Cache::put($key.':work', $work, 86400);
                return false;
            }
            $expected += $page[0];
            $faced += $page[1];
        }
        $prepared = $this->topPlayers($date, $filters, expectations: [collect($expected), collect($faced)]);
        $prepared['prepared_at'] = now()->toIso8601String();
        $prepared['prepared_epoch'] = now()->timestamp;
        if (! Cache::put($key, $prepared, 86400)) {
            throw new \RuntimeException('Unable to publish prepared homepage player cards.');
        }
        Cache::forget($key.':work');
        Cache::forget($key.':requested');
        Cache::forget($key.':error');
        return true;
    }

    /** Keep successful cards on failure and cool down automatic retry admission. */
    public function failTopPlayersPreparation(string $date, array $filters): void
    {
        Cache::put($this->topPlayersCacheKey($date, $filters).':error', true, 300);
    }

    /** Share existing factual dashboard comparisons without fetching editorial feeds. */
    public function statsHighlights(): array
    {
        $key = 'nhl:stats:highlights:v1';
        $prepared = Cache::get($key);
        if (! is_array($prepared)) {
            $prepared = Cache::lock($key.':build', 240)->block(180, function () use ($key): array {
                $existing = Cache::get($key);
                if (is_array($existing)) {
                    return $existing;
                }
                $this->refreshStatsHighlights();
                return Cache::get($key);
            });
        }
        return $prepared;
    }

    /** Prepare only the trend comparisons used by Leaders, during sync or cold-cache recovery. */
    public function refreshStatsHighlights(): void
    {
        $slate = Carbon::now('America/Toronto');
        if ($slate->hour < 11) {
            $slate->subDay();
        }
        $results = $this->recentResults($slate->toDateString());
        $prepared = [
            'performance_date' => $results['performance_date'],
            'team_trends' => $this->teamTrends($results['finished'], $results['boxscores']),
            'player_trends' => $this->playerTrends($results['finished'], $results['boxscores']),
            'highlights_cache_status' => 'ready', 'highlights_prepared_at' => now()->toIso8601String(),
        ];
        if (! Cache::forever('nhl:stats:highlights:v1', $prepared)) {
            throw new \RuntimeException('Public stats highlights publication failed.');
        }
    }

    /** Cache shared facts separately from editorial feeds and request-specific searches. */
    private function facts(string $date): array
    {
        $results = $this->recentResults($date);
        $completeDay = $results['complete_day'];
        $finished = $results['finished'];
        $boxscores = $results['boxscores'];
        $performanceDate = $results['performance_date'];
        $dayBoxes = $completeDay === null ? collect() : $boxscores->whereIn('nhl_game_id', $completeDay->pluck('nhl_game_id'));

        return [
            'slate_date' => $date, 'performance_date' => $performanceDate,
            'performers' => $this->performers($dayBoxes, $completeDay ?? collect()),
            'line_combinations' => $this->lineCombinations($completeDay ?? collect()),
            'transactions' => $this->transactions(), 'injuries' => $this->injuries(),
            'team_trends' => $this->teamTrends($finished, $boxscores),
            'player_trends' => $this->playerTrends($finished, $boxscores),
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Read the shared recent results needed by homepage facts and independent trend preparation.
     *
     * @return array{complete_day:Collection|null,finished:Collection,boxscores:Collection,performance_date:string|null}
     */
    private function recentResults(string $date): array
    {
        $cutoff = Carbon::parse($date);
        $schedule = NhlGame::query()->whereBetween('game_date', [$cutoff->copy()->subDays(120)->toDateString(), $date])
            ->whereIn('game_type', [2, 3])
            ->where(fn ($query) => $query->whereNotIn('game_state', ['PPD', 'CNCL'])->orWhereNull('game_state'))
            ->orderByDesc('game_date')->orderByDesc('nhl_game_id')->limit(1500)->get();
        $completeDay = $schedule->groupBy(fn (NhlGame $game): string => $game->game_date->toDateString())
            ->first(fn (Collection $day): bool => $day->every(fn (NhlGame $game): bool => in_array($game->game_state, ['FINAL', 'OFF'], true)));
        $performanceDate = $completeDay?->first()?->game_date?->toDateString();
        $finished = $schedule->filter(fn (NhlGame $game): bool => in_array($game->game_state, ['FINAL', 'OFF'], true))
            ->where('season_id', $schedule->first()?->season_id)->values();
        $boxscores = $finished->isEmpty() ? collect() : DB::table('nhl_boxscores as b')
            ->leftJoin('players as p', 'p.nhl_id', '=', 'b.nhl_player_id')
            ->whereIn('b.nhl_game_id', $finished->pluck('nhl_game_id'))->where('b.toi_seconds', '>', 0)
            ->select(['b.*', 'p.full_name', 'p.head_shot_url'])->get();
        return ['complete_day' => $completeDay, 'finished' => $finished, 'boxscores' => $boxscores,
            'performance_date' => $performanceDate];
    }

    /** Retain every qualifying performance; fill to four real cards when fewer qualify. */
    private function performers(Collection $rows, Collection $games): array
    {
        $gsax = $this->goalieGsax($games->pluck('nhl_game_id')->all(), $rows->where('position', 'G'));
        $gamesById = $games->keyBy('nhl_game_id');
        $candidates = $rows->map(function (object $row) use ($gamesById, $gsax): array {
            $goalie = $row->position === 'G';
            $sv = $row->shots_against > 0 ? $row->saves / $row->shots_against : null;
            $savedAbove = $gsax->get($row->nhl_player_id);
            $qualified = $goalie ? ($savedAbove !== null && $savedAbove >= 1 && $sv !== null && $sv >= .920)
                : ($row->points >= 3 || $row->goals >= 2);
            $game = $gamesById->get($row->nhl_game_id);
            $side = (int) $game?->home_team_id === (int) $row->nhl_team_id ? 'home' : 'away';
            $badge = $goalie ? ($row->goals_against === 0 ? 'Shutout' : $row->saves.' saves')
                : ($row->goals >= 3 ? 'Hat trick' : ($row->goals >= 2 ? 'Multi-goal game' : $row->points.'-point night'));

            return [
                'nhl_player_id' => (int) $row->nhl_player_id, 'name' => $row->full_name ?: $row->player_name,
                'avatar' => $row->head_shot_url, 'position' => $row->position,
                'team' => $game?->{$side.'_team_abbrev'}, 'team_logo' => $game?->{$side.'_team_logo'},
                'url' => 'https://www.nhl.com/player/'.$row->nhl_player_id,
                'game_url' => route('games.show', $row->nhl_game_id), 'goalie' => $goalie,
                'goals' => (int) $row->goals, 'assists' => (int) $row->assists, 'points' => (int) $row->points,
                'saves' => (int) $row->saves, 'goals_against' => (int) $row->goals_against,
                'save_percentage' => $sv, 'gsax' => $savedAbove, 'badge' => $badge,
                'qualified' => $qualified, 'shots' => (int) $row->sog,
                // Comparable threshold multiples order qualifying performances, not predictions.
                'standout' => $goalie ? ($savedAbove ?? 0) : max($row->points / 3, $row->goals / 2),
            ];
        })->filter(fn (array $row): bool => $row['nhl_player_id'] > 0);
        $qualified = $candidates->where('qualified', true)->sortBy([
            ['standout', 'desc'], ['points', 'desc'], ['saves', 'desc'], ['nhl_player_id', 'asc'],
        ])->unique('nhl_player_id');
        $skaters = $candidates->where('goalie', false)->where('qualified', false)->sortBy([
            ['points', 'desc'], ['goals', 'desc'], ['shots', 'desc'], ['nhl_player_id', 'asc'],
        ]);
        $otherGoalies = $candidates->where('goalie', true)->where('qualified', false)->sortBy([
            ['save_percentage', 'desc'], ['saves', 'desc'], ['nhl_player_id', 'asc'],
        ]);

        return $qualified->concat($skaters)->concat($otherGoalies)->unique('nhl_player_id')->take(max(4, $qualified->count()))
            ->map(fn (array $row): array => collect($row)->except(['standout', 'shots'])->all())->values()->all();
    }

    /** Use one scored goal model and complete official SOG coverage; unavailable GSAx stays null. */
    private function goalieGsax(array $gameIds, Collection $goalies): Collection
    {
        if ($gameIds === [] || $goalies->isEmpty()) {
            return collect();
        }
        $modelId = DB::table('nhl_expected_goals_models as m')->where('m.prediction_target', 'goal')
            ->whereExists(function ($query) use ($gameIds): void {
                $query->selectRaw('1')->from('nhl_shot_attempt_predictions as p')
                    ->whereColumn('p.expected_goals_model_id', 'm.id')->whereIn('p.nhl_game_id', $gameIds)
                    ->where('p.is_scored', true)->where('p.prediction_target', 'goal');
            })->orderByDesc('m.trained_at')->orderByDesc('m.id')->value('m.id');
        if ($modelId === null) {
            return collect();
        }
        $expectations = DB::table('nhl_shot_attempts_facts as f')
            ->leftJoin('nhl_shot_attempt_predictions as p', function ($join) use ($modelId): void {
                $join->on('p.shot_attempt_fact_id', '=', 'f.id')->where('p.expected_goals_model_id', $modelId)
                    ->where('p.prediction_target', 'goal')->where('p.is_scored', true);
            })->whereIn('f.nhl_game_id', $gameIds)->where('f.is_shot_on_goal', true)
            ->where(fn ($query) => $query->where('f.is_empty_net', false)->orWhereNull('f.is_empty_net'))
            ->where(fn ($query) => $query->where('f.period_type', '!=', 'SO')->orWhereNull('f.period_type'))
            ->groupBy('f.goalie_player_id')->selectRaw('f.goalie_player_id, COUNT(*) AS attempts, COUNT(p.xg) AS scored, SUM(p.xg) AS xga')
            ->get()->keyBy('goalie_player_id');

        return $goalies->mapWithKeys(function (object $row) use ($expectations): array {
            $expected = $expectations->get($row->nhl_player_id);
            $complete = $expected && (int) $expected->attempts === (int) $row->shots_against
                && (int) $expected->scored === (int) $expected->attempts && $expected->attempts > 0;

            return [$row->nhl_player_id => $complete ? round((float) $expected->xga - $row->goals_against, 3) : null];
        });
    }

    /**
     * Read bounded completed-game facts for the retained Last Night and Tonight stat views.
     *
     * @param array{games:int,start:string|null,end:string|null} $filters
     * @return array<string,mixed>
     */
    private function topPlayers(string $date, array $filters, bool $selectionOnly = false, ?array $expectations = null): array
    {
        $results = $this->recentResults($date);
        $games = $results['finished']->keyBy('nhl_game_id');
        $order = $games->keys()->flip();
        $rows = $results['boxscores']->filter(fn ($row): bool => (int) $row->nhl_player_id > 0)
            ->sortBy(fn ($row): int => (int) $order->get($row->nhl_game_id));
        $lastDate = $games->filter(fn ($game): bool => $game->game_date->toDateString() < $date)
            ->first()?->game_date?->toDateString();
        $tonight = NhlGame::query()->whereDate('game_date', $date)->whereIn('game_type', [2, 3])
            ->whereNotIn('game_state', ['PPD', 'CNCL'])->get(['nhl_game_id', 'home_team_id', 'away_team_id']);
        $teams = $tonight->flatMap(fn ($game): array => [(int) $game->home_team_id, (int) $game->away_team_id])->unique();
        $members = Player::query()->whereIn('nhl_team_id', $teams)->whereNotNull('nhl_id')
            ->get(['nhl_id', 'nhl_team_id', 'team_abbrev'])->keyBy('nhl_id');
        $out = app(NhlLineupAvailability::class)->currentOutByTeam();
        $cohorts = ['last_night' => $rows->filter(fn ($row): bool => $games->get($row->nhl_game_id)?->game_date?->toDateString() === $lastDate),
            'tonight' => $rows->filter(fn ($row): bool => $games->get($row->nhl_game_id)->game_date->toDateString() < $date)
                ->whereIn('nhl_player_id', $members->keys())->reject(fn ($row): bool => in_array((int) $row->nhl_player_id, $out[$members->get($row->nhl_player_id)?->team_abbrev] ?? [], true)),
        ];
        foreach (['tonight' => 10] as $view => $limit) {
            $cohorts[$view] = $cohorts[$view]->groupBy('nhl_player_id')->flatMap(fn ($appearances) => $appearances->take($limit))->values();
        }
        $selected = collect($cohorts)->flatten(1)->unique(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
        $ids = $selected->pluck('nhl_game_id')->unique()->values()->all();
        if ($selectionOnly) {
            return ['game_ids' => $ids];
        }
        $onIce = $ids === [] ? collect() : DB::table('nhl_player_game_strength_summaries')
            ->whereIn('nhl_game_id', $ids)->whereIn('strength', ['EV', 'PP', 'PK'])
            ->groupBy('nhl_game_id', 'nhl_player_id')->selectRaw('nhl_game_id, nhl_player_id, SUM(satf) AS satf, SUM(sata) AS sata')
            ->get()->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
        $decisions = $ids === [] ? collect() : DB::table('nhl_game_summaries')->whereIn('nhl_game_id', $ids)
            ->get(['nhl_game_id', 'nhl_player_id', 'goalie_decision'])->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
        [$expected, $faced] = $expectations ?? [collect(), collect()];
        $boards = [];
        foreach ($cohorts as $view => $population) {
            $players = $population->groupBy('nhl_player_id')->map(function ($appearances) use ($games, $onIce, $decisions, $expected, $faced, $members, $view): array {
                $first = $appearances->first();
                $game = $games->get($first->nhl_game_id);
                $side = (int) $game->home_team_id === (int) $first->nhl_team_id ? 'home' : 'away';
                $goalie = $first->position === 'G';
                $toi = (int) $appearances->sum('toi_seconds');
                $sa = (int) $appearances->sum('shots_against');
                $ga = (int) $appearances->sum('goals_against');
                $stats = ['goals' => (int) $appearances->sum('goals'), 'assists' => (int) $appearances->sum('assists'),
                    'points' => (int) $appearances->sum('points'), 'sog' => (int) $appearances->sum('sog'),
                    'hits' => (int) $appearances->sum('hits'), 'blocks' => (int) $appearances->sum('blocks'),
                    'gp' => $appearances->count(), 'saves' => (int) $appearances->sum('saves'), 'sa' => $sa,
                    'ga' => $ga, 'toi' => $toi, 'gaa' => $toi > 0 ? $ga * 3600 / $toi : null,
                    'sv_pct' => $sa > 0 ? $appearances->sum('saves') / $sa : null];
                $stats += array_fill_keys(['satf', 'sata', 'xgf', 'xga', 'gsax', 'wins'], 0);
                foreach ($appearances as $appearance) {
                    $key = $appearance->nhl_game_id.':'.$appearance->nhl_player_id;
                    $ice = $onIce->get($key);
                    $xg = $expected->get($key);
                    foreach (['satf', 'sata'] as $metric) {
                        $stats[$metric] = $stats[$metric] !== null && $ice !== null ? $stats[$metric] + (int) $ice->{$metric} : null;
                    }
                    foreach (['xgf' => 'satf', 'xga' => 'sata'] as $metric => $count) {
                        $direction = $metric === 'xgf' ? 'for' : 'against';
                        $valid = $ice !== null && (int) ($xg->{$direction.'_attempts'} ?? 0) === (int) $ice->{$count}
                            && ((int) $ice->{$count} === 0 || ($xg !== null
                                && (int) $xg->{$direction.'_scored'} === (int) $ice->{$count}));
                        $stats[$metric] = $stats[$metric] !== null && $valid ? $stats[$metric] + (float) ($xg->{$metric} ?? 0) : null;
                    }
                    $summary = $decisions->get($key);
                    $decision = $summary?->goalie_decision;
                    $stats['wins'] = $stats['wins'] !== null && $summary !== null
                        ? $stats['wins'] + (int) in_array($decision, ['W', 'OTW', 'SOW'], true) : null;
                    $against = $faced->get($key);
                    $valid = $against !== null && (int) $against->attempts === (int) $appearance->shots_against
                        && (int) $against->scored === (int) $against->attempts
                        && (int) $against->goals === (int) $appearance->goals_against;
                    $stats['gsax'] = $stats['gsax'] !== null && $valid
                        ? $stats['gsax'] + (float) $against->xga - (int) $appearance->goals_against : null;
                }
                return ['nhl_player_id' => (int) $first->nhl_player_id, 'name' => $first->full_name ?: $first->player_name,
                    'avatar' => $first->head_shot_url, 'position' => $first->position, 'goalie' => $goalie,
                    'team' => $view === 'tonight' ? $members->get($first->nhl_player_id)?->team_abbrev : $game->{$side.'_team_abbrev'},
                    'team_logo' => $view === 'tonight' && (int) $members->get($first->nhl_player_id)?->nhl_team_id !== (int) $first->nhl_team_id
                        ? null : $game->{$side.'_team_logo'},
                    'url' => 'https://www.nhl.com/player/'.$first->nhl_player_id,
                    'sample_games' => $appearances->count(), 'stats' => $stats];
            });
            $boards[$view] = [];
            foreach (['skaters', 'goalies'] as $position) {
                $metrics = $position === 'skaters' ? ['goals' => 'G', 'assists' => 'A', 'points' => 'PTS', 'sog' => 'SOG',
                    'hits' => 'Hits', 'blocks' => 'Blocks', 'satf' => 'SATF', 'sata' => 'SATA', 'xgf' => 'xGF', 'xga' => 'xGA']
                    : ['wins' => 'W', 'gp' => 'GP', 'saves' => 'Saves', 'sa' => 'SA', 'ga' => 'GA', 'toi' => 'TOI',
                        'gaa' => 'GAA', 'sv_pct' => 'SV%', 'gsax' => 'GSAx'];
                foreach ($metrics as $metric => $label) {
                    $ascending = in_array($metric, ['sata', 'xga', 'ga', 'gaa'], true);
                    $ranked = $players->where('goalie', $position === 'goalies')->filter(fn ($player): bool => is_numeric($player['stats'][$metric]))
                        ->sort(function ($a, $b) use ($ascending, $metric): int {
                            return (($ascending ? 1 : -1) * ($a['stats'][$metric] <=> $b['stats'][$metric]))
                                ?: ($b['sample_games'] <=> $a['sample_games']) ?: ($a['nhl_player_id'] <=> $b['nhl_player_id']);
                        })->take(10)->values();
                    $leaders = $ranked->map(function ($player) use ($metric): array {
                        $value = $player['stats'][$metric];
                        return ['value' => $value,
                            'per_game' => in_array($metric, ['gp', 'gaa', 'sv_pct'], true) ? null : $value / $player['sample_games'],
                            'player' => collect($player)->except('stats')->all()];
                    })->all();
                    $winner = $leaders[0] ?? null;
                    $boards[$view][$position][] = ['metric' => $metric, 'label' => $label, 'direction' => $ascending ? 'lowest' : 'highest',
                        'value' => $winner['value'] ?? null, 'per_game' => $winner['per_game'] ?? null,
                        'player' => $winner['player'] ?? null, 'leaders' => $leaders];
                }
            }
        }
        return ['date' => $date, 'last_night_date' => $lastDate, 'filters' => $filters, 'boards' => $boards];
    }

    /** Select from bounded scored game populations without a correlated UNION of historical tables. */
    private function topPlayerGoalModel(array $gameIds): ?int
    {
        if ($gameIds === []) {
            return null;
        }
        $models = DB::table('nhl_expected_goals_models')->where('prediction_target', 'goal')
            ->orderByDesc('trained_at')->orderByDesc('id')->pluck('id');
        foreach ($models as $model) {
            $current = DB::table('nhl_shot_attempt_model_scores')->where('expected_goals_model_id', $model)
                ->whereIn('nhl_game_id', $gameIds)->where('prediction_target', 'goal')->where('is_scored', true)->whereNotNull('probability')->exists();
            if ($current) {
                return (int) $model;
            }
            $legacy = DB::table('nhl_shot_attempt_predictions as old')->where('old.expected_goals_model_id', $model)
                ->whereIn('old.nhl_game_id', $gameIds)->where('old.prediction_target', 'goal')->where('old.is_scored', true)->whereNotNull('old.xg')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('nhl_shot_attempt_model_scores as newer')
                    ->whereColumn('newer.expected_goals_model_id', 'old.expected_goals_model_id')
                    ->whereColumn('newer.shot_attempt_fact_id', 'old.shot_attempt_fact_id'))->exists();
            if ($legacy) {
                return (int) $model;
            }
        }
        return null;
    }

    /**
     * Pool distinct saved event/player links with one scored model; never score new attempts on read.
     *
     * @param array<int,int> $gameIds
     * @return array{0:Collection,1:Collection} On-ice and individual-goalie expectations keyed by game/player.
     */
    private function topPlayerExpectations(array $gameIds, ?int $model): array
    {
        if ($gameIds === []) {
            return [collect(), collect()];
        }
        $reader = app(NhlStatsDashboardPayload::class);
        if ($model === null) {
            return [collect(), collect()];
        }
        $facts = DB::table('nhl_shot_attempts_facts as f')->join('play_by_plays as e', 'e.id', '=', 'f.play_by_play_id')
            ->join('nhl_expected_goals_models as m', fn ($join) => $join->where('m.id', $model))
            ->leftJoin('nhl_shot_attempt_model_scores as current_score', function ($join) use ($model): void {
                $join->on('current_score.shot_attempt_fact_id', '=', 'f.id')->where('current_score.expected_goals_model_id', $model)
                    ->where('current_score.prediction_target', 'goal');
            })->leftJoin('nhl_shot_attempt_predictions as legacy_score', function ($join) use ($model): void {
                $join->on('legacy_score.shot_attempt_fact_id', '=', 'f.id')->where('legacy_score.expected_goals_model_id', $model)
                    ->where('legacy_score.prediction_target', 'goal')->where('legacy_score.is_scored', true)
                    ->whereNull('current_score.id');
            })->whereIn('f.nhl_game_id', $gameIds)->whereNull('e.withdrawn_at')
            ->whereColumn('e.nhl_game_id', 'f.nhl_game_id')->whereRaw(app(NhlPbpEventNormalizer::class)->shotAttemptSqlPredicate('e'))
            ->where(fn ($query) => $query->where('f.period_type', '!=', 'SO')->orWhereNull('f.period_type'));
        $score = 'CASE WHEN current_score.id IS NOT NULL THEN CASE WHEN current_score.is_scored THEN current_score.probability ELSE NULL END ELSE legacy_score.xg END';
        $expectation = str_replace('p.xg', $score, $reader->historicalGoalExpectation());
        $faced = (clone $facts)->where('f.is_shot_on_goal', true)
            ->where(fn ($query) => $query->where('f.is_empty_net', false)->orWhereNull('f.is_empty_net'))
            ->groupBy('f.nhl_game_id', 'f.goalie_player_id')
            ->selectRaw("f.nhl_game_id, f.goalie_player_id AS nhl_player_id, COUNT(*) AS attempts, COUNT({$score}) AS scored, SUM({$expectation}) AS xga, SUM(CASE WHEN f.is_goal THEN 1 ELSE 0 END) AS goals")
            ->get()->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
        $links = (clone $facts)->join('event_unit_shifts as l', 'l.event_id', '=', 'f.play_by_play_id')
            ->join('nhl_unit_shifts as u', 'u.id', '=', 'l.unit_shift_id')
            ->join('nhl_unit_shift_players as members', 'members.unit_shift_id', '=', 'u.id')
            ->join('players as player', 'player.id', '=', 'members.player_id')
            ->whereColumn('u.nhl_game_id', 'f.nhl_game_id')->whereColumn('u.period', 'e.period')
            ->whereNotNull('player.nhl_id')->where(fn ($query) => $query->whereColumn('u.team_id', 'f.team_id')->orWhereColumn('u.team_id', 'f.opponent_team_id'))
            ->distinct()->select(['f.id', 'f.nhl_game_id', 'player.nhl_id as nhl_player_id', 'u.team_id', 'f.team_id as shooting_team_id'])
            ->selectRaw($expectation.' AS xg');
        $expected = DB::query()->fromSub($links, 'links')->groupBy('nhl_game_id', 'nhl_player_id')
            ->selectRaw('nhl_game_id, nhl_player_id,
                COUNT(*) FILTER (WHERE team_id = shooting_team_id) AS for_attempts,
                COUNT(xg) FILTER (WHERE team_id = shooting_team_id) AS for_scored,
                COUNT(*) FILTER (WHERE team_id <> shooting_team_id) AS against_attempts,
                COUNT(xg) FILTER (WHERE team_id <> shooting_team_id) AS against_scored,
                SUM(xg) FILTER (WHERE team_id = shooting_team_id) AS xgf,
                SUM(xg) FILTER (WHERE team_id <> shooting_team_id) AS xga')
            ->get()->keyBy(fn ($row): string => $row->nhl_game_id.':'.$row->nhl_player_id);
        return [$expected, $faced];
    }

    /** Display the newest public real-hockey moves, excluding fantasy and draft events. */
    private function transactions(): array
    {
        return NhlPlayerTransaction::query()->with(['player', 'externalIdentity'])
            ->whereNotNull('transaction_date')->whereDate('transaction_date', '<=', today())
            ->whereNotIn('transaction_type', ['draft', 'drafted', 'transfer'])
            ->orderByDesc('transaction_date')->orderByDesc('id')->limit(4)->get()
            ->map(fn (NhlPlayerTransaction $row): array => [
                'id' => $row->id, 'name' => $row->player?->full_name ?? $row->externalIdentity?->display_name ?? 'Player transaction',
                'avatar' => $row->player?->head_shot_url, 'description' => $row->description,
                'type' => ucwords(str_replace(['_', '-'], ' ', (string) $row->transaction_type)),
                'team' => $row->to_team, 'date' => $row->transaction_date?->toDateString(),
                'url' => route('transactions.index', ['q' => $row->player?->full_name ?? $row->externalIdentity?->display_name]),
            ])->all();
    }

    /** Show only currently reported absences or uncertain availability, never recovered players. */
    private function injuries(): array
    {
        return NhlPlayerInjury::query()->with('player')->whereIn('availability', ['out', 'questionable', 'unknown'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(25)->get()
            ->map(fn (NhlPlayerInjury $row): array => [
                'id' => $row->id, 'name' => $row->player_name, 'avatar' => $row->player?->head_shot_url,
                'position' => $row->position, 'team' => $row->team_abbrev,
                'availability' => $row->availability, 'status' => $row->status_text,
                'body_part' => $row->body_part, 'updated_at' => $row->last_observed_at?->toIso8601String(),
                'anticipated_return_date' => $row->anticipated_return_date?->toDateString(),
                'url' => route('injuries.index', ['team' => $row->team_abbrev]),
            ])->all();
    }

    /** Rank forward trios using strictly five-on-five shift time and linked shot events. */
    private function lineCombinations(Collection $games): array
    {
        if ($games->isEmpty()) {
            return [];
        }

        $shifts = DB::table('nhl_unit_shifts as s')
            ->join('nhl_units as u', 'u.id', '=', 's.unit_id')
            ->whereIn('s.nhl_game_id', $games->pluck('nhl_game_id'))
            ->whereIn('u.unit_type', ['F', 'D', 'G'])
            ->whereColumn('s.end_game_seconds', '>', 's.start_game_seconds')
            ->get(['s.*', 'u.unit_type']);
        $members = DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')
            ->whereIn('up.unit_id', $shifts->pluck('unit_id')->unique())
            ->orderBy('p.id')->get(['up.unit_id', 'p.id', 'p.nhl_id', 'p.full_name', 'p.first_name', 'p.last_name', 'p.position'])->groupBy('unit_id');
        $faceoffs = DB::table('play_by_plays')->whereNull('withdrawn_at')->whereIn('nhl_game_id', $games->pluck('nhl_game_id'))
            ->where('type_desc_key', 'faceoff')->get(['nhl_game_id', 'fo_winning_player_id', 'fo_losing_player_id'])
            ->groupBy('nhl_game_id')->map(fn (Collection $plays): Collection => $plays
                ->flatMap(fn (object $play): array => [$play->fo_winning_player_id, $play->fo_losing_player_id])
                ->filter()->countBy());
        $time = [];
        $countedShifts = [];
        foreach ($games as $game) {
            $boundaries = [];
            foreach ($shifts->where('nhl_game_id', $game->nhl_game_id) as $shift) {
                if (! in_array($shift->team_abbrev, [$game->home_team_abbrev, $game->away_team_abbrev], true)) {
                    continue;
                }
                $boundaries[(int) $shift->start_game_seconds]['start'][] = $shift;
                $boundaries[(int) $shift->end_game_seconds]['end'][] = $shift;
            }
            ksort($boundaries, SORT_NUMERIC);
            $active = [];
            $previous = null;
            foreach ($boundaries as $second => $changes) {
                $counts = [];
                foreach ($active as $shift) {
                    $kind = $shift->unit_type === 'G' ? 'goalies' : 'skaters';
                    $counts[$shift->team_abbrev][$kind] = ($counts[$shift->team_abbrev][$kind] ?? 0)
                        + $members->get($shift->unit_id, collect())->count();
                }
                $fiveOnFive = count($counts) === 2 && collect($counts)->every(
                    fn (array $count): bool => ($count['skaters'] ?? 0) === 5 && ($count['goalies'] ?? 0) === 1
                );
                if ($previous !== null && $fiveOnFive) {
                    foreach ($active as $shift) {
                        if ($shift->unit_type === 'F' && $members->get($shift->unit_id, collect())->count() === 3) {
                            $key = $game->nhl_game_id.':'.$shift->unit_id;
                            $time[$key] ??= ['unit_id' => (int) $shift->unit_id, 'game_id' => (int) $game->nhl_game_id,
                                'team' => $shift->team_abbrev, 'toi_seconds' => 0, 'shifts' => 0, 'gf' => 0, 'ga' => 0, 'cf' => 0, 'ca' => 0];
                            $time[$key]['toi_seconds'] += $second - $previous;
                            if (! isset($countedShifts[$key][$shift->id])) {
                                $time[$key]['shifts']++;
                                $countedShifts[$key][$shift->id] = true;
                            }
                        }
                    }
                }
                foreach ($changes['end'] ?? [] as $shift) {
                    unset($active[$shift->id]);
                }
                foreach ($changes['start'] ?? [] as $shift) {
                    $active[$shift->id] = $shift;
                }
                $previous = $second;
            }
        }

        $attemptPredicate = app(NhlPbpEventNormalizer::class)->shotAttemptSqlPredicate('p');
        $events = DB::table('event_unit_shifts as e')->join('nhl_unit_shifts as s', 's.id', '=', 'e.unit_shift_id')
            ->join('play_by_plays as p', 'p.id', '=', 'e.event_id')->whereNull('p.withdrawn_at')->join('nhl_units as u', 'u.id', '=', 's.unit_id')
            ->whereIn('s.nhl_game_id', $games->pluck('nhl_game_id'))->whereColumn('p.nhl_game_id', 's.nhl_game_id')
            ->where('u.unit_type', 'F')->where('p.situation_code', '1551')->whereRaw($attemptPredicate)
            ->distinct()->get(['s.nhl_game_id', 's.unit_id', 's.team_id', 'p.id', 'p.event_owner_team_id', 'p.type_desc_key']);
        foreach ($events as $event) {
            $key = $event->nhl_game_id.':'.$event->unit_id;
            $game = $games->firstWhere('nhl_game_id', $event->nhl_game_id);
            if (! isset($time[$key]) || ! in_array((int) $event->event_owner_team_id, [(int) $game->home_team_id, (int) $game->away_team_id], true)) {
                continue;
            }
            $for = (int) $event->event_owner_team_id === (int) $event->team_id;
            $time[$key][$for ? 'cf' : 'ca']++;
            if ($event->type_desc_key === 'goal') {
                $time[$key][$for ? 'gf' : 'ga']++;
            }
        }

        return collect($time)->map(function (array $row) use ($members, $games, $faceoffs): array {
            $game = $games->firstWhere('nhl_game_id', $row['game_id']);
            $side = $game->home_team_abbrev === $row['team'] ? 'home' : 'away';
            return [...$row, 'goal_diff' => $row['gf'] - $row['ga'], 'corsi' => $row['cf'] - $row['ca'],
                'cf_pct' => $row['cf'] + $row['ca'] > 0 ? $row['cf'] / ($row['cf'] + $row['ca']) * 100 : null,
                'players' => $this->orderedLinePlayers($members[$row['unit_id']], $faceoffs->get($row['game_id'], collect())),
                'team_logo' => $game->{$side.'_team_logo'},
                'url' => route('stats.units.index', ['nhl_game_id' => $row['game_id'], 'team' => $row['team'],
                    'season_id' => $game->season_id, 'game_type' => $game->game_type, 'pos' => ['F'], 'sum' => 0])];
        })->sortBy([['goal_diff', 'desc'], ['cf_pct', 'desc'], ['toi_seconds', 'desc'], ['unit_id', 'asc']])
            ->values()->all();
    }

    /** Put the game's busiest faceoff taker at C, then maximize listed wing eligibility with stable ties. */
    private function orderedLinePlayers(Collection $members, Collection $faceoffs): array
    {
        $players = $members->values()->all();
        $best = [0, 1, 2];
        $bestScore = -1;
        $bestDraws = -1;
        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
            $draws = (int) $faceoffs->get($players[$order[1]]->nhl_id, 0);
            $score = 0;
            foreach ($order as $slot => $index) {
                $positions = preg_split('/[^A-Z]+/', strtoupper((string) $players[$index]->position), -1, PREG_SPLIT_NO_EMPTY);
                $eligible = [['L', 'LW'], ['C'], ['R', 'RW']][$slot];
                $score += count(array_intersect($positions, $eligible)) > 0 ? 1 : 0;
            }
            if ($draws > $bestDraws || ($draws === $bestDraws && $score > $bestScore)) {
                $best = $order;
                $bestScore = $score;
                $bestDraws = $draws;
            }
        }

        return array_map(fn (int $index): string => $players[$index]->full_name
            ?: trim($players[$index]->first_name.' '.$players[$index]->last_name), $best);
    }

    /** Compare ten-game windows with twenty results available, otherwise five-game windows. */
    private function teamTrends(Collection $games, Collection $boxscores): array
    {
        $teams = [];
        $ppByTeamGame = $boxscores->groupBy(fn (object $row): string => $row->nhl_game_id.':'.$row->nhl_team_id)
            ->map(fn (Collection $rows): int => (int) $rows->sum('power_play_goals'));
        foreach ($games as $game) {
            if ($game->home_team_score === null || $game->away_team_score === null) {
                continue;
            }
            foreach (['home' => 'away', 'away' => 'home'] as $side => $opponent) {
                $team = $game->{$side.'_team_abbrev'};
                $name = trim((string) $game->{$side.'_team_place_name'}.' '.(string) $game->{$side.'_team_common_name'});
                $teams[$team][] = ['team' => $team, 'name' => $name ?: $team, 'logo' => $game->{$side.'_team_logo'},
                    'gf' => (int) $game->{$side.'_team_score'}, 'ga' => (int) $game->{$opponent.'_team_score'},
                    'ppg' => $ppByTeamGame->get($game->nhl_game_id.':'.$game->{$side.'_team_id'}),
                ];
            }
        }
        return collect($teams)->map(function (array $rows): array {
            $window = count($rows) >= 20 ? 10 : 5;
            $current = collect(array_slice($rows, 0, $window));
            $previous = collect(array_slice($rows, $window, $window));

            $percentageChanges = [];
            foreach (['offense' => 'gf', 'defense' => 'ga', 'special_teams' => 'ppg'] as $metric => $field) {
                $prior = $previous->avg($field);
                $covered = $metric !== 'special_teams'
                    || $current->concat($previous)->every(fn ($row): bool => $row['ppg'] !== null);
                $percentageChanges[$metric.'_delta_pct'] = $covered && $prior > 0
                    ? ($current->avg($field) - $prior) / $prior * 100 : null;
            }

            return ['team' => $rows[0]['team'], 'name' => $rows[0]['name'], 'logo' => $rows[0]['logo'], 'games' => $current->count(),
                'comparison_games' => $window, 'previous_games' => $previous->count(),
                'offense' => $current->avg('gf'), 'defense' => $current->avg('ga'),
                'special_teams' => $current->every(fn ($row): bool => $row['ppg'] !== null) ? $current->avg('ppg') : null,
                'offense_delta' => $previous->isNotEmpty() ? $current->avg('gf') - $previous->avg('gf') : null,
                'defense_delta' => $previous->isNotEmpty() ? $current->avg('ga') - $previous->avg('ga') : null,
                'special_teams_delta' => $previous->isNotEmpty()
                    && $current->concat($previous)->every(fn ($row): bool => $row['ppg'] !== null)
                    ? $current->avg('ppg') - $previous->avg('ppg') : null,
                ...$percentageChanges, 'url' => route('games.index')];
        })->values()->all();
    }

    /** Measure player scoring form from the last five appearances against the previous five. */
    private function playerTrends(Collection $games, Collection $boxscores): array
    {
        $gameOrder = $games->pluck('nhl_game_id')->flip();
        $byId = $games->keyBy('nhl_game_id');

        return $boxscores->where('position', '!=', 'G')->sortBy(fn ($row): int => (int) $gameOrder->get($row->nhl_game_id))
            ->groupBy('nhl_player_id')->map(function (Collection $rows) use ($byId): ?array {
                $last = $rows->take(5);
                $prior = $rows->slice(5, 5);
                if ($prior->isEmpty()) {
                    return null;
                }
                $row = $rows->first();
                $game = $byId->get($row->nhl_game_id);
                $side = (int) $game?->home_team_id === (int) $row->nhl_team_id ? 'home' : 'away';
                $current = (float) $last->avg('points');
                $previous = (float) $prior->avg('points');

                return ['nhl_player_id' => (int) $row->nhl_player_id, 'name' => $row->full_name ?: $row->player_name,
                    'avatar' => $row->head_shot_url, 'position' => $row->position, 'team' => $game?->{$side.'_team_abbrev'},
                    'current' => $current, 'previous' => $previous, 'delta' => $current - $previous,
                    'delta_pct' => $previous > 0 ? ($current - $previous) / $previous * 100 : null,
                    'games' => $last->count(), 'previous_games' => $prior->count(),
                    'breakout' => $last->sum('points') >= 3 && $current > $previous && $current >= 2 * $previous,
                    'url' => 'https://www.nhl.com/player/'.$row->nhl_player_id];
            })->filter()->sortByDesc('delta')->values()->all();
    }

    /** Search public canonical players and the already-fetched news feed, without another provider call. */
    private function search(string $query, Collection $articles): array
    {
        $players = Player::query()->whereNotNull('nhl_id')->where(function ($builder) use ($query): void {
            $builder->whereRaw('LOWER(full_name) LIKE ?', ['%'.mb_strtolower($query).'%'])
                ->orWhereRaw('LOWER(team_abbrev) = ?', [mb_strtolower($query)]);
        })->orderBy('full_name')->limit(8)->get(['nhl_id', 'full_name', 'position', 'team_abbrev', 'head_shot_url']);

        return ['players' => $players->map(fn (Player $player): array => [
            'name' => $player->full_name, 'position' => $player->position, 'team' => $player->team_abbrev,
            'avatar' => $player->head_shot_url, 'url' => 'https://www.nhl.com/player/'.$player->nhl_id,
        ])->all(), 'stories' => $articles->filter(fn (array $article): bool => str_contains(mb_strtolower($article['title'].' '.$article['summary']), mb_strtolower($query)))->values()->all()];
    }
}
