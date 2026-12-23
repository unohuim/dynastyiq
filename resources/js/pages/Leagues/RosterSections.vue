<script setup>
import { useId } from 'vue';
const props = defineProps({ modelValue: { type: Object, required: true } });
const emit = defineEmits(['update:modelValue']);
const prefix = useId();
const sections = [{ key: 'pro', label: 'Pro Roster' }, { key: 'minors', label: 'Minor League' }, { key: 'picks', label: 'Draft Picks' }];
function toggle(key) { emit('update:modelValue', { ...props.modelValue, [key]: !props.modelValue[key] }); }
</script>
<template>
    <div class="space-y-3">
        <section v-for="section in sections" :key="section.key" :data-roster-section="section.key" class="min-w-0 overflow-hidden rounded-xl border border-[#254052] bg-[#0b1e2b]">
            <h2><button :id="`${prefix}-${section.key}-toggle`" type="button" :aria-expanded="Boolean(modelValue[section.key])" :aria-controls="`${prefix}-${section.key}-panel`" :aria-label="`Toggle ${section.label}`" class="flex min-h-11 w-full items-center justify-between gap-3 bg-[#102a3b] px-3 py-2.5 text-left text-sm font-semibold transition-colors duration-150 hover:bg-[#15374c] focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-cyan-300 motion-reduce:transition-none" @click="toggle(section.key)">
                {{ section.label }}<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" class="size-4 shrink-0 text-slate-400 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="{ 'rotate-180': modelValue[section.key] }"><path d="m6 9 6 6 6-6" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button></h2>
            <Transition enter-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" leave-active-class="transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" enter-from-class="grid-rows-[0fr] opacity-0" enter-to-class="grid-rows-[1fr] opacity-100" leave-from-class="grid-rows-[1fr] opacity-100" leave-to-class="grid-rows-[0fr] opacity-0">
                <div v-show="modelValue[section.key]" :id="`${prefix}-${section.key}-panel`" role="region" :aria-labelledby="`${prefix}-${section.key}-toggle`" :aria-hidden="!modelValue[section.key]" :inert="!modelValue[section.key] || undefined" class="grid">
                    <div class="min-h-0 overflow-hidden"><slot :name="section.key"/></div>
                </div>
            </Transition>
        </section>
    </div>
</template>
