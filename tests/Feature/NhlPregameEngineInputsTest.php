<?php

declare(strict_types=1);

use App\Exceptions\NhlGamePredictionPreparing;
use App\Jobs\BuildNhlPreparedPredictionInputsJob;
use App\Jobs\QueueNhlPreparedPredictionInputsJob;
use App\Jobs\RunNhlGamePredictionJob;
use App\Models\NhlModelRun;
use App\Services\NhlCustomGameForecast;
use App\Services\NhlCustomGamePredictionEngine;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPregameEngineInputs;
use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlPreparedPredictionStorage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-30 15:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array']);
    Cache::flush();
    $this->model = NhlModelRun::create(['run_key' => 'engine-owner', 'name' => 'sat_v2', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v2', 'status' => 'complete',
        'train_season_ids' => ['20242025'], 'metrics' => [], 'run_config' => ['projection_season_id' => '20262027']]);
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020637, 'season_id' => '20262027', 'game_type' => 2,
        'game_state' => 'FUT', 'game_date' => '2026-12-30', 'game_dow' => 'Wed', 'game_month' => 'Dec',
        'start_time_utc' => '2026-12-30 23:00:00', 'away_team_id' => 1, 'home_team_id' => 2,
        'away_team_abbrev' => 'WSH', 'home_team_abbrev' => 'NYI']);
    $this->game = DB::table('nhl_games')->where('nhl_game_id', 2026020637)->first();
    $this->owner = app(NhlPregameEngineInputs::class);
    $this->storage = app(NhlPreparedPredictionStorage::class);
    $this->record = ['players' => [], 'starters' => [1 => 801, 2 => 802],
        'lineups' => [1 => ['players' => []], 2 => ['players' => []]], 'lineup_sources' => [1 => 'anticipated_lineup', 2 => 'anticipated_lineup']];
    $this->input = ['game_id' => 2026020637, 'source_cutoff_at' => '2026-12-30 11:00:00',
        'retained_bucket_keys' => ['B'], 'league_usage_seconds' => ['EV' => 600.0, 'PP' => 60.0, 'PK' => 60.0],
        'league_pk_probability' => 0.8, 'context_source_date' => '2026-12-30', 'context_refresh_needed' => false, 'teams' => []];
    foreach (['away' => 1, 'home' => 2] as $venue => $team) {
        $side = ['id' => $team, 'abbrev' => $venue === 'away' ? 'WSH' : 'NYI', 'starting_goalie_id' => $team + 800,
            'goalie_confidence_buckets' => [], 'lineup_source' => 'anticipated_lineup', 'lineup' => ['players' => []],
            'team_metrics' => [], 'train_opportunity_share' => 0.5, 'pk_opportunities_l10' => 3.0,
            'pp_allowed_l5' => 0.6, 'pp_offense_l20' => 0.4, 'pk_probability' => 0.8,
            'schedule' => ['back_to_back' => false, 'games_including_target_last_7_days' => 3], 'players' => []];
        foreach (['F', 'D'] as $index => $role) {
            $id = $team * 100 + $index;
            $this->record['players'][$id] = ['team' => $team, 'role' => $role, 'name' => 'Player '.$id, 'line_key' => $role.'1'];
            $player = ['name' => 'Player '.$id, 'role' => $role, 'line_key' => $role.'1', 'confidence_score' => 55,
                'usage' => ['EV' => 600.0, 'PP' => 60.0, 'PK' => 60.0], 'history' => [],
                'complete' => ['EV' => true, 'PP' => true, 'PK' => true], 'pp_goals_per_game' => 0.2,
                'pp_goals_source' => 'last_20', 'buckets' => []];
            foreach (['EV' => 12.0, 'PP' => 24.0, 'PK' => 5.0] as $lane => $rate) {
                $player['buckets'][$lane]['B'] = ['sat_per_60' => $rate, 'defense_allowance' => 1.0,
                    'defense_reference' => 1.0, 'sog_probability' => 0.5, 'goal_probability' => 0.1];
            }
            $side['players'][$id] = $player;
        }
        $this->input['teams'][$venue] = $side;
    }
    $reader = $this->mock(NhlCustomGamePredictionInputs::class);
    $reader->shouldReceive('anticipatedParticipants')->andReturnUsing(fn () => $this->record)->byDefault();
    $reader->shouldReceive('preparedContextFreshness')->andReturnUsing(fn () => [
        'context_source_date' => $this->input['context_source_date'],
        'context_refresh_needed' => $this->input['context_refresh_needed'],
        'context_mode' => $this->input['context_refresh_needed'] ? 'latest_available' : 'exact_game',
        'context_run_ids' => [],
    ])->byDefault();
    $reader->shouldNotReceive('prepare', 'beginQueuedForecast', 'advanceQueuedForecast', 'beginFit');
    $this->reader = $reader;
    $this->assembly = function (array $expected): void {
        $this->reader->shouldReceive('preparedContextBoundary')->andReturn('2026-12-30 11:00:00');
        $this->reader->shouldReceive('restoreCheckpointState')->once();
        $this->reader->shouldReceive('metadata')->andReturn(['model_id' => $this->model->id]);
        $this->reader->shouldReceive('preparedPredictionInput')->once()->andReturnUsing(function ($game, $record) use ($expected): array {
            expect(array_keys($record['players']))->toBe($expected);
            $input = $this->input;
            foreach ($input['teams'] as &$side) {
                $side['players'] = array_intersect_key($side['players'], $record['players']);
            }
            unset($side);

            return $input;
        });
    };
    $this->sequence = 0;
    $this->build = function (array $values = []): int {
        $number = ++$this->sequence;

        return (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->insertGetId([
            'model_run_id' => $this->model->id, 'kind' => 'reference', 'scope_key' => hash('sha256', 'engine-scope:'.$number),
            'definition_hash' => app(NhlPreparedPredictionInputs::class)->definition($this->model),
            'source_signature' => hash('sha256', 'engine-source:'.$number), 'source_cutoff_at' => '2026-12-30 11:00:00',
            'season_id' => '20262027', 'status' => 'prepared', 'phase' => 'complete', 'checkpoint' => '[]',
            'created_at' => now(), 'updated_at' => now(), ...$values,
        ]);
    };
    $this->publish = function (): int {
        $reference = ($this->build)(['season_id' => '20242025', 'source_cutoff_at' => '2025-09-01 00:00:00']);
        $this->storage->put($reference, 'goalies', 'ratings', ['ratings' => []]);
        $population = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference]);
        $form = ['xgf_gp' => 3.0, 'xga_gp' => 2.8, 'scoring_trend' => ['xgf_gp' => ['value' => 3.1], 'xga_gp' => ['value' => 2.9]]];
        foreach ([1, 2] as $team) {
            $this->storage->put($population, 'team_form', 'team:'.$team, ['away' => $form, 'home' => $form, 'meetings' => []]);
        }
        $id = $this->owner->admit($this->model, $this->game, $population);
        $template = ['input' => $this->input, 'metadata' => ['model_id' => $this->model->id, 'context_mode' => 'exact_game']];
        $template['input']['prepared_population_id'] = $population;
        $template['input']['prepared_reference_id'] = $reference;
        foreach ($template['input']['teams'] as &$side) {
            foreach ($side['players'] as $playerId => $player) {
                $this->storage->put($id, 'engine_player', 'player:'.$playerId, $player, (int) $playerId);
            }
            $side['players'] = [];
        }
        unset($side);
        $this->storage->put($id, 'engine_template', 'game:'.$this->game->nhl_game_id, $template);
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['status' => 'prepared']);

        return $id;
    };
    $this->contexts = function (): array {
        $run = \App\Models\NhlPregameContextRun::create(['model_run_id' => $this->model->id,
            'action' => 'backfill', 'status' => 'completed', 'season_ids' => ['20262027'], 'options' => []]);
        DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $run->id,
            'nhl_game_id' => $this->game->nhl_game_id, 'game_date' => '2026-12-30', 'sequence' => 1,
            'state' => 'complete', 'comparisons_completed_at' => now()]);
        foreach ([1, 2] as $team) {
            $base = ['run_id' => $run->id, 'model_run_id' => $this->model->id, 'nhl_game_id' => $this->game->nhl_game_id,
                'nhl_team_id' => $team, 'opponent_team_id' => $team === 1 ? 2 : 1, 'game_date' => '2026-12-30',
                'source_cutoff_at' => '2026-12-30 11:00:00', 'venue' => $team === 1 ? 'away' : 'home',
                'context_version' => \App\Services\NhlPregameContextBuilder::VERSION,
                'metrics' => '{}', 'ranks' => '{}', 'created_at' => now(), 'updated_at' => now()];
            $teamId = DB::table('nhl_team_game_pregame_contexts')->insertGetId([
                ...$base, 'schedule_metrics' => '{}', 'opponent_metrics' => '{}']);
            foreach ([$team * 100, $team * 100 + 1, $team + 800] as $player) {
                DB::table('players')->insert(['nhl_id' => $player, 'first_name' => 'Fixture', 'last_name' => (string) $player, 'full_name' => 'Fixture '.$player,
                    'position' => $player > 800 ? 'G' : 'C', 'pos_type' => $player > 800 ? 'G' : 'F']);
                DB::table('nhl_player_game_pregame_contexts')->insert([
                    ...$base, 'nhl_player_id' => $player, 'team_context_id' => $teamId,
                    'participant_source' => 'anticipated_lineup']);
            }
        }

        return [$run, new NhlCustomGamePredictionInputs()];
    };
});

