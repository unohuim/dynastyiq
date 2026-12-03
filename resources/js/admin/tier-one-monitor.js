/** Build a stable, page-local source-control presentation without timers or global state. */
export function tierOneMonitorView(monitor = {}) {
    const labels = { queued: 'Queued', checking: 'Checking', monitoring: 'Monitoring — up to date',
        pausing: 'Pausing', paused: 'Paused', error: 'Error — retry scheduled' };
    const status = Object.hasOwn(labels, monitor.status) ? monitor.status : 'paused';
    const total = Math.max(0, Number(monitor.total) || 0);
    const processed = Math.min(total, Math.max(0, Number(monitor.processed) || 0));
    return {
        status, label: monitor.available === false ? 'Migration required' : labels[status],
        enabled: Boolean(monitor.enabled),
        canPlay: monitor.available !== false && !monitor.all_enabled,
        canPause: monitor.available !== false && Boolean(monitor.enabled),
        executing: ['checking', 'pausing'].includes(status) && Number(monitor.workers) > 0,
        percent: total > 0 ? Math.floor(processed / total * 1000) / 10 : null,
        progress: total > 0 ? `${processed} / ${total} games checked` : 'Waiting for first check',
        game: monitor.current_game_id ? `${monitor.current_game_date ?? ''} · ${monitor.current_game_id}`.trim() : '',
        error: monitor.error ?? '',
    };
}

/** Keep standalone controls season-specific and shared-card controls explicitly inventory-wide. */
export function tierOneMonitorBody(source, enabled, season, gameType = 2, workspace = false, allSeasons = false) {
    return { source, enabled: Boolean(enabled), season: String(season), game_type: Number(gameType),
        ...(workspace ? { workspace: true } : {}), ...(workspace && allSeasons ? { all_seasons: true } : {}) };
}
