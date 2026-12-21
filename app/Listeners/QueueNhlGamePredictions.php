<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\NhlPregameContextDayCompleted;
use App\Services\ScheduledProcessManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Admit event-driven forecasts separately from the context builder's committed work. */
final class QueueNhlGamePredictions implements ShouldQueue
{
    use InteractsWithQueue;

    public string $queue = 'projections';
    public int $tries = 0;
    public int $maxExceptions = 3;
    public int $timeout = 60;
    public int $backoff = 60;

    /** Keep one pending delivery per build/date through retries and the end of its game day. */
    public function shouldQueue(NhlPregameContextDayCompleted $event): bool
    {
        $process = app(ScheduledProcessManager::class)->predictionSettings();

        return $process->enabled && ($process->settings['trigger_mode'] ?? 'time') === 'event'
            && $event->gameDate === now('America/Toronto')->toDateString()
            && ! (($process->settings['last_context_date'] ?? null) === $event->gameDate
                && (int) ($process->settings['last_context_run_id'] ?? 0) >= $event->runId)
            && Cache::add($event->predictionTriggerKey(), true, now('America/Toronto')->endOfDay());
    }

    /** Deliveries expire once their game date has passed in Toronto. */
    public function retryUntil(): \DateTimeInterface
    {
        return \Carbon\CarbonImmutable::now('America/Toronto')->endOfDay();
    }

    /** Covered requests finish; only a single genuinely uncovered busy request retries. */
    public function handle(NhlPregameContextDayCompleted $event): void
    {
        $manager = app(ScheduledProcessManager::class);
        if (! $manager->predictCompletedContextDay($event)) {
            $this->release(60);
            return;
        }
        $process = $manager->predictionSettings();
        if (($process->settings['last_context_date'] ?? null) !== $event->gameDate
            || (int) ($process->settings['last_context_run_id'] ?? 0) < $event->runId) {
            // An early notice lacked full readiness; permit a later real readiness transition.
            Cache::forget($event->predictionTriggerKey());
        }
    }

    /** Preserve operational failure evidence without failing an already committed context build. */
    public function failed(NhlPregameContextDayCompleted $event, Throwable $error): void
    {
        \App\Models\ScheduledProcess::query()->where('key', ScheduledProcessManager::NHL_PREDICTIONS)
            ->update(['last_error' => mb_substr($error->getMessage(), 0, 1000)]);
    }
}
