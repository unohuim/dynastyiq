<?php

declare(strict_types=1);

use App\Services\NhlPbpEventNormalizer;

beforeEach(function (): void {
    $this->normalizer = new NhlPbpEventNormalizer();
    $this->unit = fn (string $type, int $start, int $end, int $team = 1) => (object) [
        'unit_type' => $type, 'team_id' => $team, 'start_game_seconds' => $start, 'end_game_seconds' => $end,
    ];
    $this->goalie = ($this->unit)('G', 0, 1200);
    $this->event = fn (array $extra = []) => (object) [...['seconds_in_game' => 90, 'type_desc_key' => 'goal',
        'strength' => 'PP', 'event_owner_team_id' => 1], ...$extra];
    $this->units = [($this->unit)('PP', 30, 90), ($this->unit)('F', 90, 1200)];
});

it('assigns a power play ending goal to the preceding team state', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, $this->units))->toBe(89);
});

it('assigns the opposing goalies penalty kill state before the same boundary', function (): void {
    $units = [($this->unit)('PK', 30, 90), ($this->unit)('F', 90, 1200)];
    expect($this->normalizer->exposureSecond(($this->event)(['event_owner_team_id' => 2]), $this->goalie, $units))->toBe(89);
});

it('keeps the following faceoff in the new strength at the same clock', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['type_desc_key' => 'faceoff', 'strength' => 'EV']), $this->goalie, $this->units))->toBe(90);
});

it('counts a penalty assessment before its newly starting manpower interval', function (): void {
    $units = [($this->unit)('F', 0, 90), ($this->unit)('PK', 90, 1200)];
    expect($this->normalizer->exposureSecond(($this->event)(['type_desc_key' => 'penalty', 'strength' => 'EV']), $this->goalie, $units))->toBe(89);
});

it('keeps a later same-clock power play event in its already matching state', function (): void {
    $units = [($this->unit)('F', 0, 90), ($this->unit)('PP', 90, 1200)];
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, $units))->toBe(90);
});

it('does not choose a majority when simultaneous skater strengths conflict', function (): void {
    $units = [...$this->units, ($this->unit)('PK', 30, 90), ($this->unit)('PP', 30, 90)];
    expect($this->normalizer->teamStrengthAt($units, 1, 89))->toBeNull();
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, $units))->toBe(90);
});

it('does not invent a preceding strength when no skaters were recorded', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, []))->toBe(90);
});

it('never borrows the other teams preceding strength', function (): void {
    $units = [($this->unit)('PP', 30, 90, 2), ($this->unit)('F', 90, 1200)];
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, $units))->toBe(90);
});

it('leaves unknown event strength uncorrected', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['strength' => null]), $this->goalie, $this->units))->toBe(90);
});

it('leaves an unknown event owner uncorrected', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['event_owner_team_id' => null]), $this->goalie, $this->units))->toBe(90);
});

it('uses PP from the owning teams perspective', function (): void {
    expect($this->normalizer->teamEventStrength(($this->event)(), 1))->toBe('PP');
});

it('inverts PP to PK for the opposing team', function (): void {
    expect($this->normalizer->teamEventStrength(($this->event)(), 2))->toBe('PK');
});

it('inverts PK to PP for the opposing team', function (): void {
    expect($this->normalizer->teamEventStrength(($this->event)(['strength' => 'PK']), 2))->toBe('PP');
});

it('retains even strength from either teams perspective', function (): void {
    expect($this->normalizer->teamEventStrength(($this->event)(['strength' => 'EV']), 2))->toBe('EV');
});

it('includes the ending goalie for a stoppage at that goalies raw shift end', function (): void {
    $goalie = ($this->unit)('G', 0, 90);
    expect($this->normalizer->exposureSecond(($this->event)(), $goalie, $this->units))->toBe(89);
});

it('does not use the ending goalie shift for the following faceoff', function (): void {
    $goalie = ($this->unit)('G', 0, 90);
    expect($this->normalizer->exposureSecond(($this->event)(['type_desc_key' => 'faceoff']), $goalie, $this->units))->toBe(90);
});

it('keeps a replacement goalie starting at a stoppage out of the preceding goal', function (): void {
    $goalie = ($this->unit)('G', 90, 1200);
    expect($this->normalizer->exposureSecond(($this->event)(), $goalie, $this->units))->toBe(89);
});

it('preserves an existing skater ending-link interpretation', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['type_desc_key' => 'shot-on-goal']), $this->units[0], $this->units))->toBe(89);
});

it('handles a period ending without moving time before zero', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['seconds_in_game' => 0, 'type_desc_key' => 'period-end']), $this->goalie, []))->toBe(0);
});

it('keeps internal shifts with the same strength on the current second', function (): void {
    $units = [($this->unit)('PP', 30, 90), ($this->unit)('PP', 90, 1200)];
    expect($this->normalizer->exposureSecond(($this->event)(), $this->goalie, $units))->toBe(90);
});

it('does not move an ordinary event inside a continuous matching interval', function (): void {
    expect($this->normalizer->exposureSecond(($this->event)(['seconds_in_game' => 60]), $this->goalie, $this->units))->toBe(60);
});

