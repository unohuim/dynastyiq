<?php

declare(strict_types=1);

use App\Models\ApiClient;
use App\Models\NhlGame;
use App\Models\NhlPlayerInjury;
use App\Models\NhlStartingGoalieObservation;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Services\NhlAnticipatedLineupPayload;
use App\Services\NhlStartingGoalieSelector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-25 15:00:00 UTC'));
    config(['cache.default' => 'array']);
    Bus::fake();
    Http::preventStrayRequests();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    DB::table('nhl_teams')->insertOrIgnore([['nhl_id' => 10, 'abbrev' => 'TOR'], ['nhl_id' => 8, 'abbrev' => 'MTL']]);
    $this->game = NhlGame::create(['nhl_game_id' => 2026020390, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2026-11-25', 'start_time_utc' => '2026-11-26 00:00:00', 'game_state' => 'FUT',
        'game_dow' => 'Wednesday', 'game_month' => 'November', 'away_team_id' => 8, 'home_team_id' => 10,
        'away_team_abbrev' => 'MTL', 'home_team_abbrev' => 'TOR']);
    $lines = [];
    foreach (range(1, 18) as $index) {
        $name = 'Fixture'.chr(96 + $index).' Skater'.chr(96 + $index);
        Player::create(['nhl_id' => 8800000 + $index, 'full_name' => $name,
            'first_name' => explode(' ', $name)[0], 'last_name' => explode(' ', $name)[1],
            'position' => $index <= 12 ? 'C' : 'D', 'pos_type' => $index <= 12 ? 'F' : 'D', 'team_abbrev' => 'TOR']);
        $key = $index <= 12 ? 'F'.(int) ceil($index / 3) : 'D'.(int) ceil(($index - 12) / 2);
        $lines[$key][] = $name;
    }
    foreach ([19 => 'Alpha Keeper', 20 => 'Bravo Keeper', 21 => 'Charlie Keeper', 22 => 'Delta Keeper'] as $index => $name) {
        Player::create(['nhl_id' => 8800000 + $index, 'full_name' => $name,
            'first_name' => explode(' ', $name)[0], 'last_name' => 'Keeper',
            'position' => 'G', 'pos_type' => 'G', 'team_abbrev' => 'TOR']);
    }
    $this->text = collect($lines)->map(fn (array $names, string $key): string => $key.': '.implode(', ', $names))->implode("\n");
    $this->client = ApiClient::create(['name' => 'Goalie pairs', 'slug' => 'goalie-pairs',
        'token_hash' => ApiClient::hashToken('goalie-pair-token'), 'scopes' => ['nhl-lineups:write', 'nhl-stats:read']]);
    $this->admin = User::factory()->create();
    $role = Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->rows = fn (array $ids): array => collect($ids)->map(fn (int $id, int $index): array => [
        'nhl_player_id' => $id, 'player_name' => Player::where('nhl_id', $id)->value('full_name'),
        'lineup_role' => 'goalie', 'line_key' => 'G', 'slot_index' => $index + 1,
    ])->all();
    $this->resolve = fn (array $rows, int $starter = 8800019): array => app(NhlStartingGoalieSelector::class)
        ->withGoaliePair($this->game, 'TOR', $rows, ['nhl_player_id' => $starter]);
    $this->ids = fn (array $rows): array => collect($rows)->where('lineup_role', 'goalie')->pluck('nhl_player_id')->all();
    $this->submit = fn (?string $text = null) => $this->withToken('goalie-pair-token')->postJson('/api/nhl-lineups', [
        'nhl_game_id' => 2026020390, 'team_abbrev' => 'TOR',
        'text' => $text ?? $this->text."\nGoalies\nAlpha Keeper\nBravo Keeper",
    ]);
    $this->read = fn () => $this->withToken('goalie-pair-token')->getJson('/api/nhl/lineups/2026020390');
    $this->injure = fn (int $id) => NhlPlayerInjury::create(['nhl_player_id' => $id,
        'player_name' => Player::where('nhl_id', $id)->value('full_name'), 'team_abbrev' => 'TOR',
        'availability' => 'out', 'evidence_level' => 'reported', 'status_text' => 'Out',
        'sources' => ['fixture'], 'first_observed_at' => now()->subDay(), 'last_observed_at' => now(), 'last_seen_at' => now()]);
    $this->historyId = 2026020100;
    $this->appearance = function (int $id, string $date = '2026-11-01', string $season = '20262027', int $toi = 3600, int $type = 2): void {
        $gameId = $this->historyId++;
        NhlGame::create(['nhl_game_id' => $gameId, 'season_id' => $season, 'game_type' => $type,
            'game_date' => $date, 'game_state' => 'OFF', 'game_dow' => 'Sunday', 'game_month' => 'November',
            'away_team_abbrev' => 'MTL', 'home_team_abbrev' => 'TOR']);
        DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $gameId, 'nhl_player_id' => $id,
            'nhl_team_id' => 10, 'toi' => $toi]);
    };
});

