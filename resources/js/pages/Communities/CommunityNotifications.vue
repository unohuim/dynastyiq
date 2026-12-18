<script setup>
import { computed, inject, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { DialogRoot, DialogPortal, DialogOverlay, DialogContent, DialogTitle, DialogDescription } from 'reka-ui';
import { emptyNotificationForm, normalizeReportFilters, notificationPayload, scheduleLabel, windowLabel } from './notification-config';
import NotificationActions from './NotificationActions.vue';

const props = defineProps({ url: { type: String, required: true }, theme: { type: String, default: 'light' } });
const notify = inject('notify', () => {});
const rows = ref([]);
const webhooks = ref([]);
const servers = ref([]);
const catalog = ref({ reports: [], windows: {}, aggregations: {}, entities: {}, positions: {}, rookies: {} });
const canManage = ref(false);
const deliveryReady = ref(false);
const sending = reactive(new Set());
const activeStatus = value => ['queued', 'building', 'sending'].includes(value);
let pollTimer;
const announced = new Set();
const loading = ref(true);
const loadError = ref('');
const failure = ref('');
const errors = ref({});
const search = ref('');
const methodFilter = ref('all');
const editor = ref(false);
const editing = ref(null);
const removing = ref(null);
const saving = ref(false);
const webhookSaving = ref(false);
const createWebhook = ref(false);
const webhookForm = reactive({ name: '', receiving_url: '' });
const form = reactive(emptyNotificationForm());
const channels = ref([]);
const channelsLoading = ref(false);
const channelsError = ref('');
let channelsVersion = 0;
let disposed = false;
let storeUrl = '';
let webhookStoreUrl = '';
const requests = new Set();
const report = computed(() => catalog.value.reports.find(row => row.key === form.report_key));
const groups = computed(() => [...new Set(catalog.value.reports.map(row => row.group))]);
const visible = computed(() => rows.value.filter(row =>
    (methodFilter.value === 'all' || row.delivery_method === methodFilter.value)
    && [row.name, reportLabel(row), row.server_name, row.channel_name].join(' ').toLowerCase().includes(search.value.toLowerCase().trim())
).sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id));
const positions = computed(() => form.entity === 'player' ? report.value?.positions || ['all'] : ['all']);
const weekdays = [{ id: 1, label: 'Mon' }, { id: 2, label: 'Tue' }, { id: 3, label: 'Wed' }, { id: 4, label: 'Thu' }, { id: 5, label: 'Fri' }, { id: 6, label: 'Sat' }, { id: 0, label: 'Sun' }];
const timezones = ['America/Toronto', 'America/New_York', 'America/Chicago', 'America/Denver', 'America/Los_Angeles', 'America/Vancouver', 'UTC'];

