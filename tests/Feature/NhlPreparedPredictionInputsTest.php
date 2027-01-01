<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPreparedPredictionInputsJob;
use App\Jobs\QueueNhlPreparedPredictionInputsJob;
use App\Models\NhlModelRun;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlCustomGamePredictionEngine;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPreparedPredictionContract;
use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlPreparedPredictionStorage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-29 12:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array']);
    Cache::flush();
    $this->withoutVite();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->model = NhlModelRun::create(['run_key' => 'prepared-fixture', 'name' => 'Sep2026',
        'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'sat_v1',
        'status' => 'complete', 'train_season_ids' => ['20242025'], 'target_season_id' => '20252026']);
    $this->storage = app(NhlPreparedPredictionStorage::class);
    $this->inputs = app(NhlPreparedPredictionInputs::class);
    $this->contract = new NhlPreparedPredictionContract();
    $this->sequence = 0;
    $this->build = function (array $extra = []): int {
        $number = ++$this->sequence;

        return (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->insertGetId([
            'model_run_id' => $this->model->id, 'kind' => 'reference',
            'scope_key' => hash('sha256', 'scope:'.$number), 'definition_hash' => $this->inputs->definition($this->model),
            'source_signature' => hash('sha256', '[]'), 'source_cutoff_at' => '2025-09-01 00:00:00',
            'season_id' => '20242025', 'status' => 'queued', 'phase' => 'queued',
            'created_at' => now(), 'updated_at' => now(), ...$extra,
        ]);
    };
    $this->game = function (int $id = 2025020001, string $date = '2025-10-01'): object {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20252026',
            'game_type' => 2, 'game_state' => 'OFF', 'game_date' => $date,
            'start_time_utc' => $date.' 23:00:00', 'game_dow' => 'Wed', 'game_month' => 'Oct',
            'away_team_id' => 1, 'home_team_id' => 2, 'away_team_abbrev' => 'BUF', 'home_team_abbrev' => 'COL',
            'away_team_score' => 2, 'home_team_score' => 3]);

        return DB::table('nhl_games')->where('nhl_game_id', $id)->first();
    };
    $this->abandoned = function (array $extra = [], array $delivery = []): int {
        return ($this->build)(['updated_at' => now()->subMinutes(10), ...$extra,
            'metadata' => json_encode(['urgent' => true, 'delivery' => $delivery], JSON_THROW_ON_ERROR)]);
    };
    $this->enable = function (string $mode = 'legacy'): void {
        $this->model->update(['run_config' => ['prepared_prediction_inputs' => ['build_enabled' => true, 'mode' => $mode]]]);
    };
    $this->admin = function (): User {
        $user = User::factory()->create();
        $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
        $user->roles()->attach($role->id, ['organization_id' => null]);

        return $user;
    };
    $this->url = fn (): string => '/admin/nhl-sat-models/'.$this->model->id.'/prepared-inputs';
    $this->shadow = function (array $candidate): array {
        $game = ($this->game)();
        $reference = ($this->build)(['status' => 'prepared', 'checkpoint' => '[]']);
        $population = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference, 'status' => 'prepared',
            'season_id' => '20252026', 'source_cutoff_at' => '2025-10-01 00:00:00', 'checkpoint' => '[]']);
        $reader = $this->mock(NhlCustomGamePredictionInputs::class);
        $reader->shouldReceive('anticipatedParticipants')->andReturn(['players' => [100 => [], 101 => [], 200 => [], 201 => []],
            'starters' => [1 => 801, 2 => 802]]);
        $reader->shouldReceive('preparedContextBoundary')->andReturn('2025-10-01 23:00:00');
        $reader->shouldReceive('restoreCheckpointState');
        $reader->shouldReceive('preparedPredictionInput')->andReturn($candidate)->byDefault();
        $reader->shouldReceive('metadata')->andReturn([]);
        $reader->shouldNotReceive('advanceQueuedForecast');

        return [$game, $reference, $population];
    };
    $this->fact = function (object $game): int {
        $play = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $game->nhl_game_id, 'nhl_event_id' => '75',
            'period' => 1, 'type_desc_key' => 'shot-on-goal']);

        return (int) DB::table('nhl_shot_attempts_facts')->insertGetId(['play_by_play_id' => $play,
            'nhl_game_id' => $game->nhl_game_id, 'nhl_event_id' => '75', 'attempt_result' => 'shot',
            'strength' => 'EV', 'strength_bucket' => 'EV', 'period' => 1, 'team_id' => 1, 'shooter_player_id' => 101]);
    };
    $this->baseline = function (object $game): int {
        $id = ($this->build)();
        $this->inputs->gameFacts($id, [$game], ['keys' => [], 'feature_config' => []],
            fn (): array => [$game->nhl_game_id => ['valid' => true]]);

        return $id;
    };
    $this->source = fn (int $id): object => DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $id)->first();
    $this->historyWriter = function (array $recent): NhlCustomGamePredictionInputs {
        $reader = Mockery::mock(NhlCustomGamePredictionInputs::class);
        $reader->shouldReceive('durablePlayerState')->with(101)->andReturn(['seasons' => [], 'recent' => $recent]);
        $reader->shouldReceive('durableAllowance')->andReturn(['values' => [], 'sources' => []]);
        $reader->shouldReceive('durableGlobalState')->andReturn(['teamSeason' => ['20252026' => [1 => ['own_opps' => 5]]],
            'teamRecent' => [1 => [['opponent' => 2]]], 'pkDefenseSeasons' => [], 'metadata' => ['latest_result_date' => '2025-10-01']]);

        return $reader;
    };
    $this->fixture = ['game_id' => 2025020001, 'source_cutoff_at' => '2025-10-01 23:00:00',
        'retained_bucket_keys' => ['B'], 'league_usage_seconds' => ['EV' => 600.0, 'PP' => 60.0, 'PK' => 60.0],
        'league_pk_probability' => 0.8, 'teams' => []];
    foreach (['away' => 1, 'home' => 2] as $venue => $team) {
        $side = ['id' => $team, 'abbrev' => $venue === 'away' ? 'BUF' : 'COL',
            'lineup_source' => 'historical_participants',
            'starting_goalie_id' => $team + 800, 'goalie_confidence_buckets' => [], 'team_metrics' => [],
            'train_opportunity_share' => 0.5, 'pk_opportunities_l10' => 3.0, 'pp_offense_l20' => 0.8,
            'pp_allowed_l5' => 0.6, 'pk_probability' => 0.8,
            'schedule' => ['back_to_back' => false, 'games_including_target_last_7_days' => 3], 'players' => []];
        foreach (['F', 'D'] as $index => $role) {
            $player = ['name' => 'Fixture '.($team * 100 + $index), 'role' => $role, 'confidence_score' => 55,
                'usage' => ['EV' => 600.0, 'PP' => 60.0, 'PK' => 60.0],
                'complete' => ['EV' => true, 'PP' => true, 'PK' => true], 'buckets' => [], 'history' => []];
            foreach (['EV' => 12.0, 'PP' => 24.0, 'PK' => 5.0] as $strength => $rate) {
                $player['buckets'][$strength]['B'] = ['sat_per_60' => $rate, 'defense_allowance' => 1.0,
                    'defense_reference' => 1.0, 'sog_probability' => 0.5, 'goal_probability' => 0.1];
            }
            $side['players'][$team * 100 + $index] = $player;
        }
        $this->fixture['teams'][$venue] = $side;
    }
});

it('keeps operational preparation disabled by default', function (): void {
    expect($this->inputs->enabled($this->model))->toBeFalse();
    expect($this->inputs->request($this->model, ($this->game)()))->toBeNull();
    Bus::assertNothingDispatched();
});

it('does not interpret shadow mode as operational cutover', function (): void {
    ($this->enable)('shadow');
    expect($this->inputs->enabled($this->model))->toBeFalse();
});

it('does not invalidate statistical identity when controls change', function (): void {
    $before = $this->inputs->definition($this->model);
    ($this->enable)('shadow');
    expect($this->inputs->definition($this->model))->toBe($before);
});

it('invalidates statistical identity after Train membership changes', function (): void {
    $before = $this->inputs->definition($this->model);
    $this->model->update(['train_season_ids' => ['20232024', '20242025']]);
    expect($this->inputs->definition($this->model))->not->toBe($before);
});

it('admits the same frozen sources only once', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $first = $this->inputs->request($this->model, $game);
    expect($this->inputs->request($this->model, $game))->toBe($first);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->count())->toBe(2);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'game_manifest')->count())->toBe(1);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class);
});

it('refuses a target inside the Train season', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $game->season_id = '20242025';
    expect($this->inputs->request($this->model, $game))->toBeNull();
    Bus::assertNothingDispatched();
});

it('freezes a past target before its own result', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $id = $this->inputs->request($this->model, $game);
    expect(CarbonImmutable::parse(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->source_cutoff_at)
        ->equalTo(CarbonImmutable::parse($game->start_time_utc)))->toBeTrue();
});

it('coalesces unchanged future game populations', function (): void {
    ($this->enable)();
    $first = ($this->game)(2025020001, '2026-12-30');
    $second = ($this->game)(2025020002, '2026-12-31');
    expect($this->inputs->request($this->model, $first))->toBe($this->inputs->request($this->model, $second));
});

it('does not alias a later frozen cutoff onto an earlier historical target', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $later = $this->inputs->request($this->model, $game, '2025-10-01 20:00:00');
    $earlier = $this->inputs->request($this->model, $game, '2025-10-01 18:00:00');
    expect($earlier)->not->toBe($later);
    expect(CarbonImmutable::parse(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($earlier)->source_cutoff_at)
        ->equalTo(CarbonImmutable::parse('2025-10-01 18:00:00')))->toBeTrue();
});

it('stores and restores nullable zero and floating inputs without cache', function (): void {
    $id = ($this->build)();
    $value = ['none' => null, 'zero' => 0, 'float' => 0.0, 'name' => 'Alexis Lafrenière'];
    $this->storage->put($id, 'game_facts', 'fixture', $value);
    Cache::flush();
    expect($this->storage->get($id, 'game_facts', 'fixture'))->toBe($value);
});

it('shares identical components across independent games', function (): void {
    $first = ($this->build)();
    $second = ($this->build)();
    $this->storage->put($first, 'game_facts', 'one', ['sat' => 15]);
    $this->storage->put($second, 'game_facts', 'two', ['sat' => 15]);
    expect(DB::table(NhlPreparedPredictionStorage::COMPONENTS)->count())->toBe(1)
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->count())->toBe(2);
});

it('restores multi part histories in order', function (): void {
    $id = ($this->build)();
    $value = ['history' => str_repeat('bucket', 50000)];
    $this->storage->put($id, 'game_facts', 'large', $value);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->count())->toBeGreaterThan(1)
        ->and($this->storage->get($id, 'game_facts', 'large'))->toBe($value);
});

it('rejects corrupt content instead of supplying zeros', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'game_facts', 'bad', ['sat' => 5]);
    DB::table(NhlPreparedPredictionStorage::COMPONENTS)->update(['payload' => '{"sat":0}']);
    expect(fn () => $this->storage->get($id, 'game_facts', 'bad'))->toThrow(DomainException::class);
});

it('rejects missing components explicitly', function (): void {
    expect(fn () => $this->storage->get(($this->build)(), 'game_facts', 'absent'))->toThrow(DomainException::class);
});

it('rejects a history whose first part disappeared', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'game_facts', 'large', str_repeat('x', 300000));
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('part', 0)->delete();
    expect(fn () => $this->storage->get($id, 'game_facts', 'large'))->toThrow(DomainException::class);
});

it('restores only selected player components plus global references', function (): void {
    $id = ($this->build)();
    $paths = $this->storage->checkpoint($id, ['train' => [101 => ['sat' => 15], 102 => ['sat' => 20]],
        'league' => ['EV' => ['seconds' => 3600]], 'seasons' => ['20252026' => [101 => ['games' => 2], 102 => ['games' => 4]]]]);
    $state = $this->storage->state($id, $paths, [101]);
    expect($state['train'])->toBe([101 => ['sat' => 15]])
        ->and($state['seasons']['20252026'])->toBe([101 => ['games' => 2]])
        ->and($state['league']['EV']['seconds'])->toBe(3600);
});

it('does not duplicate unchanged checkpoint content', function (): void {
    $id = ($this->build)();
    $state = ['train' => [101 => ['sat' => 15]], 'recent' => []];
    $this->storage->checkpoint($id, $state);
    $hashes = DB::table(NhlPreparedPredictionStorage::COMPONENTS)->pluck('hash')->all();
    $paths = $this->storage->checkpoint($id, $state);
    expect(DB::table(NhlPreparedPredictionStorage::COMPONENTS)->pluck('hash')->all())->toBe($hashes)
        ->and($this->storage->state($id, $paths))->toBe($state);
});

it('omits replay lists and unrelated team windows from operational reads', function (): void {
    $id = ($this->build)();
    $paths = $this->storage->checkpoint($id, ['forecastWork' => ['history' => [['nhl_game_id' => 1]], 'defense' => ['rates' => []]],
        'teamRecent' => [1 => [['opponent' => 2]], 3 => [['opponent' => 4]]], 'pastAllowances' => [1 => ['unused']]]);
    $state = $this->storage->state($id, $paths, [101], [1, 2]);
    expect($state['forecastWork'])->toBe(['defense' => ['rates' => []]])
        ->and($state['teamRecent'])->toBe([1 => [['opponent' => 2]]])->and($state)->not->toHaveKey('pastAllowances');
});

it('retains content still owned by another checkpoint', function (): void {
    $first = ($this->build)();
    $second = ($this->build)();
    $this->storage->checkpoint($first, ['train' => [101 => ['sat' => 15]]]);
    $paths = $this->storage->checkpoint($second, ['train' => [101 => ['sat' => 15]]]);
    $this->storage->checkpoint($first, ['train' => [101 => ['sat' => 16]]]);
    expect($this->storage->state($second, $paths)['train'][101]['sat'])->toBe(15);
});

it('removes obsolete checkpoint pieces without deleting published history', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'player_history', 'player:101', ['sat' => 15]);
    $this->storage->checkpoint($id, ['train' => [101 => ['sat' => 15], 102 => ['sat' => 20]]]);
    $paths = $this->storage->checkpoint($id, ['train' => [101 => ['sat' => 16]]]);
    expect($this->storage->state($id, $paths)['train'])->toBe([101 => ['sat' => 16]])
        ->and($this->storage->get($id, 'player_history', 'player:101'))->toBe(['sat' => 15]);
});

it('does not expose unpublished player boundaries', function (): void {
    $reference = ($this->build)(['status' => 'prepared']);
    $pending = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference]);
    $this->storage->put($pending, 'player_history', 'p', ['recent' => ['unpublished']], 101, '2025-10-01 00:00:00');
    expect($this->inputs->playerHistory($reference, 101, '2025-10-02 00:00:00'))->toBeNull();
});

it('chooses the latest personal history strictly before cutoff', function (): void {
    $reference = ($this->build)(['status' => 'prepared']);
    $owner = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference, 'status' => 'prepared']);
    $this->storage->put($owner, 'player_history', 'prior', ['recent' => [1]], 101, '2025-10-01 00:00:00', 1);
    $this->storage->put($owner, 'player_history', 'target', ['recent' => [2]], 101, '2025-10-02 00:00:00', 2);
    $this->inputs->primePlayerHistories($reference, [101 => '2025-10-02 00:00:00']);
    expect($this->inputs->playerHistory($reference, 101, '2025-10-02 00:00:00'))->toBe(['recent' => [1]]);
});

it('rejects later same timestamp games when restoring a shared prefix', function (): void {
    $reference = ($this->build)(['status' => 'prepared']);
    $owner = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference, 'status' => 'prepared']);
    $this->storage->put($owner, 'player_history', 'one', ['recent' => [1]], 101, '2025-10-01 00:00:00', 1);
    $this->storage->put($owner, 'player_history', 'two', ['recent' => [2]], 101, '2025-10-01 00:00:00', 2);
    $at = '2025-10-01 00:00:00.000001';
    $this->inputs->primePlayerHistories($reference, [101 => $at], 1);
    expect($this->inputs->playerHistory($reference, 101, $at))->toBe(['recent' => [1]]);
});

it('excludes stale personal histories', function (): void {
    $reference = ($this->build)(['status' => 'prepared', 'stale' => true]);
    $this->storage->put($reference, 'player_history', 'prior', ['recent' => [1]], 101, '2025-01-01 00:00:00');
    expect($this->inputs->playerHistory($reference, 101, '2025-10-01 00:00:00'))->toBeNull();
});

it('does not borrow personal histories from another model reference', function (): void {
    $first = ($this->build)(['status' => 'prepared']);
    $second = ($this->build)(['status' => 'prepared']);
    $this->storage->put($first, 'player_history', 'prior', ['recent' => [1]], 101, '2025-01-01 00:00:00');
    expect($this->inputs->playerHistory($second, 101, '2025-10-01 00:00:00'))->toBeNull();
});

it('invalidates future populations after a source correction', function (): void {
    $game = ($this->game)();
    $past = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-09-01 00:00:00']);
    $future = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01 00:00:00']);
    $this->inputs->sourcesChanged((int) $game->nhl_game_id);
    $this->inputs->sourceReady((int) $game->nhl_game_id, '20252026');
    expect((bool) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($past)->stale)->toBeFalse()
        ->and((bool) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($future)->stale)->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::SOURCES, ['nhl_game_id' => $game->nhl_game_id]);
    Bus::assertNothingDispatched();
});

it('does not stale a frozen Train reference for a Test correction', function (): void {
    $reference = ($this->build)(['status' => 'prepared']);
    $game = ($this->game)();
    $this->inputs->sourcesChanged((int) $game->nhl_game_id);
    $this->inputs->sourceReady((int) $game->nhl_game_id, '20252026');
    expect((bool) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($reference)->stale)->toBeFalse();
});

it('does not dispatch source maintenance for disabled models', function (): void {
    $this->inputs->sourceReady(2025020001, '20252026');
    Bus::assertNothingDispatched();
});

