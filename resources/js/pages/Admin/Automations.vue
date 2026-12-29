<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
import WorkspaceDialog from '../Communities/WorkspaceDialog.vue';
import AutomationCommands from './AutomationCommands.vue';

defineOptions({ layout: AppLayout });
const props = defineProps({ initial: { type: Object, default: null }, endpoints: { type: Object, required: true }, embedded: { type: Boolean, default: false } });
const page = usePage();
const notify = inject('notify', () => {});
const overview = ref(props.initial), tab = ref('overview'), rows = ref([]), commands = ref({ definitions: [], registered: [], usage: [] });
const loading = ref(false), error = ref(''), dialog = ref(null), saving = ref(false), dialogError = ref('');
const currentPage = ref(1), lastPage = ref(1), total = ref(0);
const q = ref(''), guild = ref(''), channel = ref(''), from = ref(''), to = ref(''), conversation = ref('');
const features = ['commands', 'welcome', 'roles', 'recruiting', 'reports', 'drafts'];
const tabs = ['overview', 'servers', 'conversations', 'activity', 'commands'];
const requests = new Set();
let timer, listing, disposed = false, polling = false;
const when = value => value ? new Date(value).toLocaleString() : 'Not observed';
const seconds = value => value == null ? '—' : value < 60 ? `${Math.round(value)}s` : value < 3600 ? `${Math.floor(value / 60)}m` : `${Math.floor(value / 3600)}h ${Math.floor(value % 3600 / 60)}m`;
const healthy = value => value === true ? 'Configured' : value === false ? 'Missing' : 'Unknown';
const status = computed(() => {
    const observed = overview.value.latest_process_control;
    const fresh = observed?.updated_at && Date.now() - new Date(observed.updated_at).getTime() < 90000;
    return overview.value.status === 'unknown' && fresh && observed?.result?.status === 'stopped' ? 'stopped' : overview.value.status;
});
const tokenChecks = computed(() => [
    { name: 'App', health: overview.value.app_health, at: null },
    { name: 'Queue worker', health: overview.value.worker_health, at: overview.value.worker_checked_at },
    { name: 'Bot', health: overview.value.runtime, at: overview.value.heartbeat_at },
]);

