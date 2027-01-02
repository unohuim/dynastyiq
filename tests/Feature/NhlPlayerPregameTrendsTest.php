<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPlayerPregameTrendsJob;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlPregameContextBuilder;
use App\Services\NhlTierTwoFactHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 11:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    $this->trends = app(NhlPlayerPregameTrends::class);
    $this->player = DB::table('players')->insertGetId(['nhl_id' => 101, 'first_name' => 'Test', 'last_name' => 'Skater',
        'full_name' => 'Test Skater', 'pos_type' => 'F', 'position' => 'C']);
    $this->record = ['players' => [101 => ['team' => 1, 'role' => 'F', 'name' => 'Test Skater']], 'starters' => [], 'lineups' => []];
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldReceive('anticipatedParticipants')->andReturnUsing(fn () => $this->record);
    $this->partialMock(NhlTierTwoFactHealth::class)->shouldReceive('cache')->andReturn(Cache::store('array'));
    $this->game = function (int $id, string $date, string $season = '20262027', int $home = 1): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'game_type' => 2, 'game_state' => 'OFF',
            'season_id' => $season, 'game_date' => $date, 'start_time_utc' => $date.' 19:00:00',
            'home_team_id' => $home, 'away_team_id' => 2, 'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS',
            'game_dow' => 'Fri', 'game_month' => 'Jan']);
    };
    ($this->game)(2026020800, '2027-01-01');
    DB::table('nhl_games')->where('nhl_game_id', 2026020800)->update(['game_state' => 'FUT']);
    $this->admit = fn (bool $repair = false): int => $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z', $repair)[0];
    $this->data = function (array $values = []): array {
        $appearance = (object) ['nhl_game_id' => 2026020700, 'nhl_team_id' => 1, 'has_shot_facts' => true, ...($values['appearance'] ?? [])];
        return [collect([$appearance]), collect([2026020700 => collect([(object) ['strength' => 'EV', 'toi' => $values['toi'] ?? 600]])]),
            collect([2026020700 => collect([(object) ['strength' => $values['strength'] ?? 'EV', 'sat' => $values['sat'] ?? 4,
                'source_sat' => $values['sat'] ?? 4, 'sog' => $values['sog'] ?? 2]])]),
            ['2026020700:1' => ['EV' => 1200, 'PP' => 0, 'PK' => 0]]];
    };
    $this->appearance = function (int $id, string $date, string $season = '20262027', int $team = 1): void {
        ($this->game)($id, $date, $season, $team);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => 101, 'nhl_team_id' => $team,
            'toi' => 600, 'sat' => 1, 'sog' => 1, 'updated_at' => now()->subHour()]);
        DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $id, 'player_id' => $this->player,
            'nhl_player_id' => 101, 'team_id' => $team, 'strength' => 'EV', 'toi' => 600, 'updated_at' => now()->subHour()]);
        $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $id, 'period' => 1, 'type_desc_key' => 'shot-on-goal']);
        DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $event, 'nhl_game_id' => $id, 'shooter_player_id' => 101,
            'attempt_result' => 'shot', 'is_shot_attempt' => true, 'is_shot_on_goal' => true, 'is_goal' => false,
            'strength' => 'EV', 'strength_bucket' => 'ev', 'period_type' => 'REG', 'updated_at' => now()->subHour()]);
    };
});

