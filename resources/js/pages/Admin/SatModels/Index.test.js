/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import Workspace from './Index.vue';

const mocks = vi.hoisted(() => ({ post: vi.fn(), put: vi.fn(), patch: vi.fn(), get: vi.fn(), reload: vi.fn(), navigate: vi.fn(), notify: vi.fn() }));
vi.mock('axios', () => ({ default: { post: mocks.post, put: mocks.put, patch: mocks.patch, get: mocks.get } }));
vi.mock('../SourceHealth.vue', () => ({ default: { props: ['initialSource', 'initialSeason', 'initialGameId', 'scopeSeasons', 'workspace'],
    emits: ['changed'], template: '<section data-tier-one-detail :data-source="initialSource" :data-season="initialSeason" :data-game="initialGameId" :data-workspace="workspace"><button @click="$emit(\'changed\')">Refresh ingestion summary</button></section>' } }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, Link: { props: ['href'], template: '<a :href="href"><slot /></a>' }, router: { reload: mocks.reload, get: mocks.navigate } }));
vi.mock('reka-ui', async () => {
    const { h } = await import('vue');
    const wrap = { setup: (_, { slots, attrs }) => () => h('div', attrs, slots.default?.()) };
    return { DialogRoot: { props: ['open'], setup: (props, { slots }) => () => props.open ? h('div', slots.default?.()) : null }, DialogPortal: wrap, DialogOverlay: wrap, DialogContent: wrap, DialogTitle: wrap, DialogDescription: wrap };
});
let app;
let host;
let props;
const base = '/admin/nhl-sat-models';
const gameRepair = (extra = {}) => ({ game_id: 2026020001, date: '2026-12-01', season: '20262027', matchup: 'TOR @ BOS',
    import_run_id: 40, status: 'running', imported: false, completed_stages: 3, total_stages: 9,
    requests: [{ fact_type: 'on_ice', player_id: 101, player_name: 'Test Skater', event_id: 388, reason: 'Missing PK exposure' }],
    checks: [], checked_at: null, error: null, ...extra });
const model = (extra = {}) => ({ id: 1, name: 'Sep2026', version: 'sat_v1', train: ['20242025'], test: '20252026', projection: '20252026', status: 'complete', notes: '', updated_at: '2026-11-26T15:00:00Z', training: { excluded_rate: .1, excluded: 10, total: 100 }, build: {}, outdated: [], pregame: null, automation: { enabled: false, settings_url: `${base}/1/context/auto-sync`, toggle_url: `${base}/1/context/auto-sync` }, actions: [{ group: 'Analysis', label: 'Build Pregame', url: `${base}/1/context/build`, data: {}, enabled: true, link: false }, { group: 'Predict', label: 'Run Season Games', url: `${base}/1/season-games`, data: {}, enabled: false, link: true, reason: 'Build profiles first.' }], ...extra });
const ingestion = (extra = {}) => ({ total: 100, assessed: 100, unassessed: 0, complete_games: 100, coverage_pct: 100,
    checked_at: '2026-12-02T10:00:00Z', sources: Object.fromEntries(['schedule','pbp','boxscore','shifts','players','arenas']
        .map(key => [key, { total: 100, assessed: 100, unassessed: 0, complete: 100, coverage_pct: 100, fail: 0, unchecked: 0 }])),
    seasons: [{ season: '20252026', total: 100, assessed: 100, sources: {} }], ...extra });
const pregame = (extra = {}) => ({ source: { id: 1, name: 'Sep2026', test: '20252026', train: ['20242025'] }, health: 'recorded', run: { id: 10, status: 'completed', completed: 20, total: 20, excluded: 0, failed: 0 }, issues: [], workers: [], worker_activity: { available: true, workers: [] }, coverage: [{ season: '20252026', games: 20, covered: 20 }], workstreams: [{ key: 'players', name: 'Player context', stage: 'context', state: 'completed', completed_days: 10, total_days: 10, active_claims: 0, snapshot_count: 500, description: 'Player form', note: 'Player, team, goalie, rankings and travel tasks share this context pool.' }], limits: { league: 4, context: 2 }, automation: model().automation, snapshots: { players: 500, teams: 40 }, history: [], workers_url: `${base}/pregame/workers`, inspector_url: `${base}/pregame/inspect`, ...extra });
const mount = (extra = {}) => {
    props = reactive({ models: [model()], pagination: [], statuses: ['complete', 'running'], filters: {}, seasonOptions: ['20242025'], pregame: pregame(), ...extra });
    if (props.pregame && !Object.prototype.hasOwnProperty.call(props.pregame, 'tier_one')) props.pregame.tier_one = ingestion();
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(Workspace, props) }); app.provide('notify', mocks.notify); app.mount(host);
};
const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await nextTick(); };
const button = text => [...host.querySelectorAll('button')].find(node => node.getAttribute('aria-label') === text || node.textContent.trim() === text);
const click = async text => { await nextTick(); button(text).click(); await settle(); };
const fill = async (selector, value) => { const input = host.querySelector(selector); input.value = value; input.dispatchEvent(new Event('input', { bubbles: true })); await nextTick(); };
const submit = async () => { host.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); };

beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-11-26T16:00:00Z')); vi.resetAllMocks();
    window.history.replaceState({}, '', base);
    Object.defineProperty(document, 'hidden', { configurable: true, value: false });
    mocks.post.mockResolvedValue({ data: { message: 'Queued.' } }); mocks.put.mockResolvedValue({ data: { message: 'Saved.' } });
    mocks.patch.mockResolvedValue({ data: { message: 'Enabled.', enabled: true } });
    mocks.get.mockResolvedValue({ data: { frequency_hours: 3, start_time: '06:30', include_update_pregame: true } });
    mocks.reload.mockImplementation(options => options.onFinish?.());
});
afterEach(() => { app?.unmount(); app = null; host?.remove(); vi.useRealTimers(); vi.unstubAllGlobals(); });

const fleetFixture = () => ({ available: true, capacity: 3, busy: 1, idle: 1, unknown: 1, paused: 0,
    observed_at: '2026-11-26T16:00:00Z', workers: [
        { id: 'queue:42', server: 'queue', pid: 42, queues: ['projections'], state: 'busy', tier: 3,
            task: 'Preparing repaired game values', game_id: 2022020120, game_date: '2022-10-27',
            started_at: '2026-11-26T15:55:00Z', work_progress: { label: '64 / 214 groups' } },
        { id: 'queue:43', server: 'queue', pid: 43, queues: ['games-processing'], state: 'idle', task: 'Waiting for work' },
    ], queues: [{ key: 'redis:projections', queues: ['projections'], capacity: 2, busy: 1, idle: 0,
        unknown: 1, paused: 0, ready: 4, delayed: 2, reserved: 20 }] });
async function mountFleet(extra = {}) {
    mount({ pregameActivity: { source_id: 1, worker_fleet: fleetFixture(), ...extra } });
    await click('Pregame');
    return () => host.querySelector('[data-worker-fleet]');
}

it('shows Horizon capacity separately from busy idle and unobserved workers', async () => {
    const panel = await mountFleet();
    expect(panel().querySelector('[data-fleet-capacity]').textContent).toBe('3');
    expect(panel().querySelector('[data-fleet-busy]').textContent).toBe('1');
    expect(panel().querySelector('[data-fleet-idle]').textContent).toBe('1');
    expect(panel().querySelector('[data-fleet-unknown]').textContent).toBe('1');
    expect(panel().textContent).toContain('not counted as idle');
});

it('shows each busy workers tier task game progress and elapsed time', async () => {
    const panel = await mountFleet();
    const worker = panel().querySelector('[data-fleet-worker]');
    expect(worker.textContent).toContain('queue / 42');
    expect(worker.textContent).toContain('Tier 3');
    expect(worker.textContent).toContain('Preparing repaired game values');
    expect(worker.textContent).toContain('2022020120');
    expect(worker.textContent).toContain('64 / 214 groups');
    expect(worker.textContent).toContain('5m 0s');
});

it('filters worker observations without requesting or changing queue work', async () => {
    const panel = await mountFleet();
    const before = mocks.get.mock.calls.length;
    const select = panel().querySelector('[aria-label="Filter workers"]');
    select.value = 'idle'; select.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
    expect(panel().querySelectorAll('[data-fleet-worker]')).toHaveLength(1);
    expect(panel().querySelector('[data-fleet-worker]').textContent).toContain('queue / 43');
    expect(mocks.get.mock.calls.length).toBe(before);
    expect(mocks.post).not.toHaveBeenCalled();
});

it('shows ready delayed and reserved jobs without treating reservations as busy workers', async () => {
    const panel = await mountFleet();
    expect(panel().querySelector('[data-fleet-queue]').textContent).toContain('4 ready · 2 delayed · 20 reserved');
    expect(panel().querySelector('[data-fleet-busy]').textContent).toBe('1');
});

it('makes paused supervisor capacity explicit instead of implying idle workers are available', async () => {
    const fleet = fleetFixture(); fleet.paused = 2;
    const panel = await mountFleet({ worker_fleet: fleet });
    expect(panel().textContent).toContain('2 workers belong to paused supervisors');
    expect(panel().textContent).toContain('idle does not mean available');
});

it('shows unobserved fleet metadata as unavailable instead of zero available workers', async () => {
    const panel = await mountFleet({ worker_fleet: { available: false, workers: [], queues: [] } });
    expect(panel().querySelector('[data-fleet-capacity]').textContent).toBe('—');
    expect(panel().querySelector('[data-fleet-idle]').textContent).toBe('—');
    expect(panel().querySelector('[data-fleet-unavailable]')).not.toBeNull();
});

it('retains the worker panel and rows during quiet process updates', async () => {
    const panel = await mountFleet();
    const element = panel(); const row = element.querySelector('[data-fleet-worker]');
    props.pregameActivity.worker_fleet.workers[0].work_progress.label = '96 / 214 groups';
    await nextTick();
    expect(panel()).toBe(element);
    expect(panel().querySelector('[data-fleet-worker]')).toBe(row);
    expect(row.textContent).toContain('96 / 214 groups');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('shows the exact pending prerequisite and zero allocation in the repair task sample', async () => {
    const panel = await mountFleet({ workstream_goals: { areas: [], repair_activity: { tasks: [
        { task_id: 70, area: 'league', game_date: '2022-10-27', state: 'pending', worker_limit: 1,
            prerequisite_task_ids: [9] },
        { task_id: 71, area: 'players', game_date: '2022-10-28', state: 'pending', worker_limit: 0 },
    ] } } });
    expect(panel().querySelectorAll('[data-fleet-waiting]')[0].textContent).toContain('Waiting for task #9');
    expect(panel().querySelectorAll('[data-fleet-waiting]')[1].textContent).toContain('Allocation is 0');
});

it('warns when worker observations and Horizon process counts are reconciling', async () => {
    const fleet = fleetFixture(); fleet.reconciling = true;
    const panel = await mountFleet({ worker_fleet: fleet });
    expect(panel().textContent).toContain('Capacity is not yet confirmed');
});

it('retains prior worker rows as last observed when telemetry becomes unavailable', async () => {
    const panel = await mountFleet();
    props.pregameActivity = { source_id: 1, worker_fleet: { available: false, workers: [], queues: [] } };
    await nextTick(); await settle();
    expect(panel().querySelector('[data-fleet-capacity]').textContent).toBe('—');
    expect(panel().querySelector('[data-fleet-worker]').textContent).toContain('Last observed');
    expect(panel().querySelector('[data-fleet-worker]').textContent).toContain('queue / 42');
});

it('does not attach another workspace sources worker snapshot to this panel', async () => {
    const panel = await mountFleet();
    const otherFleet = fleetFixture(); otherFleet.workers[0].server = 'other-source-worker';
    props.pregameActivity = { source_id: 999, worker_fleet: otherFleet };
    await nextTick(); await settle();
    expect(panel().querySelector('[data-fleet-capacity]').textContent).toBe('—');
    expect(panel().textContent).not.toContain('other-source-worker');
});

it('shows structured model information without legacy row HTML', () => {
    mount(); expect(host.querySelector('[data-model-id="1"]').textContent).toContain('Sep2026');
    expect(host.querySelector('[data-admin-sat-models]')).toBeNull();
});
it('keeps the compact HQ header separate from shared navigation', () => {
    mount(); expect(host.querySelector('h1').textContent).toBe('SAT Models Mission Control');
    expect(host.querySelector('[aria-label="SAT workspace"]')).not.toBeNull();
});
it('opens Pregame as a peer tab and retains its URL state', async () => {
    mount(); await click('Pregame'); expect(window.location.search).toBe('?tab=pregame');
    expect(button('Pregame').getAttribute('aria-current')).toBe('page');
});
it('restores the selected Pregame tab after navigation', () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`); mount();
    expect(button('Pregame').getAttribute('aria-current')).toBe('page');
});
it('shows initial loading without declaring the pilot missing', () => {
    mount({ pregame: null }); expect(host.textContent).toContain('Loading pregame health…');
    expect(host.textContent).not.toContain('Source unavailable');
});
it('identifies historical pilot data instead of production readiness', () => {
    mount(); expect(host.textContent).toContain('Shared Pregame facts · all source seasons');
    expect(host.textContent).toContain('Source records retain their original ownership; prediction pathways are unchanged.');
});
it('does not label complete team snapshots as full player readiness', () => {
    mount(); expect(host.textContent).toContain('Counts do not certify every player or metric.');
});
it('keeps idle processing distinct from usable data', () => {
    mount(); expect(host.textContent).toContain('Coverage recorded');
    expect(host.textContent).toContain('Saved data can remain usable while processing is idle.');
});
it('discloses a workstream with an accessible animated caret', async () => {
    mount(); const control = host.querySelector('[aria-label="Expand Pregame context"]'); control.click(); await nextTick();
    expect(control.getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('#workstream-context').className).toContain('grid-rows-[1fr]');
});
it('collapses a workstream without unmounting its details', async () => {
    mount(); const control = host.querySelector('[aria-label="Expand Pregame context"]'); control.click(); await nextTick(); control.click(); await nextTick();
    expect(control.getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('#workstream-context').textContent).toContain('Player, team, goalie, rankings and travel tasks share this context pool.');
});
it('opens model actions in a Vue-owned panel', async () => {
    mount(); host.querySelector('[aria-label="Actions for Sep2026"]').click(); await nextTick();
    expect(button('Build Pregame')).toBeDefined(); expect(button('Run Season Games').disabled).toBe(true);
});
it('requires confirmation before a broad model rebuild', async () => {
    mount(); host.querySelector('[aria-label="Actions for Sep2026"]').click(); await click('Build Pregame');
    expect(mocks.post).not.toHaveBeenCalled(); expect(host.textContent).toContain('Press the same action again to confirm.');
});
it('submits a confirmed action as JSON with the workspace contract header', async () => {
    mount(); host.querySelector('[aria-label="Actions for Sep2026"]').click(); await click('Build Pregame'); await click('Build Pregame');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/1/context/build`, {}, expect.objectContaining({ headers: { 'X-DIQ-SAT-Workspace': '1' } }));
});
it('preserves failed submissions and reports the scoped error', async () => {
    mocks.post.mockRejectedValue({ response: { data: { message: 'Build already active.' } } });
    mount(); await click('Repair Sep2026 source'); expect(button('Repair Sep2026 source').disabled).toBe(false);
    expect(mocks.notify).toHaveBeenCalledWith(expect.objectContaining({ type: 'error', message: 'Build already active.' }));
});
it('filters models without requesting another page', async () => {
    mount({ models: [model(), model({ id: 2, name: 'Production' })] }); await fill('[aria-label="Search models"]', 'Sep');
    expect(host.querySelectorAll('[data-model-id]').length).toBe(1); expect(mocks.navigate).not.toHaveBeenCalled();
});
it('submits the status filter through the existing route', async () => {
    mount(); const field = host.querySelector('[aria-label="Model status"]'); field.value = 'running'; field.dispatchEvent(new Event('change', { bubbles: true }));
    expect(mocks.navigate).toHaveBeenCalledWith(base, expect.objectContaining({ status: 'running' }), expect.any(Object));
});
it('shows an actionable empty model state', () => {
    mount({ models: [] }); expect(host.textContent).toContain('No SAT models yet'); expect(button('Create Model')).toBeDefined();
});
it('loads automation settings into a local form', async () => {
    mount(); host.querySelector('[aria-label="Automation settings for Sep2026"]').click(); await settle();
    expect(host.querySelector('input[type="time"]').value).toBe('06:30');
    expect(host.querySelector('input[type="number"]').value).toBe('3');
});
it('always displays automation start time for subdaily intervals', async () => {
    mount(); host.querySelector('[aria-label="Automation settings for Sep2026"]').click(); await settle();
    expect(host.querySelector('input[type="time"]')).not.toBeNull();
});
it('shows a toast when automation is toggled', async () => {
    mount(); host.querySelector('[aria-label="Toggle automatic pregame updates for Sep2026"]').click(); await settle();
    expect(mocks.patch).toHaveBeenCalledWith(`${base}/1/context/auto-sync`, { enabled: true }, expect.any(Object));
    expect(mocks.notify).toHaveBeenCalledWith({ type: 'success', message: 'Enabled.' });
});
it('keeps separate actual league and context allocation fields', async () => {
    mount(); await click('Manage allocation →'); expect(host.querySelectorAll('input[type="number"]').length).toBe(2);
    expect(host.textContent).toContain('This does not add Horizon workers.');
});
it('saves pilot allocation through the scoped endpoint', async () => {
    mount(); await click('Manage allocation →'); await submit();
    expect(mocks.put).toHaveBeenCalledWith(`${base}/pregame/workers`, { league: 4, context: 2 }, expect.any(Object));
});
it('uses the pilot even when it is absent from the current model page', async () => {
    mount({ models: [model({ id: 2, name: 'Production' })] }); await click('Settings ⚙');
    expect(mocks.get).toHaveBeenCalledWith(`${base}/1/context/auto-sync`, expect.any(Object));
});
it('disables pilot operations when the source is unavailable', () => {
    mount({ pregame: pregame({ source: null, health: 'unavailable' }) }); expect(button('Repair Sep2026 source').disabled).toBe(true);
});
it('retains visible progress after a quiet poll', async () => {
    mount({ models: [model({ status: 'running' })] }); await vi.advanceTimersByTimeAsync(5000);
    expect(mocks.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['models', 'pagination', 'headerSummary'], preserveState: true, preserveScroll: true, showProgress: false }));
    expect(host.querySelector('[data-model-id="1"]')).not.toBeNull();
});
it('does not poll hidden browser tabs', async () => {
    Object.defineProperty(document, 'hidden', { configurable: true, value: true }); mount(); await vi.advanceTimersByTimeAsync(30000);
    expect(mocks.reload).not.toHaveBeenCalled();
});
it('stops progress timers on unmount', async () => {
    mount(); app.unmount(); app = null; await vi.advanceTimersByTimeAsync(60000); expect(mocks.reload).not.toHaveBeenCalled();
});
it('preserves the open worker panel during incoming prop updates', async () => {
    mount(); await click('Manage allocation →'); await fill('input[type="number"]', '7'); props.pregame = pregame({ health: 'attention' }); await nextTick();
    expect(host.querySelector('input[type="number"]').value).toBe('7');
});
it('opens the context inspector without starting any jobs', async () => {
    mount(); await click('Context inspector'); expect(host.querySelector('[aria-label="NHL game ID"]')).not.toBeNull(); expect(mocks.post).not.toHaveBeenCalled();
});

