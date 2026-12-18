import { createCommunityMembersStore, createCommunityHub } from "./community-state";
export { createCommunityMembersStore } from "./community-state";
const defaultMeta = {
    current_page: 1,
    last_page: 1,
    per_page: 10,
    total: 0,
};

const emptyMemberForm = () => ({
    id: null,
    name: "",
    email: "",
    membership_tier_id: null,
    status: "active",
});

const emptyTierForm = () => ({
    id: null,
    name: "",
    amount_cents: null,
    currency: "USD",
    description: "",
    is_active: true,
});

let createLeagueHandlerRegistered = false;
let detachLeagueHandlerRegistered = false;
let refreshCommunityMembersHandlerRegistered = false;
let detachDiscordServerHandlerRegistered = false;
let discordBotInstallHandlerRegistered = false;
let pendingDiscordServerDetachButton = null;

function csrfToken() {
    return (
        document
            .querySelector('meta[name="csrf-token"]')
            ?.getAttribute("content") ?? ""
    );
}

function showToast(type, message) {
    if (window.toast?.[type]) {
        window.toast[type](message);
        return;
    }

    if (window.toast?.show) {
        window.toast.show(message, { type });
    }
}

function setDiscordBotInstalled(row) {
    row.querySelectorAll("[data-discord-bot-installed-badge]").forEach((node) => {
        node.classList.remove("hidden");
    });

    row.querySelectorAll("[data-discord-bot-install], [data-discord-bot-needs-badge]").forEach((node) => {
        node.classList.add("hidden");
    });
}

export async function refreshDiscordBotStatus(discordServerId) {
    const row = document.querySelector(`[data-discord-server-row="${discordServerId}"]`);
    const url = row?.dataset.discordBotStatusUrl || "";

    if (!row || !url) {
        return false;
    }

    try {
        const response = await fetch(url, {
            method: "GET",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok || data?.ok !== true) {
            showToast("error", data?.message || `Bot status check failed (${response.status})`);
            return false;
        }

        if (data?.installed === true) {
            setDiscordBotInstalled(row);
            showToast("success", "DIQ bot installed.");
            return true;
        }

        showToast("error", "DIQ bot install has not been detected yet.");
        return false;
    } catch (error) {
        console.error("[discordBotStatus] Network or JavaScript error:", error);
        showToast("error", "Could not check DIQ bot install status.");
        return false;
    }
}

function registerDiscordBotInstallHandler() {
    if (discordBotInstallHandlerRegistered) return;

    discordBotInstallHandlerRegistered = true;

    document.addEventListener("click", (event) => {
        const link = event.target.closest("[data-discord-bot-install]");

        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }

        event.preventDefault();

        window.open(
            link.href,
            `diq-discord-bot-install-${link.dataset.discordServerId || "server"}`,
            "popup,width=620,height=760"
        );
    });

    window.addEventListener("message", (event) => {
        if (event.origin !== window.location.origin) {
            return;
        }

        const data = event.data || {};
        if (data.type !== "diq:discord-bot-installed") {
            return;
        }

        const discordServerId = String(data.discordServerId || "");
        if (discordServerId === "") {
            return;
        }

        refreshDiscordBotStatus(discordServerId);
    });
}

