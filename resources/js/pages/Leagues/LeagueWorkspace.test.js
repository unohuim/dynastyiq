/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive, ref } from 'vue';
import Workspace from './LeagueWorkspace.vue';
import { createLeagueState } from './league-state';
const mocks = vi.hoisted(() => ({ reload: vi.fn(), notify: vi.fn(), fetch: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, Link: { props: ['href'], template: '<a :href="href"><slot /></a>' }, router: { reload: mocks.reload }, usePage: () => ({ props: { shell: { csrf: 'test-csrf' } } }) }));
vi.mock('reka-ui', async () => {
    const { h } = await import('vue');
    const wrapper = { setup: (_, { slots, attrs }) => () => h('div', attrs, slots.default?.()) };
    return { DialogRoot: { props: ['open'], setup: (props, { slots }) => () => props.open ? h('div', slots.default?.()) : null }, DialogPortal: wrapper, DialogOverlay: wrapper, DialogContent: wrapper, DialogTitle: wrapper, DialogDescription: wrapper };
});
const league = (extra = {}) => ({ id: 1, name: 'Champions League of Hockey', platform: 'fantrax', logo_url: null, visible: true, href: '/leagues/1', visibility_url: '/leagues/1/visibility', ...extra });
const payload = (extra = {}) => ({ leagues: [league(), league({ id: 2, name: 'Super Duper League', href: '/leagues/2', visibility_url: '/leagues/2/visibility' })], leagueOptions: [league(), league({ id: 2, name: 'Super Duper League', href: '/leagues/2', visibility_url: '/leagues/2/visibility' })], activeLeague: league(), activeLeagueId: 1, currentUserId: 7, teams: [{ id: 'one', name: 'Calgary Gunners', owned_by_me: true, players: [] }, { id: 'two', name: 'Arizona Diamondbacks', players: [] }], canShowLeagueStats: false, canEditLeagueSettings: true, canManageLeague: true, leagueShape: {}, leagueStatsPerspectives: [], scoringAlignmentCategories: [], scoringMappingOptions: [], fantraxContractCodes: [], orderUrl: '/leagues/order', playersPayloadUrl: '/leagues/1/players-payload', capSettingsUpdateUrl: '/leagues/1/cap-settings', drafting: { rows: [], status_text: 'Scheduled', has_canonical_draft: false, create_url: '/leagues/1/drafts' }, ...extra });
let app;
let host;
let current;
let sync;
const button = label => [...host.querySelectorAll('button')].find(item => item.getAttribute('aria-label') === label || item.textContent.trim() === label);
const settle = async () => { for (let i = 0; i < 10; i++) await Promise.resolve(); await nextTick(); };
const mount = (extra = {}) => {
    current = reactive(payload(extra)); sync = ref(null);
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(Workspace, { payload: current }) });
    app.provide('notify', mocks.notify); app.provide('leagueSyncStatus', sync); app.mount(host);
};
const click = async label => { button(label).click(); await settle(); };
const fill = async (label, value) => { const input = host.querySelector(`[aria-label="${label}"]`); input.value = value; input.dispatchEvent(new Event('input', { bubbles: true })); await settle(); };
const state = (extra = {}) => createLeagueState(payload(extra), { nextTick, loadStats: vi.fn(), notify: mocks.notify, logosChanged: vi.fn(), request: mocks.fetch, csrf: 'test-csrf' });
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
    mount(); for (const label of ['overview', 'draft', 'players', 'teams', 'cap', 'standings', 'activity']) expect(button(label)).toBeDefined();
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
it('keeps an unavailable record or points value unknown rather than zero', () => {
    mount(); const rows = host.querySelectorAll('tbody tr');
    expect(rows[0].textContent).toContain('—'); expect(rows[0].textContent).not.toContain('0–0');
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
it('loads a roster when the team row is selected without a mapped statistics report', async () => {
    mount(); await click('Calgary Gunners');
    expect(button('players').getAttribute('aria-current')).toBe('page');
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
