<?php

declare(strict_types=1);

use App\Jobs\PrepareNhlPregameContextRunJob;
use App\Jobs\RefreshNhlSatPregameHealthJob;
use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlPregameContextBuilder;
use App\Services\NhlPregameContextOrchestrator;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlSeasonGameEvaluation;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-26 16:00:00 UTC'));
    $this->withoutVite();
    $this->mock(\App\Services\NhlPregameWorkerActivity::class)->shouldReceive('snapshot', 'sourceSnapshot', 'fleet')->andReturn([
        'available' => true, 'workers' => [], 'truncated' => false, 'observed_at' => '2026-11-26T16:00:00+00:00',
    ]);
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array', 'nhl-pregame.health_cache_store' => 'array', 'nhl-pregame.workspace_model_name' => 'Sep2026', 'nhl-pregame.league_concurrency' => 4, 'nhl-pregame.context_concurrency' => 2]);
    Cache::flush();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->mock(NhlSeasonGameEvaluation::class)->shouldNotReceive('readiness');
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->pilot = NhlModelRun::create(['run_key' => 'workspace-pilot', 'name' => 'Sep2026', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete',
        'train_season_ids' => ['20222023', '20232024', '20242025'], 'target_season_id' => '20252026',
        'metrics' => ['training_total_sog' => 100, 'training_attempts' => 90, 'training_excluded_sog' => 10, 'training_excluded_sog_rate' => 0.1]]);
    $this->production = NhlModelRun::create(['run_key' => 'workspace-production', 'name' => 'sat_v2', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v2', 'status' => 'complete', 'train_season_ids' => ['20252026'],
        'run_config' => ['projection_season_id' => '20262027'], 'metrics' => $this->pilot->metrics]);
    $this->build = fn (array $extra = []) => NhlPregameContextRun::create(['model_run_id' => $this->pilot->id,
        'action' => 'backfill', 'status' => 'running', 'season_ids' => ['20252026'], 'total_games' => 2,
        'options' => ['pipeline_version' => NhlPregameContextOrchestrator::CHECKPOINT_PIPELINE], ...$extra]);
    // Existing evidence assertions prepare a worker snapshot before exercising the HTTP read.
    $this->publishHealth = function (): void {
        $workspace = app(NhlSatPregameWorkspace::class);
        $pilot = $workspace->pilot();
        if ($pilot === null) {
            return;
        }
        for ($page = 0; $page < 500; $page++) {
            if ($workspace->advanceHealthRefresh($pilot)) {
                return;
            }
        }
        throw new RuntimeException('Test health preparation exceeded its bounded fixture population.');
    };
    $this->read = function () {
        ($this->publishHealth)();
        return $this->actingAs($this->admin)->withHeaders(['X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'Admin/SatModels/Index', 'X-Inertia-Partial-Data' => 'pregame'])
            ->get('/admin/nhl-sat-models');
    };
    $this->game = function (): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => 2025020001, 'season_id' => '20252026', 'game_type' => 2,
            'game_date' => '2025-10-10', 'game_dow' => 'Fri', 'game_month' => 'Oct', 'game_state' => 'FINAL',
            'start_time_utc' => '2025-10-10 23:00:00', 'home_team_id' => 1, 'away_team_id' => 2]);
    };
    $this->repairGame = function (int $id = 2022020001, string $season = '20222023', string $date = '2022-10-10', bool $sources = true): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => $season, 'game_type' => 2,
            'game_date' => $date, 'game_dow' => 'Mon', 'game_month' => 'Oct', 'game_state' => 'FINAL',
            'start_time_utc' => $date.' 23:00:00', 'home_team_id' => 1, 'away_team_id' => 2]);
        if ($sources) {
            foreach ([1, 2] as $team) {
                $player = \App\Models\Player::withoutEvents(fn () => \App\Models\Player::firstOrCreate(['nhl_id' => 100 + $team],
                    ['first_name' => 'Player', 'last_name' => (string) $team, 'nhl_team_id' => $team, 'is_goalie' => false]));
                DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id,
                    'nhl_team_id' => $team, 'nhl_player_id' => 100 + $team, 'toi' => 900]);
                DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $id, 'player_id' => $player->id,
                    'nhl_player_id' => 100 + $team, 'team_id' => $team, 'strength' => 'EV', 'toi' => 900]);
            }
            $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $id, 'period' => 1,
                'seconds_in_game' => 120, 'type_desc_key' => 'shot-on-goal']);
            DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $play, 'nhl_game_id' => $id,
                'shooter_player_id' => 101, 'team_id' => 1, 'is_shot_attempt' => true, 'is_shot_on_goal' => true,
                'is_goal' => false, 'attempt_result' => 'shot', 'strength' => 'EV', 'strength_bucket' => 'ev', 'period_type' => 'REG']);
        }
    };
    $this->repair = function (): NhlPregameContextRun {
        $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair')->assertAccepted();

        return NhlPregameContextRun::findOrFail($response->json('progress.id'));
    };
    $this->healthGame = function (NhlPregameContextRun $run, int $id = 2022020001, string $date = '2022-10-10', array $readiness = []): void {
        ($this->repairGame)($id, '20222023', $date);
        foreach ([1 => 'home', 2 => 'away'] as $team => $venue) {
            $context = DB::table('nhl_team_game_pregame_contexts')->insertGetId([
                'run_id' => $run->id, 'model_run_id' => $this->pilot->id, 'nhl_game_id' => $id,
                'nhl_team_id' => $team, 'opponent_team_id' => 3 - $team, 'venue' => $venue, 'game_date' => $date,
                'source_cutoff_at' => $date.' 23:00:00', 'context_version' => NhlPregameContextBuilder::VERSION,
                'metrics' => '{}', 'schedule_metrics' => '{}', 'opponent_metrics' => '{}', 'ranks' => '{}',
            ]);
            DB::table('nhl_team_game_pregame_context_metrics')->insert(['team_context_id' => $context,
                'metric_key' => 'wins', 'window_key' => 'last_5', 'strength' => 'ALL', 'measure_key' => 'count', 'value' => 0]);
            $player = DB::table('nhl_player_game_pregame_contexts')->insertGetId([
                'run_id' => $run->id, 'model_run_id' => $this->pilot->id, 'team_context_id' => $context,
                'nhl_game_id' => $id, 'nhl_player_id' => 100 + $team, 'nhl_team_id' => $team, 'opponent_team_id' => 3 - $team,
                'venue' => $venue, 'game_date' => $date, 'source_cutoff_at' => $date.' 23:00:00',
                'context_version' => NhlPregameContextBuilder::VERSION, 'participant_source' => 'completed_game_summary', 'metrics' => '{}', 'ranks' => '{}',
            ]);
            DB::table('nhl_player_game_pregame_context_metrics')->insert(['player_context_id' => $player,
                'metric_key' => 'sat', 'window_key' => 'last_5', 'strength' => 'EV', 'measure_key' => 'per_game', 'value' => 0]);
        }
        DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $run->id, 'nhl_game_id' => $id,
            'game_date' => $date, 'sequence' => $id, 'state' => 'complete', 'comparisons_completed_at' => now(),
            'snapshot_completed_at' => now(), 'readiness' => json_encode($readiness)]);
    };

    $this->supplementGame = function (int $gameId = 2022020001, ?string $cutoff = null): NhlPregameContextRun {
        $run = NhlPregameContextRun::create(['model_run_id' => $this->production->id, 'action' => 'backfill', 'status' => 'completed',
            'season_ids' => ['20262027'], 'options' => ['workstream_pipeline' => true, 'source_audit_version' => 2]]);
        $parentIds = [];
        foreach (DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->where('nhl_game_id', $gameId)->get() as $row) {
            $copy = (array) $row;
            unset($copy['id']);
            $copy['model_run_id'] = $this->production->id;
            $copy['run_id'] = $run->id;
            if ($cutoff !== null) {
                $copy['source_cutoff_at'] = $cutoff;
            }
            $newId = DB::table('nhl_team_game_pregame_contexts')->insertGetId($copy);
            $parentIds[$row->id] = $newId;
            foreach (DB::table('nhl_team_game_pregame_context_metrics')->where('team_context_id', $row->id)->get() as $metric) {
                $values = (array) $metric;
                unset($values['id']);
                $values['team_context_id'] = $newId;
                DB::table('nhl_team_game_pregame_context_metrics')->insert($values);
            }
        }
        foreach (DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->where('nhl_game_id', $gameId)->get() as $row) {
            $copy = (array) $row;
            unset($copy['id']);
            $copy['model_run_id'] = $this->production->id;
            $copy['run_id'] = $run->id;
            $copy['team_context_id'] = $parentIds[$row->team_context_id];
            if ($cutoff !== null) {
                $copy['source_cutoff_at'] = $cutoff;
            }
            $newId = DB::table('nhl_player_game_pregame_contexts')->insertGetId($copy);
            foreach (DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $row->id)->get() as $metric) {
                $values = (array) $metric;
                unset($values['id']);
                $values['player_context_id'] = $newId;
                DB::table('nhl_player_game_pregame_context_metrics')->insert($values);
            }
        }
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $run->id, 'nhl_game_id' => $gameId, 'game_date' => $game->game_date,
            'sequence' => $gameId, 'state' => 'complete', 'comparisons_completed_at' => now(), 'snapshot_completed_at' => now(), 'readiness' => '{}']);

        return $run;
    };
    $this->sharedGame = function (int $gameId = 2022020001, string $date = '2022-10-10'): NhlPregameContextRun {
        $base = ($this->build)(['status' => 'completed', 'options' => ['workstream_pipeline' => true, 'source_audit_version' => 2]]);
        ($this->healthGame)($base, $gameId, $date);

        return $base;
    };


    $this->completeDataGame = function (?NhlPregameContextRun $run = null, int $gameId = 2022020001, string $date = '2022-10-10'): NhlPregameContextRun {
        if ($run === null) {
            $run = ($this->sharedGame)($gameId, $date);
        } else {
            ($this->healthGame)($run, $gameId, $date);
        }
        foreach ([1, 2] as $teamId) {
            $goalieId = 200 + $teamId;
            \App\Models\Player::withoutEvents(fn () => \App\Models\Player::firstOrCreate(['nhl_id' => $goalieId],
                ['first_name' => 'Goalie', 'last_name' => (string) $teamId, 'nhl_team_id' => $teamId, 'is_goalie' => true]));
            DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $gameId, 'nhl_team_id' => $teamId, 'nhl_player_id' => $goalieId, 'toi' => 3600]);
            $row = (array) DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', $gameId)->where('nhl_team_id', $teamId)->first();
            unset($row['id']);
            $row['nhl_player_id'] = $goalieId;
            DB::table('nhl_player_game_pregame_contexts')->insert($row);
        }
        foreach (['team', 'player'] as $entity) {
            $foreign = $entity.'_context_id';
            $contexts = DB::table('nhl_'.$entity.'_game_pregame_contexts')->where('nhl_game_id', $gameId)->get();
            DB::table('nhl_'.$entity.'_game_pregame_context_metrics')->whereIn($foreign, $contexts->pluck('id'))->delete();
            $shape = app(NhlPregameContextBuilder::class)->storedMetricShape($entity === 'player', $this->pilot->train_season_ids);
            foreach ($contexts as $context) {
                $metrics = [];
                foreach ($shape as $window => $strengths) {
                    foreach ($strengths as $strength => $values) {
                        foreach ($values as $key => $value) {
                            $metrics[] = [$foreign => $context->id, 'metric_key' => $key, 'window_key' => $window,
                                'strength' => $strength, 'measure_key' => 'value', 'value' => $value,
                                'sample_games' => $values['games'] ?? null, 'exposure_seconds' => $values['toi_seconds'] ?? null];
                        }
                    }
                }
                foreach (array_chunk($metrics, 100) as $chunk) {
                    DB::table('nhl_'.$entity.'_game_pregame_context_metrics')->insert($chunk);
                }
            }
        }

        return $run;
    };


    $this->sourceReadyGame = function (int $gameId = 2022020001): void {
        foreach (DB::table('nhl_game_summaries')->where('nhl_game_id', $gameId)->where('toi', '>', 0)->get() as $summary) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => $gameId, 'nhl_team_id' => $summary->nhl_team_id,
                'nhl_player_id' => $summary->nhl_player_id, 'toi_seconds' => $summary->toi]);
            DB::table('nhl_shifts')->insert(['nhl_game_id' => $gameId, 'nhl_player_id' => $summary->nhl_player_id,
                'shift_number' => 1, 'period' => 1, 'start_time' => '00:00', 'end_time' => '15:00',
                'shift_start_seconds' => 0, 'shift_end_seconds' => $summary->toi, 'team_abbrev' => 'T'.$summary->nhl_team_id,
                'team_name' => 'Team '.$summary->nhl_team_id, 'first_name' => 'Player', 'last_name' => (string) $summary->nhl_player_id]);
            if (! DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $gameId)->where('nhl_player_id', $summary->nhl_player_id)->exists()) {
                $player = \App\Models\Player::where('nhl_id', $summary->nhl_player_id)->firstOrFail();
                DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $gameId, 'player_id' => $player->id,
                    'nhl_player_id' => $summary->nhl_player_id, 'team_id' => $summary->nhl_team_id, 'strength' => 'EV', 'toi' => $summary->toi]);
            }
        }
        $one = app(\App\Services\NhlTierOneHealth::class);
        $two = app(\App\Services\NhlTierTwoFactHealth::class);
        $finding = ['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => now()->toIso8601String()];
        $season = (string) DB::table('nhl_games')->where('nhl_game_id', $gameId)->value('season_id');
        $one->cache()->forever($one->key($season, 2), ['rows' => [$gameId => ['sources' => array_fill_keys($one::SOURCES, $finding)]]]);
        $two->cache()->forever($two->key($season, 2), ['rows' => [$gameId => array_fill_keys($two::TYPES, $finding)]]);
    };

});

