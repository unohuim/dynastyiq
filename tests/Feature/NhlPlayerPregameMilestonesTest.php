<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPlayerPregameTrendsJob;
use App\Models\ApiClient;
use App\Models\User;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPlayerPregameMilestones;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlTierOneHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    config(['cache.default' => 'array']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    $this->milestones = app(NhlPlayerPregameMilestones::class);
    $this->trends = app(NhlPlayerPregameTrends::class);
    $this->partialMock(NhlTierOneHealth::class)->shouldReceive('cache')->andReturn(Cache::store('array'));
    DB::table('players')->insert(['nhl_id' => 101, 'nhl_team_id' => 1, 'first_name' => 'Test', 'last_name' => 'Milestone', 'full_name' => 'Test Milestone', 'position' => 'C']);
    foreach ([1 => 'TOR', 2 => 'BOS', 3 => 'NYR'] as $id => $abbrev) {
        DB::table('nhl_teams')->insert(['nhl_id' => $id, 'abbrev' => $abbrev]);
    }
    $this->game = function (int $id, string $date, array $extra = []): void {
        DB::table('nhl_games')->insert([...['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2, 'game_state' => 'OFF',
            'start_time_utc' => $date.' 19:00:00', 'game_date' => $date, 'game_dow' => 'Friday', 'game_month' => 'January',
            'home_team_id' => 1, 'away_team_id' => 2, 'home_team_score' => 0, 'away_team_score' => 0,
            'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS', 'updated_at' => '2027-01-01 09:00:00'], ...$extra]);
    };
    ($this->game)(2026020800, '2027-01-02', ['game_state' => 'FUT']);
    $this->confirm = function (int $id): void {
        $owner = app(NhlTierOneHealth::class);
        $season = DB::table('nhl_games')->where('nhl_game_id', $id)->value('season_id');
        $saved = $owner->cache()->get($owner->key($season, 2), ['rows' => []]);
        $saved['rows'][$id]['sources']['boxscore'] = ['coverage' => 'complete', 'quality' => 'pass', 'unchecked' => [], 'records' => DB::table('nhl_boxscores')->where('nhl_game_id', $id)->count(), 'checked_at' => '2027-01-02T10:00:00Z'];
        $owner->cache()->forever($owner->key($season, 2), $saved);
    };
    $this->appearance = function (int $id, string $date, int $goals, array $extra = []): void {
        $season = $extra['season_id'] ?? '20262027';
        $team = $extra['team_id'] ?? 1;
        ($this->game)($id, $date, ['season_id' => $season, 'home_team_id' => $team, 'home_team_score' => $goals]);
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => $id, 'nhl_player_id' => 101, 'nhl_team_id' => $team,
            'position' => $extra['position'] ?? 'C', 'toi_seconds' => 1200, 'goals' => $goals, 'points' => $goals,
            'updated_at' => '2027-01-01 09:00:00', ...($extra['box'] ?? [])]);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => 101, 'nhl_team_id' => $team,
            'toi' => 1200, 'g' => $goals, 'pts' => $goals, 'updated_at' => '2027-01-01 09:00:00', ...($extra['summary'] ?? [])]);
        ($this->confirm)($id);
    };
    $this->record = ['players' => [101 => ['team' => 1, 'role' => 'F', 'name' => 'Test Milestone']], 'lineups' => [], 'starters' => []];
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldReceive('anticipatedParticipants')->andReturnUsing(fn () => $this->record);
    $this->admit = fn (bool $repair = false): int => $this->trends->requestGame(2026020800, '2027-01-02T11:00:00Z', $repair, NhlPlayerPregameMilestones::VERSION)[0];
    $this->calculate = fn (): array => $this->milestones->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find(($this->admit)()));
    $this->build = function (): int {
        $id = ($this->admit)();
        $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
        $this->trends->build($id, (int) $row->generation);
        $this->trends->publishGameFor($id);
        return $id;
    };
    $this->goals = fn (array $p): array => array_values(array_filter($p['milestones'], fn ($m): bool => $m['metric'] === 'g' && $m['scope'] === 'season_total'));
    $this->token = 'milestones-fixture-token';
    $this->client = ApiClient::create(['name' => 'Milestones', 'slug' => 'milestones', 'token_prefix' => 'milestones',
        'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->read = fn () => $this->withToken($this->token)->getJson('/api/nhl-research-facts?nhl_game_id=2026020800&producer=player_milestones');
});
afterEach(function (): void { $this->travelBack(); });

