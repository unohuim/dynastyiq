<?php

declare(strict_types=1);

use App\Services\NhlHtmlPbpReportParser;
use App\Services\NhlTierTwoFactAudit;
use App\Services\VerifyNhlHtmlPlayByPlay;

beforeEach(function (): void {
    \Carbon\CarbonImmutable::setTestNow(\Carbon\CarbonImmutable::parse('2026-12-30T12:00:00Z'));
    $this->event = (object) ['id' => 1, 'nhl_game_id' => 2023020090, 'nhl_event_id' => 568,
        'type_desc_key' => 'penalty', 'period' => 2, 'seconds_in_game' => 1321,
        'time_in_period' => '02:01', 'period_type' => 'REG', 'event_owner_team_id' => 1,
        'sort_order' => 10, 'situation_code' => '1331', 'metadata' => []];
    $this->ids = [101, 102, 103, 104, 201, 202, 203, 204];
    $this->shifts = array_map(fn ($id) => (object) ['nhl_player_id' => $id, 'period' => 2,
        'shift_start_seconds' => 1309, 'shift_end_seconds' => 1321], $this->ids);
    $this->accept = fn () => NhlHtmlPbpReportParser::penaltyRosterMatchesExposure($this->event, $this->ids, $this->shifts);
    $this->proof = function (): array {
        $hash = str_repeat('a', 64);
        $source = (object) ['status' => 'available', 'url' => 'https://example.test/PL020090.HTM',
            'details' => json_encode(['report_sha256' => $hash])];
        $roster = array_map(fn ($id) => ['nhl_player_id' => $id, 'team_id' => $id < 200 ? 1 : 2], $this->ids);
        $this->event->metadata = ['html_on_ice' => ['version' => VerifyNhlHtmlPlayByPlay::PARTICIPANT_EVIDENCE_VERSION,
            'game_id' => $this->event->nhl_game_id, 'event_id' => $this->event->id,
            'source_url' => $source->url, 'report_sha256' => $hash, 'roster_fingerprint' => 'jerseys',
            'players' => $roster, 'fingerprint' => VerifyNhlHtmlPlayByPlay::participantFingerprint($this->event)]];
        $method = new ReflectionMethod(NhlTierTwoFactAudit::class, 'confirmedParticipantRoster');
        $game = (object) ['home_team_id' => 1, 'away_team_id' => 2];
        $teams = array_column($roster, 'team_id', 'nhl_player_id');

        return [$method, $source, $game, $teams];
    };
    $this->auditProof = function (): ?array {
        [$method, $source, $game, $teams] = ($this->proof)();
        return $method->invoke(new NhlTierTwoFactAudit(), $this->event, $source, 'jerseys', $teams, $game, $this->shifts);
    };
});

afterEach(function (): void {
    \Carbon\CarbonImmutable::setTestNow();
});

it('accepts the existing pre-stoppage participants ending at the penalty clock', function (): void {
    expect(($this->accept)())->toBeTrue();
});

it('rejects a mixed pre and post whistle roster such as COL NYI event 568', function (): void {
    $this->shifts[0]->shift_start_seconds = 1321;
    $this->shifts[0]->shift_end_seconds = 1376;
    expect(($this->accept)())->toBeFalse();
});

it('rejects a penalty roster containing only incoming players', function (): void {
    foreach ($this->shifts as $shift) {
        $shift->shift_start_seconds = 1321;
        $shift->shift_end_seconds = 1376;
    }
    expect(($this->accept)())->toBeFalse();
});

it('accepts players whose continuous shifts cross the penalty clock', function (): void {
    foreach ($this->shifts as $shift) {
        $shift->shift_end_seconds = 1376;
    }
    expect(($this->accept)())->toBeTrue();
});

it('does not use another period to confirm a penalty roster', function (): void {
    $this->shifts[0]->period = 1;
    expect(($this->accept)())->toBeFalse();
});

it('rejects a selected player without raw shift coverage', function (): void {
    array_pop($this->shifts);
    expect(($this->accept)())->toBeFalse();
});

