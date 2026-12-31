<?php

declare(strict_types=1);

use App\Jobs\ImportBoxscoreNhlJob;
use App\Jobs\ImportPbpNhlJob;
use App\Jobs\ImportShiftsNhlJob;
use App\Jobs\MakeShiftUnitsNhlJob;
use App\Jobs\BaseNhlJob;
use App\Jobs\PreflightNhlGameImportRebuildJob;
use App\Jobs\RebuildNhlGameImportJob;
use App\Jobs\SummarizePbpNhlJob;
use App\Jobs\ValidateNhlGameSummaryJob;
use App\Models\NhlGameSourceStatus;
use App\Models\NhlGameValidation;
use App\Models\NhlGameValidationDelta;
use App\Models\NhlPbpSourceMismatch;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Repositories\NhlImportProgressRepo;
use App\Services\ConnectEventsToUnitShifts;
use App\Services\CompareNhlPbPBoxscore;
use App\Services\ImportNHLPlayByPlay;
use App\Services\ImportNhlShifts;
use App\Services\NhlGameImportEligibility;
use App\Services\NhlGameSourcePreflight;
use App\Services\NhlImportOrchestrator;
use App\Services\RebuildNhlEventShiftLinks;
use App\Services\SumNhlGameUnits;
use App\Services\SumNHLPlayByPlay;
use App\Services\ValidateNhlGameSummary;
use App\Services\VerifyNhlHtmlPlayByPlay;
use App\Support\NhlImportStages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-29 12:00:00');
    Config::set('apiImportNhl.validation_troubleshooting_path', sys_get_temp_dir() . '/dynastyiq-validation-troubleshooting-tests');
    File::deleteDirectory((string) config('apiImportNhl.validation_troubleshooting_path'));
    Http::preventStrayRequests();

    $this->makeSuperAdmin = function (): User {
        $user = User::factory()->create();
        $role = Role::create([
            'name' => 'Super Admin',
            'slug' => 'super-admin',
            'level' => 99,
            'scope' => 'global',
            'is_active' => true,
        ]);

        $user->roles()->attach($role->id, ['organization_id' => null]);

        return $user;
    };

    $this->insertGame = static function (int $gameId = 2026020001, array $overrides = []): void {
        DB::table('nhl_games')->insert(array_merge([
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
        ], $overrides));
    };

    $this->makePlayer = static function (int $nhlId = 8478402, array $overrides = []): Player {
        return Player::create(array_merge([
            'nhl_id' => $nhlId,
            'first_name' => 'Test',
            'last_name' => 'Player',
            'full_name' => 'Test Player',
            'position' => 'C',
            'team_abbrev' => 'TOR',
            'current_league_abbrev' => 'NHL',
        ], $overrides));
    };

    $this->insertBoxscore = static function (int $gameId, int $playerId, array $overrides = []): void {
        DB::table('nhl_boxscores')->insert(array_merge([
            'nhl_game_id' => $gameId,
            'nhl_player_id' => $playerId,
            'nhl_team_id' => 1,
            'goals' => 1,
            'assists' => 1,
            'points' => 2,
            'penalty_minutes' => 0,
            'toi' => '18:00',
            'toi_seconds' => 1080,
            'shifts' => 18,
            'sog' => 4,
            'hits' => 2,
            'blocks' => 1,
            'faceoffs_won' => 6,
            'faceoffs_lost' => 4,
            'faceoff_win_percentage' => 0.6,
            'power_play_goals' => 1,
            'power_play_assists' => 0,
            'short_handed_goals' => 0,
            'short_handed_assists' => 0,
            'giveaways' => 1,
            'takeaways' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };

    $this->insertSummary = static function (int $gameId, int $playerId, array $overrides = []): void {
        DB::table('nhl_game_summaries')->insert(array_merge([
            'nhl_game_id' => $gameId,
            'nhl_player_id' => $playerId,
            'nhl_team_id' => 1,
            'g' => 1,
            'a' => 1,
            'pts' => 2,
            'pim' => 0,
            'toi' => 1080,
            'shifts' => 18,
            'sog' => 4,
            'h' => 2,
            'b' => 1,
            'fow' => 6,
            'fol' => 4,
            'fot' => 10,
            'fow_percentage' => 60.0,
            'ppg' => 1,
            'ppa' => 0,
            'pkg' => 0,
            'pka' => 0,
            'gv' => 1,
            'tk' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };

    $this->insertProgress = static function (
        int $gameId,
        string $stage,
        string $status = 'scheduled',
        array $overrides = []
    ): void {
        DB::table('nhl_import_progress')->insert(array_merge([
            'season_id' => '20262027',
            'game_date' => '2026-10-01',
            'game_id' => (string) $gameId,
            'game_type' => 2,
            'import_type' => $stage,
            'items_count' => 0,
            'status' => $status,
            'discovered_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    };

    $this->insertPipeline = function (int $gameId, array $statuses = []): void {
        foreach (NhlImportStages::ordered() as $stage) {
            ($this->insertProgress)($gameId, $stage, $statuses[$stage] ?? 'scheduled');
        }
    };

    $this->fakeSourcePreflight = function (array $sourceStatuses): void {
        app()->instance(NhlGameSourcePreflight::class, new class($sourceStatuses) extends NhlGameSourcePreflight {
            /**
             * @param array<string, array<string, mixed>> $sourceStatuses
             */
            public function __construct(private readonly array $sourceStatuses)
            {
            }

            /**
             * @return array{
             *     allowed: bool,
             *     core_allowed: bool,
             *     on_ice_allowed: bool,
             *     statuses: array<int, array<string, mixed>>,
             *     message: string|null,
             *     core_message: string|null,
             *     on_ice_message: string|null
             * }
             */
            public function check(int $gameId): array
            {
                $statuses = collect([
                    NhlGameSourceStatus::SOURCE_PBP,
                    NhlGameSourceStatus::SOURCE_BOXSCORE,
                    NhlGameSourceStatus::SOURCE_SHIFTS,
                ])->map(function (string $source) use ($gameId): array {
                    $status = $this->sourceStatuses[$source] ?? [
                        'status' => NhlGameSourceStatus::STATUS_AVAILABLE,
                        'reason' => null,
                    ];

                    return [
                        'nhl_game_id' => $gameId,
                        'source' => $source,
                        'status' => $status['status'],
                        'reason' => $status['reason'] ?? null,
                        'url' => $status['url'] ?? "https://example.test/{$source}/{$gameId}",
                        'details' => $status['details'] ?? [],
                    ];
                })->all();

                foreach ($statuses as $status) {
                    NhlGameSourceStatus::query()->updateOrCreate(
                        [
                            'nhl_game_id' => $gameId,
                            'source' => $status['source'],
                        ],
                        [
                            'status' => $status['status'],
                            'reason' => $status['reason'],
                            'url' => $status['url'],
                            'details' => $status['details'],
                            'checked_at' => now(),
                        ]
                    );
                }

                $blockedCore = array_values(array_filter(
                    $statuses,
                    fn (array $status): bool => in_array($status['source'], [
                        NhlGameSourceStatus::SOURCE_PBP,
                        NhlGameSourceStatus::SOURCE_BOXSCORE,
                    ], true) && $status['status'] !== NhlGameSourceStatus::STATUS_AVAILABLE
                ));
                $blockedOnIce = array_values(array_filter(
                    $statuses,
                    fn (array $status): bool => $status['source'] === NhlGameSourceStatus::SOURCE_SHIFTS
                        && $status['status'] !== NhlGameSourceStatus::STATUS_AVAILABLE
                ));
                $coreAllowed = $blockedCore === [];
                $onIceAllowed = true;

                return [
                    'allowed' => $coreAllowed,
                    'core_allowed' => $coreAllowed,
                    'on_ice_allowed' => $onIceAllowed,
                    'statuses' => $statuses,
                    'message' => $coreAllowed ? null : 'blocked',
                    'core_message' => $coreAllowed ? null : 'core blocked',
                    'on_ice_message' => $blockedOnIce === [] ? null : 'on-ice fallback needed',
                ];
            }
        });
    };
});

beforeEach(function (): void {
    /** Minimal captured Event 602 shape: the NHL identifies Lowry as blocker and supplies no reason. */
    $this->lowryBlock = function (): array {
        $gameId = 2022020120;
        ($this->insertGame)($gameId, ['season_id' => '20222023', 'game_date' => '2022-10-27',
            'game_state' => 'OFF', 'home_team_id' => 26, 'home_team_abbrev' => 'LAK', 'away_team_id' => 52, 'away_team_abbrev' => 'WPG']);
        ($this->makePlayer)(8476392, ['first_name' => 'Adam', 'last_name' => 'Lowry', 'full_name' => 'Adam Lowry', 'team_abbrev' => 'WPG']);
        ($this->makePlayer)(8480434, ['first_name' => 'Sean', 'last_name' => 'Durzi', 'full_name' => 'Sean Durzi', 'team_abbrev' => 'LAK']);
        foreach ([8476392 => 52, 8480434 => 26] as $player => $team) {
            ($this->insertBoxscore)($gameId, $player, ['nhl_team_id' => $team, 'position' => 'C',
                'goals' => 0, 'assists' => 0, 'points' => 0, 'sog' => 0, 'hits' => 0, 'blocks' => $player === 8476392 ? 1 : 0,
                'toi' => '00:00', 'toi_seconds' => 0, 'shifts' => 0, 'plus_minus' => 0,
                'power_play_goals' => 0, 'faceoffs_won' => 0, 'faceoffs_lost' => 0, 'faceoff_win_percentage' => 0]);
        }
        $event = ['eventId' => 602, 'periodDescriptor' => ['number' => 3, 'periodType' => 'REG'],
            'timeInPeriod' => '14:57', 'timeRemaining' => '05:03', 'situationCode' => '1551',
            'homeTeamDefendingSide' => 'right', 'typeCode' => 508, 'typeDescKey' => 'blocked-shot', 'sortOrder' => 671,
            'details' => ['xCoord' => -35, 'yCoord' => -6, 'zoneCode' => 'D', 'blockingPlayerId' => 8476392,
                'shootingPlayerId' => 8480434, 'eventOwnerTeamId' => 26]];
        app(ImportNHLPlayByPlay::class)->import($gameId, ['id' => $gameId, 'season' => 20222023, 'gameType' => 2,
            'gameDate' => '2022-10-27', 'gameState' => 'OFF', 'homeTeam' => ['id' => 26, 'abbrev' => 'LAK'],
            'awayTeam' => ['id' => 52, 'abbrev' => 'WPG'], 'plays' => [$event]]);
        return ['game_id' => $gameId, 'event' => $event];
    };
    $this->keepLowryParticipant = static function (int $gameId): void {
        DB::table('play_by_plays')->insert(['nhl_game_id' => $gameId, 'nhl_event_id' => '601',
            'type_desc_key' => 'faceoff', 'fo_winning_player_id' => 8476392, 'fo_losing_player_id' => 8480434,
            'event_owner_team_id' => 52, 'period' => 1, 'period_type' => 'REG', 'seconds_in_game' => 0,
            'situation_code' => '1551', 'created_at' => now(), 'updated_at' => now()]);
    };
});

it('counts Lowry event 602 without a reason and exposes no block mismatch in validation', function (): void {
    $fixture = ($this->lowryBlock)();
    app(SumNHLPlayByPlay::class)->summarize($fixture['game_id']);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 1]);
    $this->assertDatabaseHas('play_by_plays', ['nhl_game_id' => 2022020120, 'nhl_event_id' => '602', 'reason' => null]);
    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2022020120))->where('field', 'blocks'))->toHaveCount(0);
    $validation = app(ValidateNhlGameSummary::class)->validate(2022020120);
    $this->actingAs(($this->makeSuperAdmin)())->getJson(route('admin.nhl-validations.show', $validation))->assertOk()
        ->assertJson(fn (\Illuminate\Testing\Fluent\AssertableJson $json) => $json
            ->where('deltas', fn ($deltas): bool => collect($deltas)->where('field', 'blocks')->isEmpty())->etc());
});

it('continues counting legacy blocked-shot events with an explicit blocked reason', function (): void {
    ($this->lowryBlock)();
    DB::table('play_by_plays')->where('nhl_game_id', 2022020120)->update(['reason' => 'blocked']);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 1]);
});

it('requires blocked-shot event identity rather than a blocked reason on another event', function (): void {
    ($this->lowryBlock)();
    DB::table('play_by_plays')->where('nhl_game_id', 2022020120)->update(['type_desc_key' => 'missed-shot', 'reason' => 'blocked']);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 0]);
});

it('retains explicit teammate blocks separately from ordinary player blocks', function (): void {
    ($this->lowryBlock)();
    DB::table('play_by_plays')->where('nhl_game_id', 2022020120)->update(['reason' => 'teammate-blocked']);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 0, 'b_teammate' => 1]);
});

it('excludes withdrawn blocked-shot events from player blocks', function (): void {
    ($this->lowryBlock)();
    DB::table('play_by_plays')->where('nhl_game_id', 2022020120)->update(['withdrawn_at' => now()]);
    ($this->keepLowryParticipant)(2022020120);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 0]);
});

it('excludes shootout events from normal player block totals', function (): void {
    ($this->lowryBlock)();
    DB::table('play_by_plays')->where('nhl_game_id', 2022020120)->update(['period_type' => 'SO']);
    ($this->keepLowryParticipant)(2022020120);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 0]);
});

it('credits blocks to the blocker while preserving the shooters blocked attempt', function (): void {
    ($this->lowryBlock)();
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 1]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8480434', 'b' => 0, 'sb' => 1, 'sat' => 1]);
});

it('upserts corrected block totals without inflating them on repeated summarization', function (): void {
    ($this->lowryBlock)();
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2022020120)->where('nhl_player_id', '8476392')->update(['b' => 0]);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    app(SumNHLPlayByPlay::class)->summarize(2022020120);
    expect(DB::table('nhl_game_summaries')->where('nhl_game_id', 2022020120)->where('nhl_player_id', '8476392')->count())->toBe(1);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2022020120, 'nhl_player_id' => '8476392', 'b' => 1]);
});

afterEach(function (): void {
    File::deleteDirectory((string) config('apiImportNhl.validation_troubleshooting_path'));
    Carbon::setTestNow();
});

it('returns no deltas when exact comparable totals match', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('returns a field delta when an exact comparable total differs', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2, 'points' => 3]);
    ($this->insertSummary)(2026020001, 8478402);

    $deltas = app(CompareNhlPbPBoxscore::class)->compare(2026020001);

    expect(collect($deltas)->pluck('field')->all())->toContain('goals', 'points');
});

it('does not return a missing summary delta when a boxscore player has no summary row', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('returns a missing boxscore delta when a summary row has comparable totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertSummary)(2026020001, 8478402);

    $deltas = app(CompareNhlPbPBoxscore::class)->compare(2026020001);

    expect($deltas[0]['field'])->toBe('boxscore_record');
});

it('ignores extra summary rows that have no comparable totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertSummary)(2026020001, 8478402, [
        'g' => 0,
        'a' => 0,
        'pts' => 0,
        'sog' => 0,
        'shifts' => 0,
        'h' => 0,
        'b' => 0,
        'fow' => 0,
        'fol' => 0,
        'ppg' => 0,
        'gv' => 0,
        'tk' => 0,
    ]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('tolerates one second time-on-ice drift', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['toi_seconds' => 1081]);
    ($this->insertSummary)(2026020001, 8478402, ['toi' => 1080]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('returns a time-on-ice delta beyond tolerance', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['toi_seconds' => 1085]);
    ($this->insertSummary)(2026020001, 8478402, ['toi' => 1080]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001)[0]['field'])->toBe('toi_seconds');
});

it('does not validate faceoff counts giveaways or takeaways', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'faceoffs_won' => 9,
        'faceoffs_lost' => 7,
        'giveaways' => 8,
        'takeaways' => 6,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'fow' => 6,
        'fol' => 4,
        'gv' => 1,
        'tk' => 2,
    ]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('normalizes faceoff percentage before validation', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['faceoff_win_percentage' => 0.75]);
    ($this->insertSummary)(2026020001, 8478402, ['fow_percentage' => 75.0]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->toBe([]);
});

it('returns a faceoff percentage delta when normalized percentages differ', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['faceoff_win_percentage' => 0.65]);
    ($this->insertSummary)(2026020001, 8478402, ['fow_percentage' => 75.0]);

    expect(app(CompareNhlPbPBoxscore::class)->compare(2026020001)[0]['field'])->toBe('faceoff_win_percentage');
});

it('returns deltas for retained skater validation fields', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'goals' => 2,
        'assists' => 2,
        'points' => 4,
        'penalty_minutes' => 2,
        'hits' => 3,
        'power_play_goals' => 2,
        'sog' => 5,
        'shifts' => 20,
        'blocks' => 2,
    ]);
    ($this->insertSummary)(2026020001, 8478402);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->toContain(
            'goals',
            'assists',
            'points',
            'penalty_minutes',
            'hits',
            'power_play_goals',
            'sog',
            'shifts',
            'blocks'
        );
});

it('tolerates the boxscore penalty-minute gap for committed match penalties', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8477149, [
        'first_name' => 'Scott',
        'last_name' => 'Sabourin',
        'full_name' => 'Scott Sabourin',
    ]);
    ($this->insertBoxscore)(2026020001, 8477149, ['penalty_minutes' => 5]);
    ($this->insertSummary)(2026020001, 8477149, ['pim' => 15]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '83',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '02:18',
        'time_remaining' => '17:42',
        'seconds_in_period' => 138,
        'seconds_in_game' => 138,
        'seconds_remaining' => 1062,
        'type_desc_key' => 'penalty',
        'desc_key' => 'match-penalty',
        'sort_order' => 83,
        'committed_by_player_id' => 8477149,
        'duration' => 5,
        'penalty_type_code' => 'MAT',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->not->toContain('penalty_minutes');
});

it('keeps ordinary penalty-minute mismatches blocking without a committed match penalty', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8477416, [
        'first_name' => 'Oliver',
        'last_name' => 'Bjorkstrand',
        'full_name' => 'Oliver Bjorkstrand',
    ]);
    ($this->insertBoxscore)(2026020001, 8477416, ['penalty_minutes' => 7]);
    ($this->insertSummary)(2026020001, 8477416, ['pim' => 17]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '83',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '02:18',
        'time_remaining' => '17:42',
        'seconds_in_period' => 138,
        'seconds_in_game' => 138,
        'seconds_remaining' => 1062,
        'type_desc_key' => 'penalty',
        'desc_key' => 'match-penalty',
        'sort_order' => 83,
        'committed_by_player_id' => 8477149,
        'duration' => 5,
        'penalty_type_code' => 'MAT',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->toContain('penalty_minutes');
});

it('does not validate skater special teams fields absent from the NHL boxscore feed', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'power_play_assists' => 2,
        'short_handed_goals' => 1,
        'short_handed_assists' => 1,
    ]);
    ($this->insertSummary)(2026020001, 8478402);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->not->toContain(
            'power_play_assists',
            'short_handed_goals',
            'short_handed_assists'
        );
});

it('persists raw play-by-play event metadata during import', function (): void {
    $importer = new class extends ImportNHLPlayByPlay {
        public function getAPIData(
            string $service,
            string $endpointKey,
            array $replacements = [],
            array $query = [],
            bool $decodeJson = true
        ): array|string {
            return [
                'season' => 20262027,
                'gameType' => 2,
                'gameDate' => '2026-10-01',
                'homeTeam' => ['id' => 1, 'score' => 0, 'sog' => 0, 'abbrev' => 'TOR'],
                'awayTeam' => ['id' => 2, 'score' => 0, 'sog' => 0, 'abbrev' => 'MTL'],
                'plays' => [
                    [
                        'eventId' => 391,
                        'periodDescriptor' => ['number' => 5, 'periodType' => 'SO'],
                        'timeInPeriod' => '00:00',
                        'timeRemaining' => '00:00',
                        'situationCode' => '1010',
                        'typeCode' => 506,
                        'typeDescKey' => 'shot-on-goal',
                        'sortOrder' => 920,
                        'details' => [
                            'shootingPlayerId' => 8477933,
                            'goalieInNetId' => 8476914,
                            'eventOwnerTeamId' => 1,
                            'awaySOG' => 25,
                            'homeSOG' => 23,
                        ],
                    ],
                ],
            ];
        }
    };

    expect($importer->import(2026020001))->toBe(1);

    $play = \App\Models\PlayByPlay::where('nhl_game_id', 2026020001)->firstOrFail();

    expect($play->metadata['event']['eventId'])->toBe(391)
        ->and($play->metadata['details']['awaySOG'])->toBe(25)
        ->and($play->metadata['details']['homeSOG'])->toBe(23);
});

it('uses penalty shot penalty situation to classify same-clock goal strength', function (): void {
    ($this->makePlayer)(8478398, [
        'first_name' => 'Kyle',
        'last_name' => 'Connor',
        'full_name' => 'Kyle Connor',
        'team_abbrev' => 'WPG',
    ]);
    ($this->makePlayer)(8481668, [
        'first_name' => 'Arturs',
        'last_name' => 'Silovs',
        'full_name' => 'Arturs Silovs',
        'position' => 'G',
        'team_abbrev' => 'PIT',
    ]);

    $importer = new class extends ImportNHLPlayByPlay {
        public function getAPIData(
            string $service,
            string $endpointKey,
            array $replacements = [],
            array $query = [],
            bool $decodeJson = true
        ): array|string {
            return [
                'season' => 20262027,
                'gameType' => 2,
                'gameDate' => '2026-10-01',
                'homeTeam' => ['id' => 52, 'score' => 4, 'sog' => 20, 'abbrev' => 'WPG'],
                'awayTeam' => ['id' => 5, 'score' => 0, 'sog' => 10, 'abbrev' => 'PIT'],
                'plays' => [
                    [
                        'eventId' => 31,
                        'periodDescriptor' => ['number' => 2, 'periodType' => 'REG'],
                        'timeInPeriod' => '12:13',
                        'timeRemaining' => '07:47',
                        'situationCode' => '1541',
                        'typeCode' => 509,
                        'typeDescKey' => 'penalty',
                        'sortOrder' => 398,
                        'details' => [
                            'typeCode' => 'PS',
                            'descKey' => 'ps-throwing-object-at-puck',
                            'duration' => 0,
                            'committedByPlayerId' => 8481668,
                            'eventOwnerTeamId' => 5,
                        ],
                    ],
                    [
                        'eventId' => 160,
                        'periodDescriptor' => ['number' => 2, 'periodType' => 'REG'],
                        'timeInPeriod' => '12:13',
                        'timeRemaining' => '07:47',
                        'situationCode' => '1010',
                        'typeCode' => 505,
                        'typeDescKey' => 'goal',
                        'sortOrder' => 402,
                        'details' => [
                            'xCoord' => 76,
                            'yCoord' => 0,
                            'zoneCode' => 'O',
                            'shotType' => 'backhand',
                            'scoringPlayerId' => 8478398,
                            'scoringPlayerTotal' => 7,
                            'eventOwnerTeamId' => 52,
                            'goalieInNetId' => 8481668,
                            'awayScore' => 0,
                            'homeScore' => 4,
                        ],
                    ],
                ],
            ];
        }
    };

    expect($importer->import(2026020001))->toBe(2);

    $goal = \App\Models\PlayByPlay::where('nhl_game_id', 2026020001)
        ->where('nhl_event_id', 160)
        ->firstOrFail();

    expect($goal->situation_code)->toBe('1010')
        ->and($goal->strength)->toBe('PK');

    expect(app(SumNHLPlayByPlay::class)->summarize(2026020001))->toBeGreaterThan(0);

    $goalieSummary = DB::table('nhl_game_summaries')
        ->where('nhl_game_id', 2026020001)
        ->where('nhl_player_id', '8481668')
        ->first();

    expect($goalieSummary)->not->toBeNull()
        ->and((int) $goalieSummary->evga)->toBe(0)
        ->and((int) $goalieSummary->pkga)->toBe(1);
});

