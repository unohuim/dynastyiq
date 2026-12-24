<?php

declare(strict_types=1);

use App\Models\FantasyScoringCategoryMapping;
use App\Models\IntegrationSecret;
use App\Models\League;
use App\Models\LeagueUserRole;
use App\Models\Organization;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\PlatformTeamRosterShareLink;
use App\Models\Player;
use App\Models\Role;
use App\Models\User;
use App\Models\YahooFantasyConnection;
use App\Jobs\SyncFantraxLeagueJob;
use App\Services\FantraxLeagueService;
use App\Services\SyncFantraxLeague;
use App\Support\FantasyProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config()->set('apiurls.fantrax.key', 'fixture-api-key');
    $this->withoutVite();
    $this->createConnectedUser = function (): User {
        $user = User::factory()->create();

        IntegrationSecret::create([
            'user_id' => $user->id,
            'provider' => FantasyProvider::FANTRAX,
            'secret' => 'secret-key',
            'status' => 'connected',
        ]);

        return $user;
    };

    $this->createPlatformLeagueAssignment = function (
        User $user,
        string $name,
        bool $isActive = true,
        bool $isVisible = true,
        string $provider = FantasyProvider::FANTRAX,
        int $sortOrder = 0,
        ?string $logoUrl = null,
        ?string $teamLogoUrl = null,
    ): PlatformLeague {
        $slug = str($name)->slug()->toString();
        $league = PlatformLeague::create([
            'platform' => $provider,
            'platform_league_id' => $slug,
            'name' => $name,
            'sport' => 'hockey',
            'logo_url' => $logoUrl,
        ]);
        $team = PlatformTeam::create([
            'platform_league_id' => $league->id,
            'platform_team_id' => $slug . '-team',
            'name' => $name . ' Team',
            'logo_url' => $teamLogoUrl,
        ]);

        $user->platformLeagues()->attach($league->id, [
            'team_id' => $team->id,
            'is_active' => $isActive,
            'is_visible' => $isVisible,
            'sort_order' => $sortOrder,
            'extras' => json_encode(['provider' => $provider]),
            'synced_at' => now(),
        ]);

        return $league;
    };

    $this->createRosterShareFixture = function (): array {
        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Roster Share Community',
            'short_name' => 'RSC',
            'slug' => 'roster-share-community',
            'settings' => ['commissioner_tools' => true],
        ]);
        $organization->users()->attach($user->id);

        $internalLeague = League::create([
            'name' => 'Roster Share League',
            'sport' => 'hockey',
        ]);
        $organization->leagues()->attach($internalLeague->id, [
            'linked_at' => now(),
        ]);

        $platformLeague = PlatformLeague::create([
            'platform' => FantasyProvider::FANTRAX,
            'platform_league_id' => 'roster-share-league',
            'name' => 'Roster Share League',
            'sport' => 'hockey',
        ]);
        $internalLeague->platformLeagues()->attach($platformLeague->id, [
            'linked_at' => now(),
            'status' => 'active',
        ]);

        $team = PlatformTeam::create([
            'platform_league_id' => $platformLeague->id,
            'platform_team_id' => 'team-1',
            'name' => 'Team One',
            'logo_url' => 'https://example.test/team.png',
        ]);

        LeagueUserRole::create([
            'league_id' => $internalLeague->id,
            'user_id' => $user->id,
            'role' => 'commissioner',
        ]);

        return [$user, $organization, $internalLeague, $platformLeague, $team];
    };
});

it('direct leagues access redirects when fantrax is not ready', function (): void {
    $user = User::factory()->create();
    $league = PlatformLeague::create([
        'platform' => 'fantrax',
        'platform_league_id' => 'league-1',
        'name' => 'League One',
        'sport' => 'hockey',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'team-1',
        'name' => 'Team One',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => 'fantrax']),
        'synced_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('status', 'Connect a fantasy provider to view leagues.');
});

it('leagues page renders when fantrax secret and active league assignment exist', function (): void {
    $user = User::factory()->create();
    IntegrationSecret::create([
        'user_id' => $user->id,
        'provider' => 'fantrax',
        'secret' => 'secret-key',
        'status' => 'connected',
    ]);
    $league = PlatformLeague::create([
        'platform' => 'fantrax',
        'platform_league_id' => 'league-1',
        'name' => 'League One',
        'sport' => 'hockey',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'team-1',
        'name' => 'Team One',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => 'fantrax']),
        'synced_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->where('activeLeague.name', 'League One')->where('activeLeague.platform', 'fantrax'));
});

it('leagues page renders when yahoo connection and active league assignment exist', function (): void {
    $user = User::factory()->create();
    YahooFantasyConnection::create([
        'user_id' => $user->id,
        'status' => 'connected',
        'access_token' => 'access-token',
    ]);
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::YAHOO,
        'platform_league_id' => 'yahoo-league-1',
        'name' => 'Yahoo League One',
        'sport' => 'hockey',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'yahoo-team-1',
        'name' => 'Yahoo Team One',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => FantasyProvider::YAHOO]),
        'synced_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->where('activeLeague.name', 'Yahoo League One')->where('activeLeague.platform', 'yahoo'));
});

it('top level league refresh queues fantrax leagues for super admins', function (): void {
    Queue::fake([SyncFantraxLeagueJob::class]);

    $user = User::factory()->create();
    $role = Role::create([
        'name' => 'Super Admin',
        'slug' => 'super-admin',
        'level' => 100,
        'scope' => 'global',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    IntegrationSecret::create([
        'user_id' => $user->id,
        'provider' => FantasyProvider::FANTRAX,
        'secret' => 'secret-key',
        'status' => 'connected',
    ]);
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'league-1',
        'name' => 'League One',
        'sport' => 'hockey',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'team-1',
        'name' => 'Team One',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => FantasyProvider::FANTRAX]),
        'synced_at' => now(),
    ]);

    $this->actingAs($user)
        ->postJson(route('leagues.resync'))
        ->assertOk()
        ->assertJsonPath('summary.fantrax.queued_job_count', 1)
        ->assertJsonPath('summary.fantrax.platform_league_ids.0', $league->id);

    Queue::assertPushed(
        SyncFantraxLeagueJob::class,
        fn (SyncFantraxLeagueJob $job): bool => $job->platformLeagueId === $league->id
            && $job->userId === $user->id
            && $job->queue === 'fantrax',
    );
});

