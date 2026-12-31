/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import PreparedPredictionInputs from './PreparedPredictionInputs.vue';

const mocks = vi.hoisted(() => ({ put: vi.fn(), notify: vi.fn(), inspect: vi.fn() }));
vi.mock('axios', () => ({ default: { put: mocks.put } }));
let app;
let host;
let props;
const row = extra => ({ model_id: 1, model_name: 'Sep2026', available: true, build_enabled: false, mode: 'legacy',
    control_url: '/admin/nhl-sat-models/1/prepared-inputs', complete_games: 10, eligible_games: 20,
    builds: [], findings: [], parity: null, ...extra });
const build = extra => ({ id: 12, kind: 'pregame', status: 'running', phase: 'history', cursor: 5, total: 10,
    reference_id: 11, source_cutoff_at: '2025-10-01T00:00:00Z', updated_at: '2026-12-29T12:00:00Z', ...extra });
const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await nextTick(); };
const mount = (model = {}, fleet = {}) => {
    props = reactive({ models: [row(model)], fleet });
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(PreparedPredictionInputs, { ...props, onInspect: mocks.inspect }) });
    app.provide('notify', mocks.notify); app.mount(host);
};
const button = label => host.querySelector(`button[aria-label="${label}"]`);
const open = async () => { button('Inspect Sep2026 prediction inputs').click(); await settle(); };
const mode = async value => {
    const select = host.querySelector('select'); select.value = value;
    select.dispatchEvent(new Event('change', { bubbles: true })); await settle();
};
beforeEach(() => {
    vi.clearAllMocks();
    mocks.put.mockResolvedValue({ data: { prepared_inputs: row({ build_enabled: true, changed_at: '2026-12-29T12:00:00.000000Z' }), message: 'Saved.' } });
});
afterEach(() => { app?.unmount(); app = null; host?.remove(); });

it('does not write or start preparation on mount', () => {
    mount(); expect(mocks.put).not.toHaveBeenCalled();
});

it('starts with compact model rows collapsed', () => {
    mount(); expect(button('Inspect Sep2026 prediction inputs').getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('#prepared-inputs-1').getAttribute('aria-hidden')).toBe('true');
});

it('opens the selected model using an accessible disclosure', async () => {
    mount(); await open();
    expect(button('Inspect Sep2026 prediction inputs').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('#prepared-inputs-1').getAttribute('aria-hidden')).toBe('false');
});

it('collapses without changing preparation settings', async () => {
    mount(); await open(); await open();
    expect(button('Inspect Sep2026 prediction inputs').getAttribute('aria-expanded')).toBe('false');
    expect(mocks.put).not.toHaveBeenCalled();
});

it('shows saved readiness against eligible games', () => {
    mount(); expect(host.textContent).toContain('10 / 20 prepared');
});

it('keeps unknown counts distinct from zero', () => {
    mount({ complete_games: null, eligible_games: null });
    expect(host.textContent).toContain('— / — prepared');
});

it('explains migration absence and disables writes', async () => {
    mount({ available: false }); await open();
    expect(host.textContent).toContain('migration is required');
    expect(button('Start Sep2026 input preparation').disabled).toBe(true);
    expect(host.querySelector('select').disabled).toBe(true);
});

it('uses the existing reader until explicitly changed', async () => {
    mount(); await open(); expect(host.querySelector('select').value).toBe('legacy');
});

it('posts an explicit play action to the model control route', async () => {
    mount(); button('Start Sep2026 input preparation').click(); await settle();
    expect(mocks.put).toHaveBeenCalledWith('/admin/nhl-sat-models/1/prepared-inputs',
        { build_enabled: true, mode: 'legacy' }, expect.objectContaining({ headers: expect.any(Object) }));
    expect(button('Pause Sep2026 input preparation')).not.toBeNull();
});

