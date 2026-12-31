<?php

declare(strict_types=1);

use App\Models\Perspective;
use App\Models\Player;
use App\Models\User;
use App\Services\ImportNhlBoxscore;
use App\Services\NhlStrengthStatsQuery;
use App\Services\ResolveNhlUnit;
use App\Services\SumNhlGameUnits;
use App\Services\SumNhlGameStrengthUnits;
use App\Services\SumNhlSeasonStats;
use App\Events\NhlSeasonStatsSynced;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');
    Event::fake([NhlSeasonStatsSynced::class]);
    config(['cache.default' => 'array']);
    Cache::flush();
    $this->preparePublicStats = function (): void {
        app(\App\Services\NhlStatsDashboardPayload::class)->refreshSeasonCatalogue();
        foreach (Perspective::query()->where('visibility', 'public_guest')->get() as $perspective) {
            app(\App\Support\Stats\StatsPayloadBuilder::class)->refreshPreparedSeasonPayload($perspective, '20262027', 2);
        }
    };
    User::factory()->create();

    $this->insertGame = static function (int $gameId = 2026020001): void {
        DB::table('nhl_games')->insert([
            'nhl_game_id' => $gameId,
            'season_id' => '20262027',
            'game_type' => 2,
            'game_date' => '2026-10-01',
            'game_dow' => 'Thu',
            'game_month' => 'Oct',
            'home_team_id' => 1,
            'home_team_abbrev' => 'TOR',
            'away_team_id' => 2,
            'away_team_abbrev' => 'MTL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    $this->makePlayer = static function (int $nhlId, string $name = 'Test Player'): Player {
        [$first, $last] = array_pad(explode(' ', $name, 2), 2, 'Player');

        return Player::create([
            'nhl_id' => $nhlId,
            'first_name' => $first,
            'last_name' => $last,
            'full_name' => $name,
            'position' => 'C',
            'pos_type' => 'F',
            'team_abbrev' => 'TOR',
            'current_league_abbrev' => 'NHL',
        ]);
    };

    $this->insertUnitShift = static function (
        int $unitId,
        string $unitType,
        int $start = 0,
        int $end = 60,
        array $overrides = []
    ): int {
        return (int) DB::table('nhl_unit_shifts')->insertGetId(array_merge([
            'unit_id' => $unitId,
            'nhl_game_id' => 2026020001,
            'period' => 1,
            'start_time' => '00:00',
            'end_time' => '01:00',
            'start_game_seconds' => $start,
            'end_game_seconds' => $end,
            'seconds' => $end - $start,
            'team_id' => 1,
            'team_abbrev' => 'TOR',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };

    $this->insertEvent = static function (string $type, int $seconds, array $overrides = []): int {
        return (int) DB::table('play_by_plays')->insertGetId(array_merge([
            'nhl_game_id' => 2026020001,
            'event_owner_team_id' => 1,
            'period' => 1,
            'seconds_in_game' => $seconds,
            'type_desc_key' => $type,
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };

    $this->insertStatsUnitGame = static function (
        int $gameId,
        string $seasonId = '20262027',
        int $gameType = 2,
        string $gameDate = '2026-10-01'
    ): void {
        DB::table('nhl_games')->insert([
            'nhl_game_id' => $gameId,
            'season_id' => $seasonId,
            'game_type' => $gameType,
            'game_date' => $gameDate,
            'game_dow' => 'Thu',
            'game_month' => 'Oct',
            'home_team_id' => 1,
            'home_team_abbrev' => 'TOR',
            'away_team_id' => 2,
            'away_team_abbrev' => 'MTL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    $this->insertStatsUnitSummary = static function (int $gameId, int $unitId, array $overrides = []): void {
        DB::table('nhl_unit_game_strength_summaries')->insert(array_merge([
            'nhl_game_id' => $gameId,
            'unit_id' => $unitId,
            'team_id' => 1,
            'team_abbrev' => 'TOR',
            'strength' => 'EV',
            'toi' => 60,
            'shifts' => 1,
            'ozs' => 0,
            'nzs' => 0,
            'dzs' => 0,
            'gf' => 0,
            'ga' => 0,
            'sf' => 0,
            'sa' => 0,
            'satf' => 0,
            'sata' => 0,
            'ff' => 0,
            'fa' => 0,
            'bf' => 0,
            'ba' => 0,
            'hf' => 0,
            'ha' => 0,
            'fow' => 0,
            'fol' => 0,
            'fot' => 0,
            'pim_f' => 0,
            'pim_a' => 0,
            'penalties_f' => 0,
            'penalties_a' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('builds the same unit hash regardless of player order', function (): void {
    $resolver = app(ResolveNhlUnit::class);

    expect($resolver->compositionHash('F', [3, 1, 2]))
        ->toBe($resolver->compositionHash('F', [1, 2, 3]));
});

it('builds a different unit hash for a different unit type', function (): void {
    $resolver = app(ResolveNhlUnit::class);

    expect($resolver->compositionHash('F', [1, 2, 3]))
        ->not->toBe($resolver->compositionHash('PP', [1, 2, 3]));
});

it('resolves the same unit for the same sorted composition', function (): void {
    ($this->makePlayer)(1, 'One Player');
    ($this->makePlayer)(2, 'Two Player');

    $first = app(ResolveNhlUnit::class)->resolve('F', [2, 1], 'TOR');
    $second = app(ResolveNhlUnit::class)->resolve('F', [1, 2], 'TOR');

    expect($second->id)->toBe($first->id);
});

it('stores normalized composition player ids on resolved units', function (): void {
    ($this->makePlayer)(1, 'One Player');
    ($this->makePlayer)(2, 'Two Player');

    $unit = app(ResolveNhlUnit::class)->resolve('F', [2, 1], 'TOR');

    expect($unit->refresh()->composition_player_ids)->toBe([1, 2]);
});

it('syncs resolved unit players into the pivot table', function (): void {
    ($this->makePlayer)(1, 'One Player');
    ($this->makePlayer)(2, 'Two Player');

    $unit = app(ResolveNhlUnit::class)->resolve('F', [1, 2], 'TOR');

    expect(DB::table('nhl_unit_players')->where('unit_id', $unit->id)->count())->toBe(2);
});

it('creates EV unit strength summaries from forward unit shifts', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', [
        'unit_id' => $unit->id,
        'strength' => 'EV',
        'toi' => 60,
    ]);
});

it('creates PP unit strength summaries from power-play units', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('PP', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'PP');

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', [
        'unit_id' => $unit->id,
        'strength' => 'PP',
    ]);
});

it('creates PK unit strength summaries from penalty-kill units', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('PK', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'PK');

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', [
        'unit_id' => $unit->id,
        'strength' => 'PK',
    ]);
});

it('counts goals for while the unit is on ice', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('goal', 30, ['scoring_player_id' => 1]);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'gf' => 1]);
});

it('counts goals against while the unit is on ice', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 2]);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'ga' => 1]);
});

it('calculates plus minus from even-strength linked goal events', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    ($this->makePlayer)(2, 'Away Skater');
    DB::table('nhl_game_summaries')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => 1,
            'nhl_team_id' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => 2,
            'nhl_team_id' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    $homeUnit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $awayUnit = app(ResolveNhlUnit::class)->resolve('F', [2], 'MTL');
    $homeShiftId = ($this->insertUnitShift)($homeUnit->id, 'F', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $awayShiftId = ($this->insertUnitShift)($awayUnit->id, 'F', 0, 60, ['team_id' => 2, 'team_abbrev' => 'MTL']);
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 1, 'strength' => 'EV']);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $eventId, 'unit_shift_id' => $homeShiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $eventId, 'unit_shift_id' => $awayShiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 1,
        'plus_minus' => 1,
    ]);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 2,
        'plus_minus' => -1,
    ]);
});

it('reconciles persisted plus minus to official boxscore values when available', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    DB::table('nhl_game_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 1,
        'nhl_team_id' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_boxscores')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 1,
        'nhl_team_id' => 1,
        'position' => 'C',
        'plus_minus' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 1, 'strength' => 'EV']);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $eventId,
        'unit_shift_id' => $shiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 1,
        'plus_minus' => 0,
    ]);
});

it('excludes power-play goals from plus minus', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    ($this->makePlayer)(2, 'Away Skater');
    DB::table('nhl_game_summaries')->insert([
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'nhl_team_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 2, 'nhl_team_id' => 2, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $homeUnit = app(ResolveNhlUnit::class)->resolve('PP', [1], 'TOR');
    $awayUnit = app(ResolveNhlUnit::class)->resolve('PK', [2], 'MTL');
    $homeShiftId = ($this->insertUnitShift)($homeUnit->id, 'PP', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $awayShiftId = ($this->insertUnitShift)($awayUnit->id, 'PK', 0, 60, ['team_id' => 2, 'team_abbrev' => 'MTL']);
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 1, 'strength' => 'PP']);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $eventId, 'unit_shift_id' => $homeShiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $eventId, 'unit_shift_id' => $awayShiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 1, 'plus_minus' => 0]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 2, 'plus_minus' => 0]);
});

it('includes shorthanded goals in plus minus', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    ($this->makePlayer)(2, 'Away Skater');
    DB::table('nhl_game_summaries')->insert([
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'nhl_team_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 2, 'nhl_team_id' => 2, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $homeUnit = app(ResolveNhlUnit::class)->resolve('PP', [1], 'TOR');
    $awayUnit = app(ResolveNhlUnit::class)->resolve('PK', [2], 'MTL');
    $homeShiftId = ($this->insertUnitShift)($homeUnit->id, 'PP', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $awayShiftId = ($this->insertUnitShift)($awayUnit->id, 'PK', 0, 60, ['team_id' => 2, 'team_abbrev' => 'MTL']);
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 2, 'strength' => 'PK']);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $eventId, 'unit_shift_id' => $homeShiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $eventId, 'unit_shift_id' => $awayShiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 1, 'plus_minus' => -1]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 2, 'plus_minus' => 1]);
});

it('deduplicates a player linked through multiple units on the same goal', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    DB::table('nhl_game_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 1,
        'nhl_team_id' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $forwardUnit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $powerPlayUnit = app(ResolveNhlUnit::class)->resolve('PP', [1], 'TOR');
    $forwardShiftId = ($this->insertUnitShift)($forwardUnit->id, 'F', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $powerPlayShiftId = ($this->insertUnitShift)($powerPlayUnit->id, 'PP', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $eventId = ($this->insertEvent)('goal', 30, ['event_owner_team_id' => 1, 'strength' => 'EV']);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $eventId, 'unit_shift_id' => $forwardShiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $eventId, 'unit_shift_id' => $powerPlayShiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 1, 'plus_minus' => 1]);
});

it('excludes penalty shot goals from plus minus', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1, 'Home Skater');
    ($this->makePlayer)(2, 'Away Skater');
    DB::table('nhl_game_summaries')->insert([
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'nhl_team_id' => 1, 'created_at' => now(), 'updated_at' => now()],
        ['nhl_game_id' => 2026020001, 'nhl_player_id' => 2, 'nhl_team_id' => 2, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $homeUnit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $awayUnit = app(ResolveNhlUnit::class)->resolve('F', [2], 'MTL');
    $homeShiftId = ($this->insertUnitShift)($homeUnit->id, 'F', 0, 60, ['team_id' => 1, 'team_abbrev' => 'TOR']);
    $awayShiftId = ($this->insertUnitShift)($awayUnit->id, 'F', 0, 60, ['team_id' => 2, 'team_abbrev' => 'MTL']);
    ($this->insertEvent)('penalty', 30, [
        'event_owner_team_id' => 2,
        'time_in_period' => '00:30',
        'penalty_type_code' => 'PS',
    ]);
    $eventId = ($this->insertEvent)('goal', 30, [
        'event_owner_team_id' => 1,
        'strength' => 'EV',
        'time_in_period' => '00:30',
    ]);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $eventId, 'unit_shift_id' => $homeShiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $eventId, 'unit_shift_id' => $awayShiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 1, 'plus_minus' => 0]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_player_id' => 2, 'plus_minus' => 0]);
});

it('counts goals as shots for', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('goal', 30, ['shot_type' => 'wrist']);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'sf' => 1]);
});

it('counts missed shots as Fenwick and shot attempts', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('missed-shot', 30);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'ff' => 1, 'satf' => 1]);
});