it('builds saves and serves a confirmed approaching season milestone through HTTP', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->build)();
    $this->assertDatabaseHas(NhlPlayerPregameTrends::TABLE, ['version' => 'player_milestones_v1', 'status' => 'complete']);
    ($this->read)()->assertOk()->assertJsonPath('items.0.data.position', 'C')->assertJsonPath('items.0.data.position_group', 'F')->assertJsonPath('items.0.data.milestones.0.current_total', 8)->assertJsonPath('items.0.data.milestones.0.target', 10)
        ->assertJsonPath('items.0.data.milestones.0.distance', 2)->assertJsonPath('items.0.data.milestones.0.status', 'approaching');
});
it('does not create an approaching milestone outside its distance', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 7);
    expect(($this->goals)(($this->calculate)()))->toBe([]);
});
it('recognizes reaching a target exactly', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', 8);
    ($this->appearance)(2026020701, '2027-01-01', 2);
    $m = ($this->goals)(($this->calculate)())[0];
    expect($m['status'])->toBe('reached')->and($m['trigger_game_id'])->toBe(2026020701);
});
it('recognizes passing a target in a multiple goal game', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', 29);
    ($this->appearance)(2026020701, '2027-01-01', 2);
    $m = ($this->goals)(($this->calculate)())[0];
    expect($m['target'])->toBe(30)->and($m['previous_total'])->toBe(29)->and($m['status'])->toBe('passed');
});
it('recognizes every round target crossed in one update', function (): void {
    expect($this->milestones->targets(9, 31, 10, 2))->toBe([10, 20, 30]);
});
it('does not manufacture a milestone for zero goals', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 0);
    $p = ($this->calculate)();
    expect($p['comparisons']['g']['current']['total'])->toBe(0)->and(($this->goals)($p))->toBe([]);
});
it('counts appearances across teams after a trade', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', 5, ['team_id' => 3]);
    ($this->appearance)(2026020701, '2027-01-01', 3);
    expect(($this->calculate)()['comparisons']['g']['current']['total'])->toBe(8);
});
it('excludes playoff results from regular season milestones', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', 8);
    ($this->appearance)(2026020701, '2027-01-01', 20);
    DB::table('nhl_games')->where('nhl_game_id', 2026020701)->update(['game_type' => 3]);
    expect(($this->calculate)()['comparisons']['g']['current']['total'])->toBe(8);
});
it('does not use a game beginning after the saved cutoff', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->appearance)(2026020701, '2027-01-03', 20);
    expect(($this->calculate)()['comparisons']['g']['current']['total'])->toBe(8);
});
it('leaves a statistic incomplete when its summary is missing', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_game_summaries')->delete();
    $p = ($this->calculate)();
    expect($p['comparisons']['g']['current']['confirmed'])->toBeFalse()->and($p['comparisons']['g']['current']['total'])->toBeNull();
});
it('does not treat a missing boxscore as a nonappearance', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_boxscores')->delete();
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeFalse();
});
it('keeps goals available when only the blocks statistic disagrees', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8, ['summary' => ['b' => 2]]);
    $p = ($this->calculate)();
    expect($p['comparisons']['g']['current']['confirmed'])->toBeTrue()->and($p['comparisons']['b']['current']['confirmed'])->toBeFalse();
});
it('never queries shifts on ice buckets or mandatory prediction inputs', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->admit)();
    DB::enableQueryLog();
    $this->milestones->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id));
    $sql = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    expect($sql->filter(fn ($q): bool => preg_match('/nhl_shift|nhl_unit|shot_attempt|expected_goals_model|nhl_player_game_pregame_context|nhl_prepared_prediction/', $q) === 1))->toHaveCount(0);
});
it('accepts complete participants despite an unrelated goalie quality finding', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $owner = app(NhlTierOneHealth::class);
    $key = $owner->key('20262027', 2);
    $check = $owner->cache()->get($key);
    $check['rows'][2026020700]['sources']['boxscore']['quality'] = 'fail';
    $check['rows'][2026020700]['sources']['boxscore']['issues'] = ['Goalie 102: saves plus goals against differ from shots against.'];
    $owner->cache()->forever($key, $check);
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeTrue();
});
it('requires fresh participant coverage rather than old checked percentages', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_boxscores')->update(['updated_at' => '2027-01-02 10:30:00']);
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeFalse();
});
it('requires a known complete participant roster', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    app(NhlTierOneHealth::class)->cache()->flush();
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeFalse();
});
it('does not count team shootout credit as an individual goal', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_games')->where('nhl_game_id', 2026020700)->update(['period_type' => 'SO', 'home_team_score' => 9]);
    expect(($this->calculate)()['comparisons']['g']['current']['total'])->toBe(8);
});
it('separates last season from the highest verified prior season', function (): void {
    ($this->appearance)(2025020700, '2026-01-01', 10, ['season_id' => '20252026']);
    ($this->appearance)(2024020700, '2025-01-01', 20, ['season_id' => '20242025']);
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $c = ($this->calculate)()['comparisons']['g'];
    expect($c['last_season']['total'])->toBe(10)->and($c['best_verified']['total'])->toBe(20)
        ->and($c['best_verified']['best_season_ids'])->toBe(['20242025']);
});
it('does not claim a career best from limited stored history', function (): void {
    ($this->appearance)(2025020700, '2026-01-01', 10, ['season_id' => '20252026']);
    expect(($this->calculate)()['comparisons']['g']['best_verified']['scope'])->toBe('verified_stored_seasons_not_career');
});
it('keeps a rookie previous season benchmark unavailable', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    expect(($this->calculate)()['comparisons']['g']['last_season']['total'])->toBeNull();
});
it('reports matching and passing last season as distinct targets', function (): void {
    ($this->appearance)(2025020700, '2026-01-01', 10, ['season_id' => '20252026']);
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $m = array_values(array_filter(($this->calculate)()['milestones'], fn ($m): bool => $m['metric'] === 'g' && $m['scope'] === 'last_season'));
    expect(array_column($m, 'action'))->toBe(['match', 'pass'])->and(array_column($m, 'target'))->toBe([10, 11]);
});
it('counts official goalie win decisions without inferring them from team wins', function (): void {
    DB::table('players')->update(['position' => 'G', 'is_goalie' => true]);
    ($this->appearance)(2026020700, '2027-01-01', 0, ['position' => 'G', 'summary' => ['goalie_decision' => 'ND']]);
    expect(($this->calculate)()['comparisons']['wins']['current']['total'])->toBe(0);
});
it('includes native overtime and shootout win decisions', function (): void {
    DB::table('players')->update(['position' => 'G', 'is_goalie' => true]);
    ($this->appearance)(2026020700, '2026-12-30', 0, ['position' => 'G', 'summary' => ['goalie_decision' => 'OTW']]);
    ($this->appearance)(2026020701, '2027-01-01', 0, ['position' => 'G', 'summary' => ['goalie_decision' => 'SOW']]);
    expect(($this->calculate)()['comparisons']['wins']['current']['total'])->toBe(2);
});
it('uses the recorded shutout instead of guessing from zero goals against', function (): void {
    DB::table('players')->update(['position' => 'G', 'is_goalie' => true]);
    ($this->appearance)(2026020700, '2027-01-01', 0, ['position' => 'G', 'summary' => ['goalie_decision' => 'ND', 'so' => 0]]);
    expect(($this->calculate)()['comparisons']['so']['current']['total'])->toBe(0);
});
it('retains a stable logical milestone across different upcoming games', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $first = ($this->goals)(($this->calculate)())[0];
    ($this->game)(2026020801, '2027-01-03', ['game_state' => 'FUT']);
    $id = $this->trends->requestGame(2026020801, '2027-01-02T11:00:00Z', false, NhlPlayerPregameMilestones::VERSION)[0];
    $next = ($this->goals)($this->milestones->calculate(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)))[0];
    expect($next['milestone_id'])->toBe($first['milestone_id']);
});
it('preserves completed generations on repeated unchanged admission', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    ($this->admit)(true);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(1);
});
it('replaces only this version when a counting source is corrected', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    $legacy = $this->trends->requestGame(2026020800, '2027-01-02T11:00:00Z')[0];
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $legacy)->update(['status' => 'complete']);
    DB::table('nhl_boxscores')->update(['goals' => 7, 'points' => 7]);
    DB::table('nhl_game_summaries')->update(['g' => 7, 'pts' => 7]);
    DB::table('nhl_games')->where('nhl_game_id', 2026020700)->update(['home_team_score' => 7]);
    ($this->admit)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe(2)
        ->and(DB::table(NhlPlayerPregameTrends::TABLE)->find($legacy)->generation)->toBe(1);
});
it('labels retained facts while their replacement is pending', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'queued']);
    $this->milestones->publish(2026020800);
    ($this->read)()->assertOk()->assertJsonPath('items.0.data.freshness', 'replacement_pending')->assertJsonPath('items.0.data.complete', false);
});
it('serves saved API facts without calculating or scheduling work', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->build)();
    Bus::fake();
    $this->mock(NhlPlayerPregameMilestones::class)->shouldNotReceive('calculate')->shouldNotReceive('supportIdentity');
    ($this->read)()->assertOk();
    Bus::assertNothingDispatched();
});
it('keeps duplicate publication idempotent', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->build)();
    $count = DB::table('nhl_research_fact_revisions')->count();
    $this->milestones->publish(2026020800);
    expect(DB::table('nhl_research_fact_revisions')->count())->toBe($count);
});
it('admits milestones as part of ordinary optional pregame preparation', function (): void {
    (new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-02T11:00:00Z'))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->orderBy('id')->pluck('version')->unique()->values()->all())->toBe(['player_trends_v1', 'pregame_stories_v1', 'player_milestones_v1']);
    Bus::assertDispatchedTimes(BuildNhlPlayerPregameTrendsJob::class, 2);
});
it('restricts a milestone retry to its own version', function (): void {
    (new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-02T11:00:00Z', true, NhlPlayerPregameMilestones::VERSION))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->orderBy('id')->pluck('version')->unique()->values()->all())->toBe(['player_milestones_v1']);
});
it('denies guests access to the milestone API', function (): void {
    $this->getJson('/api/nhl-research-facts?nhl_game_id=2026020800&producer=player_milestones')->assertUnauthorized();
});
it('denies unscoped API clients access to milestones', function (): void {
    $this->client->update(['scopes' => []]);
    ($this->read)()->assertForbidden();
});
it('denies revoked API clients access to milestones', function (): void {
    $this->client->update(['revoked_at' => now()]);
    ($this->read)()->assertForbidden();
});
it('denies guests access to milestone preparation controls', function (): void {
    $this->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800, 'version' => 'player_milestones_v1'])->assertUnauthorized();
});
it('denies ordinary users access to milestone preparation controls', function (): void {
    $this->actingAs(User::factory()->create())->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800, 'version' => 'player_milestones_v1'])->assertForbidden();
});
it('does not publish invented values when no milestone preparation exists', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('assessment.status', 'unassessed')->assertJsonPath('items', []);
});

