<?php

declare(strict_types=1);

use App\Jobs\AssessNhlTierOneSourcesJob;
use App\Jobs\RepairNhlTierOneSourceJob;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\ImportNhlBoxscore;
use App\Services\ImportNhlShifts;
use App\Services\NhlTierOneHealth;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-02T12:00:00Z'));
    Http::preventStrayRequests();
    Bus::fake();
    $uuidSequence = 0;
    \Illuminate\Support\Str::createUuidsUsing(function () use (&$uuidSequence) {
        return \Ramsey\Uuid\Uuid::fromString(sprintf('11111111-1111-4111-8111-%012d', ++$uuidSequence));
    });
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $this->health = new class extends NhlTierOneHealth
    {
        public function cache(): Repository
        {
            return Cache::store('array');
        }
    };
    $this->app->instance(NhlTierOneHealth::class, $this->health);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->base = '/admin/nhl-game-imports/sources';
    $this->scope = ['season' => '20262027', 'game_type' => 2];
    $this->game = function (int $id = 2026020001, string $date = '2026-12-01'): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2,
            'game_date' => $date, 'game_dow' => 'Tue', 'game_month' => 'Dec', 'start_time_utc' => $date.' 23:00:00',
            'game_state' => 'FINAL', 'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'BOS', 'away_team_abbrev' => 'TOR',
            'home_team_score' => 0, 'away_team_score' => 0, 'home_team_sog' => 0, 'away_team_sog' => 0,
            'created_at' => now(), 'updated_at' => now()]);
    };
    $this->ready = function (): void {
        ($this->game)();
        foreach ([101 => [1, 'C'], 102 => [1, 'G'], 201 => [2, 'C'], 202 => [2, 'G']] as $id => [$team, $position]) {
            Player::withoutEvents(fn () => Player::create(['nhl_id' => $id, 'first_name' => 'Test', 'last_name' => 'Player'.$id,
                'nhl_team_id' => $team, 'is_goalie' => $position === 'G']));
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_team_id' => $team,
                'nhl_player_id' => $id, 'position' => $position, 'toi_seconds' => 10, 'updated_at' => now()]);
            DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id,
                'shift_number' => 1, 'period' => 1, 'start_time' => '00:00', 'end_time' => '00:10',
                'shift_start_seconds' => 0, 'shift_end_seconds' => 10, 'team_abbrev' => 'T'.$team,
                'team_name' => 'Team', 'first_name' => 'Test', 'last_name' => 'Player', 'updated_at' => now()]);
        }
        DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '1',
            'period' => 3, 'period_type' => 'REG', 'type_desc_key' => 'game-end', 'updated_at' => now()]);
        DB::table('nhl_pbp_processing_states')->insert(['nhl_game_id' => 2026020001,
            'pending_version' => 1, 'processed_version' => 1, 'pending_payload' => json_encode(['plays' => [['eventId' => 1]],
                'rosterSpots' => [['playerId' => 101, 'teamId' => 1], ['playerId' => 102, 'teamId' => 1],
                    ['playerId' => 201, 'teamId' => 2], ['playerId' => 202, 'teamId' => 2]]])]);
        DB::table('nhl_arena_locations')->insert(['nhl_team_id' => 1, 'venue_name' => 'Arena',
            'latitude' => 45, 'longitude' => -75, 'effective_from' => '2022-01-01', 'updated_at' => now()]);
    };
    // Compact accepted NHL event fixtures keep boxscore exceptions independent of derived facts.
    $this->boxEvent = function (int $id, string $type, array $details): array {
        DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => (string) $id,
            'period' => 1, 'period_type' => 'REG', 'type_desc_key' => $type, 'event_owner_team_id' => $details['eventOwnerTeamId'] ?? null,
            'shooting_player_id' => $details['shootingPlayerId'] ?? null, 'scoring_player_id' => $details['scoringPlayerId'] ?? null,
            'goalie_in_net_player_id' => $details['goalieInNetId'] ?? null, 'shot_type' => $details['shotType'] ?? null, 'updated_at' => now()]);

        return ['eventId' => $id, 'typeDescKey' => $type,
            'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'], 'details' => $details];
    };
    $this->acceptBoxEvents = function (array $events): void {
        $payload = json_decode(DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001)->value('pending_payload'), true);
        $payload['id'] = 2026020001;
        $payload['plays'] = [['eventId' => 1], ...$events];
        DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001)->update(['pending_payload' => json_encode($payload)]);
    };
    $this->goalieShotCase = function (int $skaterShots = 26, int $goalieEvent = 693): void {
        ($this->ready)();
        DB::table('nhl_games')->update(['away_team_sog' => $skaterShots + 1]);
        DB::table('nhl_boxscores')->where('nhl_player_id', 201)->update(['sog' => $skaterShots]);
        $events = [];
        for ($shot = 0; $shot < $skaterShots; $shot++) {
            $events[] = ($this->boxEvent)(1000 + $shot, 'shot-on-goal', ['eventOwnerTeamId' => 2,
                'shootingPlayerId' => 201, 'goalieInNetId' => 102, 'shotType' => 'wrist']);
        }
        $events[] = ($this->boxEvent)($goalieEvent, 'shot-on-goal', ['eventOwnerTeamId' => 2,
            'shootingPlayerId' => 202, 'goalieInNetId' => 102, 'shotType' => 'wrist']);
        ($this->acceptBoxEvents)($events);
    };
    $this->awardedGoalCase = function (): void {
        ($this->ready)();
        DB::table('nhl_games')->update(['away_team_sog' => 39, 'away_team_score' => 2]);
        DB::table('nhl_boxscores')->where('nhl_player_id', 201)->update(['sog' => 39, 'goals' => 2]);
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['saves' => 38, 'shots_against' => 39, 'goals_against' => 2]);
        $events = [];
        for ($shot = 0; $shot < 38; $shot++) {
            $events[] = ($this->boxEvent)(1000 + $shot, 'shot-on-goal', ['eventOwnerTeamId' => 2,
                'shootingPlayerId' => 201, 'goalieInNetId' => 102, 'shotType' => 'wrist']);
        }
        $events[] = ($this->boxEvent)(575, 'goal', ['eventOwnerTeamId' => 2,
            'scoringPlayerId' => 201, 'goalieInNetId' => 102, 'shotType' => 'snap']);
        $events[] = ($this->boxEvent)(59, 'goal', ['eventOwnerTeamId' => 2, 'scoringPlayerId' => 201, 'goalieInNetId' => 102]);
        ($this->acceptBoxEvents)($events);
    };
    $this->boxCheck = fn () => $this->health->assessGame(DB::table('nhl_games')->where('nhl_game_id', 2026020001)->first(), onlySource: 'boxscore')['sources']['boxscore'];
    $this->goalieGoalCase = function (string $side = 'away'): void {
        ($this->ready)();
        $team = $side === 'home' ? 1 : 2;
        $goalie = $side === 'home' ? 102 : 202;
        DB::table('nhl_games')->update([$side.'_team_score' => 1, $side.'_team_sog' => 1]);
        $goal = ($this->boxEvent)(1052, 'goal', ['eventOwnerTeamId' => $team,
            'scoringPlayerId' => $goalie, 'shotType' => 'wrist']);
        ($this->acceptBoxEvents)([$goal]);
    };
    $this->assess = function (): array {
        $response = $this->actingAs($this->admin)->postJson($this->base.'/assess', $this->scope)->assertAccepted();
        $id = $response->json('assessment.id');
        for ($page = 0; $page < 10; $page++) {
            if ($this->health->advance('20262027', 2, $id)) {
                return $this->health->payload('20262027', 2, null, 'all', 1);
            }
        }
        throw new RuntimeException('Fixture assessment exceeded its bounded population.');
    };
    $this->get = fn (array $extra = []) => $this->actingAs($this->admin)->getJson($this->base.'?'.http_build_query([...$this->scope, ...$extra]));
    $this->finding = function (string $source = 'boxscore'): array {
        ($this->ready)();
        DB::table('nhl_boxscores')->where('nhl_team_id', 2)->delete();
        $assessment = ($this->assess)();

        return [...$this->scope, 'assessment_id' => $assessment['assessment_id'], 'game_id' => 2026020001,
            'source' => $source, 'confirmed' => true];
    };
    $this->sourceRow = fn (int $id, string $coverage = 'complete', string $quality = 'pass'): array => [
        'game_id' => $id, 'date' => '2026-12-01', 'home' => 'BOS', 'away' => 'TOR', 'checked_at' => now()->toIso8601String(),
        'sources' => array_fill_keys(NhlTierOneHealth::SOURCES, ['coverage' => $coverage, 'quality' => $quality,
            'records' => 1, 'issues' => [], 'unchecked' => [], 'updated_at' => now()->toDateTimeString()]),
    ];
    $this->sourceSnapshot = function (string $season, array $rows): void {
        $this->health->cache()->forever($this->health->key($season, 2), [
            'id' => '00000000-0000-4000-8000-000000000001', 'checked_at' => now()->toIso8601String(),
            'rows' => $rows, 'summary' => ['total' => count($rows)],
        ]);
    };
    $this->workspaceScope = function (array $inventory): void {
        config(['nhl-pregame.health_cache_store' => 'array', 'nhl-pregame.workspace_model_name' => 'Sep2026']);
        $pilot = \App\Models\NhlModelRun::create(['run_key' => 'tier-one-pilot', 'name' => 'Sep2026', 'model_family' => 'sat',
            'workflow_stage' => 'training', 'model_version' => 'sat_v1', 'status' => 'complete', 'train_season_ids' => ['20252026'], 'target_season_id' => '20262027']);
        $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
        $workspace->healthCache()->forever($workspace->healthKey($pilot), ['source' => ['id' => $pilot->id, 'name' => 'Sep2026'],
            'tier_one_inventory' => $inventory, 'data_health' => ['completeness' => ['eligible_games' => array_sum(array_map('count', $inventory))]]]);
    };
});

