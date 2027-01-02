<?php

declare(strict_types=1);

use App\Models\NhlTierOneSourceMonitor;
use App\Services\NhlPregameContextBuilder;
use App\Services\NhlPregameDependencies;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 12:00:00 UTC'));
    Http::preventStrayRequests();
    Bus::fake();
    config(['cache.stores.database.driver' => 'array']);
    Cache::store('database')->flush();
    $this->dependencies = app(NhlPregameDependencies::class);
    $this->parent = (object) ['id' => 1, 'model_run_id' => 7, 'run_id' => 10, 'nhl_game_id' => 2025020100,
        'game_date' => '2025-11-01', 'source_cutoff_at' => '2025-11-01 23:00:00', 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'opponent_team_id' => 2, 'venue' => 'home'];
    $this->target = (object) ['nhl_game_id' => 2025020100, 'game_date' => '2025-11-01'];
    $this->store = function (bool $calculated = true, array $windows = ['l5' => [2025020001]], ?array $only = null): object {
        $this->dependencies->store($this->parent, 'player', ['20242025'], $windows, $calculated, '2026-12-02T12:00:00+00:00', $only);

        return DB::table('nhl_pregame_dependency_manifests')->first();
    };
    $this->publish = function (int $id = 2025020001, string $quality = 'pass', string $coverage = 'complete', string $at = '2026-12-03T12:00:00+00:00'): void {
        $one = app(NhlTierOneHealth::class);
        $two = app(NhlTierTwoFactHealth::class);
        $finding = ['quality' => $quality, 'coverage' => $coverage, 'checked_at' => $at];
        $a = $one->cache()->get($one->key('20252026', 2), ['rows' => []]);
        $a['rows'][$id]['sources'] = array_fill_keys(NhlTierOneHealth::SOURCES, $finding);
        $one->cache()->forever($one->key('20252026', 2), $a);
        $b = $two->cache()->get($two->key('20252026', 2), ['rows' => []]);
        $b['rows'][$id] = array_fill_keys(NhlTierTwoFactHealth::TYPES, $finding);
        $two->cache()->forever($two->key('20252026', 2), $b);
    };
    $this->proof = fn ($manifest) => $this->dependencies->proof($manifest, 'player', 'l5', 'EV', 'sat_per_60', $this->target);
    ($this->publish)(2025020100);
});

afterEach(function (): void {
    Http::assertNothingSent();
    $this->travelBack();
});

it('stores each source game once across overlapping windows', function (): void {
    $packed = $this->dependencies->pack(['l5' => [2, 1], 'l10' => [3, 2, 1]]);
    expect($packed['source_game_ids'])->toBe([1, 2, 3])->and($packed['windows']['l5'])->toBe([1, 0]);
});

it('preserves explicitly empty window identities', function (): void {
    expect($this->dependencies->pack(['l5' => []]))->toBe(['source_game_ids' => [], 'windows' => ['l5' => []]]);
});

it('requires strength summaries for strength specific player rates', function (): void {
    expect($this->dependencies->requirements('player', 'PP', 'sat_per_60', 'l5')[2])->toContain('on_ice', 'shot_facts');
});

it('does not require arenas to verify shot attempts', function (): void {
    expect($this->dependencies->requirements('player', 'EV', 'sat', 'l5')[1])->not->toContain('arenas');
});

it('requires arenas for travel distance', function (): void {
    expect($this->dependencies->requirements('team', 'ALL', 'travel_km_last_7_days', 'pregame')[1])->toBe(['schedule', 'arenas']);
});

it('does not require shot facts to verify a team win record', function (): void {
    expect($this->dependencies->requirements('team', 'ALL', 'wins', 'l5')[2])->toBe([]);
});

it('requires shot facts for team possession', function (): void {
    expect($this->dependencies->requirements('team', 'ALL', 'corsi_pct', 'l5')[2])->toBe(['shot_facts']);
});

it('normalizes carbon and saved sql cutoffs to the same signature', function (): void {
    $other = clone $this->parent;
    $other->source_cutoff_at = CarbonImmutable::parse($other->source_cutoff_at, 'UTC');
    expect($this->dependencies->signature($other))->toBe($this->dependencies->signature($this->parent));
});

it('rejects an old calculation signature after a different run writes the snapshot', function (): void {
    $other = clone $this->parent; $other->run_id++;
    expect($this->dependencies->signature($other))->not->toBe($this->dependencies->signature($this->parent));
});

