import { createRequire } from 'node:module';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
const require = createRequire(import.meta.url);
const { createManagement } = require('../../../diq-bot/features/management.js');
let http, management, raw;
beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-24T12:00:00Z'));
    http = { request: vi.fn(async request => ({ data: request.method === 'GET' ? { allowed: true } : { accepted: true } })) };
    management = createManagement({ http, secret: 'fixture-secret', origin: 'https://diq.test', env: { DISCORD_BOT_TOKEN: 'fixture-token' }, now: () => 1000 });
    raw = { id: '123456789012345678', guildId: '234567890123456789', channelId: '345678901234567890',
        user: { id: '456789012345678901', username: 'Candidate' }, commandName: 'waitlist', options: { data: [] },
        isChatInputCommand: () => true, isModalSubmit: () => false,
        reply: vi.fn(async () => ({})), editReply: vi.fn(async () => ({})), followUp: vi.fn(async () => ({})) };
});
afterEach(() => { vi.clearAllTimers(); vi.useRealTimers(); });

it('does not perform network or bot startup when constructing an observer', () => { expect(http.request).not.toHaveBeenCalled(); });
it('authenticates policy checks with only the internal bridge header', async () => {
    expect(await management.allowed(raw.guildId, 'roles')).toBe(true);
    expect(http.request).toHaveBeenCalledWith(expect.objectContaining({ method: 'GET', url: 'https://diq.test/api/discord/bot/policy', headers: expect.objectContaining({ 'X-DIQ-Bot-Secret': 'fixture-secret' }), params: { guild_id: raw.guildId, feature: 'roles' }, maxRedirects: 0 }));
});
it('does not invent guild scope for a DM', async () => { expect(await management.allowed(null)).toBe(true); expect(http.request).not.toHaveBeenCalled(); });
it('fails policy closed when the bridge is unavailable', async () => { http.request.mockRejectedValue(new Error('offline')); expect(await management.allowed(raw.guildId)).toBe(false); });
it('fails policy closed without a configured bridge secret', async () => { const observer = createManagement({ http, secret: '', env: {} }); expect(await observer.allowed(raw.guildId)).toBe(false); expect(http.request).not.toHaveBeenCalled(); });
it('redacts both shared secret and bot token', () => { expect(management.redact('fixture-secret fixture-token')).toBe('[redacted] [redacted]'); });
it('redacts webhook URLs and labelled credentials', () => { const value = management.redact('token=hello https://discord.com/api/webhooks/123/private'); expect(value).not.toContain('hello'); expect(value).not.toContain('/123/private'); });
it('sends only redacted exchange content', async () => { await management.record({ event_id: 'one', content: 'fixture-token', actor_name: 'fixture-secret' }); expect(http.request.mock.calls[0][0].data).toMatchObject({ content: '[redacted]', actor_name: '[redacted]' }); });
it('retains failed observations in a bounded retry buffer', async () => { http.request.mockRejectedValue(new Error('offline')); expect(await management.record({ event_id: 'one', content: 'hello' })).toBe(false); expect(management.pendingCount()).toBe(1); });
it('flushes only observations rather than replaying their Discord actions', async () => { http.request.mockRejectedValueOnce(new Error('offline')); await management.record({ event_id: 'one', content: 'hello' }); await management.flush(); expect(management.pendingCount()).toBe(0); expect(http.request.mock.calls.every(([request]) => request.url.endsWith('/exchanges'))).toBe(true); });
it('bounds retained messages and reports dropped observations', async () => { http.request.mockRejectedValue(new Error('offline')); for (let i = 0; i < 501; i++) await management.record({ event_id: String(i), content: 'hello' }); expect(management.pendingCount()).toBe(500); expect(management.droppedCount()).toBe(1); });
it('ignores unrelated server chat', async () => { expect(await management.message({ guildId: raw.guildId, author: { id: raw.user.id }, mentions: { users: { has: () => false } } }, 'bot')).toBe(false); expect(http.request).not.toHaveBeenCalled(); });
it('captures direct mentions addressed to DIQ', async () => { await management.message({ id: 'one', guildId: raw.guildId, channelId: raw.channelId, author: raw.user, mentions: { users: { has: () => true } }, content: 'Hello DIQ' }, 'bot'); expect(http.request.mock.calls[0][0].data).toMatchObject({ direction: 'in', content: 'Hello DIQ' }); });
it('captures incoming DMs without assigning an arbitrary server', async () => { await management.message({ id: 'one', channelId: raw.channelId, author: raw.user, content: 'hello' }, 'bot'); expect(http.request.mock.calls[0][0].data.guild_id).toBeNull(); });
it('captures outgoing bot content and embed words', async () => { await management.message({ id: 'one', guildId: raw.guildId, channelId: raw.channelId, author: { id: 'bot' }, content: 'Report', embeds: [{ title: 'Goals', description: 'Player one' }] }, 'bot'); expect(http.request.mock.calls[0][0].data).toMatchObject({ direction: 'out', content: 'Report\nGoals\nPlayer one' }); });
it('does not duplicate interaction replies observed through Gateway', async () => { expect(await management.message({ author: { id: 'bot' }, interactionMetadata: {} }, 'bot')).toBe(false); expect(http.request).not.toHaveBeenCalled(); });
it('links incoming commands and outgoing replies to their channel and actor', async () => { await management.interaction(raw, async observed => observed.reply('Joined')); const data = http.request.mock.calls.filter(([r]) => r.url.endsWith('/exchanges')).map(([r]) => r.data); expect(data).toHaveLength(2); expect(data[0]).toMatchObject({ channel_id: raw.channelId, actor_id: raw.user.id, direction: 'in' }); expect(data[1]).toMatchObject({ channel_id: raw.channelId, actor_id: raw.user.id, direction: 'out', content: 'Joined', status: 'sent' }); });
it('does not read secret modal input values when recording an exchange', async () => { raw.isChatInputCommand = () => false; raw.isModalSubmit = () => true; raw.fields = { getTextInputValue: vi.fn(() => 'do-not-read') }; await management.interaction(raw, async () => {}); expect(raw.fields.getTextInputValue).not.toHaveBeenCalled(); expect(JSON.stringify(http.request.mock.calls)).not.toContain('do-not-read'); });
it('redacts named command secret parameters before sending telemetry', async () => { raw.options.data = [{ name: 'secret_id', value: 'private-user-secret' }]; await management.interaction(raw, async () => {}); expect(JSON.stringify(http.request.mock.calls)).not.toContain('private-user-secret'); });
it('does not execute a command when its connection is paused', async () => { http.request.mockImplementation(async r => ({ data: r.method === 'GET' ? { allowed: false } : {} })); const handler = vi.fn(); await management.interaction(raw, handler); expect(handler).not.toHaveBeenCalled(); expect(raw.reply).toHaveBeenCalledWith(expect.objectContaining({ flags: 64, content: expect.stringContaining('paused') })); });
it('does not execute a command when the incoming request cannot be recorded', async () => { http.request.mockImplementation(async r => { if (r.method === 'GET') return { data: { allowed: true } }; throw new Error('offline'); }); const handler = vi.fn(); await management.interaction(raw, handler); expect(handler).not.toHaveBeenCalled(); expect(raw.reply.mock.calls[0][0].content).toContain('cannot record'); });
it('records ephemeral replies through the interaction path', async () => { await management.interaction(raw, async observed => observed.reply({ content: 'Private response', flags: 64 })); expect(http.request.mock.calls.at(-1)[0].data.content).toBe('Private response'); });
it('records failed replies without exporting provider error payloads', async () => { raw.reply.mockRejectedValueOnce(new Error('fixture-token')); await management.interaction(raw, async observed => observed.reply('Hello')); expect(JSON.stringify(http.request.mock.calls)).not.toContain('fixture-token'); expect(http.request.mock.calls.some(([r]) => r.data?.status === 'failed')).toBe(true); });
it('responds safely when a handler fails', async () => { await management.interaction(raw, async () => { throw new Error('private stack'); }); expect(JSON.stringify(http.request.mock.calls)).not.toContain('private stack'); expect(raw.reply).toHaveBeenCalledWith(expect.objectContaining({ content: 'DIQ could not complete this request.' })); });
it('does not send welcome messages after the server is paused', async () => { http.request.mockResolvedValue({ data: { allowed: false } }); const member = { send: vi.fn() }; expect(await management.send(member, 'Welcome', raw.guildId)).toBeNull(); expect(member.send).not.toHaveBeenCalled(); });
it('sends the original welcome content only after policy approval', async () => { const member = { send: vi.fn(async () => ({ id: 'one' })) }; await management.send(member, 'Welcome', raw.guildId); expect(member.send).toHaveBeenCalledWith('Welcome'); });
it('reports heartbeat health and never includes environment values', async () => { const client = { guilds: { cache: new Map() }, isReady: () => true, uptime: 61000, ws: { ping: 12 } }; await management.heartbeat(client); const data = http.request.mock.calls[0][0].data; expect(data).toMatchObject({ ready: true, uptime_seconds: 61, bot_token_present: true, guilds: [], pending_exchanges: 0 }); expect(JSON.stringify(data)).not.toContain('fixture-token'); });
it('splits large guild inventories into bounded heartbeat pages', async () => { const guilds = Array.from({ length: 101 }, (_, i) => [i, { id: String(123456789012345678n + BigInt(i)), name: 'Guild', members: {} }]); await management.heartbeat({ guilds: { cache: new Map(guilds) }, isReady: () => true, uptime: 0, ws: { ping: 0 } }); expect(http.request).toHaveBeenCalledTimes(2); expect(http.request.mock.calls[0][0].data.guilds).toHaveLength(100); expect(http.request.mock.calls[1][0].data.guilds).toHaveLength(1); });


