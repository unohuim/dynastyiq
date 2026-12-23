<script setup>
/** Controlled loading feedback for an explicit user action; never starts work. */
defineProps({
    active: { type: Boolean, default: false },
    label: { type: String, default: 'Loading…' },
});
</script>

<template>
    <Teleport to="body">
        <div v-if="active" data-app-loading-overlay role="status" aria-live="polite" aria-atomic="true"
             class="fixed inset-0 z-[200] flex items-center justify-center bg-slate-950/70 px-6 backdrop-blur-sm">
            <div class="flex flex-col items-center gap-4 rounded-2xl border border-slate-600/60 bg-slate-900/95 px-8 py-7 text-center text-slate-100 shadow-2xl">
                <svg data-loading-spinner aria-hidden="true" viewBox="0 0 48 48" fill="none"
                     class="size-12 animate-spin text-cyan-300 motion-reduce:animate-none">
                    <circle cx="24" cy="24" r="19" stroke="currentColor" stroke-width="3" opacity="0.2" />
                    <path d="M24 5a19 19 0 0 1 19 19" stroke="currentColor" stroke-width="3" stroke-linecap="round" />
                </svg>
                <p class="text-sm font-medium">{{ label }}</p>
            </div>
        </div>
    </Teleport>
</template>
