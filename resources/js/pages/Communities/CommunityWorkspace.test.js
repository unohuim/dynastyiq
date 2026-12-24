/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import Workspace from './CommunityWorkspace.vue';
import DraftLive from './CommunityDraftLive.vue';
import Dialog from './WorkspaceDialog.vue';
import { createCommunityHub, createCommunityMembersStore, initialCommunityTab } from '../../components/community-state';

const mocks = vi.hoisted(() => ({ fetch: vi.fn(), notify: vi.fn(), reload: vi.fn(), visit: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({
    router: { reload: mocks.reload, visit: mocks.visit },
    Link: { props: ['href'], setup: (props, { slots, attrs }) => () => h('a', { ...attrs, href: props.href, onClick: event => { event.preventDefault(); mocks.visit(props.href); } }, slots.default?.()) },
}));
let app;
let host;
const nativeShowModal = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'showModal');
const nativeClose = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'close');
vi.mock('./CommunityNotifications.vue', () => ({ default: { props: { url: String, theme: String, overview: Boolean }, setup: props => () => h('section', { 'aria-label': 'Notifications', 'data-testid': 'notifications-panel', 'data-url': props.url, 'data-overview': Boolean(props.overview) }, 'Notification configurations') } }));
const endpoints = { notifications: '/org/1/notifications', members: '/org/1/members', tiers: '/org/1/tiers', settings: '/org/1/settings', createLeague: '/org/1/leagues', refreshMembers: '/org/1/refresh', discordConnect: '/discord/1', patreonConnect: '/patreon/1' };
const league = { id: 3, name: 'Hockey League', platform: 'Fantrax', scope: 'Division A', teamsUrl: '/org/1/leagues/3/teams', draftSummaryUrl: '/org/1/leagues/3/draft?structured=1', removeUrl: '/org/1/leagues/3' };
const payload = (extra = {}) => ({ activeCommunity: { id: 1, name: 'Community One', role: 'Member', commissionerEnabled: true }, communities: [{ id: 1, name: 'Community One', url: '/communities?active=1' }, { id: 2, name: 'Community Two', url: '/communities?active=2' }], initialMembers: { data: [], meta: { current_page: 1, last_page: 1, total: 0, per_page: 10 } }, initialTiers: [], membershipProviderCounts: { discord: 12, patreon: 2, other: 1 }, endpoints, ...extra });
const settle = async () => { for (let index = 0; index < 12; index++) await nextTick(); };
function mount(component = Workspace, props = payload()) {
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(component, props) }); app.provide('notify', mocks.notify); app.mount(host);
}
const button = label => [...host.querySelectorAll('button')].find(row => row.textContent.trim() === label);
const click = async label => { const node = button(label); expect(node).toBeDefined(); node.click(); await settle(); };
const respond = data => ({ ok: true, status: 200, text: async () => JSON.stringify(data) });
beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-18T12:00:00Z')); vi.clearAllMocks();
    history.replaceState({}, '', '/communities');
    mocks.fetch.mockResolvedValue(respond({ ok: true, data: [], teams: [] }));
    vi.stubGlobal('fetch', mocks.fetch);
    Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value: function () { this.setAttribute('open', ''); } });
    Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value: function () { this.removeAttribute('open'); } });
});
afterEach(() => {
    app?.unmount(); host?.remove(); app = null; host = null; vi.restoreAllMocks(); vi.unstubAllGlobals(); vi.useRealTimers();
    if (nativeShowModal) Object.defineProperty(HTMLDialogElement.prototype, 'showModal', nativeShowModal);
    else delete HTMLDialogElement.prototype.showModal;
    if (nativeClose) Object.defineProperty(HTMLDialogElement.prototype, 'close', nativeClose);
    else delete HTMLDialogElement.prototype.close;
});

