{{-- resources/views/leagues/public-roster.blade.php --}}
<x-guest-layout>
    <meta name="robots" content="noindex,nofollow">

    <div class="min-h-screen overflow-x-clip bg-[#06121c] text-slate-100" data-shared-roster-shell>
        <div class="mx-auto flex min-h-screen w-full max-w-7xl min-w-0 flex-col px-2 py-4 sm:px-6 sm:py-6 lg:px-8">
            <header class="mb-4 flex min-w-0 items-center gap-3 px-1 sm:gap-4">
                    <div class="flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-cyan-300/20 bg-[#112b3c] text-xs font-semibold text-cyan-100 shadow-lg sm:size-16">
                        @if (! empty($team->logo_url))
                            <img src="{{ $team->logo_url }}" alt="" class="h-full w-full object-cover">
                        @else
                            {{ collect(explode(' ', $team->name ?? ''))->filter()->map(fn ($part) => mb_substr($part, 0, 1))->take(2)->implode('') ?: '?' }}
                        @endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="text-[9px] font-semibold uppercase tracking-[0.18em] text-cyan-300 sm:text-[10px]">Shared Roster</div>
                        <h1 class="mt-0.5 break-words text-xl font-semibold tracking-tight text-white sm:text-3xl">{{ $team->name }}</h1>
                        <div class="mt-1 truncate text-xs text-slate-400">{{ $league->name }} <span class="px-1 text-slate-600">·</span> {{ ucfirst((string) $league->platform) }}</div>
                    </div>
            </header>

            <div class="min-w-0 overflow-hidden rounded-2xl border border-[#213b4c] bg-[#0a1b28] shadow-xl">
                @include('leagues._panel', [
                    'league' => $league,
                    'teams' => $teams,
                    'drafting' => $drafting,
                    'rosterStats' => $rosterStats,
                    'ownedDraftPicks' => $ownedDraftPicks,
                    'scoringCategories' => $scoringCategories,
                    'scoringAlignmentCategories' => $scoringAlignmentCategories,
                    'manualScoringMappings' => $manualScoringMappings,
                    'availableStatFields' => $availableStatFields,
                    'scoringMappingOptions' => $scoringMappingOptions,
                    'searchPlayers' => $searchPlayers,
                    'scoringSettingsUpdateUrl' => $scoringSettingsUpdateUrl,
                    'capSettingsUpdateUrl' => $capSettingsUpdateUrl,
                    'capProjectionsUpdateUrl' => $capProjectionsUpdateUrl,
                    'leagueStatsPayloadUrl' => $leagueStatsPayloadUrl,
                    'leagueStatsPerspectives' => $leagueStatsPerspectives,
                    'selectedLeagueStatsPerspective' => $selectedLeagueStatsPerspective,
                    'playersPayloadUrl' => $playersPayloadUrl,
                    'playersFreeAgentsPayloadUrl' => $playersFreeAgentsPayloadUrl,
                    'teamLogoSyncUrl' => $teamLogoSyncUrl,
                    'leagueShape' => $leagueShape,
                    'customCap' => $customCap,
                    'salaryCap' => $salaryCap,
                    'capLimitsBySeason' => $capLimitsBySeason,
                    'capAdjustmentsByTeam' => $capAdjustmentsByTeam,
                    'maxActiveBuyouts' => $maxActiveBuyouts,
                    'maxActiveRetentions' => $maxActiveRetentions,
                    'buyoutExtraPayoutYear' => $buyoutExtraPayoutYear,
                    'retentionExtraPayoutYear' => $retentionExtraPayoutYear,
                    'leagueSettingsSource' => $leagueSettingsSource,
                    'canEditLeagueSettings' => $canEditLeagueSettings,
                    'fantraxContractCodes' => $fantraxContractCodes,
                    'fantraxContractCodeDefinitions' => $fantraxContractCodeDefinitions,
                    'isScoringFullyMapped' => $isScoringFullyMapped,
                    'canShowLeagueStats' => $canShowLeagueStats,
                    'canManageLeague' => $canManageLeague,
                    'publicLockedTeamId' => $publicLockedTeamId,
                    'initialLeagueTab' => $initialLeagueTab,
                ])
            </div>
        </div>
    </div>
</x-guest-layout>