it('counts blocked shots as shot attempts and blocks for the defending unit', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('blocked-shot', 30, ['event_owner_team_id' => 2]);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'bf' => 1, 'sata' => 1]);
});

it('counts faceoff wins and totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('faceoff', 30, ['fo_winning_player_id' => 1, 'zone_code' => 'O']);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'fow' => 1, 'fot' => 1, 'ozs' => 1]);
});

it('creates player strength summaries from unit membership', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_player_game_strength_summaries', [
        'player_id' => $player->id,
        'strength' => 'EV',
        'toi' => 60,
    ]);
});

it('stores individual points for player IPP', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F');
    $eventId = ($this->insertEvent)('goal', 30, ['scoring_player_id' => 1]);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);

    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_player_game_strength_summaries', [
        'player_id' => $player->id,
        'individual_g' => 1,
        'individual_pts' => 1,
        'ipp' => 1,
    ]);
});

it('queries unit totals by strength from summary tables', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $rows = app(NhlStrengthStatsQuery::class)->units(['strength' => 'EV'], 'total');

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->toi)->toBe(60);
});

it('queries player totals by season and game type', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $rows = app(NhlStrengthStatsQuery::class)->players(['season_id' => '20262027', 'game_type' => 2], 'total');

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->gp)->toBe(1);
});

it('derives per-game slices from totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F', 0, 120);
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $row = app(NhlStrengthStatsQuery::class)->units(['strength' => 'EV'], 'pgp')->first();

    expect($row->toi)->toBe(120.0);
});

it('derives per-60 slices from totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shiftId = ($this->insertUnitShift)($unit->id, 'F', 0, 1800);
    $eventId = ($this->insertEvent)('goal', 30);
    DB::table('event_unit_shifts')->insert(['event_id' => $eventId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()]);
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $row = app(NhlStrengthStatsQuery::class)->units(['strength' => 'EV'], 'p60')->first();

    expect($row->gf)->toBe(2.0);
});

it('filters query results by date range', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $rows = app(NhlStrengthStatsQuery::class)->units([
        'date_from' => '2026-10-01',
        'date_to' => '2026-10-01',
    ]);

    expect($rows)->toHaveCount(1);
});

it('returns no rows for a date range outside the game date', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();

    $rows = app(NhlStrengthStatsQuery::class)->units([
        'date_from' => '2026-10-02',
        'date_to' => '2026-10-03',
    ]);

    expect($rows)->toHaveCount(0);
});

it('rolls goalie fantasy fields into nhl season stats', function (): void {
    ($this->insertGame)();
    ($this->insertGame)(2026020002);
    $goalie = ($this->makePlayer)(30, 'Goalie Player');
    $goalie->update([
        'position' => 'G',
        'pos_type' => 'G',
        'is_goalie' => false,
    ]);

    DB::table('nhl_game_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 30,
        'nhl_team_id' => 1,
        'toi' => 3600,
        'sa' => 40,
        'sv' => 38,
        'ga' => 2,
        'evsa' => 30,
        'evsv' => 29,
        'ppsa' => 5,
        'ppsv' => 4,
        'pksa' => 5,
        'pksv' => 5,
        'goalie_started' => true,
        'goalie_decision' => 'W',
        'quality_start' => true,
        'really_bad_start' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_game_summaries')->insert([
        'nhl_game_id' => 2026020002,
        'nhl_player_id' => 30,
        'nhl_team_id' => 1,
        'toi' => 0,
        'sa' => 0,
        'sv' => 0,
        'ga' => 0,
        'goalie_started' => false,
        'goalie_decision' => null,
        'quality_start' => false,
        'really_bad_start' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(SumNhlSeasonStats::class)->sum('20262027');

    Event::assertDispatched(NhlSeasonStatsSynced::class, fn ($event): bool =>
        $event->seasonId === '20262027' && $event->rowsUpserted > 0);

    $row = DB::table('nhl_season_stats')
        ->where('season_id', '20262027')
        ->where('nhl_player_id', 30)
        ->where('game_type', 2)
        ->first();

    expect((int) $row->wins)->toBe(1)
        ->and((int) $row->gp)->toBe(1)
        ->and((int) $row->losses)->toBe(0)
        ->and((int) $row->ot_losses)->toBe(0)
        ->and((int) $row->starts)->toBe(1)
        ->and((int) $row->quality_starts)->toBe(1)
        ->and((int) $row->really_bad_starts)->toBe(0)
        ->and((float) $row->sv_pct)->toBe(0.95)
        ->and((float) $row->gaa)->toBe(2.0)
        ->and((float) $row->ev_sv_pct)->toBe(0.967)
        ->and((float) $row->pp_sv_pct)->toBe(0.8)
        ->and((float) $row->pk_sv_pct)->toBe(1.0)
        ->and((float) $row->quality_start_percentage)->toBe(1.0);
});

it('counts goalie games played from goalie evidence when time on ice is zero', function (): void {
    ($this->insertGame)();
    ($this->insertGame)(2026020002);
    $goalie = ($this->makePlayer)(31, 'Zero Toi Goalie');
    $goalie->update([
        'position' => 'G',
        'pos_type' => 'G',
        'is_goalie' => false,
    ]);

    DB::table('nhl_game_summaries')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => 31,
            'nhl_team_id' => 1,
            'toi' => 0,
            'sa' => 32,
            'sv' => 30,
            'ga' => 2,
            'goalie_started' => false,
            'goalie_decision' => 'W',
            'quality_start' => false,
            'really_bad_start' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020002,
            'nhl_player_id' => 31,
            'nhl_team_id' => 1,
            'toi' => 0,
            'sa' => 28,
            'sv' => 25,
            'ga' => 3,
            'goalie_started' => false,
            'goalie_decision' => 'L',
            'quality_start' => false,
            'really_bad_start' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    app(SumNhlSeasonStats::class)->sum('20262027');

    $row = DB::table('nhl_season_stats')
        ->where('season_id', '20262027')
        ->where('nhl_player_id', 31)
        ->where('game_type', 2)
        ->first();

    expect((int) $row->gp)->toBe(2)
        ->and((int) $row->wins)->toBe(1)
        ->and((int) $row->losses)->toBe(1)
        ->and((int) $row->sa)->toBe(60)
        ->and((int) $row->sv)->toBe(55)
        ->and((int) $row->ga)->toBe(5);
});

it('uses official boxscore goalie decisions before primary goalie fallback', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(31, 'Relief Winner')->update([
        'position' => 'G',
        'pos_type' => 'G',
    ]);
    ($this->makePlayer)(32, 'Starter No Decision')->update([
        'position' => 'G',
        'pos_type' => 'G',
    ]);

    $method = new ReflectionMethod(ImportNhlBoxscore::class, 'processGoalieFantasyStats');
    $method->setAccessible(true);
    $method->invoke(app(ImportNhlBoxscore::class), 2026020001, 1, [
        [
            'playerId' => 31,
            'toi' => '20:00',
            'shotsAgainst' => 10,
            'saves' => 10,
            'goalsAgainst' => 0,
            'evenStrengthShotsAgainst' => '10/10',
            'evenStrengthGoalsAgainst' => 0,
            'powerPlayShotsAgainst' => '0/0',
            'powerPlayGoalsAgainst' => 0,
            'shorthandedShotsAgainst' => '0/0',
            'shorthandedGoalsAgainst' => 0,
            'starter' => false,
            'decision' => 'W',
        ],
        [
            'playerId' => 32,
            'toi' => '40:00',
            'shotsAgainst' => 20,
            'saves' => 18,
            'goalsAgainst' => 2,
            'evenStrengthShotsAgainst' => '18/20',
            'evenStrengthGoalsAgainst' => 1,
            'powerPlayShotsAgainst' => '0/0',
            'powerPlayGoalsAgainst' => 1,
            'shorthandedShotsAgainst' => '0/0',
            'shorthandedGoalsAgainst' => 0,
            'starter' => true,
            'decision' => 'ND',
        ],
    ], [
        'homeTeam' => ['id' => 1, 'score' => 3],
        'awayTeam' => ['id' => 2, 'score' => 2],
        'periodDescriptor' => ['periodType' => 'REG'],
    ]);

    $reliefWinner = DB::table('nhl_game_summaries')
        ->where('nhl_game_id', 2026020001)
        ->where('nhl_player_id', 31)
        ->first();
    $starter = DB::table('nhl_game_summaries')
        ->where('nhl_game_id', 2026020001)
        ->where('nhl_player_id', 32)
        ->first();

    expect($reliefWinner?->goalie_decision)->toBe('W')
        ->and($starter?->goalie_decision)->toBe('ND')
        ->and((int) $starter?->evga)->toBe(1)
        ->and((int) $starter?->ppga)->toBe(1)
        ->and((int) $starter?->pkga)->toBe(0);
});

it('skips boxscore goalie summary rows whose landing payload returns not found', function (): void {
    ($this->insertGame)();

    Http::fake([
        'https://api-web.nhle.com/v1/player/9010805/landing' => Http::response(['message' => 'Not Found'], 404),
    ]);

    $method = new ReflectionMethod(ImportNhlBoxscore::class, 'processGoalieFantasyStats');
    $method->setAccessible(true);
    $method->invoke(app(ImportNhlBoxscore::class), 2026020001, 1, [
        [
            'playerId' => 9010805,
            'toi' => '20:00',
            'shotsAgainst' => 17,
            'saves' => 0,
            'goalsAgainst' => 1,
            'evenStrengthShotsAgainst' => '0/0',
            'evenStrengthGoalsAgainst' => 0,
            'powerPlayShotsAgainst' => '0/0',
            'powerPlayGoalsAgainst' => 0,
            'shorthandedShotsAgainst' => '0/0',
            'shorthandedGoalsAgainst' => 0,
        ],
    ], [
        'homeTeam' => ['id' => 1, 'score' => 0],
        'awayTeam' => ['id' => 2, 'score' => 5],
        'periodDescriptor' => ['periodType' => 'REG'],
    ]);

    $this->assertDatabaseMissing('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 9010805,
    ]);
});

