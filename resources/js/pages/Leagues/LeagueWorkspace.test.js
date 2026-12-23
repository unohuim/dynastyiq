/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive, ref } from 'vue';
import Workspace from './LeagueWorkspace.vue';
import LeagueIndex from './Index.vue';
import { createLeagueState } from './league-state';
import { locallySlicedStatsRows } from '../../components/StatsPage/stats-utils';
const mocks = vi.hoisted(() => ({ reload: vi.fn(), notify: vi.fn(), fetch: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, Link: { props: ['href'], template: '<a :href="href"><slot /></a>' }, router: { reload: mocks.reload }, usePage: () => ({ props: { shell: { csrf: 'test-csrf' } } }) }));
vi.mock('reka-ui', async () => {
    const { h } = await import('vue');
    const wrapper = { setup: (_, { slots, attrs }) => () => h('div', attrs, slots.default?.()) };
    return { ...await vi.importActual('reka-ui'), DialogRoot: { props: ['open'], setup: (props, { slots }) => () => props.open ? h('div', slots.default?.()) : null }, DialogPortal: wrapper, DialogOverlay: wrapper, DialogContent: wrapper, DialogTitle: wrapper, DialogDescription: wrapper };
});
const league = (extra = {}) => ({ id: 1, name: 'Champions League of Hockey', platform: 'fantrax', logo_url: null, visible: true, href: '/leagues/1', visibility_url: '/leagues/1/visibility', ...extra });
const payload = (extra = {}) => ({ leagues: [league(), league({ id: 2, name: 'Super Duper League', href: '/leagues/2', visibility_url: '/leagues/2/visibility' })], leagueOptions: [league(), league({ id: 2, name: 'Super Duper League', href: '/leagues/2', visibility_url: '/leagues/2/visibility' })], activeLeague: league(), activeLeagueId: 1, currentUserId: 7, teams: [{ id: 'one', name: 'Calgary Gunners', owned_by_me: true, players: [] }, { id: 'two', name: 'Arizona Diamondbacks', players: [] }], canShowLeagueStats: false, canEditLeagueSettings: true, canManageLeague: true, leagueShape: {}, leagueStatsPerspectives: [], scoringAlignmentCategories: [], scoringMappingOptions: [], fantraxContractCodes: [], orderUrl: '/leagues/order', playersPayloadUrl: '/leagues/1/players-payload', capSettingsUpdateUrl: '/leagues/1/cap-settings', drafting: { rows: [], status_text: 'Scheduled', has_canonical_draft: false, create_url: '/leagues/1/drafts' }, ...extra });
let app;
let host;
let current;
let sync;
const button = label => [...host.querySelectorAll('button')].find(item => item.getAttribute('aria-label') === label || item.textContent.trim() === label);
const settle = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); await nextTick(); };
const mount = (extra = {}, component = Workspace) => {
    current = reactive(payload(extra)); sync = ref(null);
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(component, component === Workspace ? { payload: current } : current) });
    app.provide('notify', mocks.notify); app.provide('leagueSyncStatus', sync); app.mount(host);
};
const click = async label => { button(label).click(); await settle(); };
const fill = async (label, value) => { const input = host.querySelector(`[aria-label="${label}"]`); input.value = value; input.dispatchEvent(new Event('input', { bubbles: true })); await settle(); };
const state = (extra = {}) => createLeagueState(payload(extra), { nextTick, loadStats: vi.fn(), notify: mocks.notify, logosChanged: vi.fn(), request: mocks.fetch, csrf: 'test-csrf' });
const compactRoster = () => {
    const player = (id, name, cap, minor = false) => ({ id, name, position: 'C', age: 25, roster_group: minor ? 'minor' : 'active', team_abbrev: 'EDM', contract: { seasons: [{ season_key: 20262027, label: '2026-27', cap_hit: cap, cap_hit_label: `$${(cap / 1000000).toFixed(2)}M` }] } });
    const teams = [{ id: 'one', name: 'Calgary Gunners', owned_by_me: true, players: [player(11, 'Zulu Player', 5000000), player(12, 'Alpha Player', 1000000), player(13, 'Minor Player', 500000, true)], owned_draft_picks: [{ id: 'future:one', year: '2027', round: 1, original_team: 'Calgary Gunners' }] },
        { id: 'two', name: 'Arizona Diamondbacks', players: [player(21, 'Other Player', 2000000)], owned_draft_picks: [{ id: 'future:two', year: '2028', round: 2, original_team: 'Arizona Diamondbacks' }] }];
    const report = { headings: [{ key: 'name', label: 'Player' }, { key: 'g', label: 'G' }, { key: 'sog', label: 'SOG' }], data: [
        { player_id: 12, name: 'Different report label', fantasy_team_id: 'one', g: 4, sog: 0 },
        { player_id: 11, name: 'Zulu Player', fantasy_team_id: 'one', g: 1, sog: 9 },
        { player_id: 21, fantasy_team_id: 'two', g: 2, sog: 5 },
        { player_id: 31, fantasy_team_id: null, g: 0, sog: 6 },
    ] };
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => String(url).includes('resource=players') ? report
        : String(url).includes('resource=teams') ? { headings: [], data: [] }
            : String(url).includes('free-agents-payload') ? { freeAgents: [player(31, 'Free Agent', 900000)] }
                : { teams, canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload', playersFreeAgentsPayloadUrl: '/leagues/1/free-agents-payload' } }));
    return { teams, canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload' };
};
const rosterIds = () => [...host.querySelectorAll('[data-league-roster] [data-roster-section="pro"] [data-cap-player-id]')].map(row => Number(row.dataset.capPlayerId));
const changeRosterTeam = async index => { const select = host.querySelector('[aria-label="Roster team"]'); select.value = index === -1 ? '__all_players__' : index === -2 ? '__free_agents__' : index === 0 ? 'one' : 'two'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle(); };
beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-11-30T16:00:00Z')); vi.clearAllMocks(); localStorage.clear();
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => ({ message: 'Saved.', teams: payload().teams, drafting: { has_canonical_draft: true, rows: [], status_text: 'Scheduled' } }) });
    vi.stubGlobal('fetch', mocks.fetch);
});
afterEach(() => { app?.unmount(); host?.remove(); app = null; vi.unstubAllGlobals(); vi.useRealTimers(); });

