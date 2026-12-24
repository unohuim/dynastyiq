<?php

declare(strict_types=1);

use App\Jobs\CheckDiqBotWorkerHealth;
use App\Models\DiqBot;
use App\Models\DiqBotConnection;
use App\Models\DiqBotControl;
use App\Models\DiqBotExchange;
use App\Models\DiscordServer;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use App\Services\CommunityRecruitingDiscord;
use App\Services\DiqBotHttpPolicy;
use App\Services\DiqBotManagement;
use App\Services\DiqBotProcessManager;
use App\Services\PlatformState;
use GuzzleHttp\Psr7\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-24 12:00:00 UTC'));
    fake()->seed(21);
    $this->withoutVite();
    Http::preventStrayRequests();
    Process::preventStrayProcesses();
    Queue::fake();
    $this->mock(PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    config(['services.discord.bot_api_secret' => 'fixture-secret', 'apiurls.discord-bot.key' => 'fixture-token']);
    $this->admin = User::factory()->create();
    $role = Role::create(['slug' => 'super-admin', 'name' => 'DIQ administrator', 'scope' => 'global', 'level' => 100]);
    $this->admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->member = User::factory()->create();
    $this->bot = DiqBot::where('key', 'diq')->firstOrFail();
    $this->connection = DiqBotConnection::create(['bot_id' => $this->bot->id, 'guild_id' => '123456789012345678', 'name' => 'Fixture guild']);
    $this->uuid = fn (int $id = 1): string => '11111111-1111-4111-8111-'.str_pad((string) $id, 12, '0', STR_PAD_LEFT);
    $this->control = fn (string $action = 'pause', int $id = 1): array => ['action' => $action, 'request_id' => ($this->uuid)($id)];
    $this->event = fn (array $extra = []): array => array_replace([
        'event_id' => 'message:123456789012345679', 'guild_id' => $this->connection->guild_id,
        'channel_id' => '234567890123456789', 'actor_id' => '345678901234567890', 'actor_name' => 'Candidate',
        'kind' => 'message', 'direction' => 'in', 'status' => 'received', 'content' => 'Hello DIQ',
    ], $extra);
});

it('denies guests on every admin read and control', function (string $method, string $path): void {
    $this->json($method, '/admin/automations'.$path)->assertUnauthorized();
})->with([['GET', ''], ['GET', '/overview'], ['GET', '/servers'], ['GET', '/exchanges'], ['GET', '/commands'], ['POST', '/process'], ['POST', '/worker-check'], ['POST', '/connections/1']]);

it('denies nonadmin users on every read and control', function (string $method, string $path): void {
    $this->actingAs($this->member)->json($method, '/admin/automations'.$path)->assertForbidden();
})->with([['GET', ''], ['GET', '/overview'], ['GET', '/servers'], ['GET', '/exchanges'], ['GET', '/commands'], ['POST', '/process'], ['POST', '/worker-check'], ['POST', '/connections/1']]);

it('does not grant global bot management to a community manager', function (): void {
    $org = Organization::create(['name' => 'Community', 'slug' => 'fixture-community']);
    $role = Role::create(['slug' => 'community-manager', 'name' => 'Org role', 'scope' => 'organization', 'level' => 100]);
    $this->member->roles()->attach($role->id, ['organization_id' => $org->id]);
    $this->actingAs($this->member)->getJson('/admin/automations/overview')->assertForbidden();
});

it('serves the standard Vue page without starting jobs or external calls', function (): void {
    $this->actingAs($this->admin)->get('/admin/automations')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Automations')->where('initial.status', 'unknown')->where('initial.control_available', false)->has('endpoints.process'));
    Queue::assertNothingPushed(); Http::assertNothingSent(); Process::assertNothingRan();
});

it('accepts heartbeat only with the configured bridge secret', function (string $path, string $method): void {
    $this->json($method, '/api/discord/bot/'.$path)->assertUnauthorized();
})->with([['heartbeat', 'POST'], ['exchanges', 'POST'], ['policy', 'GET']]);

it('stores heartbeat then exposes the same observed health through the admin read', function (): void {
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/api/discord/bot/heartbeat', [
        'ready' => true, 'uptime_seconds' => 65, 'latency_ms' => 20, 'bot_token_present' => true,
        'guilds' => [['id' => $this->connection->guild_id, 'name' => 'Observed guild', 'permissions' => ['manage_roles' => true]]],
        'commands' => ['waitlist'], 'pending_exchanges' => 0, 'dropped_exchanges' => 0,
    ])->assertOk();
    $this->assertDatabaseHas('diq_bot_connections', ['id' => $this->connection->id, 'name' => 'Observed guild', 'installed' => true]);
    $this->actingAs($this->admin)->getJson('/admin/automations/overview')->assertJsonPath('status', 'online')->assertJsonPath('runtime.uptime_seconds', 65);
});

