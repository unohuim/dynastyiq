<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlDashboardTrendCards;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Project saved facts one game per delivery without occupying a web request or preparing sports data. */
final class RefreshNhlDashboardTrendsJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 30;
    public bool $failOnTimeout = true;
    public int $uniqueFor = 0;

    /** Keep optional public presentation on existing asynchronous leaderboard capacity. */
    public function __construct(public string $date)
    {
        $this->onConnection('redis');
        $this->onQueue('leaderboard');
    }

    /** Coalesce slate-wide refreshes across windows, directions and releases. */
    public function uniqueId(): string
    {
        return 'nhl-home-saved-trends:'.$this->date;
    }

    /** Serialize only this disposable presentation projection. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(1)->expireAfter(60)];
    }

    /** Preserve committed game pages and revisit only changed scopes. */
    public function handle(NhlDashboardTrendCards $cards): void
    {
        if (! $cards->advance($this->date)) {
            $this->release(0);
        }
    }

    /** A presentation failure retains the last successful dated snapshot. */
    public function failed(?\Throwable $error): void
    {
        app(NhlDashboardTrendCards::class)->failed($this->date);
    }
}
