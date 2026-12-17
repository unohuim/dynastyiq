import { expect, it } from 'vitest';
import { blockerFindings, errorFindings, findingSeason, findingTargets, resolvePrerequisiteFinding, recoveryProgress } from './pregame-findings';

it('preserves the exact historical source game from a dependency', () => {
    expect(findingTargets({ game_id: 2026020001, dependency: { sources: [{ tier: 2, dataset: 'on_ice', game_id: 2022020120 }] } })[0].game_id).toBe(2022020120);
});
it('retains structured tier one source ownership', () => {
    expect(findingTargets({ prerequisites: [{ tier: 1, dataset: 'shifts', game_id: 2022020120 }] })[0].dataset).toBe('shifts');
});
it('does not guess ownership for an arbitrary calculation error', () => {
    expect(findingTargets({ game_id: 2022020120, cause: 'Stored arithmetic or bounds failed' })).toEqual([]);
});
it('rejects unknown source dataset identifiers', () => {
    expect(findingTargets({ dependency: { sources: [{ tier: 1, dataset: 'private_table', game_id: 2022020120 }] } })).toEqual([]);
});
it('ignores invalid historical game identities', () => {
    expect(findingTargets({ dependency: { sources: [{ tier: 2, dataset: 'on_ice', game_id: null }] } })).toEqual([]);
});
it('routes recorded exposure mismatches to on ice summaries', () => {
    expect(findingTargets({ code: 'strength_mismatch', game_id: 2022020120 })[0]).toMatchObject({ tier: 2, dataset: 'on_ice' });
});
it('routes missing player exposure to on ice summaries', () => {
    expect(findingTargets({ code: 'strength_exposure', game_id: 2022020120 })[0].dataset).toBe('on_ice');
});
it('routes missing goalie exposure to on ice summaries', () => {
    expect(findingTargets({ code: 'goalie_strength', game_id: 2022020120 })[0].dataset).toBe('on_ice');
});
it('routes shot classification disagreements to shot facts', () => {
    expect(findingTargets({ code: 'shot_strength', game_id: 2022020120 })[0].dataset).toBe('shot_facts');
});
it('routes missing official participants to game summary inspection', () => {
    expect(findingTargets({ code: 'boxscore_participants', game_id: 2022020120 })[0].dataset).toBe('game_summaries');
});
it('routes recorded missing shifts directly to the raw shift source', () => {
    expect(findingTargets({ code: 'missing_shifts', game_id: 2022020120 })[0]).toMatchObject({ tier: 1, dataset: 'shifts' });
});
it('supports the previously saved exact strength exposure message', () => {
    expect(findingTargets({ game_id: 2022020120, last_error: 'Shot strength lacks matching player exposure in this historical game.' })[0].dataset).toBe('on_ice');
});
it('does not assign an owner to a generic prerequisite message', () => {
    expect(findingTargets({ game_id: 2022020120, cause: 'A source or prerequisite task needs repair for this game.' })).toEqual([]);
});
it('deduplicates identical structured source targets', () => {
    const target = { tier: 2, dataset: 'on_ice', game_id: 2022020120 };
    expect(findingTargets({ dependency: { sources: [target, target] } })).toHaveLength(1);
});
it('derives the historical season from the source game identity', () => {
    expect(findingSeason(2022020120)).toBe('20222023');
});
it('does not use the current season for a malformed game identity', () => {
    expect(findingSeason('invalid')).toBe('');
});
it('builds blocker findings from saved operational tasks', () => {
    expect(blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, game_date: '2022-10-27', last_error: 'Missing summary' }] } })[0])
        .toMatchObject({ game_id: 2022020120, date: '2022-10-27', operational: true });
});
it('uses the recorded diagnosis instead of the generic task failure', () => {
    const result = blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, last_error: 'Generic', diagnoses: [{ code: 'missing_shifts', detail: 'Shift source missing' }] }] } });
    expect(result[0].cause).toBe('Shift source missing');
    expect(findingTargets(result[0])[0].dataset).toBe('shifts');
});
it('includes metric source blockers separately from calculated value errors', () => {
    const area = { families: [{ cells: [{ samples: [{ game_id: 2022020120, dependency: { state: 'blocked', sources: [] } }] }] }] };
    expect(blockerFindings(area)).toHaveLength(1);
    expect(errorFindings(area)).toHaveLength(0);
});
it('does not repeat one underlying blocker for multiple metric windows', () => {
    const dependency = { state: 'blocked', sources: [{ tier: 2, dataset: 'on_ice', game_id: 2022020120 }] };
    const area = { families: [{ cells: [{ samples: [{ game_id: 2023020001, window: 'l5', dependency }, { game_id: 2023020002, window: 'l10', dependency }] }] }] };
    expect(blockerFindings(area)).toHaveLength(1);
});
it('includes explicit failed arithmetic in error findings', () => {
    expect(errorFindings({ families: [{ cells: [{ samples: [{ game_id: 2022020120, quality: 'fail' }] }] }] })).toHaveLength(1);
});
it('supports legacy missing row error findings', () => {
    expect(errorFindings({ families: [{ cells: [{ samples: [{ game_id: 2022020120, cause: 'Missing metric row' }] }] }] })).toHaveLength(1);
});
it('keeps different metric errors independently inspectable', () => {
    const area = { families: [{ cells: [{ samples: [{ game_id: 2022020120, metric: 'sat', quality: 'fail' }, { game_id: 2022020120, metric: 'sog', quality: 'fail' }] }] }] };
    expect(errorFindings(area)).toHaveLength(2);
});
it('leaves an unassessed area without invented findings', () => {
    expect(blockerFindings({})).toEqual([]);
    expect(errorFindings({})).toEqual([]);
});

