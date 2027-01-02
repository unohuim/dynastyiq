<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPlayerPregameTrendsJob;
use App\Models\ApiClient;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlPregameStoryFacts;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 11:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    $this->stories = app(NhlPregameStoryFacts::class);
    $this->trends = app(NhlPlayerPregameTrends::class);
    foreach ([NhlTierOneHealth::class, NhlTierTwoFactHealth::class] as $type) {
        $this->partialMock($type)->shouldReceive('cache')->andReturn(Cache::store('array'));
    }
    $this->playerId = DB::table('players')->insertGetId(['nhl_id' => 101, 'first_name' => 'Story', 'last_name' => 'Player',
        'full_name' => 'Story Player', 'pos_type' => 'F', 'position' => 'C']);
    foreach ([1 => 'TOR', 2 => 'BOS'] as $id => $abbrev) {
        DB::table('nhl_teams')->insert(['nhl_id' => $id, 'abbrev' => $abbrev]);
    }
    $this->game = function (int $id, string $date, array $extra = []): void {
        DB::table('nhl_games')->insert(array_replace(['nhl_game_id' => $id, 'game_type' => 2, 'game_state' => 'OFF',
            'season_id' => '20262027', 'game_date' => $date, 'start_time_utc' => $date.' 19:00:00',
            'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS',
            'game_dow' => 'Friday', 'game_month' => 'January', 'home_team_score' => 0, 'away_team_score' => 0,
            'updated_at' => '2026-12-31 09:00:00'], $extra));
    };
    ($this->game)(2026020800, '2027-01-01', ['game_state' => 'FUT']);
    $this->target = DB::table('nhl_games')->where('nhl_game_id', 2026020800)->first();
    $this->record = ['players' => [101 => ['team' => 1, 'role' => 'F', 'name' => 'Story Player']], 'lineups' => [1 => [
        'prediction_source' => 'anticipated_lineup', 'evidence_status' => 'reported', 'last_observed_at' => '2027-01-01 10:00:00',
        'players' => [['nhl_player_id' => 101, 'player_name' => 'Story Player', 'lineup_role' => 'forward',
            'line_key' => 'F1', 'slot_index' => 1, 'power_play_unit' => 1, 'penalty_kill_unit' => null]]]], 'starters' => []];
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldReceive('anticipatedParticipants')->andReturnUsing(fn () => $this->record);
    $this->admit = fn (bool $repair = false): int => $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z', $repair, NhlPregameStoryFacts::VERSION)[0];
    $this->summaryRows = fn (array $values): \Illuminate\Support\Collection => collect($values)->map(fn ($v, $i): object => (object) [
        'nhl_game_id' => 2026020700 + $i, 'toi' => 1200, 'g' => 1, 'a' => 1, 'pts' => 2, 'ppp' => 1, 'h' => 2, 'b' => 1,
        'sog' => 3, 'sv' => 27, 'sa' => 30, 'ga' => 3, 'goalie_decision' => 'W', ...$v]);
    $this->confirm = function (int $gameId): void {
        $season = DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('season_id');
        foreach ([NhlTierOneHealth::class => ['pbp', 'schedule'], NhlTierTwoFactHealth::class => ['game_summaries', 'shot_facts']] as $type => $datasets) {
            $owner = app($type);
            $saved = $owner->cache()->get($owner->key($season, 2), ['rows' => []]);
            foreach ($datasets as $dataset) {
                $check = ['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => '2027-01-01T10:30:00Z'];
                if ($type === NhlTierOneHealth::class) {
                    $saved['rows'][$gameId]['sources'][$dataset] = $check;
                } else {
                    $saved['rows'][$gameId][$dataset] = $check;
                }
            }
            $owner->cache()->forever($owner->key($season, 2), $saved);
        }
    };
    $this->appearance = function (int $id, string $date, array $extra = [], string $season = '20262027'): void {
        ($this->game)($id, $date, ['season_id' => $season]);
        DB::table('nhl_game_summaries')->insert(array_replace(['nhl_game_id' => $id, 'nhl_player_id' => 101,
            'nhl_team_id' => 1, 'toi' => 600, 'g' => 1, 'a' => 1, 'pts' => 2, 'ppp' => 1, 'h' => 2, 'b' => 1,
            'sog' => 3, 'updated_at' => '2026-12-31 09:00:00'], $extra));
        DB::table('play_by_plays')->insert(['nhl_game_id' => $id, 'type_desc_key' => 'period-start', 'period' => 1,
            'updated_at' => '2026-12-31 09:00:00']);
        ($this->confirm)($id);
    };
    $this->token = 'story-facts-test-token';
    $this->client = ApiClient::create(['name' => 'Story facts', 'slug' => 'story-facts', 'token_prefix' => 'story-facts',
        'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->read = fn (bool $changes = false, string $cursor = '') => $this->withToken($this->token)->getJson('/api/nhl-research-facts'.($changes ? '/changes' : '').'?'.http_build_query([
        'nhl_game_id' => 2026020800, 'producer' => NhlPregameStoryFacts::PRODUCER, ...($cursor === '' ? [] : ['cursor' => $cursor])]));
    $this->seedStory = function (array $category, string $name = 'availability'): int {
        $id = ($this->admit)();
        $payload = ['version' => NhlPregameStoryFacts::VERSION, 'player_id' => 101, 'team_id' => 1, 'complete' => true, 'baseline' => ['quarter' => 1], 'categories' => [$name => $category]];
        DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete', 'payload' => json_encode($payload),
            'source_hash' => hash('sha256', json_encode($payload))]);
        $this->stories->publish(2026020800);
        return $id;
    };
});