it('replaces stale freshness labels using the entire repaired roster while reusing unchanged parts', function (): void {
    $this->input['context_source_date'] = '2026-10-28';
    $this->input['context_refresh_needed'] = true;
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    $unchanged = $this->storage->get($old, 'engine_player', 'player:101');
    $this->record['players'][103] = $this->record['players'][100];
    $this->input['teams']['away']['players'][103] = $this->input['teams']['away']['players'][100];
    unset($this->record['players'][100], $this->input['teams']['away']['players'][100]);
    $this->input['context_source_date'] = '2026-12-30';
    $this->input['context_refresh_needed'] = false;
    ($this->assembly)([103]);
    $this->reader->shouldReceive('preparedContextFreshness')->once()
        ->with($this->model->id, Mockery::any(), Mockery::on(fn ($record): bool => array_keys($record['players']) === [101, 200, 201, 103]),
            '2026-12-30 11:00:00')->andReturn(['context_source_date' => '2026-12-30', 'context_refresh_needed' => false,
                'context_mode' => 'exact_game', 'context_run_ids' => [25]]);
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    $this->owner->advance($id);
    $saved = $this->owner->read($this->model, $this->game);
    expect($saved['input']['context_source_date'])->toBe('2026-12-30')
        ->and($saved['input']['context_refresh_needed'])->toBeFalse()
        ->and($saved['metadata']['context_mode'])->toBe('exact_game')
        ->and($saved['metadata']['context_run_ids'])->toBe([25])
        ->and($this->storage->get($id, 'engine_player', 'player:101'))->toBe(array_diff_key($unchanged, ['line_key' => true]));
});

