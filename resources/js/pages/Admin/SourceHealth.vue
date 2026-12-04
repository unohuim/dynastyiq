<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import TierOneMonitorControl from '../../components/TierOneMonitorControl.vue';
import { tierOneMonitorBody } from '../../admin/tier-one-monitor';

const props = defineProps({ initialSeason: { type: String, default: null }, initialSource: { type: String, default: '' },
    initialGameId: { type: Number, default: null }, scopeSeasons: { type: Array, default: () => [] }, workspace: { type: Boolean, default: false } });
const emit = defineEmits(['changed', 'context-change']);
const notify = inject('notify', () => {});
const endpoint = '/admin/nhl-game-imports/sources';
const year = new Date().getMonth() >= 6 ? new Date().getFullYear() : new Date().getFullYear() - 1;
const season = ref(props.initialSeason ?? props.scopeSeasons[0] ?? `${year}${year + 1}`);
const gameType = ref(2);
const source = ref(props.initialSource);
const filter = ref(props.initialGameId ? 'all' : 'issues');
const focusedGameId = ref(props.initialGameId);
const page = ref(1);
const data = ref(null);
const error = ref('');
const busy = ref(false);
const initialLoading = ref(true);
const confirmation = ref(null);
const monitorBusy = ref({});
let timer;
let controller;
let sequence = 0;
let disposed = false;
let reading = false;
const names = { schedule: 'Schedule & results', pbp: 'Play-by-play', boxscore: 'Official boxscores', shifts: 'Player shifts', players: 'Player identities', arenas: 'Arena references' };
const rows = computed(() => Object.entries(data.value?.summary?.sources ?? {}));
const availableSeasons = computed(() => [...new Set(props.scopeSeasons.length ? props.scopeSeasons : [season.value, ...(data.value?.seasons ?? [])])]);
const active = computed(() => ['queued', 'running'].includes(data.value?.assessment?.status));
const time = value => value ? new Date(value).toLocaleString() : 'Not recorded';
const seasonLabel = value => `${value.slice(0, 4)}–${value.slice(6)}`;
const label = value => value ? value.replaceAll('_', ' ').replace(/^./, letter => letter.toUpperCase()) : 'Not assessed';
const repairLabel = key => key === 'schedule' ? 'Refresh schedule date' : `Reimport ${names[key]}`;
const repairActive = game => ['queued', 'running'].includes(game.repair?.status) && !game.repair?.stalled;
const buttonClass = 'rounded border border-slate-600 px-2.5 py-1.5 text-xs text-slate-200 transition-colors duration-150 hover:bg-slate-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-400 disabled:opacity-40 motion-reduce:transition-none';

async function toggleMonitor(key, enabled) {
    if (monitorBusy.value[key]) return;
    const selectedSeason = season.value;
    const selectedType = gameType.value;
    monitorBusy.value[key] = true;
    try {
        const result = await request(`${endpoint}/monitor`, { method: 'PUT', body: JSON.stringify(
            tierOneMonitorBody(key, enabled, selectedSeason, selectedType, props.workspace)) });
        if (disposed || selectedSeason !== season.value || selectedType !== gameType.value) return;
        if (data.value) data.value.monitors = result.monitors;
        notify({ message: result.message, type: 'success' });
        emit('changed');
        await load(true);
    } catch (failure) {
        if (!disposed) notify({ message: failure.message, type: 'error' });
    } finally { monitorBusy.value[key] = false; }
}

