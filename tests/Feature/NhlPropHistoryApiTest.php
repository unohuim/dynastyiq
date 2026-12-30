<?php

declare(strict_types=1);

use App\Models\ApiClient;
use App\Services\ImportNhlBoxscore;
use App\Services\NhlRightRailService;
use App\Services\NhlStartingGoalieSelector;
use App\Services\NhlTierOneHealth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 12:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $health = Mockery::mock(NhlTierOneHealth::class)->makePartial();
    $health->shouldReceive('cache')->andReturn(Cache::store('array'));
    app()->instance(NhlTierOneHealth::class, $health);
    $this->health = $health;
    $this->token = 'prop-history-fixture';
    $this->client = ApiClient::query()->create(['name' => 'Props', 'slug' => 'props',
        'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->makePlayer = function (int $id, bool $goalie = false): void {
        DB::table('players')->insert(['nhl_id' => $id, 'first_name' => 'History', 'last_name' => (string) $id,
            'full_name' => 'History '.$id, 'is_goalie' => $goalie, 'nhl_team_id' => 99,
            'created_at' => now(), 'updated_at' => now()]);
    };
    ($this->makePlayer)(8470001);
    $this->targetId = 2026020900;
    $this->nextGame = 2026020001;
    $this->makeGame = function (int $id, string $date, array $extra = []): void {
        DB::table('nhl_games')->insert(array_replace(['nhl_game_id' => $id, 'season_id' => '20262027',
            'game_type' => 2, 'game_date' => $date, 'game_dow' => 'Thursday', 'game_month' => 'December',
            'start_time_utc' => $date.' 23:00:00', 'game_state' => 'OFF', 'home_team_id' => 1, 'away_team_id' => 2,
            'home_team_abbrev' => 'BOS', 'away_team_abbrev' => 'BUF', 'created_at' => now(), 'updated_at' => now()], $extra));
    };
    ($this->makeGame)($this->targetId, '2026-12-10', ['game_state' => 'FUT']);
    $this->confirm = function (int $gameId, array $overrides = []): void {
        $season = (string) DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('season_id');
        $key = $this->health->key($season, 2);
        $saved = Cache::store('array')->get($key, []);
        $saved['rows'][$gameId]['sources']['boxscore'] = array_replace(['coverage' => 'complete',
            'quality' => 'pass', 'checked_at' => now()->toIso8601String()], $overrides);
        Cache::store('array')->forever($key, $saved);
    };
    $this->appearance = function (int $daysAgo, int $sog = 4, array $box = [], array $game = []): int {
        $id = $this->nextGame++;
        ($this->makeGame)($id, now()->subDays($daysAgo)->toDateString(), $game);
        DB::table('nhl_boxscores')->insert(array_replace(['nhl_game_id' => $id, 'nhl_player_id' => 8470001,
            'nhl_team_id' => 2, 'position' => 'F', 'toi_seconds' => 900, 'sog' => $sog,
            'created_at' => now(), 'updated_at' => now()], $box));
        ($this->confirm)($id);

        return $id;
    };
    $this->selection = ['selection_id' => 's1', 'subject_type' => 'player', 'nhl_player_id' => 8470001,
        'market_key' => 'player_shots_on_goal', 'unit' => 'shots_on_goal', 'selection_key' => 'over', 'line' => 3.5,
        'period_key' => 'full_game', 'includes_overtime' => true, 'includes_shootout' => false,
        'participation_rule' => 'played'];
    $this->input = ['nhl_game_id' => $this->targetId, 'selections' => [$this->selection]];
    $this->readHistory = fn (array $overrides = []) => $this->withToken($this->token)
        ->getJson('/api/nhl-prop-history?'.http_build_query(array_replace($this->input, $overrides)));
});

it('requires a partner bearer token', function (): void {
    $this->getJson('/api/nhl-prop-history?'.http_build_query($this->input))->assertUnauthorized();
});

