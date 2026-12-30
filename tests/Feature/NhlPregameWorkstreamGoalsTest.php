<?php

declare(strict_types=1);

use App\Jobs\CoordinateNhlPregameWorkstreamsJob;
use App\Jobs\WorkNhlPregameWorkstreamTaskJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlPregameContextBuilder;
use App\Services\NhlPregameContextOrchestrator;
use App\Services\NhlPregameLeagueResults;
use App\Services\NhlPregameWorkstreams;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-26 16:00:00 UTC'));
    $this->withoutVite();
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array', 'cache.stores.database.driver' => 'array', 'nhl-pregame.health_cache_store' => 'array', 'nhl-pregame.workspace_model_name' => 'Sep2026']);
    Cache::flush();
    Cache::store('database')->flush();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->mock(\App\Services\NhlSeasonGameEvaluation::class)->shouldReceive('readiness')->andReturn(['ready' => false, 'reasons' => []]);
    $this->mock(\App\Services\NhlPregameWorkerActivity::class)->shouldReceive('snapshot', 'sourceSnapshot', 'fleet')->andReturn(['available' => true, 'workers' => []]);
    $this->admin = User::factory()->create(['name' => 'Research Admin', 'email' => 'research-admin@example.test']);
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->model = NhlModelRun::create(['run_key' => 'goals-pilot', 'name' => 'Sep2026', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete',
        'train_season_ids' => ['20222023'], 'target_season_id' => '20252026']);
    $this->service = app(NhlPregameWorkstreams::class);
    $this->limits = array_fill_keys(array_keys(NhlPregameWorkstreams::AREAS), 1);
    $this->game = function (int $id = 2022020001, string $date = '2022-10-10'): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20222023', 'game_type' => 2,
            'game_date' => $date, 'game_dow' => 'Mon', 'game_month' => 'Oct', 'game_state' => 'FINAL',
            'start_time_utc' => $date.' 23:00:00', 'home_team_id' => 1, 'away_team_id' => 2]);
        foreach ([101 => [1, false], 102 => [2, false], 103 => [1, true], 104 => [2, true]] as $player => [$team, $goalie]) {
            $identity = Player::withoutEvents(fn () => Player::firstOrCreate(['nhl_id' => $player], ['first_name' => 'Player',
                'last_name' => (string) $player, 'is_goalie' => $goalie, 'nhl_team_id' => $team]));
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => $id, 'nhl_player_id' => $player, 'nhl_team_id' => $team, 'toi_seconds' => 900]);
            DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => $player, 'nhl_team_id' => $team, 'toi' => 900]);
            DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $id, 'player_id' => $identity->id,
                'nhl_player_id' => $player, 'team_id' => $team, 'strength' => 'EV', 'toi' => 900]);
        }
        $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $id, 'period' => 1,
            'seconds_in_game' => 120, 'type_desc_key' => 'shot-on-goal']);
        DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $play, 'nhl_game_id' => $id,
            'team_id' => 1, 'shooter_player_id' => 101, 'attempt_result' => 'shot', 'is_shot_attempt' => true,
            'is_shot_on_goal' => true, 'is_goal' => false, 'strength' => 'EV', 'strength_bucket' => 'ev', 'period_type' => 'REG']);
    };
    $this->start = function (): NhlPregameContextRun {
        $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair')->assertAccepted();
        $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
        app(NhlPregameContextOrchestrator::class)->prepare($run);
        return $run->fresh();
    };
    $this->task = fn (string $area) => DB::table('nhl_pregame_workstream_tasks as t')
        ->join('nhl_pregame_workstream_goals as g', 'g.id', '=', 't.goal_id')->where('g.area', $area)->orderByDesc('t.id')->first('t.*');
    $this->read = function () {
        // Simulate the worker's published evidence before inspecting the read-only HTTP surface.
        $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
        $pilot = $workspace->pilot();
        if ($pilot !== null) {
            $published = false;
            for ($page = 0; $page < 100 && ! $published; $page++) {
                $published = $workspace->advanceHealthRefresh($pilot);
            }
            expect($published)->toBeTrue();
        }
        return $this->actingAs($this->admin)->withHeaders(['X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'Admin/SatModels/Index', 'X-Inertia-Partial-Data' => 'pregame'])->get('/admin/nhl-sat-models');
    };
    $this->priorityRun = function (bool $requested): NhlPregameContextRun {
        ($this->game)(2025020001, '2025-10-10');
        DB::table('nhl_games')->where('nhl_game_id', 2025020001)->update(['season_id' => '20252026']);
        $run = ($this->recovery)();
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)
            ->update(['state' => 'pending', 'readiness' => '{}', 'last_error' => null]);
        DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->update(['state' => 'complete']);
        DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')
            ->update(['state' => 'pending', 'completed_units' => 17, 'total_units' => 100]);
        DB::table('nhl_pregame_workstream_goals')->where('model_run_id', $this->model->id)->where('area', '<>', 'league')
            ->update(['worker_limit' => 0]);
        $this->model->update(['run_config' => ['prepared_prediction_inputs' => ['build_enabled' => true, 'prepare_test' => $requested]]]);

        return $run;
    };
    $this->missingSources = function (): NhlPregameContextRun {
        ($this->game)();
        DB::table('nhl_game_summaries')->delete();
        return ($this->start)();
    };
    $this->sourceChild = fn () => \App\Models\NhlGameImportRun::whereNotNull('payload->pregame_repair_run_id')->firstOrFail();
    $this->diagnosed = function (string $code = 'shot_facts'): NhlPregameContextRun {
        ($this->game)();
        $run = ($this->start)();
        $run->update(['status' => 'completed']);
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'blocked',
            'last_error' => 'Source evidence is missing.', 'readiness' => json_encode(['source_diagnostics' => [[
                'code' => $code, 'detail' => 'Source evidence is missing.', 'affected_records' => 1,
                'evidence' => [['player_id' => 101, 'summary_toi_seconds' => 1, 'imported_shift_seconds' => 0]],
            ]]])]);
        return $run->fresh();
    };
    $this->outdated = function (): NhlPregameContextRun {
        ($this->game)();
        $run = ($this->start)();
        $options = $run->options;
        unset($options['repair_sources'], $options['source_audit_version']);
        $run->update(['options' => $options]);
        return $run->fresh();
    };
    $this->recovery = function (): NhlPregameContextRun {
        ($this->game)();
        $run = ($this->start)();
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'blocked',
            'last_error' => 'Shot strength lacks matching player exposure in this historical game.',
            'readiness' => json_encode(['source_blockers' => ['Missing exposure'], 'source_diagnostics' => [['code' => 'exposure']]]),
            'updated_at' => now()->subMinutes(2)]);
        DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->update(['state' => 'blocked']);
        DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->update(['league_cursor' => 7, 'league_entity_cursor' => 91]);
        $run->update(['status' => 'running', 'options' => [...$run->options, 'source_preflight' => true]]);
        $finding = ['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => now()->toIso8601String()];
        $one = app(\App\Services\NhlTierOneHealth::class);
        $two = app(\App\Services\NhlTierTwoFactHealth::class);
        $one->cache()->forever($one->key('20222023', 2), ['rows' => [2022020001 => ['sources' => array_fill_keys($one::SOURCES, $finding)]]]);
        $two->cache()->forever($two->key('20222023', 2), ['rows' => [2022020001 => array_fill_keys($two::TYPES, $finding)]]);

        return $run->fresh();
    };
    $this->inventoryFailure = function (NhlPregameContextRun $run): void {
        $run->update(['status' => 'failed',
            'last_error' => 'Workstream task inventory is incomplete. Start a fresh missing-context repair.',
            'options' => [...$run->options, 'workstream_inventory_failed' => true]]);
    };
});

afterEach(function (): void {
    Http::assertNothingSent();
    $this->travelBack();
});

describe('explicit verified game recalculation', function (): void {
    beforeEach(function (): void {
        $this->pregameAction = '/admin/nhl-game-imports/facts/pregame';
        $this->pregameEvidenceUrl = '/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1';
        $this->readyGameRepair = function (): array {
            $run = ($this->recovery)();
            $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
            $token = $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()->json('evidence_token');
            Bus::fake();
            return [$run, ['season' => '20222023', 'game_id' => 2022020001, 'confirmed' => true, 'evidence_token' => $token]];
        };
    });

    it('offers recalculation after all saved prerequisites pass without running calculations on GET', function (): void {
        [$run] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'ready')->assertJsonPath('pregame.can_recalculate', true)
            ->assertJsonPath('pregame.workers', 0);
        expect(data_get($run->fresh()->options, 'requested_game_repairs'))->toBeNull();
        Bus::assertNothingDispatched();
    });

    it('queues the selected game on its existing owner and exposes queued progress after a new read', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted()
            ->assertJsonPath('pregame.run_id', $run->id)->assertJsonPath('pregame.status', 'queued');
        expect(data_get($run->fresh()->options, 'requested_game_repairs.2022020001.status'))->toBe('queued');
        expect(NhlPregameContextRun::count())->toBe(1);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()->assertJsonPath('pregame.status', 'queued');
        Bus::assertDispatchedTimes(CoordinateNhlPregameWorkstreamsJob::class, 1);
    });

    it('coalesces repeated recalculation requests without resetting game checkpoints', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        $before = $run->fresh()->options;
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        expect($run->fresh()->options)->toBe($before);
        Bus::assertDispatchedTimes(CoordinateNhlPregameWorkstreamsJob::class, 1);
    });

    it('rejects stale prerequisite proof before queuing any calculation', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->addSecond()->toIso8601String());
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertConflict();
        expect(data_get($run->fresh()->options, 'requested_game_repairs'))->toBeNull();
        Bus::assertNothingDispatched();
    });

    it('rejects current proof when a required source is no longer verified', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $health = app(\App\Services\NhlTierTwoFactHealth::class);
        $saved = $health->cache()->get($health->key('20222023', 2));
        $saved['rows'][2022020001]['units']['quality'] = 'fail';
        $health->cache()->forever($health->key('20222023', 2), $saved);
        $body['evidence_token'] = $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->json('evidence_token');
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertConflict();
        expect(data_get($run->fresh()->options, 'requested_game_repairs'))->toBeNull();
        Bus::assertNothingDispatched();
    });

    it('requires explicit confirmation for recalculation', function (): void {
        [, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, [...$body, 'confirmed' => false])->assertUnprocessable();
        Bus::assertNothingDispatched();
    });

    it('blocks guests from recalculation', function (): void {
        $this->postJson($this->pregameAction, [])->assertUnauthorized();
    });

    it('blocks ordinary members from recalculation', function (): void {
        $this->actingAs(User::factory()->create())->postJson($this->pregameAction, [])->assertForbidden();
    });

    it('rejects recalculation outside the shared inventory', function (): void {
        [, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, [...$body, 'game_id' => 2022020999])->assertUnprocessable();
        Bus::assertNothingDispatched();
    });

    it('keeps paused maintenance paused and explains the required action', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $run->update(['status' => 'paused']);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'paused')->assertJsonPath('pregame.can_recalculate', false);
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertConflict();
        expect($run->fresh()->status)->toBe('paused');
        Bus::assertNothingDispatched();
    });

    it('admits an explicit recent request without waiting for the automatic stale scan', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['updated_at' => now()]);
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        expect($this->service->recheckVerifiedSources($run->fresh()))->toBe(1);
        expect(data_get($run->fresh()->options, 'requested_game_repairs.2022020001'))->toBeNull();
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'queued')->assertJsonPath('pregame.phase', 'Preparing league comparisons');
    });

    it('shows claimed delivery as queued and a live working lease as running', function (): void {
        [$run] = ($this->readyGameRepair)();
        $this->service->recheckVerifiedSources($run);
        $task = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->first();
        DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'claimed', 'lease_expires_at' => now()->addMinute()]);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'queued')->assertJsonPath('pregame.workers', 0);
        DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'working']);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'running')->assertJsonPath('pregame.workers', 1);
    });

    it('exposes failed recovery and accepts an explicit retry on the same owner', function (): void {
        [$run] = ($this->readyGameRepair)();
        $this->service->recheckVerifiedSources($run);
        DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')
            ->update(['state' => 'failed', 'last_error' => 'Reference calculation failed.']);
        $evidence = $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'failed')->assertJsonPath('pregame.reason', 'Reference calculation failed.')->json();
        $this->actingAs($this->admin)->postJson($this->pregameAction, ['season' => '20222023', 'game_id' => 2022020001,
            'confirmed' => true, 'evidence_token' => $evidence['evidence_token']])->assertAccepted();
        expect($this->service->recheckVerifiedSources($run->fresh()))->toBe(1);
        expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->value('state'))->toBe('pending');
    });

    it('reports admission failure when prerequisites change after the click without retrying it indefinitely', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->addSecond()->toIso8601String());
        expect($this->service->recheckVerifiedSources($run->fresh()))->toBe(0);
        expect(data_get($run->fresh()->options, 'requested_game_repairs.2022020001.status'))->toBe('failed');
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()->assertJsonPath('pregame.status', 'failed');
    });

    it('reports completed only after snapshots and comparisons commit after the source change', function (): void {
        [$run] = ($this->readyGameRepair)();
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'complete',
            'snapshot_completed_at' => now(), 'comparisons_completed_at' => now()]);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'completed')->assertJsonPath('pregame.can_recalculate', false);
        app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->addSecond()->toIso8601String());
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()->assertJsonPath('pregame.status', 'ready');
    });

    it('creates a game restricted hygiene run when the old maintenance has ended', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $run->update(['status' => 'completed']);
        $response = $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        $new = NhlPregameContextRun::findOrFail($response->json('pregame.run_id'));
        expect($new->id)->not->toBe($run->id)->and(data_get($new->options, 'game_ids'))->toBe([2022020001])
            ->and(data_get($new->options, 'hygiene_pipeline'))->toBeTrue()->and(data_get($new->options, 'repair_sources'))->toBeFalse();
    });

    it('keeps supplemental seasons outside this historical calculation pathway', function (): void {
        ($this->readyGameRepair)();
        ($this->game)(2026020001, '2026-11-26');
        DB::table('nhl_games')->where('nhl_game_id', 2026020001)->update(['season_id' => '20262027']);
        $status = $this->service->gameRepairProgress($this->model, 2026020001);
        expect($status['status'])->toBe('unavailable')->and($status['can_recalculate'])->toBeFalse();
        expect(fn () => $this->service->requestGameRepair($this->model, 2026020001, $this->admin->id))
            ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        expect(NhlPregameContextRun::count())->toBe(1);
        Bus::assertNothingDispatched();
    });

    it('reports zero allocation for queued calculation work', function (): void {
        [$run] = ($this->readyGameRepair)();
        $this->service->recheckVerifiedSources($run);
        DB::table('nhl_pregame_workstream_goals')->where('model_run_id', $this->model->id)->where('area', 'league')->update(['worker_limit' => 0]);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()
            ->assertJsonPath('pregame.status', 'queued')->assertJsonPath('pregame.workers', 0);
        expect($this->service->gameRepairProgress($this->model, 2022020001)['reason'])->toContain('allocation is 0');
    });

    it('does not display old task completion as progress for a newly requested recalculation', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->update(['state' => 'complete']);
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted()
            ->assertJsonPath('pregame.status', 'queued')->assertJsonPath('pregame.completed_tasks', 0)
            ->assertJsonPath('pregame.total_tasks', 0)->assertJsonPath('pregame.progress', null);
    });

    it('consumes a request without restarting context that completed while admission was waiting', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'complete',
            'snapshot_completed_at' => now()->addSecond(), 'comparisons_completed_at' => now()->addSecond()]);
        expect($this->service->recheckVerifiedSources($run->fresh()))->toBe(0);
        expect(data_get($run->fresh()->options, 'requested_game_repairs.2022020001'))->toBeNull();
        expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->count())->toBe(0);
        $this->actingAs($this->admin)->getJson($this->pregameEvidenceUrl)->assertOk()->assertJsonPath('pregame.status', 'completed');
    });

    it('keeps accepted calculation requests alive while an import temporarily prevents admission', function (): void {
        [$run, $body] = ($this->readyGameRepair)();
        $this->actingAs($this->admin)->postJson($this->pregameAction, $body)->assertAccepted();
        DB::table('nhl_import_progress')->insert(['game_id' => 2022020001, 'season_id' => '20222023',
            'game_date' => '2022-10-10', 'import_type' => 'pbp', 'status' => 'running']);
        $this->service->coordinate($this->model->id);
        expect($run->fresh()->status)->toBe('running')
            ->and(data_get($run->fresh()->options, 'requested_game_repairs.2022020001.status'))->toBe('queued');
        expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->count())->toBe(0);
    });
});

