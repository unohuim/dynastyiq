<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPregameContextDayBatchJob;
use App\Jobs\BuildNhlPregameContextGameJob;
use App\Jobs\CalculateNhlPregameContextLeagueMetricsJob;
use App\Jobs\CalculateNhlPregameLeagueBatchJob;
use App\Jobs\PrepareNhlPregameContextRunJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlPregameWorkerActivity;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/** A serialized canary must stay inert when reading queue metadata. */
class NhlPregameActivitySerializationCanary
{
    public function __wakeup(): void
    {
        throw new RuntimeException('Queue metadata must not execute serialized objects.');
    }
}

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-26 16:00:00 UTC'));
    $this->withoutVite();
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array', 'nhl-pregame.health_cache_store' => 'array', 'nhl-pregame.workspace_model_name' => 'Sep2026']);
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->pilot = NhlModelRun::create(['run_key' => 'activity-pilot', 'name' => 'Sep2026', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'status' => 'complete', 'train_season_ids' => ['20242025'], 'target_season_id' => '20252026']);
    $this->run = NhlPregameContextRun::create(['model_run_id' => $this->pilot->id, 'action' => 'backfill',
        'status' => 'running', 'season_ids' => ['20252026']]);
    $this->redis = new class
    {
        public array $sets = [];
        public array $expiries = [];
        public array $values = [];
        public bool $failWrite = false;
        public bool $failRead = false;
        public bool $failDelete = false;

        public function setex(string $key, int $seconds, string $value): void
        {
            if ($this->failWrite) {
                throw new RuntimeException('Redis unavailable');
            }
            $this->values[$key] = $value;
        }

        public function get(string $key): string|false
        {
            if ($this->failRead) {
                throw new RuntimeException('Redis unavailable');
            }
            return $this->values[$key] ?? false;
        }

        public function mget(array $keys): array
        {
            return array_map(fn ($key) => $this->get($key), $keys);
        }

        public function del(string $key): void
        {
            unset($this->values[$key]);
        }

        public function zadd(string $key, int $score, string $member): void
        {
            if ($this->failWrite) {
                throw new RuntimeException('Redis unavailable');
            }
            $this->sets[$key][$member] = $score;
        }

        public function expire(string $key, int $seconds): void
        {
            $this->expiries[$key] = $seconds;
        }

        public function zrem(string $key, string $member): void
        {
            if ($this->failDelete) {
                throw new RuntimeException('Redis unavailable');
            }
            unset($this->sets[$key][$member]);
        }

        public function zremrangebyscore(string $key, string $minimum, int $maximum): void
        {
            if ($this->failRead) {
                throw new RuntimeException('Redis unavailable');
            }
            foreach ($this->sets[$key] ?? [] as $member => $score) {
                if ($score <= $maximum) {
                    unset($this->sets[$key][$member]);
                }
            }
        }

        public function zrange(string $key, int $from, int $through): array
        {
            if ($this->failRead) {
                throw new RuntimeException('Redis unavailable');
            }
            $set = $this->sets[$key] ?? [];
            asort($set);

            return array_slice(array_keys($set), $from, $through - $from + 1);
        }
    };
    $this->tracker = Mockery::mock(NhlPregameWorkerActivity::class)->makePartial()->shouldAllowMockingProtectedMethods();
    $this->tracker->shouldReceive('redis')->byDefault()->andReturn($this->redis);
    $this->tracker->shouldReceive('identity')->byDefault()->andReturn(['server' => 'queue-one', 'pid' => 42]);
    $this->tracker->shouldReceive('supervisors')->byDefault()->andReturn([]);
    $this->tracker->shouldReceive('queueDepth')->byDefault()->andReturn(['ready' => 0, 'delayed' => 0, 'reserved' => 0]);
    $this->fleetCapacity = function (int $count = 2, string $status = 'running', string $queues = 'projections'): void {
        $this->tracker->shouldReceive('supervisors')->andReturn([(object) [
            'name' => 'queue-one:supervisor', 'status' => $status, 'processes' => ['redis:'.$queues => $count],
        ]]);
    };
    app()->instance(NhlPregameWorkerActivity::class, $this->tracker);
    $this->makeJob = function (?object $command = null, array $extra = [], int $attempt = 1): Job {
        $command ??= new PrepareNhlPregameContextRunJob($this->run->id);
        $payload = array_replace_recursive(['uuid' => 'fixture-job', 'timeout' => 60,
            'data' => ['commandName' => $command::class, 'command' => serialize($command)]], $extra);
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('payload')->andReturn($payload);
        $job->shouldReceive('getQueue')->andReturn('projections');
        $job->shouldReceive('getJobId')->andReturn('fixture-reservation');
        $job->shouldReceive('attempts')->andReturn($attempt);

        return $job;
    };
    $this->start = function (?Job $job = null): Job {
        $job ??= ($this->makeJob)();
        $this->tracker->started(new JobProcessing('redis', $job));

        return $job;
    };
    $this->snapshot = fn (): array => $this->tracker->snapshot($this->pilot);
    $this->sourceGame = function (int $id = 2025020001, string $season = '20252026'): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => $season, 'game_type' => 2, 'game_date' => '2025-10-10',
            'game_dow' => 'Fri', 'game_month' => 'Oct', 'game_state' => 'FINAL', 'start_time_utc' => '2025-10-10 23:00:00', 'home_team_id' => 1, 'away_team_id' => 2]);
    };
    $this->day = DB::table('nhl_pregame_context_run_days')->insertGetId([
        'run_id' => $this->run->id, 'game_date' => '2025-10-10',
    ]);
});

