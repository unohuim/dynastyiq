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
    $this->roundedExpiryPlays = fn (): array => [
        ($this->penalty)(970, 3434, 1),
        ($this->penalty)(1002, 3553, 2),
        ($this->play)(999, 'faceoff', 3553, 2, ['sort_order' => 1003, 'situation_code' => '1451',
            'fo_winning_player_id' => 9001, 'fo_losing_player_id' => 9002]),
        ($this->play)(1007, 'shot-on-goal', 3583, 2, ['situation_code' => '0551']),
    ];
});

it('reconciles the CBJ VAN one second expiry using the settled faceoff and confirming play', function (): void {
    $plays = ($this->roundedExpiryPlays)();
    $timeline = ($this->timeline)($plays);
    expect($timeline->at(1, 3552))->toBe('PK')->and($timeline->at(1, 3553))->toBe('PP')
        ->and($timeline->forEvent(999)['quality'])->toBe('pass')
        ->and($timeline->forEvent(1007)['teams'][2])->toBe('PK')
        ->and($timeline->forEvent(1007)['quality'])->toBe('pass')
        ->and($timeline->forEvent(999)['expiry_adjustment'])->toBe([
            'team_id' => 1, 'penalty_player_id' => 1970, 'scheduled_expiry_second' => 3554,
            'effective_expiry_second' => 3553, 'faceoff_event_id' => 999, 'confirmation_event_id' => 1007,
        ])
        ->and($plays[0]->seconds_in_game)->toBe(3434)->and($plays[2]->situation_code)->toBe('1451');
});

it('does not carry the rounded expiry disagreement into subsequent PK attempts', function (): void {
    $plays = ($this->roundedExpiryPlays)();
    $plays[] = ($this->play)(1009, 'blocked-shot', 3586, 2, ['situation_code' => '0551']);
    $plays[] = ($this->play)(1010, 'blocked-shot', 3588, 2, ['situation_code' => '0551']);
    $timeline = ($this->timeline)($plays);
    foreach ([1007, 1009, 1010] as $id) {
        expect($timeline->forEvent($id)['teams'][2])->toBe('PK')
            ->and($timeline->forEvent($id)['quality'])->toBe('pass')
            ->and($timeline->forEvent($id)['issues'])->toBe([]);
    }
});

it('leaves insufficient or conflicting one second expiry evidence unconfirmed', function (string $mutation): void {
    $plays = ($this->roundedExpiryPlays)();
    match ($mutation) {
        'two second gap' => $plays[0]->seconds_in_game = 3435,
        'major' => [$plays[0]->seconds_in_game = 3254, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'successive minor' => $plays[0]->duration = 4,
        'unnamed penalty' => $plays[0]->committed_by_player_id = null,
        'no faceoff winner' => $plays[2]->fo_winning_player_id = null,
        'same faceoff participants' => $plays[2]->fo_losing_player_id = 9001,
        'goalie absent at faceoff' => $plays[2]->situation_code = '0451',
        'confirmation disagrees' => $plays[3]->situation_code = '1551',
        'confirmation absent' => array_pop($plays),
        'another assessment first' => $plays[3]->type_desc_key = 'penalty',
        'goal first' => $plays[3]->type_desc_key = 'goal',
        'different period' => $plays[3]->period = 4,
        'unknown confirmation clock' => $plays[3]->seconds_in_game = null,
        'unrelated confirmation team' => $plays[3]->event_owner_team_id = 99,
    };
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(999))->not->toHaveKey('expiry_adjustment')
        ->and($timeline->forEvent(999)['quality'])->toBe('unknown');
})->with(['two second gap', 'major', 'successive minor', 'unnamed penalty', 'no faceoff winner',
    'same faceoff participants', 'goalie absent at faceoff', 'confirmation disagrees', 'confirmation absent',
    'another assessment first', 'goal first', 'different period', 'unknown confirmation clock', 'unrelated confirmation team']);

it('does not choose between multiple near expiry penalty clocks', function (): void {
    $plays = ($this->roundedExpiryPlays)();
    $plays[] = ($this->penalty)(971, 3434, 2);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(999))->not->toHaveKey('expiry_adjustment');
});

it('preserves unrelated preexisting uncertainty rather than using expiry tolerance to clear it', function (): void {
    $plays = ($this->roundedExpiryPlays)();
    array_unshift($plays, ($this->penalty)(900, 3300, 2, 3));
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(999))->not->toHaveKey('expiry_adjustment')
        ->and($timeline->forEvent(999)['issues'])->toContain('unsupported_penalty_assessment');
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

it('serves an opposing minor and major on their own clocks before the last five minutes', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 1, 2), ($this->penalty)(11, 60, 2, 5)]);
    expect($timeline->at(1, 61))->toBe('EV')->and($timeline->at(1, 180))->toBe('PP')
        ->and($timeline->at(1, 360))->toBe('EV');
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

beforeEach(function (): void {
    $this->exactExpiry = fn (): array => [
        ($this->penalty)(10, 60, 2),
        ($this->play)(20, 'shot-on-goal', 180, 1, ['situation_code' => '1451']),
        ($this->play)(21, 'shot-on-goal', 184, 1, ['situation_code' => '1551']),
    ];
});

it('retains the recorded power play shot at the exact terminal minor expiry', function (): void {
    $timeline = ($this->timeline)(($this->exactExpiry)());
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['teams'][1])->toBe('PP')
        ->and($timeline->forEvent(20)['expiry_endpoint']['scheduled_expiry_second'])->toBe(180);
});

it('does not extend exposure or change the following play for an expiry endpoint', function (): void {
    $timeline = ($this->timeline)(($this->exactExpiry)());
    expect($timeline->at(1, 179))->toBe('PP')->and($timeline->at(1, 180))->toBe('EV')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->forEvent(21)['teams'][1])->toBe('EV');
});

it('does not infer an expiry endpoint without a confirming subsequent play', function (): void {
    $plays = ($this->exactExpiry)();
    array_pop($plays);
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('unknown');
});

it('does not invent an expiry endpoint outside its supported proof', function (string $mutation): void {
    $plays = ($this->exactExpiry)();
    match ($mutation) {
        'early' => $plays[1]->seconds_in_game = 179,
        'late' => $plays[1]->seconds_in_game = 181,
        'unnamed major' => [$plays[0]->duration = 5, $plays[1]->seconds_in_game = 360, $plays[2]->seconds_in_game = 364,
            $plays[0]->penalty_type_code = 'MAJ', $plays[0]->committed_by_player_id = null],
        'successive' => $plays[0]->duration = 4,
        'empty net' => $plays[1]->situation_code = '0451',
        'confirmation conflicts' => $plays[2]->situation_code = '1451',
        'confirmation late' => $plays[2]->seconds_in_game = 241,
        'confirmation wrong period' => $plays[2]->period = 2,
        'confirmation goal' => $plays[2]->type_desc_key = 'goal',
        'confirmation penalty' => $plays[2]->type_desc_key = 'penalty',
        'invalid owner' => $plays[1]->event_owner_team_id = 999,
        'penalty shot' => $plays[1]->metadata = ['is_penalty_shot_attempt' => true],
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['early', 'late', 'unnamed major', 'successive', 'empty net', 'confirmation conflicts',
    'confirmation wrong period', 'confirmation penalty', 'invalid owner', 'penalty shot']);


it('allows neutral stoppages between an expiry endpoint and its confirming play', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[] = ($this->play)(22, 'stoppage', 181);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['expiry_endpoint']['confirmation_event_id'])->toBe(21);
});

