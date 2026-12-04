import { afterEach, describe, expect, it, vi } from 'vitest';
import { createApp, h, nextTick, reactive } from 'vue';
import TierOneSourceAccordion from './TierOneSourceAccordion.vue';

let app;
let root;

it('uses the supplied blocker count instead of the metric population for an opted in card', async () => {
    const inspections = [];
    await mount({ countLabel: 'Blockers', countValue: 4, countInteractive: true, onInspect: kind => inspections.push(kind) });
    expect(root.querySelector('[data-metric="blockers"]').textContent).toBe('4');
    root.querySelector('[data-metric="blockers"]').click();
    expect(inspections).toEqual(['blockers']);
});

it('makes the failed check count part of the error inspection button', async () => {
    const inspections = [];
    await mount({ onInspect: kind => inspections.push(kind) });
    root.querySelector('[data-metric="errors"] span:last-child').click();
    expect(inspections).toEqual(['errors']);
});

it('highlights a destination card without changing its source identity or controls', async () => {
    await mount({ highlighted: true });
    expect(root.querySelector('[data-finding-highlight]')).not.toBeNull();
    expect(root.querySelector('[data-ingestion-source]').getAttribute('data-ingestion-source')).toBe('pbp');
});

function scrollEnvironment({ mobile = true, reduced = false } = {}) {
    vi.stubGlobal('matchMedia', vi.fn(query => ({ matches: query.includes('max-width') ? mobile : reduced })));
    vi.stubGlobal('scrollY', 700);
    vi.stubGlobal('scrollX', 0);
    const scroll = vi.fn();
    vi.stubGlobal('scrollTo', scroll);
    return scroll;
}

function finishDisclosure(expand, propertyName = 'grid-template-rows') {
    const event = new Event('transitionend', { bubbles: true });
    Object.defineProperty(event, 'propertyName', { value: propertyName });
    document.getElementById(expand.getAttribute('aria-controls')).dispatchEvent(event);
}

async function mount(extra = {}) {
    root = document.createElement('div');
    document.body.append(root);
    const toggles = [];
    const inspections = [];
    const health = { total: 100, assessed: 90, complete: 80, coverage_pct: 80, pass: 60, confirmed_pct: 60,
        fail: 20, unchecked: 10, missing: 0, partial: 10, unassessed: 10 };
    const props = reactive({ source: 'pbp', name: 'Play-by-play', health,
        monitor: { available: true, enabled: true, all_enabled: true, status: 'checking', workers: 1,
            processed: 25, total: 100, by_season: {
                20252026: { available: true, enabled: false, status: 'paused', workers: 0, processed: 20, total: 60 },
                20262027: { available: true, enabled: true, status: 'checking', workers: 1, processed: 5, total: 40,
                    current_game_id: 2026020001, current_game_date: '2026-12-01', worker_host: 'fixture-host', worker_pid: 123 },
            } },
        seasons: [
            { season: '20262027', sources: { pbp: { ...health, total: 40, assessed: 30, complete: 30,
                coverage_pct: 75, pass: 30, confirmed_pct: 75, latest_date: '2026-12-01' } } },
            { season: '20252026', sources: { pbp: { ...health, total: 60, assessed: 60, complete: 50,
                coverage_pct: 83.3, pass: 30, confirmed_pct: 50, latest_date: '2026-04-15' } } },
        ], busy: false, onToggle: value => toggles.push(value), onInspect: () => inspections.push('pbp'), ...extra });
    app = createApp({ setup: () => () => h(TierOneSourceAccordion, { ...props }) });
    app.mount(root);
    await nextTick();
    return { props, toggles, inspections, expand: root.querySelector('[aria-expanded]'),
        play: root.querySelector('[aria-label="Play Play-by-play monitoring"]'),
        pause: root.querySelector('[aria-label="Pause Play-by-play monitoring"]') };
}

afterEach(() => {
    app?.unmount();
    root?.remove();
    app = null;
    root = null;
    vi.unstubAllGlobals();
});

