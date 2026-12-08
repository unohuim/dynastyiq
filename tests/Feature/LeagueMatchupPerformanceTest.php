<?php

declare(strict_types=1);

use App\Models\IntegrationSecret;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\User;
use App\Services\FantraxTransactionHistoryBrowserRpc;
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
    $this->rpcUrl = 'https://www.fantrax.com/fxpa/req?leagueId=fixture';
    Http::fake(['https://fantrax.test/fxea/general/getLeagueInfo*' => fn () => Http::response($this->info),
        $this->rpcUrl => fn () => Http::response($this->rpc)]);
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
it('keeps a numeric zero distinct from missing player statistics', function (): void {
    $this->rpc['responses'][0]['data']['statsPerTeam']['allTeamsStats']['mine']['ACTIVE']['statsMap']['mineskater'] =
        ['object1' => 0, 'object2' => [['scipId' => '2010#G', 'sv' => '0', 'av' => 0, 'fpts' => 0]]];
    ($this->read)()->assertOk()->assertJsonPath('teams.away.groups.0.players.0.fantasy_points', 0)
        ->assertJsonPath('teams.away.groups.0.players.0.stats.2010#G.value', 0);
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
it('shows sign in required without an available private profile', function (): void {
    $this->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    ($this->read)()->assertOk()->assertJsonPath('status', 'sign_in_required')->assertJsonMissingPath('teams');
    Process::assertNothingRan();
});
it('reuses the configured browser profile for the same authorized period', function (): void {
    $data = $this->rpc;
    $this->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    config(['apiurls.fantrax.browser_profile_path' => base_path('tests')]);
    Process::fake(['*' => Process::result(output: json_encode($data))]);
    ($this->read)()->assertOk()->assertJsonPath('status', 'available');
    Process::assertRan(fn ($process) => is_array($process->command)
        && in_array(base_path('scripts/fetch-fantrax-matchup-rpc.mjs'), $process->command, true)
        && in_array('mine_opponent', $process->command, true) && in_array('11', $process->command, true));
});
it('does not expose browser errors or profile paths to the viewer', function (): void {
    $this->rpc = ['pageError' => ['code' => 'WARNING_NOT_LOGGED_IN']];
    config(['apiurls.fantrax.browser_profile_path' => base_path('tests')]);
    Process::fake(['*' => Process::result(output: 'private browser path: secret', exitCode: 1)]);
    ($this->read)()->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissing(['message' => 'private browser path: secret']);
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
it('does not let browser support execute an arbitrary RPC method', function (): void {
    expect(fn () => app(FantraxTransactionHistoryBrowserRpc::class)->fetchMatchup($this->league,
        ['msgs' => [['method' => 'setTeamRoster', 'data' => []]]]))->toThrow(RuntimeException::class);
    Process::assertNothingRan();
});
it('does not let browser support use another league identity', function (): void {
    expect(fn () => app(FantraxTransactionHistoryBrowserRpc::class)->fetchMatchup($this->league,
        ['msgs' => [['method' => 'getLiveScoringStats', 'data' => ['leagueId' => 'other']]]]))->toThrow(RuntimeException::class);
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
