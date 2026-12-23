<script setup>
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import SharedRosterCap from './SharedRosterCap.vue';
import { createLeagueState } from './league-state';
import { rosterValue, sortRosterRows } from './shared-roster';

defineOptions({ layout: AppLayout });
const props = defineProps(['league', 'team', 'teams', 'rosterStats', 'ownedDraftPicks', 'publicLockedTeamId',
    'customCap', 'salaryCap', 'capLimitsBySeason', 'capAdjustmentsByTeam', 'maxActiveBuyouts', 'maxActiveRetentions',
    'buyoutExtraPayoutYear', 'retentionExtraPayoutYear', 'fantraxContractCodes', 'fantraxContractCodeDefinitions']);
const activeTab = ref('players');
const sorts = reactive({});
const openSections = reactive({ pro: true, minors: false, picks: false });
const capState = computed(() => {
    const state = reactive(createLeagueState({ ...props, currentUserId: null,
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
const initials = computed(() => String(props.team?.name ?? '').split(/\s+/).filter(Boolean).slice(0, 2).map(word => word[0]).join('') || '?');
const season = computed(() => String(props.rosterStats?.season ?? ''));
const pickGroups = computed(() => {
    const groups = new Map();
    for (const pick of props.ownedDraftPicks ?? []) {
        const label = `${pick.year ?? 'Year not recorded'} · ${pick.draft_name}`;
        if (!groups.has(label)) groups.set(label, []);
        groups.get(label).push(pick);
    }
    return [...groups].map(([label, picks]) => ({ label, picks }));
});
const displayGroups = computed(() => (props.rosterStats?.groups ?? []).map(group => {
    const columns = [{ key: 'name', label: 'Player' }, { key: 'age', label: 'Age' }, ...group.headings];
    const sort = sorts[group.key] ?? { key: 'roster', direction: 'asc' };
    return { ...group, columns, sort, rows: sortRosterRows(group.players, sort.key, sort.direction),
        count: new Set(group.players.map(player => player.id)).size };
}));
const rosterSections = computed(() => [
    { key: 'pro', label: 'Pro Roster', keys: ['skater', 'goalie'] },
    { key: 'minors', label: 'Minor League', keys: ['minor', 'minor_goalie'] },
].map(section => ({ ...section, groups: displayGroups.value.filter(group => section.keys.includes(group.key)) })));
function setSort(group, key) {
    if (key !== 'roster' && !group.columns.some(column => column.key === key)) return;
    const current = sorts[group.key];
    const direction = current?.key === key
        ? current.direction === 'asc' ? 'desc' : 'asc' : key === 'name' || key === 'roster' ? 'asc' : 'desc';
    sorts[group.key] = { key, direction };
}
function ariaSort(group, key) {
    return group.sort.key !== key ? 'none' : group.sort.direction === 'asc' ? 'ascending' : 'descending';
}
function indicator(group, key) {
    return group.sort.key !== key ? '' : group.sort.direction === 'asc' ? '↑' : '↓';
}
function context(player) {
    return [player.league, player.team, player.source === 'provider' ? 'Provider totals' : null].filter(Boolean).join(' · ');
}
function moveTab(event) {
    activeTab.value = event.key === 'Home' ? 'players' : event.key === 'End' ? 'cap'
        : activeTab.value === 'players' ? 'cap' : 'players';
    nextTick(() => document.getElementById(`shared-${activeTab.value}-tab`)?.focus());
}
watch(() => props.publicLockedTeamId, () => {
    activeTab.value = 'players';
    openSections.pro = true;
    openSections.minors = false;
    openSections.picks = false;
    Object.keys(sorts).forEach(key => delete sorts[key]);
});
</script>

<template>
    <Head :title="`${team.name} · Shared Roster`"><meta name="robots" content="noindex,nofollow"/></Head>
    <main class="mx-auto min-h-screen w-full max-w-7xl min-w-0 space-y-4 overflow-x-clip px-2 py-4 pb-24 text-slate-100 sm:px-6 md:pb-8 lg:px-8" data-shared-roster-shell>
        <header class="flex min-w-0 items-center gap-3 px-1 sm:gap-4">
            <div class="flex size-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-cyan-300/20 bg-[#112b3c] text-xs font-semibold text-cyan-100 sm:size-16"><img v-if="team.avatar_url || team.logo_url" :src="team.avatar_url || team.logo_url" alt="" class="size-full object-cover"/><span v-else>{{ initials }}</span></div>
            <div class="min-w-0 flex-1"><p class="text-[9px] font-semibold uppercase tracking-[0.18em] text-cyan-300">Shared Roster</p><h1 class="mt-0.5 break-words text-xl font-semibold text-white sm:text-3xl">{{ team.name }}</h1><p class="mt-1 truncate text-xs text-slate-400">{{ league.name }} · {{ league.platform }}</p></div>
        </header>
        <div role="tablist" aria-label="Shared roster sections" class="flex gap-1 rounded-lg border border-[#254153] bg-[#071621] p-1">
            <button v-for="tab in ['players', 'cap']" :id="`shared-${tab}-tab`" :key="tab" type="button" role="tab" :aria-selected="activeTab === tab" :tabindex="activeTab === tab ? 0 : -1" :aria-controls="`shared-${tab}-panel`" class="rounded-md px-4 py-2 text-xs font-semibold capitalize transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300" :class="activeTab === tab ? 'bg-[#15374c] text-cyan-100' : 'text-slate-400 hover:text-white'" @click="activeTab = tab" @keydown.right.prevent="moveTab" @keydown.left.prevent="moveTab" @keydown.home.prevent="moveTab" @keydown.end.prevent="moveTab">{{ tab }}</button>
        </div>
        <div v-if="activeTab === 'players'" id="shared-players-panel" role="tabpanel" aria-labelledby="shared-players-tab" class="space-y-4">
            <section class="overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" data-shared-draft-picks>
                <h2><button id="shared-roster-picks-toggle" type="button" :aria-expanded="openSections.picks" aria-controls="shared-roster-picks-panel" class="flex min-h-11 w-full items-center gap-2 bg-[#102a3b] px-3 py-2.5 text-left text-sm font-semibold focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-cyan-300" @click="openSections.picks = !openSections.picks">Owned Draft Picks <span class="text-[10px] font-normal tabular-nums text-cyan-200">{{ ownedDraftPicks?.length ?? 0 }}</span><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="ml-auto size-4 text-slate-400 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-180': openSections.picks }"><path d="m6 9 6 6 6-6" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></button></h2>
                <Transition enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" leave-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" enter-from-class="grid-rows-[0fr] opacity-0" enter-to-class="grid-rows-[1fr] opacity-100" leave-from-class="grid-rows-[1fr] opacity-100" leave-to-class="grid-rows-[0fr] opacity-0">
                    <div v-show="openSections.picks" id="shared-roster-picks-panel" role="region" aria-labelledby="shared-roster-picks-toggle" :aria-hidden="!openSections.picks" :inert="!openSections.picks || undefined" class="grid"><div class="min-h-0 overflow-hidden divide-y divide-[#1c3546]"><div v-for="group in pickGroups" :key="group.label" class="px-3 py-3"><h3 class="mb-2 break-words text-[10px] text-slate-400">{{ group.label }}</h3><ul class="flex flex-wrap gap-2"><li v-for="pick in group.picks" :key="pick.id" class="max-w-full rounded-lg border border-[#2a4a5f] bg-[#102b3d] px-2.5 py-1.5 text-[11px]"><span class="font-semibold text-cyan-100">Round {{ pick.round ?? 'TBD' }}</span><span v-if="pick.pick != null" class="ml-1 text-slate-400">Pick {{ pick.pick }}</span><span v-if="pick.overall_pick != null" class="ml-1 text-slate-400">#{{ pick.overall_pick }} overall</span><span v-if="pick.original_team" class="mt-0.5 block break-words text-[9px] text-slate-400">Originally {{ pick.original_team }}</span></li></ul></div><p v-if="!pickGroups.length" class="px-3 py-4 text-xs text-slate-400">No owned, unspent draft picks are saved for this team.</p></div></div>
                </Transition>
            </section>
            <div class="px-1"><div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-sm font-semibold">Player stats</h2><span class="text-[10px] tabular-nums text-cyan-200">{{ season.slice(0, 4) }}–{{ season.slice(6) }} · Regular season</span></div><p class="mt-1 text-[10px] text-slate-400">Scouting totals, not roster-earned points. Provider totals labelled. Minor stats retain their league/team. — means unavailable.</p><p v-if="!rosterStats.configured" class="mt-2 text-xs text-amber-200">League scoring categories are not configured or mapped yet.</p></div>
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
                                <div class="max-w-full overflow-x-auto focus-visible:ring-2 focus-visible:ring-cyan-300" role="region" :aria-label="`${group.label} sortable roster`" tabindex="0" data-roster-table>
                                    <table class="w-full text-[10px] md:text-xs">
                                        <thead class="border-b border-[#254052] bg-[#0d2332] text-[9px] text-slate-400 md:text-[10px]">
                                            <tr>
                                                <th v-for="column in group.columns" :key="column.key" scope="col" :aria-sort="ariaSort(group, column.key)" class="whitespace-nowrap px-2 py-2 text-right md:px-3 md:py-2.5" :class="column.key === 'name' ? 'sticky left-0 z-10 bg-[#0d2332] !text-left' : ''">
                                                    <button type="button" :aria-label="`Sort ${group.label} by ${column.label}`" class="py-1 focus-visible:ring-2 focus-visible:ring-cyan-300" @click="setSort(group, column.key)">{{ column.label }} <span v-if="group.sort.key === column.key" aria-hidden="true">{{ indicator(group, column.key) }}</span></button>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-[#1c3546]">
                                            <tr v-for="(player, index) in group.rows" :key="`${player.id}:${index}`" :data-player-id="player.id">
                                                <th scope="row" class="sticky left-0 z-10 w-36 min-w-36 max-w-36 bg-[#0b1e2b] px-2 py-2 text-left font-normal md:w-auto md:min-w-48 md:max-w-none md:px-3 md:py-2.5">
                                                    <div class="break-words font-medium">{{ player.roster_slot || player.position }} · {{ player.name }}</div>
                                                    <div class="mt-0.5 break-words text-[9px] text-slate-400 md:text-[10px]">{{ context(player) }}</div>
                                                </th>
                                                <td class="px-2 text-right tabular-nums text-slate-400 md:px-3">{{ player.age ?? '—' }}</td>
                                                <td v-for="column in group.headings" :key="column.key" class="whitespace-nowrap px-2 text-right tabular-nums md:px-3" :class="column.key === 'cap_hit' ? 'text-cyan-200' : 'text-slate-200'">{{ rosterValue(player, column) }}</td>
                                            </tr>
                                            <tr v-if="!group.rows.length"><td :colspan="group.columns.length" class="px-3 py-4 text-slate-400">No players in this section.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                            </section>
                        </div>
                    </div>
                </Transition>
            </section>
        </div>
        <div v-else id="shared-cap-panel" role="tabpanel" aria-labelledby="shared-cap-tab"><SharedRosterCap :state="capState"/></div>
    </main>
</template>
