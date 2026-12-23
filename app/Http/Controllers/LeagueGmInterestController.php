<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\League;
use App\Models\LeagueGmInterest;
use App\Models\PlatformTeamRosterShareLink;
use App\Services\LeagueGmInterestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Public applicant intent and private league-scoped commissioner inventory. */
final class LeagueGmInterestController extends Controller
{
    /** Accept a CSRF-protected interest action from either public roster alias. */
    public function store(Request $request, string $token, LeagueGmInterestService $service): JsonResponse
    {
        $shortcode = $request->routeIs('public.rosters.interest');
        $link = PlatformTeamRosterShareLink::query()
            ->where($shortcode ? 'shortcode_hash' : 'token_hash', PlatformTeamRosterShareLink::hashToken($token))->firstOrFail();
        abort_unless($link->isAccessible(), 404);
        $data = $request->validate(['requested' => ['required', 'boolean']]);
        $user = $request->user();
        if ($user === null || ! $user->socialAccounts()->where('provider', 'discord')->exists()) {
            abort_unless($data['requested'], 401);
            $request->session()->put('roster_claim', ['share_link_id' => $link->id, 'expires_at' => now()->addMinutes(15)->timestamp]);
            $request->session()->put('url.intended', $link->publicUrl());

            return response()->json(['redirect' => route('discord.redirect')]);
        }
        $service->setRequested($link, $user, (bool) $data['requested']);

        return response()->json(['requested' => $service->requested($link, $user)]);
    }

    /** List private candidate records only for an authorized commissioner of this community league. */
    public function index(Request $request, int $cId, int $lId): JsonResponse
    {
        $league = $this->authorizedLeague($request, $cId, $lId);
        $filters = $request->validate(['status' => ['nullable', Rule::in([...LeagueGmInterest::STATUSES, 'withdrawn'])]]);
        $query = LeagueGmInterest::query()->where('league_id', $league->id)->with(['user.socialAccounts', 'team']);
        if (($filters['status'] ?? '') === 'withdrawn') {
            $query->whereNotNull('withdrawn_at');
        } else {
            $query->whereNull('withdrawn_at');
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            }
        }
        $page = $query->latest('requested_at')->orderByDesc('id')->paginate(25);

        return response()->json(['data' => $page->getCollection()->map(function (LeagueGmInterest $row) use ($cId, $lId): array {
            $discord = $row->user->socialAccounts->firstWhere('provider', 'discord');

            return ['id' => $row->id, 'name' => $discord?->nickname ?: $discord?->name ?: $row->user->name,
                'discord_id' => $discord?->provider_user_id, 'avatar' => $discord?->avatar,
                'team' => $row->team->name, 'status' => $row->status, 'notes' => $row->notes ?? '',
                'requested_at' => $row->requested_at?->toIso8601String(), 'withdrawn_at' => $row->withdrawn_at?->toIso8601String(),
                'update_url' => route('community.leagues.gm-interests.update', ['c_id' => $cId, 'l_id' => $lId, 'interest' => $row->id])];
        })->values(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]);
    }

    /** Update commissioner-only tracking without changing applicant intent or team ownership. */
    public function update(Request $request, int $cId, int $lId, LeagueGmInterest $interest): JsonResponse
    {
        $league = $this->authorizedLeague($request, $cId, $lId);
        abort_unless((int) $interest->league_id === (int) $league->id, 404);
        $data = $request->validate(['status' => ['required', Rule::in(LeagueGmInterest::STATUSES)],
            'notes' => ['nullable', 'string', 'max:5000']]);
        $interest->fill($data)->forceFill(['managed_by' => $request->user()->id])->save();

        return response()->json(['saved' => true]);
    }

    /** Match the existing roster-share commissioner and community membership boundary. */
    private function authorizedLeague(Request $request, int $communityId, int $leagueId): League
    {
        $user = $request->user();
        $community = $user?->organizations()->whereNotNull('organizations.settings')
            ->whereNull('organizations.deleted_at')->findOrFail($communityId);
        abort_unless($community !== null, 404);
        $league = $community->leagues()->findOrFail($leagueId);
        abort_unless(Gate::allows('refresh-leagues') || $user?->isCommissionerForLeague((int) $league->id), 403);

        return $league;
    }
}
