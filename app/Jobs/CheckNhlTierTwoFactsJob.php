<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlTierTwoFactHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Verify one game before yielding to the shared ingestion queue. */
class CheckNhlTierTwoFactsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Retain an immutable operational claim, separate from model builds. */
    public function __construct(public int $monitorId, public string $token)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** A released continuation retains the same fencing token and committed cursor. */
    public function handle(NhlTierTwoFactHealth $health): void
    {
        if ($health->work($this->monitorId, $this->token)) {
            $this->release(1);
        }
    }

    /** Preserve evidence and expose failure without reviving superseded work. */
    public function failed(?Throwable $error): void
    {
        app(NhlTierTwoFactHealth::class)->failed($this->monitorId, $this->token,
            'Tier 2 check failed. Inspect Horizon for the job error; enabled checking will retry.');
    }

    /** Make operational work recognizable in Horizon. */
    public function tags(): array
    {
        return ['nhl-tier-two-check', 'monitor:'.$this->monitorId];
    }
}
