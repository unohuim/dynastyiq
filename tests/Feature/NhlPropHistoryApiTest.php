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
        'token_prefix' => substr($this->token, 0, 12), 'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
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
    $this->projectionPayload = [
        'prediction_available' => true, 'game' => ['nhl_game_id' => $this->targetId],
        'inputs' => ['sat_model_run_id' => 7, 'algorithm_version' => 'custom_ev_pp_pk_v6',
            'away_lineup_source' => 'manual_submission',
            'context' => ['context_version' => 'fixture-context', 'source_date' => '2026-12-09']],
        'teams' => [
            'away' => ['team_abbrev' => 'BUF', 'roster' => [['nhl_player_id' => 8470001, 'projected_sog' => 3.2]]],
            'home' => ['team_abbrev' => 'BOS', 'roster' => []],
        ],
        'anticipated_lineups' => ['away' => ['players' => [
            ['nhl_player_id' => 8470001, 'line_key' => 'F1', 'pp_unit' => 1, 'pk_unit' => null],
        ]]],
        'player_pregame' => ['prediction_cutoff_at' => '2026-12-10T10:00:00Z',
            'context_cutoff_at' => '2026-12-09T22:00:00Z'],
    ];
    $this->saveProjection = function (?array $payload = null, array $attributes = []): int {
        return DB::table('nhl_game_prediction_revisions')->insertGetId(array_replace([
            'nhl_game_id' => $this->targetId, 'source' => 'api', 'fingerprint' => 'prop-projection-fixture',
            'is_canonical' => true, 'prediction_available' => true,
            'request_inputs' => '{}', 'evidence' => '{}', 'summary' => '{}',
            'payload' => json_encode($payload ?? $this->projectionPayload, JSON_THROW_ON_ERROR),
            'predicted_at' => now()->subHour(),
        ], $attributes));
    };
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

it('adds the saved SOG mean without treating it as a full game probability', function (): void {
    ($this->saveProjection)();
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.available', true)
        ->assertJsonPath('results.0.projection.expected_count', 3.2)
        ->assertJsonPath('results.0.projection.unit', 'shots_on_goal')
        ->assertJsonPath('results.0.projection.period_key', 'regulation')
        ->assertJsonPath('results.0.projection.includes_overtime', false)
        ->assertJsonPath('results.0.projection.includes_shootout', false)
        ->assertJsonPath('results.0.projection.matches_requested_scope', false)
        ->assertJsonPath('results.0.projection.probability', null);
});

it('keeps a verified saved projected zero numeric and available', function (): void {
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'][0]['projected_sog'] = 0;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.available', true)
        ->assertJsonPath('results.0.projection.expected_count', 0);
});

it('returns revision row identity time and frozen model rather than response generation metadata', function (): void {
    $payload = $this->projectionPayload;
    $payload['meta'] = ['prediction_revision_id' => 999, 'predicted_at' => '2099-01-01T00:00:00Z'];
    $id = ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.prediction_revision_id', $id)
        ->assertJsonPath('results.0.projection.predicted_at', '2026-12-10T11:00:00+00:00')
        ->assertJsonPath('results.0.projection.model.sat_model_run_id', 7)
        ->assertJsonPath('results.0.projection.model.algorithm_version', 'custom_ev_pp_pk_v6');
});

it('exposes frozen lineup roles and context cutoffs from the same saved payload', function (): void {
    ($this->saveProjection)();
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.lineup_context.source', 'saved_lineup')
        ->assertJsonPath('results.0.projection.lineup_context.lineup_source', 'manual_submission')
        ->assertJsonPath('results.0.projection.lineup_context.line_key', 'F1')
        ->assertJsonPath('results.0.projection.lineup_context.pp_unit', 1)
        ->assertJsonPath('results.0.projection.context.context_version', 'fixture-context')
        ->assertJsonPath('results.0.projection.context.prediction_cutoff_at', '2026-12-10T10:00:00Z')
        ->assertJsonPath('results.0.projection.context.context_cutoff_at', '2026-12-09T22:00:00Z');
});

