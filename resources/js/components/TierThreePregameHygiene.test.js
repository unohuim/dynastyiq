/* @vitest-environment jsdom */
import { afterEach, expect, it } from 'vitest';
import { createApp, h, nextTick, reactive, ref } from 'vue';
import Hygiene from './TierThreePregameHygiene.vue';

let app;
let root;

it('shows the exact upstream source and game without offering a downstream repair', async () => {
    const { props } = await mount();
    const sample = props.health.areas[0].families[0].cells[0].samples[0];
    sample.dependency = { state: 'blocked', sources: [{ tier: 2, dataset: 'on_ice', game_id: 2025020002, state: 'queued' }] };
    await nextTick(); await openFamily();
    expect(root.querySelector('[data-hygiene-dependency]').textContent).toContain('2025020002');
    expect(root.querySelector('[data-hygiene-dependency]').textContent).toContain('Priority check requested by Tier 3');
    expect([...root.querySelectorAll('button')].some(node => node.textContent === 'Repair this game')).toBe(false);
});

it('explains that a paused source must be played rather than silently enabling it', async () => {
    const { props, events } = await mount();
    props.health.areas[0].families[0].cells[0].samples[0].dependency = { state: 'blocked', sources: [{ tier: 1, dataset: 'pbp', game_id: 2025020002, state: 'paused' }] };
    await nextTick(); await openFamily();
    expect(root.querySelector('[data-hygiene-dependency]').textContent).toContain('press Play on this source');
    expect(events).toEqual([]);
});

it('shows local calculation checks independently of confirmed counts', async () => {
    const { props } = await mount();
    props.health.areas[0].families[0].cells[0].calculation_checked = 8;
    await nextTick(); await openFamily();
    expect(root.querySelector('[data-hygiene-cell]').textContent).toContain('8 calculation checked');
    expect(root.querySelector('[data-hygiene-area="players"] [data-metric="confirmed"]').textContent).toBe('50%');
});

it('retains existing values while dependency evidence is pending', async () => {
    const { props } = await mount();
    props.health.areas[0].families[0].cells[0].samples[0].dependency = { state: 'unknown', sources: [] };
    await nextTick(); await openFamily();
    expect(root.textContent).toContain('Dependency proof pending; existing values are retained');
});
async function mount(extra = {}) {
    root = document.createElement('div'); document.body.append(root);
    const events = [];
    const sample = { game_id: 2025020001, date: '2025-10-10', source_model_id: 1, team_id: 10, player_id: 101,
        window: 'l10', strength: 'EV', metric: 'sat_per_60', cause: 'Stored arithmetic or bounds failed' };
    const cell = { window: 'l10', strength: 'EV', total: 10, present: 8, pass: 5, fail: 2, unknown: 3, blocked: 1, samples: [sample] };
    const area = { key: 'players', name: 'Skaters', total: 10, present: 8, pass: 5, fail: 2, unknown: 3,
        complete_pct: 80, confirmed_pct: 50, families: [{ key: 'attempts', name: 'Shot attempts', ...cell, cells: [cell] }], not_captured: ['TOI share'] };
    const props = reactive({ health: { version: 1, areas: [area] }, goals: { available: true, areas: [
        { key: 'players', enrolled: true, worker_limit: 3, state: 'queued', remaining: 5, workers: [] },
    ] }, pilotId: 1, busy: false, confirmation: null,
    onPlay: () => events.push(['play']), onPause: () => events.push(['pause']), onRefresh: () => events.push(['refresh']),
    onMilestoneRepair: value => events.push(['milestone-repair', value]), onAllocate: value => events.push(['allocate', value]), onRepair: value => events.push(['repair', value.game_id]),
    onNavigate: value => events.push(['navigate', value]),
    ...extra });
    const component = ref(null);
    app = createApp({ render: () => h(Hygiene, { ...props, ref: component }) }); app.mount(root); await nextTick();
    const button = text => [...root.querySelectorAll('button')].find(node => node.getAttribute('aria-label') === text || node.textContent.trim() === text);
    return { props, events, button, sample, openRepair: gameId => component.value.openRepair(gameId) };
}
afterEach(() => { app?.unmount(); root?.remove(); app = null; root = null; });
async function openFamily() {
    root.querySelector('[aria-label="Expand Skaters details"]')?.click(); await nextTick();
    root.querySelector('[data-hygiene-family] button').click(); await nextTick();
}

it('does not render detailed cells until a family is expanded', async () => {
    await mount(); expect(root.querySelector('[data-hygiene-cell]')).toBeNull();
    await openFamily(); expect(root.querySelector('[data-hygiene-cell]')).not.toBeNull();
});
it('does not call unavailable activity zero executing workers', async () => {
    await mount({ activityAvailable: false });
    expect(root.querySelector('[data-hygiene-area="players"]').textContent).toContain('— workers executing');
    expect(root.querySelector('[data-hygiene-area="players"] [data-source-status]').textContent).toBe('Worker activity unavailable');
});
it('offers a fact-inspection action when participant coverage is unverified', async () => {
    let inspected = false;
    const { button } = await mount({ health: { version: 1, population_unknown_games: 2 }, onFacts: () => { inspected = true; } });
    button('Inspect participant facts').click(); expect(inspected).toBe(true);
});
it('describes calculation pause semantics on the shared controls', async () => {
    const { button } = await mount();
    expect(button('Pause Skaters monitoring').title).toBe('Finish claimed calculation pages and pause new area assignments');
});
it('does not describe a source blocker as a scheduled retry', async () => {
    const { props } = await mount(); props.goals.areas[0].state = 'blocked'; await nextTick();
    expect(root.querySelector('[data-hygiene-area="players"] [data-source-status]').textContent).toBe('Blocked — inspect findings');
});
it('opens error findings without navigating to another tier when its error percentage is pressed', async () => {
    await mount(); root.querySelector('[data-hygiene-area="players"] [data-metric="errors"]').click(); await nextTick();
    expect(root.querySelector('[aria-label="Collapse Skaters details"]').getAttribute('aria-expanded')).toBe('true');
    expect(root.querySelector('[data-hygiene-findings]').textContent).toContain('Errors');
    expect(root.querySelector('[data-hygiene-family] button').getAttribute('aria-expanded')).toBe('false');
});

