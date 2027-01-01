<?php

declare(strict_types=1);

use App\Jobs\CheckNhlTierTwoFactsJob;
use App\Jobs\RepairNhlTierTwoFactsJob;
use App\Models\NhlTierTwoFactMonitor;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlSatPregameWorkspace;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactAudit;
use App\Services\NhlTierTwoFactHealth;
use App\Services\ResolveNhlUnit;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03T12:00:00Z'));
    Http::preventStrayRequests();
    Bus::fake();
    config(['cache.default' => 'array']);
    Cache::store('array')->flush();
    $sequence = 0;
    Str::createUuidsUsing(function () use (&$sequence) {
        return \Ramsey\Uuid\Uuid::fromString(sprintf('22222222-2222-4222-8222-%012d', ++$sequence));
    });
    DB::swap(Mockery::mock(DB::getFacadeRoot())->makePartial());
    DB::shouldReceive('afterCommit')->andReturnUsing(fn (callable $callback) => $callback());
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->blocked = false;
    $tierOne = $this->mock(NhlTierOneHealth::class);
    $tierOne->shouldReceive('cache')->andReturn(Cache::store('array'));
    $tierOne->shouldReceive('assessGame')->andReturnUsing(function ($game, $ignoreRepairId = null, $onlySource = null): array {
        return ['sources' => [$onlySource => ['coverage' => $this->blocked ? 'missing' : 'complete',
            'quality' => $this->blocked ? 'unchecked' : 'pass', 'issues' => [], 'unchecked' => $this->blocked ? ['Source unavailable.'] : []]]];
    });
    $this->health = new class extends NhlTierTwoFactHealth
    {
        /** Isolate prepared publications and locks from real infrastructure. */
        public function cache(): Repository
        {
            return Cache::store('array');
        }
    };
    $this->app->instance(NhlTierTwoFactHealth::class, $this->health);
    $this->inventory = ['20262027' => [2026020001]];
    $this->mock(NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturnUsing(fn () => $this->inventory);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->base = '/admin/nhl-game-imports/facts';
    $this->scope = ['season' => '20262027', 'fact_type' => 'shot_facts'];
    $this->game = function (int $id = 2026020001, string $state = 'FINAL'): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2,
            'game_date' => '2026-12-01', 'game_dow' => 'Tue', 'game_month' => 'Dec', 'start_time_utc' => '2026-12-01 23:00:00',
            'game_state' => $state, 'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'BOS', 'away_team_abbrev' => 'TOR',
            'home_team_score' => 0, 'away_team_score' => 0, 'home_team_sog' => 0, 'away_team_sog' => 0,
            'created_at' => now(), 'updated_at' => now()]);
    };
    $this->shot = function (bool $withFact = true): int {
        ($this->game)();
        $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001, 'nhl_event_id' => '1',
            'type_desc_key' => 'shot-on-goal', 'shooting_player_id' => 101, 'goalie_in_net_player_id' => 201,
            'event_owner_team_id' => 1, 'strength' => 'EV', 'period' => 1, 'period_type' => 'REG',
            'seconds_in_game' => 30, 'shot_distance' => 10, 'shot_angle' => 20, 'created_at' => now(), 'updated_at' => now()]);
        if ($withFact) {
            DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $event, 'nhl_game_id' => 2026020001,
                'nhl_event_id' => '1', 'attempt_result' => 'saved', 'fact_version' => 'shot_attempt_facts_v2',
                'team_id' => 1, 'shooter_player_id' => 101, 'goalie_player_id' => 201, 'strength' => 'EV',
                'seconds_in_game' => 30, 'shot_distance' => 10, 'shot_angle' => 20,
                'is_shot_attempt' => true, 'is_shot_on_goal' => true, 'is_unblocked_attempt' => true, 'is_goal' => false,
                'created_at' => now(), 'updated_at' => now()]);
        }

        return $event;
    };
    $this->graph = function (): array {
        $event = ($this->shot)();
        $players = $units = [];
        foreach ([101 => [1, 'BOS'], 201 => [2, 'TOR']] as $id => [$team, $abbrev]) {
            $player = Player::withoutEvents(fn () => Player::create(['nhl_id' => $id, 'first_name' => 'Test', 'last_name' => 'Player'.$id,
                'pos_type' => 'F', 'position' => 'C']));
            $players[$id] = $player;
            $unit = app(ResolveNhlUnit::class)->resolve('F', [$id], $abbrev);
            $units[$id] = $unit;
            DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id, 'shift_number' => 1,
                'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00', 'shift_start_seconds' => 0,
                'shift_end_seconds' => 60, 'shift_duration_seconds' => 60, 'team_abbrev' => $abbrev,
                'team_name' => 'Team', 'first_name' => 'Test', 'last_name' => 'Player', 'updated_at' => now()]);
            $shift = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001, 'unit_id' => $unit->id,
                'team_id' => $team, 'team_abbrev' => $abbrev, 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
                'start_game_seconds' => 0, 'end_game_seconds' => 60, 'seconds' => 60]);
            DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
            $counts = $team === 1 ? ['sf' => 1, 'satf' => 1, 'ff' => 1] : ['sa' => 1, 'sata' => 1, 'fa' => 1];
            DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
                'player_id' => $player->id, 'nhl_player_id' => $id, 'team_id' => $team, 'strength' => 'EV', 'toi' => 60, 'shifts' => 1, ...$counts]);
            DB::table('nhl_unit_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
                'unit_id' => $unit->id, 'team_id' => $team, 'strength' => 'EV', 'toi' => 60, 'shifts' => 1, ...$counts]);
            DB::table('nhl_unit_game_summaries')->insert(['nhl_game_id' => 2026020001, 'unit_id' => $unit->id,
                'team_id' => $team, 'toi' => 60, 'shifts' => 1, ...$counts]);
        }

        return [$event, $players, $units];
    };
    $this->read = fn (array $extra = []) => $this->actingAs($this->admin)->getJson($this->base.'?'.http_build_query([...$this->scope, 'filter' => 'all', ...$extra]));
    $this->eventUrl = fn (array $extra = []) => $this->base.'/event?'.http_build_query([
        ...$this->scope, 'game_id' => 2026020001, 'event_id' => 1, ...$extra]);
    $this->eventRead = fn (array $extra = []) => $this->actingAs($this->admin)->getJson(($this->eventUrl)($extra));
    $this->play = function (string $fact = 'shot_facts'): NhlTierTwoFactMonitor {
        $this->health->setEnabled($fact, ['20262027'], 2, true);

        return NhlTierTwoFactMonitor::where('fact_type', $fact)->whereNotNull('lease_token')->firstOrFail();
    };
    $this->work = fn ($row) => $this->health->work((int) $row->id, $row->lease_token);
});

afterEach(function (): void {
    Str::createUuidsNormally();
});

it('persists the supported CBJ VAN expiry adjustment and exposes its evidence through the game inspector', function (): void {
    ($this->game)();
    $events = [];
    foreach ([
        [1, 'period-start', 0, 1, '1551', []],
        [970, 'penalty', 3434, 1, '1551', ['duration' => 2, 'penalty_type_code' => 'MIN', 'committed_by_player_id' => 8482691]],
        [1002, 'penalty', 3553, 2, '0641', ['duration' => 2, 'penalty_type_code' => 'MIN', 'committed_by_player_id' => 8482475]],
        [999, 'faceoff', 3553, 2, '1451', ['fo_winning_player_id' => 9001, 'fo_losing_player_id' => 9002]],
        [1007, 'shot-on-goal', 3583, 2, '0551', ['shooting_player_id' => 8480893]],
        [1009, 'blocked-shot', 3586, 2, '0551', ['shooting_player_id' => 8482705, 'blocking_player_id' => 8480012]],
    ] as $order => [$number, $type, $second, $team, $code, $extra]) {
        $period = $second === 0 ? 1 : 3;
        $clock = $second % 1200;
        $events[$number] = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001,
            'nhl_event_id' => (string) $number, 'period' => $period, 'period_type' => 'REG', 'sort_order' => $order,
            'time_in_period' => sprintf('%02d:%02d', intdiv($clock, 60), $clock % 60), 'seconds_in_game' => $second,
            'type_desc_key' => $type, 'event_owner_team_id' => $team, 'situation_code' => $code, 'strength' => 'EV',
            'metadata' => json_encode(['event' => ['eventId' => $number], 'provider' => 'preserve']), ...$extra]);
    }
    \App\Services\NhlPenaltyTimeline::reconcileGame(2026020001);
    foreach ([1007, 1009] as $number) {
        $this->assertDatabaseHas('play_by_plays', ['id' => $events[$number], 'strength' => 'PK']);
    }
    $faceoff = DB::table('play_by_plays')->where('id', $events[999])->first();
    $metadata = json_decode($faceoff->metadata, true);
    expect($metadata['penalty_state']['expiry_adjustment']['effective_expiry_second'])->toBe(3553)
        ->and($metadata['penalty_state']['expiry_adjustment']['scheduled_expiry_second'])->toBe(3554)
        ->and($metadata['event'])->toBe(['eventId' => 999])->and($metadata['provider'])->toBe('preserve')
        ->and($faceoff->situation_code)->toBe('1451')->and((int) $faceoff->seconds_in_game)->toBe(3553);
    foreach ([1 => [9002, 9011, 9012, 9013, 9014, 9003], 2 => [9001, 9021, 9022, 9023, 9024]] as $team => $roster) {
        foreach ($roster as $id) {
            $goalie = $id === 9003;
            Player::withoutEvents(fn () => Player::create(['nhl_id' => $id, 'first_name' => 'Late', 'last_name' => 'Player'.$id,
                'position' => $goalie ? 'G' : 'C', 'pos_type' => $goalie ? 'G' : 'F', 'is_goalie' => $goalie]));
            DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id, 'shift_number' => 1,
                'period' => 3, 'start_time' => '19:13', 'end_time' => '20:00', 'shift_start_seconds' => 3553,
                'shift_end_seconds' => 3600, 'shift_duration_seconds' => 47, 'team_abbrev' => $team === 1 ? 'BOS' : 'TOR',
                'team_name' => 'Team', 'first_name' => 'Late', 'last_name' => 'Player'.$id]);
        }
    }
    app(\App\Services\MakeNhlGameShiftUnits::class)->make(2026020001);
    $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->andReturn([]);
    app()->make(\App\Services\ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])->connect();
    ($this->eventRead)(['event_id' => 999])->assertOk()
        ->assertJsonPath('event.penalty_state.quality', 'pass')
        ->assertJsonPath('event.penalty_state.expiry_adjustment.effective_expiry_second', 3553)
        ->assertJsonPath('event.penalty_state.expiry_adjustment.confirmation_event_id', $events[1007]);
    $response = ($this->eventRead)(['event_id' => 1009])->assertOk()
        ->assertJsonPath('event.strength', 'PK')->assertJsonPath('event.penalty_state.quality', 'pass');
    expect(collect($response->json('units'))->where('team', 'TOR')->pluck('unit_type')->all())->toBe(['PK'])
        ->and(collect($response->json('units'))->where('team', 'BOS')->pluck('unit_type')->all())->toContain('PP');
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});