it('reports a malformed inspector response without rendering missing arrays', async () => {
    mount(); await click('Context inspector');
    await fill('[aria-label="NHL game ID"]', '2025020020');
    mocks.get.mockResolvedValueOnce({ data: { unexpected: true } });
    await submit();
    expect(host.querySelector('[role="alert"]').textContent).toContain('Unable to inspect saved context.');
    expect(host.querySelector('[aria-label="NHL game ID"]')).not.toBeNull();
});

it('filters saved SOG rates before the bounded inspector read', async () => {
    mount(); await click('Context inspector');
    await fill('[aria-label="NHL game ID"]', '2025020020');
    const metric = host.querySelector('[aria-label="Context metric"]');
    metric.value = 'sog_per_game'; metric.dispatchEvent(new Event('change', { bubbles: true }));
    const entity = host.querySelector('[aria-label="Context entity"]');
    entity.value = 'player'; entity.dispatchEvent(new Event('change', { bubbles: true }));
    await nextTick();
    mocks.get.mockResolvedValueOnce({ data: { contexts: [], metrics: [], source_models: [], truncated: false } });
    await submit();
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/inspect`, expect.objectContaining({
        params: { game_id: 2025020020, entity: 'player', metric: 'sog_per_game' },
    }));
    expect(mocks.post).not.toHaveBeenCalled();
});

it('keeps the unfiltered inspector request compatible when all metrics are selected', async () => {
    mount(); await click('Context inspector');
    await fill('[aria-label="NHL game ID"]', '2025020020');
    expect(host.querySelector('[aria-label="Context metric"]').value).toBe('');
    mocks.get.mockResolvedValueOnce({ data: { contexts: [], metrics: [], source_models: [], truncated: false } });
    await submit();
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/inspect`, expect.objectContaining({
        params: { game_id: 2025020020, entity: 'team' },
    }));
});
it('renders backend errors as text rather than executable markup', async () => {
    mount({ pregame: pregame({ issues: [{ title: 'Error', detail: '<script>bad()</script>' }] }) });
    expect(host.querySelector('script')).toBeNull(); expect(host.textContent).toContain('<script>bad()</script>');
});


it('uses the reference white and gold italic title treatment', () => {
    mount(); const title = host.querySelector('h1');
    expect(title.className).toContain('italic');
    expect(title.querySelector('span').textContent).toBe('Control');
    expect(title.querySelector('span').className).toContain('text-[#f7c548]');
});

it('shows all five reference header cards with unavailable metrics left blank', () => {
    mount({ headerSummary: { total: 12, research: 8, production: 4 } });
    const hero = host.querySelector('[data-sat-hq-hero]');
    expect(hero.querySelectorAll('strong').length).toBe(5);
    expect(hero.textContent).toContain('Best Test Corr.');
    expect(hero.textContent).toContain('Avg. Lift');
    expect(hero.textContent).not.toContain('83.2%');
});

it('retains the reference tab order with Models first and Pregame as one peer', () => {
    mount(); const nav = host.querySelector('[aria-label="SAT workspace"]');
    expect([...nav.querySelectorAll('a,button')].map(item => item.textContent.trim())).toEqual([
        'Models', 'Research', 'Discovery', 'Evaluations', 'Projections', 'Pregame', 'Predictions', 'Production',
    ]);
    expect(nav.querySelector('[aria-current="page"]').textContent.trim()).toBe('Models');
});

it('uses the actual extracted rink artwork without adding another application header', () => {
    mount(); expect(host.querySelector('[data-sat-hq-hero] img').getAttribute('src')).toBe('/images/sat-models-rink.png');
    expect(host.querySelector('[aria-label="Primary navigation"]')).toBeNull();
});


it('opens all recorded issues from the Overall Health badge', async () => {
    const issues = [1, 2, 3, 4].map(id => ({ title: `Issue ${id}`, detail: `Saved cause ${id}` }));
    mount({ pregame: pregame({ health: 'attention', issues }) });
    expect(host.textContent).not.toContain('Saved cause 4');
    host.querySelector('[aria-label="View pregame health issues"]').click(); await nextTick();
    const panel = host.querySelector('#sat-pregame-issues-panel');
    expect(panel.textContent).toContain('Saved cause 4');
    expect(panel.textContent).not.toContain('Update Sep2026’s latest maintained season');
    expect(panel.querySelectorAll('button')).toHaveLength(2);
});

it('opens the same issue panel from the Outstanding count without processing work', async () => {
    mount({ pregame: pregame({ health: 'attention', issues: [{ title: 'Missing sources', detail: 'Two games lack context.' }] }) });
    host.querySelector('[aria-label="View 1 outstanding pregame issues"]').click(); await nextTick();
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('Two games lack context.');
    expect(mocks.post).not.toHaveBeenCalled(); expect(mocks.put).not.toHaveBeenCalled();
    expect(mocks.patch).not.toHaveBeenCalled(); expect(mocks.get).not.toHaveBeenCalled();
});

it('provides a visible native-button View issues affordance with dialog state', async () => {
    mount(); const trigger = button('View issues →');
    expect(trigger.tagName).toBe('BUTTON'); expect(trigger.type).toBe('button');
    expect(trigger.getAttribute('aria-haspopup')).toBe('dialog');
    expect(trigger.getAttribute('aria-expanded')).toBe('false');
    trigger.click(); await nextTick();
    expect(trigger.getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector(`#${trigger.getAttribute('aria-controls')}`)).not.toBeNull();
});

it('allows issue inspection when the pilot is unavailable while repair remains disabled', async () => {
    mount({ pregame: pregame({ source: null, health: 'unavailable', run: null,
        issues: [{ title: 'Sep2026 source unavailable', detail: 'No unambiguous historical pilot exists.' }] }) });
    await click('View issues →');
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('No unambiguous historical pilot exists.');
    expect(button('Repair Sep2026 source').disabled).toBe(true);
    expect(button('Rebuild Sep2026 source history')).toBeUndefined();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('shows an explicit empty issue state when current health has no tracked problems', async () => {
    mount(); await click('View issues →');
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('No tracked pregame issues.');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('restores closed issue-trigger state without removing the health summary', async () => {
    mount(); await click('View issues →');
    host.querySelector('[aria-label="Close panel"]').click(); await nextTick();
    expect(host.querySelector('#sat-pregame-issues-panel')).toBeNull();
    expect(button('View issues →').getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('[data-pregame-health-strip]')).not.toBeNull();
});

const execution = (extra = {}) => ({ job_id: 'job-1', run_id: 10, task: 'Calculating league averages',
    job: 'CalculateNhlPregameLeagueBatchJob', game_date: '2025-10-10', game_id: null,
    server: 'queue-one', pid: 42, queue: 'projections', attempt: 1,
    started_at: '2026-11-26T15:58:30Z', deadline_at: '2026-11-26T16:03:00Z', state: 'running', ...extra });
const activity = (workers = []) => ({ available: true, workers, truncated: false, observed_at: '2026-11-26T16:00:00Z' });

it('shows rebuilt progress separately from assessed blocked failed and unfinished work', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'running', total: 100, processed: 40, progress_pct: 40,
        completed: 30, excluded: 5, failed: 5 } }) });
    const progress = host.querySelector('[aria-label="Current pregame update"]');
    expect(progress.textContent).toContain('30% rebuilt');
    expect(progress.textContent).toContain('30 / 100 games rebuilt');
    expect(progress.textContent).toContain('40% assessed'); expect(progress.textContent).toContain('5 blocked');
    expect(progress.textContent).toContain('60 unfinished');
    expect(progress.textContent).toContain('5 failed');
    expect(progress.querySelector('progress')).toBeNull();
});

it('does not manufacture a percentage before game selection is known', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'queued', total: 0, processed: 0, progress_pct: null } }) });
    expect(host.querySelector('[data-update-percent]').textContent).toBe('Selecting games…');
    expect(host.querySelector('[aria-label="Current update processed games"]')).toBeNull();
});

it('shows independent league and context stage progress rather than averaging them', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'running', total: 10, processed: 0, progress_pct: 0,
        stages: { total: 4, league: 1, context: 0 } } }) });
    expect(host.querySelector('[aria-label="League averages stage progress"]').value).toBe(25);
    expect(host.querySelector('[aria-label="Pregame context stage progress"]').value).toBe(0);
    expect(host.querySelector('[data-update-percent]').textContent).toBe('0% processed');
});

it('shows actual worker identity task date queue and elapsed time', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    const worker = host.querySelector('[data-pregame-execution]');
    expect(worker.textContent).toContain('queue-one'); expect(worker.textContent).toContain('PID 42');
    expect(worker.textContent).toContain('Calculating league averages');
    expect(worker.textContent).toContain('projections'); expect(worker.textContent).toContain('2025-10-10');
    expect(worker.textContent).toContain('1m 30s');
});

it('keeps claimed dates distinct from observed executing workers', () => {
    mount({ pregame: pregame({ workers: [{ key: '1-context', stage: 'context', date: '2025-10-10', state: 'claimed' }],
        worker_activity: activity([]) }) });
    const workers = host.querySelector('[aria-label="Pregame worker activity"]');
    expect(workers.textContent).toContain('0 workers executing');
    expect(host.querySelector('[aria-label="Queue claims"]').textContent).toContain('1 date claims');
});

it('removes finished execution rows on updates while retaining the fixed activity region', async () => {
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    const region = host.querySelector('[aria-label="Pregame worker activity"]');
    props.pregame = pregame({ worker_activity: activity([]) }); await nextTick();
    expect(host.querySelector('[aria-label="Pregame worker activity"]')).toBe(region);
    expect(region.querySelector('[data-pregame-execution]')).toBeNull();
    expect(region.querySelector('[data-workstream-list]').className).toContain('h-[360px]');
});

it('retains prior execution evidence as unknown when telemetry is unavailable', async () => {
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    props.pregame = pregame({ worker_activity: { available: false, workers: [] } }); await nextTick();
    expect(host.querySelector('[data-pregame-execution]').textContent).toContain('queue-one');
    expect(host.querySelector('[data-pregame-execution]').textContent).toContain('Unknown');
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('— workers executing');
});

it('clears retained telemetry when the selected source changes', async () => {
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    props.pregame = pregame({ source: { id: 99, name: 'Different source', test: '20252026' },
        worker_activity: { available: false, workers: [] } }); await nextTick();
    expect(host.querySelector('[data-pregame-execution]')).toBeNull();
});

it('does not count unconfirmed executions as running workers', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution({ state: 'unconfirmed' })]) }) });
    const workers = host.querySelector('[aria-label="Pregame worker activity"]');
    expect(workers.textContent).toContain('0 workers executing'); expect(workers.textContent).toContain('Unconfirmed');
});

it('continues quiet fast polling while execution telemetry reports ongoing work', async () => {
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    await vi.advanceTimersByTimeAsync(5000);
    expect(mocks.reload).toHaveBeenCalledWith(expect.objectContaining({ showProgress: false, preserveScroll: true, preserveState: true }));
});

it('uses the historical gap repair endpoint from the primary repair button', async () => {
    mount(); await click('Repair Sep2026 source');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, {}, expect.any(Object));
    expect(mocks.post).not.toHaveBeenCalledWith(`${base}/1/context/update`, expect.anything(), expect.anything());
});

it('offers Train and Test repair separately from the Test-only update', async () => {
    mount(); await click('Maintenance options');
    expect(button('Rebuild Sep2026 source history')).toBeDefined();
    await click('Update Sep2026’s latest maintained season');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/1/context/update`, {}, expect.any(Object));
});

it('shows blocked game dates identifiers and specific missing-source reasons', async () => {
    mount({ pregame: pregame({ blocked_games: [{ nhl_game_id: 2022020001, game_date: '2022-10-10',
        last_error: 'Missing away player summaries (team 2)' }] }) });
    await click('View issues →');
    const sources = host.querySelector('[aria-label="Source blockers"]');
    expect(sources.textContent).toContain('2022-10-10'); expect(sources.textContent).toContain('2022020001');
    expect(sources.textContent).toContain('Missing away player summaries (team 2)');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('explains skipped source-blocked dates without claiming calculated data coverage', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'completed', total: 97, processed: 97,
        completed: 0, excluded: 97, failed: 0, progress_pct: 100, source_blocked_days: 60 } }) });
    expect(host.querySelector('[aria-label="Current pregame update"]').textContent)
        .toContain('60 days skipped because all selected games lack required sources');
    expect(host.querySelector('[aria-label="Current pregame update"]').textContent).toContain('0 / 97 games rebuilt');
});

it('labels bounded source blocker lists instead of suggesting all rows are displayed', async () => {
    mount({ pregame: pregame({ blocked_games: [{ nhl_game_id: 1, game_date: '2022-10-10', last_error: 'Missing source' }],
        blocked_games_truncated: true }) });
    await click('View issues →');
    expect(host.querySelector('[aria-label="Source blockers"]').textContent).toContain('Showing the first 100 blocked games');
});

it('disables historical gap repair while the pilot has active maintenance', async () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'running' } }) });
    expect(button('Repair Sep2026 source').disabled).toBe(true);
    await click('View issues →');
    expect(button('Repair in progress').disabled).toBe(true);
});

it('names the missing Train season beside health and confirms Test coverage', () => {
    mount({ pregame: pregame({ health: 'attention', coverage: [
        { season: '20222023', scope: 'Train', games: 1312, covered: 1215 },
        { season: '20252026', scope: 'Test', games: 1312, covered: 1312 },
    ] }) });
    const diagnosis = host.querySelector('[data-coverage-diagnosis]');
    expect(diagnosis.textContent).toContain('Season · 2022–23 — 97 games missing pregame context');
    expect(diagnosis.textContent).toContain('Season · 2025–26 — all 1,312 games covered');
    expect(button('Repair 97 missing Sep2026 games')).toBeDefined();
});

it('names a Test-only gap in the repair action', () => {
    mount({ pregame: pregame({ coverage: [{ season: '20252026', scope: 'Test', games: 100, covered: 90 }] }) });
    expect(button('Repair 10 missing Sep2026 games')).toBeDefined();
});

it('names both scopes when Train and Test have missing games', async () => {
    mount({ pregame: pregame({ coverage: [
        { season: '20222023', scope: 'Train', games: 100, covered: 95 },
        { season: '20252026', scope: 'Test', games: 100, covered: 90 },
    ] }) });
    await click('Repair 15 missing Sep2026 games');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, {}, expect.any(Object));
});

it('keeps covered seasons out of the issues drawer while showing the affected cause', async () => {
    mount({ pregame: pregame({ issues: [{ title: 'Season · 2022–23 — 97 games missing pregame context', detail: 'Missing source summaries.' }], coverage: [
        { season: '20222023', scope: 'Train', games: 1312, covered: 1215 },
        { season: '20232024', scope: 'Train', games: 1312, covered: 1312 },
        { season: '20252026', scope: 'Test', games: 1312, covered: 1312 },
    ] }) });
    await click('View issues →');
    const coverage = host.querySelector('#sat-pregame-issues-panel');
    expect(coverage.textContent).not.toContain('Season · 2023–24 — all 1,312 games covered');
    expect(coverage.textContent).toContain('Season · 2022–23 — 97 games missing pregame context');
    expect(coverage.textContent).not.toContain('Season · 2025–26 — all 1,312 games covered');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('updates gap labels quietly when refreshed coverage closes the Train gap', async () => {
    mount({ pregame: pregame({ coverage: [{ season: '20222023', scope: 'Train', games: 100, covered: 90 }] }) });
    const health = host.querySelector('[data-pregame-health-strip]');
    expect(button('Repair 10 missing Sep2026 games')).toBeDefined();
    props.pregame = pregame({ coverage: [{ season: '20222023', scope: 'Train', games: 100, covered: 100 }] });
    await nextTick();
    expect(button('Repair Sep2026 source')).toBeDefined();
    expect(host.querySelector('[data-pregame-health-strip]')).toBe(health);
    expect(host.textContent).not.toContain('10 games missing pregame context');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('counts an overlapping Train and Test season once in the repair label', () => {
    mount({ pregame: pregame({ coverage: [{ season: '20252026', scope: 'Train + Test', games: 100, covered: 99 }] }) });
    expect(button('Repair 1 missing Sep2026 game')).toBeDefined();
});

it('shows completed maintenance as idle pools without active progress bars', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'completed', stages: { total: 10, league: 10, context: 10 } } }) });
    const list = host.querySelector('[data-workstream-list]');
    expect(list.querySelectorAll('[data-workstream]')).toHaveLength(2);
    expect(list.querySelectorAll('progress')).toHaveLength(0);
    expect(list.textContent).toContain('Idle - no work running');
    expect(list.textContent).toContain('0 executing');
});

it('lists eight executing processes once each beneath their actual pools', () => {
    const workers = Array.from({ length: 8 }, (_, i) => execution({ job_id: `job-${i}`, pid: 100 + i,
        pool: i < 4 ? 'league' : 'context' }));
    mount({ pregame: pregame({ worker_activity: activity(workers) }) });
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('8 workers executing');
    expect(host.querySelector('[data-workstream="league"]').querySelectorAll('[data-pregame-execution]')).toHaveLength(4);
    expect(host.querySelector('[data-workstream="context"]').querySelectorAll('[data-pregame-execution]')).toHaveLength(4);
    expect(host.querySelectorAll('[data-pregame-execution]')).toHaveLength(8);
    expect(host.querySelector('[aria-label="Queue claims"]').textContent).toContain('Configured capacity: 6');
});

it('uses the latest observation per host and process for concurrent worker counts', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution(), execution({ job_id: 'new-job',
        started_at: '2026-11-26T15:59:00Z', task: 'Newer task' })]) }) });
    expect(host.querySelectorAll('[data-pregame-execution]')).toHaveLength(1);
    expect(host.querySelector('[data-pregame-execution]').textContent).toContain('Newer task');
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('1 worker executing');
});

it('shows measured progress inside the worker row', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution({ pool: 'context', work_progress: {
        label: '3 / 5 games processed on this date', percent: 60,
    } })]) }) });
    const worker = host.querySelector('[data-workstream="context"] [data-pregame-execution]');
    expect(worker.textContent).toContain('3 / 5 games processed on this date');
    expect(worker.querySelector('progress').value).toBe(60);
});

it('shows league checkpoint text without inventing percentage progress', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution({ work_progress: {
        label: '2 league populations completed · reading peer histories', percent: null,
    } })]) }) });
    const worker = host.querySelector('[data-pregame-execution]');
    expect(worker.textContent).toContain('2 league populations completed');
    expect(worker.querySelector('progress')).toBeNull();
});

it('shows queued work without pretending queued date claims are executing processes', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'running', stages: { total: 5, league: 0, context: 0 } },
        workers: [{ key: 'context-1', stage: 'context', state: 'claimed', date: '2025-10-10' }] }) });
    expect(host.querySelector('[data-workstream="context"]').textContent).toContain('Queued');
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('0 workers executing');
});

it('shows paused pools explicitly when no executions are observed', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'paused' } }) });
    expect(host.querySelector('[data-workstream="context"]').textContent).toContain('Paused');
});

it('shows source-blocked context as blocked after a maintenance attempt completes', () => {
    mount({ pregame: pregame({ run: { id: 10, status: 'completed', excluded: 97, source_blocked_days: 60 } }) });
    expect(host.querySelector('[data-workstream="context"]').textContent).toContain('Blocked - see View issues');
    expect(host.querySelector('[data-workstream="league"]').textContent).toContain('Blocked - see View issues');
});

it('keeps coordination workers visible without duplicating them under league or context', () => {
    mount({ pregame: pregame({ worker_activity: activity([execution({ job: 'PrepareNhlPregameContextRunJob',
        pool: 'coordination', task: 'Preparing game selection' })]) }) });
    expect(host.querySelector('[data-workstream="coordination"]').textContent).toContain('Preparing game selection');
    expect(host.querySelectorAll('[data-pregame-execution]')).toHaveLength(1);
});

it('presents one repair action and no maintenance menu inside View issues', async () => {
    mount({ pregame: pregame({ issues: [{ title: 'Missing Train context', detail: '97 games require context.' }] }) });
    await click('View issues →');
    const panel = host.querySelector('#sat-pregame-issues-panel');
    const actions = [...panel.querySelectorAll('button')].filter(node => node.getAttribute('aria-label') !== 'Close panel');
    expect(actions).toHaveLength(1);
    expect(actions[0].textContent).toContain('Repair Sep2026 source');
    expect(panel.textContent).not.toContain('Rebuild Sep2026 source history');
    expect(panel.textContent).not.toContain('Update Sep2026’s latest maintained season');
    actions[0].click(); await settle();
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, {}, expect.any(Object));
});

it('uses the single issue action to resume retryable unfinished repair', async () => {
    mount({ pregame: pregame({ issues: [{ title: 'Repair interrupted', detail: 'Checkpoint saved.' }],
        run: { id: 10, status: 'failed', retryable: true } }) });
    await click('View issues →'); await click('Continue repair');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/1/context/resume`, {}, expect.any(Object));
});