it('shows six independent area headers', async () => {
    await mount(); expect(root.querySelectorAll('[data-hygiene-area]')).toHaveLength(6);
});
it('replaces the value check population with an actionable blocker count', async () => {
    await mount(); expect(root.querySelector('[data-hygiene-area="players"] header').textContent).toContain('Blockers');
    expect(root.querySelector('[data-hygiene-area="players"] header').textContent).not.toContain('Value checks');
});
it('uses the shared default collapsed area disclosure', async () => {
    const { button } = await mount(); expect(button('Expand Skaters details').getAttribute('aria-expanded')).toBe('false');
});
it('expands area details on explicit interaction', async () => {
    const { button } = await mount(); button('Expand Skaters details').click(); await nextTick();
    expect(button('Collapse Skaters details').getAttribute('aria-expanded')).toBe('true');
});
it('shows captured coverage separately from quality', async () => {
    await mount(); const header = root.querySelector('[data-hygiene-area="players"] header');
    expect(header.querySelector('[data-metric="complete"]').textContent).toBe('80%');
    expect(header.querySelector('[data-metric="confirmed"]').textContent).toBe('50%');
});
it('reports error checks as their own percentage', async () => {
    await mount(); expect(root.querySelector('[data-hygiene-area="players"] [data-error-percentage]').textContent).toBe('20%');
});
it('emits play all only when explicitly pressed', async () => {
    const { events, button } = await mount(); expect(events).toEqual([]); button('Play all').click(); expect(events).toEqual([['play']]);
});
it('emits pause all independently', async () => {
    const { events, button } = await mount(); button('Pause all').click(); expect(events).toEqual([['pause']]);
});
it('requests assessment without implying a calculation run', async () => {
    const { events, button } = await mount(); button('Refresh assessment').click(); expect(events).toEqual([['refresh']]);
});
it('emits an area pause as zero allocation', async () => {
    const { events, button } = await mount(); button('Pause Skaters monitoring').click();
    expect(events).toEqual([['allocate', { area: 'players', limit: 0 }]]);
});
it('emits a changed worker allocation', async () => {
    const { events } = await mount(); const input = root.querySelector('[aria-label="Skaters hygiene workers"]');
    input.value = '6'; input.dispatchEvent(new Event('change')); expect(events).toEqual([['allocate', { area: 'players', limit: 6 }]]);
});
it('disables controls while the parent request is active', async () => {
    const { button } = await mount({ busy: true }); expect(button('Play all').disabled).toBe(true);
    expect(root.querySelector('[aria-label="Skaters hygiene workers"]').disabled).toBe(true);
});
it('does not allow controls without the existing operational schema', async () => {
    const { button } = await mount({ goals: { available: false, areas: [] } }); expect(button('Play all').disabled).toBe(true);
});
it('keeps absent assessments unknown rather than zero', async () => {
    await mount({ health: {} }); expect(root.querySelector('[data-hygiene-checked]').textContent).toBe('— / — checked');
    expect(root.querySelector('[data-metric="complete"]').textContent).toBe('—');
});
it('shows unsupported builder values explicitly', async () => {
    await mount(); expect(root.textContent).toContain('Not captured: TOI share');
});
it('represents a legacy maintenance dependency with a compact waiting status', async () => {
    await mount({ goals: { available: true, legacy_active: true, areas: [] } });
    expect(root.querySelector('[data-hygiene-waiting]').textContent).toBe('Waiting');
});
it('shows metric window and strength cells', async () => {
    await mount(); await openFamily(); expect(root.querySelector('[data-hygiene-cell]').textContent).toContain('l10 · EV');
});
it('identifies the affected player game and metric', async () => {
    await mount(); await openFamily(); const cell = root.querySelector('[data-hygiene-cell]');
    expect(cell.textContent).toContain('2025020001 · Player 101 · sat_per_60');
});
it('emits a game repair request for parent confirmation', async () => {
    const { button, events } = await mount(); await openFamily(); button('Repair this game').click(); expect(events).toEqual([['repair', 2025020001]]);
});
it('renders the explicit second repair confirmation', async () => {
    const { button } = await mount({ confirmation: 2025020001 }); await openFamily(); expect(button('Confirm repair this game')).toBeDefined();
});
it('prevents a pilot repair of supplemental source evidence', async () => {
    const { props, button } = await mount(); await openFamily(); props.health.areas[0].families[0].cells[0].samples[0].source_model_id = 2; await nextTick();
    expect(button('Repair this game')).toBeUndefined(); expect(root.textContent).toContain('Supplemental source');
});
it('directs historical source blockers to the underlying source tiers', async () => {
    const { props, button } = await mount(); await openFamily(); props.health.areas[0].families[0].cells[0].samples[0].cause = 'Historical source facts are incomplete'; await nextTick();
    expect(button('Repair this game')).toBeUndefined(); expect(root.textContent).toContain('Tier 1/2 source evidence');
});
it('does not offer a rebuild for unsupported builder metrics', async () => {
    const { props, button } = await mount(); await openFamily(); props.health.areas[0].families[0].cells[0].samples[0].unsupported = true; await nextTick();
    expect(button('Repair this game')).toBeUndefined(); expect(root.textContent).toContain('Builder support is required');
});
it('retains family disclosure choices through health refreshes', async () => {
    const { props } = await mount(); const toggle = root.querySelector('[data-hygiene-family] button'); toggle.click(); await nextTick();
    props.health = { ...props.health, confirmed_pct: 60 }; await nextTick(); expect(toggle.getAttribute('aria-expanded')).toBe('true');
});
it('supports strength filtering without network requests', async () => {
    const { props, events } = await mount(); await openFamily(); const family = props.health.areas[0].families[0];
    family.cells.push({ ...family.cells[0], strength: 'PP' }); await nextTick();
    const select = root.querySelector('[aria-label="Skaters strength"]'); select.value = 'PP'; select.dispatchEvent(new Event('change')); await nextTick();
    expect(root.querySelectorAll('[data-hygiene-cell]')).toHaveLength(1); expect(root.querySelector('[data-hygiene-cell]').textContent).toContain('PP');
    expect(events).toEqual([]);
});
it('shows actual worker identity within its area', async () => {
    const { props } = await mount(); props.goals.areas[0].workers = [{ task_id: 9, game_id: 2025020001, game_date: '2025-10-10', server: 'queue', pid: 17 }]; await nextTick();
    expect(root.querySelector('[data-hygiene-area="players"]').textContent).toContain('queue / 17');
});

