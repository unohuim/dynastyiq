<?php

declare(strict_types=1);

use App\Models\IntegrationSecret;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    CarbonImmutable::setTestNow('2026-12-08T16:00:00Z');
    Bus::fake(); Http::preventStrayRequests(); Process::fake();
    config(['apiurls.fantrax.base' => 'https://fantrax.test/fxea', 'apiurls.fantrax.browser_profile_path' => null]);
    $this->user = User::factory()->create();
    IntegrationSecret::create(['user_id' => $this->user->id, 'provider' => 'fantrax', 'secret' => 'fixture', 'status' => 'connected']);
    $this->league = PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'fixture', 'name' => 'Fixture', 'sport' => 'hockey']);
    $this->mine = PlatformTeam::create(['platform_league_id' => $this->league->id, 'platform_team_id' => 'mine', 'name' => 'My Team']);
    $this->opponent = PlatformTeam::create(['platform_league_id' => $this->league->id, 'platform_team_id' => 'opponent', 'name' => 'Opponent']);
    $this->user->platformLeagues()->attach($this->league->id, ['team_id' => $this->mine->id, 'is_active' => true, 'is_visible' => true]);
    $this->info = ['scoringSystem' => ['type' => 'HEAD_TO_HEAD_POINTS_BASED'],
        'scoringPeriods' => [['number' => 11, 'startDate' => '2026-12-07T00:00:00-0500', 'endDate' => '2026-12-13T23:59:59-0500']],
        'matchups' => [['period' => 11, 'matchupList' => [['away' => ['id' => 'mine'], 'home' => ['id' => 'opponent']]]]]];
    $data = ['displayedSelections' => ['period' => 11, 'viewTypeId' => '2'],
        'scoringCategoriesPerGroup' => ['2010' => [['id' => '2010#G', 'shortName' => 'G', 'name' => 'Goals']],
            '2020' => [['id' => '2020#SV', 'shortName' => 'SV', 'name' => 'Saves']]],
        'scorerMap' => [], 'statsPerTeam' => ['allTeamsStats' => []]];
    foreach (['mine', 'opponent'] as $team) {
        foreach (['2010' => ['skater', 'G'], '2020' => ['goalie', 'SV']] as $group => [$kind, $stat]) {
            $id = $team.$kind;
            $data['scorerMap']['ACTIVE'][$team][$group][] = ['scorer' => ['scorerId' => $id,
                'name' => $team.' '.$kind, 'posShortNames' => $kind === 'goalie' ? 'G' : 'C', 'teamShortName' => 'BOS']];
            $data['statsPerTeam']['allTeamsStats'][$team]['ACTIVE']['statsMap'][$id] = ['object1' => 4.5,
                'object2' => [['scipId' => $group.'#'.$stat, 'sv' => '1', 'av' => 1, 'fpts' => 4.5]]];
        }
        $data['statsPerTeam']['allTeamsStats'][$team]['ACTIVE']['statsMap']['_ALL'] = ['object1' => 9];
        $data['statsPerTeam']['allTeamsStats'][$team]['BENCH']['statsMap']['bench'] = ['object1' => 100];
    }
    $this->rpc = ['responses' => [['data' => $data]]];
    $this->rpcStatus = 200;
    $this->rpcUrl = 'https://www.fantrax.com/fxpa/req?leagueId=fixture';
    Http::fake(['https://fantrax.test/fxea/general/getLeagueInfo*' => fn () => Http::response($this->info),
        $this->rpcUrl => fn () => Http::response($this->rpc, $this->rpcStatus)]);
    $this->url = '/leagues/'.$this->league->id.'/matchup-players-payload';
    $this->params = ['period' => 11, 'away_team_id' => 'mine', 'home_team_id' => 'opponent'];
    $this->read = fn (array $extra = []) => $this->actingAs($this->user)->getJson($this->url.'?'.http_build_query([...$this->params, ...$extra]));
});

afterEach(function (): void { CarbonImmutable::setTestNow(); });

