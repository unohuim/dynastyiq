<?php

declare(strict_types=1);

use App\Models\CommunityNotificationConfig;
use App\Models\CommunityWebhookDestination;
use App\Models\DiscordServer;
use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** Deterministic community, manager and connected-server fixtures. */
function notificationCommunity(bool $manager = true): array
{
    $user = User::factory()->create();
    $organization = Organization::create([
        'name' => 'Community '.$user->id, 'slug' => 'notification-community-'.$user->id,
        'settings' => ['creator_tools' => true], 'owner_user_id' => $user->id,
    ]);
    $user->organizations()->attach($organization->id);
    if ($manager) {
        $role = Role::firstOrCreate(['slug' => 'notification-manager'], ['name' => 'Community Manager', 'level' => 10]);
        $user->roles()->attach($role->id, ['organization_id' => $organization->id]);
    }
    $server = DiscordServer::create([
        'organization_id' => $organization->id, 'discord_guild_id' => '123456789012345678', 'discord_guild_name' => 'Test Guild',
    ]);

    return [$user, $organization, $server];
}

/** Canonical bot-delivered configuration without any execution request. */
function notificationInput(DiscordServer $server, array $overrides = []): array
{
    return array_replace([
        'name' => 'Morning goals', 'report_key' => 'leaders.goals', 'time_window' => 'last_night',
        'aggregation' => 'totals', 'entity' => 'player', 'rookie_status' => 'all', 'position' => 'skater',
        'frequency' => 'daily', 'weekdays' => [], 'delivery_time' => '05:00', 'timezone' => 'America/Toronto',
        'delivery_method' => 'bot', 'discord_server_id' => $server->id, 'channel_id' => '234567890123456789',
    ], $overrides);
}

/** Save an owned row directly when testing read/update/delete boundaries. */
function savedNotification(Organization $organization, DiscordServer $server): CommunityNotificationConfig
{
    return CommunityNotificationConfig::create(notificationInput($server) + [
        'organization_id' => $organization->id, 'channel_name' => 'reports',
    ]);
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 12:00:00 UTC'));
    fake()->seed(740);
    config(['cache.default' => 'array', 'apiurls.discord-bot.key' => 'test-bot-token']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    Http::fake(['https://discord.com/api/v10/guilds/*/channels' => Http::response([
        ['id' => '234567890123456789', 'name' => 'reports', 'type' => 0],
        ['id' => '345678901234567890', 'name' => 'voice', 'type' => 2],
    ])]);
    [$this->manager, $this->community, $this->server] = notificationCommunity();
    $this->index = route('communities.notifications.index', $this->community);
    $this->store = route('communities.notifications.store', $this->community);
    $this->webhooks = route('communities.notifications.webhooks.store', $this->community);
    $this->channels = route('communities.notifications.channels', [$this->community, $this->server]);
});

