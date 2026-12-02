<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlTierOneHealth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Check ten imported games per delivery, retaining a resumable cache checkpoint. */
class AssessNhlTierOneSourcesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Share the existing ingestion queue without changing its worker allocation. */
    public function __construct(public string $season, public int $gameType, public string $assessmentId)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Release between natural pages rather than holding a worker for a season. */
    public function handle(NhlTierOneHealth $health): void
    {
        if (! $health->advance($this->season, $this->gameType, $this->assessmentId)) {
            $this->release(1);
        }
    }

    /** Persist an actionable failure while retaining previous published figures. */
    public function failed(?Throwable $error): void
    {
        app(NhlTierOneHealth::class)->failed($this->season, $this->gameType, $this->assessmentId);
    }

    /** Identify source assessment independently of context maintenance. */
    public function tags(): array
    {
        return ['nhl-tier-one-health', 'season:'.$this->season, 'assessment:'.$this->assessmentId];
    }
}
