<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { DialogRoot, DialogPortal, DialogOverlay, DialogContent, DialogTitle, DialogDescription } from 'reka-ui';
import LeagueList from './LeagueList.vue';
import LeagueIcon from './LeagueIcon.vue';
import LeagueCap from './LeagueCap.vue';
import LeagueDraft from './LeagueDraft.vue';
import { createLeagueState } from './league-state';
import { formatStatValue, locallySlicedStatsRows, statValueForKey } from '../../components/StatsPage/stats-utils';
import { splitLeagueOwnerHeadings, teamRankSumHeadings, buildCompetitionRankMaps, isRankableStatKey, teamAggregateRankRows, formatCap, formatDesktopNumber, formatDesktopAverage } from '../../components/StatsPage/stats-desktop';
const props = defineProps({ payload: { type: Object, required: true } });
const page = usePage();
const notify = inject('notify', () => {});
const controller = new AbortController();
const panel = ref(null);
const teamQuery = ref('');
const teamSearchOpen = ref(false);
const teamSearchField = ref(null);
function toggleTeamSearch() { teamSearchOpen.value = !teamSearchOpen.value; if (teamSearchOpen.value) nextTick(() => teamSearchField.value?.focus()); }
const teamSort = ref('');
const teamUserSort = ref(false);
const direction = ref(-1);
const stats = reactive({ teams: null, players: null });
const loading = reactive({ teams: false, players: false });
const failure = reactive({ teams: '', players: '' });
const report = ref(props.payload.selectedLeagueStatsPerspective ?? '');
const slice = ref('total');
const teamFilters = reactive({ season: '', gameType: '2', period: 'season', from: '', to: '', starters: false });
const showRanks = ref(false);
const showAverages = ref(false);
const teamReportOptions = computed(() => stats.teams?.perspectives?.length ? stats.teams.perspectives : props.payload.leagueStatsPerspectives ?? []);
const teamSeasons = computed(() => stats.teams?.meta?.availableSeasons ?? []);
const teamGameTypes = computed(() => stats.teams?.meta?.availableGameTypes ?? ['2']);
const teamBaseHeadings = computed(() => splitLeagueOwnerHeadings(stats.teams?.headings ?? []).stats);
const teamHeadings = computed(() => showRanks.value ? teamRankSumHeadings(teamBaseHeadings.value) : teamBaseHeadings.value);
const teamReportRows = computed(() => locallySlicedStatsRows(stats.teams?.data ?? [], stats.teams?.headings ?? [], slice.value, stats.teams?.meta?.canSlice !== false));
const teamRanks = computed(() => buildCompetitionRankMaps(teamAggregateRankRows(teamReportRows.value, showAverages.value), teamBaseHeadings.value));
const state = reactive(createLeagueState(props.payload, { nextTick, loadStats, notify,
    csrf: page.props.shell?.csrf, signal: controller.signal,
    logosChanged: () => router.reload({ only: ['teams', 'leagues', 'activeLeague'], preserveScroll: true }),
}));
state.init();
const leagues = computed(() => props.payload.leagues ?? []);
const active = computed(() => props.payload.activeLeague);
const tabs = ['overview', 'matchup', 'draft', 'players', 'teams', 'cap', 'standings', 'activity'];
const matchup = reactive({ data: null, loading: false, error: '', selected: 0 });
let matchupVersion = 0;
let matchupRequest = null;
const matchupPlayers = reactive({ data: null, loading: false, error: '' });
const matchupRosterTab = ref('production');
const selectedMatchup = computed(() => matchup.data?.matchups?.[matchup.selected] ?? null);
let playerRequest = null;
let playerVersion = 0;
function resetMatchupPlayers() {
    playerVersion++; playerRequest?.abort(); matchupRosterTab.value = 'production';
    matchupPlayers.data = null; matchupPlayers.error = ''; matchupPlayers.loading = false;
}
async function loadMatchupPlayers() {
    resetMatchupPlayers();
    const pair = selectedMatchup.value;
    const period = matchup.data?.period?.number;
    const leagueId = active.value?.id;
    if (!pair || !period) return;
    if (!pair.away?.id || !pair.home?.id) {
        matchupPlayers.data = { status: 'unavailable', message: 'Player performance is available once both matchup teams are known.' };
        return;
    }
    if (!props.payload.matchupPlayersPayloadUrl) {
        matchupPlayers.data = { status: 'unavailable', message: 'Player performance is unavailable.' };
        return;
    }
    const version = playerVersion;
    playerRequest = new AbortController(); matchupPlayers.loading = true;
    try {
        const params = new URLSearchParams({ period, away_team_id: pair.away.id, home_team_id: pair.home.id });
        const response = await fetch(`${props.payload.matchupPlayersPayloadUrl}?${params}`, { ...requests, signal: playerRequest.signal });
        let data;
        try { data = await response.json(); } catch { throw new Error('Player performance could not be loaded. Please retry.'); }
        if (!response.ok) throw new Error(data?.message ?? 'Player performance could not be loaded. Please retry.');
        if (Number(data?.league_id) !== Number(leagueId) || data?.period !== Number(period) || String(data.away_team_id) !== String(pair.away.id)
            || String(data.home_team_id) !== String(pair.home.id)
            || !['available', 'unavailable'].includes(data.status)) throw new Error('Player performance does not match this matchup. Please retry.');
        if (data.status === 'available' && (!Array.isArray(data.teams?.away?.groups) || !Array.isArray(data.teams?.home?.groups)
            || String(data.teams.away.id) !== String(pair.away.id) || String(data.teams.home.id) !== String(pair.home.id))) throw new Error('Player performance could not be loaded. Please retry.');
        if (data.projection?.status === 'available' && ['away', 'home'].some(side =>
            !Array.isArray(data.projection.teams?.[side]?.players) || String(data.projection.teams[side].id) !== String(pair[side].id))) {
            data.projection = { status: 'unavailable', message: 'Period projections do not match this matchup.' };
        }
        if (!disposed && version === playerVersion) matchupPlayers.data = data;
    } catch (error) {
        if (!disposed && version === playerVersion && error.name !== 'AbortError') matchupPlayers.error = error.message;
    } finally { if (!disposed && version === playerVersion) matchupPlayers.loading = false; }
}
async function chooseMatchup(index) {
    if (matchup.selected === index && (matchupPlayers.loading || matchupPlayers.data?.status === 'available')) return;
    matchup.selected = index;
    await loadMatchupPlayers();
}
function playerStat(player, key) { return player.stats?.[key]?.display ?? show(player.stats?.[key]?.value); }
function selectMatchupRoster(tab, focus = false) {
    matchupRosterTab.value = tab;
    if (focus) nextTick(() => document.getElementById(`matchup-${tab}-tab`)?.focus());
}