it('opens on Teams regardless of the previous legacy Draft preference', () => {
    localStorage.setItem('diq:league-ui:1', JSON.stringify({ activeTab: 'draft' }));
    mount(); expect(button('teams').getAttribute('aria-current')).toBe('page');
});
it('provides all league sections in the Vue navigation', () => {
    mount(); for (const label of ['overview', 'draft', 'Stats', 'teams', 'cap', 'standings', 'activity']) expect(button(label)).toBeDefined();
});
it('renders a persistent desktop league sidebar with provider identity', () => {
    mount(); const sidebar = host.querySelector('[aria-label="League navigation"]');
    expect(sidebar.textContent).toContain('2 connected leagues'); expect(sidebar.textContent).toContain('fantrax');
});
it('uses the same league list inside the mobile chooser drawer', async () => {
    mount(); await click('Choose league');
    expect(host.querySelectorAll('a[href="/leagues/2"]')).toHaveLength(2);
    expect(button('Close league drawer')).toBeDefined();
});
it('filters the league chooser locally without a server request', async () => {
    mount(); await click('Choose league');
    const inputs = [...host.querySelectorAll('input[placeholder="Search leagues…"]')];
    inputs.at(-1).value = 'Super'; inputs.at(-1).dispatchEvent(new Event('input', { bubbles: true })); await settle();
    expect(host.querySelectorAll('a[href="/leagues/1"]')).toHaveLength(1); expect(mocks.fetch).not.toHaveBeenCalled();
});
it('marks the active league and uses initials when a logo is absent', () => {
    mount(); const selected = host.querySelector('a[aria-current="page"]');
    expect(selected.textContent).toContain('CH'); expect(selected.getAttribute('href')).toBe('/leagues/1');
});
it('uses an available league logo without substituting a screenshot asset', () => {
    mount({ leagues: [league({ logo_url: '/logos/my-team.png' })] });
    expect(host.querySelector('img[src="/logos/my-team.png"]')).not.toBeNull();
});
it('filters teams locally', async () => {
    mount(); await fill('Search teams', 'Calgary');
    expect(host.querySelectorAll('tbody tr')).toHaveLength(1); expect(mocks.fetch).not.toHaveBeenCalled();
});
it('uses linked owner avatars ahead of a provider team logo in team rows', () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', logo_url: '/team.png', owner_avatar_urls: ['/discord-owner.png'], owner_avatar_url: '/fallback.png', players: [] }] });
    const row = host.querySelector('tbody tr');
    expect(row.querySelector('img').getAttribute('src')).toBe('/discord-owner.png');
    expect(row.querySelector('img[src="/team.png"]')).toBeNull();
    expect(row.querySelector('img[src="/fallback.png"]')).toBeNull();
});
it('shows up to three linked owners in their supplied order', () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', owner_avatar_urls: ['/a.png', '/b.png', '/c.png', '/d.png'], players: [] }] });
    expect([...host.querySelectorAll('tbody tr img')].map(image => image.getAttribute('src'))).toEqual(['/a.png', '/b.png', '/c.png']);
});
it('uses the singular owner avatar when the owner list is empty', () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', owner_avatar_urls: [], owner_avatar_url: '/owner.png', players: [] }] });
    expect(host.querySelector('tbody tr img').getAttribute('src')).toBe('/owner.png');
});
it('renders the server-supplied default avatar without inventing a new image policy', () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', owner_avatar_urls: [], owner_avatar_url: '/configured-default-avatar.png', players: [] }] });
    expect(host.querySelector('tbody tr img').getAttribute('src')).toBe('/configured-default-avatar.png');
});
it('uses the legacy team placeholder only when no owner avatar is supplied', () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', logo_url: '/provider-logo.png', owner_avatar_urls: [], owner_avatar_url: null, players: [] }] });
    const row = host.querySelector('tbody tr');
    expect(row.querySelector('img')).toBeNull();
    expect(row.textContent).toContain('TM');
});
it('updates team avatars in place when refreshed metadata arrives', async () => {
    mount({ teams: [{ id: 'one', name: 'Calgary Gunners', owner_avatar_urls: ['/old.png'], players: [] }] });
    current.teams = [{ id: 'one', name: 'Calgary Gunners', owner_avatar_urls: ['/new.png'], players: [] }];
    await settle();
    expect(host.querySelector('tbody tr img').getAttribute('src')).toBe('/new.png');
    expect(host.querySelectorAll('tbody tr')).toHaveLength(1);
});
it('does not invent record or points columns absent from the statistics report', () => {
    mount(); const header = host.querySelector('thead');
    expect(header.textContent).not.toContain('Record'); expect(header.textContent).not.toContain('Pts');
});
it('shows an explicit explanation when league scoring has not been aligned', () => {
    mount(); expect(host.textContent).toContain('Align scoring categories in league settings');
});
it('opens the existing league management controls', async () => {
    mount(); await click('Manage leagues');
    expect(button('Show Super Duper League')).toBeDefined(); expect(button('Move Super Duper League up')).toBeDefined();
});
it('saves visibility immediately through the existing endpoint', async () => {
    mount(); await click('Manage leagues'); await click('Show Super Duper League');
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/2/visibility', expect.objectContaining({ method: 'PUT', body: JSON.stringify({ is_visible: false }) }));
    expect(mocks.reload).toHaveBeenCalled();
});
it('restores visibility when the server rejects the change', async () => {
    mocks.fetch.mockResolvedValue({ ok: false, json: async () => ({ message: 'Not permitted.' }) });
    mount(); await click('Manage leagues'); await click('Show Super Duper League');
    expect(button('Show Super Duper League').getAttribute('aria-checked')).toBe('true');
    expect(mocks.notify).toHaveBeenCalledWith(expect.objectContaining({ type: 'error', message: 'Not permitted.' }));
});
it('persists league order without changing provider membership', async () => {
    mount(); await click('Manage leagues'); await click('Move Super Duper League up');
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/order', expect.objectContaining({ method: 'PUT', body: JSON.stringify({ league_ids: [2, 1] }) }));
});
it('prevents a league from moving beyond the list boundary', async () => {
    mount(); await click('Manage leagues'); expect(button('Move Champions League of Hockey up').disabled).toBe(true);
});
it('keeps the drawer open when a management request fails', async () => {
    mocks.fetch.mockRejectedValue(new Error('Network unavailable'));
    mount(); await click('Manage leagues'); await click('Show Super Duper League');
    expect(button('Close league drawer')).toBeDefined();
});
it('hides league settings when the backend denies edit permission', () => {
    mount({ canEditLeagueSettings: false }); expect(button('League settings')).toBeUndefined();
});
it('opens scoring and salary settings without visiting a Blade fragment', async () => {
    mount(); await click('League settings');
    expect(host.textContent).toContain('Scoring alignment'); expect(host.textContent).toContain('Salary cap'); expect(mocks.fetch).not.toHaveBeenCalled();
});
it('loads cap rosters only when the Cap section is requested', async () => {
    mount(); expect(mocks.fetch).not.toHaveBeenCalled(); await click('cap');
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/1/players-payload', expect.any(Object));
    expect(host.querySelector('[aria-label="Salary cap planning"]')).not.toBeNull();
});
it('uses the same compact identity and boxed value cells for Stats and Cap', async () => {
    mount(compactRoster()); await click('Stats'); const statsRow = host.querySelector('[data-league-roster] [data-cap-player-id="11"]');
    expect(statsRow.querySelector('th').textContent).toContain('Zulu Player'); expect(statsRow.querySelector('th').textContent).toContain('EDM'); expect(statsRow.querySelector('[data-cap-cell="stat"]').textContent).toBe('1');
    await click('cap'); const capRow = host.querySelector('[data-league-roster] [data-cap-player-id="11"]'); expect(capRow.querySelector('th').textContent).toBe(statsRow.querySelector('th').textContent); expect(capRow.querySelector('[data-cap-cell="contract"]').textContent).toBe('$5.00M');
});
it('omits the cap space and expandable summary area from both main roster modes', async () => {
    mount(compactRoster()); await click('Stats'); expect(host.querySelector('[data-cap-space-row]')).toBeNull(); await click('cap'); expect(host.querySelector('[data-cap-space-row]')).toBeNull(); expect(host.querySelector('[aria-label="Toggle cap summary"]')).toBeNull();
});
it('starts main roster accordions with pro open and minors and draft picks closed', async () => {
    mount(compactRoster()); await click('Stats'); for (const [name, expanded] of [['Pro Roster', 'true'], ['Minor League', 'false'], ['Draft Picks', 'false']]) expect(button(`Toggle ${name}`).getAttribute('aria-expanded')).toBe(expanded);
});
it('preserves statistics sorting when switching to Cap instead of reordering players', async () => {
    mount(compactRoster()); await click('Stats'); expect(rosterIds()).toEqual([11, 12]); await click('Sort stats by G'); expect(rosterIds()).toEqual([12, 11]); await click('cap'); expect(rosterIds()).toEqual([12, 11]); await click('Sort cap by 2026-27'); expect(rosterIds()).toEqual([11, 12]); await click('Stats'); expect(rosterIds()).toEqual([11, 12]);
});
it('keeps the selected roster team across Stats and Cap', async () => {
    mount(compactRoster()); await click('Stats'); await changeRosterTeam(1); expect(rosterIds()).toEqual([21]); await click('cap'); expect(host.querySelector('[aria-label="Roster team"]').value).toBe('two'); expect(rosterIds()).toEqual([21]); expect(host.querySelector('[data-league-roster]').textContent).not.toContain('Zulu Player');
});
it('retains search and independently expanded sections when switching modes', async () => {
    mount(compactRoster()); await click('Stats'); await click('Toggle Minor League'); await click('Toggle Draft Picks'); await fill('Search players', 'Alpha'); await click('cap'); expect(button('Toggle Minor League').getAttribute('aria-expanded')).toBe('true'); expect(button('Toggle Draft Picks').getAttribute('aria-expanded')).toBe('true'); expect(host.querySelector('[aria-label="Search players"]').value).toBe('Alpha'); expect(rosterIds()).toEqual([12]);
});
it('returns to canonical roster order in either mode with the shared reset action', async () => {
    mount(compactRoster()); await click('Stats'); await click('Sort stats by G'); await click('cap'); await click('Reset roster order'); expect(rosterIds()).toEqual([11, 12]); await click('Stats'); expect(rosterIds()).toEqual([11, 12]);
});
it('uses saved owned picks for the selected team without a provider request on expansion', async () => {
    mount(compactRoster()); await click('Stats'); const before = mocks.fetch.mock.calls.length; await click('Toggle Draft Picks'); const panel = host.querySelector('[data-league-roster] [data-roster-section="picks"]'); expect(panel.textContent).toContain('2027'); expect(panel.textContent).not.toContain('2028'); expect(mocks.fetch.mock.calls.length).toBe(before); await changeRosterTeam(1); expect(panel.textContent).toContain('2028'); expect(panel.textContent).not.toContain('2027');
});
it('matches statistical values by canonical identity and preserves measured zero', async () => {
    mount(compactRoster()); await click('Stats'); const row = host.querySelector('[data-league-roster] [data-cap-player-id="12"]'); expect([...row.querySelectorAll('[data-cap-cell="stat"]')].map(cell => cell.textContent)).toEqual(['4', '0']); expect(host.querySelector('[data-league-roster]').textContent).not.toContain('Different report label');
});
it('retains all-player selection rather than replacing it with an owned Cap team', async () => {
    mount(compactRoster()); await click('Stats'); await changeRosterTeam(-1); expect(rosterIds()).toContain(21); await click('cap'); expect(host.querySelector('[aria-label="Roster team"]').value).toBe('__all_players__'); expect(rosterIds()).toContain(11); expect(rosterIds()).toContain(21); expect(host.querySelector('[aria-label="Salary cap planning"]')).toBeNull();
});
it('keeps a unique roster selector after deferred synthetic teams are inserted', async () => {
    mount(compactRoster()); await click('Stats'); expect([...host.querySelector('[aria-label="Roster team"]').options].map(option => option.value)).toEqual(['__all_players__', '__free_agents__', 'one', 'two']);
});
it('retains the Free Agents view and its values when switching to Cap', async () => {
    mount(compactRoster()); await click('Stats'); await changeRosterTeam(-2); expect(rosterIds()).toEqual([31]); expect(mocks.fetch.mock.calls.some(([url]) => url === '/leagues/1/free-agents-payload')).toBe(true); await click('cap'); expect(rosterIds()).toEqual([31]); expect(host.querySelector('[data-league-roster] [data-cap-cell="contract"]').textContent).toBe('$0.90M'); expect(host.querySelector('[data-league-roster] input[placeholder="Project"]')).toBeNull();
});
it('retains the existing cap limit management form outside the roster sheet', async () => {
    mount(compactRoster()); await click('cap'); await click('limits'); expect(button('Save season limits')).toBeDefined(); expect(host.querySelector('[data-league-roster] [data-cap-space-row]')).toBeNull();
});
it('keeps authenticated projection editing on the existing scoped endpoint', async () => {
    const extra = compactRoster(); extra.capProjectionsUpdateUrl = '/leagues/1/cap-projections'; extra.teams[0].platform_team_record_id = 101; extra.teams[0].players[0].contract = { expiry_status: 'RFA', last_season_key: 20252026, seasons: [] };
    mount(extra); await click('cap'); const input = host.querySelector('[aria-label="Zulu Player 2026-27 projected cap"]'); expect(input).not.toBeNull(); input.value = '2'; input.dispatchEvent(new Event('change', { bubbles: true })); await settle(); const call = mocks.fetch.mock.calls.find(([url]) => url === '/leagues/1/cap-projections'); expect(call[1].method).toBe('PUT'); expect(JSON.parse(call[1].body)).toMatchObject({ platform_team_id: 101, projections: [{ player_id: 11, season_key: 20262027 }] });
});
it('loads a roster when the team row is selected without a mapped statistics report', async () => {
    mount(); await click('Calgary Gunners');
    expect(button('Stats').getAttribute('aria-current')).toBe('page');
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/1/players-payload', expect.any(Object));
});
it('requests a mapped team report using the existing teams resource', async () => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => ({ data: [], headings: [] }) });
    mount({ canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload' }); await settle();
    expect(mocks.fetch.mock.calls[0][0]).toContain('resource=teams');
});
it('shows a recoverable report failure while preserving team metadata', async () => {
    mocks.fetch.mockResolvedValue({ ok: false, json: async () => ({ message: 'Report unavailable.' }) });
    mount({ canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload' }); await settle();
    expect(host.textContent).toContain('Report unavailable.'); expect(host.textContent).toContain('Calgary Gunners'); expect(button('Retry')).toBeDefined();
});
it('aborts page requests when the selected league workspace is destroyed', async () => {
    mount(); await click('cap'); const signal = mocks.fetch.mock.calls[0][1].signal;
    app.unmount(); app = null; expect(signal.aborted).toBe(true);
});
it('reuses the fixed cap season convention and currency formatter', () => {
    const model = state(); expect(model.currentCapSeasonKey()).toBe(20262027); expect(model.capMoney(1000000)).toBe('$1.00M');
});
it('keeps salary cap drafts local to each mounted workspace', () => {
    const inputs = { capLimitsBySeason: { 20262027: { ceiling: '90' } } };
    const one = state(inputs); const two = state(inputs);
    one.setCapLimitValue('20262027', 'ceiling', '100');
    expect(two.capLimitDrafts[20262027].ceiling).toBe('90'); expect(inputs.capLimitsBySeason[20262027].ceiling).toBe('90');
});
it('saves Vue cap limits from reactive drafts without scraping DOM inputs', async () => {
    const model = state(); model.setCapLimitValue('20262027', 'ceiling', '95'); await model.saveCapLimits();
    const body = JSON.parse(mocks.fetch.mock.calls[0][1].body);
    expect(body.cap_limits_by_season['20262027'].ceiling).toBe('95');
});
it('retains existing player-specific custom salary calculations', () => {
    const model = state({ customCap: true });
    const season = model.capSeasonForPlayer({ fantasy_salary: { cap_hit: 2500000, label: '$2.50' }, fantasy_contract_code: { years_remaining: 2 } }, '20262027');
    expect(season.cap_hit).toBe(2500000);
});
it('rejects unknown section names without returning to the legacy Draft default', () => {
    const model = state(); expect(model.validLeagueTab('invalid')).toBe('teams'); expect(model.validCapView('invalid')).toBe('sheet');
});
it('opens Draft Central as Vue content', async () => {
    mount(); await click('draft'); expect(host.querySelector('[aria-label="Draft Central"]')).not.toBeNull(); expect(button('my picks')).toBeDefined();
});
it('requests a structured canonical draft instead of accepting returned HTML', async () => {
    mount(); await click('draft'); const form = host.querySelector('[aria-label="Draft Central"] form');
    form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle();
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/1/drafts', expect.objectContaining({ method: 'POST', headers: expect.objectContaining({ 'X-DIQ-Leagues-Workspace': '1' }) }));
});
it('shows stored draft picks and watchlist data', async () => {
    mount({ drafting: { rows: [{ overall_pick: 1, player_name: 'Test Prospect', team_name: 'Calgary Gunners' }], queue_items: [{ id: 2, name: 'Queued Prospect' }] } });
    await click('draft'); expect(host.textContent).toContain('Test Prospect'); await click('watchlist'); expect(host.textContent).toContain('Queued Prospect');
});
it('does not offer draft setup to a member without manager permission', async () => {
    mount({ canManageLeague: false }); await click('draft'); expect(button('Set up draft')).toBeUndefined();
});
it('loads available draft players from the existing free-agent endpoint', async () => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => ({ freeAgents: [{ id: 44, name: 'Available Prospect', position: 'C' }] }) });
    mount({ playersFreeAgentsPayloadUrl: '/leagues/1/free-agents-payload' });
    await click('draft'); await click('available');
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/1/free-agents-payload', expect.objectContaining({ headers: expect.objectContaining({ Accept: 'application/json' }) }));
    expect(host.textContent).toContain('Available Prospect');
});
it('shows sync progress without adding a new row to the league navigation', async () => {
    mount(); const count = host.querySelectorAll('[aria-label="League navigation"] a').length;
    sync.value = { platform_league_id: 1, status: 'processing' }; await nextTick();
    expect(host.querySelector('[aria-label="Syncing Champions League of Hockey"]')).not.toBeNull();
    expect(host.querySelectorAll('[aria-label="League navigation"] a')).toHaveLength(count);
});
it('clears transient sync feedback and timers after completion', async () => {
    mount(); sync.value = { platform_league_id: 1, status: 'processing' }; await nextTick();
    sync.value = { platform_league_id: 1, status: 'completed' }; await nextTick(); vi.advanceTimersByTime(1800); await nextTick();
    expect(host.querySelector('[aria-label="Syncing Champions League of Hockey"]')).toBeNull();
});