it('does not skip a state-changing event to justify an expiry endpoint', function (string $type): void {
    $plays = ($this->exactExpiry)();
    $plays[] = ($this->play)(22, $type, 181, 2, ['duration' => 2, 'penalty_type_code' => 'MIN']);
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['goal', 'penalty', 'period-end']);

it('bounds neutral-stoppage lookahead rather than searching the rest of the game', function (): void {
    $plays = ($this->exactExpiry)();
    foreach ([1, 2, 3, 4] as $offset) {
        $plays[] = ($this->play)(30 + $offset, 'stoppage', 180 + $offset, 1, ['sort_order' => $offset]);
    }
    $plays[2]->seconds_in_game = 185;
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
});

it('leaves simultaneous terminal expiries unconfirmed at a conflicting event', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[] = ($this->penalty)(11, 60, 2);
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
});

it('does not reuse an expired clock for a later event with the same timestamp', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[] = ($this->play)(22, 'shot-on-goal', 180, 1, ['situation_code' => '1551']);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->forEvent(22)['teams'][1])->toBe('EV')
        ->and($timeline->forEvent(22))->not->toHaveKey('expiry_endpoint');
});


it('ends the additional minor rather than an offsetting minor after a four on three goal', function (): void {
    $timeline = ($this->timeline)([
        ($this->penalty)(10, 60, 1), ($this->penalty)(11, 60, 2),
        ($this->penalty)(12, 90, 2),
        ($this->play)(20, 'goal', 100, 1, ['situation_code' => '1341']),
        ($this->play)(21, 'faceoff', 100, 1, ['situation_code' => '1441']),
        ($this->play)(22, 'shot-on-goal', 181, 1, ['situation_code' => '1551']),
    ]);
    expect($timeline->at(1, 99))->toBe('PP')->and($timeline->at(1, 100))->toBe('EV')
        ->and($timeline->at(1, 180))->toBe('EV')->and($timeline->forEvent(22)['quality'])->toBe('pass');
});

it('retains exact-expiry proof across a same-clock neutral stoppage', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[] = ($this->play)(19, 'stoppage', 180, 1, ['situation_code' => '1451']);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['teams'][1])->toBe('PP');
});

it('does not lose exact-expiry confirmation because the next recorded play is after a quiet interval', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[2]->seconds_in_game = 264;
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('pass');
});

it('retains a PP goal at the expiry clock when the following faceoff confirms EV', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[1]->type_desc_key = 'goal';
    $plays[2]->type_desc_key = 'faceoff';
    $plays[2]->seconds_in_game = 180;
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][1])->toBe('PP')
        ->and($timeline->forEvent(21)['teams'][1])->toBe('EV')->and($timeline->at(1, 180))->toBe('EV');
});

it('uses the pre-assessment evidence of a subsequent minor to confirm an expired interval', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[2] = ($this->penalty)(21, 183, 2, 2, ['situation_code' => '1551']);
    $plays[] = ($this->play)(22, 'faceoff', 183, 1, ['situation_code' => '1451']);
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('pass');
});

it('serves the unique stacked minor selected by a settled five on four faceoff', function (): void {
    $plays = [($this->penalty)(10, 60, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(11, 60, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(12, 60, 1), ($this->penalty)(13, 60, 1),
        ($this->penalty)(14, 60, 2), ($this->penalty)(15, 60, 2),
        ($this->play)(20, 'faceoff', 60, 2, ['situation_code' => '1541', 'fo_winning_player_id' => 21, 'fo_losing_player_id' => 22])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->at(1, 61))->toBe('PK')->and($timeline->at(1, 181))->toBe('PK')
        ->and($timeline->at(1, 300))->toBe('EV');
});

it('does not guess an offset selection without a settled faceoff', function (): void {
    $plays = [($this->penalty)(10, 60, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(11, 60, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(12, 60, 1), ($this->penalty)(13, 60, 1),
        ($this->penalty)(14, 60, 2), ($this->penalty)(15, 60, 2),
        ($this->play)(20, 'shot-on-goal', 61, 2, ['situation_code' => '1541'])];
    expect(($this->timeline)($plays)->at(1, 181))->toBe('EV');
});

it('serves only the major differential for opposing penalties in the final five minutes', function (int $minorMinutes, int $expiry): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 3400, 1, $minorMinutes), ($this->penalty)(11, 3400, 2, 5)]);
    expect($timeline->at(1, 3401))->toBe('PP')->and($timeline->at(1, $expiry - 1))->toBe('PP')
        ->and($timeline->at(1, $expiry))->toBe('EV');
})->with(['minor versus major' => [2, 3580], 'double minor versus major' => [4, 3460]]);

it('does not release a major differential on a power play goal', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 3400, 1), ($this->penalty)(11, 3400, 2, 5),
        ($this->play)(20, 'goal', 3420, 1, ['situation_code' => '1451'])]);
    expect($timeline->at(1, 3421))->toBe('PP')->and($timeline->at(1, 3580))->toBe('EV');
});

it('keeps multi-player opposing minor and major combinations unconfirmed', function (): void {
    $timeline = ($this->timeline)([($this->penalty)(10, 60, 1), ($this->penalty)(11, 60, 1), ($this->penalty)(12, 60, 2, 5)]);
    expect($timeline->at(1, 61))->toBeNull();
});

it('accepts a normal following goal as evidence that the minor had expired', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[2]->type_desc_key = 'goal';
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('pass');
});

it('does not use a penalty shot goal as expiry confirmation', function (): void {
    $plays = ($this->exactExpiry)();
    $plays[2]->type_desc_key = 'goal';
    $plays[2]->metadata = ['is_penalty_shot_attempt' => true];
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('unknown');
});