const teamGradients = {
    ANA: "linear-gradient(to bottom, #FF6F00, #000000)",
    ARI: "linear-gradient(to bottom, #8C2633, #000000)",
    BOS: "linear-gradient(to bottom, #FFB81C, #000000)",
    BUF: "linear-gradient(to bottom, #002654, #FDBB2F)",
    CGY: "linear-gradient(to bottom, #C8102E, #F1BE48)",
    CAR: "linear-gradient(to bottom, #CC0000, #000000)",
    CHI: "linear-gradient(to bottom, #CF0A2C, #000000)",
    COL: "linear-gradient(to bottom, #6F263D, #236192)",
    CBJ: "linear-gradient(to bottom, #002654, #A6A6A6)",
    DAL: "linear-gradient(to bottom, #006847, #000000)",
    DET: "linear-gradient(to bottom, #CE1126, #FFFFFF)",
    EDM: "linear-gradient(to bottom, #FF4C00, #041E42)",
    FLA: "linear-gradient(to bottom, #041E42, #C8102E)",
    LAK: "linear-gradient(to bottom, #A2AAAD, #000000)",
    MIN: "linear-gradient(to bottom, #154734, #A6192E)",
    MTL: "linear-gradient(to bottom, #AF1E2D, #192168)",
    NSH: "linear-gradient(to bottom, #FFB81C, #041E42)",
    NJD: "linear-gradient(to bottom, #CE1126, #000000)",
    NYI: "linear-gradient(to bottom, #00539B, #F47D30)",
    NYR: "linear-gradient(to bottom, #0038A8, #CE1126)",
    OTT: "linear-gradient(to bottom, #E31837, #000000)",
    PHI: "linear-gradient(to bottom, #FA4616, #000000)",
    PIT: "linear-gradient(to bottom, #FFB81C, #000000)",
    SEA: "linear-gradient(to bottom, #001628, #99D9D9)",
    SJS: "linear-gradient(to bottom, #006D75, #000000)",
    STL: "linear-gradient(to bottom, #002F87, #FDB827)",
    TBL: "linear-gradient(to bottom, #002868, #00529B)",
    TOR: "linear-gradient(to bottom, #00205B, #003E7E)",
    UTA: "linear-gradient(to bottom, #6CACE4, #000000)",
    VAN: "linear-gradient(to bottom, #00205B, #00843D)",
    VGK: "linear-gradient(to bottom, #B4975A, #333F48)",
    WSH: "linear-gradient(to bottom, #C8102E, #041E42)",
    WPG: "linear-gradient(to bottom, #041E42, #7B303D)",
};

const fallbackTeamGradient = "linear-gradient(to bottom, #e5e7eb, #9ca3af)";
const communityTabs = new Set(["home", "members", "leagues", "connections"]);

export function initialCommunityTab(search = window.location.search) {
    const tab = new URLSearchParams(search).get("tab") || "";

    return communityTabs.has(tab) ? tab : "home";
}

function resolveCreateLeagueAction(form) {
    const dataAction = form.dataset?.action?.trim() || "";
    if (dataAction) return dataAction;

    return (form.getAttribute("action") || "").trim();
}

async function submitCreateLeagueForm(form) {
    const url = resolveCreateLeagueAction(form);

    if (!url || url === "#" || url === "/" || /\/communities(\?|$)/.test(url)) {
        console.warn("[createLeague] Missing or invalid action URL on form:", url);
        showToast("error", "Cannot submit: missing endpoint to create a league.");
        return;
    }

    const name = form.querySelector('[name="name"]')?.value.trim() || "";
    const discordId = form.querySelector('[name="discord_server_id"]')?.value || "";
    const platform = form.querySelector('[name="platform"]')?.value || "";
    const platformId =
        form.querySelector('[name="platform_league_id"]')?.value || "";
    const providerScopeType =
        form.querySelector('[name="provider_scope_type"]')?.value || "";
    const providerScopeKey =
        form.querySelector('[name="provider_scope_key"]')?.value || "";
    const providerScopeLabel =
        form.querySelector('[name="provider_scope_label"]')?.value || "";
    const providerScopeMode =
        form.querySelector('[name="provider_scope_mode"]')?.value || "single";
    const providerScopeRequired =
        form.querySelector('[name="provider_scope_required"]')?.value === "1";

    if (!name) {
        showToast("error", "Please enter a league name.");
        return;
    }

    if (platform && !platformId) {
        showToast("error", "Please select or enter a Fantrax league ID.");
        return;
    }

    if (platform && providerScopeRequired && !providerScopeKey) {
        showToast("error", "Please choose a Fantrax scope.");
        return;
    }

    const button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;

    const payload = {
        name,
        ...(discordId ? { discord_server_id: discordId } : {}),
        ...(platform ? { platform, platform_league_id: platformId } : {}),
        ...(providerScopeMode ? { provider_scope_mode: providerScopeMode } : {}),
        ...(providerScopeType ? { provider_scope_type: providerScopeType } : {}),
        ...(providerScopeKey ? { provider_scope_key: providerScopeKey } : {}),
        ...(providerScopeLabel ? { provider_scope_label: providerScopeLabel } : {}),
    };

    try {
        const response = await fetch(url, {
            method: "POST",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrfToken(),
                "X-Requested-With": "XMLHttpRequest",
            },
            body: JSON.stringify(payload),
            credentials: "same-origin",
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok || data?.ok !== true) {
            showToast(
                "error",
                data?.message || `Create failed (${response.status})`
            );
            return;
        }

        showToast(
            "success",
            data?.league_count > 1
                ? `${data.league_count} leagues created successfully.`
                : "League created successfully."
        );
        window.setTimeout(() => window.location.reload(), 350);
    } catch (error) {
        console.error("[createLeague] Network or JavaScript error:", error);
        showToast("error", "Could not create league.");
    } finally {
        if (button) button.disabled = false;
    }
}