it('admits a verified legacy source blocker without restarting its maintenance run', function (): void {
    $run = ($this->recovery)();
    expect($this->service->recheckVerifiedSources($run))->toBe(1);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id, 'kind' => 'reference', 'state' => 'pending', 'nhl_game_id' => 2022020001]);
    expect(NhlPregameContextRun::latestForModel($this->model->id)->id)->toBe($run->id);
    expect(data_get($this->model->fresh()->run_config, 'pregame_hygiene.enabled'))->toBeNull();
});

it('keeps the original date population checkpoint unchanged during source readmission', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $day = DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->first();
    expect((int) $day->league_cursor)->toBe(7)->and((int) $day->league_entity_cursor)->toBe(91);
    expect(app(NhlPregameLeagueResults::class)->hasOriginalCutoffs($run, \App\Models\NhlPregameContextRunDay::find($day->id)))->toBeFalse();
});

it('retains a source blocker in run counts until recovered comparisons have committed', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    app(NhlPregameContextOrchestrator::class)->refreshRunCounts($run);
    expect($run->fresh()->blocked_games)->toBe(1)->and($run->fresh()->completed_games)->toBe(0);
    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->first();
    expect(json_decode($work->readiness, true)['source_blockers'])->toBe(['Missing exposure']);
});

it('requires passing prepared evidence for all source and fact datasets', function (): void {
    $run = ($this->recovery)();
    $two = app(\App\Services\NhlTierTwoFactHealth::class);
    $saved = $two->cache()->get($two->key('20222023', 2));
    $saved['rows'][2022020001]['units']['quality'] = 'fail';
    $two->cache()->forever($two->key('20222023', 2), $saved);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
    $this->assertDatabaseMissing('nhl_pregame_workstream_tasks', ['kind' => 'reference']);
});

it('does not invent verification when a prepared source dataset is missing', function (): void {
    $run = ($this->recovery)();
    $one = app(\App\Services\NhlTierOneHealth::class);
    $saved = $one->cache()->get($one->key('20222023', 2));
    unset($saved['rows'][2022020001]['sources']['arenas']);
    $one->cache()->forever($one->key('20222023', 2), $saved);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('rejects source verification from before or during a mutation', function (): void {
    $run = ($this->recovery)();
    app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->toIso8601String());
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('performs a fresh source readiness audit after passing cached checks', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'blocked']);
});

it('never resumes paused pausing stopped failed or completed maintenance from source verification', function (string $status): void {
    $run = ($this->recovery)();
    $run->update(['status' => $status]);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
    expect($run->fresh()->status)->toBe($status);
})->with(['paused', 'pausing', 'stopped', 'failed', 'completed']);

it('does not readmit source blockers from a superseded pilot run', function (): void {
    $run = ($this->recovery)();
    $newer = $run->replicate();
    $newer->status = 'running';
    $newer->save();
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('does not enroll supplemental production models in source recovery', function (): void {
    $run = ($this->recovery)();
    $production = NhlModelRun::create(['run_key' => 'recovery-production', 'name' => 'sat_v2', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v2', 'status' => 'complete', 'train_season_ids' => ['20222023']]);
    $run->update(['model_run_id' => $production->id]);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('defers reference recovery while another task on the date owns a live claim', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_pregame_workstream_tasks')->where('id', ($this->task)('teams')->id)
        ->update(['state' => 'working', 'claim_token' => 'other-page', 'lease_expires_at' => now()->addMinute()]);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('does not readmit a game during an active source repair', function (): void {
    $run = ($this->recovery)();
    app(\App\Services\NhlTierOneHealth::class)->cache()->forever('nhl-tier-one-repair:2022020001', ['status' => 'running']);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
});

it('keeps recovered component tasks blocked until isolated league references finish', function (): void {
    $run = ($this->recovery)();
    $this->service->coordinate($this->model->id);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'game')->where('state', 'blocked')->count())->toBe(5);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id, 'kind' => 'reference', 'state' => 'claimed']);
});

it('honors a zero league allocation when a verified source game becomes ready', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_pregame_workstream_goals')->where('area', 'league')->update(['worker_limit' => 0]);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id, 'kind' => 'reference', 'state' => 'pending']);
    Bus::assertNotDispatched(WorkNhlPregameWorkstreamTaskJob::class);
});

it('releases component tasks after reference completion while keeping the game unresolved', function (): void {
    $run = ($this->recovery)();
    $this->service->coordinate($this->model->id);
    $reference = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->first();
    $this->mock(NhlPregameLeagueResults::class)->shouldReceive('buildRecoveryAverages')->once()->andReturn(true);
    $this->service->execute($reference->id, $reference->claim_token);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'game')->where('state', 'pending')->count())->toBe(5);
    expect($run->fresh()->completed_games)->toBe(0);
});

it('prevents unchanged verified evidence from retrying the same failed recovery indefinitely', function (): void {
    $run = ($this->recovery)();
    expect($this->service->recheckVerifiedSources($run))->toBe(1);
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'blocked', 'updated_at' => now()->subMinutes(2)]);
    expect($this->service->recheckVerifiedSources($run))->toBe(0);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('kind', 'reference')->count())->toBe(1);
});

it('permits one new recovery after a real source correction and newer verification', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'blocked', 'updated_at' => now()->subMinutes(2)]);
    app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->subSecond()->toIso8601String());
    expect($this->service->recheckVerifiedSources($run))->toBe(1);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('kind', 'reference')->count())->toBe(1);
});

it('advances isolated recovery reference checkpoints without shifting the original date cursor', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $builder = $this->mock(NhlPregameContextBuilder::class);
    $builder->shouldReceive('contextGame')->andReturnUsing(fn ($run, $game) => $game);
    $builder->shouldReceive('leagueEntities')->andReturn(collect([(object) ['entity_id' => 101]]));
    $builder->shouldReceive('leagueResultRows')->andReturnUsing(function (): \Generator {
        yield ['entity_id' => 101, 'metric_key' => 'goals', 'window_key' => 'last_5', 'strength' => 'EV', 'value' => 2.5];
    });
    $results = new NhlPregameLeagueResults($builder);
    $day = \App\Models\NhlPregameContextRunDay::where('run_id', $run->id)->firstOrFail();
    for ($page = 0; $page < 4; $page++) {
        $complete = $results->buildRecoveryAverages($run, $day, 2022020001);
    }
    expect($complete)->toBeTrue();
    expect((int) $day->fresh()->league_cursor)->toBe(7)->and((int) $day->fresh()->league_entity_cursor)->toBe(91);
    expect(DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)->where('rank_population', 1)->count())->toBe(2);
    expect((float) DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)->value('league_average'))->toBe(2.5);
    $readiness = json_decode(DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->value('readiness'), true);
    expect(data_get($readiness, 'source_recovery.league.progress'))->toMatchArray([
        'stage' => 'finalizing', 'entity' => 'player', 'completed' => 1, 'total' => 1,
    ]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('workstream_goals.repair_activity.games.0.progress.total', 1)
        ->assertJsonPath('workstream_goals.repair_activity.games.0.progress.completed', 1);
});

it('clears recovered blockers only after canonical area work and comparisons succeed', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $results = $this->mock(NhlPregameLeagueResults::class);
    $results->shouldReceive('buildRecoveryAverages')->andReturn(true);
    $results->shouldReceive('attachGameComparisonsPage')->andReturn(true);
    $results->shouldReceive('releaseDayPeerPage')->andReturn(false);
    for ($step = 0; $step < 30 && $run->fresh()->status !== 'completed'; $step++) {
        $this->service->coordinate($this->model->id);
        foreach (DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('state', 'claimed')->get() as $task) {
            $this->service->execute($task->id, $task->claim_token);
        }
    }
    expect($run->fresh()->completed_games)->toBe(1)->and($run->fresh()->blocked_games)->toBe(0);
    expect(DB::table('nhl_player_game_pregame_contexts')->count())->toBe(4);
    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->first();
    expect(json_decode($work->readiness, true)['source_recovery']['pending'])->toBeFalse();
    expect(json_decode($work->readiness, true))->not->toHaveKey('source_blockers');
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workstream_goals.areas.0.state', 'complete');
});

