<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\NhlGameImportStatusUpdated;
use App\Events\NhlSeasonStatsSynced;
use App\Events\NhlStatsSourceUpdated;
use App\Jobs\RefreshNhlStatsDashboardJob;
use App\Models\NhlGameImportRun;
use App\Models\Perspective;
use App\Services\NhlStatsDashboardPayload;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Prepare public snapshots once completed games have reached the season rollup. */
class QueueNhlStatsDashboardRefresh implements ShouldQueueAfterCommit
{
    public string $queue = 'leaderboard';
    public int $tries = 3;
    public int $timeout = 30;
    public int $backoff = 30;

    /** General source changes must not schedule season-wide dashboard calculations. */
    public function shouldQueue(NhlSeasonStatsSynced|NhlStatsSourceUpdated $event): bool
    {
        return $event instanceof NhlSeasonStatsSynced;
    }

    /** Admit each completed game once; explicit administrative refreshes remain available. */
    public function handle(NhlSeasonStatsSynced|NhlStatsSourceUpdated $event): void
    {
        // Already serialized source-change listeners also stop here after deployment.
        if (! $event instanceof NhlSeasonStatsSynced) {
            return;
        }

        Cache::lock('nhl:stats:completed-games:'.$event->seasonId.':lock', 30)->block(5, function () use ($event): void {
            $key = 'nhl:stats:completed-games:'.$event->seasonId;
            $saved = Cache::get($key, []);
            $completed = DB::table('nhl_games as games')->where('games.season_id', $event->seasonId)
                ->whereIn('games.game_state', ['OFF', 'FINAL'])
                ->when($saved !== [], fn ($query) => $query->whereNotIn('games.nhl_game_id', $saved))
                ->when(($event->completedGameIds ?? null) !== null,
                    fn ($query) => $query->whereIn('games.nhl_game_id', $event->completedGameIds))
                ->whereExists(fn ($query) => $query->selectRaw('1')->from('nhl_game_summaries as summaries')
                    ->whereColumn('summaries.nhl_game_id', 'games.nhl_game_id')
                    ->whereRaw('summaries.nhl_team_id IN (games.home_team_id, games.away_team_id)')
                    ->groupBy('summaries.nhl_game_id')->havingRaw('COUNT(DISTINCT summaries.nhl_team_id) = 2'))
                ->orderBy('games.nhl_game_id')->pluck('games.nhl_game_id')->map(fn ($id): int => (int) $id)->all();
            $new = array_values(array_diff($completed, $saved));
            $run = $event->runId === null ? null : NhlGameImportRun::query()->find($event->runId);
            $payload = $run?->payload ?? [];
            $automatic = $run === null || isset($payload['import_parent_run_id']) || isset($payload['on_ice_parent_run_id']);

            if ($new === [] && $automatic) {
                if ($run !== null) {
                    // The rollup still needs a terminal cache result, even when no game is new.
                    $this->recordUnchanged($run->id);
                }
                return;
            }

            // One rollup can include several newly completed games: publish their combined update once.
            $this->queueSeason($event->seasonId, $event->runId, $new === [] ? null : max($new));
            if (! Cache::forever($key, array_values(array_unique([...$saved, ...$completed])))) {
                throw new \RuntimeException('Unable to retain completed-game dashboard refresh receipts.');
            }
        });
    }

    /** Dispatch bounded publishers; admin syncs track the complete preparation batch. */
    public function queueSeason(string $season, ?int $runId = null, ?int $completedGameId = null): void
    {
        if (! preg_match('/^\d{8}$/', $season)) {
            throw new \InvalidArgumentException('Public stats preparation requires an eight-digit season.');
        }
        if ($runId !== null) {
            $existing = NhlGameImportRun::query()->find($runId);
            $batchId = data_get($existing?->payload, 'stats_cache.batch_id');
            if ($batchId !== null && Bus::findBatch($batchId) !== null) {
                return;
            }
        }
        app(NhlStatsDashboardPayload::class)->refreshSeasonCatalogue();
        $seasons = [$season];
        $following = (string) ((int) $season + 10001);
        if (DB::table('nhl_season_stats')->where('season_id', $following)->where('game_type', 2)->where('gp', '>', 0)->exists()) {
            $seasons[] = $following;
        }
        $jobs = [new RefreshNhlStatsDashboardJob($season, 'highlights', completedGameId: $completedGameId)];
        $perspectives = Perspective::query()->where('visibility', 'public_guest')->get();
        foreach ($seasons as $seasonId) {
            foreach (['leaders', 'skaters', 'goalies', 'teams'] as $view) {
                $jobs[] = new RefreshNhlStatsDashboardJob($seasonId, $view,
                    originatingRunId: $view === 'leaders' ? $runId : null, completedGameId: $completedGameId);
            }
            foreach ($perspectives as $perspective) {
                $gameTypes = str_starts_with((string) $perspective->slug, 'prospects') ? [2] : [1, 2, 3];
                foreach ($gameTypes as $gameType) {
                    $jobs[] = new RefreshNhlStatsDashboardJob($seasonId, 'table', (int) $perspective->id, $gameType,
                        completedGameId: $completedGameId);
                }
            }
        }
        if ($runId === null) {
            foreach ($jobs as $job) {
                dispatch($job);
            }
            return;
        }
        Bus::batch($jobs)->name('Public stats · '.$season)->onQueue('leaderboard')->allowFailures()
            ->before(static function (Batch $batch) use ($runId): void {
                self::recordBatch($runId, $batch, 'building');
            })
            ->then(static function (Batch $batch) use ($runId): void {
                self::recordBatch($runId, $batch, 'ready');
            })
            ->catch(static function (Batch $batch, Throwable $exception) use ($runId): void {
                self::recordBatch($runId, $batch, 'failed', $exception->getMessage());
            })->dispatch();
    }