function registerCreateLeagueHandler() {
    if (createLeagueHandlerRegistered) return;

    createLeagueHandlerRegistered = true;

    document.addEventListener("submit", (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement) || form.id !== "createLeagueForm") {
            return;
        }

        event.preventDefault();
        submitCreateLeagueForm(form);
    });
}

function updateCommunityLeagueCounts() {
    const remaining = document.querySelectorAll(
        "[data-community-league-row]"
    ).length;

    document.querySelectorAll("[data-community-league-count]").forEach((node) => {
        node.textContent = String(remaining);
    });

    document.querySelectorAll("[data-community-leagues-empty]").forEach((node) => {
        node.classList.toggle("hidden", remaining > 0);
    });
}

async function detachCommunityLeague(button) {
    const url = button.dataset.url || "";
    const leagueId = button.dataset.leagueId || "";

    if (!url || !leagueId) {
        showToast("error", "Cannot remove league: missing endpoint.");
        return;
    }

    button.disabled = true;

    try {
        const response = await fetch(url, {
            method: "DELETE",
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": csrfToken(),
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok || data?.ok !== true) {
            showToast(
                "error",
                data?.message || `Remove failed (${response.status})`
            );
            return;
        }

        document
            .querySelectorAll(
                `[data-community-league-row="${leagueId}"], [data-community-sidebar-league-row="${leagueId}"]`
            )
            .forEach((node) => node.remove());

        updateCommunityLeagueCounts();
        showToast("success", "League removed from this community.");
    } catch (error) {
        console.error("[communityLeagueDetach] Network or JavaScript error:", error);
        showToast("error", "Could not remove league from this community.");
    } finally {
        button.disabled = false;
    }
}

function registerDetachLeagueHandler() {
    if (detachLeagueHandlerRegistered) return;

    detachLeagueHandlerRegistered = true;

    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-community-league-detach]");

        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        event.preventDefault();
        detachCommunityLeague(button);
    });
}

export function updateDiscordServerEmptyStates() {
    const remaining = document.querySelectorAll("[data-discord-server-row]").length;

    document.querySelectorAll("[data-discord-server-count]").forEach((node) => {
        node.textContent = String(remaining);
    });

    document.querySelectorAll("[data-discord-servers-empty]").forEach((node) => {
        node.classList.toggle("hidden", remaining > 0);
    });
}

function discordServerDetachModal() {
    return document.querySelector("[data-discord-server-detach-modal]");
}

