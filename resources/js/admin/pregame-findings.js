const owners = {
    boxscore_participants: [2, 'game_summaries'], shot_facts: [2, 'shot_facts'], shot_strength: [2, 'shot_facts'],
    goalie_strength: [2, 'on_ice'], strength_exposure: [2, 'on_ice'], strength_mismatch: [2, 'on_ice'], missing_shifts: [1, 'shifts'],
};
const legacyOwners = [
    ['Shot strength lacks matching player exposure', [2, 'on_ice']],
    ['Missing player strength/on-ice summaries', [2, 'on_ice']],
    ['Completed goalies participants are missing', [2, 'game_summaries']],
    ['Missing home player summaries', [2, 'game_summaries']],
    ['Missing away player summaries', [2, 'game_summaries']],
];
const datasets = { 1: ['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas'], 2: ['shot_facts', 'game_summaries', 'on_ice', 'units'] };

export function recoveryProgress(progress) {
    if (!progress) return null;
    const entity = progress.entity === 'team' ? 'team' : 'player';
    if (progress.stage === 'finalizing') return progress.total > 0
        ? `Finalizing ${entity} references · ${progress.completed} / ${progress.total} groups`
        : `${entity === 'team' ? 'Team' : 'Player'} references checked · no eligible groups`;
    return `Reading ${entity} histories`;
}

export function findingTargets(finding) {
    const gameId = Number(finding.game_id ?? finding.nhl_game_id);
    const explicit = finding.dependency?.sources ?? finding.prerequisites ?? [];
    const targets = explicit.filter(value => Number(value?.game_id) > 0 && datasets[value?.tier]?.includes(value.dataset))
        .map(value => ({ ...value, tier: Number(value.tier), game_id: Number(value.game_id) }));
    if (targets.length) return [...new Map(targets.map(value => [`${value.tier}:${value.dataset}:${value.game_id}`, value])).values()];
    const message = finding.detail ?? finding.last_error ?? finding.cause ?? '';
    const owner = owners[finding.code] ?? legacyOwners.find(([prefix]) => message.startsWith(prefix))?.[1];
    return owner && gameId > 0 ? [{ tier: owner[0], dataset: owner[1], game_id: gameId, detail: message }] : [];
}

export function blockerFindings(area) {
    const findings = (area.goal?.blockers ?? []).flatMap(task => (task.diagnoses?.length ? task.diagnoses : [task])
        .flatMap(value => {
            const examples = value.evidence?.filter(item => Number(item.player_id) > 0) ?? [];
            return (examples.length ? examples : [null]).map(example => ({ ...task, ...value, ...(example ?? {}),
                // Legacy diagnostic event_id is the internal PBP key, never the NHL event number.
                ...(example?.event_id != null ? { play_by_play_id: Number(example.event_id) } : {}),
                game_id: Number(task.nhl_game_id), date: task.game_date, cause: value.detail ?? task.last_error, operational: true }));
        }));
    for (const family of area.families ?? []) {
        for (const cell of family.cells ?? []) {
            for (const sample of cell.samples ?? []) {
                if (sample.dependency?.state === 'blocked' || sample.cause === 'Historical source facts are incomplete') findings.push(sample);
            }
        }
    }
    return [...new Map(findings.map(value => {
        const targets = findingTargets(value);
        const owner = targets.length ? targets.map(target => `${target.tier}:${target.dataset}:${target.game_id}`).sort().join('|')
            : `${value.game_id}:${value.code ?? value.cause}`;
        const key = `${owner}:${value.player_id ?? ''}:${value.play_by_play_id ?? ''}:${value.nhl_event_id ?? ''}:${value.stored_strength ?? value.strength ?? ''}`;
        return [key, value];
    })).values()];
}

export function errorFindings(area) {
    return [...new Map((area.families ?? []).flatMap(family => (family.cells ?? []).flatMap(cell => cell.samples ?? []))
        .filter(sample => sample.quality === 'fail' || sample.parent_error
            || ['Missing metric row', 'Stored arithmetic or bounds failed'].includes(sample.cause))
        .map(value => [`${value.game_id}:${value.player_id ?? value.team_id}:${value.window}:${value.strength}:${value.metric}`, value])).values()];
}

export function findingSeason(gameId) {
    const value = String(gameId);
    return /^20\d{8}$/.test(value) ? `${value.slice(0, 4)}${Number(value.slice(0, 4)) + 1}` : '';
}

/** Resolve a generic blocker only from the selected game's prepared upstream evidence. */
export function resolvePrerequisiteFinding(finding, evidence) {
    const gameId = Number(finding.game_id);
    const matchingGame = Number(evidence.game_id) === gameId;
    const original = (matchingGame ? evidence.original_error : null) ?? finding.resolution?.original_error
        ?? finding.origin?.detail ?? finding.detail ?? finding.cause ?? '';
    const checks = [...new Map((matchingGame ? evidence.checks ?? [] : []).filter(check =>
        Number(check.game_id) === gameId && datasets[check.tier]?.includes(check.dataset))
        .map(check => [`${check.tier}:${check.dataset}`, check])).values()];
    const priority = ['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas', 'shot_facts', 'on_ice', 'units', 'game_summaries'];
    const attention = checks.filter(check => check.quality === 'fail' || ['missing', 'partial'].includes(check.coverage))
        .sort((a, b) => Number(a.stale) - Number(b.stale) || a.tier - b.tier || priority.indexOf(a.dataset) - priority.indexOf(b.dataset));
    const target = check => ({ tier: Number(check.tier), dataset: check.dataset, game_id: gameId,
        detail: check.issues?.[0] ?? `Saved ${check.dataset.replaceAll('_', ' ')} check needs attention.`,
        checked_at: check.checked_at, stale: Boolean(check.stale) });
    const originalTarget = findingTargets({ game_id: gameId, detail: original })[0];
    const originalCheck = originalTarget && checks.find(check => Number(check.tier) === originalTarget.tier && check.dataset === originalTarget.dataset);
    const targets = attention.map(target);
    if (!targets.length && originalTarget && originalCheck?.verified !== true) targets.push({ ...originalTarget,
        stale: Boolean(originalCheck?.stale), checked_at: originalCheck?.checked_at ?? null });
    const allVerified = checks.length === 10 && checks.every(check => check.verified === true);
    return { status: attention.length ? 'attention' : allVerified ? 'ready' : 'unknown', original_error: original,
        game_id: gameId, evidence_token: matchingGame ? evidence.evidence_token ?? null : null,
        pregame: matchingGame ? evidence.pregame ?? null : null,
        original_resolved: originalCheck?.verified === true, targets,
        message: attention.length ? `${targets.length} saved source ${targets.length === 1 ? 'finding needs' : 'findings need'} attention.`
            : allVerified ? 'All saved source checks pass. Pregame context can be recalculated.'
                : 'Required source checks are unavailable or awaiting verification.' };
}
