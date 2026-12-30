<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\NhlDiscoveryJob;
use App\Models\NhlGameImportRun;
use App\Models\NhlModelRun;
use App\Models\ScheduledProcess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Decide which allowlisted processes are due; never perform their heavy work. */
class ScheduledProcessManager
{
    public const NHL_PREDICTIONS = 'nhl-game-predictions';

    public const NHL_DISCOVERY = 'nhl-game-discovery';

    public const NHL_PREGAME_CONTEXT_PREFIX = 'nhl-pregame-context-model-';

    /** Resolve the persisted process key for one model's isolated schedule. */
    public static function pregameContextKey(int $modelRunId): string
    {
        return self::NHL_PREGAME_CONTEXT_PREFIX.$modelRunId;
    }

    /** Dispatch at most one due occurrence per process, without catching up bursts. */
    public function tick(): void
    {
        $lock = Cache::lock('scheduled-processes:dispatch', 60);
        if (! $lock->get()) {
            return;
        }
        try {
            $run = null;
            try {
                DB::transaction(function () use (&$run): void {
                    $process = ScheduledProcess::query()->where('key', self::NHL_DISCOVERY)->lockForUpdate()->first();
                    $now = CarbonImmutable::now('UTC');
                    if (! $process || ! $process->enabled || ! $this->due($process, $now)) {
                        return;
                    }
                    // Do not start another automatic run while its predecessor is active.
                    if (NhlGameImportRun::query()->where('payload->scheduled_process', self::NHL_DISCOVERY)
                        ->whereIn('status', ['queued', 'running', 'pausing', 'paused', 'cancelling'])->exists()) {
                        return;
                    }
                    $today = $now->setTimezone($process->timezone)->startOfDay();
                    $days = (int) $process->settings['days_back'];
                    $start = $today->subDay()->toDateString();
                    $end = $today->subDays($days)->toDateString();
                    $run = NhlGameImportRun::query()->create([
                        'action' => 'discover', 'mode' => 'range', 'status' => 'queued',
                        'start_date' => $start, 'end_date' => $end, 'date_count' => $days,
                        'queued_jobs' => $days, 'created_by' => null,
                        'payload' => ['scheduled_process' => self::NHL_DISCOVERY, 'days_back' => $days, 'auto_process' => true],
                    ]);
                    $process->update(['last_dispatched_at' => $now, 'next_due_at' => $this->nextDue($process, $now),
                        'last_error' => null]);
                    NhlDiscoveryJob::dispatch($start, $end, $run->id)->afterCommit();
                });
            } catch (Throwable $exception) {
                // Surface publish failures rather than reporting a successful dispatch.
                if ($run?->exists) {
                    $run->update(['status' => 'failed']);
                }
                ScheduledProcess::query()->where('key', self::NHL_DISCOVERY)
                    ->update(['last_error' => mb_substr($exception->getMessage(), 0, 1000)]);
                report($exception);
            }

            $this->dispatchDuePredictions();
            $this->dispatchDueWeeklyPredictions();
            $this->dispatchDuePregameContextUpdates();
        } finally {
            $lock->release();
        }
    }

