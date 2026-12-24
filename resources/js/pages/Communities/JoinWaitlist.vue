<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import AppLayout from '../../layouts/AppLayout.vue';
defineOptions({ layout: AppLayout });
const props = defineProps({ communityName: String, joined: Boolean, joinUrl: String });
const joined = ref(props.joined);
const busy = ref(false);
const error = ref('');
const page = usePage();
let request;
watch(() => [props.joinUrl, props.joined], () => { request?.abort(); joined.value = props.joined; busy.value = false; error.value = ''; });
async function toggle() {
    if (busy.value) return;
    busy.value = true; error.value = '';
    const current = new AbortController(); request = current;
    try {
        const response = await fetch(props.joinUrl, { method: 'POST', credentials: 'same-origin', signal: current.signal,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': page.props.shell?.csrf ?? '' },
            body: JSON.stringify({ joined: !joined.value, request_id: crypto.randomUUID() }) });
        const data = await response.json().catch(() => ({}));
        if (current.signal.aborted) return;
        if (!response.ok) throw new Error(data.message || 'Could not update your waitlist membership.');
        if (data.redirect) window.location.assign(data.redirect);
        else if (typeof data.joined === 'boolean') joined.value = data.joined;
        else throw new Error('Your request could not be confirmed.');
    } catch (failure) { if (!current.signal.aborted) error.value = failure.message; }
    finally { if (!current.signal.aborted) busy.value = false; }
}
onBeforeUnmount(() => request?.abort());
</script>
<template>
    <Head :title="`${communityName} · Waitlist`" />
    <main class="min-h-screen bg-[#11171D] px-3 py-10 text-slate-100"><section class="mx-auto max-w-lg rounded-2xl border border-slate-700 bg-slate-900 p-5 sm:p-8">
        <p class="text-xs text-cyan-300">{{ communityName }}</p><h1 class="mt-2 text-2xl font-semibold">Community waitlist</h1>
        <p class="mt-3 text-sm text-slate-400">Looking for a team? Join with Discord. You can join even if you already manage another team here.</p>
        <p v-if="joined" role="status" class="mt-4 text-sm text-cyan-200">You’re on the waitlist.</p>
        <p v-if="error" role="alert" class="mt-4 text-sm text-rose-300">{{ error }}</p>
        <button type="button" :disabled="busy" :aria-pressed="joined" class="mt-5 min-h-11 rounded-lg border border-cyan-400/40 bg-cyan-500/15 px-5 py-2 text-sm font-semibold text-cyan-100 transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-cyan-300 disabled:opacity-60 motion-reduce:transition-none" @click="toggle">{{ busy ? 'Saving…' : joined ? 'Leave Waitlist' : 'Join Waitlist' }}</button>
        <p class="mt-4 text-xs text-slate-400">Joining does not assign a team. Leaving does not change your existing teams or withdraw individual team requests.</p>
    </section></main>
</template>