it('tracks saved regulation penalty shots while counting them as normal shots and saves', function (): void {
    ($this->makePlayer)(8475158, [
        'first_name' => 'Ryan',
        'last_name' => "O'Reilly",
        'full_name' => "Ryan O'Reilly",
        'team_abbrev' => 'NSH',
    ]);
    ($this->makePlayer)(8475311, [
        'first_name' => 'Darcy',
        'last_name' => 'Kuemper',
        'full_name' => 'Darcy Kuemper',
        'position' => 'G',
        'team_abbrev' => 'LAK',
    ]);

    $importer = new class extends ImportNHLPlayByPlay {
        public function getAPIData(
            string $service,
            string $endpointKey,
            array $replacements = [],
            array $query = [],
            bool $decodeJson = true
        ): array|string {
            return [
                'season' => 20262027,
                'gameType' => 2,
                'gameDate' => '2026-10-01',
                'homeTeam' => ['id' => 26, 'score' => 0, 'sog' => 9, 'abbrev' => 'LAK'],
                'awayTeam' => ['id' => 18, 'score' => 0, 'sog' => 16, 'abbrev' => 'NSH'],
                'plays' => [
                    [
                        'eventId' => 25,
                        'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                        'timeInPeriod' => '19:51',
                        'timeRemaining' => '00:09',
                        'situationCode' => '1451',
                        'typeCode' => 509,
                        'typeDescKey' => 'penalty',
                        'sortOrder' => 299,
                        'details' => [
                            'typeCode' => 'PS',
                            'descKey' => 'ps-throwing-object-at-puck',
                            'duration' => 0,
                            'committedByPlayerId' => 8475311,
                            'eventOwnerTeamId' => 26,
                        ],
                    ],
                    [
                        'eventId' => 353,
                        'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                        'timeInPeriod' => '19:51',
                        'timeRemaining' => '00:09',
                        'situationCode' => '0101',
                        'typeCode' => 506,
                        'typeDescKey' => 'shot-on-goal',
                        'sortOrder' => 303,
                        'details' => [
                            'xCoord' => 80,
                            'yCoord' => 0,
                            'zoneCode' => 'O',
                            'shotType' => 'wrist',
                            'shootingPlayerId' => 8475158,
                            'goalieInNetId' => 8475311,
                            'eventOwnerTeamId' => 18,
                        ],
                    ],
                ],
            ];
        }
    };

    expect($importer->import(2026020001))->toBe(2);

    $attempt = \App\Models\PlayByPlay::where('nhl_game_id', 2026020001)
        ->where('nhl_event_id', 353)
        ->firstOrFail();

    expect($attempt->desc_key)->toBe('penalty-shot-attempt')
        ->and($attempt->metadata['is_penalty_shot_attempt'])->toBeTrue();

    app(SumNHLPlayByPlay::class)->summarize(2026020001);

    $shooterSummary = DB::table('nhl_game_summaries')
        ->where('nhl_game_id', 2026020001)
        ->where('nhl_player_id', '8475158')
        ->first();
    $goalieSummary = DB::table('nhl_game_summaries')
        ->where('nhl_game_id', 2026020001)
        ->where('nhl_player_id', '8475311')
        ->first();

    expect($shooterSummary)->not->toBeNull()
        ->and((int) $shooterSummary->ps)->toBe(1)
        ->and((int) $shooterSummary->psg)->toBe(0)
        ->and((int) $shooterSummary->sog)->toBe(1)
        ->and((int) $shooterSummary->pksog)->toBe(1);
    expect($goalieSummary)->not->toBeNull()
        ->and((int) $goalieSummary->sv)->toBe(0)
        ->and((int) $goalieSummary->sa)->toBe(1)
        ->and((int) $goalieSummary->pksv)->toBe(0)
        ->and((int) $goalieSummary->pksa)->toBe(1);
});

it('counts match penalties as duration plus ten penalty minutes in player summaries', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8479393, [
        'first_name' => 'Noah',
        'last_name' => 'Gregor',
        'full_name' => 'Noah Gregor',
    ]);
    ($this->makePlayer)(8484759);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '982',
        'period' => 3,
        'period_type' => 'REG',
        'time_in_period' => '11:26',
        'time_remaining' => '08:34',
        'seconds_in_period' => 686,
        'seconds_in_game' => 3086,
        'seconds_remaining' => 514,
        'situation_code' => '1551',
        'type_code' => 509,
        'type_desc_key' => 'penalty',
        'desc_key' => 'match-penalty',
        'sort_order' => 672,
        'event_owner_team_id' => 1,
        'zone_code' => 'D',
        'committed_by_player_id' => 8479393,
        'drawn_by_player_id' => 8484759,
        'duration' => 5,
        'penalty_type_code' => 'MAT',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(SumNHLPlayByPlay::class)->summarize(2026020001);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8479393,
        'pim' => 15,
    ]);
});

it('skips summary players whose landing payload returns not found', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402, [
        'first_name' => 'Known',
        'last_name' => 'Player',
        'full_name' => 'Known Player',
    ]);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'nhl_team_id' => 1,
        'goals' => 1,
        'points' => 1,
    ]);
    ($this->insertBoxscore)(2026020001, 9010805, [
        'nhl_team_id' => 2,
        'position' => 'G',
        'toi' => '60:00',
        'toi_seconds' => 3600,
        'shifts' => 0,
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/player/9010805/landing' => Http::response(['message' => 'Not Found'], 404),
        'https://api-web.nhle.com/v1/player/9010806/landing' => Http::response(['message' => 'Not Found'], 404),
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '10730',
            'period' => 1,
            'period_type' => 'REG',
            'time_in_period' => '01:58',
            'time_remaining' => '18:02',
            'seconds_in_period' => 118,
            'seconds_in_game' => 118,
            'seconds_remaining' => 1082,
            'situation_code' => '1551',
            'type_code' => 509,
            'type_desc_key' => 'penalty',
            'desc_key' => 'tripping',
            'sort_order' => 118,
            'event_owner_team_id' => 2,
            'scoring_player_id' => null,
            'goalie_in_net_player_id' => null,
            'away_score' => null,
            'home_score' => null,
            'strength' => null,
            'committed_by_player_id' => 9010806,
            'duration' => 2,
            'penalty_type_code' => 'MIN',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '10731',
            'period' => 1,
            'period_type' => 'REG',
            'time_in_period' => '07:46',
            'time_remaining' => '12:14',
            'seconds_in_period' => 466,
            'seconds_in_game' => 466,
            'seconds_remaining' => 734,
            'situation_code' => '1551',
            'type_code' => 505,
            'type_desc_key' => 'goal',
            'sort_order' => 466,
            'event_owner_team_id' => 1,
            'scoring_player_id' => 8478402,
            'goalie_in_net_player_id' => 9010805,
            'away_score' => 1,
            'home_score' => 0,
            'strength' => 'EV',
            'committed_by_player_id' => null,
            'duration' => null,
            'penalty_type_code' => null,
            'desc_key' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    expect(app(SumNHLPlayByPlay::class)->summarize(2026020001))->toBe(1);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'g' => 1,
    ]);
    $this->assertDatabaseMissing('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 9010806,
    ]);
    $this->assertDatabaseMissing('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 9010805,
    ]);
});

it('excludes shootout attempts from boxscore comparable shot and goalie summaries', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8473419, [
        'first_name' => 'Brad',
        'last_name' => 'Marchand',
        'full_name' => 'Brad Marchand',
    ]);
    ($this->makePlayer)(8476914, [
        'first_name' => 'Joonas',
        'last_name' => 'Korpisalo',
        'full_name' => 'Joonas Korpisalo',
        'position' => 'G',
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '386',
            'period' => 4,
            'period_type' => 'OT',
            'time_in_period' => '04:50',
            'time_remaining' => '00:10',
            'seconds_in_period' => 290,
            'seconds_in_game' => 3890,
            'seconds_remaining' => 10,
            'situation_code' => '1331',
            'type_code' => 506,
            'type_desc_key' => 'shot-on-goal',
            'sort_order' => 909,
            'event_owner_team_id' => 1,
            'shooting_player_id' => 8473419,
            'goalie_in_net_player_id' => 8476914,
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '391',
            'period' => 5,
            'period_type' => 'SO',
            'time_in_period' => '00:00',
            'time_remaining' => '00:00',
            'seconds_in_period' => 0,
            'seconds_in_game' => 3900,
            'seconds_remaining' => 0,
            'situation_code' => '1010',
            'type_code' => 506,
            'type_desc_key' => 'shot-on-goal',
            'sort_order' => 920,
            'event_owner_team_id' => 1,
            'shooting_player_id' => 8473419,
            'goalie_in_net_player_id' => 8476914,
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '395',
            'period' => 5,
            'period_type' => 'SO',
            'time_in_period' => '00:00',
            'time_remaining' => '00:00',
            'seconds_in_period' => 0,
            'seconds_in_game' => 3900,
            'seconds_remaining' => 0,
            'situation_code' => '1010',
            'type_code' => 505,
            'type_desc_key' => 'goal',
            'sort_order' => 924,
            'event_owner_team_id' => 1,
            'scoring_player_id' => 8473419,
            'goalie_in_net_player_id' => 8476914,
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    app(SumNHLPlayByPlay::class)->summarize(2026020001);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8473419,
        'sog' => 1,
        'evsog' => 1,
        'g' => 0,
        'evg' => 0,
    ]);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8476914,
        'sv' => 1,
        'evsv' => 1,
        'ga' => 0,
        'evga' => 0,
        'sa' => 1,
        'evsa' => 1,
        'shosv' => 1,
    ]);
});

it('excludes no-shot goal records from shots on goal and goalie shots against', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8479671, [
        'first_name' => 'Mathieu',
        'last_name' => 'Olivier',
        'full_name' => 'Mathieu Olivier',
    ]);
    ($this->makePlayer)(8474593, [
        'first_name' => 'Jacob',
        'last_name' => 'Markstrom',
        'full_name' => 'Jacob Markstrom',
        'position' => 'G',
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '905',
            'period' => 3,
            'period_type' => 'REG',
            'time_in_period' => '12:05',
            'time_remaining' => '07:55',
            'seconds_in_period' => 725,
            'seconds_in_game' => 3125,
            'seconds_remaining' => 475,
            'situation_code' => '1551',
            'type_code' => 505,
            'type_desc_key' => 'goal',
            'sort_order' => 653,
            'event_owner_team_id' => 2,
            'scoring_player_id' => 8479671,
            'goalie_in_net_player_id' => 8474593,
            'shot_type' => 'wrist',
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '906',
            'period' => 3,
            'period_type' => 'REG',
            'time_in_period' => '12:08',
            'time_remaining' => '07:52',
            'seconds_in_period' => 728,
            'seconds_in_game' => 3128,
            'seconds_remaining' => 472,
            'situation_code' => '1551',
            'type_code' => 505,
            'type_desc_key' => 'goal',
            'sort_order' => 654,
            'event_owner_team_id' => 2,
            'scoring_player_id' => 8479671,
            'goalie_in_net_player_id' => 8474593,
            'shot_type' => 'backhand',
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '309',
            'period' => 3,
            'period_type' => 'REG',
            'time_in_period' => '16:00',
            'time_remaining' => '04:00',
            'seconds_in_period' => 960,
            'seconds_in_game' => 3360,
            'seconds_remaining' => 240,
            'situation_code' => '1560',
            'type_code' => 505,
            'type_desc_key' => 'goal',
            'sort_order' => 696,
            'event_owner_team_id' => 2,
            'scoring_player_id' => 8479671,
            'goalie_in_net_player_id' => null,
            'shot_type' => null,
            'strength' => 'EV',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    app(SumNHLPlayByPlay::class)->summarize(2026020001);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8479671,
        'g' => 3,
        'eng' => 1,
        'sog' => 2,
        'evsog' => 2,
        'sat' => 2,
        'evsat' => 2,
    ]);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8474593,
        'ga' => 2,
        'evga' => 2,
        'sa' => 2,
        'evsa' => 2,
    ]);
});

beforeEach(function (): void {
    $this->periodBoundaryLinks = function (bool $html = true, int $period = 1, bool $differentNextRoster = false): array {
        ($this->insertGame)();
        $rosters = [$period => ['TOR' => ['G' => [101]], 'MTL' => ['D' => [201, 202]]],
            $period + 1 => $differentNextRoster
                ? ['TOR' => ['G' => [102]], 'MTL' => ['D' => [203, 204]]]
                : ['TOR' => ['G' => [101]], 'MTL' => ['D' => [201, 202]]]];
        $players = $shifts = [];
        foreach ($rosters as $shiftPeriod => $teams) {
            foreach ($teams as $team => $types) {
                foreach ($types as $type => $ids) {
                    foreach ($ids as $id) {
                        if (! isset($players[$id])) {
                            ($this->makePlayer)($id, ['position' => $type, 'pos_type' => $type,
                                'is_goalie' => $type === 'G', 'team_abbrev' => $team]);
                            $players[$id] = true;
                        }
                    }
                    $unit = app(\App\Services\ResolveNhlUnit::class)->resolve($type, $ids, $team);
                    $start = ($shiftPeriod - 1) * 1200;
                    $seconds = $shiftPeriod <= 3 ? 1200 : 300;
                    $shifts[$shiftPeriod][] = DB::table('nhl_unit_shifts')->insertGetId([
                        'nhl_game_id' => 2026020001, 'unit_id' => $unit->id, 'period' => $shiftPeriod,
                        'team_id' => $team === 'TOR' ? 1 : 2, 'team_abbrev' => $team,
                        'start_time' => '00:00', 'end_time' => $shiftPeriod <= 3 ? '20:00' : '05:00',
                        'start_game_seconds' => $start, 'end_game_seconds' => $start + $seconds, 'seconds' => $seconds]);
                }
            }
        }
        $events = $htmlRows = [];
        foreach ([32 => ['goal', $period, '20:00'], 33 => ['period-end', $period, '20:00'],
            34 => ['period-start', $period + 1, '00:00'], 35 => ['faceoff', $period + 1, '00:00']] as $number => [$type, $eventPeriod, $clock]) {
            $events[$number] = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => 2026020001,
                'nhl_event_id' => (string) $number, 'period' => $eventPeriod, 'period_type' => $eventPeriod <= 3 ? 'REG' : 'OT',
                'time_in_period' => $clock, 'seconds_in_game' => $period * 1200, 'type_desc_key' => $type,
                'sort_order' => $number, 'event_owner_team_id' => 1, 'strength' => 'EV', 'situation_code' => '1551']);
            $onIce = [];
            $roster = $rosters[$differentNextRoster && $type === 'period-end' ? $period + 1 : $eventPeriod];
            foreach ($roster as $team => $types) {
                foreach ($types as $typeCode => $ids) {
                    foreach ($ids as $id) {
                        $onIce[] = ['team_abbrev' => $team, 'position_code' => $typeCode, 'nhl_player_id' => $id];
                    }
                }
            }
            $htmlRows[] = ['period' => $eventPeriod, 'time_in_period' => $clock, 'type' => $type, 'on_ice_players' => $onIce];
        }
        $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->with(2026020001)
            ->andReturn($html ? ['playByPlay' => 'https://example.test/period-boundary'] : []);
        $this->mock(\App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturn($htmlRows);
        Http::fake(['https://example.test/period-boundary' => Http::response('fixture', 200)]);
        return ['events' => $events, 'shifts' => $shifts, 'period' => $period,
            'linker' => app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])];
    };
    $this->linkedShifts = static fn (int $event) => DB::table('event_unit_shifts')->where('event_id', $event)
        ->orderBy('unit_shift_id')->pluck('unit_shift_id')->map(static fn ($id): int => (int) $id)->all();
});

it('keeps HTML-assisted period-end links within the ending period', function (): void {
    $fixture = ($this->periodBoundaryLinks)();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][1]);
});

it('keeps HTML-assisted period-start links within the starting period', function (): void {
    $fixture = ($this->periodBoundaryLinks)();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][34]))->toBe($fixture['shifts'][2]);
});

it('keeps the first faceoff of a period separate from the preceding period end', function (): void {
    $fixture = ($this->periodBoundaryLinks)();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][35]))->toBe($fixture['shifts'][2]);
});

it('assigns a goal at the period-ending clock to that periods shifts', function (): void {
    $fixture = ($this->periodBoundaryLinks)();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][32]))->toBe($fixture['shifts'][1]);
});

it('preserves period isolation when HTML boundary evidence is unavailable', function (): void {
    $fixture = ($this->periodBoundaryLinks)(html: false);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][1])
        ->and(($this->linkedShifts)($fixture['events'][34]))->toBe($fixture['shifts'][2]);
});

it('replaces stale cross-period links without multiplying same-period links', function (): void {
    $fixture = ($this->periodBoundaryLinks)();
    DB::table('event_unit_shifts')->insert(['event_id' => $fixture['events'][33], 'unit_shift_id' => $fixture['shifts'][2][0]]);
    $fixture['linker']->connect();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][1]);
    expect(DB::table('event_unit_shifts')->whereIn('event_id', array_values($fixture['events']))->count())->toBe(8);
});

it('separates second and third period events sharing the 2400-second boundary', function (): void {
    $fixture = ($this->periodBoundaryLinks)(period: 2);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][2])
        ->and(($this->linkedShifts)($fixture['events'][34]))->toBe($fixture['shifts'][3]);
});

it('separates regulation-end and overtime-start events sharing the 3600-second boundary', function (): void {
    $fixture = ($this->periodBoundaryLinks)(period: 3);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][3])
        ->and(($this->linkedShifts)($fixture['events'][34]))->toBe($fixture['shifts'][4]);
});

it('retains ending-period links when terminal HTML lists only next-period players', function (): void {
    $fixture = ($this->periodBoundaryLinks)(differentNextRoster: true);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['events'][33]))->toBe($fixture['shifts'][1]);
});

beforeEach(function (): void {
    $this->strengthBoundaryLinks = function (bool $html = true, bool $goal = false, bool $unknown = false): array {
        ($this->insertGame)();
        $before = $after = $goalies = $onIce = [];
        foreach (['TOR' => [1, 101, 'PP'], 'MTL' => [2, 201, 'PK']] as $team => [$teamId, $playerId, $strength]) {
            foreach ([$playerId => 'F', $playerId + 1 => 'G'] as $id => $position) {
                ($this->makePlayer)($id, ['position' => $position, 'pos_type' => $position,
                    'is_goalie' => $position === 'G', 'team_abbrev' => $team]);
                $onIce[] = ['team_abbrev' => $team, 'position_code' => $position === 'F' ? 'C' : $position, 'nhl_player_id' => $id];
            }
            foreach ([[$strength, $playerId, 1075, 1195], ['F', $playerId, 1195, 1200],
                ['G', $playerId + 1, 0, 1200]] as [$type, $member, $start, $end]) {
                $unit = app(\App\Services\ResolveNhlUnit::class)->resolve($type, [$member], $team);
                $id = DB::table('nhl_unit_shifts')->insertGetId([
                    'nhl_game_id' => 2026020001, 'unit_id' => $unit->id, 'period' => 1,
                    'team_id' => $teamId, 'team_abbrev' => $team,
                    'start_game_seconds' => $start, 'end_game_seconds' => $end, 'seconds' => $end - $start,
                    'start_time' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
                    'end_time' => sprintf('%02d:%02d', intdiv($end, 60), $end % 60),
                ]);
                if ($type === 'G') {
                    $goalies[] = $id;
                } elseif ($type === 'F') {
                    $after[] = $id;
                } else {
                    $before[] = $id;
                }
            }
        }
        $penaltySecond = $goal ? 1076 : 1075;
        DB::table('play_by_plays')->insert([
            'nhl_game_id' => 2026020001, 'nhl_event_id' => '432', 'sort_order' => 1,
            'period' => 1, 'period_type' => 'REG', 'seconds_in_game' => $penaltySecond,
            'time_in_period' => $goal ? '17:56' : '17:55', 'type_desc_key' => 'penalty',
            'event_owner_team_id' => 2, 'duration' => $unknown ? 3 : 2, 'penalty_type_code' => 'MIN',
        ]);
        $type = $goal ? 'goal' : 'shot-on-goal';
        $event = DB::table('play_by_plays')->insertGetId([
            'nhl_game_id' => 2026020001, 'nhl_event_id' => '32', 'sort_order' => 2,
            'period' => 1, 'period_type' => 'REG', 'seconds_in_game' => 1195, 'time_in_period' => '19:55',
            'type_desc_key' => $type, 'event_owner_team_id' => 1, 'strength' => $goal ? 'PP' : 'EV',
        ]);
        $faceoff = DB::table('play_by_plays')->insertGetId([
            'nhl_game_id' => 2026020001, 'nhl_event_id' => '217', 'sort_order' => 3,
            'period' => 1, 'period_type' => 'REG', 'seconds_in_game' => 1195, 'time_in_period' => '19:55',
            'type_desc_key' => 'faceoff', 'event_owner_team_id' => 1, 'strength' => 'EV',
        ]);
        $rows = array_map(static fn (string $eventType): array => ['period' => 1,
            'time_in_period' => '19:55', 'type' => $eventType, 'on_ice_players' => $onIce], [$type, 'faceoff']);
        $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->with(2026020001)
            ->andReturn($html ? ['playByPlay' => 'https://example.test/strength-boundary'] : []);
        $this->mock(\App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturn($rows);
        Http::fake(['https://example.test/strength-boundary' => Http::response('fixture', 200)]);
        sort($before);
        sort($after);
        sort($goalies);

        return compact('event', 'faceoff', 'before', 'after', 'goalies') + [
            'linker' => app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001]),
        ];
    };
    $this->sortedBoundaryIds = static function (array ...$groups): array {
        $ids = array_merge(...$groups);
        sort($ids);

        return $ids;
    };
});

it('excludes expired PP and PK units from HTML-resolved penalty-expiry shots', function (): void {
    $fixture = ($this->strengthBoundaryLinks)();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['after'], $fixture['goalies']));
});

it('links new EV units at penalty expiry without an HTML report', function (): void {
    $fixture = ($this->strengthBoundaryLinks)(html: false);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['after'], $fixture['goalies']));
});

it('retains ending PP and PK units for a goal that terminates a minor', function (): void {
    $fixture = ($this->strengthBoundaryLinks)(goal: true);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['before'], $fixture['goalies']));
});

it('retains pre-goal special teams without an HTML report', function (): void {
    $fixture = ($this->strengthBoundaryLinks)(html: false, goal: true);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['before'], $fixture['goalies']));
});

it('uses EV units for the same-clock faceoff after a power-play goal', function (): void {
    $fixture = ($this->strengthBoundaryLinks)(goal: true);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['faceoff']))
        ->toBe(($this->sortedBoundaryIds)($fixture['after'], $fixture['goalies']));
});

it('does not discard boundary evidence when penalty history is unconfirmed', function (): void {
    $fixture = ($this->strengthBoundaryLinks)(unknown: true);
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['before'], $fixture['after'], $fixture['goalies']));
});

it('replaces stale expired-strength links idempotently', function (): void {
    $fixture = ($this->strengthBoundaryLinks)();
    DB::table('event_unit_shifts')->insert(['event_id' => $fixture['event'], 'unit_shift_id' => $fixture['before'][0]]);
    $fixture['linker']->connect();
    $fixture['linker']->connect();
    expect(($this->linkedShifts)($fixture['event']))
        ->toBe(($this->sortedBoundaryIds)($fixture['after'], $fixture['goalies']));
});

it('preserves stored event timing and penalty data while repairing boundary links', function (): void {
    $fixture = ($this->strengthBoundaryLinks)();
    $before = DB::table('play_by_plays')->orderBy('id')->get()->toArray();
    $fixture['linker']->connect();
    expect(DB::table('play_by_plays')->orderBy('id')->get()->toArray())->toEqual($before);
});

it('rebuilds event-unit links idempotently for a game', function (): void {
    ($this->insertGame)();

    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'composition_hash' => 'unit-a',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $staleUnitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'composition_hash' => 'unit-b',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $activeShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'period' => 1,
        'start_time' => '00:00',
        'end_time' => '00:20',
        'start_game_seconds' => 0,
        'end_game_seconds' => 20,
        'seconds' => 20,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $staleShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $staleUnitId,
        'nhl_game_id' => 2026020001,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'period' => 1,
        'start_time' => '00:30',
        'end_time' => '00:40',
        'start_game_seconds' => 30,
        'end_game_seconds' => 40,
        'seconds' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '00:10',
        'seconds_in_game' => 10,
        'type_desc_key' => 'shot-on-goal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $eventId,
        'unit_shift_id' => $staleShiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])->connect())->toBe(1);

    expect(DB::table('event_unit_shifts')->where('event_id', $eventId)->pluck('unit_shift_id')->all())
        ->toBe([$activeShiftId]);
});

it('uses boxscore shot semantics for unit shot aggregations', function (): void {
    ($this->insertGame)();

    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'composition_hash' => 'unit-shot',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $shiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'period' => 1,
        'start_time' => '00:00',
        'end_time' => '01:00',
        'start_game_seconds' => 0,
        'end_game_seconds' => 60,
        'seconds' => 60,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $normalGoalId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '20',
        'period' => 1,
        'period_type' => 'REG',
        'seconds_in_game' => 20,
        'type_desc_key' => 'goal',
        'event_owner_team_id' => 1,
        'goalie_in_net_player_id' => 8470001,
        'shot_type' => 'wrist',
        'strength' => 'EV',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $awardedGoalId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '21',
        'period' => 1,
        'period_type' => 'REG',
        'seconds_in_game' => 30,
        'type_desc_key' => 'goal',
        'event_owner_team_id' => 1,
        'strength' => 'EV',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $shootoutMissId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '22',
        'period' => 5,
        'period_type' => 'SO',
        'seconds_in_game' => 3900,
        'type_desc_key' => 'missed-shot',
        'event_owner_team_id' => 1,
        'strength' => 'EV',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $shootoutGoalId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '23',
        'period' => 5,
        'period_type' => 'SO',
        'seconds_in_game' => 3900,
        'type_desc_key' => 'goal',
        'event_owner_team_id' => 1,
        'goalie_in_net_player_id' => 8470001,
        'strength' => 'EV',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        ['event_id' => $normalGoalId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $awardedGoalId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $shootoutMissId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()],
        ['event_id' => $shootoutGoalId, 'unit_shift_id' => $shiftId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    app()->make(SumNhlGameUnits::class, ['gameId' => 2026020001])->sum();

    $this->assertDatabaseHas('nhl_unit_game_summaries', [
        'nhl_game_id' => 2026020001,
        'unit_id' => $unitId,
        'gf' => 2,
        'sf' => 1,
        'satf' => 1,
        'ff' => 1,
    ]);
});

it('returns goalie-only deltas for persisted and derived goalie fields', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402, ['position' => 'G']);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'position' => 'G',
        'goals' => 1,
        'assists' => 1,
        'points' => 2,
        'sog' => 1,
        'hits' => 0,
        'blocks' => 0,
        'power_play_goals' => 0,
        'toi_seconds' => 3495,
        'goals_against' => 3,
        'saves' => 22,
        'shots_against' => 25,
        'ev_saves' => 12,
        'ev_shots_against' => 15,
        'pp_saves' => 7,
        'pp_shots_against' => 7,
        'pk_saves' => 3,
        'pk_shots_against' => 3,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'g' => 0,
        'a' => 0,
        'pts' => 0,
        'sog' => 0,
        'h' => 0,
        'b' => 0,
        'ppg' => 0,
        'toi' => 3495,
        'ga' => 2,
        'sv' => 21,
        'sa' => 24,
        'evsv' => 13,
        'evsa' => 14,
        'ppsv' => 6,
        'ppsa' => 6,
        'pksv' => 2,
        'pksa' => 2,
        'evga' => 1,
        'ppga' => 1,
        'pkga' => 1,
    ]);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->toContain(
            'goals_against',
            'saves',
            'shots_against',
            'ev_saves',
            'ev_shots_against',
            'pp_saves',
            'pp_shots_against',
            'pk_saves',
            'pk_shots_against',
            'ev_goals_against',
            'pp_goals_against',
            'pk_goals_against',
            'save_percentage'
        );
});

