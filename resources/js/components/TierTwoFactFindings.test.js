import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import TierTwoFactFindings from './TierTwoFactFindings.vue';

const requests = vi.hoisted(() => ({ get: vi.fn() }));
vi.mock('axios', () => ({ default: requests }));
beforeEach(() => { requests.get.mockReset(); });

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

const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await nextTick(); };
const eventFixture = () => {
    const clock = { period: 1, elapsed: '02:00', remaining: '18:00', seconds_in_game: 120 };
    return { read_at: '2026-12-04T12:00:00Z', game: { game_id: 2026020001, away: 'TOR', home: 'BOS', date: '2026-12-01' },
        event: { event_id: 75, team: 'TOR', type: 'shot-on-goal', clock, strength: 'PP', situation_code: '1541',
            manpower: { away_skaters: 5, home_skaters: 4, away_goalie: true, home_goalie: true },
            participants: { shooting_player_id: { nhl_player_id: 101, name: 'Test Shooter' } } },
        units: [{ unit_id: 3, unit_shift_id: 8, team: 'TOR', available: true, unit_type: 'F', link_count: 1,
            start: { ...clock, elapsed: '01:30', remaining: '18:30' }, end: { ...clock, elapsed: '02:30', remaining: '17:30' },
            duration_seconds: 60, event_offset_seconds: 30, event_inside_shift: true, uses_prior_second: false,
            event_strength_for_team: 'PP', unit_strength: 'EV', strength_agrees: false,
            members: [{ nhl_player_id: 101, name: 'Test Shooter', shifts: [{ start: clock, end: clock }] }] }],
        timeline: [{ event_id: 32, type: 'penalty', team: 'BOS', clock, strength: 'PK', penalty_type: 'MIN',
            description: 'tripping', duration_minutes: 2, nominal_penalty_end: { ...clock, elapsed: '04:00', remaining: '16:00' },
            participants: { committed_by_player_id: { nhl_player_id: 202, name: 'Test Defender' } } }] };
};
async function eventMount(value = eventFixture()) {
    requests.get.mockResolvedValue({ data: value });
    const mounted = await mount({ factType: 'on_ice' });
    mounted.props.data.games[0].issues = ['Event 75 disagrees with EV unit exposure.'];
    await nextTick();
    const open = async () => { root.querySelector('[data-event-finding]').click(); await settle(); };
    return { ...mounted, open };
}

it('does not load event evidence until its finding is selected', async () => {
    await eventMount(); expect(requests.get).not.toHaveBeenCalled();
});

it('requests the exact NHL event and game inside the selected season', async () => {
    const { open } = await eventMount(); await open();
    expect(requests.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/event', { params: {
        season: '20262027', fact_type: 'on_ice', game_id: 2026020001, event_id: 75,
    } });
});

it('keeps the clicked discrepancy above its event evidence', async () => {
    const { open } = await eventMount(); await open();
    expect(root.querySelector('h3').textContent).toBe('Event 75 disagrees with EV unit exposure.');
});

it('shows the event clock and its elapsed time together', async () => {
    const { open } = await eventMount(); await open();
    expect(root.querySelector('[data-selected-event]').textContent).toContain('P1 · 18:00 remaining (02:00 elapsed)');
});

it('names the event participants and recorded manpower', async () => {
    const { open } = await eventMount(); await open();
    expect(root.querySelector('[data-selected-event]').textContent).toContain('Test Shooter');
    expect(root.textContent).toContain('TOR 5 vs BOS 4 skaters');
});

it('places both conflicting strengths next to each other', async () => {
    const { open } = await eventMount(); await open();
    expect(root.querySelector('[data-event-unit]').textContent).toContain('Event from TOR’s perspective: PP · Unit exposure: EV');
    expect(root.querySelector('[data-event-unit]').textContent).toContain('Disagrees');
});

it('shows unit intervals and the events position within its shift', async () => {
    const { open } = await eventMount(); await open();
    expect(root.textContent).toContain('18:30 remaining (01:30 elapsed)');
    expect(root.textContent).toContain('60s duration · 30s from shift start');
});

it('shows individual raw shifts for the unit members', async () => {
    const { open } = await eventMount(); await open();
    expect(root.textContent).toContain('Raw shift: P1');
    expect(root.textContent).toContain('NHL 101');
});

it('shows penalty participants clock and duration', async () => {
    const { open } = await eventMount(); await open();
    const penalty = root.querySelector('[data-timeline-event="32"]');
    expect(penalty.textContent).toContain('Test Defender');
    expect(penalty.textContent).toContain('tripping · MIN · 2 min');
});