afterEach(function (): void {
    Http::assertNothingSent();
    DB::disableQueryLog();
    DB::flushQueryLog();
    $this->travelBack();
});

it('blocks guests from every workspace endpoint', function (string $method, string $url): void {
    $this->json($method, $url, ['league' => 3, 'context' => 2])->assertUnauthorized();
})->with([['GET', '/admin/nhl-sat-models'], ['PUT', '/admin/nhl-sat-models/pregame/workers'], ['GET', '/admin/nhl-sat-models/pregame/inspect'], ['POST', '/admin/nhl-sat-models/pregame/repair'], ['GET', '/admin/nhl-sat-models/pregame/health'], ['GET', '/admin/nhl-sat-models/pregame/activity'], ['POST', '/admin/nhl-sat-models/pregame/health/refresh']]);

it('blocks ordinary members from every workspace endpoint', function (string $method, string $url): void {
    $this->actingAs(User::factory()->create())->json($method, $url, ['league' => 3, 'context' => 2])->assertForbidden();
})->with([['GET', '/admin/nhl-sat-models'], ['PUT', '/admin/nhl-sat-models/pregame/workers'], ['GET', '/admin/nhl-sat-models/pregame/inspect'], ['POST', '/admin/nhl-sat-models/pregame/repair'], ['GET', '/admin/nhl-sat-models/pregame/health'], ['GET', '/admin/nhl-sat-models/pregame/activity'], ['POST', '/admin/nhl-sat-models/pregame/health/refresh']]);

it('serves the shared Vue shell and structured model actions to super admins', function (): void {
    $this->actingAs($this->admin)->get('/admin/nhl-sat-models')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/SatModels/Index')->has('models', 2)->has('shell')->missing('row_html'));
});

it('opens the model registry with accessible season links without checking season readiness', function (): void {
    $this->pilot->update(['status' => 'draft']);
    $this->actingAs($this->admin)->get('/admin/nhl-sat-models')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/SatModels/Index')->where('models', function ($models): bool {
            $actions = collect($models)->flatMap(fn ($model) => $model['actions'])
                ->where('label', 'Run Season Games');

            return $actions->count() === 2 && $actions->every(fn ($action): bool => $action['enabled'] === true
                && $action['link'] === true && $action['reason'] === null
                && str_ends_with($action['url'], '/season-games'));
        }));
    Bus::assertNothingDispatched();
});

it('refreshes model rows without inspecting historical season readiness', function (): void {
    $this->actingAs($this->admin)->withHeaders(['X-Inertia' => 'true',
        'X-Inertia-Partial-Component' => 'Admin/SatModels/Index', 'X-Inertia-Partial-Data' => 'models'])
        ->get('/admin/nhl-sat-models')->assertOk()->assertJsonCount(2, 'props.models')
        ->assertJsonMissingPath('props.pregame')->assertJsonMissingPath('props.pregameActivity');
    Bus::assertNothingDispatched();
});

it('keeps the selected pilot independent of the newest production model', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.source.id', $this->pilot->id);
});

it('does not select production if the pilot is missing', function (): void {
    $this->pilot->delete();
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.source', null)->assertJsonPath('props.pregame.health', 'unavailable');
});

it('refuses an ambiguous historical pilot instead of guessing', function (): void {
    $copy = $this->pilot->replicate();
    $copy->run_key = 'ambiguous-pilot';
    $copy->save();
    expect(app(NhlSatPregameWorkspace::class)->pilot())->toBeNull();
});

it('keeps the configured base source when its Train or Test role changes', function (): void {
    $this->pilot->update(['target_season_id' => null]);
    expect(app(NhlSatPregameWorkspace::class)->pilot()?->id)->toBe($this->pilot->id);
});

it('normalizes spacing and case in the explicitly configured pilot name', function (): void {
    $this->pilot->update(['name' => 'SEP 2026']);
    expect(app(NhlSatPregameWorkspace::class)->pilot()?->id)->toBe($this->pilot->id);
});

it('persists pilot limits through HTTP and exposes them through workspace reads', function (): void {
    $run = ($this->build)();
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => 5, 'context' => 3])->assertOk();
    expect(data_get($this->pilot->fresh()->run_config, 'pregame_workspace'))->toBe(['league' => 5, 'context' => 3]);
    expect(data_get($run->fresh()->options, 'workspace_concurrency'))->toBe(['league' => 5, 'context' => 3]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.limits.league', 5)->assertJsonPath('props.pregame.limits.context', 3);
    Bus::assertNothingDispatched();
});

it('preserves production model state when pilot allocation is changed', function (): void {
    $before = $this->production->getRawOriginal();
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => 3, 'context' => 2])->assertOk();
    expect($this->production->fresh()->getRawOriginal())->toBe($before);
});

it('rejects missing worker limits', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', [])->assertUnprocessable()->assertJsonValidationErrors(['league', 'context']);
});

it('rejects nonpositive and excessive worker limits', function (int $value): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => $value, 'context' => 2])->assertUnprocessable();
})->with([0, -1, 26]);

it('rejects fractional and nonnumeric worker limits', function (mixed $value): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => $value, 'context' => 2])->assertUnprocessable();
})->with([1.5, 'many']);

it('bounds combined claim concurrency', function (): void {
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => 20, 'context' => 10])->assertUnprocessable();
});

it('cannot allocate workers when the pilot is unavailable', function (): void {
    $this->pilot->delete();
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', ['league' => 3, 'context' => 2])->assertConflict();
});

it('retains nonpilot default limits even if its metadata resembles pilot settings', function (): void {
    $this->production->update(['run_config' => ['pregame_workspace' => ['league' => 20, 'context' => 5]]]);
    expect(NhlSatPregameWorkspace::limits($this->production))->toBe(['league' => 4, 'context' => 2]);
});

it('carries pilot limits into future explicit maintenance runs on projections', function (): void {
    $this->pilot->update(['run_config' => ['pregame_workspace' => ['league' => 5, 'context' => 3]]]);
    $run = app(NhlPregameContextOrchestrator::class)->queueModelBackfill($this->pilot);
    expect(data_get($run->options, 'workspace_concurrency'))->toBe(['league' => 5, 'context' => 3]);
    Bus::assertDispatched(PrepareNhlPregameContextRunJob::class, fn ($job): bool => $job->runId === $run->id && $job->queue === 'projections');
});

it('does not add pilot options to production context runs', function (): void {
    $run = app(NhlPregameContextOrchestrator::class)->queueModelBackfill($this->production);
    expect($run->options)->not->toHaveKey('workspace_concurrency');
});

it('returns structured pregame action progress for Vue without rendering fragments', function (): void {
    $this->actingAs($this->admin)->withHeader('X-DIQ-SAT-Workspace', '1')
        ->postJson(route('admin.nhl-sat-models.context.build', $this->pilot))->assertAccepted()
        ->assertJsonPath('progress.status', 'queued')->assertJsonMissingPath('progress_html');
});

it('reads committed progress through HTTP after admitting a maintenance action', function (): void {
    $response = $this->actingAs($this->admin)->withHeader('X-DIQ-SAT-Workspace', '1')
        ->postJson(route('admin.nhl-sat-models.context.build', $this->pilot))->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    $this->assertDatabaseHas('nhl_pregame_context_runs', ['id' => $run->id, 'model_run_id' => $this->pilot->id]);
    $run->update(['total_games' => 4]);
    foreach (['complete', 'blocked', 'failed', 'ready'] as $index => $state) {
        DB::table('nhl_pregame_context_run_games')->insert([
            'run_id' => $run->id, 'nhl_game_id' => 2025020001 + $index,
            'game_date' => '2025-10-10', 'sequence' => $index + 1, 'state' => $state,
        ]);
    }
    app(NhlPregameContextOrchestrator::class)->refreshRunCounts($run);
    $this->assertDatabaseHas('nhl_pregame_context_runs', ['id' => $run->id,
        'completed_games' => 1, 'blocked_games' => 1, 'failed_games' => 1]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.progress_pct', 75)
        ->assertJsonPath('props.pregame.run.processed', 3)->assertJsonPath('props.pregame.run.total', 4)
        ->assertJsonPath('props.pregame.run.completed', 1)->assertJsonPath('props.pregame.run.excluded', 1)
        ->assertJsonPath('props.pregame.run.failed', 1);
});

it('returns structured model creation acknowledgement for Vue', function (): void {
    $response = $this->actingAs($this->admin)->withHeader('X-DIQ-SAT-Workspace', '1')->postJson('/admin/nhl-sat-models', [
        'name' => 'Another experiment', 'model_version' => 'v1', 'train_season_ids' => ['20242025'],
    ])->assertCreated()->assertJsonMissingPath('row_html');
    $this->assertDatabaseHas('nhl_model_runs', ['id' => $response->json('model_id'), 'name' => 'Another experiment']);
    $this->get('/admin/nhl-sat-models')->assertInertia(fn (Assert $page) => $page->where('models.0.name', 'Another experiment'));
});

it('never queues work while reading workspace health', function (): void {
    ($this->read)()->assertOk();
    Bus::assertNothingDispatched();
});

it('does not label saved team coverage as full player readiness', function (): void {
    ($this->game)();
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.coverage.3.games', 1)
        ->assertJsonPath('props.pregame.coverage.3.covered', 0)->assertJsonPath('props.pregame.health', 'attention');
});

it('reports no claims while idle even when history exists', function (): void {
    ($this->build)(['status' => 'completed', 'completed_games' => 2]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workers', []);
});

it('reports expired claims without exposing claim tokens', function (): void {
    $run = ($this->build)();
    DB::table('nhl_pregame_context_run_days')->insert(['run_id' => $run->id, 'game_date' => '2025-10-10',
        'league_state' => 'processing', 'league_claim_expires_at' => now()->subMinute(), 'league_claim_token' => '00000000-0000-4000-8000-000000000001']);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workers.0.state', 'expired')
        ->assertJsonMissingPath('props.pregame.workers.0.claim_token');
});

it('validates inspector inputs without starting maintenance', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=no&entity=roster')->assertUnprocessable();
    Bus::assertNothingDispatched();
});

it('returns empty inspector evidence instead of borrowing production snapshots', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020001&entity=team')
        ->assertOk()->assertJsonPath('contexts', [])->assertJsonPath('metrics', [])->assertJsonPath('source_model_id', $this->pilot->id);
});

it('returns only bounded current-version pilot metric rows', function (): void {
    ($this->game)();
    $context = DB::table('nhl_team_game_pregame_contexts')->insertGetId(['model_run_id' => $this->pilot->id,
        'nhl_game_id' => 2025020001, 'nhl_team_id' => 1, 'opponent_team_id' => 2, 'game_date' => '2025-10-10',
        'source_cutoff_at' => '2025-10-10 23:00:00', 'venue' => 'home', 'context_version' => NhlPregameContextBuilder::VERSION, 'metrics' => '{}']);
    DB::table('nhl_team_game_pregame_context_metrics')->insert(['team_context_id' => $context,
        'metric_key' => 'sat', 'window_key' => 'last_10', 'strength' => 'EV', 'measure_key' => 'per_60', 'value' => 59.2]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2025020001&entity=team')
        ->assertOk()->assertJsonCount(1, 'contexts')->assertJsonCount(1, 'metrics')->assertJsonPath('metrics.0.metric_key', 'sat');
});

it('keeps a finished league stage completed when context maintenance has failed', function (): void {
    $run = ($this->build)(['status' => 'failed', 'last_error' => 'Context source missing.']);
    DB::table('nhl_pregame_context_run_days')->insert(['run_id' => $run->id, 'game_date' => '2025-10-10',
        'league_state' => 'complete', 'context_state' => 'failed']);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.workstreams.3.state', 'completed')
        ->assertJsonPath('props.pregame.workstreams.0.state', 'failed');
});

it('ignores a supplied production identity on pilot allocation requests', function (): void {
    $before = $this->production->getRawOriginal();
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/workers', [
        'model_id' => $this->production->id, 'league' => 6, 'context' => 2,
    ])->assertOk();
    expect($this->production->fresh()->getRawOriginal())->toBe($before)
        ->and(data_get($this->pilot->fresh()->run_config, 'pregame_workspace.league'))->toBe(6);
});


it('reports real registry summary counts without manufacturing performance metrics', function (): void {
    $this->actingAs($this->admin)->get('/admin/nhl-sat-models')->assertInertia(fn (Assert $page) => $page
        ->where('headerSummary.total', 2)->where('headerSummary.research', 1)->where('headerSummary.production', 1)
        ->where('headerSummary.best_test_correlation', null)->where('headerSummary.average_lift', null));
});

it('uses actual completed Test dates for the coverage strip', function (): void {
    ($this->game)();
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.dates.0.date', '2025-10-10')
        ->assertJsonPath('props.pregame.dates.0.games', 1)->assertJsonPath('props.pregame.dates.0.covered', 0);
});


