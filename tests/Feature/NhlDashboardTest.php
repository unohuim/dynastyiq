<?php

declare(strict_types=1);

use App\Models\NhlGame;
use App\Models\Player;
use App\Models\User;
use App\Services\NhlDashboardNews;
use App\Services\NhlDashboardPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-22 14:00:00 UTC'));
    config(['cache.default' => 'array']);
    Cache::flush();
    Http::preventStrayRequests();
    User::factory()->create();
    $this->article = fn (int $id, array $extra = []): array => [
        '_entityId' => 'story-'.$id, 'slug' => 'story-'.$id, 'headline' => 'Story '.$id,
        'summary' => 'Summary '.$id, 'contentDate' => '2026-10-21T12:00:00Z', 'tags' => [],
        'thumbnail' => ['templateUrl' => 'https://media.d3.nhle.com/image/private/{formatInstructions}/test-'.$id],
        ...$extra,
    ];
    $this->feedItems = array_map($this->article, range(1, 8));
    $this->feedStatus = 200;
    Http::fake(fn () => Http::response(['items' => $this->feedItems], $this->feedStatus));
    \Illuminate\Support\Facades\Bus::fake();
    $this->prepareTop = function (array $query = []): void {
        $at = Carbon::now('America/Toronto');
        $date = ($at->hour < 3 ? $at->subDay() : $at)->toDateString();
        $filters = ['games' => (int) ($query['top_games'] ?? 5), 'start' => $query['top_start'] ?? null, 'end' => $query['top_end'] ?? null];
        for ($page = 0; $page < 2000; $page++) {
            if (app(NhlDashboardPayload::class)->advanceTopPlayersPreparation($date, $filters)) {
                return;
            }
        }
        throw new \RuntimeException('Test preparation did not finish its bounded game pages.');
    };
    $this->game = fn (int $id = 2026020001, string $date = '2026-10-21', string $state = 'OFF'): NhlGame => NhlGame::create([
        'nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2, 'game_date' => $date,
        'game_dow' => 'Wednesday', 'game_month' => 'October', 'game_state' => $state,
        'home_team_id' => 10, 'home_team_abbrev' => 'TOR', 'home_team_score' => 4,
        'away_team_id' => 6, 'away_team_abbrev' => 'BOS', 'away_team_score' => 2,
    ]);
    $this->box = function (int $id, array $extra = [], int $gameId = 2026020001): void {
        DB::table('nhl_boxscores')->insert([
            'nhl_game_id' => $gameId, 'nhl_player_id' => $id, 'nhl_team_id' => 10,
            'player_name' => 'Player '.$id, 'position' => 'C', 'toi_seconds' => 1200,
            'goals' => 0, 'assists' => 1, 'points' => 1, 'sog' => 2, ...$extra,
        ]);
    };
    $this->tonightRoster = function (): void {
        if (! NhlGame::whereDate('game_date', '2026-10-22')->exists()) {
            ($this->game)(2026020300, '2026-10-22', 'FUT');
        }
        foreach (DB::table('nhl_boxscores')->get()->unique('nhl_player_id') as $box) {
            Player::updateOrCreate(['nhl_id' => $box->nhl_player_id], ['nhl_team_id' => 10, 'team_abbrev' => 'TOR',
                'first_name' => 'Player', 'last_name' => (string) $box->nhl_player_id, 'full_name' => 'Player '.$box->nhl_player_id, 'position' => $box->position]);
        }
    };
    $this->goalie = function (int $id, int $shots = 20, int $ga = 1, float $xg = .2, bool $complete = true): void {
        ($this->box)($id, ['position' => 'G', 'shots_against' => $shots, 'saves' => $shots - $ga,
            'goals_against' => $ga, 'goals' => 0, 'assists' => 0, 'points' => 0]);
        $model = DB::table('nhl_expected_goals_models')->value('id') ?? DB::table('nhl_expected_goals_models')->insertGetId([
            'name' => 'test-goals', 'version' => 'test-v1', 'prediction_target' => 'goal',
            'status' => 'draft', 'trained_at' => now(),
        ]);
        for ($shot = 0; $shot < $shots; $shot++) {
            $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001]);
            $fact = DB::table('nhl_shot_attempts_facts')->insertGetId([
                'nhl_game_id' => 2026020001, 'play_by_play_id' => $event,
                'goalie_player_id' => $id, 'attempt_result' => 'saved', 'is_shot_on_goal' => true,
                'is_empty_net' => false, 'period_type' => 'REG',
            ]);
            if ($complete || $shot > 0) {
                DB::table('nhl_shot_attempt_predictions')->insert([
                    'nhl_game_id' => 2026020001, 'play_by_play_id' => $event,
                    'expected_goals_model_id' => $model, 'shot_attempt_fact_id' => $fact,
                    'prediction_target' => 'goal', 'is_scored' => true, 'xg' => $xg,
                ]);
            }
        }
    };
});

afterEach(function (): void { $this->travelBack(); });

it('serves the public dashboard to guests at the root URI', function (): void {
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index')->has('dashboard.featured', 3));
});

