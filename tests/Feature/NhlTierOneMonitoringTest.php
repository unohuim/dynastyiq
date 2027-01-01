<?php

declare(strict_types=1);

use App\Jobs\MonitorNhlTierOneSourceJob;
use App\Jobs\RepairNhlTierOneSourceJob;
use App\Models\NhlTierOneSourceMonitor;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierOneMonitoring;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-02T12:00:00Z'));
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    Http::preventStrayRequests();
    Bus::fake();
    $sequence = 0;
    Str::createUuidsUsing(function () use (&$sequence) {
        return \Ramsey\Uuid\Uuid::fromString(sprintf('11111111-1111-4111-8111-%012d', ++$sequence));
    });
    // Execute commit callbacks explicitly and deterministically, never background workers.
    DB::swap(Mockery::mock(DB::getFacadeRoot())->makePartial());
    DB::shouldReceive('afterCommit')->andReturnUsing(fn (callable $callback) => $callback());
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->health = new class extends NhlTierOneHealth
    {
        public ?Closure $onCheck = null;

        /** Isolate prepared evidence and locks to this test's array store. */
        public function cache(): Repository
        {
            return Cache::store('array');
        }

        /** Observe source execution without replacing the actual validation rules. */
        public function assessGame(object $game, ?string $ignoreRepairId = null, ?string $onlySource = null): array
        {
            if ($this->onCheck !== null) {
                ($this->onCheck)($game, $onlySource);
            }

            return parent::assessGame($game, $ignoreRepairId, $onlySource);
        }
    };
    $this->app->instance(NhlTierOneHealth::class, $this->health);
    $this->monitoring = app(NhlTierOneMonitoring::class);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->url = '/admin/nhl-game-imports/sources';
    $this->scope = ['season' => '20262027', 'game_type' => 2, 'source' => 'pbp', 'enabled' => true];
    $this->game = function (int $id = 2026020001, string $state = 'OFF', string $season = '20262027'): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => $season, 'game_type' => 2,
            'game_date' => '2026-12-01', 'start_time_utc' => '2026-12-02 00:00:00',
            'game_dow' => 'Tuesday', 'game_month' => 'December', 'game_state' => $state,
            'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'BOS', 'away_team_abbrev' => 'TOR',
            'home_team_score' => 0, 'away_team_score' => 0, 'home_team_sog' => 0, 'away_team_sog' => 0,
            'created_at' => now(), 'updated_at' => now()]);
    };
    $this->play = function (string $source = 'pbp', array $seasons = ['20262027']): NhlTierOneSourceMonitor {
        $this->monitoring->setEnabled($source, $seasons, 2, true);

        return NhlTierOneSourceMonitor::where('source', $source)->whereNotNull('lease_token')->firstOrFail();
    };
    $this->check = fn (NhlTierOneSourceMonitor $row): bool => $this->monitoring->work((int) $row->id, $row->lease_token);
    $this->read = fn () => $this->actingAs($this->admin)->getJson($this->url.'?season=20262027&game_type=2&filter=all');
});

afterEach(function (): void {
    Http::assertNothingSent();
    Str::createUuidsNormally();
    $this->travelBack();
});

it('reads paused defaults without creating settings or jobs', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('monitors.pbp.enabled', false)->assertJsonPath('monitors.pbp.workers', 0);
    $this->assertDatabaseCount('nhl_tier_one_source_monitors', 0);
    Bus::assertNothingDispatched();
});

it('retains the current delivery and claim when the source execution lock is busy', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    $token = $row->lease_token;
    $lock = $this->health->cache()->lock('nhl-tier-one-monitor:work:schedule', 120);
    expect($lock->get())->toBeTrue();
    try {
        expect($this->monitoring->work((int) $row->id, $token))->toBeTrue()
            ->and($row->fresh()->lease_token)->toBe($token)
            ->and($row->fresh()->last_checked_at)->toBeNull();
    } finally {
        $lock->release();
    }
    $this->monitoring->work((int) $row->id, $token);
    expect($row->fresh()->last_checked_at)->not->toBeNull();
    ($this->read)()->assertOk()->assertJsonPath('monitors.schedule.enabled', true);
});

it('releases the queued source checker for retry after execution lock contention', function (): void {
    $row = ($this->play)('pbp');
    $lock = $this->health->cache()->lock('nhl-tier-one-monitor:work:pbp', 120);
    expect($lock->get())->toBeTrue();
    $queueJob = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('release')->once()->with(1);
    $job = new MonitorNhlTierOneSourceJob((int) $row->id, $row->lease_token);
    $job->setJob($queueJob);
    try {
        $job->handle($this->monitoring);
    } finally {
        $lock->release();
    }
    expect($row->fresh()->status)->toBe('queued')->and($row->fresh()->last_checked_at)->toBeNull();
});

