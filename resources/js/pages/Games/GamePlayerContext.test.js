/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import GamePlayerContext from './GamePlayerContext.vue';
import PlayerFactorDetails from './PlayerFactorDetails.vue';
import { applyGamePanel } from './game-panels';

let app, props, row, context;
const mount = (value = context, component = GamePlayerContext) => {
  document.body.innerHTML = '<div id="player-context-test"></div>';
  props = reactive(component === GamePlayerContext ? { context: value } : value);
  app = createApp({ render: () => h(component, props) });
  app.mount('#player-context-test');
};
const button = text => [...document.querySelectorAll('button')].find(b => b.textContent.includes(text));
beforeEach(() => {
  vi.useFakeTimers();
  vi.setSystemTime(new Date('2027-01-02T11:00:00Z'));
  row = { player_id: 101, name: 'Saved Player', team: 'TOR', side: 'home', metric: 'trend_PP_toi_per_game',
    label: 'PP TOI/GP', value: 205, baseline_value: 160, delta: 45, unit: 'seconds_per_game', percentage_change: 28.125,
    sample: { games: 8, toi_seconds: 7200 }, historical_sample: { games: 150 }, season_sample: { games: 0 },
    baseline: { quarter: 1, historical_weight: 1, season_weight: 0, historical_season_ids: ['20232024', '20242025', '20252026'] },
    cutoff_at: '2027-01-02T10:00:00Z', revision: 3 };
  context = { prepared_at: '2027-01-02T10:30:00Z', windows: { last_10: { initial: [row], groups: { opportunity: [row], shooting: [], production: [], goalies: [] } } },
    milestone_status: 'assessed', milestones: [] };
});
afterEach(() => { app?.unmount(); app = null; document.body.innerHTML = ''; vi.useRealTimers(); });