it('dispatches admission after verified source publication for enabled models', function (): void {
    ($this->enable)();
    ($this->game)();
    $this->inputs->sourceReady(2025020001, '20252026');
    Bus::assertDispatched(QueueNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->modelId === $this->model->id);
});

it('finishes stale deliveries without reading history', function (): void {
    ($this->enable)();
    $id = ($this->build)(['stale' => true]);
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldNotReceive('advanceQueuedForecast');
    expect($this->inputs->advance($id))->toBeTrue();
});

it('parks a population until its reference publishes without polling it', function (): void {
    ($this->enable)();
    $reference = ($this->build)();
    $id = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference,
        'source_cutoff_at' => '2025-10-01 00:00:00', 'season_id' => '20252026']);
    expect($this->inputs->advance($id))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'waiting']);
    Bus::assertNothingDispatched();
});

it('records a failed prerequisite rather than repeatedly delivering the child', function (): void {
    ($this->enable)();
    $reference = ($this->build)(['status' => 'failed']);
    $id = ($this->build)(['kind' => 'pregame', 'reference_id' => $reference,
        'source_cutoff_at' => '2025-10-01 00:00:00', 'season_id' => '20252026']);
    expect($this->inputs->advance($id))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'failed']);
});

it('fails clearly when a model reference is unavailable without starting historical work', function (): void {
    expect(fn () => $this->inputs->forecast($this->model, ($this->game)()))->toThrow(DomainException::class, 'no compatible prepared Train reference');
    Bus::assertNothingDispatched();
});

it('keeps preparation locks local to separate build identities', function (): void {
    $one = new BuildNhlPreparedPredictionInputsJob(1);
    $two = new BuildNhlPreparedPredictionInputsJob(2);
    expect($one->uniqueId())->not->toBe($two->uniqueId())
        ->and($one->middleware()[0]->key)->not->toBe($two->middleware()[0]->key)
        ->and($one->queue)->toBe('projections');
});

it('blocks guests from prepared input controls', function (): void {
    $this->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy'])->assertUnauthorized();
});

it('blocks ordinary users from prepared input controls', function (): void {
    $this->actingAs(User::factory()->create())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy'])->assertForbidden();
});

it('persists admin controls and exposes them through the health read without starting work on GET', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'shadow'])
        ->assertOk()->assertJsonPath('prepared_inputs.mode', 'shadow')->assertJsonPath('prepared_inputs.build_enabled', true);
    expect(data_get($this->model->fresh()->run_config, 'prepared_prediction_inputs.mode'))->toBe('shadow');
    $this->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('prepared_inputs.0.mode', 'shadow')->assertJsonPath('prepared_inputs.0.build_enabled', true);
    Bus::assertNothingDispatched();
});

it('requires an explicit mode on control writes', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('mode');
});

it('rejects invented reader modes', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'automatic'])->assertUnprocessable();
});

it('rejects a missing model without changing another model', function (): void {
    $this->actingAs(($this->admin)())->putJson('/admin/nhl-sat-models/999999/prepared-inputs', ['build_enabled' => true, 'mode' => 'legacy'])->assertNotFound();
    expect(data_get($this->model->fresh()->run_config, 'prepared_prediction_inputs'))->toBeNull();
});

it('rejects controls for another model family', function (): void {
    $this->model->update(['model_family' => 'goalie']);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy'])->assertNotFound();
});

it('refuses prepared cutover without numerical proof', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'prepared'])
        ->assertUnprocessable()->assertJsonValidationErrors('mode');
    expect($this->inputs->enabled($this->model->fresh()))->toBeFalse();
});

it('pauses unfinished preparation without clearing saved content', function (): void {
    ($this->enable)();
    $id = ($this->build)(['status' => 'running']);
    $this->storage->put($id, 'game_facts', 'prior', ['sat' => 5]);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => false, 'mode' => 'legacy'])->assertOk();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'paused']);
    expect($this->storage->get($id, 'game_facts', 'prior'))->toBe(['sat' => 5]);
});

it('resumes paused work but does not silently retry terminal failures', function (): void {
    $paused = ($this->build)(['status' => 'paused']);
    $failed = ($this->build)(['status' => 'failed']);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy'])->assertOk();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $paused, 'status' => 'queued']);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $failed, 'status' => 'failed']);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->buildId === $paused);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->buildId === $failed);
});

it('retries failed current builds only on explicit retry', function (): void {
    $id = ($this->build)(['status' => 'failed', 'last_error' => 'interrupted']);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy', 'retry' => true])->assertOk();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'queued', 'last_error' => null]);
});

it('does not resume outdated failed work', function (): void {
    $id = ($this->build)(['status' => 'failed', 'stale' => true]);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy', 'retry' => true])->assertOk();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'failed']);
    Bus::assertNothingDispatched();
});

it('reports unknown counts rather than zero when the schema is unavailable', function (): void {
    app()->forgetScopedInstances();
    \Illuminate\Support\Facades\Schema::shouldReceive('hasTable')->with(NhlPreparedPredictionStorage::BUILDS)->andReturn(false);
    $summary = app(NhlPreparedPredictionInputs::class)->summary($this->model);
    expect($summary['available'])->toBeFalse()->and($summary['complete_games'])->toBeNull();
});

it('preserves all forecast outcomes across a durable round trip and cache clear', function (): void {
    $before = app(NhlCustomGamePredictionEngine::class)->predict($this->fixture);
    $id = ($this->build)();
    $this->storage->put($id, 'game_facts', 'input', $this->fixture);
    Cache::flush();
    $after = app(NhlCustomGamePredictionEngine::class)->predict($this->storage->get($id, 'game_facts', 'input'));
    expect($after)->toBe($before);
});

it('includes goalie identity and each strength conversion in numerical comparison', function (): void {
    $contract = $this->contract->values($this->fixture);
    expect($contract['teams']['away']['starting_goalie_id'])->toBe(801)
        ->and($contract['teams']['away']['players'][100]['buckets'])->toHaveKeys(['EV', 'PP', 'PK']);
});

it('detects a changed penalty kill goal probability before outcome rounding', function (): void {
    $other = $this->fixture;
    $other['teams']['away']['players'][100]['buckets']['PK']['B']['goal_probability'] += 0.000001;
    $result = $this->contract->compare($this->contract->values($this->fixture), $this->contract->values($other));
    expect($result['matches'])->toBeFalse()->and($result['mismatch_count'])->toBe(1);
});

it('distinguishes missing personal inputs from a legitimate zero', function (): void {
    expect($this->contract->compare(['value' => 0], [])['matches'])->toBeFalse()
        ->and($this->contract->compare(['value' => null], ['value' => 0])['matches'])->toBeFalse();
});

it('accepts only floating representation noise in comparisons', function (): void {
    expect($this->contract->compare(['value' => 0.3], ['value' => 0.1 + 0.2])['matches'])->toBeTrue()
        ->and($this->contract->compare(['value' => 0.3], ['value' => 0.30001])['matches'])->toBeFalse();
});

it('bounds mismatch examples without hiding the total', function (): void {
    $result = $this->contract->compare(array_fill(0, 40, 1), array_fill(0, 40, 2));
    expect($result['mismatch_count'])->toBe(40)->and($result['examples'])->toHaveCount(30);
});

it('compares public probability and confidence as well as expected goals', function (): void {
    $before = app(NhlCustomGamePredictionEngine::class)->predict($this->fixture);
    $after = $before;
    $after['home_win_probability'] = 0.99;
    expect($this->contract->compare($this->contract->outcomes($before), $this->contract->outcomes($after))['matches'])->toBeFalse();
});

it('ignores only context provenance during outcome comparison', function (): void {
    $a = ['teams' => ['away' => ['context_id' => 1, 'source_cutoff_at' => 'prior', 'goals' => 2.1]]];
    $b = ['teams' => ['away' => ['context_id' => 2, 'source_cutoff_at' => 'prepared', 'goals' => 2.1]]];
    expect($this->contract->outcomes($a))->toBe($this->contract->outcomes($b));
});

it('records matched numerical proof without altering the original forecast', function (): void {
    [$game, $reference, $population] = ($this->shadow)($this->fixture);
    $baseline = ['input' => $this->fixture, 'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)];
    $original = $baseline;
    $this->inputs->compare($this->model, $game, $baseline, true);
    $proof = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($reference)->metadata, true)['parity'];
    expect($baseline)->toBe($original)->and($proof['games'])->toBe([(int) $game->nhl_game_id])
        ->and($proof['failures'])->toBe(0)->and($proof['evidence'][$game->nhl_game_id]['population_id'])->toBe($population);
    Bus::assertNothingDispatched();
});

it('does not count repeat comparisons of one game as additional validation games', function (): void {
    [$game, $reference] = ($this->shadow)($this->fixture);
    $baseline = ['input' => $this->fixture, 'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)];
    $this->inputs->compare($this->model, $game, $baseline, true);
    $this->inputs->compare($this->model, $game, $baseline, true);
    $proof = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($reference)->metadata, true)['parity'];
    expect($proof['games'])->toHaveCount(1);
});

it('records changed inputs even if the displayed score would round the same', function (): void {
    $candidate = $this->fixture;
    $candidate['teams']['away']['players'][100]['buckets']['EV']['B']['sat_per_60'] += 0.00001;
    [$game, $reference] = ($this->shadow)($candidate);
    $this->inputs->compare($this->model, $game, ['input' => $this->fixture,
        'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)], true);
    $proof = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($reference)->metadata, true)['parity'];
    expect($proof['games'])->toBe([])->and($proof['failures'])->toBe(1)
        ->and($proof['examples'][0]['input']['matches'])->toBeFalse();
});

it('invalidates measured proof when its population becomes stale', function (): void {
    [$game, $reference, $population] = ($this->shadow)($this->fixture);
    $this->inputs->compare($this->model, $game, ['input' => $this->fixture,
        'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)], true);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $population)->update(['stale' => true]);
    expect($this->inputs->summary($this->model)['parity']['games'])->toBe([]);
    expect(fn () => $this->inputs->configure($this->model, true, 'prepared'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('allows pilot cutover only after every imported completed Test game has matching proof', function (): void {
    [$game] = ($this->shadow)($this->fixture);
    $this->inputs->compare($this->model, $game, ['input' => $this->fixture,
        'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)], true);
    $this->inputs->configure($this->model, true, 'prepared');
    expect($this->inputs->enabled($this->model->fresh()))->toBeTrue();
});

it('does not accept a partial Test season comparison as full parity', function (): void {
    [$game] = ($this->shadow)($this->fixture);
    ($this->game)(2025020002, '2025-10-02');
    $this->inputs->compare($this->model, $game, ['input' => $this->fixture,
        'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)], true);
    expect(fn () => $this->inputs->configure($this->model, true, 'prepared'))
        ->toThrow(\Illuminate\Validation\ValidationException::class);
});

it('does not count a fully published population as complete without required team forms', function (): void {
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'status' => 'prepared']);
    $this->storage->put($id, 'game_manifest', 'game:'.$game->nhl_game_id, ['game_id' => $game->nhl_game_id], (int) $game->nhl_game_id);
    expect($this->inputs->summary($this->model)['complete_games'])->toBe(0);
});

it('blocks guests from the prepared health read', function (): void {
    $this->getJson('/admin/nhl-sat-models/pregame/health')->assertUnauthorized();
});

it('blocks ordinary users from the prepared health read', function (): void {
    $this->actingAs(User::factory()->create())->getJson('/admin/nhl-sat-models/pregame/health')->assertForbidden();
});

it('fingerprints durable publications without scanning historical summary or shot tables', function (): void {
    ($this->enable)('prepared');
    $game = ($this->game)();
    DB::enableQueryLog();
    try {
        $evidence = app(\App\Services\NhlCustomGameForecast::class)->resultEvidence($this->model, $game, bounded: true);
        $queries = implode('\n', array_column(DB::getQueryLog(), 'query'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect($evidence['version'])->toBe('prepared_publications_v1')->and($evidence['reference'])->toBeNull()
        ->and($queries)->not->toContain('nhl_game_summaries')->not->toContain('nhl_shot_attempts_facts')
        ->not->toContain('nhl_unit_shifts');
    Bus::assertNothingDispatched();
});

it('archives rolling windows as shared appearance identities', function (): void {
    $id = ($this->build)(['status' => 'prepared']);
    $game = ($this->game)();
    $appearance = ['game_id' => 1, 'counts' => ['EV' => ['B' => ['sat' => 15]]]];
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)([$appearance]), $game, [101]);
    $saved = $this->storage->get($id, 'player_history', 'player:101:'.$game->nhl_game_id);
    expect($saved)->toHaveKey('recent_components')->not->toHaveKey('recent')
        ->and($saved['recent_components'][0])->toHaveKeys(['build_id', 'role', 'slot']);
});

it('does not copy a prior appearances bucket maps into the next rolling window', function (): void {
    $id = ($this->build)(['status' => 'prepared']);
    $first = ($this->game)();
    $second = ($this->game)(2025020002, '2025-10-02');
    $one = ['game_id' => 1, 'counts' => ['EV' => ['B' => ['sat' => 15]]]];
    $two = ['game_id' => 2, 'counts' => ['EV' => ['B' => ['sat' => 12]]]];
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)([$one]), $first, [101]);
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)([$one, $two]), $second, [101]);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'appearance')->count())->toBe(2);
});

it('reconstructs the original rolling window from shared appearance records', function (): void {
    $id = ($this->build)(['status' => 'prepared']);
    $game = ($this->game)();
    $recent = [['game_id' => 1, 'counts' => ['EV' => ['B' => ['sat' => 15]]]], ['game_id' => 2, 'seconds' => ['EV' => 900.0]]];
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)($recent), $game, [101]);
    Cache::flush();
    expect($this->inputs->playerHistory($id, 101, '2025-10-02 00:00:00')['recent'])->toBe($recent);
});

it('shares unchanged team parts across chronological global boundaries', function (): void {
    $id = ($this->build)(['status' => 'prepared']);
    $first = ($this->game)();
    $second = ($this->game)(2025020002, '2025-10-02');
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)([]), $first, [101]);
    $before = DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'global_part')->count();
    $this->inputs->saveHistoryBoundary($id, ($this->historyWriter)([]), $second, [101]);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'global_part')->count())->toBe($before);
});

it('queues explicit full Test preparation through a worker rather than doing it in HTTP', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy', 'prepare_test' => true])->assertOk();
    Bus::assertDispatched(QueueNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->prepareTest && $job->modelId === $this->model->id);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->count())->toBe(0);
});

it('rejects full Test preparation while preparation is paused', function (): void {
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => false, 'mode' => 'legacy', 'prepare_test' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('prepare_test');
    Bus::assertNothingDispatched();
});

it('rejects full Test preparation on a prediction season only model', function (): void {
    $this->model->update(['target_season_id' => null]);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy', 'prepare_test' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('prepare_test');
});

it('defers Test target admission until the shared prefix has published', function (): void {
    ($this->enable)();
    ($this->game)();
    $this->inputs->requestTestSeason($this->model);
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('kind', 'pregame')->first();
    expect(json_decode($population->metadata, true)['test_admission']['cursor'])->toBe(0)
        ->and($population->status)->toBe('queued');
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->count())->toBe(2);
});

it('exposes worker admission progress through the health read after an explicit Test request', function (): void {
    ($this->game)();
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy', 'prepare_test' => true])->assertOk();
    (new QueueNhlPreparedPredictionInputsJob((int) $this->model->id, null, null, true))->handle($this->inputs);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->where('kind', 'pregame')->count())->toBe(1);
    $this->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('prepared_inputs.0.test_admission.complete', false)
        ->assertJsonPath('prepared_inputs.0.test_admission.status', 'queued')
        ->assertJsonPath('prepared_inputs.0.requested_games', 1);
});

it('keeps same day results outside the season oracle comparison boundary', function (): void {
    [$game] = ($this->shadow)($this->fixture);
    app(NhlCustomGamePredictionInputs::class)->shouldReceive('preparedPredictionInput')
        ->withArgs(fn ($target, $record, $at, $reference, $prepared, $historical): bool => $historical === '2025-10-01 04:00:00')
        ->once()->andReturn($this->fixture);
    $this->inputs->forecast($this->model, $game, true, [], true);
});

it('records candidate calculation failures without failing the established forecast', function (): void {
    [$game, $reference] = ($this->shadow)($this->fixture);
    app(NhlCustomGamePredictionInputs::class)->shouldReceive('preparedPredictionInput')->once()
        ->andThrow(new DomainException('Missing compatible historical component.'));
    $baseline = ['input' => $this->fixture, 'prediction' => app(NhlCustomGamePredictionEngine::class)->predict($this->fixture)];
    $this->inputs->compare($this->model, $game, $baseline, true);
    $proof = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($reference)->metadata, true)['parity'];
    expect($proof['failures'])->toBe(1)->and($proof['last_error'])->toContain('Missing compatible historical component.')
        ->and($proof['games'])->toBe([]);
});