it('lets a super admin persist Play and read its queued source state through HTTP', function (): void {
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', $this->scope)->assertOk();
    $this->assertDatabaseHas('nhl_tier_one_source_monitors', ['source' => 'pbp', 'is_enabled' => true, 'status' => 'queued']);
    ($this->read)()->assertJsonPath('monitors.pbp.enabled', true)->assertJsonPath('monitors.pbp.status', 'queued');
    Bus::assertDispatched(MonitorNhlTierOneSourceJob::class);
});

it('blocks guest control requests', function (): void {
    $this->putJson($this->url.'/monitor', $this->scope)->assertUnauthorized();
    $this->assertDatabaseCount('nhl_tier_one_source_monitors', 0);
});

it('blocks authenticated users without super admin permission', function (): void {
    $this->actingAs(User::factory()->create())->putJson($this->url.'/monitor', $this->scope)->assertForbidden();
});

it('blocks guest health reads', function (): void {
    $this->getJson($this->url.'?season=20262027&game_type=2')->assertUnauthorized();
});

it('blocks health reads by users without super admin permission', function (): void {
    $this->actingAs(User::factory()->create())->getJson($this->url.'?season=20262027&game_type=2')->assertForbidden();
});

it('rejects source names outside the Tier 1 allowlist', function (): void {
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'source' => 'shots'])->assertUnprocessable();
});

it('rejects nonconsecutive seasons', function (): void {
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'season' => '20262028'])->assertUnprocessable();
});

it('requires an explicit enabled boolean', function (): void {
    $body = $this->scope;
    unset($body['enabled']);
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', $body)->assertUnprocessable();
});

it('rejects unsupported game types', function (): void {
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'game_type' => 99])->assertUnprocessable();
});

it('does not allow a standalone request to broaden itself to all seasons', function (): void {
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'all_seasons' => true])->assertUnprocessable();
});

it('retains current workspace scope validation before allowing controls', function (): void {
    $this->mock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(null);
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'workspace' => true])->assertConflict();
    $this->assertDatabaseCount('nhl_tier_one_source_monitors', 0);
});

it('enables only the requested source and season', function (): void {
    ($this->play)('pbp');
    $this->assertDatabaseCount('nhl_tier_one_source_monitors', 1);
    $this->assertDatabaseMissing('nhl_tier_one_source_monitors', ['source' => 'boxscore']);
});

it('admits at most one job per source across seasons', function (): void {
    ($this->play)('pbp', ['20252026', '20262027']);
    $this->monitoring->dispatchDue();
    expect(NhlTierOneSourceMonitor::whereNotNull('lease_token')->count())->toBe(1);
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
});

it('allows different sources to check concurrently', function (): void {
    foreach (NhlTierOneHealth::SOURCES as $source) {
        ($this->play)($source);
    }
    expect(NhlTierOneSourceMonitor::whereNotNull('lease_token')->count())->toBe(6);
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 6);
});

it('does not duplicate jobs after repeated Play or scheduler ticks', function (): void {
    ($this->play)();
    ($this->play)();
    $this->monitoring->dispatchDue();
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
});

it('pauses a queued source before its delivery can check any games', function (): void {
    ($this->game)();
    $row = ($this->play)();
    $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
    expect(($this->check)($row))->toBeFalse()->and($row->fresh()->status)->toBe('paused');
    expect($this->health->cache()->get($this->health->key('20262027', 2)))->toBeNull();
});

it('finishes the claimed batch when Pause arrives during execution', function (): void {
    foreach (range(1, 11) as $offset) {
        ($this->game)(2026020000 + $offset);
    }
    $row = ($this->play)();
    $checks = 0;
    $this->health->onCheck = function () use (&$checks): void {
        if (++$checks === 1) {
            $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
        }
    };
    expect(($this->check)($row))->toBeFalse()->and($checks)->toBe(10)
        ->and($row->fresh()->status)->toBe('paused')->and($row->fresh()->processed)->toBe(10);
});

it('resumes from saved progress instead of checking the first page again', function (): void {
    foreach (range(1, 11) as $offset) {
        ($this->game)(2026020000 + $offset);
    }
    $row = ($this->play)();
    expect(($this->check)($row))->toBeTrue();
    $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
    $row = ($this->play)();
    $checked = [];
    $this->health->onCheck = function ($game) use (&$checked): void { $checked[] = (int) $game->nhl_game_id; };
    expect(($this->check)($row))->toBeFalse()->and($checked)->toBe([2026020011]);
});