it('preserves full-rebuild confirmation in the separate maintenance panel', async () => {
    mount(); await click('Maintenance options'); await click('Rebuild Sep2026 source history');
    expect(mocks.post).not.toHaveBeenCalled();
    await click('Confirm full rebuild');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/1/context/build`, {}, expect.any(Object));
});

const goalFixture = (overrides = {}) => ({ available: true, areas: [
    ['players', 'Players'], ['teams', 'Teams'], ['goalies', 'Goalies'], ['league', 'League averages'], ['rankings', 'Rankings'], ['travel', 'Travel'],
].map(([key, name]) => ({ key, name, goal: `Keep ${name} context complete.`, enrolled: true, state: 'complete',
    worker_limit: 1, completed: 10, remaining: 0, total: 10, counts: { complete: 10 }, workers: [], blockers: [], ...overrides[key] })) });

it('restores all six areas as independently managed workstreams', () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture({ players: { worker_limit: 3, counts: { claimed: 2, working: 1 } } }) }) });
    expect(host.querySelectorAll('[data-workstream]')).toHaveLength(6);
    expect(host.querySelectorAll('[aria-label^="Workers for "]')).toHaveLength(6);
    expect(host.querySelector('[data-workstream="goalies"]').textContent).toContain('Goalies');
    expect(host.querySelector('[data-active-claims]').textContent).toBe('3 / 8');
});

it('sends an inline area allocation change with all six current limits', async () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture(), goals_url: `${base}/pregame/goals` }) });
    const input = host.querySelector('[aria-label="Workers for Players"]');
    input.value = '3'; input.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    expect(mocks.put).toHaveBeenCalledWith(`${base}/pregame/goals`, { areas: {
        players: 3, teams: 1, goalies: 1, league: 1, rankings: 1, travel: 1,
    } }, expect.any(Object));
});

it('offers six area controls in the allocation drawer and permits zero', async () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture(), goals_url: `${base}/pregame/goals` }) });
    await click('Manage allocation →');
    const form = host.querySelector('form');
    expect(form.querySelectorAll('input[type="number"]')).toHaveLength(6);
    expect(form.querySelector('[aria-label="Players allocation"]').min).toBe('0');
    await submit();
    expect(mocks.put).toHaveBeenCalledWith(`${base}/pregame/goals`, expect.objectContaining({ areas: expect.objectContaining({ players: 1, goalies: 1 }) }), expect.any(Object));
});

it('places several executing workers inside their own area rather than a combined context row', () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture({ players: { state: 'working', remaining: 2,
        completed: 8, workers: [execution({ pid: 41, pool: 'players' }), execution({ pid: 42, pool: 'players' })] } }) }) });
    expect(host.querySelector('[data-workstream="players"]').querySelectorAll('[data-pregame-execution]')).toHaveLength(2);
    expect(host.querySelector('[data-workstream="goalies"]').querySelectorAll('[data-pregame-execution]')).toHaveLength(0);
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('2 workers executing');
});

it('states that a completed area goal is satisfied without showing an active bar', () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture() }) });
    const players = host.querySelector('[data-workstream="players"]');
    expect(players.textContent).toContain('goal satisfied');
    expect(players.querySelector('progress')).toBeNull();
});

it('investigates an area blocker and sends an area-specific repair request', async () => {
    mount({ pregame: pregame({ repair_url: `${base}/pregame/repair`, workstream_goals: goalFixture({ goalies: {
        state: 'blocked', blockers: [{ id: 33, nhl_game_id: 2022020001, last_error: 'Missing goalie summaries.' }],
    } }) }) });
    await click('Investigate Goalies');
    expect(host.textContent).toContain('Missing goalie summaries.');
    await click('Assess and repair Goalies');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, { area: 'goalies' }, expect.any(Object));
});

it('explains waiting dependencies instead of reporting an idle incomplete area', () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture({ rankings: { state: 'waiting', remaining: 3 } }) }) });
    expect(host.querySelector('[data-workstream="rankings"]').textContent).toContain('Waiting for completed metrics and matching league references');
});

it('disables new repair controls with an explicit migration message before schema deployment', () => {
    mount({ pregame: pregame({ workstream_goals: { available: false, areas: [] } }) });
    expect(host.textContent).toContain('Migration required to enable independent area goals');
    expect(button('Repair Sep2026 source').disabled).toBe(true);
});

it('keeps original legacy maintenance visible while new area admission waits', () => {
    mount({ pregame: pregame({ workstream_goals: { ...goalFixture(), legacy_active: true },
        worker_activity: activity([execution()]) }) });
    expect(host.textContent).toContain('finishing its original checkpoints');
    expect(host.querySelector('[data-workstream="legacy"]').querySelectorAll('[data-pregame-execution]')).toHaveLength(1);
});

it('shows per game import and context progress inside the Pregame area drawer', async () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture(), source_repairs: [
        { game_id: 2022020038, date: '2022-10-15', matchup: 'CHI @ SJS', import_run_id: 88, state: 'importing', imported: false },
    ] }) });
    await click('Investigate Teams');
    const progress = host.querySelector('[aria-label="Game repair progress"]');
    expect(progress.textContent).toContain('0 / 1 games repaired');
    expect(progress.textContent).toContain('CHI @ SJS');
    expect(progress.textContent).toContain('Importing');
    expect(progress.querySelectorAll('[data-source-repair]')).toHaveLength(1);
});

it('updates repaired game counts without closing the current area drawer', async () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture(), source_repairs: [
        { game_id: 1, matchup: 'A @ B', state: 'building_context', imported: true },
    ] }) });
    await click('Investigate Players');
    props.pregame.source_repairs[0].state = 'repaired'; await nextTick();
    expect(host.querySelector('[aria-label="Game repair progress"]').textContent).toContain('1 / 1 games repaired');
});

it('sends a failed game retry without leaving Pregame', async () => {
    mount({ pregame: pregame({ repair_url: `${base}/pregame/repair`, workstream_goals: goalFixture(), source_repairs: [
        { game_id: 38, matchup: 'CHI @ SJS', state: 'failed', imported: false, error: 'Source unavailable.' },
    ] }) });
    await click('Investigate Teams'); await click('Retry CHI @ SJS');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, { game_id: 38 }, expect.any(Object));
    expect(mocks.navigate).not.toHaveBeenCalled();
});

it('does not present thousands of blocked games as successfully rebuilt', () => {
    mount({ pregame: pregame({ run: { id: 227, status: 'running', total: 5149, completed: 26,
        processed: 4424, progress_pct: 85.9, rebuilt_pct: .5, blocked: 4398, unfinished: 725, failed: 0 } }) });
    expect(host.querySelector('[data-update-percent]').textContent).toBe('0.5% rebuilt');
    const header = host.querySelector('[aria-label="Current pregame update"]');
    expect(header.textContent).toContain('85.9% assessed');
    expect(header.textContent).toContain('4,398 blocked');
    expect(header.textContent).toContain('725 unfinished');
});

it('opens the player inspector for a game with incomplete recent windows', async () => {
    mount({ pregame: pregame({ workstream_goals: goalFixture(), incomplete_contexts: [
        { game_id: 2022020038, date: '2022-10-15', player_ids: [101, 102] },
    ] }) });
    await click('Investigate Players');
    expect(host.textContent).toContain('Incomplete recent windows');
    await click('Inspect player windows');
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/inspect`, expect.objectContaining({
        params: expect.objectContaining({ game_id: 2022020038, entity: 'player' }),
    }));
});

const outdatedRepair = () => pregame({ replace_url: `${base}/pregame/replace`, workstream_goals: goalFixture(),
    issues: [{ title: 'Outdated repair #227', detail: 'Older settings require replacement.' }],
    run: { id: 227, status: 'running', total: 5149, completed: 33, processed: 4431,
        progress_pct: 86.1, replaceable_outdated_repair: true } });