beforeEach(function (): void {
    $this->preparedFixture = function (): array {
        ($this->enable)();
        $bucket = ['keys' => ['B'], 'feature_config' => [], 'sat_model_id' => 1, 'minimum_confidence' => 0.5];
        $this->mock(\App\Services\NhlPregameContextBuilder::class)
            ->shouldReceive('evaluationBucketFilter')->andReturn($bucket)
            ->getMock()->shouldReceive('predictionScheduleEvidence')->andReturn([
                'back_to_back' => false, 'games_including_target_last_7_days' => 2,
            ]);
        $this->mock(\App\Services\NhlSatModelEntityProfileBuilder::class)
            ->shouldReceive('modelBucketKeySql')->andReturn("'B'");
        $this->mock(\App\Services\NhlGoalieProjectionRefresh::class)->shouldReceive('snapshot')->andReturn(null);
        $form = ['xgf_gp' => 2.0, 'xga_gp' => 2.0, 'scoring_trend' => [
            'xgf_gp' => ['value' => 2.0], 'xga_gp' => ['value' => 2.0],
        ]];
        $pages = Mockery::mock(app(\App\Services\NhlPublicGamePage::class));
        $pages->shouldReceive('prepareTeamForms')->andReturn(['home' => $form, 'away' => $form, 'meetings' => []]);
        app()->instance(\App\Services\NhlPublicGamePage::class, $pages);
        $fixtures = [];
        $lineup = ['players' => [], 'starters' => [], 'lineup_sources' => [1 => 'anticipated_lineup', 2 => 'anticipated_lineup']];
        foreach ([1, 2] as $team) {
            foreach ([0 => 'F', 1 => 'D'] as $slot => $role) {
                $id = $team * 100 + $slot;
                DB::table('players')->insert(['nhl_id' => $id, 'first_name' => 'Fixture', 'last_name' => (string) $id,
                    'full_name' => 'Fixture '.$id, 'position' => $role === 'F' ? 'C' : 'D', 'pos_type' => $role]);
                $lineup['players'][$id] = ['id' => $id, 'team' => $team, 'name' => 'Fixture '.$id, 'role' => $role];
            }
        }
        foreach ([2024020001 => ['20242025', '2024-11-01'], 2024020002 => ['20242025', '2024-11-02'],
            2024020003 => ['20242025', '2024-11-03'], 2025020001 => ['20252026', '2025-10-01'],
            2025020002 => ['20252026', '2025-10-03']] as $id => [$season, $date]) {
            DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => $season, 'game_type' => 2,
                'game_date' => $date, 'game_dow' => 'Fri', 'game_month' => 'Oct', 'start_time_utc' => $date.' 23:00:00',
                'game_state' => $id === 2025020002 ? 'FUT' : 'FINAL', 'away_team_id' => 1, 'home_team_id' => 2,
                'away_team_abbrev' => 'BUF', 'home_team_abbrev' => 'COL', 'away_team_score' => 2, 'home_team_score' => 3,
                'home_pp_opportunities' => 3, 'away_pp_opportunities' => 3, 'home_pp_goals' => 1, 'away_pp_goals' => 1]);
            if ($id === 2025020002) {
                continue;
            }
            $record = ['source' => true, 'valid' => true, 'unmatched_shooter' => false, 'players' => [], 'counts' => [], 'clocks' => []];
            foreach ($lineup['players'] as $playerId => $identity) {
                $record['players'][$playerId] = [...$identity, 'unclassified' => false,
                    'seconds' => ['EV' => 1500.0, 'PP' => 150.0, 'PK' => 150.0],
                    'counts' => ['EV' => ['B' => ['sat' => 20, 'sog' => 8, 'goals' => 1]],
                        'PP' => ['B' => ['sat' => 4, 'sog' => 2, 'goals' => 1]],
                        'PK' => ['B' => ['sat' => 2, 'sog' => 1, 'goals' => 0]]]];
            }
            foreach ([1, 2] as $team) {
                $record['clocks'][$team] = ['EV' => 3000.0, 'PP' => 300.0, 'PK' => 300.0];
                $record['counts'][$team] = ['EV' => ['B' => ['sat' => 40, 'sog' => 16, 'goals' => 2]],
                    'PP' => ['B' => ['sat' => 8, 'sog' => 4, 'goals' => 2]],
                    'PK' => ['B' => ['sat' => 4, 'sog' => 2, 'goals' => 0]]];
            }
            $fixtures[$id] = $record;
        }
        $fixtures[2025020004] = $fixtures[2025020001];
        $sourceReads = (object) ['calls' => 0, 'games' => [], 'fixtures' => $fixtures];
        app()->bind(NhlCustomGamePredictionInputs::class, fn () => new class($fixtures, $lineup, $sourceReads) extends NhlCustomGamePredictionInputs
        {
            /** Canonical source counts are fixed; fitting, windows and prediction calculations remain real. */
            public function __construct(private readonly array $fixtures, private readonly array $lineup, private readonly object $sourceReads)
            {
            }

            /** Avoid provider/lineup import work while retaining the exact same selected participants. */
            public function anticipatedParticipants(object $game, bool $storedBoxscore = false, array $rosterOverrides = [], ?string $teamAbbrev = null): array
            {
                return $this->lineup;
            }

            /** A target result read is an error; both readers receive identical strictly historical facts. */
            protected function rawRecords(array $games): array
            {
                $this->sourceReads->calls++;
                $records = [];
                foreach ($games as $game) {
                    $fixtures = $this->sourceReads->fixtures;
                    if (! isset($fixtures[$game->nhl_game_id])) {
                        throw new RuntimeException('The reader attempted to consume target results.');
                    }
                    $this->sourceReads->games[$game->nhl_game_id] = ($this->sourceReads->games[$game->nhl_game_id] ?? 0) + 1;
                    $records[$game->nhl_game_id] = $fixtures[$game->nhl_game_id];
                if (isset($this->sourceReads->onRead)) {
                    ($this->sourceReads->onRead)($game);
                }
                }

                return $records;
            }
        });
        $game = DB::table('nhl_games')->where('nhl_game_id', 2025020002)->first();

        return compact('game', 'lineup', 'sourceReads');
    };
});

it('publishes real resumable reader state and matches a fresh legacy calculation after cache loss', function (int $historyBatch): void {
    config(['nhl-custom-prediction.history_batch_games' => $historyBatch, 'nhl-custom-prediction.history_page_seconds' => 60]);
    ['game' => $game, 'lineup' => $lineup, 'sourceReads' => $sourceReads] = ($this->preparedFixture)();
    $legacy = app(NhlCustomGamePredictionInputs::class);
    $legacy->beginQueuedForecast((int) $this->model->id, '2025-10-03', [$game->nhl_game_id => $lineup], (int) $game->nhl_game_id);
    for ($page = 0; $page < 50; $page++) {
        if ($legacy->advanceQueuedForecast()['complete']) {
            break;
        }
    }
    $expected = $legacy->checkpointState()['forecastWork']['inputs'][$game->nhl_game_id];
    $population = $this->inputs->request($this->model, $game);
    $reference = (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population)->reference_id;
    foreach ([$reference, $population] as $build) {
        for ($page = 0; $page < 50; $page++) {
            if ($this->inputs->advance($build)) {
                break;
            }
        }
        $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $build, 'status' => 'prepared']);
    }
    foreach ([2024020001 => ['2024-11-01', 1], 2024020002 => ['2024-11-02', 2],
        2024020003 => ['2024-11-03', 3]] as $sourceGame => [$date, $count]) {
        $history = $this->inputs->playerHistory($reference, 100, $date.' 23:00:01');
        expect(count($history['recent']))->toBe($count)
            ->and(array_column($history['recent'], 'game_id'))->toBe(array_slice([2024020001, 2024020002, 2024020003], 0, $count));
        $global = $this->storage->get($reference, 'history_global', 'global:'.$sourceGame);
        expect($global['metadata']['prepared_history_cursor'])->toBe([$date.' 23:00:00', $sourceGame]);
        expect($this->storage->get($reference, 'game_allowance', 'allowance:'.$sourceGame))->toHaveKeys(['values', 'sources']);
    }
    $readsBeforePrediction = $sourceReads->calls;
    Cache::flush();
    $actual = $this->inputs->forecast($this->model, $game);
    expect($sourceReads->calls)->toBe($readsBeforePrediction);
    expect($this->contract->compare($this->contract->values($expected), $this->contract->values($actual['input'])))
        ->toMatchArray(['matches' => true, 'mismatch_count' => 0]);
    expect($this->contract->outcomes($actual['prediction']))
        ->toBe($this->contract->outcomes(app(NhlCustomGamePredictionEngine::class)->predict($expected)));
    $nextAttributes = (array) $game;
    unset($nextAttributes['future_context_fallback'], $nextAttributes['prediction_cutoff_at']);
    DB::table('nhl_games')->insert([...$nextAttributes, 'nhl_game_id' => 2025020003,
        'game_date' => '2025-10-04', 'start_time_utc' => '2025-10-04 23:00:00']);
    $next = DB::table('nhl_games')->where('nhl_game_id', 2025020003)->first();
    $nextBuild = $this->inputs->request($this->model, $next);
    expect((int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($nextBuild)->reference_id)->toBe($reference);
    for ($page = 0; $page < 50; $page++) {
        if ($this->inputs->advance($nextBuild)) {
            break;
        }
    }
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $nextBuild, 'status' => 'prepared']);
    expect($sourceReads->calls)->toBe($readsBeforePrediction);
    DB::table('nhl_games')->insert([...$nextAttributes, 'nhl_game_id' => 2025020004,
        'game_state' => 'FINAL', 'game_date' => '2025-10-02', 'start_time_utc' => '2025-10-02 23:00:00']);
    $this->inputs->sourcesChanged(2025020004);
    $this->inputs->sourceReady(2025020004, '20252026');
    $replacement = $this->inputs->request($this->model, $game);
    expect($replacement)->not->toBe($population)
        ->and((int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($replacement)->reference_id)->toBe($reference);
    for ($page = 0; $page < 50; $page++) {
        if ($this->inputs->advance($replacement)) {
            break;
        }
    }
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $replacement, 'status' => 'prepared']);
    expect($sourceReads->calls)->toBe($readsBeforePrediction + 1);
})->with(['single boundary' => 1, 'bounded multi-game page' => 5]);


it('records a pending repair without invalidating a usable build', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    expect(($this->source)($game->nhl_game_id)->pending_token)->not->toBeNull();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'stale' => false]);
});

it('preserves source revision when rebuilt facts are unchanged', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->revision;
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->revision)->toBe($before)
        ->and(($this->source)($game->nhl_game_id)->pending_token)->toBeNull();
});

it('publishes a different revision for corrected game results', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->revision;
    $this->inputs->sourcesChanged($game->nhl_game_id);
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['home_team_score' => 4]);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->revision)->not->toBe($before);
});

it('ignores audit timestamps when deciding if source content changed', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->content_hash;
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['updated_at' => now()->subDay()]);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->content_hash)->toBe($before);
});

it('retains fitting identity when only final results are corrected', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id);
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['home_team_score' => 4]);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->fit_hash)->toBe($before->fit_hash)
        ->and(($this->source)($game->nhl_game_id)->content_hash)->not->toBe($before->content_hash);
});

it('does not admit another build for repeated identical verification', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    Bus::assertDispatchedTimes(QueueNhlPreparedPredictionInputsJob::class, 1);
});

it('leaves failed unverified repairs pending', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    expect(($this->source)($game->nhl_game_id)->pending_token)->not->toBeNull();
    Bus::assertNothingDispatched();
});

it('coalesces repeated notifications into the latest pending repair token', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $first = ($this->source)($game->nhl_game_id);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    expect(($this->source)($game->nhl_game_id)->pending_token)->not->toBe($first->pending_token)
        ->and(($this->source)($game->nhl_game_id)->revision)->toBe($first->revision);
});

it('waits on a relevant pending source without reading historical data', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldNotReceive('advanceQueuedForecast');
    expect($this->inputs->advance($id))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'waiting', 'phase' => 'sources']);
});

it('retains checkpoint identities while waiting for source verification', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01', 'checkpoint' => '[]', 'cursor' => 25]);
    $this->inputs->advance($id);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'checkpoint' => '[]', 'cursor' => 25, 'stale' => false]);
});

it('resumes the same waiting build after an unchanged repair', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    ($this->baseline)($game);
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01', 'checkpoint' => '[]', 'cursor' => 25]);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->advance($id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'queued', 'checkpoint' => '[]', 'cursor' => 25, 'stale' => false]);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->buildId === $id);
});

it('wakes a waiting draft to collect other games when one source is verified', function (): void {
    ($this->enable)();
    $first = ($this->game)();
    $second = ($this->game)(2025020002, '2025-10-02');
    ($this->baseline)($first);
    ($this->baseline)($second);
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->inputs->sourcesChanged($first->nhl_game_id);
    $this->inputs->sourcesChanged($second->nhl_game_id);
    $this->inputs->advance($id);
    $this->inputs->sourceReady($first->nhl_game_id, '20252026');
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'queued']);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->buildId === $id);
});

it('marks genuinely invalidated builds superseded instead of running', function (): void {
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'superseded', 'stale' => true, 'claim_token' => null]);
});

it('names the changed source game in superseded build diagnostics', function (): void {
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->last_error)->toContain((string) $game->nhl_game_id);
});

it('preserves completed populations before a corrected game', function (): void {
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-09-01']);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'prepared', 'stale' => false]);
});

it('preserves Test admission intent after a build is superseded', function (): void {
    ($this->build)(['stale' => true, 'status' => 'superseded', 'metadata' => json_encode(['test_admission' => ['cursor' => 50]])]);
    expect($this->inputs->testSeasonRequested($this->model))->toBeTrue();
});

it('does not invent a historical Test request for an ordinary build', function (): void {
    ($this->build)();
    expect($this->inputs->testSeasonRequested($this->model))->toBeFalse();
});

it('persists explicit Test preparation through later mode changes', function (): void {
    $this->inputs->configure($this->model, true, 'legacy', false, true);
    $this->inputs->configure($this->model->fresh(), true, 'shadow');
    expect(data_get($this->model->fresh()->run_config, 'prepared_prediction_inputs.prepare_test'))->toBeTrue();
});

it('restores legacy explicit Test requests during verified source wakeups', function (): void {
    ($this->enable)();
    ($this->build)(['stale' => true, 'metadata' => json_encode(['test_admission' => ['cursor' => 25]])]);
    $game = ($this->game)();
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    Bus::assertDispatched(QueueNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->prepareTest);
});

it('leaves production model controls untouched by pilot configuration', function (): void {
    $production = NhlModelRun::create(['run_key' => 'production-publication', 'name' => 'sat_v2', 'model_family' => 'sat',
        'workflow_stage' => 'training', 'model_version' => 'sat_v2', 'status' => 'complete', 'train_season_ids' => ['20242025']]);
    $before = $production->getRawOriginal('run_config');
    $this->inputs->configure($this->model, true, 'legacy', false, true);
    expect($production->fresh()->getRawOriginal('run_config'))->toBe($before);
});

it('removes corrected accumulated history when retaining only a matching fitted defense', function (): void {
    $defense = new \App\Services\NhlCustomGameDefense();
    $defense->beginFit();
    $reader = new NhlCustomGamePredictionInputs();
    $reader->restoreCheckpointState(['recent' => [101 => [['game_id' => 1]]], 'teamRecent' => [1 => [['game_id' => 1]]],
        'metadata' => ['prepared_history_cursor' => ['2025-01-01', 1]],
        'forecastWork' => ['defense' => $defense->checkpointState()]]);
    $state = $reader->fitOnlyCheckpointState();
    expect($state['recent'])->toBe([])->and($state['teamRecent'])->toBe([])
        ->and($state['metadata'])->not->toHaveKey('prepared_history_cursor')
        ->and($state['forecastWork']['defense'])->toBe($defense->checkpointState());
});

it('keeps shared canonical game facts after source supersession', function (): void {
    $game = ($this->game)();
    $id = ($this->baseline)($game);
    $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->pluck('component_hash')->all();
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->pluck('component_hash')->all())->toBe($links);
});


it('returns superseded diagnostics through the existing protected configuration response', function (): void {
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'status' => 'prepared', 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    $response = $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => false, 'mode' => 'legacy'])->assertOk();
    $row = collect($response->json('prepared_inputs.builds'))->firstWhere('id', $id);
    expect($row['status'])->toBe('superseded')->and($row['last_error'])->toContain((string) $game->nhl_game_id);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'stale' => true]);
});

it('identifies the replacement for an outdated build in its saved health response', function (): void {
    $old = ($this->build)(['stale' => true, 'status' => 'running']);
    $new = ($this->build)();
    $response = $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => false, 'mode' => 'legacy'])->assertOk();
    $row = collect($response->json('prepared_inputs.builds'))->firstWhere('id', $old);
    expect($row['status'])->toBe('superseded')->and($row['last_error'])->toContain('Replaced by build #'.$new);
});


it('does not replace an admission when its initial source baseline is materialized', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $id = $this->inputs->request($this->model, $game);
    ($this->baseline)($game);
    expect($this->inputs->request($this->model, $game))->toBe($id);
});

it('ignores regenerated previous-play pointers in otherwise identical shot facts', function (): void {
    $game = ($this->game)();
    $id = ($this->fact)($game);
    DB::table('nhl_shot_attempts_facts')->where('id', $id)->update(['facts_payload' => json_encode([
        'previous_team_shot_play_by_play_id' => 100, 'rush_reason' => 'same_reason', 'previous_team_shot_seconds_delta' => 3])]);
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->content_hash;
    DB::table('nhl_shot_attempts_facts')->where('id', $id)->update(['facts_payload' => json_encode([
        'rush_reason' => 'same_reason', 'previous_team_shot_seconds_delta' => 3, 'previous_team_shot_play_by_play_id' => 200]),
        'updated_at' => now()->addMinute()]);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->content_hash)->toBe($before);
});

it('changes fitting identity when a shot changes strength', function (): void {
    $game = ($this->game)();
    $id = ($this->fact)($game);
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->fit_hash;
    DB::table('nhl_shot_attempts_facts')->where('id', $id)->update(['strength' => 'PP', 'strength_bucket' => 'PP']);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->fit_hash)->not->toBe($before);
});

it('retains content identity when identical exposure is split into rebuilt shift rows', function (): void {
    $game = ($this->game)();
    $unit = DB::table('nhl_units')->insertGetId(['unit_type' => 'F']);
    $shift = ['nhl_game_id' => $game->nhl_game_id, 'unit_id' => $unit, 'team_id' => 1, 'period' => 1,
        'start_time' => '00:00', 'end_time' => '00:10', 'start_game_seconds' => 0, 'end_game_seconds' => 10, 'seconds' => 10];
    DB::table('nhl_unit_shifts')->insert($shift);
    ($this->baseline)($game);
    $before = ($this->source)($game->nhl_game_id)->content_hash;
    DB::table('nhl_unit_shifts')->where('nhl_game_id', $game->nhl_game_id)->delete();
    DB::table('nhl_unit_shifts')->insert([
        [...$shift, 'end_time' => '00:05', 'end_game_seconds' => 5, 'seconds' => 5],
        [...$shift, 'start_time' => '00:05', 'start_game_seconds' => 5, 'seconds' => 5],
    ]);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $this->inputs->sourceReady($game->nhl_game_id, '20252026');
    expect(($this->source)($game->nhl_game_id)->content_hash)->toBe($before);
});


