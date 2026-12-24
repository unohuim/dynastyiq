<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DiqBotConnection;
use App\Services\DiqBotManagement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Internal authenticated observation boundary; bot clients never receive admin control credentials. */
class DiqBotTelemetryController extends Controller
{
    /** Reuse the existing bot bridge secret and fail closed when absent. */
    private function authorizeBot(Request $request, DiqBotManagement $management): void
    {
        $secret = (string) config('services.discord.bot_api_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-DIQ-Bot-Secret')), 401);
        abort_unless($management->available(), 503, 'DIQ bot management migration is required.');
    }

    /** Upsert the latest bounded snapshot, never one history row per heartbeat. */
    public function heartbeat(Request $request, DiqBotManagement $management): JsonResponse
    {
        $this->authorizeBot($request, $management);
        $data = $request->validate([
            'ready' => ['required', 'boolean'], 'uptime_seconds' => ['required', 'integer', 'min:0'],
            'latency_ms' => ['nullable', 'integer', 'min:0'], 'bot_token_present' => ['required', 'boolean'],
            'guilds' => ['present', 'array', 'max:100'], 'guilds.*.id' => ['required', 'regex:/^\d{6,25}$/'],
            'guilds.*.name' => ['required', 'string', 'max:200'], 'guilds.*.permissions' => ['nullable', 'array', 'max:16'],
            'guilds.*.permissions.*' => ['boolean'], 'guilds.*.installed' => ['sometimes', 'boolean'],
            'commands' => ['sometimes', 'array', 'max:100'], 'commands.*' => ['string', 'max:120'],
            'pending_exchanges' => ['sometimes', 'integer', 'min:0', 'max:500'], 'dropped_exchanges' => ['sometimes', 'integer', 'min:0'],
        ]);
        $bot = $management->bot();
        $bot->update(['heartbeat_at' => now(), 'runtime' => collect($data)->except('guilds')->all()]);
        foreach ($data['guilds'] as $guild) {
            $connection = DiqBotConnection::firstOrCreate(['bot_id' => $bot->id, 'guild_id' => $guild['id']], ['name' => $guild['name']]);
            // Heartbeats may observe installation; they never undo an administrator's pause/removal.
            $connection->update(['name' => $management->redact($guild['name']), 'installed' => $guild['installed'] ?? true, 'checked_at' => now(),
                'permissions' => collect($guild['permissions'] ?? [])->only(['manage_roles', 'send_messages', 'view_channel', 'kick_members'])->all()]);
        }

        return response()->json(['accepted' => true]);
    }

    /** Connection policy remains authoritative immediately before each supported bot action. */
    public function policy(Request $request, DiqBotManagement $management): JsonResponse
    {
        $this->authorizeBot($request, $management);
        $data = $request->validate(['guild_id' => ['required', 'regex:/^\d{6,25}$/'],
            'feature' => ['required', Rule::in(config('diq_bot.features'))]]);

        return response()->json(['allowed' => $management->allowed($data['guild_id'], $data['feature'])]);
    }

    /** Accept explicit interaction/message observations; drop unknown fields and redact on the server too. */
    public function exchange(Request $request, DiqBotManagement $management): JsonResponse
    {
        $this->authorizeBot($request, $management);
        $data = $request->validate([
            'event_id' => ['required', 'string', 'max:160'], 'guild_id' => ['nullable', 'regex:/^\d{6,25}$/'],
            'channel_id' => ['nullable', 'regex:/^\d{6,25}$/'], 'actor_id' => ['nullable', 'regex:/^\d{6,25}$/'],
            'actor_name' => ['nullable', 'string', 'max:128'], 'kind' => ['required', Rule::in(['command', 'message', 'reply', 'role', 'report', 'control'])],
            'direction' => ['required', Rule::in(['in', 'out', 'system'])],
            'status' => ['required', Rule::in(['received', 'sent', 'succeeded', 'failed', 'paused', 'unknown'])],
            'content' => ['present', 'string', 'max:12000'], 'command' => ['nullable', 'string', 'max:120'],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'], 'source' => ['nullable', 'string', 'max:48'],
        ]);
        $row = $management->record($data);

        return response()->json(['accepted' => true, 'id' => $row->id]);
    }
}
