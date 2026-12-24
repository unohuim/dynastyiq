<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\RunCommunityRecruitingAction;
use App\Models\CommunityRecruitingAction;
use App\Models\CommunityWaitlistEntry;
use App\Models\CommunityWaitlistLink;
use App\Models\DiscordServer;
use App\Models\LeagueGmInterest;
use App\Models\Organization;
use App\Models\PlatformTeamRosterShareLink;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Community recruiting authority; waitlist membership never grants application or league access. */
final class CommunityRecruiting
{
    /** Enforce the existing community-management permission boundary. */
    public function manager(User $user, Organization $organization): bool
    {
        return $user->organizations()->where('organizations.id', $organization->id)->exists()
            && ($user->can('refresh-leagues') || $user->roles()->wherePivot('organization_id', $organization->id)->where('level', '>=', 10)->exists());
    }

    /** Resolve a guild unambiguously; a bot cannot select a different community through its body. */
    public function server(string $guildId): DiscordServer
    {
        $rows = DiscordServer::query()->where('discord_guild_id', $guildId)->get();
        abort_unless($rows->count() === 1, 409, 'This Discord server must be connected to exactly one DIQ community.');

        abort_unless(Organization::whereKey($rows->first()->organization_id)->exists(), 404);

        return $rows->first();
    }

    /** Create one deduplicated, bounded remote action with a safe desired-state snapshot. */
    public function action(int $orgId, string $discordId, string $kind, array $payload, string $requestId, ?int $entryId = null, ?int $actorId = null): CommunityRecruitingAction
    {
        $action = CommunityRecruitingAction::query()->firstOrCreate(['request_id' => $requestId], [
            'organization_id' => $orgId, 'discord_user_id' => $discordId, 'kind' => $kind, 'payload' => $payload,
            'entry_id' => $entryId, 'actor_id' => $actorId, 'status' => 'queued',
        ]);
        abort_unless((int) $action->organization_id === $orgId && $action->discord_user_id === $discordId
            && $action->kind === $kind && $action->payload === $payload, 409, 'This request ID was already used for a different action.');
        if ($action->wasRecentlyCreated && $kind === 'role' && ($payload['server_ids'] ?? []) === []) {
            $action->update(['status' => 'succeeded', 'result' => ['steps' => []]]);
        } elseif ($action->wasRecentlyCreated) {
            RunCommunityRecruitingAction::dispatch($action->id)->afterCommit();
        }

        return $action;
    }

