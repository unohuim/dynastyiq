<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlTierOneMonitoring;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Check bounded source pages, releasing between pages and honoring durable pause controls. */
class MonitorNhlTierOneSourceJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;

    /** Existing ingestion workers execute monitoring without new worker provisioning. */
    public function __construct(public int $monitorId, public string $token)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
    }

    /** Release after the current page; enabled idle monitors wait for the scheduler. */
    public function handle(NhlTierOneMonitoring $monitoring): void
    {
        if ($monitoring->work($this->monitorId, $this->token)) {
            $this->release(1);
        }
    }

    /** Retain the checkpoint and expose a useful error before automatic retry. */
    public function failed(?Throwable $error): void
    {
        app(NhlTierOneMonitoring::class)->failed($this->monitorId, $this->token);
    }

    /** Keep execution discoverable in Horizon without loading the monitor. */
    public function tags(): array
    {
        return ['nhl-tier-one-monitor', 'monitor:'.$this->monitorId];
    }
}
