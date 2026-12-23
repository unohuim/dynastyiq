/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import SharedRoster from './SharedRoster.vue';
import AppLayout from '../../layouts/AppLayout.vue';
import { rosterValue, sortRosterRows } from './shared-roster';

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }));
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
const tab = async key => { host.querySelector(`#shared-${key}-tab`).click(); await nextTick(); };

beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-22T12:00:00Z'));
    fetchMock = vi.fn(() => Promise.reject(new Error('Unexpected request'))); vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { app?.unmount(); host?.remove(); app = null; host = null; vi.unstubAllGlobals(); vi.useRealTimers(); });

it('uses the standard application layout', () => { expect(SharedRoster.layout).toBe(AppLayout); });
it('opens on Players and preserves canonical roster order', () => { mount(); expect(host.querySelector('#shared-players-tab').getAttribute('aria-selected')).toBe('true'); expect(ids()).toEqual([2, 1, 3]); });
it('shows only Players and Cap tabs with picks above player stats', () => { mount(); expect([...host.querySelectorAll('[role="tab"]')].map(node => node.textContent)).toEqual(['players', 'cap']); expect(host.innerHTML.indexOf('Owned Draft Picks')).toBeLessThan(host.innerHTML.indexOf('Player stats')); });
it('renders future pick years rounds and origins without inventing slot numbers', () => { mount(value => ({ ...value, ownedDraftPicks: [{ id: 'future:asset', year: '2028', draft_name: 'Future Draft Picks', round: 7, pick: null, overall_pick: null, original_team: 'Trade Partner' }] })); const picks = host.querySelector('[data-shared-draft-picks]'); expect(picks.textContent).toContain('2028'); expect(picks.textContent).toContain('Round 7'); expect(picks.textContent).toContain('Originally Trade Partner'); expect(picks.textContent).not.toContain('Pick null'); expect(picks.textContent).not.toContain('overall'); });
it('orders responsive table columns as player age cap and then categories', () => { mount(); expect([...group('skater').querySelectorAll('thead button')].map(node => node.textContent.trim().split(' ')[0])).toEqual(['Player', 'Age', 'Cap', 'G']); });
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
it('retains identity and age cap and category values in compact rows', () => { mount(); const row = group('skater').querySelector('[data-player-id="2"]'); expect(row.querySelector('th').textContent).toContain('C · Zulu Skater'); expect([...row.querySelectorAll('td')].map(cell => cell.textContent)).toEqual(['22', '$2.00M', '2']); });
it('omits cap from minor columns while retaining league and team context', () => { mount(); expect(group('minor').querySelector('thead').textContent).not.toContain('Cap Hit'); expect(group('minor').querySelector('tbody th').textContent).toContain('OHL · Junior Team'); expect([...group('minor').querySelectorAll('tbody td')].map(cell => cell.textContent)).toEqual(['19', '10', '20']); });
it('preserves minor goalie decimal rates in the responsive table', () => { mount(); const text = group('minor_goalie').querySelector('[data-roster-table]').textContent; expect(text).toContain('2.50'); expect(text).toContain('0.924'); });
it('renders Cap immediately with the selected shared team and saved contracts', async () => { mount(); await tab('cap'); const cap = host.querySelector('[data-shared-cap]'); expect(cap.textContent).toContain('Shared Team · Cap'); expect(cap.textContent).toContain('Zulu Skater'); expect(cap.textContent).toContain('$2.00M'); });
it('does not refetch the roster when opening an already hydrated Cap panel', async () => { mount(); await tab('cap'); expect(fetchMock).not.toHaveBeenCalled(); });
it('shows saved projected cap values without exposing projection editing', async () => { mount(value => { value.teams[0].cap_contract_projections = { '3': { seasons: { '20272028': { projected_cap_hit: 3000000 } } } }; return value; }); await tab('cap'); expect(host.querySelector('[data-shared-cap]').textContent).toContain('$3.00M · projected'); expect(fetchMock).not.toHaveBeenCalled(); });
it('never falls back to another teams cap data', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-shared-cap]').textContent).not.toContain('Private Player'); expect(host.querySelector('[data-shared-cap]').textContent).not.toContain('Private Team'); });
it('exposes no team selector or cap mutation controls', async () => { mount(); await tab('cap'); expect(host.querySelector('[data-shared-cap] select')).toBeNull(); expect(host.querySelector('[data-shared-cap] form')).toBeNull(); expect(host.querySelector('[data-shared-cap] input:not([type="checkbox"])')).toBeNull(); expect(host.textContent).not.toContain('Add buyout'); });
it('shows existing cap totals when summary rows are selected', async () => { mount(); await tab('cap'); const checkbox = host.querySelector('[data-shared-cap] input[type="checkbox"]'); checkbox.checked = true; checkbox.dispatchEvent(new Event('change', { bubbles: true })); await nextTick(); expect(host.querySelector('[data-shared-cap]').textContent).toContain('Roster cap'); expect(host.querySelector('[data-shared-cap]').textContent).toContain('$7.00M'); expect(fetchMock).not.toHaveBeenCalled(); });
it('supports keyboard tab selection and moves focus to Cap', async () => { mount(); host.querySelector('#shared-players-tab').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true })); await nextTick(); await nextTick(); expect(host.querySelector('#shared-cap-tab').getAttribute('aria-selected')).toBe('true'); expect(document.activeElement.id).toBe('shared-cap-tab'); });
it('keeps a missing locked team explicit rather than showing an available foreign team', async () => { mount(value => ({ ...value, publicLockedTeamId: 'missing' })); await tab('cap'); expect(host.textContent).toContain('No roster cap data'); expect(host.textContent).not.toContain('Private Player'); });
it('keeps measured zero and negative numeric values sortable', () => { const rows = [{ id: 1, stats: { g: -2 } }, { id: 2, stats: { g: 0 } }, { id: 3, stats: { g: 4 } }]; expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([3, 2, 1]); });
it('keeps missing values last in both numeric directions', () => { const rows = [{ id: 1, stats: { g: null } }, { id: 2, stats: { g: 0 } }, { id: 3, stats: { g: 2 } }]; expect(sortRosterRows(rows, 'g').map(row => row.id)).toEqual([2, 3, 1]); expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([3, 2, 1]); });
it('uses original roster order as a stable tiebreaker', () => { const rows = [player(2, 'B', 20, 5, null), player(1, 'A', 20, 5, null)]; expect(sortRosterRows(rows, 'g', 'desc').map(row => row.id)).toEqual([2, 1]); });
it('does not mutate source rows when sorting or resetting', () => { const rows = fixture().rosterStats.groups[0].players; const before = JSON.stringify(rows); sortRosterRows(rows, 'g', 'desc'); const reset = sortRosterRows(rows); expect(JSON.stringify(rows)).toBe(before); expect(reset).not.toBe(rows); expect(reset).toEqual(rows); });
it('sorts rates by their numeric value', () => { const rows = [{ id: 1, stats: { sv_pct: 0.9 } }, { id: 2, stats: { sv_pct: 0.924 } }]; expect(sortRosterRows(rows, 'sv_pct', 'desc').map(row => row.id)).toEqual([2, 1]); });
it('preserves currency labels missing values and measured zeros in presentation', () => { expect(rosterValue({ cap_hit_label: '$8.50M' }, { key: 'cap_hit' })).toBe('$8.50M'); expect(rosterValue({ stats: { g: 0 } }, { key: 'g' })).toBe('0'); expect(rosterValue({ stats: { g: null } }, { key: 'g' })).toBe('—'); });