it('fantrax roster display derives eligibility from platform slot usage and sorts minors by it', function (): void {
    $user = User::factory()->create();
    IntegrationSecret::create([
        'user_id' => $user->id,
        'provider' => FantasyProvider::FANTRAX,
        'secret' => 'secret-key',
        'status' => 'connected',
    ]);
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'league-1',
        'name' => 'League One',
        'sport' => 'hockey',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'team-1',
        'name' => 'Team One',
    ]);
    $otherLeague = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'league-2',
        'name' => 'League Two',
        'sport' => 'hockey',
    ]);
    $otherTeam = PlatformTeam::create([
        'platform_league_id' => $otherLeague->id,
        'platform_team_id' => 'team-2',
        'name' => 'Team Two',
    ]);
    $thirdTeam = PlatformTeam::create([
        'platform_league_id' => $otherLeague->id,
        'platform_team_id' => 'team-3',
        'name' => 'Team Three',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => FantasyProvider::FANTRAX]),
        'synced_at' => now(),
    ]);

    $byfield = Player::create([
        'first_name' => 'Quinton',
        'last_name' => 'Byfield',
        'full_name' => 'Quinton Byfield',
        'position' => 'RW',
        'pos_type' => 'F',
        'status' => 'active',
    ]);
    $fallbackDefense = Player::create([
        'first_name' => 'Minor',
        'last_name' => 'Defense',
        'full_name' => 'Minor Defense',
        'position' => 'C',
        'pos_type' => 'F',
        'status' => 'active',
    ]);

    DB::table('fantrax_players')->insert([
        [
            'player_id' => $byfield->id,
            'fantrax_id' => 'byfield',
            'name' => 'Quinton Byfield',
            'position' => 'C',
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'player_id' => $fallbackDefense->id,
            'fantrax_id' => 'fallback-defense',
            'name' => 'Minor Defense',
            'position' => 'D',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);
    DB::table('platform_roster_memberships')->insert([
        [
            'platform_team_id' => $team->id,
            'player_id' => $byfield->id,
            'platform' => FantasyProvider::FANTRAX,
            'platform_player_id' => 'byfield',
            'slot' => 'MIN',
            'status' => 'na',
            'eligibility' => json_encode(['MIN']),
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'platform_team_id' => $team->id,
            'player_id' => $fallbackDefense->id,
            'platform' => FantasyProvider::FANTRAX,
            'platform_player_id' => 'fallback-defense',
            'slot' => 'MIN',
            'status' => 'na',
            'eligibility' => json_encode(['MIN']),
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'platform_team_id' => $thirdTeam->id,
            'player_id' => $byfield->id,
            'platform' => FantasyProvider::FANTRAX,
            'platform_player_id' => 'byfield',
            'slot' => 'LW',
            'status' => 'active',
            'eligibility' => null,
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'platform_team_id' => $otherTeam->id,
            'player_id' => $byfield->id,
            'platform' => FantasyProvider::FANTRAX,
            'platform_player_id' => 'byfield',
            'slot' => 'C',
            'status' => 'active',
            'eligibility' => null,
            'starts_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    $response = $this->actingAs($user)->get(route('leagues.players.payload', $league->id));

    $response->assertOk();

    $players = collect($response->json('teams.0.players'));

    expect($players->pluck('name')->sort()->values()->all())->toBe([
        'Minor Defense',
        'Quinton Byfield',
    ]);
    expect($players->firstWhere('name', 'Quinton Byfield')['eligibility'])->toBe(['C', 'LW']);
    expect($players->firstWhere('name', 'Minor Defense')['eligibility'])->toBe(['D']);
});

it('creating a community league assigns the acting user as league commissioner', function (): void {
    $user = User::factory()->create();
    $organization = Organization::create([
        'name' => 'Commissioner Community',
        'short_name' => 'CC',
        'slug' => 'commissioner-community',
        'settings' => ['commissioner_tools' => true],
    ]);
    $organization->users()->attach($user->id);

    $this->actingAs($user)
        ->postJson(route('organizations.leagues.store', $organization), [
            'name' => 'Created League',
            'sport' => 'hockey',
        ])
        ->assertOk()
        ->assertJsonPath('league.name', 'Created League');

    $league = League::query()->where('name', 'Created League')->firstOrFail();

    expect(LeagueUserRole::query()
        ->where('league_id', $league->id)
        ->where('user_id', $user->id)
        ->where('role', 'commissioner')
        ->exists())->toBeTrue();
});

it('league settings are gated by league-scoped commissioner role', function (): void {
    $user = User::factory()->create();
    IntegrationSecret::create([
        'user_id' => $user->id,
        'provider' => FantasyProvider::FANTRAX,
        'secret' => 'secret-key',
        'status' => 'connected',
    ]);
    $organization = Organization::create([
        'name' => 'Org Commissioner Community',
        'short_name' => 'OCC',
        'slug' => 'org-commissioner-community',
        'settings' => ['commissioner_tools' => true],
    ]);
    $organization->users()->attach($user->id);
    $role = Role::create([
        'name' => 'Commissioner',
        'slug' => 'commissioner',
        'level' => 10,
        'scope' => 'organization',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => $organization->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $internalLeague = League::create([
        'name' => 'Scoped League',
        'sport' => 'hockey',
    ]);
    $organization->leagues()->attach($internalLeague->id, [
        'linked_at' => now(),
    ]);
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'scoped-league',
        'name' => 'Scoped League',
        'sport' => 'hockey',
    ]);
    $internalLeague->platformLeagues()->attach($league->id, [
        'linked_at' => now(),
        'status' => 'active',
    ]);
    $team = PlatformTeam::create([
        'platform_league_id' => $league->id,
        'platform_team_id' => 'team-1',
        'name' => 'Team One',
    ]);
    $user->platformLeagues()->attach($league->id, [
        'team_id' => $team->id,
        'is_active' => true,
        'extras' => json_encode(['provider' => FantasyProvider::FANTRAX]),
        'synced_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('leagues.show', $league->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->where('canEditLeagueSettings', true));

    LeagueUserRole::create([
        'league_id' => $internalLeague->id,
        'user_id' => $user->id,
        'role' => 'commissioner',
    ]);

    $this->actingAs($user)
        ->get(route('leagues.show', $league->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->where('canEditLeagueSettings', true));
});

it('community league commissioners can create private roster share links', function (): void {
    Carbon::setTestNow('2026-07-25 12:00:00');

    [$user, $organization, $internalLeague, $platformLeague, $team] = ($this->createRosterShareFixture)();

    $this->actingAs($user)
        ->postJson(route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertCreated()
        ->assertJsonPath('label', 'Roster share')
        ->assertJsonPath('is_public', false)
        ->assertJsonPath('copy_enabled', false);

    $link = PlatformTeamRosterShareLink::query()->firstOrFail();

    expect($link->league_id)->toBe($internalLeague->id)
        ->and($link->platform_league_id)->toBe($platformLeague->id)
        ->and($link->platform_team_id)->toBe($team->id)
        ->and($link->is_public)->toBeFalse()
        ->and($link->expires_at?->equalTo(now()->addDays(30)))->toBeTrue();

    Carbon::setTestNow();
});

it('community league commissioners see roster share buttons on team rows', function (): void {
    Http::fake([
        '*getLeagueInfo*' => Http::response([]),
        '*getDraftResults*' => Http::response([]),
        '*getDraftPicks*' => Http::response([]),
    ]);
    [$user, $organization, $internalLeague] = ($this->createRosterShareFixture)();

    $this->actingAs($user)
        ->get(route('community.leagues.show', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
        ]))
        ->assertOk()
        ->assertSee('Share roster for Team One', false);
});

it('super admins see roster share buttons without league commissioner role', function (): void {
    Http::fake([
        '*getLeagueInfo*' => Http::response([]),
        '*getDraftResults*' => Http::response([]),
        '*getDraftPicks*' => Http::response([]),
    ]);
    [$user, $organization, $internalLeague] = ($this->createRosterShareFixture)();
    LeagueUserRole::query()
        ->where('league_id', $internalLeague->id)
        ->where('user_id', $user->id)
        ->delete();
    $role = Role::create([
        'name' => 'Super Admin',
        'slug' => 'super-admin',
        'level' => 100,
        'scope' => 'global',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => $organization->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('community.leagues.show', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
        ]))
        ->assertOk()
        ->assertSee('Share roster for Team One', false);
});

it('super admins can create roster share links without league commissioner role', function (): void {
    [$user, $organization, $internalLeague, , $team] = ($this->createRosterShareFixture)();
    LeagueUserRole::query()
        ->where('league_id', $internalLeague->id)
        ->where('user_id', $user->id)
        ->delete();
    $role = Role::create([
        'name' => 'Super Admin',
        'slug' => 'super-admin',
        'level' => 100,
        'scope' => 'global',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => $organization->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($user)
        ->postJson(route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertCreated();
});

it('community league teams payload includes roster share fields for super admins', function (): void {
    [$user, $organization, $internalLeague, , $team] = ($this->createRosterShareFixture)();
    LeagueUserRole::query()
        ->where('league_id', $internalLeague->id)
        ->where('user_id', $user->id)
        ->delete();
    $role = Role::create([
        'name' => 'Super Admin',
        'slug' => 'super-admin',
        'level' => 100,
        'scope' => 'global',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($user)
        ->getJson(route('community.leagues.teams', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
        ]))
        ->assertOk()
        ->assertJsonPath('teams.0.platform_team_record_id', $team->id)
        ->assertJsonPath('teams.0.can_share_roster', true)
        ->assertJsonPath('teams.0.share_links_url', route('community.leagues.teams.roster-share-links.index', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertJsonPath('teams.0.share_link_create_url', route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]));
});

it('roster share copy becomes available only after the link is public', function (): void {
    [$user, $organization, $internalLeague, , $team] = ($this->createRosterShareFixture)();

    $this->actingAs($user)
        ->postJson(route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertCreated()
        ->assertJsonPath('copy_enabled', false);

    $link = PlatformTeamRosterShareLink::query()->firstOrFail();

    $this->actingAs($user)
        ->putJson(route('community.leagues.teams.roster-share-links.update', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
            'shareLink' => $link->id,
        ]), [
            'is_public' => true,
        ])
        ->assertOk()
        ->assertJsonPath('is_public', true)
        ->assertJsonPath('copy_enabled', true)
        ->assertJsonStructure(['url']);
});

it('public roster share URLs require a public non expired link', function (): void {
    [$user, $organization, $internalLeague, , $team] = ($this->createRosterShareFixture)();

    $this->actingAs($user)
        ->postJson(route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertCreated();

    $link = PlatformTeamRosterShareLink::query()->firstOrFail();
    $token = $link->encrypted_token;

    $this->get(route('shared.rosters.show', ['token' => $token]))
        ->assertNotFound();

    $link->forceFill(['is_public' => true])->save();

    $this->get(route('shared.rosters.show', ['token' => $token]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/SharedRoster')->where('team.name', 'Team One'));

    $link->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->get(route('shared.rosters.show', ['token' => $token]))
        ->assertNotFound();
});

it('non commissioners cannot manage roster share links', function (): void {
    [$user, $organization, $internalLeague, , $team] = ($this->createRosterShareFixture)();
    LeagueUserRole::query()
        ->where('league_id', $internalLeague->id)
        ->where('user_id', $user->id)
        ->delete();

    $this->actingAs($user)
        ->postJson(route('community.leagues.teams.roster-share-links.store', [
            'c_id' => $organization->id,
            'l_id' => $internalLeague->id,
            'team' => $team->id,
        ]))
        ->assertForbidden();
});

it('league commissioner backfill assigns organization owners only by default', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $organization = Organization::create([
        'name' => 'Backfill Community',
        'short_name' => 'BC',
        'slug' => 'backfill-community',
        'owner_user_id' => $owner->id,
        'settings' => ['commissioner_tools' => true],
    ]);
    $organization->users()->attach([$owner->id, $admin->id]);
    $role = Role::create([
        'name' => 'Admin',
        'slug' => 'admin',
        'level' => 10,
        'scope' => 'organization',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $admin->id,
        'organization_id' => $organization->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $league = League::create([
        'name' => 'Backfilled League',
        'sport' => 'hockey',
    ]);
    $organization->leagues()->attach($league->id, [
        'linked_at' => now(),
    ]);

    $this->artisan('leagues:backfill-commissioners')
        ->assertExitCode(0);
    $this->artisan('leagues:backfill-commissioners')
        ->assertExitCode(0);

    expect(LeagueUserRole::query()
        ->where('league_id', $league->id)
        ->where('user_id', $owner->id)
        ->where('role', 'commissioner')
        ->count())->toBe(1)
        ->and(LeagueUserRole::query()
            ->where('league_id', $league->id)
            ->where('user_id', $admin->id)
            ->where('role', 'commissioner')
            ->exists())->toBeFalse();
});

it('league commissioner backfill can include organization admins when requested', function (): void {
    $owner = User::factory()->create();
    $admin = User::factory()->create();
    $organization = Organization::create([
        'name' => 'Backfill Admin Community',
        'short_name' => 'BAC',
        'slug' => 'backfill-admin-community',
        'owner_user_id' => $owner->id,
        'settings' => ['commissioner_tools' => true],
    ]);
    $organization->users()->attach([$owner->id, $admin->id]);
    $role = Role::create([
        'name' => 'Admin',
        'slug' => 'admin',
        'level' => 10,
        'scope' => 'organization',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $admin->id,
        'organization_id' => $organization->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $league = League::create([
        'name' => 'Backfilled Admin League',
        'sport' => 'hockey',
    ]);
    $organization->leagues()->attach($league->id, [
        'linked_at' => now(),
    ]);

    $this->artisan('leagues:backfill-commissioners', ['--include-org-admins' => true])
        ->assertExitCode(0);

    expect(LeagueUserRole::query()
        ->where('league_id', $league->id)
        ->where('user_id', $owner->id)
        ->where('role', 'commissioner')
        ->exists())->toBeTrue()
        ->and(LeagueUserRole::query()
            ->where('league_id', $league->id)
            ->where('user_id', $admin->id)
            ->where('role', 'commissioner')
            ->exists())->toBeTrue();
});

it('leagues page left list excludes user hidden leagues', function (): void {
    $user = ($this->createConnectedUser)();
    $visibleLeague = ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $hiddenLeague = ($this->createPlatformLeagueAssignment)($user, 'Hidden League', isVisible: false);

    $response = $this->actingAs($user)->get(route('leagues.index'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->has('leagues', 1)->where('leagues.0.id', $visibleLeague->id));
});

it('leagues page left list excludes hidden leagues for super admins', function (): void {
    $user = ($this->createConnectedUser)();
    $role = Role::create([
        'name' => 'Super Admin',
        'slug' => 'super-admin',
        'level' => 100,
        'scope' => 'global',
        'is_active' => true,
    ]);
    DB::table('role_user')->insert([
        'role_id' => $role->id,
        'user_id' => $user->id,
        'organization_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $visibleLeague = ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $hiddenLeague = ($this->createPlatformLeagueAssignment)($user, 'Hidden League', isVisible: false);

    $response = $this->actingAs($user)->get(route('leagues.index'));

    $response->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->has('leagues', 1)->where('leagues.0.id', $visibleLeague->id));
});

it('leagues options drawer includes user hidden leagues', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $hiddenLeague = ($this->createPlatformLeagueAssignment)($user, 'Hidden League', isVisible: false);

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Leagues/Index')->has('leagueOptions', 2)
            ->where('leagueOptions', fn ($rows) => collect($rows)->contains(fn ($row) => $row['id'] === $hiddenLeague->id && $row['visible'] === false)));
});

it('leagues page renders provider league logos when available', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)(
        $user,
        'Logo League',
        logoUrl: 'https://img.fantrax.test/leagues/logo.png',
    );

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('leagues.0.logo_url', 'https://img.fantrax.test/leagues/logo.png')->where('leagues.0.href', route('leagues.show', $league->id)));
});

it('leagues page prefers the current user team logo over the provider league logo', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)(
        $user,
        'Team Logo League',
        logoUrl: 'https://img.fantrax.test/leagues/logo.png',
        teamLogoUrl: 'https://fantraximg.com/logos/yyu/tmLogo_yyu4dyusmora3ff8_128.webp',
    );

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('leagues.0.logo_url', 'https://fantraximg.com/logos/yyu/tmLogo_yyu4dyusmora3ff8_128.webp'));
});

it('leagues page keeps initials fallback when no provider league logo exists', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Initials League');

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('leagues.0.name', 'Initials League')->where('leagues.0.logo_url', null));
});

it('fantrax league sync stores provider league and team logo urls', function (): void {
    $user = User::factory()->create();

    app(FantraxLeagueService::class)->upsertLeaguesForUser($user, [[
        'leagueId' => 'logo-league',
        'leagueName' => 'Logo League',
        'leagueLogoUrl' => 'https://img.fantrax.test/leagues/logo.png',
        'teamId' => 'logo-team',
        'teamName' => 'Logo Team',
        'teamShortName' => 'LOGO',
        'teamLogoUrl' => 'https://img.fantrax.test/teams/logo.png',
    ]]);

    $league = PlatformLeague::query()
        ->where('platform', FantasyProvider::FANTRAX)
        ->where('platform_league_id', 'logo-league')
        ->firstOrFail();
    $team = PlatformTeam::query()
        ->where('platform_league_id', $league->id)
        ->where('platform_team_id', 'logo-team')
        ->firstOrFail();

    expect($league->logo_url)->toBe('https://img.fantrax.test/leagues/logo.png')
        ->and($team->logo_url)->toBe('https://img.fantrax.test/teams/logo.png');
});

it('fantrax league sync does not derive team logo urls from provider team ids', function (): void {
    $user = User::factory()->create();

    app(FantraxLeagueService::class)->upsertLeaguesForUser($user, [[
        'leagueId' => 'no-logo-league',
        'leagueName' => 'No Logo League',
        'teamId' => 'yyu4dyusmora3ff8',
        'teamName' => 'No Logo Team',
        'teamShortName' => 'NONE',
    ]]);

    $league = PlatformLeague::query()
        ->where('platform', FantasyProvider::FANTRAX)
        ->where('platform_league_id', 'no-logo-league')
        ->firstOrFail();
    $team = PlatformTeam::query()
        ->where('platform_league_id', $league->id)
        ->where('platform_team_id', 'yyu4dyusmora3ff8')
        ->firstOrFail();

    expect($team->logo_url)->toBeNull();
});

it('fantrax league sync accepts alternate provider logo field names', function (): void {
    $user = User::factory()->create();

    app(FantraxLeagueService::class)->upsertLeaguesForUser($user, [[
        'leagueId' => 'alternate-logo-league',
        'leagueName' => 'Alternate Logo League',
        'leagueLogo' => 'https://img.fantrax.test/leagues/alternate.png',
        'teamId' => 'alternate-logo-team',
        'teamName' => 'Alternate Logo Team',
        'teamShortName' => 'ALT',
        'imageUrl' => 'https://img.fantrax.test/teams/alternate.png',
    ]]);

    $league = PlatformLeague::query()
        ->where('platform', FantasyProvider::FANTRAX)
        ->where('platform_league_id', 'alternate-logo-league')
        ->firstOrFail();
    $team = PlatformTeam::query()
        ->where('platform_league_id', $league->id)
        ->where('platform_team_id', 'alternate-logo-team')
        ->firstOrFail();

    expect($league->logo_url)->toBe('https://img.fantrax.test/leagues/alternate.png')
        ->and($team->logo_url)->toBe('https://img.fantrax.test/teams/alternate.png');
});

it('fantrax league sync preserves team logo urls when later payloads omit explicit logos', function (): void {
    $user = User::factory()->create();
    $service = app(FantraxLeagueService::class);

    $service->upsertLeaguesForUser($user, [[
        'leagueId' => 'persistent-logo-league',
        'leagueName' => 'Persistent Logo League',
        'leagueLogoUrl' => 'https://img.fantrax.test/leagues/persistent.png',
        'teamId' => 'persistent-logo-team',
        'teamName' => 'Persistent Logo Team',
        'teamShortName' => 'PER',
        'teamLogoUrl' => 'https://img.fantrax.test/teams/persistent.png',
    ]]);
    $service->upsertLeaguesForUser($user, [[
        'leagueId' => 'persistent-logo-league',
        'leagueName' => 'Persistent Logo League',
        'teamId' => 'persistent-logo-team',
        'teamName' => 'Persistent Logo Team',
        'teamShortName' => 'PER',
    ]]);

    $league = PlatformLeague::query()
        ->where('platform', FantasyProvider::FANTRAX)
        ->where('platform_league_id', 'persistent-logo-league')
        ->firstOrFail();
    $team = PlatformTeam::query()
        ->where('platform_league_id', $league->id)
        ->where('platform_team_id', 'persistent-logo-team')
        ->firstOrFail();

    expect($league->logo_url)->toBe('https://img.fantrax.test/leagues/persistent.png')
        ->and($team->logo_url)->toBe('https://img.fantrax.test/teams/persistent.png');
});

it('queued fantrax league refresh does not derive team logo urls', function (): void {
    config()->set('apiurls.fantrax.base', 'https://fantrax.test/fxea');
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'refresh-logo-league',
        'name' => 'Refresh Logo League',
        'sport' => 'hockey',
    ]);
    Http::fake([
        'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=refresh-logo-league&apiKey=fixture-api-key' => Http::response([], 200),
        'https://fantrax.test/fxea/general/getTeamRosters?leagueId=refresh-logo-league&apiKey=fixture-api-key' => Http::response([
            'rosters' => [
                'yyu4dyusmora3ff8' => [
                    'teamName' => 'Refresh Logo Team',
                    'rosterItems' => [],
                ],
            ],
        ], 200),
    ]);

    app(SyncFantraxLeague::class)->sync($league->id);

    $this->assertDatabaseHas('platform_teams', [
        'platform_league_id' => $league->id,
        'platform_team_id' => 'yyu4dyusmora3ff8',
        'logo_url' => null,
    ]);
});

it('queued fantrax league refresh stores explicit team logo urls when present', function (): void {
    config()->set('apiurls.fantrax.base', 'https://fantrax.test/fxea');
    $league = PlatformLeague::create([
        'platform' => FantasyProvider::FANTRAX,
        'platform_league_id' => 'explicit-refresh-logo-league',
        'name' => 'Explicit Refresh Logo League',
        'sport' => 'hockey',
    ]);
    Http::fake([
        'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=explicit-refresh-logo-league&apiKey=fixture-api-key' => Http::response([], 200),
        'https://fantrax.test/fxea/general/getTeamRosters?leagueId=explicit-refresh-logo-league&apiKey=fixture-api-key' => Http::response([
            'rosters' => [
                'abc4dyusmora3ff8' => [
                    'teamName' => 'Explicit Refresh Logo Team',
                    'teamLogoUrl' => 'https://img.fantrax.test/custom/logo.webp',
                    'rosterItems' => [],
                ],
            ],
        ], 200),
    ]);

    app(SyncFantraxLeague::class)->sync($league->id);

    $this->assertDatabaseHas('platform_teams', [
        'platform_league_id' => $league->id,
        'platform_team_id' => 'abc4dyusmora3ff8',
        'logo_url' => 'https://img.fantrax.test/custom/logo.webp',
    ]);
});

it('leagues page uses the current user saved league order', function (): void {
    $user = ($this->createConnectedUser)();
    $thirdLeague = ($this->createPlatformLeagueAssignment)($user, 'Charlie League', sortOrder: 30);
    $firstLeague = ($this->createPlatformLeagueAssignment)($user, 'Alpha League', sortOrder: 10);
    $secondLeague = ($this->createPlatformLeagueAssignment)($user, 'Bravo League', sortOrder: 20);

    $this->actingAs($user)
        ->get(route('leagues.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('leagues.0.id', $firstLeague->id)->where('leagues.1.id', $secondLeague->id)->where('leagues.2.id', $thirdLeague->id));
});

it('visible league access orders by user sort order before name fallback', function (): void {
    $user = ($this->createConnectedUser)();
    $bravoLeague = ($this->createPlatformLeagueAssignment)($user, 'Bravo League', sortOrder: 1);
    $alphaLeague = ($this->createPlatformLeagueAssignment)($user, 'Alpha League', sortOrder: 1);
    $charlieLeague = ($this->createPlatformLeagueAssignment)($user, 'Charlie League', sortOrder: 2);
    $access = app(\App\Services\FantasyLeagueAccess::class);

    expect($access->visibleLeaguesForUser($user)->pluck('platform_leagues.id')->all())
        ->toBe([$alphaLeague->id, $bravoLeague->id, $charlieLeague->id]);
});

it('visible league access filters hidden leagues without removing active access', function (): void {
    $user = ($this->createConnectedUser)();
    $visibleLeague = ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $hiddenLeague = ($this->createPlatformLeagueAssignment)($user, 'Hidden League', isVisible: false);
    $access = app(\App\Services\FantasyLeagueAccess::class);

    expect($access->activeLeaguesForUser($user)->pluck('platform_leagues.id')->all())
        ->toContain($visibleLeague->id, $hiddenLeague->id)
        ->and($access->visibleLeaguesForUser($user)->pluck('platform_leagues.id')->all())
        ->toContain($visibleLeague->id)
        ->not->toContain($hiddenLeague->id);
});

it('league order endpoint persists the current user league order', function (): void {
    $user = ($this->createConnectedUser)();
    $firstLeague = ($this->createPlatformLeagueAssignment)($user, 'First League', sortOrder: 1);
    $secondLeague = ($this->createPlatformLeagueAssignment)($user, 'Second League', sortOrder: 2);
    $thirdLeague = ($this->createPlatformLeagueAssignment)($user, 'Third League', sortOrder: 3);

    $this->actingAs($user)
        ->putJson(route('leagues.order.update'), [
            'league_ids' => [$thirdLeague->id, $firstLeague->id, $secondLeague->id],
        ])
        ->assertOk()
        ->assertJsonPath('league_ids', [$thirdLeague->id, $firstLeague->id, $secondLeague->id]);

    expect(DB::table('league_user_teams')
        ->where('user_id', $user->id)
        ->where('platform_league_id', $thirdLeague->id)
        ->value('sort_order'))->toBe(1)
        ->and(DB::table('league_user_teams')
            ->where('user_id', $user->id)
            ->where('platform_league_id', $firstLeague->id)
            ->value('sort_order'))->toBe(2)
        ->and(DB::table('league_user_teams')
            ->where('user_id', $user->id)
            ->where('platform_league_id', $secondLeague->id)
            ->value('sort_order'))->toBe(3);
});

it('league order endpoint rejects leagues outside the current user assignments', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Owned League');
    $otherUser = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($otherUser, 'Other League');

    $this->actingAs($user)
        ->putJson(route('leagues.order.update'), ['league_ids' => [$league->id]])
        ->assertNotFound();
});

it('league order endpoint rejects inactive current user assignments', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Owned League');
    $league = ($this->createPlatformLeagueAssignment)($user, 'Inactive League', isActive: false);

    $this->actingAs($user)
        ->putJson(route('leagues.order.update'), ['league_ids' => [$league->id]])
        ->assertNotFound();
});

it('league order endpoint rejects users without a ready provider', function (): void {
    $user = User::factory()->create();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Unready League');

    $this->actingAs($user)
        ->putJson(route('leagues.order.update'), ['league_ids' => [$league->id]])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Connect a fantasy provider before updating league order.');
});

it('league order endpoint requires authentication', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Auth League');

    $this->putJson(route('leagues.order.update'), ['league_ids' => [$league->id]])
        ->assertUnauthorized();
});

it('league visibility endpoint hides a current user league', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Toggle League');

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => false])
        ->assertOk()
        ->assertJsonPath('league_id', $league->id)
        ->assertJsonPath('is_visible', false);

    expect((bool) DB::table('league_user_teams')
        ->where('user_id', $user->id)
        ->where('platform_league_id', $league->id)
        ->value('is_visible'))->toBeFalse();
});

it('league visibility endpoint supports native form fallback submissions', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Fallback League');

    $this->actingAs($user)
        ->post(route('leagues.visibility.update', $league->id), [
            '_method' => 'PUT',
            'is_visible' => '0',
        ])
        ->assertRedirect(route('leagues.index'))
        ->assertSessionHas('status', 'League hidden from your list.');

    $this->assertDatabaseHas('league_user_teams', [
        'user_id' => $user->id,
        'platform_league_id' => $league->id,
        'is_visible' => false,
    ]);
});

it('league visibility endpoint shows a current user league', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Toggle League', isVisible: false);

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => true])
        ->assertOk()
        ->assertJsonPath('league_id', $league->id)
        ->assertJsonPath('is_visible', true);

    expect((bool) DB::table('league_user_teams')
        ->where('user_id', $user->id)
        ->where('platform_league_id', $league->id)
        ->value('is_visible'))->toBeTrue();
});

