<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\AssessNhlTierOneSourcesJob;
use App\Jobs\RepairNhlTierOneSourceJob;
use App\Models\NhlTierOneSourceMonitor;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Inspect imported NHL evidence independently of models and downstream processing. */
class NhlTierOneHealth
{
    public const SOURCES = ['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas'];
    public const REPAIRABLE = ['schedule', 'pbp', 'boxscore', 'shifts'];

    /** App and worker hosts must read the same prepared assessment. */
    public function cache(): Repository
    {
        return Cache::store('database');
    }

    /** Stable publication identity retains the previous summary during reassessment. */
    public function key(string $season, int $type): string
    {
        return 'nhl-tier-one-health:'.$season.':'.$type;
    }

    /** Prepare a frozen, bounded season selection; duplicate requests reuse active work. */
    public function begin(string $season, int $type, bool $restart = false): array
    {
        $key = $this->key($season, $type);

        return $this->cache()->lock($key.':lock', 120)->block(3, function () use ($key, $season, $type, $restart): array {
            $state = $this->cache()->get($key.':state', []);
            if (in_array($state['status'] ?? null, ['queued', 'running'], true)
                && ($state['updated_at'] ?? '') > now()->subMinutes(5)->toIso8601String()) {
                abort_if($restart, 409, 'An assessment is already active. Wait for it to finish before starting a new one.');
                return $this->publicState($state);
            }
            $checkpoint = $restart ? null : $this->cache()->get($key.':checkpoint');
            if ($checkpoint === null || ! in_array($state['status'] ?? null, ['queued', 'running', 'failed'], true)) {
                $ids = DB::table('nhl_games')->where('season_id', $season)->where('game_type', $type)
                    ->whereIn('game_state', ['FINAL', 'OFF'])->orderBy('game_date')->orderBy('nhl_game_id')->pluck('nhl_game_id')->all();
                abort_if(count($ids) > 10000, 422, 'Choose one season and game type.');
                $checkpoint = ['id' => (string) Str::uuid(), 'ids' => $ids, 'cursor' => 0, 'rows' => []];
                $this->cache()->forever($key.':checkpoint', $checkpoint);
            }
            $state = ['id' => $checkpoint['id'], 'status' => 'queued', 'processed' => $checkpoint['cursor'],
                'total' => count($checkpoint['ids']), 'updated_at' => now()->toIso8601String(), 'error' => null];
            $this->cache()->forever($key.':state', $state);
            try {
                AssessNhlTierOneSourcesJob::dispatch($season, $type, $checkpoint['id']);
            } catch (\Throwable $error) {
                $this->cache()->forever($key.':state', [...$state, 'status' => 'failed',
                    'error' => 'Unable to queue source assessment. Resume assessment to retry.', 'updated_at' => now()->toIso8601String()]);
                throw $error;
            }

            return $this->publicState($state);
        });
    }

    /** Assess at most ten games per delivery without provider calls or derived-fact reads. */
    public function advance(string $season, int $type, string $id): bool
    {
        $key = $this->key($season, $type);

        return (bool) $this->cache()->lock($key.':lock', 120)->get(function () use ($key, $id): bool {
            $checkpoint = $this->cache()->get($key.':checkpoint');
            $state = $this->cache()->get($key.':state', []);
            if (($checkpoint['id'] ?? null) !== $id || ! in_array($state['status'] ?? null, ['queued', 'running'], true)) {
                return true;
            }
            $selected = array_slice($checkpoint['ids'], $checkpoint['cursor'], 10);
            foreach ($selected as $gameId) {
                $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
                if ($game === null || ! in_array($game->game_state, ['FINAL', 'OFF'], true)) {
                    throw new \RuntimeException('The selected game population changed. Start a new assessment after resolving its schedule.');
                }
                $checkpoint['rows'][$gameId] = $this->assessGame($game);
                app(NhlGameVerificationSchedules::class)->recordPage((int) $gameId, $checkpoint['rows'][$gameId]['sources']);
            }
            $checkpoint['cursor'] += count($selected);
            $done = $checkpoint['cursor'] >= count($checkpoint['ids']);
            $state = ['id' => $id, 'status' => 'running',
                'processed' => $checkpoint['cursor'], 'total' => count($checkpoint['ids']),
                'updated_at' => now()->toIso8601String(), 'error' => null];
            $this->cache()->forever($key.':state', $state);
            if (! $done) {
                $this->cache()->forever($key.':checkpoint', $checkpoint);

                return false;
            }
            $this->cache()->forever($key.':checkpoint', $checkpoint);
            $rows = $this->mergeRows($this->cache()->get($key)['rows'] ?? [], $checkpoint['rows']);
            $this->cache()->forever($key, ['id' => $id, 'checked_at' => now()->toIso8601String(),
                'rows' => $rows, 'summary' => $this->summarize($rows)]);
            $this->cache()->forget($key.':checkpoint');
            $this->cache()->forever($key.':state', [...$state, 'status' => 'completed', 'updated_at' => now()->toIso8601String()]);

            return true;
        });
    }

    /** Leave committed assessments and the resumable cursor intact on failure. */
    public function failed(string $season, int $type, string $id): void
    {
        $key = $this->key($season, $type);
        $this->cache()->lock($key.':lock', 120)->block(3, function () use ($key, $id): void {
            $state = $this->cache()->get($key.':state', []);
            if (($state['id'] ?? null) === $id && $state['status'] !== 'completed') {
                $this->cache()->forever($key.':state', [...$state, 'status' => 'failed',
                    'error' => 'Source assessment failed. Resume assessment to continue from its saved checkpoint.',
                    'updated_at' => now()->toIso8601String()]);
            }
        });
    }