it('upserts metadata without appending duplicate manifest rows', function (): void {
    ($this->store)(); ($this->store)();
    expect(DB::table('nhl_pregame_dependency_manifests')->count())->toBe(1);
});

it('preserves model ownership for otherwise matching snapshots', function (): void {
    ($this->store)(); $this->parent->model_run_id = 8; ($this->store)();
    expect(DB::table('nhl_pregame_dependency_manifests')->count())->toBe(2);
});

it('keeps reconstructed lineage pending instead of certifying old values', function (): void {
    $manifest = ($this->store)(false); ($this->publish)();
    expect(($this->proof)($manifest)['state'])->toBe('recalculate');
});

it('confirms a captured calculation only after required dependencies pass', function (): void {
    $manifest = ($this->store)(); ($this->publish)();
    expect(($this->proof)($manifest)['state'])->toBe('pass');
});

it('keeps absent upstream proof unconfirmed', function (): void {
    expect(($this->proof)(($this->store)())['state'])->toBe('blocked');
});

it('keeps failed upstream checks blocked', function (): void {
    $manifest = ($this->store)(); ($this->publish)(quality: 'fail');
    expect(($this->proof)($manifest)['state'])->toBe('blocked');
});

it('keeps incomplete upstream records blocked even when quality is passing', function (): void {
    $manifest = ($this->store)(); ($this->publish)(coverage: 'partial');
    expect(($this->proof)($manifest)['state'])->toBe('blocked');
});

it('does not treat an unrecorded window as empty history', function (): void {
    expect($this->dependencies->proof(($this->store)(), 'player', 'l10', 'EV', 'sat', $this->target)['state'])->toBe('unknown');
});

it('allows genuinely captured empty history with verified participant evidence', function (): void {
    expect(($this->proof)(($this->store)(true, ['l5' => []]))['state'])->toBe('pass');
});

it('keeps a missing manifest unknown', function (): void {
    expect(($this->proof)(null)['state'])->toBe('unknown');
});

