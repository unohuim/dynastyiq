/* @vitest-environment jsdom */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, nextTick } from 'vue';
import GamePredictions from './GamePredictions.vue';

describe('Operational Game Predictions', () => {
    let app;
    let list;
    let fetcher;
    let automationSettings;
    const revision = { id: 4, source: 'api', prediction_available: true, is_canonical: true, away_goals: 2.2,
        home_goals: 3.1, total_goals: 5.3, winner: 'TOR', win_probability: .61, confidence: 67, public_confidence_score: 65.5, days_away: 0, qualified: true, predicted_at: '2026-10-22T15:00:00Z' };
    const settle = async () => { for (let i = 0; i < 15; i++) await Promise.resolve(); await nextTick(); };
    const button = text => [...document.querySelectorAll('button')].find(node => node.textContent.trim() === text);
    const mount = async () => {
        app = createApp(GamePredictions, { url: '/admin/game-predictions', today: '2026-10-22' });
        app.mount('#predictions'); await settle();
    };
    const input = async (node, value) => {
        node.value = value; node.dispatchEvent(new Event('input', { bubbles: true })); await nextTick();
        node.dispatchEvent(new Event('change', { bubbles: true })); await settle();
    };
    beforeEach(() => {
        vi.useFakeTimers(); vi.setSystemTime(new Date('2026-10-22T15:00:00Z'));
        document.head.innerHTML = '<meta name="csrf-token" content="test-csrf">';
        document.body.innerHTML = '<div id="predictions"></div>';
        list = { games: [{ nhl_game_id: 1, date: '2026-10-22', away: 'BOS', home: 'TOR', actual_away: null, actual_home: null,
            revision: { ...revision }, work: null }], runs: [{ id: 7, start_date: '2026-10-21', end_date: '2026-10-22', status: 'completed' }],
        run: null, current_page: 1, last_page: 1, total: 1 };
        automationSettings = { enabled: false, start_time: '06:00', frequency_hours: 24, settings: { trigger_mode: 'time', weekly_enabled: false, weekly_start_time: '03:00' } };
        fetcher = vi.fn(async (url, options) => {
            if (url.endsWith('/automation')) {
                if (options?.method === 'PUT') {
                    const posted = JSON.parse(options.body);
                    automationSettings = { ...posted, settings: { trigger_mode: posted.trigger_mode, weekly_enabled: posted.weekly_enabled, weekly_start_time: posted.weekly_start_time } };
                }
                return { ok: true, json: async () => structuredClone(automationSettings) };
            }
            const payload = options?.method === 'POST' ? { run_id: 8, total_games: 1 }
                : url.includes('/games/') ? { revisions: [{ ...revision }], current_page: 1, last_page: 1, total: 1 }
                : url.includes('/revisions/') ? { payload: { prediction: { score: 'saved' } }, evidence: { stack: 'Default' } } : list;
            return { ok: true, json: async () => structuredClone(payload) };
        });
        vi.stubGlobal('fetch', fetcher);
    });
    afterEach(() => {
        app?.unmount(); app = null; delete window.Echo; vi.useRealTimers(); vi.unstubAllGlobals(); document.body.innerHTML = ''; document.head.innerHTML = '';
    });

    it('starts on the backend supplied date', async () => {
        await mount(); expect(document.querySelector('input[type=date]').value).toBe('2026-10-22');
        expect(fetcher.mock.calls[0][0]).toContain('start_date=2026-10-22');
    });
    it('shows one date until range mode is enabled', async () => {
        await mount(); expect(document.querySelectorAll('input[type=date]')).toHaveLength(1);
        document.querySelector('input[type=checkbox]').click(); await nextTick();
        expect(document.querySelectorAll('input[type=date]')).toHaveLength(2);
    });
    it('constrains the end-date picker to the start date', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await nextTick();
        expect(document.querySelectorAll('input[type=date]')[1].min).toBe('2026-10-22');
    });
    it('submits a single date to the operational run endpoint', async () => {
        await mount(); button('Run Predictions').click(); await settle();
        const call = fetcher.mock.calls.find(([, options]) => options.method === 'POST');
        expect(call[0]).toBe('/admin/game-predictions/runs');
        expect(JSON.parse(call[1].body)).toEqual({ start_date: '2026-10-22', end_date: '2026-10-22' });
    });
    it('submits the inclusive selected range', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await nextTick();
        await input(document.querySelectorAll('input[type=date]')[1], '2026-10-24');
        button('Run Predictions').click(); await settle();
        expect(JSON.parse(fetcher.mock.calls.find(([, options]) => options.method === 'POST')[1].body).end_date).toBe('2026-10-24');
    });
    it('includes the existing CSRF token when starting work', async () => {
        await mount(); button('Run Predictions').click(); await settle();
        expect(fetcher.mock.calls.find(([, options]) => options.method === 'POST')[1].headers['X-CSRF-TOKEN']).toBe('test-csrf');
    });
    it('shows immediate run feedback and emits the existing toast event', async () => {
        const listener = vi.fn(); window.addEventListener('toast', listener);
        await mount(); button('Run Predictions').click(); await settle();
        expect(document.body.textContent).toContain('Prediction run #8 created for 1 games.');
        expect(listener).toHaveBeenCalledOnce(); window.removeEventListener('toast', listener);
    });
    it('shows away-home projected scores from the latest saved revision', async () => {
        await mount(); expect(document.querySelector('tbody').textContent).toContain('2.20–3.10');
    });
    it('keeps win probability distinct from confidence', async () => {
        await mount(); expect(document.querySelector('tbody').textContent).toContain('61.0%');
        expect(document.querySelector('tbody').textContent).toContain('67.00%');
    });
    it('replaces qualification with separate public confidence and forecast horizon columns', async () => {
        list.games[0].revision.qualified = false; await mount();
        const headers = [...document.querySelectorAll('thead th')].map(node => node.textContent);
        expect(headers).toContain('Internal Conf');
        expect(headers).toContain('Public Conf');
        expect(headers).toContain('Days Away');
        expect(headers).not.toContain('Qualified');
        expect(document.querySelector('[data-public-confidence]').textContent).toBe('65.50%');
        expect(document.querySelector('[data-days-away]').textContent).toBe('0');
        expect(document.querySelector('tbody').textContent).toContain('TOR');
    });
    it('does not fabricate a score before any successful calculation', async () => {
        list.games[0].revision = null; await mount();
        expect(document.querySelector('tbody').textContent).not.toContain('2.20–3.10');
        expect(document.querySelector('tbody').textContent).toContain('—');
    });
    it('replaces actual scores with predicted spread immediately before total goals', async () => {
        list.games[0].actual_away = 3; list.games[0].actual_home = 4; await mount();
        const headers = [...document.querySelectorAll('thead th')].map(node => node.textContent);
        expect(headers.slice(2, 4)).toEqual(['Spread', 'Total goals']);
        expect(headers.some(label => label.includes('Actual'))).toBe(false);
        expect(document.querySelector('tbody tr').children[2].textContent).toBe('0.90');
        expect(document.querySelector('tbody').textContent).not.toContain('3–4');
    });
    it.each([[3.1, 2.2, '0.90'], [2.2, 3.1, '0.90'], [0, 0, '0.00'], [null, 3, '—'], [3, null, '—']])(
        'shows absolute predicted spread for away %s and home %s', async (away, home, expected) => {
            list.games[0].revision.away_goals = away;
            list.games[0].revision.home_goals = home;
            await mount();
            expect(document.querySelector('tbody tr').children[2].textContent).toBe(expected);
        }
    );
    it('leaves spread unavailable before a prediction exists', async () => {
        list.games[0].revision = null;
        await mount();
        expect(document.querySelector('tbody tr').children[2].textContent).toBe('—');
    });
    it('retains the latest score while a newer work item fails', async () => {
        list.games[0].work = { status: 'failed', last_error: 'Missing lineup' }; await mount();
        expect(document.querySelector('tbody').textContent).toContain('2.20–3.10');
        expect(document.querySelector('tbody').textContent).toContain('Missing lineup');
    });
    it('counts completed unavailable and failed items toward visible progress', async () => {
        list.run = { id: 8, status: 'running', total_games: 5, counts: { completed: 2, unavailable: 1, failed: 1 } }; await mount();
        expect(document.querySelector('progress').value).toBe(4);
        expect(document.querySelector('progress').max).toBe(5);
    });
    it('opens saved history without running predictions', async () => {
        await mount(); button('Revisions').click(); await settle();
        expect(fetcher.mock.calls.some(([url]) => url.includes('/games/1/revisions'))).toBe(true);
        expect(fetcher.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
        expect(button('Revisions').getAttribute('aria-expanded')).toBe('true');
    });
    it('closes expanded history on a second click', async () => {
        await mount(); button('Revisions').click(); await settle(); button('Revisions').click(); await settle();
        expect(button('Revisions').getAttribute('aria-expanded')).toBe('false');
    });
    it('loads complete frozen evidence only on request', async () => {
        await mount(); button('Revisions').click(); await settle(); button('Saved inputs & result').click(); await settle();
        expect(fetcher.mock.calls.some(([url]) => url.endsWith('/revisions/4'))).toBe(true);
        expect(document.querySelector('pre').textContent).toContain('Default');
    });
    it('hides evidence on a second click', async () => {
        await mount(); button('Revisions').click(); await settle(); button('Saved inputs & result').click(); await settle();
        button('Saved inputs & result').click(); await settle(); expect(document.querySelector('pre')).toBeNull();
    });
    it('shows a calm empty state when no stored games match', async () => {
        list.games = []; list.total = 0; await mount();
        expect(document.body.textContent).toContain('No stored games for these dates.');
    });
    it('shows server validation errors from a rejected run', async () => {
        await mount(); fetcher.mockImplementationOnce(async () => ({ ok: false, json: async () => ({ errors: { stack: ['Select a default stack.'] } }) }));
        button('Run Predictions').click(); await settle();
        expect(document.querySelector('[role=alert]').textContent).toBe('Select a default stack.');
    });
    it('refreshes the list immediately when a date is selected without recalculating', async () => {
        await mount(); await input(document.querySelector('input[type=date]'), '2026-10-25');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-25');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-25');
        expect(fetcher.mock.calls.every(([, options]) => !options.method)).toBe(true);
        expect(button('View Results')).toBeUndefined();
    });
    it('switches to a selected previous runs dates and id', async () => {
        await mount(); const select = document.querySelector('select'); select.value = '7';
        select.dispatchEvent(new Event('change', { bubbles: true })); await settle();
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-21');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('run_id=7');
    });
    it('paginates game results without recalculating', async () => {
        list.last_page = 2; await mount(); button('Next').click(); await settle();
        expect(fetcher.mock.calls.at(-1)[0]).toContain('page=2');
        expect(fetcher.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
    });
    it('polls only reads while the tab is mounted', async () => {
        await mount(); const before = fetcher.mock.calls.length;
        await vi.advanceTimersByTimeAsync(5000); await settle(); expect(fetcher.mock.calls.length).toBeGreaterThan(before);
        expect(fetcher.mock.calls.every(([, options]) => !options.method)).toBe(true);
    });
    it('stops polling when the tab unmounts', async () => {
        await mount(); app.unmount(); app = null; const before = fetcher.mock.calls.length;
        await vi.advanceTimersByTimeAsync(15000); expect(fetcher.mock.calls.length).toBe(before);
    });
    it('aborts in-flight reads on unmount', async () => {
        let signal;
        fetcher.mockImplementation((_url, options) => { signal = options.signal; return new Promise(() => {}); });
        await mount(); app.unmount(); app = null; expect(signal.aborted).toBe(true);
    });
    it('escapes saved reasons instead of interpreting them as HTML', async () => {
        await mount(); list.games[0].work = { status: 'failed', last_error: '<img src=x onerror=alert(1)>' };
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('tbody img')).toBeNull();
        expect(document.querySelector('tbody').textContent).toContain('<img src=x onerror=alert(1)>');
    });
    it('moves to the previous day and fetches its games', async () => {
        await mount(); document.querySelector('[aria-label="Previous day"]').click(); await settle();
        expect(document.querySelector('input[type=date]').value).toBe('2026-10-21');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-21');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-21');
    });
    it('moves to the next day and fetches its games', async () => {
        await mount(); document.querySelector('[aria-label="Next day"]').click(); await settle();
        expect(document.querySelector('input[type=date]').value).toBe('2026-10-23');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-23');
    });
    it('fetches the inclusive range as soon as the second date is selected', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        await input(document.querySelector('#prediction-end-date'), '2026-10-25');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-22');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-25');
    });
    it('moves the range end independently with its arrows', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        document.querySelector('[aria-label="Next end date"]').click(); await settle();
        expect(document.querySelector('#prediction-end-date').value).toBe('2026-10-23');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-22');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-23');
    });
    it('moves the range start independently with its arrows', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        document.querySelector('[aria-label="Previous start date"]').click(); await settle();
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-21');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-22');
    });
    it('disables arrows that would reverse a same-day range', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        expect(document.querySelector('[aria-label="Next start date"]').disabled).toBe(true);
        expect(document.querySelector('[aria-label="Previous end date"]').disabled).toBe(true);
    });
    it('does not fetch incomplete selections or retain stale game rows', async () => {
        await mount(); const before = fetcher.mock.calls.length;
        await input(document.querySelector('#prediction-start-date'), '');
        expect(fetcher.mock.calls.length).toBe(before);
        expect(document.querySelector('tbody').textContent).not.toContain('BOS');
        expect(document.querySelector('[role=alert]').textContent).toContain('Choose valid dates');
        expect(button('Run Predictions').disabled).toBe(true);
    });
    it('does not fetch a reversed range until the second date becomes valid', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        const before = fetcher.mock.calls.length;
        await input(document.querySelector('#prediction-start-date'), '2026-10-24');
        expect(fetcher.mock.calls.length).toBe(before);
        expect(document.querySelector('[role=alert]').textContent).toContain('End date');
        await input(document.querySelector('#prediction-end-date'), '2026-10-25');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('start_date=2026-10-24');
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-25');
    });
    it('handles month year and leap-day boundaries as calendar days', async () => {
        await mount(); await input(document.querySelector('#prediction-start-date'), '2027-01-01');
        document.querySelector('[aria-label="Previous day"]').click(); await settle();
        expect(document.querySelector('#prediction-start-date').value).toBe('2026-12-31');
        await input(document.querySelector('#prediction-start-date'), '2028-03-01');
        document.querySelector('[aria-label="Previous day"]').click(); await settle();
        expect(document.querySelector('#prediction-start-date').value).toBe('2028-02-29');
    });
    it('returns to single-date results when range mode is disabled', async () => {
        await mount(); document.querySelector('input[type=checkbox]').click(); await settle();
        await input(document.querySelector('#prediction-end-date'), '2026-10-25');
        document.querySelector('input[type=checkbox]').click(); await settle();
        expect(fetcher.mock.calls.at(-1)[0]).toContain('end_date=2026-10-22');
        expect(document.querySelector('#prediction-end-date')).toBeNull();
    });

    it('does not start predictions when a date field submits the form', async () => {
        await mount(); document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle(); expect(fetcher.mock.calls.every(([, options]) => !options.method)).toBe(true);
    });

    it('shows the saved total beside the normalized away-home score and in revisions', async () => {
        await mount();
        expect([...document.querySelectorAll('thead th')].map(node => node.textContent)).toContain('Total goals');
        expect(document.querySelector('tbody').textContent).toContain('5.30');
        button('Revisions').click(); await settle();
        expect(document.body.textContent).toContain('Total 5.30');
    });
    it('leaves missing historical totals blank instead of recalculating them', async () => {
        delete list.games[0].revision.total_goals;
        await mount();
        expect(document.querySelectorAll('tbody tr')[0].children[3].textContent).toBe('—');
    });


    it('shows an Engine Time column with total elapsed timing explained', async () => {
        list.games[0].engine_time_seconds = 12;
        await mount();
        expect([...document.querySelectorAll('thead th')].map(node => node.textContent)).toContain('Engine Time');
        const cell = document.querySelector('[data-engine-time]');
        expect(cell.textContent).toBe('12s');
        expect(cell.title).toContain('including queue and preparation waits');
    });
    it.each([[0, '0s'], [59, '59s'], [60, '1m'], [85, '1m 25s'], [300, '5m'], [3600, '60m']])(
        'formats %s seconds as %s', async (seconds, expected) => {
            list.games[0].engine_time_seconds = seconds;
            await mount();
            expect(document.querySelector('[data-engine-time]').textContent).toBe(expected);
        },
    );
    it.each([null, undefined, '', -1, 'invalid'])('keeps unavailable timing blank for %s', async value => {
        list.games[0].engine_time_seconds = value;
        await mount();
        expect(document.querySelector('[data-engine-time]').textContent).toBe('—');
    });
    it('updates engine time through the existing polling response', async () => {
        list.games[0].engine_time_seconds = 55;
        list.games[0].work = { status: 'queued' };
        await mount();
        expect(document.querySelector('[data-engine-time]').textContent).toBe('55s');
        list.games[0].engine_time_seconds = 60;
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('[data-engine-time]').textContent).toBe('1m');
        list.games[0].engine_time_seconds = 85;
        list.games[0].work.status = 'completed';
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('[data-engine-time]').textContent).toBe('1m 25s');
        await vi.advanceTimersByTimeAsync(10000); await settle();
        expect(document.querySelector('[data-engine-time]').textContent).toBe('1m 25s');
    });
    it('keeps revision disclosure rows aligned under the timing column', async () => {
        await mount(); button('Revisions').click(); await settle();
        expect(document.querySelector('tbody td[colspan]').getAttribute('colspan')).toBe('12');
    });

    it('shows missing historical public confidence and horizon without inventing values', async () => {
        delete list.games[0].revision.public_confidence_score;
        delete list.games[0].revision.days_away;
        await mount();
        expect(document.querySelector('[data-public-confidence]').textContent).toBe('—');
        expect(document.querySelector('[data-days-away]').textContent).toBe('—');
        expect(document.querySelector('tbody').textContent).toContain('67.00%');
    });
    it('shows future forecast horizons and both confidences in expanded history', async () => {
        list.games[0].revision.days_away = 3;
        await mount();
        expect(document.querySelector('[data-days-away]').textContent).toBe('3');
        button('Revisions').click(); await settle();
        const history = document.querySelector('tbody td[colspan]');
        expect(history.textContent).toContain('67.00% internal confidence');
        expect(history.textContent).toContain('65.50% public confidence');
        expect(history.textContent).toContain('0 days away');
    });

    it('preserves zero public confidence and zero days away as explicit values', async () => {
        list.games[0].revision.public_confidence_score = 0;
        list.games[0].revision.days_away = 0;
        await mount();
        expect(document.querySelector('[data-public-confidence]').textContent).toBe('0.00%');
        expect(document.querySelector('[data-days-away]').textContent).toBe('0');
    });

    it('opens automation from the top right gear without starting a prediction', async () => {
        await mount();
        document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        expect(document.querySelector('[role=dialog]').textContent).toContain('Prediction automation');
        expect(fetcher.mock.calls.some(([url]) => url.endsWith('/automation'))).toBe(true);
        expect(fetcher.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
        expect(document.querySelector('section[aria-label="Game Predictions"]').hasAttribute('inert')).toBe(true);
    });

    it('shows disabled daily six AM defaults and an always visible start time in time mode', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        expect(document.querySelector('[role=switch]').checked).toBe(false);
        expect(document.querySelector('#prediction-trigger-mode').value).toBe('time');
        expect(document.querySelector('[aria-label="Nightly start time"]').value).toBe('06:00');
        expect(document.querySelector('input[type=number]').value).toBe('24');
        await input(document.querySelector('input[type=number]'), '3');
        expect(document.querySelector('[aria-label="Nightly start time"]')).not.toBeNull();
    });

    it('switches to event mode instead of combining triggers and preserves timing edits', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        await input(document.querySelector('[aria-label="Nightly start time"]'), '08:15');
        await input(document.querySelector('#prediction-trigger-mode'), 'event');
        expect(document.querySelector('[aria-label="Nightly start time"]')).toBeNull();
        expect(document.querySelector('input[type=number]')).toBeNull();
        expect(document.querySelector('[role=dialog]').textContent).toContain("today's pregame context");
        await input(document.querySelector('#prediction-trigger-mode'), 'time');
        expect(document.querySelector('[aria-label="Nightly start time"]').value).toBe('08:15');
    });

    it('saves the master toggle trigger and timing with CSRF through the settings endpoint', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        document.querySelector('[role=switch]').click(); await settle();
        await input(document.querySelector('#prediction-trigger-mode'), 'event');
        button('Save settings').click(); await settle();
        const call = fetcher.mock.calls.find(([, options]) => options.method === 'PUT');
        expect(call[0]).toBe('/admin/game-predictions/automation');
        expect(call[1].headers['X-CSRF-TOKEN']).toBe('test-csrf');
        expect(JSON.parse(call[1].body)).toEqual({ enabled: true, trigger_mode: 'event', start_time: '06:00', frequency_hours: 24, weekly_enabled: false, weekly_start_time: '03:00' });
        expect(document.querySelector('[role=dialog]').textContent).toContain('settings saved');
    });

    it('retains user settings and shows inline validation after a failed save', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        await input(document.querySelector('[aria-label="Nightly start time"]'), '08:15');
        fetcher.mockImplementationOnce(async () => ({ ok: false, json: async () => ({ errors: { start_time: ['Choose a valid time.'] } }) }));
        button('Save settings').click(); await settle();
        expect(document.querySelector('[role=dialog] [role=alert]').textContent).toBe('Choose a valid time.');
        expect(document.querySelector('[aria-label="Nightly start time"]').value).toBe('08:15');
        expect(button('Save settings').disabled).toBe(false);
    });

    it('disables saving until settings load and permits a scoped retry', async () => {
        await mount();
        fetcher.mockImplementationOnce(async () => ({ ok: false, json: async () => ({ message: 'Settings unavailable.' }) }));
        document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        expect(button('Save settings').disabled).toBe(true);
        expect(document.querySelector('[role=dialog] [role=alert]').textContent).toBe('Settings unavailable.');
        button('Retry').click(); await settle();
        expect(button('Save settings').disabled).toBe(false);
    });

    it('closes with Escape and restores focus and the previous body scrolling', async () => {
        document.body.style.overflow = 'auto';
        await mount(); const gear = document.querySelector('[aria-label="Configure prediction automation"]');
        gear.focus(); gear.click(); await settle();
        const panel = document.querySelector('[role=dialog]');
        expect(document.activeElement).toBe(panel);
        expect(document.body.style.overflow).toBe('hidden');
        panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); await settle();
        expect(gear.getAttribute('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(gear);
        expect(document.body.style.overflow).toBe('auto');
        document.body.style.overflow = '';
    });

    it('traps forward and backward keyboard navigation inside the drawer', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        const panel = document.querySelector('[role=dialog]');
        const close = document.querySelector('[aria-label="Close prediction automation"]');
        const save = button('Save settings');
        save.focus(); save.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));
        expect(document.activeElement).toBe(close);
        close.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true }));
        expect(document.activeElement).toBe(save);
        expect(panel.getAttribute('aria-modal')).toBe('true');
    });

    it('blocks duplicate saves and does not dismiss while a save is pending', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        let finish;
        fetcher.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
        button('Save settings').click(); await settle();
        expect(button('Saving…').disabled).toBe(true);
        document.querySelector('[role=dialog]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })); await settle();
        expect(document.querySelector('[aria-label="Configure prediction automation"]').getAttribute('aria-expanded')).toBe('true');
        finish({ ok: true, json: async () => automationSettings }); await settle();
        expect(fetcher.mock.calls.filter(([, options]) => options.method === 'PUT')).toHaveLength(1);
    });

    it('keeps the prediction table mounted and stable during automation edits and polling', async () => {
        await mount(); const row = document.querySelector('tbody tr');
        document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        await input(document.querySelector('[aria-label="Nightly start time"]'), '09:00');
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('tbody tr')).toBe(row);
        expect(document.querySelector('[aria-label="Nightly start time"]').value).toBe('09:00');
    });

    it('aborts drawer reads and restores scrolling when the tab unmounts', async () => {
        await mount(); let signal;
        fetcher.mockImplementationOnce((_url, options) => { signal = options.signal; return new Promise(() => {}); });
        document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        app.unmount(); app = null;
        expect(signal.aborted).toBe(true);
        expect(document.body.style.overflow).toBe('');
    });

    it('uses independent motion transitions and honors reduced motion', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        // Vue keeps motion in declarative Transition classes; the rendered panel remains fixed outside the table.
        expect(document.querySelector('[role=dialog]').className).toContain('fixed');
        expect(document.querySelector('section[aria-label="Game Predictions"] [role=dialog]')).toBeNull();
        expect(document.querySelector('[aria-label="Configure prediction automation"]').className).toContain('motion-reduce:transition-none');
    });

    it('shows latest background attempt separately from the saved forecast', async () => {
        list.games[0].work = { created_at: '2026-10-22T15:10:00Z', trigger_source: 'api', status: 'queued', phase: 'history',
            progress_current: 25, progress_total: 3000, attempts: 4, failures: 1, recoveries: 0, heartbeat_at: '2026-10-22T15:11:00Z' };
        await mount();
        const activity = document.querySelector('[data-prediction-activity]');
        expect(activity.textContent).toContain('Saved');
        expect(activity.querySelector('[data-attempt-time]').textContent).toContain('Latest attempt');
        expect(activity.textContent).toContain('api');
        expect(activity.textContent).toContain('25 / 3000');
        expect(activity.textContent).toContain('Retries 1');
        expect(document.querySelector('tbody').textContent).toContain('2.20–3.10');
    });

    it('shows the exact game lineup protection reason from tracked work', async () => {
        list.games[0].work = { status: 'running', phase: 'calculating', lineup_lock_reason: 'This game is calculating; lineup is protected.' };
        await mount();
        expect(document.querySelector('[data-prediction-activity]').textContent).toContain('This game is calculating; lineup is protected.');
    });

    it('subscribes to private prediction activity without changing the import channel', async () => {
        const listen = vi.fn();
        window.Echo = { private: vi.fn(() => ({ listen })) };
        await mount();
        expect(window.Echo.private).toHaveBeenCalledWith('admin.predictions');
        expect(listen.mock.calls[0][0]).toBe('.admin.nhl-predictions.updated');
        delete window.Echo;
    });

    it('coalesces broadcast checkpoint bursts into one quiet read', async () => {
        let callback;
        window.Echo = { private: vi.fn(() => ({ listen: (_name, handler) => { callback = handler; }, stopListening: vi.fn() })) };
        await mount();
        const row = document.querySelector('tbody tr');
        const before = fetcher.mock.calls.length;
        callback(); callback(); callback();
        await vi.advanceTimersByTimeAsync(750); await settle();
        expect(fetcher.mock.calls.length).toBe(before + 1);
        expect(document.querySelector('tbody tr')).toBe(row);
        expect(document.querySelector('[role=alert]')).toBeNull();
        delete window.Echo;
    });

    it('unsubscribes its own listener and cancels pending invalidation on unmount', async () => {
        let callback;
        const stop = vi.fn();
        window.Echo = { private: vi.fn(() => ({ listen: (_name, handler) => { callback = handler; }, stopListening: stop })) };
        await mount();
        const before = fetcher.mock.calls.length;
        callback();
        app.unmount(); app = null;
        await vi.advanceTimersByTimeAsync(15000);
        expect(stop).toHaveBeenCalledWith('.admin.nhl-predictions.updated', callback);
        expect(fetcher.mock.calls.length).toBe(before);
        delete window.Echo;
    });

    it('keeps the table visible without a background error banner when polling fails', async () => {
        await mount();
        const row = document.querySelector('tbody tr');
        fetcher.mockImplementationOnce(async () => ({ ok: false, json: async () => ({ message: 'Reconnecting' }) }));
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('tbody tr')).toBe(row);
        expect(document.querySelector('[role=alert]')).toBeNull();
        expect(document.body.textContent).not.toContain('Reconnecting');
    });

    it('shows updated attempt activity when a background run supersedes the selected run', async () => {
        list.run = { id: 7, status: 'completed', total_games: 1, counts: { completed: 1 } };
        await mount();
        const row = document.querySelector('tbody tr');
        list.games[0].work = { id: 99, run_id: 9, trigger_source: 'lineup', status: 'running', phase: 'lineups',
            attempts: 1, failures: 0, recoveries: 0, created_at: '2026-10-22T15:12:00Z' };
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('tbody tr')).toBe(row);
        expect(document.querySelector('[data-prediction-activity]').textContent).toContain('lineup');
        expect(document.querySelector('[data-prediction-activity]').textContent).toContain('Running');
    });

    it('replaces an obsolete attempt error on the next activity read', async () => {
        list.games[0].work = { status: 'failed', phase: 'failed', last_error: 'Obsolete dependency 217' };
        await mount();
        list.games[0].work = { status: 'queued', phase: 'evidence', last_error: null };
        await vi.advanceTimersByTimeAsync(5000); await settle();
        expect(document.querySelector('[data-prediction-activity]').textContent).not.toContain('Obsolete dependency 217');
        expect(document.querySelector('[data-prediction-activity]').textContent).toContain('evidence');
    });

    it('labels an existing game without a forecast or attempt as Queued', async () => {
        list.games[0].revision = null;
        list.games[0].work = null;
        await mount();
        const activity = document.querySelector('[data-prediction-activity]');
        expect(activity.textContent.trim()).toBe('Queued');
        expect(activity.textContent).not.toContain('Saved');
        expect(activity.textContent).not.toContain('Not started');
    });

    it('labels a queued attempt without a forecast once and omits the empty saved label', async () => {
        list.games[0].revision = null;
        list.games[0].work = { status: 'queued', phase: 'queued' };
        await mount();
        const activity = document.querySelector('[data-prediction-activity]');
        expect(activity.textContent).toContain('Queued');
        expect(activity.textContent).not.toContain('Saved');
        expect(activity.textContent).not.toContain('Queued · queued');
    });

    it('shows the running stage instead of Queued while the first prediction is being calculated', async () => {
        list.games[0].revision = null;
        list.games[0].work = { status: 'running', phase: 'history' };
        await mount();
        const activity = document.querySelector('[data-prediction-activity]');
        expect(activity.textContent).toContain('Running · history');
        expect(activity.textContent).not.toContain('Queued');
        expect(activity.textContent).not.toContain('Saved');
    });

    it('explains that time based automation covers today through Sunday', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        expect(document.querySelector('[role=dialog]').textContent).toContain('today through Sunday');
    });

    it('keeps context event automation described as current day only', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        await input(document.querySelector('#prediction-trigger-mode'), 'event');
        expect(document.querySelector('[role=dialog]').textContent).toContain('today’s upcoming games');
        expect(document.querySelector('[role=dialog]').textContent).not.toContain('today through Sunday');
    });

    it('shows a separate weekly switch with a three AM Sunday default', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        expect(document.querySelector('[aria-label="Weekly preview enabled"]').checked).toBe(false);
        expect(document.querySelector('[aria-label="Weekly start time"]').value).toBe('03:00');
        expect(document.querySelector('[role=dialog]').textContent).toContain('next Monday–Sunday');
    });
    it('saves weekly timing alongside the existing daily settings without starting predictions', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        document.querySelector('[aria-label="Weekly preview enabled"]').click(); await nextTick();
        await input(document.querySelector('[aria-label="Weekly start time"]'), '03:15');
        button('Save settings').click(); await settle();
        const call = fetcher.mock.calls.find(([, options]) => options.method === 'PUT');
        expect(JSON.parse(call[1].body)).toMatchObject({ weekly_enabled: true, weekly_start_time: '03:15', start_time: '06:00' });
        expect(fetcher.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
    });
    it('retains weekly controls when the daily trigger is changed to a context event', async () => {
        await mount(); document.querySelector('[aria-label="Configure prediction automation"]').click(); await settle();
        await input(document.querySelector('#prediction-trigger-mode'), 'event');
        expect(document.querySelector('[aria-label="Nightly start time"]')).toBeNull();
        expect(document.querySelector('[aria-label="Weekly start time"]').value).toBe('03:00');
    });

});