it('uses one latest runtime snapshot instead of appending heartbeat history', function (): void {
    $body = ['ready' => true, 'uptime_seconds' => 1, 'bot_token_present' => true, 'guilds' => []];
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/api/discord/bot/heartbeat', $body)->assertOk();
    $this->postJson('/api/discord/bot/heartbeat', [...$body, 'uptime_seconds' => 31])->assertOk();
    $this->assertDatabaseCount('diq_bots', 1); $this->assertDatabaseCount('diq_bot_exchanges', 0);
    expect($this->bot->fresh()->runtime['uptime_seconds'])->toBe(31);
});

it('shows stale heartbeat as unknown rather than claiming the bot is offline', function (): void {
    $this->bot->update(['heartbeat_at' => now()->subMinutes(2), 'runtime' => ['ready' => true]]);
    $this->actingAs($this->admin)->getJson('/admin/automations/overview')->assertJsonPath('status', 'unknown');
});

it('persists pause without removing installation configuration or community ownership', function (): void {
    $this->connection->update(['installed' => true, 'features' => ['reports' => false]]);
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, ($this->control)())->assertJsonPath('status', 'succeeded');
    $this->assertDatabaseHas('diq_bot_connections', ['id' => $this->connection->id, 'state' => 'paused', 'installed' => true]);
    $this->getJson('/admin/automations/servers')->assertJsonPath('data.0.state', 'paused')->assertJsonPath('data.0.features.reports', false);
    Http::assertNothingSent();
});

it('returns authoritative paused policy without leaking transcripts or configuration', function (): void {
    $this->connection->update(['state' => 'paused']);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->getJson('/api/discord/bot/policy?guild_id='.$this->connection->guild_id.'&feature=roles')
        ->assertOk()->assertExactJson(['allowed' => false]);
});

it('does not unpause a connection when a heartbeat arrives', function (): void {
    $this->connection->update(['state' => 'paused']);
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/api/discord/bot/heartbeat', [
        'ready' => true, 'uptime_seconds' => 10, 'bot_token_present' => true,
        'guilds' => [['id' => $this->connection->guild_id, 'name' => 'Guild']],
    ])->assertOk();
    expect($this->connection->fresh()->state)->toBe('paused');
});

it('resumes only after Discord confirms that the bot is still installed', function (): void {
    $this->connection->update(['state' => 'paused']);
    Http::fake(['*discord.com/api/v10/guilds/*' => Http::response(['id' => $this->connection->guild_id])]);
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, ($this->control)('resume'))->assertJsonPath('status', 'succeeded');
    expect($this->connection->fresh()->state)->toBe('active');
});

it('retains a removed connection when reinstall is still needed', function (): void {
    $this->connection->update(['state' => 'removed']);
    Http::fake(['*discord.com/api/v10/guilds/*' => Http::response([], 404)]);
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, ($this->control)('resume'))->assertJsonPath('status', 'unknown');
    expect($this->connection->fresh()->state)->toBe('removed');
});

it('requires typed confirmation before removing the bot', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, ($this->control)('remove'))->assertUnprocessable();
    Http::assertNothingSent();
});

it('removes only the bot installation and preserves the operational record', function (): void {
    Http::fake(['*discord.com/api/v10/users/@me/guilds/*' => Http::response([], 204)]);
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, [...($this->control)('remove'), 'confirmation' => 'REMOVE'])->assertJsonPath('status', 'succeeded');
    $this->assertDatabaseHas('diq_bot_connections', ['id' => $this->connection->id, 'state' => 'removed', 'installed' => false]);
    Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/users/@me/guilds/'.$this->connection->guild_id));
});

it('saves feature switches and enforces them independently', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id,
        [...($this->control)('features'), 'features' => ['reports' => false, 'commands' => true]])->assertJsonPath('status', 'succeeded');
    $management = app(DiqBotManagement::class);
    expect($management->allowed($this->connection->guild_id, 'reports'))->toBeFalse();
    expect($management->allowed($this->connection->guild_id, 'commands'))->toBeTrue();
    $this->getJson('/admin/automations/servers')->assertJsonPath('data.0.features.reports', false);
});

