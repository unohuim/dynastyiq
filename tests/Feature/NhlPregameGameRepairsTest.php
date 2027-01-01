<?php

declare(strict_types=1);

use App\Jobs\NhlDiscoveryJob;
use App\Jobs\VerifyNhlPregameGameRepairJob;
use App\Models\NhlGameImportRun;
use App\Models\NhlModelRun;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlGameVerificationSchedules;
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
    $this->sourceFailures = [];
    $this->sourceRequests = [];
    $this->sourceAdmissionFailures = 0;
    $this->factRequests = [];
    $this->factRepairState = null;
    $one = $this->mock(NhlTierOneHealth::class);
    $one->shouldReceive('cache')->andReturn(Cache::store('array'));
    $one->shouldReceive('key')->andReturnUsing(fn ($season, $type) => 'source-health:'.$season.':'.$type);
    Cache::store('array')->forever('source-health:20262027:2', ['id' => 'assessment']);
    $one->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null): array => [
        'game_id' => (int) $game->nhl_game_id, 'sources' => [$onlySource => ['coverage' => 'complete',
            'quality' => $this->sourcePass && ! in_array($onlySource, $this->sourceFailures, true) ? 'pass' : 'unchecked',
            'issues' => [], 'unchecked' => [], 'checked_at' => now()->toIso8601String()]]]);
    $one->shouldReceive('publishSources')->byDefault()->andReturnNull();
    $one->shouldReceive('repair')->byDefault()->andReturnUsing(function ($season, $type, $assessment, $gameId, $source): array {
        if ($this->sourceAdmissionFailures > 0) {
            $this->sourceAdmissionFailures--;
            abort(409, 'The source finding changed.');
        }
        $this->sourceRequests[] = $source;
        $state = ['id' => 'source-repair', 'status' => 'queued', 'source' => $source];
        Cache::store('array')->forever('nhl-tier-one-repair:'.$gameId, $state);
        return $state;
    });
    $two = $this->mock(NhlTierTwoFactHealth::class);
    $two->shouldReceive('cache')->andReturn(Cache::store('array'));
    $two->shouldReceive('key')->andReturnUsing(fn ($season, $type) => 'fact-health:'.$season.':'.$type);
    $two->shouldReceive('publish')->byDefault()->andReturnNull();
    $two->shouldReceive('admitRepair')->byDefault()->andReturnUsing(function ($season, $type, $fact, $gameId, $checkedAt): array {
        $this->factRequests[] = $fact;
        return $this->factRepairState = ['id' => 'fact-repair', 'status' => 'queued', 'fact_type' => $fact];
    });
    $two->shouldReceive('repairState')->andReturnUsing(fn () => $this->factRepairState);
    $this->factPass = true;
    $this->factFailures = [];
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturnUsing(fn ($id, $type): array => [
        'game_id' => $id, 'coverage' => 'complete', 'quality' => $this->factPass && ! in_array($type, $this->factFailures, true) ? 'pass' : 'fail',
        'repairable' => $this->sourcePass && array_intersect($this->sourceFailures,
            $type === 'shot_facts' ? ['schedule', 'pbp'] : ['schedule', 'pbp', 'boxscore', 'shifts', 'players']) === [],
        'issues' => $this->factPass && ! in_array($type, $this->factFailures, true) ? [] : ['Event 388 has unmatched exposure.'], 'unchecked' => [], 'checked_at' => now()->toIso8601String()]);
    $this->automatic = function (array $extra = []): NhlGameImportRun {
        $this->actingAs($this->admin)->postJson($this->url.'/auto-repair', array_replace($this->input, $extra))->assertAccepted();
        return NhlGameImportRun::latest('id')->firstOrFail();
    };
    $this->checkAutomatic = function (int $runId): void {
        for ($cursor = 0; $cursor < 10; $cursor++) {
            app(NhlPregameSourceRepairs::class)->verifyGameRepair($runId, $cursor);
        }
    };
    $this->publishedChecks = function (): array {
        return array_fill_keys([...NhlTierOneHealth::SOURCES, ...NhlTierTwoFactHealth::TYPES], [
            'coverage' => 'complete', 'quality' => 'pass', 'checked_at' => '2026-12-04T16:05:00.000+00:00',
        ]);
    };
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

