/* @vitest-environment jsdom */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { readFileSync } from 'node:fs';
import { URL as FileURL } from 'node:url';
import { parse, compileTemplate } from '@vue/compiler-sfc';
import adminHub from '../../admin/admin-hub';
import { createApp, h, nextTick } from 'vue';
import Automations from './Automations.vue';
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, usePage: () => ({ props: { shell: { csrf: 'fixture-csrf' } } }) }));
vi.mock('../../layouts/AppLayout.vue', () => ({ default: { name: 'AppLayout', render: () => null } }));
let app, host, fetchMock, notify, props;
const nativeShow = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'showModal');
const nativeClose = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'close');
const initial = () => ({ name: 'DIQ', status: 'online', connections: 2, interactions_today: 3, messages_today: 4, failures_today: 1,
    heartbeat_at: '2026-12-24T12:00:00Z', runtime: { uptime_seconds: 65, latency_ms: 12, bot_token_present: true, pending_exchanges: 0, dropped_exchanges: 0 },
    app_health: { bot_token_present: true, bot_api_secret_present: true }, worker_health: null, worker_checked_at: null,
    control_available: false, activity: [], recent_controls: [] });
const server = () => ({ id: 1, guild_id: '123456789012345678', name: 'League server', state: 'active', installed: true, role_configured: true,
    features: {}, permissions: { manage_roles: true }, communities: ['Community A'], action_url: '/connections/1', install_url: '/install/1' });
const listing = rows => ({ data: rows, current_page: 1, last_page: 1, total: rows.length });
const response = (data, ok = true) => ({ ok, json: async () => data });
const settle = async () => { for (let i = 0; i < 15; i++) await nextTick(); };
const button = label => [...host.querySelectorAll('button')].find(node => node.textContent.trim() === label);
const click = async label => { const node = button(label); expect(node).toBeDefined(); node.click(); await settle(); };
function mount(extra = {}) {
    props = { initial: initial(), endpoints: { overview: '/overview', servers: '/servers', exchanges: '/exchanges', commands: '/commands', process: '/process', probe: '/probe' }, ...extra };
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(Automations, props) }); app.provide('notify', notify); app.mount(host);
}
beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-24T12:00:00Z'));
    vi.stubGlobal('crypto', { randomUUID: () => '11111111-1111-4111-8111-111111111111' });
    notify = vi.fn();
    fetchMock = vi.fn(async url => response(String(url).startsWith('/overview') ? initial()
        : String(url).startsWith('/servers') ? listing([server()])
        : String(url).startsWith('/commands') ? { registered: ['waitlist'], usage: [], definitions: [] } : listing([])));
    vi.stubGlobal('fetch', fetchMock);
    Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value() { this.setAttribute('open', ''); } });
    Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value() { this.removeAttribute('open'); } });
});
afterEach(() => {
    app?.unmount(); host?.remove(); app = null; host = null;
    if (nativeShow) Object.defineProperty(HTMLDialogElement.prototype, 'showModal', nativeShow); else delete HTMLDialogElement.prototype.showModal;
    if (nativeClose) Object.defineProperty(HTMLDialogElement.prototype, 'close', nativeClose); else delete HTMLDialogElement.prototype.close;
    vi.unstubAllGlobals(); vi.useRealTimers();
});