it('preserves the old report until a replacement report succeeds', async () => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => ({ data: [{ fantasy_team_id: 'one', stats: { g: 12 } }], headings: [] }) });
    mount({ canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload' }); await settle();
    expect(host.textContent).toContain('12');
    mocks.fetch.mockResolvedValue({ ok: false, json: async () => ({ message: 'Unavailable.' }) });
    sync.value = { platform_league_id: 1, status: 'completed' }; await settle();
    expect(host.textContent).toContain('12'); expect(host.textContent).not.toContain('Unavailable.');
});
it('presents a preparing report as retryable instead of treating it as empty statistics', async () => {
    mocks.fetch.mockResolvedValue({ ok: true, status: 202, json: async () => ({ status: 'preparing' }) });
    mount({ canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload' }); await settle();
    expect(host.textContent).toContain('being prepared'); expect(button('Retry')).toBeDefined();
});

// The former Teams view consumed these report-defined headings and totals.
const teamReport = (extra = {}) => ({
    headings: [{ key: 'name', label: 'Team' }, { key: 'cap_hit', label: 'Cap' }, { key: 'gp', label: 'GP' }, { key: 'g', label: 'G' }, { key: 'a', label: 'A' }, { key: 'pts', label: 'PTS' }, { key: 'ppp', label: 'PPP' }, { key: 'sv_pct', label: 'SV%' }, { key: 'gaa', label: 'GAA' }],
    data: [
        { fantasy_team_id: 'two', name: 'Arizona Diamondbacks', cap_hit: 2000000, gp: 20, g: 8, a: 12, pts: 20, ppp: 0, sv_pct: 0.91, gaa: 2.5, toi_total_seconds: 7200, __team_average: { cap_hit: 1000000, gp: 10, g: 4, a: 6, pts: 10, ppp: 0, sv_pct: 0.91, gaa: 2.5 } },
        { fantasy_team_id: 'one', name: 'Calgary Gunners', cap_hit: 3000000, gp: 10, g: 8, a: 4, pts: 12, ppp: 3, sv_pct: 0.92, gaa: 2, toi_total_seconds: 3600, __team_average: { cap_hit: 3000000, gp: 10, g: 8, a: 4, pts: 12, ppp: 3, sv_pct: 0.92, gaa: 2 } },
    ],
    meta: { season: '20262027', availableSeasons: ['20252026', '20262027'], availableGameTypes: ['2', '3'], canSlice: true, supportsDateRange: true },
    ...extra,
});
const mountReport = async (data = teamReport()) => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => data });
    mount({ canShowLeagueStats: true, leagueStatsPayloadUrl: '/leagues/1/stats-payload', leagueStatsPerspectives: [{ slug: 'standard', name: 'Standard' }, { slug: 'advanced', name: 'Advanced' }], selectedLeagueStatsPerspective: 'standard' });
    await settle();
};
const change = async (label, value) => {
    const input = host.querySelector(`[aria-label="${label}"]`); input.value = value;
    input.dispatchEvent(new Event('change', { bubbles: true })); await settle();
};
const tableHeadings = () => [...host.querySelectorAll('[aria-label="Team statistics"] th')].map(cell => cell.textContent.trim().replace(/ [↑↓]$/, ''));
const tableCells = () => [...host.querySelectorAll('[aria-label="Team statistics"] tbody tr')].map(row => [...row.cells].map(cell => cell.textContent.trim()));