it('serves the same dashboard to authenticated root visitors', function (): void {
    $this->actingAs(User::factory()->create())->get(route('welcome'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index')->has('dashboard.headlines', 5)
            ->where('shell.primary.0.href', route('welcome'))->where('shell.primary.0.active', true));
});

it('serves the shared dashboard at the authenticated dashboard URI', function (): void {
    $this->actingAs(User::factory()->create())->get(route('dashboard'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Index')
            ->where('shell.primary.0.href', route('welcome'))->where('shell.primary.0.active', true));
});

it('preserves authentication on the dashboard URI', function (): void {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
    Http::assertNothingSent();
});

it('does not require admin permissions or community membership to read the homepage', function (): void {
    $this->actingAs(User::factory()->create())->get(route('welcome'))->assertOk();
});

it('rejects overlong dashboard searches before requesting editorial content', function (): void {
    $this->getJson(route('welcome', ['q' => str_repeat('x', 101)]))->assertUnprocessable()->assertJsonValidationErrors('q');
    Http::assertNothingSent();
});

it('partitions the first three stories from the remaining headlines without duplication', function (): void {
    $data = app(NhlDashboardPayload::class)->build();
    expect($data['featured'])->toHaveCount(3)->and($data['headlines'])->toHaveCount(5)
        ->and(array_intersect(array_column($data['featured'], 'id'), array_column($data['headlines'], 'id')))->toBe([]);
});

it('uses official NHL article URLs and provider imagery', function (): void {
    $story = app(NhlDashboardNews::class)->feed()['items'][0];
    expect($story['url'])->toBe('https://www.nhl.com/news/story-1')
        ->and($story['image_url'])->toBe('https://media.d3.nhle.com/image/private/t_ratio16_9-size50/test-1');
});

it('normalizes provider HTML into plain headline and summary text', function (): void {
    $this->feedItems = [($this->article)(1, ['headline' => '<b>A &amp; B</b>', 'summary' => '<p>Summary</p>'])];
    $story = app(NhlDashboardNews::class)->feed()['items'][0];
    expect($story['title'])->toBe('A & B')->and($story['summary'])->toBe('Summary');
});

it('rejects malformed external story slugs instead of exposing unsafe links', function (): void {
    $this->feedItems = [($this->article)(1, ['slug' => 'https://other.example/story'])];
    expect(app(NhlDashboardNews::class)->feed()['items'])->toBe([]);
});

it('omits future-dated editorial stories', function (): void {
    $this->feedItems = [($this->article)(1, ['contentDate' => '2026-10-23T12:00:00Z'])];
    expect(app(NhlDashboardNews::class)->feed()['items'])->toBe([]);
});

it('deduplicates editorial entities before selecting featured stories', function (): void {
    $this->feedItems = [($this->article)(1), ($this->article)(1)];
    expect(app(NhlDashboardNews::class)->feed()['items'])->toHaveCount(1);
});

it('caches news without fetching the removed video feed across dashboard visits', function (): void {
    app(NhlDashboardPayload::class)->build();
    app(NhlDashboardPayload::class)->build();
    Http::assertSentCount(1);
});

it('renders an empty news state when the first provider request fails', function (): void {
    $this->feedStatus = 503;
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.featured', [])->where('dashboard.news_unavailable', true));
});

it('retains the last successful editorial payload after a provider failure', function (): void {
    $reader = app(NhlDashboardNews::class);
    $reader->feed();
    $this->travel(6)->minutes();
    $this->feedStatus = 503;
    $result = $reader->feed();
    expect($result['unavailable'])->toBeTrue()->and($result['items'])->toHaveCount(8);
});

it('uses yesterday as its slate date before eleven Eastern', function (): void {
    expect(app(NhlDashboardPayload::class)->build()['slate_date'])->toBe('2026-10-21');
});

it('uses today as its slate date from eleven Eastern', function (): void {
    $this->travelTo(Carbon::parse('2026-10-22 15:00:00 UTC'));
    expect(app(NhlDashboardPayload::class)->build()['slate_date'])->toBe('2026-10-22');
});

it('selects the most recent fully completed game day instead of a partial slate', function (): void {
    ($this->game)(2026020001, '2026-10-20');
    ($this->game)(2026020002, '2026-10-21');
    ($this->game)(2026020003, '2026-10-21', 'LIVE');
    expect(app(NhlDashboardPayload::class)->build()['performance_date'])->toBe('2026-10-20');
});

it('always fills four cards from real skater performances on a quiet night', function (): void {
    ($this->game)();
    foreach (range(1, 6) as $id) {
        ($this->box)($id);
    }
    $data = app(NhlDashboardPayload::class)->build();
    expect($data['performers'])->toHaveCount(4)->and(array_column($data['performers'], 'qualified'))->toBe([false, false, false, false]);
    $this->assertDatabaseCount('nhl_boxscores', 6);
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('dashboard.performers', 4)->where('dashboard.performers.0.points', 1));
});

it('prioritizes qualifying skaters over nonqualifying skaters', function (): void {
    ($this->game)();
    foreach (range(1, 5) as $id) {
        ($this->box)($id);
    }
    ($this->box)(6, ['goals' => 2, 'assists' => 0, 'points' => 2]);
    expect(app(NhlDashboardPayload::class)->build()['performers'][0]['nhl_player_id'])->toBe(6);
});

it('fills three qualifying goalie cards with the best available skater below threshold', function (): void {
    ($this->game)();
    foreach (range(1, 3) as $id) {
        ($this->goalie)($id);
    }
    ($this->box)(4, ['points' => 0, 'assists' => 0]);
    ($this->box)(5);
    $rows = app(NhlDashboardPayload::class)->build()['performers'];
    expect($rows)->toHaveCount(4)->and(array_column($rows, 'goalie'))->toBe([true, true, true, false])
        ->and($rows[3]['nhl_player_id'])->toBe(5);
});

it('allows four outstanding goalies to occupy all four slots', function (): void {
    ($this->game)();
    foreach (range(1, 4) as $id) {
        ($this->goalie)($id);
    }
    ($this->box)(5);
    $rows = app(NhlDashboardPayload::class)->build()['performers'];
    expect($rows)->toHaveCount(4)->and(array_column($rows, 'goalie'))->toBe([true, true, true, true]);
});

it('requires the goalie save percentage threshold as well as positive GSAx', function (): void {
    ($this->game)();
    ($this->goalie)(1, 20, 3, .4);
    foreach (range(2, 5) as $id) {
        ($this->box)($id);
    }
    expect(array_column(app(NhlDashboardPayload::class)->build()['performers'], 'goalie'))->toBe([false, false, false, false]);
});

it('does not qualify a goalie from incomplete expected-goal coverage', function (): void {
    ($this->game)();
    ($this->goalie)(1, 20, 1, .2, false);
    foreach (range(2, 5) as $id) {
        ($this->box)($id);
    }
    expect(array_column(app(NhlDashboardPayload::class)->build()['performers'], 'goalie'))->toBe([false, false, false, false]);
});

it('does not invent cards when no imported performances exist', function (): void {
    ($this->game)();
    expect(app(NhlDashboardPayload::class)->build()['performers'])->toBe([]);
});

it('does not treat dressed backups without ice time as performances', function (): void {
    ($this->game)();
    ($this->box)(1, ['position' => 'G', 'toi_seconds' => 0]);
    foreach (range(2, 5) as $id) {
        ($this->box)($id);
    }
    expect(array_column(app(NhlDashboardPayload::class)->build()['performers'], 'nhl_player_id'))->not->toContain(1);
});

it('reports real team goal averages rather than summing predictions', function (): void {
    ($this->game)();
    $teams = collect(app(NhlDashboardPayload::class)->build()['team_trends'])->keyBy('team');
    expect((float) $teams['TOR']['offense'])->toBe(4.0)->and((float) $teams['TOR']['defense'])->toBe(2.0);
});

it('keeps unavailable special-team boxscore coverage null rather than reporting zero', function (): void {
    ($this->game)();
    $teams = app(NhlDashboardPayload::class)->build()['team_trends'];
    expect($teams[0]['special_teams'])->toBeNull();
});

it('exposes matching news search results without extra provider requests', function (): void {
    $data = app(NhlDashboardPayload::class)->build('Story 1');
    expect($data['search']['stories'])->toHaveCount(1);
    Http::assertSentCount(1);
});

it('replaces the video payload with local line combinations', function (): void {
    $data = app(NhlDashboardPayload::class)->build();
    expect($data)->not->toHaveKey('videos');
    expect($data['line_combinations'])->toBe([]);
    expect($data['links']['line_combinations'])->toContain('/stats/units');
    Http::assertSentCount(1);
});

it('selects team comparison windows from available finished games', function (int $total, int $window, int $currentGames, int $priorGames, float $offense, ?float $delta): void {
    foreach (range(0, $total - 1) as $index) {
        $game = ($this->game)(2026020100 + $index, Carbon::parse('2026-10-21')->subDays($index)->toDateString());
        $game->update(['home_team_score' => [4, 2, 6, 8][intdiv($index, 5)]]);
    }

    $team = collect(app(NhlDashboardPayload::class)->build()['team_trends'])->firstWhere('team', 'TOR');
    expect($team['comparison_games'])->toBe($window)
        ->and($team['games'])->toBe($currentGames)
        ->and($team['previous_games'])->toBe($priorGames)
        ->and((float) $team['offense'])->toBe($offense)
        ->and($team['offense_delta'] === null ? null : (float) $team['offense_delta'])->toBe($delta);

    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.team_trends.0.comparison_games', $window)
        ->where('dashboard.team_trends.0.games', $currentGames)
        ->where('dashboard.team_trends.0.previous_games', $priorGames));
})->with([
    'twenty games uses ten versus ten' => [20, 10, 10, 10, 3.0, -4.0],
    'nineteen games uses five versus five' => [19, 5, 5, 5, 4.0, 2.0],
    'ten games uses five versus five' => [10, 5, 5, 5, 4.0, 2.0],
    'seven games exposes partial previous window' => [7, 5, 5, 2, 4.0, 2.0],
    'five games has no prior comparison' => [5, 5, 5, 0, 4.0, null],
    'three games exposes partial current window' => [3, 5, 3, 0, 4.0, null],
]);