it('rejects an invalid partner token', function (): void {
    $this->withToken('invalid')->getJson('/api/nhl-prop-history?'.http_build_query($this->input))->assertForbidden();
});

it('rejects revoked partner credentials', function (): void {
    $this->client->update(['revoked_at' => now()]);
    ($this->readHistory)()->assertForbidden();
});

it('denies clients that only have reference scope', function (): void {
    $this->client->update(['scopes' => ['nhl-reference:read']]);
    ($this->readHistory)()->assertForbidden();
});

it('allows statistics clients without a user or community membership', function (): void {
    ($this->readHistory)()->assertOk()->assertJsonPath('contract_version', 'nhl-prop-history.v1');
});

it('requires a game identifier and at least one selection', function (): void {
    ($this->readHistory)(['nhl_game_id' => null, 'selections' => []])->assertUnprocessable()
        ->assertJsonValidationErrors(['nhl_game_id', 'selections']);
});

it('returns not found for an unknown target game', function (): void {
    ($this->readHistory)(['nhl_game_id' => 999])->assertNotFound();
});

it('rejects unsupported target competitions', function (): void {
    DB::table('nhl_games')->where('nhl_game_id', $this->targetId)->update(['game_type' => 3]);
    ($this->readHistory)()->assertUnprocessable();
});

it('rejects unsupported market scope instead of substituting full game results', function (string $field, mixed $value): void {
    ($this->readHistory)(['selections' => [array_replace($this->selection, [$field => $value])]])
        ->assertUnprocessable()->assertJsonValidationErrors(['selections.0.'.$field]);
})->with([
    ['market_key', 'player_goals'], ['subject_type', 'team'], ['unit', 'attempts'],
    ['selection_key', 'yes'], ['period_key', 'first_period'],
    ['includes_overtime', false], ['includes_shootout', true], ['participation_rule', 'started'],
]);

it('rejects malformed lines and invalid player identifiers', function (string $field, mixed $value): void {
    ($this->readHistory)(['selections' => [array_replace($this->selection, [$field => $value])]])
        ->assertUnprocessable()->assertJsonValidationErrors(['selections.0.'.$field]);
})->with([['line', -1], ['line', 1001], ['line', '3.555'], ['line', '3e1'], ['line', []], ['nhl_player_id', 0]]);

it('rejects duplicate selection ids', function (): void {
    ($this->readHistory)(['selections' => [$this->selection, $this->selection]])->assertUnprocessable();
});

it('bounds the batch and validates every window', function (): void {
    $selections = array_map(fn ($i): array => array_replace($this->selection, ['selection_id' => 's'.$i]), range(1, 21));
    ($this->readHistory)(['selections' => $selections, 'windows' => [1]])->assertUnprocessable()
        ->assertJsonValidationErrors(['selections', 'windows.0']);
});

it('requires an explicit timezone and refuses a future as of', function (string $asOf): void {
    ($this->readHistory)(['as_of' => $asOf])->assertUnprocessable()->assertJsonValidationErrors(['as_of']);
})->with(['2026-12-09T12:00:00', '2026-12-11T12:00:00Z']);

it('returns default windows in oldest to newest display order', function (): void {
    foreach (range(1, 6) as $day) {
        ($this->appearance)($day, $day);
    }
    $response = ($this->readHistory)()->assertOk()->assertJsonPath('results.0.status', 'available');
    expect(array_column($response->json('results.0.windows'), 'window'))->toBe([5, 10, 20]);
    expect(array_column($response->json('results.0.windows.0.games'), 'value'))->toBe([5, 4, 3, 2, 1]);
});

it('grades four SOG as a hit over three point five', function (): void {
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.hits', 1)
        ->assertJsonPath('results.0.windows.0.games.0.grade', 'hit');
});

it('grades integer equality as a push on either side', function (string $side): void {
    ($this->appearance)(1, 3);
    ($this->readHistory)(['selections' => [array_replace($this->selection, ['line' => 3, 'selection_key' => $side])]])
        ->assertOk()->assertJsonPath('results.0.windows.0.pushes', 1)
        ->assertJsonPath('results.0.windows.0.graded', 0)->assertJsonPath('results.0.windows.0.hit_rate', null);
})->with(['over', 'under']);

