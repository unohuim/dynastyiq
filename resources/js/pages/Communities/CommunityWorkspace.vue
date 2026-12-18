<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { createCommunityHub, createCommunityMembersStore } from '../../components/community-state';
import CommunityLeaguePanel from './CommunityLeaguePanel.vue';
import CommunityNotifications from './CommunityNotifications.vue';
import WorkspaceDialog from './WorkspaceDialog.vue';
import communityReference from '../../../../docs/designs/communities-notifications-reference.png';

const props = defineProps({
    activeCommunity: { type: Object, required: true }, communities: { type: Array, default: () => [] },
    initialMembers: { type: Object, required: true }, initialTiers: { type: Array, default: () => [] },
    membershipProviderCounts: { type: Object, default: () => ({}) }, communityDraftingRows: { type: Array, default: () => [] },
    leagues: { type: Array, default: () => [] }, servers: { type: Array, default: () => [] },
    patreon: { type: Object, default: null }, endpoints: { type: Object, required: true }, canEdit: Boolean,
    fantraxConnected: Boolean, fantraxOptions: { type: Array, default: () => [] },
});
const shellNotify = inject('notify', () => {});
let disposed = false;
const requests = new Set();
const pending = reactive(new Set());
const failure = ref('');
const notify = (type, message) => { if (!disposed) shellNotify({ type, message }); };