it('league visibility endpoint requires boolean visibility', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Toggle League');

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => 'invalid'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['is_visible']);
});

it('league visibility endpoint rejects leagues outside the current user assignments', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Owned League');
    $otherUser = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($otherUser, 'Other League');

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => false])
        ->assertNotFound();
});

it('league visibility endpoint rejects inactive current user assignments', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Owned League');
    $league = ($this->createPlatformLeagueAssignment)($user, 'Inactive League', isActive: false);

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => false])
        ->assertNotFound();
});

it('league visibility endpoint rejects users without a ready provider', function (): void {
    $user = User::factory()->create();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Unready League');

    $this->actingAs($user)
        ->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => false])
        ->assertStatus(409)
        ->assertJsonPath('message', 'Connect a fantasy provider before updating league visibility.');
});

it('league visibility endpoint requires authentication', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Auth League');

    $this->putJson(route('leagues.visibility.update', $league->id), ['is_visible' => false])
        ->assertUnauthorized();
});

it('non super admins cannot refresh leagues through the refresh endpoint', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Refresh League');

    $this->actingAs($user)
        ->postJson(route('leagues.resync'))
        ->assertForbidden();
});


it('defaults the Vue leagues landing page to the first visible authorized league', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Vue League');
    $this->actingAs($user)->get(route('leagues.index'))->assertInertia(fn (Assert $page) => $page
        ->component('Leagues/Index')->where('activeLeagueId', $league->id)->has('shell')->missing('activeLeague.settings'));
});

it('keeps provider credentials and raw league settings out of Vue league identities', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Safe League');
    $league->update(['settings' => ['provider_token' => 'never-expose-me']]);
    $this->actingAs($user)->get(route('leagues.index'))->assertOk()->assertDontSee('never-expose-me')
        ->assertInertia(fn (Assert $page) => $page->missing('activeLeague.settings')->missing('leagues.0.settings')->missing('leagueOptions.0.pivot'));
});

it('blocks a guest from the migrated leagues landing page', function (): void {
    $this->get(route('leagues.index'))->assertRedirect();
});
it('blocks a guest from a direct migrated league page', function (): void {
    $this->get('/leagues/1')->assertRedirect(route('login'));
});

it('cannot open another users league through the migrated show route', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'My League');
    $other = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($other, 'Other League');
    $this->actingAs($user)->get(route('leagues.show', $league->id))->assertNotFound();
});

it('keeps active hidden league direct access distinct from list visibility in Vue', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $league = ($this->createPlatformLeagueAssignment)($user, 'Hidden League', isVisible: false);
    $this->actingAs($user)->get(route('leagues.show', $league->id))->assertInertia(fn (Assert $page) => $page
        ->component('Leagues/Index')->where('activeLeague.id', $league->id)->has('leagues', 1)->has('leagueOptions', 2));
});

it('persists Vue visibility changes and reads the updated Vue navigation payload', function (): void {
    $user = ($this->createConnectedUser)();
    ($this->createPlatformLeagueAssignment)($user, 'Visible League');
    $hidden = ($this->createPlatformLeagueAssignment)($user, 'Hide Me');
    $this->actingAs($user)->putJson(route('leagues.visibility.update', $hidden->id), ['is_visible' => false])->assertOk();
    $this->assertDatabaseHas('league_user_teams', ['user_id' => $user->id, 'platform_league_id' => $hidden->id, 'is_visible' => false, 'is_active' => true]);
    $this->get(route('leagues.index'))->assertInertia(fn (Assert $page) => $page->has('leagues', 1)->has('leagueOptions', 2));
});

it('persists Vue league ordering and reads the reordered navigation payload', function (): void {
    $user = ($this->createConnectedUser)();
    $one = ($this->createPlatformLeagueAssignment)($user, 'First');
    $two = ($this->createPlatformLeagueAssignment)($user, 'Second');
    $this->actingAs($user)->putJson(route('leagues.order.update'), ['league_ids' => [$two->id, $one->id]])->assertOk();
    $this->assertDatabaseHas('league_user_teams', ['user_id' => $user->id, 'platform_league_id' => $two->id, 'sort_order' => 1]);
    $this->get(route('leagues.index'))->assertInertia(fn (Assert $page) => $page->where('leagues.0.id', $two->id));
});

it('returns structured draft data to the Vue workspace and persists its canonical draft', function (): void {
    Carbon::setTestNow('2026-11-30 12:00:00 UTC');
    [$user, $organization, $internal, $league, $team] = ($this->createRosterShareFixture)();
    IntegrationSecret::create(['user_id' => $user->id, 'provider' => 'fantrax', 'secret' => 'test-token', 'status' => 'connected']);
    $user->platformLeagues()->attach($league->id, ['team_id' => $team->id, 'is_active' => true]);
    $response = $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->postJson(route('leagues.drafts.store', $league->id), ['mode' => 'manual', 'pick_clock_seconds' => 60]);
    $response->assertOk()->assertJsonPath('drafting.has_canonical_draft', true)->assertJsonMissingPath('html');
    $this->assertDatabaseHas('drafts', ['platform_league_id' => $league->id, 'pick_clock_seconds' => 60]);
    $this->get(route('leagues.show', $league->id))->assertInertia(fn (Assert $page) => $page->where('drafting.has_canonical_draft', true));
    Carbon::setTestNow();
});


it('requires authentication for Vue draft creation', function (): void {
    $this->withHeader('X-DIQ-Leagues-Workspace', '1')->postJson('/leagues/1/drafts', ['mode' => 'manual'])->assertUnauthorized();
});

it('requires authentication for Vue draft settings', function (): void {
    $this->withHeader('X-DIQ-Leagues-Workspace', '1')->putJson('/leagues/1/drafts/1/settings', ['pick_clock_seconds' => 60])->assertUnauthorized();
});

it('does not grant draft manager authority to an ordinary connected team owner', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Member League');
    $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->postJson(route('leagues.drafts.store', $league->id), ['mode' => 'manual'])->assertForbidden();
});

it('updates Vue draft settings and returns the same canonical draft identity', function (): void {
    Carbon::setTestNow('2026-11-30 12:00:00 UTC');
    [$user, , , $league, $team] = ($this->createRosterShareFixture)();
    IntegrationSecret::create(['user_id' => $user->id, 'provider' => 'fantrax', 'secret' => 'test-token', 'status' => 'connected']);
    $user->platformLeagues()->attach($league->id, ['team_id' => $team->id, 'is_active' => true]);
    $created = $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->postJson(route('leagues.drafts.store', $league->id), ['mode' => 'manual', 'pick_clock_seconds' => 60])->assertOk();
    $draftId = $created->json('drafting.draft_id');
    $this->putJson(route('leagues.drafts.settings.update', [$league->id, $draftId]), ['pick_clock_seconds' => 120, 'auto_pick_enabled' => false])
        ->assertOk()->assertJsonPath('drafting.draft_id', $draftId)->assertJsonPath('drafting.pick_clock_seconds', 120)->assertJsonMissingPath('html');
    $this->assertDatabaseHas('drafts', ['id' => $draftId, 'pick_clock_seconds' => 120]);
    $this->get(route('leagues.show', $league->id))->assertInertia(fn (Assert $page) => $page->where('drafting.pick_clock_seconds', 120));
    Carbon::setTestNow();
});

it('blocks Vue draft creation outside the current users league assignments', function (): void {
    $user = ($this->createConnectedUser)();
    $other = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($other, 'Unassigned Draft League');
    $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->postJson(route('leagues.drafts.store', $league->id), ['mode' => 'manual'])->assertNotFound();
});