it('exposes native advanced skater aliases and perspective position buttons in stats payload', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1, 'Advanced Skater');

    DB::table('nhl_season_stats')->insert([
        'season_id' => '20262027',
        'nhl_player_id' => 1,
        'nhl_team_id' => 1,
        'gp' => 1,
        'game_type' => 2,
        'g' => 1,
        'a' => 1,
        'pts' => 2,
        'toi' => 1200,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('nhl_player_game_strength_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'player_id' => $player->id,
        'nhl_player_id' => 1,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'strength' => 'EV',
        'toi' => 1200,
        'gf' => 4,
        'ga' => 1,
        'sf' => 20,
        'sa' => 10,
        'satf' => 30,
        'sata' => 15,
        'ff' => 24,
        'fa' => 12,
        'ozs' => 8,
        'dzs' => 2,
        'individual_g' => 1,
        'individual_a' => 2,
        'individual_pts' => 3,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Perspective::create([
        'name' => 'Native Advanced Test',
        'slug' => 'native-advanced-test',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => false,
        'settings' => [
            'columns' => [
                ['key' => 'ipp', 'label' => 'IPP', 'type' => 'float'],
                ['key' => 'gf', 'label' => 'GF', 'type' => 'int'],
                ['key' => 'ga', 'label' => 'GA', 'type' => 'int'],
                ['key' => 'cf_pct', 'label' => 'CF%', 'type' => 'float'],
                ['key' => 'pdo', 'label' => 'PDO', 'type' => 'float'],
                ['key' => 'ozs_pct', 'label' => 'OZS%', 'type' => 'float'],
            ],
            'sort' => [
                'sortKey' => 'ipp',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'pos_type' => [
                    'operator' => '!=',
                    'value' => 'G',
                    'locked' => true,
                ],
            ],
            'ui' => [
                'positionButtons' => ['F', 'C', 'LW', 'RW', 'D'],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'native-advanced-test',
        'season_id' => '20262027',
        'game_type' => 2,
    ]));

    $response->assertOk()
        ->assertJsonPath('meta.positionButtons', ['F', 'C', 'LW', 'RW', 'D']);

    $row = $response->json('data.0');

    expect($row['name'])->toBe('Advanced Skater')
        ->and($row['ipp'])->toBe(0.75)
        ->and($row['gf'])->toBe(4)
        ->and($row['ga'])->toBe(1)
        ->and($row['cf'])->toBe(30)
        ->and($row['ca'])->toBe(15)
        ->and($row['cf_pct'])->toBe(0.667)
        ->and($row['pdo'])->toBe(1.1)
        ->and($row['ozs_pct'])->toBe(0.8);
});

it('keeps native goalie goals against when goalie scoring columns share on-ice keys', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->insertGame)();
    $goalie = ($this->makePlayer)(48, 'Native Goalie');
    $goalie->update([
        'position' => 'G',
        'pos_type' => 'G',
        'is_goalie' => true,
    ]);

    DB::table('nhl_season_stats')->insert([
        'season_id' => '20262027',
        'nhl_player_id' => 48,
        'nhl_team_id' => 1,
        'gp' => 47,
        'game_type' => 2,
        'ga' => 160,
        'sa' => 1285,
        'sv' => 1125,
        'toi' => 155541,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('nhl_player_game_strength_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'player_id' => $goalie->id,
        'nhl_player_id' => 48,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'strength' => 'EV',
        'toi' => 1200,
        'gf' => 2,
        'ga' => 91,
        'sf' => 10,
        'sa' => 20,
        'satf' => 12,
        'sata' => 22,
        'ff' => 11,
        'fa' => 21,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Perspective::create([
        'name' => 'Goalie Scoring Test',
        'slug' => 'goalie-scoring-test',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => false,
        'settings' => [
            'columns' => [
                [
                    'key' => 'ga',
                    'label' => 'GA',
                    'type' => 'int',
                    'fantasy_scoring_category' => true,
                    'normalized_group' => 'HOCKEY_GOALIE',
                    'is_supported' => true,
                ],
            ],
            'filters' => [
                'pos_type' => [
                    'operator' => '=',
                    'value' => ['G'],
                    'locked' => true,
                ],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'goalie-scoring-test',
        'season_id' => '20262027',
        'game_type' => 2,
    ]));

    $response->assertOk();

    $row = $response->json('data.0');

    expect($row['gp'])->toBe(47)
        ->and($row['ga'])->toBe(160);
});

it('defaults line combos to the latest season regular-season segment', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->makePlayer)(41, 'Old Player');
    ($this->makePlayer)(42, 'Fresh Player');
    $oldUnit = app(ResolveNhlUnit::class)->resolve('F', [41], 'TOR');
    $freshUnit = app(ResolveNhlUnit::class)->resolve('F', [42], 'TOR');
    ($this->insertStatsUnitGame)(2025020001, '20252026', 2, '2025-10-01');
    ($this->insertStatsUnitGame)(2026020001, '20262027', 2, '2026-10-01');
    ($this->insertStatsUnitSummary)(2025020001, $oldUnit->id, ['gf' => 4]);
    ($this->insertStatsUnitSummary)(2026020001, $freshUnit->id, ['gf' => 7]);

    $response = $this->get(route('stats.units.index'));

    $response->assertOk()
        ->assertSee('2026-27')
        ->assertSee('Regular Season')
        ->assertSee('F. Player')
        ->assertDontSee('O. Player');
});

it('renders player avatars in line combo season cards', function (): void {
    $this->actingAs(User::factory()->create());
    $player = ($this->makePlayer)(50, 'Avatar Player');
    $player->update(['head_shot_url' => 'https://example.test/avatar-player.png']);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [50], 'TOR');
    ($this->insertStatsUnitGame)(2026020007, '20262027', 2, '2026-10-10');
    ($this->insertStatsUnitSummary)(2026020007, $unit->id, ['gf' => 1]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['F'],
    ]));

    $response->assertOk()
        ->assertSee('https://example.test/avatar-player.png')
        ->assertSee('A. Player');
});

it('renders penalty kill units as forwards row above defense row when positions are known', function (): void {
    $this->actingAs(User::factory()->create());
    $forwardOne = ($this->makePlayer)(51, 'First Forward');
    $forwardTwo = ($this->makePlayer)(52, 'Second Forward');
    $defenseOne = ($this->makePlayer)(53, 'First Defense');
    $defenseTwo = ($this->makePlayer)(54, 'Second Defense');
    $defenseOne->update(['position' => 'D', 'pos_type' => 'D']);
    $defenseTwo->update(['position' => 'D', 'pos_type' => 'D']);
    $unit = app(ResolveNhlUnit::class)->resolve('PK', [51, 52, 53, 54], 'TOR');
    ($this->insertStatsUnitGame)(2026020008, '20262027', 2, '2026-10-11');
    ($this->insertStatsUnitSummary)(2026020008, $unit->id, ['strength' => 'PK', 'gf' => 1]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['PK'],
    ]));

    $html = $response->getContent();

    $response->assertOk()
        ->assertSee('data-unit-player-layout="pk"', false)
        ->assertSee('data-unit-player-row="forwards"', false)
        ->assertSee('data-unit-player-row="defense"', false);
    expect(strpos($html, 'F. Forward'))->toBeLessThan(strpos($html, 'F. Defense'))
        ->and(strpos($html, 'S. Forward'))->toBeLessThan(strpos($html, 'S. Defense'));
});

it('filters line combo season totals by preseason segment', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->makePlayer)(43, 'Pre Player');
    ($this->makePlayer)(44, 'Reg Player');
    $preUnit = app(ResolveNhlUnit::class)->resolve('F', [43], 'TOR');
    $regUnit = app(ResolveNhlUnit::class)->resolve('F', [44], 'TOR');
    ($this->insertStatsUnitGame)(2026010001, '20262027', 1, '2026-09-20');
    ($this->insertStatsUnitGame)(2026020002, '20262027', 2, '2026-10-05');
    ($this->insertStatsUnitSummary)(2026010001, $preUnit->id, ['gf' => 2]);
    ($this->insertStatsUnitSummary)(2026020002, $regUnit->id, ['gf' => 8]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20262027',
        'game_type' => 1,
        'pos' => ['F'],
    ]));

    $response->assertOk()
        ->assertSee('Preseason')
        ->assertSee('P. Player')
        ->assertDontSee('R. Player');
});

it('aggregates line combo strength summaries across the selected season segment', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->makePlayer)(45, 'Aggregate Player');
    $unit = app(ResolveNhlUnit::class)->resolve('F', [45], 'TOR');
    ($this->insertStatsUnitGame)(2026020003, '20262027', 2, '2026-10-06');
    ($this->insertStatsUnitGame)(2026020004, '20262027', 2, '2026-10-07');
    ($this->insertStatsUnitSummary)(2026020003, $unit->id, ['gf' => 1, 'sf' => 4, 'toi' => 120]);
    ($this->insertStatsUnitSummary)(2026020004, $unit->id, ['gf' => 2, 'sf' => 5, 'toi' => 180]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['F'],
    ]));

    $row = $response->viewData('units')->items()[0];

    $response->assertOk();
    expect((int) $row->gp)->toBe(2)
        ->and((int) $row->gf)->toBe(3)
        ->and((int) $row->sf)->toBe(9)
        ->and((int) $row->toi)->toBe(300);
});

it('sorts line combo season totals by the selected aggregate column', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->makePlayer)(46, 'Lower Player');
    ($this->makePlayer)(47, 'Higher Player');
    $lowerUnit = app(ResolveNhlUnit::class)->resolve('F', [46], 'TOR');
    $higherUnit = app(ResolveNhlUnit::class)->resolve('F', [47], 'TOR');
    ($this->insertStatsUnitGame)(2026020005, '20262027', 2, '2026-10-08');
    ($this->insertStatsUnitSummary)(2026020005, $lowerUnit->id, ['sf' => 3]);
    ($this->insertStatsUnitSummary)(2026020005, $higherUnit->id, ['sf' => 9]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['F'],
        'sort' => 'sf',
        'dir' => 'desc',
    ]));

    $row = $response->viewData('units')->items()[0];

    $response->assertOk();
    expect((int) $row->unit_id)->toBe((int) $higherUnit->id);
});

it('filters line combo season totals by selected season', function (): void {
    $this->actingAs(User::factory()->create());
    ($this->makePlayer)(48, 'Selected Season Player');
    ($this->makePlayer)(49, 'Other Season Player');
    $selectedUnit = app(ResolveNhlUnit::class)->resolve('F', [48], 'TOR');
    $otherUnit = app(ResolveNhlUnit::class)->resolve('F', [49], 'TOR');
    ($this->insertStatsUnitGame)(2025020002, '20252026', 2, '2025-10-02');
    ($this->insertStatsUnitGame)(2026020006, '20262027', 2, '2026-10-09');
    ($this->insertStatsUnitSummary)(2025020002, $selectedUnit->id, ['gf' => 5]);
    ($this->insertStatsUnitSummary)(2026020006, $otherUnit->id, ['gf' => 9]);

    $response = $this->get(route('stats.units.index', [
        'season_id' => '20252026',
        'game_type' => 2,
        'pos' => ['F'],
    ]));

    $response->assertOk()
        ->assertSee('2025-26')
        ->assertSee('S. Season Player')
        ->assertDontSee('O. Season Player');
});

