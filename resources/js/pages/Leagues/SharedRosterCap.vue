<script setup>
import { computed } from 'vue';
const props = defineProps({ state: { type: Object, required: true } });
const rows = computed(() => props.state.capSortKey ? props.state.capPlayers
    : (props.state.capTeam?.players ?? []).filter(player => !player.league_roster_placeholder));
const columns = computed(() => props.state.capSeasonColumns);
const spaceTotals = computed(() => props.state.capSpaceTotals);
const identityColumns = computed(() => props.state.customCap ? 5 : 4);
const displayRows = computed(() => rows.value.flatMap((player, index) => {
    const row = { key: `player-${player.id}`, player, type: 'player', badge: props.state.capExpiryStatusBadge(player),
        cells: Object.fromEntries(columns.value.map(column => [column.key, capCell(player, column.key)])) };
    return player.roster_group === 'minor' && rows.value[index - 1]?.roster_group !== 'minor'
        ? [{ key: `minors-${index}`, type: 'group' }, row] : [row];
}));
const summaries = computed(() => {
    const state = props.state;
    const limits = field => Object.fromEntries(columns.value.map(column => [column.key,
        field === 'ceiling' ? state.capCeilingForSeason(column.key) : state.capFloorForSeason(column.key)]));
    return [
        { key: 'total', label: state.customCap ? 'Projected custom cap' : 'Projected cap hit', values: state.capTotals, visible: state.capShowSummaryRows, expandable: true, tone: 'text-sky-200' },
        { key: 'projections', label: 'Projections', values: state.capProjectionTotals, visible: state.capShowSummaryRows && state.capShowLimitRows && !state.customCap, tone: 'text-violet-200' },
        { key: 'ceiling', label: 'Cap ceiling', values: limits('ceiling'), visible: state.capShowSummaryRows && state.capShowLimitRows, tone: 'text-slate-300' },
        { key: 'floor', label: 'Cap floor', values: limits('floor'), visible: state.capShowSummaryRows && state.capShowLimitRows, tone: 'text-slate-300' },
        { key: 'adjustments', label: 'Buyouts & retentions', values: state.capAdjustmentTotals(), visible: state.capShowSummaryRows, tone: 'text-amber-200' },
    ];
});
function sortState(key) {
    return props.state.capSortKey !== key ? 'none' : props.state.capSortDirection === 'asc' ? 'ascending' : 'descending';
}
function capCell(player, key) {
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
    <section class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" aria-label="Shared team salary cap" data-shared-cap>
        <header class="flex items-center justify-between gap-3 border-b border-[#254052] bg-[#102a3b] px-3 py-2.5">
            <div><h2 class="text-sm font-semibold text-white">{{ state.capTeam?.name ?? 'Shared team' }} · Cap</h2><p class="mt-0.5 text-[10px] text-slate-400">Read-only contract outlook</p></div>
            <button v-if="state.capSortKey" type="button" class="text-[10px] text-cyan-200 focus-visible:ring-2 focus-visible:ring-cyan-300" @click="state.capSortKey = ''">Roster order</button>
        </header>
        <div class="max-h-[calc(100dvh-14rem)] max-w-full overflow-auto focus-visible:ring-2 focus-visible:ring-cyan-300" role="region" aria-label="Year-by-year salary cap sheet" tabindex="0">
            <table class="min-w-max text-xs text-slate-200">
                <thead class="sticky top-0 z-20 bg-[#0d2332]">
                    <template v-for="summary in summaries" :key="summary.key">
                        <Transition enter-active-class="transition-opacity duration-300 ease-out motion-reduce:transition-none" leave-active-class="transition-opacity duration-300 ease-out motion-reduce:transition-none" enter-from-class="opacity-0" leave-to-class="opacity-0">
                            <tr v-show="summary.visible" :id="`shared-cap-summary-${summary.key}`" :aria-hidden="!summary.visible" :inert="!summary.visible || undefined" class="bg-[#122c40]" :class="summary.tone">
                                <th scope="row" :colspan="identityColumns" class="sticky left-0 bg-[#122c40] px-2 py-1 text-left text-[10px] font-semibold uppercase tracking-wide">
                                    <button v-if="summary.expandable" type="button" aria-label="Toggle cap projections and limits" :aria-expanded="state.capShowLimitRows" aria-controls="shared-cap-summary-projections shared-cap-summary-ceiling shared-cap-summary-floor" class="inline-flex items-center gap-1 focus-visible:ring-2 focus-visible:ring-cyan-300" @click="state.capShowLimitRows = !state.capShowLimitRows">
                                        <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" class="size-4 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-90': state.capShowLimitRows }"><path d="m7 5 5 5-5 5V5Z"/></svg>{{ summary.label }}
                                    </button>
                                    <span v-else>{{ summary.label }}</span>
                                </th>
                                <td v-for="(column, index) in columns" :key="column.key" class="px-1 py-1 text-right" :class="index === 0 ? 'pl-5' : ''"><span class="inline-flex h-5 min-w-14 items-center justify-center rounded bg-white px-1.5 text-[10px] font-semibold ring-1 ring-slate-200" :class="Number(summary.values[column.key]) < 0 ? 'text-red-700' : 'text-slate-700'">{{ summary.values[column.key] == null ? '—' : state.capMoney(summary.values[column.key]) }}</span></td>
                            </tr>
                        </Transition>
                    </template>
                    <tr class="bg-[#12332f]" data-cap-space-row>
                        <th scope="row" :colspan="identityColumns" class="sticky left-0 bg-[#12332f] px-2 py-1 text-left text-[10px] font-semibold uppercase tracking-wide text-emerald-200">
                            <button type="button" aria-label="Toggle cap summary" :aria-expanded="state.capShowSummaryRows" aria-controls="shared-cap-summary-total shared-cap-summary-projections shared-cap-summary-ceiling shared-cap-summary-floor shared-cap-summary-adjustments" class="inline-flex items-center gap-1 focus-visible:ring-2 focus-visible:ring-emerald-300" @click="state.capShowSummaryRows = !state.capShowSummaryRows">
                                <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" class="size-4 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-90': state.capShowSummaryRows }"><path d="m7 5 5 5-5 5V5Z"/></svg>Cap space
                            </button>
                        </th>
                        <td v-for="(column, index) in columns" :key="column.key" class="px-1 py-1 text-right" :class="index === 0 ? 'pl-5' : ''"><span class="inline-flex h-5 min-w-14 items-center justify-center rounded bg-white px-1.5 text-[10px] font-semibold ring-1" :class="Number(spaceTotals[column.key]) < 0 ? 'text-red-700 ring-red-200' : 'text-emerald-700 ring-emerald-200'">{{ spaceTotals[column.key] == null ? '—' : state.capSpaceMoney(spaceTotals[column.key]) }}</span></td>
                    </tr>
                    <tr class="border-y border-[#254052] text-[10px] uppercase text-slate-400">
                        <th scope="col" :aria-sort="sortState('player')" class="sticky left-0 z-10 bg-[#0d2332] px-2 py-1.5 text-left"><button type="button" aria-label="Sort cap by player" class="focus-visible:ring-2 focus-visible:ring-cyan-300" @click="state.setCapSort('player')">Player {{ state.capSortIndicator('player') }}</button></th>
                        <th scope="col" aria-label="Free agent status" class="w-7"></th>
                        <th scope="col" :aria-sort="sortState('position')" class="px-1.5 pl-4 text-left"><button type="button" aria-label="Sort cap by position" @click="state.setCapSort('position')">Pos {{ state.capSortIndicator('position') }}</button></th>
                        <th scope="col" :aria-sort="sortState('age')" class="px-1 text-right"><button type="button" aria-label="Sort cap by age" @click="state.setCapSort('age')">Age {{ state.capSortIndicator('age') }}</button></th>
                        <th v-if="state.customCap" scope="col" class="pl-3 pr-1 text-left">Type</th>
                        <th v-for="(column, index) in columns" :key="column.key" scope="col" :aria-sort="sortState(`season:${column.key}`)" class="min-w-16 px-1 text-right" :class="index === 0 ? 'pl-5' : ''"><button type="button" :aria-label="`Sort cap by ${column.label}`" @click="state.setCapSort(`season:${column.key}`)">{{ column.label }} {{ state.capSortIndicator(`season:${column.key}`) }}</button></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#1c3546]">
                    <template v-for="row in displayRows" :key="row.key">
                        <tr v-if="row.type === 'group'"><th :colspan="identityColumns + columns.length" class="bg-[#102a3b] px-2 py-0.5 text-left text-[10px] uppercase text-slate-400">Minors</th></tr>
                        <tr v-else :data-cap-player-id="row.player.id">
                            <th scope="row" class="sticky left-0 z-10 bg-[#0b1e2b] px-2 py-1 text-left font-normal">
                                <div class="flex min-w-48 items-center gap-2">
                                    <img v-if="row.player.avatar_url" :src="row.player.avatar_url" alt="" loading="lazy" class="size-6 shrink-0 rounded-full object-cover ring-1 ring-slate-600"/>
                                    <span v-else class="inline-flex size-6 shrink-0 items-center justify-center rounded-full bg-slate-800 text-[9px] font-semibold text-slate-400 ring-1 ring-slate-600">{{ state.playerInitials(row.player) }}</span>
                                    <div><div class="text-xs font-medium">{{ row.player.name }}</div><div class="text-[11px] text-slate-400">{{ row.player.team_abbrev || '—' }}</div></div>
                                </div>
                            </th>
                            <td class="px-0 py-1 text-center"><span v-if="row.badge" class="inline-flex h-4 items-center rounded px-1 text-[9px] font-bold ring-1" :class="row.badge.className">{{ row.badge.label }}</span></td>
                            <td class="px-1.5 py-1 pl-4 font-medium text-slate-300">{{ state.capPositionLabel(row.player) }}</td>
                            <td class="px-1 py-1 text-right font-medium text-slate-300">{{ row.player.age ?? '—' }}</td>
                            <td v-if="state.customCap" class="py-1 pl-3 pr-1"><span v-if="state.contractTypeCode(row.player)" :title="state.contractTypeTitle(row.player)" class="inline-flex h-5 min-w-5 items-center justify-center rounded bg-slate-100 px-1 text-[10px] font-semibold text-slate-600 ring-1 ring-slate-200">{{ state.contractTypeCode(row.player) }}</span></td>
                            <td v-for="(column, index) in columns" :key="column.key" class="px-1 py-1 text-right" :class="index === 0 ? 'pl-5' : ''">
                                <span v-if="row.cells[column.key].type !== 'missing'" class="inline-flex h-5 min-w-14 items-center justify-center whitespace-nowrap rounded px-1.5 text-[10px] font-semibold ring-1" :class="row.cells[column.key].className ?? 'bg-slate-50 text-slate-700 ring-slate-200'" :data-cap-cell="row.cells[column.key].type">{{ row.cells[column.key].label }}</span>
                                <span v-else class="text-slate-500">—</span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
        <p v-if="!rows.length" class="px-3 py-5 text-xs text-slate-400">No roster cap data is available.</p>
        <p v-else-if="!columns.length" class="px-3 py-4 text-xs text-slate-400">No saved contract seasons are available for this roster.</p>
    </section>
</template>