it('offers replacement inside View issues and requires confirmation before sending a request', async () => {
    mount({ pregame: outdatedRepair() });
    await click('View issues →'); await click('Replace outdated repair');
    expect(mocks.post).not.toHaveBeenCalled();
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('Stop run #227');
    expect(host.textContent).toContain('Committed context and run history will be retained');
    await click('Confirm replacement');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/replace`, { run_id: 227, confirmed: true }, expect.any(Object));
    expect(mocks.post).toHaveBeenCalledTimes(1);
});

it('cancels replacement confirmation without stopping or replacing any run', async () => {
    mount({ pregame: outdatedRepair() });
    await click('View issues →'); await click('Replace outdated repair'); await click('Cancel replacement');
    expect(mocks.post).not.toHaveBeenCalled();
    expect(button('Replace outdated repair')).toBeDefined();
    expect(button('Confirm replacement')).toBeUndefined();
});

it('invalidates confirmation when quiet refresh changes the current run', async () => {
    mount({ pregame: outdatedRepair() });
    await click('View issues →'); await click('Replace outdated repair');
    props.pregame.run = { ...props.pregame.run, id: 228 }; await nextTick();
    expect(button('Confirm replacement')).toBeUndefined();
    await click('Replace outdated repair');
    expect(host.textContent).toContain('Stop run #228');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('explains the disabled normal repair button while a current repair is active', async () => {
    mount({ pregame: pregame({ issues: [{ title: 'Sources missing', detail: 'Working.' }],
        run: { id: 228, status: 'running', replaceable_outdated_repair: false } }) });
    await click('View issues →');
    expect(button('Repair in progress').disabled).toBe(true);
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('Run #228 is still running');
    expect(button('Replace outdated repair')).toBeUndefined();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('retains the issues drawer and refreshes status when replacement is rejected', async () => {
    mocks.post.mockRejectedValueOnce({ response: { data: { message: 'The current run changed.' } } });
    mount({ pregame: outdatedRepair() });
    await click('View issues →'); await click('Replace outdated repair'); await click('Confirm replacement');
    expect(host.querySelector('#sat-pregame-issues-panel')).not.toBeNull();
    expect(host.textContent).toContain('The current run changed.');
    expect(mocks.reload).toHaveBeenCalled();
    expect(mocks.navigate).not.toHaveBeenCalled();
});

it('returns to normal in progress status after the accepted replacement becomes current', async () => {
    mount({ pregame: outdatedRepair() });
    await click('View issues →'); await click('Replace outdated repair'); await click('Confirm replacement');
    props.pregame.run = { id: 228, status: 'queued', replaces_run_id: 227, replaceable_outdated_repair: false };
    await nextTick();
    expect(button('Confirm replacement')).toBeUndefined();
    expect(button('Repair in progress').disabled).toBe(true);
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).toContain('Run #228 is still queued');
});


const diagnosis = (extra = {}) => ({ code: 'missing_shifts', title: 'Missing player shift intervals',
    detail: 'A participant has positive official time but no usable shift interval.',
    repair: 'Import shifts, rebuild exposure and then context.', action: 'repair_sources', run_id: 10,
    game_count: 1, game_ids: [2022020001], games: [{ game_id: 2022020001, date: '2022-10-10',
        detail: 'A one-second appearance has no shifts.', affected_records: 1,
        evidence: [{ player_id: 101, summary_toi_seconds: 1, imported_shift_seconds: 0 }] }], ...extra });

it('shows a grouped diagnosis with its matching repair steps', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()], issues: [{ title: 'Missing shifts', detail: 'Missing intervals', source_code: 'missing_shifts' }] }) });
    await click('View issues →');
    expect(host.querySelector('[data-diagnosis="missing_shifts"]').textContent).toContain('How to fix');
    expect(host.textContent).toContain('Import shifts, rebuild exposure and then context.');
});
it('shows actual player identifiers and conflicting values inside the issue drawer', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()] }) }); await click('View issues →');
    expect(host.textContent).toContain('NHL player: 101');
    expect(host.textContent).toContain('Summary TOI (seconds): 1');
    expect(host.textContent).toContain('Imported shift seconds: 0');
});
it('submits the issue code and expected run instead of trusting browser game identifiers', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()] }) }); await click('View issues →');
    await click('Repair 1 affected games');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, { issue_code: 'missing_shifts', run_id: 10 }, expect.any(Object));
});
it('withholds a diagnostic repair while the same run is still working', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()], run: { id: 10, status: 'running' } }) });
    await click('View issues →'); expect(button('Repair 1 affected games')).toBeUndefined();
    expect(host.textContent).toContain('another repair can start after it finishes or is stopped');
    expect(button('Stop run #10 to repair sources')).toBeDefined();
});
it('requires the established confirmation before stopping a run from the issue drawer', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()], run: { id: 10, status: 'running' } }) });
    await click('View issues →'); await click('Stop run #10 to repair sources');
    expect(mocks.post).not.toHaveBeenCalled(); expect(button('Confirm stop')).toBeDefined();
});
it('shows a source repair failed verification without calling it repaired', async () => {
    mount({ pregame: pregame({ source_repairs: [{ game_id: 2022020001, date: '2022-10-10', matchup: 'A @ B', state: 'failed',
        source_verified: false, imported: true, completed_stages: 10, total_stages: 10, error: 'Shift remains absent.' }] }) });
    await click('View issues →'); expect(host.textContent).toContain('Import finished; source verification still found a problem.');
    expect(host.textContent).toContain('Shift remains absent.');
});
it('shows verified sources separately from pending context', async () => {
    mount({ pregame: pregame({ source_repairs: [{ game_id: 2022020001, date: '2022-10-10', matchup: 'A @ B', state: 'building_context',
        source_verified: true, verified_at: '2026-11-26T15:00:00Z', imported: true, completed_stages: 10, total_stages: 10 }] }) });
    await click('View issues →'); expect(host.textContent).toContain('Sources verified');
    expect(host.textContent).toContain('Building context');
});
it('preserves a diagnostic repair error in the issue drawer', async () => {
    mocks.post.mockRejectedValue({ response: { data: { message: 'The current run changed.' } } });
    mount({ pregame: pregame({ diagnoses: [diagnosis()] }) }); await click('View issues →'); await click('Repair 1 affected games');
    expect(host.textContent).toContain('The current run changed.');
    expect(host.querySelector('[data-diagnosis="missing_shifts"]')).not.toBeNull();
});
it('shows limited evidence sample counts without hiding the affected game total', async () => {
    const item = diagnosis(); item.games[0].affected_records = 9;
    mount({ pregame: pregame({ diagnoses: [item] }) }); await click('View issues →');
    expect(host.textContent).toContain('First 1 of 9 affected records.');
});
it('updates diagnoses quietly after a repair is verified', async () => {
    mount({ pregame: pregame({ diagnoses: [diagnosis()] }) }); await click('View issues →');
    props.pregame = pregame({ diagnoses: [], issues: [] }); await nextTick();
    expect(host.querySelector('[data-diagnosis="missing_shifts"]')).toBeNull();
    expect(host.textContent).toContain('No tracked pregame issues.');
});


const storedHealth = (extra = {}) => ({ scope: 'Shared Pregame facts · completed regular-season games',
    complete_through: '2025-10-10', latest_context_date: '2025-10-12', latest_results_included: null,
    fully_complete_pct: 95, confirmed_complete_pct: 95, complete_games: 95, eligible_games: 100,
    incomplete_days: 3, unverified_days: 0, completeness: { complete_games: 95, partial_games: 3, missing_games: 2, eligible_games: 100, complete_pct: 95, incomplete_days: 3, partial_days: 3, missing_days: 1, complete_through: '2025-10-10', reasons: {} }, ...extra });

it('leads with saved data completeness rather than the active run percentage', () => {
    mount({ pregame: pregame({ data_health: storedHealth(), run: { id: 253, status: 'running', rebuilt_pct: 8, total: 5248, completed: 420 } }) });
    const header = host.querySelector('[aria-label="Pregame data health"]');
    expect(header.textContent).toContain('95%'); expect(header.textContent).not.toContain('8% rebuilt');
    expect(header.querySelector('[data-health-partial-days]').textContent).toBe('3');
});
it('keeps maintenance counts inside a collapsed accessible disclosure initially', async () => {
    mount({ pregame: pregame({ data_health: storedHealth() }) });
    const control = button('Maintenance activity');
    expect(control.getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('#pregame-maintenance-activity').getAttribute('aria-hidden')).toBe('true');
});
it('opens and closes maintenance activity without sending a request', async () => {
    mount(); await click('Maintenance activity');
    expect(host.querySelector('#pregame-maintenance-activity').className).toContain('grid-rows-[1fr]');
    await click('Maintenance activity');
    expect(host.querySelector('#pregame-maintenance-activity').className).toContain('grid-rows-[0fr]');
    expect(mocks.post).not.toHaveBeenCalled();
});
it('displays latest context separately from the consecutive completeness boundary', () => {
    mount({ pregame: pregame({ data_health: storedHealth() }) });
    expect(host.querySelector('[data-health-through]').textContent).toContain('10');
    expect(host.querySelector('[data-health-latest]').textContent).toContain('12');
});
it('labels missing results evidence without displaying the snapshot cutoff as its date', () => {
    mount({ pregame: pregame({ data_health: storedHealth() }) });
    expect(host.querySelector('[data-health-results]').textContent).toBe('Not verified');
});
it('shows unverified days and a confirmed percentage without certifying every game', () => {
    mount({ pregame: pregame({ data_health: storedHealth({ fully_complete_pct: null, confirmed_complete_pct: 60, unverified_days: 7 }) }) });
    const header = host.querySelector('[aria-label="Pregame data health"]');
    expect(header.querySelector('[data-health-complete]').textContent).toBe('95%');
    expect(header.textContent).toContain('7 days need audit verification');
    expect(header.textContent).not.toContain('60% confirmed');
});
it('keeps an opened maintenance disclosure open during quiet health updates', async () => {
    mount({ pregame: pregame({ data_health: storedHealth() }) }); await click('Maintenance activity');
    props.pregame = pregame({ data_health: storedHealth({ completeness: { ...storedHealth().completeness, partial_days: 2 } }) }); await nextTick();
    expect(button('Maintenance activity').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('[data-health-partial-days]').textContent).toBe('2');
});

it('does not fetch health or telemetry while only the model registry is open', () => {
    mount({ pregame: null }); expect(mocks.get).not.toHaveBeenCalled();
});
it('loads the saved summary and live activity through independent requests', async () => {
    mocks.get.mockImplementation(url => Promise.resolve({ data: url.endsWith('/activity') ? { source_id: 1, worker_activity: activity([]) } : pregame() }));
    window.history.replaceState({}, '', `${base}?tab=pregame`); mount({ pregame: null }); await settle();
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/health`, expect.objectContaining({ timeout: 15000 }));
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/activity`, expect.objectContaining({ timeout: 15000 }));
    expect(host.textContent).not.toContain('Loading pregame health…');
});
it('offers a retry when the initial summary request fails', async () => {
    mocks.get.mockRejectedValue(new Error('Network unavailable'));
    window.history.replaceState({}, '', `${base}?tab=pregame`); mount({ pregame: null }); await settle();
    expect(host.textContent).toContain('Unable to load pregame health. Try again.');
    expect(button('Retry health loading')).toBeDefined();
});
it('recovers from an initial load failure through a bounded summary read', async () => {
    mocks.get.mockRejectedValue(new Error('Unavailable'));
    window.history.replaceState({}, '', `${base}?tab=pregame`); mount({ pregame: null }); await settle();
    mocks.get.mockResolvedValue({ data: pregame() }); await click('Retry health loading');
    expect(host.textContent).not.toContain('Unable to load pregame health. Try again.');
    expect(host.querySelector('[data-pregame-health-strip]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});
it('describes a cold health cache without leaving an endless loading indicator', () => {
    mount({ pregame: pregame({ health: 'unavailable', health_snapshot: { available: false, status: 'pending', refresh_url: `${base}/pregame/health/refresh` }, data_health: {} }) });
    expect(host.textContent).toContain('The first health summary is being prepared.');
    expect(host.textContent).not.toContain('Loading pregame health…');
    expect(button('Prepare health summary')).toBeDefined();
});
it('queues a health audit only after the explicit preparation action', async () => {
    mount({ pregame: pregame({ health_snapshot: { available: false, status: 'pending', refresh_url: `${base}/pregame/health/refresh` } }) });
    expect(mocks.post).not.toHaveBeenCalled(); await click('Prepare health summary');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/health/refresh`, {}, expect.any(Object));
});
it('offers a worker retry for a failed first summary audit', () => {
    mount({ pregame: pregame({ health_snapshot: { available: false, status: 'failed', message: 'The health summary refresh failed.', refresh_url: `${base}/pregame/health/refresh` } }) });
    expect(button('Retry health refresh')).toBeDefined(); expect(host.textContent).toContain('The health summary refresh failed.');
});
it('keeps an available summary mounted while a replacement audit runs', async () => {
    mount({ pregame: pregame({ health_snapshot: { available: true, status: 'available' } }) });
    const strip = host.querySelector('[data-pregame-health-strip]');
    props.pregame = pregame({ health_snapshot: { available: true, status: 'building' } }); await nextTick();
    expect(host.querySelector('[data-pregame-health-strip]')).toBe(strip);
    expect(host.querySelector('[data-health-preparation]')).toBeNull();
});
it('does not add automatic failure messaging when an older summary remains available', () => {
    mount({ pregame: pregame({ health_snapshot: { available: true, status: 'failed', message: 'Internal audit retry needed.' } }) });
    expect(host.textContent).not.toContain('Internal audit retry needed.');
    expect(host.querySelector('[data-health-preparation]')).toBeNull();
});
it('merges live activity only for the matching historical pilot', () => {
    mount({ pregameActivity: { source_id: 999, run: { id: 999, status: 'running' } } });
    expect(host.textContent).not.toContain('Current update #999');
});
it('updates execution telemetry independently of saved data health', async () => {
    mount(); const strip = host.querySelector('[data-pregame-health-strip]');
    props.pregameActivity = { source_id: 1, worker_activity: activity([execution()]) }; await nextTick();
    expect(host.querySelector('[data-pregame-health-strip]')).toBe(strip);
    expect(host.querySelectorAll('[data-pregame-execution]').length).toBeGreaterThan(0);
});
it('polls only the bounded health and activity endpoints on the Pregame tab', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mount({ models: [model({ status: 'running' })] }); await vi.advanceTimersByTimeAsync(5000);
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/health`, expect.any(Object));
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/activity`, expect.any(Object));
    expect(mocks.reload).not.toHaveBeenCalled();
});
it('does not discard the saved summary when a partial refresh omits it', async () => {
    mount(); const strip = host.querySelector('[data-pregame-health-strip]');
    props.pregame = null; await nextTick(); expect(host.querySelector('[data-pregame-health-strip]')).toBe(strip);
});
it('cancels pending initial health reads when the workspace unmounts', () => {
    mocks.get.mockImplementation(() => new Promise(() => {}));
    window.history.replaceState({}, '', `${base}?tab=pregame`); mount({ pregame: null });
    const signal = mocks.get.mock.calls[0][1].signal;
    app.unmount(); app = null; expect(signal.aborted).toBe(true);
});
it('keeps health visible and marks old executions uncertain after a telemetry request fails', async () => {
    mocks.get.mockRejectedValue(new Error('Telemetry unavailable'));
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mount({ pregame: pregame({ worker_activity: activity([execution()]) }) });
    const strip = host.querySelector('[data-pregame-health-strip]'); await settle();
    expect(host.querySelector('[data-pregame-health-strip]')).toBe(strip);
    expect(host.querySelector('[aria-label="Pregame worker activity"]').textContent).toContain('— workers executing');
    expect(host.textContent).not.toContain('Telemetry unavailable');
});

const sharedInventory = () => ({ label: 'Shared Pregame facts', primary_source_id: 1, read_only_union: true, sources: [
    { id: 1, name: 'Sep2026', role: 'base', available: true, team_snapshots: 40, player_snapshots: 500 },
    { id: 2, name: 'sat_v2', role: 'supplement', available: true, team_snapshots: 12, player_snapshots: 150 },
] });
it('shows the base and supplemental snapshot contributions', () => {
    mount({ pregame: pregame({ inventory: sharedInventory() }) });
    const sources = host.querySelector('[aria-label="Pregame fact sources"]');
    expect(sources.textContent).toContain('Base facts');
    expect(sources.textContent).toContain('Additional matching facts');
    expect(sources.textContent).toContain('12 team snapshots · 150 player snapshots');
});
it('adds all source seasons in the team snapshot coverage summary', () => {
    mount({ pregame: pregame({ coverage: [{ season: '20252026', games: 20, covered: 18 }, { season: '20262027', games: 10, covered: 9 }] }) });
    expect(host.querySelector('[data-pregame-health-strip]').textContent).toContain('27 / 30');
});
it('keeps unavailable supplemental source evidence explicit', () => {
    const inventory = sharedInventory(); inventory.sources[1].available = false;
    mount({ pregame: pregame({ inventory }) });
    expect(host.querySelector('[aria-label="Pregame fact sources"]').textContent).toContain('Source missing or ambiguous');
});
it('never claims an unknown complete through boundary has no earlier gaps', () => {
    mount({ pregame: pregame({ data_health: { complete_through: null } }) });
    expect(host.querySelector('[data-health-through]').textContent).toBe('Not assessed');
    expect(host.textContent).not.toContain('No earlier incomplete or unverified game dates');
});
it('opens supplemental maintenance inside the existing workspace', async () => {
    mount({ models: [model(), model({ id: 2, name: 'sat_v2', actions: [{ label: 'Donor action', group: 'Analysis', enabled: true }] })], pregame: pregame({ inventory: sharedInventory() }) });
    host.querySelectorAll('[aria-label="Pregame fact sources"] button')[1].click(); await nextTick();
    expect(button('Donor action')).toBeDefined();
    expect(mocks.post).not.toHaveBeenCalled();
    expect(mocks.navigate).not.toHaveBeenCalled();
});
it('does not offer the base repair as a solution for donor only gaps', async () => {
    mount({ pregame: pregame({ coverage: [{ season: '20262027', games: 10, covered: 9, maintenance_model_id: 2 }],
        issues: [{ title: 'Season gap', maintenance_model_id: 2 }] }) });
    await click('View issues →');
    expect(button('Repair Sep2026 source').disabled).toBe(true);
});
it('explains shared data failures with their actual source game samples', async () => {
    mount({ pregame: pregame({ data_health: { reasons: { player_context: { games: 3, samples: [{ game_id: 2026020001, date: '2026-10-10', source_model_ids: [1] }] } } } }) });
    await click('View issues →');
    expect(host.querySelector('[aria-label="Shared data findings"]').textContent).toContain('Missing player context or participants · 3 games');
    expect(host.textContent).toContain('2026-10-10 · 2026020001');
    expect(button('Manage Sep2026')).toBeDefined();
});
it('passes the sampled source game into the fact inspector', async () => {
    mount({ pregame: pregame({ data_health: { reasons: { metric_presence: { games: 1, samples: [{ game_id: 2026020001, date: '2026-10-10', source_model_ids: [1] }] } } } }) });
    await click('View issues →'); await click('Inspect facts');
    expect(host.querySelector('[aria-label="NHL game ID"]').value).toBe('2026020001');
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/inspect`, expect.objectContaining({ params: { game_id: 2026020001, entity: 'player' } }));
});
it('shows supplemental worker activity separately from base allocations', () => {
    mount({ pregame: pregame({ inventory: sharedInventory(), inventory_activity: [
        { source_id: 1, available: true, workers: [] }, { source_id: 2, available: true, workers: [{ state: 'running', server: 'queue', pid: 25 }] },
    ] }) });
    expect(host.querySelector('[aria-label="Pregame fact sources"]').textContent).toContain('1 workers executing');
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 1');
    expect(host.textContent).toContain('Sep2026 workstreams & active workers');
});
it('does not display zero shared workers when a source observation is unavailable', () => {
    mount({ pregame: pregame({ inventory: sharedInventory(), inventory_activity: [{ source_id: 1, available: true, workers: [] }, { source_id: 2, available: false, workers: [] }] }) });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: —');
});

const dataGap = (status, gameId) => ({ game_id: gameId, date: '2026-10-10', status, source_model_ids: [1],
    details: [{ entity: 'player', player_id: 101, team_id: 1, window: 'l10', strength: 'EV', missing_metrics: ['ipp'], unavailable_metrics: [], missing_history_games: 0 }] });
const dataCoverage = () => ({ complete_games: 95, partial_games: 3, missing_games: 2, eligible_games: 100, complete_pct: 95, incomplete_days: 3, partial_days: 2, missing_days: 2,
    reasons: { metric_rows: { games: 5, samples: [dataGap('partial', 2026020001), dataGap('missing', 2026020002)] } } });
it('shows populated data coverage even when no audit checkpoint is verified', () => {
    mount({ pregame: pregame({ data_health: storedHealth({ complete_games: 0, confirmed_complete_pct: 0, fully_complete_pct: null, completeness: dataCoverage() }) }) });
    expect(host.querySelector('[data-health-complete]').textContent).toBe('95%');
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('95 / 100 games complete');
    expect(host.textContent).toContain('Audit verification · 0 / 100 games');
});
it('does not invent a completeness percentage from legacy verified counts', () => {
    mount({ pregame: pregame({ data_health: { confirmed_complete_pct: 0, complete_games: 0, eligible_games: 100 } }) });
    expect(host.querySelector('[data-health-complete]').textContent).toBe('Not assessed');
});
it('opens only partial game samples from the partial count', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games');
    const findings = host.querySelector('[aria-label="Shared data findings"]');
    expect(findings.textContent).toContain('2026020001');
    expect(findings.textContent).not.toContain('2026020002');
    expect(mocks.post).not.toHaveBeenCalled();
});
it('opens only missing game samples from the missing count', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('2 missing games');
    const findings = host.querySelector('[aria-label="Shared data findings"]');
    expect(findings.textContent).toContain('2026020002');
    expect(findings.textContent).not.toContain('2026020001');
});
it('opens missing game samples from the missing days count', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('View days with missing games');
    expect(host.querySelector('[aria-label="Shared data findings"]').textContent).not.toContain('2026020001');
    expect(host.querySelector('[aria-label="Shared data findings"]').textContent).toContain('2026020002');
});
it('restores all gap samples from a filtered drawer without requesting the server', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games'); await click('Show all data gaps');
    expect(host.querySelector('[aria-label="Shared data findings"]').textContent).toContain('2026020002');
    expect(mocks.get).not.toHaveBeenCalled();
});
it('shows the specific missing metric window and strength', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games');
    expect(host.textContent).toContain('Player 101 · l10 · EV');
    expect(host.textContent).toContain('Missing rows: ipp');
});
it('requires confirmation before rebuilding a single sampled game', async () => {
    mount({ pregame: pregame({ counts_checked_at: '2026-11-26T16:00:00+00:00', data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games'); await click('Rebuild this game · Sep2026');
    expect(mocks.post).not.toHaveBeenCalled();
    await click('Confirm rebuild 2026020001 · Sep2026');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/repair`, { data_game_id: 2026020001, data_source_id: 1, health_checked_at: '2026-11-26T16:00:00+00:00' }, expect.any(Object));
});
it('drops single game rebuild confirmation when the saved assessment changes', async () => {
    mount({ pregame: pregame({ counts_checked_at: 'old', data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games'); await click('Rebuild this game · Sep2026');
    props.pregame = pregame({ counts_checked_at: 'new', data_health: storedHealth({ completeness: dataCoverage() }) }); await nextTick();
    expect(button('Confirm rebuild 2026020001 · Sep2026')).toBeUndefined();
});
it('does not permit a single game context rebuild while the base run is active', async () => {
    mount({ pregame: pregame({ counts_checked_at: 'now', run: { id: 12, status: 'running' }, data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('3 partial games');
    expect(button('Rebuild this game · Sep2026').disabled).toBe(true);
});
it('retains the displayed data coverage through quiet activity updates', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    const value = host.querySelector('[data-health-complete]');
    props.pregameActivity = { source_id: 1, worker_activity: activity([]) }; await nextTick();
    expect(host.querySelector('[data-health-complete]')).toBe(value);
    expect(value.textContent).toBe('95%');
});
it('keeps audit verification collapsed and independent through quiet data refreshes', async () => {
    mount({ pregame: pregame({ data_health: storedHealth() }) });
    const control = host.querySelector('[aria-controls="pregame-audit-verification"]');
    expect(control.getAttribute('aria-expanded')).toBe('false');
    control.click(); await nextTick();
    expect(control.getAttribute('aria-expanded')).toBe('true');
    props.pregame = pregame({ data_health: storedHealth({ complete_games: 0 }) }); await nextTick();
    expect(control.getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('[data-health-complete]').textContent).toBe('95%');
    expect(mocks.post).not.toHaveBeenCalled();
});
it('routes the main data gap action to findings instead of running a missing rows only legacy repair', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('Review data gaps');
    expect(host.querySelector('[aria-label="Shared data findings"]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
    expect(host.querySelector('#sat-pregame-issues-panel').textContent).not.toContain('Repair Sep2026 source');
});

it('shows separate missing and partial day counts and explains overlapping dates', () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    expect(host.querySelector('[data-health-missing-days]').textContent).toBe('2');
    expect(host.querySelector('[data-health-partial-days]').textContent).toBe('2');
    expect(host.textContent).toContain('A date can appear in both counts');
});
it('opens only partial game samples from the partial days count', async () => {
    mount({ pregame: pregame({ data_health: storedHealth({ completeness: dataCoverage() }) }) });
    await click('View days with partial games');
    const findings = host.querySelector('[aria-label="Shared data findings"]');
    expect(findings.textContent).toContain('2026020001');
    expect(findings.textContent).not.toContain('2026020002');
    expect(mocks.post).not.toHaveBeenCalled();
});
it('keeps new day counts unavailable while an older cached assessment is displayed', () => {
    mount({ pregame: pregame({ data_health: { completeness: { incomplete_days: 3, complete_pct: 90 } } }) });
    expect(host.querySelector('[data-health-missing-days]').textContent).toBe('—');
    expect(host.querySelector('[data-health-partial-days]').textContent).toBe('—');
    expect(host.querySelector('[data-health-missing-days]').disabled).toBe(true);
    expect(host.querySelector('[data-health-partial-days]').disabled).toBe(true);
});
it('disables both date links when every assessed game is complete', () => {
    mount({ pregame: pregame({ data_health: { completeness: { partial_days: 0, missing_days: 0 } } }) });
    expect(host.querySelector('[data-health-missing-days]').textContent).toBe('0');
    expect(host.querySelector('[data-health-partial-days]').textContent).toBe('0');
    expect(host.querySelector('[data-health-missing-days]').disabled).toBe(true);
    expect(host.querySelector('[data-health-partial-days]').disabled).toBe(true);
});

const healthLayerData = (extra = {}) => ({ complete_games: 100, partial_games: 0, missing_games: 0, unknown_games: 0,
    eligible_games: 100, complete_pct: 100, partial_days: 0, missing_days: 0, unknown_days: 0,
    latest_context_date: '2026-12-01', complete_through: '2026-11-30', reasons: {}, ...extra });
const fourLayers = () => ({ stored: healthLayerData(), inputs: healthLayerData(), calculated: healthLayerData(),
    sources: healthLayerData({ complete_games: 99, partial_games: 1, complete_pct: 99, partial_days: 1,
        reasons: { source_presence: { games: 1, samples: [{ ...dataGap('partial', 2026020001), layer: 'sources', details: [{ missing_sources: ['shifts'] }] }] } } }) });
const tierViewport = (mobile = true) => {
    let change;
    const media = { matches: mobile, addEventListener: vi.fn((event, listener) => { change = listener; }), removeEventListener: vi.fn() };
    vi.stubGlobal('matchMedia', vi.fn(() => media));
    return { media, resize: async matches => { change({ matches }); await nextTick(); } };
};
it('starts all three mobile tier disclosures collapsed and inert', () => {
    tierViewport(); mount();
    expect(host.querySelectorAll('[data-health-layer]')).toHaveLength(3);
    for (const key of ['sources', 'facts', 'hygiene']) {
        const content = host.querySelector(`#pregame-tier-${key}`);
        expect(content.getAttribute('aria-hidden')).toBe('true');
        expect(content.hasAttribute('inert')).toBe(true);
        expect(content.classList.contains('grid-rows-[0fr]')).toBe(true);
    }
});
it('opens a mobile tier without opening its siblings', async () => {
    tierViewport(); mount(); await click('Expand Tier 1 – External Ingestion');
    expect(host.querySelector('#pregame-tier-sources').getAttribute('aria-hidden')).toBe('false');
    expect(host.querySelector('#pregame-tier-facts').getAttribute('aria-hidden')).toBe('true');
    expect(button('Collapse Tier 1 – External Ingestion').getAttribute('aria-expanded')).toBe('true');
});
it('collapses a mobile tier after a second explicit press', async () => {
    tierViewport(); mount(); await click('Expand Tier 3 – Pregame Hygiene'); await click('Collapse Tier 3 – Pregame Hygiene');
    expect(host.querySelector('#pregame-tier-hygiene').getAttribute('aria-hidden')).toBe('true');
    expect(button('Expand Tier 3 – Pregame Hygiene').getAttribute('aria-expanded')).toBe('false');
});
it('allows multiple mobile tiers to remain expanded', async () => {
    tierViewport(); mount(); await click('Expand Tier 3 – Pregame Hygiene'); await click('Expand Tier 2 – Summarized Facts');
    expect(host.querySelector('#pregame-tier-hygiene').getAttribute('aria-hidden')).toBe('false');
    expect(host.querySelector('#pregame-tier-facts').getAttribute('aria-hidden')).toBe('false');
});
it('keeps all desktop tier contents expanded and interactive', () => {
    tierViewport(false); mount();
    for (const key of ['sources', 'facts', 'hygiene']) {
        const content = host.querySelector(`#pregame-tier-${key}`);
        expect(content.getAttribute('aria-hidden')).toBe('false');
        expect(content.hasAttribute('inert')).toBe(false);
    }
});
it('restores mobile disclosure choices after switching to desktop and back', async () => {
    const viewport = tierViewport(); mount(); await click('Expand Tier 2 – Summarized Facts');
    await viewport.resize(false);
    expect(host.querySelector('#pregame-tier-sources').getAttribute('aria-hidden')).toBe('false');
    await viewport.resize(true);
    expect(host.querySelector('#pregame-tier-sources').getAttribute('aria-hidden')).toBe('true');
    expect(host.querySelector('#pregame-tier-facts').getAttribute('aria-hidden')).toBe('false');
});
it('retains mobile disclosure state when new health props arrive', async () => {
    tierViewport(); mount(); await click('Expand Tier 3 – Pregame Hygiene');
    props.pregame = pregame({ data_health: { layers: fourLayers(), hygiene: { version: 1, complete_pct: 80 } } }); await nextTick();
    expect(host.querySelector('#pregame-tier-hygiene').getAttribute('aria-hidden')).toBe('false');
    expect(host.querySelector('#pregame-tier-facts').getAttribute('aria-hidden')).toBe('true');
    expect(host.querySelector('[data-health-layer="hygiene"] [data-tier-complete]').textContent).toBe('80%');
});
it('keeps unassessed hygiene percentages unavailable', () => {
    tierViewport(); mount({ pregame: pregame({ data_health: { layers: fourLayers() } }) });
    const layer = host.querySelector('[data-health-layer="hygiene"]');
    expect(layer.querySelector('[data-tier-complete]').textContent).toBe('—');
    expect(layer.querySelector('[data-tier-confirmed]').textContent).toBe('—');
    expect(layer.querySelector('[data-tier-errors]').textContent).toBe('—');
});
it('replaces the three old boxes with one hygiene tier while retaining the stored headline', () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers(), hygiene: { version: 1, complete_pct: 80, confirmed_pct: 60, error_pct: 5 } } }) });
    expect(host.querySelectorAll('[data-health-layer]')).toHaveLength(3);
    expect(host.querySelector('[data-health-layer="inputs"]')).toBeNull();
    expect(host.querySelector('[data-health-layer="calculated"]')).toBeNull();
    expect(host.querySelector('[data-health-layer="stored"]')).toBeNull();
    expect(host.querySelector('[data-health-complete]').textContent).toBe('100%');
    expect(host.querySelector('[data-health-layer="hygiene"] [data-tier-complete]').textContent).toBe('80%');
});
it('requests persistent hygiene maintenance with the twelve slot starting allocation', async () => {
    mount({ pregame: pregame({ goals_url: `${base}/pregame/goals` }) }); await click('Play all');
    expect(mocks.put).toHaveBeenCalledWith(`${base}/pregame/goals`, { areas: { players: 6, teams: 1, goalies: 2, league: 1, rankings: 1, travel: 1 }, hygiene: true, hygiene_start: true }, expect.anything());
});
it('keeps the hygiene tier compact without its former descriptive paragraph', () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers(), hygiene: { version: 2, complete_pct: 80, confirmed_pct: 60, error_pct: 5 } } }) });
    const layer = host.querySelector('[data-health-layer="hygiene"]');
    expect(layer.textContent).not.toContain('Historical inputs, calculated values and saved pregame metrics');
    expect(layer.querySelector('[data-hygiene-summary-complete]').textContent).toBe('80%');
    expect(layer.querySelector('p.min-h-10')).toBeNull();
});