describe('identified same-clock fighting penalties', function (): void {
    beforeEach(function (): void {
        $this->fightingLinks = function (string $mutation = ''): array {
            ($this->game)();
            $groups = [
                ['BOS', 1, 'F', [101, 103, 104], 2400, 2409],
                ['BOS', 1, 'F', [102, 103, 104], 2409, 2430],
                ['BOS', 1, 'D', [105, 106], 2400, 2430],
                ['BOS', 1, 'G', [107], 2400, 2430],
                ['TOR', 2, 'F', [201, 203, 204], 2400, 2430],
                ['TOR', 2, 'D', [205, 206], 2400, 2430],
                ['TOR', 2, 'G', [207], 2400, 2430],
            ];
            $created = $shifts = [];
            foreach ($groups as [$abbrev, $team, $type, $ids, $from, $to]) {
                foreach ($ids as $id) {
                    if (isset($created[$id])) {
                        continue;
                    }
                    $created[$id] = true;
                    Player::withoutEvents(fn () => Player::create(['nhl_id' => $id,
                        'first_name' => 'Boundary', 'last_name' => 'Player'.$id, 'position' => $type === 'F' ? 'C' : $type,
                        'pos_type' => $type, 'is_goalie' => $type === 'G']));
                    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_team_id' => $team,
                        'nhl_player_id' => $id, 'sweater_number' => $id % 100, 'position' => $type === 'F' ? 'C' : $type]);
                    $start = $id === 102 ? 2409 : 2400;
                    $end = $id === 101 ? 2409 : 2430;
                    DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id,
                        'shift_number' => 1, 'period' => 3, 'start_time' => $start === 2409 ? '00:09' : '00:00',
                        'end_time' => $end === 2409 ? '00:09' : '00:30', 'shift_start_seconds' => $start,
                        'shift_end_seconds' => $end, 'shift_duration_seconds' => $end - $start,
                        'team_abbrev' => $abbrev, 'team_name' => $abbrev, 'first_name' => 'Boundary', 'last_name' => 'Player'.$id]);
                }
                $unit = app(ResolveNhlUnit::class)->resolve($type, $ids, $abbrev);
                $shifts[] = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001,
                    'unit_id' => $unit->id, 'team_id' => $team, 'team_abbrev' => $abbrev, 'period' => 3,
                    'start_game_seconds' => $from, 'end_game_seconds' => $to, 'seconds' => $to - $from]);
            }
            // Insert in reverse source order; HTML also starts with the other team's penalty.
            $events = [];
            foreach ([744 => [201, 2, 20], 740 => [101, 1, 10]] as $number => [$player, $team, $order]) {
                $events[$number] = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001,
                    'nhl_event_id' => (string) $number, 'period' => 3, 'period_type' => 'REG', 'time_in_period' => '00:09',
                    'seconds_in_game' => 2409, 'sort_order' => $order, 'type_desc_key' => 'penalty',
                    'event_owner_team_id' => $team, 'committed_by_player_id' => $player,
                    'drawn_by_player_id' => $team === 1 ? 201 : 101, 'duration' => 5, 'penalty_type_code' => 'MAJ',
                    'strength' => 'EV', 'situation_code' => '1551', 'metadata' => json_encode(['provider' => 'preserve'])]);
            }
            $this->fightingRows = [];
            foreach (['TOR' => 102, 'BOS' => 101] as $penalizedTeam => $homeForward) {
                $roster = [];
                foreach (['BOS' => [$homeForward, 103, 104, 105, 106, 107], 'TOR' => [201, 203, 204, 205, 206, 207]] as $abbrev => $ids) {
                    foreach ($ids as $id) {
                        $roster[] = ['team_abbrev' => $abbrev, 'nhl_player_id' => $id,
                            'sweater_number' => $id % 100, 'position_code' => $id % 100 === 7 ? 'G' : ($id % 100 >= 5 ? 'D' : 'C')];
                    }
                }
                $this->fightingRows[] = ['period' => 3, 'time_in_period' => '0:09', 'type' => 'penalty',
                    'team' => $penalizedTeam, 'description' => $penalizedTeam.' #1 PLAYER Fighting (maj)(5 min)',
                    'on_ice_players' => $roster];
            }
            if ($mutation === 'duplicate html') {
                $this->fightingRows[] = $this->fightingRows[1];
            } elseif ($mutation === 'duplicate api') {
                $duplicate = (array) DB::table('play_by_plays')->where('id', $events[740])->first();
                unset($duplicate['id']);
                DB::table('play_by_plays')->insert([...$duplicate, 'nhl_event_id' => '741', 'sort_order' => 11]);
            } elseif ($mutation === 'unknown jersey') {
                $this->fightingRows[1]['description'] = 'BOS #99 PLAYER Fighting (maj)(5 min)';
            } elseif ($mutation === 'recorded roster conflict') {
                DB::table('play_by_plays')->where('id', $events[744])->update(['situation_code' => '1541']);
            } elseif ($mutation === 'duplicate roster player') {
                $this->fightingRows[0]['on_ice_players'][] = $this->fightingRows[0]['on_ice_players'][0];
            }
            $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')
                ->with(2026020001)->andReturn(['playByPlay' => 'https://example.test/fighting-penalties']);
            $this->mock(\App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturnUsing(fn () => $this->fightingRows);
            Http::fake(['https://example.test/fighting-penalties' => Http::response('fixed fighting report', 200)]);
            $linker = app()->make(\App\Services\ConnectEventsToUnitShifts::class, ['gameId' => 2026020001]);

            return compact('events', 'shifts', 'linker');
        };
        $this->fightingMetadata = fn (int $event): array => json_decode(DB::table('play_by_plays')->where('id', $event)->value('metadata'), true) ?: [];
    });

    it('links the outgoing penalized player rather than the replacement from another same-clock penalty', function (): void {
        $fixture = ($this->fightingLinks)();
        $fixture['linker']->connect();
        $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['events'][740], 'unit_shift_id' => $fixture['shifts'][0]]);
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['events'][740], 'unit_shift_id' => $fixture['shifts'][1]]);
        $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['events'][744], 'unit_shift_id' => $fixture['shifts'][1]]);
    });

    it('saves independent roster evidence for each uniquely identified fighting penalty', function (): void {
        $fixture = ($this->fightingLinks)();
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        foreach ([740 => 101, 744 => 102] as $number => $expected) {
            $metadata = ($this->fightingMetadata)($fixture['events'][$number]);
            expect(array_column($metadata['html_on_ice']['players'], 'nhl_player_id'))->toContain($expected)
                ->not->toContain($expected === 101 ? 102 : 101);
            expect($metadata['provider'])->toBe('preserve');
        }
        $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
        expect(implode(' ', $result['issues']))->not->toContain('missing an on-ice link')
            ->and(implode(' ', $result['unchecked']))->not->toContain('ambiguous shift-boundary participant');
    });

    it('retains Kostin on event 744 when the NHL HTML replacement roster conflicts with API manpower', function (string $mutation): void {
        $fixture = ($this->fightingLinks)($mutation);
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['events'][744], 'unit_shift_id' => $fixture['shifts'][0]]);
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['events'][744], 'unit_shift_id' => $fixture['shifts'][1]]);
        expect(($this->fightingMetadata)($fixture['events'][744]))->not->toHaveKey('html_on_ice');
        $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
        expect(implode(' ', $result['issues']))->not->toContain('missing an on-ice link for event 744')
            ->and(implode(' ', $result['unchecked']))->not->toContain('Event 744 has an ambiguous shift-boundary participant');
    })->with(['recorded roster conflict', 'duplicate roster player']);

    it('shows the retained ending roster for event 744 through the authorized inspector', function (): void {
        $fixture = ($this->fightingLinks)('recorded roster conflict');
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        $response = ($this->eventRead)(['event_id' => 744])->assertOk();
        $ids = collect($response->json('units'))->flatMap(fn ($unit) => array_column($unit['members'], 'nhl_player_id'))->all();
        expect($ids)->toContain(101)->not->toContain(102);
    });

    it('retains ending-shift links and withholds confirmation for unresolved penalty identity', function (string $mutation): void {
        $fixture = ($this->fightingLinks)($mutation);
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['events'][740], 'unit_shift_id' => $fixture['shifts'][0]]);
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['events'][740], 'unit_shift_id' => $fixture['shifts'][1]]);
        expect(($this->fightingMetadata)($fixture['events'][740]))->not->toHaveKey('html_on_ice');
    })->with(['duplicate html', 'duplicate api', 'unknown jersey']);

    it('shows the repaired penalty participants through the authorized event inspector', function (): void {
        $fixture = ($this->fightingLinks)();
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        $response = $this->actingAs($this->admin)->getJson(($this->eventUrl)(['event_id' => 740]))->assertOk();
        $ids = collect($response->json('units'))->flatMap(fn ($unit) => array_column($unit['members'], 'nhl_player_id'))->all();
        expect($ids)->toContain(101)->not->toContain(102);
    });

    it('invalidates independent penalty roster proof when the penalized player changes', function (): void {
        $fixture = ($this->fightingLinks)();
        $fixture['linker']->connect();
        app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
        $saved = ($this->fightingMetadata)($fixture['events'][740])['html_on_ice']['fingerprint'];
        DB::table('play_by_plays')->where('id', $fixture['events'][740])->update(['committed_by_player_id' => 102]);
        $event = DB::table('play_by_plays')->where('id', $fixture['events'][740])->first();
        expect(\App\Services\VerifyNhlHtmlPlayByPlay::participantFingerprint($event))->not->toBe($saved);
    });

    it('rejects a penalty report row with a conflicting event or actor identity', function (array $overrides): void {
        $event = (object) ['type_desc_key' => 'penalty', 'period' => 3, 'time_in_period' => '00:09',
            'event_owner_team_id' => 1, 'committed_by_player_id' => 101];
        $row = ['period' => 3, 'time_in_period' => '0:09', 'type' => 'penalty', 'team' => 'BOS',
            'description' => 'BOS #1 PLAYER Fighting (maj)(5 min)', ...$overrides];
        expect(\App\Services\NhlHtmlPbpReportParser::penaltyRowMatches($event, $row,
            ['BOS' => [1 => 101], 'TOR' => [1 => 201]], ['BOS' => 1, 'TOR' => 2]))->toBeFalse();
    })->with([
        'other period' => [['period' => 2]], 'other clock' => [['time_in_period' => '00:10']],
        'other type' => [['type' => 'faceoff']], 'other team' => [['team' => 'TOR']],
        'other actor' => [['description' => 'BOS #99 PLAYER Fighting (maj)(5 min)']],
        'opponent actor in description' => [['description' => 'TOR #1 PLAYER Fighting (maj)(5 min)']],
        'unresolved actor' => [['description' => 'BOS PLAYER Fighting (maj)(5 min)']],
    ]);

    it('matches a bench penalty only to its own team without borrowing a named player', function (): void {
        $event = (object) ['type_desc_key' => 'penalty', 'period' => 1, 'time_in_period' => '00:09',
            'event_owner_team_id' => 1, 'committed_by_player_id' => null];
        $row = ['period' => 1, 'time_in_period' => '0:09', 'type' => 'penalty', 'team' => 'BOS',
            'description' => 'BOS TEAM Too many men on the ice(2 min)'];
        expect(\App\Services\NhlHtmlPbpReportParser::penaltyRowMatches($event, $row, [], ['BOS' => 1]))->toBeTrue()
            ->and(\App\Services\NhlHtmlPbpReportParser::penaltyRowMatches($event,
                [...$row, 'description' => 'BOS #1 PLAYER Fighting (maj)(5 min)'], ['BOS' => [1 => 101]], ['BOS' => 1]))->toBeFalse();
    });
});

it('retains a focused game after an authorized checker action without changing the season denominator', function (): void {
    ($this->shot)();
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [...$this->scope, 'enabled' => true])->assertOk();
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['fact_type' => 'shot_facts', 'is_enabled' => true]);
    ($this->work)(NhlTierTwoFactMonitor::firstOrFail());
    ($this->read)(['game_id' => 2026020001])->assertOk()->assertJsonPath('focused_game_id', 2026020001)
        ->assertJsonCount(1, 'games')->assertJsonPath('games.0.game_id', 2026020001)->assertJsonPath('summary.total', 1);
});

it('rejects focused fact games outside the shared season inventory', function (): void {
    ($this->read)(['game_id' => 2025020001])->assertUnprocessable();
});

it('rejects same season focused fact games outside the shared inventory', function (): void {
    ($this->read)(['game_id' => 2026020002])->assertUnprocessable();
});

it('validates focused fact game identities before reading findings', function (): void {
    ($this->read)(['game_id' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['game_id']);
});

it('does not allow guests to read focused fact findings', function (): void {
    $this->getJson($this->base.'?'.http_build_query([...$this->scope, 'game_id' => 2026020001]))->assertUnauthorized();
});

it('does not allow ordinary members to read focused fact findings', function (): void {
    $this->actingAs(User::factory()->create())->getJson($this->base.'?'.http_build_query([...$this->scope, 'game_id' => 2026020001]))->assertForbidden();
});

it('returns an empty focused result rather than substituting a different game', function (): void {
    ($this->read)(['game_id' => 2026020001])->assertOk()->assertJsonCount(0, 'games')->assertJsonPath('focused_game_id', 2026020001);
    Bus::assertNothingDispatched();
});

it('provides exact source links for previously saved prerequisite findings', function (): void {
    $finding = ['game_id' => 2026020001, 'date' => '2026-12-01', 'away' => 'TOR', 'home' => 'BOS',
        'coverage' => 'partial', 'quality' => 'unchecked', 'checked_at' => now()->toIso8601String(), 'records' => 1,
        'issues' => [], 'unchecked' => ['Tier 1 shifts: Missing raw shifts.'], 'blocked' => true, 'repairable' => false];
    $this->health->publish('20262027', 2, 'shot_facts', $finding);
    ($this->read)(['game_id' => 2026020001])->assertOk()->assertJsonPath('games.0.prerequisites.0.dataset', 'shifts')
        ->assertJsonPath('games.0.prerequisites.0.game_id', 2026020001);
});

it('does not invent a source link from unstructured uncertainty', function (): void {
    $this->health->publish('20262027', 2, 'shot_facts', ['game_id' => 2026020001, 'date' => '2026-12-01', 'away' => 'TOR', 'home' => 'BOS',
        'coverage' => 'partial', 'quality' => 'unchecked', 'checked_at' => now()->toIso8601String(), 'records' => 1,
        'issues' => [], 'unchecked' => ['Historical evidence is ambiguous.'], 'blocked' => true, 'repairable' => false]);
    ($this->read)(['game_id' => 2026020001])->assertOk()->assertJsonCount(0, 'games.0.prerequisites');
});

it('blocks guest event evidence reads', function (): void {
    $this->getJson(($this->eventUrl)())->assertUnauthorized();
});

it('blocks ordinary members from event evidence', function (): void {
    $this->actingAs(User::factory()->create())->getJson(($this->eventUrl)())->assertForbidden();
});

it('rejects event evidence outside the shared game inventory', function (): void {
    ($this->eventRead)(['game_id' => 2026020002])->assertUnprocessable();
});

it('rejects event evidence from a season outside the shared inventory', function (): void {
    ($this->eventRead)(['season' => '20252026'])->assertConflict();
});

it('validates event evidence identities and dataset keys', function (): void {
    ($this->eventRead)(['event_id' => 'invalid', 'fact_type' => 'invented'])->assertUnprocessable()
        ->assertJsonValidationErrors(['event_id', 'fact_type']);
});

it('does not substitute a different event when the requested NHL event is missing', function (): void {
    ($this->shot)();
    ($this->eventRead)(['event_id' => 75])->assertNotFound();
});

it('reads exact event unit and raw shift evidence after a checker action without dispatching repairs', function (): void {
    [$event] = ($this->graph)();
    $monitor = ($this->play)('on_ice');
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['id' => $monitor->id, 'is_enabled' => true]);
    ($this->work)($monitor);
    Bus::fake();
    ($this->eventRead)()->assertOk()->assertJsonPath('event.event_id', 1)
        ->assertJsonPath('game.away', 'TOR')->assertJsonCount(2, 'units')
        ->assertJsonPath('units.0.members.0.nhl_player_id', 101)
        ->assertJsonPath('units.0.members.0.shifts.0.start.elapsed', '00:00');
    $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $event]);
    Bus::assertNothingDispatched();
});