it('reads strictly five-on-five trios from the completed night', function (int $defenders, int $goalies, int $goalieEnd, int $expectedCount, array $positions = ['R', 'C', 'L'], array $expectedNames = ['TOR F2', 'TOR F1', 'TOR F0'], array $drawCounts = []): void {
    ($this->game)();
    $forwardShifts = [];
    foreach (['TOR' => 10, 'BOS' => 6] as $team => $teamId) {
        foreach (['F' => 3, 'D' => $defenders, 'G' => $goalies] as $type => $count) {
            if ($count === 0) {
                continue;
            }
            $unit = DB::table('nhl_units')->insertGetId(['team_abbrev' => $team, 'unit_type' => $type]);
            for ($i = 0; $i < $count; $i++) {
                $player = Player::create(['full_name' => $team.' '.$type.$i, 'first_name' => $team, 'last_name' => $type.$i,
                    'position' => $type === 'F' ? $positions[$i] : $type,
                    'nhl_id' => $type === 'F' ? ($team === 'TOR' ? 9000000 : 9100000) + $i : null]);
                DB::table('nhl_unit_players')->insert(['unit_id' => $unit, 'player_id' => $player->id]);
            }
            $end = $type === 'G' ? $goalieEnd : 360;
            $shift = DB::table('nhl_unit_shifts')->insertGetId([
                'nhl_game_id' => 2026020001, 'unit_id' => $unit, 'team_id' => $teamId, 'team_abbrev' => $team,
                'period' => 1, 'start_time' => '00:00', 'end_time' => '06:00',
                'start_game_seconds' => 0, 'end_game_seconds' => $end, 'seconds' => $end,
            ]);
            if ($type === 'F') {
                $forwardShifts[] = $shift;
            }
        }
    }
    foreach ($drawCounts as $index => $draws) {
        for ($draw = 0; $draw < $draws; $draw++) {
            DB::table('play_by_plays')->insert([
                'nhl_game_id' => 2026020001, 'type_desc_key' => 'faceoff',
                'fo_winning_player_id' => $draw % 2 === 0 ? 9000000 + $index : 9999999,
                'fo_losing_player_id' => $draw % 2 === 0 ? 9999999 : 9000000 + $index,
            ]);
        }
    }
    foreach ([['goal', '1551'], ['missed-shot', '1551'], ['goal', '1541'], ['goal', '1441'], ['goal', '0651']] as [$type, $situation]) {
        $event = DB::table('play_by_plays')->insertGetId([
            'nhl_game_id' => 2026020001, 'type_desc_key' => $type, 'shot_type' => 'wrist',
            'period_type' => 'REG', 'situation_code' => $situation, 'event_owner_team_id' => 10,
        ]);
        foreach ($forwardShifts as $shift) {
            DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
        }
    }
    $rows = app(NhlDashboardPayload::class)->build()['line_combinations'];
    expect($rows)->toHaveCount($expectedCount);
    if ($expectedCount > 0) {
        expect($rows[0]['team'])->toBe('TOR')->and($rows[0]['players'])->toHaveCount(3)
            ->and($rows[0]['players'])->toBe($expectedNames)
            ->and($rows[0]['toi_seconds'])->toBe($goalieEnd)->and($rows[0]['gf'])->toBe(1)
            ->and($rows[0]['ga'])->toBe(0)->and($rows[0]['cf'])->toBe(2)
            ->and($rows[0]['corsi'])->toBe(2)->and($rows[0]['shifts'])->toBe(1)
            ->and((float) $rows[0]['cf_pct'])->toBe(100.0);
        $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('dashboard.line_combinations', 2)->where('dashboard.line_combinations.0.gf', 1)
            ->where('dashboard.line_combinations.0.players', $expectedNames));
    }
})->with([
    'full five on five' => [2, 1, 360, 2],
    'game draws override listed wing position for centre' => [2, 1, 360, 2, ['L', 'R', 'R'], ['TOR F1', 'TOR F0', 'TOR F2'], [12, 0, 1]],
    'tied game draws prefer listed centre and wings' => [2, 1, 360, 2, ['R', 'C', 'L'], ['TOR F2', 'TOR F1', 'TOR F0'], [5, 5, 0]],
    'ambiguous roles retain stable identity order' => [2, 1, 360, 2, ['', '', ''], ['TOR F0', 'TOR F1', 'TOR F2']],
    'multi-position eligibility maximizes matching slots' => [2, 1, 360, 2, ['C/R', 'LW', 'C'], ['TOR F1', 'TOR F2', 'TOR F0']],
    'only time with both goalies counts' => [2, 1, 300, 2],
    'four on four is excluded' => [1, 1, 360, 0],
    'empty nets are excluded' => [2, 0, 360, 0],
]);