export function openDiscordServerDetachModal(button) {
    pendingDiscordServerDetachButton = button;

    const modal = discordServerDetachModal();
    const nameNode = modal?.querySelector("[data-discord-server-detach-name]");

    if (nameNode) {
        nameNode.textContent = button.dataset.discordServerName || "this Discord server";
    }

    if (!modal) {
        detachDiscordServer(button, false);
        return;
    }

    modal.classList.remove("hidden");
    modal.classList.add("flex");

    const cancelButton = modal.querySelector("[data-discord-server-detach-cancel]");
    if (cancelButton instanceof HTMLButtonElement) {
        cancelButton.focus();
    }
}

export function closeDiscordServerDetachModal() {
    pendingDiscordServerDetachButton = null;

    const modal = discordServerDetachModal();
    if (!modal) return;

    modal.classList.add("hidden");
    modal.classList.remove("flex");
}

export async function confirmDiscordServerDetach(removeMembers) {
    const button = pendingDiscordServerDetachButton;

    if (!button) {
        closeDiscordServerDetachModal();
        return;
    }

    closeDiscordServerDetachModal();
    await detachDiscordServer(button, removeMembers);
}

export async function detachDiscordServer(button, removeMembers = false) {
    const url = button.dataset.url || "";
    const discordServerId = button.dataset.discordServerId || "";

    if (!url || !discordServerId) {
        showToast("error", "Cannot remove Discord server: missing endpoint.");
        return;
    }

    button.disabled = true;

    try {
        const response = await fetch(url, {
            method: "DELETE",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": csrfToken(),
                "X-Requested-With": "XMLHttpRequest",
            },
            body: JSON.stringify({
                remove_members: removeMembers,
            }),
            credentials: "same-origin",
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok || data?.ok !== true) {
            showToast(
                "error",
                data?.message || `Remove failed (${response.status})`
            );
            return;
        }

        document
            .querySelectorAll(`[data-discord-server-row="${discordServerId}"]`)
            .forEach((node) => node.remove());

        updateDiscordServerEmptyStates();
        const removedMembersCount = Number(data?.removed_members_count || 0);
        showToast(
            "success",
            removedMembersCount > 0
                ? `Discord server removed with ${removedMembersCount} member${removedMembersCount === 1 ? "" : "s"}.`
                : "Discord server removed from this community."
        );

        if (removeMembers) {
            window.dispatchEvent(new CustomEvent("community-members:refresh"));
        }
    } catch (error) {
        console.error("[discordServerDetach] Network or JavaScript error:", error);
        showToast("error", "Could not remove Discord server from this community.");
    } finally {
        button.disabled = false;
    }
}

function registerDetachDiscordServerHandler() {
    if (detachDiscordServerHandlerRegistered) return;

    detachDiscordServerHandlerRegistered = true;

    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-discord-server-detach]");

        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        event.preventDefault();
        openDiscordServerDetachModal(button);
    });

    document.addEventListener("click", (event) => {
        const cancel = event.target.closest("[data-discord-server-detach-cancel]");

        if (!cancel) {
            return;
        }

        event.preventDefault();
        closeDiscordServerDetachModal();
    });

    document.addEventListener("click", (event) => {
        const confirm = event.target.closest("[data-discord-server-detach-confirm]");

        if (!(confirm instanceof HTMLButtonElement)) {
            return;
        }

        event.preventDefault();
        confirmDiscordServerDetach(confirm.dataset.discordServerDetachConfirm === "with-members");
    });

    document.addEventListener("keydown", (event) => {
        if (event.key !== "Escape") {
            return;
        }

        const modal = discordServerDetachModal();
        if (!modal || modal.classList.contains("hidden")) {
            return;
        }

        closeDiscordServerDetachModal();
    });
}