it('compares event strength from each linked unit teams perspective', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['strength' => 'PP']);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.event_strength_for_team', 'PP')
        ->assertJsonPath('units.0.unit_strength', 'EV')->assertJsonPath('units.0.strength_agrees', false)
        ->assertJsonPath('units.1.event_strength_for_team', 'PK');
});

it('exposes recorded event clock and manpower without replacing the provider values', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['time_in_period' => '00:30', 'time_remaining' => '19:30', 'situation_code' => '1541']);
    ($this->eventRead)()->assertOk()->assertJsonPath('event.clock.remaining', '19:30')
        ->assertJsonPath('event.manpower.away_skaters', 5)->assertJsonPath('event.manpower.home_skaters', 4);
});

it('explains the preceding second used at an exact shift end', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => 60]);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.uses_prior_second', true)
        ->assertJsonPath('units.0.comparison_second', 59)->assertJsonPath('units.0.event_offset_seconds', 60);
});

it('keeps out of shift links visible rather than dropping conflicting evidence', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => 90]);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.event_inside_shift', false);
});

it('shows raw shift absence for named unit members', function (): void {
    ($this->graph)();
    DB::table('nhl_shifts')->where('nhl_player_id', 101)->delete();
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.members.0.name', 'Test Player101')
        ->assertJsonCount(0, 'units.0.members.0.shifts');
});

it('retains unknown player identities without inventing a name', function (): void {
    ($this->shot)();
    ($this->eventRead)()->assertOk()->assertJsonPath('event.participants.shooting_player_id.nhl_player_id', 101)
        ->assertJsonPath('event.participants.shooting_player_id.name', null);
});

it('shows withdrawn selected events while excluding withdrawn surrounding penalties', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['withdrawn_at' => now()]);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'type_desc_key' => 'penalty',
        'seconds_in_game' => 20, 'duration' => 2, 'withdrawn_at' => now()]);
    ($this->eventRead)()->assertOk()->assertJsonCount(0, 'timeline')->assertJsonPath('event.event_id', 1);
});

it('exposes penalty clocks duration and scheduled expiry without claiming active penalties', function (): void {
    ($this->graph)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '75', 'type_desc_key' => 'penalty',
        'period' => 1, 'seconds_in_game' => 20, 'duration' => 2, 'penalty_type_code' => 'MIN', 'desc_key' => 'tripping',
        'committed_by_player_id' => 101, 'drawn_by_player_id' => 201, 'sort_order' => 2]);
    $response = ($this->eventRead)()->assertOk();
    $penalty = collect($response->json('timeline'))->firstWhere('event_id', 75);
    expect($penalty)->toMatchArray(['duration_minutes' => 2, 'penalty_type' => 'MIN', 'nominal_penalty_end_seconds' => 140]);
    expect($penalty['clock']['remaining'])->toBe('19:40');
    expect($penalty['nominal_penalty_end']['elapsed'])->toBe('02:20');
    expect($penalty)->not->toHaveKey('active');
});

it('includes earlier long penalties and intervening goals relevant to the shift', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => 500]);
    DB::table('nhl_unit_shifts')->update(['start_game_seconds' => 480, 'end_game_seconds' => 540]);
    DB::table('play_by_plays')->insert([
        ['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'type_desc_key' => 'penalty', 'seconds_in_game' => 100, 'duration' => 10],
        ['nhl_game_id' => 2026020001, 'nhl_event_id' => '3', 'type_desc_key' => 'goal', 'seconds_in_game' => 200, 'duration' => null],
    ]);
    $ids = ($this->eventRead)()->assertOk()->json('timeline.*.event_id');
    expect($ids)->toBe([2, 3, 1]);
});

it('preserves provider event order when a penalty and shot share a clock', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['sort_order' => 2]);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '75', 'type_desc_key' => 'penalty',
        'seconds_in_game' => 30, 'sort_order' => 1, 'duration' => 2]);
    expect(($this->eventRead)()->assertOk()->json('timeline.*.event_id'))->toBe([75, 1]);
});

it('does not fetch a matching event id from a different game', function (): void {
    ($this->shot)();
    ($this->game)(2026020002);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020002, 'nhl_event_id' => '75', 'type_desc_key' => 'goal']);
    ($this->eventRead)(['event_id' => 75])->assertNotFound();
});

it('keeps unknown event timing and strength comparisons unavailable', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => null]);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.strength_agrees', null)
        ->assertJsonPath('units.0.event_inside_shift', null)->assertJsonPath('event.clock.remaining', null);
});

it('shows that a corrected unit now agrees without rewriting the saved finding', function (): void {
    ($this->graph)();
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.strength_agrees', true);
    expect(NhlTierTwoFactMonitor::count())->toBe(0);
    Bus::assertNothingDispatched();
});

it('derives regular season overtime clocks using a five minute period', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['period' => 4, 'seconds_in_game' => 3630]);
    ($this->eventRead)()->assertOk()->assertJsonPath('event.clock.elapsed', '00:30')->assertJsonPath('event.clock.remaining', '04:30');
});

it('supplies canonical player identity and matchup above focused findings', function (): void {
    ($this->graph)();
    ($this->read)(['game_id' => 2026020001, 'player_id' => 101])->assertOk()
        ->assertJsonPath('focus.player_name', 'Test Player101')->assertJsonPath('focus.away', 'TOR')
        ->assertJsonPath('focus.date', '2026-12-01');
});

it('keeps missing focused player names explicit', function (): void {
    ($this->shot)();
    ($this->read)(['game_id' => 2026020001, 'player_id' => 999])->assertOk()->assertJsonPath('focus.player_name', null)
        ->assertJsonPath('focus.player_id', 999);
});

it('names unmatched players for a legacy generic exposure blocker on explicit inspection', function (): void {
    ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1])->assertOk()
        ->assertJsonPath('focus.affected_players.0.nhl_player_id', 101)
        ->assertJsonPath('focus.affected_players.0.name', 'Test Player101');
    Bus::assertNothingDispatched();
});

it('does not run legacy exposure lookup for ordinary focused findings', function (): void {
    ($this->shot)();
    $this->mock(NhlTierTwoFactAudit::class)->shouldNotReceive('exposurePlayers');
    ($this->read)(['game_id' => 2026020001])->assertOk()->assertJsonMissingPath('focus.affected_players');
});

it('does not name players whose strength exposure already matches', function (): void {
    ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1])->assertOk()->assertJsonCount(0, 'focus.affected_players');
});

it('keeps penalty shots out of legacy unmatched exposure player lookup', function (): void {
    [$event] = ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    DB::table('play_by_plays')->where('id', $event)->update(['metadata' => json_encode(['is_penalty_shot_attempt' => true])]);
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1])->assertOk()->assertJsonCount(0, 'focus.affected_players');
});

it('rejects exposure name lookups for games outside the shared inventory', function (): void {
    $this->mock(NhlTierTwoFactAudit::class)->shouldNotReceive('exposurePlayers');
    ($this->read)(['game_id' => 2026020002, 'include_exposure_players' => 1])->assertUnprocessable();
});

it('requires a focused game for explicit exposure name lookup', function (): void {
    $this->mock(NhlTierTwoFactAudit::class)->shouldNotReceive('exposurePlayers');
    ($this->read)(['include_exposure_players' => 1])->assertUnprocessable();
});

it('returns the actual NHL event identity and strength behind an exposure finding', function (): void {
    [$event] = ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    DB::table('play_by_plays')->where('id', $event)->update(['nhl_event_id' => '75']);
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1, 'player_id' => 101])->assertOk()
        ->assertJsonPath('focus.affected_players.0.attempts.0.event_id', 75)
        ->assertJsonPath('focus.affected_players.0.attempts.0.play_by_play_id', $event)
        ->assertJsonPath('focus.affected_players.0.attempts.0.strength', 'EV');
});

it('records both event identities in newly prepared source diagnostics', function (): void {
    [$event] = ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    DB::table('play_by_plays')->where('id', $event)->update(['nhl_event_id' => '75', 'situation_code' => '1551']);
    $diagnoses = app(\App\Services\NhlPregameSourceRepairs::class)->auditGames(DB::table('nhl_games')->where('nhl_game_id', 2026020001)->get());
    $finding = collect($diagnoses[2026020001])->firstWhere('code', 'strength_mismatch');
    expect($finding['evidence'][0])->toMatchArray(['player_id' => 101, 'event_id' => $event, 'nhl_event_id' => 75]);
});

it('reconciles a penalized extra attacker attempt into PK shot facts while preserving raw manpower', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['situation_code' => '1550', 'strength' => 'EV']);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '900', 'period' => 1,
        'seconds_in_game' => 18, 'type_desc_key' => 'penalty', 'event_owner_team_id' => 1, 'duration' => 2,
        'penalty_type_code' => 'MIN', 'committed_by_player_id' => 101]);
    app(\App\Services\BuildNhlShotAttemptFacts::class)->buildForGame(2026020001, false);
    $this->assertDatabaseHas('play_by_plays', ['id' => $event, 'strength' => 'PK', 'situation_code' => '1550']);
    $this->assertDatabaseHas('nhl_shot_attempts_facts', ['play_by_play_id' => $event, 'strength' => 'PK', 'situation_code' => '1550']);
    ($this->eventRead)(['player_id' => 101])->assertOk()->assertJsonPath('player.attempt_strength', 'PK')
        ->assertJsonPath('event.penalty_state.teams.1', 'PK')->assertJsonPath('event.penalty_state.quality', 'pass');
});

it('segments skater units at penalty changes even when a goalie pull restores equal skaters', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['situation_code' => '1550', 'strength' => 'EV']);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '900', 'period' => 1,
        'seconds_in_game' => 18, 'type_desc_key' => 'penalty', 'event_owner_team_id' => 1, 'duration' => 2, 'penalty_type_code' => 'MIN']);
    app(\App\Services\MakeNhlGameShiftUnits::class)->make(2026020001);
    expect(DB::table('nhl_unit_shifts as s')->join('nhl_units as u', 'u.id', '=', 's.unit_id')
        ->where('s.nhl_game_id', 2026020001)->where('s.team_id', 1)->where('u.unit_type', 'PK')
        ->where('s.start_game_seconds', 18)->where('s.end_game_seconds', 60)->exists())->toBeTrue();
});

it('keeps unresolved source strength and records uncertainty rather than manufacturing EV', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['strength' => 'PP', 'situation_code' => '1451']);
    \App\Services\NhlPenaltyTimeline::reconcileGame(2026020001);
    $row = DB::table('play_by_plays')->where('id', $event)->first();
    expect($row->strength)->toBe('PP');
    expect(json_decode($row->metadata, true)['penalty_state']['quality'])->toBe('unknown');
});

it('does not rewrite unchanged reconciled strength metadata on a second pass', function (): void {
    $event = ($this->shot)();
    \App\Services\NhlPenaltyTimeline::reconcileGame(2026020001);
    $first = DB::table('play_by_plays')->where('id', $event)->value('updated_at');
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-03T13:00:00Z'));
    \App\Services\NhlPenaltyTimeline::reconcileGame(2026020001);
    expect(DB::table('play_by_plays')->where('id', $event)->value('updated_at'))->toBe($first);
});

it('keeps timeline inspection read only even when it finds an incorrect stored strength', function (): void {
    $event = ($this->shot)();
    $before = DB::table('play_by_plays')->where('id', $event)->first();
    \App\Services\NhlPenaltyTimeline::inspectGame(2026020001);
    $after = DB::table('play_by_plays')->where('id', $event)->first();
    expect($after->metadata)->toBe($before->metadata)->and($after->updated_at)->toBe($before->updated_at);
    Bus::assertNothingDispatched();
});