it('opens Home by default', () => { mount(); expect(button('home').getAttribute('aria-current')).toBe('page'); });
it('offers all five community sections', () => { mount(); for (const name of ['home', 'members', 'leagues', 'connections', 'notifications']) expect(button(name)).toBeDefined(); });
it('shows a notification overview on Home and the full inventory on its tab', async () => { mount(); expect(host.querySelector('[data-testid="notifications-panel"]').dataset.overview).toBe('true'); await click('notifications'); const panel = host.querySelector('[data-testid="notifications-panel"]'); expect(panel.dataset.overview).toBe('false'); expect(panel.dataset.url).toBe('/org/1/notifications'); expect(mocks.fetch).not.toHaveBeenCalled(); });
it('supports a direct Notifications URL', () => { history.replaceState({}, '', '/communities?tab=notifications'); mount(); expect(button('notifications').getAttribute('aria-current')).toBe('page'); });
it('rejects unknown tab names', () => { expect(initialCommunityTab('?tab=not-a-tab')).toBe('home'); });
it('shows full membership totals rather than the page size', () => { mount(); expect(host.querySelector('[aria-label="Community home"]').textContent).toContain('15'); });
it('switches community through Inertia', async () => { mount(); const picker = host.querySelector('[aria-label="Choose community"] a[href="/communities?active=2"]'); picker.click(); await settle(); expect(mocks.visit).toHaveBeenCalledWith('/communities?active=2'); });
it('hides write controls from a non-editor', async () => { mount(); expect(button('Settings')).toBeUndefined(); await click('leagues'); expect(button('Add league')).toBeUndefined(); await click('connections'); expect(button('Add connection')).toBeUndefined(); });
it('opens the community settings dialog for an editor', async () => { mount(Workspace, payload({ canEdit: true })); await click('Settings'); expect(host.querySelector('dialog[aria-label="Community settings"]').open).toBe(true); });
it('saves community settings through the existing scoped endpoint', async () => { mocks.fetch.mockResolvedValue(respond({ ok: true, organization: { name: 'Renamed' } })); mount(Workspace, payload({ canEdit: true })); await click('Settings'); const form = host.querySelector('dialog[aria-label="Community settings"] form'); form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); expect(mocks.fetch).toHaveBeenCalledWith(endpoints.settings, expect.objectContaining({ method: 'PUT' })); expect(host.querySelector('h1').textContent).toBe('Renamed'); });
it('loads member rows from the initial scoped payload', async () => { mount(Workspace, payload({ initialMembers: { data: [{ id: 5, display_name: 'Saved Member', tier: { name: 'Gold' }, status: 'active' }], meta: { current_page: 1, last_page: 1, total: 1 } } })); await click('members'); expect(host.querySelector('[aria-label="Community members"]').textContent).toContain('Saved Member'); expect(host.textContent).toContain('Gold'); });
it('fetches the next membership page without leaving the workspace', async () => { mount(Workspace, payload({ initialMembers: { data: [], meta: { current_page: 1, last_page: 2, total: 12 } } })); await click('members'); await click('Next'); expect(mocks.fetch).toHaveBeenCalledWith(`${endpoints.members}?page=2`, expect.any(Object)); });
it('shows tier values including a free tier', async () => { mount(Workspace, payload({ initialTiers: [{ id: 4, name: 'Free tier', amount_cents: 0, currency: 'USD' }] })); await click('members'); await click('Tiers'); expect(host.textContent).toContain('Free tier'); expect(host.textContent).toContain('0.00'); });
it('blocks adding a member without a tier using the shell toast', async () => { mount(Workspace, payload({ canEdit: true })); await click('members'); await click('Add member'); expect(mocks.notify).toHaveBeenCalledWith({ type: 'error', message: 'Add a tier before adding members.' }); });
it('opens the member form with existing identity and status', async () => { mount(Workspace, payload({ canEdit: true, initialMembers: { data: [{ id: 5, display_name: 'Saved Member', email: 'saved@example.test', status: 'declined' }], meta: { current_page: 1, last_page: 1, total: 1 } } })); await click('members'); await click('Edit'); const dialog = host.querySelector('dialog[aria-label="Edit member"]'); expect(dialog.open).toBe(true); expect(dialog.querySelector('input').value).toBe('Saved Member'); expect(dialog.querySelectorAll('select')[1].value).toBe('declined'); });
it('shows connected leagues and their scope', async () => { mount(Workspace, payload({ leagues: [league] })); await click('leagues'); expect(host.querySelector('[aria-label="Community leagues"]').textContent).toContain('Hockey League'); expect(host.textContent).toContain('Division A'); });
it('loads teams through the existing league endpoint', async () => { mount(Workspace, payload({ leagues: [league] })); await click('leagues'); const row = [...host.querySelectorAll('[aria-label="Community leagues"] button')].find(node => node.textContent.includes('Hockey League')); row.click(); await settle(); expect(mocks.fetch).toHaveBeenCalledWith(league.teamsUrl, expect.any(Object)); });
it('loads structured draft rows when opening Draft', async () => { mocks.fetch.mockResolvedValue(respond({ ok: true, summary: {}, drafting: { rounds: [], rows: [] } })); mount(Workspace, payload({ leagues: [league] })); await click('leagues'); await click('Draft'); expect(mocks.fetch).toHaveBeenCalledWith(league.draftSummaryUrl, expect.any(Object)); });
it('asks before unlinking a league', async () => { mount(Workspace, payload({ leagues: [league], canEdit: true })); await click('leagues'); await click('Unlink'); expect(host.querySelector('dialog[aria-label="Confirm disconnection"]').open).toBe(true); expect(mocks.fetch).not.toHaveBeenCalled(); });
it('provides Discord and Patreon connection links', async () => { mount(Workspace, payload({ canEdit: true })); await click('connections'); await click('Add connection'); const dialog = host.querySelector('dialog[aria-label="Add connection"]'); expect(dialog.querySelector(`a[href="${endpoints.discordConnect}"]`)).not.toBeNull(); expect(dialog.querySelector(`a[href="${endpoints.patreonConnect}"]`)).not.toBeNull(); });
it('checks bot status through the scoped server endpoint', async () => { mocks.fetch.mockResolvedValue(respond({ ok: true, installed: true })); mount(Workspace, payload({ canEdit: true, servers: [{ id: 9, name: 'Discord Guild', statusUrl: '/org/1/servers/9/bot' }] })); await click('connections'); expect(mocks.fetch).toHaveBeenCalledWith('/org/1/servers/9/bot', expect.any(Object)); await settle(); expect(host.textContent).toContain('Installed'); });
it('renders drafted player names and boxscore values from structured rows', () => { const hub = { activeRound: 0, activeCommunityDraftTab: 'live', showAvatars: true, showTeamBadges: true, $refs: {}, updateRoundScrollAffordance: vi.fn(), communityDraftTeamBadgeStyle: () => '' }; mount(DraftLive, { hub, drafting: { rounds: [{ label: 'Round 1', rows: [{ provider_pick_key: '1', player_name: 'M Celebrini', position: 'C', team_name: 'Sharks', stats: { gp: 10, g: 5, a: 8, pts: 13 } }] }] } }); expect(host.textContent).toContain('M Celebrini'); expect(host.textContent).toContain('13'); });
it('emits dismissal for Escape without mutating the caller state', async () => { const changed = vi.fn(); mount(Dialog, { modelValue: true, title: 'Details', 'onUpdate:modelValue': changed }); await settle(); host.querySelector('dialog').dispatchEvent(new Event('cancel', { cancelable: true })); expect(changed).toHaveBeenCalledWith(false); });
it('does not fetch missing tiers when an empty list was already supplied', () => { const fetch = vi.fn(); const store = createCommunityMembersStore({ fetch }); store.bootstrap({ organizationId: 1, endpoints, initialMembers: { data: [] }, initialTiers: [] }); store.destroy(); expect(fetch).not.toHaveBeenCalled(); });
it('clears the draft clock and reconciliation listener on unmount', () => { mount(); expect(vi.getTimerCount()).toBe(1); app.unmount(); app = null; expect(vi.getTimerCount()).toBe(0); window.dispatchEvent(new Event('community-members:refresh')); expect(mocks.fetch).not.toHaveBeenCalled(); });
it('aborts in-flight requests when leaving the community', async () => { mocks.fetch.mockImplementation(() => new Promise(() => {})); mount(Workspace, payload({ leagues: [league] })); await click('leagues'); const row = [...host.querySelectorAll('[aria-label="Community leagues"] button')].find(node => node.textContent.includes('Hockey League')); row.click(); await settle(); const signal = mocks.fetch.mock.calls[0][1].signal; app.unmount(); app = null; expect(signal.aborted).toBe(true); });
it('keeps the existing tab and draft request state page local', () => { const first = createCommunityHub({ fetch: vi.fn() }); const second = createCommunityHub({ fetch: vi.fn() }); first.selectCommunityTab('notifications'); expect(second.activeTab).toBe('home'); });
it('keeps the community selector without a duplicated league sidebar list', () => { mount(Workspace, payload({ leagues: [league] })); const sidebar = host.querySelector('aside[aria-label="Community navigation"]'); expect(sidebar).not.toBeNull(); expect(sidebar.querySelectorAll('[aria-label="Choose community"] a')).toHaveLength(2); expect(sidebar.querySelector('[aria-label="Community league navigation"]')).toBeNull(); expect(host.querySelector('#community-picker')).toBeNull(); });
it('defaults to the reference dark community theme', () => { mount(); expect(host.querySelector('.community-workspace').dataset.theme).toBe('dark'); expect(host.querySelector('dialog[aria-label="Community settings"]').classList.contains('bg-slate-900')).toBe(true); });
it('switches the workspace and dialogs together using the retained theme toggle', async () => { mount(); host.querySelector('[aria-label="Toggle light and dark community theme"]').click(); await settle(); expect(host.querySelector('.community-workspace').dataset.theme).toBe('light'); expect(host.querySelector('dialog[aria-label="Community settings"]').classList.contains('bg-white')).toBe(true); expect(mocks.fetch).not.toHaveBeenCalled(); });
it('restores the original Home panel groups', () => { mount(); const headings = [...host.querySelectorAll('[aria-label="Community home"] h2')].map(node => node.textContent); expect(headings).toEqual(['Connections', 'Members', 'Drafting', 'Syncs', 'League Overview', 'Integrations']); });