it('wakes the current legacy pilot blocker after verification without requiring a dependency manifest', function (): void {
    ($this->recovery)();
    $workspace = $this->partialMock(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('queueHealthRefresh')->once()->andReturn(true);
    DB::partialMock()->shouldReceive('afterCommit')->once()->andReturnUsing(fn ($callback) => $callback());
    app(\App\Services\NhlPregameDependencies::class)->published(2022020001);
    Bus::assertDispatched(CoordinateNhlPregameWorkstreamsJob::class, fn ($job): bool => $job->modelId === $this->model->id);
});

it('restarts only the repaired games comparison pages rather than reusing their old completed cursor', function (): void {
    $run = ($this->recovery)();
    $work = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->first();
    $readiness = json_decode($work->readiness, true);
    $readiness['comparison_progress'] = ['version' => 1, 'completed_types' => ['team', 'player'], 'after_metric_ids' => []];
    $readiness['incomplete_player_ids'] = [101];
    DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->update(['readiness' => json_encode($readiness)]);
    expect($this->service->recheckVerifiedSources($run))->toBe(1);
    $saved = json_decode(DB::table('nhl_pregame_context_run_games')->where('id', $work->id)->value('readiness'), true);
    expect($saved)->not->toHaveKeys(['comparison_progress', 'incomplete_player_ids']);
    expect($saved['source_blockers'])->toBe(['Missing exposure']);
});

it('reports the repaired games reference progress instead of the unrelated original date cursor', function (): void {
    $run = ($this->recovery)();
    $this->service->coordinate($this->model->id);
    $reference = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->first();
    DB::table('nhl_pregame_workstream_tasks')->where('id', $reference->id)->update(['state' => 'working',
        'server' => 'repair-fixture', 'worker_pid' => 99, 'started_at' => now(), 'lease_expires_at' => now()->addMinute()]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('workstream_goals.areas.3.workers.0.task', 'Preparing repaired game references')
        ->assertJsonPath('workstream_goals.areas.3.workers.0.work_progress.label', '0 league populations completed · reading peer histories');
});

it('exposes scoped repair task evidence through the read only activity endpoint after a repair action', function (): void {
    $run = ($this->recovery)();
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'nhl_game_id' => 2022020001, 'state' => 'blocked']);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('workstream_goals.repair_activity.run_id', $run->id)
        ->assertJsonPath('workstream_goals.repair_activity.run_status', 'running')
        ->assertJsonPath('workstream_goals.repair_activity.games.0.game_id', 2022020001)
        ->assertJsonPath('workstream_goals.repair_activity.games.0.context_saved', false)
        ->assertJsonCount(7, 'workstream_goals.repair_activity.tasks');
});

it('retains recently recovered game evidence after its blocker clears', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'complete',
        'snapshot_completed_at' => now(), 'comparisons_completed_at' => now(), 'last_error' => null,
        'readiness' => json_encode(['source_recovery' => ['token' => 'private-recovery-token', 'pending' => false]])]);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->update(['state' => 'complete']);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('workstream_goals.repair_activity.games.0.state', 'complete')
        ->assertJsonPath('workstream_goals.repair_activity.games.0.context_saved', true);
});

it('does not mix another runs game evidence into the repair worker payload', function (): void {
    $run = ($this->recovery)();
    $other = $run->replicate();
    $other->model_run_id = null;
    $other->save();
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $other->id, 'nhl_game_id' => 2022020999,
        'game_date' => '2023-03-01', 'sequence' => 1, 'state' => 'blocked']);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    expect(array_column($response->json('workstream_goals.repair_activity.games'), 'game_id'))->toBe([2022020001]);
    expect($response->json('workstream_goals.repair_activity.run_id'))->toBe($run->id);
});

it('never exposes repair claim tokens or private recovery metadata in task activity', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_pregame_workstream_tasks')->where('id', ($this->task)('players')->id)
        ->update(['state' => 'claimed', 'claim_token' => '00000000-0000-4000-8000-000000000099', 'lease_expires_at' => now()->addMinute()]);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $tasks = $response->json('workstream_goals.repair_activity.tasks');
    expect(collect($tasks)->firstWhere('state', 'claimed'))->not->toBeNull();
    expect(json_encode($response->json('workstream_goals.repair_activity')))->not->toContain('00000000-0000-4000-8000-000000000099');
    expect($response->json('workstream_goals.areas.0.workers'))->toBe([]);
});

it('bounds repair activity games and marks omitted scope explicitly', function (): void {
    $run = ($this->recovery)();
    $rows = [];
    for ($index = 0; $index < 101; $index++) {
        $rows[] = ['run_id' => $run->id, 'nhl_game_id' => 2022021000 + $index,
            'game_date' => '2023-01-01', 'sequence' => 2 + $index, 'state' => 'blocked'];
    }
    DB::table('nhl_pregame_context_run_games')->insert($rows);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonCount(100, 'workstream_goals.repair_activity.games')
        ->assertJsonPath('workstream_goals.repair_activity.truncated', true);
});

it('does not admit queue work or alter repair task checkpoints when reading worker activity', function (): void {
    $run = ($this->recovery)();
    $before = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->orderBy('id')->get()->toJson();
    Bus::fake();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->orderBy('id')->get()->toJson())->toBe($before);
    Bus::assertNothingDispatched();
});

it('reads a generic blockers original game failure and all prepared prerequisite checks without a dataset guess', function (): void {
    $run = ($this->recovery)();
    $cause = 'Completed goalies participants are missing for one or both teams. Import the game summaries first.';
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['last_error' => $cause]);
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    $two = app(\App\Services\NhlTierTwoFactHealth::class);
    $saved = $two->cache()->get($two->key('20222023', 2));
    $saved['rows'][2022020001]['on_ice'] = ['coverage' => 'partial', 'quality' => 'fail',
        'checked_at' => now()->toIso8601String(), 'issues' => ['Event 36 belongs to another period.']];
    $two->cache()->forever($two->key('20222023', 2), $saved);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')
        ->assertOk()->assertJsonPath('original_error', $cause)->assertJsonPath('run_id', $run->id)->assertJsonCount(10, 'checks');
    expect(collect($response->json('checks'))->firstWhere('dataset', 'game_summaries')['verified'])->toBeTrue();
    expect(collect($response->json('checks'))->firstWhere('dataset', 'on_ice')['issues'])->toBe(['Event 36 belongs to another period.']);
});

it('keeps prerequisite resolution read only and never dispatches checks or repairs', function (): void {
    $run = ($this->recovery)();
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    $before = DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->first();
    Bus::fake();
    $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')->assertOk();
    expect((array) DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->first())->toBe((array) $before);
    Bus::assertNothingDispatched();
});

it('requires authentication for prerequisite evidence resolution', function (): void {
    $this->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')->assertUnauthorized();
});

it('blocks ordinary members from prerequisite evidence resolution', function (): void {
    $member = User::factory()->create();
    $this->actingAs($member)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')->assertForbidden();
});

it('rejects prerequisite evidence for a game outside the shared season inventory', function (): void {
    ($this->recovery)();
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020999&resolve_prerequisite=1')->assertUnprocessable();
});

it('returns absent saved prerequisite checks as unknown instead of passing them', function (): void {
    ($this->recovery)();
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    Cache::store('database')->flush();
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')->assertOk();
    expect(collect($response->json('checks'))->where('verified', true))->toHaveCount(0);
    expect(collect($response->json('checks'))->whereNotNull('quality'))->toHaveCount(0);
});

it('marks saved prerequisite proof stale after a later source mutation', function (): void {
    ($this->recovery)();
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    app(\App\Services\NhlTierOneHealth::class)->cache()->forever('pregame-dependency-change:2022020001', now()->addSecond()->toIso8601String());
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')->assertOk();
    expect(collect($response->json('checks'))->where('stale', true))->toHaveCount(10);
    expect(collect($response->json('checks'))->where('verified', true))->toHaveCount(0);
});

it('retains normal fact dataset validation when prerequisite resolution is off', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=0')
        ->assertUnprocessable()->assertJsonValidationErrors('fact_type');
});

it('validates the prerequisite resolution flag as a boolean', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=invalid')
        ->assertUnprocessable()->assertJsonValidationErrors('resolve_prerequisite');
});

it('retains the recorded recovery cause after the active game error has been cleared', function (): void {
    $run = ($this->recovery)();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['last_error' => null,
        'readiness' => json_encode(['source_recovery' => ['original_error' => 'Original source failure', 'token' => 'private-token']])]);
    $this->partialMock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20222023' => [2022020001]]);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-game-imports/facts?season=20222023&game_id=2022020001&resolve_prerequisite=1')
        ->assertOk()->assertJsonPath('original_error', 'Original source failure');
    expect($response->getContent())->not->toContain('private-token');
});

it('preserves other games task checkpoints when readmitting one repaired source game', function (): void {
    $run = ($this->recovery)();
    ($this->game)(2022020002, '2022-10-11');
    DB::table('nhl_pregame_workstream_tasks')->insert(['run_id' => $run->id,
        'goal_id' => ($this->task)('players')->goal_id, 'run_day_id' => ($this->task)('players')->run_day_id,
        'nhl_game_id' => 2022020002, 'unit_key' => 'game:2022020002', 'kind' => 'game',
        'state' => 'complete', 'cursor' => 104, 'completed_units' => 4, 'created_at' => now(), 'updated_at' => now()]);
    expect($this->service->recheckVerifiedSources($run))->toBe(1);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'nhl_game_id' => 2022020002, 'state' => 'complete', 'cursor' => 104, 'completed_units' => 4]);
});

it('keeps reference failures blocked without releasing component work', function (): void {
    $run = ($this->recovery)();
    $this->service->coordinate($this->model->id);
    $reference = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->first();
    $this->mock(NhlPregameLeagueResults::class)->shouldReceive('buildRecoveryAverages')
        ->once()->andThrow(new \App\Exceptions\NhlPregameContextDataUnavailable('Historical source still unavailable.'));
    $this->service->execute($reference->id, $reference->claim_token);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'blocked']);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'game')->where('state', 'blocked')->count())->toBe(5);
});

it('blocks unauthenticated area allocations', function (): void {
    $this->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertUnauthorized();
});

it('blocks ordinary members from area allocation', function (): void {
    $user = User::factory()->create(['email' => 'member@example.test']);
    $this->actingAs($user)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertForbidden();
});

it('persists six area allocations and exposes them through authorized HTTP', function (): void {
    $this->limits['players'] = 4;
    $this->limits['goalies'] = 0;
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertOk();
    $this->assertDatabaseHas('nhl_pregame_workstream_goals', ['model_run_id' => $this->model->id, 'area' => 'players', 'worker_limit' => 4]);
    ($this->read)()->assertOk()->assertJsonCount(6, 'props.pregame.workstream_goals.areas')
        ->assertJsonPath('props.pregame.workstream_goals.areas.0.worker_limit', 4)
        ->assertJsonPath('props.pregame.workstream_goals.areas.2.worker_limit', 0);
    Bus::assertDispatched(CoordinateNhlPregameWorkstreamsJob::class);
});

it('exposes the saved source diagnosis with a blocked task for root cause navigation', function (): void {
    ($this->game)(); $run = ($this->start)();
    $task = ($this->task)('players');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'blocked', 'last_error' => 'Prerequisite repair required']);
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['readiness' => json_encode([
        'source_diagnostics' => [['code' => 'missing_shifts', 'detail' => 'Player shifts are missing.']],
    ], JSON_THROW_ON_ERROR)]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workstream_goals.areas.0.blockers.0.state', 'blocked')
        ->assertJsonPath('props.pregame.workstream_goals.areas.0.blockers.0.diagnoses.0.code', 'missing_shifts');
});

it('requires all area limits', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => ['players' => 2]])->assertUnprocessable();
    expect(DB::table('nhl_pregame_workstream_goals')->count())->toBe(0);
});

it('persists hygiene opt in and reads its allocations through the activity endpoint', function (): void {
    $this->limits['players'] = 6;
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits, 'hygiene' => true])->assertOk();
    expect(data_get($this->model->fresh()->run_config, 'pregame_hygiene.enabled'))->toBeTrue();
    $this->assertDatabaseHas('nhl_pregame_workstream_goals', ['model_run_id' => $this->model->id, 'area' => 'players', 'worker_limit' => 6]);
    $this->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('workstream_goals.hygiene_enabled', true)->assertJsonPath('workstream_goals.areas.0.worker_limit', 6);
    Bus::assertDispatched(\App\Jobs\RefreshNhlSatPregameHealthJob::class);
});

it('pauses every hygiene area by assigning zero while retaining enrollment', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals',
        ['areas' => array_fill_keys(array_keys($this->limits), 0), 'hygiene' => true])->assertOk();
    expect((int) DB::table('nhl_pregame_workstream_goals')->sum('worker_limit'))->toBe(0);
    $this->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()->assertJsonPath('workstream_goals.hygiene_enabled', true);
});

it('does not create a new statistical model revision for hygiene allocation', function (): void {
    $before = $this->model->updated_at->toIso8601String(); $this->travel(1)->minutes();
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits, 'hygiene' => true])->assertOk();
    expect($this->model->fresh()->updated_at->toIso8601String())->toBe($before);
});

it('rejects a malformed hygiene control flag without enrolling goals', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits, 'hygiene' => 'maybe'])->assertUnprocessable();
    expect(DB::table('nhl_pregame_workstream_goals')->count())->toBe(0);
});

