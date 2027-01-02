<?php

declare(strict_types=1);

use App\Jobs\RefreshNhlDashboardTrendsJob;
use App\Models\User;
use App\Services\NhlDashboardTrendCards;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlPregameStoryFacts;
use App\Services\NhlResearchFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 11:00:00 UTC'));
    config(['cache.default' => 'array']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['items' => []])]);
    User::factory()->create();
    $this->cards = app(NhlDashboardTrendCards::class);
    $this->registry = app(NhlResearchFacts::class);
    foreach ([1 => 'TOR', 2 => 'BOS'] as $id => $abbrev) {
        DB::table('nhl_teams')->insert(['nhl_id' => $id, 'abbrev' => $abbrev]);
    }
    DB::table('players')->insert(['nhl_id' => 101, 'nhl_team_id' => 1, 'team_abbrev' => 'TOR', 'first_name' => 'Saved', 'last_name' => 'Player', 'full_name' => 'Saved Player', 'position' => 'C']);
    $this->game = function (int $id = 2026020800, string $date = '2027-01-01', array $extra = []): void {
        DB::table('nhl_games')->insert([...['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2,
            'game_date' => $date, 'game_dow' => 'Friday', 'game_month' => 'January', 'game_state' => 'FUT',
            'start_time_utc' => $date.' 19:00:00', 'home_team_id' => 1, 'away_team_id' => 2,
            'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS'], ...$extra]);
    };
    ($this->game)();
    $this->baseline = ['quarter' => 1, 'historical_weight' => 1, 'season_weight' => 0, 'season_through_gp' => 0];
    $this->comparison = fn (array $extra = []): array => [...['metric' => 'EV_sog_per_60', 'window' => 'last_5', 'unit' => 'shots_on_goal_per_60',
        'recent' => 12, 'baseline' => 8, 'signed_change' => 4,
        'sample' => ['games' => 4, 'missing_games' => 0, 'toi_seconds' => 1200, 'team_seconds' => 6000],
        'historical_sample' => ['games' => 150, 'missing_games' => 0, 'toi_seconds' => 30000, 'team_seconds' => 90000],
        'season_sample' => ['games' => 0, 'missing_games' => 0]], ...$extra];
    $this->publish = function (array $comparisons = [], array $options = []): array {
        $gameId = $options['game_id'] ?? 2026020800;
        $producer = $options['producer'] ?? 'player_trends';
        $version = $producer === 'player_trends' ? NhlPlayerPregameTrends::VERSION : NhlPregameStoryFacts::VERSION;
        $family = $options['family'] ?? 'shots';
        $cutoff = $options['cutoff'] ?? '2027-01-01T10:00:00Z';
        $payload = ['team_game_number' => $options['team_game_number'] ?? 1, 'proof' => ['usage' => true, 'shots' => true],
            'categories' => ['production' => ['confirmed' => true], 'goalies' => ['confirmed' => true]]];
        DB::table(NhlPlayerPregameTrends::TABLE)->updateOrInsert(
            ['nhl_game_id' => $gameId, 'nhl_player_id' => 101, 'source_cutoff_at' => $cutoff, 'version' => $version],
            ['team_id' => 1, 'player_name' => 'Saved Player', 'cohort_hash' => str_repeat('a', 64), 'cohort_size' => 1,
                'admitted_at' => now(), 'queued_at' => now(), 'status' => 'complete', 'payload' => json_encode($payload)]
        );
        $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $gameId)->where('producer', $producer)->first();
        $facts = $options['withdraw'] ?? false ? [] : [['fact_key' => 'player:101:'.$family, 'kind' => 'player_'.$family.'_trend', 'subject_type' => 'player',
            'nhl_subject_id' => 101, 'state' => 'confirmed', 'data' => ['team_id' => 1, 'baseline' => $this->baseline,
                'comparisons' => $comparisons ?: [($this->comparison)()]]]];
        return $this->registry->publish($gameId, $producer, (int) ($scope?->generation ?? 0), [
            'status' => 'complete', 'source_version' => 'fixture:'.(($scope?->generation ?? 0) + 1), 'rule_version' => 'fixture_v1',
            'data_cutoff_at' => $cutoff, 'facts' => $facts]);
    };
    $this->prepare = function (): array {
        for ($page = 0; $page < 50; $page++) {
            if ($this->cards->advance('2027-01-01')) {
                return $this->cards->read('2027-01-01');
            }
        }
        throw new RuntimeException('Presentation did not finish its bounded saved games.');
    };
    $this->shot = fn (array $result): array => collect($result['cards']['skaters'])->firstWhere('metric', 'trend_EV_sog_per_60');
});
afterEach(function (): void { $this->travelBack(); });