it('publishes per-source progress without claiming the other five sources were checked', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    ($this->read)()->assertJsonPath('summary.sources.schedule.assessed', 1)
        ->assertJsonPath('summary.sources.pbp.assessed', 0)->assertJsonPath('summary.sources.pbp.coverage_pct', null);
});

it('uses the full game population for a partially completed source scan', function (): void {
    foreach (range(1, 11) as $offset) {
        ($this->game)(2026020000 + $offset);
    }
    $row = ($this->play)('schedule');
    ($this->check)($row);
    ($this->read)()->assertJsonPath('summary.total', 11)->assertJsonPath('summary.sources.schedule.complete', 10)
        ->assertJsonPath('summary.sources.schedule.coverage_pct', 90.9);
});

it('reports monitoring with no executing worker after catching up', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    $summary = $this->monitoring->summary(['20262027'])['schedule'];
    expect($summary['status'])->toBe('monitoring')->and($summary['workers'])->toBe(0)->and($summary['enabled'])->toBeTrue();
});

describe('continuous source recovery', function (): void {
    it('retries only a missing result when its cooldown expires', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        expect($row->fresh()->status)->toBe('monitoring');
        $this->travel(14)->minutes();
        $this->monitoring->dispatchDue();
        Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
        $this->travel(2)->minutes();
        $this->monitoring->dispatchDue();
        Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 2);
    });

    it('continues later scan pages promptly even after an earlier full scan', function (): void {
        foreach (range(1, 11) as $offset) {
            ($this->game)(2026020000 + $offset);
        }
        $row = ($this->play)('schedule');
        $row->update(['last_full_checked_at' => now()->subDay()]);
        expect(($this->check)($row))->toBeTrue()->and($row->fresh()->processed)->toBe(10);
    });

    it('admits a canonical repair after publishing missing source evidence', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        Bus::assertDispatched(RepairNhlTierOneSourceJob::class, fn ($job): bool => $job->source === 'pbp'
            && $job->gameId === 2026020001 && $job->queue === 'games-processing' && $job->monitorId === $row->id);
        $state = $this->health->cache()->get('nhl-tier-one-repair:2026020001');
        expect($state['monitor_id'])->toBe($row->id)->and($state['status'])->toBe('queued');
        ($this->read)()->assertJsonPath('monitors.pbp.automatic_repair.game_id', 2026020001)
            ->assertJsonPath('monitors.pbp.automatic_repair.status', 'queued');
    });

    it('keeps healthy sources waiting without automatically repairing them', function (): void {
        ($this->game)();
        $row = ($this->play)('schedule');
        ($this->check)($row);
        expect($row->fresh()->status)->toBe('monitoring');
        Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
        Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
    });

    it('does not automatically import canonical player or arena references', function (): void {
        ($this->game)();
        foreach (['players', 'arenas'] as $source) {
            $row = ($this->play)($source);
            ($this->check)($row);
            expect($row->fresh()->status)->toBe('monitoring');
        }
        Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
    });

    it('coalesces repeated automatic repair admissions for the same source', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        $this->health->queueAutomaticRepair((int) $row->id, [2026020001]);
        $this->health->queueAutomaticRepair((int) $row->id, [2026020001]);
        Bus::assertDispatchedTimes(RepairNhlTierOneSourceJob::class, 1);
    });

    it('limits automatic repairs to one active game per source', function (): void {
        ($this->game)(2026020001);
        ($this->game)(2026020002);
        $row = ($this->play)();
        ($this->check)($row);
        $this->health->queueAutomaticRepair((int) $row->id, [2026020002]);
        Bus::assertDispatchedTimes(RepairNhlTierOneSourceJob::class, 1);
    });

    it('respects the cooldown before repairing the same failed game again', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        $state = $this->health->cache()->get('nhl-tier-one-repair:2026020001');
        $this->health->repairFailed(2026020001, $state['id']);
        $this->health->queueAutomaticRepair((int) $row->id, [2026020001]);
        Bus::assertDispatchedTimes(RepairNhlTierOneSourceJob::class, 1);
        $this->travel(16)->minutes();
        $this->health->queueAutomaticRepair((int) $row->id, [2026020001]);
        Bus::assertDispatchedTimes(RepairNhlTierOneSourceJob::class, 2);
    });

    it('skips automatic admission when an existing import owns the game', function (): void {
        ($this->game)();
        DB::table('nhl_import_progress')->insert(['game_id' => '2026020001', 'import_type' => 'pbp',
            'season_id' => '20262027', 'game_date' => '2026-12-01', 'game_type' => 2,
            'status' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        $row = ($this->play)();
        ($this->check)($row);
        Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
    });

    it('cancels queued automatic repair before importing when monitoring is paused', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        $state = $this->health->cache()->get('nhl-tier-one-repair:2026020001');
        $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
        $this->mock(\App\Services\ImportNHLPlayByPlay::class)->shouldNotReceive('import');
        $this->health->performRepair('20262027', 2, 2026020001, 'pbp', $state['id']);
        expect($this->health->cache()->get('nhl-tier-one-repair:2026020001')['status'])->toBe('cancelled');
        Http::assertNothingSent();
    });

    it('does not queue repair when Pause arrives during a checking page', function (): void {
        ($this->game)();
        $row = ($this->play)();
        $this->health->onCheck = function (): void { $this->monitoring->setEnabled('pbp', ['20262027'], 2, false); };
        ($this->check)($row);
        Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
        expect($row->fresh()->status)->toBe('paused');
    });

    it('rotates unfinished work across seasons instead of monopolizing the first season', function (): void {
        ($this->game)(2025020001, 'OFF', '20252026');
        ($this->game)(2026020001);
        $row = ($this->play)('pbp', ['20252026', '20262027']);
        ($this->check)($row);
        $next = NhlTierOneSourceMonitor::where('source', 'pbp')->whereNotNull('lease_token')->firstOrFail();
        expect($next->season_id)->toBe('20262027');
    });

    it('serializes automatic repairs by source as well as by game', function (): void {
        $automatic = new RepairNhlTierOneSourceJob('20262027', 2, 2026020001, 'pbp', 'repair-id', 1);
        $manual = new RepairNhlTierOneSourceJob('20262027', 2, 2026020001, 'pbp', 'repair-id');
        expect($automatic->middleware())->toHaveCount(2)->and($manual->middleware())->toHaveCount(1);
    });

    it('does not expose internal automatic repair monitor identity in HTTP', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        $response = ($this->read)()->assertOk();
        expect($response->json('monitors.pbp.automatic_repair'))->not->toHaveKey('monitor_id');
        expect($response->json('games.0.repair'))->not->toHaveKey('monitor_id');
    });

    it('does not show another seasons automatic repair outside its requested scope', function (): void {
        ($this->game)();
        $row = ($this->play)();
        ($this->check)($row);
        expect($this->monitoring->summary(['20252026'])['pbp']['automatic_repair'])->toBeNull();
    });

    it('rechecks repaired evidence without shrinking the full season denominator', function (): void {
        foreach (range(1, 11) as $offset) {
            ($this->game)(2026020000 + $offset);
        }
        $row = ($this->play)();
        ($this->check)($row);
        $state = $this->health->cache()->get('nhl-tier-one-repair:2026020001');
        $this->mock(\App\Services\ImportNHLPlayByPlay::class)->shouldReceive('import')->once()
            ->with(2026020001)->andReturnUsing(function (): int {
                DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '1',
                    'period' => 3, 'period_type' => 'REG', 'type_desc_key' => 'game-end', 'updated_at' => now()]);
                DB::table('nhl_pbp_processing_states')->insert(['nhl_game_id' => 2026020001,
                    'pending_version' => 1, 'processed_version' => 1,
                    'pending_payload' => json_encode(['plays' => [['eventId' => 1]]], JSON_THROW_ON_ERROR)]);

                return 1;
            });
        $this->health->performRepair('20262027', 2, 2026020001, 'pbp', $state['id']);
        ($this->read)()->assertJsonPath('summary.total', 11)
            ->assertJsonPath('summary.sources.pbp.pass', 1)->assertJsonPath('summary.sources.pbp.confirmed_pct', 9);
        expect($this->health->cache()->get('nhl-tier-one-repair:2026020001')['status'])->toBe('completed');
        Http::assertNothingSent();
    });
});

