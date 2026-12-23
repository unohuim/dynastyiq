<?php

declare(strict_types=1);

use App\Models\IntegrationSecret;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config()->set('apiurls.fantrax.key', 'fixture-api-key');
    CarbonImmutable::setTestNow('2026-12-08T16:00:00Z');
    Bus::fake();
    Http::preventStrayRequests();
    config(['apiurls.fantrax.base' => 'https://fantrax.test/fxea']);
    $this->user = User::factory()->create();
    IntegrationSecret::create(['user_id' => $this->user->id, 'provider' => 'fantrax',
        'secret' => 'fixture-secret', 'status' => 'connected']);
    $this->league = PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'fixture-league',
        'name' => 'Fixture League', 'sport' => 'hockey']);
    $this->mine = PlatformTeam::create(['platform_league_id' => $this->league->id,
        'platform_team_id' => 'mine', 'name' => 'My Team']);
    $this->opponent = PlatformTeam::create(['platform_league_id' => $this->league->id,
        'platform_team_id' => 'opponent', 'name' => 'Opponent']);
    $this->user->platformLeagues()->attach($this->league->id, ['team_id' => $this->mine->id,
        'is_active' => true, 'is_visible' => true, 'sort_order' => 0]);
    $this->provider = [
        'scoringSystem' => ['type' => 'HEAD_TO_HEAD_POINTS_BASED'],
        'scoringPeriods' => [['number' => 10, 'startDate' => '2026-12-07T12:00:00.0-0500', 'endDate' => '2026-12-14T11:59:59.0-0500']],
        'rosterPeriods' => [['number' => 99, 'startDate' => '2026-12-08T00:00:00.0-0500', 'endDate' => '2026-12-08T23:59:59.0-0500']],
        'matchups' => [['period' => 10, 'matchupList' => [['away' => ['id' => 'mine'], 'home' => ['id' => 'opponent']]]]],
    ];
    $this->providerUrl = 'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=fixture-league&excludePlayerInfo=true&apiKey=fixture-api-key';
    $this->scoreUrl = 'https://fantrax.test/fxea/general/getMatchupScores?leagueId=fixture-league&period=10&apiKey=fixture-api-key';
    $this->scores = ['period' => 10, 'matchups' => [['away' => ['teamId' => 'mine', 'score' => 0, 'gamesPlayed' => 2],
        'home' => ['teamId' => 'opponent', 'score' => 12.5, 'gamesPlayed' => 3],
        'categories' => [['shortName' => 'G', 'name' => 'Goals', 'group' => 'Skaters',
            'away' => ['display' => '0', 'value' => 0, 'points' => 0], 'home' => ['display' => '2', 'value' => 2, 'points' => 9]]]]]];
    Http::fake([$this->providerUrl => fn () => Http::response($this->provider),
        $this->scoreUrl => fn () => Http::response($this->scores)]);
    $this->url = '/leagues/'.$this->league->id.'/matchup-payload';
    $this->read = fn () => $this->actingAs($this->user)->getJson($this->url);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('blocks guests before contacting Fantrax', function (): void {
    $this->getJson($this->url)->assertUnauthorized();
    Http::assertNothingSent();
});

it('requires a ready fantasy connection', function (): void {
    IntegrationSecret::where('user_id', $this->user->id)->delete();
    ($this->read)()->assertStatus(409);
    Http::assertNothingSent();
});

it('hides leagues not assigned to the viewer', function (): void {
    $this->user->platformLeagues()->detach($this->league->id);
    ($this->read)()->assertNotFound();
    Http::assertNothingSent();
});

it('hides inactive assignments', function (): void {
    $this->user->platformLeagues()->updateExistingPivot($this->league->id, ['is_active' => false]);
    ($this->read)()->assertNotFound();
    Http::assertNothingSent();
});

it('does not let another connected user read this league', function (): void {
    $other = User::factory()->create();
    IntegrationSecret::create(['user_id' => $other->id, 'provider' => 'fantrax', 'secret' => 'other', 'status' => 'connected']);
    $this->actingAs($other)->getJson($this->url)->assertNotFound();
    Http::assertNothingSent();
});

it('returns the assigned team matchup and scores from configured provider endpoints', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('league_id', $this->league->id)
        ->assertJsonPath('period.number', 10)->assertJsonPath('matchups.0.away.id', 'mine')
        ->assertJsonPath('matchups.0.away.owned_by_me', true)->assertJsonPath('matchups.0.home.name', 'Opponent');
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request->url() === $this->providerUrl);
});