const realTeams = computed(() => state.teams.filter(team => !String(team.id).startsWith('__')));
const selectedTeam = ref(realTeams.value.find(team => team.owned_by_me)?.id ?? realTeams.value[0]?.id ?? null);
const metric = (row, key) => row == null ? null : statValueForKey(row, key);
const teamRows = computed(() => {
    const source = stats.teams ? teamReportRows.value.map((result, sourceIndex) => {
        const id = result.fantasy_team_id ?? result.platform_team_id ?? result.__platform_team_id ?? result.id;
        const team = realTeams.value.find(item => String(item.id) === String(id) || item.name === result.name || item.name === result.fantasy_team_name);
        return { ...team, id: id ?? team?.id ?? `report-${sourceIndex}`, name: result.name ?? result.fantasy_team_name ?? team?.name ?? '', result, sourceIndex, cap: metric(result, 'cap_hit') ?? metric(result, 'aav') };
    }) : realTeams.value.map(team => ({ ...team, result: null, sourceIndex: -1, cap: null }));
    const rows = source.filter(team => team.name.toLowerCase().includes(teamQuery.value.toLowerCase().trim()));
    return rows.sort((a, b) => {
        if (!teamSort.value) return a.sourceIndex - b.sourceIndex;
        const av = teamSort.value === 'name' ? a.name : teamSort.value === '__rank_sum' ? teamValue(a, teamSort.value) : teamRawValue(a, teamSort.value);
        const bv = teamSort.value === 'name' ? b.name : teamSort.value === '__rank_sum' ? teamValue(b, teamSort.value) : teamRawValue(b, teamSort.value);
        if (av < bv) return -direction.value;
        if (av > bv) return direction.value;
        return 0;
    });
});
const averageCap = computed(() => { const values = teamRows.value.map(row => row.cap).filter(value => value != null && Number.isFinite(Number(value))); return values.length ? values.reduce((sum, value) => sum + Number(value), 0) / values.length : null; });
const topOffense = computed(() => [...teamRows.value].filter(team => metric(team.result, 'g') != null).sort((a, b) => metric(b.result, 'g') - metric(a.result, 'g')).slice(0, 3));
const playerRows = computed(() => (stats.players?.data ?? []).filter(row => (state.i === -1 || state.i === -2 ? state.i === -1 || !row.fantasy_team_id : String(row.fantasy_team_id) === String(state.current?.id)) && JSON.stringify([row.name, row.player_name, row.player, row.team]).toLowerCase().includes(state.playerSearch.toLowerCase())));
const rosterPlayers = computed(() => (state.i === -1 ? state.combinedPlayers() : state.i === -2 ? state.freeAgents : state.current?.players ?? []).filter(player => !player.league_roster_placeholder && `${player.name} ${player.position}`.toLowerCase().includes(state.playerSearch.toLowerCase())));
const headings = computed(() => (stats.players?.headings ?? []).filter(heading => !['__owner', '__avatar'].includes(heading.key)));
const panelTitle = computed(() => ({ leagues: 'My Leagues', manage: 'Manage leagues', settings: 'League settings' }[panel.value] ?? 'League'));
const leagueOptions = ref((props.payload.leagueOptions ?? []).map(league => ({ ...league })));
const busy = ref(false);
let disposed = false;
watch(() => props.payload.teams, rows => {
    state.teams = state.teams.map(team => ({ ...team, ...(rows ?? []).find(row => String(row.id) === String(team.id)), players: team.players ?? [] }));
});
const syncEvent = inject('leagueSyncStatus', ref(null));
watch(syncEvent, event => {
    if (event?.status === 'completed' && Number(event.platform_league_id) === active.value?.id) {
        router.reload({ only: ['teams', 'drafting', 'leagues', 'activeLeague'], preserveScroll: true });
        state.playersPayloadLoaded = false;
        for (const resource of ['teams', 'players']) if (stats[resource]) loadStats(resource, true, true);
    }
});
const statsVersions = { teams: 0, players: 0 };
const requests = { headers: { 'X-DIQ-Leagues-Workspace': '1', Accept: 'application/json', 'X-CSRF-TOKEN': page.props.shell?.csrf ?? '' }, signal: controller.signal };
function show(value) { return value == null || value === '' ? '—' : typeof value === 'number' ? value.toLocaleString('en-US', { maximumFractionDigits: 2 }) : value; }
function sort(key) {
    direction.value = teamSort.value === key && teamUserSort.value ? -direction.value : key === '__rank_sum' ? 1 : -1;
    teamSort.value = key;
    teamUserSort.value = true;
}
function teamValue(team, key) {
    const normalized = String(key).toLowerCase();
    if (normalized === '__rank_sum') {
        const ranks = teamBaseHeadings.value.filter(heading => isRankableStatKey(heading.key) && String(heading.key).toLowerCase() !== 'gp')
            .map(heading => teamRanks.value.get(String(heading.key).toLowerCase())?.get(team.sourceIndex)).filter(value => value != null);
        return ranks.length ? ranks.reduce((sum, rank) => sum + rank, 0) : null;
    }
    if (showRanks.value && isRankableStatKey(key)) return teamRanks.value.get(normalized)?.get(team.sourceIndex) ?? null;
    return teamRawValue(team, key);
}
function teamRawValue(team, key) {
    const normalized = String(key).toLowerCase();
    if (showAverages.value && team.result?.__team_average) return team.result.__team_average[key] ?? team.result.__team_average[normalized] ?? metric(team.result, key);
    return metric(team.result, key);
}
function teamDisplay(team, key) {
    const value = teamValue(team, key);
    if (value == null || value === '') return '—';
    if (showRanks.value && (key === '__rank_sum' || isRankableStatKey(key))) return String(value);
    if (['aav', 'cap_hit', 'contract_value', 'contract_value_num'].includes(String(key).toLowerCase())) return formatCap(value);
    const formatted = formatStatValue(key, value);
    return showAverages.value ? formatDesktopAverage(formatted) : formatDesktopNumber(formatted);
}
function toggleRanks() {
    showRanks.value = !showRanks.value;
    if (showRanks.value && teamSort.value !== '__rank_sum') { teamSort.value = '__rank_sum'; direction.value = 1; teamUserSort.value = true; }
}
function reloadTeams() { return loadStats('teams', true); }
async function loadStats(resource, force = false, quiet = false) {
    if ((!force && loading[resource]) || !props.payload.leagueStatsPayloadUrl || !state.canShowLeagueStats || stats[resource] && !force) return;
    const version = ++statsVersions[resource];
    if (!quiet) { loading[resource] = true; failure[resource] = ''; }
    try {
        const params = new URLSearchParams({ resource, slice: resource === 'teams' ? 'total' : slice.value });
        if (resource === 'teams') {
            params.set('period', teamFilters.period); params.set('game_type', teamFilters.gameType); params.set('availability', '0');
            if (teamFilters.period === 'season' && teamFilters.season) params.set('season_id', teamFilters.season);
            if (teamFilters.period === 'range') { if (teamFilters.from) params.set('from', teamFilters.from); if (teamFilters.to) params.set('to', teamFilters.to); }
            if (teamFilters.starters) params.set('starters', '1');
        }
        if (report.value) params.set('perspective', String(report.value));
        const response = await fetch(`${props.payload.leagueStatsPayloadUrl}?${params}`, requests);
        const data = await response.json(); if (response.status === 202) throw new Error(data.message ?? 'League statistics are being prepared. Try again shortly.'); if (!response.ok) throw new Error(data.message ?? 'Statistics could not be loaded.');
        if (!disposed && version === statsVersions[resource]) {
            stats[resource] = data;
            if (resource === 'teams') {
                if (!teamUserSort.value) {
                    teamSort.value = data.settings?.sortKey ?? data.settings?.defaultSort ?? teamSort.value;
                    direction.value = (data.settings?.sortDirection ?? data.settings?.defaultSortDirection ?? (direction.value === 1 ? 'asc' : 'desc')) === 'asc' ? 1 : -1;
                }
                if (data.meta?.season != null) teamFilters.season = String(data.meta.season);
                if (data.meta?.game_type != null) teamFilters.gameType = String(data.meta.game_type);
                teamFilters.starters = Boolean(data.settings?.teamAggregateStartersOnly ?? data.meta?.teamAggregateStartersOnly ?? teamFilters.starters);
                if (data.meta?.canSlice === false) slice.value = 'total';
                if (data.meta?.supportsDateRange === false) teamFilters.period = 'season';
                if (data.selectedPerspective) report.value = data.selectedPerspective;
            }
        }
    } catch (error) { if (!disposed && !quiet && version === statsVersions[resource]) failure[resource] = error.message; }
    finally { if (!disposed && version === statsVersions[resource]) loading[resource] = false; }
}
async function loadMatchup() {
    if (matchup.loading) return;
    const version = ++matchupVersion;
    matchup.data = null; matchup.error = ''; resetMatchupPlayers();
    if (active.value?.platform !== 'fantrax' || !props.payload.matchupPayloadUrl) {
        matchup.error = 'Matchups are currently available for connected Fantrax leagues only.';
        return;
    }
    matchup.loading = true;
    matchupRequest?.abort();
    matchupRequest = new AbortController();
    try {
        const response = await fetch(props.payload.matchupPayloadUrl, { ...requests, signal: matchupRequest.signal });
        let data;
        try { data = await response.json(); } catch { throw new Error('Matchup data could not be loaded. Please try again.'); }
        if (!response.ok) throw new Error(data.message ?? 'Matchup data could not be loaded. Please try again.');
        if (!data || !Array.isArray(data.matchups)) throw new Error('Matchup data could not be loaded. Please try again.');
        if (!disposed && version === matchupVersion) {
            matchup.data = data; matchup.selected = 0;
            loadMatchupPlayers();
        }
    } catch (error) {
        if (!disposed && version === matchupVersion && error.name !== 'AbortError') matchup.error = error.message;
    } finally { if (!disposed && version === matchupVersion) matchup.loading = false; }
}
watch(() => active.value?.id, () => {
    matchupVersion++; matchupRequest?.abort(); resetMatchupPlayers();
    matchup.data = null; matchup.error = ''; matchup.loading = false;
    if (state.activeLeagueTab === 'matchup') loadMatchup();
});
function matchupDate(value) {
    // Preserve Fantrax's calendar date rather than shifting it into the browser's timezone.
    return /^\d{4}-\d{2}-\d{2}/.test(value ?? '') ? value.slice(0, 10) : '—';
}
async function selectTab(tab) {
    state.activeLeagueTab = tab;
    if (tab === 'matchup') await loadMatchup();
    if (['teams', 'standings', 'overview'].includes(tab)) await loadStats('teams');
    if (tab === 'players') {
        if (state.canShowLeagueStats) await loadStats('players');
        else await state.loadPlayersPayload();
    }
    if (tab === 'cap') { await state.loadPlayersPayload(false, false); state.ensureCapTeamSelection(); }
}
async function toggleRule(key) {
    const previous = state[key]; state[key] = !previous;
    await state.saveCapRuleLimits(); if (state.capSettingsError) state[key] = previous;
}
function selectRoster(team) { selectedTeam.value = team.id; state.i = state.teams.findIndex(item => String(item.id) === String(team.id)); selectTab('players'); }
async function mutate(url, method, data) {
    if (busy.value) return false;
    busy.value = true;
    try {
        const response = await fetch(url, { ...requests, method, headers: { ...requests.headers, 'Content-Type': 'application/json' }, body: JSON.stringify(data) });
        const payload = await response.json(); if (!response.ok) throw new Error(payload.message ?? 'Unable to save.');
        notify({ type: 'success', message: payload.message ?? 'Saved.' }); return true;
    } catch (error) { if (!disposed) notify({ type: 'error', message: error.message }); return false; }
    finally { busy.value = false; }
}
async function visibility(league) {
    const old = league.visible; league.visible = !old;
    if (await mutate(league.visibility_url, 'PUT', { is_visible: league.visible })) router.reload({ only: ['leagues', 'leagueOptions'], preserveScroll: true });
    else league.visible = old;
}
async function move(index, delta) {
    const next = [...leagueOptions.value]; const target = index + delta;
    if (target < 0 || target >= next.length) return;
    [next[index], next[target]] = [next[target], next[index]];
    if (await mutate(props.payload.orderUrl, 'PUT', { league_ids: next.map(league => league.id) })) { leagueOptions.value = next; router.reload({ only: ['leagues'], preserveScroll: true }); }
}
onMounted(() => loadStats('teams'));
onBeforeUnmount(() => { disposed = true; controller.abort(); matchupRequest?.abort(); playerRequest?.abort(); });
</script>

