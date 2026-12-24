// features/assign-fantrax-role.js
const axios = require("axios");

const TEAL = "#1b4885";
const ROLE_NAME = "Fantrax";

function getApiBase() {
    return (
        process.env.API_BASE_URL ||
        process.env.DIQ_API_BASE_URL ||
        process.env.APP_URL ||
        ""
    );
}

/** Rate-limited runner (ops per second). */
function makeLimiter(opsPerSec = 10) {
    const q = [];
    let ticking = false;
    return (fn) =>
        new Promise((resolve, reject) => {
            q.push({
                fn,
                resolve,
                reject,
            });
            if (!ticking) {
                ticking = true;
                const iv = setInterval(async () => {
                    const job = q.shift();
                    if (!job) {
                        clearInterval(iv);
                        ticking = false;
                        return;
                    }
                    try {
                        resolve(await job.fn());
                    } catch (e) {
                        reject(e);
                    }
                }, Math.ceil(1000 / opsPerSec));
            }
        });
}

/** Ensure the "Fantrax" role exists in a guild (creates if missing). */
async function ensureRole(guild) {
    const existing = guild.roles.cache.find((r) => r.name === ROLE_NAME);
    if (existing) return existing;
    console.log(
        `ℹ️ Creating role "${ROLE_NAME}" in ${guild.name} (${guild.id})`
    );
    return guild.roles.create({
        name: ROLE_NAME,
        color: TEAL,
        reason: "DIQ: ensure Fantrax role exists",
    });
}

/** Fetch all members for a guild. */
async function fetchAllMembers(guild) {
    try {
        const coll = await guild.members.fetch(); // requires GUILD_MEMBERS intent
        return coll;
    } catch (e) {
        console.warn(
            `⚠️ Could not fetch members for guild ${guild.id}: ${e?.message}`
        );
        return guild.members.cache;
    }
}

/** Ask Laravel which Discord IDs are Fantrax-connected. */
async function fetchConnectedIds(discordIds) {
    const API_BASE = getApiBase();
    if (!API_BASE) throw new Error("Missing API_BASE_URL/APP_URL");

    const url = new URL("/api/diq/is-fantrax", API_BASE).toString();
    console.log(`🌐 POST ${url} (ids: ${discordIds.size})`);
    const resp = await axios.post(
        url,
        {
            discord_user_ids: Array.from(discordIds),
        },
        {
            timeout: 20000,
            headers: {
                "User-Agent": "diq-bot",
                "Content-Type": "application/json",
            },
            validateStatus: (s) => s >= 200 && s < 500,
        }
    );

    console.log(`🌐 is-fantrax status: ${resp.status}`);
    if (resp.status !== 200) {
        console.log(
            "🌐 is-fantrax body:",
            typeof resp.data === "object"
                ? JSON.stringify(resp.data)
                : String(resp.data)
        );
        return new Set();
    }

    const list = Array.isArray(resp.data?.connected_ids)
        ? resp.data.connected_ids
        : [];
    const set = new Set(list.map(String));
    console.log(`🌐 is-fantrax connected_ids count: ${set.size}`);
    if (set.size) {
        const sample = [...set].slice(0, 5).join(", ");
        console.log(
            `🌐 sample connected_ids: [${sample}${set.size > 5 ? ", …" : ""}]`
        );
    }
    return set;
}

async function assignFantraxRoleForUser(client, discordId, shouldHaveRole, allowed = async () => true, changeRole = (member, role, action, reason) => member.roles[action](role, reason)) {
    const limiter = makeLimiter(5); // reuse your limiter helper
    const guildsMeta = await client.guilds.fetch();

    for (const [, meta] of guildsMeta) {
        if (!await allowed(meta.id, 'roles')) continue;
        let guild;
        try {
            guild = await client.guilds.fetch(meta.id);
        } catch {
            continue;
        }

        // Ensure the role exists in this guild
        let role;
        try {
            role = await ensureRole(guild);
        } catch {
            continue;
        }

        // Fetch the member; skip if not in this guild
        let member;
        try {
            member = await guild.members.fetch(discordId);
        } catch {
            continue;
        }

        const has = member.roles.cache.has(role.id);
        if (shouldHaveRole && !has) {
            await limiter(async () => { if (await allowed(guild.id, 'roles')) await changeRole(member, role, "add", "DIQ Fantrax link"); });
        } else if (!shouldHaveRole && has) {
            await limiter(async () => { if (await allowed(guild.id, 'roles')) await changeRole(member, role, "remove", "DIQ Fantrax unlink"); });
        }
    }
}