    /** Save desired membership and queue role synchronization; team requests are left untouched. */
    public function membership(int $orgId, string $discordId, string $name, bool $joined, string $requestId, ?User $user = null, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($orgId, $discordId, $name, $joined, $requestId, $user, $actorId): array {
            $existing = CommunityRecruitingAction::where('request_id', $requestId)->first();
            if ($existing) {
                abort_unless((int) $existing->organization_id === $orgId && $existing->discord_user_id === $discordId
                    && $existing->kind === 'role' && data_get($existing->payload, 'joined') === $joined, 409);

                return ['entry' => CommunityWaitlistEntry::findOrFail($existing->entry_id), 'action' => $existing];
            }
            $entry = CommunityWaitlistEntry::query()->firstOrCreate(['organization_id' => $orgId, 'discord_user_id' => $discordId], [
                'user_id' => $user?->id, 'display_name' => $name, 'joined_at' => now(), 'left_at' => $joined ? null : now(),
            ]);
            $entry = CommunityWaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            $entry->fill(['display_name' => $name, 'user_id' => $user?->id ?? $entry->user_id]);
            if ($joined && $entry->left_at !== null) {
                $entry->fill(['joined_at' => now(), 'left_at' => null]);
            } elseif (! $joined && $entry->left_at === null) {
                $entry->left_at = now();
            }
            $entry->save();
            $servers = DiscordServer::query()->where('organization_id', $orgId)->orderBy('id')->pluck('id')->all();
            $action = $this->action($orgId, $discordId, 'role', ['joined' => $joined, 'server_ids' => $servers], $requestId, $entry->id, $actorId ?? $user?->id);

            return ['entry' => $entry, 'action' => $action];
        });
    }

    /** Add an explicit team applicant to the originating community pool, not its access membership. */
    public function fromInterest(PlatformTeamRosterShareLink $link, User $user): void
    {
        $orgId = $link->organization_id;
        if (! $orgId) {
            $ids = DB::table('organization_leagues')->where('league_id', $link->league_id)->pluck('organization_id')->unique();
            $orgId = $ids->count() === 1 ? $ids->first() : null;
        }
        $social = $user->socialAccounts()->where('provider', 'discord')->first();
        if (! $orgId || ! $social || ! Organization::whereKey($orgId)->exists()) {
            return;
        }
        $active = CommunityWaitlistEntry::query()->where('organization_id', $orgId)->where('discord_user_id', $social->provider_user_id)->whereNull('left_at')->first();
        if ($active && ! $active->user_id) {
            $active->update(['user_id' => $user->id, 'avatar' => $social->avatar]);
        }
        if (! $active) {
            $this->membership((int) $orgId, (string) $social->provider_user_id, $social->nickname ?: $user->name, true, (string) Str::uuid(), $user);
        }
    }

    /** Consume one explicit general-waitlist OAuth continuation. */
    public function completePending(Request $request, User $user): void
    {
        $pending = $request->session()->pull('community_waitlist_join');
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) < now()->timestamp) {
            return;
        }
        $link = CommunityWaitlistLink::where('enabled', true)->find($pending['link_id'] ?? null);
        $social = $user->socialAccounts()->where('provider', 'discord')->first();
        if ($link && $social && Organization::whereKey($link->organization_id)->exists()) {
            $this->membership($link->organization_id, $social->provider_user_id, $social->nickname ?: $user->name, true, $pending['request_id'], $user);
        }
    }

    /** Read only manually marked vacancies and already published, accessible roster links. */
    public function vacancies(int $orgId): array
    {
        $rows = DB::table('community_team_vacancies as v')->join('platform_teams as t', 't.id', '=', 'v.platform_team_id')
            ->join('leagues as l', 'l.id', '=', 'v.league_id')->join('organization_leagues as ol', function ($join): void {
                $join->on('ol.league_id', '=', 'v.league_id')->on('ol.organization_id', '=', 'v.organization_id');
            })->where('v.organization_id', $orgId)->where('v.is_vacant', true)
            ->orderBy('l.name')->orderBy('t.name')->get(['v.id', 'v.league_id', 't.id as team_id', 't.name as team', 'l.name as league']);
        $links = PlatformTeamRosterShareLink::query()->whereIn('platform_team_id', $rows->pluck('team_id'))
            ->whereIn('league_id', $rows->pluck('league_id'))->where('is_public', true)->whereNull('revoked_at')->where('expires_at', '>', now())
            ->orderByDesc('id')->get();

        return $rows->map(function ($row) use ($links, $orgId): array {
            $link = $links->first(fn ($link) => (int) $link->league_id === (int) $row->league_id
                && (int) $link->platform_team_id === (int) $row->team_id && (! $link->organization_id || (int) $link->organization_id === $orgId));

            return ['id' => $row->id, 'team' => $row->team, 'league' => $row->league, 'url' => $link?->publicUrl()];
        })->all();
    }

    /** Build Discord-sized vacancy pages without truncating or inventing unavailable roster links. */
    public function vacancyMessages(int $orgId): array
    {
        $pages = [];
        $page = 'Available teams';
        foreach ($this->vacancies($orgId) as $row) {
            $line = "\n\n".mb_substr(str_replace(['@', '*', '`'], '', $row['league'].' — '.$row['team']), 0, 200)
                ."\n".($row['url'] ?? 'Roster/Claim link not published yet.');
            if (strlen($page.$line) > 1900) {
                $pages[] = $page;
                $page = 'Available teams (continued)';
            }
            $page .= $line;
        }
        $pages[] = $page === 'Available teams' ? 'No teams are currently marked Vacant in this community.' : $page;

        return $pages;
    }
}
