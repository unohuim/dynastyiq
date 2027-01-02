<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import GameSectionState from './GameSectionState.vue';
import GameLiveDetails from './GameLiveDetails.vue';
import PlayerFactorDetails from './PlayerFactorDetails.vue';
import GamePlayerContext from './GamePlayerContext.vue';
import { applyGamePanel, preparationObservation } from './game-panels';
const LineupTeam = defineAsyncComponent(() => import('./LineupTeam.vue'));
const GameCard = defineAsyncComponent(() => import('./GameCard.vue'));
import { useLiveGameFeed } from '../../layouts/live-game-feed';
import { scoreboardStatus } from '../../layouts/scoreboard';

const props = defineProps({ game: { type: Object, required: true }, canManageLineups: { type: Boolean, default: false }, detailsUrl: { type: String, default: null } });
function mergePregame(base, value) {
  let result = base ?? { away: {}, home: {} };
  for (const section of ['matchup', 'lineups', 'meetings', 'factors']) result = applyGamePanel(result, section, value);
  return result;
}
const game = ref({ ...props.game, pregame: props.game.pregame ?? mergePregame(null, props.game) });
watch(() => props.game, value => {
  if (Number(game.value.nhl_game_id) !== Number(value.nhl_game_id)) { game.value = { ...value, pregame: value.pregame ?? mergePregame(null, value) }; return; }
  if (game.value.mode !== 'preview' && value.mode === 'preview') return;
  game.value = { ...game.value, ...value, pregame: value.pregame ?? mergePregame(game.value.pregame, value), away: { ...game.value.away, ...value.away }, home: { ...game.value.home, ...value.home } };
});
const busy = ref(false);
const mode = computed(() => game.value.mode ?? 'preview');
const sides = ['away', 'home'];
const title = computed(() => `${game.value.away.team_abbrev ?? 'Away'} at ${game.value.home.team_abbrev ?? 'Home'} · ${mode.value === 'recap' ? 'Recap' : mode.value === 'live' ? 'Live' : 'Preview'}`);
const status = computed(() => mode.value === 'live' ? scoreboardStatus(game.value) : game.value.status);
const pregameSections = [['matchup', 'Matchup'], ['lineups', 'Lineups'], ['meetings', 'Head-to-head'], ['factors', 'Factors']];
const sections = computed(() => mode.value === 'preview' ? pregameSections : [['summary', 'Game stats'], ['goals', 'Scoring'], ['boxscore', 'Boxscore'], ['play_by_play', 'Play-by-play']]);
const liveTabs = [['summary', 'Summary'], ['boxscore', 'Boxscore'], ['play_by_play', 'Play-by-play'], ['shot_map', 'Game map'], ['game_flow', 'Game flow']];
const availableTabs = computed(() => [...pregameSections, ...(mode.value === 'preview' ? [] : liveTabs)]);
const activeTab = ref(mode.value === 'preview' ? 'matchup' : 'summary');
const previewTab = activeTab;
const showingPregame = computed(() => pregameSections.some(([id]) => id === activeTab.value));
const trendWindow = ref('last_10');
const savedViewObservation = ref(null);
const pregameGame = computed(() => ({ ...game.value, ...game.value.pregame,
  away: { ...game.value.away, ...game.value.pregame?.away }, home: { ...game.value.home, ...game.value.pregame?.home } }));