it('does not validate offensive goalie fields absent from the NHL boxscore goalie feed', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402, ['position' => 'G']);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'position' => 'G',
        'goals' => 0,
        'assists' => 0,
        'points' => 0,
        'sog' => 0,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'g' => 1,
        'a' => 1,
        'pts' => 2,
        'sog' => 1,
    ]);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->not->toContain('goals', 'assists', 'points', 'sog');
});

it('uses official goalie strength goals against instead of deriving them from shots minus saves', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8480981, ['position' => 'G']);
    ($this->insertBoxscore)(2026020001, 8480981, [
        'position' => 'G',
        'goals' => 0,
        'assists' => 0,
        'points' => 0,
        'sog' => 0,
        'hits' => 0,
        'blocks' => 0,
        'power_play_goals' => 0,
        'goals_against' => 4,
        'saves' => 46,
        'shots_against' => 49,
        'ev_saves' => 36,
        'ev_shots_against' => 38,
        'ev_goals_against' => 2,
        'pp_saves' => 10,
        'pp_shots_against' => 11,
        'pp_goals_against' => 2,
        'pk_saves' => 0,
        'pk_shots_against' => 0,
        'pk_goals_against' => 0,
    ]);
    ($this->insertSummary)(2026020001, 8480981, [
        'g' => 0,
        'a' => 0,
        'pts' => 0,
        'sog' => 0,
        'h' => 0,
        'b' => 0,
        'ppg' => 0,
        'ga' => 4,
        'sv' => 46,
        'sa' => 49,
        'evsv' => 36,
        'evsa' => 38,
        'evga' => 2,
        'ppsv' => 10,
        'ppsa' => 11,
        'ppga' => 2,
        'pksv' => 0,
        'pksa' => 0,
        'pkga' => 0,
    ]);

    expect(collect(app(CompareNhlPbPBoxscore::class)->compare(2026020001))->pluck('field')->all())
        ->not->toContain('pp_goals_against');
});

it('clears game-scoped source and derived rows before a reprocess PBP stage', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);

    DB::table('nhl_game_import_runs')->insert([
        'id' => 777,
        'action' => 'discover',
        'mode' => 'range',
        'status' => 'running',
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-01',
        'date_count' => 1,
        'queued_jobs' => 1,
        'payload' => json_encode(['reprocess_existing' => true]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('nhl_import_progress')->insert([
        'run_id' => 777,
        'season_id' => '20262027',
        'game_date' => '2026-10-01',
        'game_id' => '2026020001',
        'game_type' => 2,
        'import_type' => NhlImportStages::PBP,
        'items_count' => 0,
        'status' => 'running',
        'discovered_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => 'stale-event',
        'type_desc_key' => 'goal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);

    $job = new class(2026020001) extends BaseNhlJob {
        protected function stageName(): string
        {
            return NhlImportStages::PBP;
        }

        protected function perform(int $gameId): int
        {
            return DB::table('play_by_plays')->where('nhl_game_id', $gameId)->count()
                + DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->count()
                + DB::table('nhl_game_summaries')->where('nhl_game_id', $gameId)->count();
        }
    };

    $job->handle(app(NhlImportOrchestrator::class), app(NhlGameImportEligibility::class));

    expect(DB::table('play_by_plays')->where('nhl_game_id', 2026020001)->count())->toBe(0)
        ->and(DB::table('nhl_boxscores')->where('nhl_game_id', 2026020001)->count())->toBe(0)
        ->and(DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020001)->count())->toBe(0)
        ->and(DB::table('nhl_import_progress')->where('game_id', '2026020001')->where('import_type', NhlImportStages::PBP)->value('items_count'))->toBe(0);
});

it('keeps normal PBP stage processing idempotent without reprocess cleanup', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);

    DB::table('nhl_import_progress')->insert([
        'season_id' => '20262027',
        'game_date' => '2026-10-01',
        'game_id' => '2026020001',
        'game_type' => 2,
        'import_type' => NhlImportStages::PBP,
        'items_count' => 0,
        'status' => 'running',
        'discovered_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => 'existing-event',
        'type_desc_key' => 'goal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);

    $job = new class(2026020001) extends BaseNhlJob {
        protected function stageName(): string
        {
            return NhlImportStages::PBP;
        }

        protected function perform(int $gameId): int
        {
            return DB::table('play_by_plays')->where('nhl_game_id', $gameId)->count()
                + DB::table('nhl_boxscores')->where('nhl_game_id', $gameId)->count()
                + DB::table('nhl_game_summaries')->where('nhl_game_id', $gameId)->count();
        }
    };

    $job->handle(app(NhlImportOrchestrator::class), app(NhlGameImportEligibility::class));

    expect(DB::table('play_by_plays')->where('nhl_game_id', 2026020001)->count())->toBe(1)
        ->and(DB::table('nhl_boxscores')->where('nhl_game_id', 2026020001)->count())->toBe(1)
        ->and(DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020001)->count())->toBe(1)
        ->and(DB::table('nhl_import_progress')->where('game_id', '2026020001')->where('import_type', NhlImportStages::PBP)->value('items_count'))->toBe(3);
});

it('persists an approved validation when no deltas exist', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and($validation->approved_at)->not->toBeNull();
});

it('persists an incomplete validation when core deltas pass but shifts are unavailable', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 0,
        'shifts' => 0,
    ]);
    DB::table('nhl_game_source_statuses')->insert([
        'nhl_game_id' => 2026020001,
        'source' => 'shifts',
        'status' => 'empty',
        'reason' => 'empty_shiftcharts',
        'url' => 'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001',
        'details' => json_encode(['data_count' => 0, 'total' => 0]),
        'checked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INCOMPLETE)
        ->and($validation->mismatch_count)->toBe(0)
        ->and($validation->approved_at)->toBeNull();
});

it('allows on-ice stages to run when stored shiftcharts are missing', function (): void {
    foreach ([
        NhlGameSourceStatus::SOURCE_PBP => NhlGameSourceStatus::STATUS_AVAILABLE,
        NhlGameSourceStatus::SOURCE_BOXSCORE => NhlGameSourceStatus::STATUS_AVAILABLE,
        NhlGameSourceStatus::SOURCE_SHIFTS => NhlGameSourceStatus::STATUS_EMPTY,
    ] as $source => $status) {
        DB::table('nhl_game_source_statuses')->insert([
            'nhl_game_id' => 2026020001,
            'source' => $source,
            'status' => $status,
            'reason' => $status === NhlGameSourceStatus::STATUS_EMPTY ? 'empty_shiftcharts' : null,
            'url' => "https://example.test/{$source}/2026020001",
            'details' => json_encode([]),
            'checked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $result = app(NhlGameSourcePreflight::class)->storedOrCheck(2026020001);

    expect($result['core_allowed'])->toBeTrue()
        ->and($result['on_ice_allowed'])->toBeTrue()
        ->and($result['on_ice_message'])->toContain('shifts:empty_shiftcharts');
});

it('falls back to TV and TH time-on-ice reports when shiftcharts are empty or time out', function (bool $unavailable): void {
    \Illuminate\Support\Sleep::fake();
    $this->beforeApplicationDestroyed(static fn () => \Illuminate\Support\Sleep::fake(false));
    ($this->insertGame)();
    ($this->makePlayer)(8478700, [
        'first_name' => 'Sidney',
        'last_name' => 'Crosby',
        'full_name' => 'Sidney Crosby',
        'position' => 'C',
        'team_abbrev' => 'TOR',
    ]);
    ($this->makePlayer)(8481100, [
        'first_name' => 'Away',
        'last_name' => 'Center',
        'full_name' => 'Away Center',
        'position' => 'C',
        'team_abbrev' => 'MTL',
    ]);
    ($this->insertBoxscore)(2026020001, 8478700, [
        'nhl_team_id' => 1,
        'sweater_number' => 87,
    ]);
    ($this->insertBoxscore)(2026020001, 8481100, [
        'nhl_team_id' => 2,
        'sweater_number' => 11,
    ]);

    Http::fake([
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => $unavailable
            ? Http::sequence()->push('error code: 524', 524)->push('error code: 524', 524)->push('error code: 524', 524)
            : Http::response(['data' => []]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM' => Http::response(
            '<table><tr><td>11 CENTER, AWAY</td></tr><tr><td>1</td><td>1</td><td>0:00 / 20:00</td><td>1:00 / 19:00</td><td>01:00</td></tr></table>',
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM' => Http::response(
            '<table><tr><td>87 CROSBY, SIDNEY</td></tr><tr><td>1</td><td>1</td><td>0:00 / 20:00</td><td>1:30 / 18:30</td><td>01:30</td></tr></table>',
            200
        ),
    ]);

    expect(app(ImportNhlShifts::class)->import('2026020001'))->toBe(2)
        ->and(DB::table('nhl_shifts')->where('nhl_game_id', 2026020001)->count())->toBe(2)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026020001)
            ->where('nhl_player_id', 8478700)
            ->value('toi'))->toBe(90)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026020001)
            ->where('nhl_player_id', 8481100)
            ->value('toi'))->toBe(60);

    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_HTML_TOI,
        'status' => NhlGameSourceStatus::STATUS_AVAILABLE,
        'reason' => 'tv_th_fallback',
        'url' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
    ]);
    if ($unavailable) {
        $this->assertDatabaseHas('nhl_game_source_statuses', [
            'nhl_game_id' => 2026020001, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
            'status' => NhlGameSourceStatus::STATUS_UNAVAILABLE, 'reason' => 'request_failed',
        ]);
        $admin = ($this->makeSuperAdmin)();
        $this->actingAs($admin)->getJson(route('admin.nhl-game-imports.source-gaps'))->assertOk()
            ->assertJsonPath('gaps.0.game_id', 2026020001)
            ->assertJsonPath('gaps.0.sources.0.details.http_status', 524);
    }
})->with([false, true]);

it('recovers shift-chart requests after transient failures without using the HTML fallback', function (?int $status): void {
    \Illuminate\Support\Sleep::fake();
    $this->beforeApplicationDestroyed(static fn () => \Illuminate\Support\Sleep::fake(false));
    $url = 'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001';
    $expected = ['data' => [['playerId' => 8478700]], 'total' => 1];
    $options = [];
    $attempts = 0;
    Http::fake([$url => function ($request, array $requestOptions) use (&$options, &$attempts, $status, $expected) {
        $options = $requestOptions;
        $attempts++;
        if ($attempts === 1 && $status === null) {
            throw new \Illuminate\Http\Client\ConnectionException('Provider connection timed out');
        }

        return $attempts === 1 ? Http::response('temporary failure', $status) : Http::response($expected);
    }]);

    expect(app(ImportNhlShifts::class)->getAPIDataFullUrl($url))->toBe($expected)
        ->and($options['timeout'])->toBe(30)->and($options['connect_timeout'])->toBe(10);
    expect($attempts)->toBe(2);
    \Illuminate\Support\Sleep::assertSleptTimes(1);
})->with([429, 500, 503, 524, null]);

it('retains exhausted shift-chart failures when fallback reports provide no shifts', function (bool $connectionFailure): void {
    \Illuminate\Support\Sleep::fake();
    $this->beforeApplicationDestroyed(static fn () => \Illuminate\Support\Sleep::fake(false));
    ($this->insertGame)();
    $url = 'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001';
    $attempts = 0;
    Http::fake(function () use (&$attempts, $connectionFailure) {
        $attempts++;
        if ($connectionFailure) {
            throw new \Illuminate\Http\Client\ConnectionException('Provider connection timed out');
        }

        return Http::response('error code: 524', 524);
    });
    $fallback = Mockery::mock(\App\Services\ImportNhlHtmlToiShifts::class);
    $fallback->shouldReceive('import')->once()->with(2026020001)->andReturn(0);
    $this->app->instance(\App\Services\ImportNhlHtmlToiShifts::class, $fallback);

    expect(fn () => app(ImportNhlShifts::class)->import('2026020001'))
        ->toThrow($connectionFailure ? \Illuminate\Http\Client\ConnectionException::class : \Illuminate\Http\Client\RequestException::class);
    expect($attempts)->toBe(3);
    \Illuminate\Support\Sleep::assertSleptTimes(2);
    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        'status' => NhlGameSourceStatus::STATUS_UNAVAILABLE, 'reason' => 'request_failed', 'url' => $url,
    ]);
})->with([false, true]);

it('replaces a stale API source gap after recovering and importing shift windows', function (): void {
    \Illuminate\Support\Sleep::fake();
    $this->beforeApplicationDestroyed(static fn () => \Illuminate\Support\Sleep::fake(false));
    ($this->insertGame)();
    ($this->makePlayer)();
    $url = 'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001';
    NhlGameSourceStatus::create([
        'nhl_game_id' => 2026020001, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        'status' => NhlGameSourceStatus::STATUS_UNAVAILABLE, 'reason' => 'request_failed', 'url' => $url,
        'details' => ['http_status' => 524], 'checked_at' => now(),
    ]);
    Http::fake([$url => Http::sequence()->push('error code: 524', 524)->push(['total' => 1, 'data' => [[
        'playerId' => 8478402, 'shiftNumber' => 1, 'period' => 1,
        'startTime' => '00:00', 'endTime' => '01:00', 'duration' => '01:00',
        'teamAbbrev' => 'TOR', 'teamName' => 'Toronto Maple Leafs',
        'firstName' => 'Test', 'lastName' => 'Player', 'eventNumber' => 1, 'typeCode' => 517,
    ]]])]);
    $fallback = Mockery::mock(\App\Services\ImportNhlHtmlToiShifts::class);
    $fallback->shouldNotReceive('import');
    $this->app->instance(\App\Services\ImportNhlHtmlToiShifts::class, $fallback);

    expect(app(ImportNhlShifts::class)->import('2026020001'))->toBe(1);
    $this->assertDatabaseHas('nhl_shifts', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 8478402]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 8478402, 'toi' => 60]);
    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001, 'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        'status' => NhlGameSourceStatus::STATUS_AVAILABLE, 'reason' => null,
    ]);
    Http::assertSentCount(2);
});

it('does not retry permanent shift-chart errors or use fallback data for them', function (int $status): void {
    ($this->insertGame)();
    Http::fake(['https://api.nhle.com/stats/rest/en/shiftcharts*' => Http::response('permanent error', $status)]);
    $fallback = Mockery::mock(\App\Services\ImportNhlHtmlToiShifts::class);
    $fallback->shouldNotReceive('import');
    $this->app->instance(\App\Services\ImportNhlHtmlToiShifts::class, $fallback);

    expect(fn () => app(ImportNhlShifts::class)->import('2026020001'))->toThrow(\Illuminate\Http\Client\RequestException::class);
    Http::assertSentCount(1);
})->with([400, 401, 403, 404, 422]);

it('propagates shift importer programming errors without attempting an HTML fallback', function (): void {
    ($this->insertGame)();
    $fallback = Mockery::mock(\App\Services\ImportNhlHtmlToiShifts::class);
    $fallback->shouldNotReceive('import');
    $this->app->instance(\App\Services\ImportNhlHtmlToiShifts::class, $fallback);
    $importer = new class extends ImportNhlShifts {
        /** Reject malformed application output rather than disguising it as a source outage. */
        public function getAPIDataFullUrl(string $url): array
        {
            throw new \TypeError('Malformed application output');
        }
    };

    expect(fn () => $importer->import('2026020001'))->toThrow(\TypeError::class, 'Malformed application output');
    Http::assertNothingSent();
});

it('classifies Laravel and Guzzle provider failures consistently without reporting them as application bugs', function (string $type, ?int $status, bool $retryable): void {
    $request = new \GuzzleHttp\Psr7\Request('GET', 'https://api.nhle.com/stats/rest/en/shiftcharts');
    $response = $status === null ? null : new \GuzzleHttp\Psr7\Response($status);
    $exception = match ($type) {
        'guzzle' => new \GuzzleHttp\Exception\RequestException('Provider request failed', $request, $response),
        'guzzle_connection' => new \GuzzleHttp\Exception\ConnectException('Connection failed', $request),
        'laravel_connection' => new \Illuminate\Http\Client\ConnectionException('Connection failed'),
        default => new \Illuminate\Http\Client\RequestException(new \Illuminate\Http\Client\Response($response)),
    };
    $previousHub = \Sentry\SentrySdk::getCurrentHub();
    // A hub without a client records no network traffic; restore it even when an assertion fails.
    \Sentry\SentrySdk::setCurrentHub(new \Sentry\State\Hub());
    try {
        $metadata = app(\App\Services\NhlImportFailureReporter::class)->capture($exception, 2026020001, 'shifts', null);
        expect($metadata['failure_category'])->toBe('provider')->and($metadata['retryable'])->toBe($retryable);
    } finally {
        \Sentry\SentrySdk::setCurrentHub($previousHub);
    }
})->with([
    ['guzzle', 524, true], ['guzzle', 429, true], ['guzzle', 403, false], ['guzzle', null, true],
    ['guzzle_connection', null, true], ['laravel_connection', null, true],
    ['laravel', 524, true], ['laravel', 429, true], ['laravel', 404, false],
]);

it('skips missing players from HTML time-on-ice summaries for preseason games', function (): void {
    ($this->insertGame)(2026010001, [
        'game_type' => 1,
        'home_team_id' => 15,
        'home_team_abbrev' => 'WSH',
        'away_team_id' => 7,
        'away_team_abbrev' => 'BUF',
    ]);
    ($this->insertBoxscore)(2026010001, 8480261, [
        'nhl_team_id' => 7,
        'sweater_number' => 65,
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026010001/right-rail' => Http::response([
            'gameReports' => [
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV010001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH010001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/TV010001.HTM' => Http::response(
            '<table><tr><td>65 WEISSBACH, LINUS</td></tr><tr><td>1</td><td>1</td><td>0:00 / 20:00</td><td>1:00 / 19:00</td><td>01:00</td></tr></table>',
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TH010001.HTM' => Http::response('', 200),
    ]);

    $importer = new class extends ImportNhlShifts {
        /**
         * @return array<string,mixed>
         */
        public function getAPIDataFullUrl(string $url): array
        {
            return ['data' => []];
        }
    };

    expect($importer->import('2026010001'))->toBe(1)
        ->and(DB::table('nhl_shifts')->where('nhl_game_id', 2026010001)->count())->toBe(1)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026010001)
            ->where('nhl_player_id', 8480261)
            ->exists())->toBeFalse();

    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026010001,
        'source' => NhlGameSourceStatus::SOURCE_HTML_TOI,
        'status' => NhlGameSourceStatus::STATUS_AVAILABLE,
        'reason' => 'tv_th_fallback',
    ]);
});

it('fails HTML time-on-ice summaries for missing players outside preseason games', function (): void {
    ($this->insertGame)(2026020001, [
        'game_type' => 2,
        'home_team_id' => 15,
        'home_team_abbrev' => 'WSH',
        'away_team_id' => 7,
        'away_team_abbrev' => 'BUF',
    ]);
    ($this->insertBoxscore)(2026020001, 8480261, [
        'nhl_team_id' => 7,
        'sweater_number' => 65,
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM' => Http::response(
            '<table><tr><td>65 WEISSBACH, LINUS</td></tr><tr><td>1</td><td>1</td><td>0:00 / 20:00</td><td>1:00 / 19:00</td><td>01:00</td></tr></table>',
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM' => Http::response('', 200),
    ]);

    $importer = new class extends ImportNhlShifts {
        /**
         * @return array<string,mixed>
         */
        public function getAPIDataFullUrl(string $url): array
        {
            return ['data' => []];
        }
    };

    expect(fn () => $importer->import('2026020001'))
        ->toThrow(RuntimeException::class, 'player 8480261 is missing from players.nhl_id');
});

it('reconciles tiny zero appearance goalie toi artifacts when pbp does not show the goalie in net', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8476914, [
        'first_name' => 'Joonas',
        'last_name' => 'Korpisalo',
        'full_name' => 'Joonas Korpisalo',
        'position' => 'G',
    ]);
    ($this->insertBoxscore)(2026020001, 8476914, [
        'toi' => '00:00',
        'toi_seconds' => 0,
        'shifts' => 0,
        'position' => 'G',
    ]);
    ($this->insertSummary)(2026020001, 8476914, [
        'toi' => 9,
        'shifts' => 1,
    ]);
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '993',
        'period' => 3,
        'period_type' => 'REG',
        'time_in_period' => '03:21',
        'time_remaining' => '16:39',
        'seconds_in_period' => 201,
        'seconds_in_game' => 2601,
        'seconds_remaining' => 999,
        'type_desc_key' => 'hit',
        'sort_order' => 648,
        'hitting_player_id' => 8473419,
        'hittee_player_id' => 8481582,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026020001)
            ->where('nhl_player_id', 8476914)
            ->value('toi'))->toBe(0)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026020001)
            ->where('nhl_player_id', 8476914)
            ->value('shifts'))->toBe(0);
});

it('does not create review deltas for zero appearance goalie toi artifacts at thirty seconds', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8476914, [
        'first_name' => 'Joonas',
        'last_name' => 'Korpisalo',
        'full_name' => 'Joonas Korpisalo',
        'position' => 'G',
    ]);
    ($this->insertBoxscore)(2026020001, 8476914, [
        'toi' => '00:00',
        'toi_seconds' => 0,
        'shifts' => 0,
        'position' => 'G',
    ]);
    ($this->insertSummary)(2026020001, 8476914, [
        'toi' => 30,
        'shifts' => 1,
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026020001)
            ->where('nhl_player_id', 8476914)
            ->value('toi'))->toBe(0);
});

it('lists games with missing source records for admin rerun triage', function (): void {
    $admin = ($this->makeSuperAdmin)();
    ($this->insertGame)();

    DB::table('nhl_game_source_statuses')->insert([
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'empty_shiftcharts',
        'url' => 'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001',
        'details' => json_encode(['data_count' => 0]),
        'checked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($admin)
        ->getJson(route('admin.nhl-game-imports.source-gaps'))
        ->assertOk()
        ->assertJsonPath('gaps.0.game_id', 2026020001)
        ->assertJsonPath('gaps.0.away_team_abbrev', 'MTL')
        ->assertJsonPath('gaps.0.home_team_abbrev', 'TOR')
        ->assertJsonPath('gaps.0.sources.0.source', NhlGameSourceStatus::SOURCE_SHIFTS)
        ->assertJsonPath('gaps.0.sources.0.reason', 'empty_shiftcharts')
        ->assertJsonPath('gaps.0.sources.0.details.data_count', 0);
});

it('requires authentication for source gap admin endpoints', function (): void {
    $this->getJson(route('admin.nhl-game-imports.source-gaps'))
        ->assertUnauthorized();

    $this->postJson(route('admin.nhl-game-imports.source-gaps.rerun', ['gameId' => 2026020001]))
        ->assertUnauthorized();

    $this->postJson(route('admin.nhl-game-imports.games.rerun', ['gameId' => 2026020001]))
        ->assertUnauthorized();
});

it('blocks non-admin users from source gap admin endpoints', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson(route('admin.nhl-game-imports.source-gaps'))
        ->assertForbidden();

    $this->actingAs($user)
        ->postJson(route('admin.nhl-game-imports.source-gaps.rerun', ['gameId' => 2026020001]))
        ->assertForbidden();

    $this->actingAs($user)
        ->postJson(route('admin.nhl-game-imports.games.rerun', ['gameId' => 2026020001]))
        ->assertForbidden();
});

it('queues only shift-derived stages when a missing shifts source recovers', function (): void {
    Bus::fake();
    $admin = ($this->makeSuperAdmin)();
    ($this->insertGame)();
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::SHIFTS => 'skipped',
        NhlImportStages::SHIFT_UNITS => 'skipped',
        NhlImportStages::CONNECT_EVENTS => 'skipped',
        NhlImportStages::HTML_PBP_VERIFY => 'skipped',
        NhlImportStages::SUM_GAME_UNITS => 'skipped',
        NhlImportStages::VALIDATE_SUMMARY => 'completed',
    ]);
    DB::table('nhl_game_source_statuses')->insert([
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_SHIFTS,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'empty_shiftcharts',
        'url' => 'https://example.test/shifts/2026020001',
        'details' => json_encode([]),
        'checked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->fakeSourcePreflight)([]);

    $this->actingAs($admin)
        ->postJson(route('admin.nhl-game-imports.source-gaps.rerun', ['gameId' => 2026020001]))
        ->assertAccepted()
        ->assertJsonPath('status', 'shift_stages_queued')
        ->assertJsonCount(0, 'gaps');

    Bus::assertDispatched(ImportShiftsNhlJob::class);
    Bus::assertNotDispatched(ImportPbpNhlJob::class);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::SHIFTS,
        'status' => 'running',
    ]);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'scheduled',
    ]);
});

