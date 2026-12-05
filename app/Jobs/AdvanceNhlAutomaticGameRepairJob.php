<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPregameSourceRepairs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Select or follow one source/fact repair without running transformations in the coordinator. */
class AdvanceNhlAutomaticGameRepairJob implements ShouldQueue
{
    use \App\Jobs\Concerns\ControlsNhlGameImportRun;
    use Queueable;

    public int $timeout = 90;
    public int $tries = 0;
    public int $maxExceptions = 1;
    public bool $failOnTimeout = true;
    public int $checkCycle = 0;

    /** Bind orchestration to the existing repair ledger and immutable import generation. */
    public function __construct(public int $runId)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
        $this->captureRunGeneration();
        $this->checkCycle = (int) data_get(\App\Models\NhlGameImportRun::find($runId)?->payload, 'game_repair.check_cycle', 0);
    }

    /** Only one coordinator may admit a source/fact job for this game at a time. */
    public function middleware(): array
    {
        $gameId = data_get(\App\Models\NhlGameImportRun::find($this->runId)?->payload, 'pregame_repair_game_id', 0);

        return [(new WithoutOverlapping('nhl-game-import:'.$gameId))->shared()->releaseAfter(5)->expireAfter(120)];
    }

    /** Waiting yields to the source/fact job; completion triggers fresh verification. */
    public function handle(NhlPregameSourceRepairs $repairs): void
    {
        if ($this->canReportRunFailure() && $repairs->advanceAutomaticRepair($this->runId, $this->runGeneration, $this->checkCycle)) {
            $this->release(10);
        }
    }

    /** Leave the last findings available when automatic admission fails. */
    public function failed(?Throwable $error): void
    {
        if ($this->canReportRunFailure()) {
            app(NhlPregameSourceRepairs::class)->automaticRepairFailed($this->runId, $this->runGeneration, $this->checkCycle);
        }
    }

    /** Identify this coordinator separately from source imports and fact builders in Horizon. */
    public function tags(): array
    {
        return ['nhl-game-repair', 'run:'.$this->runId];
    }
}