it('follows a blocker to its exact fact card and raw source while preserving the historical game trail', async () => {
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: 'Shot strength lacks matching player exposure in this historical game.' }] }] };
    mocks.get.mockResolvedValue({ data: { games: [{ game_id: 2022020120, date: '2022-10-27', coverage: 'partial', quality: 'unchecked', records: 0,
        issues: [], unchecked: [], issue_count: 0, blocked: true, prerequisites: [{ tier: 1, dataset: 'shifts', game_id: 2022020120, detail: 'Missing raw shifts' }] }], total: 1, page: 1, last_page: 1 } });
    mount({ pregame: pregame({ tier_one: ingestion({ seasons: [{ season: '20222023', total: 1 }] }),
        tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    expect(mocks.get.mock.calls.some(([url]) => url === '/admin/nhl-game-imports/facts')).toBe(false);
    host.querySelector('[data-hygiene-finding]').click(); await settle();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({ game_id: 2022020120, season: '20222023', fact_type: 'on_ice', filter: 'all' }) }));
    expect(host.querySelector('[data-finding-heading]').textContent).toBe('Shot strength lacks matching player exposure in this historical game.');
    expect(host.querySelector('[data-finding-context]').textContent).toContain('2022-10-27');
    const destination = host.querySelector('[data-health-layer="facts"] [data-ingestion-source="on_ice"]');
    expect(destination.hasAttribute('data-finding-highlight')).toBe(true);
    expect(destination.querySelector('[aria-label="Collapse Strength / on-ice summaries details"]')).not.toBeNull();
    host.querySelector('[data-fact-prerequisite]').click(); await settle();
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-source')).toBe('shifts');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-game')).toBe('2022020120');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-season')).toBe('20222023');
    expect(host.querySelector('[aria-label="Finding trail"]').textContent).toContain('Tier 2');
    expect(host.querySelector('[aria-label="Finding trail"]').textContent).toContain('Tier 1');
    expect(host.querySelector('[data-finding-heading]').textContent).toBe('Shot strength lacks matching player exposure in this historical game.');
    expect(mocks.post).not.toHaveBeenCalled();
    await click('Tier 3 finding');
    expect(host.querySelector('[data-hygiene-findings]')).not.toBeNull();
});

const prerequisiteEvidence = () => ({ game_id: 2022020467, run_id: 253,
    original_error: 'Completed goalies participants are missing for one or both teams. Import the game summaries first.',
    checks: [
        ...['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas'].map(dataset => ({ tier: 1, dataset, game_id: 2022020467,
            coverage: 'complete', quality: 'pass', verified: true, stale: false, issues: [] })),
        ...['shot_facts', 'game_summaries', 'on_ice', 'units'].map(dataset => ({ tier: 2, dataset, game_id: 2022020467,
            coverage: ['on_ice', 'units'].includes(dataset) ? 'partial' : 'complete',
            quality: ['on_ice', 'units'].includes(dataset) ? 'fail' : 'pass', verified: !['on_ice', 'units'].includes(dataset), stale: false,
            issues: ['on_ice', 'units'].includes(dataset) ? ['Event 36 in period 1 is linked to a period 2 shift.'] : [] })),
    ] });
async function openGenericPrerequisite(evidence = prerequisiteEvidence(), response = null) {
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020467, game_date: '2022-12-14', last_error: 'A source or prerequisite task needs repair for this game.' }] }] };
    mocks.get.mockImplementation((url, options) => {
        if (url === '/admin/nhl-game-imports/facts' && options?.params?.resolve_prerequisite) return typeof response === 'function'
            ? response() : response ?? Promise.resolve({ data: evidence });
        if (url === '/admin/nhl-game-imports/facts/game-repairs') return Promise.resolve({ data: { games: [] } });
        return Promise.resolve({ data: { games: [{ game_id: 2022020467, date: '2022-12-14', coverage: 'partial', quality: 'fail', records: 40,
            issues: ['Event 36 in period 1 is linked to a period 2 shift.'], unchecked: [], issue_count: 1, prerequisites: [] }],
            total: 1, page: 1, last_page: 1, focus: { game_id: 2022020467, date: '2022-12-14', away: 'DET', home: 'MIN' } } });
    });
    mount({ pregame: pregame({ tier_one: ingestion({ seasons: [{ season: '20222023', total: 1 }] }),
        tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    host.querySelector('[data-hygiene-finding]').click(); await settle(); await settle();
}

const readyPregameEvidence = (extra = {}) => {
    const evidence = prerequisiteEvidence();
    return { ...evidence, evidence_token: 'a'.repeat(64),
        checks: evidence.checks.map(check => ({ ...check, coverage: 'complete', quality: 'pass', verified: true, issues: [] })),
        pregame: { run_id: 253, status: 'ready', can_recalculate: true, phase: 'Ready to recalculate',
            workers: 0, completed_tasks: 0, total_tasks: 0, progress: null, last_activity_at: null, reason: null, ...extra } };
};

it('offers a Tier 3 calculation action beside the passed source finding', async () => {
    await openGenericPrerequisite(readyPregameEvidence());
    const card = host.querySelector('[data-prerequisite-pregame]');
    expect(card.textContent).toContain('Tier 3 · Pregame calculation');
    expect(card.textContent).toContain('Ready');
    expect(card.querySelector('[data-recalculate-pregame]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('queues only the selected game with its saved proof and keeps progress in the drawer', async () => {
    await openGenericPrerequisite(readyPregameEvidence());
    mocks.post.mockResolvedValue({ data: { ...readyPregameEvidence({ status: 'queued', can_recalculate: false,
        phase: 'Waiting for recovery admission' }), message: 'Pregame calculation accepted for this game.' } });
    await click('Recalculate pregame');
    expect(mocks.post).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/pregame', {
        season: '20222023', game_id: 2022020467, evidence_token: 'a'.repeat(64), confirmed: true,
    }, expect.any(Object));
    expect(host.querySelector('[data-prerequisite-pregame]').textContent).toContain('Queued');
    expect(host.querySelector('[data-recalculate-pregame]')).toBeNull();
    expect(host.querySelector('[data-prerequisite-resolution]')).not.toBeNull();
});

it('prevents repeated clicks while calculation admission is pending', async () => {
    await openGenericPrerequisite(readyPregameEvidence());
    mocks.post.mockReturnValue(new Promise(() => {}));
    await click('Recalculate pregame');
    expect(host.querySelector('[data-recalculate-pregame]').disabled).toBe(true);
    host.querySelector('[data-recalculate-pregame]').click(); await settle();
    expect(mocks.post).toHaveBeenCalledTimes(1);
});

it('shows running workers task counts and saved reference progress without offering a duplicate action', async () => {
    await openGenericPrerequisite(readyPregameEvidence({ status: 'running', can_recalculate: false,
        workers: 2, completed_tasks: 3, total_tasks: 6, phase: 'Preparing league comparisons',
        progress: { stage: 'finalizing', entity: 'player', completed: 344, total: 1184 } }));
    const card = host.querySelector('[data-prerequisite-pregame]');
    expect(card.textContent).toContain('Running');
    expect(card.textContent).toContain('2 workers executing');
    expect(card.textContent).toContain('3 / 6 tasks complete');
    expect(card.textContent).toContain('344 / 1184 groups');
    expect(card.querySelector('[data-recalculate-pregame]')).toBeNull();
});

it('shows a failed calculation and lets the user explicitly retry it', async () => {
    await openGenericPrerequisite(readyPregameEvidence({ status: 'failed', can_recalculate: true,
        reason: 'Reference calculation failed.' }));
    const card = host.querySelector('[data-prerequisite-pregame]');
    expect(card.textContent).toContain('Failed');
    expect(card.textContent).toContain('Reference calculation failed.');
    expect(card.querySelector('[data-recalculate-pregame]')).not.toBeNull();
});

it('shows a completed calculation without another start button', async () => {
    await openGenericPrerequisite(readyPregameEvidence({ status: 'completed', can_recalculate: false,
        phase: 'Pregame context and comparisons saved' }));
    expect(host.querySelector('[data-prerequisite-pregame]').textContent).toContain('Completed');
    expect(host.querySelector('[data-recalculate-pregame]')).toBeNull();
});

it('explains paused calculation ownership without resuming maintenance automatically', async () => {
    await openGenericPrerequisite(readyPregameEvidence({ status: 'paused', can_recalculate: false,
        reason: 'Resume or finish the existing maintenance before recalculating this game.' }));
    expect(host.querySelector('[data-prerequisite-pregame]').textContent).toContain('Resume or finish');
    expect(host.querySelector('[data-recalculate-pregame]')).toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('retains an actionable admission error in the same calculation card', async () => {
    await openGenericPrerequisite(readyPregameEvidence());
    mocks.post.mockRejectedValue({ response: { data: { message: 'Saved checks changed. Refresh before recalculating.' } } });
    await click('Recalculate pregame');
    expect(host.querySelector('[data-prerequisite-pregame]').textContent).toContain('Saved checks changed.');
    expect(host.querySelector('[data-recalculate-pregame]').disabled).toBe(false);
});

it('ignores a calculation admission response after its drawer is closed', async () => {
    await openGenericPrerequisite(readyPregameEvidence());
    let resolve;
    mocks.post.mockReturnValue(new Promise(done => { resolve = done; }));
    await click('Recalculate pregame');
    await click('Close panel');
    resolve({ data: { ...readyPregameEvidence({ status: 'queued', can_recalculate: false }), message: 'Queued.' } });
    await settle();
    expect(host.querySelector('[data-prerequisite-pregame]')).toBeNull();
    expect(mocks.notify).not.toHaveBeenCalled();
});

it('updates calculation progress quietly in the mounted drawer without a page refresh', async () => {
    let evidence = readyPregameEvidence({ status: 'running', can_recalculate: false, workers: 1 });
    await openGenericPrerequisite(evidence, () => Promise.resolve({ data: evidence }));
    const card = host.querySelector('[data-prerequisite-pregame]');
    evidence = readyPregameEvidence({ status: 'completed', can_recalculate: false,
        phase: 'Pregame context and comparisons saved' });
    await vi.advanceTimersByTimeAsync(30000); await settle();
    expect(host.querySelector('[data-prerequisite-pregame]')).toBe(card);
    expect(card.textContent).toContain('Completed');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('retains the previous calculation checkpoint silently when background refresh fails', async () => {
    let failed = false;
    const evidence = readyPregameEvidence({ status: 'running', can_recalculate: false, workers: 1 });
    await openGenericPrerequisite(evidence, () => failed ? Promise.reject(new Error('offline')) : Promise.resolve({ data: evidence }));
    const card = host.querySelector('[data-prerequisite-pregame]');
    const text = card.textContent;
    failed = true;
    await vi.advanceTimersByTimeAsync(30000); await settle();
    expect(host.querySelector('[data-prerequisite-pregame]')).toBe(card);
    expect(card.textContent).toBe(text);
    expect(mocks.notify).not.toHaveBeenCalled();
});

it('resolves a generic blocker to the saved on ice failure without asking the user to choose a dataset', async () => {
    await openGenericPrerequisite();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: {
        season: '20222023', game_id: 2022020467, resolve_prerequisite: 1 } }));
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({ fact_type: 'on_ice', game_id: 2022020467 }) }));
    expect(host.querySelector('[data-finding-heading]').textContent).toContain('Event 36');
    expect(host.querySelector('[data-prerequisite-resolution]').textContent).toContain('Previous issue now passes');
    expect(host.textContent).not.toContain('Choose the dataset');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('preserves every relevant saved dataset and opens the existing repair action for each', async () => {
    await openGenericPrerequisite();
    expect(host.querySelectorAll('[data-resolved-prerequisite]')).toHaveLength(2);
    const units = [...host.querySelectorAll('[data-resolved-prerequisite]')].find(node => node.textContent.includes('Shift units'));
    units.click(); await settle();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({ fact_type: 'units' }) }));
    expect(host.querySelector('[data-game-repair-action]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('keeps source repair confirmation and canonical automatic repair admission after prerequisite resolution', async () => {
    await openGenericPrerequisite();
    host.querySelector('[data-game-repair-action]').click(); await settle();
    expect(mocks.post).not.toHaveBeenCalled();
    host.querySelector('[data-game-repair-action]').click(); await settle();
    expect(mocks.post).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/auto-repair', expect.objectContaining({
        game_id: 2022020467, fact_type: 'on_ice', season: '20222023', confirmed: true }), expect.any(Object));
});