it('defaults the stats page to skaters instead of the first visible perspective id', function (): void {
    $skater = ($this->makePlayer)(201, 'Season Skater');
    $prospect = ($this->makePlayer)(202, 'Draft Prospect');
    $prospect->update([
        'is_prospect' => true,
        'current_league_abbrev' => 'WHL',
    ]);

    DB::table('stats')->insert([
        'player_id' => $prospect->id,
        'is_prospect' => true,
        'player_name' => 'Draft Prospect',
        'season_id' => '20262027',
        'league_abbrev' => 'WHL',
        'team_name' => 'Seattle',
        'game_type_id' => 2,
        'gp' => 10,
        'pts' => 99,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('nhl_season_stats')->insert([
        'season_id' => '20262027',
        'nhl_player_id' => $skater->nhl_id,
        'nhl_team_id' => 1,
        'gp' => 10,
        'game_type' => 2,
        'pts' => 12,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Perspective::create([
        'name' => 'Prospects',
        'slug' => 'prospects',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => false,
        'settings' => [
            'columns' => [
                ['key' => 'pts', 'label' => 'PTS', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'pts',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'league_abbrev' => [
                    'operator' => '!=',
                    'value' => 'NHL',
                    'locked' => true,
                ],
                'is_prospect' => [
                    'value' => true,
                    'locked' => true,
                ],
            ],
        ],
    ]);

    Perspective::create([
        'name' => 'Skaters',
        'slug' => 'skaters',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => true,
        'settings' => [
            'columns' => [
                ['key' => 'pts', 'label' => 'PTS', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'pts',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'pos_type' => [
                    'operator' => '!=',
                    'value' => 'G',
                    'locked' => true,
                ],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->get(route('stats.index'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('Stats/Index')
            ->where('selectedPerspective', 'skaters')
            ->missing('initialPayload')
            ->reloadOnly('initialPayload', fn (Assert $reload) => $reload->where('initialPayload.data.0.name', 'Season Skater')));
});

it('uses official boxscore toi for stats page per-60 rate calculations', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(201, 'Boxscore Toi');

    DB::table('nhl_season_stats')->insert([
        'season_id' => '20262027',
        'nhl_player_id' => 201,
        'nhl_team_id' => 1,
        'gp' => 1,
        'game_type' => 2,
        'toi' => 0,
        'g' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('nhl_boxscores')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 201,
        'nhl_team_id' => 1,
        'toi' => '20:00',
        'toi_seconds' => null,
        'position' => 'C',
        'player_name' => 'Boxscore Toi',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Perspective::create([
        'name' => 'Boxscore Toi Test',
        'slug' => 'boxscore-toi-test',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => true,
        'settings' => [
            'columns' => [
                ['key' => 'toi', 'label' => 'TOI', 'type' => 'string'],
                ['key' => 'g', 'label' => 'G', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'g',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'pos_type' => [
                    'operator' => '!=',
                    'value' => 'G',
                    'locked' => true,
                ],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'boxscore-toi-test',
        'season_id' => '20262027',
        'game_type' => 2,
        'slice' => 'p60',
    ]));

    $response->assertOk();

    $row = $response->json('data.0');

    expect($row['toi'])->toBe('20:00')
        ->and($row['g'])->toEqual(3.0);
});

it('maps wing position filters to stored NHL left and right position codes', function (): void {
    $leftWing = ($this->makePlayer)(101, 'Left Wing');
    $leftWing->update(['position' => 'L', 'pos_type' => 'F']);
    $center = ($this->makePlayer)(102, 'Center Skater');
    $center->update(['position' => 'C', 'pos_type' => 'F']);
    $rightWing = ($this->makePlayer)(103, 'Right Wing');
    $rightWing->update(['position' => 'R', 'pos_type' => 'F']);

    DB::table('nhl_season_stats')->insert([
        [
            'season_id' => '20262027',
            'nhl_player_id' => 101,
            'nhl_team_id' => 1,
            'gp' => 1,
            'game_type' => 2,
            'pts' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'season_id' => '20262027',
            'nhl_player_id' => 102,
            'nhl_team_id' => 1,
            'gp' => 1,
            'game_type' => 2,
            'pts' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'season_id' => '20262027',
            'nhl_player_id' => 103,
            'nhl_team_id' => 1,
            'gp' => 1,
            'game_type' => 2,
            'pts' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    Perspective::create([
        'name' => 'Position Filter Test',
        'slug' => 'position-filter-test',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'settings' => [
            'columns' => [
                ['key' => 'pts', 'label' => 'PTS', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'pts',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'pos_type' => [
                    'operator' => '!=',
                    'value' => 'G',
                    'locked' => true,
                ],
            ],
            'ui' => [
                'positionButtons' => ['F', 'C', 'LW', 'RW', 'D'],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $lw = $this->getJson(route('stats.payload', [
        'perspective' => 'position-filter-test',
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['LW'],
    ]));
    $c = $this->getJson(route('stats.payload', [
        'perspective' => 'position-filter-test',
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['C'],
    ]));
    $rw = $this->getJson(route('stats.payload', [
        'perspective' => 'position-filter-test',
        'season_id' => '20262027',
        'game_type' => 2,
        'pos' => ['RW'],
    ]));

    $lw->assertOk();
    $c->assertOk();
    $rw->assertOk();

    expect(collect($lw->json('data'))->pluck('name')->all())->toBe(['Left Wing'])
        ->and(collect($c->json('data'))->pluck('name')->all())->toBe(['Center Skater'])
        ->and(collect($rw->json('data'))->pluck('name')->all())->toBe(['Right Wing']);
});

it('limits the prospects perspective to players marked as prospects', function (): void {
    $prospect = ($this->makePlayer)(101, 'Future Prospect');
    $prospect->update([
        'is_prospect' => true,
        'current_league_abbrev' => 'OHL',
        'head_shot_url' => 'https://example.test/future-prospect.png',
    ]);
    $olderNonProspect = ($this->makePlayer)(102, 'Older Nonprospect');
    $olderNonProspect->update([
        'is_prospect' => false,
        'current_league_abbrev' => 'AHL',
    ]);

    DB::table('stats')->insert([
        [
            'player_id' => $prospect->id,
            'is_prospect' => true,
            'player_name' => 'Future Prospect',
            'season_id' => '20262027',
            'league_abbrev' => 'OHL',
            'team_name' => 'London',
            'game_type_id' => 2,
            'gp' => 10,
            'g' => 4,
            'a' => 6,
            'pts' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'player_id' => $olderNonProspect->id,
            'is_prospect' => false,
            'player_name' => 'Older Nonprospect',
            'season_id' => '20262027',
            'league_abbrev' => 'AHL',
            'team_name' => 'Marlies',
            'game_type_id' => 2,
            'gp' => 20,
            'g' => 8,
            'a' => 12,
            'pts' => 20,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    Perspective::create([
        'name' => 'Prospects',
        'slug' => 'prospects',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'settings' => [
            'columns' => [
                ['key' => 'g', 'label' => 'G', 'type' => 'int'],
                ['key' => 'a', 'label' => 'A', 'type' => 'int'],
                ['key' => 'pts', 'label' => 'PTS', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'pts',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'league_abbrev' => [
                    'operator' => '!=',
                    'value' => 'NHL',
                    'locked' => true,
                ],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'prospects',
        'season_id' => '20262027',
    ]));

    $response->assertOk();

    expect(collect($response->json('data'))->pluck('name')->all())
        ->toBe(['Future Prospect']);
    expect($response->json('data.0.avatar_url'))
        ->toBe('https://example.test/future-prospect.png');
});

it('exposes prospect goalie stats from legacy stats goalie columns', function (): void {
    $goalie = ($this->makePlayer)(201, 'Future Goalie');
    $goalie->update([
        'position' => 'G',
        'pos_type' => 'G',
        'is_goalie' => true,
        'is_prospect' => true,
        'current_league_abbrev' => 'WHL',
    ]);

    DB::table('stats')->insert([
        'player_id' => $goalie->id,
        'is_prospect' => true,
        'player_name' => 'Future Goalie',
        'season_id' => '20262027',
        'league_abbrev' => 'WHL',
        'team_name' => 'Seattle',
        'game_type_id' => 2,
        'gp' => 5,
        'wins' => 3,
        'losses' => 2,
        'saves' => null,
        'shots_against' => 100,
        'goals_against' => 10,
        'sv_pct' => null,
        'gaa' => null,
        'toi_minutes' => 300,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Perspective::create([
        'name' => 'Prospects - Goalies',
        'slug' => 'prospects-goalies',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => false,
        'settings' => [
            'columns' => [
                ['key' => 'wins', 'label' => 'W', 'type' => 'int'],
                ['key' => 'saves', 'label' => 'SV', 'type' => 'int'],
                ['key' => 'shots_against', 'label' => 'SA', 'type' => 'int'],
                ['key' => 'goals_against', 'label' => 'GA', 'type' => 'int'],
                ['key' => 'sv_pct', 'label' => 'SV%', 'type' => 'float'],
                ['key' => 'gaa', 'label' => 'GAA', 'type' => 'float'],
            ],
            'sort' => [
                'sortKey' => 'wins',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'league_abbrev' => [
                    'operator' => '!=',
                    'value' => 'NHL',
                    'locked' => true,
                ],
                'is_prospect' => [
                    'value' => true,
                    'locked' => true,
                ],
                'pos_type' => [
                    'value' => 'G',
                    'locked' => true,
                ],
            ],
            'ui' => [
                'positionButtons' => [],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'prospects-goalies',
        'season_id' => '20262027',
    ]));

    $response->assertOk();

    $row = $response->json('data.0');

    expect($row['name'])->toBe('Future Goalie')
        ->and($row['saves'])->toBe(90)
        ->and($row['shots_against'])->toBe(100)
        ->and($row['goals_against'])->toBe(10)
        ->and($row['sv_pct'])->toBe(0.9)
        ->and($row['gaa'])->toEqual(2.0);
});

it('groups prospect stats by player and league while summing same league teams', function (): void {
    $player = ($this->makePlayer)(301, 'League Split Prospect');
    $player->update([
        'is_prospect' => true,
        'team_abbrev' => 'CHI',
        'current_league_abbrev' => 'WHL',
    ]);

    DB::table('stats')->insert([
        [
            'player_id' => $player->id,
            'is_prospect' => true,
            'player_name' => 'League Split Prospect',
            'season_id' => '20262027',
            'league_abbrev' => 'WHL',
            'team_name' => 'Seattle',
            'game_type_id' => 2,
            'gp' => 10,
            'g' => 4,
            'a' => 6,
            'pts' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'player_id' => $player->id,
            'is_prospect' => true,
            'player_name' => 'League Split Prospect',
            'season_id' => '20262027',
            'league_abbrev' => 'WHL',
            'team_name' => 'Wenatchee',
            'game_type_id' => 2,
            'gp' => 12,
            'g' => 5,
            'a' => 7,
            'pts' => 12,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'player_id' => $player->id,
            'is_prospect' => true,
            'player_name' => 'League Split Prospect',
            'season_id' => '20262027',
            'league_abbrev' => 'AHL',
            'team_name' => 'Rockford',
            'game_type_id' => 2,
            'gp' => 3,
            'g' => 1,
            'a' => 2,
            'pts' => 3,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    Perspective::create([
        'name' => 'Prospects',
        'slug' => 'prospects',
        'visibility' => 'public_guest',
        'sport' => 'hockey',
        'is_slicable' => false,
        'settings' => [
            'columns' => [
                ['key' => 'g', 'label' => 'G', 'type' => 'int'],
                ['key' => 'a', 'label' => 'A', 'type' => 'int'],
                ['key' => 'pts', 'label' => 'PTS', 'type' => 'int'],
            ],
            'sort' => [
                'sortKey' => 'pts',
                'sortDirection' => 'desc',
            ],
            'filters' => [
                'league_abbrev' => [
                    'operator' => '!=',
                    'value' => 'NHL',
                    'locked' => true,
                ],
                'is_prospect' => [
                    'value' => true,
                    'locked' => true,
                ],
            ],
        ],
    ]);

    ($this->preparePublicStats)();
    $response = $this->getJson(route('stats.payload', [
        'perspective' => 'prospects',
        'season_id' => '20262027',
    ]));

    $response->assertOk()
        ->assertJsonPath('meta.availableLeagues', ['AHL', 'WHL']);

    $rows = collect($response->json('data'));
    $whl = $rows->firstWhere('league', 'WHL');
    $ahl = $rows->firstWhere('league', 'AHL');

    expect($rows)->toHaveCount(2)
        ->and($whl['team'])->toBe('CHI')
        ->and($whl['gp'])->toBe(22)
        ->and($whl['pts'])->toBe(22)
        ->and($ahl['team'])->toBe('CHI')
        ->and($ahl['gp'])->toBe(3)
        ->and($ahl['pts'])->toBe(3);

    $filtered = $this->getJson(route('stats.payload', [
        'perspective' => 'prospects',
        'season_id' => '20262027',
        'league' => ['AHL'],
    ]));

    $filtered->assertOk();

    expect($filtered->json('data'))->toHaveCount(1)
        ->and($filtered->json('data.0.league'))->toBe('AHL');
});

it('emits a season sync result even when there are no source summary rows', function (): void {
    expect(app(SumNhlSeasonStats::class)->sum('20212022'))->toBe(0);
    Event::assertDispatched(NhlSeasonStatsSynced::class, fn ($event): bool =>
        $event->seasonId === '20212022' && $event->rowsUpserted === 0);
});

it('does not publish a season sync event before its enclosing transaction commits', function (): void {
    DB::beginTransaction();
    try {
        app(SumNhlSeasonStats::class)->sum('20212022');
        Event::assertNotDispatched(NhlSeasonStatsSynced::class);
        DB::commit();
    } finally {
        if (DB::transactionLevel() > 1) {
            DB::rollBack();
        }
    }
    Event::assertDispatched(NhlSeasonStatsSynced::class);
});

it('discards the season sync event when its enclosing transaction rolls back', function (): void {
    DB::beginTransaction();
    try {
        app(SumNhlSeasonStats::class)->sum('20212022');
        Event::assertNotDispatched(NhlSeasonStatsSynced::class);
    } finally {
        DB::rollBack();
    }
    Event::assertNotDispatched(NhlSeasonStatsSynced::class);
});


it('uses only matched on-ice goal participation for IPP and preserves official points', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shift = ($this->insertUnitShift)($unit->id, 'F');
    DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 1,
        'nhl_team_id' => 1, 'goals' => 4, 'points' => 4]);
    foreach (range(1, 4) as $number) {
        $event = ($this->insertEvent)('goal', $number * 10, ['scoring_player_id' => 1]);
        if ($number < 4) {
            DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
        }
    }
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect((int) $row->gf)->toBe(3)->and((int) $row->individual_pts)->toBe(3)
        ->and((float) $row->ipp)->toBe(1.0)
        ->and(DB::table('nhl_boxscores')->value('points'))->toBe(4);
});

it('counts one player goal once when the player appears in multiple linked units', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $first = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $second = app(ResolveNhlUnit::class)->resolve('D', [1], 'TOR');
    $event = ($this->insertEvent)('goal', 30, ['scoring_player_id' => 1]);
    foreach ([$first, $second] as $unit) {
        $shift = ($this->insertUnitShift)($unit->id, $unit->unit_type);
        DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    }
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect((int) $row->gf)->toBe(1)->and((int) $row->individual_pts)->toBe(1)->and((float) $row->ipp)->toBe(1.0);
});

it('keeps an off-ice assist outside on-ice IPP participation', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shift = ($this->insertUnitShift)($unit->id, 'F');
    $onIce = ($this->insertEvent)('goal', 20, ['scoring_player_id' => 2]);
    DB::table('event_unit_shifts')->insert(['event_id' => $onIce, 'unit_shift_id' => $shift]);
    ($this->insertEvent)('goal', 80, ['scoring_player_id' => 2, 'assist1_player_id' => 1]);
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect((int) $row->gf)->toBe(1)->and((int) $row->individual_pts)->toBe(0)->and((float) $row->ipp)->toBe(0.0);
});

it('uses the linked unit strength for both point participation and goal counts', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('PP', [1], 'TOR');
    $shift = ($this->insertUnitShift)($unit->id, 'PP');
    $event = ($this->insertEvent)('goal', 30, ['strength' => null, 'scoring_player_id' => 1]);
    DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect($row->strength)->toBe('PP')->and((int) $row->individual_pts)->toBe(1)->and((int) $row->gf)->toBe(1);
});

it('does not give an opposing goal or shootout goal to on-ice point participation', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shift = ($this->insertUnitShift)($unit->id, 'F');
    foreach ([['event_owner_team_id' => 2], ['period_type' => 'SO']] as $overrides) {
        $event = ($this->insertEvent)('goal', 30, array_merge(['scoring_player_id' => 1], $overrides));
        DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    }
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect((int) $row->individual_pts)->toBe(0)->and((int) $row->gf)->toBe(0);
});

it('counts at most one point when a malformed goal repeats the same credited player', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
    $shift = ($this->insertUnitShift)($unit->id, 'F');
    $event = ($this->insertEvent)('goal', 30, ['scoring_player_id' => 2, 'assist1_player_id' => 1, 'assist2_player_id' => 1]);
    DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    app()->make(SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 1)->first();
    expect((int) $row->individual_a)->toBe(1)->and((int) $row->individual_pts)->toBe(1);
});

it('keeps player IPP identical across totals, per-game and per-sixty slices', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
        'player_id' => $player->id, 'nhl_player_id' => 1, 'strength' => 'EV', 'toi' => 2630, 'gf' => 3, 'individual_pts' => 2]);
    $query = app(NhlStrengthStatsQuery::class);
    foreach (['total', 'pgp', 'p60'] as $slice) {
        expect($query->players(['strength' => 'EV'], $slice)->first()->ipp)->toBe(0.6667);
    }
});

it('derives displayed IPP from EV counts while leaving other on-ice totals in their existing scope', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    foreach ([['strength' => 'EV', 'gf' => 2, 'individual_pts' => 1], ['strength' => 'PP', 'gf' => 2, 'individual_pts' => 2]] as $counts) {
        DB::table('nhl_player_game_strength_summaries')->insert(array_merge(['nhl_game_id' => 2026020001,
            'player_id' => $player->id, 'nhl_player_id' => 1], $counts));
    }
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1]]), [['key' => 'ipp']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBe(0.5)->and($row['gf'])->toBe(4)->and($row['individual_pts'])->toBe(3);
});

it('leaves displayed IPP unavailable without EV on-ice goals', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
        'player_id' => $player->id, 'nhl_player_id' => 1, 'strength' => 'PP', 'gf' => 2, 'individual_pts' => 1]);
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1]]), [['key' => 'ipp']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBeNull();
});

it('exposes inconsistent persisted IPP counts as unavailable instead of capping them', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => 2026020001,
        'player_id' => $player->id, 'nhl_player_id' => 1, 'strength' => 'EV', 'gf' => 3, 'individual_pts' => 4]);
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1]]), [['key' => 'ipp']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBeNull()
        ->and(app(NhlStrengthStatsQuery::class)->players(['strength' => 'EV'])->first()->ipp)->toBeNull();
});

it('changes the prepared cache revision only for reports that use IPP', function (): void {
    $report = Perspective::create(['name' => 'EV Points', 'slug' => 'ev-points', 'visibility' => 'public_guest',
        'settings' => ['columns' => [['key' => 'ipp']]]]);
    $builder = app(\App\Support\Stats\StatsPayloadBuilder::class);
    expect($builder->preparedKey($report, '20262027', 2))->toStartWith('nhl:stats:table:v2:');
    $report->settings = ['columns' => [['key' => 'pts']]];
    expect($builder->preparedKey($report, '20262027', 2))->toStartWith('nhl:stats:table:v1:');
});


it('keeps canonical EV IPP when a stored report has a legacy all-strength IPP formula', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(1);
    foreach ([['strength' => 'EV', 'gf' => 2, 'individual_pts' => 1], ['strength' => 'PP', 'gf' => 2, 'individual_pts' => 2]] as $counts) {
        DB::table('nhl_player_game_strength_summaries')->insert(array_merge(['nhl_game_id' => 2026020001,
            'player_id' => $player->id, 'nhl_player_id' => 1], $counts));
    }
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1]]), [['key' => 'ipp', 'formula' => 'individual_pts / gf']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBe(0.5);
});

it('does not substitute an existing numeric IPP when on-ice source data is missing', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(1);
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1, 'ipp' => 1.333]]), [['key' => 'ipp']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBeNull();
});


it('does not hide an inconsistent IPP game inside otherwise valid season totals', function (): void {
    ($this->insertGame)(2026020001);
    ($this->insertGame)(2026020002);
    $player = ($this->makePlayer)(1);
    foreach ([[2026020001, 3, 4], [2026020002, 4, 0]] as [$gameId, $gf, $points]) {
        DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $gameId,
            'player_id' => $player->id, 'nhl_player_id' => 1, 'strength' => 'EV', 'gf' => $gf, 'individual_pts' => $points]);
    }
    $row = app(\App\Support\Stats\StatsPayloadAssembler::class)->appendOnIceRows(
        collect([['nhl_player_id' => 1]]), [['key' => 'ipp']], ['season_id' => '20262027'],
    )->first();
    expect($row['ipp'])->toBeNull()
        ->and(app(NhlStrengthStatsQuery::class)->players(['strength' => 'EV'])->first()->ipp)->toBeNull();
});

describe('unit-shift import persistence', function (): void {
    beforeEach(function (): void {
        ($this->insertGame)();
        ($this->makePlayer)(1);
        $this->importUnit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
        $this->shiftIdentity = ['unit_id' => $this->importUnit->id, 'nhl_game_id' => 2026020001, 'start_game_seconds' => 0];
        $this->shiftValues = ['period' => 1, 'start_time' => '00:00', 'end_time' => '01:00',
            'end_game_seconds' => 60, 'seconds' => 60, 'team_id' => 1, 'team_abbrev' => 'TOR'];
    });

    it('creates an import shift and returns its persisted natural identity and timing', function (): void {
        $row = \App\Models\NhlUnitShift::upsertForImport($this->shiftIdentity, $this->shiftValues);
        $this->assertDatabaseHas('nhl_unit_shifts', [...$this->shiftIdentity, ...$this->shiftValues, 'id' => $row->id]);
        expect($row->exists)->toBeTrue()->and($row->created_at)->not->toBeNull()
            ->and($row->updated_at)->not->toBeNull();
    });

    it('updates a repeated import without replacing its ID creation time or unowned context', function (): void {
        $id = ($this->insertUnitShift)($this->importUnit->id, 'F', 0, 60,
            ['starting_zone' => 'O', 'is_faceoff' => true, 'created_at' => now()->subDay()]);
        $before = DB::table('nhl_unit_shifts')->find($id);
        $this->travel(5)->minutes();
        $row = \App\Models\NhlUnitShift::upsertForImport($this->shiftIdentity,
            [...$this->shiftValues, 'seconds' => 90, 'end_game_seconds' => 90, 'end_time' => '01:30']);
        $after = DB::table('nhl_unit_shifts')->find($id);
        expect($row->id)->toBe($id)->and($after->created_at)->toBe($before->created_at)
            ->and($after->updated_at)->not->toBe($before->updated_at)
            ->and($after->starting_zone)->toBe('O')->and((bool) $after->is_faceoff)->toBeTrue()
            ->and((int) $after->seconds)->toBe(90);
        $this->assertDatabaseCount('nhl_unit_shifts', 1);
    });

    it('keeps import shifts separate by game unit and start time', function (string $dimension): void {
        $first = \App\Models\NhlUnitShift::upsertForImport($this->shiftIdentity, $this->shiftValues);
        $identity = $this->shiftIdentity;
        if ($dimension === 'game') {
            ($this->insertGame)(2026020002);
            $identity['nhl_game_id'] = 2026020002;
        } elseif ($dimension === 'unit') {
            $identity['unit_id'] = app(ResolveNhlUnit::class)->resolve('D', [1], 'TOR')->id;
        } else {
            $identity['start_game_seconds'] = 30;
        }
        $next = \App\Models\NhlUnitShift::upsertForImport($identity, $this->shiftValues);
        expect($next->id)->not->toBe($first->id);
        $this->assertDatabaseCount('nhl_unit_shifts', 2);
        $this->assertDatabaseHas('nhl_unit_shifts', [...$this->shiftIdentity, 'id' => $first->id]);
        $this->assertDatabaseHas('nhl_unit_shifts', [...$identity, 'id' => $next->id]);
    })->with(['game', 'unit', 'start']);

    it('rolls back native shift inserts and corrections with the surrounding game transaction', function (): void {
        $id = ($this->insertUnitShift)($this->importUnit->id, 'F');
        $before = DB::table('nhl_unit_shifts')->find($id);
        expect(function (): void {
            DB::transaction(function (): void {
                \App\Models\NhlUnitShift::upsertForImport($this->shiftIdentity,
                    [...$this->shiftValues, 'seconds' => 90, 'end_game_seconds' => 90]);
                \App\Models\NhlUnitShift::upsertForImport([...$this->shiftIdentity, 'start_game_seconds' => 60], $this->shiftValues);
                throw new RuntimeException('Cancelled before game commit');
            });
        })->toThrow(RuntimeException::class, 'Cancelled before game commit');
        expect(DB::table('nhl_unit_shifts')->find($id))->toEqual($before);
        $this->assertDatabaseCount('nhl_unit_shifts', 1);
    });

    it('does not create nested transaction savepoints as imported shift volume grows', function (): void {
        // Establish an enclosing game transaction before recording persistence activity.
        DB::beginTransaction();
        Event::fake([\Illuminate\Database\Events\TransactionBeginning::class]);
        try {
            foreach (range(0, 99) as $start) {
                \App\Models\NhlUnitShift::upsertForImport([...$this->shiftIdentity, 'start_game_seconds' => $start], $this->shiftValues);
            }
            $this->assertDatabaseCount('nhl_unit_shifts', 100);
            Event::assertNotDispatched(\Illuminate\Database\Events\TransactionBeginning::class);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('nhl_unit_shifts', 0);
    });

    it('builds and repeats real shift windows without per-shift transaction growth', function (): void {
        DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'shift_number' => 1,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00', 'shift_start_seconds' => 0,
            'shift_end_seconds' => 60, 'team_abbrev' => 'TOR', 'team_name' => 'Toronto', 'first_name' => 'Test', 'last_name' => 'Player']);
        Event::fake([\Illuminate\Database\Events\TransactionBeginning::class]);
        $builder = app(\App\Services\MakeNhlGameShiftUnits::class);
        expect($builder->make(2026020001))->toBe(1);
        $first = DB::table('nhl_unit_shifts')->first();
        expect((int) $first->seconds)->toBe(60)->and((int) $first->start_game_seconds)->toBe(0)
            ->and((int) $first->end_game_seconds)->toBe(60);
        expect($builder->make(2026020001))->toBe(1);
        $this->assertDatabaseCount('nhl_unit_shifts', 1);
        expect(DB::table('nhl_unit_shifts')->first()->id)->toBe($first->id);
        Event::assertNotDispatched(\Illuminate\Database\Events\TransactionBeginning::class);
    });
});