it('opens the stored overview immediately without making a request', () => { mount(); expect(host.querySelector('[aria-label="DIQ overview"]')).not.toBeNull(); expect(fetchMock).not.toHaveBeenCalled(); });
it('shows the five DIQ sections', () => { mount(); for (const name of ['overview', 'servers', 'conversations', 'activity', 'commands']) expect(button(name)).toBeDefined(); });
it('shows observed process health without treating it as a permission grant', () => { mount(); expect(host.querySelector('[data-bot-status]').textContent).toBe('online'); expect(button('restart').disabled).toBe(true); });
it('shows unknown when no recent heartbeat exists', () => { mount({ initial: { ...initial(), status: 'unknown', heartbeat_at: null } }); expect(host.querySelector('[data-bot-status]').textContent).toBe('unknown'); expect(host.textContent).toContain('Not observed'); });
it('keeps observed uptime separate from seconds and minute formatting', () => { mount(); expect(host.textContent).toContain('1m'); expect(host.textContent).not.toContain('65s'); });
it('exposes app and actual worker credential presence separately', () => { mount(); expect(host.textContent).toContain('Queue worker'); expect(host.textContent).toContain('Unknown'); expect(host.textContent).toContain('Configured'); });
it('queues worker checks only after an explicit click', async () => { mount(); fetchMock.mockResolvedValue(response({ queued: true })); await click('Check worker'); expect(fetchMock.mock.calls[0]).toEqual(['/probe', expect.objectContaining({ method: 'POST', body: '{}' })]); expect(notify).toHaveBeenCalledWith(expect.objectContaining({ type: 'info' })); });
it('updates background health quietly without replacing page content', async () => { mount(); await vi.advanceTimersByTimeAsync(10000); await settle(); expect(fetchMock).toHaveBeenCalledTimes(1); expect(host.querySelector('[aria-label="DIQ overview"]')).not.toBeNull(); expect(host.querySelector('[role="status"]')).toBeNull(); });
it('does not introduce a banner for failed background polling', async () => { mount(); fetchMock.mockRejectedValue(new Error('offline')); await vi.advanceTimersByTimeAsync(10000); await settle(); expect(host.querySelector('[role="alert"]')).toBeNull(); });
it('stops automatic polls after unmount', async () => { mount(); app.unmount(); app = null; await vi.advanceTimersByTimeAsync(20000); expect(fetchMock).not.toHaveBeenCalled(); });
it('loads servers only when their section is selected', async () => { mount(); await click('servers'); expect(fetchMock).toHaveBeenCalledWith('/servers?page=1', expect.objectContaining({ credentials: 'same-origin' })); expect(host.textContent).toContain('League server'); });
it('shows installation evidence and saved role configuration per server', async () => { mount(); await click('servers'); expect(host.textContent).toContain('Observed installed'); expect(host.textContent).toContain('Waitlist role · Configured'); });
it('opens a pause confirmation without immediately changing the server', async () => { mount(); await click('servers'); await click('Pause'); expect(host.querySelector('dialog').textContent).toContain('preserving installation'); expect(fetchMock).toHaveBeenCalledTimes(1); });
it('saves only the selected connection action with CSRF and a stable request ID', async () => { mount(); await click('servers'); await click('Pause'); fetchMock.mockImplementation(async (url, options) => response(options?.method === 'POST' ? { status: 'succeeded' } : String(url).startsWith('/overview') ? initial() : listing([server()]))); await click('Confirm'); const call = fetchMock.mock.calls.find(([url, options]) => url === '/connections/1' && options.method === 'POST'); expect(JSON.parse(call[1].body)).toMatchObject({ action: 'pause', request_id: '11111111-1111-4111-8111-111111111111' }); expect(call[1].headers['X-CSRF-TOKEN']).toBe('fixture-csrf'); });
it('requires REMOVE rather than treating pause as uninstall', async () => { mount(); await click('servers'); await click('Remove bot'); expect(host.querySelector('[aria-label="Control confirmation"]').getAttribute('pattern')).toBe('REMOVE'); expect(host.querySelector('dialog').textContent).toContain('Reinstallation requires Discord authorization'); });
it('retains the existing installation URL for reconnecting', async () => { mount(); await click('servers'); expect(host.querySelector('a[href="/install/1"]').textContent).toContain('reconnect'); });
it('opens per-server feature controls instead of a command editor', async () => { mount(); await click('servers'); await click('Settings'); expect(host.querySelectorAll('dialog input[type="checkbox"]')).toHaveLength(6); expect(host.querySelector('dialog textarea')).toBeNull(); });
it('warns that a process restart affects every connected server', async () => { mount({ initial: { ...initial(), control_available: true } }); await click('restart'); expect(host.querySelector('dialog').textContent).toContain('all connected servers'); expect(host.querySelector('[aria-label="Control confirmation"]').getAttribute('pattern')).toBe('CONFIRM'); });
it('does not describe an unknown process result as success', async () => { mount({ initial: { ...initial(), control_available: true } }); await click('restart'); const input = host.querySelector('[aria-label="Control confirmation"]'); input.value = 'CONFIRM'; input.dispatchEvent(new Event('input', { bubbles: true })); fetchMock.mockResolvedValue(response({ status: 'unknown', error: 'Not confirmed' })); host.querySelector('dialog form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); expect(host.querySelector('dialog [role="alert"]').textContent).toBe('Not confirmed'); expect(notify).not.toHaveBeenCalled(); });
it('lists the latest conversation entries from the dedicated endpoint', async () => { mount(); await click('conversations'); expect(fetchMock.mock.calls[0][0]).toContain('/exchanges?page=1&view=conversations'); expect(host.textContent).toContain('No matching exchanges'); });
it('renders transcript text as text rather than executable markup', async () => { fetchMock.mockResolvedValue(response(listing([{ id: 1, actor_name: 'Candidate', content: '<script>bad()</script>', conversation_key: 'abc', direction: 'in', kind: 'message', status: 'received', created_at: '2026-12-24T12:00:00Z' }]))); mount(); await click('conversations'); expect(host.querySelector('script')).toBeNull(); expect(host.textContent).toContain('<script>bad()</script>'); });
it('opens the selected conversation using its saved key', async () => { fetchMock.mockResolvedValue(response(listing([{ id: 1, actor_name: 'Candidate', content: 'Hello', conversation_key: 'abc', direction: 'in', kind: 'message', status: 'received' }]))); mount(); await click('conversations'); await click('Open conversation →'); expect(fetchMock.mock.calls.at(-1)[0]).toContain('conversation_key=abc'); expect(host.textContent).toContain('oldest first'); });
it('uses activity mode without grouping it into conversation summaries', async () => { mount(); await click('activity'); expect(fetchMock.mock.calls[0][0]).toContain('view=activity'); });
it('loads observed commands without exposing terminal editing controls', async () => { mount(); await click('commands'); expect(host.textContent).toContain('waitlist'); expect(host.textContent).toContain('planned separately'); expect(host.querySelector('textarea')).toBeNull(); });
it('mounts the command centre only when Commands is selected and retains existing registrations', async () => {
    fetchMock.mockImplementation(async url => response(String(url).startsWith('/tasks') ? { commands: [], runners: [], permissions: { edit: true }, executions: { data: [], last_page: 1 } } : { registered: ['waitlist'], definitions: [], usage: [] }));
    mount({ endpoints: { overview: '/overview', servers: '/servers', exchanges: '/exchanges', commands: '/commands', process: '/process', probe: '/probe', workspace: '/tasks' } });
    expect(fetchMock).not.toHaveBeenCalled(); await click('commands');
    expect(host.querySelector('[aria-label="Automation commands"]')).not.toBeNull(); expect(host.textContent).toContain('waitlist'); expect(fetchMock.mock.calls.some(([url]) => String(url).startsWith('/tasks'))).toBe(true);
});
it('supports explicit person and date filters', async () => { mount(); await click('conversations'); const input = host.querySelector('[aria-label="Search person or command"]'); input.value = 'Candidate'; input.dispatchEvent(new Event('input', { bubbles: true })); host.querySelector('section form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); expect(fetchMock.mock.calls.at(-1)[0]).toContain('q=Candidate'); });
it('shows initial loading feedback while the selected inventory is pending', async () => { fetchMock.mockImplementation(() => new Promise(() => {})); mount(); await click('servers'); expect(host.querySelector('[role="status"]').textContent).toContain('Loading servers'); });
it('aborts pending inventory requests on navigation', async () => { fetchMock.mockImplementationOnce(() => new Promise(() => {})).mockResolvedValue(response({ registered: [], definitions: [], usage: [] })); mount(); await click('servers'); const signal = fetchMock.mock.calls[0][1].signal; await click('commands'); expect(signal.aborted).toBe(true); });
it('offers page controls only when the inventory has more than one page', async () => { fetchMock.mockResolvedValue(response({ ...listing([server()]), last_page: 2, total: 26 })); mount(); await click('servers'); expect(button('Previous').disabled).toBe(true); await click('Next'); expect(fetchMock.mock.calls.at(-1)[0]).toContain('page=2'); });
it('shows explicit inventory errors without discarding health observations', async () => { mount(); fetchMock.mockResolvedValue(response({ message: 'Unavailable' }, false)); await click('servers'); expect(host.querySelector('[role="alert"]').textContent).toBe('Unavailable'); expect(host.querySelector('[data-bot-status]').textContent).toBe('online'); });
it('aborts unfinished requests when the panel is removed', async () => { fetchMock.mockImplementation(() => new Promise(() => {})); mount(); await click('servers'); const signal = fetchMock.mock.calls[0][1].signal; app.unmount(); app = null; expect(signal.aborted).toBe(true); });


it('loads the embedded DIQ overview only when the panel mounts', async () => {
    mount({ initial: null, embedded: true });
    expect(host.querySelector('[role="status"]').textContent).toBe('Loading DIQ…');
    expect(fetchMock).toHaveBeenCalledWith('/overview', expect.objectContaining({ credentials: 'same-origin' }));
    await settle();
    expect(host.querySelector('[aria-label="DIQ overview"]')).not.toBeNull();
    expect(fetchMock).toHaveBeenCalledTimes(1);
});
it('embeds every DIQ section without a second app layout or main element', async () => {
    mount({ initial: null, embedded: true }); await settle();
    expect(host.querySelector('[data-diq-panel]').tagName).toBe('SECTION');
    expect(host.querySelector('main')).toBeNull();
    for (const name of ['overview', 'servers', 'conversations', 'activity', 'commands']) expect(button(name)).toBeDefined();
});
it('keeps a failed initial DIQ load local and offers Retry', async () => {
    fetchMock.mockResolvedValueOnce(response({ message: 'Migration required' }, false));
    mount({ initial: null, embedded: true }); await settle();
    expect(host.querySelector('[role="alert"]').textContent).toBe('Migration required');
    expect(host.querySelector('[aria-label="DIQ overview"]')).toBeNull();
    await click('Retry');
    expect(host.querySelector('[aria-label="DIQ overview"]')).not.toBeNull();
});
it('does not repeatedly poll an initial overview that failed to load', async () => {
    fetchMock.mockResolvedValue(response({ message: 'Unavailable' }, false));
    mount({ initial: null, embedded: true }); await settle();
    await vi.advanceTimersByTimeAsync(30000); await settle();
    expect(fetchMock).toHaveBeenCalledTimes(1);
});
it('aborts initial DIQ loading when its admin tab is left', async () => {
    fetchMock.mockImplementation(() => new Promise(() => {}));
    mount({ initial: null, embedded: true });
    const signal = fetchMock.mock.calls[0][1].signal;
    app.unmount(); app = null;
    expect(signal.aborted).toBe(true);
});
it('uses the same server controls inside the embedded admin panel', async () => {
    mount({ initial: null, embedded: true }); await settle();
    await click('servers'); await click('Pause');
    expect(host.querySelector('dialog').textContent).toContain('League server');
    host.querySelector('dialog form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    await settle();
    expect(fetchMock.mock.calls.some(([url, settings]) => url === '/connections/1' && JSON.parse(settings.body).action === 'pause')).toBe(true);
});

describe('DIQ admin tab', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('opens the DIQ query tab for an authorized administrator', async () => {
        vi.stubGlobal('window', { location: { search: '?tab=diq' } });
        expect(adminHub({ canManageDiq: true }).activeTab).toBe('diq');
    });

    it('ignores the DIQ query tab without bot management permission', async () => {
        vi.stubGlobal('window', { location: { search: '?tab=diq' } });
        expect(adminHub({ canManageDiq: false }).activeTab).toBe('imports');
    });

    it('keeps unauthorized programmatic tab changes out of DIQ', async () => {
        const hub = adminHub({ canManageDiq: false });
        await hub.setTab('diq');
        expect(hub.activeTab).toBe('imports');
    });

    it('updates the tab URL without fetching bot data from the shared admin helper', async () => {
        const replaceState = vi.fn();
        vi.stubGlobal('window', { location: { search: '', href: 'http://localhost/admin' }, history: { replaceState, state: null } });
        vi.stubGlobal('fetch', vi.fn());
        const hub = adminHub({ canManageDiq: true });
        await hub.setTab('diq');
        expect(hub.activeTab).toBe('diq');
        expect(replaceState.mock.calls[0][2]).toContain('tab=diq');
        expect(fetch).not.toHaveBeenCalled();
    });

    it('places DIQ in the real admin tab row and mounts its renderer conditionally', () => {
        const source = readFileSync(new FileURL('./Dashboard.vue', import.meta.url), 'utf8');
        expect(source).toContain('data-track="admin.tab.diq"');
        expect(source).toContain("@click=\"setTab('diq')\"");
        expect(source).toContain("<Automations v-if=\"activeTab === 'diq' && diqEndpoints\" :endpoints=\"diqEndpoints\" embedded />");
        expect(source).not.toContain('<iframe');
        expect(compileTemplate({ source: parse(source).descriptor.template.content, filename: 'Dashboard.vue', id: 'diq-tab' }).errors).toEqual([]);
    });
});
