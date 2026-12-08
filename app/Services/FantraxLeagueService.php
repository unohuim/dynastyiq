<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PlatformLeague;
use App\Models\PlatformTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Events\FantraxLeagueCreated;
use App\Events\FantraxLeagueUpdated;
use App\Jobs\SyncFantraxLeagueJob;
use App\Traits\HasAPITrait;
use Carbon\CarbonImmutable;

class FantraxLeagueService
{
    use HasAPITrait;

    /**
     * Read the current provider scoring period and viewer-owned matchups without persisting or syncing.
     *
     * @param array<int,array<string,mixed>> $teams Authorized viewer-scoped team metadata.
     * @return array<string,mixed>
     */
    public function currentMatchup(PlatformLeague $league, array $teams): array
    {
        $payload = $this->getAPIData('fantrax', 'league_info', ['leagueId' => rawurlencode((string) $league->platform_league_id)]);
        if (! is_array($payload) || ! is_array($payload['scoringPeriods'] ?? null)
            || ! is_array($payload['matchups'] ?? null)) {
            throw new \DomainException('Fantrax scoring periods or matchups are unavailable.');
        }

        $now = CarbonImmutable::now();
        $current = [];
        foreach ($payload['scoringPeriods'] as $period) {
            if (! is_array($period) || ! (is_int($period['number'] ?? null)
                    || (is_string($period['number'] ?? null) && ctype_digit($period['number'])))
                || (int) $period['number'] < 1) {
                throw new \DomainException('Fantrax scoring period identity is unavailable.');
            }
            foreach (['startDate', 'endDate'] as $key) {
                if (! is_string($period[$key] ?? null)
                    || ! preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/', $period[$key])) {
                    throw new \DomainException('Fantrax scoring period timezone is unavailable.');
                }
            }
            $start = CarbonImmutable::parse($period['startDate']);
            $end = CarbonImmutable::parse($period['endDate']);
            if ($start->greaterThan($end)) {
                throw new \DomainException('Fantrax scoring period dates are inconsistent.');
            }
            if ($now->betweenIncluded($start, $end)) {
                $current[] = ['number' => (int) $period['number'], 'start_at' => $period['startDate'], 'end_at' => $period['endDate']];
            }
        }
        if (count($current) > 1) {
            throw new \DomainException('Fantrax current scoring period is ambiguous.');
        }
        $result = ['league_id' => $league->id, 'fetched_at' => $now->toIso8601String(),
            'period' => $current[0] ?? null, 'matchups' => [], 'message' => null];
        if ($current === []) {
            return [...$result, 'message' => 'There is no current scoring period.'];
        }
        $byId = collect($teams)->keyBy(fn (array $team): string => (string) $team['id']);
        $owned = $byId->filter(fn (array $team): bool => (bool) ($team['owned_by_me'] ?? false));
        if ($owned->isEmpty()) {
            return [...$result, 'message' => 'No active team is linked to your account in this league.'];
        }
        foreach ($payload['matchups'] as $group) {
            if (! is_array($group) || (string) ($group['period'] ?? '') !== (string) $current[0]['number']) {
                continue;
            }
            if (! is_array($group['matchupList'] ?? null)) {
                throw new \DomainException('Fantrax current matchup list is unavailable.');
            }
            foreach ($group['matchupList'] as $pair) {
                if (! is_array($pair)) {
                    throw new \DomainException('Fantrax matchup is malformed.');
                }
                $sides = [];
                foreach (['away', 'home'] as $side) {
                    $raw = $pair[$side] ?? null;
                    if (! is_array($raw)) {
                        throw new \DomainException('Fantrax matchup side is unavailable.');
                    }
                    $id = is_scalar($raw['id'] ?? null) ? (string) $raw['id'] : '';
                    $tbd = ($raw['TBD'] ?? false) === true;
                    if (! $tbd && ! $byId->has($id)) {
                        continue 2; // Never borrow another division's team or guess a missing identity.
                    }
                    $team = $tbd ? null : $byId->get($id);
                    $sides[$side] = $team === null ? ['id' => null, 'name' => null, 'tbd' => true] : [
                        'id' => $team['id'], 'name' => $team['name'], 'tbd' => false,
                        'owned_by_me' => (bool) ($team['owned_by_me'] ?? false),
                        'owner_avatar_url' => $team['owner_avatar_url'] ?? null,
                        'owner_avatar_urls' => $team['owner_avatar_urls'] ?? [],
                    ];
                }
                if (($sides['away']['owned_by_me'] ?? false) || ($sides['home']['owned_by_me'] ?? false)) {
                    $result['matchups'][] = $sides;
                }
            }
        }

        return [...$result, 'message' => $result['matchups'] === [] ? 'No matchup is available for your team in this scoring period.' : null];
    }