it('labels scheduled expiry as calculated rather than confirmed', async () => {
    const { open } = await eventMount(); await open();
    expect(root.textContent).toContain('Scheduled expiry (calculated): P1 · 16:00 remaining');
    expect(root.textContent).toContain('not a confirmed penalty end');
});

it('explains unit classification at the end of a shift', async () => {
    const value = eventFixture(); value.units[0].uses_prior_second = true; value.units[0].comparison_second = 149;
    const { open } = await eventMount(value); await open();
    expect(root.textContent).toContain('preceding second (149 game seconds)');
});

it('identifies a corrected disagreement without changing its original description', async () => {
    const value = eventFixture(); value.units[0].strength_agrees = true; value.units[0].unit_strength = 'PP';
    const { open } = await eventMount(value); await open();
    expect(root.textContent).toContain('Agrees now');
    expect(root.querySelector('h3').textContent).toContain('disagrees with EV');
});

it('shows unavailable linked units rather than hiding their links', async () => {
    const value = eventFixture(); value.units = [{ unit_shift_id: 9, available: false, link_count: 1 }];
    const { open } = await eventMount(value); await open();
    expect(root.textContent).toContain('Linked unit is missing from this game.');
});

it('shows missing raw shift evidence explicitly', async () => {
    const value = eventFixture(); value.units[0].members[0].shifts = [];
    const { open } = await eventMount(value); await open();
    expect(root.textContent).toContain('No matching raw shift stored.');
});

it('warns about links whose event clock is outside the shift', async () => {
    const value = eventFixture(); value.units[0].event_inside_shift = false;
    const { open } = await eventMount(value); await open();
    expect(root.textContent).toContain('Event clock falls outside this unit’s shift.');
});

it('returns to the existing findings and restores keyboard focus', async () => {
    const { open, button, events } = await eventMount(); await open();
    button('← Back to findings').click(); await settle();
    expect(root.querySelector('[aria-label="Event evidence"]')).toBeNull();
    expect(document.activeElement).toBe(root.querySelector('[data-event-finding]'));
    expect(events).toEqual([]); expect(requests.get).toHaveBeenCalledTimes(1);
});

it('lets the operator return while event evidence is still loading', async () => {
    const { button } = await eventMount(); let resolve;
    requests.get.mockImplementation(() => new Promise(done => { resolve = done; }));
    root.querySelector('[data-event-finding]').click(); await nextTick();
    expect(root.querySelector('[role="status"]').textContent).toContain('Loading event');
    button('← Back to findings').click(); await settle();
    resolve({ data: eventFixture() }); await settle();
    expect(root.querySelector('[data-selected-event]')).toBeNull();
});

it('discards late evidence after the operator changes season', async () => {
    const { props } = await eventMount(); let resolve;
    requests.get.mockImplementation(() => new Promise(done => { resolve = done; }));
    root.querySelector('[data-event-finding]').click(); await nextTick();
    props.season = '20252026'; await nextTick(); resolve({ data: eventFixture() }); await settle();
    expect(root.querySelector('[aria-label="Event evidence"]')).toBeNull();
});

it('offers a scoped retry when event evidence cannot be loaded', async () => {
    const { open, button } = await eventMount(); requests.get.mockRejectedValueOnce({ response: { data: { message: 'Event unavailable.' } } });
    await open(); expect(root.querySelector('[role="alert"]').textContent).toContain('Event unavailable.');
    button('Retry event').click(); await settle();
    expect(root.querySelector('[data-selected-event]')).not.toBeNull();
});

it('never guesses an event id from a player discrepancy', async () => {
    const { props } = await eventMount(); props.data.games[0].issues = ['Player 75 has no strength summary.']; await nextTick();
    expect(root.querySelector('[data-event-finding]')).toBeNull();
    expect(requests.get).not.toHaveBeenCalled();
});

it('opens event evidence from unchecked findings too', async () => {
    const { props, open } = await eventMount(); props.data.games[0].issues = [];
    props.data.games[0].unchecked = ['Event 75 has ambiguous unit participation.']; await nextTick(); await open();
    expect(root.querySelector('h3').textContent).toContain('ambiguous unit participation');
});

it('keeps withdrawn status visible on the selected event', async () => {
    const value = eventFixture(); value.event.withdrawn_at = '2026-12-04T11:00:00Z';
    const { open } = await eventMount(value); await open(); expect(root.textContent).toContain('Withdrawn event');
});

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
