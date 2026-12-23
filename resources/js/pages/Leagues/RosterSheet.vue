<script setup>
import { computed } from 'vue';
const props = defineProps({
    state: { type: Object, required: true }, mode: { type: String, default: 'cap' },
    players: { type: Array, default: null }, statColumns: { type: Array, default: () => [] },
    statValue: { type: Function, default: () => '—' },
    loading: Boolean,
    groupLabel: { type: String, default: '' }, contextText: { type: Function, default: () => '' },
    controlledSort: Boolean, orderKey: { type: String, default: '' }, orderDirection: { type: String, default: 'asc' },
    groupMinors: { type: Boolean, default: true },
});
const emit = defineEmits(['sort']);
const rows = computed(() => props.players ?? (props.state.capSortKey ? props.state.capPlayers
    : (props.state.capTeam?.players ?? []).filter(player => !player.league_roster_placeholder)));
const columns = computed(() => props.mode === 'stats' ? props.statColumns : props.state.capSeasonColumns);
const activeKey = computed(() => props.controlledSort ? props.orderKey : props.state.capSortKey);
const direction = computed(() => props.controlledSort ? props.orderDirection : props.state.capSortDirection);
const identityColumns = computed(() => props.state.customCap ? 5 : 4);
const displayRows = computed(() => rows.value.flatMap((player, index) => {
    const row = { key: `player-${player.id}-${index}`, player, type: 'player', badge: props.state.capExpiryStatusBadge(player),
        cells: Object.fromEntries(columns.value.map(column => [column.key, capCell(player, column.key)])) };
    return props.groupMinors && player.roster_group === 'minor' && rows.value[index - 1]?.roster_group !== 'minor'
        ? [{ key: `minors-${index}`, type: 'group' }, row] : [row];
}));
function sortState(key) {
    return activeKey.value !== key ? 'none' : direction.value === 'asc' ? 'ascending' : 'descending';
}
function sort(key) {
    if (props.controlledSort) emit('sort', key);
    else props.state.setCapSort(key);
}
function sortLabel(label) { return `Sort ${props.groupLabel || props.mode} by ${label}`; }
function indicator(key) {
    return activeKey.value !== key ? '' : direction.value === 'asc' ? '↑' : '↓';
}
function capCell(player, key) {
    if (props.mode === 'stats') return { label: props.statValue(player, key), type: 'stat' };
    const state = props.state;
    const season = state.capSeasonForPlayer(player, key);
    if (season && season.cap_hit_label !== '-') {
        return { label: season.cap_hit_label ?? state.capMoney(season.cap_hit), type: 'contract' };
    }
    const projection = state.capProjectionForPlayer(player, key);
    const value = projection?.projected_cap_hit ?? projection?.projected_aav;
    if (value != null) return { label: `${state.capMoney(value)} · projected`, type: 'projection' };
    const badge = state.capExpiryBadge(player, key);
    return badge ? { ...badge, type: 'expiry' } : { label: '—', type: 'missing' };
}
</script>