it('keeps separate players within a shared game diagnosis individually selectable', () => {
    const rows = blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, diagnoses: [{ code: 'strength_mismatch',
        detail: 'Shot strength lacks matching player exposure.', evidence: [{ player_id: 101, player_name: 'Player One', event_id: 500, nhl_event_id: 32 },
            { player_id: 102, player_name: 'Player Two', event_id: 501, nhl_event_id: 33 }] }] }] } });
    expect(rows).toHaveLength(2);
    expect(rows.map(row => row.player_id)).toEqual([101, 102]);
});

it('keeps different attempts for the same player instead of collapsing to the game', () => {
    const rows = blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, diagnoses: [{ code: 'strength_mismatch',
        evidence: [{ player_id: 101, event_id: 500 }, { player_id: 101, event_id: 501 }] }] }] } });
    expect(rows.map(row => row.play_by_play_id)).toEqual([500, 501]);
});

it('does not relabel a legacy internal event identity as an NHL event identity', () => {
    const [row] = blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, diagnoses: [{ code: 'strength_mismatch',
        evidence: [{ player_id: 101, event_id: 500 }] }] }] } });
    expect(row.play_by_play_id).toBe(500);
    expect(row.nhl_event_id).toBeUndefined();
});

it('retains both explicit event identities and stored strength in a source example', () => {
    const [row] = blockerFindings({ goal: { blockers: [{ nhl_game_id: 2022020120, diagnoses: [{ code: 'strength_mismatch',
        evidence: [{ player_id: 101, player_name: 'Viktor Arvidsson', event_id: 500, nhl_event_id: 32, stored_strength: 'PP' }] }] }] } });
    expect(row).toMatchObject({ player_name: 'Viktor Arvidsson', play_by_play_id: 500, nhl_event_id: 32, stored_strength: 'PP' });
});

const generic = { game_id: 2022020467, detail: 'A source or prerequisite task needs repair for this game.' };
const savedCheck = (dataset, extra = {}) => ({ tier: 2, dataset, game_id: 2022020467,
    coverage: 'complete', quality: 'pass', verified: true, stale: false, issues: [], ...extra });
const goalieCause = 'Completed goalies participants are missing for one or both teams. Import the game summaries first.';

it('resolves a generic blocker to current on ice findings and preserves the related units finding', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, original_error: goalieCause,
        checks: [savedCheck('game_summaries'), savedCheck('units', { quality: 'fail', verified: false, issues: ['Wrong unit period'] }),
            savedCheck('on_ice', { quality: 'fail', verified: false, issues: ['Event 36 in period 1 is linked to period 2.'] })] });
    expect(result.targets.map(target => target.dataset)).toEqual(['on_ice', 'units']);
    expect(result.targets[0].detail).toContain('Event 36');
    expect(result.original_resolved).toBe(true);
});

it('prioritizes an actual raw source failure before dependent derived findings', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, checks: [
        savedCheck('on_ice', { quality: 'fail', verified: false }), savedCheck('shifts', { tier: 1, coverage: 'missing', verified: false })] });
    expect(result.targets[0]).toMatchObject({ tier: 1, dataset: 'shifts' });
});

it('keeps unknown generic evidence unknown instead of choosing an arbitrary dataset', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, checks: [] });
    expect(result.status).toBe('unknown'); expect(result.targets).toEqual([]);
});

