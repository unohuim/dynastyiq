<script setup>
import { computed, nextTick, watch } from 'vue';
const props = defineProps({ drafting: Object, hub: { type: Object, required: true } });
const dark = computed(() => props.hub.theme === 'dark');
const rounds = computed(() => props.drafting?.rounds ?? []);
const rows = computed(() => rounds.value[props.hub.activeRound]?.rows ?? []);
const key = row => String(row.provider_pick_key ?? ((row.overall_pick ?? row.pick) ? `overall:${row.overall_pick ?? row.pick}` : ''));
const simulated = row => props.hub.activeCommunityDraftTab === 'testing' ? props.hub.communityDraftTestingSimulatedPlayerForPick(key(row)) : null;
const current = row => props.hub.activeCommunityDraftTab === 'testing' ? props.hub.communityDraftTestingIsCurrentPick(key(row)) : Boolean(row.is_next_pick);
const columns = row => row.position === 'G' ? { gp: 'GP', wins: 'W', sv_pct: 'SV%' } : { gp: 'GP', g: 'G', a: 'A', pts: 'PTS' };
watch(() => props.hub.activeRound, async () => { await nextTick(); props.hub.updateRoundScrollAffordance(); });
</script>
<template>
    <div class="flex h-full min-h-0 flex-col" :class="dark ? 'draft-dark' : 'draft-light'" data-community-live-draft>
        <p v-if="drafting?.error_text" class="rounded-lg p-4" :class="dark ? 'bg-amber-950/40 text-amber-200' : 'bg-amber-50 text-amber-800'">{{ drafting.error_text }}</p>
        <template v-else>
            <nav :ref="el => { hub.$refs.roundTabsScroller = el; }" class="flex shrink-0 gap-2 overflow-x-auto px-2 py-3" aria-label="Draft rounds" @scroll="hub.updateRoundScrollAffordance()">
                <button v-for="(round, index) in rounds" :key="round.label ?? index" type="button" class="shrink-0 rounded-lg border px-3 py-2 text-xs transition-colors motion-reduce:transition-none" :class="hub.activeRound === index ? (dark ? 'border-cyan-400 bg-cyan-900/50 text-cyan-100' : 'border-slate-900 bg-slate-900 text-white') : (dark ? 'border-slate-600 text-slate-300' : 'border-slate-200 text-slate-600')" :aria-pressed="hub.activeRound === index" @click="hub.setActiveRound(index)">{{ round.label }} <span class="draft-muted">{{ round.count ?? round.rows?.length ?? 0 }}</span></button>
            </nav>
            <p v-if="!rows.length" class="p-4 text-sm draft-muted">{{ drafting?.empty_text ?? 'No draft picks loaded.' }}</p>
            <ol v-else class="min-h-0 flex-1 divide-y overflow-y-auto" :class="dark ? 'divide-slate-700' : 'divide-slate-100'">
                <li v-for="(row, index) in rows" :key="key(row) || index" class="grid grid-cols-[2.5rem_minmax(0,1fr)] items-center gap-3 p-3 md:grid-cols-[3rem_minmax(0,1fr)_4rem_minmax(8rem,0.8fr)_minmax(8rem,0.8fr)]" :data-next-pick="current(row) || undefined">
                    <div class="text-center text-xs tabular-nums"><strong>{{ row.pick_in_round ?? row.pick ?? '—' }}</strong><div class="text-[10px] draft-muted">#{{ row.overall_pick ?? row.pick ?? '—' }}</div></div>
                    <div class="flex min-w-0 items-center gap-2">
                        <img v-if="hub.showAvatars && (simulated(row)?.avatar_url || row.avatar_url)" :src="simulated(row)?.avatar_url || row.avatar_url" alt="" class="h-10 w-10 shrink-0 rounded-full object-cover" loading="lazy" />
                        <div class="min-w-0"><strong class="block truncate text-sm">{{ simulated(row)?.name ?? row.player_name ?? (current(row) ? 'On the clock' : 'Available pick') }}</strong><p class="text-xs draft-muted">{{ simulated(row)?.position ?? row.position }} {{ row.league_abbrev }}</p>
                            <div v-if="hub.activeCommunityDraftTab === 'testing' && current(row)" class="mt-2 flex flex-wrap gap-2"><select v-model="hub.communityDraftTestingSelectedPlayerId" aria-label="Select available entry draftee" :disabled="hub.communityDraftTestingLoading || hub.communityDraftTestingSimulating" class="min-w-0 max-w-full rounded-lg text-xs" :class="dark ? 'bg-slate-800 text-slate-100' : 'bg-white text-slate-900'"><option value="">Select available entry draftee</option><option v-for="player in hub.communityDraftTestingAvailablePlayers" :key="player.id" :value="player.id">{{ hub.communityDraftTestingPlayerLabel(player) }}</option></select><button type="button" class="rounded-lg bg-cyan-700 px-3 py-2 text-xs text-white disabled:opacity-40" :disabled="hub.communityDraftTestingSimulating || hub.communityDraftTestingLoading || !hub.communityDraftTestingSelectedPlayerId" @click="hub.simulateCommunityDraftPick()">{{ hub.communityDraftTestingSimulating ? 'Sending…' : 'Simulate' }}</button><p v-if="hub.communityDraftTestingError" class="text-xs text-red-300">{{ hub.communityDraftTestingError }}</p></div>
                        </div>
                    </div>
                    <span v-if="hub.showTeamBadges" class="col-start-2 w-fit rounded px-2 py-1 text-[10px] font-bold text-white md:col-start-auto" :style="hub.communityDraftTeamBadgeStyle(simulated(row)?.team_abbrev ?? row.team_abbrev)">{{ simulated(row)?.team_abbrev ?? row.team_abbrev ?? '—' }}</span>
                    <dl class="col-start-2 flex gap-3 text-right text-xs md:col-start-auto"><div v-for="(label, stat) in columns(row)" :key="stat"><dt class="text-[9px] draft-muted">{{ label }}</dt><dd>{{ stat === 'sv_pct' && row.stats?.[stat] != null ? Number(row.stats[stat]).toFixed(3) : row.stats?.[stat] ?? '—' }}</dd></div></dl>
                    <div class="col-start-2 flex min-w-0 items-center justify-end gap-2 text-xs md:col-start-auto"><span v-if="current(row)" class="rounded-full bg-orange-900 px-2 py-1 text-orange-100">OTC</span><div class="min-w-0 text-right"><strong class="block truncate">{{ row.team_name ?? '—' }}</strong><span class="text-[9px] uppercase draft-muted">Drafted by</span></div><img v-if="row.team_avatar_url" :src="row.team_avatar_url" alt="" class="h-8 w-8 rounded-full object-cover" loading="lazy" /></div>
                </li>
            </ol>
        </template>
    </div>
</template>
<style scoped>
.draft-light .draft-muted { @apply text-slate-500; }
.draft-dark .draft-muted { @apply text-slate-400; }
</style>