// All requests, callbacks and state belong to this mounted community only.
async function localFetch(url, options = {}) {
    if (disposed) throw new DOMException('Community closed', 'AbortError');
    const controller = new AbortController();
    requests.add(controller);
    try {
        const response = await fetch(url, { ...options, signal: controller.signal });
        const body = response.status === 204 ? null : await response.text();
        if (disposed) throw new DOMException('Community closed', 'AbortError');
        return { ok: response.ok, status: response.status, json: async () => {
            if (disposed) throw new DOMException('Community closed', 'AbortError');
            return body ? JSON.parse(body) : {};
        } };
    } finally { requests.delete(controller); }
}
function bindMethods(state) {
    Object.keys(state).forEach(key => { if (typeof state[key] === 'function') state[key] = state[key].bind(state); });
    return state;
}
const members = bindMethods(reactive(createCommunityMembersStore({ fetch: localFetch, notify })));
const hub = bindMethods(reactive(createCommunityHub({
    organizationId: props.activeCommunity.id, organizationName: props.activeCommunity.name,
    initialMembers: props.initialMembers, initialTiers: props.initialTiers,
    endpoints: props.endpoints, fetch: localFetch, notify,
})));
hub.$store = { communityMembers: members };
hub.$refs = {};
hub.$nextTick = nextTick;
hub.theme = 'dark';
const tabs = ['home', 'members', 'leagues', 'connections', 'notifications'];
const leagueTabs = ['home', 'draft', 'teams', 'transactions', 'setup'];
const connectedCount = computed(() => Number(props.servers.length > 0) + Number(Boolean(props.patreon)) + Number(props.fantraxConnected));
const totalMembers = computed(() => Object.values(props.membershipProviderCounts).reduce((sum, value) => sum + Number(value), 0));
const connectionOpen = ref(false);
const createOpen = ref(false);
const removal = ref(null);
const serverStatus = reactive({});
const newLeague = reactive({ name: '', discord_server_id: '', platform: '', platform_league_id: '', option: '', scope: '', provider_scope_mode: 'single' });
const chosenFantrax = computed(() => props.fantraxOptions.find(row => String(row.platform_league_id) === newLeague.option));
const scopes = computed(() => chosenFantrax.value?.scope_options ?? []);
function selectFantrax() {
    const option = chosenFantrax.value;
    newLeague.name = option?.name ?? '';
    newLeague.platform = option ? 'fantrax' : '';
    newLeague.platform_league_id = option?.platform_league_id ?? '';
    newLeague.provider_scope_mode = 'single';
    newLeague.scope = scopes.value.length === 1 ? '0' : '';
}
async function action(key, url, method = 'POST', payload = {}, reload = false) {
    if (!props.canEdit || pending.has(key)) return false;
    pending.add(key); failure.value = '';
    try {
        const response = await localFetch(url, { method, credentials: 'same-origin', headers: {
            Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
        }, body: JSON.stringify(payload) });
        const data = await response.json();
        if (!response.ok || data.ok === false) throw new Error(data.message || 'This action could not be saved.');
        notify('success', data.message || 'Changes saved.');
        if (reload) router.reload();
        return true;
    } catch (error) {
        if (!disposed && error.name !== 'AbortError') { failure.value = error.message; notify('error', error.message); }
        return false;
    } finally { pending.delete(key); }
}
async function createLeague() {
    const scope = scopes.value[Number(newLeague.scope)];
    if (!newLeague.name.trim() || (newLeague.platform && !String(newLeague.platform_league_id).trim())) {
        failure.value = 'Enter a league name and the linked platform league ID.'; return;
    }
    if (scopes.value.length > 1 && newLeague.provider_scope_mode === 'single' && newLeague.scope === '') {
        failure.value = 'Choose a Fantrax scope.'; return;
    }
    const payload = { name: newLeague.name.trim(), provider_scope_mode: newLeague.provider_scope_mode,
        ...(newLeague.discord_server_id ? { discord_server_id: newLeague.discord_server_id } : {}),
        ...(newLeague.platform ? { platform: newLeague.platform, platform_league_id: newLeague.platform_league_id } : {}),
        ...(scope && newLeague.provider_scope_mode === 'single' ? { provider_scope_type: scope.type, provider_scope_key: scope.key, provider_scope_label: scope.label } : {}) };
    if (await action('create', props.endpoints.createLeague, 'POST', payload, true)) createOpen.value = false;
}
async function remove(includeMembers = false) {
    const row = removal.value;
    if (await action('remove', row.removeUrl, 'DELETE', row.kind === 'server' ? { remove_members: includeMembers } : {}, true)) removal.value = null;
}
async function checkBot(server) {
    if (pending.has(`bot-${server.id}`)) return;
    pending.add(`bot-${server.id}`);
    try {
        const response = await localFetch(server.statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
        const data = await response.json();
        if (!response.ok || data.ok === false) throw new Error(data.message || 'Could not check the DIQ bot.');
        serverStatus[server.id] = data.installed ? 'Installed' : 'Not installed';
    } catch (error) { if (!disposed) serverStatus[server.id] = 'Check failed'; }
    finally { pending.delete(`bot-${server.id}`); }
}
function botMessage(event) {
    if (event.origin !== location.origin || event.data?.type !== 'diq:discord-bot-installed') return;
    const server = props.servers.find(row => String(row.id) === String(event.data.discordServerId));
    if (server) checkBot(server);
}
function showTab(tab) {
    hub.selectCommunityTab(tab);
    if (tab === 'connections' && props.canEdit) props.servers.forEach(checkBot);
}
function installBot(server) { window.open(server.installUrl, `diq-discord-bot-install-${server.id}`, 'popup,width=620,height=760'); }
function fieldErrors(errors) { return Object.values(errors).flat().filter(Boolean).join(' '); }
onMounted(() => {
    hub.init();
    window.addEventListener('message', botMessage);
    window.addEventListener('resize', hub.updateRoundScrollAffordance);
    if (hub.activeTab === 'connections' && props.canEdit) props.servers.forEach(checkBot);
});
onBeforeUnmount(() => {
    disposed = true; requests.forEach(controller => controller.abort()); requests.clear();
    members.destroy(); hub.destroy();
    window.removeEventListener('message', botMessage); window.removeEventListener('resize', hub.updateRoundScrollAffordance);
});
</script>

<template>
    <div class="community-workspace min-h-[calc(100dvh-8rem)] bg-[var(--community-bg)] text-[var(--community-text)] [--community-bg:#f8fafc] [--community-surface:#ffffff] [--community-border:#cbd5e1] [--community-muted:#526477] [--community-hover:#e2e8f0] [--community-text:#0f172a] data-[theme=dark]:[--community-bg:#071218] data-[theme=dark]:[--community-surface:#0d1b24] data-[theme=dark]:[--community-border:#344651] data-[theme=dark]:[--community-muted:#b6c4d0] data-[theme=dark]:[--community-hover:#152833] data-[theme=dark]:[--community-text:#f1f5f9] [&_.surface]:rounded-lg [&_.surface]:border [&_.surface]:border-[var(--community-border)] [&_.surface]:bg-[var(--community-surface)] [&_.surface]:p-5 [&_.muted]:text-[var(--community-muted)] [&_.divider]:border-[var(--community-border)] [&_.border]:border-[var(--community-border)] [&_.subtle]:border-[var(--community-border)] [&_.subtle]:bg-[var(--community-bg)] [&_button]:rounded-md [&_button]:px-3 [&_button]:py-2 [&_button]:text-sm [&_button]:transition-colors [&_button]:duration-150 [&_button:hover]:bg-[var(--community-hover)] [&_button:focus-visible]:outline [&_button:focus-visible]:outline-2 [&_button:focus-visible]:outline-cyan-400 [&_button:disabled]:cursor-not-allowed [&_button:disabled]:opacity-40 motion-reduce:[&_button]:transition-none [&_label]:block [&_label]:text-sm [&_input:not([type=checkbox])]:block [&_input:not([type=checkbox])]:w-full [&_input:not([type=checkbox])]:rounded-md [&_input:not([type=checkbox])]:border [&_input:not([type=checkbox])]:border-[var(--community-border)] [&_input:not([type=checkbox])]:bg-[var(--community-surface)] [&_input:not([type=checkbox])]:px-3 [&_input:not([type=checkbox])]:py-2 [&_input:not([type=checkbox])]:text-sm [&_select]:block [&_select]:w-full [&_select]:rounded-md [&_select]:border [&_select]:border-[var(--community-border)] [&_select]:bg-[var(--community-surface)] [&_select]:px-3 [&_select]:py-2 [&_select]:text-sm [&_textarea]:block [&_textarea]:w-full [&_textarea]:rounded-md [&_textarea]:border [&_textarea]:border-[var(--community-border)] [&_textarea]:bg-[var(--community-surface)] [&_textarea]:px-3 [&_textarea]:py-2 [&_button.border]:border-[var(--community-border)] [&_button[aria-pressed=true]:not(.theme-toggle)]:bg-cyan-400/10 [&_button[aria-pressed=true]:not(.theme-toggle)]:text-cyan-500" :data-theme="hub.theme">
    <div class="mx-auto w-full max-w-[1600px] px-3 py-5 sm:px-6 lg:py-7">
    <div class="grid gap-5 lg:grid-cols-[300px_minmax(0,1fr)] lg:gap-6">
        <aside class="self-start border-b border-[var(--community-border)] pb-5 lg:sticky lg:top-5 lg:min-h-[calc(100dvh-14rem)] lg:border-b-0 lg:border-r lg:pb-0 lg:pr-5" aria-label="Community navigation">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-xl font-semibold tracking-tight sm:text-2xl">Communities</h2>
                <button type="button" class="theme-toggle inline-flex h-9 w-9 shrink-0 items-center justify-center border border-[var(--community-border)] !p-0" aria-label="Toggle light and dark community theme" :aria-pressed="hub.theme === 'dark'" :title="hub.theme === 'dark' ? 'Switch to light theme' : 'Switch to dark theme'" @click="hub.theme = hub.theme === 'dark' ? 'light' : 'dark'">
                    <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path v-if="hub.theme === 'dark'" d="M12 3v2m0 14v2M3 12h2m14 0h2M5.6 5.6 7 7m10 10 1.4 1.4M5.6 18.4 7 17M17 7l1.4-1.4"/><circle v-if="hub.theme === 'dark'" cx="12" cy="12" r="4"/><path v-else d="M20 15.5A8.5 8.5 0 0 1 8.5 4a8.5 8.5 0 1 0 11.5 11.5Z"/></svg>
                </button>
            </div>
            <nav class="mt-6 flex gap-2 overflow-x-auto pb-1 lg:block lg:space-y-2 lg:overflow-visible" aria-label="Choose community">
                <Link v-for="community in communities" :key="community.id" :href="community.url" class="community-link flex min-w-52 shrink-0 items-center gap-3 rounded-lg border border-[var(--community-border)] bg-[var(--community-surface)] px-3 py-2.5 text-sm font-semibold transition-colors duration-150 hover:bg-[var(--community-hover)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-cyan-400 motion-reduce:transition-none aria-[current=page]:border-cyan-400 aria-[current=page]:ring-1 aria-[current=page]:ring-cyan-400/20 lg:min-w-0" :aria-current="community.id === activeCommunity.id ? 'page' : undefined">
                    <span class="relative flex h-10 w-10 shrink-0 items-center justify-center text-[10px] font-bold text-cyan-200"><svg aria-hidden="true" class="absolute inset-0 h-full w-full" viewBox="0 0 48 52" fill="none"><path d="M24 3 44 11v17c0 10-12 17-20 21C16 45 4 38 4 28V11Z" fill="#112b3a" stroke="#9addf7" stroke-width="2"/><path d="m9 23 10-10 6 8 5-5 10 9" stroke="#60cbe9" stroke-width="2"/></svg><span class="relative mt-3">{{ community.initials || community.name.slice(0, 2).toUpperCase() }}</span></span>
                    <span class="min-w-0 flex-1 truncate">{{ community.id === activeCommunity.id ? members.organizationName : community.name }}</span>
                    <span v-if="community.id === activeCommunity.id" class="h-2 w-2 rounded-full bg-emerald-500" aria-label="Selected community"></span>
                </Link>
            </nav>
            <div class="muted mt-7 flex items-center justify-between text-xs font-semibold uppercase tracking-wide"><span>Leagues</span><span>{{ leagues.length }}</span></div>
            <nav class="mt-3 space-y-2" aria-label="Community league navigation">
                <button v-for="league in leagues" :key="league.id" type="button" class="league-link flex w-full items-center gap-3 rounded-lg border border-[var(--community-border)] bg-[var(--community-surface)] !px-2.5 !py-2.5 text-left aria-[current=page]:border-cyan-400" :aria-current="hub.selectedLeague?.id === league.id ? 'page' : undefined" @click="hub.openCommunityLeague(league, 'draft')">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-cyan-700 text-xs font-bold text-white">{{ league.name.slice(0, 2).toUpperCase() }}</span>
                    <span class="min-w-0"><span class="block truncate font-semibold">{{ league.name }}</span><span class="muted mt-0.5 block truncate text-xs">{{ league.platform }} / {{ league.scope || 'Connected' }}</span></span>
                </button>
                <p v-if="!leagues.length" class="muted rounded-lg border border-dashed px-3 py-4 text-sm">No leagues connected yet.</p>
            </nav>
        </aside>
        <main class="min-w-0 space-y-5 lg:space-y-0">
        <header class="relative overflow-hidden rounded-lg bg-[var(--community-surface)] px-4 py-5 sm:px-5 sm:py-7 lg:min-h-40">
            <!-- Render only the reference's arena region, excluding its sample text and controls. -->
            <svg aria-hidden="true" class="pointer-events-none absolute inset-y-0 right-0 h-full w-full opacity-80 sm:w-2/3" viewBox="1190 173 310 164" preserveAspectRatio="xMidYMid slice"><image :href="communityReference" width="1774" height="887"/></svg>
            <div class="pointer-events-none absolute inset-0 bg-gradient-to-r from-[var(--community-surface)] via-[var(--community-surface)] to-transparent"></div>
            <div class="relative flex flex-col gap-5 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex min-w-0 items-center gap-4">
                    <div class="relative flex h-20 w-16 shrink-0 items-center justify-center text-xl font-bold text-cyan-100 sm:h-28 sm:w-24"><svg aria-hidden="true" class="absolute inset-0 h-full w-full drop-shadow-lg" viewBox="0 0 96 112" fill="none"><path d="M48 5 90 22v35c0 24-25 41-42 50C31 98 6 81 6 57V22Z" fill="#10293a" stroke="#bce8fb" stroke-width="3"/><path d="m15 46 20-23 14 18 12-14 21 24-25-12-8 10-13-13Z" fill="#e0f2fe"/><path d="m28 74 32 18 10-5M68 74 36 92l-10-5" stroke="#e0f2fe" stroke-width="3" stroke-linecap="round"/></svg><span class="relative mt-2">{{ hub.selectedLeague ? hub.selectedLeague.name.slice(0, 2).toUpperCase() : (activeCommunity.initials || members.organizationName.slice(0, 2).toUpperCase()) }}</span></div>
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2"><h1 class="break-words text-2xl font-semibold tracking-tight sm:text-3xl xl:text-4xl">{{ hub.selectedLeague?.name || members.organizationName }}</h1><span class="muted rounded-full border px-2.5 py-1 text-xs font-semibold">{{ hub.selectedLeague?.platform || activeCommunity.role }}</span></div>
                        <p class="muted mt-2 text-sm">{{ hub.selectedLeague ? 'League setup, teams, draft status, and community boundaries.' : 'Community operations, connected leagues, member access, and integrations.' }}</p>
                        <div v-if="!hub.selectedLeague" class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs sm:text-sm"><span class="inline-flex items-center gap-2"><svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m12 3 9 5-9 5-9-5ZM3 12l9 5 9-5M3 16l9 5 9-5"/></svg>{{ leagues.length }} {{ leagues.length === 1 ? 'league' : 'leagues' }}</span><span class="inline-flex items-center gap-2 border-l border-[var(--community-border)] pl-4"><svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="9" cy="7" r="3"/><path d="M3 21v-3a6 6 0 0 1 12 0v3M16 4a3 3 0 0 1 0 6m2 5a5 5 0 0 1 3 5"/></svg>{{ totalMembers }} members</span><span class="inline-flex items-center gap-2 border-l border-[var(--community-border)] pl-4"><svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m10 13 4-4m-5 7-2 2a4 4 0 0 1-6-6l5-5a4 4 0 0 1 6 0m0 10 2-2a4 4 0 0 0 6-6l-5-5a4 4 0 0 0-6 0" transform="translate(2 1)"/></svg>{{ connectedCount }} connected services</span></div>
                        <div v-else class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs sm:text-sm"><span>{{ hub.selectedLeague.scope }}</span><span>{{ hub.selectedLeague.server }}</span><span>{{ members.organizationName }}</span></div>
                    </div>
                </div>
                <button v-if="hub.selectedLeague" type="button" class="shrink-0 border border-[var(--community-border)] bg-[var(--community-bg)]" @click="showTab('leagues')">Back to Leagues</button>
                <button v-else-if="canEdit" type="button" class="inline-flex shrink-0 items-center justify-center gap-2 self-start border border-[var(--community-border)] bg-[var(--community-bg)] sm:self-auto" aria-label="Edit community settings" @click="members.openSettings()"><svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m9 3-1 3-3 1-2 4 2 2v3l3 3 3-1 3 1 3-3v-3l2-2-2-4-3-1-1-3Z"/><circle cx="10.5" cy="11" r="3"/></svg>Settings</button>
            </div>
        </header>
        <nav v-if="!hub.selectedLeague" aria-label="Community sections" class="flex gap-3 overflow-x-auto border-b border-[var(--community-border)] sm:gap-5 lg:mb-7">
            <button v-for="tab in tabs" :key="tab" type="button" :aria-current="hub.activeTab === tab ? 'page' : undefined" class="community-tab shrink-0 !rounded-none border-b-[3px] border-transparent !px-2 !py-4 capitalize aria-[current=page]:border-cyan-400 aria-[current=page]:font-semibold aria-[current=page]:text-[var(--community-text)]" @click="showTab(tab)">{{ tab }}</button>
        </nav>
        <p v-if="failure" role="alert" class="rounded-lg bg-rose-500/10 p-3 text-sm text-rose-300">{{ failure }}</p>

        <template v-if="!hub.selectedLeague">
            <section v-if="hub.activeTab === 'home'" aria-label="Community home" class="space-y-4 lg:pt-1">
                <div class="grid gap-5 xl:grid-cols-3">
                    <article class="surface">
                        <div class="flex items-center justify-between gap-3"><div><h2 class="font-semibold">Members</h2><p class="muted text-sm">Total community members</p></div><button type="button" class="border" @click="showTab('members')">View all</button></div>
                        <p class="mt-5 text-4xl font-semibold">{{ totalMembers }}</p>
                        <div class="mt-5 grid grid-cols-3 gap-3"><div v-for="(count, provider) in membershipProviderCounts" :key="provider"><p class="text-2xl font-semibold">{{ count }}</p><p class="muted mt-1 text-xs capitalize">{{ provider }}</p></div></div>
                    </article>
                    <article class="surface">
                        <div class="flex items-center justify-between gap-3"><div><h2 class="font-semibold">Drafting</h2><p class="muted text-sm">League draft status</p></div><span class="muted text-xs">{{ communityDraftingRows.length }}</span></div>
                        <div class="mt-4 max-h-64 overflow-y-auto"><p v-if="!communityDraftingRows.length" class="muted rounded-md border border-dashed px-3 py-4 text-sm">Connected league drafts will appear here after draft state is available.</p><div v-for="(row, index) in communityDraftingRows" :key="index" class="divider flex items-center justify-between gap-3 border-b py-1.5 text-[11px]"><span class="min-w-0 truncate font-semibold">{{ row.name }}</span><span v-if="['Live', 'Complete'].includes(row.status)" class="shrink-0 rounded-full px-2 py-0.5" :class="row.status === 'Live' ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-blue-700'">{{ row.status }}</span><span v-else-if="row.detail" class="shrink-0 rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">{{ row.detail }}</span></div></div>
                    </article>
                    <article class="surface">
                        <div class="flex items-center justify-between gap-3"><div><h2 class="font-semibold">Syncs</h2><p class="muted text-sm">Connection status</p></div><span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700">{{ connectedCount }} active</span></div>
                        <div class="mt-5 space-y-2"><div v-for="(connected, provider) in { Discord: servers.length > 0, Patreon: Boolean(patreon), Fantrax: fantraxConnected }" :key="provider" class="subtle flex items-center justify-between rounded-md border px-3 py-3"><span class="text-sm font-semibold">{{ provider }}</span><span class="text-xs font-semibold" :class="connected ? 'text-emerald-600' : 'muted'">{{ connected ? 'Connected' : 'Not connected' }}</span></div></div>
                    </article>
                    <article class="surface xl:col-span-2">
                        <div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="font-semibold">League Overview</h2><p class="muted text-sm">Connected leagues for this community</p></div><button type="button" class="border" @click="showTab('leagues')">Manage leagues</button></div>
                        <div class="subtle mt-5 grid grid-cols-3 gap-4 rounded-lg border px-4 py-4"><div><p class="text-2xl font-semibold">{{ leagues.length }}</p><p class="muted mt-1 text-xs">Total</p></div><div><p class="text-2xl font-semibold">{{ leagues.filter(league => league.platform.toLowerCase() === 'fantrax').length }}</p><p class="muted mt-1 text-xs">Fantrax</p></div><div><p class="text-2xl font-semibold">{{ servers.length }}</p><p class="muted mt-1 text-xs">Discord servers</p></div></div>
                    </article>
                    <article class="surface">
                        <h2 class="font-semibold">Integrations</h2><p class="muted text-sm">Services powering this community</p>
                        <div class="mt-5 grid gap-3"><button v-for="provider in ['Discord', 'Patreon', 'Fantrax']" :key="provider" type="button" class="subtle flex items-center justify-between rounded-md border px-3 py-3 text-left" @click="showTab('connections')"><span class="font-semibold">{{ provider }}</span><span class="muted text-xs">{{ provider === 'Discord' ? servers.length + ' servers' : ((provider === 'Patreon' ? patreon : fantraxConnected) ? 'Connected' : 'Not connected') }}</span></button></div>
                    </article>
                </div>
            </section>

            <section v-else-if="hub.activeTab === 'members'" aria-label="Community members" class="surface space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="font-semibold">Members & tiers</h2><div v-if="canEdit" class="flex flex-wrap gap-2"><button type="button" :disabled="pending.has('refresh-members')" @click="action('refresh-members', endpoints.refreshMembers).then(ok => { if (ok) members.fetchMembers(); })">Refresh members</button><button type="button" @click="members.openTierModal()">Add tier</button><button type="button" @click="members.openMemberModal()">Add member</button></div></div>
                <div class="flex gap-2"><button type="button" :aria-pressed="members.activeCollectionTab === 'members'" @click="members.activeCollectionTab = 'members'">Members</button><button type="button" :aria-pressed="members.activeCollectionTab === 'tiers'" @click="members.activeCollectionTab = 'tiers'">Tiers</button></div>
                <p v-if="fieldErrors(members.errors.member) || fieldErrors(members.errors.tier)" role="alert">{{ fieldErrors(members.errors.member) || fieldErrors(members.errors.tier) }}</p>
                <div v-if="members.activeCollectionTab === 'members'" :aria-busy="members.loading.members">
                    <p v-if="!members.members.length" class="py-5 text-sm muted">No members yet.</p>
                    <div v-for="member in members.members" :key="member.id" class="flex items-center justify-between gap-3 border-b divider py-3 text-sm"><div class="flex min-w-0 items-center gap-3"><img v-if="member.avatar_url" :src="member.avatar_url" alt="" class="h-9 w-9 rounded-lg object-cover"><div><p>{{ member.display_name || member.name || 'Member' }}</p><p class="text-xs muted">{{ member.email }} · {{ member.tier?.name || 'No tier' }} · {{ member.provider || 'Manual' }} · {{ members.statusLabel(member.status) }}</p></div></div><div v-if="canEdit" class="flex gap-1"><button v-if="!member.provider_managed" type="button" @click="members.openMemberModal(member)">Edit</button><button v-if="!member.provider_managed" type="button" @click="members.deleteMember(member.id)">Remove</button></div></div>
                    <div class="mt-3 flex items-center justify-between text-xs"><button type="button" :disabled="members.loading.members || members.memberMeta.current_page <= 1" @click="members.fetchMembers(members.memberMeta.current_page - 1)">Previous</button><span>Page {{ members.memberMeta.current_page }} / {{ members.memberMeta.last_page }} · {{ members.memberMeta.total }} members</span><button type="button" :disabled="members.loading.members || members.memberMeta.current_page >= members.memberMeta.last_page" @click="members.fetchMembers(members.memberMeta.current_page + 1)">Next</button></div>
                </div>
                <div v-else :aria-busy="members.loading.tiers"><p v-if="!members.tiers.length" class="text-sm muted">No tiers yet.</p><div v-for="tier in members.tiers" :key="tier.id" class="flex items-center justify-between gap-2 border-b divider py-3 text-sm"><div>{{ tier.name }}<p class="text-xs muted">{{ members.formatMoney(tier.amount_cents, tier.currency) }} · {{ tier.description }}</p></div><div v-if="canEdit" class="flex gap-1"><button type="button" @click="members.openTierModal(tier)">Edit</button><button type="button" @click="members.deleteTier(tier.id)">Remove</button></div></div></div>
            </section>

            <section v-else-if="hub.activeTab === 'leagues'" aria-label="Community leagues" class="surface">
                <div class="flex items-center justify-between"><h2 class="font-semibold">Leagues</h2><button v-if="canEdit" type="button" @click="createOpen = true">Add league</button></div>
                <p v-if="!leagues.length" class="mt-4 text-sm muted">No leagues connected yet.</p>
                <div v-for="league in leagues" :key="league.id" class="flex flex-wrap items-center justify-between gap-2 border-b divider py-3 text-sm"><button type="button" class="text-left" @click="hub.openCommunityLeague(league, 'teams')">{{ league.name }}<span class="block text-xs muted">{{ league.platform }} · {{ league.scope || 'All teams' }} · {{ league.server || 'No Discord server' }}</span></button><div class="flex gap-1"><button type="button" @click="hub.openCommunityLeague(league, 'draft')">Draft</button><button v-if="canEdit" type="button" @click="hub.openCommunityLeague(league, 'setup')">Manage</button><button v-if="canEdit" type="button" @click="removal = { ...league, kind: 'league' }">Unlink</button></div></div>
            </section>

            <section v-else-if="hub.activeTab === 'connections'" aria-label="Community connections" class="surface space-y-3">
                <div class="flex items-center justify-between"><h2 class="font-semibold">Connections</h2><button v-if="canEdit" type="button" @click="connectionOpen = true">Add connection</button></div>
                <article v-for="server in servers" :key="server.id" class="rounded-lg border divider p-3"><div class="flex flex-wrap items-center justify-between gap-3"><div class="flex items-center gap-3"><img v-if="server.avatar" :src="server.avatar" alt="" class="h-9 w-9 rounded-lg"><div class="text-sm">{{ server.name }}<p class="text-xs muted">Discord · DIQ bot {{ serverStatus[server.id] || 'Not checked' }}</p></div></div><div v-if="canEdit" class="flex flex-wrap gap-1"><button type="button" :disabled="pending.has(`bot-${server.id}`)" @click="checkBot(server)">Check bot</button><button v-if="serverStatus[server.id] !== 'Installed'" type="button" @click="installBot(server)">Install bot</button><button type="button" :disabled="pending.has(`refresh-${server.id}`) || serverStatus[server.id] !== 'Installed'" @click="action(`refresh-${server.id}`, server.refreshUrl)">Refresh members</button><button type="button" @click="removal = { ...server, kind: 'server' }">Remove</button></div></div></article>
                <p v-if="!servers.length" class="text-sm muted">No Discord servers connected.</p>
                <article class="flex flex-wrap items-center justify-between gap-3 rounded-lg border divider p-3"><div class="text-sm">{{ patreon?.name || 'Patreon' }}<p class="text-xs muted">{{ patreon ? 'Members and tiers sync enabled' : 'Not connected' }}</p></div><div v-if="canEdit" class="flex gap-2"><a :href="endpoints.patreonConnect">{{ patreon ? 'Change account' : 'Connect Patreon' }}</a><button v-if="patreon" type="button" :disabled="pending.has('patreon-sync')" @click="action('patreon-sync', patreon.syncUrl)">Sync now</button><button v-if="patreon" type="button" @click="removal = { ...patreon, removeUrl: patreon.disconnectUrl, kind: 'patreon' }">Disconnect</button></div></article>
                <article class="rounded-lg border divider p-3 text-sm">Fantrax <span class="text-xs muted">{{ fantraxConnected ? `${fantraxOptions.length} available league(s)` : 'Not connected' }}</span></article>
            </section>
            <CommunityNotifications v-else-if="hub.activeTab === 'notifications'" :url="endpoints.notifications" :theme="hub.theme" />
        </template>
        <template v-else>
            <nav aria-label="League sections" class="flex gap-1 overflow-x-auto"><template v-for="tab in leagueTabs" :key="tab"><button v-if="(tab !== 'setup' || canEdit) && (tab !== 'transactions' || hub.selectedLeague.transactionsUrl)" type="button" class="capitalize" :aria-pressed="hub.activeLeagueTab === tab" @click="hub.openCommunityLeagueTab(tab)">{{ tab }}</button></template></nav>
            <CommunityLeaguePanel :hub="hub" :can-edit="canEdit" />
        </template>

        </main>
    </div>
        <WorkspaceDialog :theme="hub.theme" v-model="members.modals.settings" title="Community settings"><form class="space-y-4" @submit.prevent="members.saveSettings()"><label>Community name<input v-model="members.settingsForm.name" required></label><p role="alert">{{ fieldErrors(members.errors.settings) }}</p><button type="submit" :disabled="members.loading.savingSettings">Save settings</button></form></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" v-model="members.modals.member" :title="members.memberForm.id ? 'Edit member' : 'Add member'"><form class="space-y-3" @submit.prevent="members.saveMember()"><label>Name<input v-model="members.memberForm.name" required></label><label>Email<input v-model="members.memberForm.email" type="email" required></label><label>Tier<select v-model="members.memberForm.membership_tier_id"><option :value="null">No tier</option><option v-for="tier in members.tiers" :key="tier.id" :value="tier.id">{{ tier.name }}</option></select></label><label>Status<select v-model="members.memberForm.status"><option>active</option><option>declined</option><option>former_member</option><option>deleted</option></select></label><p role="alert">{{ fieldErrors(members.errors.member) }}</p><button type="submit" :disabled="members.loading.savingMember">Save member</button></form></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" v-model="members.modals.tier" :title="members.tierForm.id ? 'Edit tier' : 'Add tier'"><form class="space-y-3" @submit.prevent="members.saveTier()"><label>Name<input v-model="members.tierForm.name" required></label><label>Amount (cents)<input v-model="members.tierForm.amount_cents" type="number" min="0"></label><label>Currency<input v-model="members.tierForm.currency" maxlength="3" required></label><label>Description<textarea v-model="members.tierForm.description"></textarea></label><label class="flex gap-2"><input v-model="members.tierForm.is_active" type="checkbox">Active</label><p role="alert">{{ fieldErrors(members.errors.tier) }}</p><button type="submit" :disabled="members.loading.savingTier">Save tier</button></form></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" :model-value="Boolean(members.modals.confirmMemberId || members.modals.confirmTierId)" title="Confirm removal" @update:model-value="members.modals.confirmMemberId = null; members.modals.confirmTierId = null"><p class="mb-4 text-sm">Remove this {{ members.modals.confirmMemberId ? 'member' : 'tier' }}?</p><button type="button" @click="members.modals.confirmMemberId ? members.confirmDeleteMember() : members.confirmDeleteTier()">Remove</button></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" v-model="connectionOpen" title="Add connection"><div class="grid gap-3"><a :href="endpoints.discordConnect">Connect Discord server</a><a :href="endpoints.patreonConnect">{{ patreon ? 'Change Patreon account' : 'Connect Patreon' }}</a></div></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" v-model="createOpen" title="Add league"><form class="space-y-3" @submit.prevent="createLeague"><label v-if="fantraxOptions.length">Connected Fantrax league<select v-model="newLeague.option" @change="selectFantrax"><option value="">Create manually</option><option v-for="row in fantraxOptions" :key="row.platform_league_id" :value="String(row.platform_league_id)">{{ row.name }}</option></select></label><label>Name<input v-model="newLeague.name" required></label><label>Discord server<select v-model="newLeague.discord_server_id"><option value="">None</option><option v-for="server in servers" :key="server.id" :value="server.id">{{ server.name }}</option></select></label><label>Platform<select v-model="newLeague.platform"><option value="">DIQ only</option><option value="fantrax">Fantrax</option></select></label><label v-if="newLeague.platform">Platform league ID<input v-model="newLeague.platform_league_id" required></label><template v-if="scopes.length > 1"><label>Add scopes<select v-model="newLeague.provider_scope_mode"><option value="single">One scope</option><option value="all">All scopes</option></select></label><label v-if="newLeague.provider_scope_mode === 'single'">Scope<select v-model="newLeague.scope" required><option value="">Choose scope</option><option v-for="(scope, index) in scopes" :key="`${scope.type}:${scope.key}`" :value="String(index)">{{ scope.label }}</option></select></label></template><p role="alert">{{ failure }}</p><button type="submit" :disabled="pending.has('create')">Create league</button></form></WorkspaceDialog>
        <WorkspaceDialog :theme="hub.theme" :model-value="Boolean(removal)" title="Confirm disconnection" @update:model-value="removal = null"><p class="mb-4 text-sm">Disconnect {{ removal?.name }} from this community?</p><div class="flex flex-wrap gap-2"><button type="button" :disabled="pending.has('remove')" @click="remove(false)">{{ removal?.kind === 'server' ? 'Remove Discord only' : 'Disconnect' }}</button><button v-if="removal?.kind === 'server'" type="button" :disabled="pending.has('remove')" @click="remove(true)">Remove Discord + members</button></div></WorkspaceDialog>
    </div>
    </div>
</template>
