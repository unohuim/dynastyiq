/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import SharedRoster from './SharedRoster.vue';
import JoinWaitlist from '../Communities/JoinWaitlist.vue';
import AppLayout from '../../layouts/AppLayout.vue';
import { rosterValue, sortRosterRows } from './shared-roster';

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, usePage: () => ({ props: { shell: { csrf: 'fixture-csrf' } } }) }));
vi.mock('../../layouts/AppLayout.vue', () => ({ default: { name: 'AppLayoutStub', template: '<div><slot /></div>' } }));
const player = (id, name, age, goals, cap) => ({ id, name, age, position: 'C', roster_slot: 'C',
    roster_group: 'active', is_goalie: false, source: 'nhl_season', cap_hit_label: cap == null ? '—' : `$${(cap / 1000000).toFixed(2)}M`,
    stats: { g: goals, cap_hit: cap }, contract: cap == null ? null : { seasons: [{ season_key: 20262027, label: '2026-27', cap_hit: cap, cap_hit_label: `$${(cap / 1000000).toFixed(2)}M` }] } });
const fixture = () => {
    const players = [player(2, 'Zulu Skater', 22, 2, 2000000), player(1, 'Alpha Skater', 30, 5, 5000000), player(3, 'Missing Sample', null, null, null)];
    const value = { league: { id: 1, name: 'Shared League', platform: 'fantrax' },
        team: { id: 10, platform_team_id: 'shared', name: 'Shared Team', avatar_url: null },
        publicLockedTeamId: 'shared', customCap: false, salaryCap: 10000000, capLimitsBySeason: {}, capAdjustmentsByTeam: {},
        teams: [{ id: 'shared', name: 'Shared Team', players }, { id: 'foreign', name: 'Private Team', players: [player(99, 'Private Player', 28, 9, 9000000)] }],
        ownedDraftPicks: [{ id: 1, year: '2027', draft_name: 'Entry', round: 1, pick: 2, original_team: 'Original Team' }],
        rosterStats: { season: '20262027', configured: true, groups: [
            { key: 'skater', label: 'Skaters', headings: [{ key: 'cap_hit', label: 'Cap Hit' }, { key: 'g', label: 'G' }], players },
            { key: 'goalie', label: 'Goalies', headings: [{ key: 'cap_hit', label: 'Cap Hit' }, { key: 'wins', label: 'W' }], players: [{ ...player(4, 'Pro Goalie', 29, 0, null), position: 'G', roster_slot: 'G', is_goalie: true, stats: { wins: 3, cap_hit: null } }] },
            { key: 'minor', label: 'Minor League · Skaters', headings: [{ key: 'gp', label: 'GP' }, { key: 'pts', label: 'PTS' }], players: [{ ...player(5, 'Prospect', 19, 1, null), source: 'stats', roster_group: 'minor', league: 'OHL', team: 'Junior Team', stats: { gp: 10, pts: 20 } }] },
            { key: 'minor_goalie', label: 'Minor League · Goalies', headings: [{ key: 'gaa', label: 'GAA', decimals: 2 }, { key: 'sv_pct', label: 'SV%', decimals: 3 }], players: [{ ...player(6, 'Young Goalie', 20, 0, null), position: 'G', roster_slot: 'G', is_goalie: true, roster_group: 'minor', source: 'stats', stats: { gaa: 2.5, sv_pct: 0.924 } }] },
        ] } };
    value.teams[0].players = value.rosterStats.groups.flatMap(group => group.players);
    return value;
};
let app, host, props, fetchMock;
const mount = (transform = value => value) => {
    props = reactive(transform(fixture()));
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(SharedRoster, props) }); app.mount(host);
};
const group = key => host.querySelector(`[data-roster-group="${key}"]`);
const ids = (key = 'skater') => [...group(key).querySelectorAll('[data-roster-table] [data-player-id]')].map(row => Number(row.dataset.playerId));
const click = async label => { host.querySelector(`[aria-label="${label}"]`).click(); await nextTick(); };
const overlay = () => document.body.querySelector('[data-app-loading-overlay]');
let frames;
let frameId;
const paint = async () => {
    const pending = [...frames.values()];
    frames.clear();
    pending.forEach(callback => callback(0));
    await nextTick();
    await Promise.resolve();
    await nextTick();
};
const finishRendering = async () => { await paint(); await paint(); };
const tab = async key => {
    host.querySelector(`#shared-${key}-tab`).click();
    await nextTick();
    await finishRendering();
};

beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-22T12:00:00Z'));
    frames = new Map(); frameId = 0;
    vi.stubGlobal('requestAnimationFrame', callback => { frames.set(++frameId, callback); return frameId; });
    vi.stubGlobal('cancelAnimationFrame', id => frames.delete(id));
    fetchMock = vi.fn(() => Promise.reject(new Error('Unexpected request'))); vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { app?.unmount(); host?.remove(); app = null; host = null; vi.unstubAllGlobals(); vi.useRealTimers(); });

