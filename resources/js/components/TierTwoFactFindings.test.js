import { afterEach, describe, expect, it } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import TierTwoFactFindings from './TierTwoFactFindings.vue';

let app;
let root;

async function mount(extra = {}) {
    root = document.createElement('div');
    document.body.append(root);
    const events = [];
    const game = { game_id: 2026020001, date: '2026-12-01', away: 'TOR', home: 'BOS', checked_at: '2026-12-03T12:00:00Z',
        coverage: 'partial', quality: 'fail', records: 5, issue_count: 1, issues: ['Player 101 has no strength summary.'],
        unchecked: [], blocked: false, repairable: true };
    const props = reactive({ name: 'Strength / on-ice summaries', season: '20262027', seasons: ['20252026', '20262027'],
        filter: 'issues', loading: false, busy: false, confirmation: null,
        data: { games: [game], total: 1, page: 1, last_page: 2, summary: { assessed: 10, total: 20 } },
        onSelect: value => events.push(['select', value]), onPage: value => events.push(['page', value]),
        onRepair: value => events.push(['repair', value.game_id]), onCancel: () => events.push(['cancel']),
        onSources: () => events.push(['sources']), onRetry: () => events.push(['retry']), ...extra });
    app = createApp({ setup: () => () => h(TierTwoFactFindings, { ...props }) });
    app.mount(root);
    await nextTick();
    const button = label => [...root.querySelectorAll('button')].find(element => element.textContent === label);
    return { props, events, button };
}

afterEach(() => { app?.unmount(); root?.remove(); app = null; root = null; });

it('keeps the selected historical game visible while inspecting facts', async () => {
    await mount({ focusedGameId: 2026020001 });
    expect(root.querySelector('[data-fact-focus]').textContent).toContain('2026020001');
    expect(root.querySelector('[data-focused-game]')).not.toBeNull();
});

it('emits the exact prerequisite source and game instead of an unscoped source inspection', async () => {
    const received = [];
    const { props } = await mount({ onSources: value => received.push(value) });
    props.data.games[0].prerequisites = [{ tier: 1, dataset: 'shifts', game_id: 2026020001, detail: 'Missing shifts' }];
    await nextTick(); root.querySelector('[data-fact-prerequisite]').click();
    expect(received).toEqual([{ tier: 1, dataset: 'shifts', game_id: 2026020001, detail: 'Missing shifts' }]);
});

it('keeps missing saved findings explicit for a focused game', async () => {
    await mount({ focusedGameId: 2026020001, data: { games: [], total: 0, page: 1, last_page: 1 } });
    expect(root.textContent).toContain('No saved finding matches game 2026020001');
});