const tabId = name => `${pregameSections.some(([id]) => id === name) ? 'preview-tab' : 'tab'}-${name}`;
function selectPreviewTab(name, focus = false) {
  if (!availableTabs.value.some(([id]) => id === name)) return;
  activeTab.value = name;
  cancelPanels();
  if (showingPregame.value && (!panelReady(name) || (name === 'matchup' && pregameGame.value.matchup_expected_pending))) void loadPanel(name);
  if (!showingPregame.value) for (const [section] of sections.value) if (!panelReady(section)) void loadPanel(section);
  if (focus) void nextTick(() => document.getElementById(tabId(name))?.focus());
}
function navigatePreviewTabs(event) {
  const tabs = availableTabs.value;
  const index = tabs.findIndex(([name]) => name === activeTab.value);
  const next = event.key === 'ArrowRight' ? (index + 1) % tabs.length
    : event.key === 'ArrowLeft' ? (index + tabs.length - 1) % tabs.length
      : event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : null;
  if (next === null) return;
  event.preventDefault();
  selectPreviewTab(tabs[next][0], true);
}
function selectLiveTab(name) { selectPreviewTab(name, true); }
const clockLabel = computed(() => {
  if (mode.value !== 'live') return status.value;
  if (game.value.in_intermission) return status.value;
  return game.value.period_type === 'SO' ? 'Shootout' : game.value.time_remaining ?? 'Live';
});
const periodHeading = computed(() => {
  if (mode.value !== 'live') return 'Game';
  const period = Number(game.value.period_number);
  if (game.value.period_type === 'SO') return 'Shootout';
  return period > 3 ? `${period === 4 ? '' : period - 3}Overtime` : ['1st period', '2nd period', '3rd period'][period - 1] ?? 'In progress';
});
const detailStates = computed(() => Object.fromEntries(sections.value.map(([name]) => [name, panelState(name)])));
const panels = reactive({});
const panelRequests = new Map();
const panelTimers = new Map();
const requestTimeouts = new Set();
let panelGeneration = 0;
const panelState = (name) => panels[name] ?? { status: props.detailsUrl ? 'loading' : 'ready' };
const panelReady = (name) => panelState(name).status === 'ready';
function cancelPanels() {
  savedViewObservation.value = null;
  panelGeneration++;
  panelRequests.forEach(controller => controller.abort());
  panelRequests.clear();
  panelTimers.forEach(window.clearTimeout);
  panelTimers.clear();
  requestTimeouts.forEach(window.clearTimeout);
  requestTimeouts.clear();
}
async function loadPanel(name, attempt = 0, observeOnly = false, refreshSaved = false) {
  if (!props.detailsUrl || disposed) return;
  const generation = panelGeneration;
  const requestMode = mode.value;
  const requestId = game.value.nhl_game_id;
  const retainFactors = name === 'factors' && panelReady(name);
  panelRequests.get(name)?.abort();
  window.clearTimeout(panelTimers.get(name));
  panels[name] = { status: panelReady(name) ? 'ready' : 'loading' };
  const controller = new AbortController();
  panelRequests.set(name, controller);
  const timeout = window.setTimeout(() => controller.abort(), 10000);
  requestTimeouts.add(timeout);
  try {
    const url = new URL(props.detailsUrl, window.location.origin);
    url.searchParams.set('section', name);
    if (name === 'factors') {
      if (observeOnly) url.searchParams.set('observe', '1');
      if (refreshSaved && !observeOnly) url.searchParams.set('refresh_saved', '1');
      if (attempt === 0) savedViewObservation.value = null;
    }
    if (['matchup', 'factors', 'lineups'].includes(name) && game.value.prediction?.revision_id)
      url.searchParams.set('prediction_revision_id', game.value.prediction.revision_id);
    const response = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store', signal: controller.signal });
    if (disposed || generation !== panelGeneration || panelRequests.get(name) !== controller) return;
    if (response.status === 202) {
      if (attempt >= 59) throw new Error('This section is taking longer than expected.');
      panelTimers.set(name, window.setTimeout(() => { panelTimers.delete(name); void loadPanel(name, attempt + 1, name === 'factors'); }, 2000));
      return;
    }
    if (!response.ok) throw new Error('Unable to load this section.');
    const payload = await response.json();
    if (disposed || generation !== panelGeneration || requestId !== game.value.nhl_game_id
      || mode.value !== requestMode || panelRequests.get(name) !== controller) return;
    if (payload.mode !== mode.value || payload.section !== name || Number(payload.nhl_game_id) !== Number(requestId))
      throw new Error('This section changed while loading. Please retry.');
    if (pregameSections.some(([id]) => id === name)) {
      game.value = { ...game.value, pregame: applyGamePanel(game.value.pregame ?? { away: {}, home: {} }, name, payload.data) };
    } else {
      game.value = applyGamePanel(game.value, name, payload.data);
    }
    panels[name] = { status: 'ready' };
    if (name === 'factors') {
      const observation = preparationObservation(payload.data.player_context_preparation, attempt, !!payload.data.pregame_snapshot?.frozen);
      savedViewObservation.value = observation.message;
      if (observation.pending && previewTab.value === 'factors')
        panelTimers.set(name, window.setTimeout(() => { panelTimers.delete(name); void loadPanel(name, attempt + 1, true); }, 2000));
    }
    if (name === 'matchup' && payload.data.matchup_expected_pending && attempt < 30 && previewTab.value === 'matchup')
      panelTimers.set(name, window.setTimeout(() => { panelTimers.delete(name); void loadPanel(name, attempt + 1); }, 2000));
  } catch (error) {
    if (!disposed && generation === panelGeneration && panelRequests.get(name) === controller) {
      const message = error?.name === 'AbortError' ? 'This section timed out.' : error.message;
      if (retainFactors) {
        panels[name] = { status: 'ready' };
        savedViewObservation.value = `${message} Previously loaded details are retained. Check the saved view again for its latest status.`;
      } else panels[name] = { status: 'error', message };
    }
  } finally {
    window.clearTimeout(timeout);
    requestTimeouts.delete(timeout);
    if (panelRequests.get(name) === controller) panelRequests.delete(name);
  }
}
function loadPanels() {
  cancelPanels();
  if (mode.value === 'preview') {
    if (props.detailsUrl) for (const [name] of pregameSections) if (!panels[name]) panels[name] = { status: 'loading' };
    void loadPanel(previewTab.value);
    return;
  }
  for (const [name] of sections.value) void loadPanel(name);
  if (showingPregame.value) void loadPanel(activeTab.value);
}
const toi = value => { const seconds = Math.round(Number(value)); return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`; };
const number = (value, digits = 2) => value == null || !Number.isFinite(Number(value)) ? '—' : Number(value).toFixed(digits);
const probability = (side) => game.value.prediction?.probabilities?.[side] == null ? '—' : `${number(game.value.prediction.probabilities[side] * 100, 1)}%`;
const analysis = computed(() => pregameGame.value.preview_analysis ?? { teams: {}, insights: [] });
const analysisTime = value => value ? new Date(/(?:Z|[+-]\d\d:\d\d)$/.test(value) ? value : `${value.replace(' ', 'T')}Z`).toLocaleString() : '—';
const insightValue = (value, percentage) => value == null ? '—' : `${number(value)}${percentage ? '%' : ''}`;
const matchupRows = [['record', 'Season record'], ['l10_record', 'Last 10 Games'], ['l5_record', 'Last 5 Games'],
  ['h2h_record', 'Head-to-head · Last 10'],
  ['gf_gp', 'GF/GP'], ['ga_gp', 'GA/GP'], ['xgf_gp', 'xGF/GP'], ['xga_gp', 'xGA/GP'],
  ['pp_pct', 'PP%'], ['pk_pct', 'PK%'], ['pp_opps_gp', 'PP opportunities/GP'], ['pp_opps_allowed_gp', 'PP opportunities allowed/GP']];
const drivers = computed(() => pregameGame.value.prediction_drivers);
const driverRows = [
  ['l5_used', 'Last 5 wins used'], ['ev_form_change_pct', 'EV attempts · Recent form'],
  ['ev_goals_before_form', 'EV goals · Before recent form'], ['ev_goals', 'Projected EV goals'],
  ['pp_offense_l20', 'Lineup PP goals/GP · Last 20'], ['pp_allowed_l5', 'PP goals allowed/GP · Last 5'],
  ['pp_source', 'PP estimate based on'], ['pp_goals', 'Projected PP goals'],
  ['sog', 'Projected SOG'], ['total_goals', 'Projected goals'],
];
const signedPercent = value => value == null ? '—' : `${Number(value) > 0 ? '+' : ''}${number(value, 1)}%`;
const driverValue = (team, key) => key === 'l5_used'
  ? team?.l5_wins != null && team?.l5_games > 0 ? `${team.l5_wins}/${team.l5_games}` : '—'
  : key === 'pp_source' ? team?.pp_source ?? '—'
    : key === 'ev_form_change_pct' ? signedPercent(team?.[key]) : number(team?.[key]);
const scoringKeys = ['gf_gp', 'ga_gp', 'xgf_gp', 'xga_gp'];
const normLabel = trend => trend?.norm_period === 'season_to_date' ? 'This season' : 'Last season';
const scoringChange = (form, key) => scoringKeys.includes(key) ? form?.scoring_trend?.[key]?.change_pct : null;
const venueRecordWindows = { record: 'season_to_date', l10_record: 'last_10', l5_record: 'last_5' };
const matchupValue = (form, key) => scoringKeys.includes(key) && form?.scoring_trend
  ? number(form.scoring_trend[key]?.value)
  : key.endsWith('record') ? record(form, key === 'record' ? '' : key.replace('record', ''))
  : form?.[key] == null ? '—' : `${number(form[key])}${key.endsWith('_pct') ? '%' : ''}`;
const record = (form, prefix = '') => form && Number(form[`${prefix}gp`]) > 0 ? `${form[`${prefix}wins`]}–${form[`${prefix}losses`]}–${form[`${prefix}otl`]}` : '—';
const dateTime = computed(() => game.value.start_time_utc ? new Intl.DateTimeFormat(undefined, {
  weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
}).format(new Date(game.value.start_time_utc)) : game.value.game_date ?? '');
const shortDate = (date) => new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', year: 'numeric' }).format(new Date(`${date}T12:00:00`));
const playerStat = (player) => player.position === 'G' ? `${player.saves ?? '—'} SV · ${player.goals_against ?? '—'} GA` : `${player.goals ?? '—'} G · ${player.assists ?? '—'} A`;
let request;
let disposed = false;
function refresh() {
  if (disposed || busy.value) return;
  busy.value = true;
  router.reload({ only: ['game'], preserveScroll: true,
    onCancelToken: (token) => { request = token; },
    onFinish: () => { busy.value = false; request = null; loadPanels(); },
  });
}
useLiveGameFeed({
  gameId: () => Number(game.value.nhl_game_id), full: true, active: () => mode.value !== 'recap',
  update(snapshot, detail) {
    if (snapshot.game.mode === 'preview') {
      game.value = { ...game.value, game_state: snapshot.game.game_state, status: snapshot.game.status };
    } else if (detail) {
      game.value = { ...snapshot.game, pregame: game.value.pregame };
      cancelPanels();
      for (const [name] of sections.value) panels[name] = { status: 'ready' };
      if (showingPregame.value && !game.value.pregame?.pregame_snapshot?.frozen) void loadPanel(activeTab.value);
    }
    else {
      game.value = { ...game.value, ...snapshot.game,
        away: { ...game.value.away, ...snapshot.game.away }, home: { ...game.value.home, ...snapshot.game.home } };
    }
  },
});
watch(mode, () => { loadPanels(); }, { flush: 'sync' });
watch(() => props.game.nhl_game_id, () => {
  activeTab.value = mode.value === 'preview' ? 'matchup' : 'summary';
  trendWindow.value = 'last_10';
  for (const name of Object.keys(panels)) delete panels[name];
  loadPanels();
});
onMounted(() => { loadPanels(); });
onBeforeUnmount(() => { disposed = true; cancelPanels(); request?.cancel(); });
</script>

<template>
  <Head :title="title" />
  <main class="min-h-screen bg-[#08141E] text-[#E7EEF6]" :class="mode !== 'preview' ? 'lg:h-full lg:min-h-0' : ''">
    <div class="mx-auto max-w-[1536px] px-3 py-3 sm:px-4 sm:py-2" :class="mode !== 'preview' ? 'lg:flex lg:h-full lg:min-h-0 lg:flex-col' : ''">
      <div class="mb-1 flex shrink-0 items-center justify-between gap-3 text-xs">
        <Link :href="game.game_date ? `/games?date=${game.game_date}` : '/games'" class="rounded text-[#91A8BA] transition-colors duration-150 hover:text-white focus-visible:ring-2 focus-visible:ring-sky-400 motion-reduce:transition-none">‹ All games</Link>
        <span role="status" class="text-[#91A8BA]">{{ busy ? 'Updating…' : dateTime }}</span>
      </div>
      <p v-if="game.live_data_unavailable" role="status" class="rounded-xl border border-[#29404F] bg-[#0D1D29] p-6 text-sm text-[#B6C7D5]">Live NHL data is temporarily unavailable. This page will retry automatically.</p>
        <header v-if="!game.live_data_unavailable" class="shrink-0 overflow-hidden rounded-xl border border-[#29404F] bg-[#0D1D29]">
          <div class="flex items-center justify-between gap-3 border-b border-[#29404F] bg-[#0B1924] px-4 py-1.5 sm:px-5">
            <h1 class="inline-flex shrink-0 items-center gap-2 text-xs font-semibold uppercase tracking-[0.12em] text-[#B8D5EA] sm:text-xs"><i v-if="mode === 'live'" aria-hidden="true" class="size-3 rounded-full bg-rose-500" />{{ mode === 'recap' ? 'Game recap' : mode === 'live' ? 'Live game' : 'Game preview' }}</h1>
            <span class="inline-flex items-center gap-1.5 text-[10px] font-semibold" :class="mode === 'live' ? 'text-emerald-400' : 'text-[#91A8BA]'"><i v-if="mode === 'live'" aria-hidden="true" class="size-1.5 rounded-full bg-emerald-400" />{{ mode === 'live' ? status : game.status }}<span class="hidden font-normal text-[#A6B9C9] md:inline">｜ {{ game.venue }} · {{ dateTime }}</span></span>
          </div>
          <div class="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-2 px-3 py-3 sm:gap-5 sm:px-8 sm:py-1 lg:px-20">
            <template v-for="(side, index) in sides" :key="side">
              <div v-if="index === 1" class="max-w-24 text-center sm:max-w-none">
                <div class="rounded-xl border border-[#29404F] bg-[#0A1823] px-2 py-2.5 sm:min-w-36 sm:px-5 sm:py-2">
                  <p v-if="mode !== 'preview'" class="text-[9px] uppercase text-[#B8D5EA] sm:text-xs">{{ periodHeading }}</p>
                  <p class="font-mono text-[13px] font-bold tabular-nums sm:mt-1 sm:text-2xl" :class="mode === 'live' ? 'text-emerald-400' : 'text-[#B8D5EA]'">{{ mode === 'preview' ? 'VS' : clockLabel }}</p>
                </div>
              </div>
              <div class="flex min-w-0 items-center justify-center gap-2 sm:gap-5" :class="side === 'home' ? 'flex-row-reverse' : ''">
                <div class="flex min-w-0 flex-col items-center gap-1.5 text-center sm:gap-3" :class="side === 'home' ? 'sm:flex-row-reverse sm:text-right' : 'sm:flex-row sm:text-left'">
                  <img v-if="game[side].team_logo" :src="game[side].team_logo" alt="" class="size-10 shrink-0 object-contain sm:size-16 lg:size-16" />
                  <div class="min-w-0"><p class="hidden truncate text-base font-bold sm:block lg:text-lg">{{ game[side].team_name ?? game[side].team_abbrev }}</p><p class="font-semibold tracking-wide sm:mt-1 sm:text-xs sm:text-[#91A8BA]">{{ game[side].team_abbrev ?? '—' }}</p><p v-if="mode !== 'preview'" class="mt-1 whitespace-nowrap font-mono text-[10px] text-[#91A8BA]">SOG {{ game[side].sog ?? '—' }}</p></div>
                </div>
                <p v-if="mode !== 'preview'" class="shrink-0 font-mono text-[38px] font-bold leading-none tabular-nums sm:text-5xl lg:text-[56px]">{{ game[side].score ?? '—' }}</p>
                <div v-else class="min-w-0 text-center"><p class="font-mono text-lg font-semibold tabular-nums text-sky-300 sm:text-3xl">{{ probability(side) }}</p><p class="mt-1 text-[8px] uppercase tracking-wider text-[#91A8BA] sm:text-[9px]">Win probability</p></div>
              </div>
            </template>
          </div>
          <div v-if="mode === 'preview'" class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 border-t border-[#29404F] px-3 py-2.5 text-[10px] text-[#91A8BA] sm:text-xs">
            <span>{{ dateTime }}</span><span v-if="game.venue">· {{ game.venue }}</span>
            <span v-if="mode === 'preview' && !game.prediction">· Prediction not yet available</span>
            <template v-if="mode === 'preview' && game.prediction?.score"><span class="font-mono text-sky-300">Projected score {{ number(game.prediction.score.away) }} – {{ number(game.prediction.score.home) }}</span><span v-if="game.prediction?.total_goals != null" class="font-mono">Total goals {{ number(game.prediction.total_goals) }}</span></template>
          </div>
        </header>
        <div role="tablist" aria-label="Game sections" class="my-3 flex shrink-0 gap-4 overflow-x-auto border-b border-[#29404F] text-xs font-semibold sm:text-sm" @keydown="navigatePreviewTabs">
          <button v-for="[id, label] in availableTabs" :id="tabId(id)" :key="id" type="button" role="tab" :aria-selected="activeTab === id" :aria-controls="pregameSections.some(([key]) => key === id) ? `preview-panel-${id}` : `panel-${id === 'shot_map' ? 'summary' : id}`" :tabindex="activeTab === id ? 0 : -1" class="min-h-9 shrink-0 border-b-2 pb-2 transition-colors duration-200 focus-visible:ring-2 focus-visible:ring-sky-400 motion-reduce:transition-none" :class="activeTab === id ? 'border-sky-400 text-sky-300' : 'border-transparent text-[#A6B9C9] hover:border-sky-400 hover:text-white'" @click="selectPreviewTab(id)">{{ label }}</button>
        </div>
        <Transition v-if="showingPregame" mode="out-in" enter-active-class="transition-opacity duration-200 motion-reduce:transition-none" enter-from-class="opacity-0" enter-to-class="opacity-100" leave-active-class="transition-opacity duration-150 motion-reduce:transition-none" leave-from-class="opacity-100" leave-to-class="opacity-0">
          <div :id="`preview-panel-${previewTab}`" :key="previewTab" role="tabpanel" :aria-labelledby="`preview-tab-${previewTab}`" tabindex="0" :class="mode !== 'preview' ? 'lg:min-h-0 lg:flex-1 lg:overflow-y-auto' : ''">
          <p v-if="pregameGame.pregame_snapshot?.frozen" class="mb-3 text-[10px] text-[#91A8BA]" data-pregame-snapshot>
            {{ pregameGame.pregame_snapshot.available ? `${pregameGame.pregame_snapshot.source === 'saved_pregame_records' ? 'Saved pregame records' : 'Saved pregame view'} · ${analysisTime(pregameGame.pregame_snapshot.captured_at)}` : pregameGame.pregame_snapshot.message }}
          </p>
          <div v-if="pregameGame.pregame_snapshot?.prediction" class="mb-3 flex flex-wrap gap-x-3 gap-y-1 text-[10px] text-[#A6B9C9]" data-saved-pregame-forecast>
            <span>Pregame forecast</span><span v-for="side in sides" :key="side">{{ analysis.teams?.[side]?.abbrev ?? pregameGame[side].team_abbrev ?? side }} {{ pregameGame.pregame_snapshot.prediction.probabilities?.[side] == null ? '—' : `${number(pregameGame.pregame_snapshot.prediction.probabilities[side] * 100, 1)}%` }}</span>
            <span v-if="pregameGame.pregame_snapshot.prediction.score">Projected score {{ number(pregameGame.pregame_snapshot.prediction.score.away) }}–{{ number(pregameGame.pregame_snapshot.prediction.score.home) }}</span>
          </div>
          <template v-if="previewTab === 'factors'">
          <GameSectionState name="factors" title="Prediction factors" :state="panelState('factors')" @retry="loadPanel('factors')" />
          <section v-if="panelReady('factors')" id="factors" class="rounded-xl border border-[#29404F] bg-[#0D1D29] p-4 sm:p-6">
            <div class="mb-5 border-b border-[#29404F] pb-5" data-prediction-explanation>
              <div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="text-sm font-semibold">Why this pick</h2><span v-if="analysis.revision_id" class="text-[10px] text-[#91A8BA]">Prediction #{{ analysis.revision_id }} · {{ analysisTime(analysis.predicted_at) }}</span></div>
              <p class="mt-1 text-xs text-[#91A8BA]">Projected team scoring and the players contributing most.</p>
              <div v-if="Object.keys(analysis.teams ?? {}).length" class="mt-4 grid gap-4 lg:grid-cols-2">
                <div v-for="(team, side) in analysis.teams" :key="side" class="min-w-0 rounded-lg border border-[#29404F] bg-[#102330] p-3">
                  <div class="flex items-center justify-between gap-3"><h3 class="text-sm font-semibold text-sky-300">{{ team.abbrev }}</h3><span class="font-mono text-sm">{{ number(team.goals) }} goals</span></div>
                  <p class="mt-1 text-[11px] text-[#91A8BA]">EV {{ number(team.ev_goals) }} · PP {{ number(team.pp_goals) }} · SOG {{ number(team.sog) }}</p>

                </div>
              </div>
              <p v-else class="mt-3 text-xs text-[#91A8BA]">{{ pregameGame.pregame_snapshot?.prediction ? 'Individual player details were not saved with this forecast.' : 'Saved prediction details are not available for this game.' }}</p>
              <div v-if="Object.keys(analysis.teams ?? {}).length" class="mt-4" data-player-factors>
                <h3 class="text-xs font-semibold">Players · Last 10 Games</h3>
                <p class="mt-1 text-[10px] text-[#91A8BA]">Personal appearances saved with this prediction. Historical rates describe production; they are not all model inputs.</p>
                <p class="mt-1 text-[10px] text-[#91A8BA]">Changes compared with {{ (analysis.baseline_label ?? 'historical seasons').toLowerCase() }}.</p>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-[10px]"><span class="text-[#91A8BA]">Opportunity trends · team games</span><button v-for="[key, label] in [['last_5', 'L5'], ['last_10', 'L10'], ['last_20', 'L20']]" :key="key" type="button" :aria-pressed="trendWindow === key" class="rounded px-2 py-1 transition-colors duration-150 focus-visible:ring-2 focus-visible:ring-sky-400 motion-reduce:transition-none" :class="trendWindow === key ? 'bg-sky-400/15 text-sky-300' : 'text-[#91A8BA]'" @click="trendWindow = key">{{ label }}</button></div>
                <div v-for="(team, side) in analysis.teams" :key="side" class="mt-3">
                  <h4 class="mb-1 text-[11px] font-semibold text-sky-300">{{ team.abbrev }}</h4>
                  <ol v-if="team.contributors?.length" class="divide-y divide-[#29404F]">
                    <li v-for="player in team.contributors" :key="player.id" class="py-2" data-player-factor>
                      <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-xs">
                        <span class="font-semibold">{{ player.name }}<span v-if="player.points_per_game != null" class="ml-2 font-mono text-[10px] font-normal text-[#A6B9C9]">{{ number(player.points_per_game) }} PTS/GP</span></span>
                        <span class="font-mono text-[10px] text-[#A6B9C9]">{{ number(player.goals) }} projected G · EV {{ number(player.ev_goals) }} · PP {{ number(player.pp_goals) }}</span>
                      </div>
                      <dl class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[10px]" data-player-production>
                        <div v-for="[key, label] in [['g_per_game', 'G/GP'], ['a_per_game', 'A/GP'], ['pts_per_game', 'PTS/GP'], ['sog_per_game', 'SOG/GP']]" :key="key" class="flex gap-1"><dt class="text-[#91A8BA]">{{ label }}</dt><dd class="font-mono">{{ number(player.recent_stats?.[key] ?? (key === 'pts_per_game' ? player.points_per_game : null)) }}</dd></div>
                        <div class="flex gap-1"><dt class="text-[#91A8BA]">PP time/GP</dt><dd class="font-mono">{{ player.recent_stats?.pp_seconds_per_game == null ? '—' : toi(player.recent_stats.pp_seconds_per_game) }}</dd></div>
                      </dl>
                      <p v-if="player.recent_stats?.games != null" class="mt-1 text-[10px] text-[#91A8BA]">{{ player.recent_stats.games }} personal GP · saved with this forecast</p>
                      <PlayerFactorDetails :player="player" :window="trendWindow" :baseline-label="analysis.baseline_label" />

                    </li>
                  </ol>
                  <p v-else class="text-xs text-[#91A8BA]">Individual contributions unavailable for this saved prediction.</p>
                </div>
              </div>
            </div>
            <GamePlayerContext :context="pregameGame.player_context ?? null" :preparation="pregameGame.player_context_preparation ?? null" :observation-message="savedViewObservation" :frozen="!!pregameGame.pregame_snapshot?.frozen" @refresh="loadPanel('factors', 0, false, true)" />
            <div class="mb-5 border-b border-[#29404F] pb-5" data-matchup-insights>
              <div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="text-sm font-semibold">Matchup insights</h2><span v-if="analysis.context_at" class="text-[10px] text-[#91A8BA]">Context through {{ analysisTime(analysis.context_at) }}</span></div>
              <p class="mt-1 text-xs text-[#91A8BA]">Historical context; these facts do not necessarily influence the prediction.</p>
              <ul v-if="analysis.insights?.length" class="mt-3 grid gap-3 sm:grid-cols-2">
                <li v-for="(fact, index) in analysis.insights" :key="index" class="min-w-0 rounded-lg border border-[#29404F] p-3">
                  <p class="text-xs font-semibold"><span class="mr-2 text-sky-300">{{ fact.team }}</span>{{ fact.name === fact.team ? 'Team' : fact.name }} · {{ fact.metric }}</p>
                  <p class="mt-2 text-xs"><span class="font-mono text-white">{{ insightValue(fact.value, fact.is_percentage) }}</span> <span class="text-[#91A8BA]">{{ fact.period }} vs</span> <span class="font-mono text-white">{{ insightValue(fact.baseline, fact.is_percentage) }}</span> <span class="text-[#91A8BA]">{{ fact.baseline_label }}</span></p>
                  <p class="mt-1 text-[11px] text-[#A6B9C9]">{{ number(fact.delta_pct, 1) }}% {{ fact.direction }} · {{ fact.games }} GP vs {{ fact.baseline_games }} GP</p>
                </li>
              </ul>
              <p v-else class="mt-3 text-xs text-[#91A8BA]">{{ analysis.context_at ? 'No qualifying differences in the available context. Insights require at least 5 GP and a 25% difference from historical averages.' : 'No historical comparison context was saved with this prediction revision. Refreshing the public view cannot add it to that saved prediction.' }}</p>
            </div>
          </section>
          </template>
          <template v-else-if="previewTab === 'matchup'">
          <GameSectionState name="matchup" title="The matchup" :state="panelState('matchup')" @retry="loadPanel('matchup')" />
          <section v-if="panelReady('matchup')" id="matchup" class="rounded-xl border border-[#29404F] bg-[#0D1D29] p-4 sm:p-6">
            <h2 class="text-sm font-semibold">The matchup</h2>
            <p class="mt-1 text-[11px] text-[#91A8BA]">GF, GA, xGF and xGA: Last 5 Games, with change versus each team’s norm. Other averages: season to date. Head-to-head: last 10 meetings. Small Home/Away records use matching games from this season.</p>
            <p v-if="game.matchup_expected_pending" role="status" class="mt-1 text-[10px] text-[#91A8BA]">Preparing expected-goal statistics…</p>
            <table class="mx-auto mt-4 w-full max-w-xl table-fixed text-xs" data-matchup-comparison>
              <thead><tr><th scope="col" class="w-[44%] py-2 text-left text-[#91A8BA]">Statistic</th><th v-for="side in sides" :key="side" scope="col" class="py-2 text-center text-sky-300">{{ game[side].team_abbrev }}<span class="ml-1 text-[9px] font-normal text-[#91A8BA]">{{ side === 'home' ? 'Home' : 'Away' }}</span><span v-if="pregameGame[side].form?.scoring_trend" class="mt-1 block text-[9px] font-normal text-[#91A8BA]">Norm: {{ normLabel(pregameGame[side].form.scoring_trend) }} · {{ pregameGame[side].form.scoring_trend.norm_games }} GP</span></th></tr></thead>
              <tbody>
                <tr v-for="[key, label] in matchupRows" :key="key" class="border-t border-[#29404F]/50">
                  <th scope="row" class="py-2 text-left font-normal text-[#91A8BA]">{{ label }}</th>
                  <td v-for="side in sides" :key="side" class="py-2 text-center font-mono">
                    <span data-matchup-value>{{ matchupValue(pregameGame[side].form, key) }}</span>
                    <span v-if="venueRecordWindows[key]" class="mt-0.5 block font-sans text-[9px] leading-tight text-[#91A8BA]" data-venue-record>{{ side === 'home' ? 'Home' : 'Away' }} {{ record(pregameGame[side].form?.venue_records?.[venueRecordWindows[key]]) }}</span>
                    <span v-if="scoringChange(pregameGame[side].form, key) != null" class="ml-1 whitespace-nowrap text-[10px]"
                      :class="scoringChange(pregameGame[side].form, key) > 0 ? 'text-emerald-400' : scoringChange(pregameGame[side].form, key) < 0 ? 'text-red-400' : 'text-[#91A8BA]'"
                      :aria-label="`${scoringChange(pregameGame[side].form, key) > 0 ? 'Up' : scoringChange(pregameGame[side].form, key) < 0 ? 'Down' : 'Unchanged'} ${number(Math.abs(scoringChange(pregameGame[side].form, key)), 1)}% versus ${normLabel(pregameGame[side].form.scoring_trend)}`">({{ scoringChange(pregameGame[side].form, key) > 0 ? '↑' : scoringChange(pregameGame[side].form, key) < 0 ? '↓' : '' }}{{ number(Math.abs(scoringChange(pregameGame[side].form, key)), 1) }}%)</span>
                  </td>
                </tr>
              </tbody>
            </table>
            <div v-if="drivers?.revision_id" class="mx-auto mt-5 max-w-xl border-t border-[#29404F] pt-4" data-prediction-drivers>
              <div class="flex flex-wrap items-baseline justify-between gap-2"><h3 class="text-xs font-semibold">What drives this prediction</h3><span class="text-[10px] text-[#91A8BA]">Prediction #{{ drivers.revision_id }}</span></div>
              <p class="mt-1 text-[10px] text-[#91A8BA]">Saved inputs and scoring effects used for this forecast.</p>
              <table class="mt-2 w-full table-fixed text-[11px]">
                <thead><tr><th scope="col" class="w-[44%] py-2 text-left text-[#91A8BA]">Factor</th><th v-for="side in sides" :key="side" scope="col" class="py-2 text-center text-sky-300">{{ drivers.teams[side]?.abbrev }}</th></tr></thead>
                <tbody><tr v-for="[key, label] in driverRows" :key="key" class="border-t border-[#29404F]/50"><th scope="row" class="py-2 text-left font-normal text-[#91A8BA]">{{ label }}</th><td v-for="side in sides" :key="side" class="break-words py-2 text-center" :class="key === 'pp_source' ? 'text-[10px]' : 'font-mono'">{{ driverValue(drivers.teams[side], key) }}</td></tr>
                  <tr v-if="sides.some(side => drivers.teams[side]?.schedule_applied)" class="border-t border-[#29404F]/50"><th scope="row" class="py-2 text-left font-normal text-[#91A8BA]">B2B · Fourth game in 7</th><td v-for="side in sides" :key="side" class="py-2 text-center text-[10px]"><span v-if="drivers.teams[side]?.schedule_applied">EV/PP attempts: F {{ signedPercent(drivers.teams[side].forward_sat_change_pct) }} · D {{ signedPercent(drivers.teams[side].defense_sat_change_pct) }}</span><span v-else>—</span></td></tr>
                </tbody>
              </table>
              <p v-if="drivers.home_probability_schedule_change_points != null && drivers.home_probability_schedule_change_points !== 0" class="mt-2 text-[10px] text-[#91A8BA]">Schedule adjustment to {{ game.home.team_abbrev }} win probability: {{ drivers.home_probability_schedule_change_points > 0 ? '+' : '' }}{{ number(drivers.home_probability_schedule_change_points, 2) }} percentage points.</p>
            </div>
            <div class="mx-auto mt-4 grid max-w-xl grid-cols-2 gap-4 border-t border-[#29404F] pt-3">
              <div v-for="side in sides" :key="side" class="text-center"><p class="text-[10px] uppercase tracking-wider text-[#91A8BA]">{{ game[side].team_abbrev }} · Starting goalie</p><p class="mt-1 text-sm font-semibold">{{ pregameGame[side].starting_goalie?.name ?? (pregameGame.pregame_snapshot?.source === 'saved_pregame_records' ? 'Not saved' : 'Not reported') }}</p><p v-if="pregameGame[side].starting_goalie" class="mt-1 text-xs capitalize text-[#91A8BA]">{{ pregameGame[side].starting_goalie.status ?? 'Projected' }}</p></div>
            </div>
          </section>
          </template>
          <template v-else-if="previewTab === 'lineups'">
          <GameSectionState name="lineups" title="Lineups" :state="panelState('lineups')" @retry="loadPanel('lineups')" />
          <section v-if="panelReady('lineups')" id="lineups" class="mt-5 scroll-mt-5">
            <h2 class="mb-3 text-sm font-semibold">Lineups</h2>
            <details v-if="canManageLineups && mode === 'preview' && !pregameGame.pregame_snapshot?.frozen" class="mb-4 rounded-lg border border-[#29404F] p-3"><summary class="cursor-pointer text-xs font-semibold text-sky-300">Manage lineups and starters</summary><GameCard :game="game" :can-manage-lineups="true" class="mt-3" @lineup-submitted="refresh" @goalie-selected="refresh" /></details>
            <div class="grid gap-4 xl:grid-cols-2"><LineupTeam :team="pregameGame.away" side="Away" /><LineupTeam :team="pregameGame.home" side="Home" /></div>
          </section>
          </template>
          <template v-else-if="previewTab === 'meetings'">
          <GameSectionState name="meetings" title="Last five meetings" :state="panelState('meetings')" @retry="loadPanel('meetings')" />
          <section v-if="panelReady('meetings')" id="meetings" class="mt-5 scroll-mt-5 rounded-xl border border-[#29404F] bg-[#0D1D29] p-4 sm:p-6">
            <h2 class="mb-3 text-sm font-semibold">Last five meetings</h2>
            <div v-if="pregameGame.head_to_head?.length" class="divide-y divide-[#29404F]">
              <Link v-for="meeting in pregameGame.head_to_head" :key="meeting.id" :href="`/games/${meeting.id}`" prefetch class="flex items-center justify-between gap-3 rounded py-3 text-xs transition-colors duration-150 hover:text-sky-300 focus-visible:ring-2 focus-visible:ring-sky-400 motion-reduce:transition-none"><span class="text-[#91A8BA]">{{ shortDate(meeting.date) }}</span><span>{{ meeting.away }} <b class="font-mono">{{ meeting.away_score }}–{{ meeting.home_score }}</b> {{ meeting.home }}</span><span aria-hidden="true">›</span></Link>
            </div><p v-else class="text-xs text-[#91A8BA]">{{ pregameGame.pregame_snapshot?.available === false ? 'Previous-meeting details were not saved in the pregame records.' : 'No previous completed meetings available.' }}</p>
          </section>
          </template>
          </div>
        </Transition>
        <GameLiveDetails v-else-if="!game.live_data_unavailable" :game="game" :tab="activeTab" :states="detailStates" @retry="loadPanel" @navigate="selectLiveTab" />
    </div>
  </main>
</template>
