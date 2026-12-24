<script setup>
import { inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import WorkspaceDialog from './WorkspaceDialog.vue';

const props = defineProps({ url: { type: String, required: true } });
const notify = inject('notify', () => {});
const rows = ref([]);
const status = ref('');
const loading = ref(false);
const error = ref('');
const currentPage = ref(1);
const lastPage = ref(1);
const total = ref(0);
const servers = ref([]), joinUrl = ref(''), linkUrl = ref('');
const sort = ref('joined_at'), direction = ref('desc');
const editor = ref(null), actionBusy = ref(false), actionError = ref('');
const polls = new Set();
const roleBusy = ref(null);
const statuses = ['requested', 'contacted', 'waitlisted', 'closed'];
const requests = new Set();
let listing;
let listVersion = 0;
let disposed = false;

/** Load only this authorized community's bounded inventory; cancel obsolete filters. */
async function load(page = 1) {
    listVersion += 1; polls.forEach(clearTimeout); polls.clear();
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
        if (sort.value !== 'joined_at' || direction.value !== 'desc') { url.searchParams.set('sort', sort.value); url.searchParams.set('direction', direction.value); }
        const response = await fetch(url.pathname + url.search, {
            credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal,
        });
        const data = await response.json().catch(() => ({}));
        if (controller.signal.aborted || disposed) return;
        if (!response.ok) throw new Error(data.message || 'Could not load the waitlist.');
        if (!Array.isArray(data.data)) throw new Error('Could not load the waitlist.');
        rows.value = data.data;
        servers.value = data.servers ?? []; joinUrl.value = data.join_url ?? ''; linkUrl.value = data.link_url ?? '';
        rows.value.forEach(row => { if (['queued', 'running'].includes(row.action?.status)) poll(row, row.action); });
        currentPage.value = data.current_page;
        lastPage.value = data.last_page;
        total.value = data.total;
    } catch (failure) {
        if (!controller.signal.aborted && !disposed) error.value = failure.message || 'Could not load the waitlist.';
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
/** Explicit recruiting actions share the existing CSRF and safe-response boundary. */
async function post(url, body) {
    const controller = new AbortController(); requests.add(controller);
    try {
        const response = await fetch(url, { method: 'POST', credentials: 'same-origin', signal: controller.signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '' },
            body: JSON.stringify(body) });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || 'The action could not be confirmed.');
        return data;
    } finally { requests.delete(controller); }
}
function openAction(row, kind) {
    editor.value = { row, kind, server_id: servers.value[0]?.id ?? '', message: '', confirmation: '', request_id: crypto.randomUUID() };
    actionError.value = '';
}
async function submitAction() {
    if (!editor.value || actionBusy.value) return;
    actionBusy.value = true; actionError.value = '';
    const edit = editor.value;
    try {
        const action = await post(edit.row.action_url, { kind: edit.kind, server_id: edit.server_id || null,
            message: edit.message || null, confirmation: edit.confirmation || null, request_id: edit.request_id });
        if (disposed) return;
        edit.row.action = action;
        if (edit.kind === 'leave') edit.row.left_at = new Date().toISOString();
        if (edit.kind === 'join') edit.row.left_at = null;
        editor.value = null;
        poll(edit.row, action);
    } catch (failure) { if (!disposed) actionError.value = failure.message; }
    finally { if (!disposed) actionBusy.value = false; }
}
function poll(row, action, count = 0, version = listVersion) {
    row.action = action;
    if (disposed || version !== listVersion || !['queued', 'running'].includes(action.status) || count >= 120) return;
    const timer = setTimeout(async () => {
        polls.delete(timer);
        const controller = new AbortController(); requests.add(controller);
        try {
            const response = await fetch(action.status_url, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'application/json' } });
            if (response.ok && !disposed) poll(row, await response.json(), count + 1, version);
        } catch { /* Retain the last known status; explicit Refresh reloads it. */ }
        finally { requests.delete(controller); }
    }, 1500);
    polls.add(timer);
}
async function publishLink() {
    try { const data = await post(linkUrl.value, {}); if (!disposed) joinUrl.value = data.url; }
    catch (failure) { if (!disposed) error.value = failure.message; }
}
async function configureRole(server) {
    if (roleBusy.value !== null) return;
    roleBusy.value = server.id;
    try { const data = await post(server.role_url, { create: true }); if (!disposed) { server.role_id = data.role_id; notify({ type: 'success', message: 'Waitlist role configured.' }); } }
    catch (failure) { if (!disposed) error.value = failure.message; }
    finally { if (!disposed) roleBusy.value = null; }
}
watch(() => props.url, () => { rows.value = []; status.value = ''; load(); });
onMounted(() => load());
onBeforeUnmount(() => { disposed = true; polls.forEach(clearTimeout); polls.clear(); requests.forEach(controller => controller.abort()); requests.clear(); });
</script>

