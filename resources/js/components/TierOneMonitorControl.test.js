import { afterEach, describe, expect, it } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import TierOneMonitorControl from './TierOneMonitorControl.vue';
import { tierOneMonitorBody, tierOneMonitorView } from '../admin/tier-one-monitor';

let app;
let root;

async function mount(monitor = {}, extra = {}) {
    root = document.createElement('div');
    document.body.append(root);
    const events = [];
    const props = reactive({ source: 'pbp', name: 'Play-by-play', monitor: { available: true, ...monitor },
        busy: false, onToggle: enabled => events.push(enabled), ...extra });
    app = createApp({ setup: () => () => h(TierOneMonitorControl, { ...props }) });
    app.mount(root);
    await nextTick();
    return { props, events, play: root.querySelector('[aria-label="Play Play-by-play monitoring"]'),
        pause: root.querySelector('[aria-label="Pause Play-by-play monitoring"]') };
}

afterEach(() => {
    app?.unmount();
    root?.remove();
    app = null;
    root = null;
});

describe('independent source monitor controls', () => {
    it('renders a source-specific control identity', async () => {
        await mount();
        expect(root.querySelector('[data-source-monitor="pbp"]')).not.toBeNull();
    });

    it('shows Paused for disabled monitoring', async () => {
        await mount({ status: 'paused' });
        expect(root.textContent).toContain('Paused');
    });

    it('emits Play for only its own source component', async () => {
        const { play, events } = await mount();
        expect(play.title).toContain('automatically repair this source');
        play.click();
        expect(events).toEqual([true]);
    });

    it('emits Pause while monitoring is enabled', async () => {
        const { pause, events } = await mount({ enabled: true, all_enabled: true, status: 'monitoring' });
        pause.click();
        expect(events).toEqual([false]);
    });

    it('disables Pause for a disabled source', async () => {
        const { pause } = await mount({ enabled: false });
        expect(pause.disabled).toBe(true);
    });

    it('disables Play when all scopes are enabled', async () => {
        const { play } = await mount({ enabled: true, all_enabled: true });
        expect(play.disabled).toBe(true);
        expect(play.getAttribute('aria-pressed')).toBe('true');
    });

    it('allows Play to enable scopes that are only partly enabled', async () => {
        const { play } = await mount({ enabled: true, all_enabled: false });
        expect(play.disabled).toBe(false);
    });

    it('disables both controls during their save request', async () => {
        const { play, pause } = await mount({ enabled: true }, { busy: true });
        expect(play.disabled).toBe(true);
        expect(pause.disabled).toBe(true);
    });

    it('shows Queued without claiming an executing worker', async () => {
        await mount({ status: 'queued', enabled: true, workers: 0 });
        expect(root.textContent).toContain('Queued');
        expect(root.textContent).toContain('0 checking');
    });

    it('shows an actual checking worker and its current game', async () => {
        await mount({ status: 'checking', enabled: true, workers: 1,
            current_game_id: 2026020001, current_game_date: '2026-12-01', worker_host: 'fixture-host', worker_pid: 123 });
        expect(root.textContent).toContain('Checking');
        expect(root.textContent).toContain('2026-12-01 · 2026020001');
        expect(root.textContent).toContain('fixture-host / 123');
    });

    it('does not show worker ownership for idle monitoring', async () => {
        await mount({ status: 'monitoring', enabled: true, workers: 0, worker_host: 'stale-host', worker_pid: 123 });
        expect(root.textContent).toContain('Monitoring — waiting');
        expect(root.textContent).not.toContain('stale-host');
    });

    it('shows Pausing until the claimed batch finishes', async () => {
        await mount({ status: 'pausing', enabled: false, workers: 1 });
        expect(root.textContent).toContain('Pausing');
        expect(root.textContent).toContain('1 checking');
    });

    it('updates from checking to paused without remounting', async () => {
        const { props } = await mount({ status: 'checking', enabled: true, workers: 1 });
        props.monitor = { available: true, status: 'paused', enabled: false, workers: 0 };
        await nextTick();
        expect(root.textContent).toContain('Paused');
        expect(root.textContent).toContain('0 checking');
    });

    it('renders errors inside the reserved activity region', async () => {
        await mount({ status: 'error', enabled: true, error: 'Check failed; retry scheduled.' });
        const error = [...root.querySelectorAll('p')].find(element => element.textContent.includes('Check failed'));
        expect(error.parentElement.classList.contains('h-16')).toBe(true);
    });

    it('keeps migration-unavailable controls disabled', async () => {
        const { play, pause } = await mount({ available: false });
        expect(root.textContent).toContain('Migration required');
        expect(play.disabled).toBe(true);
        expect(pause.disabled).toBe(true);
    });

    it('exposes numeric progress to assistive technology', async () => {
        await mount({ processed: 5, total: 10 });
        const progress = root.querySelector('[role="progressbar"]');
        expect(progress.getAttribute('aria-valuenow')).toBe('50');
        expect(progress.getAttribute('aria-label')).toBe('Play-by-play scan progress');
    });

    it('keeps unknown progress indeterminate instead of claiming completion', async () => {
        await mount({ processed: 0, total: 0 });
        expect(root.querySelector('[role="progressbar"]').hasAttribute('aria-valuenow')).toBe(false);
        expect(root.textContent).toContain('Waiting for first check');
    });

    it('keeps progress transitions compatible with reduced motion', async () => {
        await mount({ processed: 3, total: 10 });
        const fill = root.querySelector('[role="progressbar"] > div');
        expect(fill.classList.contains('motion-reduce:transition-none')).toBe(true);
        expect(fill.style.width).toBe('30%');
    });

    it('does not emit changes merely because live props refresh', async () => {
        const { props, events } = await mount({ status: 'queued', enabled: true });
        props.monitor = { available: true, status: 'checking', enabled: true, workers: 1 };
        await nextTick();
        expect(events).toEqual([]);
    });

    it('retains the control DOM when activity changes', async () => {
        const { props, play } = await mount({ status: 'checking', enabled: true, workers: 1 });
        props.monitor = { available: true, status: 'monitoring', enabled: true, workers: 0 };
        await nextTick();
        expect(root.querySelector('[aria-label="Play Play-by-play monitoring"]')).toBe(play);
    });

    it('clamps progress above the selected population', () => {
        expect(tierOneMonitorView({ processed: 12, total: 10 }).percent).toBe(100);
    });

    it('clamps negative progress to zero', () => {
        expect(tierOneMonitorView({ processed: -2, total: 10 }).percent).toBe(0);
    });

    it('does not label an unknown state as active checking', () => {
        expect(tierOneMonitorView({ status: 'unexpected', workers: 1 }).executing).toBe(false);
    });

    it('builds a source-specific standalone save payload', () => {
        expect(tierOneMonitorBody('pbp', true, '20262027')).toEqual({
            source: 'pbp', enabled: true, season: '20262027', game_type: 2 });
    });

    it('builds an explicitly inventory-wide shared-card payload', () => {
        expect(tierOneMonitorBody('shifts', false, '20262027', 2, true, true)).toEqual({
            source: 'shifts', enabled: false, season: '20262027', game_type: 2, workspace: true, all_seasons: true });
    });

    it('keeps drawer controls limited to the selected season', () => {
        expect(tierOneMonitorBody('arenas', true, '20252026', 2, true).all_seasons).toBeUndefined();
    });

    it('does not broaden standalone controls through an all-seasons argument', () => {
        expect(tierOneMonitorBody('players', true, '20262027', 2, false, true).all_seasons).toBeUndefined();
    });

    it('keeps status and controls visible in compact mode', async () => {
        const { play, pause } = await mount({ status: 'checking', enabled: true }, { compact: true });
        expect(play).not.toBeNull();
        expect(pause).not.toBeNull();
        expect(root.textContent).toContain('Checking');
    });

    it('keeps the progress bar visible in compact mode', async () => {
        await mount({ processed: 3, total: 10 }, { compact: true });
        expect(root.querySelector('[role="progressbar"]').getAttribute('aria-valuenow')).toBe('30');
    });

    it('omits the expanded activity region in compact mode', async () => {
        await mount({ processed: 3, total: 10 }, { compact: true });
        expect(root.querySelector('.h-16')).toBeNull();
        expect(root.textContent).not.toContain('games checked');
    });

    it('keeps only the two actions in controls-only mode', async () => {
        const { play, pause } = await mount({ status: 'checking', enabled: true }, { controlsOnly: true });
        expect(play).not.toBeNull();
        expect(pause).not.toBeNull();
        expect(root.textContent).not.toContain('Checking');
    });

    it('does not show a processing bar in controls-only mode', async () => {
        await mount({ processed: 3, total: 10 }, { controlsOnly: true });
        expect(root.querySelector('[role="progressbar"]')).toBeNull();
    });

    it('does not show worker activity in controls-only mode', async () => {
        await mount({ status: 'checking', workers: 1, worker_host: 'fixture-host' }, { controlsOnly: true });
        expect(root.querySelector('.h-16')).toBeNull();
        expect(root.textContent).not.toContain('fixture-host');
    });

    it('uses the command-card button treatment without changing admission rules', async () => {
        const { play, pause } = await mount({ enabled: true, all_enabled: true }, { command: true, controlsOnly: true });
        expect(play.classList.contains('rounded-xl')).toBe(true);
        expect(play.disabled).toBe(true);
        expect(pause.disabled).toBe(false);
    });

    it('preserves action events in command-card mode', async () => {
        const { play, events } = await mount({ enabled: false }, { command: true, controlsOnly: true });
        play.click();
        expect(events).toEqual([true]);
    });
});