it('blocks guest inventory reads', function (): void {
    $this->getJson($this->index)->assertUnauthorized();
});
it('blocks guest configuration creation', function (): void {
    $this->postJson($this->store, notificationInput($this->server))->assertUnauthorized();
});
it('blocks guest configuration updates', function (): void {
    $row = savedNotification($this->community, $this->server);
    $this->putJson(route('communities.notifications.update', [$this->community, $row]), [])->assertUnauthorized();
});
it('blocks guest configuration deletion', function (): void {
    $row = savedNotification($this->community, $this->server);
    $this->deleteJson(route('communities.notifications.destroy', [$this->community, $row]))->assertUnauthorized();
});
it('blocks guest inline webhook creation', function (): void {
    $this->postJson($this->webhooks, [])->assertUnauthorized();
});
it('blocks guest channel lookups', function (): void {
    $this->getJson($this->channels)->assertUnauthorized();
});
it('blocks inventory access from unrelated communities', function (): void {
    [$user] = notificationCommunity();
    $this->actingAs($user)->getJson($this->index)->assertForbidden();
});
it('allows a community member to view configurations without management controls', function (): void {
    [$user, $organization] = notificationCommunity(false);
    $this->actingAs($user)->getJson(route('communities.notifications.index', $organization))
        ->assertOk()->assertJsonPath('can_manage', false);
});
it('blocks member configuration creation', function (): void {
    [$user, $organization, $server] = notificationCommunity(false);
    $this->actingAs($user)->postJson(route('communities.notifications.store', $organization), notificationInput($server))->assertForbidden();
});
it('blocks member configuration updates', function (): void {
    [$user, $organization, $server] = notificationCommunity(false);
    $row = savedNotification($organization, $server);
    $this->actingAs($user)->putJson(route('communities.notifications.update', [$organization, $row]), notificationInput($server))->assertForbidden();
});
it('blocks member configuration deletion', function (): void {
    [$user, $organization, $server] = notificationCommunity(false);
    $row = savedNotification($organization, $server);
    $this->actingAs($user)->deleteJson(route('communities.notifications.destroy', [$organization, $row]))->assertForbidden();
});
it('blocks member inline webhook creation', function (): void {
    [$user, $organization] = notificationCommunity(false);
    $this->actingAs($user)->postJson(route('communities.notifications.webhooks.store', $organization), [])->assertForbidden();
});
it('blocks member channel lookups', function (): void {
    [$user, $organization, $server] = notificationCommunity(false);
    $this->actingAs($user)->getJson(route('communities.notifications.channels', [$organization, $server]))->assertForbidden();
});
it('round trips a manager configuration through persistence and inventory', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server))
        ->assertCreated()->assertJsonPath('notification.channel_name', 'reports');
    $this->assertDatabaseHas('community_notification_configs', ['organization_id' => $this->community->id, 'name' => 'Morning goals']);
    $this->getJson($this->index)->assertOk()->assertJsonPath('notifications.0.delivery_time', '05:00')
        ->assertJsonPath('notifications.0.timezone', 'America/Toronto')->assertJsonPath('can_manage', true);
    Bus::assertNothingDispatched();
    Http::assertSentCount(1);
});
it('keeps unrelated configurations out of inventory', function (): void {
    [, $organization, $server] = notificationCommunity();
    savedNotification($organization, $server);
    $this->actingAs($this->manager)->getJson($this->index)->assertOk()->assertJsonCount(0, 'notifications');
});
it('updates manager configurations without changing their community', function (): void {
    $row = savedNotification($this->community, $this->server);
    $this->actingAs($this->manager)->putJson(route('communities.notifications.update', [$this->community, $row]), notificationInput($this->server, ['name' => 'Updated', 'organization_id' => 999]))
        ->assertOk()->assertJsonPath('notification.name', 'Updated');
    expect($row->fresh()->organization_id)->toBe($this->community->id);
});
it('does not update another communitys configuration', function (): void {
    [, $organization, $server] = notificationCommunity();
    $row = savedNotification($organization, $server);
    $this->actingAs($this->manager)->putJson(route('communities.notifications.update', [$this->community, $row]), notificationInput($this->server))->assertNotFound();
});
it('deletes only the selected owned configuration', function (): void {
    $row = savedNotification($this->community, $this->server);
    $this->actingAs($this->manager)->deleteJson(route('communities.notifications.destroy', [$this->community, $row]))->assertOk();
    $this->assertDatabaseMissing('community_notification_configs', ['id' => $row->id]);
    Bus::assertNothingDispatched();
});
it('does not delete another communitys configuration', function (): void {
    [, $organization, $server] = notificationCommunity();
    $row = savedNotification($organization, $server);
    $this->actingAs($this->manager)->deleteJson(route('communities.notifications.destroy', [$this->community, $row]))->assertNotFound();
});
it('returns only existing text channels for an authorized server', function (): void {
    $this->actingAs($this->manager)->getJson($this->channels)->assertOk()->assertJsonCount(1, 'channels')
        ->assertJsonPath('channels.0.name', 'reports');
    Http::assertSent(fn ($request): bool => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bot test-bot-token'));
});
it('rejects channel discovery for a different communitys server', function (): void {
    [, , $server] = notificationCommunity();
    $this->actingAs($this->manager)->getJson(route('communities.notifications.channels', [$this->community, $server]))->assertNotFound();
    Http::assertNothingSent();
});
it('rejects a cross-community server in a configuration', function (): void {
    [, , $server] = notificationCommunity();
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($server))->assertUnprocessable()->assertJsonValidationErrors('discord_server_id');
});
it('rejects a channel absent from the selected server', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['channel_id' => '999999999999999999']))
        ->assertUnprocessable()->assertJsonValidationErrors('channel_id');
});
it('rejects unknown report keys without saving rows', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['report_key' => 'made_up']))
        ->assertUnprocessable()->assertJsonValidationErrors('report_key');
    expect(CommunityNotificationConfig::count())->toBe(0);
});
it('rejects an incompatible entity for a goalie report', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['report_key' => 'goalies.wins', 'entity' => 'line', 'position' => 'all']))
        ->assertUnprocessable()->assertJsonValidationErrors('entity');
});
it('rejects skater positions for goalie reports', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['report_key' => 'goalies.wins']))
        ->assertUnprocessable()->assertJsonValidationErrors('position');
});
it('requires rookie status on rookie reports', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['report_key' => 'rookies.goals']))
        ->assertUnprocessable()->assertJsonValidationErrors('rookie_status');
});
it('rejects per sixty on native percentage reports', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['report_key' => 'goalies.sv_pct', 'position' => 'G', 'aggregation' => 'per_60']))
        ->assertUnprocessable()->assertJsonValidationErrors('aggregation');
});
it('requires a bounded rolling day count', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['time_window' => 'rolling_days', 'rolling_days' => 0]))
        ->assertUnprocessable()->assertJsonValidationErrors('rolling_days');
});
it('requires a weekday for weekly schedules', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['frequency' => 'weekly']))
        ->assertUnprocessable()->assertJsonValidationErrors('weekdays');
});
it('stores weekly Sunday eleven pm configuration', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['frequency' => 'weekly', 'weekdays' => [0], 'delivery_time' => '23:00']))
        ->assertCreated()->assertJsonPath('notification.weekdays', [0])->assertJsonPath('notification.delivery_time', '23:00');
});
it('rejects repeated weekdays', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['frequency' => 'weekly', 'weekdays' => [0, 0]]))
        ->assertUnprocessable()->assertJsonValidationErrors('weekdays.0');
});
it('rejects invalid timezones and times', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['timezone' => 'Unknown/Place', 'delivery_time' => '25:99']))
        ->assertUnprocessable()->assertJsonValidationErrors(['timezone', 'delivery_time']);
});
it('encrypts an inline webhook URL and omits its token from responses', function (): void {
    $response = $this->actingAs($this->manager)->postJson($this->webhooks, [
        'name' => 'Discord reports', 'receiving_url' => 'https://example.test/private-token',
        'discord_server_id' => $this->server->id, 'channel_id' => '234567890123456789',
    ])->assertCreated()->assertJsonPath('webhook.receiving_host', 'example.test')->assertJsonMissingPath('webhook.receiving_url');
    $row = CommunityWebhookDestination::findOrFail($response->json('webhook.id'));
    expect($row->receiving_url)->toBe('https://example.test/private-token');
    expect(DB::table('community_webhook_destinations')->where('id', $row->id)->value('receiving_url'))->not->toContain('private-token');
    $this->getJson($this->index)->assertDontSee('private-token')->assertJsonMissingPath('webhooks.0.receiving_url');
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});
it('rejects non https webhook URLs', function (): void {
    $this->actingAs($this->manager)->postJson($this->webhooks, ['name' => 'Bad', 'receiving_url' => 'http://example.test/hook', 'discord_server_id' => $this->server->id, 'channel_id' => '234567890123456789'])
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_url');
});
it('rejects credentials or fragments in webhook URLs', function (): void {
    $this->actingAs($this->manager)->postJson($this->webhooks, ['name' => 'Bad', 'receiving_url' => 'https://user:secret@example.test/hook#fragment', 'discord_server_id' => $this->server->id, 'channel_id' => '234567890123456789'])
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_url');
});
it('ignores Discord metadata when creating a URL only webhook', function (): void {
    [, , $server] = notificationCommunity();
    $response = $this->actingAs($this->manager)->postJson($this->webhooks, ['name' => 'URL only', 'receiving_url' => 'https://example.test/hook', 'discord_server_id' => $server->id, 'channel_id' => '234567890123456789'])
        ->assertCreated();
    $destination = CommunityWebhookDestination::findOrFail($response->json('webhook.id'));
    expect($destination->discord_server_id)->toBeNull();
    expect($destination->channel_id)->toBeNull();
    Http::assertNothingSent();
});
it('saves owned webhook configurations and keeps reusable destinations on deletion', function (): void {
    $destination = CommunityWebhookDestination::create(['organization_id' => $this->community->id, 'name' => 'Reports', 'receiving_url' => 'https://example.test/hook', 'discord_server_id' => $this->server->id, 'channel_id' => '234567890123456789', 'channel_name' => 'reports']);
    $response = $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['delivery_method' => 'webhook', 'webhook_destination_id' => $destination->id]))
        ->assertCreated()->assertJsonPath('notification.webhook_name', 'Reports');
    $this->deleteJson($response->json('notification.delete_url'))->assertOk();
    expect($destination->fresh())->not->toBeNull();
});
it('rejects another communitys webhook destination', function (): void {
    [, $organization, $server] = notificationCommunity();
    $destination = CommunityWebhookDestination::create(['organization_id' => $organization->id, 'name' => 'Private', 'receiving_url' => 'https://example.test/hook', 'discord_server_id' => $server->id, 'channel_id' => '234567890123456789', 'channel_name' => 'reports']);
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['delivery_method' => 'webhook', 'webhook_destination_id' => $destination->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('webhook_destination_id');
});
it('clears legacy Discord fields when saving a webhook configuration', function (): void {
    $destination = CommunityWebhookDestination::create(['organization_id' => $this->community->id, 'name' => 'Reports', 'receiving_url' => 'https://example.test/hook', 'discord_server_id' => $this->server->id, 'channel_id' => '999999999999999999', 'channel_name' => 'other']);
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['delivery_method' => 'webhook', 'webhook_destination_id' => $destination->id]))
        ->assertCreated()->assertJsonPath('notification.discord_server_id', null)
        ->assertJsonPath('notification.channel_id', null)->assertJsonPath('notification.channel_name', null);
    Http::assertNothingSent();
});
it('removes stale webhook references when switching to bot delivery', function (): void {
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server, ['webhook_destination_id' => 999]))
        ->assertCreated()->assertJsonPath('notification.webhook_destination_id', null);
});
it('handles a failed channel read without creating configurations', function (): void {
    Http::fake(['https://discord.com/api/v10/guilds/*/channels' => Http::response([], 403)]);
    $this->actingAs($this->manager)->postJson($this->store, notificationInput($this->server))->assertStatus(503);
    expect(CommunityNotificationConfig::count())->toBe(0);
    Bus::assertNothingDispatched();
});
it('returns every configured report family and time window without running reports', function (): void {
    $this->actingAs($this->manager)->getJson($this->index)->assertOk()->assertJsonCount(33, 'catalog.reports')
        ->assertJsonStructure(['catalog' => ['windows' => ['last_night', 'season', 'month', 'rolling_days', 'week', 'rolling_7_days', 'last_5_games', 'last_10_games', 'last_20_games']]]);
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});
it('creates inline webhooks with name and URL alone', function (): void {
    config(['apiurls.discord-bot.key' => '']);
    $this->actingAs($this->manager)->postJson($this->webhooks, [
        'name' => 'Independent webhook', 'receiving_url' => 'https://example.test/hook',
    ])->assertCreated()->assertJsonMissingPath('webhook.channel_id');
    $destination = CommunityWebhookDestination::firstOrFail();
    expect($destination->channel_id)->toBeNull();
    expect($destination->channel_name)->toBeNull();
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});
it('saves webhook reports without a Discord connection or channel', function (): void {
    $destination = CommunityWebhookDestination::create(['organization_id' => $this->community->id, 'name' => 'Reports', 'receiving_url' => 'https://example.test/hook']);
    $input = notificationInput($this->server, ['delivery_method' => 'webhook', 'webhook_destination_id' => $destination->id]);
    unset($input['discord_server_id'], $input['channel_id']);
    $this->actingAs($this->manager)->postJson($this->store, $input)->assertCreated()
        ->assertJsonPath('notification.channel_id', null)->assertJsonPath('notification.webhook_name', 'Reports');
    Http::assertNothingSent();
    Bus::assertNothingDispatched();
});
it('continues requiring server and channel for bot delivery', function (): void {
    $input = notificationInput($this->server);
    unset($input['discord_server_id'], $input['channel_id']);
    $this->actingAs($this->manager)->postJson($this->store, $input)->assertUnprocessable()
        ->assertJsonValidationErrors(['discord_server_id', 'channel_id']);
    Http::assertNothingSent();
});