it('retains every qualifying performer beyond four without adding nonqualifying fillers', function (): void {
    ($this->game)();
    foreach (range(1, 7) as $id) {
        ($this->box)($id, ['goals' => 2, 'assists' => 1, 'points' => 3]);
    }
    ($this->box)(8, ['goals' => 0, 'assists' => 1, 'points' => 1]);
    $data = app(NhlDashboardPayload::class)->build();
    expect($data['performers'])->toHaveCount(7)
        ->and(array_column($data['performers'], 'qualified'))->toBe(array_fill(0, 7, true))
        ->and(array_column($data['performers'], 'nhl_player_id'))->not->toContain(8);
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('dashboard.performers', 7)->where('dashboard.performers.6.qualified', true));
});

it('retains qualifying goalies alongside every qualifying skater beyond four', function (): void {
    ($this->game)();
    ($this->goalie)(1);
    ($this->goalie)(2);
    foreach (range(3, 7) as $id) {
        ($this->box)($id, ['goals' => 1, 'assists' => 2, 'points' => 3]);
    }
    $rows = app(NhlDashboardPayload::class)->build()['performers'];
    expect($rows)->toHaveCount(7)
        ->and(count(array_filter(array_column($rows, 'goalie'))))->toBe(2)
        ->and(array_column($rows, 'qualified'))->toBe(array_fill(0, 7, true));
});


it('retains all line candidates and counts shared shifts once across other-unit changes', function (): void {
    ($this->game)();
    $makeUnit = function (string $team, string $type, int $count, int $start, int $end): void {
        $unit = DB::table('nhl_units')->insertGetId(['team_abbrev' => $team, 'unit_type' => $type]);
        for ($index = 0; $index < $count; $index++) {
            $player = Player::create(['full_name' => $team.' '.$type.$unit.'-'.$index, 'first_name' => $team, 'last_name' => $type.$index]);
            DB::table('nhl_unit_players')->insert(['unit_id' => $unit, 'player_id' => $player->id]);
        }
        DB::table('nhl_unit_shifts')->insert([
            'nhl_game_id' => 2026020001, 'unit_id' => $unit, 'team_id' => $team === 'TOR' ? 10 : 6, 'team_abbrev' => $team,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '06:00',
            'start_game_seconds' => $start, 'end_game_seconds' => $end, 'seconds' => $end - $start,
        ]);
    };
    foreach (['TOR', 'BOS'] as $team) {
        $makeUnit($team, 'G', 1, 0, 360);
        $makeUnit($team, 'D', 2, 0, 180);
        $makeUnit($team, 'D', 2, 180, 360);
    }
    $makeUnit('BOS', 'F', 3, 0, 360);
    foreach (range(0, 5) as $index) {
        $makeUnit('TOR', 'F', 3, $index * 60, ($index + 1) * 60);
    }
    $rows = app(NhlDashboardPayload::class)->build()['line_combinations'];
    expect($rows)->toHaveCount(7);
    $away = collect($rows)->firstWhere('team', 'BOS');
    expect($away['shifts'])->toBe(1)->and($away['toi_seconds'])->toBe(360);
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('dashboard.line_combinations', 7));
});


