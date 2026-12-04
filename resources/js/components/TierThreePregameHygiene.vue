<script setup>
import { computed, reactive, ref } from 'vue';
import TierOneSourceAccordion from './TierOneSourceAccordion.vue';
import { blockerFindings, errorFindings, findingTargets } from '../admin/pregame-findings';

const props = defineProps({ health: { type: Object, default: () => ({}) }, goals: { type: Object, default: () => ({}) },
    busy: { type: Boolean, default: false }, checkedAt: { type: String, default: null }, pilotId: { type: Number, default: null },
    confirmation: { type: Number, default: null }, activityAvailable: { type: Boolean, default: true } });
const emit = defineEmits(['allocate', 'play', 'pause', 'refresh', 'repair', 'inspect', 'facts', 'navigate']);
const familiesOpen = reactive({});
const familiesVisited = reactive({});
const filters = reactive({});
const findingsOpen = reactive({});
const areaCards = new Map();
const showOnlyIssues = ref(false);
const names = { players: 'Skaters', teams: 'Teams', goalies: 'Goalies', league: 'League averages', rankings: 'Rankings & comparisons', travel: 'Travel & rest' };
const areas = computed(() => Object.entries(names).map(([key, name]) => ({ key, name,
    ...(props.health.areas?.find(area => area.key === key) ?? {}),
    goal: props.goals.areas?.find(area => area.key === key) ?? { worker_limit: 0, enrolled: false, state: 'unassessed', workers: [] } })));
const number = value => value == null ? '—' : Number(value).toLocaleString('en-CA');
const percent = value => value == null ? '—' : `${number(value)}%`;
const activeWorkers = computed(() => props.activityAvailable
    ? areas.value.reduce((total, area) => total + (area.goal.workers?.length ?? 0), 0) : null);
const pct = (count, total) => total > 0 ? `${Math.floor(1000 * count / total) / 10}%` : '—';
const healthFor = area => ({ total: area.total, assessed: area.total, complete: area.present, pass: area.pass, fail: area.fail,
    coverage_pct: area.complete_pct, confirmed_pct: area.confirmed_pct });
function monitorFor(area) {
    const workers = props.activityAvailable ? area.goal.workers ?? [] : [];
    const enabled = area.goal.enrolled && area.goal.worker_limit > 0;
    return { available: props.goals.available !== false, enabled, all_enabled: enabled, hygiene: true,
        status: workers.length ? 'checking' : !enabled ? 'paused' : ['blocked', 'stopped'].includes(area.goal.state) ? 'error'
            : ['queued', 'working', 'outdated', 'assessing', 'waiting'].includes(area.goal.state) ? 'queued' : 'monitoring',
        workers: workers.length, activity_unknown: !props.activityAvailable, current_game_id: workers[0]?.game_id, current_game_date: workers[0]?.game_date,
        status_label: !workers.length && ['blocked', 'stopped', 'waiting'].includes(area.goal.state)
            ? { blocked: 'Blocked — inspect findings', stopped: 'Stopped', waiting: 'Waiting for prerequisites' }[area.goal.state] : undefined,
        worker_host: workers[0]?.server, worker_pid: workers[0]?.pid, error: area.goal.last_error,
        last_checked_at: props.checkedAt };
}
const selection = key => filters[key] ?? { window: '*', strength: '*' };
function filter(key, field, value) { filters[key] = { ...selection(key), [field]: value }; }
const cellsFor = (area, family) => (family.cells ?? []).filter(cell => (selection(area.key).window === '*' || cell.window === selection(area.key).window)
    && (selection(area.key).strength === '*' || cell.strength === selection(area.key).strength)
    && (!showOnlyIssues.value || cell.fail > 0 || cell.unknown > 0 || cell.present < cell.total));