async function request(url, options = {}) {
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json',
        'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' }, ...options });
    if (!(response.headers?.get('content-type') ?? 'application/json').includes('application/json')) throw new Error('Source health is temporarily unavailable. Retry shortly.');
    const payload = await response.json();
    if (!response.ok) throw new Error(payload.message ?? 'Unable to load source health.');
    return payload;
}
async function load(quiet = false) {
    if (quiet && reading) return;
    const own = ++sequence;
    reading = true;
    controller?.abort(); controller = new AbortController();
    const activeController = controller;
    let timedOut = false;
    const deadline = setTimeout(() => { timedOut = true; activeController.abort(); }, 15000);
    const query = new URLSearchParams({ season: season.value, game_type: String(gameType.value), filter: filter.value, page: String(page.value) });
    if (props.workspace) query.set('workspace', '1');
    if (source.value) query.set('source', source.value);
    if (focusedGameId.value) query.set('game_id', String(focusedGameId.value));
    try {
        const result = await request(`${endpoint}?${query}`, { signal: controller.signal });
        if (disposed || own !== sequence) return;
        const changed = data.value && (data.value.assessment_id !== result.assessment_id || JSON.stringify(data.value.summary) !== JSON.stringify(result.summary));
        if (data.value?.assessment_id !== result.assessment_id) confirmation.value = null;
        data.value = result; page.value = result.page; error.value = '';
        if (changed) emit('changed');
    } catch (failure) {
        if (!disposed && own === sequence && (failure.name !== 'AbortError' || timedOut) && !quiet)
            error.value = timedOut ? 'Source health took too long to respond. Retry shortly.' : failure.message;
    } finally {
        clearTimeout(deadline);
        if (!disposed && own === sequence) { initialLoading.value = false; reading = false; }
    }
}
async function assess(restart = false) {
    if (busy.value) return;
    if (restart && confirmation.value !== 'restart') { confirmation.value = 'restart'; return; }
    busy.value = true; error.value = '';
    try {
        const body = { season: season.value, game_type: gameType.value };
        if (props.workspace) body.workspace = true;
        if (restart) body.restart = true;
        const result = await request(`${endpoint}/assess`, { method: 'POST', body: JSON.stringify(body) });
        confirmation.value = null;
        notify({ message: result.message, type: 'success' });
        await load();
    } catch (failure) { error.value = failure.message; }
    finally { busy.value = false; }
}
async function repair(game, key) {
    if (busy.value) return;
    const identity = `${game.game_id}:${key}`;
    if (confirmation.value !== identity) { confirmation.value = identity; return; }
    busy.value = true; error.value = '';
    try {
        const result = await request(`${endpoint}/repair`, { method: 'POST', body: JSON.stringify({ season: season.value,
            game_type: gameType.value, game_id: game.game_id, source: key, assessment_id: data.value.assessment_id, confirmed: true }) });
        confirmation.value = null; notify({ message: result.message, type: 'success' }); await load();
    } catch (failure) { confirmation.value = null; error.value = failure.message; }
    finally { busy.value = false; }
}
function selectSource(key, state = 'issues') { if (source.value !== key) emit('context-change'); source.value = key; filter.value = state; page.value = 1; load(); }
watch([season, gameType], () => { focusedGameId.value = null; emit('context-change'); data.value = null; page.value = 1; confirmation.value = null; initialLoading.value = true; load(); });
watch([source, filter], () => { page.value = 1; confirmation.value = null; });
onMounted(() => {
    load();
    timer = setInterval(() => { if (!document.hidden && !busy.value) load(true); }, 5000);
});
onBeforeUnmount(() => { disposed = true; sequence++; clearInterval(timer); controller?.abort(); });
</script>