it('resolves a stopped automatic repair from later publications without rewriting its history', function (): void {
    $this->sourceFailures = ['arenas'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    $original = $run->fresh()->payload;
    expect($original['game_repair']['status'])->toBe('attention');
    ($this->read)()->assertJsonPath('games.0.status', 'attention');

    $checks = ($this->publishedChecks)();
    Cache::store('array')->forever('source-health:20262027:2', ['rows' => [2026020001 => [
        'sources' => array_intersect_key($checks, array_flip(NhlTierOneHealth::SOURCES)),
    ]]]);
    Cache::store('array')->forever('fact-health:20262027:2', ['rows' => [
        2026020001 => array_intersect_key($checks, array_flip(NhlTierTwoFactHealth::TYPES)),
    ]]);
    Bus::fake();
    $row = ($this->read)()->assertOk()->assertJsonPath('games.0.status', 'passed')
        ->assertJsonPath('games.0.error', null)->assertJsonPath('games.0.checked_at', $checks['arenas']['checked_at'])
        ->assertJsonPath('games.0.requests', $original['game_repair']['requests'])->json('games.0');
    expect(array_column($row['checks'], 'passed'))->toBe(array_fill(0, 10, true))
        ->and($row['checks'][5]['issues'])->toBe([])
        ->and($run->fresh()->payload)->toBe($original);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('requires current evidence for every dataset after a failed full import check', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->imported)();
    ($this->checkAutomatic)($run->id);
    $checks = ($this->publishedChecks)();
    $schedules = app(NhlGameVerificationSchedules::class);
    $schedules->recordPage(2026020001, array_diff_key($checks, ['units' => true]));
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
    $schedules->record(2026020001, 'units', [...$checks['units'], 'quality' => 'fail']);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
    $schedules->record(2026020001, 'units', [...$checks['units'], 'checked_at' => '2026-12-04T16:06:00Z']);
    ($this->read)()->assertJsonPath('games.0.status', 'passed')
        ->assertJsonPath('games.0.checked_at', '2026-12-04T16:06:00Z')
        ->assertJsonPath('games.0.checks.8.issues', []);

    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-04T16:07:00Z'));
    $schedules->invalidate(2026020001, ['units']);
    Cache::store('array')->forever('fact-health:20262027:2', ['rows' => [2026020001 => ['units' => $checks['units']]]]);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
});

it('keeps stale findings open until the failed dataset passes after the repair and latest change', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->imported)();
    ($this->checkAutomatic)($run->id);
    $checks = ($this->publishedChecks)();
    $checks['on_ice']['checked_at'] = '2026-12-04T11:00:00-05:00';
    $schedules = app(NhlGameVerificationSchedules::class);
    $schedules->recordPage(2026020001, $checks);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
    Cache::store('array')->forever('pregame-dependency-change:2026020001', '2026-12-04T16:02:00Z');
    $schedules->record(2026020001, 'on_ice', [...$checks['on_ice'], 'checked_at' => '2026-12-04T16:01:00Z']);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
    $schedules->record(2026020001, 'on_ice', [...$checks['on_ice'], 'checked_at' => '2026-12-04T16:03:00Z']);
    ($this->read)()->assertJsonPath('games.0.status', 'passed');
});