it('shows the actual source worker and current game while checking', function (): void {
    ($this->game)();
    $row = ($this->play)();
    $observed = null;
    $this->health->onCheck = function () use (&$observed): void { $observed = $this->monitoring->summary(['20262027'])['pbp']; };
    ($this->check)($row);
    expect($observed['status'])->toBe('checking')->and($observed['workers'])->toBe(1)
        ->and((int) $observed['current_game_id'])->toBe(2026020001)->and((int) $observed['worker_pid'])->toBe(getmypid());
});

it('retains the cursor and published findings after an error', function (): void {
    foreach (range(1, 11) as $offset) {
        ($this->game)(2026020000 + $offset);
    }
    $row = ($this->play)();
    ($this->check)($row);
    $this->monitoring->failed((int) $row->id, $row->lease_token);
    expect($row->fresh()->processed)->toBe(10)->and($row->fresh()->status)->toBe('error');
    ($this->read)()->assertJsonPath('summary.sources.pbp.assessed', 10);
});

it('retries an enabled failed monitor only after its backoff', function (): void {
    $row = ($this->play)();
    $this->monitoring->failed((int) $row->id, $row->lease_token);
    $this->monitoring->dispatchDue();
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
    $this->travel(61)->seconds();
    $this->monitoring->dispatchDue();
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 2);
});