    /** Serve prepared values and bounded details; GET never initiates assessment or imports. */
    public function payload(string $season, int $type, ?string $source, string $filter, int $page, ?array $gameIds = null, ?int $focusedGameId = null): array
    {
        $key = $this->key($season, $type);
        $saved = $this->cache()->get($key);
        $state = $this->publicState($this->cache()->get($key.':state', []));
        $scopeRows = $gameIds === null ? ($saved['rows'] ?? []) : array_intersect_key($saved['rows'] ?? [], array_flip($gameIds));
        $rows = collect($scopeRows)->filter(fn ($game): bool => $focusedGameId === null || (int) $game['game_id'] === $focusedGameId)
            ->filter(function ($game) use ($source, $filter): bool {
            $sources = $source === null ? $game['sources'] : array_intersect_key($game['sources'], [$source => true]);
            if ($sources === []) {
                return false;
            }

            return collect($sources)->contains(fn ($row): bool => match ($filter) {
                'missing', 'partial' => $row['coverage'] === $filter,
                'quality' => $row['quality'] === 'fail',
                'unchecked' => $row['quality'] === 'unchecked',
                'issues' => $row['coverage'] !== 'complete' || $row['quality'] !== 'pass',
                default => true,
            });
        })->values();
        $page = min(max(1, $page), max(1, (int) ceil($rows->count() / 20)));
        $games = $rows->forPage($page, 20)->map(function ($row) use ($source): array {
            if ($source !== null) {
                $row['sources'] = array_intersect_key($row['sources'], [$source => true]);
            }
            $row['repair'] = $this->cache()->get('nhl-tier-one-repair:'.$row['game_id']);
            if ($row['repair'] !== null) {
                unset($row['repair']['monitor_id']);
                $row['repair']['stalled'] = in_array($row['repair']['status'], ['queued', 'running'], true)
                    && $row['repair']['updated_at'] <= now()->subMinutes(15)->toIso8601String();
            }

            return $row;
        })->values()->all();

        return ['assessment_id' => $saved['id'] ?? null, 'checked_at' => $saved['checked_at'] ?? null,
            'scope' => 'Completed stored games; undiscovered games require schedule verification.',
            'summary' => $saved === null ? null : $this->summarize($scopeRows, $gameIds === null
                ? max(count($scopeRows), (int) ($saved['summary']['total'] ?? 0)) : count($gameIds)),
            'inventory_total' => $gameIds === null ? null : count($gameIds), 'assessed_games' => count($scopeRows),
            'assessment' => $state, 'games' => $games, 'focused_game_id' => $focusedGameId,
            'monitors' => app(NhlTierOneMonitoring::class)->summary([$season], $type),
            'page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / 20)), 'total' => $rows->count(),
            'seasons' => DB::table('nhl_games')->distinct()->orderByDesc('season_id')->pluck('season_id')->all()];
    }

    /** Combine prepared game evidence for one explicit inventory, never averaging season percentages. */
    public function inventorySummary(?array $inventory): array
    {
        $rows = [];
        $seasons = [];
        $unassessed = 0;
        $total = $inventory === null ? null : array_sum(array_map('count', $inventory));
        foreach ($inventory ?? [] as $season => $ids) {
            $saved = $this->cache()->get($this->key((string) $season, 2));
            $selected = array_intersect_key($saved['rows'] ?? [], array_flip($ids));
            $rows += $selected;
            $fullyAssessed = count(array_filter($selected, fn ($game): bool => count(array_intersect(self::SOURCES, array_keys($game['sources'] ?? []))) === count(self::SOURCES)));
            $unassessed += count($ids) - $fullyAssessed;
            $seasons[] = ['season' => (string) $season, 'total' => count($ids), 'assessed' => $fullyAssessed,
                'checked_at' => $saved['checked_at'] ?? null, 'sources' => $this->summarize($selected, count($ids))['sources']];
        }
        $summary = $this->summarize($rows);
        foreach ($summary['sources'] as $name => &$source) {
            $source['assessed'] = count(array_filter($rows, fn ($game): bool => isset($game['sources'][$name])));
            $source['unassessed'] = $total === null ? null : $total - $source['assessed'];
            $source['total'] = $total;
            $source['coverage_pct'] = $total === null || $total === 0 || $source['assessed'] === 0 ? null : floor(1000 * $source['complete'] / $total) / 10;
            $source['confirmed_pct'] = $total === null || $total === 0 || $source['assessed'] === 0 ? null : floor(1000 * $source['pass'] / $total) / 10;
        }
        unset($source);
        $times = collect($seasons)->pluck('checked_at')->filter();

        $lastSourceCheck = collect($summary['sources'])->pluck('last_checked_at')->filter()->max();

        return ['total' => $total, 'assessed' => $total === null ? 0 : $total - $unassessed, 'unassessed' => $inventory === null ? null : $unassessed,
            'complete_games' => $summary['complete_games'],
            'coverage_pct' => $total === null || $total === 0 || $total === $unassessed ? null : floor(1000 * $summary['complete_games'] / $total) / 10,
            'checked_at' => $times->min(), 'latest_assessed_at' => max($times->max() ?? '', $lastSourceCheck ?? '') ?: null,
            'sources' => $summary['sources'], 'seasons' => $seasons,
            'monitors' => app(NhlTierOneMonitoring::class)->summary(array_map('strval', array_keys($inventory ?? [])))];
    }

    /** Merge independently checked sources without erasing other findings or newer evidence. */
    public function publishSources(string $season, int $type, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $key = $this->key($season, $type);
        $this->cache()->lock($key.':lock', 120)->block(10, function () use ($key, $rows, $season, $type): void {
            $saved = $this->cache()->get($key) ?? ['id' => (string) Str::uuid(), 'checked_at' => null,
                'rows' => app(NhlGameVerificationSchedules::class)->storedRows($season, $type, true)];
            $saved['rows'] = $this->mergeRows($saved['rows'], $rows);
            foreach ($rows as $gameId => $row) {
                $current = array_intersect_key($saved['rows'][$gameId]['sources'], $row['sources']);
                app(NhlGameVerificationSchedules::class)->recordPage((int) $gameId, $current);
            }
            $total = DB::table('nhl_games')->where('season_id', $season)->where('game_type', $type)
                ->whereIn('game_state', ['OFF', 'FINAL'])->count();
            $saved['summary'] = $this->summarize($saved['rows'], $total);
            $this->cache()->forever($key, $saved);
            $checkpoint = $this->cache()->get($key.':checkpoint');
            if ($checkpoint !== null) {
                $checkpoint['rows'] = $this->mergeRows($checkpoint['rows'], array_intersect_key($rows, $checkpoint['rows']));
                $this->cache()->forever($key.':checkpoint', $checkpoint);
            }
        });
        foreach ($rows as $gameId => $row) {
            if (collect($row['sources'] ?? [])->contains(fn ($source): bool => ($source['coverage'] ?? null) === 'complete' && ($source['quality'] ?? null) === 'pass')) {
                app(NhlPregameDependencies::class)->published((int) $gameId);
            }
        }
    }

