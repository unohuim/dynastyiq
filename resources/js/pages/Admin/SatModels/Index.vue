<script setup>
import { computed, h, inject, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import SourceHealth from '../SourceHealth.vue';
import TierOneSourceAccordion from '../../../components/TierOneSourceAccordion.vue';
import TierOneSourceIcon from '../../../components/TierOneSourceIcon.vue';
import TierTwoFactFindings from '../../../components/TierTwoFactFindings.vue';
import TierThreePregameHygiene from '../../../components/TierThreePregameHygiene.vue';
import PlayerMilestones from '../../../components/PlayerMilestones.vue';
import PreparedPredictionInputs from '../../../components/PreparedPredictionInputs.vue';
import { tierOneMonitorBody } from '../../../admin/tier-one-monitor';
import { findingSeason, resolvePrerequisiteFinding, recoveryProgress } from '../../../admin/pregame-findings';
import { DialogRoot, DialogPortal, DialogOverlay, DialogContent, DialogTitle, DialogDescription } from 'reka-ui';

const props = defineProps({ models: { type: Array, default: () => [] }, pagination: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) }, seasonOptions: { type: Array, default: () => [] },
    statuses: { type: Array, default: () => [] }, headerSummary: { type: Object, default: () => ({}) }, pregame: { type: Object, default: null }, pregameActivity: { type: Object, default: null } });
const storyCategoriesOpen = reactive({});
const lastHealth = ref(null);
const lastActivity = ref(null);
const lastFleet = ref(null);
const healthFailure = ref('');
const healthLoading = ref(false);
const activityUnavailable = ref(false);
const timingRunId = ref(null);
const timingPage = ref(1);
const buildGamesOpen = ref(false);
const buildTimings = computed(() => pregame.value?.build_timings ?? null);
const buildDuration = value => {
    if (value == null || !Number.isFinite(Number(value)) || Number(value) < 0) return '—';
    const seconds = Math.floor(Number(value));
    if (seconds < 60) return `${seconds}s`;
    if (seconds < 3600) return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
    return `${Math.floor(seconds / 3600)}h ${Math.floor(seconds % 3600 / 60)}m`;
};
function selectTimingRun(event) { timingRunId.value = Number(event.target.value) || null; timingPage.value = 1; loadActivity(); }
function changeTimingPage(delta) { timingPage.value = Math.max(1, Math.min(buildTimings.value?.pages ?? 1, timingPage.value + delta)); loadActivity(); }
const workerFilter = ref('all');
const fleet = computed(() => pregame.value?.worker_fleet?.available ? pregame.value.worker_fleet
    : lastFleet.value && lastFleet.value.source_id === pregame.value?.source?.id ? lastFleet.value.fleet : pregame.value?.worker_fleet ?? {});
const fleetCurrent = computed(() => !activityUnavailable.value && pregame.value?.worker_fleet?.available === true
    && lastActivity.value?.source_id === pregame.value?.source?.id);
const fleetRows = computed(() => (fleet.value.workers ?? []).filter(worker => workerFilter.value === 'all' || worker.state === workerFilter.value));
const waitingWorkerTasks = computed(() => (pregame.value?.workstream_goals?.repair_activity?.tasks ?? [])
    .filter(task => ['pending', 'claimed', 'blocked', 'failed', 'stopped'].includes(task.state)).slice(0, 20));
const workerTaskReason = task => task.reason || (task.worker_limit === 0 ? 'Allocation is 0'
    : task.prerequisite_task_ids?.length ? `Waiting for task #${task.prerequisite_task_ids.join(', #')}`
        : task.state === 'claimed' ? 'Job queued · awaiting execution'
            : task.state === 'pending' ? 'Awaiting dispatch; no prerequisite recorded' : 'Inspect this task’s findings');