it('rebuilds the full game when a missing core source recovers', function (): void {
    Bus::fake();
    $admin = ($this->makeSuperAdmin)();
    ($this->insertGame)();
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'skipped',
        NhlImportStages::SUMMARY => 'skipped',
        NhlImportStages::BOXSCORE => 'skipped',
        NhlImportStages::SHIFTS => 'skipped',
        NhlImportStages::SHIFT_UNITS => 'skipped',
        NhlImportStages::CONNECT_EVENTS => 'skipped',
        NhlImportStages::HTML_PBP_VERIFY => 'skipped',
        NhlImportStages::SUM_GAME_UNITS => 'skipped',
        NhlImportStages::VALIDATE_SUMMARY => 'skipped',
    ]);
    DB::table('nhl_game_source_statuses')->insert([
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_PBP,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'empty_plays',
        'url' => 'https://example.test/pbp/2026020001',
        'details' => json_encode([]),
        'checked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->fakeSourcePreflight)([]);

    $this->actingAs($admin)
        ->postJson(route('admin.nhl-game-imports.source-gaps.rerun', ['gameId' => 2026020001]))
        ->assertAccepted()
        ->assertJsonPath('status', 'game_rebuild_queued')
        ->assertJsonCount(0, 'gaps');

    Bus::assertDispatched(RebuildNhlGameImportJob::class, function (RebuildNhlGameImportJob $job): bool {
        return $job->gameId === 2026020001 && $job->runId === null;
    });
    Bus::assertNotDispatched(PreflightNhlGameImportRebuildJob::class);
    Bus::assertNotDispatched(ImportPbpNhlJob::class);
});

it('keeps a game in source gaps when a rerun still finds a missing core source', function (): void {
    Bus::fake();
    $admin = ($this->makeSuperAdmin)();
    ($this->insertGame)();
    ($this->insertPipeline)(2026020001);
    DB::table('nhl_game_source_statuses')->insert([
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_BOXSCORE,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'empty_player_stats',
        'url' => 'https://example.test/boxscore/2026020001',
        'details' => json_encode([]),
        'checked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->fakeSourcePreflight)([
        NhlGameSourceStatus::SOURCE_BOXSCORE => [
            'status' => NhlGameSourceStatus::STATUS_EMPTY,
            'reason' => 'empty_player_stats',
        ],
    ]);

    $this->actingAs($admin)
        ->postJson(route('admin.nhl-game-imports.source-gaps.rerun', ['gameId' => 2026020001]))
        ->assertAccepted()
        ->assertJsonPath('status', 'source_checked')
        ->assertJsonPath('gaps.0.sources.0.source', NhlGameSourceStatus::SOURCE_BOXSCORE);

    Bus::assertNothingDispatched();
});

it('rebuilds a stopped game import from the admin rerun endpoint', function (): void {
    Bus::fake();
    $admin = ($this->makeSuperAdmin)();
    ($this->insertGame)();
    ($this->fakeSourcePreflight)([]);
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'error',
    ]);

    $this->actingAs($admin)
        ->postJson(route('admin.nhl-game-imports.games.rerun', ['gameId' => 2026020001]))
        ->assertAccepted()
        ->assertJsonPath('status', 'game_rebuild_queued')
        ->assertJsonPath('game_id', 2026020001);

    Bus::assertDispatched(RebuildNhlGameImportJob::class, function (RebuildNhlGameImportJob $job): bool {
        return $job->gameId === 2026020001 && $job->runId === null;
    });
    Bus::assertNotDispatched(PreflightNhlGameImportRebuildJob::class);
    Bus::assertNotDispatched(ImportPbpNhlJob::class);
});

it('writes raw provider troubleshooting files when a game import stage stops', function (): void {
    ($this->insertGame)();
    ($this->insertProgress)(2026020001, NhlImportStages::SUMMARY, 'running');
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/boxscore' => Http::response([
            'playerByGameStats' => ['homeTeam' => ['forwards' => []]],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'plays' => [['eventId' => 1, 'typeDescKey' => 'goal']],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [['playerId' => 8478402, 'shiftNumber' => 1]],
        ]),
    ]);

    $job = new class(2026020001) extends BaseNhlJob {
        protected function stageName(): string
        {
            return \App\Support\NhlImportStages::SUMMARY;
        }

        protected function perform(int $gameId): int
        {
            throw new \RuntimeException('Unable to resolve NHL team id for game 2026020001 PBP summary player 8478402.');
        }
    };

    $job->handle(app(NhlImportOrchestrator::class), app(NhlGameImportEligibility::class));
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    expect(File::exists($directory . '/stoppage_2026020001.md'))->toBeTrue()
        ->and(File::exists($directory . '/raw_boxscore_2026020001.txt'))->toBeTrue()
        ->and(File::exists($directory . '/raw_pbp_2026020001.txt'))->toBeTrue()
        ->and(File::exists($directory . '/raw_shifts_2026020001.txt'))->toBeTrue()
        ->and(File::get($directory . '/stoppage_2026020001.md'))->toContain('summary', 'Unable to resolve NHL team id')
        ->and(File::get($directory . '/raw_boxscore_2026020001.txt'))->toContain('"source": "boxscore"')
        ->and(File::get($directory . '/raw_pbp_2026020001.txt'))->toContain('"source": "pbp"')
        ->and(File::get($directory . '/raw_shifts_2026020001.txt'))->toContain('"source": "shifts"');

    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::SUMMARY,
        'status' => 'error',
    ]);
});

it('persists an invalidated validation with field deltas when truth cannot be determined', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and($validation->mismatch_count)->toBe(1);
    $this->assertDatabaseHas('nhl_game_validation_deltas', [
        'validation_id' => $validation->id,
        'field' => 'goals',
        'severity' => NhlGameValidationDelta::SEVERITY_ERROR,
    ]);
});

it('uses the same invalidated validation status for unresolved preseason field deltas', function (): void {
    ($this->insertGame)(2026010001, ['game_type' => 1]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026010001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026010001, 8478402);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026010001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and($validation->mismatch_count)->toBe(1)
        ->and($validation->approved_at)->toBeNull();
    $this->assertDatabaseHas('nhl_game_validation_deltas', [
        'validation_id' => $validation->id,
        'field' => 'goals',
        'severity' => NhlGameValidationDelta::SEVERITY_ERROR,
    ]);
});

it('invalidates unresolved validation deltas for regular season games', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and($validation->mismatch_count)->toBe(1)
        ->and(File::isDirectory($directory))->toBeTrue();
});

it('approves regular season shift-only deltas after applying official boxscore totals', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 1120,
        'shifts' => 20,
    ]);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';
    File::ensureDirectoryExists($directory);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and($validation->approved_at)->not->toBeNull()
        ->and(File::isDirectory($directory))->toBeFalse();

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'toi' => 1080,
        'shifts' => 18,
    ]);
    expect($validation->deltas()->count())->toBe(0);
});

it('keeps approved status after official boxscore totals have already been applied', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 1120,
        'shifts' => 20,
    ]);

    $firstValidation = app(ValidateNhlGameSummary::class)->validate(2026020001);
    $secondValidation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($firstValidation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($secondValidation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($secondValidation->mismatch_count)->toBe(0);
});

it('invalidates mixed shift and scoring deltas without overwriting summaries', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'goals' => 2,
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 1120,
        'shifts' => 20,
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and($validation->mismatch_count)->toBe(3);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'toi' => 1120,
        'shifts' => 20,
    ]);
});

it('invalidates unresolved validation deltas for playoff games', function (): void {
    ($this->insertGame)(2026030001, ['game_type' => 3]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026030001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026030001, 8478402);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026030001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and($validation->mismatch_count)->toBe(1);
});

it('reconciles goalie shift-count-only deltas when official goalie toi already matches', function (): void {
    ($this->insertGame)(2026010003, ['game_type' => 1]);
    ($this->makePlayer)(8482445, [
        'first_name' => 'Devin',
        'last_name' => 'Cooley',
        'full_name' => 'Devin Cooley',
        'position' => 'G',
    ]);
    ($this->insertBoxscore)(2026010003, 8482445, [
        'position' => 'G',
        'goals' => 0,
        'assists' => 0,
        'points' => 0,
        'sog' => 0,
        'hits' => 0,
        'blocks' => 0,
        'power_play_goals' => 0,
        'toi' => '60:00',
        'toi_seconds' => 3600,
        'shifts' => 0,
        'goals_against' => 3,
        'saves' => 26,
        'shots_against' => 29,
        'ev_saves' => 22,
        'ev_shots_against' => 25,
        'ev_goals_against' => 3,
        'pp_saves' => 4,
        'pp_shots_against' => 4,
        'pp_goals_against' => 0,
        'pk_saves' => 0,
        'pk_shots_against' => 0,
        'pk_goals_against' => 0,
    ]);
    ($this->insertSummary)(2026010003, 8482445, [
        'g' => 0,
        'a' => 0,
        'pts' => 0,
        'sog' => 0,
        'h' => 0,
        'b' => 0,
        'ppg' => 0,
        'toi' => 3600,
        'shifts' => 3,
        'ga' => 3,
        'sv' => 26,
        'sa' => 29,
        'evsv' => 22,
        'evsa' => 25,
        'evga' => 3,
        'ppsv' => 4,
        'ppsa' => 4,
        'ppga' => 0,
        'pksv' => 0,
        'pksa' => 0,
        'pkga' => 0,
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026010003);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and(DB::table('nhl_game_summaries')
            ->where('nhl_game_id', 2026010003)
            ->where('nhl_player_id', 8482445)
            ->value('shifts'))->toBe(3);
});

it('lets preseason invalidated validation jobs complete without failing the stage', function (): void {
    ($this->insertGame)(2026010001, ['game_type' => 1]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026010001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026010001, 8478402);
    ($this->insertProgress)(2026010001, NhlImportStages::VALIDATE_SUMMARY, 'running', ['game_type' => 1]);

    (new ValidateNhlGameSummaryJob(2026010001))->handle(
        app(NhlImportOrchestrator::class),
        app(NhlGameImportEligibility::class)
    );

    $this->assertDatabaseHas('nhl_game_validations', [
        'nhl_game_id' => 2026010001,
        'status' => NhlGameValidation::STATUS_INVALIDATED,
        'mismatch_count' => 1,
    ]);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026010001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('lets shiftchart mismatch validation jobs complete without failing the stage', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 1120,
        'shifts' => 20,
    ]);
    ($this->insertProgress)(2026020001, NhlImportStages::VALIDATE_SUMMARY, 'running');

    (new ValidateNhlGameSummaryJob(2026020001))->handle(
        app(NhlImportOrchestrator::class),
        app(NhlGameImportEligibility::class)
    );

    $this->assertDatabaseHas('nhl_game_validations', [
        'nhl_game_id' => 2026020001,
        'status' => NhlGameValidation::STATUS_APPROVED,
        'mismatch_count' => 0,
    ]);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('lets unresolved regular season validation jobs complete as invalidated', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);
    ($this->insertProgress)(2026020001, NhlImportStages::VALIDATE_SUMMARY, 'running');

    (new ValidateNhlGameSummaryJob(2026020001))->handle(
        app(NhlImportOrchestrator::class),
        app(NhlGameImportEligibility::class)
    );

    $this->assertDatabaseHas('nhl_game_validations', [
        'nhl_game_id' => 2026020001,
        'status' => NhlGameValidation::STATUS_INVALIDATED,
        'mismatch_count' => 1,
    ]);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('writes troubleshooting markdown snapshots when validation is invalidated', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/boxscore' => Http::response([
            'playerByGameStats' => [
                'homeTeam' => [
                    'forwards' => [
                        ['playerId' => 8478402, 'goals' => 2],
                    ],
                ],
            ],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'plays' => [
                ['eventId' => 704, 'typeDescKey' => 'goal'],
            ],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [
                [
                    'playerId' => 8478402,
                    'shiftNumber' => 1,
                    'period' => 1,
                    'startTime' => '00:00',
                    'endTime' => '00:45',
                    'duration' => '00:45',
                    'typeCode' => 517,
                ],
            ],
        ]),
    ]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '704',
        'period' => 3,
        'period_type' => 'REG',
        'time_in_period' => '05:52',
        'time_remaining' => '14:08',
        'seconds_in_period' => 352,
        'seconds_in_game' => 2752,
        'seconds_remaining' => 848,
        'situation_code' => '1541',
        'type_code' => 505,
        'type_desc_key' => 'goal',
        'sort_order' => 638,
        'event_owner_team_id' => 1,
        'scoring_player_id' => 8478402,
        'goalie_in_net_player_id' => 8480981,
        'strength' => 'PP',
        'metadata' => json_encode([
            'details' => ['awaySOG' => 34, 'homeSOG' => 14],
            'event' => ['typeCode' => 505],
        ]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and(File::exists($directory . '/boxscore_2026020001.md'))->toBeTrue()
        ->and(File::exists($directory . '/pbp_2026020001.md'))->toBeTrue()
        ->and(File::exists($directory . '/shifts_2026020001.md'))->toBeTrue()
        ->and(File::exists($directory . '/deltas_2026020001.md'))->toBeTrue()
        ->and(File::exists($directory . '/raw_boxscore_2026020001.txt'))->toBeTrue()
        ->and(File::exists($directory . '/raw_pbp_2026020001.txt'))->toBeTrue()
        ->and(File::exists($directory . '/raw_shifts_2026020001.txt'))->toBeTrue()
        ->and(File::get($directory . '/raw_boxscore_2026020001.txt'))->toContain('"source": "boxscore"', 'gamecenter/2026020001/boxscore')
        ->and(File::get($directory . '/raw_pbp_2026020001.txt'))->toContain('"source": "pbp"', 'gamecenter/2026020001/play-by-play')
        ->and(File::get($directory . '/raw_shifts_2026020001.txt'))->toContain('"source": "shifts"', 'shiftcharts?cayenneExp=gameId=2026020001')
        ->and(File::get($directory . '/pbp_2026020001.md'))->toContain('Counts SOG', '704');
});

it('includes linked unit context for plus-minus troubleshooting snapshots', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['plus_minus' => 1]);
    ($this->insertSummary)(2026020001, 8478402, ['plus_minus' => 0]);

    $playId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '746',
        'period' => 2,
        'period_type' => 'REG',
        'time_in_period' => '14:20',
        'time_remaining' => '05:40',
        'seconds_in_period' => 860,
        'seconds_in_game' => 2060,
        'seconds_remaining' => 1540,
        'situation_code' => '1551',
        'type_code' => 505,
        'type_desc_key' => 'goal',
        'sort_order' => 510,
        'event_owner_team_id' => 1,
        'scoring_player_id' => 8478402,
        'strength' => 'EV',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'composition_hash' => 'plus-minus-unit',
        'composition_player_ids' => json_encode([8478402]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_unit_players')->insert([
        'unit_id' => $unitId,
        'player_id' => $player->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unitShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'period' => 2,
        'start_time' => '14:08',
        'end_time' => '15:24',
        'start_game_seconds' => 2048,
        'end_game_seconds' => 2124,
        'seconds' => 76,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $playId,
        'unit_shift_id' => $unitShiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    expect($validation->status)->toBe(NhlGameValidation::STATUS_INVALIDATED)
        ->and(File::get($directory . '/pbp_2026020001.md'))
        ->toContain('Plus/Minus Linked Goal Context', '746', 'Test Player (8478402)', '+1');
});

it('replaces stale deltas on rerun', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    app(ValidateNhlGameSummary::class)->validate(2026020001);
    expect(File::isDirectory($directory))->toBeTrue();

    DB::table('nhl_boxscores')->where('nhl_game_id', 2026020001)->update(['goals' => 1]);
    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and(DB::table('nhl_game_validation_deltas')->where('validation_id', $validation->id)->count())->toBe(0)
        ->and(File::isDirectory($directory))->toBeFalse();
});

it('updates game summary time on ice and shifts after importing raw shifts', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);

    DB::table('nhl_shifts')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 0,
        'period' => 1,
        'start_time' => '06:18',
        'end_time' => '06:18',
        'duration' => '00:00',
        'shift_start_seconds' => 378,
        'shift_end_seconds' => 378,
        'shift_duration_seconds' => 0,
        'team_abbrev' => 'TOR',
        'team_name' => 'Toronto Maple Leafs',
        'first_name' => 'Test',
        'last_name' => 'Player',
        'event_description' => 'PPG',
        'event_details' => 'Primary Assist',
        'type_code' => 810,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 1,
                        'period' => 1,
                        'startTime' => '00:00',
                        'endTime' => '00:45',
                        'duration' => '00:45',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 10,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 4,
                        'period' => 1,
                        'startTime' => '00:30',
                        'endTime' => '00:45',
                        'duration' => '00:15',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 15,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 2,
                        'period' => 1,
                        'startTime' => '02:00',
                        'endTime' => '02:45',
                        'duration' => '00:45',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 20,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 3,
                        'period' => 1,
                        'startTime' => '02:00',
                        'endTime' => '03:00',
                        'duration' => '01:00',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 20,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 5,
                        'period' => 1,
                        'startTime' => '03:59',
                        'endTime' => '04:01',
                        'duration' => '00:02',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 30,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 5,
                        'period' => 2,
                        'startTime' => '00:10',
                        'endTime' => '00:40',
                        'duration' => '00:30',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventNumber' => 31,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8478402,
                        'shiftNumber' => 0,
                        'period' => 1,
                        'startTime' => '06:18',
                        'endTime' => '06:18',
                        'duration' => '00:00',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Test',
                        'lastName' => 'Player',
                        'eventDescription' => 'PPG',
                        'eventDetails' => 'Primary Assist',
                        'typeCode' => 810,
                    ],
                ],
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(3);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'nhl_team_id' => 1,
        'toi' => 120,
        'shifts' => 3,
    ]);

    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 0,
        'event_description' => 'PPG',
    ]);

    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 3,
        'event_number' => 20,
    ]);

    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 4,
        'event_number' => 15,
    ]);

    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 5,
        'event_number' => 30,
    ]);

    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 2,
        'event_number' => 20,
        'shift_end_seconds' => 165,
    ]);

    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 5,
        'event_number' => 31,
        'shift_end_seconds' => 1240,
    ]);
});

it('ignores shiftchart rows for teams outside the imported game', function (): void {
    ($this->insertGame)(2025020565, [
        'season_id' => '20252026',
        'game_date' => '2025-12-21',
        'game_dow' => 'Sun',
        'game_month' => 'Dec',
        'home_team_id' => 1,
        'home_team_abbrev' => 'NJD',
        'away_team_id' => 7,
        'away_team_abbrev' => 'BUF',
    ]);
    ($this->makePlayer)(8484145, [
        'first_name' => 'Zach',
        'last_name' => 'Benson',
        'full_name' => 'Zach Benson',
        'team_abbrev' => 'BUF',
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    [
                        'playerId' => 8474565,
                        'shiftNumber' => 1,
                        'period' => 1,
                        'startTime' => '00:00',
                        'endTime' => '00:36',
                        'duration' => '00:36',
                        'teamAbbrev' => 'VGK',
                        'teamName' => 'Vegas Golden Knights',
                        'firstName' => 'Alex',
                        'lastName' => 'Pietrangelo',
                        'eventNumber' => 7,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8484801,
                        'shiftNumber' => 1,
                        'period' => 1,
                        'startTime' => '00:00',
                        'endTime' => '00:40',
                        'duration' => '00:40',
                        'teamAbbrev' => 'SJS',
                        'teamName' => 'San Jose Sharks',
                        'firstName' => 'Macklin',
                        'lastName' => 'Celebrini',
                        'eventNumber' => 8,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8484145,
                        'shiftNumber' => 1,
                        'period' => 1,
                        'startTime' => '00:00',
                        'endTime' => '00:45',
                        'duration' => '00:45',
                        'teamAbbrev' => 'BUF',
                        'teamName' => 'Buffalo Sabres',
                        'firstName' => 'Zach',
                        'lastName' => 'Benson',
                        'eventNumber' => 9,
                        'typeCode' => 517,
                    ],
                ],
            ];
        }
    };

    expect($importer->import('2025020565'))->toBe(1);

    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2025020565,
        'nhl_player_id' => 8484145,
        'team_abbrev' => 'BUF',
        'shift_duration_seconds' => 45,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2025020565,
        'team_abbrev' => 'VGK',
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2025020565,
        'team_abbrev' => 'SJS',
    ]);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2025020565,
        'nhl_player_id' => 8484145,
        'nhl_team_id' => 7,
        'toi' => 45,
        'shifts' => 1,
    ]);
});

it('drops shiftchart-only players missing from both boxscore and pbp', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8477939, [
        'first_name' => 'William',
        'last_name' => 'Nylander',
        'full_name' => 'William Nylander',
        'team_abbrev' => 'TOR',
    ]);
    ($this->makePlayer)(8479423, [
        'first_name' => 'Alexander',
        'last_name' => 'Nylander',
        'full_name' => 'Alexander Nylander',
        'team_abbrev' => 'TOR',
    ]);
    ($this->makePlayer)(8480001, [
        'first_name' => 'Pbp',
        'last_name' => 'Only',
        'full_name' => 'Pbp Only',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2026020001, 8477939, [
        'toi' => '02:47',
        'toi_seconds' => 167,
        'shifts' => 4,
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => 54,
            'period' => 1,
            'time_in_period' => '00:25',
            'seconds_in_period' => 25,
            'seconds_in_game' => 25,
            'type_desc_key' => 'shot-on-goal',
            'shooting_player_id' => 8477939,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => 55,
            'period' => 1,
            'time_in_period' => '01:20',
            'seconds_in_period' => 80,
            'seconds_in_game' => 80,
            'type_desc_key' => 'hit',
            'hitting_player_id' => 8480001,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(8477939, 'William', 1, '00:25', '01:17', '00:52', 54),
                    $this->shift(8477939, 'William', 2, '02:52', '03:45', '00:53', 88),
                    $this->shift(8477939, 'William', 3, '06:12', '06:39', '00:27', 146),
                    $this->shift(8477939, 'William', 4, '07:13', '07:48', '00:35', 301),
                    $this->shift(8479423, 'Alexander', 1, '00:25', '01:17', '00:52', 54),
                    $this->shift(8479423, 'Alexander', 2, '02:52', '03:45', '00:53', 88),
                    $this->shift(8479423, 'Alexander', 3, '06:12', '06:39', '00:27', 146),
                    $this->shift(8479423, 'Alexander', 4, '07:13', '07:48', '00:35', 301),
                    $this->shift(8480001, 'Pbp', 1, '01:20', '01:50', '00:30', 55),
                ],
            ];
        }

        /**
         * @return array<string,mixed>
         */
        private function shift(
            int $playerId,
            string $firstName,
            int $shiftNumber,
            string $start,
            string $end,
            string $duration,
            int $eventNumber
        ): array {
            return [
                'gameId' => 2026020001,
                'playerId' => $playerId,
                'shiftNumber' => $shiftNumber,
                'period' => 1,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => $firstName,
                'lastName' => 'Nylander',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(4);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8477939,
        'toi' => 167,
        'shifts' => 4,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8479423,
    ]);
    $this->assertDatabaseMissing('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8479423,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8480001,
    ]);
});

it('drops goalie shiftchart artifacts when pbp proves the goalie was empty net after a goal', function (): void {
    ($this->insertGame)(2025020031, [
        'season_id' => '20252026',
        'game_date' => '2025-10-11',
        'game_dow' => 'Sat',
        'game_month' => 'Oct',
        'home_team_id' => 16,
        'home_team_abbrev' => 'CHI',
        'away_team_id' => 8,
        'away_team_abbrev' => 'MTL',
    ]);
    ($this->makePlayer)(8481519, [
        'first_name' => 'Spencer',
        'last_name' => 'Knight',
        'full_name' => 'Spencer Knight',
        'position' => 'G',
        'team_abbrev' => 'CHI',
    ]);
    ($this->insertBoxscore)(2025020031, 8481519, [
        'nhl_team_id' => 16,
        'toi' => '59:45',
        'toi_seconds' => 3585,
        'shifts' => 0,
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2025020031,
            'nhl_player_id' => 8471675,
            'event_owner_team_id' => 8,
            'period' => 3,
            'time_in_period' => '19:45',
            'seconds_in_period' => 1185,
            'seconds_in_game' => 3585,
            'type_desc_key' => 'goal',
            'situation_code' => '1551',
            'sort_order' => 1108,
            'goalie_in_net_player_id' => 8481519,
            'shot_type' => 'wrist',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2025020031,
            'nhl_player_id' => 8484185,
            'event_owner_team_id' => 16,
            'period' => 3,
            'time_in_period' => '19:45',
            'seconds_in_period' => 1185,
            'seconds_in_game' => 3585,
            'type_desc_key' => 'faceoff',
            'situation_code' => '1560',
            'sort_order' => 1109,
            'goalie_in_net_player_id' => null,
            'shot_type' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 1, '00:00', '20:00', '20:00', 6),
                    $this->shift(2, 2, '00:00', '20:00', '20:00', 435),
                    $this->shift(3, 3, '00:00', '19:45', '19:45', 832),
                    $this->shift(4, 3, '19:45', '20:00', '00:15', 1112),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, int $period, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8481519,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'CHI',
                'teamName' => 'Chicago Blackhawks',
                'firstName' => 'Spencer',
                'lastName' => 'Knight',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2025020031'))->toBe(3);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2025020031,
        'nhl_player_id' => 8481519,
        'nhl_team_id' => 16,
        'toi' => 3585,
        'shifts' => 3,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2025020031,
        'nhl_player_id' => 8481519,
        'shift_number' => 4,
        'event_number' => 1112,
    ]);
});