    /**
     * Upsert Fantrax leagues, teams, and user↔team assignments.
     *
     * Expected $leagues item shape (Fantrax):
     * [
     *   'leagueId'   => string,
     *   'leagueName' => string|null,
     *   'leagueLogoUrl' => string|null,
     *   'teamId'     => string,
     *   'teamName'   => string|null,
     *   'teamShortName' => string|null,
     *   'teamLogoUrl' => string|null,
     *   'sport'      => string|null,  // ignored; we canonicalize to "hockey"
     * ]
     */
    public function upsertLeaguesForUser(User $user, array $leagues): void
    {
        $now = now();

        foreach ($this->normalizeLeaguePayloads($leagues) as $payload) {
            $platformLeague = null;
            $team   = null;

            // 1) League + Team inside a small transaction
            DB::transaction(function () use ($payload, $now, &$platformLeague, &$team): void {
                // League (unique: platform + platform_league_id)
                $leagueValues = [
                    'name' => $payload['leagueName'] ?? 'Unnamed League',
                    'sport' => 'hockey', // canonical fallback
                    'synced_at' => $now,
                ];
                $leagueLogoUrl = $this->logoUrl($payload, 'league');

                if ($leagueLogoUrl !== null) {
                    $leagueValues['logo_url'] = $leagueLogoUrl;
                }

                $platformLeague = PlatformLeague::updateOrCreate(
                    [
                        'platform'           => 'fantrax',
                        'platform_league_id' => (string) ($payload['leagueId'] ?? ''),
                    ],
                    $leagueValues
                );


                // Team (unique: league_id + platform_team_id)
                $teamValues = [
                    'name' => $payload['teamName'] ?? 'Unnamed Team',
                    'short_name' => $payload['teamShortName'] ?? null,
                    'synced_at' => $now,
                ];
                $teamLogoUrl = $this->logoUrl($payload, 'team');
                $providerTeamId = (string) ($payload['teamId'] ?? '');

                if ($teamLogoUrl !== null) {
                    $teamValues['logo_url'] = $teamLogoUrl;
                }

                $team = PlatformTeam::updateOrCreate(
                    [
                        'platform_league_id'        => $platformLeague->id,
                        'platform_team_id' => $providerTeamId,
                    ],
                    $teamValues
                );
            });



            // Fire only after the transaction above has committed
            if ($platformLeague?->wasRecentlyCreated) {
                DB::afterCommit(function () use ($platformLeague): void {
                    event(new FantraxLeagueCreated($platformLeague->id));
                });

            }
            // elseif ($platformLeague?->wasChanged()) {
            //     DB::afterCommit(function () use ($platformLeague): void {
            //         event(new FantraxLeagueUpdated($platformLeague->id));
            //     });

            // }


            // 2) User ↔ Team assignment outside txn (so failures don't roll back league/team)
            if ($platformLeague && $team) {
                $keys = [
                    'user_id'   => $user->id,
                    'platform_league_id' => $platformLeague->id,
                ];

                $pivot = [
                    'team_id'    => $team->id,
                    'is_active'  => true,
                    'extras'     => json_encode(['provider' => 'fantrax']),
                    'synced_at'  => $now,
                    'updated_at' => $now,
                ];

                $updated = DB::table('league_user_teams')->where($keys)->update($pivot);

                if ($updated === 0) {
                    $nextSortOrder = (int) DB::table('league_user_teams')
                        ->where('user_id', $user->id)
                        ->max('sort_order') + 1;

                    DB::table('league_user_teams')->insert(
                        $keys + $pivot + ['sort_order' => $nextSortOrder, 'created_at' => $now]
                    );
                }

                SyncFantraxLeagueJob::dispatch((int) $platformLeague->id, (int) $user->id);
            }
        }

    }

    /**
     * Normalize Fantrax flat and nested user-league payloads into league/team rows.
     *
     * @param array<int,array<string,mixed>> $leagues
     * @return array<int,array<string,mixed>>
     */
    private function normalizeLeaguePayloads(array $leagues): array
    {
        $normalized = [];

        foreach ($leagues as $item) {
            $leagueTeams = $item['leaguesTeams'] ?? null;

            if (is_array($leagueTeams)) {
                foreach ($leagueTeams as $team) {
                    if (! is_array($team)) {
                        continue;
                    }

                    $normalized[] = [
                        'leagueId' => $team['leagueId'] ?? null,
                        'leagueName' => $team['league'] ?? null,
                        'leagueLogoUrl' => $item['leagueLogoUrl'] ?? $item['leagueLogo'] ?? null,
                        'teamId' => $team['teamId'] ?? null,
                        'teamName' => $team['team'] ?? null,
                        'teamShortName' => $team['teamShortName'] ?? $team['shortName'] ?? null,
                        'teamLogoUrl' => $team['teamLogo'] ?? $team['teamLogoUrl'] ?? $team['logoUrl128'] ?? $team['logoUrl'] ?? null,
                        'sport' => $item['sport'] ?? $item['sportId'] ?? null,
                    ];
                }

                continue;
            }

            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * Find a Fantrax logo URL from known league or team payload keys.
     *
     * @param array<string,mixed> $payload
     */
    private function logoUrl(array $payload, string $scope): ?string
    {
        $keys = $scope === 'league'
            ? ['leagueLogoUrl', 'leagueLogoURL', 'leagueLogo', 'logoUrl', 'logoURL', 'logo_url', 'avatarUrl', 'avatar_url', 'imageUrl', 'image_url', 'iconUrl', 'icon_url']
            : ['teamLogoUrl', 'teamLogoURL', 'teamLogo', 'logoUrl', 'logoURL', 'logo_url', 'avatarUrl', 'avatar_url', 'imageUrl', 'image_url', 'iconUrl', 'icon_url'];

        foreach ($keys as $key) {
            $value = data_get($payload, $key);

            if (is_string($value) && filled($value)) {
                return $value;
            }
        }

        return null;
    }
}
