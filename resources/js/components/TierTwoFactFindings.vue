<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import axios from 'axios';

const props = defineProps({ name: { type: String, required: true }, seasons: { type: Array, default: () => [] },
    factType: { type: String, default: 'on_ice' },
    headingInDrawer: { type: Boolean, default: false },
    exposureFocus: { type: Boolean, default: false },
    season: { type: String, default: '' }, filter: { type: String, default: 'issues' }, data: { type: Object, default: null },
    loading: { type: Boolean, default: false }, error: { type: String, default: '' }, busy: { type: Boolean, default: false },
    confirmation: { type: Number, default: null }, focusedGameId: { type: Number, default: null } });
const emit = defineEmits(['select', 'page', 'repair', 'reimport', 'cancel', 'sources', 'retry', 'clear-focus', 'event-context']);
const reimportConfirmation = ref(null);
function reimportGame(gameId) {
    if (reimportConfirmation.value !== gameId) { reimportConfirmation.value = gameId; return; }
    reimportConfirmation.value = null;
    emit('reimport', { game_id: gameId, player_id: evidence.value?.player?.nhl_player_id ?? (props.focusedGameId === gameId ? props.data?.focus?.player_id : null) ?? null,
        event_id: selectedEvent.value?.event_id ?? null });
}
const buttonClass = 'rounded border border-sky-300/30 px-2 py-1 text-[10px] text-sky-200 transition-colors duration-150 hover:bg-sky-500/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-40 motion-reduce:transition-none';
const selectedEvent = ref(null);
watch(() => [props.season, props.factType, props.focusedGameId, selectedEvent.value?.event_id], () => { reimportConfirmation.value = null; });
const evidence = ref(null);
const evidenceLoading = ref(false);
const evidenceError = ref('');
const evidenceHeading = ref(null);
const findingsRoot = ref(null);
const rawOpen = ref(false);
const timelineOpen = ref(false);
const showAllIssues = ref(false);
const isolatedExposure = computed(() => props.exposureFocus && !showAllIssues.value);
const disclosureId = useId();
let requestVersion = 0;
const eventNumber = issue => /^Event (\d+)\b/.exec(issue)?.[1] ?? null;
const clock = value => value ? `P${value.period ?? '?'} · ${value.remaining ?? '—'} remaining (${value.elapsed ?? '—'} elapsed)` : 'Clock unavailable';
const person = value => value?.name || (value?.nhl_player_id ? `Player ${value.nhl_player_id}` : 'Unknown player');
const participants = event => Object.entries(event.participants ?? {}).map(([role, player]) => `${role.replaceAll('_', ' ').replace(' player id', '')}: ${person(player)}`).join(' · ');
const manpower = event => event.manpower ? `${evidence.value.game.away} ${event.manpower.away_skaters} vs ${evidence.value.game.home} ${event.manpower.home_skaters} skaters${!event.manpower.away_goalie ? ` · ${evidence.value.game.away} net empty` : ''}${!event.manpower.home_goalie ? ` · ${evidence.value.game.home} net empty` : ''}` : 'Manpower unavailable';
const unitNames = unit => evidence.value?.player ? person(evidence.value.player)
    : (unit.members ?? []).map(person).join(', ') || `Unknown player · ${unit.team ?? 'unknown team'}`;
const repeatedLinks = unit => unit.link_count > 1 || (unit.unit_id != null && unit.unit_strength != null
    && (evidence.value?.units ?? []).filter(other => other.unit_id === unit.unit_id && other.unit_strength === unit.unit_strength).length > 1);
const affectedUnits = computed(() => (evidence.value?.units ?? []).filter(unit => !unit.available
    || unit.strength_agrees === false || unit.event_inside_shift === false || repeatedLinks(unit)));
