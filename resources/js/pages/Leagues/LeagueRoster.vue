<script setup>
import { computed, ref, watch } from 'vue';
import RosterSheet from './RosterSheet.vue';
import RosterSections from './RosterSections.vue';
import { formatStatValue, statValueForKey } from '../../components/StatsPage/stats-utils';
const props = defineProps({ state: { type: Object, required: true }, mode: String,
    statistics: { type: Object, default: null }, loading: Boolean, error: String, report: String, slice: String });
const emit = defineEmits(['report', 'slice', 'retry']);
const expanded = ref({ pro: true, minors: false, picks: false });
const ordering = ref({ key: '', direction: 'asc' });
const isAll = computed(() => props.state.i === -1 || props.state.current?.id === '__all_players__');
const isFree = computed(() => props.state.i === -2 || props.state.current?.id === '__free_agents__');
const team = computed(() => isAll.value || isFree.value ? null : props.state.current);
const selectedId = computed({
    get: () => isAll.value ? '__all_players__' : isFree.value ? '__free_agents__' : String(team.value?.id ?? ''),
    set: id => { props.state.i = id === '__all_players__' ? -1 : id === '__free_agents__' ? -2
        : props.state.teams.findIndex(team => String(team.id) === id); },
});
const players = computed(() => (isAll.value ? props.state.combinedPlayers()
    : isFree.value ? props.state.freeAgents : team.value?.players ?? [])
    .filter(player => !player.league_roster_placeholder));
const sheetState = computed(() => team.value ? props.state : Object.create(props.state, {
    capTeam: { value: { name: isFree.value ? 'Free Agents' : 'All Players', players: players.value, cap_contract_projections: {} } },
}));
const reportRows = computed(() => (props.statistics?.data ?? []).filter(row => isAll.value
    || (isFree.value ? !row.fantasy_team_id : String(row.fantasy_team_id) === String(team.value?.id))));
const reportsById = computed(() => new Map(reportRows.value.filter(row => row.player_id != null || row.id != null)
    .map(row => [String(row.player_id ?? row.id), row])));
const reportsByNhl = computed(() => new Map(reportRows.value.filter(row => row.nhl_player_id != null)
    .map(row => [String(row.nhl_player_id), row])));