it('focuses saved source findings on the requested game without reducing the season summary', function (): void {
    ($this->game)(); ($this->game)(2026020002);
    ($this->sourceSnapshot)('20262027', [2026020001 => ($this->sourceRow)(2026020001), 2026020002 => ($this->sourceRow)(2026020002)]);
    ($this->get)(['game_id' => 2026020001, 'filter' => 'all'])->assertOk()->assertJsonCount(1, 'games')
        ->assertJsonPath('games.0.game_id', 2026020001)->assertJsonPath('focused_game_id', 2026020001)->assertJsonPath('summary.total', 2);
    Bus::assertNothingDispatched();
});

it('rejects a source focus outside the selected season', function (): void {
    ($this->get)(['game_id' => 2025020001])->assertUnprocessable();
});

it('rejects a same season focused source game outside the shared workspace inventory', function (): void {
    ($this->game)(); ($this->game)(2026020002);
    ($this->workspaceScope)(['20262027' => [2026020001]]);
    ($this->get)(['game_id' => 2026020002, 'workspace' => true])->assertUnprocessable();
});

it('rejects malformed focused source game identities', function (): void {
    ($this->get)(['game_id' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['game_id']);
});

it('does not allow guests to read focused source game findings', function (): void {
    $this->getJson($this->base.'?'.http_build_query([...$this->scope, 'game_id' => 2026020001]))->assertUnauthorized();
});

it('does not allow ordinary members to read focused source game findings', function (): void {
    $this->actingAs(User::factory()->create())->getJson($this->base.'?'.http_build_query([...$this->scope, 'game_id' => 2026020001]))->assertForbidden();
});

it('does not substitute another source game when a focused finding has not been assessed', function (): void {
    ($this->game)();
    ($this->get)(['game_id' => 2026020001, 'filter' => 'all'])->assertOk()->assertJsonCount(0, 'games')->assertJsonPath('focused_game_id', 2026020001);
    Bus::assertNothingDispatched();
});

afterEach(function (): void {
    if (! ($this->importsSourceEvidence ?? false)) {
        Http::assertNothingSent();
    }
    DB::disableQueryLog();
    DB::flushQueryLog();
    \Illuminate\Support\Str::createUuidsNormally();
    $this->travelBack();
});

it('blocks guests from each source health endpoint', function (string $method, string $suffix): void {
    $this->json($method, $this->base.$suffix, $this->scope)->assertUnauthorized();
})->with([['GET', ''], ['POST', '/assess'], ['POST', '/repair']]);

it('blocks ordinary members from each source health endpoint', function (string $method, string $suffix): void {
    $this->actingAs(User::factory()->create())->json($method, $this->base.$suffix, $this->scope)->assertForbidden();
})->with([['GET', ''], ['POST', '/assess'], ['POST', '/repair']]);

it('serves cold health without scanning sources or starting work', function (): void {
    DB::enableQueryLog();
    ($this->get)()->assertOk()->assertJsonPath('summary', null)->assertJsonPath('assessment_id', null);
    expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))->not->toContain('play_by_plays', 'nhl_boxscores', 'nhl_shifts');
    Bus::assertNothingDispatched();
});

it('rejects invalid or nonconsecutive season and game type scope', function (array $scope): void {
    $this->actingAs($this->admin)->postJson($this->base.'/assess', $scope)->assertUnprocessable();
    Bus::assertNothingDispatched();
})->with([[['season' => '20262028', 'game_type' => 2]], [['season' => 'all', 'game_type' => 2]],
    [['season' => '20262027', 'game_type' => 9]], [['season' => '20262027']]]);

it('publishes all six source categories through action checkpoint and HTTP read', function (): void {
    ($this->ready)();
    $published = ($this->assess)();
    expect(Cache::get($this->health->key('20262027', 2).':state')['status'])->toBe('completed');
    ($this->get)(['filter' => 'all'])->assertJsonPath('summary.total', 1)
        ->assertJsonPath('summary.complete_games', 1)->assertJsonPath('summary.sources.pbp.pass', 1)
        ->assertJsonPath('summary.sources.boxscore.complete', 1)->assertJsonPath('summary.sources.arenas.pass', 1)
        ->assertJsonPath('assessment_id', $published['assessment_id']);
    Bus::assertDispatched(AssessNhlTierOneSourcesJob::class);
});

