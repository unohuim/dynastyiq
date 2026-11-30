<?php

declare(strict_types=1);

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
        ->assertSee('Team One')
        ->assertSee('Shared Roster');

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
        'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=refresh-logo-league' => Http::response([], 200),
        'https://fantrax.test/fxea/general/getTeamRosters?leagueId=refresh-logo-league' => Http::response([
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
        'https://fantrax.test/fxea/general/getLeagueInfo?leagueId=explicit-refresh-logo-league' => Http::response([], 200),
        'https://fantrax.test/fxea/general/getTeamRosters?leagueId=explicit-refresh-logo-league' => Http::response([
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

    expect(DB::table('league_user_teams')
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

    expect(DB::table('league_user_teams')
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