it('grades under selections independently from over selections', function (): void {
    ($this->appearance)(1, 2);
    $under = array_replace($this->selection, ['selection_id' => 'under', 'selection_key' => 'under']);
    ($this->readHistory)(['selections' => [$this->selection, $under]])->assertOk()
        ->assertJsonPath('results.0.windows.0.misses', 1)->assertJsonPath('results.1.windows.0.hits', 1);
});

it('excludes pushes and unavailable results from the hit rate', function (): void {
    foreach ([4, 5, 2, 3, 6] as $offset => $sog) {
        $id = ($this->appearance)($offset + 1, $sog);
    }
    ($this->confirm)($id, ['quality' => 'fail']);
    ($this->readHistory)(['selections' => [array_replace($this->selection, ['line' => 3])]])->assertOk()
        ->assertJsonPath('results.0.windows.0.hits', 2)->assertJsonPath('results.0.windows.0.misses', 1)
        ->assertJsonPath('results.0.windows.0.pushes', 1)->assertJsonPath('results.0.windows.0.unavailable', 1)
        ->assertJsonPath('results.0.windows.0.graded', 3)->assertJsonPath('results.0.windows.0.hit_rate', 2 / 3);
});

it('retains verified zero SOG rather than treating it as missing', function (): void {
    ($this->appearance)(1, 0);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.value', 0)
        ->assertJsonPath('results.0.windows.0.misses', 1);
});

it('skips confirmed non appearances without using a window slot or breaking a streak', function (): void {
    ($this->appearance)(1, 4);
    ($this->appearance)(2, 0, ['toi_seconds' => 0]);
    ($this->appearance)(3, 5);
    ($this->appearance)(4, 1);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.non_appearances_skipped', 1)
        ->assertJsonPath('results.0.windows.0.eligible_games', 3)->assertJsonPath('results.0.streak.length', 2);
});