    /** A repeated automatic rollup has no cache work; preserve other preparation and failures. */
    private function recordUnchanged(int $runId): void
    {
        DB::transaction(function () use ($runId): void {
            $run = NhlGameImportRun::query()->lockForUpdate()->find($runId);
            if ($run === null || $run->status === NhlGameImportRun::STATUS_FAILED
                || data_get($run->payload, 'stats_cache.batch_id') !== null) {
                return;
            }
            $payload = $run->payload ?? [];
            $payload['stats_cache'] = ['status' => 'ready', 'reason' => 'no_new_completed_games'];
            $status = \App\Services\NhlGoalieProjectionRefresh::runStatus($payload);
            if ($status === NhlGameImportRun::STATUS_COMPLETED) {
                $payload['completed_at'] = now()->toIso8601String();
            }
            $run->update(['payload' => $payload, 'status' => $status]);
        }, 3);
        broadcast(new NhlGameImportStatusUpdated('season-sync-progress', $runId));
    }

    /** Persist cache state without overwriting concurrent season-rollup progress. */
    public static function recordBatch(int $runId, Batch $batch, string $status, ?string $error = null): void
    {
        DB::transaction(static function () use ($runId, $batch, $status, $error): void {
            $run = NhlGameImportRun::query()->lockForUpdate()->find($runId);
            if ($run === null || $run->action !== NhlGameImportRun::ACTION_SEASON_SYNC) {
                return;
            }
            $payload = $run->payload ?? [];
            $existing = $payload['stats_cache']['batch_id'] ?? null;
            if ($existing !== null && $existing !== $batch->id && (Bus::findBatch($existing)?->totalJobs ?? 0) > 0) {
                return;
            }
            if ($status === 'ready' && $run->status === NhlGameImportRun::STATUS_FAILED) {
                return;
            }
            $progress = data_get($payload, 'stats_cache.leaders_preparation');
            if ($error !== null && is_array($progress) && ! str_contains($error, 'Leaders stage:')) {
                $elapsed = isset($progress['started_at']) ? max(0, now()->timestamp - strtotime($progress['started_at'])) : 0;
                $error .= ' Leaders stage: '.($progress['phase'] ?? 'initialization')
                    .', cursor '.($progress['cursor'] ?? 0).', elapsed '.$elapsed.'s.';
            }
            $payload['stats_cache'] = [...($payload['stats_cache'] ?? []),
                'status' => $status, 'batch_id' => $batch->id, 'error' => $error];
            $runStatus = $run->status === NhlGameImportRun::STATUS_FAILED
                ? NhlGameImportRun::STATUS_FAILED
                : \App\Services\NhlGoalieProjectionRefresh::runStatus($payload);
            if ($runStatus === NhlGameImportRun::STATUS_COMPLETED) {
                $payload['completed_at'] = now()->toIso8601String();
            }
            $run->update(['status' => $runStatus, 'payload' => $payload, 'last_error' => $error ?? $run->last_error]);
        }, 3);
        try {
            broadcast(new NhlGameImportStatusUpdated('season-sync-progress', $runId));
        } catch (Throwable $exception) {
            // UI polling still observes persisted progress if the broadcast transport is unavailable.
            report($exception);
        }
    }

    /** Surface coordinator failures instead of leaving admin preparation indefinitely queued. */
    public function failed(NhlSeasonStatsSynced|NhlStatsSourceUpdated $event, Throwable $exception): void
    {
        if ($event->runId === null) {
            return;
        }
        DB::transaction(static function () use ($event, $exception): void {
            $run = NhlGameImportRun::query()->lockForUpdate()->find($event->runId);
            if ($run !== null) {
                $payload = $run->payload ?? [];
                $payload['stats_cache'] = ['status' => 'failed', 'error' => $exception->getMessage()];
                $run->update(['status' => NhlGameImportRun::STATUS_FAILED, 'payload' => $payload,
                    'last_error' => $exception->getMessage()]);
            }
        }, 3);
        broadcast(new NhlGameImportStatusUpdated('season-sync-progress', $event->runId));
    }
}