<template>
    <section aria-label="Tier 1 source health" class="rounded-lg border border-slate-700 bg-[#171d23] p-3 text-slate-100 sm:p-4">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div><h3 class="text-sm font-semibold">Tier 1 · Imported sources</h3><p class="mt-1 text-xs text-slate-400">Coverage of saved source records and their quality checks. Shot facts and on-ice processing are assessed separately.</p></div>
            <div class="flex flex-wrap items-end gap-2">
                <label class="text-xs text-slate-400">Season<select v-model="season" aria-label="Source season" :disabled="busy" class="mt-1 block rounded border-slate-600 bg-slate-900 py-1.5 text-xs text-white"><option v-for="value in availableSeasons" :key="value" :value="value">{{ seasonLabel(value) }}</option></select></label>
                <label v-if="!workspace" class="text-xs text-slate-400">Game type<select v-model.number="gameType" aria-label="Source game type" :disabled="busy" class="mt-1 block rounded border-slate-600 bg-slate-900 py-1.5 text-xs text-white"><option :value="2">Regular season</option><option :value="3">Playoffs</option><option :value="1">Preseason</option></select></label>
                <button type="button" :class="buttonClass" :disabled="busy || (active && !data?.assessment?.stalled)" @click="assess()">{{ busy ? 'Submitting…' : data?.assessment?.stalled || data?.assessment?.status === 'failed' ? 'Resume assessment' : 'Assess sources' }}</button>
                <button v-if="data?.assessment?.status === 'failed' || data?.assessment?.stalled" type="button" :class="buttonClass" :disabled="busy" @click="assess(true)">{{ confirmation === 'restart' ? 'Confirm new assessment' : 'Start new assessment' }}</button>
            </div>
        </div>
        <div v-if="focusedGameId" data-source-focus class="mt-2 flex items-center justify-between gap-2 rounded border border-sky-300/40 px-2 py-1 text-[10px] text-sky-200"><span>Game {{ focusedGameId }}</span><button type="button" class="underline" @click="focusedGameId = null; emit('context-change'); page = 1; load()">All games</button></div>
        <p v-if="error" role="alert" class="mt-3 text-xs text-red-300">{{ error }} <button type="button" :class="buttonClass" @click="load()">Retry</button></p>
        <p v-if="confirmation === 'restart'" class="mt-2 text-xs text-amber-200">Start a new check using the current game selection? Only the unfinished assessment checkpoint is replaced. Published figures remain visible. <button type="button" :class="buttonClass" @click="confirmation = null">Cancel</button></p>
        <p v-if="initialLoading && !data" role="status" class="min-h-24 py-6 text-xs text-slate-400">Loading the last source assessment…</p>
        <template v-if="data">
            <div class="mt-3 grid gap-2 sm:grid-cols-2" aria-label="Independent Tier 1 source monitors">
                <article v-for="(name, key) in names" :key="key" class="min-w-0 rounded border border-slate-700 bg-[#101820] p-2">
                    <button type="button" class="text-left text-xs text-sky-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="selectSource(key)">{{ name }}</button>
                    <p class="mt-1 text-[9px] text-slate-400">{{ data.summary?.sources?.[key]?.coverage_pct == null ? 'Not assessed' : `${data.summary.sources[key].coverage_pct}% covered` }} · {{ data.summary?.sources?.[key]?.fail ?? '—' }} quality issues</p>
                    <p class="text-[8px] text-slate-400">{{ data.summary?.sources?.[key]?.missing ?? '—' }} missing · {{ data.summary?.sources?.[key]?.partial ?? '—' }} partial · Latest game {{ data.summary?.sources?.[key]?.latest_date ?? 'Not checked' }}</p>
                    <TierOneMonitorControl :source="key" :name="name" :monitor="data.monitors?.[key] ?? {}" :busy="Boolean(monitorBusy[key])" @toggle="toggleMonitor(key, $event)" />
                </article>
            </div>
            <div class="mt-3 flex flex-wrap gap-x-6 gap-y-2 border-y border-slate-700 py-2 text-xs">
                <p>Last full assessment <span class="text-slate-400">{{ time(data.checked_at) }}</span></p>
                <p>Completed games <strong>{{ data.summary?.total ?? '—' }}</strong></p>
                <p>All required sources covered <strong>{{ data.summary ? `${data.summary.complete_games} / ${data.summary.total}` : 'Not assessed' }}</strong></p>
            </div>
            <p class="mt-2 text-[11px] text-slate-400">Coverage means the required saved records pass structural checks. Quality counts show passed, failed and unchecked games. These checks do not prove that every game in the NHL schedule has been discovered.</p>
            <p v-if="workspace" class="mt-1 text-[11px] text-sky-200">Showing this season’s games from the shared Pregame inventory: {{ data.assessed_games }} assessed / {{ data.inventory_total }} games. Season assessment checks the shared, model-independent season source inventory; this view filters its results to the panel’s games.</p>
            <div class="mt-2 min-h-14 text-xs text-slate-400" aria-label="Source assessment progress">
                <template v-if="data.assessment?.status"><p>{{ label(data.assessment.status) }} · {{ data.assessment.processed }} / {{ data.assessment.total }} games assessed<span v-if="data.assessment.stalled" class="ml-2 text-amber-300">No recent progress · resume available</span></p><progress v-if="active && data.assessment.total" aria-label="Source assessment completion" :value="data.assessment.processed" :max="data.assessment.total" class="mt-2 block h-1 w-full accent-sky-500" /><p v-if="data.assessment.error" class="mt-1 text-red-300">{{ data.assessment.error }}</p><p v-if="active && data.checked_at" class="mt-1">Showing the last published assessment while the new check runs.</p></template>
                <p v-else>No assessment has run for this selection. Press Assess sources to check stored data.</p>
            </div>
            <div v-if="rows.length" class="mt-2 overflow-x-auto"><table class="w-full text-left text-xs"><thead class="border-b border-slate-600 text-[10px] text-slate-400"><tr><th class="p-2">Source</th><th class="p-2">Coverage</th><th class="p-2">Missing / partial games</th><th class="p-2">Quality · pass / fail / unchecked</th><th class="p-2">Missing / partial days</th><th class="p-2">Latest game</th><th class="p-2">Last record update</th><th class="p-2">Details</th></tr></thead><tbody><tr v-for="[key, row] in rows" :key="key" :data-source="key" class="border-b border-slate-700"><th class="p-2 font-medium">{{ names[key] }}</th><td class="p-2">{{ row.coverage_pct == null ? '—' : `${row.coverage_pct}%` }}<span class="block text-[10px] text-slate-400">{{ row.complete }} / {{ row.total }}</span></td><td class="p-2"><button type="button" :class="buttonClass" :disabled="!row.missing" @click="selectSource(key, 'missing')">{{ row.missing }} missing</button> <button type="button" :class="buttonClass" :disabled="!row.partial" @click="selectSource(key, 'partial')">{{ row.partial }} partial</button></td><td class="p-2"><span class="text-emerald-300">{{ row.pass }}</span> / <button type="button" class="rounded text-red-300 underline focus-visible:ring-2 focus-visible:ring-sky-400" :disabled="!row.fail" :aria-label="`View ${names[key]} quality failures`" @click="selectSource(key, 'quality')">{{ row.fail }}</button> / <button type="button" class="rounded text-amber-200 underline focus-visible:ring-2 focus-visible:ring-sky-400" :disabled="!row.unchecked" :aria-label="`View ${names[key]} unchecked games`" @click="selectSource(key, 'unchecked')">{{ row.unchecked }}</button></td><td class="p-2">{{ row.missing_days }} / {{ row.partial_days }}</td><td class="whitespace-nowrap p-2">{{ row.latest_date ?? 'No records' }}</td><td class="p-2 text-[10px] text-slate-400">{{ time(row.last_record_update) }}</td><td class="p-2"><button type="button" :class="buttonClass" :aria-label="`Inspect ${names[key]}`" @click="selectSource(key)">Inspect</button></td></tr></tbody></table></div>
            <div class="mt-4 flex flex-wrap items-center gap-2">
                <label class="text-xs text-slate-400">Source<select v-model="source" aria-label="Filter source" class="ml-2 rounded border-slate-600 bg-slate-900 py-1 text-xs" @change="page = 1; load()"><option value="">All sources</option><option v-for="(name, key) in names" :key="key" :value="key">{{ name }}</option></select></label>
                <label class="text-xs text-slate-400">Show<select v-model="filter" aria-label="Filter findings" class="ml-2 rounded border-slate-600 bg-slate-900 py-1 text-xs" @change="page = 1; load()"><option value="issues">Issues and unchecked</option><option value="missing">Missing</option><option value="partial">Partial</option><option value="quality">Quality failures</option><option value="unchecked">Unchecked</option><option value="all">All assessed games</option></select></label>
                <p class="ml-auto text-[11px] text-slate-400">{{ data.total }} matching games · page {{ data.page }} / {{ data.last_page }}</p>
            </div>
            <div class="mt-2 max-h-[560px] space-y-2 overflow-y-auto" aria-label="Source findings">
                <article v-for="game in data.games" :key="game.game_id" class="rounded border border-slate-700 p-3 text-xs">
                    <h4 class="font-semibold">{{ game.date }} · {{ game.away }} @ {{ game.home }} · {{ game.game_id }}</h4><p class="mt-1 text-[10px] text-slate-500">Checked {{ time(game.checked_at) }}</p>
                    <p v-if="game.repair" class="mt-2 text-sky-200">{{ names[game.repair.source] }} repair · {{ label(game.repair.status) }} · {{ time(game.repair.updated_at) }}<span v-if="game.repair.error" class="block text-red-300">{{ game.repair.error }}</span><span v-if="game.repair.message" class="block">{{ game.repair.message }}</span></p>
                    <div v-for="(finding, key) in game.sources" :key="key" :data-source-root="key" class="mt-2 border-t border-slate-700 pt-2" :class="game.game_id === focusedGameId && key === source ? 'border-sky-300 ring-1 ring-inset ring-sky-400/40' : ''">
                        <p>{{ names[key] }} · {{ label(finding.coverage) }} · Quality {{ label(finding.quality) }} · {{ finding.records }} records</p>
                        <p v-for="issue in finding.issues" :key="issue" class="mt-1 text-red-200">{{ issue }}</p><p v-for="issue in finding.unchecked" :key="issue" class="mt-1 text-amber-200">{{ issue }}</p>
                        <p v-if="finding.provider" class="mt-1 text-[10px] text-slate-400">Provider check: {{ label(finding.provider.status) }} · {{ time(finding.provider.checked_at) }}<span v-if="finding.provider.reason"> · {{ finding.provider.reason }}</span>. Provider availability is separate from saved-data coverage.</p>
                        <template v-if="finding.coverage !== 'complete' || finding.quality !== 'pass'">
                            <template v-if="['schedule','pbp','boxscore','shifts'].includes(key)"><button type="button" :class="[buttonClass, 'mt-2']" :disabled="busy || repairActive(game)" @click="repair(game, key)">{{ confirmation === `${game.game_id}:${key}` ? `Confirm ${repairLabel(key)}` : repairLabel(key) }}</button><template v-if="confirmation === `${game.game_id}:${key}`"><button type="button" :class="[buttonClass, 'ml-2']" @click="confirmation = null">Cancel</button><p class="mt-1 text-[10px] text-amber-200">{{ key === 'schedule' ? 'Refresh schedule metadata for every game on this date.' : 'Fetch this game’s selected source again using the existing importer.' }} Existing importer reconciliation and dependent invalidation behavior are retained.</p></template></template>
                            <p v-else-if="key === 'players'" class="mt-2 text-sky-200">Resolve the NHL IDs listed above through <a href="/admin?tab=imports" class="underline">Player Imports</a>, then assess sources again. Do not assign a different player to bypass an unresolved ID.</p>
                            <p v-else class="mt-2 text-sky-200">Arena references are maintained by database/seeders/NhlArenaLocationSeeder.php. Correct the listed team/date reference through the reviewed reference-data workflow, then reassess. Reimporting the game will not supply these coordinates.</p>
                        </template>
                    </div>
                </article>
                <p v-if="!data.games.length" class="p-4 text-xs text-slate-400">{{ data.assessment_id ? 'No games match this filter.' : 'Assessment results will appear here.' }}</p>
            </div>
            <div class="mt-3 flex justify-end gap-2"><button type="button" :class="buttonClass" :disabled="data.page <= 1" @click="page--; load()">Previous</button><button type="button" :class="buttonClass" :disabled="data.page >= data.last_page" @click="page++; load()">Next</button></div>
        </template>
    </section>
</template>
