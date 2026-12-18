<script setup>
import { Head } from '@inertiajs/vue3';
import CommunityWorkspace from './CommunityWorkspace.vue';
const props = defineProps(['activeCommunity', 'communities', 'initialMembers', 'initialTiers', 'membershipProviderCounts', 'communityDraftingRows', 'leagues', 'servers', 'patreon', 'endpoints', 'canEdit', 'fantraxConnected', 'fantraxOptions']);
</script>

<template>
    <Head title="Communities" />
    <CommunityWorkspace v-if="activeCommunity" :key="activeCommunity.id" v-bind="props" />
    <section v-else class="min-h-[calc(100dvh-8rem)] bg-[#071218] px-4 py-8 text-slate-100">
        <h1 class="text-2xl font-semibold">Communities</h1>
        <p class="mt-3 text-sm text-slate-400">You are not connected to an enabled community yet.</p>
    </section>
</template>