afterEach(function (): void {
    Http::assertNothingSent();
    $this->travelBack();
});

it('uses live Horizon process counts rather than configured maximums for fleet capacity', function (): void {
    ($this->fleetCapacity)(2);
    config(['horizon.defaults.supervisor-projections.maxProcesses' => 99]);
    $fleet = $this->tracker->fleet();
    expect($fleet['capacity'])->toBe(2)->and($fleet['idle'])->toBe(0)->and($fleet['unknown'])->toBe(2);
});

it('records an idle process independently of task allocation', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $fleet = $this->tracker->fleet();
    expect($fleet['idle'])->toBe(1)->and($fleet['busy'])->toBe(0)->and($fleet['unknown'])->toBe(1)
        ->and($fleet['workers'][0]['pid'])->toBe(42)->and($fleet['workers'][0]['task'])->toBe('Waiting for work');
});

it('shows other feature jobs occupying a shared queue without restoring their commands', function (): void {
    ($this->fleetCapacity)();
    ($this->start)(($this->makeJob)(new NhlPregameActivitySerializationCanary(),
        ['data' => ['commandName' => 'App\\Jobs\\RunNhlGamePredictionJob']]));
    $fleet = $this->tracker->fleet();
    expect($fleet['busy'])->toBe(1)->and($fleet['workers'][0]['job'])->toBe('RunNhlGamePredictionJob');
    expect(json_encode($fleet))->not->toContain('command', 'serialized');
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('changes the same process from busy to idle when its own job finishes', function (): void {
    ($this->fleetCapacity)();
    $job = ($this->start)();
    expect($this->tracker->fleet()['busy'])->toBe(1);
    $this->tracker->finished(new JobProcessed('redis', $job));
    $fleet = $this->tracker->fleet();
    expect($fleet['busy'])->toBe(0)->and($fleet['idle'])->toBe(1)->and($fleet['workers'])->toHaveCount(1);
});

it('does not create idle capacity from a failure callback outside a registered worker', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->finished(new JobFailed('redis', ($this->makeJob)(), new RuntimeException('Fixture')));
    expect($this->tracker->fleet()['idle'])->toBe(0)->and($this->tracker->fleet()['unknown'])->toBe(2);
});

it('expires an idle observation rather than assuming a dead process is free', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $this->travel(46)->seconds();
    $fleet = $this->tracker->fleet();
    expect($fleet['idle'])->toBe(0)->and($fleet['unknown'])->toBe(2)->and($fleet['workers'])->toBe([]);
});