    /** Unsaved automation is disabled; merely reading its defaults never creates or queues work. */
    public function predictionSettings(): ScheduledProcess
    {
        return ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)->first() ?? new ScheduledProcess([
            'key' => self::NHL_PREDICTIONS, 'enabled' => false, 'start_time' => '06:00',
            'timezone' => 'America/Toronto', 'frequency_hours' => 24,
            'settings' => ['trigger_mode' => 'time', 'weekly_enabled' => false, 'weekly_start_time' => '03:00'],
        ]);
    }

    /** Admit one due occurrence covering today through Sunday; event mode remains day-specific. */
    private function dispatchDuePredictions(): void
    {
        try {
            DB::transaction(function (): void {
                $process = ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)->lockForUpdate()->first();
                $now = CarbonImmutable::now('UTC');
                if ($process === null || ! $process->enabled || ($process->settings['trigger_mode'] ?? 'time') !== 'time'
                    || ! $this->due($process, $now)) {
                    return;
                }
                $local = $now->setTimezone($process->timezone);
                $date = $local->toDateString();
                $end = $local->endOfWeek(CarbonImmutable::SUNDAY)->toDateString();
                $run = app(NhlGamePredictionHistory::class)->queueRun($date, $end, null, ['trigger_mode' => 'time']);
                if ($run === null && $this->upcomingGames($date, $end)->exists()) {
                    return; // Active work delays admission without consuming the occurrence.
                }
                $process->update(['last_dispatched_at' => $now, 'next_due_at' => $this->nextDue($process, $now), 'last_error' => null]);
            });
        } catch (Throwable $error) {
            ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)
                ->update(['last_error' => mb_substr($error->getMessage(), 0, 1000)]);
            report($error);
        }
    }

    /** Admit next Monday through Sunday once per Sunday, independently of the nightly due time. */
    private function dispatchDueWeeklyPredictions(): void
    {
        try {
            DB::transaction(function (): void {
                $process = ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)->lockForUpdate()->first();
                if ($process === null || ! $process->enabled || ! ($process->settings['weekly_enabled'] ?? false)) {
                    return;
                }
                $local = CarbonImmutable::now($process->timezone);
                $settings = $process->settings;
                if ($local->dayOfWeek !== CarbonImmutable::SUNDAY
                    || $local->lessThan($local->setTimeFromTimeString($settings['weekly_start_time'] ?? '03:00'))) {
                    return;
                }
                $start = $local->addDay()->toDateString();
                $end = $local->addDays(7)->toDateString();
                if (($settings['weekly_last_week'] ?? null) === $start) {
                    return;
                }
                $run = app(NhlGamePredictionHistory::class)->queueRun($start, $end, null,
                    ['trigger_mode' => 'time', 'schedule' => 'weekly']);
                if ($run === null && $this->upcomingGames($start, $end)->exists()) {
                    return;
                }
                $settings['weekly_last_week'] = $start;
                $settings['weekly_last_dispatched_at'] = $local->utc()->toIso8601String();
                $settings['weekly_last_error'] = null;
                $process->update(['settings' => $settings]);
            });
        } catch (Throwable $error) {
            ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)
                ->update(['settings->weekly_last_error' => mb_substr($error->getMessage(), 0, 1000)]);
            report($error);
        }
    }

    /** Check readiness outside the scheduling transaction; already covered requests finish. */
    public function predictCompletedContextDay(\App\Events\NhlPregameContextDayCompleted $event): bool
    {
        $today = CarbonImmutable::now('America/Toronto')->toDateString();
        if ($event->gameDate !== $today) {
            return true;
        }
        $process = $this->predictionSettings();
        if (! $process->enabled || ($process->settings['trigger_mode'] ?? 'time') !== 'event'
            || $this->contextEventHandled($process, $event)) {
            return true;
        }
        // A competing trigger yields immediately instead of occupying a database row lock.
        $lock = Cache::lock('nhl:prediction-context-admission:'.$today, 120);
        if (! $lock->get()) {
            return false;
        }
        try {
            $model = app(NhlCustomGameForecast::class)->model();
            $sourceModelId = \App\Models\NhlPregameContextRun::query()->whereKey($event->runId)->value('model_run_id');
            if ((int) $model->id !== $event->modelRunId || (int) $sourceModelId !== $event->modelRunId) {
                return true;
            }
            $games = $this->upcomingGames($today)->get(['nhl_game_id', 'home_team_id', 'away_team_id']);
            if ($games->isEmpty()) {
                return true;
            }
            $gameIds = $games->pluck('nhl_game_id')->all();
            $covered = $this->contextPredictionsCovered($gameIds);
            if (! $covered) {
                if (! app(NhlPregameContextOrchestrator::class)->isContextDayComplete($event->runId, $today)) {
                    return true;
                }
                foreach ($games as $game) {
                    $teams = DB::table('nhl_team_game_pregame_contexts')->where('nhl_game_id', $game->nhl_game_id)
                        ->where('model_run_id', $model->id)->where('context_version', NhlPregameContextBuilder::VERSION)
                        ->whereIn('nhl_team_id', [$game->home_team_id, $game->away_team_id])->distinct()->count('nhl_team_id');
                    $players = DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', $game->nhl_game_id)
                        ->where('model_run_id', $model->id)->where('context_version', NhlPregameContextBuilder::VERSION)
                        ->whereIn('nhl_team_id', [$game->home_team_id, $game->away_team_id])->distinct()->count('nhl_team_id');
                    $sourceRunId = DB::table('nhl_team_game_pregame_contexts')->where('nhl_game_id', $game->nhl_game_id)
                        ->where('model_run_id', $model->id)->where('context_version', NhlPregameContextBuilder::VERSION)->max('run_id');
                    if ($teams !== 2 || $players !== 2 || $sourceRunId === null
                        || ! app(NhlPregameContextOrchestrator::class)->isContextDayComplete((int) $sourceRunId, $today)) {
                        return true; // A later completed context day will recheck the full slate.
                    }
                }
            }

            return DB::transaction(function () use ($event, $today, $gameIds, $covered): bool {
                $process = ScheduledProcess::query()->where('key', self::NHL_PREDICTIONS)->lockForUpdate()->first();
                if ($process === null || ! $process->enabled || ($process->settings['trigger_mode'] ?? 'time') !== 'event'
                    || $this->contextEventHandled($process, $event)) {
                    return true;
                }
                $run = $covered ? null : app(NhlGamePredictionHistory::class)->queueRun($today, $today, null,
                    ['trigger_mode' => 'event', 'context_run_id' => $event->runId]);
                if ($run === null && ! $covered && ! $this->contextPredictionsCovered($gameIds)) {
                    return false; // Only an uncovered request with a genuine overlap remains pending.
                }
                $settings = $process->settings;
                $settings['last_context_date'] = $today;
                $settings['last_context_run_id'] = $event->runId;
                $values = ['settings' => $settings, 'last_error' => null];
                if ($run !== null) {
                    $values['last_dispatched_at'] = now();
                }
                $process->update($values);

                return true;
            });
        } finally {
            $lock->release();
        }
    }

    /** An admitted or already-covered build/date cannot request another automatic revision. */
    private function contextEventHandled(ScheduledProcess $process, \App\Events\NhlPregameContextDayCompleted $event): bool
    {
        return ($process->settings['last_context_date'] ?? null) === $event->gameDate
            && (int) ($process->settings['last_context_run_id'] ?? 0) >= $event->runId;
    }

    /** All games must have durable active work; a partial overlap must not consume the request.
     * @param  array<int,int>  $gameIds
     */
    private function contextPredictionsCovered(array $gameIds): bool
    {
        return DB::table('nhl_game_prediction_run_games')->whereIn('nhl_game_id', $gameIds)
            ->whereIn('status', ['queued', 'running'])->distinct()->count('nhl_game_id') === count($gameIds);
    }

    /** Scope automatic work to stored games that have not started. */
    private function upcomingGames(string $date, ?string $end = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('nhl_games')->whereBetween('game_date', [$date, $end ?? $date])->whereIn('game_type', [1, 2, 3])->whereIn('game_state', ['FUT', 'PRE']);
    }

    /** Dispatch due model context refreshes through their existing bounded run pipeline. */
    private function dispatchDuePregameContextUpdates(): void
    {
        $processIds = ScheduledProcess::query()
            ->where('key', 'like', self::NHL_PREGAME_CONTEXT_PREFIX.'%')
            ->where('enabled', true)
            ->orderBy('next_due_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($processIds as $processId) {
            try {
                $this->dispatchPregameContextUpdate((int) $processId);
            } catch (Throwable $exception) {
                $process = ScheduledProcess::query()->find($processId);
                if ($process !== null) {
                    $now = CarbonImmutable::now('UTC');
                    $process->update([
                        'last_error' => mb_substr($exception->getMessage(), 0, 1000),
                        'next_due_at' => $this->nextDue($process, $now),
                    ]);
                }
                report($exception);
            }
        }
    }

    /** Queue one scheduled model refresh and advance its due time only after admission. */
    private function dispatchPregameContextUpdate(int $processId): void
    {
        DB::transaction(function () use ($processId): void {
            $process = ScheduledProcess::query()->lockForUpdate()->find($processId);
            $now = CarbonImmutable::now('UTC');
            if ($process === null || ! $process->enabled || ! $this->due($process, $now)
                || ! (bool) data_get($process->settings, 'include_update_pregame', true)) {
                return;
            }

            $modelId = $this->pregameModelId($process->key);
            $model = $modelId === null ? null : NhlModelRun::query()
                ->where('model_family', NhlModelRun::FAMILY_SAT)
                ->where('workflow_stage', NhlModelRun::STAGE_TRAINING)
                ->find($modelId);
            if ($model === null) {
                $process->update([
                    'enabled' => false,
                    'last_error' => 'The scheduled SAT model no longer exists.',
                ]);

                return;
            }

            $build = app(NhlPregameContextOrchestrator::class)->queueModelUpdate(
                $model,
                null,
                ['trigger' => 'auto_sync', 'scheduled_process_key' => $process->key, 'only_missing' => true,
                    'target_date' => $now->setTimezone('America/Toronto')->toDateString()],
                false,
            );
            DB::table('nhl_games')->whereDate('game_date', $now->setTimezone('America/Toronto')->toDateString())
                ->where('season_id', $model->pregameUpdateSeasonId())->where('game_type', 2)->pluck('nhl_game_id')
                ->each(fn ($gameId) => \App\Jobs\QueueNhlPreparedPredictionInputsJob::dispatch((int) $model->id, (int) $gameId)->afterCommit());
            if ($build === null) {
                return;
            }

            $process->update([
                'last_dispatched_at' => $now,
                'next_due_at' => $this->nextDue($process, $now),
                'last_error' => null,
            ]);
        });
    }

    /** Parse only numeric model keys from this process's dedicated allowlist. */
    private function pregameModelId(string $key): ?int
    {
        $suffix = substr($key, strlen(self::NHL_PREGAME_CONTEXT_PREFIX));

        return ctype_digit($suffix) ? (int) $suffix : null;
    }

    /** Initial schedules wait for today's configured Toronto start time. */
    public function due(ScheduledProcess $process, CarbonImmutable $now): bool
    {
        return $process->next_due_at
            ? $now->greaterThanOrEqualTo($process->next_due_at)
            : $now->greaterThanOrEqualTo($now->setTimezone($process->timezone)->setTimeFromTimeString($process->start_time));
    }

    /** Day-based frequencies retain local wall-clock time across DST. */
    public function nextDue(ScheduledProcess $process, CarbonImmutable $now): CarbonImmutable
    {
        if ($process->frequency_hours >= 24 && $process->frequency_hours % 24 === 0) {
            return $now->setTimezone($process->timezone)
                ->addDays(intdiv($process->frequency_hours, 24))
                ->setTimeFromTimeString($process->start_time)
                ->utc();
        }

        return $now->addHours($process->frequency_hours)->utc();
    }
}
