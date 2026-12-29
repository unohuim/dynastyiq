<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AutomationBinding;
use App\Models\AutomationExecution;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/** Discord identity and live member evidence cannot grant DIQ administrative execution rights. */
class AutomationDiscordAccess
{
    /** Recheck configured scopes, current membership/roles, linked identity and guild pause state. */
    public function actor(AutomationBinding $binding, array $identity): User
    {
        abort_unless($binding->enabled && $binding->retired_at === null, 403, 'This Discord command is disabled.');
        abort_unless(in_array($identity['guild_id'], $binding->guild_ids, true), 403, 'This server is not permitted.');
        abort_unless($binding->channel_ids === [] || in_array($identity['channel_id'], $binding->channel_ids, true), 403, 'This channel is not permitted.');
        abort_unless(app(DiqBotManagement::class)->allowed($identity['guild_id'], 'commands'), 403, 'DIQ is paused for this server.');
        $member = app(CommunityRecruitingDiscord::class)->request('GET', '/guilds/'.$identity['guild_id'].'/members/'.$identity['discord_user_id'], allowMissing: true);
        abort_unless($member && ! ($member['user']['bot'] ?? false), 403, 'Current Discord membership is required.');
        abort_unless($binding->role_ids === [] || array_intersect($binding->role_ids, $member['roles'] ?? []), 403, 'This member lacks a permitted Discord role.');
        $social = SocialAccount::where('provider', 'discord')->where('provider_user_id', $identity['discord_user_id'])->first();
        abort_unless($social && $social->user, 403, 'Sign in to DIQ with this Discord account first.');
        Gate::forUser($social->user)->authorize('automation-commands-run');

        return $social->user;
    }

    /** Revoke queued work when its binding, member authority or guild policy has changed. */
    public function execution(AutomationExecution $execution): void
    {
        $binding = AutomationBinding::findOrFail($execution->identity['binding_id']);
        abort_unless($binding->command_id === $execution->command_id, 403);
        $actor = $this->actor($binding, $execution->identity);
        abort_unless($actor->id === $execution->actor_id, 403);
    }
}
