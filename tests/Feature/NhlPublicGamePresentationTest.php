<?php

declare(strict_types=1);

use App\Jobs\RefreshNhlPublicGamePageJob;
use App\Models\NhlGame;
use App\Models\User;
use App\Services\NhlAnticipatedLineupPayload;
use App\Services\NhlGameLiveContext;
use App\Services\NhlGamePredictionHistory;
use App\Services\NhlPublicGamePage;
use App\Services\NhlPublicGamePlayerContext;
use App\Services\NhlPublicGamePresentation;
use App\Services\NhlStartingGoalieSelector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    config(['cache.default' => 'array']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->mock(NhlGameLiveContext::class)->shouldReceive('publicDetail')->andReturnNull();
    $this->mock(NhlStartingGoalieSelector::class)->shouldReceive('select')->andReturnNull();
    $this->target = NhlGame::create(['nhl_game_id' => 2026020655, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2027-01-02', 'game_dow' => 'Sat', 'game_month' => 'Jan', 'game_state' => 'FUT',
        'start_time_utc' => '2027-01-02 20:30:00', 'home_team_id' => 17, 'away_team_id' => 22,
        'home_team_abbrev' => 'DET', 'away_team_abbrev' => 'EDM']);
    $this->presenter = app(NhlPublicGamePresentation::class);
    $this->player = fn (int $id = 101): array => ['nhl_player_id' => $id, 'player_name' => 'Player '.$id, 'line_key' => 'F1',
        'projection_source' => 'custom', 'model_run_id' => 9, 'toi_seconds' => 1200,
        'projected_sat' => 7.25, 'projected_sog' => 3.5, 'projected_goals' => .25,
        'projected_sat_per_60' => 21.75, 'projected_sog_per_60' => 10.5, 'projected_goals_per_60' => .75,
        'strengths' => array_fill_keys(['EV', 'PP', 'PK'], ['sat' => 2.4, 'sog' => 1.1, 'goals' => .08, 'seconds' => 400, 'share' => .1,
            'buckets' => ['internal' => str_repeat('PRIVATE_BUCKET_', 750)], 'form_multiplier' => 1.04]),
        'history' => 'PRIVATE_HISTORY', 'coefficient' => 99];
    $this->lineups = $this->teams = [];
    foreach (['away' => [22, 'EDM'], 'home' => [17, 'DET']] as $side => [$team, $abbrev]) {
        $roster = array_map(fn ($i): array => ($this->player)($team * 100 + $i), range(1, 18));
        $slots = array_map(fn ($i): array => ['nhl_player_id' => $team * 100 + $i, 'player_name' => 'Player '.$i,
            'lineup_role' => $i <= 12 ? 'forward' : 'defense', 'line_key' => $i <= 12 ? 'F1' : 'D1', 'slot_index' => $i], range(1, 18));
        $this->lineups[$side] = ['nhl_game_id' => 2026020655, 'team_id' => $team, 'team_abbrev' => $abbrev,
            'evidence_status' => 'projected', 'players' => $slots, 'sources' => [], 'source_count' => 0];
        $this->teams[$side] = ['team_abbrev' => $abbrev, 'roster' => $roster, 'summary' => ['adjusted_xgf_per_game' => 3.1]];
    }
    $this->lineupReader = $this->mock(NhlAnticipatedLineupPayload::class);
    $this->lineupReader->shouldReceive('build')->andReturnUsing(fn () => ['anticipated_lineups' => $this->lineups]);
    $this->lineupReader->shouldReceive('gamePage')->andReturnUsing(fn () => ['game' => [
        'away' => ['lineup' => $this->lineups['away'], 'predictions' => $this->teams['away']['roster']],
        'home' => ['lineup' => $this->lineups['home'], 'predictions' => $this->teams['home']['roster']],
    ]]);
    $this->pages = app(NhlPublicGamePage::class);
    $this->record = fn (): array => app(NhlGamePredictionHistory::class)->record(
        2026020655,
        ['nhl_game_id' => 2026020655],
        str_repeat('a', 64),
        [],
        ['prediction_available' => true,
            'game' => ['nhl_game_id' => 2026020655], 'anticipated_lineups' => $this->lineups, 'teams' => $this->teams,
            'prediction' => ['predicted_score' => ['away' => 3.1, 'home' => 2.8]], 'market_probabilities' => []]
    );
    $this->capture = fn () => (new RefreshNhlPublicGamePageJob(2026020655, pregameOnly: true))->handle($this->pages);
    $this->tooLarge = function (): void {
        $this->teams['away']['roster'][0]['player_name'] = str_repeat('Oversized visible name ', 30000);
        ($this->record)();
    };
});
afterEach(function (): void { $this->travelBack(); });