it('coalesces duplicate active assessment requests', function (): void {
    ($this->game)();
    $first = $this->actingAs($this->admin)->postJson($this->base.'/assess', $this->scope)->assertAccepted();
    $this->actingAs($this->admin)->postJson($this->base.'/assess', $this->scope)->assertJsonPath('assessment.id', $first->json('assessment.id'));
    Bus::assertDispatchedTimes(AssessNhlTierOneSourcesJob::class, 1);
});

it('keeps an old published summary visible during a new assessment', function (): void {
    ($this->ready)();
    $prior = ($this->assess)();
    $this->actingAs($this->admin)->postJson($this->base.'/assess', $this->scope)->assertAccepted();
    ($this->get)()->assertJsonPath('assessment_id', $prior['assessment_id'])->assertJsonPath('summary.total', 1)
        ->assertJsonPath('assessment.status', 'queued');
});

it('bounds each assessment delivery to ten games and publishes only on completion', function (): void {
    for ($index = 1; $index <= 11; $index++) {
        ($this->game)(2026020000 + $index);
    }
    $state = $this->health->begin('20262027', 2);
    expect($this->health->advance('20262027', 2, $state['id']))->toBeFalse();
    ($this->get)()->assertJsonPath('summary', null)->assertJsonPath('assessment.processed', 10);
    expect($this->health->advance('20262027', 2, $state['id']))->toBeTrue();
    ($this->get)()->assertJsonPath('summary.total', 11);
});

it('resumes a failed assessment from its committed cursor', function (): void {
    for ($index = 1; $index <= 11; $index++) {
        ($this->game)(2026020000 + $index);
    }
    $state = $this->health->begin('20262027', 2);
    $this->health->advance('20262027', 2, $state['id']);
    $this->health->failed('20262027', 2, $state['id']);
    expect($this->health->begin('20262027', 2)['processed'])->toBe(10);
    $this->health->advance('20262027', 2, $state['id']);
    ($this->get)()->assertJsonPath('summary.total', 11)->assertJsonPath('assessment.status', 'completed');
});

it('labels an abandoned assessment as stalled rather than actively progressing', function (): void {
    $this->health->begin('20262027', 2);
    $this->travel(6)->minutes();
    ($this->get)()->assertJsonPath('assessment.stalled', true);
});

it('requires explicit restart to replace a failed selection and retains published figures', function (): void {
    ($this->ready)();
    $prior = ($this->assess)();
    $pending = $this->health->begin('20262027', 2);
    $this->health->failed('20262027', 2, $pending['id']);
    $response = $this->actingAs($this->admin)->postJson($this->base.'/assess', [...$this->scope, 'restart' => true])->assertAccepted();
    expect($response->json('assessment.id'))->not->toBe($pending['id']);
    ($this->get)()->assertJsonPath('assessment_id', $prior['assessment_id']);
});

it('refuses restart while an assessment is freshly active', function (): void {
    $this->health->begin('20262027', 2);
    $this->actingAs($this->admin)->postJson($this->base.'/assess', [...$this->scope, 'restart' => true])->assertConflict();
    Bus::assertDispatchedTimes(AssessNhlTierOneSourcesJob::class, 1);
});

it('does not continue failed assessment deliveries until explicitly resumed', function (): void {
    ($this->game)();
    $state = $this->health->begin('20262027', 2);
    $this->health->failed('20262027', 2, $state['id']);
    expect($this->health->advance('20262027', 2, $state['id']))->toBeTrue();
    ($this->get)()->assertJsonPath('summary', null)->assertJsonPath('assessment.status', 'failed');
});

it('ignores late deliveries from a replaced assessment identity', function (): void {
    ($this->ready)();
    ($this->assess)();
    $latest = $this->health->begin('20262027', 2);
    expect($this->health->advance('20262027', 2, 'old-id'))->toBeTrue();
    ($this->get)()->assertJsonPath('assessment.id', $latest['id'])->assertJsonPath('assessment.processed', 0);
});