describe('derived on-ice rebuild service', function (): void {
    beforeEach(function (): void {
        ($this->insertGame)();
        ($this->makePlayer)(1);
        $this->rebuildUnit = app(ResolveNhlUnit::class)->resolve('F', [1], 'TOR');
        $this->oldRebuildShift = ($this->insertUnitShift)($this->rebuildUnit->id, 'F');
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'nhl_team_id' => 1]);
        $this->rawRebuildEvent = ($this->insertEvent)('goal', 30, ['scoring_player_id' => 1]);
        DB::table('nhl_shifts')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 1, 'shift_number' => 1,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '01:00', 'shift_start_seconds' => 0,
            'shift_end_seconds' => 60, 'team_abbrev' => 'TOR', 'team_name' => 'Toronto', 'first_name' => 'Test', 'last_name' => 'Player']);
        $this->rebuildSteps = [];
        $this->mockRebuildStages = function (bool $failValidation = false): void {
            $make = Mockery::mock(\App\Services\MakeNhlGameShiftUnits::class);
            $make->shouldReceive('make')->once()->with(2026020001)->andReturnUsing(function (): int {
                $this->rebuildSteps[] = 'units';
                expect(DB::table('nhl_unit_shifts')->where('id', $this->oldRebuildShift)->exists())->toBeFalse();
                ($this->insertUnitShift)($this->rebuildUnit->id, 'F');
                return 1;
            });
            $this->app->bind(\App\Services\MakeNhlGameShiftUnits::class, fn () => $make);
            $connect = Mockery::mock(\App\Services\ConnectEventsToUnitShifts::class);
            $connect->shouldReceive('connect')->once()->andReturnUsing(function (): int { $this->rebuildSteps[] = 'connect'; return 1; });
            $this->app->bind(\App\Services\ConnectEventsToUnitShifts::class, fn () => $connect);
            $verify = Mockery::mock(\App\Services\VerifyNhlHtmlPlayByPlay::class);
            $verify->shouldReceive('verify')->once()->with(2026020001)->andReturnUsing(function (): int { $this->rebuildSteps[] = 'verify'; return 1; });
            $this->app->bind(\App\Services\VerifyNhlHtmlPlayByPlay::class, fn () => $verify);
            $sum = Mockery::mock(SumNhlGameUnits::class);
            $sum->shouldReceive('sum')->once()->andReturnUsing(function (): int { $this->rebuildSteps[] = 'summaries'; return 5; });
            $this->app->bind(SumNhlGameUnits::class, fn () => $sum);
            $validate = Mockery::mock(\App\Services\ValidateNhlGameSummary::class);
            $validate->shouldReceive('validate')->once()->with(2026020001)->andReturnUsing(function () use ($failValidation) {
                $this->rebuildSteps[] = 'validate';
                return new \App\Models\NhlGameValidation(['status' => $failValidation ? 'failed' : 'approved', 'mismatch_count' => $failValidation ? 1 : 0]);
            });
            $this->app->bind(\App\Services\ValidateNhlGameSummary::class, fn () => $validate);
        };
    });

    it('runs the five canonical derived transformations in order while preserving source rows', function (): void {
        ($this->mockRebuildStages)();
        expect(app(\App\Services\NhlGameImportRebuilder::class)->rebuildOnIce(2026020001))->toBe(5)
            ->and($this->rebuildSteps)->toBe(['units', 'connect', 'verify', 'summaries', 'validate']);
        expect(DB::table('play_by_plays')->where('id', $this->rawRebuildEvent)->exists())->toBeTrue()
            ->and(DB::table('nhl_shifts')->where('nhl_game_id', 2026020001)->count())->toBe(1)
            ->and(DB::table('nhl_boxscores')->where('nhl_game_id', 2026020001)->count())->toBe(1);
    });

    it('rolls back derived cleanup and replacements if validation fails', function (): void {
        ($this->mockRebuildStages)(true);
        expect(fn () => app(\App\Services\NhlGameImportRebuilder::class)->rebuildOnIce(2026020001))
            ->toThrow(\App\Exceptions\NhlGameSummaryValidationFailed::class);
        expect(DB::table('nhl_unit_shifts')->where('id', $this->oldRebuildShift)->exists())->toBeTrue();
    });

    it('rejects missing stored shifts before deleting existing derived data', function (): void {
        DB::table('nhl_shifts')->where('nhl_game_id', 2026020001)->delete();
        expect(fn () => app(\App\Services\NhlGameImportRebuilder::class)->rebuildOnIce(2026020001))->toThrow(DomainException::class);
        expect(DB::table('nhl_unit_shifts')->where('id', $this->oldRebuildShift)->exists())->toBeTrue();
    });
});