    /** Restore the previous full denominator without claiming a fresh assessment. */
    public function restoredPublication(string $season, int $type, array $rows): array
    {
        $total = DB::table('nhl_games')->where('season_id', $season)->where('game_type', $type)
            ->whereIn('game_state', ['OFF', 'FINAL'])->count();

        return ['id' => (string) Str::uuid(), 'checked_at' => null, 'rows' => $rows, 'summary' => $this->summarize($rows, $total)];
    }

    /** Prefer the latest source observation when scans and repairs overlap. */
    private function mergeRows(array $saved, array $incoming): array
    {
        foreach ($incoming as $id => $row) {
            $prior = $saved[$id] ?? [];
            $sources = $prior['sources'] ?? [];
            foreach ($sources as &$finding) {
                $finding['checked_at'] ??= $prior['checked_at'] ?? '';
            }
            unset($finding);
            foreach ($row['sources'] as $source => $finding) {
                $checked = $finding['checked_at'] ?? $row['checked_at'];
                $previous = $sources[$source]['checked_at'] ?? ($prior['checked_at'] ?? '');
                if ($checked >= $previous) {
                    $sources[$source] = [...$finding, 'checked_at' => $checked];
                }
            }
            $saved[$id] = [...$prior, ...$row, 'sources' => $sources,
                'checked_at' => max($prior['checked_at'] ?? '', $row['checked_at'])];
        }

        return $saved;
    }

    /** Validate a displayed finding before admitting a source-only, per-game repair. */
    public function repair(string $season, int $type, string $assessmentId, int $gameId, string $source, ?int $monitorId = null): array
    {
        return $this->admitRepair($season, $type, $assessmentId, $gameId, $source, $monitorId);
    }

    /** Explicit source refresh for a saved derived conflict, without inventing a Tier One failure. */
    public function refreshShiftConflict(string $season, int $type, string $assessmentId, int $gameId): array
    {
        abort_unless($type === 2 && DB::table('nhl_games')->where('nhl_game_id', $gameId)
            ->where('season_id', $season)->where('game_type', 2)->whereIn('game_state', ['FINAL', 'OFF'])->exists(),
            422, 'Choose a completed regular-season game in this source scope.');
        abort_unless($this->hasShiftConflict($season, $type, $gameId), 422, 'A recent saved raw-shift conflict is required.');

        return $this->admitRepair($season, $type, $assessmentId, $gameId, 'shifts', null, true);
    }

    /** Retain identical source admission, import ownership and queue fencing for both explicit intents. */
    private function admitRepair(string $season, int $type, string $assessmentId, int $gameId, string $source, ?int $monitorId = null, bool $shiftConflict = false): array
    {
        $saved = $this->cache()->get($this->key($season, $type));
        abort_unless(($saved['id'] ?? null) === $assessmentId, 409, 'The assessment changed. Refresh Sources before repairing.');
        $finding = $saved['rows'][$gameId]['sources'][$source] ?? null;
        abort_unless(in_array($source, self::REPAIRABLE, true) && $finding !== null
            && ($finding['coverage'] !== 'complete' || $finding['quality'] !== 'pass'
                || $shiftConflict && $this->hasShiftConflict($season, $type, $gameId)), 422, 'Choose a repairable source finding.');
        $key = 'nhl-tier-one-repair:'.$gameId;

        return $this->cache()->lock($key.':lock', 10)->block(3, function () use ($key, $season, $type, $gameId, $source, $assessmentId, $monitorId, $shiftConflict): array {
            $prior = $this->cache()->get($key);
            if (in_array($prior['status'] ?? null, ['queued', 'running'], true)
                && ($prior['updated_at'] ?? '') > now()->subMinutes(15)->toIso8601String()) {
                return $prior;
            }
            $current = $this->cache()->get($this->key($season, $type));
            $finding = $current['rows'][$gameId]['sources'][$source] ?? null;
            abort_unless(($current['id'] ?? null) === $assessmentId, 409, 'The assessment changed. Refresh Sources before repairing.');
            abort_if($shiftConflict && ! $this->hasShiftConflict($season, $type, $gameId), 409, 'The saved shift conflict changed. Refresh the finding.');
            abort_unless($finding !== null && ($finding['coverage'] !== 'complete' || $finding['quality'] !== 'pass'
                || $shiftConflict && $this->hasShiftConflict($season, $type, $gameId)),
                422, 'This source no longer has the displayed finding. Refresh Sources.');
            $this->assertGameIdle($gameId);
            if ($monitorId !== null) {
                abort_unless(NhlTierOneSourceMonitor::query()->whereKey($monitorId)->where('source', $source)
                    ->where('season_id', $season)->where('game_type', $type)->where('is_enabled', true)->exists(),
                    409, 'Automatic source monitoring was paused.');
            }
            $state = ['id' => (string) Str::uuid(), 'game_id' => $gameId, 'source' => $source,
                'status' => 'queued', 'updated_at' => now()->toIso8601String(), 'error' => null,
                ...($shiftConflict ? ['reason' => 'tier_two_shift_conflict'] : []),
                ...($monitorId === null ? [] : ['monitor_id' => $monitorId])];
            $this->cache()->forever($key, $state);
            try {
                RepairNhlTierOneSourceJob::dispatch($season, $type, $gameId, $source, $state['id'], $monitorId);
            } catch (\Throwable $error) {
                $this->repairFailed($gameId, $state['id']);
                throw $error;
            }

            return $state;
        });
    }