it('requires authentication for player performance', function (): void {
    $this->getJson($this->url.'?'.http_build_query($this->params))->assertUnauthorized();
    Http::assertNothingSent(); Process::assertNothingRan();
});
it('requires a ready provider connection for player performance', function (): void {
    IntegrationSecret::where('user_id', $this->user->id)->delete();
    ($this->read)()->assertStatus(409); Http::assertNothingSent();
});
it('hides player performance from an unassigned viewer', function (): void {
    $this->user->platformLeagues()->detach($this->league->id);
    ($this->read)()->assertNotFound(); Http::assertNothingSent();
});
it('rejects inactive player performance memberships', function (): void {
    $this->user->platformLeagues()->updateExistingPivot($this->league->id, ['is_active' => false]);
    ($this->read)()->assertNotFound(); Http::assertNothingSent();
});
it('validates the selected scoring period', function (): void {
    ($this->read)(['period' => 'bad'])->assertUnprocessable(); Http::assertNothingSent();
});
it('rejects arbitrary team selectors before contacting the provider', function (): void {
    ($this->read)(['away_team_id' => 'mine../other'])->assertUnprocessable(); Http::assertNothingSent();
});
it('does not request arbitrary teams outside the current matchup', function (): void {
    ($this->read)(['home_team_id' => 'foreign'])->assertNotFound();
    Http::assertSentCount(1); Process::assertNothingRan();
});
it('does not request another scoring period with current team IDs', function (): void {
    ($this->read)(['period' => 10])->assertNotFound(); Http::assertSentCount(1);
});
it('applies the existing division scope before the player request', function (): void {
    $this->league->update(['settings' => ['league_shape' => ['player_pool_scope' => 'division']]]);
    $this->mine->update(['extras' => ['fantrax' => ['division' => 'A']]]);
    $this->opponent->update(['extras' => ['fantrax' => ['division' => 'B']]]);
    ($this->read)()->assertNotFound(); Http::assertSentCount(1);
});
it('returns period earned skater and goalie performance for both selected teams', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('status', 'available')->assertJsonPath('period', 11)
        ->assertJsonPath('teams.away.groups.0.players.0.name', 'mine skater')
        ->assertJsonPath('teams.home.groups.1.players.0.name', 'opponent goalie')
        ->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 4.5);
});
it('requests period totals rather than daily or season totals', function (): void {
    ($this->read)()->assertOk();
    Http::assertSent(fn ($request) => $request->url() === $this->rpcUrl
        && $request['msgs'][0]['method'] === 'getLiveScoringStats'
        && $request['msgs'][0]['data']['period'] === '11' && $request['msgs'][0]['data']['viewType'] === '2'
        && $request['msgs'][0]['data']['matchupId'] === 'mine_opponent');
});
it('excludes bench and synthetic team total rows from earned player results', function (): void {
    ($this->read)()->assertOk()->assertJsonCount(1, 'teams.away.groups.0.players')
        ->assertJsonMissing(['fantrax_player_id' => 'bench'])->assertJsonMissing(['fantrax_player_id' => '_ALL']);
});
it('omits provider players with a known zero fantasy point total', function (): void {
    $this->rpc['responses'][0]['data']['statsPerTeam']['allTeamsStats']['mine']['ACTIVE']['statsMap']['mineskater'] =
        ['object1' => 0, 'object2' => [['scipId' => '2010#G', 'sv' => '0', 'av' => 0, 'fpts' => 0]]];
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('returns league provided category labels and keys', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('teams.home.groups.1.columns.0.key', '2020#SV')
        ->assertJsonPath('teams.home.groups.1.columns.0.label', 'SV');
});
it('does not relabel category leagues as fantasy points leagues', function (): void {
    $this->info['scoringSystem']['type'] = 'HEAD_TO_HEAD_ROTI_SINGLE_WIN';
    ($this->read)()->assertOk()->assertJsonPath('points_based', false);
});
it('rejects a returned daily period even when the team IDs match', function (): void {
    $this->rpc['responses'][0]['data']['displayedSelections']['viewTypeId'] = '1';
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});
it('rejects a returned different scoring period', function (): void {
    $this->rpc['responses'][0]['data']['displayedSelections']['period'] = 1;
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});
it('does not call browser support when public period stats are available', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('status', 'available'); Process::assertNothingRan();
});
it('marks sign in gated API performance unavailable without launching a browser', function (): void {
    $this->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')
        ->assertJsonPath('message', 'League scoring rules are not available for local calculation.')
        ->assertJsonMissingPath('teams');
    Process::assertNothingRan();
});
it('ignores an existing configured browser profile for matchup performance', function (): void {
    $this->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    config(['apiurls.fantrax.browser_profile_path' => base_path('tests')]);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable');
    Process::assertNothingRan(); Http::assertSentCount(2);
});
it('marks API membership rejection unavailable without exposing provider errors', function (): void {
    $this->rpc = ['pageError' => ['code' => 'NOT_MEMBER_OF_LEAGUE', 'detail' => 'private provider detail']];
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('pageError');
    Process::assertNothingRan();
});
it('keeps missing team performance unavailable instead of inventing zero rows', function (): void {
    unset($this->rpc['responses'][0]['data']['statsPerTeam']['allTeamsStats']['opponent']);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});
