/* @vitest-environment jsdom */

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive, ref } from 'vue';
import * as inertia from '@inertiajs/vue3';
import * as shellRealtime from '../layouts/shell-realtime';
import * as liveFeed from '../layouts/live-game-feed';
import AppLayout from '../layouts/AppLayout.vue';
import ManualLineupModal from './Games/ManualLineupModal.vue';
import ToggleSwitch from '../components/ToggleSwitch.vue';
import GameCard from './Games/GameCard.vue';
import GamesIndex from './Games/Index.vue';
import LineupTeam from './Games/LineupTeam.vue';
import GameShow from './Games/Show.vue';
import PlayerOpportunityTrends from './Games/PlayerOpportunityTrends.vue';
import WeeklySchedule from './Tools/Schedule.vue';
import { applyGamePanel } from './Games/game-panels';
import {
    createGameCard,
    formatGameDate,
    initializeGamesPage,
    gamePageUrl,
    gamePayloadUrl,
    renderGames,
    shiftDate,
} from './games.js';

// Head requires Inertia's application provider in recent releases; these are page component fixtures.
vi.mock('@inertiajs/vue3', async importOriginal => ({ ...(await importOriginal()), Head: { render: () => null } }));

const game = {
    nhl_game_id: 2026010001,
    game_date: '2026-09-20',
    start_time_utc: '2026-09-20T23:00:00Z',
    away: {
        team_abbrev: 'MTL',
        team_logo: 'https://assets.nhle.com/logos/nhl/svg/MTL_light.svg',
        score: 2,
        lineup: null,
    },
    home: {
        team_abbrev: 'TOR',
        team_logo: null,
        score: 4,
        lineup: {
            evidence_status: 'corroborated',
            source_count: 2,
            last_observed_at: '2026-09-20T15:00:00Z',
        },
    },
};

describe('single team lineup refresh', () => {
    let app;
    let originalShowModal;
    const settle = async () => {
        for (let index = 0; index < 8; index += 1) await Promise.resolve();
        await nextTick();
    };
    const mount = (props = {}) => {
        document.body.innerHTML = '<div id="refresh-card"></div>';
        app = createApp(GameCard, { game, canManageLineups: true, ...props });
        app.mount('#refresh-card');
    };
    beforeEach(() => {
        originalShowModal = HTMLDialogElement.prototype.showModal;
        HTMLDialogElement.prototype.showModal = vi.fn();
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn());
    });
    afterEach(() => {
        app?.unmount();
        app = null;
        if (originalShowModal) HTMLDialogElement.prototype.showModal = originalShowModal;
        else delete HTMLDialogElement.prototype.showModal;
        vi.useRealTimers();
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('shows a green refresh only for a missing lineup and a super admin', () => {
        mount({ canManageLineups: false });
        expect(document.querySelector('[aria-label="Refresh MTL lineup"]')).toBeNull();
        app.unmount();
        mount();
        expect(document.querySelector('[aria-label="Refresh MTL lineup"]').classList.contains('text-green-400')).toBe(true);
        expect(document.querySelector('[aria-label="Refresh TOR lineup"]')).toBeNull();
    });

    it('queues only that game and team and blocks repeat clicks while polling', async () => {
        fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ status_url: '/attempt/1' }) })
            .mockResolvedValue({ ok: true, json: async () => ({ status: 'working' }) });
        mount();
        const button = document.querySelector('[aria-label="Refresh MTL lineup"]');
        button.click();
        button.click();
        await settle();
        expect(fetch.mock.calls[0][0]).toBe('/games/2026010001/lineup/refresh');
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ team_abbrev: 'MTL' });
        expect(fetch.mock.calls.filter(([, options]) => options.method === 'POST')).toHaveLength(1);
        expect(button.disabled).toBe(true);
        expect(button.getAttribute('aria-busy')).toBe('true');
        app.unmount();
        app = null;
        await vi.advanceTimersByTimeAsync(6000);
        expect(fetch).toHaveBeenCalledTimes(2);
    });

    it('emits the new lineup from the completed attempt without navigation', async () => {
        const lineup = { nhl_game_id: 2026010001, team_abbrev: 'MTL', evidence_status: 'reported' };
        const submitted = vi.fn();
        fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ status_url: '/attempt/1' }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ status: 'working' }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ status: 'completed', lineup }) });
        mount({ onLineupSubmitted: submitted });
        document.querySelector('[aria-label="Refresh MTL lineup"]').click();
        await settle();
        await vi.advanceTimersByTimeAsync(3000);
        await settle();
        expect(submitted).toHaveBeenCalledWith(lineup);
        expect(document.body.textContent).toContain('Lineup updated.');
        expect(document.querySelector('[aria-label="Refresh MTL lineup"]').disabled).toBe(false);
    });

    it.each(['failed', 'completed'])('shows the %s no-lineup outcome and allows retry', async (status) => {
        fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ status_url: '/attempt/1' }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ status, lineup: null, message: 'Search failed.' }) });
        mount();
        document.querySelector('[aria-label="Refresh MTL lineup"]').click();
        await settle();
        expect(document.body.textContent).toContain(status === 'failed' ? 'Search failed.' : 'No reported lineup found.');
        expect(document.querySelector('[aria-label="Refresh MTL lineup"]').disabled).toBe(false);
    });

    it('shows an HTTP failure without leaving the button pending', async () => {
        fetch.mockResolvedValueOnce({ ok: false, json: async () => ({ message: 'Forbidden' }) });
        mount();
        document.querySelector('[aria-label="Refresh MTL lineup"]').click();
        await settle();
        expect(document.body.textContent).toContain('Forbidden');
        expect(document.querySelector('[aria-label="Refresh MTL lineup"]').disabled).toBe(false);
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('adds expandable post reviews live and keeps polling when the modal is closed', async () => {
        const post = {
            id: '123', author: 'Reporter', handle: 'reporter', published_at: '2026-09-20T14:00:00Z',
            decision: 'declined', reason: 'Generic practice group.', context: 'posts 1-5',
            text: '<script>bad()</script> Practice lines', url: 'javascript:bad()',
            media: [{ url: 'https://untrusted.test/photo.png' }], ocr: [{ status: 'ok', text: 'Extracted player names' }],
            players: [{ name: 'Player One', line_key: 'F1', nhl_player_id: 1 }], matched_players: [],
        };
        fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ status_url: '/attempt/1' }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ status: 'working', review: { activity: 'MTL | @reporter | posts 1-5', posts: [post] } }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ status: 'completed', lineup: null, review: { posts: [post, { ...post, id: '124' }] } }) });
        mount();
        document.querySelector('[aria-label="Refresh MTL lineup"]').click();
        await settle();
        expect(document.querySelector('dialog[aria-label="MTL lineup search"]')).not.toBeNull();
        expect(document.body.textContent).toContain('MTL | @reporter | posts 1-5');
        const header = document.querySelector('[aria-controls="lineup-post-MTL-123"]');
        expect(header.getAttribute('aria-expanded')).toBe('false');
        header.click();
        await nextTick();
        expect(header.getAttribute('aria-expanded')).toBe('true');
        expect(document.body.textContent).toContain('Extracted player names');
        expect(document.querySelector('dialog script')).toBeNull();
        expect(document.querySelector('a[href^="javascript:"]')).toBeNull();
        expect(document.querySelector('img[src*="untrusted.test"]')).toBeNull();
        document.querySelector('[aria-label="Close lineup search"]').click();
        await nextTick();
        expect(document.querySelector('dialog')).toBeNull();
        await vi.advanceTimersByTimeAsync(3000);
        await settle();
        expect(fetch).toHaveBeenCalledTimes(3);
        [...document.querySelectorAll('button')].find((button) => button.textContent === 'View search details').click();
        await nextTick();
        expect(document.querySelectorAll('dialog button[aria-expanded]')).toHaveLength(2);
        expect(document.body.textContent).toContain('No reported lineup found.');
    });
});

describe('live game card scores and shots', () => {
    let app;
    afterEach(() => {
        app?.unmount();
        app = null;
        document.body.innerHTML = '';
    });

    it.each(['LIVE', 'CRIT', 'INTERMISSION'])('replaces lineup evidence with scores and shots for %s', (state) => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: {
            ...game, game_state: state,
            away: { ...game.away, sog: 0 }, home: { ...game.home, sog: 17 },
        }, canManageLineups: true });
        app.mount('#live-card');
        expect(document.querySelector('[aria-label="MTL score"]').textContent).toBe('2');
        expect(document.querySelector('[aria-label="TOR score"]').textContent).toBe('4');
        expect(document.body.textContent).toContain('SOG: 0');
        expect(document.body.textContent).toContain('SOG: 17');
        expect(document.body.textContent).not.toContain('Updated');
        expect(document.body.textContent).not.toContain('Not Reported');
        expect(document.body.textContent).not.toContain('Corroborated');
        expect(document.querySelector('button[aria-label="Add MTL lineup"]')).toBeNull();
    });

    it('shows unavailable live shots as a dash rather than zero', () => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: { ...game, game_state: 'LIVE' } });
        app.mount('#live-card');
        expect(document.body.textContent).toContain('SOG: —');
    });

    it('renders all participating NHL goalies instead of a projected starter', () => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: {
            ...game, live_mode: true, game_state: 'LIVE', away: { ...game.away,
                starting_goalie: { name: 'Wrong projected goalie' },
                goalies: [
                    { nhl_player_id: 1, name: 'NHL starter', goals_against: 0, saves: 13 },
                    { nhl_player_id: 2, name: 'NHL relief', goals_against: 1, saves: 4 },
                ],
            },
        } });
        app.mount('#live-card');
        expect(document.body.textContent).toContain('NHL starter');
        expect(document.body.textContent).toContain('NHL relief');
        expect(document.body.textContent).not.toContain('Wrong projected goalie');
        expect(document.body.textContent).not.toContain('View current lineups');
    });

    it('does not display stored game information when live NHL data is unavailable', () => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: { ...game, live_mode: true, live_data_unavailable: true } });
        app.mount('#live-card');
        expect(document.body.textContent).toContain('Live NHL boxscore temporarily unavailable.');
        expect(document.body.textContent).not.toContain('MTL');
        expect(document.body.textContent).not.toContain('Corroborated');
        expect(document.querySelectorAll('img')).toHaveLength(0);
    });

    it.each([[0, 0, 'GA: 0 · Saves: 0'], [2, 18, 'GA: 2 · Saves: 18'], [null, null, 'GA: — · Saves: —']])('keeps the live goalie identity and shows individual stats (%s, %s)', (goalsAgainst, saves, expected) => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: {
            ...game, game_state: 'LIVE', away: { ...game.away, goalies: [{
                nhl_player_id: 8489991,
                name: 'Live Goalie', avatar_url: 'https://example.test/goalie.png', status: 'confirmed',
                goals_against: goalsAgainst, saves,
            }] },
        } });
        app.mount('#live-card');
        expect(document.querySelector('img[alt="Live Goalie"]').getAttribute('src')).toBe('https://example.test/goalie.png');
        expect(document.body.textContent).toContain('Live Goalie');
        expect(document.body.textContent).toContain(expected);
        expect(document.body.textContent).not.toContain('Confirmed');
    });

    it.each(['FUT', 'PRE', 'FINAL'])('preserves existing lineup display for %s', (state) => {
        document.body.innerHTML = '<div id="live-card"></div>';
        app = createApp(GameCard, { game: { ...game, game_state: state } });
        app.mount('#live-card');
        expect(document.body.textContent).toContain('Corroborated');
        expect(document.body.textContent).toContain('Updated');
        expect(document.body.textContent).not.toContain('SOG:');
    });
});

describe('manual game lineup entry', () => {
    let app;
    let originalShowModal;
    beforeEach(() => {
        document.body.innerHTML = '<div id="manual-test"></div>';
        originalShowModal = HTMLDialogElement.prototype.showModal;
        HTMLDialogElement.prototype.showModal = vi.fn();
        vi.stubGlobal('URL', class extends URL {
            static createObjectURL = vi.fn(() => 'blob:lineup-preview');
            static revokeObjectURL = vi.fn();
        });
    });
    afterEach(() => {
        app?.unmount();
        app = null;
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        if (originalShowModal) HTMLDialogElement.prototype.showModal = originalShowModal;
        else delete HTMLDialogElement.prototype.showModal;
        document.body.innerHTML = '';
    });

    it('does not expose manual entry to public visitors', () => {
        app = createApp(GameCard, { game });
        app.mount('#manual-test');
        expect(document.querySelector('button[aria-label="Add MTL lineup"]')).toBeNull();
    });

    it('lets super admins open manual entry for reported and unreported teams', async () => {
        app = createApp(GameCard, { game, canManageLineups: true });
        app.mount('#manual-test');
        expect(document.querySelector('button[aria-label="Add MTL lineup"]')).not.toBeNull();
        const update = document.querySelector('button[aria-label="Update TOR lineup"]');
        expect(update).not.toBeNull();
        update.click();
        await nextTick();
        expect(document.querySelector('textarea').getAttribute('placeholder')).toContain('TOR');
    });

    it('posts the selected game team and text and emits the returned lineup', async () => {
        HTMLDialogElement.prototype.showModal = vi.fn();
        const lineup = { nhl_game_id: 2026010001, team_abbrev: 'MTL', evidence_status: 'reported' };
        const submitted = vi.fn();
        const fetcher = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ lineup }) });
        vi.stubGlobal('fetch', fetcher);
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL', onSubmitted: submitted });
        app.mount('#manual-test');
        const textarea = document.querySelector('textarea');
        textarea.value = 'Pasted lineup';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        document.querySelector('dialog form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
        expect(fetcher.mock.calls[0][0]).toBe('/games/2026010001/lineup');
        expect(JSON.parse(fetcher.mock.calls[0][1].body)).toEqual({ team_abbrev: 'MTL', text: 'Pasted lineup' });
        expect(submitted).toHaveBeenCalledWith(lineup);
    });

    it('previews an image then submits the reviewed text with its image evidence', async () => {
        const lineup = { team_abbrev: 'MTL', evidence_status: 'reported' };
        const submitted = vi.fn();
        const fetcher = vi.fn()
            .mockResolvedValueOnce({ ok: true, json: async () => ({ text: 'Name - Name - Name' }) })
            .mockResolvedValueOnce({ ok: true, json: async () => ({ lineup }) });
        vi.stubGlobal('fetch', fetcher);
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL', onSubmitted: submitted });
        app.mount('#manual-test');
        const file = new File(['image'], 'lineup.png', { type: 'image/png' });
        const input = document.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [file], configurable: true });
        input.dispatchEvent(new Event('change', { bubbles: true }));
        await settle();
        await nextTick();
        expect(document.querySelector('img').src).toBe('blob:lineup-preview');
        expect(document.querySelector('textarea').value).toBe('Name - Name - Name');
        expect(fetcher.mock.calls[0][0]).toBe('/games/2026010001/lineup/preview');
        expect(submitted).not.toHaveBeenCalled();
        document.querySelector('textarea').value = 'Corrected - Names - Here';
        document.querySelector('textarea').dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        document.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
        const request = fetcher.mock.calls[1][1];
        expect(request.body).toBeInstanceOf(FormData);
        expect(request.body.get('image').name).toBe('lineup.png');
        expect(request.body.get('team_abbrev')).toBe('MTL');
        expect(request.body.get('text')).toBe('Corrected - Names - Here');
        expect(request.body.get('image_reviewed')).toBe('1');
        expect(request.headers['Content-Type']).toBeUndefined();
        expect(submitted).toHaveBeenCalledWith(lineup);
    });

    it('accepts clipboard images in the text field and allows removing them', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL' });
        app.mount('#manual-test');
        const event = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: { files: [new File(['image'], 'paste.png', { type: 'image/png' })] } });
        document.querySelector('textarea').dispatchEvent(event);
        await nextTick();
        expect(event.defaultPrevented).toBe(true);
        expect(document.querySelector('img')).not.toBeNull();
        document.querySelector('button[type="button"]').click();
        await nextTick();
        expect(document.querySelector('img')).toBeNull();
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:lineup-preview');
        expect(document.querySelector('button[type="submit"]').disabled).toBe(true);
    });

    it('leaves ordinary text paste to the browser', () => {
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL' });
        app.mount('#manual-test');
        const event = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(event, 'clipboardData', { value: { files: [] } });
        document.querySelector('textarea').dispatchEvent(event);
        expect(event.defaultPrevented).toBe(false);
    });

    it('rejects unsupported image uploads in the modal', async () => {
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL' });
        app.mount('#manual-test');
        const input = document.querySelector('input[type="file"]');
        Object.defineProperty(input, 'files', { value: [new File(['svg'], 'lineup.svg', { type: 'image/svg+xml' })] });
        input.dispatchEvent(new Event('change', { bubbles: true }));
        await nextTick();
        expect(document.querySelector('[role="alert"]').textContent).toContain('JPEG or PNG');
        expect(document.querySelector('img')).toBeNull();
    });

    it('retains invalid text and shows the server explanation', async () => {
        HTMLDialogElement.prototype.showModal = vi.fn();
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false, json: async () => ({ errors: { text: ['Unresolved core player.'] } }) }));
        app = createApp(ManualLineupModal, { gameId: 2026010001, team: 'MTL' });
        app.mount('#manual-test');
        const textarea = document.querySelector('textarea');
        textarea.value = 'Incomplete lineup';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        await nextTick();
        document.querySelector('dialog form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
        await nextTick();
        expect(document.querySelector('[role="alert"]').textContent).toBe('Unresolved core player.');
        expect(textarea.value).toBe('Incomplete lineup');
    });
});