it('admits stories independently without replacing an existing usage record', function (): void {
    $legacy = $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z')[0];
    $story = ($this->admit)();
    expect($legacy)->not->toBe($story)->and(DB::table(NhlPlayerPregameTrends::TABLE)->find($legacy)->version)->toBe('player_trends_v1');
});
it('includes resolved starter and backup goalies in optional story admission', function (): void {
    $this->record['lineups'][1]['players'][] = ['nhl_player_id' => 102, 'player_name' => 'Backup', 'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => 2];
    ($this->admit)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_player_id', 102)->value('payload'))->toContain('"role":"G"');
});
it('queues trends stories and milestones from ordinary admission', function (): void {
    (new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-01T11:00:00Z'))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->orderBy('id')->pluck('version')->unique()->values()->all())->toEqual(['player_trends_v1', 'pregame_stories_v1', 'player_milestones_v1']);
    Bus::assertDispatched(BuildNhlPlayerPregameTrendsJob::class, 2);
});
it('keeps the combined optional queue admission capped at two', function (): void {
    for ($id = 102; $id < 109; $id++) {
        $this->record['players'][$id] = ['team' => 1, 'role' => 'F', 'name' => 'Extra'];
    }
    (new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-01T11:00:00Z'))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->whereNotNull('dispatched_at')->count())->toBe(2);
});
it('preserves successful story calculations during targeted repair', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete']);
    ($this->admit)(true);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('replaces only changed player role generations at the same cutoff', function (): void {
    $id = ($this->admit)();
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($row->generation)->toBe(2)->and(json_decode($row->payload, true)['admission']['previous']['line_key'])->toBe('F1');
});
it('pools saves and shots before computing save percentage', function (): void {
    $rows = ($this->summaryRows)([['sv' => 9, 'sa' => 10, 'ga' => 1], ['sv' => 39, 'sa' => 40, 'ga' => 1]]);
    expect($this->stories->sample($rows, 'save_pct')['value'])->toBe(96.0);
});
it('pools goalie ice time before computing goals against average', function (): void {
    $rows = ($this->summaryRows)([['sv' => 9, 'sa' => 10, 'ga' => 1, 'toi' => 600], ['sv' => 39, 'sa' => 40, 'ga' => 1, 'toi' => 3000]]);
    expect($this->stories->sample($rows, 'gaa')['value'])->toBe(2.0);
});
it('leaves zero shot save percentage undefined', function (): void {
    expect($this->stories->sample(($this->summaryRows)([['sv' => 0, 'sa' => 0, 'ga' => 0]]), 'save_pct')['value'])->toBeNull();
});
it('rejects inconsistent goalie counting totals', function (): void {
    expect($this->stories->sample(($this->summaryRows)([['sv' => 27, 'sa' => 30, 'ga' => 2]]), 'save_pct'))
        ->toMatchArray(['value' => null, 'missing_games' => 1]);
});
it('tracks wins across regulation overtime and shootout decisions', function (): void {
    $rows = ($this->summaryRows)([['goalie_decision' => 'W'], ['goalie_decision' => 'OTW'], ['goalie_decision' => 'SOW'], ['goalie_decision' => 'L']]);
    expect($this->stories->sample($rows, 'win_pct')['value'])->toBe(75.0);
});
it('keeps all production categories independent including legitimate zero blocks', function (): void {
    $rows = ($this->summaryRows)([['b' => 0, 'g' => 2]]);
    $c = $this->stories->comparisons(['last_5' => $rows], $rows, collect(), $this->trends->baseline(1), false, true);
    expect(collect($c['comparisons'])->pluck('metric')->all())->toBe(['g', 'a', 'pts', 'ppp', 'h', 'b'])
        ->and(collect($c['comparisons'])->firstWhere('metric', 'b')['recent'])->toBe(0.0);
});
it('retains explicit missing metric fields instead of inventing zeros', function (): void {
    expect($this->stories->sample(($this->summaryRows)([['ppp' => null]]), 'ppp')['value'])->toBeNull();
});
it('retains the approved equal quarter two production baseline', function (): void {
    $c = $this->stories->comparisons(
        ['last_5' => ($this->summaryRows)([['g' => 2]])],
        ($this->summaryRows)([['g' => 1]]),
        ($this->summaryRows)([['g' => 3]]),
        $this->trends->baseline(22),
        false,
        true
    );
    expect($c['comparisons'][0])->toMatchArray(['baseline' => 2.0, 'recent' => 2.0, 'signed_change' => 0.0]);
});
it('keeps relative change null for a zero baseline', function (): void {
    $c = $this->stories->comparisons(
        ['last_5' => ($this->summaryRows)([['g' => 2]])],
        ($this->summaryRows)([['g' => 0]]),
        collect(),
        $this->trends->baseline(1),
        false,
        true
    );
    expect($c['comparisons'][0])->toMatchArray(['percentage_change' => null, 'signed_change' => 2.0]);
});
it('confirms the three game above baseline example', function (): void {
    expect($this->stories->run(($this->summaryRows)([['sog' => 4], ['sog' => 3], ['sog' => 5]]), 'sog', 2.8, 3))
        ->toMatchArray(['qualifies' => true, 'length_at_least' => 3]);
});
it('breaks the three game example when the middle result is below baseline', function (): void {
    expect($this->stories->run(($this->summaryRows)([['sog' => 4], ['sog' => 2], ['sog' => 5]]), 'sog', 2.8, 3)['qualifies'])->toBeFalse();
});
it('breaks a streak on equality', function (): void {
    expect($this->stories->run(($this->summaryRows)([['sog' => 3], ['sog' => 2], ['sog' => 3]]), 'sog', 2, 3)['length_at_least'])->toBe(1);
});
it('breaks confirmed streaks on an unknown appearance', function (): void {
    expect($this->stories->run(($this->summaryRows)([['sog' => 4], ['missing_summary' => true], ['sog' => 5]]), 'sog', 2.8, 3))
        ->toMatchArray(['qualifies' => false, 'reason' => 'missing_source_inputs']);
});
it('does not qualify a three appearance streak with only two results', function (): void {
    expect($this->stories->run(($this->summaryRows)([[], []]), 'pts', 1, 3))
        ->toMatchArray(['qualifies' => false, 'reason' => 'insufficient_sample']);
});
it('qualifies exactly two points as a multi point result', function (): void {
    expect($this->stories->run(($this->summaryRows)([[], [], []]), 'pts', 1, 3)['qualifies'])->toBeTrue();
});
it('includes overtime and excludes shootout attempts from scorer runs', function (): void {
    foreach ([2026020700, 2026020701] as $id) {
        ($this->game)($id, '2026-12-30', ['home_team_score' => 1]);
        DB::table('play_by_plays')->insert(['nhl_game_id' => $id, 'type_desc_key' => 'goal', 'period' => 4,
            'period_type' => 'OT', 'seconds_in_period' => 20, 'scoring_player_id' => 101, 'nhl_event_id' => '9']);
        DB::table('play_by_plays')->insert(['nhl_game_id' => $id, 'type_desc_key' => 'goal', 'period' => 5,
            'period_type' => 'SO', 'seconds_in_period' => 30, 'scoring_player_id' => 999, 'nhl_event_id' => '10']);
    }
    $runs = $this->stories->scorerRuns(($this->summaryRows)([[], []]), 101);
    expect($runs['first_scorer']['qualifies'])->toBeTrue()->and($runs['last_scorer']['qualifies'])->toBeTrue();
});
it('does not call an incomplete goal population a scorer streak', function (): void {
    ($this->game)(2026020700, '2026-12-30', ['home_team_score' => 2]);
    expect($this->stories->scorerRuns(($this->summaryRows)([[]]), 101)['first_scorer'])
        ->toMatchArray(['qualifies' => false, 'reason' => 'goal_population_incomplete']);
});
it('lets a scoreless game end a scorer run', function (): void {
    ($this->game)(2026020700, '2026-12-30');
    expect($this->stories->scorerRuns(($this->summaryRows)([[]]), 101)['first_scorer']['length_at_least'])->toBe(0);
});
it('returns unknown calendar facts without verified metadata', function (): void {
    $calendar = $this->stories->calendar(DB::table('players')->find($this->playerId), $this->target, CarbonImmutable::now());
    expect($calendar)->toMatchArray(['birthday' => null, 'hometown' => null, 'debut_anniversary' => null]);
});
it('uses a verified birthday and canonical NHL landing identity', function (): void {
    DB::table('player_external_identities')->insert(['player_id' => $this->playerId, 'provider' => 'nhl', 'provider_player_id' => '101',
        'raw_payload' => json_encode(['birthDate' => '2000-01-01', 'birthCity' => ['default' => 'Toronto'], 'birthCountry' => 'CAN']),
        'updated_at' => '2027-01-01 10:00:00']);
    expect($this->stories->calendar(DB::table('players')->find($this->playerId), $this->target, CarbonImmutable::now()))
        ->toMatchArray(['birthday' => true, 'birthday_age' => 27, 'hometown' => 'Toronto', 'birth_country' => 'CAN', 'hometown_game' => null]);
});
it('does not use metadata first recorded after the cutoff', function (): void {
    DB::table('player_external_identities')->insert(['player_id' => $this->playerId, 'provider' => 'nhl', 'provider_player_id' => '101',
        'raw_payload' => '{"birthDate":"2000-01-01"}', 'updated_at' => '2027-01-01 12:00:00']);
    expect($this->stories->calendar(DB::table('players')->find($this->playerId), $this->target, CarbonImmutable::now())['birthday'])->toBeNull();
});
it('keeps a first locally observed game from becoming a debut anniversary', function (): void {
    ($this->appearance)(2026020700, '2026-12-30');
    expect($this->stories->calendar(DB::table('players')->find($this->playerId), $this->target, CarbonImmutable::now())['debut_date'])->toBeNull();
});
it('marks unsupported roles unavailable rather than confirmed NHL participation', function (): void {
    $this->record['lineups'][1]['last_observed_at'] = '2027-01-01 12:00:00';
    $players = $this->stories->participants($this->target, $this->record, CarbonImmutable::now());
    expect($players[101]['admission']['current']['lineup_role'])->toBe('unknown');
});
it('supersedes an expected return when the new lineup removes the player', function (): void {
    ($this->admit)();
    $this->record['players'] = [];
    $this->record['lineups'][1]['players'] = [];
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $admission = json_decode($row->payload, true)['admission'];
    DB::table('nhl_player_injury_observations')->insert(['nhl_player_id' => 101, 'provider' => 'fixture', 'player_name' => 'Story Player',
        'availability' => 'available', 'evidence_level' => 'reported', 'fetched_at' => '2027-01-01 09:00:00', 'meaning_hash' => 'fixture']);
    DB::table('nhl_player_injury_observations')->insert(['nhl_player_id' => 101, 'provider' => 'fixture', 'player_name' => 'Story Player',
        'availability' => 'out', 'evidence_level' => 'reported', 'fetched_at' => '2026-12-31 09:00:00', 'meaning_hash' => 'prior-out']);
    expect($this->stories->availability($row, $this->target, $admission, DB::table('players')->find($this->playerId), CarbonImmutable::now()))
        ->toMatchArray(['selection' => 'not_selected', 'return_status' => 'withdrawn', 'evidence_state' => 'projected']);
});
it('reports changed role details without claiming stronger linemates', function (): void {
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $admission = json_decode($row->payload, true)['admission'];
    $admission['previous'] = [...$admission['current'], 'line_key' => 'F3', 'power_play_unit' => null];
    expect($this->stories->availability($row, $this->target, $admission, null, CarbonImmutable::now()))
        ->toMatchArray(['role_changed' => true, 'evidence_state' => 'projected']);
});
it('requires earlier season samples before special teams thresholds qualify', function (): void {
    ($this->game)(2026020700, '2026-12-30', ['home_pp_goals' => 2, 'home_pp_opportunities' => 3, 'away_pp_goals' => 0, 'away_pp_opportunities' => 4]);
    ($this->confirm)(2026020700);
    $issues = [];
    $result = $this->stories->teamSpecialTeams($this->target, 1, CarbonImmutable::now(), $issues);
    expect($result)->toMatchArray(['hot_pp' => false, 'cold_pk' => false, 'penalty_pressure' => false, 'reason' => 'insufficient_sample']);
});
it('evaluates three game hot PP and cold PK with disjoint earlier season evidence', function (): void {
    for ($i = 0; $i < 13; $i++) {
        ($this->game)(2026020600 + $i, CarbonImmutable::parse('2026-12-01')->addDays($i)->toDateString(), [
            'home_pp_goals' => $i >= 10 ? 2 : 0, 'home_pp_opportunities' => 3,
            'away_pp_goals' => $i >= 10 ? 2 : 0, 'away_pp_opportunities' => 4]);
        ($this->confirm)(2026020600 + $i);
    }
    $issues = [];
    $result = $this->stories->teamSpecialTeams($this->target, 1, CarbonImmutable::now(), $issues);
    expect($result)->toMatchArray(['confirmed' => true, 'hot_pp' => true, 'cold_pk' => true, 'penalty_pressure' => true])
        ->and($result['baseline']['games'])->toBe(10)->and($result['recent']['pp_opportunities'])->toBe(9);
});
it('keeps null opportunity counts unavailable rather than treating them as zero', function (): void {
    ($this->game)(2026020700, '2026-12-30');
    ($this->confirm)(2026020700);
    $issues = [];
    $result = $this->stories->teamSpecialTeams($this->target, 1, CarbonImmutable::now(), $issues);
    expect($result['confirmed'])->toBeFalse()->and($result['recent']['missing_games'])->toBe(1);
});
it('rejects stale passing source checks', function (): void {
    ($this->appearance)(2026020700, '2026-12-30');
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020700)->update(['updated_at' => '2027-01-01 10:45:00']);
    $issues = [];
    $rows = DB::table('nhl_games')->where('nhl_game_id', 2026020700)->get();
    expect($this->stories->proof($rows, 'game_summaries', false, $issues))->toBeFalse()->and($issues[0]['game_id'])->toBe(2026020700);
});
it('does not manufacture canonical rolling SOG when matching saved context is absent', function (): void {
    $id = ($this->admit)();
    $issues = [];
    expect($this->stories->savedShots(DB::table(NhlPlayerPregameTrends::TABLE)->find($id), collect(), $issues)['windows']['l3'])
        ->toMatchArray(['sog' => null, 'games' => null, 'confirmed' => false, 'reason' => 'matching_saved_context_unavailable']);
});
it('builds publishes and serves saved production through the partner API', function (): void {
    ($this->appearance)(2025020700, '2025-12-30', ['g' => 1], '20252026');
    ($this->appearance)(2026020700, '2026-12-30', ['g' => 2]);
    $id = ($this->admit)();
    $this->trends->build($id, 1);
    $this->trends->publishGameFor($id);
    $stored = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($stored->status)->toBe('partial')->and(json_decode($stored->payload, true)['categories']['production']['comparisons'][0]['recent'])->toBe(2);
    $response = ($this->read)()->assertOk();
    $production = collect($response->json('items'))->firstWhere('kind', 'pregame_production');
    expect($production['data']['comparisons'][0])->toMatchArray(['metric' => 'g', 'recent' => 2, 'baseline' => 1]);
    Bus::assertNotDispatched(\App\Jobs\RunNhlGamePredictionJob::class);
});
it('serves missing story scope without scheduling calculations', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('items', []);
    Bus::assertNothingDispatched();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->count())->toBe(0);
});
it('denies guest access to both story feeds', function (bool $changes): void {
    $this->getJson('/api/nhl-research-facts'.($changes ? '/changes' : '').'?nhl_game_id=2026020800&producer=pregame_stories')->assertUnauthorized();
})->with([false, true]);
it('denies unscoped partners on both story feeds', function (bool $changes): void {
    $this->client->update(['scopes' => ['nhl-reference:read']]);
    ($this->read)($changes)->assertForbidden();
})->with([false, true]);
it('denies revoked partners on both story feeds', function (bool $changes): void {
    $this->client->update(['revoked_at' => now()]);
    ($this->read)($changes)->assertForbidden();
})->with([false, true]);
it('serves projected lineup evidence without calling it confirmed participation', function (): void {
    ($this->seedStory)(['confirmed' => true, 'evidence_state' => 'projected', 'selection' => 'forward']);
    ($this->read)()->assertOk()->assertJsonPath('items.0.state', 'projected')->assertJsonPath('items.0.data.category', 'availability');
});
it('keeps stable identities and emits revisions when a lineup changes', function (): void {
    $id = ($this->seedStory)(['confirmed' => true, 'evidence_state' => 'projected', 'selection' => 'forward']);
    $first = ($this->read)()->json('items.0');
    $payload = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    $payload['categories']['availability']['selection'] = 'scratch';
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode($payload)]);
    $this->stories->publish(2026020800);
    $next = ($this->read)()->json('items.0');
    expect($next['fact_id'])->toBe($first['fact_id'])->and($next['revision'])->toBe(2)->and($next['data']['selection'])->toBe('scratch');
});
it('does not create revisions when saved story publication is repeated', function (): void {
    ($this->seedStory)(['confirmed' => true, 'birthday' => false], 'calendar');
    $this->stories->publish(2026020800);
    expect(DB::table('nhl_research_fact_revisions')->count())->toBe(1);
});
it('preserves other producer facts when a story scope becomes empty', function (): void {
    $registry = app(\App\Services\NhlResearchFacts::class);
    $registry->publish(2026020800, 'player_trends', 0, ['status' => 'complete', 'source_version' => 'fixture',
        'rule_version' => 'player_trends_v1', 'data_cutoff_at' => '2027-01-01T11:00:00Z', 'facts' => [[
            'fact_key' => 'player:101:usage', 'kind' => 'player_usage_trend', 'subject_type' => 'player',
            'nhl_subject_id' => 101, 'state' => 'confirmed', 'data' => ['fixture' => true],
        ]]]);
    $id = ($this->seedStory)(['confirmed' => true, 'birthday' => false], 'calendar');
    $payload = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    $payload['categories'] = [];
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode($payload)]);
    $this->stories->publish(2026020800);
    ($this->read)()->assertJsonPath('items', []);
    $this->withToken($this->token)->getJson('/api/nhl-research-facts?nhl_game_id=2026020800&producer=player_trends')
        ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.revision', 1);
});
it('exposes independent story progress without hydrating payloads', function (): void {
    ($this->admit)();
    DB::enableQueryLog();
    $summary = $this->trends->summary();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect($summary['games'][0]['stories']['queued'])->toBe(1);
    foreach ($queries as $query) {
        expect($query['query'])->not->toContain('"payload"');
    }
});
it('recovers abandoned story deliveries without touching committed usage facts', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'running', 'lease_expires_at' => now()->subMinute()]);
    $this->trends->recover();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(2);
});

