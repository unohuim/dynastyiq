<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\LeagueGmInterest;
use App\Models\PlatformTeamRosterShareLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Own applicant intent and OAuth continuation without granting league or team access. */
final class LeagueGmInterestService
{
    /** Return only this applicant's active-request flag; never expose commissioner notes. */
    public function requested(PlatformTeamRosterShareLink $link, ?User $user): bool
    {
        return $user !== null && LeagueGmInterest::query()
            ->where('league_id', $link->league_id)->where('platform_team_id', $link->platform_team_id)
            ->where('user_id', $user->id)->whereNull('withdrawn_at')->exists();
    }

    /** Persist explicit desired state so repeated submissions cannot accidentally withdraw a request. */
    public function setRequested(PlatformTeamRosterShareLink $link, User $user, bool $requested): void
    {
        abort_unless($link->isAccessible(), 404);
        abort_unless($link->platformTeam()->where('platform_league_id', $link->platform_league_id)->exists(), 404);
        abort_unless($user->socialAccounts()->where('provider', 'discord')->exists(), 403);

        DB::transaction(function () use ($link, $user, $requested): void {
            $keys = ['league_id' => $link->league_id, 'platform_team_id' => $link->platform_team_id, 'user_id' => $user->id];
            if ($requested) {
                LeagueGmInterest::query()->firstOrCreate($keys, [
                    'share_link_id' => $link->id, 'status' => 'requested', 'requested_at' => now(),
                ]);
            }
            $interest = LeagueGmInterest::query()->where($keys)->lockForUpdate()->first();
            if ($interest === null) {
                return;
            }
            if ($requested && $interest->withdrawn_at !== null) {
                $interest->forceFill(['withdrawn_at' => null, 'requested_at' => now(),
                    'status' => 'requested', 'share_link_id' => $link->id])->save();
            } elseif (! $requested && $interest->withdrawn_at === null) {
                $interest->forceFill(['withdrawn_at' => now()])->save();
            }
        });
        if ($requested) {
            app(CommunityRecruiting::class)->fromInterest($link, $user);
        }
    }

    /** Consume only a recent, explicit Claim intent after successful Discord sign-in. */
    public function completePending(Request $request, User $user): void
    {
        $pending = $request->session()->pull('roster_claim');
        if (! is_array($pending) || (int) ($pending['expires_at'] ?? 0) < now()->timestamp) {
            return;
        }
        $link = PlatformTeamRosterShareLink::query()->find($pending['share_link_id'] ?? null);
        if ($link !== null && $link->isAccessible()) {
            $this->setRequested($link, $user, true);
        }
    }
}