it('trims overtime shiftchart rows after pbp proves the game ended early', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478048, [
        'first_name' => 'Igor',
        'last_name' => 'Shesterkin',
        'full_name' => 'Igor Shesterkin',
        'position' => 'G',
        'team_abbrev' => 'MTL',
    ]);
    ($this->makePlayer)(8481533, [
        'first_name' => 'Trevor',
        'last_name' => 'Zegras',
        'full_name' => 'Trevor Zegras',
        'team_abbrev' => 'TOR',
    ]);
    ($this->makePlayer)(8482118, [
        'first_name' => 'Sam',
        'last_name' => 'Colangelo',
        'full_name' => 'Sam Colangelo',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2026020001, 8478048, [
        'nhl_team_id' => 2,
        'toi' => '00:59',
        'toi_seconds' => 59,
        'shifts' => 0,
        'position' => 'G',
    ]);
    ($this->insertBoxscore)(2026020001, 8481533, [
        'toi' => '00:59',
        'toi_seconds' => 59,
        'shifts' => 1,
    ]);
    ($this->insertBoxscore)(2026020001, 8482118, [
        'toi' => '00:59',
        'toi_seconds' => 59,
        'shifts' => 1,
    ]);

    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => 1082,
            'period' => 4,
            'period_type' => 'OT',
            'time_in_period' => '00:59',
            'time_remaining' => '04:01',
            'seconds_in_period' => 59,
            'seconds_remaining' => 241,
            'seconds_in_game' => 3659,
            'type_desc_key' => 'goal',
            'situation_code' => '1331',
            'sort_order' => 821,
            'goalie_in_net_player_id' => 8478048,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => 370,
            'period' => 4,
            'period_type' => 'OT',
            'time_in_period' => '00:59',
            'time_remaining' => '04:01',
            'seconds_in_period' => 59,
            'seconds_remaining' => 241,
            'seconds_in_game' => 3659,
            'type_desc_key' => 'game-end',
            'situation_code' => '0431',
            'sort_order' => 826,
            'goalie_in_net_player_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(8478048, 'Igor', 'Shesterkin', 'MTL', 1, '00:00', '05:00', '05:00', 1081),
                    $this->shift(8481533, 'Trevor', 'Zegras', 'TOR', 1, '00:00', '00:59', '00:59', 1082),
                    $this->shift(8481533, 'Trevor', 'Zegras', 'TOR', 2, '00:59', '05:00', '04:01', 1083),
                    $this->shift(8482118, 'Sam', 'Colangelo', 'TOR', 1, '00:00', '00:59', '00:59', 1082),
                    $this->shift(8482118, 'Sam', 'Colangelo', 'TOR', 2, '00:59', '05:00', '04:01', 1083),
                ],
            ];
        }

        /**
         * @return array<string,mixed>
         */
        private function shift(
            int $playerId,
            string $firstName,
            string $lastName,
            string $teamAbbrev,
            int $shiftNumber,
            string $start,
            string $end,
            string $duration,
            int $eventNumber
        ): array {
            return [
                'gameId' => 2026020001,
                'playerId' => $playerId,
                'shiftNumber' => $shiftNumber,
                'period' => 4,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => $teamAbbrev,
                'teamName' => $teamAbbrev,
                'firstName' => $firstName,
                'lastName' => $lastName,
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(3);

    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478048,
        'shift_number' => 1,
        'end_time' => '00:59',
        'duration' => '00:59',
        'shift_duration_seconds' => 59,
    ]);
    foreach ([8481533, 8482118] as $playerId) {
        $this->assertDatabaseMissing('nhl_shifts', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'event_number' => 1083,
        ]);
        $this->assertDatabaseHas('nhl_game_summaries', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'toi' => 59,
            'shifts' => 1,
        ]);
    }
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478048,
        'toi' => 59,
    ]);
});

it('drops a malformed goalie shift row when official goalie toi exactly proves the overage', function (): void {
    ($this->insertGame)(2025020634, [
        'season_id' => '20252026',
        'game_date' => '2026-01-06',
        'game_dow' => 'Tue',
        'game_month' => 'Jan',
        'home_team_id' => 10,
        'home_team_abbrev' => 'TOR',
        'away_team_id' => 52,
        'away_team_abbrev' => 'WPG',
    ]);
    ($this->makePlayer)(8483710, [
        'first_name' => 'Dennis',
        'last_name' => 'Hildeby',
        'full_name' => 'Dennis Hildeby',
        'position' => 'G',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2025020634, 8483710, [
        'nhl_team_id' => 10,
        'toi' => '34:36',
        'toi_seconds' => 2076,
        'shifts' => 0,
        'position' => 'G',
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 2, '05:24', '20:00', '14:36', 608),
                    $this->shift(2, 2, '00:00', '13:31', '04:43', null),
                    $this->shift(2, 3, '00:00', '20:00', '20:00', 812),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(
            int $shiftNumber,
            int $period,
            string $start,
            string $end,
            string $duration,
            ?int $eventNumber
        ): array {
            return [
                'playerId' => 8483710,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Dennis',
                'lastName' => 'Hildeby',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2025020634'))->toBe(2);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2025020634,
        'nhl_player_id' => 8483710,
        'nhl_team_id' => 10,
        'toi' => 2076,
        'shifts' => 2,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2025020634,
        'nhl_player_id' => 8483710,
        'shift_number' => 2,
        'period' => 2,
        'shift_duration_seconds' => 283,
    ]);
});

it('keeps goalie shift rows when no suspicious row exactly reconciles official goalie toi', function (): void {
    ($this->insertGame)(2025020635, [
        'season_id' => '20252026',
        'game_date' => '2026-01-06',
        'game_dow' => 'Tue',
        'game_month' => 'Jan',
        'home_team_id' => 10,
        'home_team_abbrev' => 'TOR',
        'away_team_id' => 52,
        'away_team_abbrev' => 'WPG',
    ]);
    ($this->makePlayer)(8483711, [
        'first_name' => 'Sample',
        'last_name' => 'Goalie',
        'full_name' => 'Sample Goalie',
        'position' => 'G',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2025020635, 8483711, [
        'nhl_team_id' => 10,
        'toi' => '34:35',
        'toi_seconds' => 2075,
        'shifts' => 0,
        'position' => 'G',
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 2, '05:24', '20:00', '14:36', 608),
                    $this->shift(2, 2, '00:00', '13:31', '04:43', null),
                    $this->shift(2, 3, '00:00', '20:00', '20:00', 812),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(
            int $shiftNumber,
            int $period,
            string $start,
            string $end,
            string $duration,
            ?int $eventNumber
        ): array {
            return [
                'playerId' => 8483711,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Sample',
                'lastName' => 'Goalie',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2025020635'))->toBe(3);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2025020635,
        'nhl_player_id' => 8483711,
        'nhl_team_id' => 10,
        'toi' => 2359,
        'shifts' => 3,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2025020635,
        'nhl_player_id' => 8483711,
        'shift_number' => 2,
        'period' => 2,
        'shift_duration_seconds' => 283,
    ]);
});

it('reconciles shiftchart artifacts against boxscore shift targets when available', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8476473, [
        'first_name' => 'Connor',
        'last_name' => 'Murphy',
        'full_name' => 'Connor Murphy',
    ]);
    ($this->makePlayer)(8475718, [
        'first_name' => 'Justin',
        'last_name' => 'Holl',
        'full_name' => 'Justin Holl',
    ]);
    ($this->insertBoxscore)(2026020001, 8476473, [
        'toi' => '01:21',
        'toi_seconds' => 81,
        'shifts' => 2,
    ]);
    ($this->insertBoxscore)(2026020001, 8475718, [
        'toi' => '01:00',
        'toi_seconds' => 60,
        'shifts' => 1,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    [
                        'playerId' => 8476473,
                        'shiftNumber' => 1,
                        'period' => 3,
                        'startTime' => '18:00',
                        'endTime' => '19:00',
                        'duration' => '01:00',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Connor',
                        'lastName' => 'Murphy',
                        'eventNumber' => 900,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8476473,
                        'shiftNumber' => 2,
                        'period' => 3,
                        'startTime' => '19:29',
                        'endTime' => '20:00',
                        'duration' => '00:31',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Connor',
                        'lastName' => 'Murphy',
                        'eventNumber' => 1026,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8476473,
                        'shiftNumber' => 3,
                        'period' => 3,
                        'startTime' => '19:39',
                        'endTime' => '20:00',
                        'duration' => '00:21',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Connor',
                        'lastName' => 'Murphy',
                        'eventNumber' => 1020,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8475718,
                        'shiftNumber' => 1,
                        'period' => 3,
                        'startTime' => '18:00',
                        'endTime' => '19:00',
                        'duration' => '01:00',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Justin',
                        'lastName' => 'Holl',
                        'eventNumber' => 900,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8475718,
                        'shiftNumber' => 2,
                        'period' => 3,
                        'startTime' => '19:08',
                        'endTime' => '19:11',
                        'duration' => '00:03',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Justin',
                        'lastName' => 'Holl',
                        'eventNumber' => 1024,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8475718,
                        'shiftNumber' => 3,
                        'period' => 3,
                        'startTime' => '19:15',
                        'endTime' => '19:24',
                        'duration' => '00:09',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Justin',
                        'lastName' => 'Holl',
                        'eventNumber' => 1025,
                        'typeCode' => 517,
                    ],
                    [
                        'playerId' => 8475718,
                        'shiftNumber' => 4,
                        'period' => 3,
                        'startTime' => '19:52',
                        'endTime' => '20:00',
                        'duration' => '00:08',
                        'teamAbbrev' => 'TOR',
                        'teamName' => 'Toronto Maple Leafs',
                        'firstName' => 'Justin',
                        'lastName' => 'Holl',
                        'eventNumber' => 1028,
                        'typeCode' => 517,
                    ],
                ],
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(3);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8476473,
        'toi' => 91,
        'shifts' => 2,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8476473,
        'shift_number' => 2,
        'event_number' => 1026,
        'shift_duration_seconds' => 31,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8476473,
        'shift_number' => 3,
        'event_number' => 1020,
    ]);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8475718,
        'toi' => 60,
        'shifts' => 1,
    ]);
    foreach ([1024, 1025, 1028] as $eventNumber) {
        $this->assertDatabaseMissing('nhl_shifts', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => 8475718,
            'event_number' => $eventNumber,
        ]);
    }
});

it('drops skater shiftchart artifacts inside a committed major penalty window', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8473994, [
        'first_name' => 'Jamie',
        'last_name' => 'Benn',
        'full_name' => 'Jamie Benn',
    ]);
    ($this->insertBoxscore)(2026020001, 8473994, [
        'toi' => '12:38',
        'toi_seconds' => 758,
        'shifts' => 17,
        'penalty_minutes' => 7,
    ]);

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => 25,
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '12:45',
        'seconds_in_period' => 765,
        'seconds_in_game' => 765,
        'type_desc_key' => 'penalty',
        'desc_key' => 'fighting',
        'committed_by_player_id' => 8473994,
        'drawn_by_player_id' => 8477507,
        'duration' => 5,
        'penalty_type_code' => 'MAJ',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 1, '00:25', '00:44', '00:19', 105),
                    $this->shift(2, 1, '02:21', '03:02', '00:41', 128),
                    $this->shift(3, 1, '05:05', '05:46', '00:41', 216),
                    $this->shift(4, 1, '08:29', '09:13', '00:44', 249),
                    $this->shift(5, 1, '12:01', '12:45', '00:44', 285),
                    $this->shift(6, 1, '13:09', '13:46', '00:37', 455),
                    $this->shift(7, 1, '13:49', '14:45', '00:56', 468),
                    $this->shift(8, 2, '02:30', '03:40', '01:10', 648),
                    $this->shift(9, 2, '05:18', '06:25', '01:07', 676),
                    $this->shift(10, 2, '09:02', '09:57', '00:55', 724),
                    $this->shift(11, 2, '12:37', '13:13', '00:36', 764),
                    $this->shift(12, 2, '13:42', '14:15', '00:33', 779),
                    $this->shift(13, 2, '17:34', '18:00', '00:26', 819),
                    $this->shift(14, 3, '01:16', '02:08', '00:52', 864),
                    $this->shift(15, 3, '04:05', '04:45', '00:40', 906),
                    $this->shift(16, 3, '07:21', '08:16', '00:55', 947),
                    $this->shift(17, 3, '10:53', '11:29', '00:36', 994),
                    $this->shift(18, 3, '14:11', '15:04', '00:53', 1087),
                    $this->shift(19, 3, '19:14', '20:00', '00:46', 1148),
                ],
            ];
        }

        /**
         * @return array<string,mixed>
         */
        private function shift(
            int $shiftNumber,
            int $period,
            string $start,
            string $end,
            string $duration,
            int $eventNumber
        ): array {
            return [
                'gameId' => 2026020001,
                'playerId' => 8473994,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Jamie',
                'lastName' => 'Benn',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(17);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8473994,
        'toi' => 758,
        'shifts' => 17,
    ]);
    foreach ([455, 468] as $eventNumber) {
        $this->assertDatabaseMissing('nhl_shifts', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => 8473994,
            'event_number' => $eventNumber,
        ]);
    }
});

it('uses a contained alternate shift row when it exactly reconciles boxscore time on ice', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8475786, [
        'first_name' => 'Zach',
        'last_name' => 'Hyman',
        'full_name' => 'Zach Hyman',
    ]);
    ($this->insertBoxscore)(2026020001, 8475786, [
        'toi' => '15:42',
        'toi_seconds' => 942,
        'shifts' => 17,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 1, '02:00', '02:27', '00:27', 71),
                    $this->shift(2, 1, '05:00', '06:17', '01:17', 105),
                    $this->shift(3, 1, '09:28', '10:30', '01:02', 215),
                    $this->shift(4, 1, '14:35', '16:08', '01:33', 339),
                    $this->shift(5, 1, '17:18', '18:45', '01:27', 421),
                    $this->shift(6, 2, '01:28', '02:13', '00:45', 527),
                    $this->shift(7, 2, '05:07', '06:08', '01:01', 576),
                    $this->shift(8, 2, '09:01', '09:41', '00:40', 625),
                    $this->shift(9, 2, '10:37', '12:04', '01:27', 647),
                    $this->shift(10, 2, '14:22', '15:06', '00:44', 705),
                    $this->shift(11, 2, '16:19', '16:35', '00:16', 724),
                    $this->shift(12, 2, '19:34', '20:00', '00:26', 811),
                    $this->shift(13, 3, '01:15', '02:03', '00:48', 833),
                    $this->shift(14, 3, '03:55', '04:49', '00:54', 923),
                    $this->shift(15, 3, '08:44', '09:28', '00:44', 980),
                    $this->shift(15, 3, '08:45', '09:05', '00:20', 856),
                    $this->shift(16, 3, '12:59', '14:58', '01:59', 1035),
                    $this->shift(17, 3, '17:11', '17:47', '00:36', 1090),
                ],
            ];
        }

        /**
         * @return array<string,mixed>
         */
        private function shift(
            int $shiftNumber,
            int $period,
            string $start,
            string $end,
            string $duration,
            int $eventNumber
        ): array {
            return [
                'gameId' => 2026020001,
                'playerId' => 8475786,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Zach',
                'lastName' => 'Hyman',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(17);

    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8475786,
        'toi' => 942,
        'shifts' => 17,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8475786,
        'shift_number' => 15,
        'event_number' => 856,
        'shift_duration_seconds' => 20,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8475786,
        'shift_number' => 15,
        'event_number' => 980,
    ]);
});

it('uses a duplicate shift alternative when it exactly fixes boxscore time on ice undercount', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8484471, [
        'first_name' => 'Emmitt',
        'last_name' => 'Finnie',
        'full_name' => 'Emmitt Finnie',
    ]);
    ($this->insertBoxscore)(2026020001, 8484471, [
        'toi' => '01:51',
        'toi_seconds' => 111,
        'shifts' => 2,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, '00:00', '01:00', '01:00', 100),
                    $this->shift(2, '05:57', '06:46', '00:49', 563),
                    $this->shift(2, '05:57', '06:48', '00:51', 563),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8484471,
                'shiftNumber' => $shiftNumber,
                'period' => 2,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Emmitt',
                'lastName' => 'Finnie',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(2);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8484471,
        'toi' => 111,
        'shifts' => 2,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8484471,
        'event_number' => 563,
        'shift_duration_seconds' => 51,
    ]);
});

it('uses a shorter duplicate shift alternative when it exactly fixes boxscore time on ice overcount', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8482142, [
        'first_name' => 'Jamie',
        'last_name' => 'Drysdale',
        'full_name' => 'Jamie Drysdale',
    ]);
    ($this->insertBoxscore)(2026020001, 8482142, [
        'toi' => '01:41',
        'toi_seconds' => 101,
        'shifts' => 2,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, '00:00', '01:00', '01:00', 100),
                    $this->shift(27, '01:30', '02:17', '00:47', 1220),
                    $this->shift(27, '01:30', '02:11', '00:41', 1220),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8482142,
                'shiftNumber' => $shiftNumber,
                'period' => 4,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Jamie',
                'lastName' => 'Drysdale',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(2);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8482142,
        'toi' => 101,
        'shifts' => 2,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8482142,
        'event_number' => 1220,
        'shift_duration_seconds' => 41,
    ]);
});

it('keeps the selected duplicate shift when it already matches official boxscore totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8481542, [
        'first_name' => 'Moritz',
        'last_name' => 'Seider',
        'full_name' => 'Moritz Seider',
    ]);
    ($this->insertBoxscore)(2026020001, 8481542, [
        'toi' => '01:49',
        'toi_seconds' => 109,
        'shifts' => 2,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, '00:00', '01:00', '01:00', 100),
                    $this->shift(14, '06:43', '07:32', '00:49', 572),
                    $this->shift(14, '06:43', '07:34', '00:51', 572),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8481542,
                'shiftNumber' => $shiftNumber,
                'period' => 2,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Moritz',
                'lastName' => 'Seider',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(2);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8481542,
        'toi' => 109,
        'shifts' => 2,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8481542,
        'event_number' => 572,
        'shift_duration_seconds' => 49,
    ]);
});

it('does not guess between duplicate shift alternatives when none exactly matches boxscore totals', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8484387, [
        'first_name' => 'Matvei',
        'last_name' => 'Michkov',
        'full_name' => 'Matvei Michkov',
    ]);
    ($this->insertBoxscore)(2026020001, 8484387, [
        'toi' => '01:50',
        'toi_seconds' => 110,
        'shifts' => 2,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, '00:00', '01:00', '01:00', 100),
                    $this->shift(20, '01:28', '02:17', '00:49', 1218),
                    $this->shift(20, '01:28', '02:19', '00:51', 1218),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8484387,
                'shiftNumber' => $shiftNumber,
                'period' => 4,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Matvei',
                'lastName' => 'Michkov',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(2);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8484387,
        'toi' => 109,
        'shifts' => 2,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8484387,
        'event_number' => 1218,
        'shift_duration_seconds' => 49,
    ]);
});

it('drops a thirty-second-or-less shift artifact when it exactly matches boxscore overage', function (): void {
    ($this->insertGame)(2026020001, [
        'home_team_id' => 17,
        'home_team_abbrev' => 'DET',
    ]);
    ($this->makePlayer)(8477456, [
        'first_name' => 'J.T.',
        'last_name' => 'Compher',
        'full_name' => 'J.T. Compher',
    ]);
    ($this->insertBoxscore)(2026020001, 8477456, [
        'toi' => '11:05',
        'toi_seconds' => 665,
        'shifts' => 16,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            $rows = [];
            $rows[] = $this->shift(1, 1, '00:00', '00:39', '00:39', 54);
            $rows[] = $this->shift(2, 1, '02:43', '03:19', '00:36', 135);
            $rows[] = $this->shift(3, 1, '05:58', '07:12', '01:14', 188);
            $rows[] = $this->shift(4, 1, '13:27', '14:11', '00:44', 332);
            $rows[] = $this->shift(5, 1, '18:28', '18:47', '00:19', 455);
            $rows[] = $this->shift(6, 2, '02:51', '03:25', '00:34', 613);
            $rows[] = $this->shift(7, 2, '04:34', '05:09', '00:35', 633);
            $rows[] = $this->shift(8, 2, '06:19', '07:08', '00:49', 646);
            $rows[] = $this->shift(9, 2, '11:08', '12:32', '01:24', 700);
            $rows[] = $this->shift(10, 2, '16:19', '17:12', '00:53', 756);
            $rows[] = $this->shift(11, 2, '19:36', '20:00', '00:24', 855);
            $rows[] = $this->shift(12, 3, '00:00', '00:46', '00:46', 860);
            $rows[] = $this->shift(13, 3, '02:52', '03:33', '00:41', 894);
            $rows[] = $this->shift(14, 3, '11:37', '12:37', '01:00', 1050);
            $rows[] = $this->shift(15, 3, '16:18', '16:36', '00:18', 1103);
            $rows[] = $this->shift(16, 3, '16:37', '17:06', '00:29', 1114);
            $rows[] = $this->shift(17, 4, '01:43', '01:52', '00:09', 1177);

            return ['data' => $rows];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, int $period, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8477456,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'DET',
                'teamName' => 'Detroit Red Wings',
                'firstName' => 'J.T.',
                'lastName' => 'Compher',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(16);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8477456,
        'toi' => 665,
        'shifts' => 16,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8477456,
        'event_number' => 1114,
    ]);
});

it('keeps a short reused shift number when official targets prove it is valid', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8481532, [
        'first_name' => 'Alex',
        'last_name' => 'Turcotte',
        'full_name' => 'Alex Turcotte',
    ]);
    ($this->insertBoxscore)(2026020001, 8481532, [
        'toi' => '12:24',
        'toi_seconds' => 744,
        'shifts' => 20,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, 1, '01:25', '01:46', '00:21', 76),
                    $this->shift(2, 1, '04:09', '05:01', '00:52', 167),
                    $this->shift(3, 1, '08:45', '09:34', '00:49', 242),
                    $this->shift(4, 1, '11:39', '12:37', '00:58', 331),
                    $this->shift(5, 1, '15:34', '16:17', '00:43', 384),
                    $this->shift(6, 1, '19:58', '20:00', '00:02', 258),
                    $this->shift(6, 2, '01:27', '02:16', '00:49', 569),
                    $this->shift(8, 2, '04:01', '04:37', '00:36', 606),
                    $this->shift(9, 2, '06:33', '07:27', '00:54', 642),
                    $this->shift(10, 2, '11:30', '12:11', '00:41', 763),
                    $this->shift(11, 2, '14:39', '14:51', '00:12', 796),
                    $this->shift(12, 2, '18:40', '19:10', '00:30', 853),
                    $this->shift(12, 3, '01:26', '01:51', '00:25', 890),
                    $this->shift(14, 3, '05:13', '05:43', '00:30', 1044),
                    $this->shift(15, 3, '06:37', '07:35', '00:58', 1068),
                    $this->shift(16, 3, '11:18', '11:55', '00:37', 1143),
                    $this->shift(17, 3, '13:38', '14:07', '00:29', 1181),
                    $this->shift(18, 3, '14:22', '15:30', '01:08', 1199),
                    $this->shift(19, 3, '15:36', '15:54', '00:18', 1215),
                    $this->shift(20, 3, '17:11', '17:43', '00:32', 1237),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, int $period, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8481532,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'TOR',
                'teamName' => 'Toronto Maple Leafs',
                'firstName' => 'Alex',
                'lastName' => 'Turcotte',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(20);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8481532,
        'toi' => 744,
        'shifts' => 20,
    ]);
    $this->assertDatabaseHas('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8481532,
        'event_number' => 258,
        'shift_duration_seconds' => 2,
    ]);
});