it('keeps normal allocations out of the new hygiene mode', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertOk();
    expect(data_get($this->model->fresh()->run_config, 'pregame_hygiene.enabled'))->toBeNull();
});

it('does not enroll a production model through hygiene controls', function (): void {
    $this->model->update(['name' => 'sat_v2']);
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits, 'hygiene' => true])->assertConflict();
    expect(DB::table('nhl_pregame_workstream_goals')->count())->toBe(0);
});

it('claims newest completed dates first only for hygiene runs', function (): void {
    ($this->game)(2022020001, '2022-10-10'); ($this->game)(2022020002, '2022-10-11');
    $run = ($this->start)();
    $run->update(['options' => [...$run->options, 'hygiene_pipeline' => true]]);
    $this->service->coordinate($this->model->id);
    $claims = DB::table('nhl_pregame_workstream_tasks as t')->join('nhl_pregame_workstream_goals as g', 'g.id', '=', 't.goal_id')
        ->where('t.run_id', $run->id)->where('g.area', 'teams')->where('t.state', 'claimed')->pluck('t.nhl_game_id')->all();
    expect(array_map('intval', $claims))->toBe([2022020002]);
});

it('accepts a game bound hygiene repair only from the matching published assessment', function (): void {
    ($this->game)(); $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['counts_checked_at' => '2026-11-26T16:00:00+00:00',
        'data_health' => ['hygiene' => ['repairs' => [['game_id' => 2022020001, 'source_model_id' => $this->model->id, 'areas' => ['players' => true]]]]]]);
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair',
        ['hygiene_game_id' => 2022020001, 'hygiene_checked_at' => '2026-11-26T16:00:00+00:00'])->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($run->options['game_ids'])->toBe([2022020001])->and($run->options['only_missing'])->toBeFalse()
        ->and($run->options['hygiene_pipeline'])->toBeTrue()->and($run->options['repair_sources'])->toBeFalse();
    $this->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()->assertJsonPath('run.id', $run->id);
});

it('rejects stale hygiene repair evidence', function (): void {
    $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['counts_checked_at' => 'newer']);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair',
        ['hygiene_game_id' => 2022020001, 'hygiene_checked_at' => 'older'])->assertConflict();
    expect(NhlPregameContextRun::count())->toBe(0);
});

it('rejects a supplemental model candidate from pilot hygiene repair', function (): void {
    $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['counts_checked_at' => 'same',
        'data_health' => ['hygiene' => ['repairs' => [['game_id' => 2022020001, 'source_model_id' => 999, 'areas' => ['players' => true]]]]]]);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair',
        ['hygiene_game_id' => 2022020001, 'hygiene_checked_at' => 'same'])->assertConflict();
});

it('rejects mixed hygiene and legacy repair scopes', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair',
        ['hygiene_game_id' => 2022020001, 'hygiene_checked_at' => 'same', 'area' => 'players'])->assertUnprocessable();
});

it('selects at most ten newest pilot hygiene repairs from prepared evidence', function (): void {
    $this->service->enrol($this->model); $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $candidates = array_map(fn ($day) => ['game_id' => 2022020000 + $day, 'date' => sprintf('2022-10-%02d', $day),
        'source_model_id' => $this->model->id, 'areas' => ['players' => true]], range(1, 12));
    $candidates[] = ['game_id' => 2026020001, 'date' => '2026-11-26', 'source_model_id' => 999, 'areas' => ['players' => true]];
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['data_health' => ['hygiene' => ['version' => \App\Services\NhlPregameHygiene::VERSION, 'repairs' => $candidates]]]);
    $run = NhlPregameContextRun::create(['model_run_id' => $this->model->id, 'action' => 'backfill', 'status' => 'queued', 'season_ids' => ['20222023']]);
    $this->mock(NhlPregameContextOrchestrator::class)->shouldReceive('queueModelRepair')->once()
        ->withArgs(fn ($model, $user, $options): bool => $model->id === $this->model->id && $user === null
            && $options['hygiene_pipeline'] === true && $options['game_ids'] === range(2022020012, 2022020003))
        ->andReturn($run);
    (new ReflectionMethod($this->service, 'maintainHygiene'))->invoke($this->service, $this->model);
});

it('does not repeat a hygiene repair within its cooldown', function (): void {
    $this->service->enrol($this->model); $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['data_health' => ['hygiene' => ['version' => \App\Services\NhlPregameHygiene::VERSION,
        'repairs' => [['game_id' => 2022020001, 'date' => '2022-10-10', 'source_model_id' => $this->model->id, 'areas' => ['players' => true]]]]]]);
    $run = NhlPregameContextRun::create(['model_run_id' => $this->model->id, 'action' => 'backfill', 'status' => 'queued', 'season_ids' => ['20222023']]);
    $this->mock(NhlPregameContextOrchestrator::class)->shouldReceive('queueModelRepair')->once()->andReturn($run);
    $method = new ReflectionMethod($this->service, 'maintainHygiene');
    $method->invoke($this->service, $this->model); $method->invoke($this->service, $this->model);
});

it('caps repeated automatic hygiene repairs at three for one source generation', function (): void {
    $this->service->enrol($this->model); $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->model), ['data_health' => ['hygiene' => ['version' => \App\Services\NhlPregameHygiene::VERSION,
        'repairs' => [['game_id' => 2022020001, 'date' => '2022-10-10', 'source_model_id' => $this->model->id, 'areas' => ['players' => true]]]]]]);
    $run = NhlPregameContextRun::create(['model_run_id' => $this->model->id, 'action' => 'backfill', 'status' => 'queued', 'season_ids' => ['20222023']]);
    $this->mock(NhlPregameContextOrchestrator::class)->shouldReceive('queueModelRepair')->times(3)->andReturn($run);
    $method = new ReflectionMethod($this->service, 'maintainHygiene');
    foreach (range(1, 4) as $unused) { $method->invoke($this->service, $this->model); $this->travel(16)->minutes(); }
});

it('admits no hygiene repair when every area allocation is paused', function (): void {
    $this->service->enrol($this->model);
    DB::table('nhl_pregame_workstream_goals')->update(['worker_limit' => 0]);
    $this->mock(NhlPregameContextOrchestrator::class)->shouldNotReceive('queueModelRepair');
    (new ReflectionMethod($this->service, 'maintainHygiene'))->invoke($this->service, $this->model);
    expect(NhlPregameContextRun::count())->toBe(0);
});

it('revokes stopped run restart permission after a later Stop update', function (): void {
    $run = NhlPregameContextRun::create(['model_run_id' => $this->model->id, 'action' => 'backfill', 'status' => 'stopped', 'season_ids' => ['20222023']]);
    $this->service->configureHygiene($this->model, $this->limits, true);
    $model = $this->model->fresh(); $method = new ReflectionMethod($this->service, 'hygieneRestartAuthorized');
    expect($method->invoke($this->service, $model, $run))->toBeTrue();
    $this->travel(2)->minutes(); $run->update(['last_error' => 'Stopped again']);
    expect($method->invoke($this->service, $model, $run->fresh()))->toBeFalse();
});

it('rejects negative area limits', function (): void {
    $this->limits['players'] = -1;
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertUnprocessable();
});

it('rejects fractional area limits', function (): void {
    $this->limits['players'] = 1.5;
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertUnprocessable();
});

it('caps the combined worker assignment at twenty five', function (): void {
    $this->limits['players'] = 25;
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertUnprocessable();
});

it('never substitutes a production model for an absent historical pilot', function (): void {
    $this->model->update(['name' => 'sat_v2']);
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $this->limits])->assertStatus(409);
    expect(DB::table('nhl_pregame_workstream_goals')->count())->toBe(0);
});

it('does not enrol or dispatch workers when merely reading the workspace', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workstream_goals.areas.0.state', 'unassessed');
    expect(DB::table('nhl_pregame_workstream_goals')->count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('seeds independently owned game and date tasks without altering source summaries', function (): void {
    ($this->game)();
    $before = DB::table('nhl_game_summaries')->orderBy('id')->get()->toJson();
    ($this->start)();
    expect(DB::table('nhl_pregame_workstream_tasks')->count())->toBe(7)
        ->and(DB::table('nhl_game_summaries')->orderBy('id')->get()->toJson())->toBe($before);
});

it('makes task seeding replay safe', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $this->service->seed($run);
    expect(DB::table('nhl_pregame_workstream_tasks')->count())->toBe(7);
});

it('claims league and team work before dependent player tasks', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    expect(($this->task)('teams')->state)->toBe('claimed')->and(($this->task)('league')->state)->toBe('claimed')
        ->and(($this->task)('players')->state)->toBe('pending')->and(($this->task)('goalies')->state)->toBe('pending');
});

it('honours zero allocation without admitting a task', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->allocate($this->model, array_fill_keys(array_keys($this->limits), 0));
    $this->service->coordinate($this->model->id);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('state', 'claimed')->count())->toBe(0);
});

it('changes live allocations without revoking already claimed work', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $task = ($this->task)('teams');
    $this->limits['teams'] = 0;
    $this->service->allocate($this->model, $this->limits);
    $this->service->execute($task->id, $task->claim_token);
    expect(($this->task)('teams')->state)->toBe('complete');
});

it('does not exceed a live area limit across repeated coordination', function (): void {
    ($this->game)();
    ($this->game)(2022020002, '2022-10-11');
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $this->service->coordinate($this->model->id);
    $goal = DB::table('nhl_pregame_workstream_goals')->where('area', 'teams')->value('id');
    expect(DB::table('nhl_pregame_workstream_tasks')->where('goal_id', $goal)->where('state', 'claimed')->count())->toBe(1);
});

it('permits several workers in the same area when sufficient independent tasks exist', function (): void {
    ($this->game)();
    ($this->game)(2022020002, '2022-10-11');
    ($this->start)();
    $this->limits['teams'] = 2;
    $this->service->allocate($this->model, $this->limits);
    $this->service->coordinate($this->model->id);
    $goal = DB::table('nhl_pregame_workstream_goals')->where('area', 'teams')->value('id');
    expect(DB::table('nhl_pregame_workstream_tasks')->where('goal_id', $goal)->where('state', 'claimed')->count())->toBe(2);
});

it('releases player goalie and travel tasks after their own team task commits', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $task = ($this->task)('teams');
    $this->service->execute($task->id, $task->claim_token);
    $this->service->coordinate($this->model->id);
    expect(($this->task)('players')->state)->toBe('claimed')->and(($this->task)('goalies')->state)->toBe('claimed')
        ->and(($this->task)('travel')->state)->toBe('claimed');
});

it('separates goalie participants from skater participants', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $builder = app(NhlPregameContextBuilder::class);
    $builder->buildAreaPage($run, 2022020001, 'teams');
    $builder->buildAreaPage($run, 2022020001, 'goalies');
    expect(DB::table('nhl_player_game_pregame_contexts')->orderBy('nhl_player_id')->pluck('nhl_player_id')->all())->toBe([103, 104]);
    $builder->buildAreaPage($run, 2022020001, 'players');
    expect(DB::table('nhl_player_game_pregame_contexts')->count())->toBe(4);
});

it('keeps team metrics intact when travel writes its owned fields', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $builder = app(NhlPregameContextBuilder::class);
    $builder->buildAreaPage($run, 2022020001, 'teams');
    $before = DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->pluck('metrics')->all();
    $metricCount = DB::table('nhl_team_game_pregame_context_metrics')->count();
    $builder->buildAreaPage($run, 2022020001, 'travel');
    expect(DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->pluck('metrics')->all())->toBe($before)
        ->and(DB::table('nhl_team_game_pregame_context_metrics')->count())->toBeGreaterThan($metricCount);
});

it('preserves travel fields when team values are refreshed', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $builder = app(NhlPregameContextBuilder::class);
    $builder->buildAreaPage($run, 2022020001, 'teams');
    $builder->buildAreaPage($run, 2022020001, 'travel');
    $before = DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->pluck('schedule_metrics')->all();
    $builder->buildAreaPage($run, 2022020001, 'teams');
    expect(DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->pluck('schedule_metrics')->all())->toBe($before);
});

it('ignores stale and replaced task tokens', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $this->service->execute(($this->task)('teams')->id, 'stale-token');
    expect(DB::table('nhl_team_game_pregame_contexts')->count())->toBe(0);
});

it('recovers an expired delivery from its existing task checkpoint', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $old = ($this->task)('teams');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $old->id)->update(['lease_expires_at' => now()->subSecond()]);
    $this->service->coordinate($this->model->id);
    expect(($this->task)('teams')->claim_token)->not->toBe($old->claim_token)
        ->and(($this->task)('teams')->cursor)->toBe($old->cursor);
});

