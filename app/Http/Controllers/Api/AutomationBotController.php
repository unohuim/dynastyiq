<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AutomationBinding;
use App\Models\AutomationCommand;
use App\Services\AutomationControlCentre;
use App\Services\AutomationDiscordAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The internal bridge handles admission and registration metadata, never terminal code or output. */
class AutomationBotController extends Controller
{
    /** Existing bridge secret authenticates telemetry only; every run also checks the linked user. */
    private function authorizeBot(Request $request, AutomationControlCentre $centre): void
    {
        $secret = (string) config('services.discord.bot_api_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-DIQ-Bot-Secret')), 401);
        abort_unless($centre->available(), 503, 'The automation migration is required.');
    }

    /** Include owned retired IDs so the bot can remove only registrations created by this catalogue. */
    public function manifest(Request $request, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorizeBot($request, $centre);
        $rows = AutomationBinding::where(fn ($query) => $query->whereNull('retired_at')->orWhereNotNull('registered_id'))
            ->orderBy('id')->limit(100)->get()->map(function ($binding): array {
                $command = AutomationCommand::find($binding->command_id);

                return ['id' => $binding->id, 'name' => $binding->slash_name, 'registered_id' => $binding->registered_id,
                    'active' => $binding->enabled && $binding->retired_at === null && $command?->enabled,
                    'description' => 'Request a configured DIQ admin task'];
            });

        return response()->json(['commands' => $rows])->header('Cache-Control', 'private, no-store');
    }

    /** Save remote ownership without changing command scopes, terminal definitions or permissions. */
    public function registered(Request $request, AutomationBinding $binding, AutomationControlCentre $centre): JsonResponse
    {
        $this->authorizeBot($request, $centre);
        $data = $request->validate(['registered_id' => ['present', 'nullable', 'regex:/^\d{6,25}$/'],
            'error' => ['nullable', 'in:collision,registration_failed']]);
        $binding->update(['registered_id' => $data['registered_id'], 'registration_error' => $data['error'] ?? null]);

        return response()->json(['accepted' => true]);
    }

    /** Admit a single immutable, identity-bound execution and immediately acknowledge its status. */
    public function run(Request $request, AutomationControlCentre $centre, AutomationDiscordAccess $access): JsonResponse
    {
        $this->authorizeBot($request, $centre);
        $data = $request->validate(['name' => ['required', 'string', 'max:32'], 'guild_id' => ['required', 'regex:/^\d{6,25}$/'],
            'channel_id' => ['required', 'regex:/^\d{6,25}$/'], 'discord_user_id' => ['required', 'regex:/^\d{6,25}$/'],
            'inputs' => ['present', 'array'], 'request_id' => ['required', 'uuid']]);
        $binding = AutomationBinding::where('slash_name', $data['name'])->whereNull('retired_at')->firstOrFail();
        $identity = collect($data)->only(['guild_id', 'channel_id', 'discord_user_id'])->all();
        $actor = $access->actor($binding, $identity);
        $row = $centre->admit(
            AutomationCommand::findOrFail($binding->command_id),
            $actor,
            $data['inputs'],
            $data['request_id'],
            'discord',
            [...$identity, 'binding_id' => $binding->id]
        );

        return response()->json(['id' => $row->id, 'status' => $row->status], 202);
    }
}
