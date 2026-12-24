<?php

declare(strict_types=1);

use App\Jobs\RunCommunityRecruitingAction;
use App\Models\CommunityRecruitingAction;
use App\Models\CommunityWaitlistEntry;
use App\Models\CommunityWaitlistLink;
use App\Models\DiscordServer;
use App\Models\League;
use App\Models\LeagueGmInterest;
use App\Models\Organization;
use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\Role;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\CommunityRecruiting;
use App\Services\CommunityRecruitingDiscord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->recruitingCommunity = function (bool $manager = true): array {
        $user = User::factory()->create();
        $org = Organization::create(['name' => 'Recruiting '.$user->id, 'slug' => 'recruiting-'.$user->id,
            'settings' => ['commissioner_tools' => true], 'owner_user_id' => $user->id]);
        $user->organizations()->attach($org->id);
        if ($manager) {
            $role = Role::firstOrCreate(['slug' => 'recruiting-manager'], ['name' => 'Recruiting manager', 'level' => 10]);
            $user->roles()->attach($role->id, ['organization_id' => $org->id]);
        }
        $server = DiscordServer::create(['organization_id' => $org->id, 'discord_guild_id' => '123456789012'.str_pad((string) $org->id, 6, '0', STR_PAD_LEFT), 'discord_guild_name' => 'Guild']);

        return [$user, $org, $server];
    };
    $this->recruitingUuid = function (int $number = 1): string {
        return '11111111-1111-4111-8111-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT);
    };
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 12:00:00 UTC'));
    fake()->seed(740);
    Queue::fake(); Http::preventStrayRequests(); $this->withoutVite();
    config(['apiurls.discord-bot.key' => 'fixture-bot-token', 'services.discord.bot_api_secret' => 'fixture-api-secret']);
    [$this->manager, $this->community, $this->server] = ($this->recruitingCommunity)();
    $this->applicant = User::factory()->create(['name' => 'Applicant']);
    $this->discordId = '234567890123456789';
    SocialAccount::create(['user_id' => $this->applicant->id, 'provider' => 'discord', 'provider_user_id' => $this->discordId, 'nickname' => 'Candidate']);
    $this->league = League::create(['name' => 'League A', 'sport' => 'hockey']);
    $this->community->leagues()->attach($this->league->id);
    $this->platform = PlatformLeague::create(['name' => 'Provider', 'platform' => 'fantrax', 'platform_league_id' => 'fixture-league', 'sport' => 'hockey']);
    $this->league->platformLeagues()->attach($this->platform->id, ['status' => 'active', 'linked_at' => now()]);
    $this->team = PlatformTeam::create(['platform_league_id' => $this->platform->id, 'platform_team_id' => 'fixture-team', 'name' => 'Anaheim']);
    $this->entry = CommunityWaitlistEntry::create(['organization_id' => $this->community->id, 'user_id' => $this->applicant->id,
        'discord_user_id' => $this->discordId, 'display_name' => 'Candidate', 'joined_at' => now()]);
    $this->index = route('community.waitlist.index', $this->community);
    $this->update = route('community.waitlist.update', [$this->community, $this->entry]);
    $this->actions = route('community.waitlist.action', [$this->community, $this->entry]);
    $this->vacancy = route('community.vacancies.update', [$this->community, $this->league->id, $this->team]);
    $this->availableRoles = [['id' => '345678901234567890', 'name' => 'Waitlist', 'managed' => false]];
    $this->remoteRoles = []; $this->memberMissing = false; $this->dmBlocked = false; $this->kickOnly = false;
    Http::fake(function ($request) {
        $url = $request->url();
        if (str_contains($url, '/members/') && str_contains($url, '/roles/')) return Http::response([], 204);
        if (str_contains($url, '/members/')) return $this->kickOnly
            ? Http::response([], 204)
            : Http::response(['roles' => $this->remoteRoles, 'user' => ['id' => $this->discordId, 'username' => 'Candidate']], $this->memberMissing ? 404 : 200);
        if (str_ends_with($url, '/roles')) return Http::response($request->method() === 'POST' ? ['id' => '345678901234567890', 'name' => 'Waitlist'] : $this->availableRoles);
        if (str_ends_with($url, '/users/@me/channels')) return Http::response(['id' => '456789012345678901'], $this->dmBlocked ? 403 : 200);
        if ($request->method() === 'GET' && str_ends_with($url, '/channels/456789012345678901')) return Http::response(['id' => '456789012345678901', 'type' => 1]);
        if (str_ends_with($url, '/messages')) return Http::response(['id' => '567890123456789012']);
        throw new RuntimeException('Unexpected external request in recruiting test.');
    });
    $this->command = fn ($command = 'waitlist', $number = 1) => ['command' => $command, 'guild_id' => $this->server->discord_guild_id,
        'discord_user_id' => $this->discordId, 'request_id' => ($this->recruitingUuid)($number)];
});

