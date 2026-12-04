/* @vitest-environment jsdom */
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { createApp, nextTick } from 'vue';
import SourceHealth from './SourceHealth.vue';

let app;
let payload;
let fetcher;
let notification;
const endpoint = '/admin/nhl-game-imports/sources';
const settle = async () => { for (let index = 0; index < 20; index++) await Promise.resolve(); await nextTick(); };
const button = name => [...document.querySelectorAll('button')].find(node => node.textContent.trim() === name);
const click = async name => { button(name).click(); await settle(); };
const select = async (label, value) => {
    const node = document.querySelector(`[aria-label="${label}"]`); node.value = value;
    node.dispatchEvent(new Event('change', { bubbles: true })); await settle();
};
const mount = async (props = {}) => { app = createApp(SourceHealth, props); app.provide('notify', notification); app.mount('#health'); await settle(); };
const response = value => ({ ok: true, headers: { get: () => 'application/json' }, json: async () => structuredClone(value) });

beforeEach(() => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-02T12:00:00Z'));
    vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
    document.head.innerHTML = '<meta name="csrf-token" content="test-token">';
    document.body.innerHTML = '<div id="health"></div>';
    notification = vi.fn();
    const summary = { total: 1, complete: 1, coverage_pct: 100, missing: 0, partial: 0, pass: 0, fail: 0,
        unchecked: 1, missing_days: 0, partial_days: 0, latest_date: '2026-12-01', last_record_update: '2026-12-01T23:00:00Z' };
    payload = { assessment_id: '00000000-0000-4000-8000-000000000001', checked_at: '2026-12-02T11:00:00Z',
        summary: { total: 1, complete_games: 1, sources: { pbp: summary, shifts: { ...summary, complete: 0, coverage_pct: 0, missing: 1, missing_days: 1 } } },
        assessment: { status: 'completed', processed: 1, total: 1 }, seasons: ['20262027', '20252026'],
        games: [{ game_id: 2026020001, date: '2026-12-01', away: 'TOR', home: 'BOS', checked_at: '2026-12-02T11:00:00Z',
            sources: { pbp: { coverage: 'complete', quality: 'unchecked', records: 300, issues: [],
                unchecked: ['No accepted-snapshot checkpoint proves the entire PBP feed was applied.'] } } }],
        page: 1, last_page: 1, total: 1 };
    fetcher = vi.fn(async (url, options) => response(options?.method === 'POST' ? { message: 'Queued', assessment: { status: 'queued' } } : payload));
    vi.stubGlobal('fetch', fetcher);
});
afterEach(() => { app?.unmount(); app = null; vi.useRealTimers(); vi.unstubAllGlobals(); vi.restoreAllMocks(); document.head.innerHTML = ''; document.body.innerHTML = ''; });

it('loads only the current season and regular game type by default', async () => {
    await mount();
    expect(fetcher.mock.calls[0][0]).toContain('season=20262027');
    expect(fetcher.mock.calls[0][0]).toContain('game_type=2');
});

it('requests the exact selected source game with all saved findings', async () => {
    await mount({ initialSeason: '20262027', initialSource: 'pbp', initialGameId: 2026020001 });
    expect(fetcher.mock.calls[0][0]).toContain('game_id=2026020001');
    expect(fetcher.mock.calls[0][0]).toContain('filter=all');
    expect(document.querySelector('[data-source-focus]').textContent).toContain('2026020001');
});