it('shows overall complete confirmed and error percentages as compact numbers', async () => {
    await mount({ health: { version: 2, complete_pct: 98.5, confirmed_pct: 60, error_pct: 1.5 } });
    expect(root.querySelector('[data-hygiene-summary-complete]').textContent).toBe('98.5%');
    expect(root.querySelector('[data-hygiene-summary-confirmed]').textContent).toBe('60%');
    expect(root.querySelector('[data-hygiene-summary-errors]').textContent).toBe('1.5%');
});

it('retains zero percentages instead of replacing them with unknown values', async () => {
    await mount({ health: { version: 2, complete_pct: 0, confirmed_pct: 0, error_pct: 0 } });
    expect(root.querySelector('[data-hygiene-summary-errors]').textContent).toBe('0%');
    expect(root.querySelector('[data-hygiene-summary-confirmed]').textContent).toBe('0%');
});

it('does not manufacture overall percentages from partially assessed rows', async () => {
    const { props } = await mount();
    props.health = { ...props.health, assessment_complete: false, complete_pct: null, confirmed_pct: null, error_pct: null };
    await nextTick();
    expect(root.querySelector('[data-hygiene-summary-complete]').textContent).toBe('—');
    expect(root.querySelector('[data-hygiene-summary-confirmed]').textContent).toBe('—');
    expect(root.querySelector('[data-hygiene-summary-errors]').textContent).toBe('—');
});

it('shows checked games without explanatory assessment paragraphs', async () => {
    await mount({ health: { version: 2, assessed_games: 140, eligible_games: 5698 } });
    expect(root.querySelector('[data-hygiene-checked]').textContent).toBe('140 / 5,698 checked');
    expect(root.textContent).not.toContain('Metric cards describe assessed checks');
});

it('labels partial percentages as applying only to assessed games', async () => {
    await mount({ health: { version: 2, assessment_complete: false, assessed_games: 38, eligible_games: 5798,
        areas: [{ key: 'players', total: 10, present: 8, pass: 7, complete_pct: 80, confirmed_pct: 70 }] } });
    expect(root.querySelector('[data-hygiene-assessment]').textContent).toContain('Percentages: assessed games only');
    expect(root.querySelector('[data-hygiene-checked]').textContent).toContain('38 / 5,798');
});

it('shows saved assessment failure and partial entity progress without changing worker counts', async () => {
    const { props } = await mount({ assessment: { status: 'failed', current_game_id: 2025020475,
        checked_entities: 4, last_failure_at: '2026-12-18T13:37:26Z' } });
    const status = root.querySelector('[data-hygiene-assessment]');
    expect(status.textContent).toContain('Failed · progress saved');
    expect(status.textContent).toContain('2025020475 · 4 entities checked');
    expect(status.textContent).toContain('Last failure');
    const workers = root.querySelector('[data-hygiene-workers]').textContent;
    props.assessment = { ...props.assessment, status: 'queued' }; await nextTick();
    expect(status.textContent).toContain('Checking');
    expect(status.textContent).toContain('Last failure');
    expect(root.querySelector('[data-hygiene-workers]').textContent).toBe(workers);
});

it('shows the number of active area workers in the summary', async () => {
    const { props } = await mount();
    props.goals.areas[0].workers = [{ task_id: 1 }, { task_id: 2 }]; await nextTick();
    expect(root.querySelector('[data-hygiene-workers]').textContent).toBe('2 workers');
});

it('keeps unavailable worker activity unknown in the summary', async () => {
    await mount({ activityAvailable: false });
    expect(root.querySelector('[data-hygiene-workers]').textContent).toBe('— workers');
});

it('renders participant issues as an actionable number and disables zero issue inspection', async () => {
    const { props } = await mount({ health: { version: 2, population_unknown_games: 1 } });
    expect(root.querySelector('[data-hygiene-participants]').textContent).toBe('1 participant issue');
    props.health.population_unknown_games = 0; await nextTick();
    expect(root.querySelector('[data-hygiene-participants]').disabled).toBe(true);
});

it('removes operational and confirmation prose from the summary', async () => {
    await mount({ health: { version: 1, quality_scope: 'Dependency confirmation is being updated.' } });
    expect(root.textContent).not.toContain('Dependency confirmation is being updated');
    expect(root.textContent).not.toContain('Allocations share existing projections workers');
    expect(root.textContent).not.toContain('Workers maintain Sep2026');
    expect(root.querySelector('[data-hygiene-summary] p')).toBeNull();
});