it('recognizes all ten verified checks as ready without presenting a false failed dataset', () => {
    const checks = ['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas'].map(key => savedCheck(key, { tier: 1 }))
        .concat(['shot_facts', 'game_summaries', 'on_ice', 'units'].map(key => savedCheck(key)));
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, original_error: goalieCause, checks });
    expect(result.status).toBe('ready'); expect(result.targets).toEqual([]); expect(result.original_resolved).toBe(true);
});

it('rejects another games cached check from prerequisite selection', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id,
        checks: [savedCheck('on_ice', { game_id: 2022020999, quality: 'fail', verified: false })] });
    expect(result.targets).toEqual([]);
});

it('does not display another games original failure from a mismatched resolver response', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: 2022020999, original_error: 'Foreign private cause', checks: [] });
    expect(result.original_error).toBe(generic.detail); expect(result.targets).toEqual([]);
});

it('does not count duplicated saved checks as a fully verified prerequisite population', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, checks: Array.from({ length: 10 }, () => savedCheck('on_ice')) });
    expect(result.status).toBe('unknown');
});

it('uses a known original cause for inspection when its verification is unavailable', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, original_error: goalieCause, checks: [] });
    expect(result.status).toBe('unknown'); expect(result.targets[0].dataset).toBe('game_summaries');
    expect(result.original_resolved).toBe(false);
});

it('prefers fresh failed evidence over a stale failure and preserves both', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, checks: [
        savedCheck('on_ice', { quality: 'fail', stale: true, verified: false }), savedCheck('units', { quality: 'fail', verified: false })] });
    expect(result.targets.map(target => target.dataset)).toEqual(['units', 'on_ice']);
    expect(result.targets[1].stale).toBe(true);
});

it('does not label a passing old cause resolved when it still lacks current verification', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, original_error: goalieCause,
        checks: [savedCheck('game_summaries', { stale: true, verified: false })] });
    expect(result.original_resolved).toBe(false); expect(result.status).toBe('unknown');
});

it('retains a concrete dataset explanation even when its saved issue text is absent', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id,
        checks: [savedCheck('shot_facts', { coverage: 'partial', verified: false })] });
    expect(result.targets[0]).toMatchObject({ dataset: 'shot_facts', detail: 'Saved shot facts check needs attention.' });
});

it('rejects unknown dataset names rather than using them as navigation targets', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id,
        checks: [savedCheck('unknown_table', { coverage: 'missing', verified: false })] });
    expect(result.targets).toEqual([]);
});


it('labels persisted reference group progress without claiming a running worker', () => {
    expect(recoveryProgress({ stage: 'finalizing', entity: 'team', completed: 96, total: 214 })).toBe('Finalizing team references · 96 / 214 groups');
});
it('labels the player history phase separately from reference finalization', () => {
    expect(recoveryProgress({ stage: 'histories', entity: 'player', after_id: 101 })).toBe('Reading player histories');
});
it('does not invent a reference percentage for absent progress', () => {
    expect(recoveryProgress(null)).toBeNull();
});
it('describes a verified empty reference population without dividing by zero', () => {
    expect(recoveryProgress({ stage: 'finalizing', entity: 'team', completed: 0, total: 0 })).toBe('Team references checked · no eligible groups');
});

it('retains same-game pregame status and proof without converting source success into calculation completion', () => {
    const status = { status: 'queued', can_recalculate: false, workers: 0 };
    const result = resolvePrerequisiteFinding(generic, { game_id: generic.game_id, evidence_token: 'proof', pregame: status,
        checks: ['schedule', 'pbp', 'boxscore', 'shifts', 'players', 'arenas'].map(dataset => savedCheck(dataset, { tier: 1 }))
            .concat(['shot_facts', 'game_summaries', 'on_ice', 'units'].map(dataset => savedCheck(dataset))) });
    expect(result.pregame).toBe(status);
    expect(result.evidence_token).toBe('proof');
    expect(result.pregame.status).toBe('queued');
});

it('does not attach another games calculation or admission proof', () => {
    const result = resolvePrerequisiteFinding(generic, { game_id: 2022020002, evidence_token: 'wrong-game',
        pregame: { status: 'completed' }, checks: [] });
    expect(result.pregame).toBeNull();
    expect(result.evidence_token).toBeNull();
});

it('preserves the original blocker during calculation status polling after source checks pass', () => {
    const result = resolvePrerequisiteFinding({ ...generic, detail: 'Saved source checks passed',
        resolution: { original_error: 'Missing goalie exposure.' } }, { game_id: generic.game_id, checks: [] });
    expect(result.original_error).toBe('Missing goalie exposure.');
});