it('retains a busy observation for its job timeout rather than the idle heartbeat duration', function (): void {
    ($this->fleetCapacity)();
    ($this->start)();
    $this->travel(46)->seconds();
    expect($this->tracker->fleet()['busy'])->toBe(1);
    $this->travel(45)->seconds();
    expect($this->tracker->fleet()['busy'])->toBe(0);
});

it('removes only the stopping process from fleet observations', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $this->tracker->shouldReceive('identity')->andReturn(['server' => 'queue-one', 'pid' => 43]);
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $this->tracker->stopping(new \Illuminate\Queue\Events\WorkerStopping());
    $fleet = $this->tracker->fleet();
    expect($fleet['workers'])->toHaveCount(1)->and($fleet['workers'][0]['pid'])->toBe(42);
});

it('preserves multi queue process assignment across busy and idle transitions', function (): void {
    ($this->fleetCapacity)(2, 'running', 'default,projections');
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'default,projections'));
    $job = ($this->start)();
    expect($this->tracker->fleet()['workers'][0]['queues'])->toBe(['default', 'projections']);
    $this->tracker->finished(new JobProcessed('redis', $job));
    expect($this->tracker->fleet()['workers'][0]['queues'])->toBe(['default', 'projections']);
});

it('keeps paused supervisor capacity separate from observed idle process counts', function (): void {
    ($this->fleetCapacity)(2, 'paused');
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $fleet = $this->tracker->fleet();
    expect($fleet['paused'])->toBe(2)->and($fleet['idle'])->toBe(1);
});

it('never counts reserved queue jobs as executing processes', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->shouldReceive('queueDepth')->andReturn(['ready' => 5, 'delayed' => 7, 'reserved' => 99]);
    ($this->start)();
    $fleet = $this->tracker->fleet();
    expect($fleet['busy'])->toBe(1)->and($fleet['queues'][0]['ready'])->toBe(5)
        ->and($fleet['queues'][0]['reserved'])->toBe(99);
});

it('attaches only matching execution progress to a busy fleet process', function (): void {
    ($this->fleetCapacity)();
    ($this->start)();
    $fleet = $this->tracker->fleet([['server' => 'queue-one', 'pid' => 42, 'job_id' => 'fixture-job',
        'game_id' => 2025020001, 'game_date' => '2025-10-10', 'pool' => 'context', 'task' => 'Building game context',
        'work_progress' => ['label' => '3 / 5 games']]]);
    expect($fleet['workers'][0]['game_id'])->toBe(2025020001)
        ->and($fleet['workers'][0]['work_progress']['label'])->toBe('3 / 5 games')
        ->and($fleet['workers'][0]['tier'])->toBe(3);
});

it('withholds progress belonging to a previous job on the same process', function (): void {
    ($this->fleetCapacity)();
    ($this->start)();
    $fleet = $this->tracker->fleet([['server' => 'queue-one', 'pid' => 42, 'job_id' => 'old-job',
        'game_id' => 2025029999, 'work_progress' => ['label' => 'Old progress']]]);
    expect($fleet['workers'][0]['game_id'])->toBeNull()->and($fleet['workers'][0]['work_progress'])->toBeNull();
});

it('matches workstream task identity without exposing its execution claim', function (): void {
    ($this->fleetCapacity)();
    ($this->start)(($this->makeJob)(new \App\Jobs\WorkNhlPregameWorkstreamTaskJob(7, 'private-worker-claim')));
    $fleet = $this->tracker->fleet([['server' => 'queue-one', 'pid' => 42, 'job_id' => 'workstream-task-7',
        'task_id' => 7, 'game_id' => 2025020001, 'task' => 'Preparing repaired game values', 'pool' => 'league']]);
    expect($fleet['workers'][0]['game_id'])->toBe(2025020001)->and($fleet['workers'][0]['task_id'])->toBe(7);
    expect(json_encode($fleet))->not->toContain('private-worker-claim', 'claimToken');
});