it('invalidates a player addition when its own comparisons commit without replaying other players', function (): void {
    [$parent] = ($this->contexts)();
    $repair = \App\Models\NhlPregameContextRun::create(['model_run_id' => $this->model->id,
        'action' => 'backfill', 'status' => 'running', 'season_ids' => ['20262027'], 'options' => []]);
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $repair->id, 'nhl_game_id' => $this->game->nhl_game_id,
        'game_date' => '2026-12-30', 'sequence' => 1, 'state' => 'processing']);
    DB::table('nhl_player_game_pregame_contexts')->where('nhl_player_id', 100)->update(['run_id' => $repair->id]);
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    $unchanged = $this->storage->get($old, 'engine_player', 'player:101');
    $snapshot = DB::table('nhl_player_game_pregame_contexts')->where('nhl_player_id', 100)->first();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $repair->id)->update([
        'state' => 'complete', 'comparisons_completed_at' => now()]);
    expect($this->owner->ready($this->model, $this->game))->toBeFalse();
    ($this->assembly)([100]);
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    expect($id)->not->toBe($old);
    $this->owner->advance($id);
    expect($this->owner->ready($this->model, $this->game))->toBeTrue()
        ->and(DB::table('nhl_player_game_pregame_contexts')->where('nhl_player_id', 100)->first())->toEqual($snapshot)
        ->and($this->storage->get($id, 'engine_player', 'player:101'))->toBe(array_diff_key($unchanged, ['line_key' => true]));
});

