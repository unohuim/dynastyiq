<script setup>
defineProps({ row: { type: Object, required: true }, prefix: { type: String, required: true }, pending: Boolean, ready: Boolean });
defineEmits(['edit', 'duplicate', 'delete', 'send']);
const actions = [{ key: 'edit', label: 'Edit' }, { key: 'duplicate', label: 'Duplicate' }, { key: 'delete', label: 'Delete' }, { key: 'send', label: 'Send now' }];
const busy = row => ['queued', 'building', 'sending'].includes(row.latest_delivery?.status);
const helper = (action, row, ready) => action.key !== 'send' ? action.label : !ready ? 'Send now · apply pending migration' : busy(row) ? `Send now · ${row.latest_delivery.status}` : row.latest_delivery?.status === 'failed' ? `Send now · last attempt failed: ${row.latest_delivery.error}` : row.latest_delivery?.status === 'sent' ? 'Send now · last attempt sent' : 'Send now';
</script>
<template>
    <div class="flex shrink-0 items-center gap-0.5 sm:gap-1" aria-label="Notification actions">
        <button v-for="action in actions" :key="action.key" type="button" class="group relative inline-flex h-8 w-7 shrink-0 sm:w-8 items-center justify-center !p-1.5 transition-colors duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-400 disabled:cursor-not-allowed disabled:opacity-40 motion-reduce:transition-none" :aria-label="`${action.label} ${row.name}`" :title="helper(action, row, ready)" :aria-describedby="`${prefix}-${row.id}-${action.key}-help`" :disabled="action.key === 'send' && (pending || busy(row) || !ready)" :class="action.key === 'delete' ? 'text-red-400' : action.key === 'send' && row.latest_delivery?.status === 'failed' ? 'text-red-400' : action.key === 'send' ? 'text-cyan-400' : ''" @click="$emit(action.key)">
            <svg v-if="action.key === 'send' && (pending || busy(row))" aria-hidden="true" class="h-4 w-4 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2" opacity=".25"/><path d="M21 12a9 9 0 0 0-9-9" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
            <svg v-else aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                <template v-if="action.key === 'edit'"><path d="m9.5 3-.6 2.4-1.8 1-2.4-.6-2.5 4.3 1.8 1.7v2.1l-1.8 1.7 2.5 4.3 2.4-.6 1.8 1 .6 2.4h5l.6-2.4 1.8-1 2.4.6 2.5-4.3-1.8-1.7v-2.1l1.8-1.7-2.5-4.3-2.4.6-1.8-1-.6-2.4z"/><circle cx="12" cy="13" r="3"/></template>
                <template v-else-if="action.key === 'duplicate'"><rect x="8" y="8" width="12" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h3"/></template>
                <template v-else-if="action.key === 'delete'"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7"/></template>
                <path v-else d="m8 5 11 7-11 7z" fill="currentColor" stroke="none"/>
            </svg>
            <span :id="`${prefix}-${row.id}-${action.key}-help`" role="tooltip" class="pointer-events-none absolute bottom-full right-0 z-20 mb-2 hidden w-max max-w-64 whitespace-normal rounded-md bg-slate-950 px-2 py-1 text-left text-[11px] font-normal text-white shadow-lg group-hover:block group-focus-visible:block">{{ helper(action, row, ready) }}</span>
        </button>
    </div>
</template>