async function request(url, method = 'GET', body = null) {
    const controller = new AbortController(); requests.add(controller);
    try {
        const response = await fetch(url, { method, credentials: 'same-origin', signal: controller.signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            ...(body === null ? {} : { body: JSON.stringify(body) }) });
        const data = await response.json().catch(() => ({ message: 'The server could not load notification configurations. Please try again.' }));
        if (disposed) throw new DOMException('View closed', 'AbortError');
        if (!response.ok) throw Object.assign(new Error(data.message || 'The change could not be saved.'), { errors: data.errors || {} });
        return data;
    } finally { requests.delete(controller); }
}
async function load() {
    loading.value = true; loadError.value = '';
    try {
        const data = await request(props.url);
        rows.value = data.notifications; webhooks.value = data.webhooks; servers.value = data.servers;
        catalog.value = data.catalog; canManage.value = data.can_manage;
        deliveryReady.value = Boolean(data.manual_delivery_ready);
        storeUrl = data.store_url; webhookStoreUrl = data.webhook_store_url;
        scheduleDeliveryPoll();
    } catch (error) { if (!disposed) loadError.value = error.message; }
    finally { if (!disposed) loading.value = false; }
}
function reportLabel(row) { return catalog.value.reports.find(option => option.key === row.report_key)?.label || row.report_key; }
function updateDelivery(id, delivery, announce = false) {
    rows.value = rows.value.map(row => row.id === id ? { ...row, latest_delivery: delivery } : row);
    if (announce && !activeStatus(delivery.status) && !announced.has(delivery.id)) {
        announced.add(delivery.id);
        notify({ type: delivery.status === 'sent' ? 'success' : 'error', message: delivery.status === 'sent' ? 'Notification sent.' : delivery.error || 'Notification delivery failed.' });
    }
}
function scheduleDeliveryPoll() {
    clearTimeout(pollTimer);
    if (!disposed && canManage.value && rows.value.some(row => activeStatus(row.latest_delivery?.status))) pollTimer = setTimeout(pollDeliveries, 2000);
}
async function pollDeliveries() {
    const active = rows.value.filter(row => activeStatus(row.latest_delivery?.status));
    await Promise.allSettled(active.map(async row => {
        const data = await request(row.latest_delivery.status_url);
        updateDelivery(row.id, data.delivery, true);
    }));
    scheduleDeliveryPoll();
}
async function sendNow(row) {
    if (!canManage.value || !deliveryReady.value || sending.has(row.id) || activeStatus(row.latest_delivery?.status)) return;
    sending.add(row.id);
    try {
        const data = await request(row.send_url, 'POST', { request_id: crypto.randomUUID() });
        updateDelivery(row.id, data.delivery, true);
        if (activeStatus(data.delivery.status)) notify({ type: 'info', message: 'Preparing notification for delivery.' });
        scheduleDeliveryPoll();
    } catch (error) { if (!disposed) notify({ type: 'error', message: error.message }); }
    finally { if (!disposed) sending.delete(row.id); }
}
function filterLabel(row) { return [catalog.value.entities[row.entity], row.entity === 'player' ? catalog.value.positions[row.position] : '', row.rookie_status !== 'all' ? catalog.value.rookies[row.rookie_status] : ''].filter(Boolean).join(' · '); }
function changeReport() { normalizeReportFilters(form, catalog.value); }
async function open(row = null, duplicate = false) {
    editing.value = duplicate ? null : row;
    Object.assign(form, emptyNotificationForm(catalog.value.default_timezone), row ? notificationPayload(row) : {});
    if (duplicate) form.name = `${row.name} (copy)`;
    if (form.rolling_days === null) form.rolling_days = 7;
    if (!form.weekdays.length) form.weekdays = [0];
    errors.value = {}; failure.value = ''; channelsError.value = ''; channels.value = [];
    channelsVersion++; channelsLoading.value = false;
    createWebhook.value = false; webhookForm.name = ''; webhookForm.receiving_url = '';
    editor.value = true;
    if (form.delivery_method === 'bot' && form.discord_server_id) await loadChannels(false);
}
async function loadChannels(reset = true) {
    const version = ++channelsVersion;
    if (reset) form.channel_id = '';
    channels.value = []; channelsError.value = '';
    const server = servers.value.find(row => String(row.id) === String(form.discord_server_id));
    if (!server) { channelsLoading.value = false; return; }
    channelsLoading.value = true;
    try {
        const data = await request(server.channels_url);
        if (version === channelsVersion) channels.value = data.channels;
    } catch (error) { if (!disposed && version === channelsVersion) channelsError.value = error.message; }
    finally { if (!disposed && version === channelsVersion) channelsLoading.value = false; }
}
function changeDeliveryMethod() {
    channelsVersion++;
    channelsLoading.value = false;
    channelsError.value = '';
    channels.value = [];
    if (form.delivery_method === 'bot' && form.discord_server_id) loadChannels(false);
}
function chooseWebhook() {
    createWebhook.value = form.webhook_destination_id === 'new';
    if (createWebhook.value) form.webhook_destination_id = '';
}

