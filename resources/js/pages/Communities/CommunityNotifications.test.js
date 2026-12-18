/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick } from 'vue';
import Notifications from './CommunityNotifications.vue';
import { emptyNotificationForm, normalizeReportFilters, notificationPayload, scheduleLabel, windowLabel } from './notification-config';

vi.mock('reka-ui', () => {
    const wrapper = { setup: (_, { slots, attrs }) => () => h('div', attrs, slots.default?.()) };
    return { DialogRoot: { props: ['open'], setup: (props, { slots }) => () => props.open ? h('div', slots.default?.()) : null }, DialogPortal: wrapper, DialogOverlay: wrapper, DialogContent: wrapper,
        DialogTitle: { setup: (_, { slots }) => () => h('h2', slots.default?.()) }, DialogDescription: { setup: (_, { slots }) => () => h('p', slots.default?.()) } };
});
const catalog = () => ({ default_timezone: 'America/Toronto', reports: [
    { key: 'top_performers', label: 'Top Performers', group: 'Top Performers', entities: ['player'], positions: ['all', 'F', 'D', 'G', 'skater', 'winger', 'C'], aggregations: ['totals'], rookies: false },
    { key: 'leaders.goals', label: 'Top Goals', group: 'Leaders', entities: ['player', 'team'], positions: ['all', 'F', 'D', 'skater', 'winger', 'C'], aggregations: ['totals', 'averages', 'per_60'], rookies: false },
    { key: 'goalies.sv_pct', label: 'Top Goalies · SV%', group: 'Goalies', entities: ['player'], positions: ['G'], aggregations: ['averages'], rookies: false },
    { key: 'rookies.goals', label: 'Rookie Leaders · Goals', group: 'Rookies', entities: ['player'], positions: ['all', 'F', 'D', 'skater', 'winger', 'C'], aggregations: ['totals', 'averages', 'per_60'], rookies: true },
    { key: 'lines.corsi', label: 'Top Lines · Corsi', group: 'Lines', entities: ['line'], positions: ['all'], aggregations: ['totals', 'averages', 'per_60'], rookies: false },
], windows: { last_night: 'Last night only', season: 'Current season', month: 'This month', rolling_days: 'Rolling past days', week: 'This week (Mon–Sun)', rolling_7_days: 'Rolling past 7 days', last_5_games: 'Past 5 games', last_10_games: 'Past 10 games', last_20_games: 'Past 20 games' },
aggregations: { totals: 'Totals', averages: 'Averages', per_60: 'Totals / 60' }, entities: { player: 'Players', team: 'Teams', line: 'Lines' }, positions: { all: 'All positions', F: 'Forwards', D: 'Defensemen', G: 'Goalies', skater: 'Skaters', winger: 'Wingers', C: 'Centers' }, rookies: { all: 'All players', rookie: 'Rookies only', non_rookie: 'Non-rookies only' } });
const row = (extra = {}) => ({ ...emptyNotificationForm(), id: 1, name: 'Morning report', report_key: 'leaders.goals', discord_server_id: 1, channel_id: '234567890123456789', channel_name: 'reports', server_name: 'Community Guild', update_url: '/notifications/1', delete_url: '/notifications/1', ...extra });
const inventory = (extra = {}) => ({ notifications: [row()], webhooks: [], servers: [{ id: 1, name: 'Community Guild', channels_url: '/channels/1' }], catalog: catalog(), can_manage: true, store_url: '/notifications', webhook_store_url: '/webhooks', ...extra });
let app;
let host;
let data;
const notify = vi.fn();
const fetchMock = vi.fn();
const response = (body, ok = true) => ({ ok, json: async () => body });
const settle = async () => { for (let index = 0; index < 16; index++) await nextTick(); };
async function mount(extra = {}, theme = 'light') {
    data = inventory(extra); host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(Notifications, { url: '/inventory', theme }) }); app.provide('notify', notify); app.mount(host); await settle();
}
const button = name => [...host.querySelectorAll('button')].find(node => node.textContent.trim() === name || node.getAttribute('aria-label') === name);
const click = async name => { const node = button(name); expect(node).toBeDefined(); node.click(); await settle(); };
const field = name => host.querySelector(`[aria-label="${name}"]`);
async function set(name, value) { const node = field(name); node.value = value; node.dispatchEvent(new Event(node.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true })); await settle(); }
async function destination() { await set('Discord server', '1'); await set('Discord channel', '234567890123456789'); }
async function submit() { host.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); await settle(); }
beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-18T12:00:00Z')); vi.clearAllMocks();
    fetchMock.mockImplementation(async (url, options) => {
        if (url === '/inventory') return response(data);
        if (url === '/channels/1') return response({ channels: [{ id: '234567890123456789', name: 'reports' }] });
        if (url === '/webhooks') return response({ webhook: { id: 9, name: 'New destination', discord_server_id: 1, channel_id: '234567890123456789', channel_name: 'reports' } });
        if (options.method === 'DELETE') return response({ deleted: true });
        return response({ notification: row({ ...JSON.parse(options.body), id: url === '/notifications/1' ? 1 : 2 }) });
    });
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => { app?.unmount(); host?.remove(); app = null; host = null; vi.unstubAllGlobals(); vi.useRealTimers(); });

