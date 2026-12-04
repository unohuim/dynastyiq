<script setup>
defineProps({ name: { type: String, required: true }, seasons: { type: Array, default: () => [] },
    season: { type: String, default: '' }, filter: { type: String, default: 'issues' }, data: { type: Object, default: null },
    loading: { type: Boolean, default: false }, error: { type: String, default: '' }, busy: { type: Boolean, default: false },
    confirmation: { type: Number, default: null }, focusedGameId: { type: Number, default: null } });
const emit = defineEmits(['select', 'page', 'repair', 'cancel', 'sources', 'retry', 'clear-focus']);
const buttonClass = 'rounded border border-sky-300/30 px-2 py-1 text-[10px] text-sky-200 transition-colors duration-150 hover:bg-sky-500/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-40 motion-reduce:transition-none';
</script>

<template>
    <section aria-label="Tier 2 fact findings" class="space-y-3 text-xs">
        <p>{{ name }} · saved game facts compared with their stored source evidence.</p>
        <p class="text-[10px] text-slate-400">Repairs rebuild the affected game’s derived facts. Tier 1 prerequisites must be repaired first. Pregame context and prediction runs are separate.</p>
        <div class="flex flex-wrap gap-2">
            <label class="text-[10px]">Season<select aria-label="Fact season" :value="season" :disabled="busy" class="ml-2 rounded border-slate-700 bg-[#101820] py-1 text-[10px]" @change="emit('select', { season: $event.target.value })"><option v-for="value in [...seasons].sort().reverse()" :key="value" :value="value">{{ value.slice(0, 4) }}–{{ value.slice(6) }}</option></select></label>
            <label class="text-[10px]">Show<select aria-label="Fact findings filter" :value="filter" :disabled="busy" class="ml-2 rounded border-slate-700 bg-[#101820] py-1 text-[10px]" @change="emit('select', { filter: $event.target.value })"><option value="issues">Issues and unchecked</option><option value="quality">Quality failures</option><option value="missing">Missing</option><option value="partial">Partial</option><option value="unchecked">Unchecked</option><option value="all">All checked games</option></select></label>
        </div>
        <div v-if="focusedGameId" data-fact-focus class="flex items-center justify-between gap-2 rounded border border-sky-300/40 px-2 py-1 text-[10px] text-sky-200"><span>Game {{ focusedGameId }}</span><button type="button" class="underline" @click="emit('clear-focus')">All games</button></div>
        <p v-if="loading && !data" role="status" class="text-sky-200">Loading saved fact findings…</p>
        <div v-if="error" role="alert" class="text-red-300">{{ error }} <button type="button" :class="buttonClass" :disabled="loading || busy" @click="emit('retry')">Retry</button></div>
        <template v-if="data">
            <p class="text-[10px] text-slate-400">{{ data.total }} matching games · {{ data.summary?.assessed ?? '—' }} / {{ data.summary?.total ?? '—' }} checked</p>
            <article v-for="game in data.games" :key="game.game_id" :data-fact-game="game.game_id" :data-focused-game="game.game_id === focusedGameId || undefined" class="space-y-1.5 border-b border-slate-700 py-2" :class="game.game_id === focusedGameId ? 'border-sky-300/60 ring-1 ring-inset ring-sky-400/40' : ''">
                <h4 class="font-semibold">{{ game.date }} · {{ game.away }} @ {{ game.home }} · {{ game.game_id }}</h4>
                <p class="text-[10px] text-slate-400">Records {{ game.coverage }} · Quality {{ game.quality }} · {{ game.records }} rows</p>
                <p class="text-[9px] text-slate-500">Checked {{ game.checked_at }}</p>
                <p v-for="issue in game.issues" :key="issue" class="text-[10px] text-red-200">{{ issue }}</p>
                <p v-for="issue in game.unchecked" :key="issue" class="text-[10px] text-amber-200">{{ issue }}</p>
                <button v-for="source in game.prerequisites ?? []" :key="`${source.dataset}:${source.game_id}`" type="button" data-fact-prerequisite class="block w-full text-left text-[10px] text-sky-200 underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="emit('sources', source)">Tier 1 · {{ source.dataset }} · {{ source.game_id }} · {{ source.detail }}</button>
                <p v-if="game.issue_count > game.issues.length" class="text-[10px] text-slate-400">Showing the first {{ game.issues.length }} of {{ game.issue_count }} discrepancies.</p>
                <p v-if="game.repair" class="text-[10px] text-sky-200">Repair {{ game.repair.status }}<span v-if="game.repair.message" class="block">{{ game.repair.message }}</span><span v-if="game.repair.error" class="block text-red-300">{{ game.repair.error }}</span></p>
                <template v-if="game.blocked"><p class="text-[10px] text-amber-200">Fix the listed Tier 1 prerequisites, then this game can be rebuilt and verified.</p><button v-if="!game.prerequisites?.length" type="button" :class="buttonClass" @click="emit('sources', { tier: 1, dataset: '', game_id: game.game_id })">Inspect Tier 1 sources</button></template>
                <template v-else-if="game.repairable">
                    <button type="button" :class="buttonClass" :disabled="busy || ['queued', 'running'].includes(game.repair?.status)" @click="emit('repair', game)">{{ confirmation === game.game_id ? 'Confirm game fact rebuild' : 'Rebuild this game’s facts' }}</button>
                    <template v-if="confirmation === game.game_id"><button type="button" :class="[buttonClass, 'ml-2']" :disabled="busy" @click="emit('cancel')">Cancel</button><p class="text-[10px] text-amber-200">Rebuild only this game through the existing fact/on-ice processing pathway, then recheck. Other games remain unchanged.</p></template>
                </template>
                <p v-else-if="game.quality !== 'pass'" class="text-[10px] text-amber-200">Review the unavailable evidence above. A rebuild cannot certify ambiguous source evidence.</p>
            </article>
            <p v-if="!data.games.length" class="text-slate-400">{{ focusedGameId ? `No saved finding matches game ${focusedGameId} and this filter. Play the dataset checker to assess it.` : 'No checked games match this filter. Play starts or resumes checking.' }}</p>
            <div class="flex items-center justify-end gap-2 text-[10px]"><span>Page {{ data.page }} / {{ data.last_page }}</span><button type="button" :class="buttonClass" :disabled="busy || loading || data.page <= 1" @click="emit('page', data.page - 1)">Previous</button><button type="button" :class="buttonClass" :disabled="busy || loading || data.page >= data.last_page" @click="emit('page', data.page + 1)">Next</button></div>
        </template>
    </section>
</template>