it('reads exact committed freshness from every selected player and starter', function (): void {
    [$run, $reader] = ($this->contexts)();
    $freshness = $reader->preparedContextFreshness($this->model->id, $this->game, $this->record, '2026-12-30 11:00:00');
    expect($freshness)->toBe(['context_source_date' => '2026-12-30', 'context_refresh_needed' => false,
        'context_mode' => 'exact_game', 'context_run_ids' => [$run->id]]);
    Http::assertNothingSent();
});

it('keeps fallback freshness until a separately repaired player has committed comparisons', function (): void {
    [$run, $reader] = ($this->contexts)();
    $repair = \App\Models\NhlPregameContextRun::create(['model_run_id' => $this->model->id,
        'action' => 'backfill', 'status' => 'running', 'season_ids' => ['20262027'], 'options' => []]);
    DB::table('nhl_pregame_context_run_games')->insert(['run_id' => $repair->id, 'nhl_game_id' => $this->game->nhl_game_id,
        'game_date' => '2026-12-30', 'sequence' => 1, 'state' => 'processing']);
    DB::table('nhl_player_game_pregame_contexts')->where('nhl_player_id', 100)->update(['run_id' => $repair->id]);
    expect($reader->preparedContextFreshness($this->model->id, $this->game, $this->record,
        '2026-12-30 11:00:00')['context_refresh_needed'])->toBeTrue();
    DB::table('nhl_pregame_context_run_games')->where('run_id', $repair->id)->update([
        'state' => 'complete', 'comparisons_completed_at' => now()]);
    expect($reader->preparedContextFreshness($this->model->id, $this->game, $this->record,
        '2026-12-30 11:00:00')['context_refresh_needed'])->toBeFalse();
});

it('does not certify exact context when the displayed starting goalie is missing', function (): void {
    [$run, $reader] = ($this->contexts)();
    DB::table('nhl_player_game_pregame_contexts')->where('nhl_player_id', 801)->delete();
    expect($reader->preparedContextFreshness($this->model->id, $this->game, $this->record,
        '2026-12-30 11:00:00')['context_refresh_needed'])->toBeTrue();
});

it('maintains the configured production model without an opt in flag', function (): void {
    expect(app(NhlPreparedPredictionInputs::class)->buildEnabled($this->model))->toBeTrue();
});

it('keeps unrelated research maintenance explicit', function (): void {
    $this->model->name = 'Other research';
    expect(app(NhlPreparedPredictionInputs::class)->buildEnabled($this->model))->toBeFalse();
});

it('respects an explicit maintenance pause while keeping saved inputs readable', function (): void {
    ($this->publish)();
    $this->model->run_config = ['prepared_prediction_inputs' => ['build_enabled' => false]];
    expect(app(NhlPreparedPredictionInputs::class)->buildEnabled($this->model))->toBeFalse();
    expect($this->owner->read($this->model, $this->game)['input']['teams']['away']['players'])->toHaveCount(2);
});

it('reads finished inputs without running historical preparation', function (): void {
    ($this->publish)();
    $forecast = $this->owner->read($this->model, $this->game);
    expect($forecast['input']['teams']['away']['players'][100]['buckets'])->toBe($this->input['teams']['away']['players'][100]['buckets']);
});

it('requests urgent pregame work when no finished input exists', function (): void {
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
    Bus::assertDispatched(QueueNhlPreparedPredictionInputsJob::class,
        fn ($job): bool => $job->urgent && $job->gameId === $this->game->nhl_game_id && $job->queue === 'pregame-urgent');
});

it('coalesces repeated prediction demands for the same game', function (): void {
    $this->owner->requestUrgent($this->model, 2026020637);
    $this->owner->requestUrgent($this->model, 2026020637);
    Bus::assertDispatchedTimes(QueueNhlPreparedPredictionInputsJob::class, 1);
});

it('keeps independent games independently urgent', function (): void {
    $this->owner->requestUrgent($this->model, 2026020637);
    $this->owner->requestUrgent($this->model, 2026020638);
    Bus::assertDispatchedTimes(QueueNhlPreparedPredictionInputsJob::class, 2);
});