it('allows administrators to queue only milestone repair through HTTP', function (): void {
    $admin = User::factory()->create();
    $role = \App\Models\Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->actingAs($admin)->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800, 'version' => 'player_milestones_v1'])->assertAccepted();
    Bus::assertDispatched(QueueNhlPlayerPregameTrendsJob::class, fn ($job): bool => $job->version === 'player_milestones_v1' && $job->repair);
});
it('rejects an unknown milestone preparation version', function (): void {
    $admin = User::factory()->create();
    $role = \App\Models\Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->actingAs($admin)->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800, 'version' => 'invented_v1'])->assertUnprocessable();
    Bus::assertNothingDispatched();
});
it('returns independently saved milestone progress through the administrator inspector', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->build)();
    $admin = User::factory()->create();
    $role = \App\Models\Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->actingAs($admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')->assertOk()
        ->assertJsonPath('player_trends.milestones.players.0.payload.comparisons.g.current.total', 8);
});
it('denies ordinary members access to saved milestone inspection', function (): void {
    $this->actingAs(User::factory()->create())->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')->assertForbidden();
});
it('denies guests access to the milestone changes feed', function (): void {
    $this->getJson('/api/nhl-research-facts/changes?nhl_game_id=2026020800&producer=player_milestones')->assertUnauthorized();
});
it('revises a corrected achievement without changing the player fact identity', function (): void {
    ($this->appearance)(2026020700, '2026-12-30', 29);
    ($this->appearance)(2026020701, '2027-01-01', 2);
    ($this->build)();
    $first = ($this->read)()->json('items.0');
    DB::table('nhl_boxscores')->where('nhl_game_id', 2026020701)->update(['goals' => 0, 'points' => 0]);
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020701)->update(['g' => 0, 'pts' => 0]);
    DB::table('nhl_games')->where('nhl_game_id', 2026020701)->update(['home_team_score' => 0]);
    ($this->build)();
    $next = ($this->read)()->json('items.0');
    expect($next['fact_id'])->toBe($first['fact_id'])->and($next['revision'])->toBeGreaterThan($first['revision'])
        ->and($next['data']['milestones'][0]['status'])->toBe('approaching')->and($next['data']['milestones'][0]['trigger_game_id'])->toBeNull();
});
it('supports previously serialized admission jobs with no version property', function (): void {
    $job = new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-02T11:00:00Z');
    $serialized = serialize($job);
    expect($serialized)->not->toContain('s:7:"version"');
    $old = unserialize($serialized, ['allowed_classes' => [QueueNhlPlayerPregameTrendsJob::class]]);
    expect($old->version)->toBeNull();
    $old->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameMilestones::VERSION)->exists())->toBeTrue();
});
it('retains ordinary source-stat confirmation when other games are currently live', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->game)(2026020701, '2027-01-02', ['game_state' => 'LIVE', 'start_time_utc' => '2027-01-02 10:00:00']);
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeTrue();
});