it('curates a realistic megabyte prediction through worker persistence and public HTTP without changing engine records', function (): void {
    ($this->record)();
    $raw = DB::table('nhl_game_prediction_revisions')->value('payload');
    expect(strlen($raw))->toBeGreaterThan(1100000);
    ($this->capture)();
    $snapshot = $this->target->fresh()->public_pregame_snapshot;
    expect(strlen(json_encode($snapshot)))->toBeLessThan(524288)
        ->and(array_keys($snapshot['sections']))->toBe(['matchup', 'lineups', 'meetings', 'factors'])
        ->and(DB::table('nhl_game_prediction_revisions')->value('payload'))->toBe($raw);
    $this->getJson('/games/2026020655/details?section=lineups')->assertOk()
        ->assertJsonPath('data.away.predictions.0.projected_sog', 3.5)
        ->assertJsonPath('data.away.predictions.0.strengths.PK.goals', .08)
        ->assertDontSee('PRIVATE_BUCKET_')->assertDontSee('PRIVATE_HISTORY');
    $this->getJson('/games/2026020655/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context.version', NhlPublicGamePlayerContext::VERSION);
});
it('preserves every projection column displayed in the Lineups table', function (): void {
    $p = $this->presenter->player(($this->player)());
    expect($p)->toMatchArray(['projected_sat' => 7.25, 'projected_sog' => 3.5, 'projected_goals' => .25,
        'projected_sat_per_60' => 21.75, 'projected_sog_per_60' => 10.5, 'projected_goals_per_60' => .75, 'toi_seconds' => 1200]);
});
it('preserves identity line role and projection provenance', function (): void {
    $p = $this->presenter->player(($this->player)());
    expect($p)->toMatchArray(['nhl_player_id' => 101, 'player_name' => 'Player 101', 'line_key' => 'F1', 'projection_source' => 'custom', 'model_run_id' => 9]);
});
it('preserves EV PP PK scalar totals but excludes their private calculation trees', function (): void {
    $p = $this->presenter->player(($this->player)());
    foreach (['EV', 'PP', 'PK'] as $lane) {
        expect($p['strengths'][$lane])->toBe(['sat' => 2.4, 'sog' => 1.1, 'goals' => .08, 'seconds' => 400, 'share' => .1]);
    }
});
it('keeps zero and null projection values distinct', function (): void {
    $p = $this->presenter->player([...($this->player)(), 'projected_sog' => 0, 'projected_goals' => null]);
    expect($p['projected_sog'])->toBe(0)->and($p['projected_goals'])->toBeNull();
});
it('does not alter a game score or public forecast when filtering player presentation', function (): void {
    $g = $this->presenter->game(['nhl_game_id' => 2026020655, 'prediction' => ['score' => ['away' => 3.1]],
        'away' => ['score' => 4, 'predictions' => [($this->player)()]]]);
    expect($g['away']['score'])->toBe(4)->and($g['prediction']['score']['away'])->toBe(3.1);
});
it('filters newly prepared cached game payloads', function (): void {
    $result = $this->pages->payload(2026020655);
    expect(json_encode($result))->not->toContain('PRIVATE_BUCKET_')->not->toContain('PRIVATE_HISTORY');
});
it('filters an existing cached player payload when read', function (): void {
    $this->pages->payload(2026020655);
    $properties = (new \ReflectionClass($this->pages))->getMethod('cacheKey');
    $key = $properties->invoke($this->pages, $this->target);
    Cache::put($key, ['game' => ['mode' => 'preview', 'away' => ['predictions' => [($this->player)()]]]], 300);
    expect(json_encode($this->pages->payload(2026020655)))->not->toContain('PRIVATE_BUCKET_');
});
it('filters lineup provider evidence while retaining assignments and source links', function (): void {
    $lineup = [...$this->lineups['away'], 'raw_evidence' => 'PRIVATE_RAW', 'sources' => [['source_id' => 1, 'name' => 'Report', 'post_url' => 'https://example.com/report', 'raw_payload' => 'PRIVATE_RAW']]];
    $g = $this->presenter->game(['away' => ['lineup' => $lineup, 'display_lineup' => $lineup]]);
    expect(json_encode($g))->not->toContain('PRIVATE_RAW')
        ->and($g['away']['lineup']['players'])->toHaveCount(18)
        ->and($g['away']['display_lineup']['sources'][0]['post_url'])->toBe('https://example.com/report');
});
it('filters historical compatibility player records without writing an archive', function (): void {
    ($this->record)();
    $this->target->update(['game_state' => 'OFF']);
    $this->getJson('/games/2026020655/details?section=lineups')->assertOk()
        ->assertJsonPath('data.pregame_snapshot.source', 'saved_pregame_records')->assertDontSee('PRIVATE_BUCKET_');
    expect($this->target->fresh()->public_pregame_snapshot)->toBeNull();
});
it('filters previously saved oversized player data at the archive read boundary without rewriting it', function (): void {
    $archive = ['version' => 'public_pregame_v1', 'captured_at' => '2027-01-02T10:00:00Z', 'revision_id' => null,
        'sections' => ['lineups' => ['away' => ['predictions' => [($this->player)()]]]]];
    $this->target->update(['public_pregame_snapshot' => $archive, 'game_state' => 'OFF']);
    $this->getJson('/games/2026020655/details?section=lineups')->assertOk()->assertDontSee('PRIVATE_BUCKET_');
    expect($this->target->fresh()->public_pregame_snapshot)->toBe($archive);
});
it('serves filtered lineups to ordinary authenticated visitors', function (): void {
    ($this->record)();
    $this->actingAs(User::factory()->create())->getJson('/games/2026020655/details?section=lineups')->assertOk()
        ->assertJsonPath('data.home.predictions.0.projected_sat', 7.25)->assertDontSee('PRIVATE_BUCKET_');
});
it('reports a size failure truthfully through Factors rather than not-prepared-only metadata', function (): void {
    ($this->tooLarge)();
    expect(fn () => ($this->capture)())->toThrow(\DomainException::class);
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'failed')
        ->assertJsonPath('data.player_context_preparation.code', 'snapshot_too_large');
});
it('retains the last valid saved presentation if a larger replacement fails', function (): void {
    ($this->record)();
    ($this->capture)();
    $before = $this->target->fresh()->public_pregame_snapshot;
    ($this->tooLarge)();
    expect(fn () => ($this->capture)())->toThrow(\DomainException::class);
    expect($this->target->fresh()->public_pregame_snapshot)->toBe($before);
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context.version', NhlPublicGamePlayerContext::VERSION)
        ->assertJsonPath('data.player_context_preparation.status', 'failed');
});
it('clears an error only after a successful replacement capture', function (): void {
    ($this->tooLarge)();
    try {
        ($this->capture)();
    } catch (\DomainException) {
    }
    $this->teams['away']['roster'][0]['player_name'] = 'Corrected visible name';
    ($this->record)();
    ($this->capture)();
    expect($this->pages->pregamePreparation(2026020655))->toBeNull();
});
it('does not expose raw exception messages or byte diagnostics to public visitors', function (): void {
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            throw new \RuntimeException('SECRET_PRIVATE_DATABASE_ERROR');
        }
    });
    ($this->record)();
    ($this->capture)();
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.code', 'preparation_failed')
        ->assertDontSee('SECRET_PRIVATE_DATABASE_ERROR')->assertJsonMissingPath('data.player_context_preparation.section_bytes');
});
it('does not clear an error when optional context still failed despite other captured sections', function (): void {
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            throw new \RuntimeException('Fixture failed context');
        }
    });
    ($this->record)();
    ($this->capture)();
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('failed');
});
it('isolates errors from a newer optional source generation', function (): void {
    ($this->tooLarge)();
    try {
        ($this->capture)();
    } catch (\DomainException) {
    }
    $this->pages->requestPlayerContext(2026020655, true);
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('queued');
});
it('does not attach current preparation errors to an archived live Factors response', function (): void {
    ($this->record)();
    ($this->capture)();
    ($this->tooLarge)();
    try {
        ($this->capture)();
    } catch (\DomainException) {
    }
    $this->target->update(['game_state' => 'LIVE']);
    $this->getJson('/games/2026020655/details?section=factors')->assertOk()->assertJsonPath('data.player_context_preparation', null);
});
it('requests only the existing presentation retry when a failed saved view is read', function (): void {
    ($this->tooLarge)();
    try {
        ($this->capture)();
    } catch (\DomainException) {
    }
    Bus::fake();
    $this->getJson('/games/2026020655/details?section=factors')->assertOk();
    Bus::assertDispatched(RefreshNhlPublicGamePageJob::class, fn ($j): bool => $j->pregameOnly && $j->predictionFingerprint === null);
});
it('keeps frozen presentation intact after cache expiry', function (): void {
    ($this->record)();
    ($this->capture)();
    $this->target->update(['game_state' => 'OFF']);
    Cache::flush();
    $this->getJson('/games/2026020655/details?section=lineups')->assertOk()
        ->assertJsonPath('data.away.predictions.0.projected_sog_per_60', 10.5)->assertDontSee('PRIVATE_BUCKET_');
});
it('retains all displayed partner names and shared times while dropping unused deployment evidence', function (): void {
    $trends = ['available' => true, 'deployment' => ['recent' => ['last_10' => [
        'partners' => ['EV' => [['player_id' => 102, 'name' => 'Named Partner', 'shared_seconds' => 1200, 'raw_history' => 'PRIVATE_RAW']]],
        'most_used_groups' => ['EV' => [['group_type' => 'F', 'shared_seconds' => 1100, 'other_members' => [['player_id' => 102, 'name' => 'Named Partner', 'raw' => 'PRIVATE_RAW']], 'events' => 'PRIVATE_RAW']]],
    ]], 'train' => ['raw' => 'PRIVATE_RAW']]];
    $result = $this->presenter->game(['preview_analysis' => ['teams' => ['away' => ['contributors' => [['opportunity_trends' => $trends]]]]]]);
    $json = json_encode($result);
    expect($json)->toContain('Named Partner')->toContain('1200')->toContain('1100')->not->toContain('PRIVATE_RAW');
});
it('retains comparison values and samples but excludes source history lists', function (): void {
    $row = ['window' => 'last_10', 'metric' => 'EV_share_pct', 'unit' => 'percent', 'recent' => 45, 'baseline' => 40,
        'percentage_point_change' => 5, 'sample' => ['games' => 8, 'toi_seconds' => 8000, 'game_ids' => 'PRIVATE_HISTORY']];
    $result = $this->presenter->game(['preview_analysis' => ['teams' => ['away' => ['contributors' => [['opportunity_trends' => ['available' => true, 'comparisons' => [$row]]]]]]]]);
    expect(json_encode($result))->toContain('8000')->toContain('percentage_point_change')->not->toContain('PRIVATE_HISTORY');
});
it('retains saved finding text and the window key needed by the disclosure', function (): void {
    $finding = ['key' => 'usage', 'text' => 'More PP time', 'evidence' => ['window' => 'last_10', 'metric' => 'PP_toi_per_game', 'source_rows' => 'PRIVATE_RAW']];
    $result = $this->presenter->game(['preview_analysis' => ['teams' => ['away' => ['contributors' => [['opportunity_trends' => ['findings' => ['usage' => [$finding]]]]]]]]]);
    expect(json_encode($result))->toContain('More PP time')->toContain('last_10')->not->toContain('PRIVATE_RAW');
});
it('does not call providers when curating or capturing saved player projections', function (): void {
    ($this->record)();
    ($this->capture)();
    Http::assertNothingSent();
});