it('assesses only completed games in the selected season and game type', function (): void {
    ($this->game)();
    ($this->game)(2026020002);
    ($this->game)(2026020003);
    DB::table('nhl_games')->where('nhl_game_id', 2026020002)->update(['game_state' => 'LIVE']);
    DB::table('nhl_games')->where('nhl_game_id', 2026020003)->update(['game_type' => 3]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.total', 1);
});

it('does not manufacture percentages for an empty selection', function (): void {
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.total', 0)->assertJsonPath('summary.sources.pbp.coverage_pct', null);
});

it('classifies absent source records as missing with unchecked quality', function (): void {
    ($this->game)();
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.pbp.missing', 1)->assertJsonPath('summary.sources.pbp.unchecked', 1)
        ->assertJsonPath('summary.sources.boxscore.missing', 1)->assertJsonPath('summary.sources.shifts.missing', 1);
});

it('keeps saved PBP coverage distinct from unavailable snapshot verification', function (): void {
    ($this->ready)();
    DB::table('nhl_pbp_processing_states')->delete();
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.pbp.complete', 1)->assertJsonPath('summary.sources.pbp.unchecked', 1);
});

it('keeps boxscore verification unchecked when an accepted participant manifest is unavailable', function (): void {
    ($this->ready)();
    DB::table('nhl_pbp_processing_states')->update(['pending_payload' => json_encode(['plays' => [['eventId' => 1]]])]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.boxscore.complete', 1)->assertJsonPath('summary.sources.boxscore.unchecked', 1);
});

it('detects a missing zero-stat participant through the accepted roster manifest', function (): void {
    ($this->ready)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 101)->delete();
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.boxscore.partial', 1)->assertJsonPath('summary.sources.boxscore.fail', 1);
});

it('flags unresolved PBP revisions independently from source presence', function (): void {
    ($this->ready)();
    DB::table('nhl_pbp_processing_states')->update(['pending_version' => 2]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.pbp.complete', 1)->assertJsonPath('summary.sources.pbp.fail', 1);
});

it('detects missing events against the accepted snapshot manifest', function (): void {
    ($this->ready)();
    DB::table('nhl_pbp_processing_states')->update(['pending_payload' => json_encode(['plays' => [['eventId' => 1], ['eventId' => 2]]])]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.pbp.partial', 1)->assertJsonPath('summary.sources.pbp.fail', 1);
});

it('handles the shootout scoreboard credit without inventing a skater goal', function (): void {
    ($this->ready)();
    DB::table('nhl_games')->update(['home_team_score' => 1, 'period_type' => 'SO']);
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertJsonPath('summary.sources.pbp.pass', 1)->assertJsonPath('summary.sources.boxscore.pass', 1);
});

it('excludes withdrawn events from active source reconciliation', function (): void {
    ($this->ready)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'period' => 1,
        'type_desc_key' => 'goal', 'withdrawn_at' => now()]);
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertJsonPath('games.0.sources.pbp.records', 1)->assertJsonPath('summary.sources.pbp.pass', 1);
});

it('detects incomplete official participants without requiring a rigid twelve-six roster', function (): void {
    $request = ($this->finding)();
    ($this->get)()->assertJsonPath('summary.sources.boxscore.partial', 1);
    expect($request['game_id'])->toBe(2026020001);
});

it('detects invalid goalie save arithmetic while retaining record coverage', function (): void {
    ($this->ready)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['saves' => 1]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.boxscore.complete', 1)->assertJsonPath('summary.sources.boxscore.fail', 1);
});

it('identifies players with official time but no usable shift interval', function (): void {
    ($this->ready)();
    DB::table('nhl_shifts')->where('nhl_player_id', 101)->delete();
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.shifts.partial', 1)->assertJsonPath('summary.sources.shifts.fail', 1);
});

it('rejects nonpositive imported shift intervals', function (): void {
    ($this->ready)();
    DB::table('nhl_shifts')->where('nhl_player_id', 101)->update(['shift_end_seconds' => 0]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.shifts.partial', 1);
});

it('reports unresolved canonical player identities without changing their team or identity', function (): void {
    ($this->ready)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 101)->update(['nhl_player_id' => 999]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.players.partial', 1);
    expect(Player::where('nhl_id', 999)->exists())->toBeFalse();
});

it('uses historical arena effective dates rather than the latest arena unconditionally', function (): void {
    ($this->ready)();
    DB::table('nhl_arena_locations')->update(['effective_from' => '2027-01-01']);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.arenas.missing', 1);
});

it('reports missing schedule metadata as partial coverage', function (): void {
    ($this->ready)();
    DB::table('nhl_games')->update(['start_time_utc' => null]);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.schedule.partial', 1);
});

it('keeps a past provider outage separate from usable saved source records', function (): void {
    ($this->ready)();
    DB::table('nhl_game_source_statuses')->insert(['nhl_game_id' => 2026020001, 'source' => 'shifts', 'status' => 'unavailable',
        'url' => 'https://example.test/shifts', 'reason' => 'request_failed', 'checked_at' => now()->subDay()]);
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertJsonPath('summary.sources.shifts.pass', 1)
        ->assertJsonPath('games.0.sources.shifts.provider.status', 'unavailable');
});

it('counts missing dates distinctly rather than summing games', function (): void {
    ($this->game)();
    ($this->game)(2026020002);
    ($this->assess)();
    ($this->get)()->assertJsonPath('summary.sources.pbp.missing', 2)->assertJsonPath('summary.sources.pbp.missing_days', 1);
});

it('filters findings by the selected source and issue class', function (): void {
    ($this->ready)();
    DB::table('nhl_shifts')->delete();
    ($this->assess)();
    ($this->get)(['source' => 'shifts', 'filter' => 'missing'])->assertJsonCount(1, 'games')->assertJsonCount(1, 'games.0.sources');
    ($this->get)(['source' => 'pbp', 'filter' => 'quality'])->assertJsonCount(0, 'games');
});

it('paginates findings without truncating total source counts', function (): void {
    for ($index = 1; $index <= 21; $index++) {
        ($this->game)(2026020000 + $index);
    }
    ($this->assess)();
    ($this->get)(['page' => 2])->assertJsonCount(1, 'games')->assertJsonPath('total', 21)->assertJsonPath('summary.total', 21);
});

it('queues an explicitly confirmed source repair and exposes its stored status via HTTP', function (): void {
    $input = ($this->finding)();
    $response = $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertAccepted();
    expect(Cache::get('nhl-tier-one-repair:2026020001')['source'])->toBe('boxscore');
    ($this->get)()->assertJsonPath('games.0.repair.id', $response->json('repair.id'))->assertJsonPath('games.0.repair.status', 'queued');
    Bus::assertDispatched(RepairNhlTierOneSourceJob::class, fn ($job): bool => $job->gameId === 2026020001 && $job->source === 'boxscore');
});

it('requires explicit source repair confirmation', function (): void {
    $input = ($this->finding)();
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$input, 'confirmed' => false])->assertUnprocessable();
    Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
});

it('rejects stale assessment identities and unrelated games', function (array $changes, int $status): void {
    $input = ($this->finding)();
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$input, ...$changes])->assertStatus($status);
    Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
})->with([[['assessment_id' => '00000000-0000-4000-8000-000000000001'], 409], [['game_id' => 2026029999], 422], [['source' => 'players'], 422]]);

it('coalesces repeated repairs for the same game', function (): void {
    $input = ($this->finding)();
    $first = $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertAccepted();
    $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertJsonPath('repair.id', $first->json('repair.id'));
    Bus::assertDispatchedTimes(RepairNhlTierOneSourceJob::class, 1);
});

it('prevents source repair admission during an active canonical import stage', function (): void {
    $input = ($this->finding)();
    DB::table('nhl_import_progress')->insert(['season_id' => '20262027', 'game_date' => '2026-12-01',
        'game_id' => '2026020001', 'game_type' => 2, 'import_type' => 'boxscore', 'status' => 'running']);
    $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertConflict();
    Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
});

it('marks quality provisional while canonical source writes are active', function (): void {
    ($this->ready)();
    DB::table('nhl_import_progress')->insert(['season_id' => '20262027', 'game_date' => '2026-12-01',
        'game_id' => '2026020001', 'game_type' => 2, 'import_type' => 'boxscore', 'status' => 'running']);
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertJsonPath('games.0.importing', true)
        ->assertJsonPath('summary.sources.boxscore.unchecked', 1);
});

it('rechecks a repaired source without scheduling a Full run or touching other sources', function (): void {
    $input = ($this->finding)();
    $response = $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertAccepted();
    $this->mock(ImportNhlBoxscore::class)->shouldReceive('import')->once()->with(2026020001)->andReturnUsing(function (): int {
        foreach ([201 => 'C', 202 => 'G'] as $id => $position) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_team_id' => 2,
                'nhl_player_id' => $id, 'position' => $position, 'toi_seconds' => 10]);
        }

        return 2;
    });
    $this->health->performRepair('20262027', 2, 2026020001, 'boxscore', $response->json('repair.id'));
    ($this->get)(['filter' => 'all'])->assertJsonPath('summary.sources.boxscore.pass', 1)
        ->assertJsonPath('games.0.repair.status', 'completed');
    Bus::assertNotDispatched(\App\Jobs\NhlDiscoveryJob::class);
});

it('preserves assessed data when a repair fails', function (): void {
    $input = ($this->finding)();
    $response = $this->actingAs($this->admin)->postJson($this->base.'/repair', $input)->assertAccepted();
    $this->health->repairFailed(2026020001, $response->json('repair.id'));
    ($this->get)()->assertJsonPath('summary.sources.boxscore.partial', 1)->assertJsonPath('games.0.repair.status', 'failed');
});

it('retains ingestion queue routing and shared game exclusion for repairs', function (): void {
    $scan = new AssessNhlTierOneSourcesJob('20262027', 2, 'assessment');
    $repair = new RepairNhlTierOneSourceJob('20262027', 2, 2026020001, 'boxscore', 'repair');
    expect($scan->queue)->toBe('games-processing')->and($repair->queue)->toBe('games-processing');
    expect($repair->middleware()[0]->key)->toBe('nhl-game-import:2026020001');
});

it('never reads shot facts on-ice summaries or pregame data to assess Tier 1', function (): void {
    ($this->ready)();
    DB::enableQueryLog();
    ($this->assess)();
    expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))
        ->not->toContain('shot_attempts_facts', 'strength_summaries', 'pregame_context', 'unit_shifts');
});