it('does not create another verified-best identity when additional reference coverage agrees', function (): void {
    ($this->appearance)(2025020700, '2026-01-01', 40, ['season_id' => '20252026']);
    ($this->appearance)(2026020700, '2027-01-01', 38);
    $find = fn ($p) => collect($p['milestones'])->first(fn ($m): bool => $m['metric'] === 'g' && $m['scope'] === 'best_verified_seasons' && $m['action'] === 'match');
    $first = $find(($this->calculate)());
    ($this->appearance)(2024020700, '2025-01-01', 20, ['season_id' => '20242025']);
    $next = $find(($this->calculate)());
    expect($next['milestone_id'])->toBe($first['milestone_id'])->and($next['reference_season_ids'])->toHaveCount(2);
});
it('does not reuse participant confirmation after source rows disappear', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020700, 'nhl_player_id' => 102, 'nhl_team_id' => 2, 'toi_seconds' => 100, 'position' => 'C', 'updated_at' => '2027-01-01 09:00:00']);
    expect(($this->calculate)()['comparisons']['g']['current']['confirmed'])->toBeFalse();
});
it('does not publish scratch-only subjects as upcoming active participants', function (): void {
    $this->record['players'] = [];
    $this->record['lineups'] = [1 => ['players' => [['nhl_player_id' => 101, 'player_name' => 'Test Milestone', 'lineup_role' => 'scratch', 'line_key' => null]]]];
    expect($this->trends->requestGame(2026020800, '2027-01-02T11:00:00Z', false, NhlPlayerPregameMilestones::VERSION))->toBe([]);
});