it('posts pause without changing reader mode', async () => {
    mount({ build_enabled: true, mode: 'shadow' });
    button('Pause Sep2026 input preparation').click(); await settle();
    expect(mocks.put.mock.calls[0][1]).toEqual({ build_enabled: false, mode: 'shadow' });
});

it('submits shadow mode without silently enabling builds', async () => {
    mount(); await open(); await mode('shadow');
    expect(mocks.put.mock.calls[0][1]).toEqual({ build_enabled: false, mode: 'shadow' });
});

it('retains server validation feedback for a denied cutover', async () => {
    mocks.put.mockRejectedValue({ response: { data: { errors: { mode: ['Parity required.'] } } } });
    mount(); await open(); await mode('prepared');
    expect(host.querySelector('[role="alert"]').textContent).toBe('Parity required.');
    expect(host.querySelector('select').value).toBe('legacy');
    expect(mocks.notify).toHaveBeenCalledWith({ type: 'error', message: 'Parity required.' });
});

it('reports network failures without inventing saved settings', async () => {
    mocks.put.mockRejectedValue(new Error('offline'));
    mount(); await open(); button('Start Sep2026 input preparation').click(); await settle();
    expect(host.textContent).toContain('Unable to update prediction inputs.');
    expect(button('Start Sep2026 input preparation')).not.toBeNull();
});

it('reuses the toast provider after successful settings changes', async () => {
    mount(); button('Start Sep2026 input preparation').click(); await settle();
    expect(mocks.notify).toHaveBeenCalledWith({ type: 'success', message: 'Saved.' });
});

it('prevents duplicate writes while a save is pending', async () => {
    let resolve;
    mocks.put.mockReturnValue(new Promise(done => { resolve = done; }));
    mount(); const action = button('Start Sep2026 input preparation');
    action.click(); action.click(); await nextTick();
    expect(mocks.put).toHaveBeenCalledTimes(1); expect(action.disabled).toBe(true);
    resolve({ data: { prepared_inputs: row({ build_enabled: true }) } }); await settle();
    expect(button('Pause Sep2026 input preparation').disabled).toBe(false);
});

it('keeps locally acknowledged settings when a stale poll arrives', async () => {
    mount(); button('Start Sep2026 input preparation').click(); await settle();
    props.models = [row({ complete_games: 11, changed_at: '2026-12-29T11:00:00.000000Z' })]; await settle();
    expect(button('Pause Sep2026 input preparation')).not.toBeNull();
    expect(host.textContent).toContain('11 / 20 prepared');
});

it('accepts a newer server control change from quiet polling', async () => {
    mount(); props.models = [row({ build_enabled: true, mode: 'shadow', changed_at: '2026-12-29T13:00:00.000000Z' })];
    await settle(); await open();
    expect(host.querySelector('select').value).toBe('shadow');
    expect(button('Pause Sep2026 input preparation')).not.toBeNull();
});

it('distinguishes a running build from an observed executing worker', async () => {
    mount({ builds: [build()] }, { available: true, workers: [] }); await open();
    const item = host.querySelector('[data-prepared-build]');
    expect(item.textContent).toContain('Queued'); expect(item.textContent).toContain('0 executing');
});

it('shows the actual matching worker identity', async () => {
    mount({ builds: [build()] }, { available: true, workers: [
        { id: 'queue:42', prepared_build_id: 12, state: 'busy', server: 'queue', pid: 42 },
    ] }); await open();
    expect(host.querySelector('[data-prepared-build]').textContent).toContain('Working');
    expect(host.textContent).toContain('queue / 42'); expect(host.textContent).toContain('1 executing');
});

it('does not count another builds worker as executing this build', async () => {
    mount({ builds: [build()] }, { available: true, workers: [{ id: 'other', prepared_build_id: 99, state: 'busy' }] });
    await open(); expect(host.querySelector('[data-prepared-build]').textContent).toContain('0 executing');
});

it('does not count an idle worker as executing', async () => {
    mount({ builds: [build()] }, { available: true, workers: [{ id: 'idle', prepared_build_id: 12, state: 'idle' }] });
    await open(); expect(host.querySelector('[data-prepared-build]').textContent).toContain('0 executing');
});

