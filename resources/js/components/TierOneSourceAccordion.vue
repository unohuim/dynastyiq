<script setup>
import { computed, ref, useId } from 'vue';
import TierOneMonitorControl from './TierOneMonitorControl.vue';
import TierOneSourceIcon from './TierOneSourceIcon.vue';
import { tierOneMonitorView } from '../admin/tier-one-monitor';

const props = defineProps({ source: { type: String, required: true }, name: { type: String, required: true },
    health: { type: Object, default: () => ({}) }, monitor: { type: Object, default: () => ({}) },
    seasons: { type: Array, default: () => [] }, busy: { type: Boolean, default: false } });
const emit = defineEmits(['toggle', 'inspect']);
const open = ref(false);
const contentId = useId();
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
const descriptions = { schedule: 'Game dates, teams and official results.', pbp: 'Game events and results in sequence.',
    boxscore: 'Official player and team game totals.', shifts: 'Recorded player shifts and ice time.',
    players: 'Player identities referenced by imported games.', arenas: 'Date-effective arena locations and references.' };
const rows = computed(() => [...props.seasons].sort((a, b) => String(a.season).localeCompare(String(b.season)))
    .map(season => ({ season: String(season.season), health: { total: season.total, ...(season.sources?.[props.source] ?? {}) } })));
const seasonLabel = season => `${season.slice(0, 4)}–${season.slice(6)}`;
</script>

