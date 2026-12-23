/** Sort presentation rows without modifying the canonical roster order or treating missing values as zero. */
export function sortRosterRows(rows, key = 'roster', direction = 'asc') {
    if (key === 'roster') return [...rows];
    const numeric = !['name', 'position'].includes(key);
    const value = row => ['name', 'position', 'age'].includes(key) ? row[key] : row.stats?.[key];
    const missing = item => item == null || item === '' || (numeric && !Number.isFinite(Number(item)));
    return rows.map((row, index) => ({ row, index })).sort((a, b) => {
        const left = value(a.row), right = value(b.row);
        if (missing(left) || missing(right)) {
            return missing(left) && missing(right) ? a.index - b.index : missing(left) ? 1 : -1;
        }
        const result = numeric ? Number(left) - Number(right)
            : String(left).localeCompare(String(right), 'en', { sensitivity: 'base', numeric: true });
        return result * (direction === 'desc' ? -1 : 1) || a.index - b.index;
    }).map(item => item.row);
}

/** Keep currency and goalie-rate presentation identical in desktop and mobile renderers. */
export function rosterValue(player, heading) {
    if (heading.key === 'cap_hit') return player.cap_hit_label ?? '—';
    const value = player.stats?.[heading.key];
    if (value == null || value === '') return '—';
    return heading.decimals != null && Number.isFinite(Number(value))
        ? Number(value).toFixed(heading.decimals) : String(value);
}
