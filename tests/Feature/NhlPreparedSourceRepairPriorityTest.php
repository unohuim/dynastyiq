<?php

declare(strict_types=1);

use App\Jobs\CheckNhlTierTwoFactsJob;
use App\Jobs\RepairNhlTierTwoFactsJob;
use App\Models\NhlModelRun;
use App\Models\NhlTierOneSourceMonitor;
use App\Models\NhlTierTwoFactMonitor;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlGameImportRebuilder;
use App\Services\NhlPregameDependencies;
use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlPreparedPredictionStorage;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactAudit;
use App\Services\NhlTierTwoFactHealth;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 15:00:00 UTC'));
    Http::preventStrayRequests();
    Bus::fake();
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $sequence = 0;
    Str::createUuidsUsing(function () use (&$sequence) {
        return Ramsey\Uuid\Uuid::fromString(sprintf('33333333-3333-4333-8333-%012d', ++$sequence));
    });
    $one = $this->partialMock(NhlTierOneHealth::class);
    $one->shouldReceive('cache')->andReturn(Cache::store('array'));
    $this->health = new class extends NhlTierTwoFactHealth
    {
        /** Keep operational repair proofs isolated from shared infrastructure. */
        public function cache(): Repository
        {
            return Cache::store('array');
        }
    };
    app()->instance(NhlTierTwoFactHealth::class, $this->health);
    $this->model = NhlModelRun::create(['run_key' => 'source-priority', 'name' => 'sat_v2',
        'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'sat_v2',
        'status' => 'complete', 'train_season_ids' => ['20242025', '20252026']]);
    $this->sourceGame = function (int $id = 2025020001, array $extra = []): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'game_type' => 2, 'season_id' => '20252026',
            'game_state' => 'OFF', 'game_date' => '2025-11-01', 'start_time_utc' => '2025-11-01 23:00:00',
            'game_dow' => 'Sat', 'game_month' => 'Nov', 'away_team_id' => 1, 'home_team_id' => 2,
            'away_team_abbrev' => 'BUF', 'home_team_abbrev' => 'COL', 'away_team_score' => 2, 'home_team_score' => 3, ...$extra]);
        DB::table(NhlPreparedPredictionStorage::SOURCES)->insert(['nhl_game_id' => $id,
            'revision' => '00000000-0000-0000-0000-000000000000', 'pending_token' => '11111111-1111-4111-8111-111111111111',
            'changed_at' => now()->subHours(2)]);
    };
    ($this->sourceGame)();
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020637, 'game_type' => 2, 'season_id' => '20262027',
        'game_state' => 'FUT', 'game_date' => '2026-12-30', 'start_time_utc' => '2026-12-30 23:00:00',
        'game_dow' => 'Wed', 'game_month' => 'Dec', 'away_team_id' => 1, 'home_team_id' => 2,
        'away_team_abbrev' => 'BUF', 'home_team_abbrev' => 'COL']);
    $this->target = DB::table('nhl_games')->where('nhl_game_id', 2026020637)->first();
    $this->build = function (array $extra = []): int {
        $number = DB::table(NhlPreparedPredictionStorage::BUILDS)->count();

        return (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->insertGetId([
            'model_run_id' => $this->model->id, 'kind' => 'reference', 'scope_key' => hash('sha256', 'priority:'.$number),
            'definition_hash' => app(NhlPreparedPredictionInputs::class)->definition($this->model),
            'source_signature' => hash('sha256', 'source:'.$number), 'source_cutoff_at' => '2026-09-01 00:00:00',
            'season_id' => '20252026', 'status' => 'waiting', 'phase' => 'sources', 'created_at' => now(), 'updated_at' => now(),
            'metadata' => json_encode(['urgent' => true, 'waiting_source_game_ids' => [2025020001]]), ...$extra,
        ]);
    };
    $this->reference = ($this->build)();
    $this->population = ($this->build)(['kind' => 'pregame', 'reference_id' => $this->reference,
        'nhl_game_id' => 2026020637, 'season_id' => '20262027', 'source_cutoff_at' => '2026-12-30 12:00:00']);
    $this->monitor = NhlTierTwoFactMonitor::create(['fact_type' => 'on_ice', 'season_id' => '20252026',
        'game_type' => 2, 'is_enabled' => true, 'status' => 'queued']);
    $this->sourceMonitor = NhlTierOneSourceMonitor::create(['source' => 'pbp', 'season_id' => '20252026',
        'game_type' => 2, 'is_enabled' => true, 'status' => 'queued']);
    $this->finding = function (int $game = 2025020001, string $fact = 'on_ice', array $extra = []): array {
        $finding = ['game_id' => $game, 'date' => '2025-11-01', 'home' => 'COL', 'away' => 'BUF',
            'checked_at' => now()->toIso8601String(), 'coverage' => 'partial', 'quality' => 'fail',
            'records' => 1, 'issue_count' => 1, 'issues' => ['Saved summary differs from its sources.'],
            'unchecked' => [], 'prerequisites' => [], 'blocked' => false, 'repairable' => true, 'check_version' => 1, ...$extra];
        $key = $this->health->key('20252026', 2);
        $saved = $this->health->cache()->get($key, ['rows' => []]);
        $saved['rows'][$game][$fact] = $finding;
        $this->health->cache()->forever($key, $saved);

        return $finding;
    };
    $pass = ['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => now()->subHour()->toIso8601String()];
    $one->cache()->forever($one->key('20252026', 2), ['rows' => [2025020001 => [
        'sources' => array_fill_keys(NhlTierOneHealth::SOURCES, $pass),
    ]]]);
    $this->health->cache()->forever($this->health->key('20252026', 2), ['rows' => [
        2025020001 => array_fill_keys(NhlTierTwoFactHealth::TYPES, $pass),
    ]]);
    ($this->finding)();
    $this->demand = fn () => (new NhlPregameDependencies())->requestPreparedSources($this->reference);
    $this->evidence = fn (string $fact = 'on_ice') => (new ReflectionMethod($this->health, 'repairEvidence'))
        ->invoke($this->health, 2025020001, $fact);
    $this->attemptKey = fn (string $fact = 'on_ice') => (new ReflectionMethod($this->health, 'repairAttemptKey'))
        ->invoke($this->health, 2025020001, $fact);
    $this->admit = function (string $fact = 'on_ice', bool $manual = false): ?array {
        $finding = ($this->finding)(fact: $fact);

        return $this->health->admitRepair('20252026', 2, $fact, 2025020001, $finding['checked_at'], $manual ? null : $this->monitor->id);
    };
    $this->finishAttempt = function (string $fact = 'on_ice', string $status = 'completed', bool $passed = false): array {
        $state = ($this->admit)($fact);
        $key = ($this->attemptKey)($fact);
        $attempt = $this->health->cache()->get($key);
        $this->health->cache()->forever($key, [...$attempt, 'status' => $status, 'checks_passed' => $passed]);
        $repairKey = 'nhl-tier-two-repair:2025020001:'.($fact === 'shot_facts' ? 'shots' : 'on-ice');
        $this->health->cache()->put($repairKey, [...$state, 'status' => $status], now()->addDays(2));
        $this->travel(16)->minutes();

        return $state;
    };
    $this->scope = ['season' => '20252026', 'fact_type' => 'on_ice', 'game_id' => 2025020001];
    $this->mock(NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20252026' => [2025020001]]);
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
});

it('retains a Tier Two checker delivery when its dataset execution lock is busy', function (): void {
    $token = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $this->monitor->update(['lease_token' => $token, 'lease_expires_at' => now()->addMinutes(3)]);
    $lock = $this->health->cache()->lock('nhl-tier-two-work:on_ice', 120);
    expect($lock->get())->toBeTrue();
    $queueJob = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('release')->once()->with(1);
    $job = new CheckNhlTierTwoFactsJob((int) $this->monitor->id, $token);
    $job->setJob($queueJob);
    try {
        $job->handle($this->health);
    } finally {
        $lock->release();
    }
    expect($this->monitor->fresh()->lease_token)->toBe($token)
        ->and($this->monitor->fresh()->last_checked_at)->toBeNull();
});

afterEach(function (): void {
    Str::createUuidsNormally();
    $this->travelBack();
});

it('dispatches an urgently needed Tier Two check on reserved pregame capacity', function (): void {
    ($this->demand)();
    Bus::assertDispatched(CheckNhlTierTwoFactsJob::class, fn ($job) => $job->queue === 'pregame-urgent'
        && $job->monitorId === $this->monitor->id);
});

it('dispatches an urgently needed Tier One check on reserved pregame capacity', function (): void {
    $one = app(NhlTierOneHealth::class);
    $key = $one->key('20252026', 2);
    $saved = $one->cache()->get($key);
    $saved['rows'][2025020001]['sources']['pbp']['checked_at'] = now()->subHours(3)->toIso8601String();
    $one->cache()->forever($key, $saved);
    ($this->demand)();
    Bus::assertDispatched(App\Jobs\MonitorNhlTierOneSourceJob::class, fn ($job) => $job->queue === 'pregame-urgent'
        && $job->monitorId === $this->sourceMonitor->id);
});

it('retains ordinary queues for a routine check without an exact urgent dependency', function (): void {
    $this->monitor->update(['pending_games' => [2025020002 => 'routine']]);
    $this->health->dispatchDue(['on_ice']);
    Bus::assertDispatched(CheckNhlTierTwoFactsJob::class, fn ($job) => $job->queue === 'games-processing');
});

it('keeps stale paused and completed prepared work out of urgent check routing', function (array $change): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->update($change);
    expect((new NhlPregameDependencies())->preparedCheckQueue([2025020001 => 'change']))->toBe('games-processing');
})->with([
    'stale' => [['stale' => true]],
    'paused' => [['status' => 'paused']],
    'completed' => [['status' => 'prepared']],
    'routine' => [['metadata' => json_encode(['urgent' => false, 'waiting_source_game_ids' => [2025020001]])]],
]);