function pageMarkup() {
    return `
        <main data-games-index-page data-payload-url="/games/payload">
            <p data-games-description>Initial date</p>
            <button data-games-previous></button>
            <input data-games-date type="date" value="2026-09-20">
            <button data-games-next></button>
            <p data-games-status></p>
            <div data-games-list></div>
        </main>
    `;
}

function response(payload = { games: [game], meta: { date: '2026-09-21', count: 1 } }) {
    return Promise.resolve({ ok: true, json: () => Promise.resolve(payload) });
}

async function settle() {
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
}

describe('game date navigation', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
        window.history.replaceState({}, '', '/games?date=2026-09-20');
    });

    it('moves a date forward one day', () => {
        expect(shiftDate('2026-09-20', 1)).toBe('2026-09-21');
    });

    it('moves a date backward one day', () => {
        expect(shiftDate('2026-09-20', -1)).toBe('2026-09-19');
    });

    it('moves across a month boundary', () => {
        expect(shiftDate('2026-09-30', 1)).toBe('2026-10-01');
    });

    it('moves across a year boundary', () => {
        expect(shiftDate('2026-12-31', 1)).toBe('2027-01-01');
    });

    it('returns blank for an invalid date', () => {
        expect(shiftDate('September 20', 1)).toBe('');
    });

    it('formats a game date for people', () => {
        expect(formatGameDate('2026-09-20', 'en-US')).toBe('Sunday, September 20, 2026');
    });

    it('returns blank when formatting an invalid date', () => {
        expect(formatGameDate('bad-date', 'en-US')).toBe('');
    });

    it('adds the date to the payload URL', () => {
        expect(gamePayloadUrl('/games/payload', '2026-09-21')).toBe('http://localhost:3000/games/payload?date=2026-09-21');
    });

    it('builds the visible lineup page URL', () => {
        expect(gamePageUrl('2026-09-21')).toBe('/games?date=2026-09-21');
    });

    it('renders the game matchup', () => {
        expect(createGameCard(game).textContent).toContain('MTL at TOR');
    });

    it('renders the NHL game identifier', () => {
        expect(createGameCard(game).textContent).toContain('#2026010001');
    });

    it('renders a localizable game start time', () => {
        expect(createGameCard(game).querySelector(`time[datetime="${game.start_time_utc}"]`)).not.toBeNull();
    });

    it('renders unavailable when a start time is missing', () => {
        expect(createGameCard({ ...game, start_time_utc: null }).textContent).toContain('Start time unavailable');
    });

    it('renders an independent status for each team', () => {
        expect(createGameCard(game).textContent).toContain('Not Reported');
        expect(createGameCard(game).textContent).toContain('Corroborated');
    });

    it('renders the lineup source count', () => {
        expect(createGameCard(game).textContent).toContain('2 sources');
    });

    it('renders a returned score beside each team', () => {
        const card = createGameCard(game);
        expect([...card.querySelectorAll('.tabular-nums')].map((score) => score.textContent)).toEqual(['2', '4']);
    });

    it('does not render score elements when scores are unavailable', () => {
        const card = createGameCard({
            ...game,
            away: { ...game.away, score: null },
            home: { ...game.home, score: null },
        });
        expect(card.querySelectorAll('.tabular-nums')).toHaveLength(0);
    });

    it('renders the game state label', () => {
        expect(createGameCard({ ...game, game_state: 'PRE', game_state_label: 'Starting soon' }).textContent)
            .toContain('Starting soon');
    });

    it('renders a reported starting goalie on a pregame team', () => {
        const card = createGameCard({
            ...game,
            away: {
                ...game.away,
                starting_goalie: {
                    name: 'Jeremy Swayman',
                    status: 'confirmed',
                    provider: 'rotowire',
                    avatar_url: 'https://example.test/swayman.png',
                },
            },
        });
        expect(card.textContent).toContain('Jeremy Swayman');
        expect(card.textContent).toContain('Confirmed');
        expect(card.textContent).not.toContain('Starting goalie:');
        expect(card.querySelector('img[src="https://example.test/swayman.png"]')).not.toBeNull();
    });

    it('labels a fallback starting goalie as projected', () => {
        const card = createGameCard({
            ...game,
            home: {
                ...game.home,
                starting_goalie: { name: 'Igor Shesterkin', status: 'projected', selection_source: 'goalie_projection' },
            },
        });
        expect(card.textContent).toContain('Igor Shesterkin');
        expect(card.textContent).toContain('Projected');
    });

    it('renders a team logo when one is available', () => {
        expect(createGameCard(game).querySelector('img').alt).toBe('MTL logo');
    });

    it('renders the team abbreviation when a logo is unavailable', () => {
        expect(createGameCard(game).textContent).toContain('TOR');
    });

    it('renders an empty schedule state', () => {
        const container = document.createElement('div');
        renderGames(container, []);
        expect(container.textContent).toContain('No NHL games are scheduled for this date.');
    });

    it('renders every returned game', () => {
        const container = document.createElement('div');
        renderGames(container, [game, { ...game, nhl_game_id: 2026010002 }]);
        expect(container.querySelectorAll('article')).toHaveLength(2);
    });

    it('does nothing when the lineup page root is absent', () => {
        expect(initializeGamesPage(null, vi.fn())).toBeNull();
    });

    it('loads the next date without refreshing the page', async () => {
        document.body.innerHTML = pageMarkup();
        const fetcher = vi.fn(() => response());
        initializeGamesPage(document.querySelector('main'), fetcher);
        document.querySelector('[data-games-next]').click();
        await settle();
        expect(fetcher).toHaveBeenCalledWith('http://localhost:3000/games/payload?date=2026-09-21', expect.any(Object));
        expect(document.querySelector('[data-games-date]').value).toBe('2026-09-21');
        expect(window.location.search).toBe('?date=2026-09-21');
    });

    it('loads the previous date without refreshing the page', async () => {
        document.body.innerHTML = pageMarkup();
        const fetcher = vi.fn(() => response({ games: [], meta: { date: '2026-09-19', count: 0 } }));
        initializeGamesPage(document.querySelector('main'), fetcher);
        document.querySelector('[data-games-previous]').click();
        await settle();
        expect(fetcher).toHaveBeenCalledWith('http://localhost:3000/games/payload?date=2026-09-19', expect.any(Object));
    });

    it('loads a manually selected date automatically', async () => {
        document.body.innerHTML = pageMarkup();
        const fetcher = vi.fn(() => response({ games: [], meta: { date: '2026-09-25', count: 0 } }));
        initializeGamesPage(document.querySelector('main'), fetcher);
        const input = document.querySelector('[data-games-date]');
        input.value = '2026-09-25';
        input.dispatchEvent(new Event('change'));
        await settle();
        expect(fetcher).toHaveBeenCalledWith('http://localhost:3000/games/payload?date=2026-09-25', expect.any(Object));
    });

    it('updates the human-readable heading after loading', async () => {
        document.body.innerHTML = pageMarkup();
        initializeGamesPage(document.querySelector('main'), vi.fn(() => response()));
        document.querySelector('[data-games-next]').click();
        await settle();
        expect(document.querySelector('[data-games-description]').textContent).toContain('Monday, September 21, 2026');
    });

    it('restores the prior date and displays an error when loading fails', async () => {
        document.body.innerHTML = pageMarkup();
        initializeGamesPage(document.querySelector('main'), vi.fn(() => Promise.resolve({ ok: false })));
        document.querySelector('[data-games-next]').click();
        await settle();
        expect(document.querySelector('[data-games-date]').value).toBe('2026-09-20');
        expect(document.querySelector('[data-games-status]').textContent).toContain('could not be loaded');
    });
});

describe('Vue game ordering', () => {
    let app;
    const matchup = (id, state, hour) => ({
        ...game, nhl_game_id: id, game_state: state,
        start_time_utc: `2026-09-20T${hour}:00:00Z`,
        away: { ...game.away, team_abbrev: `TEAM${id}` },
    });
    const order = () => [...document.querySelectorAll('article h2')].map((node) => node.textContent);
    beforeEach(() => {
        document.body.innerHTML = '<div id="sorted-games"></div>';
    });
    afterEach(() => {
        app?.unmount();
        app = null;
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('places live games first and final games last with puck-drop order inside groups', () => {
        const games = [matchup(1, 'FINAL', '18'), matchup(2, 'FUT', '23'), matchup(3, 'LIVE', '22'), matchup(4, 'CRIT', '21'), matchup(5, 'PRE', '20')];
        app = createApp(GamesIndex, { initialPayload: { games, meta: { date: '2026-09-20' } }, payloadUrl: '/games/payload' });
        app.mount('#sorted-games');
        expect(order()).toEqual(['TEAM4 at TOR', 'TEAM3 at TOR', 'TEAM5 at TOR', 'TEAM2 at TOR', 'TEAM1 at TOR']);
        expect(games.map((item) => item.nhl_game_id)).toEqual([1, 2, 3, 4, 5]);
    });

    it('keeps the games list unchanged when background feed health changes', async () => {
        const warning = ref('');
        const spy = vi.spyOn(liveFeed, 'useLiveGameFeed').mockReturnValue({ warning });
        try {
            app = createApp(GamesIndex, { initialPayload: { games: [{ ...matchup(1, 'LIVE', '18'), live_mode: true }],
                meta: { date: '2026-09-20' } }, payloadUrl: '/games/payload' });
            app.mount('#sorted-games');
            await nextTick();
            const root = document.querySelector('#sorted-games');
            const card = root.querySelector('article');
            const before = root.innerHTML;
            warning.value = 'Live updates delayed. Reconnecting…';
            await nextTick();
            expect(root.innerHTML).toBe(before);
            expect(root.querySelector('article')).toBe(card);
            expect(root.textContent).not.toContain('Reconnecting');
        } finally {
            spy.mockRestore();
        }
    });

    it('reorders updated game states after an AJAX date change', async () => {
        app = createApp(GamesIndex, { initialPayload: { games: [matchup(1, 'LIVE', '18'), matchup(2, 'FUT', '20')], meta: { date: '2026-09-20' } }, payloadUrl: '/games/payload' });
        app.mount('#sorted-games');
        vi.stubGlobal('fetch', vi.fn(() => response({ games: [matchup(1, 'FINAL', '18'), matchup(2, 'LIVE', '20')], meta: { date: '2026-09-21' } })));
        document.querySelector('[aria-label="Next game date"]').click();
        await settle();
        await nextTick();
        expect(order()).toEqual(['TEAM2 at TOR', 'TEAM1 at TOR']);
    });
});

describe('Vue game presentation', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="vue-game"></div>';
    });

    it('renders the matchup through the Vue game card', () => {
        createApp(GameCard, { game }).mount('#vue-game');
        expect(document.body.textContent).toContain('MTL at TOR');
    });

    it('renders both team scores through the Vue game card', () => {
        createApp(GameCard, { game }).mount('#vue-game');
        expect([...document.querySelectorAll('.tabular-nums')].map((node) => node.textContent)).toEqual(['2', '4']);
    });

    it('uses the final-state visual treatment', () => {
        createApp(GameCard, { game: { ...game, game_state: 'FINAL', game_state_label: 'Final' } }).mount('#vue-game');
        expect(document.body.querySelector('.bg-emerald-50')?.textContent).toBe('Final');
    });

    it('renders reported goalies and scratches in Vue lineup details', () => {
        const team = {
            team_abbrev: 'TOR',
            lineup: {
                evidence_status: 'reported', source_count: 1, last_observed_at: '2026-09-20T15:00:00Z',
                sources: [],
                players: [
                    { player_name: 'Starting Goalie', line_key: 'G', slot_index: 1, resolution_status: 'resolved' },
                    { player_name: 'Healthy Scratch', line_key: 'SCR', slot_index: 1, resolution_status: 'resolved' },
                ],
            },
        };
        createApp(LineupTeam, { team, side: 'Home' }).mount('#vue-game');
        expect(document.body.textContent).toContain('Starting Goalie');
        expect(document.body.textContent).toContain('Healthy Scratch');
    });

    it('renders lineup source links in Vue lineup details', () => {
        const team = {
            team_abbrev: 'TOR',
            lineup: {
                evidence_status: 'reported', source_count: 1, last_observed_at: '2026-09-20T15:00:00Z',
                players: [],
                sources: [{ source_id: 1, name: 'Team Reporter', handle: 'reporter', post_url: 'https://x.com/reporter/status/1' }],
            },
        };
        createApp(LineupTeam, { team, side: 'Home' }).mount('#vue-game');
        expect(document.querySelector('a[href="https://x.com/reporter/status/1"]')?.textContent).toContain('@reporter');
    });
});