it('does not persist or queue player performance results', function (): void {
    $before = $this->league->fresh()->getAttributes(); Bus::fake();
    ($this->read)()->assertOk();
    expect($this->league->fresh()->getAttributes())->toBe($before); Bus::assertNothingDispatched();
});
it('does not expose raw RPC responses or other teams', function (): void {
    $this->rpc['privateCookieData'] = 'do-not-return';
    ($this->read)()->assertOk()->assertJsonMissingPath('responses')->assertJsonMissingPath('privateCookieData');
});
it('returns private no store player results', function (): void {
    $response = ($this->read)()->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});
it('keeps provider player failures nonfatal to matchup navigation', function (): void {
    Http::fake([$this->rpcUrl => Http::response('Unavailable', 503)]);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable');
});
it('uses only the fixed read only method in the API request', function (): void {
    ($this->read)()->assertOk();
    Http::assertSent(fn ($request) => $request->url() === $this->rpcUrl
        && count($request['msgs']) === 1 && $request['msgs'][0]['method'] === 'getLiveScoringStats');
    Process::assertNothingRan();
});
it('does not attach saved browser credentials to player API requests', function (): void {
    ($this->read)()->assertOk();
    Http::assertSent(fn ($request) => $request->url() === $this->rpcUrl
        && ! $request->hasHeader('Cookie') && ! $request->hasHeader('Authorization'));
    Process::assertNothingRan();
});

it('retains points earned while active even if the player is now listed on the bench', function (): void {
    $data = &$this->rpc['responses'][0]['data'];
    $data['scorerMap']['BENCH']['mine']['2010'] = $data['scorerMap']['ACTIVE']['mine']['2010'];
    $data['scorerMap']['ACTIVE']['mine']['2010'] = [];
    ($this->read)()->assertOk()->assertJsonPath('status', 'available')
        ->assertJsonPath('teams.away.groups.0.players.0.name', 'mine skater')
        ->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 4.5);
});
it('does not present a complete player result when credited participant identities are missing', function (): void {
    unset($this->rpc['responses'][0]['data']['scorerMap']['ACTIVE']['mine']['2010']);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});

it('denies another connected users player performance request', function (): void {
    $other = User::factory()->create();
    IntegrationSecret::create(['user_id' => $other->id, 'provider' => 'fantrax', 'secret' => 'other', 'status' => 'connected']);
    $this->actingAs($other)->getJson($this->url.'?'.http_build_query($this->params))->assertNotFound();
    Http::assertNothingSent(); Process::assertNothingRan();
});
it('does not offer player reads for an authorized unsupported provider', function (): void {
    $this->league->update(['platform' => 'yahoo']);
    $access = $this->mock(\App\Services\FantasyLeagueAccess::class);
    $access->shouldReceive('canViewLeagues')->with($this->user)->andReturn(true);
    $access->shouldReceive('activeLeaguesForUser')->with($this->user)->andReturn(PlatformLeague::query());
    ($this->read)()->assertStatus(422); Http::assertNothingSent(); Process::assertNothingRan();
});


