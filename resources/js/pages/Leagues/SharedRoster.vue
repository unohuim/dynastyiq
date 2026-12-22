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
        hasCap: group.headings.some(column => column.key === 'cap_hit'),
        statColumns: group.headings.filter(column => column.key !== 'cap_hit'),
        count: new Set(group.players.map(player => player.id)).size };
}));
function setSort(group, key, toggle = true) {
    if (key !== 'roster' && !group.columns.some(column => column.key === key)) return;
    const current = sorts[group.key];
    const direction = toggle && current?.key === key
        ? current.direction === 'asc' ? 'desc' : 'asc' : key === 'name' || key === 'roster' ? 'asc' : 'desc';
    sorts[group.key] = { key, direction };
}
function ariaSort(group, key) {
    return group.sort.key !== key ? 'none' : group.sort.direction === 'asc' ? 'ascending' : 'descending';
}
function indicator(group, key) {
    return group.sort.key !== key ? '↕' : group.sort.direction === 'asc' ? '↑' : '↓';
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
                <header class="flex items-center justify-between border-b border-[#254052] bg-[#102a3b] px-3 py-2.5"><h2 class="text-xs font-semibold">Owned Draft Picks</h2><span class="text-[10px] tabular-nums text-cyan-200">{{ ownedDraftPicks?.length ?? 0 }}</span></header>
                <div class="divide-y divide-[#1c3546]"><div v-for="group in pickGroups" :key="group.label" class="px-3 py-3"><h3 class="mb-2 break-words text-[10px] text-slate-400">{{ group.label }}</h3><ul class="flex flex-wrap gap-2"><li v-for="pick in group.picks" :key="pick.id" class="max-w-full rounded-lg border border-[#2a4a5f] bg-[#102b3d] px-2.5 py-1.5 text-[11px]"><span class="font-semibold text-cyan-100">Round {{ pick.round ?? 'TBD' }}</span><span v-if="pick.pick != null" class="ml-1 text-slate-400">Pick {{ pick.pick }}</span><span v-if="pick.overall_pick != null" class="ml-1 text-slate-400">#{{ pick.overall_pick }} overall</span><span v-if="pick.original_team" class="mt-0.5 block break-words text-[9px] text-slate-400">Originally {{ pick.original_team }}</span></li></ul></div><p v-if="!pickGroups.length" class="px-3 py-4 text-xs text-slate-400">No owned, unspent draft picks are saved for this team.</p></div>
            </section>
            <div class="px-1"><div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-sm font-semibold">Player stats</h2><span class="text-[10px] tabular-nums text-cyan-200">{{ season.slice(0, 4) }}–{{ season.slice(6) }} · Regular season</span></div><p class="mt-1 text-[10px] text-slate-400">Scouting totals, not roster-earned points. Provider totals labelled. Minor stats retain their league/team. — means unavailable.</p><p v-if="!rosterStats.configured" class="mt-2 text-xs text-amber-200">League scoring categories are not configured or mapped yet.</p></div>
            <section v-for="group in displayGroups" :key="group.key" :aria-label="group.label" :data-roster-group="group.key" class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]">
                <header class="flex flex-wrap items-center justify-between gap-2 border-b border-[#254052] bg-[#102a3b] px-3 py-2.5"><h3 class="text-xs font-semibold">{{ group.label }} <span class="ml-1 text-[10px] font-normal text-cyan-200">{{ group.count }}</span></h3><div class="flex items-center gap-1"><label class="sr-only" :for="`shared-sort-${group.key}`">{{ group.label }} sort column</label><select :id="`shared-sort-${group.key}`" :value="group.sort.key" class="max-w-36 rounded-md border-[#315064] bg-[#071b29] py-1 pl-2 pr-7 text-[10px] text-slate-200" @change="setSort(group, $event.target.value, false)"><option value="roster">Roster order</option><option v-for="column in group.columns" :key="column.key" :value="column.key">{{ column.label }}</option></select><button type="button" :disabled="group.sort.key === 'roster'" :aria-label="`Reverse ${group.label} sort direction`" class="rounded px-2 py-1 text-cyan-200 focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-30" @click="setSort(group, group.sort.key)">{{ group.sort.direction === 'asc' ? '↑' : '↓' }}</button></div></header>
                <div class="hidden max-w-full overflow-x-auto md:block" data-roster-desktop><table class="w-full text-xs"><thead class="border-b border-[#254052] bg-[#0d2332] text-[10px] text-slate-400"><tr><th v-for="column in group.columns" :key="column.key" scope="col" :aria-sort="ariaSort(group, column.key)" class="whitespace-nowrap px-3 py-2.5 text-right" :class="column.key === 'name' ? 'sticky left-0 z-10 bg-[#0d2332] text-left' : ''"><button type="button" :aria-label="`Sort ${group.label} by ${column.label}`" class="focus-visible:ring-2 focus-visible:ring-cyan-300" @click="setSort(group, column.key)">{{ column.label }} <span aria-hidden="true">{{ indicator(group, column.key) }}</span></button></th></tr></thead><tbody class="divide-y divide-[#1c3546]"><tr v-for="(player, index) in group.rows" :key="`${player.id}:${index}`" :data-player-id="player.id"><th scope="row" class="sticky left-0 z-10 min-w-48 bg-[#0b1e2b] px-3 py-2.5 text-left font-normal"><div class="font-medium">{{ player.roster_slot || player.position }} · {{ player.name }}</div><div class="mt-0.5 text-[10px] text-slate-400">{{ context(player) }}</div></th><td class="px-3 text-right tabular-nums text-slate-400">{{ player.age ?? '—' }}</td><td v-for="column in group.headings" :key="column.key" class="whitespace-nowrap px-3 text-right tabular-nums" :class="column.key === 'cap_hit' ? 'text-cyan-200' : 'text-slate-200'">{{ rosterValue(player, column) }}</td></tr><tr v-if="!group.rows.length"><td :colspan="group.columns.length" class="px-3 py-4 text-slate-400">No players in this section.</td></tr></tbody></table></div>
                <ul class="divide-y divide-[#254052] md:hidden" data-roster-mobile><li v-for="(player, index) in group.rows" :key="`${player.id}:${index}`" :data-player-id="player.id" class="min-w-0 px-3 py-3"><div class="flex min-w-0 items-start justify-between gap-2"><div class="min-w-0 flex-1"><div class="flex items-start gap-2"><span class="shrink-0 rounded border border-cyan-300/15 px-1 py-0.5 text-[9px] text-cyan-200">{{ player.roster_slot || player.position }}</span><span class="break-words text-xs font-semibold leading-5">{{ player.name }}</span></div><p class="mt-1 break-words text-[10px] text-slate-400">{{ context(player) }}</p></div><dl class="flex shrink-0 gap-3 text-right text-[9px]" data-roster-player-context><div><dt class="text-slate-400">Age</dt><dd class="mt-0.5 text-xs tabular-nums">{{ player.age ?? '—' }}</dd></div><div v-if="group.hasCap"><dt class="text-slate-400">Cap Hit</dt><dd class="mt-0.5 text-xs tabular-nums text-cyan-200">{{ player.cap_hit_label ?? '—' }}</dd></div></dl></div><dl v-if="group.statColumns.length" class="mt-2 grid grid-cols-3 gap-x-3 gap-y-2 border-t border-[#1c3546] pt-2 min-[420px]:grid-cols-4" data-roster-stat-grid><div v-for="column in group.statColumns" :key="column.key" class="min-w-0"><dt class="break-words text-[9px] text-slate-400">{{ column.label }}</dt><dd class="mt-0.5 text-xs font-semibold tabular-nums">{{ rosterValue(player, column) }}</dd></div></dl></li><li v-if="!group.rows.length" class="px-3 py-4 text-xs text-slate-400">No players in this section.</li></ul>
            </section>
        </div>
        <div v-else id="shared-cap-panel" role="tabpanel" aria-labelledby="shared-cap-tab"><SharedRosterCap :state="capState"/></div>
    </main>
</template>
