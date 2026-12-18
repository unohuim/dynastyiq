<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommunityNotificationConfig;
use App\Models\CommunityNotificationDelivery;
use App\Models\CommunityWebhookDestination;
use App\Models\DiscordServer;
use App\Models\Organization;
use App\Services\CommunityNotificationCatalog;
use App\Services\CommunityNotificationSender;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Community-owned configuration and explicit manual send/status; saved schedules never admit work. */
class CommunityNotificationController extends Controller
{
    /** Return the selected community inventory, public catalog and safe destination options. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeScope($request, $organization, false);
        $this->requireStorage();
        $deliveryReady = Schema::hasTable('community_notification_deliveries');

        return response()->json([
            'notifications' => CommunityNotificationConfig::where('organization_id', $organization->id)
                ->with(['discordServer', 'webhookDestination'])->when($deliveryReady, fn ($q) => $q->with('latestDelivery'))->orderBy('name')->orderBy('id')->get()
                ->map(fn (CommunityNotificationConfig $row): array => $this->payload($row, $deliveryReady)),
            'webhooks' => CommunityWebhookDestination::where('organization_id', $organization->id)->orderBy('name')->get()
                ->map(fn (CommunityWebhookDestination $row): array => $this->webhookPayload($row)),
            'servers' => $organization->discordServers()->orderBy('discord_guild_name')->get()
                ->map(fn (DiscordServer $server): array => [
                    'id' => $server->id, 'name' => $server->discord_guild_name,
                    'channels_url' => route('communities.notifications.channels', [$organization, $server], false),
                ]),
            'catalog' => CommunityNotificationCatalog::payload(),
            'can_manage' => $this->canManage($request, $organization),
            'manual_delivery_ready' => $deliveryReady,
            'store_url' => route('communities.notifications.store', $organization, false),
            'webhook_store_url' => route('communities.notifications.webhooks.store', $organization, false),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Admit an explicit manager Send now request; no schedule or configuration save calls this. */
    public function send(Request $request, Organization $organization, CommunityNotificationConfig $notification, CommunityNotificationSender $sender): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        abort_unless((int) $notification->organization_id === (int) $organization->id, 404);
        abort_unless(Schema::hasTable('community_notification_deliveries'), 503, 'Manual notification delivery requires the pending migration.');
        $data = $request->validate(['request_id' => ['required', 'uuid']]);
        $row = $sender->enqueue($notification, $data['request_id']);