it('rejects a source check older than a known mutation', function (): void {
    expect($this->dependencies->verified(['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => '2026-12-03T11:00:00Z'], '2026-12-03T12:00:00Z'))->toBeFalse();
});

it('conservatively rejects a check in the mutation second', function (): void {
    expect($this->dependencies->verified(['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => '2026-12-03T12:00:00Z'], '2026-12-03T12:00:00Z'))->toBeFalse();
});

it('accepts a fresh verified source check', function (): void {
    expect($this->dependencies->verified(['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => '2026-12-03T12:01:00Z'], '2026-12-03T12:00:00Z'))->toBeTrue();
});

it('invalidates only consumers containing the changed historical game', function (): void {
    ($this->store)(); $this->parent->nhl_player_id = 102; ($this->store)(true, ['l5' => [2025020002]]);
    $this->dependencies->changed(2025020001);
    expect(DB::table('nhl_pregame_dependency_manifests')->where('entity_id', 101)->value('is_stale'))->toBeTruthy()
        ->and(DB::table('nhl_pregame_dependency_manifests')->where('entity_id', 102)->value('is_stale'))->toBeFalsy();
});

it('requires recalculation after a source change even when repaired sources pass', function (): void {
    $manifest = ($this->store)(); $this->dependencies->changed(2025020001);
    ($this->publish)(at: '2026-12-03T12:01:00Z');
    expect(($this->proof)($manifest)['state'])->toBe('recalculate');
});

it('does not silently enable a paused source to satisfy a dependency', function (): void {
    $monitor = NhlTierOneSourceMonitor::create(['source' => 'pbp', 'season_id' => '20252026', 'game_type' => 2, 'is_enabled' => false]);
    ($this->proof)(($this->store)()); $this->dependencies->flushRequests();
    expect($monitor->fresh()->is_enabled)->toBeFalse()->and($monitor->fresh()->pending_games)->toBeNull();
});

it('requests the exact historical game rather than the target prediction game', function (): void {
    $monitor = NhlTierOneSourceMonitor::create(['source' => 'pbp', 'season_id' => '20252026', 'game_type' => 2, 'is_enabled' => true]);
    ($this->proof)(($this->store)()); $this->dependencies->flushRequests();
    expect(array_keys($monitor->fresh()->pending_games))->toBe([2025020001]);
});

it('batches and reuses repair status reads across history windows within one assessment delivery', function (): void {
    NhlTierOneSourceMonitor::create(['source' => 'pbp', 'season_id' => '20252026', 'game_type' => 2, 'is_enabled' => true]);
    $manifest = ($this->store)(windows: ['l5' => [2025020001], 'l10' => [2025020001]]);
    $real = Cache::store('database');
    $single = $batched = [];
    $proxy = \Mockery::mock($real);
    $proxy->shouldReceive('get')->andReturnUsing(function ($key, $default = null) use ($real, &$single) {
        if (str_contains($key, '-repair:')) {
            $single[] = $key;
        }

        return $real->get($key, $default);
    });
    $proxy->shouldReceive('many')->andReturnUsing(function ($keys) use ($real, &$batched): array {
        foreach ($keys as $key) {
            if (str_contains($key, '-repair:')) {
                $batched[] = $key;
            }
        }

        return $real->many($keys);
    });
    $this->partialMock(NhlTierOneHealth::class)->shouldReceive('cache')->andReturn($proxy);
    $this->dependencies->proof($manifest, 'player', 'l5', 'EV', 'sat_per_60', $this->target);
    $this->dependencies->proof($manifest, 'player', 'l10', 'EV', 'sog_per_60', $this->target);
    expect($single)->toBe([])->and($batched)->not->toBeEmpty()
        ->and(count($batched))->toBe(count(array_unique($batched)));
});

it('does not regenerate a pending token for repeated findings', function (): void {
    $monitor = NhlTierOneSourceMonitor::create(['source' => 'pbp', 'season_id' => '20252026', 'game_type' => 2, 'is_enabled' => true]);
    $manifest = ($this->store)(); ($this->proof)($manifest); $this->dependencies->flushRequests();
    $before = $monitor->fresh()->pending_games;
    $again = app(NhlPregameDependencies::class);
    $again->proof($manifest, 'player', 'l5', 'EV', 'sat', $this->target); $again->flushRequests();
    expect($monitor->fresh()->pending_games)->toBe($before);
});

it('prioritizes demands for more recent target windows', function (): void {
    $pending = [1 => 'old-change', 2 => ['requested_for' => '2025-10-10'], 3 => ['requested_for' => '2025-11-10']];
    expect(array_keys($this->dependencies->pending($pending, 1, 1)))->toBe([3]);
});

it('uses blocked window counts to break equal recency priorities', function (): void {
    $pending = [1 => ['requested_for' => '2025-11-10', 'blocked_windows' => 1], 2 => ['requested_for' => '2025-11-10', 'blocked_windows' => 10]];
    expect(array_keys($this->dependencies->pending($pending, 1, 1)))->toBe([2]);
});

it('reserves every fifth page for the ordinary sweep', function (): void {
    expect($this->dependencies->pending([1 => ['requested_for' => '2025-11-10']], 1, 5))->toBe([]);
});

it('preserves existing change tokens when choosing demand work', function (): void {
    expect($this->dependencies->pending([1 => 'unchanged-version'], 1, 1))->toBe([1 => 'unchanged-version']);
});

it('keeps old league references unconfirmed without peer lineage', function (): void {
    expect($this->dependencies->referenceProof($this->parent, 'player', 'l5', 'EV', 'sat', $this->target)['state'])->toBe('unknown');
});

it('retains the proof for untouched windows during a partial write', function (): void {
    ($this->store)(true, ['l5' => [2025020001], 'l10' => [2025020001, 2025020002]]);
    ($this->store)(true, ['l5' => [2025020003], 'l10' => []], ['l5']);
    $saved = DB::table('nhl_pregame_dependency_manifests')->first();
    $times = json_decode($saved->calculated_windows, true);
    $ids = json_decode($saved->source_game_ids, true);
    $windows = json_decode($saved->windows, true);
    expect(array_keys($times))->toContain('l5', 'l10')->and(array_map(fn ($index) => $ids[$index], $windows['l10']))->toBe([2025020001, 2025020002]);
});

it('stores only metadata without creating canonical statistical rows', function (): void {
    $before = DB::table('nhl_player_game_pregame_contexts')->count(); ($this->store)();
    expect(DB::table('nhl_player_game_pregame_contexts')->count())->toBe($before);
});

it('does not backfill lineage for a removed or superseded snapshot', function (): void {
    $this->mock(NhlPregameContextBuilder::class)->shouldNotReceive('dependencyWindows');
    $row = $this->dependencies->manifest($this->parent, 'player', ['20242025']);
    expect($row)->toBeNull();
});

it('reports arithmetic checks separately from dependency confirmation', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'sat_per_60', true, 12,
        ['games' => 5, 'sat' => 10, 'toi_seconds' => 3000], $this->target, $this->parent, [], ['state' => 'blocked']);
    $cell = $state['areas']['players']['families']['attempts']['cells']['l5|EV'];
    expect($cell['pass'])->toBe(0)->and($cell['calculation_checked'])->toBe(1)->and($cell['blocked'])->toBe(1);
});

it('does not certify league references from the target player proof alone', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'sat_per_60', true, 12,
        ['games' => 5, 'sat' => 10, 'toi_seconds' => 3000], $this->target, $this->parent,
        ['league_present' => true, 'league_valid' => true], ['state' => 'pass']);
    expect($state['areas']['league']['families']['averages']['cells']['l5|EV']['pass'])->toBe(0);
});

it('counts a locally valid value confirmed when its dependency proof passes', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'sat_per_60', true, 12,
        ['games' => 5, 'sat' => 10, 'toi_seconds' => 3000], $this->target, $this->parent, [], ['state' => 'pass']);
    expect($state['areas']['players']['families']['attempts']['cells']['l5|EV']['pass'])->toBe(1);
});

it('keeps unsupported arithmetic unconfirmed even when dependencies pass', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'ipp', true, 50,
        ['games' => 5], $this->target, $this->parent, [], ['state' => 'pass']);
    expect($state['areas']['players']['families']['participation']['cells']['l5|EV']['pass'])->toBe(0);
});

it('does not admit a failed upstream window as a calculation repair', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'sat_per_60', true, 12,
        ['games' => 5, 'sat' => 10, 'toi_seconds' => 3000], $this->target, $this->parent, [], ['state' => 'blocked']);
    expect($state['repairs'] ?? [])->toBeEmpty();
});

