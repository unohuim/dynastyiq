<?php

declare(strict_types=1);

use App\Models\NhlModelRun;
use App\Models\NhlPregameContextRun;
use App\Models\Role;
use App\Models\ScheduledProcess;
use App\Models\User;
use App\Services\NhlPregameContextBuilder;
use App\Services\NhlPregameContextOrchestrator;
use App\Services\NhlPregameHygiene;
use App\Services\ScheduledProcessManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2025-10-20 12:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    $this->withoutVite();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array']);
    Cache::flush();
    $this->builder = app(NhlPregameContextBuilder::class);
    $this->model = NhlModelRun::create(['run_key' => 'shot-volume', 'name' => 'Sep2026',
        'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'sat_v1',
        'status' => 'complete', 'train_season_ids' => ['20242025'], 'target_season_id' => '20252026']);
    foreach ([101, 102] as $id) {
        DB::table('players')->insert(['nhl_id' => $id, 'first_name' => 'Test', 'last_name' => (string) $id,
            'full_name' => 'Test '.$id, 'position' => 'C', 'pos_type' => 'F']);
    }
    $this->appearance = function (int $day, ?int $shots, int $toi = 1200): int {
        $gameId = 2025020000 + $day;
        $date = sprintf('2025-10-%02d', $day);
        DB::table('nhl_games')->insert(['nhl_game_id' => $gameId, 'season_id' => '20252026',
            'game_type' => 2, 'game_state' => 'OFF', 'game_date' => $date,
            'start_time_utc' => $date.' 19:00:00', 'game_dow' => 'Mon', 'game_month' => 'Oct',
            'home_team_id' => 1, 'away_team_id' => 2]);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $gameId, 'nhl_player_id' => 101,
            'nhl_team_id' => 1, 'toi' => $toi, 'sog' => $shots, 'sat' => ($shots ?? 0) + 1, 'g' => 0]);
        foreach (['EV' => $toi, 'PP' => 0, 'PK' => 0] as $strength => $seconds) {
            DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $gameId,
                'player_id' => DB::table('players')->where('nhl_id', 101)->value('id'),
                'nhl_player_id' => 101, 'team_id' => 1, 'strength' => $strength, 'toi' => $seconds,
                'satf' => 0, 'sata' => 0, 'sf' => 0, 'sa' => 0, 'gf' => 0, 'ga' => 0, 'individual_pts' => 0]);
        }
        for ($shot = 0; $shot <= ($shots ?? 0); $shot++) {
            $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $gameId,
                'period' => 1, 'seconds_in_game' => 120 + $shot, 'type_desc_key' => 'shot-on-goal']);
            DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $event,
                'nhl_game_id' => $gameId, 'shooter_player_id' => 101, 'attempt_result' => 'shot',
                'is_shot_attempt' => true, 'is_shot_on_goal' => $shot > 0, 'is_goal' => false,
                'strength' => 'EV', 'strength_bucket' => 'ev', 'period_type' => 'REG']);
        }

        return $gameId;
    };
    $this->metrics = fn (): array => $this->builder->evaluationPlayerMetrics(101, 1, 2, 'home',
        CarbonImmutable::parse('2025-10-20 19:00:00 UTC'), '20252026', ['20242025']);
    $this->saveContext = function (): int {
        $target = ($this->appearance)(20, 9);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $target, 'nhl_player_id' => 102,
            'nhl_team_id' => 2, 'toi' => 1200, 'sog' => 0, 'sat' => 0, 'g' => 0]);
        $run = NhlPregameContextRun::create(['model_run_id' => $this->model->id, 'action' => 'backfill',
            'status' => 'completed', 'season_ids' => ['20252026'], 'options' => ['train_season_ids' => ['20242025']]]);
        $this->builder->build($run, $target);

        return (int) DB::table('nhl_player_game_pregame_contexts')->where('nhl_game_id', $target)
            ->where('nhl_player_id', 101)->value('id');
    };
    $this->covered = function (int $contextId): bool {
        $query = DB::table('nhl_player_game_pregame_contexts as context')->where('context.id', $contextId);
        $this->builder->wherePlayerShotMetricsPresent($query, 'context.id');

        return $query->exists();
    };
    $this->schedule = function (array $settings = []): ScheduledProcess {
        ScheduledProcess::query()->update(['enabled' => false]);

        return ScheduledProcess::create(['key' => ScheduledProcessManager::pregameContextKey($this->model->id),
            'enabled' => true, 'timezone' => 'America/Toronto', 'start_time' => '03:00',
            'frequency_hours' => 24, 'settings' => ['include_update_pregame' => true, ...$settings]]);
    };
    $this->admin = function (): User {
        $admin = User::factory()->create();
        $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
        $admin->roles()->attach($role->id, ['organization_id' => null]);

        return $admin;
    };
});

