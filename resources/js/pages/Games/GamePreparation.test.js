/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import GameShow from './Show.vue';
import { useLiveGameFeed } from '../../layouts/live-game-feed';
import { preparationObservation } from './game-panels';

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, Link: { render: () => null }, router: { reload: vi.fn() } }));
vi.mock('../../layouts/live-game-feed', () => ({ useLiveGameFeed: vi.fn() }));
let app, state, preparation, context, reply, live;
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); await nextTick(); };
const saved = () => ({ version: 'public_player_context_v2', prepared_at: '2027-01-02T11:00:01Z',
  windows: { last_10: { initial: [], groups: {} } }, milestone_status: 'assessed', career_status: 'assessed', milestones: [] });
const mount = async () => {
  document.body.innerHTML = '<div id="preparation-test"></div>';
  app = createApp({ render: () => h(GameShow, state) }); app.mount('#preparation-test'); await settle();
  document.getElementById('preview-tab-factors').click(); await settle();
  // Finish the existing tab transition before asserting against the entering panel.
  await vi.advanceTimersByTimeAsync(200); await settle();
};
const factorCalls = () => fetch.mock.calls.filter(([url]) => url.searchParams.get('section') === 'factors');
const tick = async () => { await vi.advanceTimersByTimeAsync(2000); await settle(); };
beforeEach(() => {
  vi.useFakeTimers(); vi.setSystemTime(new Date('2027-01-02T11:00:00Z'));
  preparation = { status: 'queued', message: 'Saved-view preparation is queued.' }; context = null; reply = null;
  useLiveGameFeed.mockImplementation(options => { live = options; });
  state = reactive({ detailsUrl: '/games/2026020655/details', game: {
    nhl_game_id: 2026020655, game_date: '2027-01-02', start_time_utc: '2027-01-02T20:30:00Z', mode: 'preview',
    away: { team_abbrev: 'EDM' }, home: { team_abbrev: 'DET' }, prediction: { revision_id: 5011, score: { away: 3, home: 2 } },
  } });
  vi.stubGlobal('fetch', vi.fn(async url => {
    if (reply && url.searchParams.get('section') === 'factors') return reply(url);
    return { ok: true, status: 200, json: async () => ({ nhl_game_id: 2026020655, mode: 'preview', section: url.searchParams.get('section'),
      data: url.searchParams.get('section') === 'factors' ? { player_context: context, player_context_preparation: preparation, preview_analysis: { teams: {}, insights: [] } } : {} }) };
  }));
});
afterEach(() => { app?.unmount(); app = null; document.body.innerHTML = ''; vi.useRealTimers(); vi.unstubAllGlobals(); vi.clearAllMocks(); });