it('does not duplicate a checker lease when urgent work arrives', function (): void {
    $this->monitor->update(['lease_token' => 'existing-claim', 'lease_expires_at' => now()->addMinute()]);
    ($this->demand)();
    Bus::assertNotDispatched(CheckNhlTierTwoFactsJob::class);
    expect($this->monitor->fresh()->lease_token)->toBe('existing-claim');
});

it('does not use urgent check admission to enable paused monitors', function (): void {
    $this->monitor->update(['is_enabled' => false]);
    ($this->demand)();
    Bus::assertNotDispatched(CheckNhlTierTwoFactsJob::class);
    expect($this->monitor->fresh()->is_enabled)->toBeFalse();
});

it('leaves full fact rebuilds on game processing while urgent checks use reserved capacity', function (): void {
    ($this->admit)();
    Bus::assertDispatched(RepairNhlTierTwoFactsJob::class, fn ($job) => $job->queue === 'games-processing');
});

it('prioritizes the exact failed historical dataset rather than the prediction game', function (): void {
    ($this->demand)();
    $pending = $this->monitor->fresh()->pending_games;
    expect(array_keys($pending))->toBe([2025020001])
        ->and($pending[2025020001]['requested_for'])->toBe('2026-12-30');
    Bus::assertDispatched(CheckNhlTierTwoFactsJob::class);
    expect($this->sourceMonitor->fresh()->pending_games)->toBeNull();
});