it('does not rewrite an unchanged goalie shutout or boxscore summary during repeated refreshes', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(31, 'Stable Goalie')->update(['position' => 'G', 'pos_type' => 'G']);
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 31,
        'nhl_team_id' => 1, 'so' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $response = ['id' => 2026020001, 'gameState' => 'OFF',
        'homeTeam' => ['id' => 1, 'abbrev' => 'TOR', 'score' => 3],
        'awayTeam' => ['id' => 2, 'abbrev' => 'MTL', 'score' => 0],
        'playerByGameStats' => ['homeTeam' => ['goalies' => [[
            'playerId' => 31, 'position' => 'G', 'toi' => '60:00', 'starter' => true,
            'shotsAgainst' => 30, 'saves' => 30, 'goalsAgainst' => 0,
            'evenStrengthShotsAgainst' => '25/25', 'powerPlayShotsAgainst' => '5/5',
        ]]], 'awayTeam' => []]];
    $rail = Mockery::mock(\App\Services\NhlRightRailService::class);
    $rail->shouldReceive('payload')->andReturnNull();
    app()->instance(\App\Services\NhlRightRailService::class, $rail);
    $page = Mockery::mock(\App\Services\NhlPublicGamePage::class);
    $page->shouldReceive('refreshAfterCommit')->times(3)->with(2026020001);
    app()->instance(\App\Services\NhlPublicGamePage::class, $page);
    $service = Mockery::mock(ImportNhlBoxscore::class)->makePartial();
    $service->shouldReceive('getAPIData')->times(3)->andReturnUsing(function () use (&$response): array { return $response; });
    $service->import(2026020001);
    $first = DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->first();
    expect((int) $first->so)->toBe(1);
    $this->travel(5)->minutes();
    $service->import(2026020001);
    $unchanged = DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->first();
    expect($unchanged->updated_at)->toBe($first->updated_at)->and((int) $unchanged->so)->toBe(1);
    $response['playerByGameStats']['homeTeam']['goalies'][0]['goalsAgainst'] = 1;
    $response['playerByGameStats']['homeTeam']['goalies'][0]['saves'] = 29;
    $response['awayTeam']['score'] = 1;
    $this->travel(5)->minutes();
    $service->import(2026020001);
    $corrected = DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->first();
    expect((int) $corrected->so)->toBe(0)->and((int) $corrected->ga)->toBe(1)
        ->and($corrected->updated_at)->not->toBe($first->updated_at);
});

it('writes goalie decisions only when their stored values change', function (): void {
    ($this->insertGame)();
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => 2026020001, 'nhl_player_id' => 31,
        'nhl_team_id' => 1, 'goalie_started' => true, 'goalie_decision' => 'W', 'updated_at' => now()->subHour()]);
    $response = ['homeTeam' => ['id' => 1, 'score' => 3], 'awayTeam' => ['id' => 2, 'score' => 1],
        'playerByGameStats' => ['homeTeam' => ['goalies' => [[
            'playerId' => 31, 'toi' => '60:00', 'starter' => true,
        ]]]]];
    $service = Mockery::mock(ImportNhlBoxscore::class)->makePartial();
    $service->shouldReceive('getAPIData')->andReturnUsing(function () use (&$response): array { return $response; });
    $old = DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->value('updated_at');
    expect($service->refreshGoalieDecisions(2026020001))->toBe(0)
        ->and(DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->value('updated_at'))->toBe($old);
    $response['awayTeam']['score'] = 4;
    expect($service->refreshGoalieDecisions(2026020001))->toBe(1)
        ->and(DB::table('nhl_game_summaries')->where('nhl_player_id', 31)->value('goalie_decision'))->toBe('L');
    expect($service->refreshGoalieDecisions(2026020001))->toBe(0);
});


it('keeps goalie replacement separate from numerical manpower evidence', function (): void {
    $importer = app(\App\Services\ImportNHLPlayByPlay::class);
    foreach (['0550', '1551'] as $code) {
        expect($importer->determineStrength($code, 1, 1, 2))->toBe('EV')
            ->and($importer->determineStrength($code, 2, 1, 2))->toBe('EV');
    }
    expect($importer->determineStrength('1550', 1, 1, 2))->toBe('PK')
        ->and($importer->determineStrength('1550', 2, 1, 2))->toBe('PP')
        ->and($importer->determineStrength('0551', 1, 1, 2))->toBe('PP');
});

it('classifies six versus five empty net skaters as EV', function (): void {
    $importer = app(\App\Services\ImportNHLPlayByPlay::class);
    expect($importer->determineStrength('0651', 2, 1, 2))->toBe('EV')
        ->and($importer->determineStrength('1560', 1, 1, 2))->toBe('EV');
});

it('classifies actual five versus four special teams inversely for each team', function (): void {
    $importer = app(\App\Services\ImportNHLPlayByPlay::class);
    expect($importer->determineStrength('1541', 1, 1, 2))->toBe('PK')
        ->and($importer->determineStrength('1541', 2, 1, 2))->toBe('PP')
        ->and($importer->determineStrength('1451', 1, 1, 2))->toBe('PP');
});

it('retains power play manpower when the advantaged team pulls its goalie', function (): void {
    $importer = app(\App\Services\ImportNHLPlayByPlay::class);
    expect($importer->determineStrength('0641', 2, 1, 2))->toBe('PP')
        ->and($importer->determineStrength('1460', 1, 1, 2))->toBe('PP');
});

it('rejects malformed manpower and unrelated owner identities conservatively', function (): void {
    $importer = app(\App\Services\ImportNHLPlayByPlay::class);
    foreach ([null, '', 'abcd', '154', '15410', '9999'] as $code) {
        expect($importer->determineStrength($code, 1, 1, 2))->toBe('EV');
    }
    expect($importer->determineStrength('1451', 3, 1, 2))->toBe('EV');
});

it('splits one continuous goalie unit across EV PP and PK without changing total ice time', function (): void {
    ($this->insertGame)();
    $goalie = ($this->makePlayer)(301, 'Test Goalie');
    $goalie->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302, 'Test Forward');
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pp = app(ResolveNhlUnit::class)->resolve('PP', [302], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    ($this->insertUnitShift)($g->id, 'G', 0, 180);
    ($this->insertUnitShift)($pp->id, 'PP', 30, 60);
    ($this->insertUnitShift)($pk->id, 'PK', 90, 150);
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $rows = DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->pluck('toi', 'strength');
    expect((int) $rows['EV'])->toBe(90)->and((int) $rows['PP'])->toBe(30)->and((int) $rows['PK'])->toBe(60)
        ->and($rows->sum())->toBe(180);
});

it('assigns goalie linked shots and goals to the same exposure intervals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Test Goalie')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 0, 180);
    ($this->insertUnitShift)($pk->id, 'PK', 30, 90);
    foreach ([['shot-on-goal', 10], ['shot-on-goal', 30], ['goal', 60], ['shot-on-goal', 90]] as [$type, $time]) {
        $event = ($this->insertEvent)($type, $time, ['event_owner_team_id' => 2, 'shot_type' => 'wrist']);
        DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    }
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'toi' => 60, 'sa' => 2, 'ga' => 1]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'toi' => 120, 'sa' => 2, 'ga' => 0]);
});

it('preserves a one second goalie interval', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Brief Goalie')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    ($this->insertUnitShift)($g->id, 'G', 100, 101);
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'toi' => 1]);
});