it('uses the standard application layout', () => { expect(SharedRoster.layout).toBe(AppLayout); });
it('opens on Players and preserves canonical roster order', () => { mount(); expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true'); expect(ids()).toEqual([2, 1, 3]); });
it('starts with Pro Roster expanded and Minor League collapsed', () => { mount(); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false'); expect(host.querySelector('#shared-roster-minors-panel').style.display).toBe('none'); });
it('starts owned draft picks collapsed and opens saved contents without fetching', async () => { mount(); const toggle = host.querySelector('#shared-roster-picks-toggle'); const panel = host.querySelector('#shared-roster-picks-panel'); expect(toggle.getAttribute('aria-expanded')).toBe('false'); expect(panel.style.display).toBe('none'); expect(panel.hasAttribute('inert')).toBe(true); toggle.click(); await nextTick(); expect(toggle.getAttribute('aria-expanded')).toBe('true'); expect(panel.hasAttribute('inert')).toBe(false); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true'); expect(fetchMock).not.toHaveBeenCalled(); });
it('resets the public draft pick accordion for a changed team scope', async () => { mount(); host.querySelector('#shared-roster-picks-toggle').click(); await nextTick(); props.publicLockedTeamId = 'another-team'; await nextTick(); expect(host.querySelector('#shared-roster-picks-toggle').getAttribute('aria-expanded')).toBe('false'); });
it('keeps skaters and goalies within their matching pro or minor accordion', () => { mount(); for (const [section, keys] of [['pro', ['skater', 'goalie']], ['minors', ['minor', 'minor_goalie']]]) { expect([...host.querySelector(`[data-roster-section="${section}"]`).querySelectorAll('[data-roster-group]')].map(node => node.dataset.rosterGroup)).toEqual(keys); } });
it('toggles roster sections independently without fetching data', async () => { mount(); host.querySelector('#shared-roster-minors-toggle').click(); await nextTick(); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('true'); host.querySelector('#shared-roster-pro-toggle').click(); await nextTick(); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('false'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('true'); expect(fetchMock).not.toHaveBeenCalled(); });
it('links disclosure buttons to named regions and makes closed contents inert', async () => { mount(); const toggle = host.querySelector('#shared-roster-minors-toggle'); const panel = host.querySelector(`#${toggle.getAttribute('aria-controls')}`); expect(panel.getAttribute('role')).toBe('region'); expect(panel.getAttribute('aria-labelledby')).toBe(toggle.id); expect(panel.getAttribute('aria-hidden')).toBe('true'); expect(panel.hasAttribute('inert')).toBe(true); toggle.click(); await nextTick(); expect(panel.getAttribute('aria-hidden')).toBe('false'); expect(panel.hasAttribute('inert')).toBe(false); });
it('preserves table sorting when a roster accordion closes and reopens', async () => { mount(); await click('Sort Skaters by G'); const toggle = host.querySelector('#shared-roster-pro-toggle'); toggle.click(); await nextTick(); toggle.click(); await nextTick(); expect(ids()).toEqual([1, 2, 3]); expect(group('skater').querySelector('th[aria-sort="descending"]').textContent).toContain('G'); });
it('resets accordion defaults after visiting Cap and returning to Players', async () => { mount(); host.querySelector('#shared-roster-minors-toggle').click(); await nextTick(); await tab('cap'); host.querySelector('#shared-roster-minors-toggle').click(); host.querySelector('#shared-roster-picks-toggle').click(); await nextTick(); await tab('players'); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false'); expect(host.querySelector('#shared-roster-picks-toggle').getAttribute('aria-expanded')).toBe('false'); });
it('resets accordion defaults and sorting when the shared team scope changes', async () => { mount(); await click('Sort Skaters by G'); host.querySelector('#shared-roster-minors-toggle').click(); host.querySelector('#shared-roster-pro-toggle').click(); await nextTick(); props.publicLockedTeamId = 'new-team'; await nextTick(); expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false'); expect(ids()).toEqual([2, 1, 3]); });
it('uses native disclosure buttons with reduced-motion-aware rotating carets', async () => { mount(); const toggle = host.querySelector('#shared-roster-pro-toggle'); expect(toggle.tagName).toBe('BUTTON'); expect(toggle.type).toBe('button'); const caret = toggle.querySelector('svg'); expect(caret.classList.contains('motion-reduce:transition-none')).toBe(true); expect(caret.classList.contains('rotate-180')).toBe(true); toggle.click(); await nextTick(); expect(caret.classList.contains('rotate-180')).toBe(false); });
it('shows only Players and Cap tabs with picks above player stats', () => { mount(); expect([...host.querySelectorAll('[role="tab"]')].map(node => node.textContent)).toEqual(['Stats', 'Cap']); expect(host.innerHTML.indexOf('Owned Draft Picks')).toBeLessThan(host.innerHTML.indexOf('Player stats')); });
it('renders future pick years rounds and origins without inventing slot numbers', () => { mount(value => ({ ...value, ownedDraftPicks: [{ id: 'future:asset', year: '2028', draft_name: 'Future Draft Picks', round: 7, pick: null, overall_pick: null, original_team: 'Trade Partner' }] })); const picks = host.querySelector('[data-shared-draft-picks]'); expect(picks.textContent).toContain('2028'); expect(picks.textContent).toContain('Round 7'); expect(picks.textContent).toContain('Originally Trade Partner'); expect(picks.textContent).not.toContain('Pick null'); expect(picks.textContent).not.toContain('overall'); });
it('orders responsive table columns as player age cap and then categories', () => { mount(); expect([...group('skater').querySelectorAll('thead button')].map(node => node.textContent.trim().split(' ')[0])).toEqual(['Player', 'Pos', 'Age', 'Cap', 'G']); });
it('sorts goals descending on the first column click', async () => { mount(); await click('Sort Skaters by G'); expect(ids()).toEqual([1, 2, 3]); });
it('toggles a clicked category to ascending with missing values last', async () => { mount(); await click('Sort Skaters by G'); await click('Sort Skaters by G'); expect(ids()).toEqual([2, 1, 3]); });
it('sorts player names alphabetically', async () => { mount(); await click('Sort Skaters by Player'); expect(ids()).toEqual([1, 3, 2]); });
it('sorts ages numerically without converting unknown ages to zero', async () => { mount(); await click('Sort Skaters by Age'); expect(ids()).toEqual([1, 2, 3]); });
it('sorts cap hits by numeric dollars rather than the formatted label', async () => { mount(); await click('Sort Skaters by Cap Hit'); expect(ids()).toEqual([1, 2, 3]); });
it('publishes accessible sort direction and its indicator', async () => { mount(); await click('Sort Skaters by G'); const button = host.querySelector('[aria-label="Sort Skaters by G"]'); expect(button.closest('th').getAttribute('aria-sort')).toBe('descending'); expect(button.textContent).toContain('↓'); });
it('uses one accessible sortable table on mobile and desktop', async () => { mount(); const region = group('skater').querySelector('[data-roster-table]'); expect(region.getAttribute('role')).toBe('region'); expect(region.getAttribute('tabindex')).toBe('0'); expect(region.classList.contains('hidden')).toBe(false); expect(group('skater').querySelectorAll('table')).toHaveLength(1); expect(group('skater').querySelector('ul')).toBeNull(); await click('Sort Skaters by G'); expect(ids()).toEqual([1, 2, 3]); });
it('shows only a plain direction arrow on the active heading', async () => { mount(); await click('Sort Skaters by G'); let arrow = group('skater').querySelector('thead [aria-hidden]'); expect(arrow.textContent).toBe('↓'); expect(arrow.hasAttribute('class')).toBe(false); expect(group('skater').querySelectorAll('thead [aria-hidden]')).toHaveLength(1); await click('Sort Skaters by G'); expect(arrow.textContent).toBe('↑'); await click('Sort Skaters by Age'); expect(host.querySelector('[aria-label="Sort Skaters by G"]').querySelector('span')).toBeNull(); });
it('restores exact roster order with the text reset action', async () => { mount(); await click('Sort Skaters by Player'); await click('Reset Skaters to roster order'); expect(ids()).toEqual([2, 1, 3]); expect(host.querySelector('[aria-label="Reset Skaters to roster order"]')).toBeNull(); });
it('omits dropdowns standalone direction buttons and unsorted arrow icons', () => { mount(); expect(host.querySelector('select')).toBeNull(); expect(host.querySelector('[aria-label^="Reverse "]')).toBeNull(); expect(group('skater').querySelectorAll('thead [aria-hidden]')).toHaveLength(0); expect(host.textContent).not.toContain('↕'); });
it('keeps each tables sort state independent', async () => { mount(); await click('Sort Goalies by W'); expect(group('skater').querySelector('th[aria-sort="descending"]')).toBeNull(); expect(ids()).toEqual([2, 1, 3]); });
it('retains a selected sort when returning from Cap', async () => { mount(); await click('Sort Skaters by G'); await tab('cap'); await tab('players'); expect(ids()).toEqual([1, 2, 3]); });
it('retains identity and age cap and category values in compact rows', () => { mount(); const row = group('skater').querySelector('[data-player-id="2"]'); expect(row.querySelector('th').textContent).toContain('Zulu Skater'); expect([...row.querySelectorAll('td')].map(cell => cell.textContent)).toEqual(['', 'C', '22', '$2.00M', '2']); });
it('omits cap from minor columns while retaining league and team context', () => { mount(); expect(group('minor').querySelector('thead').textContent).not.toContain('Cap Hit'); expect(group('minor').querySelector('tbody th').textContent).toContain('OHL · Junior Team'); expect([...group('minor').querySelectorAll('tbody td')].map(cell => cell.textContent)).toEqual(['', 'C', '19', '10', '20']); });
it('preserves minor goalie decimal rates in the responsive table', () => { mount(); const text = group('minor_goalie').querySelector('[data-roster-table]').textContent; expect(text).toContain('2.50'); expect(text).toContain('0.924'); });
it('renders Cap immediately with the selected shared team and saved contracts', async () => { mount(); await tab('cap'); const cap = host.querySelector('[data-shared-cap]'); expect(host.querySelector('h1').textContent).toBe('Shared Team'); expect(cap.textContent).toContain('Zulu Skater'); expect(cap.textContent).toContain('$2.00M'); });
it('does not refetch the roster when opening an already hydrated Cap panel', async () => { mount(); await tab('cap'); expect(fetchMock).not.toHaveBeenCalled(); });
it('shows saved projected cap values without exposing projection editing', async () => { mount(value => { value.teams[0].cap_contract_projections = { '3': { seasons: { '20272028': { projected_cap_hit: 3000000 } } } }; return value; }); await tab('cap'); expect(host.querySelector('[data-shared-cap]').textContent).toContain('$3.00M · projected'); expect(fetchMock).not.toHaveBeenCalled(); });
it('never falls back to another teams cap data', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-shared-cap]').textContent).not.toContain('Private Player'); expect(host.querySelector('[data-shared-cap]').textContent).not.toContain('Private Team'); });
it('exposes no team selector checkbox or cap mutation controls', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-shared-cap] select')).toBeNull(); expect(host.querySelector('[data-shared-cap] form')).toBeNull(); expect(host.querySelector('[data-shared-cap] input')).toBeNull(); expect(host.textContent).not.toContain('Add buyout'); });
it('omits the cap space summary and limits strip from the public roster', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-cap-space-row]')).toBeNull(); expect(host.querySelector('[id^="shared-cap-summary-"]')).toBeNull(); expect(host.querySelector('[aria-label="Toggle cap summary"]')).toBeNull(); expect(host.textContent).not.toContain('Cap ceiling'); expect(host.textContent).not.toContain('Buyouts & retentions'); });
it('keeps Stats as plain text and Cap boxed while sharing compact identity', async () => {
    mount();
    const first = group('skater').querySelector('[data-player-id="2"]');
    const identity = first.querySelector('th').innerHTML;
    for (const cell of host.querySelectorAll('[data-cap-cell="stat"]')) {
        expect([...cell.classList].some(name => name.startsWith('bg-') || name.startsWith('ring-') || name.startsWith('rounded'))).toBe(false);
        expect(cell.classList.contains('tabular-nums')).toBe(true);
    }
    const cells = first.querySelectorAll('[data-cap-cell="stat"]');
    expect(cells[0].textContent).toBe('$2.00M');
    expect(cells[0].classList.contains('text-cyan-200')).toBe(true);
    expect(cells[1].textContent).toBe('2');
    expect(cells[1].classList.contains('text-slate-200')).toBe(true);
    expect(group('minor_goalie').textContent).toContain('0.924');
    await tab('cap');
    const second = group('skater').querySelector('[data-player-id="2"]');
    expect(second.querySelector('th').innerHTML).toBe(identity);
    const amount = second.querySelector('[data-cap-cell="contract"]');
    expect(amount.classList.contains('ring-1')).toBe(true);
    expect(amount.classList.contains('bg-slate-50')).toBe(true);
});
it('preserves every group and player order when switching between Stats and Cap', async () => { mount(); const original = Object.fromEntries(['skater', 'goalie', 'minor', 'minor_goalie'].map(key => [key, ids(key)])); await click('Sort Skaters by G'); const sorted = ids(); await tab('cap'); expect(ids()).toEqual(sorted); for (const key of ['goalie', 'minor', 'minor_goalie']) expect(ids(key)).toEqual(original[key]); await tab('players'); expect(ids()).toEqual(sorted); });
it('closes other accordions while keeping saved draft picks available on Cap', async () => { mount(); host.querySelector('#shared-roster-minors-toggle').click(); host.querySelector('#shared-roster-picks-toggle').click(); await nextTick(); await tab('cap'); expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false'); expect(host.querySelector('#shared-roster-picks-toggle').getAttribute('aria-expanded')).toBe('false'); expect(host.querySelector('[data-shared-draft-picks]').textContent).toContain('Original Team'); expect(fetchMock).not.toHaveBeenCalled(); });
it('retains a cap-season sort and reset when returning to Stats', async () => { mount(); await tab('cap'); await click('Sort Skaters by 2026-27'); expect(ids()).toEqual([1, 2, 3]); await tab('players'); expect(ids()).toEqual([1, 2, 3]); expect(group('skater').querySelector('thead [aria-hidden]')).toBeNull(); await click('Reset Skaters to roster order'); expect(ids()).toEqual([2, 1, 3]); });
it('restores compact cap identity cells and boxed contract amounts', async () => { mount(value => { Object.assign(value.teams[0].players[0], { avatar_url: '/player.png', team_abbrev: 'NYR' }); return value; }); await tab('cap'); const row = host.querySelector('[data-cap-player-id="2"]'); expect(row.querySelector('img').getAttribute('src')).toBe('/player.png'); expect(row.querySelector('th').textContent).toContain('NYR'); expect(row.textContent).toContain('22'); const amount = row.querySelector('[data-cap-cell="contract"]'); expect(amount.textContent).toBe('$2.00M'); expect(amount.classList.contains('ring-1')).toBe(true); });
it('uses the former indigo RFA and green UFA boxes only in the first expiry column', async () => { mount(value => { value.capLimitsBySeason = { '20272028': { ceiling: 10000000 }, '20282029': { ceiling: 10000000 } }; for (const [index, status] of [[0, 'RFA'], [1, 'UFA']]) Object.assign(value.teams[0].players[index].contract, { expiry_status: status, last_season_key: 20262027 }); return value; }); await tab('cap'); const rfa = host.querySelector('[data-cap-player-id="2"] [data-cap-cell="expiry"]'); const ufa = host.querySelector('[data-cap-player-id="1"] [data-cap-cell="expiry"]'); expect(rfa.textContent).toBe('RFA'); expect(rfa.classList.contains('bg-indigo-50')).toBe(true); expect(ufa.textContent).toBe('UFA'); expect(ufa.classList.contains('bg-emerald-50')).toBe(true); expect(host.querySelectorAll('[data-cap-cell="expiry"]')).toHaveLength(2); expect(host.querySelector('[data-cap-player-id="2"] [data-cap-cell="contract"]').textContent).toBe('$2.00M'); });
it('restores the free agent status box beside an already expired player', async () => { mount(value => { value.teams[0].players[2].contract = { expiry_status: 'RFA', last_season_key: 20252026, seasons: [] }; return value; }); await tab('cap'); const row = host.querySelector('[data-cap-player-id="3"]'); const status = row.querySelector('td span'); expect(status.textContent).toBe('RFA'); expect(status.classList.contains('text-indigo-700')).toBe(true); });
it('keeps unknown expiry unknown instead of inventing a free agent box', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-cap-cell="expiry"]')).toBeNull(); });
it('restores custom contract type columns while retaining the saved salary basis', async () => { mount(value => { value.customCap = true; Object.assign(value.teams[0].players[0], { fantasy_salary: { cap_hit: 1000000, label: '$1.00M' }, fantasy_contract_code: { code: 'A2', label: 'Two years', years_remaining: 2 } }); return value; }); await tab('cap'); const row = host.querySelector('[data-cap-player-id="2"]'); expect(row.textContent).toContain('A2'); expect(row.querySelector('[data-cap-cell="contract"]').textContent).toBe('$1.00M'); expect(host.querySelector('thead').textContent).toContain('Type'); expect(host.querySelector('[id^="shared-cap-summary-"]')).toBeNull(); });
it('shows the app-wide loading overlay when switching Stats to Cap', async () => {
    mount();
    expect(host.querySelector('[data-cap-skeleton]')).toBeNull();
    await tab('cap');
    expect(host.querySelector('#shared-cap-panel').getAttribute('aria-busy')).toBe('true');
    expect(overlay().getAttribute('role')).toBe('status');
    expect(overlay().textContent.trim()).toBe('Loading cap sheet…');
    expect(overlay().parentElement).toBe(document.body);
    expect(host.contains(overlay())).toBe(false);
    expect(host.querySelector('[data-cap-skeleton]')).toBeNull();
    expect(group('skater').querySelector('[data-roster-cell-value]').classList.contains('opacity-100')).toBe(true);
    expect(group('skater').querySelector('[data-player-id="2"] th').textContent).toContain('Zulu Skater');
    expect(fetchMock).not.toHaveBeenCalled();
});
it('removes the overlay after the tab transition while retaining sorting', async () => {
    mount();
    await click('Sort Skaters by G');
    host.querySelector('#shared-roster-minors-toggle').click();
    await nextTick();
    const before = ids();
    await tab('cap');
    await finishRendering();
    await nextTick();
    expect(host.querySelector('#shared-cap-panel').getAttribute('aria-busy')).toBe('false');
    expect(host.querySelector('[data-cap-skeleton]')).toBeNull();
    expect(group('skater').querySelector('[data-roster-cell-value]').classList.contains('opacity-100')).toBe(true);
    expect(group('skater').querySelector('[data-cap-cell="contract"]').textContent).toBe('$5.00M');
    expect(ids()).toEqual(before);
    expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false');
    expect(fetchMock).not.toHaveBeenCalled();
});
it('keeps loading until the latest tab has rendered and painted', async () => {
    mount();
    await tab('cap');
    await tab('players');
    expect(host.querySelector('#shared-players-panel').getAttribute('aria-busy')).toBe('true');
    await vi.advanceTimersByTimeAsync(60000);
    expect(overlay()).not.toBeNull();
    await paint();
    expect(overlay()).not.toBeNull();
    await paint();
    expect(overlay()).toBeNull();
    expect(host.querySelector('#shared-players-panel').getAttribute('aria-busy')).toBe('false');
    expect(fetchMock).not.toHaveBeenCalled();
});
it('restarts rendering feedback when the active Cap tab is clicked again', async () => {
    mount();
    await tab('cap');
    await tab('cap');
    expect(overlay()).not.toBeNull();
    await finishRendering();
    expect(overlay()).toBeNull();
    expect(host.querySelector('#shared-cap-panel').getAttribute('aria-busy')).toBe('false');
});
it('loads on the initially active Stats tab and resets accordions while retaining sorting', async () => {
    mount();
    await click('Sort Skaters by G');
    const before = ids();
    for (const section of ['pro', 'minors', 'picks']) host.querySelector(`#shared-roster-${section}-toggle`).click();
    await nextTick();
    expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('false');
    await tab('players');
    expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('#shared-roster-picks-toggle').getAttribute('aria-expanded')).toBe('false');
    expect(overlay().classList.contains('sr-only')).toBe(false);
    expect(overlay()).not.toBeNull();
    expect(ids()).toEqual(before);
    await finishRendering();
    expect(overlay()).toBeNull();
    expect(host.querySelector('#shared-players-panel').getAttribute('aria-busy')).toBe('false');
    for (const section of ['pro', 'minors', 'picks']) host.querySelector(`#shared-roster-${section}-toggle`).click();
    await nextTick();
    await tab('cap');
    expect(host.querySelector('#shared-roster-pro-toggle').getAttribute('aria-expanded')).toBe('true');
    expect(host.querySelector('#shared-roster-minors-toggle').getAttribute('aria-expanded')).toBe('false');
    expect(host.querySelector('#shared-roster-picks-toggle').getAttribute('aria-expanded')).toBe('false');
    expect(ids()).toEqual(before);
    expect(fetchMock).not.toHaveBeenCalled();
});
it('resets pending cap loading for another shared team and respects reduced motion', async () => {
    mount();
    await tab('cap');
    expect(overlay().querySelector('[data-loading-spinner]').classList.contains('motion-reduce:animate-none')).toBe(true);
    expect(host.querySelector('[data-roster-cell-value]').classList.contains('motion-reduce:transition-none')).toBe(true);
    props.publicLockedTeamId = 'another-team';
    await nextTick();
    await finishRendering();
    expect(overlay()).toBeNull();
    expect(host.querySelector('#shared-players-panel').getAttribute('aria-busy')).toBe('false');
    expect(host.querySelector('[data-cap-skeleton]')).toBeNull();
});
it('cleans up pending loading animation frames when the public page unmounts', async () => {
    mount();
    await tab('cap');
    app.unmount(); app = null;
    expect(frames.size).toBe(0);
    await finishRendering();
    expect(host.childElementCount).toBe(0);
    expect(overlay()).toBeNull();
});
it('supports keyboard tab selection and moves focus to Cap', async () => { mount(); host.querySelector('#shared-players-tab').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true })); await nextTick(); await finishRendering(); await finishRendering(); await nextTick(); expect(host.querySelector('#shared-cap-tab').getAttribute('aria-selected')).toBe('true'); expect(document.activeElement.id).toBe('shared-cap-tab'); });
it('keeps a missing locked team explicit rather than showing an available foreign team', async () => { mount(value => ({ ...value, publicLockedTeamId: 'missing' })); await tab('cap'); expect(host.textContent).toContain('No roster cap data'); expect(host.textContent).not.toContain('Private Player'); });
it('keeps measured zero and negative numeric values sortable', () => { const rows = [{ id: 1, stats: { g: -2 } }, { id: 2, stats: { g: 0 } }, { id: 3, stats: { g: 4 } }]; expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([3, 2, 1]); });
it('keeps missing values last in both numeric directions', () => { const rows = [{ id: 1, stats: { g: null } }, { id: 2, stats: { g: 0 } }, { id: 3, stats: { g: 2 } }]; expect(sortRosterRows(rows, 'g').map(row => row.id)).toEqual([2, 3, 1]); expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([3, 2, 1]); });
it('uses original roster order as a stable tiebreaker', () => { const rows = [player(2, 'B', 20, 5, null), player(1, 'A', 20, 5, null)]; expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([2, 1]); });
it('does not mutate source rows when sorting or resetting', () => { const rows = fixture().rosterStats.groups[0].players; const before = JSON.stringify(rows); sortRosterRows(rows, 'g', 'desc'); const reset = sortRosterRows(rows); expect(JSON.stringify(rows)).toBe(before); expect(reset).not.toBe(rows); expect(reset).toEqual(rows); });
it('sorts rates by their numeric value', () => { const rows = [{ id: 1, stats: { sv_pct: 0.9 } }, { id: 2, stats: { sv_pct: 0.924 } }]; expect(sortRosterRows(rows, 'sv_pct', 'desc').map(row => row.id)).toEqual([2, 1]); });
it('preserves currency labels missing values and measured zeros in presentation', () => { expect(rosterValue({ cap_hit_label: '$8.50M' }, { key: 'cap_hit' })).toBe('$8.50M'); expect(rosterValue({ stats: { g: 0 } }, { key: 'g' })).toBe('0'); expect(rosterValue({ stats: { g: null } }, { key: 'g' })).toBe('—'); });


it('renders saved roster and picks immediately without a request or loading gate', () => {
    mount();
    expect(host.textContent).toContain('Zulu Skater');
    expect(host.textContent).toContain('Original Team');
    expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true');
    expect(host.querySelector('[data-shared-roster-loading]')).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
});

it('does not invoke a legacy refresh URL supplied with saved page data', () => {
    mount(value => ({ ...value, refreshUrl: '/shared/rosters/token/refresh' }));
    expect(host.textContent).toContain('Zulu Skater');
    expect(host.querySelector('[data-shared-roster-loading]')).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
});


it('covers the entire viewport above app navigation without moving roster content', async () => {
    mount();
    const roster = group('skater');
    await tab('players');
    for (const token of ['fixed', 'inset-0', 'z-[200]', 'bg-slate-950/70', 'backdrop-blur-sm']) {
        expect(overlay().classList.contains(token)).toBe(true);
    }
    expect(overlay().getAttribute('aria-live')).toBe('polite');
    expect(overlay().getAttribute('aria-atomic')).toBe('true');
    expect(overlay().querySelector('[data-loading-spinner]').getAttribute('aria-hidden')).toBe('true');
    expect(group('skater')).toBe(roster);
    expect(host.querySelector('header [role="status"]')).toBeNull();
    expect(host.querySelector('[data-cap-skeleton]')).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
});
it('keeps the app-wide overlay absent on initial saved rendering and after expiry', async () => {
    mount();
    expect(overlay()).toBeNull();
    await tab('cap');
    expect(overlay()).not.toBeNull();
    await finishRendering();
    expect(overlay()).toBeNull();
    await tab('players');
    expect(overlay().textContent.trim()).toBe('Loading player stats…');
    expect(document.body.querySelectorAll('[data-app-loading-overlay]')).toHaveLength(1);
});

it('paints the loading overlay before changing tab content', async () => {
    mount();
    host.querySelector('#shared-cap-tab').click();
    await nextTick();
    expect(overlay()).not.toBeNull();
    expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true');
    await paint();
    expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true');
    await paint();
    expect(host.querySelector('#shared-cap-tab').getAttribute('aria-selected')).toBe('true');
    expect(overlay()).not.toBeNull();
    await finishRendering();
    expect(overlay()).toBeNull();
});
it('cancels an obsolete selection before it changes the roster', async () => {
    mount();
    host.querySelector('#shared-cap-tab').click();
    await nextTick();
    host.querySelector('#shared-players-tab').click();
    await nextTick();
    await finishRendering();
    expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true');
    expect(overlay()).not.toBeNull();
    await finishRendering();
    expect(overlay()).toBeNull();
    expect(frames.size).toBe(0);
});

it('shows a failed provider refresh without hiding the saved roster', () => {
    mount(value => ({ ...value, rosterRefreshError: 'Fantrax could not refresh this roster and draft picks. Showing saved data.' }));
    expect(host.querySelector('[role="alert"]').textContent).toContain('Showing saved data.');
    expect(ids()).toEqual([2, 1, 3]);
    expect(overlay()).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
});


it('places Claim at the far right of the existing team header without a dedicated row', () => {
    mount(value => ({ ...value, claim: { requested: false, url: '/claim' } }));
    const button = host.querySelector('[data-roster-claim]');
    expect(button.textContent).toBe('Claim');
    expect(button.getAttribute('aria-pressed')).toBe('false');
    const header = host.querySelector('main > header');
    expect(button.parentElement).toBe(header);
    expect(header.lastElementChild).toBe(button);
    expect(button.classList.contains('ml-auto')).toBe(true);
    expect(button.classList.contains('shrink-0')).toBe(true);
    expect(header.classList.contains('flex-wrap')).toBe(false);
    expect(host.innerHTML.indexOf('data-roster-claim')).toBeLessThan(host.innerHTML.indexOf('role="tablist"'));
});
it('restores Requested from saved applicant state', () => {
    mount(value => ({ ...value, claim: { requested: true, url: '/claim' } }));
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Requested');
    expect(host.querySelector('[data-roster-claim]').getAttribute('aria-pressed')).toBe('true');
    expect(host.textContent).toContain('Your interest has been recorded.');
});
it('posts explicit request intent with CSRF and changes to Requested after success', async () => {
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ requested: true }) });
    mount(value => ({ ...value, claim: { requested: false, url: '/claim' } }));
    host.querySelector('[data-roster-claim]').click();
    for (let i = 0; i < 6; i++) await nextTick();
    expect(fetchMock).toHaveBeenCalledWith('/claim', expect.objectContaining({ method: 'POST',
        credentials: 'same-origin', body: JSON.stringify({ requested: true }),
        headers: expect.objectContaining({ 'X-CSRF-TOKEN': 'fixture-csrf' }) }));
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Requested');
});
it('withdraws the existing request when Requested is clicked', async () => {
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ requested: false }) });
    mount(value => ({ ...value, claim: { requested: true, url: '/claim' } }));
    host.querySelector('[data-roster-claim]').click();
    for (let i = 0; i < 6; i++) await nextTick();
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ requested: false });
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Claim');
});
it('prevents duplicate claim submissions while the request is pending', async () => {
    fetchMock.mockImplementation(() => new Promise(() => {}));
    mount(value => ({ ...value, claim: { requested: false, url: '/claim' } }));
    host.querySelector('[data-roster-claim]').click();
    host.querySelector('[data-roster-claim]').click();
    await nextTick();
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(host.querySelector('[data-roster-claim]').disabled).toBe(true);
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Saving…');
});
it('keeps Requested and exposes an error when withdrawal fails', async () => {
    fetchMock.mockResolvedValue({ ok: false, json: async () => ({ message: 'Please sign in again.' }) });
    mount(value => ({ ...value, claim: { requested: true, url: '/claim' } }));
    host.querySelector('[data-roster-claim]').click();
    for (let i = 0; i < 6; i++) await nextTick();
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Requested');
    expect(host.querySelector('[role="alert"]').textContent).toBe('Please sign in again.');
});
it('cancels a pending claim on unmount', async () => {
    fetchMock.mockImplementation(() => new Promise(() => {}));
    mount(value => ({ ...value, claim: { requested: false, url: '/claim' } }));
    host.querySelector('[data-roster-claim]').click(); await nextTick();
    const signal = fetchMock.mock.calls[0][1].signal;
    app.unmount(); app = null;
    expect(signal.aborted).toBe(true);
});
it('resets claim state when the shared team changes', async () => {
    mount(value => ({ ...value, claim: { requested: true, url: '/claim-one' } }));
    props.claim = { requested: false, url: '/claim-two' }; await nextTick();
    expect(host.querySelector('[data-roster-claim]').textContent).toBe('Claim');
});


