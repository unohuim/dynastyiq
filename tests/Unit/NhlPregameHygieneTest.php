<?php

declare(strict_types=1);

use App\Services\NhlPregameHygiene;

beforeEach(function (): void {
    $this->hygiene = new NhlPregameHygiene();
    $this->game = (object) ['nhl_game_id' => 2025020001, 'game_date' => '2025-10-10'];
    $this->parent = (object) ['model_run_id' => 1, 'nhl_team_id' => 10, 'nhl_player_id' => 101];
    $this->observe = function (array &$state, array $data = [], array $references = []): void {
        $this->hygiene->observe($state, 'players', 'l10', 'EV', 'sat_per_60', true, 12.0,
            ['games' => 10, 'sat' => 20, 'toi_seconds' => 6000, ...$data], $this->game, $this->parent, $references);
    };
});

it('keeps an unassessed population unavailable', function (): void {
    $summary = $this->hygiene->summarize([]);
    expect($summary['complete_pct'])->toBeNull()->and($summary['confirmed_pct'])->toBeNull();
});
it('identifies all six operational areas', function (): void {
    expect(array_column($this->hygiene->summarize([])['areas'], 'key'))
        ->toBe(['players', 'teams', 'goalies', 'league', 'rankings', 'travel']);
});
it('verifies a correctly stored per sixty rate', function (): void {
    expect($this->hygiene->quality('sat_per_60', true, 12, ['games' => 10, 'sat' => 20, 'toi_seconds' => 6000]))->toBe('pass');
});
it('rejects a rate computed with the wrong exposure', function (): void {
    expect($this->hygiene->quality('sat_per_60', true, 24, ['games' => 10, 'sat' => 20, 'toi_seconds' => 6000]))->toBe('fail');
});
it('treats a required missing row as an error', function (): void {
    expect($this->hygiene->quality('sat', false, null, ['games' => 10]))->toBe('fail');
});
it('does not certify a window with missing historical facts', function (): void {
    expect($this->hygiene->quality('sat', true, 20, ['games' => 10], true))->toBe('unknown');
});
it('allows an explicitly empty historical window', function (): void {
    expect($this->hygiene->quality('shooting_pct', true, null, ['games' => 0]))->toBe('pass');
});
it('allows a null shooting rate with zero shots', function (): void {
    expect($this->hygiene->quality('shooting_pct', true, null, ['games' => 10, 'sog' => 0]))->toBe('pass');
});
it('allows a null per sixty rate with zero ice time', function (): void {
    expect($this->hygiene->quality('sat_per_60', true, null, ['games' => 10, 'toi_seconds' => 0]))->toBe('pass');
});
it('reports a missing computable rate as a value error', function (): void {
    expect($this->hygiene->quality('sat_per_60', true, null, ['games' => 10, 'toi_seconds' => 6000]))->toBe('fail');
});
it('rejects negative stored counts', function (): void {
    expect($this->hygiene->quality('sat', true, -1, ['games' => 10]))->toBe('fail');
});
it('rejects shooting percentages above one hundred', function (): void {
    expect($this->hygiene->quality('shooting_pct', true, 133, ['games' => 10, 'sog' => 3, 'goals' => 4]))->toBe('fail');
});
it('rejects an impossible stored IPP', function (): void {
    expect($this->hygiene->quality('ipp', true, 133, ['games' => 10]))->toBe('fail');
});
it('does not certify IPP without its retained denominator', function (): void {
    expect($this->hygiene->quality('ipp', true, 50, ['games' => 10]))->toBe('unknown');
});
it('verifies shooting percentages in zero to one hundred units', function (): void {
    expect($this->hygiene->quality('shooting_pct', true, 20, ['games' => 10, 'goals' => 4, 'sog' => 20]))->toBe('pass');
});
it('verifies a team per game rate', function (): void {
    expect($this->hygiene->quality('goals_for_per_game', true, 3.5, ['games' => 10, 'goals_for' => 35]))->toBe('pass');
});
it('checks possession percentages against their counts', function (): void {
    expect($this->hygiene->quality('corsi_pct', true, 60, ['games' => 10, 'corsi_for' => 60, 'corsi_against' => 40]))->toBe('pass');
});
it('separates metric family and strength window dimensions', function (): void {
    $state = []; ($this->observe)($state);
    $cell = $this->hygiene->summarize($state)['areas'][0]['families'][0]['cells'][0];
    expect($cell['window'])->toBe('l10')->and($cell['strength'])->toBe('EV')->and($cell['total'])->toBe(1);
});
it('uses required checks as the denominator including missing reference values', function (): void {
    $state = []; ($this->observe)($state);
    $summary = $this->hygiene->summarize($state);
    expect($summary['total'])->toBe(3)->and($summary['present'])->toBe(1)->and($summary['complete_pct'])->toBe(33.3);
});
it('records missing league and comparison evidence independently', function (): void {
    $state = []; ($this->observe)($state);
    $areas = collect($this->hygiene->summarize($state)['areas'])->keyBy('key');
    expect($areas['league']['present'])->toBe(0)->and($areas['rankings']['present'])->toBe(0);
});
it('retains the owner and game in targeted repair candidates', function (): void {
    $state = []; ($this->observe)($state);
    $candidate = $this->hygiene->summarize($state)['repairs'][0];
    expect($candidate['source_model_id'])->toBe(1)->and($candidate['game_id'])->toBe(2025020001);
});
it('does not enqueue source blocked windows as value repairs', function (): void {
    $state = []; ($this->observe)($state, ['individual_missing_games' => 1]);
    expect($this->hygiene->summarize($state)['repairs'])->toBeEmpty();
});
it('bounds issue examples within each cell', function (): void {
    $state = [];
    foreach (range(1, 8) as $unused) { ($this->observe)($state, ['individual_missing_games' => 1]); }
    expect($this->hygiene->summarize($state)['areas'][0]['families'][0]['cells'][0]['samples'])->toHaveCount(3);
});
it('marks unsupported builder values unavailable without creating repair candidates', function (): void {
    $state = []; $this->hygiene->unsupported($state, 'players', 'l10', 'PP', [], $this->game, $this->parent);
    $summary = $this->hygiene->summarize($state);
    expect($summary['total'])->toBe(5)->and($summary['present'])->toBe(0)->and($summary['unknown'])->toBe(5)
        ->and($summary['repairs'])->toBeEmpty();
});
it('does not conflate stored on ice saves with individual goalie windows', function (): void {
    $state = []; $this->hygiene->unsupported($state, 'goalies', 'l10', 'EV', [], $this->game, $this->parent);
    expect($this->hygiene->summarize($state)['areas'][2]['unknown'])->toBe(3);
});
it('avoids flagging unsupported keys that are now in the builder schema', function (): void {
    $state = []; $this->hygiene->unsupported($state, 'players', 'l10', 'EV', ['toi_share_pct' => null,
        'sat_per_game' => null, 'sog_per_game' => null, 'goals_per_game' => null, 'points_per_game' => null], $this->game, $this->parent);
    expect($this->hygiene->summarize($state)['total'])->toBe(0);
});

it('withholds global coverage when expected participants are unverified', function (): void {
    $state = ['population_unknown' => [2025020001 => true]]; ($this->observe)($state);
    $summary = $this->hygiene->summarize($state);
    expect($summary['population_unknown_games'])->toBe(1)->and($summary['complete_pct'])->toBeNull();
});

it('reports an invalid cutoff or team parent as a known quality error', function (): void {
    $state = []; $this->parent->hygiene_error = 'Snapshot cutoff is after the game start';
    ($this->observe)($state);
    $summary = $this->hygiene->summarize($state);
    expect($summary['areas'][0]['fail'])->toBe(1)
        ->and($summary['areas'][0]['families'][0]['cells'][0]['samples'][0]['cause'])->toBe('Snapshot cutoff is after the game start');
});