it('shows operational blockers even when the calculated value error percentage is zero', async () => {
    const { props } = await mount();
    props.goals.areas[0].counts = { blocked: 4, failed: 0 };
    props.health.areas[0].fail = 0; await nextTick();
    expect(root.querySelector('[data-metric="blockers"]').textContent).toBe('4');
    expect(root.querySelector('[data-metric="errors"]').disabled).toBe(true);
});

it('shows individual blockers only after their count is selected', async () => {
    const { props } = await mount();
    props.goals.areas[0].blockers = [{ id: 1, nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: 'Shot strength lacks matching player exposure in this historical game.' }];
    await nextTick(); expect(root.querySelector('[data-hygiene-findings]')).toBeNull();
    root.querySelector('[data-metric="blockers"]').click(); await nextTick();
    expect(root.querySelector('[data-hygiene-findings]').textContent).toContain('2022020120');
});

it('navigates only after an individual blocker is selected and retains its game and area', async () => {
    const { props, events } = await mount();
    props.goals.areas[0].blockers = [{ id: 1, nhl_game_id: 2022020120, last_error: 'Shot strength lacks matching player exposure in this historical game.' }];
    await nextTick(); root.querySelector('[data-metric="blockers"]').click(); await nextTick();
    expect(events).toEqual([]);
    root.querySelector('[data-hygiene-finding]').click();
    expect(events[0][0]).toBe('navigate');
    expect(events[0][1]).toMatchObject({ tier: 2, dataset: 'on_ice', game_id: 2022020120, origin: { area: 'players' } });
});

it('does not guess a dataset for a generic operational prerequisite', async () => {
    const { props, events } = await mount();
    props.goals.areas[0].blockers = [{ id: 1, nhl_game_id: 2022020120, last_error: 'A source or prerequisite task needs repair for this game.' }];
    await nextTick(); root.querySelector('[data-metric="blockers"]').click(); await nextTick();
    root.querySelector('[data-hygiene-finding]').click();
    expect(events[0][1]).toMatchObject({ tier: 2, dataset: '', game_id: 2022020120 });
});

async function openRepair(finding = {}) {
    const mounted = await mount();
    mounted.props.goals.areas[0].blockers = [{ id: 1, nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: 'Missing historical exposure.', ...finding }];
    mounted.props.goals.repair_activity = { available: true, run_id: 253, run_status: 'running', truncated: false,
        games: [{ game_id: 2022020120, game_date: '2022-10-27', state: 'blocked', context_saved: false }],
        tasks: [{ task_id: 1, area: 'players', kind: 'game', game_id: 2022020120, game_date: '2022-10-27',
            state: 'blocked', reason: 'Missing historical exposure.', worker_limit: 1 }] };
    await nextTick(); root.querySelector('[data-metric="blockers"]').click(); await nextTick();
    return { ...mounted, panel: () => root.querySelector('[data-hygiene-repair-workers]') };
}

it('places repair workers after the expanded findings and before metric window filters', async () => {
    const { panel } = await openRepair();
    const findings = root.querySelector('[data-hygiene-findings]');
    const filters = root.querySelector('[aria-label="Skaters time window"]');
    expect(Boolean(findings.compareDocumentPosition(panel()) & Node.DOCUMENT_POSITION_FOLLOWING)).toBe(true);
    expect(Boolean(panel().compareDocumentPosition(filters) & Node.DOCUMENT_POSITION_FOLLOWING)).toBe(true);
    expect(panel().textContent).toContain('Worker #253');
});

it('does not show the repair worker panel before blockers are opened', async () => {
    await mount(); expect(root.querySelector('[data-hygiene-repair-workers]')).toBeNull();
});

it('shows the saved blocking reason when no repair worker is executing', async () => {
    const { panel } = await openRepair();
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Blocked');
    expect(panel().querySelector('[data-repair-reason]').textContent).toBe('Missing historical exposure.');
    expect(panel().querySelector('[data-repair-executing]').textContent).toBe('0 executing');
});

it('shows prerequisite workers from another area only for the selected repair game', async () => {
    const { props, panel } = await openRepair();
    props.goals.areas.push({ key: 'league', workers: [
        { task_id: 10, run_id: 253, game_id: 2022020120, game_date: '2022-10-27', state: 'running', server: 'repair-host', pid: 42,
            task: 'Preparing repaired game references', work_progress: { percent: 25, label: '25 / 100 entities processed' } },
        { task_id: 11, run_id: 253, game_id: 2022020999, game_date: '2023-03-01', state: 'running', server: 'unrelated-host', pid: 99, task: 'Unrelated league task' },
    ] });
    await nextTick();
    expect(panel().querySelectorAll('[data-repair-worker]')).toHaveLength(1);
    expect(panel().textContent).toContain('Preparing repaired game references');
    expect(panel().textContent).toContain('repair-host / 42');
    expect(panel().textContent).toContain('25 / 100 entities processed');
    expect(panel().querySelector('[role="progressbar"]').getAttribute('aria-valuenow')).toBe('25');
    expect(panel().textContent).not.toContain('unrelated-host');
});

it('excludes workers from another context run even for the same game', async () => {
    const { props, panel } = await openRepair();
    props.goals.areas[0].workers = [{ task_id: 10, run_id: 227, game_id: 2022020120, state: 'running', server: 'old-run', pid: 42 }];
    await nextTick(); expect(panel().querySelectorAll('[data-repair-worker]')).toHaveLength(0);
});