it('fences preparation before a Tier 2 builder starts and keeps failed repairs pending', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $health = app(\App\Services\NhlTierTwoFactHealth::class);
    $checked = now()->toIso8601String();
    $health->cache()->forever($health->key('20252026', 2), ['rows' => [$game->nhl_game_id => ['shot_facts' => [
        'checked_at' => $checked, 'repairable' => true,
    ]]]]);
    $repair = $health->admitRepair('20252026', 2, 'shot_facts', $game->nhl_game_id, $checked);
    $this->mock(\App\Services\NhlTierTwoFactAudit::class)->shouldReceive('assess')->once()
        ->with($game->nhl_game_id, 'shot_facts')->andReturn(['blocked' => false, 'coverage' => 'partial', 'quality' => 'fail']);
    $this->mock(\App\Services\BuildNhlShotAttemptFacts::class)->shouldReceive('buildForGame')->once()
        ->with($game->nhl_game_id)->andReturnUsing(function () use ($game): void {
            expect(($this->source)($game->nhl_game_id)->pending_token)->not->toBeNull();
            throw new \RuntimeException('Fixture builder stopped.');
        });
    expect(fn () => $health->performRepair('20252026', 2, $game->nhl_game_id, 'shot_facts', $repair['id']))
        ->toThrow(\RuntimeException::class, 'Fixture builder stopped.');
    expect(($this->source)($game->nhl_game_id)->pending_token)->not->toBeNull();
});


it('retains a full Test request when model publication queues generic preparation', function (): void {
    ($this->enable)();
    ($this->build)(['stale' => true, 'metadata' => json_encode(['test_admission' => ['cursor' => 25]])]);
    $game = ($this->game)();
    (new QueueNhlPreparedPredictionInputsJob($this->model->id))->handle($this->inputs);
    $population = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('kind', 'pregame')->first();
    expect($population)->not->toBeNull();
    expect(json_decode($population->metadata, true)['test_admission']['season'])->toBe('20252026');
});


it('retains the existing delivery when verification settles during page rollback', function (): void {
    ($this->enable)();
    $game = ($this->game)();
    $id = ($this->build)(['kind' => 'pregame', 'season_id' => '20252026', 'checkpoint' => '[]', 'cursor' => 7]);
    $reader = $this->mock(NhlCustomGamePredictionInputs::class);
    $reader->shouldReceive('restoreCheckpointState')->once()->with([]);
    $reader->shouldReceive('fitOnlyCheckpointState')->once()->andReturn([]);
    $reader->shouldReceive('checkpointState')->once()->andReturn([]);
    $reader->shouldReceive('reconcileDurableSources')->once()->andReturn(false);
    $reader->shouldReceive('advanceQueuedForecast')->once()->andThrow(new \App\Exceptions\NhlPreparedSourcePending($game->nhl_game_id));
    expect($this->inputs->advance($id))->toBeFalse();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'queued',
        'checkpoint' => '[]', 'cursor' => 7, 'stale' => false, 'claim_token' => null]);
});


it('defers an existing preparation delivery until its deployment migration is installed', function (): void {
    app()->forgetScopedInstances();
    \Illuminate\Support\Facades\Schema::shouldReceive('hasTable')->with(NhlPreparedPredictionStorage::BUILDS)->andReturn(false);
    $delivery = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $delivery->shouldReceive('release')->once()->with(30);
    $job = new BuildNhlPreparedPredictionInputsJob(123);
    $job->setJob($delivery);
    $job->handle($this->inputs);
});

it('does not block a statistical population on pending derived facts before its declared history', function (string $kind): void {
    $game = ($this->game)(2023020001, '2023-10-01');
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['season_id' => '20232024']);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $id = ($this->build)(['kind' => $kind, 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    expect($this->inputs->sourcesPending($this->model, DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)))->toBeFalse()
        ->and(DB::table(NhlPreparedPredictionStorage::SOURCES)->where('nhl_game_id', $game->nhl_game_id)->value('pending_token'))->not->toBeNull();
})->with(['reference', 'pregame', 'engine']);

it('retains source verification for both the earliest declared history and prediction season', function (string $kind, string $season): void {
    $game = ($this->game)(2024020001, '2024-10-01');
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['season_id' => $season]);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $id = ($this->build)(['kind' => $kind, 'season_id' => '20252026', 'source_cutoff_at' => '2025-11-01']);
    expect($this->inputs->sourcesPending($this->model, DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)))->toBeTrue();
})->with(['reference', 'pregame', 'engine'])->with(['20242025', '20252026']);

it('keeps older results in descriptive matchup identity without requiring their unrelated derived facts', function (): void {
    $game = ($this->game)(2023020001, '2023-10-01');
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['season_id' => '20232024']);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $method = new ReflectionMethod($this->inputs, 'sourceSignature');
    $before = $method->invoke($this->inputs, $this->model, '20252026', '2025-11-01', true, '2025-10-15');
    $statistical = $method->invoke($this->inputs, $this->model, '20252026', '2025-11-01');
    DB::table('nhl_games')->where('nhl_game_id', $game->nhl_game_id)->update(['home_team_score' => 5]);
    expect($method->invoke($this->inputs, $this->model, '20252026', '2025-11-01', true, '2025-10-15'))->not->toBe($before)
        ->and($method->invoke($this->inputs, $this->model, '20252026', '2025-11-01'))->toBe($statistical);
});

it('includes every registered scoring model in source identity regardless of target or scoring status', function (string $target, bool $scored): void {
    $game = ($this->game)();
    $fact = ($this->fact)($game);
    $play = DB::table('nhl_shot_attempts_facts')->where('id', $fact)->value('play_by_play_id');
    $method = new ReflectionMethod($this->inputs, 'sourceContent');
    $previous = $method->invoke($this->inputs, $game->nhl_game_id);
    foreach (['first', 'other'] as $name) {
        $model = DB::table('nhl_expected_goals_models')->insertGetId(['name' => $name, 'version' => 'identity',
            'prediction_target' => $target, 'status' => 'draft']);
        DB::table('nhl_shot_attempt_model_scores')->insert(['expected_goals_model_id' => $model,
            'prediction_target' => $target, 'shot_attempt_fact_id' => $fact, 'play_by_play_id' => $play,
            'nhl_game_id' => $game->nhl_game_id, 'is_scored' => $scored, 'probability' => $scored ? 0.25 : null,
            'exclusion_reason' => $scored ? null : 'missing_bucket']);
        $current = $method->invoke($this->inputs, $game->nhl_game_id);
        expect($current['content_hash'])->not->toBe($previous['content_hash'])->and($current['fit_hash'])->toBe($previous['fit_hash']);
        $previous = $current;
    }
})->with(['goal' => ['goal', true], 'sog' => ['shot_on_goal', true], 'unscored' => ['goal', false]]);

it('does not change source content when an unused scoring model is registered', function (): void {
    $game = ($this->game)();
    $method = new ReflectionMethod($this->inputs, 'sourceContent');
    $before = $method->invoke($this->inputs, $game->nhl_game_id);
    DB::table('nhl_expected_goals_models')->insert(['name' => 'Unused model', 'version' => 'identity']);
    expect($method->invoke($this->inputs, $game->nhl_game_id))->toBe($before);
});

it('keeps another games model scores outside the source identity', function (): void {
    $game = ($this->game)();
    $other = ($this->game)(2025020002, '2025-10-02');
    $fact = ($this->fact)($other);
    $method = new ReflectionMethod($this->inputs, 'sourceContent');
    $before = $method->invoke($this->inputs, $game->nhl_game_id);
    $model = DB::table('nhl_expected_goals_models')->insertGetId(['name' => 'Other game', 'version' => 'identity']);
    DB::table('nhl_shot_attempt_model_scores')->insert(['expected_goals_model_id' => $model, 'prediction_target' => 'goal',
        'shot_attempt_fact_id' => $fact, 'play_by_play_id' => DB::table('nhl_shot_attempts_facts')->where('id', $fact)->value('play_by_play_id'),
        'nhl_game_id' => $other->nhl_game_id, 'is_scored' => true, 'probability' => 0.25]);
    expect($method->invoke($this->inputs, $game->nhl_game_id))->toBe($before);
});


it('batch writes preserve exact JSON content identities and link provenance', function (): void {
    $id = ($this->build)();
    $values = [['rate' => 1.0, 'name' => 'Lafrenière'], null, [], ['seconds' => 0.0]];
    $records = [];
    foreach ($values as $index => $value) {
        $records[] = ['slot' => 'p:'.$index, 'value' => $value, 'entity' => 101 + $index,
            'source_game' => 2025020001, 'boundary' => '2025-10-01 23:00:00'];
    }
    $this->storage->putMany($id, 'player_history', $records);
    foreach ($values as $index => $value) {
        expect($this->storage->get($id, 'player_history', 'p:'.$index))->toBe($value);
        $this->assertDatabaseHas(NhlPreparedPredictionStorage::LINKS, ['build_id' => $id,
            'slot' => hash('sha256', 'p:'.$index), 'entity_id' => 101 + $index, 'source_game_id' => 2025020001,
            'component_hash' => hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))]);
    }
});

it('batch replacement removes trailing parts without changing another slot or build', function (): void {
    $id = ($this->build)();
    $other = ($this->build)();
    $large = str_repeat('x', 300000);
    $this->storage->putMany($id, 'player_history', [['slot' => 'large', 'value' => $large], ['slot' => 'keep', 'value' => 12]]);
    $this->storage->put($other, 'player_history', 'large', $large);
    $this->storage->putMany($id, 'player_history', [['slot' => 'large', 'value' => 1]]);
    expect($this->storage->get($id, 'player_history', 'large'))->toBe(1)
        ->and($this->storage->get($id, 'player_history', 'keep'))->toBe(12)
        ->and($this->storage->get($other, 'player_history', 'large'))->toBe($large);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)
        ->where('slot', hash('sha256', 'large'))->count())->toBe(1);
});

it('rejects repeated batch slots before changing any saved content', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'player_history', 'one', 3);
    expect(fn () => $this->storage->putMany($id, 'player_history', [
        ['slot' => 'one', 'value' => 4], ['slot' => 'one', 'value' => 5],
    ]))->toThrow(DomainException::class);
    expect($this->storage->get($id, 'player_history', 'one'))->toBe(3);
});

it('rejects invalid JSON anywhere in a batch before persistence', function (): void {
    $id = ($this->build)();
    expect(fn () => $this->storage->putMany($id, 'player_history', [
        ['slot' => 'valid', 'value' => 5], ['slot' => 'invalid', 'value' => NAN],
    ]))->toThrow(JsonException::class);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->count())->toBe(0);
});

it('rolls back every batch page if a later link violates its database contract', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This deterministic fault injection uses a SQLite trigger.');
    }
    DB::unprepared("CREATE TEMP TRIGGER prepared_batch_failure BEFORE INSERT ON nhl_prepared_prediction_links
        WHEN NEW.entity_id = 9999 BEGIN SELECT RAISE(ABORT, 'injected later-page failure'); END");
    $id = ($this->build)();
    $records = [];
    for ($index = 0; $index < 101; $index++) {
        $records[] = ['slot' => 'p:'.$index, 'value' => ['index' => $index],
            'entity' => $index === 100 ? 9999 : $index];
    }
    try {
        expect(fn () => $this->storage->putMany($id, 'player_history', $records))->toThrow(\Illuminate\Database\QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER prepared_batch_failure');
    }
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->count())->toBe(0)
        ->and(DB::table(NhlPreparedPredictionStorage::COMPONENTS)->count())->toBe(0);
});

it('checkpoint batch cleanup retains content referenced by another build or history', function (): void {
    $first = ($this->build)();
    $second = ($this->build)();
    $this->storage->putMany($first, 'checkpoint', [['slot' => 'p', 'value' => 15], ['slot' => 'q', 'value' => 20]]);
    $this->storage->put($second, 'player_history', 'p', 15);
    $this->storage->putMany($first, 'checkpoint', [['slot' => 'p', 'value' => 16], ['slot' => 'q', 'value' => 21]]);
    expect($this->storage->get($second, 'player_history', 'p'))->toBe(15);
    $this->assertDatabaseMissing(NhlPreparedPredictionStorage::COMPONENTS, ['hash' => hash('sha256', '20')]);
});

it('keeps verified links and distinct roles intact during batch updates', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'player_history', 'same', 1);
    $this->storage->put($id, 'appearance', 'same', 2);
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'player_history')->update(['verified' => true]);
    $this->storage->putMany($id, 'player_history', [['slot' => 'same', 'value' => 3]]);
    expect($this->storage->get($id, 'appearance', 'same'))->toBe(2);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::LINKS, ['build_id' => $id, 'role' => 'player_history', 'verified' => true]);
});

it('writes a forty player boundary in bounded database statements', function (): void {
    $id = ($this->build)();
    $records = [];
    for ($index = 0; $index < 40; $index++) {
        $records[] = ['slot' => 'player:'.$index, 'value' => ['goals' => $index, 'rate' => 1.0]];
    }
    DB::enableQueryLog();
    try {
        $this->storage->putMany($id, 'player_history', $records);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    expect(count($queries))->toBeLessThanOrEqual(8);
    foreach ($records as $record) {
        expect($this->storage->get($id, 'player_history', $record['slot']))->toBe($record['value']);
    }
});

it('does not write or delete anything for an empty component batch', function (): void {
    $id = ($this->build)();
    $this->storage->put($id, 'player_history', 'retained', 2);
    $this->storage->putMany($id, 'player_history', []);
    expect($this->storage->get($id, 'player_history', 'retained'))->toBe(2);
});

it('indexes reverse component ownership on the complete preparation schema', function (): void {
    $index = collect(\Illuminate\Support\Facades\Schema::getIndexes(NhlPreparedPredictionStorage::LINKS))
        ->firstWhere('name', 'nhl_prepared_component_hash_lookup');
    expect($index['columns'])->toBe(['component_hash']);
});


it('retains preparation identity when only historical page limits change', function (): void {
    $before = $this->inputs->definition($this->model);
    config(['nhl-custom-prediction.history_batch_games' => 1, 'nhl-custom-prediction.history_page_seconds' => 3]);
    expect($this->inputs->definition($this->model))->toBe($before);
    $configuration = config('nhl-custom-prediction');
    unset($configuration['history_batch_games'], $configuration['history_page_seconds']);
    config(['nhl-custom-prediction' => $configuration]);
    expect($this->inputs->definition($this->model))->toBe($before);
});


it('can safely repeat and reverse the additive lookup migration without changing saved components', function (): void {
    if (DB::getDriverName() !== 'sqlite') {
        $this->markTestSkipped('Concurrent PostgreSQL DDL cannot execute inside RefreshDatabase transactions.');
    }
    $id = ($this->build)();
    $this->storage->put($id, 'player_history', 'retained', ['sat' => 15]);
    $migration = require database_path('migrations/2026_12_30_000002_add_prepared_prediction_component_hash_index.php');
    $migration->up();
    $migration->up();
    $migration->down();
    expect(\Illuminate\Support\Facades\Schema::hasIndex(NhlPreparedPredictionStorage::LINKS, 'nhl_prepared_component_hash_lookup'))->toBeFalse();
    $migration->up();
    expect($this->storage->get($id, 'player_history', 'retained'))->toBe(['sat' => 15]);
});


beforeEach(function (): void {
    $this->retainedDraft = function (bool $freeze = false): array {
        $fixture = ($this->preparedFixture)();
        config(['nhl-custom-prediction.batch_games' => 1, 'nhl-custom-prediction.history_batch_games' => 1]);
        $population = $this->inputs->request($this->model, $fixture['game']);
        $reference = (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population)->reference_id;
        // Explicit correction-pass fixtures continue exercising immediate source reconciliation.
        DB::table(NhlPreparedPredictionStorage::BUILDS)->whereIn('id', [$reference, $population])->update([
            'metadata' => json_encode(['allow_historical_refresh' => ! $freeze], JSON_THROW_ON_ERROR)]);

        return [...$fixture, 'reference' => $reference, 'population' => $population];
    };
    $this->draftState = function (int $id): array {
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);

        return $this->storage->state($id, json_decode($row->checkpoint, true, flags: JSON_THROW_ON_ERROR));
    };
    $this->finishDraft = function (int $id): void {
        for ($page = 0; $page < 100; $page++) {
            $this->inputs->advance($id);
            $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
            if ($row->status === 'prepared') {
                return;
            }
        }
        throw new RuntimeException('The deterministic fixture did not publish within its bounded page budget: '.json_encode([
            'phase' => $row->phase, 'status' => $row->status, 'error' => $row->last_error], JSON_THROW_ON_ERROR));
    };
    $this->correctDraftSource = function (array $fixture, int $gameId, bool $fit = false): void {
        $game = DB::table('nhl_games')->where('nhl_game_id', $gameId)->first();
        $this->inputs->sourcesChanged($gameId);
        if ($fit) {
            ($this->fact)($game);
            $fixture['sourceReads']->fixtures[$gameId]['counts'][1]['EV']['B']['sat']++;
            $fixture['sourceReads']->fixtures[$gameId]['players'][100]['counts']['EV']['B']['sat']++;
        } else {
            DB::table('nhl_games')->where('nhl_game_id', $gameId)->increment('home_team_score');
        }
        $this->inputs->sourceReady($gameId, (string) $game->season_id);
        foreach (Bus::dispatched(\App\Jobs\RecordNhlPreparedSourceChangeJob::class) as $notice) {
            $notice->handle(app(\App\Services\NhlPreparedPredictionHistory::class));
        }
    };
});

it('keeps the same reference and collected prefix when an unread training game changes', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $before = ($this->draftState)($f['reference'])['forecastWork']['collected_train'];
    ($this->correctDraftSource)($f, 2024020003);
    $population = $this->inputs->request($this->model, $f['game']);
    expect($population)->toBe($f['population'])
        ->and((int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population)->reference_id)->toBe($f['reference']);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference'])['forecastWork']['collected_train'];
    expect($after[2024020001])->toBe($before[2024020001])->and(count($after))->toBe(2)
        ->and($f['sourceReads']->games[2024020001])->toBe(1);
});