it('defines L3 for whole game and all three strengths', function (): void {
    $shape = $this->builder->storedMetricShape(true, []);
    expect(array_keys($shape['l3']))->toBe(['ALL', 'EV', 'PP', 'PK']);
});

it('defines the rate alongside counts and appearance denominators', function (): void {
    $shape = $this->builder->storedMetricShape(true, []);
    foreach (['l3', 'l5', 'l10', 'l20'] as $window) {
        foreach (['ALL', 'EV', 'PP', 'PK'] as $strength) {
            expect($shape[$window][$strength])->toHaveKeys(['sog', 'games', 'sog_per_game']);
        }
    }
});

it('computes L3 from the three most recent appearances', function (): void {
    foreach ([15 => 20, 16 => 10, 17 => 2, 18 => 3, 19 => 4] as $day => $shots) {
        ($this->appearance)($day, $shots);
    }
    expect(($this->metrics)()['all']['last_3'])->toMatchArray(['games' => 3, 'sog' => 9, 'sog_per_game' => 3.0]);
});

it('retains the existing L5 sum and divides by actual appearances', function (): void {
    foreach (range(15, 19) as $day) {
        ($this->appearance)($day, 4);
    }
    expect(($this->metrics)()['all']['last_5'])->toMatchArray(['games' => 5, 'sog' => 20, 'sog_per_game' => 4.0]);
});

it('uses all ten appearances for L10', function (): void {
    foreach (range(10, 19) as $day) {
        ($this->appearance)($day, 2);
    }
    expect(($this->metrics)()['all']['last_10'])->toMatchArray(['games' => 10, 'sog' => 20, 'sog_per_game' => 2.0]);
});

it('uses the available sample rather than dividing a short history by ten', function (): void {
    ($this->appearance)(19, 4);
    expect(($this->metrics)()['all']['last_10'])->toMatchArray(['games' => 1, 'sog_per_game' => 4.0]);
});

it('counts a zero shot appearance in the rate denominator', function (): void {
    ($this->appearance)(18, 0);
    ($this->appearance)(19, 4);
    expect(($this->metrics)()['all']['last_3'])->toMatchArray(['games' => 2, 'sog' => 4, 'sog_per_game' => 2.0]);
});

it('skips a zero ice time nonappearance', function (): void {
    ($this->appearance)(18, 4);
    ($this->appearance)(19, 0, 0);
    expect(($this->metrics)()['all']['last_3'])->toMatchArray(['games' => 1, 'sog_per_game' => 4.0]);
});

it('excludes the target games own result at the exact cutoff', function (): void {
    ($this->appearance)(19, 2);
    ($this->appearance)(20, 9);
    expect(($this->metrics)()['all']['last_3']['sog_per_game'])->toBe(2.0);
});

it('excludes later completed games', function (): void {
    ($this->appearance)(19, 2);
    ($this->appearance)(21, 9);
    expect(($this->metrics)()['all']['last_3']['games'])->toBe(1);
});

it('leaves a rookie with no prior history at an explicit null rate', function (): void {
    expect(($this->metrics)()['all']['last_3'])->toMatchArray(['games' => 0, 'sog_per_game' => null]);
});

it('does not manufacture a zero rate from a missing summary shot count', function (): void {
    $method = new ReflectionMethod(NhlPregameContextBuilder::class, 'summaryMetrics');
    $metrics = $method->invoke($this->builder, collect([(object) ['toi' => 1200, 'sog' => null]]));
    expect($metrics['sog_per_game'])->toBeNull();
});