it('renders exactly the report-defined team categories in their supplied order', async () => {
    await mountReport();
    expect(tableHeadings()).toEqual(['Rk', 'Team', 'Cap', 'GP', 'G', 'A', 'PTS', 'PPP', 'SV%', 'GAA']);
});
it('uses report points instead of unpopulated standings metadata', async () => {
    await mountReport(); expect(tableCells()[0][6]).toBe('20'); expect(tableCells()[1][6]).toBe('12');
    expect(tableHeadings()).not.toContain('Record');
});
it('preserves zero-valued scoring categories', async () => {
    await mountReport(); expect(tableCells()[0][7]).toBe('0');
});
it('retains goalie categories alongside skater categories in a team report', async () => {
    await mountReport(); expect(tableHeadings().slice(-2)).toEqual(['SV%', 'GAA']);
    expect(tableCells()[0][8]).not.toBe('—'); expect(tableCells()[0][9]).not.toBe('—');
});
it('keeps identical report columns available on mobile through horizontal table scrolling', async () => {
    await mountReport(); const region = host.querySelector('[aria-label="Team statistics"]');
    expect(region.classList.contains('overflow-x-auto')).toBe(true);
    expect([...region.querySelectorAll('th, td')].some(cell => cell.classList.contains('hidden'))).toBe(false);
});
it('uses the existing cap formatter for the supplied cap category', async () => {
    await mountReport(); expect(tableCells()[0][2]).toBe('$2.00');
});
it('preserves server report team order before the user sorts', async () => {
    await mountReport(); expect(tableCells()[0][1]).toContain('Arizona'); expect(tableCells()[1][1]).toContain('Calgary');
});
it('shows only the returned report team rows rather than adding empty metadata rows', async () => {
    await mountReport(teamReport({ data: [teamReport().data[1]] }));
    expect(tableCells()).toHaveLength(1); expect(tableCells()[0][1]).toContain('Calgary');
});
it('sorts by the actual points category when its header is selected', async () => {
    await mountReport(); await click('PTS'); expect(tableCells()[0][6]).toBe('20');
    await click('PTS ↓'); expect(tableCells()[0][6]).toBe('12');
});
it('reads nested report statistic values through the existing value helper', async () => {
    await mountReport(teamReport({ data: [{ fantasy_team_id: 'one', name: 'Calgary Gunners', stats: { pts: 41 } }] }));
    expect(tableCells()[0][6]).toBe('41');
});
it('requests the chosen existing team perspective', async () => {
    await mountReport(); await change('Team report', 'advanced');
    expect(new URL(mocks.fetch.mock.calls.at(-1)[0], 'https://diq.test').searchParams.get('perspective')).toBe('advanced');
});
it('requests the selected report season', async () => {
    await mountReport(); await change('Team season', '20252026');
    expect(new URL(mocks.fetch.mock.calls.at(-1)[0], 'https://diq.test').searchParams.get('season_id')).toBe('20252026');
});
it('requests the selected game type', async () => {
    await mountReport(); await change('Team game type', '3');
    expect(new URL(mocks.fetch.mock.calls.at(-1)[0], 'https://diq.test').searchParams.get('game_type')).toBe('3');
});
it('submits an explicit date range through the existing report parameters', async () => {
    await mountReport(); await change('Team period', 'range');
    await fill('Team range start', '2026-11-01'); await fill('Team range end', '2026-11-20'); await click('Apply range');
    const params = new URL(mocks.fetch.mock.calls.at(-1)[0], 'https://diq.test').searchParams;
    expect(params.get('period')).toBe('range'); expect(params.get('from')).toBe('2026-11-01'); expect(params.get('to')).toBe('2026-11-20'); expect(params.has('season_id')).toBe(false);
});
it('uses the former local per-game calculation without requesting a second aggregate', async () => {
    await mountReport(); const count = mocks.fetch.mock.calls.length;
    await change('Team statistics rate', 'pgp'); expect(tableCells()[0][6]).toBe('1');
    expect(mocks.fetch).toHaveBeenCalledTimes(count);
});
it('uses the former local per-sixty calculation', async () => {
    await mountReport(); await change('Team statistics rate', 'p60'); expect(tableCells()[0][6]).toBe('10');
});
it('leaves save percentage and GAA unchanged by rate slicing', async () => {
    await mountReport(); const before = tableCells()[0].slice(-2); await change('Team statistics rate', 'pgp');
    expect(tableCells()[0].slice(-2)).toEqual(before);
});
it('shows the payload team averages when Averages is selected', async () => {
    await mountReport(); await click('Averages'); expect(tableCells()[0][6]).toBe('10.00');
    expect(button('Averages').getAttribute('aria-pressed')).toBe('true');
});
it('restores category competition ranks and the rank sum after cap', async () => {
    await mountReport(); await click('Ranks');
    expect(tableHeadings().slice(0, 5)).toEqual(['Rk', 'Team', 'Cap', 'Sum', 'GP']);
    const goalsIndex = tableHeadings().indexOf('G'); expect(tableCells().map(row => row[goalsIndex])).toEqual(['1', '1']);
    expect(button('Ranks').getAttribute('aria-pressed')).toBe('true');
});
it('uses the existing starters flag when Starters is selected', async () => {
    await mountReport(); await click('Starters');
    const params = new URL(mocks.fetch.mock.calls.at(-1)[0], 'https://diq.test').searchParams;
    expect(params.get('starters')).toBe('1'); expect(params.get('slice')).toBe('total');
});
it('replaces team categories with the returned report schema after a report change', async () => {
    await mountReport(); mocks.fetch.mockResolvedValue({ ok: true, json: async () => teamReport({ headings: [{ key: 'name', label: 'Team' }, { key: 'hits', label: 'Hits' }] }) });
    await change('Team report', 'advanced'); expect(tableHeadings()).toEqual(['Rk', 'Team', 'Hits']);
});
it('keeps source totals intact when reusing the legacy rate helper', () => {
    const rows = [{ gp: 10, pts: 20, stats: { pts: 20 } }];
    const result = locallySlicedStatsRows(rows, [{ key: 'pts' }], 'pgp', true);
    expect(result[0].pts).toBe(2); expect(rows[0].pts).toBe(20); expect(rows[0].stats.pts).toBe(20);
});


