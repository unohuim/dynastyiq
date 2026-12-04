<?php

declare(strict_types=1);

use App\Jobs\NhlDiscoveryJob;
use App\Jobs\VerifyNhlPregameGameRepairJob;
use App\Models\NhlGameImportRun;
use App\Models\NhlModelRun;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlPregameSourceRepairs;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactAudit;
use App\Services\NhlTierTwoFactHealth;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-04T16:00:00Z'));
    Http::preventStrayRequests();
    Bus::fake();
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    DB::partialMock()->shouldReceive('afterCommit')->andReturnUsing(fn (callable $callback) => $callback());
    $workspace = new class extends NhlSatPregameWorkspace
    {
        /** Scope only this fixture; never scan unrelated models. */
        public function tierOneInventory(?NhlModelRun $pilot = null, ?array $saved = null): ?array
        {
            return ['20262027' => [2026020001]];
        }

        /** This identity is provenance metadata, not a new statistical model. */
        public function pilot(): ?NhlModelRun
        {
            return new NhlModelRun(['id' => 777, 'name' => 'Sep2026']);
        }

        /** Tests use deterministic in-process locks. */
        public function healthCache(): Repository
        {
            return Cache::store('array');
        }
    };
    $this->app->instance(NhlSatPregameWorkspace::class, $workspace);
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020001, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2026-12-01', 'game_dow' => 'Tue', 'game_month' => 'Dec', 'start_time_utc' => '2026-12-01 23:00:00',
        'game_state' => 'FINAL', 'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'BOS', 'away_team_abbrev' => 'TOR',
        'home_team_score' => 0, 'away_team_score' => 0, 'home_team_sog' => 0, 'away_team_sog' => 0,
        'created_at' => now(), 'updated_at' => now()]);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->url = '/admin/nhl-game-imports/facts';
    $this->input = ['season' => '20262027', 'fact_type' => 'on_ice', 'game_id' => 2026020001, 'confirmed' => true];
    $this->submit = fn (array $extra = []) => $this->actingAs($this->admin)->postJson($this->url.'/reimport', array_replace($this->input, $extra));
    $this->read = fn () => $this->actingAs($this->admin)->getJson($this->url.'/game-repairs');
    $this->imported = function (): NhlGameImportRun {
        ($this->submit)()->assertAccepted();
        $run = NhlGameImportRun::latest('id')->firstOrFail();
        $run->update(['status' => 'completed', 'payload' => [...$run->payload,
            'post_process_enrichment_completed_at' => now()->toIso8601String()]]);
        app(NhlPregameSourceRepairs::class)->queueGameRecheck($run->id);
        return $run->fresh();
    };
    $this->sourcePass = true;
    $one = $this->mock(NhlTierOneHealth::class);
    $one->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null): array => [
        'game_id' => (int) $game->nhl_game_id, 'sources' => [$onlySource => ['coverage' => 'complete',
            'quality' => $this->sourcePass ? 'pass' : 'unchecked', 'issues' => [], 'unchecked' => [], 'checked_at' => now()->toIso8601String()]]]);
    $one->shouldReceive('publishSources')->byDefault()->andReturnNull();
    $two = $this->mock(NhlTierTwoFactHealth::class);
    $two->shouldReceive('publish')->byDefault()->andReturnNull();
    $this->factPass = true;
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturnUsing(fn ($id, $type): array => [
        'game_id' => $id, 'coverage' => 'complete', 'quality' => $this->factPass ? 'pass' : 'fail',
        'issues' => $this->factPass ? [] : ['Event 388 has unmatched exposure.'], 'unchecked' => [], 'checked_at' => now()->toIso8601String()]);
});

it('requires authentication to read game repairs', function (): void {
    $this->getJson($this->url.'/game-repairs')->assertUnauthorized();
});

it('requires authentication to reimport a game', function (): void {
    $this->postJson($this->url.'/reimport', $this->input)->assertUnauthorized();
});

it('denies ordinary users access to the repair list', function (): void {
    $this->actingAs(User::factory()->create())->getJson($this->url.'/game-repairs')->assertForbidden();
});

it('denies ordinary users reimport admission', function (): void {
    $this->actingAs(User::factory()->create())->postJson($this->url.'/reimport', $this->input)->assertForbidden();
    Bus::assertNotDispatched(NhlDiscoveryJob::class);
});

it('requires explicit confirmation', function (): void {
    ($this->submit)(['confirmed' => false])->assertUnprocessable();
});

it('rejects a game outside shared inventory', function (): void {
    ($this->submit)(['game_id' => 2026020999])->assertUnprocessable();
});

it('rejects an unavailable inventory season', function (): void {
    ($this->submit)(['season' => '20252026'])->assertConflict();
});

it('rejects unfinished games', function (): void {
    DB::table('nhl_games')->update(['game_state' => 'LIVE']);
    ($this->submit)()->assertConflict();
});

it('rejects unknown dataset names', function (): void {
    ($this->submit)(['fact_type' => 'predictions'])->assertUnprocessable();
});

