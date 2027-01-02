<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NhlGame;
use App\Services\NhlPublicGamePage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Prepare one public game after committed source changes without running predictions. */
final class RefreshNhlPublicGamePageJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    /** Optional source-bound prediction dependency; older queued public refreshes retain null. */
    public ?string $predictionFingerprint = null;

    public bool $pregameOnly = false;

    public ?string $preparationId = null;

    /** Route prediction dependencies separately from ordinary public-page refreshes. */
    public function __construct(public int $gameId, ?string $predictionFingerprint = null, bool $pregameOnly = false, ?string $preparationId = null)
    {
        $this->predictionFingerprint = $predictionFingerprint;
        $this->pregameOnly = $pregameOnly;
        $this->preparationId = $preparationId;
        $this->onQueue($predictionFingerprint === null ? 'default' : 'projections');
    }

    /** Coalesce pending refreshes while allowing updates during an active build. */
    public function uniqueId(): string
    {
        return (string) $this->gameId.($this->predictionFingerprint === null ? ($this->pregameOnly ? ':pregame'.($this->preparationId === null ? '' : ':request:'.$this->preparationId) : '') : ':prediction:'.$this->predictionFingerprint);
    }

    /** Refresh the current snapshot; deleted schedule rows require no work. */
    public function handle(NhlPublicGamePage $pages): void
    {
        if (NhlGame::query()->whereKey($this->gameId)->exists()) {
            if ($this->predictionFingerprint !== null) {
                $pages->preparePredictionMatchup($this->gameId, $this->predictionFingerprint);
            } elseif ($this->pregameOnly) {
                if ($this->preparationId !== null && ! $pages->startPlayerContextPreparation($this->gameId, $this->preparationId)) {
                    return;
                }
                try {
                    $pages->capturePregame($this->gameId);
                } catch (\Throwable $error) {
                    if ($this->preparationId !== null) {
                        $pages->finishPlayerContextPreparation($this->gameId, $this->preparationId, $error);
                    }
                    throw $error;
                }
                if ($this->preparationId !== null) {
                    $pages->finishPlayerContextPreparation($this->gameId, $this->preparationId);
                }
            } else {
                $pages->prepare($this->gameId, true);
            }
        }
    }

    /** Preserve actionable dependency errors after worker retries or timeouts are exhausted. */
    public function failed(?\Throwable $error): void
    {
        if ($this->preparationId !== null) {
            app(NhlPublicGamePage::class)->finishPlayerContextPreparation($this->gameId, $this->preparationId, $error ?? new \RuntimeException('Worker stopped.'));
        }
        if ($this->predictionFingerprint !== null) {
            app(NhlPublicGamePage::class)->predictionMatchupFailed($this->gameId, $this->predictionFingerprint,
                'Matchup expected-goal preparation failed: '.($error?->getMessage() ?? 'Worker failure.'));
        }
    }
}
