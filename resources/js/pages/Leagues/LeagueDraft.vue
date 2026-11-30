<script setup>
import { computed, inject, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
const props = defineProps({ drafting: { type: Object, default: () => ({}) }, canManage: Boolean, playersUrl: String, freeAgentsUrl: String, leagueId: Number, ownedTeamId: String, leaguePlatform: String, requests: { type: Object, required: true } });
const notify = inject('notify', () => {});
const data = ref(props.drafting);
const mode = ref('manual');
const busy = ref(false);
const error = ref('');
const tab = ref('live');
const query = ref('');
const available = ref([]);
const loading = ref(false);
const clock = ref(Date.now());
let clockTimer;
const remaining = computed(() => { const end = Date.parse(data.value?.countdown_expires_at ?? ''); if (!Number.isFinite(end)) return null; const seconds = Math.max(0, Math.ceil((end - clock.value) / 1000)); return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`; });
const form = reactive({ pick_clock_seconds: data.value?.pick_clock_seconds ?? 300, pause_between_picks_seconds: data.value?.pause_between_picks_seconds ?? 0, auto_pick_enabled: Boolean(data.value?.auto_pick_enabled) });
const rows = computed(() => (data.value?.rows ?? []).filter(row => (tab.value !== 'my picks' || String(row.team_id ?? row.provider_team_id) === String(props.ownedTeamId)) && `${row.player_name} ${row.team_name}`.toLowerCase().includes(query.value.toLowerCase())));
const candidates = computed(() => available.value.filter(player => !player.league_roster_placeholder && `${player.name} ${player.position}`.toLowerCase().includes(query.value.toLowerCase())));
let disposed = false;
watch(() => props.drafting, value => { data.value = value; Object.assign(form, { pick_clock_seconds: value.pick_clock_seconds ?? 300, pause_between_picks_seconds: value.pause_between_picks_seconds ?? 0, auto_pick_enabled: Boolean(value.auto_pick_enabled) }); });
async function request(url, method, body) {
    if (busy.value || !url) return null;
    busy.value = true; error.value = '';
    try {
        const response = await fetch(url, { ...props.requests, method, headers: { ...props.requests.headers, 'Content-Type': 'application/json' }, ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
        const payload = await response.json(); if (!response.ok) throw new Error(payload.message ?? 'Draft request failed.');
        if (disposed) return null;
        if (payload.drafting) data.value = payload.drafting;
        notify({ type: 'success', message: payload.message ?? 'Draft updated.' }); return payload;
    } catch (failure) { if (!disposed) error.value = failure.message; return null; }
    finally { if (!disposed) busy.value = false; }
}
async function toggleAuto() {
    const next = !form.auto_pick_enabled;
    if (await request(data.value.settings_url, 'PUT', { ...form, auto_pick_enabled: next })) form.auto_pick_enabled = next;
}
async function showAvailable() {
    tab.value = 'available'; if (available.value.length || loading.value || !(props.freeAgentsUrl || props.playersUrl)) return;
    loading.value = true; error.value = '';
    try {
        const response = await fetch(props.freeAgentsUrl || props.playersUrl, props.requests); const payload = await response.json();
        if (!response.ok) throw new Error(payload.message ?? 'Unable to load available players.');
        if (!disposed) available.value = payload.freeAgents ?? (payload.teams ?? []).find(team => team.id === '__free_agents__')?.players ?? [];
    } catch (failure) { if (!disposed) error.value = failure.message; }
    finally { if (!disposed) loading.value = false; }
}
async function add(player) { const result = await request(data.value.queue_store_url, 'POST', { player_id: player.id }); if (result?.item && !(data.value.queue_items ?? []).some(item => item.player_id === result.item.player_id)) data.value = { ...data.value, queue_items: [...(data.value.queue_items ?? []), result.item] }; }
async function remove(item) { if (await request(item.delete_url, 'DELETE')) data.value = { ...data.value, queue_items: data.value.queue_items.filter(row => row.id !== item.id) }; }
function pick(event) { if (!event.detail?.pick?.platform_league_id && !event.detail?.platform_league_id || String(event.detail?.pick?.platform_league_id ?? event.detail?.platform_league_id) === String(props.leagueId)) router.reload({ only: ['drafting'], preserveScroll: true }); }
onMounted(() => { window.addEventListener('fantrax:draft-pick', pick); clockTimer = setInterval(() => { clock.value = Date.now(); }, 1000); });
onBeforeUnmount(() => { disposed = true; clearInterval(clockTimer); window.removeEventListener('fantrax:draft-pick', pick); });
</script>
<template>
    <section class="m-4 flex min-h-0 flex-1 flex-col rounded-xl border border-[#29485d] bg-[#071a27] p-4 lg:mx-0" aria-label="Draft Central"><div class="flex items-center justify-between"><h2 class="text-xl font-bold">Draft Central</h2><span class="rounded-full bg-[#15364b] px-3 py-1 text-[10px] text-sky-200">{{ data.status_text ?? 'Draft' }}<span v-if="remaining && data.is_live"> · {{ remaining }}</span></span></div>
        <p v-if="error" class="mt-3 text-xs text-amber-200">{{ error }}</p>
        <form v-if="!data.has_canonical_draft && canManage" class="mt-5 flex flex-wrap gap-3" @submit.prevent="request(data.create_url, 'POST', { mode, ...form })"><select v-model="mode" aria-label="Draft mode" class="rounded-lg border-[#31536a] bg-[#142b3d] text-xs"><option value="manual">Manual draft</option><option v-if="leaguePlatform === 'fantrax'" value="fantrax">Connect Fantrax draft</option></select><button :disabled="busy" class="rounded-lg bg-sky-600 px-4 py-2 text-xs disabled:opacity-40">{{ busy ? 'Creating…' : 'Set up draft' }}</button></form>
        <div class="mt-5 flex flex-wrap gap-2"><button v-for="value in ['live','available','my picks','watchlist','settings']" :key="value" type="button" class="rounded-full px-3 py-2 text-xs capitalize" :class="tab === value ? 'bg-sky-600' : 'bg-[#142e43]'" @click="value === 'available' ? showAvailable() : tab = value">{{ value }}</button><input v-if="tab !== 'settings'" v-model="query" aria-label="Search draft" placeholder="Search players or teams…" class="ml-auto min-w-0 rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></div>
        <div class="mt-4 min-h-0 flex-1 overflow-y-auto overscroll-contain"><template v-if="['live', 'my picks'].includes(tab)"><div v-for="(row, index) in rows" :key="row.overall_pick ?? index" class="flex items-center gap-3 border-b border-[#243e52] py-3 text-xs" :class="row.is_next_pick ? 'bg-[#093e70]' : ''"><span class="w-10 text-slate-400">{{ row.overall_pick ?? index + 1 }}</span><strong class="min-w-0 flex-1 truncate">{{ row.player_name || 'Upcoming pick' }}</strong><span class="text-slate-400">{{ row.team_name }}</span></div><p v-if="!rows.length" class="py-8 text-xs text-slate-400">{{ data.empty_text ?? 'No draft picks available.' }}</p></template>
            <template v-if="tab === 'available'"><p v-if="loading" role="status" class="py-8 text-xs text-slate-400">Loading available players…</p><div v-for="player in candidates" :key="player.id" class="flex items-center gap-3 border-b border-[#243e52] py-3 text-xs"><span class="flex-1">{{ player.name }} <span class="text-slate-400">{{ player.position }}</span></span><button v-if="data.queue_store_url" type="button" :disabled="busy" class="text-sky-300" @click="add(player)">Watchlist +</button></div><p v-if="!loading && !candidates.length" class="py-6 text-xs text-slate-400">No available players match.</p></template>
            <template v-if="tab === 'watchlist'"><div v-for="item in data.queue_items ?? []" :key="item.id" class="flex items-center gap-3 border-b border-[#243e52] py-3 text-xs"><strong class="flex-1">{{ item.name }}</strong><button type="button" :disabled="busy" class="text-red-300" @click="remove(item)">Remove</button></div><p v-if="!data.queue_items?.length" class="py-8 text-xs text-slate-400">Your draft watchlist is empty.</p></template>
            <form v-if="tab === 'settings' && data.has_canonical_draft && canManage" class="space-y-4 py-4 text-xs" @submit.prevent="request(data.settings_url, 'PUT', form)"><p v-if="data.timer_read_only" class="text-slate-400">{{ data.timer_read_only_message }}</p><label class="block">Pick clock (seconds)<input v-model.number="form.pick_clock_seconds" type="number" min="0" max="86400" :disabled="data.timer_read_only || busy" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></label><label class="block">Pause between picks (seconds)<input v-model.number="form.pause_between_picks_seconds" type="number" min="0" max="3600" :disabled="data.timer_read_only || busy" class="mt-1 w-full rounded-lg border-[#31536a] bg-[#142b3d] text-xs"/></label><div class="flex justify-between"><span>Automatic picks</span><button type="button" role="switch" aria-label="Automatic draft picks" :aria-checked="form.auto_pick_enabled" :disabled="data.timer_read_only || busy" class="rounded-full px-3 py-1 disabled:opacity-40" :class="form.auto_pick_enabled ? 'bg-sky-600' : 'bg-slate-700'" @click="toggleAuto">{{ form.auto_pick_enabled ? 'On' : 'Off' }}</button></div><button :disabled="data.timer_read_only || busy" class="rounded-lg bg-sky-600 px-4 py-2 disabled:opacity-40">Save draft settings</button></form><p v-else-if="tab === 'settings'" class="py-8 text-xs text-slate-400">Draft settings are available to league managers after a draft is configured.</p>
        </div>
    </section>
</template>