it('leaves already verified source datasets out of priority queues', function (): void {
    ($this->finding)(extra: ['coverage' => 'complete', 'quality' => 'pass']);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
    Bus::assertNothingDispatched();
});

it('requests a fresh Tier One check when its proof predates the source mutation', function (): void {
    $one = app(NhlTierOneHealth::class);
    $key = $one->key('20252026', 2);
    $saved = $one->cache()->get($key);
    $saved['rows'][2025020001]['sources']['pbp']['checked_at'] = now()->subHours(3)->toIso8601String();
    $one->cache()->forever($key, $saved);
    ($this->demand)();
    expect($this->sourceMonitor->fresh()->pending_games)->toHaveKey(2025020001);
});

it('preserves the in flight source change token when adding prediction priority', function (): void {
    $this->monitor->update(['pending_games' => [2025020001 => 'existing-token']]);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games[2025020001]['token'])->toBe('existing-token');
});

it('does not enable a paused dataset to satisfy a prediction', function (): void {
    $this->monitor->update(['is_enabled' => false, 'status' => 'paused']);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull()
        ->and($this->monitor->fresh()->is_enabled)->toBeFalse();
    Bus::assertNotDispatched(CheckNhlTierTwoFactsJob::class);
});

it('does not admit source demands for a paused prepared build', function (): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->reference)->update(['status' => 'paused']);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
});

