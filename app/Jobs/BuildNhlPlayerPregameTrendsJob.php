<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPlayerPregameTrends;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** One player/game extension; failed optional work never changes prediction state. */
class BuildNhlPlayerPregameTrendsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;
    public int $uniqueFor = 120;

    /** Fence an independently replaceable optional calculation. */
    public function __construct(public int $id, public int $generation)
    {
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** A replacement cannot be suppressed by an older delivery's uniqueness lock. */
    public function uniqueId(): string
    {
        return $this->id.':'.$this->generation;
    }

    /** Calculate outside the short publication lock, then reconcile the fact feed. */
    public function handle(NhlPlayerPregameTrends $trends): void
    {
        try {
            $trends->build($this->id, $this->generation);
            $trends->publishGameFor($this->id);
        } finally {
            $trends->dispatchPending();
        }
    }

    /** Preserve earlier payloads and record only this generation's failure. */
    public function failed(?Throwable $exception): void
    {
        app(NhlPlayerPregameTrends::class)->failed($this->id, $this->generation, $exception?->getMessage() ?? 'Trend worker failed.');
        app(NhlPlayerPregameTrends::class)->dispatchPending();
    }
}