it('uses three prior seasons through team game twenty one', function (): void {
    expect($this->trends->baseline(21))->toMatchArray(['quarter' => 1, 'historical_weight' => 1.0, 'season_weight' => 0.0]);
});
it('switches to the equal blend at team game twenty two', function (): void {
    expect($this->trends->baseline(22))->toMatchArray(['quarter' => 2, 'historical_weight' => 0.5, 'season_weight' => 0.5, 'season_through_gp' => 21]);
});
it('retains the blended reference through team game forty two', function (): void {
    expect($this->trends->baseline(42)['quarter'])->toBe(2);
});
it('uses the first forty two team games at game forty three', function (): void {
    expect($this->trends->baseline(43))->toMatchArray(['quarter' => 3, 'historical_weight' => 0.0, 'season_through_gp' => 42]);
});
it('keeps the first forty two reference through game sixty three', function (): void {
    expect($this->trends->baseline(63)['season_through_gp'])->toBe(42);
});
it('uses the first sixty three team games from game sixty four onward', function (): void {
    expect($this->trends->baseline(64))->toMatchArray(['quarter' => 4, 'season_through_gp' => 63]);
});
it('blends component rates with the agreed equal weights', function (): void {
    expect($this->trends->blend(['value' => 10], ['value' => 20], $this->trends->baseline(22)))->toBe(15.0);
});
it('keeps a missing required baseline component unavailable', function (): void {
    expect($this->trends->blend(['value' => null], ['value' => 20], $this->trends->baseline(22)))->toBeNull();
});
it('ignores historical values once the reference is wholly this season', function (): void {
    expect($this->trends->blend(['value' => null], ['value' => 20], $this->trends->baseline(43)))->toBe(20.0);
});
it('calculates individual rates from matching strength seconds', function (): void {
    $result = $this->trends->measure(...($this->data)());
    expect($result['EV_sat_per_60']['value'])->toBe(24.0)->and($result['EV_sog_per_60']['value'])->toBe(12.0);
});
it('uses team strength clock rather than total skater minutes for usage share', function (): void {
    expect($this->trends->measure(...($this->data)())['EV_share_pct']['value'])->toBe(50.0);
});
it('retains legitimate zero shots when exposure exists', function (): void {
    $result = $this->trends->measure(...($this->data)(['sat' => 0, 'sog' => 0]));
    expect($result['EV_sog_per_60']['value'])->toBe(0.0)->and($result['EV_sog_per_60']['missing_games'])->toBe(0);
});
it('does not turn missing facts into a zero shooting rate', function (): void {
    $result = $this->trends->measure(...($this->data)(['appearance' => ['has_shot_facts' => false]]));
    expect($result['EV_sog_per_60']['value'])->toBeNull()->and($result['EV_sog_per_60']['missing_games'])->toBe(1);
});
it('keeps zero opportunity rates unavailable while retaining zero PP time', function (): void {
    $result = $this->trends->measure(...($this->data)());
    expect($result['PP_sog_per_60']['value'])->toBeNull()->and($result['PP_share_pct']['value'])->toBeNull()
        ->and($result['PP_toi_per_game']['value'])->toBe(0.0);
});
it('does not invent rates for attempts without matching exposure', function (): void {
    $result = $this->trends->measure(...($this->data)(['strength' => 'PK']));
    expect($result['PK_sat_per_60']['value'])->toBeNull()->and($result['PK_sat_per_60']['missing_games'])->toBe(1);
});
it('pools numerators and denominators before computing rates', function (): void {
    [$a, $e, $f, $c] = ($this->data)();
    $a->push((object) ['nhl_game_id' => 2026020701, 'nhl_team_id' => 1, 'has_shot_facts' => true]);
    $e->put(2026020701, collect([(object) ['strength' => 'EV', 'toi' => 1200]]));
    $f->put(2026020701, collect([(object) ['strength' => 'EV', 'sat' => 2, 'source_sat' => 2, 'sog' => 1]]));
    $c['2026020701:1'] = ['EV' => 1200];
    expect($this->trends->measure($a, $e, $f, $c)['EV_sat_per_60']['value'])->toBe(12.0);
});
it('does not borrow a current team clock for a former team appearance', function (): void {
    [$a, $e, $f, $c] = ($this->data)(['appearance' => ['nhl_team_id' => 3]]);
    expect($this->trends->measure($a, $e, $f, $c)['EV_share_pct']['value'])->toBeNull();
});
it('is idempotent for repeated admission of the same roster and cutoff', function (): void {
    $first = ($this->admit)();
    expect(($this->admit)())->toBe($first)->and(DB::table(NhlPlayerPregameTrends::TABLE)->count())->toBe(1);
});
it('preserves completed players while admitting a newly added participant', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete', 'payload' => '{"saved":true}']);
    $this->record['players'][102] = ['team' => 1, 'role' => 'D', 'name' => 'Added Player'];
    $ids = $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z');
    expect($ids)->toHaveCount(2)->and(json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true)['saved'])->toBeTrue()
        ->and(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('does not reset completed rows during an explicit partial repair', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete']);
    ($this->admit)(true);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('gives an explicit failed repair a new generation', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'failed']);
    ($this->admit)(true);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(2);
});
it('rejects obsolete worker generations before calculation', function (): void {
    $id = ($this->admit)();
    $this->partialMock(NhlPlayerPregameTrends::class)->shouldNotReceive('calculate');
    app(NhlPlayerPregameTrends::class)->build($id, 0);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->status)->toBe('queued');
});
it('makes late old worker failures harmless to replacement rows', function (): void {
    $id = ($this->admit)();
    $this->trends->failed($id, 0, 'Old failure');
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->status)->toBe('queued');
});
it('records optional failure without creating a core context run', function (): void {
    $id = ($this->admit)();
    $this->trends->failed($id, 1, 'Missing facts');
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->status)->toBe('failed')
        ->and(DB::table('nhl_pregame_context_runs')->count())->toBe(0)
        ->and(DB::table('nhl_prepared_prediction_builds')->count())->toBe(0);
});
it('routes optional work to routine projections instead of urgent prediction capacity', function (): void {
    expect((new BuildNhlPlayerPregameTrendsJob(1, 1))->queue)->toBe('projections')
        ->and((new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-01T11:00:00Z'))->queue)->toBe('projections');
});
it('keeps uninstalled optional storage readable as unavailable', function (): void {
    Schema::shouldReceive('hasTable')->with(NhlPlayerPregameTrends::TABLE)->andReturnFalse();
    expect($this->trends->inspect(2026020800)['available'])->toBeFalse()->and($this->trends->requestGame(2026020800, '2027-01-01'))->toBe([]);
});
it('keeps timing and source data unchanged on an optional inspection', function (): void {
    ($this->admit)();
    DB::enableQueryLog();
    $this->trends->inspect(2026020800);
    $writes = collect(DB::getQueryLog())->filter(fn ($r): bool => preg_match('/^\s*(insert|update|delete)/i', $r['query']) === 1);
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect($writes)->toBeEmpty();
});
it('uses team GP rather than individual appearances for quarter selection', function (): void {
    for ($n = 1; $n <= 21; $n++) {
        ($this->game)(2026020000 + $n, sprintf('2026-11-%02d', $n));
    }
    $id = ($this->admit)();
    $payload = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    expect($payload['team_game_number'])->toBe(22)->and($payload['baseline']['quarter'])->toBe(2);
});
it('excludes the target game and later outcomes from all reference samples', function (): void {
    ($this->appearance)(2026020799, '2026-12-31');
    ($this->appearance)(2026020801, '2027-01-02');
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    expect($p['source_game_ids'])->not->toContain(2026020800, 2026020801);
});
it('uses exactly the three prior NHL seasons independent of SAT models', function (): void {
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    expect($p['baseline']['historical_season_ids'])->toBe(['20232024', '20242025', '20252026'])
        ->and(DB::table('nhl_model_runs')->count())->toBe(0);
});
it('retains unknown official appearances when a historical summary is missing', function (): void {
    ($this->game)(2026020799, '2026-12-31');
    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020799, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi_seconds' => 600]);
    [$history] = app(NhlPregameContextBuilder::class)->playerTrendInputs(101, now(), '20262027');
    expect($history)->toHaveCount(1)->and($history->first()->missing_summary)->toBeTrue();
});
it('marks unchecked source data partial without changing prediction readiness records', function (): void {
    ($this->appearance)(2026020799, '2026-12-31');
    $id = ($this->admit)();
    $this->trends->build($id, 1);
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($row->status)->toBe('partial')->and(json_decode($row->payload, true)['source_issues'])->not->toBeEmpty()
        ->and(DB::table('nhl_prepared_prediction_builds')->count())->toBe(0);
});
it('recovers a lost queued optional delivery with a new generation', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['queued_at' => now()->subMinutes(4)]);
    $this->trends->recover();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(2);
    Bus::assertDispatched(BuildNhlPlayerPregameTrendsJob::class, fn ($job): bool => $job->id === $id && $job->generation === 2);
});
it('does not recover a live optional lease', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'running', 'lease_expires_at' => now()->addMinute()]);
    $this->trends->recover();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('bounds repeated abandoned optional work and retains its payload', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['queued_at' => now()->subMinutes(4), 'recoveries' => 3, 'payload' => '{"retained":true}']);
    $this->trends->recover();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($row->status)->toBe('failed')->and($row->payload)->toBe('{"retained":true}');
});