afterEach(function (): void {
    Http::assertNothingSent();
    $this->travelBack();
});

it('retains an explicitly listed eligible backup', function (): void {
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800021]))))->toBe([8800019, 8800021]);
});

it('moves the old starter to backup when the listed backup starts', function (): void {
    $pair = ($this->resolve)(($this->rows)([8800019, 8800020]), 8800020);
    expect(($this->ids)($pair))->toBe([8800020, 8800019])
        ->and(array_column($pair, 'is_starter'))->toBe([true, false]);
});

it('keeps the listed backup when a third goalie becomes starter', function (): void {
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800020]), 8800021)))->toBe([8800021, 8800020]);
});

it('uses the other listed goalie before considering higher GP candidates', function (): void {
    ($this->appearance)(8800021);
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019]), 8800020)))->toBe([8800020, 8800019]);
});

it('chooses the remaining goalie with the most current season appearances', function (): void {
    ($this->appearance)(8800021);
    ($this->appearance)(8800021);
    ($this->appearance)(8800020);
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800021]);
});

it('prefers current season GP over last season volume', function (): void {
    ($this->appearance)(8800020);
    ($this->appearance)(8800021, '2025-11-01', '20252026');
    ($this->appearance)(8800021, '2025-11-02', '20252026');
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800020]);
});

it('uses last season GP when candidates have no current season appearances', function (): void {
    ($this->appearance)(8800021, '2025-11-01', '20252026');
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800021]);
});

it('does not count dressed but unused backups as appearances', function (): void {
    ($this->appearance)(8800021, toi: 0);
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800020]);
});

it('does not use target day results when ranking backups', function (): void {
    ($this->appearance)(8800021, '2026-11-25');
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800020]);
});

it('does not use future results when ranking backups', function (): void {
    ($this->appearance)(8800021, '2026-12-01');
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800020]);
});

it('does not count preseason appearances as regular season GP', function (): void {
    ($this->appearance)(8800021, type: 1);
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800020]);
});

it('replaces an injured backup with an eligible team goalie', function (): void {
    ($this->injure)(8800020);
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800020]))))->toBe([8800019, 8800021]);
});

it('does not choose a goalie currently assigned to another team', function (): void {
    Player::where('nhl_id', 8800020)->update(['team_abbrev' => 'MTL']);
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800020]))))->toBe([8800019, 8800021]);
});

it('does not choose a skater as backup', function (): void {
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800001]))))->toBe([8800019, 8800020]);
});

it('replaces a duplicate goalie rather than returning one identity twice', function (): void {
    expect(($this->ids)(($this->resolve)(($this->rows)([8800019, 8800019]))))->toBe([8800019, 8800020]);
});

it('returns exactly two goalie slots even if the input has extra goalies', function (): void {
    $pair = ($this->resolve)(($this->rows)([8800019, 8800020, 8800021]));
    expect(($this->ids)($pair))->toBe([8800019, 8800020])->and(array_column($pair, 'slot_index'))->toBe([1, 2]);
});

it('does not promote an explicitly scratched goalie to backup', function (): void {
    $scratch = ['nhl_player_id' => 8800020, 'lineup_role' => 'scratch', 'line_key' => 'SCR', 'slot_index' => 1];
    expect(($this->ids)(($this->resolve)([$scratch])))->toBe([8800019, 8800021]);
});