it('rejects cross game penalty timeline persistence', function (): void {
    ($this->shot)();
    $timeline = \App\Services\NhlPenaltyTimeline::inspectGame(2026020001);
    expect(fn () => $timeline->persist(2026020002))->toThrow(\DomainException::class);
});

it('does not substitute another player when the selected exposure player has no current conflict', function (): void {
    ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1, 'player_id' => 201])->assertOk()
        ->assertJsonCount(0, 'focus.affected_players');
});

it('filters exposure findings by the requested strength instead of showing all player attempts', function (): void {
    ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1, 'exposure_strength' => 'PP'])->assertOk()
        ->assertJsonCount(0, 'focus.affected_players')->assertJsonPath('focus.exposure_scope.strength', 'PP');
});

it('resolves a legacy internal play id without treating it as an NHL event number', function (): void {
    [$event] = ($this->graph)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'toi' => 60]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    DB::table('play_by_plays')->where('id', $event)->update(['nhl_event_id' => '75']);
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1, 'play_by_play_id' => $event])->assertOk()
        ->assertJsonPath('focus.affected_players.0.attempts.0.event_id', 75);
    ($this->read)(['game_id' => 2026020001, 'include_exposure_players' => 1, 'play_by_play_id' => $event, 'event_id' => 76])->assertOk()
        ->assertJsonCount(0, 'focus.affected_players');
});

it('restricts player event evidence to that players units and exposure', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    ($this->eventRead)(['player_id' => 101])->assertOk()->assertJsonCount(1, 'units')
        ->assertJsonPath('units.0.members.0.nhl_player_id', 101)
        ->assertJsonPath('player.name', 'Test Player101')->assertJsonPath('player.attempt_strength', 'EV')
        ->assertJsonPath('player.matching_exposure_seconds', 0)->assertJsonCount(1, 'player.shifts');
});

it('retains the selected players raw evidence when their unit link is missing', function (): void {
    [$event, , $units] = ($this->graph)();
    $shiftIds = DB::table('nhl_unit_shifts')->where('unit_id', $units[101]->id)->pluck('id');
    DB::table('event_unit_shifts')->where('event_id', $event)->whereIn('unit_shift_id', $shiftIds)->delete();
    ($this->eventRead)(['player_id' => 101])->assertOk()->assertJsonCount(0, 'units')
        ->assertJsonPath('player.name', 'Test Player101')->assertJsonCount(1, 'player.shifts');
});

it('rejects a player event pairing with no matching stored attempt', function (): void {
    ($this->graph)();
    ($this->eventRead)(['player_id' => 201])->assertUnprocessable();
});

it('uses the same preceding team state for the goalie inspector at a penalty ending goal', function (): void {
    [$event, , $units] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['type_desc_key' => 'goal', 'strength' => 'PP', 'seconds_in_game' => 60]);
    DB::table('nhl_units')->where('id', $units[101]->id)->update(['unit_type' => 'G']);
    DB::table('nhl_unit_shifts')->where('unit_id', $units[101]->id)->update(['end_game_seconds' => 1200, 'seconds' => 1200]);
    $pp = app(ResolveNhlUnit::class)->resolve('PP', [101], 'BOS');
    DB::table('nhl_unit_shifts')->insert(['nhl_game_id' => 2026020001, 'unit_id' => $pp->id,
        'team_id' => 1, 'team_abbrev' => 'BOS', 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
        'start_game_seconds' => 0, 'end_game_seconds' => 60, 'seconds' => 60]);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.0.unit_strength', 'PP')
        ->assertJsonPath('units.0.comparison_second', 59)->assertJsonPath('units.0.strength_agrees', true);
});

it('does not expand event context to the full period of a linked goalie shift', function (): void {
    [$event, , $units] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => 500]);
    DB::table('nhl_unit_shifts')->where('unit_id', $units[101]->id)->update(['start_game_seconds' => 480, 'end_game_seconds' => 540, 'seconds' => 60]);
    DB::table('nhl_units')->where('id', $units[201]->id)->update(['unit_type' => 'G']);
    DB::table('nhl_unit_shifts')->where('unit_id', $units[201]->id)->update(['start_game_seconds' => 0, 'end_game_seconds' => 1200, 'seconds' => 1200]);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'type_desc_key' => 'hit', 'seconds_in_game' => 50]);
    expect(($this->eventRead)()->assertOk()->json('timeline.*.event_id'))->toBe([1]);
});

it('uses a short event centered context when only goalies are linked', function (): void {
    [$event, , $units] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['seconds_in_game' => 500]);
    DB::table('nhl_units')->whereIn('id', [$units[101]->id, $units[201]->id])->update(['unit_type' => 'G']);
    DB::table('nhl_unit_shifts')->update(['start_game_seconds' => 0, 'end_game_seconds' => 1200, 'seconds' => 1200]);
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'type_desc_key' => 'hit', 'seconds_in_game' => 50]);
    expect(($this->eventRead)()->assertOk()->json('timeline.*.event_id'))->toBe([1]);
});

it('exposes the team manpower intervals used to classify linked goalie exposure', function (): void {
    [, , $units] = ($this->graph)();
    DB::table('nhl_units')->where('id', $units[201]->id)->update(['unit_type' => 'G']);
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [201], 'TOR');
    DB::table('nhl_unit_shifts')->insert(['nhl_game_id' => 2026020001, 'unit_id' => $pk->id,
        'team_id' => 2, 'team_abbrev' => 'TOR', 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
        'start_game_seconds' => 0, 'end_game_seconds' => 60, 'seconds' => 60]);
    ($this->eventRead)()->assertOk()->assertJsonPath('units.1.unit_strength', 'PK')
        ->assertJsonPath('units.1.strength_intervals.0.strength', 'PK')
        ->assertJsonPath('units.1.strength_intervals.0.start.elapsed', '00:00');
});

it('leaves unknown manpower unavailable instead of interpreting an invalid situation code', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['situation_code' => 'bad']);
    ($this->eventRead)()->assertOk()->assertJsonPath('event.manpower', null);
});

it('returns empty unit evidence when the selected event has no links', function (): void {
    ($this->shot)();
    ($this->eventRead)()->assertOk()->assertJsonCount(0, 'units');
});

it('retains untimed penalties without manufacturing their expiry', function (): void {
    ($this->shot)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2',
        'type_desc_key' => 'penalty', 'duration' => 2]);
    $row = collect(($this->eventRead)()->assertOk()->json('timeline'))->firstWhere('event_id', 2);
    expect($row['clock']['remaining'])->toBeNull();
    expect($row['nominal_penalty_end'])->toBeNull();
});

it('blocks guest fact reads', function (): void {
    $this->getJson($this->base.'?'.http_build_query($this->scope))->assertUnauthorized();
});

it('blocks guest monitor writes', function (): void {
    $this->putJson($this->base.'/monitor', [...$this->scope, 'enabled' => true])->assertUnauthorized();
});

it('blocks guest fact repairs', function (): void {
    $this->postJson($this->base.'/repair', $this->scope)->assertUnauthorized();
});

it('blocks non-admin fact reads', function (): void {
    $this->actingAs(User::factory()->create())->getJson($this->base.'?'.http_build_query($this->scope))->assertForbidden();
});

it('blocks non-admin monitor writes', function (): void {
    $this->actingAs(User::factory()->create())->putJson($this->base.'/monitor', [...$this->scope, 'enabled' => true])->assertForbidden();
});

it('blocks non-admin fact repairs', function (): void {
    $this->actingAs(User::factory()->create())->postJson($this->base.'/repair', $this->scope)->assertForbidden();
});

it('persists an admin Play request and exposes the resulting checked facts through HTTP', function (): void {
    ($this->shot)();
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [...$this->scope, 'enabled' => true])->assertOk()
        ->assertJsonPath('tier_two.monitors.shot_facts.status', 'queued');
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['fact_type' => 'shot_facts', 'is_enabled' => true]);
    $row = NhlTierTwoFactMonitor::firstOrFail();
    ($this->work)($row);
    ($this->read)()->assertOk()->assertJsonPath('summary.confirmed_pct', 100)->assertJsonPath('games.0.quality', 'pass');
    Http::assertNothingSent();
});

it('rejects datasets outside the Tier 2 registry', function (): void {
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [...$this->scope, 'fact_type' => 'pregame', 'enabled' => true])->assertUnprocessable();
});

it('rejects a season outside the shared inventory', function (): void {
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [...$this->scope, 'season' => '20252026', 'enabled' => true])->assertConflict();
});

it('requires the enabled boolean', function (): void {
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', $this->scope)->assertUnprocessable();
});

it('disables controls with a migration message before the schema exists', function (): void {
    $this->partialMock(NhlTierTwoFactHealth::class)->shouldReceive('available')->andReturn(false);
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [...$this->scope, 'enabled' => true])->assertConflict();
});

it('does not dispatch or create monitor settings from a read', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('summary.confirmed_pct', null);
    $this->assertDatabaseCount('nhl_tier_two_fact_monitors', 0);
    Bus::assertNothingDispatched();
});

it('admits at most one checker per dataset after repeated Play', function (): void {
    ($this->play)();
    ($this->play)();
    $this->health->dispatchDue();
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 1);
});

it('checks one game per delivery and retains the cursor for continuation', function (): void {
    ($this->shot)();
    ($this->game)(2026020002);
    $row = ($this->play)();
    expect(($this->work)($row))->toBeTrue()->and($row->fresh()->processed)->toBe(1)
        ->and($row->fresh()->cursor)->toBe(2026020001);
});

it('leaves a queued paused monitor without checking any game', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    $this->health->setEnabled('shot_facts', ['20262027'], 2, false);
    expect(($this->work)($row))->toBeFalse()->and($row->fresh()->status)->toBe('paused');
    ($this->read)()->assertJsonPath('summary.assessed', 0);
});

it('keeps verified facts idle across scheduler ticks', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    ($this->work)($row);
    expect($row->fresh()->status)->toBe('monitoring')->and($row->fresh()->next_check_at->isFuture())->toBeTrue();
    $this->travel(2)->days();
    $this->health->dispatchDue();
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 1);
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('continues incomplete scopes and dispatches the canonical repair job', function (): void {
    ($this->shot)(false);
    $row = ($this->play)();
    ($this->work)($row);
    expect($row->fresh()->status)->toBe('monitoring');
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 1);
    Bus::assertDispatched(RepairNhlTierTwoFactsJob::class, fn ($job): bool => $job->gameId === 2026020001 && $job->queue === 'games-processing');
});

it('retains failed check progress and retries only after backoff', function (): void {
    $row = ($this->play)();
    $this->health->failed((int) $row->id, $row->lease_token, 'Fixture failure');
    expect($row->fresh()->last_error)->toBe('Fixture failure')->and($row->fresh()->status)->toBe('error');
    $this->health->dispatchDue();
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 1);
    $this->travel(61)->seconds();
    $this->health->dispatchDue();
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 2);
});

it('fences superseded checking deliveries and failure callbacks', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    $token = $row->lease_token;
    $row->update(['lease_expires_at' => now()->subSecond()]);
    $this->health->dispatchDue();
    expect($this->health->work((int) $row->id, $token))->toBeFalse();
    $this->health->failed((int) $row->id, $token, 'Old failure');
    expect($row->fresh()->last_error)->toBeNull()->and($row->fresh()->processed)->toBe(0);
});

it('does not check upcoming or live games', function (): void {
    ($this->game)(2026020001, 'LIVE');
    $row = ($this->play)();
    ($this->work)($row);
    expect($row->fresh()->processed)->toBe(0);
});

it('preserves the full denominator when only one game has been checked', function (): void {
    ($this->shot)();
    $this->inventory['20262027'][] = 2026020002;
    $row = ($this->play)();
    ($this->work)($row);
    ($this->read)()->assertJsonPath('summary.total', 2)->assertJsonPath('summary.confirmed_pct', 50);
});

it('rejects unconfirmed manual repair requests', function (): void {
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$this->scope, 'game_id' => 2026020001,
        'checked_at' => now()->toIso8601String(), 'confirmed' => false])->assertUnprocessable();
});

it('rejects repair games outside the shared inventory', function (): void {
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$this->scope, 'game_id' => 2026020999,
        'checked_at' => now()->toIso8601String(), 'confirmed' => true])->assertUnprocessable();
});

it('rejects a stale finding instead of repairing a different revision of the evidence', function (): void {
    ($this->shot)(false);
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    $this->health->publish('20262027', 2, 'shot_facts', $finding);
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$this->scope, 'game_id' => 2026020001,
        'checked_at' => now()->subDay()->toIso8601String(), 'confirmed' => true])->assertConflict();
});

