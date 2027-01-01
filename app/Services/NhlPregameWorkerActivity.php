<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\BuildNhlPregameContextDayBatchJob;
use App\Jobs\BuildNhlPregameContextDayJob;
use App\Jobs\BuildNhlPregameContextGameJob;
use App\Jobs\CalculateNhlPregameContextLeagueMetricsJob;
use App\Jobs\CalculateNhlPregameContextRunDayLeagueAveragesJob;
use App\Jobs\CalculateNhlPregameLeagueBatchJob;
use App\Jobs\CompareNhlPregameContextRunDayJob;
use App\Jobs\LoadNhlPregameContextRunJob;
use App\Jobs\PrepareNhlPregameContextRunJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** Best-effort shared-workspace execution telemetry; never changes queue or prediction authority. */
class NhlPregameWorkerActivity
{
    private const SOURCE_JOBS = [
        \App\Jobs\ImportBoxscoreNhlJob::class => 'Importing boxscores',
        \App\Jobs\ImportPbpNhlJob::class => 'Importing play-by-play',
        \App\Jobs\ImportShiftsNhlJob::class => 'Importing shifts',
        \App\Jobs\BuildNhlShotAttemptFactsJob::class => 'Building shot facts',
        \App\Jobs\RebuildNhlOnIceStatsJob::class => 'Rebuilding on-ice summaries',
        \App\Jobs\MakeShiftUnitsNhlJob::class => 'Building shift units',
        \App\Jobs\ConnectEventsShiftUnitsNhlJob::class => 'Linking game events',
        \App\Jobs\SumNhlGameUnitsJob::class => 'Summarizing on-ice units',
        \App\Jobs\SummarizePbpNhlJob::class => 'Summarizing play-by-play',
    ];
    private const JOBS = [
        PrepareNhlPregameContextRunJob::class => 'Preparing game selection',
        LoadNhlPregameContextRunJob::class => 'Coordinating work',
        BuildNhlPregameContextGameJob::class => 'Building game context',
        BuildNhlPregameContextDayJob::class => 'Building context',
        BuildNhlPregameContextDayBatchJob::class => 'Building context',
        CalculateNhlPregameLeagueBatchJob::class => 'Calculating league averages',
        CalculateNhlPregameContextRunDayLeagueAveragesJob::class => 'Calculating league averages',
        CalculateNhlPregameContextLeagueMetricsJob::class => 'Attaching comparisons',
        CompareNhlPregameContextRunDayJob::class => 'Attaching comparisons',
    ];

    /** @var array<int,array{key:string,member:string}> Current queue-job objects in this container scope. */
    private array $active = [];

    private const FLEET = 'nhl-pregame-worker-fleet:v1';

    /** Record an idle process heartbeat, independently of scoped pregame job observations. */
    public function looping(\Illuminate\Queue\Events\Looping $event): void
    {
        $this->observeProcess($event->connectionName, (string) $event->queue, 'idle');
    }

    /** Remove this process only; never stop or manipulate a queue worker. */
    public function stopping(\Illuminate\Queue\Events\WorkerStopping $event): void
    {
        try {
            $identity = $this->identity();
            $id = $identity['server'].':'.$identity['pid'];
            $this->redis()->del(self::FLEET.':'.hash('sha256', $id));
            $this->redis()->zrem(self::FLEET, $id);
        } catch (Throwable) {
            // Expiry remains the fallback; observability cannot prevent shutdown.
        }
    }