async function request(url, options = {}) {
    const controller = options.controller || new AbortController();
    requests.add(controller);
    try {
        const { controller: ignored, ...settings } = options;
        const response = await fetch(url, { credentials: 'same-origin', ...settings, signal: controller.signal,
            headers: { Accept: 'application/json', ...(settings.body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': page.props.shell?.csrf || '' } : {}), ...settings.headers } });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.message || 'DIQ could not confirm this request.');
        return data;
    } finally { requests.delete(controller); }
}
async function refreshOverview(quiet = false) {
    if (polling) return;
    polling = true;
    try { const data = await request(props.endpoints.overview); if (!disposed) overview.value = data; }
    catch (failure) { if (!quiet && !disposed) error.value = failure.message; }
    finally { polling = false; }
}
async function load(number = 1) {
    listing?.abort();
    const controller = new AbortController(); listing = controller;
    loading.value = true; error.value = '';
    const selected = tab.value;
    try {
        if (selected === 'overview') { await refreshOverview(); return; }
        const key = selected === 'conversations' || selected === 'activity' ? 'exchanges' : selected;
        const url = new URL(props.endpoints[key], window.location.origin);
        url.searchParams.set('page', String(number));
        if (key === 'exchanges') {
            url.searchParams.set('view', selected);
            for (const [key, value] of Object.entries({ q: q.value, guild_id: guild.value, channel_id: channel.value, from: from.value, to: to.value, conversation_key: conversation.value })) {
                if (value) url.searchParams.set(key, value);
            }
        }
        const data = await request(url.pathname + url.search, { controller });
        if (disposed || controller.signal.aborted || selected !== tab.value) return;
        if (selected === 'commands') commands.value = data;
        else { rows.value = data.data || []; currentPage.value = data.current_page || 1; lastPage.value = data.last_page || 1; total.value = data.total || 0; }
    } catch (failure) { if (!disposed && !controller.signal.aborted) error.value = failure.message; }
    finally { if (!disposed && !controller.signal.aborted) loading.value = false; }
}
function select(value) {
    if (saving.value) return;
    dialog.value = null; tab.value = value; rows.value = []; conversation.value = ''; currentPage.value = 1; lastPage.value = 1;
    void load();
}
function open(action, server = null) {
    dialogError.value = '';
    dialog.value = { action, server, request_id: crypto.randomUUID(), confirmation: '',
        features: Object.fromEntries(features.map(key => [key, server?.features?.[key] ?? true])) };
}
async function submit() {
    if (saving.value || !dialog.value) return;
    saving.value = true; dialogError.value = '';
    const edit = dialog.value;
    try {
        const result = await request(edit.server?.action_url || props.endpoints.process, { method: 'POST', body: JSON.stringify({
            action: edit.action, request_id: edit.request_id, ...(edit.confirmation ? { confirmation: edit.confirmation } : {}),
            ...(edit.action === 'features' ? { features: edit.features } : {}),
        }) });
        if (disposed) return;
        if (result.status !== 'succeeded') throw new Error(result.error || 'Operation is unconfirmed. Refresh observed status before retrying.');
        dialog.value = null; notify({ type: 'success', message: 'DIQ control confirmed.' });
        await refreshOverview(true); if (tab.value !== 'overview') await load(currentPage.value);
    } catch (failure) { if (!disposed) dialogError.value = failure.message; }
    finally { if (!disposed) saving.value = false; }
}
async function checkProcess() {
    if (saving.value) return;
    open('status'); await submit();
}
async function probe() {
    try { await request(props.endpoints.probe, { method: 'POST', body: '{}' }); if (!disposed) notify({ type: 'info', message: 'Worker health check queued. The last observed result stays visible until it reports.' }); }
    catch (failure) { if (!disposed) error.value = failure.message; }
}
function openConversation(row) { conversation.value = row.conversation_key; void load(); }
function closeConversation() { conversation.value = ''; void load(); }
onMounted(() => {
    if (!overview.value) void refreshOverview();
    timer = setInterval(() => { if (overview.value && !document.hidden) void refreshOverview(true); }, 10000);
});
onBeforeUnmount(() => { disposed = true; clearInterval(timer); requests.forEach(controller => controller.abort()); requests.clear(); });
</script>

<template>
    <Head v-if="!embedded" title="Automations · DIQ" />
    <component :is="embedded ? 'section' : 'main'" class="mx-auto w-full max-w-[1500px] space-y-4 px-3 py-5 text-slate-100 sm:px-6 sm:py-7" :class="embedded ? 'rounded-xl bg-[#101820]' : ''" :aria-busy="!overview && !error" data-diq-panel>
        <p v-if="!overview && !error" role="status" class="text-sm text-slate-400">Loading DIQ…</p>
        <div v-if="!overview && error" class="space-y-2"><p role="alert" class="text-sm text-rose-300">{{ error }}</p><button type="button" class="min-h-11 rounded-lg border border-slate-600 px-3 text-xs" @click="error = ''; refreshOverview()">Retry</button></div>
        <template v-if="overview">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div><p class="text-[10px] font-semibold uppercase tracking-[.2em] text-cyan-400">Automations</p><div class="mt-1 flex items-center gap-3"><h1 class="text-2xl font-semibold">DIQ</h1><span class="rounded-full border border-slate-600 px-2 py-0.5 text-[11px]">Discord bot</span></div></div>
            <div class="flex items-center gap-2"><span class="rounded-full border px-3 py-1 text-xs capitalize" :class="status === 'online' ? 'border-emerald-500/40 text-emerald-300' : 'border-slate-600 text-slate-300'" data-bot-status>{{ status }}</span><button type="button" class="min-h-11 rounded-lg border border-slate-600 px-3 text-xs hover:bg-slate-800" @click="load(currentPage)">Refresh</button></div>
        </header>
        <nav aria-label="DIQ sections" class="flex gap-1 overflow-x-auto border-b border-slate-700"><button v-for="value in tabs" :key="value" type="button" :aria-current="tab === value ? 'page' : undefined" class="min-h-11 shrink-0 border-b-2 border-transparent px-3 text-xs capitalize transition-colors duration-150 hover:text-cyan-200 focus-visible:ring-2 focus-visible:ring-cyan-300 motion-reduce:transition-none aria-[current=page]:border-cyan-400 aria-[current=page]:text-cyan-300" @click="select(value)">{{ value }}</button></nav>
        <p v-if="error" role="alert" class="rounded-lg border border-rose-500/30 bg-rose-950/30 px-3 py-2 text-sm text-rose-200">{{ error }}</p>
        <p v-if="loading" role="status" class="text-xs text-slate-400">Loading {{ tab }}…</p>

        <section v-if="tab === 'overview'" aria-label="DIQ overview" class="space-y-4">
            <div class="grid grid-cols-2 gap-2 lg:grid-cols-4"><article v-for="item in [{ label: 'Servers', value: overview.connections }, { label: 'Interactions today', value: overview.interactions_today }, { label: 'Messages today', value: overview.messages_today }, { label: 'Failures today', value: overview.failures_today }]" :key="item.label" class="rounded-xl border border-slate-700 bg-[#151f28] px-4 py-3"><p class="text-[11px] text-slate-400">{{ item.label }}</p><p class="mt-1 text-2xl font-semibold tabular-nums">{{ item.value }}</p></article></div>
            <div class="grid gap-4 lg:grid-cols-2">
                <article class="rounded-xl border border-slate-700 bg-[#151f28] p-4"><h2 class="text-sm font-semibold">Runtime</h2><dl class="mt-3 grid grid-cols-2 gap-3 text-xs"><div><dt class="text-slate-400">Last heartbeat</dt><dd class="mt-1">{{ when(overview.heartbeat_at) }}</dd></div><div><dt class="text-slate-400">Observed uptime</dt><dd class="mt-1">{{ seconds(overview.runtime?.uptime_seconds) }}</dd></div><div><dt class="text-slate-400">Discord latency</dt><dd class="mt-1">{{ overview.runtime?.latency_ms == null ? 'Unknown' : overview.runtime.latency_ms + 'ms' }}</dd></div><div><dt class="text-slate-400">Transcript backlog / dropped</dt><dd class="mt-1">{{ overview.runtime?.pending_exchanges ?? '—' }} / {{ overview.runtime?.dropped_exchanges ?? '—' }}</dd></div></dl><p class="mt-3 text-[11px] text-slate-400">Missing or old heartbeat means Unknown. It does not prove the process is stopped.</p></article>
                <article class="rounded-xl border border-slate-700 bg-[#151f28] p-4"><h2 class="text-sm font-semibold">Process controls</h2><p class="mt-2 text-xs text-slate-400">Start, stop and restart affect every server using DIQ.</p><p v-if="!overview.control_available" class="mt-2 text-xs text-amber-200">Process controls need configuration on the bot's app host.</p><div class="mt-3 flex flex-wrap gap-2"><button v-for="action in ['start', 'stop', 'restart']" :key="action" type="button" :disabled="!overview.control_available || saving" class="min-h-11 rounded-lg border border-slate-600 px-4 text-xs capitalize hover:bg-slate-800 disabled:opacity-40" @click="open(action)">{{ action }}</button><button type="button" :disabled="!overview.control_available || saving" class="min-h-11 rounded-lg px-3 text-xs text-cyan-300 disabled:opacity-40" @click="checkProcess">Check process</button></div><p v-if="overview.latest_process_control" class="mt-3 text-xs">{{ overview.latest_process_control.action }} · {{ overview.latest_process_control.status }} · {{ overview.latest_process_control.result?.status || overview.latest_process_control.error || 'No observed result' }}<span class="mt-1 block text-[10px] text-slate-400">{{ when(overview.latest_process_control.updated_at) }}</span></p></article>
            </div>
            <article class="rounded-xl border border-slate-700 bg-[#151f28] p-4"><div class="flex items-center justify-between gap-2"><h2 class="text-sm font-semibold">Configuration health</h2><button type="button" class="min-h-11 px-3 text-xs text-cyan-300" @click="probe">Check worker</button></div><div class="grid gap-2 sm:grid-cols-3"><div v-for="check in tokenChecks" :key="check.name" class="border-t border-slate-700 py-3 text-xs"><h3 class="font-semibold">{{ check.name }}</h3><p class="mt-2">Bot token · <span :class="check.health?.bot_token_present === false ? 'text-rose-300' : 'text-slate-300'">{{ healthy(check.health?.bot_token_present) }}</span></p><p v-if="check.name !== 'Bot'" class="mt-1">Bridge secret · {{ healthy(check.health?.bot_api_secret_present) }}</p><p v-if="check.at || check.name !== 'App'" class="mt-2 text-[10px] text-slate-400">{{ when(check.at) }}</p></div></div></article>
            <article class="rounded-xl border border-slate-700 bg-[#151f28] p-4"><div class="flex items-center justify-between"><h2 class="text-sm font-semibold">Recent activity</h2><button type="button" class="min-h-11 text-xs text-cyan-300" @click="select('activity')">View activity →</button></div><p v-if="!overview.activity?.length" class="py-3 text-xs text-slate-400">No activity recorded yet.</p><button v-for="event in overview.activity" :key="event.id" type="button" class="flex min-h-11 w-full items-center justify-between gap-3 border-t border-slate-700 text-left text-xs" @click="select('activity')"><span>{{ event.actor_name || event.kind }} · {{ event.command || event.kind }}</span><span class="text-slate-400">{{ event.status }} · {{ when(event.created_at) }}</span></button></article>
        </section>

        <section v-else-if="tab === 'servers'" aria-label="DIQ servers" class="space-y-3">
            <p class="text-xs text-slate-400">Pause retains installation and permissions. Remove makes DIQ leave Discord; reinstalling needs Discord authorization.</p>
            <article v-for="server in rows" :key="server.id" class="rounded-xl border border-slate-700 bg-[#151f28] p-3 sm:p-4"><div class="flex flex-wrap items-start justify-between gap-3"><div><h2 class="text-sm font-semibold">{{ server.name }}</h2><p class="mt-1 text-[11px] text-slate-400">{{ server.communities?.join(', ') || 'No linked community' }} · {{ server.guild_id }}</p></div><span class="rounded-full border border-slate-600 px-2 py-1 text-[10px] capitalize">{{ server.state }}</span></div><div class="mt-3 flex flex-wrap gap-x-4 gap-y-2 text-[11px] text-slate-300"><span>Installation · {{ server.installed === null ? 'Unknown' : server.installed ? 'Observed installed' : 'Not installed' }}</span><span>Waitlist role · {{ server.role_configured ? 'Configured' : 'Not configured' }}</span><span>Checked · {{ when(server.checked_at) }}</span></div><div class="mt-2 flex flex-wrap gap-2 text-[10px]"><span v-for="(allowed, name) in server.permissions" :key="name" :class="allowed ? 'text-emerald-300' : 'text-amber-200'">{{ name.replaceAll('_', ' ') }} · {{ allowed ? 'Granted' : 'Missing' }}</span></div><div class="mt-3 flex flex-wrap gap-2"><button type="button" class="min-h-11 rounded-lg border border-slate-600 px-3 text-xs" @click="open(server.state === 'active' ? 'pause' : 'resume', server)">{{ server.state === 'active' ? 'Pause' : 'Resume' }}</button><button type="button" class="min-h-11 px-3 text-xs" @click="open('refresh', server)">Check installation</button><button type="button" class="min-h-11 px-3 text-xs" @click="open('features', server)">Settings</button><a v-if="server.install_url" :href="server.install_url" class="inline-flex min-h-11 items-center px-3 text-xs text-cyan-300">Install / reconnect</a><button type="button" class="min-h-11 px-3 text-xs text-rose-300" @click="open('remove', server)">Remove bot</button></div></article>
            <p v-if="!loading && !rows.length" class="py-6 text-center text-sm text-slate-400">No bot connections recorded yet.</p>
        </section>

        <section v-else-if="tab === 'conversations' || tab === 'activity'" :aria-label="`DIQ ${tab}`" class="space-y-3">
            <form class="grid grid-cols-2 gap-2 lg:grid-cols-6" @submit.prevent="load()"><input v-model="q" aria-label="Search person or command" placeholder="Person or command" class="min-h-11 rounded-lg border border-slate-600 bg-slate-900 px-3 text-xs"><input v-model="guild" aria-label="Filter Discord server ID" placeholder="Server ID" class="min-h-11 rounded-lg border border-slate-600 bg-slate-900 px-3 text-xs"><input v-model="channel" aria-label="Filter channel ID" placeholder="Channel / DM ID" class="min-h-11 rounded-lg border border-slate-600 bg-slate-900 px-3 text-xs"><input v-model="from" type="date" aria-label="From date" class="min-h-11 rounded-lg border border-slate-600 bg-slate-900 px-2 text-xs"><input v-model="to" type="date" aria-label="To date" class="min-h-11 rounded-lg border border-slate-600 bg-slate-900 px-2 text-xs"><button type="submit" class="min-h-11 rounded-lg bg-cyan-500/20 px-3 text-xs text-cyan-200">Apply filters</button></form>
            <button v-if="conversation" type="button" class="min-h-11 text-xs text-cyan-300" @click="closeConversation">← All conversations</button>
            <p class="text-[11px] text-slate-400">{{ conversation ? 'Conversation · oldest first' : tab === 'conversations' ? 'Latest exchange per conversation · open to read the thread' : 'Latest recorded actions and exchanges' }} · {{ total }} {{ conversation || tab === 'activity' ? 'entries' : 'conversations' }}</p>
            <article v-for="row in rows" :key="row.id" class="rounded-xl border border-slate-700 bg-[#151f28] p-3"><header class="flex flex-wrap justify-between gap-2 text-xs"><span class="font-semibold">{{ row.actor_name || row.actor_id || 'DIQ' }} <span class="font-normal text-slate-400">· {{ row.direction }} · {{ row.kind }}</span></span><span :class="row.status === 'failed' ? 'text-rose-300' : 'text-slate-400'">{{ row.status }} · {{ when(row.created_at) }}</span></header><p class="mt-1 text-[10px] text-slate-400">{{ row.guild_id ? 'Server ' + row.guild_id : 'DM / system' }} · {{ row.channel_id || 'No channel' }}<span v-if="row.duration_ms != null"> · {{ seconds(row.duration_ms / 1000) }}</span></p><p class="mt-3 whitespace-pre-wrap break-words text-sm text-slate-200">{{ row.content }}</p><button v-if="!conversation" type="button" class="mt-2 min-h-11 text-xs text-cyan-300" @click="openConversation(row)">Open conversation →</button></article>
            <p v-if="!loading && !rows.length" class="py-6 text-center text-sm text-slate-400">No matching exchanges recorded.</p>
        </section>

        <section v-else-if="tab === 'commands'" aria-label="DIQ commands" class="space-y-3"><AutomationCommands v-if="endpoints.workspace" :endpoint="endpoints.workspace"/><p v-else class="text-xs text-slate-400">Registered and observed commands. The configurable task editor is planned separately.</p><article class="rounded-xl border border-slate-700 bg-[#151f28] p-4"><h2 class="text-sm font-semibold">Registered with Discord · last bot report</h2><div class="mt-3 flex flex-wrap gap-2"><span v-for="name in commands.registered" :key="name" class="rounded-lg border border-slate-600 px-3 py-2 text-xs">{{ name }}</span><p v-if="!commands.registered?.length" class="text-xs text-slate-400">Registration not observed yet.</p></div></article><article v-for="item in commands.usage" :key="item.command" class="flex items-center justify-between rounded-xl border border-slate-700 p-3 text-xs"><span>{{ item.command }}</span><span>{{ item.uses }} uses · {{ when(item.last_used) }}</span></article><details v-if="commands.definitions?.length" class="rounded-xl border border-slate-700 p-4"><summary class="cursor-pointer text-xs">Saved command definitions</summary><p v-for="item in commands.definitions" :key="item.command_slug" class="mt-3 text-xs">{{ item.name }} · {{ item.enabled ? 'Enabled' : 'Disabled' }}<span class="mt-1 block text-slate-400">{{ item.description }}</span></p></details></section>

        <nav v-if="tab !== 'overview' && tab !== 'commands' && lastPage > 1" aria-label="DIQ pages" class="flex items-center justify-between text-xs"><button type="button" :disabled="currentPage <= 1 || loading" class="min-h-11 px-3 disabled:opacity-40" @click="load(currentPage - 1)">Previous</button><span>{{ currentPage }} / {{ lastPage }}</span><button type="button" :disabled="currentPage >= lastPage || loading" class="min-h-11 px-3 disabled:opacity-40" @click="load(currentPage + 1)">Next</button></nav>
        <WorkspaceDialog :model-value="!!dialog" :title="dialog?.action === 'features' ? 'Server settings' : `DIQ · ${dialog?.action || 'Control'}`" theme="dark" @update:model-value="value => { if (!value && !saving) dialog = null; }"><form v-if="dialog" class="space-y-4" @submit.prevent="submit"><p class="text-sm">{{ dialog.server?.name || 'DIQ process · all connected servers' }}</p><p v-if="dialog.action === 'pause'" class="text-sm text-slate-400">Pause DIQ actions here while preserving installation, permissions and settings. Requests already sending may finish. Skipped work will not replay on resume.</p><p v-if="dialog.action === 'resume'" class="text-sm text-slate-400">Resume new activity. DIQ must still be installed in this server.</p><p v-if="dialog.action === 'remove'" class="text-sm text-rose-300">DIQ will leave this server. Its saved configuration and history remain. Reinstallation requires Discord authorization.</p><div v-if="dialog.action === 'features'" class="space-y-1"><label v-for="feature in features" :key="feature" class="flex min-h-11 items-center justify-between gap-3 text-sm capitalize">{{ feature }}<input v-model="dialog.features[feature]" type="checkbox" class="rounded border-slate-600 text-cyan-500"></label></div><label v-if="['start', 'stop', 'restart', 'remove'].includes(dialog.action)" class="block text-sm">Type {{ dialog.action === 'remove' ? 'REMOVE' : 'CONFIRM' }}<input v-model="dialog.confirmation" required :pattern="dialog.action === 'remove' ? 'REMOVE' : 'CONFIRM'" aria-label="Control confirmation" class="mt-2 min-h-11 w-full rounded-lg border border-slate-600 bg-slate-800 px-3 text-sm"></label><p v-if="dialogError" role="alert" class="text-sm text-rose-300">{{ dialogError }}</p><div class="flex justify-end gap-2"><button type="button" :disabled="saving" class="min-h-11 px-4 text-sm" @click="dialog = null">Cancel</button><button type="submit" :disabled="saving" class="min-h-11 rounded-lg bg-cyan-500/20 px-4 text-sm text-cyan-200 disabled:opacity-40">{{ saving ? 'Working…' : 'Confirm' }}</button></div></form></WorkspaceDialog>
        </template>
    </component>
</template>