it('does not mark a different current job idle when an older failure callback arrives', function (): void {
    ($this->fleetCapacity)();
    ($this->start)(($this->makeJob)(null, ['uuid' => 'current-job']));
    $this->tracker->finished(new JobFailed('redis', ($this->makeJob)(null, ['uuid' => 'old-job']), new RuntimeException('Old failure')));
    $fleet = $this->tracker->fleet();
    expect($fleet['busy'])->toBe(1)->and($fleet['workers'][0]['job_id'])->toBe('current-job');
});

it('retains capacity and execution when queue depth is unavailable', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->shouldReceive('queueDepth')->andThrow(new RuntimeException('Depth unavailable'));
    ($this->start)();
    $fleet = $this->tracker->fleet();
    expect($fleet['available'])->toBeTrue()->and($fleet['capacity'])->toBe(2)
        ->and($fleet['queues'][0]['ready'])->toBeNull()->and($fleet['busy'])->toBe(1);
});

it('keeps fleet counts unknown when shared process telemetry cannot be read', function (): void {
    ($this->fleetCapacity)();
    $this->redis->failRead = true;
    $fleet = $this->tracker->fleet();
    expect($fleet['available'])->toBeFalse()->and($fleet['capacity'])->toBeNull()->and($fleet['idle'])->toBeNull();
});

it('marks supervisor and process count disagreement explicitly during reconciliation', function (): void {
    ($this->fleetCapacity)(0);
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    expect($this->tracker->fleet()['reconciling'])->toBeTrue();
});

it('publishes fleet metadata through the authorized activity read without dispatching work', function (): void {
    ($this->fleetCapacity)();
    $admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    Event::dispatch(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    $this->actingAs($admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('worker_fleet.capacity', 2)->assertJsonPath('worker_fleet.idle', 1)
        ->assertJsonPath('worker_fleet.workers.0.server', 'queue-one');
    Bus::assertNothingDispatched();
});

it('bounds fleet process details without treating omitted processes as idle', function (): void {
    ($this->fleetCapacity)(400);
    $pid = 1000;
    $this->tracker->shouldReceive('identity')->andReturnUsing(function () use (&$pid): array {
        return ['server' => 'queue-one', 'pid' => $pid];
    });
    foreach (range(1, 305) as $index) {
        $pid = 1000 + $index;
        $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    }
    $fleet = $this->tracker->fleet();
    expect($fleet['workers'])->toHaveCount(300)->and($fleet['truncated'])->toBeTrue()
        ->and($fleet['idle'])->toBe(300)->and($fleet['unknown'])->toBe(100);
});

it('keeps fleet writes best effort when shared telemetry is unavailable', function (): void {
    ($this->fleetCapacity)();
    $this->redis->failWrite = true;
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('redis', 'projections'));
    ($this->start)();
    expect($this->tracker->fleet()['unknown'])->toBe(2);
});

it('withholds global capacity rather than presenting a truncated supervisor subset as all workers', function (): void {
    $this->tracker->shouldReceive('supervisors')->andReturn(array_fill(0, 201, (object) [
        'name' => 'queue-supervisor', 'status' => 'running', 'processes' => ['redis:projections' => 1],
    ]));
    $fleet = $this->tracker->fleet();
    expect($fleet['capacity'])->toBeNull()->and($fleet['unknown'])->toBeNull()->and($fleet['truncated'])->toBeTrue();
});

it('does not register synchronous executions as queue worker capacity', function (): void {
    ($this->fleetCapacity)();
    $this->tracker->looping(new \Illuminate\Queue\Events\Looping('sync', 'default'));
    $this->tracker->started(new JobProcessing('sync', ($this->makeJob)()));
    expect($this->tracker->fleet()['workers'])->toBe([]);
});

it('records an actual preparation execution with worker identity and queue', function (): void {
    ($this->start)();
    $worker = ($this->snapshot)()['workers'][0];
    expect($worker['task'])->toBe('Preparing game selection')->and($worker['server'])->toBe('queue-one')
        ->and($worker['pid'])->toBe(42)->and($worker['queue'])->toBe('projections')
        ->and($worker['run_id'])->toBe($this->run->id)->and($worker['state'])->toBe('running');
});

it('associates league executions with their owning date', function (): void {
    ($this->start)(($this->makeJob)(new CalculateNhlPregameLeagueBatchJob($this->run->id, $this->day)));
    expect(($this->snapshot)()['workers'][0]['game_date'])->toBe('2025-10-10');
});

it('recognizes context continuation jobs', function (): void {
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day)));
    expect(($this->snapshot)()['workers'][0]['task'])->toBe('Building context');
});