it('combines game counts across seasons rather than averaging their percentages', function (): void {
    ($this->sourceSnapshot)('20252026', [1 => ($this->sourceRow)(1), 2 => ($this->sourceRow)(2),
        3 => ($this->sourceRow)(3), 4 => ($this->sourceRow)(4, 'missing', 'unchecked')]);
    ($this->sourceSnapshot)('20262027', [5 => ($this->sourceRow)(5, 'missing', 'unchecked')]);
    $summary = $this->health->inventorySummary(['20252026' => [1, 2, 3, 4], '20262027' => [5]]);
    expect($summary['coverage_pct'])->toBe(60.0)->and($summary['sources']['pbp']['complete'])->toBe(3)
        ->and($summary['sources']['pbp']['total'])->toBe(5);
});

it('excludes prepared games outside the explicit shared game population', function (): void {
    ($this->sourceSnapshot)('20262027', [1 => ($this->sourceRow)(1), 2 => ($this->sourceRow)(2, 'missing', 'unchecked')]);
    $summary = $this->health->inventorySummary(['20262027' => [1]]);
    expect($summary['sources']['pbp']['missing'])->toBe(0)->and($summary['coverage_pct'])->toBe(100.0);
});

it('counts unpublished scope games as unassessed without labelling them missing', function (): void {
    ($this->sourceSnapshot)('20262027', [1 => ($this->sourceRow)(1)]);
    $summary = $this->health->inventorySummary(['20262027' => [1, 2], '20252026' => [3]]);
    expect($summary['unassessed'])->toBe(2)->and($summary['coverage_pct'])->toBe(33.3)
        ->and($summary['sources']['pbp']['missing'])->toBe(0)->and($summary['sources']['pbp']['unassessed'])->toBe(2);
});

it('keeps an unavailable scope distinct from an empty assessed source population', function (): void {
    expect($this->health->inventorySummary(null)['total'])->toBeNull()
        ->and($this->health->inventorySummary([])['total'])->toBe(0)
        ->and($this->health->inventorySummary([])['coverage_pct'])->toBeNull();
});

it('serves filtered workspace game findings and counts through the existing source endpoint', function (): void {
    ($this->workspaceScope)(['20262027' => [1]]);
    ($this->sourceSnapshot)('20262027', [1 => ($this->sourceRow)(1), 2 => ($this->sourceRow)(2)]);
    ($this->get)(['workspace' => true, 'filter' => 'all', 'source' => 'pbp'])
        ->assertOk()->assertJsonPath('inventory_total', 1)->assertJsonPath('assessed_games', 1)
        ->assertJsonPath('summary.total', 1)->assertJsonCount(1, 'games')->assertJsonPath('games.0.game_id', 1);
    Bus::assertNothingDispatched();
});

it('rejects workspace seasons and game types outside the published scope', function (array $scope): void {
    ($this->workspaceScope)(['20262027' => [1]]);
    ($this->get)(['workspace' => true, ...$scope])->assertConflict();
    Bus::assertNothingDispatched();
})->with([[['season' => '20252026']], [['game_type' => 3]]]);

it('rejects workspace assessment admission outside the displayed season scope', function (): void {
    ($this->workspaceScope)(['20262027' => [1]]);
    $this->actingAs($this->admin)->postJson($this->base.'/assess', ['season' => '20252026', 'game_type' => 2, 'workspace' => true])->assertConflict();
    Bus::assertNothingDispatched();
});

it('admits reusable season assessment while filtering its published workspace findings', function (): void {
    ($this->game)();
    ($this->game)(2026020002);
    ($this->workspaceScope)(['20262027' => [2026020001]]);
    $response = $this->actingAs($this->admin)->postJson($this->base.'/assess', [...$this->scope, 'workspace' => true])->assertAccepted()
        ->assertJsonPath('assessment.total', 2);
    $this->health->advance('20262027', 2, $response->json('assessment.id'));
    ($this->get)(['workspace' => true, 'filter' => 'all'])->assertJsonPath('inventory_total', 1)
        ->assertJsonPath('summary.total', 1)->assertJsonCount(1, 'games');
    Bus::assertDispatched(AssessNhlTierOneSourcesJob::class);
});

it('preserves the shared header when adding prepared Tier 1 evidence through HTTP', function (): void {
    ($this->workspaceScope)(['20262027' => [1, 2]]);
    ($this->sourceSnapshot)('20262027', [1 => ($this->sourceRow)(1)]);
    $this->actingAs($this->admin)->getJson('/admin/nhl-sat-models/pregame/health')->assertOk()
        ->assertJsonPath('data_health.completeness.eligible_games', 2)->assertJsonPath('tier_one.total', 2)
        ->assertJsonPath('tier_one.unassessed', 1)->assertJsonPath('tier_one.sources.pbp.coverage_pct', 50);
});

it('refuses to match a changed manifest population to the older headline count', function (): void {
    ($this->workspaceScope)(['20262027' => [1]]);
    $workspace = app(\App\Services\NhlSatPregameWorkspace::class);
    $pilot = $workspace->pilot();
    $saved = $workspace->healthCache()->get($workspace->healthKey($pilot));
    $saved['data_health']['completeness']['eligible_games'] = 2;
    $workspace->healthCache()->forever($workspace->healthKey($pilot), $saved);
    expect($workspace->tierOneInventory())->toBeNull();
});


it('accepts the Quick and Stalock goalie shots in published team totals', function (int $skaterShots, int $event): void {
    ($this->goalieShotCase)($skaterShots, $event);
    ($this->assess)();
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 202, 'sog' => 0]);
    ($this->get)(['filter' => 'all'])->assertOk()->assertJsonPath('games.0.sources.boxscore.quality', 'pass')
        ->assertJsonPath('games.0.sources.pbp.quality', 'pass')->assertJsonPath('games.0.sources.boxscore.issues', []);
    Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
})->with(['Quick 26 plus 1' => [26, 693], 'Stalock 27 plus 1' => [27, 423]]);

it('accepts Hills awarded non-shot goal without rewriting his official goalie totals', function (): void {
    ($this->awardedGoalCase)();
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertJsonPath('games.0.sources.boxscore.quality', 'pass')
        ->assertJsonPath('games.0.sources.pbp.quality', 'pass');
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102,
        'saves' => 38, 'shots_against' => 39, 'goals_against' => 2]);
});

it('applies boxscore exceptions during a source-specific check as well as a full assessment', function (): void {
    ($this->goalieShotCase)();
    expect(($this->boxCheck)()['quality'])->toBe('pass');
    $all = $this->health->assessGame(DB::table('nhl_games')->first());
    expect($all['sources']['boxscore']['quality'])->toBe('pass');
});

it('does not count goalie SOG twice when already supplied in the boxscore', function (): void {
    ($this->goalieShotCase)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 202)->update(['sog' => 1]);
    expect(($this->boxCheck)()['quality'])->toBe('pass');
});

