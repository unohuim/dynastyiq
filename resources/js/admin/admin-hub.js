import { bootPlayerTriage } from './player-triage.js';

let importListenersRegistered = false;
const validationDetailTransitionMs = 300;
const gameImportStatusTimeoutMs = 15000;
const seasonSyncDismissedStorageKey = 'dynastyiq:admin:nhl-game-imports:season-sync-dismissed';

function readDismissedSeasonSyncRunIds() {
    try {
        const stored = globalThis.localStorage?.getItem(seasonSyncDismissedStorageKey);
        const parsed = stored ? JSON.parse(stored) : [];

        return Array.isArray(parsed) ? parsed.map((id) => String(id)) : [];
    } catch {
        return [];
    }
}

function writeDismissedSeasonSyncRunIds(ids) {
    try {
        globalThis.localStorage?.setItem(seasonSyncDismissedStorageKey, JSON.stringify(ids));
    } catch {
        // Browser storage is a convenience for UI dismissal, not required for operation.
    }
}

function hydrateImportSchedules(items) {
    return (items ?? []).map((item) => {
        if (!item.schedule?.lanes) return item;
        Object.values(item.schedule.lanes).forEach((lane) => {
            const seconds = Number(lane.interval_seconds || 0);
            lane.hours = Math.floor(seconds / 3600);
            lane.minutes = Math.floor((seconds % 3600) / 60);
            lane.seconds = seconds % 60;
        });
        item.schedule.saving = false;
        item.schedule.error = '';
        return item;
    });
}