it('clears the focused game when the operator chooses another season', async () => {
    await mount({ initialSeason: '20262027', initialGameId: 2026020001 });
    await select('Source season', '20252026');
    expect(fetcher.mock.calls.at(-1)[0]).not.toContain('game_id=');
});
it('does not start an assessment merely by opening Sources', async () => {
    await mount(); expect(fetcher.mock.calls.every(([, options]) => !options?.method)).toBe(true);
});
it('presents coverage separately from quality verification', async () => {
    await mount();
    const row = document.querySelector('[data-source="pbp"]');
    expect(row.textContent).toContain('100%');
    expect(document.querySelector('[aria-label="View Play-by-play unchecked games"]').textContent).toBe('1');
});
it('shows concrete game identities and source evidence', async () => {
    await mount(); expect(document.querySelector('[aria-label="Source findings"]').textContent)
        .toContain('2026-12-01 · TOR @ BOS · 2026020001');
    expect(document.body.textContent).toContain('No accepted-snapshot checkpoint');
});
it('keeps cold assessment values explicitly unavailable', async () => {
    payload = { ...payload, assessment_id: null, checked_at: null, summary: null, games: [], assessment: {} };
    await mount(); expect(document.body.textContent).toContain('No assessment has run');
    expect(document.body.textContent).toContain('Not assessed');
    expect(document.body.textContent).not.toContain('100%');
});
it('requests explicit assessment with the selected scope and CSRF token', async () => {
    await mount(); await click('Assess sources');
    const [, options] = fetcher.mock.calls.find(([url]) => url.endsWith('/assess'));
    expect(JSON.parse(options.body)).toEqual({ season: '20262027', game_type: 2 });
    expect(options.headers['X-CSRF-TOKEN']).toBe('test-token');
    expect(notification).toHaveBeenCalled();
});
it('preserves the published figures while reassessment is running', async () => {
    payload.assessment = { status: 'running', processed: 10, total: 100 };
    await mount(); expect(document.querySelector('[data-source="pbp"]').textContent).toContain('100%');
    expect(document.body.textContent).toContain('Showing the last published assessment');
    expect(document.querySelector('progress').value).toBe(10);
});
it('prevents duplicate assessment submissions while active work is fresh', async () => {
    payload.assessment = { status: 'queued', processed: 0, total: 100 };
    await mount(); expect(button('Assess sources').disabled).toBe(true);
});
it('offers resume when no recent assessment progress is recorded', async () => {
    payload.assessment = { status: 'running', processed: 10, total: 100, stalled: true };
    await mount(); expect(button('Resume assessment').disabled).toBe(false);
    expect(document.body.textContent).toContain('No recent progress');
});
it('shows failed assessment explanation and a resume action', async () => {
    payload.assessment = { status: 'failed', processed: 10, total: 100, error: 'Resume from the saved checkpoint.' };
    await mount(); expect(button('Resume assessment')).toBeDefined();
    expect(document.body.textContent).toContain('Resume from the saved checkpoint.');
});
it('requires confirmation before replacing an unfinished assessment checkpoint', async () => {
    payload.assessment = { status: 'failed', processed: 10, total: 100 };
    await mount(); await click('Start new assessment');
    expect(fetcher.mock.calls.some(([, options]) => options?.method === 'POST')).toBe(false);
    await click('Confirm new assessment');
    const [, options] = fetcher.mock.calls.find(([url]) => url.endsWith('/assess'));
    expect(JSON.parse(options.body).restart).toBe(true);
});
it('filters missing games through the source summary control', async () => {
    await mount(); await click('1 missing');
    expect(fetcher.mock.calls.at(-1)[0]).toContain('source=shifts');
    expect(fetcher.mock.calls.at(-1)[0]).toContain('filter=missing');
});
it('filters quality failures independently from coverage', async () => {
    payload.summary.sources.pbp.fail = 1;
    await mount(); document.querySelector('[aria-label="View Play-by-play quality failures"]').click(); await settle();
    expect(fetcher.mock.calls.at(-1)[0]).toContain('filter=quality');
});
it('changes season without retaining a previous season assessment', async () => {
    await mount(); await select('Source season', '20252026');
    expect(fetcher.mock.calls.at(-1)[0]).toContain('season=20252026');
});
it('uses the selected game type in subsequent reads', async () => {
    await mount(); await select('Source game type', '3');
    expect(fetcher.mock.calls.at(-1)[0]).toContain('game_type=3');
});
it('requires a second explicit press before repairing a source', async () => {
    await mount(); await click('Reimport Play-by-play');
    expect(button('Confirm Reimport Play-by-play')).toBeDefined();
    expect(fetcher.mock.calls.some(([url]) => url.endsWith('/repair'))).toBe(false);
});
it('sends the exact game source and assessment identity after repair confirmation', async () => {
    await mount(); await click('Reimport Play-by-play'); await click('Confirm Reimport Play-by-play');
    const [, options] = fetcher.mock.calls.find(([url]) => url.endsWith('/repair'));
    expect(JSON.parse(options.body)).toEqual({ season: '20262027', game_type: 2, game_id: 2026020001,
        source: 'pbp', assessment_id: payload.assessment_id, confirmed: true });
});
it('cancels repair confirmation without writing anything', async () => {
    await mount(); await click('Reimport Play-by-play'); await click('Cancel');
    expect(button('Confirm Reimport Play-by-play')).toBeUndefined();
    expect(fetcher.mock.calls.some(([url]) => url.endsWith('/repair'))).toBe(false);
});
it('invalidates confirmation when a new assessment is published', async () => {
    await mount(); await click('Reimport Play-by-play');
    payload.assessment_id = '00000000-0000-4000-8000-000000000002';
    await vi.advanceTimersByTimeAsync(5000); await settle();
    expect(button('Confirm Reimport Play-by-play')).toBeUndefined();
});
it('disables source repair while that game already has active repair work', async () => {
    payload.games[0].repair = { source: 'pbp', status: 'running', updated_at: '2026-12-02T12:00:00Z' };
    await mount(); expect(button('Reimport Play-by-play').disabled).toBe(true);
});
it('explains the full date scope of schedule metadata refresh', async () => {
    payload.games[0].sources = { schedule: { coverage: 'partial', quality: 'fail', records: 1, issues: ['Missing start time'], unchecked: [] } };
    await mount(); await click('Refresh schedule date');
    expect(document.body.textContent).toContain('every game on this date');
});
it('routes identity problems to Player Imports without inventing a player repair', async () => {
    payload.games[0].sources = { players: { coverage: 'partial', quality: 'fail', records: 1, issues: ['Unresolved NHL IDs: 1'], unchecked: [] } };
    await mount(); expect(document.querySelector('a[href="/admin?tab=imports"]')).not.toBeNull();
    expect(button('Reimport Player identities')).toBeUndefined();
});
it('shows the arena reference maintenance path and avoids a misleading game reimport', async () => {
    payload.games[0].sources = { arenas: { coverage: 'missing', quality: 'unchecked', records: 0, issues: ['Missing arena'], unchecked: [] } };
    await mount(); expect(document.body.textContent).toContain('NhlArenaLocationSeeder.php');
    expect(button('Reimport Arena references')).toBeUndefined();
});
it('keeps saved evidence visible during a quiet polling failure', async () => {
    await mount(); fetcher.mockRejectedValueOnce(new Error('Temporary outage'));
    await vi.advanceTimersByTimeAsync(5000); await settle();
    expect(document.querySelector('[data-source="pbp"]').textContent).toContain('100%');
    expect(document.querySelector('[role="alert"]')).toBeNull();
});
it('lets an initial slow read finish instead of aborting it on every poll', async () => {
    let finish;
    fetcher.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
    await mount(); await vi.advanceTimersByTimeAsync(5000);
    expect(fetcher).toHaveBeenCalledTimes(1);
    finish(response(payload)); await settle();
    expect(document.querySelector('[data-source="pbp"]')).not.toBeNull();
});
it('explains a non JSON response without exposing a raw parsing error', async () => {
    fetcher.mockResolvedValueOnce({ ok: false, headers: { get: () => 'text/html' } });
    await mount(); expect(document.querySelector('[role="alert"]').textContent).toContain('temporarily unavailable');
});
it('preserves the selected source filter through quiet polling', async () => {
    await mount(); await select('Filter source', 'pbp');
    await vi.advanceTimersByTimeAsync(5000); await settle();
    expect(fetcher.mock.calls.at(-1)[0]).toContain('source=pbp');
});
it('loads the requested next page and retains aggregate counts', async () => {
    payload.last_page = 2;
    await mount(); await click('Next');
    expect(fetcher.mock.calls.at(-1)[0]).toContain('page=2');
    expect(document.querySelector('[data-source="pbp"]').textContent).toContain('100%');
});
it('stops polling and aborts pending requests on unmount', async () => {
    await mount(); const count = fetcher.mock.calls.length; app.unmount(); app = null;
    await vi.advanceTimersByTimeAsync(15000); expect(fetcher).toHaveBeenCalledTimes(count);
});

