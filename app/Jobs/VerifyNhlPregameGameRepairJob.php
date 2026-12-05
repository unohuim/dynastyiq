<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPregameSourceRepairs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

/** Check one requested game's dataset after its canonical Full import has committed. */
class VerifyNhlPregameGameRepairJob implements ShouldQueue
{
    use \App\Jobs\Concerns\ControlsNhlGameImportRun;
    use Queueable;

    public int $timeout = 120;
    public int $tries = 0;
    public int $maxExceptions = 3;
    public bool $failOnTimeout = true;
    public int $checkCycle = 0;

    /** The persisted cursor identifies a single, replay-safe verification step. */
    public function __construct(public int $runId, public int $cursor)
    {
        $this->onQueue('games-processing');
        $this->afterCommit = true;
        $this->captureRunGeneration();
        $this->checkCycle = (int) data_get(\App\Models\NhlGameImportRun::find($runId)?->payload, 'game_repair.check_cycle', 0);
    }

    /** Serialize verification deliveries; each audit retains the existing source-mutation checks. */
    public function middleware(): array
    {
        $gameId = data_get(\App\Models\NhlGameImportRun::find($this->runId)?->payload, 'pregame_repair_game_id', 0);

        return [(new WithoutOverlapping('nhl-game-import:'.$gameId))->shared()->releaseAfter(5)->expireAfter(150),
            (new WithoutOverlapping('nhl-game-recheck:'.$this->runId))->releaseAfter(5)->expireAfter(150)];
    }

    /** Publish real source and fact checks instead of interpreting import success as proof. */
    public function handle(NhlPregameSourceRepairs $repairs): void
    {
        if ($this->canReportRunFailure()) {
            $repairs->verifyGameRepair($this->runId, $this->cursor, $this->runGeneration, $this->checkCycle);
        }
    }

    /** Keep failures in the shared Game Repairs list. */
    public function failed(?Throwable $error): void
    {
        if (! $this->canReportRunFailure()) {
            return;
        }
        app(NhlPregameSourceRepairs::class)->gameRecheckFailed($this->runId, $this->cursor,
            'Game verification failed. Inspect its import and findings before retrying.', $this->runGeneration, $this->checkCycle);
    }

    /** Expose correlation in Horizon without leaking source payloads. */
    public function tags(): array
    {
        return ['nhl-game-recheck', 'run:'.$this->runId, 'check:'.$this->cursor];
    }
}