export default function adminHub(options = {}) {
    const nhlAvailable = Boolean(options.hasPlayers);
    const fantraxAvailable = Boolean(options.hasFantrax);
    const requestedTab = new URLSearchParams(
        typeof window !== 'undefined' && window.location?.search ? window.location.search : ''
    ).get('tab');
    const validInitialTabs = ['imports', 'platform-imports', 'users', 'activity', 'api-keys', 'game-imports', 'game-predictions', 'triage', 'validations', 'shift-mismatches', ...(options.canManageDiq ? ['diq'] : [])];

    const initialTab = validInitialTabs.includes(requestedTab) ? requestedTab : 'imports';
    const initialSource = nhlAvailable ? 'nhl' : fantraxAvailable ? 'fantrax' : 'nhl';

    return {
        activeTab: initialTab,
        canManageDiq: Boolean(options.canManageDiq),
        discoverySchedule: {
            open: false, loading: false, saving: false, loaded: false, error: '', success: '', enabled: false,
            start_time: '03:50', frequency_hours: 24, days_back: 3,
        },
        importItems: hydrateImportSchedules(options.imports),
        adminUsers: options.users ?? [],
        activityData: options.activity ?? {},
        activeSource: initialSource,
        hasPlayerData: nhlAvailable,
        hasFantrax: fantraxAvailable,
        triageUrl: options.triageUrl ?? '/admin/player-triage?admin_panel=1',
        validationsUrl: options.validationsUrl ?? '/admin/nhl-validations?admin_panel=1',
        activeValidationsUrl: options.validationsUrl ?? '/admin/nhl-validations?admin_panel=1',
        shiftMismatchesUrl: options.shiftMismatchesUrl ?? '/admin/nhl-validations?admin_panel=1&status=shiftchart-mismatch',
        activeShiftMismatchesUrl: options.shiftMismatchesUrl ?? '/admin/nhl-validations?admin_panel=1&status=shiftchart-mismatch',
        apiKeysUrl: options.apiKeysUrl ?? '/admin/api-keys',
        lineupSourcesUrl: options.lineupSourcesUrl ?? '/admin/lineup-sources',
        gameImportStatusUrl: options.gameImportStatusUrl ?? '/admin/nhl-game-imports/status',
        gameImportSourceGapsUrl: options.gameImportSourceGapsUrl ?? '/admin/nhl-game-imports/source-gaps',
        gameImportGameRerunUrl: options.gameImportGameRerunUrl ?? '/admin/nhl-game-imports/games',
        gameImportDiscoverUrl: options.gameImportDiscoverUrl ?? '/admin/nhl-game-imports/discover',
        gameImportScheduleRefreshUrl: options.gameImportScheduleRefreshUrl ?? '/admin/nhl-game-imports/schedule-refresh',
        gameImportProcessUrl: options.gameImportProcessUrl ?? '/admin/nhl-game-imports/process',
        gameImportProcessOnIceUrl: options.gameImportProcessOnIceUrl ?? '/admin/nhl-game-imports/process-on-ice',
        gameImportProcessShotsUrl: options.gameImportProcessShotsUrl ?? '/admin/nhl-game-imports/process-shots',
        gameImportProcessFaceoffsUrl: options.gameImportProcessFaceoffsUrl ?? '/admin/nhl-game-imports/process-faceoffs',
        gameImportProcessRefsStaffUrl: options.gameImportProcessRefsStaffUrl ?? '/admin/nhl-game-imports/process-refs-staff',
        gameImportRerunFailedUrl: options.gameImportRerunFailedUrl ?? '/admin/nhl-game-imports/rerun-failed',
        gameImportDeleteUrl: options.gameImportDeleteUrl ?? '/admin/nhl-game-imports',
        gameImportDuplicatePbpScanUrl: options.gameImportDuplicatePbpScanUrl ?? '/admin/nhl-game-imports/duplicate-pbp/scan',
        gameImportDuplicatePbpDedupeUrl: options.gameImportDuplicatePbpDedupeUrl ?? '/admin/nhl-game-imports/duplicate-pbp',
        gameImportDuplicatePbpRebuildUrl: options.gameImportDuplicatePbpRebuildUrl ?? '/admin/nhl-game-imports/duplicate-pbp',
        gameImportSeasonSyncUrl: options.gameImportSeasonSyncUrl ?? '/admin/nhl-game-imports/season-sync',
        gameImportEmptyGamesUrl: options.gameImportEmptyGamesUrl ?? '/admin/nhl-game-imports/empty-games',
        leagueRefreshUrl: options.leagueRefreshUrl ?? '/leagues/resync',
        triageLoaded: false,
        triageLoading: false,
        triageError: '',
        validationsLoaded: false,
        validationsLoading: false,
        validationsError: '',
        shiftMismatchesLoaded: false,
        shiftMismatchesLoading: false,
        shiftMismatchesError: '',
        validationRebuilds: {},
        validationDetails: {},
        apiKeys: {
            loading: false,
            loaded: false,
            creating: false,
            error: '',
            createdToken: '',
            copied: false,
            items: [],
            availableScopes: [
                { value: 'nhl-reference:read', label: 'NHL Reference Read' },
                { value: 'nhl-stats:read', label: 'NHL Stats Read' },
            ],
            form: {
                name: 'gner8',
                scopes: ['nhl-reference:read', 'nhl-stats:read'],
            },
        },
        gameImports: {
            showSingleGames: false,
            drawerOpen: false,
            loading: false,
            discovering: false,
            refreshingSchedule: false,
            processing: false,
            processingRuns: {},
            controllingRuns: {},
            syncingSeason: false,
            emptyingGames: false,
            scanningDuplicatePbp: false,
            dedupingDuplicatePbpRuns: {},
            rebuildingDuplicatePbpRuns: {},
            error: '',
            success: '',
            runs: [],
            seasons: [],
            expandedRuns: {},
            runDetails: {},
            statusBusy: false,
            statusRetryNeeded: false,
            statusError: '',
            statusPage: null,
            queuedStatusPage: null,
            processMenuRunId: null,
            rerunMenuRunId: null,
            rerunningRuns: {},
            deletingRuns: {},
            rerunningGames: {},
            hasActiveRuns: false,
            completedGameFadeSteps: {},
            completedGameFadeTimers: {},
            sourceGapsExpanded: false,
            processableDateCount: 0,
            pagination: {
                currentPage: 1,
                lastPage: 1,
                perPage: 15,
                total: 0,
                from: 0,
                to: 0,
            },
            seasonDropdownOpen: false,
            selectedSeason: '',
            seasonSyncDismissedRunIds: readDismissedSeasonSyncRunIds(),
            sourceGaps: {
                loading: false,
                items: [],
                rerunning: {},
            },
            form: {
                date: '',
                start: '',
                end: '',
                days: '',
                newdays: '',
                season: '',
            },
        },

        streams: {},
        progressPollers: {},
        gameImportPoller: null,
        fantraxLeagueRefresh: {
            running: false,
        },
        scheduleSettings: {
            open: false,
            importKey: null,
            importLabel: '',
            lanes: {},
            timing: {},
        },
        lineupSources: {
            open: false,
            loading: false,
            saving: false,
            error: '',
            query: '',
            sort: 'name',
            direction: 'asc',
            items: [],
            teams: [],
            editingId: null,
            formOpen: false,
            form: { name: '', handle: '', team_ids: [] },
        },

        roster: {
            nhl: {
                items: [],
                page: 1,
                perPage: 25,
                total: 0,
                lastPage: 1,
                filter: '',
                toggle: false,
                loading: false,
            },
            fantrax: {
                items: [],
                page: 1,
                perPage: 25,
                total: 0,
                lastPage: 1,
                filter: '',
                toggle: true,
                loading: false,
            },
        },

        init() {
            this.initializeImportStreams();
            this.registerImportListeners();
            void this.setTab(this.activeTab, { history: false });
        },

        handleAdminHubClick(event) {
            const trigger = event.target?.closest?.('[data-validation-toggle]');

            if (!trigger) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            void this.toggleValidationDetail(trigger);
        },

        /* -----------------------------
         * Tabs
         * --------------------------- */

        async setTab(tab, options = {}) {
            if (tab === 'diq' && !this.canManageDiq) {
                return;
            }
            if (tab === 'nhl' && !this.hasPlayerData) {
                return;
            }

            if (tab === 'fantrax' && !this.hasFantrax) {
                return;
            }

            this.activeTab = tab;
            this.syncTabUrl(tab, options);

            if (tab !== 'game-imports') {
                this.stopGameImportPoll();
            }

            if (tab === 'nhl' || tab === 'fantrax') {
                this.activeSource = tab;
            }

            if (
                (tab === 'nhl' && this.hasPlayerData) ||
                (tab === 'fantrax' && this.hasFantrax)
            ) {
                this.loadPlayers();
            }

            if (tab === 'triage') {
                await this.loadTriage();
            }

            if (tab === 'validations') {
                await this.loadValidations();
            }

            if (tab === 'shift-mismatches') {
                await this.loadShiftMismatches();
            }

            if (tab === 'api-keys') {
                await this.loadApiKeys();
            }

            if (tab === 'game-imports') {
                await this.loadDiscoverySchedule();
                await this.loadGameImports();
                await this.loadGameImportSourceGaps();
            }
        },

        async loadDiscoverySchedule() {
            const state = this.discoverySchedule;
            if (state.loading || state.loaded) return;
            state.loading = true;
            state.error = '';
            try {
                const response = await fetch('/admin/scheduled-processes/nhl-game-discovery', {
                    headers: { Accept: 'application/json' },
                });
                const data = await response.json();
                if (!response.ok) throw new Error(data.message || 'Unable to load discovery settings.');
                Object.assign(state, { enabled: data.enabled, start_time: data.start_time,
                    frequency_hours: data.frequency_hours, days_back: data.settings.days_back, loaded: true });
            } catch (error) {
                state.error = error.message || 'Unable to load discovery settings.';
            } finally {
                state.loading = false;
            }
        },

        async openDiscoverySchedule() {
            this.discoverySchedule.open = true;
            await this.loadDiscoverySchedule();
        },

        async saveDiscoverySchedule(toggle = false) {
            const state = this.discoverySchedule;
            if (!state.loaded || state.saving) return;
            state.saving = true;
            state.error = '';
            state.success = '';
            const body = toggle ? { enabled: !state.enabled } : {
                start_time: state.start_time, frequency_hours: Number(state.frequency_hours), days_back: Number(state.days_back),
            };
            try {
                const response = await fetch('/admin/scheduled-processes/nhl-game-discovery', {
                    method: 'PUT',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') },
                    body: JSON.stringify(body),
                });
                const data = await response.json();
                if (!response.ok) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Unable to save discovery settings.');
                state.enabled = data.enabled;
                if (!toggle) {
                    Object.assign(state, { start_time: data.start_time, frequency_hours: data.frequency_hours, days_back: data.settings.days_back });
                }
                state.success = 'Discovery settings saved.';
                this.$dispatch?.('toast', { message: state.success, type: 'success' });
            } catch (error) {
                state.error = error.message || 'Unable to save discovery settings.';
            } finally {
                state.saving = false;
            }
        },

        syncTabUrl(tab, options = {}) {
            if (
                options.history === false ||
                typeof window === 'undefined' ||
                !window.location?.href ||
                typeof window.history?.replaceState !== 'function'
            ) {
                return;
            }

            const url = new URL(window.location.href);

            if (tab === 'imports') {
                url.searchParams.delete('tab');
            } else {
                url.searchParams.set('tab', tab);
            }

            window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
        },

        async loadTriage() {
            if (this.triageLoaded || this.triageLoading) {
                return;
            }

            this.triageLoading = true;
            this.triageError = '';

            try {
                const response = await fetch(this.triageUrl, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load triage data');
                }

                if (!payload.html) {
                    throw new Error('Triage response did not include a page fragment');
                }

                const mount = this.$refs?.triageMount ?? document.querySelector('[data-admin-triage-mount]');
                if (!mount) {
                    throw new Error('Triage mount was not found');
                }

                mount.innerHTML = payload.html;
                this.triageLoaded = true;
                bootPlayerTriage();
            } catch (error) {
                this.triageError = error.message ?? 'Unable to load triage data';
            } finally {
                this.triageLoading = false;
            }
        },

        async loadValidations(options = {}) {
            const force = Boolean(options.force);
            const background = Boolean(options.background);

            if ((!force && this.validationsLoaded) || this.validationsLoading) {
                return;
            }

            if (!background) {
                this.validationsLoading = true;
            }
            this.validationsError = '';

            try {
                const response = await fetch(this.activeValidationsUrl, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load validation triage');
                }

                if (!payload.html) {
                    throw new Error('Validation response did not include a page fragment');
                }

                const mount = this.$refs?.validationsMount ?? document.querySelector('[data-admin-validations-mount]');
                if (!mount) {
                    throw new Error('Validation mount was not found');
                }

                mount.innerHTML = payload.html;
                this.bindValidationDetailToggles(mount);
                this.validationsLoaded = true;
                this.validationDetails = {};
            } catch (error) {
                this.validationsError = error.message ?? 'Unable to load validation triage';
            } finally {
                if (!background) {
                    this.validationsLoading = false;
                }
            }
        },

        async loadShiftMismatches(options = {}) {
            const force = Boolean(options.force);
            const background = Boolean(options.background);

            if ((!force && this.shiftMismatchesLoaded) || this.shiftMismatchesLoading) {
                return;
            }

            if (!background) {
                this.shiftMismatchesLoading = true;
            }
            this.shiftMismatchesError = '';

            try {
                const response = await fetch(this.activeShiftMismatchesUrl, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load shift mismatches');
                }

                if (!payload.html) {
                    throw new Error('Shift mismatch response did not include a page fragment');
                }

                const mount = this.$refs?.shiftMismatchesMount ?? document.querySelector('[data-admin-shift-mismatches-mount]');
                if (!mount) {
                    throw new Error('Shift mismatch mount was not found');
                }

                mount.innerHTML = payload.html;
                this.bindValidationDetailToggles(mount);
                this.shiftMismatchesLoaded = true;
                this.validationDetails = {};
            } catch (error) {
                this.shiftMismatchesError = error.message ?? 'Unable to load shift mismatches';
            } finally {
                if (!background) {
                    this.shiftMismatchesLoading = false;
                }
            }
        },

        bindValidationDetailToggles(mount) {
            if (!mount || mount.dataset.validationTogglesBound === 'true') {
                return;
            }

            mount.dataset.validationTogglesBound = 'true';
            mount.addEventListener('click', (event) => {
                const rebuildTrigger = event.target?.closest?.('[data-validation-rebuild]');

                if (rebuildTrigger) {
                    event.preventDefault();
                    void this.rebuildValidationGame(rebuildTrigger);
                    return;
                }

                const fragmentLink = event.target?.closest?.('a[href]');

                if (fragmentLink && this.isValidationFragmentLink(fragmentLink)) {
                    event.preventDefault();
                    void this.loadValidationFragmentFromLink(fragmentLink);
                    return;
                }

                const trigger = event.target?.closest?.('[data-validation-toggle]');

                if (!trigger) {
                    return;
                }

                event.preventDefault();
                void this.toggleValidationDetail(trigger);
            });
        },

        isValidationFragmentLink(link) {
            try {
                const url = new URL(link.href, window.location?.origin ?? 'http://localhost');

                return url.pathname.includes('/admin/nhl-validations');
            } catch {
                return false;
            }
        },

        async loadValidationFragmentFromLink(link) {
            const mount = link.closest('[data-admin-validations-mount], [data-admin-shift-mismatches-mount]');

            if (!mount) {
                return;
            }

            const url = new URL(link.href, window.location?.origin ?? 'http://localhost');
            url.searchParams.set('admin_panel', '1');

            try {
                const response = await fetch(`${url.pathname}${url.search}`, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load validation fragment');
                }

                if (!payload.html) {
                    throw new Error('Validation fragment response did not include HTML');
                }

                mount.innerHTML = payload.html;
                mount.dataset.validationTogglesBound = 'false';
                this.bindValidationDetailToggles(mount);

                if (mount.matches('[data-admin-validations-mount]')) {
                    this.activeValidationsUrl = `${url.pathname}${url.search}`;
                    this.validationsLoaded = true;
                } else if (mount.matches('[data-admin-shift-mismatches-mount]')) {
                    this.activeShiftMismatchesUrl = `${url.pathname}${url.search}`;
                    this.shiftMismatchesLoaded = true;
                }

                this.validationDetails = {};
            } catch (error) {
                this.setActiveValidationError(error.message ?? 'Unable to load validation fragment');
            }
        },

        async rebuildValidationGame(trigger) {
            const validationId = trigger.dataset.validationId;
            const url = trigger.dataset.validationRebuildUrl;

            if (!validationId || !url || this.validationRebuilds[validationId] === true) {
                return;
            }

            this.validationsError = '';
            this.validationRebuilds = {
                ...this.validationRebuilds,
                [validationId]: true,
            };
            trigger.disabled = true;
            const label = trigger.querySelector('[data-validation-rebuild-label]');
            const previousLabel = label?.textContent ?? '';
            if (label) {
                label.textContent = 'Queuing...';
            }

            try {
                await this.sendGameImportRequest(url, {});
                await this.loadValidations({ force: true, background: true });
                await this.loadShiftMismatches({ force: true, background: true });
                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.validationsError = error.message ?? 'Unable to queue game rebuild';
            } finally {
                const next = { ...this.validationRebuilds };
                delete next[validationId];
                this.validationRebuilds = next;
                trigger.disabled = false;
                if (label) {
                    label.textContent = previousLabel || 'Re Run';
                }
            }
        },

        async toggleValidationDetail(trigger) {
            const validationId = trigger.dataset.validationId;
            const url = trigger.dataset.validationUrl;

            if (!validationId || !url) {
                return;
            }

            const mount = trigger.closest('[data-admin-validations-mount], [data-admin-shift-mismatches-mount]');
            const root = mount ?? document;
            const detailKey = `${mount?.dataset?.adminValidationScope ?? 'document'}:${validationId}`;
            const row = root.querySelector(`[data-validation-detail-row="${validationId}"]`);
            const shell = root.querySelector(`[data-validation-detail-shell="${validationId}"]`);
            const target = root.querySelector(`[data-validation-detail-content="${validationId}"]`);

            if (!row || !shell || !target) {
                return;
            }

            const isOpen = trigger.getAttribute('aria-expanded') === 'true';

            if (isOpen) {
                this.setValidationDetailOpen(trigger, row, shell, false);
                return;
            }

            this.setValidationDetailOpen(trigger, row, shell, true);

            if (this.validationDetails[detailKey]?.loaded) {
                return;
            }

            target.innerHTML = '<div class="px-4 py-6 text-sm text-gray-500">Loading validation details...</div>';

            try {
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load validation details');
                }

                if (!payload.html) {
                    throw new Error('Validation detail response did not include a page fragment');
                }

                target.innerHTML = payload.html;
                this.validationDetails[detailKey] = { loaded: true };
                this.bindValidationActionForms(target);
            } catch (error) {
                target.innerHTML = `<div class="px-4 py-6 text-sm text-red-600">${this.escapeHtml(error.message ?? 'Unable to load validation details')}</div>`;
            }
        },

        bindValidationActionForms(root) {
            if (!root || root.dataset.validationActionFormsBound === 'true') {
                return;
            }

            root.dataset.validationActionFormsBound = 'true';
            root.addEventListener('submit', (event) => {
                const form = event.target?.closest?.('[data-validation-action]');

                if (!form) {
                    return;
                }

                event.preventDefault();
                void this.submitValidationAction(form);
            });
        },

        async submitValidationAction(form) {
            const validationId = form.dataset.validationId;
            const detailUrl = form.dataset.validationUrl;

            if (!validationId || !form.action) {
                return;
            }

            const button = form.querySelector('button[type="submit"]');
            const label = form.querySelector('[data-validation-action-label]');
            const previousLabel = label?.textContent ?? '';

            if (button) {
                button.disabled = true;
            }

            if (label) {
                label.textContent = 'Working...';
            }

            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document
                            .querySelector('meta[name="csrf-token"]')
                            ?.getAttribute('content'),
                    },
                    body: new FormData(form),
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(this.validationMessage(payload) ?? payload.message ?? 'Validation action failed');
                }

                await this.refreshValidationContainers();

                if (detailUrl) {
                    await this.reloadVisibleValidationDetail(validationId, detailUrl);
                }
            } catch (error) {
                this.setActiveValidationError(error.message ?? 'Validation action failed');
            } finally {
                if (button) {
                    button.disabled = false;
                }

                if (label) {
                    label.textContent = previousLabel;
                }
            }
        },

        async refreshValidationContainers() {
            await this.loadValidations({ force: true, background: true });
            await this.loadShiftMismatches({ force: true, background: true });
        },

        async reloadVisibleValidationDetail(validationId, url) {
            const targets = [
                ...document.querySelectorAll(`[data-validation-detail-content="${validationId}"]`),
            ];

            for (const target of targets) {
                if (!target.offsetParent && target.innerHTML.trim() === '') {
                    continue;
                }

                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to reload validation details');
                }

                if (!payload.html) {
                    throw new Error('Validation detail response did not include a page fragment');
                }

                target.innerHTML = payload.html;
                target.dataset.validationActionFormsBound = 'false';
                this.bindValidationActionForms(target);
            }
        },

        setActiveValidationError(message) {
            if (this.activeTab === 'shift-mismatches') {
                this.shiftMismatchesError = message;
                return;
            }

            this.validationsError = message;
        },

        setValidationDetailOpen(trigger, row, shell, open) {
            trigger.setAttribute('aria-expanded', open ? 'true' : 'false');

            if (open) {
                row.dataset.validationClosing = 'false';
                row.classList.remove('hidden');
            }

            shell.classList.toggle('grid-rows-[0fr]', !open);
            shell.classList.toggle('grid-rows-[1fr]', open);
            shell.classList.toggle('opacity-0', !open);
            shell.classList.toggle('opacity-100', open);
            trigger.querySelector('[data-validation-caret]')?.classList.toggle('rotate-180', open);

            if (!open) {
                row.dataset.validationClosing = 'true';
                globalThis.setTimeout(() => {
                    if (
                        row.dataset.validationClosing === 'true' &&
                        trigger.getAttribute('aria-expanded') === 'false'
                    ) {
                        row.classList.add('hidden');
                    }
                }, validationDetailTransitionMs);
            }
        },

        escapeHtml(value) {
            return String(value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        },

        /* -----------------------------
         * Game Imports
         * --------------------------- */

        openGameImportDrawer() {
            this.gameImports.drawerOpen = true;
            this.gameImports.error = '';
        },

        closeGameImportDrawer() {
            this.gameImports.drawerOpen = false;
        },

        gameImportSeasonOptions() {
            return Array.isArray(this.gameImports.seasons) ? this.gameImports.seasons : [];
        },

        gameImportSelectedSeason() {
            return this.gameImportSeasonOptions()
                .find((season) => String(season.season) === String(this.gameImports.selectedSeason));
        },

        gameImportSeasonSyncButtonText() {
            const selected = this.gameImportSelectedSeason();

            return selected ? `Sync ${selected.label}` : 'Sync Season';
        },

        toggleGameImportSeasonDropdown() {
            this.gameImports.seasonDropdownOpen = !this.gameImports.seasonDropdownOpen;
        },

        closeGameImportSeasonDropdown() {
            this.gameImports.seasonDropdownOpen = false;
        },

        selectGameImportSeason(season) {
            this.gameImports.selectedSeason = season?.season ? String(season.season) : '';
            this.closeGameImportSeasonDropdown();
        },

        gameImportVisibleRuns() {
            return this.gameImports.runs.filter((run) => !['season-sync', 'schedule-refresh'].includes(run.action));
        },

        gameImportLatestScheduleRefreshRun() {
            return this.gameImports.runs.find((item) => item.action === 'schedule-refresh') ?? null;
        },

        gameImportScheduleRefreshActive() {
            const run = this.gameImportLatestScheduleRefreshRun();

            return Boolean(run && ['queued', 'running'].includes(run.status));
        },

        gameImportScheduleRefreshButtonText() {
            const run = this.gameImportLatestScheduleRefreshRun();

            if (this.gameImports.refreshingSchedule || run?.status === 'queued') {
                return 'Queuing...';
            }

            if (run?.status === 'running') {
                return 'Refreshing...';
            }

            return 'Refresh Schedule';
        },

        gameImportScheduleRefreshRangeText() {
            const run = this.gameImportLatestScheduleRefreshRun();

            if (run?.start_date && run?.end_date) {
                return `${this.formatGameImportDate(run.start_date)} through ${this.formatGameImportDate(run.end_date)}`;
            }

            return 'Default range: today through July 1 next year';
        },

        gameImportLatestSeasonSyncRun() {
            const run = this.gameImports.runs.find((item) => item.action === 'season-sync') ?? null;

            if (!run || this.isGameImportSeasonSyncDismissed(run.id)) {
                return null;
            }

            return run;
        },

        isGameImportSeasonSyncDismissed(runId) {
            return this.gameImports.seasonSyncDismissedRunIds.includes(String(runId));
        },

        shouldShowGameImportSeasonSync() {
            return this.gameImportLatestSeasonSyncRun() !== null;
        },

        dismissGameImportSeasonSync() {
            const run = this.gameImportLatestSeasonSyncRun();

            if (run) {
                const dismissed = Array.from(new Set([
                    ...this.gameImports.seasonSyncDismissedRunIds,
                    String(run.id),
                ]));

                this.gameImports.seasonSyncDismissedRunIds = dismissed;
                writeDismissedSeasonSyncRunIds(dismissed);
            }
        },

        gameImportPayload() {
            return Object.entries(this.gameImports.form).reduce((payload, [key, value]) => {
                const normalized = typeof value === 'string' ? value.trim() : value;

                if (normalized !== '' && normalized !== null && normalized !== undefined) {
                    payload[key] = normalized;
                }

                return payload;
            }, {});
        },

        gameImportStatusPageUrl(page) {
            const normalizedPage = Number(page) || 1;

            const base = typeof window !== 'undefined' && window.location?.origin
                ? window.location.origin
                : 'http://localhost';
            const url = new URL(this.gameImportStatusUrl, base);
            if (normalizedPage > 1) url.searchParams.set('page', String(normalizedPage));
            url.searchParams.set('show_single_games', this.gameImports.showSingleGames ? '1' : '0');

            return url.origin === base
                ? `${url.pathname}${url.search}`
                : url.toString();
        },

        async loadGameImports(options = {}) {
            const background = Boolean(options.background);
            const page = Number(options.page ?? this.gameImports.pagination.currentPage) || 1;
            if (this.gameImports.statusBusy) {
                if (page !== this.gameImports.statusPage || !background || this.gameImports.queuedStatusPage === null) {
                    this.gameImports.queuedStatusPage = page;
                }
                return;
            }
            this.gameImports.statusBusy = true;
            this.gameImports.statusPage = page;
            this.stopGameImportPoll();
            const controller = new AbortController();
            let requestTimeout;

            if (!background) {
                this.gameImports.loading = true;
                this.gameImports.error = '';
                this.gameImports.statusError = '';
            }

            try {
                const request = async () => {
                    const response = await fetch(this.gameImportStatusPageUrl(page), {
                        headers: { Accept: 'application/json' },
                        signal: controller.signal,
                    });
                    return { response, payload: await response.json() };
                };
                const deadline = new Promise((_resolve, reject) => {
                    requestTimeout = setTimeout(() => {
                        controller.abort();
                        reject(new Error('Game import progress request timed out'));
                    }, gameImportStatusTimeoutMs);
                });
                const { response, payload } = await Promise.race([request(), deadline]);

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load game imports');
                }
                if (!Array.isArray(payload.runs ?? [])) {
                    throw new Error('Invalid game import progress response');
                }
                if (this.gameImports.statusError && this.gameImports.error === this.gameImports.statusError) {
                    this.gameImports.error = '';
                }
                this.gameImports.statusError = '';
                this.gameImports.statusRetryNeeded = false;

                this.gameImports.runs = payload.runs ?? [];
                for (const run of this.gameImports.runs) {
                    if (this.isGameImportRunExpanded(run)) this.loadGameImportGames(run);
                }
                this.syncCompletedGameFadeState();
                this.gameImports.seasons = payload.seasons ?? [];
                this.gameImports.processableDateCount = Number(payload.processable?.date_count) || 0;
                this.gameImports.hasActiveRuns = payload.has_active_runs === undefined
                    ? this.gameImports.runs.some((run) => ['queued', 'running'].includes(run.status))
                    : Boolean(payload.has_active_runs);
                this.gameImports.pagination = {
                    currentPage: Number(payload.pagination?.current_page) || 1,
                    lastPage: Number(payload.pagination?.last_page) || 1,
                    perPage: Number(payload.pagination?.per_page) || 15,
                    total: Number(payload.pagination?.total) || 0,
                    from: Number(payload.pagination?.from) || 0,
                    to: Number(payload.pagination?.to) || 0,
                };
            } catch (error) {
                this.gameImports.statusRetryNeeded = true;
                if (!background) {
                    this.gameImports.statusError = error.message ?? 'Unable to load game imports';
                    this.gameImports.error = this.gameImports.statusError;
                }
            } finally {
                clearTimeout(requestTimeout);
                this.gameImports.statusBusy = false;
                if (!background) {
                    this.gameImports.loading = false;
                }
                const queuedPage = this.gameImports.queuedStatusPage;
                this.gameImports.queuedStatusPage = null;
                if (queuedPage !== null) return this.loadGameImports({ background: true, page: queuedPage });
                this.scheduleGameImportPollIfNeeded();
            }
        },

        gameImportPaginationText() {
            const pagination = this.gameImports.pagination;

            if (!pagination.total) {
                return 'No runs';
            }

            return `${this.formatNumber(pagination.from)}-${this.formatNumber(pagination.to)} of ${this.formatNumber(pagination.total)}`;
        },

        canLoadPreviousGameImportPage() {
            return this.gameImports.pagination.currentPage > 1;
        },

        canLoadNextGameImportPage() {
            return this.gameImports.pagination.currentPage < this.gameImports.pagination.lastPage;
        },

        async loadPreviousGameImportPage() {
            if (!this.canLoadPreviousGameImportPage()) {
                return;
            }

            await this.loadGameImports({
                page: this.gameImports.pagination.currentPage - 1,
            });
        },

        async loadNextGameImportPage() {
            if (!this.canLoadNextGameImportPage()) {
                return;
            }

            await this.loadGameImports({
                page: this.gameImports.pagination.currentPage + 1,
            });
        },

        async loadGameImportSourceGaps(options = {}) {
            const background = Boolean(options.background);

            if (!background) {
                this.gameImports.sourceGaps.loading = true;
            }

            try {
                const response = await fetch(this.gameImportSourceGapsUrl, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load source gaps');
                }

                this.gameImports.sourceGaps.items = payload.gaps ?? [];
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to load source gaps';
            } finally {
                if (!background) {
                    this.gameImports.sourceGaps.loading = false;
                }
            }
        },

        async rerunGameImportSourceGap(gap) {
            const gameId = gap?.game_id;

            if (!gameId) {
                return;
            }

            this.gameImports.error = '';
            this.gameImports.sourceGaps.rerunning = {
                ...this.gameImports.sourceGaps.rerunning,
                [gameId]: true,
            };

            try {
                await this.sendGameImportRequest(`${this.gameImportSourceGapsUrl}/${gameId}/rerun`, {});
                await this.loadGameImportSourceGaps({ background: true });
                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to rerun source check';
            } finally {
                const next = { ...this.gameImports.sourceGaps.rerunning };
                delete next[gameId];
                this.gameImports.sourceGaps.rerunning = next;
            }
        },

        async rerunStoppedGameImport(game, run = null) {
            const gameId = game?.game_id;

            if (!gameId) {
                return;
            }

            this.gameImports.error = '';
            this.gameImports.rerunningGames = {
                ...this.gameImports.rerunningGames,
                [gameId]: true,
            };

            try {
                await this.sendGameImportRequest(`${this.gameImportGameRerunUrl}/${gameId}/rerun`, {
                    run_id: run?.id ?? null,
                });
                await this.loadGameImportSourceGaps({ background: true });
                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to rerun game import';
            } finally {
                const next = { ...this.gameImports.rerunningGames };
                delete next[gameId];
                this.gameImports.rerunningGames = next;
            }
        },

        async submitGameImportDiscover() {
            this.gameImports.discovering = true;
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(
                    this.gameImportDiscoverUrl,
                    this.gameImportPayload()
                );

                this.gameImports.drawerOpen = false;
                await this.loadGameImports({ page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue discovery';
            } finally {
                this.gameImports.discovering = false;
            }
        },

        async submitGameImportScheduleRefresh() {
            if (this.gameImports.refreshingSchedule || this.gameImportScheduleRefreshActive()) {
                return;
            }

            this.gameImports.refreshingSchedule = true;
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(this.gameImportScheduleRefreshUrl, {});
                await this.loadGameImports({ page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue schedule refresh';
            } finally {
                this.gameImports.refreshingSchedule = false;
            }
        },

        async rerunGameImportRun(run) {
            return this.rerunFullGameImportRun(run);
        },

        async rerunFullGameImportRun(run) {
            const runId = run?.id;
            const rerunKey = this.gameImportRerunKey(run, 'full');

            if (!runId || this.gameImports.rerunningRuns[rerunKey] === true) {
                return;
            }

            this.closeGameImportRerunMenu(run);
            this.gameImports.error = '';
            this.gameImports.rerunningRuns = {
                ...this.gameImports.rerunningRuns,
                [rerunKey]: true,
            };

            try {
                if (!this.canRerunGameImportRun(run)) {
                    return;
                }

                const url = run.action === 'season-sync'
                    ? this.gameImportSeasonSyncUrl
                    : this.gameImportDiscoverUrl;
                const payload = run.action === 'season-sync'
                    ? { season: run.payload?.season }
                    : this.gameImportRunPayload(run);

                await this.sendGameImportRequest(
                    url,
                    payload
                ).then((response) => this.mergeGameImportRun(response?.run));

                await this.loadGameImports({ background: true, page: 1 });
                await this.refreshValidationContainers();
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue rerun';
            } finally {
                const next = { ...this.gameImports.rerunningRuns };
                delete next[rerunKey];
                this.gameImports.rerunningRuns = next;
            }
        },

        async rerunFailedOnlyGameImportRun(run) {
            const runId = run?.id;
            const rerunKey = this.gameImportRerunKey(run, 'failed');

            if (!runId || this.gameImports.rerunningRuns[rerunKey] === true) {
                return;
            }

            this.closeGameImportRerunMenu(run);
            this.gameImports.error = '';
            this.gameImports.rerunningRuns = {
                ...this.gameImports.rerunningRuns,
                [rerunKey]: true,
            };

            try {
                if (!this.canRerunFailedOnlyGameImportRun(run)) {
                    return;
                }

                await this.sendGameImportRequest(
                    this.gameImportRerunFailedUrl,
                    { run_id: runId }
                );

                await this.loadGameImports({ background: true, page: 1 });
                await this.refreshValidationContainers();
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue failed-only rerun';
            } finally {
                const next = { ...this.gameImports.rerunningRuns };
                delete next[rerunKey];
                this.gameImports.rerunningRuns = next;
            }
        },

        async deleteGameImportRun(run) {
            const runId = run?.id;

            if (!runId || !this.canDeleteGameImportRun(run) || this.gameImportDeleteBusy(run)) {
                return;
            }

            this.closeGameImportProcessMenu(run);
            this.closeGameImportRerunMenu(run);
            this.gameImports.error = '';
            this.gameImports.deletingRuns = {
                ...this.gameImports.deletingRuns,
                [runId]: true,
            };

            try {
                await this.sendGameImportDeleteRequest(`${this.gameImportDeleteUrl}/${runId}`);

                this.gameImports.runs = this.gameImports.runs.filter((item) => item.id !== runId);
                this.gameImports.expandedRuns = Object.entries(this.gameImports.expandedRuns)
                    .filter(([key]) => String(key) !== String(runId))
                    .reduce((state, [key, value]) => ({ ...state, [key]: value }), {});
                this.gameImports.pagination = {
                    ...this.gameImports.pagination,
                    total: Math.max(0, Number(this.gameImports.pagination.total || 0) - 1),
                    to: Math.max(0, Number(this.gameImports.pagination.to || 0) - 1),
                };

                await this.loadGameImports({
                    background: true,
                    page: this.gameImports.pagination.currentPage,
                });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to remove game import run';
            } finally {
                const next = { ...this.gameImports.deletingRuns };
                delete next[runId];
                this.gameImports.deletingRuns = next;
            }
        },

        async processGameImports(run = null, options = {}) {
            return this.processFullGameImports(run, options);
        },

        async processFullGameImports(run = null, options = {}) {
            this.gameImports.processing = true;
            const runId = run?.id ?? '__form__';
            this.gameImports.processingRuns = {
                ...this.gameImports.processingRuns,
                [runId]: true,
            };
            this.closeGameImportProcessMenu(run);
            this.gameImports.error = '';

            try {
                const payload = run ? this.gameImportRunPayload(run) : this.gameImportPayload();
                if (options.reprocessExisting || this.shouldReprocessGameImportRun(run)) {
                    payload.reprocess_existing = true;
                }

                await this.sendGameImportRequest(
                    this.gameImportProcessUrl,
                    payload
                );

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue processing';
            } finally {
                this.gameImports.processing = false;
                const next = { ...this.gameImports.processingRuns };
                delete next[runId];
                this.gameImports.processingRuns = next;
            }
        },

        async processShotFactsGameImports(run) {
            const runId = run?.id;
            const processKey = this.gameImportProcessKey(run, 'shots');

            if (!runId || this.gameImports.processingRuns[processKey] === true) {
                return;
            }

            this.gameImports.processing = true;
            this.gameImports.processingRuns = {
                ...this.gameImports.processingRuns,
                [processKey]: true,
            };
            this.closeGameImportProcessMenu(run);
            this.gameImports.error = '';
            this.gameImports.success = '';

            try {
                const response = await this.sendGameImportRequest(
                    this.gameImportProcessShotsUrl,
                    { run_id: runId }
                );
                this.gameImports.success = response?.message ?? 'Shot attempt facts queued.';

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue shot facts';
            } finally {
                this.gameImports.processing = false;
                const next = { ...this.gameImports.processingRuns };
                delete next[processKey];
                this.gameImports.processingRuns = next;
            }
        },

        async processFaceoffFactsGameImports(run) {
            const runId = run?.id;
            const processKey = this.gameImportProcessKey(run, 'faceoffs');

            if (!runId || this.gameImports.processingRuns[processKey] === true) {
                return;
            }

            this.gameImports.processing = true;
            this.gameImports.processingRuns = {
                ...this.gameImports.processingRuns,
                [processKey]: true,
            };
            this.closeGameImportProcessMenu(run);
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(
                    this.gameImportProcessFaceoffsUrl,
                    { run_id: runId }
                );

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue faceoff facts';
            } finally {
                this.gameImports.processing = false;
                const next = { ...this.gameImports.processingRuns };
                delete next[processKey];
                this.gameImports.processingRuns = next;
            }
        },

        async processRefsStaffGameImports(run) {
            const runId = run?.id;
            const processKey = this.gameImportProcessKey(run, 'refs_staff');

            if (!runId || this.gameImports.processingRuns[processKey] === true) {
                return;
            }

            this.gameImports.processing = true;
            this.gameImports.processingRuns = {
                ...this.gameImports.processingRuns,
                [processKey]: true,
            };
            this.closeGameImportProcessMenu(run);
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(
                    this.gameImportProcessRefsStaffUrl,
                    { run_id: runId }
                );

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue refs and staff';
            } finally {
                this.gameImports.processing = false;
                const next = { ...this.gameImports.processingRuns };
                delete next[processKey];
                this.gameImports.processingRuns = next;
            }
        },

        async processOnIceGameImports(run) {
            const runId = run?.id;
            const processKey = this.gameImportProcessKey(run, 'on_ice');

            if (!this.canRebuildGameImportOnIce(run)) {
                return;
            }

            this.gameImports.processing = true;
            this.gameImports.processingRuns = {
                ...this.gameImports.processingRuns,
                [processKey]: true,
            };
            this.closeGameImportProcessMenu(run);
            this.gameImports.error = '';
            this.gameImports.success = '';

            try {
                const response = await this.sendGameImportRequest(
                    this.gameImportProcessOnIceUrl,
                    { run_id: runId }
                );

                this.gameImports.success = response?.message ?? 'On-ice stats rebuild queued.';
                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue on-ice stats rebuild';
            } finally {
                this.gameImports.processing = false;
                const next = { ...this.gameImports.processingRuns };
                delete next[processKey];
                this.gameImports.processingRuns = next;
            }
        },

        async submitGameImportSeasonSync() {
            const selected = this.gameImportSelectedSeason();

            if (!selected) {
                this.gameImports.error = 'Choose a season before syncing.';
                return;
            }

            this.gameImports.syncingSeason = true;
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(this.gameImportSeasonSyncUrl, {
                    season: selected.season,
                });

                await this.loadGameImports({ page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue season sync';
            } finally {
                this.gameImports.syncingSeason = false;
            }
        },

        async submitGameImportEmptyGames() {
            const confirmed = globalThis.confirm?.(
                'Empty all NHL game imports, summaries, season stats, validations, and progress?'
            ) ?? false;

            if (!confirmed) {
                return;
            }

            this.gameImports.emptyingGames = true;
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(this.gameImportEmptyGamesUrl, {});
                await this.loadGameImports({ page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue NHL game reset';
            } finally {
                this.gameImports.emptyingGames = false;
            }
        },

        async submitDuplicatePbpScan() {
            this.gameImports.scanningDuplicatePbp = true;
            this.gameImports.error = '';

            try {
                await this.sendGameImportRequest(this.gameImportDuplicatePbpScanUrl, {});
                await this.loadGameImports({ page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue duplicate PBP scan';
            } finally {
                this.gameImports.scanningDuplicatePbp = false;
            }
        },

        async runDuplicatePbpDedupe(run) {
            const runId = run?.id;

            if (!runId || this.gameImports.dedupingDuplicatePbpRuns[runId] === true) {
                return;
            }

            this.gameImports.error = '';
            this.gameImports.dedupingDuplicatePbpRuns = {
                ...this.gameImports.dedupingDuplicatePbpRuns,
                [runId]: true,
            };

            try {
                await this.sendGameImportRequest(
                    `${this.gameImportDuplicatePbpDedupeUrl}/${runId}/dedupe`,
                    {}
                );

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue duplicate PBP repair';
            } finally {
                const next = { ...this.gameImports.dedupingDuplicatePbpRuns };
                delete next[runId];
                this.gameImports.dedupingDuplicatePbpRuns = next;
            }
        },

        async runDuplicatePbpRebuild(run) {
            const runId = run?.id;

            if (!runId || this.gameImports.rebuildingDuplicatePbpRuns[runId] === true) {
                return;
            }

            this.gameImports.error = '';
            this.gameImports.rebuildingDuplicatePbpRuns = {
                ...this.gameImports.rebuildingDuplicatePbpRuns,
                [runId]: true,
            };

            try {
                await this.sendGameImportRequest(
                    `${this.gameImportDuplicatePbpRebuildUrl}/${runId}/rebuild`,
                    {}
                );

                await this.loadGameImports({ background: true, page: 1 });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to queue affected-game rebuilds';
            } finally {
                const next = { ...this.gameImports.rebuildingDuplicatePbpRuns };
                delete next[runId];
                this.gameImports.rebuildingDuplicatePbpRuns = next;
            }
        },

        gameImportRunPayload(run) {
            return {
                run_id: run.id,
                start: run.start_date,
                end: run.end_date,
            };
        },

        mergeGameImportRun(run) {
            if (!run?.id) {
                return;
            }

            const runs = Array.isArray(this.gameImports.runs) ? this.gameImports.runs : [];
            const index = runs.findIndex((item) => item.id === run.id);

            this.gameImports.runs = index === -1
                ? [run, ...runs]
                : runs.map((item) => (item.id === run.id ? run : item));
        },

        async sendGameImportRequest(url, body) {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document
                        .querySelector('meta[name="csrf-token"]')
                        ?.getAttribute('content'),
                },
                body: JSON.stringify(body),
            });
            const payload = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(this.validationMessage(payload) ?? payload.message ?? 'Request failed');
            }

            return payload;
        },

        async sendGameImportDeleteRequest(url) {
            const response = await fetch(url, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document
                        .querySelector('meta[name="csrf-token"]')
                        ?.getAttribute('content'),
                },
            });
            const payload = await response.json().catch(() => ({}));

            if (!response.ok) {
                throw new Error(this.validationMessage(payload) ?? payload.message ?? 'Request failed');
            }

            return payload;
        },

        validationMessage(payload) {
            const errors = payload?.errors ?? {};
            const firstKey = Object.keys(errors)[0];

            if (!firstKey) {
                return null;
            }

            return errors[firstKey]?.[0] ?? null;
        },

        /* -----------------------------
         * API Keys
         * --------------------------- */

        async loadApiKeys(options = {}) {
            const force = Boolean(options.force);

            if ((!force && this.apiKeys.loaded) || this.apiKeys.loading) {
                return;
            }

            this.apiKeys.loading = true;
            this.apiKeys.error = '';

            try {
                const response = await fetch(this.apiKeysUrl, {
                    headers: { Accept: 'application/json' },
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message ?? 'Unable to load API keys');
                }

                this.apiKeys.items = Array.isArray(payload.api_keys) ? payload.api_keys : [];
                this.apiKeys.availableScopes = Array.isArray(payload.available_scopes)
                    ? payload.available_scopes
                    : this.apiKeys.availableScopes;
                this.apiKeys.loaded = true;
            } catch (error) {
                this.apiKeys.error = error.message ?? 'Unable to load API keys';
            } finally {
                this.apiKeys.loading = false;
            }
        },

        async createApiKey() {
            if (this.apiKeys.creating) {
                return;
            }

            this.apiKeys.creating = true;
            this.apiKeys.error = '';
            this.apiKeys.createdToken = '';
            this.apiKeys.copied = false;

            try {
                const response = await this.sendGameImportRequest(this.apiKeysUrl, {
                    name: this.apiKeys.form.name,
                    scopes: this.apiKeys.form.scopes,
                });

                if (response.api_key?.id) {
                    this.apiKeys.items = [
                        response.api_key,
                        ...this.apiKeys.items.filter((item) => item.id !== response.api_key.id),
                    ];
                }

                this.apiKeys.createdToken = response.token ?? '';
                this.apiKeys.form.name = '';
            } catch (error) {
                this.apiKeys.error = error.message ?? 'Unable to create API key';
            } finally {
                this.apiKeys.creating = false;
            }
        },

        async copyApiKeyToken(token) {
            if (!token) {
                return;
            }

            try {
                if (navigator.clipboard?.writeText) {
                    await navigator.clipboard.writeText(token);
                } else {
                    const textarea = document.createElement('textarea');
                    textarea.value = token;
                    textarea.setAttribute('readonly', 'readonly');
                    textarea.style.position = 'fixed';
                    textarea.style.opacity = '0';
                    document.body.appendChild(textarea);
                    textarea.select();
                    document.execCommand('copy');
                    document.body.removeChild(textarea);
                }

                this.apiKeys.copied = true;
                globalThis.setTimeout(() => {
                    this.apiKeys.copied = false;
                }, 2000);
            } catch {
                this.apiKeys.error = 'Unable to copy token to clipboard';
            }
        },

        apiKeyScopeLabel(scope) {
            return this.apiKeys.availableScopes.find((item) => item.value === scope)?.label ?? scope;
        },

        apiKeyStatusClass(key) {
            if (key?.status === 'revoked') {
                return 'bg-red-50 text-red-700 ring-red-600/20';
            }

            return 'bg-emerald-50 text-emerald-700 ring-emerald-600/20';
        },

        gameImportTitle(run) {
            if (this.isDuplicatePbpRepairRun(run)) {
                return this.isDuplicatePbpRebuildRun(run)
                    ? 'Rebuild Affected Games'
                    : 'Duplicate PBP Repair';
            }

            const scope = { shots: 'Shots', faceoffs: 'Faceoffs', refs_staff: 'Refs and Staff', on_ice: 'On-Ice Stats' }[run?.payload?.process_scope];
            return scope ? `${scope} · ${this.formatGameImportRange(run)}` : this.formatGameImportRange(run);
        },

        gameImportBadgeText(run) {
            if (['pausing', 'paused', 'cancelling', 'cancelled'].includes(run.status)) {
                return run.status.toUpperCase();
            }
            if (this.isDuplicatePbpRepairRun(run)) {
                return this.duplicatePbpRepairBadgeText(run);
            }

            if (run.processing_started) {
                return String(run.status ?? 'queued').toUpperCase();
            }

            if (run.action === 'discover') {
                return this.discoveryBadgeText(run);
            }

            return String(run.status ?? 'queued').toUpperCase();
        },

        gameImportBadgeClass(run) {
            if (['pausing', 'paused', 'cancelling', 'cancelled'].includes(run.status)) {
                return this.gameImportStatusClass(run.status);
            }
            if (this.isDuplicatePbpRepairRun(run)) {
                return this.duplicatePbpRepairBadgeClass(run);
            }

            if (run.processing_started) {
                return this.gameImportStatusClass(run.status);
            }

            if (run.action === 'discover') {
                return this.discoveryBadgeClass(run);
            }

            return this.gameImportStatusClass(run.status);
        },

        isDuplicatePbpRepairRun(run) {
            return run?.action === 'repair'
                && ['duplicate_pbp', 'duplicate_pbp_rebuild'].includes(run?.payload?.repair);
        },

        isShotFactRun(run) {
            return run?.payload?.process_scope === 'shots';
        },

        isFaceoffFactRun(run) {
            return run?.payload?.process_scope === 'faceoffs';
        },

        isRefsStaffRun(run) {
            return run?.payload?.process_scope === 'refs_staff';
        },

        isFullPostProcessRun(run) {
            const payload = run?.payload ?? {};

            return Boolean(payload.post_process_enrichment_started_at);
        },

        isDuplicatePbpDedupeRun(run) {
            return run?.action === 'repair' && run?.payload?.repair === 'duplicate_pbp';
        },

        isDuplicatePbpRebuildRun(run) {
            return run?.action === 'repair' && run?.payload?.repair === 'duplicate_pbp_rebuild';
        },

        duplicatePbpRepairBadgeText(run) {
            const stage = run?.payload?.repair_stage ?? 'scanning';

            if (stage === 'ready') {
                return 'READY';
            }

            if (stage === 'queued') {
                return this.isDuplicatePbpRebuildRun(run) ? 'QUEUED' : 'DEDUPING';
            }

            if (stage === 'deduping') {
                return 'DEDUPING';
            }

            if (stage === 'rebuilding') {
                if (run?.status === 'completed') {
                    return 'COMPLETED';
                }

                return 'REBUILDING';
            }

            if (stage === 'completed') {
                return 'COMPLETED';
            }

            if (stage === 'failed' || run?.status === 'failed') {
                return 'FAILED';
            }

            return 'SCANNING';
        },

        duplicatePbpRepairBadgeClass(run) {
            const label = this.duplicatePbpRepairBadgeText(run);

            if (label === 'READY' || label === 'COMPLETED') {
                return 'bg-green-100 text-green-700';
            }

            if (label === 'FAILED') {
                return 'bg-red-100 text-red-700';
            }

            return 'bg-blue-100 text-blue-700';
        },

        gameImportStatusClass(status) {
            if (['pausing', 'paused'].includes(status)) {
                return 'bg-amber-100 text-amber-800';
            }
            if (['cancelling', 'cancelled'].includes(status)) {
                return 'bg-gray-200 text-gray-700';
            }
            if (status === 'completed') {
                return 'bg-green-100 text-green-700';
            }

            if (status === 'failed') {
                return 'bg-red-100 text-red-700';
            }

            if (status === 'running') {
                return 'bg-blue-100 text-blue-700';
            }

            return 'bg-gray-100 text-gray-700';
        },

        discoveryBadgeText(run) {
            if (['pausing', 'paused', 'cancelling', 'cancelled'].includes(run.status)) {
                return run.status.toUpperCase();
            }
            const progress = run.progress ?? {};
            const facts = run.facts ?? {};
            const status = this.gameImportSourceStatus(run);
            const failed = Number(progress.failed_stage_rows) || 0;
            const totalRows = Number(facts.total_stage_rows) || Number(progress.total_stage_rows) || 0;

            if (['pausing', 'paused', 'cancelling', 'cancelled'].includes(status)) {
                return status.toUpperCase();
            }
            if (failed > 0 || status === 'failed') {
                return 'FAILED';
            }

            if (status !== 'completed') {
                return 'DISCOVERING';
            }

            return totalRows > 0 ? 'READY' : 'COMPLETED';
        },

        discoveryBadgeClass(run) {
            const label = this.discoveryBadgeText(run);

            if (['READY', 'COMPLETED'].includes(label)) {
                return 'bg-green-100 text-green-700';
            }

            if (label === 'FAILED') {
                return 'bg-red-100 text-red-700';
            }

            return 'bg-blue-100 text-blue-700';
        },

        formatGameImportRange(run) {
            if (run.start_date === run.end_date) {
                return this.formatGameImportDate(run.start_date);
            }

            return `${this.formatGameImportDate(run.end_date)} - ${this.formatGameImportDate(run.start_date)}`;
        },

        formatGameImportDate(value) {
            if (!value) {
                return 'No date';
            }

            const parts = String(value).split('-').map((part) => Number(part));
            const date = parts.length === 3
                ? new Date(parts[0], parts[1] - 1, parts[2])
                : this.parseDate(value);

            if (!date || Number.isNaN(date.getTime())) {
                return String(value);
            }

            return date.toLocaleDateString(undefined, {
                month: 'short',
                day: 'numeric',
                year: 'numeric',
            });
        },

        gameImportProgressPercentage(run) {
            const progress = run.progress ?? {};
            const percentage = Number(progress.percentage);

            if (Number.isFinite(percentage) && percentage > 0) {
                return Math.max(0, Math.min(100, percentage));
            }

            return run.status === 'queued' ? 0 : 8;
        },

        gameImportProgressText(run) {
            if (run.action === 'season-sync') {
                return this.gameImportSeasonSyncProgressText(run);
            }

            if (run.action === 'schedule-refresh') {
                return this.gameImportScheduleRefreshSummaryText(run);
            }

            if (this.isDuplicatePbpRepairRun(run)) {
                return this.duplicatePbpRepairProgressText(run);
            }

            if (this.isFullPostProcessRun(run)) {
                return this.gameImportFullPostProcessSummaryText(run);
            }

            const progress = run.progress ?? {};
            const total = Number(progress.total_stage_rows) || 0;
            const completed = Number(progress.completed_stage_rows) || 0;
            const running = Number(progress.running_stage_rows) || 0;
            const skipped = Number(progress.skipped_stage_rows) || 0;
            const failed = Number(progress.failed_stage_rows) || 0;

            if (total === 0) {
                return 'Awaiting discovered pipeline rows';
            }

            return this.stageProgressText(completed, total, running, failed, skipped);
        },

        duplicatePbpRepairProgressText(run) {
            const payload = run?.payload ?? {};
            const stage = payload.repair_stage ?? 'scanning';
            const liveGames = Number(payload.live_duplicate_game_count) || 0;
            const liveRows = Number(payload.live_duplicate_row_count) || 0;
            const repairGames = Number(payload.repair_game_count) || liveGames;
            const repairRows = Number(payload.repair_duplicate_row_count) || liveRows;
            const affectedGames = Number(payload.affected_game_count) || 0;

            if (stage === 'ready') {
                if (this.isDuplicatePbpRebuildRun(run)) {
                    return `${this.formatNumber(affectedGames)} affected games ready to rebuild`;
                }

                if (repairGames === 0 && liveGames === 0) {
                    return 'No duplicate PBP rows found';
                }

                return `${this.formatNumber(repairGames || liveGames)} games · ${this.formatNumber(repairRows || liveRows)} duplicate rows`;
            }

            if (stage === 'rebuilding') {
                const progress = run.progress ?? {};
                const total = Number(progress.total_stage_rows) || 0;
                const completed = Number(progress.completed_stage_rows) || 0;
                const running = Number(progress.running_stage_rows) || 0;
                const skipped = Number(progress.skipped_stage_rows) || 0;
                const failed = Number(progress.failed_stage_rows) || 0;

                return total > 0
                    ? this.stageProgressText(completed, total, running, failed, skipped)
                    : 'Queueing affected game rebuilds';
            }

            if (stage === 'completed') {
                if (this.isDuplicatePbpRebuildRun(run)) {
                    return `${this.formatNumber(Number(payload.queued_rebuild_game_count) || affectedGames)} affected games rebuilt`;
                }

                return `${this.formatNumber(Number(payload.duplicate_rows_deleted) || 0)} duplicate rows removed · ${this.formatNumber(affectedGames)} affected games`;
            }

            if (stage === 'failed' || run?.status === 'failed') {
                return 'Duplicate PBP repair failed';
            }

            if (stage === 'deduping') {
                return 'Removing duplicate PBP rows';
            }

            if (stage === 'queued' && this.isDuplicatePbpRebuildRun(run)) {
                return 'Queueing affected game rebuilds';
            }

            if (stage === 'queued') {
                return 'Queueing duplicate row removal';
            }

            return 'Scanning play-by-play rows';
        },

        gameImportSeasonSyncProgressText(run) {
            const rows = Number(run.payload?.rows_upserted) || 0;
            const preparation = run.payload?.stats_cache;
            if (preparation?.status === 'failed') {
                return 'Stats cache preparation failed';
            }
            if (['queued', 'building'].includes(preparation?.status) && run.payload?.aggregation_completed_at) {
                const completed = Number(run.progress?.cache_completed) || 0;
                const total = Number(run.progress?.cache_total) || 0;
                return total > 0 ? `Preparing stats cache · ${completed} / ${total} reports` : 'Stats synced · cache preparation queued';
            }

            if (run.status === 'completed') {
                return `${this.formatNumber(rows)} season stat rows synced`;
            }

            if (run.status === 'failed') {
                return 'Season sync failed';
            }

            if (run.status === 'running') {
                return 'Syncing season stats';
            }

            return 'Season sync queued';
        },

        gameImportScheduleRefreshSummaryText(run) {
            const summary = run?.payload?.schedule_refresh ?? {};
            const total = Number(summary.dates) || Number(run?.date_count) || 0;
            const processed = Number(summary.dates_processed) || 0;
            const fetched = Number(summary.fetched) || 0;
            const inserted = Number(summary.inserted) || 0;
            const upserted = Number(summary.upserted) || 0;
            const failures = Array.isArray(summary.failed_dates) ? summary.failed_dates.length : 0;

            if (run?.status === 'completed') {
                return `${this.formatNumber(processed || total)} dates refreshed · ${this.formatNumber(fetched)} games fetched`;
            }

            if (run?.status === 'failed') {
                return `${this.formatNumber(processed)} / ${this.formatNumber(total)} dates checked · ${this.formatNumber(failures)} failed`;
            }

            if (run?.status === 'running') {
                return `${this.formatNumber(processed)} / ${this.formatNumber(total)} dates · ${this.formatNumber(inserted)} inserted · ${this.formatNumber(upserted)} upserted`;
            }

            return `${this.formatNumber(total)} dates queued`;
        },

        gameImportOnIceSummaryText(run) {
            const done = Number(run?.progress?.completed_stage_rows) || 0;
            const total = Number(run?.progress?.total_stage_rows) || 0;
            const skipped = Number(run?.payload?.on_ice_skipped_game_count) || 0;
            const sync = (run?.payload?.on_ice_season_sync_run_ids ?? []).length ? ' · Season Sync queued separately' : '';
            return `${this.formatNumber(done)} / ${this.formatNumber(total)} games rebuilt${skipped ? ` · ${this.formatNumber(skipped)} skipped (game or sources not ready)` : ''}${sync}`;
        },

        gameImportSummaryText(run) {
            if (run?.payload?.process_scope === 'on_ice') return this.gameImportOnIceSummaryText(run);
            if (this.isShotFactRun(run)) {
                return this.gameImportShotFactSummaryText(run);
            }

            if (this.isFaceoffFactRun(run)) {
                return this.gameImportFaceoffFactSummaryText(run);
            }

            if (this.isRefsStaffRun(run)) {
                return this.gameImportRefsStaffSummaryText(run);
            }

            if (this.isFullPostProcessRun(run)) {
                return this.gameImportFullPostProcessSummaryText(run);
            }

            if (run.action === 'discover' && !run.processing_started) {
                return this.discoveryFactsText(run);
            }

            return this.gameImportProgressText(run);
        },

        gameImportRunDetailText(run) {
            return run?.progress?.last_error
                || run?.last_error
                || '';
        },

        isGameImportRunCompacted(run) {
            return run?.status === 'completed'
                && run?.processing_started === true
                && !['failed_stage_rows', 'skipped_stage_rows', 'running_stage_rows', 'scheduled_stage_rows']
                    .some((key) => Number(run?.progress?.[key]) > 0)
                && this.gameImportGames(run).length === 0;
        },

        gameImportCompactSummaryText(run) {
            if (run?.payload?.process_scope === 'on_ice') return this.gameImportOnIceSummaryText(run);
            if (this.isShotFactRun(run)) {
                return this.gameImportShotFactSummaryText(run);
            }

            if (this.isFaceoffFactRun(run)) {
                return this.gameImportFaceoffFactSummaryText(run);
            }

            if (this.isRefsStaffRun(run)) {
                return this.gameImportRefsStaffSummaryText(run);
            }

            if (this.isFullPostProcessRun(run)) {
                return this.gameImportFullPostProcessSummaryText(run);
            }

            const games = Array.isArray(run?.games) ? run.games : [];
            const facts = run?.facts ?? {};
            const total = Number(facts.discovered_game_count) || games.length || 0;
            const failed = Number(facts.failed_game_count ?? games.filter((game) => Number(game?.failed_stage_rows) > 0).length);
            const skipped = Number(facts.skipped_game_count ?? games.filter((game) =>
                Number(game?.skipped_stage_rows) > 0 && Number(game?.failed_stage_rows) === 0
            ).length);
            const active = Number(facts.active_game_count ?? games.filter((game) =>
                this.gameImportGameProgressPercentage(game) < 100
                && Number(game?.failed_stage_rows) === 0
                && Number(game?.skipped_stage_rows) === 0
            ).length);

            return [
                `${this.formatNumber(total)} games`,
                `${this.formatNumber(active)} active`,
                `${this.formatNumber(skipped)} skipped`,
                `${this.formatNumber(failed)} failed`,
            ].join(' - ');
        },

        gameImportShotFactSummaryText(run) {
            const payload = run?.payload ?? {};
            const failed = Array.isArray(payload.shot_fact_failed_game_ids)
                ? payload.shot_fact_failed_game_ids.length
                : 0;
            const queued = Number(payload.shot_fact_game_count) || Number(run?.queued_jobs) || 0;
            const processable = Number(payload.shot_fact_processable_game_count) || queued;
            const processed = Number(payload.shot_fact_processed_game_count)
                || (run?.status === 'completed' ? Math.max(0, processable - failed) : 0);
            const noEligible = Number(payload.shot_fact_unprocessable_game_count) || Math.max(0, queued - processable);
            const progress = run?.progress;
            const parts = [
                progress?.total_stage_rows !== undefined
                    ? `${this.formatNumber(Number(progress.completed_stage_rows) || 0)} / ${this.formatNumber(Number(progress.total_stage_rows) || 0)} games processed`
                    : `${this.formatNumber(processed)} / ${this.formatNumber(processable)} processable games built`,
            ];

            if (noEligible > 0) {
                parts.push(`${this.formatNumber(noEligible)} no eligible attempts`);
            }

            if (failed > 0) {
                parts.push(`${this.formatNumber(failed)} failed`);
            }

            return parts.join(' · ');
        },

        gameImportFaceoffFactSummaryText(run) {
            const payload = run?.payload ?? {};
            const failed = Array.isArray(payload.faceoff_fact_failed_game_ids)
                ? payload.faceoff_fact_failed_game_ids.length
                : 0;
            const queued = Number(payload.faceoff_fact_game_count) || Number(run?.queued_jobs) || 0;
            const processed = Number(payload.faceoff_fact_processed_game_count)
                || (run?.status === 'completed' ? Math.max(0, queued - failed) : 0);
            const parts = [
                `${this.formatNumber(processed)} / ${this.formatNumber(queued)} games built`,
            ];

            if (failed > 0) {
                parts.push(`${this.formatNumber(failed)} failed`);
            }

            return parts.join(' · ');
        },

        gameImportRefsStaffSummaryText(run) {
            const payload = run?.payload ?? {};
            const failed = Array.isArray(payload.refs_staff_failed_game_ids)
                ? payload.refs_staff_failed_game_ids.length
                : 0;
            const queued = Number(payload.refs_staff_game_count) || Number(run?.queued_jobs) || 0;
            const processed = Number(payload.refs_staff_processed_game_count)
                || Number(run?.progress?.completed_stage_rows)
                || (run?.status === 'completed' ? Math.max(0, queued - failed) : 0);
            const assignmentGames = Number(payload.refs_staff_assignment_game_count) || 0;
            const parts = [
                `${this.formatNumber(processed)} / ${this.formatNumber(queued)} games checked`,
            ];

            if (assignmentGames > 0) {
                parts.push(`${this.formatNumber(assignmentGames)} with assignments`);
            }

            if (failed > 0) {
                parts.push(`${this.formatNumber(failed)} failed`);
            }

            return parts.join(' · ');
        },

        gameImportFullPostProcessSummaryText(run) {
            const payload = run?.payload ?? {};
            const failed = Array.isArray(payload.post_process_enrichment_failed_game_ids)
                ? payload.post_process_enrichment_failed_game_ids.length
                : 0;
            const queued = Number(payload.post_process_enrichment_game_count)
                || Number(payload.shot_fact_game_count)
                || Number(payload.faceoff_fact_game_count)
                || Number(payload.refs_staff_game_count)
                || 0;
            const shots = Number(payload.shot_fact_processed_game_count) || 0;
            const faceoffs = Number(payload.faceoff_fact_processed_game_count) || 0;
            const refsStaff = Number(payload.refs_staff_processed_game_count) || 0;
            const parts = [
                `Post-processing ${this.formatNumber(queued)} games`,
                `shots ${this.formatNumber(shots)}`,
                `faceoffs ${this.formatNumber(faceoffs)}`,
                `refs/staff ${this.formatNumber(refsStaff)}`,
            ];

            if (failed > 0) {
                parts.push(`${this.formatNumber(failed)} failed`);
            } else if (run?.status === 'failed') {
                parts.push('failed');
            }

            return parts.join(' · ');
        },

        gameImportAccordionId(run) {
            return `game-import-run-${run.id}-games`;
        },

        isGameImportRunExpanded(run) {
            return Boolean(this.gameImports.expandedRuns?.[run.id]);
        },

        toggleGameImportRun(run) {
            this.gameImports.expandedRuns = {
                ...this.gameImports.expandedRuns,
                [run.id]: !this.isGameImportRunExpanded(run),
            };
            if (this.isGameImportRunExpanded(run)) return this.loadGameImportGames(run);
        },

        async loadGameImportGames(run) {
            const previous = this.gameImports.runDetails[run.id];
            if (previous?.loading || !run.games_url) return;
            this.gameImports.runDetails[run.id] = { ...previous, loading: true, error: '', games: previous?.games ?? [] };
            try {
                const response = await fetch(run.games_url, { headers: { Accept: 'application/json' } });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message ?? 'Unable to load games');
                if (String(payload.run_id) !== String(run.id)) throw new Error('Unexpected game import response');
                this.gameImports.runDetails[run.id].games = payload.games ?? [];
            } catch (error) {
                this.gameImports.runDetails[run.id].error = error.message ?? 'Unable to load games';
            } finally {
                this.gameImports.runDetails[run.id].loading = false;
            }
        },

        sourceGapsAccordionId() {
            return 'game-import-source-gaps';
        },

        isGameImportSourceGapsExpanded() {
            return Boolean(this.gameImports.sourceGapsExpanded);
        },

        toggleGameImportSourceGaps() {
            this.gameImports.sourceGapsExpanded = !this.isGameImportSourceGapsExpanded();
        },

        gameImportSourceGapSummaryText(gap) {
            const count = Array.isArray(gap.sources) ? gap.sources.length : 0;

            return `${this.formatNumber(count)} ${count === 1 ? 'source' : 'sources'} missing`;
        },

        gameImportSourceGapGameIds() {
            const gaps = this.gameImports.sourceGaps?.items ?? [];

            return new Set(gaps.map((gap) => String(gap.game_id)));
        },

        isGameImportSourceGapGame(game) {
            return this.gameImportSourceGapGameIds().has(String(game?.game_id));
        },

        gameImportGames(run) {
            return this.gameImports.runDetails[run.id]?.games ?? (Array.isArray(run.games) ? run.games : []);
        },

        syncCompletedGameFadeState() {
            for (const timer of Object.values(this.gameImports.completedGameFadeTimers)) {
                clearInterval(timer);
            }

            this.gameImports.completedGameFadeTimers = {};
            this.gameImports.completedGameFadeSteps = {};
        },

        completedGameFadeClass() {
            return 'bg-green-500';
        },

        gameImportGameLabel(game) {
            if (game.away_team_abbrev && game.home_team_abbrev) {
                return `${game.away_team_abbrev} vs ${game.home_team_abbrev}`;
            }

            return game.game_id ?? "";
        },

        gameImportGameMeta(game) {
            if (!game.away_team_abbrev || !game.home_team_abbrev) {
                return this.formatGameImportDate(game.game_date);
            }

            return [game.game_id, this.formatGameImportDate(game.game_date)].filter(Boolean).join(" · ");
        },

        gameImportGameProgressPercentage(game) {
            const percentage = Number(game.percentage);

            if (Number.isFinite(percentage)) {
                return Math.max(0, Math.min(100, percentage));
            }

            const total = Number(game.total_stage_rows) || 0;
            const completed = Number(game.completed_stage_rows) || 0;

            const skipped = Number(game.skipped_stage_rows) || 0;

            return total > 0 ? Math.floor(((completed + skipped) / total) * 100) : 0;
        },

        gameImportGameProgressClass(game) {
            if (Number(game.failed_stage_rows) > 0) {
                return 'bg-red-500';
            }

            if (Number(game.skipped_stage_rows) > 0) {
                return 'bg-yellow-400';
            }

            const percentage = this.gameImportGameProgressPercentage(game);

            if (percentage >= 100) {
                return this.completedGameFadeClass(game);
            }

            if (percentage > 0 || Number(game.running_stage_rows) > 0) {
                return 'bg-indigo-600';
            }

            return 'bg-yellow-400';
        },

        gameImportGameProgressText(game) {
            const total = Number(game.total_stage_rows) || 0;
            const completed = Number(game.completed_stage_rows) || 0;
            const running = Number(game.running_stage_rows) || 0;
            const skipped = Number(game.skipped_stage_rows) || 0;
            const failed = Number(game.failed_stage_rows) || 0;

            if (total === 0) {
                return 'Awaiting stages';
            }

            return this.stageProgressText(completed, total, running, failed, skipped);
        },

        canRerunStoppedGameImport(game) {
            return Boolean(game?.game_id);
        },

        stageProgressText(completed, total, running, failed, skipped = 0) {
            const parts = [
                `${this.formatNumber(completed)} / ${this.formatNumber(total)} stages completed`,
                `${this.formatNumber(running)} active`,
            ];

            if (skipped > 0) {
                parts.push(`${this.formatNumber(skipped)} skipped`);
            }

            parts.push(`${this.formatNumber(failed)} failed`);

            return parts.join(' · ');
        },

        gameImportBlockedSources(game) {
            if (Array.isArray(game.blocked_sources)) {
                return game.blocked_sources;
            }

            if (!Array.isArray(game.source_statuses)) {
                return [];
            }

            return game.source_statuses.filter((source) => source.status && source.status !== 'available');
        },

        gameImportSourceStatusLabel(source) {
            const status = source?.status ?? 'unknown';
            const reason = source?.reason ? ` · ${source.reason}` : '';

            return `${source?.source ?? 'source'} ${status}${reason}`;
        },

        gameImportSourceStatus(run) {
            return run?.stored_status ?? run?.status ?? null;
        },

        canRebuildGameImportOnIce(run) {
            return Boolean(run?.id)
                && ['discover', 'process'].includes(run?.action)
                && ['completed', 'failed', 'cancelled'].includes(this.gameImportSourceStatus(run))
                && !this.gameImportProcessBusy(run);
        },

        canProcessGameImportRun(run) {
            if (!['completed', 'failed'].includes(this.gameImportSourceStatus(run))) {
                return false;
            }
            const discoveredGames = Number(run?.facts?.discovered_game_count || 0);
            const visibleGames = Array.isArray(run?.games) ? run.games.length : 0;

            return run?.action === 'discover'
                && !run.processing_started
                && !this.gameImports.processingRuns[run.id]
                && (
                    Number(run?.facts?.scheduled_stage_rows || 0) > 0
                    || discoveredGames > 0
                    || visibleGames > 0
                    || this.shouldReprocessGameImportRun(run)
                );
        },

        gameImportProcessButtonText(run) {
            return this.gameImportProcessBusy(run) ? 'Queuing...' : 'Process';
        },

        gameImportProcessKey(run, scope = 'full') {
            return scope === 'full' ? (run?.id ?? '__form__') : `${run?.id ?? 'unknown'}:${scope}`;
        },

        gameImportProcessBusy(run) {
            return this.gameImports.processingRuns[this.gameImportProcessKey(run, 'full')] === true
                || this.gameImports.processingRuns[this.gameImportProcessKey(run, 'shots')] === true
                || this.gameImports.processingRuns[this.gameImportProcessKey(run, 'faceoffs')] === true
                || this.gameImports.processingRuns[this.gameImportProcessKey(run, 'refs_staff')] === true
                || this.gameImports.processingRuns[this.gameImportProcessKey(run, 'on_ice')] === true;
        },

        isGameImportProcessMenuOpen(run) {
            return this.gameImports.processMenuRunId === run?.id;
        },

        toggleGameImportProcessMenu(run) {
            if (this.gameImportProcessBusy(run)) {
                return;
            }

            this.gameImports.processMenuRunId = this.isGameImportProcessMenuOpen(run) ? null : run.id;
        },

        closeGameImportProcessMenu(run = null) {
            if (!run || this.isGameImportProcessMenuOpen(run)) {
                this.gameImports.processMenuRunId = null;
            }
        },

        gameImportRerunKey(run, scope = 'full') {
            return `${run?.id ?? 'unknown'}:${scope}`;
        },

        gameImportRerunBusy(run) {
            return this.gameImports.rerunningRuns[this.gameImportRerunKey(run, 'full')] === true
                || this.gameImports.rerunningRuns[this.gameImportRerunKey(run, 'failed')] === true;
        },

        isGameImportRerunMenuOpen(run) {
            return this.gameImports.rerunMenuRunId === run?.id;
        },

        toggleGameImportRerunMenu(run) {
            if (!this.canRerunGameImportRun(run) || this.gameImportRerunBusy(run)) {
                return;
            }

            this.gameImports.rerunMenuRunId = this.isGameImportRerunMenuOpen(run) ? null : run.id;
        },

        closeGameImportRerunMenu(run = null) {
            if (!run || this.isGameImportRerunMenuOpen(run)) {
                this.gameImports.rerunMenuRunId = null;
            }
        },

        shouldReprocessGameImportRun(run) {
            return run?.action === 'discover'
                && !run.processing_started
                && Number(run?.facts?.discovered_game_count || 0) > 0
                && (
                    Number(run?.facts?.scheduled_stage_rows || 0) === 0
                    || Boolean(run?.payload?.rerun_from_run_id)
                    || Boolean(run?.payload?.rediscovered_from_run_id)
                );
        },

        canRerunGameImportRun(run) {
            if (['pausing', 'paused', 'cancelling'].includes(run?.status)) {
                return false;
            }
            if (!run?.id) {
                return false;
            }

            if (this.isDuplicatePbpRepairRun(run)) {
                return false;
            }

            if (run.action === 'season-sync') {
                return Boolean(run?.payload?.season);
            }

            return Boolean(run?.start_date) && Boolean(run?.end_date);
        },

        canRerunFailedOnlyGameImportRun(run) {
            return this.canRerunGameImportRun(run)
                && run.action !== 'season-sync'
                && Number(run?.facts?.failed_rerun_game_count || 0) > 0;
        },

        canDeleteGameImportRun(run) {
            return Boolean(run?.id) && ['completed', 'failed', 'cancelled'].includes(run?.status);
        },

        canControlGameImportRun(run, action) {
            if (!['discover', 'process'].includes(run?.action)) return false;
            const status = ['pausing', 'paused', 'cancelling', 'cancelled'].includes(run.status) ? run.status : (run.stored_status ?? run.status);
            if (action === 'pause') return ['queued', 'running'].includes(status);
            if (action === 'resume') return status === 'paused'
                || (status === 'failed' && run.action === 'process' && run?.payload?.process_scope === 'on_ice'
                    && !run.payload.on_ice_completed_at);
            return ['queued', 'running', 'pausing', 'paused', 'cancelling'].includes(status);
        },

        async controlGameImportRun(run, action) {
            if (!this.canControlGameImportRun(run, action) || this.gameImports.controllingRuns[run.id]) return;
            this.gameImports.controllingRuns = { ...this.gameImports.controllingRuns, [run.id]: action };
            this.gameImports.error = '';
            try {
                await this.sendGameImportRequest(`${this.gameImportDeleteUrl}/${run.id}/${action}`, {});
                await this.loadGameImports({ background: true });
            } catch (error) {
                this.gameImports.error = error.message ?? 'Unable to update this run.';
            } finally {
                const pending = { ...this.gameImports.controllingRuns };
                delete pending[run.id];
                this.gameImports.controllingRuns = pending;
            }
        },

        gameImportDeleteBusy(run) {
            return this.gameImports.deletingRuns[run?.id] === true;
        },

        canRunDuplicatePbpDedupe(run) {
            const payload = run?.payload ?? {};

            return this.isDuplicatePbpDedupeRun(run)
                && payload.repair_stage === 'ready'
                && !payload.dedupe_requested_at
                && !payload.dedupe_completed_at
                && !payload.repair_completed_at
                && (
                    Number(payload.repair_game_count || 0) > 0
                    || Number(payload.live_duplicate_game_count || 0) > 0
                );
        },

        canRunDuplicatePbpRebuild(run) {
            const payload = run?.payload ?? {};

            return this.isDuplicatePbpRebuildRun(run)
                && payload.repair_stage === 'ready'
                && !payload.rebuild_requested_at
                && !payload.rebuild_queued_at
                && !payload.repair_completed_at
                && Number(payload.affected_game_count || 0) > 0
                && Number(payload.queued_rebuild_game_count || 0) === 0;
        },

        discoveryFactsText(run) {
            const facts = run.facts ?? {};
            const discoveredGames = Number(facts.discovered_game_count) || 0;
            const selectedDates = Number(facts.selected_date_count) || Number(run.date_count) || 0;
            const scheduledRows = Number(facts.scheduled_stage_rows) || 0;

            if (discoveredGames === 0) {
                return `Checking ${this.formatNumber(selectedDates)} selected dates`;
            }

            return `${this.formatNumber(discoveredGames)} games · ${this.formatNumber(scheduledRows)} stages scheduled`;
        },

        discoveryStatusText(run) {
            return this.discoveryBadgeText(run);
        },

        scheduleGameImportPollIfNeeded() {
            this.stopGameImportPoll();

            if ((!this.gameImports.hasActiveRuns && !this.gameImports.statusRetryNeeded) || this.activeTab !== 'game-imports') {
                return;
            }

            this.gameImportPoller = setTimeout(() => {
                this.loadGameImports({ background: true });
            }, 5000);
        },

        stopGameImportPoll() {
            if (!this.gameImportPoller) {
                return;
            }

            clearTimeout(this.gameImportPoller);
            this.gameImportPoller = null;
        },

        /* -----------------------------
         * Players
         * --------------------------- */

        async loadPlayers() {
            const source = this.activeSource;
            const state = this.roster[source];

            if (
                (source === 'nhl' && !this.hasPlayerData) ||
                (source === 'fantrax' && !this.hasFantrax)
            ) {
                state.items = [];
                state.total = 0;
                state.page = 1;
                state.lastPage = 1;

                return;
            }

            state.loading = true;

            try {
                const params = new URLSearchParams({
                    page: state.page,
                    per_page: state.perPage,
                    source,
                });

                const toggle = state.toggle;

                if (source === 'nhl') {
                    params.set('all_players', toggle ? '1' : '0');
                } else {
                    params.set('nhl_matched', toggle ? '1' : '0');
                }

                if (state.filter.trim()) {
                    params.set('search', state.filter.trim());
                }

                const response = await fetch(`/admin/api/players?${params}`, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    throw new Error(`Failed to load players (${response.status})`);
                }

                const payload = await response.json();
                const meta = payload.meta ?? {};

                state.items = payload.data ?? [];
                state.total = meta.total ?? 0;
                state.page = meta.current_page ?? state.page;
                state.perPage = meta.per_page ?? state.perPage;
                state.lastPage =
                    meta.last_page ?? Math.max(1, Math.ceil(state.total / state.perPage));
            } catch (e) {
                console.error(e);
                state.items = [];
                state.total = 0;
                state.page = 1;
                state.lastPage = 1;
            } finally {
                state.loading = false;
            }
        },

        nextPage() {
            const state = this.roster[this.activeSource];

            if (state.page < state.lastPage) {
                state.page++;
                this.loadPlayers();
            }
        },

        previousPage() {
            const state = this.roster[this.activeSource];

            if (state.page > 1) {
                state.page--;
                this.loadPlayers();
            }
        },

        filterPlayers() {
            const state = this.roster[this.activeSource];
            state.page = 1;
            this.loadPlayers();
        },

        /* -----------------------------
         * Imports / Streams
         * --------------------------- */

        registerImportListeners() {
            if (!window.Echo || importListenersRegistered) {
                return;
            }

            importListenersRegistered = true;

            window.Echo
                .private('admin.imports')
                .listen('.admin.import.output', (payload) => {
                    const key = payload.source;
                    this.ensureStream(key);

                    const stream = this.streams[key];
                    stream.open = true;

                    if (payload.message?.trim()) {
                        stream.messages.unshift({
                            message: payload.message,
                            status: payload.status,
                            timestamp: payload.timestamp,
                        });
                    }

                    if (payload.status === 'started') {
                        stream.running = true;
                        this.scheduleImportProgressPoll(key);
                    }

                    if (payload.status === 'progress') {
                        stream.running = true;
                        this.refreshImportProgress(key);
                    }

                    if (payload.status === 'finished' || payload.status === 'failed') {
                        this.refreshImportProgress(key);
                    }
                })
                .listen('.players.available', (payload) => {
                    this.handlePlayersAvailable(payload?.source);
                })
                .listen('.admin.nhl-game-imports.updated', () => {
                    this.handleGameImportStatusUpdated();
                });
        },

        handleGameImportStatusUpdated() {
            if (this.activeTab === 'game-imports') {
                void this.loadGameImports({ background: true });
                void this.loadGameImportSourceGaps({ background: true });
            }

            if (this.activeTab === 'validations' || this.validationsLoaded) {
                void this.loadValidations({ force: true, background: true });
            }

            if (this.activeTab === 'shift-mismatches' || this.shiftMismatchesLoaded) {
                void this.loadShiftMismatches({ force: true, background: true });
            }
        },

        ensureStream(key) {
            if (!this.streams[key]) {
                this.streams[key] = {
                    messages: [],
                    open: false,
                    running: false,
                    importRun: null,
                    progress: null,
                };
            }
        },

        initializeImportStreams() {
            this.importItems.forEach((item) => {
                this.ensureStream(item.key);
                this.streams[item.key].progress = item.progress ?? null;
                this.streams[item.key].running = item.status === 'working';
                this.streams[item.key].importRun = {
                    status: item.status,
                    started_at: item.started_at,
                    finished_at: item.finished_at,
                    duration_seconds: item.duration_seconds,
                };

                if (this.streams[item.key].running) {
                    this.scheduleImportProgressPoll(item.key);
                }
            });
        },

        toggleStream(key) {
            this.ensureStream(key);
            this.streams[key].open = !this.streams[key].open;
        },

        async openLineupSources() {
            this.lineupSources.open = true;
            this.lineupSources.loading = true;
            this.lineupSources.error = '';
            try {
                const response = await fetch(this.lineupSourcesUrl, { headers: { Accept: 'application/json' } });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Could not load lineup sources.');
                this.lineupSources.items = payload.sources ?? [];
                this.lineupSources.teams = payload.teams ?? [];
            } catch (error) {
                this.lineupSources.error = error.message || 'Could not load lineup sources.';
            } finally {
                this.lineupSources.loading = false;
            }
        },

        closeLineupSources() {
            if (this.lineupSources.saving) return;
            this.lineupSources.open = false;
            this.cancelLineupSourceForm();
        },

        filteredLineupSources() {
            const query = this.lineupSources.query.trim().toLowerCase();
            const direction = this.lineupSources.direction === 'desc' ? -1 : 1;
            const value = (source) => {
                if (this.lineupSources.sort === 'handle') return source.handle ?? '';
                if (this.lineupSources.sort === 'teams') return source.teams?.filter((team) => team.active).map((team) => team.abbrev).join(',') ?? '';
                if (this.lineupSources.sort === 'followers') return Number(source.followers ?? -1);
                if (this.lineupSources.sort === 'status') return source.active ? 1 : 0;
                return source.name ?? '';
            };

            return this.lineupSources.items.filter((source) => !query || [
                source.name,
                source.handle,
                ...(source.teams ?? []).map((team) => team.abbrev),
            ].some((candidate) => String(candidate ?? '').toLowerCase().includes(query)))
                .sort((left, right) => String(value(left)).localeCompare(String(value(right)), undefined, { numeric: true }) * direction);
        },

        sortLineupSources(column) {
            if (this.lineupSources.sort === column) {
                this.lineupSources.direction = this.lineupSources.direction === 'asc' ? 'desc' : 'asc';
                return;
            }
            this.lineupSources.sort = column;
            this.lineupSources.direction = 'asc';
        },

        openLineupSourceForm(source = null) {
            this.lineupSources.editingId = source?.id ?? null;
            this.lineupSources.form = {
                name: source?.name ?? '',
                handle: source?.handle ?? '',
                team_ids: (source?.teams ?? []).filter((team) => team.active).map((team) => team.id),
            };
            this.lineupSources.formOpen = true;
            this.lineupSources.error = '';
        },

        cancelLineupSourceForm() {
            this.lineupSources.formOpen = false;
            this.lineupSources.editingId = null;
            this.lineupSources.form = { name: '', handle: '', team_ids: [] };
        },

        async saveLineupSource() {
            if (this.lineupSources.saving) return;
            this.lineupSources.saving = true;
            this.lineupSources.error = '';
            const id = this.lineupSources.editingId;
            try {
                const response = await fetch(id ? `${this.lineupSourcesUrl}/${id}` : this.lineupSourcesUrl, {
                    method: id ? 'PUT' : 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    },
                    body: JSON.stringify(this.lineupSources.form),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Could not save lineup source.');
                const index = this.lineupSources.items.findIndex((source) => source.id === payload.source.id);
                if (index === -1) this.lineupSources.items.push(payload.source);
                else this.lineupSources.items.splice(index, 1, payload.source);
                this.cancelLineupSourceForm();
            } catch (error) {
                this.lineupSources.error = error.message || 'Could not save lineup source.';
            } finally {
                this.lineupSources.saving = false;
            }
        },

        async deactivateLineupSource(source) {
            if (this.lineupSources.saving || !globalThis.confirm?.(`Deactivate @${source.handle} for every NHL team?`)) return;
            this.lineupSources.saving = true;
            this.lineupSources.error = '';
            try {
                const response = await fetch(`${this.lineupSourcesUrl}/${source.id}`, {
                    method: 'DELETE',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    },
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Could not deactivate lineup source.');
                const index = this.lineupSources.items.findIndex((item) => item.id === source.id);
                if (index !== -1) this.lineupSources.items.splice(index, 1, payload.source);
            } catch (error) {
                this.lineupSources.error = error.message || 'Could not deactivate lineup source.';
            } finally {
                this.lineupSources.saving = false;
            }
        },

        importScheduleSeconds(lane) {
            return Math.max(60, Math.min(86400, Math.floor(
                Number(lane.hours || 0) * 3600
                + Number(lane.minutes || 0) * 60
                + Number(lane.seconds || 0)
            )));
        },

        importScheduleLaneLabel(laneKey) {
            return {
                current: this.scheduleSettings.importKey === 'nhl-schedule-snapshots' ? 'Schedule refresh' : 'Current injuries',
                today: "Today's games",
                future: 'Future dates',
                within_two_hours: 'Within 2 hours of puck drop',
                outside_two_hours: 'Outside 2 hours of puck drop',
            }[laneKey] ?? laneKey;
        },

        schedulePreparationTimingText(importItem) {
            const seconds = Number(importItem?.schedule?.lanes?.current?.interval_seconds || 0);
            const time = importItem?.schedule?.timing?.daily_start_time;
            let clock = '';
            if (time) {
                const [hour, minute] = time.split(':').map(Number);
                clock = `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour < 12 ? 'AM' : 'PM'} Eastern`;
            }
            if (seconds === 86400 && clock) return `Daily at ${clock}`;
            const hours = Math.floor(seconds / 3600);
            const minutes = Math.floor((seconds % 3600) / 60);
            const remainder = seconds % 60;
            const duration = [hours ? `${hours}h` : '', minutes ? `${minutes}m` : '', remainder ? `${remainder}s` : ''].filter(Boolean).join(' ');
            return duration ? `Every ${duration}${clock ? ` from ${clock}` : ''}` : 'Frequency not configured';
        },

        schedulePreparationNextRunText(importItem) {
            if (!importItem?.schedule?.enabled) return 'Auto refresh off';
            const due = importItem.schedule.lanes?.current?.next_due_at;
            if (!due) return 'Next run: due now';
            const date = new Date(due);
            if (Number.isNaN(date.getTime())) return 'Next run unavailable';
            return `Next run: ${new Intl.DateTimeFormat('en-CA', {
                timeZone: 'America/Toronto', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true, timeZoneName: 'short',
            }).format(date)}`;
        },

        openImportScheduleSettings(importItem) {
            if (!importItem?.schedule?.lanes) return;

            const browserTimezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';

            this.scheduleSettings = {
                open: true,
                importKey: importItem.key,
                importLabel: importItem.label,
                lanes: Object.fromEntries(Object.entries(importItem.schedule.lanes).map(
                    ([laneKey, lane]) => [laneKey, {
                        hours: Number(lane.hours || 0),
                        minutes: Number(lane.minutes || 0),
                        seconds: Number(lane.seconds || 0),
                    }]
                )),
                timing: {
                    daily_start_time: importItem.schedule.timing?.daily_start_time ?? (['contracts', 'fantrax', 'nhl-schedule-snapshots'].includes(importItem.key) ? '' : '11:00'),
                    timezone: importItem.key === 'nhl-schedule-snapshots' ? 'America/Toronto' : (importItem.schedule.timing?.timezone || browserTimezone),
                    outside_mode: importItem.schedule.timing?.outside_mode ?? 'recurring',
                    within_two_hours_enabled: importItem.schedule.timing?.within_two_hours_enabled ?? true,
                },
            };
        },

        closeImportScheduleSettings() {
            this.scheduleSettings = {
                open: false,
                importKey: null,
                importLabel: '',
                lanes: {},
                timing: {},
            };
        },

        scheduleSettingsImport() {
            return this.importItems.find((item) => item.key === this.scheduleSettings.importKey) ?? null;
        },

        async saveImportScheduleSettings() {
            const importItem = this.scheduleSettingsImport();
            if (!importItem) return;

            const saved = await this.saveImportSchedule(
                importItem,
                importItem.schedule.enabled,
                this.scheduleSettings.lanes,
                this.scheduleSettings.timing
            );
            if (saved) this.closeImportScheduleSettings();
        },

        async saveImportSchedule(
            importItem,
            enabled = importItem.schedule?.enabled,
            lanes = importItem.schedule?.lanes,
            timing = importItem.schedule?.timing
        ) {
            if (!importItem.schedule_url || !importItem.schedule || importItem.schedule.saving) return;
            const previousEnabled = importItem.schedule.enabled;
            importItem.schedule.enabled = Boolean(enabled);
            importItem.schedule.saving = true;
            importItem.schedule.error = '';

            try {
                const intervals = Object.fromEntries(Object.entries(lanes).map(
                    ([key, lane]) => {
                        if (['contracts', 'fantrax'].includes(importItem.key)) {
                            const hours = Number(lane.hours);
                            if (!Number.isInteger(hours) || hours < 1 || hours > 596523) {
                                throw new Error('Frequency must be a whole number of hours between 1 and 596523.');
                            }
                            return [key, hours * 3600];
                        }
                        return [key, this.importScheduleSeconds(lane)];
                    }
                ));
                const body = { enabled: Boolean(enabled), intervals };
                if (['contracts', 'fantrax', 'nhl-schedule-snapshots'].includes(importItem.key)) {
                    body.timing = {
                        daily_start_time: timing?.daily_start_time || null,
                        timezone: timing?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
                    };
                }
                if (importItem.key === 'nhl-anticipated-lineups') {
                    body.timing = {
                        daily_start_time: timing?.daily_start_time ?? '11:00',
                        timezone: timing?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone ?? 'UTC',
                        outside_mode: timing?.outside_mode ?? 'recurring',
                        within_two_hours_enabled: Boolean(timing?.within_two_hours_enabled ?? true),
                    };
                }
                const response = await fetch(importItem.schedule_url, {
                    method: 'PUT',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    },
                    body: JSON.stringify(body),
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) throw new Error(payload.message || 'Could not save import schedule.');
                const hydratedSchedule = hydrateImportSchedules([{ schedule: payload.schedule }])[0].schedule;
                Object.assign(importItem.schedule, hydratedSchedule);
                return true;
            } catch (error) {
                importItem.schedule.enabled = previousEnabled;
                importItem.schedule.error = error.message || 'Could not save import schedule.';
                return false;
            } finally {
                importItem.schedule.saving = false;
            }
        },

        async startImport(key, action = null) {
            const config = this.importItems.find((i) => i.key === key);
            if (!config?.run_url) {
                return;
            }

            this.ensureStream(key);

            const stream = this.streams[key];
            stream.messages = [];
            stream.open = true;
            stream.running = true;
            stream.importRun = null;
            stream.progress = null;
            this.stopImportProgressPoll(key);

            try {
                const response = await fetch(config.run_url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document
                            .querySelector('meta[name="csrf-token"]')
                            ?.getAttribute('content'),
                    },
                    body: JSON.stringify(action ? { action } : {}),
                });

                if (!response.ok) {
                    throw new Error('Failed to start import');
                }

                const payload = await response.json();
                this.applyImportRun(key, payload.import_run);

                const imported = payload.import?.imported;
                if (imported !== undefined && imported !== null) {
                    stream.messages.unshift({
                        message: `${config.label ?? key} imported ${this.formatNumber(imported)} records`,
                        status: payload.import_run?.status ?? 'completed',
                        timestamp: new Date().toISOString(),
                    });
                }

                if (payload.import_run?.status === 'completed' || payload.import_run?.status === 'failed') {
                    stream.running = false;
                    this.stopImportProgressPoll(key);
                    return;
                }

                this.scheduleImportProgressPoll(key);
            } catch (e) {
                stream.messages.unshift({
                    message: e.message,
                    status: 'failed',
                    timestamp: new Date().toISOString(),
                });

                stream.running = false;
            }
        },

        async refreshFantraxLeagues() {
            if (!this.leagueRefreshUrl || this.fantraxLeagueRefresh.running) {
                return;
            }

            this.ensureStream('fantrax');

            const stream = this.streams.fantrax;
            stream.open = true;
            this.fantraxLeagueRefresh.running = true;
            stream.messages.unshift({
                message: 'Refreshing Fantrax leagues...',
                status: 'started',
                timestamp: new Date().toISOString(),
            });

            try {
                const response = await fetch(this.leagueRefreshUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document
                            .querySelector('meta[name="csrf-token"]')
                            ?.getAttribute('content'),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({}),
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(payload.message || 'Failed to refresh Fantrax leagues');
                }

                stream.messages.unshift({
                    message: payload.message || 'Fantrax league refresh queued.',
                    status: 'completed',
                    timestamp: new Date().toISOString(),
                });
            } catch (e) {
                stream.messages.unshift({
                    message: e.message,
                    status: 'failed',
                    timestamp: new Date().toISOString(),
                });
            } finally {
                this.fantraxLeagueRefresh.running = false;
            }
        },

        async refreshImportProgress(key, shouldContinue = true) {
            const config = this.importItems.find((i) => i.key === key);
            if (!config?.status_url) {
                return;
            }

            try {
                const response = await fetch(config.status_url, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    throw new Error('Failed to refresh import progress');
                }

                const payload = await response.json();
                if (key === 'nhl-schedule-snapshots' && payload.schedule && !config.schedule?.saving) {
                    const refreshed = hydrateImportSchedules([{ schedule: payload.schedule }])[0].schedule;
                    if (config.schedule) Object.assign(config.schedule, refreshed);
                    else config.schedule = refreshed;
                }
                const importRun = payload.import_run ?? null;
                this.applyImportRun(key, importRun);

                if (importRun?.status === 'working') {
                    this.scheduleImportProgressPoll(key);
                    return;
                }

                if (importRun?.status === 'completed' || importRun?.status === 'failed') {
                    this.streams[key].running = false;
                    this.stopImportProgressPoll(key);
                    return;
                }

                if (shouldContinue && this.streams[key]?.running) {
                    this.scheduleImportProgressPoll(key);
                }
            } catch (e) {
                console.error(e);

                if (shouldContinue && this.streams[key]?.running) {
                    this.scheduleImportProgressPoll(key, 5000);
                }
            }
        },

        scheduleImportProgressPoll(key, delay = 2000) {
            this.stopImportProgressPoll(key);

            this.progressPollers[key] = setTimeout(() => {
                this.refreshImportProgress(key);
            }, delay);
        },

        stopImportProgressPoll(key) {
            if (!this.progressPollers[key]) {
                return;
            }

            clearTimeout(this.progressPollers[key]);
            delete this.progressPollers[key];
        },

        applyImportRun(key, importRun) {
            if (!importRun) {
                return;
            }

            this.ensureStream(key);

            const progress = importRun.progress ?? null;
            this.streams[key].importRun = importRun;
            this.streams[key].progress = progress;
            this.streams[key].running = importRun.status === 'working';

            this.importItems = this.importItems.map((item) =>
                item.key === key
                    ? {
                          ...item,
                          status: importRun.status,
                          duration_seconds: importRun.duration_seconds,
                          started_at: importRun.started_at,
                          finished_at: importRun.finished_at,
                          last_run:
                              importRun.finished_at ??
                              importRun.started_at ??
                              item.last_run,
                          progress,
                      }
                    : item
            );
        },

        importProgress(key) {
            return this.streams[key]?.progress ?? null;
        },

        shouldShowImportProgress(key) {
            const progress = this.importProgress(key);

            return Boolean(progress) || this.streams[key]?.running === true;
        },

        importProgressPercentage(key) {
            const progress = this.importProgress(key);

            if (progress?.dynamic_total) {
                const status = this.streams[key]?.importRun?.status
                    ?? this.importItems.find((importConfig) => importConfig.key === key)?.status;
                const processed = Number(progress.processed_records) || 0;
                const estimate = this.importProgressEstimatedTotal(key);

                if (status === 'completed') {
                    return 100;
                }

                if (processed <= 0 || estimate <= 0) {
                    return this.streams[key]?.running ? 8 : 0;
                }

                return Math.min(92, Math.max(8, Math.floor((processed / estimate) * 100)));
            }

            if (progress?.percentage === null || progress?.percentage === undefined) {
                return this.streams[key]?.running ? 8 : 0;
            }

            return Math.max(0, Math.min(100, Number(progress.percentage) || 0));
        },

        importProgressText(key) {
            const progress = this.importProgress(key);
            const processed = progress?.processed_records ?? 0;
            const total = progress?.total_records;
            let text;

            if (progress?.dynamic_total) {
                const status = this.streams[key]?.importRun?.status
                    ?? this.importItems.find((importConfig) => importConfig.key === key)?.status;
                const estimate = this.importProgressEstimatedTotal(key);

                if (status === 'completed' && total) {
                    text = `${this.formatNumber(processed)} / ${this.formatNumber(total)} records`;
                } else if (estimate) {
                    text = `${this.formatNumber(processed)} / ~${this.formatNumber(estimate)} records`;
                } else {
                    text = `${this.formatNumber(processed)} records processed`;
                }
            } else if (total) {
                text = `${this.formatNumber(processed)} / ~${this.formatNumber(total)} records`;
            } else {
                text = `${this.formatNumber(processed)} records processed`;
            }

            return key === 'nhl-anticipated-lineups'
                ? `${text} ${this.importXUsageText(key)}`
                : text;
        },

        importXUsageText(key) {
            const progress = this.importProgress(key);
            const posts = Number(progress?.x_posts_viewed) || 0;
            const cost = Number(progress?.x_estimated_cost_usd) || 0;
            const postLabel = posts === 1 ? 'post' : 'posts';
            const decimals = cost > 0 && cost < 0.01 ? 3 : 2;

            return `(${this.formatNumber(posts)} ${postLabel}, $${cost.toFixed(decimals)})`;
        },

        importProgressEstimatedTotal(key) {
            const progress = this.importProgress(key);
            const discovered = Number(progress?.total_records) || 0;
            const processed = Number(progress?.processed_records) || 0;
            const status = this.streams[key]?.importRun?.status
                ?? this.importItems.find((importConfig) => importConfig.key === key)?.status;

            if (status === 'completed') {
                return Math.max(discovered, processed);
            }

            if (key === 'nhl') {
                return Math.max(processed, 2650);
            }

            return processed;
        },

        importProgressDetailText(key) {
            const progress = this.importProgress(key);

            if (!progress) {
                return 'Preparing import...';
            }

            const successful = progress.successful_records ?? 0;
            const failed = progress.failed_records ?? 0;
            const skipped = progress.skipped_records ?? 0;
            const elapsed = this.importElapsedText(key);
            const elapsedText = elapsed ? ` · elapsed ${elapsed}` : '';
            const successfulLabel = key === 'nhl-anticipated-lineups' ? 'lineups found' : 'imported';

            return `${this.formatNumber(successful)} ${successfulLabel}, ${this.formatNumber(failed)} failed, ${this.formatNumber(skipped)} skipped${elapsedText}`;
        },

        formatNumber(value) {
            return new Intl.NumberFormat().format(Number(value) || 0);
        },

        activitySummaryItems() {
            const summary = this.activityData?.summary ?? {};

            return [
                { key: 'events_24h', label: 'Events 24h', value: summary.events_24h },
                { key: 'events_7d', label: 'Events 7d', value: summary.events_7d },
                { key: 'visitors_24h', label: 'Visitors 24h', value: summary.visitors_24h },
                { key: 'sessions_24h', label: 'Sessions 24h', value: summary.sessions_24h },
                { key: 'anonymous_visitors', label: 'Anonymous', value: summary.anonymous_visitors },
                { key: 'linked_visitors', label: 'Linked', value: summary.linked_visitors },
            ];
        },

        activityEventMix() {
            return Object.entries(this.activityData?.events_by_name ?? {})
                .map(([name, count]) => ({ name, count: Number(count) || 0 }));
        },

        activityActor(item) {
            if (item?.user?.name) {
                return item.user.name;
            }

            if (item?.user?.email) {
                return item.user.email;
            }

            return 'Anonymous visitor';
        },

        formatDuration(seconds) {
            const total = Number(seconds) || 0;
            const minutes = Math.floor(total / 60);
            const remainder = total % 60;

            if (minutes <= 0) {
                return `${remainder}s`;
            }

            return `${minutes}m ${remainder}s`;
        },

        formatDateTime(value) {
            const date = this.parseDate(value);

            if (!date) {
                return 'Never';
            }

            return date.toLocaleString(undefined, {
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            });
        },

        userInitials(user) {
            const source = String(user?.name || user?.email || '').trim();

            if (!source) {
                return 'U';
            }

            const parts = source.split(/\s+/).filter(Boolean);
            const initials = parts.length > 1
                ? `${parts[0][0] ?? ''}${parts[1][0] ?? ''}`
                : source.slice(0, 2);

            return initials.toUpperCase();
        },

        presenceClass(user) {
            return {
                online: 'bg-green-50 text-green-700 ring-1 ring-green-600/20',
                recent: 'bg-amber-50 text-amber-700 ring-1 ring-amber-600/20',
                offline: 'bg-gray-50 text-gray-600 ring-1 ring-gray-200',
            }[user?.presence?.state] ?? 'bg-gray-50 text-gray-600 ring-1 ring-gray-200';
        },

        presenceDotClass(user) {
            return {
                online: 'bg-green-500',
                recent: 'bg-amber-500',
                offline: 'bg-gray-300',
            }[user?.presence?.state] ?? 'bg-gray-300';
        },

        formatUserLastSeen(user) {
            const date = this.parseDate(user?.last_seen_at);

            if (!date) {
                return 'Last online never';
            }

            return `Last online ${date.toLocaleString(undefined, {
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            })}`;
        },

        formatLastRun(key) {
            const item = this.importItems.find((importConfig) => importConfig.key === key);
            const date = this.parseDate(item?.last_run);

            if (!date) {
                return 'N/A';
            }

            return date.toLocaleString(undefined, {
                month: 'short', day: 'numeric', year: 'numeric',
                hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
            });
        },

        importElapsedText(key) {
            const importRun = this.streams[key]?.importRun
                ?? this.importItems.find((importConfig) => importConfig.key === key);

            if (!importRun) {
                return null;
            }

            const explicitDuration = Number(importRun.duration_seconds);
            if (explicitDuration > 0) {
                return this.formatDuration(explicitDuration);
            }

            const startedAt = this.parseDate(importRun.started_at);
            if (!startedAt) {
                return null;
            }

            return this.formatDuration((Date.now() - startedAt.getTime()) / 1000);
        },

        parseDate(value) {
            if (!value) {
                return null;
            }

            const normalized = typeof value === 'string' && value.includes(' ') && !value.includes('T')
                ? value.replace(' ', 'T')
                : value;
            const date = new Date(normalized);

            return Number.isNaN(date.getTime()) ? null : date;
        },

        formatSocialDate(date) {
            const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000));

            if (seconds < 60) {
                return 'just now';
            }

            if (seconds < 3600) {
                return `${Math.floor(seconds / 60)}m ago`;
            }

            if (seconds < 86400) {
                return `${Math.floor(seconds / 3600)}h ago`;
            }

            if (seconds < 172800) {
                return `yesterday at ${this.formatClockTime(date)}`;
            }

            return `${date.toLocaleDateString(undefined, {
                month: 'short',
                day: 'numeric',
            })} at ${this.formatClockTime(date)}`;
        },

        formatClockTime(date) {
            return date.toLocaleTimeString(undefined, {
                hour: 'numeric',
                minute: '2-digit',
            });
        },

        formatDuration(value) {
            const totalSeconds = Math.max(0, Math.floor(Number(value) || 0));
            const hours = Math.floor(totalSeconds / 3600);
            const minutes = Math.floor((totalSeconds % 3600) / 60);
            const seconds = totalSeconds % 60;

            if (hours > 0) {
                return `${hours}h ${String(minutes).padStart(2, '0')}m`;
            }

            if (minutes > 0) {
                return `${minutes}m ${String(seconds).padStart(2, '0')}s`;
            }

            return `${seconds}s`;
        },

        refreshImportMeta(key) {
            const importRun = this.streams[key]?.importRun;
            const lastRun = importRun?.finished_at ?? importRun?.started_at ?? null;

            this.importItems = this.importItems.map((item) =>
                item.key === key && lastRun ? { ...item, last_run: lastRun } : item
            );
        },

        handlePlayersAvailable(source) {
            if (!source) {
                return;
            }

            const wasNhlAvailable = this.hasPlayerData;
            const wasFantraxAvailable = this.hasFantrax;

            if (source === 'nhl') {
                this.hasPlayerData = true;
            }

            if (source === 'fantrax') {
                this.hasFantrax = true;
            }

            const tabUnavailable =
                (this.activeTab === 'nhl' && !this.hasPlayerData) ||
                (this.activeTab === 'fantrax' && !this.hasFantrax);

            if (tabUnavailable) {
                this.activeTab = 'triage';
                this.activeSource = source;
                this.roster[source].page = 1;
            }

            const isPlayersTab = this.activeTab === 'nhl' || this.activeTab === 'fantrax';

            if (
                isPlayersTab &&
                ((source === 'nhl' && !wasNhlAvailable) ||
                    (source === 'fantrax' && !wasFantraxAvailable) ||
                    tabUnavailable)
            ) {
                if (this.activeSource !== source) {
                    this.activeSource = source;
                    this.roster[source].page = 1;
                }

                this.loadPlayers();
            }
        },
    };
}
