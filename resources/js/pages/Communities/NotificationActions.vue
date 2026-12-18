<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';

defineProps({ row: { type: Object, required: true }, prefix: { type: String, required: true }, pending: Boolean, ready: Boolean });
const emit = defineEmits(['edit', 'duplicate', 'delete', 'send']);
const menu = ref(null);
const expanded = ref(false);
const actions = [{ key: 'edit', label: 'Edit' }, { key: 'duplicate', label: 'Duplicate' }, { key: 'delete', label: 'Delete' }];
const busy = row => ['queued', 'building', 'sending'].includes(row.latest_delivery?.status);
const sendHelp = (row, ready) => !ready ? 'Send now · apply pending migration' : busy(row) ? `Send now · ${row.latest_delivery.status}` : row.latest_delivery?.status === 'failed' ? `Send now · last attempt failed: ${row.latest_delivery.error}` : row.latest_delivery?.status === 'sent' ? 'Send now · last attempt sent' : 'Send now';
function closeMenu(restoreFocus = false) {
    if (!menu.value?.open) return;
    menu.value.open = false;
    expanded.value = false;
    if (restoreFocus) menu.value.querySelector('summary')?.focus();
}
function act(key) { closeMenu(true); emit(key); }
function outside(event) { if (!menu.value?.contains(event.target)) closeMenu(); }
onMounted(() => document.addEventListener('pointerdown', outside));
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside));
</script>

<template>
    <div class="flex shrink-0 items-center justify-end gap-2 sm:gap-3" aria-label="Notification actions">
        <button type="button" class="group relative inline-flex h-8 w-10 shrink-0 items-center justify-center rounded-md border border-cyan-400 !p-0 text-cyan-400 transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-400 disabled:cursor-not-allowed disabled:opacity-40 motion-reduce:transition-none" :aria-label="`Send now ${row.name}`" :title="sendHelp(row, ready)" :aria-describedby="`${prefix}-${row.id}-send-help`" :disabled="pending || busy(row) || !ready" :class="row.latest_delivery?.status === 'failed' ? '!border-red-400 !text-red-400' : ''" @click="emit('send')">
            <svg v-if="pending || busy(row)" aria-hidden="true" class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2" opacity=".25"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <svg v-else aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="currentColor"><path d="m8 4 12 8-12 8z"/></svg>
            <span :id="`${prefix}-${row.id}-send-help`" role="tooltip" class="pointer-events-none absolute bottom-full right-0 z-20 mb-2 hidden w-max max-w-64 rounded-md bg-slate-950 px-2 py-1 text-left text-[11px] font-normal text-white shadow-lg group-hover:block group-focus-visible:block">{{ sendHelp(row, ready) }}</span>
        </button>
        <details ref="menu" class="relative" @toggle="expanded = $event.target.open" @keydown.esc.stop.prevent="closeMenu(true)">
            <summary class="group relative flex h-8 w-8 cursor-pointer list-none items-center justify-center rounded-md transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-400 motion-reduce:transition-none [&::-webkit-details-marker]:hidden" :aria-label="`More actions for ${row.name}`" :aria-expanded="expanded" :aria-controls="`${prefix}-${row.id}-actions`" title="More actions">
                <svg aria-hidden="true" class="h-5 w-5" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="1.8"/><circle cx="12" cy="12" r="1.8"/><circle cx="19" cy="12" r="1.8"/></svg>
                <span role="tooltip" class="pointer-events-none absolute bottom-full right-0 z-20 mb-2 hidden w-max rounded-md bg-slate-950 px-2 py-1 text-[11px] font-normal text-white group-hover:block group-focus-visible:block">More actions</span>
            </summary>
            <div v-if="expanded" :id="`${prefix}-${row.id}-actions`" class="absolute right-0 top-full z-30 mt-1 flex gap-1 rounded-lg border border-slate-500/40 bg-[var(--note-bg,var(--community-surface,#0d1b24))] p-1.5 shadow-xl" :aria-label="`Manage ${row.name}`">
                <button v-for="action in actions" :key="action.key" type="button" class="group relative inline-flex h-9 w-9 items-center justify-center rounded-md !p-0 transition-colors duration-150 hover:bg-cyan-400/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-400 motion-reduce:transition-none" :class="action.key === 'delete' ? 'text-red-400' : ''" :aria-label="`${action.label} ${row.name}`" :title="action.label" @click="act(action.key)">
                    <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                        <template v-if="action.key === 'edit'"><path d="m9.5 3-.6 2.4-1.8 1-2.4-.6-2.5 4.3 1.8 1.7v2.1l-1.8 1.7 2.5 4.3 2.4-.6 1.8 1 .6 2.4h5l.6-2.4 1.8-1 2.4.6 2.5-4.3-1.8-1.7v-2.1l1.8-1.7-2.5-4.3-2.4.6-1.8-1-.6-2.4z"/><circle cx="12" cy="13" r="3"/></template>
                        <template v-else-if="action.key === 'duplicate'"><rect x="8" y="8" width="12" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h3"/></template>
                        <path v-else d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/>
                    </svg>
                    <span role="tooltip" class="pointer-events-none absolute bottom-full right-0 mb-2 hidden w-max rounded-md bg-slate-950 px-2 py-1 text-[11px] font-normal text-white group-hover:block group-focus-visible:block">{{ action.label }}</span>
                </button>
            </div>
        </details>
    </div>
</template>