const optionsFor = (area, field) => [...new Set((area.families ?? []).flatMap(family => family.cells ?? []).map(cell => cell[field]))].sort();
const familyKey = (area, family) => `${area.key}:${family.key}`;
function toggleFamily(area, family) {
    const key = familyKey(area, family);
    familiesVisited[key] = true;
    familiesOpen[key] = !familiesOpen[key];
}
function inspectAreaIssues(area, kind = 'errors') {
    areaCards.get(area.key)?.expand();
    findingsOpen[area.key] = kind;
    showOnlyIssues.value = true;
    filters[area.key] = { window: '*', strength: '*' };
}
const findingsFor = area => findingsOpen[area.key] === 'blockers' ? blockerFindings(area) : errorFindings(area);
const blockerCount = area => Math.max(Number(area.goal.counts?.blocked ?? 0) + Number(area.goal.counts?.failed ?? 0), blockerFindings(area).length);
function followFinding(finding, target = null, area = null) {
    const destination = target ?? findingTargets(finding)[0];
    const namedPlayer = finding.player_id ?? /^Player (\d+)\b/.exec(finding.detail ?? finding.cause ?? '')?.[1];
    const origin = { game_id: finding.game_id, player_id: namedPlayer ? Number(namedPlayer) : undefined,
        metric: finding.metric, window: finding.window, strength: finding.stored_strength ?? finding.strength, date: finding.date, area,
        issue_code: finding.code, nhl_event_id: finding.nhl_event_id, play_by_play_id: finding.play_by_play_id };
    if (destination) emit('navigate', { ...destination, origin, detail: finding.detail ?? finding.cause });
    else if (finding.operational && finding.game_id) emit('navigate', { tier: 2, dataset: '', game_id: finding.game_id, detail: finding.detail ?? finding.cause, origin });
}
const repairAllowed = sample => props.pilotId === sample.source_model_id && !sample.unsupported
    && !['blocked', 'unknown'].includes(sample.dependency?.state)
    && sample.cause !== 'Historical source facts are incomplete' && sample.cause !== 'Quality proof unavailable';
</script>