it('keeps a penalty ending goal and the next same clock faceoff in their separate goalie strengths', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Boundary Goalie')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302, 'Boundary Skater');
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $ev = app(ResolveNhlUnit::class)->resolve('F', [302], 'TOR');
    $goalieShift = ($this->insertUnitShift)($g->id, 'G', 0, 180);
    ($this->insertUnitShift)($ev->id, 'F', 0, 30);
    $pkShift = ($this->insertUnitShift)($pk->id, 'PK', 30, 90);
    ($this->insertUnitShift)($ev->id, 'F', 90, 180);
    $goal = ($this->insertEvent)('goal', 90, ['event_owner_team_id' => 2, 'strength' => 'PP', 'shot_type' => 'wrist', 'situation_code' => '1541']);
    $faceoff = ($this->insertEvent)('faceoff', 90, ['strength' => 'EV', 'fo_winning_player_id' => 302, 'situation_code' => '1551']);
    DB::table('event_unit_shifts')->insert([['event_id' => $goal, 'unit_shift_id' => $goalieShift],
        ['event_id' => $goal, 'unit_shift_id' => $pkShift], ['event_id' => $faceoff, 'unit_shift_id' => $goalieShift]]);
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'ga' => 1, 'toi' => 60]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'ga' => 0, 'fow' => 1, 'toi' => 120]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 302, 'strength' => 'PK', 'ga' => 1]);
});

it('counts a goalie goal once at an internal same strength fragment boundary', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Boundary Goalie')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $goalieShift = ($this->insertUnitShift)($g->id, 'G', 0, 180);
    ($this->insertUnitShift)($pk->id, 'PK', 30, 60);
    ($this->insertUnitShift)($pk->id, 'PK', 60, 90);
    $goal = ($this->insertEvent)('goal', 60, ['event_owner_team_id' => 2, 'strength' => 'PP', 'shot_type' => 'wrist']);
    DB::table('event_unit_shifts')->insert(['event_id' => $goal, 'unit_shift_id' => $goalieShift]);
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'ga' => 1]);
    expect((int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->sum('ga'))->toBe(1);
});

it('records a boundary penalty before its subsequent penalty kill exposure', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Boundary Goalie')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $ev = app(ResolveNhlUnit::class)->resolve('F', [302], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 0, 180);
    ($this->insertUnitShift)($ev->id, 'F', 0, 30);
    ($this->insertUnitShift)($pk->id, 'PK', 30, 90);
    $penalty = ($this->insertEvent)('penalty', 30, ['strength' => 'EV', 'duration' => 2, 'situation_code' => '1551']);
    DB::table('event_unit_shifts')->insert(['event_id' => $penalty, 'unit_shift_id' => $shift]);
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'pim_f' => 2]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'pim_f' => 0]);
});

it('removes superseded strength keys only for the recalculated game', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301);
    $unit = app(ResolveNhlUnit::class)->resolve('F', [301], 'TOR');
    ($this->insertUnitShift)($unit->id, 'F');
    $service = new SumNhlGameStrengthUnits(2026020001);
    $service->sum();
    DB::table('nhl_units')->where('id', $unit->id)->update(['unit_type' => 'PP']);
    $service->sum();
    $this->assertDatabaseMissing('nhl_unit_game_strength_summaries', ['nhl_game_id' => 2026020001, 'unit_id' => $unit->id, 'strength' => 'EV']);
    $this->assertDatabaseMissing('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 301, 'strength' => 'EV']);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 301, 'strength' => 'PP', 'toi' => 60]);
});

it('counts a linked second period horn shot in both goalie summary paths', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Jonathan Quick')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 1868, 2400, ['period' => 2]);
    ($this->insertUnitShift)($g->id, 'G', 2400, 3600, ['period' => 3]);
    $event = ($this->insertEvent)('shot-on-goal', 2400, ['nhl_event_id' => '685', 'period' => 2,
        'time_in_period' => '20:00', 'time_remaining' => '00:00', 'event_owner_team_id' => 2]);
    DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    (new SumNhlGameUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_unit_game_summaries', ['unit_id' => $g->id, 'sa' => 1, 'sata' => 1, 'fa' => 1]);
    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $g->id, 'strength' => 'EV', 'sa' => 1, 'sata' => 1, 'fa' => 1]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'sa' => 1]);
    expect((int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->sum('toi'))->toBe(1732);
});

it('keeps a horn shot in the outgoing strength fragment without double counting on repeat', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301)->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 1200, 2400, ['period' => 2]);
    ($this->insertUnitShift)($g->id, 'G', 2400, 3600, ['period' => 3]);
    ($this->insertUnitShift)($pk->id, 'PK', 2300, 2400, ['period' => 2]);
    $event = ($this->insertEvent)('shot-on-goal', 2400, ['period' => 2, 'event_owner_team_id' => 2, 'strength' => 'PP']);
    DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    $service = new SumNhlGameStrengthUnits(2026020001);
    $service->sum();
    $service->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'sa' => 1, 'toi' => 100]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'sa' => 0]);
    expect((int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->sum('sa'))->toBe(1);
});

it('uses the same period ending second in the PHP audit normalizer', function (): void {
    $event = (object) ['type_desc_key' => 'shot-on-goal', 'seconds_in_game' => 2400, 'period' => 2];
    $unit = (object) ['unit_type' => 'G', 'period' => 2, 'start_game_seconds' => 1200, 'end_game_seconds' => 2400];
    expect((new \App\Services\NhlPbpEventNormalizer())->exposureSecond($event, $unit, []))->toBe(2399);
});

it('does not move ordinary nonhorn shots or cross period attempts into prior goalie exposure', function (array $event, array $unit): void {
    $play = (object) [...['type_desc_key' => 'shot-on-goal', 'period' => 2, 'seconds_in_game' => 2400], ...$event];
    $shift = (object) [...['unit_type' => 'G', 'period' => 2, 'start_game_seconds' => 1200, 'end_game_seconds' => 2400], ...$unit];
    expect((new \App\Services\NhlPbpEventNormalizer())->exposureSecond($play, $shift, []))->toBe((int) $play->seconds_in_game);
})->with([
    'interior shot' => [['seconds_in_game' => 2300], []],
    'midperiod replacement' => [['seconds_in_game' => 2300], ['end_game_seconds' => 2300]],
    'different period' => [[], ['period' => 1]],
    'shootout' => [['period_type' => 'SO'], []],
    'faceoff' => [['type_desc_key' => 'faceoff'], []],
]);

it('retains the shot before a midperiod goalie pull in all strength and PK summaries', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301, 'Sergei Bobrovsky')->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    ($this->makePlayer)(302);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $pk = app(ResolveNhlUnit::class)->resolve('PK', [302], 'TOR');
    $f = app(ResolveNhlUnit::class)->resolve('F', [302], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 2400, 3514, ['period' => 3]);
    ($this->insertUnitShift)($g->id, 'G', 3533, 3552, ['period' => 3]);
    ($this->insertUnitShift)($f->id, 'F', 2400, 3469, ['period' => 3]);
    $pkShift = ($this->insertUnitShift)($pk->id, 'PK', 3469, 3514, ['period' => 3]);
    ($this->insertUnitShift)($f->id, 'F', 3514, 3600, ['period' => 3]);
    $event = ($this->insertEvent)('shot-on-goal', 3514, ['nhl_event_id' => '907', 'period' => 3,
        'situation_code' => '1541', 'strength' => 'PK', 'sort_order' => 846, 'time_remaining' => '01:26']);
    DB::table('event_unit_shifts')->insert([['event_id' => $event, 'unit_shift_id' => $shift],
        ['event_id' => $event, 'unit_shift_id' => $pkShift]]);
    $service = new SumNhlGameUnits(2026020001);
    $service->sum();
    $service->sum();
    $this->assertDatabaseHas('nhl_unit_game_summaries', ['unit_id' => $g->id, 'sf' => 1, 'satf' => 1, 'ff' => 1, 'toi' => 1133]);
    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $g->id, 'strength' => 'PK', 'sf' => 1, 'satf' => 1, 'ff' => 1]);
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'PK', 'sf' => 1]);
    expect((int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->sum('sf'))->toBe(1)
        ->and((int) DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 301)->sum('toi'))->toBe(1133);
});

it('also retains a shot against an ending goalie while excluding the subsequent faceoff', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(301)->update(['is_goalie' => true, 'pos_type' => 'G', 'position' => 'G']);
    $g = app(ResolveNhlUnit::class)->resolve('G', [301], 'TOR');
    $shift = ($this->insertUnitShift)($g->id, 'G', 2400, 3514, ['period' => 3]);
    ($this->insertUnitShift)($g->id, 'G', 3533, 3600, ['period' => 3]);
    foreach ([['shot-on-goal', '1551', 846], ['faceoff', '1550', 850]] as [$type, $code, $order]) {
        $event = ($this->insertEvent)($type, 3514, ['period' => 3, 'event_owner_team_id' => $type === 'faceoff' ? 1 : 2,
            'situation_code' => $code, 'sort_order' => $order, 'fo_winning_player_id' => $type === 'faceoff' ? 302 : null]);
        DB::table('event_unit_shifts')->insert(['event_id' => $event, 'unit_shift_id' => $shift]);
    }
    (new SumNhlGameStrengthUnits(2026020001))->sum();
    $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_player_id' => 301, 'strength' => 'EV', 'sa' => 1, 'fow' => 0]);
});

it('uses source goalie presence at pull boundaries independently of team strength', function (string $code, int $team): void {
    $event = (object) ['type_desc_key' => 'shot-on-goal', 'seconds_in_game' => 3514, 'period' => 3,
        'situation_code' => $code, 'strength' => 'PK'];
    $unit = (object) ['unit_type' => 'G', 'period' => 3, 'team_id' => $team,
        'start_game_seconds' => 2400, 'end_game_seconds' => 3514];
    expect((new \App\Services\NhlPbpEventNormalizer())->exposureSecond($event, $unit, [], 1, 2))->toBe(3513);
})->with(['home goalie' => ['1541', 1], 'away goalie' => ['1451', 2]]);

it('does not extend a goalie endpoint without matching source presence', function (array $event, array $unit): void {
    $play = (object) [...['type_desc_key' => 'shot-on-goal', 'period' => 3, 'seconds_in_game' => 3514,
        'situation_code' => '1541'], ...$event];
    $shift = (object) [...['unit_type' => 'G', 'period' => 3, 'team_id' => 1,
        'start_game_seconds' => 2400, 'end_game_seconds' => 3514], ...$unit];
    expect((new \App\Services\NhlPbpEventNormalizer())->exposureSecond($play, $shift, [], 1, 2))->toBe(3514);
})->with([
    'home net empty' => [['situation_code' => '1550'], []],
    'away net empty' => [['situation_code' => '0551'], ['team_id' => 2]],
    'missing code' => [['situation_code' => null], []],
    'invalid code' => [['situation_code' => 'hello'], []],
    'wrong period' => [[], ['period' => 2]],
    'unknown team' => [[], ['team_id' => 99]],
    'faceoff after pull' => [['type_desc_key' => 'faceoff'], []],
    'shootout' => [['period_type' => 'SO'], []],
    'zero exposure' => [[], ['start_game_seconds' => 3514]],
]);


