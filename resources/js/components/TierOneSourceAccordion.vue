<script setup>
import { computed, nextTick, ref, useId } from 'vue';
import TierOneMonitorControl from './TierOneMonitorControl.vue';
import TierOneSourceIcon from './TierOneSourceIcon.vue';
import { tierOneMonitorView } from '../admin/tier-one-monitor';

const props = defineProps({ source: { type: String, required: true }, name: { type: String, required: true },
    health: { type: Object, default: () => ({}) }, monitor: { type: Object, default: () => ({}) },
    seasons: { type: Array, default: () => [] }, busy: { type: Boolean, default: false },
    description: { type: String, default: '' }, icon: { type: String, default: '' },
    seasonKey: { type: String, default: 'sources' }, findingsLabel: { type: String, default: 'Inspect source findings' },
    countLabel: { type: String, default: 'Total games' }, countUnit: { type: String, default: 'games' },
    countValue: { type: Number, default: null }, countInteractive: { type: Boolean, default: false },
    highlighted: { type: Boolean, default: false } });
const emit = defineEmits(['toggle', 'inspect']);
const open = ref(false);
const header = ref(null);
let returnPosition = null;
let pendingScroll = false;
const contentId = useId();
const reducedMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
function settleScroll(event) {
    if (event && (event.target !== event.currentTarget || event.propertyName !== 'grid-template-rows')) return;
    if (!pendingScroll) return;
    pendingScroll = false;
    if (open.value && header.value) {
        window.scrollTo({ left: window.scrollX, top: Math.max(0, window.scrollY + header.value.getBoundingClientRect().top),
            behavior: reducedMotion() ? 'instant' : 'smooth' });
    } else if (returnPosition) {
        window.scrollTo({ ...returnPosition, behavior: reducedMotion() ? 'instant' : 'smooth' });
        returnPosition = null;
    }
}
async function toggleDetails() {
    const mobile = window.matchMedia?.('(max-width: 639px)').matches ?? false;
    if (!open.value) returnPosition = mobile ? { left: window.scrollX, top: window.scrollY } : null;
    open.value = !open.value;
    pendingScroll = mobile && (open.value || returnPosition !== null);
    await nextTick();
    if (reducedMotion()) settleScroll();
}
defineExpose({ expand: () => { if (!open.value) return toggleDetails(); } });
const number = value => value == null ? '—' : Number(value).toLocaleString('en-CA');
const percent = value => value == null ? '—' : `${number(value)}%`;
const time = value => value ? new Date(value).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : 'Not checked';
const date = value => value ? new Date(`${String(value).slice(0, 10)}T12:00:00`).toLocaleDateString(undefined,
    { month: 'short', day: 'numeric', year: 'numeric' }) : 'Not checked';
const view = computed(() => tierOneMonitorView(props.monitor));
const bounded = value => value == null ? null : Math.min(100, Math.max(0, Number(value)));
const complete = computed(() => bounded(props.health.coverage_pct));
const confirmed = computed(() => bounded(props.health.confirmed_pct));
const circumference = 2 * Math.PI * 48;
const errorPercent = health => Number(health.total) > 0 && Number(health.assessed) > 0
    ? Math.floor(1000 * Number(health.fail ?? 0) / Number(health.total)) / 10 : null;
const repair = computed(() => props.monitor.automatic_repair);
const statusText = computed(() => props.monitor.activity_unknown ? 'Worker activity unavailable' : props.monitor.status_label ?? (view.value.executing
    ? [view.value.label, props.monitor.current_game_date ? date(props.monitor.current_game_date) : null,
        props.monitor.current_game_id ? `Game ${props.monitor.current_game_id}` : 'Starting batch'].filter(Boolean).join(' · ')
    : view.value.label));
const statusTitle = computed(() => view.value.executing && props.monitor.worker_host
    ? `${statusText.value} · ${props.monitor.worker_host} / ${props.monitor.worker_pid}` : statusText.value);
const descriptions = { schedule: 'Game dates, teams and official results.', pbp: 'Game events and results in sequence.',
    boxscore: 'Official player and team game totals.', shifts: 'Recorded player shifts and ice time.',
    players: 'Player identities referenced by imported games.', arenas: 'Date-effective arena locations and references.' };