it('includes a verified goalie goal when the official goalie row omits offensive goals', function (string $side): void {
    ($this->goalieGoalCase)($side);
    expect(($this->boxCheck)()['quality'])->toBe('pass');
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020001,
        'nhl_player_id' => $side === 'home' ? 102 : 202, 'goals' => 0, 'sog' => 0]);
})->with(['home', 'away']);

it('publishes the goalie goal assessment through the saved source inspector without changing player totals', function (): void {
    ($this->goalieGoalCase)();
    ($this->assess)();
    ($this->get)(['filter' => 'all'])->assertOk()
        ->assertJsonPath('games.0.sources.boxscore.quality', 'pass')
        ->assertJsonPath('games.0.sources.pbp.quality', 'pass');
    $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 202, 'goals' => 0]);
    Bus::assertNotDispatched(RepairNhlTierOneSourceJob::class);
});

it('counts an explicitly supplied goalie goal once rather than supplementing it twice', function (): void {
    ($this->goalieGoalCase)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 202)->update(['goals' => 1]);
    expect(($this->boxCheck)()['quality'])->toBe('pass');
});

it('keeps an unexplained goal difference after including the verified goalie goal', function (): void {
    ($this->goalieGoalCase)();
    DB::table('nhl_games')->update(['away_team_score' => 2]);
    expect(($this->boxCheck)()['issues'])->toContain('away skater goals do not match the game total (excluding shootout credit).');
});

it('does not count a shootout goalie attempt as a normal offensive goal', function (): void {
    ($this->goalieGoalCase)();
    DB::table('play_by_plays')->where('nhl_event_id', '1052')->update(['period_type' => 'SO']);
    expect(($this->boxCheck)()['issues'])->toContain('away skater goals do not match the game total (excluding shootout credit).');
});

it('preserves the shootout winner credit exclusion alongside an offensive goalie goal', function (): void {
    ($this->goalieGoalCase)();
    DB::table('nhl_games')->update(['period_type' => 'SO', 'away_team_score' => 2]);
    expect(($this->boxCheck)()['quality'])->toBe('pass');
});

it('rejects unverified goalie scoring evidence instead of hiding the team goal mismatch', function (string $mutation): void {
    ($this->goalieGoalCase)();
    if ($mutation === 'pending') {
        DB::table('nhl_pbp_processing_states')->update(['pending_version' => 2]);
    } elseif ($mutation === 'withdrawn') {
        DB::table('play_by_plays')->where('nhl_event_id', '1052')->update(['withdrawn_at' => now()]);
    } elseif ($mutation === 'wrong team') {
        DB::table('play_by_plays')->where('nhl_event_id', '1052')->update(['event_owner_team_id' => 1]);
    } else {
        DB::table('play_by_plays')->where('nhl_event_id', '1052')->update(['scoring_player_id' => 102]);
    }
    expect(($this->boxCheck)()['issues'])->toContain('away skater goals do not match the game total (excluding shootout credit).');
})->with(['pending', 'withdrawn', 'wrong team', 'different goalie']);

it('retains a genuine team shot discrepancy after including a verified goalie shot', function (): void {
    ($this->goalieShotCase)();
    DB::table('nhl_games')->update(['away_team_sog' => 28]);
    expect(($this->boxCheck)()['issues'])->toContain('away skater SOG do not match the game total.');
});

it('retains a genuine goalie arithmetic discrepancy after excluding an awarded non-shot goal', function (): void {
    ($this->awardedGoalCase)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['saves' => 37]);
    expect(($this->boxCheck)()['issues'])->toContain('Goalie 102: saves plus goals against differ from shots against.');
});

it('does not use unsettled or wrong-game accepted snapshots to excuse either discrepancy', function (string $mutation): void {
    ($this->awardedGoalCase)();
    $query = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001);
    if ($mutation === 'missing') {
        $query->delete();
    } elseif ($mutation === 'pending') {
        $query->update(['pending_version' => 2]);
    } elseif ($mutation === 'removal') {
        $query->update(['removal_candidate' => json_encode(['eventId' => 59])]);
    } elseif ($mutation === 'error') {
        $query->update(['last_error' => 'Provider revision pending']);
    } else {
        $payload = json_decode($query->value('pending_payload'), true);
        if ($mutation === 'wrong_game') {
            $payload['id'] = 2026020999;
        } elseif ($mutation === 'duplicate') {
            $payload['plays'][] = $payload['plays'][count($payload['plays']) - 1];
        } elseif ($mutation === 'missing_event') {
            array_pop($payload['plays']);
        }
        $query->update(['pending_payload' => json_encode($payload)]);
    }
    expect(($this->boxCheck)()['quality'])->toBe('fail');
})->with(['missing', 'pending', 'removal', 'error', 'wrong_game', 'duplicate', 'missing_event']);

it('does not excuse a goalie shot when its stored evidence disagrees with the accepted event', function (string $field, mixed $value): void {
    ($this->goalieShotCase)();
    DB::table('play_by_plays')->where('nhl_event_id', '693')->update([$field => $value]);
    expect(($this->boxCheck)()['issues'])->toContain('away skater SOG do not match the game total.');
})->with([
    'different shooter' => ['shooting_player_id', 201], 'different team' => ['event_owner_team_id', 1],
    'different period' => ['period', 2], 'different type' => ['type_desc_key', 'missed-shot'],
    'different shot type' => ['shot_type', 'snap'], 'withdrawn' => ['withdrawn_at', '2026-12-02 11:00:00'],
]);

it('does not use another goalies or the wrong teams non-shot goal to repair save arithmetic', function (string $field, int $value): void {
    ($this->awardedGoalCase)();
    DB::table('play_by_plays')->where('nhl_event_id', '59')->update([$field => $value]);
    $query = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001);
    $payload = json_decode($query->value('pending_payload'), true);
    $key = $field === 'goalie_in_net_player_id' ? 'goalieInNetId' : 'eventOwnerTeamId';
    foreach ($payload['plays'] as &$event) {
        if ($event['eventId'] === 59) {
            $event['details'][$key] = $value;
        }
    }
    unset($event);
    $query->update(['pending_payload' => json_encode($payload)]);
    expect(($this->boxCheck)()['issues'])->toContain('Goalie 102: saves plus goals against differ from shots against.');
})->with([['goalie_in_net_player_id', 202], ['event_owner_team_id', 1]]);

it('does not use a shootout event as a goalie shot or an awarded normal-game goal', function (string $scenario): void {
    if ($scenario === 'goal') {
        ($this->awardedGoalCase)();
        $id = 59;
    } else {
        ($this->goalieShotCase)();
        $id = 693;
    }
    DB::table('play_by_plays')->where('nhl_event_id', (string) $id)->update(['period_type' => 'SO', 'period' => 5]);
    $query = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001);
    $payload = json_decode($query->value('pending_payload'), true);
    foreach ($payload['plays'] as &$event) {
        if ($event['eventId'] === $id) {
            $event['periodDescriptor'] = ['number' => 5, 'periodType' => 'SO'];
        }
    }
    unset($event);
    $query->update(['pending_payload' => json_encode($payload)]);
    expect(($this->boxCheck)()['quality'])->toBe('fail');
})->with(['goal', 'shot']);