it('keeps SQL and PHP goalie exposure decisions aligned at an internal shot boundary', function (array $eventChanges, array $goalieChanges, bool $conflict, int $expected): void {
    $normalizer = new \App\Services\NhlPbpEventNormalizer();
    $event = (object) [...['id' => 901, 'nhl_game_id' => 2026020001, 'seconds_in_game' => 90, 'period' => 1,
        'period_type' => 'REG', 'type_desc_key' => 'shot-on-goal', 'strength' => 'EV',
        'event_owner_team_id' => 1, 'situation_code' => '1551', 'time_remaining' => '18:30',
        'shot_type' => null, 'hitting_player_id' => null, 'hittee_player_id' => null, 'metadata' => '{}'], ...$eventChanges];
    $goalie = (object) [...['unit_type' => 'G', 'team_id' => 1, 'period' => 1,
        'start_game_seconds' => 0, 'end_game_seconds' => 1200], ...$goalieChanges];
    $units = [(object) ['unit_type' => 'F', 'team_id' => 1, 'start_game_seconds' => 0, 'end_game_seconds' => 90],
        (object) ['unit_type' => 'PK', 'team_id' => 1, 'start_game_seconds' => 90, 'end_game_seconds' => 1200]];
    if ($conflict) {
        $units[] = (object) ['unit_type' => 'PP', 'team_id' => 1, 'start_game_seconds' => 0, 'end_game_seconds' => 90];
    }
    $unitRows = $shiftRows = $bindings = [];
    foreach ($units as $index => $unit) {
        $unitRows[] = 'SELECT ? AS id, ? AS unit_type';
        array_push($bindings, $index + 1, $unit->unit_type);
    }
    foreach ($units as $index => $unit) {
        $shiftRows[] = 'SELECT ? AS unit_id, ? AS nhl_game_id, ? AS team_id, ? AS start_game_seconds, ? AS end_game_seconds';
        array_push($bindings, $index + 1, $event->nhl_game_id, $unit->team_id, $unit->start_game_seconds, $unit->end_game_seconds);
    }
    $eventColumns = array_keys((array) $event);
    $eventSql = implode(', ', array_map(fn ($name) => '? AS '.$name, $eventColumns));
    $sql = 'WITH nhl_units AS ('.implode(' UNION ALL ', $unitRows).'), nhl_unit_shifts AS ('
        .implode(' UNION ALL ', $shiftRows).'), p AS (SELECT '.$eventSql.'), us AS (SELECT ? AS team_id, ? AS period, '
        .'? AS original_start_game_seconds, ? AS original_end_game_seconds, ? AS before_strength, ? AS current_strength, '
        .'1 AS home_team_id, 2 AS away_team_id), '
        ."u AS (SELECT 'G' AS unit_type) SELECT EXPRESSION AS second FROM p CROSS JOIN us CROSS JOIN u";
    array_push($bindings, ...[...array_values((array) $event), $goalie->team_id, $goalie->period,
        $goalie->start_game_seconds, $goalie->end_game_seconds,
        $normalizer->teamStrengthAt($units, $goalie->team_id, $event->seconds_in_game - 1),
        $normalizer->teamStrengthAt($units, $goalie->team_id, $event->seconds_in_game)]);
    expect($normalizer->exposureSecond($event, $goalie, $units, 1, 2))->toBe($expected);
    foreach ([$normalizer->exposureSecondSql(), $normalizer->exposureSecondSql('us.before_strength', 'us.current_strength')] as $expression) {
        expect((int) DB::selectOne(str_replace('EXPRESSION', $expression, $sql), $bindings)->second)->toBe($expected);
    }
})->with([
    'named regulation horn hit' => [['type_desc_key' => 'hit', 'period' => 3, 'seconds_in_game' => 3600,
        'time_remaining' => '00:00', 'hitting_player_id' => 8478366, 'hittee_player_id' => 8481581],
        ['period' => 3, 'end_game_seconds' => 3600], false, 3599],
    'shot before penalty' => [[], [], false, 89],
    'miss before penalty' => [['type_desc_key' => 'missed-shot'], [], false, 89],
    'block before penalty' => [['type_desc_key' => 'blocked-shot'], [], false, 89],
    'following PK shot' => [['strength' => 'PK', 'situation_code' => '1541'], [], false, 90],
    'faceoff uses current exposure' => [['type_desc_key' => 'faceoff'], [], false, 90],
    'proved expiry faceoff uses preceding exposure' => [['type_desc_key' => 'faceoff', 'metadata' => json_encode([
        'penalty_state' => ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
            'expiry_endpoint' => ['event_id' => 901, 'scheduled_expiry_second' => 90, 'confirmation_event_id' => 902]],
    ])], [], false, 89],
    'foreign endpoint proof cannot change faceoff' => [['type_desc_key' => 'faceoff', 'metadata' => json_encode([
        'penalty_state' => ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
            'expiry_endpoint' => ['event_id' => 999, 'scheduled_expiry_second' => 90, 'confirmation_event_id' => 902]],
    ])], [], false, 90],

    'wrong period' => [[], ['period' => 2], false, 90],
    'incoming goalie' => [[], ['start_game_seconds' => 90], false, 90],
    'unknown owner' => [['event_owner_team_id' => null], [], false, 90],
    'unknown strength' => [['strength' => null], [], false, 90],
    'conflicting skater exposure' => [[], [], true, 90],
    'ordinary interior event' => [['seconds_in_game' => 89], [], false, 89],
    'shootout excluded' => [['period_type' => 'SO'], [], false, 90],
]);

describe('reused event exposure during strength summarization', function (): void {
    beforeEach(function (): void {
        Http::preventStrayRequests();
        \Illuminate\Support\Facades\Bus::fake();
        ($this->insertGame)();
        $this->exposureSkater = Player::withoutEvents(fn () => ($this->makePlayer)(501));
        $this->exposureGoalie = Player::withoutEvents(fn () => ($this->makePlayer)(502));
        $this->exposureEv = app(ResolveNhlUnit::class)->resolve('F', [501], 'TOR');
        $this->exposurePp = app(ResolveNhlUnit::class)->resolve('PP', [501], 'TOR');
        $this->exposureG = app(ResolveNhlUnit::class)->resolve('G', [502], 'TOR');
        $this->exposureFirst = ($this->insertUnitShift)($this->exposureEv->id, 'F', 0, 60);
        $this->exposurePower = ($this->insertUnitShift)($this->exposurePp->id, 'PP', 60, 90);
        $this->exposureAfter = ($this->insertUnitShift)($this->exposureEv->id, 'F', 90, 120);
        $this->exposureGoalieShift = ($this->insertUnitShift)($this->exposureG->id, 'G', 0, 120);
        $this->exposureShot = ($this->insertEvent)('shot-on-goal', 30, ['situation_code' => '1551']);
        $this->exposureGoal = ($this->insertEvent)('goal', 90, ['strength' => 'PP', 'situation_code' => '1451',
            'shot_type' => 'wrist', 'scoring_player_id' => 501]);
        $this->exposureFaceoff = ($this->insertEvent)('faceoff', 90, ['situation_code' => '1551',
            'fo_winning_player_id' => 501, 'fo_losing_player_id' => 601]);
        foreach ([[$this->exposureShot, $this->exposureFirst], [$this->exposureGoal, $this->exposurePower],
            [$this->exposureFaceoff, $this->exposureAfter]] as [$event, $shift]) {
            DB::table('event_unit_shifts')->insert([['event_id' => $event, 'unit_shift_id' => $shift],
                ['event_id' => $event, 'unit_shift_id' => $this->exposureGoalieShift]]);
        }
        $this->exposureNormalizer = new class extends \App\Services\NhlPbpEventNormalizer
        {
            public int $builds = 0;

            /** Observe policy preparation without changing its expression or timing semantics. */
            public function exposureSecondSql(?string $beforeStrengthSql = null, ?string $currentStrengthSql = null): string
            {
                $this->builds++;

                return parent::exposureSecondSql($beforeStrengthSql, $currentStrengthSql);
            }
        };
        $this->exposureSummary = new SumNhlGameStrengthUnits(2026020001, $this->exposureNormalizer);
        $this->exposureUnitRow = fn (int $unit, string $strength) => DB::table('nhl_unit_game_strength_summaries')
            ->where('nhl_game_id', 2026020001)->where('unit_id', $unit)->where('strength', $strength)->first();
    });

    it('prepares event exposure once for both unit totals and player scoring participation', function (): void {
        $this->exposureSummary->sum();
        expect($this->exposureNormalizer->builds)->toBe(1);
        $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001,
            'nhl_player_id' => 501, 'strength' => 'PP', 'gf' => 1, 'individual_g' => 1, 'individual_pts' => 1, 'ipp' => 1]);
    });

    it('preserves the goalies split exposure and exact-boundary event populations', function (): void {
        $this->exposureSummary->sum();
        $ev = ($this->exposureUnitRow)($this->exposureG->id, 'EV');
        $pp = ($this->exposureUnitRow)($this->exposureG->id, 'PP');
        expect((int) $ev->toi)->toBe(90)->and((int) $pp->toi)->toBe(30)
            ->and((int) $ev->sf)->toBe(1)->and((int) $pp->sf)->toBe(1)
            ->and((int) $ev->gf)->toBe(0)->and((int) $pp->gf)->toBe(1)
            ->and((int) $ev->fow)->toBe(1)->and((int) $pp->fow)->toBe(0);
    });

    it('preserves skater goals and IPP without counting a split goalie fragment twice', function (): void {
        $this->exposureSummary->sum();
        $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001,
            'nhl_player_id' => 502, 'strength' => 'PP', 'gf' => 1, 'individual_pts' => 0, 'ipp' => 0]);
        expect((int) ($this->exposureUnitRow)($this->exposurePp->id, 'PP')->gf)->toBe(1)
            ->and((int) ($this->exposureUnitRow)($this->exposureEv->id, 'EV')->gf)->toBe(0);
    });

    it('rebuilds invocation-local exposure after sources change on the same service instance', function (): void {
        $this->exposureSummary->sum();
        DB::table('play_by_plays')->where('id', $this->exposureGoal)->update([
            'seconds_in_game' => 91, 'strength' => 'EV', 'situation_code' => '1551']);
        DB::table('event_unit_shifts')->where('event_id', $this->exposureGoal)->delete();
        DB::table('event_unit_shifts')->insert([
            ['event_id' => $this->exposureGoal, 'unit_shift_id' => $this->exposureAfter],
            ['event_id' => $this->exposureGoal, 'unit_shift_id' => $this->exposureGoalieShift],
        ]);
        $this->exposureSummary->sum();
        expect($this->exposureNormalizer->builds)->toBe(2)
            ->and((int) ($this->exposureUnitRow)($this->exposureG->id, 'EV')->gf)->toBe(1)
            ->and((int) ($this->exposureUnitRow)($this->exposureG->id, 'PP')->gf)->toBe(0);
        $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001,
            'nhl_player_id' => 501, 'strength' => 'EV', 'individual_g' => 1, 'gf' => 1]);
    });

    it('retains identical saved summaries across repeated unchanged invocations', function (): void {
        $this->exposureSummary->sum();
        $units = DB::table('nhl_unit_game_strength_summaries')->orderBy('id')->get()->toArray();
        $players = DB::table('nhl_player_game_strength_summaries')->orderBy('id')->get()->toArray();
        $this->exposureSummary->sum();
        expect(DB::table('nhl_unit_game_strength_summaries')->orderBy('id')->get()->toArray())->toEqual($units)
            ->and(DB::table('nhl_player_game_strength_summaries')->orderBy('id')->get()->toArray())->toEqual($players)
            ->and($this->exposureNormalizer->builds)->toBe(2);
    });

    it('retains exposure and zero event totals when the linked event population is empty', function (): void {
        DB::table('event_unit_shifts')->delete();
        $this->exposureSummary->sum();
        expect((int) ($this->exposureUnitRow)($this->exposureG->id, 'EV')->toi)->toBe(90)
            ->and((int) ($this->exposureUnitRow)($this->exposureG->id, 'PP')->toi)->toBe(30)
            ->and((int) ($this->exposureUnitRow)($this->exposureG->id, 'PP')->gf)->toBe(0)
            ->and((int) ($this->exposureUnitRow)($this->exposureG->id, 'EV')->sf)->toBe(0);
    });

    it('does not revive withdrawn goal participation through a reused exposure relation', function (): void {
        DB::table('play_by_plays')->where('id', $this->exposureGoal)->update(['withdrawn_at' => now()]);
        $this->exposureSummary->sum();
        expect((int) ($this->exposureUnitRow)($this->exposureG->id, 'PP')->gf)->toBe(0);
        $this->assertDatabaseHas('nhl_player_game_strength_summaries', ['nhl_game_id' => 2026020001,
            'nhl_player_id' => 501, 'strength' => 'PP', 'gf' => 0, 'individual_pts' => 0]);
    });

    it('does not store event exposure in a persistent table or another games summaries', function (): void {
        ($this->insertGame)(2026020002);
        $this->exposureSummary->sum();
        expect(DB::table('nhl_unit_game_strength_summaries')->where('nhl_game_id', 2026020002)->count())->toBe(0)
            ->and(DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', 2026020002)->count())->toBe(0)
            ->and(DB::table('event_unit_shifts')->count())->toBe(6);
    });

    it('keeps an unavailable event clock null rather than turning it into goalie exposure at zero', function (): void {
        DB::table('play_by_plays')->where('id', $this->exposureShot)->update(['seconds_in_game' => null]);
        $this->exposureSummary->sum();
        expect((int) ($this->exposureUnitRow)($this->exposureG->id, 'EV')->sf)->toBe(0)
            ->and((int) ($this->exposureUnitRow)($this->exposureEv->id, 'EV')->sf)->toBe(1);
    });

});
