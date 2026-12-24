/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import Prospects from './CommunityGmProspects.vue';

let app, host, props, fetchMock, notify, csrf;
const nativeShow = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'showModal');
const nativeClose = Object.getOwnPropertyDescriptor(HTMLDialogElement.prototype, 'close');
const row = (extra = {}) => ({ id: 1, name: 'Discord Candidate', interests: [{ team: 'Anaheim Ducks', league: 'League A' }], avatar: null,
    status: 'requested', notes: 'Follow up', joined_at: '2026-12-23T12:00:00Z', left_at: null,
    action_url: '/community/1/waitlist/1/actions', update_url: '/community/1/league/2/interests/1', ...extra });
const response = (data, ok = true) => ({ ok, json: async () => data });
const listing = (data = [row()], extra = {}) => response({ data, current_page: 1, last_page: 1, total: data.length, ...extra });
const settle = async () => { for (let i = 0; i < 12; i++) await nextTick(); };
const mount = () => {
    props = reactive({ url: '/community/1/league/2/interests' });
    host = document.createElement('div'); document.body.append(host);
    app = createApp({ render: () => h(Prospects, props) }); app.provide('notify', notify); app.mount(host);
};
const button = label => [...host.querySelectorAll('button')].find(node => node.textContent === label);
const filter = async value => { const select = host.querySelector('[aria-label="Filter candidates"]'); select.value = value; select.dispatchEvent(new Event('change', { bubbles: true })); await settle(); };

beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-23T12:00:00Z'));
    vi.stubGlobal('crypto', { randomUUID: () => '11111111-1111-4111-8111-111111111111' });
    notify = vi.fn(); fetchMock = vi.fn(async () => listing()); vi.stubGlobal('fetch', fetchMock);
    Object.defineProperty(HTMLDialogElement.prototype, 'showModal', { configurable: true, value() { this.setAttribute('open', ''); } });
    Object.defineProperty(HTMLDialogElement.prototype, 'close', { configurable: true, value() { this.removeAttribute('open'); } });
    csrf = document.createElement('meta'); csrf.name = 'csrf-token'; csrf.content = 'fixture-csrf'; document.head.append(csrf);
});
afterEach(() => { app?.unmount(); host?.remove(); csrf?.remove(); app = null;
    if (nativeShow) Object.defineProperty(HTMLDialogElement.prototype, 'showModal', nativeShow); else delete HTMLDialogElement.prototype.showModal;
    if (nativeClose) Object.defineProperty(HTMLDialogElement.prototype, 'close', nativeClose); else delete HTMLDialogElement.prototype.close;
    vi.unstubAllGlobals(); vi.useRealTimers(); });

