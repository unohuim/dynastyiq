<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlPreparedPredictionStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Advance one resumable reference, source-fact or Pregame page on existing projections workers. */
final class BuildNhlPreparedPredictionInputsJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 120;
    public int $uniqueFor = 86400;

    /** Coalesce duplicate admissions while retaining this delivery's committed checkpoint. */
    public function uniqueId(): string
    {
        return (string) $this->buildId;
    }

    /** Admit only an existing build identity; never a slate-wide job. */
    public function __construct(public readonly int $buildId)
    {
        $this->onQueue('projections');
        $this->afterCommit = true;
    }

    /** Bound delivery duplication to this one build. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('nhl-prepared-input:'.$this->buildId))->releaseAfter(5)->expireAfter(180)];
    }

    /** Yield after every committed page rather than holding one worker for a season. */
    public function handle(NhlPreparedPredictionInputs $inputs): void
    {
        if (! app(NhlPreparedPredictionStorage::class)->available()) {
            $this->release(30);

            return;
        }
        if (! $inputs->advance($this->buildId)) {
            $this->release(0);
        }
    }

    /** Retain committed checkpoints and report terminal failures without clearing valid publications. */
    public function failed(?Throwable $error): void
    {
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)
            ->whereIn('status', ['queued', 'running'])->update(['status' => 'failed',
                'last_error' => mb_substr($error?->getMessage() ?? 'Prepared input worker failed.', 0, 2000),
                'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
    }
}
