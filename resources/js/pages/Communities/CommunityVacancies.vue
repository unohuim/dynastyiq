<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
const props = defineProps({ url: String });
const rows = ref([]), loading = ref(false), error = ref('');
let request;
async function load() {
    request?.abort(); const current = new AbortController(); request = current;
    loading.value = true; error.value = '';
    try {
        const response = await fetch(props.url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: current.signal });
        const data = await response.json().catch(() => ({}));
        if (current.signal.aborted) return;
        if (!response.ok || !Array.isArray(data.data)) throw new Error(data.message || 'Could not load vacant teams.');
        rows.value = data.data;
    } catch (failure) { if (!current.signal.aborted) error.value = failure.message; }
    finally { if (!current.signal.aborted) loading.value = false; }
}
onMounted(load); onBeforeUnmount(() => request?.abort());
</script>
<template>
    <section aria-label="Vacant teams" :aria-busy="loading" class="surface space-y-3">
        <header class="flex items-center justify-between gap-3"><h2 class="font-semibold">Vacant Teams <span class="text-xs muted">{{ rows.length }}</span></h2><button type="button" :disabled="loading" @click="load">Refresh</button></header>
        <p class="text-xs muted">Availability is set by community managers under each league’s Teams tab.</p>
        <p v-if="loading" role="status" class="text-sm muted">Loading vacant teams…</p>
        <p v-if="error" role="alert" class="text-sm text-rose-400">{{ error }}</p>
        <p v-if="!loading && !error && !rows.length" class="py-4 text-sm muted">No teams are marked Vacant.</p>
        <article v-for="row in rows" :key="row.id" class="flex items-center justify-between gap-3 border-b divider py-3"><div><h3 class="text-sm font-semibold">{{ row.team }}</h3><p class="text-xs muted">{{ row.league }}</p></div><a v-if="row.url" :href="row.url" class="text-xs text-cyan-300">Roster / Claim →</a><span v-else class="text-xs muted">Roster link not published</span></article>
    </section>
</template>