it('measures handled work separately from successful context updates', function (): void {
    ($this->build)(['total_games' => 10, 'completed_games' => 3, 'blocked_games' => 1, 'failed_games' => 1]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.processed', 5)
        ->assertJsonPath('props.pregame.run.progress_pct', 50)->assertJsonPath('props.pregame.run.completed', 3)
        ->assertJsonPath('props.pregame.run.excluded', 1)->assertJsonPath('props.pregame.run.failed', 1);
});

it('keeps selection progress unknown until the denominator exists', function (): void {
    ($this->build)(['status' => 'queued', 'total_games' => 0]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.progress_pct', null);
});

it('shows a completed empty selection as processed without claiming updated games', function (): void {
    ($this->build)(['status' => 'completed', 'total_games' => 0]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.progress_pct', 100)
        ->assertJsonPath('props.pregame.run.completed', 0);
});

it('does not turn failed processed work into a successful run', function (): void {
    ($this->build)(['status' => 'failed', 'total_games' => 2, 'completed_games' => 1, 'failed_games' => 1]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.progress_pct', 100)
        ->assertJsonPath('props.pregame.run.status', 'failed')->assertJsonPath('props.pregame.health', 'incomplete');
});

it('exposes actual queue observations independently of durable claimed dates', function (): void {
    $this->mock(\App\Services\NhlPregameWorkerActivity::class)->shouldReceive('snapshot')->andReturn([
        'available' => true, 'workers' => [['pid' => 123, 'task' => 'Preparing game selection', 'state' => 'running']],
        'truncated' => false, 'observed_at' => '2026-11-26T16:00:00+00:00',
    ]);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.worker_activity.workers.0.pid', 123)
        ->assertJsonPath('props.pregame.workers', []);
});

it('publishes run timestamps and phase counts alongside the progress bar inputs', function (): void {
    $run = ($this->build)();
    DB::table('nhl_pregame_context_run_days')->insert(['run_id' => $run->id, 'game_date' => '2025-10-10',
        'league_state' => 'complete', 'context_state' => 'pending']);
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.run.stages.league', 1)
        ->assertJsonPath('props.pregame.run.stages.context', 0)->assertJsonPath('props.pregame.run.stages.total', 1)
        ->assertJsonPath('props.pregame.run.created_at', '2026-11-26T16:00:00+00:00');
});

it('admits missing Train and Test repair through HTTP and reads its scoped run', function (): void {
    $run = ($this->repair)();
    expect($run->season_ids)->toBe(['20222023', '20232024', '20242025', '20252026'])
        ->and($run->options['only_missing'])->toBeTrue()->and($run->options['source_preflight'])->toBeTrue();
    $this->assertDatabaseHas('nhl_pregame_context_runs', ['id' => $run->id, 'model_run_id' => $this->pilot->id,
        'created_by' => $this->admin->id, 'status' => 'queued']);
    ($this->read)()->assertJsonPath('props.pregame.run.id', $run->id)
        ->assertJsonPath('props.pregame.repair_url', url('/admin/nhl-sat-models/pregame/repair'));
    Bus::assertDispatched(PrepareNhlPregameContextRunJob::class, fn ($job) => $job->runId === $run->id);
});

it('repairs the historical pilot even when a caller supplies a production model identity', function (): void {
    $before = $this->production->getRawOriginal();
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'model_id' => $this->production->id, 'season_ids' => ['20262027'],
    ])->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($run->model_run_id)->toBe($this->pilot->id)->and($run->season_ids)->not->toContain('20262027')
        ->and($this->production->fresh()->getRawOriginal())->toBe($before);
});

it('refuses repair when the historical pilot is missing', function (): void {
    $this->pilot->delete();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair')->assertStatus(409);
    Bus::assertNothingDispatched();
});

it('refuses repair when the historical pilot is ambiguous', function (): void {
    $other = $this->pilot->replicate();
    $other->run_key = 'ambiguous-repair';
    $other->save();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair')->assertStatus(409);
    Bus::assertNothingDispatched();
});

it('preserves existing active-run admission when repair is requested', function (): void {
    ($this->build)();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair')->assertUnprocessable();
    expect(NhlPregameContextRun::count())->toBe(1);
    Bus::assertNothingDispatched();
});

it('selects missing Train games while keeping ordinary updates Test-only', function (): void {
    ($this->repairGame)();
    ($this->repairGame)(2025020001, '20252026', '2025-10-10');
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect(DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->orderBy('nhl_game_id')
        ->pluck('nhl_game_id')->all())->toBe([2022020001, 2025020001]);
    $run->update(['status' => 'stopped']);
    $update = app(NhlPregameContextOrchestrator::class)->queueModelUpdate($this->pilot);
    expect($update->season_ids)->toBe(['20252026'])->and($update->options)->not->toHaveKey('source_preflight');
});

it('leaves ready source games pending for the existing league and context pipeline', function (): void {
    ($this->repairGame)();
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id,
        'nhl_game_id' => 2022020001, 'state' => 'pending', 'last_error' => null]);
    $this->assertDatabaseHas('nhl_pregame_context_run_days', ['run_id' => $run->id,
        'league_state' => 'pending', 'context_state' => 'pending']);
});

it('records precise missing source reasons and reads them through HTTP', function (): void {
    ($this->repairGame)(sources: false);
    $run = ($this->repair)();
    $run->update(['options' => array_merge($run->options, ['repair_sources' => false])]);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id,
        'nhl_game_id' => 2022020001, 'state' => 'blocked',
        'last_error' => 'Missing home player summaries (team 1); Missing away player summaries (team 2)']);
    ($this->read)()->assertJsonPath('props.pregame.blocked_games.0.nhl_game_id', 2022020001)
        ->assertJsonPath('props.pregame.blocked_games.0.last_error', 'Missing home player summaries (team 1); Missing away player summaries (team 2)')
        ->assertJsonPath('props.pregame.run.excluded', 1)->assertJsonPath('props.pregame.run.source_blocked_days', 1);
});

it('identifies missing summaries for only the affected team', function (): void {
    ($this->repairGame)();
    DB::table('nhl_game_summaries')->where('nhl_team_id', 2)->delete();
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id,
        'last_error' => 'Missing away player summaries (team 2)', 'state' => 'blocked']);
});

it('skips expensive work for entirely blocked dates while preserving run accounting', function (): void {
    ($this->repairGame)(sources: false);
    $run = ($this->repair)();
    $run->update(['options' => array_merge($run->options, ['repair_sources' => false])]);
    $orchestrator = app(NhlPregameContextOrchestrator::class);
    $orchestrator->prepare($run);
    $orchestrator->load($run->id);
    expect($run->fresh()->status)->toBe('completed')->and($run->fresh()->blocked_games)->toBe(1);
    Bus::assertNotDispatched(\App\Jobs\CalculateNhlPregameLeagueBatchJob::class);
    Bus::assertNotDispatched(\App\Jobs\BuildNhlPregameContextDayBatchJob::class);
    expect(DB::table('nhl_team_game_pregame_contexts')->count())->toBe(0);
});

it('keeps a mixed date pending when at least one selected game has ready sources', function (): void {
    ($this->repairGame)(sources: false);
    ($this->repairGame)(2022020002);
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_days', ['run_id' => $run->id,
        'game_count' => 2, 'blocked_games' => 1, 'league_state' => 'pending', 'context_state' => 'pending']);
    expect(data_get($run->fresh()->options, 'source_blocked_days'))->toBe(0);
});

it('reconsiders blocked games on a later repair after sources arrive', function (): void {
    ($this->repairGame)(sources: false);
    $old = ($this->repair)();
    $old->update(['options' => array_merge($old->options, ['repair_sources' => false])]);
    $orchestrator = app(NhlPregameContextOrchestrator::class);
    $orchestrator->prepare($old);
    $orchestrator->load($old->id);
    foreach ([1, 2] as $team) {
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2022020001,
            'nhl_team_id' => $team, 'nhl_player_id' => 100 + $team, 'toi' => 900]);
    }
    $new = ($this->repair)();
    $orchestrator->prepare($new);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $new->id,
        'nhl_game_id' => 2022020001, 'state' => 'pending', 'last_error' => null]);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $old->id, 'state' => 'blocked']);
});

it('does not select or rewrite a game with complete team player and metric context', function (): void {
    ($this->repairGame)();
    $owner = ($this->build)(['status' => 'completed']);
    foreach ([1 => 'home', 2 => 'away'] as $team => $venue) {
        $context = DB::table('nhl_team_game_pregame_contexts')->insertGetId([
            'run_id' => $owner->id, 'model_run_id' => $this->pilot->id, 'nhl_game_id' => 2022020001,
            'nhl_team_id' => $team, 'opponent_team_id' => 3 - $team, 'venue' => $venue,
            'game_date' => '2022-10-10', 'source_cutoff_at' => '2022-10-10 23:00:00',
            'context_version' => NhlPregameContextBuilder::VERSION, 'metrics' => '{}',
            'schedule_metrics' => '{}', 'opponent_metrics' => '{}',
        ]);
        DB::table('nhl_team_game_pregame_context_metrics')->insert(['team_context_id' => $context,
            'metric_key' => 'games', 'window_key' => 'l5', 'strength' => 'ALL', 'measure_key' => 'value', 'value' => 5]);
        $player = DB::table('nhl_player_game_pregame_contexts')->insertGetId([
            'run_id' => $owner->id, 'model_run_id' => $this->pilot->id, 'team_context_id' => $context,
            'nhl_game_id' => 2022020001, 'nhl_player_id' => 100 + $team, 'nhl_team_id' => $team,
            'opponent_team_id' => 3 - $team, 'venue' => $venue, 'game_date' => '2022-10-10',
            'source_cutoff_at' => '2022-10-10 23:00:00', 'participant_source' => 'boxscore',
            'context_version' => NhlPregameContextBuilder::VERSION, 'metrics' => '{"individual_strength_version":1}',
        ]);
        DB::table('nhl_player_game_pregame_context_metrics')->insert(['player_context_id' => $player,
            'metric_key' => 'games', 'window_key' => 'l5', 'strength' => 'ALL', 'measure_key' => 'value', 'value' => 5]);
        DB::table('nhl_player_game_pregame_context_metrics')->insert(['player_context_id' => $player,
            'metric_key' => 'individual_missing_games', 'window_key' => 'train', 'strength' => 'EV', 'measure_key' => 'value', 'value' => 1]);
    }
    $before = DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->get()->toJson();
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->fresh()->total_games)->toBe(0)
        ->and(DB::table('nhl_team_game_pregame_contexts')->orderBy('id')->get()->toJson())->toBe($before);
});

it('does not calculate league populations for preflight-blocked cutoffs on mixed dates', function (): void {
    ($this->repairGame)(sources: false);
    ($this->repairGame)(2022020002);
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $builder = Mockery::mock(NhlPregameContextBuilder::class);
    $builder->shouldReceive('contextGame')->once()->withArgs(fn ($owner, $game): bool => $game->nhl_game_id === 2022020002)
        ->andReturnUsing(fn ($owner, $game): object => $game);
    $builder->shouldReceive('leagueResultRows')->twice()
        ->withArgs(fn ($owner, $game, $type, $stopped): bool => $game->nhl_game_id === 2022020002)
        ->andReturnUsing(function (): \Generator {
            yield from [];
        });
    $day = \App\Models\NhlPregameContextRunDay::where('run_id', $run->id)->firstOrFail();
    (new \App\Services\NhlPregameLeagueResults($builder))->buildAverages($run->fresh(), $day);
    expect(DB::table('nhl_pregame_context_league_averages')->count())->toBe(0);
});

it('reports missing schedule fields before starting historical repair calculations', function (): void {
    ($this->repairGame)();
    DB::table('nhl_games')->where('nhl_game_id', 2022020001)->update(['start_time_utc' => null]);
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id,
        'state' => 'blocked', 'last_error' => 'Missing scheduled start time']);
});

it('bounds source blocker rows and explicitly labels truncation', function (): void {
    $run = ($this->build)(['status' => 'completed', 'blocked_games' => 105]);
    $rows = [];
    for ($index = 0; $index < 105; $index++) {
        $rows[] = ['run_id' => $run->id, 'nhl_game_id' => 2022020001 + $index,
            'game_date' => '2022-10-10', 'sequence' => $index + 1, 'state' => 'blocked', 'last_error' => 'Missing source'];
    }
    DB::table('nhl_pregame_context_run_games')->insert($rows);
    ($this->read)()->assertJsonCount(100, 'props.pregame.blocked_games')
        ->assertJsonPath('props.pregame.blocked_games_truncated', true);
});

it('refreshes cached coverage immediately after a maintenance run completes', function (): void {
    ($this->repairGame)();
    ($this->read)()->assertJsonPath('props.pregame.coverage.0.covered', 0);
    $run = ($this->build)();
    foreach ([1 => 'home', 2 => 'away'] as $team => $venue) {
        DB::table('nhl_team_game_pregame_contexts')->insert([
            'run_id' => $run->id, 'model_run_id' => $this->pilot->id, 'nhl_game_id' => 2022020001,
            'nhl_team_id' => $team, 'opponent_team_id' => 3 - $team, 'venue' => $venue,
            'game_date' => '2022-10-10', 'source_cutoff_at' => '2022-10-10 23:00:00',
            'context_version' => NhlPregameContextBuilder::VERSION, 'metrics' => '{}',
            'schedule_metrics' => '{}', 'opponent_metrics' => '{}',
        ]);
    }
    $run->update(['status' => 'completed']);
    ($this->read)()->assertJsonPath('props.pregame.coverage.0.covered', 1);
});

