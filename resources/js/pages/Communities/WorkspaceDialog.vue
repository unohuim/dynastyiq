<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
const props = defineProps({ modelValue: Boolean, title: String, showHeader: { type: Boolean, default: true } });
const emit = defineEmits(['update:modelValue']);
const dialog = ref(null);
let disposed = false;
watch(() => props.modelValue, async open => {
    await nextTick();
    if (disposed || open !== props.modelValue || !dialog.value) return;
    if (open && !dialog.value.open) dialog.value.showModal();
    else if (!open && dialog.value.open) dialog.value.close();
}, { immediate: true });
onBeforeUnmount(() => { disposed = true; dialog.value?.close(); });
</script>
<template>
    <dialog ref="dialog" :aria-label="title" class="m-auto max-h-[90dvh] w-[min(36rem,calc(100vw-1rem))] overflow-y-auto rounded-2xl border border-slate-600 bg-[#171c24] p-0 text-slate-100 shadow-2xl backdrop:bg-slate-950/75" @cancel.prevent="emit('update:modelValue', false)" @close="emit('update:modelValue', false)" @click="event => { if (event.target === dialog) emit('update:modelValue', false); }">
        <header v-if="showHeader" class="flex items-center justify-between border-b border-slate-700 px-4 py-3"><h2 class="font-semibold">{{ title }}</h2><button type="button" class="rounded-lg px-3 py-2 text-slate-300 hover:bg-slate-700 focus-visible:ring-2 focus-visible:ring-cyan-400" aria-label="Close dialog" @click="emit('update:modelValue', false)">✕</button></header>
        <div :class="showHeader ? 'p-4' : ''"><slot /></div>
    </dialog>
</template>