it('admits an explicitly confirmed admin repair and exposes it on a later read', function (): void {
    ($this->shot)(false);
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    $this->health->publish('20262027', 2, 'shot_facts', $finding);
    $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$this->scope, 'game_id' => 2026020001,
        'checked_at' => $finding['checked_at'], 'confirmed' => true])->assertAccepted();
    ($this->read)()->assertJsonPath('games.0.repair.status', 'queued');
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('cancels an automatic repair when its monitor has been paused before execution', function (): void {
    ($this->shot)(false);
    $row = ($this->play)();
    ($this->work)($row);
    $state = $this->health->cache()->get('nhl-tier-two-repair:2026020001:shots');
    $this->health->setEnabled('shot_facts', ['20262027'], 2, false);
    $this->health->performRepair('20262027', 2, 2026020001, 'shot_facts', $state['id']);
    ($this->read)()->assertJsonPath('games.0.repair.status', 'cancelled');
    Http::assertNothingSent();
});

it('coalesces a failed repair during its cooldown', function (): void {
    ($this->shot)(false);
    $row = ($this->play)();
    ($this->work)($row);
    $state = $this->health->cache()->get('nhl-tier-two-repair:2026020001:shots');
    $this->health->repairFailed(2026020001, 'shot_facts', $state['id'], 'Fixture repair failure');
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    $this->health->admitRepair('20262027', 2, 'shot_facts', 2026020001, $finding['checked_at'], (int) $row->id);
    Bus::assertDispatchedTimes(RepairNhlTierTwoFactsJob::class, 1);
});

it('executes an admitted shot repair once and publishes its verified result through HTTP', function (): void {
    $event = ($this->shot)(false);
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    $this->health->publish('20262027', 2, 'shot_facts', $finding);
    $response = $this->actingAs($this->admin)->postJson($this->base.'/repair', [...$this->scope,
        'game_id' => 2026020001, 'checked_at' => $finding['checked_at'], 'confirmed' => true])->assertAccepted();
    $this->mock(\App\Services\BuildNhlShotAttemptFacts::class)->shouldReceive('buildForGame')->once()
        ->with(2026020001)->andReturnUsing(function () use ($event): int {
            DB::table('nhl_shot_attempts_facts')->insert(['play_by_play_id' => $event, 'nhl_game_id' => 2026020001,
                'nhl_event_id' => '1', 'attempt_result' => 'saved', 'fact_version' => 'shot_attempt_facts_v2',
                'team_id' => 1, 'shooter_player_id' => 101, 'goalie_player_id' => 201, 'strength' => 'EV',
                'seconds_in_game' => 30, 'shot_distance' => 10, 'shot_angle' => 20,
                'is_shot_attempt' => true, 'is_shot_on_goal' => true, 'is_unblocked_attempt' => true, 'is_goal' => false]);

            return 1;
        });
    $id = $response->json('repair.id');
    $this->health->performRepair('20262027', 2, 2026020001, 'shot_facts', $id);
    $this->health->performRepair('20262027', 2, 2026020001, 'shot_facts', $id);
    $this->assertDatabaseHas('nhl_shot_attempts_facts', ['play_by_play_id' => $event, 'shooter_player_id' => 101]);
    ($this->read)()->assertJsonPath('summary.confirmed_pct', 100)->assertJsonPath('games.0.repair.status', 'completed');
    Http::assertNothingSent();
});

it('does not admit a repair while an existing import owns the game', function (): void {
    ($this->shot)(false);
    DB::table('nhl_import_progress')->insert(['game_id' => '2026020001', 'season_id' => '20262027',
        'game_date' => '2026-12-01', 'import_type' => 'pbp', 'status' => 'running']);
    $row = ($this->play)();
    ($this->work)($row);
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('does not publish a game after its worker claim was superseded during the audit', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    $audit = new NhlTierTwoFactAudit();
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->once()->andReturnUsing(function () use ($row, $audit): array {
        $result = $audit->assess(2026020001, 'shot_facts');
        $row->update(['lease_token' => '22222222-2222-4222-8222-999999999999']);

        return $result;
    });
    expect(($this->work)($row))->toBeFalse();
    ($this->read)()->assertJsonPath('summary.assessed', 0);
});

it('publishes source blockers without queuing derived repairs', function (): void {
    ($this->shot)(false);
    $this->blocked = true;
    $row = ($this->play)();
    ($this->work)($row);
    ($this->read)()->assertJsonPath('games.0.blocked', true)->assertJsonPath('games.0.repairable', false);
    Bus::assertNotDispatched(RepairNhlTierTwoFactsJob::class);
});

it('does not expose execution tokens or internal repair monitor IDs', function (): void {
    ($this->shot)(false);
    $row = ($this->play)();
    ($this->work)($row);
    $summary = $this->health->inventorySummary($this->inventory);
    expect($summary['monitors']['shot_facts'])->not->toHaveKey('lease_token');
    expect(($this->read)()->json('games.0.repair'))->not->toHaveKey('monitor_id');
});

it('coalesces source change notifications for enabled datasets only', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    $this->health->gameChanged(2026020001);
    $this->health->gameChanged(2026020001);
    expect($row->fresh()->pending_games)->toHaveCount(1);
    $this->health->setEnabled('shot_facts', ['20262027'], 2, false);
    $prior = $row->fresh()->pending_games;
    $this->health->gameChanged(2026020001);
    expect($row->fresh()->pending_games)->toBe($prior);
});

it('passes matching shot identity classification and geometry', function (): void {
    ($this->shot)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts')['quality'])->toBe('pass');
});

it('marks a missing expected shot fact as incomplete', function (): void {
    ($this->shot)(false);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    expect($result['coverage'])->toBe('missing')->and($result['quality'])->toBe('fail')->and($result['repairable'])->toBeTrue();
});

it('detects withdrawn events retained in shot facts', function (): void {
    $event = ($this->shot)();
    DB::table('play_by_plays')->where('id', $event)->update(['withdrawn_at' => now()]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts')['quality'])->toBe('fail');
});

it('detects a shot assigned to the wrong strength', function (): void {
    ($this->shot)();
    DB::table('nhl_shot_attempts_facts')->update(['strength' => 'PP']);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts')['issues']))->toContain('strength');
});

it('detects incorrect shot geometry', function (): void {
    ($this->shot)();
    DB::table('nhl_shot_attempts_facts')->update(['shot_distance' => 50]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts')['issues']))->toContain('shot_distance');
});

it('detects an obsolete shot fact version', function (): void {
    ($this->shot)();
    DB::table('nhl_shot_attempts_facts')->update(['fact_version' => 'shot_attempt_facts_v1']);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts')['issues']))->toContain('obsolete');
});

it('does not confirm otherwise matching facts while required sources are unverified', function (): void {
    ($this->shot)();
    $this->blocked = true;
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    expect($result['coverage'])->toBe('complete')->and($result['quality'])->toBe('unchecked');
});

it('passes event links and exposure backed by raw shift intervals', function (): void {
    ($this->graph)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
});

it('audits ordinary unit links and penalty counts for the foul awarding a penalty shot', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['type_desc_key' => 'penalty',
        'desc_key' => 'ps-slash-on-breakaway', 'penalty_type_code' => 'PS', 'duration' => 0,
        'shooting_player_id' => null, 'committed_by_player_id' => 101, 'drawn_by_player_id' => 201,
        'metadata' => json_encode(['is_penalty_shot_attempt' => false])]);
    foreach (['nhl_player_game_strength_summaries', 'nhl_unit_game_strength_summaries', 'nhl_unit_game_summaries'] as $table) {
        DB::table($table)->where('nhl_game_id', 2026020001)->update(['sf' => 0, 'sa' => 0, 'satf' => 0, 'sata' => 0, 'ff' => 0, 'fa' => 0]);
        DB::table($table)->where('nhl_game_id', 2026020001)->where('team_id', 1)->update(['penalties_f' => 1]);
        DB::table($table)->where('nhl_game_id', 2026020001)->where('team_id', 2)->update(['penalties_a' => 1]);
    }
    foreach (['on_ice', 'units'] as $type) {
        expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, $type)['quality'])->toBe('pass');
    }
});

it('still rejects ordinary unit links on the actual penalty-shot attempt', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['metadata' => json_encode(['is_penalty_shot_attempt' => true])]);
    foreach (['on_ice', 'units'] as $type) {
        expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, $type)['issues']))
            ->toContain('Penalty-shot event 1 has normal on-ice unit links.');
    }
});

it('flags cross-period unit links even when their elapsed-time intervals contain the event', function (): void {
    ($this->graph)();
    DB::table('nhl_unit_shifts')->where('nhl_game_id', 2026020001)->update(['period' => 2]);
    foreach (['on_ice', 'units'] as $type) {
        $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, $type);
        expect($finding['quality'])->toBe('fail');
        expect(implode(' ', $finding['issues']))->toContain('Event 1 in period 1 is linked to unit shift')
            ->toContain('from period 2.');
    }
});

it('keeps event links with an unknown period unconfirmed', function (): void {
    [$event] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['period' => null]);
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($finding['quality'])->not->toBe('pass');
    expect(implode(' ', $finding['unchecked']))->toContain('lacks a known period.');
});

it('publishes the explicit cross-period finding through checker progress and the saved HTTP inspector', function (): void {
    ($this->graph)();
    DB::table('nhl_unit_shifts')->where('nhl_game_id', 2026020001)->update(['period' => 2]);
    $monitor = ($this->play)('units');
    ($this->work)($monitor);
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['id' => $monitor->id, 'processed' => 1]);
    ($this->read)(['fact_type' => 'units', 'game_id' => 2026020001])->assertOk()
        ->assertJson(fn (\Illuminate\Testing\Fluent\AssertableJson $json) => $json
            ->where('games.0.quality', 'fail')
            ->where('games.0.issues', fn ($issues): bool => str_contains(collect($issues)->implode(' '), 'from period 2.'))->etc());
});

beforeEach(function (): void {
    $this->boundaryParticipant = function (string $type = 'shot-on-goal', bool $ending = false): array {
        [$event, $players, $units] = ($this->graph)();
        DB::table('play_by_plays')->where('id', $event)->update(['type_desc_key' => $type]);
        $from = $ending ? 0 : 30;
        $to = $ending ? 30 : 60;
        DB::table('nhl_shifts')->where('nhl_game_id', 2026020001)->where('nhl_player_id', 101)
            ->update(['shift_start_seconds' => $from, 'shift_end_seconds' => $to,
                'start_time' => $ending ? '00:00' : '00:30', 'end_time' => $ending ? '00:30' : '01:00',
                'shift_duration_seconds' => 30]);
        DB::table('nhl_unit_shifts')->where('nhl_game_id', 2026020001)->where('unit_id', $units[101]->id)
            ->update(['start_game_seconds' => $from, 'end_game_seconds' => $to, 'seconds' => 30,
                'start_time' => $ending ? '00:00' : '00:30', 'end_time' => $ending ? '00:30' : '01:00']);
        DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', 2026020001)->where('nhl_player_id', 101)
            ->update(['toi' => 30]);
        foreach (['nhl_unit_game_strength_summaries', 'nhl_unit_game_summaries'] as $table) {
            DB::table($table)->where('nhl_game_id', 2026020001)->where('unit_id', $units[101]->id)->update(['toi' => 30]);
        }

        return compact('event', 'players', 'units');
    };
});

it('confirms a linked shot participant whose raw shift starts at the event clock', function (): void {
    ($this->boundaryParticipant)();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('pass')->and($result['unchecked'])->toBe([]);
});

it('confirms stored on-ice summaries for a start-boundary shot participant', function (): void {
    ($this->boundaryParticipant)();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice');
    expect($result['quality'])->toBe('pass')->and($result['coverage'])->toBe('complete');
});

it('confirms a linked hit participant whose shift starts at that second', function (): void {
    ($this->boundaryParticipant)('hit');
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
});

it('keeps ordinary event participants linked only to ending shifts unconfirmed', function (): void {
    ($this->boundaryParticipant)(ending: true);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('unchecked')
        ->and(implode(' ', $result['unchecked']))->toContain('ambiguous shift-boundary participant 101');
});

it('preserves ending-shift participation for a goal at that exact endpoint', function (): void {
    ($this->boundaryParticipant)('goal', ending: true);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
});

it('does not certify a goal participant whose only shift begins at the goal clock', function (): void {
    ($this->boundaryParticipant)('goal');
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('unchecked')
        ->and(implode(' ', $result['unchecked']))->toContain('ambiguous shift-boundary participant 101');
});

it('preserves start-inclusive faceoff participation', function (): void {
    ($this->boundaryParticipant)('faceoff');
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
});

it('keeps faceoff participants linked only to an ending shift unconfirmed', function (): void {
    ($this->boundaryParticipant)('faceoff', ending: true);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('unchecked')
        ->and(implode(' ', $result['unchecked']))->toContain('ambiguous shift-boundary participant 101');
});

it('still detects a missing link for a player starting at an ordinary event clock', function (): void {
    $fixture = ($this->boundaryParticipant)();
    $shift = DB::table('nhl_unit_shifts')->where('nhl_game_id', 2026020001)
        ->where('unit_id', $fixture['units'][101]->id)->value('id');
    DB::table('event_unit_shifts')->where('event_id', $fixture['event'])->where('unit_shift_id', $shift)->delete();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('fail')->and($result['coverage'])->toBe('partial')
        ->and(implode(' ', $result['issues']))->toContain('Player 101 is missing an on-ice link for event 1.');
});