it('identifies missing Train context by role season and count after a repair action', function (): void {
    ($this->repairGame)();
    $run = ($this->repair)();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id,
        'nhl_game_id' => 2022020001, 'state' => 'pending']);
    ($this->read)()->assertJsonPath('props.pregame.coverage.0.scope', 'Season')
        ->assertJsonPath('props.pregame.coverage.0.season_label', '2022–23')
        ->assertJsonPath('props.pregame.coverage.0.missing', 1)
        ->assertJsonPath('props.pregame.issues.0.title', 'Season · 2022–23 — 1 game missing pregame context');
});

it('identifies Test gaps separately from complete empty Train observations', function (): void {
    ($this->game)();
    ($this->read)()->assertJsonPath('props.pregame.coverage.3.scope', 'Season')
        ->assertJsonPath('props.pregame.coverage.3.season_label', '2025–26')
        ->assertJsonPath('props.pregame.coverage.3.missing', 1)
        ->assertJsonPath('props.pregame.issues.0.title', 'Season · 2025–26 — 1 game missing pregame context');
});

it('serves published scoped observations without recalculating their counts', function (): void {
    $workspace = app(NhlSatPregameWorkspace::class);
    $workspace->healthCache()->forever($workspace->healthKey($this->pilot), [
        'source' => ['id' => $this->pilot->id], 'health' => 'attention',
        'coverage' => [['season' => '20222023', 'games' => 1312, 'covered' => 1215, 'scope' => 'Season', 'missing' => 97],
            ['season' => '20252026', 'games' => 1312, 'covered' => 1312, 'scope' => 'Season', 'missing' => 0]],
        'issues' => [['title' => 'Season · 2022–23 — 97 games missing pregame context']],
    ]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertJsonPath('coverage.0.scope', 'Season')->assertJsonPath('coverage.0.missing', 97)
        ->assertJsonPath('coverage.1.scope', 'Season')->assertJsonPath('coverage.1.covered', 1312);
    Bus::assertNothingDispatched();
});

it('labels overlapping Train and Test membership without duplicating coverage rows', function (): void {
    $this->pilot->update(['train_season_ids' => ['20252026']]);
    ($this->game)();
    ($this->read)()->assertJsonCount(2, 'props.pregame.coverage')
        ->assertJsonPath('props.pregame.coverage.0.scope', 'Season')
        ->assertJsonPath('props.pregame.coverage.0.missing', 1);
});


it('reads data health after a requested build independently of its running counters', function (): void {
    $response = $this->actingAs($this->admin)->withHeader('X-DIQ-SAT-Workspace', '1')
        ->postJson(route('admin.nhl-sat-models.context.build', $this->pilot))->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    $run->update(['options' => [...$run->options, 'workstream_pipeline' => true, 'source_audit_version' => 2],
        'total_games' => 5248, 'completed_games' => 420]);
    ($this->healthGame)($run);
    $this->assertDatabaseHas('nhl_pregame_context_run_games', ['run_id' => $run->id, 'state' => 'complete']);
    ($this->read)()->assertJsonPath('props.pregame.data_health.fully_complete_pct', 100)
        ->assertJsonPath('props.pregame.data_health.eligible_games', 1)
        ->assertJsonPath('props.pregame.data_health.complete_through', '2022-10-10');
});

it('does not certify team snapshots alone as fully complete', function (): void {
    $run = ($this->build)(['status' => 'completed']);
    ($this->healthGame)($run);
    DB::table('nhl_player_game_pregame_contexts')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.complete_games', 0)
        ->assertJsonPath('props.pregame.data_health.incomplete_days', 1);
});

it('keeps older completed checkpoints unverified rather than guessing metric quality', function (): void {
    $run = ($this->build)(['status' => 'completed']);
    ($this->healthGame)($run);
    ($this->read)()->assertJsonPath('props.pregame.data_health.fully_complete_pct', null)
        ->assertJsonPath('props.pregame.data_health.unverified_games', 1)
        ->assertJsonPath('props.pregame.data_health.unverified_days', 1);
});

it('counts incomplete dates once when several games share a date', function (): void {
    ($this->repairGame)();
    ($this->repairGame)(2022020002);
    ($this->read)()->assertJsonPath('props.pregame.data_health.incomplete_games', 2)
        ->assertJsonPath('props.pregame.data_health.incomplete_days', 1);
});

it('stops complete through at an older gap even when a later date has saved context', function (): void {
    $run = ($this->build)(['status' => 'completed', 'options' => ['workstream_pipeline' => true, 'source_audit_version' => 2]]);
    ($this->healthGame)($run);
    ($this->repairGame)(2022020002, '20222023', '2022-10-11');
    ($this->healthGame)($run, 2022020003, '2022-10-12');
    ($this->read)()->assertJsonPath('props.pregame.data_health.complete_through', '2022-10-10')
        ->assertJsonPath('props.pregame.data_health.latest_context_date', '2022-10-12')
        ->assertJsonPath('props.pregame.data_health.fully_complete_pct', 66.7);
});

it('preserves incomplete recent window evidence from the snapshot owner after a later empty update', function (): void {
    $run = ($this->build)(['status' => 'completed', 'options' => ['workstream_pipeline' => true, 'source_audit_version' => 2]]);
    ($this->healthGame)($run, readiness: ['incomplete_player_ids' => [101]]);
    ($this->build)(['status' => 'completed', 'total_games' => 0]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.incomplete_games', 1)
        ->assertJsonPath('props.pregame.data_health.complete_games', 0);
});

it('does not substitute a cutoff for a recorded results through date', function (): void {
    $run = ($this->build)(['status' => 'completed']);
    ($this->healthGame)($run);
    ($this->read)()->assertJsonPath('props.pregame.data_health.latest_context_date', '2022-10-10')
        ->assertJsonPath('props.pregame.data_health.latest_results_included', null);
});

it('does not treat a completed zero selection update as complete stored data', function (): void {
    ($this->repairGame)();
    ($this->build)(['status' => 'completed', 'total_games' => 0]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.fully_complete_pct', 0)
        ->assertJsonPath('props.pregame.data_health.incomplete_days', 1);
});

it('requires saved normalized metrics as well as completion checkpoints', function (): void {
    $run = ($this->build)(['status' => 'completed', 'options' => ['workstream_pipeline' => true, 'source_audit_version' => 2]]);
    ($this->healthGame)($run);
    DB::table('nhl_team_game_pregame_context_metrics')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.incomplete_games', 1);
});

it('leaves an empty eligible population percentage unavailable', function (): void {
    ($this->read)()->assertJsonPath('props.pregame.data_health.eligible_games', 0)
        ->assertJsonPath('props.pregame.data_health.fully_complete_pct', null)
        ->assertJsonPath('props.pregame.data_health.complete_through', null);
    Bus::assertNothingDispatched();
});

it('returns a cold health state immediately without dispatching an audit from GET', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('source.id', $this->pilot->id)->assertJsonPath('health_snapshot.available', false)
        ->assertJsonPath('health_snapshot.status', 'pending');
    Bus::assertNothingDispatched();
});

it('does not query historical metric tables while reading published health', function (): void {
    ($this->publishHealth)();
    DB::enableQueryLog();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
    DB::disableQueryLog();
    expect($queries)->not->toContain('pregame_context_metrics')->not->toContain('nhl_game_summaries');
    Bus::assertNothingDispatched();
});

it('keeps a published health summary after the old sixty second cache interval', function (): void {
    ($this->publishHealth)();
    $this->travel(2)->minutes();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('health_snapshot.available', true);
});

it('publishes the original health evidence through the worker before HTTP reads', function (): void {
    ($this->game)();
    ($this->publishHealth)();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('data_health.eligible_games', 1)->assertJsonPath('data_health.incomplete_games', 1);
});

it('retains the saved snapshot when the refresh job fails', function (): void {
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $before = $workspace->healthCache()->get($workspace->healthKey($this->pilot));
    (new RefreshNhlSatPregameHealthJob($this->pilot->id))->failed(new RuntimeException('Audit delivery failed'));
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot)))->toBe($before);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertJsonPath('health_snapshot.available', true)->assertJsonPath('health_snapshot.status', 'failed');
});

it('accepts an explicit super admin health refresh without building context', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/health/refresh')->assertAccepted();
    Bus::assertDispatched(RefreshNhlSatPregameHealthJob::class, fn ($job): bool => $job->modelRunId === $this->pilot->id && $job->queue === 'projections');
    Bus::assertNotDispatched(PrepareNhlPregameContextRunJob::class);
});

it('coalesces duplicate explicit health refresh requests', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/health/refresh')->assertAccepted();
    $this->postJson('/admin/nhl-sat-models/pregame/health/refresh')->assertAccepted();
    Bus::assertDispatchedTimes(RefreshNhlSatPregameHealthJob::class, 1);
});

it('refuses to refresh health for a missing pilot', function (): void {
    $this->pilot->delete();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/health/refresh')->assertStatus(409);
    Bus::assertNothingDispatched();
});

it('refuses to refresh health when the pilot selector is ambiguous', function (): void {
    $copy = $this->pilot->replicate(); $copy->run_key = 'second-health-pilot'; $copy->save();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/health/refresh')->assertStatus(409);
    Bus::assertNothingDispatched();
});

it('keeps the live activity read independent of a missing summary', function (): void {
    $run = ($this->build)();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk()
        ->assertJsonPath('source_id', $this->pilot->id)->assertJsonPath('run.id', $run->id)
        ->assertJsonPath('worker_activity.available', true);
    Bus::assertNothingDispatched();
});

it('keeps activity source imports bounded without reading normalized statistics or hydrating full repair history', function (): void {
    ($this->build)(['options' => ['repair_sources' => true, 'source_repairs_complete' => false]]);
    DB::enableQueryLog();
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode(' ');
    DB::disableQueryLog();
    expect($queries)->not->toContain('pregame_context_metrics');
    $imports = collect(DB::getQueryLog())->pluck('query')->filter(fn ($query): bool => str_contains($query, 'nhl_game_import_runs'));
    expect($imports)->toHaveCount(1);
    expect($imports->first())->toContain('limit 200', 'limit 20')->not->toContain('select *');
});

it('keeps audit cache identities isolated from a changed Train season definition', function (): void {
    ($this->publishHealth)();
    $this->pilot->update(['train_season_ids' => ['20232024']]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertJsonPath('health_snapshot.available', false);
});

it('never queues a health audit for the production model', function (): void {
    expect(app(NhlSatPregameWorkspace::class)->queueHealthRefresh($this->production, true))->toBeFalse();
    Bus::assertNothingDispatched();
});

it('does not recalculate a fresh snapshot from the scheduler admission check', function (): void {
    ($this->publishHealth)();
    expect(app(NhlSatPregameWorkspace::class)->queueHealthRefresh())->toBeFalse();
    Bus::assertNothingDispatched();
});

it('queues an audit after the summary freshness interval without evicting it', function (): void {
    ($this->publishHealth)();
    $this->travel(2)->minutes();
    $workspace = app(NhlSatPregameWorkspace::class);
    expect($workspace->queueHealthRefresh())->toBeTrue();
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot)))->not->toBeNull();
    Bus::assertDispatched(RefreshNhlSatPregameHealthJob::class);
});

it('queues a follow-up health audit after pilot maintenance settles', function (): void {
    app(NhlSatPregameWorkspace::class)->afterMaintenance($this->pilot->id);
    Bus::assertDispatched(RefreshNhlSatPregameHealthJob::class);
    expect($this->production->fresh()->status)->toBe('complete');
});

it('audits only one uncached game per delivery and publishes no partial percentage', function (): void {
    for ($game = 1; $game <= 101; $game++) {
        ($this->repairGame)(2022021000 + $game, '20222023', '2022-10-10', false);
    }
    $workspace = app(NhlSatPregameWorkspace::class);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot)))->toBeNull();
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot).':checkpoint')['offset'])->toBe(1);
    ($this->publishHealth)();
    expect(data_get($workspace->healthCache()->get($workspace->healthKey($this->pilot)), 'data_health.eligible_games'))->toBe(101);
});

it('preserves checked games when a new game enters the historical population', function (): void {
    for ($game = 1; $game <= 101; $game++) {
        ($this->repairGame)(2022022000 + $game, '20222023', '2022-10-10', false);
    }
    $workspace = app(NhlSatPregameWorkspace::class);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    ($this->repairGame)(2022022200, '20222023', '2022-10-10', false);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot).':checkpoint')['offset'])->toBe(2);
});

it('releases the worker delivery when another audit page remains', function (): void {
    $workspace = Mockery::mock(NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('advanceHealthRefresh')->once()->withArgs(fn ($model): bool => $model->id === $this->pilot->id)->andReturn(false);
    $queue = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queue->shouldReceive('release')->once()->with(1);
    $job = new RefreshNhlSatPregameHealthJob($this->pilot->id);
    $job->setJob($queue); $job->handle($workspace);
});

it('does not release an entirely published audit delivery', function (): void {
    $workspace = Mockery::mock(NhlSatPregameWorkspace::class);
    $workspace->shouldReceive('advanceHealthRefresh')->once()->andReturn(true);
    $queue = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queue->shouldNotReceive('release');
    $job = new RefreshNhlSatPregameHealthJob($this->pilot->id);
    $job->setJob($queue); $job->handle($workspace);
});

it('counts matching source snapshots once while retaining base precedence', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    ($this->read)()->assertJsonPath('props.pregame.snapshots.teams', 2)
        ->assertJsonPath('props.pregame.snapshots.players', 2)
        ->assertJsonPath('props.pregame.data_health.complete_games', 1)
        ->assertJsonPath('props.pregame.inventory.sources.0.role', 'base')
        ->assertJsonPath('props.pregame.inventory.sources.1.team_snapshots', 0);
    $facts = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player');
    expect($facts['contexts'])->toHaveCount(4);
    expect($facts['metrics'])->toHaveCount(2);
    expect($facts['metrics']->pluck('source_model_id')->unique()->all())->toBe([$this->pilot->id]);
});