it('shows the 25 newest-created injury reports and includes anticipated return dates', function (): void {
    foreach (range(28, 1) as $index) {
        \App\Models\NhlPlayerInjury::create([
            'player_name' => 'Injured '.$index, 'availability' => 'out', 'evidence_level' => 'reported',
            'sources' => [], 'first_observed_at' => '2026-09-01 12:00:00',
            'last_observed_at' => Carbon::parse('2026-10-22')->subHours(29 - $index),
            'last_seen_at' => '2026-10-22 12:00:00',
            'created_at' => Carbon::parse('2026-10-22')->subDays($index),
            'anticipated_return_date' => $index === 1 ? '2026-10-29' : null,
        ]);
    }
    $data = app(NhlDashboardPayload::class)->build();
    expect(array_column($data['injuries'], 'name'))->toBe(array_map(fn (int $index): string => 'Injured '.$index, range(1, 25)))
        ->and($data['injuries'][0]['anticipated_return_date'])->toBe('2026-10-29')
        ->and($data['injuries'][1]['anticipated_return_date'])->toBeNull();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('dashboard.injuries', 25)
        ->where('dashboard.injuries.0.name', 'Injured 1')
        ->where('dashboard.injuries.24.name', 'Injured 25')
        ->where('dashboard.injuries.0.anticipated_return_date', '2026-10-29')
        ->where('dashboard.injuries.1.anticipated_return_date', null));
});


it('retains downward player trends beyond the first hundred upward comparisons', function (): void {
    $rows = [];
    for ($day = 0; $day < 6; $day++) {
        $gameId = 2026020100 + $day;
        ($this->game)($gameId, Carbon::parse('2026-10-21')->subDays($day)->toDateString());
        for ($player = 1; $player <= 130; $player++) {
            $down = $player > 105;
            $rows[] = [
                'nhl_game_id' => $gameId, 'nhl_player_id' => 9000000 + $player, 'nhl_team_id' => 10,
                'player_name' => 'Trend Player '.$player, 'position' => 'C', 'toi_seconds' => 1200,
                'goals' => 0, 'assists' => 0, 'points' => ($day < 5) !== $down ? 2 : 0, 'sog' => 2,
            ];
        }
    }
    DB::table('nhl_boxscores')->insert($rows);
    $data = app(NhlDashboardPayload::class)->build();
    expect($data['player_trends'])->toHaveCount(130)
        ->and(collect($data['player_trends'])->where('delta', '<', 0))->toHaveCount(25);
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('dashboard.player_trends', 130)
        ->where('dashboard.player_trends.129.delta', -2));
});


it('publishes true team percentage changes without replacing absolute deltas', function (int $current, int $prior, ?float $percentage): void {
    foreach (range(0, 9) as $index) {
        $gameId = 2026020200 + $index;
        $goals = $index < 5 ? $current : $prior;
        ($this->game)($gameId, Carbon::parse('2026-10-21')->subDays($index)->toDateString())
            ->update(['home_team_score' => $goals, 'away_team_score' => $goals]);
        ($this->box)(8000000 + $index, ['power_play_goals' => $goals], $gameId);
    }
    $this->assertDatabaseCount('nhl_games', 10);
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020200, 'power_play_goals' => $current]);
    $this->get(route('welcome'))->assertOk()->assertInertia(function (Assert $page) use ($current, $prior, $percentage): void {
        foreach (['offense', 'defense', 'special_teams'] as $metric) {
            $page->where(
                'dashboard.team_trends.0.'.$metric.'_delta_pct',
                fn ($value): bool => $percentage === null ? $value === null : is_numeric($value) && (float) $value === $percentage
            )
                ->where('dashboard.team_trends.0.'.$metric.'_delta', $current - $prior);
        }
    });
})->with([
    'increase' => [3, 2, 50.0],
    'decrease' => [1, 2, -50.0],
    'unchanged' => [2, 2, 0.0],
    'dropped to zero' => [0, 2, -100.0],
    'zero prior' => [2, 0, null],
    'both zero' => [0, 0, null],
]);

it('keeps team percentage changes unavailable without comparison or PP coverage', function (): void {
    ($this->game)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.team_trends.0.offense_delta_pct', null)
        ->where('dashboard.team_trends.0.defense_delta_pct', null)
        ->where('dashboard.team_trends.0.special_teams_delta_pct', null));
    Cache::flush();
    foreach (range(1, 9) as $index) {
        ($this->game)(2026020001 + $index, Carbon::parse('2026-10-21')->subDays($index)->toDateString());
    }
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.team_trends.0.offense_delta_pct', 0)
        ->where('dashboard.team_trends.0.special_teams_delta_pct', null));
});


it('selects Top Players defaults in Eastern time independently of the facts cache', function (string $time, string $tab, string $date): void {
    $this->travelTo(Carbon::parse($time, 'America/Toronto'));
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.default_tab', $tab)->where('dashboard.top_players.date', $date));
})->with([
    ['2026-10-22 02:59:00', 'tonight', '2026-10-21'],
    ['2026-10-22 03:00:00', 'last_night', '2026-10-22'],
    ['2026-10-22 10:59:00', 'last_night', '2026-10-22'],
    ['2026-10-22 11:00:00', 'tonight', '2026-10-22'],
    ['2026-07-22 03:00:00', 'last_night', '2026-07-22'],
]);

it('publishes one card per requested stat with independent leaders and honest missing metrics', function (): void {
    ($this->game)();
    ($this->box)(1, ['goals' => 3, 'assists' => 0, 'points' => 3, 'sog' => 4]);
    ($this->box)(2, ['goals' => 1, 'assists' => 4, 'points' => 5, 'sog' => 9, 'hits' => 7, 'blocks' => 4]);
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_player_id' => 2, 'hits' => 7]);
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.last_night.skaters', function ($cards): bool {
            $cards = collect($cards);
            return $cards->pluck('label')->all() === ['G', 'A', 'PTS', 'SOG', 'Hits', 'Blocks', 'SATF', 'SATA', 'xGF', 'xGA']
                && $cards[0]['player']['nhl_player_id'] === 1 && $cards[1]['player']['nhl_player_id'] === 2
                && $cards[4]['value'] === 7 && $cards[6]['player'] === null;
        })->has('dashboard.top_players.boards.last_night.goalies', 9));
});