it('honors the report default sort key and ascending direction', async () => {
    await mountReport(teamReport({ settings: { defaultSort: 'pts', defaultSortDirection: 'asc' } }));
    expect(tableCells()[0][1]).toContain('Calgary'); expect(tableCells()[0][6]).toBe('12');
});
it('uses the former descending default when no sort direction is supplied', async () => {
    await mountReport(teamReport({ data: [...teamReport().data].reverse(), settings: { defaultSort: 'pts' } }));
    expect(tableCells()[0][1]).toContain('Arizona'); expect(tableCells()[0][6]).toBe('20');
});
it('prefers report sortKey over defaultSort', async () => {
    await mountReport(teamReport({ settings: { sortKey: 'a', defaultSort: 'pts', sortDirection: 'asc' } }));
    expect(tableCells()[0][1]).toContain('Calgary');
});
it('prefers report sortDirection over defaultSortDirection', async () => {
    await mountReport(teamReport({ settings: { defaultSort: 'pts', sortDirection: 'asc', defaultSortDirection: 'desc' } }));
    expect(tableCells()[0][6]).toBe('12');
});
it('adopts the next report default until a user explicitly sorts', async () => {
    await mountReport(teamReport({ settings: { defaultSort: 'pts', defaultSortDirection: 'desc' } }));
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => teamReport({ settings: { defaultSort: 'pts', defaultSortDirection: 'asc' } }) });
    await change('Team report', 'advanced'); expect(tableCells()[0][6]).toBe('12');
});
it('preserves an explicit user sort when a refreshed report has different defaults', async () => {
    await mountReport(); await click('PTS');
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => teamReport({ settings: { defaultSort: 'pts', defaultSortDirection: 'asc' } }) });
    await change('Team report', 'advanced'); expect(tableCells()[0][6]).toBe('20');
});
it('treats the first click on an inherited sort as an explicit descending selection', async () => {
    await mountReport(teamReport({ settings: { defaultSort: 'pts', defaultSortDirection: 'desc' } }));
    await click('PTS ↓'); expect(tableCells()[0][6]).toBe('20');
    await click('PTS ↓'); expect(tableCells()[0][6]).toBe('12');
});
it('keeps performance ordering after hiding Ranks as the former table did', async () => {
    await mountReport(teamReport({ headings: [{ key: 'name', label: 'Team' }, { key: 'g', label: 'G' }, { key: 'a', label: 'A' }], data: [...teamReport().data].reverse() }));
    await click('Ranks'); expect(tableCells()[0][1]).toContain('Arizona');
    await click('Ranks'); expect(tableCells()[0][1]).toContain('Arizona'); expect(tableHeadings()).not.toContain('Sum');
});
it('sorts categories by their underlying performance while displaying ranks', async () => {
    await mountReport(); await click('Ranks'); await click('PTS');
    expect(tableCells()[0][1]).toContain('Arizona');
    expect(tableCells()[0][tableHeadings().indexOf('PTS')]).toBe('1');
});
it('preserves source order for tied performance values', async () => {
    await mountReport(); await click('G');
    expect(tableCells()[0][1]).toContain('Arizona'); expect(tableCells()[1][1]).toContain('Calgary');
});
it('reflects the report applied season game type and starters state in the controls', async () => {
    await mountReport(teamReport({ settings: { teamAggregateStartersOnly: true }, meta: { season: '20252026', game_type: '3', availableSeasons: ['20252026'], availableGameTypes: ['2', '3'] } }));
    expect(host.querySelector('[aria-label="Team season"]').value).toBe('20252026');
    expect(host.querySelector('[aria-label="Team game type"]').value).toBe('3');
    expect(button('Starters').getAttribute('aria-pressed')).toBe('true');
});
it('returns to totals when the report disables rate slicing', async () => {
    await mountReport(); await change('Team statistics rate', 'pgp');
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => teamReport({ meta: { canSlice: false } }) });
    await change('Team report', 'advanced');
    expect(tableCells()[0][6]).toBe('20'); expect(host.querySelector('[aria-label="Team statistics rate"]')).toBeNull();
});
it('preserves the former versioned cap summary preference migration', () => {
    localStorage.setItem('diq:league-ui:1', JSON.stringify({ capShowSummaryRows: true }));
    const model = state(); model.init(); expect(model.capShowSummaryRows).toBe(false);
    expect(JSON.parse(localStorage.getItem('diq:league-ui:1')).capSummaryRowsVersion).toBe(2);
});
it('honors an existing current-version cap summary preference', () => {
    localStorage.setItem('diq:league-ui:1', JSON.stringify({ capShowSummaryRows: true, capSummaryRowsVersion: 2 }));
    const model = state(); model.init(); expect(model.capShowSummaryRows).toBe(true);
});


