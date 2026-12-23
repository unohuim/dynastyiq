<?php

declare(strict_types=1);

use App\Models\PlatformLeague;
use App\Models\Player;
use App\Models\PlayerExternalIdentity;
use App\Services\SyncFantraxLeague;
use App\Support\FantasyProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    \Illuminate\Support\Carbon::setTestNow('2026-12-23 12:00:00 UTC');
    $this->withoutVite();
    config(['apiurls.fantrax.base' => 'https://fantrax.test/fxea',
        'apiurls.fantrax.key' => 'fixture-api-key']);
    Http::preventStrayRequests();
    Http::fake(['*getDraftResults*' => Http::response([]), '*getDraftPicks*' => Http::response([])]);
    \Illuminate\Support\Facades\Bus::fake();
    \Illuminate\Support\Facades\Event::fake([
        \App\Events\FantraxUserConnected::class,
        \App\Events\FantraxLeagueCreated::class,
        \App\Events\LeagueSyncStatusUpdated::class,
    ]);
    $this->api = new class
    {
        use \App\Traits\HasAPITrait;
    };
    $this->makeLeague = fn () => PlatformLeague::create([
        'platform' => 'fantrax', 'platform_league_id' => 'api-league',
        'name' => 'API League', 'sport' => 'hockey', 'settings' => ['preserved' => true],
    ]);
});

afterEach(function (): void {
    \Illuminate\Support\Carbon::setTestNow();
});

it('fantrax league sync resolves roster memberships from matched fantrax identities when mirror row is stale', function (): void {
    config()->set('apiurls.fantrax.base', 'https://fantrax.test/fxea');

    $player = Player::create([
        'first_name' => 'Carter',
        'last_name' => 'Bear',
        'full_name' => 'Carter Bear',
        'position' => 'LW',
        'pos_type' => 'F',
        'status' => 'active',
    ]);

    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'league-1',
        'name' => 'League One',
        'sport' => 'hockey',
    ]);

    PlayerExternalIdentity::create([
        'player_id' => $player->id,
        'provider' => PlayerExternalIdentity::PROVIDER_FANTRAX,
        'provider_player_id' => '06rqm',
        'provider_slug' => '06rqm',
        'display_name' => 'Carter Bear',
        'normalized_name' => 'carter bear',
        'first_name' => 'Carter',
        'last_name' => 'Bear',
        'position' => 'C',
        'team' => 'DET',
        'raw_payload' => [
            'name' => 'Bear, Carter',
            'fantraxId' => '06rqm',
            'team' => 'DET',
            'position' => 'C',
        ],
        'match_status' => PlayerExternalIdentity::STATUS_MATCHED,
        'match_confidence' => 100,
        'first_seen_at' => now(),
        'last_seen_at' => now(),
    ]);

    DB::table('fantrax_players')->insert([
        'fantrax_id' => '06rqm',
        'player_id' => null,
        'name' => 'Bear, Carter',
        'position' => 'C',
        'team' => 'DET',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Http::fake([
        'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=league-1&apiKey=fixture-api-key' => Http::response([], 200),
        'https://fantrax.test/fxea/general/getTeamRosters?leagueId=league-1&apiKey=fixture-api-key' => Http::response([
            'rosters' => [
                'team-1' => [
                    'teamName' => 'Okanagan Ogopogo',
                    'rosterItems' => [
                        [
                            'id' => '06rqm',
                            'name' => 'P3',
                            'position' => 'F',
                            'status' => 'MINORS',
                            'salary' => 1200,
                        ],
                    ],
                ],
            ],
        ], 200),
    ]);

    app(SyncFantraxLeague::class)->sync($league->id);

    $teamId = DB::table('platform_teams')
        ->where('platform_league_id', $league->id)
        ->where('platform_team_id', 'team-1')
        ->value('id');

    expect($teamId)->not->toBeNull();

    $this->assertDatabaseHas('fantrax_players', [
        'fantrax_id' => '06rqm',
        'player_id' => $player->id,
    ]);

    $this->assertDatabaseHas('platform_roster_memberships', [
        'platform_team_id' => $teamId,
        'player_id' => $player->id,
        'platform' => FantasyProvider::FANTRAX,
        'platform_player_id' => '06rqm',
        'slot' => 'MIN',
        'status' => 'na',
        'ends_at' => null,
    ]);
});


it('configures the Fantrax key as a query credential for all configured official endpoints', function (): void {
    expect(config('apiurls.fantrax.auth'))->toBe(['in' => 'query', 'name' => 'apiKey']);
    Http::fake(['https://fantrax.test/*' => Http::response(['ok' => true])]);
    foreach (array_keys(config('apiurls.fantrax.endpoints')) as $endpoint) {
        $this->api->getAPIData('fantrax', $endpoint, ['leagueId' => 'api-league',
            'playerId' => 'api-player', 'userSecretId' => 'fixture-secret']);
    }
    Http::assertSentCount(count(config('apiurls.fantrax.endpoints')));
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key'
        && $request->hasHeader('User-Agent', 'DynastyIQ/1.0'));
    foreach (Http::recorded() as [$request]) {
        expect($request['apiKey'])->toBe('fixture-api-key');
        expect($request->hasHeader('User-Agent', 'DynastyIQ/1.0'))->toBeTrue();
    }
});