it('blocks Vue draft settings for an ordinary connected team owner', function (): void {
    $user = ($this->createConnectedUser)();
    $league = ($this->createPlatformLeagueAssignment)($user, 'Member Draft League');
    $draft = \App\Models\Draft::create(['platform_league_id' => $league->id, 'source_type' => 'hybrid', 'platform' => 'fantrax', 'external_draft_id' => 'member-draft', 'name' => 'Member Draft', 'status' => 'scheduled']);
    $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->putJson(route('leagues.drafts.settings.update', [$league->id, $draft->id]), ['pick_clock_seconds' => 120])->assertForbidden();
});

it('rejects another leagues draft even when the requester manages the route league', function (): void {
    [$user, , , $league, $team] = ($this->createRosterShareFixture)();
    IntegrationSecret::create(['user_id' => $user->id, 'provider' => 'fantrax', 'secret' => 'test-token', 'status' => 'connected']);
    $user->platformLeagues()->attach($league->id, ['team_id' => $team->id, 'is_active' => true]);
    $other = PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'foreign-vue-league', 'name' => 'Other League', 'sport' => 'hockey']);
    $draft = \App\Models\Draft::create(['platform_league_id' => $other->id, 'source_type' => 'hybrid', 'platform' => 'fantrax', 'external_draft_id' => 'foreign-draft', 'name' => 'Foreign Draft', 'status' => 'scheduled']);
    $this->actingAs($user)->withHeader('X-DIQ-Leagues-Workspace', '1')
        ->putJson(route('leagues.drafts.settings.update', [$league->id, $draft->id]), ['pick_clock_seconds' => 120])->assertNotFound();
});