<template>
    <section :data-ingestion-source="source" class="overflow-hidden rounded-2xl border bg-gradient-to-br from-[#112332] via-[#071522] to-[#030d16] p-3 transition-[border-color,box-shadow] duration-200 motion-reduce:transition-none sm:p-4"
        :class="open || view.executing ? 'border-cyan-300/75 shadow-[0_0_18px_rgba(0,191,255,0.16),inset_0_0_12px_rgba(0,191,255,0.05)]' : 'border-sky-200/30 shadow-[inset_0_1px_0_rgba(186,230,253,0.1)]'">
        <header class="space-y-3">
            <div class="flex items-center gap-2">
            <button type="button" :aria-expanded="open" :aria-controls="contentId" :aria-label="`${open ? 'Collapse' : 'Expand'} ${name} seasons`"
                class="flex min-w-0 flex-1 items-center gap-2 rounded-xl text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 sm:gap-3"
                @click="open = !open">
                <span class="flex size-9 shrink-0 items-center justify-center rounded-xl border border-sky-200/30 bg-gradient-to-b from-sky-200/15 to-cyan-950/20 text-slate-100 shadow-[inset_0_1px_0_rgba(186,230,253,0.15)] sm:size-11"><TierOneSourceIcon :source="source" class="size-6 sm:size-7" /></span>
                <span class="min-w-0"><span class="block text-[13px] font-semibold leading-tight text-white sm:text-base">{{ name }}</span>
                    <span class="mt-1 flex items-center gap-1.5 text-[9px] leading-tight sm:text-[10px]" :class="view.status === 'error' ? 'text-red-300' : view.enabled ? 'text-teal-200' : 'text-slate-400'">
                        <span aria-hidden="true" class="size-1.5 shrink-0 rounded-full" :class="view.enabled ? 'bg-teal-300 shadow-[0_0_7px_rgba(45,212,191,0.5)]' : 'bg-slate-500'" />{{ view.label }}
                    </span>
                </span>
            </button>
            <TierOneMonitorControl :source="source" :name="name" :monitor="monitor" :busy="busy" controls-only command @toggle="emit('toggle', $event)" />
            <button type="button" :aria-expanded="open" :aria-controls="contentId" :aria-label="`${open ? 'Collapse' : 'Expand'} ${name} details`" class="flex h-8 w-6 shrink-0 items-center justify-center rounded border-l border-sky-200/25 text-slate-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 sm:ml-1 sm:w-8" @click="open = !open">
                <svg data-disclosure-caret aria-hidden="true" viewBox="0 0 20 20" class="size-4 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" stroke-width="1.8"><path d="m4 7 6 6 6-6" /></svg>
            </button>
            </div>
            <dl class="grid grid-cols-3 divide-x divide-sky-200/25 rounded-xl border border-sky-200/15 bg-gradient-to-b from-[#0d1d2b] to-[#05101a] py-2 text-center shadow-[inset_0_1px_0_rgba(186,230,253,0.05)]">
                <div class="flex min-w-0 flex-col px-1" :title="`${number(health.pass)} of ${number(health.total)} games pass quality checks`"><dt class="order-2 text-[9px] text-sky-100/80 sm:text-[10px]">Confirmed</dt><dd data-metric="confirmed" class="order-1 text-xl font-bold leading-tight text-[#8cf51f] sm:text-2xl">{{ percent(health.confirmed_pct) }}</dd></div>
                <div class="flex min-w-0 flex-col px-1" :title="`${number(health.complete)} of ${number(health.total)} games have complete source records`"><dt class="order-2 text-[9px] text-sky-100/80 sm:text-[10px]">Complete</dt><dd data-metric="complete" class="order-1 text-xl font-bold leading-tight text-white sm:text-2xl">{{ percent(health.coverage_pct) }}</dd></div>
                <div class="flex min-w-0 flex-col px-1"><dt class="order-2 text-[9px] text-sky-100/80 sm:text-[10px]">Total games</dt><dd data-metric="total" class="order-1 text-xl font-bold leading-tight text-white sm:text-2xl">{{ number(health.total) }}</dd></div>
            </dl>
            <div class="relative h-1 overflow-hidden rounded-full bg-cyan-950/70" role="progressbar" :aria-label="`${name} records complete`" :aria-valuenow="complete ?? undefined" aria-valuemin="0" aria-valuemax="100">
                <span aria-hidden="true" data-complete-bar class="absolute inset-y-0 left-0 rounded-full bg-cyan-400 transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${complete ?? 0}%` }" />
                <span aria-hidden="true" data-confirmed-bar class="absolute inset-y-0 left-0 rounded-full bg-[#8cf51f] transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${Math.min(confirmed ?? 0, complete ?? 0)}%` }" />
            </div>
        </header>
        <div :id="contentId" :aria-hidden="!open" :inert="!open" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'">
            <div class="min-h-0 overflow-hidden">
                <div class="space-y-3 pt-4">
                    <p class="text-[11px] leading-relaxed text-sky-100/70">{{ descriptions[source] }} Confirmed means quality checks passed.</p>
                    <div data-source-status-hub class="grid grid-cols-2 items-center gap-3 rounded-2xl border border-cyan-300/30 bg-gradient-to-br from-cyan-900/10 to-[#020c15] px-3 py-4 sm:px-5">
                        <div class="relative mx-auto aspect-square w-full max-w-40" role="img" :aria-label="`${name}: ${percent(health.coverage_pct)} complete`">
                            <svg aria-hidden="true" viewBox="0 0 120 120" class="size-full -rotate-90"><circle cx="60" cy="60" r="48" fill="none" stroke="currentColor" stroke-width="8" class="text-cyan-950" /><circle data-completion-ring cx="60" cy="60" r="48" fill="none" stroke="currentColor" stroke-width="8" :stroke-dasharray="circumference" :stroke-dashoffset="circumference * (1 - (complete ?? 0) / 100)" class="text-cyan-400 drop-shadow-[0_0_5px_rgba(34,211,238,0.5)] transition-[stroke-dashoffset] duration-300 ease-out motion-reduce:transition-none" /></svg>
                            <div class="absolute inset-0 flex flex-col items-center justify-center"><strong class="text-2xl font-bold tracking-tight text-white sm:text-4xl">{{ percent(health.coverage_pct) }}</strong><span class="mt-1 text-xs text-sky-100/80 sm:text-sm">Complete</span></div>
                        </div>
                        <div class="border-l border-cyan-200/35 py-6 text-center"><strong class="block text-4xl font-bold tracking-tight text-[#8cf51f] sm:text-5xl">{{ percent(health.confirmed_pct) }}</strong><span class="mt-2 block text-sm text-slate-100 sm:text-base">Confirmed</span></div>
                    </div>
                    <dl data-source-metadata class="grid grid-cols-3 divide-x divide-sky-200/30 rounded-2xl border border-sky-200/30 bg-gradient-to-br from-[#102230] to-[#030e18] py-3 text-center">
                        <div class="flex min-w-0 flex-col items-center px-1.5"><TierOneSourceIcon source="games" class="mb-2 size-5 text-slate-100" /><dt class="order-2 mt-1 text-[9px] text-sky-100/75 sm:text-[11px]">Games complete</dt><dd class="order-1 text-[10px] font-semibold text-white sm:text-sm">{{ number(health.complete) }} / {{ number(health.total) }}</dd></div>
                        <div class="flex min-w-0 flex-col items-center px-1.5"><TierOneSourceIcon source="schedule" class="mb-2 size-5 text-slate-100" /><dt class="order-2 mt-1 text-[9px] text-sky-100/75 sm:text-[11px]">Latest game</dt><dd class="order-1 text-[10px] font-semibold text-white sm:text-sm">{{ date(health.latest_date) }}</dd></div>
                        <div class="flex min-w-0 flex-col items-center px-1.5"><svg aria-hidden="true" viewBox="0 0 24 24" class="mb-2 size-5 text-slate-100" fill="none" stroke="currentColor" stroke-width="1.7"><circle cx="12" cy="12" r="9" /><path d="M12 6v6l4 3" /></svg><dt class="order-2 mt-1 text-[9px] text-sky-100/75 sm:text-[11px]">Last checked</dt><dd class="order-1 text-[10px] font-semibold text-white sm:text-sm">{{ time(monitor.last_checked_at ?? health.last_checked_at) }}</dd></div>
                    </dl>
                    <div class="space-y-2 rounded-2xl border border-sky-200/25 bg-[#020c15]/50 p-2 sm:p-3">
                        <article v-for="row in rows" :key="row.season" :data-source-season="row.season" class="grid grid-cols-[1.2fr_1fr_1fr] items-center divide-x divide-sky-200/30 rounded-xl border border-sky-200/25 bg-gradient-to-br from-[#102331] to-[#030e17] py-3">
                            <div class="flex min-w-0 items-center gap-1.5 px-2 sm:gap-2 sm:px-3"><TierOneSourceIcon source="schedule" class="size-5 shrink-0 text-white sm:size-6" /><div><h4 class="text-xs font-semibold text-white sm:text-lg">{{ seasonLabel(row.season) }}</h4><p class="mt-0.5 text-[9px] text-sky-100/75 sm:text-[11px]">{{ number(row.health.total) }} games</p></div></div>
                            <dl class="flex flex-col text-center"><dt class="order-2 text-[9px] text-sky-100/75 sm:text-[11px]">Confirmed</dt><dd data-season-confirmed class="order-1 text-xl font-bold text-[#8cf51f] sm:text-2xl">{{ percent(row.health.confirmed_pct) }}</dd></dl>
                            <dl class="flex flex-col text-center"><dt class="order-2 text-[9px] text-sky-100/75 sm:text-[11px]">Complete</dt><dd data-season-complete class="order-1 text-xl font-bold text-cyan-200 sm:text-2xl">{{ percent(row.health.coverage_pct) }}</dd></dl>
                        </article>
                    </div>
                    <p v-if="!rows.length">Season details are not available yet.</p>
                    <div data-source-feedback class="h-8 overflow-y-auto text-[10px]"><p v-if="monitor.error" class="text-red-300">{{ monitor.error }}</p></div>
                    <button type="button" class="rounded-lg border border-cyan-300/20 px-3 py-1.5 text-[11px] text-cyan-200 transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-40 motion-reduce:transition-none" :disabled="!rows.length" @click="emit('inspect')">Inspect source findings</button>
                </div>
            </div>
        </div>
    </section>
</template>