it('opens a recorded Tier One failure before dependent fact errors', async () => {
    const evidence = prerequisiteEvidence();
    Object.assign(evidence.checks.find(check => check.dataset === 'shifts'), { coverage: 'missing', quality: 'fail', verified: false, issues: ['Raw shifts are missing.'] });
    await openGenericPrerequisite(evidence);
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-source')).toBe('shifts');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-game')).toBe('2022020467');
    expect(host.querySelector('[data-finding-heading]').textContent).toBe('Raw shifts are missing.');
});

it('replaces an obsolete generic error heading when every saved source check now passes', async () => {
    const evidence = prerequisiteEvidence();
    evidence.checks.forEach(check => Object.assign(check, { coverage: 'complete', quality: 'pass', verified: true, issues: [] }));
    await openGenericPrerequisite(evidence);
    expect(host.querySelector('[data-finding-heading]').textContent).toBe('Saved source checks passed');
    expect(host.querySelector('[data-prerequisite-resolution]').textContent).toContain('All saved source checks pass');
    expect(host.querySelectorAll('[data-resolved-prerequisite]')).toHaveLength(0);
    expect(mocks.post).not.toHaveBeenCalled();
});

it('explains unassessed generic evidence instead of inventing a dataset choice', async () => {
    await openGenericPrerequisite({ game_id: 2022020467, checks: [] });
    expect(host.querySelector('[data-prerequisite-resolution]').textContent).toContain('unavailable or awaiting verification');
    expect(host.textContent).not.toContain('Choose the dataset');
    expect(host.querySelectorAll('[data-resolved-prerequisite]')).toHaveLength(0);
});

it('retains a retry for failed prerequisite reads without issuing repair writes', async () => {
    await openGenericPrerequisite(null, () => Promise.reject({ response: { data: { message: 'Saved checks unavailable.' } } }));
    expect(host.querySelector('[data-prerequisite-resolution]').textContent).toContain('Saved checks unavailable.');
    expect(button('Refresh saved checks')).toBeDefined();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('ignores a prerequisite response after its drawer is closed', async () => {
    let resolve;
    const response = new Promise(done => { resolve = done; });
    await openGenericPrerequisite(null, response);
    expect(host.querySelector('[data-prerequisite-resolution]').textContent).toContain('Reading this game');
    await click('Close panel');
    const calls = mocks.get.mock.calls.length;
    resolve({ data: prerequisiteEvidence() }); await settle();
    expect(mocks.get).toHaveBeenCalledTimes(calls);
    expect(host.querySelector('[data-fact-game]')).toBeNull();
});

it('puts the identified player and historical matchup immediately under the clicked blocker', async () => {
    const detail = 'Player 101 has missing EV exposure.';
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: detail,
            diagnoses: [{ code: 'strength_exposure', detail }] }] }] };
    mocks.get.mockResolvedValue({ data: { focus: { game_id: 2022020120, player_id: 101, player_name: 'Test Skater',
        away: 'WPG', home: 'LAK', date: '2022-10-27' }, games: [], total: 0, page: 1, last_page: 1 } });
    mount({ pregame: pregame({ tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    host.querySelector('[data-hygiene-finding]').click(); await settle();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({ player_id: 101 }) }));
    expect(host.querySelector('[data-finding-heading]').textContent).toBe(detail);
    expect(host.querySelector('[data-finding-context]').textContent).toContain('Test Skater · WPG @ LAK · 2022-10-27');
});

it('names legacy exposure findings and mirrors the selected event diagnosis in the drawer heading', async () => {
    const detail = 'Shot strength lacks matching player exposure in this historical game.';
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: detail }] }] };
    const game = { game_id: 2022020120, date: '2022-10-27', away: 'WPG', home: 'LAK' };
    const clock = { period: 1, elapsed: '09:47', remaining: '10:13', seconds_in_game: 587 };
    mocks.get.mockImplementation(url => Promise.resolve({ data: url.endsWith('/facts/event') ? {
        game, event: { event_id: 75, type: 'goal', clock, participants: {}, strength: 'PP' },
        units: [{ available: true, unit_id: 1, unit_shift_id: 1, unit_type: 'G', team: 'WPG', strength_agrees: false,
            unit_strength: 'EV', event_strength_for_team: 'PK', start: clock, end: clock, link_count: 1,
            members: [{ nhl_player_id: 201, name: 'Test Goalie', shifts: [] }] }], timeline: [],
    } : { focus: { ...game, affected_players: [{ nhl_player_id: 101, name: 'Test Shooter' }] },
        games: [{ ...game, coverage: 'partial', quality: 'fail', records: 1, issues: ['Event 75 disagrees with EV unit exposure.'],
            unchecked: [], issue_count: 1, blocked: false, repairable: false }], total: 1, page: 1, last_page: 1 } }));
    mount({ pregame: pregame({ tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    host.querySelector('[data-hygiene-finding]').click(); await settle();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({ include_exposure_players: 1 }) }));
    expect(host.querySelector('[data-finding-context]').textContent).toContain('Test Shooter');
    await click('Show all game issues');
    host.querySelector('[data-event-finding]').click(); await settle();
    expect(host.querySelector('[data-finding-heading]').textContent).toBe('Player exposure disagrees with recorded strength');
    expect(host.querySelector('[data-finding-context]').textContent).toContain('Test Goalie');
    await click('← Back to findings');
    expect(host.querySelector('[data-finding-heading]').textContent).toBe(detail);
    expect(host.querySelector('[data-finding-context]').textContent).toContain('Test Shooter');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('preserves selected player internal event NHL event and strength through blocker navigation', async () => {
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020120, diagnoses: [{ code: 'strength_mismatch', detail: 'Shot and exposure disagree.',
            evidence: [{ player_id: 101, player_name: 'Viktor Arvidsson', event_id: 500, nhl_event_id: 32, stored_strength: 'PP' }] }] }] }] };
    mocks.get.mockResolvedValue({ data: { focus: { game_id: 2022020120, player_id: 101, player_name: 'Viktor Arvidsson',
        exposure_scope: { player_id: 101, event_id: 32, play_by_play_id: 500, strength: 'PP' }, affected_players: [] },
        games: [], total: 0, page: 1, last_page: 1 } });
    mount({ pregame: pregame({ tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    expect(host.querySelector('[data-hygiene-finding]').textContent).toContain('Viktor Arvidsson');
    host.querySelector('[data-hygiene-finding]').click(); await settle();
    expect(mocks.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts', expect.objectContaining({ params: expect.objectContaining({
        player_id: 101, event_id: 32, play_by_play_id: 500, exposure_strength: 'PP', include_exposure_players: 1,
    }) }));
    expect(host.querySelector('[data-exposure-findings]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('asks the operator to choose a dataset when the saved blocker has no diagnosis', async () => {
    const goals = { available: true, areas: [{ key: 'players', enrolled: true, worker_limit: 1, workers: [], counts: { blocked: 1 },
        blockers: [{ id: 1, nhl_game_id: 2022020120, last_error: 'A source or prerequisite task needs repair for this game.' }] }] };
    mount({ pregame: pregame({ tier_two: { available: true, seasons: [{ season: '20222023', total: 1 }], facts: {} }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    host.querySelector('[data-metric="blockers"]').click(); await settle();
    host.querySelector('[data-hygiene-finding]').click(); await settle();
    expect(host.textContent).toContain('Choose the dataset for game 2022020120');
    expect(mocks.get.mock.calls.some(([url]) => url === '/admin/nhl-game-imports/facts')).toBe(false);
});
it('pauses hygiene by assigning zero slots to every area', async () => {
    mount({ pregame: pregame({ goals_url: `${base}/pregame/goals` }) }); await click('Pause all');
    expect(mocks.put).toHaveBeenCalledWith(`${base}/pregame/goals`, { areas: { players: 0, teams: 0, goalies: 0, league: 0, rankings: 0, travel: 0 }, hygiene: true }, expect.anything());
});
it('uses every required source check as the confirmation and error denominator', () => {
    tierViewport(); const data = ingestion();
    data.sources = Object.fromEntries(Object.keys(data.sources).map(key => [key,
        { total: 100, assessed: 50, complete: 50, pass: 30, fail: 10, coverage_pct: 50, confirmed_pct: 30 }]));
    data.complete_games = 50;
    mount({ pregame: pregame({ tier_one: data }) });
    const layer = host.querySelector('[data-health-layer="sources"]');
    expect(layer.querySelector('[data-tier-complete]').textContent).toBe('50%');
    expect(layer.querySelector('[data-tier-confirmed]').textContent).toBe('30%');
    expect(layer.querySelector('[data-tier-errors]').textContent).toBe('10%');
});
it('shows missing Tier 2 assessments as unknown while retaining its header', () => {
    tierViewport(); mount(); const layer = host.querySelector('[data-health-layer="facts"]');
    expect(layer.querySelector('[data-tier-status]').textContent).toBe('Not assessed');
    expect(layer.querySelector('[data-tier-complete]').textContent).toBe('—');
    expect(layer.querySelector('[data-tier-confirmed]').textContent).toBe('—');
    expect(layer.querySelector('[data-tier-errors]').textContent).toBe('—');
});
it('summarizes all four Tier 2 checks independently of Tier 1', () => {
    tierViewport(); const facts = Object.fromEntries(['shot_facts', 'game_summaries', 'on_ice', 'units']
        .map(key => [key, { total: 100, assessed: 100, complete: 90, pass: 80, fail: 5 }]));
    mount({ pregame: pregame({ tier_two: { total: 100, complete_games: 85, facts, monitors: {} } }) });
    const layer = host.querySelector('[data-health-layer="facts"]');
    expect(layer.querySelector('[data-tier-complete]').textContent).toBe('85%');
    expect(layer.querySelector('[data-tier-confirmed]').textContent).toBe('80%');
    expect(layer.querySelector('[data-tier-errors]').textContent).toBe('5%');
});
it('distinguishes an executing source checker from queued source work', async () => {
    tierViewport(); const data = ingestion({ monitors: { pbp: { enabled: true, status: 'queued', workers: 0 } } });
    mount({ pregame: pregame({ tier_one: data }) });
    const status = () => host.querySelector('[data-health-layer="sources"] [data-tier-status]').textContent;
    expect(status()).toBe('Queued');
    props.pregame.tier_one.monitors.pbp = { enabled: true, status: 'checking', workers: 1 }; await nextTick();
    expect(status()).toBe('Checking');
});
it('removes the responsive tier listener when leaving the workspace', () => {
    const viewport = tierViewport(); mount(); const listener = viewport.media.addEventListener.mock.calls[0][1];
    app.unmount(); app = null;
    expect(viewport.media.removeEventListener).toHaveBeenCalledWith('change', listener);
});
it('associates each mobile tier control with its own accessible animated region', () => {
    tierViewport(); mount(); const toggle = button('Expand Tier 1 – External Ingestion');
    expect(toggle.getAttribute('aria-controls')).toBe('pregame-tier-sources');
    expect(toggle.querySelector('svg').classList.contains('motion-reduce:transition-none')).toBe(true);
    expect(host.querySelector('#pregame-tier-sources').classList.contains('motion-reduce:transition-none')).toBe(true);
});
it('shows three tiers without using source health for the stored headline', () => {
    mount({ pregame: pregame({ data_health: { completeness: { complete_pct: .2 }, layers: fourLayers() } }) });
    expect(host.querySelectorAll('[data-health-layer]')).toHaveLength(3);
    expect(host.querySelector('[data-health-complete]').textContent).toBe('100%');
    expect(host.querySelector('[data-health-layer="sources"] [data-tier-complete]').textContent).toBe('100%');
    expect(host.querySelector('[data-health-layer="hygiene"]').textContent).toContain('Pregame Hygiene');
});
it('opens only the selected layer findings from its own inspect action', async () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers() } }) });
    await click('Inspect Tier 1 – External Ingestion health');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-workspace')).toBe('true');
    expect(host.querySelector('[aria-label="Shared data findings"]')).toBeNull();
});
it('keeps unknown calculated reference evidence visible without lowering stored coverage', async () => {
    const layers = fourLayers();
    layers.calculated = healthLayerData({ complete_games: 99, complete_pct: 99, unknown_games: 1, unknown_days: 1,
        reasons: { comparison_evidence: { games: 1, samples: [{ ...dataGap('unknown', 2026020001), layer: 'calculated' }] } } });
    mount({ pregame: pregame({ data_health: { layers } }) });
    expect(host.querySelector('[data-health-complete]').textContent).toBe('100%');
    await click('Inspect Tier 3 – Pregame Hygiene health');
    expect(host.querySelector('[aria-label="Shared data findings"]').textContent).toContain('Comparison availability is unknown');
});
it('does not pretend a context rebuild repairs a missing raw source', async () => {
    mount({ pregame: pregame({ counts_checked_at: 'current', data_health: { layers: fourLayers() } }) });
    await click('Inspect Tier 1 – External Ingestion health');
    expect(host.querySelector('[data-tier-one-detail]')).not.toBeNull();
    expect(button('Rebuild this game · Sep2026')).toBeUndefined();
});
it('passes the selected ingestion item and season to the existing source manager', async () => {
    mount({ pregame: pregame({ counts_checked_at: 'current', data_health: { layers: fourLayers() } }) });
    await click('Inspect Player shifts ingestion');
    expect(mocks.post).not.toHaveBeenCalled();
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-source')).toBe('shifts');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-season')).toBe('20252026');
});
it('allows independent source repair inspection while pregame maintenance is running', async () => {
    mount({ pregame: pregame({ counts_checked_at: 'current', run: { id: 253, status: 'running' }, data_health: { layers: fourLayers() } }) });
    expect(button('Inspect Tier 1 – External Ingestion health').disabled).toBe(false);
    await click('Inspect Tier 1 – External Ingestion health');
    expect(host.querySelector('[data-tier-one-detail]')).not.toBeNull();
});
it('shows actual hygiene area workers instead of duplicating shared layer counts', () => {
    const goals = { available: true, areas: [
        { key: 'players', enrolled: true, worker_limit: 6, workers: [{ state: 'running', server: 'queue', pid: 7, job_id: 'a', task: 'Building context' }] },
    ] };
    mount({ pregame: pregame({ data_health: { layers: fourLayers() }, workstream_goals: goals }),
        pregameActivity: { source_id: 1, workstream_goals: goals } });
    expect(host.querySelector('[data-hygiene-area="players"]').textContent).toContain('1 workers executing');
    expect(host.querySelector('[data-health-layer="inputs"]')).toBeNull();
});
it('keeps layer worker availability distinct from zero observed executions', () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers() } }) });
    expect(host.querySelector('[data-health-layer="hygiene"]').textContent).toContain('Worker activity unavailable');
    expect(host.querySelector('[data-health-layer="hygiene"]').textContent).toContain('— workers executing');
});
it('shows linked source import progress inside the pregame workspace', () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers() }, source_imports: [{ id: 24, game_id: 2026020001, status: 'running' }] }) });
    expect(host.querySelector('[aria-label="Recent source repairs"]').textContent).toContain('Game 2026020001 · Import #24 · Running');
});
it('routes the main review button to the layer that actually needs attention', async () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers() }, tier_one: ingestion({ unassessed: 1 }) }) });
    await click('Review data gaps');
    expect(host.querySelector('[data-tier-one-detail]')).not.toBeNull();
    expect(mocks.post).not.toHaveBeenCalled();
});
it('keeps the open layer and its filtered findings during quiet activity refreshes', async () => {
    mount({ pregame: pregame({ data_health: { layers: fourLayers() } }) });
    await click('Inspect Player shifts ingestion');
    props.pregameActivity = { source_id: 1, layer_activity: { sources: { available: true, workers: [] } } }; await nextTick();
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-source')).toBe('shifts');
});