it('uses community identity and live totals in the reference header', async () => { mount(Workspace, payload({ leagues: [league], servers: [{ id: 9, name: 'Connected guild' }], fantraxConnected: true })); await settle(); const header = host.querySelector('main > header'); expect(header.querySelector('h1').textContent).toBe('Community One'); expect(header.textContent).toContain('1 League'); expect(header.textContent).toContain('15 Members'); expect(header.textContent).toContain('2 Connections'); });
it('retains the supplied community initials inside the shield treatment', () => { mount(Workspace, payload({ activeCommunity: { id: 1, name: 'Community One', initials: 'CO', role: 'Member' } })); expect(host.querySelector('main > header').textContent).toContain('CO'); expect(host.querySelector('main > header svg')).not.toBeNull(); });

it('places the five tabs before the community identity and selectors', () => { mount(); const tabs = host.querySelector('[aria-label="Community sections"]'); const header = host.querySelector('main > header'); expect(tabs.compareDocumentPosition(header) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy(); expect(tabs.compareDocumentPosition(host.querySelector('aside')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy(); });
it('switches communities through the thin mobile selector using the supplied URL', async () => { mount(); const select = host.querySelector('select[aria-label="Select community"]'); select.value = '2'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle(); expect(mocks.visit).toHaveBeenCalledWith('/communities?active=2'); });
it('ignores an unknown community selector value', async () => { mount(); const select = host.querySelector('select[aria-label="Select community"]'); select.value = '999'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle(); expect(mocks.visit).not.toHaveBeenCalled(); });
it('uses the compact totals as direct links to their sections', async () => { mount(); const totals = host.querySelector('[aria-label="Community totals"]'); totals.querySelectorAll('button')[0].click(); await settle(); expect(host.querySelector('[aria-label="Community members"]')).not.toBeNull(); totals.querySelectorAll('button')[1].click(); await settle(); expect(host.querySelector('[aria-label="Community leagues"]')).not.toBeNull(); totals.querySelectorAll('button')[2].click(); await settle(); expect(host.querySelector('[aria-label="Community connections"]')).not.toBeNull(); });
it('opens a linked league from the Home overview', async () => { mount(Workspace, payload({ leagues: [league] })); const overview = host.querySelector('[aria-label="Connected services overview"]'); expect(overview.textContent).toContain('Hockey League'); overview.querySelectorAll('button')[1].click(); await settle(); expect(mocks.fetch).toHaveBeenCalledWith(league.teamsUrl, expect.any(Object)); });


it('opens Waitlist beside Members and Tiers without leaving the community', async () => {
    const waitlistUrl = '/org/1/waitlist';
    mocks.fetch.mockImplementation(async url => String(url).startsWith(waitlistUrl)
        ? { ok: true, json: async () => ({ data: [], current_page: 1, last_page: 1, total: 0 }) }
        : respond({ ok: true, data: [], teams: [] }));
    mount(Workspace, payload({ endpoints: { ...endpoints, waitlist: waitlistUrl } }));
    await click('members'); await click('Waitlist');
    expect(host.querySelector('[aria-label="Community waitlist"]')).not.toBeNull();
    expect(mocks.fetch).toHaveBeenCalledWith(waitlistUrl + '?page=1', expect.any(Object));
    expect(mocks.visit).not.toHaveBeenCalled();
});
it('does not expose waitlist management without its authorized endpoint', async () => {
    mount(); await click('members'); expect(button('Waitlist')).toBeUndefined();
});
it('opens the community-wide manually maintained vacant teams view', async () => {
    mocks.fetch.mockResolvedValue({ ok: true, json: async () => ({ data: [{ id: 1, team: 'Anaheim', league: 'League A', url: '/public/r/fixture' }] }) });
    mount(Workspace, payload({ endpoints: { ...endpoints, vacancies: '/org/1/vacancies' } }));
    await click('Vacant Teams');
    expect(host.querySelector('[aria-label="Vacant teams"]').textContent).toContain('Anaheim');
    expect(host.querySelector('[aria-label="Vacant teams"] a').getAttribute('href')).toBe('/public/r/fixture');
});
it('shows the larger share icon and saves explicit vacancy toggles in league Teams', async () => {
    mocks.fetch.mockImplementation(async (url, options) => options?.method === 'PUT'
        ? { ok: true, json: async () => ({ is_vacant: true }) }
        : respond({ ok: true, teams: [{ id: 'one', name: 'Team One', can_share_roster: true, vacancy_url: '/vacancies/one', is_vacant: false }] }));
    mount(Workspace, payload({ leagues: [league], canEdit: true }));
    await click('leagues');
    [...host.querySelectorAll('[aria-label="Community leagues"] button')].find(node => node.textContent.includes('Hockey League')).click(); await settle();
    const share = host.querySelector('[aria-label="Share roster for Team One"] svg');
    expect(share.classList.contains('h-6')).toBe(true);
    const availability = host.querySelector('[aria-label="Availability for Team One"]');
    expect(availability.textContent).toBe('Taken'); availability.click(); await settle();
    expect(availability.textContent).toBe('Vacant');
    expect(mocks.fetch).toHaveBeenCalledWith('/vacancies/one', expect.objectContaining({ method: 'PUT', body: JSON.stringify({ is_vacant: true }) }));
});

it('restores the community vacancies view from its explicit tab URL', () => {
    expect(initialCommunityTab('?tab=vacancies')).toBe('vacancies');
});