it('rejects a zero duration shift as pre-stoppage exposure', function (): void {
    $this->shifts[0]->shift_start_seconds = 1321;
    expect(($this->accept)())->toBeFalse();
});

it('rejects reversed shift intervals', function (): void {
    $this->shifts[0]->shift_start_seconds = 1340;
    expect(($this->accept)())->toBeFalse();
});

it('does not borrow a shift that ended before the penalty', function (): void {
    $this->shifts[0]->shift_end_seconds = 1320;
    expect(($this->accept)())->toBeFalse();
});

it('accepts an ending shift even when the same player has a following interval', function (): void {
    $this->shifts[] = (object) ['nhl_player_id' => 101, 'period' => 2, 'shift_start_seconds' => 1321, 'shift_end_seconds' => 1376];
    expect(($this->accept)())->toBeTrue();
});

it('does not change ordinary shot boundary evidence', function (): void {
    $this->event->type_desc_key = 'shot-on-goal';
    $this->shifts = [];
    expect(($this->accept)())->toBeTrue();
});

it('does not change goal boundary evidence', function (): void {
    $this->event->type_desc_key = 'goal';
    $this->shifts = [];
    expect(($this->accept)())->toBeTrue();
});

it('does not change post-stoppage faceoff evidence', function (): void {
    $this->event->type_desc_key = 'faceoff';
    $this->shifts = [];
    expect(($this->accept)())->toBeTrue();
});

it('retains independent evidence for blocked shots', function (): void {
    $this->event->type_desc_key = 'blocked-shot';
    $this->shifts = [];
    expect(($this->accept)())->toBeTrue();
});

it('does not certify penalty evidence with a missing event clock', function (): void {
    $this->event->seconds_in_game = null;
    expect(($this->accept)())->toBeFalse();
});

it('does not certify penalty evidence with an unknown period', function (): void {
    $this->event->period = 0;
    expect(($this->accept)())->toBeFalse();
});

it('does not certify an empty penalty roster', function (): void {
    $this->ids = [];
    expect(($this->accept)())->toBeFalse();
});

it('requires positive preceding exposure for a period-start penalty', function (): void {
    $this->event->seconds_in_game = 1200;
    expect(($this->accept)())->toBeFalse();
});

it('reads existing independently confirmed ending evidence without changing metadata', function (): void {
    $proof = ($this->auditProof)();
    expect(array_keys($proof))->toBe($this->ids);
    expect($this->event->metadata['html_on_ice']['players'])->toHaveCount(8);
});

it('does not let old saved HTML evidence force incoming penalty participants', function (): void {
    $this->shifts[0]->shift_start_seconds = 1321;
    $this->shifts[0]->shift_end_seconds = 1376;
    expect(($this->auditProof)())->toBeNull();
    expect($this->event->metadata['html_on_ice']['players'])->toHaveCount(8);
});

/** Build independent equal-roster report rows without relying on event-unit links. */
function sameClockRosterFixture(): array
{
    $event = new \App\Models\PlayByPlay(['nhl_game_id' => 2023020152, 'nhl_event_id' => '168',
        'period' => 2, 'period_type' => 'REG', 'seconds_in_game' => 2376, 'time_in_period' => '19:36',
        'type_desc_key' => 'shot-on-goal', 'event_owner_team_id' => 1, 'situation_code' => '1331']);
    $event->id = 11;
    $players = array_map(fn ($id) => ['nhl_player_id' => $id, 'team_abbrev' => $id < 200 ? 'TOR' : 'MTL'],
        [101, 102, 103, 104, 201, 202, 203, 204]);
    $row = ['period' => 2, 'time_in_period' => '19:36', 'type' => 'shot-on-goal', 'on_ice_players' => $players];
    $context = ['game' => (object) ['home_team_id' => 1, 'away_team_id' => 2],
        'team_ids' => ['TOR' => 1, 'MTL' => 2], 'jerseys' => collect(),
        'player_ids' => array_combine(array_column($players, 'nhl_player_id'), array_column($players, 'nhl_player_id')),
        'participant_teams' => array_column(array_map(fn ($p) => ['id' => $p['nhl_player_id'], 'team' => $p['nhl_player_id'] < 200 ? 1 : 2], $players), 'team', 'id'),
        'boundary_players' => [2376 => [101 => true]], 'raw_shifts' => [],
        'report_sha256' => str_repeat('a', 64), 'roster_fingerprint' => 'fixture'];

    return [$event, [$row, $row], $context];
}