    /** Only recent saved raw-interval disagreements justify an otherwise healthy shift refresh. */
    private function hasShiftConflict(string $season, int $type, int $gameId): bool
    {
        $two = app(NhlTierTwoFactHealth::class);
        $row = $two->cache()->get($two->key($season, $type), [])['rows'][$gameId] ?? [];
        foreach (['on_ice', 'units'] as $dataset) {
            $finding = $row[$dataset] ?? [];
            if (($finding['quality'] ?? null) !== 'fail' || ($finding['blocked'] ?? false)
                || strtotime($finding['checked_at'] ?? '') < now()->subMinutes(30)->timestamp
                || strtotime($finding['checked_at'] ?? '') > now()->timestamp) {
                continue;
            }
            foreach ($finding['issues'] ?? [] as $issue) {
                if (preg_match('/^Player \d+(?: (?:lacks raw shift coverage|in the NHL event roster lacks raw shift coverage|raw shift participation disagrees with the NHL event roster|has an event link outside every raw shift)|: NHL event roster (?:lists this player outside the raw shifts|excludes this player despite positive raw exposure))/', $issue)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Admit at most one automatic repair per source; failed or unchanged games cool down for fifteen minutes. */
    public function queueAutomaticRepair(int $monitorId, array $gameIds): void
    {
        $monitor = NhlTierOneSourceMonitor::find($monitorId);
        if ($monitor === null || ! $monitor->is_enabled || ! in_array($monitor->source, self::REPAIRABLE, true)) {
            return;
        }
        $slotKey = 'nhl-tier-one-auto-repair:'.$monitor->source;
        $this->cache()->lock($slotKey.':lock', 10)->get(function () use ($monitor, $gameIds, $slotKey): void {
            $activeGame = $this->cache()->get($slotKey);
            $active = $activeGame === null ? null : $this->cache()->get('nhl-tier-one-repair:'.$activeGame);
            if (in_array($active['status'] ?? null, ['queued', 'running'], true)
                && ($active['updated_at'] ?? '') > now()->subMinutes(15)->toIso8601String()) {
                return;
            }
            $saved = $this->cache()->get($this->key($monitor->season_id, (int) $monitor->game_type));
            foreach ($gameIds as $gameId) {
                $finding = $saved['rows'][$gameId]['sources'][$monitor->source] ?? null;
                if ($finding === null || ($finding['coverage'] === 'complete' && $finding['quality'] === 'pass')) {
                    continue;
                }
                $prior = $this->cache()->get('nhl-tier-one-repair:'.$gameId);
                if (($prior['updated_at'] ?? '') > now()->subMinutes(15)->toIso8601String()) {
                    continue;
                }
                try {
                    $state = $this->repair($monitor->season_id, (int) $monitor->game_type, $saved['id'],
                        (int) $gameId, $monitor->source, (int) $monitor->id);
                    $this->cache()->put($slotKey, (int) $state['game_id'], now()->addMinutes(20));

                    return;
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                    if (! in_array($error->getStatusCode(), [409, 422], true)) {
                        throw $error;
                    }
                    // Changed findings, paused controls and active imports are retried on a later scan.
                }
            }
        });
    }

    /** Existing canonical imports and live processing retain exclusive game ownership. */
    private function assertGameIdle(int $gameId): void
    {
        abort_if(DB::table('nhl_import_progress')->where('game_id', (string) $gameId)->where('status', 'running')->exists(),
            409, 'This game has an active import stage. Inspect its run in Imports, then finish or recover that work before repairing a source.');
    }

    /** Execute only the chosen source service, retaining its existing reconciliation semantics. */
    public function performRepair(string $season, int $type, int $gameId, string $source, string $id): void
    {
        $repairKey = 'nhl-tier-one-repair:'.$gameId;
        $state = $this->cache()->get($repairKey);
        if (($state['id'] ?? null) !== $id || ! in_array($state['status'], ['queued', 'running'], true)) {
            return;
        }
        if (isset($state['monitor_id']) && ! NhlTierOneSourceMonitor::query()->whereKey($state['monitor_id'])
            ->where('source', $source)->where('season_id', $season)->where('game_type', $type)->where('is_enabled', true)->exists()) {
            $this->cache()->forever($repairKey, [...$state, 'status' => 'cancelled', 'updated_at' => now()->toIso8601String(),
                'message' => 'Automatic repair cancelled because monitoring was paused.']);

            return;
        }
        $this->assertGameIdle($gameId);
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->where('season_id', $season)->where('game_type', $type)
            ->whereIn('game_state', ['FINAL', 'OFF'])->first();
        abort_if($game === null, 409, 'The game is no longer eligible for this source repair.');
        $this->cache()->forever($repairKey, [...$state, 'status' => 'running', 'updated_at' => now()->toIso8601String()]);
        if (($state['reason'] ?? null) === 'tier_two_shift_conflict') {
            app(NhlPregameDependencies::class)->changed($gameId);
        }
        match ($source) {
            'pbp' => app(ImportNHLPlayByPlay::class)->import($gameId),
            'boxscore' => app(ImportNhlBoxscore::class)->import($gameId),
            'shifts' => app(ImportNhlShifts::class)->import((string) $gameId),
            'schedule' => app(NhlScheduleRefresh::class)->refreshDate($game->game_date),
            default => throw new \InvalidArgumentException('Unsupported Tier 1 source repair.'),
        };
        if (($this->cache()->get($repairKey)['id'] ?? null) !== $id) {
            return;
        }
        $fresh = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        $row = $this->assessGame($fresh ?? $game, $id);
        $this->publishSources($season, $type, [$gameId => $row]);
        app(NhlTierTwoFactHealth::class)->gameChanged($gameId);
        $this->cache()->forever($repairKey, [...$state, 'status' => 'completed', 'updated_at' => now()->toIso8601String(),
            'message' => 'Source refreshed and rechecked. Remaining findings are still shown.']);
        if (($state['reason'] ?? null) === 'tier_two_shift_conflict') {
            $two = app(NhlTierTwoFactHealth::class);
            $finding = app(NhlTierTwoFactAudit::class)->assess($gameId, 'on_ice');
            $two->publish($season, $type, 'on_ice', $finding);
            if (($finding['repairable'] ?? false) && ! ($finding['blocked'] ?? false)
                && ($finding['coverage'] !== 'complete' || $finding['quality'] !== 'pass')) {
                $two->admitRepair($season, $type, 'on_ice', $gameId, $finding['checked_at']);
            }
        }
    }

    /** Failed source work remains visible and never evicts the last assessment. */
    public function repairFailed(int $gameId, string $id): void
    {
        $key = 'nhl-tier-one-repair:'.$gameId;
        $state = $this->cache()->get($key);
        if (($state['id'] ?? null) === $id && $state['status'] !== 'completed') {
            $this->cache()->forever($key, [...$state, 'status' => 'failed', 'updated_at' => now()->toIso8601String(),
                'error' => 'Source repair failed. Inspect the job error in Horizon, then retry this source.']);
        }
    }

    /** Assess raw ingestion and shared references only; no SAT, unit or on-ice tables are read. */
    public function assessGame(object $game, ?string $ignoreRepairId = null, ?string $onlySource = null): array
    {
        $checkStartedAt = now()->format('Y-m-d\TH:i:s.vP');
        $id = (int) $game->nhl_game_id;
        $importing = $this->sourceWriting($id, $ignoreRepairId);
        $plays = $onlySource === null || in_array($onlySource, ['pbp', 'boxscore', 'players'], true)
            ? DB::table('play_by_plays')->where('nhl_game_id', $id)->whereNull('withdrawn_at')->get([
            'nhl_event_id', 'period', 'period_type', 'type_desc_key', 'event_owner_team_id', 'shooting_player_id',
            'scoring_player_id', 'goalie_in_net_player_id', 'assist1_player_id', 'assist2_player_id', 'blocking_player_id',
            'hitting_player_id', 'hittee_player_id', 'fo_winning_player_id', 'fo_losing_player_id', 'nhl_player_id',
            'committed_by_player_id', 'drawn_by_player_id', 'shot_type', 'updated_at',
        ]) : collect();
        $boxes = $onlySource === null || in_array($onlySource, ['boxscore', 'shifts', 'players'], true)
            ? DB::table('nhl_boxscores')->where('nhl_game_id', $id)->get() : collect();
        $shifts = $onlySource === null || in_array($onlySource, ['shifts', 'players'], true)
            ? DB::table('nhl_shifts')->where('nhl_game_id', $id)->get(['nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds', 'updated_at']) : collect();
        $provider = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $id)->get(['source', 'status', 'reason', 'details', 'checked_at'])->keyBy('source');
        $state = $onlySource === null || in_array($onlySource, ['pbp', 'boxscore'], true)
            ? DB::table('nhl_pbp_processing_states')->where('nhl_game_id', $id)
                ->first(['pending_version', 'processed_version', 'pending_payload', 'removal_candidate', 'last_error']) : null;
        $snapshot = json_decode($state->pending_payload ?? '{}', true);
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $sources = [];
        $scheduleIssues = [];
        foreach (['start_time_utc', 'home_team_id', 'away_team_id', 'home_team_score', 'away_team_score', 'home_team_sog', 'away_team_sog'] as $field) {
            if ($game->{$field} === null) {
                $scheduleIssues[] = 'Missing '.$field;
            }
        }
        if ($game->home_team_id === $game->away_team_id) {
            $scheduleIssues[] = 'Home and away team identities are identical.';
        }
        if ((int) $game->home_team_id <= 0 || (int) $game->away_team_id <= 0) {
            $scheduleIssues[] = 'Both teams require positive NHL identities.';
        }
        foreach (['home_team_score', 'away_team_score', 'home_team_sog', 'away_team_sog'] as $field) {
            if ($game->{$field} !== null && $game->{$field} < 0) {
                $scheduleIssues[] = 'Negative '.$field;
            }
        }
        $sources['schedule'] = $this->result(true, $scheduleIssues, [], $game->updated_at, 1, $scheduleIssues !== []);
        $boxIssues = $playIssues = $shiftIssues = [];
        $boxUnknown = $playUnknown = $shiftUnknown = [];
        $boxIncomplete = $playIncomplete = $shiftIncomplete = false;
        $normalizer = app(NhlPbpEventNormalizer::class);
        $boxscoreEvents = $this->acceptedBoxscoreEvents($id, $plays, $state, $snapshot);
        $roster = collect($snapshot['rosterSpots'] ?? [])->filter(fn ($player): bool => isset($player['playerId'], $player['teamId']));
        foreach ([$game->home_team_id, $game->away_team_id] as $teamId) {
            $expectedRoster = $roster->where('teamId', $teamId);
            if ($expectedRoster->isEmpty()) {
                $boxUnknown[] = 'No accepted roster manifest verifies all boxscore participants for team '.$teamId.'.';
            }
            foreach ($expectedRoster as $player) {
                if (! $boxes->contains(fn ($box): bool => (int) $box->nhl_player_id === (int) $player['playerId'] && (int) $box->nhl_team_id === (int) $teamId)) {
                    $boxIssues[] = 'Accepted roster player '.$player['playerId'].' is missing from team '.$teamId.' boxscore rows.';
                    $boxIncomplete = true;
                }
            }
        }
        $shootout = $game->period_type === 'SO' || data_get(json_decode($game->game_outcome ?? '{}', true), 'lastPeriodType') === 'SO';
        foreach (['home', 'away'] as $side) {
            $team = (int) $game->{$side.'_team_id'};
            $teamBoxes = $boxes->where('nhl_team_id', $team);
            if ($teamBoxes->isEmpty()) {
                $boxIssues[] = 'No '.$side.' team boxscore participants.';
                $boxIncomplete = true;
            }
            $goalies = $teamBoxes->filter(fn ($box): bool => strtoupper((string) $box->position) === 'G');
            if (! $goalies->contains(fn ($box): bool => $box->toi_seconds > 0)) {
                $boxIssues[] = 'No '.$side.' active goalie with recorded ice time.';
                $boxIncomplete = true;
            }
            $skaters = $teamBoxes->reject(fn ($box): bool => strtoupper((string) $box->position) === 'G');
            if ($teamBoxes->contains(fn ($box): bool => empty($box->position))) {
                $boxUnknown[] = 'Player positions are missing; skater/goalie reconciliation is incomplete.';
            } elseif ($teamBoxes->isNotEmpty()) {
                $goalieShots = $goalies->sum(function ($goalie) use ($boxscoreEvents, $normalizer, $team): int {
                    // The goalie boxscore feed omits offensive SOG. Retain a supplied total;
                    // otherwise use exact, accepted PBP evidence for this team's goalie.
                    return (int) $goalie->sog > 0 ? (int) $goalie->sog : $boxscoreEvents
                        ->where('event_owner_team_id', $team)->filter(fn ($play): bool => $normalizer->isShotOnGoal($play)
                            && (int) ($play->shooting_player_id ?? $play->scoring_player_id) === (int) $goalie->nhl_player_id)->count();
                });
                if ($game->{$side.'_team_sog'} !== null && (int) $skaters->sum('sog') + $goalieShots !== (int) $game->{$side.'_team_sog'}) {
                    $boxIssues[] = $side.' skater SOG do not match the game total.';
                }
                $expected = (int) $game->{$side.'_team_score'} - ($shootout && $game->{$side.'_team_score'} > $game->{($side === 'home' ? 'away' : 'home').'_team_score'} ? 1 : 0);
                $goalieGoals = $goalies->sum(function ($goalie) use ($boxscoreEvents, $team): int {
                    // NHL goalie boxscores can omit offensive goals, including goalie empty-net goals.
                    return (int) $goalie->goals > 0 ? (int) $goalie->goals : $boxscoreEvents
                        ->where('event_owner_team_id', $team)->where('type_desc_key', 'goal')
                        ->where('scoring_player_id', (int) $goalie->nhl_player_id)->count();
                });
                if ($game->{$side.'_team_score'} !== null && (int) $skaters->sum('goals') + $goalieGoals !== $expected) {
                    $boxIssues[] = $side.' skater goals do not match the game total (excluding shootout credit).';
                }
            }
            $teamPlays = $plays->where('event_owner_team_id', $team)->reject(fn ($play): bool => $play->period_type === 'SO');
            if ($plays->isNotEmpty() && $game->{$side.'_team_sog'} !== null
                && $teamPlays->filter(fn ($play): bool => $normalizer->isShotOnGoal($play))->count() !== (int) $game->{$side.'_team_sog'}) {
                $playIssues[] = $side.' PBP shots on goal do not match the game total.';
            }
            if ($plays->isNotEmpty() && $game->{$side.'_team_score'} !== null) {
                $expectedGoals = (int) $game->{$side.'_team_score'} - ($shootout && $game->{$side.'_team_score'} > $game->{($side === 'home' ? 'away' : 'home').'_team_score'} ? 1 : 0);
                if ($teamPlays->where('type_desc_key', 'goal')->count() !== $expectedGoals) {
                    $playIssues[] = $side.' PBP goals do not match the game total (excluding shootout credit).';
                }
            }
        }
        foreach ($boxes as $box) {
            if ($box->nhl_player_id === null || $box->toi_seconds === null || $box->toi_seconds < 0 || $box->goals < 0 || $box->sog < 0) {
                $boxIssues[] = 'Missing player identity/time or invalid boxscore totals.';
                $boxIncomplete = $boxIncomplete || $box->nhl_player_id === null || $box->toi_seconds === null;
            }
            if (strtoupper((string) $box->position) === 'G') {
                $opponent = (int) $box->nhl_team_id === (int) $game->home_team_id ? (int) $game->away_team_id : (int) $game->home_team_id;
                $nonShotGoals = $boxscoreEvents->where('goalie_in_net_player_id', $box->nhl_player_id)
                    ->where('event_owner_team_id', $opponent)->where('type_desc_key', 'goal')
                    ->filter(fn ($play): bool => $normalizer->isBoxscoreComparable($play) && ! $normalizer->isShotOnGoal($play))->count();
                if ($box->saves + $box->goals_against !== $box->shots_against + $nonShotGoals) {
                    $boxIssues[] = 'Goalie '.$box->nhl_player_id.': saves plus goals against differ from shots against.';
                }
            }
        }
        if ($plays->contains(fn ($play): bool => $play->nhl_event_id === null || $play->period === null || empty($play->type_desc_key))
            || $plays->pluck('nhl_event_id')->duplicates()->isNotEmpty()) {
            $playIssues[] = 'Missing or duplicate event identities, event type or period.';
            $playIncomplete = true;
        }
        if ($state === null || $state->pending_version <= 0) {
            $playUnknown[] = 'No accepted-snapshot checkpoint proves the entire PBP feed was applied.';
        } elseif ($state->processed_version < $state->pending_version || $state->removal_candidate !== null || $state->last_error !== null) {
            $playIssues[] = 'A PBP revision, event removal or import error remains unresolved.';
        } else {
            $expectedIds = collect($snapshot['plays'] ?? [])->pluck('eventId')->map('strval')->sort()->values()->all();
            if ($expectedIds === []) {
                $playUnknown[] = 'Accepted snapshot has no event manifest for reconciliation.';
            } elseif ($expectedIds !== $plays->pluck('nhl_event_id')->map('strval')->sort()->values()->all()) {
                $playIssues[] = 'Stored active event IDs differ from the last accepted provider snapshot.';
                $playIncomplete = $playIncomplete || array_diff($expectedIds, $plays->pluck('nhl_event_id')->map('strval')->all()) !== [];
            }
        }
        foreach ($shifts as $shift) {
            if ($shift->nhl_player_id === null || $shift->period < 1 || $shift->shift_start_seconds < 0
                || $shift->shift_end_seconds <= $shift->shift_start_seconds) {
                $shiftIssues[] = 'Invalid player, period or non-positive shift interval.';
                $shiftIncomplete = true;
            }
        }
        foreach ($shifts->groupBy(fn ($shift) => $shift->nhl_player_id.':'.$shift->period) as $playerShifts) {
            $end = null;
            foreach ($playerShifts->sortBy([['shift_start_seconds', 'asc'], ['shift_end_seconds', 'asc']]) as $shift) {
                if ($end !== null && (int) $shift->shift_start_seconds < $end
                    && (int) $shift->shift_end_seconds > (int) $shift->shift_start_seconds) {
                    $shiftIssues[] = 'Player '.$shift->nhl_player_id.' has overlapping source shifts in period '.$shift->period.'.';
                    break;
                }
                $end = max($end ?? 0, (int) $shift->shift_end_seconds);
            }
        }
        $shiftDetails = json_decode($provider->get('shifts')->details ?? '{}', true);
        $unusedGoalies = is_array($shiftDetails) ? ($shiftDetails['unused_goalie_appearances'] ?? []) : [];
        $reconciledGoalies = [];
        $verifiedUnusedGoalies = null;
        foreach ($boxes->where('toi_seconds', '>', 0) as $box) {
            if (! $shifts->contains(fn ($shift): bool => $shift->nhl_player_id === $box->nhl_player_id && $shift->shift_end_seconds > $shift->shift_start_seconds)) {
                $reconciliation = $unusedGoalies[(string) $box->nhl_player_id] ?? null;
                if (is_array($reconciliation) && ($provider->get('shifts')->status ?? null) === 'available'
                    && ($reconciliation['reason'] ?? null) === 'unused_goalie_one_second_boxscore'
                    && strtoupper((string) $box->position) === 'G' && (int) $box->toi_seconds === 1
                    && is_string($shiftDetails['unused_goalie_evidence'] ?? null)) {
                    $verifiedUnusedGoalies ??= ImportNhlShifts::verifiedUnusedGoalieIds($id);
                    if (in_array((int) $box->nhl_player_id, $verifiedUnusedGoalies, true)) {
                        $reconciledGoalies[] = $reconciliation;
                        continue;
                    }
                }
                $shiftIssues[] = 'Player '.$box->nhl_player_id.' has official ice time but no usable shift interval.';
                $shiftIncomplete = true;
            }
        }
        if ($boxes->isEmpty()) {
            $shiftUnknown[] = 'Import the official boxscore to verify shift participant coverage.';
        }
        $sources['pbp'] = $this->result($plays->isNotEmpty(), $playIssues, $playUnknown, $plays->max('updated_at'), $plays->count(), $playIncomplete);
        $sources['boxscore'] = $this->result($boxes->isNotEmpty(), $boxIssues, $boxUnknown, $boxes->max('updated_at'), $boxes->count(), $boxIncomplete);
        $sources['shifts'] = $this->result($shifts->isNotEmpty(), $shiftIssues, $shiftUnknown, $shifts->max('updated_at'), $shifts->count(), $shiftIncomplete);
        $sources['shifts']['reconciliations'] = $reconciledGoalies;
        $playerIds = $boxes->pluck('nhl_player_id')->merge($shifts->pluck('nhl_player_id'));
        foreach (['shooting_player_id', 'scoring_player_id', 'goalie_in_net_player_id', 'assist1_player_id', 'assist2_player_id',
            'blocking_player_id', 'hitting_player_id', 'hittee_player_id', 'fo_winning_player_id', 'fo_losing_player_id',
            'nhl_player_id', 'committed_by_player_id', 'drawn_by_player_id'] as $field) {
            $playerIds = $playerIds->merge($plays->pluck($field));
        }
        $playerIds = $playerIds->filter(fn ($value): bool => $value !== null && (int) $value > 0)->unique()->values();
        $known = $onlySource === null || $onlySource === 'players'
            ? DB::table('players')->whereIn('nhl_id', $playerIds)->get(['nhl_id', 'first_name', 'last_name', 'updated_at']) : collect();
        $unknownIds = $playerIds->diff($known->pluck('nhl_id'))->values()->all();
        $playerIssues = $unknownIds ? ['Unresolved NHL player IDs: '.implode(', ', $unknownIds)] : [];
        if ($known->contains(fn ($player): bool => empty($player->last_name))) {
            $playerIssues[] = 'A referenced canonical player has no last name.';
        }
        if ($known->pluck('nhl_id')->duplicates()->isNotEmpty()) {
            $playerIssues[] = 'A referenced NHL ID resolves to multiple canonical players.';
        }
        $sources['players'] = $this->result($known->isNotEmpty(), $playerIssues,
            $playerIds->isEmpty() ? ['Import participants/events before identity coverage can be assessed.'] : [], $known->max('updated_at'), $known->count(), $playerIssues !== []);
        $arena = $onlySource === null || $onlySource === 'arenas'
            ? DB::table('nhl_arena_locations')->where('nhl_team_id', $game->home_team_id)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $game->game_date))
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $game->game_date))
            ->orderByDesc('effective_from')->first() : null;
        $arenaIssues = $arena === null ? ['No arena reference for home team '.$game->home_team_id.' on '.$game->game_date] : [];
        if ($arena !== null && (! is_numeric($arena->latitude) || ! is_numeric($arena->longitude)
            || abs((float) $arena->latitude) > 90 || abs((float) $arena->longitude) > 180)) {
            $arenaIssues[] = 'Arena coordinates are missing or outside valid latitude/longitude ranges.';
        }
        $sources['arenas'] = $this->result($arena !== null, $arenaIssues, [], $arena->updated_at ?? null, $arena === null ? 0 : 1, $arenaIssues !== []);
        foreach ($sources as $source => &$result) {
            $result['provider'] = isset($provider[$source]) ? (array) $provider[$source] : null;
        }
        unset($result);
        if ($onlySource !== null) {
            $sources = array_intersect_key($sources, [$onlySource => true]);
        }
        $importing = $importing || $this->sourceWriting($id, $ignoreRepairId);
        if ($importing) {
            foreach ($sources as &$result) {
                $result['quality'] = 'unchecked';
                $result['unchecked'][] = 'A source import was running during this check. Reassess after it finishes before treating these findings as settled.';
            }
            unset($result);
        }