it('keeps new calendar samples inside the requested team game window after an injury absence', function (): void {
    ($this->appearance)(2026020701, '2026-12-20');
    for ($n = 21; $n <= 26; $n++) {
        ($this->game)(2026020700 + $n, '2026-12-'.$n);
    }
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    $metric = collect($p['comparisons'])->first(fn ($c): bool => $c['window'] === 'last_5' && $c['metric'] === 'EV_sog_per_60');
    expect($metric['sample']['games'])->toBe(0)->and($metric['recent'])->toBeNull();
});

it('does not require historical Pregame snapshots to calculate a new game extension', function (): void {
    ($this->appearance)(2026020799, '2026-12-31');
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    expect($p['comparisons'])->not->toBeEmpty()->and(DB::table('nhl_player_game_pregame_contexts')->count())->toBe(0);
});

it('excludes older career seasons outside the three season historical reference', function (): void {
    ($this->appearance)(2022020100, '2022-12-20', '20222023');
    ($this->appearance)(2023020100, '2023-12-20', '20232024');
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    expect($p['source_game_ids'])->toContain(2023020100)->not->toContain(2022020100);
});

it('leaves missing relative percentages null when a historical baseline is zero', function (): void {
    ($this->appearance)(2025020100, '2025-12-20', '20252026');
    ($this->appearance)(2026020799, '2026-12-31');
    DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', 2025020100)->update(['shooter_player_id' => 999]);
    $id = ($this->admit)();
    $p = $this->trends->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    $metric = collect($p['comparisons'])->first(fn ($c): bool => $c['window'] === 'last_5' && $c['metric'] === 'EV_sat_per_60');
    expect($metric['baseline'])->toBe(0.0)->and($metric['signed_change'])->toBe(6.0)->and($metric['percentage_change'])->toBeNull();
});

