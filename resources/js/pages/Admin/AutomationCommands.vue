<script setup>
import { inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import WorkspaceDialog from '../Communities/WorkspaceDialog.vue';

const props = defineProps({ endpoint: { type: String, required: true } });
const page = usePage(), notify = inject('notify', () => {});
const data = ref(null), error = ref(''), loading = ref(true), saving = ref(false), dialog = ref(null), formError = ref('');
const selected = ref(''), historyPage = ref(1), detail = ref(null), form = ref({}), runInputs = ref({});
const controllers = new Set();
let disposed = false, timer, listController, generation = 0, polling = false;
const when = value => value ? new Date(value).toLocaleString() : '—';
const elapsed = row => {
    if (!row.started_at) return '—';
    const seconds = Math.max(0, Math.round((new Date(row.finished_at || row.heartbeat_at) - new Date(row.started_at)) / 1000));
    return seconds < 60 ? `${seconds}s` : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
};
const ids = value => String(value || '').split(/[\s,]+/).filter(Boolean);
const blank = () => ({ name: '', description: '', terminal: '', runner: 'horizon', target: 'production', enabled: false,
    requires_approval: true, safe_retry: false, cancellable: false, timeout_seconds: 60, concurrency: 1,
    scope_input: '', parameters: [], binding: null, guilds: '', channels: '', roles: '' });

async function request(suffix = '', options = {}) {
    const controller = options.controller || new AbortController(); controllers.add(controller);
    try {
        const { controller: ignored, ...settings } = options;
        const response = await fetch(`${props.endpoint}${suffix}`, { credentials: 'same-origin', ...settings, signal: controller.signal,
            headers: { Accept: 'application/json', ...(settings.body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': page.props.shell?.csrf || '' } : {}) } });
        const result = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(Object.values(result.errors || {}).flat().join(' ') || result.message || 'This request could not be confirmed.');
        return result;
    } finally { controllers.delete(controller); }
}
async function load(quiet = false) {
    if (quiet && polling) return;
    listController?.abort(); const controller = new AbortController(); listController = controller; polling = true;
    if (!quiet) { loading.value = true; error.value = ''; }
    try {
        const query = new URLSearchParams({ page: String(historyPage.value), ...(selected.value ? { command_id: selected.value } : {}) });
        const result = await request(`?${query}`, { controller });
        if (disposed || controller.signal.aborted) return;
        data.value = result;
        if (detail.value && dialog.value?.kind === 'execution') {
            const current = detail.value.id;
            const refreshed = await request(`/executions/${current}`);
            if (!disposed && detail.value?.id === current && dialog.value?.kind === 'execution') detail.value = refreshed;
        }
    } catch (failure) { if (!quiet && !disposed && !controller.signal.aborted) error.value = failure.message; }
    finally { if (listController === controller) { polling = false; if (!disposed) loading.value = false; } }
}
async function edit(command = null) {
    if (saving.value) return;
    const token = ++generation; formError.value = ''; form.value = blank(); dialog.value = { kind: 'edit', command }; saving.value = Boolean(command);
    if (!command) return;
    try {
        const result = await request(`/${command.id}`);
        if (disposed || token !== generation || dialog.value?.kind !== 'edit') return;
        form.value = { ...blank(), ...result.definition, version: result.version,
            guilds: result.definition.binding?.guild_ids?.join(', ') || '', channels: result.definition.binding?.channel_ids?.join(', ') || '', roles: result.definition.binding?.role_ids?.join(', ') || '' };
    } catch (failure) { if (!disposed && token === generation) formError.value = failure.message; }
    finally { if (!disposed && token === generation) saving.value = false; }
}
function openRun(command) {
    generation++; formError.value = ''; dialog.value = { kind: 'run', command, request_id: crypto.randomUUID(), confirmation: '' };
    runInputs.value = Object.fromEntries(command.parameters.filter(p => p.default != null).map(p => [p.name, p.default]));
}
async function inspect(row) {
    const token = ++generation; detail.value = null; formError.value = ''; saving.value = true; dialog.value = { kind: 'execution', id: row.id };
    try { const result = await request(`/executions/${row.id}`); if (!disposed && token === generation) detail.value = result; }
    catch (failure) { if (!disposed && token === generation) formError.value = failure.message; }
    finally { if (!disposed && token === generation) saving.value = false; }
}
function close() { if (!saving.value) { generation++; dialog.value = null; detail.value = null; } }
async function save() {
    if (saving.value) return;
    saving.value = true; formError.value = '';
    try {
        const body = { ...form.value, scope_input: form.value.scope_input || null,
            binding: form.value.binding ? { ...form.value.binding, guild_ids: ids(form.value.guilds), channel_ids: ids(form.value.channels), role_ids: ids(form.value.roles) } : null };
        const command = dialog.value.command;
        await request(command ? `/${command.id}` : '', { method: command ? 'PUT' : 'POST', body: JSON.stringify(body) });
        if (disposed) return;
        dialog.value = null; notify({ type: 'success', message: 'Command version saved.' }); await load();
    } catch (failure) { if (!disposed) formError.value = failure.message; }
    finally { if (!disposed) saving.value = false; }
}
async function submitRun() {
    if (saving.value) return;
    saving.value = true; formError.value = '';
    try {
        const result = await request(`/${dialog.value.command.id}/run`, { method: 'POST', body: JSON.stringify({ inputs: runInputs.value,
            version: dialog.value.command.version, request_id: dialog.value.request_id, confirmation: dialog.value.confirmation }) });
        if (disposed) return;
        dialog.value = null; notify({ type: 'info', message: result.status === 'pending_approval' ? 'Execution saved; awaiting approval.' : 'Execution queued.' }); await load();
    } catch (failure) { if (!disposed) formError.value = failure.message; }
    finally { if (!disposed) saving.value = false; }
}
function openControl(action) { formError.value = ''; dialog.value = { kind: 'control', action, execution: detail.value, request_id: crypto.randomUUID(), confirmation: '', resolved_status: 'failed', inspection_note: '' }; }
async function submitControl() {
    if (saving.value) return;
    saving.value = true; formError.value = '';
    try {
        const result = await request(`/executions/${dialog.value.execution.id}/control`, { method: 'POST', body: JSON.stringify({ action: dialog.value.action,
            confirmation: dialog.value.confirmation, request_id: dialog.value.request_id, ...(dialog.value.action === 'resolve' ? { resolved_status: dialog.value.resolved_status, inspection_note: dialog.value.inspection_note } : {}) }) });
        if (disposed) return;
        dialog.value = null; detail.value = null; notify({ type: 'info', message: result.cancel_requested && result.status === 'running' ? 'Cancellation requested; outcome is not confirmed yet.' : `Execution ${result.status.replaceAll('_', ' ')}.` }); await load();
    } catch (failure) { if (!disposed) formError.value = failure.message; }
    finally { if (!disposed) saving.value = false; }
}
onMounted(() => { void load(); timer = setInterval(() => { if (data.value) void load(true); }, 5000); });
onBeforeUnmount(() => { disposed = true; generation++; clearInterval(timer); for (const controller of controllers) controller.abort(); });
</script>

<template>
    <section aria-label="Automation commands" class="space-y-3 text-xs">
        <div class="flex items-center justify-between gap-2"><h2 class="text-sm font-semibold">Command centre</h2><div class="flex gap-2"><button type="button" class="min-h-11 rounded-lg border border-slate-600 px-3" @click="load()">Refresh tasks</button><button v-if="data?.permissions.edit" type="button" class="min-h-11 rounded-lg bg-cyan-500/20 px-3 text-cyan-200" @click="edit()">New command</button></div></div>
        <p v-if="error" role="alert" class="text-rose-300">{{ error }} <button type="button" class="underline" @click="load()">Retry</button></p>
        <p v-if="loading && !data" role="status" class="text-slate-400">Loading command centre…</p>
        <template v-if="data">
            <div class="grid grid-cols-2 gap-2"><article v-for="runner in data.runners" :key="runner.key" class="rounded-lg border border-slate-700 bg-slate-900/60 p-3"><strong>{{ runner.name }}</strong><span class="ml-2" :class="runner.online ? 'text-emerald-300' : 'text-slate-400'">{{ !runner.configured ? 'Not configured' : runner.online ? 'Online' : 'No fresh heartbeat' }}</span><span class="mt-1 block text-[10px] text-slate-400">{{ when(runner.heartbeat_at) }}</span></article></div>
            <p v-if="!data.commands.length" class="py-3 text-slate-400">No configured automation commands.</p>
            <article v-for="command in data.commands" :key="command.id" class="flex items-center justify-between gap-3 border-b border-slate-700 py-2">
                <div class="min-w-0"><strong>{{ command.name }}</strong><span class="ml-2 text-slate-400">v{{ command.version }} · {{ command.enabled ? 'Enabled' : 'Disabled' }}</span><p class="text-slate-400">{{ command.runner }} · {{ command.target }}{{ command.requires_approval ? ' · Approval required' : '' }}</p><p v-if="command.description" class="mt-1 text-slate-400">{{ command.description }}</p><p v-if="command.discord" class="mt-1 text-[10px] text-slate-400">/{{ command.discord.slash_name }} · {{ command.discord.registration_error || (command.discord.registered_id ? 'Registered' : 'Awaiting bot registration') }}</p></div>
                <div class="flex shrink-0"><button v-if="data.permissions.edit" type="button" :aria-label="`Edit ${command.name}`" title="Edit command" class="flex size-11 items-center justify-center rounded-lg hover:bg-slate-800" @click="edit(command)"><svg aria-hidden="true" viewBox="0 0 24 24" class="size-5 fill-none stroke-current" stroke-width="1.5"><path d="m10 3-.7 2.5-2 .9L5 5.6 2.8 9.4l1.8 1.8v1.6l-1.8 1.8L5 18.4l2.3-.8 2 .9L10 21h4l.7-2.5 2-.9 2.3.8 2.2-3.8-1.8-1.8v-1.6l1.8-1.8L19 5.6l-2.3.8-2-.9L14 3Z"/><circle cx="12" cy="12" r="3"/></svg></button><button v-if="data.permissions.run" type="button" :disabled="!command.enabled || !data.runners.some(r => r.key === command.runner && r.configured && r.online)" :aria-label="`Run ${command.name}`" title="Preview and run" class="flex size-11 items-center justify-center rounded-lg text-cyan-200 hover:bg-slate-800 disabled:opacity-30" @click="openRun(command)"><svg aria-hidden="true" viewBox="0 0 24 24" class="size-5 fill-none stroke-current" stroke-width="1.5"><path d="m7 4 14 8-14 8Z"/></svg></button></div>
            </article>
            <div class="flex items-center justify-between gap-2"><h3 class="font-semibold">Execution history</h3><select v-model="selected" aria-label="Filter command history" class="max-w-[65%] rounded-lg border-slate-600 bg-slate-900 text-xs" @change="historyPage = 1; load()"><option value="">All commands</option><option v-for="command in data.commands" :key="command.id" :value="String(command.id)">{{ command.name }}</option></select></div>
            <p v-if="!data.executions.data.length" class="py-3 text-slate-400">No executions yet.</p>
            <button v-for="row in data.executions.data" :key="row.id" type="button" :disabled="!data.permissions.output" class="flex min-h-11 w-full items-center justify-between gap-3 border-b border-slate-700 py-2 text-left disabled:cursor-default" @click="inspect(row)"><span>#{{ row.id }} · {{ data.commands.find(c => c.id === row.command_id)?.name || 'Command' }}<span class="block text-[10px] text-slate-400">{{ row.runner }} · {{ row.target }} · {{ row.entrypoint }} · {{ when(row.created_at) }}</span></span><span class="text-right"><span :class="row.stale || row.status === 'unknown' ? 'text-amber-300' : row.status === 'failed' ? 'text-rose-300' : 'text-cyan-200'">{{ row.stale ? 'Unconfirmed · stale heartbeat' : row.status.replaceAll('_', ' ') }}</span><span class="block text-[10px] text-slate-400">{{ elapsed(row) }}</span></span></button>
            <nav v-if="data.executions.last_page > 1" aria-label="Execution pages" class="flex items-center justify-between"><button type="button" :disabled="historyPage <= 1 || loading" class="min-h-11 px-2 disabled:opacity-30" @click="historyPage--; load()">Previous executions</button><span>{{ historyPage }} / {{ data.executions.last_page }}</span><button type="button" :disabled="historyPage >= data.executions.last_page || loading" class="min-h-11 px-2 disabled:opacity-30" @click="historyPage++; load()">Next executions</button></nav>
        </template>
        <WorkspaceDialog :model-value="Boolean(dialog)" :title="dialog?.kind === 'edit' ? 'Configure command' : dialog?.kind === 'run' ? 'Preview execution' : dialog?.kind === 'control' ? 'Confirm execution control' : 'Execution details'" theme="dark" @update:model-value="value => { if (!value) close(); }">
            <p v-if="formError" role="alert" class="mb-3 text-xs text-rose-300">{{ formError }}</p>
            <form v-if="dialog?.kind === 'edit'" class="space-y-3 text-xs" @submit.prevent="save">
                <label class="block">Name<input v-model="form.name" required maxlength="100" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label>
                <label class="block">Description<input v-model="form.description" maxlength="500" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label>
                <label class="block">Terminal command<textarea v-model="form.terminal" required rows="4" maxlength="8000" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 font-mono text-xs"/></label>
                <p class="text-slate-400">Inputs arrive as DIQ_INPUT_NAME environment variables. Quote them in shell commands. Keep secrets in server configuration.</p>
                <div class="grid grid-cols-2 gap-3"><label>Server<select v-model="form.runner" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><option value="app">DynastyIQ</option><option value="horizon">Horizon</option></select></label><label>Target<select v-model="form.target" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><option v-for="target in ['local', 'testing', 'staging', 'production']" :key="target">{{ target }}</option></select></label><label>Runtime limit (seconds)<input v-model.number="form.timeout_seconds" type="number" min="1" max="1800" required class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label><label>Concurrent executions<input v-model.number="form.concurrency" type="number" min="1" max="10" required class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label></div>
                <div class="grid grid-cols-2 gap-2"><label><input v-model="form.enabled" type="checkbox"> Enabled</label><label><input :checked="form.target === 'production' || form.requires_approval" type="checkbox" :disabled="form.target === 'production'" @change="form.requires_approval = $event.target.checked"> {{ form.target === 'production' ? 'Production approval required' : 'Approval required' }}</label><label><input v-model="form.safe_retry" type="checkbox"> Safe to repeat after failure</label><label><input v-model="form.cancellable" type="checkbox"> Supports process cancellation</label></div>
                <div class="flex items-center justify-between"><strong>Inputs</strong><button type="button" :disabled="form.parameters.length >= 8" class="min-h-11 px-2 text-cyan-200" @click="form.parameters.push({ name: '', type: 'string', required: true, default: null })">Add input</button></div>
                <div v-for="(parameter, index) in form.parameters" :key="index" class="space-y-2 border-b border-slate-700 pb-2"><div class="flex gap-2"><input v-model="parameter.name" aria-label="Input name" placeholder="game_id" required pattern="[a-z][a-z0-9_]{0,31}" class="min-w-0 flex-1 rounded-lg border-slate-600 bg-slate-950 text-xs"><select v-model="parameter.type" aria-label="Input type" class="rounded-lg border-slate-600 bg-slate-950 text-xs"><option>string</option><option>integer</option><option>boolean</option></select><button type="button" aria-label="Remove input" class="size-11 text-rose-300" @click="form.parameters.splice(index, 1)">×</button></div><label><input v-model="parameter.required" type="checkbox"> Required</label><label class="ml-3">Default<input v-if="parameter.type !== 'boolean'" v-model="parameter.default" :type="parameter.type === 'integer' ? 'number' : 'text'" aria-label="Input default" class="ml-2 w-28 rounded-lg border-slate-600 bg-slate-950 text-xs"><select v-else v-model="parameter.default" aria-label="Input default" class="ml-2 rounded-lg border-slate-600 bg-slate-950 text-xs"><option :value="null">None</option><option :value="true">True</option><option :value="false">False</option></select></label></div>
                <label class="block">Isolate executions by input<select v-model="form.scope_input" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><option value="">One active execution per command</option><option v-for="parameter in form.parameters" :key="parameter.name" :value="parameter.name">{{ parameter.name }}</option></select></label>
                <label class="block"><input :checked="Boolean(form.binding)" type="checkbox" @change="form.binding = $event.target.checked ? { slash_name: '', enabled: true } : null"> Enable optional Discord command</label>
                <div v-if="form.binding" class="space-y-2"><label class="block">Slash command name<input v-model="form.binding.slash_name" required pattern="[a-z][a-z0-9-]{0,31}" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label><label v-for="[key, label] in [['guilds', 'Allowed server IDs'], ['channels', 'Allowed channel IDs (blank: any allowed-server channel)'], ['roles', 'Allowed role IDs (blank: DIQ admins only)']]" :key="key" class="block">{{ label }}<input v-model="form[key]" :required="key === 'guilds'" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label><p class="text-slate-400">Discord roles restrict access; they do not grant DIQ admin permissions.</p></div>
                <button type="submit" :disabled="saving" class="min-h-11 w-full rounded-lg bg-cyan-500/20 px-3 text-cyan-200 disabled:opacity-40">{{ saving ? 'Saving…' : 'Save command' }}</button>
            </form>
            <form v-else-if="dialog?.kind === 'run'" class="space-y-3 text-xs" @submit.prevent="submitRun"><strong>{{ dialog.command.name }} · v{{ dialog.command.version }}</strong><p>{{ dialog.command.runner }} · {{ dialog.command.target }}</p><p v-if="dialog.command.requires_approval" class="text-amber-300">This creates a pending execution. Approval of this exact version and inputs is required before it runs.</p><label v-for="parameter in dialog.command.parameters" :key="parameter.name" class="block">{{ parameter.name }}<input v-if="parameter.type !== 'boolean'" v-model="runInputs[parameter.name]" :type="parameter.type === 'integer' ? 'number' : 'text'" :required="parameter.required" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><select v-else v-model="runInputs[parameter.name]" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><option :value="true">True</option><option :value="false">False</option></select></label><label class="block">Type RUN<input v-model="dialog.confirmation" required pattern="RUN" aria-label="Run confirmation" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label><button type="submit" :disabled="saving" class="min-h-11 w-full rounded-lg bg-cyan-500/20 text-cyan-200 disabled:opacity-40">{{ saving ? 'Submitting…' : 'Submit execution' }}</button></form>
            <div v-else-if="dialog?.kind === 'execution' && detail" class="space-y-3 text-xs"><strong>Execution #{{ detail.id }} · {{ detail.status.replaceAll('_', ' ') }}</strong><p>{{ detail.runner }} · {{ detail.target }} · version #{{ detail.version_id }} · {{ elapsed(detail) }}</p><p>Last activity {{ when(detail.heartbeat_at) }}</p><pre v-if="detail.terminal_preview" class="overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3 text-[11px]">{{ detail.terminal_preview }}</pre><pre class="overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3 text-[11px]">{{ JSON.stringify(detail.inputs, null, 2) }}</pre><p v-if="detail.error" class="text-amber-300">{{ detail.error }}</p><pre class="max-h-72 overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3 text-[11px]">{{ detail.output || 'No process output captured.' }}</pre><ol v-if="detail.controls?.length" class="space-y-1 text-[10px] text-slate-400"><li v-for="(control, index) in detail.controls" :key="index">{{ control.action }} · User {{ control.actor_id }} · {{ when(control.at) }}<span v-if="control.note" class="block">{{ control.note }}</span></li></ol><div class="flex flex-wrap gap-2"><button v-if="detail.status === 'unknown' && data.permissions.approve" type="button" class="min-h-11 rounded-lg border border-amber-700 px-3" @click="openControl('resolve')">Resolve after inspection</button><button v-if="detail.status === 'pending_approval' && data.permissions.approve" type="button" class="min-h-11 rounded-lg border border-cyan-700 px-3" @click="openControl('approve')">Approve execution</button><button v-if="['pending_approval', 'queued', 'running'].includes(detail.status) && data.permissions.cancel" type="button" class="min-h-11 rounded-lg border border-slate-600 px-3" @click="openControl('cancel')">Cancel execution</button><button v-if="['failed', 'cancelled'].includes(detail.status) && detail.definition?.safe_retry && data.permissions.run" type="button" class="min-h-11 rounded-lg border border-slate-600 px-3" @click="openControl('retry')">Retry execution</button><button v-if="detail.stale && data.permissions.approve" type="button" class="min-h-11 rounded-lg border border-amber-700 px-3" @click="openControl('reconcile')">Mark unconfirmed</button></div></div>
            <form v-else-if="dialog?.kind === 'control'" class="space-y-3 text-xs" @submit.prevent="submitControl"><p>{{ dialog.action }} execution #{{ dialog.execution.id }} · {{ dialog.execution.runner }} · {{ dialog.execution.target }}</p><p v-if="dialog.action === 'approve'">Approve this execution’s saved version and inputs. Subsequent command edits do not change it.</p><p v-if="dialog.action === 'cancel'">Stopping a process does not undo external effects. Running cancellation remains unconfirmed until inspected.</p><pre v-if="dialog.execution.terminal_preview" class="overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3">{{ dialog.execution.terminal_preview }}</pre><pre class="overflow-auto whitespace-pre-wrap rounded-lg bg-slate-950 p-3">{{ JSON.stringify(dialog.execution.inputs, null, 2) }}</pre><div v-if="dialog.action === 'resolve'" class="space-y-2"><p class="text-amber-300">Inspect this host and confirm the process has stopped and its external effects are understood before releasing its resource claim.</p><label class="block">Verified outcome<select v-model="dialog.resolved_status" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"><option>failed</option><option>succeeded</option><option>cancelled</option></select></label><label class="block">Inspection note<textarea v-model="dialog.inspection_note" required minlength="10" maxlength="500" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"/></label></div><label class="block">Type CONFIRM<input v-model="dialog.confirmation" aria-label="Execution control confirmation" required pattern="CONFIRM" class="mt-1 w-full rounded-lg border-slate-600 bg-slate-950 text-xs"></label><button type="submit" :disabled="saving" class="min-h-11 w-full rounded-lg bg-cyan-500/20 text-cyan-200 disabled:opacity-40">Confirm control</button></form>
        </WorkspaceDialog>
    </section>
</template>