it('uses scoring periods rather than daily roster periods', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('period.number', 10)->assertJsonCount(1, 'matchups');
});

it('honors provider timezone offsets and the inclusive start', function (): void {
    CarbonImmutable::setTestNow('2026-12-07T17:00:00Z');
    ($this->read)()->assertOk()->assertJsonPath('period.number', 10);
});

it('honors the inclusive scoring period end', function (): void {
    CarbonImmutable::setTestNow('2026-12-14T16:59:59Z');
    ($this->read)()->assertOk()->assertJsonPath('period.number', 10);
});

it('returns no current period outside the provider calendar', function (): void {
    CarbonImmutable::setTestNow('2026-12-14T17:00:00Z');
    ($this->read)()->assertOk()->assertJsonPath('period', null)->assertJsonCount(0, 'matchups');
});

it('returns only the current period pairing', function (): void {
    $this->provider['matchups'][] = ['period' => 9, 'matchupList' => [['away' => ['id' => 'opponent'], 'home' => ['id' => 'mine']]]];
    ($this->read)()->assertOk()->assertJsonCount(1, 'matchups')->assertJsonPath('matchups.0.away.id', 'mine');
});

it('supports a home team matchup', function (): void {
    $this->provider['matchups'][0]['matchupList'] = [['away' => ['id' => 'opponent'], 'home' => ['id' => 'mine']]];
    ($this->read)()->assertOk()->assertJsonPath('matchups.0.home.owned_by_me', true);
});

it('returns multiple current pairings for the owned team', function (): void {
    $this->provider['matchups'][0]['matchupList'][] = ['away' => ['id' => 'opponent'], 'home' => ['id' => 'mine']];
    ($this->read)()->assertOk()->assertJsonCount(2, 'matchups');
});

it('keeps TBD opponents explicit without inventing a team', function (): void {
    $this->provider['matchups'][0]['matchupList'][0]['home'] = ['TBD' => true];
    ($this->read)()->assertOk()->assertJsonPath('matchups.0.home.tbd', true)->assertJsonPath('matchups.0.home.id', null);
});

it('returns an empty current period without inventing a bye or score', function (): void {
    $this->provider['matchups'][0]['matchupList'] = [];
    ($this->read)()->assertOk()->assertJsonCount(0, 'matchups')->assertJsonPath('period.number', 10);
});

it('does not borrow team identities from another league', function (): void {
    $this->provider['matchups'][0]['matchupList'][0]['home'] = ['id' => 'foreign-team'];
    ($this->read)()->assertOk()->assertJsonCount(0, 'matchups');
});

it('does not expose opponents outside the viewers division', function (): void {
    $this->league->update(['settings' => ['league_shape' => ['player_pool_scope' => 'division']]]);
    $this->mine->update(['extras' => ['fantrax' => ['division' => 'A']]]);
    $this->opponent->update(['extras' => ['fantrax' => ['division' => 'B']]]);
    ($this->read)()->assertOk()->assertJsonCount(0, 'matchups')->assertJsonMissing(['name' => 'Opponent']);
});

it('does not expose provider raw payload or owner identifiers', function (): void {
    $this->provider['privateProviderField'] = 'do-not-return';
    ($this->read)()->assertOk()->assertJsonMissing(['privateProviderField' => 'do-not-return'])
        ->assertJsonMissingPath('matchups.0.away.owner_user_ids')->assertJsonMissingPath('matchups.0.away.players');
});