describe('shared roster statistics and owned picks', function (): void {
    beforeEach(function (): void {
        Carbon::setTestNow('2026-12-22 12:00:00');
        Http::preventStrayRequests();
        Queue::fake();
        [$this->shareManager, $this->shareCommunity, $this->shareLeague, $this->sharePlatform, $this->shareTeam]
            = ($this->createRosterShareFixture)();
        $this->sharePlatform->update(['scoring_settings' => ['type' => 'rotisserie']]);
        foreach ([['g', 'G', 'HOCKEY_SKATING', 3], ['sog', 'SOG', 'HOCKEY_SKATING', 0.5],
            ['wins', 'W', 'HOCKEY_GOALIE', 4]] as $order => [$key, $label, $group, $weight]) {
            \App\Models\PlatformLeagueScoringCategory::create([
                'platform_league_id' => $this->sharePlatform->id, 'platform' => 'fantrax',
                'provider_identity_key' => $group.':'.$key, 'provider_short_label' => $label,
                'provider_label' => $label, 'normalized_group' => $group,
                'stat_key' => $key, 'is_supported' => true, 'value' => $weight, 'sort_order' => $order,
            ]);
        }
        $this->sharedPlayer = function (int $nhlId, string $name, bool $goalie = false, ?PlatformTeam $team = null): Player {
            $player = Player::create(['nhl_id' => $nhlId, 'full_name' => $name, 'first_name' => $name,
                'last_name' => 'Fixture', 'position' => $goalie ? 'G' : 'C', 'pos_type' => $goalie ? 'G' : 'F',
                'is_goalie' => $goalie, 'dob' => '2000-01-01']);
            ($team ?? $this->shareTeam)->roster()->attach($player->id, [
                'platform' => 'fantrax', 'platform_player_id' => 'provider-'.$nhlId,
                'slot' => $goalie ? 'G' : 'C', 'status' => 'active', 'starts_at' => '2026-12-01 00:00:00',
            ]);
            return $player;
        };
        $this->shareSkater = ($this->sharedPlayer)(8800101, 'Shared Scorer');
        $this->shareGoalie = ($this->sharedPlayer)(8800102, 'Shared Goalie', true);
        foreach ([$this->shareSkater, $this->shareGoalie] as $player) {
            \App\Models\NhlSeasonStat::create(['season_id' => '20262027', 'nhl_player_id' => $player->nhl_id,
                'nhl_team_id' => 1, 'game_type' => 2, 'gp' => 10, 'g' => $player->is_goalie ? 0 : 7,
                'sog' => $player->is_goalie ? 0 : 33, 'wins' => $player->is_goalie ? 4 : 0]);
        }
        $params = ['c_id' => $this->shareCommunity->id, 'l_id' => $this->shareLeague->id, 'team' => $this->shareTeam->id];
        $created = $this->actingAs($this->shareManager)->postJson(
            route('community.leagues.teams.roster-share-links.store', $params), ['label' => 'Recruiting roster']);
        $created->assertCreated();
        $this->publicLink = PlatformTeamRosterShareLink::findOrFail($created->json('id'));
        $this->putJson(route('community.leagues.teams.roster-share-links.update', [
            ...$params, 'shareLink' => $this->publicLink->id,
        ]), ['is_public' => true])->assertOk();
        $this->assertDatabaseHas('platform_team_roster_share_links', ['id' => $this->publicLink->id, 'is_public' => true]);
        $this->publicLink->refresh();
        auth('web')->logout(); auth()->forgetGuards();
        $this->publicRosterUrl = route('shared.rosters.show', ['token' => $this->publicLink->encrypted_token]);
        $this->publicStatsUrl = route('shared.rosters.players-payload', ['token' => $this->publicLink->encrypted_token]);
        $this->shareDraft = \App\Models\Draft::create(['platform_league_id' => $this->sharePlatform->id,
            'source_type' => 'platform_mirror', 'platform' => 'fantrax', 'external_draft_id' => 'shared-future',
            'name' => 'Entry Draft', 'status' => 'scheduled', 'starts_at' => '2027-07-01 12:00:00']);
        $this->sharedPick = fn (array $attributes = []) => \App\Models\DraftPick::create(array_replace([
            'draft_id' => $this->shareDraft->id, 'platform_team_id' => $this->shareTeam->id,
            'provider_team_id' => $this->shareTeam->platform_team_id, 'round' => 1, 'pick_in_round' => 3,
            'status' => 'pending', 'source' => 'fantrax',
        ], $attributes));
        $this->futurePicksPayload = [];
        Http::fake([
            '*getDraftResults*' => Http::response([]),
            '*getDraftPicks*' => fn () => Http::response($this->futurePicksPayload),
        ]);
        $this->syncFuturePicks = function (array $payload): void {
            $this->futurePicksPayload = $payload;
            app(\App\Services\SyncFantraxDraftState::class)->syncIfAvailable(
                $this->sharePlatform->id,
                \Carbon\CarbonImmutable::parse('2026-12-22 12:00:00 UTC'),
            );
        };
        $this->fakeSharedRefresh = function (array $picks, ?array $rosters = null): void {
            $this->futurePicksPayload = $picks;
            foreach ([$this->shareSkater, $this->shareGoalie] as $player) {
                \App\Models\PlayerExternalIdentity::create([
                    'provider' => 'fantrax', 'provider_player_id' => 'provider-'.$player->nhl_id,
                    'player_id' => $player->id, 'match_status' => 'matched',
                ]);
            }
            $rosters ??= [(string) $this->shareTeam->platform_team_id => [
                'teamName' => $this->shareTeam->name,
                'rosterItems' => [
                    ['id' => 'provider-'.$this->shareSkater->nhl_id, 'position' => 'C', 'status' => 'RESERVE'],
                    ['id' => 'provider-'.$this->shareGoalie->nhl_id, 'position' => 'G', 'status' => 'ACTIVE'],
                ],
            ]];
            Http::fake([
                '*getTeamRosters*' => Http::response(['rosters' => $rosters]),
                '*getDraftPicks*' => Http::response($picks),
            ]);
        };
        $this->minorStats = function (Player $player, array $attributes = []): \App\Models\Stat {
            $this->shareTeam->roster()->updateExistingPivot($player->id, [
                'slot' => 'MIN', 'status' => 'na', 'eligibility' => json_encode([$player->position], JSON_THROW_ON_ERROR),
            ]);
            return \App\Models\Stat::create(array_replace([
                'player_id' => $player->id, 'season_id' => '20262027', 'game_type_id' => 2,
                'league_abbrev' => 'OHL', 'team_name' => 'Junior Team',
                'gp' => 20, 'g' => 8, 'a' => 15, 'pts' => 23, 'pim' => 12, 'sog' => 64,
            ], $attributes));
        };
        // Measure request-time queue work independently of fixture player observers.
        Queue::fake();
    });

    it('serves league category values to guests after commissioner link publication', function (): void {
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.season', '20262027')
            ->assertJsonPath('rosterStats.points_only', false)
            ->assertJsonPath('rosterStats.groups.0.headings.0.label', 'Cap Hit')
            ->assertJsonPath('rosterStats.groups.0.headings.1.label', 'G')
            ->assertJsonPath('rosterStats.groups.0.headings.2.label', 'SOG')
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.g', 7)
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.sog', 33);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Leagues/SharedRoster')->where('rosterStats.groups.0.players.0.stats.sog', 33));
    });

    it('imports future pick ownership and serves it without requiring an unfinished draft', function (): void {
        $this->shareDraft->update(['status' => 'complete', 'completed_at' => now()]);
        $providerId = (string) $this->shareTeam->platform_team_id;
        ($this->syncFuturePicks)(['futureDraftPicks' => [
            ['currentOwnerTeamId' => $providerId, 'originalOwnerTeamId' => $providerId, 'round' => 7, 'year' => 2028],
        ]]);
        $saved = data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets');
        expect($saved['rows'][0]['round'])->toBe(7)
            ->and($saved['checked_at'])->toBe('2026-12-22T12:00:00+00:00');
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks')
            ->assertJsonPath('ownedDraftPicks.0.year', '2028')->assertJsonPath('ownedDraftPicks.0.round', 7)
            ->assertJsonPath('ownedDraftPicks.0.pick', null)->assertJsonPath('ownedDraftPicks.0.overall_pick', null);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('ownedDraftPicks', 1)->where('ownedDraftPicks.0.original_team', $this->shareTeam->name));
        expect(\App\Models\DraftPick::query()->count())->toBe(0);
    });

    it('shows acquired future assets by current ownership with the original team label', function (): void {
        $original = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'pick-origin', 'name' => 'Original Owners']);
        ($this->syncFuturePicks)(['futureDraftPicks' => [
            ['currentOwnerTeamId' => (string) $this->shareTeam->platform_team_id, 'originalOwnerTeamId' => 'pick-origin', 'round' => 1, 'year' => 2027],
            ['currentOwnerTeamId' => 'pick-origin', 'originalOwnerTeamId' => (string) $this->shareTeam->platform_team_id, 'round' => 2, 'year' => 2027],
        ]]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks')
            ->assertJsonPath('ownedDraftPicks.0.original_team', $original->name)->assertJsonPath('ownedDraftPicks.0.round', 1);
    });

    it('uses the latest future inventory to remove transferred assets and duplicate draft slots', function (): void {
        ($this->sharedPick)();
        $row = ['currentOwnerTeamId' => (string) $this->shareTeam->platform_team_id,
            'originalOwnerTeamId' => 'original-owner', 'round' => 1, 'year' => 2027];
        ($this->syncFuturePicks)(['futureDraftPicks' => [$row]]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks');
        ($this->syncFuturePicks)(['futureDraftPicks' => [[...$row, 'currentOwnerTeamId' => 'new-owner']]]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
    });

    it('clears saved future assets only for an explicitly empty provider inventory', function (): void {
        $row = ['currentOwnerTeamId' => (string) $this->shareTeam->platform_team_id,
            'originalOwnerTeamId' => 'original-owner', 'round' => 1, 'year' => 2027];
        ($this->syncFuturePicks)(['futureDraftPicks' => [$row]]);
        ($this->syncFuturePicks)(['futureDraftPicks' => []]);
        expect(data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets.rows'))->toBe([]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
    });

    it('retains the last good future inventory on absent malformed or conflicting observations', function (array $payload): void {
        $row = ['currentOwnerTeamId' => (string) $this->shareTeam->platform_team_id,
            'originalOwnerTeamId' => 'original-owner', 'round' => 1, 'year' => 2027];
        ($this->syncFuturePicks)(['futureDraftPicks' => [$row]]);
        $before = data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets');
        ($this->syncFuturePicks)($payload);
        expect(data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets'))->toBe($before);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks');
    })->with([
        'absent' => [[]],
        'wrong shape' => [['futureDraftPicks' => 'unavailable']],
        'invalid row' => [['futureDraftPicks' => [['year' => 2027, 'round' => 0]]]],
        'conflicting owner' => [['futureDraftPicks' => [
            ['currentOwnerTeamId' => 'one', 'originalOwnerTeamId' => 'original', 'round' => 1, 'year' => 2027],
            ['currentOwnerTeamId' => 'two', 'originalOwnerTeamId' => 'original', 'round' => 1, 'year' => 2027],
        ]]],
    ]);

    it('preserves unrelated settings while deduplicating repeated future asset observations', function (): void {
        $this->sharePlatform->update(['settings' => ['custom_cap' => true, 'salary_cap' => 10000000]]);
        $row = ['currentOwnerTeamId' => (string) $this->shareTeam->platform_team_id,
            'originalOwnerTeamId' => 'unmapped-origin', 'round' => 1, 'year' => 2027];
        app(\App\Services\SyncFantraxDraftState::class)->syncPayloads(
            $this->sharePlatform,
            [],
            ['futureDraftPicks' => [$row, $row]],
            \Carbon\CarbonImmutable::parse('2026-12-22 12:00:00 UTC'),
        );
        expect($this->sharePlatform->fresh()->settings['salary_cap'])->toBe(10000000);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks')
            ->assertJsonPath('ownedDraftPicks.0.original_team', null);
    });

    it('does not expose another leagues saved future inventory', function (): void {
        PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'foreign-assets',
            'name' => 'Foreign League', 'settings' => ['future_draft_assets' => ['provider' => 'fantrax', 'rows' => [
                ['year' => 2027, 'round' => 1, 'provider_current_owner_team_id' => (string) $this->shareTeam->platform_team_id,
                    'provider_original_owner_team_id' => 'foreign-original'],
            ]]]]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
    });

    it('keeps goalie scoring categories separate from skater categories', function (): void {
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.1.headings.1.label', 'W')
            ->assertJsonPath('rosterStats.groups.1.players.0.name', 'Shared Goalie')
            ->assertJsonPath('rosterStats.groups.1.players.0.stats.wins', 4)
            ->assertJsonMissingPath('rosterStats.groups.0.players.0.stats.wins')
            ->assertJsonMissingPath('rosterStats.groups.1.players.0.stats.g');
    });

    it('shows only weighted fantasy point columns for points leagues', function (): void {
        $this->sharePlatform->update(['scoring_settings' => ['type' => 'points']]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.points_only', true)
            ->assertJsonCount(2, 'rosterStats.groups.0.headings')
            ->assertJsonPath('rosterStats.groups.0.headings.0.key', 'cap_hit')
            ->assertJsonPath('rosterStats.groups.0.headings.1.key', 'fantasy_pts')
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.fantasy_pts', fn ($value) => (float) $value === 37.5)
            ->assertJsonPath('rosterStats.groups.1.players.0.stats.fantasy_pts', fn ($value) => (float) $value === 16.0);
    });

    it('returns null rather than zero for a roster player without season stats', function (): void {
        \App\Models\NhlSeasonStat::where('nhl_player_id', $this->shareSkater->nhl_id)->delete();
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.g', null)
            ->assertJsonPath('rosterStats.groups.0.players.0.source', null);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.0.players.0.name', 'Shared Scorer')->where('rosterStats.groups.0.players.0.stats.g', null));
    });

    it('preserves genuine zero category totals', function (): void {
        \App\Models\NhlSeasonStat::where('nhl_player_id', $this->shareSkater->nhl_id)->update(['g' => 0]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.groups.0.players.0.stats.g', 0);
    });

    it('does not substitute an older season when current season stats are absent', function (): void {
        \App\Models\NhlSeasonStat::where('nhl_player_id', $this->shareSkater->nhl_id)->update(['season_id' => '20252026']);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.groups.0.players.0.stats.g', null);
    });

    it('retains the roster and marks unconfigured scoring unavailable', function (): void {
        \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->sharePlatform->id)->delete();
        $this->sharePlatform->update(['scoring_settings' => []]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.configured', false)
            ->assertJsonPath('rosterStats.groups.0.players.0.name', 'Shared Scorer');
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->where('rosterStats.configured', false));
    });

    it('retains an unmapped league category heading with unavailable values', function (): void {
        \App\Models\PlatformLeagueScoringCategory::create(['platform_league_id' => $this->sharePlatform->id,
            'platform' => 'fantrax', 'provider_identity_key' => 'HOCKEY_SKATING:unmapped',
            'normalized_group' => 'HOCKEY_SKATING', 'provider_short_label' => 'Custom Stat',
            'is_supported' => false, 'sort_order' => 3]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.headings.3.label', 'Custom Stat')
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.HOCKEY_SKATING:unmapped', null);
        $this->get($this->publicRosterUrl)->assertOk()->assertSee('Custom Stat');
    });

    it('prefers explicitly labelled saved provider values over scouting season totals', function (): void {
        \App\Models\PlatformLeaguePlayerStat::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => $this->shareTeam->id, 'player_id' => $this->shareSkater->id,
            'platform' => 'fantrax', 'provider_identity_key' => 'shared-provider-stat',
            'season' => '20262027', 'scope' => 'season', 'stats' => ['g' => 2, 'sog' => 6], 'synced_at' => now()]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.g', 2)
            ->assertJsonPath('rosterStats.groups.0.players.0.source', 'provider');
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.0.players.0.source', 'provider'));
    });

    it('calculates points from provider totals without borrowing missing categories from NHL totals', function (): void {
        $this->sharePlatform->update(['scoring_settings' => ['type' => 'points']]);
        $provider = \App\Models\PlatformLeaguePlayerStat::create(['platform_league_id' => $this->sharePlatform->id,
            'player_id' => $this->shareSkater->id, 'platform' => 'fantrax', 'provider_identity_key' => 'provider-points',
            'season' => '20262027', 'scope' => 'season', 'stats' => ['g' => 2, 'sog' => 6], 'synced_at' => now()]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.fantasy_pts', fn ($value) => (float) $value === 9.0);
        $provider->update(['stats' => ['g' => 2]]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.fantasy_pts', null);
    });

    it('limits public stats and picks to the shared team', function (): void {
        $other = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'other-shared-team', 'name' => 'Private Other Team']);
        ($this->sharedPlayer)(8800103, 'Private Other Player', false, $other);
        ($this->sharedPick)(['platform_team_id' => $other->id, 'provider_team_id' => $other->platform_team_id]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'teams')
            ->assertJsonCount(1, 'rosterStats.groups.0.players')->assertJsonCount(0, 'ownedDraftPicks');
        $this->get($this->publicRosterUrl)->assertOk()->assertDontSee('Private Other Player')->assertDontSee('Private Other Team');
    });

    it('shows owned future picks with their draft year round and original team when recorded', function (): void {
        ($this->sharedPick)(['raw_payload' => ['original_team_name' => 'Original Owners']]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('ownedDraftPicks.0.year', '2027')
            ->assertJsonPath('ownedDraftPicks.0.round', 1)->assertJsonPath('ownedDraftPicks.0.original_team', 'Original Owners');
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('ownedDraftPicks.0.year', '2027')->where('ownedDraftPicks.0.round', 1)
            ->where('ownedDraftPicks.0.original_team', 'Original Owners'));
    });

    it('includes picks acquired from another team according to current canonical ownership', function (): void {
        ($this->sharedPick)(['provider_team_id' => 'former-owner', 'raw_payload' => ['originalTeamName' => 'Former Owners']]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks')
            ->assertJsonPath('ownedDraftPicks.0.original_team', 'Former Owners');
    });

    it('does not return transferred away picks even when the provider id names the shared team', function (): void {
        $other = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'new-owner', 'name' => 'New Owner']);
        ($this->sharedPick)(['platform_team_id' => $other->id]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
    });

    it('uses a provider team id only when a canonical pick owner has not been resolved', function (): void {
        ($this->sharedPick)(['platform_team_id' => null]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks');
    });

    it('excludes spent picks and completed drafts from owned assets', function (): void {
        ($this->sharedPick)(['player_id' => $this->shareSkater->id, 'status' => 'picked']);
        ($this->sharedPick)(['provider_player_id' => 'unresolved-selected-player']);
        ($this->sharedPick)(['picked_at' => now()]);
        ($this->sharedPick)(['status' => 'skipped']);
        ($this->sharedPick)();
        $this->shareDraft->update(['status' => 'complete']);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
    });

    it('does not return picks from another league with a matching provider team id', function (): void {
        $other = PlatformLeague::create(['platform' => 'fantrax', 'platform_league_id' => 'other-pick-league', 'name' => 'Other League']);
        $draft = \App\Models\Draft::create(['platform_league_id' => $other->id, 'name' => 'Private Draft', 'status' => 'scheduled']);
        ($this->sharedPick)(['draft_id' => $draft->id, 'platform_team_id' => null]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
        $this->get($this->publicRosterUrl)->assertOk()->assertDontSee('Private Draft');
    });

    it('renders an explicit empty saved-picks state', function (): void {
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page->has('ownedDraftPicks', 0));
    });

    it('sorts owned picks by draft year then round', function (): void {
        ($this->sharedPick)(['round' => 3]);
        ($this->sharedPick)(['round' => 1]);
        $later = \App\Models\Draft::create(['platform_league_id' => $this->sharePlatform->id,
            'name' => 'Later Draft', 'status' => 'scheduled', 'starts_at' => '2028-07-01']);
        ($this->sharedPick)(['draft_id' => $later->id, 'round' => 2]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(3, 'ownedDraftPicks')
            ->assertJsonPath('ownedDraftPicks.0.round', 1)->assertJsonPath('ownedDraftPicks.1.round', 3)
            ->assertJsonPath('ownedDraftPicks.2.year', '2028');
    });

    it('does not admit unknown public share tokens', function (): void {
        $this->get(route('shared.rosters.show', ['token' => 'unknown-roster-token']))->assertNotFound();
        $this->getJson(route('shared.rosters.players-payload', ['token' => 'unknown-roster-token']))->assertNotFound();
    });

    it('places owned picks above player sections without a public draft tab', function (): void {
        ($this->sharedPick)();
        $this->get($this->publicRosterUrl)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Leagues/SharedRoster')->has('ownedDraftPicks', 1)
                ->where('rosterStats.groups.0.label', 'Skaters')->where('rosterStats.groups.1.label', 'Goalies')
                ->where('rosterStats.groups.2.label', 'Minor League · Skaters')->where('rosterStats.groups.3.label', 'Minor League · Goalies'));
    });

    it('separates minor roster players after goalies without duplicating them in skaters', function (): void {
        ($this->minorStats)($this->shareSkater);
        $this->assertDatabaseHas('stats', ['player_id' => $this->shareSkater->id, 'season_id' => '20262027', 'pts' => 23]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(4, 'rosterStats.groups')
            ->assertJsonCount(0, 'rosterStats.groups.0.players')
            ->assertJsonPath('rosterStats.groups.2.label', 'Minor League · Skaters')
            ->assertJsonPath('rosterStats.groups.2.players.0.id', $this->shareSkater->id)
            ->assertJsonPath('rosterStats.groups.2.players.0.stats', ['gp' => 20, 'g' => 8, 'a' => 15, 'pts' => 23, 'pim' => 12]);
        $this->get($this->publicRosterUrl)->assertOk()->assertSee('Junior Team')->assertSee('OHL');
    });

    it('uses basic minor league stats even in points only leagues', function (): void {
        $this->sharePlatform->update(['scoring_settings' => ['type' => 'points']]);
        ($this->minorStats)($this->shareSkater);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.2.headings', [
                ['key' => 'gp', 'label' => 'GP'], ['key' => 'g', 'label' => 'G'], ['key' => 'a', 'label' => 'A'],
                ['key' => 'pts', 'label' => 'PTS'], ['key' => 'pim', 'label' => 'PIM'],
            ])->assertJsonMissingPath('rosterStats.groups.2.players.0.stats.fantasy_pts');
    });

    it('does not substitute NHL totals when current minor stats are absent', function (): void {
        $old = ($this->minorStats)($this->shareSkater, ['season_id' => '20252026']);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.g', null)
            ->assertJsonPath('rosterStats.groups.2.players.0.source', null);
        $old->update(['season_id' => '20262027', 'game_type_id' => 3]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.groups.2.players.0.stats.g', null);
    });

    it('keeps missing minor stat values null while preserving measured zeros', function (): void {
        ($this->minorStats)($this->shareSkater, ['g' => 0, 'pim' => null, 'sog' => null]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.g', 0)
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.pim', null)
            ->assertJsonMissingPath('rosterStats.groups.2.players.0.stats.sog');
    });

    it('keeps different current league and team totals distinct for a minor player', function (): void {
        ($this->minorStats)($this->shareSkater);
        ($this->minorStats)($this->shareSkater, ['league_abbrev' => 'AHL', 'team_name' => 'Pro Team', 'gp' => 3, 'pts' => 2]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(2, 'rosterStats.groups.2.players')
            ->assertJsonPath('rosterStats.groups.2.players.0.league', 'AHL')
            ->assertJsonPath('rosterStats.groups.2.players.0.team', 'Pro Team')
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.pts', 2)
            ->assertJsonPath('rosterStats.groups.2.players.1.stats.pts', 23);
    });

    it('uses minor roster membership rather than the player prospect flag', function (): void {
        ($this->minorStats)($this->shareSkater, ['is_prospect' => false]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.pts', 23);
    });

    it('places minor roster goalies in the minor section instead of the active goalie table', function (): void {
        ($this->minorStats)($this->shareGoalie);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'rosterStats.groups.1.players')
            ->assertJsonCount(0, 'rosterStats.groups.2.players')
            ->assertJsonPath('rosterStats.groups.3.players.0.id', $this->shareGoalie->id);
    });

    it('keeps minor stats available when league scoring is unconfigured', function (): void {
        \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->sharePlatform->id)->delete();
        $this->sharePlatform->update(['scoring_settings' => []]);
        ($this->minorStats)($this->shareSkater);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.configured', false)
            ->assertJsonPath('rosterStats.groups.2.players.0.stats.pts', 23);
    });

    it('does not include another teams minor players or their stats', function (): void {
        $other = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'other-minor-team', 'name' => 'Other Minor Team']);
        $player = ($this->sharedPlayer)(8800120, 'Other Prospect', false, $other);
        $other->roster()->updateExistingPivot($player->id, ['slot' => 'MIN', 'status' => 'na']);
        \App\Models\Stat::create(['player_id' => $player->id, 'season_id' => '20262027',
            'game_type_id' => 2, 'league_abbrev' => 'OHL', 'team_name' => 'Other Club', 'pts' => 90]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'rosterStats.groups.2.players');
        $this->get($this->publicRosterUrl)->assertOk()->assertDontSee('Other Prospect')->assertDontSee('Other Club');
    });

    it('preserves league roster slot ordering including utility and bench players', function (): void {
        $created = [];
        foreach (['C', 'RW', 'LW', 'D', 'UTIL', 'BN'] as $index => $slot) {
            \App\Models\PlatformLeagueRosterSlot::create(['platform_league_id' => $this->sharePlatform->id,
                'slot' => $slot, 'count' => 1, 'sort_order' => $index]);
            $player = ($this->sharedPlayer)(8800130 + $index, 'Roster '.(6 - $index));
            $this->shareTeam->roster()->updateExistingPivot($player->id, ['slot' => $slot, 'status' => $slot === 'BN' ? 'bench' : 'active']);
            $created[] = $player->id;
        }
        $payload = $this->getJson($this->publicStatsUrl)->assertOk()->json();
        $normalOrder = collect($payload['teams'][0]['players'])->reject(fn ($row) => $row['is_goalie'] || ($row['league_roster_placeholder'] ?? false))
            ->pluck('id')->all();
        expect(array_column($payload['rosterStats']['groups'][0]['players'], 'id'))->toBe($normalOrder)
            ->and(array_values(array_intersect($normalOrder, $created)))->toBe($created);
    });

    it('preserves the normal minor roster position order rather than sorting by points', function (): void {
        ($this->minorStats)($this->shareSkater, ['pts' => 1]);
        $other = ($this->sharedPlayer)(8800140, 'Alphabetically Earlier');
        $other->update(['position' => 'D', 'pos_type' => 'D']);
        ($this->minorStats)($other, ['pts' => 99]);
        $payload = $this->getJson($this->publicStatsUrl)->assertOk()->json();
        $normalOrder = collect($payload['teams'][0]['players'])->where('roster_group', 'minor')->pluck('id')->all();
        expect(array_column($payload['rosterStats']['groups'][2]['players'], 'id'))->toBe($normalOrder);
    });

    it('shows minor goalie columns with decimal rates preserved and no skater stats', function (): void {
        ($this->minorStats)($this->shareGoalie, ['wins' => 5, 'losses' => 3, 'saves' => 500, 'gaa' => 2.37, 'sv_pct' => 0.924]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.3.key', 'minor_goalie')
            ->assertJsonPath('rosterStats.groups.3.headings', [
                ['key' => 'wins', 'label' => 'W'], ['key' => 'losses', 'label' => 'L'],
                ['key' => 'saves', 'label' => 'SV'], ['key' => 'gp', 'label' => 'GP'],
                ['key' => 'gaa', 'label' => 'GAA', 'decimals' => 2],
                ['key' => 'sv_pct', 'label' => 'SV%', 'decimals' => 3],
            ])->assertJsonPath('rosterStats.groups.3.players.0.stats', [
                'wins' => 5, 'losses' => 3, 'saves' => 500, 'gp' => 20, 'gaa' => 2.37, 'sv_pct' => 0.924,
            ])->assertJsonMissingPath('rosterStats.groups.3.players.0.stats.g')
            ->assertJsonMissingPath('rosterStats.groups.3.players.0.stats.sog');
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.3.players.0.stats.gaa', 2.37)->where('rosterStats.groups.3.players.0.stats.sv_pct', 0.924));
    });

    it('keeps missing minor goalie rates unknown and recorded zero wins at zero', function (): void {
        ($this->minorStats)($this->shareGoalie, ['wins' => 0, 'losses' => 0, 'saves' => null, 'gaa' => null, 'sv_pct' => null]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.3.players.0.stats.wins', 0)
            ->assertJsonPath('rosterStats.groups.3.players.0.stats.gaa', null)
            ->assertJsonPath('rosterStats.groups.3.players.0.stats.sv_pct', null)
            ->assertJsonPath('rosterStats.groups.3.players.0.stats.saves', null);
    });

    it('does not use pro goalie totals for a minor goalie without current stats', function (): void {
        ($this->minorStats)($this->shareGoalie, ['season_id' => '20252026']);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.3.players.0.source', null)
            ->assertJsonPath('rosterStats.groups.3.players.0.stats.wins', null);
    });

    it('uses current season NHL cap hits for both pro tables', function (): void {
        foreach ([[$this->shareSkater, 8500000], [$this->shareGoalie, 5000000]] as [$player, $hit]) {
            $contract = \App\Models\Contract::create(['player_id' => $player->id, 'contract_type' => 'Standard']);
            $contract->seasons()->create(['season_key' => 20252026, 'label' => '2025-26', 'cap_hit' => 9000000]);
            $contract->seasons()->create(['season_key' => 20262027, 'label' => '2026-27', 'cap_hit' => $hit]);
        }
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.headings.0', ['key' => 'cap_hit', 'label' => 'Cap Hit'])
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.cap_hit', 8500000)
            ->assertJsonPath('rosterStats.groups.1.players.0.stats.cap_hit', 5000000);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.0.players.0.cap_hit_label', '$8.50M')->where('rosterStats.groups.1.players.0.cap_hit_label', '$5.00M'));
    });

    it('uses saved fantasy salary for custom cap leagues without changing scoring', function (): void {
        $this->sharePlatform->update(['settings' => ['custom_cap' => true]]);
        $contract = \App\Models\Contract::create(['player_id' => $this->shareSkater->id, 'contract_type' => 'Standard']);
        $contract->seasons()->create(['season_key' => 20262027, 'cap_hit' => 8500000]);
        $this->shareTeam->roster()->updateExistingPivot($this->shareSkater->id,
            ['metadata' => json_encode(['fantrax_salary' => 1200], JSON_THROW_ON_ERROR)]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.cap_hit', 1200000)
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.g', 7)
            ->assertJsonPath('rosterStats.groups.1.players.0.stats.cap_hit', null);
    });

    it('does not substitute another contract season for a missing current cap hit', function (): void {
        $contract = \App\Models\Contract::create(['player_id' => $this->shareSkater->id, 'contract_type' => 'Standard']);
        $contract->seasons()->create(['season_key' => 20252026, 'cap_hit' => 8500000]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.cap_hit', null)
            ->assertJsonPath('rosterStats.groups.0.players.0.cap_hit_label', '—');
    });

    it('shows cap hit independently of missing season stats and league scoring', function (): void {
        \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->sharePlatform->id)->delete();
        $this->sharePlatform->update(['scoring_settings' => []]);
        \App\Models\NhlSeasonStat::where('nhl_player_id', $this->shareSkater->nhl_id)->delete();
        $contract = \App\Models\Contract::create(['player_id' => $this->shareSkater->id, 'contract_type' => 'Standard']);
        $contract->seasons()->create(['season_key' => 20262027, 'cap_hit' => 8500000]);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.headings.0.label', 'Cap Hit')
            ->assertJsonPath('rosterStats.groups.0.players.0.stats.cap_hit', 8500000)
            ->assertJsonPath('rosterStats.groups.0.players.0.source', null);
    });

    it('keeps cap hit out of both minor tables', function (): void {
        ($this->minorStats)($this->shareSkater);
        ($this->minorStats)($this->shareGoalie);
        $payload = $this->getJson($this->publicStatsUrl)->assertOk()->json();
        foreach ([2, 3] as $index) {
            expect(array_column($payload['rosterStats']['groups'][$index]['headings'], 'key'))
                ->not->toContain('cap_hit', 'sog')
                ->and($payload['rosterStats']['groups'][$index]['players'][0]['stats'])->not->toHaveKey('cap_hit');
        }
    });

    it('places age and pro cap hit before category columns on desktop', function (): void {
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.0.players.0.age', 26)
            ->assertJsonPath('rosterStats.groups.1.players.0.age', 26)
            ->assertJsonPath('rosterStats.groups.0.headings.0.key', 'cap_hit');
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Leagues/SharedRoster')->where('rosterStats.groups.0.players.0.age', 26)
            ->where('rosterStats.groups.0.headings.0.key', 'cap_hit'));
    });

    it('includes minor player ages without adding cap or changing minor stat columns', function (): void {
        ($this->minorStats)($this->shareSkater);
        ($this->minorStats)($this->shareGoalie);
        $this->getJson($this->publicStatsUrl)->assertOk()
            ->assertJsonPath('rosterStats.groups.2.players.0.age', 26)
            ->assertJsonPath('rosterStats.groups.3.players.0.age', 26)
            ->assertJsonPath('rosterStats.groups.2.headings.0.key', 'gp')
            ->assertJsonPath('rosterStats.groups.3.headings.0.key', 'wins');
    });

    it('keeps age unknown when a player has no date of birth', function (): void {
        $this->shareSkater->update(['dob' => null]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonPath('rosterStats.groups.0.players.0.age', null);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.0.players.0.age', null));
    });

    it('renders the public roster through the standard Inertia app shell', function (): void {
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Leagues/SharedRoster')->has('shell.primary')->has('shell.scoreboard_url')
            ->where('publicLockedTeamId', (string) $this->shareTeam->platform_team_id)->where('auth.user', null));
    });

    it('supplies minor identity and basic stats to the shared Vue page', function (): void {
        ($this->minorStats)($this->shareSkater);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterStats.groups.2.players.0.age', 26)->where('rosterStats.groups.2.players.0.stats.pts', 23)
            ->missing('rosterStats.groups.2.players.0.stats.cap_hit')->missing('rosterStats.groups.2.players.0.stats.sog'));
    });

    it('does not serialize private model settings or mutation endpoints on the shared Vue page', function (): void {
        $teamId = (string) $this->shareTeam->platform_team_id;
        $this->sharePlatform->update(['settings' => ['private_note' => 'do not serialize',
            'cap_adjustments_by_team' => [$teamId => [], 'foreign-team' => [['player_name' => 'Private Player']]],
        ]]);
        $this->shareTeam->update(['extras' => ['private_note' => 'private team configuration']]);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Leagues/SharedRoster')->missing('league.settings')->missing('team.extras')
            ->missing('capSettingsUpdateUrl')->missing('capProjectionsUpdateUrl')->has('teams', 1)
            ->has('capAdjustmentsByTeam', 1)->missing('capAdjustmentsByTeam.foreign-team'));
    });

    it('retains share access tracking after migrating the page to Inertia', function (): void {
        $this->get($this->publicRosterUrl)->assertOk();
        $this->assertDatabaseHas('platform_team_roster_share_links', ['id' => $this->publicLink->id, 'access_count' => 1]);
    });

    it('blocks both shared reads after link expiry revocation or disabling', function (string $state): void {
        $this->publicLink->update(match ($state) {
            'expired' => ['expires_at' => now()->subMinute()],
            'revoked' => ['revoked_at' => now()],
            'private' => ['is_public' => false],
        });
        $this->get($this->publicRosterUrl)->assertNotFound();
        $this->getJson($this->publicStatsUrl)->assertNotFound();
    })->with(['expired', 'revoked', 'private']);


    it('renders saved roster and picks without a refresh URL or provider and queue work', function (): void {
        ($this->sharedPick)();
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Leagues/SharedRoster')->missing('refreshUrl')->has('teams', 1)
            ->where('rosterStats.groups.0.players.0.name', $this->shareSkater->full_name));
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'teams');
        Http::assertNothingSent();
        Queue::assertNotPushed(SyncFantraxLeagueJob::class);
        Queue::assertNotPushed(\App\Jobs\SyncFantraxDraftStateJob::class);
    });

    it('restricts the roster query to the shared team before loading any players', function (): void {
        $foreign = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'foreign-team', 'name' => 'Foreign Team']);
        ($this->sharedPlayer)(8800199, 'Foreign Roster Player', false, $foreign);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'select "id", "platform_team_id", "name", "extras" from "platform_teams"')) {
                $queries[] = $query;
            }
        });
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'teams')
            ->assertJsonPath('teams.0.id', 'team-1');
        expect($queries)->toHaveCount(1);
        expect($queries[0]->sql)->toContain('"platform_teams"."id" = ?');
        expect($queries[0]->bindings)->toContain($this->shareTeam->id);
        Http::assertNothingSent();
    });

    it('scopes cap adjustment JSON to the shared team as well as its page', function (): void {
        $this->sharePlatform->update(['settings' => ['cap_adjustments_by_team' => [
            'team-1' => [], 'foreign-team' => [['player_name' => 'Private Player']],
        ]]]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonMissingPath('capAdjustmentsByTeam.foreign-team');
    });

    it('loads scoring dictionary mappings once for a category collection', function (): void {
        $mapping = FantasyScoringCategoryMapping::create(['platform' => 'fantrax',
            'provider_label' => 'Shared Fixture Mapping', 'alignment_status' => 'direct',
            'formula' => 'g', 'required_schema_columns' => ['g']]);
        \App\Models\PlatformLeagueScoringCategory::where('platform_league_id', $this->sharePlatform->id)
            ->update(['dictionary_mapping_id' => $mapping->id]);
        $dictionaryQueries = 0;
        DB::listen(function ($query) use (&$dictionaryQueries): void {
            if (str_contains($query->sql, 'from "fantasy_scoring_category_mappings"')) {
                $dictionaryQueries++;
            }
        });
        $rows = app(\App\Services\PlatformLeagueScoringCategoryService::class)->payloadRows($this->sharePlatform);
        expect($rows)->toHaveCount(3);
        expect(array_column($rows, 'dictionary_provider_label'))->toBe(array_fill(0, 3, 'Shared Fixture Mapping'));
        expect($dictionaryQueries)->toBe(1);
    });

    it('can bound provider-stat reads to supplied canonical player IDs', function (): void {
        foreach ([$this->shareSkater, $this->shareGoalie] as $player) {
            \App\Models\PlatformLeaguePlayerStat::create(['platform_league_id' => $this->sharePlatform->id,
                'platform_team_id' => $this->shareTeam->id, 'player_id' => $player->id,
                'platform' => 'fantrax', 'provider_identity_key' => 'bounded-'.$player->id,
                'scope' => 'season', 'season' => '20262027', 'stats' => ['g' => 5], 'synced_at' => now()]);
        }
        $service = app(\App\Services\PlatformLeaguePlayerStatService::class);
        $bounded = $service->statsForLeagueByPlayerId($this->sharePlatform, playerIds: [$this->shareSkater->id]);
        expect(array_keys($bounded))->toBe([$this->shareSkater->id]);
        expect($service->statsForLeagueByPlayerId($this->sharePlatform))->toHaveCount(2);
        expect($service->statsForLeagueByPlayerId($this->sharePlatform, playerIds: []))->toBe([]);
    });


    it('creates encrypted short aliases and returns the compact URL from commissioner inventory', function (): void {
        $link = $this->publicLink->fresh();
        $shortcode = $link->encrypted_shortcode;
        expect($shortcode)->toMatch('/^[A-Za-z0-9]{12}$/');
        expect($link->shortcode_hash)->toBe(PlatformTeamRosterShareLink::hashToken($shortcode));
        expect($link->getRawOriginal('encrypted_shortcode'))->not->toBe($shortcode);
        $this->actingAs($this->shareManager)->getJson(route('community.leagues.teams.roster-share-links.index', [
            'c_id' => $this->shareCommunity->id, 'l_id' => $this->shareLeague->id, 'team' => $this->shareTeam->id,
        ]))->assertOk()->assertJsonPath('links.0.url', url('/public/r/'.$shortcode))
            ->assertJsonMissingPath('links.0.encrypted_shortcode')->assertJsonMissingPath('links.0.shortcode_hash');
        expect($link->fresh()->encrypted_shortcode)->toBe($shortcode);
    });

    it('serves the same saved roster and picks through short and existing long URLs', function (): void {
        ($this->sharedPick)();
        $link = $this->publicLink->fresh();
        $this->get(route('public.rosters.show', ['shortcode' => $link->encrypted_shortcode]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Leagues/SharedRoster')
                ->where('team.id', $this->shareTeam->id)->where('rosterStats.groups.0.players.0.id', $this->shareSkater->id));
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('team.id', $this->shareTeam->id)->where('rosterStats.groups.0.players.0.id', $this->shareSkater->id));
        $short = $this->getJson(route('public.rosters.players-payload', ['shortcode' => $link->encrypted_shortcode]))
            ->assertOk()->assertJsonPath('leagueStatsPayloadUrl', route('public.rosters.players-payload', ['shortcode' => $link->encrypted_shortcode]));
        $long = $this->getJson($this->publicStatsUrl)->assertOk();
        expect($short->json('teams'))->toBe($long->json('teams'));
        expect($short->json('ownedDraftPicks'))->toBe($long->json('ownedDraftPicks'));
        Http::assertNothingSent();
        Queue::assertNotPushed(SyncFantraxLeagueJob::class);
    });

    it('keeps the same validity rules for both roster URL formats', function (string $state): void {
        $shortcode = $this->publicLink->encrypted_shortcode;
        $this->publicLink->update(match ($state) {
            'expired' => ['expires_at' => now()->subMinute()],
            'revoked' => ['revoked_at' => now()],
            'private' => ['is_public' => false],
        });
        $this->get(route('public.rosters.show', ['shortcode' => $shortcode]))->assertNotFound();
        $this->getJson(route('public.rosters.players-payload', ['shortcode' => $shortcode]))->assertNotFound();
        $this->get($this->publicRosterUrl)->assertNotFound();
        $this->getJson($this->publicStatsUrl)->assertNotFound();
        Http::assertNothingSent();
    })->with(['expired', 'revoked', 'private']);

    it('does not resolve unknown malformed or differently cased shortcodes', function (): void {
        $this->publicLink->update(['shortcode_hash' => PlatformTeamRosterShareLink::hashToken('AbCd12345678'),
            'encrypted_shortcode' => 'AbCd12345678']);
        foreach (['AbCd12345679', 'abcd12345678', 'short', 'TooLong12345678', 'invalid-code'] as $code) {
            $this->get('/public/r/'.$code)->assertNotFound();
            $this->getJson('/public/r/'.$code.'/players-payload')->assertNotFound();
        }
        Http::assertNothingSent();
    });

    it('retains legacy tokens when assigning aliases to existing links in the migration', function (): void {
        $before = $this->publicLink->fresh()->getRawOriginal();
        $migration = require database_path('migrations/2026_12_23_000001_add_shortcodes_to_platform_team_roster_share_links.php');
        $migration->down();
        \Illuminate\Support\Str::createRandomStringsUsing(static fn (int $length): string => str_repeat('Z', $length));
        try {
            $migration->up();
        } finally {
            \Illuminate\Support\Str::createRandomStringsNormally();
        }
        $link = $this->publicLink->fresh();
        expect($link->encrypted_shortcode)->toBe('ZZZZZZZZZZZZ');
        foreach (['token_hash', 'encrypted_token', 'is_public', 'expires_at', 'revoked_at', 'created_at', 'updated_at'] as $key) {
            expect($link->getRawOriginal($key))->toBe($before[$key]);
        }
        $this->get($this->publicRosterUrl)->assertOk();
        $this->get($link->publicUrl())->assertOk();
    });

    it('retries shortcode allocation when an existing alias is generated', function (): void {
        $this->publicLink->update(['shortcode_hash' => PlatformTeamRosterShareLink::hashToken('AAAAAAAAAAAA'),
            'encrypted_shortcode' => 'AAAAAAAAAAAA']);
        $candidates = ['AAAAAAAAAAAA', 'BBBBBBBBBBBB'];
        \Illuminate\Support\Str::createRandomStringsUsing(function (int $length) use (&$candidates): string {
            expect($length)->toBe(12);
            return array_shift($candidates);
        });
        try {
            expect(PlatformTeamRosterShareLink::newShortcode())->toBe('BBBBBBBBBBBB');
            expect($candidates)->toBe([]);
        } finally {
            \Illuminate\Support\Str::createRandomStringsNormally();
        }
    });

    it('bounds repeated shortcode collisions instead of looping indefinitely', function (): void {
        $this->publicLink->update(['shortcode_hash' => PlatformTeamRosterShareLink::hashToken('AAAAAAAAAAAA'),
            'encrypted_shortcode' => 'AAAAAAAAAAAA']);
        $attempts = 0;
        \Illuminate\Support\Str::createRandomStringsUsing(function (int $length) use (&$attempts): string {
            $attempts++;
            return str_repeat('A', $length);
        });
        try {
            expect(fn () => PlatformTeamRosterShareLink::newShortcode())->toThrow(RuntimeException::class);
            expect($attempts)->toBe(8);
        } finally {
            \Illuminate\Support\Str::createRandomStringsNormally();
        }
    });

    it('shares access counters across short and long aliases without creating a second share record', function (): void {
        $count = PlatformTeamRosterShareLink::count();
        $this->get($this->publicLink->publicUrl())->assertOk();
        $this->get($this->publicRosterUrl)->assertOk();
        expect($this->publicLink->fresh()->access_count)->toBe(2);
        expect(PlatformTeamRosterShareLink::count())->toBe($count);
    });

    it('can still copy a legacy link without regenerating its token when no alias exists', function (): void {
        $token = $this->publicLink->encrypted_token;
        $this->publicLink->update(['shortcode_hash' => null, 'encrypted_shortcode' => null]);
        expect($this->publicLink->publicUrl())->toBe(route('shared.rosters.show', ['token' => $token]));
        $this->get($this->publicRosterUrl)->assertOk();
        expect($this->publicLink->fresh()->encrypted_token)->toBe($token);
    });

    it('refreshes a zero-pick shared team before rendering and persists its current roster and picks', function (): void {
        $owner = (string) $this->shareTeam->platform_team_id;
        ($this->fakeSharedRefresh)(['futureDraftPicks' => [
            ['year' => 2027, 'round' => 1, 'currentOwnerTeamId' => $owner, 'originalOwnerTeamId' => $owner],
        ]]);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('ownedDraftPicks', 1)->where('ownedDraftPicks.0.round', 1)->where('rosterRefreshError', null));
        expect(data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets.rows.0.provider_current_owner_team_id'))->toBe($owner);
        $this->assertDatabaseHas('platform_roster_memberships', [
            'platform_team_id' => $this->shareTeam->id, 'player_id' => $this->shareSkater->id,
            'slot' => 'RES', 'status' => 'bench', 'ends_at' => null,
        ]);
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(1, 'ownedDraftPicks');
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            expect($request['apiKey'])->toBe('fixture-api-key');
        }
        Queue::assertNothingPushed();
    });

    it('refreshes missing picks through the shortcode page as well as the legacy route', function (): void {
        $owner = (string) $this->shareTeam->platform_team_id;
        ($this->fakeSharedRefresh)(['futureDraftPicks' => [
            ['year' => 2028, 'round' => 2, 'currentOwnerTeamId' => $owner, 'originalOwnerTeamId' => $owner],
        ]]);
        $this->get(route('public.rosters.show', ['shortcode' => $this->publicLink->encrypted_shortcode]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('ownedDraftPicks', 1));
        $this->get($this->publicRosterUrl)->assertOk();
        Http::assertSentCount(2);
    });

    it('preserves other teams roster and picks when a missing shared inventory is refreshed', function (): void {
        $other = PlatformTeam::create(['platform_league_id' => $this->sharePlatform->id,
            'platform_team_id' => 'untouched-team', 'name' => 'Other team', 'extras' => ['keep' => true]]);
        $otherPlayer = ($this->sharedPlayer)(8800999, 'Untouched Player', false, $other);
        $owner = (string) $this->shareTeam->platform_team_id;
        $otherPick = ['year' => 2027, 'round' => 3, 'provider_current_owner_team_id' => 'untouched-team',
            'provider_original_owner_team_id' => 'untouched-team'];
        $this->sharePlatform->update(['settings' => ['future_draft_assets' => ['provider' => 'fantrax', 'rows' => [$otherPick]]]]);
        ($this->fakeSharedRefresh)(['futureDraftPicks' => [
            ['year' => 2027, 'round' => 1, 'currentOwnerTeamId' => $owner, 'originalOwnerTeamId' => $owner],
            ['year' => 2027, 'round' => 9, 'currentOwnerTeamId' => 'untouched-team', 'originalOwnerTeamId' => 'untouched-team'],
        ]], [
            $owner => ['teamName' => $this->shareTeam->name, 'rosterItems' => [
                ['id' => 'provider-'.$this->shareSkater->nhl_id, 'position' => 'C', 'status' => 'ACTIVE'],
            ]],
            'untouched-team' => ['teamName' => 'Must not replace', 'rosterItems' => []],
        ]);
        $this->get($this->publicRosterUrl)->assertOk();
        expect($other->fresh()->name)->toBe('Other team')->and($other->fresh()->extras)->toBe(['keep' => true]);
        $this->assertDatabaseHas('platform_roster_memberships', ['platform_team_id' => $other->id,
            'player_id' => $otherPlayer->id, 'ends_at' => null]);
        $rows = data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets.rows');
        expect(collect($rows)->where('provider_current_owner_team_id', 'untouched-team')->values()->all())->toBe([$otherPick]);
    });

    it('keeps saved roster data and reports an error if the picks response is rejected', function (): void {
        ($this->fakeSharedRefresh)(['error' => ['message' => 'This API key cannot be used from this address.']]);
        $before = $this->sharePlatform->fresh()->settings;
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterRefreshError', 'Fantrax could not refresh this roster and draft picks. Showing saved data.')
            ->where('rosterStats.groups.0.players.0.id', $this->shareSkater->id));
        expect($this->sharePlatform->fresh()->settings)->toBe($before);
        $this->assertDatabaseHas('platform_roster_memberships', ['platform_team_id' => $this->shareTeam->id,
            'player_id' => $this->shareSkater->id, 'slot' => 'C', 'ends_at' => null]);
    });

    it('rejects malformed future inventories without partially updating the selected roster', function (): void {
        ($this->fakeSharedRefresh)(['futureDraftPicks' => [['year' => 2027]]]);
        $before = $this->sharePlatform->fresh()->settings;
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('rosterRefreshError', 'Fantrax could not refresh this roster and draft picks. Showing saved data.'));
        expect($this->sharePlatform->fresh()->settings)->toBe($before);
        $this->assertDatabaseHas('platform_roster_memberships', ['platform_team_id' => $this->shareTeam->id,
            'player_id' => $this->shareSkater->id, 'slot' => 'C', 'ends_at' => null]);
    });

    it('does not use a foreign team when the shared team is absent from Fantrax', function (): void {
        ($this->fakeSharedRefresh)(['futureDraftPicks' => []], ['another-team' => [
            'teamName' => 'Wrong team', 'rosterItems' => [],
        ]]);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('team.id', $this->shareTeam->id)->has('teams', 1)
            ->where('rosterRefreshError', 'Fantrax could not refresh this roster and draft picks. Showing saved data.'));
        expect(data_get($this->sharePlatform->fresh()->settings, 'future_draft_assets'))->toBeNull();
    });

    it('records a valid zero-pick observation and still refreshes roster metadata', function (): void {
        ($this->fakeSharedRefresh)(['futureDraftPicks' => []]);
        $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('ownedDraftPicks', 0)->where('rosterRefreshError', null));
        expect(data_get($this->sharePlatform->fresh()->settings,
            'future_draft_assets.team_checked_at.'.$this->shareTeam->platform_team_id))->not->toBeNull();
        $this->assertDatabaseHas('platform_roster_memberships', ['platform_team_id' => $this->shareTeam->id,
            'player_id' => $this->shareSkater->id, 'slot' => 'RES', 'ends_at' => null]);
    });

    it('keeps standalone shared JSON reads saved-only when no picks are present', function (): void {
        $this->getJson($this->publicStatsUrl)->assertOk()->assertJsonCount(0, 'ownedDraftPicks');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    });

    it('does not duplicate a shared refresh while another visitor holds the team lock', function (): void {
        $lock = \Illuminate\Support\Facades\Cache::store('database')->lock('shared-roster-refresh:'.$this->shareTeam->id, 45);
        expect($lock->get())->toBeTrue();
        try {
            $this->get($this->publicRosterUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('team.id', $this->shareTeam->id)->where('rosterRefreshError', null));
            Http::assertNothingSent();
            Queue::assertNothingPushed();
        } finally {
            $lock->release();
        }
    });

});