it('shows descriptive Trending separately from a forecast explanation', () => { mount(); expect(document.querySelector('[data-game-trending]').textContent).toContain('separate from the saved prediction'); });
it('defaults to Last 10 team games', () => { mount(); expect(button('Last 10').getAttribute('aria-pressed')).toBe('true'); expect(document.body.textContent).toContain('Last 10 team games'); });
it('formats saved baseline and recent time as minutes and seconds', () => { mount(); expect(document.body.textContent).toContain('2:40 → 3:25'); });
it('shows actual appearances rather than implying ten appearances', () => { mount(); expect(document.body.textContent).toContain('8 GP'); });
it('shows a positive numeric direction without a predictive claim', () => { mount(); expect(document.body.textContent).toContain('↑ +28.1%'); expect(document.body.textContent).not.toContain('betting value'); });
it('uses percentage points for percentage metrics', () => { Object.assign(row, { unit: 'percent', value: 65, baseline_value: 60, delta: 5 }); mount(); expect(document.body.textContent).toContain('+5.00 pp'); });
it('keeps an unavailable relative change explicit for zero baselines', () => { Object.assign(row, { unit: 'per_appearance', value: 1, baseline_value: 0, percentage_change: null }); mount(); expect(document.body.textContent).toContain('0.00 → 1.00'); expect(document.body.textContent).toContain('Relative change unavailable'); });
it('shows negative changes with a down direction', () => { Object.assign(row, { delta: -45, percentage_change: -28.125 }); mount(); expect(document.body.textContent).toContain('↓ -28.1%'); });
it('changes windows without fetching or recalculating', async () => { mount(); button('Last 5').click(); await nextTick(); expect(button('Last 5').getAttribute('aria-pressed')).toBe('true'); expect(document.querySelector('[data-game-trend]')).toBeNull(); });
it('distinguishes missing comparisons from an unchanged player', () => { context.windows.last_10.initial = []; mount(); expect(document.body.textContent).toContain('Missing comparisons are not treated as unchanged'); });
it('opens and closes source evidence accessibly', async () => { mount(); const evidence = button('Evidence'); expect(evidence.getAttribute('aria-expanded')).toBe('false'); evidence.click(); await nextTick(); expect(evidence.getAttribute('aria-expanded')).toBe('true'); expect(document.getElementById(evidence.getAttribute('aria-controls')).getAttribute('aria-hidden')).toBe('false'); evidence.click(); await nextTick(); expect(evidence.getAttribute('aria-expanded')).toBe('false'); });
it('shows baseline seasons and actual comparison samples inside evidence', async () => { mount(); button('Evidence').click(); await nextTick(); expect(document.body.textContent).toContain('20232024, 20242025, 20252026'); expect(document.body.textContent).toContain('historical 150 GP'); });
it('labels mixed historical and current-season baselines', () => { Object.assign(row.baseline, { historical_weight: .5, season_weight: .5, season_through_gp: 21 }); mount(); expect(document.body.textContent).toContain('first 21 team games this season'); });
it('exposes the saved context time and fact revision', () => { mount(); expect(document.body.textContent).toContain('Evidence revision 3'); expect(document.body.textContent).toContain('Context through'); });
it('expands remaining observations by category', async () => { context.windows.last_10.groups.production = [{ ...row, metric: 'production_g', label: 'G/GP', player_id: 201, name: 'Another Player' }]; mount(); expect(document.body.textContent).not.toContain('Another Player'); button('Show all').click(); await nextTick(); expect(document.body.textContent).toContain('Another Player'); expect(document.body.textContent).toContain('Production'); });
it('returns from the expanded categories to the balanced summary', async () => { mount(); button('Show all').click(); await nextTick(); button('Show summary').click(); await nextTick(); expect(button('Show all')).toBeDefined(); });
it('clears disclosure state when the saved context changes', async () => { mount(); button('Evidence').click(); await nextTick(); props.context = { ...context, prepared_at: '2027-01-02T10:40:00Z' }; await nextTick(); expect(button('Evidence').getAttribute('aria-expanded')).toBe('false'); });
it('shows not-prepared status without treating it as no milestones', () => { mount(null); expect(document.body.textContent).toContain('Milestones have not been prepared'); });
it('hides the milestone section when fully assessed with no targets', () => { mount(); expect(document.querySelector('[data-game-milestones]')).toBeNull(); });
it('shows an incomplete milestone message when required evidence is missing', () => { context.milestone_status = 'incomplete'; mount(); expect(document.body.textContent).toContain('Milestone evidence is incomplete'); });
it('shows a nearby round milestone with current total and distance', () => { context.milestones = [{ ...row, milestone_id: 'g20', metric: 'g', scope: 'season_total', target: 20, current_total: 18, distance: 2 }]; mount(); expect(document.body.textContent).toContain('20 season goals'); expect(document.body.textContent).toContain('18 now · 2 away'); });
it('distinguishes matching and passing a prior-season target', () => { context.milestones = [{ ...row, milestone_id: 'prior', metric: 'pts', scope: 'last_season', action: 'pass', target: 61, current_total: 59, distance: 2, reference_season_ids: ['20252026'] }]; mount(); expect(document.body.textContent).toContain('Pass last season (20252026)'); });
it('labels stored-season highs without a career-best claim', () => { context.milestones = [{ ...row, milestone_id: 'prior', metric: 'pts', scope: 'best_verified_seasons', action: 'match', target: 60, current_total: 59, distance: 1 }]; mount(); expect(document.body.textContent).toContain('best verified stored season'); expect(document.body.textContent).not.toContain('career'); });
it('shows confirmed targets alongside an incomplete cohort warning', () => { context.milestone_status = 'incomplete'; context.milestones = [{ ...row, milestone_id: 'g20', metric: 'g', scope: 'season_total', target: 20, current_total: 18, distance: 2 }]; mount(); expect(document.body.textContent).toContain('other lineup evidence is incomplete'); expect(document.querySelectorAll('[data-game-milestone]')).toHaveLength(1); });
it('caps initial milestone display and allows all targets to be inspected', async () => { context.milestones = Array.from({ length: 8 }, (_, i) => ({ ...row, milestone_id: `g${i}`, metric: 'g', scope: 'season_total', target: 20, current_total: 18, distance: 2 })); mount(); expect(document.querySelectorAll('[data-game-milestone]')).toHaveLength(6); button('Show all targets').click(); await nextTick(); expect(document.querySelectorAll('[data-game-milestone]')).toHaveLength(8); });
it('keeps advanced contributor comparisons collapsed initially', () => { mount({ player: { id: 101, comparisons: [] } }, PlayerFactorDetails); expect(button('Advanced comparisons').getAttribute('aria-expanded')).toBe('false'); });
it('opens advanced contributor comparisons with a controlled caret', async () => { mount({ player: { id: 101, comparisons: [] } }, PlayerFactorDetails); button('Advanced comparisons').click(); await nextTick(); expect(document.querySelector('#factor-details-101').getAttribute('aria-hidden')).toBe('false'); });
it('retains the saved forecast comparison and its sample inside advanced details', () => { mount({ player: { id: 101, comparisons: [{ metric: 'EV SAT/60', recent: 25, recent_games: 7, delta_pct: 25, baseline_label: 'Last 3 Seasons' }] } }, PlayerFactorDetails); expect(document.body.textContent).toContain('EV SAT/60'); expect(document.body.textContent).toContain('7 GP'); expect(document.body.textContent).toContain('(↑25.0%)'); });
it('keeps unknown advanced values unavailable rather than zero', () => { mount({ player: { id: 101, comparisons: [{ metric: 'EV SH%', recent: null, delta_pct: null }] } }, PlayerFactorDetails); expect(document.body.textContent).toContain('—'); expect(document.body.textContent).not.toContain('NaN'); });
it('allowlists context only into Factors without overwriting game odds or identity', () => { const base = { nhl_game_id: 1, prediction: { home: .6 }, away: {}, home: {} }; const data = { player_context: context, nhl_game_id: 999, prediction: { home: 1 } }; const merged = applyGamePanel(base, 'factors', data); expect(merged.player_context).toEqual(context); expect(merged.nhl_game_id).toBe(1); expect(merged.prediction.home).toBe(.6); expect(applyGamePanel(base, 'matchup', data).player_context).toBeUndefined(); });