/** Build persisted scoring rules and historical membership evidence before the HTTP read. */
function localMatchupFixture(object $test): void
{
    $test->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    app(\App\Services\PlatformLeagueScoringCategoryService::class)->sync($test->league, [
        ['id' => 'G', 'short' => 'G', 'label' => 'Goals', 'group' => 'HOCKEY_SKATING', 'stat_key' => 'g', 'value' => 3, 'is_supported' => true],
        ['id' => 'A', 'short' => 'A', 'label' => 'Assists', 'group' => 'HOCKEY_SKATING', 'stat_key' => 'a', 'value' => 2, 'is_supported' => true],
        ['id' => 'SV', 'short' => 'SV', 'label' => 'Saves', 'group' => 'HOCKEY_GOALIE', 'stat_key' => 'sv', 'value' => .2, 'is_supported' => true],
    ]);
    $test->skater = \App\Models\Player::create(['nhl_id' => 990001, 'first_name' => 'Local', 'last_name' => 'Scorer',
        'full_name' => 'Local Scorer', 'position' => 'C', 'pos_type' => 'F', 'team_abbrev' => 'BOS']);
    $test->goalie = \App\Models\Player::create(['nhl_id' => 990002, 'first_name' => 'Local', 'last_name' => 'Goalie',
        'full_name' => 'Local Goalie', 'position' => 'G', 'pos_type' => 'G', 'is_goalie' => true, 'team_abbrev' => 'TOR']);
    $test->membership = function ($player, $team, array $extra = []): int {
        return \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->insertGetId([
            'platform_team_id' => $team->id, 'player_id' => $player->id, 'platform' => 'fantrax',
            'platform_player_id' => 'fx'.$player->nhl_id, 'status' => 'active',
            'starts_at' => '2026-12-01 00:00:00', 'ends_at' => null, ...$extra]);
    };
    $test->skaterMembership = ($test->membership)($test->skater, $test->mine);
    ($test->membership)($test->goalie, $test->opponent);
    $test->game = function (int $id, string $date, string $start): void {
        \App\Models\NhlGame::create(['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2,
            'game_date' => $date, 'game_dow' => 'Mon', 'game_month' => 'Dec', 'start_time_utc' => $start]);
    };
    ($test->game)(2026020401, '2026-12-07', '2026-12-08 00:00:00');
    $test->summary = \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020401,
        'nhl_player_id' => $test->skater->nhl_id, 'nhl_team_id' => 6, 'g' => 1, 'a' => 2, 'toi' => 1200]);
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020401,
        'nhl_player_id' => $test->goalie->nhl_id, 'nhl_team_id' => 10, 'sv' => 25, 'sa' => 27, 'ga' => 2, 'toi' => 3600]);
}