it('ignores superseded or stale prepared source waits', function (array $values): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->reference)->update($values);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
})->with([[['status' => 'superseded']], [['stale' => true]]]);

it('keeps ordinary historical preparation out of prediction priority', function (): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->reference)->update([
        'metadata' => json_encode(['waiting_source_game_ids' => [2025020001]]),
    ]);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
});

it('rejects source priority from an incompatible model definition', function (): void {
    $this->model->update(['model_version' => 'changed-model']);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
});

it('rejects source priority for a different target game', function (): void {
    ($this->sourceGame)(2026020638, ['season_id' => '20262027', 'game_date' => '2026-12-30',
        'start_time_utc' => '2026-12-30 23:00:00']);
    (new NhlPregameDependencies())->requestPreparedSources($this->reference, 2026020638);
    expect($this->monitor->fresh()->pending_games)->toBeNull();
});

it('does not request sources outside the frozen build boundary', function (array $values): void {
    DB::table('nhl_games')->where('nhl_game_id', 2025020001)->update($values);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
})->with([
    [['start_time_utc' => '2026-09-01 00:00:00']], [['season_id' => '20232024']],
    [['game_state' => 'LIVE']], [['game_type' => 3]],
]);

it('does not recheck a source whose pending flag already cleared', function (): void {
    DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', 2025020001)->update(['pending_token' => null]);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toBeNull();
});

it('rotates bounded source demands so later blocked games cannot starve', function (): void {
    $ids = [2025020001];
    for ($n = 2; $n <= 13; $n++) {
        ($this->sourceGame)(2025020000 + $n);
        ($this->finding)(2025020000 + $n);
        $ids[] = 2025020000 + $n;
    }
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->reference)->update([
        'metadata' => json_encode(['urgent' => true, 'waiting_source_game_ids' => $ids]),
    ]);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toHaveCount(10);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toHaveCount(13);
});

it('preserves the reserved ordinary scan turn while prediction demands exist', function (): void {
    ($this->demand)();
    expect((new NhlPregameDependencies())->pending($this->monitor->fresh()->pending_games, 1, 5))->toBe([]);
});

it('connects repeated worker admission to an existing urgent waiting reference without replacing it', function (bool $urgent): void {
    $service = app(NhlPreparedPredictionInputs::class);
    $population = $service->request($this->model, $this->target, urgent: true);
    $reference = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $population)->value('reference_id');
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $reference)->update(['status' => 'waiting',
        'metadata' => json_encode(['urgent' => true, 'waiting_source_game_ids' => [2025020001]])]);
    expect($service->request($this->model, $this->target, urgent: $urgent))->toBe($population)
        ->and($this->monitor->fresh()->pending_games)->toHaveKey(2025020001)
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $reference)->value('status'))->toBe('waiting');
})->with([true, false]);

it('does not automatically repeat a completed failed check on unchanged evidence', function (): void {
    ($this->finishAttempt)();
    expect(($this->admit)())->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('retains unchanged failure suppression after the short public repair record expires', function (): void {
    ($this->finishAttempt)();
    $this->health->cache()->forget('nhl-tier-two-repair:2025020001:on-ice');
    expect(($this->admit)())->toBeNull();
});

it('permits a new automatic attempt when actual PBP source content changes', function (): void {
    ($this->finishAttempt)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff']);
    expect(($this->admit)())->not->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('does not treat refreshed audit timestamps as new source evidence', function (): void {
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff', 'updated_at' => now()]);
    ($this->finishAttempt)();
    DB::table('play_by_plays')->update(['updated_at' => now()]);
    expect(($this->admit)())->toBeNull();
});

it('ignores the derived penalty state when identifying repair source revisions', function (): void {
    $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff', 'strength' => 'EV', 'metadata' => '{}']);
    $before = ($this->evidence)();
    DB::table('play_by_plays')->where('id', $event)->update(['strength' => 'PP',
        'metadata' => json_encode(['penalty_state' => ['version' => 'new', 'quality' => 'pass']])]);
    expect(($this->evidence)()['source_signature'])->toBe($before['source_signature']);
});

it('retains canonical NHL identities inside source metadata', function (): void {
    $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff',
        'metadata' => json_encode(['provider' => ['id' => 123]])]);
    $before = ($this->evidence)();
    DB::table('play_by_plays')->where('id', $event)->update(['metadata' => json_encode(['provider' => ['id' => 456]])]);
    expect(($this->evidence)()['source_signature'])->not->toBe($before['source_signature']);
});

it('permits a new attempt after independent HTML report content changes', function (): void {
    DB::table('nhl_game_source_statuses')->insert(['nhl_game_id' => 2025020001, 'source' => 'html-pbp',
        'status' => 'available', 'url' => 'https://fixture.test/report', 'details' => json_encode(['report_sha256' => 'old'])]);
    ($this->finishAttempt)();
    DB::table('nhl_game_source_statuses')->update(['details' => json_encode(['report_sha256' => 'new'])]);
    expect(($this->admit)())->not->toBeNull();
});

it('permits a new attempt after derived output actually changes', function (): void {
    ($this->finishAttempt)();
    \App\Models\Player::withoutEvents(fn () => \App\Models\Player::create([
        'nhl_id' => 100, 'first_name' => 'Test', 'last_name' => 'Player', 'pos_type' => 'F', 'position' => 'C',
    ]));
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2025020001, 'nhl_player_id' => 100, 'nhl_team_id' => 1]);
    expect(($this->admit)())->not->toBeNull();
});