it('enqueues a known calculation again after its dependencies are verified', function (): void {
    $state = [];
    app(\App\Services\NhlPregameHygiene::class)->observe($state, 'players', 'l5', 'EV', 'sat_per_60', true, 12,
        ['games' => 5, 'sat' => 10, 'toi_seconds' => 3000], $this->target, $this->parent, [], ['state' => 'recalculate']);
    expect(array_values($state['repairs'])[0]['game_id'])->toBe(2025020100);
});

it('retains stored completeness while withdrawing legacy confirmation claims', function (): void {
    $legacy = ['version' => 1, 'present' => 10, 'total' => 10, 'complete_pct' => 100, 'pass' => 8, 'unknown' => 2, 'confirmed_pct' => 80];
    $adapted = app(\App\Services\NhlPregameHygiene::class)->unconfirmedLegacy($legacy);
    expect($adapted['complete_pct'])->toBe(100)->and($adapted['confirmed_pct'])->toBeNull()
        ->and($adapted['calculation_checked'])->toBe(8)->and($adapted['unknown'])->toBe(10);
});

it('keeps an annotated in flight version identical to its original change token', function (): void {
    expect($this->dependencies->samePendingVersion(['token' => 'first', 'requested_for' => '2025-11-01'], 'first'))->toBeTrue();
});

it('does not clear a new source change arriving during a priority check', function (): void {
    expect($this->dependencies->samePendingVersion('new-change', ['token' => 'old-change']))->toBeFalse();
});

it('does not stale historical values because the target game later receives its own results', function (): void {
    $manifest = ($this->store)(); $this->dependencies->changed(2025020100);
    ($this->publish)(); ($this->publish)(2025020100, at: '2026-12-03T12:01:00Z');
    expect(($this->proof)($manifest)['state'])->toBe('pass');
});

it('retains the original calculation time when unchanged league peers are reused', function (): void {
    $run = (object) ['id' => 10, 'model_run_id' => 7, 'options' => ['train_season_ids' => ['20242025']]];
    $previous = (object) ['nhl_game_id' => 2025020099, 'game_date' => '2025-10-31', 'start_time_utc' => '2025-10-31 23:00:00'];
    $game = (object) ['nhl_game_id' => 2025020100, 'game_date' => '2025-11-01', 'start_time_utc' => '2025-11-01 23:00:00'];
    $this->dependencies->population($run, $previous, 'player', ['l5' => [2025020001]], [101], '2026-12-02 12:00:00');
    $this->dependencies->inheritPopulation($run, $previous, $game, 'player', [101]);
    $row = DB::table('nhl_pregame_dependency_manifests')->where('nhl_game_id', 2025020100)->first();
    expect($row->calculated_at)->toBe('2026-12-02 12:00:00')->and(json_decode($row->entity_ids, true))->toBe([101]);
});