it('publishes confirmed starting participants through the checker action and saved HTTP findings', function (): void {
    ($this->boundaryParticipant)();
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [
        'season' => '20262027', 'fact_type' => 'units', 'enabled' => true,
    ])->assertOk();
    $monitor = NhlTierTwoFactMonitor::where('fact_type', 'units')->whereNotNull('lease_token')->firstOrFail();
    ($this->work)($monitor);
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['id' => $monitor->id, 'processed' => 1]);
    ($this->read)(['fact_type' => 'units', 'game_id' => 2026020001])->assertOk()
        ->assertJsonPath('games.0.quality', 'pass')->assertJsonPath('games.0.coverage', 'complete')
        ->assertJsonCount(0, 'games.0.unchecked');
});

beforeEach(function (): void {
    $this->htmlBoundaryEvidence = function (bool $ending = true): array {
        $fixture = ($this->boundaryParticipant)('blocked-shot');
        $event = $fixture['event'];
        DB::table('play_by_plays')->where('id', $event)->update([
            'time_in_period' => '00:30', 'event_owner_team_id' => 2, 'shooting_player_id' => 201, 'situation_code' => '1331',
            'metadata' => json_encode(['provider_note' => 'retain', 'event' => ['eventId' => 1, 'clock' => '00:30']]),
        ]);
        Player::withoutEvents(fn () => Player::create(['nhl_id' => 102, 'first_name' => 'Outgoing', 'last_name' => 'Player',
            'pos_type' => 'D', 'position' => 'D']));
        $unit = app(ResolveNhlUnit::class)->resolve('D', [102], 'BOS');
        DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 102, 'shift_number' => 1,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '00:30', 'shift_start_seconds' => 0,
            'shift_end_seconds' => 30, 'shift_duration_seconds' => 30, 'team_abbrev' => 'BOS',
            'team_name' => 'Team', 'first_name' => 'Outgoing', 'last_name' => 'Player', 'updated_at' => now()]);
        $outgoingShift = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001, 'unit_id' => $unit->id,
            'team_id' => 1, 'team_abbrev' => 'BOS', 'period' => 1, 'start_time' => '00:00', 'end_time' => '00:30',
            'start_game_seconds' => 0, 'end_game_seconds' => 30, 'seconds' => 30]);
        $incomingShift = DB::table('nhl_unit_shifts')->where('unit_id', $fixture['units'][101]->id)->value('id');
        if ($ending) {
            DB::table('event_unit_shifts')->where('event_id', $event)->where('unit_shift_id', $incomingShift)->delete();
            DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $outgoingShift]);
        }
        foreach ([101 => [1, 1], 102 => [1, 2], 201 => [2, 3]] as $id => [$team, $jersey]) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id,
                'nhl_team_id' => $team, 'sweater_number' => $jersey]);
        }
        $this->htmlEvidenceRows = [['period' => 1, 'time_in_period' => '00:30', 'type' => 'blocked-shot',
            'on_ice_players' => [['team_abbrev' => 'BOS', 'position_code' => 'D', 'sweater_number' => $ending ? 2 : 1],
                ['team_abbrev' => 'TOR', 'position_code' => 'C', 'sweater_number' => 3]]]];
        foreach ([103 => [1, 'BOS', 'F'], 104 => [1, 'BOS', 'F'], 105 => [1, 'BOS', 'G'],
            202 => [2, 'TOR', 'F'], 203 => [2, 'TOR', 'D'], 204 => [2, 'TOR', 'G']] as $id => [$team, $abbrev, $type]) {
            Player::withoutEvents(fn () => Player::create(['nhl_id' => $id, 'first_name' => 'Other', 'last_name' => 'Player'.$id,
                'pos_type' => $type, 'position' => $type === 'F' ? 'C' : $type, 'is_goalie' => $type === 'G']));
            $memberUnit = app(ResolveNhlUnit::class)->resolve($type, [$id], $abbrev);
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id,
                'nhl_team_id' => $team, 'sweater_number' => $id % 100 + 10]);
            DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => $id, 'shift_number' => 1,
                'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00', 'shift_start_seconds' => 0,
                'shift_end_seconds' => 60, 'shift_duration_seconds' => 60, 'team_abbrev' => $abbrev,
                'team_name' => 'Team', 'first_name' => 'Other', 'last_name' => 'Player', 'updated_at' => now()]);
            $memberShift = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001, 'unit_id' => $memberUnit->id,
                'team_id' => $team, 'team_abbrev' => $abbrev, 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
                'start_game_seconds' => 0, 'end_game_seconds' => 60, 'seconds' => 60]);
            DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $memberShift]);
            $this->htmlEvidenceRows[0]['on_ice_players'][] = ['team_abbrev' => $abbrev,
                'position_code' => $type === 'F' ? 'C' : $type, 'sweater_number' => $id % 100 + 10];
        }
        $this->htmlEvidenceBody = 'fixed provider report';
        $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->with(2026020001)
            ->andReturn(['playByPlay' => 'https://example.test/confirmed-roster']);
        $this->mock(\App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturnUsing(fn () => $this->htmlEvidenceRows);
        Http::fake(['https://example.test/confirmed-roster' => fn () => Http::response($this->htmlEvidenceBody, 200)]);

        return $fixture + compact('outgoingShift', 'incomingShift');
    };
    $this->verifyHtmlRoster = fn () => app(\App\Services\VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);
    $this->savedHtmlMetadata = static function (int $event): array {
        return json_decode(DB::table('play_by_plays')->where('id', $event)->value('metadata'), true) ?: [];
    };
    $this->changeHtmlEvidence = function (int $event, callable $change): void {
        $metadata = ($this->savedHtmlMetadata)($event);
        $metadata['html_on_ice'] = $change($metadata['html_on_ice']);
        DB::table('play_by_plays')->where('id', $event)->update(['metadata' => json_encode($metadata)]);
    };
});

it('stores independently resolved canonical NHL roster evidence during HTML verification', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $metadata = ($this->savedHtmlMetadata)($fixture['event']);
    expect($metadata['html_on_ice']['version'])->toBe('html_on_ice_v1')
        ->and($metadata['html_on_ice']['players'])->toBe([
            ['nhl_player_id' => 102, 'team_id' => 1], ['nhl_player_id' => 103, 'team_id' => 1],
            ['nhl_player_id' => 104, 'team_id' => 1], ['nhl_player_id' => 105, 'team_id' => 1],
            ['nhl_player_id' => 201, 'team_id' => 2], ['nhl_player_id' => 202, 'team_id' => 2],
            ['nhl_player_id' => 203, 'team_id' => 2], ['nhl_player_id' => 204, 'team_id' => 2],
        ])->and($metadata['html_on_ice']['report_sha256'])->toBe(hash('sha256', $this->htmlEvidenceBody));
});

it('resolves the outgoing-unit boundary without requiring the incoming player on that event', function (): void {
    ($this->htmlBoundaryEvidence)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
    ($this->verifyHtmlRoster)();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('pass')->and($result['unchecked'])->toBe([]);
});

it('also confirms the incoming-unit boundary when the NHL event roster selects it', function (): void {
    ($this->htmlBoundaryEvidence)(ending: false);
    ($this->verifyHtmlRoster)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
});

it('confirms recalculated on-ice summaries using independent NHL boundary evidence', function (): void {
    ($this->htmlBoundaryEvidence)();
    app()->make(\App\Services\SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();
    ($this->verifyHtmlRoster)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['quality'])->toBe('pass');
});

it('rejects roster evidence after the event clock changes', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('play_by_plays')->where('id', $fixture['event'])->update(['time_in_period' => '00:31']);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects roster evidence after the raw provider event changes', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $metadata = ($this->savedHtmlMetadata)($fixture['event']);
    $metadata['event']['correction'] = true;
    DB::table('play_by_plays')->where('id', $fixture['event'])->update(['metadata' => json_encode($metadata)]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects roster evidence when a different provider report is current', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2026020001)->where('source', 'html-pbp')
        ->update(['details' => json_encode(['report_sha256' => hash('sha256', 'changed report')])]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects roster evidence while its HTML source is unavailable', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2026020001)->where('source', 'html-pbp')->update(['status' => 'unavailable']);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('invalidates saved roster evidence when the jersey identity mapping changes', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('nhl_boxscores')->where('nhl_game_id', 2026020001)->where('nhl_player_id', 102)->update(['sweater_number' => 9]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects roster evidence copied from another game', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    ($this->changeHtmlEvidence)($fixture['event'], fn ($evidence) => [...$evidence, 'game_id' => 2026020002]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects roster evidence copied from another event record', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    ($this->changeHtmlEvidence)($fixture['event'], fn ($evidence) => [...$evidence, 'event_id' => $fixture['event'] + 1]);
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('rejects duplicate players in saved roster evidence', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    ($this->changeHtmlEvidence)($fixture['event'], function ($evidence): array {
        $evidence['players'][] = $evidence['players'][0];

        return $evidence;
    });
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('clears previous roster evidence when the latest HTML participants cannot all resolve', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $this->htmlEvidenceRows[0]['on_ice_players'][] = ['team_abbrev' => 'BOS', 'position_code' => 'D', 'sweater_number' => 99];
    ($this->verifyHtmlRoster)();
    expect(($this->savedHtmlMetadata)($fixture['event']))->not->toHaveKey('html_on_ice');
});

it('does not confirm ambiguous duplicate HTML event matches', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $this->htmlEvidenceRows[] = $this->htmlEvidenceRows[0];
    ($this->verifyHtmlRoster)();
    expect(($this->savedHtmlMetadata)($fixture['event']))->not->toHaveKey('html_on_ice');
});

it('does not confirm ambiguous same-clock API event matches', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => '2', 'period' => 1,
        'period_type' => 'REG', 'time_in_period' => '00:30', 'seconds_in_game' => 30, 'type_desc_key' => 'blocked-shot']);
    ($this->verifyHtmlRoster)();
    expect(($this->savedHtmlMetadata)($fixture['event']))->not->toHaveKey('html_on_ice');
});

it('does not confirm an incomplete roster that disagrees with recorded on-ice counts', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    array_pop($this->htmlEvidenceRows[0]['on_ice_players']);
    ($this->verifyHtmlRoster)();
    expect(($this->savedHtmlMetadata)($fixture['event']))->not->toHaveKey('html_on_ice');
});

it('does not apply saved boundary roster evidence to the wrong player team', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    ($this->changeHtmlEvidence)($fixture['event'], function ($evidence): array {
        $evidence['players'][0]['team_id'] = 2;

        return $evidence;
    });
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('fail');
});

it('uses only stored evidence while auditing source-confirmed boundary participants', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $requests = Http::recorded()->count();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['quality'])->toBe('pass');
    Http::assertSentCount($requests);
});

it('retains a failure when the NHL-selected boundary participant has no saved link', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('event_unit_shifts')->where('event_id', $fixture['event'])->where('unit_shift_id', $fixture['outgoingShift'])->delete();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('fail')
        ->and(implode(' ', $result['issues']))->toContain('Player 102 is missing an on-ice link');
});

it('fails a boundary link that contradicts the saved NHL roster instead of certifying it', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('event_unit_shifts')->insert(['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['incomingShift']]);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('fail')
        ->and(implode(' ', $result['issues']))->toContain('Player 101 disagrees with the NHL event roster');
});

it('does not let event roster evidence hide an interior raw-shift disagreement', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    DB::table('nhl_shifts')->where('nhl_game_id', 2026020001)->where('nhl_player_id', 101)->update(['shift_start_seconds' => 20]);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['quality'])->toBe('fail')
        ->and(implode(' ', $result['issues']))->toContain('Player 101 raw shift participation disagrees');
});

it('preserves provider metadata and timestamps while saving event roster evidence', function (): void {
    $fixture = ($this->htmlBoundaryEvidence)();
    $before = DB::table('play_by_plays')->where('id', $fixture['event'])->first();
    ($this->verifyHtmlRoster)();
    $after = DB::table('play_by_plays')->where('id', $fixture['event'])->first();
    $metadata = ($this->savedHtmlMetadata)($fixture['event']);
    expect($metadata['provider_note'])->toBe('retain')->and($metadata['event'])->toBe(['eventId' => 1, 'clock' => '00:30'])
        ->and($after->updated_at)->toBe($before->updated_at)->and($after->seconds_in_game)->toBe($before->seconds_in_game);
});