it('replaces only a corrected collected contribution and retains other source reads', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $this->inputs->advance($f['reference']);
    $before = ($this->draftState)($f['reference'])['forecastWork']['collected_train'];
    ($this->correctDraftSource)($f, 2024020001, true);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference'])['forecastWork']['collected_train'];
    expect($after[2024020001])->not->toBe($before[2024020001])
        ->and($after[2024020002])->toBe($before[2024020002])
        ->and($f['sourceReads']->games[2024020001])->toBe(2)
        ->and($f['sourceReads']->games[2024020002])->toBe(1);
});

it('collects other verified games while one training source is pending', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->sourcesChanged(2024020001);
    $this->inputs->advance($f['reference']);
    $this->inputs->advance($f['reference']);
    $this->inputs->advance($f['reference']);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    $state = ($this->draftState)($f['reference']);
    expect($row->status)->toBe('waiting')->and($row->cursor)->toBe(2)
        ->and(array_keys($state['forecastWork']['collected_train']))->toBe([2024020002, 2024020003])
        ->and($f['sourceReads']->games[2024020001] ?? 0)->toBe(0);
    $this->inputs->sourceReady(2024020001, '20242025');
    ($this->finishDraft)($f['reference']);
    expect($f['sourceReads']->games[2024020002])->toBe(1)
        ->and($f['sourceReads']->games[2024020003])->toBe(1);
});

it('reduces out of order collected games in the original chronological fit order', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->sourcesChanged(2024020001);
    $this->inputs->advance($f['reference']);
    $this->inputs->advance($f['reference']);
    $this->inputs->sourceReady(2024020001, '20242025');
    ($this->finishDraft)($f['reference']);
    $expected = new \App\Services\NhlCustomGameDefense;
    $records = [];
    foreach ([2024020001, 2024020002, 2024020003] as $id) {
        foreach ([2, 1] as $team) {
            $source = $f['sourceReads']->fixtures[$id];
            $records[] = ['valid' => true, 'team' => $team, 'opponent' => $team === 1 ? 2 : 1,
                'clock' => $source['clocks'][$team], 'counts' => $source['counts'][$team]];
        }
    }
    $expected->fit($records);
    expect(($this->draftState)($f['reference'])['metadata']['defense_fit'])->toBe($expected->snapshot());
});

it('retains the fitted defense after a history only correction', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 30; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) > 0) {
            break;
        }
    }
    $fit = $state['metadata']['defense_fit'];
    ($this->correctDraftSource)($f, 2024020001);
    ($this->finishDraft)($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect($after['metadata']['defense_fit'])->toBe($fit)
        ->and($after['forecastWork']['fit_rebuilds'])->toBe(1)
        ->and($after['forecastWork']['history_replays'])->toBe(1);
});

it('coalesces repeated changes to the same source in one retained draft', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    ($this->correctDraftSource)($f, 2024020003);
    ($this->correctDraftSource)($f, 2024020003);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    expect(json_decode($row->metadata, true)['source_reconciliation_pending'])->toBe([2024020003])
        ->and($row->stale)->toBeFalsy();
    $this->inputs->request($this->model, $f['game']);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->where('model_run_id', $this->model->id)->where('kind', 'reference')->count())->toBe(1);
});

it('retains draft progress after an unchanged source verification', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $before = ($this->draftState)($f['reference'])['forecastWork']['collected_train'];
    $this->inputs->sourcesChanged(2024020001);
    $this->inputs->sourceReady(2024020001, '20242025');
    $this->inputs->advance($f['reference']);
    expect(($this->draftState)($f['reference'])['forecastWork']['collected_train'][2024020001])->toBe($before[2024020001])
        ->and($f['sourceReads']->games[2024020001])->toBe(1);
});

it('rejects a retained contribution whose source proof does not match the fit manifest', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 3; $page++) {
        $this->inputs->advance($f['reference']);
    }
    $this->storage->put($f['reference'], 'train_contribution', 'train:2024020001', ['fit' => 'wrong', 'records' => []]);
    expect(fn () => $this->inputs->advance($f['reference']))->toThrow(DomainException::class, 'revision does not match');
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference'])->published_at)->toBeNull();
});

it('exposes retained collection and waiting source counts after the configuration action', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->sourcesChanged(2024020001);
    $this->inputs->advance($f['reference']);
    $this->actingAs(($this->admin)())->putJson(($this->url)(), ['build_enabled' => true, 'mode' => 'legacy'])->assertOk();
    $response = $this->getJson('/admin/nhl-sat-models/pregame/health')->assertOk();
    $build = collect($response->json('prepared_inputs.0.builds'))->firstWhere('id', $f['reference']);
    expect($build['progress']['collected_games'])->toBe(1)->and($build['progress']['pending_games'])->toBe(1);
    expect($build)->not->toHaveKey('metadata');
});


it('preserves 325 collected games when the next training source changes', function (): void {
    $f = ($this->retainedDraft)();
    for ($index = 4; $index <= 326; $index++) {
        $gameId = 2024020000 + $index;
        $date = CarbonImmutable::parse('2024-11-04')->addDays(intdiv($index - 4, 4))->format('Y-m-d');
        DB::table('nhl_games')->insert(['nhl_game_id' => $gameId, 'season_id' => '20242025', 'game_type' => 2,
            'game_state' => 'FINAL', 'game_date' => $date, 'game_dow' => 'Mon', 'game_month' => 'Nov',
            'start_time_utc' => $date.' '.(18 + ($index - 4) % 4).':00:00',
            'home_team_id' => 2, 'away_team_id' => 1, 'home_team_abbrev' => 'COL', 'away_team_abbrev' => 'BUF',
            'home_team_score' => 3, 'away_team_score' => 2, 'home_pp_opportunities' => 3, 'away_pp_opportunities' => 3]);
        $f['sourceReads']->fixtures[$gameId] = $f['sourceReads']->fixtures[2024020001];
    }
    config(['nhl-custom-prediction.batch_games' => 25]);
    for ($page = 0; $page < 13; $page++) {
        $this->inputs->advance($f['reference']);
    }
    $state = ($this->draftState)($f['reference']);
    expect(count($state['forecastWork']['collected_train']))->toBe(325);
    ($this->correctDraftSource)($f, 2024020326);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect(count($after['forecastWork']['collected_train']))->toBe(326)
        ->and($after['forecastWork']['collected_train'][2024020001])->toBe($state['forecastWork']['collected_train'][2024020001])
        ->and($f['sourceReads']->games[2024020001])->toBe(1)
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference'])->stale)->toBeFalsy();
});

it('matches a clean calculator after reconciling a collected training correction', function (bool $fit): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $this->inputs->advance($f['reference']);
    ($this->correctDraftSource)($f, 2024020001, $fit);
    ($this->finishDraft)($f['reference']);
    ($this->finishDraft)($f['population']);
    $legacy = app(NhlCustomGamePredictionInputs::class);
    $legacy->beginQueuedForecast($this->model->id, '2025-10-03', [$f['game']->nhl_game_id => $f['lineup']], $f['game']->nhl_game_id);
    for ($page = 0; $page < 100; $page++) {
        if ($legacy->advanceQueuedForecast()['complete']) {
            break;
        }
    }
    $expected = $legacy->checkpointState()['forecastWork']['inputs'][$f['game']->nhl_game_id];
    $actual = $this->inputs->forecast($this->model, $f['game']);
    expect($this->contract->compare($this->contract->values($expected), $this->contract->values($actual['input'])))
        ->toMatchArray(['matches' => true, 'mismatch_count' => 0]);
    expect($this->contract->outcomes($actual['prediction']))
        ->toBe($this->contract->outcomes(app(NhlCustomGamePredictionEngine::class)->predict($expected)));
})->with(['history content' => false, 'fit inputs' => true]);

it('retains paused draft evidence without waking its worker on source changes', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update(['status' => 'paused']);
    $state = ($this->draftState)($f['reference']);
    ($this->correctDraftSource)($f, 2024020003);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    expect($row->status)->toBe('paused')->and($row->stale)->toBeFalsy()
        ->and(($this->draftState)($f['reference'])['forecastWork']['collected_train'])->toBe($state['forecastWork']['collected_train']);
});

it('reuses cached source facts when adopting a legacy partial collection checkpoint', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $state = ($this->draftState)($f['reference']);
    unset($state['forecastWork']['reconciliation_version'], $state['forecastWork']['collected_train'], $state['forecastWork']['fit_sources']);
    $paths = $this->storage->checkpoint($f['reference'], $state);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update(['checkpoint' => json_encode($paths)]);
    $this->inputs->advance($f['reference']);
    expect($f['sourceReads']->games[2024020001])->toBe(1)
        ->and(($this->draftState)($f['reference'])['forecastWork']['collected_train'])->toHaveKey(2024020001);
});

it('keeps an incomplete retained draft unavailable to operational prediction reads', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $this->inputs->sourcesChanged(2024020003);
    $ready = app(\App\Services\NhlPregameEngineInputs::class)->ready($this->model, $f['game']);
    expect($ready)->toBeFalse();
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference'])->published_at)->toBeNull();
});


it('reconciles a changed fit after finishing the current bounded calculation phase', function (string $phase): void {
    $f = ($this->retainedDraft)();
    config(['nhl-custom-prediction.fit_bucket_batch' => 1]);
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if ($state['forecastWork']['phase'] === $phase
            && ($phase !== 'history' || count($state['forecastWork']['history_sources']) > 0)) {
            break;
        }
    }
    expect($state['forecastWork']['phase'])->toBe($phase);
    ($this->correctDraftSource)($f, 2024020001, true);
    ($this->finishDraft)($f['reference']);
    ($this->finishDraft)($f['population']);
    $after = ($this->draftState)($f['reference']);
    expect($after['forecastWork']['fit_rebuilds'])->toBe(2)
        ->and($f['sourceReads']->games[2024020002])->toBe(1)
        ->and($f['sourceReads']->games[2024020003])->toBe(1);
    $legacy = app(NhlCustomGamePredictionInputs::class);
    $legacy->beginQueuedForecast($this->model->id, '2025-10-03', [$f['game']->nhl_game_id => $f['lineup']], $f['game']->nhl_game_id);
    for ($page = 0; $page < 100; $page++) {
        if ($legacy->advanceQueuedForecast()['complete']) {
            break;
        }
    }
    $expected = $legacy->checkpointState()['forecastWork']['inputs'][$f['game']->nhl_game_id];
    $actual = $this->inputs->forecast($this->model, $f['game']);
    expect($this->contract->compare($this->contract->values($expected), $this->contract->values($actual['input'])))
        ->toMatchArray(['matches' => true, 'mismatch_count' => 0]);
})->with(['reduce', 'fit', 'history']);

it('keeps the replay seed as a parent reference rather than copying all parent state', function (): void {
    $f = ($this->retainedDraft)();
    ($this->finishDraft)($f['reference']);
    $this->inputs->advance($f['population']);
    expect($this->storage->get($f['population'], 'history_seed', 'base'))->toBe(['base_build_id' => $f['reference']]);
});


it('rolls back a source change racing a page without losing its committed draft', function (): void {
    $f = ($this->retainedDraft)();
    $this->inputs->advance($f['reference']);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    $f['sourceReads']->onRead = function () use ($f): void {
        unset($f['sourceReads']->onRead);
        DB::table('nhl_games')->where('nhl_game_id', 2024020001)->increment('home_team_score');
    };
    expect($this->inputs->advance($f['reference']))->toBeFalse();
    $after = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    expect($after->checkpoint)->toBe($before->checkpoint)->and($after->cursor)->toBe($before->cursor)
        ->and($after->status)->toBe('queued')->and($after->stale)->toBeFalsy();
    $this->inputs->advance($f['reference']);
    expect(count(($this->draftState)($f['reference'])['forecastWork']['collected_train']))->toBe(2);
});


it('adopts a compatible legacy fitted reference without recollecting or refitting it', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 30; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) > 0) {
            break;
        }
    }
    $fit = $state['metadata']['defense_fit'];
    unset($state['forecastWork']['reconciliation_version'], $state['forecastWork']['fit_sources'],
        $state['forecastWork']['collected_train'], $state['forecastWork']['history_sources']);
    $paths = $this->storage->checkpoint($f['reference'], $state);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update(['checkpoint' => json_encode($paths)]);
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])->where('role', 'train_contribution')->delete();
    ($this->finishDraft)($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect($after['metadata']['defense_fit'])->toBe($fit)
        ->and($after['forecastWork']['fit_rebuilds'])->toBe(1)
        ->and($f['sourceReads']->games[2024020001])->toBe(1);
});

it('restores an existing preparation checkpoint without fetching duplicated historical allowance components', function (): void {
    $id = ($this->build)();
    $state = ['train' => [101 => ['EV' => ['games' => 7]]], 'recent' => [101 => [['game_id' => 55]]],
        'pastAllowances' => [55 => [1 => ['EV' => ['B' => 1.25]]]],
        'allowanceSources' => [55 => [1 => ['EV' => ['B' => 'train']]]],
        'forecastWork' => ['phase' => 'history', 'cursor' => 865, 'targets' => [], 'history_sources' => [55 => 'saved']]];
    $paths = $this->storage->checkpoint($id, $state);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        if (str_contains($query->sql, 'nhl_prepared_prediction_links')) {
            $queries[] = $query->bindings;
        }
    });
    $actual = $this->storage->state($id, $paths, includeHistoricalAllowances: false);
    unset($state['pastAllowances'], $state['allowanceSources']);
    expect($actual)->toBe($state);
    foreach ([['pastAllowances'], ['allowanceSources']] as $path) {
        $slot = hash('sha256', json_encode($path, JSON_THROW_ON_ERROR));
        expect(collect($queries)->flatten()->contains($slot))->toBeFalse();
    }
});

it('preserves default checkpoint reads for callers that need historical allowances', function (): void {
    $id = ($this->build)();
    $state = ['pastAllowances' => [55 => ['B' => 1.25]], 'allowanceSources' => [55 => ['B' => 'train']], 'metadata' => ['cursor' => 865]];
    $paths = $this->storage->checkpoint($id, $state);
    expect($this->storage->state($id, $paths))->toBe($state);
});

it('retains independently stored game allowances when compacting an old checkpoint', function (): void {
    $id = ($this->build)();
    $allowance = ['values' => [1 => ['EV' => ['B' => 1.25]]], 'sources' => [1 => ['EV' => ['B' => 'train']]]];
    $this->storage->put($id, 'game_allowance', 'allowance:55', $allowance, 55, '2025-01-01 23:00:00');
    $this->storage->checkpoint($id, ['pastAllowances' => [55 => $allowance['values']],
        'allowanceSources' => [55 => $allowance['sources']], 'metadata' => ['cursor' => 865]]);
    $paths = $this->storage->checkpoint($id, ['metadata' => ['cursor' => 866]]);
    expect($this->storage->get($id, 'game_allowance', 'allowance:55'))->toBe($allowance)
        ->and($this->storage->state($id, $paths))->toBe(['metadata' => ['cursor' => 866]]);
});

it('exports only durable preparation state while keeping ordinary forecast checkpoints compatible', function (?int $build, ?array $targets, bool $omit): void {
    $reader = new NhlCustomGamePredictionInputs();
    $work = ['phase' => 'history', 'cursor' => 865];
    if ($targets !== null) {
        $work['targets'] = $targets;
    }
    foreach (['durableBuildId' => $build, 'forecastWork' => $work,
        'pastAllowances' => [55 => [1 => ['EV' => ['B' => 1.25]]]],
        'allowanceSources' => [55 => [1 => ['EV' => ['B' => 'train']]]]] as $field => $value) {
        (new ReflectionProperty($reader, $field))->setValue($reader, $value);
    }
    $state = $reader->checkpointState();
    expect(array_key_exists('pastAllowances', $state))->toBe(! $omit)
        ->and(array_key_exists('allowanceSources', $state))->toBe(! $omit)
        ->and($state['forecastWork'])->toBe($work);
    // The writer can still read the current game's allowance before it has been saved.
    expect($reader->durableAllowance(55))->toBe(['values' => [1 => ['EV' => ['B' => 1.25]]],
        'sources' => [1 => ['EV' => ['B' => 'train']]]]);
})->with(['durable history' => [7, [], true], 'durable target' => [7, [55], false],
    'ordinary no targets' => [null, [], false], 'ordinary target' => [null, [55], false],
    'uninitialized durable' => [7, null, false]]);

it('releases the durable history pages allowance memory after its boundaries have been persisted', function (): void {
    $reader = new NhlCustomGamePredictionInputs();
    foreach (['durableBuildId' => 7, 'forecastWork' => ['targets' => [], 'phase' => 'history', 'cursor' => 865],
        'recent' => [101 => [['game_id' => 55]]], 'pastAllowances' => [55 => ['B' => 1.25]],
        'allowanceSources' => [55 => ['B' => 'train']]] as $field => $value) {
        (new ReflectionProperty($reader, $field))->setValue($reader, $value);
    }
    (new ReflectionMethod($reader, 'pruneForecastReferences'))->invoke($reader);
    expect((new ReflectionProperty($reader, 'pastAllowances'))->getValue($reader))->toBe([])
        ->and((new ReflectionProperty($reader, 'allowanceSources'))->getValue($reader))->toBe([])
        ->and($reader->checkpointState()['recent'])->toBe([101 => [['game_id' => 55]]])
        ->and($reader->checkpointState()['forecastWork']['cursor'])->toBe(865);
});

it('retains ordinary recent game allowances while removing unrelated older references', function (): void {
    $reader = new NhlCustomGamePredictionInputs();
    foreach (['recent' => [101 => [['game_id' => 55]]],
        'pastAllowances' => [55 => ['B' => 1.25], 54 => ['B' => 1.5]],
        'allowanceSources' => [55 => ['B' => 'train'], 54 => ['B' => 'recent']]] as $field => $value) {
        (new ReflectionProperty($reader, $field))->setValue($reader, $value);
    }
    (new ReflectionMethod($reader, 'pruneForecastReferences'))->invoke($reader);
    expect($reader->checkpointState()['pastAllowances'])->toBe([55 => ['B' => 1.25]])
        ->and($reader->checkpointState()['allowanceSources'])->toBe([55 => ['B' => 'train']]);
});

