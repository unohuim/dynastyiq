<?php

declare(strict_types=1);

use App\Services\NhlPenaltyTimeline;

beforeEach(function (): void {
    $this->play = fn (int $id, string $type, int $second, int $team = 1, array $extra = []) => (object) [
        ...['id' => $id, 'nhl_event_id' => $id, 'type_desc_key' => $type, 'seconds_in_game' => $second,
            'period' => intdiv($second, 1200) + 1, 'period_type' => 'REG', 'sort_order' => $id,
            'event_owner_team_id' => $team, 'strength' => 'EV', 'situation_code' => null,
            'duration' => null, 'penalty_type_code' => null, 'committed_by_player_id' => null, 'metadata' => []], ...$extra];
    $this->penalty = fn (int $id, int $second, int $team = 2, int $minutes = 2, array $extra = []) =>
        ($this->play)($id, 'penalty', $second, $team, [...['duration' => $minutes,
            'penalty_type_code' => $minutes === 5 ? 'MAJ' : 'MIN', 'committed_by_player_id' => 1000 + $id], ...$extra]);
    $this->timeline = fn (array $plays) => new NhlPenaltyTimeline(collect([
        ($this->play)(1, 'period-start', 0), ...$plays,
    ]), 1, 2);
});

it('starts at even strength without an assessed penalty', function (): void {
    expect(($this->timeline)([])->at(1, 30))->toBe('EV');
});

it('keeps a six on five delayed penalty attack at even strength', function (): void {
    $timeline = ($this->timeline)([($this->play)(10, 'goal', 60, 1, ['situation_code' => '1560'])]);
    expect($timeline->forEvent(10)['teams'][1])->toBe('EV')->and($timeline->forEvent(10)['quality'])->toBe('pass');
});

it('starts a power play only after assessment', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60)]);
    expect($timeline->forEvent(10)['teams'][1])->toBe('EV')->and($timeline->at(1, 60))->toBe('PP');
});

it('tracks the penalized team as PK', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60)])->at(2, 61))->toBe('PK');
});

it('retains PK when the penalized side pulls its goalie to restore five skaters', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 1),
        ($this->play)(20, 'shot-on-goal', 72, 1, ['situation_code' => '1550'])]);
    expect($timeline->forEvent(20)['teams'][1])->toBe('PK')->and($timeline->forEvent(20)['quality'])->toBe('pass');
});

it('retains PP when the advantaged side replaces its goalie with an extra attacker', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60),
        ($this->play)(20, 'shot-on-goal', 72, 1, ['situation_code' => '1460'])]);
    expect($timeline->forEvent(20)['teams'][1])->toBe('PP')->and($timeline->forEvent(20)['quality'])->toBe('pass');
});

it('expires a minor at its scheduled clock', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60)]);
    expect($timeline->at(1, 179))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV');
});

it('classifies the goal before releasing a minor and the next faceoff after release', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->play)(20, 'goal', 90),
        ($this->play)(21, 'faceoff', 90)]);
    expect($timeline->forEvent(20)['teams'][1])->toBe('PP')->and($timeline->forEvent(21)['teams'][1])->toBe('EV');
});

it('does not terminate a major on a goal', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 5), ($this->play)(20, 'goal', 90)]);
    expect($timeline->at(1, 91))->toBe('PP')->and($timeline->at(1, 360))->toBe('EV');
});

it('runs both double minor segments consecutively', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 4)]);
    expect($timeline->at(1, 299))->toBe('PP')->and($timeline->at(1, 300))->toBe('EV');
});

it('starts the second double minor segment when a goal ends the first', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 4), ($this->play)(20, 'goal', 90)]);
    expect($timeline->at(1, 209))->toBe('PP')->and($timeline->at(1, 210))->toBe('EV');
});

it('ends the second double minor segment on a second power play goal', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 4), ($this->play)(20, 'goal', 90), ($this->play)(30, 'goal', 100)]);
    expect($timeline->at(1, 100))->toBe('EV');
});

it('retains equal strength for one minor per side at the same stoppage', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 1), ($this->penalty)(11, 60, 2)]);
    expect($timeline->at(1, 61))->toBe('EV')->and($timeline->at(2, 61))->toBe('EV');
});

it('offsets new coincidental minors without erasing an existing power play', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 10), ($this->penalty)(20, 60, 1), ($this->penalty)(21, 60, 2)]);
    expect($timeline->at(1, 61))->toBe('PP')->and($timeline->at(1, 130))->toBe('EV');
});

it('serves the unmatched half of a double minor immediately against an opposing minor', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 4), ($this->penalty)(11, 60, 1)]);
    expect($timeline->at(1, 61))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV');
});

it('offsets matching majors', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 1, 5), ($this->penalty)(11, 60, 2, 5)])->at(1, 61))->toBe('EV');
});