it('keeps policy and transcript waits below the initial Discord reply deadline', async () => {
    await management.interaction(raw, async () => {});
    expect(http.request.mock.calls.slice(0, 2).map(([request]) => request.timeout)).toEqual([900, 900]);
});
it('records a confirmed automatic role change without exposing Discord exceptions', async () => {
    const member = { id: raw.user.id, guild: { id: raw.guildId }, user: raw.user, roles: { add: vi.fn(async () => 'confirmed') } };
    const observer = createManagement({ http, secret: 'fixture-secret', env: {}, uuid: () => 'role-fixture' });
    expect(await observer.role(member, {}, 'add', 'DIQ sync')).toBe('confirmed');
    expect(http.request.mock.calls.at(-1)[0].data).toMatchObject({ event_id: 'role:role-fixture', kind: 'role', status: 'succeeded' });
});
it('prevents automatic role changes when the server is paused', async () => {
    http.request.mockResolvedValue({ data: { allowed: false } });
    const member = { guild: { id: raw.guildId }, roles: { add: vi.fn() } };
    expect(await management.role(member, {}, 'add', 'sync')).toBeNull();
    expect(member.roles.add).not.toHaveBeenCalled();
});
it('refreshes the registered inventory after startup registration changes', async () => {
    const fetch = vi.fn(async () => new Map([['one', { name: 'waitlist' }]]));
    const observer = createManagement({ http, secret: 'fixture-secret', env: {}, now: () => Date.now() });
    const client = { application: { commands: { fetch } }, guilds: { cache: new Map() }, isReady: () => true, uptime: 0, ws: { ping: 0 } };
    await observer.heartbeat(client);
    fetch.mockResolvedValue(new Map([['two', { name: 'vacancy' }]]));
    vi.setSystemTime(new Date('2026-12-24T12:01:01Z'));
    await observer.heartbeat(client);
    expect(http.request.mock.calls.at(-1)[0].data.commands).toEqual(['vacancy']);
});