it('recovers an abandoned delivery with a new token and the same checkpoint', function (): void {
    $row = ($this->play)();
    $token = $row->lease_token;
    $row->update(['cursor' => 2026020005, 'processed' => 5, 'lease_expires_at' => now()->subSecond()]);
    $this->monitoring->dispatchDue();
    expect($row->fresh()->lease_token)->not->toBe($token)->and($row->fresh()->cursor)->toBe(2026020005);
});

it('does not let a superseded delivery publish or advance its cursor', function (): void {
    ($this->game)();
    $row = ($this->play)();
    $old = $row->lease_token;
    $row->update(['lease_expires_at' => now()->subSecond()]);
    $this->monitoring->dispatchDue();
    expect($this->monitoring->work((int) $row->id, $old))->toBeFalse()->and($row->fresh()->processed)->toBe(0);
});

it('ignores failure callbacks from superseded deliveries', function (): void {
    $row = ($this->play)();
    $old = $row->lease_token;
    $row->update(['lease_expires_at' => now()->subSecond()]);
    $this->monitoring->dispatchDue();
    $this->monitoring->failed((int) $row->id, $old);
    expect($row->fresh()->status)->toBe('queued')->and($row->fresh()->last_error)->toBeNull();
});

it('coalesces imported-game changes without enabling paused sources', function (): void {
    ($this->game)();
    $row = ($this->play)();
    ($this->check)($row);
    $this->monitoring->gameChanged(2026020001);
    $this->monitoring->gameChanged(2026020001);
    expect($row->fresh()->pending_games)->toHaveCount(1);
    $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
    $before = $row->fresh()->pending_games;
    $this->monitoring->gameChanged(2026020001);
    expect($row->fresh()->pending_games)->toBe($before);
});

it('keeps a change that arrives while that same dirty game is being checked', function (): void {
    ($this->game)();
    $row = ($this->play)();
    $row->update(['pending_games' => [2026020001 => 'first']]);
    $this->health->onCheck = function () use ($row): void { $row->update(['pending_games' => [2026020001 => 'newer']]); };
    expect(($this->check)($row))->toBeTrue()->and($row->fresh()->pending_games)->toBe([2026020001 => 'newer']);
});

it('pauses one source while leaving other source controls enabled', function (): void {
    ($this->play)('pbp');
    ($this->play)('boxscore');
    $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
    expect(NhlTierOneSourceMonitor::where('source', 'boxscore')->first()->is_enabled)->toBeTrue();
});

it('does not include upcoming or live games in historical source scans', function (): void {
    ($this->game)(2026020001, 'FUT');
    ($this->game)(2026020002, 'LIVE');
    $row = ($this->play)();
    ($this->check)($row);
    expect($row->fresh()->total)->toBe(0);
    ($this->read)()->assertJsonPath('summary', null);
});

it('checks only the selected source and preserves its existing quality semantics', function (): void {
    ($this->game)();
    $game = DB::table('nhl_games')->first();
    $full = $this->health->assessGame($game);
    foreach (NhlTierOneHealth::SOURCES as $source) {
        $single = $this->health->assessGame($game, onlySource: $source);
        expect(array_keys($single['sources']))->toBe([$source])
            ->and($single['sources'][$source])->toBe($full['sources'][$source]);
    }
});

it('does not read play by play or boxscores when checking arena references', function (): void {
    ($this->game)();
    DB::enableQueryLog();
    $this->health->assessGame(DB::table('nhl_games')->first(), onlySource: 'arenas');
    $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
    DB::disableQueryLog();
    expect($queries)->not->toContain('play_by_plays')->not->toContain('nhl_boxscores')->not->toContain('nhl_shifts');
});