it('calculates period points from persisted league rules and game facts through HTTP', function (): void {
    localMatchupFixture($this);
    $this->assertDatabaseHas('platform_league_scoring_categories', ['platform_league_id' => $this->league->id, 'stat_key' => 'g', 'value' => 3]);
    $this->assertDatabaseHas('platform_roster_memberships', ['id' => $this->skaterMembership, 'player_id' => $this->skater->id]);
    ($this->read)()->assertOk()->assertJsonPath('source', 'diq_calculated')
        ->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7)
        ->assertJsonPath('teams.home.groups.1.players.0.fantasy_points', 5);
});
it('prefers successful provider performance over local calculation', function (): void {
    $rpc = $this->rpc; localMatchupFixture($this); $this->rpc = $rpc;
    ($this->read)()->assertOk()->assertJsonPath('source', 'fantrax')->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 4.5);
});
it('calculates locally after a provider server failure', function (): void {
    localMatchupFixture($this); $this->rpcStatus = 503;
    ($this->read)()->assertOk()->assertJsonPath('source', 'diq_calculated');
});
it('calculates locally after a malformed provider period response', function (): void {
    localMatchupFixture($this); $this->rpc = ['responses' => [['data' => ['displayedSelections' => ['period' => 9]]]]];
    ($this->read)()->assertOk()->assertJsonPath('source', 'diq_calculated');
});
it('does not expose the provider access error after successful local calculation', function (): void {
    localMatchupFixture($this);
    ($this->read)()->assertOk()->assertJsonMissingPath('message')->assertJsonMissingPath('pageError'); Process::assertNothingRan();
});
it('includes a rostered scorer even when the saved status is bench', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['status' => 'bench']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.name', 'Local Scorer');
});
it('includes a rostered scorer even when the saved status is injured reserve', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['status' => 'ir']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('excludes a known zero point player from local results', function (): void {
    localMatchupFixture($this); $this->summary->update(['g' => 0, 'a' => 0]);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('retains negative fantasy point contributions', function (): void {
    localMatchupFixture($this); $this->summary->update(['g' => 0, 'a' => 0, 'plus_minus' => -2]);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['stat_key' => 'plus_minus', 'value' => 1]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', -2);
});
it('excludes games played before the scoring period', function (): void {
    localMatchupFixture($this); $this->summary->game->update(['game_date' => '2026-12-06', 'start_time_utc' => '2026-12-06 23:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('excludes games played after the scoring period', function (): void {
    localMatchupFixture($this); $this->summary->game->update(['game_date' => '2026-12-14', 'start_time_utc' => '2026-12-15 00:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('uses Mon through Thu boundaries rather than the full week', function (): void {
    localMatchupFixture($this); $this->info['scoringPeriods'][0]['endDate'] = '2026-12-10T23:59:59-0500';
    ($this->game)(2026020402, '2026-12-11', '2026-12-12 00:00:00');
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020402, 'nhl_player_id' => $this->skater->nhl_id, 'nhl_team_id' => 6, 'g' => 9]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('uses Fri through Sun boundaries rather than the full week', function (): void {
    localMatchupFixture($this); CarbonImmutable::setTestNow('2026-12-12T16:00:00Z');
    $this->info['scoringPeriods'][0]['startDate'] = '2026-12-11T00:00:00-0500';
    ($this->game)(2026020402, '2026-12-11', '2026-12-12 00:00:00');
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020402, 'nhl_player_id' => $this->skater->nhl_id, 'nhl_team_id' => 6, 'g' => 2]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 6);
});
it('includes the exact inclusive period start timestamp with its timezone', function (): void {
    localMatchupFixture($this); $this->summary->game->update(['start_time_utc' => '2026-12-07 05:00:00']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('excludes the instant before the period start on the same calendar date', function (): void {
    localMatchupFixture($this); $this->summary->game->update(['start_time_utc' => '2026-12-07 04:59:59']);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('includes the exact inclusive period end timestamp', function (): void {
    localMatchupFixture($this); $this->summary->game->update(['game_date' => '2026-12-13', 'start_time_utc' => '2026-12-14 04:59:59']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('does not credit performance before the recorded roster membership began', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['starts_at' => '2026-12-08 01:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('credits a departed player only for games within the closed membership', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['ends_at' => '2026-12-08 01:00:00']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('does not credit a game at the exclusive membership end timestamp', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['ends_at' => '2026-12-08 00:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players');
});
it('deduplicates overlapping recorded memberships for a players game', function (): void {
    localMatchupFixture($this); ($this->membership)($this->skater, $this->mine, ['starts_at' => '2026-12-02 00:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(1, 'teams.away.groups.0.players')->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7);
});
it('credits games to the correct team when a player changes fantasy teams mid period', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['ends_at' => '2026-12-09 00:00:00']);
    ($this->membership)($this->skater, $this->opponent, ['starts_at' => '2026-12-09 00:00:00']);
    ($this->game)(2026020402, '2026-12-09', '2026-12-10 00:00:00');
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020402, 'nhl_player_id' => $this->skater->nhl_id, 'nhl_team_id' => 6, 'g' => 2]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7)
        ->assertJsonPath('teams.home.groups.0.players.0.fantasy_points', 6);
});
it('applies defense specific weights before the default league weight', function (): void {
    localMatchupFixture($this); $this->skater->update(['position' => 'D', 'pos_type' => 'D']);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['position_values' => ['D' => 5]]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 9);
});
it('evaluates stored arithmetic scoring formulas', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['stat_key' => null, 'formula' => 'g + a']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 13);
});
it('keeps unsupported scoring inputs and totals unavailable', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['stat_key' => 'not_stored']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', null)
        ->assertJsonPath('teams.away.groups.0.players.0.stats.category_0.value', null);
});
it('does not invent a scoring weight when none is stored', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['value' => null]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', null);
});
it('keeps invalid formula arithmetic unavailable instead of assigning zero', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['stat_key' => null, 'formula' => 'g / 0']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', null);
});
it('does not sum goalie percentage fields across games', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'sv')->update(['stat_key' => 'sv_pct', 'value' => 10]);
    ($this->game)(2026020402, '2026-12-09', '2026-12-10 00:00:00');
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020402, 'nhl_player_id' => $this->goalie->nhl_id,
        'nhl_team_id' => 10, 'sv' => 5, 'sa' => 10, 'ga' => 5, 'toi' => 1200]);
    ($this->read)()->assertOk()->assertJsonPath('teams.home.groups.1.players.0.fantasy_points', 8.108);
});
it('shows category league performance without manufacturing fantasy points', function (): void {
    localMatchupFixture($this); $this->info['scoringSystem']['type'] = 'HEAD_TO_HEAD_ROTI_SINGLE_WIN';
    ($this->read)()->assertOk()->assertJsonPath('points_based', false)->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', null);
});
it('keeps local calculation read only with no sync jobs or browser operations', function (): void {
    localMatchupFixture($this); $before = $this->league->fresh()->getAttributes();
    ($this->read)()->assertOk(); expect($this->league->fresh()->getAttributes())->toBe($before);
    Bus::assertNothingDispatched(); Process::assertNothingRan();
});
it('reports missing recorded rosters instead of assuming current team ownership', function (): void {
    localMatchupFixture($this); \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->delete();
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonPath('message', 'Roster history is not available for this scoring period.');
});

it('keeps a missing goalies roster history explicit rather than showing an empty team', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('platform_team_id', $this->opponent->id)->delete();
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});
it('does not expose local rows to an unassigned connected viewer', function (): void {
    localMatchupFixture($this); $other = User::factory()->create();
    IntegrationSecret::create(['user_id' => $other->id, 'provider' => 'fantrax', 'secret' => 'other', 'status' => 'connected']);
    $this->actingAs($other)->getJson($this->url.'?'.http_build_query($this->params))->assertNotFound();
    Http::assertNothingSent();
});
it('does not borrow roster memberships from another league with the same provider team ID', function (): void {
    localMatchupFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->delete();
    $foreign = PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'foreign', 'sport' => 'hockey']);
    $team = PlatformTeam::create(['platform_league_id' => $foreign->id, 'platform_team_id' => 'mine', 'name' => 'Foreign']);
    ($this->membership)($this->skater, $team);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('teams');
});
it('sorts local player contributions by descending fantasy points', function (): void {
    localMatchupFixture($this);
    $player = \App\Models\Player::create(['nhl_id' => 990003, 'first_name' => 'Top', 'last_name' => 'Scorer',
        'full_name' => 'Top Scorer', 'position' => 'C', 'pos_type' => 'F']);
    ($this->membership)($player, $this->mine);
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020401, 'nhl_player_id' => $player->nhl_id, 'nhl_team_id' => 6, 'g' => 3]);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.name', 'Top Scorer')
        ->assertJsonPath('teams.away.groups.0.players.1.name', 'Local Scorer');
});