it('reports individual game identifiers when present', function (): void {
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $this->run->id, 'nhl_game_id' => 2025020001,
        'game_date' => '2025-10-10', 'sequence' => 1]);
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextGameJob($this->run->id, 2025020001)));
    expect(($this->snapshot)()['workers'][0]['game_id'])->toBe(2025020001)
        ->and(($this->snapshot)()['workers'][0]['game_date'])->toBe('2025-10-10');
});

it('reads legacy comparison date metadata without instantiating the command', function (): void {
    ($this->start)(($this->makeJob)(new CalculateNhlPregameContextLeagueMetricsJob($this->run->id, '2025-10-10')));
    expect(($this->snapshot)()['workers'][0]['task'])->toBe('Attaching comparisons');
});

it('ignores unrelated queue jobs', function (): void {
    ($this->start)(($this->makeJob)(extra: ['data' => ['commandName' => 'App\\Jobs\\SomethingElse']]));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('does not label synchronous execution as a queue worker', function (): void {
    $this->tracker->started(new JobProcessing('sync', ($this->makeJob)()));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('ignores unrelated production model executions', function (): void {
    $other = $this->pilot->replicate();
    $other->run_key = 'production';
    $other->name = 'unrelated_v3';
    $other->save();
    $this->run->update(['model_run_id' => $other->id]);
    ($this->start)();
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('ignores missing run identities', function (): void {
    ($this->start)(($this->makeJob)(new PrepareNhlPregameContextRunJob(999999)));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('does not guess a pilot when its selection is ambiguous', function (): void {
    $other = $this->pilot->replicate();
    $other->run_key = 'another-pilot';
    $other->save();
    ($this->start)();
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('ignores malformed serialized metadata', function (): void {
    ($this->start)(($this->makeJob)(extra: ['data' => ['command' => 'broken']]));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('rejects command metadata whose serialized class disagrees with its declared class', function (): void {
    ($this->start)(($this->makeJob)(extra: ['data' => ['command' => serialize(new stdClass())]]));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('bounds serialized metadata before decoding it', function (): void {
    ($this->start)(($this->makeJob)(extra: ['data' => ['command' => str_repeat('x', 262145)]]));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('never executes wakeup hooks from nested serialized objects', function (): void {
    $class = PrepareNhlPregameContextRunJob::class;
    $command = 'O:'.strlen($class).':"'.$class.'":2:{s:5:"runId";i:'.$this->run->id.';s:5:"extra";'
        .serialize(new NhlPregameActivitySerializationCanary()).'}';
    ($this->start)(($this->makeJob)(extra: ['data' => ['command' => $command]]));
    expect(($this->snapshot)()['workers'])->toHaveCount(1);
});

it('requires an integer run identity rather than casting arbitrary properties', function (): void {
    $class = PrepareNhlPregameContextRunJob::class;
    $command = 'O:'.strlen($class).':"'.$class.'":1:{s:5:"runId";s:1:"1";}';
    ($this->start)(($this->makeJob)(extra: ['data' => ['command' => $command]]));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('removes the execution after successful processing', function (): void {
    $job = ($this->start)();
    $this->tracker->finished(new JobProcessed('redis', $job));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('removes the execution when processing throws', function (): void {
    $job = ($this->start)();
    $this->tracker->finished(new JobExceptionOccurred('redis', $job, new RuntimeException('Failure')));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('removes the execution on terminal job failure', function (): void {
    $job = ($this->start)();
    $this->tracker->finished(new JobFailed('redis', $job, new RuntimeException('Failure')));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('makes repeated completion notifications harmless', function (): void {
    $job = ($this->start)();
    $this->tracker->finished(new JobProcessed('redis', $job));
    $this->tracker->finished(new JobProcessed('redis', $job));
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('does not double count duplicate start notifications for the same job object', function (): void {
    $job = ($this->start)();
    ($this->start)($job);
    expect(($this->snapshot)()['workers'])->toHaveCount(1);
});

it('keeps a newer attempt visible when an older attempt completes', function (): void {
    $old = ($this->start)();
    $new = ($this->start)(($this->makeJob)(attempt: 2));
    $this->tracker->finished(new JobProcessed('redis', $old));
    expect(($this->snapshot)()['workers'])->toHaveCount(1)
        ->and(($this->snapshot)()['workers'][0]['attempt'])->toBe(2);
});

it('keeps different worker processes distinct even for the same queue job identity', function (): void {
    $old = ($this->start)();
    $this->tracker->shouldReceive('identity')->andReturn(['server' => 'queue-two', 'pid' => 81]);
    ($this->start)(($this->makeJob)());
    $this->tracker->finished(new JobProcessed('redis', $old));
    expect(($this->snapshot)()['workers'][0]['server'])->toBe('queue-two');
});

it('marks a lost execution unconfirmed after its deadline', function (): void {
    ($this->start)();
    $this->travel(91)->seconds();
    expect(($this->snapshot)()['workers'][0]['state'])->toBe('unconfirmed');
});

it('prunes dead execution records after the bounded uncertainty period', function (): void {
    ($this->start)();
    $this->travel(211)->seconds();
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('bounds the worker payload and exposes truncation', function (): void {
    ($this->start)();
    $record = ($this->snapshot)()['workers'][0];
    $key = 'nhl-pregame-worker-activity:model:'.$this->pilot->id;
    for ($index = 0; $index < 205; $index++) {
        $this->redis->zadd($key, now()->timestamp + 90, json_encode([...$record, 'job_id' => 'extra-'.$index]));
    }
    expect(($this->snapshot)()['workers'])->toHaveCount(200)->and(($this->snapshot)()['truncated'])->toBeTrue();
});

it('never fails the business job when telemetry writes fail', function (): void {
    $this->redis->failWrite = true;
    ($this->start)();
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('reports unavailable telemetry without failing a workspace read', function (): void {
    $this->redis->failRead = true;
    expect(($this->snapshot)()['available'])->toBeFalse();
});

it('recovers from failed completion cleanup through expiry', function (): void {
    $job = ($this->start)();
    $this->redis->failDelete = true;
    $this->tracker->finished(new JobProcessed('redis', $job));
    $this->travel(211)->seconds();
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('omits serialized inputs and claim secrets from activity records', function (): void {
    $job = ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day, 'private-claim-token')));
    $encoded = json_encode(($this->snapshot)());
    expect($encoded)->not->toContain('private-claim-token')->not->toContain('commandName')->not->toContain('serialized');
});

it('observes real provider lifecycle registration and serves the same execution through admin HTTP', function (): void {
    $admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    $job = ($this->makeJob)();
    Event::dispatch(new JobProcessing('redis', $job));
    expect(($this->snapshot)()['workers'])->toHaveCount(1);
    $this->actingAs($admin)->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Admin/SatModels/Index',
        'X-Inertia-Partial-Data' => 'pregameActivity'])->get('/admin/nhl-sat-models')->assertOk()
        ->assertJsonPath('props.pregameActivity.worker_activity.workers.0.pid', 42)
        ->assertJsonPath('props.pregameActivity.worker_activity.workers.0.task', 'Preparing game selection');
    Event::dispatch(new JobProcessed('redis', $job));
    expect(($this->snapshot)()['workers'])->toBe([]);
    Bus::assertNothingDispatched();
});

it('classifies preparation executions as coordination rather than data calculation', function (): void {
    ($this->start)();
    expect(($this->snapshot)()['workers'][0]['pool'])->toBe('coordination')
        ->and(($this->snapshot)()['workers'][0]['work_progress'])->toBeNull();
});

it('exposes league checkpoints without manufacturing a percentage or peer count', function (): void {
    DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->update(['league_cursor' => 2, 'league_entity_cursor' => 8470001]);
    ($this->start)(($this->makeJob)(new CalculateNhlPregameLeagueBatchJob($this->run->id, $this->day)));
    $worker = ($this->snapshot)()['workers'][0];
    expect($worker['pool'])->toBe('league')->and($worker['work_progress']['percent'])->toBeNull()
        ->and($worker['work_progress']['completed_populations'])->toBe(2)
        ->and($worker['work_progress']['entity_cursor'])->toBe(8470001)
        ->and($worker['work_progress'])->not->toHaveKey('peers_processed');
});

it('identifies league finalization without presenting its sentinel as a sample count', function (): void {
    DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->update(['league_entity_cursor' => PHP_INT_MAX]);
    ($this->start)(($this->makeJob)(new CalculateNhlPregameLeagueBatchJob($this->run->id, $this->day)));
    $progress = ($this->snapshot)()['workers'][0]['work_progress'];
    expect($progress['finalizing'])->toBeTrue()->and($progress['entity_cursor'])->toBeNull()
        ->and($progress['label'])->toContain('finalizing metric groups');
});

it('reports committed context date progress including explicitly excluded games', function (): void {
    DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->update(['game_count' => 5,
        'completed_games' => 2, 'blocked_games' => 1]);
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day)));
    $worker = ($this->snapshot)()['workers'][0];
    expect($worker['pool'])->toBe('context')->and($worker['work_progress']['completed'])->toBe(3)
        ->and($worker['work_progress']['total'])->toBe(5)->and($worker['work_progress']['percent'])->toBe(60.0);
});

it('retains observed executions when no matching date checkpoint exists', function (): void {
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, 999999)));
    expect(($this->snapshot)()['workers'])->toHaveCount(1)
        ->and(($this->snapshot)()['workers'][0]['work_progress'])->toBeNull();
});

it('keeps execution identity available when optional checkpoint reads fail', function (): void {
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day)));
    DB::partialMock()->shouldReceive('table')->with('nhl_pregame_context_run_days')
        ->andThrow(new RuntimeException('Checkpoint read unavailable'));
    $snapshot = ($this->snapshot)();
    expect($snapshot['available'])->toBeTrue()->and($snapshot['workers'])->toHaveCount(1)
        ->and($snapshot['workers'][0]['pid'])->toBe(42)->and($snapshot['workers'][0]['work_progress'])->toBeNull();
});

it('never changes durable checkpoint counters when inspecting worker progress', function (): void {
    $before = DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->first();
    ($this->start)(($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day)));
    ($this->snapshot)();
    expect((array) DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->first())->toBe((array) $before);
});

it('does not attach live progress to an unconfirmed execution', function (): void {
    ($this->start)(($this->makeJob)(new CalculateNhlPregameLeagueBatchJob($this->run->id, $this->day)));
    $this->travel(91)->seconds();
    expect(($this->snapshot)()['workers'][0]['work_progress'])->toBeNull();
});

it('serves committed date progress for an observed execution through authorized HTTP', function (): void {
    $admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    DB::table('nhl_pregame_context_run_days')->where('id', $this->day)->update(['game_count' => 5, 'completed_games' => 3]);
    $job = ($this->makeJob)(new BuildNhlPregameContextDayBatchJob($this->run->id, $this->day));
    Event::dispatch(new JobProcessing('redis', $job));
    expect(($this->snapshot)()['workers'])->toHaveCount(1);
    $this->assertDatabaseHas('nhl_pregame_context_run_days', ['id' => $this->day, 'game_count' => 5, 'completed_games' => 3]);
    $this->actingAs($admin)->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Admin/SatModels/Index',
        'X-Inertia-Partial-Data' => 'pregameActivity'])->get('/admin/nhl-sat-models')->assertOk()
        ->assertJsonPath('props.pregameActivity.worker_activity.workers.0.pool', 'context')
        ->assertJsonPath('props.pregameActivity.worker_activity.workers.0.work_progress.percent', 60);
    Bus::assertNothingDispatched();
});

it('observes the explicitly configured supplemental context source without mixing its workers into the base', function (): void {
    $other = $this->pilot->replicate();
    $other->run_key = 'shared-supplement';
    $other->name = 'sat_v2';
    $other->save();
    $this->run->update(['model_run_id' => $other->id]);
    ($this->start)();
    expect($this->tracker->snapshot($other)['workers'])->toHaveCount(1);
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('observes a scoped source import separately from pregame context workers', function (): void {
    ($this->sourceGame)();
    ($this->start)(($this->makeJob)(new \App\Jobs\ImportPbpNhlJob(2025020001)));
    $source = $this->tracker->sourceSnapshot();
    expect($source['available'])->toBeTrue();
    expect($source['workers'])->toHaveCount(1);
    expect($source['workers'][0])->toMatchArray(['game_id' => 2025020001, 'task' => 'Importing play-by-play', 'pool' => 'sources', 'state' => 'running']);
    expect(($this->snapshot)()['workers'])->toBe([]);
});

it('filters unrelated source seasons from shared source worker observations', function (): void {
    ($this->sourceGame)(2030020001, '20302031');
    ($this->start)(($this->makeJob)(new \App\Jobs\ImportPbpNhlJob(2030020001)));
    expect($this->tracker->sourceSnapshot()['workers'])->toBe([]);
});

it('cleans up exactly the finished source import observation', function (): void {
    ($this->sourceGame)();
    $job = ($this->start)(($this->makeJob)(new \App\Jobs\ImportPbpNhlJob(2025020001)));
    $this->tracker->finished(new JobProcessed('redis', $job));
    expect($this->tracker->sourceSnapshot()['workers'])->toBe([]);
});

it('reports unavailable source telemetry without failing the business job', function (): void {
    ($this->sourceGame)();
    $this->redis->failWrite = true;
    ($this->start)(($this->makeJob)(new \App\Jobs\ImportPbpNhlJob(2025020001)));
    $this->redis->failRead = true;
    expect($this->tracker->sourceSnapshot()['available'])->toBeFalse();
    Bus::assertNothingDispatched();
});

it('downgrades a past deadline source observation before expiry cleanup', function (): void {
    ($this->sourceGame)();
    ($this->start)(($this->makeJob)(new \App\Jobs\ImportPbpNhlJob(2025020001)));
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-26 16:02:00 UTC'));
    expect($this->tracker->sourceSnapshot()['workers'][0]['state'])->toBe('unconfirmed');
});

it('handles the alternate game identity property on on-ice rebuild jobs', function (): void {
    ($this->sourceGame)();
    ($this->start)(($this->makeJob)(new \App\Jobs\RebuildNhlOnIceStatsJob(2025020001)));
    expect($this->tracker->sourceSnapshot()['workers'][0]['game_id'])->toBe(2025020001);
});