async function saveWebhook() {
    if (webhookSaving.value || saving.value || !canManage.value) return;
    webhookSaving.value = true; errors.value = {}; failure.value = '';
    try {
        const data = await request(webhookStoreUrl, 'POST', { ...webhookForm });
        webhooks.value.push(data.webhook); form.webhook_destination_id = data.webhook.id;
        createWebhook.value = false; webhookForm.receiving_url = '';
        notify({ type: 'success', message: 'Webhook destination saved.' });
    } catch (error) { if (!disposed) { failure.value = error.message; errors.value = error.errors || {}; } }
    finally { if (!disposed) webhookSaving.value = false; }
}
async function save() {
    if (saving.value || webhookSaving.value || !canManage.value) return;
    saving.value = true; errors.value = {}; failure.value = '';
    try {
        const data = await request(editing.value?.update_url || storeUrl, editing.value ? 'PUT' : 'POST', notificationPayload(form));
        rows.value = [...rows.value.filter(row => row.id !== data.notification.id), data.notification]; editor.value = false;
        notify({ type: 'success', message: editing.value ? 'Notification configuration updated.' : 'Notification configuration created.' });
    } catch (error) { if (!disposed) { failure.value = error.message; errors.value = error.errors || {}; } }
    finally { if (!disposed) saving.value = false; }
}
async function destroy() {
    if (saving.value || !removing.value) return;
    saving.value = true; failure.value = '';
    try {
        await request(removing.value.delete_url, 'DELETE'); rows.value = rows.value.filter(row => row.id !== removing.value.id);
        removing.value = null; notify({ type: 'success', message: 'Notification configuration deleted.' });
    } catch (error) { if (!disposed) failure.value = error.message; }
    finally { if (!disposed) saving.value = false; }
}
function closeEditor(value) { if (!saving.value && !webhookSaving.value) { editor.value = value; if (!value) { channelsVersion++; webhookForm.receiving_url = ''; } } }
onMounted(load);
onBeforeUnmount(() => { disposed = true; clearTimeout(pollTimer); channelsVersion++; requests.forEach(controller => controller.abort()); requests.clear(); webhookForm.receiving_url = ''; });
</script>