it('permits a new attempt when the processing version changes', function (): void {
    ($this->finishAttempt)();
    $key = ($this->attemptKey)();
    $prior = $this->health->cache()->get($key);
    $this->health->cache()->forever($key, [...$prior, 'processing_version' => 0]);
    expect(($this->admit)())->not->toBeNull();
});

it('does not use prediction priority to bypass a paused repair monitor', function (): void {
    $this->monitor->update(['is_enabled' => false]);
    expect(($this->admit)())->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('keeps cooldown coalescing for duplicate manual repair clicks', function (): void {
    $first = ($this->admit)(manual: true);
    expect(($this->admit)(manual: true)['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('allows an operator to retry unchanged failed evidence after the existing cooldown', function (): void {
    ($this->finishAttempt)();
    expect(($this->admit)(manual: true))->not->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('allows bounded automatic recovery from a transient failed job', function (): void {
    ($this->finishAttempt)(status: 'failed');
    expect(($this->admit)())->not->toBeNull();
});

it('stops unchanged automatic failures after three attempts', function (): void {
    for ($n = 0; $n < 3; $n++) {
        $state = ($this->admit)();
        expect($state)->not->toBeNull();
        $this->health->repairFailed(2025020001, 'on_ice', $state['id'], 'Transient failure');
        $this->travel(16)->minutes();
    }
    expect(($this->admit)())->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 3);
});

it('does not overwrite a newer repair attempt with an old failure callback', function (): void {
    $first = ($this->admit)();
    $this->travel(16)->minutes();
    $second = ($this->admit)(manual: true);
    $this->health->repairFailed(2025020001, 'on_ice', $first['id'], 'Late failure');
    expect($this->health->repairState(2025020001, 'on_ice')['id'])->toBe($second['id'])
        ->and($this->health->cache()->get(($this->attemptKey)())['repair_id'])->toBe($second['id']);
});

it('coalesces units and on ice attempts under the same operation proof', function (): void {
    ($this->finishAttempt)();
    $this->monitor->update(['fact_type' => 'units']);
    expect(($this->admit)('units'))->toBeNull();
});

it('retains a separate summary operation proof without endlessly alternating graph operations', function (): void {
    ($this->finishAttempt)();
    $this->monitor->update(['fact_type' => 'game_summaries']);
    ($this->finishAttempt)('game_summaries');
    expect(($this->admit)('game_summaries'))->toBeNull();
    $this->monitor->update(['fact_type' => 'on_ice']);
    expect(($this->admit)())->toBeNull();
});

it('blocks guests from manual repair submission', function (): void {
    $this->postJson('/admin/nhl-game-imports/facts/repair', [...$this->scope,
        'checked_at' => now()->toIso8601String(), 'confirmed' => true])->assertUnauthorized();
});

it('blocks authenticated users without admin permission from manual repair submission', function (): void {
    $this->actingAs(User::factory()->create())->postJson('/admin/nhl-game-imports/facts/repair', [...$this->scope,
        'checked_at' => now()->toIso8601String(), 'confirmed' => true])->assertForbidden();
});

it('rejects manual repair requests outside the shared game inventory', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-game-imports/facts/repair', [...$this->scope,
        'game_id' => 2025020999, 'checked_at' => now()->toIso8601String(), 'confirmed' => true])->assertUnprocessable();
});

it('allows authorized manual override of the automatic guard and exposes queued status on GET', function (): void {
    ($this->finishAttempt)();
    $finding = ($this->finding)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-game-imports/facts/repair', [...$this->scope,
        'checked_at' => $finding['checked_at'], 'confirmed' => true])->assertAccepted();
    $this->getJson('/admin/nhl-game-imports/facts?'.http_build_query([...$this->scope, 'filter' => 'all']))
        ->assertOk()->assertJsonPath('games.0.repair.status', 'queued')
        ->assertJsonMissingPath('games.0.repair.source_signature')
        ->assertJsonMissingPath('games.0.repair.result_signature');
    expect($this->monitor->fresh()->is_enabled)->toBeTrue();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('records failed post repair checks without fabricating a source quality pass', function (): void {
    $state = ($this->admit)();
    $finding = ($this->finding)();
    $audit = $this->mock(NhlTierTwoFactAudit::class);
    $audit->shouldReceive('assess')->andReturn($finding);
    $this->mock(NhlGameImportRebuilder::class)->shouldReceive('rebuildOnIce')->once()->with(2025020001);
    $this->health->performRepair('20252026', 2, 2025020001, 'on_ice', $state['id']);
    expect($this->health->repairState(2025020001, 'on_ice')['status'])->toBe('completed')
        ->and($this->health->cache()->get(($this->attemptKey)())['checks_passed'])->toBeFalse()
        ->and($this->health->cache()->get($this->health->key('20252026', 2))['rows'][2025020001]['on_ice']['quality'])->toBe('fail');
});


it('allows a later failed check after a genuinely successful attempt', function (): void {
    ($this->finishAttempt)(passed: true);
    expect(($this->admit)())->not->toBeNull();
});

it('retains the starting source identity if sources change while a repair is executing', function (): void {
    $state = ($this->admit)();
    $finding = ($this->finding)();
    $audit = $this->mock(NhlTierTwoFactAudit::class);
    $audit->shouldReceive('assess')->andReturn($finding);
    $before = ($this->evidence)()['source_signature'];
    $this->mock(NhlGameImportRebuilder::class)->shouldReceive('rebuildOnIce')->once()->andReturnUsing(function (): int {
        DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
            'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff']);

        return 0;
    });
    $this->health->performRepair('20252026', 2, 2025020001, 'on_ice', $state['id']);
    expect($this->health->cache()->get(($this->attemptKey)())['source_signature'])->toBe($before)
        ->and(($this->evidence)()['source_signature'])->not->toBe($before);
    $this->travel(16)->minutes();
    expect(($this->admit)())->not->toBeNull();
});