it('does not skip a zero exposure row whose source check failed', function (): void {
    $id = ($this->appearance)(1, 0, ['toi_seconds' => 0]);
    ($this->confirm)($id, ['quality' => 'fail']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.non_appearances_skipped', 0)
        ->assertJsonPath('results.0.windows.0.unavailable', 1);
});

it('reports unknown exposure as unavailable rather than a non appearance', function (): void {
    ($this->appearance)(1, 4, ['toi_seconds' => null, 'toi' => null]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.reason', 'participation_unknown');
});

it('uses a valid stored clock when normalized exposure is absent', function (): void {
    ($this->appearance)(1, 4, ['toi_seconds' => null, 'toi' => '15:01']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.hits', 1);
});

it('keeps known appearances with missing boxscores as unavailable', function (): void {
    $id = ($this->appearance)(1, 4);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => 8470001,
        'nhl_team_id' => 2, 'toi' => 900, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('nhl_boxscores')->where('nhl_game_id', $id)->delete();
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.unavailable', 1)
        ->assertJsonPath('results.0.windows.0.games.0.reason', 'missing_boxscore');
});

it('does not certify unchecked source records or replace them with zero', function (): void {
    $id = ($this->appearance)(1, 4);
    ($this->confirm)($id, ['quality' => 'unchecked']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.status', 'partial')
        ->assertJsonPath('results.0.windows.0.games.0.value', null)
        ->assertJsonPath('results.0.windows.0.games.0.reason', 'source_unconfirmed');
});

it('refuses a source confirmation older than the current boxscore', function (): void {
    $id = ($this->appearance)(1, 4);
    ($this->confirm)($id, ['checked_at' => now()->subMinute()->toIso8601String()]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.reason', 'source_check_stale');
});

it('counts the full current streak beyond the largest visible window', function (): void {
    foreach (range(1, 24) as $day) {
        ($this->appearance)($day, $day === 24 ? 1 : 4);
    }
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.streak.length', 23)
        ->assertJsonPath('results.0.streak.complete', true)->assertJsonCount(20, 'results.0.windows.2.games');
});

it('breaks a confirmed streak at a push or unavailable appearance', function (string $boundary): void {
    ($this->appearance)(1, 4);
    $id = ($this->appearance)(2, 3);
    ($this->appearance)(3, 5);
    if ($boundary === 'unavailable') {
        ($this->confirm)($id, ['quality' => 'fail']);
    }
    ($this->readHistory)(['selections' => [array_replace($this->selection, ['line' => 3])]])->assertOk()
        ->assertJsonPath('results.0.streak.length', 1)->assertJsonPath('results.0.streak.end_reason', $boundary);
})->with(['push', 'unavailable']);

it('marks streaks that reach the stored boundary as lower bounds', function (): void {
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.streak.length', 1)
        ->assertJsonPath('results.0.streak.complete', false)->assertJsonPath('results.0.streak.end_reason', 'stored_history_boundary');
});

it('excludes the target day later days live games and playoffs', function (): void {
    ($this->appearance)(0, 8);
    ($this->appearance)(-1, 8);
    ($this->appearance)(1, 8, [], ['game_state' => 'LIVE']);
    ($this->appearance)(2, 8, [], ['game_type' => 3]);
    ($this->appearance)(3, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.eligible_games', 1);
});

it('limits future target history to the requested as of calendar boundary', function (): void {
    ($this->appearance)(1, 8);
    ($this->appearance)(3, 4);
    ($this->readHistory)(['as_of' => '2026-12-08T18:00:00Z'])->assertOk()
        ->assertJsonPath('history_cutoff_date_exclusive', '2026-12-08')
        ->assertJsonPath('results.0.windows.0.eligible_games', 1);
});

it('clamps past game history to its own pregame boundary', function (): void {
    DB::table('nhl_games')->where('nhl_game_id', $this->targetId)
        ->update(['game_date' => '2026-12-08', 'start_time_utc' => '2026-12-08 23:00:00']);
    ($this->appearance)(1, 8);
    ($this->appearance)(3, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('history_cutoff_date_exclusive', '2026-12-08')
        ->assertJsonPath('results.0.windows.0.eligible_games', 1);
});

it('preserves historical teams and crosses regular season boundaries', function (): void {
    ($this->appearance)(1, 4, ['nhl_team_id' => 1], ['season_id' => '20252026']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.nhl_team_id', 1)
        ->assertJsonPath('results.0.windows.0.games.0.opponent_nhl_team_id', 2)
        ->assertJsonPath('results.0.windows.0.games.0.venue', 'home')
        ->assertJsonPath('results.0.windows.0.games.0.season_id', '20252026');
});

it('isolates subjects and returns partial batch success for missing players and goalies', function (): void {
    ($this->appearance)(1, 4);
    ($this->makePlayer)(8470002, true);
    $missing = array_replace($this->selection, ['selection_id' => 'missing', 'nhl_player_id' => 999]);
    $goalie = array_replace($this->selection, ['selection_id' => 'goalie', 'nhl_player_id' => 8470002]);
    ($this->readHistory)(['selections' => [$this->selection, $missing, $goalie]])->assertOk()
        ->assertJsonPath('results.0.windows.0.hits', 1)->assertJsonPath('results.1.reason', 'player_not_found')
        ->assertJsonPath('results.2.reason', 'goalie_not_supported');
});

it('returns empty history with a null rate instead of inventing games', function (): void {
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.reason', 'no_eligible_history')
        ->assertJsonPath('results.0.windows.0.hit_rate', null)->assertJsonPath('results.0.windows.0.window_shortfall', 5);
});

it('has no source imports predictions or domain persistence side effects on repeated reads', function (): void {
    ($this->appearance)(1, 4);
    $first = ($this->readHistory)()->assertOk()->json();
    $second = ($this->readHistory)()->assertOk()->json();
    expect($second)->toBe($first);
    $this->assertDatabaseCount('nhl_boxscores', 1);
    $this->assertDatabaseCount('nhl_game_prediction_revisions', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('exposes canonical imported corrections after renewed confirmation through the read API', function (): void {
    $id = ($this->appearance)(1, 3);
    app()->instance(NhlStartingGoalieSelector::class, Mockery::mock(NhlStartingGoalieSelector::class, function ($mock): void {
        $mock->shouldReceive('lockBoxscoreStarters')->andReturnNull();
    }));
    app()->instance(NhlRightRailService::class, Mockery::mock(NhlRightRailService::class, function ($mock): void {
        $mock->shouldReceive('payload')->andReturnNull();
    }));
    $payload = ['awayTeam' => ['id' => 2], 'homeTeam' => ['id' => 1], 'playerByGameStats' => [
        'awayTeam' => ['forwards' => [['playerId' => 8470001, 'sog' => 4, 'toi' => '15:00']]],
    ]];
    Http::fake(['*' => Http::response($payload)]);
    app(ImportNhlBoxscore::class)->import($id);
    Http::assertSentCount(1);
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => $id, 'nhl_player_id' => 8470001, 'sog' => 4]);
    ($this->confirm)($id);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.value', 4)
        ->assertJsonPath('results.0.windows.0.hits', 1);
    $this->assertDatabaseCount('nhl_boxscores', 1);
});

it('rejects wrong historical team identity rather than using current membership', function (): void {
    ($this->appearance)(1, 4, ['nhl_team_id' => 99]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.reason', 'invalid_source')
        ->assertJsonPath('results.0.windows.0.games.0.opponent_nhl_team_id', null)
        ->assertJsonPath('results.0.windows.0.games.0.venue', null);
});

it('keeps all confirmation metadata unavailable when no assessment was published', function (): void {
    ($this->appearance)(1, 4);
    Cache::store('array')->flush();
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.games.0.reason', 'source_unconfirmed')
        ->assertJsonPath('results.0.windows.0.games.0.source_checked_at', null);
    Bus::assertNothingDispatched();
});

it('honors an explicitly selected window without adding others', function (): void {
    ($this->appearance)(1, 4);
    ($this->readHistory)(['windows' => [10]])->assertOk()->assertJsonCount(1, 'results.0.windows')
        ->assertJsonPath('results.0.windows.0.window', 10)->assertJsonPath('results.0.windows.0.window_shortfall', 9);
});

it('does not duplicate identities present in both official and summary tables', function (): void {
    $id = ($this->appearance)(1, 4);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => 8470001,
        'nhl_team_id' => 2, 'toi' => 900, 'created_at' => now(), 'updated_at' => now()]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.eligible_games', 1);
});

it('keeps different players histories separate in the same batch', function (): void {
    ($this->makePlayer)(8470003);
    ($this->appearance)(1, 4);
    ($this->appearance)(2, 1, ['nhl_player_id' => 8470003]);
    $other = array_replace($this->selection, ['selection_id' => 'other', 'nhl_player_id' => 8470003]);
    ($this->readHistory)(['selections' => [$this->selection, $other]])->assertOk()
        ->assertJsonPath('results.0.windows.0.hits', 1)->assertJsonPath('results.1.windows.0.misses', 1)
        ->assertJsonPath('results.0.windows.0.eligible_games', 1)->assertJsonPath('results.1.windows.0.eligible_games', 1);
});

it('keeps a future target independent of future actual results', function (): void {
    DB::table('nhl_games')->where('nhl_game_id', $this->targetId)
        ->update(['game_date' => '2026-12-15', 'start_time_utc' => '2026-12-15 23:00:00']);
    ($this->appearance)(-1, 9);
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('history_cutoff_date_exclusive', '2026-12-10')
        ->assertJsonPath('results.0.windows.0.eligible_games', 1);
});