it('does not alias distinct explicit roster requests', function (): void {
    $this->owner->requestUrgent($this->model, 2026020637, false, ['away' => [100]]);
    $this->owner->requestUrgent($this->model, 2026020637, false, ['away' => [101]]);
    Bus::assertDispatchedTimes(QueueNhlPreparedPredictionInputsJob::class, 2);
});

it('does not treat unpublished parts as ready pregame data', function (): void {
    $id = ($this->publish)();
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['status' => 'running']);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('does not reuse stale final inputs', function (): void {
    $id = ($this->publish)();
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['stale' => true]);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('does not read a frame whose historical population was superseded', function (): void {
    $id = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->reference_id;
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $population)->update(['stale' => true]);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('rejects future source cutoffs even when the target game is later', function (): void {
    $id = ($this->publish)();
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['source_cutoff_at' => '2026-12-30 16:00:00']);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('requires a fresh input assembly after the authoritative starter changes', function (): void {
    ($this->publish)();
    $this->record['starters'][1] = 999;
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('requires a fresh input assembly after selected players change', function (): void {
    ($this->publish)();
    unset($this->record['players'][100]);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(NhlGamePredictionPreparing::class);
});

it('does not manufacture a new lineup identity for evidence timestamp changes', function (): void {
    $first = $this->owner->lineupIdentity($this->record);
    $this->record['lineups'][1]['last_observed_at'] = '2026-12-30T14:59:00Z';
    expect($this->owner->lineupIdentity($this->record))->toBe($first);
});

it('refreshes displayed names without calculating historical inputs', function (): void {
    ($this->publish)();
    $this->record['players'][100]['name'] = 'Corrected display name';
    expect($this->owner->read($this->model, $this->game)['input']['teams']['away']['players'][100]['name'])->toBe('Corrected display name');
});

it('keeps readiness inspection read only when inputs are missing', function (): void {
    expect($this->owner->ready($this->model, $this->game))->toBeFalse();
    Bus::assertNothingDispatched();
});

it('reports completed saved input readiness without dispatching more work', function (): void {
    ($this->publish)();
    Bus::fake();
    expect($this->owner->ready($this->model, $this->game))->toBeTrue();
    Bus::assertNothingDispatched();
});

it('leaves final score probability and confidence calculations in the prediction engine', function (): void {
    ($this->publish)();
    $this->mock(\App\Services\NhlAnticipatedLineupImporter::class)->shouldReceive('publishGeneratedLineups')->once();
    $forecast = app(NhlCustomGameForecast::class)->predict($this->game->nhl_game_id, $this->model->id);
    $expected = app(NhlCustomGamePredictionEngine::class)->predict($this->input);
    expect($forecast['prediction'])->toBe($expected);
});

it('checks prepared readiness without calculating a prediction', function (): void {
    ($this->publish)();
    $this->mock(NhlCustomGamePredictionEngine::class)->shouldNotReceive('predict');
    expect(app(NhlCustomGameForecast::class)->advancePreparation($this->game->nhl_game_id, $this->model->id))->toBeTrue();
});

it('never starts the old preparation loop on a production cache miss', function (): void {
    expect(app(NhlCustomGameForecast::class)->advancePreparation($this->game->nhl_game_id, $this->model->id))->toBeFalse();
    Bus::assertDispatched(QueueNhlPreparedPredictionInputsJob::class);
    Bus::assertNotDispatched(\App\Jobs\PrepareNhlGamePredictionJob::class);
});

it('reserves urgent capacity without increasing the configured projection pool', function (): void {
    expect(config('horizon.defaults.supervisor-pregame-urgent.queue'))->toBe(['pregame-urgent']);
    expect(config('horizon.defaults.supervisor-pregame-urgent.maxProcesses')
        + config('horizon.defaults.supervisor-projections.maxProcesses'))->toBe(25);
});

it('allows urgent promotion despite an existing ordinary preparation delivery', function (): void {
    $ordinary = new BuildNhlPreparedPredictionInputsJob(123);
    $urgent = new BuildNhlPreparedPredictionInputsJob(123, true);
    expect($urgent->uniqueId())->not->toBe($ordinary->uniqueId())
        ->and($urgent->queue)->toBe('pregame-urgent')
        ->and($urgent->middleware()[0]->key)->toBe($ordinary->middleware()[0]->key);
});

it('parks final assembly while the saved population is being built', function (): void {
    $reference = ($this->build)();
    $population = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference, 'status' => 'running']);
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    expect($this->owner->advance($id))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'waiting']);
});

it('does not publish engine inputs backed by superseded historical data', function (): void {
    $population = ($this->build)(['kind' => 'pregame', 'stale' => true]);
    $id = $this->owner->admit($this->model, $this->game, $population);
    $this->owner->advance($id);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'stale' => true, 'status' => 'superseded']);
});

