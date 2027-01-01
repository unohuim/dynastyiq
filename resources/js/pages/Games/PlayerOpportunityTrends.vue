<script setup>
import { computed, ref } from 'vue';

const props = defineProps({ playerId: { type: Number, required: true }, trends: { type: Object, default: null }, window: { type: String, default: 'last_10' } });
const open = ref(false);
const rows = computed(() => (props.trends?.comparisons ?? []).filter(row => row.window === props.window));
const primary = [['EV_share_pct', 'EV share'], ['PP_toi_per_game', 'PP time / game'], ['EV_sog_per_60', 'EV SOG/60']];
const metric = key => rows.value.find(row => row.metric === key);
const numeric = value => value != null && Number.isFinite(Number(value));
const number = value => numeric(value) ? Number(value).toFixed(1) : '—';
const time = value => numeric(value) ? `${Math.floor(Math.round(Number(value)) / 60)}:${String(Math.round(Number(value)) % 60).padStart(2, '0')}` : '—';
const value = (row, field) => !row || !numeric(row[field]) ? '—' : row.unit === 'seconds_per_game' ? time(row[field]) : `${number(row[field])}${row.unit === 'percent' ? '%' : ''}`;
const delta = row => row?.unit === 'percent' ? row.percentage_point_change : row?.percentage_change;
const deltaLabel = row => !numeric(delta(row)) ? '' : `${Number(delta(row)) > 0 ? '↑' : Number(delta(row)) < 0 ? '↓' : '–'} ${number(Math.abs(Number(delta(row))))}${row.unit === 'percent' ? ' pp' : '%'}`;
const deltaClass = row => Number(delta(row)) > 0 ? 'text-emerald-400' : Number(delta(row)) < 0 ? 'text-red-400' : 'text-[#91A8BA]';
const description = computed(() => {
  const baseline = props.trends?.baseline;
  if (!baseline) return 'Baseline unavailable';
  if (baseline.quarter === 1) return 'Baseline: previous three seasons';
  if (baseline.quarter === 2) return 'Baseline: half previous three seasons, half the first 21 team games';
  return `Baseline: first ${baseline.season_through_gp} team games of this season`;
});
const findings = computed(() => Object.values(props.trends?.findings ?? {}).flat().filter(row => row.evidence?.window === props.window));
const deployment = computed(() => props.trends?.deployment?.recent?.[props.window]);
const cutoffTime = computed(() => {
  const at = props.trends?.cutoff_at;
  return at ? new Date(/(?:Z|[+-]\d\d:\d\d)$/.test(at) ? at : `${at.replace(' ', 'T')}Z`).toLocaleString() : 'time unavailable';
});
const title = key => key.replace('_toi_per_game', ' time / game').replace('_share_pct', ' share').replace('_sat_per_60', ' SAT/60').replace('_sog_per_60', ' SOG/60');
const sampleLabel = sample => sample ? `${sample.games ?? '—'} appearances · ${numeric(sample.toi_seconds) ? number(sample.toi_seconds / 60) : '—'} minutes` : 'Sample unavailable';
</script>

<template>
  <section class="mt-2 border-t border-[#29404F]/60 pt-2" data-opportunity-trends>
    <p v-if="!trends?.available" class="text-[10px] text-[#91A8BA]">Opportunity trends unavailable.</p>
    <template v-else>
      <p class="text-[9px] text-[#91A8BA]">Opportunity trends · saved {{ cutoffTime }} · descriptive context</p>
      <dl class="mt-1 grid grid-cols-2 gap-x-3 gap-y-1 text-[10px] sm:grid-cols-3">
        <div v-for="[key, label] in primary" :key="key" data-trend-summary>
          <dt class="text-[#91A8BA]">{{ label }} · baseline → recent</dt>
          <dd class="font-mono">{{ value(metric(key), 'baseline') }} → {{ value(metric(key), 'recent') }} <span :class="deltaClass(metric(key))">{{ deltaLabel(metric(key)) }}</span></dd>
        </div>
      </dl>
      <button type="button" :aria-expanded="open" :aria-controls="`opportunity-${playerId}`" class="mt-1 inline-flex items-center gap-1 text-[10px] text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="open = !open">
        <svg aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" class="size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="open ? 'rotate-180' : ''"><path d="m4 6 4 4 4-4" /></svg>Trend details
      </button>
      <div :id="`opportunity-${playerId}`" :inert="!open" :aria-hidden="!open" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'">
        <div class="min-h-0 overflow-hidden"><div class="space-y-2 pt-2 text-[10px]">
          <p class="text-[#A6B9C9]">{{ description }}. Recent window: last {{ window.replace('last_', '') }} team games; samples count actual appearances.</p>
          <p v-if="trends.baseline?.historical_season_ids?.length && trends.baseline.historical_weight > 0" class="text-[#91A8BA]">Historical seasons: {{ trends.baseline.historical_season_ids.join(', ') }}</p>
          <ul v-if="findings.length" class="space-y-1 text-[#B8D5EA]"><li v-for="finding in findings" :key="finding.key">{{ finding.text }}</li></ul>
          <dl class="divide-y divide-[#29404F]/50">
            <div v-for="row in rows" :key="row.metric" class="py-1" data-trend-detail>
              <div class="flex flex-wrap items-baseline justify-between gap-x-2"><dt class="text-[#A6B9C9]">{{ title(row.metric) }}</dt><dd class="font-mono">{{ value(row, 'baseline') }} → {{ value(row, 'recent') }} <span :class="deltaClass(row)">{{ deltaLabel(row) }}</span></dd></div>
              <p class="text-[9px] text-[#91A8BA]">Recent: {{ sampleLabel(row.sample) }}<span v-if="trends.baseline?.historical_weight > 0"> · Historical: {{ sampleLabel(row.historical_sample) }}</span><span v-if="trends.baseline?.season_weight > 0"> · Season segment: {{ sampleLabel(row.season_sample) }}</span></p>
              <p v-if="row.unavailable_reason" class="text-[9px] text-[#91A8BA]">{{ row.unavailable_reason.replaceAll('_', ' ') }}</p>
            </div>
          </dl>
          <p v-if="!rows.length" class="text-[#91A8BA]">No confirmed numeric comparisons for this window.</p>
          <div v-for="(partners, strength) in deployment?.partners ?? {}" :key="strength" class="text-[#A6B9C9]">
            <p>{{ strength }} leading partners: {{ partners.map(player => `${player.name || player.player_id} (${time(player.shared_seconds)})`).join(' · ') }}</p>
            <p v-for="group in deployment?.most_used_groups?.[strength] ?? []" :key="group.group_type" class="mt-1 text-[#91A8BA]">Most-used {{ strength }} group: {{ group.other_members.map(player => player.name || player.player_id).join(', ') }} · {{ time(group.shared_seconds) }} shared</p>
          </div>
          <p class="text-[9px] text-[#91A8BA]">Played deployment; no player-strength rating or official PP1 assignment. These trends are separate from the saved prediction.</p>
        </div></div>
      </div>
    </template>
  </section>
</template>