const matchupResponse = (extra = {}) => ({ period: { number: 10, start_at: '2026-12-07T12:00:00.0-0500', end_at: '2026-12-14T11:59:59.0-0500' },
    matchups: [{ away: { id: 'one', name: 'Calgary Gunners', owned_by_me: true, owner_avatar_urls: ['https://example.test/owner.png'], tbd: false },
        home: { id: 'two', name: 'Arizona Diamondbacks', tbd: false, owner_avatar_urls: [] } }], ...extra });
const mountMatchup = async (data = matchupResponse(), component = Workspace) => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => data });
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload' }, component); await settle();
};

it('places Matchup immediately right of Overview in shared league navigation', async () => {
    await mountMatchup();
    const labels = [...host.querySelectorAll('[aria-label="League sections"] button')].map(node => node.textContent.trim());
    expect(labels.slice(0, 3)).toEqual(['overview', 'matchup', 'draft']);
    expect(state().validLeagueTab('matchup')).toBe('matchup');
});
it('does not request Fantrax matchups until the tab is clicked', async () => {
    await mountMatchup(); expect(mocks.fetch).not.toHaveBeenCalled();
    await click('matchup');
    expect(mocks.fetch).toHaveBeenCalledTimes(1);
    expect(mocks.fetch).toHaveBeenCalledWith('/leagues/1/matchup-payload', expect.objectContaining({ signal: expect.any(AbortSignal) }));
});
it('passes the matchup endpoint through the Inertia page props', async () => {
    await mountMatchup(matchupResponse(), LeagueIndex); await click('matchup');
    expect(mocks.fetch.mock.calls[0][0]).toBe('/leagues/1/matchup-payload');
});
it('renders current period dates and both teams with existing owner avatars', async () => {
    await mountMatchup(); await click('matchup');
    const section = host.querySelector('[aria-label="Current matchup"]');
    expect(section.textContent).toContain('Period 10 · 2026-12-07 – 2026-12-14');
    expect(section.textContent).toContain('Calgary Gunners'); expect(section.textContent).toContain('Arizona Diamondbacks');
    expect(section.querySelector('img').getAttribute('src')).toBe('https://example.test/owner.png');
    expect(section.textContent).toContain('Your team');
});
it('shows a loading state immediately and coalesces repeated clicks in flight', async () => {
    let finish;
    mocks.fetch.mockImplementation(() => new Promise(resolve => { finish = resolve; }));
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload' }); await click('matchup');
    expect(host.querySelector('[aria-label="Current matchup"]').getAttribute('aria-busy')).toBe('true');
    expect(host.textContent).toContain('Loading your matchup…');
    await click('matchup'); expect(mocks.fetch).toHaveBeenCalledTimes(1);
    finish({ ok: true, json: async () => matchupResponse() }); await settle();
    expect(host.querySelector('[aria-label="Current matchup"]').getAttribute('aria-busy')).toBe('false');
});
it('renders all current matchups rather than assuming one opponent', async () => {
    const data = matchupResponse(); data.matchups.push({ ...data.matchups[0] });
    await mountMatchup(data); await click('matchup');
    expect(host.querySelectorAll('[data-matchup-side="away"]')).toHaveLength(2);
});
it('shows TBD without inventing a team or avatar', async () => {
    const data = matchupResponse(); data.matchups[0].home = { id: null, name: null, tbd: true };
    await mountMatchup(data); await click('matchup');
    expect(host.querySelector('[data-matchup-side="home"]').textContent).toContain('To be determined');
});
it('shows the provider calendar empty state', async () => {
    await mountMatchup({ period: null, matchups: [], message: 'There is no current scoring period.' }); await click('matchup');
    expect(host.textContent).toContain('There is no current scoring period.');
});
it('offers retry after a failed matchup fetch', async () => {
    await mountMatchup(); mocks.fetch.mockResolvedValueOnce({ ok: false, json: async () => ({ message: 'Fantrax is unavailable.' }) });
    await click('matchup'); expect(host.textContent).toContain('Fantrax is unavailable.');
    await click('Retry matchup'); expect(host.querySelector('[data-matchup-side="away"]')).not.toBeNull();
});
it('handles an HTML response without printing a JSON parsing error', async () => {
    await mountMatchup(); mocks.fetch.mockResolvedValueOnce({ ok: false, json: async () => { throw new SyntaxError('Unexpected token <'); } });
    await click('matchup'); expect(host.textContent).toContain('Matchup data could not be loaded. Please try again.');
    expect(host.textContent).not.toContain('Unexpected token');
});
it('retrieves fresh matchup data when the tab is selected again', async () => {
    await mountMatchup(); await click('matchup'); await click('overview'); await click('matchup');
    expect(mocks.fetch).toHaveBeenCalledTimes(2);
});
it('does not fetch matchups for an unsupported provider', async () => {
    mount({ activeLeague: league({ platform: 'yahoo' }), matchupPayloadUrl: '/leagues/1/matchup-payload' }); await click('matchup');
    expect(mocks.fetch).not.toHaveBeenCalled(); expect(host.textContent).toContain('connected Fantrax leagues only');
});
it('aborts the matchup request when the league workspace unmounts', async () => {
    mocks.fetch.mockImplementation(() => new Promise(() => {}));
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload' }); await click('matchup');
    const signal = mocks.fetch.mock.calls[0][1].signal; app.unmount(); app = null;
    expect(signal.aborted).toBe(true);
});
it('rejects stale results from a previously selected league', async () => {
    let first;
    mocks.fetch.mockImplementationOnce(() => new Promise(resolve => { first = resolve; }))
        .mockResolvedValue({ ok: true, json: async () => matchupResponse({ message: 'New league', matchups: [] }) });
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload' }); await click('matchup');
    current.matchupPayloadUrl = '/leagues/2/matchup-payload'; current.activeLeague = league({ id: 2 }); await settle();
    first({ ok: true, json: async () => matchupResponse() }); await settle();
    const section = host.querySelector('[aria-label="Current matchup"]');
    expect(section.textContent).toContain('New league'); expect(section.querySelector('[data-matchup-side]')).toBeNull();
});