it('opens the requested historical source and limits the season selector to the shared scope', async () => {
    await mount({ initialSource: 'shifts', initialSeason: '20252026', scopeSeasons: ['20252026'], workspace: true });
    expect(fetcher.mock.calls[0][0]).toContain('season=20252026');
    expect(fetcher.mock.calls[0][0]).toContain('source=shifts');
    expect(fetcher.mock.calls[0][0]).toContain('workspace=1');
    expect(document.querySelector('[aria-label="Source season"]').options).toHaveLength(1);
    expect(document.querySelector('[aria-label="Source game type"]')).toBeNull();
});
it('identifies workspace assessment requests without changing standalone requests', async () => {
    await mount({ initialSeason: '20252026', scopeSeasons: ['20252026'], workspace: true });
    await click('Assess sources');
    const [, options] = fetcher.mock.calls.find(([url]) => url.endsWith('/assess'));
    expect(JSON.parse(options.body)).toEqual({ season: '20252026', game_type: 2, workspace: true });
});
it('notifies the parent when a replacement source assessment is published', async () => {
    const changed = vi.fn();
    await mount({ onChanged: changed });
    payload.assessment_id = '00000000-0000-4000-8000-000000000009';
    await vi.advanceTimersByTimeAsync(5000); await settle();
    expect(changed).toHaveBeenCalledTimes(1);
});
