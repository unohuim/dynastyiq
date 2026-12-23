<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import RosterSheet from './RosterSheet.vue';
import { createLeagueState } from './league-state';
import { rosterValue, sortRosterRows } from './shared-roster';

defineOptions({ layout: AppLayout });
const props = defineProps(['league', 'team', 'teams', 'rosterStats', 'ownedDraftPicks', 'publicLockedTeamId',
    'refreshUrl', 'customCap', 'salaryCap', 'capLimitsBySeason', 'capAdjustmentsByTeam', 'maxActiveBuyouts', 'maxActiveRetentions',
    'buyoutExtraPayoutYear', 'retentionExtraPayoutYear', 'fantraxContractCodes', 'fantraxContractCodeDefinitions']);
const refreshedPayload = ref(null);
const refreshPending = ref(Boolean(props.refreshUrl));
const refreshError = ref('');
const page = computed(() => ({ ...props, ...(refreshedPayload.value ?? {}) }));
let refreshController;
async function refreshRoster() {
    if (!props.refreshUrl) return;
    refreshController?.abort();
    const controller = new AbortController();
    refreshController = controller;
    refreshPending.value = true;
    refreshError.value = '';
    try {
        const response = await fetch(props.refreshUrl, {
            method: 'POST', credentials: 'same-origin', signal: controller.signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
        });
        const data = await response.json();
        if (!response.ok || !Array.isArray(data.teams) || data.teams.length !== 1
            || String(data.teams[0].id) !== String(props.publicLockedTeamId)
            || !Array.isArray(data.rosterStats?.groups) || !Array.isArray(data.ownedDraftPicks)) {
            throw new Error('Refresh unavailable');
        }
        if (!controller.signal.aborted) refreshedPayload.value = data;
    } catch (error) {
        if (!controller.signal.aborted) refreshError.value = 'Unable to load the latest roster and draft picks from Fantrax.';
    } finally {
        if (refreshController === controller) refreshPending.value = false;
    }
}
onMounted(refreshRoster);
onBeforeUnmount(() => refreshController?.abort());
watch(() => [props.refreshUrl, props.publicLockedTeamId], () => {
    refreshController?.abort();
    refreshedPayload.value = null;
    refreshError.value = '';
    refreshPending.value = Boolean(props.refreshUrl);
    refreshRoster();
});
const activeTab = ref('players');
const capLoading = ref(false);
let capLoadingTimer;
function clearCapLoading() {
    clearTimeout(capLoadingTimer);
    capLoadingTimer = undefined;
    capLoading.value = false;
}
function selectTab(tab) {
    if (tab === activeTab.value) return;
    clearCapLoading();
    activeTab.value = tab;
    if (tab === 'cap') {
        capLoading.value = true;
        capLoadingTimer = setTimeout(clearCapLoading, 200);
    }
}
onBeforeUnmount(clearCapLoading);
const sorts = reactive({});
const openSections = reactive({ pro: true, minors: false, picks: false });
const capState = computed(() => {
    const state = reactive(createLeagueState({ ...page.value, currentUserId: null,
        capSettingsUpdateUrl: '', capProjectionsUpdateUrl: '', canEditLeagueSettings: false, canManageLeague: false,
    }, { nextTick, notify: () => {}, logosChanged: () => {}, loadStats: () => {},
        request: async () => { throw new Error('Shared rosters are read-only.'); } }));
    const teamId = String(props.publicLockedTeamId ?? props.team?.platform_team_id ?? '');
    state.teams = state.teams.filter(team => String(team.id) === teamId);
    state.publicLockedTeamId = teamId;
    state.capTeamId = teamId;
    state.playersPayloadLoaded = true;
    state.capView = 'sheet';
    return state;
});
const initials = computed(() => String(page.value.team?.name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map(word => word[0]).join('') || '?');
const season = computed(() => String(page.value.rosterStats?.season ?? ''));
const pickGroups = computed(() => {
    const groups = new Map();
    for (const pick of page.value.ownedDraftPicks ?? []) {
        const label = `${pick.year ?? 'Year not recorded'} · ${pick.draft_name}`;
        if (!groups.has(label)) groups.set(label, []);
        groups.get(label).push(pick);
    }
    return [...groups].map(([label, picks]) => ({ label, picks }));
});
const capPlayersById = computed(() => new Map((capState.value.capTeam?.players ?? []).map(player => [String(player.id), player])));
const displayGroups = computed(() => (page.value.rosterStats?.groups ?? []).map(group => {
    const columns = [{ key: 'name', label: 'Player' }, { key: 'position', label: 'Pos' }, { key: 'age', label: 'Age' },
        ...(activeTab.value === 'players' ? group.headings : capState.value.capSeasonColumns.map(column => ({ ...column, key: `season:${column.key}` })))];
    const sort = sorts[group.key] ?? { key: 'roster', direction: 'asc' };
    const players = group.players.filter(player => activeTab.value === 'players' || capPlayersById.value.has(String(player.id)))
        .map(player => ({ ...capPlayersById.value.get(String(player.id)), ...player,
            stats: { ...player.stats, ...Object.fromEntries(capState.value.capSeasonColumns.map(column => {
                const contract = capState.value.capSeasonForPlayer(capPlayersById.value.get(String(player.id)) ?? player, column.key);
                const projection = capState.value.capProjectionForPlayer(capPlayersById.value.get(String(player.id)) ?? player, column.key);
                return [`season:${column.key}`, contract?.cap_hit ?? projection?.projected_cap_hit ?? projection?.projected_aav ?? null];
            })) } }));
    return { ...group, columns, sort, rows: sortRosterRows(players, sort.key, sort.direction),
        count: new Set(group.players.map(player => player.id)).size };
}));
const rosterSections = computed(() => [
    { key: 'pro', label: 'Pro Roster', keys: ['skater', 'goalie'] },
    { key: 'minors', label: 'Minor League', keys: ['minor', 'minor_goalie'] },
].map(section => ({ ...section, groups: displayGroups.value.filter(group => section.keys.includes(group.key)) })));
function setSort(group, key) {
    if (key === 'player') key = 'name';
    if (key !== 'roster' && !group.columns.some(column => column.key === key)) return;
    const current = sorts[group.key];
    const direction = current?.key === key
        ? current.direction === 'asc' ? 'desc' : 'asc' : ['name', 'position', 'roster'].includes(key) ? 'asc' : 'desc';
    sorts[group.key] = { key, direction };
}
function context(player) {
    return [player.league, player.team, player.source === 'provider' ? 'Provider totals' : null].filter(Boolean).join(' · ');
}
function moveTab(event) {
    selectTab(event.key === 'Home' ? 'players' : event.key === 'End' ? 'cap'
        : activeTab.value === 'players' ? 'cap' : 'players');
    nextTick(() => document.getElementById(`shared-${activeTab.value}-tab`)?.focus());
}
watch(() => props.publicLockedTeamId, () => {
    clearCapLoading();
    activeTab.value = 'players';
    openSections.pro = true;
    openSections.minors = false;
    openSections.picks = false;
    Object.keys(sorts).forEach(key => delete sorts[key]);
});
</script>

<template>
    <Head :title="`${page.team.name} · Shared Roster`"><meta name="robots" content="noindex,nofollow"/></Head>
    <main class="mx-auto min-h-screen w-full max-w-7xl min-w-0 space-y-4 overflow-x-clip px-2 py-4 pb-24 text-slate-100 sm:px-6 md:pb-8 lg:px-8" data-shared-roster-shell>
        <header class="flex min-w-0 items-center gap-3 px-1 sm:gap-4">
            <div class="flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-cyan-300/20 bg-[#112b3c] text-xs font-semibold text-cyan-100 sm:size-16"><img v-if="page.team.avatar_url || page.team.logo_url" :src="page.team.avatar_url || page.team.logo_url" alt="" class="size-full object-cover"/><span v-else>{{ initials }}</span></div>
            <div class="min-w-0 flex-1"><p class="text-[9px] font-semibold uppercase tracking-[0.18em] text-cyan-300">Shared Roster</p><h1 class="mt-0.5 break-words text-xl font-semibold text-white sm:text-3xl">{{ page.team.name }}</h1><p class="mt-1 truncate text-xs text-slate-400">{{ page.league.name }} · {{ page.league.platform }}</p><p role="status" aria-live="polite" class="sr-only">{{ capLoading ? 'Preparing cap sheet…' : '' }}</p></div>
        </header>
        <section v-if="refreshPending || refreshError" class="overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" :aria-busy="refreshPending" data-shared-roster-loading>
            <div class="border-b border-[#254052] bg-[#102a3b] px-3 py-3">
                <p :role="refreshError ? 'alert' : 'status'" class="text-sm font-medium text-cyan-100">{{ refreshError || 'Loading the latest roster and draft picks…' }}</p>
                <p class="mt-1 text-xs text-slate-400">{{ refreshError ? 'Fresh data is required before this roster can be displayed.' : 'Retrieving current ownership, roster slots and future picks from Fantrax.' }}</p>
                <button v-if="refreshError" type="button" class="mt-3 rounded-lg border border-cyan-300/30 bg-cyan-400/10 px-4 py-2 text-xs font-semibold text-cyan-100 transition-colors duration-150 hover:bg-cyan-400/20 focus-visible:ring-2 focus-visible:ring-cyan-300 motion-reduce:transition-none" @click="refreshRoster">Retry</button>
            </div>
            <div v-if="refreshPending" aria-hidden="true" class="divide-y divide-[#1c3546]">
                <div v-for="row in 8" :key="row" class="flex items-center gap-3 px-3 py-2">
                    <span class="size-6 shrink-0 animate-pulse rounded-full bg-slate-600/40 motion-reduce:animate-none"></span>
                    <div class="mr-auto space-y-1.5"><span class="block h-2.5 w-28 animate-pulse rounded bg-slate-600/40 motion-reduce:animate-none"></span><span class="block h-2 w-14 animate-pulse rounded bg-slate-700/50 motion-reduce:animate-none"></span></div>
                    <span v-for="cell in 3" :key="cell" class="h-3 w-10 animate-pulse rounded-sm bg-slate-600/40 ring-1 ring-cyan-300/10 motion-reduce:animate-none"></span>
                </div>
            </div>
        </section>
        <template v-else>
        <div role="tablist" aria-label="Shared roster sections" class="flex gap-1 rounded-lg border border-[#254153] bg-[#071621] p-1">
            <button v-for="tab in ['players', 'cap']" :id="`shared-${tab}-tab`" :key="tab" type="button" role="tab" :aria-selected="activeTab === tab" :tabindex="activeTab === tab ? 0 : -1" :aria-controls="`shared-${tab}-panel`" class="rounded-md px-4 py-2 text-xs font-semibold capitalize transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300" :class="activeTab === tab ? 'bg-[#15374c] text-cyan-100' : 'text-slate-400 hover:text-white'" @click="selectTab(tab)" @keydown.right.prevent="moveTab" @keydown.left.prevent="moveTab" @keydown.home.prevent="moveTab" @keydown.end.prevent="moveTab">{{ tab === 'players' ? 'Stats' : 'Cap' }}</button>
        </div>
        <div :id="`shared-${activeTab}-panel`" role="tabpanel" :aria-busy="capLoading" :aria-labelledby="`shared-${activeTab}-tab`" class="space-y-4">
            <section class="overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" data-shared-draft-picks>
                <h2><button id="shared-roster-picks-toggle" type="button" :aria-expanded="openSections.picks" aria-controls="shared-roster-picks-panel" class="flex min-h-11 w-full items-center gap-2 bg-[#102a3b] px-3 py-2.5 text-left text-sm font-semibold focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-cyan-300" @click="openSections.picks = !openSections.picks">Owned Draft Picks <span class="text-[10px] font-normal tabular-nums text-cyan-200">{{ page.ownedDraftPicks?.length ?? 0 }}</span><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="ml-auto size-4 text-slate-400 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-180': openSections.picks }"><path d="m6 9 6 6 6-6" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button></h2>
                <Transition enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" leave-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" enter-from-class="grid-rows-[0fr] opacity-0" enter-to-class="grid-rows-[1fr] opacity-100" leave-from-class="grid-rows-[1fr] opacity-100" leave-to-class="grid-rows-[0fr] opacity-0">
                    <div v-show="openSections.picks" id="shared-roster-picks-panel" role="region" aria-labelledby="shared-roster-picks-toggle" :aria-hidden="!openSections.picks" :inert="!openSections.picks || undefined" class="grid"><div class="min-h-0 overflow-hidden divide-y divide-[#1c3546]"><div v-for="group in pickGroups" :key="group.label" class="px-3 py-3"><h3 class="mb-2 break-words text-[10px] text-slate-400">{{ group.label }}</h3><ul class="flex flex-wrap gap-2"><li v-for="pick in group.picks" :key="pick.id" class="max-w-full rounded-lg border border-[#2a4a5f] bg-[#102b3d] px-2.5 py-1.5 text-[11px]"><span class="font-semibold text-cyan-100">Round {{ pick.round ?? 'TBD' }}</span><span v-if="pick.pick != null" class="ml-1 text-slate-400">Pick {{ pick.pick }}</span><span v-if="pick.overall_pick != null" class="ml-1 text-slate-400">#{{ pick.overall_pick }} overall</span><span v-if="pick.original_team" class="mt-0.5 block break-words text-[9px] text-slate-400">Originally {{ pick.original_team }}</span></li></ul></div><p v-if="!pickGroups.length" class="px-3 py-4 text-xs text-slate-400">No owned, unspent draft picks are saved for this team.</p></div></div>
                </Transition>
            </section>
            <div class="px-1"><div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-sm font-semibold">{{ activeTab === 'players' ? 'Player stats' : 'Player contracts' }}</h2><span class="text-[10px] tabular-nums text-cyan-200">{{ season.slice(0, 4) }}–{{ season.slice(6) }} · Regular season</span></div><p v-if="activeTab === 'players'" class="mt-1 text-[10px] text-slate-400">Scouting totals, not roster-earned points. Provider totals labelled. Minor stats retain their league/team. — means unavailable.</p><p v-if="activeTab === 'players' && !page.rosterStats.configured" class="mt-2 text-xs text-amber-200">League scoring categories are not configured or mapped yet.</p></div>
            <section v-for="section in rosterSections" :key="section.key" :data-roster-section="section.key" class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]">
                <h2>
                    <button :id="`shared-roster-${section.key}-toggle`" type="button" :aria-expanded="openSections[section.key]" :aria-controls="`shared-roster-${section.key}-panel`" class="flex min-h-11 w-full items-center justify-between gap-3 bg-[#102a3b] px-3 py-2.5 text-left text-sm font-semibold transition-colors duration-150 hover:bg-[#15374c] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-cyan-300 motion-reduce:transition-none" @click="openSections[section.key] = !openSections[section.key]">
                        {{ section.label }}
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="size-4 shrink-0 text-slate-400 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-180': openSections[section.key] }"><path d="m6 9 6 6 6-6" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                </h2>
                <Transition enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" leave-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" enter-from-class="grid-rows-[0fr] opacity-0" enter-to-class="grid-rows-[1fr] opacity-100" leave-from-class="grid-rows-[1fr] opacity-100" leave-to-class="grid-rows-[0fr] opacity-0">
                    <div v-show="openSections[section.key]" :id="`shared-roster-${section.key}-panel`" role="region" :aria-labelledby="`shared-roster-${section.key}-toggle`" :aria-hidden="!openSections[section.key]" :inert="!openSections[section.key] || undefined" class="grid">
                        <div class="min-h-0 overflow-hidden">
                            <section v-for="group in section.groups" :key="group.key" :aria-label="group.label" :data-roster-group="group.key" class="min-w-0 overflow-hidden border-t border-[#254052] bg-[#0b1e2b]">
                                <header class="flex items-center justify-between gap-2 border-b border-[#254052] bg-[#102a3b] px-3 py-2.5">
                                    <h3 class="text-xs font-semibold">{{ group.label }} <span class="ml-1 text-[10px] font-normal text-cyan-200">{{ group.count }}</span></h3>
                                    <button v-if="group.sort.key !== 'roster'" type="button" :aria-label="`Reset ${group.label} to roster order`" class="text-[10px] text-cyan-200 focus-visible:ring-2 focus-visible:ring-cyan-300" @click="setSort(group, 'roster')">Roster order</button>
                                </header>
                                <RosterSheet :loading="capLoading" :state="capState" :mode="activeTab === 'players' ? 'stats' : 'cap'" :players="group.rows" :stat-columns="group.headings" :stat-value="(player, key) => rosterValue(player, group.headings.find(column => column.key === key) ?? { key })" :context-text="context" :group-label="group.label" controlled-sort :order-key="group.sort.key === 'name' ? 'player' : group.sort.key" :order-direction="group.sort.direction" :group-minors="false" @sort="key => setSort(group, key)"/>
                            </section>
                        </div>
                    </div>
                </Transition>
            </section>
        </div>
        </template>
    </main>
</template>