it('drops a thirty-two-second shift artifact when official targets exactly prove the overage', function (): void {
    ($this->insertGame)(2026020001, [
        'home_team_id' => 59,
        'home_team_abbrev' => 'UTA',
    ]);
    ($this->makePlayer)(8477021, [
        'first_name' => 'Alexander',
        'last_name' => 'Kerfoot',
        'full_name' => 'Alexander Kerfoot',
    ]);
    ($this->insertBoxscore)(2026020001, 8477021, [
        'toi' => '00:40',
        'toi_seconds' => 40,
        'shifts' => 1,
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(1, '00:00', '00:40', '00:40', 10),
                    $this->shift(2, '19:28', '20:00', '00:32', 436),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(int $shiftNumber, string $start, string $end, string $duration, int $eventNumber): array
        {
            return [
                'playerId' => 8477021,
                'shiftNumber' => $shiftNumber,
                'period' => 1,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'UTA',
                'teamName' => 'Utah Mammoth',
                'firstName' => 'Alexander',
                'lastName' => 'Kerfoot',
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(1);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8477021,
        'toi' => 40,
        'shifts' => 1,
    ]);
    $this->assertDatabaseMissing('nhl_shifts', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8477021,
        'event_number' => 436,
    ]);
});

it('drops impossible over-cap skater shifts when pbp manpower and boxscore targets prove the artifact', function (): void {
    ($this->insertGame)(2026020001, [
        'home_team_id' => 14,
        'home_team_abbrev' => 'TBL',
        'away_team_id' => 5,
        'away_team_abbrev' => 'PIT',
    ]);

    foreach ([
        8477465 => ['Tristan', 'Jarry', 'G'],
        8481481 => ['Blake', 'Lizotte', 'C'],
        8478450 => ['Parker', 'Wotherspoon', 'D'],
        8474578 => ['Erik', 'Karlsson', 'D'],
        8475810 => ['Bryan', 'Rust', 'R'],
        8471675 => ['Sidney', 'Crosby', 'C'],
        8471215 => ['Evgeni', 'Malkin', 'C'],
        8477511 => ['Anthony', 'Mantha', 'R'],
    ] as $nhlId => [$firstName, $lastName, $position]) {
        ($this->makePlayer)((int) $nhlId, [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => "{$firstName} {$lastName}",
            'position' => $position,
            'team_abbrev' => 'PIT',
        ]);
    }

    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => 1234,
        'period' => 3,
        'period_type' => 'REG',
        'time_in_period' => '19:16',
        'time_remaining' => '00:44',
        'seconds_in_period' => 1156,
        'seconds_in_game' => 3556,
        'seconds_remaining' => 44,
        'situation_code' => '1560',
        'type_code' => 503,
        'type_desc_key' => 'hit',
        'sort_order' => 778,
        'event_owner_team_id' => 5,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ([
        [8477465, '20:00', 1200, 0, 'G'],
        [8481481, '02:15', 135, 1, 'C'],
        [8478450, '01:18', 78, 1, 'D'],
        [8474578, '01:17', 77, 1, 'D'],
        [8475810, '01:17', 77, 1, 'R'],
        [8471675, '01:07', 67, 1, 'C'],
        [8471215, '00:10', 10, 1, 'C'],
        [8477511, '00:10', 10, 1, 'R'],
    ] as [$nhlId, $toi, $toiSeconds, $shifts, $position]) {
        ($this->insertBoxscore)(2026020001, $nhlId, [
            'toi' => $toi,
            'toi_seconds' => $toiSeconds,
            'shifts' => $shifts,
            'position' => $position,
        ]);
    }

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => [
                    $this->shift(8477465, 3, '00:00', '20:00', '20:00', 845, 3, 'Tristan', 'Jarry'),
                    $this->shift(8481481, 24, '17:45', '20:00', '02:15', 1203, 3, 'Blake', 'Lizotte'),
                    $this->shift(8478450, 26, '18:42', '20:00', '01:18', 1214, 3, 'Parker', 'Wotherspoon'),
                    $this->shift(8474578, 25, '18:43', '20:00', '01:17', 1215, 3, 'Erik', 'Karlsson'),
                    $this->shift(8475810, 27, '18:43', '20:00', '01:17', 1215, 3, 'Bryan', 'Rust'),
                    $this->shift(8471675, 25, '18:53', '20:00', '01:07', 1223, 3, 'Sidney', 'Crosby'),
                    $this->shift(8471215, 19, '16:53', '17:03', '00:10', 1194, 3, 'Evgeni', 'Malkin'),
                    $this->shift(8471215, 20, '19:04', '20:00', '00:56', 1221, 3, 'Evgeni', 'Malkin'),
                    $this->shift(8477511, 18, '16:53', '17:03', '00:10', 1194, 3, 'Anthony', 'Mantha'),
                    $this->shift(8477511, 19, '19:04', '20:00', '00:56', 1221, 3, 'Anthony', 'Mantha'),
                ],
            ];
        }

        /**
         * @return array<string, mixed>
         */
        private function shift(
            int $playerId,
            int $shiftNumber,
            string $start,
            string $end,
            string $duration,
            int $eventNumber,
            int $period,
            string $firstName,
            string $lastName
        ): array {
            return [
                'playerId' => $playerId,
                'shiftNumber' => $shiftNumber,
                'period' => $period,
                'startTime' => $start,
                'endTime' => $end,
                'duration' => $duration,
                'teamAbbrev' => 'PIT',
                'teamName' => 'Pittsburgh Penguins',
                'firstName' => $firstName,
                'lastName' => $lastName,
                'eventNumber' => $eventNumber,
                'typeCode' => 517,
            ];
        }
    };

    expect($importer->import('2026020001'))->toBe(8);

    foreach ([8471215, 8477511] as $playerId) {
        $this->assertDatabaseMissing('nhl_shifts', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'event_number' => 1221,
        ]);
        $this->assertDatabaseHas('nhl_game_summaries', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'toi' => 10,
            'shifts' => 1,
        ]);
    }

    foreach ([8481481, 8478450, 8474578, 8475810, 8471675] as $playerId) {
        $this->assertDatabaseHas('nhl_shifts', [
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'shift_end_seconds' => 3600,
        ]);
    }
});

it('borrows official skater shift count when shiftcharts are missing one count-only row', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8482176, [
        'first_name' => 'Wyatt',
        'last_name' => 'Kaiser',
        'full_name' => 'Wyatt Kaiser',
        'position' => 'D',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2026020001, 8482176, [
        'toi' => '19:51',
        'toi_seconds' => 1191,
        'shifts' => 23,
        'position' => 'D',
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            $rows = [];

            for ($shiftNumber = 1; $shiftNumber <= 22; $shiftNumber++) {
                $start = ($shiftNumber - 1) * 54;
                $duration = $shiftNumber === 22 ? 56 : 54;
                $rows[] = [
                    'playerId' => 8482176,
                    'shiftNumber' => $shiftNumber,
                    'period' => 1,
                    'startTime' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
                    'endTime' => sprintf('%02d:%02d', intdiv($start + $duration, 60), ($start + $duration) % 60),
                    'duration' => sprintf('%02d:%02d', intdiv($duration, 60), $duration % 60),
                    'teamAbbrev' => 'TOR',
                    'teamName' => 'Toronto Maple Leafs',
                    'firstName' => 'Wyatt',
                    'lastName' => 'Kaiser',
                    'eventNumber' => 100 + $shiftNumber,
                    'typeCode' => 517,
                ];
            }

            return ['data' => $rows];
        }
    };

    expect($importer->import('2026020001'))->toBe(22);
    $this->assertDatabaseCount('nhl_shifts', 22);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8482176,
        'toi' => 1190,
        'shifts' => 23,
    ]);
});

it('transfers summary-only toi between paired skaters when boxscore proves source misallocation', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8480064, [
        'first_name' => 'Josh',
        'last_name' => 'Norris',
        'full_name' => 'Josh Norris',
        'position' => 'C',
        'team_abbrev' => 'TOR',
    ]);
    ($this->makePlayer)(8479359, [
        'first_name' => 'Beck',
        'last_name' => 'Malenstyn',
        'full_name' => 'Beck Malenstyn',
        'position' => 'L',
        'team_abbrev' => 'TOR',
    ]);
    ($this->insertBoxscore)(2026020001, 8480064, [
        'toi' => '13:07',
        'toi_seconds' => 787,
        'shifts' => 21,
        'position' => 'C',
    ]);
    ($this->insertBoxscore)(2026020001, 8479359, [
        'toi' => '13:36',
        'toi_seconds' => 816,
        'shifts' => 20,
        'position' => 'L',
    ]);

    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            return [
                'data' => array_merge(
                    $this->rowsForPlayer(8480064, 'Josh', 'Norris', 21, 38, 57),
                    $this->rowsForPlayer(8479359, 'Beck', 'Malenstyn', 19, 40, 66)
                ),
            ];
        }

        /**
         * @return array<int,array<string,mixed>>
         */
        private function rowsForPlayer(
            int $playerId,
            string $firstName,
            string $lastName,
            int $shiftCount,
            int $defaultSeconds,
            int $lastSeconds
        ): array {
            $rows = [];
            $start = 0;

            for ($shiftNumber = 1; $shiftNumber <= $shiftCount; $shiftNumber++) {
                $duration = $shiftNumber === $shiftCount ? $lastSeconds : $defaultSeconds;
                $rows[] = [
                    'playerId' => $playerId,
                    'shiftNumber' => $shiftNumber,
                    'period' => 1,
                    'startTime' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
                    'endTime' => sprintf('%02d:%02d', intdiv($start + $duration, 60), ($start + $duration) % 60),
                    'duration' => sprintf('%02d:%02d', intdiv($duration, 60), $duration % 60),
                    'teamAbbrev' => 'TOR',
                    'teamName' => 'Toronto Maple Leafs',
                    'firstName' => $firstName,
                    'lastName' => $lastName,
                    'eventNumber' => ($playerId % 1000) + $shiftNumber,
                    'typeCode' => 517,
                ];
                $start += $duration + 1;
            }

            return $rows;
        }
    };

    expect($importer->import('2026020001'))->toBe(40);
    $this->assertDatabaseCount('nhl_shifts', 40);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8480064,
        'toi' => 787,
        'shifts' => 21,
    ]);
    $this->assertDatabaseHas('nhl_game_summaries', [
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8479359,
        'toi' => 816,
        'shifts' => 20,
    ]);
});

it('documents validate-summary in the canonical stage order', function (): void {
    expect(NhlImportStages::ordered())->toContain(NhlImportStages::VALIDATE_SUMMARY);
});

it('places shifts after boxscore so shifts can reconcile against official targets', function (): void {
    expect(NhlImportStages::nextAfter(NhlImportStages::BOXSCORE))->toBe(NhlImportStages::SHIFTS)
        ->and(NhlImportStages::nextAfter(NhlImportStages::SHIFTS))->toBe(NhlImportStages::SHIFT_UNITS);
});

it('places validate-summary after game unit aggregation', function (): void {
    expect(NhlImportStages::nextAfter(NhlImportStages::SUM_GAME_UNITS))->toBe(NhlImportStages::VALIDATE_SUMMARY);
});

it('requires upstream imports before validate-summary can run', function (): void {
    expect(NhlImportStages::dependenciesFor(NhlImportStages::VALIDATE_SUMMARY))->toBe([
        NhlImportStages::PBP,
        NhlImportStages::SUMMARY,
        NhlImportStages::BOXSCORE,
        NhlImportStages::SHIFTS,
        NhlImportStages::SHIFT_UNITS,
        NhlImportStages::CONNECT_EVENTS,
        NhlImportStages::HTML_PBP_VERIFY,
        NhlImportStages::SUM_GAME_UNITS,
    ]);
});

it('does not require validate-summary before shift-units can run', function (): void {
    expect(NhlImportStages::dependenciesFor(NhlImportStages::SHIFT_UNITS))
        ->not->toContain(NhlImportStages::VALIDATE_SUMMARY);
});

it('maps validate-summary to its queue job and timeout config', function (): void {
    expect(NhlImportStages::jobClassFor(NhlImportStages::VALIDATE_SUMMARY))->toBe(ValidateNhlGameSummaryJob::class)
        ->and(NhlImportStages::timeoutConfigKeyFor(NhlImportStages::VALIDATE_SUMMARY))
        ->toBe('apiImportNhl.max_validate_summary_seconds');
});

it('places HTML PBP verification between event linking and game unit aggregation', function (): void {
    expect(NhlImportStages::nextAfter(NhlImportStages::CONNECT_EVENTS))->toBe(NhlImportStages::HTML_PBP_VERIFY)
        ->and(NhlImportStages::nextAfter(NhlImportStages::HTML_PBP_VERIFY))->toBe(NhlImportStages::SUM_GAME_UNITS)
        ->and(NhlImportStages::dependenciesFor(NhlImportStages::HTML_PBP_VERIFY))->toContain(NhlImportStages::CONNECT_EVENTS)
        ->and(NhlImportStages::jobClassFor(NhlImportStages::HTML_PBP_VERIFY))->toBe(\App\Jobs\VerifyHtmlPbpNhlJob::class);
});

it('parses NHL HTML PBP text-flow rows from official reports', function (): void {
    $html = <<<'HTML'
        <html><body><pre>
        # Per Str Time:
        Elapsed
        Game Event Description CAR On Ice VGK On Ice
        12 1 EV 1:40
        18:20 HIT CAR #22 STANKOVEN HIT VGK #3 MCNABB, Off. Zone 22
        C
        53
        R
        71
        L
        4
        D
        21
        D
        32
        G
        10
        C
        19
        R
        49
        L
        3
        D
        27
        D
        79
        G
        </pre></body></html>
    HTML;

    $events = app(\App\Services\NhlHtmlPbpReportParser::class)->parse($html);

    expect($events)->toHaveCount(1)
        ->and($events[0]['event_number'])->toBe(12)
        ->and($events[0]['period'])->toBe(1)
        ->and($events[0]['time_in_period'])->toBe('1:40')
        ->and($events[0]['type'])->toBe('hit')
        ->and($events[0]['team'])->toBe('CAR')
        ->and($events[0]['description'])->toBe('CAR #22 STANKOVEN HIT VGK #3 MCNABB, Off. Zone')
        ->and($events[0]['on_ice_players'])->toHaveCount(12)
        ->and($events[0]['on_ice_players'][0]['team_abbrev'])->toBe('CAR')
        ->and($events[0]['on_ice_players'][0]['sweater_number'])->toBe(22)
        ->and($events[0]['on_ice_players'][0]['position_code'])->toBe('C')
        ->and($events[0]['on_ice_players'][6]['team_abbrev'])->toBe('VGK')
        ->and($events[0]['on_ice_players'][6]['sweater_number'])->toBe(10)
        ->and($events[0]['on_ice_players'][6]['position_code'])->toBe('C');
});

it('parses NHL HTML PBP when report text is collapsed into one string', function (): void {
    $html = <<<'HTML'
        <html><body>
        Game Event Description CAR On Ice VGK On Ice
        1 1 0:00 20:00 PGSTR
        12 1 EV 1:40 18:20 HIT CAR #22 STANKOVEN HIT VGK #3 MCNABB, Off. Zone 22 C 53 R 71 L 4 D 21 D 32 G 10 C 19 R 49 L 3 D 27 D 79 G
        13 1 EV 1:42 18:18 SHOT VGK ONGOAL - #19 SMITH, Wrist, Off. Zone, 18 ft. 22 C 53 R 71 L 4 D 21 D 32 G 10 C 19 R 49 L 3 D 27 D 79 G
        </body></html>
    HTML;

    $events = app(\App\Services\NhlHtmlPbpReportParser::class)->parse($html);

    expect($events)->toHaveCount(2)
        ->and($events[0]['event_number'])->toBe(12)
        ->and($events[0]['type'])->toBe('hit')
        ->and($events[0]['description'])->toBe('CAR #22 STANKOVEN HIT VGK #3 MCNABB, Off. Zone')
        ->and($events[0]['on_ice_players'])->toHaveCount(12)
        ->and($events[1]['event_number'])->toBe(13)
        ->and($events[1]['type'])->toBe('shot-on-goal')
        ->and($events[1]['description'])->toBe('VGK ONGOAL - #19 SMITH, Wrist, Off. Zone, 18 ft.');
});

it('normalizes delayed penalty rows and skips challenge result rows from NHL HTML PBP reports', function (): void {
    $html = <<<'HTML'
        <table>
            <tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th></tr>
            <tr><td>23</td><td>1</td><td>EV</td><td>2:43</td><td>17:17</td><td>DELPEN</td><td>UTA</td></tr>
            <tr><td>153</td><td>2</td><td></td><td>6:11</td><td>13:49</td><td>CHL</td><td>UTA Challenge - Interference on goalie - Result: Goal overturned</td></tr>
            <tr><td>400</td><td>5</td><td></td><td>0:00</td><td>0:00</td><td>SOC</td><td>Shootout Completed- Local time: 10:57 PDT</td></tr>
        </table>
    HTML;

    $events = app(\App\Services\NhlHtmlPbpReportParser::class)->parse($html);

    expect($events)->toHaveCount(2)
        ->and($events[0]['type'])->toBe('delayed-penalty')
        ->and($events[1]['type'])->toBe('shootout-complete');
});

it('parses the saved NHL PBP HTM sample file', function (): void {
    $html = file_get_contents(base_path('docs/api_responses/samples/pbp_htm.html'));

    expect($html)->not->toBeFalse();

    $events = app(\App\Services\NhlHtmlPbpReportParser::class)->parse((string) $html);

    expect($events)->toHaveCount(343)
        ->and($events[0]['event_number'])->toBe(4)
        ->and($events[0]['type'])->toBe('period-start')
        ->and($events[0]['on_ice_players'])->toHaveCount(12)
        ->and($events[0]['on_ice_players'][0]['side'])->toBe('away')
        ->and($events[0]['on_ice_players'][0]['team_abbrev'])->toBe('CAR')
        ->and($events[0]['on_ice_players'][6]['side'])->toBe('home')
        ->and($events[0]['on_ice_players'][6]['team_abbrev'])->toBe('VGK')
        ->and($events[1]['event_number'])->toBe(5)
        ->and($events[1]['type'])->toBe('faceoff')
        ->and($events[1]['on_ice_players'])->toHaveCount(12);
});

it('marks shift-units ready once upstream imports are completed', function (): void {
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
    ]);

    expect(app(NhlImportOrchestrator::class)->readyFor(2026020001, NhlImportStages::SHIFT_UNITS))->toBeTrue();
});

it('does not mark validation ready until game unit aggregation completes', function (): void {
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::SHIFT_UNITS => 'completed',
        NhlImportStages::CONNECT_EVENTS => 'completed',
        NhlImportStages::HTML_PBP_VERIFY => 'completed',
        NhlImportStages::SUM_GAME_UNITS => 'running',
    ]);

    expect(app(NhlImportOrchestrator::class)->readyFor(2026020001, NhlImportStages::VALIDATE_SUMMARY))->toBeFalse();
});

it('dispatches validation after game unit aggregation completes', function (): void {
    Bus::fake();
    ($this->fakeSourcePreflight)([]);
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::SHIFT_UNITS => 'completed',
        NhlImportStages::CONNECT_EVENTS => 'completed',
        NhlImportStages::HTML_PBP_VERIFY => 'completed',
        NhlImportStages::SUM_GAME_UNITS => 'completed',
    ]);

    app(NhlImportOrchestrator::class)->advance(2026020001, NhlImportStages::SUM_GAME_UNITS);

    Bus::assertDispatched(ValidateNhlGameSummaryJob::class);
});

it('blocks guests from validation triage', function (): void {
    $this->getJson(route('admin.nhl-validations.index'))->assertUnauthorized();
});

it('blocks non-admin users from validation triage', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson(route('admin.nhl-validations.index'))
        ->assertForbidden();
});

it('returns validation triage JSON to super admins', function (): void {
    ($this->insertGame)();
    NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 2,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-validations.index'))
        ->assertOk()
        ->assertJsonPath('data.0.nhl_game_id', 2026020001);
});

it('returns embedded validation triage HTML to super admins', function (): void {
    ($this->insertGame)();
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 2,
        'checked_at' => now(),
    ]);

    $response = $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-validations.index', ['admin_panel' => 1]))
        ->assertOk()
        ->assertJsonStructure(['html'])
        ->assertSee('2026020001')
        ->assertSee('data-validation-toggle')
        ->assertDontSee('Review');

    expect((string) $response->json('html'))
        ->toContain('data-validation-id="'.$validation->id.'"')
        ->toContain(route('admin.nhl-validations.show', ['validation' => $validation->id, 'admin_panel' => 1]));
});

it('shows validation deltas as JSON to super admins', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);
    $validation->deltas()->create([
        'nhl_player_id' => 8478402,
        'field' => 'goals',
        'boxscore_value' => '2',
        'summary_value' => '1',
        'delta' => -1,
        'severity' => NhlGameValidationDelta::SEVERITY_ERROR,
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-validations.show', $validation))
        ->assertOk()
        ->assertJsonPath('deltas.0.field', 'goals');
});

it('returns embedded validation detail HTML to super admins', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);
    $validation->deltas()->create([
        'nhl_player_id' => 8478402,
        'field' => 'goals',
        'boxscore_value' => '2',
        'summary_value' => '1',
        'delta' => -1,
        'severity' => NhlGameValidationDelta::SEVERITY_ERROR,
    ]);
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '77',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '06:43',
        'time_remaining' => '13:17',
        'seconds_in_period' => 403,
        'seconds_in_game' => 403,
        'seconds_remaining' => 797,
        'type_code' => 505,
        'type_desc_key' => 'goal',
        'sort_order' => 88,
        'event_owner_team_id' => 1,
        'scoring_player_id' => 8478402,
        'strength' => 'EV',
        'metadata' => json_encode([
            'event' => ['typeCode' => 505],
            'details' => ['awaySOG' => 1, 'homeSOG' => 2],
        ]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-validations.show', ['validation' => $validation->id, 'admin_panel' => 1]))
        ->assertOk()
        ->assertJsonPath('id', $validation->id)
        ->assertJsonStructure(['html'])
        ->assertSee('goals')
        ->assertSee('Test Player')
        ->assertSee('NHL ID 8478402')
        ->assertSee('PBP context')
        ->assertSee('Event 77')
        ->assertSee('SOG away 1');
});

it('approves matching HTML PBP and upserts unit shift player positions', function (): void {
    ($this->insertGame)();
    $player = ($this->makePlayer)(8478402, ['full_name' => 'Sidney Crosby']);
    ($this->insertBoxscore)(2026020001, 8478402, ['sweater_number' => 87]);
    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_unit_players')->insert([
        'unit_id' => $unitId,
        'player_id' => $player->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $shiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'period' => 1,
        'start_time' => '00:00',
        'end_time' => '02:00',
        'start_game_seconds' => 0,
        'end_game_seconds' => 120,
        'seconds' => 120,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $eventId,
        'unit_shift_id' => $shiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM',
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>01:00</td><td>19:00</td><td>SHOT</td><td>TOR #87 CROSBY, Wrist, Off. Zone</td><td>87 C</td><td></td></tr></table>',
            200
        ),
    ]);

    expect(app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001))->toBe(1);

    $this->assertDatabaseHas('nhl_game_validations', [
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        'status' => NhlGameValidation::STATUS_APPROVED,
        'mismatch_count' => 0,
    ]);
    $this->assertDatabaseHas('nhl_unit_shift_players', [
        'unit_shift_id' => $shiftId,
        'player_id' => $player->id,
        'position_code' => 'C',
    ]);
});

it('records unavailable HTML PBP as incomplete non-fatal review context', function (): void {
    ($this->insertGame)();
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response(['gameReports' => []]),
    ]);

    expect(app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001))->toBe(0);

    expect(NhlGameValidation::where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)->exists())->toBeFalse();

    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_RIGHT_RAIL,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'right_rail_missing_context',
    ]);
    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_HTML_PBP,
        'status' => NhlGameSourceStatus::STATUS_EMPTY,
        'reason' => 'missing_play_by_play_report',
    ]);
});

it('records HTML and API PBP disagreements as failed PBP source mismatches', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM',
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Time</th><th>Event</th><th>Team</th><th>Description</th></tr><tr><td>10</td><td>1</td><td>01:00</td><td>GOAL</td><td>TOR</td><td>Goal by Crosby</td></tr></table>',
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    expect(NhlGameValidation::where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)->exists())->toBeFalse();

    $this->assertDatabaseHas('nhl_game_source_statuses', [
        'nhl_game_id' => 2026020001,
        'source' => NhlGameSourceStatus::SOURCE_HTML_PBP,
        'status' => NhlGameSourceStatus::STATUS_AVAILABLE,
    ]);
});

it('ignores terminal period-end on-ice disagreements during HTML PBP verification', function (): void {
    ($this->insertGame)();
    $linkedPlayer = ($this->makePlayer)(8476412, ['full_name' => 'Jordan Binnington']);
    ($this->makePlayer)(8476897, ['full_name' => 'Oskar Sundqvist']);
    ($this->insertBoxscore)(2026020001, 8476412, [
        'nhl_team_id' => 2,
        'sweater_number' => 50,
    ]);
    ($this->insertBoxscore)(2026020001, 8476897, [
        'nhl_team_id' => 2,
        'sweater_number' => 70,
    ]);
    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'MTL',
        'unit_type' => 'G',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_unit_players')->insert([
        'unit_id' => $unitId,
        'player_id' => $linkedPlayer->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unitShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'period' => 4,
        'start_time' => '00:00',
        'end_time' => '00:54',
        'start_game_seconds' => 3600,
        'end_game_seconds' => 3654,
        'seconds' => 54,
        'team_id' => 2,
        'team_abbrev' => 'MTL',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '561',
        'period' => 4,
        'period_type' => 'OT',
        'time_in_period' => '00:54',
        'seconds_in_game' => 3654,
        'type_desc_key' => 'period-end',
        'sort_order' => 799,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $eventId,
        'unit_shift_id' => $unitShiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>MTL On Ice</th><th>TOR On Ice</th></tr><tr><td>274</td><td>4</td><td>&nbsp;</td><td>0:54</td><td>4:06</td><td>PEND</td><td>Period End</td><td>70 C</td><td></td></tr></table>',
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    $validation = NhlGameValidation::where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)->firstOrFail();

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and($validation->pbpSourceMismatches()->count())->toBe(0);
});