it('retains findings from another source when publishing a source page', function (): void {
    ($this->game)();
    $game = DB::table('nhl_games')->first();
    $this->health->publishSources('20262027', 2, [2026020001 => $this->health->assessGame($game, onlySource: 'schedule')]);
    $this->health->publishSources('20262027', 2, [2026020001 => $this->health->assessGame($game, onlySource: 'pbp')]);
    ($this->read)()->assertJsonPath('summary.sources.schedule.assessed', 1)->assertJsonPath('summary.sources.pbp.assessed', 1);
});

it('does not replace a newer source finding with an older page', function (): void {
    ($this->game)();
    $row = $this->health->assessGame(DB::table('nhl_games')->first(), onlySource: 'schedule');
    $this->health->publishSources('20262027', 2, [2026020001 => $row]);
    $row['checked_at'] = now()->subDay()->toIso8601String();
    $row['sources']['schedule']['checked_at'] = $row['checked_at'];
    $row['sources']['schedule']['quality'] = 'fail';
    $this->health->publishSources('20262027', 2, [2026020001 => $row]);
    ($this->read)()->assertJsonPath('summary.sources.schedule.pass', 1);
});

it('keeps a verified source enabled without dispatching another sweep', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    expect($row->fresh()->is_enabled)->toBeTrue()->and($row->fresh()->next_check_at->isFuture())->toBeTrue();
    $this->travel(61)->seconds();
    $this->monitoring->dispatchDue();
    expect($row->fresh()->status)->toBe('monitoring');
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
});

it('does not call a source importer while checking health', function (): void {
    ($this->game)();
    $this->mock(\App\Services\ImportNHLPlayByPlay::class)->shouldNotReceive('import');
    $this->mock(\App\Services\ImportNhlBoxscore::class)->shouldNotReceive('import');
    $row = ($this->play)();
    ($this->check)($row);
    Http::assertNothingSent();
});

it('reports a specific migration requirement when controls are unavailable', function (): void {
    $this->partialMock(NhlTierOneMonitoring::class)->shouldReceive('available')->andReturn(false);
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', $this->scope)->assertConflict();
});

it('applies the shared card control only to server-validated inventory seasons', function (): void {
    $this->mock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')
        ->andReturn(['20252026' => [2025020001], '20262027' => [2026020001]]);
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope,
        'workspace' => true, 'all_seasons' => true])->assertOk()->assertJsonPath('monitors.pbp.all_enabled', true);
    expect(NhlTierOneSourceMonitor::pluck('season_id')->sort()->values()->all())->toBe(['20252026', '20262027']);
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
});

it('keeps the shared drawer control limited to its selected season', function (): void {
    $this->mock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')
        ->andReturn(['20252026' => [2025020001], '20262027' => [2026020001]]);
    $this->actingAs($this->admin)->putJson($this->url.'/monitor', [...$this->scope, 'workspace' => true])->assertOk();
    $this->assertDatabaseCount('nhl_tier_one_source_monitors', 1);
    $this->assertDatabaseMissing('nhl_tier_one_source_monitors', ['season_id' => '20252026']);
});

it('picks up a newly completed game through an exact-game recheck', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    ($this->game)(2026020002);
    $this->monitoring->gameChanged(2026020002);
    $this->monitoring->dispatchDue();
    $checked = [];
    $this->health->onCheck = function ($game) use (&$checked): void { $checked[] = (int) $game->nhl_game_id; };
    ($this->check)($row->fresh());
    expect($checked)->toBe([2026020002]);
    ($this->read)()->assertJsonPath('summary.sources.schedule.assessed', 2)->assertJsonPath('summary.total', 2);
});

it('keeps paused sources paused when their prior delivery fails', function (): void {
    $row = ($this->play)();
    $this->monitoring->setEnabled('pbp', ['20262027'], 2, false);
    $this->monitoring->failed((int) $row->id, $row->lease_token);
    $this->travel(5)->minutes();
    $this->monitoring->dispatchDue();
    expect($row->fresh()->status)->toBe('paused');
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
});

it('preserves the original check time of untouched legacy source findings', function (): void {
    ($this->game)();
    $game = DB::table('nhl_games')->first();
    $legacy = $this->health->assessGame($game);
    $original = now()->subDay()->toIso8601String();
    $legacy['checked_at'] = $original;
    foreach ($legacy['sources'] as &$source) {
        unset($source['checked_at']);
    }
    unset($source);
    $this->health->cache()->forever($this->health->key('20262027', 2), ['id' => (string) Str::uuid(),
        'checked_at' => $original, 'rows' => [2026020001 => $legacy], 'summary' => ['total' => 1]]);
    $this->health->publishSources('20262027', 2, [2026020001 => $this->health->assessGame($game, onlySource: 'pbp')]);
    $saved = $this->health->cache()->get($this->health->key('20262027', 2));
    expect($saved['rows'][2026020001]['sources']['arenas']['checked_at'])->toBe($original)
        ->and($saved['rows'][2026020001]['sources']['pbp']['checked_at'])->toBe(now()->format('Y-m-d\TH:i:s.vP'));
});