it('reports unavailable worker observations honestly', async () => {
    mount({ builds: [build()] }, { available: false }); await open();
    expect(host.textContent).toContain('Worker activity unavailable');
});

it('shows the specific reference blocking a waiting build', async () => {
    mount({ builds: [build({ status: 'waiting', phase: 'reference' })] }); await open();
    expect(host.textContent).toContain('Waiting on reference #11');
});

it('labels outdated builds separately from prepared data', async () => {
    mount({ builds: [build({ stale: true, status: 'prepared' })] }); await open();
    expect(host.querySelector('[data-prepared-build]').textContent).toContain('Outdated');
});

it('shows bounded phase progress cutoff and last update', async () => {
    mount({ builds: [build()] }); await open();
    expect(host.textContent).toContain('Preparing bucket histories · 5 / 10');
    expect(host.textContent).toContain('2025-10-01T00:00:00Z');
    expect(host.textContent).toContain('2026-12-29T12:00:00Z');
});

it('offers explicit retry for a terminal current failure', async () => {
    mount({ builds: [build({ status: 'failed', last_error: 'Missing source.' })] }); await open();
    expect(host.textContent).toContain('Missing source.');
    button('Retry Sep2026 failed preparation').click(); await settle();
    expect(mocks.put.mock.calls[0][1]).toEqual({ build_enabled: true, mode: 'legacy', retry: true });
});

it('does not offer retry for outdated failures', async () => {
    mount({ builds: [build({ status: 'failed', stale: true })] }); await open();
    expect(button('Retry Sep2026 failed preparation')).toBeNull();
});

it('keeps source gaps distinct from parity mismatches', async () => {
    mount({ source_quality_gaps: 3, parity: { games: [1, 2], failures: 1 } }); await open();
    expect(host.textContent).toContain('3 source gaps'); expect(host.textContent).toContain('2 parity matches');
    expect(host.textContent).toContain('1 mismatches');
});

it('opens the affected Tier 2 game when a source finding is clicked', async () => {
    const finding = { game_id: 2025020001, dataset: 'on_ice', matchup: 'BUF @ COL', reason: 'Missing clocks.' };
    mount({ findings: [finding] }); await open();
    [...host.querySelectorAll('button')].find(item => item.textContent.includes('Missing clocks.')).click(); await settle();
    expect(mocks.inspect).toHaveBeenCalledWith(finding);
    expect(mocks.put).not.toHaveBeenCalled();
});

it('explains missing Matchup xG instead of reporting the frame as fully usable', async () => {
    mount({ team_issues: { 2: ['last_5 xga_gp is unavailable'] } }); await open();
    expect(host.textContent).toContain('Team 2 · last_5 xga_gp is unavailable');
});

it('ignores late save responses after unmounting', async () => {
    let resolve;
    mocks.put.mockReturnValue(new Promise(done => { resolve = done; }));
    mount(); button('Start Sep2026 input preparation').click(); app.unmount(); app = null;
    resolve({ data: { prepared_inputs: row({ build_enabled: true }) } }); await settle();
    expect(mocks.notify).not.toHaveBeenCalled();
});

it('offers explicit historical preparation only for a model with a Test season', async () => {
    mount({ test_season: '20252026' }); await open();
    button('Prepare Sep2026 Test season inputs').click(); await settle();
    expect(mocks.put.mock.calls[0][1]).toEqual({ build_enabled: true, mode: 'legacy', prepare_test: true });
});

it('does not offer historical Test preparation on a production only model', async () => {
    mount({ test_season: null }); await open();
    expect(button('Prepare Sep2026 Test season inputs')).toBeNull();
});

it('distinguishes Test cutoff admission from finished input calculation', async () => {
    mount({ requested_games: 10, test_admission: { complete: false, build_id: 12 } }); await open();
    expect(host.textContent).toContain('Test cutoffs · Admission pending · 10 requested · Build #12');
});