<template>
    <section class="notification-scope rounded-lg border p-4 sm:p-5" :data-theme="theme" aria-label="Notifications" data-testid="notifications-panel">
        <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="text-lg font-semibold">Notifications</h2><p class="muted mt-1 text-xs">Play sends the saved report now. Scheduled delivery remains inactive.</p></div><button v-if="canManage" type="button" class="primary" @click="open()">+ Create notification</button></div>
        <p v-if="loading" role="status" class="muted py-8 text-sm">Loading notification configurations…</p>
        <div v-else-if="loadError" role="alert" class="mt-4 rounded-lg bg-red-50 p-4 text-sm text-red-700">{{ loadError }} <button type="button" @click="load">Retry</button></div>
        <template v-else>
            <div class="mt-4 flex flex-wrap gap-2"><input v-model="search" type="search" aria-label="Search notifications" placeholder="Search notifications…" class="min-w-0 flex-1"><select v-model="methodFilter" aria-label="Filter delivery method" class="!w-auto"><option value="all">All delivery methods</option><option value="bot">DIQ Bot</option><option value="webhook">Webhook</option></select></div>
            <p v-if="!visible.length" class="muted py-8 text-center text-sm">{{ rows.length ? 'No matching notifications.' : 'No notifications configured yet.' }}</p>
            <div v-else>
                <div class="mt-4 hidden overflow-x-auto md:block"><table class="w-full text-left text-xs"><thead class="muted"><tr><th>Name / Report</th><th>Window / Filters</th><th>Schedule</th><th>Destination</th><th v-if="canManage"><span class="sr-only">Actions</span></th></tr></thead><tbody><tr v-for="row in visible" :key="row.id" :data-notification-id="row.id"><td><strong>{{ row.name }}</strong><p class="muted mt-1">{{ reportLabel(row) }}</p></td><td>{{ windowLabel(row, catalog) }} · {{ catalog.aggregations[row.aggregation] }}<p class="muted mt-1">{{ filterLabel(row) }}</p></td><td>{{ scheduleLabel(row) }}</td><td>{{ row.delivery_method === 'bot' ? 'DIQ Bot' : row.webhook_name || 'Webhook' }}<p v-if="row.delivery_method === 'bot'" class="muted mt-1">{{ row.server_name || 'Server unavailable' }} · #{{ row.channel_name }}</p></td><td v-if="canManage"><NotificationActions :row="row" prefix="desktop" :pending="sending.has(row.id)" :ready="deliveryReady" @edit="open(row)" @duplicate="open(row, true)" @delete="failure = ''; removing = row" @send="sendNow(row)" /></td></tr></tbody></table></div>
                <div class="mt-4 divide-y md:hidden"><article v-for="row in visible" :key="row.id" class="py-3 text-xs"><div class="flex items-center justify-between gap-2"><h3 class="font-semibold">{{ row.name }}</h3><span class="muted">{{ row.delivery_method === 'bot' ? 'DIQ Bot' : 'Webhook' }}</span></div><p class="mt-1">{{ reportLabel(row) }} · {{ windowLabel(row, catalog) }}</p><p class="muted mt-1">{{ catalog.aggregations[row.aggregation] }} · {{ filterLabel(row) }}</p><p class="muted mt-1">{{ scheduleLabel(row) }}</p><p v-if="row.delivery_method === 'bot'" class="mt-1">{{ row.server_name || 'Server unavailable' }} · #{{ row.channel_name }}</p><p v-else class="muted mt-1">{{ row.webhook_name || 'Webhook' }}</p><NotificationActions v-if="canManage" class="mt-2" :row="row" prefix="mobile" :pending="sending.has(row.id)" :ready="deliveryReady" @edit="open(row)" @duplicate="open(row, true)" @delete="failure = ''; removing = row" @send="sendNow(row)" /></article></div>
            </div>
        </template>
        <DialogRoot :open="editor" @update:open="closeEditor"><DialogPortal force-mount>
            <Transition enter-active-class="transition-opacity duration-200 motion-reduce:transition-none" leave-active-class="transition-opacity duration-150 motion-reduce:transition-none" enter-from-class="opacity-0" leave-to-class="opacity-0"><DialogOverlay v-if="editor" force-mount class="fixed inset-0 z-[70] bg-black/50" /></Transition>
            <Transition enter-active-class="transition-transform duration-500 ease-out motion-reduce:transition-none" leave-active-class="transition-transform duration-300 ease-in motion-reduce:transition-none" enter-from-class="translate-x-full" leave-to-class="translate-x-full">
                <DialogContent v-if="editor" force-mount :data-theme="theme" class="notification-scope fixed inset-y-0 right-0 z-[71] flex w-full flex-col border-l shadow-2xl focus:outline-none sm:max-w-xl" @interact-outside="event => { if (saving || webhookSaving) event.preventDefault(); }" @escape-key-down="event => { if (saving || webhookSaving) event.preventDefault(); }">
                    <header class="flex items-start justify-between gap-3 border-b px-4 py-4 sm:px-6"><div><DialogTitle class="text-lg font-semibold">{{ editing ? 'Edit notification' : 'Create notification' }}</DialogTitle><DialogDescription class="muted mt-1 text-xs">Choose a report, filters, delivery schedule and destination.</DialogDescription></div><button type="button" aria-label="Close notification drawer" :disabled="saving || webhookSaving" @click="closeEditor(false)">✕</button></header>
                    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="save">
                        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-4 py-5 sm:px-6">
                            <div v-if="failure" role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ failure }}<ul v-if="Object.keys(errors).length" class="mt-2 list-inside list-disc"><li v-for="(messages, key) in errors" :key="key">{{ messages.join(' ') }}</li></ul></div>
                            <label>Notification name<input v-model.trim="form.name" aria-label="Notification name" maxlength="120" required></label>
                            <label>Report<select v-model="form.report_key" aria-label="Report type" @change="changeReport"><optgroup v-for="group in groups" :key="group" :label="group"><option v-for="option in catalog.reports.filter(row => row.group === group)" :key="option.key" :value="option.key">{{ option.label }}</option></optgroup></select></label>
                            <p v-if="form.report_key === 'top_performers'" class="muted !mt-2 text-xs">The report type used by the homepage’s Last Night’s Top Performers section.</p>
                            <div class="grid gap-3 sm:grid-cols-2"><label>Time window<select v-model="form.time_window" aria-label="Time window"><option v-for="(label, value) in catalog.windows" :key="value" :value="value">{{ label }}</option></select></label><label>Display values<select v-model="form.aggregation" aria-label="Aggregation"><option v-for="key in report?.aggregations || []" :key="key" :value="key">{{ catalog.aggregations[key] }}</option></select></label></div>
                            <label v-if="form.time_window === 'rolling_days'">Number of past days<input v-model.number="form.rolling_days" aria-label="Rolling days" type="number" min="1" max="365" required></label>
                            <div class="grid gap-3 sm:grid-cols-2"><label>Entities<select v-model="form.entity" aria-label="Entities" @change="changeReport"><option v-for="key in report?.entities || []" :key="key" :value="key">{{ catalog.entities[key] }}</option></select></label><label v-if="form.entity === 'player'">Positions<select v-model="form.position" aria-label="Positions"><option v-for="key in positions" :key="key" :value="key">{{ catalog.positions[key] }}</option></select></label></div>
                            <label v-if="form.entity === 'player'">Player status<select v-model="form.rookie_status" aria-label="Player status" :disabled="report?.rookies"><option v-for="(label, value) in catalog.rookies" :key="value" :value="value">{{ label }}</option></select></label>
                            <fieldset class="space-y-3 border-t pt-4"><legend class="pr-2 text-sm font-semibold">Schedule</legend><div class="grid grid-cols-2 gap-3"><label>Frequency<select v-model="form.frequency" aria-label="Frequency"><option value="daily">Every day</option><option value="weekly">Weekly · selected days</option></select></label><label>Time of day<input v-model="form.delivery_time" aria-label="Delivery time" type="time" required></label></div><fieldset v-if="form.frequency === 'weekly'"><legend class="muted mb-2 text-xs">Days of the week</legend><div class="flex flex-wrap gap-2"><label v-for="day in weekdays" :key="day.id" class="!flex items-center gap-1 rounded border px-2 py-1 text-xs"><input v-model="form.weekdays" type="checkbox" :value="day.id" :aria-label="day.label">{{ day.label }}</label></div></fieldset><label>Timezone<input v-model="form.timezone" aria-label="Timezone" list="notification-timezones" required><datalist id="notification-timezones"><option v-for="zone in timezones" :key="zone" :value="zone" /></datalist></label><p class="muted text-xs">{{ scheduleLabel(form) }}</p></fieldset>
                            <fieldset class="space-y-3 border-t pt-4"><legend class="pr-2 text-sm font-semibold">Delivery destination</legend><label>Delivery method<select v-model="form.delivery_method" aria-label="Delivery method" @change="changeDeliveryMethod"><option value="bot">DIQ Bot</option><option value="webhook">Webhook</option></select></label>
                                <label v-if="form.delivery_method === 'webhook'">Webhook<select v-model="form.webhook_destination_id" aria-label="Webhook destination" @change="chooseWebhook"><option value="">Choose a saved webhook</option><option v-for="destination in webhooks" :key="destination.id" :value="destination.id">{{ destination.name }}</option><option value="new">+ Create new webhook</option></select></label>
                                <template v-if="form.delivery_method === 'bot'">
                                <label>Discord server<select v-model="form.discord_server_id" aria-label="Discord server" required @change="loadChannels()"><option value="">Choose a server</option><option v-for="server in servers" :key="server.id" :value="server.id">{{ server.name }}</option></select></label>
                                <p v-if="!servers.length" class="muted text-xs">Connect a Discord server in Connections first.</p>
                                <label>Discord channel<select v-model="form.channel_id" aria-label="Discord channel" required :disabled="channelsLoading"><option value="">{{ channelsLoading ? 'Loading channels…' : 'Choose a channel' }}</option><option v-for="channel in channels" :key="channel.id" :value="channel.id">#{{ channel.name }}</option></select></label>
                                <p v-if="channelsError" role="alert" class="text-xs text-red-600">{{ channelsError }} <button type="button" @click="loadChannels(false)">Retry channels</button></p>
                                <p v-else-if="form.discord_server_id && !channelsLoading && !channels.length" class="muted text-xs">No text channels are available for this server.</p>
                                </template>
                                <div v-if="form.delivery_method === 'webhook' && createWebhook" class="subtle space-y-3 rounded-lg border p-3"><h3 class="text-sm font-semibold">New webhook destination</h3><label>Webhook name<input v-model.trim="webhookForm.name" aria-label="Webhook name" maxlength="120"></label><label>Receiving URL<input v-model.trim="webhookForm.receiving_url" aria-label="Webhook receiving URL" type="url" placeholder="https://…" autocomplete="off"></label><p class="muted text-xs">The receiving URL determines where the notification goes and is kept private.</p><button type="button" class="primary" :disabled="webhookSaving || saving || !webhookForm.name || !webhookForm.receiving_url" @click="saveWebhook">{{ webhookSaving ? 'Saving webhook…' : 'Save webhook' }}</button></div>
                            </fieldset>
                        </div>
                        <footer class="flex shrink-0 justify-end gap-2 border-t px-4 py-4 sm:px-6"><button type="button" :disabled="saving || webhookSaving" @click="closeEditor(false)">Cancel</button><button type="submit" class="primary" :disabled="saving || webhookSaving || (form.delivery_method === 'bot' && channelsLoading) || (form.delivery_method === 'webhook' && (!form.webhook_destination_id || createWebhook))">{{ saving ? 'Saving…' : 'Save notification' }}</button></footer>
                    </form>
                </DialogContent>
            </Transition>
        </DialogPortal></DialogRoot>
        <DialogRoot :open="Boolean(removing)" @update:open="value => { if (!value && !saving) removing = null; }"><DialogPortal><DialogOverlay class="fixed inset-0 z-[72] bg-black/50" /><DialogContent :data-theme="theme" class="notification-scope fixed left-1/2 top-1/2 z-[73] w-[calc(100%_-_2rem)] max-w-sm -translate-x-1/2 -translate-y-1/2 rounded-xl border p-5 shadow-xl" @interact-outside="event => { if (saving) event.preventDefault(); }" @escape-key-down="event => { if (saving) event.preventDefault(); }"><DialogTitle class="font-semibold">Delete notification?</DialogTitle><DialogDescription class="muted mt-2 text-sm">Remove {{ removing?.name }}? Its reusable webhook destination will be retained.</DialogDescription><p v-if="failure" role="alert" class="mt-3 text-sm text-red-600">{{ failure }}</p><div class="mt-4 flex justify-end gap-2"><button type="button" :disabled="saving" @click="removing = null">Cancel</button><button type="button" class="primary" :disabled="saving" @click="destroy">Delete notification</button></div></DialogContent></DialogPortal></DialogRoot>
    </section>
</template>

<style scoped>
.notification-scope { --note-bg: #fff; --note-muted: #64748b; --note-border: #e2e8f0; --note-hover: #f1f5f9; background: var(--note-bg); color: #0f172a; border-color: var(--note-border); }
.notification-scope[data-theme='dark'] { --note-bg: #0f172a; --note-muted: #94a3b8; --note-border: #334155; --note-hover: #1e293b; color: #f1f5f9; }
.muted { color: var(--note-muted); }
.notification-scope :where(.border, .border-t, .border-b, th, td) { border-color: var(--note-border); }
th, td { @apply border-b px-2 py-3 align-top; }
label { @apply block text-sm; }
input:not([type='checkbox']), select { @apply mt-1 block w-full rounded-lg border px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-1 focus:ring-indigo-500; background: var(--note-bg); color: inherit; border-color: var(--note-border); }
button { @apply rounded-lg px-3 py-2 text-xs font-medium transition-colors duration-150 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 disabled:cursor-not-allowed disabled:opacity-40 motion-reduce:transition-none; }
button:hover { background: var(--note-hover); }
button.primary { @apply bg-indigo-600 text-white hover:bg-indigo-500; }
.subtle { background: var(--note-hover); }
</style>
