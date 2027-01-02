<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPlayerPregameTrends;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Admit optional per-player work independently of mandatory preparation. */
class QueueNhlPlayerPregameTrendsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;
    public int $timeout = 60;
    public int $uniqueFor = 120;
    public ?string $version = null;

    /** Freeze the requested fact boundary without accepting a SAT model. */
    public function __construct(public int $gameId, public string $cutoff, public bool $repair = false, ?string $version = null)
    {
        $this->version = $version;
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** Coalesce duplicate notifications for the same game and cutoff. */
    public function uniqueId(): string
    {
        return $this->gameId.':'.$this->cutoff.':'.(int) $this->repair.':'.($this->version === null ? NhlPlayerPregameTrends::VERSION : 'only:'.$this->version);
    }

    /** Resolve current participants and dispatch only missing or explicitly retried work. */
    public function handle(NhlPlayerPregameTrends $trends): void
    {
        foreach ($this->version === null ? NhlPlayerPregameTrends::VERSIONS : [$this->version] as $version) {
            $trends->requestGame($this->gameId, $this->cutoff, $this->repair, $version);
        }
    }

    /** Keep a failed participant/admission attempt visible even when no player rows could be created. */
    public function failed(?\Throwable $error): void
    {
        app(NhlPlayerPregameTrends::class)->admissionFailed($this->gameId, $error?->getMessage() ?? 'Optional trend admission failed.');
    }
}
