<script setup>
import { inject, onBeforeUnmount, reactive, ref, watch } from 'vue';
import axios from 'axios';

const props = defineProps({ models: { type: Array, default: () => [] }, fleet: { type: Object, default: () => ({}) } });
const emit = defineEmits(['inspect']);
const notify = inject('notify', () => {});
const rows = ref([]);
const open = reactive({});
const busy = reactive({});
const errors = reactive({});
let disposed = false;
watch(() => props.models, values => {
    rows.value = values.map(value => {
        const previous = rows.value.find(row => row.model_id === value.model_id);
        if (previous && (busy[value.model_id] || (previous.changed_at ?? '') > (value.changed_at ?? ''))) {
            return { ...value, mode: previous.mode, build_enabled: previous.build_enabled, changed_at: previous.changed_at };
        }
        return value;
    });
}, { immediate: true, deep: true });
const number = value => value == null ? '—' : Number(value).toLocaleString();
const working = id => props.fleet.available === true
    ? (props.fleet.workers ?? []).filter(worker => worker.state === 'busy' && worker.prepared_build_id === id) : null;
const phase = value => ({ sources: 'Verifying repaired source facts', queued: 'Queued', reference: 'Train reference', collect: 'Collecting verified Train games', reduce: 'Combining saved Train contributions', fit: 'Fitting defensive references',
    history: 'Preparing bucket histories', targets: 'Finalizing histories', complete: 'Prepared', confidence: 'Preparing confidence evidence',
    goalies: 'Preparing goalie ratings', matchup: 'Preparing Matchup facts', engine_inputs: 'Saving finished engine inputs', pregame: 'Waiting for saved Pregame inputs' }[value] ?? value);
const status = build => build.stale || build.status === 'superseded' ? 'Outdated' : build.status === 'prepared' ? 'Prepared'
    : build.status === 'failed' ? 'Failed' : build.status === 'paused' ? 'Paused'
        : build.status === 'waiting' ? (build.phase === 'sources' ? 'Waiting for source verification' : `Waiting on reference #${build.reference_id}`)
            : working(build.id)?.length ? 'Working' : 'Queued';
