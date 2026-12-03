<script setup>
import { computed } from 'vue';
import { tierOneMonitorView } from '../admin/tier-one-monitor';

const props = defineProps({ source: { type: String, required: true }, name: { type: String, required: true },
    monitor: { type: Object, default: () => ({}) }, busy: { type: Boolean, default: false }, compact: { type: Boolean, default: false } });
const emit = defineEmits(['toggle']);
const view = computed(() => tierOneMonitorView(props.monitor));
const time = value => value ? new Date(value).toLocaleString() : 'Not checked';
const buttonClass = 'inline-flex size-7 items-center justify-center rounded border transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:cursor-not-allowed disabled:opacity-40 motion-reduce:transition-none';
</script>

<template>
    <div :data-source-monitor="source" class="min-w-0 space-y-1 text-[9px]">
        <div class="flex min-h-7 items-center gap-1.5">
            <span class="mr-auto flex min-w-0 items-center gap-1" :class="view.status === 'error' ? 'text-red-300' : view.enabled ? 'text-emerald-300' : 'text-slate-400'">
                <span aria-hidden="true" class="size-1.5 shrink-0 rounded-full" :class="view.executing ? 'bg-emerald-300' : view.enabled ? 'bg-sky-400' : 'bg-slate-500'" />{{ view.label }}
            </span>
            <button type="button" :class="[buttonClass, view.enabled ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300' : 'border-slate-600 text-slate-300 hover:bg-slate-700']"
                :aria-label="`Play ${name} monitoring`" :aria-pressed="view.enabled" :disabled="busy || !view.canPlay"
                title="Keep checking this source until paused" @click="emit('toggle', true)">
                <svg aria-hidden="true" viewBox="0 0 20 20" class="size-3" fill="currentColor"><path d="m6 3 11 7-11 7V3Z" /></svg>
            </button>
            <button type="button" :class="[buttonClass, 'border-slate-600 text-slate-300 hover:bg-slate-700']"
                :aria-label="`Pause ${name} monitoring`" :disabled="busy || !view.canPause"
                title="Finish the claimed batch, save progress and pause" @click="emit('toggle', false)">
                <svg aria-hidden="true" viewBox="0 0 20 20" class="size-3" fill="currentColor"><path d="M5 3h4v14H5zM12 3h4v14h-4z" /></svg>
            </button>
        </div>
        <div class="h-1 overflow-hidden rounded bg-slate-700/70" role="progressbar" :aria-label="`${name} scan progress`" :aria-valuenow="view.percent ?? undefined" aria-valuemin="0" aria-valuemax="100">
            <div class="h-full rounded bg-sky-500 transition-[width] duration-300 ease-out motion-reduce:transition-none" :style="{ width: `${view.percent ?? 0}%` }" />
        </div>
        <div v-if="!compact" class="h-16 overflow-y-auto text-[8px] leading-4 text-slate-400">
            <p>{{ view.progress }} · {{ monitor.workers ?? 0 }} checking</p>
            <p>{{ view.game || `Last checked: ${time(monitor.last_checked_at)}` }}</p>
            <p v-if="view.executing && monitor.worker_host" class="truncate">{{ monitor.worker_host }} / {{ monitor.worker_pid }}</p>
            <p v-if="view.error" class="text-red-300">{{ view.error }}</p>
        </div>
    </div>
</template>
