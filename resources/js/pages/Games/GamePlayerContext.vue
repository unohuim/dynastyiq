<script setup>
import { computed, ref, watch } from 'vue';
const props = defineProps({ context: { type: Object, default: null }, frozen: { type: Boolean, default: false }, preparation: { type: Object, default: null }, observationMessage: { type: String, default: null } });
const emit = defineEmits(['refresh']);
const windowKey = ref('last_10');
const expanded = ref(false);
const details = ref({});
const milestoneExpanded = ref(false);
const availabilityExpanded = ref({});
const preparing = computed(() => ['queued', 'running'].includes(props.preparation?.status));
const trendAvailability = computed(() => props.context?.availability?.trending?.[windowKey.value]);
const milestoneIssues = computed(() => [
  ...(props.context?.availability?.season_milestones?.issues ?? []).map(issue => ({ ...issue, scope: 'Season' })),
  ...(props.context?.availability?.career_milestones?.issues ?? []).map(issue => ({ ...issue, scope: 'Career' })),
]);
watch(() => [props.context?.version, props.context?.prepared_at], (next, previous) => {
  if (next[0] === previous[0] && next[1] === previous[1]) return;
  details.value = {}; expanded.value = false; milestoneExpanded.value = false; availabilityExpanded.value = {};
});
const groups = computed(() => props.context?.windows?.[windowKey.value]?.groups ?? {});
const initial = computed(() => props.context?.windows?.[windowKey.value]?.initial ?? []);
const groupNames = { opportunity: 'Opportunity', shooting: 'Shooting', production: 'Production', goalies: 'Goalies' };
const windowName = computed(() => `Last ${windowKey.value.slice(5)} team games`);
const rowKey = row => `${row.side}-${row.player_id}-${row.metric}`;
function format(value, unit) {
  if (value == null || !Number.isFinite(Number(value))) return '—';
  if (unit === 'seconds_per_game') { const seconds = Math.round(Number(value)); return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`; }
  return `${Number(value).toFixed(2)}${unit?.startsWith('percent') ? '%' : ''}`;
}
function change(row) {
  if (row.unit?.startsWith('percent')) return `${row.delta > 0 ? '+' : ''}${Number(row.delta).toFixed(2)} pp`;
  return row.percentage_change == null ? 'Relative change unavailable' : `${row.percentage_change > 0 ? '+' : ''}${Number(row.percentage_change).toFixed(1)}%`;
}
function baseline(row) {
  const b = row.baseline ?? {};
  const parts = [];
  if (b.historical_weight > 0) parts.push(`prior seasons ${b.historical_season_ids?.join(', ') || ''}`.trim());
  if (b.season_weight > 0) parts.push(`first ${b.season_through_gp ?? '—'} team games this season`);
  return parts.join(' + ') || 'Saved seasonal baseline';
}
const stamp = value => value ? new Intl.DateTimeFormat('en-US', { timeZone: 'America/Toronto', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }).format(new Date(value)) : 'Unavailable';
const careerMissing = computed(() => props.context?.career_status != null && props.context.career_status !== 'assessed');
const milestones = computed(() => props.context?.milestones ?? []);
const metrics = { g: 'goals', a: 'assists', pts: 'points', h: 'hits', b: 'blocks', ppp: 'power-play points', wins: 'wins', so: 'shutouts', gp: 'appearances', sv: 'saves', sog: 'shots on goal' };
const reasons = {
  saved_player_assessment_missing: 'No matching saved player assessment', saved_career_assessment_missing: 'Saved assessment predates career milestone preparation',
  metric_assessment_missing: 'No saved assessment for this statistic', replacement_pending: 'Updated evidence is still being prepared',
  public_evidence_limit: 'Saved milestone evidence exceeded its publication size limit', counting_evidence_incomplete: 'Historical game counts are not fully confirmed',
  historical_evidence_incomplete: 'Historical season comparisons are not fully confirmed',
  no_confirmed_comparisons: 'No confirmed comparisons were saved for this window', comparison_evidence_incomplete: 'Saved comparison evidence is incomplete',
  missing_source_inputs: 'Required historical source data is missing', zero_strength_exposure: 'No ice time at this strength',
  no_recent_appearance: 'No appearance in this window', baseline_component_unavailable: 'Baseline evidence is incomplete',
  career_identity_unverified: 'Official career identity is unverified', career_population_unverified: 'Official career appearance history is unverified',
  career_statistic_missing: 'Official career statistic is missing', career_statistic_does_not_reconcile: 'Official career totals disagree',
  career_current_season_unverified: 'Current-season career counts are unverified', career_current_season_conflict: 'Current-season career counts disagree',
};
function evidenceSummary(issue) {
  const grouped = new Map();
  for (const item of issue.metrics ?? []) {
    const reason = reasons[item.reason] ?? 'Required saved evidence is incomplete';
    const names = grouped.get(reason) ?? [];
    if (item.metric) names.push(item.label ?? metrics[item.metric] ?? item.metric.replaceAll('_', ' '));
    grouped.set(reason, names);
  }
  return [...grouped].map(([reason, names]) => `${reason}${names.length ? `: ${names.join(', ')}` : ''}`).join(' · ');
}
function target(item) {
  if (item.scope === 'career_total') return `${item.target} career ${metrics[item.metric] ?? item.metric}`;
  if (item.scope === 'season_total') return `${item.target} season ${metrics[item.metric] ?? item.metric}`;
  const scope = item.scope === 'last_season' ? `last season (${item.reference_season_ids?.join(', ')})` : 'best verified stored season';
  return `${item.action === 'match' ? 'Match' : 'Pass'} ${scope} · ${item.target} ${metrics[item.metric] ?? item.metric}`;
}
</script>

<template>
  <section class="mb-5 border-b border-[#29404F] pb-5" data-game-trending>
    <div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="text-sm font-semibold">Trending</h2><span v-if="context?.prepared_at" class="text-[10px] text-[#91A8BA]">Prepared {{ stamp(context.prepared_at) }}</span></div>
    <p class="mt-1 text-[11px] text-[#91A8BA]">Lineup context · descriptive changes, separate from the saved prediction.</p>
    <div v-if="preparation?.status === 'failed'" role="alert" class="mt-3 rounded border border-amber-400/30 bg-amber-400/5 p-2 text-xs" data-pregame-preparation-error><p class="text-amber-200">{{ preparation.message }}</p><p class="mt-1 text-[10px] text-[#91A8BA]">Failed {{ stamp(preparation.failed_at ?? preparation.updated_at) }}<template v-if="context"> · Showing the previous saved details.</template></p><button v-if="!frozen" type="button" class="mt-2 rounded py-1 text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="emit('refresh')">Retry saved view</button></div>
    <div v-else-if="preparing || preparation?.status === 'deferred' || observationMessage" role="status" class="mt-2 text-xs text-[#91A8BA]" data-pregame-preparation-status>
      <p>{{ preparation?.message }}<template v-if="context"> Showing the previous saved details.</template></p>
      <p v-if="observationMessage" class="mt-1">{{ observationMessage }}</p>
      <button v-if="!frozen && (!preparing || observationMessage)" type="button" class="mt-1 rounded py-1 text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="emit('refresh')">Check saved view</button>
    </div>
    <div v-if="!context && !preparation" class="mt-3 text-xs text-[#91A8BA]"><p>Player trends have not been prepared for this saved view.</p><button v-if="!frozen" type="button" class="mt-2 rounded py-1 text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="emit('refresh')">Refresh saved view</button></div>
    <template v-if="context">
      <div class="mt-3 flex flex-wrap gap-1 text-[10px]" aria-label="Trending window"><button v-for="n in [5, 10, 20]" :key="n" type="button" :aria-pressed="windowKey === `last_${n}`" class="rounded px-2 py-1 transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-sky-400 motion-reduce:transition-none" :class="windowKey === `last_${n}` ? 'bg-sky-400/15 text-sky-300' : 'text-[#91A8BA]'" @click="windowKey = `last_${n}`">Last {{ n }}</button><span class="self-center text-[#91A8BA]">team games · actual player GP shown</span></div>
      <p v-if="!initial.length" class="mt-3 text-xs text-[#91A8BA]">No confirmed changes are available in this window. Missing comparisons are not treated as unchanged.</p>
      <p v-if="trendAvailability" class="mt-2 text-[10px] text-[#91A8BA]">{{ trendAvailability.confirmed_players }} / {{ trendAvailability.expected_players }} lineup players have confirmed comparisons · {{ trendAvailability.comparison_count }} comparisons</p>
      <button v-if="trendAvailability?.issues?.length" type="button" class="mt-1 flex items-center gap-1 text-[11px] text-sky-300" :aria-expanded="!!availabilityExpanded.trending" aria-controls="trend-availability" @click="availabilityExpanded.trending = !availabilityExpanded.trending">Missing trend evidence<svg viewBox="0 0 20 20" class="h-3 w-3 transition-transform duration-300 motion-reduce:transition-none" :class="availabilityExpanded.trending ? 'rotate-180' : ''" fill="none" stroke="currentColor" aria-hidden="true"><path d="m5 7 5 5 5-5" /></svg></button>
      <div id="trend-availability" :inert="!availabilityExpanded.trending" :aria-hidden="!availabilityExpanded.trending" class="grid transition-[grid-template-rows,opacity] duration-300 motion-reduce:transition-none" :class="availabilityExpanded.trending ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden"><ul class="divide-y divide-[#29404F]/70 text-[10px] text-[#91A8BA]"><li v-for="issue in trendAvailability?.issues ?? []" :key="issue.player_id" class="py-1"><span class="text-white">{{ issue.name }} · {{ issue.team }}</span> — {{ evidenceSummary(issue) }}</li></ul></div></div>
      <div id="game-trend-list"><template v-for="[group, rows] in expanded ? Object.entries(groups) : [['summary', initial]]" :key="group">
        <h3 v-if="expanded && rows.length" class="mt-3 text-[11px] font-semibold text-sky-300">{{ groupNames[group] }}</h3>
        <ul class="divide-y divide-[#29404F]/70">
          <li v-for="row in rows" :key="rowKey(row)" class="min-w-0 py-2" data-game-trend>
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-xs"><span class="font-semibold">{{ row.name }} <span class="text-[10px] font-normal text-sky-300">{{ row.team }}</span></span><span class="text-[10px] text-[#91A8BA]">{{ row.label }}</span></div>
            <div class="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-1 text-[11px]"><span class="font-mono">{{ format(row.baseline_value, row.unit) }} → {{ format(row.value, row.unit) }}</span><span :class="row.delta > 0 ? 'text-emerald-400' : 'text-red-400'">{{ row.delta > 0 ? '↑' : '↓' }} {{ change(row) }}</span><span class="text-[#91A8BA]">{{ row.sample.games }} GP · {{ windowName }}</span>
              <button type="button" :aria-expanded="!!details[rowKey(row)]" :aria-controls="`trend-detail-${rowKey(row)}`" :aria-label="`Evidence for ${row.name} ${row.label}`" class="ml-auto flex items-center gap-1 rounded px-1 py-1 text-[10px] text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="details[rowKey(row)] = !details[rowKey(row)]">Evidence<svg viewBox="0 0 20 20" class="h-3 w-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="details[rowKey(row)] ? 'rotate-180' : ''" fill="none" stroke="currentColor" aria-hidden="true"><path d="m5 7 5 5 5-5" /></svg></button>
            </div>
            <div :id="`trend-detail-${rowKey(row)}`" :inert="!details[rowKey(row)]" :aria-hidden="!details[rowKey(row)]" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="details[rowKey(row)] ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden"><div class="space-y-1 pt-2 text-[10px] text-[#91A8BA]"><p>Baseline: {{ baseline(row) }} · Quarter {{ row.baseline.quarter ?? '—' }}</p><p>Recent {{ row.sample.games }} GP · historical {{ row.historical_sample?.games ?? '—' }} GP · season {{ row.season_sample?.games ?? '—' }} GP</p><p v-if="row.sample.toi_seconds != null">Recent exposure {{ row.sample.toi_seconds }} seconds</p><p>Context through {{ stamp(row.cutoff_at) }} · Evidence revision {{ row.revision }}</p></div></div></div>
          </li>
        </ul>
      </template></div>
      <button v-if="initial.length" type="button" :aria-pressed="expanded" aria-controls="game-trend-list" class="mt-2 flex items-center gap-1 rounded py-1 text-[11px] text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400" @click="expanded = !expanded"><span id="game-trend-expanded-label">{{ expanded ? 'Show summary' : 'Show all by category' }}</span><svg viewBox="0 0 20 20" class="h-3 w-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="expanded ? 'rotate-180' : ''" fill="none" stroke="currentColor" aria-hidden="true"><path d="m5 7 5 5 5-5" /></svg></button>
    </template>
  </section>
  <section v-if="milestones.length || context?.milestone_status !== 'assessed' || careerMissing" class="mb-5 border-b border-[#29404F] pb-5" data-game-milestones>
    <h2 class="text-sm font-semibold">Milestones</h2>
    <p v-if="!milestones.length" class="mt-2 text-xs text-[#91A8BA]">{{ !context && preparing ? 'Preparing the saved milestone view.' : preparation?.status === 'failed' ? 'Milestone display is unavailable while saved-view preparation has failed.' : context?.milestone_status === 'assessed' && careerMissing ? 'Career milestone evidence is incomplete or not yet prepared.' : context?.milestone_status === 'incomplete' ? 'Milestone evidence is incomplete for this lineup.' : 'Milestones have not been prepared for this saved view.' }}</p>
    <p v-else-if="context?.milestone_status !== 'assessed' || careerMissing" class="mt-1 text-[10px] text-[#91A8BA]">Confirmed targets below; other lineup evidence is incomplete.</p>
    <p v-if="context?.availability?.season_milestones && context?.availability?.career_milestones" class="mt-2 text-[10px] text-[#91A8BA]">Season evidence {{ context.availability.season_milestones.assessed_players }} / {{ context.availability.season_milestones.expected_players }} players · Career evidence {{ context.availability.career_milestones.assessed_players }} / {{ context.availability.career_milestones.expected_players }} players</p>
    <button v-if="milestoneIssues.length" type="button" class="mt-1 flex items-center gap-1 text-[11px] text-sky-300" :aria-expanded="!!availabilityExpanded.milestones" aria-controls="milestone-availability" @click="availabilityExpanded.milestones = !availabilityExpanded.milestones">Missing milestone evidence<svg viewBox="0 0 20 20" class="h-3 w-3 transition-transform duration-300 motion-reduce:transition-none" :class="availabilityExpanded.milestones ? 'rotate-180' : ''" fill="none" stroke="currentColor" aria-hidden="true"><path d="m5 7 5 5 5-5" /></svg></button>
    <div id="milestone-availability" :inert="!availabilityExpanded.milestones" :aria-hidden="!availabilityExpanded.milestones" class="grid transition-[grid-template-rows,opacity] duration-300 motion-reduce:transition-none" :class="availabilityExpanded.milestones ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden"><ul class="divide-y divide-[#29404F]/70 text-[10px] text-[#91A8BA]"><li v-for="issue in milestoneIssues" :key="`${issue.scope}-${issue.player_id}`" class="py-1"><span class="text-white">{{ issue.name }} · {{ issue.team }} · {{ issue.scope }}</span> — {{ evidenceSummary(issue) }}</li></ul></div></div>
    <ul class="divide-y divide-[#29404F]/70"><li v-for="item in milestoneExpanded ? milestones : milestones.slice(0, 6)" :key="item.milestone_id" class="py-2 text-xs" data-game-milestone><p class="font-semibold">{{ item.name }} <span class="text-[10px] font-normal text-sky-300">{{ item.team }}</span></p><p class="mt-1">{{ target(item) }}</p><p class="mt-1 text-[10px] text-[#91A8BA]">{{ item.current_total }} now · {{ item.distance }} away · Context through {{ stamp(item.cutoff_at) }}</p></li></ul>
    <button v-if="milestones.length > 6" type="button" :aria-pressed="milestoneExpanded" class="mt-2 text-[11px] text-sky-300" @click="milestoneExpanded = !milestoneExpanded">{{ milestoneExpanded ? 'Show fewer targets' : 'Show all targets' }}</button>
  </section>
</template>