it('requests the selected saved prediction revision during initial preparation', async () => {
  await mount(); expect(factorCalls()[0][0].searchParams.get('prediction_revision_id')).toBe('5011');
});
it('observes queued preparation without another dispatch-capable request', async () => {
  await mount(); await tick(); expect(factorCalls()[1][0].searchParams.get('observe')).toBe('1');
});
it('keeps refresh admission out of observation requests', async () => {
  await mount(); await tick(); expect(factorCalls()[1][0].searchParams.has('refresh_saved')).toBe(false);
});
it('updates the same view automatically when the worker publishes saved content', async () => {
  await mount(); context = saved(); preparation = { status: 'saved' }; await tick();
  expect(document.body.textContent).toContain('Prepared'); expect(document.body.textContent).not.toContain('preparation is queued');
});
it('stops observing after successful publication', async () => {
  await mount(); context = saved(); preparation = { status: 'saved' }; await tick();
  const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count);
});
it('observes executing preparation until its result is published', async () => {
  preparation = { status: 'running', message: 'Preparing the saved public view.' }; await mount(); await tick();
  expect(factorCalls()).toHaveLength(2); expect(document.body.textContent).toContain('Preparing the saved public view');
});
it('stops observing when the worker reports failure', async () => {
  await mount(); preparation = { status: 'failed', message: 'Saved game details could not be prepared.' }; await tick();
  const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count); expect(document.querySelector('[role="alert"]')).not.toBeNull();
});
it('stops observing when preparation is deferred with its specific reason', async () => {
  await mount(); preparation = { status: 'deferred', message: 'Waiting for the saved lineups section.' }; await tick();
  const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count); expect(document.body.textContent).toContain('saved lineups section');
});
it('preserves existing content while a replacement is queued', async () => {
  context = saved(); await mount(); expect(document.body.textContent).toContain('Showing the previous saved details'); expect(document.body.textContent).toContain('Prepared');
});
it('stops preparation observation when the user selects another tab', async () => {
  await mount(); document.getElementById('preview-tab-matchup').click(); await settle(); const count = factorCalls().length;
  await tick(); expect(factorCalls()).toHaveLength(count);
});
it('stops observation after component unmount without cancelling the background job', async () => {
  await mount(); const count = fetch.mock.calls.length; app.unmount(); app = null; await tick(); expect(fetch).toHaveBeenCalledTimes(count);
});
it('discards an observation response for a different game', async () => {
  await mount(); reply = async () => ({ ok: true, status: 200, json: async () => ({ nhl_game_id: 999, mode: 'preview', section: 'factors', data: { player_context: saved() } }) });
  await tick(); expect(document.body.textContent).toContain('This section changed while loading'); expect(document.body.textContent).not.toContain('Prepared Jan');
});
it('discards a response belonging to another section', async () => {
  await mount(); reply = async () => ({ ok: true, status: 200, json: async () => ({ nhl_game_id: 2026020655, mode: 'preview', section: 'lineups', data: {} }) });
  await tick(); expect(document.body.textContent).toContain('This section changed while loading');
});
it('stops observing a frozen response even if obsolete preparation metadata is present', async () => {
  await mount(); reply = async () => ({ ok: true, status: 200, json: async () => ({ nhl_game_id: 2026020655, mode: 'preview', section: 'factors', data: {
    player_context: saved(), player_context_preparation: preparation, pregame_snapshot: { frozen: true },
  } }) }); await tick(); const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count);
});
it('makes an explicit retry admission once and uses observation for subsequent checks', async () => {
  preparation = { status: 'failed', message: 'Failed' }; await mount(); preparation = { status: 'queued', message: 'Queued' };
  [...document.querySelectorAll('button')].find(b => b.textContent.includes('Retry saved view')).click(); await settle(); await tick();
  expect(factorCalls().filter(([url]) => url.searchParams.get('refresh_saved') === '1')).toHaveLength(1);
  expect(factorCalls().at(-1)[0].searchParams.get('observe')).toBe('1');
});
it('explains the observation limit while leaving the worker state intact', async () => {
  await mount(); for (let i = 0; i < 59; i++) await tick();
  expect(document.body.textContent).toContain('Background preparation has not been cancelled');
  const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count);
});
it('does not use public observation to reload the full application', async () => {
  const { router } = await import('@inertiajs/vue3'); await mount(); await tick(); expect(router.reload).not.toHaveBeenCalled();
});
it('keeps real score and prediction identity outside deferred preparation data', async () => {
  await mount(); reply = async () => ({ ok: true, status: 200, json: async () => ({ nhl_game_id: 2026020655, mode: 'preview', section: 'factors', data: {
    player_context: saved(), player_context_preparation: { status: 'saved' }, preview_analysis: { teams: {}, insights: [] }, prediction: { revision_id: 999 },
  } }) }); await tick(); document.getElementById('preview-tab-matchup').click(); await settle();
  expect(fetch.mock.calls.every(([url]) => !url.searchParams.has('prediction_revision_id') || url.searchParams.get('prediction_revision_id') === '5011')).toBe(true);
});
it('ignores an in-flight response after navigation cancels its generation', async () => {
  let resolve; await mount(); reply = () => new Promise(done => { resolve = done; }); await tick();
  document.getElementById('preview-tab-matchup').click(); await settle();
  resolve({ ok: true, status: 200, json: async () => ({ nhl_game_id: 2026020655, mode: 'preview', section: 'factors', data: { player_context: saved() } }) }); await settle();
  expect(document.getElementById('preview-tab-matchup').getAttribute('aria-selected')).toBe('true');
});
it('stops observation when a live update crosses the game stage', async () => {
  await mount(); live.update({ game: { ...state.game, mode: 'live', game_state: 'LIVE' } }, true); await settle();
  const count = factorCalls().length; await tick(); expect(factorCalls()).toHaveLength(count);
});
it('does not interpret unknown preparation status as executing work', () => {
  expect(preparationObservation({ status: 'unrecognized' }, 0)).toEqual({ pending: false, message: null });
});
it('ends passive observation of absent metadata without inventing success or failure', () => {
  expect(preparationObservation(null, 0)).toEqual({ pending: false, message: null });
});


it('retains saved content after a failed observation request', async () => {
  context = saved(); await mount(); reply = async () => { throw new Error('Network unavailable'); }; await tick();
  expect(document.body.textContent).toContain('Prepared'); expect(document.body.textContent).toContain('Previously loaded details are retained');
});
