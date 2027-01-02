<script setup>
import { ref } from 'vue';
import PlayerOpportunityTrends from './PlayerOpportunityTrends.vue';
defineProps({ player: { type: Object, required: true }, window: { type: String, default: 'last_10' }, baselineLabel: { type: String, default: 'historical seasons' } });
const open = ref(false);
const value = (v, pct = false) => v == null ? '—' : `${Number(v).toFixed(2)}${pct ? '%' : ''}`;
</script>
<template>
  <button type="button" class="mt-2 flex items-center gap-1 rounded py-1 text-[10px] text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" :aria-expanded="open" :aria-controls="`factor-details-${player.id}`" @click="open = !open">Advanced comparisons<svg viewBox="0 0 20 20" class="h-3 w-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" aria-hidden="true"><path d="m5 7 5 5 5-5" /></svg></button>
  <div :id="`factor-details-${player.id}`" :inert="!open" :aria-hidden="!open" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
    <dl v-if="player.comparisons?.length" class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[10px]"><div v-for="c in player.comparisons" :key="c.metric" class="flex items-baseline gap-1"><dt class="text-[#91A8BA]">{{ c.metric }}</dt><dd class="font-mono">{{ value(c.recent, c.is_percentage) }} <span v-if="c.delta_pct != null" :class="c.delta_pct > 0 ? 'text-emerald-400' : c.delta_pct < 0 ? 'text-red-400' : 'text-[#91A8BA]'" :aria-label="`${c.delta_pct > 0 ? 'Up' : c.delta_pct < 0 ? 'Down' : 'Unchanged'} ${Math.abs(c.delta_pct).toFixed(1)}% versus ${c.baseline_label}`">({{ c.delta_pct > 0 ? '↑' : c.delta_pct < 0 ? '↓' : '–' }}{{ Math.abs(c.delta_pct).toFixed(1) }}%)</span><span class="ml-1 text-[#91A8BA]">{{ c.recent_games ?? '—' }} GP</span></dd></div></dl>
    <p v-else class="mt-1 text-[10px] text-[#91A8BA]">Historical comparisons unavailable for this saved prediction.</p>
    <PlayerOpportunityTrends :player-id="player.id" :trends="player.opportunity_trends ?? null" :window="window" />
  </div></div>
</template>