it('rejects an upcoming lineup when no second eligible goalie exists', function (): void {
    Player::whereIn('nhl_id', [8800020, 8800021, 8800022])->update(['team_abbrev' => 'MTL']);
    expect(fn () => ($this->resolve)([]))->toThrow(ValidationException::class, 'Two distinct eligible goalies');
});

it('rejects an injured selected starter rather than silently choosing another', function (): void {
    ($this->injure)(8800019);
    expect(fn () => ($this->resolve)([]))->toThrow(ValidationException::class, 'eligible starting goalie');
});

it('leaves completed game participants unchanged', function (): void {
    $this->game->update(['game_state' => 'OFF']);
    $rows = ($this->rows)([8800019]);
    expect(($this->resolve)($rows))->toBe($rows);
});

it('persists a partner submission and reads the same two goalies through HTTP', function (): void {
    ($this->submit)()->assertCreated();
    $this->assertDatabaseHas('nhl_lineup_observation_players', ['nhl_player_id' => 8800020, 'line_key' => 'G', 'slot_index' => 2]);
    $read = ($this->read)()->assertOk()->assertJsonCount(20, 'game.teams.home.players');
    expect(($this->ids)($read->json('game.teams.home.players')))->toBe([8800019, 8800020]);
});

it('swaps the effective HTTP lineup after a manual starter update without rewriting evidence', function (): void {
    ($this->submit)()->assertCreated();
    $this->actingAs($this->admin)->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR',
        'player_id' => Player::where('nhl_id', 8800020)->value('id')])->assertOk();
    $this->assertDatabaseHas('nhl_starting_goalie_observations', ['nhl_player_id' => 8800020, 'provider' => 'manual']);
    $this->assertDatabaseHas('nhl_lineup_observation_players', ['nhl_player_id' => 8800019, 'line_key' => 'G', 'slot_index' => 1]);
    $read = ($this->read)()->assertOk();
    expect(($this->ids)($read->json('game.teams.home.players')))->toBe([8800020, 8800019]);
});

it('swaps the lineup after a newer provider report selects the listed backup', function (): void {
    ($this->submit)()->assertCreated();
    NhlStartingGoalieObservation::create(['nhl_game_id' => 2026020390, 'game_date' => '2026-11-25',
        'team_abbrev' => 'TOR', 'opponent_abbrev' => 'MTL', 'is_home' => true, 'nhl_player_id' => 8800020,
        'player_name' => 'Bravo Keeper', 'provider' => 'rotowire', 'status' => 'confirmed', 'fetched_at' => now()]);
    $read = ($this->read)()->assertOk();
    expect(($this->ids)($read->json('game.teams.home.players')))->toBe([8800020, 8800019]);
});

it('fills an omitted backup without claiming it was in the submitted observation', function (): void {
    ($this->appearance)(8800021);
    ($this->submit)($this->text."\nGoalies\nAlpha Keeper")->assertCreated();
    $this->assertDatabaseMissing('nhl_lineup_observation_players', ['nhl_player_id' => 8800021]);
    $read = ($this->read)()->assertOk();
    expect(($this->ids)($read->json('game.teams.home.players')))->toBe([8800019, 8800021]);
});

it('rejects a manual starter change with no eligible backup before saving a report', function (): void {
    Player::whereIn('nhl_id', [8800020, 8800021, 8800022])->update(['team_abbrev' => 'MTL']);
    $this->actingAs($this->admin)->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR',
        'player_id' => Player::where('nhl_id', 8800019)->value('id')])->assertUnprocessable()->assertJsonValidationErrors('goalies');
    $this->assertDatabaseCount('nhl_starting_goalie_observations', 0);
});

it('blocks unauthenticated starter updates', function (): void {
    $this->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR', 'player_id' => 1])->assertUnauthorized();
});

it('blocks starter updates by users without super admin permission', function (): void {
    $this->actingAs(User::factory()->create())->postJson('/games/2026020390/starting-goalie', [
        'team_abbrev' => 'TOR', 'player_id' => 1])->assertForbidden();
});