it('includes shared date reference workers but excludes other dates', async () => {
    const { props, panel } = await openRepair();
    props.goals.areas.push({ key: 'league', workers: [
        { task_id: 10, run_id: 253, game_id: null, game_date: '2022-10-27', state: 'running', server: 'shared-date', pid: 42, task: 'Updating league averages' },
        { task_id: 11, run_id: 253, game_id: null, game_date: '2022-10-28', state: 'running', server: 'other-date', pid: 43 },
    ] });
    await nextTick(); expect(panel().textContent).toContain('shared-date');
    expect(panel().textContent).not.toContain('other-date');
});

it('shows source repair workers for the affected game without importing other games activity', async () => {
    const { props, panel } = await openRepair();
    props.sourceActivity = { available: true, workers: [
        { job_id: 'fix-1', run_id: 599, game_id: 2022020120, state: 'running', server: 'source-host', pid: 8, task: 'Rebuilding on-ice summaries' },
        { job_id: 'fix-2', game_id: 2022020999, state: 'running', server: 'unrelated-source', pid: 9, task: 'Importing play-by-play' },
    ] };
    await nextTick(); expect(panel().textContent).toContain('Rebuilding on-ice summaries');
    expect(panel().textContent).not.toContain('unrelated-source');
});

it('shows a recorded historical dependency worker without treating that source as another context repair', async () => {
    const { props, panel } = await openRepair({ dependency: { state: 'blocked', sources: [{ tier: 2, dataset: 'on_ice', game_id: 2022020009 }] } });
    props.sourceActivity = { available: true, workers: [{ job_id: 'historical-fix', game_id: 2022020009,
        state: 'running', server: 'history-host', pid: 44, task: 'Rebuilding historical on-ice summaries' }] };
    await nextTick(); expect(panel().textContent).toContain('Rebuilding historical on-ice summaries');
    expect(panel().querySelector('[data-repair-updated]').textContent).toBe('0 / 1 games updated');
});

it('counts a matching worker once when shared telemetry repeats its host and process', async () => {
    const { props, panel } = await openRepair();
    const worker = { task_id: 1, run_id: 253, game_id: 2022020120, state: 'running', server: 'shared-host', pid: 42, task: 'Updating players' };
    props.goals.areas[0].workers = [worker];
    props.sourceActivity = { available: true, workers: [worker] };
    await nextTick(); expect(panel().querySelectorAll('[data-repair-worker]')).toHaveLength(1);
    expect(panel().querySelector('[data-repair-executing]').textContent).toBe('1 executing');
});

it('does not count a queued delivery as an executing repair worker', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.tasks[0].state = 'claimed';
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Queued');
    expect(panel().querySelector('[data-repair-executing]').textContent).toBe('0 executing');
});

it('shows zero allocation as the reason a queued repair is paused', async () => {
    const { props, panel } = await openRepair();
    Object.assign(props.goals.repair_activity.tasks[0], { state: 'pending', worker_limit: 0 });
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Paused');
    expect(panel().querySelector('[data-repair-reason]').textContent).toContain('allocation is 0');
});

it.each(['paused', 'pausing', 'stopped'])('reflects an intentionally %s maintenance run in the repair panel', async status => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.run_status = status;
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent.toLowerCase()).toBe(status);
});

it('shows the actual run failure reason rather than silently calling the repair queued', async () => {
    const { props, panel } = await openRepair();
    Object.assign(props.goals.repair_activity, { run_status: 'failed', run_reason: 'Task inventory is incomplete.' });
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Blocked');
    expect(panel().querySelector('[data-repair-reason]').textContent).toBe('Task inventory is incomplete.');
});

it('retains the selected repair as it finishes and disappears from the blockers list', async () => {
    const { props, panel } = await openRepair();
    props.goals.areas[0].blockers = [];
    props.goals.repair_activity.games[0].state = 'complete';
    props.goals.repair_activity.games[0].context_saved = true;
    props.goals.repair_activity.tasks[0].state = 'complete';
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Finished');
    expect(panel().querySelector('[data-repair-updated]').textContent).toBe('1 / 1 games updated');
});

it('does not call a source repair finished before pregame context and comparisons are saved', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.games[0].state = 'complete';
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).not.toBe('Finished');
});

it('preserves unavailable worker evidence as unknown instead of showing zero', async () => {
    const { props, panel } = await openRepair();
    props.activityAvailable = false;
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Unavailable');
    expect(panel().querySelector('[data-repair-executing]').textContent).toBe('— executing');
});

it('does not attach a new maintenance runs workers to a previously selected repair', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.run_id = 254;
    await nextTick(); expect(panel().querySelector('[data-repair-reason]').textContent).toContain('run changed');
    expect(panel().textContent).toContain('Worker #253');
});

it('marks bounded or missing repair details unavailable rather than inventing completion', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.games = [];
    props.goals.repair_activity.tasks = [];
    props.goals.repair_activity.truncated = true;
    await nextTick(); expect(panel().querySelector('[data-repair-status]').textContent).toBe('Unavailable');
    expect(panel().textContent).toContain('bounded');
});

it('updates repair progress quietly without emitting a repair or navigation action', async () => {
    const { props, events, panel } = await openRepair();
    props.goals.areas[0].workers = [{ task_id: 1, run_id: 253, game_id: 2022020120, state: 'running', server: 'live-host', pid: 42,
        task: 'Updating players', work_progress: { percent: 10, label: '1 / 10 players' } }];
    await nextTick(); const element = panel();
    props.goals.areas[0].workers[0].work_progress = { percent: 20, label: '2 / 10 players' };
    await nextTick(); expect(panel()).toBe(element);
    expect(panel().textContent).toContain('2 / 10 players');
    expect(events).toEqual([]);
});

it('closes repair workers with its findings without changing metric filters or queue controls', async () => {
    const { panel } = await openRepair();
    expect(panel()).not.toBeNull();
    root.querySelector('[data-hygiene-findings] button').click(); await nextTick();
    expect(panel()).toBeNull();
    expect(root.querySelector('[aria-label="Skaters time window"]')).not.toBeNull();
});