it('loads only the supplied community inventory with same-origin credentials', async () => {
    mount(); await settle();
    expect(fetchMock).toHaveBeenCalledWith(props.url + '?page=1', expect.objectContaining({ credentials: 'same-origin' }));
    expect(fetchMock).toHaveBeenCalledTimes(1);
});
it('shows Discord identity and requested team', async () => {
    mount(); await settle();
    expect(host.querySelector('[data-prospect="1"]').textContent).toContain('Discord Candidate');
    expect(host.querySelector('[data-prospect="1"]').textContent).toContain('Anaheim Ducks');
});
it('renders a compact avatar only when one is available', async () => {
    fetchMock.mockResolvedValue(listing([row({ avatar: '/avatar.png' }), row({ id: 2 })]));
    mount(); await settle();
    expect(host.querySelectorAll('img')).toHaveLength(1);
    expect(host.querySelector('img').getAttribute('alt')).toBe('');
});
it('shows an explicit empty inventory', async () => {
    fetchMock.mockResolvedValue(listing([])); mount(); await settle();
    expect(host.textContent).toContain('No matching requests yet.');
});
it('retains loading state while an inventory request is pending', async () => {
    let resolve;
    fetchMock.mockImplementation(() => new Promise(done => { resolve = done; }));
    mount(); await settle();
    expect(host.querySelector('section').getAttribute('aria-busy')).toBe('true');
    expect(host.querySelector('[role="status"]').textContent).toContain('Loading');
    resolve(listing()); await settle();
    expect(host.querySelector('section').getAttribute('aria-busy')).toBe('false');
});
it('offers retry after a failed inventory request', async () => {
    fetchMock.mockResolvedValueOnce(response({ message: 'Not available' }, false)).mockResolvedValueOnce(listing());
    mount(); await settle(); expect(host.querySelector('[role="alert"]').textContent).toContain('Not available');
    button('Retry').click(); await settle(); expect(host.querySelector('[data-prospect="1"]')).not.toBeNull();
});
it('applies commissioner status filters and restarts from the first page', async () => {
    mount(); await settle(); await filter('waitlisted');
    expect(fetchMock.mock.calls.at(-1)[0]).toBe(props.url + '?page=1&status=waitlisted');
});
it('shows withdrawn requests distinctly when selected', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(listing([row({ left_at: '2026-12-23T13:00:00Z' })]));
    await filter('left'); expect(host.textContent).toContain('Left waitlist');
    expect(fetchMock.mock.calls.at(-1)[0]).toContain('status=left');
});
it('requests the next page without losing the active filter', async () => {
    fetchMock.mockResolvedValue(listing([row()], { last_page: 2, total: 26 })); mount(); await settle();
    await filter('contacted'); button('Next').click(); await settle();
    expect(fetchMock.mock.calls.at(-1)[0]).toBe(props.url + '?page=2&status=contacted');
});
it('disables previous on the first page', async () => {
    fetchMock.mockResolvedValue(listing([row()], { last_page: 2, total: 26 })); mount(); await settle();
    expect(button('Previous').disabled).toBe(true);
});
it('keeps existing candidates visible when a refresh fails', async () => {
    mount(); await settle(); fetchMock.mockRejectedValue(new Error('Connection unavailable'));
    button('Refresh').click(); await settle();
    expect(host.querySelector('[data-prospect="1"]')).not.toBeNull();
    expect(host.querySelector('[role="alert"]').textContent).toContain('Connection unavailable');
});
it('saves only status and private notes to the row-specific endpoint', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(response({ saved: true }));
    const notes = host.querySelector('textarea'); notes.value = 'Contacted today'; notes.dispatchEvent(new Event('input', { bubbles: true }));
    button('Save').click(); await settle();
    const [url, options] = fetchMock.mock.calls.at(-1);
    expect(url).toBe(row().update_url); expect(options.method).toBe('PUT');
    expect(JSON.parse(options.body)).toEqual({ status: 'requested', notes: 'Contacted today' });
});
it('uses CSRF protection for commissioner tracking writes', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(response({ saved: true })); button('Save').click(); await settle();
    expect(fetchMock.mock.calls.at(-1)[1].headers['X-CSRF-TOKEN']).toBe('fixture-csrf');
});
it('reuses the shell toast after a successful save', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(response({ saved: true })); button('Save').click(); await settle();
    expect(notify).toHaveBeenCalledWith({ type: 'success', message: 'Candidate updated.' });
});
it('shows row validation errors without announcing success', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(response({ message: 'Notes are too long' }, false));
    button('Save').click(); await settle();
    expect(host.querySelector('[data-prospect="1"] [role="alert"]').textContent).toBe('Notes are too long');
    expect(notify).not.toHaveBeenCalled();
});
it('prevents duplicate saves while one row is saving', async () => {
    mount(); await settle(); fetchMock.mockImplementation(() => new Promise(() => {}));
    button('Save').click(); button('Save').click(); await settle();
    expect(fetchMock).toHaveBeenCalledTimes(2); expect(button('Saving…').disabled).toBe(true);
});
it('aborts unfinished requests when the inventory unmounts', async () => {
    fetchMock.mockImplementation(() => new Promise(() => {})); mount(); await settle();
    const signal = fetchMock.mock.calls[0][1].signal; app.unmount(); app = null;
    expect(signal.aborted).toBe(true);
});
it('ignores a stale list response after changing status filters', async () => {
    let resolve;
    fetchMock.mockImplementationOnce(() => new Promise(done => { resolve = done; })).mockResolvedValue(listing([row({ id: 2, name: 'Current candidate' })]));
    mount(); await settle(); await filter('closed');
    resolve(listing([row({ name: 'Obsolete candidate' })])); await settle();
    expect(host.textContent).toContain('Current candidate'); expect(host.textContent).not.toContain('Obsolete candidate');
});
it('loads a new community without retaining previous candidates', async () => {
    mount(); await settle(); fetchMock.mockResolvedValue(listing([])); props.url = '/community/1/league/3/interests'; await settle();
    expect(fetchMock.mock.calls.at(-1)[0]).toBe(props.url + '?page=1');
    expect(host.querySelector('[data-prospect="1"]')).toBeNull();
});
it('does not save when the commissioner merely edits a draft note or status', async () => {
    mount(); await settle();
    const notes = host.querySelector('textarea'); notes.value = 'Unsaved'; notes.dispatchEvent(new Event('input', { bubbles: true }));
    const select = host.querySelector('[aria-label="Status for Discord Candidate"]'); select.value = 'closed'; select.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    expect(fetchMock).toHaveBeenCalledTimes(1);
});


it('sorts the community waitlist by the selected field and direction', async () => {
    mount(); await settle();
    const sort = host.querySelector('[aria-label="Sort waitlist"]'); sort.value = 'display_name'; sort.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    expect(fetchMock.mock.calls.at(-1)[0]).toContain('sort=display_name');
    host.querySelector('[aria-label="Reverse waitlist order"]').click(); await settle();
    expect(fetchMock.mock.calls.at(-1)[0]).toContain('direction=asc');
});
it('opens a separate confirmed waitlist removal without selecting a Discord kick', async () => {
    mount(); await settle(); button('Remove from Waitlist').click(); await settle();
    expect(host.querySelector('dialog[aria-label="Waitlist membership"]').textContent).toContain('server membership remain unchanged');
    expect(fetchMock).toHaveBeenCalledTimes(1);
});
it('requires a chosen server and typed confirmation for Discord removal', async () => {
    fetchMock.mockResolvedValue(response({ data: [row()], current_page: 1, last_page: 1, total: 1, servers: [{ id: 4, name: 'Guild' }] }));
    mount(); await settle(); button('Remove from Discord…').click(); await settle();
    const dialog = host.querySelector('dialog[aria-label="Remove from Discord server"]');
    expect(dialog.querySelector('[aria-label="Action Discord server"]')).not.toBeNull();
    expect(dialog.querySelector('input').getAttribute('pattern')).toBe('REMOVE');
    expect(dialog.textContent).toContain('even if they manage a team');
});
it('keeps messaging unavailable when no community Discord server is connected', async () => {
    mount(); await settle(); expect(button('Message').disabled).toBe(true);
});
it('does not send a DM merely by opening its compose dialog', async () => {
    fetchMock.mockResolvedValue(response({ data: [row()], current_page: 1, last_page: 1, total: 1, servers: [{ id: 4, name: 'Guild' }] }));
    mount(); await settle(); button('Message').click(); await settle();
    expect(host.querySelector('dialog[aria-label="Message candidate"]')).not.toBeNull();
    expect(fetchMock).toHaveBeenCalledTimes(1);
});
