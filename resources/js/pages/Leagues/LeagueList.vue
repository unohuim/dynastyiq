<script setup>
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import LeagueIcon from './LeagueIcon.vue';
const props = defineProps({ leagues: { type: Array, default: () => [] }, selected: Number });
defineEmits(['manage', 'select']);
const syncEvent = inject('leagueSyncStatus', ref(null));
const syncing = ref(new Set());
const timers = new Map();
watch(syncEvent, event => {
    if (!event) return;
    const id = Number(event.platform_league_id);
    clearTimeout(timers.get(id));
    if (event.status === 'processing') syncing.value = new Set([...syncing.value, id]);
    else if (['completed', 'failed'].includes(event.status)) timers.set(id, setTimeout(() => {
        const next = new Set(syncing.value); next.delete(id); syncing.value = next; timers.delete(id);
    }, 1800));
}, { immediate: true });
onBeforeUnmount(() => timers.forEach(timer => clearTimeout(timer)));
const query = ref('');
const filtered = computed(() => props.leagues.filter(league => `${league.name} ${league.platform}`.toLowerCase().includes(query.value.toLowerCase().trim())));
const initials = name => name?.split(/\s+/).filter(Boolean).slice(0, 2).map(word => word[0]).join('').toUpperCase();
</script>
<template>
    <div class="flex min-h-0 flex-col">
        <header class="flex items-center gap-3 px-4 pb-4 pt-5"><span class="grid size-10 place-items-center rounded-xl border border-[#33485b] bg-[#203246] text-2xl text-slate-200"><LeagueIcon name="league" class="size-7"/></span><div class="min-w-0 flex-1"><h2 class="text-sm font-bold uppercase">My Leagues</h2><p class="text-[11px] text-slate-400">{{ leagues.length }} connected leagues</p></div><button type="button" aria-label="Manage leagues" class="grid size-8 place-items-center rounded-lg bg-[#173b63] text-xl text-sky-200 hover:bg-[#21518a] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="$emit('manage')">+</button></header>
        <label class="relative mx-4 mb-4"><span class="sr-only">Search leagues</span><svg aria-hidden="true" class="absolute left-3 top-2.5 size-4 text-slate-300" viewBox="0 0 24 24" fill="none" stroke="currentColor"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><input v-model="query" type="search" placeholder="Search leagues…" class="w-full rounded-xl border border-[#294253] lg:rounded-full bg-[#142938] py-2 pl-9 pr-3 text-xs text-white placeholder:text-slate-400 focus:border-sky-400 focus:ring-sky-400" /></label>
        <div class="min-h-0 flex-1 overflow-y-auto overscroll-contain px-3 pb-5"><p class="mb-2 px-2 text-[10px] font-semibold tracking-wide text-slate-400">ALL LEAGUES ({{ leagues.length }})</p>
            <Link v-for="league in filtered" :key="league.id" :href="league.href" preserve-scroll :aria-current="selected === league.id ? 'page' : undefined" class="relative mb-1 flex min-h-14 items-center gap-3 rounded-xl border px-3 py-2 transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="selected === league.id ? 'border-[#008cff] bg-gradient-to-r from-[#073fc1] via-[#004191] to-[#082234] shadow-[inset_3px_0_0_#00d5ff,0_0_12px_#007cff45]' : 'border-transparent border-b-[#1b3546] hover:bg-[#132c3d]'" @click="$emit('select')">
                <img v-if="league.logo_url" :src="league.logo_url" alt="" class="size-9 shrink-0 rounded-lg object-contain" loading="lazy"/><span v-else class="grid size-9 shrink-0 place-items-center rounded-lg bg-[#4b657c] text-xs font-semibold" :class="selected === league.id ? 'bg-gradient-to-br from-violet-500 to-blue-700' : ''">{{ initials(league.name) }}</span><div class="min-w-0 flex-1"><p class="truncate text-[13px] font-semibold">{{ league.name }}</p><p class="mt-0.5 text-[10px] capitalize text-slate-300">{{ league.platform }}</p></div><span v-if="selected === league.id" aria-label="Selected league" class="text-sm text-sky-300">✓</span>
            <span v-if="syncing.has(league.id)" :aria-label="`Syncing ${league.name}`" class="absolute inset-x-3 bottom-0 h-0.5 overflow-hidden rounded bg-sky-950"><span class="block h-full w-full animate-pulse bg-sky-400 motion-reduce:animate-none"/></span></Link><p v-if="!filtered.length" class="px-2 py-6 text-xs text-slate-400">No leagues match your search.</p>
        </div>
    </div>
</template>