<template>
    <div data-pregame-hygiene class="space-y-2 pt-2 text-[9px]">
        <div class="flex flex-wrap items-center gap-2 px-1.5 sm:px-0">
            <button type="button" class="rounded border border-cyan-300/30 px-2 py-1 text-cyan-200 disabled:opacity-40" :disabled="busy || goals.available === false" @click="emit('play')">Play all</button>
            <button type="button" class="rounded border border-slate-600 px-2 py-1 text-slate-300 disabled:opacity-40" :disabled="busy || goals.available === false" @click="emit('pause')">Pause all</button>
            <button type="button" class="ml-auto text-sky-300 disabled:opacity-40" :disabled="busy" @click="emit('refresh')">Refresh assessment</button>
        </div>
        <div data-hygiene-summary class="px-1.5 sm:px-0">
            <dl class="grid grid-cols-3 gap-x-2 text-[9px]">
                <div class="flex items-baseline gap-1"><dt class="text-slate-400">Complete</dt><dd data-hygiene-summary-complete class="font-semibold text-white">{{ percent(health.complete_pct) }}</dd></div>
                <div class="flex items-baseline gap-1"><dt class="text-slate-400">Confirmed</dt><dd data-hygiene-summary-confirmed class="font-semibold text-lime-300">{{ percent(health.confirmed_pct) }}</dd></div>
                <div class="flex items-baseline gap-1"><dt class="text-slate-400">Errors</dt><dd data-hygiene-summary-errors class="font-semibold" :class="health.error_pct > 0 ? 'text-red-300' : 'text-slate-400'">{{ percent(health.error_pct) }}</dd></div>
            </dl>
            <div class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[8px] text-slate-400">
                <span data-hygiene-checked>{{ number(health.assessed_games) }} / {{ number(health.eligible_games) }} checked</span>
                <span data-hygiene-workers>{{ number(activeWorkers) }} workers</span>
                <button type="button" data-hygiene-participants aria-label="Inspect participant facts" :disabled="!health.population_unknown_games" class="text-sky-300 disabled:text-slate-500" @click="emit('facts')">{{ number(health.population_unknown_games) }} {{ health.population_unknown_games === 1 ? 'participant issue' : 'participant issues' }}</button>
                <span v-if="goals.legacy_active" data-hygiene-waiting class="text-amber-200">Waiting</span>
            </div>
        </div>
        <label class="flex items-center gap-1 px-1.5 text-slate-300 sm:px-0"><input v-model="showOnlyIssues" type="checkbox" class="size-3 rounded border-slate-600 bg-slate-900" /> Show issues only</label>
        <div v-for="area in areas" :key="area.key" :data-hygiene-area="area.key">
            <TierOneSourceAccordion :source="area.key" :name="area.name" :icon="area.key === 'league' ? 'arenas' : area.key === 'travel' ? 'schedule' : 'players'"
                :ref="component => component ? areaCards.set(area.key, component) : areaCards.delete(area.key)"
                :health="healthFor(area)" :monitor="monitorFor(area)" :busy="busy" count-label="Blockers" count-unit="checks"
                :count-value="blockerCount(area)" count-interactive
                @toggle="emit('allocate', { area: area.key, limit: $event ? Math.max(1, area.goal.worker_limit || 1) : 0 })" @inspect="inspectAreaIssues(area, $event)">
                <div class="space-y-2 pt-2">
                    <section v-if="findingsOpen[area.key]" data-hygiene-findings class="border-y border-sky-300/20 px-1.5 py-1 sm:px-0" :aria-label="`${area.name} ${findingsOpen[area.key]}`">
                        <div class="flex items-center justify-between"><strong class="text-[10px] text-slate-100">{{ findingsOpen[area.key] === 'blockers' ? 'Blockers' : 'Errors' }} · {{ findingsFor(area).length }} saved findings</strong><button type="button" class="text-sky-300" @click="delete findingsOpen[area.key]">Close findings</button></div>
                        <div class="max-h-56 overflow-y-auto">
                            <article v-for="(finding, index) in findingsFor(area)" :key="index" class="border-b border-slate-800 py-1">
                                <button v-if="findingTargets(finding).length || finding.operational && finding.game_id" type="button" data-hygiene-finding class="w-full text-left text-sky-200 underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="followFinding(finding, null, area.key)">{{ finding.date }} · {{ finding.game_id }} · {{ finding.cause }}<span v-if="finding.player_id"> · {{ finding.player_name || `Player ${finding.player_id}` }}</span><span v-if="finding.nhl_event_id != null"> · Event {{ finding.nhl_event_id }}</span><span v-if="finding.metric"> · {{ finding.metric }} · {{ finding.window }} · {{ finding.strength }}</span></button>
                                <p v-else class="text-red-200">{{ finding.date }} · {{ finding.game_id }} · {{ finding.cause }}<span v-if="finding.metric"> · {{ finding.metric }}</span></p>
                                <button v-for="target in findingTargets(finding).slice(1)" :key="`${target.tier}:${target.dataset}:${target.game_id}`" type="button" class="mr-2 text-sky-300" @click="followFinding(finding, target, area.key)">Tier {{ target.tier }} · {{ target.dataset }} · {{ target.game_id }}</button>
                                <button v-if="!finding.operational && repairAllowed(finding)" type="button" :disabled="busy" class="text-sky-300 disabled:opacity-40" @click="emit('repair', finding)">{{ confirmation === finding.game_id ? 'Confirm repair this game' : 'Repair this game' }}</button>
                            </article>
                        </div>
                        <p class="text-[8px] text-slate-500">Saved examples; repeated value checks can share one cause.<span v-if="area.goal.blockers_truncated"> First 50 task blockers shown.</span></p>
                        <p v-if="!findingsFor(area).length" class="text-slate-400">No matching individual findings are saved in this assessment yet.</p>
                    </section>
                    <label class="flex items-center gap-2 px-1.5 text-slate-300 sm:px-0">Worker allocation<input type="number" min="0" max="25" :aria-label="`${area.name} hygiene workers`" :value="area.goal.worker_limit" :disabled="busy || goals.available === false"
                        class="w-12 rounded border-slate-600 bg-[#101d29] px-1 py-0.5 text-[10px] text-white" @change="emit('allocate', { area: area.key, limit: Number($event.target.value) })" /></label>
                    <button type="button" class="px-1.5 text-sky-300 sm:px-0" @click="emit('inspect', area.key)">Inspect worker tasks</button>
                    <div class="h-16 overflow-y-auto">
                        <p class="px-1.5 text-slate-400 sm:px-0">{{ activityAvailable ? area.goal.workers?.length ?? 0 : '—' }} workers executing · {{ number(area.goal.remaining) }} tasks remaining · {{ area.goal.state }}</p>
                        <p v-for="worker in activityAvailable ? area.goal.workers ?? [] : []" :key="worker.task_id ?? worker.job_id" class="px-1.5 text-cyan-200 sm:px-0">{{ worker.game_date }} · {{ worker.game_id ?? 'League references' }} · {{ worker.server }} / {{ worker.pid }}<span v-if="worker.work_progress"> · {{ worker.work_progress.label }}</span></p>
                    </div>
                    <p v-if="area.not_captured?.length" class="px-1.5 text-amber-200 sm:px-0">Not captured: {{ area.not_captured.join('; ') }}. These require builder support; a repair cannot create them yet.</p>
                    <div class="h-8 overflow-y-auto"><p v-if="area.goal.last_error" class="px-1.5 text-red-300 sm:px-0">{{ area.goal.last_error }}</p><p v-else-if="area.goal.state === 'waiting'" class="px-1.5 text-amber-200 sm:px-0">{{ area.key === 'rankings' ? 'Requires the game’s entity metrics and matching league references. Check those allocations.' : 'Requires same-game team context. Check the Teams allocation.' }}</p></div>
                    <div class="flex gap-1 px-1.5 sm:px-0">
                        <select :aria-label="`${area.name} time window`" :value="selection(area.key).window" class="min-w-0 flex-1 rounded border-slate-700 bg-[#101d29] py-1 text-[9px]" @change="filter(area.key, 'window', $event.target.value)"><option value="*">All windows</option><option v-for="window in optionsFor(area, 'window')" :key="window" :value="window">{{ window }}</option></select>
                        <select :aria-label="`${area.name} strength`" :value="selection(area.key).strength" class="rounded border-slate-700 bg-[#101d29] py-1 text-[9px]" @change="filter(area.key, 'strength', $event.target.value)"><option value="*">All strengths</option><option v-for="strength in optionsFor(area, 'strength')" :key="strength" :value="strength">{{ strength }}</option></select>
                    </div>
                    <p v-if="!area.families?.length" class="px-1.5 text-slate-500 sm:px-0">No prepared metric checks for this area.</p>
                    <article v-for="family in area.families ?? []" :key="family.key" :data-hygiene-family="family.key" class="border-b border-slate-700/70">
                        <button type="button" :aria-expanded="Boolean(familiesOpen[familyKey(area, family)])" :aria-controls="`hygiene-${area.key}-${family.key}`" class="flex w-full items-center gap-2 px-1.5 py-1.5 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 sm:px-0" @click="toggleFamily(area, family)">
                            <span class="min-w-0 flex-1 font-semibold text-slate-100">{{ family.name }}</span><span class="text-slate-300">{{ pct(family.present, family.total) }} complete</span><span class="text-lime-300">{{ pct(family.pass, family.total) }} confirmed</span><span class="text-red-300">{{ pct(family.fail, family.total) }} errors</span>
                            <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="size-3 shrink-0 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="familiesOpen[familyKey(area, family)] ? 'rotate-180' : ''"><path d="m4 7 6 6 6-6" /></svg>
                        </button>
                        <div :id="`hygiene-${area.key}-${family.key}`" :aria-hidden="!familiesOpen[familyKey(area, family)]" :inert="!familiesOpen[familyKey(area, family)]" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="familiesOpen[familyKey(area, family)] ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                            <template v-if="familiesVisited[familyKey(area, family)]">
                            <p class="px-1.5 text-[8px] text-slate-500 sm:px-0">Header totals cover all windows and strengths. Up to 3 issue examples per cell.</p>
                            <div v-for="cell in cellsFor(area, family)" :key="`${cell.window}:${cell.strength}`" data-hygiene-cell class="border-t border-slate-800 px-1.5 py-1.5 sm:px-0">
                                <div class="flex flex-wrap gap-x-2"><strong class="text-slate-200">{{ cell.window }} · {{ cell.strength }}</strong><span>{{ number(cell.present) }}/{{ number(cell.total) }} present</span><span v-if="cell.calculation_checked != null" class="text-slate-400">{{ number(cell.calculation_checked) }} calculation checked</span><span class="text-lime-300">{{ pct(cell.pass, cell.total) }} confirmed</span><span class="text-red-300">{{ cell.fail }} errors</span><span class="text-amber-200">{{ cell.unknown }} unconfirmed · {{ cell.blocked }} source-blocked</span></div>
                                <div v-for="(sample, index) in cell.samples ?? []" :key="index" class="mt-1 text-slate-400"><p>{{ sample.date }} · {{ sample.game_id }} · {{ sample.player_id ? `Player ${sample.player_id}` : `Team ${sample.team_id}` }} · {{ sample.metric }} · {{ sample.cause }}</p>
                                    <button v-for="source in sample.dependency?.sources ?? []" :key="`${source.tier}:${source.dataset}:${source.game_id}`" type="button" data-hygiene-dependency class="block text-left text-sky-200 underline decoration-dotted underline-offset-2" @click="followFinding(sample, source, area.key)">Tier {{ source.tier }} · {{ source.dataset }} · {{ source.game_id }} · {{ source.state === 'paused' ? 'Waiting — press Play on this source' : source.state === 'repairing' ? 'Repairing — verification follows' : source.state === 'queued' ? 'Priority check requested by Tier 3' : source.state === 'awaiting_verification' ? 'Repair finished — awaiting verification' : source.state }}</button>
                                    <button v-if="repairAllowed(sample)" type="button" :disabled="busy" class="mt-0.5 text-sky-300 disabled:opacity-40" @click="emit('repair', sample)">{{ confirmation === sample.game_id ? 'Confirm repair this game' : 'Repair this game' }}</button>
                                    <p v-else class="text-amber-200">{{ sample.unsupported ? 'Builder support is required before this value can be created.' : sample.source_model_id !== pilotId ? 'Supplemental source: use its source maintenance.' : sample.dependency?.state === 'unknown' ? 'Dependency proof pending; existing values are retained.' : sample.cause === 'Quality proof unavailable' ? 'No supported quality proof is stored for this value.' : 'Repair the underlying Tier 1/2 source evidence first.' }}</p>
                                </div>
                            </div>
                            <p v-if="!cellsFor(area, family).length" class="px-1.5 py-1 text-slate-500 sm:px-0">No matching cells.</p>
                            </template>
                        </div></div>
                    </article>
                </div>
            </TierOneSourceAccordion>
        </div>
    </div>
</template>
