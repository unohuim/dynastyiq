/** Page-local migration of the existing league roster/cap calculations and mutation contracts. */
export function createLeagueState(props, { nextTick, loadStats, notify, logosChanged, request = globalThis.fetch, signal, csrf = '' }) {
    const clone = value => value == null ? value : JSON.parse(JSON.stringify(value));
    const fetch = (url, options = {}) => request(url, { ...options, signal });
    return {
      teams: clone(props.teams ?? []),
      currentUserId: props.currentUserId,
      scoringCategories: clone(props.scoringCategories ?? []),
      scoringAlignmentCategories: clone(props.scoringAlignmentCategories ?? []),
      manualMappings: { ...(props.manualScoringMappings ?? {}) },
      availableStatFields: clone(props.availableStatFields ?? []),
      scoringMappingOptions: clone(props.scoringMappingOptions ?? []),
      scoringMappingQueries: {},
      scoringMappingOpen: {},
      searchPlayers: clone(props.searchPlayers ?? []),
      scoringSettingsUpdateUrl: clone(props.scoringSettingsUpdateUrl ?? ''),
      capSettingsUpdateUrl: clone(props.capSettingsUpdateUrl ?? ''),
      teamLogoSyncUrl: clone(props.teamLogoSyncUrl ?? ''),
      leagueShape: clone(props.leagueShape ?? []),
      leagueStatsPayloadUrl: clone(props.leagueStatsPayloadUrl ?? ''),
      leagueStatsPerspectives: clone(props.leagueStatsPerspectives ?? []),
      selectedLeagueStatsPerspective: clone(props.selectedLeagueStatsPerspective ?? null),
      playersPayloadUrl: clone(props.playersPayloadUrl ?? ''),
      playersFreeAgentsPayloadUrl: clone(props.playersFreeAgentsPayloadUrl ?? ''),
      capProjectionsUpdateUrl: clone(props.capProjectionsUpdateUrl ?? ''),
      isScoringFullyMapped: Boolean(props.isScoringFullyMapped),
      canShowLeagueStats: Boolean(props.canShowLeagueStats),
      customCap: Boolean(props.customCap),
      salaryCap: clone(props.salaryCap ?? null),
      salaryCapInput: String(props.salaryCap ?? ""),
      capLimitsBySeason: clone(props.capLimitsBySeason ?? {}),
      capLimitDrafts: clone(props.capLimitsBySeason ?? {}),
      capAdjustmentsByTeam: clone(props.capAdjustmentsByTeam ?? {}),
      maxActiveBuyouts: clone(props.maxActiveBuyouts ?? null),
      maxActiveRetentions: clone(props.maxActiveRetentions ?? null),
      maxActiveBuyoutsInput: String(props.maxActiveBuyouts ?? ""),
      maxActiveRetentionsInput: String(props.maxActiveRetentions ?? ""),
      buyoutExtraPayoutYear: Boolean(props.buyoutExtraPayoutYear),
      retentionExtraPayoutYear: Boolean(props.retentionExtraPayoutYear),
      leagueSettingsSource: clone(props.leagueSettingsSource ?? null),
      canEditLeagueSettings: clone(props.canEditLeagueSettings ?? null),
      fantraxContractCodes: clone(props.fantraxContractCodes ?? []),
      fantraxContractCodeDefinitions: clone(props.fantraxContractCodeDefinitions ?? {}),
      initialLeagueTab: 'teams',
      publicLockedTeamId: null,
      activeLeagueTab: 'teams',
      playerSearch: '',
      capView: 'sheet',
      capSettingsDrawerOpen: false,
      capAdjustmentDrawerOpen: false,
      capAdjustmentMode: 'create',
      capAdjustmentEditingId: '',
      capAdjustmentPlayerQuery: '',
      capAdjustmentPlayerOpen: false,
      capAdjustmentForm: {
        type: 'buyout',
        player_id: '',
        player_name: '',
        player_position: '',
        avatar_url: '',
        team_abbrev: '',
        percent: 50,
        start_season: '',
        end_season: '',
        payout_years: 1,
        values_by_season: {},
      },
      capAdjustmentOverrides: {},
      capShowLimitRows: false,
      capShowSummaryRows: false,
      savingCapProjection: false,
      capSortKey: '',
      capSortDirection: 'desc',
      playersPayloadLoaded: false,
      playersPayloadLoading: false,
      playersPayloadError: '',
      freeAgents: [],
      freeAgentsPayloadLoaded: false,
      freeAgentsPayloadLoading: false,
      freeAgentsPayloadError: '',
      capTeamId: '',
      capTeamLoading: false,
      capTeamError: '',
      settingsOpen: false,
      scoringAlignmentOpen: false,
      savingScoringAlignment: false,
      scoringAlignmentMessage: '',
      scoringAlignmentError: '',
      savingCapSettings: false,
      capSettingsMessage: '',
      capSettingsError: '',
      teamLogosSyncing: false,
      teamLogosMessage: '',
      teamLogosError: '',
      leagueStatsLoading: false,
      leagueStatsError: '',
      leagueStatsShell: null,
      leagueTeamStatsLoading: false,
      leagueTeamStatsError: '',
      leagueTeamStatsShell: null,

      scoringAlignmentStatusLabel(category){
        const status = String(category?.alignment_status ?? '').replaceAll('_', ' ');

        return status ? status : '';
      },
      scoringAlignmentStatusClass(category){
        const status = category?.alignment_status;

        if (status === 'unsupported') return 'bg-red-50 text-red-700';
        if (status === 'planned_derivation') return 'bg-amber-50 text-amber-700';
        if (status === 'ignored_deprecated') return 'bg-slate-100 text-slate-600';

        return 'bg-emerald-50 text-emerald-700';
      },
      normalizeScoringMappingKey(value){
        const key = String(value ?? '').trim();

        if (!key || key.includes(':')) return key;

        return `stat:${key}`;
      },
      categoryAutoMappingKey(category){
        if (category?.auto_mapping_key) return category.auto_mapping_key;
        if (category?.dictionary_provider_label) return `dictionary:fantrax:${category.dictionary_provider_label}`;
        if (category?.auto_stat_key) return `stat:${category.auto_stat_key}`;

        return '';
      },
      categorySelectedMappingKey(category){
        const id = String(category?.id ?? '');
        const manual = this.normalizeScoringMappingKey(this.manualMappings[id] ?? '');

        return manual || this.categoryAutoMappingKey(category);
      },
      scoringMappingOptionByKey(key){
        const normalized = this.normalizeScoringMappingKey(key);

        return (this.scoringMappingOptions || []).find((option) => option.key === normalized) ?? null;
      },
      scoringMappingDisplay(category){
        const option = this.scoringMappingOptionByKey(this.categorySelectedMappingKey(category));

        if (!option) return 'No mapped option';

        return option.type === 'dictionary' ? option.label : `${option.label} (${option.stat_key})`;
      },
      scoringMappingQuery(category){
        const id = String(category?.id ?? '');

        return this.scoringMappingQueries[id] ?? this.scoringMappingDisplay(category);
      },
      openScoringMappingCombobox(category){
        const id = String(category?.id ?? '');
        this.scoringMappingQueries[id] = this.scoringMappingDisplay(category);
        this.scoringMappingOpen[id] = true;
      },
      closeScoringMappingCombobox(category){
        const id = String(category?.id ?? '');
        this.scoringMappingOpen[id] = false;
        this.scoringMappingQueries[id] = this.scoringMappingDisplay(category);
      },
      scoringMappingFilteredOptions(category){
        const id = String(category?.id ?? '');
        const query = String(this.scoringMappingQueries[id] ?? '').toLowerCase().trim();
        const options = this.scoringMappingOptions || [];

        if (!query) return options.slice(0, 80);

        return options.filter((option) => {
          return [
            option.label,
            option.description,
            option.formula,
            option.stat_key,
            option.alignment_status,
            option.type,
          ].filter(Boolean).some((value) => String(value).toLowerCase().includes(query));
        }).slice(0, 80);
      },
      selectScoringMappingOption(category, option){
        const id = String(category?.id ?? '');
        const autoKey = this.categoryAutoMappingKey(category);

        if (option.key === autoKey) {
          delete this.manualMappings[id];
        } else {
          this.manualMappings[id] = option.key;
        }

        this.scoringMappingQueries[id] = option.type === 'dictionary' ? option.label : `${option.label} (${option.stat_key})`;
        this.scoringMappingOpen[id] = false;
      },
      clearScoringMappingOverride(category){
        const id = String(category?.id ?? '');
        delete this.manualMappings[id];
        this.scoringMappingQueries[id] = this.scoringMappingDisplay(category);
        this.scoringMappingOpen[id] = false;
      },
      scoringMappingOptionClass(option){
        const status = option?.alignment_status;

        if (status === 'unsupported') return 'text-red-700';
        if (status === 'planned_derivation') return 'text-amber-700';

        return 'text-slate-900';
      },
      scoringMappingOptionTitle(option){
        return [
          option?.label,
          option?.description,
          option?.formula,
          option?.stat_key,
          option?.alignment_status,
        ].filter(Boolean).join(' | ');
      },

      init(){
        this.activeLeagueTab = 'teams';
        const saved = this.readLeagueUiState();
        this.capView = this.validCapView(saved.capView);
        this.capShowLimitRows = Boolean(saved.capShowLimitRows);
        this.capShowSummaryRows = Number(saved.capSummaryRowsVersion || 0) >= 2
          ? Boolean(saved.capShowSummaryRows)
          : false;
        if (Number(saved.capSummaryRowsVersion || 0) < 2) {
          this.writeLeagueUiState({ capShowSummaryRows: false, capSummaryRowsVersion: 2 });
        }
      },
      leagueUiStateKey(){
        return `diq:league-ui:${String(props.activeLeague?.id ?? "")}`;
      },
      readLeagueUiState(){
        try {
          return JSON.parse(window.localStorage?.getItem(this.leagueUiStateKey()) || '{}') || {};
        } catch (error) {
          return {};
        }
      },
      writeLeagueUiState(patch){
        try {
          const current = this.readLeagueUiState();
          window.localStorage?.setItem(this.leagueUiStateKey(), JSON.stringify({
            ...current,
            ...patch,
            updatedAt: new Date().toISOString(),
          }));
        } catch (error) {
          // localStorage can be unavailable in private browsing or strict contexts.
        }
      },
      validLeagueTab(tab){
        return ['overview', 'matchup', 'draft', 'players', 'teams', 'cap', 'standings', 'activity'].includes(String(tab || '')) ? String(tab) : 'teams';
      },
      validCapView(view){
        if (this.publicLockedTeamId) return 'sheet';

        return ['sheet', 'adjustments', 'limits'].includes(String(view || '')) ? String(view) : 'sheet';
      },
      reloadMountedLeagueStats(){
        nextTick(() => {
          if (this.leagueStatsShell || this.activeLeagueTab === 'players') this.loadLeagueStats(true);
          if (this.leagueTeamStatsShell || this.activeLeagueTab === 'teams') this.loadLeagueTeamStats(true);
        });
      },
      leaguePoolLabel(){
        const scope = String(this.leagueShape?.player_pool_scope || '').trim();
        if (scope === 'division') return 'Division player pools';
        if (scope === 'league') return 'League-wide player pool';
        return '';
      },
      leagueDraftShapeLabel(){
        const shape = String(this.leagueShape?.draft_shape || '').trim();
        if (shape === 'division_scoped') return 'Division draft';
        if (shape === 'flat') return 'Flat draft';
        return '';
      },
      leagueShapeDivisionLabel(){
        const count = Number(this.leagueShape?.division_count || 0);
        if (count <= 0) return '';
        return `${count} ${count === 1 ? 'division' : 'divisions'}`;
      },
      leagueShapeSalaryLabel(){
        const source = String(this.leagueShape?.salary_source || '').trim();
        if (source === 'fantrax') return 'Fantrax salaries';
        return '';
      },
      hasLeagueShapeSummary(){
        return [
          this.leaguePoolLabel(),
          this.leagueDraftShapeLabel(),
          this.leagueShapeDivisionLabel(),
          this.leagueShapeSalaryLabel(),
        ].some(Boolean);
      },
      setCapView(view){
        this.capView = this.validCapView(view);
        this.writeLeagueUiState({ capView: this.capView });
      },
      toggleCapLimitRows(){
        this.capShowLimitRows = !this.capShowLimitRows;
        this.writeLeagueUiState({ capShowLimitRows: this.capShowLimitRows });
      },
      toggleCapSummaryRows(){
        this.capShowSummaryRows = !this.capShowSummaryRows;
        this.writeLeagueUiState({
          capShowSummaryRows: this.capShowSummaryRows,
          capSummaryRowsVersion: 2,
        });
      },

      // pick my team as default when possible
      i: (() => {
        const teams = clone(props.teams ?? []);
        const lockedTeamId = null;
        if (lockedTeamId) {
          const lockedIndex = teams.findIndex(t => String(t?.id || '') === String(lockedTeamId));
          if (lockedIndex !== -1) return lockedIndex;
        }
        const me = props.currentUserId;
        let idx = teams.findIndex(t => t?.owned_by_me === true);
        if (idx !== -1) return idx;
        idx = teams.findIndex(t => (t?.owner_user_ids || []).includes(me));
        return idx !== -1 ? idx : 0;
      })(),

      teamQuery: '',
      teamListOpen: false,
      get current(){ return this.teams[this.i] ?? null },
      get filteredPlayers(){
        const q = (this.playerSearch || '').toLowerCase().trim();
        const players = (q === '' || this.publicLockedTeamId) ? (this.current?.players ?? []) : (this.searchPlayers ?? []);

        if (q === '') return players;

        return players.filter(player => {
          const values = [
            player?.name,
            player?.first_name,
            player?.last_name,
            player?.position,
            player?.team_abbrev,
            this.eligibilityLabel(player),
          ];

          return values
            .filter(Boolean)
            .some(value => String(value).toLowerCase().includes(q));
        });
      },
      get filtered(){
        const q = (this.teamQuery || '').toLowerCase().trim();
        return (this.teams || [])
          .map((t, idx) => ({ t, idx }))
          .filter(o => !this.publicLockedTeamId || String(o.t?.id || '') === String(this.publicLockedTeamId))
          .filter(o => q === '' || (o.t.name || '').toLowerCase().includes(q));
      },
      shouldShowRosterSections(){
        return !this.playerSearch
          && this.current?.id !== '__all_players__'
          && this.current?.id !== '__free_agents__';
      },
      rosterRowClass(player){
        if (!this.shouldShowRosterSections()) return '';

        const slot = String(player?.roster_slot || '').trim().toUpperCase();
        const status = String(player?.roster_status || '').trim().toLowerCase();

        if (player?.roster_group === 'minor') return 'bg-blue-50';
        if (status === 'ir' || ['IR', 'IR+'].includes(slot)) return 'bg-red-100';
        if (['bench', 'reserve'].includes(status) || ['BN', 'BEN', 'BENCH', 'RES', 'RESERVE'].includes(slot)) return 'bg-yellow-100';

        return '';
      },
      select(idx){
        if (this.publicLockedTeamId && String(this.teams[idx]?.id || '') !== String(this.publicLockedTeamId)) return;
        this.i = idx;
        this.teamQuery = this.teams[idx]?.name ?? '';
        this.playerSearch = '';
        this.teamListOpen = false;
      },
      async openLeagueTab(tab, persist = true){
        this.activeLeagueTab = this.validLeagueTab(tab);

        if (persist) {
          this.writeLeagueUiState({ activeTab: this.activeLeagueTab });
        }

        if (this.activeLeagueTab === 'players') {
          if (this.canShowLeagueStats) {
            nextTick(() => this.loadLeagueStats());
            return;
          }

          await this.loadPlayersPayload();
          return;
        }

        if (this.activeLeagueTab === 'teams') {
          if (this.canShowLeagueStats) {
            nextTick(() => this.loadLeagueTeamStats());
            return;
          }

          await this.loadPlayersPayload();
          return;
        }

        if (this.activeLeagueTab === 'cap') {
          await this.loadPlayersPayload(false, false);
        }
      },
      resetSelectedTeamIndex(){
        if (this.publicLockedTeamId) {
          const idx = (this.teams || []).findIndex(t => String(t?.id || '') === String(this.publicLockedTeamId));
          this.i = idx !== -1 ? idx : 0;
          return;
        }

        const me = props.currentUserId;
        let idx = (this.teams || []).findIndex(t => t?.owned_by_me === true);
        if (idx !== -1) {
          this.i = idx;
          return;
        }

        idx = (this.teams || []).findIndex(t => (t?.owner_user_ids || []).includes(me));
        this.i = idx !== -1 ? idx : 0;
      },
      defaultCapTeamId(){
        if (this.publicLockedTeamId) {
          return String(this.publicLockedTeamId);
        }

        const team = (this.teams || []).find(team => team?.owned_by_me === true)
          || (this.teams || []).find(team => (team?.owner_user_ids || []).includes(this.currentUserId))
          || null;

        return String(team?.id || '');
      },
      ensureCapTeamSelection(preferredId = ''){
        const selectableIds = (this.teams || [])
          .filter(team => !['__all_players__', '__free_agents__'].includes(String(team?.id || '')))
          .map(team => String(team.id));
        const preferred = String(preferredId || '');

        if (preferred && selectableIds.includes(preferred)) {
          this.capTeamId = preferred;
          return;
        }

        if (this.capTeamId && selectableIds.includes(String(this.capTeamId))) return;

        this.capTeamId = this.defaultCapTeamId() || selectableIds[0] || '';
      },
      async loadPlayersPayload(force = false, hydrateFreeAgents = true){
        if (!force && this.playersPayloadLoaded) return true;
        if (this.playersPayloadLoading || !this.playersPayloadUrl) return false;

        this.playersPayloadLoading = true;
        this.playersPayloadError = '';

        try {
          const response = await fetch(this.playersPayloadUrl, {
            headers: {
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
            },
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not load players.');
          }

          this.teams = (payload.teams ?? []).map(team => ({ ...(props.teams ?? []).find(item => String(item.id) === String(team.id)), ...team }));
          this.leagueShape = payload.leagueShape ?? this.leagueShape;
          this.searchPlayers = [];
          this.canShowLeagueStats = Boolean(payload.canShowLeagueStats ?? this.canShowLeagueStats);
          this.isScoringFullyMapped = Boolean(payload.isScoringFullyMapped ?? this.isScoringFullyMapped);
          this.customCap = Boolean(payload.customCap ?? this.customCap);
          this.salaryCap = payload.salaryCap ?? this.salaryCap;
          this.salaryCapInput = this.salaryCap ? String(this.salaryCap) : '';
          this.capLimitsBySeason = { ...(payload.capLimitsBySeason ?? this.capLimitsBySeason) };
          this.capLimitDrafts = { ...this.capLimitsBySeason };
          this.capAdjustmentsByTeam = { ...(payload.capAdjustmentsByTeam ?? this.capAdjustmentsByTeam) };
          this.maxActiveBuyouts = payload.maxActiveBuyouts ?? this.maxActiveBuyouts;
          this.maxActiveRetentions = payload.maxActiveRetentions ?? this.maxActiveRetentions;
          this.maxActiveBuyoutsInput = this.maxActiveBuyouts !== null && this.maxActiveBuyouts !== undefined ? String(this.maxActiveBuyouts) : '';
          this.maxActiveRetentionsInput = this.maxActiveRetentions !== null && this.maxActiveRetentions !== undefined ? String(this.maxActiveRetentions) : '';
          this.buyoutExtraPayoutYear = Boolean(payload.buyoutExtraPayoutYear ?? this.buyoutExtraPayoutYear);
          this.retentionExtraPayoutYear = Boolean(payload.retentionExtraPayoutYear ?? this.retentionExtraPayoutYear);
          this.leagueSettingsSource = payload.leagueSettingsSource ?? this.leagueSettingsSource;
          this.canEditLeagueSettings = Boolean(payload.canEditLeagueSettings ?? this.canEditLeagueSettings);
          this.fantraxContractCodes = payload.fantraxContractCodes ?? this.fantraxContractCodes;
          this.fantraxContractCodeDefinitions = { ...(payload.fantraxContractCodeDefinitions ?? this.fantraxContractCodeDefinitions) };
          this.leagueStatsPayloadUrl = payload.leagueStatsPayloadUrl ?? this.leagueStatsPayloadUrl;
          this.leagueStatsPerspectives = Array.isArray(payload.leagueStatsPerspectives)
            ? payload.leagueStatsPerspectives
            : this.leagueStatsPerspectives;
          this.selectedLeagueStatsPerspective = payload.selectedLeagueStatsPerspective
            ?? this.selectedLeagueStatsPerspective;
          this.playersFreeAgentsPayloadUrl = payload.playersFreeAgentsPayloadUrl ?? this.playersFreeAgentsPayloadUrl;
          this.applyDeferredTeams();
          this.resetSelectedTeamIndex();
          this.ensureCapTeamSelection(this.publicLockedTeamId);
          this.playersPayloadLoaded = true;
          if (hydrateFreeAgents) {
            nextTick(() => this.loadFreeAgentsPayload());
          }

          return true;
        } catch (error) {
          this.playersPayloadError = error?.message || 'Could not load players.';

          return false;
        } finally {
          this.playersPayloadLoading = false;
        }
      },
      realTeams(){
        return (this.teams || []).filter(team => !['__all_players__', '__free_agents__'].includes(String(team?.id || '')));
      },
      rosteredPlayers(){
        return this.realTeams()
          .flatMap(team => Array.isArray(team?.players) ? team.players : []);
      },
      combinedPlayers(){
        const players = [...this.rosteredPlayers(), ...(this.freeAgents || [])];
        const byId = new Map();

        players.forEach(player => {
          if (!player?.id || byId.has(player.id)) return;
          byId.set(player.id, player);
        });

        return Array.from(byId.values())
          .sort((a, b) => String(a?.name || '').localeCompare(String(b?.name || '')));
      },
      applyDeferredTeams(){
        const selectedId = String(this.current?.id || '');
        const allPlayers = this.combinedPlayers();
        const freeAgents = this.freeAgents || [];
        const realTeams = this.realTeams();

        this.teams = [
          {
            id: '__all_players__',
            name: 'All Players',
            owner_avatar_url: null,
            owner_avatar_urls: [],
            owned_by_me: false,
            owner_user_ids: [],
            players: allPlayers,
          },
          ...realTeams,
          {
            id: '__free_agents__',
            name: 'Free Agents',
            owner_avatar_url: null,
            owner_avatar_urls: [],
            owned_by_me: false,
            owner_user_ids: [],
            players: freeAgents,
          },
        ];

        if (selectedId) {
          const nextIndex = this.teams.findIndex(team => String(team?.id || '') === selectedId);
          if (nextIndex !== -1) this.i = nextIndex;
        }

        if (!this.freeAgentsPayloadLoaded) {
          this.searchPlayers = allPlayers;
        }
      },
      async loadFreeAgentsPayload(force = false){
        if (!force && this.freeAgentsPayloadLoaded) return true;
        if (this.freeAgentsPayloadLoading || !this.playersFreeAgentsPayloadUrl) return false;

        this.freeAgentsPayloadLoading = true;
        this.freeAgentsPayloadError = '';

        try {
          const response = await fetch(this.playersFreeAgentsPayloadUrl, {
            headers: {
              'Accept': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
            },
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not load free agents.');
          }

          this.freeAgents = Array.isArray(payload.freeAgents) ? payload.freeAgents : [];
          this.searchPlayers = Array.isArray(payload.searchPlayers) ? payload.searchPlayers : this.combinedPlayers();
          this.freeAgentsPayloadLoaded = true;
          this.applyDeferredTeams();

          return true;
        } catch (error) {
          this.freeAgentsPayloadError = error?.message || 'Could not load free agents.';

          return false;
        } finally {
          this.freeAgentsPayloadLoading = false;
        }
      },
      eligibilityLabel(player){
        const raw = player?.eligibility;
        const values = Array.isArray(raw)
          ? raw
          : (typeof raw === 'object' && raw !== null ? Object.values(raw).flat() : [raw]);
        const hidden = new Set(['F', 'UTIL', 'UTILS', 'UTILITY', 'UTL', 'W/R/T']);
        const positions = values
          .filter(Boolean)
          .map(value => String(value).trim())
          .filter(value => value !== '')
          .filter(value => !hidden.has(value.toUpperCase()));

        return positions.length ? positions.join('/') : (player?.position || '');
      },
      contractTypeCode(player){
        const contract = player?.fantasy_contract_code || null;

        return String(contract?.code || contract?.prefix || '').trim().toUpperCase();
      },
      contractTypeTitle(player){
        const contract = player?.fantasy_contract_code || null;
        const code = String(contract?.code || '').trim().toUpperCase();
        const label = String(contract?.label || '').trim();

        return [code, label].filter(Boolean).join(' - ');
      },
      rosterPlaceholderLabel(player){
        const slot = String(player?.roster_slot || '').trim();

        return slot ? `Open ${slot}` : 'Open slot';
      },
      playerInitials(player){
        const name = player?.name || [player?.first_name, player?.last_name].filter(Boolean).join(' ') || '';
        return name
          .trim()
          .split(/\s+/)
          .filter(Boolean)
          .slice(0, 2)
          .map(part => part.slice(0, 1).toUpperCase())
          .join('') || 'DI';
      },
      get capTeam(){
        const selected = String(this.capTeamId || '');

        return (this.teams || []).find(team => String(team?.id || '') === selected)
          || (this.teams || []).find(team => team?.owned_by_me === true)
          || (this.teams || []).find(team => (team?.owner_user_ids || []).includes(this.currentUserId))
          || null;
      },
      get capTeamOptions(){
        return (this.teams || []).filter(team => !['__all_players__', '__free_agents__'].includes(String(team?.id || '')));
      },
      async changeCapTeam(event){
        const nextTeamId = String(event?.target?.value || '');
        const previousTeamId = String(this.capTeamId || '');

        if (!nextTeamId || nextTeamId === previousTeamId || this.capTeamLoading) {
          event.target.value = previousTeamId;
          return;
        }

        this.capTeamLoading = true;
        this.capTeamError = '';

        const loaded = await this.loadPlayersPayload(true, false);

        if (!loaded) {
          event.target.value = previousTeamId;
          this.capTeamError = this.playersPayloadError || 'Could not load team cap data.';
          this.capTeamLoading = false;
          return;
        }

        this.ensureCapTeamSelection(nextTeamId);
        event.target.value = this.capTeamId;
        this.capTeamLoading = false;
      },
      teamOwnerAvatarUrls(team){
        if (Array.isArray(team?.owner_avatar_urls) && team.owner_avatar_urls.length > 0) {
          return team.owner_avatar_urls.filter(Boolean).slice(0, 3);
        }

        return team?.owner_avatar_url ? [team.owner_avatar_url] : [];
      },
      hasTeamOwnerAvatars(team){
        return this.teamOwnerAvatarUrls(team).length > 0;
      },
      get capSeasonColumns(){
        const seasons = new Map();
        const currentSeasonKey = this.currentCapSeasonKey();

        if (this.customCap) {
          const maxYearsRemaining = Math.max(1, ...(this.capTeam?.players || [])
            .map(player => Number(player?.fantasy_contract_code?.years_remaining || 0))
            .filter(value => Number.isFinite(value) && value > 0));

          return Array.from({ length: maxYearsRemaining }, (_, index) => {
            const startYear = Math.floor(currentSeasonKey / 10000) + index;
            const seasonKey = (startYear * 10000) + startYear + 1;

            return {
              key: String(seasonKey),
              label: this.capSeasonLabel(seasonKey),
              sort: seasonKey,
            };
          });
        }

        (this.capTeam?.players || []).forEach(player => {
          (player?.contract?.seasons || []).forEach(season => {
            const key = season?.season_key ?? season?.label;
            const sort = Number(season?.season_key || key || 0);

            if (key === null || key === undefined || key === '') return;
            if (sort > 0 && sort < currentSeasonKey) return;

            seasons.set(String(key), {
              key: String(key),
              label: season?.label || String(key),
              sort,
            });
          });
        });

        Object.keys(this.capLimitsBySeason || {}).forEach(key => {
          const sort = Number(key || 0);

          if (sort > 0 && sort >= currentSeasonKey) {
            seasons.set(String(key), {
              key: String(key),
              label: this.capSeasonLabel(key),
              sort,
            });
          }
        });

        Object.keys(this.capAdjustmentTotals()).forEach(key => {
          const sort = Number(key || 0);

          if (sort > 0 && sort >= currentSeasonKey) {
            seasons.set(String(key), {
              key: String(key),
              label: this.capSeasonLabel(key),
              sort,
            });
          }
        });

        Object.values(this.capTeam?.cap_contract_projections || {}).forEach(playerProjection => {
          Object.keys(playerProjection?.seasons || {}).forEach(key => {
            const sort = Number(key || 0);

            if (sort > 0 && sort >= currentSeasonKey) {
              seasons.set(String(key), {
                key: String(key),
                label: this.capSeasonLabel(key),
                sort,
              });
            }
          });
        });

        return Array.from(seasons.values()).sort((a, b) => a.sort - b.sort);
      },
      get capPlayers(){
        const positionOrder = { C: 10, LW: 20, RW: 30, D: 40, G: 50 };

        return [...(this.capTeam?.players || [])]
          .map(player => ({
            ...player,
            cap_position_key: this.capPositionKey(player),
            cap_group_order: player?.roster_group === 'minor' ? 1 : 0,
          }))
          .sort((a, b) => {
            if (a.cap_group_order !== b.cap_group_order) return a.cap_group_order - b.cap_group_order;

            if (this.capSortKey) {
              const sortResult = this.capSortValue(a, this.capSortKey, positionOrder) > this.capSortValue(b, this.capSortKey, positionOrder)
                ? 1
                : (this.capSortValue(a, this.capSortKey, positionOrder) < this.capSortValue(b, this.capSortKey, positionOrder) ? -1 : 0);

              if (sortResult !== 0) {
                return this.capSortDirection === 'asc' ? sortResult : -sortResult;
              }
            }

            const posDiff = (positionOrder[a.cap_position_key] || 90) - (positionOrder[b.cap_position_key] || 90);
            if (posDiff !== 0) return posDiff;

            return String(a.name || '').localeCompare(String(b.name || ''));
          });
      },
      get capDisplayRows(){
        const rows = [];

        this.capPlayers.forEach((player, index) => {
          if (player.cap_group_order === 1 && this.capPlayers?.[index - 1]?.cap_group_order !== 1) {
            rows.push({
              type: 'group',
              id: 'group-minors',
              label: 'Minors',
              player: {},
            });
          }

          rows.push({
            type: 'player',
            id: `player-${player.id}`,
            player,
          });
        });

        return rows;
      },
      get hasCustomCapSalaryData(){
        return (this.capTeam?.players || []).some(player => Number(player?.fantasy_salary?.cap_hit || 0) > 0);
      },
      get capTotals(){
        const totals = {};

        this.capSeasonColumns.forEach(column => {
          totals[column.key] = this.capPlayers.reduce((sum, player) => {
            if (player?.roster_group === 'minor') return sum;

            const season = this.capSeasonForPlayer(player, column.key);
            const value = Number(season?.cap_hit || 0);
            const projection = this.capProjectionForPlayer(player, column.key);
            const projectedValue = season ? 0 : Number(projection?.projected_cap_hit || projection?.projected_aav || 0);

            return sum
              + (Number.isFinite(value) ? value : 0)
              + (Number.isFinite(projectedValue) ? projectedValue : 0);
          }, 0);
        });

        return totals;
      },
      get capProjectionTotals(){
        const totals = {};

        this.capSeasonColumns.forEach(column => {
          totals[column.key] = this.capPlayers.reduce((sum, player) => {
            if (player?.roster_group === 'minor') return sum;
            if (this.capSeasonForPlayer(player, column.key)) return sum;

            const projection = this.capProjectionForPlayer(player, column.key);
            const value = Number(projection?.projected_cap_hit || projection?.projected_aav || 0);

            return sum + (Number.isFinite(value) ? value : 0);
          }, 0);
        });

        return totals;
      },
      get capSpaceTotals(){
        const totals = {};
        const adjustments = this.capAdjustmentTotals();

        this.capSeasonColumns.forEach(column => {
          const ceiling = this.capCeilingForSeason(column.key);
          const capHit = Number(this.capTotals[column.key] || 0);
          const adjustmentHit = Number(adjustments[column.key] || 0);

          totals[column.key] = Number.isFinite(ceiling) && ceiling > 0 ? ceiling - capHit - adjustmentHit : null;
        });

        return totals;
      },
      capPositionKey(player){
        const eligibility = this.capEligibilityValues(player);
        const raw = String(player?.position || '').toUpperCase();

        if (player?.is_goalie || raw === 'G') return 'G';
        if (eligibility.includes('C')) return 'C';
        if (eligibility.includes('LW') || eligibility.includes('L')) return 'LW';
        if (eligibility.includes('RW') || eligibility.includes('R')) return 'RW';
        if (eligibility.includes('D')) return 'D';
        if (eligibility.includes('G')) return 'G';
        if (raw === 'C') return 'C';
        if (raw === 'LW' || raw === 'L') return 'LW';
        if (raw === 'RW' || raw === 'R') return 'RW';
        if (raw.includes('D')) return 'D';

        return raw || '-';
      },
      capPositionLabel(player){
        const values = this.capEligibilityValues(player);
        const visible = values.filter(value => !['F', 'UTIL', 'UTILS', 'UTILITY', 'UTL', 'W/R/T'].includes(value));

        return visible.length ? visible.join('/') : this.capPositionKey(player);
      },
      capEligibilityValues(player){
        const raw = player?.eligibility;
        const values = Array.isArray(raw)
          ? raw
          : (typeof raw === 'object' && raw !== null ? Object.values(raw).flat() : [raw]);

        return values
          .filter(Boolean)
          .map(value => String(value).trim().toUpperCase())
          .filter(value => value !== '');
      },
      capSeasonForPlayer(player, key){
        if (this.customCap) {
          const currentSeasonKey = String(this.currentCapSeasonKey());
          const salary = player?.fantasy_salary || null;
          const yearsRemaining = Number(player?.fantasy_contract_code?.years_remaining || 0);
          const seasonOffset = this.capCustomSeasonOffset(key);
          const coveredYears = Number.isFinite(yearsRemaining) && yearsRemaining > 0 ? yearsRemaining : 1;

          // Fantrax custom salaries repeat through the parsed remaining contract term.
          if (seasonOffset < 0 || seasonOffset >= coveredYears || !salary?.cap_hit) return null;

          return {
            season_key: Number(key || currentSeasonKey),
            label: this.capSeasonLabel(key || currentSeasonKey),
            cap_hit: Number(salary.cap_hit || 0),
            cap_hit_label: salary.label || this.capMoney(salary.cap_hit),
          };
        }

        return (player?.contract?.seasons || []).find(season => String(season?.season_key ?? season?.label ?? '') === String(key)) || null;
      },
      capProjectionForPlayer(player, key){
        if (this.customCap || !player?.id || this.capSeasonForPlayer(player, key)) return null;

        return this.capTeam?.cap_contract_projections?.[String(player.id)]?.seasons?.[String(key)] || null;
      },
      capProjectionEditValue(player, key){
        const projection = this.capProjectionForPlayer(player, key);
        const value = Number(projection?.projected_cap_hit || projection?.projected_aav || 0);

        if (!Number.isFinite(value) || value <= 0) return '';

        return String(value / 1000000).replace(/\.0+$/, '');
      },
      isFirstCapProjectionSeason(player, key){
        const seasons = this.capTeam?.cap_contract_projections?.[String(player?.id || '')]?.seasons || {};
        const keys = Object.keys(seasons)
          .map(value => Number(value || 0))
          .filter(value => Number.isFinite(value) && value > 0)
          .sort((a, b) => a - b);

        return keys.length > 0 && keys[0] === Number(key || 0);
      },
      normalizedCapExpiryStatus(player){
        const status = String(player?.contract?.expiry_status || '').trim().toUpperCase();

        if (status.includes('RFA')) return 'RFA';
        if (status.includes('UFA')) return 'UFA';

        return '';
      },
      isExpiredContractProjectionCandidate(player){
        const status = this.normalizedCapExpiryStatus(player);
        const lastSeasonKey = Number(player?.contract?.last_season_key || 0);
        const currentSeasonKey = Number(this.currentCapSeasonKey());

        if (!['UFA', 'RFA'].includes(status) || !lastSeasonKey || lastSeasonKey >= currentSeasonKey) return false;

        return !(player?.contract?.seasons || []).some(season => Number(season?.season_key || 0) >= currentSeasonKey);
      },
      capExpiryStatusBadge(player){
        const status = this.normalizedCapExpiryStatus(player);
        if (!['UFA', 'RFA'].includes(status)) return null;
        if (!this.capTeam?.cap_contract_projections?.[String(player?.id || '')] && !this.isExpiredContractProjectionCandidate(player)) return null;

        return {
          label: status,
          className: status === 'RFA'
            ? 'bg-indigo-50 text-indigo-700 ring-indigo-200'
            : 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        };
      },
      capExpiryBadge(player, key){
        if (this.customCap) return null;

        const status = this.normalizedCapExpiryStatus(player);

        if (!['RFA', 'UFA'].includes(status)) return null;

        const columnKey = Number(key || 0);
        const lastSeasonKey = Number(player?.contract?.last_season_key || 0);

        if (!columnKey || !lastSeasonKey || columnKey <= lastSeasonKey) return null;

        const futureColumns = this.capSeasonColumns
          .map(column => Number(column.key || 0))
          .filter(seasonKey => seasonKey > lastSeasonKey)
          .sort((a, b) => a - b);

        if (futureColumns[0] !== columnKey) return null;

        return {
          label: status,
          className: status === 'RFA'
            ? 'bg-indigo-50 text-indigo-700 ring-indigo-200'
            : 'bg-emerald-50 text-emerald-700 ring-emerald-200',
        };
      },
      async saveCapProjection(player, key, value){
        if (!this.capProjectionsUpdateUrl || this.savingCapProjection || !this.capTeam?.platform_team_record_id || !player?.id) return;

        this.savingCapProjection = true;
        this.capSettingsMessage = '';
        this.capSettingsError = '';

        try {
          const response = await fetch(this.capProjectionsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({
              platform_team_id: this.capTeam.platform_team_record_id,
              projections: [{
                player_id: player.id,
                season_key: Number(key),
                projected_aav: value,
              }],
            }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save cap projection.');
          }

          this.capTeam.cap_contract_projections = { ...(payload.projections || {}) };
          this.capSettingsMessage = payload.message || 'Cap projections saved.';
        } catch (error) {
          this.capSettingsError = error?.message || 'Could not save cap projection.';
        } finally {
          this.savingCapProjection = false;
        }
      },
      capCustomSeasonOffset(key){
        const currentSeasonKey = Number(this.currentCapSeasonKey());
        const seasonKey = Number(key || 0);

        if (!Number.isFinite(currentSeasonKey) || !Number.isFinite(seasonKey) || seasonKey <= 0) return -1;

        return Math.floor(seasonKey / 10000) - Math.floor(currentSeasonKey / 10000);
      },
      capSortValue(player, key, positionOrder){
        if (key === 'player') return String(player?.name || '').toLowerCase();
        if (key === 'position') return Number(positionOrder[player?.cap_position_key] || 90);
        if (key === 'age') return Number(player?.age || 0);
        if (key.startsWith('season:')) {
          const seasonKey = key.slice(7);
          const season = this.capSeasonForPlayer(player, seasonKey);
          const projection = this.capProjectionForPlayer(player, seasonKey);

          return Number(season?.cap_hit || projection?.projected_cap_hit || projection?.projected_aav || 0);
        }

        return '';
      },
      setCapSort(key){
        if (this.capSortKey === key) {
          this.capSortDirection = this.capSortDirection === 'desc' ? 'asc' : 'desc';
          return;
        }

        this.capSortKey = key;
        this.capSortDirection = 'desc';
      },
      capSortIndicator(key){
        if (this.capSortKey !== key) return '';

        return this.capSortDirection === 'desc' ? '↓' : '↑';
      },
      currentCapSeasonKey(){
        const now = new Date();
        const year = now.getFullYear();
        // Fantrax custom salary seasons turn over on July 1.
        const startsThisYear = now.getMonth() >= 6;
        const startYear = startsThisYear ? year : year - 1;

        return (startYear * 10000) + startYear + 1;
      },
      capSeasonLabel(seasonKey){
        const value = String(seasonKey || '');

        if (value.length >= 8) {
          const startYear = Number(value.slice(0, 4));
          const endYear = Number(value.slice(4, 8));

          if (Number.isFinite(startYear) && Number.isFinite(endYear)) {
            return `${startYear}-${String(endYear).slice(-2)}`;
          }
        }

        return value;
      },
      capMoney(value){
        const number = Number(value || 0);

        if (!Number.isFinite(number) || number === 0) return '-';

        return `${number < 0 ? '-' : ''}$${(Math.abs(number) / 1000000).toFixed(2)}M`;
      },
      capSpaceMoney(value){
        if (value === null || value === undefined) return '-';

        const number = Number(value);

        if (!Number.isFinite(number)) return '-';

        const sign = number < 0 ? '-' : '';

        return `${sign}$${(Math.abs(number) / 1000000).toFixed(2)}M`;
      },
      applyCapSettingsPayload(payload){
        this.customCap = Boolean(payload.customCap ?? this.customCap);
        this.salaryCap = payload.salaryCap ?? this.salaryCap;
        this.salaryCapInput = this.salaryCap ? String(this.salaryCap) : '';
        this.capLimitsBySeason = { ...(payload.capLimitsBySeason ?? this.capLimitsBySeason) };
        this.capLimitDrafts = { ...this.capLimitsBySeason };
        this.capAdjustmentsByTeam = { ...(payload.capAdjustmentsByTeam ?? this.capAdjustmentsByTeam) };
        this.maxActiveBuyouts = payload.maxActiveBuyouts ?? this.maxActiveBuyouts;
        this.maxActiveRetentions = payload.maxActiveRetentions ?? this.maxActiveRetentions;
        this.maxActiveBuyoutsInput = this.maxActiveBuyouts !== null && this.maxActiveBuyouts !== undefined ? String(this.maxActiveBuyouts) : '';
        this.maxActiveRetentionsInput = this.maxActiveRetentions !== null && this.maxActiveRetentions !== undefined ? String(this.maxActiveRetentions) : '';
        this.buyoutExtraPayoutYear = Boolean(payload.buyoutExtraPayoutYear ?? this.buyoutExtraPayoutYear);
        this.retentionExtraPayoutYear = Boolean(payload.retentionExtraPayoutYear ?? this.retentionExtraPayoutYear);
        this.leagueSettingsSource = payload.leagueSettingsSource ?? this.leagueSettingsSource;
        this.canEditLeagueSettings = Boolean(payload.canEditLeagueSettings ?? this.canEditLeagueSettings);
        this.fantraxContractCodes = payload.fantraxContractCodes ?? this.fantraxContractCodes;
        this.fantraxContractCodeDefinitions = { ...(payload.fantraxContractCodeDefinitions ?? this.fantraxContractCodeDefinitions) };
      },
      async saveCapSettingsPayload(extraPayload, successMessage = 'Cap settings saved.'){
        if (!this.capSettingsUpdateUrl || this.savingCapSettings) return false;

        this.savingCapSettings = true;
        this.capSettingsMessage = '';
        this.capSettingsError = '';

        try {
          const response = await fetch(this.capSettingsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({
              custom_cap: this.customCap,
              ...extraPayload,
            }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save cap settings.');
          }

          this.applyCapSettingsPayload(payload);
          this.capSettingsMessage = successMessage;

          return true;
        } catch (error) {
          this.capSettingsError = error?.message || 'Could not save cap settings.';

          return false;
        } finally {
          this.savingCapSettings = false;
        }
      },
      capSeasonKeys(count = 10){
        const current = Number(this.currentCapSeasonKey());
        const startYear = Math.floor(current / 10000);

        return Array.from({ length: count }, (_, index) => {
          const year = startYear + index;

          return String((year * 10000) + year + 1);
        });
      },
      get capLimitRows(){
        return this.capSeasonKeys(10).map(key => ({
          key,
          label: this.capSeasonLabel(key),
          floor: this.capLimitDrafts?.[key]?.floor ?? null,
          ceiling: this.capLimitDrafts?.[key]?.ceiling ?? null,
        }));
      },
      setCapLimitValue(seasonKey, field, value){
        const key = String(seasonKey || '');
        const existing = this.capLimitDrafts?.[key] ?? {};

        this.capLimitDrafts = {
          ...this.capLimitDrafts,
          [key]: {
            ...existing,
            [field]: value,
          },
        };
      },
      syncCapLimitInputs(){
        // Vue inputs already commit into the page-owned drafts; no DOM scraping.
        return { ...(this.capLimitDrafts || {}) };
      },
      async saveCapLimits(){
        const syncedLimits = this.syncCapLimitInputs();

        const saved = await this.saveCapSettingsPayload({
          salary_cap: this.salaryCapInput,
          cap_limits_by_season: syncedLimits,
        }, 'Cap limits saved.');

        if (saved) {
          this.capLimitDrafts = { ...this.capLimitsBySeason };
        }
      },
      async saveCapRuleLimits(){
        const buyouts = String(this.maxActiveBuyoutsInput || '').trim();
        const retentions = String(this.maxActiveRetentionsInput || '').trim();

        await this.saveCapSettingsPayload({
          max_active_buyouts: buyouts === '' ? null : Number(buyouts),
          max_active_retentions: retentions === '' ? null : Number(retentions),
          buyout_extra_payout_year: Boolean(this.buyoutExtraPayoutYear),
          retention_extra_payout_year: Boolean(this.retentionExtraPayoutYear),
        }, 'Cap options saved.');
      },
      capLimitForSeason(seasonKey, field){
        const value = this.capLimitsBySeason?.[String(seasonKey)]?.[field] ?? null;

        return Number(value || 0) > 0 ? Number(value) : null;
      },
      capCeilingForSeason(seasonKey){
        return this.capLimitForSeason(seasonKey, 'ceiling') ?? (Number(this.salaryCap || 0) > 0 ? Number(this.salaryCap) : null);
      },
      capFloorForSeason(seasonKey){
        return this.capLimitForSeason(seasonKey, 'floor');
      },
      get capTeamAdjustments(){
        const teamId = String(this.capTeamId || '');
        const rows = this.capAdjustmentsByTeam?.[teamId] ?? [];

        return Array.isArray(rows) ? rows : [];
      },
      capAdjustmentCount(type){
        return this.capTeamAdjustments.filter(row => String(row?.type || '') === type).length;
      },
      capAdjustmentLimit(type){
        return type === 'buyout' ? this.maxActiveBuyouts : this.maxActiveRetentions;
      },
      capAdjustmentUsageLabel(type){
        const limit = this.capAdjustmentLimit(type);
        const count = this.capAdjustmentCount(type);
        const label = type === 'buyout' ? 'Buyouts' : 'Retentions';

        return `${label}: ${count}${limit !== null && limit !== undefined && limit !== '' ? ` / ${limit}` : ''}`;
      },
      capAdjustmentUsageClass(type){
        const limit = Number(this.capAdjustmentLimit(type));

        if (!Number.isFinite(limit) || limit <= 0) return 'text-slate-600 ring-slate-200';

        return this.capAdjustmentCount(type) > limit
          ? 'text-red-700 ring-red-200'
          : 'text-slate-600 ring-slate-200';
      },
      capAdjustmentTotals(){
        const totals = {};

        this.capTeamAdjustments.forEach(adjustment => {
          Object.entries(adjustment?.values_by_season || {}).forEach(([seasonKey, value]) => {
            totals[seasonKey] = Number(totals[seasonKey] || 0) + Number(value || 0);
          });
        });

        return totals;
      },
      capAdjustmentValue(adjustment, seasonKey){
        return Number(adjustment?.values_by_season?.[String(seasonKey)] || 0);
      },
      normalizedCapAdjustmentValuesForSave(){
        const sign = this.capAdjustmentForm.type === 'retention' && Number(this.capAdjustmentForm.percent || 0) < 0 ? -1 : 1;
        const values = {};

        Object.entries(this.capAdjustmentForm.values_by_season || {}).forEach(([seasonKey, value]) => {
          const numericValue = Number(value || 0);

          if (!Number.isFinite(numericValue) || numericValue === 0) return;

          values[seasonKey] = this.capAdjustmentForm.type === 'buyout'
            ? Math.abs(Math.round(numericValue))
            : sign * Math.abs(Math.round(numericValue));
        });

        return values;
      },
      capAdjustmentTypeLabel(type){
        return String(type || '') === 'retention' ? 'Retention' : 'Buyout';
      },
      capAdjustmentPlayerLabel(player){
        const name = String(player?.name || player?.player_name || '').trim();
        const position = String(player?.position || player?.player_position || '').trim();

        return position ? `${name}, ${position}` : name;
      },
      capAdjustmentInitials(player){
        return this.playerInitials({
          name: player?.name || player?.player_name || '',
          first_name: player?.first_name || '',
          last_name: player?.last_name || '',
        });
      },
      playerHasCurrentOrFutureContract(player){
        const currentSeason = Number(this.currentCapSeasonKey());

        if (this.customCap) {
          return this.capSeasonKeys(10).some(key => {
            const season = this.capAdjustmentSeasonBasisForPlayer(player, key);

            return Number(season?.season_key || 0) >= currentSeason && Number(season?.cap_hit || 0) > 0;
          });
        }

        return (player?.contract?.seasons || []).some(season => {
          const seasonKey = Number(season?.season_key || 0);
          const capHit = Number(season?.cap_hit || 0);

          return seasonKey >= currentSeason && capHit > 0;
        });
      },
      capAdjustmentSeasonBasisForPlayer(player, key){
        if (!player || !key) return null;

        const season = this.customCap
          ? this.capSeasonForPlayer(player, key)
          : (player?.contract?.seasons || []).find(row => String(row?.season_key ?? row?.label ?? '') === String(key));
        const capHit = Number(season?.cap_hit || 0);

        if (!Number.isFinite(capHit) || capHit <= 0) return null;

        return {
          key: String(season?.season_key || key),
          season_key: Number(season?.season_key || key),
          label: season?.label || this.capSeasonLabel(key),
          cap_hit: capHit,
          cap_hit_label: season?.cap_hit_label || this.capMoney(capHit),
        };
      },
      capAdjustmentCurrentCapLabel(player){
        const season = this.capAdjustmentSeasonBasisForPlayer(player, String(this.currentCapSeasonKey()));

        return season?.cap_hit_label || player?.contract?.current_cap_hit_label || '-';
      },
      capAdjustmentPlayerCandidates(){
        const query = String(this.capAdjustmentPlayerQuery || '').toLowerCase().trim();
        const teamPlayers = this.realTeams()
          .flatMap(team => Array.isArray(team?.players) ? team.players : []);
        const playersById = new Map();

        [...teamPlayers, ...(this.freeAgents || [])]
          .filter(player => player?.type !== 'empty')
          .filter(player => this.playerHasCurrentOrFutureContract(player))
          .forEach(player => {
            const id = String(player?.id || '');
            if (id) playersById.set(id, player);
          });

        const players = Array.from(playersById.values());

        if (!query) return players.slice(0, 40);

        return players.filter(player => [
          player?.name,
          player?.team_abbrev,
          player?.position,
        ].filter(Boolean).some(value => String(value).toLowerCase().includes(query))).slice(0, 40);
      },
      capPlayerById(playerId){
        const id = Number(playerId || 0);

        return this.realTeams()
          .flatMap(team => Array.isArray(team?.players) ? team.players : [])
          .concat(this.freeAgents || [])
          .find(player => Number(player?.id || 0) === id) || null;
      },
      capAdjustmentSelectedPlayer(){
        return this.capPlayerById(this.capAdjustmentForm.player_id) || null;
      },
      openCapAdjustmentDrawer(adjustment = null){
        if (adjustment) {
          this.capAdjustmentMode = 'edit';
          this.capAdjustmentEditingId = String(adjustment.id || '');
          const existingYears = Number(adjustment.payout_years || 0);
          this.capAdjustmentForm = {
            type: String(adjustment.type || 'buyout'),
            player_id: String(adjustment.player_id || ''),
            player_name: String(adjustment.player_name || ''),
            player_position: String(adjustment.player_position || ''),
            avatar_url: String(adjustment.avatar_url || ''),
            team_abbrev: String(adjustment.team_abbrev || ''),
            percent: Number(adjustment.percent || 50),
            start_season: String(adjustment.start_season || ''),
            end_season: String(adjustment.end_season || ''),
            payout_years: existingYears > 0 ? existingYears : 1,
            values_by_season: { ...(adjustment.values_by_season || {}) },
          };
          this.capAdjustmentOverrides = Object.fromEntries(Object.keys(this.capAdjustmentForm.values_by_season || {}).map(key => [key, true]));
          this.capAdjustmentPlayerQuery = this.capAdjustmentForm.player_name;
        } else {
          const firstSeason = this.capSeasonKeys(1)[0] || '';
          this.capAdjustmentMode = 'create';
          this.capAdjustmentEditingId = '';
          this.capAdjustmentForm = {
            type: 'buyout',
            player_id: '',
            player_name: '',
            player_position: '',
            avatar_url: '',
            team_abbrev: '',
            percent: 50,
            start_season: firstSeason,
            end_season: '',
            payout_years: 1,
            values_by_season: {},
          };
          this.capAdjustmentOverrides = {};
          this.capAdjustmentPlayerQuery = '';
        }

        this.capAdjustmentPlayerOpen = false;
        this.capAdjustmentDrawerOpen = true;
        this.loadFreeAgentsPayload();
        this.normalizeCapAdjustmentPayoutYears();
        this.recalculateCapAdjustmentValues(false);
      },
      selectCapAdjustmentPlayer(player){
        this.capAdjustmentForm.player_id = String(player?.id || '');
        this.capAdjustmentForm.player_name = String(player?.name || '');
        this.capAdjustmentForm.player_position = String(player?.position || '');
        this.capAdjustmentForm.avatar_url = String(player?.avatar_url || '');
        this.capAdjustmentForm.team_abbrev = String(player?.team_abbrev || '');
        this.capAdjustmentPlayerQuery = this.capAdjustmentForm.player_name;
        this.capAdjustmentPlayerOpen = false;
        this.setCapAdjustmentPayoutYearsToFullTerm();
        this.recalculateCapAdjustmentValues(false);
      },
      clearCapAdjustmentPlayer(){
        this.capAdjustmentForm.player_id = '';
        this.capAdjustmentForm.player_name = '';
        this.capAdjustmentForm.player_position = '';
        this.capAdjustmentForm.avatar_url = '';
        this.capAdjustmentForm.team_abbrev = '';
        this.capAdjustmentForm.values_by_season = {};
        this.capAdjustmentOverrides = {};
        this.capAdjustmentPlayerQuery = '';
        this.capAdjustmentPlayerOpen = true;
      },
      capAdjustmentSeasonOptions(){
        const keys = new Set(this.capSeasonKeys(10));
        const player = this.capPlayerById(this.capAdjustmentForm.player_id);

        (player?.contract?.seasons || []).forEach(season => {
          const key = String(season?.season_key || '');
          if (key) keys.add(key);
        });

        Object.keys(this.capAdjustmentForm.values_by_season || {}).forEach(key => {
          if (key) keys.add(key);
        });

        return Array.from(keys).sort().map(key => ({
          key,
          label: this.capSeasonLabel(key),
        }));
      },
      nextCapSeasonKey(key){
        const seasonKey = Number(key || 0);

        if (!Number.isFinite(seasonKey) || seasonKey <= 0) return '';

        const startYear = Math.floor(seasonKey / 10000) + 1;

        return String((startYear * 10000) + startYear + 1);
      },
      capAdjustmentRemainingSeasonRows(){
        const player = this.capAdjustmentSelectedPlayer();
        const currentSeason = Number(this.currentCapSeasonKey());
        const sourceRows = this.customCap
          ? this.capSeasonKeys(10).map(key => this.capAdjustmentSeasonBasisForPlayer(player, key))
          : (player?.contract?.seasons || []).map(season => this.capAdjustmentSeasonBasisForPlayer(player, String(season?.season_key || '')));

        return sourceRows
          .filter(Boolean)
          .filter(row => row.key && row.season_key >= currentSeason && row.cap_hit > 0)
          .sort((a, b) => a.season_key - b.season_key);
      },
      capAdjustmentPayoutSeasonRows(){
        const rows = this.capAdjustmentRemainingSeasonRows();

        const usesExtraYear = this.capAdjustmentForm.type === 'buyout'
          ? this.buyoutExtraPayoutYear
          : this.retentionExtraPayoutYear;

        if (!usesExtraYear || rows.length === 0) {
          return rows;
        }

        const last = rows[rows.length - 1];
        const key = this.nextCapSeasonKey(last.key);

        if (!key || rows.some(row => String(row.key) === key)) return rows;

        return [
          ...rows,
          {
            key,
            season_key: Number(key),
            label: this.capSeasonLabel(key),
            cap_hit: Number(last.cap_hit || 0),
            cap_hit_label: last.cap_hit_label || this.capMoney(last.cap_hit || 0),
            synthetic: true,
          },
        ];
      },
      capAdjustmentPayoutMax(){
        return Math.max(1, this.capAdjustmentPayoutSeasonRows().length);
      },
      capAdjustmentContractEndLabel(){
        const rows = this.capAdjustmentPayoutSeasonRows();
        const last = rows.length ? rows[rows.length - 1] : null;

        return last?.label || '-';
      },
      normalizeCapAdjustmentPayoutYears(){
        const max = this.capAdjustmentPayoutMax();
        const current = Number(this.capAdjustmentForm.payout_years || 1);
        const next = Math.min(max, Math.max(1, Number.isFinite(current) ? Math.round(current) : 1));

        this.capAdjustmentForm.payout_years = next;
      },
      setCapAdjustmentPayoutYearsToFullTerm(){
        this.capAdjustmentForm.payout_years = this.capAdjustmentPayoutMax();
      },
      setCapAdjustmentType(type){
        this.capAdjustmentForm.type = type;

        if (type === 'buyout') {
          this.capAdjustmentForm.percent = Math.abs(Number(this.capAdjustmentForm.percent || 50));
          this.normalizeCapAdjustmentPayoutYears();
        }

        this.recalculateCapAdjustmentValues(true);
      },
      toggleCapAdjustmentRetentionDirection(){
        if (this.capAdjustmentForm.type !== 'retention') return;

        const current = Number(this.capAdjustmentForm.percent || 0);
        const absolute = Math.abs(Number.isFinite(current) ? current : 0) || 50;
        this.capAdjustmentForm.percent = current < 0 ? absolute : -absolute;
        this.recalculateCapAdjustmentValues(true);
      },
      capAdjustmentRetentionIsNegative(){
        return this.capAdjustmentForm.type === 'retention' && Number(this.capAdjustmentForm.percent || 0) < 0;
      },
      capAdjustmentTotalContractValue(){
        return this.capAdjustmentRemainingSeasonRows()
          .reduce((sum, row) => sum + Number(row.cap_hit || 0), 0);
      },
      capAdjustmentTotalImpactValue(){
        const percent = Math.abs(Number(this.capAdjustmentForm.percent || 0)) / 100;
        const total = this.capAdjustmentTotalContractValue();

        return Number.isFinite(percent) ? Math.round(total * percent) : 0;
      },
      capAdjustmentPerYearBuyoutValue(){
        const years = Math.max(1, Number(this.capAdjustmentForm.payout_years || 1));

        return Math.round(this.capAdjustmentTotalImpactValue() / years);
      },
      capAdjustmentCalculatedRows(){
        return this.capAdjustmentSeasonOptions()
          .filter(option => Number(this.capAdjustmentForm.values_by_season?.[option.key] || 0) !== 0)
          .map(option => ({
            ...option,
            value: this.capAdjustmentForm.values_by_season?.[option.key] ?? '',
            money: this.capMoney(this.capAdjustmentForm.values_by_season?.[option.key] ?? 0),
          }));
      },
      setCapAdjustmentManualValue(seasonKey, value){
        this.capAdjustmentOverrides = {
          ...this.capAdjustmentOverrides,
          [seasonKey]: true,
        };
        this.capAdjustmentForm.values_by_season = {
          ...this.capAdjustmentForm.values_by_season,
          [seasonKey]: value,
        };
      },
      recalculateCapAdjustmentValues(clearOverrides = true){
        const player = this.capPlayerById(this.capAdjustmentForm.player_id);
        const rawPercent = Number(this.capAdjustmentForm.percent || 0);
        const percent = Math.abs(rawPercent) / 100;
        const direction = this.capAdjustmentForm.type === 'retention' && rawPercent < 0 ? -1 : 1;
        const values = clearOverrides ? {} : { ...(this.capAdjustmentForm.values_by_season || {}) };
        const overrides = clearOverrides ? {} : this.capAdjustmentOverrides;
        const seasons = this.capAdjustmentPayoutSeasonRows();

        if (!player || !Number.isFinite(percent) || percent <= 0 || seasons.length === 0) {
          this.capAdjustmentForm.values_by_season = values;
          this.capAdjustmentOverrides = overrides;
          return;
        }

        if (this.capAdjustmentForm.type === 'buyout') {
          this.normalizeCapAdjustmentPayoutYears();
          const payoutYears = Number(this.capAdjustmentForm.payout_years || 1);
          const perYearValue = this.capAdjustmentPerYearBuyoutValue();

          seasons.slice(0, payoutYears).forEach(row => {
            if (!row.key || overrides[row.key]) return;

            values[row.key] = perYearValue;
          });
        } else {
          seasons.forEach(row => {
            if (!row.key || overrides[row.key]) return;

            values[row.key] = Math.round(row.cap_hit * percent * direction);
          });
        }

        this.capAdjustmentForm.values_by_season = values;
        this.capAdjustmentOverrides = overrides;
      },
      resetCapAdjustmentValues(){
        this.recalculateCapAdjustmentValues(true);
      },
      async saveCapAdjustment(){
        const teamId = String(this.capTeamId || '');
        if (!teamId) return;

        this.recalculateCapAdjustmentValues(false);
        const valuesBySeason = this.normalizedCapAdjustmentValuesForSave();

        const existing = [...this.capTeamAdjustments];
        const row = {
          id: this.capAdjustmentEditingId || `${Date.now()}-${Math.random().toString(16).slice(2)}`,
          type: this.capAdjustmentForm.type,
          player_id: this.capAdjustmentForm.player_id ? Number(this.capAdjustmentForm.player_id) : null,
          player_name: this.capAdjustmentForm.player_name,
          player_position: this.capAdjustmentForm.player_position,
          avatar_url: this.capAdjustmentForm.avatar_url,
          team_abbrev: this.capAdjustmentForm.team_abbrev,
          percent: this.capAdjustmentForm.type === 'buyout'
            ? Math.abs(Number(this.capAdjustmentForm.percent || 0))
            : Number(this.capAdjustmentForm.percent || 0),
          start_season: null,
          end_season: null,
          payout_years: Number(this.capAdjustmentForm.payout_years || 1),
          values_by_season: valuesBySeason,
        };
        const nextRows = this.capAdjustmentMode === 'edit'
          ? existing.map(adjustment => String(adjustment.id) === String(row.id) ? row : adjustment)
          : [...existing, row];
        const nextAdjustments = {
          ...this.capAdjustmentsByTeam,
          [teamId]: nextRows,
        };
        const saved = await this.saveCapSettingsPayload({
          cap_adjustments_by_team: nextAdjustments,
        }, 'Buyouts and retentions saved.');

        if (saved) {
          this.capAdjustmentDrawerOpen = false;
        }
      },
      async deleteCapAdjustment(adjustment){
        const teamId = String(this.capTeamId || '');
        if (!teamId) return;

        const nextAdjustments = {
          ...this.capAdjustmentsByTeam,
          [teamId]: this.capTeamAdjustments.filter(row => String(row.id) !== String(adjustment?.id || '')),
        };

        await this.saveCapSettingsPayload({
          cap_adjustments_by_team: nextAdjustments,
        }, 'Buyout or retention removed.');
      },
      async toggleCustomCap(){
        if (!this.capSettingsUpdateUrl || this.savingCapSettings) return;

        const previous = this.customCap;
        const next = !previous;
        this.savingCapSettings = true;
        this.customCap = next;
        this.capSettingsMessage = '';
        this.capSettingsError = '';

        try {
          const response = await fetch(this.capSettingsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ custom_cap: next }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save cap settings.');
          }

          this.applyCapSettingsPayload(payload);
          this.capSettingsMessage = payload.message || 'Cap settings saved.';
          this.playersPayloadLoaded = false;
          await this.loadPlayersPayload(true, false);
          this.reloadMountedLeagueStats();
        } catch (error) {
          this.customCap = previous;
          this.capSettingsError = error?.message || 'Could not save cap settings.';
        } finally {
          this.savingCapSettings = false;
        }
      },
      contractCodeDefinition(prefix){
        const key = String(prefix || '').toUpperCase();

        if (!this.fantraxContractCodeDefinitions[key]) {
          this.fantraxContractCodeDefinitions[key] = {
            label: '',
            type: '',
            suffix_years_remaining: true,
          };
        }

        return this.fantraxContractCodeDefinitions[key];
      },
      contractCodeTypeValue(prefix){
        return this.contractCodeDefinition(prefix).type || '';
      },
      contractCodeLabelValue(prefix){
        return this.contractCodeDefinition(prefix).label || '';
      },
      contractCodeSuffixValue(prefix){
        return Boolean(this.contractCodeDefinition(prefix).suffix_years_remaining ?? true);
      },
      setContractCodeDefinition(prefix, field, value){
        const key = String(prefix || '').toUpperCase();
        const definition = this.contractCodeDefinition(key);
        definition[field] = value;
        this.fantraxContractCodeDefinitions = {
          ...this.fantraxContractCodeDefinitions,
          [key]: definition,
        };
      },
      async saveContractCodeDefinitions(){
        if (!this.capSettingsUpdateUrl || this.savingCapSettings) return;

        this.savingCapSettings = true;
        this.capSettingsMessage = '';
        this.capSettingsError = '';

        try {
          const response = await fetch(this.capSettingsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({
              custom_cap: this.customCap,
              contract_code_definitions: this.fantraxContractCodeDefinitions,
            }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save contract codes.');
          }

          this.applyCapSettingsPayload(payload);
          this.capSettingsMessage = 'Contract codes saved.';
          this.playersPayloadLoaded = false;
          await this.loadPlayersPayload(true, false);
          this.reloadMountedLeagueStats();
        } catch (error) {
          this.capSettingsError = error?.message || 'Could not save contract codes.';
        } finally {
          this.savingCapSettings = false;
        }
      },
      async saveSalaryCap(){
        if (!this.capSettingsUpdateUrl || this.savingCapSettings) return;

        this.savingCapSettings = true;
        this.capSettingsMessage = '';
        this.capSettingsError = '';

        try {
          const response = await fetch(this.capSettingsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({
              custom_cap: this.customCap,
              salary_cap: this.salaryCapInput,
            }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save salary cap.');
          }

          this.applyCapSettingsPayload(payload);
          this.capSettingsMessage = 'Salary cap saved.';
        } catch (error) {
          this.capSettingsError = error?.message || 'Could not save salary cap.';
        } finally {
          this.savingCapSettings = false;
        }
      },
      async saveScoringMappings(){
        if (!this.scoringSettingsUpdateUrl) return;

        this.savingScoringAlignment = true;
        this.scoringAlignmentMessage = '';
        this.scoringAlignmentError = '';

        try {
          const response = await fetch(this.scoringSettingsUpdateUrl, {
            method: 'PUT',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ mappings: this.manualMappings }),
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok) {
            throw new Error(payload.message || 'Could not save scoring alignment.');
          }

          this.scoringCategories = payload.scoringCategories ?? this.scoringCategories;
          this.scoringAlignmentCategories = payload.scoringAlignmentCategories ?? this.scoringAlignmentCategories;
          this.manualMappings = payload.manualScoringMappings ?? this.manualMappings;
          this.scoringMappingOptions = payload.scoringMappingOptions ?? this.scoringMappingOptions;
          this.scoringMappingQueries = {};
          this.scoringMappingOpen = {};
          this.isScoringFullyMapped = Boolean(payload.isScoringFullyMapped ?? this.isScoringFullyMapped);
          this.canShowLeagueStats = Boolean(payload.canShowLeagueStats ?? this.canShowLeagueStats);
          this.leagueStatsPayloadUrl = payload.leagueStatsPayloadUrl ?? this.leagueStatsPayloadUrl;
          this.scoringAlignmentMessage = payload.message || 'Scoring category alignment saved.';
          this.reloadMountedLeagueStats();
        } catch (error) {
          this.scoringAlignmentError = error?.message || 'Could not save scoring alignment.';
        } finally {
          this.savingScoringAlignment = false;
        }
      },
      async syncTeamLogos(){
        if (!this.teamLogoSyncUrl || this.teamLogosSyncing) return;

        this.teamLogosSyncing = true;
        this.teamLogosMessage = '';
        this.teamLogosError = '';

        try {
          const response = await fetch(this.teamLogoSyncUrl, {
            method: 'POST',
            headers: {
              'Accept': 'application/json',
              'Content-Type': 'application/json',
              'X-Requested-With': 'XMLHttpRequest',
              'X-CSRF-TOKEN': csrf,
            },
          });
          const payload = await response.json().catch(() => ({}));

          if (!response.ok || payload?.ok !== true) {
            throw new Error(payload.message || 'Could not sync team logos.');
          }

          logosChanged(payload);
          this.teamLogosMessage = payload.message || 'Team logos synced.';
          notify({ type: 'success', message: this.teamLogosMessage });
        } catch (error) {
          this.teamLogosError = error?.message || 'Could not sync team logos.';
          notify({ type: 'error', message: this.teamLogosError });
        } finally {
          this.teamLogosSyncing = false;
        }
      },
      async loadLeagueStats(force = false){ return loadStats('players', force); },
      async loadLeagueTeamStats(force = false){ return loadStats('teams', force); },
    };
}