const performanceResponse = (away = 'one', home = 'two', extra = {}) => ({ status: 'available', league_id: 1, period: 10,
    away_team_id: away, home_team_id: home, points_based: true,
    teams: Object.fromEntries([['away', away], ['home', home]].map(([side, id]) => [side, { id, name: id,
        groups: [{ key: '2010', name: 'Skaters', columns: [{ key: 'goals', label: 'G' }], players: [{ fantrax_player_id: `${id}-skater`,
            name: `${id} skater`, position: 'C', nhl_team: 'BOS', fantasy_points: 4.5, stats: { goals: { value: 1, display: '1' } } }] },
        { key: '2020', name: 'Goalies', columns: [{ key: 'saves', label: 'SV' }], players: [{ fantrax_player_id: `${id}-goalie`,
            name: `${id} goalie`, position: 'G', nhl_team: 'BOS', fantasy_points: 2, stats: { saves: { value: 20, display: '20' } } }] }] }])), ...extra });
const mountPerformance = async (extra = {}, component = Workspace) => {
    const data = matchupResponse(); data.matchups[0].away.score = 0; data.matchups[0].home.score = 12.5;
    mocks.fetch.mockImplementation(async url => {
        const params = new URL(url, 'https://diq.test').searchParams;
        return { ok: true, json: async () => url.includes('matchup-players')
            ? performanceResponse(params.get('away_team_id'), params.get('home_team_id')) : data };
    });
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload', ...extra }, component);
    await click('matchup');
    return data;
};
it('renders live zero scores and selects the first matchup with player performance automatically', async () => {
    await mountPerformance();
    expect([...host.querySelectorAll('[data-matchup-score]')].map(node => node.textContent)).toEqual(['0', '12.5']);
    expect(host.querySelector('[aria-label^="Select matchup"]').getAttribute('aria-pressed')).toBe('true');
    const section = host.querySelector('[aria-label="Matchup player performance"]');
    expect(section.textContent).toContain('one skater'); expect(section.textContent).toContain('two goalie');
});
it('requests the selected matchup identity and current period in player performance calls', async () => {
    await mountPerformance();
    const request = mocks.fetch.mock.calls.find(([url]) => url.includes('matchup-players'));
    const params = new URL(request[0], 'https://diq.test').searchParams;
    expect(Object.fromEntries(params)).toEqual({ period: '10', away_team_id: 'one', home_team_id: 'two' });
});
it('keeps score cards visible while player performance is loading', async () => {
    mocks.fetch.mockImplementation(url => url.includes('matchup-players') ? new Promise(() => {})
        : Promise.resolve({ ok: true, json: async () => matchupResponse() }));
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload' });
    await click('matchup');
    expect(host.querySelectorAll('[data-matchup-side]')).toHaveLength(2);
    expect(host.querySelector('[aria-label="Matchup player performance"]').getAttribute('aria-busy')).toBe('true');
});
it('separates skaters and goalies using provider supplied metric columns', async () => {
    await mountPerformance();
    const section = host.querySelector('[aria-label="Matchup player performance"]');
    expect(section.querySelectorAll('table')).toHaveLength(4);
    expect([...section.querySelectorAll('th')].map(node => node.textContent)).toEqual(expect.arrayContaining(['G', 'SV', 'FPts']));
});
it('changes player tables when another matchup is selected', async () => {
    const data = await mountPerformance();
    data.matchups.push({ away: { id: 'one', name: 'Calgary Gunners' }, home: { id: 'three', name: 'Third team' } });
    await click('overview'); await click('matchup');
    await click('Select matchup Calgary Gunners versus Third team');
    expect(host.querySelector('[aria-label="Matchup player performance"]').textContent).toContain('three skater');
    expect(button('Select matchup Calgary Gunners versus Third team').getAttribute('aria-pressed')).toBe('true');
});
it('does not refetch the already selected matchup while its performance is available', async () => {
    await mountPerformance(); const count = mocks.fetch.mock.calls.length;
    await click('Select matchup Calgary Gunners versus Arizona Diamondbacks');
    expect(mocks.fetch).toHaveBeenCalledTimes(count);
});
it('keeps matchup scores visible when the API does not provide player details', async () => {
    await mountPerformance();
    await click('overview');
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => url.includes('matchup-players')
        ? performanceResponse('one', 'two', { status: 'unavailable', message: 'Player performance is not available from Fantrax’s API for this league.' }) : matchupResponse() }));
    await click('matchup');
    expect(host.textContent).toContain('Player performance is not available from Fantrax’s API for this league.'); expect(host.querySelectorAll('[data-matchup-side]')).toHaveLength(2);
});
it('hides fantasy points columns in category based leagues', async () => {
    await mountPerformance();
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => url.includes('matchup-players')
        ? performanceResponse('one', 'two', { points_based: false }) : matchupResponse() }));
    await click('overview'); await click('matchup');
    expect([...host.querySelectorAll('[aria-label="Matchup player performance"] th')].map(node => node.textContent)).not.toContain('FPts');
});
it('does not request player performance for a TBD opponent', async () => {
    const data = matchupResponse(); data.matchups[0].home = { id: null, tbd: true };
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => data });
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload' });
    await click('matchup'); expect(mocks.fetch).toHaveBeenCalledTimes(1);
    expect(host.textContent).toContain('once both matchup teams are known');
});
it('retries player failures without refetching or removing the score cards', async () => {
    await mountPerformance();
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => url.includes('matchup-players')
        ? performanceResponse('one', 'two', { status: 'unavailable', message: 'Please retry.' }) : matchupResponse() }));
    await click('overview'); await click('matchup');
    const before = mocks.fetch.mock.calls.length;
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => performanceResponse() });
    await click('Retry players'); expect(mocks.fetch).toHaveBeenCalledTimes(before + 1);
    expect(host.querySelectorAll('[data-matchup-side]')).toHaveLength(2);
    expect(host.textContent).toContain('one skater');
});
it('rejects returned player details for another period or matchup', async () => {
    await mountPerformance();
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => url.includes('matchup-players')
        ? performanceResponse('one', 'two', { period: 9 }) : matchupResponse() }));
    await click('overview'); await click('matchup');
    expect(host.textContent).toContain('Player performance does not match this matchup');
    expect(host.querySelector('[aria-label="Matchup player performance"] table')).toBeNull();
});
it('aborts selected player requests when leaving the league workspace', async () => {
    mocks.fetch.mockImplementation(url => url.includes('matchup-players') ? new Promise(() => {})
        : Promise.resolve({ ok: true, json: async () => matchupResponse() }));
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload' });
    await click('matchup'); const signal = mocks.fetch.mock.calls.find(([url]) => url.includes('matchup-players'))[1].signal;
    app.unmount(); app = null; expect(signal.aborted).toBe(true);
});

it('forwards the player performance URL through the Inertia page wrapper', async () => {
    await mountPerformance({}, LeagueIndex);
    expect(mocks.fetch.mock.calls.some(([url]) => url.startsWith('/leagues/1/matchup-players-payload?'))).toBe(true);
    expect(host.querySelector('[aria-label="Matchup player performance"]').textContent).toContain('one skater');
});
it('aborts and ignores the previous matchups player response after changing selection', async () => {
    const data = matchupResponse(); data.matchups.push({ away: { id: 'one', name: 'Calgary Gunners' }, home: { id: 'three', name: 'Third team' } });
    let finish;
    mocks.fetch.mockImplementation(url => {
        if (!url.includes('matchup-players')) return Promise.resolve({ ok: true, json: async () => data });
        if (new URL(url, 'https://diq.test').searchParams.get('home_team_id') === 'two') return new Promise(resolve => { finish = resolve; });
        return Promise.resolve({ ok: true, json: async () => performanceResponse('one', 'three') });
    });
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload' });
    await click('matchup'); const signal = mocks.fetch.mock.calls.find(([url]) => url.includes('matchup-players'))[1].signal;
    await click('Select matchup Calgary Gunners versus Third team');
    finish({ ok: true, json: async () => performanceResponse() }); await settle();
    const section = host.querySelector('[aria-label="Matchup player performance"]');
    expect(signal.aborted).toBe(true); expect(section.textContent).toContain('three skater'); expect(section.textContent).not.toContain('two skater');
});