describe('game detail lineup and prediction tabs', () => {
    let app;
    const team = {
        team_abbrev: 'TOR', is_projected: true, lineup: null,
        display_lineup: { evidence_status: 'projected', sources: [], players: [
            { nhl_player_id: 1, player_name: 'Projected Skater', line_key: 'F1', slot_index: 1 },
        ] },
        injuries: [{ nhl_player_id: 2, player_name: 'Injured Skater', availability: 'out', body_part: 'Hip' }],
        predictions: [{ nhl_player_id: 1, player_name: 'Projected Skater', line_key: 'F1',
            projection_source: 'sat_model', model_run_id: 7, game_projected_toi_seconds: 1200,
            projected_sat: 4, projected_sog: 2, projected_goals: 0.2,
            projected_sat_per_60: 12, projected_sog_per_60: 6, projected_goals_per_60: 0.6 }],
    };
    beforeEach(() => { document.body.innerHTML = '<div id="detail-tabs"></div>'; });
    afterEach(() => { app?.unmount(); document.body.innerHTML = ''; });

    it('defaults to the projected lineup and lists injuries below it', () => {
        app = createApp(LineupTeam, { team, side: 'Home' });
        app.mount('#detail-tabs');
        expect(document.querySelector('#team-home-lineup').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#team-home-lineup-panel').style.display).not.toBe('none');
        expect(document.querySelector('#team-home-prediction-panel').style.display).toBe('none');
        expect(document.querySelector('#team-home-lineup-panel').textContent).toContain('Projected Skater');
        expect(document.querySelector('[aria-label="Injured players"]').textContent).toContain('Injured Skater');
        expect(document.querySelector('header').textContent).toContain('Projected');
    });

    it('switches in place and displays all six model rates', async () => {
        app = createApp(LineupTeam, { team, side: 'Home' });
        app.mount('#detail-tabs');
        document.querySelector('#team-home-prediction').click();
        await nextTick();
        expect(document.querySelector('#team-home-prediction-panel').style.display).not.toBe('none');
        expect([...document.querySelectorAll('tbody td')].slice(1).map((cell) => cell.textContent))
            .toEqual(['12.00', '4.00', '6.00', '2.00', '0.60', '0.20']);
        expect(document.querySelector('tbody').textContent).not.toContain('Injured Skater');
    });

    it('keeps the other team on its selected tab', async () => {
        app = createApp({ render: () => [h(LineupTeam, { team, side: 'Away' }), h(LineupTeam, { team, side: 'Home' })] });
        app.mount('#detail-tabs');
        document.querySelector('#team-home-prediction').click();
        await nextTick();
        expect(document.querySelector('#team-home-prediction').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#team-away-lineup').getAttribute('aria-selected')).toBe('true');
    });

    it('preserves zero while rendering missing rates as unavailable', () => {
        app = createApp(LineupTeam, { team: { ...team, predictions: [{ player_name: 'Zero Skater',
            projected_goals: 0, game_projected_toi_seconds: 900 }] }, side: 'Home' });
        app.mount('#detail-tabs');
        expect([...document.querySelectorAll('tbody td')].slice(1).map((cell) => cell.textContent))
            .toEqual(['—', '—', '—', '—', '0.00', '0.00']);
    });

    it('sorts numeric rates both directions without replacing the lineup', async () => {
        app = createApp(LineupTeam, { team: { ...team, predictions: [...team.predictions,
            { player_name: 'Lower Rate', projected_sat: 1 }] }, side: 'Home' });
        app.mount('#detail-tabs');
        const button = [...document.querySelectorAll('th button')].find((node) => node.textContent === 'SAT/GP');
        button.click();
        await nextTick();
        expect(document.querySelector('tbody tr').textContent).toContain('Lower Rate');
        button.click();
        await nextTick();
        expect(document.querySelector('tbody tr').textContent).toContain('Projected Skater');
        expect(document.querySelector('#team-home-lineup-panel').textContent).toContain('Projected Skater');
    });

    it('supports keyboard tab selection and focus', async () => {
        app = createApp(LineupTeam, { team, side: 'Home' });
        app.mount('#detail-tabs');
        document.querySelector('#team-home-lineup').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
        await nextTick();
        expect(document.activeElement.id).toBe('team-home-prediction');
        expect(document.querySelector('#team-home-prediction').getAttribute('aria-selected')).toBe('true');
    });

    it('shows an empty prediction state without inventing players', () => {
        app = createApp(LineupTeam, { team: { team_abbrev: 'TOR' }, side: 'Home' });
        app.mount('#detail-tabs');
        expect(document.querySelector('#team-home-prediction-panel').textContent).toContain('No player projections');
        expect(document.querySelector('tbody')).toBeNull();
    });
});

describe('Vue toggle switch', () => {
    beforeEach(() => {
        document.body.innerHTML = '<div id="vue-toggle"></div>';
    });

    it('exposes accessible switch state', () => {
        createApp(ToggleSwitch, { modelValue: true, label: 'Enable sync' }).mount('#vue-toggle');
        const toggle = document.querySelector('[role="switch"]');
        expect(toggle.getAttribute('aria-label')).toBe('Enable sync');
        expect(toggle.getAttribute('aria-checked')).toBe('true');
    });

    it('emits the inverse value when selected', () => {
        const changed = vi.fn();
        createApp(ToggleSwitch, {
            modelValue: false,
            label: 'Enable sync',
            'onUpdate:modelValue': changed,
        }).mount('#vue-toggle');
        document.querySelector('[role="switch"]').click();
        expect(changed).toHaveBeenCalledWith(true);
    });

    it('does not emit while disabled', () => {
        const changed = vi.fn();
        createApp(ToggleSwitch, {
            modelValue: false,
            disabled: true,
            label: 'Enable sync',
            'onUpdate:modelValue': changed,
        }).mount('#vue-toggle');
        document.querySelector('[role="switch"]').click();
        expect(changed).not.toHaveBeenCalled();
    });

    it('moves the switch thumb for the enabled state', () => {
        createApp(ToggleSwitch, { modelValue: true, label: 'Enable sync' }).mount('#vue-toggle');
        expect(document.querySelector('[role="switch"] span').classList.contains('translate-x-5')).toBe(true);
    });
});

describe('Vue game sync settings', () => {
    const props = {
        initialPayload: { games: [], meta: { date: '2026-09-21', count: 0 } },
        payloadUrl: '/games/payload',
        canManageGameSync: true,
        gameSyncSchedule: { enabled: false, lanes: { today: { interval_seconds: 60 } } },
        gameSyncScheduleUrl: '/admin/imports/nhl-game-boxscores/schedule',
    };

    beforeEach(() => {
        document.body.innerHTML = '<div id="vue-games"></div>';
        global.fetch = vi.fn(() => Promise.resolve({ ok: true, json: () => Promise.resolve({}) }));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    function openSettings() {
        createApp(GamesIndex, props).mount('#vue-games');
        document.querySelector('[aria-label="Game sync settings"]').click();
    }

    it('shows only the Sync label beside the toggle', () => {
        openSettings();
        expect(document.querySelector('[role="dialog"]').textContent).toContain('Sync');
        expect(document.querySelector('[role="dialog"]').textContent).not.toContain('Sync today’s games');
    });

    it('does not render frequency submit or cancel actions', () => {
        openSettings();
        expect(document.querySelector('[role="dialog"]').textContent).not.toContain('Save frequency');
        expect(document.querySelector('[role="dialog"]').textContent).not.toContain('Cancel');
    });

    it('persists the toggle immediately through AJAX', async () => {
        openSettings();
        document.querySelector('[role="switch"]').click();
        await settle();
        expect(fetch).toHaveBeenCalledWith(
            '/admin/imports/nhl-game-boxscores/schedule',
            expect.objectContaining({ method: 'PUT' }),
        );
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ enabled: true, timing: { start_before_minutes: 30, pregame_seconds: 900, live_seconds: 300 } });
    });

    it('debounces frequency persistence through AJAX', async () => {
        vi.useFakeTimers();
        openSettings();
        const hoursInput = document.querySelector('input[type="number"]');
        hoursInput.value = '1';
        hoursInput.dispatchEvent(new Event('input', { bubbles: true }));
        await settle();
        expect(fetch).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(500);
        await settle();
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ enabled: false, timing: { start_before_minutes: 30, pregame_seconds: 4500, live_seconds: 300 } });
    });
});