it('matches shootout failed-shot-attempt API rows to HTML missed-shot failed attempts', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '411',
        'period' => 5,
        'period_type' => 'SO',
        'time_in_period' => '00:00',
        'seconds_in_game' => 3900,
        'type_desc_key' => 'failed-shot-attempt',
        'sort_order' => 869,
        'shooting_player_id' => 8483457,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th></tr><tr><td>339</td><td>5</td><td>EV</td><td>0:00</td><td>0:00</td><td>MISS</td><td>MTL #48 HUTSON, Failed Attempt</td></tr></table>',
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    $validation = NhlGameValidation::where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)->firstOrFail();

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0)
        ->and($validation->pbpSourceMismatches()->count())->toBe(0);
});

it('matches HTML PBP by clock and type instead of report row number', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '8',
            'period' => 1,
            'time_in_period' => '00:18',
            'seconds_in_game' => 18,
            'type_desc_key' => 'stoppage',
            'sort_order' => 13,
            'metadata' => json_encode(['details' => ['reason' => 'icing']]),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nhl_game_id' => 2026020001,
            'nhl_event_id' => '56',
            'period' => 1,
            'time_in_period' => '00:18',
            'seconds_in_game' => 18,
            'type_desc_key' => 'faceoff',
            'sort_order' => 16,
            'metadata' => json_encode(['details' => ['eventOwnerTeamId' => 1]]),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th></tr><tr><td>8</td><td>1</td><td>EV</td><td>0:18</td><td>19:42</td><td>FAC</td><td>UTA won Neu. Zone</td></tr></table>',
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    $validation = NhlGameValidation::where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)->firstOrFail();

    expect($validation->status)->toBe(NhlGameValidation::STATUS_APPROVED)
        ->and($validation->mismatch_count)->toBe(0);
});

it('writes HTML PBP troubleshooting payloads when verification fails', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';
    File::ensureDirectoryExists($directory);
    File::put($directory . '/raw_api_pbp_2026020001.json', 'existing api');
    File::put($directory . '/raw_html_pbp_2026020001.html', 'existing html');
    File::put($directory . '/errors.txt', 'old errors');

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM',
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 1, 'abbrev' => 'TOR'],
            'homeTeam' => ['id' => 2, 'abbrev' => 'MTL'],
            'rosterSpots' => [
                ['teamId' => 1, 'playerId' => 8478402, 'sweaterNumber' => 87],
            ],
            'plays' => [[
                'eventId' => 10,
                'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                'timeInPeriod' => '01:00',
                'typeDescKey' => 'shot-on-goal',
                'sortOrder' => 10,
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Time</th><th>Event</th><th>Team</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>01:00</td><td>GOAL</td><td>TOR</td><td>Goal by Crosby</td><td>87 C</td><td></td></tr></table>',
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM' => Http::response(
            "<html><body><table><tr><td class=\"playerHeading + border\" colspan=\"8\">\n87 CROSBY, SIDNEY\n</td></tr><tr><td>\nTOT 18 01:00 18:00 14:00 04:00 00:00\n</td></tr></table></body></html>",
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM' => Http::response(
            "<html><body><table><tr><td class=\"playerHeading + border\" colspan=\"8\">\n34 MATTHEWS, AUSTON\n</td></tr><tr><td>\nTOT 20 01:00 20:00 16:00 04:00 00:00\n</td></tr></table></body></html>",
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    expect(File::isDirectory($directory))->toBeFalse()
        ->and(DB::table('nhl_game_validations')
            ->where('nhl_game_id', 2026020001)
            ->where('validation_type', NhlGameValidation::TYPE_PBP_HTML_REPORT)
            ->exists())->toBeFalse();
});

it('writes source event payloads and shift context for on-ice troubleshooting errors', function (): void {
    ($this->insertGame)();
    $htmlPlayer = ($this->makePlayer)(8478402, ['full_name' => 'Sidney Crosby']);
    $shiftPlayer = ($this->makePlayer)(8488888, ['full_name' => 'Shift Extra']);
    ($this->insertBoxscore)(2026020001, 8478402, ['sweater_number' => 87]);

    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_unit_players')->insert([
        'unit_id' => $unitId,
        'player_id' => $shiftPlayer->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unitShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'period' => 1,
        'start_time' => '00:30',
        'end_time' => '01:30',
        'start_game_seconds' => 30,
        'end_game_seconds' => 90,
        'seconds' => 60,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'shooting_player_id' => 8478402,
        'metadata' => json_encode(['details' => ['shotType' => 'wrist']]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $eventId,
        'unit_shift_id' => $unitShiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ([
        [$htmlPlayer->nhl_id, 1, '00:00', '00:30', 0, 30],
        [$htmlPlayer->nhl_id, 2, '00:30', '00:50', 30, 50],
        [$htmlPlayer->nhl_id, 3, '01:10', '02:00', 70, 120],
        [$shiftPlayer->nhl_id, 1, '00:00', '00:30', 0, 30],
        [$shiftPlayer->nhl_id, 2, '00:30', '01:30', 30, 90],
        [$shiftPlayer->nhl_id, 3, '01:30', '02:00', 90, 120],
    ] as [$playerId, $shiftNumber, $start, $end, $startSeconds, $endSeconds]) {
        DB::table('nhl_shifts')->insert([
            'nhl_game_id' => 2026020001,
            'nhl_player_id' => $playerId,
            'shift_number' => $shiftNumber,
            'period' => 1,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => '00:30',
            'shift_start_seconds' => $startSeconds,
            'shift_end_seconds' => $endSeconds,
            'shift_duration_seconds' => $endSeconds - $startSeconds,
            'pos_type' => 'F',
            'position' => 'C',
            'team_abbrev' => 'TOR',
            'team_name' => 'Toronto Maple Leafs',
            'first_name' => $playerId === $htmlPlayer->nhl_id ? 'Sidney' : 'Shift',
            'last_name' => $playerId === $htmlPlayer->nhl_id ? 'Crosby' : 'Extra',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 1, 'abbrev' => 'TOR'],
            'homeTeam' => ['id' => 2, 'abbrev' => 'MTL'],
            'rosterSpots' => [
                ['teamId' => 1, 'playerId' => 8478402, 'sweaterNumber' => 87],
            ],
            'plays' => [[
                'eventId' => 10,
                'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                'timeInPeriod' => '01:00',
                'typeDescKey' => 'shot-on-goal',
                'sortOrder' => 10,
                'details' => ['shootingPlayerId' => 8478402],
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [
                ['typeCode' => 517, 'playerId' => 8478402, 'period' => 1, 'startTime' => '00:00', 'endTime' => '00:30', 'teamAbbrev' => 'TOR', 'shiftNumber' => 1],
                ['typeCode' => 517, 'playerId' => 8478402, 'period' => 1, 'startTime' => '00:30', 'endTime' => '00:50', 'teamAbbrev' => 'TOR', 'shiftNumber' => 2],
                ['typeCode' => 517, 'playerId' => 8478402, 'period' => 1, 'startTime' => '01:10', 'endTime' => '02:00', 'teamAbbrev' => 'TOR', 'shiftNumber' => 3],
                ['typeCode' => 517, 'playerId' => 8488888, 'period' => 1, 'startTime' => '00:00', 'endTime' => '00:30', 'teamAbbrev' => 'TOR', 'shiftNumber' => 1],
                ['typeCode' => 517, 'playerId' => 8488888, 'period' => 1, 'startTime' => '00:30', 'endTime' => '01:30', 'teamAbbrev' => 'TOR', 'shiftNumber' => 2],
                ['typeCode' => 517, 'playerId' => 8488888, 'period' => 1, 'startTime' => '01:30', 'endTime' => '02:00', 'teamAbbrev' => 'TOR', 'shiftNumber' => 3],
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>01:00</td><td>19:00</td><td>SHOT</td><td>TOR #87 CROSBY, Wrist, Off. Zone</td><td>87 C</td><td></td></tr></table>',
            200
        ),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    expect(File::isDirectory((string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001'))->toBeFalse();
});

it('creates missing HTML PBP troubleshooting payload files from raw provider bodies', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $apiBody = '{"plays":[{"eventId":10,"typeDescKey":"shot-on-goal"}]}';
    $htmlBody = '<table><tr><th>#</th><th>Per</th><th>Time</th><th>Event</th><th>Team</th><th>Description</th></tr><tr><td>10</td><td>1</td><td>01:00</td><td>GOAL</td><td>TOR</td><td>Goal by Crosby</td></tr></table>';

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response($apiBody, 200, [
            'Content-Type' => 'application/json',
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response('{"data":[]}', 200, [
            'Content-Type' => 'application/json',
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response($htmlBody, 200, [
            'Content-Type' => 'text/html',
        ]),
    ]);

    app(VerifyNhlHtmlPlayByPlay::class)->verify(2026020001);

    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';

    expect(File::isDirectory($directory))->toBeFalse();
});

it('returns embedded PBP source mismatch triage HTML to super admins', function (): void {
    ($this->insertGame)();
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);
    $validation->pbpSourceMismatches()->create([
        'mismatch_type' => 'event_type_mismatch',
        'severity' => NhlPbpSourceMismatch::SEVERITY_HIGH,
        'source_url' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM',
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-validations.index', [
            'admin_panel' => 1,
            'status' => 'all',
            'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        ]))
        ->assertOk()
        ->assertSee('2026020001')
        ->assertSee('Verify')
        ->assertSee(str_replace('/', '\\/', route('admin.nhl-validations.rerun-html-pbp', $validation)), false);
});

it('returns recent PBP games for admin enrichment', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-pbp.index', ['admin_panel' => 1]))
        ->assertOk()
        ->assertSee('2026020001')
        ->assertSee('MTL @ TOR')
        ->assertSee('Enrich')
        ->assertSee('Full PBP')
        ->assertSee('Event Shifts')
        ->assertSee('data-pbp-toggle', false)
        ->assertSee(str_replace('/', '\\/', route('admin.nhl-validations.show', ['validation' => $validation, 'admin_panel' => 1])), false)
        ->assertSee(str_replace('/', '\\/', route('admin.nhl-pbp.full', 2026020001)), false)
        ->assertSee(str_replace('/', '\\/', route('admin.nhl-pbp.event-shifts', 2026020001)), false)
        ->assertSee(str_replace('/', '\\/', route('admin.nhl-pbp.enrich', 2026020001)), false);
});

it('treats an event at the exact shift start as inside the source-only shift window', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '00:10',
        'seconds_in_game' => 10,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 1, 'abbrev' => 'TOR'],
            'homeTeam' => ['id' => 2, 'abbrev' => 'MTL'],
            'rosterSpots' => [
                ['teamId' => 1, 'playerId' => 8478402, 'sweaterNumber' => 87],
            ],
            'plays' => [[
                'eventId' => 10,
                'sortOrder' => 10,
                'periodDescriptor' => ['number' => 1],
                'timeInPeriod' => '00:10',
                'typeDescKey' => 'shot-on-goal',
                'details' => ['shootingPlayerId' => 8478402],
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [[
                'typeCode' => 517,
                'playerId' => 8478402,
                'period' => 1,
                'startTime' => '00:10',
                'endTime' => '00:30',
                'teamAbbrev' => 'TOR',
            ]],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>00:10</td><td>19:50</td><td>SHOT</td><td>TOR ONGOAL - #87 CROSBY</td><td>87 C</td><td></td></tr></table>',
            200
        ),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-pbp.full', ['gameId' => 2026020001, 'index' => 0]))
        ->assertOk()
        ->assertJsonPath('mismatch_count', 0);
});

it('ignores terminal period-end on-ice disagreements in source-only Full PBP review', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '561',
        'period' => 4,
        'period_type' => 'OT',
        'time_in_period' => '00:54',
        'seconds_in_game' => 3654,
        'type_desc_key' => 'period-end',
        'sort_order' => 799,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 2, 'abbrev' => 'MTL'],
            'homeTeam' => ['id' => 1, 'abbrev' => 'TOR'],
            'rosterSpots' => [
                ['teamId' => 2, 'playerId' => 8476412, 'sweaterNumber' => 50],
                ['teamId' => 2, 'playerId' => 8476897, 'sweaterNumber' => 70],
            ],
            'plays' => [[
                'eventId' => 561,
                'sortOrder' => 799,
                'periodDescriptor' => ['number' => 4, 'periodType' => 'OT'],
                'timeInPeriod' => '00:54',
                'typeDescKey' => 'period-end',
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [[
                'typeCode' => 517,
                'playerId' => 8476412,
                'period' => 4,
                'startTime' => '00:00',
                'endTime' => '00:54',
                'teamAbbrev' => 'MTL',
            ]],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>MTL On Ice</th><th>TOR On Ice</th></tr><tr><td>274</td><td>4</td><td>&nbsp;</td><td>0:54</td><td>4:06</td><td>PEND</td><td>Period End</td><td>70 C</td><td></td></tr></table>',
            200
        ),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-pbp.full', ['gameId' => 2026020001, 'index' => 0]))
        ->assertOk()
        ->assertJsonPath('event_count', 1)
        ->assertJsonPath('mismatch_count', 0);
});

it('ignores penalty-shot on-ice disagreements in source-only Full PBP review', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '353',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '19:51',
        'seconds_in_game' => 1191,
        'type_desc_key' => 'shot-on-goal',
        'shooting_player_id' => 8475158,
        'sort_order' => 303,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 18, 'abbrev' => 'NSH'],
            'homeTeam' => ['id' => 26, 'abbrev' => 'LAK'],
            'rosterSpots' => [
                ['teamId' => 18, 'playerId' => 8475158, 'sweaterNumber' => 90],
                ['teamId' => 26, 'playerId' => 8475311, 'sweaterNumber' => 35],
                ['teamId' => 26, 'playerId' => 8474563, 'sweaterNumber' => 8],
            ],
            'plays' => [[
                'eventId' => 353,
                'sortOrder' => 303,
                'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                'timeInPeriod' => '19:51',
                'situationCode' => '0101',
                'typeDescKey' => 'shot-on-goal',
                'details' => [
                    'shootingPlayerId' => 8475158,
                    'goalieInNetId' => 8475311,
                ],
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [[
                'typeCode' => 517,
                'playerId' => 8474563,
                'period' => 1,
                'startTime' => '19:51',
                'endTime' => '20:00',
                'teamAbbrev' => 'LAK',
            ]],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>NSH On Ice</th><th>LAK On Ice</th></tr><tr><td>136</td><td>1</td><td>SH</td><td>19:51</td><td>0:09</td><td>SHOT</td><td>NSH ONGOAL - #90 O\'REILLY, Penalty Shot, Wrist, Off. Zone, 9 ft.</td><td>90 C</td><td>35 G</td></tr></table>',
            200
        ),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-pbp.full', ['gameId' => 2026020001, 'index' => 0]))
        ->assertOk()
        ->assertJsonPath('event_count', 1)
        ->assertJsonPath('mismatch_count', 0);
});

it('returns a source-only Full PBP review step and writes source mismatch errors', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '00:10',
        'seconds_in_game' => 10,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://api-web.nhle.com/v1/gamecenter/2026020001/play-by-play' => Http::response([
            'awayTeam' => ['id' => 1, 'abbrev' => 'TOR'],
            'homeTeam' => ['id' => 2, 'abbrev' => 'MTL'],
            'rosterSpots' => [
                ['teamId' => 1, 'playerId' => 8478402, 'sweaterNumber' => 87],
                ['teamId' => 1, 'playerId' => 8479999, 'sweaterNumber' => 88],
            ],
            'plays' => [[
                'eventId' => 10,
                'sortOrder' => 10,
                'periodDescriptor' => ['number' => 1],
                'timeInPeriod' => '00:10',
                'typeDescKey' => 'shot-on-goal',
                'details' => ['shootingPlayerId' => 8478402],
            ]],
        ]),
        'https://api.nhle.com/stats/rest/en/shiftcharts?cayenneExp=gameId=2026020001' => Http::response([
            'data' => [[
                'typeCode' => 517,
                'playerId' => 8478402,
                'period' => 1,
                'startTime' => '00:00',
                'endTime' => '00:30',
                'teamAbbrev' => 'TOR',
            ]],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>00:10</td><td>19:50</td><td>SHOT</td><td>TOR ONGOAL - #87 CROSBY</td><td>87 C 88 R</td><td></td></tr></table>',
            200
        ),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->getJson(route('admin.nhl-pbp.full', ['gameId' => 2026020001, 'index' => 0]))
        ->assertOk()
        ->assertJsonPath('event_count', 1)
        ->assertJsonPath('mismatch_count', 1)
        ->assertSee('Full PBP source review')
        ->assertSee('8479999');

    $errors = File::get((string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001/full_pbp_errors.txt');

    expect($errors)->toContain('Full PBP Source Review 2026020001')
        ->and($errors)->toContain('Missing from shiftcharts: 8479999');
});

it('enriches a recent PBP game from the admin PBP tab', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => ['playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM'],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>TOR On Ice</th><th>MTL On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>01:00</td><td>19:00</td><td>SHOT</td><td>TOR #87 CROSBY, Wrist, Off. Zone</td><td></td><td></td></tr></table>',
            200
        ),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-pbp.enrich', 2026020001))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_APPROVED)
        ->assertJsonPath('mismatch_count', 0)
        ->assertJsonPath('events_count', 1);
});

it('rebuilds event shifts for one PBP game from the admin PBP tab', function (): void {
    ($this->insertGame)();
    DB::table('play_by_plays')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->mock(RebuildNhlEventShiftLinks::class, function ($mock): void {
        $mock->shouldReceive('rebuild')
            ->once()
            ->with(2026020001)
            ->andReturn([
                'shifts_count' => 42,
                'unit_shifts_count' => 12,
                'events_count' => 1,
            ]);
    });

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-pbp.event-shifts', 2026020001))
        ->assertOk()
        ->assertJsonPath('shifts_count', 42)
        ->assertJsonPath('unit_shifts_count', 12)
        ->assertJsonPath('events_count', 1);
});

it('does not link penalty-shot attempts to normal unit shifts', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8475158, [
        'full_name' => "Ryan O'Reilly",
        'team_abbrev' => 'NSH',
    ]);

    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '353',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '19:51',
        'seconds_in_game' => 1191,
        'type_desc_key' => 'shot-on-goal',
        'desc_key' => 'penalty-shot-attempt',
        'shooting_player_id' => 8475158,
        'sort_order' => 303,
        'metadata' => json_encode(['is_penalty_shot_attempt' => true]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $unit = app(\App\Services\ResolveNhlUnit::class)->resolve('F', [8475158], 'NSH');
    DB::table('nhl_unit_shifts')->insert([
        'unit_id' => $unit->id,
        'nhl_game_id' => 2026020001,
        'period' => 1,
        'start_time' => '19:30',
        'end_time' => '20:00',
        'start_game_seconds' => 1170,
        'end_game_seconds' => 1200,
        'seconds' => 30,
        'team_id' => 18,
        'team_abbrev' => 'NSH',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])->connect();

    expect(DB::table('event_unit_shifts')->where('event_id', $eventId)->count())->toBe(0);
});

it('uses HTML TOI corrections only when they do not duplicate existing player exposure', function (bool $overlap): void {
    ($this->insertGame)();

    $players = [
        8478700 => ['name' => 'Sidney Crosby', 'position' => 'C', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 87],
        8478800 => ['name' => 'Right Wing', 'position' => 'R', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 88],
        8478900 => ['name' => 'Left Wing', 'position' => 'L', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 89],
        8471400 => ['name' => 'Mattias Ekholm', 'position' => 'D', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 14],
        8470200 => ['name' => 'Correct Partner', 'position' => 'D', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 2],
        8470500 => ['name' => 'Wrong Defender', 'position' => 'D', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 5],
        8473000 => ['name' => 'Home Goalie', 'position' => 'G', 'team' => 'TOR', 'team_id' => 1, 'sweater' => 30],
        8481100 => ['name' => 'Away Center', 'position' => 'C', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 11],
        8481200 => ['name' => 'Away Right', 'position' => 'R', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 12],
        8481300 => ['name' => 'Away Left', 'position' => 'L', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 13],
        8480300 => ['name' => 'Away D One', 'position' => 'D', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 3],
        8480400 => ['name' => 'Away D Two', 'position' => 'D', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 4],
        8483100 => ['name' => 'Away Goalie', 'position' => 'G', 'team' => 'MTL', 'team_id' => 2, 'sweater' => 31],
    ];

    foreach ($players as $nhlId => $player) {
        ($this->makePlayer)($nhlId, [
            'full_name' => $player['name'],
            'position' => $player['position'],
            'team_abbrev' => $player['team'],
        ]);
        ($this->insertBoxscore)(2026020001, $nhlId, [
            'nhl_team_id' => $player['team_id'],
            'sweater_number' => $player['sweater'],
        ]);
    }

    $eventId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => '10',
        'period' => 1,
        'period_type' => 'REG',
        'time_in_period' => '01:00',
        'seconds_in_game' => 60,
        'type_desc_key' => 'shot-on-goal',
        'sort_order' => 10,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $unitResolver = app(\App\Services\ResolveNhlUnit::class);
    $createShift = function (string $team, int $teamId, string $unitType, array $playerIds) use ($unitResolver): int {
        $unit = $unitResolver->resolve($unitType, $playerIds, $team);

        return DB::table('nhl_unit_shifts')->insertGetId([
            'unit_id' => $unit->id,
            'nhl_game_id' => 2026020001,
            'period' => 1,
            'start_time' => '00:00',
            'end_time' => '02:00',
            'start_game_seconds' => 0,
            'end_game_seconds' => 120,
            'seconds' => 120,
            'team_id' => $teamId,
            'team_abbrev' => $team,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    };

    foreach ([
        $createShift('TOR', 1, 'F', [8478700, 8478800, 8478900]),
        $createShift('TOR', 1, 'D', $overlap ? [8470200, 8470500] : [8470500]),
        $createShift('TOR', 1, 'G', [8473000]),
        $createShift('MTL', 2, 'F', [8481100, 8481200, 8481300]),
        $createShift('MTL', 2, 'D', [8480300, 8480400]),
        $createShift('MTL', 2, 'G', [8483100]),
    ] as $unitShiftId) {
        DB::table('event_unit_shifts')->insert([
            'event_id' => $eventId,
            'unit_shift_id' => $unitShiftId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $toiRows = static function (array $players): string {
        return collect($players)
            ->map(fn (array $player): string => sprintf(
                '<tr><td>%d %s</td></tr><tr><td>1</td><td>1</td><td>%s</td><td>%s</td><td>%s</td><td>&nbsp;</td></tr>',
                $player['sweater'],
                $player['name'],
                $player['start'],
                $player['end'],
                $player['duration']
            ))
            ->implode('');
    };

    Http::fake([
        'https://api-web.nhle.com/v1/gamecenter/2026020001/right-rail' => Http::response([
            'gameReports' => [
                'playByPlay' => 'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM',
                'toiAway' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM',
                'toiHome' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM',
            ],
        ]),
        'https://www.nhl.com/scores/htmlreports/20262027/PL020001.HTM' => Http::response(
            '<table><tr><th>#</th><th>Per</th><th>Str</th><th>Time</th><th>Elapsed</th><th>Event</th><th>Description</th><th>MTL On Ice</th><th>TOR On Ice</th></tr><tr><td>10</td><td>1</td><td>EV</td><td>01:00</td><td>19:00</td><td>SHOT</td><td>TOR ONGOAL - #87 CROSBY</td><td>11 C 12 R 13 L 3 D 4 D 31 G</td><td>87 C 88 R 89 L 14 D 2 D 30 G</td></tr></table>',
            200
        ),
        'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM' => Http::response('<table>' . $toiRows([
            ['sweater' => 11, 'name' => 'CENTER, AWAY', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 12, 'name' => 'RIGHT, AWAY', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 13, 'name' => 'LEFT, AWAY', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 3, 'name' => 'ONE, AWAY D', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 4, 'name' => 'TWO, AWAY D', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 31, 'name' => 'GOALIE, AWAY', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
        ]) . '</table>', 200),
        'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM' => Http::response('<table>' . $toiRows([
            ['sweater' => 87, 'name' => 'CROSBY, SIDNEY', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 88, 'name' => 'RIGHT, WING', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 89, 'name' => 'LEFT, WING', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 14, 'name' => 'EKHOLM, MATTIAS', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 2, 'name' => 'PARTNER, CORRECT', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
            ['sweater' => 5, 'name' => 'DEFENDER, WRONG', 'start' => '2:00 / 18:00', 'end' => '3:00 / 17:00', 'duration' => '01:00'],
            ['sweater' => 30, 'name' => 'GOALIE, HOME', 'start' => '0:00 / 20:00', 'end' => '2:00 / 18:00', 'duration' => '02:00'],
        ]) . '</table>', 200),
    ]);

    app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])->connect();

    $linkedNhlIds = DB::table('event_unit_shifts as eus')
        ->join('nhl_unit_shifts as us', 'us.id', '=', 'eus.unit_shift_id')
        ->join('nhl_unit_players as up', 'up.unit_id', '=', 'us.unit_id')
        ->join('players', 'players.id', '=', 'up.player_id')
        ->where('eus.event_id', $eventId)
        ->pluck('players.nhl_id')
        ->map(fn ($id): int => (int) $id)
        ->unique()
        ->sort()
        ->values()
        ->all();

    if ($overlap) {
        expect($linkedNhlIds)->toContain(8470500)->not->toContain(8471400);
        app()->make(\App\Services\SumNhlGameStrengthUnits::class, ['gameId' => 2026020001])->sum();
        $this->assertDatabaseHas('nhl_player_game_strength_summaries', [
            'nhl_game_id' => 2026020001, 'nhl_player_id' => 8470200, 'strength' => 'EV', 'toi' => 120,
        ]);
        $before = DB::table('nhl_unit_shifts')->orderBy('id')->get()->toArray();
        app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])->connect();
        expect(DB::table('nhl_unit_shifts')->orderBy('id')->get()->toArray())->toEqual($before);
    } else {
        expect($linkedNhlIds)->toContain(8471400)->not->toContain(8470500);
    }
})->with(['nonoverlapping correction' => false, 'overlapping correction' => true]);

beforeEach(function (): void {
    $this->htmlExposureCorrection = function (string $scenario = 'start', bool $conflict = false, bool $unknown = false): array {
        ($this->insertGame)();
        foreach ([101 => 'C', 102 => 'D', 201 => 'D'] as $id => $position) {
            ($this->makePlayer)($id, ['position' => $position, 'pos_type' => $position === 'C' ? 'F' : 'D', 'team_abbrev' => 'TOR']);
            ($this->insertBoxscore)(2026020001, $id, ['nhl_team_id' => 1, 'sweater_number' => [101 => 1, 102 => 2, 201 => 3][$id]]);
        }
        $start = $scenario === 'expiry' ? 170 : ($scenario === 'goal' ? 90 : 50);
        $end = $scenario === 'expiry' ? 190 : ($scenario === 'goal' ? 110 : ($scenario === 'stoppage' ? 60 : 80));
        $second = $scenario === 'expiry' ? 180 : ($scenario === 'goal' ? 100 : ($scenario === 'stoppage' ? 60 : 65));
        $clock = static fn (int $seconds): string => sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
        DB::table('play_by_plays')->insert([
            'nhl_game_id' => 2026020001, 'nhl_event_id' => '414', 'period' => 1, 'period_type' => 'REG',
            'time_in_period' => '01:00', 'seconds_in_game' => 60, 'sort_order' => 1,
            'type_desc_key' => 'penalty', 'event_owner_team_id' => 2, 'duration' => $unknown ? 3 : 2, 'penalty_type_code' => 'MIN',
        ]);
        $type = $scenario === 'stoppage' ? 'stoppage' : ($scenario === 'goal' ? 'goal' : 'shot-on-goal');
        $event = DB::table('play_by_plays')->insertGetId([
            'nhl_game_id' => 2026020001, 'nhl_event_id' => '162', 'period' => 1, 'period_type' => 'REG',
            'time_in_period' => $clock($second), 'seconds_in_game' => $second, 'sort_order' => 2,
            'type_desc_key' => $type, 'event_owner_team_id' => $scenario === 'stoppage' ? null : 1,
            'strength' => $scenario === 'expiry' || $scenario === 'stoppage' ? 'EV' : 'PP',
        ]);
        $createShift = static function (string $unitType, array $ids, int $from, int $to) use ($clock): int {
            $unit = app(\App\Services\ResolveNhlUnit::class)->resolve($unitType, $ids, 'TOR');

            return DB::table('nhl_unit_shifts')->insertGetId([
                'unit_id' => $unit->id, 'nhl_game_id' => 2026020001, 'period' => 1,
                'team_id' => 1, 'team_abbrev' => 'TOR', 'start_time' => $clock($from), 'end_time' => $clock($to),
                'start_game_seconds' => $from, 'end_game_seconds' => $to, 'seconds' => $to - $from,
            ]);
        };
        $createShift('D', [201], 40, 200);
        // The ordinary unit builder already saved the correct pre-boundary exposure.
        if ($scenario === 'expiry') {
            $createShift('PP', [101, 102], 170, 180);
        } else {
            $createShift('F', [101], 50, 60);
        }
        if ($conflict) {
            // The second EV group must fail preflight before the first group can be saved.
            $createShift($scenario === 'expiry' ? 'PP' : 'F', [102], $scenario === 'expiry' ? 180 : 60, $end);
        }
        $htmlRows = [['period' => 1, 'time_in_period' => $clock($second), 'type' => $type,
            'on_ice_players' => [['team_abbrev' => 'TOR', 'position_code' => 'C', 'nhl_player_id' => 101],
                ['team_abbrev' => 'TOR', 'position_code' => 'D', 'nhl_player_id' => 102]]]];
        $this->mock(\App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->with(2026020001)
            ->andReturn(['playByPlay' => 'https://example.test/exposure-pbp', 'toiHome' => 'https://example.test/exposure-toi']);
        $this->mock(\App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturn($htmlRows);
        $toi = '<table>';
        foreach ([101 => [$start, $end], 102 => [$start, $end], 201 => [200, 220]] as $id => [$from, $to]) {
            $toi .= '<tr><td>'.([101 => 1, 102 => 2, 201 => 3][$id]).' TEST, PLAYER</td></tr><tr><td>1</td><td>1</td><td>'
                .$clock($from).' / '.$clock(1200 - $from).'</td><td>'.$clock($to).' / '.$clock(1200 - $to)
                .'</td><td>'.$clock($to - $from).'</td></tr>';
        }
        Http::fake(['https://example.test/exposure-pbp' => Http::response('fixture', 200),
            'https://example.test/exposure-toi' => Http::response($toi.'</table>', 200)]);

        return ['event' => $event, 'linker' => app()->make(ConnectEventsToUnitShifts::class, ['gameId' => 2026020001])];
    };
    $this->correctedExposure = static fn () => DB::table('nhl_unit_shifts as us')
        ->join('nhl_units as u', 'u.id', '=', 'us.unit_id')
        ->where('us.nhl_game_id', 2026020001)->whereIn('u.unit_type', ['PP', 'F', 'D'])
        ->orderBy('us.id')->get(['us.id', 'us.unit_id', 'us.start_game_seconds', 'us.end_game_seconds', 'u.unit_type']);
});

it('does not project post-penalty stoppage strength into the preceding EV shift', function (): void {
    $fixture = ($this->htmlExposureCorrection)('stoppage');
    $before = ($this->correctedExposure)();
    $fixture['linker']->connect();
    expect(($this->correctedExposure)()->toArray())->toEqual($before->toArray());
});

it('clips an HTML PP correction to the actual penalty start', function (): void {
    $fixture = ($this->htmlExposureCorrection)();
    $fixture['linker']->connect();
    $row = ($this->correctedExposure)()->where('unit_type', 'PP')->sole();
    expect((int) $row->start_game_seconds)->toBe(60)->and((int) $row->end_game_seconds)->toBe(80);
    expect(DB::table('event_unit_shifts')->where('event_id', $fixture['event'])->pluck('unit_shift_id')->all())
        ->toBe([$row->id]);
});

it('clips HTML EV corrections to the penalty expiration', function (): void {
    $fixture = ($this->htmlExposureCorrection)('expiry');
    $fixture['linker']->connect();
    $rows = ($this->correctedExposure)()->filter(fn ($row): bool => $row->unit_type !== 'PP' && $row->start_game_seconds >= 180);
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect((int) $row->start_game_seconds)->toBe(180)->and((int) $row->end_game_seconds)->toBe(190);
    }
});

it('ends an HTML PP correction at a minor-terminating goal', function (): void {
    $fixture = ($this->htmlExposureCorrection)('goal');
    $fixture['linker']->connect();
    $row = ($this->correctedExposure)()->where('unit_type', 'PP')->sole();
    expect((int) $row->start_game_seconds)->toBe(90)->and((int) $row->end_game_seconds)->toBe(100);
});

it('declines HTML corrections that conflict with another saved player strength', function (): void {
    $fixture = ($this->htmlExposureCorrection)(conflict: true);
    $before = ($this->correctedExposure)();
    $fixture['linker']->connect();
    expect(($this->correctedExposure)()->toArray())->toEqual($before->toArray());
});

it('validates every HTML unit group before saving the first correction', function (): void {
    $fixture = ($this->htmlExposureCorrection)('expiry', conflict: true);
    $before = ($this->correctedExposure)();
    $fixture['linker']->connect();
    expect(($this->correctedExposure)()->toArray())->toEqual($before->toArray());
});

it('repeats a bounded HTML correction without extending or multiplying its interval', function (): void {
    $fixture = ($this->htmlExposureCorrection)();
    $fixture['linker']->connect();
    $before = ($this->correctedExposure)();
    $fixture['linker']->connect();
    expect(($this->correctedExposure)()->toArray())->toEqual($before->toArray());
});

it('keeps provider plays unchanged while clipping corrected exposure', function (): void {
    $fixture = ($this->htmlExposureCorrection)();
    $before = DB::table('play_by_plays')->orderBy('id')->get()->toArray();
    $fixture['linker']->connect();
    expect(DB::table('play_by_plays')->orderBy('id')->get()->toArray())->toEqual($before);
});

it('retains existing exposure when HTML correction strength cannot be confirmed', function (): void {
    $fixture = ($this->htmlExposureCorrection)(unknown: true);
    $before = ($this->correctedExposure)();
    $fixture['linker']->connect();
    expect(($this->correctedExposure)()->toArray())->toEqual($before->toArray());
});

it('lets super admins accept API PBP as canonical for source mismatches', function (): void {
    ($this->insertGame)();
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.accept-api-pbp', $validation), ['note' => 'API checked'])
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_ACCEPTED_EXCEPTION)
        ->assertJsonPath('resolution', 'accepted_api');

    $this->assertDatabaseHas('nhl_game_validations', [
        'id' => $validation->id,
        'resolution' => 'accepted_api',
        'resolution_note' => 'API checked',
    ]);
});

it('blocks guests and non-admins from PBP source mismatch actions', function (): void {
    ($this->insertGame)();
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $routes = [
        route('admin.nhl-validations.rerun-html-pbp', $validation),
        route('admin.nhl-validations.accept-api-pbp', $validation),
        route('admin.nhl-validations.accept-html-pbp-positions', $validation),
        route('admin.nhl-validations.acknowledge-pbp-mismatch', $validation),
    ];

    foreach ($routes as $url) {
        $this->postJson($url)->assertUnauthorized();
    }

    $user = User::factory()->create();

    foreach ($routes as $url) {
        $this->actingAs($user)->postJson($url)->assertForbidden();
    }
});

it('lets super admins resolve PBP source mismatches with position-only and acknowledge actions', function (): void {
    ($this->insertGame)();
    $admin = ($this->makeSuperAdmin)();

    foreach ([
        'accepted_positions_only' => 'accept-html-pbp-positions',
        'acknowledged' => 'acknowledge-pbp-mismatch',
    ] as $expectedResolution => $routeSuffix) {
        $validation = NhlGameValidation::create([
            'nhl_game_id' => 2026020001,
            'validation_type' => NhlGameValidation::TYPE_PBP_HTML_REPORT,
            'status' => NhlGameValidation::STATUS_FAILED,
            'mismatch_count' => 1,
            'checked_at' => now(),
        ]);

        $this->actingAs($admin)
            ->postJson(route("admin.nhl-validations.{$routeSuffix}", $validation))
            ->assertOk()
            ->assertJsonPath('status', NhlGameValidation::STATUS_ACCEPTED_EXCEPTION)
            ->assertJsonPath('resolution', $expectedResolution);

        $validation->delete();
    }
});

it('accepts a validation exception without dispatching unit work', function (): void {
    Bus::fake();
    ($this->insertGame)();
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::VALIDATE_SUMMARY => 'error',
    ]);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);
    $directory = (string) config('apiImportNhl.validation_troubleshooting_path') . '/2026020001';
    File::ensureDirectoryExists($directory);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.accept-exception', $validation))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_ACCEPTED_EXCEPTION);

    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
    expect(File::isDirectory($directory))->toBeFalse();
    Bus::assertNotDispatched(MakeShiftUnitsNhlJob::class);
});

it('reruns unresolved validation and marks validation progress completed as invalidated', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026020001, 8478402);
    ($this->insertProgress)(2026020001, NhlImportStages::VALIDATE_SUMMARY, 'error');
    $validation = app(ValidateNhlGameSummary::class)->validate(2026020001);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun', $validation))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_INVALIDATED);

    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('reruns invalidated preseason validation and marks validation progress completed', function (): void {
    ($this->insertGame)(2026010001, ['game_type' => 1]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026010001, 8478402, ['goals' => 2]);
    ($this->insertSummary)(2026010001, 8478402);
    ($this->insertProgress)(2026010001, NhlImportStages::VALIDATE_SUMMARY, 'error', ['game_type' => 1]);
    $validation = app(ValidateNhlGameSummary::class)->validate(2026010001);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun', $validation))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_INVALIDATED);

    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026010001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('reruns shiftchart mismatch validation and marks validation progress completed', function (): void {
    ($this->insertGame)(2026020001, ['game_type' => 2]);
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402, [
        'toi_seconds' => 1080,
        'shifts' => 18,
    ]);
    ($this->insertSummary)(2026020001, 8478402, [
        'toi' => 1120,
        'shifts' => 20,
    ]);
    ($this->insertProgress)(2026020001, NhlImportStages::VALIDATE_SUMMARY, 'error');
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 2,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun', $validation))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_APPROVED);

    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::VALIDATE_SUMMARY,
        'status' => 'completed',
    ]);
});

it('reruns validation without dispatching unit work when totals now match', function (): void {
    Bus::fake();
    ($this->insertGame)();
    ($this->makePlayer)(8478402);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::VALIDATE_SUMMARY => 'error',
    ]);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun', $validation))
        ->assertOk()
        ->assertJsonPath('status', NhlGameValidation::STATUS_APPROVED);

    Bus::assertNotDispatched(MakeShiftUnitsNhlJob::class);
});