it('explicitly clears transient failure metadata when reading an older frozen Factors archive', function (): void {
    ($this->tooLarge)();
    try {
        ($this->capture)();
    } catch (\DomainException) {
    }
    $this->target->update(['game_state' => 'OFF', 'public_pregame_snapshot' => [
        'version' => 'public_pregame_v1', 'captured_at' => '2027-01-02T10:00:00Z', 'revision_id' => null,
        'sections' => ['factors' => ['preview_analysis' => ['teams' => [], 'insights' => []]]],
    ]]);
    $this->getJson('/games/2026020655/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context_preparation', null)->assertJsonPath('data.pregame_snapshot.frozen', true);
});


it('records queued presentation then worker action persists a view served over observation HTTP', function (): void {
    $this->getJson('/games/2026020655/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'queued');
    $job = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    expect($job->preparationId)->not->toBeNull();
    $this->travel(1)->seconds();
    $job->handle($this->pages);
    expect($this->target->fresh()->public_pregame_snapshot['sections']['factors']['player_context']['version'])->toBe(NhlPublicGamePlayerContext::VERSION);
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'saved')
        ->assertJsonPath('data.player_context.version', NhlPublicGamePlayerContext::VERSION);
});
it('observes missing context without dispatching presentation or calculation jobs', function (): void {
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk();
    Bus::assertNothingDispatched();
});
it('coalesces repeated requests before a presentation worker claims the game', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $this->pages->requestPlayerContext(2026020655);
    Bus::assertDispatchedTimes(RefreshNhlPublicGamePageJob::class, 1);
});
it('reports running only after a matching worker request is claimed', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $job = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    expect($this->pages->startPlayerContextPreparation(2026020655, $job->preparationId))->toBeTrue();
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'running');
});
it('ignores an obsolete presentation worker request after source replacement', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $old = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    $this->pages->requestPlayerContext(2026020655, true);
    expect($this->pages->startPlayerContextPreparation(2026020655, $old->preparationId))->toBeFalse();
    $this->pages->finishPlayerContextPreparation(2026020655, $old->preparationId, new \RuntimeException('Old failure'));
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('queued');
});
it('does not label expired observations as executing or cancel their worker', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $this->travel(121)->seconds();
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('deferred');
    Bus::assertDispatchedTimes(RefreshNhlPublicGamePageJob::class, 1);
});
it('retains a valid earlier view while explicit replacement is queued', function (): void {
    ($this->capture)();
    $this->travel(1)->seconds();
    $this->getJson('/games/2026020655/details?section=factors&refresh_saved=1')->assertOk()
        ->assertJsonPath('data.player_context.version', NhlPublicGamePlayerContext::VERSION)
        ->assertJsonPath('data.player_context_preparation.status', 'queued');
});
it('prevents an observation request with refresh flag from dispatching work', function (): void {
    $this->getJson('/games/2026020655/details?section=factors&observe=1&refresh_saved=1')->assertOk();
    Bus::assertNothingDispatched();
});
it('validates observation and refresh flags before public preparation admission', function (): void {
    $this->getJson('/games/2026020655/details?section=factors&observe=wrong')->assertUnprocessable();
    $this->getJson('/games/2026020655/details?section=factors&refresh_saved=wrong')->assertUnprocessable();
    Bus::assertNothingDispatched();
});
it('allows ordinary members to observe public presentation state', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $this->actingAs(User::factory()->create())->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'queued');
});
it('retains legacy context during its metadata upgrade instead of blanking the page', function (): void {
    ($this->capture)();
    $snapshot = $this->target->fresh()->public_pregame_snapshot;
    $snapshot['sections']['factors']['player_context']['version'] = 'public_player_context_v1';
    $this->target->update(['public_pregame_snapshot' => $snapshot]);
    $this->travel(1)->seconds();
    $this->getJson('/games/2026020655/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context.version', 'public_player_context_v1')
        ->assertJsonPath('data.player_context_preparation.status', 'queued');
});
it('reports a matching worker failure without exposing its private exception', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $job = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    $this->pages->startPlayerContextPreparation(2026020655, $job->preparationId);
    $job->failed(new \RuntimeException('PRIVATE_WORKER_FAILURE'));
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation.status', 'failed')->assertDontSee('PRIVATE_WORKER_FAILURE');
});
it('never replaces frozen context or starts a refresh after puck drop', function (): void {
    ($this->capture)();
    $saved = $this->target->fresh()->public_pregame_snapshot;
    $this->travel(10)->hours();
    $this->target->update(['game_state' => 'OFF']);
    $this->getJson('/games/2026020655/details?section=factors&refresh_saved=1')->assertOk()
        ->assertJsonPath('data.player_context_preparation', null);
    expect($this->target->fresh()->public_pregame_snapshot)->toBe($saved);
    Bus::assertNotDispatched(RefreshNhlPublicGamePageJob::class);
});


