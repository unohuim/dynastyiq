<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NhlModelRun;
use App\Services\NhlSatPregameWorkspace;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Check saved evidence in bounded deliveries while retaining the last published health summary. */
class RefreshNhlSatPregameHealthJob implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 180;
    public int $uniqueFor = 3600;
    public bool $failOnTimeout = true;

    /** The existing projections pool executes this read-only historical audit. */
    public function __construct(public int $modelRunId, public ?string $scopeKey = null)
    {
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** Coalesce scheduler, maintenance and explicit refresh triggers per model. */
    public function uniqueId(): string
    {
        return $this->scopeKey ?? 'sat-pregame-health:'.$this->modelRunId;
    }

    /** Keep the audit identifiable in Horizon without treating it as a context-build worker. */
    public function tags(): array
    {
        return ['sat-pregame-health', 'model:'.$this->modelRunId];
    }

    /** Use the same shared cache store as the published snapshots. */
    public function uniqueVia(): \Illuminate\Contracts\Cache\Repository
    {
        return app(NhlSatPregameWorkspace::class)->healthCache();
    }

    /** Release after each page so a long audit does not occupy one worker delivery. */
    public function handle(NhlSatPregameWorkspace $workspace): void
    {
        $model = NhlModelRun::find($this->modelRunId);
        if ($model !== null && $this->scopeKey !== null && $this->scopeKey !== $workspace->healthKey($model)) {
            return;
        }
        if ($model !== null && ! $workspace->advanceHealthRefresh($model)) {
            $this->release(1);
        }
    }

    /** A failed audit must never evict a previously usable summary. */
    public function failed(?Throwable $exception): void
    {
        $model = NhlModelRun::find($this->modelRunId);
        if ($model !== null) {
            $workspace = app(NhlSatPregameWorkspace::class);
            if ($this->scopeKey === null || $this->scopeKey === $workspace->healthKey($model)) {
                $workspace->healthRefreshFailed($model);
            }
        }
    }
}
