<script setup>
import { computed, ref, useId } from 'vue';
import TierOneMonitorControl from './TierOneMonitorControl.vue';
import { tierOneMonitorView } from '../admin/tier-one-monitor';

const props = defineProps({ source: { type: String, required: true }, name: { type: String, required: true },
    health: { type: Object, default: () => ({}) }, monitor: { type: Object, default: () => ({}) },
    seasons: { type: Array, default: () => [] }, busy: { type: Boolean, default: false } });
const emit = defineEmits(['toggle', 'inspect']);
const open = ref(false);
const contentId = useId();
const number = value => value == null ? '—' : Number(value).toLocaleString('en-CA');
const percent = value => value == null ? '—' : `${number(value)}%`;
const time = value => value ? new Date(value).toLocaleString() : 'Not checked';
const rows = computed(() => [...props.seasons].sort((a, b) => String(a.season).localeCompare(String(b.season)))
    .map(season => {
        const monitor = props.monitor.by_season?.[String(season.season)] ?? { available: props.monitor.available };
        return { season: String(season.season), health: season.sources?.[props.source] ?? {}, monitor,
            view: tierOneMonitorView(monitor) };
    }));
const seasonLabel = season => `${season.slice(0, 4)}–${season.slice(6)}`;
</script>

<template>
    <section :data-ingestion-source="source" class="py-2">
        <header class="space-y-1.5">
            <button type="button" :aria-expanded="open" :aria-controls="contentId" :aria-label="`${open ? 'Collapse' : 'Expand'} ${name} seasons`"
                class="flex w-full items-center justify-between gap-2 rounded text-left text-[10px] font-medium text-slate-200 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300"
                @click="open = !open">
                <span>{{ name }}</span>
                <svg aria-hidden="true" viewBox="0 0 16 16" class="size-3 shrink-0 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor"><path d="m4 6 4 4 4-4" /></svg>
            </button>
            <TierOneMonitorControl :source="source" :name="name" :monitor="monitor" :busy="busy" compact @toggle="emit('toggle', $event)" />
            <div class="flex items-center justify-between gap-2 text-[9px]">
                <span class="text-emerald-200" :title="`${number(health.pass)} of ${number(health.total)} games pass quality checks`"><strong>{{ percent(health.confirmed_pct) }}</strong> confirmed</span>
                <span class="text-sky-200" :title="`${number(health.complete)} of ${number(health.total)} games have complete source records`"><strong>{{ percent(health.coverage_pct) }}</strong> complete</span>
            </div>
        </header>
        <div :id="contentId" :aria-hidden="!open" :inert="!open" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'">
            <div class="min-h-0 overflow-hidden">
                <div class="space-y-2 pt-2 text-[8px] text-slate-400">
                    <p>Confirmed = quality checks passed. Complete = required source records present.</p>
                    <article v-for="row in rows" :key="row.season" :data-source-season="row.season" class="space-y-1 rounded border border-[#294052] bg-[#101d28] p-2">
                        <div class="flex items-center justify-between gap-2"><h4 class="text-[9px] font-medium text-slate-200">{{ seasonLabel(row.season) }}</h4><span :class="row.view.status === 'error' ? 'text-red-300' : row.view.enabled ? 'text-emerald-300' : 'text-slate-400'">{{ row.view.label }}</span></div>
                        <div class="h-1 overflow-hidden rounded bg-slate-700/70" role="progressbar" :aria-label="`${name} ${seasonLabel(row.season)} scan progress`" :aria-valuenow="row.view.percent ?? undefined" aria-valuemin="0" aria-valuemax="100"><div class="h-full rounded bg-sky-500 transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${row.view.percent ?? 0}%` }" /></div>
                        <div class="flex justify-between gap-2"><span class="text-emerald-200">{{ percent(row.health.confirmed_pct) }} confirmed</span><span class="text-sky-200">{{ percent(row.health.coverage_pct) }} complete</span></div>
                        <p>{{ number(row.health.assessed) }} / {{ number(row.health.total) }} assessed · {{ row.view.progress }}</p>
                        <p>{{ number(row.health.missing) }} missing · {{ number(row.health.partial) }} partial · {{ number(row.health.fail) }} quality issues</p>
                        <p>{{ number(row.health.unchecked) }} unchecked · {{ number(row.health.unassessed) }} unassessed</p>
                        <p>Latest game {{ row.health.latest_date ?? 'Not checked' }}</p>
                        <p>Last checked {{ time(row.monitor.last_checked_at ?? row.health.last_checked_at) }}</p>
                        <div data-season-activity class="h-12 overflow-y-auto">
                            <p>{{ row.view.executing ? `${row.monitor.workers} checking · ${row.view.game}` : 'No checker executing' }}</p>
                            <p v-if="row.view.executing && row.monitor.worker_host">{{ row.monitor.worker_host }} / {{ row.monitor.worker_pid }}</p>
                            <p v-if="row.view.error" class="text-red-300">{{ row.view.error }}</p>
                        </div>
                    </article>
                    <p v-if="!rows.length">Season details are not available yet.</p>
                    <div class="h-8 overflow-y-auto"><p v-if="monitor.error" class="text-red-300">{{ monitor.error }}</p></div>
                    <button type="button" class="rounded text-[9px] text-sky-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-40" :disabled="!rows.length" @click="emit('inspect')">Inspect source findings</button>
                </div>
            </div>
        </div>
    </section>
</template>