it('does not silently drop a positive summary appearance with zero boxscore time', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 0, ['box' => ['toi_seconds' => 0]]);
    $p = ($this->calculate)();
    expect($p['comparisons']['g']['current']['confirmed'])->toBeFalse()
        ->and(collect($p['source_issues'])->pluck('reason')->all())->toContain('participant_time_conflicting');
});
it('keeps an unused zero-time backup out of goalie appearances', function (): void {
    DB::table('players')->update(['position' => 'G', 'is_goalie' => true]);
    ($this->appearance)(2026020700, '2027-01-01', 0, ['position' => 'G', 'box' => ['toi_seconds' => 0], 'summary' => ['toi' => 0, 'goalie_decision' => 'ND']]);
    expect(($this->calculate)()['comparisons']['gp']['current']['total'])->toBe(0);
});
it('does not turn a null counting value into a confirmed zero', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 0);
    $this->record['players'][101]['role'] = 'G';
    DB::table('players')->update(['position' => 'G', 'is_goalie' => true]);
    DB::table('nhl_game_summaries')->update(['goalie_decision' => null]);
    expect(($this->calculate)()['comparisons']['wins']['current']['confirmed'])->toBeFalse();
});

it('keeps selected-version admission distinct from ordinary all-version preparation', function (): void {
    $all = new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-02T11:00:00Z', true);
    $one = new QueueNhlPlayerPregameTrendsJob(2026020800, '2027-01-02T11:00:00Z', true, NhlPlayerPregameTrends::VERSION);
    expect($all->uniqueId())->not->toBe($one->uniqueId());
});
it('publishes an explicit unavailable state instead of exceeding the public evidence budget', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    $row = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $p = json_decode($row->payload, true);
    $p['milestones'] = array_fill(0, 100, $p['milestones'][0]);
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode($p)]);
    $this->milestones->publish(2026020800);
    ($this->read)()->assertOk()->assertJsonPath('items.0.data.milestones_available', false)->assertJsonPath('items.0.data.reason', 'public_evidence_limit');
});