describe('source confirmation and read-only season details', function (): void {
    beforeEach(function (): void {
        $this->qualityGames = function (bool $proof = true): void {
            foreach ([2026020001, 2026020002] as $id) {
                ($this->game)($id);
                DB::table('play_by_plays')->insert(['nhl_game_id' => $id, 'nhl_event_id' => '1',
                    'period' => 3, 'period_type' => 'REG', 'type_desc_key' => 'game-end', 'updated_at' => now()]);
            }
            if ($proof) {
                DB::table('nhl_pbp_processing_states')->insert(['nhl_game_id' => 2026020001,
                    'pending_version' => 1, 'processed_version' => 1,
                    'pending_payload' => json_encode(['plays' => [['eventId' => 1]]], JSON_THROW_ON_ERROR)]);
            }
            $rows = [];
            foreach (DB::table('nhl_games')->whereIn('nhl_game_id', [2026020001, 2026020002])->get() as $game) {
                $rows[$game->nhl_game_id] = $this->health->assessGame($game, onlySource: 'pbp');
            }
            $this->health->publishSources('20262027', 2, $rows);
        };
    });

    it('separates quality-confirmed games from complete saved records in HTTP results', function (): void {
        ($this->qualityGames)();
        ($this->read)()->assertOk()->assertJsonPath('summary.sources.pbp.confirmed_pct', 50)
            ->assertJsonPath('summary.sources.pbp.coverage_pct', 100)
            ->assertJsonPath('summary.sources.pbp.pass', 1)->assertJsonPath('summary.sources.pbp.unchecked', 1);
    });

    it('uses the full shared inventory for both percentages', function (): void {
        ($this->qualityGames)();
        ($this->game)(2026020003);
        $summary = $this->health->inventorySummary(['20262027' => [2026020001, 2026020002, 2026020003]]);
        expect($summary['sources']['pbp']['confirmed_pct'])->toBe(33.3)
            ->and($summary['sources']['pbp']['coverage_pct'])->toBe(66.6)
            ->and($summary['sources']['pbp']['unassessed'])->toBe(1);
    });

    it('returns the same separate percentages in season details', function (): void {
        ($this->qualityGames)();
        $summary = $this->health->inventorySummary(['20262027' => [2026020001, 2026020002]]);
        expect($summary['seasons'][0]['sources']['pbp']['confirmed_pct'])->toBe(50.0)
            ->and($summary['seasons'][0]['sources']['pbp']['coverage_pct'])->toBe(100.0);
    });

    it('shows known zero confirmation when all existing feeds lack verification proof', function (): void {
        ($this->qualityGames)(false);
        ($this->read)()->assertJsonPath('summary.sources.pbp.confirmed_pct', 0)
            ->assertJsonPath('summary.sources.pbp.coverage_pct', 100);
    });

    it('does not invent confirmation for unassessed source data', function (): void {
        ($this->game)();
        $summary = $this->health->inventorySummary(['20262027' => [2026020001]]);
        expect($summary['sources']['pbp']['confirmed_pct'])->toBeNull()
            ->and($summary['sources']['pbp']['coverage_pct'])->toBeNull();
    });

    it('keeps both percentages unknown for an empty population', function (): void {
        $summary = $this->health->inventorySummary(['20262027' => []]);
        expect($summary['sources']['pbp']['confirmed_pct'])->toBeNull()
            ->and($summary['sources']['pbp']['coverage_pct'])->toBeNull();
    });

    it('reports each seasons own monitoring state without changing the aggregate', function (): void {
        ($this->play)('pbp', ['20252026', '20262027']);
        NhlTierOneSourceMonitor::where('source', 'pbp')->where('season_id', '20252026')->update([
            'status' => 'checking', 'worker_host' => 'fixture-host', 'worker_pid' => 123,
            'current_game_id' => 2025020001, 'current_game_date' => '2026-04-15', 'lease_expires_at' => now()->addMinute()]);
        NhlTierOneSourceMonitor::where('source', 'pbp')->where('season_id', '20262027')->update([
            'is_enabled' => false, 'status' => 'paused', 'lease_token' => null, 'lease_expires_at' => null]);
        $summary = $this->monitoring->summary(['20252026', '20262027'])['pbp'];
        expect($summary['status'])->toBe('checking')->and($summary['workers'])->toBe(1)
            ->and($summary['by_season']['20252026']['status'])->toBe('checking')
            ->and($summary['by_season']['20252026']['worker_host'])->toBe('fixture-host')
            ->and($summary['by_season']['20262027']['status'])->toBe('paused')
            ->and($summary['by_season']['20262027']['workers'])->toBe(0);
    });

    it('exposes paused defaults for seasons without monitoring settings', function (): void {
        $summary = $this->monitoring->summary(['20252026', '20262027'])['pbp'];
        expect($summary['by_season']['20252026']['status'])->toBe('paused')
            ->and($summary['by_season']['20262027']['enabled'])->toBeFalse();
        $this->assertDatabaseCount('nhl_tier_one_source_monitors', 0);
    });

    it('does not expose internal lease tokens in seasonal status', function (): void {
        ($this->play)();
        $season = $this->monitoring->summary(['20262027'])['pbp']['by_season']['20262027'];
        expect($season)->not->toHaveKey('lease_token')->not->toHaveKey('lease_expires_at');
    });

    it('serves seasonal status after a real control request without dispatching from GET', function (): void {
        $this->actingAs($this->admin)->putJson($this->url.'/monitor', $this->scope)->assertOk();
        $this->assertDatabaseHas('nhl_tier_one_source_monitors', ['source' => 'pbp', 'season_id' => '20262027', 'is_enabled' => true]);
        ($this->read)()->assertJsonPath('monitors.pbp.by_season.20262027.status', 'queued')
            ->assertJsonPath('monitors.pbp.by_season.20262027.workers', 0);
        Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
    });
});