describe('Tier 2 saved fact findings', () => {
    it('identifies the selected dataset', async () => {
        await mount();
        expect(root.textContent).toContain('Strength / on-ice summaries');
    });
    it('keeps season choices newest first', async () => {
        await mount();
        expect([...root.querySelector('[aria-label="Fact season"]').options].map(option => option.value)).toEqual(['20262027', '20252026']);
    });
    it('emits an explicit season selection', async () => {
        const { events } = await mount();
        const select = root.querySelector('[aria-label="Fact season"]');
        select.value = '20252026'; select.dispatchEvent(new Event('change'));
        expect(events).toEqual([['select', { season: '20252026' }]]);
    });
    it('emits a quality-failure filter selection', async () => {
        const { events } = await mount();
        const select = root.querySelector('[aria-label="Fact findings filter"]');
        select.value = 'quality'; select.dispatchEvent(new Event('change'));
        expect(events).toEqual([['select', { filter: 'quality' }]]);
    });
    it('identifies each affected game', async () => {
        await mount();
        expect(root.querySelector('[data-fact-game="2026020001"]').textContent).toContain('TOR @ BOS');
    });
    it('shows completeness independently of quality', async () => {
        await mount();
        expect(root.textContent).toContain('Records partial · Quality fail');
    });
    it('shows exact saved discrepancies', async () => {
        await mount();
        expect(root.textContent).toContain('Player 101 has no strength summary.');
    });
    it('shows the game check timestamp', async () => {
        await mount();
        expect(root.textContent).toContain('2026-12-03T12:00:00Z');
    });
    it('requests repair without submitting it on first render', async () => {
        const { button, events } = await mount();
        expect(events).toEqual([]);
        button('Rebuild this game’s facts').click();
        expect(events).toEqual([['repair', 2026020001]]);
    });
    it('shows a confirmation step for a targeted game rebuild', async () => {
        const { button } = await mount({ confirmation: 2026020001 });
        expect(button('Confirm game fact rebuild')).toBeTruthy();
        expect(root.textContent).toContain('Other games remain unchanged.');
    });
    it('lets the operator cancel confirmation', async () => {
        const { button, events } = await mount({ confirmation: 2026020001 });
        button('Cancel').click();
        expect(events).toEqual([['cancel']]);
    });
    it('disables repair during a pending action', async () => {
        const { button } = await mount({ busy: true });
        expect(button('Rebuild this game’s facts').disabled).toBe(true);
    });
    it('disables repair when the saved game already has active repair work', async () => {
        const { props, button } = await mount();
        props.data.games[0].repair = { status: 'running' }; await nextTick();
        expect(button('Rebuild this game’s facts').disabled).toBe(true);
    });
    it('directs source blockers to Tier 1 instead of offering a derived rebuild', async () => {
        const { props, button, events } = await mount();
        props.data.games[0].blocked = true; await nextTick();
        expect(button('Rebuild this game’s facts')).toBeUndefined();
        button('Inspect Tier 1 sources').click();
        expect(events).toEqual([['sources']]);
    });
    it('keeps unavailable evidence explicit', async () => {
        const { props } = await mount();
        props.data.games[0].repairable = false; props.data.games[0].quality = 'unchecked';
        props.data.games[0].unchecked = ['Ambiguous shift boundary.']; await nextTick();
        expect(root.textContent).toContain('Ambiguous shift boundary.');
        expect(root.textContent).toContain('A rebuild cannot certify ambiguous source evidence.');
    });
    it('shows saved repair failure details', async () => {
        const { props } = await mount();
        props.data.games[0].repair = { status: 'failed', error: 'Fixture rebuild failed.' }; await nextTick();
        expect(root.textContent).toContain('Repair failed');
        expect(root.textContent).toContain('Fixture rebuild failed.');
    });
    it('shows an initial loading experience without fabricating counts', async () => {
        await mount({ data: null, loading: true });
        expect(root.querySelector('[role="status"]').textContent).toContain('Loading saved fact findings');
        expect(root.textContent).not.toContain('matching games');
    });
    it('retains existing findings through a quiet refresh', async () => {
        await mount({ loading: true });
        expect(root.querySelector('[data-fact-game]')).not.toBeNull();
        expect(root.querySelector('[role="status"]')).toBeNull();
    });
    it('offers retry for an initial failure', async () => {
        const { button, events } = await mount({ data: null, error: 'Unable to load.' });
        expect(root.querySelector('[role="alert"]').textContent).toContain('Unable to load.');
        button('Retry').click(); expect(events).toEqual([['retry']]);
    });
    it('shows a useful empty findings state', async () => {
        await mount({ data: { games: [], total: 0, page: 1, last_page: 1 } });
        expect(root.textContent).toContain('No checked games match this filter.');
    });
    it('preserves actual population counts', async () => {
        await mount();
        expect(root.textContent).toContain('10 / 20 checked');
    });
    it('disables previous navigation on page one', async () => {
        const { button } = await mount(); expect(button('Previous').disabled).toBe(true);
    });
    it('emits next-page navigation', async () => {
        const { button, events } = await mount(); button('Next').click(); expect(events).toEqual([['page', 2]]);
    });
    it('disables next navigation on the last page', async () => {
        const { props, button } = await mount(); props.data.page = 2; await nextTick(); expect(button('Next').disabled).toBe(true);
    });
    it('discloses when the saved issue sample is truncated', async () => {
        const { props } = await mount(); props.data.games[0].issue_count = 50; await nextTick();
        expect(root.textContent).toContain('Showing the first 1 of 50 discrepancies.');
    });
});