describe('Tier 1 source accordion', () => {
    it('labels reusable hygiene counters as checks while preserving the shared header', async () => {
        await mount({ countLabel: 'Value checks', countUnit: 'checks' });
        const header = root.querySelector('header');
        expect(header.textContent).toContain('Value checks');
        expect(header.querySelector('[data-metric="errors"]').getAttribute('aria-label')).toContain('20 checks');
    });
    it('starts collapsed', async () => {
        const { expand } = await mount();
        expect(expand.getAttribute('aria-expanded')).toBe('false');
    });

    it('marks collapsed season details hidden from assistive technology', async () => {
        const { expand } = await mount();
        expect(document.getElementById(expand.getAttribute('aria-controls')).getAttribute('aria-hidden')).toBe('true');
    });

    it('keeps the source name and status in the collapsed header', async () => {
        await mount();
        expect(root.querySelector('header').textContent).toContain('Play-by-play');
        expect(root.querySelector('header').textContent).toContain('Checking');
    });

    it('shows confirmed and complete as separate percentages', async () => {
        await mount();
        expect(root.querySelector('header [data-metric="confirmed"]').textContent).toBe('60%');
        expect(root.querySelector('header [data-metric="complete"]').textContent).toBe('80%');
    });

    it('shows record completeness rather than checking-sweep progress in its bar', async () => {
        await mount();
        expect(root.querySelector('header [role="progressbar"]').getAttribute('aria-valuenow')).toBe('80');
    });

    it('has exactly one Play and one Pause button at source level', async () => {
        await mount();
        expect(root.querySelectorAll('[aria-label^="Play "]')).toHaveLength(1);
        expect(root.querySelectorAll('[aria-label^="Pause "]')).toHaveLength(1);
    });

    it('expands season details through the disclosure button', async () => {
        const { expand } = await mount();
        expand.click();
        await nextTick();
        expect(expand.getAttribute('aria-expanded')).toBe('true');
        expect(document.getElementById(expand.getAttribute('aria-controls')).getAttribute('aria-hidden')).toBe('false');
    });

    it('collapses again without destroying the season nodes', async () => {
        const { expand } = await mount();
        const season = root.querySelector('[data-source-season="20252026"]');
        expand.click();
        await nextTick();
        expand.click();
        await nextTick();
        expect(expand.getAttribute('aria-expanded')).toBe('false');
        expect(root.querySelector('[data-source-season="20252026"]')).toBe(season);
    });

    it('orders the displayed seasons newest first', async () => {
        await mount();
        expect([...root.querySelectorAll('[data-source-season]')].map(element => element.dataset.sourceSeason))
            .toEqual(['20262027', '20252026']);
    });

    it('uses human-readable season labels', async () => {
        await mount();
        expect(root.querySelector('[data-source-season="20252026"]').textContent).toContain('2025–26');
    });

    it('displays the percentages belonging to each season', async () => {
        await mount();
        const first = root.querySelector('[data-source-season="20252026"]');
        const second = root.querySelector('[data-source-season="20262027"]');
        expect(first.querySelector('[data-season-confirmed]').textContent).toBe('50%');
        expect(first.querySelector('[data-season-complete]').textContent).toBe('83.3%');
        expect(second.querySelector('[data-season-confirmed]').textContent).toBe('75%');
    });

    it('does not put controls inside any season row', async () => {
        await mount();
        for (const season of root.querySelectorAll('[data-source-season]')) {
            expect(season.querySelectorAll('button, input, select')).toHaveLength(0);
        }
    });

    it('shows season-specific game counts alongside the two health metrics', async () => {
        await mount();
        const first = root.querySelector('[data-source-season="20252026"]');
        const second = root.querySelector('[data-source-season="20262027"]');
        expect(first.textContent).toContain('60 games');
        expect(second.textContent).toContain('40 games');
        expect(second.querySelector('[role="progressbar"]')).toBeNull();
    });

    it('keeps technical worker information out of the season health rows', async () => {
        await mount();
        expect(root.querySelector('[data-source-season="20262027"]').textContent).not.toContain('fixture-host');
        expect(root.querySelector('[data-source-season="20252026"]').textContent).not.toContain('fixture-host');
    });

    it('emits Play without expanding the accordion', async () => {
        const { play, expand, toggles } = await mount({ monitor: { available: true, enabled: false, all_enabled: false } });
        play.click();
        await nextTick();
        expect(toggles).toEqual([true]);
        expect(expand.getAttribute('aria-expanded')).toBe('false');
    });

    it('emits Pause without expanding the accordion', async () => {
        const { pause, expand, toggles } = await mount();
        pause.click();
        await nextTick();
        expect(toggles).toEqual([false]);
        expect(expand.getAttribute('aria-expanded')).toBe('false');
    });

    it('blocks both controls during a save', async () => {
        const { play, pause } = await mount({ busy: true });
        expect(play.disabled).toBe(true);
        expect(pause.disabled).toBe(true);
    });

    it('preserves expansion through a background health refresh', async () => {
        const { expand, props } = await mount();
        expand.click();
        await nextTick();
        props.health = { ...props.health, confirmed_pct: 70 };
        props.seasons = props.seasons.map(season => ({ ...season }));
        await nextTick();
        expect(expand.getAttribute('aria-expanded')).toBe('true');
        expect(root.querySelector('header [data-metric="confirmed"]').textContent).toBe('70%');
    });

    it('does not open a collapsed accordion when worker status refreshes', async () => {
        const { expand, props } = await mount();
        props.monitor = { ...props.monitor, status: 'monitoring', workers: 0 };
        await nextTick();
        expect(expand.getAttribute('aria-expanded')).toBe('false');
    });

    it('keeps unknown percentages distinct from known zero', async () => {
        await mount({ health: {} });
        expect(root.querySelector('header [data-metric="confirmed"]').textContent).toBe('—');
        expect(root.querySelector('header [data-metric="complete"]').textContent).toBe('—');
    });

    it('shows a genuine zero quality-pass percentage', async () => {
        await mount({ health: { confirmed_pct: 0, coverage_pct: 100 } });
        expect(root.querySelector('header [data-metric="confirmed"]').textContent).toBe('0%');
        expect(root.querySelector('header [data-metric="complete"]').textContent).toBe('100%');
    });

    it('provides a source-level findings action separately from disclosure', async () => {
        const { inspections, toggles, expand } = await mount();
        expand.click();
        await nextTick();
        [...root.querySelectorAll('button')].find(button => button.textContent.includes('Inspect source findings')).click();
        expect(inspections).toEqual(['pbp']);
        expect(toggles).toEqual([]);
    });

    it('reserves source feedback space for monitoring errors', async () => {
        const { props } = await mount();
        props.monitor = { ...props.monitor, status: 'error', error: 'Retry scheduled' };
        await nextTick();
        const region = root.querySelector('[data-source-feedback]');
        expect(region.classList.contains('h-8')).toBe(true);
        expect(region.textContent).toContain('Retry scheduled');
    });

    it('keeps controls disabled when the monitor migration is unavailable', async () => {
        const { play, pause } = await mount({ monitor: { available: false } });
        expect(play.disabled).toBe(true);
        expect(pause.disabled).toBe(true);
    });

    it('respects reduced motion for disclosure and caret transitions', async () => {
        const { expand } = await mount();
        expect(root.querySelector('[data-disclosure-caret]').classList.contains('motion-reduce:transition-none')).toBe(true);
        expect(document.getElementById(expand.getAttribute('aria-controls')).classList.contains('motion-reduce:transition-none')).toBe(true);
    });

    it('retains health values when season monitoring metadata is absent', async () => {
        await mount({ monitor: { available: true } });
        const first = root.querySelector('[data-source-season="20252026"]');
        expect(first.querySelector('[data-season-complete]').textContent).toBe('83.3%');
    });

    it('does not submit monitoring changes when props refresh', async () => {
        const { props, toggles } = await mount();
        props.monitor = { ...props.monitor, processed: 30 };
        await nextTick();
        expect(toggles).toEqual([]);
    });

    it('handles an unavailable season inventory without fabricating rows', async () => {
        await mount({ seasons: [] });
        expect(root.querySelectorAll('[data-source-season]')).toHaveLength(0);
        expect(root.textContent).toContain('Season details are not available yet.');
        expect([...root.querySelectorAll('button')].find(button => button.textContent.includes('Inspect source findings')).disabled).toBe(true);
    });

    it('uses the real total game count in the command-card metric strip', async () => {
        await mount();
        expect(root.querySelector('header [data-metric="total"]').textContent).toBe('100');
    });

    it('draws separate complete and confirmed portions of the health bar', async () => {
        await mount();
        expect(root.querySelector('[data-complete-bar]').style.width).toBe('80%');
        expect(root.querySelector('[data-confirmed-bar]').style.width).toBe('60%');
    });

    it('provides the expanded completion ring and confirmation panel', async () => {
        const { expand } = await mount();
        expand.click();
        await nextTick();
        const hub = root.querySelector('[data-source-status-hub]');
        expect(hub.querySelector('[role="img"]').getAttribute('aria-label')).toBe('Play-by-play: 80% complete');
        expect(Number(hub.querySelector('[data-completion-ring]').getAttribute('stroke-dashoffset')))
            .toBeCloseTo(2 * Math.PI * 48 * 0.2, 6);
        expect(hub.textContent).toContain('60%');
    });

    it('keeps the expanded game count and date context', async () => {
        await mount();
        const metadata = root.querySelector('[data-source-metadata]').textContent;
        expect(metadata).toContain('80 / 100');
        expect(metadata).toContain('Latest game');
        expect(metadata).toContain('Last checked');
    });

    it('keeps assessed and checking-sweep counters out of the design cards', async () => {
        await mount();
        expect(root.textContent).not.toContain('assessed');
        expect(root.textContent).not.toContain('games checked');
        expect(root.textContent).not.toContain('quality issues');
    });

    it('lets the separate reference-style chevron control the same disclosure', async () => {
        const { expand } = await mount();
        const chevron = root.querySelector('[aria-label="Expand Play-by-play details"]');
        expect(chevron.getAttribute('aria-controls')).toBe(expand.getAttribute('aria-controls'));
        chevron.click();
        await nextTick();
        expect(expand.getAttribute('aria-expanded')).toBe('true');
    });

    it('aligns an expanded mobile header after its disclosure finishes', async () => {
        const scroll = scrollEnvironment();
        const { expand } = await mount();
        root.querySelector('header').getBoundingClientRect = () => ({ top: 240 });
        expand.click();
        await nextTick();
        expect(scroll).not.toHaveBeenCalled();
        finishDisclosure(expand);
        expect(scroll).toHaveBeenCalledWith({ left: 0, top: 940, behavior: 'smooth' });
    });

    it('restores the original mobile scroll position when collapsed', async () => {
        const scroll = scrollEnvironment();
        const { expand } = await mount();
        expand.click();
        await nextTick();
        finishDisclosure(expand);
        vi.stubGlobal('scrollY', 1100);
        expand.click();
        await nextTick();
        finishDisclosure(expand);
        expect(scroll).toHaveBeenLastCalledWith({ left: 0, top: 700, behavior: 'smooth' });
    });

    it('uses immediate mobile scrolling for reduced motion without a transition event', async () => {
        const scroll = scrollEnvironment({ reduced: true });
        const { expand } = await mount();
        root.querySelector('header').getBoundingClientRect = () => ({ top: 200 });
        expand.click();
        await nextTick();
        expect(scroll).toHaveBeenCalledWith({ left: 0, top: 900, behavior: 'instant' });
        expand.click();
        await nextTick();
        expect(scroll).toHaveBeenLastCalledWith({ left: 0, top: 700, behavior: 'instant' });
    });

    it('does not move the desktop viewport on expansion or collapse', async () => {
        const scroll = scrollEnvironment({ mobile: false });
        const { expand } = await mount();
        expand.click();
        await nextTick();
        finishDisclosure(expand);
        expand.click();
        await nextTick();
        finishDisclosure(expand);
        expect(scroll).not.toHaveBeenCalled();
    });

    it('ignores child transitions and unrelated transition properties', async () => {
        const scroll = scrollEnvironment();
        const { expand } = await mount();
        expand.click();
        await nextTick();
        finishDisclosure(expand, 'opacity');
        const child = new Event('transitionend', { bubbles: true });
        Object.defineProperty(child, 'propertyName', { value: 'grid-template-rows' });
        root.querySelector('[data-source-season]').dispatchEvent(child);
        expect(scroll).not.toHaveBeenCalled();
        finishDisclosure(expand);
        expect(scroll).toHaveBeenCalledTimes(1);
        finishDisclosure(expand);
        expect(scroll).toHaveBeenCalledTimes(1);
    });

    it('does not scroll again when open source health refreshes', async () => {
        const scroll = scrollEnvironment();
        const { expand, props } = await mount();
        expand.click();
        await nextTick();
        finishDisclosure(expand);
        scroll.mockClear();
        props.health = { ...props.health, confirmed_pct: 75 };
        await nextTick();
        finishDisclosure(expand);
        expect(scroll).not.toHaveBeenCalled();
    });

    it('does not scroll when mobile monitoring is paused', async () => {
        const scroll = scrollEnvironment();
        const { pause } = await mount();
        pause.click();
        await nextTick();
        expect(scroll).not.toHaveBeenCalled();
    });

    it('captures a fresh return position for each mobile opening', async () => {
        const scroll = scrollEnvironment({ reduced: true });
        const { expand } = await mount();
        expand.click();
        await nextTick();
        expand.click();
        await nextTick();
        vi.stubGlobal('scrollY', 400);
        expand.click();
        await nextTick();
        expand.click();
        await nextTick();
        expect(scroll).toHaveBeenLastCalledWith({ left: 0, top: 400, behavior: 'instant' });
    });

    it('shows failed-game percentage separately from unconfirmed games', async () => {
        await mount();
        expect(root.querySelector('[data-error-percentage]').textContent).toBe('20%');
        expect(root.querySelector('[data-metric="errors"]').parentElement.textContent).toContain('20 games');
    });

    it('opens the source findings when its failure percentage is pressed', async () => {
        const { inspections, expand } = await mount();
        root.querySelector('[data-metric="errors"]').click();
        expect(inspections).toEqual(['pbp']);
        expect(expand.getAttribute('aria-expanded')).toBe('false');
    });

    it('shows errors as unknown for an unassessed source', async () => {
        await mount({ health: { total: 100, assessed: 0, fail: 0 } });
        expect(root.querySelector('[data-error-percentage]').textContent).toBe('—');
        expect(root.querySelector('[data-metric="errors"]').disabled).toBe(true);
    });

    it('shows zero errors when checked games have no failures', async () => {
        await mount({ health: { total: 100, assessed: 10, fail: 0 } });
        expect(root.querySelector('[data-error-percentage]').textContent).toBe('0%');
    });

    it('uses each seasons own denominator for its error percentage', async () => {
        await mount();
        expect(root.querySelector('[data-source-season="20262027"] [data-season-errors]').textContent).toContain('50%');
        expect(root.querySelector('[data-source-season="20252026"] [data-season-errors]').textContent).toContain('33.3%');
    });

    it('shows checking context in the existing status beneath the title', async () => {
        await mount({ monitor: { status: 'checking', enabled: true, workers: 1, current_game_id: 2026020001,
            current_game_date: '2026-12-01', worker_host: 'test-worker', worker_pid: 42 } });
        const status = root.querySelector('header [data-source-status]');
        expect(status.textContent).toContain('Checking');
        expect(status.textContent).toContain('Game 2026020001');
        expect(status.textContent).toContain('2026');
        expect(status.title).toContain('test-worker / 42');
        expect(status.classList.contains('truncate')).toBe(true);
    });

    it('does not claim an executing worker when work is queued', async () => {
        await mount({ monitor: { status: 'queued', enabled: true, workers: 0 } });
        expect(root.querySelector('header [data-source-status]').textContent).toBe('Queued');
        expect(root.querySelector('header [data-source-status]').textContent).not.toContain('Game');
    });

    it('keeps repair details in the expanded content instead of the header', async () => {
        const { expand } = await mount({ monitor: { status: 'checking', enabled: true, workers: 1,
            automatic_repair: { game_id: 2026020002, status: 'running' } } });
        const panel = document.getElementById(expand.getAttribute('aria-controls'));
        expect(root.querySelector('header').textContent).not.toContain('Repair running');
        expect(panel.querySelector('[data-source-activity]').textContent).toContain('Repair running · 2026020002');
        expect(panel.getAttribute('aria-hidden')).toBe('true');
        expand.click();
        await nextTick();
        expect(panel.getAttribute('aria-hidden')).toBe('false');
    });

    it('identifies reference findings that need their maintenance pathway', async () => {
        await mount({ source: 'arenas', name: 'Arena references', monitor: { enabled: true, status: 'queued' } });
        expect(root.querySelector('[data-source-activity]').textContent).toContain('Reference maintenance required');
        expect(root.querySelector('header').textContent).not.toContain('Reference maintenance required');
    });

    it('ends the compact header at the progress bar even when repair has completed', async () => {
        await mount({ monitor: { status: 'error', enabled: true, workers: 0,
            automatic_repair: { game_id: 2024020121, status: 'completed' } } });
        expect(root.querySelector('header').lastElementChild.getAttribute('role')).toBe('progressbar');
        expect(root.querySelector('[data-worker-activity]')).toBeNull();
        expect(root.querySelector('header [data-source-status]').textContent).toBe('Error — retry scheduled');
        expect(root.querySelector('header').textContent).not.toContain('Repair completed');
    });

    it('reuses the compact card with Tier 2 fact descriptions and season metrics', async () => {
        await mount({ source: 'shot_facts', name: 'Shot-attempt facts', description: 'Derived attempt classifications.',
            icon: 'pbp', seasonKey: 'facts', findingsLabel: 'Inspect fact findings',
            seasons: [{ season: '20262027', total: 20, facts: { shot_facts: { confirmed_pct: 75, coverage_pct: 90, total: 20 } } }] });
        expect(root.textContent).toContain('Derived attempt classifications.');
        expect(root.querySelector('[data-season-confirmed]').textContent).toBe('75%');
        expect(root.querySelector('[data-season-complete]').textContent).toBe('90%');
        expect([...root.querySelectorAll('button')].some(button => button.textContent === 'Inspect fact findings')).toBe(true);
    });
});