it('keeps EV shot rates separate from whole game counts', function (): void {
    $game = ($this->appearance)(19, 4);
    DB::table('nhl_game_summaries')->where('nhl_game_id', $game)->update(['sog' => 7]);
    $metrics = ($this->metrics)();
    expect($metrics['all']['last_3']['sog_per_game'])->toBe(7.0)
        ->and($metrics['strength']['EV']['last_3']['sog_per_game'])->toBe(4.0);
});

it('keeps zero PP usage appearances in the PP per game denominator', function (): void {
    ($this->appearance)(19, 4);
    expect(($this->metrics)()['strength']['PP']['last_3'])->toMatchArray(['games' => 1, 'sog_per_game' => 0.0]);
});

it('leaves a strength rate unavailable when its exposure evidence is missing', function (): void {
    $game = ($this->appearance)(19, 4);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $game)->delete();
    expect(($this->metrics)()['strength']['EV']['last_3'])->toMatchArray([
        'games' => 1, 'individual_missing_games' => 1, 'sog_per_game' => null]);
});

it('stores rolling shot metrics in the existing normalized table', function (): void {
    ($this->appearance)(19, 4);
    $context = ($this->saveContext)();
    $this->assertDatabaseHas('nhl_player_game_pregame_context_metrics', ['player_context_id' => $context,
        'metric_key' => 'sog_per_game', 'window_key' => 'l3', 'strength' => 'ALL',
        'value' => 4, 'sample_games' => 1]);
    expect(($this->covered)($context))->toBeTrue();
});

it('preserves the cutoff and matching L3 JSON representation', function (): void {
    ($this->appearance)(19, 4);
    $context = ($this->saveContext)();
    $row = DB::table('nhl_player_game_pregame_contexts')->find($context);
    expect(data_get(json_decode($row->metrics, true), 'all.last_3.sog_per_game'))->toEqual(4)
        ->and(CarbonImmutable::parse($row->source_cutoff_at)->toDateTimeString())->toBe('2025-10-20 19:00:00');
});

it('does not call a legacy parent with a single metric complete', function (): void {
    $context = ($this->saveContext)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $context)
        ->where('metric_key', 'sog_per_game')->delete();
    expect(($this->covered)($context))->toBeFalse();
});

it('requires every rolling strength dimension rather than counting unrelated metrics', function (): void {
    $context = ($this->saveContext)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $context)
        ->where('metric_key', 'sog_per_game')->where('window_key', 'l3')->where('strength', 'PK')->delete();
    expect(($this->covered)($context))->toBeFalse();
});

it('accepts explicitly stored empty history without inventing a numeric rate', function (): void {
    $context = ($this->saveContext)();
    expect(($this->covered)($context))->toBeTrue();
    $this->assertDatabaseHas('nhl_player_game_pregame_context_metrics', ['player_context_id' => $context,
        'metric_key' => 'sog_per_game', 'window_key' => 'l3', 'strength' => 'ALL', 'value' => null, 'sample_games' => 0]);
});

it('reports a missing shot rate as a Tier 3 value error', function (): void {
    expect(app(NhlPregameHygiene::class)->quality('sog_per_game', false, null, ['games' => 3, 'sog' => 9]))->toBe('fail');
});

it('verifies the shot rate against its stored numerator and denominator', function (): void {
    expect(app(NhlPregameHygiene::class)->quality('sog_per_game', true, 3, ['games' => 3, 'sog' => 9]))->toBe('pass');
});

it('rejects a shot rate calculated against the wrong sample size', function (): void {
    expect(app(NhlPregameHygiene::class)->quality('sog_per_game', true, 1.8, ['games' => 3, 'sog' => 9]))->toBe('fail');
});

it('does not confirm a rate with blocked historical evidence', function (): void {
    expect(app(NhlPregameHygiene::class)->quality('sog_per_game', true, 3, ['games' => 3, 'sog' => 9], true))->toBe('unknown');
});

it('allows a null rate with no appearances', function (): void {
    expect(app(NhlPregameHygiene::class)->quality('sog_per_game', true, null, ['games' => 0, 'sog' => 0]))->toBe('pass');
});

it('classifies the supported rate inside the existing shots family', function (): void {
    expect(app(NhlPregameHygiene::class)->families()['shots']['keys'])->toContain('sog_per_game');
});