<template>
    <Head :title="active?.name ?? 'My Leagues'" />
    <main class="relative h-full min-h-0 overflow-hidden bg-[#020f19] text-[#f1f6fa]" data-leagues-workspace>
        <div aria-hidden="true" class="pointer-events-none absolute -right-32 bottom-0 h-96 w-[600px] -rotate-[35deg] bg-[linear-gradient(0deg,transparent_15%,#0049be18_30%,#005ce077_40%,#006effcc_41%,#00295c66_43%,transparent_60%)]" />
        <div class="relative mx-auto grid h-full min-h-0 max-w-[1800px] gap-5 lg:grid-cols-[270px_minmax(0,1fr)] lg:px-4 lg:pt-5 xl:gap-6 xl:grid-cols-[300px_minmax(0,1fr)]">
            <aside aria-label="League navigation" class="hidden max-h-[calc(100dvh-190px)] overflow-hidden rounded-2xl border border-[#28485f] bg-gradient-to-b from-[#0d2232] to-[#04121f] shadow-[inset_0_1px_0_#ffffff0d] lg:flex lg:flex-col"><LeagueList :leagues="leagues" :selected="active?.id" @manage="panel = 'manage'" /></aside>
            <div class="flex min-h-0 min-w-0 flex-col overflow-hidden">
                <header class="shrink-0 border-b border-[#24405a] px-4 pb-0 pt-4 lg:px-0 lg:pt-0">
                    <div class="flex items-center gap-3 pb-5 lg:gap-4"><span aria-hidden="true" class="grid size-10 shrink-0 place-items-center rounded-xl border border-[#2a455b] bg-[#182c3e] text-3xl lg:size-12"><LeagueIcon name="league" class="size-8"/></span><h1 class="min-w-0 text-lg font-bold leading-tight tracking-tight lg:text-3xl">{{ active?.name ?? 'My Leagues' }}</h1><button type="button" aria-label="Choose league" class="ml-auto grid size-9 shrink-0 place-items-center rounded-lg border border-[#2f536b] bg-gradient-to-b from-[#173143] to-[#071724] text-xl shadow-[0_0_10px_#008cff22] focus-visible:ring-2 focus-visible:ring-sky-300 lg:ml-2" @click="panel = 'leagues'">☰</button><button v-if="active && payload.canEditLeagueSettings" type="button" aria-label="League settings" class="grid size-8 shrink-0 place-items-center rounded-lg text-slate-300 hover:bg-white/5 focus-visible:ring-2 focus-visible:ring-sky-300" @click="panel = 'settings'">⚙</button></div>
                    <nav v-if="active" aria-label="League sections" class="flex gap-5 overflow-x-auto text-[11px] sm:gap-7 sm:text-sm lg:gap-8"><button v-for="tab in tabs" :key="tab" type="button" :aria-current="state.activeLeagueTab === tab ? 'page' : undefined" class="relative shrink-0 border-b-2 px-0.5 pb-3 font-medium capitalize transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="state.activeLeagueTab === tab ? 'border-sky-400 text-white after:absolute after:inset-x-0 after:-bottom-px after:h-px after:bg-sky-200 after:shadow-[0_0_12px_4px_#007cff]' : 'border-transparent text-slate-300 hover:text-white'" @click="selectTab(tab)">{{ tab }}</button></nav>
                </header>
                <div class="min-h-0 flex-1 overscroll-contain pb-5" :class="state.activeLeagueTab === 'draft' ? 'flex flex-col overflow-hidden' : 'overflow-y-auto'">
                <p v-if="!active" class="m-4 rounded-xl border border-[#294354] p-6 text-sm text-slate-400">No visible league selected. <button type="button" class="text-sky-300" @click="panel = 'manage'">Manage connected leagues</button></p>
                <template v-else>
                    <div v-if="['teams', 'standings', 'overview'].includes(state.activeLeagueTab)" class="grid gap-4 pt-4 xl:grid-cols-[minmax(0,1fr)_270px]">
                        <div class="min-w-0 space-y-4">
                            <div class="hidden grid-cols-5 gap-3 lg:grid">
                                <div v-for="item in [[realTeams.length, 'Teams', 'teams'], [averageCap == null ? '—' : state.capMoney(averageCap), 'Avg Cap', 'coins'], ['—', 'vs Last Season', 'trend'], ['—', 'Parity Rating', 'trophy'], [state.leagueShapeDivisionLabel() || '—', 'Divisions', 'shield']]" :key="item[1]" class="flex items-center gap-2 rounded-xl border border-[#28445a] bg-gradient-to-b from-[#102536] to-[#071723] px-3 py-4"><LeagueIcon :name="item[2]" class="size-6 shrink-0 text-sky-300"/><div class="min-w-0"><strong class="block truncate text-sm">{{ item[0] }}</strong><p class="mt-1 truncate text-[9px] text-slate-400">{{ item[1] }}</p></div></div>
                            </div>
                            <section class="overflow-hidden border-y border-[#243f53] bg-[#04131f]/80 lg:rounded-2xl lg:border" aria-label="Teams and standings">
                                <div class="relative flex items-center gap-2 px-4 py-4 lg:px-5"><div class="min-w-0 flex-1"><h2 class="flex items-center gap-2 text-xl font-bold lg:text-2xl"><LeagueIcon name="teams" class="size-6 text-slate-200 lg:hidden"/><span class="lg:hidden">Teams</span><span class="hidden lg:inline">Teams &amp; Standings</span></h2><p class="mt-1 hidden text-xs text-slate-400 lg:block">Performance, cap, and roster efficiency across your league.</p></div><div class="hidden shrink-0 rounded-full bg-[#142e43] p-1 lg:flex"><button type="button" class="rounded-full px-4 py-2 text-xs" :class="state.activeLeagueTab !== 'standings' ? 'bg-gradient-to-b from-sky-400 to-blue-600 shadow-[0_0_12px_#008cff88]' : 'text-slate-300'" @click="selectTab('teams')">Teams</button><button type="button" class="rounded-full px-4 py-2 text-xs" :class="state.activeLeagueTab === 'standings' ? 'bg-gradient-to-b from-sky-400 to-blue-600 shadow-[0_0_12px_#008cff88]' : 'text-slate-300'" @click="selectTab('standings')">Standings</button></div><label class="bg-[#04131f]" :class="teamSearchOpen ? 'absolute inset-y-2 left-4 right-24 flex items-center lg:static' : 'hidden'"><span class="sr-only">Search teams</span><input ref="teamSearchField" v-model="teamQuery" type="search" placeholder="Search teams" class="w-full rounded-full border-[#2c495c] bg-[#102636] px-3 py-2 text-[10px] text-white focus:border-sky-400 focus:ring-sky-400 sm:w-36"/></label><button type="button" aria-label="Search team list" class="grid size-8 shrink-0 place-items-center rounded-full border border-[#2b475c] bg-[#102637] text-slate-200" @click="toggleTeamSearch"><LeagueIcon name="search" class="size-4"/></button></div>
                                <div v-if="state.canShowLeagueStats" class="flex flex-wrap items-center gap-2 border-t border-[#1c3446] px-4 py-3 text-[11px]" aria-label="Team report controls">
                                    <select v-if="teamReportOptions.length" v-model="report" aria-label="Team report" class="max-w-48 rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]" @change="reloadTeams"><option v-for="item in teamReportOptions" :key="item.slug ?? item.value" :value="item.slug ?? item.value">{{ item.name ?? item.label }}</option></select>
                                    <select v-if="teamSeasons.length" v-model="teamFilters.season" aria-label="Team season" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]" @change="reloadTeams"><option v-for="season in teamSeasons" :key="season" :value="String(season)">{{ season }}</option></select>
                                    <select v-model="teamFilters.gameType" aria-label="Team game type" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]" @change="reloadTeams"><option v-for="type in teamGameTypes" :key="type" :value="String(type)">{{ ({1: 'Preseason', 2: 'Regular season', 3: 'Playoffs'})[type] ?? type }}</option></select>
                                    <select v-if="stats.teams?.meta?.supportsDateRange !== false" v-model="teamFilters.period" aria-label="Team period" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]" @change="teamFilters.period !== 'range' && reloadTeams()"><option value="season">Season</option><option value="range">Range</option></select>
                                    <template v-if="teamFilters.period === 'range'"><input v-model="teamFilters.from" type="date" aria-label="Team range start" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]"/><input v-model="teamFilters.to" type="date" aria-label="Team range end" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]"/><button type="button" :disabled="!teamFilters.from || !teamFilters.to || teamFilters.from > teamFilters.to" class="rounded-lg bg-sky-700 px-3 py-1.5 disabled:opacity-40" @click="reloadTeams">Apply range</button></template>
                                    <select v-if="stats.teams?.meta?.canSlice !== false" v-model="slice" aria-label="Team statistics rate" class="rounded-lg border-[#29485d] bg-[#102636] py-1.5 text-[11px]"><option value="total">Total</option><option value="pgp">P/GP</option><option value="p60">Per 60</option></select>
                                    <button type="button" :aria-pressed="showRanks" class="rounded-lg border border-[#29485d] px-3 py-1.5" :class="showRanks ? 'bg-sky-700 text-white' : 'bg-[#102636]'" @click="toggleRanks">Ranks</button>
                                    <button type="button" :aria-pressed="showAverages" class="rounded-lg border border-[#29485d] px-3 py-1.5" :class="showAverages ? 'bg-sky-700 text-white' : 'bg-[#102636]'" @click="showAverages = !showAverages">Averages</button>
                                    <button type="button" :aria-pressed="teamFilters.starters" class="rounded-lg border border-[#29485d] px-3 py-1.5" :class="teamFilters.starters ? 'bg-sky-700 text-white' : 'bg-[#102636]'" @click="teamFilters.starters = !teamFilters.starters; reloadTeams()">Starters</button>
                                </div>
                                <div class="min-h-6 px-4 text-[10px] text-slate-400"><span v-if="loading.teams" role="status" class="animate-pulse motion-reduce:animate-none">Loading league statistics…</span><span v-else-if="failure.teams" class="text-amber-200">{{ failure.teams }} <button type="button" class="text-sky-300" @click="loadStats('teams', true)">Retry</button></span><span v-else-if="!state.canShowLeagueStats">Align scoring categories in league settings to enable statistics.</span></div>
                                <div class="overflow-x-auto overscroll-x-contain" role="region" aria-label="Team statistics" tabindex="0">
                                    <table class="w-full whitespace-nowrap text-left text-[11px] lg:text-xs">
                                        <thead class="border-y border-[#1c3446] text-[10px] uppercase text-slate-300"><tr>
                                            <th class="w-8 px-3 py-3">Rk</th>
                                            <th class="min-w-44 py-3 pr-4"><button type="button" @click="sort('name')">{{ (stats.teams?.headings ?? []).find(heading => ['name', 'player'].includes(String(heading.key).toLowerCase()))?.label ?? 'Team' }} {{ teamSort === 'name' ? direction === 1 ? '↑' : '↓' : '' }}</button></th>
                                            <th v-for="heading in teamHeadings" :key="heading.key" class="min-w-16 px-3 py-3 text-right" :aria-sort="teamSort === heading.key ? direction === 1 ? 'ascending' : 'descending' : 'none'"><button type="button" @click="sort(heading.key)">{{ heading.label ?? heading.name ?? heading.key }} {{ teamSort === heading.key ? direction === 1 ? '↑' : '↓' : '' }}</button></th>
                                        </tr></thead>
                                        <tbody><tr v-for="(team, index) in teamRows" :key="team.id" class="border-b border-[#193244]" :class="String(selectedTeam) === String(team.id) ? 'bg-gradient-to-r from-[#0746c0] via-[#06427a] to-[#071e30] shadow-[inset_3px_0_0_#00d7ff,inset_0_1px_0_#008cff,inset_0_-1px_0_#008cff]' : 'hover:bg-[#112b3d]'">
                                            <td class="px-3 py-3 text-slate-400">{{ index + 1 }}</td><td class="py-3 pr-4"><button type="button" class="flex max-w-full items-center gap-2 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 lg:gap-3" @click="selectRoster(team)"><span v-if="state.hasTeamOwnerAvatars(team)" class="isolate flex shrink-0 -space-x-1.5"><img v-for="(avatar, avatarIndex) in state.teamOwnerAvatarUrls(team)" :key="`${team.id}-${avatarIndex}-${avatar}`" :src="avatar" alt="" class="relative size-7 shrink-0 rounded-full object-cover ring-2 ring-[#071e30] lg:size-8" :class="avatarIndex === 0 ? 'z-30' : avatarIndex === 1 ? 'z-20' : 'z-10'" loading="lazy"/></span><span v-else class="grid size-7 shrink-0 place-items-center rounded-full bg-slate-100 text-[9px] font-bold text-slate-800 lg:size-8">TM</span><span class="truncate font-medium">{{ team.name }}</span></button></td>
                                            <td v-for="heading in teamHeadings" :key="heading.key" class="px-3 py-3 text-right tabular-nums" :class="teamSort === heading.key ? 'font-semibold text-white' : 'text-slate-300'">{{ teamDisplay(team, heading.key) }}</td>
                                        </tr></tbody>
                                    </table>
                                </div><p v-if="!teamRows.length" class="p-8 text-center text-xs text-slate-400">No teams match your search.</p><button type="button" class="px-5 py-4 text-xs font-semibold text-sky-400" @click="selectTab(state.activeLeagueTab === 'standings' ? 'teams' : 'standings')">{{ state.activeLeagueTab === 'standings' ? 'View Teams' : 'View Full Standings' }} ↗</button>
                            </section>
                        </div>
                        <aside class="hidden space-y-4 xl:block" aria-label="League highlights"><section class="rounded-2xl border border-[#29485d] bg-gradient-to-br from-[#142c3f] to-[#04131e] p-4"><h2 class="flex items-center gap-2 font-semibold"><LeagueIcon name="trend" class="size-5 text-sky-300"/>League Snapshot</h2><dl class="mt-5 grid grid-cols-3 gap-3 text-center"><div><dd class="text-lg font-bold">{{ realTeams.length }}</dd><dt class="mt-1 text-[10px] text-slate-400">Teams</dt></div><div><dd class="text-lg font-bold">{{ averageCap == null ? '—' : state.capMoney(averageCap) }}</dd><dt class="mt-1 text-[10px] text-slate-400">Avg Cap</dt></div><div><dd class="text-lg font-bold">—</dd><dt class="mt-1 text-[10px] text-slate-400">vs Last Season</dt></div></dl></section><section class="rounded-2xl border border-[#29485d] bg-[#091b29] p-4"><h2 class="flex items-center gap-2 font-semibold"><LeagueIcon name="trophy" class="size-5 text-sky-300"/>Top Offense</h2><div v-for="team in topOffense" :key="team.id" class="mt-4 flex justify-between gap-2 text-xs"><span class="truncate">{{ team.name }}</span><strong>{{ show(metric(team.result, 'g')) }}</strong></div><p v-if="!topOffense.length" class="mt-4 text-xs text-slate-400">Statistics not available yet.</p></section><section class="rounded-2xl border border-[#29485d] bg-[#091b29] p-4"><h2 class="flex items-center gap-2 font-semibold"><LeagueIcon name="activity" class="size-5 text-sky-300"/>Recent Activity</h2><p class="mt-4 text-xs leading-relaxed text-slate-400">{{ active.synced_at ? `League synced ${new Date(active.synced_at).toLocaleDateString()}` : 'No stored activity available.' }}</p></section></aside>
                    </div>
                    <section v-if="state.activeLeagueTab === 'players'" class="m-4 rounded-xl border border-[#29485d] bg-[#071a27] p-4 lg:mx-0"><div class="mb-4 flex flex-wrap gap-2"><select v-model="state.i" aria-label="Roster team" class="max-w-48 rounded-lg border-[#29485d] bg-[#102636] text-xs"><option :value="-1">All Players</option><option :value="-2">Free Agents</option><option v-for="(team, index) in state.teams" :key="team.id" :value="index">{{ team.name }}</option></select><input v-model="state.playerSearch" aria-label="Search players" placeholder="Search players…" class="min-w-0 flex-1 rounded-lg border-[#29485d] bg-[#102636] text-xs"/><select v-if="state.leagueStatsPerspectives?.length" v-model="report" aria-label="League report" class="rounded-lg border-[#29485d] bg-[#102636] text-xs" @change="loadStats('players', true)"><option v-for="item in state.leagueStatsPerspectives" :key="item.slug" :value="item.slug">{{ item.name }}</option></select><select v-model="slice" aria-label="Statistics rate" class="rounded-lg border-[#29485d] bg-[#102636] text-xs" @change="loadStats('players', true)"><option value="total">Totals</option><option value="pgp">Per game</option><option value="p60">Per 60</option></select></div><p v-if="loading.players || state.playersPayloadLoading" role="status" class="py-8 text-center text-sm text-slate-400">Loading players…</p><p v-if="failure.players || state.playersPayloadError" class="py-4 text-xs text-amber-200">{{ failure.players || state.playersPayloadError }} <button type="button" class="text-sky-300" @click="state.canShowLeagueStats ? loadStats('players', true) : state.loadPlayersPayload(true)">Retry</button></p><div v-if="stats.players" class="overflow-x-auto"><table class="w-full whitespace-nowrap text-xs"><thead><tr><th v-for="heading in headings" :key="heading.key" class="px-3 py-3 text-left text-slate-400">{{ heading.label ?? heading.name ?? heading.key }}</th></tr></thead><tbody><tr v-for="(row, index) in playerRows" :key="row.id ?? index" class="border-t border-[#21394c]"><td v-for="heading in headings" :key="heading.key" class="px-3 py-3">{{ formatStatValue(heading.key, metric(row, heading.key)) }}</td></tr></tbody></table></div><ul v-else class="divide-y divide-[#243f53]"><li v-for="player in rosterPlayers" :key="player.id" class="flex items-center gap-3 py-3 text-xs"><img v-if="player.avatar_url" :src="player.avatar_url" alt="" class="size-9 rounded-full object-cover" loading="lazy"/><strong>{{ player.name }}</strong><span class="text-slate-400">{{ player.position }} · {{ player.team_abbrev }}</span></li></ul></section>
                    <section v-if="state.activeLeagueTab === 'matchup'" aria-label="Current matchup" :aria-busy="matchup.loading" class="mx-0 mt-4 min-h-52 border-y border-[#29485d] bg-[#071a27] p-2 lg:rounded-xl lg:border">
                        <header class="mb-2"><h2 class="text-sm font-semibold">Current Matchup</h2><p v-if="matchup.data?.period" class="mt-1 text-xs text-slate-400">Period {{ matchup.data.period.number }} · {{ matchupDate(matchup.data.period.start_at) }} – {{ matchupDate(matchup.data.period.end_at) }}</p></header>
                        <div v-if="matchup.loading" role="status" class="flex min-h-28 items-center justify-center gap-3 text-sm text-slate-400"><span aria-hidden="true" class="size-5 animate-spin rounded-full border-2 border-slate-600 border-t-sky-400 motion-reduce:animate-none"/>Loading your matchup…</div>
                        <div v-else-if="matchup.error" role="alert" class="py-6 text-sm text-amber-200"><p>{{ matchup.error }}</p><button v-if="active.platform === 'fantrax' && payload.matchupPayloadUrl" type="button" class="mt-3 rounded-lg border border-sky-500/40 px-3 py-1.5 text-xs text-sky-300 transition-colors duration-150 hover:bg-sky-500/10 focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" @click="loadMatchup">Retry matchup</button></div>
                        <p v-else-if="!matchup.data?.matchups?.length" class="py-6 text-sm text-slate-400">{{ matchup.data?.message ?? 'No current matchup is available.' }}</p>
                        <div v-else class="grid gap-2 xl:grid-cols-2"><article v-for="(pair, index) in matchup.data.matchups" :key="index"><button type="button" :aria-label="`Select matchup ${pair.away.name ?? 'TBD'} versus ${pair.home.name ?? 'TBD'}`" :aria-pressed="matchup.selected === index" class="grid w-full grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 rounded-lg border bg-[#0b2030] px-2 py-2 text-left transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="matchup.selected === index ? 'border-sky-400' : 'border-[#29485d]'" @click="chooseMatchup(index)">
                            <template v-for="(side, sideIndex) in ['away', 'home']" :key="side"><span v-if="sideIndex" aria-hidden="true" class="text-[10px] text-slate-500">vs</span><div :data-matchup-side="side" class="flex min-w-0 items-center gap-2"><span v-if="state.hasTeamOwnerAvatars(pair[side])" class="isolate flex shrink-0 -space-x-1.5"><img v-for="(avatar, avatarIndex) in state.teamOwnerAvatarUrls(pair[side])" :key="avatar" :src="avatar" alt="" class="relative size-7 rounded-full object-cover ring-2 ring-[#071e30]" :class="avatarIndex === 0 ? 'z-30' : avatarIndex === 1 ? 'z-20' : 'z-10'" loading="lazy" /></span><span v-else aria-hidden="true" class="grid size-7 shrink-0 place-items-center rounded-full bg-slate-100 text-[9px] font-semibold text-slate-800">{{ pair[side].tbd ? '?' : 'TM' }}</span><div class="min-w-0 flex-1"><p class="truncate text-[11px] font-semibold" :title="pair[side].name">{{ pair[side].tbd ? 'To be determined' : pair[side].name }}</p><p class="text-[9px] text-slate-400">{{ pair[side].owned_by_me ? 'Your team' : side === 'away' ? 'Away' : 'Home' }}<span v-if="pair[side].gamesPlayed != null"> · {{ pair[side].gamesPlayed }} GP</span></p></div><strong data-matchup-score class="shrink-0 text-base tabular-nums text-sky-200">{{ show(pair[side].score) }}</strong></div></template>
                        </button></article></div>
                        <p v-if="matchup.data?.score_message" class="mt-2 text-xs text-amber-200">{{ matchup.data.score_message }} <button type="button" class="text-sky-300 underline" @click="loadMatchup">Retry scores</button></p>
                        <section v-if="selectedMatchup" aria-label="Matchup player performance" :aria-busy="matchupPlayers.loading" class="mt-3 min-h-40 border-t border-[#29485d] pt-2">
                            <h3 class="flex items-center gap-2 text-xs font-semibold">Players · Period {{ matchup.data.period.number }}<span v-if="matchupRosterTab === 'production' && matchupPlayers.data?.source === 'diq_calculated'" class="text-[9px] font-normal text-sky-300">DIQ calculated</span></h3>
                            <div role="tablist" aria-label="Matchup roster view" class="mt-2 flex gap-3 border-b border-[#29485d] text-[11px]">
                                <button v-for="tab in ['production', 'projection']" :key="tab" type="button" role="tab" :id="`matchup-${tab}-tab`" :aria-selected="matchupRosterTab === tab" :tabindex="matchupRosterTab === tab ? 0 : -1" aria-controls="matchup-roster-panel" class="border-b-2 px-1 py-1.5 capitalize transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="matchupRosterTab === tab ? 'border-sky-400 text-sky-200' : 'border-transparent text-slate-400'" @click="selectMatchupRoster(tab)" @keydown.right.prevent="selectMatchupRoster(tab === 'production' ? 'projection' : 'production', true)" @keydown.left.prevent="selectMatchupRoster(tab === 'production' ? 'projection' : 'production', true)" @keydown.home.prevent="selectMatchupRoster('production', true)" @keydown.end.prevent="selectMatchupRoster('projection', true)">{{ tab === 'production' ? 'Production' : 'Projection' }}</button>
                            </div>
                            <div id="matchup-roster-panel" role="tabpanel" :aria-labelledby="`matchup-${matchupRosterTab}-tab`">
                            <p v-if="matchupPlayers.loading" role="status" class="py-8 text-center text-xs text-slate-400">Loading period performance…</p>
                            <div v-else-if="matchupRosterTab === 'projection'" class="mt-2">
                                <p class="mb-2 text-[10px] text-slate-400">Period projection · Actual production + saved game predictions</p>
                                <details v-if="matchupPlayers.data?.projection?.missing_games?.length" class="mb-2 text-[10px] text-amber-200">
                                    <summary class="cursor-pointer">{{ matchupPlayers.data.projection.missing_games.length }} {{ matchupPlayers.data.projection.missing_games.length === 1 ? 'game' : 'games' }} missing player forecasts</summary>
                                    <ul class="mt-1 space-y-1"><li v-for="game in matchupPlayers.data.projection.missing_games" :key="game.nhl_game_id"><a :href="`/games/${game.nhl_game_id}`" class="underline decoration-dotted underline-offset-2">{{ game.matchup }} · {{ game.date }}</a></li></ul>
                                </details>
                                <p v-if="matchupPlayers.data?.projection?.status !== 'available'" class="py-4 text-xs text-slate-400">{{ matchupPlayers.data?.projection?.message ?? 'Period projections are unavailable.' }}</p>
                                <div v-else class="grid gap-3 xl:grid-cols-2">
                                    <section v-for="side in ['away', 'home']" :key="side" :aria-label="`${matchupPlayers.data.projection.teams[side].name} period projection`" class="min-w-0">
                                        <h4 class="mb-2 text-[11px] font-semibold text-sky-200">{{ matchupPlayers.data.projection.teams[side].name }}</h4>
                                        <p v-if="!matchupPlayers.data.projection.teams[side].players.length" class="py-3 text-[11px] text-slate-500">No rostered skaters this period.</p>
                                        <div v-else class="overflow-x-auto"><table class="w-full whitespace-nowrap text-[11px]"><thead><tr class="border-b border-[#29485d] text-slate-400"><th class="py-1 pr-3 text-left font-medium">Player</th><th title="Remaining scheduled games" class="px-1.5 py-1 text-right font-medium">GP left</th><th class="px-1.5 py-1 text-right font-medium">G</th><th class="px-1.5 py-1 text-right font-medium">SOG</th></tr></thead><tbody>
                                            <tr v-for="player in matchupPlayers.data.projection.teams[side].players" :key="player.player_id" class="border-b border-[#21394c]"><td class="py-1 pr-3"><span class="font-medium">{{ player.name }}</span><span class="ml-2 text-[9px] text-slate-500">{{ player.position }} · {{ player.nhl_team }}</span></td><td class="px-1.5 py-1 text-right" :title="`${show(player.forecast_games)} / ${show(player.remaining_games)} game forecasts available`">{{ show(player.remaining_games) }}</td><td v-for="metric in ['g', 'sog']" :key="metric" class="px-1.5 py-1 text-right tabular-nums text-sky-200" :title="`${show(player['actual_' + metric])} actual + ${show(player['future_' + metric])} projected`">{{ player['projected_' + metric] == null ? '—' : Number(player['projected_' + metric]).toFixed(1) }}</td></tr>
                                        </tbody></table></div>
                                    </section>
                                </div>
                            </div>
                            <div v-else-if="matchupPlayers.error || matchupPlayers.data?.status !== 'available'" class="py-5 text-xs text-slate-400"><p :role="matchupPlayers.error ? 'alert' : 'status'">{{ matchupPlayers.error || matchupPlayers.data?.message }}</p><button type="button" class="mt-2 rounded border border-sky-500/40 px-3 py-1 text-sky-300 transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" @click="loadMatchupPlayers">Retry players</button></div>
                            <div v-else class="mt-2 grid gap-3 xl:grid-cols-2"><section v-for="side in ['away', 'home']" :key="side" :aria-label="`${matchupPlayers.data.teams[side].name} period performance`" class="min-w-0"><h4 class="mb-2 text-[11px] font-semibold text-sky-200">{{ matchupPlayers.data.teams[side].name }}</h4><div v-for="group in matchupPlayers.data.teams[side].groups" :key="group.key" class="mb-2"><h5 class="mb-1 text-[10px] font-semibold text-slate-400">{{ group.name }}</h5><p v-if="!group.players.length" class="py-3 text-[11px] text-slate-500">{{ matchupPlayers.data.source === 'diq_calculated' ? `No scoring ${group.name.toLowerCase()} this period.` : `No active-lineup ${group.name.toLowerCase()} stats this period.` }}</p><div v-else class="overflow-x-auto"><table class="w-full whitespace-nowrap text-[11px]"><thead><tr class="border-b border-[#29485d] text-slate-400"><th class="py-1 pr-3 text-left font-medium">Player</th><th v-if="matchupPlayers.data.points_based" class="px-1.5 py-1 text-right font-medium">FPts</th><th v-for="column in group.columns" :key="column.key" :title="column.name" class="px-1.5 py-1 text-right font-medium">{{ column.label }}</th></tr></thead><tbody><tr v-for="player in group.players" :key="player.fantrax_player_id" class="border-b border-[#21394c]"><td class="py-1 pr-3"><span class="font-medium">{{ player.name }}</span><span class="ml-2 text-[9px] text-slate-500">{{ player.position }} · {{ player.nhl_team }}</span></td><td v-if="matchupPlayers.data.points_based" class="px-1.5 py-1 text-right text-sky-200">{{ show(player.fantasy_points) }}</td><td v-for="column in group.columns" :key="column.key" class="px-1.5 py-1 text-right">{{ playerStat(player, column.key) }}</td></tr></tbody></table></div></div></section></div>
                            </div>
                        </section>
                    </section>
                    <LeagueCap v-if="state.activeLeagueTab === 'cap'" :state="state" />
                    <LeagueDraft v-if="state.activeLeagueTab === 'draft'" :drafting="payload.drafting" :league-id="active.id" :league-platform="active.platform" :owned-team-id="String(realTeams.find(team => team.owned_by_me)?.id ?? '')" :can-manage="payload.canManageLeague" :players-url="payload.playersPayloadUrl" :free-agents-url="payload.playersFreeAgentsPayloadUrl" :requests="requests" />
                    <section v-if="state.activeLeagueTab === 'activity'" class="m-4 rounded-xl border border-[#29485d] p-6 text-sm text-slate-400 lg:mx-0"><h2 class="mb-3 font-semibold text-white">Recent Activity</h2>{{ active.synced_at ? `Last league sync: ${new Date(active.synced_at).toLocaleString()}` : 'No stored league activity is available.' }}</section>
                </template>
                </div>
            </div>
        </div>
        <DialogRoot :open="panel !== null" @update:open="value => { if (!value && !busy) panel = null; }"><DialogPortal><Transition enter-active-class="transition-opacity duration-200 motion-reduce:transition-none" leave-active-class="transition-opacity duration-150 motion-reduce:transition-none" enter-from-class="opacity-0" leave-to-class="opacity-0"><DialogOverlay v-if="panel" class="fixed inset-0 z-50 bg-black/70" /></Transition><Transition enter-active-class="transition-transform duration-500 ease-out motion-reduce:transition-none" leave-active-class="transition-transform duration-300 ease-in motion-reduce:transition-none" enter-from-class="translate-x-full" leave-to-class="translate-x-full"><DialogContent v-if="panel" class="fixed bottom-0 right-0 top-[max(1rem,env(safe-area-inset-top))] z-[60] flex w-[92%] max-w-lg flex-col overflow-hidden rounded-tl-[28px] border border-[#31536a] bg-gradient-to-br from-[#102b3f] via-[#061723] to-[#020e18] text-white shadow-[-12px_0_60px_#0009] focus:outline-none" @escape-key-down="event => { if (busy) event.preventDefault(); }"><div class="mx-auto mt-3 h-1 w-12 rounded-full bg-slate-500 lg:hidden"/><header class="flex items-center justify-between px-5 pb-2 pt-6"><div><DialogTitle class="text-xl font-bold">{{ panelTitle }}</DialogTitle><DialogDescription class="mt-1 text-xs text-slate-400">{{ panel === 'leagues' ? `${leagues.length} connected leagues` : active?.name ?? 'Your connected fantasy leagues' }}</DialogDescription></div><button type="button" aria-label="Close league drawer" :disabled="busy" class="rounded p-2 text-2xl text-slate-300 focus-visible:ring-2 focus-visible:ring-sky-300" @click="panel = null">×</button></header><div class="min-h-0 flex-1 overflow-y-auto overscroll-contain pb-8">
            <LeagueList v-if="panel === 'leagues'" :leagues="leagues" :selected="active?.id" @select="panel = null" @manage="panel = 'manage'" />
            <div v-if="panel === 'manage'" class="space-y-3 p-5"><p class="text-xs leading-relaxed text-slate-400">Choose which connected leagues appear and set their order. Connect another provider using your account menu.</p><article v-for="(league, index) in leagueOptions" :key="league.id" class="flex items-center gap-2 border-b border-[#294658] py-3"><span class="min-w-0 flex-1 truncate text-xs">{{ league.name }}</span><button type="button" :aria-label="`Move ${league.name} up`" :disabled="busy || index === 0" class="p-1 text-sky-300 disabled:opacity-30" @click="move(index, -1)">↑</button><button type="button" :aria-label="`Move ${league.name} down`" :disabled="busy || index === leagueOptions.length - 1" class="p-1 text-sky-300 disabled:opacity-30" @click="move(index, 1)">↓</button><button type="button" role="switch" :aria-label="`Show ${league.name}`" :aria-checked="league.visible" :disabled="busy" class="rounded-full px-3 py-1 text-[10px]" :class="league.visible ? 'bg-sky-600' : 'bg-slate-700'" @click="visibility(league)">{{ league.visible ? 'Shown' : 'Hidden' }}</button></article></div>
            <div v-if="panel === 'settings'" class="space-y-6 p-5"><section><h3 class="font-semibold">Scoring alignment</h3><p class="mt-2 text-xs text-slate-400">Match your provider categories to DynastyIQ statistics.</p><label v-for="category in state.scoringAlignmentCategories" :key="category.id ?? category.provider_key" class="mt-4 block text-xs"><span>{{ category.label ?? category.name }}</span><select :value="state.manualMappings[category.id] ?? ''" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs" @change="$event.target.value ? state.selectScoringMappingOption(category, state.scoringMappingOptions.find(option => option.key === $event.target.value)) : state.clearScoringMappingOverride(category)"><option value="">Automatic</option><option v-for="option in state.scoringMappingOptions" :key="option.key" :value="option.key">{{ option.label }}</option></select></label><button type="button" :disabled="state.savingScoringAlignment" class="mt-4 rounded-lg bg-sky-600 px-4 py-2 text-xs disabled:opacity-40" @click="state.saveScoringMappings()">Save alignment</button><p class="mt-2 text-xs text-amber-200">{{ state.scoringAlignmentError || state.scoringAlignmentMessage }}</p></section><section><h3 class="font-semibold">Salary cap</h3><label class="mt-3 flex items-center justify-between text-xs">Custom fantasy salaries<button type="button" role="switch" aria-label="Custom fantasy salaries" :aria-checked="state.customCap" :disabled="state.savingCapSettings" class="rounded-full px-3 py-1" :class="state.customCap ? 'bg-sky-600' : 'bg-slate-700'" @click="state.toggleCustomCap()">{{ state.customCap ? 'On' : 'Off' }}</button></label><label class="mt-3 block text-xs">Salary cap<input v-model="state.salaryCapInput" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></label><button type="button" :disabled="state.savingCapSettings" class="mt-3 rounded-lg bg-sky-600 px-4 py-2 text-xs disabled:opacity-40" @click="state.saveSalaryCap()">Save cap</button><p class="mt-2 text-xs text-amber-200">{{ state.capSettingsError || state.capSettingsMessage }}</p></section><section><h3 class="font-semibold">Buyout and retention rules</h3><label class="mt-3 block text-xs">Maximum buyouts<input v-model="state.maxActiveBuyoutsInput" type="number" min="0" max="99" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></label><label class="mt-3 block text-xs">Maximum retentions<input v-model="state.maxActiveRetentionsInput" type="number" min="0" max="99" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></label><button type="button" :disabled="state.savingCapSettings" class="mt-3 rounded-lg bg-sky-600 px-4 py-2 text-xs disabled:opacity-40" @click="state.saveCapRuleLimits()">Save adjustment rules</button><label v-for="[key, label] in [['buyoutExtraPayoutYear', 'Extra buyout payout year'], ['retentionExtraPayoutYear', 'Extra retention payout year']]" :key="key" class="mt-3 flex items-center justify-between gap-3 text-xs">{{ label }}<button type="button" role="switch" :aria-label="label" :aria-checked="state[key]" :disabled="state.savingCapSettings" class="rounded-full px-3 py-1" :class="state[key] ? 'bg-sky-600' : 'bg-slate-700'" @click="toggleRule(key)">{{ state[key] ? 'On' : 'Off' }}</button></label></section>
            <section v-if="state.fantraxContractCodes.length"><h3 class="font-semibold">Contract codes</h3><div v-for="code in state.fantraxContractCodes" :key="code.prefix" class="mt-3 space-y-2 rounded-lg border border-[#29485d] p-3 text-xs"><strong>{{ code.prefix }}</strong><label class="block">Label<input :value="state.contractCodeLabelValue(code.prefix)" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs" @input="state.setContractCodeDefinition(code.prefix, 'label', $event.target.value)"/></label><label class="block">Type<input :value="state.contractCodeTypeValue(code.prefix)" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs" @input="state.setContractCodeDefinition(code.prefix, 'type', $event.target.value)"/></label><label class="flex items-center gap-2"><input type="checkbox" :checked="state.contractCodeSuffixValue(code.prefix)" :disabled="state.savingCapSettings" @change="state.setContractCodeDefinition(code.prefix, 'suffix_years_remaining', $event.target.checked); state.saveContractCodeDefinitions()"/>Suffix indicates years remaining</label></div><button type="button" :disabled="state.savingCapSettings" class="mt-3 rounded-lg bg-sky-600 px-4 py-2 text-xs disabled:opacity-40" @click="state.saveContractCodeDefinitions()">Save contract codes</button></section><section v-if="payload.canManageLeague && payload.teamLogoSyncUrl"><h3 class="font-semibold">Team logos</h3><button type="button" :disabled="state.teamLogosSyncing" class="mt-3 rounded-lg border border-[#31536a] px-4 py-2 text-xs" @click="state.syncTeamLogos()">{{ state.teamLogosSyncing ? 'Syncing…' : 'Sync team logos' }}</button></section></div>
        </div></DialogContent></Transition></DialogPortal></DialogRoot>
    </main>
</template>