/** Assign/remove the Fantrax role per user per guild, based on Laravel's isFantrax(). */
async function assignFantraxRole(client, allowed = async () => true, changeRole = (member, role, action, reason) => member.roles[action](role, reason)) {
    const limiter = makeLimiter(10);

    // Collect all members from all guilds
    const guildsMeta = await client.guilds.fetch();
    const guilds = [];
    const allMemberIds = new Set();

    console.log(`🤝 Bot in ${guildsMeta.size} guild(s). Collecting members…`);
    for (const [, meta] of guildsMeta) {
        if (!await allowed(meta.id, 'roles')) continue;
        try {
            const guild = await client.guilds.fetch(meta.id);
            guilds.push(guild);
            const members = await fetchAllMembers(guild);
            members.forEach((m) => allMemberIds.add(String(m.id)));
            console.log(
                `📋 ${guild.name} (${guild.id}) → guild.memberCount=${
                    guild.memberCount ?? "n/a"
                }, fetched=${members.size}`
            );
        } catch (e) {
            console.warn(`⚠️ Skipping guild ${meta.id}: ${e?.message}`);
        }
    }

    console.log(`📦 Unique member IDs across all guilds: ${allMemberIds.size}`);
    if (allMemberIds.size === 0) {
        console.log("ℹ️ No members found across guilds.");
        return;
    }

    // Query Laravel once
    const connected = await fetchConnectedIds(allMemberIds);

    // Per guild: ensure role exists, then add/remove per member
    for (const guild of guilds) {
        if (!await allowed(guild.id, 'roles')) continue;
        let role;
        try {
            role = await ensureRole(guild);
        } catch (e) {
            console.warn(
                `⚠️ Could not ensure role in guild ${guild.id}: ${e?.message}`
            );
            continue;
        }

        const members = await fetchAllMembers(guild);

        const currentHolders = new Set(
            members
                .filter((m) => m.roles.cache.has(role.id))
                .map((m) => String(m.id))
        );

        const guildMemberIds = new Set(members.map((m) => String(m.id)));
        const desired = new Set(
            [...connected].filter((id) => guildMemberIds.has(id))
        );

        const toAdd = [...desired].filter((id) => !currentHolders.has(id));
        const toRemove = [...currentHolders].filter((id) => !desired.has(id));

        console.log(
            `🔧 ${guild.name} (${guild.id}) — members=${members.size}, desired=${desired.size}, holders=${currentHolders.size}, add=${toAdd.length}, remove=${toRemove.length}`
        );

        for (const id of toAdd) {
            const member = members.get(id);
            if (!member) continue;
            await limiter(async () => {
                if (!await allowed(guild.id, 'roles')) return;
                return changeRole(member, role, "add", "DIQ Fantrax sync (add)")
                    .catch((e) =>
                        console.warn(
                            `⚠️ add failed ${guild.id}/${id}: ${e?.message}`
                        )
                    );
            });
        }

        for (const id of toRemove) {
            const member = members.get(id);
            if (!member) continue;
            await limiter(async () => {
                if (!await allowed(guild.id, 'roles')) return;
                return changeRole(member, role, "remove", "DIQ Fantrax sync (remove)")
                    .catch((e) =>
                        console.warn(
                            `⚠️ remove failed ${guild.id}/${id}: ${e?.message}`
                        )
                    );
            });
        }
    }

    console.log("✅ Fantrax role sync complete.");
}

module.exports = {
    assignFantraxRole,
    assignFantraxRoleForUser,
};
