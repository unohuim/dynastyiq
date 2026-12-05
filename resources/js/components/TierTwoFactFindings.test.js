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
        onRepairGame: value => events.push(['game-repair', value]), onCancel: () => events.push(['cancel']),
        onSources: () => events.push(['sources']), onRetry: () => events.push(['retry']), ...extra });
    app = createApp({ setup: () => () => h(TierTwoFactFindings, { ...props }) });
    app.mount(root);
    await nextTick();
    const button = label => [...root.querySelectorAll('button')].find(element => element.textContent === label);
    return { props, events, button };
}

afterEach(() => { app?.unmount(); root?.remove(); app = null; root = null; });

const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await nextTick(); };

it('requires confirmation before requesting automatic game repair', async () => {
    const { events, button } = await mount();
    button('Repair').click(); await nextTick();
    expect(events).toEqual([]);
    button('Confirm repair').click();
    expect(events).toEqual([['game-repair', { game_id: 2026020001, player_id: null, event_id: null }]]);
});

it('offers one repair action without a source-versus-fact choice', async () => {
    await mount();
    expect(root.querySelectorAll('[data-game-repair-action]')).toHaveLength(1);
    expect(root.textContent).not.toContain('Rebuild this game’s facts');
    expect(root.textContent).not.toContain('Re-import & recheck this game');
});

it('allows the same repair action for missing source prerequisites', async () => {
    const { props, button, events } = await mount();
    props.data.games[0].blocked = true; await nextTick();
    button('Repair').click(); await nextTick(); button('Confirm repair').click();
    expect(events).toContainEqual(['game-repair', { game_id: 2026020001, player_id: null, event_id: null }]);
});

it('allows cancelling a full game reimport confirmation', async () => {
    const { events, button } = await mount();
    button('Repair').click(); await nextTick();
    button('Cancel repair').click(); await nextTick();
    expect(button('Confirm repair')).toBeUndefined();
    expect(events).toEqual([]);
});

it('disables reimport admission while the parent request is pending', async () => {
    const { button } = await mount({ busy: true });
    expect(button('Repair').disabled).toBe(true);
});

it('clears reimport confirmation when changing games', async () => {
    const { props, button } = await mount({ focusedGameId: 2026020001 });
    button('Repair').click(); await nextTick();
    props.focusedGameId = 2026020002; await nextTick();
    expect(button('Confirm repair')).toBeUndefined();
});

it('requests a scoped reimport from event inspection without leaving the event', async () => {
    const { open, events, button } = await eventMount(); await open();
    button('Repair').click(); await nextTick();
    button('Confirm repair').click(); await nextTick();
    expect(events).toContainEqual(['game-repair', { game_id: 2026020001, player_id: null, event_id: 75 }]);
    expect(root.querySelector('[aria-label="Event evidence"]')).not.toBeNull();
});

it('shows a failed reimport admission while retaining event evidence', async () => {
    const { open, props } = await eventMount(); await open();
    props.error = 'Another import owns this game.'; await nextTick();
    expect(root.querySelector('[role="alert"]').textContent).toContain('Another import owns this game.');
    expect(root.querySelector('[data-event-diagnosis]')).not.toBeNull();
});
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

it('preserves the clicked discrepancy in raw evidence', async () => {
    const { open } = await eventMount(); await open();
    expect(root.querySelector('[data-saved-event-finding]').textContent).toContain('Event 75 disagrees with EV unit exposure.');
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
    expect(root.querySelector('[data-saved-event-finding]').textContent).toContain('disagrees with EV');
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
    expect(root.querySelector('[data-saved-event-finding]').textContent).toContain('ambiguous unit participation');
});

it('keeps withdrawn status visible on the selected event', async () => {
    const value = eventFixture(); value.event.withdrawn_at = '2026-12-04T11:00:00Z';
    const { open } = await eventMount(value); await open(); expect(root.textContent).toContain('Withdrawn event');
});

const boundaryFixture = () => {
    const value = eventFixture();
    value.event.type = 'goal';
    value.units[0] = { ...value.units[0], unit_type: 'G', comparison_second: 120,
        members: [{ nhl_player_id: 201, name: 'Test Goalie', shifts: [] }] };
    value.units.push({ ...value.units[0], unit_id: 4, unit_shift_id: 9, unit_type: 'PP', unit_strength: 'PP',
        strength_agrees: true, comparison_second: 119, uses_prior_second: true,
        end: { ...value.units[0].end, seconds_in_game: 120 }, members: [{ nhl_player_id: 101, name: 'Test Skater', shifts: [] }] });
    return value;
};