it('does not change the selected production reader when the old feature mode is legacy', function (): void {
    ($this->publish)();
    $this->model->run_config = ['prepared_prediction_inputs' => ['mode' => 'legacy']];
    expect($this->owner->read($this->model, $this->game)['input']['game_id'])->toBe($this->game->nhl_game_id);
});

it('assembles final inputs on the pregame worker without calculating an outcome', function (): void {
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $old)->delete();
    ($this->assembly)([100, 101, 200, 201]);
    $this->mock(NhlCustomGamePredictionEngine::class)->shouldNotReceive('predict');
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    expect($this->owner->advance($id))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'prepared']);
    expect($this->owner->read($this->model, $this->game)['matchup']['away']['form']['xgf_gp'])->toBe(3.0);
});

it('prepares only the newly added player and reuses the other selected players', function (): void {
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    $unchanged = $this->storage->get($old, 'engine_player', 'player:101');
    $this->record['players'][103] = $this->record['players'][100];
    $this->input['teams']['away']['players'][103] = $this->input['teams']['away']['players'][100];
    unset($this->record['players'][100], $this->input['teams']['away']['players'][100]);
    ($this->assembly)([103]);
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    $this->owner->advance($id);
    $saved = $this->owner->read($this->model, $this->game);
    expect(array_keys($saved['input']['teams']['away']['players']))->toBe([101, 103]);
    expect($this->storage->get($id, 'engine_player', 'player:101'))->toBe(array_diff_key($unchanged, ['line_key' => true]));
    expect($saved['input']['teams']['away']['pp_offense_l20'])->toBe(0.4);
});

it('updates a starting goalie without replaying unchanged skaters', function (): void {
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    $this->record['starters'][1] = 803;
    $this->reader->shouldNotReceive('preparedPredictionInput');
    $id = $this->owner->admit($this->model, $this->game, $population, true);
    $this->owner->advance($id);
    expect($this->owner->read($this->model, $this->game)['input']['teams']['away']['starting_goalie_id'])->toBe(803);
});

it('does not read a finished input whose frozen Train reference became stale', function (): void {
    $id = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->reference_id);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $population->reference_id)->update(['stale' => true]);
    expect($this->owner->ready($this->model, $this->game))->toBeFalse();
});

it('reports failed final input preparation instead of waiting forever', function (): void {
    $id = ($this->publish)();
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update([
        'status' => 'failed', 'last_error' => 'Missing compatible Matchup facts',
    ]);
    expect(fn () => $this->owner->read($this->model, $this->game))->toThrow(DomainException::class, 'Retry it in Pregame');
});

it('exposes finished engine coverage after an admin configuration action without work on health GET', function (): void {
    $this->model->update(['name' => 'Sep2026']);
    ($this->publish)();
    $user = \App\Models\User::factory()->create();
    $role = \App\Models\Role::create(['name' => 'Super Admin', 'slug' => 'super-admin', 'level' => 99]);
    $user->roles()->attach($role->id, ['organization_id' => null]);
    $this->actingAs($user)->putJson('/admin/nhl-sat-models/'.$this->model->id.'/prepared-inputs', [
        'build_enabled' => true, 'mode' => 'shadow',
    ])->assertOk()->assertJsonPath('prepared_inputs.engine_complete_games', 1);
    $this->assertDatabaseHas('nhl_model_runs', ['id' => $this->model->id, 'name' => 'Sep2026']);
    Bus::fake();
    $this->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('prepared_inputs.0.engine_complete_games', 1);
    Bus::assertNothingDispatched();
});

