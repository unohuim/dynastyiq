<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\CheckNhlTierTwoFactsJob;
use App\Jobs\RepairNhlTierTwoFactsJob;
use App\Models\NhlTierTwoFactMonitor;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Own prepared Tier 2 health, bounded monitoring and canonical derived-data recovery. */
class NhlTierTwoFactHealth
{
    public const TYPES = NhlTierTwoFactAudit::TYPES;

    /** Bump when canonical repair processing changes, never for documentation-only deployments. */
    public const REPAIR_PROCESSING_VERSION = 13;

    /** Shared app/worker evidence is independent of each host's default cache. */
    public function cache(): Repository
    {
        return Cache::store('database');
    }

    /** Permit deployment reads before the operational migration has been applied. */
    public function available(): bool
    {
        return Schema::hasTable('nhl_tier_two_fact_monitors');
    }

    /** Retain a stable publication identity across checks and repairs. */
    public function key(string $season, int $type): string
    {
        return 'nhl-tier-two-health:'.$season.':'.$type;
    }

    /** Persist an explicit control request for only the server-validated scopes. */
    public function setEnabled(string $fact, array $seasons, int $type, bool $enabled): void
    {
        abort_unless($this->available(), 409, 'Run the Tier 2 fact-monitor migration before using Play/Pause.');
        abort_unless(in_array($fact, self::TYPES, true), 422, 'Choose a Tier 2 dataset.');
        sort($seasons);
        DB::transaction(function () use ($fact, $seasons, $type, $enabled): void {
            foreach (array_unique($seasons) as $season) {
                $row = NhlTierTwoFactMonitor::firstOrCreate(['fact_type' => $fact, 'season_id' => $season, 'game_type' => $type]);
                $row = NhlTierTwoFactMonitor::whereKey($row->id)->lockForUpdate()->firstOrFail();
                $leased = $row->lease_token !== null && $row->lease_expires_at?->isFuture();
                $executing = $leased && in_array($row->status, ['checking', 'pausing'], true);
                $row->fill(['is_enabled' => $enabled, 'status' => $enabled ? ($executing ? 'checking' : 'queued') : ($executing ? 'pausing' : 'paused'),
                    'next_check_at' => now(), 'last_error' => null, 'failure_count' => 0]);
                if (! $leased || (! $enabled && ! $executing)) {
                    $row->fill(['lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()]);
                }
                $row->save();
            }
        }, 3);
        if ($enabled) {
            DB::afterCommit(fn () => $this->dispatchDue([$fact]));
        }
    }

    /** Admit one checker per dataset across seasons; leases recover abandoned deliveries. */
    public function dispatchDue(array $types = self::TYPES): void
    {
        if (! $this->available()) {
            return;
        }
        $this->cache()->lock('nhl-tier-two-dispatch', 30)->get(function () use ($types): void {
            foreach ($types as $fact) {
                $claim = DB::transaction(function () use ($fact): ?array {
                    if (NhlTierTwoFactMonitor::where('fact_type', $fact)->whereNotNull('lease_token')->where('lease_expires_at', '>', now())->exists()) {
                        return null;
                    }
                    $row = NhlTierTwoFactMonitor::where('fact_type', $fact)->where('is_enabled', true)
                        ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
                        ->orderByRaw(app(NhlPregameDependencies::class)->scopeOrder('two:'.$fact))
                        ->orderBy('next_check_at')->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')
                        ->orderBy('last_checked_at')->orderBy('id')->lockForUpdate()->first();
                    if ($row === null) {
                        return null;
                    }
                    $token = (string) Str::uuid();
                    $row->fill(['status' => 'queued', 'lease_token' => $token, 'lease_expires_at' => now()->addMinutes(3), ...$this->clearWorker()])->save();

                    return [(int) $row->id, $token,
                        app(NhlPregameDependencies::class)->preparedCheckQueue($row->pending_games ?? [])];
                }, 3);
                if ($claim !== null) {
                    try {
                        CheckNhlTierTwoFactsJob::dispatch($claim[0], $claim[1])->onQueue($claim[2]);
                    } catch (\Throwable $error) {
                        $this->failed($claim[0], $claim[1], 'Unable to queue the Tier 2 check.');
                        report($error);
                    }
                }
            }
        });
    }

    /** Check one game, commit its evidence, and yield before the next game. */
    public function work(int $id, string $token): bool
    {
        if (! $this->available()) {
            return false;
        }
        $monitor = NhlTierTwoFactMonitor::find($id);
        if ($monitor === null) {
            return false;
        }

        $executed = false;
        $result = $this->cache()->lock('nhl-tier-two-work:'.$monitor->fact_type, 120)->get(function () use ($id, $token, &$executed): bool {
            $executed = true;
            $row = DB::transaction(function () use ($id, $token): ?NhlTierTwoFactMonitor {
                $row = NhlTierTwoFactMonitor::whereKey($id)->lockForUpdate()->first();
                if ($row === null || $row->lease_token !== $token) {
                    return null;
                }
                if (! $row->is_enabled) {
                    $row->fill(['status' => 'paused', 'lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()])->save();

                    return null;
                }
                $row->fill(['status' => 'checking', 'heartbeat_at' => now(), 'worker_host' => gethostname() ?: 'unknown',
                    'worker_pid' => getmypid(), 'lease_expires_at' => now()->addMinutes(3)])->save();

                return $row;
            }, 3);
            if ($row === null) {
                return false;
            }
            $pending = app(NhlPregameDependencies::class)->nextPending('two:'.$id, $row->pending_games ?? [], 1);
            if ($pending === [] && $row->scan_through_id === 0) {
                $row->fill(['cursor' => 0, 'processed' => 0, 'scan_through_id' => (int) $this->games($row)->max('nhl_game_id'),
                    'total' => $this->games($row)->count()])->save();
            }
            $query = $this->games($row);
            $pending !== [] ? $query->whereIn('nhl_game_id', array_keys($pending))
                : $query->where('nhl_game_id', '>', $row->cursor)->where('nhl_game_id', '<=', $row->scan_through_id);
            $game = $query->orderBy('nhl_game_id')->first();
            $finding = null;
            if ($game !== null) {
                NhlTierTwoFactMonitor::whereKey($id)->where('lease_token', $token)->update([
                    'current_game_id' => $game->nhl_game_id, 'current_game_date' => $game->game_date, 'heartbeat_at' => now()]);
                $finding = app(NhlTierTwoFactAudit::class)->assess((int) $game->nhl_game_id, $row->fact_type);
            }
            $committed = false;
            $continue = DB::transaction(function () use ($id, $token, $row, $pending, $game, $finding, &$committed): bool {
                $fresh = NhlTierTwoFactMonitor::whereKey($id)->lockForUpdate()->firstOrFail();
                if ($fresh->lease_token !== $token) {
                    return false;
                }
                if ($finding !== null) {
                    $this->publish($row->season_id, (int) $row->game_type, $row->fact_type, $finding);
                }
                $remaining = $fresh->pending_games ?? [];
                foreach ($pending as $gameId => $version) {
                    if (app(NhlPregameDependencies::class)->samePendingVersion($remaining[$gameId] ?? null, $version)) {
                        unset($remaining[$gameId]);
                    }
                }
                $fresh->pending_games = $remaining;
                $fresh->total = $this->games($fresh)->count();
                if ($pending === []) {
                    $fresh->cursor = (int) ($game->nhl_game_id ?? $fresh->scan_through_id);
                    $fresh->processed += (int) ($game !== null);
                }
                $more = $this->games($fresh)->where('nhl_game_id', '>', $fresh->cursor)->where('nhl_game_id', '<=', $fresh->scan_through_id)->exists();
                if (! $more && $remaining === []) {
                    $fresh->scan_through_id = 0;
                }
                $saved = $this->cache()->get($this->key($fresh->season_id, (int) $fresh->game_type), []);
                $summary = $this->summarize($saved['rows'] ?? [], (int) $fresh->total, $fresh->fact_type);
                $needsWork = $fresh->total > 0 && ($summary['complete'] < $fresh->total || $summary['pass'] < $fresh->total);
                $continue = $fresh->is_enabled && ($more || $remaining !== []);
                $due = $fresh->is_enabled && ($continue || $needsWork);
                if (app(NhlPregameDependencies::class)->yieldScope('two:'.$fresh->id)) {
                    $continue = false;
                }
                $fresh->fill(['status' => ! $fresh->is_enabled ? 'paused' : ($due ? 'queued' : 'monitoring'),
                    'last_checked_at' => $finding === null ? $fresh->last_checked_at : now(), 'next_check_at' => $due ? now() : now()->addMinute(),
                    'lease_token' => $continue ? $token : null, 'lease_expires_at' => $continue ? now()->addMinutes(3) : null,
                    'last_error' => null, 'failure_count' => 0, ...$this->clearWorker()])->save();
                $committed = true;

                return $continue;
            }, 3);
            if (! $committed) {
                return false;
            }
            if ($finding !== null && $finding['repairable'] && NhlTierTwoFactMonitor::find($id)?->is_enabled) {
                $this->admitRepair($row->season_id, (int) $row->game_type, $row->fact_type, $finding['game_id'], $finding['checked_at'], $id);
            }
            if (! $continue) {
                $this->dispatchDue([$row->fact_type]);
            }

            return $continue;
        });

        return ! $executed || (bool) $result;
    }

    /** Failure callbacks are fenced and retain every committed game finding. */
    public function failed(int $id, string $token, string $message): void
    {
        if (! $this->available()) {
            return;
        }
        DB::transaction(function () use ($id, $token, $message): void {
            $row = NhlTierTwoFactMonitor::whereKey($id)->lockForUpdate()->first();
            if ($row === null || $row->lease_token !== $token) {
                return;
            }
            $count = min(10, (int) $row->failure_count + 1);
            $row->fill(['status' => $row->is_enabled ? 'error' : 'paused', 'failure_count' => $count,
                'last_error' => mb_substr($message, 0, 1000), 'next_check_at' => now()->addSeconds(min(900, 30 * (2 ** $count))),
                'lease_token' => null, 'lease_expires_at' => null, ...$this->clearWorker()])->save();
        }, 3);
    }

    /** Merge only the checked dataset, retaining newer repair findings and the other datasets. */
    public function publish(string $season, int $type, string $fact, array $finding): void
    {
        $key = $this->key($season, $type);
        $this->cache()->lock($key.':lock', 30)->block(5, function () use ($key, $fact, $finding): void {
            $saved = $this->cache()->get($key, ['rows' => []]);
            $prior = $saved['rows'][$finding['game_id']][$fact] ?? null;
            if ($prior === null || $prior['checked_at'] <= $finding['checked_at']) {
                $saved['rows'][$finding['game_id']][$fact] = $finding;
                $this->cache()->forever($key, $saved);
            }
        });
        if (($finding['coverage'] ?? null) === 'complete' && ($finding['quality'] ?? null) === 'pass') {
            app(NhlPregameDependencies::class)->published((int) $finding['game_id']);
        }
    }

    /** Aggregate published findings only; unknown populations never become zero or 100%. */
    public function inventorySummary(?array $inventory): array
    {
        $rows = $seasons = [];
        foreach ($inventory ?? [] as $season => $ids) {
            $saved = $this->cache()->get($this->key((string) $season, 2), []);
            $selected = array_intersect_key($saved['rows'] ?? [], array_flip($ids));
            $rows += $selected;
            $seasons[] = ['season' => (string) $season, 'total' => count($ids), 'facts' => array_combine(self::TYPES,
                array_map(fn ($fact): array => $this->summarize($selected, count($ids), $fact), self::TYPES))];
        }
        $total = $inventory === null ? null : array_sum(array_map('count', $inventory));
        $facts = array_combine(self::TYPES, array_map(fn ($fact): array => $this->summarize($rows, $total, $fact), self::TYPES));
        $complete = count(array_filter($rows, fn ($row): bool => count(array_filter($row,
            fn ($finding): bool => $finding['coverage'] === 'complete')) === count(self::TYPES)));

        return ['available' => $this->available(), 'message' => ! $this->available() ? 'Migration required before Tier 2 monitoring can start.'
            : ($inventory === null ? 'Prepare the shared health inventory before checking Tier 2.' : null),
            'total' => $total, 'complete_games' => $total === null ? null : $complete,
            'latest_assessed_at' => collect($facts)->pluck('last_checked_at')->filter()->max(),
            'facts' => $facts, 'seasons' => $seasons, 'monitors' => $this->monitors(array_map('strval', array_keys($inventory ?? [])), 2)];
    }

    /** Paginated inspector reads use cached findings and never build or validate facts. */
    public function payload(string $season, int $type, string $fact, string $filter, int $page, array $ids, ?int $focusedGameId = null): array
    {
        $saved = $this->cache()->get($this->key($season, $type), []);
        $rows = collect(array_intersect_key($saved['rows'] ?? [], array_flip($ids)))
            ->map(fn ($row) => $row[$fact] ?? null)->filter()->sortByDesc('game_id');
        $rows = $rows->filter(fn ($row): bool => $focusedGameId === null || (int) $row['game_id'] === $focusedGameId);
        $rows = $rows->filter(fn ($row): bool => match ($filter) {
            'quality' => $row['quality'] === 'fail', 'missing', 'partial' => $row['coverage'] === $filter,
            'unchecked' => $row['quality'] === 'unchecked', 'all' => true,
            default => $row['coverage'] !== 'complete' || $row['quality'] !== 'pass',
        })->values();
        $last = max(1, (int) ceil($rows->count() / 20));
        $page = min($last, max(1, $page));
        $games = $rows->forPage($page, 20)->map(fn ($row): array => [...$row,
            'repair' => $this->cache()->get($this->repairKey((int) $row['game_id'], $fact))])->values()->all();
        foreach ($games as &$row) {
            $row['prerequisites'] ??= $this->legacyPrerequisites($row);
            if ($row['repair'] !== null) {
                unset($row['repair']['monitor_id']);
            }
        }
        unset($row);

        return ['games' => $games, 'page' => $page, 'last_page' => $last, 'total' => $rows->count(), 'focused_game_id' => $focusedGameId,
            'summary' => $this->summarize(array_intersect_key($saved['rows'] ?? [], array_flip($ids)), count($ids), $fact)];
    }

    /** Older prepared findings used this exact source-key prefix; unknown prose is never guessed. */
    private function legacyPrerequisites(array $row): array
    {
        $sources = [];
        foreach ($row['unchecked'] ?? [] as $message) {
            if (preg_match('/^Tier 1 (schedule|pbp|boxscore|shifts|players|arenas): (.*)$/s', $message, $match)) {
                $sources[$match[1]] = ['tier' => 1, 'dataset' => $match[1], 'game_id' => (int) $row['game_id'], 'detail' => $match[2]];
            }
        }

        return array_values($sources);
    }

    /** Known source changes coalesce rechecks without enabling any paused dataset. */
    public function gameChanged(int $gameId): void
    {
        if (! $this->available()) {
            return;
        }
        DB::afterCommit(function () use ($gameId): void {
            try {
                $this->markChanged($gameId);
            } catch (\Throwable $error) {
                // The periodic scan recovers missed notifications without failing the source import.
                report($error);
            }
        });
    }

    /** Retain change versions independently of the source import's success callback. */
    private function markChanged(int $gameId): void
    {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        if ($game === null || ! in_array($game->game_state, ['OFF', 'FINAL'], true)) {
            return;
        }
        app(NhlPregameDependencies::class)->changed($gameId);
        DB::transaction(function () use ($game, $gameId): void {
            foreach (NhlTierTwoFactMonitor::where('season_id', $game->season_id)->where('game_type', $game->game_type)
                ->where('is_enabled', true)->orderBy('id')->lockForUpdate()->get() as $row) {
                $pending = $row->pending_games ?? [];
                $pending[$gameId] = (string) Str::uuid();
                $row->fill(['pending_games' => $pending, 'next_check_at' => now()]);
                if ($row->lease_token === null) {
                    $row->status = 'queued';
                }
                $row->save();
            }
        }, 3);
    }

    /** Admit independent game repairs while preserving same-game coalescing and automatic dataset capacity. */
    public function admitRepair(string $season, int $type, string $fact, int $gameId, string $checkedAt, ?int $monitorId = null): ?array
    {
        $key = $this->repairKey($gameId, $fact);

        $admit = function () use ($key, $season, $type, $fact, $gameId, $checkedAt, $monitorId): ?array {
            $finding = $this->cache()->get($this->key($season, $type))['rows'][$gameId][$fact] ?? null;
            if ($finding === null || $finding['checked_at'] !== $checkedAt || ! $finding['repairable']) {
                abort_if($monitorId === null, 409, 'The finding changed or a Tier 1 prerequisite needs repair. Refresh the findings.');

                return null;
            }
            $prior = $this->cache()->get($key);
            $evidence = null;
            if (($prior['updated_at'] ?? '') > now()->subMinutes(15)->toIso8601String()) {
                if (in_array($prior['status'] ?? null, ['queued', 'running'], true)) {
                    return array_diff_key($prior, ['monitor_id' => true]);
                }
                $previous = $this->cache()->get($this->repairAttemptKey($gameId, $fact), []);
                $evidence = $this->repairEvidence($gameId, $fact);
                $changed = isset($previous['source_signature'], $previous['processing_version'])
                    && ($previous['source_signature'] !== $evidence['source_signature']
                        || $previous['processing_version'] !== self::REPAIR_PROCESSING_VERSION);
                if (! $changed) {
                    return array_diff_key($prior, ['monitor_id' => true]);
                }
            }
            $urgentDependency = false;
            if ($monitorId !== null) {
                $monitor = NhlTierTwoFactMonitor::find($monitorId);
                if ($monitor === null || ! $monitor->is_enabled || $monitor->fact_type !== $fact
                    || $monitor->season_id !== $season || (int) $monitor->game_type !== $type) {
                    return null;
                }
                $urgentDependency = $this->urgentPreparedSource($gameId);
                $slot = $this->cache()->get('nhl-tier-two-repair-slot:'.$fact);
                $active = $slot ? $this->cache()->get($slot) : null;
                if (! $urgentDependency && in_array($active['status'] ?? null, ['queued', 'running'], true)
                    && $active['updated_at'] > now()->subMinutes(15)->toIso8601String()) {
                    return null;
                }
            }
            if ($this->importBusy($gameId)) {
                abort_if($monitorId === null, 409, 'This game has an active import. Its facts will be rechecked afterward.');

                return null;
            }
            $evidence ??= $this->repairEvidence($gameId, $fact);
            $attemptKey = $this->repairAttemptKey($gameId, $fact);
            $previous = $this->cache()->get($attemptKey, []);
            $same = ($previous['processing_version'] ?? null) === self::REPAIR_PROCESSING_VERSION
                && ($previous['source_signature'] ?? null) === $evidence['source_signature']
                && ($previous['result_signature'] ?? null) === $evidence['result_signature'];
            if ($monitorId !== null && $same
                && (($previous['status'] ?? null) === 'completed' && ! ($previous['checks_passed'] ?? false)
                    || ($previous['status'] ?? null) === 'failed' && ($previous['attempt_count'] ?? 0) >= 3)) {
                return null;
            }
            $state = ['id' => (string) Str::uuid(), 'game_id' => $gameId, 'fact_type' => $fact, 'status' => 'queued',
                'updated_at' => now()->toIso8601String(), 'monitor_id' => $monitorId, 'error' => null];
            $this->cache()->forever($attemptKey, [...$evidence,
                'repair_id' => $state['id'], 'processing_version' => self::REPAIR_PROCESSING_VERSION,
                'attempt_count' => $same ? (int) ($previous['attempt_count'] ?? 0) + 1 : 1, 'status' => 'queued']);
            $this->cache()->put($key, $state, now()->addDays(2));
            if (! $urgentDependency) {
                $this->cache()->put('nhl-tier-two-repair-slot:'.$fact, $key, now()->addMinutes(20));
            }
            try {
                RepairNhlTierTwoFactsJob::dispatch($season, $type, $gameId, $fact, $state['id']);
            } catch (\Throwable $error) {
                $this->repairFailed($gameId, $fact, $state['id'], 'Unable to queue the fact repair.');
                throw $error;
            }

            return array_diff_key($state, ['monitor_id' => true]);
        };
        $admitGame = fn (): ?array => $this->cache()->lock('nhl-tier-two-repair-admit:game:'.$gameId, 15)->block(3, $admit);

        return $monitorId === null ? $admitGame()
            : $this->cache()->lock('nhl-tier-two-repair-admit:'.$fact, 15)->block(3, $admitGame);
    }

    /** Read the coalesced derived-repair checkpoint without admitting or executing work. */
    public function repairState(int $gameId, string $fact): ?array
    {
        return $this->cache()->get($this->repairKey($gameId, $fact));
    }

    /** Only server-owned active urgent preparation can use independent per-game repair admission. */
    private function urgentPreparedSource(int $gameId): bool
    {
        return app(NhlPreparedPredictionStorage::class)->available()
            && DB::table(NhlPreparedPredictionStorage::BUILDS)->where('stale', false)
                ->whereIn('kind', ['reference', 'pregame'])->whereIn('status', ['queued', 'running', 'waiting'])
                ->where('metadata->urgent', true)->whereJsonContains('metadata->waiting_source_game_ids', $gameId)->exists();
    }

    /** Run existing builders for one game and verify their outputs before publishing health. */
    public function performRepair(string $season, int $type, int $gameId, string $fact, string $id): void
    {
        $key = $this->repairKey($gameId, $fact);
        $state = $this->cache()->get($key);
        if (($state['id'] ?? null) !== $id || ! in_array($state['status'], ['queued', 'running'], true)) {
            return;
        }
        if ($state['monitor_id'] !== null && ! NhlTierTwoFactMonitor::whereKey($state['monitor_id'])->where('is_enabled', true)->exists()) {
            $this->cache()->put($key, [...$state, 'status' => 'cancelled', 'updated_at' => now()->toIso8601String()], now()->addDays(2));

            return;
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('season_id', $season)->where('game_type', $type)->first();
        if ($game === null || $this->importBusy($gameId)) {
            throw new \DomainException('The game is unavailable or an existing import owns it.');
        }
        $attemptKey = $this->repairAttemptKey($gameId, $fact);
        $attempt = $this->cache()->get($attemptKey, []);
        if (($attempt['repair_id'] ?? null) === $id) {
            $this->cache()->forever($attemptKey, [...$attempt, ...$this->repairEvidence($gameId, $fact),
                'processing_version' => self::REPAIR_PROCESSING_VERSION, 'status' => 'running']);
        }
        $before = app(NhlTierTwoFactAudit::class)->assess($gameId, $fact);
        if ($before['blocked']) {
            $this->publish($season, $type, $fact, $before);
            throw new \DomainException('Repair the listed Tier 1 prerequisites before rebuilding derived facts.');
        }
        $this->cache()->put($key, [...$state, 'status' => 'running', 'updated_at' => now()->toIso8601String()], now()->addDays(2));
        if ($before['coverage'] !== 'complete' || $before['quality'] !== 'pass') {
            app(NhlPreparedPredictionInputs::class)->sourcesChanged($gameId);
            if ($fact === 'shot_facts') {
                app(BuildNhlShotAttemptFacts::class)->buildForGame($gameId);
            } else {
                if ($fact === 'game_summaries') {
                    app(SumNHLPlayByPlay::class)->summarize($gameId);
                }
                if ($fact === 'on_ice' && $this->summaryInputsVerified($gameId, $before)) {
                    DB::transaction(function () use ($gameId): void {
                        app()->make(SumNhlGameUnits::class, ['gameId' => $gameId])->sum();
                        $validation = app(ValidateNhlGameSummary::class)->validate($gameId);
                        if ($validation->status === \App\Models\NhlGameValidation::STATUS_FAILED) {
                            throw new \App\Exceptions\NhlGameSummaryValidationFailed(
                                "NHL game {$gameId} summary validation failed with {$validation->mismatch_count} deltas.");
                        }
                    });
                } else {
                    app(NhlGameImportRebuilder::class)->rebuildOnIce($gameId);
                }
            }
            app(NhlPregameDependencies::class)->changed($gameId);
        }
        if (($this->cache()->get($key)['id'] ?? null) !== $id) {
            return;
        }
        $passed = true;
        foreach ($fact === 'shot_facts' ? ['shot_facts'] : ['game_summaries', 'units', 'on_ice'] as $recheck) {
            $finding = app(NhlTierTwoFactAudit::class)->assess($gameId, $recheck);
            $passed = $passed && $finding['coverage'] === 'complete' && $finding['quality'] === 'pass';
            $this->publish($season, $type, $recheck, $finding);
        }
        $attempt = $this->cache()->get($attemptKey, []);
        if (($attempt['repair_id'] ?? null) === $id) {
            $after = $this->repairEvidence($gameId, $fact);
            $this->cache()->forever($attemptKey, [...$attempt,
                'result_signature' => $after['result_signature'], 'status' => 'completed', 'checks_passed' => $passed]);
        }
        $this->cache()->put($key, [...$state, 'status' => 'completed', 'updated_at' => now()->toIso8601String(),
            'message' => 'Derived facts rebuilt and rechecked. Remaining findings stay visible.'], now()->addDays(2));
    }

    /**
     * The unit audit shares all graph/exposure checks with on-ice auditing and
     * returns before summary comparisons. Its fresh pass isolates saved totals.
     * All inputs are checked under the existing exclusive game-import ownership.
     */
    private function summaryInputsVerified(int $gameId, array $before): bool
    {
        if (($before['quality'] ?? null) !== 'fail' || ($before['blocked'] ?? true)
            || ($before['unchecked'] ?? []) !== []) {
            return false;
        }
        foreach (['units', 'shot_facts', 'game_summaries'] as $type) {
            $finding = app(NhlTierTwoFactAudit::class)->assess($gameId, $type);
            if (($finding['coverage'] ?? null) !== 'complete' || ($finding['quality'] ?? null) !== 'pass'
                || ($finding['blocked'] ?? true) || ($finding['unchecked'] ?? []) !== [] || ($finding['issues'] ?? []) !== []
                || ($type === 'units' && (int) ($finding['records'] ?? 0) <= 0)) {
                return false;
            }
        }

        return true;
    }

    /** Preserve failed repair evidence and its retry cooldown without inventing success. */
    public function repairFailed(int $gameId, string $fact, string $id, string $message): void
    {
        $key = $this->repairKey($gameId, $fact);
        $state = $this->cache()->get($key);
        if (($state['id'] ?? null) === $id && ! in_array($state['status'], ['completed', 'cancelled'], true)) {
            $this->cache()->put($key, [...$state, 'status' => 'failed', 'error' => mb_substr($message, 0, 1000),
                'updated_at' => now()->toIso8601String()], now()->addDays(2));
            $attemptKey = $this->repairAttemptKey($gameId, $fact);
            $attempt = $this->cache()->get($attemptKey, []);
            if (($attempt['repair_id'] ?? null) === $id) {
                $this->cache()->forever($attemptKey, [...$attempt, 'status' => 'failed']);
            }
        }
    }

    /** Describe actual execution independently of settings and saved quality. */
    private function monitors(array $seasons, int $type): array
    {
        $rows = $this->available() ? NhlTierTwoFactMonitor::whereIn('season_id', $seasons)->where('game_type', $type)->get() : collect();
        $result = [];
        foreach (self::TYPES as $fact) {
            $group = $rows->where('fact_type', $fact);
            $worker = $group->first(fn ($row): bool => in_array($row->status, ['checking', 'pausing'], true) && $row->lease_expires_at?->isFuture());
            $enabled = $group->where('is_enabled', true)->isNotEmpty();
            $error = $group->firstWhere('status', 'error');
            $slot = $this->cache()->get('nhl-tier-two-repair-slot:'.$fact);
            $repair = $slot ? $this->cache()->get($slot) : null;
            if ($repair !== null && ! $group->contains('id', $repair['monitor_id'] ?? null)) {
                $repair = null;
            }
            $result[$fact] = ['available' => $this->available(), 'enabled' => $enabled,
                'all_enabled' => count($seasons) > 0 && $group->where('is_enabled', true)->count() === count($seasons),
                'status' => $worker?->status ?? ($group->where('is_enabled', true)->contains(fn ($row): bool => in_array($row->status, ['queued', 'checking', 'pausing'], true))
                    ? 'queued' : ($error ? 'error' : ($enabled ? 'monitoring' : 'paused'))),
                'workers' => $worker ? 1 : 0, 'current_game_id' => $worker?->current_game_id,
                'current_game_date' => $worker?->current_game_date?->toDateString(), 'worker_host' => $worker?->worker_host,
                'worker_pid' => $worker?->worker_pid, 'heartbeat_at' => $worker?->heartbeat_at?->toIso8601String(),
                'last_checked_at' => $group->max('last_checked_at')?->toIso8601String(), 'error' => $error?->last_error,
                'automatic_repair' => $repair === null ? null : array_diff_key($repair, ['id' => true, 'monitor_id' => true])];
        }

        return $result;
    }

    /** Summaries use the whole eligible population, including unassessed games. */
    private function summarize(array $rows, ?int $total, string $fact): array
    {
        $findings = collect($rows)->map(fn ($row) => $row[$fact] ?? null)->filter();
        $complete = $findings->where('coverage', 'complete')->count();
        $pass = $findings->where('quality', 'pass')->count();
        $pct = fn (int $count): ?float => $total && $findings->isNotEmpty() ? floor(1000 * $count / $total) / 10 : null;

        return ['total' => $total, 'assessed' => $findings->count(), 'complete' => $complete, 'pass' => $pass,
            'fail' => $findings->where('quality', 'fail')->count(), 'missing' => $findings->where('coverage', 'missing')->count(),
            'partial' => $findings->where('coverage', 'partial')->count(), 'unchecked' => $findings->where('quality', 'unchecked')->count(),
            'unassessed' => $total === null ? null : max(0, $total - $findings->count()),
            'coverage_pct' => $pct($complete), 'confirmed_pct' => $pct($pass),
            'latest_date' => $findings->where('coverage', '<>', 'missing')->max('date'), 'last_checked_at' => $findings->max('checked_at')];
    }

    /** Keep bounded attempt history separate from public repair status and its short display lifetime. */
    private function repairAttemptKey(int $gameId, string $fact): string
    {
        return $this->repairKey($gameId, $fact).':attempt:'.($fact === 'units' ? 'on_ice' : $fact);
    }

    /**
     * Hash one game's stored inputs and outputs, excluding repair clocks and surrogate identities.
     * No provider calls or statistical calculations occur here; this runs only at repair admission/execution.
     *
     * @return array{source_signature:string,result_signature:string}
     */
    private function repairEvidence(int $gameId, string $fact): array
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (is_object($value)) {
                $value = (array) $value;
            }
            if (! is_array($value)) {
                return $value;
            }
            foreach (['created_at', 'updated_at', 'checked_at', 'fetched_at', 'verified_at'] as $field) {
                unset($value[$field]);
            }
            foreach ($value as $key => $child) {
                if (in_array($key, ['metadata', 'details'], true) && is_string($child)) {
                    $child = json_decode($child, true, flags: JSON_THROW_ON_ERROR);
                }
                if ($key === 'metadata' && is_array($child)) {
                    unset($child['penalty_state']);
                    if (isset($child['html_on_ice'])) {
                        unset($child['html_on_ice']['event_id']);
                    }
                }
                $value[$key] = $canonical($child);
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return $value;
        };
        $rows = static function (iterable $values) use ($canonical): array {
            $out = [];
            foreach ($values as $value) {
                $row = (array) $value;
                unset($row['id']);
                $out[] = json_encode($canonical($row), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            }
            sort($out, SORT_STRING);

            return $out;
        };
        $sources = [];
        $sources[] = $rows(DB::table('nhl_games')->where('nhl_game_id', $gameId)->get([
            'nhl_game_id', 'game_state', 'game_type', 'season_id', 'home_team_id', 'away_team_id',
            'home_team_abbrev', 'away_team_abbrev', 'game_date', 'start_time_utc', 'home_team_score', 'away_team_score',
        ]));
        $plays = DB::table('play_by_plays')->where('nhl_game_id', $gameId)->get()->map(function ($play): array {
            $row = (array) $play;
            unset($row['strength']); // Derived by the penalty timeline, not a provider source revision.

            return $row;
        });
        $sources[] = $rows($plays);
        foreach (['nhl_shifts', 'nhl_boxscores', 'nhl_game_source_statuses'] as $table) {
            $sources[] = $rows(DB::table($table)->where('nhl_game_id', $gameId)->get());
        }
        $sources[] = $rows(DB::table('players')->whereIn('nhl_id', DB::table('nhl_boxscores')
            ->where('nhl_game_id', $gameId)->select('nhl_player_id'))->get(['nhl_id', 'position', 'pos_type']));
        $results = [];
        $tables = $fact === 'shot_facts' ? ['nhl_shot_attempts_facts'] : [
            'nhl_game_summaries', 'nhl_player_game_strength_summaries',
            'nhl_unit_game_strength_summaries', 'nhl_unit_game_summaries',
        ];
        foreach ($tables as $table) {
            $values = DB::table($table)->where('nhl_game_id', $gameId)->get()->map(function ($row): array {
                $value = (array) $row;
                unset($value['play_by_play_id'], $value['previous_play_by_play_id'], $value['player_id']);

                return $value;
            });
            $results[] = $rows($values);
        }
        if ($fact !== 'shot_facts') {
            $results[] = $rows(DB::table('nhl_unit_shifts')->where('nhl_game_id', $gameId)->get());
            $results[] = $rows(DB::table('event_unit_shifts as link')->join('play_by_plays as p', 'p.id', '=', 'link.event_id')
                ->join('nhl_unit_shifts as s', 's.id', '=', 'link.unit_shift_id')->where('p.nhl_game_id', $gameId)
                ->get(['p.nhl_event_id', 's.nhl_game_id as shift_game_id', 's.unit_id', 's.period', 's.start_game_seconds', 's.end_game_seconds']));
            $results[] = $rows(DB::table('nhl_unit_players as up')->join('players as p', 'p.id', '=', 'up.player_id')
                ->whereIn('up.unit_id', DB::table('nhl_unit_shifts')->where('nhl_game_id', $gameId)->select('unit_id')
                    ->union(DB::table('nhl_unit_game_strength_summaries')->where('nhl_game_id', $gameId)->select('unit_id'))
                    ->union(DB::table('nhl_unit_game_summaries')->where('nhl_game_id', $gameId)->select('unit_id')))
                ->get(['up.unit_id', 'p.nhl_id']));
        }

        return ['source_signature' => hash('sha256', json_encode($sources, JSON_THROW_ON_ERROR)),
            'result_signature' => hash('sha256', json_encode($results, JSON_THROW_ON_ERROR))];
    }

    /** Group related graph repairs so separate cards cannot rebuild the same game concurrently. */
    private function repairKey(int $gameId, string $fact): string
    {
        return 'nhl-tier-two-repair:'.$gameId.':'.($fact === 'shot_facts' ? 'shots' : 'on-ice');
    }

    /** Preserve active canonical import ownership. */
    private function importBusy(int $gameId): bool
    {
        return DB::table('nhl_import_progress')->where('game_id', (string) $gameId)->where('status', 'running')->exists();
    }

    /** Completed stored games define monitoring scope independently of SAT model roles. */
    private function games(NhlTierTwoFactMonitor $row): \Illuminate\Database\Query\Builder
    {
        return DB::table('nhl_games')->where('season_id', $row->season_id)->where('game_type', $row->game_type)->whereIn('game_state', ['FINAL', 'OFF']);
    }

    /** Clear execution ownership between actual worker claims. */
    private function clearWorker(): array
    {
        return ['worker_host' => null, 'worker_pid' => null, 'heartbeat_at' => null, 'current_game_id' => null, 'current_game_date' => null];
    }
}