export function communityMembersRefreshMessage(summary = {}) {
    const discord = summary.discord || summary;
    const patreon = summary.patreon || {};
    const discordSyncedCount = Number(discord?.synced_count || 0);
    const discordServerCount = Number(discord?.server_count || 0);
    const patreonSyncedCount = Number(patreon?.members_synced || 0);
    const parts = [];

    if (discordSyncedCount > 0 || discordServerCount > 0) {
        const serverLabel = discordServerCount > 1 ? ` across ${discordServerCount} servers` : "";
        parts.push(
            discordSyncedCount === 1
                ? `1 Discord member${serverLabel}`
                : `${discordSyncedCount} Discord members${serverLabel}`
        );
    }

    if (patreon?.connected === true) {
        parts.push(
            patreonSyncedCount === 1
                ? "1 Patreon member"
                : `${patreonSyncedCount} Patreon members`
        );
    }

    if (parts.length === 0) {
        return "Community members refreshed.";
    }

    return `${parts.join(" and ")} refreshed.`;
}

export function setCommunityMembersRefreshLoading(button, isLoading) {
    const icon = button.querySelector("[data-community-members-refresh-icon]");

    button.disabled = isLoading;
    button.setAttribute("aria-busy", isLoading ? "true" : "false");

    if (isLoading) {
        button.title = button.dataset.loadingTitle || "Refreshing community members";
        button.setAttribute(
            "aria-label",
            button.dataset.loadingLabel || "Refreshing community members"
        );
        icon?.classList.add("animate-spin");
        return;
    }

    button.title = button.dataset.idleTitle || button.title;
    button.setAttribute("aria-label", button.dataset.idleLabel || button.getAttribute("aria-label") || "");
    icon?.classList.remove("animate-spin");
}

async function refreshCommunityMembers(button) {
    const url = button.dataset.url || "";

    if (!url) {
        showToast("error", "Cannot refresh community members: missing endpoint.");
        return;
    }

    setCommunityMembersRefreshLoading(button, true);

    try {
        const response = await fetch(url, {
            method: "POST",
            headers: {
                Accept: "application/json",
                "X-CSRF-TOKEN": csrfToken(),
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
        });

        const data = await response.json().catch(() => ({}));

        if (!response.ok || data?.ok !== true) {
            showToast(
                "error",
                data?.message || `Community member refresh failed (${response.status})`
            );
            return;
        }

        showToast("success", communityMembersRefreshMessage(data?.summary || {}));
        window.dispatchEvent(new CustomEvent("community-members:refresh"));
    } catch (error) {
        console.error("[communityMembersRefresh] Network or JavaScript error:", error);
        showToast("error", "Could not refresh community members.");
    } finally {
        setCommunityMembersRefreshLoading(button, false);
    }
}

function registerRefreshCommunityMembersHandler() {
    if (refreshCommunityMembersHandlerRegistered) return;

    refreshCommunityMembersHandlerRegistered = true;

    document.addEventListener("click", (event) => {
        const button = event.target.closest("[data-community-members-refresh], [data-discord-members-refresh]");

        if (!(button instanceof HTMLButtonElement)) {
            return;
        }

        event.preventDefault();
        refreshCommunityMembers(button);
    });
}


function registerCommunityMembersStore() {
    const alpine = window.Alpine;

    if (!alpine) return;

    // Register the global store + component only once per page load.
    if (!alpine.store("communityMembers")) {
        alpine.store("communityMembers", createCommunityMembersStore());
    }

    alpine.data("communityMembersHub", config => createCommunityHub({ ...config, initializeLivePanel: panel => alpine.initTree(panel) }));
    alpine.data("dropdownSelect", ({ options = [] }) => ({
        openList: false,
        options,
        selected: null,
        select(option) {
            this.selected = option;
            this.openList = false;
        },
    }));
}

// Ensure registration works whether Alpine has already been injected or not.
if (window.Alpine) {
    registerCommunityMembersStore();
}

document.addEventListener("alpine:init", registerCommunityMembersStore);

registerCreateLeagueHandler();
registerDetachLeagueHandler();
registerRefreshCommunityMembersHandler();
registerDetachDiscordServerHandler();
registerDiscordBotInstallHandler();


export { registerCommunityMembersStore };
