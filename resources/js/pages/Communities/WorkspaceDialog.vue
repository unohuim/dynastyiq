<script setup>
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
const props = defineProps({ modelValue: Boolean, title: String, theme: { type: String, default: 'light' }, showHeader: { type: Boolean, default: true } });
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
    <dialog ref="dialog" :aria-label="title" class="m-auto max-h-[90dvh] w-[min(36rem,calc(100vw-1rem))] overflow-y-auto rounded-2xl border p-0 shadow-2xl backdrop:bg-slate-950/75" :class="theme === 'dark' ? 'border-slate-700 bg-slate-900 text-slate-100' : 'border-slate-200 bg-white text-slate-900'" @cancel.prevent="emit('update:modelValue', false)" @close="emit('update:modelValue', false)" @click="event => { if (event.target === dialog) emit('update:modelValue', false); }">
        <header v-if="showHeader" class="flex items-center justify-between border-b px-4 py-3" :class="theme === 'dark' ? 'border-slate-700' : 'border-slate-200'"><h2 class="font-semibold">{{ title }}</h2><button type="button" class="rounded-lg px-3 py-2 transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-indigo-400 motion-reduce:transition-none" :class="theme === 'dark' ? 'text-slate-300 hover:bg-slate-800' : 'text-slate-500 hover:bg-slate-100'" aria-label="Close dialog" @click="emit('update:modelValue', false)">✕</button></header>
        <div :class="showHeader ? 'p-4' : ''"><slot /></div>
    </dialog>
</template>