it('recovers a silent running admission under its execution lock without changing saved work', function (): void {
    $id = ($this->build)(['status' => 'running', 'phase' => 'history', 'cursor' => 865,
        'checkpoint' => '[]', 'updated_at' => now()->subMinutes(10)]);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $unique = app(\Illuminate\Bus\UniqueLock::class);
    expect($unique->acquire($job))->toBeTrue();
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    (new ReflectionMethod($this->inputs, 'recoverAbandonedAdmission'))->invoke($this->inputs, $before, true);
    $after = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($after->status)->toBe('queued')->and($after->cursor)->toBe(865)
        ->and($after->checkpoint)->toBe('[]')->and($after->phase)->toBe('history')
        ->and($after->scope_key)->toBe($before->scope_key)->and($after->source_signature)->toBe($before->source_signature)
        ->and($unique->acquire($job))->toBeTrue();
});

it('never recovers a running build whose normal execution lock is owned', function (): void {
    $id = ($this->build)(['status' => 'running', 'cursor' => 865, 'updated_at' => now()->subMinutes(10)]);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $unique = app(\Illuminate\Bus\UniqueLock::class);
    $unique->acquire($job);
    $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
    expect($lock->get())->toBeTrue();
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    (new ReflectionMethod($this->inputs, 'recoverAbandonedAdmission'))->invoke($this->inputs, $before, true);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before)
        ->and($unique->acquire($job))->toBeFalse();
    $lock->release();
});

it('retains healthy or intentionally inactive admission identities', function (array $changes): void {
    $id = ($this->build)(array_replace(['status' => 'running', 'cursor' => 865,
        'updated_at' => now()->subMinutes(10)], $changes));
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $unique = app(\Illuminate\Bus\UniqueLock::class);
    $unique->acquire($job);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    (new ReflectionMethod($this->inputs, 'recoverAbandonedAdmission'))->invoke($this->inputs, $before, true);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before)
        ->and($unique->acquire($job))->toBeFalse();
})->with(['recent progress' => [['updated_at' => '2026-12-29 11:59:00']], 'paused' => [['status' => 'paused']],
    'waiting on dependency' => [['status' => 'waiting']], 'queued' => [['status' => 'queued']],
    'failed' => [['status' => 'failed']], 'published' => [['status' => 'prepared']],
    'superseded' => [['status' => 'superseded']], 'stale' => [['stale' => true]],
    'claimed' => [['claim_token' => 'live-page']]]);

it('rechecks persisted progress rather than recovering from an outdated admission read', function (array $changes): void {
    $id = ($this->build)(['status' => 'running', 'cursor' => 865, 'updated_at' => now()->subMinutes(10)]);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $unique = app(\Illuminate\Bus\UniqueLock::class);
    $unique->acquire($job);
    $old = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update($changes);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    (new ReflectionMethod($this->inputs, 'recoverAbandonedAdmission'))->invoke($this->inputs, $old, true);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before)
        ->and($unique->acquire($job))->toBeFalse();
})->with(['new progress' => [['cursor' => 866, 'updated_at' => '2026-12-29 12:00:00']],
    'new claim' => [['claim_token' => 'new-page']], 'pause' => [['status' => 'paused']],
    'publication' => [['status' => 'prepared']], 'source supersession' => [['stale' => true]]]);

it('resumes at the verified prefix before a corrected historical game and preserves earlier database rows', function (int $changed, int $prefixCount): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 3) {
            break;
        }
    }
    expect(count($state['forecastWork']['history_sources']))->toBe(3);
    $prefixIds = array_slice([2024020001, 2024020002, 2024020003], 0, $prefixCount);
    $kept = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['player_history', 'history_global', 'game_allowance', 'history_checkpoint'])
        ->where(fn ($q) => $q->whereIn('source_game_id', $prefixIds)
            ->orWhere(fn ($allowance) => $allowance->where('role', 'game_allowance')->whereIn('entity_id', $prefixIds)))
        ->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    ($this->correctDraftSource)($f, $changed);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect(count($after['forecastWork']['history_sources']))->toBe($prefixCount + 1)
        ->and($after['forecastWork']['consumed_source_game_ids'])->toBe([$changed])
        ->and($after['forecastWork']['history_rewind']['source_game_ids'])->toBe([$changed]);
    $same = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('id', array_column($kept, 'id'))->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    expect($same)->toBe($kept);
    ($this->finishDraft)($f['reference']);
    ($this->finishDraft)($f['population']);
    $legacy = app(NhlCustomGamePredictionInputs::class);
    $legacy->beginQueuedForecast($this->model->id, '2025-10-03', [$f['game']->nhl_game_id => $f['lineup']], $f['game']->nhl_game_id);
    for ($page = 0; $page < 100; $page++) {
        if ($legacy->advanceQueuedForecast()['complete']) {
            break;
        }
    }
    $expected = $legacy->checkpointState()['forecastWork']['inputs'][$f['game']->nhl_game_id];
    $actual = $this->inputs->forecast($this->model, $f['game']);
    expect($this->contract->compare($this->contract->values($expected), $this->contract->values($actual['input'])))
        ->toMatchArray(['matches' => true, 'mismatch_count' => 0])
        ->and($this->contract->outcomes($actual['prediction']))
        ->toBe($this->contract->outcomes(app(NhlCustomGamePredictionEngine::class)->predict($expected)));
})->with(['first game' => [2024020001, 0], 'middle game' => [2024020002, 1], 'last game' => [2024020003, 2]]);

it('retains resume payloads through later current checkpoint replacement without copying their content', function (): void {
    $id = ($this->build)(['status' => 'running']);
    $game = ($this->game)();
    $history = [$game->nhl_game_id => 'history-a'];
    $fit = [2024020001 => 'fit-a'];
    $state = ['train' => [101 => ['EV' => ['games' => 7]]], 'recent' => [101 => [['game_id' => 55]]],
        'metadata' => ['prepared_history_cursor' => [$game->start_time_utc, $game->nhl_game_id]],
        'forecastWork' => ['history_sources' => $history, 'fit_sources' => $fit]];
    $paths = $this->storage->checkpoint($id, $state);
    $components = DB::table(NhlPreparedPredictionStorage::COMPONENTS)->count();
    $definition = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->definition_hash;
    $this->storage->retainHistoryCheckpoint($id, $paths, $game, $history, $fit, $definition);
    expect(DB::table(NhlPreparedPredictionStorage::COMPONENTS)->count())->toBe($components + 1);
    $this->storage->checkpoint($id, ['train' => [101 => ['EV' => ['games' => 8]]]]);
    $sources = [$game->nhl_game_id => ['game' => $game, 'history' => 'history-a', 'pending' => false]];
    expect($this->storage->historyCheckpointBefore($id, $sources, $fit, ['2025-10-02 00:00:00', 2025020002]))->toBe($state);
});

it('refuses a resume point whose source or fitted reference no longer matches', function (string $change): void {
    $id = ($this->build)(['status' => 'running']);
    $game = ($this->game)();
    $history = [$game->nhl_game_id => 'history-a'];
    $fit = [2024020001 => 'fit-a'];
    $state = ['metadata' => ['prepared_history_cursor' => [$game->start_time_utc, $game->nhl_game_id]],
        'forecastWork' => ['history_sources' => $history, 'fit_sources' => $fit]];
    $paths = $this->storage->checkpoint($id, $state);
    $definition = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->definition_hash;
    $this->storage->retainHistoryCheckpoint($id, $paths, $game, $history, $fit, $definition);
    $sources = [$game->nhl_game_id => ['game' => $game, 'history' => 'history-a', 'pending' => false]];
    $before = ['2025-10-02 00:00:00', 2025020002];
    switch ($change) {
        case 'changed history': $sources[$game->nhl_game_id]['history'] = 'corrected'; break;
        case 'pending history': $sources[$game->nhl_game_id]['pending'] = true; break;
        case 'removed history': $sources = []; break;
        case 'late imported history': $sources[2024020999] = ['game' => (object) ['start_time_utc' => '2025-01-01'], 'history' => 'late', 'pending' => false]; break;
        case 'changed fit': $fit[2024020001] = 'corrected-fit'; break;
        case 'different definition': DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['definition_hash' => 'changed']); break;
        case 'stale draft': DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['stale' => true]); break;
        case 'same boundary': $before = [$game->start_time_utc, $game->nhl_game_id]; break;
        case 'earlier boundary': $before = ['2025-09-01', 1]; break;
        case 'another build': $id = ($this->build)(['status' => 'running']); break;
    }
    expect($this->storage->historyCheckpointBefore($id, $sources, $fit, $before))->toBeNull();
})->with(['changed history', 'pending history', 'removed history', 'late imported history', 'changed fit',
    'different definition', 'stale draft', 'same boundary', 'earlier boundary', 'another build']);

it('distinguishes changed Train membership from a history-only timestamp correction', function (string $change): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 3) {
            break;
        }
    }
    $expectedPrefix = 1;
    if ($change === 'late inserted game') {
        $row = (array) DB::table('nhl_games')->where('nhl_game_id', 2024020002)->first();
        $row['nhl_game_id'] = 2024020010;
        $row['start_time_utc'] = '2024-10-02 20:00:00';
        DB::table('nhl_games')->insert($row);
        $f['sourceReads']->fixtures[2024020010] = $f['sourceReads']->fixtures[2024020002];
        $changed = 2024020010;
        $firstReplayed = 2024020010;
    } else {
        $changed = 2024020002;
        $firstReplayed = $change === 'removed game' ? 2024020003 : 2024020002;
        if ($change === 'removed game') {
            DB::table('nhl_games')->where('nhl_game_id', $changed)->update(['game_state' => 'FUT']);
        } elseif ($change === 'earlier timestamp') {
            DB::table('nhl_games')->where('nhl_game_id', $changed)->update(['start_time_utc' => '2024-11-02 22:00:00']);
        } else {
            DB::table('nhl_games')->where('nhl_game_id', $changed)->update(['start_time_utc' => '2024-11-02 23:30:00']);
            $firstReplayed = 2024020002;
        }
    }
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    if (in_array($change, ['late inserted game', 'removed game'], true)) {
        expect($after['forecastWork']['history_rewind']['fit_changed'])->toBeTrue()
            ->and(count($after['forecastWork']['history_sources']))->toBe(0)
            ->and($f['sourceReads']->games[2024020001])->toBe(1);

        return;
    }
    expect(count($after['forecastWork']['history_sources']))->toBe($expectedPrefix + 1)
        ->and($after['forecastWork']['consumed_source_game_ids'])->toBe([$firstReplayed])
        ->and($after['forecastWork']['history_rewind']['source_game_ids'])->toContain($changed)
        ->and($this->storage->get($f['reference'], 'history_global', 'global:2024020001'))->toHaveKeys(['metadata', 'parts']);
})->with(['late inserted game', 'removed game', 'earlier timestamp', 'later timestamp']);

it('anchors a compatible legacy running checkpoint before advancing without restarting its history', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 2) {
            break;
        }
    }
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['history_checkpoint', 'history_state'])->delete();
    $before = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->where('role', 'history_global')->where('entity_id', 2024020002)->value('component_hash');
    $this->inputs->advance($f['reference']);
    expect(count(($this->draftState)($f['reference'])['forecastWork']['history_sources']))->toBe(3);
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::LINKS, ['build_id' => $f['reference'],
        'role' => 'history_checkpoint', 'entity_id' => 2024020002]);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->where('role', 'history_global')->where('entity_id', 2024020002)->value('component_hash'))->toBe($before);
});

it('rolls back new resume links when a source change races the committed page fence', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 1) {
            break;
        }
    }
    $before = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['history_checkpoint', 'history_state'])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    $f['sourceReads']->onRead = function () use ($f): void {
        unset($f['sourceReads']->onRead);
        DB::table('nhl_games')->where('nhl_game_id', 2024020002)->increment('home_team_score');
    };
    // Force the next game through its source reader to exercise the real publication fence.
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('role', 'game_facts')->where('entity_id', 2024020002)->delete();
    $this->inputs->advance($f['reference']);
    $after = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['history_checkpoint', 'history_state'])->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    expect($after)->toBe($before)->and(count(($this->draftState)($f['reference'])['forecastWork']['history_sources']))->toBe(1);
});

it('reuses the verified population prefix for late results removals and timestamp corrections', function (string $change): void {
    $f = ($this->retainedDraft)();
    foreach ([2025020010 => '2025-10-01 12:00:00', 2025020011 => '2025-10-02 23:00:00'] as $id => $clock) {
        $row = (array) DB::table('nhl_games')->where('nhl_game_id', 2025020001)->first();
        $row['nhl_game_id'] = $id;
        $row['start_time_utc'] = $clock;
        $row['game_date'] = substr($clock, 0, 10);
        DB::table('nhl_games')->insert($row);
        $f['sourceReads']->fixtures[$id] = $f['sourceReads']->fixtures[2025020001];
    }
    ($this->finishDraft)($f['reference']);
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['population']);
        $state = ($this->draftState)($f['population']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 6) {
            break;
        }
    }
    expect(count($state['forecastWork']['history_sources']))->toBe(6);
    if ($change === 'late result') {
        $row = (array) DB::table('nhl_games')->where('nhl_game_id', 2025020001)->first();
        $row['nhl_game_id'] = 2025020012;
        $row['start_time_utc'] = '2025-10-01 20:00:00';
        DB::table('nhl_games')->insert($row);
        $f['sourceReads']->fixtures[2025020012] = $f['sourceReads']->fixtures[2025020001];
        $replayed = 2025020012;
    } elseif ($change === 'removed result') {
        DB::table('nhl_games')->where('nhl_game_id', 2025020001)->update(['game_state' => 'FUT']);
        $replayed = 2025020011;
    } else {
        $clock = $change === 'earlier timestamp' ? '2025-10-01 18:00:00' : '2025-10-02 23:30:00';
        DB::table('nhl_games')->where('nhl_game_id', 2025020001)->update(['start_time_utc' => $clock]);
        $replayed = $change === 'earlier timestamp' ? 2025020001 : 2025020011;
    }
    $kept = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['population'])
        ->where('role', 'history_global')->where('entity_id', 2025020010)->first();
    $this->inputs->advance($f['population']);
    $after = ($this->draftState)($f['population']);
    expect(count($after['forecastWork']['history_sources']))->toBe(5)
        ->and($after['forecastWork']['consumed_source_game_ids'])->toBe([$replayed])
        ->and($after['forecastWork']['history_rewind']['fit_changed'])->toBeFalse()
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->find($kept->id))->toEqual($kept);
})->with(['late result', 'removed result', 'earlier timestamp', 'later timestamp']);

it('chooses the earliest of multiple corrected games while retaining the earlier verified database prefix', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 3) {
            break;
        }
    }
    $kept = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->where('role', 'history_global')->where('entity_id', 2024020001)->first();
    ($this->correctDraftSource)($f, 2024020003);
    ($this->correctDraftSource)($f, 2024020002);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect($after['forecastWork']['history_rewind']['resume_boundary'][1])->toBe(2024020001)
        ->and($after['forecastWork']['consumed_source_game_ids'])->toBe([2024020002])
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->find($kept->id))->toEqual($kept);
});

it('keeps completed history when only a not yet processed games summary changes', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $state = ($this->draftState)($f['reference']);
        if (count($state['forecastWork']['history_sources'] ?? []) === 2) {
            break;
        }
    }
    $replays = $state['forecastWork']['history_replays'] ?? 0;
    ($this->correctDraftSource)($f, 2024020003);
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect(count($after['forecastWork']['history_sources']))->toBe(3)
        ->and($after['forecastWork']['history_replays'] ?? 0)->toBe($replays)
        ->and($after['forecastWork']['consumed_source_game_ids'])->toBe([2024020003]);
});

it('refuses corrupt or missing resume state rather than returning fabricated historical values', function (string $change): void {
    $id = ($this->build)(['status' => 'running']);
    $game = ($this->game)();
    $history = [$game->nhl_game_id => 'history-a'];
    $fit = [2024020001 => 'fit-a'];
    $state = ['metadata' => ['prepared_history_cursor' => [$game->start_time_utc, $game->nhl_game_id]],
        'forecastWork' => ['history_sources' => $history, 'fit_sources' => $fit]];
    $paths = $this->storage->checkpoint($id, $state);
    $definition = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id)->definition_hash;
    $this->storage->retainHistoryCheckpoint($id, $paths, $game, $history, $fit, $definition);
    $part = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'history_state')->first();
    if ($change === 'corrupt payload') {
        DB::table(NhlPreparedPredictionStorage::COMPONENTS)->where('hash', $part->component_hash)->update(['payload' => 'broken']);
    } else {
        DB::table(NhlPreparedPredictionStorage::LINKS)->where('id', $part->id)->delete();
    }
    $sources = [$game->nhl_game_id => ['game' => $game, 'history' => 'history-a', 'pending' => false]];
    expect(fn () => $this->storage->historyCheckpointBefore($id, $sources, $fit, ['2025-10-02 00:00:00', 2025020002]))
        ->toThrow(DomainException::class);
})->with(['corrupt payload', 'missing state field']);

it('freezes completed Train evidence and defers historical corrections without losing any committed history', function (bool $fit): void {
    $f = ($this->retainedDraft)(true);
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
        if ($row->checkpoint && count(($this->draftState)($row->id)['forecastWork']['history_sources'] ?? []) === 2) {
            break;
        }
    }
    $before = ($this->draftState)($f['reference']);
    $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['player_history', 'history_global', 'game_allowance'])->orderBy('id')->get();
    ($this->correctDraftSource)($f, 2024020001, $fit);
    $changed = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    expect(json_decode($changed->metadata, true)['deferred_source_game_ids'])->toBe([2024020001])
        ->and($changed->stale)->toBeFalsy();
    $this->inputs->advance($f['reference']);
    $after = ($this->draftState)($f['reference']);
    expect(count($after['forecastWork']['history_sources']))->toBe(3)
        ->and($after['forecastWork']['fit_sources'])->toBe($before['forecastWork']['fit_sources'])
        ->and($after['forecastWork']['history_replays'] ?? 0)->toBe($before['forecastWork']['history_replays'] ?? 0);
    foreach ($links as $link) {
        expect(DB::table(NhlPreparedPredictionStorage::LINKS)->find($link->id))->toEqual($link);
    }
})->with(['history-only correction' => false, 'Train-fit correction' => true]);