it('freezes todays Toronto date in the scheduled refresh options', function (): void {
    ($this->schedule)();
    app(ScheduledProcessManager::class)->tick();
    expect(NhlPregameContextRun::query()->sole()->options)->toMatchArray([
        'target_date' => '2025-10-20', 'only_missing' => true, 'trigger' => 'auto_sync']);
});

it('keeps scheduled context work scoped to today rather than historical missing games', function (): void {
    ($this->appearance)(19, 4);
    ($this->appearance)(20, 4);
    ($this->schedule)();
    app(ScheduledProcessManager::class)->tick();
    $run = NhlPregameContextRun::query()->sole();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020020]);
});

it('still permits explicit admin updates to select missing historical games', function (): void {
    ($this->appearance)(19, 4);
    $run = app(NhlPregameContextOrchestrator::class)->queueModelUpdate($this->model);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020019]);
});

it('repairs old current day snapshots missing the new rates', function (): void {
    $context = ($this->saveContext)();
    DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $context)
        ->where('metric_key', 'sog_per_game')->delete();
    ($this->schedule)();
    app(ScheduledProcessManager::class)->tick();
    $run = NhlPregameContextRun::query()->latest('id')->first();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020020]);
});

it('does not dispatch the disabled pregame task', function (): void {
    ($this->schedule)(['include_update_pregame' => false]);
    app(ScheduledProcessManager::class)->tick();
    expect(NhlPregameContextRun::query()->exists())->toBeFalse();
});

it('does not rebuild a completed current day snapshot with all shot dimensions', function (): void {
    ($this->saveContext)();
    ($this->schedule)();
    app(ScheduledProcessManager::class)->tick();
    $run = NhlPregameContextRun::query()->latest('id')->first();
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->count())->toBe(0);
});

it('selects todays nonfinal games with anticipated participants', function (): void {
    ($this->appearance)(20, 0);
    DB::table('nhl_games')->where('nhl_game_id', 2025020020)->update(['game_state' => 'FUT']);
    $record = ['players' => [101 => ['team' => 1], 102 => ['team' => 2]], 'starters' => []];
    $this->mock(\App\Services\NhlCustomGameForecast::class, function ($mock) use ($record): void {
        $mock->shouldReceive('contextEvidence')->once()->andReturn(['players' => $record['players'],
            'starters' => [], 'participants' => $record, 'team_ids' => [1, 2], 'cutoff_at' => '2025-10-20 12:00:00']);
        $mock->shouldReceive('contextReady')->once()->andReturn(false);
    });
    $run = app(NhlPregameContextOrchestrator::class)->queueModelUpdate($this->model, null, ['target_date' => '2025-10-20']);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020020])
        ->and(data_get($run->fresh()->options, 'prediction_participants.2025020020.players'))->toBe($record['players']);
});

it('does not let forecast readiness hide missing current day shot dimensions', function (): void {
    $context = ($this->saveContext)();
    DB::table('nhl_games')->where('nhl_game_id', 2025020020)->update(['game_state' => 'FUT']);
    DB::table('nhl_player_game_pregame_context_metrics')->where('player_context_id', $context)
        ->where('metric_key', 'sog_per_game')->delete();
    $record = ['players' => [101 => ['team' => 1], 102 => ['team' => 2]], 'starters' => []];
    $this->mock(\App\Services\NhlCustomGameForecast::class, function ($mock) use ($record): void {
        $mock->shouldReceive('contextEvidence')->once()->andReturn(['players' => $record['players'],
            'starters' => [], 'participants' => $record, 'team_ids' => [1, 2], 'cutoff_at' => '2025-10-20 19:00:00']);
        $mock->shouldReceive('contextReady')->once()->andReturn(true);
    });
    $run = app(NhlPregameContextOrchestrator::class)->queueModelUpdate($this->model, null, ['target_date' => '2025-10-20']);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020020]);
});

it('freezes the Toronto calendar date rather than the UTC calendar date', function (): void {
    $this->travelTo(CarbonImmutable::parse('2025-10-20 01:00:00 UTC'));
    $process = ($this->schedule)();
    $process->update(['next_due_at' => CarbonImmutable::parse('2025-10-19 12:00:00 UTC')]);
    app(ScheduledProcessManager::class)->tick();
    expect(NhlPregameContextRun::query()->sole()->options['target_date'])->toBe('2025-10-19');
});