it('offers an explicit saved-view refresh for missing upcoming context', async () => {
  mount(null); const refresh = vi.fn(); props.onRefresh = refresh; await nextTick();
  button('Refresh saved view').click(); expect(refresh).toHaveBeenCalledOnce();
});
it('does not offer a refresh that could imply changing a frozen historical snapshot', async () => {
  mount(null); props.frozen = true; await nextTick(); expect(button('Refresh saved view')).toBeUndefined();
});

it('labels a career target distinctly from season and stored-season highs', () => {
  context.milestones = [{ ...row, milestone_id: 'career400', metric: 'g', scope: 'career_total', target: 400, current_total: 397, distance: 3 }]; mount();
  expect(document.body.textContent).toContain('400 career goals'); expect(document.body.textContent).not.toContain('400 season goals');
});
it('labels career shot targets as shots on goal', () => {
  context.milestones = [{ ...row, milestone_id: 'career3000', metric: 'sog', scope: 'career_total', target: 3000, current_total: 2998, distance: 2 }]; mount();
  expect(document.body.textContent).toContain('3000 career shots on goal');
});

it('does not hide missing career evidence behind a fully assessed empty season result', () => {
  context.career_status = 'not_prepared'; mount();
  expect(document.querySelector('[data-game-milestones]').textContent).toContain('Career milestone evidence is incomplete or not yet prepared');
});
it('retains confirmed season targets while separate career evidence is incomplete', () => {
  context.career_status = 'incomplete'; context.milestones = [{ ...row, milestone_id: 'g20', metric: 'g', scope: 'season_total', target: 20, current_total: 18, distance: 2 }]; mount();
  expect(document.body.textContent).toContain('20 season goals'); expect(document.body.textContent).toContain('other lineup evidence is incomplete');
});

it('shows a safe failed-preparation message instead of saying trends were never prepared', async () => {
  mount(null); props.preparation = { status: 'failed', message: 'Saved game details exceeded the display size limit.', failed_at: '2027-01-02T10:00:00Z' }; await nextTick();
  expect(document.querySelector('[role="alert"]').textContent).toContain('exceeded the display size limit');
  expect(document.body.textContent).not.toContain('Player trends have not been prepared');
});
it('offers an explicit retry using the existing saved-view action after a failure', async () => {
  mount(null); const refresh = vi.fn(); props.onRefresh = refresh;
  props.preparation = { status: 'failed', message: 'Saved game details could not be prepared.', failed_at: '2027-01-02T10:00:00Z' }; await nextTick();
  button('Retry saved view').click(); expect(refresh).toHaveBeenCalledOnce();
});
it('retains previous valid trends alongside a replacement error', async () => {
  mount(); props.preparation = { status: 'failed', message: 'Saved game details could not be prepared.', failed_at: '2027-01-02T10:00:00Z' }; await nextTick();
  expect(document.body.textContent).toContain('Showing the previous saved details');
  expect(document.body.textContent).toContain('2:40 → 3:25');
});
it('clears the failure display when a successful response supplies no error', async () => {
  mount(); props.preparation = { status: 'failed', message: 'Failed', failed_at: '2027-01-02T10:00:00Z' }; await nextTick();
  props.preparation = null; await nextTick(); expect(document.querySelector('[data-pregame-preparation-error]')).toBeNull();
});
it('hides retry controls on a frozen historical view', async () => {
  mount(); props.frozen = true; props.preparation = { status: 'failed', message: 'Failed', failed_at: '2027-01-02T10:00:00Z' }; await nextTick();
  expect(button('Retry saved view')).toBeUndefined();
});
it('accepts safe preparation metadata only in the Factors browser allowlist', () => {
  const base = { away: {}, home: {}, prediction: { score: 3 } };
  const data = { player_context_preparation: { status: 'failed', code: 'snapshot_too_large' }, prediction: { score: 9 } };
  expect(applyGamePanel(base, 'factors', data).player_context_preparation.code).toBe('snapshot_too_large');
  expect(applyGamePanel(base, 'lineups', data).player_context_preparation).toBeUndefined();
  expect(applyGamePanel(base, 'factors', data).prediction.score).toBe(3);
});


