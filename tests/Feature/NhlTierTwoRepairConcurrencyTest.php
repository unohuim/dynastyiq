<?php

declare(strict_types=1);

use App\Jobs\RepairNhlTierTwoFactsJob;
use App\Models\NhlTierTwoFactMonitor;
use App\Services\NhlTierTwoFactHealth;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-30T12:00:00Z'));
    Http::preventStrayRequests();
    Bus::fake();
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $sequence = 0;
    Str::createUuidsUsing(function () use (&$sequence) {
        return \Ramsey\Uuid\Uuid::fromString(sprintf('33333333-3333-4333-8333-%012d', ++$sequence));
    });
    $cache = new class(Cache::store('array')->getStore()) extends \Illuminate\Cache\Repository
    {
        /** Test contention once without sleeping against the deliberately frozen clock. */
        public function __call($method, $parameters)
        {
            $result = parent::__call($method, $parameters);
            if ($method !== 'lock') {
                return $result;
            }

            return new class($result)
            {
                /** Retain the real array-store lock and its ownership semantics. */
                public function __construct(private readonly \Illuminate\Contracts\Cache\Lock $lock) {}

                /** Fail deterministically on contention; production keeps its existing wait policy. */
                public function block(int $seconds, callable $callback): mixed
                {
                    if (! $this->lock->get()) {
                        throw new \Illuminate\Contracts\Cache\LockTimeoutException();
                    }
                    try {
                        return $callback();
                    } finally {
                        $this->lock->release();
                    }
                }
            };
        }
    };
    $this->health = new class($cache) extends NhlTierTwoFactHealth
    {
        /** Keep admission evidence and middleware locks in the same local array store. */
        public function __construct(private readonly Repository $testCache) {}

        /** Use local locks without external cache or provider access. */
        public function cache(): Repository
        {
            return $this->testCache;
        }
    };
    $this->checkedAt = now()->toIso8601String();
    $this->finding = function (int $game, string $fact = 'on_ice', string $season = '20262027', bool $repairable = true): void {
        $key = $this->health->key($season, 2);
        $saved = $this->health->cache()->get($key, ['rows' => []]);
        $saved['rows'][$game][$fact] = ['game_id' => $game, 'checked_at' => $this->checkedAt,
            'coverage' => 'partial', 'quality' => 'fail', 'repairable' => $repairable];
        $this->health->cache()->forever($key, $saved);
    };
    $this->admit = fn (int $game, string $fact = 'on_ice', ?int $monitor = null, string $season = '20262027') =>
        $this->health->admitRepair($season, 2, $fact, $game, $this->checkedAt, $monitor);
    $this->job = fn (int $game, string $fact = 'on_ice', string $season = '20262027') =>
        new RepairNhlTierTwoFactsJob($season, 2, $game, $fact, 'fixture-repair');
    $this->through = fn (RepairNhlTierTwoFactsJob $job, callable $next) =>
        app(Pipeline::class)->send($job)->through($job->middleware())->then($next);
    $this->monitor = fn (string $fact = 'on_ice', string $season = '20262027', bool $enabled = true) =>
        NhlTierTwoFactMonitor::create(['fact_type' => $fact, 'season_id' => $season, 'game_type' => 2,
            'is_enabled' => $enabled, 'status' => 'queued']);
});

afterEach(function (): void {
    Str::createUuidsNormally();
    $this->travelBack();
});

it('executes repairs for different games while the first game remains locked', function (): void {
    $entered = [];
    ($this->through)(($this->job)(2026020001), function () use (&$entered): void {
        $entered[] = 1;
        ($this->through)(($this->job)(2026020002), function () use (&$entered): void { $entered[] = 2; });
        $entered[] = 3;
    });
    expect($entered)->toBe([1, 2, 3]);
});

it('does not make a previous season wait for another game in the same dataset', function (): void {
    $entered = false;
    ($this->through)(($this->job)(2026020001), function () use (&$entered): void {
        ($this->through)(($this->job)(2025020001, 'on_ice', '20252026'), function () use (&$entered): void { $entered = true; });
    });
    expect($entered)->toBeTrue();
});

it('allows independent shot and on-ice game repairs to overlap', function (): void {
    $entered = false;
    ($this->through)(($this->job)(2026020001, 'shot_facts'), function () use (&$entered): void {
        ($this->through)(($this->job)(2026020002), function () use (&$entered): void { $entered = true; });
    });
    expect($entered)->toBeTrue();
});

it('releases a duplicate repair for the same game without entering its builder', function (): void {
    $duplicate = ($this->job)(2026020001);
    $queue = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queue->shouldReceive('release')->once()->with(5);
    $duplicate->setJob($queue);
    $entered = false;
    ($this->through)(($this->job)(2026020001), function () use ($duplicate, &$entered): void {
        ($this->through)($duplicate, function () use (&$entered): void { $entered = true; });
    });
    expect($entered)->toBeFalse();
});

it('keeps related unit and on-ice repairs exclusive within one game', function (): void {
    $entered = false;
    ($this->through)(($this->job)(2026020001), function () use (&$entered): void {
        ($this->through)(($this->job)(2026020001, 'units'), function () use (&$entered): void { $entered = true; });
    });
    expect($entered)->toBeFalse();
});

it('keeps shot and on-ice repairs exclusive within one game', function (): void {
    $entered = false;
    ($this->through)(($this->job)(2026020001, 'shot_facts'), function () use (&$entered): void {
        ($this->through)(($this->job)(2026020001), function () use (&$entered): void { $entered = true; });
    });
    expect($entered)->toBeFalse();
});