it('fails before requesting Fantrax when the configured API key is missing', function (): void {
    config()->set('apiurls.fantrax.key', null);
    expect(fn () => $this->api->getAPIData('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax API key is not configured.');
    Http::assertNothingSent();
});

it('rejects a whitespace-only API key before building a Fantrax request', function (): void {
    config()->set('apiurls.fantrax.key', '   ');
    expect(fn () => $this->api->getApiUrl('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax API key is not configured.');
    Http::assertNothingSent();
});

it('uses the configured application key instead of caller-supplied query credentials', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response([])]);
    $this->api->getAPIData('fantrax', 'players', [], ['apiKey' => 'caller-key', 'limit' => 5]);
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key' && (int) $request['limit'] === 5);
});

it('preserves the user secret and explicit roster period alongside the developer key', function (): void {
    $url = $this->api->getApiUrl('fantrax', 'user_leagues', ['userSecretId' => 'fixture-secret']);
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query)->toBe(['userSecretId' => 'fixture-secret', 'apiKey' => 'fixture-api-key']);
    $url = $this->api->getApiUrl('fantrax', 'team_rosters', ['leagueId' => 'api-league'], ['period' => 4]);
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect($query)->toBe(['leagueId' => 'api-league', 'period' => '4', 'apiKey' => 'fixture-api-key']);
});

it('retains validated raw-response reads without bypassing authentication', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response('{"rosters":{}}', 200)]);
    expect($this->api->getAPIData('fantrax', 'team_rosters', ['leagueId' => 'api-league'], [], false))
        ->toBe('{"rosters":{}}');
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key');
});

it('rejects HTTP 200 provider errors instead of interpreting them as empty rosters', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response(['error' => ['code' => 'WARNING',
        'message' => 'API requires a key: fixture-api-key']], 200)]);
    try {
        $this->api->getAPIData('fantrax', 'team_rosters', ['leagueId' => 'api-league']);
        $this->fail('The provider error must fail the request.');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Fantrax rejected the API request. Check API access and request parameters.');
        expect($error->getMessage())->not->toContain('fixture-api-key');
        expect($error->getPrevious())->toBeNull();
    }
});

it('rejects provider error envelopes even when a caller requests the raw body', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response(['error' => 'unavailable'])]);
    expect(fn () => $this->api->getAPIData('fantrax', 'players', [], [], false))
        ->toThrow(RuntimeException::class, 'Fantrax rejected the API request.');
});

it('rejects malformed JSON instead of returning an empty player import', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response('<html>Unavailable</html>', 200)]);
    expect(fn () => app(\App\Services\ImportFantraxPlayers::class)->fetchEntries())
        ->toThrow(RuntimeException::class, 'Fantrax returned an invalid API response.');
});

it('reports denied API or server-IP access without exposing the provider body', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response('fixture-api-key rejected', 403)]);
    expect(fn () => $this->api->getAPIData('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax API access was denied. Check the API key and approved server IP addresses.');
});

it('reports the provider request limit explicitly', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response([], 429)]);
    expect(fn () => $this->api->getAPIData('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax API request limit reached. Try again later.');
});

it('sanitizes transport failures so credentialed URLs do not reach error messages', function (): void {
    Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('https://fantrax.test/?apiKey=fixture-api-key&userSecretId=fixture-secret'));
    try {
        $this->api->getAPIData('fantrax', 'players');
        $this->fail('The failed connection must fail the request.');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Unable to reach Fantrax. Try again.');
        expect($error->getPrevious())->toBeNull();
    }
});

it('reports unsuccessful HTTP responses without exposing their credential-bearing content', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response('fixture-secret fixture-api-key', 500)]);
    expect(fn () => $this->api->getAPIData('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax API request failed. Try again.');
});

it('does not add Fantrax authentication or envelope rules to other API providers', function (): void {
    config(['apiurls.fixture' => ['base' => 'https://other.test', 'auth' => ['in' => 'none'],
        'endpoints' => ['sample' => '/sample']]]);
    Http::fake(['https://other.test/sample' => Http::response(['error' => 'provider-owned-value'])]);
    expect($this->api->getAPIData('fixture', 'sample'))->toBe(['error' => 'provider-owned-value']);
    Http::assertSent(fn ($request) => $request->url() === 'https://other.test/sample');
});

