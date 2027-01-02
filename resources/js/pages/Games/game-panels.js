const teamFields = {
    matchup: ['form', 'starting_goalie'],
    lineups: ['lineup', 'display_lineup', 'is_projected', 'predictions', 'injuries', 'injuries_available'],
    summary: ['pp_goals', 'pp_opportunities'],
    boxscore: ['boxscore'],
};
const pageFields = { matchup: ['matchup_expected_pending', 'prediction_drivers'], factors: ['preview_analysis', 'player_context', 'player_context_preparation'], meetings: ['head_to_head'], summary: ['recap', 'comparison', 'period_scores'], play_by_play: ['plays', 'shots', 'plays_available'], goals: ['events', 'events_available'] };

/** Observe recorded work only; an observation limit never changes or cancels the worker. */
export function preparationObservation(preparation, attempt, frozen = false) {
    if (frozen || !['queued', 'running'].includes(preparation?.status)) return { pending: false, message: null };
    return attempt < 59 ? { pending: true, message: null } : {
        pending: false,
        message: 'Automatic checking has stopped. Background preparation has not been cancelled. Check the saved view again for its latest status.',
    };
}

/** Deferred sections may fill their own fields, never replace the live overview. */
export function applyGamePanel(game, section, data) {
    const next = { ...game };
    if (['matchup', 'lineups', 'meetings', 'factors'].includes(section) && Object.hasOwn(data, 'pregame_snapshot')) next.pregame_snapshot = data.pregame_snapshot;
    for (const side of ['away', 'home']) {
        next[side] = { ...game[side] };
        for (const key of teamFields[section] ?? []) {
            if (Object.hasOwn(data[side] ?? {}, key)) next[side][key] = data[side][key];
        }
    }
    for (const key of pageFields[section] ?? []) {
        if (Object.hasOwn(data, key)) next[key] = data[key];
    }
    return next;
}