it('uses an updated scoring alignment in the next matchup read', function (): void {
    localMatchupFixture($this);
    $category = \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->firstOrFail();
    $this->actingAs($this->user)->putJson('/leagues/'.$this->league->id.'/scoring-settings', [
        'mappings' => [$category->provider_identity_key => 'stat:a'],
    ])->assertOk();
    $this->assertDatabaseHas('platform_league_scoring_categories', ['id' => $category->id, 'stat_key' => 'a', 'manual_mapping_key' => 'stat:a']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 10);
});
it('leaves percentage scoring unavailable when its period denominator is zero', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'sv')->update(['stat_key' => 'sv_pct']);
    \App\Models\NhlGameSummary::where('nhl_player_id', $this->goalie->nhl_id)->update(['sa' => 0, 'sv' => 0]);
    ($this->read)()->assertOk()->assertJsonPath('teams.home.groups.1.players.0.fantasy_points', null);
});
it('does not treat a partially missing formula input as zero', function (): void {
    localMatchupFixture($this); $this->summary->update(['toi' => null]);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'g')->update(['stat_key' => null, 'formula' => 'g + toi']);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', null);
});

it('does not include a backup goalie who recorded no appearance', function (): void {
    localMatchupFixture($this);
    \App\Models\NhlGameSummary::where('nhl_player_id', $this->goalie->nhl_id)->update(['toi' => 0, 'sa' => 0, 'sv' => 0, 'ga' => 0]);
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.home.groups.1.players');
});
it('preserves three decimal places when displaying a locally calculated save percentage', function (): void {
    localMatchupFixture($this);
    \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->league->id)->where('stat_key', 'sv')->update(['stat_key' => 'sv_pct']);
    ($this->read)()->assertOk()->assertJsonPath('teams.home.groups.1.players.0.stats.category_2.display', '0.926');
});