it('deduplicates a repeated control without issuing another remote request', function (): void {
    Http::fake(['*discord.com/api/v10/users/@me/guilds/*' => Http::response([], 204)]);
    $url = '/admin/automations/connections/'.$this->connection->id;
    $body = [...($this->control)('remove'), 'confirmation' => 'REMOVE'];
    $this->actingAs($this->admin)->postJson($url, $body)->assertOk(); $this->postJson($url, $body)->assertOk();
    Http::assertSentCount(1); $this->assertDatabaseCount('diq_bot_controls', 1);
});

it('rejects reusing an ID for different settings', function (): void {
    $url = '/admin/automations/connections/'.$this->connection->id;
    $this->actingAs($this->admin)->postJson($url, [...($this->control)('features'), 'features' => ['reports' => false]])->assertOk();
    $this->postJson($url, [...($this->control)('features'), 'features' => ['reports' => true]])->assertConflict();
});

it('rejects a connection belonging to another bot identity', function (): void {
    $other = DiqBot::create(['key' => 'future', 'name' => 'Future', 'type' => 'discord']);
    $this->connection->update(['bot_id' => $other->id]);
    $this->actingAs($this->admin)->postJson('/admin/automations/connections/'.$this->connection->id, ($this->control)())->assertNotFound();
});

it('stores encrypted redacted messages then returns their safe content to the admin', function (): void {
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/api/discord/bot/exchanges', ($this->event)(['content' => 'Token=abcdef fixture-token']))->assertOk();
    expect(DB::table('diq_bot_exchanges')->value('content'))->not->toContain('abcdef');
    $this->actingAs($this->admin)->getJson('/admin/automations/exchanges')->assertJsonPath('data.0.content', 'Token=[redacted] [redacted]');
});

it('deduplicates telemetry without inflating conversation or usage totals', function (): void {
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/api/discord/bot/exchanges', ($this->event)())->assertOk();
    $this->postJson('/api/discord/bot/exchanges', ($this->event)())->assertOk();
    $this->assertDatabaseCount('diq_bot_exchanges', 1);
});

it('groups conversations and opens the selected thread in chronological order', function (): void {
    $service = app(DiqBotManagement::class);
    $one = $service->record(($this->event)());
    $service->record(($this->event)(['event_id' => 'message:second', 'direction' => 'out', 'status' => 'sent', 'content' => 'Reply']));
    $this->actingAs($this->admin)->getJson('/admin/automations/exchanges')->assertJsonCount(1, 'data');
    $this->getJson('/admin/automations/exchanges?conversation_key='.$one->conversation_key)->assertJsonCount(2, 'data')->assertJsonPath('data.0.content', 'Hello DIQ');
});

it('filters stored activity by actor command guild and date', function (): void {
    app(DiqBotManagement::class)->record(($this->event)(['command' => 'waitlist']));
    $this->actingAs($this->admin)->getJson('/admin/automations/exchanges?view=activity&q=waitlist&from=2026-12-24&to=2026-12-24')->assertJsonCount(1, 'data');
    $this->getJson('/admin/automations/exchanges?guild_id=999999999999999999')->assertJsonCount(0, 'data');
});

it('never grants telemetry credentials the ability to perform admin controls', function (): void {
    $this->withHeader('X-DIQ-Bot-Secret', 'fixture-secret')->postJson('/admin/automations/process', [...($this->control)('restart'), 'confirmation' => 'CONFIRM'])->assertUnauthorized();
    Process::assertNothingRan();
});

it('requires confirmation and refuses arbitrary process commands', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/process', ($this->control)('restart'))->assertUnprocessable();
    $this->postJson('/admin/automations/process', [...($this->control)('rm -rf /'), 'confirmation' => 'CONFIRM'])->assertUnprocessable();
    Process::assertNothingRan();
});

it('fails closed when process control is not configured on this host', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/process', [...($this->control)('restart'), 'confirmation' => 'CONFIRM'])->assertJsonPath('status', 'unknown');
    Process::assertNothingRan();
});

it('runs only the fixed PM2 bot target and never returns environment credentials', function (): void {
    config(['diq_bot.control_enabled' => true, 'diq_bot.control_host' => gethostname(), 'diq_bot.pm2_binary' => '/usr/bin/pm2']);
    Process::fake(['*' => Process::result(output: json_encode([['name' => 'diq-bot', 'pid' => 42, 'pm2_env' => ['status' => 'online', 'SECRET' => 'do-not-expose']]]))]);
    $this->actingAs($this->admin)->postJson('/admin/automations/process', [...($this->control)('restart'), 'confirmation' => 'CONFIRM'])
        ->assertJsonPath('status', 'succeeded')->assertDontSee('do-not-expose');
    Process::assertRan(fn ($p) => $p->command === ['/usr/bin/pm2', 'restart', 'diq-bot']);
});