const boundaryMismatch = computed(() => {
    const second = evidence.value?.event.clock?.seconds_in_game;
    const mismatches = (evidence.value?.units ?? []).filter(unit => unit.strength_agrees === false);
    return second != null && mismatches.length > 0 && mismatches.every(unit => unit.available && unit.unit_type === 'G'
        && unit.unit_strength === 'EV' && ['PP', 'PK'].includes(unit.event_strength_for_team)
        && unit.event_inside_shift === true && unit.comparison_second === second
        && evidence.value.units.some(skater => skater.available && skater.team === unit.team && skater.unit_type !== 'G'
            && skater.strength_agrees === true && skater.unit_strength === unit.event_strength_for_team
            && skater.uses_prior_second && skater.end?.seconds_in_game === second && skater.comparison_second === second - 1));
});
const diagnosisTitle = computed(() => {
    if (!evidence.value) return selectedEvent.value?.issue;
    if (evidence.value.player?.matching_exposure_seconds <= 0) return `${person(evidence.value.player)}: ${evidence.value.player.attempt_strength} attempt has no matching ice-time exposure`;
    if (boundaryMismatch.value) return `Goalie strength classification disagrees at the ${evidence.value.event.type === 'goal' ? 'goal' : 'event'} timestamp`;
    if (affectedUnits.value.some(unit => unit.strength_agrees === false)) return 'Player exposure disagrees with recorded strength';
    if (affectedUnits.value.some(unit => !unit.available)) return 'Linked unit evidence is missing';
    if (affectedUnits.value.some(unit => unit.event_inside_shift === false)) return 'Event falls outside a linked shift';
    if (affectedUnits.value.some(repeatedLinks)) return 'Event is linked repeatedly to the same unit';
    if (!evidence.value.units.length || evidence.value.units.some(unit => unit.strength_agrees == null || unit.event_inside_shift == null)) return 'Unit comparison needs more evidence';
    return 'No current unit disagreement found';
});
const keyTimeline = computed(() => {
    let lastManpower = null;
    return (evidence.value?.timeline ?? []).filter(play => {
        const current = play.manpower ? JSON.stringify(play.manpower) : null;
        const changed = current !== null && lastManpower !== null && current !== lastManpower;
        if (current !== null) lastManpower = current;
        return play.event_id === evidence.value.event.event_id || ['penalty', 'goal'].includes(play.type) || changed;
    });
});
function resetEvidence() {
    requestVersion++; selectedEvent.value = null; evidence.value = null; evidenceLoading.value = false; evidenceError.value = '';
    rawOpen.value = false; timelineOpen.value = false;
}
async function openEvent(game, issue, playerId = null) {
    const eventId = eventNumber(issue);
    if (eventId === null) return;
    const version = ++requestVersion;
    selectedEvent.value = { game_id: game.game_id, event_id: Number(eventId), issue, player_id: playerId };
    rawOpen.value = false; timelineOpen.value = false;
    evidence.value = null; evidenceError.value = ''; evidenceLoading.value = true;
    await nextTick(); evidenceHeading.value?.focus();
    try {
        const response = await axios.get('/admin/nhl-game-imports/facts/event', { params: {
            season: props.season, fact_type: props.factType, game_id: game.game_id, event_id: Number(eventId),
            ...(playerId ? { player_id: playerId } : {}),
        } });
        if (version === requestVersion) evidence.value = response.data;
    } catch (error) {
        if (version === requestVersion) evidenceError.value = error.response?.data?.message ?? 'Unable to load this event’s stored evidence.';
    } finally {
        if (version === requestVersion) evidenceLoading.value = false;
    }
}
async function backToFindings() {
    const identity = selectedEvent.value ? `${selectedEvent.value.game_id}:${selectedEvent.value.event_id}${selectedEvent.value.player_id ? `:${selectedEvent.value.player_id}` : ''}` : null;
    resetEvidence(); await nextTick();
    findingsRoot.value?.querySelector(`[data-event-finding="${identity}"]`)?.focus();
}
watch(() => [props.season, props.factType, props.focusedGameId, props.filter], resetEvidence);
watch(() => JSON.stringify(props.data?.focus?.exposure_scope ?? null), () => { showAllIssues.value = false; resetEvidence(); });
watch([evidence, diagnosisTitle], () => emit('event-context', evidence.value ? {
    title: diagnosisTitle.value, game: evidence.value.game,
    players: evidence.value.player ? [person(evidence.value.player)] : [...new Set(affectedUnits.value.flatMap(unit => (unit.members ?? []).map(person)))],
} : null));
onBeforeUnmount(() => { requestVersion++; emit('event-context', null); });
</script>