/** Add stored season projections and two unstarted games to the existing authorized period fixture. */
function periodProjectionFixture(object $test): void
{
    localMatchupFixture($test); $test->summary->update(['sog' => 5]);
    $test->projection = \App\Models\NhlPlayerSeasonProjection::create(['projection_version' => 'fixture-v1',
        'source_season_id' => '20252026', 'target_season_id' => '20262027', 'player_id' => $test->skater->nhl_id,
        'projected_games' => 80, 'projected_goals' => 32, 'projected_xsog' => 240,
        'projected_at' => '2026-12-01 12:00:00', 'status' => 'published']);
    foreach ([2026020402 => ['2026-12-09', '2026-12-10 00:00:00'], 2026020403 => ['2026-12-11', '2026-12-12 00:00:00']] as $id => [$date, $time]) {
        ($test->game)($id, $date, $time);
        \App\Models\NhlGame::whereKey($id)->update(['away_team_abbrev' => 'BOS', 'home_team_abbrev' => 'TOR', 'game_state' => 'FUT']);
    }
}

it('adds actual production to lightweight remaining game goals and shots', function (): void {
    periodProjectionFixture($this);
    ($this->read)()->assertOk()->assertJsonPath('projection.status', 'available')
        ->assertJsonPath('projection.teams.away.players.0.actual_g', 1)->assertJsonPath('projection.teams.away.players.0.actual_sog', 5)
        ->assertJsonPath('projection.teams.away.players.0.remaining_games', 2)
        ->assertJsonPath('projection.teams.away.players.0.projected_g', 1.8)->assertJsonPath('projection.teams.away.players.0.projected_sog', 11);
});
it('keeps production totals unchanged when adding period projections', function (): void {
    periodProjectionFixture($this);
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 7)
        ->assertJsonPath('projection.method', 'stored_rates_remaining_schedule');
});
it('includes rostered players with no production yet in the projection', function (): void {
    periodProjectionFixture($this); $this->summary->delete();
    ($this->read)()->assertOk()->assertJsonCount(0, 'teams.away.groups.0.players')
        ->assertJsonPath('projection.teams.away.players.0.actual_g', 0)->assertJsonPath('projection.teams.away.players.0.projected_g', .8);
});
it('identifies stored projection players by NHL ID rather than local player ID', function (): void {
    periodProjectionFixture($this);
    expect($this->skater->id)->not->toBe($this->skater->nhl_id);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.nhl_player_id', $this->skater->nhl_id)
        ->assertJsonPath('projection.teams.away.players.0.projected_sog', 11);
});
it('preserves missing projection rates as unavailable instead of zero', function (): void {
    periodProjectionFixture($this); $this->projection->delete();
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_g', null)
        ->assertJsonPath('projection.teams.away.players.0.actual_g', 1);
});
it('does not divide a season projection by zero projected games', function (): void {
    periodProjectionFixture($this); $this->projection->update(['projected_games' => 0]);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_sog', null);
});
it('keeps missing goals independent from an available shots rate', function (): void {
    periodProjectionFixture($this); $this->projection->update(['projected_goals' => null]);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_g', null)
        ->assertJsonPath('projection.teams.away.players.0.projected_sog', 11);
});
it('returns actual production when no scheduled games remain without requiring a rate', function (): void {
    periodProjectionFixture($this); $this->projection->delete();
    \App\Models\NhlGame::whereIn('nhl_game_id', [2026020402, 2026020403])->update(['game_state' => 'OFF']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 0)
        ->assertJsonPath('projection.teams.away.players.0.projected_g', 1)->assertJsonPath('projection.teams.away.players.0.projected_sog', 5);
});
it('does not count live games as full future appearances', function (): void {
    periodProjectionFixture($this); \App\Models\NhlGame::whereKey(2026020402)->update(['game_state' => 'LIVE']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 1);
});
it('does not count an already started game with a stale upcoming status as future', function (): void {
    periodProjectionFixture($this); \App\Models\NhlGame::whereKey(2026020402)->update(['game_date' => '2026-12-08', 'start_time_utc' => '2026-12-08 15:00:00']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 1);
});
it('does not count future games beyond a split scoring period', function (): void {
    periodProjectionFixture($this); $this->info['scoringPeriods'][0]['endDate'] = '2026-12-10T23:59:59-0500';
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 1)
        ->assertJsonPath('projection.teams.away.players.0.projected_sog', 8);
});
it('does not reuse projections from a different target season', function (): void {
    periodProjectionFixture($this); $this->projection->update(['target_season_id' => '20252026']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_g', null);
});
it('uses one newest stored projection version for the target season', function (): void {
    periodProjectionFixture($this); $new = $this->projection->replicate();
    $new->fill(['projection_version' => 'fixture-v2', 'projected_goals' => 40, 'projected_at' => '2026-12-02 12:00:00'])->save();
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projection_version', 'fixture-v2')
        ->assertJsonPath('projection.teams.away.players.0.projected_g', 2);
});
it('does not count scheduled games for the stale team stored on a player projection', function (): void {
    periodProjectionFixture($this); $this->projection->update(['team_abbrev' => 'NYR']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 2);
});
it('uses the canonical players current NHL team for the remaining schedule', function (): void {
    periodProjectionFixture($this); $this->skater->update(['team_abbrev' => 'NYR']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 0)
        ->assertJsonPath('projection.teams.away.players.0.projected_g', 1);
});
it('does not promise a future total when the players NHL team is unknown', function (): void {
    periodProjectionFixture($this); $this->skater->update(['team_abbrev' => null]);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', null)
        ->assertJsonPath('projection.teams.away.players.0.projected_g', null);
});
it('excludes future contributions after a fantasy membership ends', function (): void {
    periodProjectionFixture($this);
    \Illuminate\Support\Facades\DB::table('platform_roster_memberships')->where('id', $this->skaterMembership)->update(['ends_at' => '2026-12-11 00:00:00']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.remaining_games', 1);
});
it('deduplicates scheduled games across overlapping roster intervals', function (): void {
    periodProjectionFixture($this); ($this->membership)($this->skater, $this->mine, ['starts_at' => '2026-12-02 00:00:00']);
    ($this->read)()->assertOk()->assertJsonCount(1, 'projection.teams.away.players')
        ->assertJsonPath('projection.teams.away.players.0.remaining_games', 2);
});
it('does not double count a recorded production game with a stale future status', function (): void {
    periodProjectionFixture($this);
    \App\Models\NhlGameSummary::create(['nhl_game_id' => 2026020402, 'nhl_player_id' => $this->skater->nhl_id, 'nhl_team_id' => 6, 'g' => 1, 'sog' => 2]);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.actual_g', 2)
        ->assertJsonPath('projection.teams.away.players.0.remaining_games', 1)->assertJsonPath('projection.teams.away.players.0.projected_g', 2.4);
});
it('does not run the prediction engine or queue work when reading period projections', function (): void {
    periodProjectionFixture($this);
    $engine = $this->mock(\App\Services\NhlCustomGameForecast::class); $engine->shouldNotReceive('predict');
    ($this->read)()->assertOk()->assertJsonPath('projection.status', 'available'); Bus::assertNothingDispatched(); Process::assertNothingRan();
});
it('does not expose goalies as skater goal and shot projections', function (): void {
    periodProjectionFixture($this);
    ($this->read)()->assertOk()->assertJsonCount(0, 'projection.teams.home.players');
});

it('does not publish draft season projections through the matchup tab', function (): void {
    periodProjectionFixture($this); $this->projection->update(['status' => 'draft']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_g', null);
});
it('does not use archived season projections as current estimates', function (): void {
    periodProjectionFixture($this); $this->projection->update(['status' => 'archived']);
    ($this->read)()->assertOk()->assertJsonPath('projection.teams.away.players.0.projected_g', null);
});