it('rejects event identities from another game', function (): void {
    ($this->submit)(['event_id' => 388])->assertUnprocessable();
});

it('rejects unknown player identities', function (): void {
    ($this->submit)(['player_id' => 999999])->assertUnprocessable();
});

it('retains canonical player and same-game event identities in a requested repair', function (): void {
    \App\Models\Player::create(['nhl_id' => 101, 'first_name' => 'Viktor', 'last_name' => 'Arvidsson', 'pos_type' => 'F']);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '388',
        'type_desc_key' => 'shot-on-goal', 'shooting_player_id' => 101, 'event_owner_team_id' => 2,
        'period' => 3, 'seconds_in_game' => 3542, 'created_at' => now(), 'updated_at' => now()]);
    ($this->submit)(['player_id' => 101, 'event_id' => 388])->assertAccepted();
    $run = NhlGameImportRun::latest('id')->firstOrFail();
    expect(data_get($run->payload, 'game_repair.requests.0.player_id'))->toBe(101);
    ($this->read)()->assertJsonPath('games.0.requests.0.player_name', 'Viktor Arvidsson')
        ->assertJsonPath('games.0.requests.0.event_id', 388);
});

it('persists explicit full import scope and exposes it through the shared list', function (): void {
    ($this->submit)(['reason' => 'Shot strength lacks matching exposure.'])->assertAccepted();
    $run = NhlGameImportRun::latest('id')->firstOrFail();
    expect($run->payload['auto_process'])->toBeTrue()->and($run->payload['pregame_repair_game_id'])->toBe(2026020001);
    expect(data_get($run->payload, 'game_repair.requests.0.reason'))->toBe('Shot strength lacks matching exposure.');
    ($this->read)()->assertOk()->assertJsonPath('games.0.import_run_id', $run->id)->assertJsonPath('games.0.status', 'queued');
    Bus::assertDispatched(NhlDiscoveryJob::class, fn ($job) => $job->runId === $run->id && $job->queue === 'games-processing');
});

it('coalesces multiple blocker requests into the same active import', function (): void {
    ($this->submit)()->assertAccepted();
    ($this->submit)(['fact_type' => 'shot_facts'])->assertAccepted();
    expect(NhlGameImportRun::count())->toBe(1);
    ($this->read)()->assertJsonCount(2, 'games.0.requests');
    Bus::assertDispatchedTimes(NhlDiscoveryJob::class, 1);
});

it('does not dispatch work during repair list reads', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('games', []);
    Bus::assertNothingDispatched();
});

it('preserves newly attached findings when an older import worker saves its payload', function (): void {
    ($this->submit)()->assertAccepted();
    $snapshot = NhlGameImportRun::latest('id')->firstOrFail();
    ($this->submit)(['fact_type' => 'shot_facts'])->assertAccepted();
    app(\App\Services\NhlGameImportRunControl::class)->saveWorkerRun($snapshot, ['payload' => $snapshot->payload]);
    ($this->read)()->assertJsonCount(2, 'games.0.requests');
});

it('clears verification results for an explicitly fresh import generation', function (): void {
    $payload = app(\App\Services\NhlGameImportRunControl::class)->freshPayload(['game_repair' => [
        'status' => 'passed', 'cursor' => 10, 'checks' => [['passed' => true]],
        'requests' => [['fact_type' => 'on_ice']], 'checked_at' => now()->toIso8601String()]]);
    expect($payload['game_repair'])->toBe(['status' => 'waiting_import', 'cursor' => 0, 'checks' => [],
        'requests' => [['fact_type' => 'on_ice']]]);
});

it('does not treat discovery completion as a verified full import', function (): void {
    ($this->submit)()->assertAccepted();
    NhlGameImportRun::latest('id')->first()->update(['status' => 'completed']);
    ($this->read)()->assertJsonPath('games.0.status', 'attention')->assertJsonPath('games.0.imported', false);
});

