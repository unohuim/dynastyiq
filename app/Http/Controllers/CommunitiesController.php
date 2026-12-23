<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\MembershipResource;
use App\Http\Resources\MembershipTierResource;
use App\Models\Draft;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\PlatformLeague;
use App\Services\LeagueProviderBindingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

class CommunitiesController extends Controller
{
    /**
     * Display a listing of the user's enabled communities,
     * plus Fantrax connection state and selectable Fantrax leagues.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $bindingService = app(LeagueProviderBindingService::class);

        $hasMembershipsTable = Schema::hasTable('memberships');

        $communities = $user->organizations()
            ->whereNotNull('organizations.settings')   // enabled = settings not null
            ->whereNull('organizations.deleted_at')    // exclude soft-deleted orgs
            ->with([
                'leagues',
                'discordServers',
                'providerAccounts',
            ])
            ->when($hasMembershipsTable, function ($query) {
                $query->with([
                    'memberships' => function ($membershipQuery) {
                        $membershipQuery
                            ->where('provider', 'patreon')
                            ->with(['memberProfile', 'membershipTier'])
                            ->latest('synced_at')
                            ->latest();
                    },
                ]);
            })
            ->orderBy('organizations.name')
            ->get();

        $activeOrganizationId = $request->integer('active') ?: session()->pull('active_organization_id');
        $activeCommunity = $communities
            ->firstWhere('id', $activeOrganizationId)
            ?? $communities->first();

        $currentOrg = $activeCommunity;

        // Fantrax: connected?
        $fantraxConnected = $user->fantraxSecret()->exists();

        // Build Fantrax options from user's ACTIVE teams in Fantrax leagues,
        // excluding any league already linked to ANY community.
        $fantraxOptions = collect();
        if ($fantraxConnected) {

            $fantraxOptions = PlatformLeague::query()
                    ->select('platform_leagues.*')
                    ->join('league_user_teams as lut', 'lut.platform_league_id', '=', 'platform_leagues.id')
                    ->where('lut.user_id', $user->id)
                    ->where('lut.is_active', true)
                    ->where('platform_leagues.platform', 'fantrax')
                    ->orderBy('platform_leagues.name')
                    ->get()
                    ->unique('platform_league_id')
                    ->map(fn (PlatformLeague $l) => [
                        'name'               => $l->name,
                        'platform_league_id' => $l->platform_league_id,
                        'sport'              => $l->sport,
                        'scope_options'      => $bindingService->scopeOptions($l),
                    ])
                    ->values();
        }

        $initialMembersQuery = $currentOrg
            ? $currentOrg->memberships()
                ->with(['memberProfile', 'membershipTier', 'providerAccount'])
                ->latest()
            : Membership::query()->latest();

        $initialMembers = $currentOrg
            ? MembershipResource::collection($initialMembersQuery->paginate(10))->response()->getData(true)
            : ['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 10, 'total' => 0]];

        $membershipProviderCounts = [
            'discord' => 0,
            'patreon' => 0,
            'other' => 0,
        ];

        if ($currentOrg) {
            $membershipProviderCounts = [
                'discord' => (int) $currentOrg->memberships()
                    ->where('provider', 'discord')
                    ->count(),
                'patreon' => (int) $currentOrg->memberships()
                    ->where('provider', 'patreon')
                    ->count(),
                'other' => (int) $currentOrg->memberships()
                    ->where(function ($query): void {
                        $query->whereNull('provider')
                            ->orWhereNotIn('provider', ['discord', 'patreon']);
                    })
                    ->count(),
            ];
        }

        $initialTiers = $currentOrg ? MembershipTierResource::collection(
            $currentOrg->membershipTiers()->orderBy('name')->get()
        )->resolve() : [];
        $communityDraftingRows = $this->communityDraftingRows($currentOrg);

        $role = $currentOrg ? $user->roles()->wherePivot('organization_id', $currentOrg->id)->orderByDesc('level')->first() : null;
        $canEdit = $currentOrg && (($role && (int) $role->level >= 10) || $user->can('refresh-leagues'));

        return Inertia::render('Communities/Index', [
            'communities' => $communities->map(fn ($organization): array => [
                'id' => $organization->id,
                'name' => $organization->name,
                'initials' => mb_strtoupper(mb_substr($organization->short_name ?: $organization->name, 0, 2)),
                'url' => route('communities.index', ['active' => $organization->id], false),
            ])->values(),
            'activeCommunity' => $currentOrg ? [
                'id' => $currentOrg->id,
                'name' => $currentOrg->name,
                'initials' => mb_strtoupper(mb_substr($currentOrg->short_name ?: $currentOrg->name, 0, 2)),
                'role' => $role?->name ?? 'Member',
                'commissionerEnabled' => $currentOrg->commissionerToolsEnabled(),
            ] : null,
            'fantraxConnected'  => $fantraxConnected,
            'fantraxOptions'    => $fantraxOptions,
            'initialMembers'    => $initialMembers,
            'initialTiers'      => $initialTiers,
            'membershipProviderCounts' => $membershipProviderCounts,
            'communityDraftingRows' => $communityDraftingRows,
            'canEdit' => (bool) $canEdit,
            ...$this->workspaceData($currentOrg, (bool) $canEdit),
        ]);
    }

    /**
     * Build public display fields and existing organization-scoped action URLs.
     *
     * @return array<string, mixed>
     */
    private function workspaceData(?Organization $organization, bool $canEdit): array
    {
        if ($organization === null) {
            return ['leagues' => [], 'servers' => [], 'patreon' => null, 'endpoints' => []];
        }

        $id = $organization->id;
        $account = $organization->providerAccounts->firstWhere('provider', 'patreon');
        $servers = $organization->discordServers->map(function ($server) use ($id): array {
            $icon = data_get($server->meta, 'icon');
            $parameters = ['organization' => $id, 'discordServer' => $server->id];
            $extension = $icon && str_starts_with($icon, 'a_') ? '.gif' : '.png';

            return [
                'id' => $server->id,
                'name' => $server->discord_guild_name,
                'guildId' => $server->discord_guild_id,
                'avatar' => $icon
                    ? 'https://cdn.discordapp.com/icons/'.$server->discord_guild_id.'/'.$icon.$extension.'?size=64'
                    : null,
                'statusUrl' => route('organizations.discord-servers.bot.status', $parameters, false),
                'installUrl' => route('organizations.discord-servers.bot.install', $parameters, false),
                'removeUrl' => route('organizations.discord-servers.destroy', $parameters, false),
                'refreshUrl' => route('organizations.discord-servers.members.refresh', $parameters, false),
            ];
        })->values();
        $leagues = $organization->leagues->map(function ($league) use ($id, $canEdit, $servers): array {
            $parameters = ['c_id' => $id, 'l_id' => $league->id];
            $platform = strtolower((string) $league->platform);
            $url = static fn (string $name): string => route('community.leagues.'.$name, $parameters, false);

            return [
                'id' => $league->id,
                'name' => $league->name,
                'platform' => ucfirst($platform ?: 'League'),
                'scope' => data_get($league->activePlatformScope(), 'scope_label'),
                'server' => $servers->firstWhere('id', $league->pivot?->discord_server_id)['name'] ?? null,
                'teamsUrl' => $url('teams'),
                'prospectsUrl' => (request()->user()?->can('refresh-leagues') || request()->user()?->isCommissionerForLeague((int) $league->id))
                    ? $url('gm-interests.index') : null,
                'draftSummaryUrl' => $url('draft-summary').'?structured=1',
                'draftSettingsUrl' => $url('draft-settings'),
                'leagueOptionsUrl' => $canEdit ? $url('options') : '',
                'playersPayloadUrl' => $url('players-payload'),
                'leagueStatsPayloadUrl' => $url('stats-payload'),
                'draftTestingUrl' => $url('draft-testing'),
                'draftTestingSimulateUrl' => $url('draft-testing.simulate'),
                'transactionsUrl' => $platform === 'fantrax' ? $url('transactions.index') : '',
                'transactionsBrowserRpcUrl' => $platform === 'fantrax' ? $url('transactions.browser-rpc') : '',
                'teamLogoSyncUrl' => in_array($platform, ['fantrax', 'yahoo'], true) ? $url('team-logos.sync') : '',
                'removeUrl' => route('organizations.leagues.destroy', ['organization' => $id, 'league' => $league->id], false),
            ];
        })->values();

        return [
            'servers' => $servers,
            'leagues' => $leagues,
            'patreon' => $account ? [
                'name' => data_get($account->patreonIdentity(), 'display.name', $account->display_name ?: 'Patreon'),
                'syncUrl' => route('patreon.sync', $id, false),
                'disconnectUrl' => route('patreon.disconnect', $id, false),
            ] : null,
            'endpoints' => [
                'members' => route('communities.members.index', $organization, false),
                'notifications' => route('communities.notifications.index', $organization, false),
                'tiers' => route('communities.tiers.index', $organization, false),
                'settings' => route('organizations.settings.update', ['organization' => $id], false),
                'createLeague' => route('organizations.leagues.store', $id, false),
                'refreshMembers' => route('organizations.members.refresh', ['organization' => $id], false),
                'discordConnect' => route('discord-server.redirect', ['organization' => $id], false),
                'patreonConnect' => route('patreon.redirect', ['organization' => $id], false),
            ],
        ];
    }