it('accepts a later pass for the only failed check while verified siblings stay retired', function (): void {
    $this->factFailures = ['units'];
    $run = ($this->imported)();
    ($this->checkAutomatic)($run->id);
    $checks = array_map(fn ($finding) => [...$finding, 'checked_at' => now()->toIso8601String()], ($this->publishedChecks)());
    $checks['units']['checked_at'] = now()->addMinute()->toIso8601String();
    app(NhlGameVerificationSchedules::class)->recordPage(2026020001, $checks);
    ($this->read)()->assertJsonPath('games.0.status', 'passed')
        ->assertJsonPath('games.0.checks.0.checked_at', $checks['schedule']['checked_at'])
        ->assertJsonPath('games.0.checks.9.checked_at', $checks['units']['checked_at']);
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

it('requires authentication for automatic repair', function (): void {
    $this->postJson($this->url.'/auto-repair', $this->input)->assertUnauthorized();
});

it('denies ordinary members automatic repair', function (): void {
    $this->actingAs(User::factory()->create())->postJson($this->url.'/auto-repair', $this->input)->assertForbidden();
    Bus::assertNotDispatched(VerifyNhlPregameGameRepairJob::class);
});

it('requires confirmation for automatic repair', function (): void {
    $this->actingAs($this->admin)->postJson($this->url.'/auto-repair', [...$this->input, 'confirmed' => false])->assertUnprocessable();
});

it('rejects automatic repair outside the shared game inventory', function (): void {
    $this->actingAs($this->admin)->postJson($this->url.'/auto-repair', [...$this->input, 'game_id' => 2026020999])->assertUnprocessable();
});

it('rejects automatic repair for unavailable seasons', function (): void {
    $this->actingAs($this->admin)->postJson($this->url.'/auto-repair', [...$this->input, 'season' => '20252026'])->assertConflict();
});

it('rejects automatic repair for games that are no longer completed', function (): void {
    DB::table('nhl_games')->update(['game_state' => 'LIVE']);
    $this->actingAs($this->admin)->postJson($this->url.'/auto-repair', $this->input)->assertConflict();
});

it('persists automatic assessment before choosing any import or rebuild', function (): void {
    $run = ($this->automatic)();
    expect(data_get($run->payload, 'game_repair.phase'))->toBe('assessment');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe([]);
    Bus::assertNotDispatched(NhlDiscoveryJob::class);
    Bus::assertDispatched(VerifyNhlPregameGameRepairJob::class);
    ($this->read)()->assertJsonPath('games.0.automatic', true)->assertJsonPath('games.0.status', 'queued');
});

it('coalesces repeated automatic repair requests for the same game', function (): void {
    ($this->automatic)();
    ($this->automatic)(['fact_type' => 'shot_facts']);
    expect(NhlGameImportRun::count())->toBe(1);
    ($this->read)()->assertJsonCount(2, 'games.0.requests');
    Bus::assertDispatchedTimes(VerifyNhlPregameGameRepairJob::class, 1);
});

it('selects a source refresh before a failing fact rebuild', function (): void {
    $this->sourceFailures = ['pbp'];
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    expect(app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial'))->toBeTrue();
    expect($this->sourceRequests)->toBe(['pbp'])->and($this->factRequests)->toBe([]);
    ($this->read)()->assertJsonPath('games.0.phase', 'source_repair')->assertJsonPath('games.0.actions.0.dataset', 'pbp');
});

it('selects only a fact rebuild when its sources pass', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe(['on_ice']);
    ($this->read)()->assertJsonPath('games.0.phase', 'fact_repair')->assertJsonPath('games.0.actions.0.tier', 2);
    Bus::assertNotDispatched(NhlDiscoveryJob::class);
});

it('waits for source repair completion without repeating admission', function (): void {
    $this->sourceFailures = ['pbp'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($repairs->advanceAutomaticRepair($run->id, 'initial'))->toBeTrue();
    expect($this->sourceRequests)->toBe(['pbp']);
    ($this->read)()->assertJsonPath('games.0.status', 'waiting');
});

it('rechecks corrected sources before selecting dependent fact repair', function (): void {
    $this->sourceFailures = ['pbp'];
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    Cache::store('array')->forever('nhl-tier-one-repair:2026020001', ['id' => 'source-repair', 'status' => 'completed']);
    $this->sourceFailures = [];
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($this->factRequests)->toBe([]);
    ($this->checkAutomatic)($run->id);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($this->factRequests)->toBe(['on_ice']);
    ($this->read)()->assertJsonCount(2, 'games.0.actions');
});

it('stops unchanged source failures after one selected attempt', function (): void {
    $this->sourceFailures = ['pbp'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    Cache::store('array')->forever('nhl-tier-one-repair:2026020001', ['id' => 'source-repair', 'status' => 'completed']);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    ($this->checkAutomatic)($run->id);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($this->sourceRequests)->toBe(['pbp']);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
});

it('does not reimport games to fix unsupported reference-data findings', function (): void {
    $this->sourceFailures = ['arenas'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe([]);
    ($this->read)()->assertJsonPath('games.0.status', 'attention')->assertJsonPath('games.0.checks.5.dataset', 'arenas');
});

it('repairs independent facts while an unrelated arena reference still needs attention', function (): void {
    $this->sourceFailures = ['arenas'];
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe(['on_ice']);
    ($this->read)()->assertJsonPath('games.0.phase', 'fact_repair');
});

it('finishes a healthy game after checking without rebuilding it', function (): void {
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    expect($run->fresh()->status)->toBe('completed');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe([]);
    ($this->read)()->assertJsonPath('games.0.status', 'passed')->assertJsonPath('games.0.imported', false);
});

it('requires new passing checks after a fact repair completes', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    $this->factRepairState['status'] = 'completed';
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    ($this->read)()->assertJsonPath('games.0.status', 'queued')->assertJsonCount(0, 'games.0.checks');
    ($this->checkAutomatic)($run->id);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($this->factRequests)->toBe(['on_ice']);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
});

it('fences old verification deliveries when a new check cycle starts', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    $old = new VerifyNhlPregameGameRepairJob($run->id, 0);
    $oldCoordinator = new \App\Jobs\AdvanceNhlAutomaticGameRepairJob($run->id);
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    $this->factRepairState['status'] = 'completed';
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    $old->handle($repairs);
    $old->failed(new \RuntimeException('Old check failed.'));
    $oldCoordinator->failed(new \RuntimeException('Old coordinator failed.'));
    ($this->read)()->assertJsonPath('games.0.status', 'queued')->assertJsonCount(0, 'games.0.checks');
});

it('retains actionable findings when a selected repair job fails', function (): void {
    $this->sourceFailures = ['shifts'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    Cache::store('array')->forever('nhl-tier-one-repair:2026020001', ['id' => 'source-repair', 'status' => 'failed', 'error' => 'Provider unavailable.']);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    app(NhlGameVerificationSchedules::class)->recordPage(2026020001, ($this->publishedChecks)());
    ($this->read)()->assertJsonPath('games.0.status', 'attention')->assertJsonPath('games.0.error', 'Provider unavailable.');
});

it('marks a repaired fact passed only after its new verification cycle passes', function (): void {
    $this->factFailures = ['on_ice'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    $this->factRepairState['status'] = 'completed';
    $this->factFailures = [];
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    ($this->read)()->assertJsonPath('games.0.status', 'queued');
    ($this->checkAutomatic)($run->id);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect(data_get($run->fresh()->payload, 'game_repair.check_cycle'))->toBe(1);
    ($this->read)()->assertJsonPath('games.0.status', 'passed')->assertJsonCount(1, 'games.0.actions');
});

it('recovers interrupted automatic assessment admission without importing on page reads', function (): void {
    $run = ($this->automatic)();
    $this->travel(4)->minutes();
    app(NhlPregameSourceRepairs::class)->dispatchGameRechecks();
    Bus::assertDispatchedTimes(VerifyNhlPregameGameRepairJob::class, 2);
    ($this->read)()->assertJsonPath('games.0.status', 'queued');
    expect($this->sourceRequests)->toBe([])->and($this->factRequests)->toBe([]);
});

it('reassesses a changed admission finding before choosing its repair again', function (): void {
    $this->sourceFailures = ['pbp'];
    $this->sourceAdmissionFailures = 1;
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect(data_get($run->fresh()->payload, 'game_repair.admission_rechecks'))->toBe(1);
    ($this->read)()->assertJsonPath('games.0.phase', 'assessment')->assertJsonPath('games.0.status', 'queued');
    ($this->checkAutomatic)($run->id);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    expect($this->sourceRequests)->toBe(['pbp']);
});

it('bounds repeated admission conflicts instead of restarting checks indefinitely', function (): void {
    $this->sourceFailures = ['pbp'];
    $this->sourceAdmissionFailures = 3;
    $run = ($this->automatic)();
    for ($round = 0; $round < 3; $round++) {
        ($this->checkAutomatic)($run->id);
        app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($run->id, 'initial');
    }
    expect(data_get($run->fresh()->payload, 'game_repair.admission_rechecks'))->toBe(2);
    expect($this->sourceRequests)->toBe([]);
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
});

it('reports a native worker that stopped reporting beyond its execution window', function (): void {
    $this->sourceFailures = ['pbp'];
    $run = ($this->automatic)();
    ($this->checkAutomatic)($run->id);
    $repairs = app(NhlPregameSourceRepairs::class);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    Cache::store('array')->forever('nhl-tier-one-repair:2026020001', ['id' => 'source-repair', 'status' => 'running',
        'updated_at' => now()->subMinutes(16)->toIso8601String()]);
    $repairs->advanceAutomaticRepair($run->id, 'initial');
    ($this->read)()->assertJsonPath('games.0.status', 'attention');
    expect($this->sourceRequests)->toBe(['pbp']);
});


it('returns source verification and pregame completion as independent repair states', function (): void {
    $repair = ($this->automatic)();
    ($this->checkAutomatic)($repair->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($repair->id, 'initial');
    $model = NhlModelRun::forceCreate(['id' => 777, 'run_key' => 'repair-context-pilot', 'name' => 'Sep2026',
        'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete']);
    $context = \App\Models\NhlPregameContextRun::create(['model_run_id' => $model->id, 'action' => 'backfill', 'status' => 'running']);
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $context->id, 'nhl_game_id' => 2026020001,
        'game_date' => '2026-12-01', 'sequence' => 1, 'state' => 'blocked', 'readiness' => json_encode(['source_recovery' => [
            'pending' => true, 'token' => 'private-token', 'league' => ['progress' => [
                'stage' => 'finalizing', 'entity' => 'team', 'completed' => 96, 'total' => 214, 'updated_at' => now()->toIso8601String(),
            ]],
        ]])]);
    ($this->read)()->assertOk()->assertJsonPath('games.0.status', 'passed')
        ->assertJsonPath('games.0.pregame.run_id', $context->id)->assertJsonPath('games.0.pregame.state', 'blocked')->assertJsonPath('games.0.pregame.recovering', true)
        ->assertJsonPath('games.0.pregame.progress.completed', 96)->assertJsonPath('games.0.pregame.progress.total', 214);
    expect(json_encode(($this->read)()->json('games.0.pregame')))->not->toContain('private-token');
    DB::table('nhl_pregame_context_run_games')->where('run_id', $context->id)->update([
        'state' => 'complete', 'snapshot_completed_at' => now(), 'comparisons_completed_at' => now()]);
    ($this->read)()->assertJsonPath('games.0.pregame.state', 'complete');
});

it('does not call old context complete after a newer source correction', function (): void {
    $repair = ($this->automatic)();
    ($this->checkAutomatic)($repair->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($repair->id, 'initial');
    NhlModelRun::forceCreate(['id' => 777, 'run_key' => 'repair-context-old', 'name' => 'Sep2026',
        'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete']);
    $context = \App\Models\NhlPregameContextRun::create(['model_run_id' => 777, 'action' => 'backfill', 'status' => 'running']);
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $context->id, 'nhl_game_id' => 2026020001,
        'game_date' => '2026-12-01', 'sequence' => 1, 'state' => 'complete', 'snapshot_completed_at' => now()->subMinute(),
        'comparisons_completed_at' => now()->subMinute(), 'readiness' => '{}']);
    Cache::store('array')->forever('pregame-dependency-change:2026020001', now()->toIso8601String());
    ($this->read)()->assertJsonPath('games.0.status', 'passed')->assertJsonPath('games.0.pregame.state', 'awaiting_assessment');
    DB::table('nhl_pregame_context_run_games')->where('run_id', $context->id)->update(['comparisons_completed_at' => now()->addSecond()]);
    ($this->read)()->assertJsonPath('games.0.pregame.state', 'complete');
});

it('retains a source-only repair with no associated context as explicitly absent pregame metadata', function (): void {
    $repair = ($this->automatic)();
    ($this->checkAutomatic)($repair->id);
    app(NhlPregameSourceRepairs::class)->advanceAutomaticRepair($repair->id, 'initial');
    ($this->read)()->assertJsonPath('games.0.status', 'passed')->assertJsonPath('games.0.pregame', null);
});