    /** Observe only inert process/job identity; arbitrary queue command objects stay serialized. */
    private function observeProcess(string $connection, string $queue, string $state, ?array $payload = null): void
    {
        if (config('queue.connections.'.$connection.'.driver') !== 'redis') {
            return;
        }
        try {
            $identity = $this->identity();
            $id = $identity['server'].':'.$identity['pid'];
            $redis = $this->redis();
            $key = self::FLEET.':'.hash('sha256', $id);
            $queues = array_values(array_filter(explode(',', $queue)));
            if ($state === 'busy') {
                $previous = json_decode($redis->get($key) ?: '{}', true);
                if (($previous['connection'] ?? null) === $connection && in_array($queue, $previous['queues'] ?? [], true)) {
                    $queues = $previous['queues'];
                }
            }
            sort($queues);
            $seconds = $state === 'busy' ? max(45, min(7200, (int) ($payload['timeout'] ?? 300)) + 30) : 45;
            $job = $payload['data']['commandName'] ?? null;
            $job = is_string($job) && strlen($job) <= 240 && preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/D', $job) ? $job : null;
            $taskId = null;
            $buildId = null;
            $trendId = $trendGeneration = null;
            if (in_array($job, [\App\Jobs\WorkNhlPregameWorkstreamTaskJob::class, \App\Jobs\BuildNhlPreparedPredictionInputsJob::class,
                \App\Jobs\BuildNhlPlayerPregameTrendsJob::class], true)
                && is_string($payload['data']['command'] ?? null) && strlen($payload['data']['command']) <= 262144) {
                $decoded = @unserialize($payload['data']['command'], ['allowed_classes' => false, 'max_depth' => 32]);
                $properties = (array) $decoded;
                $taskId = ($properties['__PHP_Incomplete_Class_Name'] ?? null) === $job
                    && is_int($properties['taskId'] ?? null) && $properties['taskId'] > 0 ? $properties['taskId'] : null;
                $buildId = ($properties['__PHP_Incomplete_Class_Name'] ?? null) === $job
                    && is_int($properties['buildId'] ?? null) && $properties['buildId'] > 0 ? $properties['buildId'] : null;
                if ($job === \App\Jobs\BuildNhlPlayerPregameTrendsJob::class && ($properties['__PHP_Incomplete_Class_Name'] ?? null) === $job
                    && is_int($properties['id'] ?? null) && $properties['id'] > 0
                    && is_int($properties['generation'] ?? null) && $properties['generation'] > 0) {
                    $trendId = $properties['id'];
                    $trendGeneration = $properties['generation'];
                }
            }
            $record = ['id' => $id, ...$identity, 'connection' => $connection, 'queues' => $queues,
                'queue' => $queue, 'state' => $state, 'job' => is_string($job) ? class_basename($job) : null,
                'job_id' => $payload['uuid'] ?? null, 'task_id' => $taskId,
                ...($buildId === null ? [] : ['prepared_build_id' => $buildId]),
                ...($trendId === null ? [] : ['player_trend_id' => $trendId, 'player_trend_generation' => $trendGeneration]),
                'started_at' => $state === 'busy' ? now()->toIso8601String() : null,
                'observed_at' => now()->toIso8601String(), 'expires_at' => now()->addSeconds($seconds)->toIso8601String()];
            $redis->setex($key, $seconds, json_encode($record, JSON_THROW_ON_ERROR));
            $redis->zadd(self::FLEET, now()->timestamp + $seconds, $id);
            $redis->expire(self::FLEET, 7200);
        } catch (Throwable) {
            // Never change a business job's execution because telemetry is unavailable.
        }
    }