it('rejects operating PM2 on a different host', function (): void {
    config(['diq_bot.control_enabled' => true, 'diq_bot.control_host' => 'another-host']);
    expect(app(DiqBotProcessManager::class)->available())->toBeFalse(); Process::assertNothingRan();
});

it('queues the explicit worker health probe without performing Discord work', function (): void {
    $this->actingAs($this->admin)->postJson('/admin/automations/worker-check')->assertAccepted();
    Queue::assertPushed(CheckDiqBotWorkerHealth::class); Http::assertNothingSent();
});

it('records only loaded worker credential presence and no secret values', function (): void {
    (new CheckDiqBotWorkerHealth())->handle();
    $this->actingAs($this->admin)->getJson('/admin/automations/overview')->assertJsonPath('worker_health.bot_token_present', true)
        ->assertDontSee('fixture-token')->assertDontSee('fixture-secret');
});

it('does not suppress an unrelated guild when one connection is paused', function (): void {
    $this->connection->update(['state' => 'paused']);
    expect(app(DiqBotManagement::class)->allowed('999999999999999999'))->toBeTrue();
});

it('blocks direct guild writes at the shared Laravel HTTP boundary', function (): void {
    $this->connection->update(['state' => 'paused']);
    $request = new HttpRequest('PUT', 'https://discord.com/api/v10/guilds/'.$this->connection->guild_id.'/members/345678901234567890/roles/456789012345678901', ['Authorization' => 'Bot fixture-token']);
    expect(fn () => app(DiqBotHttpPolicy::class)->check($request))->toThrow(\RuntimeException::class, 'DIQ is paused');
});

it('permits policy observations and explicit bot removal while paused', function (): void {
    $this->connection->update(['state' => 'paused']);
    $request = new HttpRequest('DELETE', 'https://discord.com/api/v10/users/@me/guilds/'.$this->connection->guild_id, ['Authorization' => 'Bot fixture-token']);
    expect(app(DiqBotHttpPolicy::class)->check($request))->toBe($request);
});

it('redacts webhook URLs and authorization values before storing an exchange', function (): void {
    $row = app(DiqBotManagement::class)->record(($this->event)(['content' => 'Bearer abc123 https://discord.com/api/webhooks/123/secret']));
    expect($row->content)->not->toContain('abc123')->not->toContain('/webhooks/123');
});

it('exposes stale controls as unknown instead of permanently running', function (): void {
    $row = DiqBotControl::create(['bot_id' => $this->bot->id, 'request_id' => ($this->uuid)(), 'action' => 'restart', 'status' => 'running']);
    $row->timestamps = false; $row->update(['updated_at' => now()->subMinutes(3)]);
    $this->actingAs($this->admin)->getJson('/admin/automations/overview')->assertJsonPath('latest_process_control.status', 'unknown');
});

it('provides registered command observations and counted usage without running commands', function (): void {
    $this->bot->update(['runtime' => ['commands' => ['waitlist']]]);
    app(DiqBotManagement::class)->record(($this->event)(['command' => 'waitlist', 'kind' => 'command']));
    $this->actingAs($this->admin)->getJson('/admin/automations/commands')->assertJsonPath('registered.0', 'waitlist')->assertJsonPath('usage.0.uses', 1);
    Process::assertNothingRan(); Http::assertNothingSent();
});


it('blocks a channel message after resolving its paused guild at the HTTP boundary', function (): void {
    $this->connection->update(['state' => 'paused']);
    Http::fake(['https://discord.com/api/v10/channels/234567890123456789' => Http::response(['guild_id' => $this->connection->guild_id])]);
    $request = new HttpRequest('POST', 'https://discord.com/api/v10/channels/234567890123456789/messages', ['Authorization' => 'Bot fixture-token']);
    expect(fn () => app(DiqBotHttpPolicy::class)->check($request))->toThrow(RuntimeException::class, 'paused');
    Http::assertSentCount(1);
});

it('fails closed when the channel guild cannot be verified', function (): void {
    Http::fake(['*' => Http::response([], 403)]);
    $request = new HttpRequest('POST', 'https://discord.com/api/v10/channels/234567890123456789/messages', ['Authorization' => 'Bot fixture-token']);
    expect(fn () => app(DiqBotHttpPolicy::class)->check($request))->toThrow(RuntimeException::class, 'verify this destination');
});

