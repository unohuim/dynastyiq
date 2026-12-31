<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\MonitorNhlTierOneSourceJob;
use App\Models\NhlTierOneSourceMonitor;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/** Check source evidence continuously and admit bounded repairs through existing import jobs. */
class NhlTierOneMonitoring
{
    private const PAGE_SIZE = 10;
    private const LEASE_SECONDS = 180;

    /** Rolling deployments may inspect existing health before the migration is run. */
    public function available(): bool
    {
        return Schema::hasTable('nhl_tier_one_source_monitors');
    }

    /** Change one source across the selected seasons without affecting any other source. */
    public function setEnabled(string $source, array $seasons, int $type, bool $enabled): void
    {
        abort_unless($this->available(), 409, 'Run the Tier 1 source-monitor migration before using Play/Pause.');
        abort_unless(in_array($source, NhlTierOneHealth::SOURCES, true), 422, 'Choose a Tier 1 source.');
        sort($seasons);
        DB::transaction(function () use ($source, $seasons, $type, $enabled): void {
            foreach (array_unique($seasons) as $season) {
                NhlTierOneSourceMonitor::query()->firstOrCreate(['source' => $source, 'season_id' => $season, 'game_type' => $type]);
                $row = NhlTierOneSourceMonitor::query()->where('source', $source)->where('season_id', $season)
                    ->where('game_type', $type)->lockForUpdate()->firstOrFail();
                $executing = in_array($row->status, ['checking', 'pausing'], true) && $row->lease_expires_at?->isFuture();
                if ($enabled) {
                    $row->fill(['is_enabled' => true, 'last_error' => null, 'failure_count' => 0, 'next_check_at' => now()]);
                    if (! $executing && ! ($row->status === 'queued' && $row->lease_expires_at?->isFuture())) {
                        $row->fill(['status' => 'queued', 'lease_token' => null, 'lease_expires_at' => null]);
                    } elseif ($executing) {
                        $row->status = 'checking';
                    }
                } else {
                    $row->fill(['is_enabled' => false, 'status' => $executing ? 'pausing' : 'paused']);
                    if (! $executing) {
                        $row->fill(['lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()]);
                    }
                }
                $row->save();
            }
        }, 3);
        if ($enabled) {
            DB::afterCommit(fn () => $this->dispatchDue([$source]));
        }
    }

    /** Admit at most one queued/executing job per source, including across different seasons. */
    public function dispatchDue(array $sources = NhlTierOneHealth::SOURCES): void
    {
        if (! $this->available()) {
            return;
        }
        app(NhlTierOneHealth::class)->cache()->lock('nhl-tier-one-monitors:dispatch', 30)->get(function () use ($sources): void {
            foreach ($sources as $source) {
                $claim = DB::transaction(function () use ($source): ?array {
                    $busy = NhlTierOneSourceMonitor::query()->where('source', $source)->whereNotNull('lease_token')
                        ->where('lease_expires_at', '>', now())->exists();
                    if ($busy) {
                        return null;
                    }
                    $row = NhlTierOneSourceMonitor::query()->where('source', $source)->where('is_enabled', true)
                        ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
                        ->orderByRaw(app(NhlPregameDependencies::class)->scopeOrder('one:'.$source))
                        ->orderBy('next_check_at')
                        ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')
                        ->orderBy('last_checked_at')->orderBy('id')->lockForUpdate()->first();
                    if ($row === null) {
                        return null;
                    }
                    $token = (string) Str::uuid();
                    $row->fill(['status' => 'queued', 'lease_token' => $token,
                        'lease_expires_at' => now()->addSeconds(self::LEASE_SECONDS), ...$this->clearWorker()])->save();

                    return [(int) $row->id, $token,
                        app(NhlPregameDependencies::class)->preparedCheckQueue($row->pending_games ?? [])];
                }, 3);
                if ($claim !== null) {
                    try {
                        MonitorNhlTierOneSourceJob::dispatch($claim[0], $claim[1])->onQueue($claim[2]);
                    } catch (Throwable $error) {
                        $this->failed($claim[0], $claim[1], 'Unable to queue the source check. Monitoring will retry.');
                        report($error);
                    }
                }
            }
        });
    }

    /** Check one claimed page. True releases this delivery for the next initial/dirty page. */
    public function work(int $id, string $token): bool
    {
        if (! $this->available()) {
            return false;
        }
        $monitor = NhlTierOneSourceMonitor::find($id);
        if ($monitor === null) {
            return false;
        }

        $executed = false;
        $result = app(NhlTierOneHealth::class)->cache()->lock('nhl-tier-one-monitor:work:'.$monitor->source, 120)
            ->get(function () use ($id, $token, &$executed): bool {
                $executed = true;
                $monitor = DB::transaction(function () use ($id, $token): ?NhlTierOneSourceMonitor {
                    $row = NhlTierOneSourceMonitor::query()->whereKey($id)->lockForUpdate()->first();
                    if ($row === null || $row->lease_token !== $token) {
                        return null;
                    }
                    if (! $row->is_enabled) {
                        $row->fill(['status' => 'paused', 'lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()])->save();

                        return null;
                    }
                    $row->fill(['status' => 'checking', 'heartbeat_at' => now(), 'worker_host' => gethostname() ?: 'unknown',
                        'worker_pid' => getmypid(), 'lease_expires_at' => now()->addSeconds(self::LEASE_SECONDS)])->save();

                    return $row;
                }, 3);
                if ($monitor === null) {
                    return false;
                }
                $pending = app(NhlPregameDependencies::class)->nextPending('one:'.$id, $monitor->pending_games ?? [], self::PAGE_SIZE);
                if ($pending === [] && (int) $monitor->scan_through_id === 0) {
                    $monitor->fill(['cursor' => 0, 'processed' => 0,
                        'scan_through_id' => (int) $this->games($monitor)->max('nhl_game_id'),
                        'total' => $this->games($monitor)->count()])->save();
                }
                $query = $this->games($monitor);
                if ($pending !== []) {
                    $query->whereIn('nhl_game_id', array_keys($pending));
                } else {
                    $query->where('nhl_game_id', '>', $monitor->cursor)->where('nhl_game_id', '<=', $monitor->scan_through_id);
                }
                $games = $query->orderBy('nhl_game_id')->limit(self::PAGE_SIZE)->get();
                $rows = [];
                foreach ($games as $game) {
                    NhlTierOneSourceMonitor::query()->whereKey($id)->where('lease_token', $token)->update([
                        'current_game_id' => $game->nhl_game_id, 'current_game_date' => $game->game_date,
                        'heartbeat_at' => now(), 'updated_at' => now(),
                    ]);
                    $rows[$game->nhl_game_id] = app(NhlTierOneHealth::class)->assessGame($game, onlySource: $monitor->source);
                }

                $published = false;
                $continue = DB::transaction(function () use ($monitor, $token, $pending, $games, $rows, &$published): bool {
                    $row = NhlTierOneSourceMonitor::query()->whereKey($monitor->id)->lockForUpdate()->firstOrFail();
                    if ($row->lease_token !== $token) {
                        return false;
                    }
                    app(NhlTierOneHealth::class)->publishSources($row->season_id, (int) $row->game_type, $rows);
                    $remaining = $row->pending_games ?? [];
                    foreach ($pending as $gameId => $version) {
                        if (app(NhlPregameDependencies::class)->samePendingVersion($remaining[$gameId] ?? null, $version)) {
                            unset($remaining[$gameId]);
                        }
                    }
                    $row->pending_games = $remaining;
                    $more = false;
                    if ($pending === []) {
                        $row->cursor = (int) ($games->last()?->nhl_game_id ?? $row->scan_through_id);
                        $row->processed += $games->count();
                        $more = $this->games($row)->where('nhl_game_id', '>', $row->cursor)
                            ->where('nhl_game_id', '<=', $row->scan_through_id)->exists();
                        if (! $more) {
                            $row->fill(['scan_through_id' => 0, 'last_full_checked_at' => now()]);
                        }
                    }
                    $saved = app(NhlTierOneHealth::class)->cache()->get(app(NhlTierOneHealth::class)->key($row->season_id, (int) $row->game_type));
                    $source = $saved['summary']['sources'][$row->source] ?? [];
                    $needsWork = (int) ($source['total'] ?? 0) > 0
                        && ((int) ($source['complete'] ?? 0) < (int) $source['total']
                            || (int) ($source['pass'] ?? 0) < (int) $source['total']);
                    $continue = $row->is_enabled && ($remaining !== [] || $more);
                    $due = $row->is_enabled && ($continue || $needsWork);
                    if (app(NhlPregameDependencies::class)->yieldScope('one:'.$row->id)) {
                        $continue = false;
                    }
                    $row->fill(['status' => ! $row->is_enabled ? 'paused' : ($due ? 'queued' : 'monitoring'),
                        'last_checked_at' => $games->isNotEmpty() ? now() : $row->last_checked_at,
                        'next_check_at' => $due ? now() : now()->addMinute(), 'last_error' => null, 'failure_count' => 0,
                        'lease_token' => $continue ? $token : null,
                        'lease_expires_at' => $continue ? now()->addSeconds(self::LEASE_SECONDS) : null,
                        ...$this->clearWorker()])->save();
                    $published = true;

                    return $continue;
                }, 3);

                if (! $published) {
                    return false;
                }
                // Provider work remains in the canonical repair job, outside checking transactions.
                app(NhlTierOneHealth::class)->queueAutomaticRepair((int) $monitor->id, array_keys($rows));
                if (! $continue) {
                    // A finished scan yields the source to another due season before scanning again.
                    $this->dispatchDue([$monitor->source]);
                }

                return $continue;
            });

        return ! $executed || (bool) $result;
    }

    /** Retain progress after failures and retry with bounded backoff while still enabled. */
    public function failed(int $id, string $token, string $message = 'Source check failed. Monitoring will retry; inspect Horizon for the job error.'): void
    {
        if (! $this->available()) {
            return;
        }
        DB::transaction(function () use ($id, $token, $message): void {
            $row = NhlTierOneSourceMonitor::query()->whereKey($id)->lockForUpdate()->first();
            if ($row === null || $row->lease_token !== $token) {
                return;
            }
            $failures = min(10, (int) $row->failure_count + 1);
            $row->fill(['status' => $row->is_enabled ? 'error' : 'paused', 'last_error' => $message,
                'failure_count' => $failures, 'next_check_at' => now()->addSeconds(min(900, 30 * (2 ** $failures))),
                'lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()])->save();
        }, 3);
    }

    /** Import notifications coalesce exact game rechecks; simultaneous changes are not lost. */
    public function gameChanged(int $gameId): void
    {
        if (! $this->available()) {
            return;
        }
        DB::afterCommit(function () use ($gameId): void {
            try {
                $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(['season_id', 'game_type', 'game_state']);
                if ($game === null || ! in_array($game->game_state, ['OFF', 'FINAL'], true)) {
                    return;
                }
                app(NhlPregameDependencies::class)->changed($gameId);
                DB::transaction(function () use ($game, $gameId): void {
                    $rows = NhlTierOneSourceMonitor::query()->where('season_id', $game->season_id)->where('game_type', $game->game_type)
                        ->where('is_enabled', true)->orderBy('id')->lockForUpdate()->get();
                    foreach ($rows as $row) {
                        $pending = $row->pending_games ?? [];
                        $pending[$gameId] = (string) Str::uuid();
                        $row->fill(['pending_games' => $pending, 'next_check_at' => now()]);
                        if ($row->lease_token === null) {
                            $row->status = 'queued';
                        }
                        $row->save();
                    }
                }, 3);
            } catch (Throwable $error) {
                // Monitoring is observational; the rolling scan recovers missed notifications.
                report($error);
            }
        });
    }

    /** Prepared activity reads never create settings or dispatch background work. */
    public function summary(array $seasons, int $type = 2): array
    {
        $available = $this->available();
        $rows = $available ? NhlTierOneSourceMonitor::query()->whereIn('season_id', $seasons)->where('game_type', $type)->get() : collect();
        $sources = [];
        foreach (NhlTierOneHealth::SOURCES as $source) {
            $group = $rows->where('source', $source);
            $enabled = $group->where('is_enabled', true)->isNotEmpty();
            $worker = $group->first(fn ($row): bool => in_array($row->status, ['checking', 'pausing'], true)
                && $row->lease_expires_at?->isFuture());
            $queued = $group->first(fn ($row): bool => $row->status === 'queued'
                || (in_array($row->status, ['checking', 'pausing'], true) && ! $row->lease_expires_at?->isFuture() && $row->is_enabled));
            $error = $group->firstWhere('status', 'error');
            $status = $worker?->status ?? ($queued ? 'queued' : ($error ? 'error' : ($enabled ? 'monitoring' : 'paused')));
            $repairGame = app(NhlTierOneHealth::class)->cache()->get('nhl-tier-one-auto-repair:'.$source);
            $repair = $repairGame === null ? null : app(NhlTierOneHealth::class)->cache()->get('nhl-tier-one-repair:'.$repairGame);
            if ($repair !== null && ($repair['source'] !== $source || ! $group->contains('id', $repair['monitor_id'] ?? null))) {
                $repair = null;
            }
            $sources[$source] = ['available' => $available, 'enabled' => $enabled,
                'all_enabled' => count($seasons) > 0 && $group->where('is_enabled', true)->count() === count(array_unique($seasons)),
                'status' => $status, 'workers' => $worker === null ? 0 : 1,
                'processed' => (int) $group->sum('processed'), 'total' => (int) $group->sum('total'),
                'last_checked_at' => $group->max('last_checked_at')?->toIso8601String(),
                'last_full_checked_at' => $group->count() === count($seasons) && $group->every(fn ($row): bool => $row->last_full_checked_at !== null)
                    ? $group->min('last_full_checked_at')?->toIso8601String() : null,
                'current_game_id' => $worker?->current_game_id, 'current_game_date' => $worker?->current_game_date?->toDateString(),
                'worker_host' => $worker?->worker_host, 'worker_pid' => $worker?->worker_pid,
                'heartbeat_at' => $worker?->heartbeat_at?->toIso8601String(), 'error' => $error?->last_error,
                'automatic_repair' => $repair === null ? null : array_intersect_key($repair,
                    array_flip(['game_id', 'source', 'status', 'updated_at', 'message', 'error'])),
                'by_season' => collect(array_unique($seasons))->mapWithKeys(fn ($season): array => [
                    (string) $season => $this->seasonSummary($group->firstWhere('season_id', (string) $season), $available),
                ])->all()];
        }

        return $sources;
    }

    /** Expose read-only per-season status without changing the source-level control scope. */
    private function seasonSummary(?NhlTierOneSourceMonitor $row, bool $available): array
    {
        $executing = $row !== null && in_array($row->status, ['checking', 'pausing'], true)
            && $row->lease_expires_at?->isFuture();
        $status = $row?->status ?? 'paused';
        if (! $executing && in_array($status, ['checking', 'pausing'], true)) {
            $status = $row?->is_enabled ? 'queued' : 'paused';
        }

        return ['available' => $available, 'enabled' => (bool) $row?->is_enabled,
            'status' => $status, 'workers' => $executing ? 1 : 0,
            'processed' => (int) ($row?->processed ?? 0), 'total' => (int) ($row?->total ?? 0),
            'last_checked_at' => $row?->last_checked_at?->toIso8601String(),
            'last_full_checked_at' => $row?->last_full_checked_at?->toIso8601String(),
            'current_game_id' => $executing ? $row->current_game_id : null,
            'current_game_date' => $executing ? $row->current_game_date?->toDateString() : null,
            'worker_host' => $executing ? $row->worker_host : null,
            'worker_pid' => $executing ? $row->worker_pid : null,
            'error' => $row?->last_error];
    }

    /** Use only completed stored games in the monitor's model-independent season scope. */
    private function games(NhlTierOneSourceMonitor $monitor): Builder
    {
        return DB::table('nhl_games')->where('season_id', $monitor->season_id)->where('game_type', $monitor->game_type)
            ->whereIn('game_state', ['OFF', 'FINAL']);
    }

    /** A queued or waiting monitor must never claim that an OS worker is executing. */
    private function clearWorker(): array
    {
        return ['worker_host' => null, 'worker_pid' => null, 'current_game_id' => null, 'current_game_date' => null, 'heartbeat_at' => null];
    }
}