    /** Observe queue execution before handle/middleware; command objects are never instantiated. */
    public function started(JobProcessing $event): void
    {
        if ($event->connectionName !== 'sync') {
            try {
                $this->observeProcess($event->connectionName, (string) $event->job->getQueue(), 'busy', $event->job->payload());
            } catch (Throwable) {
                // Fleet observations are optional, including malformed job metadata.
            }
        }
        if ($event->connectionName === 'sync' || isset($this->active[spl_object_id($event->job)])) {
            return;
        }
        try {
            $payload = $event->job->payload();
            $name = $payload['data']['commandName'] ?? null;
            $command = $payload['data']['command'] ?? null;
            if (! is_string($name) || (! isset(self::JOBS[$name]) && ! isset(self::SOURCE_JOBS[$name])) || ! is_string($command) || strlen($command) > 262144) {
                return;
            }
            // Disallow all classes, including the queued job: no wakeup, model restoration or arbitrary code.
            $decoded = @unserialize($command, ['allowed_classes' => false, 'max_depth' => 32]);
            if (! $decoded instanceof \__PHP_Incomplete_Class) {
                return;
            }
            $properties = (array) $decoded;
            if (($properties['__PHP_Incomplete_Class_Name'] ?? null) === $name && isset(self::SOURCE_JOBS[$name])) {
                $this->sourceStarted($event, $payload, $properties, $name);

                return;
            }
            if (($properties['__PHP_Incomplete_Class_Name'] ?? null) !== $name
                || ! is_int($properties['runId'] ?? null) || $properties['runId'] <= 0) {
                return;
            }
            $modelIds = app(NhlSatPregameWorkspace::class)->observedModelIds();
            if ($modelIds === []) {
                return;
            }
            $run = NhlPregameContextRun::query()->whereIn('model_run_id', $modelIds)
                ->whereKey($properties['runId'])->first(['id', 'model_run_id']);
            if ($run === null) {
                return;
            }
            $dayId = is_int($properties['runDayId'] ?? null) ? $properties['runDayId'] : null;
            $gameId = is_int($properties['gameId'] ?? null) ? $properties['gameId'] : null;
            $date = $dayId === null ? null : DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)
                ->where('id', $dayId)->value('game_date');
            if ($date === null && $gameId !== null) {
                $date = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
                    ->where('nhl_game_id', $gameId)->value('game_date');
            }
            if ($date === null && is_string($properties['gameDate'] ?? null)
                && preg_match('/^\d{4}-\d{2}-\d{2}$/', $properties['gameDate']) === 1) {
                $date = $properties['gameDate'];
            }
            $identity = $this->identity();
            $timeout = is_numeric($payload['timeout'] ?? null) ? max(1, min(3600, (int) $payload['timeout'])) : 300;
            $record = ['job_id' => (string) ($payload['uuid'] ?? $event->job->getJobId() ?? 'unknown'),
                'run_id' => (int) $run->id, 'task' => self::JOBS[$name], 'job' => class_basename($name),
                'game_id' => $gameId, 'game_date' => $date, 'server' => $identity['server'], 'pid' => $identity['pid'],
                'connection' => $event->connectionName, 'queue' => (string) $event->job->getQueue(),
                'attempt' => $event->job->attempts(), 'started_at' => now()->toIso8601String(),
                'deadline_at' => now()->addSeconds($timeout + 30)->toIso8601String()];
            $member = json_encode($record, JSON_THROW_ON_ERROR);
            $key = $this->key((int) $run->model_run_id);
            // Store cleanup ownership before writing, so a partial Redis failure can still be cleaned up.
            $this->active[spl_object_id($event->job)] = compact('key', 'member');
            $redis = $this->redis();
            $redis->zadd($key, now()->timestamp + $timeout + 30, $member);
            $redis->expire($key, 7200);
        } catch (Throwable) {
            // Observability must never fail/release/retry the business job or leak serialized inputs.
        }
    }

    /** Remove precisely this execution on success, release, exception or final failure. */
    public function finished(JobProcessed|JobExceptionOccurred|JobFailed $event): void
    {
        try {
            $identity = $this->identity();
            $record = json_decode($this->redis()->get(self::FLEET.':'.hash('sha256', $identity['server'].':'.$identity['pid'])) ?: '{}', true);
            if (($record['state'] ?? null) === 'busy' && ($record['job_id'] ?? null) !== null
                && $record['job_id'] === ($event->job->payload()['uuid'] ?? null)) {
                $this->observeProcess($event->connectionName, implode(',', $record['queues']), 'idle');
            }
        } catch (Throwable) {
            // Failure callbacks outside a registered worker never create idle capacity.
        }
        $id = spl_object_id($event->job);
        $record = $this->active[$id] ?? null;
        unset($this->active[$id]);
        if ($record === null) {
            return;
        }
        try {
            $this->redis()->zrem($record['key'], $record['member']);
        } catch (Throwable) {
            // Deadline pruning remains the backstop when a worker dies or Redis is unavailable.
        }
    }

    /** Read bounded shared execution evidence without consulting Horizon's private HTTP API. */
    public function snapshot(NhlModelRun $model): array
    {
        $empty = ['available' => false, 'workers' => [], 'truncated' => false, 'observed_at' => now()->toIso8601String()];
        if (! in_array((int) $model->id, app(NhlSatPregameWorkspace::class)->observedModelIds(), true)) {
            return $empty;
        }
        try {
            $redis = $this->redis();
            $key = $this->key((int) $model->id);
            $redis->zremrangebyscore($key, '-inf', now()->timestamp - 120);
            $members = $redis->zrange($key, 0, 200);
            $workers = [];
            foreach (array_slice($members, 0, 200) as $member) {
                try {
                    $record = json_decode($member, true, 32, JSON_THROW_ON_ERROR);
                } catch (Throwable) {
                    continue;
                }
                if (! is_array($record) || ! is_int($record['run_id'] ?? null) || ! is_string($record['deadline_at'] ?? null)) {
                    continue;
                }
                $record['state'] = \Carbon\CarbonImmutable::parse($record['deadline_at'])->isPast() ? 'unconfirmed' : 'running';
                $record['pool'] = match ($record['job'] ?? null) {
                    'CalculateNhlPregameLeagueBatchJob', 'CalculateNhlPregameContextRunDayLeagueAveragesJob' => 'league',
                    'BuildNhlPregameContextGameJob', 'BuildNhlPregameContextDayJob', 'BuildNhlPregameContextDayBatchJob',
                    'CalculateNhlPregameContextLeagueMetricsJob', 'CompareNhlPregameContextRunDayJob' => 'context',
                    default => 'coordination',
                };
                $record['work_progress'] = null;
                $workers[] = $record;
            }
            $workers = $this->withProgress($workers);

            return ['available' => true, 'workers' => $workers, 'truncated' => count($members) > 200,
                'observed_at' => now()->toIso8601String()];
        } catch (Throwable) {
            return $empty;
        }
    }

    /** Observe allowlisted import jobs without instantiating their commands or changing their admission. */
    private function sourceStarted(JobProcessing $event, array $payload, array $properties, string $name): void
    {
        $gameId = $properties['gameId'] ?? $properties['nhlGameId'] ?? null;
        if (! is_int($gameId) || $gameId <= 0) {
            return;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(['game_date']);
        if ($game === null) {
            return;
        }
        $identity = $this->identity();
        $timeout = is_numeric($payload['timeout'] ?? null) ? max(1, min(3600, (int) $payload['timeout'])) : 600;
        $record = ['job_id' => (string) ($payload['uuid'] ?? $event->job->getJobId() ?? 'unknown'),
            'run_id' => is_int($properties['runId'] ?? null) ? $properties['runId'] : 0,
            'task' => self::SOURCE_JOBS[$name], 'job' => class_basename($name), 'game_id' => $gameId, 'game_date' => $game->game_date,
            'server' => $identity['server'], 'pid' => $identity['pid'], 'connection' => $event->connectionName,
            'queue' => (string) $event->job->getQueue(), 'attempt' => $event->job->attempts(),
            'started_at' => now()->toIso8601String(), 'deadline_at' => now()->addSeconds($timeout + 30)->toIso8601String()];
        $member = json_encode($record, JSON_THROW_ON_ERROR);
        $key = 'nhl-pregame-worker-activity:sources';
        $this->active[spl_object_id($event->job)] = compact('key', 'member');
        $redis = $this->redis();
        $redis->zadd($key, now()->timestamp + $timeout + 30, $member);
        $redis->expire($key, 7200);
    }

    /** Read bounded import observations in the shared game scope; absence of telemetry stays unavailable. */
    public function sourceSnapshot(): array
    {
        $empty = ['available' => false, 'workers' => [], 'truncated' => false, 'observed_at' => now()->toIso8601String()];
        try {
            $redis = $this->redis();
            $key = 'nhl-pregame-worker-activity:sources';
            $redis->zremrangebyscore($key, '-inf', now()->timestamp - 120);
            $members = $redis->zrange($key, 0, 200);
            $records = [];
            foreach (array_slice($members, 0, 200) as $member) {
                try {
                    $record = json_decode($member, true, 32, JSON_THROW_ON_ERROR);
                    if (is_array($record) && is_int($record['game_id'] ?? null) && is_string($record['deadline_at'] ?? null)) {
                        $record['state'] = \Carbon\CarbonImmutable::parse($record['deadline_at'])->isPast() ? 'unconfirmed' : 'running';
                        $record['pool'] = 'sources';
                        $record['work_progress'] = null;
                        $records[] = $record;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
            $ids = app(NhlSatPregameWorkspace::class)->observedGameIds(array_column($records, 'game_id'));

            return ['available' => true, 'workers' => array_values(array_filter($records, fn ($row): bool => in_array($row['game_id'], $ids, true))),
                'truncated' => count($members) > 200, 'observed_at' => now()->toIso8601String()];
        } catch (Throwable) {
            return $empty;
        }
    }

    /** Attach bounded read-only checkpoints; missing progress never hides a known execution. */
    private function withProgress(array $workers): array
    {
        $dated = collect($workers)->filter(fn (array $worker): bool => $worker['state'] === 'running' && ! empty($worker['game_date']))
            ->unique(fn (array $worker): string => $worker['run_id'].':'.$worker['game_date']);
        if ($dated->isEmpty()) {
            return $workers;
        }
        try {
            $days = DB::table('nhl_pregame_context_run_days')
                ->where(function ($query) use ($dated): void {
                    foreach ($dated as $worker) {
                        $query->orWhere(fn ($pair) => $pair->where('run_id', $worker['run_id'])->where('game_date', $worker['game_date']));
                    }
                })
                ->get(['run_id', 'game_date', 'game_count', 'completed_games', 'blocked_games',
                    'league_cursor', 'league_entity_cursor'])
                ->keyBy(fn (object $day): string => $day->run_id.':'.$day->game_date);
            foreach ($workers as &$worker) {
                $day = $days->get($worker['run_id'].':'.($worker['game_date'] ?? ''));
                if ($day === null || $worker['state'] !== 'running') {
                    continue;
                }
                if ($worker['pool'] === 'context' && (int) $day->game_count > 0) {
                    $total = (int) $day->game_count;
                    $done = min($total, (int) $day->completed_games + (int) $day->blocked_games);
                    $worker['work_progress'] = ['completed' => $done, 'total' => $total,
                        'percent' => round(100 * $done / $total, 1), 'label' => $done.' / '.$total.' games processed on this date'];
                } elseif ($worker['pool'] === 'league') {
                    $cursor = (int) $day->league_entity_cursor;
                    $worker['work_progress'] = ['completed_populations' => (int) $day->league_cursor,
                        'entity_cursor' => $cursor === PHP_INT_MAX ? null : $cursor,
                        'finalizing' => $cursor === PHP_INT_MAX, 'percent' => null,
                        'label' => $day->league_cursor.' league populations completed · '
                            .($cursor === PHP_INT_MAX ? 'finalizing metric groups' : 'reading peer histories')];
                }
            }
            unset($worker);
        } catch (Throwable) {
            // A checkpoint read is optional; execution identity remains available.
        }

        return $workers;
    }

    /** A shared queue Redis connection makes activity visible across application and worker hosts. */
    protected function redis(): mixed
    {
        return Redis::connection(config('queue.connections.redis.connection', 'default'));
    }

    /** Narrow deterministic seam; record only hostname and PID, never command lines or environment. */
    protected function identity(): array
    {
        return ['server' => gethostname() ?: 'unknown', 'pid' => getmypid() ?: 0];
    }

    /** Read live Horizon capacity and bounded process observations without reading queued commands.
     * @param array<int,array<string,mixed>> $contextWorkers Existing scoped task progress, not a second calculation.
     */
    public function fleet(array $contextWorkers = []): array
    {
        $result = ['available' => false, 'capacity' => null, 'busy' => null, 'idle' => null, 'unknown' => null,
            'paused' => null, 'workers' => [], 'queues' => [], 'truncated' => false, 'observed_at' => now()->toIso8601String()];
        try {
            $supervisors = $this->supervisors();
            $pools = [];
            foreach (array_slice($supervisors, 0, 200) as $supervisor) {
                foreach ((array) $supervisor->processes as $key => $count) {
                    [$connection, $queue] = array_pad(explode(':', $key, 2), 2, '');
                    $queues = array_values(array_filter(explode(',', $queue)));
                    sort($queues);
                    $key = $connection.':'.implode(',', $queues);
                    $pools[$key] ??= ['key' => $key, 'connection' => $connection, 'queues' => $queues,
                        'capacity' => 0, 'paused' => 0, 'busy' => 0, 'idle' => 0];
                    $pools[$key]['capacity'] += max(0, (int) $count);
                    $pools[$key]['paused'] += $supervisor->status === 'paused' ? max(0, (int) $count) : 0;
                }
            }
            $redis = $this->redis();
            $redis->zremrangebyscore(self::FLEET, '-inf', now()->timestamp);
            $ids = $redis->zrange(self::FLEET, 0, 300);
            $workers = [];
            $keys = array_map(fn ($id): string => self::FLEET.':'.hash('sha256', $id), array_slice($ids, 0, 300));
            foreach ($keys === [] ? [] : $redis->mget($keys) as $value) {
                $worker = json_decode($value ?: '{}', true);
                if (! is_array($worker) || ! is_string($worker['server'] ?? null) || ! is_int($worker['pid'] ?? null)
                    || ! is_array($worker['queues'] ?? null) || ! in_array($worker['state'] ?? null, ['busy', 'idle'], true)
                    || ! isset($worker['expires_at']) || \Carbon\CarbonImmutable::parse($worker['expires_at'])->isPast()) {
                    continue;
                }
                $key = ($worker['connection'] ?? '').':'.implode(',', $worker['queues'] ?? []);
                if (! isset($pools[$key])) {
                    continue;
                }
                $pools[$key][$worker['state']]++;
                $detail = collect($contextWorkers)->first(fn ($row): bool => $worker['state'] === 'busy'
                    && ($row['server'] ?? null) === $worker['server'] && (int) ($row['pid'] ?? 0) === (int) $worker['pid']
                    && (($worker['job_id'] !== null && ($row['job_id'] ?? null) === $worker['job_id'])
                        || $worker['task_id'] !== null && (int) ($row['task_id'] ?? 0) === $worker['task_id']));
                $workers[] = [...$worker, 'task' => $detail['task'] ?? ($worker['job'] ? trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $worker['job']))
                    : ($worker['state'] === 'idle' ? 'Waiting for work' : 'Job details unavailable')),
                    'tier' => match (true) {
                        in_array($worker['job'], ['MonitorNhlTierOneSourceJob', 'AssessNhlTierOneSourcesJob', 'RepairNhlTierOneSourceJob',
                            'ImportBoxscoreNhlJob', 'ImportPbpNhlJob', 'ImportShiftsNhlJob'], true) => 1,
                        in_array($worker['job'], ['CheckNhlTierTwoFactsJob', 'RepairNhlTierTwoFactsJob', 'BuildNhlShotAttemptFactsJob',
                            'RebuildNhlOnIceStatsJob', 'MakeShiftUnitsNhlJob', 'ConnectEventsShiftUnitsNhlJob', 'SumNhlGameUnitsJob', 'SummarizePbpNhlJob'], true) => 2,
                        $detail !== null || in_array($worker['job'], ['WorkNhlPregameWorkstreamTaskJob', 'CoordinateNhlPregameWorkstreamsJob',
                            'BuildNhlPreparedPredictionInputsJob', 'QueueNhlPreparedPredictionInputsJob',
                            'BuildNhlPlayerPregameTrendsJob', 'QueueNhlPlayerPregameTrendsJob'], true) => 3,
                        default => null,
                    },
                    'game_id' => $detail['game_id'] ?? null, 'game_date' => $detail['game_date'] ?? null,
                    'pool' => $detail['pool'] ?? null, 'work_progress' => $detail['work_progress'] ?? null];
            }
            foreach ($pools as &$pool) {
                $pool['unknown'] = max(0, $pool['capacity'] - $pool['busy'] - $pool['idle']);
                $pool['reconciling'] = $pool['busy'] + $pool['idle'] > $pool['capacity'];
                $pool['ready'] = $pool['delayed'] = $pool['reserved'] = null;
                try {
                    $depth = $this->queueDepth($pool['connection'], $pool['queues']);
                    $pool = [...$pool, ...$depth];
                } catch (Throwable) {
                    // Unavailable queue depth never means an empty queue.
                }
            }
            unset($pool);
            $counts = collect($pools);
            $capacityKnown = count($supervisors) <= 200;
            return [...$result, 'available' => true, 'capacity' => $capacityKnown ? (int) $counts->sum('capacity') : null,
                'busy' => (int) $counts->sum('busy'), 'idle' => (int) $counts->sum('idle'),
                'unknown' => $capacityKnown ? (int) $counts->sum('unknown') : null,
                'paused' => $capacityKnown ? (int) $counts->sum('paused') : null,
                'reconciling' => $counts->contains(fn ($pool): bool => $pool['reconciling']),
                'workers' => collect($workers)->sortBy(fn ($worker): string => ($worker['state'] === 'busy' ? '0:' : '1:').$worker['id'])->values()->all(),
                'queues' => array_values($pools), 'truncated' => count($ids) > 300 || count($supervisors) > 200];
        } catch (Throwable) {
            return $result;
        }
    }

    /** Horizon's public repository supplies live process counts rather than configured maximums. */
    protected function supervisors(): array
    {
        return app(\Laravel\Horizon\Contracts\SupervisorRepository::class)->all();
    }

    /** Read ready/delayed/reserved counts only; reserved jobs are not proof of execution. */
    protected function queueDepth(string $connection, array $queues): array
    {
        $queue = app('queue')->connection($connection);
        if (! $queue instanceof \Illuminate\Queue\RedisQueue) {
            throw new \RuntimeException('Unsupported queue driver.');
        }
        $redis = $queue->getConnection();
        $depth = ['ready' => 0, 'delayed' => 0, 'reserved' => 0];
        foreach ($queues as $name) {
            $key = $queue->getQueue($name);
            $depth['ready'] += (int) $redis->llen($key);
            $depth['delayed'] += (int) $redis->zcard($key.':delayed');
            $depth['reserved'] += (int) $redis->zcard($key.':reserved');
        }
        return $depth;
    }

    /** Keep operational telemetry separate from queue reservation keys and pregame data. */
    private function key(int $modelId): string
    {
        return 'nhl-pregame-worker-activity:model:'.$modelId;
    }
}