<template>
    <section aria-label="Community waitlist" :aria-busy="loading" class="space-y-3 rounded-lg border border-[var(--community-border)] p-3 sm:p-4">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><h2 class="text-base font-semibold">Waitlist <span class="ml-1 text-xs text-slate-400">{{ total }}</span></h2><p class="mt-1 text-xs text-slate-400">Community candidates, team interests and private notes.</p></div>
            <div class="flex gap-2">
                <select v-model="status" aria-label="Filter candidates" class="!rounded-lg !py-2 !text-xs" @change="load(1)"><option value="">All active candidates</option><option v-for="value in statuses" :key="value" :value="value">{{ value }}</option><option value="left">Left waitlist</option></select>
                <button type="button" :disabled="loading" class="!px-3 !py-2 !text-xs" @click="load(currentPage)">Refresh</button>
            </div>
        </header>
        <div class="flex flex-wrap items-center gap-2 text-xs"><label>Sort <select v-model="sort" aria-label="Sort waitlist" class="!py-1 !text-xs" @change="load(1)"><option value="joined_at">Joined</option><option value="display_name">Name</option><option value="status">Status</option></select></label><button type="button" aria-label="Reverse waitlist order" @click="direction = direction === 'asc' ? 'desc' : 'asc'; load(1)">{{ direction === 'asc' ? '↑' : '↓' }}</button><a v-if="joinUrl" :href="joinUrl" class="break-all text-cyan-300">Join Waitlist link ↗</a><button v-else-if="linkUrl" type="button" @click="publishLink">Create join link</button></div>
        <details v-if="servers.length" class="text-xs"><summary class="cursor-pointer">Discord Waitlist role settings</summary><div v-for="server in servers" :key="server.id" class="mt-2 flex items-center justify-between gap-2"><span>{{ server.name }} · {{ server.role_id ? 'Configured' : 'Not configured' }}</span><button type="button" :disabled="roleBusy !== null" @click="configureRole(server)">Use / create Waitlist role</button></div><p class="mt-2 text-slate-400">The bot needs Manage Roles and a position above Waitlist. No GM roles are changed.</p></details>
        <p v-if="loading" role="status" class="text-xs text-slate-400">Loading waitlist…</p>
        <div v-if="error" role="alert" class="flex items-center gap-2 text-sm text-rose-400">{{ error }}<button type="button" @click="load(currentPage)">Retry</button></div>
        <p v-if="!loading && !error && !rows.length" class="py-5 text-center text-sm text-slate-400">No matching requests yet.</p>
        <div class="divide-y divide-[var(--community-border)]">
            <article v-for="row in rows" :key="row.id" :data-prospect="row.id" class="grid gap-3 py-3 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] lg:items-start">
                <div class="flex min-w-0 items-center gap-3"><img v-if="row.avatar" :src="row.avatar" alt="" class="size-9 rounded-full object-cover"/><div class="min-w-0"><h3 class="truncate text-sm font-semibold">{{ row.name }}</h3><p v-for="interest in row.interests" :key="interest.league + interest.team" class="text-xs text-slate-400">{{ interest.league }} · {{ interest.team }}</p><p class="mt-1 text-[10px] text-slate-400">Joined {{ new Date(row.joined_at).toLocaleString() }}<span v-if="row.left_at"> · Left waitlist</span></p></div></div>
                <label class="block text-xs text-slate-400">Private notes<textarea v-model="row.notes" :aria-label="`Private notes for ${row.name}`" maxlength="5000" rows="2" class="mt-1 block w-full !rounded-lg !text-xs" /></label>
                <div class="flex items-center gap-2"><select v-model="row.status" :aria-label="`Status for ${row.name}`" class="!rounded-lg !py-2 !text-xs"><option v-for="value in statuses" :key="value" :value="value">{{ value }}</option></select><button type="button" :disabled="row.saving" class="!px-3 !py-2 !text-xs" @click="save(row)">{{ row.saving ? 'Saving…' : 'Save' }}</button></div>
                <div class="flex flex-wrap items-center gap-2 lg:col-span-3"><button type="button" class="!py-1 !text-xs" @click="openAction(row, row.left_at ? 'join' : 'leave')">{{ row.left_at ? 'Restore to Waitlist' : 'Remove from Waitlist' }}</button><button v-if="!row.left_at" type="button" class="!py-1 !text-xs" :disabled="!servers.length" @click="openAction(row, 'message')">Message</button><button type="button" class="!py-1 !text-xs !text-rose-400" :disabled="!servers.length" @click="openAction(row, 'kick')">Remove from Discord…</button><span v-if="row.action" class="text-[10px] text-slate-400">{{ row.action.kind }} · {{ row.action.status }}<span v-if="row.action.error"> · {{ row.action.error }}</span></span></div>
                <p v-if="row.error" role="alert" class="text-xs text-rose-400 lg:col-span-3">{{ row.error }}</p>
            </article>
        </div>
        <nav v-if="lastPage > 1" aria-label="Candidate pages" class="flex items-center justify-between gap-2 text-xs"><button type="button" :disabled="loading || currentPage <= 1" @click="load(currentPage - 1)">Previous</button><span>{{ currentPage }} / {{ lastPage }}</span><button type="button" :disabled="loading || currentPage >= lastPage" @click="load(currentPage + 1)">Next</button></nav>
        <WorkspaceDialog :model-value="!!editor" :title="editor?.kind === 'message' ? 'Message candidate' : editor?.kind === 'kick' ? 'Remove from Discord server' : 'Waitlist membership'" theme="dark" @update:model-value="value => { if (!value && !actionBusy) editor = null; }">
            <form v-if="editor" class="space-y-4" @submit.prevent="submitAction"><p class="text-sm">{{ editor.row.name }}</p>
                <p v-if="['join', 'leave'].includes(editor.kind)" class="text-sm text-slate-400">{{ editor.kind === 'leave' ? 'Remove this person from the community waitlist and remove their Waitlist role. Existing teams, team requests and server membership remain unchanged.' : 'Restore this person to the community waitlist and synchronize the Waitlist role.' }}</p>
                <label v-else class="block text-sm">Discord server<select v-model="editor.server_id" required aria-label="Action Discord server" class="mt-1 w-full"><option v-for="server in servers" :key="server.id" :value="server.id">{{ server.name }}</option></select></label>
                <label v-if="editor.kind === 'message'" class="block text-sm">Message<textarea v-model="editor.message" required maxlength="1800" rows="5" class="mt-1 w-full" /></label>
                <template v-if="editor.kind === 'kick'"><p class="text-sm text-rose-300">This removes the person from the selected server, even if they manage a team there. It does not remove them from other servers or transfer their teams.</p><label class="block text-sm">Type REMOVE to confirm<input v-model="editor.confirmation" required pattern="REMOVE" class="mt-1 w-full" /></label></template>
                <p v-if="actionError" role="alert" class="text-sm text-rose-400">{{ actionError }}</p><div class="flex justify-end gap-2"><button type="button" :disabled="actionBusy" @click="editor = null">Cancel</button><button type="submit" :disabled="actionBusy">{{ actionBusy ? 'Submitting…' : editor.kind === 'message' ? 'Send DM' : 'Confirm' }}</button></div>
            </form>
        </WorkspaceDialog>
    </section>
</template>