        return response()->json(['delivery' => $this->deliveryPayload($row->fresh())], 202);
    }

    /** Return safe durable status to the same community manager, including refresh recovery. */
    public function delivery(Request $request, Organization $organization, CommunityNotificationDelivery $delivery): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        abort_unless((int) $delivery->organization_id === (int) $organization->id, 404);

        return response()->json(['delivery' => $this->deliveryPayload($delivery)])->header('Cache-Control', 'no-store, private');
    }

    /** Persist a validated report definition without executing any work. */
    public function store(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        $this->requireStorage();
        $row = CommunityNotificationConfig::create($this->validated($request, $organization) + ['organization_id' => $organization->id]);

        return response()->json(['notification' => $this->payload($row)], 201);
    }

    /** Update only a configuration owned by this community. */
    public function update(Request $request, Organization $organization, CommunityNotificationConfig $notification): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        abort_unless((int) $notification->organization_id === (int) $organization->id, 404);
        $notification->update($this->validated($request, $organization));

        return response()->json(['notification' => $this->payload($notification->fresh())]);
    }

    /** Delete report configuration while retaining reusable community webhook destinations. */
    public function destroy(Request $request, Organization $organization, CommunityNotificationConfig $notification): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        abort_unless((int) $notification->organization_id === (int) $organization->id, 404);
        $notification->delete();

        return response()->json(['deleted' => true]);
    }

    /** Save an encrypted receiving URL; never contact the URL or create a remote Discord webhook. */
    public function storeWebhook(Request $request, Organization $organization): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        $this->requireStorage();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'receiving_url' => ['bail', 'required', 'string', 'max:2048', 'url:https', function (string $attribute, mixed $value, Closure $fail): void {
                $parts = parse_url((string) $value);
                if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                    $fail('Use an HTTPS receiving URL without embedded credentials or a fragment.');
                }
            }],
        ]);
        $row = CommunityWebhookDestination::create($data + ['organization_id' => $organization->id]);

        return response()->json(['webhook' => $this->webhookPayload($row)], 201)
            ->header('Cache-Control', 'no-store, private');
    }

    /** Read existing text channels only, using the application's existing Discord bot identity. */
    public function channels(Request $request, Organization $organization, DiscordServer $discordServer): JsonResponse
    {
        $this->authorizeScope($request, $organization);
        abort_unless((int) $discordServer->organization_id === (int) $organization->id, 404);

        return response()->json(['channels' => $this->channelOptions($discordServer)]);
    }

    /** @return array<string,mixed> Validate report/filter compatibility, recurrence and destination ownership. */
    private function validated(Request $request, Organization $organization): array
    {
        $key = $request->input('report_key');
        $report = is_string($key) ? (CommunityNotificationCatalog::reports()[$key] ?? []) : [];
        $player = $request->input('entity') === 'player';
        $data = $request->validate($this->destinationRules($organization) + [
            'name' => ['required', 'string', 'max:120'],
            'report_key' => ['required', 'string', Rule::in(array_keys(CommunityNotificationCatalog::reports()))],
            'time_window' => ['required', Rule::in(array_keys(CommunityNotificationCatalog::WINDOWS))],
            'rolling_days' => ['exclude_unless:time_window,rolling_days', 'required', 'integer', 'between:1,365'],
            'aggregation' => ['required', Rule::in($report['aggregations'] ?? [])],
            'entity' => ['required', Rule::in($report['entities'] ?? [])],
            'position' => ['required', Rule::in($player ? ($report['positions'] ?? []) : ['all'])],
            'rookie_status' => ['required', Rule::in(! $player ? ['all'] : (! empty($report['rookies']) ? ['rookie'] : array_keys(CommunityNotificationCatalog::ROOKIES)))],
            'frequency' => ['required', Rule::in(['daily', 'weekly'])],
            'weekdays' => ['exclude_unless:frequency,weekly', 'required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:0,6', 'distinct'],
            'delivery_time' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'max:80', 'timezone'],
            'delivery_method' => ['required', Rule::in(['bot', 'webhook'])],
            'webhook_destination_id' => [
                'exclude_unless:delivery_method,webhook', 'required', 'integer',
                Rule::exists('community_webhook_destinations', 'id')->where('organization_id', $organization->id),
            ],
        ]);
        $data['rolling_days'] = $data['rolling_days'] ?? null;
        $data['weekdays'] = array_values(array_map('intval', $data['weekdays'] ?? []));
        sort($data['weekdays']);
        $data['webhook_destination_id'] = $data['webhook_destination_id'] ?? null;

        if ($data['delivery_method'] === 'webhook') {
            $data['discord_server_id'] = null;
            $data['channel_id'] = null;
            $data['channel_name'] = null;
        } else {
            $data['channel_name'] = $this->channelName($organization, (int) $data['discord_server_id'], $data['channel_id']);
        }

        return $data;
    }

    /** @return array<string,mixed> Only bot delivery needs a community-owned server and channel. */
    private function destinationRules(Organization $organization): array
    {
        return [
            'discord_server_id' => ['exclude_unless:delivery_method,bot', 'required', 'integer', Rule::exists('discord_servers', 'id')->where('organization_id', $organization->id)],
            'channel_id' => ['exclude_unless:delivery_method,bot', 'required', 'string', 'regex:/^\d{6,25}$/'],
        ];
    }

    /** Resolve a channel name from scoped provider evidence, never from untrusted form labels. */
    private function channelName(Organization $organization, int $serverId, string $channelId): string
    {
        $server = $organization->discordServers()->findOrFail($serverId);
        $channel = collect($this->channelOptions($server))->firstWhere('id', $channelId);
        if ($channel === null) {
            throw ValidationException::withMessages(['channel_id' => 'Choose an available text channel in this Discord server.']);
        }

        return $channel['name'];
    }

    /** @return array<int,array{id:string,name:string}> Bounded provider read, cached for five minutes. */
    private function channelOptions(DiscordServer $server): array
    {
        $token = (string) config('apiurls.discord-bot.key');
        abort_if($token === '', 503, 'Discord channels are unavailable. The DIQ bot connection needs attention.');

        return Cache::remember('community-notification-channels:'.$server->id.':'.$server->discord_guild_id, 300, function () use ($server, $token): array {
            try {
                $response = Http::withToken($token, 'Bot')->acceptJson()->connectTimeout(3)->timeout(8)
                    ->get('https://discord.com/api/v10/guilds/'.$server->discord_guild_id.'/channels');
            } catch (Throwable) {
                abort(503, 'Discord channels could not be loaded. Try again.');
            }
            abort_unless($response->successful() && is_array($response->json()), 503, 'Discord channels could not be loaded. Check the bot connection and try again.');

            return collect($response->json())->filter(fn ($row): bool => is_array($row) && (int) ($row['type'] ?? -1) === 0)
                ->map(fn (array $row): array => ['id' => (string) ($row['id'] ?? ''), 'name' => (string) ($row['name'] ?? '')])
                ->filter(fn (array $row): bool => preg_match('/^\d{6,25}$/', $row['id']) === 1 && $row['name'] !== '')
                ->sortBy('name')->values()->all();
        });
    }

    /** Enforce membership on reads and the existing community-management rule on every write. */
    private function authorizeScope(Request $request, Organization $organization, bool $manage = true): void
    {
        abort_unless($organization->settings !== null && $request->user()?->organizations()->where('organizations.id', $organization->id)->exists(), 403);
        abort_if($manage && ! $this->canManage($request, $organization), 403);
    }

    /** Match the workspace management permission without trusting a browser-provided flag. */
    private function canManage(Request $request, Organization $organization): bool
    {
        return (int) $request->user()->roles()->wherePivot('organization_id', $organization->id)->max('level') >= 10
            || $request->user()->can('refresh-leagues');
    }

    /** A missing migration must not break unrelated community tabs. */
    private function requireStorage(): void
    {
        abort_unless(Schema::hasTable('community_notification_configs') && Schema::hasTable('community_webhook_destinations'), 503, 'Notification configuration storage is unavailable. Ask an administrator to apply the pending migrations.');
    }

    /** @return array<string,mixed> Public configuration without provider or webhook credentials. */
    private function payload(CommunityNotificationConfig $row, ?bool $deliveryReady = null): array
    {
        $row->loadMissing(['discordServer', 'webhookDestination']);
        $deliveryReady ??= Schema::hasTable('community_notification_deliveries');
        $latest = $deliveryReady ? $row->loadMissing('latestDelivery')->latestDelivery : null;

        return $row->only([
            'id', 'name', 'report_key', 'time_window', 'rolling_days', 'aggregation', 'entity', 'rookie_status', 'position',
            'frequency', 'weekdays', 'delivery_time', 'timezone', 'delivery_method', 'discord_server_id', 'channel_id',
            'channel_name', 'webhook_destination_id',
        ]) + [
            'server_name' => $row->discordServer?->discord_guild_name,
            'webhook_name' => $row->webhookDestination?->name,
            'updated_at' => $row->updated_at?->toIso8601String(),
            'update_url' => route('communities.notifications.update', [$row->organization_id, $row], false),
            'delete_url' => route('communities.notifications.destroy', [$row->organization_id, $row], false),
            'send_url' => route('communities.notifications.send', [$row->organization_id, $row], false),
            'latest_delivery' => $latest ? $this->deliveryPayload($latest) : null,
        ];
    }

    /** @return array<string,mixed> No configuration snapshot, receiving URL or generated body is exposed. */
    private function deliveryPayload(CommunityNotificationDelivery $row): array
    {
        app(CommunityNotificationSender::class)->expire($row);

        return [
            'id' => $row->id, 'status' => $row->status, 'error' => $row->last_error,
            'sent_at' => $row->sent_at?->toIso8601String(), 'updated_at' => $row->updated_at?->toIso8601String(),
            'status_url' => route('communities.notifications.delivery', [$row->organization_id, $row], false),
        ];
    }

    /** @return array<string,mixed> Receiving URLs remain write-only, including webhook tokens in their paths. */
    private function webhookPayload(CommunityWebhookDestination $row): array
    {
        return $row->only(['id', 'name']) + [
            'receiving_host' => parse_url($row->receiving_url, PHP_URL_HOST),
        ];
    }
}
