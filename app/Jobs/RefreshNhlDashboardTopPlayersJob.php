<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlDashboardPayload;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Prepare homepage cards off-request, advancing one completed game's expectations per delivery. */
final class RefreshNhlDashboardTopPlayersJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 30;
    public bool $failOnTimeout = true;
    public int $backoff = 10;
    public int $uniqueFor = 0;

    /** Force asynchronous Horizon delivery even when a caller uses the sync queue connection. */
    public function __construct(public string $date, public array $filters)
    {
        $this->onConnection('redis');
        $this->onQueue('leaderboard');
    }

    /** A filter/slate has one publisher, including while the same job releases between pages. */
    public function uniqueId(): string
    {
        return 'nhl-home-top-players:'.$this->date.':'.hash('sha256', json_encode($this->filters));
    }

    /** Serialize deliveries without blocking the web request or another public filter population. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(1)->expireAfter(60)];
    }

    /** Retain the owning job and saved cursor until the complete bundle is published. */
    public function handle(NhlDashboardPayload $payload): void
    {
        if (! $payload->advanceTopPlayersPreparation($this->date, $this->filters)) {
            $this->release(0);
        }
    }

    /** Failed refreshes leave the last successful bundle intact and visible. */
    public function failed(?Throwable $exception): void
    {
        app(NhlDashboardPayload::class)->failTopPlayersPreparation($this->date, $this->filters);
    }
}