it('leads with affected player names and expected versus classified strength', async () => {
    const { open } = await eventMount(boundaryFixture()); await open();
    const diagnosis = root.querySelector('[data-event-diagnosis]');
    expect(diagnosis.textContent).toContain('Test Goalie');
    expect(diagnosis.textContent).toContain('Expected PP · Classified EV');
    expect(diagnosis.textContent).not.toContain('Test Skater');
});

it('identifies the goalie boundary pattern only when both sides of the timing comparison exist', async () => {
    const { open } = await eventMount(boundaryFixture()); await open();
    expect(root.querySelector('h3').textContent).toBe('Goalie strength classification disagrees at the goal timestamp');
    expect(root.querySelector('[data-boundary-explanation]').textContent).toContain('Likely cause');
});

it('does not claim a boundary cause when the supporting skater unit disagrees too', async () => {
    const value = boundaryFixture(); value.units[1].strength_agrees = false;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-boundary-explanation]')).toBeNull();
});

it('does not borrow a different teams boundary evidence', async () => {
    const value = boundaryFixture(); value.units[1].team = 'BOS';
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-boundary-explanation]')).toBeNull();
});

it('requires the supporting skater shift to end at the event time', async () => {
    const value = boundaryFixture(); value.units[1].end.seconds_in_game = 121;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-boundary-explanation]')).toBeNull();
});

it('does not infer a timing cause from an unknown event clock', async () => {
    const value = boundaryFixture(); value.event.clock.seconds_in_game = null;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-boundary-explanation]')).toBeNull();
});

it('requires the comparison seconds themselves to differ by exactly one', async () => {
    const value = boundaryFixture(); value.units[1].comparison_second = 118;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-boundary-explanation]')).toBeNull();
});

it('keeps raw identifiers shifts and all linked units collapsed initially', async () => {
    const { open } = await eventMount(); await open();
    const raw = root.querySelector('[data-raw-evidence]');
    expect(raw.getAttribute('aria-hidden')).toBe('true');
    expect(raw.classList.contains('grid-rows-[0fr]')).toBe(true);
    expect(raw.textContent).toContain('NHL situation code');
    expect(raw.textContent).toContain('Raw shift');
});

it('expands raw evidence through an accessible disclosure', async () => {
    const { open, button } = await eventMount(); await open();
    button('Raw evidence').click(); await nextTick();
    expect(button('Raw evidence').getAttribute('aria-expanded')).toBe('true');
    const raw = root.querySelector('[data-raw-evidence]');
    expect(button('Raw evidence').getAttribute('aria-controls')).toBe(raw.id);
    expect(raw.getAttribute('aria-hidden')).toBe('false');
    expect(raw.classList.contains('grid-rows-[1fr]')).toBe(true);
});

it('keeps the all plays list collapsed until explicitly requested', async () => {
    const { open, button } = await eventMount(); await open();
    expect(root.querySelector('[data-full-timeline]').getAttribute('aria-hidden')).toBe('true');
    button('All surrounding plays (1)').click(); await nextTick();
    expect(root.querySelector('[data-full-timeline]').getAttribute('aria-hidden')).toBe('false');
});

it('shows the penalty clock and participant in compact context', async () => {
    const { open } = await eventMount(); await open();
    const context = root.querySelector('[aria-label="Key event context"]');
    expect(context.textContent).toContain('Test Defender');
    expect(context.textContent).toContain('18:00 remaining');
    expect(context.textContent).toContain('tripping · 2 min');
});

it('omits routine plays with unchanged manpower from compact context', async () => {
    const value = eventFixture(); const manpower = { away_skaters: 5, home_skaters: 5, away_goalie: true, home_goalie: true };
    value.timeline.push({ event_id: 33, type: 'hit', clock: value.event.clock, manpower },
        { event_id: 34, type: 'takeaway', clock: value.event.clock, manpower });
    const { open } = await eventMount(value); await open();
    const context = root.querySelector('[aria-label="Key event context"]');
    expect(context.textContent).not.toContain('takeaway');
    expect(root.querySelector('[data-full-timeline]').textContent).toContain('takeaway');
});

it('includes recorded manpower changes in compact context', async () => {
    const value = eventFixture(); value.timeline[0].manpower = { away_skaters: 5, home_skaters: 5 };
    value.timeline.push({ event_id: 33, type: 'faceoff', clock: value.event.clock,
        manpower: { away_skaters: 5, home_skaters: 4 } });
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[aria-label="Key event context"]').textContent).toContain('faceoff');
});