it('offers community waitlist joining without selecting a team', () => {
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(JoinWaitlist, { communityName: 'Community A', joined: false, joinUrl: '/join' }) }); app.mount(host);
    expect(host.textContent).toContain('Community A');
    expect(host.querySelector('button').textContent).toBe('Join Waitlist');
    expect(host.querySelector('select')).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
});
it('restores joined community state separately from a team claim', () => {
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(JoinWaitlist, { communityName: 'Community A', joined: true, joinUrl: '/join' }) }); app.mount(host);
    expect(host.querySelector('button').textContent).toBe('Leave Waitlist');
    expect(host.textContent).toContain('does not change your existing teams or withdraw individual team requests');
});
it('submits explicit community waitlist intent with the existing CSRF token', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => '11111111-1111-4111-8111-111111111111' });
    fetchMock.mockResolvedValue({ ok: true, json: async () => ({ joined: true }) });
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(JoinWaitlist, { communityName: 'Community A', joined: false, joinUrl: '/join' }) }); app.mount(host);
    host.querySelector('button').click(); for (let i = 0; i < 12; i++) await nextTick();
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ joined: true, request_id: '11111111-1111-4111-8111-111111111111' });
    expect(fetchMock.mock.calls[0][1].headers['X-CSRF-TOKEN']).toBe('fixture-csrf');
    expect(host.querySelector('button').textContent).toBe('Leave Waitlist');
});
it('keeps community membership unchanged after a failed leave request', async () => {
    vi.stubGlobal('crypto', { randomUUID: () => '11111111-1111-4111-8111-111111111111' });
    fetchMock.mockResolvedValue({ ok: false, json: async () => ({ message: 'Could not confirm' }) });
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(JoinWaitlist, { communityName: 'Community A', joined: true, joinUrl: '/join' }) }); app.mount(host);
    host.querySelector('button').click(); for (let i = 0; i < 12; i++) await nextTick();
    expect(host.querySelector('button').textContent).toBe('Leave Waitlist');
    expect(host.querySelector('[role="alert"]').textContent).toBe('Could not confirm');
});

it('resets public waitlist state when a different community invitation is opened', async () => {
    const invitation = reactive({ communityName: 'Community A', joined: true, joinUrl: '/join-a' });
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(JoinWaitlist, invitation) }); app.mount(host);
    invitation.communityName = 'Community B'; invitation.joined = false; invitation.joinUrl = '/join-b'; await nextTick();
    expect(host.querySelector('button').textContent).toBe('Join Waitlist');
    expect(fetchMock).not.toHaveBeenCalled();
});