describe('Inertia mobile navigation', () => {
    let app;
    let page;
    const mobileNav = () => document.querySelector('nav[aria-label="Mobile navigation"]');

    beforeEach(() => {
        document.body.innerHTML = '<div id="mobile-shell"></div>';
        page = { url: '/dashboard', props: {
            auth: { user: { id: 1, name: 'Rob' } },
            shell: {
                primary: [
                    { label: 'Home', href: '/', active: true },
                    { label: 'Stats', href: '/stats', active: false },
                    { label: 'Leagues', href: '/leagues', active: false },
                ],
                news: [
                    { label: 'Transactions', href: '/transactions', active: false },
                    { label: 'Starting Goalies', href: '/starting-goalies', active: false },
                    { label: 'Injuries', href: '/injuries', active: false },
                ],
                organization: { id: null }, csrf: 'test-token', flashes: [],
                avatar: '/avatar.png', login_url: '/auth/discord',
            },
        } };
        vi.spyOn(inertia, 'usePage').mockImplementation(() => page);
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => ({ snapshots: [], games: [], meta: {} }) })));
        vi.spyOn(shellRealtime, 'connectShellRealtime').mockImplementation(options => { options.connectionState?.(true); return () => {}; });
    });

    afterEach(() => {
        app?.unmount();
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    function mountShell() {
        app = createApp(AppLayout);
        app.mount('#mobile-shell');
    }

    it('places the desktop home logo before the menu and account avatar after it', () => {
        mountShell();
        const menu = document.querySelector('[aria-label="Primary navigation"]');
        const row = menu.parentElement;
        const home = row.firstElementChild;
        expect(home.getAttribute('href')).toBe('/');
        expect(home.getAttribute('aria-label')).toBe('Home');
        expect(home.querySelector('image').getAttribute('href')).toBe('/images/logo.png');
        expect(home.querySelector('image').getAttribute('filter')).toBe('url(#desktop-brand-transparent)');
        expect(home.querySelector('filter').id).toBe('desktop-brand-transparent');
        expect(home.querySelector('svg').getAttribute('viewBox')).toBe('0 0 928 804');
        expect(menu.querySelector('a[href="/"]')).toBeNull();
        expect(menu.querySelector('a[href="/stats"]')).not.toBeNull();
        expect(menu.querySelector('a[href="/leagues"]')).not.toBeNull();
        expect(row.lastElementChild.getAttribute('aria-label')).toBe('Open account');
        expect(row.lastElementChild.querySelector('img').getAttribute('src')).toBe('/avatar.png');
    });

    it('matches the original dark mobile bar and evenly spaced icon layout', () => {
        mountShell();
        expect(mobileNav().classList.contains('bg-gray-900')).toBe(true);
        expect(mobileNav().classList.contains('md:hidden')).toBe(true);
        expect(mobileNav().querySelector('ul').children).toHaveLength(5);
        expect(mobileNav().querySelectorAll('svg')).toHaveLength(4);
        expect(mobileNav().querySelector('a[href="/"] image').getAttribute('href')).toBe('/images/logo.png');
        expect(mobileNav().querySelector('a[href="/"] image').getAttribute('filter')).toBe('url(#mobile-brand-transparent)');
        const home = mobileNav().querySelector('[aria-current="page"]');
        expect(home.getAttribute('aria-label')).toBe('Home');
        expect(home.textContent.trim()).toBe('');
        const logo = home.querySelector('svg');
        const avatar = mobileNav().querySelector('[aria-label="Open account"] img');
        expect(logo.classList.contains('h-11')).toBe(true);
        expect(logo.classList.contains('w-12')).toBe(true);
        expect(avatar.classList.contains('h-9')).toBe(true);
        expect(avatar.classList.contains('w-9')).toBe(true);
        expect(logo.getAttribute('viewBox')).toBe('0 0 928 804');
        expect(logo.getAttribute('preserveAspectRatio')).toBe('xMidYMid meet');
        expect(mobileNav().querySelector('a[href="/stats"]')).not.toBeNull();
        expect(mobileNav().querySelector('a[href="/leagues"]')).toBeNull();
    });

    it('shows the account avatar in the original circular style', () => {
        mountShell();
        const account = mobileNav().querySelector('[aria-label="Open account"]');
        expect(account.querySelector('img').getAttribute('src')).toBe('/avatar.png');
        expect(account.querySelector('img').classList.contains('rounded-full')).toBe(true);
        expect(account.querySelector('.sr-only').textContent).toBe('Account');
    });

    it('shows the guest Discord sign-in item without member controls', () => {
        page.props.auth.user = null;
        mountShell();
        expect(mobileNav().querySelector('ul').children).toHaveLength(4);
        const signIn = mobileNav().querySelector('a[href="/auth/discord"]');
        expect(signIn.textContent).toContain('Sign In');
        expect(signIn.querySelector('img').getAttribute('src')).toBe('/images/Discord-Symbol-White.svg');
        expect(mobileNav().querySelector('[aria-label="Open account"]')).toBeNull();
        expect(mobileNav().textContent).not.toContain('Menu');
        expect(shellRealtime.connectShellRealtime).toHaveBeenCalledWith(expect.objectContaining({ userId: undefined }));
    });

    it('opens the mobile News menu independently of desktop navigation', async () => {
        mountShell();
        const trigger = mobileNav().querySelector('[aria-label="Open news menu"]');
        trigger.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await nextTick();
        await nextTick();
        expect(trigger.getAttribute('aria-expanded')).toBe('true');
        const menus = document.querySelectorAll('[role="menu"]');
        expect(menus).toHaveLength(1);
        expect([...menus[0].querySelectorAll('a')].map(link => link.getAttribute('href')))
            .toEqual(['/transactions', '/starting-goalies', '/injuries']);
        menus[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        await nextTick();
        expect(trigger.getAttribute('aria-expanded')).toBe('false');
    });

    it('opens the desktop Tools menu with its backend-owned Schedule link', async () => {
        page.props.shell.tools = [{ label: 'Schedule', href: '/tools/schedule', active: true }];
        mountShell();
        const trigger = document.querySelector('[aria-label="Open tools menu"]');
        trigger.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await nextTick();
        await nextTick();
        expect(trigger.getAttribute('aria-expanded')).toBe('true');
        expect(document.querySelector('[role="menu"] a').getAttribute('href')).toBe('/tools/schedule');
        expect(document.querySelector('[role="menu"] a').getAttribute('aria-current')).toBe('page');
    });

    it('lets guests open Tools from the mobile bar without member navigation', async () => {
        page.props.auth.user = null;
        page.props.shell.tools = [{ label: 'Schedule', href: '/tools/schedule', active: false }];
        mountShell();
        mobileNav().querySelector('[aria-label="Open tools navigation"]').click();
        await nextTick();
        await nextTick();
        const nav = document.querySelector('[aria-label="Tools navigation"]');
        expect(nav.querySelector('a').getAttribute('href')).toBe('/tools/schedule');
        expect(nav.textContent).not.toContain('Profile');
        expect(document.querySelector('[role="dialog"]')).not.toBeNull();
    });

    it('includes Tools in the member navigation drawer without removing existing entries', async () => {
        page.props.shell.tools = [{ label: 'Schedule', href: '/tools/schedule', active: false }];
        mountShell();
        [...mobileNav().querySelectorAll('button')].find(button => button.textContent.trim() === 'Menu').click();
        await nextTick();
        await nextTick();
        const nav = document.querySelector('[aria-label="All navigation"]');
        expect(nav.querySelector('a[href="/stats"]')).not.toBeNull();
        expect(nav.querySelector('a[href="/tools/schedule"]')).not.toBeNull();
        expect(nav.textContent).toContain('Tools');
    });
    it('reserves the Schedule viewport beneath the scoreboard and above mobile navigation', () => {
        page.component = 'Tools/Schedule';
        page.url = '/tools/schedule';
        mountShell();
        const root = document.querySelector('#mobile-shell').firstElementChild;
        expect(root.classList.contains('h-dvh')).toBe(true);
        expect(root.classList.contains('flex-col')).toBe(true);
        expect(root.classList.contains('overflow-hidden')).toBe(true);
        expect(root.classList.contains('pb-[calc(5rem+env(safe-area-inset-bottom))]')).toBe(true);
        expect(root.classList.contains('md:pb-0')).toBe(true);
        const content = document.querySelector('#page-content');
        expect(content.classList.contains('min-h-0')).toBe(true);
        expect(content.classList.contains('flex-1')).toBe(true);
        expect(content.classList.contains('overflow-hidden')).toBe(true);
        expect(content.classList.contains('overflow-y-auto')).toBe(false);
    });

    it('preserves ordinary page scrolling and the existing game-page layout outside Schedule', () => {
        page.component = 'Games/Show';
        mountShell();
        const root = document.querySelector('#mobile-shell').firstElementChild;
        expect(root.classList.contains('h-dvh')).toBe(false);
        expect(root.classList.contains('min-h-screen')).toBe(true);
        expect(root.classList.contains('lg:h-dvh')).toBe(true);
        expect(root.classList.contains('pb-20')).toBe(true);
        const content = document.querySelector('#page-content');
        expect(content.classList.contains('lg:overflow-y-auto')).toBe(true);
        expect(content.classList.contains('overflow-hidden')).toBe(false);
    });

});

describe('weekly Schedule page', () => {
    let app;
    let state;
    let visit;
    const mount = () => {
        app = createApp({ render: () => h(WeeklySchedule, { schedule: state.schedule }) });
        app.mount('#weekly-schedule');
    };
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-11-18T14:00:00Z'));
        document.body.innerHTML = '<div id="weekly-schedule"></div>';
        const days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((label, index) => ({
            label, date: `2026-11-${16 + index}`, display_date: `Nov ${16 + index}`, is_today: index === 2, is_off_night: index === 0,
        }));
        state = reactive({ schedule: {
            week_start: '2026-11-16', label: 'Nov 16 – Nov 22, 2026', days, is_current_week: true, game_count: 1,
            previous_url: '/tools/schedule?week=2026-11-09', next_url: '/tools/schedule?week=2026-11-23', current_url: '/tools/schedule',
            teams: ['MTL', 'TOR'].map((abbrev, index) => ({ id: index + 1, abbrev, name: abbrev, logo: `/${abbrev}.svg`, total_gp: 1, off_night_gp: 1,
                days: Object.fromEntries(days.map(day => [day.date, day.label === 'Mon' ? [{ id: 7, href: '/games/7',
                    opponent: index ? 'MTL' : 'TOR', venue: index ? 'home' : 'away', time: '7:00 PM', status: null }] : []])),
            })),
        } });
        state.schedule.off_nights = {
            label: 'Remaining 2026–27 season · From Nov 18, 2026', game_count: 1,
            from_date: '2026-11-18',
            period_ends: { this_week_gp: '2026-11-22', next_two_weeks_gp: '2026-11-29', this_month_gp: '2026-11-30' },
            teams: state.schedule.teams.map(team => ({ ...team, this_week_gp: 0, next_two_weeks_gp: 1, this_month_gp: 1, games: [{
                id: 99, href: '/games/99', date: '2026-11-23', label: 'Mon Nov 23',
                opponent: team.abbrev === 'MTL' ? 'TOR' : 'MTL', venue: 'home',
            }] })),
        };
        visit = vi.spyOn(inertia.router, 'get').mockImplementation(() => {});
    });
    afterEach(() => { app?.unmount(); document.body.innerHTML = ''; vi.restoreAllMocks(); vi.useRealTimers(); });

    it('renders only Team Monday through Sunday and Total GP columns', () => {
        mount();
        expect([...document.querySelectorAll('thead th')].map(cell => cell.textContent.replace(/Nov \d+/, '').trim()))
            .toEqual(['Team', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun', 'Total GP']);
        expect(document.querySelectorAll('tbody tr')).toHaveLength(2);
        expect(document.querySelectorAll('tbody tr')[0].children).toHaveLength(9);
    });

    it('shows reciprocal home and away opponents with Eastern start times', () => {
        mount();
        const links = [...document.querySelectorAll('tbody a')];
        expect(links[0].textContent).toContain('@TOR');
        expect(links[1].textContent).toContain('vsMTL');
        expect(links[0].getAttribute('aria-label')).toContain('away at TOR');
        expect(links[0].textContent).toContain('7:00 PM');
        expect(document.querySelector('main').textContent).toContain('All times Eastern');
    });

    it('fits all seven days with fixed mobile columns and retains desktop sizing', () => {
        mount();
        const region = document.querySelector('[aria-label="Weekly NHL team schedule"]');
        const table = region.querySelector('table');
        expect(region.classList.contains('overflow-x-auto')).toBe(false);
        expect(region.classList.contains('mt-2')).toBe(false);
        expect(table.classList.contains('table-fixed')).toBe(true);
        expect(table.classList.contains('min-w-[920px]')).toBe(false);
        expect(table.classList.contains('text-[9px]')).toBe(true);
        expect(table.classList.contains('min-[420px]:text-[10px]')).toBe(true);
        expect(table.classList.contains('lg:table-auto')).toBe(true);
        expect(table.querySelectorAll('colgroup col')).toHaveLength(9);
        expect(table.querySelectorAll('img')).toHaveLength(0);
        expect(table.querySelector('tbody a').classList.contains('min-h-6')).toBe(true);
        expect(table.querySelector('tbody td').classList.contains('py-1')).toBe(true);
        expect(table.querySelector('colgroup col').classList.contains('w-[10%]')).toBe(true);
        expect(document.querySelector('tbody th').classList.contains('lg:sticky')).toBe(true);
        expect(document.querySelector('tbody tr').lastElementChild.classList.contains('lg:right-0')).toBe(true);
    });

    it('requests the selected week while retaining the current table during loading', async () => {
        mount();
        const table = document.querySelector('table');
        document.querySelector('[aria-label="Next week"]').click();
        expect(visit).toHaveBeenCalledWith(state.schedule.next_url, {}, expect.objectContaining({ preserveState: true, preserveScroll: true }));
        visit.mock.calls[0][2].onStart();
        await nextTick();
        expect(document.querySelector('table')).toBe(table);
        expect(document.querySelector('main').getAttribute('aria-busy')).toBe('true');
        expect(document.querySelector('[aria-label="Previous week"]').disabled).toBe(true);
        visit.mock.calls[0][2].onFinish();
        await nextTick();
        expect(document.querySelector('main').getAttribute('aria-busy')).toBe('false');
    });

    it('uses the previous-week URL and enables This Week for a historical selection', () => {
        state.schedule.is_current_week = false;
        mount();
        document.querySelector('[aria-label="Previous week"]').click();
        expect(visit.mock.calls[0][0]).toBe(state.schedule.previous_url);
        [...document.querySelectorAll('button')].find(button => button.textContent === 'This Week').click();
        expect(visit.mock.calls[1][0]).toBe('/tools/schedule');
    });

    it('updates the displayed days and rows when navigation supplies new props', async () => {
        mount();
        state.schedule = { ...state.schedule, label: 'Nov 23 – Nov 29, 2026', game_count: 0,
            teams: [{ ...state.schedule.teams[0], total_gp: 0, days: {} }],
            days: state.schedule.days.map((day, index) => ({ ...day, date: `2026-11-${23 + index}`, display_date: `Nov ${23 + index}`, is_today: false })),
        };
        await nextTick();
        expect(document.querySelector('main').textContent).toContain('Nov 23 – Nov 29');
        expect(document.querySelectorAll('tbody tr')).toHaveLength(1);
        expect(document.querySelector('tbody tr').lastElementChild.textContent).toBe('0');
    });

    it('shows postponed status and zero GP without hiding the game', () => {
        state.schedule.teams[0].days['2026-11-16'][0].status = 'Postponed';
        state.schedule.teams[0].total_gp = 0;
        mount();
        expect(document.querySelector('tbody a').textContent).toContain('Postponed');
        expect(document.querySelector('tbody tr').lastElementChild.textContent).toBe('0');
    });

    it('reports explicit navigation errors beside the tabs without reserving table space and permits retry', async () => {
        mount();
        const feedback = document.querySelector('[role="status"]');
        expect(feedback.classList.contains('absolute')).toBe(true);
        expect(feedback.classList.contains('h-5')).toBe(false);
        document.querySelector('[aria-label="Next week"]').click();
        visit.mock.calls[0][2].onStart();
        visit.mock.calls[0][2].onError();
        visit.mock.calls[0][2].onFinish();
        await nextTick();
        expect(document.querySelector('[role="status"]')).toBe(feedback);
        expect(feedback.textContent).toContain('Please try again');
        expect(document.querySelector('[aria-label="Next week"]').disabled).toBe(false);
    });

    it('defaults to Weekly and switches to Off Nights without a request', async () => {
        mount();
        const tabs = [...document.querySelectorAll('[role=tab]')];
        expect(tabs.map(tab => tab.textContent)).toEqual(['Weekly', 'Off Nights']);
        expect(tabs[0].getAttribute('aria-selected')).toBe('true');
        tabs[1].click();
        await nextTick();
        expect(tabs[1].getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('[role=tabpanel]').id).toBe(tabs[1].getAttribute('aria-controls'));
        expect(document.querySelector('main').textContent).toContain('50% or fewer');
        expect(document.querySelector('[role=tabpanel]').firstElementChild.getAttribute('role')).toBe('region');
        expect(document.querySelectorAll('tbody tr')).toHaveLength(2);
        expect([...document.querySelectorAll('thead th')].map(cell => cell.textContent)).toEqual(['Team', 'This Week', 'Next 2 Weeks', 'This Month', 'Season']);
        expect(document.querySelectorAll('tbody a, tbody img')).toHaveLength(0);
        expect(document.querySelector('tbody tr').children).toHaveLength(5);
        expect(document.querySelector('[aria-label="Schedule week"]')).toBeNull();
        expect(document.querySelector('header').textContent).toContain('Remaining 2026–27 season');
        expect(document.querySelector('tbody tr').lastElementChild.textContent).toBe('1');
        expect(visit).not.toHaveBeenCalled();
    });

    it('shows server-provided remaining off-night counts independently of weekly games', async () => {
        state.schedule.off_nights.teams[0].off_night_gp = 0;
        state.schedule.off_nights.teams[0].games = [];
        state.schedule.teams[0].days['2026-11-16'][0].status = 'Postponed';
        state.schedule.teams[0].days['2026-11-17'] = [{ id: 8, href: '/games/8', opponent: 'BOS', venue: 'home', status: null }];
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        const row = [...document.querySelectorAll('tbody tr')].find(candidate => candidate.querySelector('th').textContent === 'MTL');
        expect(row.querySelectorAll('a')).toHaveLength(0);
        expect(row.textContent).toContain('MTL');
        expect(row.lastElementChild.textContent).toBe('0');
    });

    it('supports arrow Home and End keyboard navigation between schedule tabs', async () => {
        mount();
        const tabs = [...document.querySelectorAll('[role=tab]')];
        for (const [index, key, expected] of [[0, 'ArrowRight', 1], [1, 'Home', 0], [0, 'End', 1], [1, 'ArrowLeft', 0]]) {
            tabs[index].dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
            await nextTick();
            expect(document.activeElement).toBe(tabs[expected]);
            expect(tabs[expected].getAttribute('tabindex')).toBe('0');
            expect(tabs[1 - expected].getAttribute('tabindex')).toBe('-1');
        }
    });

    it('keeps remaining-season off nights unchanged after browsing a different week', async () => {
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        document.querySelectorAll('[role=tab]')[0].click();
        await nextTick();
        document.querySelector('[aria-label="Next week"]').click();
        expect(visit.mock.calls[0][2].preserveState).toBe(true);
        state.schedule = { ...state.schedule, label: 'Nov 23 – Nov 29, 2026',
            days: state.schedule.days.map(day => ({ ...day, is_off_night: false })),
            teams: state.schedule.teams.map(team => ({ ...team, off_night_gp: 0 })),
        };
        await nextTick();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect(document.querySelector('[role=tabpanel]').id).toBe('schedule-panel-off-nights');
        expect(document.querySelector('caption').textContent).toContain('Remaining 2026–27 season');
        expect([...document.querySelectorAll('thead th')].map(cell => cell.textContent)).toEqual(['Team', 'This Week', 'Next 2 Weeks', 'This Month', 'Season']);
        expect(document.querySelectorAll('tbody a, tbody img')).toHaveLength(0);
        expect(document.querySelector('tbody tr').children).toHaveLength(5);
        expect(document.querySelector('tbody tr').lastElementChild.textContent).toBe('1');
        document.querySelectorAll('[role=tab]')[0].click();
        await nextTick();
        expect(document.querySelectorAll('thead th')).toHaveLength(9);
    });

    it('shows remaining-season empty state instead of the selected weeks empty state', async () => {
        state.schedule.game_count = 0;
        state.schedule.off_nights.game_count = 0;
        state.schedule.off_nights.teams = state.schedule.off_nights.teams.map(team => ({ ...team, games: [], off_night_gp: 0 }));
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect(document.querySelector('main').textContent).toContain('No remaining games available for this season.');
        expect(document.querySelector('main').textContent).not.toContain('No games available for this week.');
        expect(document.querySelectorAll('tbody tr')).toHaveLength(2);
    });

    it('defaults to numeric descending off-night totals and breaks ties alphabetically', async () => {
        const first = state.schedule.off_nights.teams[0];
        state.schedule.off_nights.teams = [
            { ...first, id: 3, abbrev: 'VAN', off_night_gp: 12 },
            { ...first, id: 4, abbrev: 'UTA', off_night_gp: 100 },
            { ...first, id: 5, abbrev: 'BOS', off_night_gp: 12 },
            { ...first, id: 6, abbrev: 'MTL', off_night_gp: 0 },
        ];
        const original = state.schedule.off_nights.teams.map(team => team.abbrev);
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect([...document.querySelectorAll('tbody th')].map(cell => cell.textContent)).toEqual(['UTA', 'BOS', 'VAN', 'MTL']);
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('descending');
        expect(document.querySelector('th[aria-sort] svg').classList.contains('rotate-180')).toBe(false);
        expect(state.schedule.off_nights.teams.map(team => team.abbrev)).toEqual(original);
        expect(visit).not.toHaveBeenCalled();
    });

    it('toggles off-night sort direction retains it between tabs and reorders changed counts', async () => {
        state.schedule.off_nights.teams[0].off_night_gp = 2;
        state.schedule.off_nights.teams[1].off_night_gp = 10;
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        document.querySelector('[aria-label="Sort Season ascending"]').click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('MTL');
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('ascending');
        expect(document.querySelector('th[aria-sort] svg').classList.contains('rotate-180')).toBe(true);
        document.querySelectorAll('[role=tab]')[0].click();
        await nextTick();
        const next = document.querySelector('[aria-label="Next week"]');
        expect(next.classList.contains('h-7')).toBe(true);
        expect(next.querySelector('svg').classList.contains('h-3')).toBe(true);
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('ascending');
        state.schedule.off_nights.teams[0].off_night_gp = 20;
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('TOR');
        document.querySelector('[aria-label="Sort Season descending"]').click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('MTL');
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('descending');
        expect(visit).not.toHaveBeenCalled();
    });

    it('renders prepared window counts in regular weight with compact responsive sizing', async () => {
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect([...document.querySelector('tbody tr').children].map(cell => cell.textContent)).toEqual(['MTL', '0', '1', '1', '1']);
        expect(document.querySelector('table').classList.contains('table-fixed')).toBe(true);
        expect(document.querySelector('table').classList.contains('text-[9px]')).toBe(true);
        expect(document.querySelector('table').classList.contains('min-[420px]:text-[10px]')).toBe(true);
        document.querySelectorAll('tbody th, tbody td, thead th').forEach(cell => {
            expect(cell.classList.contains('font-normal')).toBe(true);
            expect(cell.classList.contains('font-semibold')).toBe(false);
        });
        expect(document.querySelector('[aria-label="Sort This Week descending"]').title).toBe('2026-11-18 through 2026-11-22 (inclusive)');
    });

    it.each([
        ['This Week', 'this_week_gp'], ['Next 2 Weeks', 'next_two_weeks_gp'], ['This Month', 'this_month_gp'],
    ])('sorts %s counts locally in both directions without changing input order', async (label, key) => {
        state.schedule.off_nights.teams[0][key] = 2;
        state.schedule.off_nights.teams[1][key] = 10;
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        document.querySelector(`[aria-label="Sort ${label} descending"]`).click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('TOR');
        expect(document.querySelector('th[aria-sort]').textContent).toBe(label);
        document.querySelector(`[aria-label="Sort ${label} ascending"]`).click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('MTL');
        expect(state.schedule.off_nights.teams.map(team => team.abbrev)).toEqual(['MTL', 'TOR']);
        expect(visit).not.toHaveBeenCalled();
    });

    it('sorts team abbreviations alphabetically with a reversible accessible direction', async () => {
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        document.querySelector('[aria-label="Sort Team ascending"]').click();
        await nextTick();
        expect([...document.querySelectorAll('tbody th')].map(cell => cell.textContent)).toEqual(['MTL', 'TOR']);
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('ascending');
        document.querySelector('[aria-label="Sort Team descending"]').click();
        await nextTick();
        expect([...document.querySelectorAll('tbody th')].map(cell => cell.textContent)).toEqual(['TOR', 'MTL']);
    });

    it('retains season totals while showing missing window counts as unknown until refreshed', async () => {
        state.schedule.prepared = false;
        delete state.schedule.off_nights.period_ends;
        state.schedule.off_nights.teams.forEach(team => {
            delete team.this_week_gp;
            delete team.next_two_weeks_gp;
            delete team.this_month_gp;
        });
        mount();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        expect([...document.querySelector('tbody tr').children].map(cell => cell.textContent)).toEqual(['MTL', '—', '—', '—', '1']);
        state.schedule.off_nights.teams[0].this_week_gp = 0;
        document.querySelector('[aria-label="Sort This Week descending"]').click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('MTL');
        document.querySelector('[aria-label="Sort This Week ascending"]').click();
        await nextTick();
        expect(document.querySelector('tbody th').textContent).toBe('MTL');
        expect(document.querySelector('main').textContent).not.toContain('No remaining games');
    });

    it('keeps both table headers above vertically scrolling rows in bounded regions', async () => {
        mount();
        const assertPinnedHeader = () => {
            const region = document.querySelector('[role=tabpanel] [role=region]');
            expect(region.classList.contains('max-h-[60dvh]')).toBe(false);
            expect(region.classList.contains('min-h-0')).toBe(true);
            expect(region.classList.contains('flex-1')).toBe(true);
            expect(region.classList.contains('overscroll-y-none')).toBe(true);
            expect(region.classList.contains('[overflow-anchor:none]')).toBe(true);
            expect(region.parentElement.classList.contains('min-h-0')).toBe(true);
            expect(region.parentElement.classList.contains('flex-1')).toBe(true);
            expect(region.classList.contains('overflow-y-auto')).toBe(true);
            expect(region.classList.contains('overflow-x-hidden')).toBe(true);
            for (const header of region.querySelectorAll('thead th')) {
                expect(header.classList.contains('sticky')).toBe(true);
                expect(header.classList.contains('top-0')).toBe(true);
                expect(header.classList.contains('z-20') || header.classList.contains('z-30')).toBe(true);
            }
        };
        expect(document.querySelector('main').classList.contains('h-full')).toBe(true);
        expect(document.querySelector('main').classList.contains('overflow-hidden')).toBe(true);
        assertPinnedHeader();
        document.querySelectorAll('[role=tab]')[1].click();
        await nextTick();
        assertPinnedHeader();
        expect(document.querySelector('th[aria-sort]').getAttribute('aria-sort')).toBe('descending');
    });

    it('shades non-off-night columns regardless of today and reacts to new day classifications', async () => {
        state.schedule.days[0].is_today = true;
        state.schedule.days[1].is_today = false;
        mount();
        const headers = [...document.querySelectorAll('thead th')];
        const cells = [...document.querySelector('tbody tr').querySelectorAll('td')];
        expect(headers[1].classList.contains('bg-gray-50')).toBe(true);
        expect(headers[2].classList.contains('bg-gray-200')).toBe(true);
        expect(cells[0].classList.contains('bg-white')).toBe(true);
        expect(cells[1].classList.contains('bg-gray-100')).toBe(true);
        expect(document.querySelector('table').querySelector('.bg-indigo-50, .text-indigo-700')).toBeNull();
        state.schedule.days[0].is_today = false;
        state.schedule.days[1].is_today = true;
        await nextTick();
        expect(headers[1].classList.contains('bg-gray-50')).toBe(true);
        expect(headers[2].classList.contains('bg-gray-200')).toBe(true);
        state.schedule.days[1].is_off_night = true;
        await nextTick();
        expect(headers[2].classList.contains('bg-gray-50')).toBe(true);
        expect(headers[2].classList.contains('bg-gray-200')).toBe(false);
        expect(cells[1].classList.contains('bg-white')).toBe(true);
    });

    it('requests only prepared schedule props when changing to an uncached week', () => {
        mount();
        document.querySelector('[aria-label="Next week"]').click();
        expect(visit.mock.calls[0][2].only).toEqual(['schedule']);
    });

    it('reuses a loaded week immediately through client-side navigation without another request', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-11-18T14:00:00Z'));
        const push = vi.spyOn(inertia.router, 'push').mockImplementation(() => {});
        mount();
        document.querySelector('[aria-label="Next week"]').click();
        state.schedule = { ...state.schedule, week_start: '2026-11-23', is_current_week: false,
            previous_url: '/tools/schedule?week=2026-11-16', next_url: '/tools/schedule?week=2026-11-30' };
        await nextTick();
        document.querySelector('[aria-label="Previous week"]').click();
        expect(visit).toHaveBeenCalledTimes(1);
        expect(push).toHaveBeenCalledWith(expect.objectContaining({ preserveState: true, preserveScroll: true }));
        expect(push.mock.calls[0][0].props({ shell: { test: true } }).schedule.week_start).toBe('2026-11-16');
        expect(push.mock.calls[0][0].props({ shell: { test: true } }).shell.test).toBe(true);
        state.schedule.off_nights.built_at = 'new-build';
        document.querySelector('[aria-label="Previous week"]').click();
        expect(visit).toHaveBeenCalledTimes(2);
        vi.advanceTimersByTime(300001);
        document.querySelector('[aria-label="Previous week"]').click();
        expect(visit).toHaveBeenCalledTimes(3);
    });

    it('polls snapshot preparation without calculating in the browser and stops when prepared', async () => {
        vi.useFakeTimers();
        const reload = vi.spyOn(inertia.router, 'reload').mockImplementation(() => {});
        state.schedule.prepared = false;
        state.schedule.teams = [];
        mount();
        expect(document.querySelector('[role=status]').textContent).toContain('Preparing schedule');
        expect(document.querySelector('main').getAttribute('aria-busy')).toBe('true');
        expect(document.querySelector('main').textContent).not.toContain('No games available for this week.');
        await vi.advanceTimersByTimeAsync(2000);
        expect(reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['schedule'] }));
        state.schedule = { ...state.schedule, prepared: true };
        await nextTick();
        reload.mock.calls[0][0].onFinish();
        expect(vi.getTimerCount()).toBe(0);
        state.schedule = { ...state.schedule, prepared: false };
        await nextTick();
        app.unmount();
        app = null;
        reload.mock.calls[0][0].onFinish();
        expect(vi.getTimerCount()).toBe(0);
    });

});