it('keeps agreeing units out of the affected player summary', async () => {
    const value = eventFixture(); value.units[0].strength_agrees = true;
    const { open } = await eventMount(value); await open();
    expect(root.querySelectorAll('[data-affected-unit]')).toHaveLength(0);
    expect(root.querySelector('[data-event-unit]')).not.toBeNull();
});

it('reports repeated links without inventing a strength disagreement', async () => {
    const value = eventFixture(); value.units[0].strength_agrees = true; value.units[0].link_count = 2;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('h3').textContent).toBe('Event is linked repeatedly to the same unit');
    expect(root.querySelector('[data-affected-unit]').textContent).toContain('Repeated links');
});

it('detects repeated unit and strength across different linked intervals', async () => {
    const value = eventFixture(); value.units[0].strength_agrees = true;
    value.units.push({ ...value.units[0], unit_shift_id: 9 });
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('h3').textContent).toBe('Event is linked repeatedly to the same unit');
});

it('resets disclosure state when opening the event again', async () => {
    const { open, button } = await eventMount(); await open();
    button('Raw evidence').click(); await nextTick(); button('← Back to findings').click(); await settle(); await open();
    expect(button('Raw evidence').getAttribute('aria-expanded')).toBe('false');
});

it('supplies the named event diagnosis to the enclosing drawer', async () => {
    const contexts = []; const { props, open, button } = await eventMount(boundaryFixture());
    props.onEventContext = value => contexts.push(value); await nextTick(); await open();
    expect(contexts.at(-1)).toMatchObject({ players: ['Test Goalie'], game: { game_id: 2026020001 } });
    button('← Back to findings').click(); await settle(); expect(contexts.at(-1)).toBeNull();
});

it('does not manufacture a name when an affected unit has no membership evidence', async () => {
    const value = eventFixture(); value.units[0].members = [];
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-affected-unit]').textContent).toContain('Unknown player');
});

it('keeps an unavailable strength comparison distinct from agreement', async () => {
    const value = eventFixture(); value.units[0].strength_agrees = null;
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('h3').textContent).toBe('Unit comparison needs more evidence');
});

it('uses a distinct event timestamp heading for a non-goal boundary finding', async () => {
    const value = boundaryFixture(); value.event.type = 'shot-on-goal';
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('h3').textContent).toBe('Goalie strength classification disagrees at the event timestamp');
});

async function exposureMount() {
    const mounted = await mount({ exposureFocus: true, focusedGameId: 2026020001 });
    mounted.props.data.games[0].issues = ['Event 75 disagrees with EV unit exposure.'];
    mounted.props.data.focus = { game_id: 2026020001, exposure_scope: { player_id: 101, strength: 'PP' },
        affected_players: [{ nhl_player_id: 101, name: 'Viktor Arvidsson', attempts: [{ fact_id: 4, event_id: 32,
            play_by_play_id: 500, strength: 'PP', clock: { period: 1, remaining: '12:00', elapsed: '08:00' } }] }] };
    await nextTick();
    return mounted;
}

it('shows only the attempts related to the selected player exposure finding by default', async () => {
    await exposureMount();
    expect(root.querySelector('[data-exposure-findings]').textContent).toContain('Viktor Arvidsson');
    expect(root.querySelector('[data-exposure-findings]').textContent).toContain('Event 32');
    expect(root.textContent).not.toContain('Event 75');
    expect(requests.get).not.toHaveBeenCalled();
});

it('requires an explicit all game issues action before showing unrelated events', async () => {
    const { button } = await exposureMount();
    button('Show all game issues').click(); await nextTick();
    expect(root.textContent).toContain('Event 75');
    expect(root.textContent).toContain('All game issues · includes other players');
    button('Back to selected player findings').click(); await nextTick();
    expect(root.textContent).not.toContain('Event 75');
});

it('passes the selected player with the real NHL event number to the inspector', async () => {
    await exposureMount(); requests.get.mockResolvedValue({ data: eventFixture() });
    root.querySelector('[data-event-finding]').click(); await settle();
    expect(requests.get).toHaveBeenCalledWith('/admin/nhl-game-imports/facts/event', { params: {
        season: '20262027', fact_type: 'on_ice', game_id: 2026020001, event_id: 32, player_id: 101,
    } });
});

