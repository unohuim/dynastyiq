<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CommunityRecruitingAction;
use App\Models\CommunityWaitlistEntry;
use App\Models\CommunityWaitlistLink;
use App\Models\DiscordServer;
use App\Models\LeagueGmInterest;
use App\Models\Organization;
use App\Models\PlatformTeam;
use App\Services\CommunityRecruiting;
use App\Services\CommunityRecruitingDiscord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Organization-scoped recruiting controls; explicit remote actions are queued, never performed on reads. */
final class CommunityRecruitingController extends Controller
{
    /** Enforce community-management rights before revealing candidates or mutation URLs. */
    private function manager(Request $request, Organization $organization): void
    {
        abort_unless($request->user() && app(CommunityRecruiting::class)->manager($request->user(), $organization), 403);
    }

    /** Read a paginated, sortable community pool with related team interests. */
    public function index(Request $request, Organization $organization): JsonResponse
    {
        $this->manager($request, $organization);
        $data = $request->validate(['status' => ['nullable', Rule::in([...LeagueGmInterest::STATUSES, 'left'])],
            'sort' => ['nullable', Rule::in(['display_name', 'joined_at', 'status'])], 'direction' => ['nullable', Rule::in(['asc', 'desc'])]]);
        $query = CommunityWaitlistEntry::where('organization_id', $organization->id);
        ($data['status'] ?? '') === 'left' ? $query->whereNotNull('left_at') : $query->whereNull('left_at');
        if (! empty($data['status']) && $data['status'] !== 'left') {
            $query->where('status', $data['status']);
        }
        $page = $query->orderBy($data['sort'] ?? 'joined_at', $data['direction'] ?? 'desc')->orderByDesc('id')->paginate(25);
        $users = $page->getCollection()->pluck('user_id')->filter();
        $interests = DB::table('league_gm_interests as i')->join('platform_team_roster_share_links as s', 's.id', '=', 'i.share_link_id')
            ->join('platform_teams as t', 't.id', '=', 'i.platform_team_id')->join('leagues as l', 'l.id', '=', 'i.league_id')
            ->where('s.organization_id', $organization->id)->whereIn('i.user_id', $users)->whereNull('i.withdrawn_at')
            ->get(['i.user_id', 't.name as team', 'l.name as league'])->groupBy('user_id');
        $latestIds = CommunityRecruitingAction::selectRaw('max(id)')->where('organization_id', $organization->id)
            ->whereIn('entry_id', $page->getCollection()->pluck('id'))->groupBy('entry_id');
        $actions = CommunityRecruitingAction::whereIn('id', $latestIds)->get()->keyBy('entry_id');
        $link = CommunityWaitlistLink::where('organization_id', $organization->id)->where('enabled', true)->first();

        return response()->json(['data' => $page->getCollection()->map(fn ($entry) => [
            'id' => $entry->id, 'name' => $entry->display_name, 'avatar' => $entry->avatar, 'discord_id' => $entry->discord_user_id,
            'status' => $entry->status, 'notes' => $entry->notes ?? '', 'joined_at' => $entry->joined_at->toIso8601String(),
            'left_at' => $entry->left_at?->toIso8601String(), 'interests' => $interests->get($entry->user_id, collect())->values(),
            'update_url' => route('community.waitlist.update', [$organization, $entry]),
            'action_url' => route('community.waitlist.action', [$organization, $entry]),
            'action' => isset($actions[$entry->id]) ? $this->actionPayload($actions[$entry->id]) : null,
        ]), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(),
            'join_url' => $link ? route('waitlist.show', ['token' => $link->encrypted_token]) : null,
            'link_url' => route('community.waitlist.link', $organization),
            'servers' => DiscordServer::where('organization_id', $organization->id)->get(['id', 'discord_guild_name', 'meta'])->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->discord_guild_name, 'role_id' => data_get($s->meta, 'waitlist_role_id'),
                'role_url' => route('community.waitlist.role', [$organization, $s]),
            ]),
        ]);
    }

    /** Preserve applicant membership while saving manager-only tracking. */
    public function update(Request $request, Organization $organization, CommunityWaitlistEntry $entry): JsonResponse
    {
        $this->manager($request, $organization);
        abort_unless((int) $entry->organization_id === (int) $organization->id, 404);
        $entry->update($request->validate(['status' => ['required', Rule::in(LeagueGmInterest::STATUSES)], 'notes' => ['nullable', 'string', 'max:5000']]));

        return response()->json(['saved' => true]);
    }

    /** Remove/rejoin the pool, send one DM, or explicitly remove from one chosen server. */
    public function action(Request $request, Organization $organization, CommunityWaitlistEntry $entry, CommunityRecruiting $recruiting): JsonResponse
    {
        $this->manager($request, $organization);
        abort_unless((int) $entry->organization_id === (int) $organization->id, 404);
        $data = $request->validate(['kind' => ['required', Rule::in(['join', 'leave', 'message', 'kick'])],
            'request_id' => ['required', 'uuid'], 'server_id' => ['required_if:kind,message,kick', 'nullable', 'integer'],
            'message' => ['required_if:kind,message', 'nullable', 'string', 'max:1800'], 'confirmation' => ['required_if:kind,kick', 'nullable', Rule::in(['REMOVE'])]]);
        if (in_array($data['kind'], ['join', 'leave'], true)) {
            $result = $recruiting->membership($organization->id, $entry->discord_user_id, $entry->display_name, $data['kind'] === 'join', $data['request_id'], actorId: $request->user()->id);
            $action = $result['action'];
        } else {
            abort_unless($entry->left_at === null || $data['kind'] === 'kick', 409, 'This candidate has left the waitlist.');
            $server = DiscordServer::where('organization_id', $organization->id)->findOrFail($data['server_id']);
            $payload = ['server_id' => $server->id];
            if ($data['kind'] === 'message') {
                $payload['messages'] = [$data['message']];
            }
            $action = $recruiting->action($organization->id, $entry->discord_user_id, $data['kind'], $payload, $data['request_id'], $entry->id, $request->user()->id);
        }

        return response()->json($this->actionPayload($action), 202);
    }

    /** Expose bounded delivery status only to managers of the owning organization. */
    public function status(Request $request, Organization $organization, CommunityRecruitingAction $action): JsonResponse
    {
        $this->manager($request, $organization);
        abort_unless((int) $action->organization_id === (int) $organization->id, 404);

        return response()->json($this->actionPayload($action));
    }

    /** Generate a public community join link only after an explicit manager action. */
    public function link(Request $request, Organization $organization): JsonResponse
    {
        $this->manager($request, $organization);
        $token = Str::random(24);
        $link = CommunityWaitlistLink::firstOrCreate(['organization_id' => $organization->id], [
            'token_hash' => hash('sha256', $token), 'encrypted_token' => $token, 'enabled' => true,
        ]);

        return response()->json(['url' => route('waitlist.show', ['token' => $link->encrypted_token])]);
    }

    /** Choose an existing Waitlist role or create it explicitly; never repurpose a GM role. */
    public function role(Request $request, Organization $organization, DiscordServer $server, CommunityRecruitingDiscord $discord): JsonResponse
    {
        $this->manager($request, $organization);
        abort_unless((int) $server->organization_id === (int) $organization->id, 404);
        $data = $request->validate(['create' => ['required', 'boolean']]);
        $lock = \Illuminate\Support\Facades\Cache::store('database')->lock('community-waitlist-role:'.$server->id, 30);
        abort_unless($lock->get(), 409, 'Wait for the current role setup to finish.');
        try {
            $roles = $discord->request('GET', '/guilds/'.$discord->id($server->discord_guild_id).'/roles');
            $matching = collect($roles)->filter(fn ($role) => ! ($role['managed'] ?? false) && strcasecmp($role['name'] ?? '', 'Waitlist') === 0);
            abort_if($matching->count() > 1, 422, 'Multiple Waitlist roles exist. Keep one dedicated Waitlist role before configuring DIQ.');
            if ($matching->count() === 1) {
                $role = $discord->id((string) $matching->first()['id']);
            } else {
                abort_unless($data['create'], 422, 'No Waitlist role exists. Choose Create Waitlist role.');
                $roleData = $discord->request('POST', '/guilds/'.$discord->id($server->discord_guild_id).'/roles', ['name' => 'Waitlist', 'permissions' => '0', 'mentionable' => false]);
                $role = $discord->id((string) ($roleData['id'] ?? ''));
            }
            $meta = $server->meta ?? [];
            $meta['waitlist_role_id'] = $role;
            $server->update(['meta' => $meta]);

        } finally {
            $lock->release();
        }
        return response()->json(['role_id' => $role]);
    }

    /** Read community availability; Fantrax ownership is never interpreted as a vacancy. */
    public function vacancies(Request $request, Organization $organization, CommunityRecruiting $recruiting): JsonResponse
    {
        abort_unless($request->user()?->organizations()->where('organizations.id', $organization->id)->exists(), 403);

        return response()->json(['data' => $recruiting->vacancies($organization->id)]);
    }

    /** Save one manager's explicit availability choice after validating the linked league/team. */
    public function vacancy(Request $request, Organization $organization, int $league, PlatformTeam $team): JsonResponse
    {
        $this->manager($request, $organization);
        $internal = $organization->leagues()->findOrFail($league);
        $platform = $internal->activePlatformLeague() ?? $internal->primaryPlatformLeague();
        abort_unless($platform && (int) $team->platform_league_id === (int) $platform->id, 404);
        $data = $request->validate(['is_vacant' => ['required', 'boolean']]);
        DB::table('community_team_vacancies')->updateOrInsert(['organization_id' => $organization->id, 'league_id' => $league, 'platform_team_id' => $team->id],
            ['is_vacant' => $data['is_vacant'], 'updated_by' => $request->user()->id, 'updated_at' => now()]);

        return response()->json(['is_vacant' => (bool) $data['is_vacant']]);
    }

    /** Return safe status metadata, never private message bodies or bot credentials. */
    public function actionPayload(CommunityRecruitingAction $action): array
    {
        $status = $action->status;
        if ($status === 'running' && $action->updated_at->lt(now()->subMinutes(2))) {
            $status = 'unknown';
        }

        return ['id' => $action->id, 'kind' => $action->kind, 'status' => $status, 'error' => $action->error,
            'superseded' => (bool) data_get($action->result, 'superseded', false),
            'role_not_in_server' => in_array('not_in_server', data_get($action->result, 'steps', []), true),
            'status_url' => route('community.waitlist.status', [$action->organization_id, $action])];
    }

    /** Validate a published invitation without exposing other candidates. */
    public function show(string $token): \Inertia\Response
    {
        $link = CommunityWaitlistLink::where('token_hash', hash('sha256', $token))->where('enabled', true)->firstOrFail();
        $org = Organization::findOrFail($link->organization_id);
        $social = request()->user()?->socialAccounts()->where('provider', 'discord')->first();
        $joined = $social && CommunityWaitlistEntry::where('organization_id', $org->id)->where('discord_user_id', $social->provider_user_id)->whereNull('left_at')->exists();

        return Inertia::render('Communities/JoinWaitlist', ['communityName' => $org->name, 'joined' => (bool) $joined, 'joinUrl' => route('waitlist.join', ['token' => $token])]);
    }

    /** Store explicit invitation intent or complete a signed-in person's membership action. */
    public function join(Request $request, string $token, CommunityRecruiting $recruiting): JsonResponse
    {
        $link = CommunityWaitlistLink::where('token_hash', hash('sha256', $token))->where('enabled', true)->firstOrFail();
        abort_unless(Organization::whereKey($link->organization_id)->exists(), 404);
        $data = $request->validate(['joined' => ['required', 'boolean'], 'request_id' => ['required', 'uuid']]);
        $user = $request->user();
        $social = $user?->socialAccounts()->where('provider', 'discord')->first();
        if (! $social) {
            abort_unless($data['joined'], 401);
            $request->session()->put('community_waitlist_join', ['link_id' => $link->id, 'request_id' => $data['request_id'], 'expires_at' => now()->addMinutes(15)->timestamp]);
            $request->session()->put('url.intended', route('waitlist.show', ['token' => $token]));

            return response()->json(['redirect' => route('discord.redirect')]);
        }
        $result = $recruiting->membership($link->organization_id, $social->provider_user_id, $social->nickname ?: $user->name, (bool) $data['joined'], $data['request_id'], $user);

        return response()->json(['joined' => $result['entry']->left_at === null]);
    }
}