it('preserves the shared canonical game import exclusion', function (): void {
    $job = ($this->job)(2026020001);
    $importGuard = (new \Illuminate\Queue\Middleware\WithoutOverlapping('nhl-game-import:2026020001'))->shared();
    $lock = Cache::lock($importGuard->getLockKey(new \stdClass()), 720);
    expect($lock->get())->toBeTrue();
    $entered = false;
    try {
        ($this->through)($job, function () use (&$entered): void { $entered = true; });
    } finally {
        $lock->release();
    }
    expect($entered)->toBeFalse();
});

it('allows a later repair after the same game finishes', function (): void {
    $entered = 0;
    foreach ([1, 2] as $_) {
        ($this->through)(($this->job)(2026020001), function () use (&$entered): void { $entered++; });
    }
    expect($entered)->toBe(2);
});

it('releases game ownership when the repair throws', function (): void {
    expect(fn () => ($this->through)(($this->job)(2026020001), fn () => throw new RuntimeException('fixture')))
        ->toThrow(RuntimeException::class, 'fixture');
    $entered = false;
    ($this->through)(($this->job)(2026020001), function () use (&$entered): void { $entered = true; });
    expect($entered)->toBeTrue();
});

it('admits a manual repair while the automatic dataset admission slot is locked', function (): void {
    ($this->finding)(2026020001);
    $lock = Cache::lock('nhl-tier-two-repair-admit:on_ice', 15);
    expect($lock->get())->toBeTrue();
    try {
        $state = ($this->admit)(2026020001);
        expect($state['status'])->toBe('queued');
    } finally {
        $lock->release();
    }
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('admits a different game while another games admission is locked', function (): void {
    ($this->finding)(2026020002);
    $lock = Cache::lock('nhl-tier-two-repair-admit:game:2026020001', 15);
    expect($lock->get())->toBeTrue();
    try {
        expect(($this->admit)(2026020002)['game_id'])->toBe(2026020002);
    } finally {
        $lock->release();
    }
});

it('retains separate queued repair identities for separate games', function (): void {
    ($this->finding)(2026020001);
    ($this->finding)(2026020002);
    $first = ($this->admit)(2026020001);
    $second = ($this->admit)(2026020002);
    expect($first['id'])->not->toBe($second['id'])
        ->and($this->health->repairState(2026020001, 'on_ice')['id'])->toBe($first['id'])
        ->and($this->health->repairState(2026020002, 'on_ice')['id'])->toBe($second['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 2);
});

it('coalesces repeated same-game submissions into one queued repair', function (): void {
    ($this->finding)(2026020001);
    $first = ($this->admit)(2026020001);
    expect(($this->admit)(2026020001)['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('coalesces related graph datasets for the same game', function (): void {
    ($this->finding)(2026020001);
    ($this->finding)(2026020001, 'units');
    $first = ($this->admit)(2026020001);
    expect(($this->admit)(2026020001, 'units')['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('keeps a failed same-game attempt within its existing cooldown', function (): void {
    ($this->finding)(2026020001);
    $first = ($this->admit)(2026020001);
    $this->health->repairFailed(2026020001, 'on_ice', $first['id'], 'fixture failure');
    $second = ($this->admit)(2026020001);
    expect($second['id'])->toBe($first['id'])->and($second['status'])->toBe('failed');
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('preserves automatic in-flight capacity across different games and seasons', function (): void {
    ($this->finding)(2026020001);
    ($this->finding)(2025020001, 'on_ice', '20252026');
    $firstMonitor = ($this->monitor)();
    $secondMonitor = ($this->monitor)('on_ice', '20252026');
    expect(($this->admit)(2026020001, 'on_ice', $firstMonitor->id)['status'])->toBe('queued')
        ->and(($this->admit)(2025020001, 'on_ice', $secondMonitor->id, '20252026'))->toBeNull();
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('does not admit new automatic work for a paused monitor', function (): void {
    ($this->finding)(2026020001);
    $monitor = ($this->monitor)('on_ice', '20262027', false);
    expect(($this->admit)(2026020001, 'on_ice', $monitor->id))->toBeNull();
    Bus::assertNothingDispatched();
});

it('rejects stale manual findings before queueing any repair', function (): void {
    ($this->finding)(2026020001);
    expect(fn () => $this->health->admitRepair('20262027', 2, 'on_ice', 2026020001, '2026-12-29T12:00:00+00:00'))
        ->toThrow(HttpException::class);
    Bus::assertNothingDispatched();
});

it('rejects missing findings before queueing any repair', function (): void {
    expect(fn () => ($this->admit)(2026020001))->toThrow(HttpException::class);
    Bus::assertNothingDispatched();
});

it('keeps unrepairable prerequisite failures out of the repair queue', function (): void {
    ($this->finding)(2026020001, 'on_ice', '20262027', false);
    expect(fn () => ($this->admit)(2026020001))->toThrow(HttpException::class);
    Bus::assertNothingDispatched();
});


it('uses the same admission exclusion for manual and automatic requests for one game', function (bool $automatic): void {
    ($this->finding)(2026020001);
    $monitor = $automatic ? ($this->monitor)() : null;
    $lock = Cache::lock('nhl-tier-two-repair-admit:game:2026020001', 15);
    expect($lock->get())->toBeTrue();
    try {
        expect(fn () => ($this->admit)(2026020001, 'on_ice', $monitor?->id))
            ->toThrow(\Illuminate\Contracts\Cache\LockTimeoutException::class);
        Bus::assertNothingDispatched();
    } finally {
        $lock->release();
    }
    expect(($this->admit)(2026020001, 'on_ice', $monitor?->id)['status'])->toBe('queued');
})->with([false, true]);