it('does not invent lineage for reused peers absent from the original capture', function (): void {
    $run = (object) ['id' => 10, 'model_run_id' => 7, 'options' => []];
    $previous = (object) ['nhl_game_id' => 2025020099, 'game_date' => '2025-10-31', 'start_time_utc' => '2025-10-31 23:00:00'];
    $game = (object) ['nhl_game_id' => 2025020100, 'game_date' => '2025-11-01', 'start_time_utc' => '2025-11-01 23:00:00'];
    $this->dependencies->population($run, $previous, 'player', ['l5' => [2025020001]], [101], '2026-12-02 12:00:00');
    $this->dependencies->inheritPopulation($run, $previous, $game, 'player', [999]);
    expect(DB::table('nhl_pregame_dependency_manifests')->where('nhl_game_id', 2025020100)->exists())->toBeFalse();
});


it('invalidates exact health consumers when their historical source changes', function (): void {
    ($this->store)();
    $workspace = $this->mock(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('observedModelIds')->once()->andReturn([7]);
    $workspace->shouldReceive('invalidateHealthGames')->once()->withArgs(fn ($ids): bool => $ids === [2025020001, 2025020100]);
    $this->dependencies->changed(2025020001);
    expect(DB::table('nhl_pregame_dependency_manifests')->value('is_stale'))->toBeTruthy();
});

it('does not invalidate unrelated health consumers when an unreferenced source changes', function (): void {
    ($this->store)();
    $workspace = $this->mock(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('observedModelIds')->once()->andReturn([7]);
    $workspace->shouldReceive('invalidateHealthGames')->once()->with([2025020099]);
    $this->dependencies->changed(2025020099);
    expect(DB::table('nhl_pregame_dependency_manifests')->value('is_stale'))->toBeFalsy();
});


it('does not invalidate identical passing proof merely because a routine check has a newer timestamp', function (): void {
    ($this->store)();
    DB::table('nhl_games')->insert(['nhl_game_id' => 2025020001, 'season_id' => '20252026', 'game_type' => 2,
        'game_date' => '2025-10-10', 'game_dow' => 'Fri', 'game_month' => 'Oct', 'game_state' => 'FINAL']);
    $database = Mockery::mock(DB::getFacadeRoot())->makePartial();
    $database->shouldReceive('afterCommit')->andReturnUsing(fn ($callback) => $callback());
    DB::swap($database);
    $workspace = $this->mock(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('observedModelIds')->once()->andReturn([7]);
    $workspace->shouldReceive('invalidateHealthGames')->once()->with([2025020001, 2025020100]);
    $workspace->shouldReceive('pilot')->twice()->andReturnNull();
    $workspace->shouldReceive('queueHealthRefresh')->twice()->andReturn(true);
    ($this->publish)();
    $this->dependencies->published(2025020001);
    ($this->publish)(at: '2026-12-03T12:01:00Z');
    $this->dependencies->published(2025020001);
});


it('can inspect canonical proof without admitting repair demands', function (): void {
    $manifest = ($this->store)();
    $result = $this->dependencies->proof($manifest, 'player', 'l5', 'EV', 'sat_per_60', $this->target, false);
    expect($result['state'])->toBe('blocked')->and($result['sources'][0]['state'])->toBe('unconfirmed');
    Bus::assertNothingDispatched();
});

it('accepts prevalidated anticipated participants without demanding their future boxscore', function (): void {
    $manifest = ($this->store)();
    $one = app(NhlTierOneHealth::class);
    $saved = $one->cache()->get($one->key('20252026', 2));
    unset($saved['rows'][2025020100]['sources']['boxscore']);
    $one->cache()->forever($one->key('20252026', 2), $saved);
    $result = $this->dependencies->proof($manifest, 'player', 'l5', 'ALL', 'sog_per_game', $this->target, false, true);
    expect(collect($result['sources'])->contains(fn ($s): bool => $s['game_id'] === 2025020100 && $s['dataset'] === 'boxscore'))->toBeFalse();
    Bus::assertNothingDispatched();
});