describe('public game preview and recap', () => {
    let app;
    let state;
    const mount = (extra = {}, pageProps = {}, live = null) => {
        state = reactive({ game: {
            nhl_game_id: 2026020001, game_date: '2026-10-26', start_time_utc: '2026-10-26T23:00:00Z',
            mode: 'recap', status: 'Final', game_state: 'OFF', events: [], head_to_head: [], comparison: [],
            away: { team_abbrev: 'BOS', score: 0, sog: 22, boxscore: [] },
            home: { team_abbrev: 'TOR', score: 3, sog: 30, boxscore: [] }, ...extra,
        }, ...pageProps });
        app = createApp({ render: () => h(GameShow, state) });
        app.config.globalProperties.$headManager = { createProvider: () => ({ update: vi.fn(), disconnect: vi.fn() }) };
        if (live) {
            app.provide('nhlLiveGame', live.incoming);
            app.provide('nhlLiveConnected', live.connected);
        }
        app.mount('#game-show');
    };
    const settle = async () => { for (let i = 0; i < 12; i++) await Promise.resolve(); await nextTick(); };
    const selectPreview = async label => {
        [...document.querySelectorAll('[role=tab]')].find(tab => tab.textContent === label).click();
        await nextTick();
        await vi.advanceTimersByTimeAsync(400);
        await settle();
    };
    beforeEach(() => {
        document.body.innerHTML = '<div id="game-show"></div>';
        vi.useFakeTimers();
        vi.spyOn(inertia.router, 'reload').mockImplementation(() => {});
        vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    });
    afterEach(() => {
        app?.unmount();
        app = null;
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        document.body.innerHTML = '';
    });
    it('presents completed games as recaps and preserves zero scores', () => {
        mount();
        expect(document.querySelector('h1').textContent).toContain('Game recap');
        expect(document.querySelector('#summary')).not.toBeNull();
        expect(document.querySelector('header').textContent).toContain('0');
    });
    it('shows saved preview probabilities with one decimal', () => {
        mount({ mode: 'preview', prediction: { probabilities: { away: .454, home: .546 } } });
        expect(document.querySelector('header').textContent).toContain('45.4%');
        expect(document.querySelector('header').textContent).toContain('54.6%');
        expect(document.querySelector('#matchup')).not.toBeNull();
        expect(document.querySelector('#lineups')).toBeNull();
    });
    it('shows saved normalized totals and updates them with a revised prediction', async () => {
        mount({ mode: 'preview', prediction: { score: { away: 2.4, home: 3.1 }, total_goals: 5.5 } });
        expect(document.querySelector('header').textContent).toContain('Total goals 5.50');
        state.game.prediction.total_goals = 6.2;
        await nextTick();
        expect(document.querySelector('header').textContent).toContain('Total goals 6.20');
    });
    it('does not invent a total for older stored predictions', () => {
        mount({ mode: 'preview', prediction: { score: { away: 2.4, home: 3.1 } } });
        expect(document.querySelector('header').textContent).not.toContain('Total goals');
    });
    it('labels missing predictions without inventing percentages', () => {
        mount({ mode: 'preview', prediction: null });
        expect(document.querySelector('header').textContent).toContain('Prediction not yet available');
        expect(document.querySelector('header').textContent).not.toContain('50.0%');
    });
    it('links previous meetings to the existing game route', async () => {
        mount({ mode: 'preview', head_to_head: [{ id: 2025020001, date: '2025-10-01', away: 'BOS', home: 'TOR', away_score: 2, home_score: 3 }] });
        await selectPreview('Head-to-head');
        expect(document.querySelector('#meetings a').getAttribute('href')).toBe('/games/2025020001');
    });
    it('opens Matchup by default and keeps Factors behind its own tab', async () => {
        mount({ mode: 'preview' });
        expect([...document.querySelectorAll('[role=tab]')].map(tab => tab.textContent)).toEqual(['Matchup', 'Lineups', 'Head-to-head', 'Factors']);
        expect(document.querySelector('#preview-tab-matchup').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#factors')).toBeNull();
        await selectPreview('Factors');
        expect(document.querySelector('#matchup')).toBeNull();
        expect(document.querySelector('#factors')).not.toBeNull();
    });
    it('includes expected goals special teams and the head to head record in Matchup', () => {
        mount({ mode: 'preview', away: { team_abbrev: 'BOS', form: { gp: 5, wins: 3, losses: 1, otl: 1,
            l5_gp: 5, l5_wins: 3, l5_losses: 1, l5_otl: 1, h2h_gp: 2, h2h_wins: 1, h2h_losses: 1, h2h_otl: 0, gf_gp: 3.2, ga_gp: 2.4,
            xgf_gp: 3.1, xga_gp: 2.8, pp_pct: 25, pk_pct: 80, pp_opps_gp: 3.5, pp_opps_allowed_gp: 4.2 } } });
        const text = document.querySelector('#matchup').textContent;
        expect(text).toContain('Last 5 Games'); expect(text).toContain('Last 10 Games'); expect(text).toContain('3–1–1');
        expect(text).toContain('GF/GP'); expect(text).toContain('GA/GP'); expect(text).toContain('xGF/GP');
        expect(text).toContain('xGA/GP'); expect(text).toContain('25.00%'); expect(text).toContain('80.00%');
        expect(text).toContain('PP opportunities allowed/GP'); expect(text).toContain('4.20');
        expect(document.querySelectorAll('[data-matchup-comparison] tbody tr')[0].querySelectorAll('td')).toHaveLength(2);
        expect(text).toContain('PP opportunities/GP'); expect(text).toContain('3.50'); expect(text).toContain('1–1–0');
    });
    it('nests home and away scenario records beneath corresponding overall records', () => {
        mount({ mode: 'preview', away: { team_abbrev: 'TBL', form: { gp: 20, wins: 10, losses: 8, otl: 2,
            l10_gp: 10, l10_wins: 6, l10_losses: 3, l10_otl: 1, l5_gp: 5, l5_wins: 3, l5_losses: 2, l5_otl: 0,
            venue_records: { venue: 'away', season_to_date: { gp: 12, wins: 5, losses: 6, otl: 1 },
                last_10: { gp: 10, wins: 4, losses: 5, otl: 1 }, last_5: { gp: 5, wins: 1, losses: 3, otl: 1 } } } },
            home: { team_abbrev: 'BUF', form: { gp: 20, wins: 12, losses: 6, otl: 2,
                l10_gp: 10, l10_wins: 8, l10_losses: 1, l10_otl: 1, l5_gp: 5, l5_wins: 4, l5_losses: 1, l5_otl: 0,
                venue_records: { venue: 'home', season_to_date: { gp: 12, wins: 9, losses: 2, otl: 1 },
                    last_10: { gp: 10, wins: 7, losses: 2, otl: 1 }, last_5: { gp: 5, wins: 4, losses: 0, otl: 1 } } } } });
        const rows = [...document.querySelectorAll('[data-matchup-comparison] tbody tr')];
        const cells = label => [...rows.find(row => row.querySelector('th').textContent === label).querySelectorAll('td')];
        const values = label => cells(label).map(cell => cell.querySelector('[data-matchup-value]').textContent);
        const venueValues = label => cells(label).map(cell => cell.querySelector('[data-venue-record]').textContent);
        expect(values('Season record')).toEqual(['10–8–2', '12–6–2']);
        expect(values('Last 10 Games')).toEqual(['6–3–1', '8–1–1']);
        expect(values('Last 5 Games')).toEqual(['3–2–0', '4–1–0']);
        expect(venueValues('Season record')).toEqual(['Away 5–6–1', 'Home 9–2–1']);
        expect(venueValues('Last 10 Games')).toEqual(['Away 4–5–1', 'Home 7–2–1']);
        expect(venueValues('Last 5 Games')).toEqual(['Away 1–3–1', 'Home 4–0–1']);
        expect(rows.some(row => row.querySelector('th').textContent.startsWith('Home/Away'))).toBe(false);
        expect(cells('Head-to-head · Last 10')[0].querySelector('[data-venue-record]')).toBeNull();
        for (const label of document.querySelectorAll('[data-venue-record]')) {
            expect(label.classList.contains('text-[9px]')).toBe(true);
            expect(label.classList.contains('block')).toBe(true);
        }
        expect(document.querySelector('[data-matchup-comparison] thead').textContent).toContain('TBL');
        expect(document.querySelector('[data-matchup-comparison] thead').textContent).toContain('Away');
        expect(document.querySelector('[data-matchup-comparison] thead').textContent).toContain('Home');
    });
    it('shows unavailable venue records without inventing zero win loss records', () => {
        mount({ mode: 'preview', away: { team_abbrev: 'TBL', form: {} }, home: { team_abbrev: 'BUF', form: {
            venue_records: { venue: 'home', season_to_date: { gp: 0, wins: 0, losses: 0, otl: 0 },
                last_10: { gp: 0, wins: 0, losses: 0, otl: 0 }, last_5: { gp: 0, wins: 0, losses: 0, otl: 0 } } } } });
        const rows = [...document.querySelectorAll('[data-matchup-comparison] tbody tr')].filter(row => row.querySelector('[data-venue-record]'));
        expect(rows).toHaveLength(3);
        for (const row of rows) {
            expect([...row.querySelectorAll('[data-venue-record]')].map(label => label.textContent)).toEqual(['Away —', 'Home —']);
            expect(row.textContent).not.toContain('0–0–0');
        }
    });
    it('colors percentage increases green decreases red and zero changes neutral', () => {
        mount({ mode: 'preview', away: { team_abbrev: 'TBL', form: {
            scoring_trend: { norm_period: 'season_to_date', norm_games: 20,
                gf_gp: { value: 3.3, norm: 3, change_pct: 10 }, ga_gp: { value: 2.7, norm: 3, change_pct: -10 },
                xgf_gp: { value: 3, norm: 3, change_pct: 0 } } } } });
        const table = document.querySelector('[data-matchup-comparison]');
        const up = table.querySelector('[aria-label="Up 10.0% versus This season"]');
        const down = table.querySelector('[aria-label="Down 10.0% versus This season"]');
        const zero = table.querySelector('[aria-label="Unchanged 0.0% versus This season"]');
        expect(up.textContent).toBe('(↑10.0%)'); expect(up.classList.contains('text-emerald-400')).toBe(true);
        expect(down.textContent).toBe('(↓10.0%)'); expect(down.classList.contains('text-red-400')).toBe(true);
        expect(zero.textContent).toBe('(0.0%)'); expect(zero.classList.contains('text-[#91A8BA]')).toBe(true);
    });
    it('shows L5 scoring values and changes against each teams own norm period', () => {
        mount({ mode: 'preview', away: { team_abbrev: 'BOS', form: { gf_gp: 9.99,
            scoring_trend: { norm_period: 'season_to_date', norm_games: 18,
                gf_gp: { value: 4.2, norm: 3.5, change_pct: 20 }, ga_gp: { value: 2.4, norm: 3, change_pct: -20 },
                xgf_gp: { value: 3.2, norm: 3, change_pct: 6.6667 } } } },
            home: { team_abbrev: 'TOR', form: { scoring_trend: { norm_period: 'last_season', norm_games: 82,
                gf_gp: { value: 0, norm: 3, change_pct: -100 } } } } });
        const table = document.querySelector('[data-matchup-comparison]');
        expect(table.textContent).toContain('4.20'); expect(table.textContent).toContain('(↑20.0%)');
        expect(table.textContent).toContain('(↓20.0%)'); expect(table.textContent).toContain('(↓100.0%)');
        expect(table.textContent).toContain('This season · 18 GP'); expect(table.textContent).toContain('Last season · 82 GP');
        expect(table.textContent).not.toContain('9.99'); expect(table.textContent).not.toContain('Infinity');
    });

    it('shows saved recent form and PP drivers in Matchup without exposing equations', () => {
        mount({ mode: 'preview', prediction_drivers: { revision_id: 42, teams: {
            away: { abbrev: 'BOS', l5_wins: 3, l5_games: 5, ev_form_change_pct: 20, ev_goals_before_form: 2.48,
                ev_goals: 2.98, pp_offense_l20: .7, pp_allowed_l5: .6, pp_source: 'TOR goals allowed · Last 5',
                pp_goals: 1.08, sog: 35.2, total_goals: 4.06, schedule_applied: false },
            home: { abbrev: 'TOR', l5_wins: 1, l5_games: 5, ev_form_change_pct: -20, schedule_applied: false },
        } } });
        const text = document.querySelector('[data-prediction-drivers]').textContent;
        expect(text).toContain('Prediction #42'); expect(text).toContain('+20.0%'); expect(text).toContain('-20.0%');
        expect(text).toContain('TOR goals allowed · Last 5'); expect(text).toContain('1.08');
        expect(text).toContain('Projected EV goals'); expect(text).toContain('2.98');
        expect(text).not.toContain('train_rate_weight'); expect(text).not.toContain('B2B');
    });

    it('does not invent prediction drivers when no saved explanation exists', () => {
        mount({ mode: 'preview' });
        expect(document.querySelector('[data-prediction-drivers]')).toBeNull();
    });

    it('supports keyboard navigation between preview tabs without page navigation', async () => {
        mount({ mode: 'preview' });
        document.querySelector('[role=tablist]').dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true }));
        await nextTick(); await vi.advanceTimersByTimeAsync(400); await settle();
        expect(document.querySelector('#preview-tab-factors').getAttribute('aria-selected')).toBe('true');
        expect(document.activeElement.id).toBe('preview-tab-factors');
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('shows imported scoring names assists and period', () => {
        mount({ events: [{ id: 1, period: 2, time: '04:12', scorer: 'Scorer', assists: ['Helper'], away_score: 0, home_score: 1 }] });
        expect(document.querySelector('#goals').textContent).toContain('Scorer');
        expect(document.querySelector('#goals').textContent).toContain('Helper');
        expect(document.querySelector('#goals').textContent).toContain('P2');
    });
    it('keeps missing boxscores explicit', () => {
        mount();
        expect(document.querySelector('#boxscore').textContent).toContain('Boxscore details have not been imported yet.');
    });
    it('renders the live clock and period', () => {
        mount({ mode: 'live', game_state: 'LIVE', time_remaining: '12:34', period_number: 2, period_type: 'REG' });
        expect(document.querySelector('header').textContent).toContain('12:34 | 2nd');
    });
    it('does not poll Inertia for live game updates', async () => {
        mount({ mode: 'live', game_state: 'LIVE' });
        await vi.advanceTimersByTimeAsync(60000);
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('keeps preview content visible without recurring page reloads', async () => {
        mount({ mode: 'preview', game_state: 'FUT' });
        const panel = document.querySelector('#matchup');
        await vi.advanceTimersByTimeAsync(600000);
        expect(inertia.router.reload).not.toHaveBeenCalled();
        expect(document.querySelector('#matchup')).toBe(panel);
    });
    it('never polls a completed recap', async () => {
        mount();
        await vi.advanceTimersByTimeAsync(120000);
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('skips live refreshes while the document is hidden', async () => {
        vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden');
        mount({ mode: 'live', game_state: 'LIVE' });
        await vi.advanceTimersByTimeAsync(15000);
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('does not leave page reload timers after live detail unmounts', async () => {
        mount({ mode: 'live', game_state: 'LIVE' });
        app.unmount();
        app = null;
        await vi.advanceTimersByTimeAsync(60000);
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('shows an unavailable live state without exposing the stored teams', () => {
        mount({ mode: 'live', live_data_unavailable: true });
        expect(document.querySelector('[role="status"]').textContent).toBeTruthy();
        expect(document.querySelector('header')).toBeNull();
    });
    it('renders the overview while every deferred request is still pending', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
        mount({}, { detailsUrl: '/games/2026020001/details' });
        await settle();
        expect(document.querySelector('header').textContent).toContain('BOS');
        expect(document.querySelector('header').textContent).toContain('TOR');
        expect(document.querySelector('#summary [role="status"]').textContent).toContain('Loading');
        expect(fetch).toHaveBeenCalledTimes(4);
    });
    it('requests each deferred section independently', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
        mount({ mode: 'preview' }, { detailsUrl: '/games/2026020001/details' });
        await settle();
        expect(fetch.mock.calls.map(([url]) => url.searchParams.get('section'))).toEqual(['matchup']);
        await selectPreview('Lineups');
        expect(fetch.mock.calls.at(-1)[0].searchParams.get('section')).toBe('lineups');
    });
    it('retains visible basic Matchup statistics while expected rates finish preparing', async () => {
        let finish;
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce({ ok: true, status: 200,
            json: async () => ({ mode: 'preview', section: 'matchup', nhl_game_id: 2026020001,
                data: { matchup_expected_pending: true, away: { form: { gf_gp: 3.2 } }, home: { form: {} } } }) })
            .mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })));
        mount({ mode: 'preview' }, { detailsUrl: '/games/2026020001/details' });
        await settle();
        const panel = document.querySelector('#matchup');
        expect(panel.textContent).toContain('3.20');
        await vi.advanceTimersByTimeAsync(2000);
        expect(document.querySelector('#matchup')).toBe(panel);
        finish({ ok: true, status: 200, json: async () => ({ mode: 'preview', section: 'matchup', nhl_game_id: 2026020001,
            data: { matchup_expected_pending: false, away: { form: { gf_gp: 3.2, xgf_gp: 3.1 } }, home: { form: {} } } }) });
        await settle();
        expect(document.querySelector('#matchup')).toBe(panel);
        expect(panel.textContent).toContain('3.10');
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('pins deferred Matchup and Factors to the displayed prediction revision', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
        mount({ mode: 'preview', prediction: { revision_id: 42 } }, { detailsUrl: '/games/2026020001/details' });
        await settle();
        await selectPreview('Factors');
        const matchup = fetch.mock.calls.find(([url]) => url.searchParams.get('section') === 'factors')[0];
        expect(matchup.searchParams.get('prediction_revision_id')).toBe('42');
        expect(fetch.mock.calls.find(([url]) => url.searchParams.get('section') === 'matchup')[0].searchParams.get('prediction_revision_id')).toBe('42');
        await selectPreview('Lineups');
        expect(fetch.mock.calls.find(([url]) => url.searchParams.get('section') === 'lineups')[0].searchParams.get('prediction_revision_id')).toBe('42');
    });
    it('shows frozen production rates before advanced SAT comparisons', async () => {
        mount({ mode: 'preview', preview_analysis: { teams: { away: { abbrev: 'BOS', contributors: [
            { id: 1, name: 'Saved Forward', goals: .6, recent_stats: { g_per_game: .4, a_per_game: .7, pts_per_game: 1.1, sog_per_game: 3.2, pp_seconds_per_game: 205 } },
        ] } } } });
        await selectPreview('Factors');
        const row = document.querySelector('[data-player-production]').textContent;
        expect(row).toContain('G/GP0.40'); expect(row).toContain('A/GP0.70');
        expect(row).toContain('SOG/GP3.20'); expect(row).toContain('3:25');
        expect(document.querySelector('[aria-controls="factor-details-1"]').getAttribute('aria-expanded')).toBe('false');
    });
    it('shows prepared full-lineup trends independently of forecast contributors', async () => {
        mount({ mode: 'preview', preview_analysis: { teams: {} }, player_context: {
            prepared_at: '2026-10-26T11:00:00Z', milestone_status: 'assessed', milestones: [], windows: { last_10: {
                initial: [{ player_id: 2, name: 'Lineup Goalie', side: 'away', team: 'BOS', metric: 'goalie_save_pct', label: 'SV%',
                    unit: 'percent_0_100', value: 90, baseline_value: 92, delta: -2, sample: { games: 7 }, baseline: {}, cutoff_at: '2026-10-26T10:00:00Z' }], groups: {},
            } },
        } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-game-trending]').textContent).toContain('Lineup Goalie');
        expect(document.querySelector('[data-game-trending]').textContent).toContain('-2.00 pp');
        expect(document.querySelector('[data-game-milestones]')).toBeNull();
    });
    it('shows saved contributions and historical comparisons only in Factors', async () => {
        mount({ mode: 'preview', preview_analysis: { revision_id: 42, predicted_at: '2026-10-26 12:00:00',
            context_at: '2026-10-26 10:00:00', baseline_label: 'Last 3 Seasons', teams: { away: { abbrev: 'BOS', goals: 3, ev_goals: 2, pp_goals: 1, sog: 30,
                contributors: [{ id: 1, name: 'Example Forward', goals: .6, ev_goals: .4, pp_goals: .2, share_pct: 20,
                    points_per_game: 1.6, comparisons: [{ metric: 'EV SAT/60', recent: 24.6, delta_pct: 11.3,
                        baseline_label: 'Last 3 Seasons', recent_label: 'Last 10 Games', is_percentage: false }] }] } }, insights: [
                { team: 'BOS', name: 'Example Forward', metric: 'SOG/GP', value: 4, baseline: 2, games: 5,
                    baseline_games: 82, delta_pct: 100, direction: 'higher', period: 'Last 5 vs TOR', baseline_label: 'Last 3 Seasons', is_percentage: false },
            ] } });
        expect(document.querySelector('[data-prediction-explanation]')).toBeNull();
        await selectPreview('Factors');
        const why = document.querySelector('[data-prediction-explanation]').textContent;
        expect(why).toContain('Why this pick'); expect(why).toContain('0.60 projected G');
        expect(why).toContain('1.60 PTS/GP'); expect(why).toContain('last 3 seasons');
        expect(why).toContain('Last 10 Games'); expect(why).not.toContain('22.10'); expect(why).toContain('24.60');
        expect(why).toContain('(↑11.3%)');
        expect(document.querySelector('[data-player-factor] .text-emerald-400')).not.toBeNull();
        expect(why).not.toContain('Train'); expect(why).not.toContain('50%'); expect(why).not.toContain('League Train');
        const facts = document.querySelector('[data-matchup-insights]').textContent;
        expect(facts).toContain('Last 5 vs TOR'); expect(facts).toContain('4.00'); expect(facts).toContain('2.00');
        expect(facts).toContain('5 GP vs 82 GP'); expect(facts).toContain('do not necessarily influence');
    });
    it('shows red decreases and unavailable changes without inventing Train percentages', async () => {
        mount({ mode: 'preview', preview_analysis: { teams: { away: { abbrev: 'BOS', goals: 3,
            contributors: [{ id: 1, name: 'Forward', goals: .5, comparisons: [
                { metric: 'EV SAT/GP', recent: 3, delta_pct: -25, baseline_label: 'Last 3 Seasons' },
                { metric: 'PP G/GP', recent: 0, delta_pct: null, baseline_label: 'Last 3 Seasons' },
            ] }] } }, insights: [] } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-player-factors]').textContent).toContain('(↓25.0%)');
        expect(document.querySelector('[data-player-factors]').textContent).toContain('PP G/GP');
        expect(document.querySelector('[data-player-factors]').textContent).not.toContain('PP PTS/GP');
        expect(document.querySelector('[data-player-factor] .text-red-400')).not.toBeNull();
        expect(document.querySelector('[data-player-factors]').textContent).not.toContain('Infinity');
        expect(document.querySelectorAll('[data-player-factor] [aria-label]')).toHaveLength(1);
    });
    it('shows honest missing historical comparison states', async () => {
        mount({ mode: 'preview', preview_analysis: { teams: { away: { abbrev: 'BOS', goals: 3,
            contributors: [{ id: 1, name: 'Forward', goals: .5, comparisons: [] }] } }, insights: [] } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-prediction-explanation]').textContent).toContain('Historical comparisons unavailable');
        expect(document.querySelector('[data-matchup-insights]').textContent).toContain('Historical matchup insights are unavailable');
    });
    it('keeps pregame explanations and the selected tab after the game becomes live', async () => {
        mount({ mode: 'preview', preview_analysis: { teams: {}, insights: [] } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-prediction-explanation]')).not.toBeNull();
        state.game = { ...state.game, mode: 'live', game_state: 'LIVE' };
        await nextTick(); await vi.advanceTimersByTimeAsync(400); await settle();
        expect(document.querySelector('[data-prediction-explanation]')).not.toBeNull();
        expect(document.querySelector('[data-matchup-insights]')).not.toBeNull();
        expect(document.querySelector('#preview-tab-factors').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#tab-summary')).not.toBeNull();
    });
    it('keeps all pregame tabs available when a final game is opened', async () => {
        mount();
        expect([...document.querySelectorAll('[role=tab]')].map(tab => tab.textContent)).toEqual([
            'Matchup', 'Lineups', 'Head-to-head', 'Factors', 'Summary', 'Boxscore', 'Play-by-play', 'Game map', 'Game flow',
        ]);
        await selectPreview('Factors');
        expect(document.querySelector('#factors')).not.toBeNull();
    });
    it('retains the selected pregame tab when live becomes final', async () => {
        mount({ mode: 'live', game_state: 'LIVE', preview_analysis: { teams: {}, insights: [] } });
        await selectPreview('Factors');
        state.game = { ...state.game, mode: 'recap', game_state: 'OFF' };
        await nextTick(); await settle();
        expect(document.querySelector('#preview-tab-factors').getAttribute('aria-selected')).toBe('true');
    });
    it('keeps pregame navigation available when live provider details are unavailable', async () => {
        mount({ mode: 'live', live_data_unavailable: true });
        await selectPreview('Factors');
        expect(document.querySelector('#factors')).not.toBeNull();
        expect(document.querySelector('header')).toBeNull();
    });
    it('shows the snapshot capture time separately from current live state', async () => {
        mount({ mode: 'live', pregame: { away: {}, home: {}, pregame_snapshot: { available: true, frozen: true, captured_at: '2026-10-26T20:00:00Z' }, preview_analysis: { teams: {}, insights: [] } } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-pregame-snapshot]').textContent).toContain('Saved pregame view');
    });
    it('reports a missing historical snapshot without hiding the pregame tab', async () => {
        mount({ pregame: { away: {}, home: {}, pregame_snapshot: { available: false, frozen: true, message: 'No matching pregame snapshot was saved before puck drop.' } } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-pregame-snapshot]').textContent).toContain('No matching pregame snapshot');
    });
    it('labels existing saved pregame records separately from a combined page snapshot', async () => {
        mount({ pregame: { away: {}, home: {}, pregame_snapshot: { available: true, frozen: true, source: 'saved_pregame_records', captured_at: '2026-10-26T20:00:00Z' }, preview_analysis: { teams: {}, insights: [] } } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-pregame-snapshot]').textContent).toContain('Saved pregame records');
        expect(document.querySelector('[data-pregame-snapshot]').textContent).not.toContain('Saved pregame view');
    });
    it('does not call missing saved insight context a lack of qualifying differences', async () => {
        mount({ pregame: { away: {}, home: {}, preview_analysis: { teams: {}, insights: [], context_at: null } } });
        await selectPreview('Factors');
        expect(document.querySelector('[data-matchup-insights]').textContent).toContain('Historical matchup insights are unavailable');
        expect(document.querySelector('[data-matchup-insights]').textContent).not.toContain('No qualifying differences');
    });
    it('does not display absent historical injuries as no current injuries', async () => {
        mount({ pregame: { away: { injuries_available: false, injuries: [] }, home: { injuries_available: false, injuries: [] } } });
        await selectPreview('Lineups');
        expect(document.querySelector('[aria-label="Injured players"]').textContent).toContain('Historical injury details were not saved');
        expect(document.querySelector('[aria-label="Injured players"]').textContent).not.toContain('No current injuries');
    });
    it('shows a local error without removing the overview or successful sections', async () => {
        vi.stubGlobal('fetch', vi.fn(async url => ({ ok: url.searchParams.get('section') !== 'goals', status: 200,
            json: async () => ({ nhl_game_id: 2026020001, mode: 'recap', section: url.searchParams.get('section'), data: { comparison: [], away: { boxscore: [] }, home: { boxscore: [] } } }) })));
        mount({}, { detailsUrl: '/games/2026020001/details' });
        await settle();
        expect(document.querySelector('header').textContent).toContain('TOR');
        expect(document.querySelector('#goals [role="alert"]')).not.toBeNull();
        expect(document.querySelector('#boxscore table')).toBeNull();
        expect(document.querySelector('#summary [aria-busy="true"]')).toBeNull();
    });
    it('retries only the failed section', async () => {
        let failed = true;
        vi.stubGlobal('fetch', vi.fn(async url => ({ ok: !(failed && url.searchParams.get('section') === 'goals'), status: 200,
            json: async () => ({ nhl_game_id: 2026020001, mode: 'recap', section: url.searchParams.get('section'), data: { events: [] } }) })));
        mount({}, { detailsUrl: '/games/2026020001/details' }); await settle();
        failed = false;
        document.querySelector('[aria-label="Retry Scoring summary"]').click(); await settle();
        expect(fetch).toHaveBeenCalledTimes(5);
        expect(document.querySelector('#goals [role="alert"]')).toBeNull();
    });
    it('keeps preparation placeholders visible while the background worker builds details', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, status: 202 })));
        mount({}, { detailsUrl: '/games/2026020001/details' }); await settle();
        expect(fetch).toHaveBeenCalledTimes(4);
        await vi.advanceTimersByTimeAsync(2000); await settle();
        expect(fetch).toHaveBeenCalledTimes(8);
        expect(document.querySelector('header')).not.toBeNull();
    });
    it('aborts all deferred requests when navigating away', async () => {
        vi.stubGlobal('fetch', vi.fn(() => new Promise(() => {})));
        mount({}, { detailsUrl: '/games/2026020001/details' }); await settle();
        const signals = fetch.mock.calls.map(([, options]) => options.signal);
        app.unmount(); app = null;
        expect(signals.every(signal => signal.aborted)).toBe(true);
    });
    it('prevents deferred player panels from overwriting scores clock or identity', () => {
        const core = { nhl_game_id: 123, mode: 'live', game_state: 'LIVE', time_remaining: '12:34',
            home: { team_abbrev: 'TOR', score: 3 }, away: { team_abbrev: 'BOS', score: 1 } };
        const merged = applyGamePanel(core, 'lineups', { mode: 'preview', time_remaining: '00:00',
            home: { team_abbrev: 'CHI', score: 99, predictions: [{ player_name: 'Player' }] } });
        expect(merged.mode).toBe('live'); expect(merged.time_remaining).toBe('12:34');
        expect(merged.home.team_abbrev).toBe('TOR'); expect(merged.home.score).toBe(3);
        expect(merged.home.predictions).toHaveLength(1);
    });
    it('keeps matchup fields separate from unrelated player and scoring sections', () => {
        const merged = applyGamePanel({ home: {}, away: {} }, 'matchup', { home: { form: { gp: 10 }, predictions: [1] }, events: [1], prediction_drivers: { revision_id: 42 } });
        expect(merged.prediction_drivers).toEqual({ revision_id: 42 });
        expect(applyGamePanel({ home: {}, away: {} }, 'lineups', { prediction_drivers: { revision_id: 42 } }).prediction_drivers).toBeUndefined();
        expect(merged.home.form.gp).toBe(10); expect(merged.home.predictions).toBeUndefined(); expect(merged.events).toBeUndefined();
    });
    it('merges curated analysis only through Factors without changing public odds', () => {
        const game = { home: {}, away: {}, prediction: { revision_id: 42, score: { home: 3, away: 2 } } };
        const facts = { revision_id: 42, teams: {}, insights: [] };
        const merged = applyGamePanel(game, 'factors', { preview_analysis: facts, prediction: { score: { home: 99 } } });
        expect(merged.preview_analysis).toEqual(facts); expect(merged.prediction).toEqual(game.prediction);
        expect(applyGamePanel(game, 'lineups', { preview_analysis: facts }).preview_analysis).toBeUndefined();
    });

    it('switches accessible live tabs without navigating or changing the selected game', async () => {
        mount({ mode: 'live', game_state: 'LIVE' });
        const tabs = document.querySelectorAll('[role=tab]');
        expect(tabs[0].getAttribute('aria-selected')).toBe('true');
        tabs[1].click(); await nextTick();
        expect(tabs[1].getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#panel-summary').style.display).toBe('none');
        expect(document.querySelector('#panel-boxscore').style.display).not.toBe('none');
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('supports keyboard navigation between live tabs', async () => {
        mount();
        document.querySelector('[role=tab]').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
        await nextTick(); await nextTick();
        expect(document.querySelector('#tab-boxscore').getAttribute('aria-selected')).toBe('true');
        expect(document.activeElement.id).toBe('tab-boxscore');
    });
    it('filters shot locations by period and team without fetching new data', async () => {
        mount({ plays_available: true, shots: [
            { id: 1, type: 'shot-on-goal', label: 'Shot on goal', player: 'Away shot', side: 'away', period: 1, x: 0, y: 0 },
            { id: 2, type: 'goal', label: 'Goal', player: 'Home goal', side: 'home', period: 2, x: 75, y: -10 },
        ] });
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(2);
        const period = document.querySelector('[aria-label="Shot map period"]');
        period.value = '2'; period.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(1);
        const team = document.querySelector('[aria-label="Shot map team"]');
        team.value = 'away'; team.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(0);
        expect(document.body.textContent).toContain('No recorded shots match these filters.');
    });
    it('shows selected shot details for zero rink coordinates using keyboard input', async () => {
        mount({ plays_available: true, shots: [{ id: 1, type: 'goal', label: 'Goal', player: 'Scorer', side: 'away', period: 1, time: '01:00', x: 0, y: 0 }] });
        const marker = document.querySelector('svg g[role=button]');
        expect(marker.querySelector('circle').getAttribute('cx')).toBe('100');
        marker.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })); await nextTick();
        expect(document.querySelector('[aria-live=polite]').textContent).toContain('Scorer');
    });
    it('filters the live event timeline by event type', async () => {
        mount({ plays_available: true, plays: [
            { id: 1, type: 'goal', label: 'Goal', player: 'Goal scorer', period: 1 },
            { id: 2, type: 'penalty', label: 'Penalty', player: 'Penalty taker', period: 1, duration: 2 },
        ] });
        document.querySelector('#tab-play_by_play').click(); await nextTick();
        const filter = document.querySelector('[aria-label="Play-by-play event type"]');
        filter.value = 'penalty'; filter.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
        expect(document.querySelectorAll('#play_by_play li')).toHaveLength(1);
        expect(document.querySelector('#play_by_play').textContent).toContain('Penalty taker');
        expect(document.querySelector('#play_by_play').textContent).not.toContain('Goal scorer');
    });
    it('keeps live shot filters as newer scores and markers arrive', async () => {
        mount({ mode: 'live', game_state: 'LIVE', plays_available: true, shots: [{ id: 1, side: 'away', type: 'goal', period: 1, x: 20, y: 10 }] });
        const filter = document.querySelector('[aria-label="Shot map team"]');
        filter.value = 'away'; filter.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
        state.game.away.score = 2;
        state.game.shots.push({ id: 2, side: 'home', type: 'goal', period: 1, x: 20, y: 10 });
        await nextTick();
        expect(filter.value).toBe('away');
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(1);
    });
    it('accepts navigation from a live game to a different upcoming game', async () => {
        mount({ mode: 'live', game_state: 'LIVE' });
        state.game = { ...state.game, nhl_game_id: 2026020002, mode: 'preview', game_state: 'FUT' };
        await nextTick();
        expect(document.querySelector('h1').textContent).toBe('Game preview');
        expect(document.querySelector('[role=tablist]')).toBeNull();
    });
    it('clears the previous games shot locations when navigating to another live game', async () => {
        mount({ mode: 'live', game_state: 'LIVE', shots: [{ id: 1, side: 'away', type: 'goal', period: 1, x: 20, y: 10 }] });
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(1);
        state.game = { nhl_game_id: 2026020002, mode: 'live', game_state: 'LIVE', away: { team_abbrev: 'CBJ' }, home: { team_abbrev: 'PHI' } };
        await nextTick();
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(0);
        expect(document.querySelector('header').textContent).toContain('CBJ');
    });
    it('limits deferred timeline fields to the timeline without replacing the authoritative score', () => {
        const original = { away: { score: 2 }, home: { score: 1 }, time_remaining: '01:00', mode: 'live' };
        const merged = applyGamePanel(original, 'play_by_play', { plays: [{ id: 1 }], shots: [], plays_available: true,
            away: { score: 99 }, time_remaining: '00:00', mode: 'recap' });
        expect(merged.plays).toHaveLength(1); expect(merged.away.score).toBe(2);
        expect(merged.time_remaining).toBe('01:00'); expect(merged.mode).toBe('live');
    });

    it('opens the dedicated shot map using the existing markers and retained filters', async () => {
        mount({ plays_available: true, shots: [{ id: 1, type: 'goal', side: 'away', period: 1, x: 20, y: 10 }] });
        const filter = document.querySelector('[aria-label="Shot map team"]');
        filter.value = 'away'; filter.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('#tab-shot_map').click(); await nextTick();
        expect(document.querySelector('#panel-summary').getAttribute('aria-labelledby')).toBe('tab-shot_map');
        expect(document.querySelector('#panel-summary').style.display).not.toBe('none');
        expect(document.querySelectorAll('svg g[role=button]')).toHaveLength(1);
        expect(filter.value).toBe('away');
        expect(inertia.router.reload).not.toHaveBeenCalled();
    });
    it('opens all plays from the summary recent plays card', async () => {
        mount({ plays_available: true, plays: [{ id: 1, type: 'hit', label: 'Hit', player: 'Hitter', period: 1, time: '01:00' }] });
        expect(document.querySelector('[aria-label="Recent plays"]').textContent).toContain('Hitter');
        document.querySelector('[aria-label="Recent plays"] button').click(); await nextTick();
        expect(document.querySelector('#tab-play_by_play').getAttribute('aria-selected')).toBe('true');
        expect(document.querySelector('#panel-play_by_play').style.display).not.toBe('none');
    });
    it('limits recent plays to four newest meaningful events', () => {
        mount({ plays: Array.from({ length: 6 }, (_, i) => ({ id: i, type: i === 5 ? 'stoppage' : 'hit', label: 'Hit', player: `Player ${i}`, period: 1 })) });
        const rows = document.querySelectorAll('[aria-label="Recent plays"] li');
        expect(rows).toHaveLength(4);
        expect(rows[0].textContent).toContain('Player 4');
        expect(rows[3].textContent).toContain('Player 1');
    });
    it('shows individual goalie saves shots against and save rate without treating zero shots as a rate', () => {
        mount({ away: { team_abbrev: 'BOS', boxscore: [{ id: 1, name: 'Starter', position: 'G', toi: '20:00', saves: 19, goals_against: 1 }] },
            home: { team_abbrev: 'TOR', boxscore: [{ id: 2, name: 'Relief', position: 'G', toi: '00:30', saves: 0, shots_against: 0, goals_against: 0 }] } });
        const card = document.querySelector('[aria-label="Game goalies"]');
        expect(card.textContent).toContain('19'); expect(card.textContent).toContain('20');
        expect(card.textContent).toContain('.950'); expect(card.textContent).toContain('Relief');
        expect(card.textContent).toContain('—'); expect(card.textContent).not.toContain('NaN');
    });
    it('builds game flow from all timed attempts including unlocated events but excluding shootouts', async () => {
        mount({ plays_available: true, shots: [], plays: [
            { id: 1, type: 'blocked-shot', side: 'away', period: 1, time: '01:00' },
            { id: 2, type: 'missed-shot', side: 'away', period: 2, time: '01:00' },
            { id: 3, type: 'goal', side: 'home', period: 5, period_type: 'SO', time: '00:00' },
        ] });
        document.querySelector('#tab-game_flow').click(); await nextTick();
        const panel = document.querySelector('#panel-game_flow');
        expect(panel.style.display).not.toBe('none');
        expect(panel.textContent).toContain('BOS 2'); expect(panel.textContent).toContain('TOR 0');
        expect(panel.querySelectorAll('polyline')).toHaveLength(2);
        expect(panel.querySelector('polyline').getAttribute('points')).not.toContain('NaN');
    });
    it('shows unavailable game flow instead of invented zeros when play evidence is missing', async () => {
        mount({ plays_available: false });
        document.querySelector('#tab-game_flow').click(); await nextTick();
        expect(document.querySelector('#panel-game_flow').textContent).toContain('temporarily unavailable');
        expect(document.querySelector('#panel-game_flow polyline')).toBeNull();
    });
    it('displays the live clock separately from the period and handles intermission', async () => {
        mount({ mode: 'live', game_state: 'LIVE', period_number: 2, time_remaining: '00:35' });
        const header = document.querySelector('header');
        expect(header.textContent).toContain('2nd period'); expect(header.textContent).toContain('00:35');
        state.game.in_intermission = true; await nextTick();
        expect(header.textContent).toContain('2nd Int.');
    });

    it('reuses the reserved footer detail slot when selecting and clearing a shot', async () => {
        mount({ plays_available: true, shots: [{ id: 1, type: 'goal', label: 'Goal', player: 'A long player name', side: 'away', period: 1, x: 0, y: 0, time: '01:00' }] });
        const footer = document.querySelector('[aria-label="Shot map footer"]');
        const details = footer.querySelector('[aria-live=polite]');
        expect(details.textContent).toContain('Select a shot');
        expect(footer.children).toHaveLength(3);
        document.querySelector('svg g[role=button]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        await nextTick();
        expect(footer.querySelector('[aria-live=polite]')).toBe(details);
        expect(details.textContent).toContain('A long player name');
        expect(details.title).toContain('P1 01:00');
        const filter = document.querySelector('[aria-label="Shot map team"]');
        filter.value = 'home'; filter.dispatchEvent(new Event('change', { bubbles: true })); await nextTick();
        expect(footer.querySelector('[aria-live=polite]')).toBe(details);
        expect(details.textContent).toContain('Select a shot');
        expect(footer.children).toHaveLength(3);
    });
    it('recovers the live game silently while keeping its content and layout mounted', async () => {
        const live = { incoming: ref(null), connected: ref(true) };
        vi.setSystemTime(new Date('2026-10-27T23:00:00Z'));
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({ snapshots: [] }) }));
        mount({ mode: 'live', game_state: 'LIVE' }, {}, live);
        await settle();
        const main = document.querySelector('main');
        const header = document.querySelector('header');
        const before = main.outerHTML;
        live.connected.value = false; await settle();
        expect(main.outerHTML).toBe(before);
        fetch.mockRejectedValueOnce(new Error('Network unavailable'));
        await vi.advanceTimersByTimeAsync(25000); await settle();
        expect(main.outerHTML).toBe(before);
        expect(document.querySelector('header')).toBe(header);
        expect(fetch.mock.calls.length).toBeGreaterThan(1);
        expect(main.textContent).not.toMatch(/Reconnecting|Live updates delayed|Live updates unavailable/);
        live.connected.value = true;
        live.incoming.value = { sequence: 1, observed_at: '2026-10-27T23:00:25Z', changed: false,
            game: { nhl_game_id: 2026020001, mode: 'live', game_state: 'LIVE', away: { score: 1 }, home: { score: 3 } } };
        await settle();
        expect(document.querySelector('header')).toBe(header);
        expect(main.textContent).not.toContain('Reconnecting');
    });

});


describe('public player opportunity trends', () => {
    let app;
    let state;
    const settle = async () => { for (let i = 0; i < 8; i++) await Promise.resolve(); await nextTick(); };
    const sample = { games: 4, toi_seconds: 2400 };
    const comparison = (metric, unit, recent, baseline) => ({ window: 'last_10', metric, unit, recent, baseline,
        percentage_point_change: unit === 'percent' ? 10 : null, percentage_change: 50,
        sample, historical_sample: sample, season_sample: sample });
    const mount = (extra = {}) => {
        state = reactive({ playerId: 601, window: 'last_10', trends: { available: true, cutoff_at: '2026-10-27T10:00:00Z',
            baseline: { quarter: 2, historical_weight: .5, season_weight: .5, season_through_gp: 21 },
            comparisons: [comparison('EV_share_pct', 'percent', 40, 30), comparison('PP_toi_per_game', 'seconds_per_game', 120, 80), comparison('EV_sog_per_60', 'shots_on_goal_per_60', 9, 6)],
            findings: {}, deployment: {}, ...extra } });
        app = createApp({ render: () => h(PlayerOpportunityTrends, state) });
        app.mount('#opportunity-test');
    };
    const expand = async () => { document.querySelector('#opportunity-test button').click(); await settle(); };
    beforeEach(() => {
        vi.useFakeTimers(); vi.setSystemTime(new Date('2026-10-27T12:00:00Z'));
        vi.stubGlobal('fetch', vi.fn()); document.body.innerHTML = '<div id="opportunity-test"></div>';
    });
    afterEach(() => { app?.unmount(); app = null; vi.useRealTimers(); vi.unstubAllGlobals(); document.body.innerHTML = ''; });
    it('shows exactly three compact summary metrics', () => { mount(); expect(document.querySelectorAll('[data-trend-summary]')).toHaveLength(3); });
    it('shows baseline and recent EV shares distinctly', () => { mount(); expect(document.querySelector('[data-trend-summary]').textContent).toContain('30.0% → 40.0%'); });
    it('formats PP time as a clock per appearance', () => { mount(); expect(document.querySelectorAll('[data-trend-summary]')[1].textContent).toContain('1:20 → 2:00'); });
    it('formats SOG per sixty without a percentage suffix on the rate', () => { mount(); expect(document.querySelectorAll('[data-trend-summary]')[2].textContent).toContain('6.0 → 9.0'); });
    it('uses percentage points for share changes', () => { mount(); expect(document.querySelector('[data-trend-summary]').textContent).toContain('10.0 pp'); });
    it('defaults to the last ten team games', async () => { mount(); await expand(); expect(document.body.textContent).toContain('last 10 team games'); });
    it('starts the details collapsed and inert', () => { mount(); expect(document.querySelector('button').getAttribute('aria-expanded')).toBe('false'); expect(document.querySelector('#opportunity-601').getAttribute('aria-hidden')).toBe('true'); });
    it('opens details with an accessible named control', async () => { mount(); await expand(); expect(document.querySelector('button').getAttribute('aria-controls')).toBe('opportunity-601'); expect(document.querySelector('button').getAttribute('aria-expanded')).toBe('true'); });
    it('can collapse the detail region again', async () => { mount(); await expand(); await expand(); expect(document.querySelector('#opportunity-601').getAttribute('aria-hidden')).toBe('true'); });
    it('preserves reduced-motion behavior on disclosure transitions', () => { mount(); expect(document.querySelector('#opportunity-601').className).toContain('motion-reduce:transition-none'); });
    it('explains the blended quarter baseline', async () => { mount(); await expand(); expect(document.body.textContent).toContain('half previous three seasons, half the first 21 team games'); });
    it('explains the first quarter historical baseline', async () => { mount({ baseline: { quarter: 1, historical_weight: 1 } }); await expand(); expect(document.body.textContent).toContain('Baseline: previous three seasons'); });
    it('explains the later season baseline without calling it career', async () => { mount({ baseline: { quarter: 3, historical_weight: 0, season_weight: 1, season_through_gp: 42 } }); await expand(); expect(document.body.textContent).toContain('first 42 team games'); });
    it('shows actual appearance samples instead of the team window count', async () => { mount(); await expand(); expect(document.body.textContent).toContain('Recent: 4 appearances'); });
    it('keeps known zero rates visible', () => { mount({ comparisons: [comparison('EV_sog_per_60', 'shots_on_goal_per_60', 0, 6)] }); expect(document.querySelectorAll('[data-trend-summary]')[2].textContent).toContain('6.0 → 0.0'); });
    it('keeps missing comparisons unavailable rather than zero', () => { mount({ comparisons: [] }); expect(document.querySelectorAll('[data-trend-summary]')[0].textContent).toContain('— → —'); });
    it('shows one compact unavailable state without a misleading expander', () => { mount({ available: false }); expect(document.body.textContent).toContain('Opportunity trends unavailable'); expect(document.querySelector('button')).toBeNull(); });
    it('changes windows locally without fetching or calculating data', async () => { mount(); state.window = 'last_5'; await settle(); expect(document.querySelectorAll('[data-trend-summary]')[0].textContent).toContain('— → —'); expect(fetch).not.toHaveBeenCalled(); });
    it('shows saved finding text only for the selected window', async () => { mount({ findings: { usage: [{ key: 'five', text: 'Five game finding', evidence: { window: 'last_5' } }, { key: 'ten', text: 'Ten game finding', evidence: { window: 'last_10' } }] } }); await expand(); expect(document.body.textContent).toContain('Ten game finding'); expect(document.body.textContent).not.toContain('Five game finding'); });
    it('shows named leading partners and their shared time', async () => { mount({ deployment: { recent: { last_10: { partners: { EV: [{ player_id: 602, name: 'Linemate Name', shared_seconds: 300 }] } } } } }); await expand(); expect(document.body.textContent).toContain('Linemate Name (5:00)'); });
    it('does not claim better linemates or an official PP1 assignment', async () => { mount(); await expand(); expect(document.body.textContent).toContain('no player-strength rating or official PP1 assignment'); });
    it('rounds time into valid clock minutes and seconds', () => { mount({ comparisons: [comparison('PP_toi_per_game', 'seconds_per_game', 119.9, 80)] }); expect(document.querySelectorAll('[data-trend-summary]')[1].textContent).toContain('2:00'); expect(document.body.textContent).not.toContain('1:60'); });
});