it('connects through the manual HTTP pathway then reads persisted leagues with the same user scope', function (): void {
    $user = \App\Models\User::factory()->create();
    Http::fake(['*getLeagues*' => Http::response(['leagues' => [[
        'leagueId' => 'api-league', 'leagueName' => 'API League',
        'teamId' => 'api-team', 'teamName' => 'API Team',
    ]]])]);
    $this->actingAs($user)->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'fixture-secret'])
        ->assertOk()->assertJsonPath('integration.connected', true);
    $this->assertDatabaseHas('integration_secrets', ['user_id' => $user->id, 'provider' => 'fantrax']);
    $this->assertDatabaseHas('platform_leagues', ['platform_league_id' => 'api-league', 'name' => 'API League']);
    $this->get(route('leagues.index'))->assertOk()->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) =>
        $page->component('Leagues/Index')->where('activeLeague.name', 'API League'));
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key' && $request['userSecretId'] === 'fixture-secret');
    \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SyncFantraxLeagueJob::class);
});

it('blocks an unauthenticated connection before contacting Fantrax', function (): void {
    $this->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'fixture-secret'])->assertUnauthorized();
    Http::assertNothingSent();
});

it('does not overwrite another users saved secret when connecting an account', function (): void {
    $owner = \App\Models\User::factory()->create();
    $other = \App\Models\User::factory()->create();
    \App\Models\IntegrationSecret::create(['user_id' => $owner->id, 'provider' => 'fantrax',
        'secret' => 'owner-secret', 'status' => 'connected']);
    Http::fake(['*getLeagues*' => Http::response(['leagues' => [['leagueId' => 'api-league',
        'leagueName' => 'API League', 'teamId' => 'api-team', 'teamName' => 'API Team']]])]);
    $this->actingAs($other)->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'other-secret'])->assertOk();
    expect(\App\Models\IntegrationSecret::where('user_id', $owner->id)->first()->secret)->toBe('owner-secret');
    expect(\App\Models\IntegrationSecret::where('user_id', $other->id)->first()->secret)->toBe('other-secret');
});

it('reports a missing application key without claiming the submitted user secret is invalid', function (): void {
    config()->set('apiurls.fantrax.key', null);
    $user = \App\Models\User::factory()->create();
    $this->actingAs($user)->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'fixture-secret'])
        ->assertUnprocessable()->assertJsonPath('error', 'Fantrax API key is not configured.');
    $this->assertDatabaseCount('integration_secrets', 0);
    Http::assertNothingSent();
});

it('preserves the saved connection when Fantrax rejects a refresh with HTTP 200', function (): void {
    $user = \App\Models\User::factory()->create();
    $secret = \App\Models\IntegrationSecret::create(['user_id' => $user->id, 'provider' => 'fantrax',
        'secret' => 'saved-secret', 'status' => 'connected']);
    Http::fake(['*getLeagues*' => Http::response(['error' => ['code' => 'WARNING', 'message' => 'Access denied']])]);
    $this->actingAs($user)->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'replacement-secret'])
        ->assertUnprocessable()->assertJsonPath('error', 'Fantrax rejected the API request. Check API access and request parameters.');
    expect($secret->fresh()->secret)->toBe('saved-secret');
    $this->assertDatabaseCount('platform_leagues', 0);
});

it('sends configured credentials from a queued league refresh', function (): void {
    $league = ($this->makeLeague)();
    Http::fake(['*getLeagueInfo*' => Http::response([]), '*getTeamRosters*' => Http::response(['rosters' => []])]);
    (new \App\Jobs\SyncFantraxLeagueJob($league->id))->handle(app(SyncFantraxLeague::class));
    foreach (Http::recorded() as [$request]) {
        expect($request['apiKey'])->toBe('fixture-api-key');
        expect($request->hasHeader('User-Agent', 'DynastyIQ/1.0'))->toBeTrue();
    }
    Http::assertSentCount(4);
});