it('publishes a source-confirmed boundary result through the checker action and saved HTTP inspector', function (): void {
    ($this->htmlBoundaryEvidence)();
    ($this->verifyHtmlRoster)();
    $this->actingAs($this->admin)->putJson($this->base.'/monitor', [
        'season' => '20262027', 'fact_type' => 'units', 'enabled' => true,
    ])->assertOk();
    $monitor = NhlTierTwoFactMonitor::where('fact_type', 'units')->whereNotNull('lease_token')->firstOrFail();
    ($this->work)($monitor);
    $this->assertDatabaseHas('nhl_tier_two_fact_monitors', ['id' => $monitor->id, 'processed' => 1]);
    ($this->read)(['fact_type' => 'units', 'game_id' => 2026020001])->assertOk()
        ->assertJsonPath('games.0.quality', 'pass')->assertJsonCount(0, 'games.0.issues')->assertJsonCount(0, 'games.0.unchecked');
});

it('detects a raw participant missing from event links', function (): void {
    ($this->graph)();
    DB::table('event_unit_shifts')->delete();
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($result['coverage'])->toBe('partial')->and(implode(' ', $result['issues']))->toContain('missing an on-ice link');
});

it('detects incorrect unit duration arithmetic', function (): void {
    ($this->graph)();
    DB::table('nhl_unit_shifts')->update(['seconds' => 70]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['issues']))->toContain('interval arithmetic');
});

it('detects a unit player outside raw shift coverage', function (): void {
    ($this->graph)();
    DB::table('nhl_shifts')->where('nhl_player_id', 101)->update(['shift_end_seconds' => 20]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['issues']))->toContain('raw shift coverage');
});

it('passes correct stored player and unit on-ice summaries', function (): void {
    ($this->graph)();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['quality'])->toBe('pass');
});

it('detects a missing strength summary for a participating player', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->delete();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['coverage'])->toBe('partial');
});

it('detects incorrect on-ice shot attempts', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['satf' => 3]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['issues']))->toContain('satf');
});

it('validates stored IPP rather than treating it only as an informational label', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['ipp' => 1.33]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['issues']))->toContain('incorrect stored IPP');
});

it('accepts stored IPP from the same distinct goal and on-ice participation population', function (): void {
    [$event, $players, $units] = ($this->graph)();
    DB::table('play_by_plays')->where('id', $event)->update(['type_desc_key' => 'goal', 'scoring_player_id' => 101, 'shot_type' => 'wrist']);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)
        ->update(['gf' => 1, 'individual_g' => 1, 'individual_pts' => 1, 'ipp' => 1]);
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 201)->update(['ga' => 1]);
    foreach (['nhl_unit_game_strength_summaries', 'nhl_unit_game_summaries'] as $table) {
        DB::table($table)->where('unit_id', $units[101]->id)->update(['gf' => 1]);
        DB::table($table)->where('unit_id', $units[201]->id)->update(['ga' => 1]);
    }
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['quality'])->toBe('pass');
});

it('detects corrupted unit strength counts even when player summaries match', function (): void {
    ($this->graph)();
    DB::table('nhl_unit_game_strength_summaries')->update(['gf' => 9]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['issues']))->toContain('gf differs');
});

it('detects missing all-strength unit summaries', function (): void {
    ($this->graph)();
    DB::table('nhl_unit_game_summaries')->delete();
    expect(app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice')['coverage'])->toBe('partial');
});

it('detects missing game summaries for official participants', function (): void {
    ($this->graph)();
    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'position' => 'C', 'toi_seconds' => 60, 'sog' => 1]);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'game_summaries');
    expect($result['coverage'])->toBe('missing')->and(implode(' ', $result['issues']))->toContain('no game summary');
});

it('compares individual game scoring with PBP instead of on-ice goals', function (): void {
    ($this->graph)();
    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'position' => 'C', 'toi_seconds' => 60, 'sog' => 1]);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'toi' => 60, 'g' => 2, 'pts' => 2, 'sog' => 1, 'sat' => 1]);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'game_summaries')['issues']))->toContain('g differs');
});

it('does not require a game summary for a zero-exposure backup goalie', function (): void {
    ($this->graph)();
    DB::table('nhl_boxscores')->insert([
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 101, 'nhl_team_id' => 1, 'position' => 'C', 'toi_seconds' => 60, 'sog' => 1],
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 201, 'nhl_team_id' => 2, 'position' => 'G', 'toi_seconds' => 0, 'sog' => 0],
    ]);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 101,
        'nhl_team_id' => 1, 'toi' => 60, 'sog' => 1, 'sat' => 1, 'evsog' => 1, 'evsat' => 1]);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'game_summaries');
    expect($result['coverage'])->toBe('complete')->and($result['quality'])->toBe('pass');
});

it('detects mismatched strength between shot events and unit exposure', function (): void {
    ($this->graph)();
    DB::table('nhl_units')->where('team_abbrev', 'BOS')->update(['unit_type' => 'PP']);
    DB::table('nhl_units')->where('team_abbrev', 'TOR')->update(['unit_type' => 'PK']);
    expect(implode(' ', app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units')['issues']))->toContain('unit exposure');
});

it('requires goalie exposure to split at team power-play boundaries', function (): void {
    ($this->graph)();
    Player::withoutEvents(fn () => Player::create(['nhl_id' => 301, 'first_name' => 'Test', 'last_name' => 'Goalie',
        'pos_type' => 'G', 'position' => 'G', 'is_goalie' => true]));
    $goalie = app(ResolveNhlUnit::class)->resolve('G', [301], 'BOS');
    $powerPlay = app(ResolveNhlUnit::class)->resolve('PP', [101], 'BOS');
    DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 301, 'shift_number' => 1,
        'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00', 'shift_start_seconds' => 0,
        'shift_end_seconds' => 60, 'shift_duration_seconds' => 60, 'team_abbrev' => 'BOS',
        'team_name' => 'Team', 'first_name' => 'Test', 'last_name' => 'Goalie']);
    foreach ([[$goalie->id, 0, 60], [$powerPlay->id, 20, 40]] as [$unitId, $from, $to]) {
        DB::table('nhl_unit_shifts')->insert(['nhl_game_id' => 2026020001, 'unit_id' => $unitId,
            'team_id' => 1, 'team_abbrev' => 'BOS', 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
            'start_game_seconds' => $from, 'end_game_seconds' => $to, 'seconds' => $to - $from]);
    }
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice');
    expect(implode(' ', $result['issues']))->toContain('301:PP has no on-ice summary');
});

it('allows a verified game with zero eligible attempts without requiring a fact row', function (): void {
    $event = ($this->shot)(false);
    DB::table('play_by_plays')->where('id', $event)->update(['type_desc_key' => 'game-end']);
    $result = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    expect($result['coverage'])->toBe('complete')->and($result['quality'])->toBe('pass')->and($result['records'])->toBe(0);
});

it('keeps later dataset publications independent and rejects older replacements', function (): void {
    ($this->shot)();
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'shot_facts');
    $this->health->publish('20262027', 2, 'shot_facts', $finding);
    $old = [...$finding, 'checked_at' => now()->subDay()->toIso8601String(), 'quality' => 'fail'];
    $this->health->publish('20262027', 2, 'shot_facts', $old);
    $summary = $this->health->inventorySummary($this->inventory);
    expect($summary['facts']['shot_facts']['confirmed_pct'])->toBe(100.0)
        ->and($summary['facts']['on_ice']['confirmed_pct'])->toBeNull();
});

describe('penalty stoppages at changing strength', function (): void {
    beforeEach(function (): void {
        $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->andReturn([]);
        $this->stoppageLinks = function (bool $afterGoal = false, string $type = 'penalty'): array {
            ($this->game)();
            $second = $afterGoal ? 3587 : 1375;
            $period = $afterGoal ? 3 : 2;
            $plays = [
                ['nhl_event_id' => '1', 'type_desc_key' => 'period-start', 'seconds_in_game' => 0, 'period' => 1, 'sort_order' => 1],
                ['nhl_event_id' => '266', 'type_desc_key' => 'penalty', 'seconds_in_game' => $afterGoal ? 3521 : 1255,
                    'period' => $period, 'sort_order' => 2, 'event_owner_team_id' => $afterGoal ? 1 : 2,
                    'duration' => 2, 'penalty_type_code' => 'MIN', 'committed_by_player_id' => 900],
            ];
            if ($afterGoal) {
                $plays[] = ['nhl_event_id' => '751', 'type_desc_key' => 'goal', 'seconds_in_game' => $second,
                    'period' => $period, 'sort_order' => 3, 'event_owner_team_id' => 2, 'shot_type' => 'wrist'];
            }
            foreach ($plays as $play) {
                DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'period_type' => 'REG', ...$play]);
            }
            $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001,
                'nhl_event_id' => $afterGoal ? '920' : '269', 'type_desc_key' => $type,
                'seconds_in_game' => $second, 'period' => $period, 'period_type' => 'REG', 'sort_order' => 4,
                'event_owner_team_id' => $afterGoal ? 1 : 2, 'duration' => 2, 'penalty_type_code' => 'MIN',
                'committed_by_player_id' => 900]);
            $shifts = [];
            foreach ([101 => [1, 'BOS', $afterGoal ? 'PK' : 'PP', $second - 30, $second],
                201 => [2, 'TOR', $afterGoal ? 'PP' : 'PK', $second - 30, $second],
                102 => [1, 'BOS', $afterGoal ? 'PK' : 'PP', $second, $second + 13]] as $nhlId => [$team, $abbrev, $strength, $start, $end]) {
                Player::withoutEvents(fn () => Player::create(['nhl_id' => $nhlId, 'first_name' => 'Boundary',
                    'last_name' => 'Player'.$nhlId, 'position' => 'C', 'pos_type' => 'F']));
                $unit = app(ResolveNhlUnit::class)->resolve($strength, [$nhlId], $abbrev);
                $shifts[$nhlId] = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001,
                    'unit_id' => $unit->id, 'team_id' => $team, 'team_abbrev' => $abbrev, 'period' => $period,
                    'start_game_seconds' => $start, 'end_game_seconds' => $end, 'seconds' => $end - $start]);
            }
            $connect = fn () => (new \App\Services\ConnectEventsToUnitShifts(2026020001,
                app(\App\Services\NhlHtmlPbpReportLocator::class), app(\App\Services\NhlHtmlPbpReportParser::class),
                app(ResolveNhlUnit::class)))->connect();

            return compact('event', 'shifts', 'connect');
        };
    });

    it('retains both ending teams at the CHI CBJ penalty expiry timestamp', function (): void {
        $fixture = ($this->stoppageLinks)();
        $fixture['connect']();
        foreach ([101, 201] as $player) {
            $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][$player]]);
        }
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][102]]);
    });

    it('retains ending players after the WSH PHI same clock power play goal', function (): void {
        $fixture = ($this->stoppageLinks)(true);
        $fixture['connect']();
        foreach ([101, 201] as $player) {
            $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][$player]]);
        }
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][102]]);
        $response = ($this->eventRead)(['fact_type' => 'on_ice', 'event_id' => 920])->assertOk()
            ->assertJsonPath('event.penalty_state.teams.1', 'EV')->assertJsonCount(2, 'units');
        expect(collect($response->json('units'))->flatMap(fn (array $unit) => $unit['members'])
            ->pluck('nhl_player_id')->all())->toContain(101, 201)->not->toContain(102);
    });

    it('does not add duplicate stoppage links when the connector is repeated', function (): void {
        $fixture = ($this->stoppageLinks)();
        $fixture['connect']();
        $fixture['connect']();
        expect(DB::table('event_unit_shifts')->where('event_id', $fixture['event'])->count())->toBe(2);
    });

    it('still rejects ending units from another period', function (): void {
        $fixture = ($this->stoppageLinks)();
        DB::table('nhl_unit_shifts')->where('id', $fixture['shifts'][101])->update(['period' => 1]);
        $fixture['connect']();
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][101]]);
    });

    it('still rejects an ending unit inconsistent with the prior penalty exposure', function (): void {
        $fixture = ($this->stoppageLinks)();
        $unit = app(ResolveNhlUnit::class)->resolve('PK', [101], 'BOS');
        DB::table('nhl_unit_shifts')->where('id', $fixture['shifts'][101])->update(['unit_id' => $unit->id]);
        $fixture['connect']();
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][101]]);
    });

    it('keeps faceoffs on incoming rather than ending units', function (): void {
        $fixture = ($this->stoppageLinks)(type: 'faceoff');
        $unit = app(ResolveNhlUnit::class)->resolve('F', [102], 'BOS');
        DB::table('nhl_unit_shifts')->where('id', $fixture['shifts'][102])->update(['unit_id' => $unit->id]);
        $fixture['connect']();
        $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][102]]);
        $this->assertDatabaseMissing('event_unit_shifts', ['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['shifts'][101]]);
    });
});


