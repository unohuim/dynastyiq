const { requestId } = require('./recruiting');

// Only this catalogue's recorded remote IDs may be deleted or updated.
function createAutomations(dependencies = {}) {
    let commands = new Map(), timer, syncing = false;
    const http = dependencies.http || require('axios');
    const origin = (dependencies.origin || process.env.DIQ_SIGNIN_URL || 'https://dynastyiq.com').replace(/\/+$/, '');
    const secret = dependencies.secret ?? process.env.DIQ_BOT_API_SECRET ?? process.env.DISCORD_WEBHOOK_SECRET;
    const token = dependencies.token ?? process.env.DISCORD_BOT_TOKEN;
    const clientId = dependencies.clientId ?? process.env.CLIENT_ID ?? process.env.DISCORD_CLIENT_ID;
    const headers = { 'X-DIQ-Bot-Secret': secret, Accept: 'application/json' };
    const options = { headers, timeout: 10000, maxRedirects: 0 };
    const base = `${origin}/api/discord/automations`;
    const applicationPath = `/applications/${clientId}/commands`;

    async function sync() {
        if (!secret || !token || !clientId || syncing) return;
        syncing = true;
        try {
            const manifest = (await http.get(base, options)).data.commands;
            const rest = dependencies.rest || new (require('discord.js').REST)({ version: '10' }).setToken(token);
            const registered = await rest.get(applicationPath);
            const next = new Map();
            for (const item of manifest) {
                let owned = item.registered_id;
                try {
                    const remote = registered.find(command => command.name === item.name);
                    if (!item.active) {
                        if (item.registered_id && registered.some(command => command.id === item.registered_id)) {
                            await rest.delete(`${applicationPath}/${item.registered_id}`);
                        }
                        if (item.registered_id) await http.post(`${base}/bindings/${item.id}/registration`, { registered_id: null }, options);
                        continue;
                    }
                    if (remote && remote.id !== item.registered_id) {
                        await http.post(`${base}/bindings/${item.id}/registration`, { registered_id: item.registered_id, error: 'collision' }, options);
                        continue;
                    }
                    next.set(item.name, item);
                    if (remote && remote.options?.[0]?.name === 'inputs' && remote.description === item.description) continue;
                    const saved = await rest.post(applicationPath, { body: { name: item.name, description: item.description,
                        integration_types: [0], contexts: [0], default_member_permissions: '0',
                        options: [{ type: 3, name: 'inputs', description: 'Configured input values as a JSON object', required: false }] } });
                    owned = saved.id;
                    await http.post(`${base}/bindings/${item.id}/registration`, { registered_id: saved.id }, options);
                } catch {
                    next.delete(item.name);
                    try { await http.post(`${base}/bindings/${item.id}/registration`, { registered_id: owned, error: 'registration_failed' }, options); } catch { /* Observation failure never starts a task. */ }
                }
            }
            commands = next;
        } catch {
            // Stale registration cannot bypass Laravel's live permission and enabled-state checks.
        } finally { syncing = false; }
    }

    async function handle(interaction) {
        if (!interaction.isChatInputCommand?.() || !commands.has(interaction.commandName)) return false;
        await interaction.deferReply({ flags: 64 });
        if (!interaction.guildId || !interaction.channelId) {
            await interaction.editReply('Use this task inside an allowed Discord server and channel.');
            return true;
        }
        try {
            const raw = interaction.options.getString('inputs') || '{}';
            if (raw.length > 4000) throw new Error('input');
            let inputs;
            try { inputs = JSON.parse(raw); } catch { throw new Error('input'); }
            if (!inputs || typeof inputs !== 'object' || Array.isArray(inputs)) throw new Error('input');
            const response = await http.post(`${base}/run`, { name: interaction.commandName, guild_id: interaction.guildId,
                channel_id: interaction.channelId, discord_user_id: interaction.user.id, inputs, request_id: requestId(interaction.id) }, options);
            await interaction.editReply(`DIQ execution #${response.data.id}: ${response.data.status.replaceAll('_', ' ')}. View its progress in Admin → DIQ → Commands.`);
        } catch (error) {
            await interaction.editReply(error.message === 'input' ? 'Inputs must be a JSON object of configured values.'
                : 'DIQ could not admit this task. Check its permissions, inputs and runner status in the control centre.');
        }
        return true;
    }

    function start() {
        if (timer || !secret || !token || !clientId) return;
        void sync();
        timer = setInterval(() => { void sync(); }, 60000);
        timer.unref?.();
    }
    function stop() { clearInterval(timer); timer = null; }
    return { sync, handle, start, stop };
}

module.exports = { createAutomations };