it('selects Tonight by current membership and supported injuries while retaining historical leaders', function (): void {
    ($this->game)();
    ($this->game)(2026020002, '2026-10-22', 'FUT');
    Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'nhl_team_id' => 10, 'team_abbrev' => 'TOR', 'full_name' => 'Current Player']);
    Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 2, 'nhl_team_id' => 28, 'team_abbrev' => 'SJS', 'full_name' => 'Traded Player']);
    ($this->box)(1, ['goals' => 1]);
    ($this->box)(2, ['goals' => 4]);
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.0.player.nhl_player_id', 1)
        ->where('dashboard.top_players.boards.last_night.skaters.0.player.nhl_player_id', 2));
    \App\Models\NhlPlayerInjury::create(['nhl_player_id' => 1, 'team_abbrev' => 'TOR', 'player_name' => 'Current Player',
        'availability' => 'out', 'evidence_level' => 'reported', 'sources' => [], 'first_observed_at' => now(), 'last_observed_at' => now(), 'last_seen_at' => now()]);
    Cache::flush();
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.0.player', null)
        ->where('dashboard.top_players.boards.last_night.skaters.0.player.nhl_player_id', 2));
});

it('keeps Tonight fixed at ten appearances while saved Trending windows remain independent', function (): void {
    Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'nhl_team_id' => 10, 'team_abbrev' => 'TOR', 'full_name' => 'Player One']);
    ($this->game)(2026020300, '2026-10-22', 'FUT');
    foreach (range(0, 11) as $index) {
        $id = 2026020200 + $index;
        ($this->game)($id, Carbon::parse('2026-10-21')->subDays($index)->toDateString());
        ($this->box)(1, ['goals' => $index < 5 ? 1 : 2], $id);
    }
    ($this->prepareTop)(['top_games' => 5]);
    $this->get(route('welcome', ['top_games' => 5]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.trending.skaters', [])
        ->where('dashboard.top_players.boards.tonight.skaters.0.value', 15));
    ($this->prepareTop)(['top_games' => 20, 'top_start' => '2026-10-10', 'top_end' => '2026-10-12']);
    $this->get(route('welcome', ['top_games' => 20, 'top_start' => '2026-10-10', 'top_end' => '2026-10-12']))
        ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('dashboard.top_players.default_tab', 'trending')
            ->where('dashboard.top_players.boards.trending.skaters', [])
            ->where('dashboard.top_players.trends.status', 'preparing')
            ->where('dashboard.top_players.boards.tonight.skaters.0.value', 15));
});

it('rejects invalid Top Players controls before provider work', function (array $query): void {
    $this->getJson(route('welcome', $query))->assertUnprocessable();
    Http::assertNothingSent();
})->with([
    [['top_games' => 7]], [['top_start' => '2026-10-01']], [['top_end' => '2026-10-01']],
    [['top_start' => '2026-10-20', 'top_end' => '2026-10-01']],
    [['top_start' => '2026-10-20', 'top_end' => '2026-10-23']],
    [['top_start' => '2022-10-01', 'top_end' => '2026-10-21']],
]);

it('pools goalie save percentage and GAA by shots and seconds and uses recorded decisions', function (): void {
    $player = Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'full_name' => 'Goalie']);
    foreach ([[2026020001, '2026-10-21', 600, 10, 0, 'W'], [2026020002, '2026-10-20', 3600, 30, 3, 'L']] as [$id, $date, $toi, $sa, $ga, $decision]) {
        ($this->game)($id, $date);
        ($this->box)(1, ['position' => 'G', 'toi_seconds' => $toi, 'shots_against' => $sa, 'saves' => $sa - $ga, 'goals_against' => $ga], $id);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => $player->nhl_id, 'nhl_team_id' => 10, 'toi' => $toi, 'goalie_decision' => $decision]);
    }
    ($this->tonightRoster)();
    ($this->prepareTop)();
    $cards = collect(app(NhlDashboardPayload::class)->build()['top_players']['boards']['tonight']['goalies'])->keyBy('metric');
    expect((float) $cards['sv_pct']['value'])->toBe(37 / 40)
        ->and((float) $cards['gaa']['value'])->toBe(3 * 3600 / 4200)
        ->and($cards['wins']['value'])->toBe(1)->and($cards['gp']['value'])->toBe(2)
        ->and($cards['gsax']['player'])->toBeNull();
});

it('uses on-ice attempt summaries independently of the players individual shots', function (): void {
    ($this->game)();
    $player = Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'full_name' => 'On Ice Player']);
    ($this->box)(1, ['sog' => 2]);
    foreach ([['EV', 20, 12], ['PP', 8, 2]] as [$strength, $satf, $sata]) {
        DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001, 'player_id' => $player->id,
            'nhl_player_id' => 1, 'strength' => $strength, 'toi' => 500, 'satf' => $satf, 'sata' => $sata]);
    }
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.last_night.skaters.3.value', 2)
        ->where('dashboard.top_players.boards.last_night.skaters.6.value', 28)
        ->where('dashboard.top_players.boards.last_night.skaters.7.value', 14)
        ->where('dashboard.top_players.boards.last_night.skaters.8.player', null));
});