it('keeps a same clock assessment expiry faceoff separate from positive duration exposure', function (): void {
    $plays = [($this->penalty)(10, 875, 1),
        ($this->penalty)(20, 995, 2, 2, ['situation_code' => '1541']),
        ($this->play)(21, 'faceoff', 995, 2, ['situation_code' => '1441', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'blocked-shot', 1036, 2, ['situation_code' => '1451'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['teams'][1])->toBe('PK')->and($timeline->forEvent(21)['teams'][1])->toBe('EV')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->forEvent(22)['quality'])->toBe('pass')
        ->and($timeline->at(1, 994))->toBe('PK')->and($timeline->at(1, 995))->toBe('PP')
        ->and($timeline->forEvent(21)['assessment_expiry_endpoint']['assessment_event_id'])->toBe(20)
        ->and($plays[0]->seconds_in_game)->toBe(875)->and($plays[1]->seconds_in_game)->toBe(995);
});

it('does not infer a same clock assessment expiry sequence without its complete evidence', function (string $mutation): void {
    $plays = [($this->penalty)(10, 875, 1),
        ($this->penalty)(20, 995, 2, 2, ['situation_code' => '1541']),
        ($this->play)(21, 'faceoff', 995, 2, ['situation_code' => '1441', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'blocked-shot', 1036, 2, ['situation_code' => '1451'])];
    match ($mutation) {
        'expiry not same second' => $plays[0]->seconds_in_game = 874,
        'expired major' => [$plays[0]->seconds_in_game = 695, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'successive minor' => $plays[0]->duration = 4,
        'unnamed expired player' => $plays[0]->committed_by_player_id = null,
        'unnamed assessed player' => $plays[1]->committed_by_player_id = null,
        'new major' => [$plays[1]->duration = 5, $plays[1]->penalty_type_code = 'MAJ'],
        'same penalized team' => $plays[1]->event_owner_team_id = 1,
        'wrong assessment state' => $plays[1]->situation_code = '1551',
        'faceoff later' => $plays[2]->seconds_in_game = 996,
        'faceoff other period' => $plays[2]->period = 2,
        'faceoff not four on four' => $plays[2]->situation_code = '1551',
        'empty net' => $plays[2]->situation_code = '0441',
        'missing faceoff winner' => $plays[2]->fo_winning_player_id = null,
        'same faceoff players' => $plays[2]->fo_losing_player_id = 5001,
        'missing confirmation' => array_pop($plays),
        'confirmation disagrees' => $plays[3]->situation_code = '1441',
        'confirmation other period' => $plays[3]->period = 2,
        'confirmation too late' => $plays[3]->seconds_in_game = 1116,
        'intervening assessment' => $plays[3]->type_desc_key = 'penalty',
        'intervening goal' => $plays[3]->type_desc_key = 'goal',
        'preexisting uncertainty' => array_unshift($plays, ($this->penalty)(5, 10, 1, 3)),
        'other active clock' => array_unshift($plays, ($this->penalty)(6, 900, 1)),
        'multiple expiries' => array_unshift($plays, ($this->penalty)(6, 875, 1)),
        'multiple assessments' => array_splice($plays, 2, 0, [($this->penalty)(23, 995, 2)]),
        'invalid faceoff owner' => $plays[2]->event_owner_team_id = 999,
        'invalid confirmation owner' => $plays[3]->event_owner_team_id = 999,
        'confirmation penalty shot' => [$plays[3]->type_desc_key = 'shot-on-goal', $plays[3]->metadata = ['is_penalty_shot_attempt' => true]],
        'overtime sequence' => array_walk($plays, function ($play): void { $play->period = 4; }),
    };
    expect(($this->timeline)($plays)->forEvent(21))->not->toHaveKey('assessment_expiry_endpoint');
})->with(['expiry not same second', 'expired major', 'successive minor', 'unnamed expired player',
    'unnamed assessed player', 'new major', 'same penalized team', 'wrong assessment state', 'faceoff later',
    'faceoff other period', 'faceoff not four on four', 'empty net', 'missing faceoff winner', 'same faceoff players',
    'missing confirmation', 'confirmation disagrees', 'confirmation other period', 'confirmation too late',
    'intervening assessment', 'intervening goal', 'preexisting uncertainty', 'other active clock',
    'multiple expiries', 'multiple assessments', 'invalid faceoff owner', 'invalid confirmation owner',
    'confirmation penalty shot', 'overtime sequence']);

it('supports ordinary nonterminal plays at an exact minor expiry without moving exposure', function (string $type): void {
    $plays = [($this->penalty)(10, 60, 2),
        ($this->play)(20, $type, 180, 1, ['situation_code' => '1451']),
        ($this->play)(30, 'shot-on-goal', 185, 1, ['situation_code' => '1551'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][1])->toBe('PP')
        ->and($timeline->at(1, 180))->toBe('EV');
})->with(['giveaway', 'takeaway', 'hit']);

it('confirms a same second chain of ordinary plays at a minor expiry', function (string $type): void {
    $plays = [($this->penalty)(10, 60, 2),
        ($this->play)(20, $type, 180, 1, ['situation_code' => '1451']),
        ($this->play)(21, 'stoppage', 180, 1, ['situation_code' => '1451']),
        ($this->play)(22, 'faceoff', 180, 1, ['situation_code' => '1451']),
        ($this->play)(30, 'shot-on-goal', 185, 1, ['situation_code' => '1551'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(22)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['expiry_endpoint']['confirmation_event_id'])->toBe(30)
        ->and($timeline->at(1, 180))->toBe('EV');
})->with(['shot-on-goal', 'missed-shot', 'blocked-shot']);

it('does not skip a conflicting same second play to prove an expiry endpoint', function (): void {
    $plays = [($this->penalty)(10, 60, 2),
        ($this->play)(20, 'shot-on-goal', 180, 1, ['situation_code' => '1451']),
        ($this->play)(21, 'faceoff', 180, 1, ['situation_code' => '1541']),
        ($this->play)(30, 'shot-on-goal', 185, 1, ['situation_code' => '1551'])];
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('unknown');
});

it('serves a named minor and opposing major alongside a separate earlier minor', function (): void {
    $plays = [($this->penalty)(10, 1599, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(20, 1713, 2, 2, ['committed_by_player_id' => 200, 'situation_code' => '1541']),
        ($this->penalty)(21, 1713, 1, 5, ['committed_by_player_id' => 101, 'situation_code' => '1541']),
        ($this->play)(22, 'faceoff', 1713, 2, ['situation_code' => '1431', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(30, 'goal', 1744, 2, ['situation_code' => '1441']),
        ($this->play)(31, 'faceoff', 1744, 1, ['situation_code' => '1441'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(22)['quality'])->toBe('pass')->and($timeline->at(1, 1713))->toBe('PK')
        ->and($timeline->at(1, 1719))->toBe('EV')->and($timeline->forEvent(30)['quality'])->toBe('pass')
        ->and($timeline->at(1, 1833))->toBe('PK')->and($timeline->at(1, 2013))->toBe('EV');
});

it('keeps mixed assessments beside an existing clock unconfirmed without independent proof', function (string $mutation): void {
    $plays = [($this->penalty)(10, 1599, 1, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(20, 1713, 2, 2, ['committed_by_player_id' => 200, 'situation_code' => '1541']),
        ($this->penalty)(21, 1713, 1, 5, ['committed_by_player_id' => 101, 'situation_code' => '1541']),
        ($this->play)(22, 'faceoff', 1713, 2, ['situation_code' => '1431', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002])];
    match ($mutation) {
        'same player' => $plays[2]->committed_by_player_id = 100,
        'unnamed earlier player' => $plays[0]->committed_by_player_id = null,
        'unnamed faceoff winner' => $plays[3]->fo_winning_player_id = null,
        'wrong faceoff population' => $plays[3]->situation_code = '1441',
        'later faceoff' => $plays[3]->seconds_in_game = 1714,
        'successive earlier minor' => $plays[0]->duration = 4,
    };
    expect(($this->timeline)($plays)->forEvent(22)['quality'])->toBe('unknown');
})->with(['same player', 'unnamed earlier player', 'unnamed faceoff winner', 'wrong faceoff population', 'later faceoff', 'successive earlier minor']);

it('confirms an exact expiry event after another independently known terminal clock expires', function (): void {
    $plays = [($this->penalty)(10, 843, 2), ($this->penalty)(11, 863, 1),
        ($this->play)(20, 'missed-shot', 963, 2, ['situation_code' => '1441']),
        ($this->play)(21, 'missed-shot', 963, 2, ['situation_code' => '1441']),
        ($this->play)(30, 'hit', 1002, 1, ['situation_code' => '1551'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(21)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['teams'][1])->toBe('EV')->and($timeline->at(1, 963))->toBe('PK')
        ->and($timeline->at(1, 983))->toBe('EV')->and($timeline->forEvent(30)['quality'])->toBe('pass');
});

it('does not use a subsequent expiry to confirm an endpoint with successive unknown or conflicting evidence', function (string $mutation): void {
    $plays = [($this->penalty)(10, 843, 2), ($this->penalty)(11, 863, 1),
        ($this->play)(20, 'missed-shot', 963, 2, ['situation_code' => '1441']),
        ($this->play)(30, 'hit', 1002, 1, ['situation_code' => '1551'])];
    match ($mutation) {
        'successive segment' => $plays[1]->duration = 4,
        'unnamed clock' => $plays[1]->committed_by_player_id = null,
        'conflicting confirmation' => $plays[3]->situation_code = '1541',
        'missing confirmation' => array_pop($plays),
    };
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('unknown');
})->with(['successive segment', 'unnamed clock', 'conflicting confirmation', 'missing confirmation']);

it('does not release the later minor when the goal and faceoff confirm a just expired five on three clock', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $penalized = $homeScores ? 2 : 1;
    $goalCode = $homeScores ? '1351' : '1531';
    $nextCode = $homeScores ? '1451' : '1541';
    $plays = [($this->penalty)(10, 681, $penalized), ($this->penalty)(11, 770, $penalized),
        ($this->play)(20, 'goal', 802, $owner, ['situation_code' => $goalCode]),
        ($this->play)(21, 'faceoff', 802, $owner, ['situation_code' => $nextCode, 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'hit', 814, $penalized, ['situation_code' => $nextCode])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->at($owner, 802))->toBe('PP')
        ->and($timeline->at($owner, 889))->toBe('PP')->and($timeline->at($owner, 890))->toBe('EV')
        ->and($timeline->forEvent(20)['goal_expiry_endpoint']['penalty_player_id'])->toBe(1010)
        ->and($plays[0]->seconds_in_game)->toBe(681)->and($plays[1]->seconds_in_game)->toBe(770);
})->with(['home scores' => true, 'away scores' => false]);

it('does not infer a just expired goal release without all five on three transition evidence', function (string $mutation): void {
    $plays = [($this->penalty)(10, 681, 2), ($this->penalty)(11, 770, 2),
        ($this->play)(20, 'goal', 802, 1, ['situation_code' => '1351']),
        ($this->play)(21, 'faceoff', 802, 1, ['situation_code' => '1451', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'hit', 814, 2, ['situation_code' => '1451'])];
    match ($mutation) {
        'two seconds late' => $plays[0]->seconds_in_game = 680,
        'expired major' => [$plays[0]->seconds_in_game = 501, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'unnamed expired player' => $plays[0]->committed_by_player_id = null,
        'unnamed remaining player' => $plays[1]->committed_by_player_id = null,
        'remaining major' => [$plays[1]->duration = 5, $plays[1]->penalty_type_code = 'MAJ'],
        'successive remaining minor' => $plays[1]->duration = 4,
        'five on four goal' => $plays[2]->situation_code = '1451',
        'empty net goal' => $plays[2]->situation_code = '0351',
        'penalty shot goal' => $plays[2]->metadata = ['is_penalty_shot_attempt' => true],
        'later faceoff' => $plays[3]->seconds_in_game = 803,
        'faceoff missing winner' => $plays[3]->fo_winning_player_id = null,
        'faceoff same players' => $plays[3]->fo_losing_player_id = 5001,
        'even strength faceoff' => $plays[3]->situation_code = '1551',
        'missing confirmation' => array_pop($plays),
        'late confirmation' => $plays[4]->seconds_in_game = 891,
        'confirmation disagrees' => $plays[4]->situation_code = '1551',
        'intervening assessment' => $plays[4]->type_desc_key = 'penalty',
        'confirmation different period' => $plays[4]->period = 2,
        'earlier uncertainty' => array_unshift($plays, ($this->penalty)(5, 10, 1, 3)),
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('goal_expiry_endpoint');
})->with(['two seconds late', 'expired major', 'unnamed expired player', 'unnamed remaining player',
    'remaining major', 'successive remaining minor', 'five on four goal', 'empty net goal', 'penalty shot goal',
    'later faceoff', 'faceoff missing winner', 'faceoff same players', 'even strength faceoff',
    'missing confirmation', 'late confirmation', 'confirmation disagrees', 'intervening assessment',
    'confirmation different period', 'earlier uncertainty']);


it('preserves the supported four on four goal at a one second rounded opposing minor expiry', function (bool $homeExpired): void {
    $expired = $homeExpired ? 1 : 2;
    $remaining = $homeExpired ? 2 : 1;
    $code = $homeExpired ? '1451' : '1541';
    $plays = [($this->penalty)(10, 1167, $expired), ($this->penalty)(11, 1261, $remaining),
        ($this->play)(20, 'goal', 1288, $remaining, ['situation_code' => '1441', 'scoring_player_id' => 5003, 'goalie_in_net_player_id' => 5004]),
        ($this->play)(21, 'faceoff', 1288, $expired, ['situation_code' => '1441', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'shot-on-goal', 1311, $expired, ['situation_code' => $code])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['teams'][$remaining])->toBe('EV')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')
        ->and($timeline->forEvent(22)['quality'])->toBe('pass')
        ->and($timeline->at($remaining, 1287))->toBe('EV')
        ->and($timeline->at($remaining, 1288))->toBe('PK')
        ->and($timeline->at($remaining, 1380))->toBe('PK')
        ->and($timeline->at($remaining, 1381))->toBe('EV')
        ->and($timeline->forEvent(20)['expiry_adjustment']['scheduled_expiry_second'])->toBe(1287)
        ->and($timeline->forEvent(20)['expiry_adjustment']['effective_expiry_second'])->toBe(1288)
        ->and(serialize($plays))->toBe($original);
})->with(['home expiry' => true, 'away expiry' => false]);

it('does not extend an opposing minor from incomplete or conflicting rounded goal evidence', function (string $mutation): void {
    $plays = [($this->penalty)(10, 1167, 1), ($this->penalty)(11, 1261, 2),
        ($this->play)(20, 'goal', 1288, 2, ['situation_code' => '1441', 'scoring_player_id' => 5003, 'goalie_in_net_player_id' => 5004]),
        ($this->play)(21, 'faceoff', 1288, 1, ['situation_code' => '1441', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(22, 'shot-on-goal', 1311, 1, ['situation_code' => '1451'])];
    match ($mutation) {
        'two second gap' => $plays[0]->seconds_in_game = 1166,
        'unnamed expired player' => $plays[0]->committed_by_player_id = null,
        'expired major' => [$plays[0]->seconds_in_game = 987, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'successive expired minor' => $plays[0]->duration = 4,
        'remaining major' => [$plays[1]->duration = 5, $plays[1]->penalty_type_code = 'MAJ'],
        'successive remaining minor' => $plays[1]->duration = 4,
        'unnamed remaining player' => $plays[1]->committed_by_player_id = null,
        'missing scorer' => $plays[2]->scoring_player_id = null,
        'missing goalie' => $plays[2]->goalie_in_net_player_id = null,
        'empty net' => $plays[2]->situation_code = '0441',
        'five on five' => $plays[2]->situation_code = '1551',
        'penalty shot' => $plays[2]->metadata = ['is_penalty_shot_attempt' => true],
        'not a goal' => $plays[2]->type_desc_key = 'shot-on-goal',
        'missing faceoff winner' => $plays[3]->fo_winning_player_id = null,
        'same faceoff players' => $plays[3]->fo_losing_player_id = 5001,
        'faceoff different clock' => $plays[3]->seconds_in_game = 1289,
        'faceoff different period' => $plays[3]->period = 3,
        'faceoff disagrees' => $plays[3]->situation_code = '1451',
        'missing confirmation' => array_pop($plays),
        'late confirmation' => $plays[4]->seconds_in_game = 1350,
        'confirmation disagrees' => $plays[4]->situation_code = '1551',
        'intervening penalty' => $plays[4]->type_desc_key = 'penalty',
        'confirmation different period' => $plays[4]->period = 3,
        'unrelated confirmation team' => $plays[4]->event_owner_team_id = 99,
        'earlier uncertainty' => array_unshift($plays, ($this->penalty)(5, 10, 1, 3)),
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_adjustment');
})->with(['two second gap', 'unnamed expired player', 'expired major', 'successive expired minor',
    'remaining major', 'successive remaining minor', 'unnamed remaining player', 'missing scorer', 'missing goalie',
    'empty net', 'five on five', 'penalty shot', 'not a goal', 'missing faceoff winner', 'same faceoff players',
    'faceoff different clock', 'faceoff different period', 'faceoff disagrees', 'missing confirmation',
    'late confirmation', 'confirmation disagrees', 'intervening penalty', 'confirmation different period',
    'unrelated confirmation team', 'earlier uncertainty']);


it('preserves the remaining minor at an exact five on three expiry followed by another assessment', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $other = $homeScores ? 2 : 1;
    $three = $homeScores ? '1351' : '1531';
    $four = $homeScores ? '1451' : '1541';
    $plays = [($this->penalty)(10, 2961, $other), ($this->penalty)(11, 3053, $other),
        ($this->play)(20, 'goal', 3081, $owner, ['situation_code' => $three]),
        ($this->play)(21, 'faceoff', 3081, $other, ['situation_code' => $four, 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->penalty)(22, 3102, $other, 2, ['situation_code' => $four]),
        ($this->play)(23, 'faceoff', 3102, $other, ['situation_code' => $three, 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(24, 'missed-shot', 3135, $owner, ['situation_code' => $three])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(21)['quality'])->toBe('pass')
        ->and($timeline->forEvent(24)['quality'])->toBe('pass')
        ->and($timeline->forEvent(20)['goal_expiry_endpoint']['scheduled_expiry_second'])->toBe(3081)
        ->and($timeline->forEvent(20)['goal_expiry_endpoint']['confirmation_penalty_event_id'])->toBe(22)
        ->and($timeline->at($owner, 3081))->toBe('PP')->and($timeline->at($owner, 3221))->toBe('PP')
        ->and($timeline->at($owner, 3222))->toBe('EV')->and(serialize($plays))->toBe($original);
})->with(['home scores' => true, 'away scores' => false]);

it('rejects unsupported intervening assessment evidence at a five on three goal expiry', function (string $mutation): void {
    $plays = [($this->penalty)(10, 2961, 2), ($this->penalty)(11, 3053, 2),
        ($this->play)(20, 'goal', 3081, 1, ['situation_code' => '1351']),
        ($this->play)(21, 'faceoff', 3081, 2, ['situation_code' => '1451', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->penalty)(22, 3102, 2, 2, ['situation_code' => '1451']),
        ($this->play)(23, 'faceoff', 3102, 2, ['situation_code' => '1351', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002]),
        ($this->play)(24, 'missed-shot', 3135, 1, ['situation_code' => '1351'])];
    match ($mutation) {
        'assessed major' => [$plays[4]->duration = 5, $plays[4]->penalty_type_code = 'MAJ'],
        'double minor' => $plays[4]->duration = 4,
        'unnamed assessment' => $plays[4]->committed_by_player_id = null,
        'same penalized player' => $plays[4]->committed_by_player_id = 1011,
        'opposing assessment' => $plays[4]->event_owner_team_id = 1,
        'assessment wrong population' => $plays[4]->situation_code = '1551',
        'assessment not after goal' => $plays[4]->seconds_in_game = 3081,
        'assessment after remaining expiry' => $plays[4]->seconds_in_game = 3174,
        'second faceoff missing' => $plays[5]->type_desc_key = 'hit',
        'second faceoff later' => $plays[5]->seconds_in_game = 3103,
        'second faceoff missing winner' => $plays[5]->fo_winning_player_id = null,
        'second faceoff same players' => $plays[5]->fo_losing_player_id = 5001,
        'second faceoff disagrees' => $plays[5]->situation_code = '1451',
        'second faceoff different period' => $plays[5]->period = 4,
        'missing confirmation' => array_pop($plays),
        'late confirmation' => $plays[6]->seconds_in_game = 3163,
        'confirmation disagrees' => $plays[6]->situation_code = '1451',
        'confirmation after remaining expiry' => $plays[6]->seconds_in_game = 3174,
        'another assessment' => $plays[6]->type_desc_key = 'penalty',
        'goal confirmation' => $plays[6]->type_desc_key = 'goal',
        'unknown confirmation team' => $plays[6]->event_owner_team_id = 99,
        'unknown history' => array_unshift($plays, ($this->penalty)(5, 10, 1, 3)),
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('goal_expiry_endpoint');
})->with(['assessed major', 'double minor', 'unnamed assessment', 'same penalized player', 'opposing assessment',
    'assessment wrong population', 'assessment not after goal', 'assessment after remaining expiry', 'second faceoff missing',
    'second faceoff later', 'second faceoff missing winner', 'second faceoff same players', 'second faceoff disagrees',
    'second faceoff different period', 'missing confirmation', 'late confirmation', 'confirmation disagrees',
    'confirmation after remaining expiry', 'another assessment', 'goal confirmation', 'unknown confirmation team', 'unknown history']);


it('keeps a named shorthanded empty net goal at its terminal minor expiry without extending exposure', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $code = $homeScores ? '0641' : '1460';
    $plays = [($this->penalty)(10, 3354, $owner),
        ($this->play)(20, 'goal', 3474, $owner, ['situation_code' => $code, 'scoring_player_id' => 5003]),
        ($this->play)(21, 'faceoff', 3474, $owner, ['situation_code' => '1551', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][$owner])->toBe('PK')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->at($owner, 3473))->toBe('PK')
        ->and($timeline->at($owner, 3474))->toBe('EV')->and(serialize($plays))->toBe($original);
})->with(['home scores' => true, 'away scores' => false]);

it('rejects incomplete shorthanded empty net expiry goal evidence', function (string $mutation): void {
    $plays = [($this->penalty)(10, 3354, 1),
        ($this->play)(20, 'goal', 3474, 1, ['situation_code' => '0641', 'scoring_player_id' => 5003]),
        ($this->play)(21, 'faceoff', 3474, 1, ['situation_code' => '1551', 'fo_winning_player_id' => 5001, 'fo_losing_player_id' => 5002])];
    match ($mutation) {
        'unknown scorer' => $plays[1]->scoring_player_id = null,
        'reported opposing goalie' => $plays[1]->goalie_in_net_player_id = 5004,
        'late goal' => $plays[1]->seconds_in_game = 3475,
        'major' => [$plays[0]->seconds_in_game = 3174, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'unnamed penalty' => $plays[0]->committed_by_player_id = null,
        'successive minor' => $plays[0]->duration = 4,
        'missing faceoff player' => $plays[2]->fo_winning_player_id = null,
        'same faceoff players' => $plays[2]->fo_losing_player_id = 5001,
        'later faceoff' => $plays[2]->seconds_in_game = 3475,
        'faceoff empty net' => $plays[2]->situation_code = '0651',
        'no faceoff' => array_pop($plays),
        'earlier uncertainty' => array_unshift($plays, ($this->penalty)(5, 10, 2, 3)),
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['unknown scorer', 'reported opposing goalie', 'late goal', 'major', 'unnamed penalty', 'successive minor',
    'missing faceoff player', 'same faceoff players', 'later faceoff', 'faceoff empty net', 'no faceoff', 'earlier uncertainty']);


it('retains the named four on three overtime winner at a terminal minor expiry', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $other = $homeScores ? 2 : 1;
    $plays = [($this->penalty)(10, 3586, $other),
        ($this->play)(20, 'goal', 3706, $owner, ['period_type' => 'OT', 'situation_code' => $homeScores ? '1341' : '1431',
            'scoring_player_id' => 5001, 'goalie_in_net_player_id' => 5002]),
        ($this->play)(21, 'period-end', 3706, 0, ['period_type' => 'OT', 'situation_code' => '1331']),
        ($this->play)(22, 'game-end', 3706, 0, ['period_type' => 'OT', 'situation_code' => '0440'])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][$owner])->toBe('PP')
        ->and($timeline->at($owner, 3705))->toBe('PP')->and($timeline->at($owner, 3706))->toBe('EV')
        ->and($timeline->forEvent(20)['expiry_endpoint']['confirmation_event_id'])->toBe(22)
        ->and(serialize($plays))->toBe($original);
})->with(['home scores' => true, 'away scores' => false]);

it('rejects unsupported overtime expiry winners instead of treating all four on three goals as verified', function (string $case): void {
    $plays = [($this->penalty)(10, 3586, 2),
        ($this->play)(20, 'goal', 3706, 1, ['period_type' => 'OT', 'situation_code' => '1341', 'scoring_player_id' => 5001, 'goalie_in_net_player_id' => 5002]),
        ($this->play)(21, 'period-end', 3706, 0, ['period_type' => 'OT', 'situation_code' => '1331']),
        ($this->play)(22, 'game-end', 3706, 0, ['period_type' => 'OT', 'situation_code' => '0440'])];
    match ($case) {
        'late goal' => $plays[1]->seconds_in_game = 3707,
        'unknown scorer' => $plays[1]->scoring_player_id = null,
        'unknown goalie' => $plays[1]->goalie_in_net_player_id = null,
        'not overtime' => $plays[1]->period_type = 'REG',
        'ordinary shot' => $plays[1]->type_desc_key = 'shot-on-goal',
        'penalty shot' => $plays[1]->metadata = ['is_penalty_shot_attempt' => true],
        'five on four' => $plays[1]->situation_code = '1451',
        'empty net' => $plays[1]->situation_code = '0341',
        'wrong owner' => $plays[1]->event_owner_team_id = 2,
        'unnamed minor' => $plays[0]->committed_by_player_id = null,
        'major' => [$plays[0]->seconds_in_game = 3406, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'successive minor' => $plays[0]->duration = 4,
        'missing end' => array_pop($plays),
        'late period marker' => $plays[2]->seconds_in_game = 3707,
        'different period marker' => $plays[2]->period = 3,
        'missing period marker' => $plays[2]->type_desc_key = 'stoppage',
        'unsettled period marker' => $plays[2]->situation_code = '1341',
        'unsettled game marker' => $plays[3]->situation_code = '0340',
        'later play' => $plays[] = ($this->play)(23, 'hit', 3707, 1, ['period_type' => 'OT', 'situation_code' => '1331']),
        'earlier uncertainty' => array_unshift($plays, ($this->penalty)(5, 10, 1, 3)),
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['late goal', 'unknown scorer', 'unknown goalie', 'not overtime', 'ordinary shot', 'penalty shot',
    'five on four', 'empty net', 'wrong owner', 'unnamed minor', 'major', 'successive minor', 'missing end',
    'late period marker', 'different period marker', 'missing period marker', 'unsettled period marker',
    'unsettled game marker', 'later play', 'earlier uncertainty']);

it('keeps a named bench minor running after the other minor expires at a five on three goal', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $opponent = $homeScores ? 2 : 1;
    $plays = [($this->penalty)(10, 2238, $opponent),
        ($this->penalty)(11, 2350, $opponent, 2, ['penalty_type_code' => 'BEN', 'committed_by_player_id' => null,
            'metadata' => ['details' => ['servedByPlayerId' => 2000]]]),
        ($this->play)(20, 'goal', 2358, $owner, ['situation_code' => $homeScores ? '1351' : '1531']),
        ($this->play)(21, 'faceoff', 2358, $owner, ['situation_code' => $homeScores ? '1451' : '1541',
            'fo_winning_player_id' => 4000, 'fo_losing_player_id' => 5000]),
        ($this->play)(22, 'shot-on-goal', 2366, $opponent, ['situation_code' => $homeScores ? '1451' : '1541'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->at($owner, 2366))->toBe('PP')
        ->and($timeline->at($owner, 2469))->toBe('PP')->and($timeline->at($owner, 2470))->toBe('EV')
        ->and($timeline->forEvent(20)['goal_expiry_endpoint']['continuing_penalty_player_id'])->toBe(2000);
})->with([true, false]);

it('does not invent a bench server from missing or malformed provider identity', function (mixed $server): void {
    $plays = [($this->penalty)(10, 2238), ($this->penalty)(11, 2350, 2, 2,
        ['penalty_type_code' => 'BEN', 'committed_by_player_id' => null, 'metadata' => ['details' => ['servedByPlayerId' => $server]]]),
        ($this->play)(20, 'goal', 2358, 1, ['situation_code' => '1351']),
        ($this->play)(21, 'faceoff', 2358, 1, ['situation_code' => '1451', 'fo_winning_player_id' => 4000, 'fo_losing_player_id' => 5000]),
        ($this->play)(22, 'hit', 2366, 1, ['situation_code' => '1451'])];
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('goal_expiry_endpoint');
})->with([[null], [0], [-1], ['2000'], [[]], [true]]);

it('selects a unique stacked minor with the same numerical population when a goalie is pulled', function (bool $homePenalized): void {
    $team = $homePenalized ? 1 : 2;
    $other = $homePenalized ? 2 : 1;
    $plays = [($this->penalty)(10, 60, $team, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(11, 60, $team, 2, ['committed_by_player_id' => 100]),
        ($this->penalty)(12, 60, $team), ($this->penalty)(13, 60, $team),
        ($this->penalty)(14, 60, $other), ($this->penalty)(15, 60, $other),
        ($this->play)(20, 'faceoff', 60, $other, ['situation_code' => $homePenalized ? '0641' : '1460',
            'fo_winning_player_id' => 21, 'fo_losing_player_id' => 22])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->at($team, 181))->toBe('PK')
        ->and($timeline->at($team, 300))->toBe('EV');
})->with([true, false]);

it('confirms a named empty net turnover exactly at expiry without extending exposure', function (bool $homeAttacks): void {
    $owner = $homeAttacks ? 1 : 2;
    $opponent = $homeAttacks ? 2 : 1;
    $plays = [($this->penalty)(10, 3402, $opponent),
        ($this->play)(20, 'giveaway', 3522, $owner, ['nhl_player_id' => 6000, 'situation_code' => $homeAttacks ? '1460' : '0641']),
        ($this->play)(21, 'goal', 3525, $opponent, ['scoring_player_id' => 7000, 'goalie_in_net_player_id' => null,
            'situation_code' => $homeAttacks ? '1560' : '0651'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20))->toHaveKey('expiry_endpoint')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->at($owner, 3522))->toBe('EV');
})->with([true, false]);

it('rejects incomplete or conflicting empty net turnover expiry proof', function (string $case): void {
    $plays = [($this->penalty)(10, 3402, 2),
        ($this->play)(20, 'giveaway', 3522, 1, ['nhl_player_id' => 6000, 'situation_code' => '1460']),
        ($this->play)(21, 'goal', 3525, 2, ['scoring_player_id' => 7000, 'goalie_in_net_player_id' => null, 'situation_code' => '1560'])];
    match ($case) {
        'no turnover actor' => $plays[1]->nhl_player_id = null,
        'no scorer' => $plays[2]->scoring_player_id = null,
        'goalie present' => $plays[2]->goalie_in_net_player_id = 8000,
        'wrong scorer team' => $plays[2]->event_owner_team_id = 1,
        'late goal' => $plays[2]->seconds_in_game = 3528,
        'different period' => $plays[2]->period = 2,
        'wrong settled population' => $plays[2]->situation_code = '1551',
        'not expiry' => $plays[1]->seconds_in_game = 3523,
        'unnamed minor' => $plays[0]->committed_by_player_id = null,
        'successive minor' => $plays[0]->duration = 4,
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['no turnover actor', 'no scorer', 'goalie present', 'wrong scorer team', 'late goal', 'different period',
    'wrong settled population', 'not expiry', 'unnamed minor', 'successive minor']);

it('keeps a final second named restart even strength without inventing a replacement for the pulled goalie', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $code = $homeScores ? '0551' : '1550';
    $plays = [($this->play)(10, 'goal', 3599, $owner, ['scoring_player_id' => 6000, 'goalie_in_net_player_id' => null,
        'situation_code' => $homeScores ? '0651' : '1560']),
        ($this->play)(11, 'faceoff', 3599, $owner, ['situation_code' => $code, 'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000]),
        ($this->play)(12, 'period-end', 3600, 0, ['period' => 3, 'situation_code' => $code]),
        ($this->play)(13, 'game-end', 3600, 0, ['period' => 3, 'situation_code' => $code])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(11)['quality'])->toBe('pass')->and($timeline->forEvent(11)['teams'][$owner])->toBe('EV')
        ->and($timeline->at($owner, 3599))->toBe('EV')->and(serialize($plays))->toBe($original);
})->with([true, false]);

it('does not infer a final empty net restart from incomplete goal or terminal evidence', function (string $case): void {
    $plays = [($this->play)(10, 'goal', 3599, 2, ['scoring_player_id' => 6000, 'goalie_in_net_player_id' => null, 'situation_code' => '1560']),
        ($this->play)(11, 'faceoff', 3599, 2, ['situation_code' => '1550', 'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000]),
        ($this->play)(12, 'period-end', 3600, 0, ['period' => 3, 'situation_code' => '1550']),
        ($this->play)(13, 'game-end', 3600, 0, ['period' => 3, 'situation_code' => '1550'])];
    match ($case) {
        'no scorer' => $plays[0]->scoring_player_id = null,
        'goalie present' => $plays[0]->goalie_in_net_player_id = 9000,
        'different goal clock' => $plays[0]->seconds_in_game = 3598,
        'wrong goal population' => $plays[0]->situation_code = '1551',
        'penalty shot' => $plays[0]->metadata = ['is_penalty_shot_attempt' => true],
        'wrong goal team' => $plays[0]->event_owner_team_id = 1,
        'not a goal' => $plays[0]->type_desc_key = 'shot-on-goal',
        'no winner' => $plays[1]->fo_winning_player_id = null,
        'same faceoff players' => $plays[1]->fo_losing_player_id = 7000,
        'unrelated owner' => $plays[1]->event_owner_team_id = 99,
        'wrong faceoff clock' => $plays[1]->seconds_in_game = 3598,
        'wrong faceoff period' => $plays[1]->period = 2,
        'missing end marker' => array_pop($plays),
        'wrong end code' => $plays[2]->situation_code = '1551',
        'wrong end clock' => $plays[2]->seconds_in_game = 3601,
        'wrong end period' => $plays[2]->period = 2,
        'team owned marker' => $plays[3]->event_owner_team_id = 1,
        'later play' => $plays[] = ($this->play)(14, 'hit', 3600, 1, ['period' => 3, 'situation_code' => '1551']),
        'outstanding minor' => array_unshift($plays, ($this->penalty)(5, 3500, 1)),
    };
    $state = ($this->timeline)($plays)->forEvent(11);
    if ($case === 'outstanding minor') {
        expect($state['quality'])->toBe('pass')->and($state['teams'][1])->toBe('PK');
    } else {
        expect($state['quality'])->toBe('unknown');
    }
})->with(['no scorer', 'goalie present', 'different goal clock', 'wrong goal population', 'penalty shot', 'wrong goal team',
    'not a goal', 'no winner', 'same faceoff players', 'unrelated owner', 'wrong faceoff clock', 'wrong faceoff period',
    'missing end marker', 'wrong end code', 'wrong end clock', 'wrong end period', 'team owned marker', 'later play', 'outstanding minor']);

it('recognizes a named expiry turnover when the penalized team has pulled its goalie', function (bool $homeAttacks): void {
    $owner = $homeAttacks ? 1 : 2;
    $opponent = $homeAttacks ? 2 : 1;
    $plays = [($this->penalty)(10, 3416, $opponent),
        ($this->play)(20, 'giveaway', 3536, $owner, ['nhl_player_id' => 6000, 'situation_code' => $homeAttacks ? '0551' : '1550']),
        ($this->play)(21, 'blocked-shot', 3538, $opponent, ['shooting_player_id' => 7000, 'situation_code' => $homeAttacks ? '0651' : '1560'])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20))->toHaveKey('expiry_endpoint')
        ->and($timeline->forEvent(21)['quality'])->toBe('pass')->and($timeline->at($owner, 3536))->toBe('EV');
})->with([true, false]);

it('requires a named settled attempt and its correct empty net population after an expiry turnover', function (string $case): void {
    $plays = [($this->penalty)(10, 3416, 2),
        ($this->play)(20, 'giveaway', 3536, 1, ['nhl_player_id' => 6000, 'situation_code' => '0551']),
        ($this->play)(21, 'blocked-shot', 3538, 2, ['shooting_player_id' => 7000, 'situation_code' => '0651'])];
    match ($case) {
        'unknown shooter' => $plays[2]->shooting_player_id = null,
        'unknown turnover actor' => $plays[1]->nhl_player_id = null,
        'wrong population' => $plays[2]->situation_code = '1560',
        'no ordinary attempt' => $plays[2]->type_desc_key = 'hit',
        'later confirmation' => $plays[2]->seconds_in_game = 3542,
        'intervening penalty' => $plays[2]->type_desc_key = 'penalty',
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['unknown shooter', 'unknown turnover actor', 'wrong population', 'no ordinary attempt', 'later confirmation', 'intervening penalty']);

it('retains an equal skater empty net goal minor when the next assessment and named four on four play prove it', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $other = $homeScores ? 2 : 1;
    $plays = [($this->penalty)(10, 2578, $other),
        ($this->play)(20, 'goal', 2650, $owner, ['scoring_player_id' => 5000, 'goalie_in_net_player_id' => null,
            'situation_code' => $homeScores ? '0551' : '1550']),
        ($this->penalty)(21, 2650, $owner),
        ($this->play)(22, 'faceoff', 2650, $other, ['situation_code' => '1441', 'fo_winning_player_id' => 6000, 'fo_losing_player_id' => 7000]),
        ($this->play)(23, 'shot-on-goal', 2663, $owner, ['shooting_player_id' => 8000, 'situation_code' => '1441'])];
    $original = serialize($plays);
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['teams'][$owner])->toBe('PP')->and($timeline->forEvent(22)['quality'])->toBe('pass')
        ->and($timeline->at($owner, 2663))->toBe('EV')->and($timeline->at($owner, 2698))->toBe('PK')
        ->and($timeline->at($owner, 2770))->toBe('EV')->and($timeline->forEvent(20)['minor_continuation']['expiry_second'])->toBe(2698)
        ->and(serialize($plays))->toBe($original);
})->with([true, false]);

it('does not infer an equal skater goal continuation without the complete named source sequence', function (string $case): void {
    $plays = [($this->penalty)(10, 2578, 2),
        ($this->play)(20, 'goal', 2650, 1, ['scoring_player_id' => 5000, 'goalie_in_net_player_id' => null, 'situation_code' => '0551']),
        ($this->penalty)(21, 2650, 1),
        ($this->play)(22, 'faceoff', 2650, 2, ['situation_code' => '1441', 'fo_winning_player_id' => 6000, 'fo_losing_player_id' => 7000]),
        ($this->play)(23, 'shot-on-goal', 2663, 1, ['shooting_player_id' => 8000, 'situation_code' => '1441'])];
    match ($case) {
        'unknown scorer' => $plays[1]->scoring_player_id = null,
        'goalie present' => $plays[1]->goalie_in_net_player_id = 9000,
        'unequal skaters' => $plays[1]->situation_code = '1451',
        'unknown old player' => $plays[0]->committed_by_player_id = null,
        'major' => [$plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
        'successive minor' => $plays[0]->duration = 4,
        'no assessment' => $plays[2]->type_desc_key = 'hit',
        'opposing assessment' => $plays[2]->event_owner_team_id = 2,
        'unknown new player' => $plays[2]->committed_by_player_id = null,
        'later assessment' => $plays[2]->seconds_in_game = 2651,
        'different assessment period' => $plays[2]->period = 2,
        'penalty shot assessment' => $plays[2]->desc_key = 'ps-hooking',
        'no faceoff winner' => $plays[3]->fo_winning_player_id = null,
        'same faceoff players' => $plays[3]->fo_losing_player_id = 6000,
        'wrong faceoff population' => $plays[3]->situation_code = '1451',
        'later faceoff' => $plays[3]->seconds_in_game = 2651,
        'different faceoff period' => $plays[3]->period = 2,
        'missing ordinary confirmation' => array_pop($plays),
        'no shooter' => $plays[4]->shooting_player_id = null,
        'late ordinary confirmation' => $plays[4]->seconds_in_game = 2699,
        'wrong confirmation population' => $plays[4]->situation_code = '1551',
        'different confirmation period' => $plays[4]->period = 2,
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('minor_continuation');
})->with(['unknown scorer', 'goalie present', 'unequal skaters', 'unknown old player', 'major', 'successive minor',
    'no assessment', 'opposing assessment', 'unknown new player', 'later assessment', 'different assessment period',
    'penalty shot assessment', 'no faceoff winner', 'same faceoff players', 'wrong faceoff population', 'later faceoff',
    'different faceoff period', 'missing ordinary confirmation', 'no shooter', 'late ordinary confirmation',
    'wrong confirmation population', 'different confirmation period']);

it('preserves a power play empty net scoring event at its exact terminal minor expiry', function (bool $homeScores): void {
    $owner = $homeScores ? 1 : 2;
    $other = $homeScores ? 2 : 1;
    $plays = [($this->penalty)(10, 3385, $other),
        ($this->play)(20, 'goal', 3505, $owner, ['situation_code' => $homeScores ? '1460' : '0641',
            'scoring_player_id' => 5000, 'goalie_in_net_player_id' => 6000]),
        ($this->play)(21, 'faceoff', 3505, $owner, ['situation_code' => '1551', 'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][$owner])->toBe('PP')
        ->and($timeline->at($owner, 3505))->toBe('EV')->and($timeline->forEvent(20))->toHaveKey('expiry_endpoint');
})->with([true, false]);

it('requires settled named draw evidence for an empty net scoring expiry', function (string $case): void {
    $plays = [($this->penalty)(10, 3385, 2),
        ($this->play)(20, 'goal', 3505, 1, ['situation_code' => '1460', 'scoring_player_id' => 5000, 'goalie_in_net_player_id' => 6000]),
        ($this->play)(21, 'faceoff', 3505, 1, ['situation_code' => '1551', 'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000])];
    match ($case) {
        'no scorer' => $plays[1]->scoring_player_id = null,
        'no defending goalie' => $plays[1]->goalie_in_net_player_id = null,
        'no winner' => $plays[2]->fo_winning_player_id = null,
        'same players' => $plays[2]->fo_losing_player_id = 7000,
        'late draw' => $plays[2]->seconds_in_game = 3506,
        'wrong draw population' => $plays[2]->situation_code = '1451',
        'different period' => $plays[2]->period = 2,
        'wrong draw owner' => $plays[2]->event_owner_team_id = 99,
        'major clock' => [$plays[0]->seconds_in_game = 3205, $plays[0]->duration = 5, $plays[0]->penalty_type_code = 'MAJ'],
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['no scorer', 'no defending goalie', 'no winner', 'same players', 'late draw', 'wrong draw population',
    'different period', 'wrong draw owner', 'major clock']);

it('uses a named following empty net attempt to settle a terminal expiry faceoff', function (bool $homePP): void {
    $owner = $homePP ? 1 : 2;
    $penalized = $homePP ? 2 : 1;
    $plays = [($this->penalty)(10, 3370, $penalized),
        ($this->play)(20, 'faceoff', 3490, $penalized, ['situation_code' => $homePP ? '1451' : '1541',
            'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000]),
        ($this->play)(21, 'missed-shot', 3515, $penalized, ['situation_code' => $homePP ? '0651' : '1560', 'shooting_player_id' => 5000])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][$owner])->toBe('PP')
        ->and($timeline->at($owner, 3490))->toBe('EV')->and($timeline->forEvent(21)['quality'])->toBe('pass');
})->with([true, false]);

it('does not settle a faceoff expiry from an unnamed or conflicting empty net attempt', function (string $case): void {
    $plays = [($this->penalty)(10, 3370, 2),
        ($this->play)(20, 'faceoff', 3490, 2, ['situation_code' => '1451', 'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000]),
        ($this->play)(21, 'missed-shot', 3515, 2, ['situation_code' => '0651', 'shooting_player_id' => 5000])];
    match ($case) {
        'no winner' => $plays[1]->fo_winning_player_id = null,
        'same players' => $plays[1]->fo_losing_player_id = 7000,
        'no shooter' => $plays[2]->shooting_player_id = null,
        'late attempt' => $plays[2]->seconds_in_game = 3551,
        'different period' => $plays[2]->period = 2,
        'wrong owner' => $plays[2]->event_owner_team_id = 99,
        'no settled population' => $plays[2]->situation_code = '0641',
        'intervening assessment' => $plays[2]->type_desc_key = 'penalty',
    };
    expect(($this->timeline)($plays)->forEvent(20))->not->toHaveKey('expiry_endpoint');
})->with(['no winner', 'same players', 'no shooter', 'late attempt', 'different period', 'wrong owner', 'no settled population', 'intervening assessment']);

it('settles a stale period start population from its immediate same clock named even strength draw', function (): void {
    $plays = [($this->penalty)(10, 1080, 2),
        ($this->play)(20, 'period-start', 1200, 0, ['period' => 2, 'situation_code' => '1541']),
        ($this->play)(21, 'faceoff', 1200, 1, ['period' => 2, 'situation_code' => '1551',
            'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000])];
    $timeline = ($this->timeline)($plays);
    expect($timeline->forEvent(20)['quality'])->toBe('pass')->and($timeline->forEvent(20)['teams'][1])->toBe('EV')
        ->and($plays[1]->situation_code)->toBe('1541');
});

it('retains uncertainty when an opening period population has no settled named draw', function (string $case): void {
    $plays = [($this->penalty)(10, 1080, 2),
        ($this->play)(20, 'period-start', 1200, 0, ['period' => 2, 'situation_code' => '1541']),
        ($this->play)(21, 'faceoff', 1200, 1, ['period' => 2, 'situation_code' => '1551',
            'fo_winning_player_id' => 7000, 'fo_losing_player_id' => 8000])];
    match ($case) {
        'no winner' => $plays[2]->fo_winning_player_id = null,
        'same players' => $plays[2]->fo_losing_player_id = 7000,
        'late draw' => $plays[2]->seconds_in_game = 1201,
        'wrong draw period' => $plays[2]->period = 3,
        'wrong owner' => $plays[2]->event_owner_team_id = 99,
        'no faceoff' => $plays[2]->type_desc_key = 'hit',
        'not settled' => $plays[2]->situation_code = '1451',
    };
    expect(($this->timeline)($plays)->forEvent(20)['quality'])->toBe('unknown');
})->with(['no winner', 'same players', 'late draw', 'wrong draw period', 'wrong owner', 'no faceoff', 'not settled']);