it('keeps priority requests durable when a queue notification fails', function (): void {
    $health = Mockery::mock(NhlTierTwoFactHealth::class)->makePartial();
    $health->shouldReceive('cache')->andReturn(Cache::store('array'));
    $health->shouldReceive('dispatchDue')->once()->andThrow(new RuntimeException('Queue temporarily unavailable.'));
    app()->instance(NhlTierTwoFactHealth::class, $health);
    ($this->demand)();
    expect($this->monitor->fresh()->pending_games)->toHaveKey(2025020001);
});


it('still rejects stale manual findings even when an operator may override automatic suppression', function (): void {
    ($this->finishAttempt)();
    ($this->finding)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-game-imports/facts/repair', [...$this->scope,
        'checked_at' => now()->subMinute()->toIso8601String(), 'confirmed' => true])->assertConflict();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('does not use a priority or retry request to bypass required Tier One repairs', function (): void {
    ($this->finding)(extra: ['repairable' => false, 'blocked' => true]);
    $finding = $this->health->cache()->get($this->health->key('20252026', 2))['rows'][2025020001]['on_ice'];
    expect($this->health->admitRepair('20252026', 2, 'on_ice', 2025020001,
        $finding['checked_at'], $this->monitor->id))->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('does not mistake a replacement pending token for changed repair evidence', function (): void {
    ($this->finishAttempt)();
    DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', 2025020001)->update([
        'pending_token' => '44444444-4444-4444-8444-444444444444', 'changed_at' => now(),
    ]);
    expect(($this->admit)())->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('requests remaining fresh source checks after a verified repair step without another prediction request', function (): void {
    $one = app(NhlTierOneHealth::class);
    $key = $one->key('20252026', 2);
    $saved = $one->cache()->get($key);
    $saved['rows'][2025020001]['sources']['pbp']['checked_at'] = now()->subHours(3)->toIso8601String();
    $one->cache()->forever($key, $saved);
    (new NhlPregameDependencies())->published(2025020001);
    expect($this->sourceMonitor->fresh()->pending_games)->toHaveKey(2025020001)
        ->and($this->monitor->fresh()->pending_games)->toHaveKey(2025020001);
});

it('admits changed source evidence immediately after a recently completed graph repair', function (): void {
    $first = ($this->finishAttempt)();
    $this->travel(-15)->minutes();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff']);
    $next = ($this->admit)();
    expect($next['id'])->not->toBe($first['id'])->and($next['status'])->toBe('queued');
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('retains the cooldown for a recent completed repair with identical evidence', function (): void {
    $first = ($this->finishAttempt)();
    $this->travel(-15)->minutes();
    expect(($this->admit)()['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('coalesces changed source evidence behind an already queued graph repair', function (): void {
    $first = ($this->admit)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff']);
    expect(($this->admit)()['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('admits a corrected processing version before the old repair cooldown expires', function (): void {
    $first = ($this->finishAttempt)();
    $this->travel(-15)->minutes();
    $key = ($this->attemptKey)();
    $old = $this->health->cache()->get($key);
    $this->health->cache()->forever($key, [...$old, 'processing_version' => 0]);
    expect(($this->admit)()['id'])->not->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('does not bypass a recent cooldown merely because a derived counter changes', function (): void {
    $first = ($this->finishAttempt)();
    $this->travel(-15)->minutes();
    App\Models\Player::withoutEvents(fn () => App\Models\Player::create([
        'nhl_id' => 100, 'first_name' => 'Test', 'last_name' => 'Player', 'pos_type' => 'F', 'position' => 'C',
    ]));
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2025020001, 'nhl_player_id' => 100, 'nhl_team_id' => 1]);
    expect(($this->admit)()['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('retains recent cooldown protection when legacy repair proof is missing', function (): void {
    $first = ($this->finishAttempt)();
    $this->travel(-15)->minutes();
    $this->health->cache()->forget(($this->attemptKey)());
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2025020001, 'nhl_event_id' => 5,
        'period' => 1, 'seconds_in_game' => 30, 'type_desc_key' => 'faceoff']);
    expect(($this->admit)()['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('admits an active urgent prepared source independently of unrelated routine graph work', function (): void {
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    expect(($this->admit)())->not->toBeNull()
        ->and($this->health->cache()->get('nhl-tier-two-repair-slot:on_ice'))->toBe('routine-active');
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('retains the routine dataset repair limit without urgent preparation ownership', function (): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->update(['metadata' => json_encode(['urgent' => false, 'waiting_source_game_ids' => [2025020001]])]);
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    expect(($this->admit)())->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('does not borrow urgency from another prepared source game', function (): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->update(['metadata' => json_encode(['urgent' => true, 'waiting_source_game_ids' => [2025020002]])]);
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    expect(($this->admit)())->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('does not use inactive preparation to bypass routine repair limits', function (string $status, bool $stale): void {
    DB::table(NhlPreparedPredictionStorage::BUILDS)->update(['status' => $status, 'stale' => $stale]);
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    expect(($this->admit)())->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
})->with([['paused', false], ['completed', false], ['waiting', true]]);

it('retains paused monitor controls for urgent independent graph admission', function (): void {
    $this->monitor->update(['is_enabled' => false]);
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    expect(($this->admit)())->toBeNull();
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('coalesces urgent dependencies sharing the same graph while unrelated work continues', function (): void {
    $this->health->cache()->put('routine-active', ['status' => 'running', 'updated_at' => now()->toIso8601String()]);
    $this->health->cache()->put('nhl-tier-two-repair-slot:on_ice', 'routine-active');
    $first = ($this->admit)();
    expect(($this->admit)()['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});