it('deduplicates on-ice xG links and reads current scores with canonical precedence and sample semantics', function (bool $scored, string $source, bool $legacy = false, bool $sogMiss = false, bool $mismatch = false): void {
    ($this->game)();
    $player = Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'full_name' => 'On Ice Player']);
    ($this->box)(1);
    DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001, 'player_id' => $player->id,
        'nhl_player_id' => 1, 'strength' => 'EV', 'toi' => 1200, 'satf' => $mismatch ? 0 : 1, 'sata' => 0]);
    $model = DB::table('nhl_expected_goals_models')->insertGetId(['name' => 'top-card-goals', 'version' => 'test',
        'prediction_target' => 'goal', 'status' => 'draft', 'trained_at' => now(), 'feature_config' => json_encode(['sample_mode' => $sogMiss ? 'sog' : 'sat'])]);
    $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001, 'type_desc_key' => $sogMiss ? 'missed-shot' : 'shot-on-goal', 'period' => 1, 'period_type' => 'REG']);
    $fact = DB::table('nhl_shot_attempts_facts')->insertGetId(['nhl_game_id' => 2026020001, 'play_by_play_id' => $event,
        'team_id' => 10, 'opponent_team_id' => 6, 'shooter_player_id' => 1, 'period_type' => 'REG', 'attempt_result' => $sogMiss ? 'missed' : 'saved', 'is_shot_on_goal' => ! $sogMiss]);
    if ($source === 'legacy' || $legacy) {
        DB::table('nhl_shot_attempt_predictions')->insert(['nhl_game_id' => 2026020001, 'shot_attempt_fact_id' => $fact, 'play_by_play_id' => $event,
            'expected_goals_model_id' => $model, 'prediction_target' => 'goal', 'is_scored' => $legacy || $scored, 'xg' => $legacy ? .99 : .25]);
    }
    if ($source === 'current') {
        DB::table('nhl_shot_attempt_model_scores')->insert(['nhl_game_id' => 2026020001, 'shot_attempt_fact_id' => $fact, 'play_by_play_id' => $event,
            'expected_goals_model_id' => $model, 'prediction_target' => 'goal', 'is_scored' => $scored, 'probability' => .25]);
        $this->assertDatabaseHas('nhl_shot_attempt_model_scores', ['shot_attempt_fact_id' => $fact, 'is_scored' => $scored]);
    }
    foreach (range(1, 2) as $index) {
        $unit = DB::table('nhl_units')->insertGetId(['team_abbrev' => 'TOR', 'unit_type' => 'F']);
        $shift = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001, 'unit_id' => $unit, 'team_id' => 10,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '20:00', 'start_game_seconds' => 0, 'end_game_seconds' => 1200, 'seconds' => 1200]);
        DB::table('nhl_unit_shift_players')->insert(['unit_shift_id' => $shift, 'player_id' => $player->id]);
        DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    }
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.8.value', null)
        ->where('dashboard.top_players.boards.last_night.skaters.8.value', fn ($value): bool => $scored && ! $mismatch ? (float) $value === ($sogMiss ? 0.0 : .25) : $value === null));
})->with([
    'legacy score retained' => [true, 'legacy'],
    'legacy unscored unavailable' => [false, 'legacy'],
    'current scores without legacy rows' => [true, 'current'],
    'current replaces legacy' => [true, 'current', true],
    'current exclusion blocks legacy fallback' => [false, 'current', true],
    'SOG sample gives non-SOG zero goal expectation' => [true, 'current', false, true],
    'zero summary cannot hide positive event exposure' => [true, 'current', false, false, true],
]);


it('does not dispatch pregame or prediction jobs while reading Top Players', function (): void {
    \Illuminate\Support\Facades\Bus::fake();
    ($this->game)();
    ($this->box)(1);
    $this->get(route('welcome'))->assertOk();
    \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class, 1);
    expect(\Illuminate\Support\Facades\Bus::dispatched(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class))->toHaveCount(1);
    \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\RunNhlGamePredictionJob::class);
});


it('returns ten independent ranked players with matching per-game denominators', function (): void {
    ($this->game)();
    foreach (range(1, 12) as $id) {
        ($this->box)($id, ['goals' => $id]);
    }
    $this->assertDatabaseCount('nhl_boxscores', 12);
    ($this->tonightRoster)();
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.0.leaders', function ($leaders): bool {
            $leaders = collect($leaders);
            return $leaders->count() === 10 && $leaders->pluck('player.nhl_player_id')->all() === range(12, 3)
                && (float) $leaders[0]['value'] === 12.0 && (float) $leaders[0]['per_game'] === 12.0;
        })
        ->where('dashboard.top_players.boards.tonight.skaters.0.value', 12)
        ->where('dashboard.top_players.boards.tonight.skaters.0.per_game', fn ($value): bool => (float) $value === 12.0));
});

it('uses the actual sample for per-game totals without dividing goalie rates again', function (): void {
    foreach ([[2026020001, '2026-10-21', 3], [2026020002, '2026-10-20', 1]] as [$id, $date, $goals]) {
        ($this->game)($id, $date);
        ($this->box)(1, ['goals' => $goals], $id);
        ($this->box)(2, ['position' => 'G', 'saves' => 19, 'shots_against' => 20, 'goals_against' => 1, 'toi_seconds' => 3600], $id);
    }
    ($this->tonightRoster)();
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.0.value', 4)
        ->where('dashboard.top_players.boards.tonight.skaters.0.per_game', fn ($value): bool => (float) $value === 2.0)
        ->where('dashboard.top_players.boards.tonight.goalies.6.per_game', null)
        ->where('dashboard.top_players.boards.tonight.goalies.7.per_game', null));
});


it('keeps Tonight historical stats strictly before its slate even when a game has already finished', function (): void {
    Player::create(['first_name' => 'Test', 'last_name' => 'Player', 'nhl_id' => 1, 'nhl_team_id' => 10, 'team_abbrev' => 'TOR', 'full_name' => 'Player One']);
    ($this->game)(2026020300, '2026-10-22');
    ($this->box)(1, ['goals' => 99], 2026020300);
    foreach (range(0, 9) as $index) {
        ($this->game)(2026020200 + $index, Carbon::parse('2026-10-21')->subDays($index)->toDateString());
        ($this->box)(1, ['goals' => 1], 2026020200 + $index);
    }
    ($this->prepareTop)();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.boards.tonight.skaters.0.value', 10)
        ->where('dashboard.top_players.boards.trending.skaters', []));
});