it('reads progress metadata without loading stored trend payloads', function (): void {
    ($this->admit)();
    DB::enableQueryLog();
    $this->trends->summary();
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q): bool => str_contains($q, NhlPlayerPregameTrends::TABLE));
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect($queries)->toHaveCount(6);
    foreach ($queries as $query) {
        expect($query)->not->toContain('payload');
    }
});

it('publishes descriptive trend families through the existing research registry', function (): void {
    $id = ($this->admit)();
    $p = ['complete' => true, 'proof' => ['usage' => true, 'shots' => true, 'deployment' => true], 'team_game_number' => 22,
        'baseline' => $this->trends->baseline(22), 'limits' => ['player_strength_ratings' => false],
        'comparisons' => [['metric' => 'EV_share_pct', 'recent' => 50, 'baseline' => 35]], 'deployment' => []];
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete',
        'payload' => json_encode($p, JSON_THROW_ON_ERROR), 'source_hash' => str_repeat('a', 64)]);
    $this->trends->publishGameFor($id);
    expect(DB::table('nhl_research_facts')->count())->toBe(3)
        ->and(DB::table('nhl_research_fact_scopes')->value('producer'))->toBe('player_trends');
    $this->trends->publishGameFor($id);
    expect(DB::table('nhl_research_fact_revisions')->count())->toBe(3);
});

it('does not publish unconfirmed source families as confirmed research facts', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'partial', 'payload' => json_encode([
        'proof' => ['usage' => false, 'shots' => false, 'deployment' => false],
    ], JSON_THROW_ON_ERROR), 'source_hash' => str_repeat('b', 64)]);
    $this->trends->publishGameFor($id);
    expect(DB::table('nhl_research_facts')->count())->toBe(0)
        ->and(DB::table('nhl_research_fact_scopes')->value('assessment_status'))->toBe('partial');
});

it('limits optional queue admissions to two calculations', function (): void {
    $this->record['players'][102] = ['team' => 1, 'role' => 'F', 'name' => 'Second Skater'];
    $this->record['players'][103] = ['team' => 1, 'role' => 'D', 'name' => 'Third Skater'];
    $this->trends->requestGame(2026020800, '2027-01-01T11:00:00Z');

    expect(DB::table(NhlPlayerPregameTrends::TABLE)->whereNotNull('dispatched_at')->count())->toBe(2);
    Bus::assertDispatchedTimes(BuildNhlPlayerPregameTrendsJob::class, 2);
});

it('does not replace queued optional work with pending delivery evidence', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['queued_at' => now()->subMinutes(4)]);
    $service = Mockery::mock(NhlPlayerPregameTrends::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $service->shouldReceive('hasPendingDelivery')->once()->with($id, 1)->andReturnTrue();
    $service->recover();

    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});

it('preserves queued work when redis delivery inspection is unavailable', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['queued_at' => now()->subMinutes(4)]);
    config(['queue.default' => 'redis', 'queue.connections.redis.driver' => 'redis']);
    Illuminate\Support\Facades\Redis::shouldReceive('connection')->andThrow(new RuntimeException('Unavailable'));
    $this->trends->recover();

    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