it('keeps frozen projection membership independent of current player membership', function (): void {
    ($this->saveProjection)();
    DB::table('players')->where('nhl_id', 8470001)->update(['nhl_team_id' => 30, 'team_abbrev' => 'SJS']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.lineup_context.team_abbrev', 'BUF')
        ->assertJsonPath('results.0.projection.lineup_context.nhl_player_ids', [8470001]);
});

it('selects the latest successful saved revision once for multiple selections', function (): void {
    ($this->saveProjection)();
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'][0]['projected_sog'] = 4.2;
    $id = ($this->saveProjection)($payload);
    $second = array_replace($this->selection, ['selection_id' => 'alternate', 'line' => 4.5]);
    ($this->readHistory)(['selections' => [$this->selection, $second]])->assertOk()
        ->assertJsonPath('results.0.projection.prediction_revision_id', $id)
        ->assertJsonPath('results.1.projection.prediction_revision_id', $id)
        ->assertJsonPath('results.0.projection.expected_count', 4.2)
        ->assertJsonPath('results.1.projection.expected_count', 4.2);
});

it('ignores newer unavailable prediction rows while retaining the prior successful publication', function (): void {
    $id = ($this->saveProjection)();
    ($this->saveProjection)(null, ['prediction_available' => false]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.prediction_revision_id', $id);
});

it('ignores a saved projection created after the effective as of timestamp', function (): void {
    $id = ($this->saveProjection)();
    ($this->saveProjection)(null, ['predicted_at' => now()->addHour()]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.prediction_revision_id', $id);
});

it('uses the latest eligible older revision for an earlier explicit cutoff', function (): void {
    $id = ($this->saveProjection)(null, ['predicted_at' => '2026-12-08 12:00:00']);
    ($this->saveProjection)();
    ($this->readHistory)(['as_of' => '2026-12-09T12:00:00Z'])->assertOk()
        ->assertJsonPath('results.0.projection.prediction_revision_id', $id);
});

it('does not return a post start saved projection for a historical target', function (): void {
    DB::table('nhl_games')->where('nhl_game_id', $this->targetId)
        ->update(['game_date' => '2026-12-09', 'start_time_utc' => '2026-12-09 23:00:00']);
    ($this->saveProjection)();
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_not_found');
});

it('keeps available history usable when no saved prediction exists', function (): void {
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.hits', 1)
        ->assertJsonPath('results.0.projection.available', false)
        ->assertJsonPath('results.0.projection.reason', 'saved_prediction_not_found');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('returns a missing player projection without replacing verified history', function (): void {
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'] = [];
    ($this->saveProjection)($payload);
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.hits', 1)
        ->assertJsonPath('results.0.projection.reason', 'player_projection_missing');
});

it('never fills a missing newest player projection from another revision', function (): void {
    ($this->saveProjection)();
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'] = [];
    $id = ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.prediction_revision_id', $id)
        ->assertJsonPath('results.0.projection.expected_count', null);
});

it('refuses to invent scope for legacy or unknown saved algorithms', function (): void {
    $payload = $this->projectionPayload;
    $payload['inputs']['algorithm_version'] = 'legacy-simulator';
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'projection_scope_unknown')
        ->assertJsonPath('results.0.projection.expected_count', null)
        ->assertJsonPath('results.0.projection.period_key', null);
});

it('does not expose negative missing or nonnumeric saved SOG values', function (mixed $value): void {
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'][0]['projected_sog'] = $value;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'player_projection_missing');
})->with([[-1], [null], ['missing'], [[]]]);

it('retains older valid projections with missing lineup assignments and context', function (): void {
    $payload = $this->projectionPayload;
    unset($payload['anticipated_lineups'], $payload['player_pregame'], $payload['inputs']['context']);
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.available', true)
        ->assertJsonPath('results.0.projection.lineup_context.source', 'saved_projection_roster')
        ->assertJsonPath('results.0.projection.lineup_context.line_key', null)
        ->assertJsonPath('results.0.projection.context.context_cutoff_at', null);
});

it('withholds a projection whose saved lineup excludes the projected player', function (): void {
    $payload = $this->projectionPayload;
    $payload['anticipated_lineups']['away']['players'] = [];
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'player_not_in_saved_lineup');
});

it('keeps a malformed optional prediction payload from breaking history', function (): void {
    ($this->saveProjection)(null, ['payload' => 'null']);
    ($this->appearance)(1, 4);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.windows.0.hits', 1)
        ->assertJsonPath('results.0.projection.reason', 'saved_prediction_invalid');
});

it('rejects a payload carrying another game identity', function (): void {
    $payload = $this->projectionPayload;
    $payload['game']['nhl_game_id'] = 999;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_invalid');
});

it('does not leak private saved engine coefficients confidence or bucket evidence', function (): void {
    $payload = $this->projectionPayload;
    $payload['inputs']['algorithm_definition'] = ['secret_weight' => 12];
    $payload['_internal_confidence'] = 99;
    $payload['teams']['away']['roster'][0]['buckets'] = ['private_bucket' => 12];
    ($this->saveProjection)($payload);
    $body = ($this->readHistory)()->assertOk()->getContent();
    expect($body)->not->toContain('secret_weight')->not->toContain('_internal_confidence')->not->toContain('private_bucket');
});

it('isolates saved projections to the requested game', function (): void {
    ($this->makeGame)(2026020901, '2026-12-11');
    ($this->saveProjection)(null, ['nhl_game_id' => 2026020901]);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_not_found');
});

it('reads a matching home player and home lineup from the saved revision', function (): void {
    $payload = $this->projectionPayload;
    $payload['teams']['home']['roster'] = $payload['teams']['away']['roster'];
    $payload['teams']['away']['roster'] = [];
    $payload['anticipated_lineups']['home'] = $payload['anticipated_lineups']['away'];
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.lineup_context.side', 'home')
        ->assertJsonPath('results.0.projection.lineup_context.team_abbrev', 'BOS');
});

it('refuses ambiguous duplicated player projection identities', function (): void {
    $payload = $this->projectionPayload;
    $payload['teams']['home']['roster'] = $payload['teams']['away']['roster'];
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_invalid');
});

it('keeps saved revisions unchanged and never prepares projections on repeated reads', function (): void {
    $id = ($this->saveProjection)();
    $before = DB::table('nhl_game_prediction_revisions')->where('id', $id)->value('payload');
    ($this->readHistory)()->assertOk();
    ($this->readHistory)()->assertOk();
    expect(DB::table('nhl_game_prediction_revisions')->where('id', $id)->value('payload'))->toBe($before);
    $this->assertDatabaseCount('nhl_game_prediction_revisions', 1);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('uses a conservative projection boundary when a historical target start is unknown', function (): void {
    DB::table('nhl_games')->where('nhl_game_id', $this->targetId)
        ->update(['game_date' => '2026-12-09', 'start_time_utc' => null]);
    ($this->saveProjection)(null, ['predicted_at' => '2026-12-09 20:00:00']);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_not_found');
});

it('keeps malformed optional roster data from interrupting history reads', function (): void {
    $payload = $this->projectionPayload;
    $payload['teams']['away']['roster'] = null;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'player_projection_missing');
});

it('leaves context cutoffs unknown when their saved game or revision identity disagrees', function (): void {
    $payload = $this->projectionPayload;
    $payload['player_pregame']['prediction_revision_id'] = 999;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.available', true)
        ->assertJsonPath('results.0.projection.context.context_cutoff_at', null);
});

it('rejects duplicated membership inside the saved lineup snapshot', function (): void {
    $payload = $this->projectionPayload;
    $payload['anticipated_lineups']['away']['players'][] = $payload['anticipated_lineups']['away']['players'][0];
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_invalid');
});

it('rejects a saved lineup snapshot associated with another game', function (): void {
    $payload = $this->projectionPayload;
    $payload['anticipated_lineups']['away']['nhl_game_id'] = 999;
    ($this->saveProjection)($payload);
    ($this->readHistory)()->assertOk()->assertJsonPath('results.0.projection.reason', 'saved_prediction_invalid');
});