it('does not turn verified prior nonparticipation into a rookie benchmark of zero', function (): void {
    DB::table('players')->insert(['nhl_id' => 102, 'first_name' => 'Other', 'last_name' => 'Player', 'full_name' => 'Other Player']);
    ($this->appearance)(2025020700, '2026-01-01', 5, ['season_id' => '20252026']);
    DB::table('nhl_boxscores')->where('nhl_game_id', 2025020700)->update(['nhl_player_id' => 102]);
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2025020700)->update(['nhl_player_id' => 102]);
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $prior = ($this->calculate)()['comparisons']['g']['last_season'];
    expect($prior['confirmed'])->toBeFalse()->and($prior['total'])->toBeNull()->and($prior['reason'])->toBe('no_prior_appearances');
});
it('does not authorize withdrawals from a malformed saved assessment', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode(['version' => 'player_milestones_v1', 'player_id' => 101, 'team_id' => 1, 'complete' => true])]);
    $this->milestones->publish(2026020800);
    ($this->read)()->assertOk()->assertJsonPath('assessment.status', 'partial')->assertJsonCount(1, 'items');
});

it('preserves canonical shootout outcome fallback when the period-type alias differs', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    DB::table('nhl_games')->where('nhl_game_id', 2026020700)->update(['period_type' => 'REG', 'home_team_score' => 9, 'game_outcome' => json_encode(['lastPeriodType' => 'SO'])]);
    expect(($this->calculate)()['comparisons']['g']['current']['total'])->toBe(8);
});

it('publishes a reconciled career target through the existing milestone API without historical game rebuilding', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 7);
    $player = DB::table('players')->where('nhl_id', 101)->value('id');
    $past = ['season' => 20252026, 'leagueAbbrev' => 'NHL', 'gameTypeId' => 2, 'sequence' => 1,
        'teamName' => ['default' => 'Toronto Maple Leafs'], 'gamesPlayed' => 800, 'goals' => 390, 'assists' => 0, 'points' => 390, 'shots' => 3000, 'powerPlayPoints' => 100];
    $current = [...$past, 'season' => 20262027, 'gamesPlayed' => 1, 'goals' => 7, 'points' => 7, 'shots' => 0, 'powerPlayPoints' => 0];
    DB::table('player_external_identities')->insert(['player_id' => $player, 'provider' => 'nhl', 'provider_player_id' => '101',
        'last_seen_at' => '2027-01-02 09:00:00', 'raw_payload' => json_encode(['playerId' => 101,
            'careerTotals' => ['regularSeason' => ['gamesPlayed' => 801, 'goals' => 397, 'assists' => 0, 'points' => 397, 'shots' => 3000, 'powerPlayPoints' => 100]],
            'seasonTotals' => [$past, $current]])]);
    $id = ($this->build)();
    $this->assertDatabaseHas(NhlPlayerPregameTrends::TABLE, ['id' => $id, 'status' => 'complete']);
    $data = ($this->read)()->assertOk()->json('items.0.data');
    expect($data['career']['metrics']['g']['total'])->toBe(397)
        ->and(collect($data['milestones'])->firstWhere('scope', 'career_total')['target'])->toBe(400)
        ->and(DB::table('nhl_games')->count())->toBe(2);
    Http::assertNothingSent();
});
it('keeps missing career evidence independent from confirmed season milestones', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    ($this->build)();
    ($this->read)()->assertOk()->assertJsonPath('items.0.data.career.metrics.g.confirmed', false)
        ->assertJsonPath('items.0.data.career.metrics.g.total', null)
        ->assertJsonPath('items.0.data.milestones.0.scope', 'season_total');
});
it('invalidates only the optional milestone record when imported career support changes', function (): void {
    ($this->appearance)(2026020700, '2027-01-01', 8);
    $id = ($this->build)();
    $generation = DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation;
    DB::table('player_external_identities')->insert(['player_id' => DB::table('players')->where('nhl_id', 101)->value('id'),
        'provider' => 'nhl', 'provider_player_id' => '101', 'last_seen_at' => '2027-01-02 09:00:00',
        'raw_payload' => json_encode(['playerId' => 101, 'careerTotals' => ['regularSeason' => ['gamesPlayed' => 1]],
            'seasonTotals' => [['season' => 20262027, 'gameTypeId' => 2, 'leagueAbbrev' => 'NHL', 'gamesPlayed' => 1]]])]);
    ($this->admit)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->generation)->toBe($generation + 1)
        ->and(DB::table('nhl_pregame_context_runs')->count())->toBe(0);
});
