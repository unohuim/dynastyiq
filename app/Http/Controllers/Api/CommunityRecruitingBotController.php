<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\CommunityRecruitingController;
use App\Http\Controllers\Controller;
use App\Models\CommunityRecruitingAction;
use App\Models\CommunityWaitlistEntry;
use App\Models\SocialAccount;
use App\Services\CommunityRecruiting;
use App\Services\CommunityRecruitingDiscord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Authenticated bot commands; guild and actor identity are never selected by browser callers. */
final class CommunityRecruitingBotController extends Controller
{
    /** Require the existing internal bot credential, failing closed when absent. */
    private function authorizeBot(Request $request): void
    {
        $secret = (string) config('services.discord.bot_api_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-DIQ-Bot-Secret')), 401);
    }

    /** Admit exactly one command per Discord interaction ID-derived request UUID. */
    public function command(Request $request, CommunityRecruiting $recruiting, CommunityRecruitingDiscord $discord): JsonResponse
    {
        $this->authorizeBot($request);
        $data = $request->validate(['guild_id' => ['required', 'regex:/^\d{6,25}$/'], 'discord_user_id' => ['required', 'regex:/^\d{6,25}$/'],
            'command' => ['required', 'in:waitlist,vacancy'], 'request_id' => ['required', 'uuid']]);
        $server = $recruiting->server($data['guild_id']);
        abort_unless(app(\App\Services\DiqBotManagement::class)->allowed($server->discord_guild_id, 'recruiting'), 409, 'DIQ is paused or recruiting is disabled for this server.');
        $existing = CommunityRecruitingAction::where('request_id', $data['request_id'])->first();
        if ($existing) {
            abort_unless((int) $existing->organization_id === (int) $server->organization_id && $existing->discord_user_id === $data['discord_user_id']
                && $existing->kind === ($data['command'] === 'waitlist' ? 'role' : 'vacancies'), 409);

            return response()->json(app(CommunityRecruitingController::class)->actionPayload($existing));
        }
        try {
            $member = $discord->member($server, $data['discord_user_id']);
        } catch (\RuntimeException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }
        abort_unless($member !== null && ! ($member['user']['bot'] ?? false), 403, 'Use this command from your connected community server.');
        if ($data['command'] === 'waitlist') {
            try {
                $role = $discord->role($server);
            } catch (\RuntimeException $error) {
                return response()->json(['message' => $error->getMessage()], 422);
            }
            $joined = ! in_array($role, $member['roles'] ?? [], true);
            $social = SocialAccount::where('provider', 'discord')->where('provider_user_id', $data['discord_user_id'])->first();
            $name = $member['nick'] ?? $member['user']['global_name'] ?? $member['user']['username'] ?? 'Discord member';
            $result = $recruiting->membership($server->organization_id, $data['discord_user_id'], $name, $joined, $data['request_id'], $social?->user);
            $action = $result['action'];
        } else {
            $action = $recruiting->action($server->organization_id, $data['discord_user_id'], 'vacancies',
                ['server_id' => $server->id, 'messages' => $recruiting->vacancyMessages($server->organization_id)], $data['request_id']);
        }

        return response()->json(app(CommunityRecruitingController::class)->actionPayload($action), 202);
    }

    /** Poll only the requesting Discord user's action within the same connected community. */
    public function status(Request $request, CommunityRecruitingAction $action, CommunityRecruiting $recruiting): JsonResponse
    {
        $this->authorizeBot($request);
        $data = $request->validate(['guild_id' => ['required', 'regex:/^\d{6,25}$/'], 'discord_user_id' => ['required', 'regex:/^\d{6,25}$/']]);
        $server = $recruiting->server($data['guild_id']);
        abort_unless((int) $action->organization_id === (int) $server->organization_id && $action->discord_user_id === $data['discord_user_id'], 404);

        return response()->json(app(CommunityRecruitingController::class)->actionPayload($action));
    }
}