const rows = computed(() => [...props.seasons].sort((a, b) => String(b.season).localeCompare(String(a.season)))
    .map(season => ({ season: String(season.season), health: { total: season.total, ...(season[props.seasonKey]?.[props.source] ?? {}) } })));
const seasonLabel = season => `${season.slice(0, 4)}–${season.slice(6)}`;
</script>

<template>
    <section :data-ingestion-source="source" class="overflow-hidden rounded-none border-y bg-gradient-to-br from-[#112332] via-[#071522] to-[#030d16] px-0 py-1 transition-[border-color,box-shadow] duration-200 motion-reduce:transition-none sm:rounded-lg sm:border sm:px-2"
        :data-finding-highlight="highlighted || undefined"
        :class="highlighted ? 'border-sky-300 ring-2 ring-sky-400/70' : open || view.executing ? 'border-cyan-300/75 shadow-[0_0_18px_rgba(0,191,255,0.16),inset_0_0_12px_rgba(0,191,255,0.05)]' : 'border-sky-200/30 shadow-[inset_0_1px_0_rgba(186,230,253,0.1)]'">
        <header ref="header" class="space-y-1">
            <div class="flex items-center gap-1.5">
            <button type="button" :aria-expanded="open" :aria-controls="contentId" :aria-label="`${open ? 'Collapse' : 'Expand'} ${name} seasons`"
                class="flex min-w-0 flex-1 items-center gap-1.5 rounded text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300"
                @click="toggleDetails">
                <span class="flex size-6 shrink-0 items-center justify-center rounded-md border border-sky-200/30 bg-gradient-to-b from-sky-200/15 to-cyan-950/20 text-slate-100 shadow-[inset_0_1px_0_rgba(186,230,253,0.15)]"><TierOneSourceIcon :source="icon || source" class="size-4" /></span>
                <span class="min-w-0"><span class="block text-[11px] font-semibold leading-tight text-white">{{ name }}</span>
                    <span class="mt-0.5 flex items-center gap-1 text-[8px] leading-tight" :class="view.status === 'error' ? 'text-red-300' : view.enabled ? 'text-teal-200' : 'text-slate-400'">
                        <span aria-hidden="true" class="size-1.5 shrink-0 rounded-full" :class="view.enabled ? 'bg-teal-300 shadow-[0_0_7px_rgba(45,212,191,0.5)]' : 'bg-slate-500'" /><span data-source-status class="truncate" :title="statusTitle">{{ statusText }}</span>
                    </span>
                </span>
            </button>
            <TierOneMonitorControl :source="source" :name="name" :monitor="monitor" :busy="busy" controls-only command @toggle="emit('toggle', $event)" />
            <button type="button" :aria-expanded="open" :aria-controls="contentId" :aria-label="`${open ? 'Collapse' : 'Expand'} ${name} details`" class="flex size-6 shrink-0 items-center justify-center rounded border-l border-sky-200/25 text-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300" @click="toggleDetails">
                <svg data-disclosure-caret aria-hidden="true" viewBox="0 0 20 20" class="size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m4 7 6 6 6-6" /></svg>
            </button>
            </div>
            <dl class="grid grid-cols-4 divide-x divide-sky-200/25 rounded-none border border-sky-200/15 bg-gradient-to-b from-[#0d1d2b] to-[#05101a] py-0.5 text-center shadow-[inset_0_1px_0_rgba(186,230,253,0.05)] sm:rounded">
                <div class="flex min-w-0 flex-col px-0 sm:px-0.5" :title="`${number(health.pass)} of ${number(health.total)} ${countUnit} pass quality checks`"><dt class="order-2 text-[8px] leading-tight text-sky-100/80">Confirmed</dt><dd data-metric="confirmed" class="order-1 text-xs font-bold leading-tight text-[#8cf51f]">{{ percent(health.confirmed_pct) }}</dd></div>
                <div class="flex min-w-0 flex-col px-0 sm:px-0.5" :title="`${number(health.complete)} of ${number(health.total)} games have complete records`"><dt class="order-2 text-[8px] leading-tight text-sky-100/80">Complete</dt><dd data-metric="complete" class="order-1 text-xs font-bold leading-tight text-white">{{ percent(health.coverage_pct) }}</dd></div>
                <div class="flex min-w-0 flex-col px-0 sm:px-0.5"><dt class="order-2 text-[8px] leading-tight text-sky-100/80">{{ countLabel }}</dt><dd data-metric="total" class="order-1 text-xs font-bold leading-tight text-white"><button v-if="countInteractive" type="button" data-metric="blockers" :aria-label="`Inspect ${name} blockers`" :disabled="!countValue" class="underline decoration-dotted underline-offset-2 disabled:cursor-default disabled:no-underline" @click="emit('inspect', 'blockers')">{{ number(countValue) }}</button><template v-else>{{ number(health.total) }}</template></dd></div>
                <div class="flex min-w-0 flex-col px-0 sm:px-0.5"><dt class="order-2 text-[8px] leading-tight text-sky-100/80">Errors</dt><dd class="order-1"><button type="button" data-metric="errors" class="text-xs font-bold leading-tight disabled:cursor-default" :class="Number(health.fail) > 0 ? 'text-red-300 underline decoration-dotted underline-offset-2' : 'text-slate-300'" :disabled="!Number(health.fail)" :aria-label="`Inspect ${name} quality failures: ${number(health.fail)} ${countUnit}`" @click="emit('inspect', 'errors')"><span data-error-percentage>{{ percent(errorPercent(health)) }}</span><span class="block text-[8px] font-normal leading-tight text-slate-400">{{ number(health.fail) }} {{ countUnit }}</span></button></dd></div>
            </dl>
            <div class="relative h-0.5 overflow-hidden rounded-full bg-cyan-950/70" role="progressbar" :aria-label="`${name} records complete`" :aria-valuenow="complete ?? undefined" aria-valuemin="0" aria-valuemax="100">
                <span aria-hidden="true" data-complete-bar class="absolute inset-y-0 left-0 rounded-full bg-cyan-400 transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${complete ?? 0}%` }" />
                <span aria-hidden="true" data-confirmed-bar class="absolute inset-y-0 left-0 rounded-full bg-[#8cf51f] transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${Math.min(confirmed ?? 0, complete ?? 0)}%` }" />
            </div>
        </header>
        <div :id="contentId" :aria-hidden="!open" :inert="!open" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'" @transitionend="settleScroll">
            <div class="min-h-0 overflow-hidden">
                <slot>
                <div class="space-y-1.5 pt-2">
                    <p class="text-[9px] leading-snug text-sky-100/70">{{ description || descriptions[source] }} Confirmed means quality checks passed.</p>
                    <div data-source-activity class="text-[9px] leading-snug text-slate-400">
                        <p v-if="repair">Repair {{ repair.status }} · {{ repair.game_id }}</p>
                        <p v-if="view.enabled && ['players', 'arenas'].includes(source) && (Number(health.fail) > 0 || Number(health.missing) > 0 || Number(health.partial) > 0)">Reference maintenance required · Inspect source findings</p>
                        <p>Last activity {{ time(monitor.heartbeat_at ?? monitor.last_checked_at) }}</p>
                    </div>
                    <div data-source-status-hub class="grid grid-cols-2 items-center gap-1.5 rounded-none border border-cyan-300/30 bg-gradient-to-br from-cyan-900/10 to-[#020c15] px-0 py-1.5 sm:rounded-lg sm:px-1.5">
                        <div class="relative mx-auto aspect-square w-20" role="img" :aria-label="`${name}: ${percent(health.coverage_pct)} complete`">
                            <svg aria-hidden="true" viewBox="0 0 120 120" class="size-full -rotate-90"><circle cx="60" cy="60" r="48" fill="none" stroke="currentColor" stroke-width="8" class="text-cyan-950" /><circle data-completion-ring cx="60" cy="60" r="48" fill="none" stroke="currentColor" stroke-width="8" :stroke-dasharray="circumference" :stroke-dashoffset="circumference * (1 - (complete ?? 0) / 100)" class="text-cyan-400 drop-shadow-[0_0_5px_rgba(34,211,238,0.5)] transition-[stroke-dashoffset] duration-300 ease-out motion-reduce:transition-none" /></svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center"><strong class="text-sm font-bold tracking-tight text-white">{{ percent(health.coverage_pct) }}</strong><span class="mt-0.5 text-[8px] text-sky-100/80">Complete</span></div>
                        </div>
                        <div class="border-l border-cyan-200/35 py-2 text-center"><strong class="block text-xl font-bold tracking-tight text-[#8cf51f]">{{ percent(health.confirmed_pct) }}</strong><span class="mt-0.5 block text-[9px] text-slate-100">Confirmed</span></div>
                    </div>
                    <dl data-source-metadata class="grid grid-cols-3 divide-x divide-sky-200/30 rounded-none border border-sky-200/30 bg-gradient-to-br from-[#102230] to-[#030e18] py-1.5 text-center sm:rounded-lg">
                        <div class="flex min-w-0 flex-col items-center px-0 sm:px-1"><TierOneSourceIcon source="games" class="mb-1 size-3.5 text-slate-100" /><dt class="order-2 mt-0.5 text-[8px] text-sky-100/75">Games complete</dt><dd class="order-1 text-[9px] font-semibold leading-snug text-white">{{ number(health.complete) }} / {{ number(health.total) }}</dd></div>
                        <div class="flex min-w-0 flex-col items-center px-0 sm:px-1"><TierOneSourceIcon source="schedule" class="mb-1 size-3.5 text-slate-100" /><dt class="order-2 mt-0.5 text-[8px] text-sky-100/75">Latest game</dt><dd class="order-1 text-[9px] font-semibold leading-snug text-white">{{ date(health.latest_date) }}</dd></div>
                        <div class="flex min-w-0 flex-col items-center px-0 sm:px-1"><svg aria-hidden="true" viewBox="0 0 24 24" class="mb-1 size-3.5 text-slate-100" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9" /><path d="M12 6v6l4 3" /></svg><dt class="order-2 mt-0.5 text-[8px] text-sky-100/75">Last checked</dt><dd class="order-1 text-[9px] font-semibold leading-snug text-white">{{ time(monitor.last_checked_at ?? health.last_checked_at) }}</dd></div>
                    </dl>
                    <div class="space-y-0 rounded-none border-0 border-sky-200/25 bg-[#020c15]/50 px-0 py-1 sm:space-y-1 sm:rounded-lg sm:border sm:px-1">
                        <article v-for="row in rows" :key="row.season" :data-source-season="row.season" class="grid grid-cols-[1.2fr_1fr_1fr_1fr] items-center divide-x divide-sky-200/30 rounded-none border-b border-sky-200/25 bg-gradient-to-br from-[#102331] to-[#030e17] py-1.5 sm:rounded-md sm:border">
                            <div class="flex min-w-0 items-center gap-1 pl-1.5 pr-0 sm:px-1"><TierOneSourceIcon source="schedule" class="size-3.5 shrink-0 text-white" /><div><h4 class="text-[10px] font-semibold leading-tight text-white">{{ seasonLabel(row.season) }}</h4><p class="mt-0.5 text-[8px] leading-tight text-sky-100/75">{{ number(row.health.total) }} games</p></div></div>
                            <dl class="flex flex-col text-center"><dt class="order-2 text-[8px] leading-tight text-sky-100/75">Confirmed</dt><dd data-season-confirmed class="order-1 text-xs font-bold leading-tight text-[#8cf51f]">{{ percent(row.health.confirmed_pct) }}</dd></dl>
                            <dl class="flex flex-col text-center"><dt class="order-2 text-[8px] leading-tight text-sky-100/75">Complete</dt><dd data-season-complete class="order-1 text-xs font-bold leading-tight text-cyan-200">{{ percent(row.health.coverage_pct) }}</dd></dl>
                            <dl class="flex flex-col text-center"><dt class="order-2 text-[8px] leading-tight text-sky-100/75">Errors</dt><dd data-season-errors class="order-1 text-xs font-bold leading-tight" :class="Number(row.health.fail) > 0 ? 'text-red-300' : 'text-slate-300'">{{ percent(errorPercent(row.health)) }}<span class="block text-[8px] font-normal text-slate-400">{{ number(row.health.fail) }} games</span></dd></dl>
                        </article>
                    </div>
                    <p v-if="!rows.length" class="text-[9px]">Season details are not available yet.</p>
                    <div data-source-feedback class="h-8 overflow-y-auto text-[9px] leading-tight"><p v-if="monitor.error" class="text-red-300">{{ monitor.error }}</p></div>
                    <button type="button" class="rounded-md border border-cyan-300/20 px-1.5 py-1 text-[9px] text-cyan-200 transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-40 motion-reduce:transition-none" :disabled="!rows.length" @click="emit('inspect')">{{ findingsLabel }}</button>
                </div>
                </slot>
            </div>
        </div>
    </section>
</template>
