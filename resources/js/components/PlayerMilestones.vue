<script setup>
import { ref } from 'vue';
const props = defineProps({ assessment: { type: Object, required: true }, busy: Boolean, fleet: { type: Object, default: () => ({}) } });
const emit = defineEmits(['repair', 'source']);
const expanded = ref({});
const names = { g: 'Goals', a: 'Assists', pts: 'Points', h: 'Hits', b: 'Blocks', ppp: 'PP points', wins: 'Wins', so: 'Shutouts', gp: 'Appearances', sv: 'Saves', sog: 'Shots on goal' };
const label = value => String(value ?? 'Unavailable').replaceAll('_', ' ');
const season = id => `${String(id).slice(0, 4)}–${String(id).slice(-2)}`;
const observed = player => props.fleet.available && player.worker && (props.fleet.workers ?? []).some(worker =>
    worker.state === 'busy' && worker.job === 'BuildNhlPlayerPregameTrendsJob' && worker.server === player.worker.host
    && Number(worker.pid) === Number(player.worker.pid) && Number(worker.player_trend_id) === Number(player.id)
    && Number(worker.player_trend_generation) === Number(player.generation));
const pending = player => ['queued', 'running'].includes(player.status);
const replacing = player => !['complete', 'partial'].includes(player.status);
function inspectSource(player, issue) {
    emit('source', { ...issue, detail: `${player.name}: ${names[issue.metric] ?? 'Source coverage'} · ${label(issue.reason)}`,
        origin: { area: 'players', player_id: player.player_id }, context: { player_name: player.name } });
}
</script>

