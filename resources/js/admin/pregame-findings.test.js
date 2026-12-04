import { expect, it } from 'vitest';
import { blockerFindings, errorFindings, findingSeason, findingTargets } from './pregame-findings';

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