it('does not treat an ordinary shot goal as an awarded-goal exception', function (): void {
    ($this->awardedGoalCase)();
    DB::table('play_by_plays')->where('nhl_event_id', '59')->update(['shot_type' => 'wrist']);
    $query = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001);
    $payload = json_decode($query->value('pending_payload'), true);
    foreach ($payload['plays'] as &$event) {
        if ($event['eventId'] === 59) {
            $event['details']['shotType'] = 'wrist';
        }
    }
    unset($event);
    $query->update(['pending_payload' => json_encode($payload)]);
    expect(($this->boxCheck)()['issues'])->toContain('Goalie 102: saves plus goals against differ from shots against.');
});

describe('corroborated unused goalie appearances', function (): void {
    beforeEach(function (): void {
        // Only explicit import tests may contact the fake providers; health reads stay provider-free.
        $this->importsSourceEvidence = true;
        ($this->ready)();
        Player::withoutEvents(fn () => Player::where('nhl_id', 102)->update(['first_name' => 'Mackenzie', 'last_name' => 'Blackwood']));
        Player::withoutEvents(fn () => Player::create(['nhl_id' => 103, 'first_name' => 'Scott', 'last_name' => 'Wedgewood',
            'nhl_team_id' => 1, 'is_goalie' => true]));
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['sweater_number' => 39, 'toi_seconds' => 1,
            'shifts' => 0, 'saves' => 0, 'shots_against' => 0, 'goals_against' => 0]);
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_team_id' => 1, 'nhl_player_id' => 103,
            'position' => 'G', 'sweater_number' => 41, 'toi_seconds' => 60, 'shifts' => 0, 'saves' => 0,
            'shots_against' => 0, 'goals_against' => 0, 'updated_at' => now()]);
        DB::table('nhl_shifts')->where('nhl_player_id', 102)->delete();
        $state = DB::table('nhl_pbp_processing_states')->where('nhl_game_id', 2026020001);
        $payload = json_decode($state->value('pending_payload'), true);
        $payload['id'] = 2026020001;
        $payload['rosterSpots'][] = ['playerId' => 103, 'teamId' => 1];
        $state->update(['pending_payload' => json_encode($payload)]);
        $this->goalieRawShifts = [];
        foreach ([101 => 10, 103 => 60, 201 => 10, 202 => 10] as $playerId => $seconds) {
            $this->goalieRawShifts[] = ['id' => $playerId, 'playerId' => $playerId, 'typeCode' => 517, 'shiftNumber' => 1,
                'period' => 1, 'startTime' => '00:00', 'endTime' => sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60),
                'duration' => sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60),
                'teamAbbrev' => $playerId < 200 ? 'BOS' : 'TOR', 'teamName' => 'Team', 'firstName' => 'Test', 'lastName' => 'Player'];
        }
        $this->goalieReport = '<table><tr><td>39</td><td>G</td><td>BLACKWOOD, MACKENZIE</td>'
            .str_repeat('<td>&nbsp;</td>', 9).'</tr><tr><td>41</td><td>G</td><td>WEDGEWOOD, SCOTT (OT)</td>'
            .'<td>01:00</td><td>00:00</td><td>00:00</td><td>01:00</td><td>0-0</td><td>0-0</td><td>0-0</td><td>0-0</td><td>0-0</td></tr></table>';
        $this->importGoalieShifts = function (int $reportStatus = 200): void {
            Http::fake([
                'https://api.nhle.com/stats/rest/en/shiftcharts*' => Http::response(['data' => $this->goalieRawShifts, 'total' => count($this->goalieRawShifts)]),
                'https://www.nhl.com/scores/htmlreports/20262027/GS020001.HTM' => function () use ($reportStatus) {
                    if (isset($this->beforeGoalieReport)) {
                        ($this->beforeGoalieReport)();
                    }

                    return Http::response($this->goalieReport, $reportStatus);
                },
            ]);
            app(ImportNhlShifts::class)->import('2026020001');
        };
        $this->shiftCheck = fn (): array => $this->health->assessGame(DB::table('nhl_games')->first(), onlySource: 'shifts')['sources']['shifts'];
    });

    it('imports report evidence and exposes the reconciliation through the saved health inspector', function (): void {
        ($this->importGoalieShifts)();
        $this->assertDatabaseHas('nhl_boxscores', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102, 'toi_seconds' => 1]);
        $this->assertDatabaseMissing('nhl_shifts', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102]);
        $proof = json_decode(DB::table('nhl_game_source_statuses')->where('source', 'shifts')->value('details'), true);
        expect($proof['unused_goalie_appearances'][102]['report_toi_seconds'])->toBe(0)
            ->and($proof['data_count'])->toBe(4)->and(($this->shiftCheck)()['quality'])->toBe('pass');
        ($this->assess)();
        ($this->get)(['source' => 'shifts'])->assertJsonPath('games.0.sources.shifts.quality', 'pass')
            ->assertJsonPath('games.0.sources.shifts.reconciliations.0.nhl_player_id', 102);
        Http::assertSentCount(2);
    });

    it('keeps the missing-shift failure when the game report is unavailable', function (): void {
        ($this->importGoalieShifts)(503);
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('requires an exact named goalie row rather than a missing report row', function (): void {
        $this->goalieReport = str_replace('BLACKWOOD, MACKENZIE', 'ANOTHER, GOALIE', $this->goalieReport);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('requires the report sweater number to match the game boxscore', function (): void {
        $this->goalieReport = str_replace('<td>39</td>', '<td>40</td>', $this->goalieReport);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not reconcile a report that records actual backup ice time', function (): void {
        $this->goalieReport = preg_replace('/<td>&nbsp;<\/td>/', '<td>00:01</td>', $this->goalieReport, 1);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('requires the other goalie report time to match the boxscore', function (): void {
        $this->goalieReport = str_replace('01:00', '02:00', $this->goalieReport);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not waive missing shifts for a skater with one second', function (): void {
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['position' => 'D']);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not waive a longer missing goalie appearance', function (): void {
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['toi_seconds' => 2]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('retains a genuine one-second goalie shift without applying the unused exception', function (): void {
        $this->goalieRawShifts[] = ['id' => 102, 'playerId' => 102, 'typeCode' => 517, 'shiftNumber' => 1,
            'period' => 1, 'startTime' => '00:00', 'endTime' => '00:01', 'duration' => '00:01',
            'teamAbbrev' => 'BOS', 'teamName' => 'Team', 'firstName' => 'Mackenzie', 'lastName' => 'Blackwood'];
        ($this->importGoalieShifts)();
        $this->assertDatabaseHas('nhl_shifts', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102, 'shift_duration_seconds' => 1]);
        expect(($this->shiftCheck)()['quality'])->toBe('pass')->and(($this->shiftCheck)()['reconciliations'])->toBe([]);
        Http::assertSentCount(1);
    });

    it('does not excuse a goalie whose raw shift exists but is unusable', function (): void {
        $this->goalieRawShifts[] = ['id' => 102, 'playerId' => 102, 'typeCode' => 517, 'shiftNumber' => 1,
            'period' => 1, 'startTime' => '00:00', 'endTime' => '00:00', 'duration' => '00:00',
            'teamAbbrev' => 'BOS', 'teamName' => 'Team', 'firstName' => 'Mackenzie', 'lastName' => 'Blackwood'];
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail')->and(($this->shiftCheck)()['reconciliations'])->toBe([]);
    });

    it('does not waive a goalie who faced a shot', function (): void {
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['shots_against' => 1, 'saves' => 1]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not waive a goalie referenced by accepted play by play', function (): void {
        $event = ($this->boxEvent)(2, 'shot-on-goal', ['eventOwnerTeamId' => 2, 'shootingPlayerId' => 201, 'goalieInNetId' => 102, 'shotType' => 'wrist']);
        ($this->acceptBoxEvents)([$event]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not waive a goalie referenced only in accepted raw event details', function (): void {
        $state = DB::table('nhl_pbp_processing_states');
        $payload = json_decode($state->value('pending_payload'), true);
        $payload['plays'][0]['details']['goalieInNetId'] = 102;
        $state->update(['pending_payload' => json_encode($payload)]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not reconcile while an accepted PBP revision is unfinished', function (): void {
        DB::table('nhl_pbp_processing_states')->update(['pending_version' => 2]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('does not reconcile an incomplete accepted event manifest', function (): void {
        DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => 'missing-from-snapshot', 'period' => 1, 'type_desc_key' => 'stoppage']);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('invalidates saved reconciliation after a boxscore correction', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['shots_against' => 1]);
        expect(($this->shiftCheck)()['quality'])->toBe('fail')->and(($this->shiftCheck)()['reconciliations'])->toBe([]);
    });

    it('does not publish reconciliation when sources change while the report is being fetched', function (): void {
        $this->beforeGoalieReport = fn () => DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['shots_against' => 1]);
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail')->and(($this->shiftCheck)()['reconciliations'])->toBe([]);
    });

    it('invalidates saved reconciliation after a PBP participant correction', function (): void {
        ($this->importGoalieShifts)();
        DB::table('play_by_plays')->where('nhl_event_id', '1')->update(['goalie_in_net_player_id' => 102]);
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('invalidates saved reconciliation after a raw interval correction', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_shifts')->where('nhl_player_id', 103)->update(['shift_end_seconds' => 59]);
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('preserves reconciliation through derived enrichment without source changes', function (): void {
        ($this->importGoalieShifts)();
        DB::table('play_by_plays')->update(['metadata' => json_encode(['html_enriched' => true])]);
        DB::table('nhl_shifts')->update(['pos_type' => 'G']);
        expect(($this->shiftCheck)()['quality'])->toBe('pass');
    });

    it('replaces old reconciliation evidence when a later report no longer corroborates it', function (): void {
        ($this->importGoalieShifts)();
        $this->goalieReport = '<html>Report unavailable</html>';
        ($this->importGoalieShifts)();
        expect(($this->shiftCheck)()['quality'])->toBe('fail');
    });

    it('uses the same verified unused goalie evidence in Tier 3 source exposure auditing', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_game_summaries')->updateOrInsert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 102], ['nhl_team_id' => 1, 'toi' => 1]);
        $issues = app(\App\Services\NhlPregameSourceRepairs::class)->auditGames(collect([DB::table('nhl_games')->first()]));
        $players = collect($issues[2026020001] ?? [])->flatMap(fn ($issue): array => $issue['evidence'])->pluck('player_id');
        expect($players->all())->not->toContain(102)->toContain(101);
        $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102, 'toi' => 1]);
        $this->assertDatabaseMissing('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 102]);
    });

    it('does not let stale unused goalie evidence bypass Tier 3 missing exposure', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_game_summaries')->updateOrInsert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 102], ['nhl_team_id' => 1, 'toi' => 1]);
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['shots_against' => 1]);
        $issues = app(\App\Services\NhlPregameSourceRepairs::class)->auditGames(collect([DB::table('nhl_games')->first()]));
        $players = collect($issues[2026020001] ?? [])->flatMap(fn ($issue): array => $issue['evidence'])->pluck('player_id');
        expect($players->all())->toContain(102);
    });

    it('does not exempt a longer derived appearance using a one second unused goalie proof', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_game_summaries')->updateOrInsert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 102], ['nhl_team_id' => 1, 'toi' => 2]);
        $issues = app(\App\Services\NhlPregameSourceRepairs::class)->auditGames(collect([DB::table('nhl_games')->first()]));
        expect(collect($issues[2026020001] ?? [])->flatMap(fn ($issue): array => $issue['evidence'])->pluck('player_id')->all())->toContain(102);
    });

    it('honors current unused goalie proof in the older maintenance source gap check', function (): void {
        ($this->importGoalieShifts)();
        DB::table('nhl_game_summaries')->updateOrInsert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 102], ['nhl_team_id' => 1, 'toi' => 1]);
        foreach (DB::table('nhl_game_summaries')->where('nhl_player_id', '<>', 102)->get() as $summary) {
            DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
                'player_id' => Player::where('nhl_id', $summary->nhl_player_id)->value('id'),
                'nhl_player_id' => $summary->nhl_player_id, 'team_id' => $summary->nhl_team_id, 'strength' => 'EV', 'toi' => $summary->toi]);
        }
        $model = \App\Models\NhlModelRun::create(['run_key' => 'unused-goalie-context', 'name' => 'Sep2026',
            'model_family' => 'sat', 'workflow_stage' => 'training', 'model_version' => 'fixture', 'status' => 'complete']);
        $this->mock(\App\Services\NhlSatPregameWorkspace::class)->shouldReceive('pilot')->andReturn($model);
        $run = \App\Models\NhlPregameContextRun::create(['model_run_id' => $model->id, 'action' => 'backfill',
            'status' => 'running', 'season_ids' => ['20262027'],
            'options' => ['workstream_pipeline' => true, 'repair_sources' => true, 'source_audit_version' => 1]]);
        $service = app(\App\Services\NhlPregameSourceRepairs::class);
        expect($service->gaps($run)[2026020001] ?? [])->not->toContain('Missing player strength/on-ice summaries for this historical game.');
        DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['shots_against' => 1]);
        expect($service->gaps($run)[2026020001] ?? [])->toContain('Missing player strength/on-ice summaries for this historical game.');
    });
});

it('detects overlapping player source intervals without treating touching or other period rows as overlaps', function (int $start, int $period, bool $fail): void {
    ($this->ready)();
    DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101,
        'shift_number' => 2, 'period' => $period, 'start_time' => '00:05', 'end_time' => '00:20',
        'shift_start_seconds' => $start, 'shift_end_seconds' => 20, 'team_abbrev' => 'T1',
        'team_name' => 'Team', 'first_name' => 'Test', 'last_name' => 'Player', 'updated_at' => now()]);
    $game = DB::table('nhl_games')->where('nhl_game_id', 2026020001)->first();
    $finding = $this->health->assessGame($game, null, 'shifts')['sources']['shifts'];
    expect(collect($finding['issues'])->contains(fn ($issue) => str_contains($issue, 'overlapping source shifts')))->toBe($fail);
    expect($finding['quality'])->toBe($fail ? 'fail' : 'pass');
})->with(['overlap' => [5, 1, true], 'touching intervals' => [10, 1, false], 'different periods' => [5, 2, false]]);
