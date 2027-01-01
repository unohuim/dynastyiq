<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlGameVerificationSchedules;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** One game per delivery, serialized with imports, live reconciliation and repairs. */
class RefreshNhlGameCorrectionsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Queue only a game identity and its fenced claim. */
    public function __construct(public int $gameId, public string $token)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Use the existing shared import exclusion key. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('nhl-game-import:'.$this->gameId))->shared()->releaseAfter(5)->expireAfter(720)];
    }

    /** Recheck ownership and source controls before any provider access. */
    public function handle(NhlGameVerificationSchedules $schedules): void
    {
        $schedules->refresh($this->gameId, $this->token);
    }

    /** Leave the next attempt to the shared scheduler. */
    public function failed(?Throwable $exception): void
    {
        app(NhlGameVerificationSchedules::class)->failed($this->gameId, $this->token);
    }
}
