<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlTierTwoFactHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Rebuild and verify only one game's selected derived graph. */
class RepairNhlTierTwoFactsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Capture the repair identity so older deliveries cannot overwrite newer work. */
    public function __construct(
        public string $season,
        public int $gameType,
        public int $gameId,
        public string $factType,
        public string $repairId,
    ) {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Canonical imports and other Tier 2 repairs retain exclusive ownership of the game. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('nhl-game-import:'.$this->gameId))->shared()->releaseAfter(5)->expireAfter(720),
            (new WithoutOverlapping('nhl-tier-two-repair:'.$this->factType))->shared()->releaseAfter(5)->expireAfter(720)];
    }

    /** Admission and enabled state are rechecked by the domain service. */
    public function handle(NhlTierTwoFactHealth $health): void
    {
        $health->performRepair($this->season, $this->gameType, $this->gameId, $this->factType, $this->repairId);
    }

    /** Retain actionable failed state and the retry cooldown. */
    public function failed(?Throwable $error): void
    {
        app(NhlTierTwoFactHealth::class)->repairFailed($this->gameId, $this->factType, $this->repairId,
            $error?->getMessage() ?? 'Tier 2 repair failed. Inspect its job in Horizon.');
    }

    /** Identify the dataset and game in Horizon. */
    public function tags(): array
    {
        return ['nhl-tier-two-repair', 'game:'.$this->gameId, 'facts:'.$this->factType];
    }
}