it('continues reading frozen facts while the live historical source is being repaired', function (): void {
    $f = ($this->retainedDraft)(true);
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
        if (data_get(json_decode($row->metadata, true), 'history_snapshot')) {
            break;
        }
    }
    $this->inputs->sourcesChanged(2024020003);
    ($this->finishDraft)($f['reference']);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference'])->status)->toBe('prepared')
        ->and(($this->source)(2024020003)->pending_token)->not->toBeNull();
    expect(count(($this->draftState)($f['reference'])['forecastWork']['history_sources']))->toBe(3);
});

it('reattaches retained boundary evidence and prepares only changed unread facts during recovery', function (bool $changedUnread): void {
    $f = ($this->retainedDraft)(true);
    $first = null;
    $second = null;
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
        if (! $row->checkpoint) {
            continue;
        }
        $state = ($this->draftState)($f['reference']);
        $count = count($state['forecastWork']['history_sources'] ?? []);
        if ($count === 1) {
            $first = $state;
        }
        if ($count === 2) {
            $second = $state;
        }
        if ($count === 3) {
            break;
        }
    }
    expect($first)->not->toBeNull();
    $expected = $changedUnread ? $second : $state;
    $reads = $f['sourceReads']->calls;
    $paths = $this->storage->checkpoint($f['reference'], $first);
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])
        ->whereIn('role', ['player_history', 'history_global', 'game_allowance'])->where('boundary', '>', '2024-11-01 23:00:00')->delete();
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update([
        'checkpoint' => json_encode($paths), 'status' => 'running', 'phase' => 'history', 'cursor' => 1]);
    if ($changedUnread) {
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update(['metadata' => json_encode(['allow_historical_refresh' => false])]);
        DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])->where('role', 'history_snapshot')->delete();
        ($this->correctDraftSource)($f, 2024020003);
    }
    $through = $changedUnread ? 2024020002 : 2024020003;
    $result = app(\App\Services\NhlPreparedPredictionHistory::class)->recover($f['reference'], $through);
    $actual = ($this->draftState)($f['reference']);
    expect($result)->toMatchArray(['processed' => $changedUnread ? 2 : 3, 'remaining' => $changedUnread ? 1 : 0, 'restored' => $changedUnread ? 1 : 2])
        ->and($f['sourceReads']->calls)->toBe($reads + (int) $changedUnread);
    foreach (['train', 'seasons', 'recent', 'league', 'teamTrain', 'teamSeason', 'teamRecent', 'pkDefenseSeasons', 'trainOpponents'] as $field) {
        expect($actual[$field])->toBe($expected[$field]);
    }
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])->where('role', 'history_global')->count())->toBe($changedUnread ? 2 : 3);
})->with(['all retained facts unchanged' => false, 'changed unread game' => true]);

it('refuses missing or corrupt retained payloads without adding replacement values', function (bool $corrupt): void {
    $id = ($this->build)();
    $records = [['slot' => 'old-record', 'value' => ['exact' => 42], 'entity' => 101]];
    $this->storage->putMany($id, 'player_history', $records);
    $hash = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'player_history')->value('component_hash');
    DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'player_history')->delete();
    if ($corrupt) {
        DB::table(NhlPreparedPredictionStorage::COMPONENTS)->where('hash', $hash)->update(['payload' => 'bad']);
    } else {
        DB::table(NhlPreparedPredictionStorage::COMPONENTS)->where('hash', $hash)->delete();
    }
    expect(fn () => $this->storage->reattachRetained($id, 'player_history', $records))->toThrow(DomainException::class);
    expect(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->where('role', 'player_history')->count())->toBe(0);
})->with(['missing' => false, 'corrupt' => true]);

it('does not run retained recovery concurrently with the existing preparation delivery', function (): void {
    $id = ($this->build)(['status' => 'running']);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 900);
    expect($lock->get())->toBeTrue();
    try {
        expect(fn () => app(\App\Services\NhlPreparedPredictionHistory::class)->recover($id, 2024020003))
            ->toThrow(DomainException::class, 'executing a page');
    } finally {
        $lock->release();
    }
});

it('keeps the published frozen reference and its population available after later historical repairs', function (): void {
    $f = ($this->retainedDraft)(true);
    ($this->finishDraft)($f['reference']);
    ($this->finishDraft)($f['population']);
    $before = ($this->draftState)($f['population']);
    ($this->correctDraftSource)($f, 2024020001, true);
    foreach ([$f['reference'], $f['population']] as $id) {
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
        expect($row->status)->toBe('prepared')->and($row->stale)->toBeFalsy()
            ->and(json_decode($row->metadata, true)['deferred_source_game_ids'])->toBe([2024020001]);
    }
    $count = DB::table(NhlPreparedPredictionStorage::BUILDS)->count();
    $population = $this->inputs->request($this->model, $f['game']);
    expect($population)->toBe($f['population'])
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->count())->toBe($count)
        ->and((int) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($population)->reference_id)->toBe($f['reference'])
        ->and(($this->draftState)($f['population']))->toBe($before);
});

it('pins a populations committed game and keeps advancing after its historical source changes', function (): void {
    $f = ($this->retainedDraft)(true);
    ($this->finishDraft)($f['reference']);
    for ($page = 0; $page < 30; $page++) {
        $this->inputs->advance($f['population']);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        if (data_get(json_decode($row->metadata, true), 'history_snapshot')) {
            break;
        }
    }
    $before = ($this->draftState)($f['population']);
    ($this->correctDraftSource)($f, 2025020001);
    ($this->finishDraft)($f['population']);
    $after = ($this->draftState)($f['population']);
    expect($after['forecastWork']['history_sources'])->toBe($before['forecastWork']['history_sources'])
        ->and($after['train'])->toBe($before['train'])
        ->and($after['forecastWork']['history_replays'] ?? 0)->toBe($before['forecastWork']['history_replays'] ?? 0);
});

it('rolls back recovery when source evidence changes while unread facts are being prepared', function (): void {
    $f = ($this->retainedDraft)();
    for ($page = 0; $page < 60; $page++) {
        $this->inputs->advance($f['reference']);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
        if ($row->checkpoint && count(($this->draftState)($row->id)['forecastWork']['history_sources'] ?? []) === 1) {
            break;
        }
    }
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['reference'])->update([
        'metadata' => json_encode(['allow_historical_refresh' => false])]);
    ($this->correctDraftSource)($f, 2024020003);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])->orderBy('id')->get();
    $f['sourceReads']->onRead = function (object $game): void {
        if ((int) $game->nhl_game_id === 2024020003) {
            DB::table('nhl_games')->where('nhl_game_id', 2024020003)->increment('home_team_score');
        }
    };
    expect(fn () => app(\App\Services\NhlPreparedPredictionHistory::class)->recover($f['reference'], 2024020002))
        ->toThrow(DomainException::class, 'changed while unread facts');
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']))->toEqual($before)
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['reference'])->orderBy('id')->get())->toEqual($links);
});

it('publishes a historical correction without locking or writing the frozen build', function (): void {
    $f = ($this->retainedDraft)(true);
    ($this->finishDraft)($f['reference']);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    $beforeAdmissions = Bus::dispatched(QueueNhlPreparedPredictionInputsJob::class)->count();
    $this->inputs->sourcesChanged(2024020001);
    DB::table('nhl_games')->where('nhl_game_id', 2024020001)->increment('home_team_score');
    $this->inputs->sourceReady(2024020001, '20242025');
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']))->toEqual($before)
        ->and(($this->source)(2024020001)->pending_token)->toBeNull()
        ->and(Bus::dispatched(QueueNhlPreparedPredictionInputsJob::class)->count())->toBe($beforeAdmissions);
    Bus::assertDispatched(\App\Jobs\RecordNhlPreparedSourceChangeJob::class,
        fn ($job): bool => $job->buildId === $f['reference'] && $job->gameId === 2024020001 && $job->queue === 'games-processing');
    $notice = Bus::dispatched(\App\Jobs\RecordNhlPreparedSourceChangeJob::class)->first(fn ($job): bool => $job->buildId === $f['reference']);
    $notice->handle(app(\App\Services\NhlPreparedPredictionHistory::class));
    $after = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']);
    expect(json_decode($after->metadata, true)['deferred_source_game_ids'])->toBe([2024020001])
        ->and($after->checkpoint)->toBe($before->checkpoint)->and($after->status)->toBe('prepared');
    $notice->handle(app(\App\Services\NhlPreparedPredictionHistory::class));
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['reference']))->toEqual($after);
});

it('retains committed preparation when PostgreSQL asks a delivery to retry', function (string $state, string $kind): void {
    $id = ($this->build)(['kind' => $kind, 'status' => 'running', 'phase' => 'history', 'cursor' => 10]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    $pdo = new PDOException('retryable database conflict');
    $pdo->errorInfo = [$state, 7, 'retryable database conflict'];
    $error = new \Illuminate\Database\QueryException('pgsql', 'select 1', [], $pdo);
    $reads = 0;
    $armed = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$reads, &$armed, $error): void {
        if ($armed && str_contains($query, 'from "nhl_prepared_prediction_builds"') && str_starts_with($query, 'select')) {
            $reads++;
            if ($reads === 2) {
                $armed = false;
                throw $error;
            }
        }
    });
    $queueJob = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldReceive('release')->once()->with(5);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true);
    $job->setJob($queueJob);
    $job->handle($this->inputs);
    expect($armed)->toBeFalse()
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
})->with(['deadlock page' => ['40P01', 'reference'], 'serialization page' => ['40001', 'reference'],
    'deadlock final inputs' => ['40P01', 'engine'], 'serialization final inputs' => ['40001', 'engine']]);

it('does not hide a nonretryable database failure', function (): void {
    $id = ($this->build)(['status' => 'running']);
    $pdo = new PDOException('real data error');
    $pdo->errorInfo = ['23505', 7, 'real data error'];
    $error = new \Illuminate\Database\QueryException('pgsql', 'select 1', [], $pdo);
    $reads = 0;
    $armed = true;
    DB::connection()->beforeExecuting(function (string $query) use (&$reads, &$armed, $error): void {
        if ($armed && str_contains($query, 'from "nhl_prepared_prediction_builds"') && str_starts_with($query, 'select') && ++$reads === 2) {
            $armed = false;
            throw $error;
        }
    });
    $queueJob = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
    $queueJob->shouldNotReceive('release');
    $job = new BuildNhlPreparedPredictionInputsJob($id);
    $job->setJob($queueJob);
    expect(fn () => $job->handle($this->inputs))->toThrow(\Illuminate\Database\QueryException::class);
});

it('resumes only the selected deadlock checkpoint and preserves its component ownership', function (): void {
    $id = ($this->build)(['status' => 'failed', 'phase' => 'history', 'cursor' => 3990, 'total' => 4577,
        'last_error' => 'SQLSTATE[40P01]: Deadlock detected']);
    $paths = $this->storage->checkpoint($id, ['history' => ['saved' => 3990]]);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['checkpoint' => json_encode($paths)]);
    $before = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->get();
    expect($this->inputs->retryDeadlockedBuild($id))->toBeTrue();
    $after = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($after->status)->toBe('queued')->and($after->cursor)->toBe(3990)->and($after->checkpoint)->toBe(json_encode($paths))
        ->and($after->last_error)->toBeNull()->and(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->get())->toEqual($before);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class, fn ($job): bool => $job->buildId === $id);
});

it('does not restart unrelated or deliberately inactive preparation', function (array $changes): void {
    $id = ($this->build)(array_replace(['status' => 'failed', 'last_error' => 'SQLSTATE[40P01]: Deadlock detected'], $changes));
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->retryDeadlockedBuild($id))->toBeFalse()
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
    Bus::assertNothingDispatched();
})->with(['not a deadlock' => [['last_error' => 'Missing source data']], 'paused' => [['status' => 'paused']],
    'active' => [['status' => 'running']], 'published' => [['status' => 'prepared']], 'stale' => [['stale' => true]],
    'claimed' => [['claim_token' => 'owner']], 'changed definition' => [['definition_hash' => 'changed']]]);

it('coalesces a deadlocked failure into its already running replacement', function (): void {
    $id = ($this->build)(['status' => 'failed', 'last_error' => 'SQLSTATE[40P01]: Deadlock detected']);
    $old = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    ($this->build)(['scope_key' => $old->scope_key, 'source_signature' => hash('sha256', 'replacement-source'), 'status' => 'running']);
    expect($this->inputs->retryDeadlockedBuild($id))->toBeFalse()
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($old);
    Bus::assertNothingDispatched();
});

it('does not clear a newer repair token after source hashing finishes', function (): void {
    $game = ($this->game)();
    ($this->baseline)($game);
    $this->inputs->sourcesChanged($game->nhl_game_id);
    $firstToken = ($this->source)($game->nhl_game_id)->pending_token;
    $armed = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$armed, $game): void {
        if ($armed && str_starts_with($sql, 'select * from "nhl_games"')) {
            $armed = false;
            $this->inputs->sourcesChanged($game->nhl_game_id);
        }
    });
    $this->inputs->sourceReady($game->nhl_game_id, (string) $game->season_id);
    expect($armed)->toBeFalse()->and(($this->source)($game->nhl_game_id)->pending_token)->not->toBeNull()
        ->and(($this->source)($game->nhl_game_id)->pending_token)->not->toBe($firstToken);
    Bus::assertNothingDispatched();
});