it('shows the saved comparison failure with its game and differing value', async () => {
    mount({ parity: { games: [], failures: 1, last_error: 'Game 123: missing history.',
        examples: [{ game_id: 123, input: { examples: [{ path: 'away.EV.sat_per_60', expected: 12, actual: 11 }] } }] } });
    await open(); expect(host.textContent).toContain('Game 123: missing history.');
    expect(host.textContent).toContain('away.EV.sat_per_60 · 12 → 11');
});


it('names source verification rather than a missing reference during repair waits', async () => {
    mount({ builds: [build({ status: 'waiting', phase: 'sources', reference_id: null })] }); await open();
    expect(host.textContent).toContain('Waiting for source verification');
    expect(host.textContent).toContain('Verifying repaired source facts');
    expect(host.textContent).not.toContain('reference #null');
});

it('shows superseded builds as outdated even when historical status was running', async () => {
    mount({ builds: [build({ status: 'superseded', last_error: 'Source game 123 changed. Replaced by build #15.' })] }); await open();
    expect(host.textContent).toContain('Outdated');
    expect(host.textContent).toContain('Replaced by build #15');
    expect(button('Retry Sep2026 failed preparation')).toBeNull();
});

it('keeps the retained phase count and source game visible while verification waits', async () => {
    mount({ builds: [build({ status: 'waiting', phase: 'sources', cursor: 25, total: 100,
        last_error: 'Waiting for verified source data: 123. Checkpoint retained.' })] }); await open();
    expect(host.textContent).toContain('25 / 100');
    expect(host.textContent).toContain('123. Checkpoint retained.');
    expect(mocks.put).not.toHaveBeenCalled();
});

it('shows finished engine input counts rather than historical population counts', () => {
    mount({ complete_games: 20, engine_complete_games: 3 });
    expect(host.textContent).toContain('3 / 20 prepared');
});

it('identifies the fixed operational reader separately from research controls', async () => {
    mount(); await open();
    expect(host.textContent).toContain('Predictions read saved Pregame inputs');
    expect(host.textContent).toContain('Research comparison');
});

it('names the finished engine assembly task', async () => {
    mount({ builds: [build({ kind: 'engine', phase: 'engine_inputs' })] }); await open();
    expect(host.textContent).toContain('Engine inputs #12');
    expect(host.textContent).toContain('Saving finished engine inputs');
});


it('shows retained collection, waiting sources and dependent recalculations separately', async () => {
    mount({ builds: [build({ kind: 'reference', phase: 'reduce', progress: {
        collected_games: 325, history_games: 40, pending_games: 2, changed_games: 1, fit_rebuilds: 1, history_replays: 0,
    } })] });
    await open();
    const text = host.querySelector('[data-prepared-build]').textContent;
    expect(text).toContain('Combining saved Train contributions');
    expect(text).toContain('325 Train collected');
    expect(text).toContain('40 history saved');
    expect(text).toContain('2 sources waiting');
    expect(text).toContain('1 changes pending');
    expect(text).toContain('1 fits');
});

it('updates retained progress without replacing or closing the selected build', async () => {
    mount({ builds: [build({ progress: { collected_games: 325, pending_games: 1 } })] });
    await open();
    props.models = [row({ builds: [build({ progress: { collected_games: 326, pending_games: 0 } })] })];
    await settle();
    expect(host.querySelector('[data-prepared-build]').textContent).toContain('326 Train collected');
    expect(host.querySelector('[data-prepared-build]').textContent).toContain('0 sources waiting');
    expect(button('Inspect Sep2026 prediction inputs').getAttribute('aria-expanded')).toBe('true');
    expect(mocks.put).not.toHaveBeenCalled();
});

it('keeps unreported retained progress absent instead of displaying fabricated zeros', async () => {
    mount({ builds: [build()] }); await open();
    expect(host.querySelector('[data-prepared-build]').textContent).not.toContain('Train collected');
});