it('does not persist league settings schedule rows or queue a league sync', function (): void {
    $before = $this->league->fresh()->getAttributes();
    Bus::fake();
    ($this->read)()->assertOk();
    expect($this->league->fresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('platform_teams', 2);
    Bus::assertNothingDispatched();
});

it('fetches a fresh provider response on each tab request', function (): void {
    ($this->read)()->assertOk();
    $this->provider['matchups'][0]['matchupList'] = [];
    ($this->read)()->assertOk()->assertJsonCount(0, 'matchups');
    Http::assertSentCount(3);
});

it('returns a private no store response with retrieval time', function (): void {
    $response = ($this->read)()->assertOk()->assertJsonPath('fetched_at', '2026-12-08T16:00:00+00:00');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');
});

it('returns a retryable failure when Fantrax fails', function (): void {
    Http::fake([$this->providerUrl => Http::response('unavailable', 503)]);
    ($this->read)()->assertStatus(502)->assertJsonPath('message', 'Fantrax matchup data could not be loaded. Please try again.');
});

it('rejects missing scoring period dates instead of guessing from roster periods', function (): void {
    unset($this->provider['scoringPeriods']);
    ($this->read)()->assertStatus(502);
});

it('rejects overlapping current periods', function (): void {
    $this->provider['scoringPeriods'][] = [...$this->provider['scoringPeriods'][0], 'number' => 11];
    ($this->read)()->assertStatus(502);
});

it('rejects a period without a timezone offset', function (): void {
    $this->provider['scoringPeriods'][0]['startDate'] = '2026-12-07T12:00:00';
    ($this->read)()->assertStatus(502);
});

it('rejects a malformed current matchup instead of returning partial invented sides', function (): void {
    $this->provider['matchups'][0]['matchupList'][0]['home'] = null;
    ($this->read)()->assertStatus(502);
});

it('does not fetch unsupported providers', function (): void {
    $this->league->update(['platform' => 'yahoo']);
    // A ready Fantrax viewer cannot acquire another provider by changing a local league URL.
    ($this->read)()->assertNotFound();
    Http::assertNothingSent();
});


it('returns explicit unsupported status for an authorized non Fantrax league', function (): void {
    $this->league->update(['platform' => 'yahoo']);
    $access = $this->mock(\App\Services\FantasyLeagueAccess::class);
    $access->shouldReceive('canViewLeagues')->with($this->user)->andReturn(true);
    $access->shouldReceive('activeLeaguesForUser')->with($this->user)->andReturn(PlatformLeague::query());
    ($this->read)()->assertStatus(422);
    Http::assertNothingSent();
});

it('rejects reversed scoring period dates', function (): void {
    $this->provider['scoringPeriods'][0]['endDate'] = '2026-12-06T11:59:59.0-0500';
    ($this->read)()->assertStatus(502);
});

it('does not return invalid JSON as an empty matchup', function (): void {
    Http::fake([$this->providerUrl => Http::response('<html>Unavailable</html>', 200)]);
    ($this->read)()->assertStatus(502);
});

it('uses the current viewer team even when other teams have pairings', function (): void {
    $this->provider['matchups'][0]['matchupList'][] = ['away' => ['id' => 'opponent'], 'home' => ['id' => 'opponent']];
    ($this->read)()->assertOk()->assertJsonCount(1, 'matchups')->assertJsonPath('matchups.0.away.id', 'mine');
});


it('preserves live zero scores games played and scoring category totals', function (): void {
    ($this->read)()->assertOk()->assertJsonPath('matchups.0.away.score', 0)
        ->assertJsonPath('matchups.0.home.score', 12.5)->assertJsonPath('matchups.0.away.gamesPlayed', 2)
        ->assertJsonPath('matchups.0.categories.0.away.value', 0)->assertJsonPath('scores_available', true);
});

it('does not attach scores from another scoring period', function (): void {
    $this->scores['period'] = 9;
    ($this->read)()->assertOk()->assertJsonPath('scores_available', false)->assertJsonMissingPath('matchups.0.away.score');
});

it('does not attach another teams scores to a scheduled matchup', function (): void {
    $this->scores['matchups'][0]['home']['teamId'] = 'other';
    ($this->read)()->assertOk()->assertJsonMissingPath('matchups.0.away.score');
});

it('keeps the scheduled matchup when the score request fails', function (): void {
    Http::fake([$this->scoreUrl => Http::response('Unavailable', 503)]);
    ($this->read)()->assertOk()->assertJsonPath('scores_available', false)->assertJsonPath('matchups.0.away.id', 'mine');
});

it('identifies Fantrax matchup requests with the application User Agent', function (): void {
    ($this->read)()->assertOk();
    Http::assertSent(fn ($request) => $request->url() === $this->scoreUrl && $request->hasHeader('User-Agent', 'DynastyIQ/1.0'));
});

it('preserves category based matchup records without calculating a replacement score', function (): void {
    $this->provider['scoringSystem']['type'] = 'HEAD_TO_HEAD_ROTI_SINGLE_WIN';
    $this->scores['matchups'][0]['away'] += ['categoryWins' => 3.5, 'categoryLosses' => 2, 'categoryTies' => 3.5];
    ($this->read)()->assertOk()->assertJsonPath('points_based', false)->assertJsonPath('matchups.0.away.categoryWins', 3.5)
        ->assertJsonPath('matchups.0.away.score', 0);
});
