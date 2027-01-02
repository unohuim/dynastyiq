/* @vitest-environment jsdom */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, nextTick, reactive } from 'vue';
import PlayerMilestones from './PlayerMilestones.vue';

describe('saved player milestone inspection', () => {
    let app, props, repair, source;
    const mount = () => { app = createApp(PlayerMilestones, { ...props, onRepair: repair, onSource: source }); app.mount('#milestones'); };
    const expand = async () => { document.querySelector('[data-milestone-player] > button').click(); await nextTick(); };
    beforeEach(() => {
        document.body.innerHTML = '<div id="milestones"></div>'; repair = vi.fn(); source = vi.fn();
        props = reactive({ busy: false, fleet: { available: true, workers: [] }, assessment: { game_id: 2026020800, cutoff: '2027-01-02T11:00:00Z', players: [{
            id: 1, generation: 1, player_id: 101, name: 'Test Player', status: 'complete', worker: null, error: null,
            payload: { version: 'player_milestones_v1', season_id: '20262027', cutoff_at: '2027-01-02T11:00:00Z', source_issue_count: 0, source_issues: [], limits: {},
                comparisons: { g: { current: { confirmed: true, total: 28, games: 40 }, last_season: { season_id: '20252026', confirmed: true, total: 30, games: 80 },
                    best_verified: { total: 40, season_ids: ['20242025', '20252026'], unverified_season_ids: [] } } },
                milestones: [{ milestone_id: 'nhl:101:2:20262027:g:season_total:round::30', metric: 'g', scope: 'season_total', target: 30, current_total: 28, previous_total: 27, distance: 2, status: 'approaching', trigger_game_id: null }],
            },
        }] } });
    });
    afterEach(() => { app?.unmount(); app = null; document.body.innerHTML = ''; });
    it('renders saved player identity and status in a compact accordion', () => { mount(); expect(document.querySelector('[data-milestone-player] > button').textContent).toContain('Test Player'); expect(document.body.textContent).toContain('complete · 1 milestones'); });
    it('keeps player details collapsed and inert initially', () => { mount(); expect(document.querySelector('[aria-expanded]').getAttribute('aria-expanded')).toBe('false'); expect(document.querySelector('#milestones-1').hasAttribute('inert')).toBe(true); });
    it('opens player details through the disclosure control', async () => { mount(); await expand(); expect(document.querySelector('[aria-expanded]').getAttribute('aria-expanded')).toBe('true'); expect(document.querySelector('#milestones-1').getAttribute('aria-hidden')).toBe('false'); });
    it('closes an expanded player without losing its saved data', async () => { mount(); await expand(); await expand(); expect(document.querySelector('[data-milestone-metric]').textContent).toContain('28 in 40 GP'); expect(document.querySelector('#milestones-1').getAttribute('aria-hidden')).toBe('true'); });
    it('shows current totals and actual appearances', async () => { mount(); await expand(); expect(document.querySelector('[data-milestone-metric]').textContent).toContain('28 in 40 GP'); });
    it('distinguishes last season from verified best seasons', async () => { mount(); await expand(); const text = document.querySelector('[data-milestone-metric]').textContent; expect(text).toContain('Last season 2025–26: 30'); expect(text).toContain('Highest verified total: 40'); expect(text).toContain('2024–25, 2025–26'); });
    it('does not present a missing prior season as zero', async () => { props.assessment.players[0].payload.comparisons.g.last_season.confirmed = false; mount(); await expand(); expect(document.querySelector('[data-milestone-metric]').textContent).toContain('No verified benchmark'); });
    it('shows confirmed zero values as zero', async () => { props.assessment.players[0].payload.comparisons.g.current.total = 0; mount(); await expand(); expect(document.querySelector('[data-milestone-metric]').textContent).toContain('0 in 40 GP'); });
    it('marks an unknown current statistic incomplete', async () => { props.assessment.players[0].payload.comparisons.g.current.confirmed = false; mount(); await expand(); expect(document.querySelector('[data-milestone-metric]').textContent).toContain('Incomplete'); });
    it('identifies approaching target and actual distance', async () => { mount(); await expand(); expect(document.querySelector('[data-milestone-item]').textContent).toContain('28 / 30 · approaching · 2 away'); });
    it('shows the game responsible for an achieved milestone', async () => { Object.assign(props.assessment.players[0].payload.milestones[0], { status: 'passed', current_total: 31, distance: 0, trigger_game_id: 2026020700 }); mount(); await expand(); expect(document.querySelector('[data-milestone-item]').textContent).toContain('Game 2026020700'); expect(document.querySelector('[data-milestone-item]').textContent).not.toContain('away'); });
    it('identifies retained values while replacement is queued', () => { props.assessment.players[0].status = 'queued'; mount(); expect(document.body.textContent).toContain('Previous saved values · replacement pending'); });
    it('shows observed worker identity rather than inferring activity from a queue', () => { props.assessment.players[0].status = 'running'; props.assessment.players[0].worker = { host: 'horizon-diq', pid: 123 }; props.fleet.workers = [{ state: 'busy', job: 'BuildNhlPlayerPregameTrendsJob', server: 'horizon-diq', pid: 123, player_trend_id: 1, player_trend_generation: 1 }]; mount(); expect(document.body.textContent).toContain('horizon-diq / 123 · Calculating milestones'); });
    it('shows an actionable error supplied by the worker', () => { props.assessment.players[0].error = 'Source changed; retry required'; mount(); expect(document.querySelector('[role="alert"]').textContent).toBe('Source changed; retry required'); });
    it('emits a scoped repair for the inspected game', () => { mount(); document.querySelector('[data-player-milestones] > button').click(); expect(repair).toHaveBeenCalledWith(2026020800); });
    it('prevents duplicate repair while milestone work is queued', () => { props.assessment.players[0].status = 'queued'; mount(); const button = document.querySelector('[data-player-milestones] > button'); expect(button.disabled).toBe(true); button.click(); expect(repair).not.toHaveBeenCalled(); });
    it('prevents repair during an outstanding page mutation', () => { props.busy = true; mount(); expect(document.querySelector('[data-player-milestones] > button').disabled).toBe(true); });
    it('offers preparation when no saved milestone cohort exists', () => { props.assessment.players = []; mount(); expect(document.querySelector('[data-player-milestones] > button').textContent).toBe('Prepare milestones'); expect(document.body.textContent).toContain('No saved milestones for this game'); });
    it('navigates an individual source issue with game statistic and tier', async () => { const issue = { tier: 2, dataset: 'game_summaries', game_id: 2026020700, metric: 'g', reason: 'counting_stat_missing_or_conflicting' }; props.assessment.players[0].payload.source_issues = [issue]; mount(); await expand(); const button = document.querySelector('#milestones-1 button'); expect(button.textContent).toContain('Goals · Game 2026020700'); button.click(); expect(source).toHaveBeenCalledWith(expect.objectContaining({ ...issue, detail: expect.stringContaining('Test Player: Goals'), origin: { area: 'players', player_id: 101 } })); });
    it('shows missing season evidence without a broken game link', async () => { props.assessment.players[0].payload.source_issues = [{ game_id: null, reason: 'prior_season_not_finished' }]; mount(); await expand(); expect(document.querySelector('#milestones-1').textContent).toContain('prior season not finished'); expect(document.querySelector('#milestones-1 button')).toBeNull(); });
    it('discloses unverified comparison seasons', async () => { props.assessment.players[0].payload.comparisons.g.best_verified.unverified_season_ids = ['20232024']; mount(); await expand(); expect(document.body.textContent).toContain('Unverified seasons: 2023–24'); });
    it('shows no qualifying targets without inventing achievements', async () => { props.assessment.players[0].payload.milestones = []; mount(); await expand(); expect(document.body.textContent).toContain('No qualifying milestone targets in the confirmed values'); expect(document.querySelector('[data-milestone-item]')).toBeNull(); });
    it('retains explicit cutoff and historical-depth limits', async () => { props.assessment.players[0].payload.limits.history_truncated = true; mount(); await expand(); expect(document.body.textContent).toContain('2027-01-02T11:00:00Z'); expect(document.body.textContent).toContain('newest 25 stored seasons'); });
    it('uses explicit reduced-motion transitions for accessible disclosure', () => { mount(); expect(document.querySelector('#milestones-1').className).toContain('motion-reduce:transition-none'); expect(document.querySelector('[aria-controls="milestones-1"]')).not.toBeNull(); });
    it('does not turn an unobserved claim into an executing worker', () => { props.assessment.players[0].status = 'running'; props.assessment.players[0].worker = { host: 'horizon-diq', pid: 123 }; mount(); expect(document.body.textContent).toContain('No executing worker observed'); expect(document.body.textContent).not.toContain('Calculating milestones'); });
    it('keeps unavailable worker telemetry distinct from zero executing workers', () => { props.assessment.players[0].status = 'running'; props.fleet.available = false; mount(); expect(document.body.textContent).toContain('Worker activity unavailable'); });

    it('labels a failed replacement as previous evidence while allowing retry', () => { props.assessment.players[0].status = 'failed'; mount(); expect(document.body.textContent).toContain('Previous saved values · replacement pending'); expect(document.querySelector('[data-player-milestones] > button').disabled).toBe(false); });

    it('shows independent career totals and their historical/current split', async () => {
        props.assessment.players[0].payload.career = { source_observed_at: '2027-01-02T09:00:00Z', metrics: { g: { confirmed: true, total: 397, prior_seasons_total: 390, season_total: 7 } } };
        mount(); await expand(); expect(document.querySelector('[data-career-evidence]').textContent).toContain('397 · prior seasons 390 + this season 7');
    });
    it('keeps unsupported career statistics unavailable without hiding season evidence', async () => {
        props.assessment.players[0].payload.career = { metrics: { h: { confirmed: false, reason: 'career_statistic_not_in_source' } } };
        mount(); await expand(); expect(document.querySelector('[data-career-evidence]').textContent).toContain('Unavailable · career statistic not in source');
        expect(document.querySelector('[data-milestone-metric]').textContent).toContain('28 in 40 GP');
    });

});