it('queues a summary rerun from validation triage', function (): void {
    Bus::fake();
    ($this->insertGame)();
    ($this->fakeSourcePreflight)([]);
    ($this->insertProgress)(2026020001, NhlImportStages::SUMMARY, 'error');
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun-summary', $validation))
        ->assertOk()
        ->assertJsonPath('status', 'summary_queued');

    Bus::assertDispatched(SummarizePbpNhlJob::class);
});

it('queues a boxscore rerun from validation triage', function (): void {
    Bus::fake();
    ($this->insertGame)();
    ($this->fakeSourcePreflight)([]);
    ($this->insertProgress)(2026020001, NhlImportStages::BOXSCORE, 'error');
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rerun-boxscore', $validation))
        ->assertOk()
        ->assertJsonPath('status', 'boxscore_queued');

    Bus::assertDispatched(ImportBoxscoreNhlJob::class);
});

it('rejects unsupported play-by-play game types before storing events', function (): void {
    $importer = new class extends ImportNHLPlayByPlay {
        public function getAPIData(
            string $service,
            string $endpointKey,
            array $replacements = [],
            array $query = [],
            bool $decodeJson = true
        ): array|string {
            return [
                'season' => 20262027,
                'gameType' => 9,
                'gameDate' => '2026-10-01',
                'homeTeam' => ['id' => 1, 'score' => 0, 'sog' => 0, 'abbrev' => 'TOR'],
                'awayTeam' => ['id' => 2, 'score' => 0, 'sog' => 0, 'abbrev' => 'MTL'],
                'plays' => [
                    [
                        'eventId' => 1,
                        'periodDescriptor' => ['number' => 1, 'periodType' => 'REG'],
                        'timeInPeriod' => '00:01',
                        'timeRemaining' => '19:59',
                        'typeCode' => 506,
                        'typeDescKey' => 'shot-on-goal',
                        'sortOrder' => 1,
                        'details' => [
                            'eventOwnerTeamId' => 1,
                            'shootingPlayerId' => 8478402,
                        ],
                    ],
                ],
            ];
        }
    };

    expect(fn () => $importer->import(2026020001))
        ->toThrow(\DomainException::class, 'Unsupported NHL game type 9');

    $this->assertDatabaseCount('play_by_plays', 0);
    $this->assertDatabaseMissing('nhl_games', ['nhl_game_id' => 2026020001]);
});

it('queues validation game rebuild setup without doing rebuild work in the request', function (): void {
    Bus::fake();
    ($this->insertGame)();
    ($this->fakeSourcePreflight)([]);
    ($this->makePlayer)(8478402);
    ($this->insertPipeline)(2026020001, [
        NhlImportStages::PBP => 'completed',
        NhlImportStages::SUMMARY => 'completed',
        NhlImportStages::BOXSCORE => 'completed',
        NhlImportStages::SHIFTS => 'completed',
        NhlImportStages::SHIFT_UNITS => 'completed',
        NhlImportStages::CONNECT_EVENTS => 'completed',
        NhlImportStages::HTML_PBP_VERIFY => 'completed',
        NhlImportStages::SUM_GAME_UNITS => 'completed',
        NhlImportStages::VALIDATE_SUMMARY => 'error',
    ]);

    $playId = DB::table('play_by_plays')->insertGetId([
        'nhl_game_id' => 2026020001,
        'nhl_event_id' => 55,
        'period' => 1,
        'time_in_period' => '00:08',
        'type_desc_key' => 'goal',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    ($this->insertBoxscore)(2026020001, 8478402);
    ($this->insertSummary)(2026020001, 8478402);

    DB::table('nhl_shifts')->insert([
        'nhl_game_id' => 2026020001,
        'nhl_player_id' => 8478402,
        'shift_number' => 1,
        'period' => 1,
        'start_time' => '00:00',
        'end_time' => '00:30',
        'duration' => '00:30',
        'shift_start_seconds' => 0,
        'shift_end_seconds' => 30,
        'shift_duration_seconds' => 30,
        'team_abbrev' => 'TOR',
        'team_name' => 'Toronto Maple Leafs',
        'first_name' => 'Test',
        'last_name' => 'Player',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $unitId = DB::table('nhl_units')->insertGetId([
        'team_abbrev' => 'TOR',
        'unit_type' => 'F',
        'composition_hash' => 'test-unit',
        'composition_player_ids' => json_encode([8478402]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $unitShiftId = DB::table('nhl_unit_shifts')->insertGetId([
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'unit_id' => $unitId,
        'nhl_game_id' => 2026020001,
        'period' => 1,
        'start_time' => '00:00',
        'end_time' => '00:30',
        'start_game_seconds' => 0,
        'end_game_seconds' => 30,
        'seconds' => 30,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('event_unit_shifts')->insert([
        'event_id' => $playId,
        'unit_shift_id' => $unitShiftId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('nhl_unit_game_summaries')->insert([
        'nhl_game_id' => 2026020001,
        'unit_id' => $unitId,
        'team_id' => 1,
        'team_abbrev' => 'TOR',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $validation = NhlGameValidation::create([
        'nhl_game_id' => 2026020001,
        'validation_type' => NhlGameValidation::TYPE_SUMMARY_BOXSCORE,
        'status' => NhlGameValidation::STATUS_FAILED,
        'mismatch_count' => 1,
        'checked_at' => now(),
    ]);
    NhlGameValidationDelta::create([
        'validation_id' => $validation->id,
        'nhl_player_id' => 8478402,
        'field' => 'sog',
        'boxscore_value' => '1',
        'summary_value' => '2',
        'delta' => 1,
    ]);

    $this->actingAs(($this->makeSuperAdmin)())
        ->postJson(route('admin.nhl-validations.rebuild-game', $validation))
        ->assertOk()
        ->assertJsonPath('status', 'game_rebuild_queued');

    $this->assertDatabaseHas('nhl_units', ['id' => $unitId]);
    $this->assertDatabaseHas('nhl_import_progress', [
        'game_id' => '2026020001',
        'import_type' => NhlImportStages::PBP,
        'status' => 'completed',
    ]);
    $this->assertDatabaseHas('nhl_game_validations', ['id' => $validation->id]);

    Bus::assertDispatched(RebuildNhlGameImportJob::class, function (RebuildNhlGameImportJob $job): bool {
        return $job->gameId === 2026020001 && $job->runId === null;
    });
    Bus::assertNotDispatched(PreflightNhlGameImportRebuildJob::class);
    Bus::assertNotDispatched(ImportPbpNhlJob::class);
});

it('drops a uniquely overlapping numbered alternate before an unrelated equal duration shift', function (): void {
    ($this->insertGame)();
    ($this->makePlayer)(8477934);
    ($this->insertBoxscore)(2026020001, 8477934, ['toi' => '01:21', 'toi_seconds' => 81, 'shifts' => 2]);
    $importer = new class extends ImportNhlShifts {
        public function getAPIDataFullUrl(string $url): array
        {
            $rows = [];
            foreach ([[17, '02:47', '03:23', '00:36'], [19, '08:42', '09:18', '00:36'], [19, '08:43', '09:28', '00:45']] as $index => [$number, $start, $end, $duration]) {
                $rows[] = ['playerId' => 8477934, 'shiftNumber' => $number, 'period' => 3,
                    'startTime' => $start, 'endTime' => $end, 'duration' => $duration,
                    'teamAbbrev' => 'TOR', 'teamName' => 'Toronto', 'firstName' => 'Test', 'lastName' => 'Player',
                    'eventNumber' => $index + 1, 'typeCode' => 517];
            }

            return ['data' => $rows];
        }
    };
    expect($importer->import('2026020001'))->toBe(2);
    $this->assertDatabaseHas('nhl_shifts', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 8477934,
        'shift_start_seconds' => 2567, 'shift_end_seconds' => 2603]);
    $this->assertDatabaseMissing('nhl_shifts', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 8477934,
        'shift_start_seconds' => 2922]);
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => 2026020001, 'nhl_player_id' => 8477934,
        'toi' => 81, 'shifts' => 2]);
});


it('declines an HTML correction that would duplicate skater exposure', function (string $type, array $players, int $start, int $end): void {
    $fixture = ($this->htmlExposureCorrection)('expiry');
    $unit = app(\App\Services\ResolveNhlUnit::class)->resolve($type, $players, 'TOR');
    DB::table('nhl_unit_shifts')->insert([
        'unit_id' => $unit->id, 'nhl_game_id' => 2026020001, 'period' => 1,
        'team_id' => 1, 'team_abbrev' => 'TOR', 'start_time' => '03:00', 'end_time' => '03:15',
        'start_game_seconds' => $start, 'end_game_seconds' => $end, 'seconds' => $end - $start,
    ]);
    $before = DB::table('nhl_unit_shifts')->orderBy('id')->get()->toArray();
    $plays = DB::table('play_by_plays')->orderBy('id')->get()->toArray();
    $fixture['linker']->connect();
    expect(DB::table('nhl_unit_shifts')->orderBy('id')->get()->toArray())->toEqual($before)
        ->and(DB::table('play_by_plays')->orderBy('id')->get()->toArray())->toEqual($plays);
})->with([
    'same strength later start' => ['F', [101], 181, 190],
    'same strength earlier start' => ['F', [101], 175, 185],
    'second group has extra member' => ['D', [102, 201], 180, 190],
    'second group later interval' => ['D', [102], 185, 195],
    'same strength different unit type' => ['D', [101], 180, 190],
    'opposite strength' => ['PP', [101], 180, 190],
]);

it('allows an HTML correction to replace its own natural key without duplicating time', function (): void {
    $fixture = ($this->htmlExposureCorrection)('expiry');
    $unit = app(\App\Services\ResolveNhlUnit::class)->resolve('F', [101], 'TOR');
    $id = DB::table('nhl_unit_shifts')->insertGetId([
        'unit_id' => $unit->id, 'nhl_game_id' => 2026020001, 'period' => 1,
        'team_id' => 1, 'team_abbrev' => 'TOR', 'start_time' => '03:00', 'end_time' => '03:05',
        'start_game_seconds' => 180, 'end_game_seconds' => 185, 'seconds' => 5,
    ]);
    $fixture['linker']->connect();
    $this->assertDatabaseHas('nhl_unit_shifts', ['id' => $id, 'start_game_seconds' => 180, 'end_game_seconds' => 190, 'seconds' => 10]);
    expect(DB::table('nhl_unit_shifts')->where('unit_id', $unit->id)->where('nhl_game_id', 2026020001)
        ->where('start_game_seconds', 180)->count())->toBe(1);
});

it('ignores disjoint scope and touching endpoints when checking correction overlaps', function (string $scope): void {
    $fixture = ($this->htmlExposureCorrection)('expiry');
    $game = $scope === 'other game' ? 2026020002 : 2026020001;
    $team = $scope === 'other team' ? 'MTL' : 'TOR';
    if ($game !== 2026020001) {
        ($this->insertGame)($game);
    }
    $start = $scope === 'touching end' ? 190 : 170;
    $end = $scope === 'touching start' ? 180 : 200;
    $unit = app(\App\Services\ResolveNhlUnit::class)->resolve('D', [102], $team);
    DB::table('nhl_unit_shifts')->insert([
        'unit_id' => $unit->id, 'nhl_game_id' => $game, 'period' => 1,
        'team_id' => $team === 'TOR' ? 1 : 2, 'team_abbrev' => $team, 'start_time' => '03:00', 'end_time' => '03:20',
        'start_game_seconds' => $start, 'end_game_seconds' => $end, 'seconds' => $end - $start,
    ]);
    $fixture['linker']->connect();
    $this->assertDatabaseHas('nhl_unit_shifts', ['nhl_game_id' => 2026020001, 'team_id' => 1,
        'start_game_seconds' => 180, 'end_game_seconds' => 190, 'seconds' => 10]);
})->with(['touching start', 'touching end', 'other game', 'other team']);