it('uses canonical saved SOG rates only with matching context lineage and read only proof', function (): void {
    $model = \App\Models\NhlModelRun::create(['run_key' => 'story-shot-volume', 'name' => 'Sep2026', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete',
        'train_season_ids' => ['20252026'], 'target_season_id' => '20262027']);
    ($this->appearance)(2026020700, '2026-12-30');
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $contextId = DB::table('nhl_player_game_pregame_contexts')->insertGetId(['model_run_id' => $model->id,
        'nhl_game_id' => 2026020800, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'opponent_team_id' => 2,
        'game_date' => '2027-01-01', 'source_cutoff_at' => $row->source_cutoff_at, 'venue' => 'home',
        'participant_source' => 'anticipated_lineup', 'context_version' => \App\Services\NhlPregameContextBuilder::VERSION,
        'metrics' => '{}', 'updated_at' => '2027-01-01 10:00:00']);
    $parent = DB::table('nhl_player_game_pregame_contexts')->find($contextId);
    $deps = $this->partialMock(\App\Services\NhlPregameDependencies::class);
    $deps->shouldReceive('proof')->times(4)->withArgs(fn ($m, $e, $w, $s, $metric, $p, $repairs): bool => $repairs === false)
        ->andReturn(['state' => 'pass', 'sources' => []]);
    $deps->store($parent, 'player', [], array_fill_keys(['l3', 'l5', 'l10', 'l20'], [2026020700]), true, '2027-01-01T10:00:00Z');
    foreach (['l3', 'l5', 'l10', 'l20'] as $window) {
        foreach (['games' => 1, 'sog' => 3, 'sog_per_game' => 3] as $metric => $value) {
            DB::table('nhl_player_game_pregame_context_metrics')->insert(['player_context_id' => $contextId,
                'metric_key' => $metric, 'window_key' => $window, 'strength' => 'ALL', 'measure_key' => 'value', 'value' => $value]);
        }
    }
    $issues = [];
    $result = $this->stories->savedShots($row, collect(), $issues);
    expect($result)->toMatchArray(['confirmed' => true, 'source_game_ids' => [2026020700]])
        ->and($result['windows']['l3'])->toMatchArray(['sog' => 3, 'games' => 1, 'sog_per_game' => 3.0]);
});
it('builds goalie categories even when no published scoring model exists', function (): void {
    $this->record['players'][101]['role'] = 'G';
    ($this->appearance)(2026020700, '2026-12-30', ['sv' => 27, 'sa' => 30, 'ga' => 3, 'goalie_decision' => 'W']);
    $id = ($this->admit)();
    $this->trends->build($id, 1);
    $payload = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    expect($payload['categories'])->toHaveKey('goalies')->not->toHaveKey('production')
        ->and($payload['categories']['goalies']['gsax'])->toMatchArray(['comparisons' => [], 'reason' => 'scored_goal_model_unavailable']);
});
it('does not call a goalie relief appearance with no decision a missing win result', function (): void {
    expect($this->stories->sample(($this->summaryRows)([['goalie_decision' => null], ['goalie_decision' => 'W']]), 'win_pct')['value'])->toBe(50.0);
});
it('uses current scored probabilities before legacy values and excludes missed shots in a SOG model', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', ['sv' => 0, 'sa' => 1, 'ga' => 1]);
    $model = \App\Models\NhlExpectedGoalsModel::create(['name' => 'Story goal model', 'version' => '1', 'prediction_target' => 'goal',
        'feature_config' => ['sample_mode' => 'sog'], 'status' => 'published', 'published_at' => '2026-12-01 10:00:00']);
    foreach ([true, false] as $onGoal) {
        $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020700, 'type_desc_key' => $onGoal ? 'goal' : 'missed-shot']);
        $fact = DB::table('nhl_shot_attempts_facts')->insertGetId(['nhl_game_id' => 2026020700, 'play_by_play_id' => $play,
            'goalie_player_id' => 101, 'shooter_player_id' => 102, 'is_shot_attempt' => true, 'is_shot_on_goal' => $onGoal,
            'is_goal' => $onGoal, 'is_empty_net' => false, 'attempt_result' => $onGoal ? 'goal' : 'miss',
            'updated_at' => '2026-12-31 09:00:00']);
        DB::table('nhl_shot_attempt_model_scores')->insert(['nhl_game_id' => 2026020700, 'play_by_play_id' => $play,
            'expected_goals_model_id' => $model->id, 'shot_attempt_fact_id' => $fact, 'prediction_target' => 'goal', 'is_scored' => true, 'probability' => 0.1]);
        DB::table('nhl_shot_attempt_predictions')->insert(['nhl_game_id' => 2026020700, 'play_by_play_id' => $play,
            'expected_goals_model_id' => $model->id, 'shot_attempt_fact_id' => $fact, 'prediction_target' => 'goal', 'is_scored' => true, 'xg' => 0.99]);
    }
    $row = (object) ['nhl_player_id' => 101, 'source_cutoff_at' => '2027-01-01 11:00:00'];
    $rows = DB::table('nhl_game_summaries as s')->join('nhl_games as g', 'g.nhl_game_id', '=', 's.nhl_game_id')->get(['s.*', 'g.season_id']);
    $issues = [];
    $result = $this->stories->goalieExpectations($row, $rows, ['last_5' => $rows], $rows, collect(), $this->trends->baseline(1), $issues);
    expect($result['confirmed'])->toBeTrue()->and($result['comparisons'][0]['recent'])->toBe(-0.9)->and($result['model_id'])->toBe($model->id);
});
it('retains measured stories while a role change is recalculated', function (): void {
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $payload = json_decode($row->payload, true);
    $payload['categories'] = ['calendar' => ['birthday' => true]];
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete', 'payload' => json_encode($payload)]);
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    ($this->admit)();
    $saved = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($saved->status)->toBe('queued')->and(json_decode($saved->payload, true)['categories']['calendar']['birthday'])->toBeTrue();
});
it('keeps exactly one team-special-teams owner after a lower ID joins the roster', function (): void {
    ($this->admit)();
    $this->record['players'][100] = ['team' => 1, 'role' => 'F', 'name' => 'Lower ID'];
    ($this->admit)();
    $payloads = DB::table(NhlPlayerPregameTrends::TABLE)->get()->map(fn ($r): array => json_decode($r->payload, true));
    expect($payloads->filter(fn ($p): bool => $p['admission']['team_owner'])->count())->toBe(1);
});
it('does not certify malformed saved story payloads as a complete empty assessment', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete', 'payload' => '{}']);
    $this->stories->publish(2026020800);
    ($this->read)()->assertJsonPath('assessment.status', 'partial')->assertJsonPath('items', []);
});