it('keeps a discovered game queued until its automatic full processing starts', function (): void {
    ($this->submit)()->assertAccepted();
    $run = NhlGameImportRun::latest('id')->firstOrFail();
    $run->update(['status' => 'completed']);
    DB::table('nhl_import_progress')->insert(['run_id' => $run->id, 'game_id' => '2026020001',
        'season_id' => '20262027', 'game_date' => '2026-12-01', 'game_type' => 2, 'import_type' => 'pbp',
        'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
    ($this->submit)(['fact_type' => 'shot_facts'])->assertAccepted()->assertJsonPath('import_run_id', $run->id);
    expect(NhlGameImportRun::count())->toBe(1);
    ($this->read)()->assertJsonPath('games.0.status', 'queued')->assertJsonPath('games.0.error', null);
});

it('queues explicit verification only after enrichment completion', function (): void {
    $run = ($this->imported)();
    ($this->read)()->assertJsonPath('games.0.status', 'queued')->assertJsonPath('games.0.imported', true);
    Bus::assertDispatched(VerifyNhlPregameGameRepairJob::class, fn ($job) => $job->runId === $run->id && $job->cursor === 0 && $job->queue === 'games-processing');
});

it('coalesces repeated enrichment notifications', function (): void {
    $run = ($this->imported)();
    app(NhlPregameSourceRepairs::class)->queueGameRecheck($run->id);
    Bus::assertDispatchedTimes(VerifyNhlPregameGameRepairJob::class, 1);
});

it('coalesces additional blockers while verification is queued', function (): void {
    $run = ($this->imported)();
    ($this->submit)(['fact_type' => 'shot_facts'])->assertAccepted()->assertJsonPath('import_run_id', $run->id);
    expect(NhlGameImportRun::count())->toBe(1);
    ($this->read)()->assertJsonCount(2, 'games.0.requests');
});

it('continues source and fact verification without enabling monitors', function (): void {
    $run = ($this->imported)();
    for ($cursor = 0; $cursor < 10; $cursor++) {
        app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, $cursor);
    }
    expect(data_get($run->fresh()->payload, 'game_repair.status'))->toBe('passed');
    ($this->read)()->assertJsonPath('games.0.status', 'passed')->assertJsonCount(10, 'games.0.checks');
});

it('publishes each verified dataset through the existing health services', function (): void {
    app(NhlTierOneHealth::class)->shouldReceive('publishSources')->times(6)
        ->with('20262027', 2, \Mockery::on(fn ($rows): bool => array_keys($rows) === [2026020001]))->andReturnNull();
    app(NhlTierTwoFactHealth::class)->shouldReceive('publish')->times(4)
        ->with('20262027', 2, \Mockery::on(fn ($type): bool => in_array($type, NhlTierTwoFactHealth::TYPES, true)), \Mockery::type('array'))
        ->andReturnNull();
    $run = ($this->imported)();
    for ($cursor = 0; $cursor < 10; $cursor++) {
        app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, $cursor);
    }
    ($this->read)()->assertJsonPath('games.0.status', 'passed');
});

it('retains source failures after otherwise successful fact checks', function (): void {
    $this->sourcePass = false;
    $run = ($this->imported)();
    for ($cursor = 0; $cursor < 10; $cursor++) {
        app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, $cursor);
    }
    ($this->read)()->assertJsonPath('games.0.status', 'attention')->assertJsonPath('games.0.checks.0.passed', false);
});

it('retains exact derived discrepancies when the import succeeds', function (): void {
    $this->factPass = false;
    $run = ($this->imported)();
    for ($cursor = 0; $cursor < 10; $cursor++) {
        app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, $cursor);
    }
    ($this->read)()->assertJsonPath('games.0.status', 'attention')
        ->assertJsonPath('games.0.checks.6.issues.0', 'Event 388 has unmatched exposure.');
});

it('ignores duplicate committed verification deliveries', function (): void {
    $run = ($this->imported)();
    app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, 0);
    app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, 0);
    expect(data_get($run->fresh()->payload, 'game_repair.cursor'))->toBe(1);
    ($this->read)()->assertJsonCount(1, 'games.0.checks');
});

it('records verification exceptions without changing import completion', function (): void {
    $run = ($this->imported)();
    app(NhlPregameSourceRepairs::class)->gameRecheckFailed($run->id, 0, 'Verification needs retry.');
    expect($run->fresh()->status)->toBe('completed');
    ($this->read)()->assertJsonPath('games.0.status', 'failed')->assertJsonPath('games.0.error', 'Verification needs retry.');
});

it('fences a late failure from an earlier check', function (): void {
    $run = ($this->imported)();
    app(NhlPregameSourceRepairs::class)->verifyGameRepair($run->id, 0);
    app(NhlPregameSourceRepairs::class)->gameRecheckFailed($run->id, 0, 'Old delivery failed.');
    ($this->read)()->assertJsonPath('games.0.status', 'checking')->assertJsonPath('games.0.error', null);
});

it('rejects verification and failure callbacks from an older import generation', function (): void {
    $run = ($this->imported)();
    $job = new VerifyNhlPregameGameRepairJob($run->id, 0);
    $run->update(['payload' => [...$run->payload, 'run_control' => ['generation' => 'new-generation']]]);
    $job->handle(app(NhlPregameSourceRepairs::class));
    $job->failed(new \RuntimeException('Old delivery failed.'));
    ($this->read)()->assertJsonPath('games.0.status', 'queued')->assertJsonCount(0, 'games.0.checks');
});

it('recovers a lost verification handoff from scheduled maintenance', function (): void {
    $run = ($this->imported)();
    $this->travel(4)->minutes();
    app(NhlPregameSourceRepairs::class)->dispatchGameRechecks();
    Bus::assertDispatchedTimes(VerifyNhlPregameGameRepairJob::class, 2);
});

it('allows a new repair after failed verification without duplicating the displayed game', function (): void {
    $run = ($this->imported)();
    app(NhlPregameSourceRepairs::class)->gameRecheckFailed($run->id, 0, 'Verification failed.');
    ($this->submit)()->assertAccepted();
    expect(NhlGameImportRun::count())->toBe(2);
    ($this->read)()->assertJsonCount(1, 'games')->assertJsonPath('games.0.status', 'queued');
});