it('loads only the supplied community inventory endpoint', async () => { await mount(); expect(fetchMock).toHaveBeenCalledTimes(1); expect(fetchMock.mock.calls[0][0]).toBe('/inventory'); });
it('shows the configured report schedule and Discord destination', async () => { await mount(); expect(host.textContent).toContain('Morning report'); expect(host.textContent).toContain('5:00 AM'); expect(host.textContent).toContain('Community Guild'); expect(host.textContent).toContain('#reports'); });
it('shows that sending is not enabled for these configurations', async () => { await mount(); expect(host.textContent).toContain('Delivery is not enabled yet.'); });
it('hides create and edit controls from non managers', async () => { await mount({ can_manage: false }); expect(button('+ Create notification')).toBeUndefined(); expect(button('Edit Morning report')).toBeUndefined(); });
it('filters inventory locally without another request', async () => { await mount(); await set('Search notifications', 'not present'); expect(host.textContent).toContain('No matching notifications.'); expect(fetchMock).toHaveBeenCalledTimes(1); });
it('filters by webhook delivery locally', async () => { await mount(); await set('Filter delivery method', 'webhook'); expect(host.textContent).toContain('No matching notifications.'); });
it('opens the create slide over with a blank name and daily five am schedule', async () => { await mount(); await click('+ Create notification'); expect(field('Notification name').value).toBe(''); expect(field('Delivery time').value).toBe('05:00'); expect(field('Frequency').value).toBe('daily'); });
it('lists grouped report choices from the backend catalog', async () => { await mount(); await click('+ Create notification'); expect(field('Report type').querySelectorAll('optgroup')).toHaveLength(5); expect(field('Report type').textContent).toContain('Rookie Leaders'); });
it('shows all requested time windows', async () => { await mount(); await click('+ Create notification'); expect(field('Time window').options).toHaveLength(9); });
it('shows a rolling days input only for its time window', async () => { await mount(); await click('+ Create notification'); expect(field('Rolling days')).toBeNull(); await set('Time window', 'rolling_days'); expect(field('Rolling days').value).toBe('7'); });
it('restricts goalie report position and aggregation to compatible values', async () => { await mount(); await click('+ Create notification'); await set('Report type', 'goalies.sv_pct'); expect(field('Positions').value).toBe('G'); expect(field('Aggregation').value).toBe('averages'); expect(field('Positions').options).toHaveLength(1); });
it('sets and locks rookie only status for rookie reports', async () => { await mount(); await click('+ Create notification'); await set('Report type', 'rookies.goals'); expect(field('Player status').value).toBe('rookie'); expect(field('Player status').disabled).toBe(true); });
it('removes player filters for line reports', async () => { await mount(); await click('+ Create notification'); await set('Report type', 'lines.corsi'); expect(field('Entities').value).toBe('line'); expect(field('Positions')).toBeNull(); expect(field('Player status')).toBeNull(); });
it('shows weekdays for weekly recurrence', async () => { await mount(); await click('+ Create notification'); expect(field('Sun')).toBeNull(); await set('Frequency', 'weekly'); expect(field('Sun').checked).toBe(true); expect(field('Mon')).not.toBeNull(); });
it('loads channels only after a Discord server is chosen', async () => { await mount(); await click('+ Create notification'); expect(fetchMock).toHaveBeenCalledTimes(1); await set('Discord server', '1'); expect(field('Discord channel').textContent).toContain('#reports'); expect(fetchMock.mock.calls[1][0]).toBe('/channels/1'); });
it('saves a new bot configuration and updates inventory without navigation', async () => { await mount(); await click('+ Create notification'); await set('Notification name', 'New report'); await destination(); await submit(); const call = fetchMock.mock.calls.find(([, options]) => options.method === 'POST'); expect(call[0]).toBe('/notifications'); expect(JSON.parse(call[1].body)).toMatchObject({ name: 'New report', delivery_method: 'bot', channel_id: '234567890123456789', weekdays: [] }); expect(host.textContent).toContain('New report'); expect(notify).toHaveBeenCalledWith(expect.objectContaining({ type: 'success' })); });
it('opens and updates an existing configuration', async () => { await mount(); await click('Edit Morning report'); expect(field('Notification name').value).toBe('Morning report'); await set('Notification name', 'Changed'); await submit(); expect(fetchMock.mock.calls.find(([, options]) => options.method === 'PUT')[0]).toBe('/notifications/1'); expect(host.textContent).toContain('Changed'); });
it('duplicates configuration through creation rather than overwriting the source', async () => { await mount(); await click('Duplicate Morning report'); expect(field('Notification name').value).toBe('Morning report (copy)'); await submit(); expect(fetchMock.mock.calls.find(([, options]) => options.method === 'POST')[0]).toBe('/notifications'); });
it('keeps invalid form values and displays server validation errors', async () => { await mount(); await click('+ Create notification'); await set('Notification name', 'Keep me'); fetchMock.mockResolvedValue(response({ message: 'Invalid schedule', errors: { weekdays: ['Select a weekday.'] } }, false)); await submit(); expect(field('Notification name').value).toBe('Keep me'); expect(host.textContent).toContain('Select a weekday.'); });
it('offers saved webhooks without Discord fields or channel requests', async () => { await mount({ webhooks: [{ id: 9, name: 'Reports hook' }] }); await click('+ Create notification'); await set('Delivery method', 'webhook'); await set('Webhook destination', '9'); expect(field('Discord channel')).toBeNull(); expect(field('Discord server')).toBeNull(); expect(fetchMock).toHaveBeenCalledTimes(1); });
it('creates a webhook in the drawer and selects the saved destination', async () => { await mount(); await click('+ Create notification'); await set('Delivery method', 'webhook'); await set('Webhook destination', 'new'); await set('Webhook name', 'New destination'); await set('Webhook receiving URL', 'https://example.test/private'); await click('Save webhook'); expect(fetchMock.mock.calls.find(([url]) => url === '/webhooks')[1].method).toBe('POST'); expect(field('Webhook destination').value).toBe('9'); expect(field('Webhook receiving URL')).toBeNull(); });
it('saves an existing webhook reference without sending its URL in report configuration', async () => { await mount({ webhooks: [{ id: 9, name: 'Reports hook', discord_server_id: 1, channel_id: '234567890123456789', channel_name: 'reports' }] }); await click('+ Create notification'); await set('Notification name', 'Via webhook'); await set('Delivery method', 'webhook'); await set('Webhook destination', '9'); await submit(); const body = JSON.parse(fetchMock.mock.calls.find(([url]) => url === '/notifications')[1].body); expect(body.webhook_destination_id).toBe('9'); expect(body).not.toHaveProperty('receiving_url'); });
it('requires confirmation before deleting a configuration', async () => { await mount(); await click('Delete Morning report'); expect(fetchMock).toHaveBeenCalledTimes(1); await click('Delete notification'); expect(fetchMock.mock.calls.find(([, options]) => options.method === 'DELETE')[0]).toBe('/notifications/1'); expect(host.textContent).toContain('No notifications configured yet.'); });
it('does not poll or queue deliveries while idle', async () => { await mount(); vi.advanceTimersByTime(86400000); await settle(); expect(fetchMock).toHaveBeenCalledTimes(1); });
it('aborts an in flight request when leaving this tab', async () => { fetchMock.mockImplementation(() => new Promise(() => {})); await mount(); const signal = fetchMock.mock.calls[0][1].signal; app.unmount(); app = null; expect(signal.aborted).toBe(true); });
it('uses the selected light or dark theme for the inventory and drawer', async () => { await mount({}, 'dark'); await click('+ Create notification'); const scopes = host.querySelectorAll('.notification-scope'); expect(scopes.length).toBeGreaterThan(1); for (const scope of scopes) expect(scope.dataset.theme).toBe('dark'); });
it('formats Sunday eleven pm without converting it to another timezone', () => { expect(scheduleLabel({ frequency: 'weekly', weekdays: [0], delivery_time: '23:00', timezone: 'America/Toronto' })).toBe('Sun · 11:00 PM · America/Toronto'); });
it('uses the chosen rolling day count in summaries', () => { expect(windowLabel({ time_window: 'rolling_days', rolling_days: 14 }, catalog())).toBe('Rolling past 14 days'); });
it('drops non configuration fields and stale bot webhook references from payloads', () => { expect(notificationPayload({ ...emptyNotificationForm(), receiving_url: 'secret', webhook_destination_id: 99 })).not.toHaveProperty('receiving_url'); expect(notificationPayload({ ...emptyNotificationForm(), webhook_destination_id: 99 }).webhook_destination_id).toBeNull(); });
it('clears player only filters for a team report', () => { const form = { ...emptyNotificationForm(), report_key: 'leaders.goals', entity: 'team', position: 'C', rookie_status: 'rookie' }; normalizeReportFilters(form, catalog()); expect(form.position).toBe('all'); expect(form.rookie_status).toBe('all'); });
it('enables Save Webhook using just the name and receiving URL', async () => { await mount({ servers: [] }); await click('+ Create notification'); await set('Delivery method', 'webhook'); await set('Webhook destination', 'new'); expect(button('Save webhook').disabled).toBe(true); await set('Webhook name', 'My hook'); await set('Webhook receiving URL', 'https://example.test/hook'); expect(button('Save webhook').disabled).toBe(false); await click('Save webhook'); const body = JSON.parse(fetchMock.mock.calls.find(([url]) => url === '/webhooks')[1].body); expect(body).toEqual({ name: 'My hook', receiving_url: 'https://example.test/hook' }); });
it('restores required bot destination controls when switching back', async () => { await mount(); await click('+ Create notification'); await set('Delivery method', 'webhook'); expect(field('Discord server')).toBeNull(); await set('Delivery method', 'bot'); expect(field('Discord server').required).toBe(true); expect(field('Discord channel').required).toBe(true); });
it('clears legacy Discord metadata from webhook report payloads', () => { const body = notificationPayload({ ...emptyNotificationForm(), delivery_method: 'webhook', webhook_destination_id: 9, discord_server_id: 1, channel_id: '234567890123456789' }); expect(body.discord_server_id).toBeNull(); expect(body.channel_id).toBeNull(); expect(body.webhook_destination_id).toBe(9); });