it('does not reset unchanged story evidence on repeated admission', function (): void {
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $payload = json_decode($row->payload, true);
    $payload['support_identity'] = $this->stories->supportIdentity($row);
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'partial', 'payload' => json_encode($payload)]);
    ($this->admit)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('retries only the story whose matching canonical context has become available', function (): void {
    $id = ($this->admit)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $payload = json_decode($row->payload, true);
    $payload['support_identity'] = $this->stories->supportIdentity($row);
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'partial', 'payload' => json_encode($payload)]);
    $legacyId = $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z')[0];
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $legacyId)->update(['status' => 'complete']);
    DB::table('nhl_player_game_pregame_contexts')->insert(['nhl_game_id' => 2026020800, 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'opponent_team_id' => 2, 'game_date' => '2027-01-01', 'source_cutoff_at' => $row->source_cutoff_at,
        'venue' => 'home', 'participant_source' => 'anticipated_lineup', 'context_version' => \App\Services\NhlPregameContextBuilder::VERSION,
        'metrics' => '{}', 'updated_at' => '2027-01-01 10:00:00']);
    ($this->admit)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(2)
        ->and(DB::table(NhlPlayerPregameTrends::TABLE)->find($legacyId)->generation)->toBe(1);
});
it('preserves displaced identities across repeated admission of the same role change', function (): void {
    $this->record['players'][102] = ['team' => 1, 'role' => 'F', 'name' => 'Second Player'];
    $this->record['lineups'][1]['players'][] = ['nhl_player_id' => 102, 'player_name' => 'Second Player', 'lineup_role' => 'forward',
        'line_key' => 'F2', 'slot_index' => 1];
    ($this->admit)();
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    $this->record['lineups'][1]['players'][1]['line_key'] = 'F1';
    $id = ($this->admit)();
    $before = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    ($this->admit)();
    $after = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect(json_decode($after->payload, true)['admission']['displaced_player_ids'])->toBe([102])
        ->and($after->generation)->toBe($before->generation);
});


it('does not withdraw an older proven story when its replacement is partial', function (): void {
    $id = ($this->seedStory)(['confirmed' => true, 'birthday' => false], 'calendar');
    $before = ($this->read)()->json('items.0');
    $payload = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    $payload['categories']['calendar']['confirmed'] = false;
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'partial', 'payload' => json_encode($payload)]);
    $this->stories->publish(2026020800);
    ($this->read)()->assertJsonPath('assessment.status', 'partial')->assertJsonPath('items.0.fact_id', $before['fact_id'])
        ->assertJsonPath('items.0.revision', 1);
});