it('returns a cold homepage without reading Top Players score tables and coalesces its background admission', function (): void {
    ($this->game)();
    ($this->box)(1);
    DB::enableQueryLog();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('dashboard.performers')->where('dashboard.top_players.preparation_status', 'preparing')
        ->where('dashboard.top_players.boards.trending', ['skaters' => [], 'goalies' => []]));
    $this->get(route('welcome'))->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($queries->filter(fn ($query): bool => str_contains($query, 'nhl_shot_attempt_model_scores')))->toHaveCount(0);
    \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class, 1);
});

it('retains stale cards during one background refresh instead of recalculating them on a visit', function (): void {
    ($this->game)();
    ($this->box)(1, ['goals' => 2]);
    ($this->prepareTop)();
    $this->travel(6)->minutes();
    DB::table('nhl_boxscores')->where('nhl_player_id', 1)->update(['goals' => 5]);
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.preparation_status', 'refreshing')
        ->where('dashboard.top_players.boards.last_night.skaters.0.value', 2));
    $this->get(route('welcome'))->assertOk();
    \Illuminate\Support\Facades\Bus::assertDispatchedTimes(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class, 1);
});

it('commits one source game per background step and publishes only after all steps finish', function (): void {
    ($this->game)();
    ($this->box)(1);
    ($this->box)(2);
    ($this->game)(2026020002, '2026-10-20');
    ($this->box)(1, [], 2026020002);
    ($this->box)(2, [], 2026020002);
    ($this->tonightRoster)();
    $pages = app(NhlDashboardPayload::class);
    $filters = ['games' => 5, 'start' => null, 'end' => null];
    $key = $pages->topPlayersCacheKey('2026-10-22', $filters);
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeFalse();
    expect(Cache::get($key.':work')['cursor'])->toBe(0)
        ->and(Cache::get($key.':work')['ids'])->toBe([2026020001, 2026020002]);
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeFalse();
    expect(Cache::get($key.':work')['cursor'])->toBe(1)->and(Cache::get($key))->toBeNull();
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeFalse();
    expect(Cache::get($key.':work')['cursor'])->toBe(2)->and(Cache::get($key))->toBeNull();
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeTrue();
    expect(Cache::get($key)['boards']['tonight']['skaters'][0]['player']['sample_games'])->toBe(2);
});

it('retains published cards on failed refresh and pauses automatic retry admission during cooldown', function (): void {
    ($this->game)();
    ($this->box)(1);
    ($this->prepareTop)();
    $pages = app(NhlDashboardPayload::class);
    $pages->failTopPlayersPreparation('2026-10-22', ['games' => 5, 'start' => null, 'end' => null]);
    $this->travel(6)->seconds();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.preparation_status', 'failed')->has('dashboard.top_players.boards.last_night.skaters', 10));
    \Illuminate\Support\Facades\Bus::assertNotDispatched(\App\Jobs\RefreshNhlDashboardTopPlayersJob::class);
});

it('routes Top Players preparation asynchronously to leaderboard with stable unique scope', function (): void {
    $filters = ['games' => 5, 'start' => null, 'end' => null];
    $job = new \App\Jobs\RefreshNhlDashboardTopPlayersJob('2026-10-22', $filters);
    expect($job->connection)->toBe('redis')->and($job->queue)->toBe('leaderboard')
        ->and($job->uniqueId())->toBe((new \App\Jobs\RefreshNhlDashboardTopPlayersJob('2026-10-22', $filters))->uniqueId())
        ->and($job->failOnTimeout)->toBeTrue()->and($job->maxExceptions)->toBe(3);
});


it('resumes sparse saved game lists from their completed-game count without repeating committed pages', function (): void {
    ($this->game)();
    ($this->box)(1);
    ($this->game)(2026020002, '2026-10-20');
    ($this->box)(1, [], 2026020002);
    $pages = app(NhlDashboardPayload::class);
    $filters = ['games' => 5, 'start' => null, 'end' => null];
    $key = $pages->topPlayersCacheKey('2026-10-22', $filters);
    Cache::put($key.':work', ['ids' => [0 => 2026020001, 40 => 2026020002], 'cursor' => 1, 'model' => null], 86400);
    $committed = [[], []];
    Cache::put($key.':game:2026020001', $committed, 86400);
    DB::enableQueryLog();
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeFalse();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    expect(collect($queries)->filter(fn ($query): bool => str_starts_with(strtolower(ltrim($query['query'])), 'select')))->toHaveCount(0)
        ->and(Cache::get($key.':work')['ids'])->toBe([2026020001, 2026020002])
        ->and(Cache::get($key.':work')['cursor'])->toBe(2)
        ->and(Cache::get($key.':game:2026020001'))->toBe($committed)
        ->and(Cache::get($key.':game:2026020002'))->toBe([[], []]);
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeTrue();
    $this->get(route('welcome'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboard.top_players.preparation_status', 'ready')
        ->where('dashboard.top_players.boards.last_night.skaters.0.player.sample_games', 1));
});

it('normalizes a sparse checkpoint already at publication without restarting its completed pages', function (): void {
    ($this->game)();
    ($this->box)(1);
    $pages = app(NhlDashboardPayload::class);
    $filters = ['games' => 5, 'start' => null, 'end' => null];
    $key = $pages->topPlayersCacheKey('2026-10-22', $filters);
    Cache::put($key.':work', ['ids' => [42 => 2026020001], 'cursor' => 1, 'model' => null], 86400);
    Cache::put($key.':game:2026020001', [[], []], 86400);
    expect($pages->advanceTopPlayersPreparation('2026-10-22', $filters))->toBeTrue()
        ->and(Cache::get($key.':work'))->toBeNull()
        ->and(Cache::get($key)['boards']['last_night']['skaters'][0]['player']['sample_games'])->toBe(1);
});
