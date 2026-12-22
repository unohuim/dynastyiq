<script setup>
import { computed } from 'vue';
const props = defineProps({ state: { type: Object, required: true } });
const rows = computed(() => props.state.capSortKey ? props.state.capPlayers
    : (props.state.capTeam?.players ?? []).filter(player => !player.league_roster_placeholder));
const summaries = computed(() => [
    ['Roster cap', props.state.capTotals], ['Projected cap', props.state.capProjectionTotals],
    ['Buyouts & retentions', props.state.capAdjustmentTotals()], ['Cap space', props.state.capSpaceTotals],
]);
function sortState(key) {
    return props.state.capSortKey !== key ? 'none' : props.state.capSortDirection === 'asc' ? 'ascending' : 'descending';
}
function capValue(player, key) {
    const season = props.state.capSeasonForPlayer(player, key);
    if (season) return season.cap_hit_label ?? props.state.capMoney(season.cap_hit);
    const projection = props.state.capProjectionForPlayer(player, key);
    const value = projection?.projected_cap_hit ?? projection?.projected_aav;
    return value == null ? '—' : `${props.state.capMoney(value)} · projected`;
}
</script>
<template>
    <section class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]" aria-label="Shared team salary cap" data-shared-cap>
        <header class="border-b border-[#254052] bg-[#102a3b] px-3 py-3 sm:px-4">
            <h2 class="text-sm font-semibold text-white">{{ state.capTeam?.name ?? 'Shared team' }} · Cap</h2>
            <p class="mt-1 text-[10px] text-slate-400">Read-only contract outlook</p>
        </header>
        <div class="flex flex-wrap items-center gap-4 px-3 py-3 text-xs text-slate-300 sm:px-4">
            <label class="flex items-center gap-2"><input v-model="state.capShowSummaryRows" type="checkbox" class="rounded border-slate-600 bg-slate-800 text-cyan-500"/>Summary rows</label>
            <label class="flex items-center gap-2"><input v-model="state.capShowLimitRows" type="checkbox" class="rounded border-slate-600 bg-slate-800 text-cyan-500"/>Cap limits</label>
            <button v-if="state.capSortKey" type="button" class="text-cyan-200" @click="state.capSortKey = ''">Roster order</button>
        </div>
        <div class="max-w-full overflow-x-auto">
            <table class="w-full text-xs text-slate-200">
                <thead class="border-y border-[#254052] bg-[#0d2332] text-[10px] text-slate-400">
                    <tr>
                        <th scope="col" :aria-sort="sortState('player')" class="sticky left-0 z-10 bg-[#0d2332] px-3 py-3 text-left"><button type="button" aria-label="Sort cap by player" class="focus-visible:ring-2 focus-visible:ring-cyan-300" @click="state.setCapSort('player')">Player {{ state.capSortIndicator('player') }}</button></th>
                        <th scope="col" :aria-sort="sortState('position')" class="px-3 text-left"><button type="button" aria-label="Sort cap by position" @click="state.setCapSort('position')">Pos {{ state.capSortIndicator('position') }}</button></th>
                        <th v-for="column in state.capSeasonColumns" :key="column.key" scope="col" :aria-sort="sortState(`season:${column.key}`)" class="min-w-28 px-3 text-right"><button type="button" :aria-label="`Sort cap by ${column.label}`" @click="state.setCapSort(`season:${column.key}`)">{{ column.label }} {{ state.capSortIndicator(`season:${column.key}`) }}</button></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#1c3546]">
                    <tr v-for="player in rows" :key="player.id">
                        <th scope="row" class="sticky left-0 z-10 min-w-40 bg-[#0b1e2b] px-3 py-3 text-left font-medium">{{ player.name }}<span v-if="player.roster_group === 'minor'" class="mt-1 block text-[9px] font-normal text-slate-400">Minor League</span></th>
                        <td class="px-3 text-slate-400">{{ state.capPositionLabel(player) }}</td>
                        <td v-for="column in state.capSeasonColumns" :key="column.key" class="whitespace-nowrap px-3 text-right tabular-nums">{{ capValue(player, column.key) }}</td>
                    </tr>
                    <template v-if="state.capShowSummaryRows">
                        <tr v-for="[label, values] in summaries" :key="label" class="border-t border-[#31536a]"><th colspan="2" class="sticky left-0 bg-[#0b1e2b] px-3 py-3 text-left">{{ label }}</th><td v-for="column in state.capSeasonColumns" :key="column.key" class="px-3 text-right font-semibold tabular-nums text-cyan-200">{{ values[column.key] == null ? '—' : label === 'Cap space' ? state.capSpaceMoney(values[column.key]) : state.capMoney(values[column.key]) }}</td></tr>
                    </template>
                    <tr v-if="state.capShowLimitRows"><th colspan="2" class="sticky left-0 bg-[#0b1e2b] px-3 py-3 text-left">Cap ceiling</th><td v-for="column in state.capSeasonColumns" :key="column.key" class="px-3 text-right tabular-nums">{{ state.capMoney(state.capCeilingForSeason(column.key)) }}</td></tr>
                </tbody>
            </table>
        </div>
        <p v-if="!rows.length" class="px-3 py-5 text-xs text-slate-400">No roster cap data is available.</p>
        <p v-else-if="!state.capSeasonColumns.length" class="px-3 py-4 text-xs text-slate-400">No saved contract seasons are available for this roster.</p>
    </section>
</template>