it('does not restart a stopped goal when new source data arrives', function (): void {
    ($this->game)();
    $run = ($this->start)();
    app(NhlPregameContextOrchestrator::class)->stopModelBackfill($this->model);
    $this->service->sourcesChanged('20222023', '2022-10-10 23:00:00');
    $this->service->coordinate($this->model->id);
    expect(NhlPregameContextRun::count())->toBe(1)->and($run->fresh()->status)->toBe('stopped');
});

it('revokes every unfinished task token on Stop and keeps completed context', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $task = ($this->task)('teams');
    $this->service->execute($task->id, $task->claim_token);
    app(NhlPregameContextOrchestrator::class)->stopModelBackfill($this->model);
    expect(DB::table('nhl_pregame_workstream_tasks')->whereIn('state', ['claimed', 'working', 'pending'])->count())->toBe(0)
        ->and(DB::table('nhl_team_game_pregame_contexts')->count())->toBe(2);
});

it('pauses after claimed deliveries drain instead of waiting for pending tasks', function (): void {
    ($this->game)();
    ($this->start)();
    app(NhlPregameContextOrchestrator::class)->pauseModelBackfill($this->model);
    $this->service->coordinate($this->model->id);
    expect(NhlPregameContextRun::latestForModel($this->model->id)->status)->toBe('paused');
});

it('does not reset a legacy active run or its checkpoints', function (): void {
    $this->service->enrol($this->model);
    $run = app(NhlPregameContextOrchestrator::class)->queueModelBackfill($this->model);
    $before = $run->getRawOriginal();
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->getRawOriginal())->toBe($before)->and(DB::table('nhl_pregame_workstream_tasks')->count())->toBe(0);
});

it('invalidates only enrolled historical goals for a relevant source season', function (): void {
    $this->service->enrol($this->model);
    $this->service->sourcesChanged('20262027');
    expect(DB::table('nhl_pregame_workstream_goals')->whereNotNull('dirty_from')->count())->toBe(0);
    $this->service->sourcesChanged('20222023', '2022-10-10 23:00:00');
    expect(DB::table('nhl_pregame_workstream_goals')->whereNotNull('dirty_from')->count())->toBe(6);
});

it('rejects arbitrary area repair names', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['area' => 'production'])->assertUnprocessable();
});

it('reports actual worker identity separately from queued task counts', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $this->service->coordinate($this->model->id);
    $task = ($this->task)('teams');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'working',
        'server' => 'queue-fixture', 'worker_pid' => 42, 'started_at' => now(), 'lease_expires_at' => now()->addMinute()]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workstream_goals.areas.1.workers.0.pid', 42)
        ->assertJsonPath('props.pregame.workstream_goals.areas.1.workers.0.run_id', $run->id)
        ->assertJsonPath('props.pregame.workstream_goals.areas.1.workers.0.state', 'running');
});

it('can finish a small goal run and expose the resulting area completion through HTTP', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $results = $this->mock(NhlPregameLeagueResults::class);
    $results->shouldReceive('buildNextAverages')->andReturn(true);
    $results->shouldReceive('attachGameComparisonsPage')->andReturn(true);
    $results->shouldReceive('releaseDayPeerPage')->andReturn(false);
    for ($step = 0; $step < 30 && $run->fresh()->status !== 'completed'; $step++) {
        $this->service->coordinate($this->model->id);
        foreach (DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('state', 'claimed')->get() as $task) {
            $this->service->execute($task->id, $task->claim_token);
        }
    }
    expect($run->fresh()->status)->toBe('completed')->and(DB::table('nhl_player_game_pregame_contexts')->count())->toBe(4);
    $this->service->coordinate($this->model->id);
    ($this->read)()->assertJsonPath('props.pregame.workstream_goals.areas.0.state', 'complete')
        ->assertJsonPath('props.pregame.workstream_goals.areas.0.remaining', 0);
    Bus::assertDispatched(WorkNhlPregameWorkstreamTaskJob::class);
});

it('keeps rankings waiting until both references and all component tasks are complete', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    expect(DB::table('nhl_pregame_workstream_tasks as t')->join('nhl_pregame_workstream_goals as g', 'g.id', '=', 't.goal_id')
        ->where('g.area', 'rankings')->where('t.state', 'claimed')->count())->toBe(0);
});

it('does not count queued deliveries as executing workers', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $area = collect($this->service->payload($this->model)['areas'])->firstWhere('key', 'teams');
    expect($area['workers'])->toBe([])->and($area['counts']['claimed'])->toBe(1);
});

it('does not declare source-free seasons complete merely because the selection is empty', function (): void {
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $area = $this->service->payload($this->model)['areas'][0];
    expect($area['state'])->toBe('unassessed')->and($area['last_error'])->toContain('No completed schedule games');
});

it('does not report completion when task records disappear', function (): void {
    ($this->game)();
    $run = ($this->start)();
    DB::table('nhl_pregame_workstream_tasks')->where('id', ($this->task)('players')->id)->delete();
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('failed')->and($run->fresh()->last_error)->toContain('inventory');
});

it('counts actual saved game days when validating workstream inventory', function (array $dates, int $expected): void {
    foreach ($dates as $index => $date) {
        ($this->game)(2022020001 + $index, $date);
    }
    $run = ($this->start)();
    $this->service->coordinate($this->model->id);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->count())->toBe($expected);
    expect($run->fresh()->status)->toBe('running');
    expect(data_get($run->fresh()->options, 'workstream_inventory_failed'))->toBeNull();
})->with([
    'one game one day' => [['2022-10-10'], 7],
    'two games one day' => [['2022-10-10', '2022-10-10'], 12],
    'three games two days' => [['2022-10-10', '2022-10-10', '2022-10-11'], 19],
]);

it('automatically recovers an intact latest pilot falsely failed by inventory counting', function (): void {
    ($this->game)();
    $run = ($this->start)();
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('running')->and($run->fresh()->last_error)->toBeNull();
    expect($run->fresh()->options)->not->toHaveKey('workstream_inventory_failed');
    expect(NhlPregameContextRun::latestForModel($this->model->id)->id)->toBe($run->id);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('run.status', 'running');
});

it('preserves completed game and date task checkpoints during false inventory failure recovery', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $team = ($this->task)('teams');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $team->id)
        ->update(['state' => 'complete', 'cursor' => 104, 'completed_units' => 2, 'completed_at' => now()]);
    DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->update(['league_cursor' => 1, 'league_entity_cursor' => 91]);
    $checkpoint = (array) DB::table('nhl_pregame_workstream_tasks')->where('id', $team->id)->first();
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    expect((array) DB::table('nhl_pregame_workstream_tasks')->where('id', $team->id)->first())->toBe($checkpoint);
    $this->assertDatabaseHas('nhl_pregame_context_run_days', ['run_id' => $run->id, 'league_cursor' => 1, 'league_entity_cursor' => 91]);
});

it('picks up verified source repairs after recovering the false inventory failure', function (): void {
    $run = ($this->recovery)();
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('running')->and($run->fresh()->blocked_games)->toBe(1);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'nhl_game_id' => 2022020001, 'kind' => 'reference', 'state' => 'claimed']);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->count())->toBe(8);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('running');
});

it('prioritizes ready repaired game references ahead of the bulk historical league backlog', function (): void {
    ($this->game)(2022020002, '2022-10-11');
    $run = ($this->recovery)();
    $otherDay = \App\Models\NhlPregameContextRunDay::where('run_id', $run->id)->whereDate('game_date', '2022-10-11')->firstOrFail();
    $otherDay->update(['league_cursor' => 0, 'league_entity_cursor' => 0]);
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('nhl_game_id', 2022020002)
        ->update(['state' => 'pending', 'readiness' => '{}', 'last_error' => null]);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('run_day_id', $otherDay->id)
        ->update(['state' => 'pending', 'last_error' => null]);
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'kind' => 'reference', 'nhl_game_id' => 2022020001, 'state' => 'claimed']);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'kind' => 'date', 'run_day_id' => $otherDay->id, 'state' => 'pending']);
});

it('does not automatically recover intentionally paused or stopped inventory flagged runs', function (string $status): void {
    ($this->game)();
    $run = ($this->start)();
    ($this->inventoryFailure)($run);
    $run->update(['status' => $status]);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe($status);
    Bus::assertNotDispatched(WorkNhlPregameWorkstreamTaskJob::class);
})->with(['paused', 'stopped']);

it('keeps real task failures failed even if an inventory error subsequently masked them', function (): void {
    ($this->game)();
    $run = ($this->start)();
    DB::table('nhl_pregame_workstream_tasks')->where('id', ($this->task)('players')->id)
        ->update(['state' => 'failed', 'last_error' => 'Actual calculation failed']);
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('failed');
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id, 'state' => 'failed', 'last_error' => 'Actual calculation failed']);
    Bus::assertNotDispatched(WorkNhlPregameWorkstreamTaskJob::class);
});

it('keeps an actually incomplete inventory failed under the corrected day count', function (): void {
    ($this->game)();
    $run = ($this->start)();
    DB::table('nhl_pregame_workstream_tasks')->where('id', ($this->task)('players')->id)->delete();
    ($this->inventoryFailure)($run);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('failed');
    expect(data_get($run->fresh()->options, 'workstream_inventory_failed'))->toBeTrue();
    Bus::assertNotDispatched(WorkNhlPregameWorkstreamTaskJob::class);
});

it('does not automatically resume a genuine run failure without the exact inventory failure reason', function (): void {
    ($this->game)();
    $run = ($this->start)();
    ($this->inventoryFailure)($run);
    $run->update(['last_error' => 'A workstream task failed. View issues for the specific task and repair action.']);
    $this->service->coordinate($this->model->id);
    expect($run->fresh()->status)->toBe('failed')->and($run->fresh()->last_error)->toContain('A workstream task failed');
    Bus::assertNotDispatched(WorkNhlPregameWorkstreamTaskJob::class);
});

it('retains the earliest dirty cutoff across several committed source changes', function (): void {
    $this->service->enrol($this->model);
    $this->service->sourcesChanged('20222023', '2022-11-10 23:00:00');
    $this->service->sourcesChanged('20222023', '2022-10-10 23:00:00');
    $this->service->sourcesChanged('20222023', '2022-12-10 23:00:00');
    expect(DB::table('nhl_pregame_workstream_goals')->where('area', 'players')->value('dirty_from'))->toBe('2022-10-10 23:00:00');
});

it('keeps missing goalie participants visible as a source blocker', function (): void {
    ($this->game)();
    DB::table('nhl_game_summaries')->whereIn('nhl_player_id', [103, 104])->delete();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $team = ($this->task)('teams');
    $this->service->execute($team->id, $team->claim_token);
    $this->service->coordinate($this->model->id);
    $goalies = ($this->task)('goalies');
    $this->service->execute($goalies->id, $goalies->claim_token);
    expect(($this->task)('goalies')->state)->toBe('blocked')
        ->and(($this->task)('goalies')->last_error)->toContain('goalies participants are missing');
});

it('bounds repeated expired-lease recovery instead of retrying forever', function (): void {
    ($this->game)();
    ($this->start)();
    $this->service->coordinate($this->model->id);
    $task = ($this->task)('teams');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['attempts' => 3, 'lease_expires_at' => now()->subSecond()]);
    $this->service->coordinate($this->model->id);
    expect(($this->task)('teams')->state)->toBe('failed')->and(($this->task)('teams')->last_error)->toContain('expired repeatedly');
});

it('preserves canonical team and player metrics when splitting the legacy snapshot into areas', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    DB::table('nhl_games')->where('nhl_game_id', 2022020000)->update(['home_team_score' => 3, 'away_team_score' => 2,
        'home_team_sog' => 28, 'away_team_sog' => 25]);
    foreach ([101 => 1, 102 => 2, 103 => 1, 104 => 2] as $player => $team) {
        DB::table('nhl_player_game_strength_summaries')->updateOrInsert(['nhl_game_id' => 2022020000,
            'nhl_player_id' => $player, 'strength' => 'EV'], [
            'player_id' => Player::where('nhl_id', $player)->value('id'), 'nhl_player_id' => $player,
            'team_id' => $team, 'strength' => 'EV', 'toi' => 900, 'satf' => 15, 'sata' => 12,
            'sf' => 8, 'sa' => 6, 'gf' => 2, 'ga' => 1, 'individual_pts' => 1]);
    }
    foreach ([101 => 1, 102 => 2] as $player => $team) {
        $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2022020000,
            'period' => 1, 'seconds_in_game' => 120, 'type_desc_key' => 'goal']);
        DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $play, 'nhl_game_id' => 2022020000,
            'team_id' => $team, 'shooter_player_id' => $player, 'attempt_result' => 'goal',
            'is_shot_attempt' => true, 'is_shot_on_goal' => true, 'is_goal' => true,
            'strength' => 'EV', 'strength_bucket' => 'ev', 'period_type' => 'REG']);
    }
    ($this->game)();
    $run = ($this->start)();
    $builder = app(NhlPregameContextBuilder::class);
    foreach (['teams', 'travel', 'players', 'goalies'] as $area) {
        $builder->buildAreaPage($run, 2022020001, $area);
    }
    $baseline = $this->model->replicate();
    $baseline->run_key = 'canonical-comparison';
    $baseline->name = 'Canonical baseline';
    $baseline->save();
    $legacy = NhlPregameContextRun::create(['model_run_id' => $baseline->id, 'action' => 'backfill', 'status' => 'running',
        'season_ids' => ['20222023'], 'options' => ['train_season_ids' => ['20222023']]]);
    $builder->build($legacy, 2022020001);
    foreach (['team' => 'nhl_team_id', 'player' => 'nhl_player_id'] as $entity => $key) {
        $columns = $entity === 'team' ? [$key, 'metrics', 'opponent_metrics', 'schedule_metrics'] : [$key, 'metrics'];
        $current = DB::table('nhl_'.$entity.'_game_pregame_contexts')->where('model_run_id', $this->model->id)->orderBy($key)->get($columns);
        $original = DB::table('nhl_'.$entity.'_game_pregame_contexts')->where('model_run_id', $baseline->id)->orderBy($key)->get($columns);
        expect($current->toJson())->toBe($original->toJson());
    }
});