it('checks only the failed game after a mixed season cools down', function (): void {
    foreach ([2026020001, 2026020002, 2026020003] as $id) {
        ($this->game)($id);
    }
    DB::table('nhl_games')->where('nhl_game_id', 2026020002)->update(['home_team_sog' => null]);
    $row = ($this->play)('schedule');
    ($this->check)($row);
    $checked = [];
    $this->health->onCheck = function ($game) use (&$checked): void {
        $checked[] = (int) $game->nhl_game_id;
    };
    $this->travel(16)->minutes();
    $this->monitoring->dispatchDue();
    ($this->check)($row->fresh());
    expect($checked)->toBe([2026020002]);
    ($this->read)()->assertJsonPath('summary.total', 3)->assertJsonPath('summary.sources.schedule.pass', 2);
});

it('adopts historical evidence even when deployment interrupted an old sweep', function (): void {
    ($this->game)();
    DB::table('nhl_games')->update(['game_date' => '2026-10-01']);
    $finding = $this->health->assessGame(DB::table('nhl_games')->first(), onlySource: 'schedule');
    $this->health->cache()->forever($this->health->key('20262027', 2), ['rows' => [2026020001 => $finding]]);
    $row = ($this->play)('schedule');
    $row->update(['scan_through_id' => 2026020001]);
    $this->health->onCheck = fn () => throw new RuntimeException('Verified game was audited again.');
    expect(($this->check)($row))->toBeFalse();
    $this->assertDatabaseHas('nhl_game_verification_schedules', [
        'nhl_game_id' => 2026020001, 'dataset' => 'schedule', 'next_check_at' => null,
        'checked_at' => $finding['checked_at'],
    ]);
});

it('restores a retired game after a cache flush without an audit', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    $this->health->cache()->flush();
    $this->travel(2)->minutes();
    app(\App\Services\NhlGameVerificationSchedules::class)->dispatchCorrections();
    $this->monitoring->dispatchDue();
    Bus::assertDispatchedTimes(MonitorNhlTierOneSourceJob::class, 1);
    ($this->read)()->assertOk()->assertJsonPath('summary.sources.schedule.pass', 1);
});

it('rediscovers changes made during pause when the monitor resumes', function (): void {
    ($this->game)();
    $row = ($this->play)('schedule');
    ($this->check)($row);
    $this->monitoring->setEnabled('schedule', ['20262027'], 2, false);
    $this->monitoring->gameChanged(2026020001);
    expect($row->fresh()->status)->toBe('paused');
    $checked = [];
    $this->health->onCheck = function ($game) use (&$checked): void {
        $checked[] = $game->nhl_game_id;
    };
    ($this->check)(($this->play)('schedule'));
    expect($checked)->toBe([2026020001]);
});