it('includes supplemental prediction season facts in shared coverage and freshness', function (): void {
    ($this->sharedGame)(2026020001, '2026-10-10');
    DB::table('nhl_games')->where('nhl_game_id', 2026020001)->update(['season_id' => '20262027']);
    ($this->supplementGame)(2026020001);
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    $response = ($this->read)()->assertJsonPath('props.pregame.data_health.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.latest_context_date', '2026-10-10');
    expect(collect($response->json('props.pregame.coverage'))->firstWhere('season', '20262027'))
        ->toMatchArray(['games' => 1, 'covered' => 1, 'scope' => 'Season', 'maintenance_model_id' => $this->production->id]);
});

it('uses donor context for a missing same cutoff player without reparenting it', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    $donor = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->production->id)->where('nhl_player_id', 101)->first();
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->where('nhl_player_id', 101)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.complete_games', 1);
    $metric = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player')['metrics']->firstWhere('nhl_player_id', 101);
    expect((int) $metric->player_context_id)->toBe($donor->id);
    expect(DB::table('nhl_player_game_pregame_contexts')->find($donor->id))->toEqual($donor);
});

it('never patches a player gap with a different cutoff', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)(cutoff: '2022-10-10 22:00:00');
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->where('nhl_player_id', 101)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.complete_games', 0)
        ->assertJsonPath('props.pregame.data_health.reasons.player_context.games', 1);
});

it('selects metric values by null availability and base priority', function (?int $baseValue, int $expected, bool $fromBase): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    $baseIds = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->pluck('id');
    DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $baseIds)->update(['value' => $baseValue]);
    DB::table('nhl_player_game_pregame_context_metrics')->whereNotIn('player_context_id', $baseIds)->update(['value' => 9]);
    $facts = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player')['metrics'];
    expect($facts)->toHaveCount(2);
    foreach ($facts as $metric) {
        expect((float) $metric->value)->toBe((float) $expected);
        expect((int) $metric->source_model_id)->toBe($fromBase ? $this->pilot->id : $this->production->id);
    }
})->with([[4, 4, true], [0, 0, true], [null, 9, false]]);

it('adds missing metric keys from the donor without replacing base metrics', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    $donor = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->production->id)->first();
    DB::table('nhl_player_game_pregame_context_metrics')->insert(['player_context_id' => $donor->id,
        'metric_key' => 'goals', 'window_key' => 'last_10', 'strength' => 'EV', 'measure_key' => 'per_game', 'value' => 0.5]);
    $metrics = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player')['metrics'];
    expect($metrics)->toHaveCount(3);
    expect((int) $metrics->firstWhere('metric_key', 'goals')->source_model_id)->toBe($this->production->id);
});

it('retains different historical season definitions and deduplicates equal definitions', function (bool $same): void {
    if ($same) {
        $this->production->update(['train_season_ids' => $this->pilot->train_season_ids]);
    }
    ($this->sharedGame)();
    ($this->supplementGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->update(['window_key' => 'train']);
    $metrics = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player')['metrics'];
    expect($metrics)->toHaveCount($same ? 2 : 4);
    expect($metrics->pluck('window_definition_key')->unique())->toHaveCount($same ? 1 : 2);
    expect($metrics->every(fn ($row): bool => is_array($row->window_season_ids)))->toBeTrue();
})->with([true, false]);

it('preserves both snapshots when cutoffs differ in the inspector', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)(cutoff: '2022-10-10 22:00:00');
    $metrics = app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'team')['metrics'];
    expect($metrics)->toHaveCount(4);
    expect($metrics->pluck('source_cutoff_at')->unique())->toHaveCount(2);
});

it('does not certify field level metric supplementation as fully verified', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    $ids = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->pluck('id');
    DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $ids)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.unverified_games', 1)
        ->assertJsonPath('props.pregame.data_health.complete_games', 0);
});

it('reports unavailable or ambiguous supplemental sources without selecting another model', function (bool $ambiguous): void {
    ($this->sharedGame)();
    if ($ambiguous) {
        $copy = $this->production->replicate();
        $copy->run_key = 'second-supplement';
        $copy->save();
    } else {
        $this->production->delete();
    }
    ($this->read)()->assertJsonPath('props.pregame.inventory.sources.1.available', false)
        ->assertJsonPath('props.pregame.data_health.complete_games', 1);
})->with([true, false]);

it('keeps donor owner checkpoint failures visible in shared health', function (): void {
    ($this->sharedGame)();
    $donor = ($this->supplementGame)();
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->where('nhl_player_id', 101)->delete();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $donor->id)->update(['comparisons_completed_at' => null]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.unverified_games', 1)
        ->assertJsonPath('props.pregame.data_health.reasons.verification.samples.0.game_id', 2022020001);
});

it('does not modify any source snapshots metrics or models during shared reads', function (): void {
    ($this->sharedGame)();
    ($this->supplementGame)();
    $tables = ['nhl_model_runs', 'nhl_team_game_pregame_contexts', 'nhl_player_game_pregame_contexts',
        'nhl_team_game_pregame_context_metrics', 'nhl_player_game_pregame_context_metrics'];
    $before = collect($tables)->mapWithKeys(fn ($table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()]);
    ($this->read)();
    app(NhlSatPregameWorkspace::class)->inspect(2022020001, 'player');
    foreach ($tables as $table) {
        expect(DB::table($table)->orderBy('id')->get()->toJson())->toBe($before[$table]);
    }
});

it('invalidates the combined health identity when supplemental historical definitions change', function (): void {
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $this->production->update(['train_season_ids' => ['20242025']]);
    expect($workspace->healthKey($this->pilot))->not->toBe($key);
});

it('queues only the primary shared audit after supplemental maintenance', function (): void {
    app(NhlSatPregameWorkspace::class)->afterMaintenance($this->production->id);
    Bus::assertDispatched(RefreshNhlSatPregameHealthJob::class, fn ($job): bool => $job->modelRunId === $this->pilot->id);
    Bus::assertNotDispatched(PrepareNhlPregameContextRunJob::class);
});

it('includes stored completed facts beyond source configured seasons', function (): void {
    ($this->sharedGame)(2021020001, '2021-10-10');
    DB::table('nhl_games')->where('nhl_game_id', 2021020001)->update(['season_id' => '20212022']);
    ($this->read)()->assertJsonPath('props.pregame.data_health.eligible_games', 1);
});

it('counts upcoming snapshots without adding them to completed game completeness', function (): void {
    ($this->sharedGame)();
    DB::table('nhl_games')->update(['game_state' => 'FUT']);
    ($this->read)()->assertJsonPath('props.pregame.snapshots.teams', 2)
        ->assertJsonPath('props.pregame.data_health.eligible_games', 0)
        ->assertJsonPath('props.pregame.data_health.latest_context_date', '2022-10-10');
});

it('measures saved data after a requested build without requiring legacy audit flags', function (): void {
    $response = $this->actingAs($this->admin)->withHeader('X-DIQ-SAT-Workspace', '1')
        ->postJson(route('admin.nhl-sat-models.context.build', $this->pilot))->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    ($this->completeDataGame)($run);
    $this->assertDatabaseHas('nhl_player_game_pregame_context_metrics', ['metric_key' => 'sat', 'window_key' => 'l5', 'strength' => 'EV', 'value' => 0]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100)
        ->assertJsonPath('props.pregame.data_health.completeness.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.confirmed_complete_pct', 0)
        ->assertJsonPath('props.pregame.health', 'recorded');
});

it('partitions games into complete partial and missing without dropping any denominator', function (): void {
    ($this->completeDataGame)();
    ($this->sharedGame)(2022020002, '2022-10-11');
    ($this->repairGame)(2022020003, '20222023', '2022-10-11', false);
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.missing_games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 33.3)
        ->assertJsonPath('props.pregame.data_health.completeness.incomplete_days', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.partial_days', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.missing_days', 1);
});

it('requires every canonical metric key even when another unknown key preserves the row count', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'ipp')->where('window_key', 'l5')
        ->where('strength', 'EV')->update(['metric_key' => 'unknown_field']);
    $response = ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.partial_games', 1);
    expect($response->json('props.pregame.data_health.completeness.reasons.metric_rows.samples.0.details.0.missing_metrics'))->toContain('ipp');
});

it('publishes prepared hygiene metric families with windows and strengths', function (): void {
    ($this->completeDataGame)();
    $response = ($this->read)()->assertOk()->assertJsonPath('props.pregame.data_health.hygiene.version', \App\Services\NhlPregameHygiene::VERSION)
        ->assertJsonPath('props.pregame.data_health.hygiene.assessment_complete', true)
        ->assertJsonCount(6, 'props.pregame.data_health.hygiene.areas');
    $players = collect($response->json('props.pregame.data_health.hygiene.areas'))->firstWhere('key', 'players');
    $cells = collect($players['families'])->flatMap(fn ($family) => $family['cells']);
    expect($cells->contains(fn ($cell): bool => $cell['window'] === 'l20' && $cell['strength'] === 'PP'))->toBeTrue();
});

it('exposes dependency confirmation after an explicit hygiene action and background assessment', function (): void {
    ($this->completeDataGame)();
    $limits = array_fill_keys(array_keys(\App\Services\NhlPregameWorkstreams::AREAS), 0);
    $this->actingAs($this->admin)->putJson('/admin/nhl-sat-models/pregame/goals', ['areas' => $limits, 'hygiene' => true])->assertOk();
    expect(data_get($this->pilot->fresh()->run_config, 'pregame_hygiene.enabled'))->toBeTrue();
    ($this->publishHealth)();
    expect(DB::table('nhl_pregame_dependency_manifests')->where('model_run_id', $this->pilot->id)->count())->toBeGreaterThan(0);
    $response = $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('data_health.hygiene.version', \App\Services\NhlPregameHygiene::VERSION);
    $players = collect($response->json('data_health.hygiene.areas'))->firstWhere('key', 'players');
    expect($players['pass'])->toBe(0)->and($players['calculation_checked'])->toBeGreaterThan(0);
});

it('retains published health when a source changes during the audit page', function (): void {
    ($this->completeDataGame)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $workspace->healthCache()->forever($key, ['counts_checked_at' => '2026-11-25T12:00:00Z', 'preserved' => true]);
    $this->partialMock(\App\Services\NhlPregameDependencies::class)->shouldReceive('generation')->twice()->andReturn(1, 2);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse()
        ->and($workspace->healthCache()->get($key)['preserved'])->toBeTrue();
});

it('detects incorrect stored pregame rate arithmetic without rewriting the value', function (): void {
    ($this->completeDataGame)();
    foreach (['games' => 1, 'toi_seconds' => 3600, 'sat' => 10, 'sat_per_60' => 99] as $key => $value) {
        DB::table('nhl_player_game_pregame_context_metrics')->where('window_key', 'l5')->where('strength', 'EV')
            ->where('metric_key', $key)->update(['value' => $value]);
    }
    $response = ($this->read)()->assertOk();
    $area = collect($response->json('props.pregame.data_health.hygiene.areas'))->firstWhere('key', 'players');
    $family = collect($area['families'])->firstWhere('key', 'attempts');
    expect(collect($family['cells'])->first(fn ($cell): bool => $cell['window'] === 'l5' && $cell['strength'] === 'EV')['fail'])->toBeGreaterThan(0);
    expect(DB::table('nhl_player_game_pregame_context_metrics')->where('window_key', 'l5')->where('strength', 'EV')
        ->where('metric_key', 'sat_per_60')->value('value'))->toEqual(99);
});

it('serves a newer partial hygiene assessment without replacing the saved headline', function (): void {
    ($this->completeDataGame)(); ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $workspace->healthCache()->put($workspace->healthKey($this->pilot).':hygiene', ['version' => 1,
        'checked_at' => '2026-11-26T16:00:01+00:00', 'assessment_complete' => false,
        'assessed_games' => 10, 'eligible_games' => 100, 'complete_pct' => null, 'repairs' => []]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('data_health.hygiene.assessed_games', 10)->assertJsonPath('data_health.hygiene.complete_pct', null)
        ->assertJsonPath('data_health.completeness.complete_pct', 100);
});

it('reuses prepared source evidence rather than raw integrity audits in hygiene mode', function (): void {
    ($this->completeDataGame)();
    $this->pilot->update(['run_config' => ['pregame_hygiene' => ['enabled' => true, 'version' => 1]]]);
    $this->mock(\App\Services\NhlPregameSourceRepairs::class)->makePartial()->shouldNotReceive('auditGames');
    ($this->read)()->assertOk()->assertJsonPath('props.pregame.data_health.hygiene.assessment_complete', true);
});

it('requires every window and strength rather than one metric row per snapshot', function (string $window, string $strength): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('window_key', $window)->where('strength', $strength)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.reasons.metric_rows.games', 1);
})->with([['l10', 'PP'], ['l20', 'PK'], ['train', 'EV'], ['opponent_l5', 'ALL']]);

it('accepts zero prior games and undefined zero exposure rates', function (): void {
    ($this->completeDataGame)();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100)
        ->assertJsonPath('props.pregame.data_health.completeness.reasons', []);
});