    /**
     * Build local draft status rows for the community home page.
     *
     * @return array<int,array<string,string>>
     */
    private function communityDraftingRows(?Organization $organization): array
    {
        if (! $organization instanceof Organization) {
            return [];
        }

        return $organization->leagues()
            ->with(['platformLeagues.drafts' => static function ($query): void {
                $query->latest('updated_at');
            }])
            ->orderBy('leagues.name')
            ->get()
            ->map(function ($league): array {
                $platformLeague = $league->platformLeagues
                    ->first(static fn (PlatformLeague $platformLeague): bool => (string) ($platformLeague->pivot?->status ?? '') === 'active')
                    ?? $league->platformLeagues->first();
                $draft = $this->currentDraftForPlatformLeague($platformLeague);
                $status = $this->draftStatusDisplay($draft);
                $scopeLabel = (string) data_get($this->pivotMeta($platformLeague), 'scope_label', '');
                $platform = $platformLeague instanceof PlatformLeague
                    ? ucfirst((string) $platformLeague->platform)
                    : 'League';

                return [
                    'name' => (string) $league->name,
                    'context' => $scopeLabel !== '' ? $platform . ' / ' . $scopeLabel : $platform,
                    'status' => $status['label'],
                    'detail' => $status['detail'],
                    'tone' => $status['tone'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Return decoded provider binding metadata for a platform league relation.
     *
     * @return array<string,mixed>
     */
    private function pivotMeta(?PlatformLeague $platformLeague): array
    {
        $meta = $platformLeague?->pivot?->meta ?? [];

        if (is_array($meta)) {
            return $meta;
        }

        if (is_string($meta) && trim($meta) !== '') {
            $decoded = json_decode($meta, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * Return the most relevant local draft row for a platform league.
     */
    private function currentDraftForPlatformLeague(?PlatformLeague $platformLeague): ?Draft
    {
        if (! $platformLeague instanceof PlatformLeague) {
            return null;
        }

        return $platformLeague->drafts
            ->sortByDesc(static fn (Draft $draft): int => $draft->updated_at?->getTimestamp() ?? 0)
            ->firstWhere('source_type', 'platform_mirror')
            ?? $platformLeague->drafts
                ->sortByDesc(static fn (Draft $draft): int => $draft->updated_at?->getTimestamp() ?? 0)
                ->first();
    }

    /**
     * Format local draft status for the community homepage.
     *
     * @return array{label:string,detail:string,tone:string}
     */
    private function draftStatusDisplay(?Draft $draft): array
    {
        if (! $draft instanceof Draft) {
            return [
                'label' => 'No draft',
                'detail' => '',
                'tone' => 'slate',
            ];
        }

        $status = strtolower((string) $draft->status);

        if (in_array($status, ['live', 'running'], true)) {
            return [
                'label' => 'Live',
                'detail' => '',
                'tone' => 'green',
            ];
        }

        if (in_array($status, ['complete', 'completed'], true)) {
            return [
                'label' => 'Complete',
                'detail' => '',
                'tone' => 'slate',
            ];
        }

        if ($status === 'scheduled') {
            return [
                'label' => 'Scheduled',
                'detail' => $draft->starts_at?->format('M j') ?? '',
                'tone' => 'blue',
            ];
        }

        return [
            'label' => $status !== '' ? ucfirst($status) : 'Unknown',
            'detail' => '',
            'tone' => 'slate',
        ];
    }
}