it('lists a community pool without making remote calls on read', function (): void {
    $this->actingAs($this->manager)->getJson($this->index)->assertOk()->assertJsonPath('data.0.name', 'Candidate')->assertJsonPath('total', 1);
    Http::assertNothingSent(); Queue::assertNothingPushed();
});
it('denies guests access to private pool reads writes and explicit actions', function (): void {
    $this->getJson($this->index)->assertUnauthorized();
    $this->putJson($this->update, ['status' => 'closed'])->assertUnauthorized();
    $this->postJson($this->actions, ['kind' => 'leave', 'request_id' => ($this->recruitingUuid)()])->assertUnauthorized();
});
it('denies ordinary community members manager-only candidate operations', function (): void {
    $this->applicant->organizations()->attach($this->community->id);
    $this->actingAs($this->applicant)->getJson($this->index)->assertForbidden();
    $this->putJson($this->update, ['status' => 'closed'])->assertForbidden();
    $this->postJson($this->actions, ['kind' => 'leave', 'request_id' => ($this->recruitingUuid)()])->assertForbidden();
});
it('denies other community managers access to candidate records', function (): void {
    [$other] = ($this->recruitingCommunity)();
    $this->actingAs($other)->getJson($this->index)->assertForbidden();
    $this->putJson($this->update, ['status' => 'closed'])->assertForbidden();
});
it('saves manager tracking and reads it back without changing membership', function (): void {
    $this->actingAs($this->manager)->putJson($this->update, ['status' => 'contacted', 'notes' => 'Interview booked'])->assertOk();
    $this->assertDatabaseHas('community_waitlist_entries', ['id' => $this->entry->id, 'status' => 'contacted', 'notes' => 'Interview booked', 'left_at' => null]);
    $this->getJson($this->index)->assertJsonPath('data.0.notes', 'Interview booked');
});
it('supports bounded sorting and rejects arbitrary SQL sort expressions', function (): void {
    $this->actingAs($this->manager)->getJson($this->index.'?sort=display_name&direction=asc')->assertOk();
    $this->getJson($this->index.'?sort=notes desc')->assertUnprocessable();
});
it('removes only waitlist membership while retaining notes and specific team requests', function (): void {
    $interest = LeagueGmInterest::create(['league_id' => $this->league->id, 'platform_team_id' => $this->team->id, 'user_id' => $this->applicant->id, 'requested_at' => now()]);
    $this->entry->update(['notes' => 'Keep this history']);
    $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'leave', 'request_id' => ($this->recruitingUuid)()])->assertAccepted();
    expect($this->entry->fresh()->left_at)->not->toBeNull(); expect($interest->fresh()->withdrawn_at)->toBeNull();
    expect($this->entry->fresh()->notes)->toBe('Keep this history');
    $this->getJson($this->index)->assertJsonCount(0, 'data'); $this->getJson($this->index.'?status=left')->assertJsonCount(1, 'data');
    Http::assertNothingSent(); Queue::assertPushed(RunCommunityRecruitingAction::class);
});
it('restores a candidate without assigning any league or team access', function (): void {
    $this->entry->update(['left_at' => now()]);
    $before = DB::table('organization_user')->count();
    $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'join', 'request_id' => ($this->recruitingUuid)()])->assertAccepted();
    expect($this->entry->fresh()->left_at)->toBeNull(); expect(DB::table('organization_user')->count())->toBe($before);
});
it('synchronizes only the dedicated Waitlist role', function (): void {
    $result = app(CommunityRecruiting::class)->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)());
    (new RunCommunityRecruitingAction($result['action']->id))->handle(app(CommunityRecruitingDiscord::class));
    expect($result['action']->fresh()->status)->toBe('succeeded');
    Http::assertSent(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/roles/345678901234567890'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && ! str_contains($request->url(), '/roles/'));
});
it('rejects bot API requests without the existing internal secret', function (): void {
    $this->postJson(route('discord.recruiting.command'), ($this->command)())->assertUnauthorized(); Http::assertNothingSent();
});
it('rejects commands from unconnected guilds', function (): void {
    $payload = ($this->command)(); $payload['guild_id'] = '999999999999999999';
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), $payload)->assertConflict();
    Http::assertNothingSent();
});
it('rejects commands for users not in the connected server', function (): void {
    $this->memberMissing = true;
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), ($this->command)())->assertForbidden();
});
it('allows a Discord member with no DIQ account to join the same pool', function (): void {
    $this->entry->delete(); SocialAccount::where('user_id', $this->applicant->id)->delete();
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), ($this->command)())->assertAccepted();
    $this->assertDatabaseHas('community_waitlist_entries', ['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId, 'user_id' => null, 'left_at' => null]);
});
it('deduplicates a repeated slash interaction without toggling membership twice', function (): void {
    $this->entry->update(['left_at' => now()]);
    $payload = ($this->command)();
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), $payload)->assertAccepted();
    $this->postJson(route('discord.recruiting.command'), $payload)->assertOk();
    expect(CommunityRecruitingAction::count())->toBe(1); expect($this->entry->fresh()->left_at)->toBeNull();
});
it('scopes bot polling to the command user and guild', function (): void {
    $result = app(CommunityRecruiting::class)->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)());
    $url = route('discord.recruiting.status', $result['action']);
    $identity = '?guild_id='.$this->server->discord_guild_id.'&discord_user_id='.$this->discordId;
    $this->getJson($url.$identity)->assertUnauthorized();
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->getJson($url.$identity)->assertOk()->assertJsonPath('id', $result['action']->id);
    $this->getJson($url.'?guild_id='.$this->server->discord_guild_id.'&discord_user_id=999999999999999999')->assertNotFound();
    [, , $otherServer] = ($this->recruitingCommunity)();
    $this->getJson($url.'?guild_id='.$otherServer->discord_guild_id.'&discord_user_id='.$this->discordId)->assertNotFound();
});
it('stores manual vacancy choices and exposes them without reading Fantrax', function (): void {
    $this->actingAs($this->manager)->putJson($this->vacancy, ['is_vacant' => true])->assertOk()->assertJsonPath('is_vacant', true);
    $this->assertDatabaseHas('community_team_vacancies', ['organization_id' => $this->community->id, 'platform_team_id' => $this->team->id, 'is_vacant' => true]);
    $this->getJson(route('community.vacancies.index', $this->community))->assertJsonPath('data.0.team', 'Anaheim'); Http::assertNothingSent();
});
it('hides a team when the manager marks it Taken again', function (): void {
    $this->actingAs($this->manager)->putJson($this->vacancy, ['is_vacant' => true])->assertOk();
    $this->putJson($this->vacancy, ['is_vacant' => false])->assertOk();
    $this->getJson(route('community.vacancies.index', $this->community))->assertJsonCount(0, 'data');
});
it('denies nonmanagers vacancy writes while allowing community members to read availability', function (): void {
    $url = route('community.vacancies.index', $this->community);
    $this->getJson($url)->assertUnauthorized();
    [$foreign] = ($this->recruitingCommunity)();
    $this->actingAs($foreign)->getJson($url)->assertForbidden();
    $this->applicant->organizations()->attach($this->community->id);
    $this->actingAs($this->applicant)->putJson($this->vacancy, ['is_vacant' => true])->assertForbidden();
    $this->getJson(route('community.vacancies.index', $this->community))->assertOk();
});
it('rejects vacancy writes for a team outside the selected league', function (): void {
    $other = PlatformLeague::create(['name' => 'Other', 'platform' => 'fantrax', 'platform_league_id' => 'other-provider', 'sport' => 'hockey']);
    $team = PlatformTeam::create(['name' => 'Other team', 'platform_league_id' => $other->id, 'platform_team_id' => 'other-team']);
    $this->actingAs($this->manager)->putJson(route('community.vacancies.update', [$this->community, $this->league->id, $team]), ['is_vacant' => true])->assertNotFound();
});
it('does not infer any vacancies from existing ownership data', function (): void {
    $this->actingAs($this->manager)->getJson(route('community.vacancies.index', $this->community))->assertJsonCount(0, 'data');
    $this->assertDatabaseCount('community_team_vacancies', 0);
});
it('requires explicit typed confirmation for a selected server removal', function (): void {
    $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'kick', 'server_id' => $this->server->id, 'request_id' => ($this->recruitingUuid)()])->assertUnprocessable();
    $this->assertDatabaseCount('community_recruiting_actions', 0);
});
it('never admits a DM or server removal against another community server', function (string $kind): void {
    [, , $other] = ($this->recruitingCommunity)();
    $this->actingAs($this->manager)->postJson($this->actions, ['kind' => $kind, 'server_id' => $other->id, 'request_id' => ($this->recruitingUuid)(), 'message' => 'Hello', 'confirmation' => 'REMOVE'])->assertNotFound();
    Http::assertNothingSent();
})->with(['message', 'kick']);
it('removes only the explicitly selected server member and retains waitlist history', function (): void {
    $this->kickOnly = true;
    $response = $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'kick', 'server_id' => $this->server->id, 'request_id' => ($this->recruitingUuid)(), 'confirmation' => 'REMOVE'])->assertAccepted();
    (new RunCommunityRecruitingAction($response->json('id')))->handle(app(CommunityRecruitingDiscord::class));
    Http::assertSentCount(1); Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/members/'.$this->discordId));
    expect($this->entry->fresh()->left_at)->toBeNull();
});
it('confirms a manual DM only after a remote message ID is returned', function (): void {
    $response = $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'message', 'server_id' => $this->server->id, 'request_id' => ($this->recruitingUuid)(), 'message' => 'A team is available'])->assertAccepted();
    $action = CommunityRecruitingAction::findOrFail($response->json('id'));
    expect($action->status)->toBe('queued');
    (new RunCommunityRecruitingAction($action->id))->handle(app(CommunityRecruitingDiscord::class));
    expect($action->fresh()->status)->toBe('succeeded');
    $this->getJson(route('community.waitlist.status', [$this->community, $action]))->assertJsonPath('status', 'succeeded')->assertJsonMissingPath('payload')->assertJsonMissingPath('message');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/messages') && $request['allowed_mentions'] === ['parse' => []] && $request['enforce_nonce'] === true);
});
it('does not report blocked DMs as delivered or automatically resend them', function (): void {
    $this->dmBlocked = true;
    $response = $this->actingAs($this->manager)->postJson($this->actions, ['kind' => 'message', 'server_id' => $this->server->id, 'request_id' => ($this->recruitingUuid)(), 'message' => 'Hello'])->assertAccepted();
    $job = new RunCommunityRecruitingAction($response->json('id')); $job->handle(app(CommunityRecruitingDiscord::class));
    expect(CommunityRecruitingAction::find($response->json('id'))->status)->toBe('unknown');
    $count = count(Http::recorded()); $job->handle(app(CommunityRecruitingDiscord::class)); expect(count(Http::recorded()))->toBe($count);
});
it('sends vacancy messages only for the invoking servers community', function (): void {
    $this->actingAs($this->manager)->putJson($this->vacancy, ['is_vacant' => true])->assertOk();
    $response = $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), ($this->command)('vacancy'))->assertAccepted();
    $action = CommunityRecruitingAction::find($response->json('id'));
    expect(implode('', $action->payload['messages']))->toContain('Anaheim')->toContain('League A');
    expect($action->payload['server_id'])->toBe($this->server->id);
});
it('uses all message pages and preserves confirmation progress one page per delivery', function (): void {
    $action = app(CommunityRecruiting::class)->action($this->community->id, $this->discordId, 'vacancies', ['server_id' => $this->server->id, 'messages' => ['First', 'Second']], ($this->recruitingUuid)());
    (new RunCommunityRecruitingAction($action->id))->handle(app(CommunityRecruitingDiscord::class));
    expect($action->fresh()->status)->toBe('queued')->and($action->fresh()->result['cursor'])->toBe(1);
    (new RunCommunityRecruitingAction($action->id))->handle(app(CommunityRecruitingDiscord::class));
    expect($action->fresh()->status)->toBe('succeeded')->and($action->fresh()->result['cursor'])->toBe(2);
});
it('does not apply a superseded role change after newer membership intent', function (): void {
    $result = app(CommunityRecruiting::class)->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)());
    $this->entry->update(['left_at' => now()]);
    (new RunCommunityRecruitingAction($result['action']->id))->handle(app(CommunityRecruitingDiscord::class));
    Http::assertNothingSent(); expect($result['action']->fresh()->result['superseded'])->toBeTrue();
});
it('records unconfirmed worker termination explicitly', function (): void {
    $result = app(CommunityRecruiting::class)->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)());
    (new RunCommunityRecruitingAction($result['action']->id))->failed(new RuntimeException('Stopped'));
    expect($result['action']->fresh()->status)->toBe('unknown');
});
it('publishes a shareable general waitlist invitation only on explicit manager request', function (): void {
    $response = $this->actingAs($this->manager)->postJson(route('community.waitlist.link', $this->community))->assertOk();
    $link = CommunityWaitlistLink::where('organization_id', $this->community->id)->sole();
    expect($link->token_hash)->toBe(hash('sha256', $link->encrypted_token));
    $this->get($response->json('url'))->assertOk();
    Http::assertNothingSent();
});
it('joins the general community pool without selecting a team or joining a server', function (): void {
    $this->server->delete(); $this->entry->delete();
    $this->actingAs($this->manager)->postJson(route('community.waitlist.link', $this->community))->assertOk();
    $link = CommunityWaitlistLink::sole();
    $this->actingAs($this->applicant)->postJson(route('waitlist.join', ['token' => $link->encrypted_token]), ['joined' => true, 'request_id' => ($this->recruitingUuid)()])->assertOk()->assertJsonPath('joined', true);
    $this->assertDatabaseHas('community_waitlist_entries', ['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId, 'left_at' => null]);
    $this->assertDatabaseCount('league_gm_interests', 0); Queue::assertNothingPushed();
});
it('keeps disabled public invitations inaccessible for both reads and writes', function (): void {
    $this->actingAs($this->manager)->postJson(route('community.waitlist.link', $this->community));
    $link = CommunityWaitlistLink::sole(); $link->update(['enabled' => false]);
    $this->get(route('waitlist.show', ['token' => $link->encrypted_token]))->assertNotFound();
    $this->postJson(route('waitlist.join', ['token' => $link->encrypted_token]), ['joined' => true, 'request_id' => ($this->recruitingUuid)()])->assertNotFound();
});

it('toggles the actual Discord Waitlist role off while leaving GM roles alone', function (): void {
    $this->remoteRoles = ['345678901234567890', '678901234567890123'];
    $response = $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), ($this->command)())->assertAccepted();
    expect($this->entry->fresh()->left_at)->not->toBeNull();
    (new RunCommunityRecruitingAction($response->json('id')))->handle(app(CommunityRecruitingDiscord::class));
    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_ends_with($request->url(), '/roles/345678901234567890'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/roles/678901234567890123'));
});

it('requires manager authentication and scope on every recruiting control endpoint', function (string $endpoint): void {
    $action = CommunityRecruitingAction::create(['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId,
        'kind' => 'role', 'request_id' => ($this->recruitingUuid)(99), 'payload' => ['joined' => true, 'server_ids' => []]]);
    [$method, $url, $body] = match ($endpoint) {
        'index' => ['GET', $this->index, []],
        'update' => ['PUT', $this->update, ['status' => 'closed']],
        'action' => ['POST', $this->actions, ['kind' => 'leave', 'request_id' => ($this->recruitingUuid)(2)]],
        'status' => ['GET', route('community.waitlist.status', [$this->community, $action]), []],
        'link' => ['POST', route('community.waitlist.link', $this->community), []],
        'role' => ['POST', route('community.waitlist.role', [$this->community, $this->server]), ['create' => true]],
        'vacancy' => ['PUT', $this->vacancy, ['is_vacant' => true]],
    };
    $this->json($method, $url, $body)->assertUnauthorized();
    $this->applicant->organizations()->attach($this->community->id);
    $this->actingAs($this->applicant)->json($method, $url, $body)->assertForbidden();
    [$foreign] = ($this->recruitingCommunity)();
    $this->actingAs($foreign)->json($method, $url, $body)->assertForbidden();
    Http::assertNothingSent();
    $this->actingAs($this->manager)->json($method, $url, $body)->assertStatus($endpoint === 'action' ? 202 : 200);
})->with(['index', 'update', 'action', 'status', 'link', 'role', 'vacancy']);
it('never uses an arbitrary GM role as the Waitlist role', function (): void {
    $this->availableRoles = [['id' => '678901234567890123', 'name' => 'GM', 'managed' => false]];
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-api-secret')->postJson(route('discord.recruiting.command'), ($this->command)())->assertUnprocessable();
    Http::assertNotSent(fn ($request) => $request->method() === 'PUT' || $request->method() === 'DELETE');
});
it('creates a dedicated zero-permission Waitlist role only after an explicit manager action', function (): void {
    $this->availableRoles = [];
    $this->actingAs($this->manager)->postJson(route('community.waitlist.role', [$this->community, $this->server]), ['create' => true])
        ->assertOk()->assertJsonPath('role_id', '345678901234567890');
    expect(data_get($this->server->fresh()->meta, 'waitlist_role_id'))->toBe('345678901234567890');
    Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['name'] === 'Waitlist' && $request['permissions'] === '0');
});
it('does not expose another communitys entry action or server through bound IDs', function (): void {
    [$manager, $org] = ($this->recruitingCommunity)();
    $action = CommunityRecruitingAction::create(['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId,
        'kind' => 'role', 'request_id' => ($this->recruitingUuid)(98), 'payload' => ['joined' => true, 'server_ids' => []]]);
    $this->actingAs($manager)->putJson(route('community.waitlist.update', [$org, $this->entry]), ['status' => 'closed'])->assertNotFound();
    $this->getJson(route('community.waitlist.status', [$org, $action]))->assertNotFound();
    $this->postJson(route('community.waitlist.role', [$org, $this->server]), ['create' => true])->assertNotFound();
    $this->postJson(route('community.waitlist.action', [$org, $this->entry]), ['kind' => 'leave', 'request_id' => ($this->recruitingUuid)(97)])->assertNotFound();
    Http::assertNothingSent();
});
it('ignores expired general-waitlist OAuth intent without inventing a team request', function (): void {
    $this->actingAs($this->manager)->postJson(route('community.waitlist.link', $this->community));
    $link = CommunityWaitlistLink::sole(); auth('web')->logout(); auth()->forgetGuards();
    $this->postJson(route('waitlist.join', ['token' => $link->encrypted_token]), ['joined' => true, 'request_id' => ($this->recruitingUuid)()])
        ->assertOk()->assertJsonPath('redirect', route('discord.redirect'));
    $pending = session('community_waitlist_join'); $pending['expires_at'] = now()->subMinute()->timestamp; session()->put('community_waitlist_join', $pending);
    $this->entry->delete(); app(CommunityRecruiting::class)->completePending(request(), $this->applicant);
    $this->assertDatabaseCount('community_waitlist_entries', 0); $this->assertDatabaseCount('league_gm_interests', 0);
});
it('completes a valid general-waitlist OAuth intent once without adding access membership', function (): void {
    $this->actingAs($this->manager)->postJson(route('community.waitlist.link', $this->community));
    $link = CommunityWaitlistLink::sole(); auth('web')->logout(); auth()->forgetGuards(); $this->entry->delete();
    $this->postJson(route('waitlist.join', ['token' => $link->encrypted_token]), ['joined' => true, 'request_id' => ($this->recruitingUuid)()])->assertOk();
    $before = DB::table('organization_user')->count();
    app(CommunityRecruiting::class)->completePending(request(), $this->applicant);
    app(CommunityRecruiting::class)->completePending(request(), $this->applicant);
    $this->assertDatabaseCount('community_waitlist_entries', 1); expect(DB::table('organization_user')->count())->toBe($before);
});