it('lists all six ingestion items within the original source box', () => {
    mount();
    expect(host.querySelectorAll('[data-health-layer="sources"] [data-ingestion-source]')).toHaveLength(6);
    expect(host.querySelector('[data-health-layer="sources"] h3').textContent).toBe('Tier 1 – External Ingestion');
});
it('keeps ingestion health unavailable rather than borrowing the mixed source percentage', () => {
    mount({ pregame: pregame({ tier_one: null, data_health: { layers: fourLayers() } }) });
    const source = host.querySelector('[data-health-layer="sources"]');
    expect(source.textContent).toContain('Not assessed'); expect(source.textContent).not.toContain('99%');
    expect(source.querySelectorAll('[data-ingestion-source]')).toHaveLength(6);
});
it('labels partial ingestion evidence as confirmed coverage and exposes the unassessed population', () => {
    mount({ pregame: pregame({ tier_one: ingestion({ assessed: 20, unassessed: 80, coverage_pct: 20 }) }) });
    const source = host.querySelector('[data-health-layer="sources"]');
    expect(source.textContent).toContain('20% confirmed'); expect(source.textContent).toContain('80 unassessed');
});
it('opens the first affected historical season rather than defaulting to the newest one', async () => {
    mount({ pregame: pregame({ tier_one: ingestion({ seasons: [
        { season: '20222023', total: 100, assessed: 100, sources: { shifts: { fail: 2 } } },
        { season: '20262027', total: 100, assessed: 100, sources: {} },
    ] }) }) });
    await click('Inspect Player shifts ingestion');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-season')).toBe('20222023');
});
it('prioritizes a known source problem over a different unassessed season', async () => {
    mount({ pregame: pregame({ tier_one: ingestion({ seasons: [
        { season: '20222023', total: 100, assessed: 0, sources: {} },
        { season: '20262027', total: 100, assessed: 100, sources: { shifts: { fail: 1 } } },
    ] }) }) });
    await click('Inspect Player shifts ingestion');
    expect(host.querySelector('[data-tier-one-detail]').getAttribute('data-season')).toBe('20262027');
});
it('retains the header and the other three health layers when ingestion changes', () => {
    mount({ pregame: pregame({ data_health: { latest_context_date: '2026-12-02', layers: fourLayers() } }) });
    expect(host.querySelector('[data-health-complete]').textContent).toBe('100%');
    expect(host.querySelector('[data-health-latest]').textContent).toContain('2026');
    expect([...host.querySelectorAll('[data-health-layer] h3')].slice(1).map(node => node.textContent))
        .toEqual(['Tier 2 – Summarized Facts', 'Tier 3 – Pregame Hygiene']);
});

it('keeps derived processing workers out of the Tier 1 ingestion box', () => {
    mount({ pregame: pregame({ layer_activity: { sources: { available: true, workers: [
        { job: 'BuildNhlShotAttemptFactsJob', state: 'running', task: 'Building shot facts', server: 'queue', pid: 1, job_id: 'a' },
        { job: 'ImportPbpNhlJob', state: 'running', task: 'Importing play-by-play', server: 'queue', pid: 2, job_id: 'b' },
    ] } } }) });
    const source = host.querySelector('[data-health-layer="sources"]');
    expect(source.textContent).toContain('1 workers observed');
    expect(source.textContent).not.toContain('Building shot facts');
});

it('shows shared game repairs independently of any findings drawer', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair()] } : {} }));
    mount(); await settle();
    const row = host.querySelector('[data-game-repair="2026020001"]');
    expect(row.textContent).toContain('TOR @ BOS');
    expect(row.textContent).toContain('Test Skater · Event 388 · Missing PK exposure');
    expect(row.textContent).toContain('3/9 stages');
    expect(host.querySelector('[role="dialog"]')).toBeNull();
});

it('keeps successful import and pending verification distinct', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs')
        ? { games: [gameRepair({ imported: true, status: 'queued', completed_stages: 9 })] } : {} }));
    mount(); await settle();
    const row = host.querySelector('[data-game-repair]');
    expect(row.textContent).toContain('Checks queued');
    expect(row.textContent).toContain('Tier 1 · 0/6 passed · pending');
    expect(row.textContent).not.toContain('Checks passed');
});

it('retains repair progress during quiet polling failures', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair()] } : {} }));
    mount(); await settle();
    mocks.get.mockRejectedValue(new Error('network unavailable'));
    await click('Refresh repairs');
    expect(host.querySelector('[data-game-repair]').textContent).toContain('TOR @ BOS');
    expect(host.querySelector('[aria-label="Game Repairs"]').textContent).toContain('Unable to refresh Game Repairs.');
});

it('shows fresh verification results without a page reload', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    let row = gameRepair();
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [row] } : {} }));
    mount(); await settle();
    row = gameRepair({ imported: true, status: 'passed', completed_stages: 9,
        pregame: { state: 'pending', run_status: 'running', references_ready: false },
        checks: [...Array.from({ length: 6 }, (_, index) => ({ tier: 1, dataset: `source-${index}`, passed: true, issues: [] })),
            ...Array.from({ length: 4 }, (_, index) => ({ tier: 2, dataset: `fact-${index}`, passed: true, issues: [] }))] });
    await click('Refresh repairs');
    expect(host.querySelector('[data-game-repair]')).toBeNull();
    expect(host.querySelector('[aria-label="Game Repairs"]')).toBeNull();
    await click('Completed repairs · 1');
    expect(host.querySelector('[data-game-repair]').textContent).toContain('Source & fact checks passed');
    expect(host.querySelector('[data-game-repair]').textContent).toContain('Tier 2 · 4/4 passed');
    expect(mocks.reload).not.toHaveBeenCalled();
});

it('reopens the exact game and player context from the shared repair list', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair()] }
        : url === '/admin/nhl-game-imports/facts' ? { games: [], focus: { game_id: 2026020001 }, total: 0 } : {} }));
    mount({ pregame: pregame({ tier_two: { seasons: [{ season: '20262027' }], facts: {} } }) }); await settle();
    host.querySelector('[data-game-repair] button').click(); await settle();
    const call = mocks.get.mock.calls.find(([url]) => url === '/admin/nhl-game-imports/facts');
    expect(call[1].params).toMatchObject({ game_id: 2026020001, season: '20262027', player_id: 101, fact_type: 'on_ice' });
    expect(host.querySelector('[aria-label="Game Repairs"]')).not.toBeNull();
});

it('queues a confirmed game repair with a toast and retains the findings drawer', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair()] }
        : url === '/admin/nhl-game-imports/facts' ? { games: [{ game_id: 2026020001, date: '2026-12-01',
            away: 'TOR', home: 'BOS', coverage: 'partial', quality: 'fail', records: 1, issues: [], unchecked: [], issue_count: 0 }],
            focus: { game_id: 2026020001, player_id: 101 }, total: 1 } : {} }));
    mocks.post.mockResolvedValue({ data: { import_run_id: 40, message: 'Game repair accepted.' } });
    mount({ pregame: pregame({ tier_two: { seasons: [{ season: '20262027' }], facts: {} } }) }); await settle();
    host.querySelector('[data-game-repair] button').click(); await settle();
    host.querySelector('[aria-label="Tier 2 fact findings"] [data-game-repair-action]').click(); await settle();
    expect(mocks.post).not.toHaveBeenCalled();
    await click('Confirm repair');
    expect(mocks.post).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/auto-repair', expect.objectContaining({
        game_id: 2026020001, season: '20262027', fact_type: 'on_ice', player_id: 101, event_id: 388, confirmed: true,
    }), expect.any(Object));
    expect(mocks.notify).toHaveBeenCalledWith({ message: 'Game repair accepted.', type: 'success' });
    expect(host.querySelector('[aria-label="Tier 2 fact findings"]')).not.toBeNull();
    expect(host.querySelector('[data-game-repair]')).not.toBeNull();
});

it('shows automatic source and fact repair choices without inventing Full import stages', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({
        automatic: true, phase: 'fact_repair', status: 'waiting', total_stages: 0, completed_stages: 0,
        actions: [{ tier: 1, dataset: 'pbp' }, { tier: 2, dataset: 'on_ice' }],
    })] } : {} }));
    mount(); await settle();
    const row = host.querySelector('[data-game-repair]');
    expect(row.textContent).toContain('Fact repair');
    expect(row.textContent).toContain('Repair #40 · Refresh pbp → Rebuild on_ice');
    expect(row.textContent).not.toContain('Import #40');
    expect(row.querySelector('progress').getAttribute('aria-label')).toBe('Current verification progress');
});


it('moves completed source and pregame repairs into collapsed history', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs')
        ? { games: [gameRepair({ status: 'passed', pregame: { state: 'complete', run_status: 'running' } })] } : {} }));
    mount(); await settle();
    expect(host.querySelector('[data-game-repair]')).toBeNull();
    expect(host.querySelector('[aria-controls="completed-game-repairs"]').getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('[aria-label="Game Repairs"]')).toBeNull();
    expect(host.textContent).not.toContain('Refresh repairs');
    await click('Completed repairs · 1');
    expect(host.querySelector('[data-game-repair]').textContent).toContain('Source & fact checks passed');
    expect(host.querySelector('[aria-controls="completed-game-repairs"]').getAttribute('aria-expanded')).toBe('true');
});

it('hides the entire repair panel when there are no repair records', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [] } : {} }));
    mount(); await settle();
    expect(host.querySelector('[aria-label="Game Repairs"]')).toBeNull();
    expect(host.querySelector('[aria-controls="completed-game-repairs"]')).toBeNull();
    expect(host.textContent).not.toContain('Refresh repairs');
});

it('counts only unresolved games and keeps later passes behind the history control', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [
        gameRepair({ status: 'attention' }),
        gameRepair({ game_id: 2022020543, status: 'passed', matchup: 'LAK @ ARI' }),
    ] } : {} }));
    mount(); await settle();
    expect(host.querySelector('[aria-label="Game Repairs"] h2').textContent).toContain('Game Repairs 1');
    expect(host.querySelector('[data-game-repair="2022020543"]')).toBeNull();
    await click('Completed repairs · 1');
    expect(host.querySelector('[data-game-repair="2022020543"]').textContent).toContain('Source & fact checks passed');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('moves source-passed repairs out of open repairs before pregame finishes', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    const row = gameRepair({ status: 'passed', pregame: { run_id: 253, state: 'blocked', recovering: true, run_status: 'running',
        progress: { stage: 'finalizing', entity: 'team', completed: 64, total: 214, updated_at: '2026-11-26T15:00:00Z' } } });
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [row] } : {} }));
    mount({ pregame: pregame({ workstream_goals: { available: true, areas: [{ key: 'players', worker_limit: 1,
        blockers: [{ nhl_game_id: 2026020001, game_date: '2026-12-01', last_error: 'Historical exposure missing' }] }],
        repair_activity: { available: true, run_id: 253, run_status: 'running',
            games: [{ game_id: 2026020001, game_date: '2026-12-01', state: 'blocked' }], tasks: [] } } }) });
    await settle();
    expect(host.querySelector('[data-game-repair]')).toBeNull();
    await click('Completed repairs · 1');
    expect(host.querySelector('[data-game-repair]').textContent).toContain('Source & fact checks passed');
    expect(host.querySelector('[aria-label="Pregame reference progress"]')).toBeNull();
    host.querySelector('[data-view-pregame-repair]').click(); await settle();
    expect(host.querySelector('[data-hygiene-game="2026020001"] [data-finding-repair-progress]').textContent)
        .toContain('Finalizing team references · 64 / 214 groups');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('retains completed-history disclosure during quiet repair refreshes', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs')
        ? { games: [gameRepair({ status: 'passed', pregame: null })] } : {} }));
    mount(); await settle(); await click('Completed repairs · 1'); await click('Refresh repairs');
    expect(host.querySelector('[aria-controls="completed-game-repairs"]').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('[data-game-repair]')).not.toBeNull();
});

it('keeps a blocked pregame separate from completed source repair history', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs')
        ? { games: [gameRepair({ status: 'passed', pregame: { state: 'blocked', run_status: 'running' } })] } : {} }));
    mount(); await settle();
    expect(host.querySelector('[data-game-repair]')).toBeNull();
    expect(host.querySelector('[aria-controls="completed-game-repairs"]').textContent).toContain('Completed repairs · 1');
});

it('shows a stopped repairs current failed check and opens that dataset directly', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({
        status: 'attention', error: 'Checks still need attention. Inspect the failed source or fact below; unchanged evidence is not retried indefinitely.',
        checks: [{ tier: 2, dataset: 'units', passed: false, issues: ['Player 123 is missing a link for event 269.'] }],
    })] } : url === '/admin/nhl-game-imports/facts' ? { games: [], focus: { game_id: 2026020001 }, total: 0 } : {} }));
    mount({ pregame: pregame({ tier_two: { seasons: [{ season: '20262027' }], facts: {} } }) }); await settle();
    const row = host.querySelector('[data-game-repair]');
    expect(row.textContent).toContain('Stopped · 1 failed check');
    expect(row.textContent).toContain('Player 123 is missing a link for event 269.');
    expect(row.textContent).not.toContain('unchanged evidence is not retried indefinitely');
    expect(row.querySelector('progress')).toBeNull();
    row.querySelector('[data-repair-next-action]').click(); await settle();
    const call = mocks.get.mock.calls.find(([url]) => url === '/admin/nhl-game-imports/facts');
    expect(call[1].params).toMatchObject({ fact_type: 'units', game_id: 2026020001 });
    expect(call[1].params.player_id).toBeUndefined();
    expect(call[1].params.event_id).toBeUndefined();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('retains a real repair execution error instead of replacing it with generic guidance', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs')
        ? { games: [gameRepair({ status: 'failed', error: 'Source repair failed: provider unavailable.' })] } : {} }));
    mount(); await settle();
    expect(host.querySelector('[data-game-repair]').textContent).toContain('Source repair failed: provider unavailable.');
    expect(host.querySelector('[data-repair-next-action]')).not.toBeNull();
});


it('opens the actual stopped source check rather than the original on-ice request', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({
        status: 'attention', checks: [{ tier: 1, dataset: 'boxscore', passed: false, issues: ['Goalie saves need review.'] }],
    })] } : {} }));
    mount(); await settle();
    host.querySelector('[data-repair-next-action]').click(); await settle();
    const detail = host.querySelector('[data-tier-one-detail]');
    expect(detail.dataset.source).toBe('boxscore');
    expect(detail.dataset.game).toBe('2026020001');
    expect(mocks.post).not.toHaveBeenCalled();
});


it('offers confirmed repair directly beside the stopped card findings', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({
        status: 'attention', checks: [{ tier: 2, dataset: 'units', passed: false, issues: ['Missing event link'] }],
    })] } : {} }));
    mount(); await settle();
    const card = host.querySelector('[data-game-repair]');
    const repair = card.querySelector('[data-card-repair]');
    expect(repair.disabled).toBe(false);
    repair.click(); await settle();
    expect(repair.textContent).toBe('Confirm repair');
    expect(mocks.post).not.toHaveBeenCalled();
    repair.click(); await settle();
    expect(mocks.post).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/auto-repair', {
        season: '20262027', game_id: 2026020001, fact_type: 'units', player_id: null, event_id: null,
        reason: 'Missing event link', confirmed: true,
    }, expect.any(Object));
    expect(host.querySelector('[aria-label="Tier 2 fact findings"]')).toBeNull();
    expect(mocks.notify).toHaveBeenCalledWith({ message: 'Queued.', type: 'success' });
});

it.each(['queued', 'running', 'checking', 'waiting', 'waiting_import', 'paused', 'pausing', 'cancelling'])('disables direct card repair during %s work', async status => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({ status })] } : {} }));
    mount(); await settle();
    const repair = host.querySelector('[data-card-repair]');
    expect(repair.disabled).toBe(true);
    repair.click(); await settle();
    expect(mocks.post).not.toHaveBeenCalled();
});

it('does not offer another repair on a passed card', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({ status: 'passed' })] } : {} }));
    mount(); await settle(); await click('Completed repairs · 1');
    expect(host.querySelector('[data-game-repair] [data-card-repair]')).toBeNull();
});

it('requires a separate confirmation after selecting another game card', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [
        gameRepair({ status: 'failed' }), gameRepair({ game_id: 2022020543, season: '20222023', matchup: 'LAK @ ARI', status: 'attention' }),
    ] } : {} }));
    mount(); await settle();
    const repairs = [...host.querySelectorAll('[data-card-repair]')];
    repairs[0].click(); await settle(); repairs[1].click(); await settle();
    expect(repairs[0].textContent).toBe('Repair');
    expect(repairs[1].textContent).toBe('Confirm repair');
    expect(mocks.post).not.toHaveBeenCalled();
    repairs[1].click(); await settle();
    expect(mocks.post).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/auto-repair', expect.objectContaining({
        game_id: 2022020543, season: '20222023', player_id: null, event_id: null,
    }), expect.any(Object));
});

it('clears direct repair confirmation when refreshed work becomes active', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    let status = 'attention';
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({ status })] } : {} }));
    mount(); await settle();
    host.querySelector('[data-card-repair]').click(); await settle();
    status = 'running'; await click('Refresh repairs');
    expect(host.querySelector('[data-card-repair]').disabled).toBe(true);
    status = 'attention'; await click('Refresh repairs');
    expect(host.querySelector('[data-card-repair]').textContent).toBe('Repair');
    expect(mocks.post).not.toHaveBeenCalled();
});

it('shows a failed direct repair request as a toast without losing its card', async () => {
    window.history.replaceState({}, '', `${base}?tab=pregame`);
    mocks.get.mockImplementation(async url => ({ data: url.endsWith('/game-repairs') ? { games: [gameRepair({ status: 'failed' })] } : {} }));
    mocks.post.mockRejectedValue({ response: { data: { message: 'Repair unavailable.' } } });
    mount(); await settle();
    host.querySelector('[data-card-repair]').click(); await settle();
    host.querySelector('[data-card-repair]').click(); await settle();
    expect(mocks.notify).toHaveBeenCalledWith({ message: 'Repair unavailable.', type: 'error' });
    expect(host.querySelector('[data-card-repair]').disabled).toBe(false);
});


const repairExecution = (extra = {}) => ({ state: 'running', run_id: 253, game_id: 2022020673,
    server: 'horizon', pid: 878571, started_at: '2026-11-26T15:00:00Z', attempt: 1, ...extra });
const workerHeaderFixture = (workers = [repairExecution()], sourceWorkers = []) => pregame({
    inventory: sharedInventory(), inventory_activity: [{ source_id: 1, available: true, workers: sourceWorkers },
        { source_id: 2, available: true, workers: [] }],
    workstream_goals: { available: true, areas: [{ key: 'league', name: 'League averages', enrolled: true,
        worker_limit: 1, state: 'working', workers }], repair_activity: { available: true, run_id: 253, tasks: [], games: [] } },
});
it('counts a live repair task in the shared pregame header without legacy job observations', () => {
    mount({ pregame: workerHeaderFixture() });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 1');
});
it('counts the repair task in its owning base source card', () => {
    mount({ pregame: workerHeaderFixture() });
    const sources = host.querySelectorAll('[aria-label="Pregame fact sources"] article');
    expect(sources[0].textContent).toContain('1 workers executing');
    expect(sources[1].textContent).toContain('0 workers executing');
});
it('counts one process once when both execution sources observe it', () => {
    mount({ pregame: workerHeaderFixture([repairExecution()], [repairExecution()]) });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 1');
});
it('combines distinct legacy and repair processes in the shared header', () => {
    mount({ pregame: workerHeaderFixture([repairExecution()], [repairExecution({ pid: 100 })]) });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 2');
});
it('returns the header to zero when repair execution ends between pages', async () => {
    mount({ pregame: workerHeaderFixture() });
    props.pregame.workstream_goals.areas[0].workers = []; await settle();
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 0');
});
it('does not count claimed repair tasks as executing workers', () => {
    mount({ pregame: workerHeaderFixture([repairExecution({ state: 'claimed' })]) });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: 0');
});
it('retains unknown shared totals when supplemental execution evidence is unavailable', () => {
    const data = workerHeaderFixture(); data.inventory_activity[1].available = false;
    mount({ pregame: data });
    expect(host.querySelector('[aria-label="Pregame data health"]').textContent).toContain('Active workers: —');
});