it('leads a selected player attempt with that players exposure conflict rather than goalie findings', async () => {
    await exposureMount(); const value = eventFixture(); value.units = [];
    value.player = { nhl_player_id: 101, name: 'Viktor Arvidsson', attempt_strength: 'PP', event_strength: 'PP',
        matching_exposure_seconds: 0, exposure: [{ strength: 'EV', seconds: 600 }], shifts: [] };
    requests.get.mockResolvedValue({ data: value });
    root.querySelector('[data-event-finding]').click(); await settle();
    expect(root.querySelector('h3').textContent).toBe('Viktor Arvidsson: PP attempt has no matching ice-time exposure');
    expect(root.querySelector('[data-player-exposure]').textContent).toContain('EV 600s');
});

it('returns to the exact player attempt and restores its keyboard focus', async () => {
    const { button } = await exposureMount(); requests.get.mockResolvedValue({ data: eventFixture() });
    root.querySelector('[data-event-finding]').click(); await settle();
    button('← Back to findings').click(); await settle();
    expect(document.activeElement.getAttribute('data-event-finding')).toBe('2026020001:32:101');
    expect(root.querySelector('[data-exposure-findings]')).not.toBeNull();
});

it('does not replace a corrected player finding with other game errors', async () => {
    const { props } = await exposureMount(); props.data.focus.affected_players = []; await nextTick();
    expect(root.textContent).toContain('No currently unmatched attempts fit the selected player');
    expect(root.textContent).not.toContain('Event 75');
});

it('keeps player scope when retrying an evidence request', async () => {
    const { button } = await exposureMount(); requests.get.mockRejectedValueOnce(new Error('Unavailable'));
    root.querySelector('[data-event-finding]').click(); await settle();
    requests.get.mockResolvedValue({ data: eventFixture() }); button('Retry event').click(); await settle();
    expect(requests.get.mock.calls.at(-1)[1].params.player_id).toBe(101);
});

it('shows penalty strength separately from equal skater counts after a goalie pull', async () => {
    const value = eventFixture(); value.event.team_id = 2; value.event.strength = 'PK';
    value.event.manpower = { away_skaters: 5, home_skaters: 5, away_goalie: false, home_goalie: true };
    value.event.penalty_state = { teams: { 1: 'PP', 2: 'PK' }, quality: 'pass', issues: [] };
    const { open } = await eventMount(value); await open();
    const event = root.querySelector('[data-selected-event]');
    expect(event.textContent).toContain('Penalty timeline: PK');
    expect(event.textContent).toContain('TOR 5 vs BOS 5 skaters');
    expect(event.textContent).toContain('TOR net empty');
});

it('does not present unconfirmed penalty reconstruction as verified strength', async () => {
    const value = eventFixture(); value.event.team_id = 2;
    value.event.penalty_state = { teams: { 1: 'PP', 2: 'PK' }, quality: 'unknown', issues: ['penalty_history_unconfirmed'] };
    const { open } = await eventMount(value); await open();
    expect(root.querySelector('[data-selected-event]').textContent).toContain('Evidence needs review');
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
    it('does not dispatch repairs on rendering or selecting confirmation', async () => {
        const { button, events } = await mount();
        expect(events).toEqual([]);
        button('Repair').click();
        expect(events).toEqual([]);
    });
    it('shows a confirmation step for a targeted game rebuild', async () => {
        const { button } = await mount();
        button('Repair').click(); await nextTick();
        expect(button('Confirm repair')).toBeTruthy();
        expect(root.textContent).toContain('Check prerequisites and repair this game');
    });
    it('lets the operator cancel confirmation', async () => {
        const { button, events } = await mount();
        button('Repair').click(); await nextTick();
        button('Cancel repair').click();
        expect(events).toEqual([]);
    });
    it('disables repair during a pending action', async () => {
        const { button } = await mount({ busy: true });
        expect(button('Repair').disabled).toBe(true);
    });
    it('disables repair when the saved game already has active repair work', async () => {
        const { props, button } = await mount();
        props.data.games[0].repair = { status: 'running' }; await nextTick();
        expect(button('Repair').disabled).toBe(true);
    });
    it('directs source blockers to Tier 1 instead of offering a derived rebuild', async () => {
        const { props, button, events } = await mount();
        props.data.games[0].blocked = true; await nextTick();
        expect(button('Repair')).toBeDefined();
        expect(button('Rebuild this game’s facts')).toBeUndefined();
        button('Inspect Tier 1 sources').click();
        expect(events).toEqual([['sources']]);
    });
    it('keeps unavailable evidence explicit', async () => {
        const { props } = await mount();
        props.data.games[0].repairable = false; props.data.games[0].quality = 'unchecked';
        props.data.games[0].unchecked = ['Ambiguous shift boundary.']; await nextTick();
        expect(root.textContent).toContain('Ambiguous shift boundary.');
        expect(root.textContent).toContain('Unverified evidence is checked first');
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
