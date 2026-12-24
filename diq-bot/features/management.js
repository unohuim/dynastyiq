// One runtime instance, injectable HTTP/clock for tests; importing this module never starts a bot.
function createManagement(options = {}) {
    const http = options.http || require('axios');
    const env = options.env || process.env;
    const now = options.now || Date.now;
    const uuid = options.uuid || require('crypto').randomUUID;
    const origin = (options.origin || env.API_BASE_URL || env.DIQ_API_BASE_URL || env.APP_URL || env.DIQ_SIGNIN_URL || 'https://dynastyiq.com').replace(/\/+$/, '');
    const secret = options.secret ?? env.DIQ_BOT_API_SECRET ?? env.DISCORD_WEBHOOK_SECRET;
    const pending = [];
    let dropped = 0, flushing = false, timer;
    const headers = { 'X-DIQ-Bot-Secret': secret || '', Accept: 'application/json' };
    const redact = text => {
        let result = String(text ?? '');
        for (const value of [secret, env.DISCORD_BOT_TOKEN, env.DISCORD_CLIENT_SECRET]) {
            if (value) result = result.split(value).join('[redacted]');
        }
        return result.replace(/https:\/\/(?:discord(?:app)?\.com)\/api\/webhooks\/\S+/gi, '[redacted webhook]')
            .replace(/\b(?:Bearer|Bot)\s+[^\s]+/gi, '[redacted authorization]')
            .replace(/\b(api[_-]?key|secret(?:[_-]?id)?|token|password)\s*[=:]\s*[^\s&,]+/gi, '$1=[redacted]').slice(0, 12000);
    };
    async function request(method, path, data) {
        if (!secret) throw new Error('Bot management bridge is not configured.');
        const response = await http.request({ method, url: origin + '/api/discord/bot/' + path,
            headers, timeout: path === 'exchanges' || method === 'GET' ? 900 : 3000, maxRedirects: 0,
            ...(method === 'GET' ? { params: data } : { data }) });
        return response.data;
    }
    async function allowed(guildId, feature = 'commands') {
        if (!guildId) return true;
        try { return (await request('GET', 'policy', { guild_id: guildId, feature })).allowed === true; }
        catch { return false; }
    }
    async function record(event) {
        const safe = { ...event, content: redact(event.content), actor_name: redact(event.actor_name).slice(0, 128) };
        try { await request('POST', 'exchanges', safe); return true; }
        catch {
            if (pending.length < 500) pending.push(safe); else dropped++;
            return false;
        }
    }
    async function flush() {
        if (flushing) return;
        flushing = true;
        try {
            for (let count = 0; count < 25 && pending.length; count++) {
                try { await request('POST', 'exchanges', pending[0]); pending.shift(); }
                catch { break; }
            }
        } finally { flushing = false; }
    }
    const text = payload => {
        if (typeof payload === 'string') return payload;
        return [payload?.content, ...(payload?.embeds || []).map(embed => {
            const item = typeof embed.toJSON === 'function' ? embed.toJSON() : embed;
            return [item.title, item.description, ...(item.fields || []).map(field => field.name + ': ' + field.value), item.footer?.text].filter(Boolean).join('\n');
        }), ...(payload?.files || []).map(() => '[attachment]')].filter(Boolean).join('\n');
    };
    function commandText(interaction) {
        if (interaction.isModalSubmit?.()) return '[form submission: field values redacted]';
        const flatten = entries => (entries || []).map(entry => {
            if (entry.options) return entry.name + ' ' + flatten(entry.options);
            return entry.name + '=' + (/secret|token|password|api.?key/i.test(entry.name) ? '[redacted]' : String(entry.value ?? ''));
        }).join(' ');
        return interaction.commandName ? '/' + interaction.commandName + ' ' + flatten(interaction.options?.data) : '[button interaction]';
    }
    async function interaction(raw, handler) {
        if (!raw.isChatInputCommand?.() && !raw.isUserContextMenuCommand?.() && !raw.isButton?.() && !raw.isModalSubmit?.()) return handler(raw);
        const started = now();
        const base = { guild_id: raw.guildId || null, channel_id: raw.channelId || null,
            actor_id: raw.user?.id || null, actor_name: raw.user?.globalName || raw.user?.username || null,
            command: raw.commandName || null, source: 'discord_interaction' };
        const permitted = await allowed(raw.guildId);
        const stored = await record({ ...base, event_id: 'interaction:' + raw.id, kind: 'command', direction: 'in',
            status: permitted ? 'received' : 'paused', content: commandText(raw) });
        let sequence = 0;
        const observed = new Proxy(raw, { get(target, key) {
            const value = target[key];
            if (typeof value !== 'function') return value;
            if (!['reply', 'editReply', 'followUp'].includes(key)) return value.bind(target);
            return async (...args) => {
                const eventId = 'interaction:' + raw.id + ':' + key + ':' + (++sequence);
                try {
                    const result = await value.apply(target, args);
                    await record({ ...base, event_id: eventId, kind: 'reply', direction: 'out', status: 'sent', content: text(args[0]), duration_ms: Math.max(0, now() - started) });
                    return result;
                } catch (error) {
                    await record({ ...base, event_id: eventId, kind: 'reply', direction: 'out', status: 'failed', content: 'Discord did not confirm this reply.', duration_ms: Math.max(0, now() - started) });
                    throw error;
                }
            };
        } });
        if (!permitted || !stored) {
            await observed.reply({ content: permitted ? 'DIQ cannot record this request right now. Please try again shortly.' : 'DIQ is paused or unavailable for this server.', flags: 64 });
            return true;
        }
        try { return await handler(observed); }
        catch {
            await record({ ...base, event_id: 'interaction:' + raw.id + ':failure', kind: 'command', direction: 'system', status: 'failed', content: 'The command did not finish.', duration_ms: Math.max(0, now() - started) });
            try {
                await (raw.deferred || raw.replied ? observed.editReply('DIQ could not complete this request.') : observed.reply({ content: 'DIQ could not complete this request.', flags: 64 }));
            } catch { /* Failure has already been recorded; do not replay the action. */ }
            return true;
        }
    }
    async function message(message, botId) {
        const own = message.author?.id === botId;
        const directed = !message.guildId || message.mentions?.users?.has(botId);
        if (!own && !directed) return false;
        // Interaction replies are captured above, including ephemeral replies; avoid counting them twice.
        if (message.interactionMetadata || message.interaction) return false;
        return record({ event_id: 'message:' + message.id, guild_id: message.guildId || null, channel_id: message.channelId,
            actor_id: message.author?.id || null, actor_name: message.author?.globalName || message.author?.username,
            kind: 'message', direction: own ? 'out' : 'in', status: own ? 'sent' : 'received', source: 'discord_message',
            content: text({ content: message.content, embeds: message.embeds, files: [...(message.attachments?.values?.() || [])] }) || '[message content unavailable]' });
    }
    async function send(member, content, guildId, source = 'welcome') {
        if (!await allowed(guildId, source)) return null;
        const result = await member.send(content);
        // Gateway MessageCreate captures the actual sent message. No second transcript copy here.
        return result;
    }
    async function role(member, role, action, reason) {
        if (!['add', 'remove'].includes(action) || !await allowed(member.guild.id, 'roles')) return null;
        const event = { event_id: 'role:' + uuid(), guild_id: member.guild.id,
            actor_id: member.id, actor_name: member.user?.username || null, kind: 'role', direction: 'system', source: 'fantrax_roles' };
        try {
            const result = await member.roles[action](role, reason);
            await record({ ...event, status: 'succeeded', content: action + ' Fantrax role confirmed.' });
            return result;
        } catch (error) {
            await record({ ...event, status: 'unknown', content: action + ' Fantrax role was not confirmed.' });
            throw error;
        }
    }
    let commands = [], commandsCheckedAt = null;
    async function heartbeat(client) {
        if (commandsCheckedAt === null || now() - commandsCheckedAt >= 60000) {
            try {
                commands = [...(await client.application.commands.fetch()).values()].map(command => command.name).slice(0, 100);
                commandsCheckedAt = now();
            } catch { /* Keep the last observed inventory; do not claim registration changed. */ }
        }
        const guilds = [...client.guilds.cache.values()].map(guild => ({ id: guild.id, name: guild.name,
            permissions: { manage_roles: guild.members.me?.permissions.has('ManageRoles') || false,
                send_messages: guild.members.me?.permissions.has('SendMessages') || false,
                view_channel: guild.members.me?.permissions.has('ViewChannel') || false,
                kick_members: guild.members.me?.permissions.has('KickMembers') || false } }));
        try {
            for (let offset = 0; offset < Math.max(1, guilds.length); offset += 100) {
                await request('POST', 'heartbeat', { ready: client.isReady(), uptime_seconds: Math.floor((client.uptime || 0) / 1000),
                    latency_ms: Math.max(0, Math.round(client.ws.ping || 0)), bot_token_present: Boolean(env.DISCORD_BOT_TOKEN),
                    guilds: guilds.slice(offset, offset + 100), commands, pending_exchanges: pending.length, dropped_exchanges: dropped });
            }
            await flush();
        } catch { /* Stored heartbeat ages to Unknown; no secret-bearing Axios errors are logged. */ }
    }
    function start(client) {
        void heartbeat(client);
        timer = setInterval(() => { void heartbeat(client); }, 30000);
        timer.unref?.();
        return () => clearInterval(timer);
    }
    return { allowed, record, flush, interaction, message, send, role, start, heartbeat, redact, text,
        pendingCount: () => pending.length, droppedCount: () => dropped };
}

module.exports = { createManagement };