it('does not erase a previous player view when optional replacement preparation throws', function (): void {
    ($this->capture)();
    $before = $this->target->fresh()->public_pregame_snapshot;
    $this->travel(1)->seconds();
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            throw new \RuntimeException('PRIVATE_OPTIONAL_FAILURE');
        }
    });
    ($this->capture)();
    expect($this->target->fresh()->public_pregame_snapshot)->toBe($before);
    $this->getJson('/games/2026020655/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context.version', NhlPublicGamePlayerContext::VERSION)
        ->assertJsonPath('data.player_context_preparation.status', 'failed')->assertDontSee('PRIVATE_OPTIONAL_FAILURE');
});
it('keeps independently admitted replacement jobs distinct after a source invalidation', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $first = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    $this->pages->requestPlayerContext(2026020655, true);
    $second = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->last();
    expect($first->uniqueId())->not->toBe($second->uniqueId());
});


it('does not hide a newer failure behind an older successful presentation request', function (): void {
    $this->pages->requestPlayerContext(2026020655);
    $job = Bus::dispatched(RefreshNhlPublicGamePageJob::class)->first();
    $this->travel(1)->seconds();
    $job->handle($this->pages);
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('saved');
    $this->travel(1)->seconds();
    ($this->tooLarge)();
    expect(fn () => ($this->capture)())->toThrow(\DomainException::class);
    expect($this->pages->pregamePreparation(2026020655)['status'])->toBe('failed');
});