const statColumns = computed(() => (props.statistics?.headings ?? []).filter(column => ![
    '__owner', '__avatar', 'name', 'player', 'player_name', 'team', 'team_abbrev', 'position', 'pos', 'age',
].includes(String(column.key).toLowerCase())));
function statRow(player) { return reportsById.value.get(String(player.id)) ?? reportsByNhl.value.get(String(player.nhl_id ?? player.nhl_player_id)); }
function statValue(player, key) {
    const row = statRow(player);
    const value = row ? statValueForKey(row, key) : null;
    return value == null || value === '' ? '—' : formatStatValue(key, value);
}
function comparable(player, key) {
    if (key === 'player') return player.name;
    if (key === 'position') return sheetState.value.capPositionLabel(player);
    if (key === 'age') return player.age;
    if (key.startsWith('stats:')) { const row = statRow(player); return row ? statValueForKey(row, key.slice(6)) : null; }
    const season = key.slice(4);
    const contract = sheetState.value.capSeasonForPlayer(player, season);
    const projection = sheetState.value.capProjectionForPlayer(player, season);
    return contract?.cap_hit ?? projection?.projected_cap_hit ?? projection?.projected_aav ?? null;
}
const orderedPlayers = computed(() => {
    const { key, direction } = ordering.value;
    const query = props.state.playerSearch.toLowerCase().trim();
    const rows = players.value.filter(player => `${player.name} ${player.position} ${player.team_abbrev ?? ''}`.toLowerCase().includes(query));
    if (!key) return rows;
    const textual = ['player', 'position'].includes(key);
    const missing = value => value == null || value === '' || !textual && !Number.isFinite(Number(value));
    return rows.map((player, index) => ({ player, index })).sort((a, b) => {
        const left = comparable(a.player, key), right = comparable(b.player, key);
        if (missing(left) || missing(right)) return missing(left) && missing(right) ? a.index - b.index : missing(left) ? 1 : -1;
        const result = textual ? String(left).localeCompare(String(right), 'en', { sensitivity: 'base' }) : Number(left) - Number(right);
        return result * (direction === 'asc' ? 1 : -1) || a.index - b.index;
    }).map(row => row.player);
});
const sections = computed(() => ({ pro: orderedPlayers.value.filter(player => player.roster_group !== 'minor'), minors: orderedPlayers.value.filter(player => player.roster_group === 'minor') }));
const picks = computed(() => {
    const rows = isAll.value ? props.state.realTeams().flatMap(team => team.owned_draft_picks ?? [])
        : isFree.value ? [] : team.value?.owned_draft_picks ?? [];
    return [...new Map(rows.map(pick => [String(pick.id), pick])).values()];
});
const activeOrder = computed(() => {
    const key = ordering.value.key;
    if (['player', 'position', 'age'].includes(key)) return key;
    return props.mode === 'cap' && key.startsWith('cap:') ? `season:${key.slice(4)}`
        : props.mode === 'stats' && key.startsWith('stats:') ? key.slice(6) : '';
});
function sort(key) {
    const fullKey = ['player', 'position', 'age'].includes(key) ? key
        : props.mode === 'cap' ? `cap:${key.slice(7)}` : `stats:${key}`;
    ordering.value = { key: fullKey, direction: ordering.value.key === fullKey
        ? ordering.value.direction === 'asc' ? 'desc' : 'asc' : ['player', 'position'].includes(key) ? 'asc' : 'desc' };
}
watch(() => team.value?.id, id => { if (id != null) props.state.ensureCapTeamSelection(id); }, { immediate: true });
watch(() => props.state.i, () => { ordering.value = { key: '', direction: 'asc' }; });
</script>
<template>
    <section class="mx-4 mt-4 min-w-0 space-y-3 lg:mx-0" aria-label="League roster" data-league-roster>
        <div class="flex flex-wrap items-center gap-2">
            <select v-model="selectedId" aria-label="Roster team" class="max-w-48 rounded border-[#29485d] bg-[#102636] py-1 text-xs"><option value="__all_players__">All Players</option><option value="__free_agents__">Free Agents</option><option v-for="item in state.realTeams()" :key="item.id" :value="String(item.id)">{{ item.name }}</option></select>
            <input v-model="state.playerSearch" aria-label="Search players" placeholder="Search players…" class="min-w-0 flex-1 rounded border-[#29485d] bg-[#102636] py-1 text-xs"/>
            <template v-if="mode === 'stats'">
                <select v-if="state.leagueStatsPerspectives?.length" :value="report" aria-label="League report" class="rounded border-[#29485d] bg-[#102636] py-1 text-xs" @change="emit('report', $event.target.value)"><option v-for="item in state.leagueStatsPerspectives" :key="item.slug" :value="item.slug">{{ item.name }}</option></select>
                <select :value="slice" aria-label="Statistics rate" class="rounded border-[#29485d] bg-[#102636] py-1 text-xs" @change="emit('slice', $event.target.value)"><option value="total">Totals</option><option value="pgp">Per game</option><option value="p60">Per 60</option></select>
            </template>
            <button v-if="ordering.key" type="button" aria-label="Reset roster order" class="text-[10px] text-cyan-200" @click="ordering = { key: '', direction: 'asc' }">Roster order</button>
        </div>
        <p v-if="loading || state.playersPayloadLoading" role="status" class="text-xs text-slate-400">Loading roster data…</p>
        <p v-if="error || state.playersPayloadError" role="alert" class="text-xs text-amber-200">{{ error || state.playersPayloadError }} <button type="button" class="text-sky-300" @click="emit('retry')">Retry</button></p>
        <RosterSections v-model="expanded">
            <template v-for="section in ['pro', 'minors']" :key="section" #[section]>
                <RosterSheet :state="sheetState" :mode="mode" :players="sections[section]" :stat-columns="statColumns" :stat-value="statValue" controlled-sort :order-key="activeOrder" :order-direction="ordering.direction" :group-minors="false" :editable="Boolean(team)" @sort="sort"/>
            </template>
            <template #picks>
                <div class="overflow-x-auto"><table class="min-w-full text-[10px]"><thead class="bg-[#0d2332] text-slate-400"><tr><th class="px-2 py-1 text-left">Year</th><th class="px-2 py-1 text-left">Round</th><th class="px-2 py-1 text-left">Original team</th></tr></thead><tbody><tr v-for="pick in picks" :key="pick.id" class="border-t border-[#1c3546]"><td class="px-2 py-1">{{ pick.year ?? '—' }}</td><td class="px-2 py-1"><span class="inline-flex h-5 min-w-5 items-center justify-center rounded bg-slate-50 px-1.5 font-semibold text-slate-700 ring-1 ring-slate-200">{{ pick.round ?? '—' }}</span></td><td class="px-2 py-1">{{ pick.original_team ?? '—' }}</td></tr></tbody></table><p v-if="!picks.length" class="px-3 py-3 text-xs text-slate-400">No owned draft picks are saved for this selection.</p></div>
            </template>
        </RosterSections>
    </section>
</template>
