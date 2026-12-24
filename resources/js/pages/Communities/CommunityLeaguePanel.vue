<script>
import { toRefs, ref, reactive, onBeforeUnmount } from 'vue';
import WorkspaceDialog from './WorkspaceDialog.vue';
import CommunityDraftLive from './CommunityDraftLive.vue';
const outside = {
    mounted(el, binding) { el.__outside = event => { if (!el.contains(event.target)) binding.value(); }; document.addEventListener('pointerdown', el.__outside); },
    unmounted(el) { document.removeEventListener('pointerdown', el.__outside); },
};
export default {
    components: { WorkspaceDialog, CommunityDraftLive },
    directives: { outside },
    props: { hub: { type: Object, required: true }, canEdit: Boolean },
    setup(props) {
        const vacancyPending = reactive(new Set()), vacancyError = ref('');
        const requests = new Set(); let disposed = false;
        onBeforeUnmount(() => { disposed = true; requests.forEach(controller => controller.abort()); });
        async function toggleVacancy(team) {
            if (vacancyPending.has(team.id) || !team.vacancy_url) return;
            vacancyPending.add(team.id); vacancyError.value = '';
            const controller = new AbortController(); requests.add(controller);
            try {
                const response = await fetch(team.vacancy_url, { method: 'PUT', credentials: 'same-origin', signal: controller.signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' }, body: JSON.stringify({ is_vacant: !team.is_vacant }) });
                const data = await response.json().catch(() => ({}));
                if (disposed) return;
                if (!response.ok) throw new Error(data.message || 'Could not update availability.');
                team.is_vacant = Boolean(data.is_vacant);
            } catch (error) { if (!disposed) vacancyError.value = error.message; }
            finally { requests.delete(controller); if (!disposed) vacancyPending.delete(team.id); }
        }
        return { vacancyPending, vacancyError, toggleVacancy, ...Object.fromEntries(Object.entries(toRefs(props.hub)).filter(([key]) => !key.startsWith('$'))),
            optionGroups: { 'Auto-Pick': ['Enable Auto-Pick', 'Auto-Pick Strategy'], 'Queue Settings': ['Queue Prioritization', 'Max Queue Size', 'Duplicates'], 'Sound & Notifications': ['Pick Time Alerts', 'Sound Notifications'], 'League Info': ['League Home', 'View Managers', 'Draft Order'] } };
    },
};
</script>
<template>
            <section
                v-if="selectedLeague"

                class="!mt-0 rounded-lg border p-4"
                :class="theme === 'dark' ? 'border-slate-800 bg-slate-900' : 'border-slate-200 bg-white'"
            >
                <div v-show="activeLeagueTab === 'home'" >
                    <h3 class="text-lg font-semibold">League Home</h3>
                    <p class="mt-1 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                        Setup summary for this community league.
                    </p>
                    <div class="mt-5 grid gap-3 md:grid-cols-3">
                        <div class="rounded-lg border p-4" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-slate-50'">
                            <div class="text-xs font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Platform</div>
                            <div class="mt-2 text-sm font-semibold" v-text="selectedLeague?.platform || 'League'"></div>
                        </div>
                        <div class="rounded-lg border p-4" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-slate-50'">
                            <div class="text-xs font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Scope</div>
                            <div class="mt-2 text-sm font-semibold" v-text="selectedLeague?.scope || 'All teams'"></div>
                        </div>
                        <div class="rounded-lg border p-4" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-slate-50'">
                            <div class="text-xs font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Discord</div>
                            <div class="mt-2 text-sm font-semibold" v-text="selectedLeague?.server || 'Not bound'"></div>
                        </div>
                    </div>
                </div>

                <div v-show="activeLeagueTab === 'teams'" >
                    <p v-if="vacancyError" role="alert" class="mb-3 text-xs text-rose-400">{{ vacancyError }}</p>
                    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-semibold">Teams</h3>
                            <p class="mt-1 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                                Fantasy teams attached to this league wrapper.
                            </p>
                        </div>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold" :class="theme === 'dark' ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-600'" v-text="leagueTeams.length"></span>
                    </div>

                    <div v-show="leagueTeamsLoading" class="rounded-lg border p-6 text-sm" :class="theme === 'dark' ? 'border-slate-800 text-slate-400' : 'border-slate-200 text-slate-600'">
                        Loading teams...
                    </div>

                    <div v-show="leagueTeamsError" class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" v-text="leagueTeamsError"></div>

                    <div v-show="!leagueTeamsLoading && !leagueTeamsError && leagueTeams.length === 0" class="rounded-lg border border-dashed p-6 text-sm" :class="theme === 'dark' ? 'border-slate-800 text-slate-400' : 'border-slate-300 text-slate-600'">
                        No teams are available for this league yet.
                    </div>

                    <div v-show="!leagueTeamsLoading && !leagueTeamsError && leagueTeams.length > 0" class="divide-y rounded-lg border" :class="theme === 'dark' ? 'divide-slate-800 border-slate-800' : 'divide-slate-200 border-slate-200'">
                        <template v-for="team in leagueTeams" :key="team.id">
                            <div class="flex items-center justify-between gap-4 px-4 py-3">
                                <div class="flex min-w-0 items-center gap-3">
                                    <template v-if="team.logo_url">
                                        <img :src="team.logo_url" alt="" class="h-10 w-10 shrink-0 rounded-lg object-cover ring-1 ring-slate-200">
                                    </template>
                                    <template v-if="!team.logo_url">
                                        <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-xs font-semibold" :class="theme === 'dark' ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-600'" v-text="(team.name || '?').slice(0, 2).toUpperCase()"></span>
                                    </template>
                                    <div class="min-w-0">
                                        <div class="truncate text-sm font-semibold" v-text="team.name"></div>
                                        <p v-if="team.owner_names?.length" class="truncate text-[10px] text-slate-400 sm:hidden">{{ team.owner_names.join(', ') }}</p>
                                        <div class="mt-0.5 flex flex-wrap gap-2 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">
                                            <span v-show="team.fantrax_division" v-text="team.fantrax_division"></span>
                                            <span v-show="team.fantrax_pool" v-text="team.fantrax_pool"></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="flex shrink-0 items-center justify-end gap-2">
                                    <template v-for="avatar in (team.owner_avatar_urls || []).slice(0, 3)" :key="avatar">
                                        <img :src="avatar" alt="" class="h-7 w-7 rounded-full object-cover ring-1 ring-slate-200">
                                    </template>
                                    <span class="hidden max-w-48 truncate text-right text-xs sm:block" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'" v-text="(team.owner_names || []).join(', ')"></span>
                                    <button v-if="team.vacancy_url" type="button" :disabled="vacancyPending.has(team.id)" :aria-pressed="!!team.is_vacant" :aria-label="`Availability for ${team.name}`" class="min-h-11 rounded-md border px-2 text-xs font-semibold transition-colors duration-150 motion-reduce:transition-none" :class="team.is_vacant ? 'border-emerald-400/40 text-emerald-300' : 'border-slate-600 text-slate-400'" @click="toggleVacancy(team)">{{ team.is_vacant ? 'Vacant' : 'Taken' }}</button>
                                    <button
                                        type="button"
                                        v-show="team.can_share_roster"
                                        @click="openRosterShare(team)"
                                        class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-md border shadow-sm transition focus:outline-none focus:ring-2 focus:ring-indigo-200"
                                        :class="theme === 'dark' ? 'border-slate-700 bg-slate-900 text-slate-300 hover:border-indigo-400 hover:text-indigo-300' : 'border-slate-200 bg-white text-slate-500 hover:border-indigo-200 hover:bg-indigo-50 hover:text-indigo-700'"
                                        :aria-label="`Share roster for ${team.name || 'team'}`"
                                    >
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6" aria-hidden="true">
                                            <path d="M13 5a3 3 0 1 1 .88 2.12l-5.18 2.59a3.02 3.02 0 0 1 0 .58l5.18 2.59A3 3 0 1 1 13 15a2.96 2.96 0 0 1 .05-.53L7.87 11.88a3 3 0 1 1 0-3.76l5.18-2.59A2.96 2.96 0 0 1 13 5Z"/>
                                        </svg>
                                    </button>
                                </div>
                            </div>
                        </template>
                    </div>
                </div>

                <div v-show="activeLeagueTab === 'transactions'" >
                    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-lg font-semibold">Transactions</h3>
                            <p class="mt-1 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                                Refresh Fantrax trades, claims, drops, and lineup moves.
                            </p>
                        </div>
                        <button
                            type="button"
                            class="inline-flex items-center rounded-lg border px-3 py-2 text-sm font-semibold transition disabled:cursor-not-allowed disabled:opacity-50"
                            :class="theme === 'dark' ? 'border-slate-700 bg-slate-950 text-slate-200 hover:bg-slate-800' : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50'"
                            :disabled="leagueTransactionsLoading || !selectedLeague?.transactionsBrowserRpcUrl"
                            @click="refreshCommunityLeagueTransactions()"
                        >
                            <span v-show="!leagueTransactionsLoading">Refresh</span>
                            <span v-show="leagueTransactionsLoading">Refreshing...</span>
                        </button>
                    </div>

                    <div v-show="leagueTransactionsError" v-text="leagueTransactionsError" class="mb-3 rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700"></div>

                    <div v-show="!selectedLeague?.transactionsBrowserRpcUrl" class="rounded-lg border border-dashed p-6 text-sm" :class="theme === 'dark' ? 'border-slate-800 text-slate-400' : 'border-slate-300 text-slate-600'">
                        Connect a Fantrax platform league to refresh transactions.
                    </div>

                    <div
                        v-show="selectedLeague?.transactionsBrowserRpcUrl"
                        class="rounded-lg border"
                        :class="theme === 'dark' ? 'border-slate-800' : 'border-slate-200'"
                    >
                        <div v-show="leagueTransactionsMessage" v-text="leagueTransactionsMessage" class="border-b px-4 py-3 text-sm" :class="theme === 'dark' ? 'border-slate-800 bg-slate-900 text-emerald-300' : 'border-slate-200 bg-emerald-50 text-emerald-700'"></div>
                        <div v-show="leagueTransactionsLoading" class="px-4 py-6 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                            Loading transactions...
                        </div>
                        <div v-show="!leagueTransactionsLoading && leagueTransactions.length === 0" class="px-4 py-6 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                            No persisted transactions yet. Refresh to import the latest Fantrax history.
                        </div>
                        <div v-show="!leagueTransactionsLoading && leagueTransactions.length > 0" class="divide-y" :class="theme === 'dark' ? 'divide-slate-800' : 'divide-slate-200'">
                            <template v-for="transaction in leagueTransactions" :key="transaction.id">
                                <article class="px-4 py-3">
                                    <div class="flex flex-wrap items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-2">
                                                <span class="text-sm font-semibold" v-text="transactionTypeLabel(transaction)"></span>
                                                <span v-show="transaction.deleted" class="rounded border border-rose-200 px-1.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-rose-700">Deleted</span>
                                                <span v-show="transaction.status" class="text-xs" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'" v-text="transaction.status"></span>
                                            </div>
                                            <p v-show="transaction.summary" v-text="transaction.summary" class="mt-1 text-sm" :class="theme === 'dark' ? 'text-slate-300' : 'text-slate-700'"></p>
                                        </div>
                                        <div class="shrink-0 text-right text-xs" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'">
                                            <div v-text="transaction.occurred_at_label || 'Unknown date'"></div>
                                            <div v-show="transaction.period" v-text="transaction.period"></div>
                                        </div>
                                    </div>
                                    <ul class="mt-3 space-y-1.5">
                                        <template v-for="entry in transaction.entries" :key="entry.id">
                                            <li class="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm" :class="theme === 'dark' ? 'text-slate-300' : 'text-slate-700'">
                                                <span v-text="transactionEntryLabel(entry)"></span>
                                                <span v-show="transactionDraftLabel(entry)" v-text="transactionDraftLabel(entry)" class="text-xs" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'"></span>
                                            </li>
                                        </template>
                                    </ul>
                                </article>
                            </template>
                        </div>
                    </div>
                </div>

                <div v-show="activeLeagueTab === 'draft'" >
                    <div
                        class="min-w-0 rounded-xl border shadow-sm"
                        :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'"
                    >
                        <div class="flex items-start justify-between gap-3 border-b px-4 pt-3" :class="theme === 'dark' ? 'border-slate-800' : 'border-slate-200'">
                            <div class="flex gap-6 text-sm font-semibold">
                                <button
                                    type="button"
                                    class="border-b-2 pb-3 transition-colors"
                                    :class="activeCommunityDraftTab === 'live' ? 'border-blue-600 text-blue-700' : (theme === 'dark' ? 'border-transparent text-slate-400 hover:text-slate-200' : 'border-transparent text-slate-500 hover:text-slate-800')"
                                    @click="setCommunityDraftTab('live')"
                                >
                                    Live
                                </button>
                                <button
                                    type="button"
                                    class="border-b-2 pb-3 transition-colors"
                                    :class="activeCommunityDraftTab === 'players' ? 'border-blue-600 text-blue-700' : (theme === 'dark' ? 'border-transparent text-slate-400 hover:text-slate-200' : 'border-transparent text-slate-500 hover:text-slate-800')"
                                    @click="setCommunityDraftTab('players')"
                                >
                                    Players
                                </button>
                                <button
                                    type="button"
                                    class="border-b-2 pb-3 transition-colors"
                                    :class="activeCommunityDraftTab === 'testing' ? 'border-blue-600 text-blue-700' : (theme === 'dark' ? 'border-transparent text-slate-400 hover:text-slate-200' : 'border-transparent text-slate-500 hover:text-slate-800')"
                                    @click="setCommunityDraftTab('testing')"
                                >
                                    Testing
                                </button>
                            </div>

                            <template v-if="canEdit">
                                <button
                                    type="button"
                                    class="mb-2 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-600"
                                    @click="openDraftOptions()"
                                    aria-label="Toggle draft options"
                                >
                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" class="h-5 w-5" aria-hidden="true">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 0 1 1.37.49l1.296 2.247a1.125 1.125 0 0 1-.26 1.431l-1.003.827c-.293.241-.438.613-.43.992a7.723 7.723 0 0 1 0 .255c-.008.378.137.75.43.991l1.004.827c.424.35.534.955.26 1.43l-1.298 2.247a1.125 1.125 0 0 1-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.47 6.47 0 0 1-.22.128c-.331.183-.581.495-.644.869l-.213 1.281c-.09.543-.56.94-1.11.94h-2.594c-.55 0-1.019-.397-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 0 1-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 0 1-1.369-.49l-1.297-2.247a1.125 1.125 0 0 1 .26-1.431l1.004-.827c.292-.24.437-.613.43-.991a6.932 6.932 0 0 1 0-.255c.007-.38-.138-.751-.43-.992l-1.004-.827a1.125 1.125 0 0 1-.26-1.43l1.297-2.247a1.125 1.125 0 0 1 1.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.086.22-.128.332-.183.582-.495.644-.869l.214-1.281Z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
                                    </svg>
                                </button>
                            </template>
                        </div>

                        <div class="min-h-[22rem]">
                            <div v-show="['live', 'testing'].includes(activeCommunityDraftTab)"  class="p-4">
                                <div v-show="leagueDraftSummaryLoading" class="rounded-lg border p-6 text-sm" :class="theme === 'dark' ? 'border-slate-800 text-slate-400' : 'border-slate-200 text-slate-600'">
                                    Loading draft summary...
                                </div>

                                <div v-show="leagueDraftSummaryError" class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" v-text="leagueDraftSummaryError"></div>

                                <div v-show="!leagueDraftSummaryLoading && !leagueDraftSummaryError && leagueDraftSummary" class="grid gap-3 lg:grid-cols-[minmax(0,1.15fr)_13rem_minmax(0,1fr)_minmax(0,1.45fr)]">
                                    <div class="rounded-xl border px-4 py-3 shadow-sm" :class="theme === 'dark' ? 'border-cyan-900 bg-slate-950' : 'border-blue-100 bg-white'">
                                        <div class="text-[11px] font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-cyan-300' : 'text-blue-600'">On The Clock</div>
                                        <div class="mt-2 flex min-w-0 items-center gap-3">
                                            <template v-if="leagueDraftSummary?.otc_team?.avatar_url">
                                                <img :src="leagueDraftSummary.otc_team.avatar_url" alt="" class="h-10 w-10 shrink-0 rounded-full object-cover ring-1 ring-slate-200">
                                            </template>
                                            <template v-if="!leagueDraftSummary?.otc_team?.avatar_url">
                                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-xs font-semibold ring-1" :class="theme === 'dark' ? 'bg-slate-800 text-slate-300 ring-slate-700' : 'bg-slate-100 text-slate-500 ring-slate-200'">OTC</span>
                                            </template>
                                            <div class="min-w-0">
                                                <div class="truncate text-sm font-semibold" v-text="leagueDraftSummary?.otc_team?.name || 'Awaiting pick'"></div>
                                                <div class="mt-0.5 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">
                                                    <span v-text="`Round ${leagueDraftSummary?.otc_team?.round || '-'}, Pick ${leagueDraftSummary?.otc_team?.pick || '-'}`"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="rounded-xl border px-4 py-3 shadow-sm" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'">
                                        <div class="text-[11px] font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Time Remaining</div>
                                        <div class="mt-2 grid grid-cols-[minmax(0,1fr)_2.25rem] items-center gap-2">
                                            <div class="min-w-0 truncate text-2xl font-semibold tracking-tight tabular-nums" v-text="draftTimeRemainingLabel()"></div>
                                            <span class="flex h-9 w-9 justify-self-end rounded-full bg-slate-100 p-1" aria-hidden="true">
                                                <span class="h-full w-full rounded-full" :class="theme === 'dark' ? 'bg-slate-950' : 'bg-white'"></span>
                                            </span>
                                        </div>
                                    </div>

                                    <div class="rounded-xl border px-4 py-3 shadow-sm" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'">
                                        <div class="text-[11px] font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Up Next</div>
                                        <div class="mt-2 flex min-w-0 items-center gap-3">
                                            <template v-if="leagueDraftSummary?.up_next_team?.avatar_url">
                                                <img :src="leagueDraftSummary.up_next_team.avatar_url" alt="" class="h-10 w-10 shrink-0 rounded-full object-cover ring-1 ring-slate-200">
                                            </template>
                                            <template v-if="!leagueDraftSummary?.up_next_team?.avatar_url">
                                                <span class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-xs font-semibold ring-1" :class="theme === 'dark' ? 'bg-slate-800 text-slate-300 ring-slate-700' : 'bg-slate-100 text-slate-500 ring-slate-200'">UP</span>
                                            </template>
                                            <div class="min-w-0">
                                                <div class="truncate text-sm font-semibold" v-text="leagueDraftSummary?.up_next_team?.name || 'No upcoming pick'"></div>
                                                <div class="mt-0.5 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">
                                                    <span v-text="`Round ${leagueDraftSummary?.up_next_team?.round || '-'}, Pick ${leagueDraftSummary?.up_next_team?.pick || '-'}`"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="rounded-xl border px-4 py-3 shadow-sm" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'">
                                        <div class="flex items-center justify-between gap-3">
                                            <div>
                                                <div class="flex items-baseline gap-2 text-[11px] font-semibold uppercase tracking-wide" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">
                                                    <span>Round Progress</span>
                                                    <span class="font-semibold tracking-normal" :class="theme === 'dark' ? 'text-slate-100' : 'text-slate-900'" v-text="`${leagueDraftSummary?.drafted_count || 0} / ${leagueDraftSummary?.total_picks || 0}`"></span>
                                                </div>
                                                <div class="mt-1 flex items-center gap-2 text-xs font-medium" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">
                                                    <span class="h-2 w-2 rounded-full" :class="draftStatusDotClass()"></span>
                                                    <span v-text="leagueDraftSummary?.status_text || 'Draft'"></span>
                                                    <template v-if="leagueDraftSummary?.draft_at_label">
                                                        <span class="flex items-center gap-2">
                                                            <span :class="theme === 'dark' ? 'text-slate-700' : 'text-slate-300'">/</span>
                                                            <span v-text="leagueDraftSummary.draft_at_label"></span>
                                                        </span>
                                                    </template>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="relative mt-3 pb-3" data-draft-round-scroll-root>
                                            <div class="flex min-w-0 flex-nowrap items-center gap-1.5 overflow-x-auto pb-1">
                                                <template v-for="round in (leagueDraftSummary?.rounds || [])" :key="round.label">
                                                    <span class="inline-flex h-6 min-w-6 shrink-0 items-center justify-center rounded-full px-2 text-[11px] font-semibold" :class="Number(round.round) === Number(leagueDraftSummary?.active_round) ? 'bg-cyan-700 text-white' : (theme === 'dark' ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-600')" v-text="round.round || '?'"></span>
                                                </template>
                                                <span v-show="(leagueDraftSummary?.rounds || []).length === 0" class="shrink-0 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">No draft rounds loaded.</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div
                                    v-show="!leagueDraftSummaryLoading && !leagueDraftSummaryError"
                                    class="mt-4 h-[38rem] min-h-0 overflow-hidden"
                                >
                                    <CommunityDraftLive :drafting="leagueDrafting" :hub="hub" />
                                    <div
                                        v-show="!leagueDrafting"
                                        class="rounded-xl border px-4 py-6 text-sm"
                                        :class="theme === 'dark' ? 'border-slate-800 bg-slate-950 text-slate-400' : 'border-slate-200 bg-slate-50 text-slate-600'"
                                    >
                                        No draft picks loaded.
                                    </div>
                                </div>
                            </div>

                            <div v-show="activeCommunityDraftTab === 'players'"  class="flex min-h-[22rem] flex-col overflow-hidden">
                                <div class="flex shrink-0 flex-wrap items-center gap-2 border-b border-slate-100 bg-slate-50/70 px-3 py-2">
                                    <div class="w-48 shrink-0">
                                        <label class="sr-only" for="community-draft-player-search">Search players</label>
                                        <input
                                            id="community-draft-player-search"
                                            type="search"
                                            v-model="communityDraftPlayerSearch"
                                            class="h-9 w-full rounded-lg border border-slate-200 bg-white px-3 text-sm text-slate-900 shadow-sm outline-none transition focus:border-blue-300 focus:ring-2 focus:ring-blue-100"
                                            placeholder="Search players"
                                        >
                                    </div>

                                    <label class="sr-only" for="community-draft-player-team">Team</label>
                                    <select
                                        id="community-draft-player-team"
                                        v-model="communityDraftPlayerTeam"
                                        class="h-9 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 shadow-sm outline-none transition focus:border-blue-300 focus:ring-2 focus:ring-blue-100"
                                    >
                                        <option value="">All Teams</option>
                                        <template v-for="team in communityDraftPlayerTeams" :key="team">
                                            <option :value="team" v-text="team"></option>
                                        </template>
                                    </select>

                                    <label class="sr-only" for="community-draft-player-perspective">Perspective</label>
                                    <select
                                        id="community-draft-player-perspective"
                                        v-model="communityDraftSelectedPerspective"
                                        @change="setCommunityDraftPlayerPerspective($event.target.value)"
                                        class="h-9 min-w-44 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-slate-700 shadow-sm outline-none transition focus:border-blue-300 focus:ring-2 focus:ring-blue-100"
                                    >
                                        <template v-for="perspective in communityDraftPlayerPerspectives" :key="perspective.slug || perspective.id || perspective.name">
                                            <option :value="perspective.slug || perspective.id || perspective.name" v-text="perspective.name || perspective.slug"></option>
                                        </template>
                                    </select>

                                    <button
                                        type="button"
                                        v-show="communityDraftPlayerSearch || communityDraftPlayerTeam"
                                        @click="communityDraftResetPlayerFilters()"
                                        class="h-9 rounded-lg px-2 text-xs font-semibold text-slate-500 transition hover:bg-white hover:text-slate-800"
                                    >
                                        Reset
                                    </button>
                                </div>

                                <div v-show="communityDraftPlayersError" class="border-b border-amber-100 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-700" v-text="communityDraftPlayersError"></div>

                                <div class="min-h-0 flex-1 overflow-auto">
                                    <table class="min-w-full divide-y divide-slate-100 text-left">
                                        <thead class="sticky top-0 z-10 bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                                            <tr>
                                                <th scope="col" class="w-14 px-4 py-2.5">Rk</th>
                                                <th scope="col" class="whitespace-nowrap px-2 py-2.5 text-right">
                                                    <button type="button" class="ml-auto inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('drafted_overall_pick')">
                                                        <span>Drafted</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('drafted_overall_pick')"></span>
                                                    </button>
                                                </th>
                                                <th scope="col" class="min-w-56 px-3 py-2.5">
                                                    <button type="button" class="inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('name')">
                                                        <span>Player</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('name')"></span>
                                                    </button>
                                                </th>
                                                <th scope="col" class="whitespace-nowrap pl-1 pr-4 py-2.5 text-right">
                                                    <button type="button" class="ml-auto inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('age')">
                                                        <span>Age</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('age')"></span>
                                                    </button>
                                                </th>
                                                <th scope="col" class="whitespace-nowrap px-2 py-2.5 text-center">
                                                    <button type="button" class="inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('team')">
                                                        <span>Team</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('team')"></span>
                                                    </button>
                                                </th>
                                                <th scope="col" class="min-w-24 pl-5 pr-2 py-2.5">
                                                    <button type="button" class="inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('league')">
                                                        <span>League</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('league')"></span>
                                                    </button>
                                                </th>
                                                <th scope="col" class="whitespace-nowrap px-3 py-2.5 text-right">
                                                    <button type="button" class="ml-auto inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers('gp')">
                                                        <span>GP</span>
                                                        <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator('gp')"></span>
                                                    </button>
                                                </th>
                                                <template v-for="heading in communityDraftPlayerStatHeadings" :key="heading.key">
                                                    <th scope="col" class="whitespace-nowrap px-3 py-2.5 text-right">
                                                        <button type="button" class="ml-auto inline-flex items-center gap-1 transition hover:text-slate-800" @click="sortCommunityDraftPlayers(heading.key)">
                                                            <span v-text="heading.label || heading.key"></span>
                                                            <span class="text-[10px] text-blue-600" v-text="communityDraftPlayerSortIndicator(heading.key)"></span>
                                                        </button>
                                                    </th>
                                                </template>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-slate-100 bg-white text-sm">
                                            <template v-for="(player, index) in filteredCommunityDraftPlayers" :key="player.id || player.player_id || `${player.name}-${index}`">
                                                <tr class="transition-colors hover:bg-slate-50/80">
                                                    <td class="px-4 py-2.5 text-xs font-semibold text-slate-500" v-text="index + 1"></td>
                                                    <td class="whitespace-nowrap px-2 py-2.5 text-right text-[10px] font-semibold tabular-nums text-slate-600" v-text="communityDraftPlayerDraftedLabel(player)"></td>
                                                    <td class="px-3 py-2.5">
                                                        <div class="flex min-w-0 items-center gap-3">
                                                            <template v-if="player.avatar_url || player.head_shot_url">
                                                                <img :src="player.avatar_url || player.head_shot_url" alt="" class="h-8 w-8 shrink-0 rounded-full object-cover ring-1 ring-slate-200" loading="lazy">
                                                            </template>
                                                            <template v-if="!player.avatar_url && !player.head_shot_url">
                                                                <span class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-100 text-[10px] font-semibold text-slate-500 ring-1 ring-slate-200" v-text="communityDraftPlayerInitials(player)"></span>
                                                            </template>
                                                            <div class="min-w-0">
                                                                <div class="truncate text-sm font-semibold text-slate-900" v-text="player.name || player.full_name"></div>
                                                                <div class="mt-0.5 truncate text-[11px] text-slate-500">
                                                                    <span v-show="player.position || player.pos" v-text="player.position || player.pos"></span>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td class="whitespace-nowrap pl-1 pr-4 py-2.5 text-right text-xs font-semibold tabular-nums text-slate-700" v-text="communityDraftPlayerAge(player)"></td>
                                                    <td class="whitespace-nowrap px-2 py-2.5 text-center">
                                                        <span
                                                            class="inline-flex h-6 min-w-12 items-center justify-center rounded-md px-2 text-[10px] font-semibold tracking-wide text-white shadow-sm"
                                                            :style="communityDraftTeamBadgeStyle(player.team_abbrev || player.team)"
                                                            v-text="player.team_abbrev || player.team || '-'"
                                                        ></span>
                                                    </td>
                                                    <td class="whitespace-nowrap pl-5 pr-2 py-2.5 text-xs font-semibold text-slate-600" v-text="communityDraftPlayerLeagueName(player)"></td>
                                                    <td class="whitespace-nowrap px-3 py-2.5 text-right text-xs font-semibold tabular-nums text-slate-700" v-text="communityDraftPlayerGp(player)"></td>
                                                    <template v-for="heading in communityDraftPlayerStatHeadings" :key="`${player.id || player.player_id}-${heading.key}`">
                                                        <td class="whitespace-nowrap px-3 py-2.5 text-right text-xs font-semibold tabular-nums text-slate-700" v-text="communityDraftFormatValue(communityDraftPlayerValue(player, heading.key))"></td>
                                                    </template>
                                                </tr>
                                            </template>
                                            <tr v-show="!communityDraftPlayersLoading && communityDraftPlayerLoaded && filteredCommunityDraftPlayers.length === 0">
                                                <td :colspan="Math.max(7 + communityDraftPlayerStatHeadings.length, 7)" class="px-4 py-8 text-center text-sm text-slate-500">No players match this draft view.</td>
                                            </tr>
                                            <template v-for="index in (communityDraftPlayersLoading ? 6 : 0)" :key="`community-draft-players-loading-${index}`">
                                                <tr class="animate-pulse">
                                                    <td class="px-4 py-2.5"><div class="h-3 w-5 rounded-full bg-slate-200"></div></td>
                                                    <td class="px-2 py-2.5"><div class="ml-auto h-3 w-8 rounded-full bg-slate-100"></div></td>
                                                    <td class="px-3 py-2.5">
                                                        <div class="flex min-w-0 items-center gap-3">
                                                            <div class="h-8 w-8 shrink-0 rounded-full bg-slate-200"></div>
                                                            <div class="min-w-0 flex-1 space-y-2">
                                                                <div class="h-3 w-40 max-w-full rounded-full bg-slate-200"></div>
                                                                <div class="h-2 w-24 rounded-full bg-slate-100"></div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td class="px-3 py-2.5"><div class="ml-auto h-3 w-8 rounded-full bg-slate-100"></div></td>
                                                    <td class="px-2 py-2.5"><div class="mx-auto h-5 w-12 rounded-md bg-slate-100"></div></td>
                                                    <td class="px-4 py-2.5"><div class="h-3 w-16 rounded-full bg-slate-100"></div></td>
                                                    <td class="px-3 py-2.5"><div class="ml-auto h-3 w-8 rounded-full bg-slate-100"></div></td>
                                                    <template v-for="heading in communityDraftPlayerStatHeadings" :key="`community-draft-players-loading-${index}-${heading.key}`">
                                                        <td class="px-3 py-2.5"><div class="ml-auto h-3 w-8 rounded-full bg-slate-100"></div></td>
                                                    </template>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-show="activeLeagueTab === 'setup'" >
                    <h3 class="text-lg font-semibold">Setup</h3>
                    <p class="mt-1 text-sm" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'">
                        Community league configuration and Discord output options.
                    </p>

                    <template v-if="canEdit">
                        <div class="mt-5 max-w-xl rounded-lg border p-4" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'">
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <h4 class="text-sm font-semibold" :class="theme === 'dark' ? 'text-slate-200' : 'text-slate-800'">Team logos</h4>
                                    <p class="mt-1 text-xs" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'">Pull platform team logos into this league.</p>
                                </div>
                                <button
                                    type="button"
                                    @click="syncSelectedLeagueLogos()"
                                    :disabled="teamLogosSyncing || !selectedLeague?.teamLogoSyncUrl"
                                    class="inline-flex items-center justify-center rounded-md bg-slate-900 px-3 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300"
                                >
                                    <span v-show="!teamLogosSyncing">Sync Logos</span>
                                    <span v-show="teamLogosSyncing">Syncing...</span>
                                </button>
                            </div>
                            <p v-show="teamLogosMessage" v-text="teamLogosMessage" class="mt-2 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-600'"></p>
                            <p v-show="teamLogosError" v-text="teamLogosError" class="mt-2 text-xs text-red-600"></p>
                            <p v-show="!selectedLeague?.teamLogoSyncUrl" class="mt-2 text-xs" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'">Logo sync is available for Fantrax and Yahoo leagues.</p>
                        </div>

                        <div class="mt-5 max-w-xl rounded-lg border p-4" :class="theme === 'dark' ? 'border-slate-800 bg-slate-950' : 'border-slate-200 bg-white'">
                            <div class="flex items-center justify-between gap-3">
                                <label class="text-sm font-medium" :class="theme === 'dark' ? 'text-slate-200' : 'text-slate-700'" for="community-setup-transactions-channel-combobox">Transactions channel</label>
                                <span class="text-[11px]" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-400'" v-text="draftChannelOptions.length + ' loaded'"></span>
                            </div>
                            <div v-show="draftOptionsLoading" class="mt-2 text-xs" :class="theme === 'dark' ? 'text-slate-400' : 'text-slate-500'">Loading league options...</div>
                            <div v-show="draftOptionsError" class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-700" v-text="draftOptionsError"></div>
                            <div class="relative mt-2" @click.stop>
                                <input
                                    id="community-setup-transactions-channel-combobox"
                                    type="text"
                                    v-model="transactionsChannelQuery"
                                    @focus="transactionsChannelOpen = true"
                                    @click="transactionsChannelOpen = true"
                                    @input="transactionsChannelId = ''; transactionsChannelOpen = true"
                                    @keydown.escape.prevent.stop="transactionsChannelOpen = false"
                                    placeholder="None"
                                    autocomplete="off"
                                    class="block w-full rounded-md border-slate-200 pr-9 text-sm text-slate-900 focus:border-blue-500 focus:ring-blue-500 disabled:bg-slate-50 disabled:text-slate-400"
                                    :disabled="!draftDiscordConnected"
                                >
                                <button
                                    type="button"
                                    @click="transactionsChannelOpen = !transactionsChannelOpen"
                                    class="absolute inset-y-0 right-0 flex items-center rounded-r-md px-2 text-slate-400"
                                    :disabled="!draftDiscordConnected"
                                >
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                                    </svg>
                                </button>

                                <div  v-show="transactionsChannelOpen"  v-outside="() => { transactionsChannelOpen = false }" class="absolute z-30 mt-1 max-h-48 w-full overflow-auto rounded-md bg-white p-1 text-sm shadow-lg ring-1 ring-black/5">
                                    <button type="button" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="selectTransactionsChannel({ id: '', name: '' })">
                                        None
                                    </button>
                                    <template v-for="channel in filteredTransactionsChannels" :key="channel.id">
                                        <button type="button" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="selectTransactionsChannel(channel)">
                                            <span class="truncate">#<span v-text="channel.name"></span></span>
                                        </button>
                                    </template>
                                    <div v-show="!transactionsChannelQuery && draftChannelOptions.length === 0" class="px-3 py-2 text-xs text-slate-500" v-text="draftChannelsMessage || 'No text channels returned for this Discord server.'"></div>
                                    <button type="button" v-show="transactionsChannelQuery && filteredTransactionsChannels.length === 0" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="transactionsChannelOpen = false">
                                        Create #<span v-text="transactionsChannelQuery.replace(/^#/, '')"></span>
                                    </button>
                                </div>
                            </div>

                            <div class="mt-2 flex items-center justify-between gap-3">
                                <p class="text-[11px]" :class="theme === 'dark' ? 'text-slate-500' : 'text-slate-500'" v-text="draftDiscordConnected ? 'New names create a text channel.' : 'Connect a Discord server first.'"></p>
                                <button type="button" @click="saveTransactionsChannel()" :disabled="transactionsChannelSaving || !draftDiscordConnected" class="rounded-md bg-slate-900 px-2.5 py-1.5 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300">
                                    <span v-show="!transactionsChannelSaving">Save</span>
                                    <span v-show="transactionsChannelSaving">Saving...</span>
                                </button>
                            </div>
                            <p v-show="transactionsChannelMessage" v-text="transactionsChannelMessage" class="mt-2 text-[11px]" :class="transactionsChannelMessage.includes('Could not') ? 'text-red-600' : (theme === 'dark' ? 'text-slate-400' : 'text-slate-500')"></p>
                        </div>
                    </template><template v-else>
                        <div class="mt-5 max-w-xl rounded-lg border border-dashed p-4 text-sm" :class="theme === 'dark' ? 'border-slate-800 text-slate-400' : 'border-slate-300 text-slate-600'">
                            League setup options are available to league managers.
                        </div>
                    </template>
                </div>
            </section>
    <template v-if="canEdit">
        <WorkspaceDialog v-model="rosterShareOpen" :theme="theme" :show-header="false" title="Roster share links">
            <div class="border-b border-slate-200 px-6 py-5">
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h3 id="community-roster-share-title" class="text-base font-semibold text-slate-900">Roster Share</h3>
                        <p class="mt-1 truncate text-sm text-slate-500" v-text="rosterShareTeam?.name || 'Selected team'"></p>
                    </div>
                    <button type="button" @click="rosterShareOpen = false" aria-label="Close roster share" class="rounded-md p-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-200">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                            <path fill-rule="evenodd" d="M5.22 5.22a.75.75 0 0 1 1.06 0L10 8.94l3.72-3.72a.75.75 0 1 1 1.06 1.06L11.06 10l3.72 3.72a.75.75 0 1 1-1.06 1.06L10 11.06l-3.72 3.72a.75.75 0 1 1-1.06-1.06L8.94 10 5.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                        </svg>
                    </button>
                </div>
            </div>

            <div class="min-h-0 flex-1 overflow-y-auto px-6 py-5">
                <div v-show="rosterShareError" v-text="rosterShareError" class="mb-4 rounded-lg border border-rose-100 bg-rose-50 px-3 py-2 text-sm text-rose-700"></div>
                <div v-show="rosterShareMessage" v-text="rosterShareMessage" class="mb-4 rounded-lg border border-emerald-100 bg-emerald-50 px-3 py-2 text-sm text-emerald-700"></div>

                <button type="button" @click="createRosterShareLink()" :disabled="rosterShareSaving || rosterShareLoading" class="mb-5 inline-flex h-9 items-center gap-2 rounded-md bg-slate-900 px-3 text-sm font-semibold text-white hover:bg-slate-700 disabled:cursor-wait disabled:opacity-60">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                        <path d="M10 3.25a.75.75 0 0 1 .75.75v5.25H16a.75.75 0 0 1 0 1.5h-5.25V16a.75.75 0 0 1-1.5 0v-5.25H4a.75.75 0 0 1 0-1.5h5.25V4a.75.75 0 0 1 .75-.75Z"/>
                    </svg>
                    <span>Create URL</span>
                </button>

                <div v-show="rosterShareLoading" class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-5 text-sm text-slate-500">Loading share URLs...</div>
                <div v-show="!rosterShareLoading && rosterShareLinks.length === 0" class="rounded-lg border border-slate-200 bg-slate-50 px-4 py-5 text-sm text-slate-500">No roster URLs have been created for this team.</div>

                <div v-show="!rosterShareLoading && rosterShareLinks.length > 0" class="space-y-3">
                    <template v-for="link in rosterShareLinks" :key="link.id">
                        <div class="rounded-lg border border-slate-200 bg-white px-4 py-3 shadow-sm">
                            <div class="flex items-center justify-between gap-4">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-semibold text-slate-900" v-text="link.label || 'Roster share'"></div>
                                    <div class="mt-0.5 truncate text-[11px] text-slate-500" v-text="link.expires_at ? `Expires ${new Date(link.expires_at).toLocaleDateString()}` : 'No expiration shown'"></div>
                                </div>
                                <label class="inline-flex shrink-0 items-center gap-2 text-xs font-semibold text-slate-700">
                                    <span>Public</span>
                                    <button type="button" @click="updateRosterShareLink(link, { is_public: !link.is_public })" :disabled="rosterShareSaving || link.revoked_at" :aria-pressed="link.is_public ? 'true' : 'false'" class="relative inline-flex h-5 w-9 items-center rounded-full transition disabled:cursor-not-allowed disabled:opacity-50" :class="link.is_public ? 'bg-indigo-600' : 'bg-slate-200'">
                                        <span class="sr-only">Toggle public roster URL</span>
                                        <span class="inline-block h-4 w-4 rounded-full bg-white shadow transition" :class="link.is_public ? 'translate-x-4' : 'translate-x-0.5'"></span>
                                    </button>
                                </label>
                            </div>

                            <div class="mt-3 flex items-center gap-2">
                                <input type="text" readonly :value="link.url" class="min-w-0 flex-1 rounded-md border-slate-200 bg-slate-50 text-xs text-slate-600 focus:border-indigo-500 focus:ring-indigo-500">
                                <button type="button" @click="copyRosterShareLink(link)" :disabled="!link.copy_enabled" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-600 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-40" aria-label="Copy public roster URL">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                                        <path d="M7 3.5A2.5 2.5 0 0 1 9.5 1h5A2.5 2.5 0 0 1 17 3.5v8A2.5 2.5 0 0 1 14.5 14h-5A2.5 2.5 0 0 1 7 11.5v-8Z"/>
                                        <path d="M3 7.5A2.5 2.5 0 0 1 5.5 5H6v6.5A3.5 3.5 0 0 0 9.5 15H13v.5A2.5 2.5 0 0 1 10.5 18h-5A2.5 2.5 0 0 1 3 15.5v-8Z"/>
                                    </svg>
                                </button>
                                <button type="button" @click="revokeRosterShareLink(link)" :disabled="rosterShareSaving || link.revoked_at" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-500 hover:border-rose-200 hover:bg-rose-50 hover:text-rose-700 disabled:cursor-not-allowed disabled:opacity-40" aria-label="Revoke public roster URL">
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M8.75 3.5a1.25 1.25 0 0 1 2.5 0h3.5a.75.75 0 0 1 0 1.5H14v10.25A2.75 2.75 0 0 1 11.25 18h-2.5A2.75 2.75 0 0 1 6 15.25V5h-.75a.75.75 0 0 1 0-1.5h3.5ZM8 5v10.25c0 .69.56 1.25 1.25 1.25h1.5c.69 0 1.25-.56 1.25-1.25V5H8Z" clip-rule="evenodd"/>
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </template>
                </div>
            </div>
        </WorkspaceDialog>

        <WorkspaceDialog v-model="draftOptionsOpen" :theme="theme" :show-header="false" title="League options">
            <div class="flex items-center justify-between border-b border-slate-200 px-5 py-4">
                <h2 id="community-draft-options-title" class="text-base font-semibold text-slate-950">Draft Options</h2>
                <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-md text-slate-500 transition hover:bg-slate-100 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-blue-600" @click="draftOptionsOpen = false" aria-label="Close draft options">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-5 w-5" aria-hidden="true">
                        <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 1 0-1.06-1.06L10 8.94 6.28 5.22Z"/>
                    </svg>
                </button>
            </div>

            <div class="flex-1 divide-y divide-slate-200 overflow-y-auto px-5">
                <section class="py-4">
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Sync</div>
                    <div class="mt-3 flex items-center justify-between gap-3 rounded-lg bg-slate-50 px-3 py-3">
                        <span class="text-sm font-medium text-slate-700">Sync Draft</span>
                        <button
                            type="button"
                            role="switch"
                            class="relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors duration-200 ease-out focus:outline-none focus:ring-2 focus:ring-blue-600 focus:ring-offset-2"
                            :class="[
                                draftSyncEnabled ? 'bg-blue-600' : 'bg-slate-300',
                                draftSyncSaving ? 'cursor-wait opacity-70' : ''
                            ]"
                            :aria-checked="draftSyncEnabled ? 'true' : 'false'"
                            :disabled="draftSyncSaving || !draftSettingsActionUrl"
                            @click="toggleDraftSync()"
                        >
                            <span class="sr-only">Sync Draft</span>
                            <span
                                class="inline-block h-5 w-5 rounded-full bg-white shadow transition-transform duration-200 ease-out"
                                :class="draftSyncEnabled ? 'translate-x-5' : 'translate-x-0.5'"
                            ></span>
                        </button>
                    </div>
                </section>

                <section class="py-4">
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Clock</div>
                    <div class="mt-3 space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <div v-show="draftOptionsLoading" class="text-xs font-medium text-slate-500">Loading draft options...</div>
                        <div v-show="draftOptionsError" class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-700" v-text="draftOptionsError"></div>

                        <div class="rounded-lg border border-slate-200 bg-white px-3 py-3">
                            <div class="grid gap-3 sm:grid-cols-3">
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-600">Hours</span>
                                    <input type="number" min="0" max="24" step="1" inputmode="numeric" v-model.number="draftPickClockHours" class="mt-1 block w-full rounded-lg border-0 bg-white py-2 text-sm text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-blue-600">
                                </label>
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-600">Minutes</span>
                                    <input type="number" min="0" max="59" step="1" inputmode="numeric" v-model.number="draftPickClockMinutes" class="mt-1 block w-full rounded-lg border-0 bg-white py-2 text-sm text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-blue-600">
                                </label>
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-600">Seconds</span>
                                    <input type="number" min="0" max="59" step="1" inputmode="numeric" v-model.number="draftPickClockSeconds" class="mt-1 block w-full rounded-lg border-0 bg-white py-2 text-sm text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-blue-600">
                                </label>
                            </div>
                            <div class="mt-4">
                                <label class="block">
                                    <span class="text-xs font-semibold text-slate-600">Pause seconds</span>
                                    <input type="number" min="0" max="3600" step="1" inputmode="numeric" v-model.number="draftPauseSeconds" class="mt-1 block w-full rounded-lg border-0 bg-white py-2 text-sm text-slate-900 shadow-sm ring-1 ring-inset ring-slate-300 focus:ring-2 focus:ring-blue-600">
                                </label>
                            </div>
                            <label class="mt-4 flex items-center gap-3 rounded-lg bg-slate-50 px-3 py-2 ring-1 ring-slate-200">
                                <input type="checkbox" v-model="draftAutoPickEnabled" class="rounded border-slate-300 text-blue-600 focus:ring-blue-600">
                                <span class="text-sm font-medium text-slate-700">Enable auto-pick</span>
                            </label>
                            <div class="mt-3 min-h-5 text-xs">
                                <span v-show="draftTimerMessage" v-text="draftTimerMessage" :class="draftTimerMessage.includes('Could not') ? 'text-red-600' : 'text-emerald-700'"></span>
                                <span v-show="!draftTimerCanUpdate && !draftTimerMessage" class="text-slate-500">Connect a draft before saving timer settings.</span>
                            </div>
                            <button type="button" class="mt-2 inline-flex w-full items-center justify-center rounded-lg bg-blue-600 px-3 py-2 text-sm font-semibold text-white shadow-sm transition-colors hover:bg-blue-500 disabled:cursor-not-allowed disabled:opacity-60" @click="saveDraftTimerSettings()" :disabled="draftTimerSaving || !draftTimerCanUpdate">
                                <span v-show="!draftTimerSaving">Save draft settings</span>
                                <span v-show="draftTimerSaving">Saving...</span>
                            </button>
                        </div>
                    </div>
                </section>

                <section class="py-4">
                    <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Discord</div>
                    <div class="mt-3 space-y-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
                        <div class="rounded-lg border border-slate-200 bg-white px-3 py-3">
                            <div class="flex items-center justify-between gap-3">
                                <label class="text-sm font-medium text-slate-700" for="community-draft-channel-combobox">Draft pick channel</label>
                                <span class="text-[11px] text-slate-400" v-text="draftChannelOptions.length + ' loaded'"></span>
                            </div>
                            <div class="relative mt-2" @click.stop>
                                <input
                                    id="community-draft-channel-combobox"
                                    type="text"
                                    v-model="draftChannelQuery"
                                    @focus="draftChannelOpen = true"
                                    @click="draftChannelOpen = true"
                                    @input="draftChannelId = ''; draftChannelOpen = true"
                                    @keydown.escape.prevent.stop="draftChannelOpen = false"
                                    placeholder="None"
                                    autocomplete="off"
                                    class="block w-full rounded-md border-slate-200 pr-9 text-sm text-slate-900 focus:border-blue-500 focus:ring-blue-500 disabled:bg-slate-50 disabled:text-slate-400"
                                    :disabled="!draftDiscordConnected"
                                >
                                <button
                                    type="button"
                                    @click="draftChannelOpen = !draftChannelOpen"
                                    class="absolute inset-y-0 right-0 flex items-center rounded-r-md px-2 text-slate-400"
                                    :disabled="!draftDiscordConnected"
                                >
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                                    </svg>
                                </button>

                                <div  v-show="draftChannelOpen"  v-outside="() => { draftChannelOpen = false }" class="absolute z-30 mt-1 max-h-48 w-full overflow-auto rounded-md bg-white p-1 text-sm shadow-lg ring-1 ring-black/5">
                                    <button type="button" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="selectDraftChannel({ id: '', name: '' })">
                                        None
                                    </button>
                                    <template v-for="channel in filteredDraftChannels" :key="channel.id">
                                        <button type="button" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="selectDraftChannel(channel)">
                                            <span class="truncate">#<span v-text="channel.name"></span></span>
                                        </button>
                                    </template>
                                    <div v-show="!draftChannelQuery && draftChannelOptions.length === 0" class="px-3 py-2 text-xs text-slate-500" v-text="draftChannelsMessage || 'No text channels returned for this Discord server.'"></div>
                                    <button type="button" v-show="draftChannelQuery && filteredDraftChannels.length === 0" class="flex w-full items-center rounded-md px-3 py-2 text-left text-slate-700 hover:bg-blue-600 hover:text-white" @click="draftChannelOpen = false">
                                        Create #<span v-text="draftChannelQuery.replace(/^#/, '')"></span>
                                    </button>
                                </div>
                            </div>

                            <div class="mt-3 grid gap-2">
                                <label class="flex items-center gap-3 rounded-lg bg-slate-50 px-3 py-2 ring-1 ring-slate-200">
                                    <input type="checkbox" v-model="draftAnnounceOtc" :disabled="!draftDiscordConnected" class="rounded border-slate-300 text-blue-600 focus:ring-blue-600 disabled:cursor-not-allowed disabled:opacity-60">
                                    <span class="text-sm font-medium text-slate-700">Announce OTC</span>
                                </label>
                                <label class="flex items-center gap-3 rounded-lg bg-slate-50 px-3 py-2 ring-1 ring-slate-200">
                                    <input type="checkbox" v-model="draftAnnounceOnDeck" :disabled="!draftDiscordConnected" class="rounded border-slate-300 text-blue-600 focus:ring-blue-600 disabled:cursor-not-allowed disabled:opacity-60">
                                    <span class="text-sm font-medium text-slate-700">Announce On Deck</span>
                                </label>
                            </div>

                            <div class="mt-2 flex items-center justify-between gap-3">
                                <p class="text-[11px] text-slate-500" v-text="draftDiscordConnected ? 'New names create a text channel.' : 'Connect a Discord server first.'"></p>
                                <button type="button" @click="saveDraftChannel()" :disabled="draftChannelSaving || !draftDiscordConnected" class="rounded-md bg-slate-900 px-2.5 py-1.5 text-xs font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300">
                                    <span v-show="!draftChannelSaving">Save</span>
                                    <span v-show="draftChannelSaving">Saving...</span>
                                </button>
                            </div>
                            <p v-show="draftChannelMessage" v-text="draftChannelMessage" class="mt-2 text-[11px] text-slate-500"></p>
                        </div>
                    </div>
                </section>

                <template v-for="(items, section) in optionGroups" :key="section">
                    <section class="py-4">
                        <div class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{{ section }}</div>
                        <div class="mt-2 space-y-1">
                            <template v-for="item in items" :key="item">
                                <button type="button" class="flex w-full items-center justify-between gap-3 rounded-lg px-2 py-2 text-left transition hover:bg-slate-50">
                                    <span class="text-sm font-semibold text-slate-800">{{ item }}</span>
                                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4 shrink-0 text-slate-400" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M7.22 4.22a.75.75 0 0 1 1.06 0l5.25 5.25a.75.75 0 0 1 0 1.06l-5.25 5.25a.75.75 0 1 1-1.06-1.06L11.94 10 7.22 5.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd"/>
                                    </svg>
                                </button>
                            </template>
                        </div>
                    </section>
                </template>
            </div>
        </WorkspaceDialog>
    </template>


</template>