it('does not demand twenty appearances from a player with two usable recent appearances', function (): void {
    ($this->completeDataGame)();
    $rows = DB::table('nhl_player_game_pregame_context_metrics')->where('window_key', 'l20')->where('strength', 'PP');
    (clone $rows)->where('metric_key', 'games')->update(['value' => 2]);
    (clone $rows)->whereIn('metric_key', ['sat', 'sog', 'goals'])->update(['value' => 0]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100);
});

it('identifies recorded missing history separately from legitimate empty history', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'individual_missing_games')
        ->where('window_key', 'l5')->where('strength', 'EV')->update(['value' => 1]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.reasons.history_sources.samples.0.details.0.missing_history_games', 1);
});

it('counts missing rate values when a positive exposure makes the rate calculable', function (): void {
    ($this->completeDataGame)();
    $rows = DB::table('nhl_player_game_pregame_context_metrics')->where('window_key', 'l5')->where('strength', 'EV');
    (clone $rows)->where('metric_key', 'games')->update(['value' => 1]);
    (clone $rows)->where('metric_key', 'toi_seconds')->update(['value' => 600]);
    (clone $rows)->whereIn('metric_key', ['sat', 'sog', 'goals'])->update(['value' => 0]);
    $response = ($this->read)()->assertJsonPath('props.pregame.data_health.layers.calculated.partial_games', 1);
    expect($response->json('props.pregame.data_health.layers.calculated.reasons.metric_values.samples.0.details.0.unavailable_metrics'))->toContain('sat_per_60');
});

it('requires participating goalies rather than accepting skater only summaries', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_game_summaries')->whereIn('nhl_player_id', [201, 202])->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.reasons.participant_evidence.games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.unknown_games', 1);
});

it('stops the data complete boundary at the first partial game independently of audit flags', function (): void {
    ($this->completeDataGame)();
    ($this->sharedGame)(2022020002, '2022-10-11');
    ($this->completeDataGame)(gameId: 2022020003, date: '2022-10-12');
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_through', '2022-10-10')
        ->assertJsonPath('props.pregame.data_health.latest_context_date', '2022-10-12');
});

it('reports an empty completeness population as unavailable instead of zero', function (): void {
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', null)
        ->assertJsonPath('props.pregame.data_health.completeness.eligible_games', 0);
});

it('uses matching supplemental metric keys without rewriting either source', function (): void {
    ($this->completeDataGame)();
    ($this->supplementGame)();
    $ids = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->pluck('id');
    DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $ids)->where('metric_key', 'ipp')->where('window_key', 'l5')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100);
    expect(DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $ids)->where('metric_key', 'ipp')->where('window_key', 'l5')->count())->toBe(0);
});

it('cannot patch required historical metrics with a differently defined supplemental Train', function (): void {
    ($this->completeDataGame)();
    ($this->supplementGame)();
    $ids = DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->pluck('id');
    DB::table('nhl_player_game_pregame_context_metrics')->whereIn('player_context_id', $ids)->where('metric_key', 'ipp')->where('window_key', 'train')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.partial_games', 1);
});

it('queues only the displayed incomplete game after explicit scoped repair and keeps other games untouched', function (): void {
    ($this->sharedGame)();
    ($this->completeDataGame)(gameId: 2022020002, date: '2022-10-11');
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'health_checked_at' => $payload['counts_checked_at'],
    ])->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($run->options['game_ids'])->toBe([2022020001]);
    expect($run->options['only_missing'])->toBeFalse();
    $this->assertDatabaseHas('nhl_pregame_context_runs', ['id' => $run->id, 'model_run_id' => $this->pilot->id]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertJsonPath('data_health.completeness.partial_games', 1)
        ->assertJsonPath('data_health.completeness.complete_games', 1);
    Bus::assertDispatched(PrepareNhlPregameContextRunJob::class, fn ($job): bool => $job->runId === $run->id);
});

it('rejects unknown stale or mixed completeness repair scope', function (array $overrides, int $status): void {
    ($this->sharedGame)();
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', array_merge([
        'data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'health_checked_at' => $payload['counts_checked_at'],
    ], $overrides))->assertStatus($status);
    Bus::assertNotDispatched(PrepareNhlPregameContextRunJob::class);
})->with([[['data_game_id' => 999], 422], [['data_source_id' => 999], 422], [['health_checked_at' => 'old'], 409], [['area' => 'players'], 422]]);

it('keeps a confirmed supplemental game rebuild in that sources prediction season and Train definition', function (): void {
    ($this->completeDataGame)(gameId: 2026020001, date: '2026-10-10');
    DB::table('nhl_games')->where('nhl_game_id', 2026020001)->update(['season_id' => '20262027']);
    ($this->supplementGame)(2026020001);
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'ipp')->delete();
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'data_game_id' => 2026020001, 'data_source_id' => $this->production->id, 'health_checked_at' => $payload['counts_checked_at'],
    ])->assertAccepted();
    $run = NhlPregameContextRun::findOrFail($response->json('progress.id'));
    expect($run->model_run_id)->toBe($this->production->id);
    expect($run->season_ids)->toBe(['20262027']);
    expect($run->options['train_season_ids'])->toBe(['20252026']);
    expect(DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->count())->toBe(0);
});

it('preserves active source admission and never cancels a run to perform a completeness repair', function (): void {
    ($this->sharedGame)();
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $active = ($this->build)(['status' => 'running', 'season_ids' => ['20222023']]);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'health_checked_at' => $payload['counts_checked_at'],
    ])->assertUnprocessable();
    expect($active->fresh()->status)->toBe('running');
    Bus::assertNotDispatched(PrepareNhlPregameContextRunJob::class);
});

it('flags missing travel and rest values when stored prior game history exists', function (): void {
    ($this->completeDataGame)();
    $rows = DB::table('nhl_team_game_pregame_context_metrics')->where('window_key', 'l20');
    (clone $rows)->whereIn('metric_key', ['wins', 'win_pct', 'goals_for', 'goals_against', 'goals_for_per_game', 'goals_against_per_game',
        'sat_for', 'sat_against', 'sat_for_per_game', 'sat_against_per_game', 'sog_for', 'sog_against'])->update(['value' => 0]);
    (clone $rows)->where('metric_key', 'games')->update(['value' => 1]);
    $response = ($this->read)()->assertJsonPath('props.pregame.data_health.layers.calculated.partial_games', 1);
    expect($response->json('props.pregame.data_health.layers.calculated.reasons.metric_values.samples.0.details.0.unavailable_metrics'))->toContain('travel_km_since_last_game');
});

it('does not mark a finished game incomplete for extra unused anticipated player rows', function (): void {
    ($this->completeDataGame)();
    $row = (array) DB::table('nhl_player_game_pregame_contexts')->first();
    unset($row['id']);
    \App\Models\Player::withoutEvents(fn () => \App\Models\Player::create(['nhl_id' => 999, 'first_name' => 'Unused', 'last_name' => 'Player', 'is_goalie' => false]));
    $row['nhl_player_id'] = 999;
    $row['participant_source'] = 'anticipated_lineup';
    DB::table('nhl_player_game_pregame_contexts')->insert($row);
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100)
        ->assertJsonPath('props.pregame.health', 'recorded');
});

it('counts each missing or partial date once across multiple affected games', function (): void {
    ($this->repairGame)(2022020001, '20222023', '2022-10-10', false);
    ($this->repairGame)(2022020002, '20222023', '2022-10-10', false);
    ($this->sharedGame)(2022020003, '2022-10-11');
    ($this->sharedGame)(2022020004, '2022-10-11');
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.missing_games', 2)
        ->assertJsonPath('props.pregame.data_health.completeness.partial_games', 2)
        ->assertJsonPath('props.pregame.data_health.completeness.missing_days', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.partial_days', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.incomplete_days', 2);
});

it('publishes zero missing and partial days for a complete data population', function (): void {
    ($this->completeDataGame)();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.missing_days', 0)
        ->assertJsonPath('props.pregame.data_health.completeness.partial_days', 0);
});

it('publishes the absolute latest paired context date across game states', function (string $state): void {
    ($this->sharedGame)(2026020001, '2026-12-02');
    DB::table('nhl_games')->where('nhl_game_id', 2026020001)->update(['game_state' => $state, 'season_id' => '20262027']);
    ($this->read)()->assertJsonPath('props.pregame.data_health.latest_context_date', '2026-12-02');
})->with(['FUT', 'PRE', 'LIVE', 'CRIT', 'FINAL', 'OFF']);

it('keeps newer one team context from replacing the latest paired date', function (): void {
    ($this->sharedGame)(2026020001, '2026-12-02');
    ($this->sharedGame)(2026020002, '2026-12-03');
    DB::table('nhl_games')->update(['game_state' => 'FUT', 'season_id' => '20262027']);
    $context = DB::table('nhl_team_game_pregame_contexts')->where('nhl_game_id', 2026020002)->where('nhl_team_id', 2)->value('id');
    DB::table('nhl_player_game_pregame_contexts')->where('team_context_id', $context)->delete();
    DB::table('nhl_team_game_pregame_contexts')->where('id', $context)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.latest_context_date', '2026-12-02')
        ->assertJsonPath('props.pregame.data_health.completeness.eligible_games', 0);
});

it('does not pair newer team contexts with different statistical cutoffs', function (): void {
    ($this->sharedGame)(2026020001, '2026-12-02');
    ($this->sharedGame)(2026020002, '2026-12-03');
    DB::table('nhl_games')->update(['game_state' => 'PRE']);
    DB::table('nhl_team_game_pregame_contexts')->where('nhl_game_id', 2026020002)->where('nhl_team_id', 2)
        ->update(['source_cutoff_at' => '2026-12-03 22:00:00']);
    ($this->read)()->assertJsonPath('props.pregame.data_health.latest_context_date', '2026-12-02');
});

it('includes supplemental upcoming context outside the base source seasons in the latest date', function (): void {
    ($this->sharedGame)(2026020001, '2026-12-02');
    DB::table('nhl_games')->update(['game_state' => 'FUT', 'season_id' => '20262027']);
    ($this->supplementGame)(2026020001);
    DB::table('nhl_player_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    DB::table('nhl_team_game_pregame_contexts')->where('model_run_id', $this->pilot->id)->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.latest_context_date', '2026-12-02')
        ->assertJsonPath('props.pregame.data_health.completeness.eligible_games', 0);
});

it('publishes four independent health layers while keeping stored coverage independent of source imports', function (): void {
    ($this->completeDataGame)();
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.stored.complete_pct', 100)
        ->assertJsonPath('props.pregame.data_health.layers.sources.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.calculated.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100);
});

it('reuses prepared source checks without creating runs or fetching provider data', function (): void {
    ($this->completeDataGame)();
    ($this->sourceReadyGame)();
    $before = \App\Models\NhlGameImportRun::count();
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.sources.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.sources.reasons', []);
    expect(\App\Models\NhlGameImportRun::count())->toBe($before);
    Bus::assertNothingDispatched();
});

it('keeps source and storage counts distinct when imported facts exist but pregame rows do not', function (): void {
    ($this->completeDataGame)();
    ($this->sourceReadyGame)();
    DB::table('nhl_player_game_pregame_contexts')->delete();
    DB::table('nhl_team_game_pregame_contexts')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.sources.complete_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.stored.missing_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.unknown_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.calculated.missing_games', 1);
});

it('classifies entirely absent imports as missing source data instead of missing pregame storage', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_shot_attempts_facts')->delete();
    DB::table('play_by_plays')->delete();
    DB::table('nhl_player_game_strength_summaries')->delete();
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.sources.missing_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.stored.complete_games', 1);
});

it('reports historical input gaps separately while retaining stored rows', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'individual_missing_games')->where('window_key', 'l5')->update(['value' => 1]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.inputs.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.calculated.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.stored.complete_games', 1);
});

it('treats absent input-window evidence as unknown rather than proving unavailable raw history', function (): void {
    ($this->sharedGame)();
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.inputs.unknown_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.missing_games', 0)
        ->assertJsonPath('props.pregame.data_health.layers.inputs.reasons.input_evidence.games', 1);
});

it('separates missing league comparison evidence from incomplete stored metric rows', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'sat')->where('window_key', 'l5')
        ->where('strength', 'ALL')->update(['value' => 4, 'sample_games' => 1]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.calculated.unknown_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.calculated.reasons.comparison_evidence.games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.stored.complete_games', 1);
});

it('flags incomplete recorded league comparisons as calculated-value gaps', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'sat')->where('window_key', 'l5')
        ->where('strength', 'ALL')->update(['value' => 4, 'sample_games' => 1, 'league_average' => 2, 'rank_population' => 5]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.calculated.partial_games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.calculated.reasons.comparisons.games', 1)
        ->assertJsonPath('props.pregame.data_health.layers.stored.complete_games', 1);
});

it('accepts zero-denominator comparison percentage nulls when the recorded reference is otherwise complete', function (): void {
    ($this->completeDataGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'sat')->where('window_key', 'l5')
        ->where('strength', 'ALL')->update(['value' => 0, 'sample_games' => 1, 'league_average' => 0, 'rank_population' => 5,
            'league_rank' => 1, 'signed_difference' => 0, 'absolute_difference' => 0]);
    ($this->read)()->assertJsonPath('props.pregame.data_health.layers.calculated.complete_games', 1);
});

it('rejects an unbounded source integrity scan before reading source records', function (): void {
    $games = collect(range(1, 251))->map(fn ($id): object => (object) ['nhl_game_id' => $id]);
    expect(fn () => app(\App\Services\NhlPregameSourceRepairs::class)->auditGames($games))->toThrow(InvalidArgumentException::class);
});