it('shows recorded queued preparation without claiming a worker is executing', async () => {
  mount(null); props.preparation = { status: 'queued', message: 'Saved-view preparation is queued.' }; await nextTick();
  expect(document.querySelector('[data-pregame-preparation-status]').textContent).toContain('queued');
  expect(document.body.textContent).not.toContain('Player trends have not been prepared');
});
it('keeps existing trends visible during replacement preparation', async () => {
  mount(); props.preparation = { status: 'running', message: 'Preparing the saved public view.' }; await nextTick();
  expect(document.body.textContent).toContain('2:40 → 3:25'); expect(document.body.textContent).toContain('Showing the previous saved details');
});
it('explains why browser observation stopped without claiming the worker was cancelled', async () => {
  mount(); props.preparation = { status: 'running', message: 'Preparing the saved public view.' };
  props.observationMessage = 'Automatic checking has stopped. Background preparation has not been cancelled.'; await nextTick();
  expect(document.body.textContent).toContain('has not been cancelled'); expect(button('Check saved view')).toBeDefined();
});
it('does not expose another retry button while actively observing queued preparation', async () => {
  mount(null); props.preparation = { status: 'queued', message: 'Queued' }; await nextTick();
  expect(button('Retry saved view')).toBeUndefined(); expect(button('Refresh saved view')).toBeUndefined(); expect(button('Check saved view')).toBeUndefined();
});
it('shows the named player and statistic behind missing milestone evidence', async () => {
  context.milestone_status = 'incomplete'; context.availability = {
    season_milestones: { assessed_players: 0, expected_players: 40, issues: [{ player_id: 101, name: 'Saved Player', team: 'TOR', metrics: [{ metric: 'g', reason: 'counting_evidence_incomplete' }] }] },
    career_milestones: { assessed_players: 0, expected_players: 40, issues: [] },
  }; mount(); button('Missing milestone evidence').click(); await nextTick();
  expect(document.getElementById('milestone-availability').getAttribute('aria-hidden')).toBe('false');
  expect(document.getElementById('milestone-availability').textContent).toContain('Saved Player · TOR · Season');
  expect(document.body.textContent).toContain('Historical game counts are not fully confirmed: goals');
});
it('explains legacy missing career assessment independently of season counts', () => {
  context.career_status = 'not_prepared'; context.availability = {
    season_milestones: { assessed_players: 40, expected_players: 40, issues: [] },
    career_milestones: { assessed_players: 0, expected_players: 40, issues: [{ player_id: 101, name: 'Saved Player', team: 'TOR', metrics: [{ metric: 'gp', reason: 'saved_career_assessment_missing' }] }] },
  }; mount(); expect(document.body.textContent).toContain('predates career milestone preparation'); expect(document.body.textContent).toContain('Season evidence 40 / 40');
});
it('keeps partial trend coverage distinct from no qualifying changes', async () => {
  context.windows.last_10.initial = []; context.availability = { trending: { last_10: { confirmed_players: 1, expected_players: 40, comparison_count: 4, issues: [{ player_id: 102, name: 'Missing Player', team: 'TOR', metrics: [{ metric: null, reason: 'no_confirmed_comparisons' }] }] } } };
  mount(); button('Missing trend evidence').click(); await nextTick();
  expect(document.body.textContent).toContain('1 / 40 lineup players have confirmed comparisons');
  expect(document.body.textContent).toContain('Missing Player'); expect(document.body.textContent).toContain('No confirmed comparisons were saved for this window');
});
it('does not reveal retry controls on frozen deferred snapshots', async () => {
  mount(); props.frozen = true; props.preparation = { status: 'deferred', message: 'Capture is closed' }; await nextTick();
  expect(button('Check saved view')).toBeUndefined();
});


it('keeps evidence disclosures open while an observation returns the same prepared view', async () => {
  mount(); button('Evidence').click(); await nextTick(); props.context = JSON.parse(JSON.stringify(context)); await nextTick();
  expect(button('Evidence').getAttribute('aria-expanded')).toBe('true');
});