it('retains persisted reference progress between executions without inventing an active worker', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.games[0].progress = { stage: 'finalizing', entity: 'team', completed: 96, total: 214, updated_at: '2026-11-26T15:00:00Z' };
    props.goals.repair_activity.tasks[0] = { ...props.goals.repair_activity.tasks[0], kind: 'reference', state: 'pending', reason: null };
    await nextTick();
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Queued');
    expect(panel().textContent).toContain('Finalizing team references · 96 / 214 groups');
    expect(panel().textContent).toContain('0 executing');
    expect(panel().textContent).toContain('Continuing from the saved checkpoint');
});

it('shows the exact date prerequisite when a reference task is waiting', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.tasks[0] = { ...props.goals.repair_activity.tasks[0], kind: 'reference', state: 'pending', reason: 'Waiting for 2022-10-27 league references (task #9).' };
    await nextTick();
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Queued');
    expect(panel().textContent).toContain('Waiting for 2022-10-27 league references (task #9).');
});

it('preserves the last reference checkpoint when repair worker telemetry becomes unavailable', async () => {
    const { props, panel } = await openRepair();
    props.goals.repair_activity.games[0].progress = { stage: 'histories', entity: 'player', updated_at: '2026-11-26T15:00:00Z' };
    props.activityAvailable = false;
    await nextTick();
    expect(panel().textContent).toContain('Reading player histories');
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Unavailable');
});


it('shows pending pregame progress beside the blocker after source checks pass', async () => {
    const { props, events } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'passed', pregame: { run_id: 253,
        state: 'blocked', recovering: true, run_status: 'running', references_ready: false,
        progress: { stage: 'finalizing', entity: 'team', completed: 64, total: 214, updated_at: '2026-11-26T15:00:00Z' } } }];
    await nextTick();
    const finding = root.querySelector('[data-hygiene-game="2022020120"]');
    expect(finding.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Queued');
    expect(finding.textContent).toContain('Finalizing team references · 64 / 214 groups');
    expect(finding.textContent).toContain('Last update');
    expect(root.querySelector('[data-metric="blockers"]').textContent).toBe('1');
    expect(events).toEqual([]);
});

it('shows the context saving step after repaired references are ready', async () => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'passed', pregame: { run_id: 253, state: 'pending',
        run_status: 'running', references_ready: true, progress: { stage: 'finalizing', entity: 'player', completed: 99, total: 99 } } }];
    await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Waiting to save context and comparisons');
    expect(root.querySelector('[data-finding-repair-progress]').textContent).not.toContain('Finalizing');
});

it('retains the saved blocker while pregame completion awaits its assessment', async () => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'passed', pregame: { run_id: 253, state: 'complete', run_status: 'running' } }];
    await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Pregame saved');
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Waiting for the Tier 3 assessment');
    expect(root.querySelector('[data-metric="blockers"]').textContent).toBe('1');
});

it('does not attach another games repair progress to a blocker', async () => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020999, status: 'passed', pregame: { run_id: 253, state: 'pending', run_status: 'running' } }];
    await nextTick(); expect(root.querySelector('[data-finding-repair-progress]')).not.toBeNull();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).not.toContain('Source & fact checks passed');
});

it('does not describe source checks as passed while their repair still needs attention', async () => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'attention', pregame: { run_id: 253, state: 'pending', run_status: 'running' } }];
    await nextTick(); expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Tier 1 / Tier 2 needs attention');
    expect(root.querySelector('[data-finding-repair-progress]').textContent).not.toContain('Source & fact checks passed');
});

it('withholds another runs pregame phase from the current blocker worker', async () => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'passed', pregame: { run_id: 254, state: 'pending', run_status: 'running',
        progress: { stage: 'finalizing', entity: 'team', completed: 64, total: 214 } } }];
    await nextTick(); expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('worker changed');
    expect(root.querySelector('[data-finding-repair-progress]').textContent).not.toContain('64 / 214');
});

it('opens a requested game within its existing blocker area without starting work', async () => {
    const { props, events, openRepair: inspect } = await mount();
    props.goals.areas[0].blockers = [{ nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: 'Missing exposure' }];
    await nextTick(); expect(inspect(2022020120)).toBe('players'); await nextTick();
    expect(root.querySelector('[data-hygiene-game="2022020120"]')).not.toBeNull();
    expect(root.querySelector('[aria-label="Collapse Skaters details"]')).not.toBeNull();
    expect(events).toEqual([]);
});


it.each([
    [{ run_id: 253, state: 'pending', run_status: 'paused' }, 'Pregame paused'],
    [{ run_id: 253, state: 'pending', run_status: 'stopped' }, 'Pregame stopped'],
    [{ run_id: 253, state: 'failed', run_status: 'running' }, 'Pregame blocked'],
    [{ run_id: 253, state: 'blocked', run_status: 'running', recovering: false }, 'Pregame blocked'],
    [null, 'Pregame status unavailable.'],
])('keeps paused blocked and unavailable pregame status explicit beside source success', async (context, label) => {
    const { props } = await openRepair();
    props.sourceRepairs = [{ game_id: 2022020120, status: 'passed', pregame: context }];
    await nextTick(); expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain(label);
});


const passedRepair = () => ({ game_id: 2022020120, status: 'passed', pregame: { run_id: 253,
    state: 'pending', recovering: true, run_status: 'running', references_ready: false,
    progress: { stage: 'finalizing', entity: 'player', completed: 424, total: 1184, updated_at: '2026-11-26T15:00:00Z' } } });