it('publishes comparisons through the registry then exposes the published cards through HTTP', function (): void {
    ($this->publish)();
    $this->assertDatabaseHas('nhl_research_fact_scopes', ['producer' => 'player_trends', 'generation' => 1]);
    ($this->prepare)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('dashboard.top_players.trends.version', 'saved_trends_v1')
        ->where('dashboard.top_players.boards.trending.skaters.6.candidates.101.value', 12)
        ->where('dashboard.top_players.boards.trending.skaters.6.candidates.101.baseline_value', 8)
        ->where('dashboard.top_players.boards.trending.skaters.6.candidates.101.delta', 4)
        ->where('dashboard.top_players.boards.trending.skaters.6.candidates.101.sample.games', 4));
});
it('serves the same saved comparisons to an ordinary authenticated visitor', function (): void {
    ($this->publish)();
    ($this->prepare)();
    $this->actingAs(User::factory()->create())->get(route('welcome'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('dashboard.top_players.trends.status', 'ready'));
});
it('retains authentication on the dashboard alias', function (): void {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});
it('does not query sports source or registry tables on a published presentation read', function (): void {
    ($this->publish)();
    ($this->prepare)();
    DB::enableQueryLog();
    $result = $this->cards->read('2027-01-01');
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect($queries)->toBe([])->and(($this->shot)($result)['orders']['all'])->toBe([101]);
});
it('coalesces public requests across windows without using the synchronous queue connection', function (): void {
    $this->cards->read('2027-01-01', 5);
    $this->cards->read('2027-01-01', 20);
    Bus::assertDispatchedTimes(RefreshNhlDashboardTrendsJob::class, 1);
    Bus::assertDispatched(RefreshNhlDashboardTrendsJob::class, fn ($job): bool => $job->connection === 'redis' && $job->queue === 'leaderboard');
});
it('projects one saved game per delivery and preserves its committed cursor', function (): void {
    ($this->publish)();
    expect($this->cards->advance('2027-01-01'))->toBeFalse();
    expect(Cache::get($this->cards->key('2027-01-01').':work')['done'][2026020800])->toBe(['player_trends' => 1]);
    expect($this->cards->advance('2027-01-01'))->toBeTrue();
});
it('keeps stable fact identity and revised values after a source correction', function (): void {
    ($this->publish)();
    $first = ($this->shot)(($this->prepare)())['candidates'][101];
    ($this->publish)([($this->comparison)(['recent' => 14, 'signed_change' => 6])]);
    $next = ($this->shot)(($this->prepare)())['candidates'][101];
    expect($next['fact_id'])->toBe($first['fact_id'])->and($next['revision'])->toBe(2)->and($next['value'])->toBe(14.0);
});
it('withdraws a corrected comparison rather than retaining the old card', function (): void {
    ($this->publish)();
    ($this->prepare)();
    ($this->publish)([], ['withdraw' => true]);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('does not revive an older game when a newer comparison is withdrawn', function (): void {
    ($this->game)(2026020801, '2027-01-02');
    ($this->publish)([], ['game_id' => 2026020801, 'cutoff' => '2027-01-01T09:00:00Z']);
    ($this->publish)();
    ($this->publish)([], ['withdraw' => true]);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('uses the nearest target at an equal evidence cutoff rather than the furthest future game', function (): void {
    ($this->game)(2026020801, '2027-01-04');
    ($this->publish)([($this->comparison)(['recent' => 30, 'signed_change' => 22])], ['game_id' => 2026020801]);
    ($this->publish)();
    expect(($this->shot)(($this->prepare)())['candidates'][101]['value'])->toBe(12.0);
});
it('rejects stale samples after the team completes another game', function (): void {
    ($this->publish)();
    ($this->game)(2026020700, '2026-12-31', ['game_state' => 'OFF']);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('accepts current histories after their completed team game is included', function (): void {
    ($this->game)(2026020700, '2026-12-31', ['game_state' => 'OFF']);
    ($this->publish)([], ['team_game_number' => 2]);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([101]);
});
it('withholds comparisons when a completed game lacks its time boundary', function (): void {
    ($this->game)(2026020700, '2026-12-31', ['game_state' => 'OFF', 'start_time_utc' => null]);
    ($this->publish)([], ['team_game_number' => 2]);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('rejects a future source cutoff even if the preparation timestamp is current', function (): void {
    ($this->publish)();
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['source_cutoff_at' => '2027-01-02 10:00:00']);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('does not attach a former team context to a traded player', function (): void {
    ($this->publish)();
    DB::table('players')->where('nhl_id', 101)->update(['nhl_team_id' => 2, 'team_abbrev' => 'BOS']);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('withholds a newer queued cohort instead of falling back to old confirmed values', function (): void {
    ($this->publish)();
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['status' => 'queued']);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('uses exact saved recent and baseline values without recalculating source metrics', function (): void {
    $c = ($this->comparison)();
    $value = $this->cards->comparison($c, $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline);
    expect($value['value'])->toBe(12.0)->and($value['baseline_value'])->toBe(8.0)->and($value['percentage_change'])->toBe(50.0);
});
it('rejects strength and unit substitutions', function (): void {
    expect($this->cards->comparison(($this->comparison)(['unit' => 'per_appearance']), $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline))->toBeNull();
});
it('rejects unproven appearance samples', function (): void {
    expect($this->cards->comparison(($this->comparison)(['sample' => ['games' => 5, 'missing_games' => 1]]), $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline))->toBeNull();
});
it('rejects a rate when matching strength exposure is zero', function (): void {
    expect($this->cards->comparison(($this->comparison)(['sample' => ['games' => 5, 'missing_games' => 0, 'toi_seconds' => 0]]), $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline))->toBeNull();
});
it('requires both reference samples in the second quarter blend', function (): void {
    expect($this->cards->comparison(($this->comparison)(), $this->cards->catalog()['trend_EV_sog_per_60'], ['historical_weight' => .5, 'season_weight' => .5]))->toBeNull();
});
it('does not invent relative percentage change for a zero baseline', function (): void {
    $c = ($this->comparison)(['baseline' => 0, 'signed_change' => 12]);
    expect($this->cards->comparison($c, $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline)['percentage_change'])->toBeNull();
});
it('retains negative GSAx while rejecting negative counting rates', function (): void {
    $c = ($this->comparison)(['metric' => 'gsax', 'unit' => 'goals_saved_above_expected_per_appearance', 'recent' => -.2, 'baseline' => -.8, 'signed_change' => .6]);
    expect($this->cards->comparison($c, $this->cards->catalog()['goalie_gsax'], $this->baseline)['value'])->toBe(-.2);
    expect($this->cards->comparison(($this->comparison)(['recent' => -1, 'signed_change' => -9]), $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline))->toBeNull();
});
it('represents save percentages in zero to one hundred units and rejects impossible percentages', function (): void {
    $c = ($this->comparison)(['metric' => 'save_pct', 'unit' => 'percent_0_100', 'recent' => 92, 'baseline' => 90, 'signed_change' => 2]);
    expect($this->cards->comparison($c, $this->cards->catalog()['goalie_save_pct'], $this->baseline)['delta'])->toBe(2.0);
    expect($this->cards->comparison([...$c, 'recent' => 102, 'signed_change' => 12], $this->cards->catalog()['goalie_save_pct'], $this->baseline))->toBeNull();
});
it('ranks changes by magnitude then appearances then canonical player id', function (): void {
    $v = fn ($id, $delta, $gp) => ['delta' => $delta, 'sample' => ['games' => $gp], 'player' => ['nhl_player_id' => $id]];
    $values = [$v(3, 4, 5), $v(2, -4, 5), $v(1, 4, 4), $v(4, 2, 5)];
    expect(array_column(array_column($this->cards->rank($values, 'all'), 'player'), 'nhl_player_id'))->toBe([2, 3, 1, 4]);
    expect(array_column(array_column($this->cards->rank($values, 'up'), 'player'), 'nhl_player_id'))->toBe([3, 1, 4]);
    expect(array_column(array_column($this->cards->rank($values, 'down'), 'player'), 'nhl_player_id'))->toBe([2]);
});
it('keeps separate windows and does not substitute Last Five for missing Last Ten', function (): void {
    ($this->publish)();
    ($this->prepare)();
    expect(($this->shot)($this->cards->read('2027-01-01', 10))['orders']['all'])->toBe([]);
});
it('retains the published cache on background failure and cools down admissions', function (): void {
    ($this->publish)();
    ($this->prepare)();
    $this->cards->failed('2027-01-01');
    $this->travel(6)->minutes();
    $read = $this->cards->read('2027-01-01');
    expect(($this->shot)($read)['orders']['all'])->toBe([101]);
    Bus::assertDispatchedTimes(RefreshNhlDashboardTrendsJob::class, 1);
});
it('routes the resumable job with stable scope and a finite overlap lease', function (): void {
    $job = new RefreshNhlDashboardTrendsJob('2027-01-01');
    expect($job->connection)->toBe('redis')->and($job->queue)->toBe('leaderboard')->and($job->uniqueId())->toBe('nhl-home-saved-trends:2027-01-01')
        ->and($job->middleware())->toHaveCount(1)->and($job->failOnTimeout)->toBeTrue();
});
it('returns honest empty catalogues when saved comparisons have not published yet', function (): void {
    $read = ($this->prepare)();
    expect($read['status'])->toBe('ready')->and(($this->shot)($read)['candidates'])->toBe([]);
});
it('refreshes a changed registry generation without discarding a different committed page', function (): void {
    ($this->game)(2026020801, '2027-01-02');
    ($this->publish)();
    ($this->publish)([], ['game_id' => 2026020801]);
    $this->cards->advance('2027-01-01');
    $saved = Cache::get($this->cards->key('2027-01-01').':game:2026020800');
    ($this->publish)([($this->comparison)(['recent' => 14, 'signed_change' => 6])], ['game_id' => 2026020801]);
    ($this->prepare)();
    expect(Cache::get($this->cards->key('2027-01-01').':game:2026020800'))->toBe($saved);
});

it('presents production comparisons from the independent story producer', function (): void {
    ($this->publish)([($this->comparison)(['metric' => 'g', 'unit' => 'per_appearance', 'recent' => .8, 'baseline' => .4, 'signed_change' => .4])], ['producer' => 'pregame_stories', 'family' => 'production']);
    $card = collect(($this->prepare)()['cards']['skaters'])->firstWhere('metric', 'production_g');
    expect($card['candidates'][101]['value'])->toBe(.8)->and($card['orders']['up'])->toBe([101]);
});
it('presents goalie samples independently from skater usage', function (): void {
    DB::table('players')->where('nhl_id', 101)->update(['position' => 'G', 'is_goalie' => true]);
    ($this->publish)([($this->comparison)(['metric' => 'save_pct', 'unit' => 'percent_0_100', 'recent' => 92, 'baseline' => 90, 'signed_change' => 2])], ['producer' => 'pregame_stories', 'family' => 'goalies']);
    $card = collect(($this->prepare)()['cards']['goalies'])->firstWhere('metric', 'goalie_save_pct');
    expect($card['candidates'][101]['delta'])->toBe(2.0)->and($card['candidates'][101]['unit'])->toBe('percent_0_100');
});
it('keeps an evaluated zero PP ice-time rate while requiring team exposure for shares', function (): void {
    $sample = ['games' => 5, 'missing_games' => 0, 'toi_seconds' => 0, 'team_seconds' => 600];
    $c = ($this->comparison)(['metric' => 'PP_toi_per_game', 'unit' => 'seconds_per_game', 'recent' => 0, 'baseline' => 0, 'signed_change' => 0, 'sample' => $sample]);
    expect($this->cards->comparison($c, $this->cards->catalog()['trend_PP_toi_per_game'], $this->baseline)['value'])->toBe(0.0);
    $c = [...$c, 'unit' => 'percent', 'sample' => [...$sample, 'team_seconds' => 0]];
    expect($this->cards->comparison($c, $this->cards->catalog()['trend_PP_share_pct'], $this->baseline))->toBeNull();
});
it('projects saved facts without querying attempts shifts summaries or model scores', function (): void {
    ($this->publish)();
    DB::enableQueryLog();
    ($this->prepare)();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($queries->filter(fn ($sql): bool => preg_match('/nhl_shot_attempt|play_by_plays|nhl_unit_shift|nhl_game_summaries|nhl_prepared_prediction/', $sql) === 1))->toHaveCount(0);
});
it('does not borrow a confirmation category omitted by a newer partial cohort', function (): void {
    ($this->publish)();
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['status' => 'partial', 'payload' => json_encode(['team_game_number' => 1, 'proof' => ['usage' => true]])]);
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('does not accept a comparison whose signed delta disagrees with its saved endpoints', function (): void {
    expect($this->cards->comparison(($this->comparison)(['signed_change' => 50]), $this->cards->catalog()['trend_EV_sog_per_60'], $this->baseline))->toBeNull();
});

it('honors withdrawal tombstones after a player leaves the newest saved cohort', function (): void {
    ($this->game)(2026020801, '2027-01-02');
    ($this->publish)([], ['game_id' => 2026020801, 'cutoff' => '2027-01-01T09:00:00Z']);
    ($this->publish)();
    ($this->publish)([], ['withdraw' => true]);
    DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', 2026020800)->delete();
    expect(($this->shot)(($this->prepare)())['orders']['all'])->toBe([]);
});
it('retains signed change and canonical samples in all three supported windows', function (): void {
    ($this->publish)(array_map(fn ($n): array => ($this->comparison)(['window' => 'last_'.$n]), [5, 10, 20]));
    ($this->prepare)();
    foreach ([5, 10, 20] as $n) {
        expect(($this->shot)($this->cards->read('2027-01-01', $n))['candidates'][101]['delta'])->toBe(4.0);
    }
});

it('rechecks current team boundaries before publishing a previously committed game page', function (): void {
    ($this->publish)();
    $this->cards->advance('2027-01-01');
    ($this->game)(2026020700, '2026-12-31', ['game_state' => 'OFF']);
    expect($this->cards->advance('2027-01-01'))->toBeTrue();
    expect(($this->shot)($this->cards->read('2027-01-01'))['orders']['all'])->toBe([]);
});

it('switches saved comparison windows without admitting another raw Tonight preparation', function (): void {
    ($this->publish)();
    ($this->prepare)();
    $key = app(\App\Services\NhlDashboardPayload::class)->topPlayersCacheKey('2027-01-01', ['games' => 5, 'start' => null, 'end' => null]);
    Cache::put($key, ['date' => '2027-01-01', 'prepared_epoch' => now()->timestamp, 'boards' => ['tonight' => ['skaters' => [], 'goalies' => []]]], 86400);
    $this->get(route('welcome', ['top_games' => 20]))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('dashboard.top_players.filters.games', 20)->where('dashboard.top_players.trends.status', 'ready'));
    Bus::assertNotDispatched(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class);
});

it('does not cast a PostgreSQL textual false category confirmation into true', function (): void {
    ($this->publish)([($this->comparison)(['metric' => 'g', 'unit' => 'per_appearance'])], ['producer' => 'pregame_stories', 'family' => 'production']);
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['payload' => json_encode(['team_game_number' => 1, 'categories' => ['production' => ['confirmed' => 'false']]])]);
    $card = collect(($this->prepare)()['cards']['skaters'])->firstWhere('metric', 'production_g');
    expect($card['orders']['all'])->toBe([]);
});

it('does not let a newer milestone version suppress a saved production comparison', function (): void {
    ($this->publish)([($this->comparison)(['metric' => 'g', 'unit' => 'per_appearance'])], ['producer' => 'pregame_stories', 'family' => 'production']);
    $row = (array) DB::table(NhlPlayerPregameTrends::TABLE)->first();
    unset($row['id']);
    DB::table(NhlPlayerPregameTrends::TABLE)->insert([...$row, 'version' => 'player_milestones_v1', 'source_cutoff_at' => '2027-01-01T10:30:00Z', 'payload' => json_encode(['milestones' => []])]);
    $card = collect(($this->prepare)()['cards']['skaters'])->firstWhere('metric', 'production_g');
    expect($card['orders']['all'])->toBe([101]);
});