it('leaves complex opposing minor and major combinations unconfirmed', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 1, 2), ($this->penalty)(11, 60, 2, 5)])->at(1, 61))->toBeNull();
});

it('does not turn misconduct minutes into a power play', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 10, ['penalty_type_code' => 'MIS'])])->at(1, 61))->toBe('EV');
});

it('does not turn a game misconduct into a power play', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 0, ['penalty_type_code' => 'GAM'])])->at(1, 61))->toBe('EV');
});

it('delays a third penalty clock until an active slot becomes available', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 0), ($this->penalty)(20, 30), ($this->penalty)(30, 60)]);
    expect($timeline->at(1, 200))->toBe('PP')->and($timeline->at(1, 240))->toBe('EV');
});

it('serves a same-player major before the additional minor', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 2, ['committed_by_player_id' => 7]),
        ($this->penalty)(11, 60, 2, 5, ['committed_by_player_id' => 7])]);
    expect($timeline->at(1, 479))->toBe('PP')->and($timeline->at(1, 480))->toBe('EV');
});

it('handles a bench minor without a named penalized player', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 2, ['committed_by_player_id' => null])])->at(1, 61))->toBe('PP');
});

it('carries penalty time across period boundaries', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 1190)]);
    expect($timeline->at(1, 1250))->toBe('PP')->and($timeline->at(1, 1310))->toBe('EV');
});

it('excludes shootout penalties from normal strength', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 2, ['period_type' => 'SO'])])->at(1, 61))->toBe('EV');
});

it('excludes withdrawn penalty events', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 2, ['withdrawn_at' => '2026-12-04T12:00:00Z'])])->at(1, 61))->toBe('EV');
});

it('does not certify unsupported penalty durations', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 2, 3)])->at(1, 61))->toBeNull();
});

it('does not certify penalties assigned to an unrelated team', function (): void {
    expect(($this->timeline)([($this->penalty)(10, 60, 99)])->at(1, 61))->toBeNull();
});

it('flags disagreement between penalty history and numerical evidence', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->play)(20, 'shot-on-goal', 90, 1, ['situation_code' => '1551'])]);
    expect($timeline->forEvent(20)['quality'])->toBe('unknown');
    expect($timeline->forEvent(20)['issues'])->toContain('penalty_state_manpower_disagreement');
});

it('recovers transient numerical uncertainty at a consistent later faceoff', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->play)(20, 'shot-on-goal', 90, 1, ['situation_code' => '1551']),
        ($this->play)(30, 'faceoff', 180, 1, ['situation_code' => '1551'])]);
    expect($timeline->at(1, 91))->toBeNull()->and($timeline->at(1, 180))->toBe('EV');
});

it('stores boundaries for state changes instead of every ordinary play', function (): void {
    $timeline = ($this->timeline)([($this->play)(10, 'hit', 60), ($this->play)(20, 'shot-on-goal', 90)]);
    expect($timeline->boundaries())->toBe([0]);
});

it('does not start a waived zero-minute delayed minor after a goal', function (): void {
    $timeline = ($this->timeline)([($this->play)(10, 'goal', 60), ($this->penalty)(11, 60, 2, 0)]);
    expect($timeline->at(1, 61))->toBe('EV');
});

it('ends the existing minor before starting the newly assessed delayed minor', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 0), ($this->play)(20, 'goal', 60), ($this->penalty)(21, 60)]);
    expect($timeline->at(1, 179))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV');
});

it('does not fabricate complete history for an empty game', function (): void {
    expect((new NhlPenaltyTimeline(collect(), 1, 2))->at(1, 30))->toBeNull();
});

it('preserves an unknown historical power play instead of silently replacing it with EV', function (): void {
    $timeline = new NhlPenaltyTimeline(collect([($this->play)(10, 'shot-on-goal', 60, 1, ['strength' => 'PP'])]), 1, 2);
    expect($timeline->forEvent(10)['quality'])->toBe('unknown');
});

it('does not certify a timeline without valid distinct game teams', function (): void {
    $timeline = new NhlPenaltyTimeline(collect([($this->play)(1, 'period-start', 0)]), 0, 0);
    expect($timeline->at(0, 30))->toBeNull();
});

it('does not end a minor when the penalized team scores shorthanded', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->play)(20, 'goal', 90, 2)]);
    expect($timeline->at(1, 179))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV');
});

it('does not end a minor for a penalty shot goal', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->play)(20, 'goal', 90, 1,
        ['metadata' => ['is_penalty_shot_attempt' => true]])]);
    expect($timeline->at(1, 179))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV');
});

it('leaves simultaneous third penalty start ordering unconfirmed', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60), ($this->penalty)(11, 60), ($this->penalty)(12, 60)]);
    expect($timeline->at(1, 61))->toBeNull();
});

it('does not impose a normal clock for a penalty shot assessment', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 2, 2, ['desc_key' => 'ps-hooking'])]);
    expect($timeline->at(1, 61))->toBe('EV');
});
