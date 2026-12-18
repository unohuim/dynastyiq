export function emptyNotificationForm(timezone = 'America/Toronto') {
    return { name: '', report_key: 'top_performers', time_window: 'last_night', rolling_days: 7,
        aggregation: 'totals', entity: 'player', rookie_status: 'all', position: 'all', frequency: 'daily',
        weekdays: [0], delivery_time: '05:00', timezone, delivery_method: 'bot',
        discord_server_id: '', channel_id: '', webhook_destination_id: '' };
}

export function normalizeReportFilters(form, catalog) {
    const report = catalog.reports.find(row => row.key === form.report_key);
    if (!report) return;
    if (!report.entities.includes(form.entity)) form.entity = report.entities[0];
    if (!report.aggregations.includes(form.aggregation)) form.aggregation = report.aggregations[0];
    const positions = form.entity === 'player' ? report.positions : ['all'];
    if (!positions.includes(form.position)) form.position = positions[0];
    if (form.entity !== 'player') form.rookie_status = 'all';
    else if (report.rookies) form.rookie_status = 'rookie';
}

export function notificationPayload(form) {
    const fields = Object.keys(emptyNotificationForm());
    return { ...Object.fromEntries(fields.map(key => [key, form[key]])),
        rolling_days: form.time_window === 'rolling_days' ? Number(form.rolling_days) : null,
        weekdays: form.frequency === 'weekly' ? [...form.weekdays].map(Number).sort((a, b) => a - b) : [],
        discord_server_id: form.delivery_method === 'webhook' ? null : form.discord_server_id,
        channel_id: form.delivery_method === 'webhook' ? null : form.channel_id,
        webhook_destination_id: form.delivery_method === 'webhook' ? form.webhook_destination_id : null };
}

export function scheduleLabel(row) {
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const [hour, minute] = (row.delivery_time || '05:00').split(':').map(Number);
    const time = `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour >= 12 ? 'PM' : 'AM'}`;
    const frequency = row.frequency === 'daily' ? 'Daily' : (row.weekdays || []).map(day => days[day]).join(', ');
    return `${frequency} · ${time} · ${row.timezone}`;
}

export function windowLabel(row, catalog) {
    return row.time_window === 'rolling_days' ? `Rolling past ${row.rolling_days} days` : (catalog.windows[row.time_window] || row.time_window);
}