<template>
    <section class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" :aria-label="mode === 'cap' ? 'Shared team salary cap' : 'Player statistics sheet'" :data-shared-cap="mode === 'cap' ? '' : undefined" data-roster-sheet>
        <div class="max-h-[calc(100dvh-14rem)] max-w-full overflow-auto focus-visible:ring-2 focus-visible:ring-cyan-300" role="region" :aria-busy="loading" :aria-label="mode === 'cap' ? 'Year-by-year salary cap sheet' : 'Player statistics table'" tabindex="0" data-roster-table>
            <table class="w-full min-w-max text-xs text-slate-200">
                <thead class="sticky top-0 z-20 bg-[#0d2332]">
                    <tr class="border-y border-[#254052] text-[10px] uppercase text-slate-400">
                        <th scope="col" :aria-sort="sortState('player')" class="sticky left-0 z-10 bg-[#0d2332] px-2 py-1.5 text-left"><button type="button" :aria-label="sortLabel('Player')" class="focus-visible:ring-2 focus-visible:ring-cyan-300" @click="sort('player')">Player <span v-if="indicator('player')" aria-hidden="true">{{ indicator('player') }}</span></button></th>
                        <th scope="col" aria-label="Free agent status" class="w-7"></th>
                        <th scope="col" :aria-sort="sortState('position')" class="px-1.5 pl-4 text-left"><button type="button" :aria-label="sortLabel('Pos')" @click="sort('position')">Pos <span v-if="indicator('position')" aria-hidden="true">{{ indicator('position') }}</span></button></th>
                        <th scope="col" :aria-sort="sortState('age')" class="px-1 text-right"><button type="button" :aria-label="sortLabel('Age')" @click="sort('age')">Age <span v-if="indicator('age')" aria-hidden="true">{{ indicator('age') }}</span></button></th>
                        <th v-if="state.customCap" scope="col" class="pl-3 pr-1 text-left">Type</th>
                        <th v-for="(column, index) in columns" :key="column.key" scope="col" :aria-sort="sortState(mode === 'cap' ? `season:${column.key}` : column.key)" class="min-w-16 px-1 text-right" :class="index === 0 ? 'pl-5' : ''"><button type="button" :aria-label="sortLabel(column.label ?? column.name ?? column.key)" @click="sort(mode === 'cap' ? `season:${column.key}` : column.key)">{{ column.label ?? column.name ?? column.key }} <span v-if="indicator(mode === 'cap' ? `season:${column.key}` : column.key)" aria-hidden="true">{{ indicator(mode === 'cap' ? `season:${column.key}` : column.key) }}</span></button></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#1c3546]">
                    <template v-for="row in displayRows" :key="row.key">
                        <tr v-if="row.type === 'group'"><th :colspan="identityColumns + columns.length" class="bg-[#102a3b] px-2 py-0.5 text-left text-[10px] uppercase text-slate-400">Minors</th></tr>
                        <tr v-else :data-cap-player-id="row.player.id" :data-player-id="row.player.id">
                            <th scope="row" class="sticky left-0 z-10 bg-[#0b1e2b] px-2 py-1 text-left font-normal">
                                <div class="flex min-w-48 items-center gap-2">
                                    <img v-if="row.player.avatar_url" :src="row.player.avatar_url" alt="" loading="lazy" class="size-6 shrink-0 rounded-full object-cover ring-1 ring-slate-600"/>
                                    <span v-else class="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-slate-800 text-[9px] font-semibold text-slate-400 ring-1 ring-slate-600">{{ state.playerInitials(row.player) }}</span>
                                    <div><div class="text-xs font-medium">{{ row.player.name }}</div><div class="text-[11px] text-slate-400">{{ contextText(row.player) || row.player.team_abbrev || '—' }}</div></div>
                                </div>
                            </th>
                            <td class="px-0 py-1 text-center"><span v-if="row.badge" class="inline-flex h-4 items-center rounded px-1 text-[9px] font-bold ring-1" :class="row.badge.className">{{ row.badge.label }}</span></td>
                            <td class="px-1.5 py-1 pl-4 font-medium text-slate-300">{{ state.capPositionLabel(row.player) }}</td>
                            <td class="px-1 py-1 text-right font-medium text-slate-300">{{ row.player.age ?? '—' }}</td>
                            <td v-if="state.customCap" class="py-1 pl-3 pr-1"><span v-if="state.contractTypeCode(row.player)" :title="state.contractTypeTitle(row.player)" class="inline-flex h-5 min-w-5 items-center justify-center rounded bg-slate-100 px-1 text-[10px] font-semibold text-slate-600 ring-1 ring-slate-200">{{ state.contractTypeCode(row.player) }}</span></td>
                            <td v-for="(column, index) in columns" :key="column.key" class="relative px-1 py-1 text-right" :class="index === 0 ? 'pl-5' : ''">
                                <span v-if="loading" aria-hidden="true" data-cap-skeleton class="pointer-events-none absolute right-1 top-1/2 h-3 w-12 -translate-y-1/2 animate-pulse rounded-sm bg-slate-600/50 ring-1 ring-cyan-300/10 motion-reduce:animate-none"></span>
                                <span class="transition-opacity duration-200 ease-out motion-reduce:transition-none" :class="loading ? 'opacity-0' : 'opacity-100'" :aria-hidden="loading || undefined" data-roster-cell-value>
                                    <span v-if="row.cells[column.key].type === 'stat'" data-cap-cell="stat" class="whitespace-nowrap text-[10px] tabular-nums md:text-xs" :class="column.key === 'cap_hit' ? 'text-cyan-200' : 'text-slate-200'">{{ row.cells[column.key].label }}</span>
                                    <span v-else-if="row.cells[column.key].type !== 'missing'" class="inline-flex h-5 min-w-14 items-center justify-center whitespace-nowrap rounded px-1.5 text-[10px] font-semibold ring-1" :class="row.cells[column.key].className ?? 'bg-slate-50 text-slate-700 ring-slate-200'" :data-cap-cell="row.cells[column.key].type">{{ row.cells[column.key].label }}</span>
                                    <span v-else class="text-slate-500">—</span>
                                </span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <p v-if="!rows.length" class="px-3 py-5 text-xs text-slate-400">{{ mode === 'cap' ? 'No roster cap data is available.' : 'No players match this selection.' }}</p>
        <p v-else-if="!columns.length" class="px-3 py-4 text-xs text-slate-400">{{ mode === 'cap' ? 'No saved contract seasons are available for this roster.' : 'No statistic columns are available for this report.' }}</p>
    </section>
</template>
