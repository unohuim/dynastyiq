const crypto = require('crypto');
const EPHEMERAL = 64;

function commandJson() {
    return [
        { name: 'waitlist', description: 'Join or leave this community’s waitlist', integration_types: [0], contexts: [0] },
        { name: 'vacancy', description: 'DM me this community’s available teams', integration_types: [0], contexts: [0] },
    ];
}

// POST upserts preserve unrelated global commands and existing guild registrations.
async function register({ token, clientId }) {
    if (!token || !clientId) return;
    const { REST, Routes } = require('discord.js');
    const rest = new REST({ version: '10' }).setToken(token);
    for (const command of commandJson()) await rest.post(Routes.applicationCommands(clientId), { body: command });
}

function requestId(interactionId) {
    const hex = crypto.createHash('sha256').update(String(interactionId)).digest('hex');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-4${hex.slice(13, 16)}-a${hex.slice(17, 20)}-${hex.slice(20, 32)}`;
}

// Dependencies are injectable for deterministic tests; bot startup is never imported here.
async function handle(interaction, dependencies = {}) {
    if (!interaction.isChatInputCommand?.() || !['waitlist', 'vacancy'].includes(interaction.commandName)) return false;
    if (!interaction.guildId) {
        await interaction.reply({ content: 'Use this command inside your community server.', flags: EPHEMERAL });
        return true;
    }
    await interaction.deferReply({ flags: EPHEMERAL });
    const http = dependencies.http || require('axios');
    const origin = (dependencies.origin || process.env.DIQ_SIGNIN_URL || 'https://dynastyiq.com').replace(/\/+$/, '');
    const secret = dependencies.secret ?? process.env.DIQ_BOT_API_SECRET ?? process.env.DISCORD_WEBHOOK_SECRET;
    const sleep = dependencies.sleep || (ms => new Promise(resolve => setTimeout(resolve, ms)));
    if (!secret) {
        await interaction.editReply('The DIQ bot API credential is not configured.');
        return true;
    }
    const headers = { 'X-DIQ-Bot-Secret': secret, Accept: 'application/json' };
    const identity = { guild_id: interaction.guildId, discord_user_id: interaction.user.id };
    try {
        const admitted = await http.post(`${origin}/api/discord/recruiting`, {
            ...identity, command: interaction.commandName, request_id: requestId(interaction.id),
        }, { headers, timeout: 25000, maxRedirects: 0 });
        let action = admitted.data;
        for (let attempt = 0; ['queued', 'running'].includes(action.status) && attempt < 5; attempt++) {
            await sleep(1500);
            const response = await http.get(`${origin}/api/discord/recruiting/${action.id}`, { headers, params: identity, timeout: 10000, maxRedirects: 0 });
            action = response.data;
        }
        if (action.superseded) {
            await interaction.editReply('A newer waitlist request replaced this change.');
        } else if (action.status === 'succeeded' && action.role_not_in_server && interaction.commandName === 'waitlist') {
            await interaction.editReply('Your waitlist membership is saved. Roles are synchronized only in connected servers where you are still a member.');
        } else if (action.status === 'succeeded') {
            await interaction.editReply(interaction.commandName === 'vacancy'
                ? 'The available-team list was sent to your DMs.'
                : 'Your community waitlist membership and Waitlist role are updated.');
        } else if (['failed', 'unknown'].includes(action.status)) {
            await interaction.editReply(action.error || 'This action could not be confirmed. Check Discord before trying again.');
        } else {
            await interaction.editReply('Your request is queued in DIQ. It has not been confirmed yet.');
        }
    } catch (error) {
        await interaction.editReply(error.response?.data?.message || 'DIQ could not confirm this request. Please check with your commissioner.');
    }
    return true;
}

module.exports = { commandJson, register, handle, requestId };