const mountLocalPerformance = async (extra = {}) => {
    mocks.fetch.mockImplementation(async url => ({ ok: true, json: async () => url.includes('matchup-players')
        ? performanceResponse('one', 'two', { source: 'diq_calculated', ...extra }) : matchupResponse() }));
    mount({ matchupPayloadUrl: '/leagues/1/matchup-payload', matchupPlayersPayloadUrl: '/leagues/1/matchup-players-payload' });
    await click('matchup');
};
it('labels locally calculated period performance beside the player heading', async () => {
    await mountLocalPerformance();
    expect(host.querySelector('[aria-label="Matchup player performance"] h3').textContent).toContain('DIQ calculated');
    expect(host.textContent).toContain('one skater');
});
it('does not show an unavailable provider notice when local performance is available', async () => {
    await mountLocalPerformance();
    expect(host.textContent).not.toContain('Player performance is not available from Fantrax');
    expect(button('Retry players')).toBeUndefined();
    expect(host.querySelectorAll('[data-matchup-score]')).toHaveLength(2);
});
it('does not label provider earned performance as DIQ calculated', async () => {
    await mountPerformance();
    expect(host.querySelector('[aria-label="Matchup player performance"] h3').textContent).not.toContain('DIQ calculated');
});
it('retains an unavailable local points value as a dash while showing known stats', async () => {
    const data = performanceResponse('one', 'two', { source: 'diq_calculated' });
    data.teams.away.groups[0].players[0].fantasy_points = null;
    await mountLocalPerformance(data);
    const table = host.querySelector('[aria-label="one period performance"] table');
    expect(table.querySelector('tbody td:nth-child(2)').textContent).toBe('—');
    expect(table.textContent).toContain('one skater');
});
it('describes an empty local result as no scoring players without a lineup status claim', async () => {
    const data = performanceResponse('one', 'two'); data.teams.away.groups[0].players = [];
    await mountLocalPerformance(data);
    const team = host.querySelector('[aria-label="one period performance"]');
    expect(team.textContent).toContain('No scoring skaters this period.');
    expect(team.textContent).not.toContain('active-lineup');
});
it('continues to hide fantasy points for locally calculated category league performance', async () => {
    await mountLocalPerformance({ points_based: false });
    expect(host.querySelector('[aria-label="Matchup player performance"]').textContent).not.toContain('FPts');
});


const projectionResponse = (extra = {}) => ({ status: 'available', method: 'saved_game_predictions', missing_games: [],
    teams: Object.fromEntries([['away', 'one'], ['home', 'two']].map(([side, id]) => [side, { id, name: id,
        players: [{ player_id: id === 'one' ? 1 : 2, name: `${id} estimate`, position: 'C', nhl_team: 'BOS',
            actual_g: 1, actual_sog: 5, future_g: .8, future_sog: 6, projected_g: 1.8, projected_sog: 11, remaining_games: 2 }] }])), ...extra });
it('defaults matchup rosters to Production with actual performance visible', async () => {
    await mountLocalPerformance({ projection: projectionResponse() });
    expect(button('Production').getAttribute('aria-selected')).toBe('true');
    expect(button('Projection').getAttribute('tabindex')).toBe('-1');
    expect(host.textContent).toContain('one skater'); expect(host.textContent).not.toContain('one estimate');
});
it('shows full period goal and shot estimates without fetching again when switching tabs', async () => {
    await mountLocalPerformance({ projection: projectionResponse() }); const requests = mocks.fetch.mock.calls.length;
    await click('Projection');
    const panel = host.querySelector('[role="tabpanel"]');
    expect(panel.textContent).toContain('1.8'); expect(panel.textContent).toContain('11.0');
    expect(panel.textContent).toContain('Actual production + saved game predictions');
    expect(mocks.fetch.mock.calls.length).toBe(requests);
});
it('can return from Projection to Production without replacing official matchup scores', async () => {
    await mountLocalPerformance({ projection: projectionResponse() }); await click('Projection'); await click('Production');
    expect(host.textContent).toContain('one skater'); expect(host.textContent).not.toContain('one estimate');
    expect(host.querySelectorAll('[data-matchup-score]')).toHaveLength(2);
});
it('shows unavailable projections without losing usable actual production', async () => {
    await mountLocalPerformance({ projection: { status: 'unavailable', message: 'Roster history unavailable.' } });
    await click('Projection'); expect(host.textContent).toContain('Roster history unavailable.');
    await click('Production'); expect(host.textContent).toContain('one skater');
});
it('keeps a missing future estimate distinct from an actual zero in Projection', async () => {
    const data = projectionResponse(); data.teams.away.players[0].projected_g = null; data.teams.away.players[0].projected_sog = 0;
    await mountLocalPerformance({ projection: data }); await click('Projection');
    const cells = host.querySelector('[aria-label="one period projection"] tbody tr').querySelectorAll('td');
    expect(cells[2].textContent).toBe('—'); expect(cells[3].textContent).toBe('0.0');
});
it('supports keyboard navigation across the roster tabs with matching panel labels', async () => {
    await mountLocalPerformance({ projection: projectionResponse() });
    button('Production').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true })); await settle();
    expect(button('Projection').getAttribute('aria-selected')).toBe('true'); expect(document.activeElement).toBe(button('Projection'));
    expect(host.querySelector('[role="tabpanel"]').getAttribute('aria-labelledby')).toBe('matchup-projection-tab');
});
it('resets the roster view when a different matchup is loaded', async () => {
    await mountLocalPerformance({ projection: projectionResponse() }); await click('Projection'); await click('overview'); await click('matchup');
    expect(button('Production').getAttribute('aria-selected')).toBe('true');
});
it('rejects mismatched projected team IDs without discarding production tables', async () => {
    const data = projectionResponse(); data.teams.home.id = 'foreign';
    await mountLocalPerformance({ projection: data }); expect(host.textContent).toContain('one skater');
    await click('Projection'); expect(host.textContent).toContain('Period projections do not match this matchup.');
});
it('shows a useful empty roster state on the Projection tab', async () => {
    const data = projectionResponse(); data.teams.away.players = [];
    await mountLocalPerformance({ projection: data }); await click('Projection');
    expect(host.textContent).toContain('No rostered skaters this period.');
});

it('identifies the games with missing player forecasts without starting work', async () => {
    const data = projectionResponse({ missing_games: [{ nhl_game_id: 2026020403, matchup: 'BOS @ TOR', date: '2026-12-11', status: 'missing_prediction' }] });
    await mountLocalPerformance({ projection: data }); const requests = mocks.fetch.mock.calls.length; await click('Projection');
    expect(host.textContent).toContain('1 game missing player forecasts');
    expect(host.querySelector('details a').getAttribute('href')).toBe('/games/2026020403');
    expect(mocks.fetch.mock.calls.length).toBe(requests);
});

it('can show saved game projections when provider production is unavailable', async () => {
    await mountLocalPerformance({ status: 'unavailable', message: 'Production unavailable.', projection: projectionResponse() });
    expect(host.textContent).toContain('Production unavailable.'); await click('Projection');
    expect(host.querySelector('[role="tabpanel"]').textContent).toContain('1.8');
});