it('blocks partner submissions without lineup write scope', function (): void {
    $this->client->update(['scopes' => ['nhl-stats:read']]);
    ($this->submit)()->assertForbidden();
    $this->assertDatabaseCount('nhl_lineup_observations', 0);
});

it('blocks partner lineup reads without stats read scope', function (): void {
    $this->client->update(['scopes' => ['nhl-lineups:write']]);
    ($this->read)()->assertForbidden();
});

it('does not mutate skater assignments while resolving goalie slots', function (): void {
    $skater = ['nhl_player_id' => 8800001, 'lineup_role' => 'forward', 'line_key' => 'F1', 'slot_index' => 1];
    $pair = ($this->resolve)([$skater, ...($this->rows)([8800019, 8800020])], 8800020);
    expect($pair[0])->toBe($skater)->and(($this->ids)($pair))->toBe([8800020, 8800019]);
});

it('passes both goalies and the selected starter into the prediction participant snapshot', function (): void {
    ($this->submit)()->assertCreated();
    $this->actingAs($this->admin)->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR',
        'player_id' => Player::where('nhl_id', 8800020)->value('id')])->assertOk();
    $record = app(\App\Services\NhlCustomGamePredictionInputs::class)->anticipatedParticipants($this->game, teamAbbrev: 'TOR');
    expect($record['starters'][10])->toBe(8800020)
        ->and(($this->ids)($record['lineups'][10]['players']))->toBe([8800020, 8800019]);
});

it('honors a valid explicit backup attached to the selected starter report', function (): void {
    $pair = app(NhlStartingGoalieSelector::class)->withGoaliePair($this->game, 'TOR',
        ($this->rows)([8800019, 8800020]), ['nhl_player_id' => 8800019, 'backup' => ['nhl_player_id' => 8800021]]);
    expect(($this->ids)($pair))->toBe([8800019, 8800021]);
});

it('can resolve a complete pair by prior GP when neither goalie was supplied', function (): void {
    ($this->appearance)(8800021);
    $pair = app(NhlStartingGoalieSelector::class)->withGoaliePair($this->game, 'TOR', [], null);
    expect(($this->ids)($pair))->toBe([8800021, 8800019]);
});

it('keeps active prediction protection on manual starter changes', function (): void {
    NhlGame::predictionActivity(2026020390, 'pair-regression', true);
    try {
        $this->actingAs($this->admin)->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR',
            'player_id' => Player::where('nhl_id', 8800020)->value('id')])->assertConflict();
        $this->assertDatabaseCount('nhl_starting_goalie_observations', 0);
    } finally {
        NhlGame::predictionActivity(2026020390, 'pair-regression', false);
    }
});

it('excludes the starter from GP ranking even when the starter has the most appearances', function (): void {
    ($this->appearance)(8800019);
    ($this->appearance)(8800019);
    ($this->appearance)(8800021);
    expect(($this->ids)(($this->resolve)([])))->toBe([8800019, 8800021]);
});

it('blocks unauthenticated partner lineup submissions', function (): void {
    $this->postJson('/api/nhl-lineups', ['nhl_game_id' => 2026020390, 'team_abbrev' => 'TOR',
        'text' => $this->text])->assertUnauthorized();
});

it('blocks unauthenticated partner lineup reads', function (): void {
    $this->getJson('/api/nhl/lineups/2026020390')->assertUnauthorized();
});

it('rejects a super admin starter choice from another team', function (): void {
    Player::where('nhl_id', 8800020)->update(['team_abbrev' => 'MTL']);
    $this->actingAs($this->admin)->postJson('/games/2026020390/starting-goalie', ['team_abbrev' => 'TOR',
        'player_id' => Player::where('nhl_id', 8800020)->value('id')])->assertUnprocessable();
    $this->assertDatabaseCount('nhl_starting_goalie_observations', 0);
});

it('rejects a partner lineup for a team not participating in this game', function (): void {
    ($this->submit)()->assertCreated();
    $this->withToken('goalie-pair-token')->postJson('/api/nhl-lineups', ['nhl_game_id' => 2026020390,
        'team_abbrev' => 'BOS', 'text' => $this->text])->assertUnprocessable();
    $this->assertDatabaseCount('nhl_current_lineups', 1);
});
