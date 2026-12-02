<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlTierOneHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Explicit source-only recovery uses canonical importers and the shared game lock. */
class RepairNhlTierOneSourceJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Keep repair identity immutable across retries and overlapping requests. */
    public function __construct(
        public string $season,
        public int $gameType,
        public int $gameId,
        public string $source,
        public string $repairId,
    ) {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Use exactly the same exclusion key as canonical imports and live PBP. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('nhl-game-import:'.$this->gameId))->shared()->releaseAfter(5)->expireAfter(720)];
    }

    /** Only an explicitly admitted source repair may invoke an importer. */
    public function handle(NhlTierOneHealth $health): void
    {
        $health->performRepair($this->season, $this->gameType, $this->gameId, $this->source, $this->repairId);
    }

    /** Retain a visible retryable error without pretending imports succeeded. */
    public function failed(?Throwable $error): void
    {
        app(NhlTierOneHealth::class)->repairFailed($this->gameId, $this->repairId);
    }

    /** Show the exact game and source in Horizon. */
    public function tags(): array
    {
        return ['nhl-tier-one-repair', 'game:'.$this->gameId, 'source:'.$this->source];
    }
}
