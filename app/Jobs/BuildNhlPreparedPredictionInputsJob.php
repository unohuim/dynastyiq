<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlPreparedPredictionStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Throwable;

/** Advance one resumable reference, source-fact or Pregame page on existing projections workers. */
final class BuildNhlPreparedPredictionInputsJob implements ShouldBeUnique, ShouldQueue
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
        return $this->buildId.':'.(int) $this->urgent.(($this->generation ?? 0) > 0 ? ':generation:'.$this->generation : '');
    }

    /** Admit only an existing build identity; never a slate-wide job. */
    public function __construct(public readonly int $buildId, public readonly bool $urgent = false, public readonly int $generation = 0)
    {
        $this->onQueue($urgent ? \App\Services\NhlPregameEngineInputs::URGENT_QUEUE : 'projections');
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
        $build = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($this->buildId);
        if ($build === null) {
            return;
        }
        if (! $this->urgent && data_get(json_decode($build->metadata ?? '{}', true), 'urgent')
            && in_array($build->status, ['queued', 'running', 'waiting'], true)) {
            $inputs->dispatchBuild($this->buildId, true);

            return;
        }
        try {
            if (! $inputs->beginDelivery($this->buildId, $this->generation ?? 0)) {
                return;
            }
            $complete = $build->kind === 'engine'
                ? app(\App\Services\NhlPregameEngineInputs::class)->advance($this->buildId, $this->generation ?? 0)
                : $inputs->advance($this->buildId, $this->generation ?? 0);
            $inputs->finishDelivery($this->buildId, $this->generation ?? 0);
        } catch (QueryException $error) {
            if (! in_array($error->errorInfo[0] ?? $error->getCode(), ['40P01', '40001'], true)) {
                throw $error;
            }
            // The failed transaction already rolled back to its last committed page.
            $this->release(5);

            return;
        }
        if (! $complete) {
            $this->release(0);
        }
    }

    /** Retain committed checkpoints and report terminal failures without clearing valid publications. */
    public function failed(?Throwable $error): void
    {
        $inputs = app(NhlPreparedPredictionInputs::class);
        $failed = DB::transaction(function () use ($inputs, $error): bool {
            DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)->lock(NhlPreparedPredictionStorage::buildLock())->first();
            if (! $inputs->deliveryCurrent($this->buildId, $this->generation ?? 0)) {
                return false;
            }
            $changed = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)
                ->whereIn('status', ['queued', 'running', 'waiting'])->update(['status' => 'failed',
                    'last_error' => mb_substr($error?->getMessage() ?? 'Prepared input worker failed.', 0, 2000),
                    'claim_token' => null, 'lease_expires_at' => null, 'updated_at' => now()]);
            if ($changed) {
                $inputs->finishDelivery($this->buildId, $this->generation ?? 0, mb_substr($error?->getMessage() ?? 'Prepared input worker failed.', 0, 2000));
            }

            return $changed > 0;
        });
        if (! $failed) {
            return;
        }
        foreach (DB::table(NhlPreparedPredictionStorage::BUILDS)->where('reference_id', $this->buildId)
            ->where('stale', false)->where('status', 'waiting')->get(['id', 'metadata']) as $child) {
            $inputs->dispatchBuild((int) $child->id, (bool) data_get(json_decode($child->metadata ?? '{}', true), 'urgent'));
        }
        $gameId = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $this->buildId)->value('nhl_game_id');
        if ($gameId !== null) {
            app(\App\Services\NhlPregameEngineInputs::class)->wake((int) $gameId);
        }
    }
}