it('recalculates only saved on ice totals after fresh prerequisite passes and exposes the repaired result', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['sf' => 9]);
    $native = [DB::table('nhl_unit_shifts')->get()->toArray(), DB::table('event_unit_shifts')->get()->toArray(),
        DB::table('nhl_shifts')->get()->toArray(), DB::table('play_by_plays')->get()->toArray()];
    $finding = fn (string $type): array => ['game_id' => 2026020001, 'date' => '2026-12-01', 'home' => 'BOS', 'away' => 'TOR',
        'checked_at' => now()->toIso8601String(), 'coverage' => 'complete', 'records' => 2, 'blocked' => false,
        'repairable' => true, 'unchecked' => [], 'prerequisites' => [], 'check_version' => 1,
        'quality' => $type === 'on_ice' && (int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->value('sf') !== 1 ? 'fail' : 'pass',
        'issues' => $type === 'on_ice' && (int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->value('sf') !== 1
            ? ['Player/strength 101:EV: sf stored 9 versus reconstructed 1.'] : [], 'issue_count' => 0];
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturnUsing(fn ($id, $type) => $finding($type));
    $this->mock(\App\Services\NhlGameImportRebuilder::class)->shouldNotReceive('rebuildOnIce');
    $this->mock(\App\Services\ValidateNhlGameSummary::class)->shouldReceive('validate')->once()->with(2026020001)
        ->andReturn(new \App\Models\NhlGameValidation(['status' => \App\Models\NhlGameValidation::STATUS_APPROVED]));
    $f = $finding('on_ice');
    $this->health->publish('20262027', 2, 'on_ice', $f);
    $r = $this->actingAs($this->admin)->postJson($this->base.'/repair', ['season' => '20262027', 'fact_type' => 'on_ice',
        'game_id' => 2026020001, 'checked_at' => $f['checked_at'], 'confirmed' => true])->assertAccepted();
    $this->health->performRepair('20262027', 2, 2026020001, 'on_ice', $r->json('repair.id'));
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 101, 'sf' => 1, 'toi' => 60]);
    expect([DB::table('nhl_unit_shifts')->get()->toArray(), DB::table('event_unit_shifts')->get()->toArray(),
        DB::table('nhl_shifts')->get()->toArray(), DB::table('play_by_plays')->get()->toArray()])->toEqual($native);
    ($this->read)(['fact_type' => 'on_ice'])->assertJsonPath('summary.confirmed_pct', 100)
        ->assertJsonPath('games.0.repair.status', 'completed');
    Http::assertNothingSent();
});


it('retains the full graph repair when a summary prerequisite is not freshly verified', function (string $case): void {
    ($this->game)();
    $base = ['game_id' => 2026020001, 'date' => '2026-12-01', 'home' => 'BOS', 'away' => 'TOR',
        'checked_at' => now()->toIso8601String(), 'coverage' => 'complete', 'records' => 2, 'blocked' => false,
        'repairable' => true, 'unchecked' => [], 'prerequisites' => [], 'check_version' => 1, 'quality' => 'pass', 'issues' => [], 'issue_count' => 0];
    $findings = array_fill_keys(['on_ice', 'units', 'shot_facts', 'game_summaries'], $base);
    $findings['on_ice']['quality'] = 'fail';
    $findings['on_ice']['issues'] = ['Player/strength 101:EV: sf stored 9 versus reconstructed 1.'];
    match ($case) {
        'partial units' => $findings['units']['coverage'] = 'partial',
        'unknown units' => $findings['units']['quality'] = 'unchecked',
        'blocked units' => $findings['units']['blocked'] = true,
        'empty units' => $findings['units']['records'] = 0,
        'contradictory unit findings' => $findings['units']['issues'] = ['Unresolved event.'],
        'failed shot facts' => $findings['shot_facts']['quality'] = 'fail',
        'unknown shot facts' => $findings['shot_facts']['unchecked'] = ['Unknown strength.'],
        'failed individual summaries' => $findings['game_summaries']['quality'] = 'fail',
        'partial individual summaries' => $findings['game_summaries']['coverage'] = 'partial',
        'unknown on ice history' => $findings['on_ice']['unchecked'] = ['Unknown history.'],
    };
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturnUsing(fn ($id, $type) => $findings[$type]);
    $this->mock(\App\Services\NhlGameImportRebuilder::class)->shouldReceive('rebuildOnIce')->once()->with(2026020001)->andReturn(1);
    $this->mock(\App\Services\SumNhlGameUnits::class)->shouldNotReceive('sum');
    $f = $findings['on_ice'];
    $this->health->publish('20262027', 2, 'on_ice', $f);
    $r = $this->health->admitRepair('20262027', 2, 'on_ice', 2026020001, $f['checked_at']);
    $this->health->performRepair('20262027', 2, 2026020001, 'on_ice', $r['id']);
    expect($this->health->repairState(2026020001, 'on_ice')['status'])->toBe('completed')
        ->and($this->health->cache()->get($this->health->key('20262027', 2))['rows'][2026020001]['on_ice']['quality'])->toBe('fail');
    Http::assertNothingSent();
})->with(['partial units', 'unknown units', 'blocked units', 'empty units', 'contradictory unit findings', 'failed shot facts',
    'unknown shot facts', 'failed individual summaries', 'partial individual summaries', 'unknown on ice history']);

it('rolls back a summary only correction when canonical game validation fails', function (): void {
    ($this->graph)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['sf' => 9]);
    $base = ['game_id' => 2026020001, 'date' => '2026-12-01', 'home' => 'BOS', 'away' => 'TOR',
        'checked_at' => now()->toIso8601String(), 'coverage' => 'complete', 'records' => 2, 'blocked' => false,
        'repairable' => true, 'unchecked' => [], 'prerequisites' => [], 'check_version' => 1, 'quality' => 'pass', 'issues' => [], 'issue_count' => 0];
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturnUsing(fn ($id, $type) => [
        ...$base, ...($type === 'on_ice' ? ['quality' => 'fail', 'issues' => ['Saved totals differ.']] : []),
    ]);
    $this->mock(\App\Services\NhlGameImportRebuilder::class)->shouldNotReceive('rebuildOnIce');
    $this->mock(\App\Services\ValidateNhlGameSummary::class)->shouldReceive('validate')->once()->andReturn(
        new \App\Models\NhlGameValidation(['status' => \App\Models\NhlGameValidation::STATUS_FAILED, 'mismatch_count' => 1]));
    $f = [...$base, 'quality' => 'fail', 'issues' => ['Saved totals differ.']];
    $this->health->publish('20262027', 2, 'on_ice', $f);
    $r = $this->health->admitRepair('20262027', 2, 'on_ice', 2026020001, $f['checked_at']);
    expect(fn () => $this->health->performRepair('20262027', 2, 2026020001, 'on_ice', $r['id']))
        ->toThrow(\App\Exceptions\NhlGameSummaryValidationFailed::class);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 101, 'sf' => 9]);
    expect($this->health->repairState(2026020001, 'on_ice')['status'])->not->toBe('completed')
        ->and($this->health->cache()->get($this->health->key('20262027', 2))['rows'][2026020001]['on_ice']['quality'])->toBe('fail');
});

it('offers a derived unit recovery while retaining unchecked quality', function (): void {
    [$event, $players, $units] = ($this->graph)();
    DB::table('players')->where('nhl_id', 201)->update(['position' => 'G', 'pos_type' => 'G']);
    $goalie = app(ResolveNhlUnit::class)->resolve('G', [201], 'TOR');
    foreach (['nhl_unit_shifts', 'nhl_unit_game_strength_summaries', 'nhl_unit_game_summaries'] as $table) {
        DB::table($table)->where('nhl_game_id', 2026020001)->where('unit_id', $units[201]->id)->update(['unit_id' => $goalie->id]);
    }
    DB::table('play_by_plays')->insert(['nhl_game_id' => 2026020001, 'nhl_event_id' => 'start', 'period' => 1,
        'period_type' => 'REG', 'seconds_in_game' => 0, 'sort_order' => 0, 'type_desc_key' => 'period-start', 'situation_code' => '1551']);
    $finding = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'on_ice');
    expect($finding['coverage'])->toBe('complete')->and($finding['quality'])->toBe('unchecked')
        ->and($finding['blocked'])->toBeFalse()->and($finding['issues'])->toBe([])
        ->and($finding['repairable'])->toBeTrue();
    $this->health->publish('20262027', 2, 'on_ice', $finding);
    $this->actingAs($this->admin)->postJson($this->base.'/repair', ['season' => '20262027', 'fact_type' => 'on_ice',
        'game_id' => 2026020001, 'checked_at' => $finding['checked_at'], 'confirmed' => true])->assertAccepted();
    Bus::assertDispatched(RepairNhlTierTwoFactsJob::class);
    ($this->read)(['fact_type' => 'on_ice'])->assertJsonPath('games.0.quality', 'unchecked');
});

it('checks terminal administrative links without demanding nonexistent counted goalie exposure', function (): void {
    [$shot] = ($this->graph)();
    $player = Player::withoutEvents(fn () => Player::create(['nhl_id' => 301, 'first_name' => 'Test', 'last_name' => 'Goalie',
        'position' => 'G', 'pos_type' => 'G']));
    $unit = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 301, 'shift_number' => 1, 'period' => 1,
        'shift_start_seconds' => 0, 'shift_end_seconds' => 60, 'shift_duration_seconds' => 60, 'team_abbrev' => 'TOR',
        'start_time' => '00:00', 'end_time' => '01:00', 'team_name' => 'Toronto', 'first_name' => 'Test', 'last_name' => 'Goalie']);
    $shift = DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => 2026020001, 'unit_id' => $unit->id, 'team_id' => 2,
        'team_abbrev' => 'TOR', 'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
        'start_game_seconds' => 0, 'end_game_seconds' => 60, 'seconds' => 60]);
    $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001, 'nhl_event_id' => '299', 'period' => 1,
        'period_type' => 'REG', 'seconds_in_game' => 60, 'type_desc_key' => 'delayed-penalty', 'strength' => 'EV',
        'event_owner_team_id' => 1, 'situation_code' => '1551']);
    DB::table('event_unit_shifts')->insert([['event_id' => $shot, 'unit_shift_id' => $shift], ['event_id' => $event, 'unit_shift_id' => $shift]]);
    $audit = app(NhlTierTwoFactAudit::class)->assess(2026020001, 'units');
    expect($audit['quality'])->toBe('pass')->and($audit['coverage'])->toBe('complete')
        ->and($audit['issues'])->toBe([])->and($audit['unchecked'])->toBe([]);
    $this->assertDatabaseHas('event_unit_shifts', ['event_id' => $event, 'unit_shift_id' => $shift]);
});

it('records the implementation actually executed when an older worker receives a newer admitted repair', function (): void {
    ($this->graph)();
    $base = ['game_id' => 2026020001, 'date' => '2026-12-01', 'home' => 'BOS', 'away' => 'TOR',
        'checked_at' => now()->toIso8601String(), 'coverage' => 'complete', 'records' => 2, 'blocked' => false,
        'repairable' => true, 'unchecked' => [], 'prerequisites' => [], 'check_version' => 1, 'quality' => 'fail',
        'issues' => ['A saved graph needs repair.'], 'issue_count' => 1];
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->andReturn($base);
    $this->mock(\App\Services\NhlGameImportRebuilder::class)->shouldReceive('rebuildOnIce')->once()->with(2026020001)->andReturn(1);
    $this->health->publish('20262027', 2, 'units', $base);
    $repair = $this->health->admitRepair('20262027', 2, 'units', 2026020001, $base['checked_at']);
    $key = (new ReflectionMethod($this->health, 'repairAttemptKey'))->invoke($this->health, 2026020001, 'units');
    $attempt = $this->health->cache()->get($key);
    $this->health->cache()->forever($key, [...$attempt, 'processing_version' => NhlTierTwoFactHealth::REPAIR_PROCESSING_VERSION + 1]);
    $this->health->performRepair('20262027', 2, 2026020001, 'units', $repair['id']);
    $saved = $this->health->cache()->get($key);
    expect($saved['processing_version'])->toBe(NhlTierTwoFactHealth::REPAIR_PROCESSING_VERSION)
        ->and($saved['status'])->toBe('completed')->and($saved['checks_passed'])->toBeFalse();
});


it('leaves a passing game retired when a second game needs checking', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    ($this->work)($row);
    ($this->game)(2026020002);
    $this->travel(2)->minutes();
    $this->health->dispatchDue();
    $audit = new NhlTierTwoFactAudit();
    $this->mock(NhlTierTwoFactAudit::class)->shouldReceive('assess')->once()
        ->with(2026020002, 'shot_facts')->andReturnUsing(fn ($game, $fact) => $audit->assess($game, $fact));
    ($this->work)($row->fresh());
    expect($row->fresh()->cursor)->toBe(2026020002);
});

it('reopens only a dataset with obsolete validation rules', function (): void {
    ($this->shot)();
    $row = ($this->play)();
    ($this->work)($row);
    DB::table('nhl_game_verification_schedules')->where('dataset', 'shot_facts')->update(['rule_version' => 0]);
    $this->travel(2)->minutes();
    $this->health->dispatchDue();
    ($this->work)($row->fresh());
    $this->assertDatabaseHas('nhl_game_verification_schedules', [
        'nhl_game_id' => 2026020001, 'dataset' => 'shot_facts', 'rule_version' => 1, 'next_check_at' => null,
    ]);
    Bus::assertDispatchedTimes(CheckNhlTierTwoFactsJob::class, 2);
});