const referenceWorker = (extra = {}) => ({ run_id: 253, game_id: 2022020120, game_date: '2022-10-27',
    state: 'running', server: 'horizon', pid: 42, task: 'Preparing repaired game references', ...extra });
it('labels a source passed finding Running only while its repair worker is observed', async () => {
    const { props } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.goals.areas.push({ key: 'league', workers: [referenceWorker()] }); await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Running');
});
it('changes a finding from Running to Queued between pages without losing its checkpoint', async () => {
    const { props, panel, events } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.goals.repair_activity.tasks[0].state = 'pending';
    props.goals.areas[0].workers = [referenceWorker()]; await nextTick();
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Running');
    props.goals.areas[0].workers = []; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Queued');
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('424 / 1184 groups');
    expect(panel().querySelector('[data-repair-status]').textContent).toBe('Queued');
    expect(panel().querySelector('[data-repair-executing]').textContent).toBe('0 executing'); expect(events).toEqual([]);
});
it('does not use another games worker to label a finding Running', async () => {
    const { props } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.goals.areas[0].workers = [referenceWorker({ game_id: 2022020999 })]; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Queued');
});
it('does not use another runs worker to label a finding Running', async () => {
    const { props } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.goals.areas[0].workers = [referenceWorker({ run_id: 254 })]; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Queued');
});
it('recognizes a same date prerequisite worker for the finding', async () => {
    const { props } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.goals.areas[0].workers = [referenceWorker({ game_id: null })]; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Source & fact checks passed · Running');
});
it('keeps unknown worker observations explicit on a source passed finding', async () => {
    const { props } = await openRepair(); props.sourceRepairs = [passedRepair()];
    props.activityAvailable = false; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Worker activity unavailable');
});
it('describes context saving as current only when an actual worker is executing', async () => {
    const { props } = await openRepair(); const repair = passedRepair(); repair.pregame.references_ready = true;
    props.sourceRepairs = [repair]; props.goals.areas[0].workers = [referenceWorker()]; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Saving context and comparisons');
    props.goals.areas[0].workers = []; await nextTick();
    expect(root.querySelector('[data-finding-repair-progress]').textContent).toContain('Waiting to save context and comparisons');
});

async function openWaitingCard() {
    const result = await openRepair();
    result.props.sourceRepairs = [passedRepair()];
    result.props.goals.repair_activity.tasks = [
        { task_id: 70, area: 'league', kind: 'reference', game_id: 2022020120, game_date: '2022-10-27',
            state: 'pending', worker_limit: 1, prerequisite_task_ids: [9], completed: 0, total: null },
        { task_id: 9, area: 'league', kind: 'date', game_id: null, game_date: '2022-10-27',
            state: 'pending', worker_limit: 1, prerequisite_task_ids: [], completed: 8, total: 20,
            last_activity_at: '2026-11-26T15:05:00Z' },
    ];
    await nextTick();
    return { ...result, card: () => root.querySelector('[data-finding-repair-progress]') };
}

it('renders each waiting repair as a labelled card with its own status fields', async () => {
    const { card } = await openWaitingCard();
    expect(card().tagName).toBe('SECTION');
    expect(card().getAttribute('aria-label')).toBe('Repair status for game 2022020120');
    expect([...card().querySelectorAll('dt')].map(node => node.textContent)).toEqual(['Waiting on', 'Worker', 'Progress', 'Last update']);
    expect(card().querySelector('[data-finding-next]')).not.toBeNull();
    expect(card().classList.contains('h-10')).toBe(false);
    expect(card().classList.contains('overflow-y-auto')).toBe(false);
});

it('names the precise prerequisite task rather than substituting game checkpoint progress', async () => {
    const { card } = await openWaitingCard();
    expect(card().querySelector('[data-finding-waiting]').textContent).toContain('Tier 3 · Date-wide comparison values · 2022-10-27 · Task #9 · Queued');
    expect(card().querySelector('[data-finding-progress]').textContent).toBe('8 / 20 units');
    expect(card().textContent).not.toContain('424 / 1184');
    expect(card().querySelector('progress').value).toBe(40);
});

it('distinguishes an allocated slot from an executing repair worker', async () => {
    const { card } = await openWaitingCard();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('No worker executing · 1 allocated slot');
    expect(card().querySelector('[data-finding-next]').textContent).toContain('when a worker claims the waiting task');
});

it('shows the actual prerequisite worker identity and execution status', async () => {
    const { props, card } = await openWaitingCard();
    props.goals.repair_activity.tasks[1].state = 'working';
    props.goals.areas.push({ key: 'league', workers: [referenceWorker({ task_id: 9, game_id: null })] });
    await nextTick();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('horizon / 42');
    expect(card().querySelector('[data-finding-waiting]').textContent).toContain('Task #9 · Running');
    expect(card().textContent).toContain('Source & fact checks passed · Running');
});

it('excludes workers for a different task even when run and date match', async () => {
    const { props, card } = await openWaitingCard();
    props.goals.areas.push({ key: 'league', workers: [referenceWorker({ task_id: 10, game_id: null, server: 'unrelated' })] });
    await nextTick();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('No worker executing');
    expect(card().textContent).not.toContain('unrelated');
});

it('explains the required action when the prerequisite has zero allocated slots', async () => {
    const { props, card } = await openWaitingCard();
    props.goals.repair_activity.tasks[1].worker_limit = 0;
    await nextTick();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('0 allocated slots');
    expect(card().querySelector('[data-finding-next]').textContent).toContain('Increase this task area’s worker allocation above 0');
});

it('retains explicit unknown worker telemetry without claiming zero workers', async () => {
    const { props, card } = await openWaitingCard();
    props.activityAvailable = false;
    await nextTick();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('Worker activity unavailable');
    expect(card().querySelector('[data-finding-worker]').textContent).not.toContain('No worker executing');
    expect(card().querySelector('[data-finding-progress]').textContent).toBe('8 / 20 units');
});