async function save(row, changes = {}) {
    if (busy[row.model_id] || !row.available || !row.control_url) return;
    busy[row.model_id] = true; errors[row.model_id] = '';
    try {
        const { data } = await axios.put(row.control_url, {
            build_enabled: row.build_enabled, mode: row.mode, ...changes,
        }, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (disposed) return;
        rows.value = rows.value.map(value => value.model_id === row.model_id ? data.prepared_inputs : value);
        notify({ type: 'success', message: data.message ?? 'Prediction input settings updated.' });
    } catch (error) {
        if (disposed) return;
        errors[row.model_id] = Object.values(error.response?.data?.errors ?? {}).flat()[0]
            ?? error.response?.data?.message ?? 'Unable to update prediction inputs.';
        notify({ type: 'error', message: errors[row.model_id] });
    } finally { if (!disposed) busy[row.model_id] = false; }
}
async function changeMode(row, event) {
    const select = event.target;
    await save(row, { mode: select.value });
    if (!disposed) select.value = rows.value.find(value => value.model_id === row.model_id)?.mode ?? row.mode;
}
onBeforeUnmount(() => { disposed = true; });
</script>

<template>
    <section v-if="rows.length" data-prepared-inputs aria-label="Prepared prediction inputs" class="mb-2 border-b border-cyan-300/20 text-[10px] text-slate-300">
        <p class="py-1 text-[11px] font-semibold text-cyan-100">Prediction inputs</p>
        <article v-for="row in rows" :key="row.model_id" :data-prepared-model="row.model_id" class="border-b border-slate-800 last:border-b-0">
            <div class="flex items-center gap-2 py-1.5">
                <button type="button" :aria-label="`Inspect ${row.model_name} prediction inputs`" :aria-expanded="Boolean(open[row.model_id])" :aria-controls="`prepared-inputs-${row.model_id}`"
                    class="flex min-w-0 flex-1 items-center gap-1 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300" @click="open[row.model_id] = !open[row.model_id]">
                    <svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="size-3 shrink-0 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open[row.model_id] ? 'rotate-180' : ''"><path d="m4 7 6 6 6-6" /></svg>
                    <span class="truncate text-slate-100">{{ row.model_name }}</span>
                    <span class="ml-auto whitespace-nowrap">{{ number(row.engine_complete_games ?? row.complete_games) }} / {{ number(row.eligible_games) }} prepared</span>
                </button>
                <button type="button" :aria-label="`${row.build_enabled ? 'Pause' : 'Start'} ${row.model_name} input preparation`" :title="`${row.build_enabled ? 'Pause' : 'Start'} input preparation`"
                    :disabled="busy[row.model_id] || !row.available" class="shrink-0 rounded p-1 text-cyan-200 transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-30 motion-reduce:transition-none"
                    @click="save(row, { build_enabled: !row.build_enabled })">
                    <svg aria-hidden="true" viewBox="0 0 20 20" fill="currentColor" class="size-3.5"><path v-if="row.build_enabled" d="M5 3h3v14H5zm7 0h3v14h-3z" /><path v-else d="m5 3 12 7-12 7z" /></svg>
                </button>
            </div>
            <Transition enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" enter-from-class="grid-rows-[0fr] opacity-0" enter-to-class="grid-rows-[1fr] opacity-100"
                leave-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" leave-from-class="grid-rows-[1fr] opacity-100" leave-to-class="grid-rows-[0fr] opacity-0">
                <div v-show="open[row.model_id]" :id="`prepared-inputs-${row.model_id}`" :aria-hidden="!open[row.model_id]" :inert="!open[row.model_id]" class="grid grid-rows-[1fr] opacity-100">
                    <div class="min-h-0 overflow-hidden">
                        <div class="space-y-2 pb-2">
                            <p v-if="!row.available" class="text-amber-200">The prepared-input migration is required before these controls can be used.</p>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="text-cyan-200">Predictions read saved Pregame inputs</span>
                                <label class="flex items-center gap-1">Research comparison
                                    <select :aria-label="`${row.model_name} prediction reader`" :value="row.mode" :disabled="busy[row.model_id] || !row.available" class="rounded border-slate-700 bg-[#101d29] py-0.5 text-[10px] disabled:opacity-40" @change="changeMode(row, $event)">
                                        <option value="legacy">Historical oracle</option><option value="shadow">Compare both</option><option value="prepared">Prepared research reader · requires parity</option>
                                    </select>
                                </label>
                                <span>{{ number(row.parity?.games?.length) }} parity matches</span>
                                <span :class="row.parity?.failures ? 'text-red-300' : 'text-slate-400'">{{ number(row.parity?.failures) }} mismatches</span>
                                <span :class="row.source_quality_gaps ? 'text-amber-200' : 'text-slate-400'">{{ number(row.source_quality_gaps) }} source gaps</span>
                            </div>
                            <p v-if="errors[row.model_id]" role="alert" class="text-red-300">{{ errors[row.model_id] }}</p>
                            <p v-if="row.parity?.last_error" class="text-amber-200">Comparison failed · {{ row.parity.last_error }}</p>
                            <div v-for="(example, index) in row.parity?.examples?.slice(-3) ?? []" :key="index" class="text-amber-200">
                                <p>Game {{ example.game_id }} · comparison differences</p>
                                <p v-for="(difference, item) in [...(example.input?.examples ?? []), ...(example.outcome?.examples ?? [])].slice(0, 3)" :key="item" class="break-all text-[9px]">{{ difference.path }} · {{ difference.reason || `${difference.expected} → ${difference.actual}` }}</p>
                            </div>
                            <p v-if="!row.builds?.length" class="text-slate-500">No prepared input builds yet.</p>
                            <p v-if="row.test_admission" class="text-slate-400">Test cutoffs · {{ row.test_admission.complete ? 'Admission finished' : 'Admission pending' }} · {{ number(row.requested_games) }} requested · Build #{{ row.test_admission.build_id }}</p>
                            <div v-for="build in row.builds ?? []" :key="build.id" :data-prepared-build="build.id" class="border-l-2 border-cyan-400/30 pl-2">
                                <div class="flex flex-wrap items-center gap-x-2"><span class="text-slate-100">{{ build.kind === 'reference' ? 'Model reference' : build.kind === 'engine' ? 'Engine inputs' : 'Historical inputs' }} #{{ build.id }}</span><span :class="build.stale || build.status === 'failed' ? 'text-amber-200' : 'text-cyan-200'">{{ status(build) }}</span></div>
                                <p>{{ phase(build.phase) }} · {{ number(build.cursor) }}{{ build.total == null ? ' processed' : ` / ${number(build.total)}` }}</p>
                                <p v-if="build.progress && Object.keys(build.progress).length" class="text-[10px] text-slate-400">
                                    {{ number(build.progress.collected_games) }} Train collected · {{ number(build.progress.history_games) }} history saved ·
                                    {{ number(build.progress.pending_games) }} sources waiting · {{ number(build.progress.changed_games) }} changes pending ·
                                    {{ number(build.progress.fit_rebuilds) }} fits · {{ number(build.progress.history_replays) }} history replays
                                </p>
                                <p class="text-slate-500">Cutoff {{ build.source_cutoff_at }} · Updated {{ build.updated_at }}</p>
                                <p v-if="working(build.id) === null" class="text-slate-500">Worker activity unavailable</p>
                                <p v-else class="text-slate-400">{{ working(build.id).length }} executing<span v-for="worker in working(build.id)" :key="worker.id"> · {{ worker.server }} / {{ worker.pid }}</span></p>
                                <p v-if="build.last_error" class="text-amber-200">{{ build.last_error }}</p>
                            </div>
                            <button v-if="row.builds?.some(build => build.status === 'failed' && !build.stale)" type="button" :disabled="busy[row.model_id]" :aria-label="`Retry ${row.model_name} failed preparation`" class="rounded px-2 py-1 text-cyan-200 ring-1 ring-cyan-400/30 disabled:opacity-40" @click="save(row, { build_enabled: true, retry: true })">Retry failed preparation</button>
                            <button v-if="row.test_season && row.available" type="button" :disabled="busy[row.model_id]" :aria-label="`Prepare ${row.model_name} Test season inputs`" class="rounded px-2 py-1 text-cyan-200 ring-1 ring-cyan-400/30 disabled:opacity-40" @click="save(row, { build_enabled: true, prepare_test: true })">Prepare Test season inputs</button>
                            <button v-for="finding in row.findings ?? []" :key="finding.game_id" type="button" class="block w-full text-left text-amber-200 underline decoration-dotted focus-visible:ring-2 focus-visible:ring-cyan-300" @click="emit('inspect', finding)">{{ finding.matchup || finding.game_id }} · {{ finding.date }} · {{ finding.reason }}</button>
                            <p v-for="(issues, team) in row.team_issues ?? {}" :key="team" class="text-amber-200">Team {{ team }} · {{ issues.join('; ') }}</p>
                            <p class="text-[9px] text-slate-500">Prepared counts cover published engine inputs and Matchup fields. A changed lineup still requires its matching input snapshot. Source gaps and numerical parity are separate checks.</p>
                        </div>
                    </div>
                </div>
            </Transition>
        </article>
    </section>
</template>