it('preserves whole-season source repair audits through bounded source pages', function (): void {
    for ($index = 1; $index <= 251; $index++) {
        ($this->repairGame)(2022020000 + $index, '20222023', '2022-10-10', false);
    }
    $run = ($this->build)(['season_ids' => ['20222023'], 'options' => [
        'workstream_pipeline' => true, 'repair_sources' => true, 'source_audit_version' => 2,
    ]]);
    $auditor = $this->partialMock(\App\Services\NhlPregameSourceRepairs::class);
    $auditor->shouldReceive('auditGames')->once()->withArgs(fn ($games): bool => $games->count() === 250)
        ->andReturn([2022020001 => [['code' => 'shot_facts']]]);
    $auditor->shouldReceive('auditGames')->once()->withArgs(fn ($games): bool => $games->count() === 1)
        ->andReturn([2022020251 => [['code' => 'missing_shifts']]]);
    expect(array_keys($auditor->audit($run)))->toBe([2022020001, 2022020251]);
    Bus::assertNothingDispatched();
});

it('queues a confirmed source-layer repair through single-game Full discovery while preserving active pregame work', function (): void {
    ($this->sharedGame)();
    ($this->publishHealth)();
    $active = ($this->build)(['status' => 'running']);
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $response = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'data_layer' => 'sources', 'health_checked_at' => $payload['counts_checked_at'],
    ])->assertAccepted();
    $import = \App\Models\NhlGameImportRun::findOrFail($response->json('source_import_id'));
    expect($import->payload['auto_process'])->toBeTrue();
    expect($import->payload['pregame_repair_game_id'])->toBe(2022020001);
    expect($active->fresh()->status)->toBe('running');
    Bus::assertDispatched(\App\Jobs\NhlDiscoveryJob::class);
    Bus::assertNotDispatched(PrepareNhlPregameContextRunJob::class);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity')
        ->assertJsonPath('source_imports.0.id', $import->id)->assertJsonPath('source_imports.0.status', 'queued');
});

it('reuses an active source repair instead of dispatching a duplicate discovery', function (): void {
    ($this->sharedGame)();
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $request = ['data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'data_layer' => 'sources', 'health_checked_at' => $payload['counts_checked_at']];
    $first = $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', $request)->assertAccepted();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', $request)->assertAccepted()
        ->assertJsonPath('source_import_id', $first->json('source_import_id'));
    Bus::assertDispatchedTimes(\App\Jobs\NhlDiscoveryJob::class, 1);
});

it('rejects unknown or incomplete layer repair requests', function (array $request): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', $request)->assertUnprocessable();
    Bus::assertNothingDispatched();
})->with([[['data_layer' => 'unknown']], [['data_layer' => 'sources']], [['data_game_id' => 2022020001, 'data_layer' => 'sources']]]);

it('does not allow a storage-only finding to authorize an unrelated source-layer repair', function (): void {
    ($this->completeDataGame)();
    ($this->sourceReadyGame)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('metric_key', 'ipp')->delete();
    ($this->publishHealth)();
    $payload = app(NhlSatPregameWorkspace::class)->payload();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/repair', [
        'data_game_id' => 2022020001, 'data_source_id' => $this->pilot->id, 'data_layer' => 'sources', 'health_checked_at' => $payload['counts_checked_at'],
    ])->assertUnprocessable();
    Bus::assertNotDispatched(\App\Jobs\NhlDiscoveryJob::class);
});

it('publishes exact game identities for Tier 1 without changing the stored completeness headline', function (): void {
    ($this->completeDataGame)();
    ($this->read)()->assertJsonPath('props.pregame.data_health.completeness.complete_pct', 100)
        ->assertJsonPath('props.pregame.tier_one.total', 1)->assertJsonPath('props.pregame.tier_one.unassessed', 1);
    $workspace = app(NhlSatPregameWorkspace::class);
    expect($workspace->healthCache()->get($workspace->healthKey($this->pilot))['tier_one_inventory']['20222023'])->toBe([2022020001]);
});

it('retains older published Pregame evidence while resolving the Tier 1 scope through metadata', function (): void {
    ($this->completeDataGame)();
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $saved = $workspace->healthCache()->get($key);
    unset($saved['tier_one_inventory']);
    $workspace->healthCache()->forever($key, $saved);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('health_snapshot.available', true)->assertJsonPath('data_health.completeness.complete_pct', 100)
        ->assertJsonPath('tier_one.total', 1);
    expect($workspace->healthCache()->get($key)['counts_checked_at'])->toBe($saved['counts_checked_at']);
    Bus::assertNothingDispatched();
});


it('reuses unchanged per-game observations during a later health refresh', function (): void {
    ($this->completeDataGame)();
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $observation = $workspace->healthCache()->get($key.':observation-v1:2022020001');
    expect($observation)->toHaveKeys(['token', 'contribution']);
    $this->partialMock(\App\Services\NhlPregameDependencies::class)->shouldNotReceive('generation');
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeTrue();
    expect($workspace->healthCache()->get($key.':observation-v1:2022020001'))->toBe($observation);
});

it('rechecks a repaired game without losing an unrelated completed observation', function (): void {
    $run = ($this->completeDataGame)();
    ($this->completeDataGame)($run, 2022020002, '2022-10-11');
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $untouched = $workspace->healthCache()->get($key.':observation-v1:2022020002');
    $original = $workspace->healthCache()->get($key.':observation-v1:2022020001');
    $context = DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', 2022020001)->value('id');
    DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $context)->where('metric_key', 'ipp')->delete();
    $workspace->invalidateHealthGames([2022020001]);
    ($this->publishHealth)();
    expect($workspace->healthCache()->get($key.':observation-v1:2022020002'))->toBe($untouched);
    expect($workspace->healthCache()->get($key.':observation-v1:2022020001')['token'])->not->toBe($original['token']);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertOk()->assertJsonPath('data_health.completeness.partial_games', 1)
        ->assertJsonPath('data_health.completeness.complete_games', 1);
});

it('keeps a completed scan prefix when an unrelated source becomes dirty', function (): void {
    foreach ([2022020001, 2022020002, 2022020003] as $id) {
        ($this->repairGame)($id, '20222023', '2022-10-10', false);
    }
    $workspace = app(NhlSatPregameWorkspace::class);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    $workspace->invalidateHealthGames([2022020003]);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    $checkpoint = $workspace->healthCache()->get($workspace->healthKey($this->pilot).':checkpoint');
    expect($checkpoint['offset'])->toBe(1)->and(array_keys($checkpoint['observed']))->toContain(2022020001, 2022020003);
    ($this->publishHealth)();
    expect(data_get($workspace->healthCache()->get($workspace->healthKey($this->pilot)), 'data_health.eligible_games'))->toBe(3);
});

it('preserves unrelated observation caches after a failed audit delivery', function (): void {
    ($this->completeDataGame)();
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $observation = $workspace->healthCache()->get($key.':observation-v1:2022020001');
    $workspace->healthRefreshFailed($this->pilot);
    expect($workspace->healthCache()->get($key.':observation-v1:2022020001'))->toBe($observation);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')
        ->assertOk()->assertJsonPath('health_snapshot.available', true)->assertJsonPath('health_snapshot.status', 'failed');
});

it('invalidates the exact repaired game after maintenance rather than every run game', function (): void {
    $run = ($this->completeDataGame)();
    ($this->completeDataGame)($run, 2022020002, '2022-10-11');
    $workspace = app(NhlSatPregameWorkspace::class);
    $workspace->afterMaintenance($this->pilot->id, 2022020001);
    expect(array_keys($workspace->healthCache()->get($workspace->healthKey($this->pilot).':dirty')))->toBe([2022020001]);
    Bus::assertDispatched(RefreshNhlSatPregameHealthJob::class);
});

it('detects a newly completed context through its per-game lifecycle fingerprint', function (): void {
    $run = ($this->completeDataGame)();
    ($this->publishHealth)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot).':observation-v1:2022020001';
    $before = $workspace->healthCache()->get($key)['token'];
    DB::table('nhl_pregame_context_run_games')->where('run_id', $run->id)->update(['comparisons_completed_at' => now()->addSecond()]);
    ($this->publishHealth)();
    expect($workspace->healthCache()->get($key)['token'])->not->toBe($before);
});

it('checkpoints individual entities before a game assessment has finished', function (): void {
    config(['nhl-pregame.health_entity_page_size' => 4]);
    ($this->completeDataGame)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    expect($workspace->advanceHealthRefresh($this->pilot))->toBeFalse();
    $parts = $workspace->healthCache()->get($key.':observation-v1:2022020001:metrics');
    expect(count($parts['parents']))->toBe(4)
        ->and($workspace->healthCache()->get($key.':observation-v1:2022020001'))->toBeNull()
        ->and($workspace->healthCache()->get($key.':state')['checked_entities'])->toBe(4);
    ($this->publishHealth)();
    expect($workspace->healthCache()->get($key.':observation-v1:2022020001'))->not->toBeNull()
        ->and($workspace->healthCache()->get($key.':observation-v1:2022020001:metrics'))->toBeNull();
});

it('retains saved entity checks and exposes the failure through the health read', function (): void {
    config(['nhl-pregame.health_entity_page_size' => 4]);
    ($this->completeDataGame)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot);
    $workspace->advanceHealthRefresh($this->pilot);
    $parts = $workspace->healthCache()->get($key.':observation-v1:2022020001:metrics');
    $workspace->healthRefreshFailed($this->pilot);
    expect($workspace->healthCache()->get($key.':observation-v1:2022020001:metrics'))->toBe($parts);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('health_snapshot.status', 'failed')->assertJsonPath('health_snapshot.last_failure_at', now()->toIso8601String());
    $workspace->queueHealthRefresh($this->pilot, true);
    expect($workspace->healthCache()->get($key.':state')['last_failure_at'])->toBe(now()->toIso8601String());
    ($this->publishHealth)();
    expect($workspace->healthCache()->get($key.':state')['status'])->toBe('available');
});

it('rejects partial entity checks when that game changes before resuming', function (): void {
    config(['nhl-pregame.health_entity_page_size' => 4]);
    ($this->completeDataGame)();
    $workspace = app(NhlSatPregameWorkspace::class);
    $key = $workspace->healthKey($this->pilot).':observation-v1:2022020001:metrics';
    $workspace->advanceHealthRefresh($this->pilot);
    $before = $workspace->healthCache()->get($key)['token'];
    $workspace->invalidateHealthGames([2022020001]);
    $workspace->advanceHealthRefresh($this->pilot);
    expect($workspace->healthCache()->get($key)['token'])->not->toBe($before)
        ->and(count($workspace->healthCache()->get($key)['parents']))->toBe(4);
});

it('preserves confirmation for the assessed scope while an unrelated game is rechecked', function (): void {
    foreach ([2022020001, 2022020002, 2022020003] as $id) {
        ($this->repairGame)($id, '20222023', '2022-10-10', false);
    }
    $workspace = app(NhlSatPregameWorkspace::class);
    $cache = $workspace->healthCache();
    $key = $workspace->healthKey($this->pilot);
    $cell = ['total' => 10, 'present' => 8, 'pass' => 7, 'fail' => 0, 'unknown' => 3, 'blocked' => 0];
    $cache->forever($key.':checkpoint', ['observation_version' => 1, 'hygiene_version' => \App\Services\NhlPregameHygiene::VERSION,
        'ids' => [2022020001, 2022020002, 2022020003], 'offset' => 1, 'observed' => [2022020001 => true],
        'aggregate' => ['hygiene' => ['areas' => ['players' => ['families' => ['attempts' => ['cells' => ['l10|EV' => $cell]]]]]]],
        'epoch' => 0, 'turn' => 1]);
    $workspace->invalidateHealthGames([2022020003]);
    $workspace->advanceHealthRefresh($this->pilot);
    $partial = $cache->get($key.':hygiene');
    expect($partial['assessment_complete'])->toBeFalse()->and($partial['assessed_games'])->toBe(1)
        ->and($partial['areas'][0]['confirmed_pct'])->toBe(70.0)
        ->and($partial['areas'][0]['complete_pct'])->toBe(80.0);
});


beforeEach(function (): void {
    $this->timedBuild = function (array $values = [], array $games = []): NhlPregameContextRun {
        $run = ($this->build)([
            'pregame_requested_at' => now()->subMinutes(2), 'pregame_timing_scope' => 'context',
            'total_games' => count($games), ...$values,
        ]);
        foreach ($games as $index => $game) {
            DB::table('nhl_pregame_context_run_games')->insert([
                'run_id' => $run->id, 'nhl_game_id' => 2026020800 + $index, 'game_date' => '2026-11-26',
                'sequence' => $index, 'state' => 'pending', 'pregame_requested_at' => $run->pregame_requested_at,
                'created_at' => now(), 'updated_at' => now(), ...$game,
            ]);
        }

        return $run;
    };
    $this->timingInput = function (array $values = []): int {
        $n = DB::table(\App\Services\NhlPreparedPredictionStorage::BUILDS)->count() + 1;

        return (int) DB::table(\App\Services\NhlPreparedPredictionStorage::BUILDS)->insertGetId([
            'model_run_id' => $this->pilot->id, 'nhl_game_id' => 2026020800, 'kind' => 'engine',
            'scope_key' => hash('sha256', 'timing-scope-'.$n), 'definition_hash' => str_repeat('a', 64),
            'source_signature' => hash('sha256', 'timing-source-'.$n), 'source_cutoff_at' => '2026-11-26 12:00:00+00:00',
            'season_id' => '20262027', 'status' => 'queued', 'phase' => 'engine_inputs', 'stale' => false,
            'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(), ...$values,
        ]);
    };
});