it('does not invent a progress denominator or last update for an unchecked task', async () => {
    const { props, card } = await openWaitingCard();
    Object.assign(props.goals.repair_activity.tasks[1], { completed: 0, total: null, last_activity_at: null });
    await nextTick();
    expect(card().querySelector('[data-finding-progress]').textContent).toBe('Not recorded yet');
    expect(card().querySelector('[data-finding-updated]').textContent).toBe('Not recorded');
    expect(card().querySelector('progress')).toBeNull();
});

it('updates the existing repair card quietly as the prerequisite advances', async () => {
    const { props, card, events } = await openWaitingCard();
    const element = card();
    props.goals.repair_activity.tasks[1].completed = 12;
    await nextTick();
    expect(card()).toBe(element);
    expect(card().querySelector('[data-finding-progress]').textContent).toBe('12 / 20 units');
    expect(card().querySelector('progress').value).toBe(60);
    expect(events).toEqual([]);
});

it('retains the prerequisite saved calculation phase between worker executions', async () => {
    const { props, card } = await openWaitingCard();
    Object.assign(props.goals.repair_activity.tasks[1], { total: null, completed: 0,
        progress_label: '3 comparison sets complete · finalizing values' });
    await nextTick();
    expect(card().querySelector('[data-finding-worker]').textContent).toContain('No worker executing');
    expect(card().querySelector('[data-finding-progress]').textContent).toBe('3 comparison sets complete · finalizing values');
    expect(card().querySelector('progress')).toBeNull();
});

it('keeps an omitted prerequisite explicit rather than borrowing another task progress', async () => {
    const { props, card } = await openWaitingCard();
    props.goals.repair_activity.tasks.pop();
    props.goals.repair_activity.truncated = true;
    await nextTick();
    expect(card().querySelector('[data-finding-waiting]').textContent).toContain('Task #9 · details unavailable');
    expect(card().querySelector('[data-finding-next]').textContent).toContain('missing prerequisite details');
    expect(card().textContent).not.toContain('8 / 20 units');
});

it('displays story progress separately from existing optional usage coverage', async () => {
    await mount({ trends: { available: true, games: [{ game_id: 10, matchup: 'TOR @ BOS', players: 36, complete: 30,
        partial: 6, failed: 0, queued: 0, workers: [], stories: { players: 40, complete: 25, partial: 10, failed: 1, queued: 4, workers: [] } }] } });
    expect(root.querySelector('[data-story-progress]').textContent).toContain('25 / 40 complete');
    expect(root.querySelector('[data-hygiene-area="players"] [data-metric="confirmed"]').textContent).toBe('50%');
});
it('does not claim an unobserved story lease is an executing worker', async () => {
    await mount({ trendFleet: { available: true, workers: [] }, trends: { available: true, games: [{ game_id: 10,
        players: 1, complete: 0, partial: 0, failed: 0, queued: 0, workers: [], stories: { players: 1, complete: 0, queued: 0,
            partial: 0, failed: 0, workers: [{ id: 5, generation: 1, host: 'worker', pid: 99 }] } }] } });
    expect(root.querySelector('[data-story-progress]').textContent).toContain('0 workers observed');
});
it('identifies the observed story worker by record and delivery generation', async () => {
    await mount({ trendFleet: { available: true, workers: [{ state: 'busy', job: 'BuildNhlPlayerPregameTrendsJob', server: 'worker',
        pid: 99, player_trend_id: 5, player_trend_generation: 1 }] }, trends: { available: true, games: [{ game_id: 10,
        players: 1, complete: 0, partial: 0, failed: 0, queued: 0, workers: [], stories: { players: 1, complete: 0, queued: 0,
            partial: 0, failed: 0, workers: [{ id: 5, generation: 1, host: 'worker', pid: 99 }] } }] } });
    expect(root.querySelector('[data-story-progress]').textContent).toContain('1 workers observed');
    expect(root.textContent).toContain('worker / 99 · Pregame stories');
});

it('shows independently saved milestone progress without changing mandatory health', async () => {
    await mount({ trends: { available: true, games: [{ game_id: 10, matchup: 'TOR @ BOS', players: 36, complete: 36, partial: 0, failed: 0, queued: 0, workers: [],
        milestones: { players: 40, complete: 25, partial: 10, failed: 1, queued: 4, workers: [] } }] } });
    expect(root.querySelector('[data-milestone-progress]').textContent).toContain('25 / 40 complete');
    expect(root.querySelector('[data-hygiene-area="players"] [data-metric="confirmed"]').textContent).toBe('50%');
});
it('emits a milestone-only repair without a full trends retry', async () => {
    const { events } = await mount({ trends: { available: true, games: [{ game_id: 10, players: 1, complete: 1, partial: 0, failed: 0, queued: 0, workers: [],
        milestones: { players: 1, complete: 0, partial: 1, failed: 0, queued: 0, workers: [] } }] } });
    root.querySelector('[data-milestone-progress] button').click(); expect(events).toEqual([['milestone-repair', 10]]);
});
it('only counts milestone workers matched to an observed delivery', async () => {
    await mount({ trendFleet: { available: true, workers: [] }, trends: { available: true, games: [{ game_id: 10, players: 1, complete: 1, partial: 0, failed: 0, queued: 0, workers: [],
        milestones: { players: 1, complete: 0, partial: 0, failed: 0, queued: 0, workers: [{ id: 5, generation: 1, host: 'worker', pid: 99 }] } }] } });
    expect(root.querySelector('[data-milestone-progress]').textContent).toContain('0 workers observed');
});