it('ignores goalie units when determining skater consensus', function (): void {
    expect($this->normalizer->teamStrengthAt([...$this->units, $this->goalie], 1, 89))->toBe('PP');
});

it('requires valid recorded manpower to agree before applying a boundary interpretation', function (): void {
    $event = ($this->event)(['situation_code' => '1551']);
    expect($this->normalizer->exposureSecond($event, $this->goalie, $this->units, 1, 2))->toBe(90);
});

it('validates numerical manpower separately from a pulled goalie', function (): void {
    $event = ($this->event)(['situation_code' => '0451']);
    expect($this->normalizer->exposureSecond($event, $this->goalie, $this->units, 1, 2))->toBe(89);
});

it('keeps a confirmed EV shot before a same clock penalty in the goalies EV interval', function (): void {
    $goalie = (object) [...(array) $this->goalie, 'period' => 1];
    $units = [($this->unit)('F', 0, 90), ($this->unit)('PK', 90, 1200)];
    $event = ($this->event)(['type_desc_key' => 'shot-on-goal', 'period' => 1, 'strength' => 'EV', 'situation_code' => '1551']);
    expect($this->normalizer->exposureSecond($event, $goalie, $units, 1, 2))->toBe(89);
});

it('keeps the following confirmed PK shot at the current second', function (): void {
    $goalie = (object) [...(array) $this->goalie, 'period' => 1];
    $units = [($this->unit)('F', 0, 90), ($this->unit)('PK', 90, 1200)];
    $event = ($this->event)(['type_desc_key' => 'shot-on-goal', 'period' => 1, 'strength' => 'PK',
        'metadata' => ['penalty_state' => ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass']]]);
    expect($this->normalizer->exposureSecond($event, $goalie, $units, 1, 2))->toBe(90);
});

it('does not borrow a nonterminal shot boundary from a different period', function (): void {
    $goalie = (object) [...(array) $this->goalie, 'period' => 2];
    $event = ($this->event)(['type_desc_key' => 'shot-on-goal', 'period' => 1, 'situation_code' => '1451']);
    expect($this->normalizer->exposureSecond($event, $goalie, $this->units, 1, 2))->toBe(90);
});

it('does not choose a previous nonterminal strength when skater evidence conflicts', function (): void {
    $goalie = (object) [...(array) $this->goalie, 'period' => 1];
    $units = [...$this->units, ($this->unit)('PK', 30, 90)];
    $event = ($this->event)(['type_desc_key' => 'shot-on-goal', 'period' => 1, 'situation_code' => '1451']);
    expect($this->normalizer->exposureSecond($event, $goalie, $units, 1, 2))->toBe(90);
});


it('uses an identity-bound scheduled-expiry proof for a faceoff ending exposure', function (): void {
    $event = ($this->event)(['id' => 20, 'type_desc_key' => 'faceoff', 'metadata' => [
        'penalty_state' => ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
            'expiry_endpoint' => ['event_id' => 20, 'scheduled_expiry_second' => 90, 'confirmation_event_id' => 21]],
    ]]);
    expect($this->normalizer->usesEndingExposure($event))->toBeTrue()
        ->and($this->normalizer->exposureSecond($event, $this->goalie, $this->units))->toBe(89);
});

it('rejects stale foreign or malformed ending-exposure proof', function (string $mutation): void {
    $state = ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
        'expiry_endpoint' => ['event_id' => 20, 'scheduled_expiry_second' => 90, 'confirmation_event_id' => 21]];
    match ($mutation) {
        'version' => $state['version'] = 'old',
        'unknown' => $state['quality'] = 'unknown',
        'event' => $state['expiry_endpoint']['event_id'] = 99,
        'clock' => $state['expiry_endpoint']['scheduled_expiry_second'] = 89,
        'zero confirmation' => $state['expiry_endpoint']['confirmation_event_id'] = 0,
        'negative confirmation' => $state['expiry_endpoint']['confirmation_event_id'] = -2,
        'string confirmation' => $state['expiry_endpoint']['confirmation_event_id'] = '21',
        'missing proof' => $state['expiry_endpoint'] = [],
    };
    $event = ($this->event)(['id' => 20, 'type_desc_key' => 'faceoff', 'metadata' => ['penalty_state' => $state]]);
    expect($this->normalizer->usesEndingExposure($event))->toBeFalse()
        ->and($this->normalizer->exposureSecond($event, $this->goalie, $this->units))->toBe(90);
})->with(['version', 'unknown', 'event', 'clock', 'zero confirmation', 'negative confirmation', 'string confirmation', 'missing proof']);


it('does not reuse saved endpoint proof when current reconstruction is unknown', function (): void {
    $event = ($this->event)(['id' => 20, 'type_desc_key' => 'faceoff', 'metadata' => [
        'penalty_state' => ['version' => \App\Services\NhlPenaltyTimeline::VERSION, 'quality' => 'pass',
            'expiry_endpoint' => ['event_id' => 20, 'scheduled_expiry_second' => 90, 'confirmation_event_id' => 21]],
    ]]);
    expect($this->normalizer->usesEndingExposure($event, ['quality' => 'unknown']))->toBeFalse();
});