<template>
    <section data-player-milestones class="space-y-2 border-t border-cyan-300/20 pt-2">
        <h3 class="text-sm font-semibold text-cyan-200">Player milestones</h3>
        <p class="text-[10px] text-slate-400">{{ assessment.cutoff ?? 'Not prepared' }} · Regular season · Saved counting facts</p>
        <button type="button" :disabled="busy || assessment.players?.some(pending)" class="rounded border border-cyan-300/30 px-2 py-1 text-xs text-cyan-200 transition-colors duration-150 hover:bg-cyan-300/10 disabled:opacity-40 focus-visible:ring-2 focus-visible:ring-cyan-300 motion-reduce:transition-none" @click="emit('repair', assessment.game_id)">{{ assessment.players?.length ? 'Repair milestones' : 'Prepare milestones' }}</button>
        <p v-if="!assessment.players?.length" class="text-xs text-slate-400">No saved milestones for this game.</p>
        <article v-for="player in assessment.players ?? []" :key="player.id" data-milestone-player class="border-b border-slate-700 py-2 text-[10px]">
            <button type="button" :aria-expanded="!!expanded[player.id]" :aria-controls="`milestones-${player.id}`" class="flex w-full items-center gap-2 text-left focus-visible:ring-2 focus-visible:ring-cyan-300" @click="expanded[player.id] = !expanded[player.id]">
                <svg aria-hidden="true" class="size-3 shrink-0 transition-transform duration-300 motion-reduce:transition-none" :class="expanded[player.id] ? 'rotate-180' : ''" viewBox="0 0 16 16" fill="none" stroke="currentColor"><path d="m4 6 4 4 4-4" /></svg>
                <strong class="text-slate-100">{{ player.name }}</strong><span class="ml-auto text-slate-400">{{ label(player.status) }} · {{ player.payload?.milestones?.length ?? 0 }} milestones</span>
            </button>
            <p v-if="replacing(player) && player.payload?.version" class="text-amber-200">Previous saved values · replacement pending</p>
            <p v-if="observed(player)" class="text-cyan-200">{{ player.worker.host }} / {{ player.worker.pid }} · Calculating milestones</p>
            <p v-else-if="player.status === 'running'" class="text-slate-400">{{ fleet.available ? 'No executing worker observed' : 'Worker activity unavailable' }}</p>
            <p v-if="player.error" role="alert" class="text-amber-200">{{ player.error }}</p>
            <div :id="`milestones-${player.id}`" :inert="!expanded[player.id]" :aria-hidden="!expanded[player.id]" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="expanded[player.id] ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                <p class="mt-2 text-slate-400">{{ season(player.payload?.season_id ?? '') }} · {{ player.payload?.cutoff_at ?? 'No saved cutoff' }}</p>
                <p v-if="player.payload?.limits?.history_truncated" class="text-amber-200">Historical coverage is limited to the newest 25 stored seasons.</p>
                <div v-for="(comparison, metric) in player.payload?.comparisons ?? {}" :key="metric" data-milestone-metric class="border-t border-slate-800 py-1">
                    <strong class="text-sky-200">{{ names[metric] ?? metric }}</strong> · {{ comparison.current.confirmed ? `${comparison.current.total} in ${comparison.current.games} GP` : 'Incomplete' }}
                    <p class="text-slate-400">Last season {{ season(comparison.last_season.season_id) }}: {{ comparison.last_season.confirmed && comparison.last_season.games > 0 ? comparison.last_season.total : 'No verified benchmark' }}</p>
                    <p class="text-slate-400">Highest verified total: {{ comparison.best_verified.total ?? 'Unavailable' }}<span v-if="comparison.best_verified.season_ids?.length"> · Compared {{ comparison.best_verified.season_ids.map(season).join(', ') }}</span></p>
                    <p v-if="comparison.best_verified.unverified_season_ids?.length" class="text-amber-200">Unverified seasons: {{ comparison.best_verified.unverified_season_ids.map(season).join(', ') }}</p>
                </div>
                <div v-if="player.payload?.career" class="mt-2 border-t border-slate-700 pt-2" data-career-evidence>
                    <h4 class="font-semibold text-cyan-200">Career counts · regular season</h4>
                    <p class="text-slate-400">NHL source observed {{ player.payload.career.source_observed_at ?? 'Unavailable' }} · prior seasons plus verified current-season games before cutoff</p>
                    <p v-for="(metric, key) in player.payload.career.metrics" :key="key" class="py-0.5"><strong>{{ names[key] ?? key }}</strong>: <span v-if="metric.confirmed">{{ metric.total }} · prior seasons {{ metric.prior_seasons_total }} + this season {{ metric.season_total }}</span><span v-else class="text-amber-200">Unavailable · {{ label(metric.reason) }}</span></p>
                </div>
                <ul v-if="player.payload?.milestones?.length" class="mt-1 space-y-1"><li v-for="item in player.payload.milestones" :key="item.milestone_id" data-milestone-item class="text-slate-200">{{ names[item.metric] ?? item.metric }} · {{ item.current_total }} / {{ item.target }} · {{ label(item.status) }}<span v-if="item.distance"> · {{ item.distance }} away</span><span class="block text-slate-400">{{ label(item.scope) }}<template v-if="item.action"> · {{ item.action }}</template><template v-if="item.trigger_game_id"> · Game {{ item.trigger_game_id }}</template></span></li></ul>
                <p v-else-if="player.payload?.version" class="text-slate-400">No qualifying milestone targets in the confirmed values.</p>
                <p v-for="(issue, index) in player.payload?.source_issues ?? []" :key="index" class="mt-1">
                    <button v-if="issue.game_id" type="button" class="text-left text-amber-200 underline focus-visible:ring-2 focus-visible:ring-cyan-300" @click="inspectSource(player, issue)">{{ names[issue.metric] ?? 'Source coverage' }} · Game {{ issue.game_id }} · {{ label(issue.reason) }} →</button>
                    <span v-else class="text-amber-200">{{ label(issue.reason) }}</span>
                </p>
                <p v-if="player.payload?.source_issue_count > (player.payload?.source_issues?.length ?? 0)" class="text-amber-200">Showing the first 50 source issues.</p>
            </div></div>
        </article>
    </section>
</template>