it('resumes a paused workstream run without changing completed task checkpoints', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $this->service->coordinate($this->model->id);
    $team = ($this->task)('teams');
    $this->service->execute($team->id, $team->claim_token);
    app(NhlPregameContextOrchestrator::class)->pauseModelBackfill($this->model);
    DB::table('nhl_pregame_workstream_tasks')->where('state', 'claimed')
        ->update(['state' => 'pending', 'claim_token' => null, 'lease_expires_at' => null]);
    $this->service->coordinate($this->model->id);
    $before = (array) ($this->task)('teams');
    app(NhlPregameContextOrchestrator::class)->resumeModelBackfill($this->model);
    expect((array) ($this->task)('teams'))->toBe($before)->and($run->fresh()->status)->toBe('running');
});

it('requires team context before writing player records', function (): void {
    ($this->game)();
    $run = ($this->start)();
    expect(fn () => app(NhlPregameContextBuilder::class)->buildAreaPage($run, 2022020001, 'players'))
        ->toThrow(\App\Exceptions\NhlPregameContextDataUnavailable::class, 'same-game team context');
    expect(DB::table('nhl_player_game_pregame_contexts')->count())->toBe(0);
});

it('resumes the blocked cleanup belonging to a failed game without discarding its cursor', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $team = ($this->task)('teams');
    DB::table('nhl_pregame_workstream_tasks')->where('id', $team->id)->update(['state' => 'failed']);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'cleanup')
        ->update(['state' => 'blocked', 'cursor' => 12]);
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['state' => 'failed']);
    $run->update(['status' => 'failed']);
    $this->service->resume($run);
    $cleanup = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'cleanup')->first();
    expect($cleanup->state)->toBe('pending')->and((int) $cleanup->cursor)->toBe(12)
        ->and(($this->task)('teams')->state)->toBe('pending')->and($run->fresh()->status)->toBe('running');
});

it('creates an automatically processed single game discovery and exposes its linked progress through HTTP', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    expect($child->action)->toBe('discover')->and(data_get($child->payload, 'pregame_repair_game_id'))->toBe(2022020001)
        ->and(data_get($child->payload, 'pregame_repair_run_id'))->toBe($run->id)
        ->and(data_get($child->payload, 'auto_process'))->toBeTrue();
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.game_id', 2022020001)
        ->assertJsonPath('props.pregame.source_repairs.0.import_run_id', $child->id)
        ->assertJsonPath('props.pregame.source_repairs.0.state', 'queued');
});

it('reuses source discoveries and postpones context while their historical imports are active', function (): void {
    $run = ($this->missingSources)();
    $this->service->coordinate($this->model->id);
    $this->service->coordinate($this->model->id);
    expect(\App\Models\NhlGameImportRun::count())->toBe(1)
        ->and(DB::table('nhl_pregame_workstream_tasks')->count())->toBe(0)->and($run->fresh()->status)->toBe('running');
    ($this->read)()->assertJsonPath('props.pregame.run.processed', 0)->assertJsonPath('props.pregame.run.excluded', 0);
});

it('distinguishes discovery from Full import activity', function (): void {
    ($this->missingSources)();
    $child = ($this->sourceChild)();
    $child->update(['status' => 'running']);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.state', 'discovering');
    $child->update(['payload' => array_merge($child->payload, ['processing_started_at' => now()->toIso8601String()])]);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.state', 'importing');
});

it('retains the provider error in source repair rows and blocked outcomes', function (): void {
    $run = ($this->missingSources)();
    ($this->sourceChild)()->update(['status' => 'failed', 'last_error' => 'Shift source unavailable.']);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'blocked', 'last_error' => 'Shift source unavailable.']);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.error', 'Shift source unavailable.');
});

it('waits for the queued Full listener after discovery completes', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    DB::table('nhl_import_progress')->insert(['run_id' => $child->id, 'game_id' => 2022020001,
        'season_id' => '20222023', 'game_date' => '2022-10-10', 'import_type' => 'pbp', 'status' => 'scheduled']);
    $child->update(['status' => 'completed']);
    expect(app(\App\Services\NhlPregameSourceRepairs::class)->ready($run))->toBeFalse();
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.imported', false)
        ->assertJsonPath('props.pregame.source_repairs.0.state', 'queued');
});

it('reports an empty completed discovery as failed rather than imported', function (): void {
    ($this->missingSources)();
    ($this->sourceChild)()->update(['status' => 'completed']);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.state', 'failed');
});

it('admits context after Full enrichment and both team summaries have committed', function (): void {
    ($this->missingSources)();
    $child = ($this->sourceChild)();
    foreach ([101 => 1, 102 => 2, 103 => 1, 104 => 2] as $player => $team) {
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2022020001, 'nhl_team_id' => $team, 'nhl_player_id' => $player, 'toi' => 900]);
    }
    $child->update(['status' => 'completed', 'payload' => array_merge($child->payload,
        ['post_process_enrichment_completed_at' => now()->toIso8601String()])]);
    $this->service->coordinate($this->model->id);
    expect(DB::table('nhl_pregame_workstream_tasks')->count())->toBe(7)->and(($this->task)('teams')->state)->toBe('claimed');
});

it('does not accept completed imports that still lack both team summaries', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    $child->update(['status' => 'completed', 'payload' => array_merge($child->payload,
        ['post_process_enrichment_completed_at' => now()->toIso8601String()])]);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'blocked',
        'last_error' => 'Full import finished without player summaries for both teams.']);
});

it('pauses linked imports when their parent maintenance pauses', function (): void {
    $run = ($this->missingSources)();
    $run->update(['status' => 'pausing']);
    $this->service->coordinate($this->model->id);
    expect(($this->sourceChild)()->fresh()->status)->toBe('paused')->and($run->fresh()->status)->toBe('paused');
});

it('cancels only owned source imports when maintenance stops', function (): void {
    ($this->missingSources)();
    $other = \App\Models\NhlGameImportRun::create(['action' => 'discover', 'mode' => 'date', 'status' => 'queued',
        'start_date' => '2022-10-11', 'end_date' => '2022-10-11', 'date_count' => 1, 'payload' => []]);
    app(NhlPregameContextOrchestrator::class)->stopModelBackfill($this->model);
    expect(($this->sourceChild)()->fresh()->status)->toBe('cancelled')->and($other->fresh()->status)->toBe('queued');
});

it('rejects retrying games outside the latest pilot repair', function (): void {
    ($this->missingSources)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['game_id' => 999])->assertUnprocessable();
});

it('keeps autonomous source invalidation from opting into new imports', function (): void {
    $run = $this->service->repair($this->model);
    expect(data_get($run->options, 'repair_sources'))->toBeFalse();
});

it('discovers only the requested repair game even when the NHL date contains other games', function (): void {
    ($this->missingSources)();
    $child = ($this->sourceChild)();
    $service = \Mockery::mock(\App\Services\NhlDiscoverGames::class, [app(\App\Repositories\NhlImportProgressRepo::class)])->makePartial();
    $service->shouldReceive('getAPIData')->once()->andReturn(['games' => array_map(fn ($id) => [
        'id' => $id, 'season' => 20222023, 'gameType' => 2, 'gameState' => 'OFF', 'gameDate' => '2022-10-10',
    ], [2022020001, 2022020002])]);
    $service->discoverDay('2022-10-10', $child->id);
    expect(DB::table('nhl_import_progress')->where('run_id', $child->id)->distinct()->pluck('game_id')->map(fn ($id) => (int) $id)->all())
        ->toBe([2022020001]);
});

it('prevents the queued Full listener from starting imports after its repair parent pauses', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    $child->update(['status' => 'completed', 'payload' => array_merge($child->payload,
        ['discovery_completed_dates' => ['2022-10-10']])]);
    $run->update(['status' => 'paused']);
    app(\App\Services\DiscoveredGameProcessing::class)->start($child->id);
    expect($child->fresh()->status)->toBe('completed')
        ->and(data_get($child->fresh()->payload, 'processing_started_at'))->toBeNull();
});

it('fences linked import admission immediately when its repair parent pauses', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    $run->update(['status' => 'paused']);
    expect(app(\App\Services\NhlGameImportRunControl::class)->canAdvance($child->id))->toBeFalse();
});

it('rejects late import commits after the parent Stop fence wins', function (): void {
    $run = ($this->missingSources)();
    $child = ($this->sourceChild)();
    $control = app(\App\Services\NhlGameImportRunControl::class);
    $generation = $control->generationFor($child->id);
    $token = $control->claim($child->id, $generation, 'discovery:2022-10-10', 60);
    $run->update(['status' => 'stopped']);
    expect(fn () => $control->finish($child->id, $generation, 'discovery:2022-10-10', $token, true))
        ->toThrow(\App\Exceptions\NhlGameImportRunCancelled::class);
});

it('accepts a settled failed game retry with a new game scoped repair and exposes that run through HTTP', function (): void {
    $old = ($this->missingSources)();
    ($this->sourceChild)()->update(['status' => 'failed', 'last_error' => 'Source unavailable.']);
    $this->service->coordinate($this->model->id);
    expect($old->fresh()->status)->toBe('completed');
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['game_id' => 2022020001])->assertAccepted();
    $retry = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($retry->id)->not->toBe($old->id)->and(data_get($retry->options, 'game_ids'))->toBe([2022020001]);
    ($this->read)()->assertJsonPath('props.pregame.run.id', $retry->id);
});

it('imports the actual missing historical source game instead of its later dependent game', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', 2022020000)->delete();
    ($this->start)();
    expect(\App\Models\NhlGameImportRun::count())->toBe(1)
        ->and(data_get(($this->sourceChild)()->payload, 'pregame_repair_game_id'))->toBe(2022020000);
    ($this->read)()->assertJsonCount(1, 'props.pregame.source_repairs')
        ->assertJsonPath('props.pregame.source_repairs.0.game_id', 2022020000);
});

it('finds the specific historical game with missing player exposure', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    ($this->game)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', 2022020000)->where('nhl_player_id', 101)->delete();
    ($this->start)();
    expect(data_get(($this->sourceChild)()->payload, 'pregame_repair_game_id'))->toBe(2022020000);
});

it('finds shot strengths without matching positive player exposure in the source game', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', 2022020000)->update(['strength' => 'PP', 'strength_bucket' => 'pp']);
    ($this->start)();
    expect(data_get(($this->sourceChild)()->payload, 'pregame_repair_game_id'))->toBe(2022020000);
});

it('preserves valid Train samples and unavailable recent windows without rejecting the entire player page', function (): void {
    ($this->game)(2022020000, '2022-10-08');
    ($this->game)(2022020001, '2022-10-09');
    ($this->game)(2022020002, '2022-10-10');
    DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', 2022020000)->delete();
    $run = $this->service->repair($this->model);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $builder = app(NhlPregameContextBuilder::class);
    $builder->buildAreaPage($run, 2022020002, 'teams');
    $page = $builder->buildAreaPage($run, 2022020002, 'players');
    $metrics = json_decode(DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', 2022020002)
        ->where('nhl_player_id', 101)->value('metrics'), true);
    expect($metrics['strength']['EV']['train']['usable_games'])->toBe(1)
        ->and($metrics['strength']['EV']['train']['individual_missing_games'])->toBe(1)
        ->and($metrics['strength']['EV']['train']['sat'])->toBe(1)
        ->and((float) $metrics['strength']['EV']['train']['sat_per_60'])->toBe(4.0)
        ->and($metrics['strength']['EV']['last_5']['sat_per_60'])->toBeNull()
        ->and($page['incomplete_player_ids'])->toContain(101);
});