it('enforces the roles feature for Laravel role mutations', function (): void {
    $this->connection->update(['features' => ['roles' => false]]);
    $request = new HttpRequest('PUT', 'https://discord.com/api/v10/guilds/'.$this->connection->guild_id.'/members/345678901234567890/roles/456789012345678901', ['Authorization' => 'Bot fixture-token']);
    expect(fn () => app(DiqBotHttpPolicy::class)->check($request))->toThrow(RuntimeException::class, 'feature is disabled');
});

it('enforces the draft feature without leaking its internal routing header', function (): void {
    Http::fake(['*' => Http::response(['guild_id' => $this->connection->guild_id])]);
    $request = new HttpRequest('POST', 'https://discord.com/api/v10/channels/234567890123456789/messages', ['Authorization' => 'Bot fixture-token', 'X-DIQ-Bot-Feature' => 'drafts']);
    expect(app(DiqBotHttpPolicy::class)->check($request)->hasHeader('X-DIQ-Bot-Feature'))->toBeFalse();
    $this->connection->update(['features' => ['drafts' => false]]);
    expect(fn () => app(DiqBotHttpPolicy::class)->check($request))->toThrow(RuntimeException::class, 'feature is disabled');
});

it('does not replay a recruiting action when its server was paused before execution', function (): void {
    $org = Organization::create(['name' => 'Paused guild', 'slug' => 'paused-guild']);
    $server = DiscordServer::create(['organization_id' => $org->id, 'discord_guild_id' => $this->connection->guild_id, 'discord_guild_name' => 'Guild']);
    $action = \App\Models\CommunityRecruitingAction::create(['organization_id' => $org->id, 'discord_user_id' => '345678901234567890', 'request_id' => ($this->uuid)(), 'kind' => 'message', 'status' => 'queued', 'payload' => ['server_id' => $server->id, 'messages' => ['Hello']]]);
    $this->connection->update(['state' => 'paused']);
    (new \App\Jobs\RunCommunityRecruitingAction($action->id))->handle(app(CommunityRecruitingDiscord::class));
    expect($action->fresh()->status)->toBe('unknown');
    $this->connection->update(['state' => 'active']);
    (new \App\Jobs\RunCommunityRecruitingAction($action->id))->handle(app(CommunityRecruitingDiscord::class));
    Http::assertNothingSent();
});


it('supplies DIQ tab endpoints without reading bot observations on the admin page', function (): void {
    DB::enableQueryLog();
    $this->actingAs($this->admin)->get('/admin?tab=diq')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Admin/Dashboard')->where('diqEndpoints.overview', route('admin.automations.overview'))
        ->where('diqEndpoints.servers', route('admin.automations.servers'))->missing('initial'));
    expect(collect(DB::getQueryLog())->contains(fn (array $query): bool => str_contains($query['query'], 'diq_bot')))->toBeFalse();
    DB::disableQueryLog();
    Queue::assertNothingPushed(); Http::assertNothingSent(); Process::assertNothingRan();
});

it('omits DIQ configuration for an organization scoped administrator', function (): void {
    $org = Organization::create(['name' => 'Org admin', 'slug' => 'org-admin']);
    $role = Role::create(['slug' => 'org-admin', 'name' => 'Org admin', 'scope' => 'organization', 'level' => 100]);
    $this->member->roles()->attach($role->id, ['organization_id' => $org->id]);
    $this->actingAs($this->member)->get('/admin?tab=diq')->assertOk()->assertInertia(fn (Assert $page) => $page->where('diqEndpoints', null));
    $this->getJson('/admin/automations/overview')->assertForbidden();
});

it('denies guests the admin DIQ tab entry', function (): void {
    $this->getJson('/admin?tab=diq')->assertUnauthorized();
});

it('denies ordinary members the admin DIQ tab entry', function (): void {
    $this->actingAs($this->member)->getJson('/admin?tab=diq')->assertForbidden();
});

it('points DIQ navigation at the embedded admin tab', function (): void {
    $this->actingAs($this->admin)->get('/admin?tab=diq')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('shell.admin', fn ($links): bool => collect($links)->contains(fn ($link): bool => $link['label'] === 'DIQ'
            && $link['href'] === route('admin.dashboard', ['tab' => 'diq']) && $link['active'] === true)));
});

it('shares the same endpoints between the retained standalone page and admin tab', function (): void {
    $standalone = $this->actingAs($this->admin)->get('/admin/automations')->assertOk();
    $expected = $standalone->viewData('page')['props']['endpoints'];
    $this->get('/admin?tab=diq')->assertOk()->assertInertia(fn (Assert $page) => $page->where('diqEndpoints', $expected));
});
