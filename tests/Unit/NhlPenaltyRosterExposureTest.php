<?php

declare(strict_types=1);

use App\Services\NhlHtmlPbpReportParser;
use App\Services\NhlTierTwoFactAudit;
use App\Services\VerifyNhlHtmlPlayByPlay;

beforeEach(function (): void {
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