it('commits and exposes per game recent window quality without converting the snapshot into a source exclusion', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->where('nhl_game_id', 2022020000)->delete();
    $run = $this->service->repair($this->model);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    app(NhlPregameContextBuilder::class)->buildAreaPage($run, 2022020001, 'teams');
    $task = DB::table('nhl_pregame_workstream_tasks as t')->join('nhl_pregame_workstream_goals as g', 'g.id', '=', 't.goal_id')
        ->where('t.run_id', $run->id)->where('t.nhl_game_id', 2022020001)->where('g.area', 'players')->first('t.*');
    $token = '00000000-0000-4000-8000-000000000001';
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'claimed',
        'claim_token' => $token, 'lease_expires_at' => now()->addMinutes(5)]);
    $this->service->execute($task->id, $token);
    expect(DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->value('state'))->toBe('complete');
    ($this->read)()->assertJsonPath('props.pregame.run.incomplete_games', 1)
        ->assertJsonPath('props.pregame.incomplete_contexts.0.game_id', 2022020001)
        ->assertJsonPath('props.pregame.incomplete_contexts.0.player_ids.0', 101);
});

it('rechecks historical source quality after an import reports Full completion', function (): void {
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->delete();
    $run = ($this->start)();
    $child = ($this->sourceChild)();
    $child->update(['status' => 'completed', 'payload' => array_merge($child->payload,
        ['post_process_enrichment_completed_at' => now()->toIso8601String()])]);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'blocked',
        'last_error' => 'Missing shot-attempt facts for this historical game.']);
});

it('keeps source auditing inside the exact requested game selection on a scoped retry', function (): void {
    ($this->game)(2022020000, '2022-10-09');
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->delete();
    $run = $this->service->repair($this->model, $this->admin->id, [2022020001]);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect(\App\Models\NhlGameImportRun::count())->toBe(1)
        ->and(data_get(($this->sourceChild)()->payload, 'pregame_repair_game_id'))->toBe(2022020001);
});

it('does not audit production model sources through the historical pilot bridge', function (): void {
    $run = $this->service->repair($this->model, $this->admin->id);
    $this->model->update(['name' => 'Production']);
    expect(app(\App\Services\NhlPregameSourceRepairs::class)->gaps($run))->toBe([]);
});

it('blocks guests from replacing a pilot repair', function (): void {
    $this->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => 227, 'confirmed' => true])->assertUnauthorized();
});

it('blocks ordinary members from replacing a pilot repair', function (): void {
    $user = User::factory()->create(['email' => 'replace-member@example.test']);
    $this->actingAs($user)->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => 227, 'confirmed' => true])->assertForbidden();
});

it('requires explicit replacement confirmation before stopping the old run', function (): void {
    $old = ($this->outdated)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => $old->id, 'confirmed' => false])->assertUnprocessable();
    expect($old->fresh()->status)->toBe('running')->and(NhlPregameContextRun::count())->toBe(1);
});

it('replaces the exact outdated run and reads the new repair identity through HTTP while preserving snapshots', function (): void {
    $old = ($this->outdated)();
    app(NhlPregameContextBuilder::class)->buildAreaPage($old, 2022020001, 'teams');
    $before = DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->get()->toJson();
    ($this->read)()->assertJsonPath('props.pregame.run.replaceable_outdated_repair', true)
        ->assertJsonPath('props.pregame.issues.0.title', 'Outdated repair #'.$old->id);
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace',
        ['run_id' => $old->id, 'confirmed' => true])->assertAccepted();
    $new = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($old->fresh()->status)->toBe('stopped')->and($new->id)->not->toBe($old->id)
        ->and(data_get($new->options, 'source_audit_version'))->toBe(\App\Services\NhlPregameSourceRepairs::AUDIT_VERSION)
        ->and(data_get($new->options, 'repair_sources'))->toBeTrue()
        ->and(data_get($new->options, 'replaces_run_id'))->toBe($old->id)
        ->and(DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->get()->toJson())->toBe($before);
    ($this->read)()->assertJsonPath('props.pregame.run.id', $new->id)
        ->assertJsonPath('props.pregame.run.replaces_run_id', $old->id)
        ->assertJsonPath('props.pregame.run.replaceable_outdated_repair', false);
    Bus::assertDispatched(\App\Jobs\PrepareNhlPregameContextRunJob::class,
        fn ($job): bool => $job->runId === $new->id);
});

it('reuses a previously accepted replacement instead of creating a duplicate repair', function (): void {
    $old = ($this->outdated)();
    $body = ['run_id' => $old->id, 'confirmed' => true];
    $first = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace', $body)->assertAccepted();
    $this->postJson('/admin/nhl-sat-models/pregame/replace', $body)->assertAccepted()
        ->assertJsonPath('progress.id', $first->json('progress.id'));
    expect(NhlPregameContextRun::count())->toBe(2);
});

it('rejects an outdated confirmation after a different run became current', function (): void {
    $old = ($this->outdated)();
    $old->update(['status' => 'completed']);
    $new = $this->service->repair($this->model, $this->admin->id);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => $old->id, 'confirmed' => true])->assertStatus(409);
    expect($new->fresh()->status)->toBe('queued')->and(NhlPregameContextRun::count())->toBe(2);
});

it('refuses to replace an up to date repair', function (): void {
    ($this->game)();
    $run = ($this->start)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => $run->id, 'confirmed' => true])->assertStatus(409);
    expect($run->fresh()->status)->toBe('running')->and(NhlPregameContextRun::count())->toBe(1);
});

it('cannot stop another models run through the pilot replacement endpoint', function (): void {
    $old = ($this->outdated)();
    $other = NhlModelRun::create(['run_key' => 'other-production', 'name' => 'Production', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v2', 'status' => 'complete',
        'train_season_ids' => ['20242025'], 'target_season_id' => '20262027']);
    $otherRun = NhlPregameContextRun::create(['model_run_id' => $other->id, 'action' => 'backfill', 'status' => 'running', 'season_ids' => ['20262027']]);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/replace', ['run_id' => $otherRun->id, 'confirmed' => true])->assertStatus(409);
    expect($old->fresh()->status)->toBe('running')->and($otherRun->fresh()->status)->toBe('running');
});

it('does not classify current autonomous maintenance as an outdated manual repair', function (): void {
    $run = $this->service->repair($this->model);
    expect(\App\Services\NhlPregameWorkstreams::isOutdatedRepair($run))->toBeFalse();
});

it('checks the expected predecessor again inside shared repair admission', function (): void {
    $old = ($this->outdated)();
    $old->update(['status' => 'completed']);
    $new = $this->service->repair($this->model, $this->admin->id);
    $new->update(['status' => 'completed']);
    expect(fn () => $this->service->repair($this->model, $this->admin->id, [], $old->id))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(NhlPregameContextRun::count())->toBe(2);
});


it('persists an actionable source diagnosis through repair preparation and HTTP read', function (): void {
    ($this->game)();
    DB::table('nhl_boxscores')->delete();
    $run = ($this->start)();
    $readiness = json_decode(DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->value('readiness'), true);
    expect($readiness['source_diagnostics'][0]['code'])->toBe('boxscore_participants');
    ($this->read)()->assertJsonPath('props.pregame.diagnoses.0.code', 'boxscore_participants')
        ->assertJsonPath('props.pregame.diagnoses.0.game_count', 1)
        ->assertJsonPath('props.pregame.diagnoses.0.games.0.evidence.0.boxscore_rows', 0);
});

it('groups the same underlying source cause across games and areas', function (): void {
    ($this->game)();
    ($this->game)(2022020002, '2022-10-11');
    DB::table('nhl_shot_attempts_facts')->delete();
    $run = ($this->start)();
    $groups = app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run);
    expect($groups)->toHaveCount(1)->and($groups[0]['game_ids'])->toBe([2022020001, 2022020002]);
});

it('detects missing away goalie participation despite existing skater summaries', function (): void {
    ($this->game)();
    DB::table('nhl_game_summaries')->where('nhl_player_id', 104)->delete();
    $run = ($this->start)();
    $group = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->firstWhere('code', 'boxscore_participants');
    expect($group['games'][0]['evidence'][0]['side'])->toBe('away');
});

it('does not accept null goalie TOI as an actual completed participant', function (): void {
    ($this->game)();
    DB::table('nhl_game_summaries')->where('nhl_player_id', 103)->update(['toi' => null]);
    $run = ($this->start)();
    expect(collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->pluck('code'))->toContain('boxscore_participants');
});

it('records a one second appearance with absent shifts rather than dropping it', function (): void {
    ($this->game)();
    DB::table('nhl_game_summaries')->where('nhl_player_id', 103)->update(['toi' => 1]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 103)->delete();
    $run = ($this->start)();
    $group = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->firstWhere('code', 'missing_shifts');
    expect($group['games'][0]['evidence'][0])->toMatchArray(['player_id' => 103, 'summary_toi_seconds' => 1, 'imported_shift_seconds' => 0]);
});

it('records manpower evidence for a falsely classified empty net attempt', function (): void {
    ($this->game)();
    DB::table('play_by_plays')->update(['situation_code' => '1550']);
    DB::table('nhl_shot_attempts_facts')->update(['strength' => 'PK', 'strength_bucket' => 'pk']);
    $run = ($this->start)();
    $group = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->firstWhere('code', 'shot_strength');
    expect($group['games'][0]['evidence'][0])->toMatchArray(['stored_strength' => 'PK', 'manpower_strength' => 'EV', 'situation_code' => '1550']);
});

it('distinguishes goalie exposure from incorrect event manpower', function (): void {
    ($this->game)();
    DB::table('play_by_plays')->update(['situation_code' => '1541']);
    DB::table('nhl_shot_attempts_facts')->update(['shooter_player_id' => 103, 'strength' => 'PK', 'strength_bucket' => 'pk']);
    $run = ($this->start)();
    expect(collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->pluck('code'))->toContain('goalie_strength');
});

it('exposes a bounded evidence sample with its full affected record count', function (): void {
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->update(['strength' => 'PK', 'strength_bucket' => 'pk']);
    for ($index = 0; $index < 8; $index++) {
        $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2022020001, 'period' => 1, 'seconds_in_game' => 130 + $index, 'type_desc_key' => 'shot-on-goal']);
        DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $play, 'nhl_game_id' => 2022020001,
            'team_id' => 1, 'shooter_player_id' => 101, 'attempt_result' => 'shot', 'is_shot_attempt' => true,
            'strength' => 'PK', 'strength_bucket' => 'pk', 'period_type' => 'REG']);
    }
    $run = ($this->start)();
    $group = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->firstWhere('code', 'strength_mismatch');
    expect($group['games'][0]['evidence'])->toHaveCount(5)->and($group['games'][0]['affected_records'])->toBe(9);
});

it('requires authentication for a diagnosis repair', function (): void {
    $this->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => 1])->assertUnauthorized();
});

it('requires super admin permission for a diagnosis repair', function (): void {
    $member = User::factory()->create(['email' => 'diagnostic-member@example.test']);
    $this->actingAs($member)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => 1])->assertForbidden();
});

it('queues only the selected diagnosed source games and exposes their new run', function (): void {
    $old = ($this->diagnosed)();
    ($this->game)(2022020002, '2022-10-11');
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => $old->id])->assertAccepted();
    $new = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect(data_get($new->options, 'game_ids'))->toBe([2022020001]);
    ($this->read)()->assertJsonPath('props.pregame.run.id', $new->id);
    Bus::assertDispatched(\App\Jobs\PrepareNhlPregameContextRunJob::class, fn ($job): bool => $job->runId === $new->id);
});

it('rejects a diagnosis repair with no expected run', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts'])->assertUnprocessable();
});

it('rejects an unknown diagnosis code', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'invented', 'run_id' => 1])->assertUnprocessable();
});

it('rejects mixed diagnostic and arbitrary game scopes', function (): void {
    $old = ($this->diagnosed)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => $old->id, 'game_id' => 2022020002])->assertUnprocessable();
});

it('rejects a stale diagnostic repair after a newer run is created', function (): void {
    $old = ($this->diagnosed)();
    $this->service->repair($this->model, $this->admin->id);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => $old->id])->assertStatus(409);
});

it('does not start a second source repair over active maintenance', function (): void {
    $old = ($this->diagnosed)();
    $old->update(['status' => 'running']);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'shot_facts', 'run_id' => $old->id])->assertStatus(409);
    expect(NhlPregameContextRun::count())->toBe(1);
});

it('rejects a diagnosis that has already disappeared', function (): void {
    $old = ($this->diagnosed)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', ['issue_code' => 'missing_shifts', 'run_id' => $old->id])->assertStatus(409);
});

