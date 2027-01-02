/* @vitest-environment jsdom */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, nextTick, reactive } from 'vue';
import Dashboard from './Dashboard/Index.vue';

const navigation = vi.hoisted(() => ({ get: vi.fn(), reload: vi.fn() }));
vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null }, router: navigation }));

describe('NHL dashboard', () => {
    let app;
    let data;
    const story = id => ({ id: String(id), title: `Story ${id}`, summary: `Summary ${id}`, category: 'NHL News',
        url: `https://www.nhl.com/news/story-${id}`, image_url: `/story-${id}.jpg`, published_at: '2026-10-21T12:00:00Z' });
    const section = title => [...document.querySelectorAll('section')].find(node => node.querySelector('h2')?.textContent === title);
    const metrics = ['goals', 'assists', 'points', 'sog', 'hits', 'blocks', 'satf', 'sata', 'xgf', 'xga'];
    const labels = ['G', 'A', 'PTS', 'SOG', 'Hits', 'Blocks', 'SATF', 'SATA', 'xGF', 'xGA'];
    const trendCards = (goalies = false) => (goalies ? [['goalie_save_pct', 'SV%', 'percent_0_100'], ['goalie_gaa', 'GAA', 'goals_per_60_minutes']]
        : [['production_g', 'G/GP', 'per_appearance'], ['trend_EV_sog_per_60', 'EV SOG/60', 'shots_on_goal_per_60']]).map(([metric, label, unit]) => {
        const candidates = Object.fromEntries(Array.from({ length: 10 }, (_, index) => [100 + index, { value: 12 - index, baseline_value: 8,
            delta: 4 - index, unit, percentage_change: (4 - index) / 8 * 100, sample: { games: 5, toi_seconds: 1200 },
            historical_sample: { games: 150, toi_seconds: 30000 }, season_sample: { games: 0 },
            baseline: { quarter: 1, historical_weight: 1, season_weight: 0 }, fact_id: `fact-${metric}-${index}`, revision: 1,
            cutoff_at: '2026-10-22T10:00:00Z', game_id: 2026020001,
            player: { ...data.performers[0], nhl_player_id: 100 + index, name: `Trend ${index + 1}`, sample_games: 5, position: goalies ? 'G' : 'C' },
            stories: [{ text: 'F2 → F1', state: 'projected' }] }]));
        return { metric, label, unit, kind: 'comparison', candidates,
            orders: { all: [109, 108, 107, 100, 106, 101, 102, 105, 103, 104], up: [100, 101, 102, 103], down: [109, 108, 107, 106, 105] } };
    });
    const mount = () => {
        if (!data.top_players) {
            const cards = metrics.map((metric, index) => {
                const player = data.performers.length ? { ...data.performers[index % data.performers.length], sample_games: 5 } : null;
                return { metric, label: labels[index], direction: ['sata', 'xga'].includes(metric) ? 'lowest' : 'highest', value: index + 1, per_game: (index + 1) / 5, player,
                    leaders: player ? Array.from({ length: 10 }, (_, rank) => ({ value: 10 - rank, per_game: (10 - rank) / 5,
                        player: { ...player, nhl_player_id: 100 + rank, name: `Leader ${rank + 1}` } })) : [] };
            });
            const goalies = ['wins', 'gp', 'saves', 'sa', 'ga', 'toi', 'gaa', 'sv_pct', 'gsax'].map(metric => ({ metric,
                label: metric, direction: ['ga', 'gaa'].includes(metric) ? 'lowest' : 'highest', value: metric === 'sv_pct' ? 38 / 39 : metric === 'toi' ? 3600 : 2,
                player: { ...data.performers[0], name: 'Goalie Leader', position: 'G', sample_games: 5 } }));
            data.top_players = { default_tab: 'tonight', date: '2026-10-22', last_night_date: '2026-10-21', filters: { games: 5, start: null, end: null },
                boards: { last_night: { skaters: cards, goalies }, tonight: { skaters: cards, goalies }, trending: { skaters: trendCards(), goalies: trendCards(true) } }, trends: { status: 'ready' } };
        }
        data = reactive(data); app = createApp(Dashboard, { dashboard: data }); app.mount('#dashboard'); };
    beforeEach(() => {
        for (const part of document.cookie.split(';')) {
            const name = part.trim().split('=')[0];
            if (name.startsWith('diq_tp_')) document.cookie = `${name}=; Max-Age=0; Path=/`;
        }
        navigation.get.mockReset();
        navigation.reload.mockReset();
        document.body.innerHTML = '<div id="dashboard"></div>';
        data = {
            featured: [story(1), story(2), story(3)], headlines: [story(4), story(5), story(6), story(7), story(8), story(9)],
            line_combinations: [{ unit_id: 1, game_id: 1, team: 'TOR', players: ['Alpha', 'Beta', 'Gamma'],
                gf: 2, ga: 0, goal_diff: 2, cf: 13, ca: 7, corsi: 6, cf_pct: 65, shifts: 8, toi_seconds: 425, url: '/stats/units?nhl_game_id=1' }], performance_date: '2026-10-21',
            performers: [1, 2, 3, 4].map(id => ({ nhl_player_id: id, name: `Player ${id}`, avatar: `/player-${id}.png`,
                team: 'TOR', team_logo: '/tor.svg', position: 'C', url: `/players/${id}`, goalie: false,
                goals: 1, assists: 2, points: 3, badge: '3-point night' })),
            transactions: [{ id: 1, name: 'Player Move', description: 'A real signing', type: 'Signing', team: 'TOR', date: '2026-10-21', url: '/transactions' }],
            injuries: [{ id: 1, name: 'Injured Player', availability: 'out', position: 'C', team: 'TOR', body_part: 'Upper body', url: '/injuries' }],
            team_trends: [
                { team: 'TOR', offense: 4, defense: 3, special_teams: .8, offense_delta: .5, defense_delta: .1, special_teams_delta: .2, offense_delta_pct: 100 / 7, defense_delta_pct: 100 / 29, special_teams_delta_pct: 100 / 3, url: '/games' },
                { team: 'BOS', offense: 3, defense: 2, special_teams: .9, offense_delta: -.1, defense_delta: -.3, special_teams_delta: .1, offense_delta_pct: -100 / 31, defense_delta_pct: -300 / 23, special_teams_delta_pct: 12.5, url: '/games' },
            ],
            player_trends: [
                { nhl_player_id: 1, name: 'Rising Player', position: 'C', team: 'TOR', current: 1.4, previous: 1, delta: .4, delta_pct: 40, breakout: false, url: '/players/1' },
                { nhl_player_id: 2, name: 'Falling Player', position: 'D', team: 'BOS', current: .5, previous: 1, delta: -.5, delta_pct: -50, breakout: false, url: '/players/2' },
                { nhl_player_id: 3, name: 'Breakout Player', position: 'RW', team: 'TOR', current: 1, previous: 0, delta: 1, delta_pct: null, breakout: true, url: '/players/3' },
            ],
            news_unavailable: false, news_updated_at: '2026-10-22T12:00:00Z', query: '', search: null,
            links: { news: 'https://www.nhl.com/news', line_combinations: '/stats/units', stats: '/stats', transactions: '/transactions', injuries: '/injuries', games: '/games' },
        };
    });
    afterEach(() => { app?.unmount(); app = null; document.body.innerHTML = ''; vi.useRealTimers(); });

    it('renders all fetched stories while reserving only the first three for desktop', () => {
        mount();
        const cards = [...document.querySelectorAll('[aria-label="Featured NHL stories"] article')];
        expect(cards).toHaveLength(9);
        expect(cards.filter(card => !card.classList.contains('md:hidden'))).toHaveLength(3);
    });
    it('keeps every story in source order without duplicating featured headlines', () => {
        data.headlines.unshift(data.featured[1]); mount();
        expect([...document.querySelectorAll('#featured-story-cards h2')].map(node => node.textContent))
            .toEqual(Array.from({ length: 9 }, (_, index) => `Story ${index + 1}`));
    });
    it('tracks the story scrollbar thumb and supports end and home navigation', async () => {
        mount(); const strip = document.querySelector('#featured-story-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 3600 });
        strip.scrollLeft = 800; strip.dispatchEvent(new Event('scroll')); await nextTick();
        const bar = document.querySelector('[aria-label="Browse NHL stories"]');
        expect(Number(bar.querySelectorAll('rect')[1].getAttribute('width'))).toBeCloseTo(100 / 9);
        expect(bar.getAttribute('aria-valuenow')).toBe('800');
        bar.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true })); await nextTick();
        expect(strip.scrollLeft).toBe(3200);
        bar.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true })); await nextTick();
        expect(strip.scrollLeft).toBe(0);
    });
    it('hides the story scrollbar when all story content fits', async () => {
        mount(); const strip = document.querySelector('#featured-story-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 400 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[aria-label="Browse NHL stories"]')).toBeNull();
    });
    it('uses actual NHL headlines rather than mock editorial titles', () => {
        data.featured[0].title = 'Provider headline'; mount();
        expect(document.querySelector('[aria-label="Featured NHL stories"] h2').textContent).toBe('Provider headline');
    });
    it('links featured stories to their supplied official article URLs', () => {
        mount(); expect(document.querySelector('[aria-label="Featured NHL stories"] h2 a').getAttribute('href')).toBe(data.featured[0].url);
    });
    it('shows provider imagery on the featured cards', () => {
        mount(); expect(document.querySelector('[aria-label="Featured NHL stories"] img').getAttribute('src')).toBe('/story-1.jpg');
    });
    it('keeps the supporting panels from the reference design', () => {
        mount(); for (const title of ["Top Players", 'Notable Signings & Moves', 'Injury Watch', 'Team Trends', 'Player Trends', 'Last Night’s Top Lines', 'Around the NHL']) expect(section(title)).toBeTruthy();
    });
    it('shows the three Top Players periods and the server selected default', () => {
        mount();
        expect([...document.querySelectorAll('[aria-label="Top player period"] button')].map(button => button.textContent)).toEqual(['Last Night', 'Tonight', 'Trending']);
        expect(document.querySelector('#top-tab-tonight').getAttribute('aria-selected')).toBe('true');
    });
    it('uses the server Tonight default and preserves manual period selection', async () => {
        data.top_players = { default_tab: 'tonight', date: '2026-10-22', filters: { games: 5 }, boards: {} };
        mount(); expect(document.querySelector('#top-tab-tonight').getAttribute('aria-selected')).toBe('true');
        document.querySelector('#top-tab-last_night').click(); await nextTick();
        data.top_players.default_tab = 'tonight'; await nextTick();
        expect(document.querySelector('#top-tab-last_night').getAttribute('aria-selected')).toBe('true');
    });
    it('renders one card per skater metric in the requested order', () => {
        mount(); expect([...document.querySelectorAll('[data-top-stat]')].map(card => card.dataset.topStat)).toEqual(metrics);
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(10);
        expect(section('Top Players').textContent).toContain('Oct 22, 2026');
    });
    it('switches to goalie cards and formats their rates and time', async () => {
        mount(); const filter = document.querySelector('[aria-label="Top player position"]'); filter.value = 'goalies'; filter.dispatchEvent(new Event('change')); await nextTick();
        expect([...document.querySelectorAll('[data-top-stat]')].map(card => card.dataset.topStat)).toEqual(['wins', 'gp', 'saves', 'sa', 'ga', 'toi', 'gaa', 'sv_pct', 'gsax']);
        expect(document.querySelector('[data-top-stat="sv_pct"]').textContent).toContain('.974');
        expect(document.querySelector('[data-top-stat="toi"]').textContent).toContain('60:00');
        expect(document.querySelector('[data-top-stat="gaa"]').textContent).toContain('2.00');
    });
    it('offers saved game windows and direction controls only in Trending', async () => {
        mount(); expect(document.querySelector('[aria-label="Trending game window"]')).toBeNull();
        document.querySelector('#top-tab-tonight').click(); await nextTick();
        expect(document.querySelector('[aria-label="Trending game window"]')).toBeNull();
        expect(section('Top Players').textContent).toContain('Last 10');
        document.querySelector('#top-tab-trending').click(); await nextTick();
        expect(document.querySelector('[aria-label="Trending game window"]').value).toBe('5');
        expect(document.querySelector('[aria-label="Trending start date"]')).toBeNull();
        expect(document.querySelector('[aria-label="Trend direction"]')).not.toBeNull();
    });
    it('requests an explicit Trending update and keeps the cards while loading', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        const window = document.querySelector('[aria-label="Trending game window"]'); window.value = '20'; window.dispatchEvent(new Event('change'));
        const form = section('Top Players').querySelector('form'); form.dispatchEvent(new Event('submit', { cancelable: true })); await nextTick();
        expect(navigation.get).toHaveBeenCalledWith(expect.any(String), { top_games: 20 }, expect.objectContaining({ preserveScroll: true, preserveState: true }));
        expect(document.querySelector('#top-performer-cards').getAttribute('aria-busy')).toBe('true');
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(2);
        const options = navigation.get.mock.calls[0][2]; options.onError(); options.onFinish(); await nextTick();
        expect(section('Top Players').querySelector('[role="alert"]').textContent).toContain('Unable to update');
        expect(document.querySelector('#top-performer-cards').getAttribute('aria-busy')).toBe('false');
    });
    it('supports keyboard focus between all Top Players tabs', async () => {
        mount(); const first = document.querySelector('#top-tab-last_night'); first.focus();
        first.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true })); await nextTick();
        expect(document.activeElement).toBe(document.querySelector('#top-tab-trending'));
        expect(document.querySelector('#top-tab-trending').getAttribute('aria-selected')).toBe('true');
    });
    it('keeps unavailable stat cards without inventing a player', async () => {
        data.performers = []; mount();
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(10);
        expect(document.querySelector('[data-top-stat]').textContent).toContain('Unavailable');
        expect(document.querySelector('[data-top-stat] a')).toBeNull();
    });
    it('uses metric keys when one player leads several stats', () => {
        data.performers = [data.performers[0]]; mount();
        expect(document.querySelectorAll('[data-top-stat] a')).toHaveLength(10);
        expect([...document.querySelectorAll('[data-top-stat] h3')].every(node => node.textContent === 'Player 1')).toBe(true);
    });
    it('restores Last Night player cards, scoring badges and original order without stat cards', async () => {
        data.performers[1] = { ...data.performers[1], goalie: true, saves: 38, goals_against: 1, save_percentage: 38 / 39, badge: '38 saves' };
        mount(); document.querySelector('#top-tab-last_night').click(); await nextTick();
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(0);
        expect([...document.querySelectorAll('#top-performer-cards h3')].map(node => node.textContent)).toEqual(['Player 1', 'Player 2', 'Player 3', 'Player 4']);
        expect(document.querySelector('#top-performer-cards').textContent).toContain('3-point night');
        expect(document.querySelector('#top-performer-cards').textContent).toContain('38 SV');
        expect(document.querySelector('#top-performer-cards').textContent).toContain('.974');
        expect(document.querySelector('[aria-label="Top player position"]')).toBeNull();
        expect(document.querySelector('[aria-label="View Top 10 G"]')).toBeNull();
    });
    it('shows totals and per-game rates in the stat-card footer with clean human-readable context', () => {
        mount(); const card = document.querySelector('[data-top-stat="goals"]');
        expect(card.querySelector('a > div:last-child').textContent).toContain('0.20/GP');
        expect(card.querySelector('a > div:last-child').classList.contains('justify-between')).toBe(true);
        expect(section('Top Players').textContent).toContain('Oct 22, 2026 · Last 10');
        expect(section('Top Players').textContent).not.toContain('tonight’s teams');
        expect(section('Top Players').textContent).not.toContain('actual stats');
    });
    it('opens a top-ten stat tab immediately after Tonight with ten independently keyed player cards', async () => {
        mount(); document.querySelector('[aria-label="View Top 10 SOG"]').click(); await nextTick();
        expect([...document.querySelectorAll('[aria-label="Top player period"] [role="tab"]')].map(node => node.textContent)).toEqual(['Last Night', 'Tonight', 'SOG', 'Trending']);
        expect([...document.querySelectorAll('[data-top-stat]')].map(node => node.dataset.topStat)).toEqual(Array(10).fill('sog'));
        expect(document.querySelector('#top-performer-cards h3').textContent).toBe('Leader 1');
        expect([...document.querySelectorAll('#top-performer-cards h3')].at(-1).textContent).toBe('Leader 10');
        expect(navigation.get).not.toHaveBeenCalled();
    });
    it('keeps multiple stat tabs and closes only the selected one', async () => {
        mount(); document.querySelector('[aria-label="View Top 10 SOG"]').click(); await nextTick();
        document.querySelector('#top-tab-tonight').click(); await nextTick();
        document.querySelector('[aria-label="View Top 10 G"]').click(); await nextTick();
        expect(document.querySelectorAll('[aria-label^="Close "]')).toHaveLength(2);
        document.querySelector('[aria-label="Close G tab"]').click(); await nextTick();
        expect(document.querySelector('[aria-label="Close SOG tab"]')).not.toBeNull();
        expect(document.querySelector('#top-tab-tonight').getAttribute('aria-selected')).toBe('true');
        expect(document.activeElement).toBe(document.querySelector('#top-tab-tonight'));
    });
    it('reuses the same stat and context tab instead of duplicating it', async () => {
        mount(); document.querySelector('[aria-label="View Top 10 SOG"]').click(); await nextTick();
        document.querySelector('#top-tab-tonight').click(); await nextTick();
        document.querySelector('[aria-label="View Top 10 SOG"]').click(); await nextTick();
        expect(document.querySelectorAll('[aria-label="Close SOG tab"]')).toHaveLength(1);
    });
    it('preserves open tabs and selected tab when the page remounts using session cookies', async () => {
        mount(); document.querySelector('[aria-label="View Top 10 SOG"]').click(); await nextTick();
        expect(document.cookie).toContain('diq_tp_tabs_0=');
        expect(document.cookie).toContain('diq_tp_active=');
        app.unmount(); mount(); await nextTick();
        expect(document.querySelector('[aria-label="Close SOG tab"]')).not.toBeNull();
        expect(document.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('SOG');
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(10);
    });
    it('restores a Trending stat tabs originating window instead of displaying the current wrong window', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        document.querySelector('[aria-label="View Top 10 EV SOG/60"]').click(); await nextTick();
        app.unmount(); data.top_players = { ...data.top_players, filters: { games: 20, start: null, end: null } }; mount(); await nextTick();
        expect(navigation.get).toHaveBeenCalledWith(expect.any(String), { top_games: 5 }, expect.any(Object));
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(0);
        expect(document.querySelector('#top-performer-cards').getAttribute('aria-busy')).toBe('true');
    });
    it('treats malformed session cookies as absent without hiding the main tabs', () => {
        document.cookie = 'diq_tp_tabs_0=invalid-base64; Path=/';
        document.cookie = 'diq_tp_active=invalid-json; Path=/';
        mount(); expect(document.querySelectorAll('[aria-label="Top player period"] [role="tab"]')).toHaveLength(3);
        expect(document.querySelector('#top-tab-tonight').getAttribute('aria-selected')).toBe('true');
    });
    it('does not divide already-rate goalie stats by games a second time', async () => {
        mount(); const filter = document.querySelector('[aria-label="Top player position"]'); filter.value = 'goalies'; filter.dispatchEvent(new Event('change')); await nextTick();
        expect(document.querySelector('[data-top-stat="gaa"] a > div:last-child').textContent).toBe('2.00');
        expect(document.querySelector('[data-top-stat="sv_pct"] a > div:last-child').textContent).toBe('.974');
    });
    it('keeps the homepage visible during preparation and polls without overlapping requests', async () => {
        vi.useFakeTimers();
        data.top_players = { default_tab: 'tonight', date: '2026-10-22', filters: { games: 5 }, boards: {}, preparation_status: 'preparing' };
        mount(); expect(section('Top Players').textContent).toContain('Preparing player leaders');
        expect(section('Team Trends')).toBeTruthy();
        vi.advanceTimersByTime(5000); expect(navigation.reload).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(5000); expect(navigation.reload).toHaveBeenCalledTimes(1);
        navigation.reload.mock.calls[0][0].onFinish();
        vi.advanceTimersByTime(5000); expect(navigation.reload).toHaveBeenCalledTimes(2);
        app.unmount(); app = null;
        vi.advanceTimersByTime(10000); expect(navigation.reload).toHaveBeenCalledTimes(2);
    });
    it('retains cards without a loading notice during a background refresh', () => {
        vi.useFakeTimers(); mount(); app.unmount();
        data.top_players.preparation_status = 'refreshing'; mount();
        expect(document.querySelectorAll('[data-top-stat]')).toHaveLength(10);
        expect(section('Top Players').textContent).not.toContain('Preparing player leaders');
        vi.advanceTimersByTime(5000); expect(navigation.reload).toHaveBeenCalledTimes(1);
    });
    it('uses initials when a performer has no headshot', () => {
        data.performers[0].avatar = null; mount(); expect(section("Top Players").textContent).toContain('P1');
    });
    it('shows actual transaction descriptions', () => {
        mount(); expect(section('Notable Signings & Moves').textContent).toContain('A real signing');
    });
    it('renders injury availability separately from the injury details', () => {
        mount(); const panel = section('Injury Watch'); expect(panel.textContent).toContain('Out'); expect(panel.textContent).toContain('Upper body');
    });
    it('shows a known anticipated return date for an injured player', () => {
        data.injuries[0].anticipated_return_date = '2026-10-29'; mount();
        const panel = section('Injury Watch');
        expect(panel.querySelector('time').getAttribute('datetime')).toBe('2026-10-29');
        expect(panel.textContent).toContain('Return Oct 29');
        expect(panel.textContent).not.toContain('Return unknown');
    });
    it('shows return unknown without inventing a date when unavailable', () => {
        data.injuries[0].anticipated_return_date = null; mount();
        expect(section('Injury Watch').textContent).toContain('Return unknown');
        expect(section('Injury Watch').querySelector('time')).toBeNull();
    });
    it('shows every available team including teams with missing selected metrics', async () => {
        data.team_trends = Array.from({ length: 32 }, (_, index) => ({ ...data.team_trends[0], team: `TEAM${index}`,
            offense: index, defense: 32 - index, special_teams: index === 0 ? null : index / 10 }));
        mount();
        expect(document.querySelectorAll('#team-trend-results a')).toHaveLength(32);
        document.querySelector('#team-tab-special_teams').click(); await nextTick();
        expect(document.querySelectorAll('#team-trend-results a')).toHaveLength(32);
        expect([...document.querySelectorAll('#team-trend-results a')].at(-1).textContent).toContain('TEAM0');
    });
    it('shows the leading 25 players separately for up down and breakout tabs', async () => {
        const template = data.player_trends[0];
        data.player_trends = Array.from({ length: 60 }, (_, index) => ({ ...template, nhl_player_id: index + 1,
            name: `Trend Player ${index + 1}`, delta: index < 30 ? index + 1 : -(index - 29), breakout: index < 30 }));
        mount();
        for (const [tab, name] of [['up', 'Trend Player 30'], ['down', 'Trend Player 60'], ['breakout', 'Trend Player 30']]) {
            document.querySelector(`#player-tab-${tab}`).click(); await nextTick();
            expect(document.querySelectorAll('#player-trend-results a')).toHaveLength(25);
            expect(document.querySelector('#player-trend-results h3').textContent).toBe(name);
            expect(document.querySelector('#player-trend-results').tabIndex).toBe(0);
        }
    });
    it('places the story source attribution before the featured story carousel', () => {
        mount(); const source = [...document.querySelectorAll('main p')].find(node => node.textContent.startsWith('Stories: NHL.com'));
        expect(source.compareDocumentPosition(document.querySelector('#featured-story-cards')) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    });
    it('orders offense by highest goals per game initially', () => {
        mount(); expect(document.querySelector('#team-trend-results a').textContent).toContain('TOR');
    });
    it('reorders defense by lowest goals against after selecting its tab', async () => {
        mount(); document.querySelector('#team-tab-defense').click(); await nextTick();
        expect(document.querySelector('#team-trend-results a').textContent).toContain('BOS');
        expect(document.querySelector('#team-tab-defense').getAttribute('aria-selected')).toBe('true');
    });
    it.each(['offense', 'defense', 'special_teams'])('sorts %s rates and percentage changes in both directions', async tab => {
        data.team_trends = [
            { team: 'AAA', [tab]: 2, [`${tab}_delta_pct`]: 50, url: '/games' },
            { team: 'BBB', [tab]: 4, [`${tab}_delta_pct`]: -25, url: '/games' },
            { team: 'CCC', [tab]: null, [`${tab}_delta_pct`]: null, url: '/games' },
        ];
        mount(); document.querySelector(`#team-tab-${tab}`).click(); await nextTick();
        const order = () => [...document.querySelectorAll('#team-trend-results a')].map(row => row.textContent.match(/AAA|BBB|CCC/)[0]);
        const rate = document.querySelector('[data-team-sort="rate"]');
        expect(order()).toEqual(tab === 'defense' ? ['AAA', 'BBB', 'CCC'] : ['BBB', 'AAA', 'CCC']);
        rate.click(); await nextTick();
        expect(order()).toEqual(tab === 'defense' ? ['BBB', 'AAA', 'CCC'] : ['AAA', 'BBB', 'CCC']);
        expect(rate.textContent).toContain(tab === 'defense' ? '↓' : '↑');
        const change = document.querySelector('[data-team-sort="change"]');
        change.click(); await nextTick();
        expect(order()).toEqual(['AAA', 'BBB', 'CCC']);
        expect(change.textContent).toContain('↓');
        expect(document.querySelector('#team-trend-results a').textContent).toContain('+50.0%');
        change.click(); await nextTick();
        expect(order()).toEqual(['BBB', 'AAA', 'CCC']);
        expect(change.getAttribute('aria-label')).toContain('Sorted ascending');
        expect(rate.textContent).not.toMatch(/[↑↓]/);
    });
    it('preserves each tabs sort independently without mutating server facts', async () => {
        const before = JSON.stringify(data.team_trends); mount();
        document.querySelector('[data-team-sort="change"]').click(); await nextTick();
        document.querySelector('[data-team-sort="change"]').click(); await nextTick();
        document.querySelector('#team-tab-defense').click(); await nextTick();
        expect(document.querySelector('[data-team-sort="rate"]').textContent).toContain('↑');
        document.querySelector('#team-tab-offense').click(); await nextTick();
        expect(document.querySelector('[data-team-sort="change"]').textContent).toContain('↑');
        expect(JSON.stringify(data.team_trends)).toBe(before);
    });
    it('shows unavailable percentages honestly and sorts ties consistently', async () => {
        data.team_trends = ['CCC', 'BBB', 'AAA'].map(team => ({ team, offense: 2, offense_delta_pct: null, url: '/games' }));
        mount(); document.querySelector('[data-team-sort="change"]').click(); await nextTick();
        const rows = [...document.querySelectorAll('#team-trend-results a')];
        expect(rows.map(row => row.textContent.match(/AAA|BBB|CCC/)[0])).toEqual(['AAA', 'BBB', 'CCC']);
        for (const row of rows) { expect(row.textContent).toContain('—'); expect(row.textContent).not.toContain('%'); }
    });
    it('supports arrow-key navigation and focus between metric tabs', async () => {
        mount(); const first = document.querySelector('#team-tab-offense'); first.focus();
        first.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true })); await nextTick();
        const next = document.querySelector('#team-tab-defense');
        expect(document.activeElement).toBe(next);
        expect(next.getAttribute('aria-selected')).toBe('true');
        expect(next.getAttribute('tabindex')).toBe('0');
        expect(first.getAttribute('tabindex')).toBe('-1');
    });
    it('labels special teams as PP goals per game and retains unknown values last', async () => {
        data.team_trends[0].special_teams = null; mount(); document.querySelector('#team-tab-special_teams').click(); await nextTick();
        expect(section('Team Trends').textContent).toContain('PP goals / game');
        expect(document.querySelectorAll('#team-trend-results a')).toHaveLength(2);
        expect([...document.querySelectorAll('#team-trend-results a')].at(-1).textContent).toContain('TOR');
    });
    it('shows falling players only when Trending Down is selected', async () => {
        mount(); document.querySelector('#player-tab-down').click(); await nextTick();
        expect(document.querySelector('#player-trend-results').textContent).toContain('Falling Player');
        expect(document.querySelector('#player-trend-results').textContent).not.toContain('Rising Player');
    });
    it('shows only the supplied breakout group when Breakout is selected', async () => {
        mount(); document.querySelector('#player-tab-breakout').click(); await nextTick();
        expect(document.querySelectorAll('#player-trend-results a')).toHaveLength(1);
        expect(document.querySelector('#player-trend-results').textContent).toContain('Breakout Player');
    });
    it('uses an absolute scoring change when the prior rate was zero', () => {
        mount(); expect(section('Player Trends').textContent).toContain('+1.0 P/GP');
        expect(section('Player Trends').textContent).not.toContain('Infinity');
    });
    it('does not mutate server-owned trend arrays during tab sorting', async () => {
        const before = JSON.stringify(data.team_trends); mount(); document.querySelector('#team-tab-defense').click(); await nextTick();
        expect(JSON.stringify(data.team_trends)).toBe(before);
    });
    it('puts only the remaining headlines under Around the NHL', () => {
        mount(); const panel = section('Around the NHL'); expect(panel.textContent).toContain('Story 4'); expect(panel.textContent).not.toContain('Story 1');
    });
    it('makes headlines beyond the first five available through disclosure', async () => {
        mount(); const toggle = section('Around the NHL').querySelector('button');
        expect(toggle.textContent).toContain('More headlines (1)');
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        toggle.click(); await nextTick();
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(document.querySelector('#dashboard-more-headlines').getAttribute('aria-hidden')).toBe('false');
        expect(document.querySelector('#dashboard-more-headlines a').textContent).toContain('Story 9');
    });
    it('shows the NHL source attribution', () => {
        mount(); expect(document.querySelector('main').textContent).toContain('Stories: NHL.com');
    });
    it('replaces videos with factual five-on-five line results and internal links', async () => {
        mount(); const panel = section('Last Night’s Top Lines');
        expect(panel.textContent).toContain('Alpha · Beta · Gamma');
        expect(panel.querySelector('[aria-label="2 G"]').textContent).toBe('2');
        document.querySelector('#line-tab-cf_pct').click(); await nextTick();
        expect(panel.querySelector('[aria-label="65.0% CF%"]').textContent).toBe('65.0');
        expect(panel.textContent).toContain('7:05');
        expect(panel.querySelector('a').getAttribute('href')).toBe('/stats/units');
        expect(panel.querySelector('a').hasAttribute('target')).toBe(false);
        expect(document.querySelector('main').textContent).not.toContain('Must-Watch');
    });
    it('shows a truthful empty state when last nights shift data is missing', () => {
        data.line_combinations = []; mount();
        expect(section('Last Night’s Top Lines').textContent).toContain('completed shift and play-by-play data');
    });
    it('renders unavailable news without blank fake story cards', () => {
        data.featured = []; data.headlines = []; mount();
        expect(document.querySelector('[aria-label="Featured NHL stories"]')).toBeNull();
        expect(document.querySelector('main').textContent).toContain('NHL stories are currently unavailable');
    });
    it('keeps injury and transaction empty states calm and actionable', () => {
        data.injuries = []; data.transactions = []; mount();
        expect(section('Injury Watch').textContent).toContain('No current injury reports');
        expect(section('Injury Watch').querySelector('a').getAttribute('href')).toBe('/injuries');
    });
    it('renders matching player and news search results', () => {
        data.query = 'Rising'; data.search = { players: [{ name: 'Rising Player', url: '/players/1', position: 'C', team: 'TOR' }], stories: [story(1)] }; mount();
        const results = section('Search results for “Rising”');
        expect(results.textContent).toContain('Rising Player'); expect(results.textContent).toContain('Story 1');
    });
    it('escapes provider headlines as text', () => {
        data.featured[0].title = '<script>alert(1)</script>'; mount();
        expect(document.querySelector('[aria-label="Featured NHL stories"] script')).toBeNull();
        expect(document.querySelector('[aria-label="Featured NHL stories"] h2').textContent).toBe('<script>alert(1)</script>');
    });
    it('identifies a stale feed without claiming it was newly published', () => {
        data.news_unavailable = true; mount(); expect(document.querySelector('main').textContent).toContain('Showing the last available feed');
    });
    it('opens every external dashboard destination safely in a new tab', async () => {
        data.performers[0].url = 'https://www.nhl.com/player/1';
        data.player_trends[0].url = 'https://www.nhl.com/player/2';
        data.query = 'Player';
        data.search = { players: [data.performers[0]], stories: [story(1)] };
        mount();
        section('Around the NHL').querySelector('button').click(); await nextTick();
        const links = [...document.querySelectorAll('main a')].filter(link => link.origin !== window.location.origin);
        expect(links.length).toBeGreaterThan(10);
        for (const link of links) {
            expect(link.target).toBe('_blank');
            expect(link.rel).toBe('noopener noreferrer');
        }
    });
    it('keeps internal relative and absolute links in the current tab', () => {
        data.performers[0].url = `${window.location.origin}/players/1`;
        mount();
        const links = [...document.querySelectorAll('main a')].filter(link => link.origin === window.location.origin);
        expect(links.length).toBeGreaterThan(5);
        for (const link of links) expect(link.hasAttribute('target')).toBe(false);
    });
    it('opens official fallback links in a new tab when feeds are unavailable', () => {
        data.featured = []; mount();
        const links = [...document.querySelectorAll('main a')].filter(link => link.hostname === 'www.nhl.com');
        expect(links.length).toBeGreaterThan(0);
        for (const link of links) expect(link.target).toBe('_blank');
    });
    it('shows each teams available comparison counts instead of claiming ten games', () => {
        Object.assign(data.team_trends[0], { games: 5, previous_games: 2, comparison_games: 5 });
        Object.assign(data.team_trends[1], { games: 10, previous_games: 10, comparison_games: 10 });
        mount();
        expect(document.querySelector('#team-trend-results').textContent).toContain('5 GP vs 2 GP');
        expect(document.querySelector('#team-trend-results').textContent).toContain('10 GP vs 10 GP');
    });

    it('moves forward and backward by the visible carousel width', async () => {
        mount(); const strip = section("Top Players").querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 1200 });
        strip.scrollBy = vi.fn(); strip.dispatchEvent(new Event('scroll')); await nextTick();
        document.querySelector('[aria-label="Next performers"]').click();
        expect(strip.scrollBy).toHaveBeenCalledWith({ left: 400, behavior: 'smooth' });
        strip.scrollLeft = 400; strip.dispatchEvent(new Event('scroll')); await nextTick();
        document.querySelector('[aria-label="Previous performers"]').click();
        expect(strip.scrollBy).toHaveBeenCalledWith({ left: -400, behavior: 'smooth' });
    });
    it('disables carousel arrows at the corresponding edges', async () => {
        mount(); const strip = section("Top Players").querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 1200 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[aria-label="Previous performers"]').disabled).toBe(true);
        expect(document.querySelector('[aria-label="Next performers"]').disabled).toBe(false);
        strip.scrollLeft = 800; strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[aria-label="Previous performers"]').disabled).toBe(false);
        expect(document.querySelector('[aria-label="Next performers"]').disabled).toBe(true);
    });

    it('shows the performer scrollbar only while cards overflow the visible area', async () => {
        mount(); const strip = document.querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 400 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[role="scrollbar"]')).toBeNull();
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 800 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[role="scrollbar"]')).not.toBeNull();
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 400 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        expect(document.querySelector('[role="scrollbar"]')).toBeNull();
    });
    it('sizes and positions the visible scrollbar thumb from the actual content', async () => {
        mount(); const strip = section("Top Players").querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 1200 });
        strip.scrollLeft = 400; strip.dispatchEvent(new Event('scroll')); await nextTick();
        const bar = document.querySelector('[role="scrollbar"]');
        expect(Number(bar.querySelectorAll('rect')[1].getAttribute('width'))).toBeCloseTo(100 / 3);
        expect(Number(bar.querySelectorAll('rect')[1].getAttribute('x'))).toBeCloseTo(100 / 3);
        expect(bar.getAttribute('aria-valuemax')).toBe('800');
        expect(bar.getAttribute('aria-valuenow')).toBe('400');
    });
    it('lets users navigate the scrollbar with keyboard controls', async () => {
        mount(); const strip = section("Top Players").querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 1200 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        const bar = document.querySelector('[role="scrollbar"]');
        bar.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true })); await nextTick();
        expect(strip.scrollLeft).toBe(800);
        bar.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true })); await nextTick();
        expect(strip.scrollLeft).toBe(0);
        bar.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true })); await nextTick();
        expect(strip.scrollLeft).toBe(100);
    });
    it('drags the scrollbar thumb to move the performer list proportionally', async () => {
        mount(); const strip = section("Top Players").querySelector('#top-performer-cards');
        Object.defineProperty(strip, 'clientWidth', { configurable: true, value: 400 });
        Object.defineProperty(strip, 'scrollWidth', { configurable: true, value: 1200 });
        strip.dispatchEvent(new Event('scroll')); await nextTick();
        const bar = document.querySelector('[role="scrollbar"]');
        bar.getBoundingClientRect = () => ({ left: 0, width: 400 });
        const pointer = (type, clientX) => Object.assign(new Event(type, { bubbles: true, cancelable: true }), { pointerId: 1, button: 0, clientX });
        bar.dispatchEvent(pointer('pointerdown', 10));
        bar.dispatchEvent(pointer('pointermove', 210));
        bar.dispatchEvent(pointer('pointerup', 210)); await nextTick();
        expect(strip.scrollLeft).toBeCloseTo(600);
        bar.dispatchEvent(pointer('pointermove', 310));
        expect(strip.scrollLeft).toBeCloseTo(600);
    });

    it('shows all five line metric tabs with goals for selected initially', () => {
        mount(); const tabs = [...document.querySelectorAll('[aria-label="5v5 line metric"] [role="tab"]')];
        expect(tabs.map(tab => tab.textContent)).toEqual(['G', 'Corsi', 'CF%', 'Shifts', 'TOI']);
        expect(document.querySelector('#line-tab-gf').getAttribute('aria-selected')).toBe('true');
    });
    it('ranks every available line for each selected metric before applying the limit', async () => {
        data.line_combinations = Array.from({ length: 5 }, (_, index) => ({ ...data.line_combinations[0], unit_id: index + 1,
            players: [`Line ${index + 1}`], gf: 5 - index, corsi: index === 1 ? 20 : index,
            cf_pct: index === 2 ? 90 : 50, shifts: index === 3 ? 15 : 3, toi_seconds: index === 4 ? 900 : 400 }));
        mount(); const first = () => document.querySelector('#line-trend-results h3').textContent;
        expect(first()).toBe('Line 1');
        for (const [tab, expected] of [['corsi', 'Line 2'], ['cf_pct', 'Line 3'], ['shifts', 'Line 4'], ['toi_seconds', 'Line 5']]) {
            document.querySelector(`#line-tab-${tab}`).click(); await nextTick();
            expect(first()).toBe(expected);
            expect(document.querySelectorAll('#line-trend-results a')).toHaveLength(5);
        }
    });
    it('shows up to 20 lines per tab after sorting every available candidate', async () => {
        data.line_combinations = Array.from({ length: 30 }, (_, index) => ({ ...data.line_combinations[0],
            unit_id: index + 1, players: [`Line ${index + 1}`], gf: index, corsi: index,
            cf_pct: 50 + index, shifts: index + 1, toi_seconds: 400 + index }));
        mount();
        for (const tab of ['gf', 'corsi', 'cf_pct', 'shifts', 'toi_seconds']) {
            document.querySelector(`#line-tab-${tab}`).click(); await nextTick();
            const rows = document.querySelectorAll('#line-trend-results a');
            expect(rows).toHaveLength(20);
            expect(rows[0].querySelector('h3').textContent).toBe('Line 30');
            expect(rows[19].querySelector('h3').textContent).toBe('Line 11');
        }
        expect(document.querySelector('#line-trend-results').tabIndex).toBe(0);
    });
    it('displays Corsi as a signed differential and CF percentage as attempt share', async () => {
        mount(); document.querySelector('#line-tab-corsi').click(); await nextTick();
        expect(document.querySelector('#line-trend-results [aria-label="+6 Corsi"]').textContent).toBe('+6');
        document.querySelector('#line-tab-cf_pct').click(); await nextTick();
        expect(document.querySelector('#line-trend-results [aria-label="65.0% CF%"]').textContent).toBe('65.0');
    });
    it('shows shared shift counts and formatted shared time for their tabs', async () => {
        mount(); document.querySelector('#line-tab-shifts').click(); await nextTick();
        expect(document.querySelector('#line-trend-results [aria-label="8 Shifts"]').textContent).toBe('8');
        document.querySelector('#line-tab-toi_seconds').click(); await nextTick();
        expect(document.querySelector('#line-trend-results [aria-label="7:05 TOI"]').textContent).toBe('7:05');
    });
    it('does not treat unavailable CF percentage as zero or remove it from other metrics', async () => {
        data.line_combinations[0].cf_pct = null; mount();
        expect(document.querySelectorAll('#line-trend-results a')).toHaveLength(1);
        document.querySelector('#line-tab-cf_pct').click(); await nextTick();
        expect(document.querySelectorAll('#line-trend-results a')).toHaveLength(0);
        expect(document.querySelector('#line-trend-results').textContent).toContain('No lines have data');
    });
    it('excludes brief trios from CF percentage ranking using total shared game time', async () => {
        data.line_combinations = [
            { ...data.line_combinations[0], unit_id: 1, players: ['Eleven seconds'], cf_pct: 100, toi_seconds: 11 },
            { ...data.line_combinations[0], unit_id: 2, players: ['Below minimum'], cf_pct: 95, toi_seconds: 299 },
            { ...data.line_combinations[0], unit_id: 3, players: ['Five minutes'], cf_pct: 70, toi_seconds: 300 },
            { ...data.line_combinations[0], unit_id: 4, players: ['Established line'], cf_pct: 80, toi_seconds: 600 },
        ];
        mount();
        expect(document.querySelectorAll('#line-trend-results a')).toHaveLength(4);
        document.querySelector('#line-tab-cf_pct').click(); await nextTick();
        expect([...document.querySelectorAll('#line-trend-results h3')].map(node => node.textContent))
            .toEqual(['Established line', 'Five minutes']);
        expect(section('Last Night’s Top Lines').textContent).toContain('Min. 5:00 TOI');
        document.querySelector('#line-tab-gf').click(); await nextTick();
        expect(document.querySelectorAll('#line-trend-results a')).toHaveLength(4);
    });
    it('colours negative secondary Corsi red while keeping primary badges blue', async () => {
        data.line_combinations[0].corsi = -6; mount();
        const secondary = () => [...document.querySelectorAll('#line-trend-results b')].find(node => node.textContent === '-6');
        expect(secondary().classList.contains('text-red-600')).toBe(true);
        document.querySelector('#line-tab-corsi').click(); await nextTick();
        expect(secondary()).toBeUndefined();
        expect(document.querySelector('#line-trend-results [aria-label="-6 Corsi"]').classList.contains('text-blue-600')).toBe(true);
        document.querySelector('#line-tab-gf').click(); await nextTick();
        expect(secondary().classList.contains('text-red-600')).toBe(true);
    });
    it('supports keyboard selection and focus for all line metric tabs', async () => {
        mount(); const first = document.querySelector('#line-tab-gf'); first.focus();
        first.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true })); await nextTick();
        expect(document.activeElement).toBe(document.querySelector('#line-tab-toi_seconds'));
        expect(document.querySelector('#line-tab-toi_seconds').getAttribute('aria-selected')).toBe('true');
    });
    it('preserves source line order when switching ranking tabs', async () => {
        const before = JSON.stringify(data.line_combinations); mount();
        document.querySelector('#line-tab-corsi').click(); await nextTick();
        expect(JSON.stringify(data.line_combinations)).toBe(before);
    });

    it('shows saved baseline recent values and signed changes without presenting raw totals as trends', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        expect(document.querySelector('[data-trend-values]').textContent).toContain('8.00');
        expect(document.querySelector('[data-trend-change]').textContent).toContain('-5.00');
        expect(section('Top Players').textContent).toContain('Last 5 team games');
        expect(document.querySelector('[data-top-stat="satf"]')).toBeNull();
    });
    it('filters direction locally and keeps the exact comparison ranking in Top Ten', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        [...document.querySelectorAll('[aria-label="Trend direction"] button')].find(b => b.textContent === 'Up').click(); await nextTick();
        expect(document.querySelector('#top-performer-cards h3').textContent).toBe('Trend 1');
        document.querySelector('[aria-label="View Top 10 EV SOG/60"]').click(); await nextTick();
        expect([...document.querySelectorAll('#top-performer-cards h3')].map(n => n.textContent)).toEqual(['Trend 1', 'Trend 2', 'Trend 3', 'Trend 4']);
        expect(section('Top Players').textContent).toContain('Up changes');
        expect(navigation.get).not.toHaveBeenCalled();
    });
    it('restores the comparison direction and stat context from session cookies', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        [...document.querySelectorAll('[aria-label="Trend direction"] button')].find(b => b.textContent === 'Down').click(); await nextTick();
        document.querySelector('[aria-label="View Top 10 EV SOG/60"]').click(); await nextTick();
        app.unmount(); mount(); await nextTick();
        expect(document.querySelector('[role="tab"][aria-selected="true"]').textContent).toBe('EV SOG/60');
        expect(document.querySelector('#top-performer-cards h3').textContent).toBe('Trend 10');
        expect(section('Top Players').textContent).toContain('Down changes');
    });
    it('opens accessible evidence details with baseline appearances cutoff and projected roles', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        document.querySelector('[aria-label="Why Trend 10 is trending in EV SOG/60"]').click(); await nextTick(); await nextTick();
        const dialog = document.querySelector('[role="dialog"]');
        expect(dialog.textContent).toContain('Previous three seasons');
        expect(dialog.textContent).toContain('5 recent');
        expect(dialog.textContent).toContain('Evidence cutoff');
        expect(dialog.textContent).toContain('Projected');
        expect(dialog.querySelector('[data-trend-explanation]').textContent).toContain('decreased');
        expect(dialog.querySelector('[aria-label="Close trend details"]')).not.toBeNull();
    });
    it('closes evidence details when the saved fact is withdrawn during refresh', async () => {
        vi.useFakeTimers(); mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        document.querySelector('[aria-label="Why Trend 10 is trending in EV SOG/60"]').click(); await nextTick();
        data.top_players.boards.trending.skaters[1].candidates = {}; await nextTick(); await vi.advanceTimersByTimeAsync(500);
        expect(document.querySelector('[role="dialog"][data-state="open"]')).toBeNull();
    });
    it('does not present relative growth for a zero comparison baseline', async () => {
        mount(); data.top_players.boards.trending.skaters[0].candidates[109].baseline_value = 0;
        data.top_players.boards.trending.skaters[0].candidates[109].percentage_change = null;
        document.querySelector('#top-tab-trending').click(); await nextTick();
        expect(document.querySelector('[data-trend-change]').textContent).not.toContain('%');
    });
    it('polls saved Trending preparation independently from Tonight preparation', async () => {
        vi.useFakeTimers(); mount(); data.top_players.trends.status = 'preparing';
        expect(navigation.reload).not.toHaveBeenCalled();
        document.querySelector('#top-tab-trending').click(); await nextTick(); vi.advanceTimersByTime(5000);
        expect(navigation.reload).toHaveBeenCalledTimes(1);
        navigation.reload.mock.calls[0][0].onFinish(); data.top_players.trends.status = 'ready'; await nextTick();
        vi.advanceTimersByTime(10000); expect(navigation.reload).toHaveBeenCalledTimes(1);
    });

    it('restores the originating direction when closing a comparison detail tab', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        const direction = label => [...document.querySelectorAll('[aria-label="Trend direction"] button')].find(b => b.textContent === label);
        direction('Up').click(); await nextTick();
        document.querySelector('[aria-label="View Top 10 EV SOG/60"]').click(); await nextTick();
        const detailId = document.querySelector('[role="tab"][aria-selected="true"]').id;
        document.querySelector('#top-tab-trending').click(); await nextTick(); direction('Down').click(); await nextTick();
        document.getElementById(detailId).click(); await nextTick();
        document.querySelector('[aria-label="Close EV SOG/60 tab"]').click(); await nextTick();
        expect(direction('Up').getAttribute('aria-pressed')).toBe('true');
        expect(document.querySelector('#top-performer-cards h3').textContent).toBe('Trend 1');
    });

    it('updates open evidence when a saved comparison is corrected', async () => {
        mount(); document.querySelector('#top-tab-trending').click(); await nextTick();
        document.querySelector('[aria-label="Why Trend 10 is trending in EV SOG/60"]').click(); await nextTick();
        const saved = data.top_players.boards.trending.skaters[1].candidates[109];
        Object.assign(saved, { value: 2, delta: -6, revision: 2 }); await nextTick(); await nextTick();
        const dialog = document.querySelector('[role="dialog"]');
        expect(dialog.querySelector('[data-trend-explanation]').textContent).toContain('2.00');
        expect(dialog.textContent).toContain('Fact revision 2');
    });

});