it('confirms repeated same clock shots when both independent report rosters agree', function (): void {
    [$event, $rows, $context] = sameClockRosterFixture();
    $verifier = (new ReflectionClass(VerifyNhlHtmlPlayByPlay::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod($verifier, 'sameClockRosterAgrees');
    expect($method->invoke($verifier, $event, $rows, 2, $context))->toBeTrue();
});

it('does not depend on player presentation order for equal same clock rosters', function (): void {
    [$event, $rows, $context] = sameClockRosterFixture();
    $rows[1]['on_ice_players'] = array_reverse($rows[1]['on_ice_players']);
    $verifier = (new ReflectionClass(VerifyNhlHtmlPlayByPlay::class))->newInstanceWithoutConstructor();
    expect((new ReflectionMethod($verifier, 'sameClockRosterAgrees'))->invoke($verifier, $event, $rows, 2, $context))->toBeTrue();
});

it('refuses incomplete conflicting or unrelated same clock roster evidence', function (string $mutation): void {
    [$event, $rows, $context] = sameClockRosterFixture();
    match ($mutation) {
        'fewer report events' => array_pop($rows),
        'extra report event' => $rows[] = $rows[0],
        'other clock' => $rows[1]['time_in_period'] = '19:37',
        'other period' => $rows[1]['period'] = 3,
        'other type' => $rows[1]['type'] = 'missed-shot',
        'unresolved player' => $rows[1]['on_ice_players'][0]['nhl_player_id'] = 999,
        'duplicate player' => $rows[1]['on_ice_players'][0] = $rows[1]['on_ice_players'][1],
        'wrong team' => $rows[1]['on_ice_players'][0]['team_abbrev'] = 'MTL',
        'missing player' => array_pop($rows[1]['on_ice_players']),
        'no boundary' => $context['boundary_players'] = [],
        'wrong manpower' => $event->situation_code = '1551',
        'penalty instead' => $event->type_desc_key = 'penalty',
        'shootout' => $event->period_type = 'SO',
    };
    $verifier = (new ReflectionClass(VerifyNhlHtmlPlayByPlay::class))->newInstanceWithoutConstructor();
    expect((new ReflectionMethod($verifier, 'sameClockRosterAgrees'))->invoke($verifier, $event, $rows, 2, $context))->toBeFalse();
})->with(['fewer report events', 'extra report event', 'other clock', 'other period', 'other type',
    'unresolved player', 'duplicate player', 'wrong team', 'missing player', 'no boundary', 'wrong manpower', 'penalty instead', 'shootout']);

it('rejects a penalty report that omits an outgoing player still exposed before the whistle', function (): void {
    $this->shifts[] = (object) ['nhl_player_id' => 105, 'period' => 2,
        'shift_start_seconds' => 1309, 'shift_end_seconds' => 1321];
    expect(($this->accept)())->toBeFalse()->and(($this->auditProof)())->toBeNull();
});

it('does not require a player whose shift only begins after the penalty whistle', function (): void {
    $this->shifts[] = (object) ['nhl_player_id' => 105, 'period' => 2,
        'shift_start_seconds' => 1321, 'shift_end_seconds' => 1340];
    expect(($this->accept)())->toBeTrue();
});

it('matches a hit by both game time sweater identities instead of same clock row order', function (): void {
    $event = (object) ['type_desc_key' => 'hit', 'period' => 2, 'time_in_period' => '03:22',
        'event_owner_team_id' => 1, 'hitting_player_id' => 101, 'hittee_player_id' => 201];
    $row = ['type' => 'hit', 'period' => 2, 'time_in_period' => '3:22', 'team' => 'TOR',
        'description' => 'TOR #10 PLAYER HIT MTL #20 PLAYER, Def. Zone'];
    expect(NhlHtmlPbpReportParser::hitRowMatches($event, $row, ['TOR' => [10 => 101], 'MTL' => [20 => 201]], ['TOR' => 1, 'MTL' => 2]))->toBeTrue();
});

it('rejects hit identity matches with incomplete or conflicting source evidence', function (string $mutation): void {
    $event = (object) ['type_desc_key' => 'hit', 'period' => 2, 'time_in_period' => '03:22',
        'event_owner_team_id' => 1, 'hitting_player_id' => 101, 'hittee_player_id' => 201];
    $row = ['type' => 'hit', 'period' => 2, 'time_in_period' => '3:22', 'team' => 'TOR',
        'description' => 'TOR #10 PLAYER HIT MTL #20 PLAYER, Def. Zone'];
    $players = ['TOR' => [10 => 101], 'MTL' => [20 => 201]];
    match ($mutation) {
        'wrong period' => $row['period'] = 3,
        'wrong clock' => $row['time_in_period'] = '3:23',
        'wrong type' => $row['type'] = 'shot-on-goal',
        'wrong owner' => $event->event_owner_team_id = 2,
        'wrong hitter' => $event->hitting_player_id = 999,
        'wrong recipient' => $event->hittee_player_id = 999,
        'missing recipient' => $event->hittee_player_id = null,
        'unknown sweater' => $players['MTL'] = [],
        'same team' => $row['description'] = 'TOR #10 PLAYER HIT TOR #10 PLAYER',
        'missing description' => $row['description'] = '',
    };
    expect(NhlHtmlPbpReportParser::hitRowMatches($event, $row, $players, ['TOR' => 1, 'MTL' => 2]))->toBeFalse();
})->with(['wrong period', 'wrong clock', 'wrong type', 'wrong owner', 'wrong hitter', 'wrong recipient',
    'missing recipient', 'unknown sweater', 'same team', 'missing description']);

it('uses the same actor identity rule in the event linker for reversed same clock hit rows', function (bool $ambiguous): void {
    $a = new \App\Models\PlayByPlay(['id' => 1, 'nhl_event_id' => '560', 'type_desc_key' => 'hit', 'period' => 2,
        'time_in_period' => '03:22', 'event_owner_team_id' => 1, 'hitting_player_id' => 101, 'hittee_player_id' => 201]);
    $b = new \App\Models\PlayByPlay(['id' => 2, 'nhl_event_id' => '584', 'type_desc_key' => 'hit', 'period' => 2,
        'time_in_period' => '03:22', 'event_owner_team_id' => 1, 'hitting_player_id' => $ambiguous ? 101 : 102, 'hittee_player_id' => 201]);
    $rows = [['type' => 'hit', 'period' => 2, 'time_in_period' => '3:22', 'team' => 'TOR', 'tag' => 'B',
        'description' => 'TOR #'.($ambiguous ? '10' : '11').' PLAYER HIT MTL #20 PLAYER'],
        ['type' => 'hit', 'period' => 2, 'time_in_period' => '3:22', 'team' => 'TOR', 'tag' => 'A',
            'description' => 'TOR #10 PLAYER HIT MTL #20 PLAYER']];
    $linker = (new ReflectionClass(\App\Services\ConnectEventsToUnitShifts::class))->newInstanceWithoutConstructor();
    $matches = (new ReflectionMethod($linker, 'matchedHtmlRows'))->invoke($linker, collect([$a, $b]), $rows,
        ['TOR' => [10 => 101, 11 => 102], 'MTL' => [20 => 201]], ['TOR' => 1, 'MTL' => 2]);
    if ($ambiguous) {
        expect($matches)->toBeEmpty();
    } else {
        expect(array_column(array_values($matches), 'tag'))->toBe(['A', 'B']);
    }
})->with(['unique actors' => false, 'same actors remain ambiguous' => true]);