it('requires reassessment instead of inventing evidence for older blocked rows', function (): void {
    $old = ($this->diagnosed)();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $old->id)->update(['readiness' => '{}']);
    $group = app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($old)[0];
    expect($group['code'])->toBe('source_assessment')->and($group['games'][0]['evidence'])->toBe([]);
});

it('marks the preceding source audit version as requiring explicit replacement', function (): void {
    ($this->game)();
    $old = ($this->start)();
    $old->update(['options' => [...$old->options, 'source_audit_version' => 1]]);
    expect(NhlPregameWorkstreams::isOutdatedRepair($old->fresh()))->toBeTrue();
});

it('retains an unresolved diagnosis after Full reports completion', function (): void {
    ($this->game)();
    DB::table('nhl_shot_attempts_facts')->delete();
    $run = ($this->start)();
    $child = ($this->sourceChild)();
    $child->update(['status' => 'completed', 'payload' => [...$child->payload, 'post_process_enrichment_completed_at' => now()->toIso8601String()]]);
    $this->service->coordinate($this->model->id);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.source_verified', false)
        ->assertJsonPath('props.pregame.diagnoses.0.code', 'shot_facts');
});

it('resolves source diagnoses only after the repaired facts pass verification', function (): void {
    ($this->game)();
    $fact = DB::table('nhl_shot_attempts_facts')->first();
    DB::table('nhl_shot_attempts_facts')->delete();
    $run = ($this->start)();
    DB::table('nhl_shot_attempts_facts')->insert((array) $fact);
    $child = ($this->sourceChild)();
    $child->update(['status' => 'completed', 'payload' => [...$child->payload, 'post_process_enrichment_completed_at' => now()->toIso8601String()]]);
    $this->service->coordinate($this->model->id);
    ($this->read)()->assertJsonPath('props.pregame.source_repairs.0.source_verified', true)
        ->assertJsonCount(0, 'props.pregame.diagnoses');
});


it('rechecks the diagnostic predecessor under shared repair admission', function (): void {
    $old = ($this->diagnosed)();
    $new = $this->service->repair($this->model, $this->admin->id);
    $new->update(['status' => 'completed']);
    expect(fn () => app(NhlPregameContextOrchestrator::class)->queueModelRepair($this->model, $this->admin->id,
        ['diagnosis_run_id' => $old->id]))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(NhlPregameContextRun::count())->toBe(2);
});

it('finds incorrect shot strength even when the player has unrelated exposure at that strength', function (): void {
    ($this->game)();
    DB::table('play_by_plays')->update(['situation_code' => '1550']);
    DB::table('nhl_shot_attempts_facts')->update(['strength' => 'PK', 'strength_bucket' => 'pk']);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['strength' => 'PK']);
    $run = ($this->start)();
    $group = collect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->firstWhere('code', 'shot_strength');
    expect($group['games'][0]['evidence'][0]['matching_exposure_seconds'])->toBe(900);
});


it('does not demand ordinary shift exposure for a penalty shot attempt', function (): void {
    ($this->game)();
    DB::table('play_by_plays')->update(['situation_code' => '1010', 'metadata' => json_encode(['is_penalty_shot_attempt' => true])]);
    DB::table('nhl_shot_attempts_facts')->update(['strength' => 'PP', 'strength_bucket' => 'pp']);
    $run = ($this->start)();
    expect(app(\App\Services\NhlPregameSourceRepairs::class)->diagnoses($run))->toBe([]);
});


it('identifies an unfinished date prerequisite in repair activity without claiming an executing worker', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $date = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->first();
    DB::table('nhl_pregame_workstream_tasks')->where('id', $date->id)->update(['state' => 'pending']);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $reference = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'reference');
    expect($reference['reason'])->toBe('Waiting for 2022-10-10 league references (task #'.$date->id.').');
    expect($reference['prerequisite_task_ids'])->toBe([(int) $date->id]);
    expect($reference['last_activity_at'])->not->toBeNull();
    expect($response->json('workstream_goals.areas.3.workers'))->toBe([]);
});

it('exposes prerequisite task allocation progress and timestamp without exposing claim secrets', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $date = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->first();
    DB::table('nhl_pregame_workstream_tasks')->where('id', $date->id)->update(['state' => 'pending',
        'completed_units' => 8, 'total_units' => 20, 'updated_at' => now(), 'claim_token' => 'private-fixture-token']);
    $before = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->orderBy('id')->get()->toArray();

    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $tasks = collect($response->json('workstream_goals.repair_activity.tasks'));
    $reference = $tasks->firstWhere('kind', 'reference');
    $prerequisite = $tasks->firstWhere('task_id', $reference['prerequisite_task_ids'][0]);
    expect($prerequisite['task_id'])->toBe((int) $date->id)
        ->and($prerequisite['worker_limit'])->toBe(1)
        ->and($prerequisite['completed'])->toBe(8)->and($prerequisite['total'])->toBe(20)
        ->and($prerequisite['last_activity_at'])->toBe(now()->toIso8601String());
    expect(json_encode($response->json('workstream_goals.repair_activity')))->not->toContain('private-fixture-token');
    expect(DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->orderBy('id')->get()->toArray())->toEqual($before);
});

it('does not keep a completed date as an unfinished reference prerequisite', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->update(['state' => 'complete']);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $reference = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'reference');
    expect($reference['prerequisite_task_ids'])->toBe([]);
});

it('keeps absent repair activity timestamps unknown instead of inventing a current update', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'reference')->update(['updated_at' => null]);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $reference = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'reference');
    expect($reference['last_activity_at'])->toBeNull();
});

it('retains saved date calculation progress between workers without inventing a denominator', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->update([
        'league_cursor' => 3, 'league_entity_cursor' => PHP_INT_MAX]);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $date = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'date');
    expect($date['progress_label'])->toBe('3 comparison sets complete · finalizing values')
        ->and($date['total'])->toBeNull();
});

it('shows committed comparison group progress between date calculation workers', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->update([
        'league_cursor' => 3, 'league_entity_cursor' => PHP_INT_MAX]);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->update([
        'state' => 'pending', 'completed_units' => 416, 'total_units' => 1277]);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $date = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'date');
    expect($date['progress_label'])->toBe('3 comparison sets complete · 416 / 1277 comparison groups finalized')
        ->and($date['completed'])->toBe(416)->and($date['total'])->toBe(1277)->and($date['state'])->toBe('pending');
});

it('commits date group progress alongside its bounded worker page', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $task = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->first();
    $token = '11111111-1111-4111-8111-111111111111';
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update([
        'state' => 'claimed', 'claim_token' => $token, 'lease_expires_at' => now()->addMinutes(10)]);
    $this->mock(\App\Services\NhlPregameLeagueResults::class)->shouldReceive('buildNextAverages')->once()
        ->andReturnUsing(function ($owner, $day): bool {
            $day->workstreamGroupProgress = ['completed' => 416, 'total' => 1277];

            return false;
        });
    $this->service->execute((int) $task->id, $token);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['id' => $task->id,
        'state' => 'pending', 'completed_units' => 416, 'total_units' => 1277, 'claim_token' => null]);
});

it('calculates finalized group counts from the actual bounded league population', function (): void {
    $run = ($this->recovery)();
    $run->update(['options' => [...$run->options, 'source_preflight' => false]]);
    $day = \App\Models\NhlPregameContextRunDay::where('run_id', $run->id)->firstOrFail();
    $day->update(['league_cursor' => 1, 'league_entity_cursor' => PHP_INT_MAX]);
    $cutoff = DB::table('nhl_games')->where('nhl_game_id', 2022020001)->value('start_time_utc');
    foreach (['goals', 'points'] as $metric) {
        $average = DB::table('nhl_pregame_context_league_averages')->insertGetId(['run_id' => $run->id,
            'run_day_id' => $day->id, 'model_run_id' => $run->model_run_id, 'game_date' => $day->game_date->format('Y-m-d'),
            'source_cutoff_at' => $cutoff, 'entity_type' => 'player', 'metric_key' => $metric,
            'window_key' => 'l10', 'strength' => 'EV', 'league_average' => 0, 'rank_population' => 0]);
        DB::table('nhl_pregame_context_league_peers')->insert(['league_average_id' => $average, 'entity_id' => 101, 'value' => 2, 'league_rank' => 0]);
    }
    config(['nhl-pregame.league_rank_group_page_size' => 1]);
    $builder = $this->mock(NhlPregameContextBuilder::class);
    $builder->shouldReceive('contextGame')->andReturnUsing(fn ($owner, $game) => $game);
    $results = new NhlPregameLeagueResults($builder);
    expect($results->buildNextAverages($run, $day))->toBeFalse()
        ->and($day->workstreamGroupProgress)->toBe(['completed' => 1, 'total' => 2])
        ->and(array_key_exists('workstreamGroupProgress', $day->getAttributes()))->toBeFalse();
    $next = $day->fresh();
    expect($results->buildNextAverages($run, $next))->toBeTrue()
        ->and($next->workstreamGroupProgress)->toBe(['completed' => 2, 'total' => 2]);
    expect(DB::table('nhl_pregame_context_league_averages')->where('run_id', $run->id)->where('rank_population', 1)->count())->toBe(2);
});

it('clears a previous population denominator when a date worker returns to reading history', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $task = DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->first();
    $token = '11111111-1111-4111-8111-111111111111';
    DB::table('nhl_pregame_workstream_tasks')->where('id', $task->id)->update(['state' => 'claimed', 'claim_token' => $token,
        'lease_expires_at' => now()->addMinutes(10), 'completed_units' => 416, 'total_units' => 1277]);
    $this->mock(NhlPregameLeagueResults::class)->shouldReceive('buildNextAverages')->once()->andReturnFalse();
    $this->service->execute((int) $task->id, $token);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['id' => $task->id, 'state' => 'pending',
        'completed_units' => 0, 'total_units' => null]);
});

it('requires authentication to read repair task and prerequisite activity', function (): void {
    $this->getJson('/admin/nhl-sat-models/pregame/activity')->assertUnauthorized();
});

it('requires super admin permission to read repair task and prerequisite activity', function (): void {
    $this->actingAs(User::factory()->create())->getJson('/admin/nhl-sat-models/pregame/activity')->assertForbidden();
});

it('retains the canonical blocked date admission rule in reference diagnostics', function (): void {
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->update(['state' => 'blocked']);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $reference = collect($response->json('workstream_goals.repair_activity.tasks'))->firstWhere('kind', 'reference');
    expect($reference['prerequisite_task_ids'])->toBe([]);
});

it('prioritizes the pending date needed by repaired references over ordinary earlier dates', function (): void {
    ($this->game)(2022020002, '2022-10-09');
    $run = ($this->recovery)();
    $this->service->recheckVerifiedSources($run);
    $date = DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->whereDate('game_date', '2022-10-10')->first();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->where('nhl_game_id', 2022020002)
        ->update(['state' => 'pending', 'readiness' => '{}', 'last_error' => null]);
    DB::table('nhl_pregame_workstream_tasks')->where('run_id', $run->id)->where('kind', 'date')->update(['state' => 'pending']);
    DB::table('nhl_pregame_context_run_days')->where('run_id', $run->id)->update(['league_state' => 'pending']);
    $this->service->coordinate($this->model->id);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'kind' => 'date', 'run_day_id' => $date->id, 'state' => 'claimed']);
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id,
        'kind' => 'reference', 'nhl_game_id' => 2022020001, 'state' => 'pending']);
});


it('prioritizes requested Test comparisons over unrelated unfinished Train dates', function (): void {
    $run = ($this->priorityRun)(true);
    $this->service->coordinate($this->model->id);
    $claimed = DB::table('nhl_pregame_workstream_tasks as t')->join('nhl_pregame_context_run_days as d', 'd.id', '=', 't.run_day_id')
        ->where('t.run_id', $run->id)->where('t.kind', 'date')->where('t.state', 'claimed')->first('d.game_date');
    expect(substr((string) $claimed->game_date, 0, 10))->toBe('2025-10-10');
    $this->assertDatabaseHas('nhl_pregame_workstream_tasks', ['run_id' => $run->id, 'kind' => 'date',
        'state' => 'pending', 'completed_units' => 17, 'total_units' => 100]);
});

it('keeps ordinary chronological date admission without an explicit Test request', function (): void {
    $run = ($this->priorityRun)(false);
    $this->service->coordinate($this->model->id);
    $claimed = DB::table('nhl_pregame_workstream_tasks as t')->join('nhl_pregame_context_run_days as d', 'd.id', '=', 't.run_day_id')
        ->where('t.run_id', $run->id)->where('t.kind', 'date')->where('t.state', 'claimed')->first('d.game_date');
    expect(substr((string) $claimed->game_date, 0, 10))->toBe('2022-10-10');
});