describe('public team interest and commissioner prospects', function (): void {
    beforeEach(function (): void {
        Carbon::setTestNow('2026-12-23 12:00:00 UTC');
        Queue::fake();
        Http::preventStrayRequests();
        [$this->gmCommissioner, $this->gmCommunity, $this->gmLeague, $this->gmPlatform, $this->gmTeam]
            = ($this->createRosterShareFixture)();
        $this->gmLink = PlatformTeamRosterShareLink::create([
            'league_id' => $this->gmLeague->id, 'platform_league_id' => $this->gmPlatform->id,
            'platform_team_id' => $this->gmTeam->id, 'created_by' => $this->gmCommissioner->id,
            'label' => 'Recruiting', 'token_hash' => hash('sha256', 'gm-interest-token'),
            'encrypted_token' => 'gm-interest-token', 'is_public' => true, 'expires_at' => now()->addDays(10),
        ]);
        $this->gmPlatform->update(['settings' => ['future_draft_assets' => ['provider' => 'fantrax', 'rows' => [[
            'year' => 2027, 'round' => 1, 'provider_current_owner_team_id' => $this->gmTeam->platform_team_id,
            'provider_original_owner_team_id' => $this->gmTeam->platform_team_id,
        ]]]]]);
        $this->gmApplicant = User::factory()->create(['name' => 'Applicant']);
        \App\Models\SocialAccount::create(['user_id' => $this->gmApplicant->id, 'provider' => 'discord',
            'provider_user_id' => 'candidate-'.$this->gmApplicant->id, 'nickname' => 'Discord Applicant',
            'name' => 'Applicant', 'avatar' => 'https://example.test/avatar.png']);
        $this->gmClaimUrl = route('public.rosters.interest', ['token' => $this->gmLink->encrypted_shortcode]);
        $this->gmIndexUrl = route('community.leagues.gm-interests.index', [
            'c_id' => $this->gmCommunity->id, 'l_id' => $this->gmLeague->id,
        ]);
        $this->gmUpdateUrl = fn ($interest) => route('community.leagues.gm-interests.update', [
            'c_id' => $this->gmCommunity->id, 'l_id' => $this->gmLeague->id, 'interest' => $interest->id,
        ]);
        $this->makeGmRequest = function () {
            $this->actingAs($this->gmApplicant)->postJson($this->gmClaimUrl, ['requested' => true])->assertOk()
                ->assertJsonPath('requested', true);
            return \App\Models\LeagueGmInterest::query()->sole();
        };
    });

    it('records authenticated Discord interest and reads Requested on the public page', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->assertDatabaseHas('league_gm_interests', ['id' => $interest->id, 'user_id' => $this->gmApplicant->id,
            'league_id' => $this->gmLeague->id, 'platform_team_id' => $this->gmTeam->id, 'withdrawn_at' => null]);
        $this->get($this->gmLink->publicUrl())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('claim.requested', true)->where('claim.url', $this->gmClaimUrl));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    });

    it('withdraws interest without deleting commissioner notes or assigning a team', function (): void {
        $interest = ($this->makeGmRequest)();
        $interest->update(['notes' => 'Private note']);
        $memberships = DB::table('platform_roster_memberships')->count();
        $this->postJson($this->gmClaimUrl, ['requested' => false])->assertOk()->assertJsonPath('requested', false);
        expect($interest->fresh()->withdrawn_at)->not->toBeNull();
        expect($interest->fresh()->notes)->toBe('Private note');
        expect(DB::table('platform_roster_memberships')->count())->toBe($memberships);
        $this->get($this->gmLink->publicUrl())->assertInertia(fn (Assert $page) => $page->where('claim.requested', false));
    });

    it('restores a withdrawn request without creating duplicate candidates', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->postJson($this->gmClaimUrl, ['requested' => false])->assertOk();
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk();
        expect(\App\Models\LeagueGmInterest::query()->count())->toBe(1);
        expect($interest->fresh()->withdrawn_at)->toBeNull();
    });

    it('treats duplicate desired-state submissions as idempotent', function (): void {
        $interest = ($this->makeGmRequest)();
        $interest->update(['status' => 'contacted']);
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk()->assertJsonPath('requested', true);
        expect(\App\Models\LeagueGmInterest::query()->count())->toBe(1);
        expect($interest->fresh()->status)->toBe('contacted');
    });

    it('shares interest state across legacy and shortcode links for the same team', function (): void {
        ($this->makeGmRequest)();
        $url = route('shared.rosters.interest', ['token' => $this->gmLink->encrypted_token]);
        $this->postJson($url, ['requested' => false])->assertOk()->assertJsonPath('requested', false);
        expect(\App\Models\LeagueGmInterest::query()->count())->toBe(1);
    });

    it('keeps another applicants public request state private', function (): void {
        ($this->makeGmRequest)();
        auth('web')->logout(); auth()->forgetGuards();
        $this->actingAs(User::factory()->create(['name' => 'Different visitor']));
        $this->get($this->gmLink->publicUrl())->assertInertia(fn (Assert $page) => $page
            ->where('claim.requested', false)->missing('claim.notes')->missing('claim.applicants'));
    });

    it('stores a guest Claim intent and returns the existing Discord sign-in URL', function (): void {
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk()->assertJsonPath('redirect', route('discord.redirect'))
            ->assertSessionHas('roster_claim.share_link_id', $this->gmLink->id)
            ->assertSessionHas('url.intended', $this->gmLink->publicUrl());
        $this->assertDatabaseCount('league_gm_interests', 0);
    });

    it('requires Discord authentication even for an existing non-Discord account', function (): void {
        $this->actingAs($this->gmCommissioner)->postJson($this->gmClaimUrl, ['requested' => true])->assertOk()
            ->assertJsonPath('redirect', route('discord.redirect'));
        $this->assertDatabaseCount('league_gm_interests', 0);
    });

    it('does not create a withdrawal record for an anonymous visitor', function (): void {
        $this->postJson($this->gmClaimUrl, ['requested' => false])->assertUnauthorized();
        $this->assertDatabaseCount('league_gm_interests', 0);
    });

    it('rejects invalid requested state and ignores attempted private-field writes', function (): void {
        $this->actingAs($this->gmApplicant)->postJson($this->gmClaimUrl, ['requested' => 'invalid'])->assertUnprocessable();
        $this->postJson($this->gmClaimUrl, ['requested' => true, 'status' => 'closed', 'notes' => 'Injected',
            'user_id' => $this->gmCommissioner->id])->assertOk();
        $row = \App\Models\LeagueGmInterest::query()->sole();
        expect($row->user_id)->toBe($this->gmApplicant->id)->and($row->status)->toBe('requested')->and($row->notes)->toBeNull();
    });

    it('blocks claim writes on expired revoked and private shares', function (string $state): void {
        $this->gmLink->update(match ($state) {
            'expired' => ['expires_at' => now()->subMinute()], 'revoked' => ['revoked_at' => now()],
            'private' => ['is_public' => false],
        });
        $this->actingAs($this->gmApplicant);
        foreach ([$this->gmClaimUrl, route('shared.rosters.interest', ['token' => $this->gmLink->encrypted_token])] as $url) {
            $this->postJson($url, ['requested' => true])->assertNotFound();
        }
        $this->assertDatabaseCount('league_gm_interests', 0);
    })->with(['expired', 'revoked', 'private']);

    it('blocks unknown share tokens before saving OAuth intent', function (): void {
        $this->postJson(route('public.rosters.interest', ['token' => 'Unknown12345']), ['requested' => true])
            ->assertNotFound()->assertSessionMissing('roster_claim');
    });

    it('lists Discord candidates and private tracking for an authorized commissioner', function (): void {
        ($this->makeGmRequest)();
        $this->actingAs($this->gmCommissioner)->getJson($this->gmIndexUrl)->assertOk()
            ->assertJsonPath('data.0.name', 'Discord Applicant')->assertJsonPath('data.0.team', $this->gmTeam->name)
            ->assertJsonPath('data.0.status', 'requested')->assertJsonPath('total', 1)
            ->assertJsonMissingPath('data.0.access_token')->assertJsonMissingPath('data.0.email');
    });

    it('allows commissioner status and notes changes without altering applicant intent', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->actingAs($this->gmCommissioner)->putJson(($this->gmUpdateUrl)($interest), ['status' => 'waitlisted', 'notes' => 'Contact next week'])
            ->assertOk()->assertJsonPath('saved', true);
        $this->assertDatabaseHas('league_gm_interests', ['id' => $interest->id, 'status' => 'waitlisted',
            'notes' => 'Contact next week', 'managed_by' => $this->gmCommissioner->id, 'withdrawn_at' => null]);
        $this->getJson($this->gmIndexUrl)->assertJsonPath('data.0.notes', 'Contact next week');
        $this->actingAs($this->gmApplicant)->get($this->gmLink->publicUrl())->assertInertia(fn (Assert $page) => $page
            ->where('claim.requested', true)->missing('claim.notes'));
    });

    it('rejects unsupported commissioner statuses and oversized notes', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->actingAs($this->gmCommissioner)->putJson(($this->gmUpdateUrl)($interest), ['status' => 'owner'])->assertUnprocessable();
        $this->putJson(($this->gmUpdateUrl)($interest), ['status' => 'requested', 'notes' => str_repeat('x', 5001)])->assertUnprocessable();
        expect($interest->fresh()->status)->toBe('requested');
    });

    it('denies guest access to commissioner inventory and updates', function (): void {
        $interest = ($this->makeGmRequest)(); auth('web')->logout(); auth()->forgetGuards();
        $this->getJson($this->gmIndexUrl)->assertUnauthorized();
        $this->putJson(($this->gmUpdateUrl)($interest), ['status' => 'closed'])->assertUnauthorized();
    });

    it('denies nonmember applicants access to commissioner inventory and updates', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->getJson($this->gmIndexUrl)->assertNotFound();
        $this->putJson(($this->gmUpdateUrl)($interest), ['status' => 'closed'])->assertNotFound();
    });

    it('denies community members without commissioner rights', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->gmCommunity->users()->attach($this->gmApplicant->id);
        $this->getJson($this->gmIndexUrl)->assertForbidden();
        $this->putJson(($this->gmUpdateUrl)($interest), ['status' => 'closed'])->assertForbidden();
    });

    it('does not allow another community commissioner to view or update these candidates', function (): void {
        $interest = ($this->makeGmRequest)();
        $other = User::factory()->create();
        $otherCommunity = Organization::create(['name' => 'Other recruiting community', 'slug' => 'other-recruiting', 'settings' => ['commissioner_tools' => true]]);
        $otherCommunity->users()->attach($other->id);
        $otherLeague = League::create(['name' => 'Other recruiting league', 'sport' => 'hockey']);
        $otherCommunity->leagues()->attach($otherLeague->id);
        LeagueUserRole::create(['league_id' => $otherLeague->id, 'user_id' => $other->id, 'role' => 'commissioner']);
        $this->actingAs($other)->getJson($this->gmIndexUrl)->assertNotFound();
        $this->putJson(($this->gmUpdateUrl)($interest), ['status' => 'closed'])->assertNotFound();
    });

    it('filters withdrawn requests separately without losing their tracking history', function (): void {
        $interest = ($this->makeGmRequest)();
        $this->postJson($this->gmClaimUrl, ['requested' => false])->assertOk();
        $this->actingAs($this->gmCommissioner)->getJson($this->gmIndexUrl)->assertJsonCount(0, 'data');
        $this->getJson($this->gmIndexUrl.'?status=withdrawn')->assertJsonPath('data.0.id', $interest->id);
    });

    it('consumes pending OAuth intent once and rechecks share validity', function (): void {
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk();
        $this->gmLink->update(['revoked_at' => now()]);
        $service = app(\App\Services\LeagueGmInterestService::class);
        $service->completePending(request(), $this->gmApplicant);
        $this->assertDatabaseCount('league_gm_interests', 0);
        expect(session()->has('roster_claim'))->toBeFalse();
    });

    it('finishes the original Claim after Discord OAuth without requiring another click', function (): void {
        config(['services.discord.diq_guild_id' => '']);
        $account = $this->gmApplicant->socialAccounts()->where('provider', 'discord')->firstOrFail();
        $oauth = (new \Laravel\Socialite\Two\User())->map(['id' => $account->provider_user_id,
            'nickname' => 'Discord Applicant', 'name' => 'Applicant', 'email' => $this->gmApplicant->email, 'avatar' => null]);
        $oauth->token = 'test-token';
        $driver = \Mockery::mock();
        $driver->shouldReceive('redirectUrl')->andReturnSelf();
        $driver->shouldReceive('stateless')->andReturnSelf();
        $driver->shouldReceive('user')->andReturn($oauth);
        \Laravel\Socialite\Facades\Socialite::shouldReceive('driver')->with('discord')->andReturn($driver);
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk();
        $this->get(route('discord.callback'))->assertRedirect($this->gmLink->publicUrl());
        $this->assertDatabaseHas('league_gm_interests', ['user_id' => $this->gmApplicant->id,
            'platform_team_id' => $this->gmTeam->id, 'withdrawn_at' => null]);
        $this->get($this->gmLink->publicUrl())->assertInertia(fn (Assert $page) => $page->where('claim.requested', true));
    });
    it('blocks updating an interest from a different league even for a valid commissioner', function (): void {
        $otherLeague = League::create(['name' => 'Other interest scope', 'sport' => 'hockey']);
        $interest = \App\Models\LeagueGmInterest::create(['league_id' => $otherLeague->id,
            'platform_team_id' => $this->gmTeam->id, 'user_id' => $this->gmApplicant->id, 'requested_at' => now()]);
        $this->actingAs($this->gmCommissioner)->putJson(($this->gmUpdateUrl)($interest), ['status' => 'closed'])->assertNotFound();
        $this->getJson($this->gmIndexUrl)->assertJsonCount(0, 'data');
    });

    it('ignores expired OAuth intent and consumes it without creating interest', function (): void {
        $this->postJson($this->gmClaimUrl, ['requested' => true])->assertOk();
        session()->put('roster_claim', ['share_link_id' => $this->gmLink->id, 'expires_at' => now()->subMinute()->timestamp]);
        app(\App\Services\LeagueGmInterestService::class)->completePending(request(), $this->gmApplicant);
        $this->assertDatabaseCount('league_gm_interests', 0);
        expect(session()->has('roster_claim'))->toBeFalse();
    });

    it('paginates prospective GMs and rejects unknown filter statuses', function (): void {
        foreach (range(1, 26) as $number) {
            $user = User::factory()->create(['name' => 'Candidate '.$number]);
            \App\Models\LeagueGmInterest::create(['league_id' => $this->gmLeague->id,
                'platform_team_id' => $this->gmTeam->id, 'user_id' => $user->id, 'requested_at' => now()]);
        }
        $this->actingAs($this->gmCommissioner)->getJson($this->gmIndexUrl)->assertJsonCount(25, 'data')
            ->assertJsonPath('total', 26)->assertJsonPath('last_page', 2);
        $this->getJson($this->gmIndexUrl.'?page=2')->assertJsonCount(1, 'data');
        $this->getJson($this->gmIndexUrl.'?status=owner')->assertUnprocessable();
    });

    it('deduplicates separate share links for the same applicant league and team', function (): void {
        ($this->makeGmRequest)();
        $second = PlatformTeamRosterShareLink::create(['league_id' => $this->gmLeague->id,
            'platform_league_id' => $this->gmPlatform->id, 'platform_team_id' => $this->gmTeam->id,
            'token_hash' => hash('sha256', 'second-interest-link'), 'encrypted_token' => 'second-interest-link',
            'label' => 'Second share', 'is_public' => true, 'expires_at' => now()->addDays(2)]);
        $this->postJson(route('public.rosters.interest', ['token' => $second->encrypted_shortcode]), ['requested' => true])->assertOk();
        $this->assertDatabaseCount('league_gm_interests', 1);
        $this->get($second->publicUrl())->assertInertia(fn (Assert $page) => $page->where('claim.requested', true));
    });

    it('marks applicant-specific public pages private and noncacheable', function (): void {
        ($this->makeGmRequest)();
        $response = $this->get($this->gmLink->publicUrl())->assertOk();
        expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    });

    it('continues guest Claim from the legacy share URL through Discord sign-in', function (): void {
        $this->postJson(route('shared.rosters.interest', ['token' => $this->gmLink->encrypted_token]), ['requested' => true])
            ->assertOk()->assertJsonPath('redirect', route('discord.redirect'))
            ->assertSessionHas('roster_claim.share_link_id', $this->gmLink->id);
        $this->assertDatabaseCount('league_gm_interests', 0);
    });

});