it('includes queue and dependency waits in the full build duration', function (): void {
    ($this->timedBuild)([], [['state' => 'pending']]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['elapsed_seconds'])->toBe(120)->and($timing['selected']['provisional'])->toBeTrue()
        ->and($timing['games'][0]['elapsed_seconds'])->toBe(120);
});

it('uses whole build elapsed time rather than summing parallel game durations', function (): void {
    ($this->timedBuild)(['pregame_completed_at' => now()], [
        ['pregame_completed_at' => now()->subMinute()], ['pregame_completed_at' => now()],
    ]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['elapsed_seconds'])->toBe(120)->and($timing['selected']['average_seconds'])->toBe(60.0)
        ->and(array_column($timing['games'], 'elapsed_seconds'))->toBe([60, 120]);
});

it('keeps average time unavailable until a game has fully completed', function (): void {
    ($this->timedBuild)([], [[]]);
    expect(app(NhlSatPregameWorkspace::class)->buildTimings()['selected']['average_seconds'])->toBeNull();
});

it('labels an unfinished per game average provisional', function (): void {
    ($this->timedBuild)([], [['pregame_completed_at' => now()], []]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['completed_games'])->toBe(1)->and($timing['selected']['provisional'])->toBeTrue()
        ->and($timing['selected']['average_seconds'])->toBe(120.0);
});

it('freezes completed build durations across later observations', function (): void {
    ($this->timedBuild)(['pregame_completed_at' => now()], [['pregame_completed_at' => now()]]);
    $this->travel(1)->hours();
    expect(app(NhlSatPregameWorkspace::class)->buildTimings()['selected']['elapsed_seconds'])->toBe(120);
});

it('does not infer full timing from legacy scalar completion', function (): void {
    ($this->timedBuild)(['pregame_requested_at' => null, 'status' => 'completed'], [
        ['pregame_requested_at' => null, 'state' => 'complete', 'completed_at' => now()],
    ]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['elapsed_seconds'])->toBeNull()->and($timing['selected']['status'])->toBe('unavailable')
        ->and($timing['games'][0]['elapsed_seconds'])->toBeNull();
});

it('continues full timing after the scalar run reports completed', function (): void {
    ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs', 'status' => 'completed'], [['state' => 'complete']]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['status'])->toBe('preparing')->and($timing['selected']['completed_games'])->toBe(0)
        ->and($timing['games'][0]['status'])->toBe('waiting');
});

it('keeps historical context timing separate from final engine inputs', function (): void {
    $run = ($this->timedBuild)([], [['state' => 'complete', 'completed_at' => now(), 'comparisons_completed_at' => now()]]);
    app(NhlPregameContextOrchestrator::class)->refreshPregameTiming($run);
    expect($run->fresh()->pregame_completed_at)->not->toBeNull()
        ->and(app(NhlSatPregameWorkspace::class)->buildTimings()['selected']['scope'])->toBe('context');
});

it('does not finish historical timing before comparisons are saved', function (): void {
    $run = ($this->timedBuild)([], [['state' => 'complete', 'completed_at' => now()]]);
    app(NhlPregameContextOrchestrator::class)->refreshPregameTiming($run);
    expect($run->fresh()->pregame_completed_at)->toBeNull();
});

it('does not finish a full build from saved scalar timestamps', function (): void {
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [
        ['state' => 'complete', 'completed_at' => now(), 'comparisons_completed_at' => now()],
    ]);
    app(NhlPregameContextOrchestrator::class)->refreshPregameTiming($run);
    expect($run->fresh()->pregame_completed_at)->toBeNull();
});

it('finishes an empty assessed build without a fabricated per game average', function (): void {
    $run = ($this->timedBuild)(['status' => 'completed']);
    app(NhlPregameContextOrchestrator::class)->refreshPregameTiming($run);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['status'])->toBe('completed')->and($timing['selected']['average_seconds'])->toBeNull();
});

it('retains the original request time when a paused build resumes', function (): void {
    $run = ($this->timedBuild)(['status' => 'paused'], [[]]);
    $start = $run->pregame_requested_at;
    $this->travel(3)->minutes();
    $run->update(['status' => 'running']);
    expect($run->fresh()->pregame_requested_at->equalTo($start))->toBeTrue()
        ->and(app(NhlSatPregameWorkspace::class)->buildTimings()['selected']['elapsed_seconds'])->toBe(300);
});

it('preserves successful games while reporting an incomplete failed build', function (): void {
    ($this->timedBuild)(['status' => 'failed'], [['pregame_completed_at' => now()], ['state' => 'failed', 'last_error' => 'Source missing']]);
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['selected']['status'])->toBe('failed')->and($timing['selected']['provisional'])->toBeTrue()
        ->and($timing['selected']['completed_games'])->toBe(1)->and($timing['games'][1]['error'])->toBe('Source missing');
});

it('pages game durations in bounded sets without losing aggregate counts', function (): void {
    $run = ($this->timedBuild)([], array_fill(0, 51, []));
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings($run->id, 2);
    expect($timing['games'])->toHaveCount(1)->and($timing['selected']['total_games'])->toBe(51)
        ->and($timing['pages'])->toBe(2)->and($timing['page'])->toBe(2);
});

it('clamps an out of range timing page to the last available page', function (): void {
    $run = ($this->timedBuild)([], [[]]);
    expect(app(NhlSatPregameWorkspace::class)->buildTimings($run->id, 10)['page'])->toBe(1);
});

it('selects production build timings in the shared Pregame tab', function (): void {
    $run = ($this->timedBuild)(['model_run_id' => $this->production->id], [[]]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity?timing_run_id='.$run->id)
        ->assertOk()->assertJsonPath('build_timings.selected.id', $run->id);
});

it('rejects a timing selection outside the shared Pregame sources', function (): void {
    $other = NhlModelRun::create(['run_key' => 'outside-timing', 'name' => 'Other', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'other', 'status' => 'complete']);
    $run = ($this->timedBuild)(['model_run_id' => $other->id], [[]]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity?timing_run_id='.$run->id)->assertNotFound();
});

it('validates timing selection and pagination parameters', function (): void {
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/activity?timing_run_id=invalid&timing_page=-1')
        ->assertUnprocessable()->assertJsonValidationErrors(['timing_run_id', 'timing_page']);
});

it('retains guest protection for per game timing reads', function (): void {
    $this->getJson('/admin/nhl-sat-models/pregame/activity?timing_run_id=1')->assertUnauthorized();
});

it('retains ordinary member denial for per game timing reads', function (): void {
    $this->actingAs(User::factory()->create())->getJson('/admin/nhl-sat-models/pregame/activity?timing_run_id=1')->assertForbidden();
});

it('does not dispatch preparation while reading timing history', function (): void {
    ($this->timedBuild)([], [[]]);
    app(NhlSatPregameWorkspace::class)->buildTimings();
    Bus::assertNothingDispatched();
});

it('binds full timing to a matching requested context cutoff', function (): void {
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs', 'options' => [
        'prediction_evidence' => [2026020800 => ['cutoff_at' => '2026-11-26 12:00:00+00:00']],
    ]], [[]]);
    $id = ($this->timingInput)();
    app(NhlPregameContextOrchestrator::class)->bindPreparedTiming($id);
    expect($run->games()->first()->prepared_input_build_id)->toBe($id);
});

it('does not attach unrelated context cutoffs to unfinished full timing', function (): void {
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs', 'options' => [
        'prediction_evidence' => [2026020800 => ['cutoff_at' => '2026-11-25 12:00:00+00:00']],
    ]], [[]]);
    app(NhlPregameContextOrchestrator::class)->bindPreparedTiming(($this->timingInput)());
    expect($run->games()->first()->prepared_input_build_id)->toBeNull();
});

it('ignores a late obsolete input publication after timing was rebound', function (): void {
    $old = ($this->timingInput)(['status' => 'prepared', 'published_at' => now()]);
    $new = ($this->timingInput)();
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [['prepared_input_build_id' => $new]]);
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($old);
    expect($run->games()->first()->pregame_completed_at)->toBeNull()->and($run->fresh()->pregame_completed_at)->toBeNull();
});

it('records final publication once and retains it through duplicate notices', function (): void {
    $id = ($this->timingInput)(['status' => 'prepared', 'published_at' => now()]);
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [['prepared_input_build_id' => $id]]);
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
    $at = $run->fresh()->pregame_completed_at;
    $this->travel(1)->hours();
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
    expect($at)->not->toBeNull()->and($run->fresh()->pregame_completed_at->equalTo($at))->toBeTrue();
});

it('completes reused published inputs at the new request boundary', function (): void {
    $id = ($this->timingInput)(['status' => 'prepared', 'published_at' => now()->subHour()]);
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [['prepared_input_build_id' => $id]]);
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
    expect($run->games()->first()->pregame_completed_at->equalTo($run->pregame_requested_at))->toBeTrue()
        ->and(app(NhlSatPregameWorkspace::class)->buildTimings()['selected']['elapsed_seconds'])->toBe(0);
});

it('does not finish a batch until every linked game has published', function (): void {
    $id = ($this->timingInput)(['status' => 'prepared', 'published_at' => now()]);
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [['prepared_input_build_id' => $id], []]);
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
    expect($run->games()->whereNotNull('pregame_completed_at')->count())->toBe(1)
        ->and($run->fresh()->pregame_completed_at)->toBeNull();
});

it('does not certify failed or stale prepared input publications', function (): void {
    $id = ($this->timingInput)(['status' => 'prepared', 'stale' => true, 'published_at' => now()]);
    $run = ($this->timedBuild)(['pregame_timing_scope' => 'full_inputs'], [['prepared_input_build_id' => $id]]);
    app(NhlPregameContextOrchestrator::class)->recordPreparedTiming($id);
    expect($run->fresh()->pregame_completed_at)->toBeNull();
});


it('keeps timing unavailable before the additive timing migration is installed', function (): void {
    \Illuminate\Support\Facades\Schema::shouldReceive('hasColumn')->once()
        ->with('nhl_pregame_context_runs', 'pregame_requested_at')->andReturnFalse();
    $timing = app(NhlSatPregameWorkspace::class)->buildTimings();
    expect($timing['available'])->toBeFalse()->and($timing['selected'])->toBeNull()->and($timing['games'])->toBe([]);
});

it('keeps recorded timing reads free of database mutations', function (): void {
    ($this->timedBuild)([], [[]]);
    DB::enableQueryLog();
    app(NhlSatPregameWorkspace::class)->buildTimings();
    $writes = collect(DB::getQueryLog())->filter(fn ($query): bool => preg_match('/^\\s*(insert|update|delete|alter)/i', $query['query']) === 1);
    DB::disableQueryLog(); DB::flushQueryLog();
    expect($writes)->toBeEmpty();
});


it('denies guests access to the optional trend repair action', function (): void {
    $this->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800])->assertUnauthorized();
});
it('denies ordinary members access to the optional trend repair action', function (): void {
    $this->actingAs(User::factory()->create())->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800])->assertForbidden();
});
it('validates the optional trend repair game identity', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 0])->assertUnprocessable();
});
it('lets administrators inspect optional trends without consulting model context', function (): void {
    $this->mock(\App\Services\NhlPlayerPregameTrends::class)->shouldReceive('inspect')->once()->with(2026020800)
        ->andReturn(['available' => true, 'game_id' => 2026020800, 'players' => []]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')
        ->assertOk()->assertJsonPath('player_trends.available', true)->assertJsonCount(0, 'contexts');
    Bus::assertNothingDispatched();
});
it('queues only an optional game job for administrator trend repair', function (): void {
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020800, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2026-11-26', 'game_dow' => 'Thu', 'game_month' => 'Nov', 'game_state' => 'FUT']);
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800])->assertAccepted();
    Bus::assertDispatched(\App\Jobs\QueueNhlPlayerPregameTrendsJob::class, fn ($job): bool => $job->gameId === 2026020800 && $job->repair);
    Bus::assertNotDispatched(\App\Jobs\PrepareNhlPregameContextRunJob::class);
    expect(DB::table('nhl_pregame_context_runs')->count())->toBe(0);
});
it('rejects optional repair before its storage is installed', function (): void {
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020800, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2026-11-26', 'game_dow' => 'Thu', 'game_month' => 'Nov', 'game_state' => 'FUT']);
    $this->mock(\App\Services\NhlPlayerPregameTrends::class)->shouldReceive('available')->andReturnFalse();
    $this->actingAs($this->admin)->postJson('/admin/nhl-sat-models/pregame/trends/repair', ['game_id' => 2026020800])->assertStatus(409);
    Bus::assertNothingDispatched();
});

it('denies guests access to optional trend and story inspection', function (): void {
    $this->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')->assertUnauthorized();
});
it('denies ordinary members access to optional trend and story inspection', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')->assertForbidden();
});
it('returns saved story coverage in the administrator trend inspection without scheduling work', function (): void {
    $this->mock(\App\Services\NhlPlayerPregameTrends::class)->shouldReceive('inspect')->once()->with(2026020800)
        ->andReturn(['available' => true, 'game_id' => 2026020800, 'players' => [], 'stories' => [
            'available' => true, 'version' => 'pregame_stories_v1', 'expected_players' => 40, 'players' => [],
        ]]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2026020800&entity=player&metric=trends')
        ->assertOk()->assertJsonPath('player_trends.stories.version', 'pregame_stories_v1')
        ->assertJsonPath('player_trends.stories.expected_players', 40);
    Bus::assertNothingDispatched();
});