it('preserves a released prediction wait without consuming recoveries', function (): void {
    $history = app(\App\Services\NhlGamePredictionHistory::class);
    $id = $history->queueRefresh($this->game->nhl_game_id, ['nhl_game_id' => $this->game->nhl_game_id], 'api');
    $history->claim($id, 1, 'pregame-wait');
    $history->progress($id, 'pregame-wait', 'pregame', 0, null, true);
    Bus::fake();
    $this->travel(301)->seconds();
    $history->recoverActiveGames();
    $history->recoverActiveGames();
    Bus::assertDispatchedTimes(RunNhlGamePredictionJob::class, 1);
    $this->assertDatabaseHas('nhl_game_prediction_run_games', ['id' => $id, 'status' => 'queued', 'recoveries' => 0, 'generation' => 1]);
});

it('builds the operational payload entirely from published Pregame inputs and engine calculations', function (): void {
    $old = ($this->publish)();
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($old)->reference_id;
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $old)->delete();
    ($this->assembly)([100, 101, 200, 201]);
    $id = $this->owner->admit($this->model, $this->game, $population);
    $this->owner->advance($id);
    $this->mock(\App\Services\NhlGoalieProjectionRefresh::class)->shouldNotReceive('snapshot', 'goalie');
    DB::enableQueryLog();
    $this->mock(\App\Services\NhlAnticipatedLineupImporter::class)->shouldReceive('publishGeneratedLineups')->once();
    $payload = app(\App\Services\NhlGamePredictionPayload::class)->build($this->game->nhl_game_id, ['sat_model_run_id' => $this->model->id]);
    $expected = app(NhlCustomGamePredictionEngine::class)->predict($this->input);
    expect($payload['prediction_available'])->toBeTrue();
    expect($payload['prediction']['home_win_probability'])->toBe($expected['home_win_probability']);
    expect($payload['prediction']['days_away'])->toBe(0);
    expect($payload['matchup']['away']['form']['xgf_gp'])->toBe(3.0);
    expect($payload['goalies']['away']['nhl_player_id'])->toBe(801);
    foreach (DB::getQueryLog() as $query) {
        expect($query['query'])->not->toContain('nhl_shot_attempts_facts', 'nhl_game_summaries', 'nhl_player_game_strength_summaries');
    }
    DB::disableQueryLog();
});


it('reads identical finished prediction inputs regardless of optional trend work state', function (string $status): void {
    ($this->publish)();
    $before = $this->owner->read($this->model, $this->game, false, [], null, false);
    DB::table(\App\Services\NhlPlayerPregameTrends::TABLE)->insert([
        'nhl_game_id' => $this->game->nhl_game_id, 'nhl_player_id' => 100, 'team_id' => 1, 'player_name' => 'Player 100',
        'source_cutoff_at' => '2026-12-30 11:00:00', 'version' => \App\Services\NhlPlayerPregameTrends::VERSION,
        'cohort_hash' => str_repeat('a', 64), 'admitted_at' => now(), 'queued_at' => now(), 'status' => $status,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->mock(\App\Services\NhlPlayerPregameTrends::class)->shouldNotReceive('available', 'calculate', 'requestGame', 'notify');
    $after = $this->owner->read($this->model, $this->game, false, [], null, false);
    expect($after['input'])->toBe($before['input'])->and($after['source_fingerprint'])->toBe($before['source_fingerprint']);
})->with(['queued', 'running', 'partial', 'failed']);

it('reads finished prediction inputs with the entire optional trend table absent', function (): void {
    ($this->publish)();
    \Illuminate\Support\Facades\Schema::drop(\App\Services\NhlPlayerPregameTrends::TABLE);
    $this->mock(\App\Services\NhlPlayerPregameTrends::class)->shouldNotReceive('available', 'calculate', 'requestGame', 'notify');
    expect($this->owner->ready($this->model, $this->game))->toBeTrue();
});

it('keeps optional trend metrics outside mandatory context shape and version', function (): void {
    $builder = app(\App\Services\NhlPregameContextBuilder::class);
    expect(\App\Services\NhlPregameContextBuilder::VERSION)->toBe('pregame_context_v2')
        ->and(json_encode($builder->storedMetricShape(true, []), JSON_THROW_ON_ERROR))->not->toContain('share_pct', 'player_trends');
});