it('retains a frozen target date when preparation executes after midnight', function (): void {
    ($this->appearance)(20, 0);
    DB::table('nhl_games')->where('nhl_game_id', 2025020020)->update(['game_state' => 'FUT']);
    $this->travelTo(CarbonImmutable::parse('2025-10-21 12:00:00 UTC'));
    $record = ['players' => [101 => ['team' => 1]], 'starters' => []];
    $this->mock(\App\Services\NhlCustomGameForecast::class, function ($mock) use ($record): void {
        $mock->shouldReceive('contextEvidence')->once()->andReturn(['players' => $record['players'],
            'starters' => [], 'participants' => $record, 'team_ids' => [1, 2], 'cutoff_at' => '2025-10-20 19:00:00']);
        $mock->shouldReceive('contextReady')->once()->andReturn(false);
    });
    $run = app(NhlPregameContextOrchestrator::class)->queueModelUpdate($this->model, null, ['target_date' => '2025-10-20']);
    app(NhlPregameContextOrchestrator::class)->prepare($run);
    expect($run->games()->pluck('nhl_game_id')->all())->toBe([2025020020]);
});

it('includes the rate in prepared shot health without marking it unsupported', function (): void {
    $hygiene = app(NhlPregameHygiene::class);
    $state = [];
    $game = (object) ['nhl_game_id' => 2025020020, 'game_date' => '2025-10-20'];
    $parent = (object) ['model_run_id' => $this->model->id, 'nhl_team_id' => 1, 'nhl_player_id' => 101];
    $hygiene->observe($state, 'players', 'l3', 'ALL', 'sog_per_game', true, 3.0,
        ['games' => 3, 'sog' => 9], $game, $parent, [], ['state' => 'pass']);
    $hygiene->unsupported($state, 'players', 'l3', 'ALL', ['sog_per_game' => 3.0], $game, $parent);
    $area = $hygiene->summarize($state)['areas'][0];
    $shots = collect($area['families'])->firstWhere('key', 'shots');
    expect($shots['cells'][0])->toMatchArray(['window' => 'l3', 'strength' => 'ALL', 'present' => 1, 'pass' => 1])
        ->and($area['not_captured'])->not->toContain('SOG/GP');
});

it('exposes canonically built rates through the focused authenticated inspector', function (): void {
    ($this->appearance)(19, 4);
    ($this->appearance)(20, 9);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2025020020, 'nhl_player_id' => 102,
        'nhl_team_id' => 2, 'toi' => 1200, 'sog' => 0, 'sat' => 0, 'g' => 0]);
    $this->actingAs(($this->admin)())->postJson('/admin/nhl-sat-models/'.$this->model->id.'/context/update')
        ->assertAccepted();
    $run = NhlPregameContextRun::query()->latest('id')->first();
    $this->builder->build($run, 2025020020);
    $this->assertDatabaseHas('nhl_player_game_pregame_context_metrics', ['metric_key' => 'sog_per_game',
        'window_key' => 'l3', 'strength' => 'ALL', 'value' => 4, 'sample_games' => 1]);
    $response = $this->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2025020020&entity=player&metric=sog_per_game')
        ->assertOk();
    $rate = collect($response->json('metrics'))->first(fn (array $row): bool => (int) $row['nhl_player_id'] === 101
        && $row['window_key'] === 'l3' && $row['strength'] === 'ALL');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($rate['value'])->toEqual(4)->and($rate['sample_games'])->toBe(1)
        ->and(collect($response->json('metrics'))->pluck('metric_key')->unique()->all())->toBe(['sog_per_game']);
});

it('blocks guests from focused metric inspection', function (): void {
    $this->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2025020020&entity=player&metric=sog_per_game')
        ->assertUnauthorized();
});

it('blocks ordinary users from focused metric inspection', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2025020020&entity=player&metric=sog_per_game')
        ->assertForbidden();
});

it('rejects unrecognized metric filters rather than changing the query scope', function (): void {
    $this->actingAs(($this->admin)())
        ->getJson('/admin/nhl-sat-models/pregame/inspect?game_id=2025020020&entity=player&metric=unexpected')
        ->assertUnprocessable()->assertJsonValidationErrors('metric');
});