        foreach ($sources as &$source) {
            $source['checked_at'] = $checkStartedAt;
        }
        unset($source);

        return ['game_id' => $id, 'date' => $game->game_date, 'away' => $game->away_team_abbrev ?? (string) $game->away_team_id,
            'home' => $game->home_team_abbrev ?? (string) $game->home_team_id, 'checked_at' => $checkStartedAt,
            'importing' => $importing, 'sources' => $sources];
    }

    /**
     * Admit boxscore exceptions only from settled, same-game provider events matching active stored PBP.
     *
     * @param Collection<int,object> $plays
     * @param array<string,mixed> $snapshot
     * @return Collection<int,object>
     */
    private function acceptedBoxscoreEvents(int $gameId, Collection $plays, ?object $state, array $snapshot): Collection
    {
        if ($state === null || (int) $state->pending_version <= 0 || (int) $state->processed_version !== (int) $state->pending_version
            || $state->removal_candidate !== null || $state->last_error !== null || (int) ($snapshot['id'] ?? 0) !== $gameId) {
            return collect();
        }
        $events = collect($snapshot['plays'] ?? []);
        $ids = $events->pluck('eventId')->map('strval');
        if ($ids->isEmpty() || $ids->contains('') || $ids->duplicates()->isNotEmpty()
            || $ids->sort()->values()->all() !== $plays->pluck('nhl_event_id')->map('strval')->sort()->values()->all()) {
            return collect();
        }
        $events = $events->keyBy('eventId');

        return $plays->filter(function ($play) use ($events): bool {
            $event = $events->get($play->nhl_event_id);
            if (! is_array($event) || ($event['typeDescKey'] ?? null) !== $play->type_desc_key
                || ! in_array($play->period_type, ['REG', 'OT'], true)
                || (int) data_get($event, 'periodDescriptor.number') !== (int) $play->period
                || data_get($event, 'periodDescriptor.periodType') !== $play->period_type
                || data_get($event, 'details.shotType') !== $play->shot_type) {
                return false;
            }
            foreach (['event_owner_team_id' => 'eventOwnerTeamId', 'shooting_player_id' => 'shootingPlayerId',
                'scoring_player_id' => 'scoringPlayerId', 'goalie_in_net_player_id' => 'goalieInNetId'] as $stored => $raw) {
                if ((int) ($play->{$stored} ?? 0) !== (int) data_get($event, 'details.'.$raw, 0)) {
                    return false;
                }
            }

            return true;
        });
    }

    /** Source mutation makes an assessment provisional; derived-stage activity is separate. */
    private function sourceWriting(int $gameId, ?string $ignoreRepairId): bool
    {
        $repair = $this->cache()->get('nhl-tier-one-repair:'.$gameId);

        return (($repair['status'] ?? null) === 'running' && ($repair['id'] ?? null) !== $ignoreRepairId)
            || DB::table('nhl_import_progress')->where('game_id', (string) $gameId)->whereIn('import_type', ['pbp', 'boxscore', 'shifts'])
                ->where('status', 'running')->exists();
    }

    /** Coverage describes stored evidence; quality remains unchecked when proof is unavailable. */
    private function result(bool $present, array $issues, array $unknown, ?string $updatedAt, int $records, bool $incomplete = false): array
    {
        if (! $present) {
            $unknown[] = 'No saved source records are available for quality verification.';
        }

        return ['coverage' => ! $present ? 'missing' : ($incomplete ? 'partial' : 'complete'),
            'quality' => ! $present ? 'unchecked' : ($issues ? 'fail' : ($unknown ? 'unchecked' : 'pass')),
            'records' => $records, 'updated_at' => $updatedAt, 'checked_at' => now()->format('Y-m-d\TH:i:s.vP'),
            'issues' => array_values(array_unique($issues)), 'unchecked' => array_values(array_unique($unknown))];
    }

    /** Count games once per source and retain distinct missing/partial date counts. */
    private function summarize(array $games, ?int $population = null): array
    {
        $total = $population ?? count($games);
        $summary = ['total' => $total, 'complete_games' => 0, 'sources' => []];
        foreach (self::SOURCES as $source) {
            $rows = collect($games)->filter(fn ($game): bool => isset($game['sources'][$source]))
                ->map(fn ($game): array => [...$game['sources'][$source], 'date' => $game['date']]);
            $complete = $rows->where('coverage', 'complete')->count();
            $summary['sources'][$source] = ['total' => $total, 'complete' => $complete,
                'coverage_pct' => $total === 0 || $rows->isEmpty() ? null : floor(1000 * $complete / $total) / 10,
                'confirmed_pct' => $total === 0 || $rows->isEmpty() ? null : floor(1000 * $rows->where('quality', 'pass')->count() / $total) / 10,
                'partial' => $rows->where('coverage', 'partial')->count(), 'missing' => $rows->where('coverage', 'missing')->count(),
                'pass' => $rows->where('quality', 'pass')->count(), 'fail' => $rows->where('quality', 'fail')->count(),
                'unchecked' => $rows->where('quality', 'unchecked')->count(),
                'missing_days' => $rows->where('coverage', 'missing')->pluck('date')->unique()->count(),
                'partial_days' => $rows->where('coverage', 'partial')->pluck('date')->unique()->count(),
                'assessed' => $rows->count(), 'unassessed' => $total - $rows->count(),
                'last_checked_at' => $rows->max('checked_at'),
                'latest_date' => $rows->where('coverage', '!=', 'missing')->max('date'), 'last_record_update' => $rows->max('updated_at')];
        }
        $summary['complete_games'] = collect($games)->filter(fn ($game): bool => count(array_intersect(self::SOURCES, array_keys($game['sources']))) === count(self::SOURCES)
            && collect($game['sources'])->every(fn ($row): bool => $row['coverage'] === 'complete'))->count();

        return $summary;
    }

    /** Expose progress without leaking the frozen selection or unpublished assessment rows. */
    private function publicState(array $state): array
    {
        $state['stalled'] = in_array($state['status'] ?? null, ['queued', 'running'], true)
            && ($state['updated_at'] ?? '') <= now()->subMinutes(5)->toIso8601String();

        return $state;
    }
}