it('does not replay an older membership request over newer intent', function (): void {
    $service = app(CommunityRecruiting::class);
    $first = $service->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)(71));
    $service->membership($this->community->id, $this->discordId, 'Candidate', false, ($this->recruitingUuid)(72));
    $replayed = $service->membership($this->community->id, $this->discordId, 'Candidate', true, ($this->recruitingUuid)(71));
    expect($replayed['action']->id)->toBe($first['action']->id);
    expect($replayed['entry']->left_at)->not->toBeNull();
    $this->assertDatabaseCount('community_recruiting_actions', 2);
    Http::assertNothingSent();
});

it('adds a positive roster Claim to the community pool and preserves it after team withdrawal', function (): void {
    $this->entry->delete();
    $link = \App\Models\PlatformTeamRosterShareLink::create([
        'organization_id' => $this->community->id, 'league_id' => $this->league->id,
        'platform_league_id' => $this->platform->id, 'platform_team_id' => $this->team->id,
        'created_by' => $this->manager->id, 'is_public' => true, 'label' => 'Recruiting fixture',
        'token_hash' => hash('sha256', 'fixture-recruiting-share'), 'encrypted_token' => 'fixture-recruiting-share',
        'expires_at' => now()->addDay(),
    ]);
    $url = route('public.rosters.interest', ['token' => $link->encrypted_shortcode]);
    $this->actingAs($this->applicant)->postJson($url, ['requested' => true])->assertOk();
    $this->assertDatabaseHas('community_waitlist_entries', ['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId, 'left_at' => null]);
    $this->actingAs($this->manager)->getJson($this->index)->assertJsonPath('data.0.interests.0.team', 'Anaheim');
    $this->actingAs($this->applicant)->postJson($url, ['requested' => false])->assertOk();
    $this->assertDatabaseHas('community_waitlist_entries', ['organization_id' => $this->community->id, 'discord_user_id' => $this->discordId, 'left_at' => null]);
    $this->actingAs($this->manager)->getJson($this->index)->assertJsonCount(0, 'data.0.interests');
    Http::assertNothingSent();
});