describe('finished frozen population reuse', function (): void {
    beforeEach(function (): void {
        $this->finishedPopulation = function (): array {
            $fixture = ($this->retainedDraft)(true);
            ($this->finishDraft)($fixture['reference']);
            ($this->finishDraft)($fixture['population']);

            return $fixture;
        };
        $this->emptyPopulationDuplicate = function (array $fixture, array $extra = []): int {
            $row = (array) DB::table(NhlPreparedPredictionStorage::BUILDS)->find($fixture['population']);
            unset($row['id']);

            return (int) DB::table(NhlPreparedPredictionStorage::BUILDS)->insertGetId([
                ...$row, 'source_signature' => str_repeat('b', 64), 'status' => 'queued', 'phase' => 'queued',
                'cursor' => 0, 'total' => null, 'checkpoint' => null, 'published_at' => null,
                'metadata' => json_encode(['urgent' => true]), ...$extra,
            ]);
        };
    });

    it('reuses the published population while a historical source is pending without reading or rebuilding facts', function (): void {
        $f = ($this->finishedPopulation)();
        $before = DB::table(NhlPreparedPredictionStorage::LINKS)->orderBy('id')->get();
        $reads = $f['sourceReads']->calls;
        $this->inputs->sourcesChanged(2024020001);
        expect($this->inputs->request($this->model, $f['game']))->toBe($f['population'])
            ->and($f['sourceReads']->calls)->toBe($reads)
            ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->orderBy('id')->get())->toEqual($before);
    });

    it('keeps distinct cutoff scopes separate from the finished population', function (): void {
        $f = ($this->finishedPopulation)();
        $old = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        $cutoff = CarbonImmutable::parse($old->source_cutoff_at)->subDay()->toDateTimeString();
        $next = $this->inputs->request($this->model, $f['game'], $cutoff);
        expect($next)->not->toBe($f['population'])
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($next)->source_cutoff_at)->toBe($cutoff)
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']))->toEqual($old);
    });

    it('continues a later cutoff with the frozen nontraining prefix after older live corrections', function (): void {
        $f = ($this->finishedPopulation)();
        $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        $saved = $this->inputs->sourceVersions($f['population']);
        ($this->correctDraftSource)($f, 2025020001);
        $reads = $f['sourceReads']->calls;
        $cutoff = CarbonImmutable::parse($before->source_cutoff_at)->addDay()->toDateTimeString();
        $target = ($this->game)(2025020005, '2025-10-05');
        $next = $this->inputs->request($this->model, $target, $cutoff);
        $this->inputs->advance($next);
        $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($next);
        $state = ($this->draftState)($next);
        expect(json_decode($row->metadata, true))->toHaveKey('inherited_history_build_id', $f['population']);
        expect($next)->not->toBe($f['population'])
            ->and($this->inputs->sourceVersions($next)[2025020001]['history'])->toBe($saved[2025020001]['history'])
            ->and($state['forecastWork']['history_replays'] ?? 0)->toBe(0)
            ->and($f['sourceReads']->calls)->toBe($reads)
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population'])->checkpoint)->toBe($before->checkpoint);
    });

    it('does not inherit a frozen prefix into an explicit historical correction pass', function (): void {
        $f = ($this->finishedPopulation)();
        $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        $cutoff = CarbonImmutable::parse($before->source_cutoff_at)->addDay()->toDateTimeString();
        $target = ($this->game)(2025020005, '2025-10-05');
        $next = $this->inputs->request($this->model, $target, $cutoff);
        DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $next)
            ->update(['metadata' => json_encode(['allow_historical_refresh' => true])]);
        $this->inputs->advance($next);
        $metadata = json_decode(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($next)->metadata, true);
        expect($metadata)->not->toHaveKey('inherited_history_build_id');
    });

    it('does not treat an earlier finished cutoff as readiness for a later cutoff', function (): void {
        $f = ($this->retainedDraft)(true);
        ($this->finishDraft)($f['reference']);
        $cutoff = CarbonImmutable::parse($f['game']->start_time_utc)->subDay()->toDateTimeString();
        $early = $this->inputs->request($this->model, $f['game'], $cutoff);
        ($this->finishDraft)($early);
        expect($this->inputs->request($this->model, $f['game']))->toBe($f['population'])
            ->and($f['population'])->not->toBe($early)
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($early)->status)->toBe('prepared');
    });

    it('keeps different model bucket definitions out of the finished population', function (): void {
        $f = ($this->finishedPopulation)();
        $old = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        $this->model->update(['model_version' => 'different-bucket-definition']);
        $next = $this->inputs->request($this->model, $f['game']);
        expect($next)->not->toBe($f['population'])
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($next)->definition_hash)->not->toBe($old->definition_hash)
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']))->toEqual($old);
    });

    it('gives an explicitly paused or correction pass draft its existing admission identity', function (string $mode): void {
        $f = ($this->finishedPopulation)();
        $draft = ($this->emptyPopulationDuplicate)($f, $mode === 'paused' ? ['status' => 'paused']
            : ['metadata' => json_encode(['allow_historical_refresh' => true])]);
        expect($this->inputs->request($this->model, $f['game']))->toBe($draft);
    })->with(['paused', 'explicit refresh']);

    it('prefers the finished population over an empty duplicate during ordinary admission', function (): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f);
        expect($this->inputs->request($this->model, $f['game']))->toBe($f['population'])
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate)->checkpoint)->toBeNull();
    });

    it('recovers an empty duplicate and readmits its waiting game using the original cutoff and options', function (): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f);
        $parent = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
        $child = ($this->build)(['kind' => 'engine', 'reference_id' => $duplicate, 'nhl_game_id' => $f['game']->nhl_game_id,
            'status' => 'waiting', 'phase' => 'pregame', 'metadata' => json_encode([
                'urgent' => true, 'boxscore' => true, 'overrides' => ['home' => ['starter' => 802]],
            ])]);
        $links = DB::table(NhlPreparedPredictionStorage::LINKS)->orderBy('id')->get();
        $reads = $f['sourceReads']->calls;
        expect($this->inputs->reuseFinishedPopulation($duplicate))->toBe($f['population']);
        foreach ([$duplicate, $child] as $id) {
            $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
            expect($row->status)->toBe('superseded')->and($row->stale)->toBeTruthy()
                ->and(json_decode($row->metadata, true)['reused_population_id'])->toBe($f['population']);
        }
        expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']))->toEqual($parent)
            ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->orderBy('id')->get())->toEqual($links)
            ->and($f['sourceReads']->calls)->toBe($reads);
        $replacement = DB::table(NhlPreparedPredictionStorage::BUILDS)->where('kind', 'engine')
            ->where('reference_id', $f['population'])->where('nhl_game_id', $f['game']->nhl_game_id)->first();
        $options = json_decode($replacement->metadata, true);
        expect($replacement->source_cutoff_at)->toBe($parent->source_cutoff_at)
            ->and($options['urgent'])->toBeTrue()->and($options['boxscore'])->toBeTrue()
            ->and($options['overrides'])->toBe(['home' => ['starter' => 802]]);
        Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class,
            fn ($job): bool => $job->buildId === $replacement->id && $job->urgent);
        Bus::assertNotDispatched(QueueNhlPreparedPredictionInputsJob::class);
        Bus::assertNotDispatched(\App\Jobs\BuildNhlPregameContextDayBatchJob::class);
        $count = Bus::dispatched(BuildNhlPreparedPredictionInputsJob::class)->count();
        expect($this->inputs->reuseFinishedPopulation($duplicate))->toBeNull()
            ->and(Bus::dispatched(BuildNhlPreparedPredictionInputsJob::class)->count())->toBe($count);
    });

    it('retires an empty duplicate in a normal delivery without entering history calculation', function (): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f);
        $reads = $f['sourceReads']->calls;
        expect($this->inputs->advance($duplicate))->toBeTrue()
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate)->status)->toBe('superseded')
            ->and($f['sourceReads']->calls)->toBe($reads);
    });

    it('preserves drafts with progress explicit controls or active ownership during recovery', function (array $extra): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f, $extra);
        $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate);
        expect($this->inputs->reuseFinishedPopulation($duplicate))->toBeNull()
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate))->toEqual($before);
    })->with([
        'checkpoint exists' => [['checkpoint' => '[]']], 'cursor progressed' => [['cursor' => 1]],
        'paused' => [['status' => 'paused']], 'running' => [['status' => 'running']],
        'failed' => [['status' => 'failed']], 'stale' => [['stale' => true]],
        'claimed' => [['claim_token' => '00000000-0000-4000-8000-000000000001']],
        'explicit correction' => [['metadata' => json_encode(['allow_historical_refresh' => true])]],
    ]);

    it('does not recover while the duplicate delivery owns its normal execution fence', function (): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f);
        $job = new BuildNhlPreparedPredictionInputsJob($duplicate, true);
        $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
        expect($lock->get())->toBeTrue();
        try {
            expect($this->inputs->reuseFinishedPopulation($duplicate))->toBeNull();
        } finally {
            $lock->release();
        }
        expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate)->status)->toBe('queued');
    });

    it('retains a duplicate whose child is executing rather than superseding active work', function (): void {
        $f = ($this->finishedPopulation)();
        $duplicate = ($this->emptyPopulationDuplicate)($f);
        $child = ($this->build)(['kind' => 'engine', 'reference_id' => $duplicate, 'status' => 'running']);
        expect($this->inputs->reuseFinishedPopulation($duplicate))->toBeNull()
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($child)->status)->toBe('running')
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($duplicate)->status)->toBe('queued');
    });

    it('reports corrupt retained evidence instead of silently building another population', function (): void {
        $f = ($this->finishedPopulation)();
        $link = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['population'])->where('role', 'history_snapshot')->first();
        DB::table(NhlPreparedPredictionStorage::COMPONENTS)->where('hash', $link->component_hash)->update(['payload' => 'broken']);
        $count = DB::table(NhlPreparedPredictionStorage::BUILDS)->count();
        expect(fn () => $this->inputs->request($this->model, $f['game']))->toThrow(DomainException::class)
            ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->count())->toBe($count);
    });
});

it('records delivery ownership before loading saved history', function (): void {
    $id = ($this->abandoned)();
    expect($this->inputs->beginDelivery($id, 0))->toBeTrue();
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    $delivery = json_decode($row->metadata, true)['delivery'];
    expect($delivery['state'])->toBe('running')->and($delivery['phase'])->toBe('Loading saved history')
        ->and($delivery['deadline_at'])->toBe(now()->addSeconds(180)->toIso8601String())
        ->and($row->cursor)->toBe(0)->and($row->checkpoint)->toBeNull();
});

it('rejects obsolete delivery generations before any calculation', function (): void {
    $id = ($this->abandoned)([], ['generation' => 2]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->beginDelivery($id, 1))->toBeFalse()
        ->and($this->inputs->advance($id, 1))->toBeTrue()
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
});

it('gives replacement deliveries distinct uniqueness while preserving legacy identities', function (): void {
    expect((new BuildNhlPreparedPredictionInputsJob(5, true))->uniqueId())->toBe('5:1')
        ->and((new BuildNhlPreparedPredictionInputsJob(5, true, 1))->uniqueId())->toBe('5:1:generation:1')
        ->and((new BuildNhlPreparedPredictionInputsJob(5, true, 2))->uniqueId())->toBe('5:1:generation:2');
});

it('recovers an abandoned queued delivery without deleting its old unique lock', function (): void {
    $id = ($this->abandoned)();
    $old = new BuildNhlPreparedPredictionInputsJob($id, true);
    $unique = app(\Illuminate\Bus\UniqueLock::class);
    expect($unique->acquire($old))->toBeTrue();
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([$id]);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class,
        fn ($job): bool => $job->buildId === $id && $job->urgent && $job->generation === 1);
    expect($unique->acquire($old))->toBeFalse()
        ->and($unique->acquire(new BuildNhlPreparedPredictionInputsJob($id, true, 1)))->toBeFalse();
});

it('preserves committed history and component links during delivery recovery', function (): void {
    $id = ($this->abandoned)(['status' => 'running', 'phase' => 'history', 'cursor' => 3900,
        'claim_token' => 'expired', 'lease_expires_at' => now()->subMinutes(5)],
        ['generation' => 1, 'deadline_at' => now()->subMinutes(4)->toIso8601String()]);
    $state = ['metadata' => ['prepared_history_cursor' => ['2026-12-28 23:00:00', 3900]]];
    $paths = $this->storage->checkpoint($id, $state);
    DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $id)->update(['checkpoint' => json_encode($paths)]);
    $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->get();
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([$id]);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($row->cursor)->toBe(3900)->and($row->phase)->toBe('history')->and($row->checkpoint)->toBe(json_encode($paths))
        ->and($row->claim_token)->toBeNull()->and($row->status)->toBe('queued')
        ->and($this->storage->state($id, $paths))->toBe($state)
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $id)->get())->toEqual($links);
});

it('leaves an executing build alone even when its observation is old', function (): void {
    $id = ($this->abandoned)();
    $job = new BuildNhlPreparedPredictionInputsJob($id);
    $lock = Cache::lock($job->middleware()[0]->getLockKey($job), 180);
    expect($lock->get())->toBeTrue();
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([])
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
    $lock->release();
});

it('retains inactive terminal and prerequisite waiting builds during recovery', function (string $status): void {
    $id = ($this->abandoned)(['status' => $status]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([])
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
})->with(['paused', 'failed', 'prepared', 'waiting', 'superseded']);

it('does not recover a delivery with a current deadline', function (): void {
    $id = ($this->abandoned)([], ['generation' => 1, 'deadline_at' => now()->addMinute()->toIso8601String()]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
});

it('does not recover a recent admission which has not started yet', function (): void {
    $id = ($this->abandoned)(['updated_at' => now()]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
});

it('retains a live database claim even after the execution cache lock disappeared', function (): void {
    $id = ($this->abandoned)(['claim_token' => 'live', 'lease_expires_at' => now()->addMinute()],
        ['deadline_at' => now()->subMinute()->toIso8601String()]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
});

it('does not recover a stale or definition incompatible build', function (array $changes): void {
    $id = ($this->abandoned)($changes);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
})->with(['stale' => [['stale' => true]], 'definition' => [['definition_hash' => str_repeat('f', 64)]]]);

it('does not implicitly resume disabled ordinary maintenance', function (): void {
    $id = ($this->build)(['updated_at' => now()->subMinutes(10)]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
});

it('stops repeated stopped deliveries at the same checkpoint with an actionable failure', function (): void {
    $checkpoint = hash('sha256', json_encode(['queued', 0, null], JSON_THROW_ON_ERROR));
    $id = ($this->abandoned)([], ['generation' => 3, 'recoveries' => 3, 'recovery_checkpoint' => $checkpoint,
        'phase' => 'Loading saved history', 'deadline_at' => now()->subMinute()->toIso8601String()]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($row->status)->toBe('failed')->and($row->last_error)->toContain('same checkpoint', 'Loading saved history');
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
});

it('resets the recovery budget after genuine committed progress', function (): void {
    $id = ($this->abandoned)(['phase' => 'history', 'cursor' => 3901],
        ['generation' => 3, 'recoveries' => 3, 'recovery_checkpoint' => 'older-checkpoint']);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([$id]);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($row->status)->toBe('queued')->and(json_decode($row->metadata, true)['delivery']['recoveries'])->toBe(1);
});

it('does not replace a recovered delivery again during the admission grace period', function (): void {
    $id = ($this->abandoned)();
    $this->inputs->recoverAbandonedBuilds([$id]);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    expect(Bus::dispatched(BuildNhlPreparedPredictionInputsJob::class))->toHaveCount(1);
});

it('dispatches the persisted generation for ordinary wakeups', function (): void {
    $id = ($this->abandoned)([], ['generation' => 7]);
    $this->inputs->dispatchBuild($id, true);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class,
        fn ($job): bool => $job->buildId === $id && $job->generation === 7 && $job->urgent);
});

it('makes a late old worker failure harmless to the replacement', function (): void {
    $id = ($this->abandoned)([], ['generation' => 2]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    (new BuildNhlPreparedPredictionInputsJob($id, true, 1))->failed(new RuntimeException('old worker'));
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
});

it('makes late old delivery completion harmless to the replacement', function (): void {
    $id = ($this->abandoned)([], ['generation' => 2]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    $this->inputs->finishDelivery($id, 1);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
});

it('never enters historical calculation from an obsolete queued job', function (): void {
    $id = ($this->abandoned)([], ['generation' => 2]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    $job = new BuildNhlPreparedPredictionInputsJob($id, true, 1);
    $job->handle($this->inputs);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
    Http::assertNothingSent();
});

it('keeps intentionally paused work intact when a delivery finishes late', function (): void {
    $id = ($this->abandoned)(['status' => 'paused'], ['generation' => 1]);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->beginDelivery($id, 1))->toBeFalse();
    $this->inputs->finishDelivery($id, 1);
    expect(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
});

it('restores a many player checkpoint in bounded decode pages without changing values', function (): void {
    $id = ($this->build)();
    $state = ['train' => []];
    foreach (range(1, 60) as $player) {
        $state['train'][$player] = ['sat' => $player, 'goals' => $player % 4];
    }
    $paths = $this->storage->checkpoint($id, $state);
    DB::enableQueryLog();
    expect($this->storage->state($id, $paths))->toBe($state);
    $reads = collect(DB::getQueryLog())->filter(fn ($q): bool => str_contains($q['query'], 'inner join')
        && str_contains($q['query'], NhlPreparedPredictionStorage::COMPONENTS))->count();
    DB::disableQueryLog();
    expect($reads)->toBe(3);
});

it('retains ready deliveries rather than replacing jobs merely waiting for capacity', function (): void {
    config(['queue.default' => 'redis']);
    $id = ($this->abandoned)();
    $payload = json_encode(['data' => ['commandName' => BuildNhlPreparedPredictionInputsJob::class,
        'command' => serialize(new BuildNhlPreparedPredictionInputsJob($id, true))]], JSON_THROW_ON_ERROR);
    $redis = Mockery::mock();
    $redis->shouldReceive('llen')->andReturn(1);
    $redis->shouldReceive('zcard')->andReturn(0);
    $redis->shouldReceive('lrange')->andReturn([$payload]);
    $redis->shouldReceive('zrange')->andReturn([]);
    \Illuminate\Support\Facades\Redis::shouldReceive('connection')->andReturn($redis);
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
});

it('does not infer a missing delivery when queue inspection is unavailable', function (): void {
    config(['queue.default' => 'redis']);
    $id = ($this->abandoned)();
    \Illuminate\Support\Facades\Redis::shouldReceive('connection')->andThrow(new RuntimeException('unavailable'));
    expect($this->inputs->recoverAbandonedBuilds([$id]))->toBe([]);
    Bus::assertNotDispatched(BuildNhlPreparedPredictionInputsJob::class);
});

it('exposes recorded delivery state through health without dispatching from the read', function (): void {
    $id = ($this->abandoned)();
    expect($this->inputs->beginDelivery($id, 0))->toBeTrue();
    $this->assertDatabaseHas(NhlPreparedPredictionStorage::BUILDS, ['id' => $id, 'status' => 'queued']);
    $this->actingAs(($this->admin)());
    $response = $this->getJson('/admin/nhl-sat-models/pregame/health')->assertOk();
    $build = collect($response->json('prepared_inputs.0.builds'))->firstWhere('id', $id);
    expect($build['delivery']['state'])->toBe('running')
        ->and($build['delivery']['phase'])->toBe('Loading saved history')
        ->and($build['delivery']['generation'])->toBe(0)->and($build)->not->toHaveKey('metadata');
    Bus::assertNothingDispatched();
});

it('retries only explicitly selected stopped deliveries after an implementation correction', function (): void {
    $id = ($this->abandoned)(['status' => 'failed', 'phase' => 'history', 'cursor' => 3900,
        'last_error' => 'Repeated delivery failure at the same checkpoint. Loading saved history.', 'updated_at' => now()],
        ['generation' => 4, 'recoveries' => 4, 'state' => 'failed']);
    expect($this->inputs->recoverAbandonedBuilds([$id], true))->toBe([$id]);
    $row = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($row->status)->toBe('queued')->and($row->cursor)->toBe(3900)
        ->and(json_decode($row->metadata, true)['delivery']['recoveries'])->toBe(1);
    Bus::assertDispatched(BuildNhlPreparedPredictionInputsJob::class,
        fn ($job): bool => $job->buildId === $id && $job->generation === 5);
});

it('requires selected identities before retrying stopped preparation', function (): void {
    expect(fn () => $this->inputs->recoverAbandonedBuilds(null, true))->toThrow(InvalidArgumentException::class);
    Bus::assertNothingDispatched();
});

it('does not interpret unrelated failures as abandoned deliveries on explicit recovery', function (): void {
    $id = ($this->abandoned)(['status' => 'failed', 'last_error' => 'Missing verified source facts.']);
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id);
    expect($this->inputs->recoverAbandonedBuilds([$id], true))->toBe([])
        ->and(DB::table(NhlPreparedPredictionStorage::BUILDS)->find($id))->toEqual($before);
});

it('finishes matchup summaries without restoring or rewriting completed player checkpoints', function (): void {
    $f = ($this->retainedDraft)(true);
    ($this->finishDraft)($f['reference']);
    for ($page = 0; $page < 50; $page++) {
        $this->inputs->advance($f['population']);
        if (DB::table(NhlPreparedPredictionStorage::BUILDS)->where('id', $f['population'])->value('phase') === 'matchup') {
            break;
        }
    }
    $before = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
    expect($before->phase)->toBe('matchup');
    $links = DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['population'])->where('role', 'checkpoint')->get();
    DB::enableQueryLog();
    $this->inputs->advance($f['population']);
    $reads = collect(DB::getQueryLog())->filter(fn ($q): bool => str_contains($q['query'], 'inner join')
        && in_array('checkpoint', $q['bindings'], true));
    DB::disableQueryLog();
    expect($reads)->toHaveCount(1);
    foreach ($reads as $query) {
        expect($query['bindings'])->toHaveCount(3);
    }
    $after = DB::table(NhlPreparedPredictionStorage::BUILDS)->find($f['population']);
    expect($after->status)->toBe('prepared')->and($after->checkpoint)->toBe($before->checkpoint)
        ->and(DB::table(NhlPreparedPredictionStorage::LINKS)->where('build_id', $f['population'])->where('role', 'checkpoint')->get())->toEqual($links);
});