const timingFixture = (extra = {}) => ({ available: true, observed_at: '2026-11-26T16:00:00Z',
    runs: [{ id: 10, source_id: 1, requested_at: '2026-11-26T15:58:00Z', scope: 'full_inputs' }],
    selected: { id: 10, scope: 'full_inputs', status: 'preparing', elapsed_seconds: 120,
        requested_at: '2026-11-26T15:58:00Z', completed_at: null, completed_games: 1, total_games: 2,
        average_seconds: 120, provisional: true },
    games: [{ game_id: 2026020800, date: '2026-11-26', matchup: 'TOR @ BOS', status: 'waiting',
        stage: 'Waiting for shared preparation · history', requested_at: '2026-11-26T15:58:00Z',
        completed_at: null, elapsed_seconds: 120, error: null }], page: 1, pages: 1, ...extra });
async function mountTiming(value = timingFixture()) {
    mount({ pregame: pregame({ build_timings: value }) });
    await click('Pregame');
    return host.querySelector('[data-build-timings]');
}

it('shows full build duration completed games and effective time per game', async () => {
    const panel = await mountTiming();
    expect(panel.querySelector('[data-timing-duration]').textContent).toBe('2m 0s');
    expect(panel.querySelector('[data-timing-count]').textContent).toBe('1 / 2');
    expect(panel.querySelector('[data-timing-average]').textContent).toBe('2m 0s');
    expect(panel.textContent).toContain('Time/game · provisional');
});

it('explains timing waits and the average denominator beside the numbers', async () => {
    const panel = await mountTiming();
    expect(panel.textContent).toContain('Includes queue and dependency waits');
    expect(panel.textContent).toContain('build duration ÷ completed games');
});

it('expands game timing details with an accessible disclosure', async () => {
    await mountTiming();
    expect(host.querySelector('[aria-controls="pregame-timing-games"]').getAttribute('aria-expanded')).toBe('false');
    await click('Game durations');
    expect(host.querySelector('[aria-controls="pregame-timing-games"]').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('[data-timing-game]').textContent).toContain('TOR @ BOS');
    expect(host.querySelector('[data-timing-game]').textContent).toContain('Waiting for shared preparation · history');
    expect(host.querySelector('[data-timing-game]').textContent).toContain('Requested');
    expect(host.querySelector('[data-timing-game]').textContent).toContain('Completed');
});

it('updates timing values from live activity without page navigation', async () => {
    const panel = await mountTiming();
    props.pregameActivity = { source_id: 1, build_timings: timingFixture({ selected: {
        ...timingFixture().selected, elapsed_seconds: 180, average_seconds: 90, completed_games: 2,
        completed_at: '2026-11-26T16:01:00Z', provisional: false, status: 'completed',
    } }) };
    await nextTick();
    expect(panel.querySelector('[data-timing-duration]').textContent).toBe('3m 0s');
    expect(panel.querySelector('[data-timing-average]').textContent).toBe('1m 30s');
    expect(panel.textContent).not.toContain('provisional');
});

it('keeps legacy durations unavailable instead of inventing zero time', async () => {
    const fixture = timingFixture();
    fixture.selected = { ...fixture.selected, elapsed_seconds: null, average_seconds: null, requested_at: null,
        status: 'unavailable', scope: null };
    const panel = await mountTiming(fixture);
    expect(panel.querySelector('[data-timing-duration]').textContent).toBe('—');
    expect(panel.querySelector('[data-timing-average]').textContent).toBe('—');
    expect(panel.textContent).toContain('Legacy build · timing unavailable');
});

it('labels historical context only timing explicitly', async () => {
    const fixture = timingFixture(); fixture.selected.scope = 'context';
    const panel = await mountTiming(fixture);
    expect(panel.querySelector('[data-timing-scope]').textContent).toBe('Historical context only');
});

it('selects build history using the existing read only activity endpoint', async () => {
    await mountTiming(timingFixture({ runs: [...timingFixture().runs, { id: 11, source_id: 1, requested_at: '2026-11-25T12:00:00Z' }] }));
    const select = host.querySelector('[aria-label="Select timed pregame build"]');
    select.value = '11'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/activity`, expect.objectContaining({ params: { timing_run_id: 11, timing_page: 1 } }));
    expect(mocks.post).not.toHaveBeenCalled(); expect(mocks.put).not.toHaveBeenCalled();
});

it('pages per game timings without dispatching any repair work', async () => {
    await mountTiming(timingFixture({ pages: 2 }));
    await click('Game durations'); await click('Next games');
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/activity`, expect.objectContaining({ params: { timing_page: 2 } }));
    expect(mocks.post).not.toHaveBeenCalled();
});

it('shows the migration prerequisite without fabricated timing data', async () => {
    const panel = await mountTiming({ available: false, reason: 'Install the Pregame timing migration.', runs: [], selected: null });
    expect(panel.textContent).toContain('Install the Pregame timing migration.');
    expect(panel.querySelector('[data-timing-duration]')).toBeNull();
});

it('shows per game timing failures without marking the build completed', async () => {
    const fixture = timingFixture(); fixture.games[0].status = 'failed'; fixture.games[0].error = 'Missing source evidence';
    const panel = await mountTiming(fixture);
    await click('Game durations');
    expect(panel.querySelector('[data-timing-game]').textContent).toContain('Missing source evidence');
    expect(panel.querySelector('[data-timing-status]').textContent).toBe('Preparing');
});


it('ignores an old activity response after selecting a different timed build', async () => {
    let resolveOld;
    mocks.get.mockImplementationOnce(() => new Promise(resolve => { resolveOld = resolve; }));
    await mountTiming(timingFixture({ runs: [...timingFixture().runs, { id: 11, source_id: 1, requested_at: '2026-11-25T12:00:00Z' }] }));
    const newer = timingFixture(); newer.selected = { ...newer.selected, id: 11, elapsed_seconds: 540 };
    mocks.get.mockResolvedValue({ data: { source_id: 1, build_timings: newer } });
    const select = host.querySelector('[aria-label="Select timed pregame build"]');
    select.value = '11'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    resolveOld({ data: { source_id: 1, build_timings: timingFixture() } }); await settle();
    expect(host.querySelector('[data-timing-duration]').textContent).toBe('9m 0s');
    expect(mocks.get).toHaveBeenLastCalledWith(`${base}/pregame/activity`, expect.objectContaining({ params: { timing_run_id: 11, timing_page: 1 } }));
});


const optionalTrends = (extra = {}) => ({ available: true, version: 'player_trends_v1', games: [{ game_id: 2026020800,
    date: '2026-11-26', matchup: 'TOR @ BOS', players: 36, complete: 30, partial: 4, failed: 1, queued: 1,
    workers: [], cutoff: '2026-11-26T11:00:00Z' }], ...extra });
async function mountOptionalTrends(value = optionalTrends()) {
    mount({ pregame: pregame({ player_trends: value, data_health: { layers: fourLayers(), hygiene: { complete_pct: 80 } } }) });
    await click('Pregame');
    return host.querySelector('[data-optional-player-trends]');
}

it('keeps optional trend progress distinct from mandatory hygiene percentages', async () => {
    const card = await mountOptionalTrends();
    expect(card.textContent).toContain('Missing trends never block predictions');
    expect(host.querySelector('[data-health-layer="hygiene"] [data-tier-complete]').textContent).toBe('80%');
});
it('starts optional trend disclosure collapsed with accessible controls', async () => {
    const card = await mountOptionalTrends();
    expect(card.querySelector('button[aria-controls="optional-player-trends"]').getAttribute('aria-expanded')).toBe('false');
    card.querySelector('button[aria-controls="optional-player-trends"]').click(); await nextTick();
    expect(card.querySelector('#optional-player-trends').getAttribute('aria-hidden')).toBe('false');
});
it('reports optional player completeness partial failures and queued work', async () => {
    const card = await mountOptionalTrends();
    expect(card.textContent).toContain('30 / 36 complete');
    expect(card.textContent).toContain('1 queued · 4 partial · 1 failed');
});
it('keeps optional workers unknown when observations are unavailable', async () => {
    const card = await mountOptionalTrends();
    expect(card.textContent).toContain('— workers observed');
});
it('opens the existing inspector with the optional trend selection', async () => {
    await mountOptionalTrends();
    mocks.get.mockResolvedValue({ data: { contexts: [], metrics: [], truncated: false,
        player_trends: { available: true, players: [], game_id: 2026020800 } } });
    await click('Inspect trends');
    expect(mocks.get).toHaveBeenCalledWith(`${base}/pregame/inspect`, expect.objectContaining({
        params: { game_id: 2026020800, entity: 'player', metric: 'trends' } }));
    expect(host.textContent).toContain('No saved player trends for this game yet');
});
it('repairs only the selected optional game rather than rebuilding context', async () => {
    const fixture = optionalTrends(); fixture.games[0].queued = 0;
    await mountOptionalTrends(fixture); await click('Repair trends');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/trends/repair`, { game_id: 2026020800 }, expect.anything());
    expect(mocks.post.mock.calls.some(call => call[0].endsWith('/pregame/repair'))).toBe(false);
});
it('shows missing optional storage as a prerequisite without changing normal health', async () => {
    const card = await mountOptionalTrends({ available: false, games: [], reason: 'Install the optional player-trend migration.' });
    expect(card.textContent).toContain('Install the optional player-trend migration');
    expect(host.querySelector('[data-health-layer="hygiene"] [data-tier-complete]').textContent).toBe('80%');
});

async function openTrendFindings(extra = {}) {
    await mountOptionalTrends();
    const payload = { findings_version: 'player_trend_findings_v1', proof: { usage: true, shots: true, deployment: true },
        baseline: { quarter: 2, historical_weight: .5, season_weight: .5, season_through_gp: 21 },
        comparisons: [{ window: 'last_5', metric: 'EV_share_pct', unit: 'percent', recent: 40, baseline: 30,
            sample: { games: 4, toi_seconds: 2400 }, historical_sample: { games: 200, toi_seconds: 120000 }, season_sample: { games: 18, toi_seconds: 10800 } }],
        findings: { usage: [{ key: 'last_5:EV_share_pct', direction: 'increased',
            text: 'EV ice-time share increased from 30% to 40% (+10 percentage points).', evidence: { window: 'last_5', metric: 'EV_share_pct' } }], shots: [], deployment: [] }, ...extra };
    mocks.get.mockResolvedValue({ data: { contexts: [], metrics: [], truncated: false, source_models: [], player_trends: { available: true, cutoff: '2026-11-26T11:00:00Z',
        players: [{ id: 10, player_id: 101, name: 'Test Skater', team_id: 1, status: 'complete', payload }] } } });
    await click('Inspect trends');
    return host.querySelector('[data-player-trend-findings]');
}

it('shows saved plain language findings with the team-game window', async () => {
    const panel = await openTrendFindings();
    expect(panel.textContent).toContain('Last 5 team games · EV ice-time share increased from 30% to 40%');
    expect(panel.textContent).toContain('no prediction or significance rating');
});

it('shows actual appearance and exposure samples for each required baseline component', async () => {
    const panel = await openTrendFindings();
    expect(panel.textContent).toContain('Recent: 4 appearances · 2400 seconds');
    expect(panel.textContent).toContain('Historical: 200 appearances · 120000 seconds');
    expect(panel.textContent).toContain('Season segment: 18 appearances · 10800 seconds');
});

it('does not display an unused historical component as the comparison reference', async () => {
    const panel = await openTrendFindings({ baseline: { quarter: 3, historical_weight: 0, season_weight: 1, season_through_gp: 42 } });
    expect(panel.textContent).not.toContain('Historical:');
    expect(panel.textContent).toContain('Season segment:');
});

it('explains an empty confirmed findings list without claiming no change', async () => {
    const panel = await openTrendFindings({ findings: { usage: [], shots: [], deployment: [] } });
    expect(panel.textContent).toContain('No confirmed comparisons available for findings');
});

it('distinguishes legacy descriptions awaiting preparation from an empty assessment', async () => {
    await openTrendFindings({ findings_version: null });
    expect(host.querySelector('[data-player-trend-findings]')).toBeNull();
    expect(host.textContent).toContain('Findings not prepared yet');
});

it('links deployment finding explanations to the played evidence already displayed', async () => {
    const panel = await openTrendFindings({ findings: { usage: [], shots: [], deployment: [{ key: 'last_10:PP:leading_partners', direction: 'changed',
        text: 'PP leading partners changed (1 new, 1 no longer leading).', evidence: { window: 'last_10', strength: 'PP', field: 'partner_changes' } }] } });
    expect(panel.textContent).toContain('Last 10 team games · PP leading partners changed');
    expect(panel.textContent).toContain('Played partners, shared time and baseline groups are listed below');
});

async function openStoryInspection(categories = {}, extra = {}) {
    const fixture = optionalTrends(); fixture.games[0].stories = { players: 40, complete: 30, partial: 9, failed: 0, queued: 1, workers: [] };
    await mountOptionalTrends(fixture);
    mocks.get.mockResolvedValue({ data: { contexts: [], metrics: [], truncated: false, source_models: [], player_trends: { available: true, players: [], stories: {
        available: true, cutoff: '2026-11-26T11:00:00Z', players: [{ id: 601, player_id: 101, name: 'Story Player',
            status: 'partial', payload: { categories, source_issues: [], ...extra } }] } } } });
    await click('Inspect trends');
    return host.querySelector('[data-pregame-stories]');
}
it('shows separate story completion without changing the core hygiene percentage', async () => {
    const fixture = optionalTrends(); fixture.games[0].stories = { players: 40, complete: 30, partial: 9, failed: 1, queued: 0, workers: [] };
    const card = await mountOptionalTrends(fixture);
    expect(card.querySelector('[data-story-progress]').textContent).toContain('30 / 40 complete');
    expect(host.querySelector('[data-health-layer="hygiene"] [data-tier-complete]').textContent).toBe('80%');
});
it('keeps a story category collapsed with accessible reduced motion disclosure', async () => {
    const panel = await openStoryInspection({ production: { confirmed: true, comparisons: [] } });
    const button = panel.querySelector('button[aria-controls="story-601-production"]');
    expect(button.getAttribute('aria-expanded')).toBe('false');
    button.click(); await nextTick();
    expect(button.getAttribute('aria-expanded')).toBe('true');
    const region = panel.querySelector('#story-601-production');
    expect(region.getAttribute('aria-hidden')).toBe('false');
    expect(region.className).toContain('motion-reduce:transition-none');
});
it('shows zero production values and actual samples instead of dashes', async () => {
    const panel = await openStoryInspection({ production: { confirmed: true, comparisons: [{ metric: 'g', window: 'last_5',
        unit: 'per_appearance', recent: 0, baseline: 0.3, signed_change: -0.3, sample: { games: 4 } }] } });
    expect(panel.querySelector('tbody').textContent).toContain('0');
    expect(panel.querySelector('tbody').textContent).toContain('0.3');
    expect(panel.querySelector('tbody').textContent).toContain('4');
});
it('keeps unknown calendar evidence explicit without implying a hometown matchup', async () => {
    const panel = await openStoryInspection({ calendar: { confirmed: true, birthday: null, hometown: null, birth_country: null,
        debut_anniversary: null, unavailable: { venue_connection: 'verified_venue_location_unavailable' } } });
    expect(panel.textContent).toContain('Birthday: Unknown');
    expect(panel.textContent).toContain('Hometown: Unknown');
    expect(panel.textContent).toContain('Verified venue location unavailable');
});
it('labels lineup return withdrawal as saved evidence without requesting predictions', async () => {
    const panel = await openStoryInspection({ availability: { confirmed: true, selection: 'scratch', evidence_state: 'projected',
        return_status: 'withdrawn', old_role: { line_key: 'F1', power_play_unit: 1 }, new_role: { line_key: 'SCR' } } });
    expect(panel.textContent).toContain('Injury return: Withdrawn');
    expect(panel.textContent).toContain('F1 → SCR');
    expect(mocks.post).not.toHaveBeenCalled();
});
it('shows unconfirmed goalie scoring and its model instead of inventing GSAx', async () => {
    const panel = await openStoryInspection({ goalies: { confirmed: true, comparisons: [], gsax: { model_id: 8,
        reason: 'incomplete_scored_history', comparisons: [] } } });
    expect(panel.textContent).toContain('GSAx · Model 8');
    expect(panel.textContent).toContain('Incomplete scored history');
});
it('disables a duplicate repair while story work is queued', async () => {
    const fixture = optionalTrends(); fixture.games[0].queued = 0;
    fixture.games[0].stories = { players: 40, complete: 0, partial: 0, failed: 0, queued: 40, workers: [] };
    const card = await mountOptionalTrends(fixture);
    const repair = [...card.querySelectorAll('button')].find(button => button.textContent.trim() === 'Repair trends');
    expect(repair.disabled).toBe(true);
});

it('routes the milestone inspector repair through the existing version-scoped admin action', async () => {
    mount(); await click('Context inspector'); await fill('[aria-label="NHL game ID"]', '2026020800');
    const metric = host.querySelector('[aria-label="Context metric"]'); metric.value = 'trends'; metric.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
    mocks.get.mockResolvedValueOnce({ data: { contexts: [], metrics: [], player_trends: { available: true, players: [],
        milestones: { game_id: 2026020800, cutoff: null, players: [] } } } });
    await submit(); expect(host.querySelector('[data-player-milestones]')).not.toBeNull();
    await click('Prepare milestones');
    expect(mocks.post).toHaveBeenCalledWith(`${base}/pregame/trends/repair`, { game_id: 2026020800, version: 'player_milestones_v1' }, expect.any(Object));
});
