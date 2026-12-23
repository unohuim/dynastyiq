<script setup>
import { inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({ url: { type: String, required: true } });
const notify = inject('notify', () => {});
const rows = ref([]);
const status = ref('');
const loading = ref(false);
const error = ref('');
const currentPage = ref(1);
const lastPage = ref(1);
const total = ref(0);
const statuses = ['requested', 'contacted', 'waitlisted', 'closed'];
const requests = new Set();
let listing;
let disposed = false;

/** Load only this authorized league's bounded inventory; cancel obsolete filters. */
async function load(page = 1) {
    listing?.abort();
    const controller = new AbortController();
    listing = controller;
    requests.add(controller);
    loading.value = true;
    error.value = '';
    try {
        const url = new URL(props.url, window.location.origin);
        url.searchParams.set('page', String(page));
        if (status.value) url.searchParams.set('status', status.value);
        const response = await fetch(url.pathname + url.search, {
            credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal,
        });
        const data = await response.json().catch(() => ({}));
        if (controller.signal.aborted || disposed) return;
        if (!response.ok) throw new Error(data.message || 'Could not load prospective GMs.');
        if (!Array.isArray(data.data)) throw new Error('Could not load prospective GMs.');
        rows.value = data.data;
        currentPage.value = data.current_page;
        lastPage.value = data.last_page;
        total.value = data.total;
    } catch (failure) {
        if (!controller.signal.aborted && !disposed) error.value = failure.message || 'Could not load prospective GMs.';
    } finally {
        requests.delete(controller);
        if (!controller.signal.aborted && !disposed) loading.value = false;
    }
}

/** Save private commissioner tracking without modifying the applicant's request. */
async function save(row) {
    if (row.saving) return;
    row.saving = true;
    row.error = '';
    const controller = new AbortController();
    requests.add(controller);
    try {
        const response = await fetch(row.update_url, {
            method: 'PUT', credentials: 'same-origin', signal: controller.signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify({ status: row.status, notes: row.notes }),
        });
        const data = await response.json().catch(() => ({}));
        if (disposed || controller.signal.aborted) return;
        if (!response.ok) throw new Error(data.message || 'Could not save this candidate.');
        if (data.saved !== true) throw new Error('Could not confirm this update. Please try again.');
        notify({ type: 'success', message: 'Candidate updated.' });
    } catch (failure) {
        if (!disposed && !controller.signal.aborted) row.error = failure.message || 'Could not save this candidate.';
    } finally {
        requests.delete(controller);
        if (!disposed && !controller.signal.aborted) row.saving = false;
    }
}
watch(() => props.url, () => { rows.value = []; status.value = ''; load(); });
onMounted(() => load());
onBeforeUnmount(() => { disposed = true; requests.forEach(controller => controller.abort()); requests.clear(); });
</script>

<template>
    <section aria-label="Prospective GMs" :aria-busy="loading" class="space-y-3 rounded-lg border border-[var(--community-border)] p-3 sm:p-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="text-base font-semibold">Prospective GMs <span class="ml-1 text-xs text-slate-400">{{ total }}</span></h2><p class="mt-1 text-xs text-slate-400">Team requests and commissioner-only notes.</p></div>
            <div class="flex gap-2">
                <select v-model="status" aria-label="Filter candidates" class="!rounded-lg !py-2 !text-xs" @change="load(1)"><option value="">All active requests</option><option v-for="value in statuses" :key="value" :value="value">{{ value }}</option><option value="withdrawn">Withdrawn</option></select>
                <button type="button" :disabled="loading" class="!px-3 !py-2 !text-xs" @click="load(currentPage)">Refresh</button>
            </div>
        </header>
        <p v-if="loading" role="status" class="text-xs text-slate-400">Loading prospective GMs…</p>
        <div v-if="error" role="alert" class="flex items-center gap-2 text-sm text-rose-400">{{ error }}<button type="button" @click="load(currentPage)">Retry</button></div>
        <p v-if="!loading && !error && !rows.length" class="py-5 text-center text-sm text-slate-400">No matching requests yet.</p>
        <div class="divide-y divide-[var(--community-border)]">
            <article v-for="row in rows" :key="row.id" :data-prospect="row.id" class="grid gap-3 py-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-start">
                <div class="flex min-w-0 items-center gap-3"><img v-if="row.avatar" :src="row.avatar" alt="" class="size-9 rounded-full object-cover"/><div class="min-w-0"><h3 class="truncate text-sm font-semibold">{{ row.name }}</h3><p class="text-xs text-slate-400">{{ row.team }}</p><p class="mt-1 text-[10px] text-slate-400">Requested {{ new Date(row.requested_at).toLocaleString() }}<span v-if="row.withdrawn_at"> · Withdrawn</span></p></div></div>
                <label class="block text-xs text-slate-400">Private notes<textarea v-model="row.notes" :aria-label="`Private notes for ${row.name}`" maxlength="5000" rows="2" class="mt-1 block w-full !rounded-lg !text-xs" /></label>
                <div class="flex items-center gap-2"><select v-model="row.status" :aria-label="`Status for ${row.name}`" class="!rounded-lg !py-2 !text-xs"><option v-for="value in statuses" :key="value" :value="value">{{ value }}</option></select><button type="button" :disabled="row.saving" class="!px-3 !py-2 !text-xs" @click="save(row)">{{ row.saving ? 'Saving…' : 'Save' }}</button></div>
                <p v-if="row.error" role="alert" class="text-xs text-rose-400 lg:col-span-3">{{ row.error }}</p>
            </article>
        </div>
        <nav v-if="lastPage > 1" aria-label="Candidate pages" class="flex items-center justify-between gap-2 text-xs"><button type="button" :disabled="loading || currentPage <= 1" @click="load(currentPage - 1)">Previous</button><span>{{ currentPage }} / {{ lastPage }}</span><button type="button" :disabled="loading || currentPage >= lastPage" @click="load(currentPage + 1)">Next</button></nav>
    </section>
</template>