<template>
    <section ref="findingsRoot" aria-label="Tier 2 fact findings" class="space-y-3 text-xs">
        <section v-if="selectedEvent" aria-label="Event evidence" class="space-y-3">
            <button type="button" :class="buttonClass" @click="backToFindings">← Back to findings</button>
            <button type="button" data-game-reimport :class="[buttonClass, 'ml-2']" :disabled="busy || evidenceLoading || !evidence" @click="reimportGame(selectedEvent.game_id)">{{ reimportConfirmation === selectedEvent.game_id ? 'Confirm re-import & recheck' : 'Re-import & recheck this game' }}</button>
            <p v-if="reimportConfirmation === selectedEvent.game_id" class="text-[10px] text-amber-200">Run the Full import for this game, then check Tier 1 and Tier 2. Follow progress in Game Repairs while you inspect other findings.<button type="button" :class="[buttonClass, 'ml-2']" @click="reimportConfirmation = null">Cancel re-import</button></p>
            <p v-if="error" role="alert" class="text-red-200">{{ error }}</p>
            <h3 ref="evidenceHeading" tabindex="-1" class="text-sm font-semibold focus:outline-none" :class="headingInDrawer ? 'sr-only' : ''">{{ diagnosisTitle }}</h3>
            <p v-if="evidenceLoading" role="status" class="text-sky-200">Loading event, unit and penalty evidence…</p>
            <p v-if="evidenceError" role="alert" class="text-red-200">{{ evidenceError }} <button type="button" :class="buttonClass" @click="openEvent(selectedEvent, selectedEvent.issue, selectedEvent.player_id)">Retry event</button></p>
            <template v-if="evidence">
                <p class="text-xs font-semibold">{{ evidence.game.away }} @ {{ evidence.game.home }} · {{ evidence.game.date }} · {{ evidence.game.game_id }}</p>
                <section data-event-diagnosis aria-label="Current disagreement" class="space-y-2">
                    <div v-if="evidence.player" data-player-exposure class="space-y-1 text-xs"><strong>{{ person(evidence.player) }}</strong><p>Attempt strength {{ evidence.player.attempt_strength }} · Matching ice-time exposure {{ evidence.player.matching_exposure_seconds }}s</p><p v-if="evidence.player.attempt_strength !== evidence.player.event_strength" class="text-red-200">Shot fact {{ evidence.player.attempt_strength }} · Play-by-play {{ evidence.player.event_strength ?? 'Unknown' }}</p><p class="text-[10px] text-slate-400">Stored exposure: {{ evidence.player.exposure.map(row => `${row.strength} ${row.seconds}s`).join(' · ') || 'No strength exposure rows' }}</p></div>
                    <ul class="space-y-1 text-xs"><li v-for="unit in affectedUnits" :key="unit.unit_shift_id" data-affected-unit>
                        <strong>{{ unitNames(unit) }}</strong><span class="text-slate-400"> · {{ unit.team ?? 'Unknown team' }}</span>
                        <span v-if="unit.strength_agrees === false" class="block text-red-200">Expected {{ unit.event_strength_for_team ?? 'Unknown' }} · Classified {{ unit.unit_strength ?? 'Unknown' }}</span>
                        <span v-if="!unit.available" class="block text-red-200">Linked unit is missing from this game.</span>
                        <span v-if="unit.event_inside_shift === false" class="block text-red-200">Event falls outside this shift.</span>
                        <span v-if="repeatedLinks(unit)" class="block text-red-200">Repeated links to the same unit.</span>
                    </li></ul>
                    <p v-if="boundaryMismatch" data-boundary-explanation class="text-xs text-amber-200">Likely cause: inconsistent handling of the shift-ending timestamp. Skater units use the preceding second; these goalie units use the exact event time.</p>
                    <p v-if="!affectedUnits.length && !evidence.player" class="text-[10px] text-slate-400">The listed unit checks currently agree or lack enough evidence. The original finding is preserved in Raw evidence.</p>
                </section>
                <article class="space-y-1 rounded border border-sky-400/30 bg-sky-500/5 p-3" data-selected-event>
                    <h4 class="font-semibold">Event {{ evidence.event.event_id }} · {{ evidence.event.team ?? 'Unknown team' }} · {{ evidence.event.type }}</h4>
                    <p>{{ clock(evidence.event.clock) }}</p>
                    <p>{{ participants(evidence.event) }}</p>
                    <p>Recorded strength {{ evidence.event.strength ?? '—' }} · {{ manpower(evidence.event) }}</p>
                    <p v-if="evidence.event.penalty_state" class="text-[10px] text-slate-400">Penalty timeline: {{ evidence.event.penalty_state.teams?.[evidence.event.team_id] ?? '—' }}<span v-if="evidence.event.penalty_state.quality !== 'pass'" class="text-amber-200"> · Evidence needs review</span></p>
                    <p v-if="evidence.event.withdrawn_at" class="text-amber-200">Withdrawn event · {{ evidence.event.withdrawn_at }}</p>
                </article>
                <section aria-label="Key event context" class="space-y-1">
                    <h4 class="font-semibold">Relevant penalties & strength changes</h4>
                    <p v-if="!keyTimeline.length" class="text-[10px] text-slate-400">No relevant surrounding plays are stored.</p>
                    <ol class="divide-y divide-slate-700 text-[10px]"><li v-for="play in keyTimeline" :key="play.event_id" data-key-event class="py-1.5">
                        <p>{{ clock(play.clock) }} · <strong>{{ play.team ?? '—' }} {{ play.type.replaceAll('-', ' ') }}</strong></p>
                        <p>{{ participants(play) }}<span v-if="play.type === 'penalty'"> · {{ play.description }} · {{ play.duration_minutes ?? '—' }} min</span></p>
                        <p v-if="play.type !== 'penalty'" class="text-slate-400">{{ manpower(play) }}</p>
                        <p v-if="play.nominal_penalty_end" class="text-slate-400">Scheduled expiry (calculated): {{ clock(play.nominal_penalty_end) }}</p>
                    </li></ol>
                    <p class="text-[9px] text-slate-500">Scheduled expiry is not a confirmed penalty end.</p>
                </section>
                <button type="button" :class="[buttonClass, 'flex w-full items-center justify-between']" :aria-expanded="rawOpen" :aria-controls="`${disclosureId}-raw`" @click="rawOpen = !rawOpen">Raw evidence<svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="h-3 w-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="rawOpen ? 'rotate-180' : ''"><path d="m5 7 5 5 5-5" /></svg></button>
                <div :id="`${disclosureId}-raw`" data-raw-evidence :aria-hidden="!rawOpen" :inert="!rawOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="rawOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 space-y-3 overflow-hidden">
                <p data-saved-event-finding class="text-[10px] text-slate-400">Saved finding: {{ selectedEvent.issue }}</p>
                <p class="text-[9px] text-slate-400">Current stored evidence · {{ evidence.read_at }}. The saved finding may predate source corrections.</p>
                <p class="text-[10px] text-slate-400">NHL situation code {{ evidence.event.situation_code ?? '—' }} · Event order {{ evidence.event.sort_order ?? '—' }}</p>
                <div v-if="evidence.player" class="space-y-1 text-[10px]"><strong>{{ person(evidence.player) }} · raw shifts at this event</strong><p v-for="(shift, index) in evidence.player.shifts" :key="index">{{ clock(shift.start) }} → {{ clock(shift.end) }}</p><p v-if="!evidence.player.shifts.length" class="text-amber-200">No matching raw shift stored for this player.</p></div>
                <h4 class="font-semibold">Linked units</h4>
                <p v-if="!evidence.units.length" class="text-amber-200">No unit links are stored for this event.</p>
                <article v-for="unit in evidence.units" :key="unit.unit_shift_id" :data-event-unit="unit.unit_shift_id" class="space-y-1 border-l-2 pl-3" :class="unit.strength_agrees === false ? 'border-red-400' : 'border-slate-600'">
                    <h5 class="font-semibold">{{ unit.team ?? 'Unknown team' }} · Unit {{ unit.unit_id ?? '—' }} · Shift {{ unit.unit_shift_id }}</h5>
                    <p v-if="!unit.available" class="text-red-200">Linked unit is missing from this game.</p>
                    <template v-else>
                        <p :class="unit.strength_agrees === false ? 'text-red-200' : 'text-slate-200'">Event from {{ unit.team }}’s perspective: {{ unit.event_strength_for_team ?? 'Unknown' }} · Unit exposure: {{ unit.unit_strength ?? 'Unknown' }}<strong v-if="unit.strength_agrees === false"> · Disagrees</strong><span v-else-if="unit.strength_agrees"> · Agrees now</span></p>
                        <p class="text-[10px]">Start {{ clock(unit.start) }}<br />End {{ clock(unit.end) }}</p>
                        <p class="text-[10px]">{{ unit.duration_seconds }}s duration · {{ unit.event_offset_seconds ?? '—' }}s from shift start · Unit type {{ unit.unit_type }}</p>
                        <p v-if="unit.event_inside_shift === false" class="text-red-200">Event clock falls outside this unit’s shift.</p>
                        <p v-else-if="unit.event_inside_shift === null" class="text-amber-200">Event timing is unavailable; interval overlap cannot be checked.</p>
                        <p v-if="unit.uses_prior_second" class="text-[10px] text-amber-200">Event is exactly at shift end. The checker uses the preceding second ({{ unit.comparison_second }} game seconds) for unit strength.</p>
                        <p v-for="interval in unit.strength_intervals ?? []" :key="interval.unit_shift_id" class="text-[10px] text-slate-400">Goalie exposure uses team {{ interval.strength }} shift {{ interval.unit_shift_id }}: {{ clock(interval.start) }} → {{ clock(interval.end) }}</p>
                        <ul class="space-y-1 text-[10px]"><li v-for="member in unit.members" :key="member.nhl_player_id"><strong>{{ person(member) }}</strong> · NHL {{ member.nhl_player_id }}<span v-for="(shift, index) in member.shifts" :key="index" class="block text-slate-400">Raw shift: {{ clock(shift.start) }} → {{ clock(shift.end) }}</span><span v-if="!member.shifts.length" class="block text-amber-200">No matching raw shift stored.</span></li></ul>
                    </template>
                    <p v-if="unit.link_count > 1" class="text-red-200">{{ unit.link_count }} links attach this event to the same unit shift.</p>
                </article>
                </div></div>
                <button type="button" :class="[buttonClass, 'flex w-full items-center justify-between']" :aria-expanded="timelineOpen" :aria-controls="`${disclosureId}-timeline`" @click="timelineOpen = !timelineOpen">All surrounding plays ({{ evidence.timeline.length }})<svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="h-3 w-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="timelineOpen ? 'rotate-180' : ''"><path d="m5 7 5 5 5-5" /></svg></button>
                <div :id="`${disclosureId}-timeline`" data-full-timeline :aria-hidden="!timelineOpen" :inert="!timelineOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="timelineOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 space-y-2 overflow-hidden">
                <p class="text-[10px] text-slate-400">Includes the shift interval, two minutes around it, and earlier penalties whose scheduled duration reaches that interval. Scheduled expiry is calculated, not a confirmed penalty end; goals, coincidental penalties and misconducts can change manpower.</p>
                <p v-if="!evidence.timeline.length" class="text-amber-200">No surrounding plays are stored.</p>
                <ol class="divide-y divide-slate-700 text-[10px]"><li v-for="play in evidence.timeline" :key="play.event_id" class="space-y-1 py-2" :class="play.event_id === evidence.event.event_id ? 'text-sky-200' : ''" :data-timeline-event="play.event_id">
                    <p class="font-semibold">{{ clock(play.clock) }} · {{ play.team ?? '—' }} · {{ play.type }} · Event {{ play.event_id }}</p>
                    <p>{{ play.description }}<span v-if="play.type === 'penalty'"> · {{ play.penalty_type ?? 'Penalty type unavailable' }} · {{ play.duration_minutes ?? '—' }} min</span></p>
                    <p>{{ participants(play) }}</p><p>{{ manpower(play) }} · Recorded strength {{ play.strength ?? '—' }} · Order {{ play.sort_order ?? '—' }}</p>
                    <p v-if="play.nominal_penalty_end">Scheduled expiry (calculated): {{ clock(play.nominal_penalty_end) }}</p>
                </li></ol>
                </div></div>
            </template>
        </section>
        <template v-else>
        <div v-if="exposureFocus" class="flex items-center justify-between gap-2 text-[10px]"><strong>{{ isolatedExposure ? 'Selected player exposure findings' : 'All game issues · includes other players' }}</strong><button type="button" data-game-issue-toggle :class="buttonClass" @click="showAllIssues = !showAllIssues">{{ isolatedExposure ? 'Show all game issues' : 'Back to selected player findings' }}</button></div>
        <p v-else>{{ name }} · saved game facts compared with their stored source evidence.</p>
        <p v-if="!isolatedExposure" class="text-[10px] text-slate-400">Repairs rebuild the affected game’s derived facts. Tier 1 prerequisites must be repaired first. Pregame context and prediction runs are separate.</p>
        <div v-if="!isolatedExposure" class="flex flex-wrap gap-2">
            <label class="text-[10px]">Season<select aria-label="Fact season" :value="season" :disabled="busy" class="ml-2 rounded border-slate-700 bg-[#101820] py-1 text-[10px]" @change="emit('select', { season: $event.target.value })"><option v-for="value in [...seasons].sort().reverse()" :key="value" :value="value">{{ value.slice(0, 4) }}–{{ value.slice(6) }}</option></select></label>
            <label class="text-[10px]">Show<select aria-label="Fact findings filter" :value="filter" :disabled="busy" class="ml-2 rounded border-slate-700 bg-[#101820] py-1 text-[10px]" @change="emit('select', { filter: $event.target.value })"><option value="issues">Issues and unchecked</option><option value="quality">Quality failures</option><option value="missing">Missing</option><option value="partial">Partial</option><option value="unchecked">Unchecked</option><option value="all">All checked games</option></select></label>
        </div>
        <div v-if="focusedGameId" data-fact-focus class="flex items-center justify-between gap-2 rounded border border-sky-300/40 px-2 py-1 text-[10px] text-sky-200"><span>Game {{ focusedGameId }}</span><button type="button" class="underline" @click="emit('clear-focus')">All games</button></div>
        <p v-if="loading && !data" role="status" class="text-sky-200">Loading saved fact findings…</p>
        <div v-if="error" role="alert" class="text-red-300">{{ error }} <button type="button" :class="buttonClass" :disabled="loading || busy" @click="emit('retry')">Retry</button></div>
        <template v-if="data">
            <section v-if="isolatedExposure" data-exposure-findings class="space-y-3">
                <p v-if="!data.focus?.affected_players?.length" class="text-[10px] text-slate-400">No currently unmatched attempts fit the selected player, event and strength. The saved blocker may predate a correction; other game issues are available separately.</p>
                <article v-for="player in data.focus?.affected_players ?? []" :key="player.nhl_player_id" class="space-y-1 border-b border-slate-700 pb-2"><h4 class="font-semibold">{{ person(player) }}</h4><p v-for="attempt in player.attempts ?? []" :key="attempt.fact_id" class="text-[10px]"><button v-if="attempt.event_id != null" type="button" :data-event-finding="`${focusedGameId}:${attempt.event_id}:${player.nhl_player_id}`" class="text-left text-sky-200 underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openEvent({ game_id: focusedGameId }, `Event ${attempt.event_id}: ${person(player)} has a ${attempt.strength} attempt without matching exposure.`, player.nhl_player_id)">Event {{ attempt.event_id }} · {{ clock(attempt.clock) }} · {{ attempt.strength }} attempt, no matching positive exposure · Inspect player →</button><span v-else>Attempt has no NHL event identity · {{ clock(attempt.clock) }}</span></p></article>
            </section>
            <p v-if="!isolatedExposure" class="text-[10px] text-slate-400">{{ data.total }} matching games · {{ data.summary?.assessed ?? '—' }} / {{ data.summary?.total ?? '—' }} checked</p>
            <article v-for="game in data.games" :key="game.game_id" :data-fact-game="game.game_id" :data-focused-game="game.game_id === focusedGameId || undefined" class="space-y-1.5 border-b border-slate-700 py-2" :class="game.game_id === focusedGameId ? 'border-sky-300/60 ring-1 ring-inset ring-sky-400/40' : ''">
                <h4 class="font-semibold">{{ game.date }} · {{ game.away }} @ {{ game.home }} · {{ game.game_id }}</h4>
                <button type="button" data-game-reimport :class="buttonClass" :disabled="busy" @click="reimportGame(game.game_id)">{{ reimportConfirmation === game.game_id ? 'Confirm re-import & recheck' : 'Re-import & recheck this game' }}</button>
                <p v-if="reimportConfirmation === game.game_id" class="text-[10px] text-amber-200">Full import and fresh source/fact checks for this game. Progress stays in Game Repairs.<button type="button" :class="[buttonClass, 'ml-2']" @click="reimportConfirmation = null">Cancel re-import</button></p>
                <template v-if="!isolatedExposure">
                <p class="text-[10px] text-slate-400">Records {{ game.coverage }} · Quality {{ game.quality }} · {{ game.records }} rows</p>
                <p class="text-[9px] text-slate-500">Checked {{ game.checked_at }}</p>
                <div v-for="issue in game.issues" :key="issue" class="text-[10px] text-red-200"><button v-if="eventNumber(issue) !== null" type="button" :data-event-finding="`${game.game_id}:${eventNumber(issue)}`" class="text-left underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openEvent(game, issue)">{{ issue }} <span class="text-sky-200">Inspect event →</span></button><p v-else>{{ issue }}</p></div>
                <div v-for="issue in game.unchecked" :key="issue" class="text-[10px] text-amber-200"><button v-if="eventNumber(issue) !== null" type="button" :data-event-finding="`${game.game_id}:${eventNumber(issue)}`" class="text-left underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openEvent(game, issue)">{{ issue }} · Inspect event →</button><p v-else>{{ issue }}</p></div>
                </template>
                <button v-for="source in game.prerequisites ?? []" :key="`${source.dataset}:${source.game_id}`" type="button" data-fact-prerequisite class="block w-full text-left text-[10px] text-sky-200 underline decoration-dotted underline-offset-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="emit('sources', source)">Tier 1 · {{ source.dataset }} · {{ source.game_id }} · {{ source.detail }}</button>
                <p v-if="!isolatedExposure && game.issue_count > game.issues.length" class="text-[10px] text-slate-400">Showing the first {{ game.issues.length }} of {{ game.issue_count }} discrepancies.</p>
                <p v-if="game.repair" class="text-[10px] text-sky-200">Repair {{ game.repair.status }}<span v-if="game.repair.message" class="block">{{ game.repair.message }}</span><span v-if="game.repair.error" class="block text-red-300">{{ game.repair.error }}</span></p>
                <template v-if="game.blocked"><p class="text-[10px] text-amber-200">Fix the listed Tier 1 prerequisites, then this game can be rebuilt and verified.</p><button v-if="!game.prerequisites?.length" type="button" :class="buttonClass" @click="emit('sources', { tier: 1, dataset: '', game_id: game.game_id })">Inspect Tier 1 sources</button></template>
                <template v-else-if="game.repairable">
                    <button type="button" :class="buttonClass" :disabled="busy || ['queued', 'running'].includes(game.repair?.status)" @click="emit('repair', game)">{{ confirmation === game.game_id ? 'Confirm game fact rebuild' : 'Rebuild this game’s facts' }}</button>
                    <template v-if="confirmation === game.game_id"><button type="button" :class="[buttonClass, 'ml-2']" :disabled="busy" @click="emit('cancel')">Cancel</button><p class="text-[10px] text-amber-200">Rebuild only this game through the existing fact/on-ice processing pathway, then recheck. Other games remain unchanged.</p></template>
                </template>
                <p v-else-if="game.quality !== 'pass'" class="text-[10px] text-amber-200">Review the unavailable evidence above. A rebuild cannot certify ambiguous source evidence.</p>
            </article>
            <p v-if="!data.games.length" class="text-slate-400">{{ focusedGameId ? `No saved finding matches game ${focusedGameId} and this filter. Play the dataset checker to assess it.` : 'No checked games match this filter. Play starts or resumes checking.' }}</p>
            <div v-if="!isolatedExposure" class="flex items-center justify-end gap-2 text-[10px]"><span>Page {{ data.page }} / {{ data.last_page }}</span><button type="button" :class="buttonClass" :disabled="busy || loading || data.page <= 1" @click="emit('page', data.page - 1)">Previous</button><button type="button" :class="buttonClass" :disabled="busy || loading || data.page >= data.last_page" @click="emit('page', data.page + 1)">Next</button></div>
        </template>
        </template>
    </section>
</template>