it('preserves existing league settings and roster memberships when the roster request is rejected', function (): void {
    $league = ($this->makeLeague)();
    $team = \App\Models\PlatformTeam::create(['platform_league_id' => $league->id,
        'platform_team_id' => 'saved-team', 'name' => 'Saved Team']);
    $player = Player::create(['first_name' => 'Saved', 'last_name' => 'Player', 'full_name' => 'Saved Player',
        'position' => 'C', 'pos_type' => 'F', 'status' => 'active']);
    $team->roster()->attach($player->id, ['platform' => 'fantrax', 'platform_player_id' => 'saved-player',
        'starts_at' => now(), 'slot' => 'C', 'status' => 'active']);
    $before = $league->fresh()->getAttributes();
    Http::fake(['*getLeagueInfo*' => Http::response(['leagueName' => 'Changed', 'scoringSystem' => ['type' => 'POINTS_BASED']]),
        '*getTeamRosters*' => Http::response(['error' => ['code' => 'WARNING']])]);
    expect(fn () => app(SyncFantraxLeague::class)->sync($league->id))->toThrow(RuntimeException::class);
    expect($league->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseHas('platform_roster_memberships', ['platform_team_id' => $team->id,
        'player_id' => $player->id, 'ends_at' => null]);
});

it('reports failed rather than completed status for a rejected queued league sync', function (): void {
    $league = ($this->makeLeague)();
    $user = \App\Models\User::factory()->create();
    Http::fake(['*getLeagueInfo*' => Http::response(['error' => 'Denied'])]);
    expect(fn () => (new \App\Jobs\SyncFantraxLeagueJob($league->id, $user->id))->handle(app(SyncFantraxLeague::class)))
        ->toThrow(RuntimeException::class);
    \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LeagueSyncStatusUpdated::class,
        fn ($event) => $event->status === 'failed');
    \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Events\LeagueSyncStatusUpdated::class,
        fn ($event) => $event->status === 'completed');
});

it('authenticates both draft endpoints in the automatic draft polling pathway', function (): void {
    $league = ($this->makeLeague)();
    (new \App\Jobs\SyncFantraxDraftStateJob($league->id))->handle(app(\App\Services\SyncFantraxDraftState::class));
    Http::assertSentCount(2);
    foreach (Http::recorded() as [$request]) {
        expect($request['apiKey'])->toBe('fixture-api-key');
    }
});

it('rejects error envelopes supplied to payload-backed draft jobs before persistence', function (): void {
    $league = ($this->makeLeague)();
    expect(fn () => (new \App\Jobs\SyncFantraxDraftStateJob($league->id, ['error' => 'Denied']))
        ->handle(app(\App\Services\SyncFantraxDraftState::class)))->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('drafts', 0);
    Http::assertNothingSent();
});

it('preserves saved future picks when authenticated draft refresh is denied', function (): void {
    $league = ($this->makeLeague)();
    $league->update(['settings' => ['future_draft_assets' => ['rows' => [['year' => 2027, 'round' => 1]]]]]);
    $before = $league->fresh()->settings;
    Http::fake(['*getDraftResults*' => Http::response(['error' => 'Denied'])]);
    expect(fn () => app(\App\Services\SyncFantraxDraftState::class)->syncIfAvailable($league->id))
        ->toThrow(RuntimeException::class);
    expect($league->fresh()->settings)->toBe($before);
    $this->assertDatabaseCount('drafts', 0);
});

it('uses the key for current player imports without storing the developer credential in player rows', function (): void {
    Http::fake(['*getPlayerIds*' => Http::response([])]);
    expect(app(\App\Services\ImportFantraxPlayers::class)->fetchEntries())->toBe([]);
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key');
    $this->assertDatabaseCount('fantrax_players', 0);
});


it('rejects a top-level page error before returning provider data', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response(['pageError' => ['code' => 'WARNING']])]);
    expect(fn () => $this->api->getAPIData('fantrax', 'players'))
        ->toThrow(RuntimeException::class, 'Fantrax rejected the API request.');
});

it('does not mistake null provider error fields or measured zeros for a failed request', function (): void {
    Http::fake(['https://fantrax.test/*' => Http::response(['error' => null, 'score' => 0])]);
    expect($this->api->getAPIData('fantrax', 'matchup_scores', ['leagueId' => 'api-league']))
        ->toBe(['error' => null, 'score' => 0]);
});

it('distinguishes malformed league discovery from a valid empty league list', function (): void {
    $user = \App\Models\User::factory()->create();
    Http::fake(['*getLeagues*' => Http::response(['unexpected' => []])]);
    $this->actingAs($user)->postJson(route('integrations.fantrax.save'), ['fantrax_secret_key' => 'fixture-secret'])
        ->assertUnprocessable()->assertJsonPath('error', 'Fantrax did not return a valid league list.');
    $this->assertDatabaseCount('integration_secrets', 0);
});


it('uses authenticated discovery and queues league work from the scheduled refresh command', function (): void {
    $user = \App\Models\User::factory()->create();
    \App\Models\IntegrationSecret::create(['user_id' => $user->id, 'provider' => 'fantrax',
        'secret' => 'scheduled-secret', 'status' => 'connected']);
    Http::fake(['*getLeagues*' => Http::response(['leagues' => [['leagueId' => 'api-league',
        'leagueName' => 'API League', 'teamId' => 'api-team', 'teamName' => 'API Team']]])]);
    $this->artisan('leagues:refresh-connected')->assertExitCode(0);
    Http::assertSent(fn ($request) => $request['apiKey'] === 'fixture-api-key'
        && $request['userSecretId'] === 'scheduled-secret');
    $this->assertDatabaseHas('platform_leagues', ['platform_league_id' => 'api-league']);
    \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\SyncFantraxLeagueJob::class);
});