const workerDuration = worker => {
    if (!worker.started_at || !fleet.value.observed_at) return '—';
    const seconds = Math.max(0, Math.floor((Date.parse(fleet.value.observed_at) - Date.parse(worker.started_at)) / 1000));
    if (!Number.isFinite(seconds)) return '—';
    return seconds < 60 ? `${seconds}s` : `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
};
let activityLoading = false;
watch(() => props.pregame, value => { if (value) lastHealth.value = value; }, { immediate: true });
watch(() => props.pregameActivity, value => { if (value) { lastActivity.value = value; activityUnavailable.value = false; } }, { immediate: true });
const pregame = computed(() => {
    const saved = lastHealth.value;
    const activity = lastActivity.value;
    if (!saved || !activity || activity.source_id !== saved.source?.id) return saved;
    const { source_id, ...live } = activity;
    return { ...saved, ...live };
});
watch(() => [lastActivity.value?.source_id, lastActivity.value?.worker_fleet], ([sourceId, value]) => {
    if (value?.available) lastFleet.value = { source_id: sourceId, fleet: value };
}, { immediate: true });
const heroArtwork = '/images/sat-models-rink.png';
const iconPaths = {
    models: ['m12 3 9 5-9 5-9-5 9-5Z', 'm3 12 9 5 9-5', 'm3 16 9 5 9-5'],
    research: ['M9 3h6', 'M10 3v6L4 19a1 1 0 0 0 1 2h14a1 1 0 0 0 1-2L14 9V3', 'M8 14h8'],
    discovery: ['M8 7a3 3 0 1 0 0 .01', 'M17 17a3 3 0 1 0 0 .01', 'M5 18a2 2 0 1 0 0 .01', 'm10 9 5 6', 'm7 10-1 6'],
    evaluations: ['M4 14h3v7H4z', 'M11 9h3v12h-3z', 'M18 3h3v18h-3z'],
    projections: ['M12 3a9 9 0 1 0 .01 0', 'M12 7a5 5 0 1 0 .01 0', 'M12 10a2 2 0 1 0 .01 0'],
    predictions: ['m8 4 12 8-12 8V4Z'], production: ['M5 8a8 8 0 0 0 0 8', 'M8 10a4 4 0 0 0 0 4', 'M19 8a8 8 0 0 1 0 8', 'M16 10a4 4 0 0 1 0 4', 'M12 11v10', 'M12 7h.01'],
    check: ['M12 3a9 9 0 1 0 .01 0', 'm8 12 3 3 5-6'],
    trend: ['m3 17 6-6 4 3 7-10', 'M15 4h5v5'],
    calendar: ['M5 5h14v16H5z', 'M8 2v6', 'M16 2v6', 'M5 10h14'],
    workers: ['M9 9a3 3 0 1 0 .01 0', 'M17 10a2.5 2.5 0 1 0 .01 0', 'M3 21v-3a6 6 0 0 1 12 0v3Z', 'M16 15a4 4 0 0 1 5 4v2h-4'],
    alert: ['m12 3 10 18H2L12 3Z', 'M12 9v5', 'M12 17h.01'],
    players: ['M12 4a4 4 0 1 0 .01 0', 'M4 21v-2a8 8 0 0 1 16 0v2H4Z'],
    teams: ['m12 3 9 5-9 5-9-5 9-5Z', 'm3 12 9 5 9-5', 'm3 16 9 5 9-5'],
    league: ['m12 3 9 5-9 5-9-5 9-5Z', 'm3 12 9 5 9-5', 'm3 16 9 5 9-5'],
    rankings: ['M12 3v18', 'M5 7h14', 'm5 7-4 8h8L5 7Z', 'm19 7-4 8h8l-4-8Z', 'M7 21h10'],
    travel: ['M5 5h14v16H5z', 'M8 2v6', 'M16 2v6', 'M5 10h14', 'M8 14h3', 'M8 17h7'],
    goalies: ['M6 12V8a6 6 0 0 1 12 0v4l-2 8-4 2-4-2-2-8Z', 'M6 10h12', 'M9 10v7', 'M15 10v7', 'M7 14h10'],
    gear: ['M9 3h6l1 3 3 1 2 5-2 5-3 1-1 3H9l-1-3-3-1-2-5 2-5 3-1 1-3Z', 'M12 8a4 4 0 1 0 .01 0'],
    book: ['M3 4h7l2 2 2-2h7v16h-7l-2 2-2-2H3V4Z', 'M12 6v16'],
    search: ['M10 3a7 7 0 1 0 .01 0', 'm15 15 6 6'],
    history: ['M3 3v6h6', 'M3 9a9 9 0 1 1 0 6', 'M12 7v6l4 2'],
    pause: ['M8 4v16', 'M16 4v16'], stop: ['M5 5h14v14H5z'],
};
const WorkspaceIcon = (icon, { attrs }) => h('svg', { ...attrs, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.6, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true' }, (iconPaths[icon.name] ?? iconPaths.models).map(d => h('path', { d })));
WorkspaceIcon.props = ['name'];
const navigation = [
    { key: 'models', label: 'Models', icon: 'models' },
    { key: 'research', label: 'Research', icon: 'research', disabled: true },
    { key: 'discovery', label: 'Discovery', icon: 'discovery', href: '/admin/nhl-sat-engines/discover' },
    { key: 'evaluations', label: 'Evaluations', icon: 'evaluations', href: '/admin/nhl-sat-models/next-game' },
    { key: 'projections', label: 'Projections', icon: 'projections', href: '/admin/nhl-shot-attempts?tab=projections' },
    { key: 'pregame', label: 'Pregame', icon: 'models' },
    { key: 'predictions', label: 'Predictions', icon: 'predictions', href: '/admin?tab=game-predictions' },
    { key: 'production', label: 'Production', icon: 'production', href: '/admin/nhl-sat-engines' },
];
const base = '/admin/nhl-sat-models';
const notify = inject('notify', () => {});
const tab = ref(new URLSearchParams(window.location.search).get('tab') === 'pregame' ? 'pregame' : 'models');
const search = ref('');
const sort = ref('updated_at');
const descending = ref(true);
const streamSort = ref('name');
const streamDescending = ref(false);
const expanded = ref('goalies');
const panel = ref(null);
const maintenanceOpen = ref(false);
const auditOpen = ref(false);
const tierViewport = window.matchMedia?.('(max-width: 639px)');
const mobileTiers = ref(tierViewport?.matches ?? false);
const expandedTiers = reactive({});
const tierIsOpen = key => !mobileTiers.value || Boolean(expandedTiers[key]);
const updateTierViewport = event => { mobileTiers.value = event.matches; };
const dataHealth = computed(() => pregame.value?.data_health ?? {});
const dataCompleteness = computed(() => dataHealth.value.layers?.stored ?? dataHealth.value.completeness ?? {});
const healthLayer = ref('stored');
const tierOneSource = ref('');
const sourceFocusedGameId = ref(null);
const factFocusedGameId = ref(null);
const findingTrail = ref([]);
const eventContext = ref(null);
const highlightedFinding = ref(null);
const prerequisiteResolution = ref(null);
const pregameRepairBusy = ref(false);
const pregameRepairError = ref('');
let prerequisiteRefreshing = false;
const prerequisitePregameLabel = status => ({ ready: 'Ready', queued: 'Queued', running: 'Running',
    failed: 'Failed', completed: 'Completed', paused: 'Paused', unavailable: 'Unavailable' })[status] ?? 'Unavailable';
let prerequisiteRequest = 0;

async function refreshFocusedPrerequisites() {
    const finding = highlightedFinding.value;
    if (disposed || prerequisiteRefreshing || panel.value !== 'tier-two' || !finding?.game_id
        || prerequisiteResolution.value?.status !== 'ready') return;
    const identity = prerequisiteRequest;
    prerequisiteRefreshing = true;
    try {
        const { data } = await axios.get(factEndpoint, { ...requestOptions, params: {
            season: findingSeason(finding.game_id), game_id: finding.game_id, resolve_prerequisite: 1 }, timeout: 15000 });
        if (!disposed && identity === prerequisiteRequest && panel.value === 'tier-two'
            && highlightedFinding.value?.game_id === finding.game_id && Number(data.game_id) === finding.game_id) {
            prerequisiteResolution.value = resolvePrerequisiteFinding(finding, data);
        }
    } catch { /* Retain the displayed checkpoint quietly during background refresh failures. */ }
    finally { prerequisiteRefreshing = false; }
}
async function recalculatePrerequisitePregame() {
    const evidence = prerequisiteResolution.value;
    const identity = prerequisiteRequest;
    if (pregameRepairBusy.value || evidence?.status !== 'ready' || !evidence.pregame?.can_recalculate || !evidence.evidence_token) return;
    pregameRepairBusy.value = true; pregameRepairError.value = '';
    try {
        const { data } = await axios.post(`${factEndpoint}/pregame`, { season: findingSeason(evidence.game_id),
            game_id: evidence.game_id, evidence_token: evidence.evidence_token, confirmed: true }, requestOptions);
        if (!disposed && identity === prerequisiteRequest && panel.value === 'tier-two'
            && highlightedFinding.value?.game_id === evidence.game_id && Number(data.game_id) === evidence.game_id) {
            prerequisiteResolution.value = resolvePrerequisiteFinding(highlightedFinding.value, data);
            notify({ message: data.message, type: 'success' });
            await Promise.allSettled([loadActivity(), loadGameRepairs()]);
            schedule();
        }
    } catch (error) {
        if (!disposed && identity === prerequisiteRequest && panel.value === 'tier-two') {
            pregameRepairError.value = error.response?.data?.message ?? 'Unable to queue this game’s pregame calculation.';
        }
    } finally { if (!disposed) pregameRepairBusy.value = false; }
}
const gameRepairs = ref([]);
const completedRepairsOpen = ref(false);
const completedRepairsVisited = ref(false);
function toggleCompletedRepairs() { completedRepairsVisited.value = true; completedRepairsOpen.value = !completedRepairsOpen.value; }
const repairComplete = row => row.status === 'passed';
const hygieneView = ref(null);
const stoppedRepair = row => ['attention', 'failed', 'completed'].includes(row.status);
const failedRepairChecks = row => (row.checks ?? []).filter(check => !check.passed);
const remainingRepairCheck = row => failedRepairChecks(row)[0];
const openGameRepairs = computed(() => gameRepairs.value.filter(row => !repairComplete(row)));
const completedGameRepairs = computed(() => gameRepairs.value.filter(repairComplete));
const repairGroups = computed(() => [
    { key: 'active', rows: openGameRepairs.value },
    { key: 'completed', rows: completedGameRepairs.value },
].filter(group => group.rows.length));
const gameRepairsError = ref('');
const showRepairPanel = computed(() => openGameRepairs.value.length > 0 || !!gameRepairsError.value);
const gameRepairConfirmation = ref(null);
const canRepairCard = row => stoppedRepair(row) || row.status === 'cancelled';
let gameRepairsLoading = false;
const gameRepairStatus = row => row.status === 'passed' ? 'Source & fact checks passed'
    : stoppedRepair(row) ? (failedRepairChecks(row).length ? `Stopped · ${failedRepairChecks(row).length} failed ${failedRepairChecks(row).length === 1 ? 'check' : 'checks'}` : 'Stopped · inspect error')
        : ({ queued: row.imported ? 'Checks queued' : 'Queued', waiting_import: 'Checks queued', running: 'Importing', checking: 'Checking',
            waiting: row.phase === 'source_repair' ? 'Source repair' : 'Fact repair', paused: 'Paused', pausing: 'Pausing',
            cancelling: 'Cancelling', cancelled: 'Cancelled' })[row.status] ?? row.status;
const repairError = row => row.error?.startsWith('Checks still need attention.') ? null : row.error;
const repairIssue = row => remainingRepairCheck(row)?.issues?.[0] || repairError(row) || 'Inspect the remaining checks.';
async function viewPregameRepair(row) {
    expandedTiers.hygiene = true;
    await nextTick();
    const area = hygieneView.value?.openRepair(row.game_id);
    await nextTick();
    const node = document.querySelector(`[data-hygiene-game="${Number(row.game_id)}"]`)
        ?? document.querySelector(area ? `[data-hygiene-area="${area}"]` : '[data-health-layer="hygiene"]');
    node?.scrollIntoView?.({ block: 'start', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
}
const repairTier = (row, tier) => {
    const checks = row.checks.filter(check => check.tier === tier);
    const total = tier === 1 ? 6 : 4;
    return `${checks.filter(check => check.passed).length}/${total} passed${checks.some(check => !check.passed) ? ' · needs attention' : checks.length < total ? ' · pending' : ''}`;
};
async function loadGameRepairs() {
    if (gameRepairsLoading || disposed) return;
    gameRepairsLoading = true;
    try {
        const { data } = await axios.get('/admin/nhl-game-imports/facts/game-repairs', { ...requestOptions, timeout: 15000 });
        if (!disposed && Array.isArray(data?.games)) {
            gameRepairs.value = data.games; gameRepairsError.value = '';
            if (!data.games.some(row => row.game_id === gameRepairConfirmation.value && canRepairCard(row))) gameRepairConfirmation.value = null;
        }
    } catch { if (!disposed) gameRepairsError.value = 'Unable to refresh Game Repairs.'; }
    finally { gameRepairsLoading = false; }
}
async function repairGame(selection, context = null) {
    if (factRepairBusy.value) return;
    const identity = factRequest;
    factRepairBusy.value = true;
    if (!context) factError.value = '';
    try {
        const { data } = await axios.post('/admin/nhl-game-imports/facts/auto-repair', { season: context?.season ?? factSeason.value,
            fact_type: context?.fact_type ?? factSelection.value, ...selection,
            event_id: context ? selection.event_id ?? null : selection.event_id ?? findingTrail.value[0]?.origin?.nhl_event_id ?? null,
            reason: (context ? context.reason : findingTrail.value[0]?.detail ?? eventContext.value?.title ?? findingTrail.value[0]?.origin?.detail)?.slice(0, 500) ?? null,
            confirmed: true }, requestOptions);
        if (!disposed) { notify({ message: data.message, type: 'success' }); await loadGameRepairs(); }
    } catch (error) {
        if (!disposed) {
            const message = error.response?.data?.message ?? 'Unable to queue this game repair.';
            if (!context && identity === factRequest && panel.value === 'tier-two') factError.value = message;
            else notify({ message, type: 'error' });
        }
    }
    finally { if (!disposed) factRepairBusy.value = false; }
}
function repairGameCard(row) {
    if (factRepairBusy.value || !canRepairCard(row)) return;
    if (gameRepairConfirmation.value !== row.game_id) { gameRepairConfirmation.value = row.game_id; return; }
    gameRepairConfirmation.value = null;
    const request = row.requests?.[0] ?? {};
    const fact = failedRepairChecks(row).find(check => check.tier === 2)?.dataset ?? request.fact_type ?? 'on_ice';
    return repairGame({ game_id: row.game_id, player_id: null, event_id: null }, {
        season: row.season, fact_type: fact, reason: remainingRepairCheck(row)?.issues?.[0] ?? request.reason ?? 'Retry game repair',
    });
}
function inspectGameRepair(row, check = null) {
    const request = row.requests[0] ?? {};
    check ??= stoppedRepair(row) ? remainingRepairCheck(row) : null;
    const subject = check ?? request;
    clearFindingTrail();
    navigateFinding({ tier: check?.tier ?? 2, dataset: check?.dataset ?? request.fact_type ?? 'on_ice', game_id: row.game_id,
        detail: check?.issues?.[0] ?? request.reason ?? 'Game repair findings',
        origin: { detail: request.reason ?? 'Game repair findings', player_id: subject.player_id,
            player_name: subject.player_name, nhl_event_id: subject.event_id } });
}
const sourceCards = new Map();
const factCards = new Map();
const tierOneBusy = reactive({});
const tierOne = computed(() => pregame.value?.tier_one ?? {});
const tierTwo = computed(() => pregame.value?.tier_two ?? {});
const factDefinitions = [
    { key: 'shot_facts', name: 'Shot-attempt facts', icon: 'pbp', description: 'Event identity, shooter, strength, location and attempt outcome.' },
    { key: 'game_summaries', name: 'Game summaries', icon: 'boxscore', description: 'Player totals reconciled with active PBP and official boxscores.' },
    { key: 'on_ice', name: 'Strength / on-ice summaries', icon: 'players', description: 'EV, PP and PK exposure, on-ice events, goal participation and stored IPP.' },
    { key: 'units', name: 'Shift units & event links', icon: 'shifts', description: 'Unit membership, raw-shift coverage and event participation.' },
];
const factRows = computed(() => factDefinitions.map(row => ({ ...row, ...(tierTwo.value.facts?.[row.key] ?? {}) })));
const factBusy = reactive({});
const factSeasons = computed(() => (tierTwo.value.seasons ?? []).map(row => String(row.season)).sort().reverse());
const factSelection = ref('shot_facts');
const factSeason = ref('');
const factFilter = ref('issues');
const factPage = ref(1);
const factData = ref(null);
const factError = ref('');
const factLoading = ref(false);
const factRepairBusy = ref(false);
const factConfirmation = ref(null);
let factRequest = 0;
const factEndpoint = '/admin/nhl-game-imports/facts';
async function toggleFact(row, enabled) {
    if (factBusy[row.key] || !factSeasons.value.length) return;
    factBusy[row.key] = true;
    try {
        const { data } = await axios.put(`${factEndpoint}/monitor`, { fact_type: row.key, season: factSeasons.value[0], enabled }, requestOptions);
        if (disposed) return;
        if (lastHealth.value) lastHealth.value.tier_two = data.tier_two;
        schedule();
        notify({ type: 'success', message: data.message });
    } catch (error) {
        if (!disposed) notify({ type: 'error', message: error.response?.data?.message ?? 'Unable to change fact monitoring.' });
    } finally { factBusy[row.key] = false; }
}
function openTierTwo(key = 'shot_facts', gameId = null) {
    factRequest++;
    openPanel('tier-two'); factSelection.value = key;
    factFocusedGameId.value = gameId;
    factSeason.value = gameId ? findingSeason(gameId) : factSeasons.value.find(season => {
        const value = tierTwo.value.seasons?.find(row => String(row.season) === season)?.facts?.[key];
        return !value || value.confirmed_pct !== 100 || value.coverage_pct !== 100;
    }) ?? factSeasons.value[0] ?? '';
    factFilter.value = gameId ? 'all' : 'issues'; factPage.value = 1; factData.value = null; factConfirmation.value = null;
    factLoading.value = false; factError.value = '';
    if (!gameId) { findingTrail.value = []; highlightedFinding.value = null; }
    loadFactFindings();
}
async function loadFactFindings() {
    if (panel.value !== 'tier-two' || !factSeason.value || !factSelection.value || disposed) return;
    const identity = ++factRequest;
    factLoading.value = true; factError.value = '';
    try {
        const { data } = await axios.get(factEndpoint, { ...requestOptions, params: { season: factSeason.value,
            fact_type: factSelection.value, filter: factFilter.value, page: factPage.value,
            ...(factFocusedGameId.value ? { game_id: factFocusedGameId.value } : {}),
            ...(exposureFindingActive.value ? { include_exposure_players: 1 } : {}),
            ...(findingTrail.value[0]?.origin?.player_id ? { player_id: findingTrail.value[0].origin.player_id } : {}),
            ...(exposureFindingActive.value && findingTrail.value[0]?.origin?.nhl_event_id != null ? { event_id: findingTrail.value[0].origin.nhl_event_id } : {}),
            ...(exposureFindingActive.value && findingTrail.value[0]?.origin?.play_by_play_id ? { play_by_play_id: findingTrail.value[0].origin.play_by_play_id } : {}),
            ...(exposureFindingActive.value && ['EV', 'PP', 'PK'].includes(findingTrail.value[0]?.origin?.strength)
                ? { exposure_strength: findingTrail.value[0].origin.strength } : {}) }, timeout: 15000 });
        if (!disposed && identity === factRequest && panel.value === 'tier-two') {
            factData.value = data;
            if (findingTrail.value[0]?.game_id === data.focus?.game_id) findingTrail.value[0].context = data.focus;
        }
    } catch (error) {
        if (!disposed && identity === factRequest && !factData.value) factError.value = error.response?.data?.message ?? 'Unable to load saved fact findings.';
    } finally { if (identity === factRequest) factLoading.value = false; }
}
function selectFactQuery(value) {
    if (value.season) { factSeason.value = value.season; factFocusedGameId.value = null; clearFindingTrail(); }
    if (value.filter) factFilter.value = value.filter;
    factPage.value = 1; factData.value = null; factConfirmation.value = null; loadFactFindings();
}
async function repairFact(game) {
    if (factRepairBusy.value) return;
    if (factConfirmation.value !== game.game_id) { factConfirmation.value = game.game_id; return; }
    factRepairBusy.value = true;
    try {
        const { data } = await axios.post(`${factEndpoint}/repair`, { season: factSeason.value, fact_type: factSelection.value,
            game_id: game.game_id, checked_at: game.checked_at, confirmed: true }, requestOptions);
        if (disposed) return;
        notify({ type: 'success', message: data.message }); factConfirmation.value = null;
        await loadFactFindings();
    } catch (error) {
        if (!disposed) notify({ type: 'error', message: error.response?.data?.message ?? 'Unable to rebuild this game’s facts.' });
    } finally { factRepairBusy.value = false; }
}
const tierOneLastChecked = computed(() => tierOne.value.latest_assessed_at ? new Date(tierOne.value.latest_assessed_at)
    .toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : 'Not checked');
const tierOneNames = { schedule: 'Schedule & results', pbp: 'Play-by-play', boxscore: 'Official boxscores', shifts: 'Player shifts', players: 'Player identities', arenas: 'Arena references' };
const tierOneRows = computed(() => Object.entries(tierOneNames).map(([key, name]) => ({ key, name, ...(tierOne.value.sources?.[key] ?? {}) })));
async function toggleTierOne(row, enabled) {
    if (tierOneBusy[row.key] || !tierOneSeasons.value.length) return;
    tierOneBusy[row.key] = true;
    try {
        const { data } = await axios.put('/admin/nhl-game-imports/sources/monitor',
            tierOneMonitorBody(row.key, enabled, tierOneSeasons.value.at(-1), 2, true, true), requestOptions);
        if (disposed) return;
        if (lastHealth.value?.tier_one) lastHealth.value.tier_one.monitors = data.monitors;
        notify({ message: data.message, type: 'success' });
        await loadHealth();
    } catch (error) {
        if (!disposed) notify({ message: error.response?.data?.message ?? 'Unable to change source monitoring.', type: 'error' });
    } finally { tierOneBusy[row.key] = false; }
}
const tierOneSeasons = computed(() => (tierOne.value.seasons ?? []).map(season => String(season.season)).sort());
const tierOneInitialSeason = computed(() => {
    if (sourceFocusedGameId.value) return findingSeason(sourceFocusedGameId.value);
    const seasons = [...(tierOne.value.seasons ?? [])].sort((left, right) => String(left.season).localeCompare(String(right.season)));
    const affected = seasons.find(season => tierOneSource.value
        ? Number(season.sources?.[tierOneSource.value]?.fail ?? 0) + Number(season.sources?.[tierOneSource.value]?.unchecked ?? 0) + Number(season.sources?.[tierOneSource.value]?.missing ?? 0) + Number(season.sources?.[tierOneSource.value]?.partial ?? 0) > 0
        : Object.values(season.sources ?? {}).some(row => row.fail || row.unchecked || row.missing || row.partial))
        ?? seasons.find(season => season.assessed < season.total);
    return String(affected?.season ?? tierOneSeasons.value.at(-1) ?? '');
});
const tierOneNeedsAttention = computed(() => Number(tierOne.value.unassessed ?? 0) > 0
    || tierOneRows.value.some(row => row.partial || row.missing || row.fail || row.unchecked));
const layerDefinitions = [
    { key: 'sources', name: 'Tier 1 – External Ingestion', description: 'Ingested game sources and shared references. Coverage and quality are checked separately.' },
    { key: 'facts', name: 'Tier 2 – Summarized Facts', description: 'Processed game facts, summaries and on-ice records verified against their stored sources.' },
    { key: 'inputs', name: 'Calculation inputs', description: 'Recorded availability of strictly prior player and team history in each window.' },
    { key: 'calculated', name: 'Calculated values', description: 'Rates and recorded league averages, ranks and comparison values.' },
    { key: 'stored', name: 'Stored pregame data', description: 'Expected team, player and goalie snapshots and required metric rows.' },
];
const healthLayers = computed(() => layerDefinitions.map(layer => {
    const activity = pregame.value?.layer_activity?.[layer.key] ?? { available: false, workers: [] };
    const available = !activityUnavailable.value && activity.available;
    return { ...layer, summary: tierSummary(layer.key), data: dataHealth.value.layers?.[layer.key] ?? {}, activity: { ...activity, available,
        workers: (activity.workers ?? []).filter(worker => layer.key !== 'sources'
            || ['ImportBoxscoreNhlJob', 'ImportPbpNhlJob', 'ImportShiftsNhlJob'].includes(worker.job))
            .map(worker => available ? worker : { ...worker, state: 'unknown' }) } };
}).filter(layer => ['sources', 'facts'].includes(layer.key)).concat([{
    key: 'hygiene', name: 'Tier 3 – Pregame Hygiene',
    description: '',
    data: dataHealth.value.hygiene ?? {}, activity: { workers: [], available: true }, summary: tierSummary('hygiene'),
}]));
const hygieneConfirmation = ref(null);
function hygieneLimits(overrides = {}) {
    return Object.fromEntries(['players', 'teams', 'goalies', 'league', 'rankings', 'travel'].map(key => [key,
        overrides[key] ?? goalAreas.value.find(area => area.key === key)?.worker_limit ?? 0]));
}
function allocateHygiene({ area, limit }) {
    mutate('put', pregame.value.goals_url, { areas: hygieneLimits({ [area]: limit }), hygiene: true, hygiene_start: limit > 0 });
}
function playHygiene() {
    mutate('put', pregame.value.goals_url, { areas: hygieneLimits({ players: 6, teams: 1, goalies: 2, league: 1, rankings: 1, travel: 1 }), hygiene: true, hygiene_start: true });
}
function pauseHygiene() {
    mutate('put', pregame.value.goals_url, { areas: Object.fromEntries(Object.keys(hygieneLimits()).map(key => [key, 0])), hygiene: true });
}
function repairHygiene(sample) {
    if (hygieneConfirmation.value !== sample.game_id) { hygieneConfirmation.value = sample.game_id; return; }
    mutate('post', pregame.value.repair_url, { hygiene_game_id: sample.game_id,
        hygiene_checked_at: dataHealth.value.hygiene?.checked_at ?? pregame.value.health_snapshot?.checked_at }, () => { hygieneConfirmation.value = null; });
}
function inspectHygiene(key) {
    const area = goalAreas.value.find(row => row.key === key);
    if (area) investigateArea(area);
}
function tierSummary(key) {
    if (key === 'hygiene') {
        const health = dataHealth.value.hygiene ?? {};
        return { complete: health.complete_pct ?? null, confirmed: health.confirmed_pct ?? null, errors: health.error_pct ?? null,
            status: !activityUnavailable.value && lastActivity.value?.source_id === pregame.value?.source?.id
                && goalAreas.value.some(area => area.workers?.length) ? 'Checking'
                : health.assessment_complete === false ? 'Assessing' : health.fail > 0 ? 'Needs attention'
                : !health.version ? 'Not assessed' : health.population_unknown_games > 0 ? 'Unverified population'
                    : health.unknown > 0 ? 'Unconfirmed' : 'Complete' };
    }
    const dataset = key === 'sources' ? tierOne.value : key === 'facts' ? tierTwo.value : null;
    if (dataset === null) {
        const data = dataHealth.value.layers?.[key] ?? {};
        const workers = pregame.value?.layer_activity?.[key];
        return { complete: data.complete_pct ?? null, confirmed: null, errors: null,
            status: !activityUnavailable.value && workers?.available && workers.workers?.some(worker => worker.state === 'running')
                ? 'Checking' : data.complete_pct == null ? 'Not assessed' : data.complete_pct === 100 ? 'Complete' : 'Needs attention' };
    }
    const rows = key === 'sources' ? tierOneRows.value : factRows.value;
    const total = Number(dataset.total);
    // Each game has several independent checks. Aggregate check rates by their
    // full population, including unchecked games, rather than averaging seasons.
    const checkPercent = field => total > 0 && rows.some(row => Number(row.assessed) > 0)
        && rows.every(row => row[field] != null)
        ? Math.floor(1000 * rows.reduce((sum, row) => sum + Number(row[field]), 0) / (total * rows.length)) / 10 : null;
    const confirmed = checkPercent('pass');
    const errors = checkPercent('fail');
    const complete = dataset.total != null && dataset.complete_games != null && total > 0 && rows.some(row => Number(row.assessed) > 0)
        ? Math.floor(1000 * Number(dataset.complete_games) / total) / 10 : null;
    const monitors = Object.values(dataset.monitors ?? {});
    const status = monitors.some(monitor => monitor.workers > 0 && monitor.status === 'checking') ? 'Checking'
        : monitors.some(monitor => monitor.status === 'pausing') ? 'Pausing'
        : monitors.some(monitor => monitor.status === 'error') ? 'Error'
        : monitors.some(monitor => monitor.enabled && monitor.status === 'queued') ? 'Queued'
        : errors > 0 ? 'Needs attention' : complete == null ? 'Not assessed'
        : complete < 100 || (confirmed != null && confirmed < 100) ? 'Needs attention'
        : monitors.some(monitor => monitor.enabled) ? 'Monitoring' : 'Complete';
    return { complete, confirmed, errors, status };
}
const selectedHealthLayer = computed(() => dataHealth.value.layers?.[healthLayer.value] ?? (healthLayer.value === 'stored' ? dataCompleteness.value : {}));
const selectedHealthLayerName = computed(() => layerDefinitions.find(layer => layer.key === healthLayer.value)?.name ?? 'Stored pregame data');
const hasHealthGaps = computed(() => healthLayers.value.some(layer => layer.key === 'sources' ? tierOneNeedsAttention.value
    : layer.key === 'facts' ? factRows.value.some(row => row.confirmed_pct !== 100 || row.coverage_pct !== 100)
    : layer.key === 'hygiene' ? !layer.data.version || layer.data.fail > 0 || layer.data.unknown > 0 || layer.data.population_unknown_games > 0
    : Number(layer.data.partial_games ?? 0) + Number(layer.data.missing_games ?? 0) + Number(layer.data.unknown_games ?? 0) > 0));
const hasDataGaps = computed(() => Number(dataCompleteness.value.partial_games ?? 0) + Number(dataCompleteness.value.missing_games ?? 0) > 0);
const completenessFilter = ref('all');
const sampleConfirmation = ref(null);
watch(() => pregame.value?.counts_checked_at, () => { sampleConfirmation.value = null; });
const healthDate = value => value ? new Date(`${value}T12:00:00Z`).toLocaleDateString('en-CA', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'America/Toronto' }) : 'Not verified';
const panelModel = ref(null);
watch(() => props.models, rows => {
    if (panel.value !== 'actions' || !panelModel.value) return;
    const current = rows.find(model => model.id === panelModel.value.id);
    if (current) panelModel.value = current;
});
const busy = ref(false);
const loading = ref(false);
const failure = ref('');
const errors = ref({});
const inspectResult = ref(null);
const metricSort = ref('metric_key');
const metricDescending = ref(false);
const metricRows = computed(() => [...(inspectResult.value?.metrics ?? [])].sort((a, b) =>
    String(metricSort.value === 'context' ? contextLabel(a) : a[metricSort.value] ?? '').localeCompare(String(metricSort.value === 'context' ? contextLabel(b) : b[metricSort.value] ?? ''), undefined, { numeric: true }) * (metricDescending.value ? -1 : 1)));
function contextLabel(metric) {
    const id = metric.team_context_id ?? metric.player_context_id;
    const context = inspectResult.value?.contexts.find(item => item.id === id);
    return context?.nhl_player_id ? `Player ${context.nhl_player_id} · team ${context.nhl_team_id}` : `Team ${context?.nhl_team_id ?? '—'}`;
}
function orderMetric(key) { metricDescending.value = metricSort.value === key ? !metricDescending.value : false; metricSort.value = key; }
const confirmation = ref(null);
const replacementRunId = ref(null);
const createForm = reactive({ name: '', model_version: 'sat_v2', train_season_ids: [], test_season_id: '', projection_season_id: '', notes: '' });
const settings = reactive({ frequency_hours: 24, start_time: '06:00', include_update_pregame: true });
const limits = reactive({ league: 4, context: 2 });
const areaLimits = reactive({ players: 1, teams: 1, goalies: 1, league: 1, rankings: 1, travel: 1 });
const selectedAreaKey = ref(null);
const inspector = reactive({ game_id: '', entity: 'team', metric: '' });
const number = value => value == null ? '—' : Number(value).toLocaleString();
const time = value => !value || !Number.isFinite(Date.parse(value)) ? '—' : new Date(value).toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
const label = value => String(value ?? 'unavailable').replaceAll('_', ' ').replace(/^./, letter => letter.toUpperCase());
const healthLabels = { recorded: 'Coverage recorded', attention: 'Needs attention', incomplete: 'Incomplete', unavailable: 'Source unavailable' };
const healthLabel = computed(() => pregame.value?.health_snapshot?.available === false ? 'Awaiting assessment' : healthLabels[pregame.value?.health]);
const tone = state => state === 'idle' ? 'text-slate-300 bg-slate-500/10' : ['failed', 'attention', 'expired', 'blocked', 'outdated'].includes(state) ? 'text-red-300 bg-red-400/10'
    : ['running', 'working', 'queued', 'claimed', 'updating'].includes(state) ? 'text-sky-300 bg-sky-400/10'
        : ['paused', 'pausing', 'stopped', 'incomplete', 'unavailable', 'waiting', 'unconfirmed', 'unknown', 'unassessed', 'assessing'].includes(state) ? 'text-amber-300 bg-amber-400/10' : 'text-emerald-300 bg-emerald-400/10';
const modelValue = (model, key) => key === 'train' ? model.train.join(', ') : key === 'training' ? model.training?.excluded_rate ?? -1 : model[key] ?? '';
const orderedModels = computed(() => props.models.filter(model => [model.name, model.version, model.train.join(' ')].join(' ').toLowerCase().includes(search.value.toLowerCase()))
    .sort((a, b) => String(modelValue(a, sort.value)).localeCompare(String(modelValue(b, sort.value)), undefined, { numeric: true }) * (descending.value ? -1 : 1)));
const streams = computed(() => [...(pregame.value?.workstreams ?? [])].sort((a, b) => String(a[streamSort.value] ?? '').localeCompare(String(b[streamSort.value] ?? ''), undefined, { numeric: true }) * (streamDescending.value ? -1 : 1)));
const pilotModel = computed(() => {
    const model = props.models.find(item => item.id === pregame.value?.source?.id);
    return model ? { ...model, automation: pregame.value.automation ?? model.automation }
        : pregame.value?.source ? { ...pregame.value.source, automation: pregame.value.automation } : null;
});
const pilot = computed(() => pregame.value?.source);
const run = computed(() => pregame.value?.run);
const rebuiltPercent = computed(() => run.value?.rebuilt_pct ?? (run.value?.total > 0
    ? Math.round(1000 * Number(run.value.completed ?? 0) / run.value.total) / 10 : run.value?.status === 'completed' ? 100 : null));
const managedGoals = computed(() => pregame.value?.workstream_goals?.available === true);
const goalAreas = computed(() => (pregame.value?.workstream_goals?.areas ?? []).map(area => ({
    counts: {}, workers: [], blockers: [], worker_limit: 0, ...area,
})));
const selectedArea = computed(() => goalAreas.value.find(area => area.key === selectedAreaKey.value));
const sourceRepairs = computed(() => pregame.value?.source_repairs ?? []);
const diagnoses = computed(() => pregame.value?.diagnoses ?? []);
const diagnosisEvidence = evidence => Object.entries(evidence).map(([key, value]) => {
    const names = { player_id: 'NHL player', player_name: 'Player', available_strength_seconds: 'Available exposure (seconds)', event_id: 'Event', team_id: 'NHL team', side: 'Venue',
        boxscore_rows: 'Boxscore rows', active_goalie_ids: 'Active goalies in boxscore',
        positive_toi_summary_ids: 'Participants with summary TOI', summary_toi_seconds: 'Summary TOI (seconds)',
        imported_shift_seconds: 'Imported shift seconds', shot_attempt_facts: 'Shot facts',
        situation_code: 'Provider manpower', stored_strength: 'Stored strength', manpower_strength: 'Skater-only strength',
        matching_exposure_seconds: 'Matching strength exposure (seconds)' };
    return `${names[key] ?? label(key)}: ${Array.isArray(value) ? value.join(', ') || 'none' : value && typeof value === 'object' ? Object.entries(value).map(([strength, seconds]) => `${strength} ${seconds}`).join(', ') : value ?? 'unavailable'}`;
}).join(' · ');
function repairDiagnosis(diagnosis) {
    mutate('post', pregame.value.repair_url, { issue_code: diagnosis.code, run_id: diagnosis.run_id });
}
const sourceRepairCounts = computed(() => ({ total: sourceRepairs.value.length,
    repaired: sourceRepairs.value.filter(game => game.state === 'repaired').length,
    imported: sourceRepairs.value.filter(game => game.imported).length,
    failed: sourceRepairs.value.filter(game => game.state === 'failed').length }));
const repairStep = state => ({ queued: 'Queued', discovering: 'Discovering', importing: 'Importing',
    building_context: 'Building context', repaired: 'Repaired', failed: 'Failed', paused: 'Paused' }[state] ?? label(state));
const active = computed(() => (buildTimings.value?.selected?.provisional && buildTimings.value?.selected?.requested_at && !['stopped', 'failed', 'paused'].includes(buildTimings.value.selected.status)) || ['queued', 'running'].includes(prerequisiteResolution.value?.pregame?.status) || gameRepairs.value.some(row => row.status === 'passed' && row.pregame?.state !== 'complete' && row.pregame?.run_status === 'running') || gameRepairs.value.some(row => ['queued', 'running', 'checking', 'waiting', 'waiting_import', 'pausing'].includes(row.status)) || Object.values(tierTwo.value.monitors ?? {}).some(monitor => ['queued', 'checking', 'pausing'].includes(monitor.status)
    || ['queued', 'running'].includes(monitor.automatic_repair?.status))
    || goalAreas.value.some(area => ['working', 'queued', 'assessing', 'outdated'].includes(area.state)) || (fleet.value.busy ?? 0) > 0
    || (fleet.value.queues ?? []).some(queue => queue.ready > 0) || (pregame.value?.worker_activity?.workers ?? []).some(worker => worker.state === 'running') || props.models.some(model => model.status === 'running' || ['queued', 'running', 'pausing'].includes(model.pregame?.status)) || ['queued', 'running', 'pausing'].includes(run.value?.status));
const lastExecutions = ref(null);
watch(() => [pregame.value?.source?.id, pregame.value?.worker_activity], ([source, activity], previous) => {
    if (source !== previous?.[0]) lastExecutions.value = null;
    if (source && activity?.available) lastExecutions.value = activity;
}, { immediate: true });
const executionAvailable = computed(() => !activityUnavailable.value && (managedGoals.value && !pregame.value?.workstream_goals?.legacy_active || pregame.value?.worker_activity?.available === true));
const executions = computed(() => {
    const latest = new Map();
    const observed = managedGoals.value ? goalAreas.value.flatMap(area => area.workers)
        .concat(pregame.value?.workstream_goals?.legacy_active ? (lastExecutions.value?.workers ?? []).map(worker => ({ ...worker, pool: 'legacy' })) : [])
        : lastExecutions.value?.workers ?? [];
    for (const worker of observed.filter(Boolean)) {
        const key = `${worker.server}:${worker.pid}`;
        const previous = latest.get(key);
        if (!previous || Date.parse(worker.started_at) > Date.parse(previous.started_at)
            || (worker.started_at === previous.started_at && Number(worker.attempt) >= Number(previous.attempt))) latest.set(key, worker);
    }
    return [...latest.values()].map(worker => executionAvailable.value ? worker : { ...worker, state: 'unknown' });
});
const runningWorkers = computed(() => executionAvailable.value ? executions.value.filter(worker => worker.state === 'running').length : null);
const runActive = computed(() => ['queued', 'running', 'pausing'].includes(run.value?.status));
const executionPool = worker => worker.pool ?? (['CalculateNhlPregameLeagueBatchJob', 'CalculateNhlPregameContextRunDayLeagueAveragesJob'].includes(worker.job) ? 'league'
    : ['BuildNhlPregameContextGameJob', 'BuildNhlPregameContextDayJob', 'BuildNhlPregameContextDayBatchJob', 'CalculateNhlPregameContextLeagueMetricsJob', 'CompareNhlPregameContextRunDayJob'].includes(worker.job) ? 'context' : 'coordination');
const poolRows = computed(() => {
    if (!pilot.value) return [];
    if (managedGoals.value) {
        const rows = goalAreas.value.map(area => ({ ...area, description: area.goal, state: area.state === 'complete' ? 'idle' : area.state,
            workers: executions.value.filter(worker => executionPool(worker) === area.key),
            running: executions.value.filter(worker => executionPool(worker) === area.key && worker.state === 'running').length,
            complete: area.completed, categories: streams.value.filter(stream => stream.key === area.key),
            progressPercent: area.total > 0 ? 100 * area.completed / area.total : null,
            showProgress: area.remaining > 0 && area.total > 0, managed: true }));
        const legacy = executions.value.filter(worker => executionPool(worker) === 'legacy');
        if (legacy.length) rows.push({ key: 'legacy', name: 'Existing maintenance', description: 'Finishing its original checkpoints before area scheduling starts',
            workers: legacy, running: legacy.filter(worker => worker.state === 'running').length, state: 'working', categories: [], managed: false });
        return rows;
    }
    const rows = [{ key: 'league', name: 'League averages', description: 'League baselines and reference populations' },
        { key: 'context', name: 'Pregame context', description: 'Players · Teams · Goalies · Rankings · Travel' }];
    if (executions.value.some(worker => executionPool(worker) === 'coordination')) rows.push({ key: 'coordination', name: 'Coordination', description: 'Select games and schedule the next tasks' });
    return rows.map(row => {
        const workers = executions.value.filter(worker => executionPool(worker) === row.key);
        const running = workers.filter(worker => worker.state === 'running').length;
        const complete = Number(run.value?.stages?.[row.key] ?? 0);
        const total = Number(run.value?.stages?.total ?? 0);
        const claims = (pregame.value?.workers ?? []).filter(claim => claim.stage === row.key);
        let state = 'idle';
        if (running > 0) state = 'working';
        else if (!executionAvailable.value || workers.some(worker => ['unknown', 'unconfirmed'].includes(worker.state))) state = 'unknown';
        else if (run.value?.status === 'paused') state = 'paused';
        else if (run.value?.status === 'failed' || claims.some(claim => claim.state === 'expired')) state = 'blocked';
        else if (run.value?.status === 'pausing') state = 'pausing';
        else if (runActive.value && (!total || complete < total)) state = 'queued';
        else if ((row.key === 'context' && run.value?.excluded > 0) || (row.key === 'league' && run.value?.source_blocked_days > 0)) state = 'blocked';
        return { ...row, workers, running, claims, state, complete, total,
            categories: streams.value.filter(stream => stream.stage === row.key),
            showProgress: row.key !== 'coordination' && runActive.value && total > 0 && complete < total };
    });
});
const elapsed = (start, end = null) => {
    if (!start || !Number.isFinite(Date.parse(start))) return '—';
    const seconds = Math.max(0, Math.floor(((end ? Date.parse(end) : Date.now()) - Date.parse(start)) / 1000));
    if (!Number.isFinite(seconds)) return '—';
    if (seconds >= 3600) return `${Math.floor(seconds / 3600)}h ${Math.floor(seconds % 3600 / 60)}m`;
    if (seconds >= 60) return `${Math.floor(seconds / 60)}m ${seconds % 60}s`;
    return `${seconds}s`;
};
const stagePercent = stage => run.value?.stages?.total > 0 ? Math.min(100, 100 * Number(run.value.stages[stage] ?? 0) / run.value.stages.total) : null;
const canUpdate = computed(() => pilot.value && pregame.value?.workstream_goals?.available !== false && !['queued', 'running', 'pausing', 'paused'].includes(run.value?.status));
const issueAction = computed(() => run.value?.replaceable_outdated_repair ? 'replace'
    : ['paused', 'pausing'].includes(run.value?.status) || (run.value?.retryable && !diagnoses.value.length) ? 'resume' : 'repair');
const issueActionLabel = computed(() => issueAction.value === 'replace'
    ? confirmation.value === 'replace' ? 'Confirm replacement' : 'Replace outdated repair'
    : issueAction.value === 'resume' ? 'Continue repair' : runActive.value ? 'Repair in progress' : repairLabel.value);
const canRepairIssue = computed(() => pilot.value && primaryIssues.value.length > 0
    && (issueAction.value === 'replace' && managedGoals.value || issueAction.value === 'resume' || canUpdate.value));
watch(() => [run.value?.id, run.value?.replaceable_outdated_repair], () => {
    if (confirmation.value === 'replace') confirmation.value = null;
    replacementRunId.value = null;
});
const heroCards = computed(() => [
    { label: 'Total Models', icon: 'models', value: props.headerSummary.total ?? props.models.length },
    { label: 'Research', icon: 'research', value: props.headerSummary.research, help: 'Models with a Test season in the current registry filter' },
    { label: 'Production', icon: 'production', value: props.headerSummary.production, help: 'Models without a Test season in the current registry filter' },
    { label: 'Best Test Corr.', icon: 'check', value: props.headerSummary.best_test_correlation == null ? null : `${props.headerSummary.best_test_correlation}%`, help: 'Unavailable until a comparable correlation is recorded' },
    { label: 'Avg. Lift', icon: 'trend', value: props.headerSummary.average_lift == null ? null : `${props.headerSummary.average_lift}%`, sublabel: '(vs. Baseline)', help: 'Unavailable until a comparable baseline lift is recorded' },
]);
const seasonCoverage = computed(() => (pregame.value?.coverage ?? []).map(season => ({ ...season,
    scope: 'Season', season_label: season.season_label ?? `${String(season.season).slice(0, 4)}–${String(season.season).slice(6, 8)}`,
    missing: Math.max(0, Number(season.games) - Number(season.covered)),
})));
const coverageGaps = computed(() => seasonCoverage.value.filter(season => season.missing > 0));
const primaryCoverageGaps = computed(() => coverageGaps.value.filter(season => season.maintenance_model_id == null || season.maintenance_model_id === pilot.value?.id));
const healthCoverage = computed(() => seasonCoverage.value);
const sharedCoverage = computed(() => seasonCoverage.value.reduce((counts, season) => ({ covered: counts.covered + Number(season.covered), games: counts.games + Number(season.games) }), { covered: 0, games: 0 }));
const inventorySources = computed(() => pregame.value?.inventory?.sources ?? []);
const primaryIssues = computed(() => (pregame.value?.issues ?? []).filter(issue => issue.maintenance_model_id == null || issue.maintenance_model_id === pilot.value?.id));
const supplementalOnlyGap = computed(() => coverageGaps.value.length > 0 && !primaryCoverageGaps.value.length && !primaryIssues.value.length);
const repairLabel = computed(() => {
    const missing = primaryCoverageGaps.value.reduce((total, season) => total + season.missing, 0);
    return missing ? `Repair ${number(missing)} missing Sep2026 game${missing === 1 ? '' : 's'}` : 'Repair Sep2026 source';
});
const healthReasons = computed(() => Object.entries(selectedHealthLayer.value.reasons ?? (healthLayer.value === 'stored' ? dataHealth.value.reasons : {}) ?? {}).map(([code, evidence]) => ({ code, ...evidence,
    samples: (evidence.samples ?? []).filter(sample => completenessFilter.value === 'all' || sample.status === completenessFilter.value),
})).filter(reason => completenessFilter.value === 'all' || reason.samples.length));
const reasonText = {
    source_presence: ['Missing imported source data', 'Run a Full source import for this source game, then reassess dependent context.'],
    history_sources: ['Historical inputs are incomplete', 'Repair the historical source games in Source data before rebuilding this target game’s context.'],
    input_evidence: ['Input readiness is not recorded', 'Rebuild this game’s context to record its history-window readiness. Unknown does not mean its raw inputs are absent.'],
    participant_evidence: ['Expected participants are not established', 'Import the official participants or derived summaries before certifying every saved player row.'],
    calculation_context: ['Calculation results are missing', 'Build the missing team or player context and its calculated values.'],
    comparisons: ['Recorded comparisons are incomplete', 'Refresh the league references, rankings and deltas for this source context.'],
    comparison_evidence: ['Comparison availability is unknown', 'League-reference evidence is absent. Refresh comparisons; this does not mean the stored metric rows are missing.'],
    team_context: ['Missing team snapshots', 'Build the affected source games’ pregame context.'],
    player_context: ['Missing player context or participants', 'Check game summaries, then build the missing player context in its source.'],
    goalie_context: ['Missing goalie participants', 'Import the completed game summaries for both teams, then rebuild their goalie context.'],
    metric_rows: ['Missing required metric rows', 'Rebuild context for the listed game and source. The missing windows, strengths and metrics are listed below.'],
    metric_values: ['Historical metric data is unavailable', 'Check the source blockers and import missing historical results before rebuilding this context. Zero history or exposure alone is allowed.'],
    metric_presence: ['Missing calculated metric rows', 'Rebuild the affected source context and its comparisons.'],
    source_warning: ['Source evidence is incomplete', 'Inspect the source game’s recorded blockers and repair those sources first.'],
    verification: ['Facts need verification', 'Stored facts exist, but their source audit or comparison checkpoint is not verified.'],
    source_outdated: ['Source results changed', 'Refresh affected source context after the recorded source changes.'],
};
function sourceWorkers(id) {
    if (activityUnavailable.value) return 'Worker activity unavailable';
    const activity = pregame.value?.inventory_activity?.find(source => source.source_id === id);
    if (!activity?.available || Number(id) === Number(pilot.value?.id) && managedGoals.value && !executionAvailable.value) return 'Worker activity unavailable';
    const workers = activity.workers.concat(Number(id) === Number(pilot.value?.id) ? executions.value : []);
    return `${new Set(workers.filter(worker => worker.state === 'running').map(worker => `${worker.server}:${worker.pid}`)).size} workers executing`;
}
const sharedRunningWorkers = computed(() => {
    const sources = pregame.value?.inventory_activity;
    if (!sources?.length) return inventorySources.value.length > 1 ? null : runningWorkers.value;
    if (activityUnavailable.value || sources.some(source => !source.available) || managedGoals.value && !executionAvailable.value) return null;
    return new Set(sources.flatMap(source => source.workers).concat(executions.value)
        .filter(worker => worker.state === 'running').map(worker => `${worker.server}:${worker.pid}`)).size;
});
function openHealthFindings() { const first = hasDataGaps.value ? 'stored' : healthLayers.value.find(layer => layer.key === 'sources' ? tierOneNeedsAttention.value : layer.key === 'facts' ? factRows.value.some(row => row.confirmed_pct !== 100 || row.coverage_pct !== 100) : layer.data.fail > 0 || layer.data.unknown > 0)?.key ?? 'stored'; if (first === 'sources') openTierOne(); else if (first === 'facts') openTierTwo(); else openDataIssues('all', first === 'hygiene' ? 'calculated' : first); }
function openTierOne(source = '', gameId = null) {
    openPanel('tier-one'); tierOneSource.value = source; sourceFocusedGameId.value = gameId;
    if (!gameId) { findingTrail.value = []; highlightedFinding.value = null; }
}
async function navigateFinding(target, trailIndex = null) {
    if (!target?.game_id || !findingSeason(target.game_id) || ![1, 2].includes(Number(target.tier))) return;
    const valid = Number(target.tier) === 1 ? !target.dataset || Object.hasOwn(tierOneNames, target.dataset)
        : !target.dataset || factDefinitions.some(row => row.key === target.dataset);
    if (!valid) return;
    eventContext.value = null;
    if (target.origin?.area && trailIndex == null && !target.resolution) clearFindingTrail();
    const resolutionIdentity = ++prerequisiteRequest;
    pregameRepairError.value = '';
    prerequisiteResolution.value = target.resolution ?? null;
    const destination = { ...target, tier: Number(target.tier), game_id: Number(target.game_id), origin: target.origin ?? findingTrail.value[0]?.origin };
    if (trailIndex != null) findingTrail.value = findingTrail.value.slice(0, trailIndex + 1);
    else if (!findingTrail.value.some(item => item.tier === destination.tier && item.dataset === destination.dataset && item.game_id === destination.game_id)) findingTrail.value.push(destination);
    highlightedFinding.value = destination;
    if (destination.tier === 2 && !destination.dataset) {
        openTierTwo('', destination.game_id);
        prerequisiteResolution.value = { loading: true, targets: [] };
        try {
            const { data } = await axios.get(factEndpoint, { ...requestOptions, params: {
                season: findingSeason(destination.game_id), game_id: destination.game_id, resolve_prerequisite: 1 }, timeout: 15000 });
            if (disposed || resolutionIdentity !== prerequisiteRequest || panel.value !== 'tier-two'
                || factFocusedGameId.value !== destination.game_id || factSelection.value) return;
            const resolution = resolvePrerequisiteFinding(destination, data);
            prerequisiteResolution.value = resolution;
            const primary = resolution.targets[0];
            if (primary) {
                findingTrail.value.pop();
                await navigateFinding({ ...primary, origin: destination.origin, resolution });
            } else if (resolution.status === 'ready') {
                const resolved = { ...destination, detail: 'Saved source checks passed', resolution };
                findingTrail.value[findingTrail.value.length - 1] = resolved;
                highlightedFinding.value = resolved;
            }
        } catch (error) {
            if (!disposed && resolutionIdentity === prerequisiteRequest && panel.value === 'tier-two'
                && factFocusedGameId.value === destination.game_id && !factSelection.value) {
                prerequisiteResolution.value = { error: error.response?.data?.message ?? 'Unable to read this game’s saved prerequisite checks.', targets: [] };
            }
        }
        return;
    }
    const tierKey = destination.tier === 1 ? 'sources' : 'facts';
    expandedTiers[tierKey] = true;
    if (destination.tier === 1) openTierOne(destination.dataset, destination.game_id);
    else openTierTwo(destination.dataset, destination.game_id);
    await nextTick();
    const card = (destination.tier === 1 ? sourceCards : factCards).get(destination.dataset);
    await card?.expand();
    const node = card?.$el ?? document.querySelector(`[data-health-layer="${tierKey}"]`);
    node?.scrollIntoView?.({ block: 'start', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
}
function clearFindingTrail() { prerequisiteRequest++; prerequisiteResolution.value = null; findingTrail.value = []; highlightedFinding.value = null; }
function clearFactFocus() { factFocusedGameId.value = null; clearFindingTrail(); factFilter.value = 'issues'; factPage.value = 1; loadFactFindings(); }
async function returnToFinding() {
    const origin = findingTrail.value[0]?.origin;
    closePanel(); expandedTiers.hygiene = true;
    await nextTick();
    const node = origin?.area ? document.querySelector(`[data-hygiene-area="${origin.area}"]`) : document.querySelector('[data-health-layer="hygiene"]');
    node?.scrollIntoView?.({ block: 'start', behavior: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
}
function openDataIssues(status = 'all', layer = 'stored') { openPanel('repair'); completenessFilter.value = status; healthLayer.value = layer; }
function repairSample(sample, sourceId) {
    const key = `${sample.game_id}:${sourceId}`;
    if (sampleConfirmation.value !== key) { sampleConfirmation.value = key; return; }
    sampleConfirmation.value = null;
    mutate('post', pregame.value.repair_url, { data_game_id: sample.game_id, data_source_id: sourceId, health_checked_at: pregame.value.counts_checked_at, ...(healthLayer.value === 'stored' ? {} : { data_layer: healthLayer.value }) });
}
function sourceName(id) { return inventorySources.value.find(source => source.id === id)?.name ?? props.models.find(model => model.id === id)?.name ?? `Source #${id}`; }
function sourceActions(id) { const model = props.models.find(item => item.id === id); if (model) openPanel('actions', model); }
function inspectSample(sample) { inspector.game_id = sample.game_id; inspector.entity = 'player'; openPanel('inspector'); inspect(); }
function trendFindingSample(payload, finding) {
    const value = (payload.comparisons ?? []).find(row => row.window === finding.evidence.window && row.metric === finding.evidence.metric);
    if (!value) return 'Sample unavailable';
    const samples = [`Recent: ${value.sample?.games ?? '—'} appearances · ${value.sample?.toi_seconds ?? '—'} seconds`];
    if (payload.baseline?.historical_weight > 0) samples.push(`Historical: ${value.historical_sample?.games ?? '—'} appearances · ${value.historical_sample?.toi_seconds ?? '—'} seconds`);
    if (payload.baseline?.season_weight > 0) samples.push(`Season segment: ${value.season_sample?.games ?? '—'} appearances · ${value.season_sample?.toi_seconds ?? '—'} seconds`);
    return samples.join(' · ');
}
function inspectTrends(gameId) { inspector.game_id = gameId; inspector.entity = 'player'; inspector.metric = 'trends'; openPanel('inspector'); inspect(); }
function metricSource(metric) { return inspectResult.value?.source_models?.find(source => source.id === Number(metric.source_model_id))?.name ?? `#${metric.source_model_id ?? '—'}`; }
const claimLimit = computed(() => Number(pregame.value?.limits?.league ?? 0) + Number(pregame.value?.limits?.context ?? 0));
const assignedLimit = computed(() => managedGoals.value ? goalAreas.value.reduce((total, area) => total + area.worker_limit, 0) : claimLimit.value);
const liveClaims = computed(() => managedGoals.value
    ? goalAreas.value.reduce((total, area) => total + Number(area.counts.claimed ?? 0) + Number(area.counts.working ?? 0), 0)
    : (pregame.value?.workers ?? []).filter(item => item.state === 'claimed').length);
const claimUse = computed(() => assignedLimit.value ? Math.round(100 * (managedGoals.value ? goalAreas.value.reduce((total, area) => total + area.workers.length, 0) : liveClaims.value) / assignedLimit.value) : null);
const dateMonths = computed(() => {
    const groups = new Map();
    for (const day of pregame.value?.dates ?? []) {
        const key = day.date.slice(0, 7);
        if (!groups.has(key)) groups.set(key, { key, label: new Date(`${day.date}T12:00:00Z`).toLocaleDateString('en', { month: 'short', year: 'numeric', timeZone: 'UTC' }), days: [] });
        groups.get(key).days.push(day);
    }
    return [...groups.values()];
});
const dateState = day => day.covered >= day.games ? 'bg-emerald-500' : day.covered > 0 ? 'bg-amber-400' : 'bg-slate-600';
const shortDate = value => value ? new Date(String(value).slice(0, 10) + 'T12:00:00Z').toLocaleDateString('en', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' }) : '—';
const definitions = [
    ['Player context', 'Prior player results across last game, L5, L10, L20, last season, season-to-date and explicitly defined historical periods. Strength and measure remain explicit.'],
    ['Team context', 'Each team’s own history, separate opponent history and target-game orientation.'],
    ['League comparisons', 'League average, population, rank and signed/absolute/percentage differences for the same metric, window and strength.'],
    ['Freshness', 'The statistical source cutoff, not the time a historical snapshot was rebuilt. Historical coverage is separate from readiness for today’s games.'],
    ['Coverage', 'The season counts below verify both team snapshots. They do not certify every player, goalie, source or metric.'],
    ['Worker allocations', 'Maximum simultaneous tasks in each enrolled area. Legacy runs retain league/context date claims. These controls neither provision nor stop Horizon worker processes.'],
];
let disposed = false;
let timer;
let refreshing = false;
const controller = new AbortController();
const requestOptions = { headers: { 'X-DIQ-SAT-Workspace': '1' }, signal: controller.signal };
function changeTab(value) {
    tab.value = value;
    const url = new URL(window.location.href); url.searchParams.set('tab', value); window.history.replaceState({}, '', url);
}
function order(key) { descending.value = sort.value === key ? !descending.value : false; sort.value = key; }
function orderStream(key) { streamDescending.value = streamSort.value === key ? !streamDescending.value : false; streamSort.value = key; }
function filterStatus(event) { router.get(base, { status: event.target.value, tab: tab.value }, { preserveState: true, preserveScroll: true }); }
function schedule() { if (!disposed) { clearTimeout(timer); timer = setTimeout(poll, active.value ? 5000 : 30000); } }
function refresh() {
    if (disposed || refreshing) return;
    refreshing = true;
    if (tab.value === 'pregame') {
        Promise.allSettled([loadHealth(), loadActivity(), loadGameRepairs(), refreshFocusedPrerequisites()]).finally(() => { refreshing = false; schedule(); });
        return;
    }
    router.reload({ only: ['models', 'pagination', 'headerSummary'], preserveState: true, preserveScroll: true, showProgress: false,
        onFinish: () => { refreshing = false; schedule(); }, onError: () => { if (!lastHealth.value) healthFailure.value = 'Unable to load pregame health. Try again.'; } });
}
function poll() { if (document.hidden) { schedule(); return; } refresh(); }
async function loadHealth() {
    if (healthLoading.value || disposed) return;
    healthLoading.value = true; healthFailure.value = '';
    try {
        const { data } = await axios.get(`${base}/pregame/health`, { ...requestOptions, timeout: 15000 });
        if (!data || !Object.prototype.hasOwnProperty.call(data, 'source')) throw new Error('Invalid health response.');
        if (!disposed) {
            lastHealth.value = data;
            if (panel.value === 'tier-two' && !factLoading.value && !factRepairBusy.value) loadFactFindings();
        }
    } catch {
        if (!disposed && !lastHealth.value) healthFailure.value = 'Unable to load pregame health. Try again.';
    } finally { if (!disposed) healthLoading.value = false; }
}
async function loadActivity() {
    if (activityLoading || disposed) return;
    activityLoading = true;
    const requestedRun = timingRunId.value;
    const requestedPage = timingPage.value;
    try {
        const { data } = await axios.get(`${base}/pregame/activity`, { ...requestOptions, timeout: 15000,
            params: { ...(requestedRun ? { timing_run_id: requestedRun } : {}), timing_page: requestedPage } });
        if (!disposed && data?.source_id != null && requestedRun === timingRunId.value && requestedPage === timingPage.value) {
            lastActivity.value = data; activityUnavailable.value = false;
        }
    } catch { if (!disposed) activityUnavailable.value = true; }
    finally {
        activityLoading = false;
        if (!disposed && (requestedRun !== timingRunId.value || requestedPage !== timingPage.value)) loadActivity();
    }
}
function loadInitialHealth() { if (!pregame.value) loadHealth(); if (!lastActivity.value) loadActivity(); loadGameRepairs(); }
watch(tab, value => { if (value === 'pregame') loadInitialHealth(); });
onMounted(() => { tierViewport?.addEventListener('change', updateTierViewport); schedule(); if (tab.value === 'pregame') loadInitialHealth(); });
onBeforeUnmount(() => { tierViewport?.removeEventListener('change', updateTierViewport); disposed = true; clearTimeout(timer); controller.abort(); });
function closePanel() { if (busy.value) return; prerequisiteRequest++; prerequisiteResolution.value = null; eventContext.value = null; panel.value = null; panelModel.value = null; failure.value = ''; errors.value = {}; }
function openPanel(value, model = null) { healthLayer.value = 'stored'; completenessFilter.value = 'all'; sampleConfirmation.value = null; panel.value = value; panelModel.value = model; failure.value = ''; errors.value = {}; confirmation.value = null; }
async function mutate(method, url, data = {}, after = null) {
    if (busy.value) return;
    busy.value = true; failure.value = ''; errors.value = {};
    try {
        const response = await axios[method](url, data, requestOptions);
        if (disposed) return;
        notify({ type: 'success', message: response.data.message ?? 'Saved.' });
        if (after) after(response.data);
        refresh();
    } catch (error) {
        if (disposed) return;
        errors.value = error.response?.data?.errors ?? {};
        failure.value = Object.values(errors.value).flat()[0] ?? error.response?.data?.message ?? 'The request could not be saved. Please try again.';
        notify({ type: 'error', message: failure.value });
    } finally { busy.value = false; }
}
function actionHref(action) { return action.url + (Object.keys(action.data ?? {}).length ? `?${new URLSearchParams(action.data)}` : ''); }
function modelAction(action) {
    if (!action.enabled || busy.value) return;
    if (action.link) { window.location.assign(actionHref(action)); return; }
    if (['Build Pregame', 'Eval SAT', 'Eval SOG', 'Build Predictions'].includes(action.label) && confirmation.value !== action.label) { confirmation.value = action.label; return; }
    confirmation.value = null; mutate('post', action.url, action.data);
}
function pilotAction(action) {
    if (!pilot.value) return;
    if (action === 'replace') {
        if (confirmation.value !== 'replace' || replacementRunId.value !== run.value?.id) {
            confirmation.value = 'replace'; replacementRunId.value = run.value?.id;
            return;
        }
        mutate('post', pregame.value.replace_url, { run_id: replacementRunId.value, confirmed: true }, () => {
            confirmation.value = null; replacementRunId.value = null;
        }).then(() => { if (failure.value) refresh(); });
        return;
    }
    if (['build', 'stop'].includes(action) && confirmation.value !== action) { openPanel('maintenance'); confirmation.value = action; return; }
    confirmation.value = null;
    mutate('post', action === 'repair' ? (pregame.value.repair_url ?? `${base}/pregame/repair`) : `${base}/${pilot.value.id}/context/${action}`);
}
async function openSettings(model) {
    if (!model || loading.value) return;
    openPanel('automation', model); loading.value = true;
    const identity = model.id;
    try {
        const { data } = await axios.get(model.automation?.settings_url ?? `${base}/${identity}/context/auto-sync`, requestOptions);
        if (!disposed && panel.value === 'automation' && panelModel.value?.id === identity) Object.assign(settings, { frequency_hours: data.frequency_hours, start_time: data.start_time, include_update_pregame: data.include_update_pregame });
    } catch { if (!disposed) failure.value = 'Unable to load automation settings. Close and reopen to retry.'; }
    finally { loading.value = false; }
}
function toggleAutomation(model) { mutate('patch', model.automation.toggle_url, { enabled: !model.automation.enabled }, data => {
    if (panelModel.value?.id === model.id) panelModel.value = { ...panelModel.value, automation: { ...model.automation, enabled: data.enabled } };
}); }
function workerPanel() {
    Object.assign(limits, pregame.value?.limits ?? {});
    for (const area of goalAreas.value) areaLimits[area.key] = area.worker_limit;
    openPanel('workers');
}
function allocateArea(area, value) {
    if (busy.value) return;
    const areas = Object.fromEntries(goalAreas.value.map(item => [item.key, item.key === area.key ? Number(value) : item.worker_limit]));
    mutate('put', pregame.value.goals_url, { areas });
}
function investigateArea(area) { selectedAreaKey.value = area.key; openPanel('area'); }
async function inspect() {
    if (busy.value || !pregame.value?.inspector_url) return;
    busy.value = true; failure.value = ''; inspectResult.value = null;
    try {
        const { data } = await axios.get(pregame.value.inspector_url, { ...requestOptions,
            params: { game_id: inspector.game_id, entity: inspector.entity, ...(inspector.metric ? { metric: inspector.metric } : {}) } });
        if (!Array.isArray(data?.contexts) || !Array.isArray(data?.metrics)) throw new Error('Invalid context response.');
        if (!disposed) inspectResult.value = data;
    } catch (error) { if (!disposed) failure.value = error.response?.data?.message ?? 'Unable to inspect saved context.'; }
    finally { busy.value = false; }
}
function saveModel() { mutate('post', base, { ...createForm, test_season_id: createForm.test_season_id || null, projection_season_id: createForm.projection_season_id || null }, () => { panel.value = null; }); }
const panelTitle = computed(() => ({ create: 'Create Model', actions: panelModel.value?.name ?? 'Model actions', automation: 'Automatic Pregame Updates', workers: 'Worker allocation', area: selectedArea.value?.name ?? 'Area details', repair: 'Pregame issues', 'tier-one': 'Tier 1 – External Ingestion', 'tier-two': 'Tier 2 – Summarized Facts', maintenance: 'Maintenance options', inspector: 'Context inspector', definitions: 'Metric definitions', history: 'Maintenance history' }[panel.value] ?? 'Pregame'));
const findingHeading = computed(() => panel.value === 'tier-two' && eventContext.value ? eventContext.value.title
    : ['tier-one', 'tier-two'].includes(panel.value) ? findingTrail.value[0]?.detail : null);
const exposureFindingActive = computed(() => /^Shot strength lacks matching player exposure/.test(findingTrail.value[0]?.detail ?? '')
    || ['strength_mismatch', 'strength_exposure'].includes(findingTrail.value[0]?.origin?.issue_code));
const findingDescription = computed(() => {
    if (panel.value === 'tier-two' && eventContext.value) {
        const { game, players } = eventContext.value;
        return [...players, `${game.away} @ ${game.home}`, game.date, `Game ${game.game_id}`].join(' · ');
    }
    const root = findingTrail.value[0];
    if (!root) return '';
    const context = root.context ?? {};
    const playerId = root.origin?.player_id;
    const names = context.affected_players?.map(player => player.name || `Player ${player.nhl_player_id}`).join(', ');
    return [names || context.player_name || (playerId ? `Player ${playerId}` : context.affected_players ? 'No current unmatched player exposure' : ''),
        context.away && context.home ? `${context.away} @ ${context.home}` : '',
        context.date || root.origin?.date, `Game ${root.game_id}`].filter(Boolean).join(' · ');
});
</script>

<template>
    <Head title="SAT Models HQ" />
    <main data-page="sat-models-workspace" class="min-h-screen bg-[#07111b] pb-8 text-[#e8edf3] [font-family:Arial,Helvetica,sans-serif]">
        <div class="mx-auto max-w-screen-2xl space-y-2.5 px-3 py-2 sm:px-5 sm:py-2.5">
            <header data-sat-hq-hero class="flex flex-col gap-3 lg:flex-row lg:items-stretch">
                <div class="relative min-h-[92px] min-w-0 overflow-hidden lg:w-1/2">
                    <img :src="heroArtwork" alt="" class="pointer-events-none absolute inset-y-0 right-0 h-full w-[56%] object-cover [mask-image:linear-gradient(to_right,transparent,black_20%,black_85%,transparent)]" />
                    <div class="relative py-2">
                        <p class="flex items-center gap-2 text-[10px] font-bold uppercase tracking-wide text-[#f7c548]"><WorkspaceIcon name="models" class="size-4" />SAT MODELS HQ <span class="italic tracking-[-2px]">///</span></p>
                        <h1 class="mt-1 text-[23px] font-extrabold italic leading-tight tracking-[-0.035em] sm:text-[26px]">SAT Models Mission <span class="text-[#f7c548]">Control</span></h1>
                        <p class="mt-1 max-w-[430px] text-[10px] leading-[1.35] text-[#bec8d3]">The command center for Shot Attempts (SAT) model research, relationship discovery, evaluations, projections, and production predictions.</p>
                    </div>
                </div>
                <div class="grid grid-cols-5 gap-2 lg:w-1/2">
                    <div v-for="card in heroCards" :key="card.label" :title="card.help" class="flex min-w-0 flex-col items-center justify-center rounded-md border border-[#2b4055] bg-gradient-to-b from-[#1a293b] to-[#08121d] px-1 py-2 text-center shadow-[inset_0_1px_0_0_rgb(255_255_255_/_0.05)]">
                        <WorkspaceIcon :name="card.icon" class="mb-1 size-[19px]" :class="card.icon === 'check' ? 'text-emerald-400' : 'text-[#f7c548]'" />
                        <strong class="text-[18px] leading-5 sm:text-[20px]">{{ card.value ?? '—' }}</strong>
                        <span class="mt-0.5 text-[9px] font-medium leading-3 text-[#d4dce5]">{{ card.label }}</span><span v-if="card.sublabel" class="text-[8px] leading-3 text-slate-400">{{ card.sublabel }}</span>
                    </div>
                </div>
            </header>
            <nav aria-label="SAT workspace" class="flex items-stretch overflow-x-auto rounded-t-lg border border-[#2b4055] bg-gradient-to-b from-[#243346] to-[#14202d] px-1 text-[11px] font-semibold shadow-[inset_0_1px_0_0_rgb(255_255_255_/_0.06)]">
                <template v-for="item in navigation" :key="item.key">
                    <a v-if="item.href" :href="item.href" class="flex min-h-[37px] min-w-[120px] flex-1 items-center justify-center gap-2 whitespace-nowrap px-3 text-[#c5ceda] transition-colors duration-150 hover:bg-[#233a4d] hover:text-white motion-reduce:transition-none"><WorkspaceIcon :name="item.icon" class="size-[18px]" />{{ item.label }}</a>
                    <button v-else type="button" :disabled="item.disabled" :title="item.disabled ? 'Research workspace is not implemented yet.' : undefined" :aria-current="tab === item.key ? 'page' : undefined" class="flex min-h-[37px] min-w-[120px] flex-1 items-center justify-center gap-2 whitespace-nowrap rounded-t-md border-b-2 px-3 transition-colors duration-150 disabled:cursor-not-allowed motion-reduce:transition-none" :class="tab === item.key ? 'border-[#f7c548] bg-gradient-to-b from-[#102131] to-[#020c16] text-white' : 'border-transparent text-[#c5ceda] hover:bg-[#233a4d]'" @click="changeTab(item.key)"><WorkspaceIcon :name="item.icon" class="size-[18px]" :class="tab === item.key ? 'text-[#f7c548]' : ''" />{{ item.label }}</button>
                </template>
            </nav>

            <section v-show="tab === 'models'" aria-label="SAT models">
                <div class="mb-3 flex flex-wrap items-center gap-2"><h2 class="mr-auto text-sm font-semibold">Models</h2><input v-model="search" type="search" aria-label="Search models" placeholder="Search models" class="w-36 rounded-lg border-slate-700 bg-[#171d23] text-xs sm:w-52" /><select aria-label="Model status" :value="filters.status ?? ''" class="rounded-lg border-slate-700 bg-[#171d23] text-xs" @change="filterStatus"><option value="">All statuses</option><option v-for="state in statuses" :key="state" :value="state">{{ label(state) }}</option></select><button type="button" class="rounded-lg bg-sky-600 px-3 py-2 text-xs font-medium hover:bg-sky-500" @click="openPanel('create')">Create Model</button></div>
                <div v-if="!models.length" class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e] p-10 text-center"><h3 class="font-medium">No SAT models {{ filters.status ? 'match this status' : 'yet' }}</h3><p class="mt-2 text-xs text-slate-400">Create a model to define its Train and Test seasons.</p><button type="button" class="mt-4 text-sm text-sky-300" @click="openPanel('create')">Create Model</button></div>
                <div v-else class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e]">
                    <div class="hidden grid-cols-[1.3fr_.7fr_1.3fr_1fr_.7fr_1.2fr_.8fr_100px] gap-3 border-b border-slate-700 px-4 py-3 text-[10px] uppercase tracking-wide text-slate-400 xl:grid"><button v-for="[key, title] in [['name','Name'],['version','Version'],['train','Training seasons'],['test','Test / Projection'],['training','Excluded'],['status','Status'],['updated_at','Updated']]" :key="key" type="button" class="text-left" @click="order(key)">{{ title }} {{ sort === key ? descending ? '↓' : '↑' : '' }}</button><span class="text-right">Actions</span></div>
                    <article v-for="model in orderedModels" :key="model.id" :data-model-id="model.id" class="grid min-w-0 grid-cols-2 items-start gap-3 border-b border-slate-800 p-4 last:border-0 xl:grid-cols-[1.3fr_.7fr_1.3fr_1fr_.7fr_1.2fr_.8fr_100px]">
                        <div class="col-span-2 xl:col-span-1"><h3 class="text-sm font-semibold">{{ model.name }}</h3><p v-if="model.notes" class="mt-1 truncate text-[11px] text-slate-400">{{ model.notes }}</p><p v-if="model.outdated?.length" class="mt-1 text-[11px] text-amber-300">Profiles outdated · {{ model.outdated.join(', ') }}</p></div>
                        <p class="text-xs text-slate-400">{{ model.version }}</p><p class="text-xs text-slate-300">{{ model.train.join(', ') }}</p><div class="text-xs"><p>{{ model.test ?? 'No Test season' }}</p><p class="mt-1 text-[10px] text-slate-500">Projection: {{ model.projection }}</p></div>
                        <div class="text-xs"><p>{{ model.training?.excluded_rate == null ? '—' : `${(100 * model.training.excluded_rate).toFixed(1)}%` }}</p><p class="mt-1 text-[10px] text-slate-500">{{ number(model.training?.excluded) }} of {{ number(model.training?.total) }}</p></div>
                        <div class="text-xs"><span class="rounded-full px-2 py-1 text-[10px]" :class="tone(model.status)">{{ label(model.status) }}</span><p v-if="model.build?.status" class="mt-2 text-[11px] text-slate-400">{{ model.build.kind === 'profiles' ? 'Profiles' : 'Build Predictions' }}{{ model.build.status === 'failed' ? ' failed' : '' }} · {{ model.build.stage === 'rates' ? '/60' : label(model.build.stage) }} · {{ model.build.completed }}/{{ model.build.total }}<span v-if="model.build.discovering"> · Discovering entities</span></p><p v-if="model.build?.error" class="mt-1 text-[11px] text-red-300">{{ model.build.error }}</p><p v-if="model.pregame" class="mt-2 text-[11px] text-slate-400">Pregame {{ model.pregame.status }} · {{ model.pregame.completed }}/{{ model.pregame.total }}</p></div>
                        <p class="text-[10px] text-slate-500">{{ time(model.updated_at) }}</p>
                        <div class="col-span-2 flex items-center justify-end gap-1 xl:col-span-1"><button type="button" :aria-label="`Toggle automatic pregame updates for ${model.name}`" :aria-pressed="model.automation.enabled" :disabled="busy" class="rounded-md p-2 text-lg disabled:opacity-40" :class="model.automation.enabled ? 'text-emerald-400' : 'text-slate-400'" @click="toggleAutomation(model)">↻</button><button type="button" :aria-label="`Actions for ${model.name}`" class="rounded-md px-2 py-1 text-lg text-slate-300 hover:bg-slate-800" @click="openPanel('actions', model)">⋮</button><button type="button" :aria-label="`Automation settings for ${model.name}`" class="rounded-md p-2 text-slate-400 hover:bg-slate-800" @click="openSettings(model)">⚙</button></div>
                    </article>
                    <p v-if="!orderedModels.length" class="p-6 text-center text-xs text-slate-400">No models match your search.</p>
                </div>
                <nav aria-label="Model pages" class="mt-3 flex flex-wrap justify-end gap-2"><Link v-for="(page, index) in pagination" :key="index" :href="page.url ?? '#'" :aria-disabled="!page.url" :aria-current="page.active ? 'page' : undefined" class="rounded-md px-3 py-2 text-xs" :class="[page.active ? 'bg-sky-600 text-white' : 'bg-[#171d23] text-slate-400', !page.url ? 'pointer-events-none opacity-40' : '']" preserve-scroll><span v-html="page.label" /></Link></nav>
            </section>

            <section v-show="tab === 'pregame'" aria-label="Pregame health">
                <section v-if="showRepairPanel || completedGameRepairs.length"
                    :aria-label="showRepairPanel ? 'Game Repairs' : 'Repair history'"
                    :class="showRepairPanel ? 'mb-3 rounded-md border border-[#2b4358] bg-[#101820] px-3 py-2' : 'mb-1'">
                    <div v-if="showRepairPanel" class="flex items-center justify-between gap-2"><h2 class="text-xs font-semibold">Game Repairs <span class="text-slate-400">{{ openGameRepairs.length }}</span></h2><button type="button" class="text-[10px] text-sky-300" @click="loadGameRepairs">Refresh repairs</button></div>
                    <p v-if="gameRepairsError" role="status" class="text-[10px] text-amber-200">{{ gameRepairsError }}</p>
                    <div class="max-h-72 overflow-y-auto divide-y divide-slate-700">
                        <div v-for="group in repairGroups" :key="group.key">
                            <div v-if="group.key === 'completed'" class="flex items-center gap-3" :class="{ 'justify-end': !showRepairPanel }">
                                <button v-if="!showRepairPanel && completedRepairsOpen" type="button" class="text-[10px] text-sky-300" @click="loadGameRepairs">Refresh repairs</button>
                                <button type="button" :aria-expanded="completedRepairsOpen" aria-controls="completed-game-repairs" class="flex items-center gap-2 text-left text-[10px] text-slate-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-sky-300" :class="showRepairPanel ? 'w-full py-2' : 'px-1 py-1'" @click="toggleCompletedRepairs">Completed repairs · {{ group.rows.length }}<svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="ml-auto size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="completedRepairsOpen ? 'rotate-180' : ''"><path d="m4 7 6 6 6-6" /></svg></button>
                            </div>
                            <div :id="group.key === 'completed' ? 'completed-game-repairs' : undefined" :aria-hidden="group.key === 'completed' && !completedRepairsOpen" :inert="group.key === 'completed' && !completedRepairsOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="group.key === 'active' || completedRepairsOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                        <article v-for="row in group.key === 'active' || completedRepairsVisited ? group.rows : []" :key="row.game_id" :data-game-repair="row.game_id" class="py-2 text-[10px]">
                            <button type="button" class="flex w-full items-center gap-2 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="inspectGameRepair(row)"><strong>{{ row.matchup }}</strong><span class="text-slate-400">{{ row.date }}</span><span class="ml-auto" :class="row.status === 'passed' ? 'text-emerald-300' : ['attention','failed'].includes(row.status) ? 'text-amber-200' : 'text-sky-200'">{{ gameRepairStatus(row) }} →</span></button>
                            <p class="mt-1 text-slate-400"><span v-if="row.status === 'passed'">Original finding: </span>{{ stoppedRepair(row) ? repairIssue(row) : row.requests.map(request => [request.player_name, request.event_id == null ? null : `Event ${request.event_id}`, request.reason].filter(Boolean).join(' · ')).join('; ') }}</p>
                            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-slate-400"><span v-if="!row.automatic">Import #{{ row.import_run_id }} · {{ row.completed_stages }}/{{ row.total_stages }} stages{{ !row.imported && row.current_stage ? ` · ${row.current_stage}` : '' }}{{ row.imported ? ' · finished' : '' }}</span><span v-else>Repair #{{ row.import_run_id }} · {{ row.actions?.length ? row.actions.map(action => `${action.tier === 1 ? 'Refresh' : 'Rebuild'} ${action.dataset}`).join(' → ') : 'Checking prerequisites' }}</span><span>Tier 1 · {{ repairTier(row, 1) }}</span><span>Tier 2 · {{ repairTier(row, 2) }}</span><span v-if="(row.automatic || row.imported) && row.current_stage">Checking {{ row.current_stage }}</span></div>
                            <progress v-if="row.status !== 'passed' && !stoppedRepair(row)" :aria-label="row.automatic ? 'Current verification progress' : 'Game repair progress'" :value="row.completed_stages + row.checks.length" :max="row.total_stages + 10" class="mt-1 h-1 w-full accent-sky-400" />
                            <p v-if="repairError(row) && (!stoppedRepair(row) || repairError(row) !== repairIssue(row))" class="text-red-200">{{ repairError(row) }}</p>
                            <button v-if="stoppedRepair(row)" type="button" data-repair-next-action class="text-sky-300 underline decoration-dotted" @click="inspectGameRepair(row)">Next: inspect remaining issue →</button>
                            <button v-if="row.status === 'passed' && row.pregame && row.pregame.state !== 'complete'" type="button" data-view-pregame-repair class="text-sky-300 underline decoration-dotted" @click="viewPregameRepair(row)">View Tier 3 pregame progress →</button>
                            <button v-for="check in row.checks.filter(item => !item.passed)" :key="`${check.tier}:${check.dataset}`" type="button" class="mr-3 text-amber-200 underline decoration-dotted" @click="inspectGameRepair(row, check)">Tier {{ check.tier }} · {{ check.dataset }} · {{ check.issues[0] ?? 'Evidence needs review' }} →</button>
                            <button v-if="!repairComplete(row)" type="button" data-card-repair :disabled="factRepairBusy || !canRepairCard(row)" :aria-label="`${gameRepairConfirmation === row.game_id ? 'Confirm repair' : 'Repair'} ${row.matchup}`" class="rounded border border-sky-500/40 px-2 py-0.5 text-[10px] text-sky-300 transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="repairGameCard(row)">{{ gameRepairConfirmation === row.game_id ? 'Confirm repair' : 'Repair' }}</button>
                            <p v-if="row.checked_at" class="text-[9px] text-slate-500">Last checked {{ time(row.checked_at) }}</p>
                        </article>
                            </div></div>
                        </div>
                    </div>
                    <p v-if="gameRepairs.length === 50 && (showRepairPanel || completedRepairsOpen)" class="text-[9px] text-slate-500">Latest 50 games.</p>
                </section>
                <div v-if="!pregame" role="status" class="rounded-md border border-[#263d52] bg-[#0d1925] p-8 text-xs text-slate-400"><template v-if="healthFailure"><span>{{ healthFailure }}</span><button type="button" class="ml-3 rounded border border-sky-500/40 px-3 py-1 text-sky-300" :disabled="healthLoading" @click="loadHealth">Retry health loading</button></template><template v-else><span class="mr-2 inline-block size-3 animate-pulse rounded-full bg-sky-400 motion-reduce:animate-none" />Loading pregame health…</template></div>
                <template v-else>
                    <section aria-label="Workers" data-worker-fleet class="mb-3 rounded-md border border-cyan-300/20 bg-[#101d29] p-3">
                        <div class="flex flex-wrap items-center gap-2"><h3 class="text-[12px] font-bold text-white">Workers</h3><span class="text-[9px] text-slate-400">Shared queue capacity · all work</span><span v-if="fleet.observed_at" class="text-[8px] text-slate-500">Last observed {{ time(fleet.observed_at) }}</span>
                            <label class="ml-auto text-[9px] text-slate-400">Show <select v-model="workerFilter" aria-label="Filter workers" class="ml-1 rounded border-slate-600 bg-[#0b1823] py-0.5 pl-2 text-[10px] text-slate-200"><option value="all">All workers</option><option value="busy">Busy</option><option value="idle">Idle</option></select></label></div>
                        <dl class="mt-3 grid grid-cols-4 gap-2 text-[9px]">
                            <div><dt class="text-slate-400">Workers</dt><dd data-fleet-capacity class="text-lg font-semibold text-white">{{ fleetCurrent ? number(fleet.capacity) : '—' }}</dd></div>
                            <div><dt class="text-slate-400">Busy observed</dt><dd data-fleet-busy class="text-lg font-semibold text-cyan-200">{{ fleetCurrent ? number(fleet.busy) : '—' }}</dd></div>
                            <div><dt class="text-slate-400">Idle observed</dt><dd data-fleet-idle class="text-lg font-semibold text-lime-300">{{ fleetCurrent ? number(fleet.idle) : '—' }}</dd></div>
                            <div><dt class="text-slate-400">Unobserved</dt><dd data-fleet-unknown class="text-lg font-semibold text-amber-200">{{ fleetCurrent ? number(fleet.unknown) : '—' }}</dd></div>
                        </dl>
                        <p v-if="!fleetCurrent" data-fleet-unavailable class="mt-2 text-[9px] text-amber-200">Worker activity unavailable. Retained rows show the last observation.</p>
                        <p v-else-if="fleet.reconciling" class="mt-2 text-[9px] text-amber-200">Worker observations and Horizon counts are reconciling. Capacity is not yet confirmed.</p>
                        <p v-else-if="fleet.unknown || fleet.truncated" class="mt-2 text-[9px] text-amber-200">Some processes have not reported yet. Unobserved workers are not counted as idle.</p>
                        <p v-if="fleet.paused" class="mt-1 text-[9px] text-amber-200">{{ fleet.paused }} workers belong to paused supervisors; idle does not mean available there.</p>
                        <div class="mt-3 grid gap-1.5 sm:grid-cols-2 xl:grid-cols-3" aria-label="Queue capacity">
                            <article v-for="queue in fleet.queues ?? []" :key="queue.key" data-fleet-queue class="rounded border border-slate-700/70 bg-[#0b1823] px-2 py-1.5 text-[9px]">
                                <div class="flex justify-between gap-2"><strong class="break-all text-slate-100">{{ queue.queues.join(', ') }}</strong><span class="shrink-0 text-slate-400">{{ queue.capacity }} workers</span></div>
                                <p class="mt-1 text-slate-400">{{ queue.busy }} busy · {{ queue.idle }} idle · {{ queue.unknown }} unobserved</p>
                                <p class="text-slate-400">{{ number(queue.ready) }} ready · {{ number(queue.delayed) }} delayed · {{ number(queue.reserved) }} reserved</p>
                                <p class="mt-1 text-cyan-200">{{ queue.paused ? `${queue.paused} paused workers` : queue.unknown ? 'Worker observations incomplete' : queue.ready > 0 && queue.idle > 0 ? 'Ready jobs with idle observations' : queue.ready > 0 ? 'Ready jobs waiting for these workers' : queue.ready == null ? 'Queue depth unavailable' : 'No ready jobs' }}</p>
                            </article>
                        </div>
                        <div class="mt-3 max-h-80 overflow-y-auto divide-y divide-slate-700/60" aria-label="Worker activity">
                            <article v-for="worker in fleetRows" :key="worker.id" data-fleet-worker class="grid gap-1 py-2 text-[9px] sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)_4rem] sm:gap-3">
                                <div><p class="font-semibold text-slate-100">{{ worker.server }} / {{ worker.pid }}</p><p class="break-all text-slate-500">{{ worker.queues.join(', ') }}</p></div>
                                <div><p class="text-slate-200"><span :class="worker.state === 'busy' ? 'text-cyan-200' : 'text-lime-300'">{{ fleetCurrent ? worker.state === 'busy' ? 'Busy' : 'Idle' : 'Last observed' }}</span><span v-if="worker.tier"> · Tier {{ worker.tier }}</span> · {{ worker.task }}</p>
                                    <p v-if="worker.game_id || worker.game_date" class="text-slate-400">{{ worker.game_date }}<span v-if="worker.game_id"> · Game {{ worker.game_id }}</span><span v-if="worker.pool"> · {{ worker.pool }}</span></p>
                                    <p v-if="worker.work_progress?.label" class="mt-0.5 text-cyan-200">{{ worker.work_progress.label }}</p></div>
                                <p class="text-slate-500 sm:text-right">{{ workerDuration(worker) }}</p>
                            </article>
                            <p v-if="!fleetRows.length" class="py-3 text-[10px] text-slate-500">{{ fleetCurrent ? 'No matching worker observations yet.' : 'Waiting for worker observations.' }}</p>
                        </div>
                        <div v-if="waitingWorkerTasks.length" class="mt-3 border-t border-slate-700/70 pt-2">
                            <h4 class="text-[10px] font-semibold text-slate-200">Pregame repair task sample · first {{ waitingWorkerTasks.length }}</h4>
                            <div class="mt-1 max-h-40 overflow-y-auto divide-y divide-slate-700/50">
                                <article v-for="task in waitingWorkerTasks" :key="task.task_id" data-fleet-waiting class="flex items-start gap-2 py-1.5 text-[9px]">
                                    <div class="min-w-0 flex-1"><p class="text-slate-200">Task #{{ task.task_id }} · {{ task.area }} · {{ task.game_date }}<span v-if="task.game_id"> · {{ task.game_id }}</span></p><p class="text-amber-200">{{ workerTaskReason(task) }}</p></div>
                                    <button type="button" class="shrink-0 rounded px-1 text-sky-300 focus-visible:ring-2 focus-visible:ring-cyan-300" @click="inspectHygiene(task.area)">Inspect</button>
                                </article>
                            </div>
                        </div>
                        <p class="mt-2 text-[8px] text-slate-500">Total is reported by Horizon; busy and idle are recent process observations. Queue reservations and task allocations are separate. Workers only serve their assigned queues.</p>
                    </section>
                    <section aria-label="Pregame data health" class="mb-3 rounded-md border border-[#2b4358] bg-[#101d29] px-3 py-3">
                        <div class="flex flex-wrap items-center gap-2"><h3 class="text-[12px] font-bold">Pregame data</h3><p class="text-[10px] text-slate-400">{{ dataHealth.scope ?? 'Shared Pregame facts · completed regular-season games' }}</p><p v-if="pregame.health_snapshot" class="text-[9px] text-slate-500">Last assessed: {{ time(pregame.health_snapshot.checked_at) }}</p><span class="ml-auto text-[10px] text-slate-400">Active workers: <strong class="text-sky-300">{{ sharedRunningWorkers ?? '—' }}</strong></span></div>
                        <section v-if="buildTimings" aria-label="Pregame build timing" data-build-timings class="mt-3 border-y border-slate-700/70 py-2 text-[10px]">
                            <header class="flex flex-wrap items-center gap-2">
                                <h4 class="font-semibold text-slate-200">Build timing</h4>
                                <select v-if="buildTimings.runs?.length" aria-label="Select timed pregame build" :value="timingRunId ?? buildTimings.selected?.id" class="ml-auto max-w-full rounded border-slate-700 bg-[#101923] py-1 pl-2 pr-7 text-[10px] text-slate-200" @change="selectTimingRun">
                                    <option v-for="item in buildTimings.runs" :key="item.id" :value="item.id">#{{ item.id }} · {{ time(item.requested_at) }} · {{ models.find(model => model.id === item.source_id)?.name ?? `Source ${item.source_id}` }}</option>
                                </select>
                            </header>
                            <p v-if="!buildTimings.available" class="mt-1 text-slate-400">{{ buildTimings.reason }}</p>
                            <template v-else-if="buildTimings.selected">
                                <p class="mt-1 text-slate-400"><span data-timing-scope>{{ buildTimings.selected.scope === 'full_inputs' ? 'Full pregame inputs' : buildTimings.selected.scope === 'context' ? 'Historical context only' : 'Legacy build · timing unavailable' }}</span> · <span data-timing-status>{{ label(buildTimings.selected.status) }}</span></p>
                                <div class="mt-2 grid grid-cols-3 gap-2 tabular-nums">
                                    <div><p class="text-slate-400">Build duration</p><strong data-timing-duration class="text-sm text-slate-100">{{ buildDuration(buildTimings.selected.elapsed_seconds) }}</strong></div>
                                    <div><p class="text-slate-400">Games complete</p><strong data-timing-count class="text-sm text-slate-100">{{ buildTimings.selected.completed_games ?? '—' }} / {{ buildTimings.selected.total_games }}</strong></div>
                                    <div><p class="text-slate-400">Time/game<span v-if="buildTimings.selected.provisional && buildTimings.selected.requested_at"> · provisional</span></p><strong data-timing-average class="text-sm text-slate-100">{{ buildDuration(buildTimings.selected.average_seconds) }}</strong></div>
                                </div>
                                <p class="mt-1 text-[9px] text-slate-500">Includes queue and dependency waits. Time/game = build duration ÷ completed games.</p>
                                <p v-if="activityUnavailable" role="status" class="mt-1 text-amber-200">Timing update unavailable · showing the last observation.</p>
                                <button type="button" aria-controls="pregame-timing-games" :aria-expanded="buildGamesOpen" class="mt-2 flex w-full items-center gap-2 text-left text-sky-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="buildGamesOpen = !buildGamesOpen"><svg aria-hidden="true" class="size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="buildGamesOpen ? 'rotate-180' : ''" viewBox="0 0 16 16" fill="none" stroke="currentColor"><path d="m4 6 4 4 4-4" /></svg>Game durations</button>
                                <div id="pregame-timing-games" :inert="!buildGamesOpen" :aria-hidden="!buildGamesOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="buildGamesOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                                    <div class="mt-1 max-h-80 overflow-y-auto divide-y divide-slate-700/60">
                                        <article v-for="game in buildTimings.games" :key="game.game_id" data-timing-game class="py-2">
                                            <div class="flex justify-between gap-2"><strong>{{ game.matchup }} · {{ game.date }}</strong><span class="tabular-nums text-slate-100">{{ buildDuration(game.elapsed_seconds) }}</span></div>
                                            <p class="mt-0.5 text-sky-200">{{ label(game.status) }} · {{ game.stage }}</p>
                                            <p class="mt-0.5 text-[9px] text-slate-400">Requested {{ time(game.requested_at) }} · Completed {{ time(game.completed_at) }}</p>
                                            <p v-if="game.error && game.status !== 'completed'" class="mt-0.5 break-words text-amber-200">{{ game.error }}</p>
                                        </article>
                                    </div>
                                    <p v-if="!buildTimings.games?.length" class="py-2 text-slate-400">No games selected.</p>
                                    <div v-if="buildTimings.pages > 1" class="mt-1 flex items-center justify-between text-sky-300"><button type="button" :disabled="buildTimings.page <= 1" class="rounded px-2 py-1 disabled:opacity-40 focus-visible:ring-2 focus-visible:ring-sky-300" @click="changeTimingPage(-1)">Previous games</button><span class="text-slate-400">{{ buildTimings.page }} / {{ buildTimings.pages }}</span><button type="button" :disabled="buildTimings.page >= buildTimings.pages" class="rounded px-2 py-1 disabled:opacity-40 focus-visible:ring-2 focus-visible:ring-sky-300" @click="changeTimingPage(1)">Next games</button></div>
                                </div></div>
                            </template>
                            <p v-else class="mt-1 text-slate-400">No pregame builds recorded.</p>
                        </section>
                        <div v-if="pregame.health_snapshot && !pregame.health_snapshot.available" class="mt-3 flex flex-wrap items-center gap-2 text-[11px] text-slate-400" data-health-preparation><span>{{ pregame.health_snapshot.message ?? 'The first health summary is being prepared. Worker activity is available independently.' }}</span><button type="button" :disabled="busy" class="rounded border border-sky-500/40 px-3 py-1 text-sky-300 disabled:opacity-40" @click="mutate('post', pregame.health_snapshot.refresh_url)">{{ pregame.health_snapshot.status === 'failed' ? 'Retry health refresh' : 'Prepare health summary' }}</button></div>
                        <div v-if="inventorySources.length" class="mt-3 grid gap-2 sm:grid-cols-2" aria-label="Pregame fact sources"><article v-for="source in inventorySources" :key="source.id ?? source.name" class="rounded border border-[#294052] bg-[#0b1823] px-3 py-2 text-[10px]"><strong>{{ source.name }}</strong><span class="ml-2 text-slate-400">{{ source.role === 'base' ? 'Base facts' : 'Additional matching facts' }}</span><p class="mt-1 text-slate-400">{{ source.available ? `${number(source.team_snapshots)} team snapshots · ${number(source.player_snapshots)} player snapshots` : 'Source missing or ambiguous; no records borrowed' }}</p><p v-if="source.id" class="mt-1 text-slate-400">{{ sourceWorkers(source.id) }}</p><button v-if="source.id && models.some(model => model.id === source.id)" type="button" class="mt-1 text-sky-300" @click="sourceActions(source.id)">Source maintenance</button></article></div>
                        <div class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-3 xl:grid-cols-5">
                            <div><p class="text-[10px] text-slate-400">Stored pregame complete</p><strong data-health-complete class="mt-1 block text-lg">{{ dataCompleteness.complete_pct == null ? 'Not assessed' : `${number(dataCompleteness.complete_pct)}%` }}</strong><p class="mt-1 text-[9px] text-slate-400">{{ dataCompleteness.eligible_games == null ? 'Assessment unavailable' : `${number(dataCompleteness.complete_games)} / ${number(dataCompleteness.eligible_games)} games complete` }}</p><div v-if="dataCompleteness.eligible_games != null" class="mt-1 flex flex-wrap gap-2 text-[9px]"><button type="button" :disabled="!dataCompleteness.partial_games" class="rounded text-amber-200 underline decoration-dotted underline-offset-2 disabled:text-slate-500 disabled:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openDataIssues('partial')">{{ number(dataCompleteness.partial_games) }} partial games</button><button type="button" :disabled="!dataCompleteness.missing_games" class="rounded text-red-300 underline decoration-dotted underline-offset-2 disabled:text-slate-500 disabled:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openDataIssues('missing')">{{ number(dataCompleteness.missing_games) }} missing games</button></div></div>
                            <div><p class="text-[10px] text-slate-400">Latest context date</p><strong data-health-latest class="mt-1 block text-xs">{{ healthDate(dataHealth.latest_context_date) }}</strong><p class="mt-1 text-[9px] text-slate-500">Both team snapshots · any game status</p></div>
                            <div><p class="text-[10px] text-slate-400">Data complete through</p><strong data-health-through class="mt-1 block text-xs">{{ dataCompleteness.complete_through ? healthDate(dataCompleteness.complete_through) : dataCompleteness.eligible_games == null ? 'Not assessed' : 'No complete range' }}</strong><p class="mt-1 text-[9px] text-slate-500">{{ dataCompleteness.complete_through ? 'All earlier games have the required saved data' : dataCompleteness.eligible_games ? 'An earlier game has missing data' : 'No completed games assessed' }}</p></div>
                            <div><p class="text-[10px] text-slate-400">Days with missing games</p><button type="button" :disabled="!dataCompleteness.missing_days" aria-label="View days with missing games" data-health-missing-days class="mt-1 block rounded text-xs text-red-300 underline decoration-dotted underline-offset-2 disabled:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openDataIssues('missing')">{{ dataCompleteness.missing_days == null ? '—' : number(dataCompleteness.missing_days) }}</button><p class="mt-3 text-[10px] text-slate-400">Days with partial games</p><button type="button" :disabled="!dataCompleteness.partial_days" aria-label="View days with partial games" data-health-partial-days class="mt-1 block rounded text-xs text-amber-200 underline decoration-dotted underline-offset-2 disabled:no-underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="openDataIssues('partial')">{{ dataCompleteness.partial_days == null ? '—' : number(dataCompleteness.partial_days) }}</button><p class="mt-1 text-[9px] text-slate-500">A date can appear in both counts</p></div>
                            <div><p class="text-[10px] text-slate-400">Latest results included</p><strong data-health-results class="mt-1 block text-xs">{{ healthDate(dataHealth.latest_results_included) }}</strong><p class="mt-1 text-[9px] text-slate-500">{{ dataHealth.latest_results_included ? 'Recorded historical result boundary' : 'The source records do not store this boundary' }}</p></div>
                        </div>
                        <p v-if="dataCompleteness.eligible_games != null" class="mt-2 text-[9px] text-slate-500">Stored coverage checks snapshots and required rows. Historical input gaps and unavailable calculated values are reported separately below.</p>
                        <section aria-label="Pregame health layers" class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                            <article v-for="layer in healthLayers" :key="layer.key" :data-health-layer="layer.key"
                                class="min-w-0 rounded-none border border-cyan-300/15 bg-gradient-to-br from-[#081b2a] to-[#020b14] px-0 py-3 sm:rounded-xl sm:p-3">
                                <button type="button" :aria-label="`${tierIsOpen(layer.key) ? 'Collapse' : 'Expand'} ${layer.name}`" :aria-expanded="tierIsOpen(layer.key)" :aria-controls="`pregame-tier-${layer.key}`"
                                    class="block w-full rounded px-2 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cyan-300 sm:hidden" @click="expandedTiers[layer.key] = !expandedTiers[layer.key]">
                                    <span class="flex items-center gap-2"><span class="min-w-0 flex-1 text-[11px] font-semibold">{{ layer.name }}</span><span data-tier-status class="text-[9px] text-slate-400">{{ layer.summary.status }}</span><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" class="size-3 shrink-0 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="tierIsOpen(layer.key) ? 'rotate-180' : ''"><path d="m4 7 6 6 6-6" /></svg></span>
                                    <span class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[9px]"><span>Complete <strong data-tier-complete class="font-semibold text-white">{{ layer.summary.complete == null ? '—' : `${number(layer.summary.complete)}%` }}</strong></span><span title="Passed source or fact checks divided by all required checks; unavailable for layers without quality checks">Confirmed <strong data-tier-confirmed class="font-semibold text-lime-300">{{ layer.summary.confirmed == null ? '—' : `${number(layer.summary.confirmed)}%` }}</strong></span><span title="Failed source or fact checks divided by all required checks; unchecked evidence is not an error">Errors <strong data-tier-errors class="font-semibold" :class="layer.summary.errors > 0 ? 'text-red-300' : 'text-slate-400'">{{ layer.summary.errors == null ? '—' : `${number(layer.summary.errors)}%` }}</strong></span></span>
                                </button>
                                <h3 class="hidden text-xs font-semibold sm:block">{{ layer.name }}</h3>
                                <div :id="`pregame-tier-${layer.key}`" :aria-hidden="!tierIsOpen(layer.key)" :inert="!tierIsOpen(layer.key)" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="tierIsOpen(layer.key) ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                                <p v-if="layer.description" class="mt-1" :class="['sources', 'facts'].includes(layer.key) ? 'text-[9px] leading-relaxed text-sky-100/70' : 'min-h-10 text-[9px] text-slate-400'">{{ layer.description }}</p>
                                <template v-if="layer.key === 'sources'">
                                    <div data-tier-one-overview class="mt-2 grid grid-cols-2 divide-x divide-sky-200/25 rounded-none border border-sky-200/25 bg-gradient-to-br from-[#102432] to-[#030e18] py-1.5 sm:rounded-lg">
                                        <div class="flex min-w-0 items-center gap-1.5 px-1.5"><TierOneSourceIcon source="arenas" class="size-4 shrink-0 text-cyan-300" /><div><strong class="block text-[11px] font-semibold text-white">{{ number(tierOne.complete_games) }} / {{ number(tierOne.total) }}</strong><span class="text-[9px] text-sky-100/75">Games complete</span></div></div>
                                        <div class="flex min-w-0 items-center gap-1.5 px-1.5"><TierOneSourceIcon source="schedule" class="size-4 shrink-0 text-slate-100" /><div><span class="block text-[9px] text-sky-100/75">Last checked</span><strong class="text-[10px] font-semibold text-white">{{ tierOneLastChecked }}</strong></div></div>
                                    </div>
                                    <div class="mt-2 grid items-start gap-1.5" aria-label="Tier 1 ingestion items">
                                        <TierOneSourceAccordion v-for="row in tierOneRows" :key="row.key" :source="row.key" :name="row.name"
                                            :ref="component => component ? sourceCards.set(row.key, component) : sourceCards.delete(row.key)"
                                            :highlighted="highlightedFinding?.tier === 1 && highlightedFinding.dataset === row.key"
                                            :health="row" :monitor="tierOne.monitors?.[row.key] ?? {}" :seasons="tierOne.seasons ?? []"
                                            :busy="Boolean(tierOneBusy[row.key]) || !tierOneSeasons.length"
                                            @toggle="toggleTierOne(row, $event)" @inspect="openTierOne(row.key)" />
                                    </div>
                                    <p v-if="tierOne.message" class="mt-3 text-[10px] text-sky-100/60">{{ tierOne.message }}</p>
                                    <p class="mt-3 text-[10px] text-sky-100/50">Confirmed means quality checks passed; complete means required source records are present. Both use all games in this panel. Unassessed games remain unknown.</p>
                                </template>
                                <template v-else-if="layer.key === 'facts'">
                                    <div class="mt-2 flex justify-between border-y border-sky-200/25 py-1.5 text-[9px] text-sky-100/75"><span>{{ number(tierTwo.complete_games) }} / {{ number(tierTwo.total) }} games complete</span><span>Last checked {{ tierTwo.latest_assessed_at ? time(tierTwo.latest_assessed_at) : 'Not checked' }}</span></div>
                                    <div class="mt-2 grid items-start gap-1.5" aria-label="Tier 2 summarized fact items">
                                        <TierOneSourceAccordion v-for="row in factRows" :key="row.key" :source="row.key" :name="row.name"
                                            :ref="component => component ? factCards.set(row.key, component) : factCards.delete(row.key)"
                                            :highlighted="highlightedFinding?.tier === 2 && highlightedFinding.dataset === row.key"
                                            :health="row" :monitor="tierTwo.monitors?.[row.key] ?? { available: false }" :seasons="tierTwo.seasons ?? []"
                                            :description="row.description" :icon="row.icon" season-key="facts" findings-label="Inspect fact findings"
                                            :busy="Boolean(factBusy[row.key]) || !factSeasons.length || tierTwo.available !== true"
                                            @toggle="toggleFact(row, $event)" @inspect="openTierTwo(row.key)" />
                                    </div>
                                    <p v-if="tierTwo.message" class="mt-2 text-[10px] text-amber-200">{{ tierTwo.message }}</p>
                                    <p class="mt-2 text-[9px] text-sky-100/50">Complete means required derived rows exist. Confirmed means checked against stored source evidence. Missing prerequisites remain unconfirmed.</p>
                                </template>
                                <template v-else-if="layer.key === 'hygiene'">
                                    <PreparedPredictionInputs :models="pregame.prepared_inputs ?? []" :fleet="fleet" @inspect="finding => openTierTwo(finding.dataset, finding.game_id)" />
                                    <TierThreePregameHygiene ref="hygieneView" :source-repairs="gameRepairs" :health="dataHealth.hygiene ?? {}" :assessment="pregame.health_snapshot ?? {}" :goals="pregame.workstream_goals ?? {}" :busy="busy || !pilot" :trends="pregame.player_trends ?? null" :trend-fleet="fleetCurrent ? fleet : {}"
                                        @milestone-repair="gameId => mutate('post', `${base}/pregame/trends/repair`, { game_id: gameId, version: 'player_milestones_v1' })" @trend-inspect="inspectTrends" @trend-repair="gameId => mutate('post', `${base}/pregame/trends/repair`, { game_id: gameId })"
                                        :activity-available="!activityUnavailable && lastActivity?.source_id === pilot?.id && managedGoals"
                                        :source-activity="pregame.layer_activity?.sources ?? { available: false, workers: [] }"
                                        :checked-at="pregame.health_snapshot?.checked_at" :pilot-id="pilot?.id" :confirmation="hygieneConfirmation"
                                        @allocate="allocateHygiene" @play="playHygiene" @pause="pauseHygiene" @inspect="inspectHygiene" @repair="repairHygiene"
                                        @facts="openTierTwo('game_summaries')" @navigate="navigateFinding"
                                        @refresh="mutate('post', pregame.health_snapshot.refresh_url)" />
                                </template>
                                <template v-else>
                                <strong class="mt-2 block text-base">{{ layer.data.complete_pct == null ? 'Not assessed' : `${number(layer.data.complete_pct)}%` }}</strong><p class="text-[9px] text-slate-400">{{ layer.data.eligible_games == null ? 'Awaiting layer assessment' : `${number(layer.data.complete_games)} / ${number(layer.data.eligible_games)} completed games complete` }}</p>
                                <div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[9px]"><button v-for="[status, title] in [['partial','partial'],['missing','missing'],['unknown','unknown']]" :key="status" type="button" :disabled="!layer.data[`${status}_games`]" :aria-label="`View ${layer.name} ${status} games`" class="rounded text-sky-300 underline decoration-dotted underline-offset-2 disabled:text-slate-500 disabled:no-underline" @click="openDataIssues(status, layer.key)">{{ number(layer.data[`${status}_games`]) }} {{ title }}</button></div>
                                <dl class="mt-2 space-y-1 text-[9px]"><div class="flex justify-between gap-2"><dt class="text-slate-400">Latest evidence</dt><dd>{{ layer.data.latest_context_date ? shortDate(layer.data.latest_context_date) : 'Unknown' }}</dd></div><div class="flex justify-between gap-2"><dt class="text-slate-400">Complete through</dt><dd>{{ layer.data.complete_through ? shortDate(layer.data.complete_through) : 'No verified range' }}</dd></div></dl>
                                <div class="mt-2 flex flex-wrap gap-2 text-[9px]"><button v-for="status in ['missing','partial','unknown']" :key="status" type="button" :disabled="!layer.data[`${status}_days`]" :aria-label="`View ${layer.name} days with ${status} games`" class="text-sky-300 disabled:text-slate-500" @click="openDataIssues(status, layer.key)">{{ number(layer.data[`${status}_days`]) }} {{ status }} days</button></div>
                                </template>
                                <button type="button" :aria-label="`Inspect ${layer.name} health`" :disabled="['sources', 'facts'].includes(layer.key) && !tierOneSeasons.length" class="mt-2 rounded text-[10px] text-sky-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-50" @click="layer.key === 'sources' ? openTierOne() : layer.key === 'facts' ? openTierTwo() : openDataIssues('all', layer.key === 'hygiene' ? 'calculated' : layer.key)">Inspect {{ layer.name }}</button>
                                </div></div>
                            </article>
                        </section>
                        <section v-if="pregame.source_imports?.length" aria-label="Recent source repairs" class="mt-3 max-h-28 overflow-y-auto rounded border border-[#294052] p-2 text-[10px]"><h3 class="font-semibold">Recent source repairs · latest 20</h3><p v-for="item in pregame.source_imports" :key="item.id" class="mt-1 text-slate-400">Game {{ item.game_id }} · Import #{{ item.id }} · {{ label(item.status) }}<span v-if="item.last_error" class="ml-2 text-amber-200">{{ item.last_error }}</span></p></section>
                        <button type="button" aria-controls="pregame-audit-verification" :aria-expanded="auditOpen" class="mt-2 flex items-center gap-1 rounded text-[9px] text-slate-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="auditOpen = !auditOpen"><svg aria-hidden="true" viewBox="0 0 16 16" class="size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="auditOpen ? 'rotate-180' : ''" fill="none" stroke="currentColor"><path d="m4 6 4 4 4-4" /></svg>Audit verification · {{ number(dataHealth.complete_games) }} / {{ number(dataHealth.eligible_games) }} games</button><div id="pregame-audit-verification" :aria-hidden="!auditOpen" :inert="!auditOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="auditOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><p class="min-h-0 overflow-hidden text-[9px] text-slate-500">{{ number(dataHealth.unverified_days) }} days need audit verification. Audit checkpoints are separate from saved-data completeness.</p></div>
                        <button type="button" aria-label="Maintenance activity" aria-controls="pregame-maintenance-activity" :aria-expanded="maintenanceOpen" class="mt-3 flex w-full items-center gap-2 border-t border-[#293b4b] pt-2 text-[10px] text-sky-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300" @click="maintenanceOpen = !maintenanceOpen"><svg class="size-3 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="maintenanceOpen ? 'rotate-180' : ''" viewBox="0 0 16 16" fill="none" stroke="currentColor"><path d="m4 6 4 4 4-4" /></svg>Maintenance activity<span v-if="run" class="ml-auto text-slate-400">Run #{{ run.id }} · {{ label(run.status) }}</span></button>
                    </section>
                    <div id="pregame-maintenance-activity" :aria-hidden="!maintenanceOpen" :inert="!maintenanceOpen" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="maintenanceOpen ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                    <section aria-label="Current pregame update" class="mb-3 rounded-md border border-[#2b4358] bg-[#101d29] px-3 py-3">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2"><h3 class="text-[12px] font-bold">{{ runActive ? 'Current update' : 'Last maintenance' }} <span v-if="run" class="text-[10px] font-normal text-slate-400">#{{ run.id }}</span></h3><span v-if="run" class="rounded-full px-2 py-0.5 text-[9px] font-semibold" :class="tone(run.status)">{{ label(run.status) }}</span><span v-if="run" data-update-percent class="text-[11px] text-slate-300">{{ rebuiltPercent == null ? (runActive ? 'Selecting games…' : 'Selection unavailable') : `${number(rebuiltPercent)}% rebuilt` }}</span><span class="ml-auto text-[10px] text-slate-400">Executing workers: <strong class="text-sky-300">{{ runningWorkers ?? '—' }}</strong></span></div>
                        <div v-if="run" class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[10px] text-slate-400"><span>{{ run.total > 0 || run.status === 'completed' ? `${number(run.completed)} / ${number(run.total)} games rebuilt` : 'Preparing game selection' }}</span><span class="text-amber-300">{{ number(run.blocked ?? run.excluded) }} blocked</span><span>{{ number(run.unfinished ?? Math.max(0, run.total - run.processed)) }} unfinished</span><span class="text-red-300">{{ number(run.failed) }} failed</span><span v-if="run.incomplete_games" class="text-amber-300">{{ number(run.incomplete_games) }} with incomplete recent windows</span><span class="text-slate-500">{{ run.progress_pct == null ? 'Assessment pending' : `${number(run.progress_pct)}% assessed` }}</span><span class="ml-auto">Elapsed {{ elapsed(run.created_at, ['completed','failed','stopped'].includes(run.status) ? run.updated_at : null) }}</span></div>
                        <p v-if="run?.source_blocked_days" class="mt-2 text-[10px] text-amber-300">{{ number(run.source_blocked_days) }} days skipped because all selected games lack required sources. See source blockers in View issues.</p><p v-if="run?.up_to_date" class="mt-2 text-[10px] text-slate-400">Already up to date; no missing games were selected.</p><p class="mt-1 text-[9px] text-slate-500">Rebuilt counts saved snapshots. Assessment includes blocked and failed games. Data quality is reported separately; incomplete metric windows stay unavailable.</p>
                    </section>
                    </div></div>
                    <div class="grid items-start gap-3 xl:grid-cols-[minmax(0,1fr)_300px]">
                        <div class="min-w-0 space-y-3">
                            <section data-pregame-health-strip class="grid gap-3 rounded-md border border-[#2b4358] bg-gradient-to-b from-[#132330] to-[#0b1620] px-3 py-3 sm:grid-cols-[1.7fr_1fr_1fr_.75fr_.65fr]">
                                <div class="flex items-center gap-3">
                                    <div class="flex size-[43px] shrink-0 items-center justify-center rounded-full border-[3px]" :class="pregame.health === 'recorded' ? 'border-emerald-500/70 bg-emerald-500/10 text-emerald-400' : pregame.health === 'attention' ? 'border-red-500/70 bg-red-500/10 text-red-400' : 'border-amber-500/70 bg-amber-500/10 text-amber-400'"><WorkspaceIcon :name="pregame.health === 'recorded' ? 'check' : 'alert'" class="size-7" /></div>
                                    <div><div class="flex flex-wrap items-center gap-x-2"><p class="text-[10px] font-semibold">Stored pregame health</p><button type="button" aria-haspopup="dialog" aria-controls="sat-pregame-issues-panel" :aria-expanded="panel === 'repair'" class="rounded text-[9px] text-[#65b5ef] transition-colors duration-150 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" @click="openPanel('repair')">View issues →</button></div><button type="button" aria-label="View pregame health issues" aria-haspopup="dialog" aria-controls="sat-pregame-issues-panel" :aria-expanded="panel === 'repair'" class="mt-1 inline-block rounded-full px-2 py-0.5 text-[10px] font-semibold transition-[filter] duration-150 hover:brightness-125 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="tone(pregame.health)" @click="openPanel('repair')">{{ healthLabel }}</button><p class="mt-1 text-[9px] text-slate-400">{{ pilot ? 'Shared Pregame facts · all source seasons' : 'Base source unavailable' }}</p></div>
                                </div>
                                <div class="flex gap-2 border-[#293b4b] sm:border-l sm:pl-3"><WorkspaceIcon name="calendar" class="mt-0.5 size-4 shrink-0 text-slate-400" /><div><p class="text-[9px] text-slate-400">Statistical Cutoff</p><p class="mt-1 text-[11px] font-semibold">{{ shortDate(pregame.source_cutoff_at) }}</p><p class="mt-1 text-[8px] text-slate-500">Historical source boundary</p></div></div>
                                <div class="flex gap-2 border-[#293b4b] sm:border-l sm:pl-3"><WorkspaceIcon name="check" class="mt-0.5 size-4 shrink-0 text-emerald-400" /><div><p class="text-[9px] text-slate-400">Team Snapshot Coverage</p><p class="mt-1 text-[11px] font-semibold">{{ number(sharedCoverage.covered) }} / {{ number(sharedCoverage.games) }}</p><p class="mt-1 text-[8px] text-slate-500">Completed games only</p></div></div>
                                <div class="border-[#293b4b] sm:border-l sm:pl-3"><p class="flex items-center gap-1 text-[9px] text-slate-400"><WorkspaceIcon name="workers" class="size-4" />Sep2026 claims</p><p data-active-claims class="mt-1 text-[13px] font-bold">{{ liveClaims }} / {{ assignedLimit || '—' }}</p><p class="text-[8px] text-slate-500">Not OS workers</p></div>
                                <div class="border-[#293b4b] sm:border-l sm:pl-3"><p class="flex items-center gap-1 text-[9px] text-slate-400"><WorkspaceIcon name="alert" class="size-4 text-[#f7c548]" />Maintenance findings</p><button type="button" :aria-label="`View ${pregame.issues.length} outstanding pregame issues`" aria-haspopup="dialog" aria-controls="sat-pregame-issues-panel" :aria-expanded="panel === 'repair'" class="mt-1 inline-block rounded px-1.5 text-[12px] font-bold transition-[filter] duration-150 hover:brightness-125 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 motion-reduce:transition-none" :class="pregame.issues.length ? 'bg-red-500/20 text-red-300' : 'bg-emerald-500/20 text-emerald-300'" @click="openPanel('repair')">{{ pregame.issues.length }}</button></div>
                                <div v-if="seasonCoverage.length" data-coverage-diagnosis class="h-14 overflow-y-auto border-t border-[#293b4b] pt-2 text-[10px] sm:col-span-5"><p v-for="season in healthCoverage" :key="season.season" class="leading-5" :class="season.missing ? 'text-amber-200' : 'text-slate-400'"><span class="font-semibold">{{ season.scope }} · {{ season.season_label }}</span> — {{ season.missing ? `${number(season.missing)} game${season.missing === 1 ? '' : 's'} missing pregame context` : `all ${number(season.games)} games covered` }}</p></div>
                            </section>

                            <section aria-label="Pregame worker activity" class="overflow-hidden rounded-md border border-[#2b4358] bg-gradient-to-b from-[#101e2b] to-[#0a151e]">
                                <div class="flex flex-wrap items-center gap-3 border-b border-[#293b4b] bg-[#172735] px-3 py-2"><h3 class="text-[12px] font-bold">Sep2026 workstreams &amp; active workers</h3><span class="text-[10px] text-sky-300">{{ runningWorkers ?? '—' }} {{ runningWorkers === 1 ? 'worker' : 'workers' }} executing</span><button type="button" :disabled="!pilot" class="ml-auto text-[10px] text-[#65b5ef] disabled:opacity-40" @click="workerPanel">Manage allocation →</button></div>
                                <p class="flex h-12 items-center overflow-hidden border-b border-[#293b4b] px-3 py-2 text-[10px] text-slate-400">{{ executionAvailable ? 'Workers appear under the task they are executing. Idle rows have no work running.' : 'Worker activity is unavailable. Previous observations are marked Unknown.' }}</p>
                                <p v-if="pregame.workstream_goals?.available === false" class="border-b border-slate-700 p-3 text-xs text-amber-200">Migration required to enable independent area goals and worker allocations.</p><p v-if="pregame.workstream_goals?.legacy_active" class="border-b border-slate-700 p-3 text-xs text-amber-200">Existing maintenance is finishing its original checkpoints. Area workers will start when it is idle.</p><div data-workstream-list class="overflow-y-auto" :class="managedGoals ? 'h-[540px]' : 'h-[360px]'">
                                    <article v-for="pool in poolRows" :key="pool.key" :data-workstream="pool.key" class="border-b border-[#293b4b] p-3">
                                        <div class="flex flex-wrap items-start gap-3"><WorkspaceIcon :name="pool.key === 'league' ? 'league' : 'workers'" class="size-5 shrink-0 text-slate-300" /><div class="min-w-0 flex-1"><h4 class="text-[12px] font-semibold">{{ pool.name }}</h4><p class="mt-1 text-[9px] text-slate-400">{{ pool.description }}</p></div><span class="rounded-full px-2 py-0.5 text-[10px]" :class="tone(pool.state)">{{ label(pool.state) }}</span><span class="text-[10px] text-slate-400">{{ executionAvailable ? pool.running : '—' }} executing</span><label v-if="pool.managed" class="flex items-center gap-1 text-[9px] text-slate-400">Assigned<input type="number" :aria-label="`Workers for ${pool.name}`" min="0" max="25" :value="pool.worker_limit" :disabled="busy" class="w-12 rounded border-slate-600 bg-[#101d29] px-1 py-0.5 text-[10px] text-white disabled:opacity-40" @change="allocateArea(pool, $event.target.value)" /></label><button v-if="pool.managed" type="button" class="text-[9px] text-sky-300" :aria-label="`Investigate ${pool.name}`" @click="investigateArea(pool)">Investigate</button></div>
                                        <div v-if="pool.showProgress" class="mt-3"><div class="mb-1 flex justify-between text-[9px] text-slate-400"><span>{{ pool.complete }} / {{ pool.total }} {{ pool.managed ? 'tasks completed' : 'dates processed' }}</span><span>{{ (pool.managed ? pool.progressPercent : stagePercent(pool.key))?.toFixed(1) }}%</span></div><progress :aria-label="`${pool.name} stage progress`" :value="(pool.managed ? pool.progressPercent : stagePercent(pool.key)) ?? undefined" max="100" class="block h-1 w-full accent-sky-500" /></div>
                                        <p v-if="pool.managed && sourceRepairCounts.total" class="mt-2 text-[10px] text-sky-200">Source repair: {{ sourceRepairCounts.imported }} / {{ sourceRepairCounts.total }} imported · {{ sourceRepairCounts.repaired }} context rebuilt · {{ sourceRepairCounts.failed }} failed. Investigate for each game.</p>
                                        <p v-if="!pool.workers.length" class="mt-2 text-[10px] text-slate-400">{{ pool.managed && pool.state === 'idle' ? 'Idle - goal satisfied. All selected tasks are complete.' : pool.state === 'idle' ? 'Idle - no work running. Saved data remains available.' : pool.state === 'unassessed' ? 'Not assessed yet. Repair or assign workers to assess and fill missing context.' : pool.state === 'assessing' ? 'Checking sources and selecting missing work.' : pool.state === 'outdated' ? 'Source data changed. Follow-up maintenance is being scheduled.' : pool.state === 'waiting' ? (pool.key === 'rankings' ? 'Waiting for completed metrics and matching league references.' : 'Waiting for same-game team context.') : pool.state === 'queued' ? 'Queued - waiting for an assigned worker.' : pool.state === 'blocked' ? (pool.managed ? 'Blocked - investigate this area for its source or task error.' : 'Blocked - see View issues for the cause.') : pool.state === 'paused' ? 'Paused - increase this area allocation or resume maintenance.' : pool.state === 'unknown' ? 'Execution status is unavailable.' : pool.state === 'stopped' ? 'Stopped - repair to start unfinished work again.' : 'Already-claimed work is finishing.' }}</p>
                                        <div v-for="worker in pool.workers" :key="`${worker.job_id}-${worker.server}-${worker.pid}-${worker.attempt}`" data-pregame-execution class="mt-2 rounded border border-[#2b4358] bg-[#0c1822] p-2.5">
                                            <div class="flex flex-wrap items-start gap-2"><span class="mt-1 size-1.5 rounded-full" :class="worker.state === 'running' ? 'bg-sky-400' : 'bg-amber-400'" /><div class="min-w-0 flex-1"><p class="text-[11px] font-semibold text-slate-200">{{ worker.task }}</p><p class="mt-1 text-[9px] text-slate-400">{{ worker.game_date ?? 'Run coordination' }}<span v-if="worker.game_id"> · Game {{ worker.game_id }}</span> · Run #{{ worker.run_id }}</p></div><span class="text-[10px] text-slate-400">{{ elapsed(worker.started_at) }}</span><span class="rounded px-1.5 text-[9px]" :class="tone(worker.state)">{{ label(worker.state) }}</span></div>
                                            <p class="mt-2 text-[9px] text-slate-500">{{ worker.server }} · PID {{ worker.pid }} · {{ worker.queue }}</p><div v-if="worker.state === 'running' && worker.work_progress" class="mt-2"><p class="text-[9px] text-slate-300">{{ worker.work_progress.label }}</p><progress v-if="worker.work_progress.percent != null" :value="worker.work_progress.percent" max="100" aria-label="Worker date progress" class="mt-1 block h-1 w-full accent-sky-500" /></div>
                                        </div>
                                        <p v-if="pool.managed" class="mt-2 text-[9px] text-slate-500">{{ pool.completed }} completed &middot; {{ pool.remaining }} remaining &middot; {{ Number(pool.counts.blocked ?? 0) + Number(pool.counts.failed ?? 0) }} blocked</p><div v-if="pool.categories.length" class="mt-3"><button type="button" :aria-label="`Expand ${pool.name}`" :aria-expanded="expanded === pool.key" :aria-controls="`workstream-${pool.key}`" class="flex items-center gap-1 text-[9px] text-[#80acd0]" @click="expanded = expanded === pool.key ? null : pool.key"><svg aria-hidden="true" viewBox="0 0 20 20" class="size-2.5 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="expanded === pool.key ? 'rotate-180' : ''" fill="currentColor"><path d="m5 7 5 5 5-5z" /></svg>Saved data &amp; inspection</button><div :id="`workstream-${pool.key}`" :aria-hidden="expanded !== pool.key" :inert="expanded !== pool.key" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="expanded === pool.key ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden"><p class="mt-2 text-[9px] text-slate-400">{{ pool.key === 'context' ? 'Player, team, goalie, rankings and travel tasks share this context pool.' : 'League references support context comparisons.' }} Source records retain their original ownership; prediction pathways are unchanged.</p><button v-for="category in pool.categories" :key="category.key" type="button" :aria-label="`Inspect ${category.name}`" class="mr-2 mt-2 rounded border border-[#334c63] px-2 py-1 text-[9px] text-sky-300" @click="inspector.entity = ['players','goalies'].includes(category.key) ? 'player' : 'team'; openPanel('inspector')">{{ category.name }} · {{ number(category.snapshot_count) }} saved rows</button></div></div></div>
                                    </article>
                                    <p v-if="!poolRows.length" class="p-6 text-xs text-slate-400">No pilot workstreams are available.</p>
                                </div>
                                <p class="h-5 px-3 text-[8px] text-slate-500"><span v-if="pregame.worker_activity?.truncated">Showing the first 200 observed executions.</span></p>
                            </section>
                        </div>

                        <aside class="space-y-3">
                            <section class="space-y-2">
                                <div class="flex gap-2"><button type="button" :disabled="busy || (!hasDataGaps && !hasHealthGaps && (!canUpdate || supplementalOnlyGap))" :aria-label="hasDataGaps || hasHealthGaps ? 'Review data gaps' : repairLabel" class="flex min-h-8 flex-1 items-center justify-center gap-2 rounded-md border border-[#4b91fa] bg-gradient-to-b from-[#2878fa] to-[#0754d4] px-3 py-2 text-[11px] font-semibold text-white shadow-[inset_0_1px_0_0_rgb(255_255_255_/_0.15)] hover:brightness-110 disabled:opacity-40" @click="hasDataGaps || hasHealthGaps ? openHealthFindings() : pilotAction('repair')"><span class="text-lg leading-none">↻</span>{{ busy ? 'Submitting…' : hasDataGaps || hasHealthGaps ? 'Review data gaps' : repairLabel }}</button><button type="button" :disabled="!pilot" aria-label="Maintenance options" class="rounded-md border border-[#334c63] bg-gradient-to-b from-[#1b2c3d] to-[#0b1722] px-3 text-sm disabled:opacity-40" @click="openPanel('maintenance')">⋯</button></div>
                                <div class="flex gap-2"><button type="button" :disabled="busy || !['queued','running'].includes(run?.status)" aria-label="Pause" class="flex min-h-7 flex-1 items-center justify-center gap-1 rounded border border-[#334c63] bg-[#101d29] text-[10px] disabled:opacity-30" @click="pilotAction('pause')"><WorkspaceIcon name="pause" class="size-3" />Pause</button><button type="button" :disabled="busy || !(['paused','pausing'].includes(run?.status) || run?.retryable)" aria-label="Resume" class="flex min-h-7 flex-1 items-center justify-center gap-1 rounded border border-[#334c63] bg-[#101d29] text-[10px] disabled:opacity-30" @click="pilotAction('resume')"><WorkspaceIcon name="predictions" class="size-3 text-emerald-400" />Resume</button><button type="button" :disabled="busy || !['queued','running','pausing','paused'].includes(run?.status)" aria-label="Stop" class="flex min-h-7 flex-1 items-center justify-center gap-1 rounded border border-[#334c63] bg-[#101d29] text-[10px] disabled:opacity-30" @click="pilotAction('stop')"><WorkspaceIcon name="stop" class="size-3 text-red-400" />Stop</button></div>
                            </section>
                            <section class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e] p-3"><div class="mb-2 flex items-center gap-2"><WorkspaceIcon name="alert" class="size-[18px] text-red-400" /><h3 class="text-[12px] font-bold">Needs Attention <span class="text-slate-400">({{ pregame.issues.length }})</span></h3><button type="button" class="ml-auto text-[9px] text-[#65b5ef]" @click="openPanel('repair')">View all →</button></div>
                                <p v-if="!pregame.issues.length" class="py-2 text-[10px] leading-relaxed text-slate-400">No tracked maintenance errors or team-coverage gaps. Inspect metrics to verify individual quality.</p>
                                <article v-for="issue in pregame.issues.slice(0, 3)" :key="issue.title" class="flex gap-2 border-t border-[#253847] py-2"><WorkspaceIcon name="alert" class="mt-0.5 size-5 shrink-0 text-[#e4b53d]" /><div class="min-w-0"><h4 class="text-[10px] font-semibold text-slate-200">{{ issue.title }}</h4><p class="mt-1 text-[9px] leading-[1.4] text-[#a7b7c7]">{{ issue.detail }}</p></div></article>
                            </section>
                            <section class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e] p-3"><div class="flex items-center gap-2"><WorkspaceIcon name="gear" class="size-[18px] text-slate-300" /><h3 class="text-[12px] font-bold">Automation</h3><span class="rounded-full px-1.5 py-0.5 text-[8px] font-bold" :class="pregame.automation?.enabled ? 'bg-emerald-500/20 text-emerald-300' : 'bg-slate-600/20 text-slate-400'">{{ pregame.automation?.enabled ? 'ON' : 'OFF' }}</span><button type="button" :disabled="!pilot" class="ml-auto text-[9px] text-[#65b5ef] disabled:opacity-30" @click="openSettings(pilotModel ?? { id: pilot.id })">Settings ⚙</button></div>
                                <div class="mt-3 space-y-2 text-[9px] text-slate-300"><p class="flex items-center justify-between"><span class="flex items-center gap-2"><WorkspaceIcon name="check" class="size-3 text-emerald-400" />Pregame context refresh</span><span class="text-slate-400">Sep2026</span></p><p class="flex items-center justify-between"><span class="flex items-center gap-2"><WorkspaceIcon name="check" class="size-3 text-emerald-400" />Committed work preserved</span><span class="text-slate-400">On resume</span></p><p class="flex items-center justify-between"><span class="flex items-center gap-2"><WorkspaceIcon name="workers" class="size-3 text-slate-400" />League / context limits</span><button type="button" :disabled="!pilot" class="text-[#65b5ef]" @click="workerPanel">{{ pregame.limits?.league ?? '—' }} / {{ pregame.limits?.context ?? '—' }}</button></p></div>
                            </section>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2 px-1"><button v-for="[key,title,icon] in [['definitions','Metric definitions','book'],['inspector','Context inspector','search'],['history','Maintenance history','history']]" :key="key" type="button" class="flex items-center gap-1 text-[9px] text-[#80acd0] hover:text-white" @click="openPanel(key)"><WorkspaceIcon :name="icon" class="size-3" />{{ title }}</button></div>
                        </aside>

                        <div class="grid gap-3 lg:grid-cols-[1.12fr_.88fr_1.25fr] xl:col-span-2">
                            <section aria-label="Queue claims" class="rounded-md border border-[#2b4358] bg-[#101d29] p-3"><div class="flex items-center gap-2"><h3 class="text-[12px] font-bold">Queue &amp; history</h3><button type="button" class="ml-auto text-[9px] text-[#65b5ef]" @click="openPanel('history')">View history →</button></div><p class="mt-2 text-[10px] text-slate-400">{{ managedGoals ? goalAreas.reduce((total, area) => total + Number(area.counts.claimed ?? 0), 0) : pregame.workers.length }} {{ managedGoals ? 'tasks queued for assigned workers' : 'date claims - queued or executing' }}</p><p class="mt-1 text-[9px] text-slate-500">{{ managedGoals ? 'Assigned area capacity' : 'Configured capacity' }}: {{ assignedLimit }} {{ managedGoals ? 'task slots' : 'simultaneous date claims' }}. Actual executing workers are listed above.</p><p v-if="!managedGoals && !pregame.workers.length" class="mt-3 text-[10px] text-slate-400">No date jobs are claimed. Saved data can remain usable while processing is idle.</p><details v-if="!managedGoals && pregame.workers.length" class="mt-3 text-[9px] text-[#80acd0]"><summary class="cursor-pointer">Inspect date claims</summary><div v-for="worker in pregame.workers" :key="worker.key" class="mt-2 flex justify-between gap-2"><span>{{ label(worker.stage) }} · {{ worker.date }}</span><span :class="tone(worker.state)">{{ label(worker.state) }}</span></div></details></section>
                            <section class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e] p-3"><div class="flex items-center gap-2"><WorkspaceIcon name="workers" class="size-4 text-slate-300" /><h3 class="text-[12px] font-bold">Worker Allocation</h3><button type="button" :disabled="!pilot" aria-label="Edit claim allocation" class="ml-auto text-[9px] text-[#65b5ef] disabled:opacity-30" @click="workerPanel">Manage →</button></div><div class="mt-3 flex items-center gap-4"><div class="relative size-[112px] shrink-0"><svg viewBox="0 0 100 100" class="size-full" role="img" :aria-label="`${claimUse ?? 0}% of configured claim capacity in use`"><circle cx="50" cy="50" r="38" fill="none" stroke="#213444" stroke-width="10" /><circle cx="50" cy="50" r="38" fill="none" stroke="#22c575" stroke-width="10" :stroke-dasharray="`${Math.min(100, claimUse ?? 0) * 2.3876} 238.76`" transform="rotate(-90 50 50)" /></svg><div class="absolute inset-0 flex flex-col items-center justify-center"><strong class="text-xl">{{ claimUse == null ? '—' : `${claimUse}%` }}</strong><span class="text-[9px] text-slate-400">{{ managedGoals ? 'Assignment use' : 'Claim use' }}</span></div></div><div class="min-w-0 flex-1 space-y-2 text-[9px]"><p v-for="pool in (managedGoals ? goalAreas.map(area => area.key) : ['league','context'])" :key="pool" class="flex items-center justify-between gap-2"><span class="flex items-center gap-2"><span class="size-2 rounded-full" :class="pool === 'league' ? 'bg-emerald-400' : 'bg-sky-400'" />{{ label(pool) }}</span><strong>{{ managedGoals ? goalAreas.find(area => area.key === pool)?.worker_limit ?? '—' : pregame.limits?.[pool] ?? '—' }}</strong></p><p class="border-t border-[#293b4b] pt-2 text-[8px] leading-relaxed text-slate-500">{{ managedGoals ? 'Assigned task capacity across six areas. Executing workers are shown in their area rows.' : 'Configured date claims, not physical worker processes. Context is shared across five workstreams.' }}</p></div></div></section>
                            <section class="rounded-md border border-[#2b4358] bg-gradient-to-b from-[#142330] to-[#0a151e] p-3"><div class="flex items-center gap-2"><WorkspaceIcon name="calendar" class="size-4 text-slate-300" /><h3 class="text-[12px] font-bold">Coverage &amp; Freshness</h3><span class="ml-auto text-[8px] text-slate-400">All source seasons</span></div>
                                <div v-if="dateMonths.length" class="mt-3"><div class="mb-1 flex pl-12"><span v-for="month in dateMonths" :key="month.key" class="flex-1 text-center text-[8px] uppercase text-slate-400">{{ month.label }}</span></div><div class="flex items-center gap-2"><span class="w-10 shrink-0 text-[8px] text-slate-300">Coverage</span><div class="flex min-w-0 flex-1 gap-1"><div v-for="month in dateMonths" :key="month.key" class="flex min-w-0 flex-1 gap-px"><span v-for="day in month.days" :key="day.date" :title="`${day.date}: ${day.covered}/${day.games} games with both team snapshots`" class="h-3 min-w-0 flex-1 rounded-[1px]" :class="dateState(day)" /></div></div></div><div class="mt-1 flex items-center gap-2"><span class="w-10 shrink-0 text-[8px] text-slate-300">Freshness</span><div class="flex min-w-0 flex-1 gap-1"><div v-for="month in dateMonths" :key="month.key" class="flex min-w-0 flex-1 gap-px"><span v-for="day in month.days" :key="day.date" title="Source freshness has not been independently revalidated" class="h-3 min-w-0 flex-1 rounded-[1px] bg-[#263b4d]" /></div></div></div></div>
                                <div class="mt-3 grid grid-cols-2 gap-2"><div class="rounded border border-[#2a4051] bg-[#0d1a26] p-2"><p class="text-[8px] text-slate-400">Team Snapshot Coverage</p><p class="mt-1 text-[12px] font-semibold">{{ number(sharedCoverage.covered) }} / {{ number(sharedCoverage.games) }}</p></div><div class="rounded border border-[#2a4051] bg-[#0d1a26] p-2"><p class="text-[8px] text-slate-400">Freshness</p><p class="mt-1 text-[10px] text-slate-400">Not independently measured</p></div></div><p class="mt-2 text-[8px] leading-relaxed text-slate-500">Counts do not certify every player or metric. Checked {{ time(pregame.counts_checked_at) }}.</p>
                                <details class="mt-2 text-[9px] text-[#80acd0]"><summary class="cursor-pointer">All season coverage</summary><div v-for="season in pregame.coverage" :key="season.season" class="mt-2"><div class="mb-1 flex justify-between text-[9px]"><span>{{ season.season }}</span><span class="text-slate-400">{{ number(season.covered) }} / {{ number(season.games) }}</span></div><progress :value="season.covered" :max="season.games || 1" class="h-1 w-full accent-emerald-500" /></div></details>
                            </section>
                        </div>
                    </div>
                </template>
            </section>
        </div>

        <DialogRoot :open="panel !== null" @update:open="value => { if (!value) closePanel(); }"><DialogPortal>
            <Transition enter-active-class="transition-opacity duration-200" leave-active-class="transition-opacity duration-150" enter-from-class="opacity-0" leave-to-class="opacity-0"><DialogOverlay class="fixed inset-0 z-[60] bg-black/70 motion-reduce:transition-none" /></Transition>
            <Transition enter-active-class="transition-transform duration-500 ease-out motion-reduce:transition-none" leave-active-class="transition-transform duration-300 ease-in motion-reduce:transition-none" enter-from-class="translate-x-full" leave-to-class="translate-x-full"><DialogContent :id="panel === 'repair' ? 'sat-pregame-issues-panel' : undefined" class="fixed inset-y-0 right-0 z-[61] flex w-full max-w-xl flex-col border-l border-slate-700 bg-[#171d23] text-slate-100 shadow-xl focus:outline-none" @escape-key-down="event => { if (busy) event.preventDefault(); }" @interact-outside="event => { if (busy) event.preventDefault(); }">
                <header class="flex items-start justify-between gap-4 border-b border-slate-800 p-5"><div><DialogTitle :data-finding-heading="findingHeading ? '' : undefined" class="text-lg font-semibold">{{ findingHeading || panelTitle }}</DialogTitle><DialogDescription :data-finding-context="findingHeading ? '' : undefined" class="mt-1 text-xs text-slate-400">{{ findingHeading ? findingDescription : panelModel ? panelModel.name : pilot ? 'Shared Pregame facts · source-aware maintenance' : 'SAT Models HQ' }}</DialogDescription><p v-if="findingHeading" class="mt-2 text-[10px] text-slate-500">{{ panelTitle }}</p></div><button type="button" :disabled="busy" aria-label="Close panel" class="rounded-md px-2 py-1 text-slate-400 disabled:opacity-40" @click="closePanel">✕</button></header>
                <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5 pb-24 sm:pb-5"><p v-if="failure" role="alert" class="rounded-lg border border-red-500/30 bg-red-500/10 p-3 text-xs text-red-200">{{ failure }}</p>
                    <nav v-if="['tier-one', 'tier-two'].includes(panel) && findingTrail.length" aria-label="Finding trail" class="mb-3 flex flex-wrap gap-2 text-[10px] text-sky-200"><button type="button" class="underline" @click="returnToFinding">Tier 3 finding</button><button v-for="(target, index) in findingTrail" :key="`${target.tier}:${target.dataset}:${target.game_id}`" type="button" class="underline" @click="navigateFinding(target, index)">Tier {{ target.tier }} · {{ target.dataset || 'Saved prerequisites' }} · {{ target.game_id }}</button></nav>
                    <section v-if="['tier-one', 'tier-two'].includes(panel) && prerequisiteResolution" data-prerequisite-resolution class="rounded border border-slate-700 bg-[#101d29] p-2 text-[11px]">
                        <p v-if="prerequisiteResolution.loading" role="status" class="text-sky-200">Reading this game’s saved prerequisite checks…</p>
                        <p v-else-if="prerequisiteResolution.error" class="text-amber-200">{{ prerequisiteResolution.error }}</p>
                        <template v-else><p class="text-slate-200">{{ prerequisiteResolution.message }}</p>
                            <p v-if="prerequisiteResolution.original_error" class="mt-1 text-[10px]" :class="prerequisiteResolution.original_resolved ? 'text-emerald-300' : 'text-slate-400'">{{ prerequisiteResolution.original_resolved ? 'Previous issue now passes' : 'Recorded cause' }}: {{ prerequisiteResolution.original_error }}</p>
                            <div class="mt-2 flex flex-wrap gap-2"><button v-for="target in prerequisiteResolution.targets" :key="`${target.tier}:${target.dataset}`" type="button" data-resolved-prerequisite class="text-left text-sky-200 underline decoration-dotted underline-offset-2" @click="navigateFinding({ ...target, origin: findingTrail[0]?.origin, resolution: prerequisiteResolution })">Tier {{ target.tier }} · {{ target.tier === 1 ? tierOneNames[target.dataset] : factDefinitions.find(row => row.key === target.dataset)?.name }}<span v-if="target.stale"> · awaiting recheck</span></button></div>
                        </template>
                        <section v-if="prerequisiteResolution.status === 'ready'" data-prerequisite-pregame aria-label="Tier 3 pregame calculation" class="mt-3 rounded border border-sky-500/25 bg-[#0b1823] p-3">
                            <div class="flex items-center justify-between gap-2"><h3 class="font-semibold text-slate-100">Tier 3 · Pregame calculation</h3><span role="status" :class="prerequisiteResolution.pregame?.status === 'completed' ? 'text-emerald-300' : prerequisiteResolution.pregame?.status === 'failed' ? 'text-amber-200' : 'text-sky-200'">{{ prerequisitePregameLabel(prerequisiteResolution.pregame?.status) }}</span></div>
                            <template v-if="prerequisiteResolution.pregame"><p class="mt-2 text-slate-300">{{ prerequisiteResolution.pregame.phase }}</p>
                                <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-[10px] text-slate-400"><span>{{ prerequisiteResolution.pregame.workers }} workers executing</span><span v-if="prerequisiteResolution.pregame.total_tasks">{{ prerequisiteResolution.pregame.completed_tasks }} / {{ prerequisiteResolution.pregame.total_tasks }} tasks complete</span><span v-if="prerequisiteResolution.pregame.run_id">Worker #{{ prerequisiteResolution.pregame.run_id }}</span></div>
                                <progress v-if="prerequisiteResolution.pregame.total_tasks" aria-label="Pregame calculation tasks" :value="prerequisiteResolution.pregame.completed_tasks" :max="prerequisiteResolution.pregame.total_tasks" class="mt-2 h-1 w-full accent-sky-400" />
                                <p v-if="recoveryProgress(prerequisiteResolution.pregame.progress)" class="mt-1 text-[10px] text-slate-300">{{ recoveryProgress(prerequisiteResolution.pregame.progress) }}</p>
                                <p v-if="prerequisiteResolution.pregame.last_activity_at" class="mt-1 text-[9px] text-slate-500">Last progress {{ time(prerequisiteResolution.pregame.last_activity_at) }}</p>
                                <p v-if="prerequisiteResolution.pregame.reason" class="mt-2 text-[10px] text-amber-200">{{ prerequisiteResolution.pregame.reason }}</p>
                                <button v-if="prerequisiteResolution.pregame.can_recalculate" type="button" data-recalculate-pregame :disabled="pregameRepairBusy || !prerequisiteResolution.evidence_token" class="mt-3 rounded bg-sky-600 px-3 py-1.5 text-[11px] font-semibold text-white transition-colors duration-150 hover:bg-sky-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-40 motion-reduce:transition-none" @click="recalculatePrerequisitePregame">{{ pregameRepairBusy ? 'Queuing…' : 'Recalculate pregame' }}</button>
                            </template><p v-else class="mt-2 text-slate-400">Calculation status is unavailable. Refresh saved checks.</p>
                            <p class="mt-1 min-h-4 text-[10px] text-amber-200" :role="pregameRepairError ? 'alert' : undefined">{{ pregameRepairError }}</p>
                        </section>
                        <button v-if="!prerequisiteResolution.loading" type="button" class="mt-2 text-sky-200 underline" @click="navigateFinding({ ...highlightedFinding, dataset: '', tier: 2, resolution: null }, findingTrail.length - 1)">Refresh saved checks</button>
                    </section>
                    <SourceHealth v-if="panel === 'tier-one' && tierOneSeasons.length" :key="`${tierOneSource}:${sourceFocusedGameId}`" :initial-source="tierOneSource" :initial-game-id="sourceFocusedGameId" :initial-season="tierOneInitialSeason" :scope-seasons="tierOneSeasons" :workspace="true" @changed="loadHealth" @context-change="clearFindingTrail" />
                    <TierTwoFactFindings v-if="panel === 'tier-two' && factSelection" :name="factDefinitions.find(row => row.key === factSelection)?.name ?? 'Summarized facts'"
                        :fact-type="factSelection" :heading-in-drawer="true" :exposure-focus="exposureFindingActive" @event-context="eventContext = $event"
                        :seasons="factSeasons" :season="factSeason" :filter="factFilter" :data="factData" :loading="factLoading"
                        :error="factError" :busy="factRepairBusy" :confirmation="factConfirmation" :focused-game-id="factFocusedGameId"
                        @select="selectFactQuery" @page="factPage = $event; loadFactFindings()" @repair="repairFact"
                        @cancel="factConfirmation = null" @sources="navigateFinding" @clear-focus="clearFactFocus" @retry="loadFactFindings" @repair-game="repairGame" />
                    <form v-if="panel === 'create'" class="space-y-4" @submit.prevent="saveModel"><label class="block text-xs">Name<input v-model="createForm.name" required maxlength="160" class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><label class="block text-xs">Version<input v-model="createForm.model_version" required class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><fieldset><legend class="mb-2 text-xs">Training seasons</legend><label v-for="season in seasonOptions" :key="season" class="mr-4 inline-flex items-center gap-2 py-2 text-xs"><input v-model="createForm.train_season_ids" type="checkbox" :value="season" class="rounded border-slate-700 bg-[#10151b] text-sky-500" />{{ season }}</label></fieldset><label v-for="[key,title] in [['test_season_id','Test season'],['projection_season_id','Projection season']]" :key="key" class="block text-xs">{{ title }}<input v-model="createForm[key]" pattern="[0-9]{8}" placeholder="20252026" class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><label class="block text-xs">Notes<textarea v-model="createForm.notes" rows="3" class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><button type="submit" :disabled="busy" class="rounded-lg bg-sky-600 px-4 py-2 text-sm disabled:opacity-40">{{ busy ? 'Saving…' : 'Create Model' }}</button></form>
                    <template v-if="panel === 'actions'"><p v-if="confirmation" class="rounded-lg border border-amber-500/30 p-3 text-xs text-amber-200">{{ confirmation }} will recalculate this model’s selected scope. Press the same action again to confirm.</p><section v-for="group in [...new Set(panelModel.actions.map(action => action.group))]" :key="group"><h3 class="mb-2 text-[10px] font-semibold uppercase tracking-wide text-slate-500">{{ group }}</h3><div class="divide-y divide-slate-800"><template v-for="action in panelModel.actions.filter(item => item.group === group)" :key="action.label"><a v-if="action.link && action.enabled" :href="actionHref(action)" class="block rounded-md px-3 py-2.5 text-xs text-slate-200 hover:bg-slate-800">{{ action.label }} ↗</a><button v-else type="button" :disabled="busy || !action.enabled" :title="action.reason || (!action.enabled ? 'Required inputs or an idle build are needed.' : '')" class="block w-full rounded-md px-3 py-2.5 text-left text-xs text-slate-200 hover:bg-slate-800 disabled:opacity-30" @click="modelAction(action)">{{ action.label }}</button></template></div></section></template>
                    <template v-if="panel === 'automation'"><p v-if="loading" role="status" class="text-sm text-slate-400">Loading settings…</p><form v-else-if="!failure" class="space-y-5" @submit.prevent="mutate('put', panelModel.automation?.settings_url ?? `${base}/${panelModel.id}/context/auto-sync`, { ...settings })"><label class="flex items-center justify-between text-sm">Include Update Pregame<input v-model="settings.include_update_pregame" type="checkbox" class="rounded border-slate-700 bg-[#10151b] text-sky-500" /></label><label class="block text-xs">Frequency (hours)<input v-model.number="settings.frequency_hours" type="number" min="1" max="168" required class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><label class="block text-xs">Start time · America/Toronto<input v-model="settings.start_time" type="time" required class="mt-1 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><p class="text-xs text-slate-400">Update fills missing Test context, or prediction-season context when there is no Test season. Train remains an input.</p><button type="submit" :disabled="busy" class="rounded-lg bg-sky-600 px-4 py-2 text-sm disabled:opacity-40">Save settings</button><button v-if="panelModel.automation" type="button" :disabled="busy" class="ml-3 text-xs text-sky-300" @click="toggleAutomation(panelModel)">{{ panelModel.automation.enabled ? 'Disable automation' : 'Enable automation' }}</button></form></template>
                    <section v-if="['area', 'repair'].includes(panel) && sourceRepairs.length" aria-label="Game repair progress" class="mb-5 space-y-3">
                        <h3 class="text-sm font-semibold">{{ sourceRepairCounts.repaired }} / {{ sourceRepairCounts.total }} games repaired</h3>
                        <p class="text-xs text-slate-400">{{ sourceRepairCounts.imported }} imported · {{ sourceRepairCounts.total - sourceRepairCounts.repaired - sourceRepairCounts.failed }} remaining · {{ sourceRepairCounts.failed }} failed</p>
                        <progress aria-label="Source and context repair progress" :value="sourceRepairCounts.repaired" :max="sourceRepairCounts.total" class="h-1 w-full accent-sky-500" />
                        <p v-if="sourceRepairCounts.imported < sourceRepairCounts.total && runActive" class="text-[10px] text-slate-400">Context calculation waits for the historical source imports it needs. Full imports include shot facts and on-ice processing.</p>
                        <div class="max-h-[45vh] overflow-y-auto rounded-lg border border-slate-700">
                            <article v-for="game in sourceRepairs" :key="game.game_id" data-source-repair class="border-b border-slate-800 px-3 py-2 last:border-0">
                                <div class="flex items-center gap-2 text-xs"><strong>{{ game.matchup }}</strong><span class="text-[10px] text-slate-500">{{ game.date }}</span><span class="ml-auto" :class="tone(game.state === 'repaired' ? 'complete' : game.state)">{{ repairStep(game.state) }}</span></div>
                                <p class="mt-1 text-[9px] text-slate-500">Game {{ game.game_id }} · Import #{{ game.import_run_id }}</p>
                                <p v-if="game.total_stages" class="mt-1 text-[9px] text-slate-400">{{ game.completed_stages }} / {{ game.total_stages }} import stages<span v-if="game.current_stage"> · {{ label(game.current_stage.replaceAll('-', ' ')) }}</span></p>
                                <p v-if="game.source_verified === false" class="mt-1 text-[10px] text-amber-200">Import finished; source verification still found a problem.</p><p v-else-if="game.source_verified" class="mt-1 text-[10px] text-emerald-300">Sources verified · {{ time(game.verified_at) }}</p><p v-if="game.error" class="mt-1 text-[10px] text-red-300">{{ game.error }}</p>
                                <button v-if="game.state === 'failed'" type="button" :disabled="busy || runActive || ['paused','pausing'].includes(run?.status)" class="mt-1 text-[10px] text-sky-300 disabled:opacity-40" @click="mutate('post', pregame.repair_url, { game_id: game.game_id })">Retry {{ game.matchup }}</button>
                            </article>
                        </div>
                    </section>
                    <section v-if="['area', 'repair'].includes(panel) && pregame.incomplete_contexts?.length" class="mb-5 space-y-2 text-xs">
                        <h3 class="font-semibold text-amber-200">Incomplete recent windows</h3><p class="text-slate-400">Other metrics remain usable. Inspect each game's player metrics for unavailable windows and their samples.</p>
                        <div class="max-h-48 overflow-y-auto"><p v-for="game in pregame.incomplete_contexts" :key="game.game_id" class="border-b border-slate-800 py-2">{{ game.date }} · Game {{ game.game_id }} · Players {{ game.player_ids.join(', ') }}<button type="button" class="ml-2 text-sky-300" @click="inspector.game_id = game.game_id; inspector.entity = 'player'; openPanel('inspector'); inspect()">Inspect player windows</button></p></div>
                        <p v-if="pregame.incomplete_contexts_truncated" class="text-slate-500">Showing the first 50 affected games.</p>
                    </section>
                    <form v-if="panel === 'workers'" class="space-y-5" @submit.prevent="managedGoals ? mutate('put', pregame.goals_url, { areas: { ...areaLimits } }) : mutate('put', pregame.workers_url, { ...limits })">
                        <template v-if="managedGoals"><p class="text-xs leading-relaxed text-slate-400">Assign concurrent task slots to each area. Zero pauses new assignments. Claimed tasks finish their current page; changed limits apply to subsequent assignments.</p><label v-for="area in goalAreas" :key="area.key" class="block text-sm">{{ area.name }} workers<input v-model.number="areaLimits[area.key]" :aria-label="`${area.name} allocation`" type="number" min="0" max="25" required class="mt-2 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label><p class="text-xs text-slate-500">Maximum combined allocation: 25. These are task limits on existing Horizon workers.</p></template>
                        <template v-else><p class="text-xs leading-relaxed text-slate-400">Existing maintenance uses league/context date limits. This does not add Horizon workers.</p><label v-for="key in ['league','context']" :key="key" class="block text-sm">{{ label(key) }} claims<input v-model.number="limits[key]" type="number" min="1" max="25" required class="mt-2 w-full rounded-lg border-slate-700 bg-[#10151b] text-sm" /></label></template><button type="submit" :disabled="busy || !pilot" class="rounded-lg bg-sky-600 px-4 py-2 text-sm disabled:opacity-40">Save allocation</button>
                    </form>
                    <section v-if="panel === 'area' && selectedArea" class="space-y-4 text-sm"><p class="text-slate-300">{{ selectedArea.goal }}</p><p class="text-xs text-slate-400">{{ label(selectedArea.state) }} &middot; {{ selectedArea.completed }} completed &middot; {{ selectedArea.remaining }} remaining &middot; {{ selectedArea.workers.length }} executing / {{ selectedArea.worker_limit }} assigned</p><p v-if="selectedArea.last_error" class="text-xs text-amber-200">{{ selectedArea.last_error }}</p><p v-if="!selectedArea.enrolled" class="text-xs text-amber-200">This area has not been assessed yet. Repair checks existing context before scheduling gaps.</p><p v-if="selectedArea.state === 'waiting'" class="text-xs text-amber-200">{{ selectedArea.key === 'rankings' ? 'Requires completed metrics and league references. Check the other area allocations.' : 'Requires same-game team context. Check the Teams allocation.' }}</p><article v-for="blocker in selectedArea.blockers" :key="blocker.id" class="rounded border border-amber-500/30 p-3 text-xs"><p class="font-semibold">{{ blocker.game_date ?? '' }} Task #{{ blocker.id }}<span v-if="blocker.nhl_game_id"> &middot; Game {{ blocker.nhl_game_id }}</span></p><p class="mt-1 text-slate-400">{{ blocker.last_error }}</p></article><p v-if="selectedArea.blockers_truncated" class="text-[10px] text-slate-500">Showing the first 50 blockers.</p><p v-if="selectedArea.state === 'complete'" class="text-xs text-emerald-300">Goal satisfied. No work is currently required.</p><button type="button" :disabled="busy || !pilot || ['paused','pausing'].includes(run?.status) || (!canUpdate && !selectedArea.blockers.length)" class="w-full rounded bg-sky-600 p-3 text-sm disabled:opacity-40" @click="mutate('post', pregame.repair_url, { area: selectedArea.key })">Assess and repair {{ selectedArea.name }}</button></section>
                    <section v-if="panel === 'repair'" class="space-y-4 text-sm">
                        <p v-if="!pregame?.issues?.length && !healthReasons.length" class="text-xs text-slate-400">No tracked pregame issues.</p>
                        <p v-if="runActive && issueAction !== 'replace'" class="rounded border border-sky-500/20 p-3 text-xs text-sky-200">Run #{{ run.id }} is still {{ run.status }}. This is the existing run shown above; another repair can start after it finishes or is stopped.</p>
                        <p v-if="issueAction === 'replace'" class="rounded border border-amber-500/30 p-3 text-xs text-amber-200">Run #{{ run.id }} uses older repair settings. Replace it here to stop unfinished work and start the corrected repair. Saved snapshots will be retained.</p>
                        <section v-for="diagnosis in diagnoses" :key="diagnosis.code" :data-diagnosis="diagnosis.code" class="rounded-lg border border-amber-500/25 bg-[#101820] p-3">
                            <div class="flex items-start justify-between gap-3"><h3 class="text-sm font-semibold text-amber-200">{{ diagnosis.title }}</h3><span class="shrink-0 text-[11px] text-slate-400">{{ diagnosis.game_count }} games</span></div>
                            <p class="mt-2 text-xs leading-relaxed text-slate-300">{{ diagnosis.detail }}</p>
                            <p class="mt-3 text-[11px] font-semibold text-slate-200">How to fix</p>
                            <p class="mt-1 text-xs leading-relaxed text-slate-400">{{ diagnosis.repair }}</p>
                            <p class="mt-2 text-[10px] leading-relaxed text-slate-500">Repair uses a Full import for only the affected source games, verifies the stored results, then rebuilds context. The issue stays visible if verification fails.</p>
                            <details class="mt-3"><summary class="cursor-pointer rounded text-xs text-sky-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300">Affected games and evidence ({{ diagnosis.game_count }})</summary>
                                <div class="mt-2 max-h-64 overflow-y-auto overscroll-contain"><article v-for="game in diagnosis.games" :key="game.game_id" class="border-t border-slate-700 py-2 text-[11px]">
                                    <p class="font-semibold">{{ game.date }} · {{ game.matchup ?? '' }} · {{ game.game_id }}</p><p class="mt-1 text-slate-400">{{ game.detail }}</p>
                                    <p v-for="(evidence, index) in game.evidence" :key="index" class="mt-1 break-words text-[10px] leading-relaxed text-slate-300">{{ diagnosisEvidence(evidence) }}</p>
                                    <p v-if="game.affected_records > game.evidence.length && game.evidence.length" class="mt-1 text-[10px] text-slate-500">First {{ game.evidence.length }} of {{ game.affected_records }} affected records.</p>
                                    <p v-if="game.import_run_id" class="mt-1 text-[10px] text-slate-500">Source import #{{ game.import_run_id }}<span v-if="game.verified_at"> · Last checked {{ time(game.verified_at) }}</span></p>
                                </article></div>
                            </details>
                            <button v-if="!runActive && !['paused', 'pausing'].includes(run?.status) && !run?.replaceable_outdated_repair" type="button" :disabled="busy" class="mt-3 w-full rounded-md bg-sky-600 px-3 py-2 text-xs font-semibold transition-colors duration-150 hover:bg-sky-500 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-sky-300 disabled:opacity-40 motion-reduce:transition-none" @click="repairDiagnosis(diagnosis)">Repair {{ diagnosis.game_count }} affected games</button>
                        </section>
                        <section v-if="healthReasons.length" aria-label="Shared data findings" class="space-y-2"><h3 class="text-xs font-semibold text-slate-200">{{ selectedHealthLayerName }} · {{ completenessFilter === 'all' ? 'Findings' : `${label(completenessFilter)} games` }}</h3><button v-if="completenessFilter !== 'all'" type="button" class="text-xs text-sky-300" @click="completenessFilter = 'all'">Show all data gaps</button><p class="text-[10px] text-slate-400">Game samples are limited to 10 per status and cause. Unknown counts describe unavailable evidence, not confirmed missing data. Counts include all assessed games; one game can have several causes.</p><article v-for="reason in healthReasons" :key="reason.code" class="rounded border border-amber-500/20 p-3"><h4 class="text-xs font-semibold text-amber-200">{{ reasonText[reason.code]?.[0] ?? label(reason.code) }} · {{ number(reason.games) }} games total</h4><p class="mt-1 text-[11px] text-slate-400">{{ reasonText[reason.code]?.[1] }}</p><div v-for="sample in reason.samples" :key="sample.game_id" class="mt-3 space-y-2 border-t border-slate-700 pt-2 text-[10px]"><p>{{ sample.date }} · {{ sample.game_id }}<span v-if="sample.status" class="ml-2 text-slate-400">{{ label(sample.status) }}</span></p><p v-for="(detail, index) in sample.details ?? []" :key="index" class="break-words text-slate-400"><span v-if="detail.entity">{{ detail.player_id ? `Player ${detail.player_id}` : `Team ${detail.team_id}` }} · {{ detail.window }} · {{ detail.strength }}</span><span v-if="detail.missing_metrics?.length"> · Missing rows: {{ detail.missing_metrics.join(', ') }}</span><span v-if="detail.unavailable_metrics?.length"> · Unavailable values: {{ detail.unavailable_metrics.join(', ') }}</span><span v-if="detail.missing_history_games"> · {{ detail.missing_history_games }} historical games missing source data</span><span v-if="detail.reference_gaps"> · {{ detail.reference_gaps }} incomplete comparisons</span><span v-if="detail.reference_unknown"> · {{ detail.reference_unknown }} comparison references unknown</span><span v-if="detail.missing_sources">Missing sources: {{ detail.missing_sources.join(', ') }}</span><span v-if="detail.description">{{ detail.description }}</span><span v-for="(evidence, evidenceIndex) in detail.evidence ?? []" :key="evidenceIndex" class="block">{{ diagnosisEvidence(evidence) }}</span><span v-if="detail.repair" class="block text-sky-200">{{ detail.repair }}</span></p><div class="flex flex-wrap gap-3"><button type="button" class="text-sky-300" @click="inspectSample(sample)">Inspect facts</button><template v-for="id in sample.source_model_ids" :key="id"><button v-if="pregame.counts_checked_at && sample.status" type="button" :disabled="busy || (healthLayer !== 'sources' && id === pilot?.id && runActive)" class="text-sky-300 disabled:text-slate-500" @click="repairSample(sample, id)">{{ sampleConfirmation === `${sample.game_id}:${id}` ? `Confirm ${healthLayer === 'sources' ? 'source import' : 'rebuild'} ${sample.game_id} · ${sourceName(id)}` : `${healthLayer === 'sources' ? 'Full source import' : 'Rebuild this game'} · ${sourceName(id)}` }}</button><button v-if="models.some(model => model.id === id)" type="button" class="text-sky-300" @click="sourceActions(id)">Manage {{ sourceName(id) }}</button></template></div><p v-if="sampleConfirmation?.startsWith(`${sample.game_id}:`)" class="text-amber-200">{{ healthLayer === 'sources' ? 'Run the canonical Full import for only this source game?' : 'Rebuild only this target game’s context? Repair its historical source games first if inputs are incomplete.' }} Other games remain untouched.</p></div></article></section>
                        <h3 class="text-xs font-semibold text-slate-200">Source maintenance findings</h3>
                        <article v-for="issue in (pregame?.issues ?? []).filter(item => !item.source_code)" :key="issue.title" class="rounded border border-amber-500/20 p-3"><h3 class="text-xs font-semibold text-amber-200">{{ issue.title }}</h3><p class="mt-1 text-[11px] leading-relaxed text-slate-400">{{ issue.detail }}</p></article>
                        <section v-if="!diagnoses.length && pregame?.blocked_games?.length" aria-label="Source blockers" class="space-y-2"><h3 class="text-xs font-semibold text-amber-200">Blocked games · latest run</h3><div class="max-h-64 overflow-y-auto"><article v-for="game in pregame.blocked_games" :key="game.nhl_game_id" class="border-b border-slate-700 py-2 text-[11px]"><p class="font-semibold text-slate-200">{{ game.game_date }} · {{ game.nhl_game_id }}</p><p class="mt-1 text-slate-400">{{ game.last_error ?? 'Source readiness unavailable; assess these source games with the current repair.' }}</p></article></div><p v-if="pregame.blocked_games_truncated" class="text-[10px] text-slate-500">Showing the first 100 blocked games.</p></section>
                        <p class="text-xs leading-relaxed text-slate-400">Source verification and saved context determine repair success. A finished import alone does not clear an issue.</p>
                        <button v-if="runActive && issueAction !== 'replace'" type="button" :disabled="busy" class="w-full rounded border border-red-500/40 p-3 text-xs text-red-300 disabled:opacity-40" @click="pilotAction('stop')">Stop run #{{ run.id }} to repair sources</button>
                        <p v-if="confirmation === 'replace'" role="status" class="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-xs text-amber-100">Stop run #{{ replacementRunId }} and start a new targeted repair? Committed context and run history will be retained. The new run will identify and import missing source games.</p>
                        <button v-if="healthLayer === 'stored' && (!hasDataGaps || primaryIssues.length) && (!diagnoses.length || issueAction !== 'repair' || runActive || (pregame?.issues ?? []).some(issue => !issue.source_code))" type="button" :disabled="busy || !canRepairIssue" class="block w-full rounded-lg bg-sky-600 p-3 text-sm disabled:opacity-40" @click="pilotAction(issueAction)">{{ busy ? 'Submitting…' : issueActionLabel }}</button>
                        <button v-if="confirmation === 'replace'" type="button" :disabled="busy" class="block w-full rounded border border-slate-700 p-2 text-xs text-slate-300 disabled:opacity-40" @click="confirmation = null; replacementRunId = null">Cancel replacement</button>
                    </section>
                    <section v-if="panel === 'maintenance'" class="space-y-4 text-sm"><p class="text-xs text-slate-400">Legacy maintenance operates on the Sep2026 base source. Shared coverage also includes supplemental SAT v2 facts; manage those through their own source actions.</p><p v-if="confirmation" class="rounded border border-amber-500/30 p-3 text-xs text-amber-200">{{ confirmation === 'stop' ? 'Stop unfinished work while preserving committed context?' : 'Recalculate all Sep2026 source context?' }}</p><button type="button" :disabled="busy || !canUpdate" class="block w-full rounded border border-slate-700 p-3 text-sm disabled:opacity-40" @click="pilotAction('update')">Update Sep2026’s latest maintained season</button><button type="button" :disabled="busy || !run?.retryable" class="block w-full rounded border border-slate-700 p-3 text-sm disabled:opacity-40" @click="pilotAction('resume')">Retry unfinished</button><button v-if="confirmation === 'stop'" type="button" :disabled="busy" class="block w-full rounded border border-red-600/50 p-3 text-red-300 disabled:opacity-40" @click="pilotAction('stop')">Confirm stop</button><button v-else type="button" :disabled="busy || !canUpdate" class="block w-full rounded border border-amber-600/40 p-3 text-amber-200 disabled:opacity-40" @click="pilotAction('build')">{{ confirmation === 'build' ? 'Confirm full rebuild' : 'Rebuild Sep2026 source history' }}</button></section>
                    <section v-if="panel === 'definitions'" class="space-y-5"><article v-for="[name,description] in definitions" :key="name"><h3 class="text-sm font-medium">{{ name }}</h3><p class="mt-2 text-xs leading-relaxed text-slate-400">{{ description }}</p></article></section>
                    <section v-if="panel === 'history'" class="space-y-3"><p v-if="!pregame?.history?.length" class="text-sm text-slate-400">No Sep2026 maintenance runs yet.</p><article v-for="item in pregame?.history ?? []" :key="item.id" class="rounded-lg border border-slate-700 p-3 text-xs"><div class="flex justify-between"><strong>Run #{{ item.id }}</strong><span :class="tone(item.status)" class="rounded-full px-2">{{ label(item.status) }}</span></div><p class="mt-2 text-slate-400">{{ item.completed }} / {{ item.total }} games · {{ item.excluded }} excluded · {{ item.failed }} failed</p><p class="mt-1 text-[10px] text-slate-500">{{ time(item.updated_at) }}</p><p v-if="item.error" class="mt-2 text-red-300">{{ item.error }}</p></article></section>
                    <section v-if="panel === 'inspector'" class="space-y-4">
                        <label class="flex items-center gap-2 text-xs text-slate-400">Metric
                            <select v-model="inspector.metric" aria-label="Context metric" class="min-w-0 rounded-lg border-slate-700 bg-[#10151b] text-xs">
                                <option value="">All metrics</option><option value="sog">SOG total</option><option value="sog_per_game">SOG / game</option><option value="sog_per_60">SOG / 60 minutes</option><option value="trends">Player trends (optional)</option>
                            </select>
                        </label>
                        <form class="flex gap-2" @submit.prevent="inspect"><input v-model="inspector.game_id" type="number" min="1" required aria-label="NHL game ID" placeholder="NHL game ID" class="min-w-0 flex-1 rounded-lg border-slate-700 bg-[#10151b] text-xs" /><select v-model="inspector.entity" aria-label="Context entity" class="rounded-lg border-slate-700 bg-[#10151b] text-xs"><option value="team">Teams</option><option value="player">Players</option></select><button type="submit" :disabled="busy || !pilot" class="rounded-lg bg-sky-600 px-3 text-xs disabled:opacity-40">{{ busy ? 'Reading…' : 'Inspect' }}</button></form><template v-if="inspectResult?.player_trends">
                            <p class="text-xs text-slate-400">Optional player trends · {{ inspectResult.player_trends.cutoff ?? 'Not assessed' }}. Prediction inputs are unchanged.</p>
                            <p v-if="!inspectResult.player_trends.available" class="text-xs text-amber-200">{{ inspectResult.player_trends.reason }}</p>
                            <article v-for="player in inspectResult.player_trends.players" :key="player.id" data-inspected-trend class="rounded border border-slate-700 p-2 text-[10px]">
                                <h3 class="font-semibold text-slate-100">{{ player.name }} · {{ player.player_id }} · {{ label(player.status) }}</h3>
                                <p v-if="player.payload?.baseline" class="mt-1 text-slate-400">Team game {{ player.payload.team_game_number }} · Q{{ player.payload.baseline.quarter }} · Historical weight {{ player.payload.baseline.historical_weight }} · Current season through team GP {{ player.payload.baseline.season_through_gp }}</p>
                                <p v-if="player.error" class="mt-1 text-amber-200">{{ player.error }}</p><p v-if="Object.keys(player.payload ?? {}).length && !['complete', 'partial'].includes(player.status)" class="mt-1 text-amber-200">Previous saved result · replacement is not complete.</p>
                                <p v-if="player.status === 'partial'" class="mt-1 text-amber-200">Some source checks or metric inputs are unavailable. Values below remain explicitly unconfirmed where their family lacks proof.</p>
                                <p v-if="player.payload?.proof" class="mt-1 text-slate-400">Source confirmed: usage {{ player.payload.proof.usage ? 'Yes' : 'No' }} · shots {{ player.payload.proof.shots ? 'Yes' : 'No' }} · deployment {{ player.payload.proof.deployment ? 'Yes' : 'No' }}</p>
                                <div v-if="player.payload?.source_issues?.length" class="mt-1"><button v-for="issue in player.payload.source_issues" :key="`${issue.game_id}:${issue.dataset}`" type="button" class="mr-2 block text-left text-amber-200 underline focus-visible:ring-2 focus-visible:ring-sky-300" @click="openTierTwo(issue.dataset ?? '', issue.game_id)">Game {{ issue.game_id }} · {{ issue.dataset ?? 'Source verification' }} · {{ label(issue.reason) }} →</button></div>
                                <section v-if="player.payload?.findings_version" data-player-trend-findings class="mt-2 border-t border-slate-700 pt-2">
                                    <h4 class="text-sky-300">Player findings</h4>
                                    <p class="text-slate-500">Measured changes against the selected baseline; no prediction or significance rating.</p>
                                    <div v-for="(findings, family) in player.payload.findings" :key="family" class="mt-1">
                                        <p v-if="findings.length" class="text-slate-400">{{ label(family) }}</p>
                                        <ul v-if="findings.length" class="divide-y divide-slate-800">
                                            <li v-for="finding in findings" :key="finding.key" data-player-trend-finding class="py-1">
                                                <p class="text-slate-200">Last {{ finding.evidence.window.replace('last_', '') }} team games · {{ finding.text }}</p>
                                                <p v-if="finding.evidence.metric" class="text-slate-500">{{ trendFindingSample(player.payload, finding) }}</p>
                                                <p v-else class="text-slate-500">{{ finding.evidence.strength }} · Played partners, shared time and baseline groups are listed below.</p>
                                            </li>
                                        </ul>
                                    </div>
                                    <p v-if="!Object.values(player.payload.findings ?? {}).some(values => values.length)" class="text-slate-400">No confirmed comparisons available for findings. Inspect samples and source checks below.</p>
                                </section>
                                <p v-else-if="player.payload" class="mt-2 text-slate-400">Findings not prepared yet. Preparing this game’s trends adds descriptions to saved values.</p>
                                <div class="mt-2 overflow-x-auto"><table class="w-full whitespace-nowrap text-left"><thead class="text-slate-500"><tr><th class="p-1">Metric / period</th><th class="p-1">Recent</th><th class="p-1">Baseline</th><th class="p-1">Change</th><th class="p-1">GP / minutes</th></tr></thead><tbody><tr v-for="value in player.payload?.comparisons ?? []" :key="`${value.window}:${value.metric}`" class="border-t border-slate-800"><td class="p-1">{{ value.metric }} · {{ value.window }}<span class="block text-[9px] text-slate-500">{{ value.unit }}</span></td><td class="p-1">{{ value.recent ?? '—' }}</td><td class="p-1">{{ value.baseline ?? '—' }}</td><td class="p-1">{{ value.signed_change ?? '—' }}<span class="block text-slate-500">{{ value.percentage_point_change != null ? `${value.percentage_point_change} pp` : value.percentage_change != null ? `${value.percentage_change}%` : 'Relative change unavailable' }}</span></td><td class="p-1">{{ value.sample.games }} / {{ (value.sample.toi_seconds / 60).toFixed(1) }}<span v-if="value.sample.missing_games" class="block text-amber-200">{{ value.sample.missing_games }} missing inputs</span></td></tr></tbody></table></div>
                                <section v-if="player.payload?.deployment" class="mt-2"><h4 class="text-sky-300">Played linemates and units · no strength rating</h4><div v-for="(period, window) in player.payload.deployment.recent" :key="window" class="mt-2"><p class="font-semibold">{{ window }}</p><p v-for="(partners, strength) in period.partners" :key="strength" class="mt-1 text-slate-300">{{ strength }} · {{ partners.map(p => `${p.name || p.player_id}: ${(p.shared_seconds / 60).toFixed(1)}m`).join(' · ') }}</p><p v-for="(groups, strength) in period.most_used_groups" :key="`group:${strength}`" class="mt-1 text-slate-400">Most used {{ strength }} group · {{ groups[0]?.other_members?.map(p => p.name || p.player_id).join(', ') }} · {{ ((groups[0]?.shared_seconds ?? 0) / 60).toFixed(1) }}m</p><p v-for="(change, strength) in period.partner_changes" :key="`change:${strength}`" class="mt-1 text-sky-200">{{ strength }} partner changes: {{ change.available ? `New leading partners: ${change.new_leading_partners.map(p => p.name || p.player_id).join(', ') || 'none'}; previous leading partners: ${change.previous_leading_partners.map(p => p.name || p.player_id).join(', ') || 'none'}` : 'Reference unavailable' }}</p></div><div v-for="(period, label) in { historical: player.payload.deployment.historical, first_season_segment: player.payload.deployment.season }" :key="label" class="mt-2 text-slate-400"><p class="font-semibold">Baseline · {{ label }}</p><p v-for="(partners, strength) in period?.partners ?? {}" :key="strength">{{ strength }} · {{ partners.map(p => `${p.name || p.player_id}: ${(p.shared_seconds / 60).toFixed(1)}m`).join(' · ') }}</p></div></section>
                            </article>
                            <p v-if="!inspectResult.player_trends.players?.length" class="text-xs text-slate-400">No saved player trends for this game yet.</p>
                            <PlayerMilestones v-if="inspectResult.player_trends.milestones" :assessment="inspectResult.player_trends.milestones" :busy="busy" :fleet="fleetCurrent ? fleet : {}"
                                @repair="gameId => mutate('post', `${base}/pregame/trends/repair`, { game_id: gameId, version: 'player_milestones_v1' })"
                                @source="navigateFinding" />
                            <section v-if="inspectResult.player_trends.stories" data-pregame-stories class="space-y-2 border-t border-cyan-300/20 pt-2">
                                <h3 class="text-sm font-semibold text-cyan-200">Production, goalie form &amp; stories</h3>
                                <p class="text-[10px] text-slate-400">{{ inspectResult.player_trends.stories.cutoff ?? 'Not prepared' }} · Saved descriptive facts. Missing evidence remains unavailable.</p>
                                <article v-for="player in inspectResult.player_trends.stories.players" :key="player.id" data-story-player class="rounded border border-slate-700 p-2 text-[10px]">
                                    <h4 class="font-semibold text-slate-100">{{ player.name }} · {{ player.player_id }} · {{ label(player.status) }}</h4>
                                    <p v-if="player.error" class="text-amber-200">{{ player.error }}</p>
                                    <p v-if="player.payload?.version && !['complete', 'partial'].includes(player.status)" class="text-amber-200">Previous saved stories · replacement is not complete.</p>
                                    <p v-for="issue in player.payload?.source_issues ?? []" :key="`${issue.tier}:${issue.dataset}:${issue.game_id}`">
                                        <button type="button" class="text-left text-amber-200 underline focus-visible:ring-2 focus-visible:ring-sky-300" @click="issue.tier === 1 ? openTierOne(issue.dataset, issue.game_id) : openTierTwo(issue.dataset, issue.game_id)">Game {{ issue.game_id }} · {{ label(issue.dataset) }} · {{ label(issue.reason) }} →</button>
                                    </p>
                                    <section v-for="(category, name) in player.payload?.categories ?? {}" :key="name" class="border-t border-slate-800 py-1">
                                        <button type="button" :aria-expanded="!!storyCategoriesOpen[`${player.id}:${name}`]" :aria-controls="`story-${player.id}-${name}`" class="flex w-full items-center gap-1 text-left text-sky-200 focus-visible:ring-2 focus-visible:ring-sky-300" @click="storyCategoriesOpen[`${player.id}:${name}`] = !storyCategoriesOpen[`${player.id}:${name}`]"><svg aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" class="size-3 shrink-0 transition-transform duration-300 ease-out motion-reduce:transition-none" :class="storyCategoriesOpen[`${player.id}:${name}`] ? 'rotate-180' : ''"><path d="m4 6 4 4 4-4" /></svg>{{ label(name) }} · {{ category.confirmed ? 'Assessed' : 'Unconfirmed' }}<span v-if="category.reason" class="text-slate-400"> · {{ label(category.reason) }}</span></button>
                                        <div :id="`story-${player.id}-${name}`" :inert="!storyCategoriesOpen[`${player.id}:${name}`]" :aria-hidden="!storyCategoriesOpen[`${player.id}:${name}`]" class="grid transition-[grid-template-rows,opacity] duration-300 ease-out motion-reduce:transition-none" :class="storyCategoriesOpen[`${player.id}:${name}`] ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0'"><div class="min-h-0 overflow-hidden">
                                        <div v-if="category.comparisons?.length" class="overflow-x-auto"><table class="w-full whitespace-nowrap text-left"><thead class="text-slate-500"><tr><th class="p-1">Metric / window</th><th class="p-1">Recent</th><th class="p-1">Baseline</th><th class="p-1">Change</th><th class="p-1">GP</th></tr></thead><tbody><tr v-for="value in category.comparisons" :key="`${value.window}:${value.metric}`" class="border-t border-slate-800"><td class="p-1">{{ value.metric }} · {{ value.window }}<span class="block text-slate-500">{{ value.unit }}</span></td><td class="p-1">{{ value.recent ?? '—' }}</td><td class="p-1">{{ value.baseline ?? '—' }}</td><td class="p-1">{{ value.signed_change ?? '—' }}</td><td class="p-1">{{ value.sample.games }}<span v-if="value.reason" class="block text-amber-200">{{ label(value.reason) }}</span></td></tr></tbody></table></div>
                                        <template v-if="name === 'shot_volume'"><p v-for="(window, key) in category.windows" :key="key" class="py-0.5">{{ key.toUpperCase() }} · {{ window.sog ?? '—' }} SOG / {{ window.games ?? '—' }} GP · {{ window.sog_per_game ?? '—' }} SOG/GP <span v-if="window.reason" class="text-amber-200">· {{ label(window.reason) }}</span></p></template>
                                        <template v-if="name === 'streaks'"><p v-for="(run, key) in category.runs" :key="key" class="py-0.5">{{ label(key) }} · {{ run.qualifies ? `${run.length_at_least}+ straight` : run.reason ? label(run.reason) : 'Does not qualify' }}<span class="block text-slate-500">{{ run.evidence.map(e => `Game ${e.game_id}: ${e.value ?? e.scorer_player_id ?? '—'}`).join(' · ') }}</span></p></template>
                                        <template v-if="name === 'availability'"><p>{{ label(category.selection) }} · {{ label(category.evidence_state) }}</p><p>Role: {{ category.old_role?.line_key ?? 'Unknown' }} → {{ category.new_role?.line_key ?? 'Unknown' }} · PP {{ category.old_role?.power_play_unit ?? '—' }} → {{ category.new_role?.power_play_unit ?? '—' }}</p><p>Injury return: {{ label(category.return_status) }}</p><p v-if="category.displaced_player_ids?.length">Displaced NHL IDs: {{ category.displaced_player_ids.join(', ') }}</p><p v-if="category.trade">Trade: {{ category.trade.from_team }} → {{ category.trade.to_team }} · {{ category.trade.transaction_date }}</p></template>
                                        <template v-if="name === 'calendar'"><p>Birthday: {{ category.birthday == null ? 'Unknown' : category.birthday ? `Today · age ${category.birthday_age}` : 'No' }}</p><p>Hometown: {{ category.hometown ?? 'Unknown' }} · Birth country: {{ category.birth_country ?? 'Unknown' }}</p><p>Debut anniversary: {{ category.debut_anniversary == null ? 'Unknown' : category.debut_anniversary ? 'Today' : 'No' }}</p><p v-for="(reason, key) in category.unavailable" :key="key" class="text-slate-500">{{ label(key) }} · {{ label(reason) }}</p></template>
                                        <template v-if="name === 'special_teams'"><p>Last 3 · PP {{ category.recent.pp_goals }} / {{ category.recent.pp_opportunities }} ({{ category.recent.pp_pct ?? '—' }}%) · PK {{ category.recent.pk_pct ?? '—' }}% · {{ category.recent.sh_opportunities }} SH opportunities</p><p>Earlier season · {{ category.baseline.games }} GP · PP {{ category.baseline.pp_pct ?? '—' }}% · PK {{ category.baseline.pk_pct ?? '—' }}%</p><p>Hot PP: {{ category.hot_pp ? 'Yes' : 'No' }} · Cold PK: {{ category.cold_pk ? 'Yes' : 'No' }} · Penalty pressure: {{ category.penalty_pressure ? 'Yes' : 'No' }}</p></template>
                                        <div v-if="category.gsax" class="mt-1 text-slate-400"><p>GSAx · Model {{ category.gsax.model_id ?? '—' }} · {{ category.gsax.reason ? label(category.gsax.reason) : category.gsax.confirmed ? 'Confirmed' : 'Unconfirmed' }}</p><p v-for="value in category.gsax.comparisons" :key="value.window">{{ value.window }} · {{ value.recent ?? '—' }} vs {{ value.baseline ?? '—' }} GSAx/GP</p></div>
                                        </div></div>
                                    </section>
                                </article>
                                <p v-if="!inspectResult.player_trends.stories.players?.length" class="text-[10px] text-slate-400">No saved stories for this game. Prepare missing trends to queue this game only.</p>
                            </section>
                        </template><template v-else-if="inspectResult"><p class="text-xs text-slate-400">{{ inspectResult.contexts.length }} source snapshots · {{ inspectResult.source_models?.map(source => source.name).join(" + ") ?? "Sep2026" }} · {{ inspectResult.truncated ? 'First 200 metric rows' : `${inspectResult.metrics.length} metric rows` }}</p><p v-if="!inspectResult.contexts.length" class="text-xs text-amber-300">No matching current-version facts exist in the configured sources for this game.</p><div class="overflow-x-auto"><table class="w-full whitespace-nowrap text-left text-[10px]"><thead class="text-slate-500"><tr><th v-for="[key,title] in [['context','Entity'],['source_model_id','Source / cutoff'],['metric_key','Metric / unit'],['window_key','Window / strength'],['value','Value'],['league_average','League'],['signed_difference','Delta'],['percentage_difference','Delta %'],['league_rank','Rank'],['sample_games','Sample GP']]" :key="key" class="p-2"><button type="button" @click="orderMetric(key)">{{ title }} {{ metricSort === key ? metricDescending ? '↓' : '↑' : '' }}</button></th></tr></thead><tbody><tr v-for="metric in metricRows" :key="metric.id" class="border-t border-slate-800"><td class="p-2">{{ contextLabel(metric) }}</td><td class="p-2 text-slate-400">{{ metricSource(metric) }}<span class="block text-[9px]">{{ metric.source_cutoff_at ?? 'Cutoff unknown' }}</span></td><td class="p-2">{{ metric.metric_key }} / {{ metric.measure_key }}</td><td class="p-2">{{ metric.window_key }} / {{ metric.strength }}<span v-if="metric.window_season_ids" class="block text-[9px] text-slate-500">{{ metric.window_season_ids.join(", ") }}</span></td><td class="p-2">{{ metric.value ?? '—' }}</td><td class="p-2">{{ metric.league_average ?? '—' }}</td><td class="p-2">{{ metric.signed_difference ?? '—' }}</td><td class="p-2">{{ metric.percentage_difference == null ? '—' : `${Number(metric.percentage_difference).toFixed(2)}%` }}</td><td class="p-2">{{ metric.league_rank ?? '—' }} / {{ metric.rank_population ?? '—' }}</td><td class="p-2">{{ metric.sample_games ?? '—' }}</td></tr></tbody></table></div></template></section>
                </div>
            </DialogContent></Transition>
        </DialogPortal></DialogRoot>
    </main>
</template>
