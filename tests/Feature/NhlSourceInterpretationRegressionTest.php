<?php

declare(strict_types=1);

use App\Models\Player;
use App\Services\ImportNhlHtmlToiShifts;
use App\Services\ImportNhlShifts;
use App\Services\NhlPenaltyTimeline;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo('2026-12-31 04:00:00 UTC');
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    $this->recorded = json_decode(file_get_contents(__DIR__.'/../Fixtures/nhl-source-reconciliation.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->prepareShift = function (int $gameId = 2023021013): array {
        $case = $this->recorded['shifts'][$gameId];
        DB::table('nhl_games')->insert(['nhl_game_id' => $gameId, 'season_id' => substr((string) $gameId, 0, 4).((int) substr((string) $gameId, 0, 4) + 1),
            'game_type' => 2, 'game_state' => 'OFF', 'game_date' => '2024-03-09', 'game_dow' => 'Sat', 'game_month' => 'Mar',
            'home_team_id' => $case['home']['id'], 'away_team_id' => $case['away']['id'],
            'home_team_abbrev' => $case['home']['abbrev'], 'away_team_abbrev' => $case['away']['abbrev']]);
        [$first, $last] = explode(' ', $case['name'], 2);
        Player::create(['nhl_id' => $case['player'], 'first_name' => $first, 'last_name' => $last, 'full_name' => $case['name'],
            'position' => $case['target']['is_goalie'] ? 'G' : 'C', 'pos_type' => $case['target']['is_goalie'] ? 'G' : 'F']);
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => $gameId, ...$case['box'], 'position' => $case['target']['is_goalie'] ? 'G' : 'C']);
        Http::fake(['https://api.nhle.com/stats/rest/en/shiftcharts*' => Http::response(['data' => $case['raw']])]);
        $this->reportRows = $case['reports'];
        $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(fn () => [
            'rows' => $this->reportRows, 'reports' => ['toiHome' => ['url' => 'https://www.nhl.com/report.HTM', 'sha256' => str_repeat('a', 64)]],
        ]);

        return $case;
    };
    $this->assertRecordedShift = function (int $id): void {
        $case = ($this->prepareShift)($id);
        app(ImportNhlShifts::class)->import((string) $id);
        $expected = collect($case['reports'])->map(fn ($r) => [$r['period'], $r['shift_start_seconds'], $r['shift_end_seconds']])->sort()->values()->all();
        $actual = DB::table('nhl_shifts')->where('nhl_game_id', $id)->get()->map(fn ($r) => [$r->period, $r->shift_start_seconds, $r->shift_end_seconds])->sort()->values()->all();
        expect($actual)->toBe($expected)
            ->and((int) DB::table('nhl_game_summaries')->where('nhl_game_id', $id)->value('toi'))->toBe($case['target']['toi']);
        if ($case['expect_toi_reconciliation'] ?? true) {
            $this->assertDatabaseHas('nhl_game_source_statuses', ['nhl_game_id' => $id, 'source' => 'html-toi', 'reason' => 'tv_th_reconciliation']);
        }
    };
    $this->assertRecordedPenalty = function (int $id): void {
        $case = $this->recorded['penalties'][$id];
        $plays = collect($case['events'])->map(fn ($p) => (object) $p);
        $original = serialize($plays);
        $timeline = new NhlPenaltyTimeline($plays, $case['home'], $case['away']);
        $event = $plays->firstWhere('id', $case['target']);
        expect($timeline->forEvent($case['target'])['quality'])->toBe('pass')
            ->and($timeline->forEvent($case['target'])['teams'][$event->event_owner_team_id])->toBe($case['expected'])
            ->and(serialize($plays))->toBe($original);
    };
    $this->persistRecordedPenalty = function (int $id): void {
        $c = $this->recorded['penalties'][$id];
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20232024', 'game_type' => 2,
            'game_date' => '2024-01-06', 'game_dow' => 'Sat', 'game_month' => 'Jan',
            'home_team_id' => $c['home'], 'away_team_id' => $c['away'], 'home_team_abbrev' => 'HOME', 'away_team_abbrev' => 'AWAY']);
        foreach (array_chunk($c['events'], 50) as $page) {
            DB::table('play_by_plays')->insert(array_map(fn ($p) => [...$p, 'metadata' => json_encode($p['metadata']),
                'created_at' => now(), 'updated_at' => now()], $page));
        }
        NhlPenaltyTimeline::reconcileGame($id);
    };
    $this->prepareManpower = function (): void {
        ($this->persistRecordedPenalty)(2024020894);
        DB::table('nhl_games')->where('nhl_game_id', 2024020894)->update([
            'season_id' => '20242025', 'home_team_abbrev' => 'DET', 'away_team_abbrev' => 'MIN',
        ]);
        foreach ($this->recorded['manpower']['boxes'] as $box) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => 2024020894, ...$box]);
        }
        foreach ($this->recorded['manpower']['raw'] as $row) {
            unset($row['id']);
            DB::table('nhl_shifts')->insert($row);
        }
        $this->manpowerReports = $this->recorded['manpower']['report_rows'];
        $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(fn () => [
            'rows' => $this->manpowerReports, 'reports' => $this->recorded['manpower']['reports'],
        ]);
    };
});

it('retains Tkachuks independently witnessed shift instead of a same-duration alternative', function (): void {
    ($this->assertRecordedShift)(2023021013);
});

it('reimports the newly blocked recorded player using the full corroborated API timeline', function (int $gameId): void {
    ($this->assertRecordedShift)($gameId);
})->with([2023020132, 2025020751, 2025021003, 2025021163, 2025021200, 2025021206, 2025021280, 2024020312]);

it('refreshes the whole recorded CHI EDM game with every player timeline and official total preserved', function (): void {
    $case = $this->recorded['full_shift_refresh'];
    DB::table('nhl_games')->insert($case['game']);
    DB::table('nhl_boxscores')->insert($case['boxes']);
    foreach ($case['boxes'] as $box) {
        $id = (int) $box['nhl_player_id'];
        Player::withoutEvents(fn () => Player::create(['nhl_id' => $id, 'first_name' => 'Recorded',
            'last_name' => 'Participant', 'full_name' => $case['names'][$id], 'position' => $box['position'],
            'pos_type' => $box['position'] === 'G' ? 'G' : ($box['position'] === 'D' ? 'D' : 'F')]));
    }
    Http::fake(['https://api.nhle.com/stats/rest/en/shiftcharts*' => Http::response(['data' => $case['raw']])]);
    $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturn($case['reports']);
    app(ImportNhlShifts::class)->import('2025021200');
    $expected = collect($case['reports']['rows'])->map(fn ($r) => [$r['nhl_player_id'], $r['period'], $r['shift_start_seconds'], $r['shift_end_seconds']])->sort()->values()->all();
    $actual = DB::table('nhl_shifts')->where('nhl_game_id', 2025021200)->get()
        ->map(fn ($r) => [$r->nhl_player_id, $r->period, $r->shift_start_seconds, $r->shift_end_seconds])->sort()->values()->all();
    expect($actual)->toBe($expected);
    foreach ($case['boxes'] as $box) {
        expect((int) DB::table('nhl_shifts')->where('nhl_game_id', 2025021200)->where('nhl_player_id', $box['nhl_player_id'])
            ->sum('shift_duration_seconds'))->toBe((int) $box['toi_seconds']);
    }
});

it('retains the BOS NYI empty net attempt at the exact named minor expiry without extending exposure', function (): void {
    ($this->assertRecordedPenalty)(2024020353);
    $case = $this->recorded['penalties'][2024020353];
    $timeline = new NhlPenaltyTimeline(collect($case['events'])->map(fn ($p) => (object) $p), $case['home'], $case['away']);
    expect($timeline->at($case['home'], 3469))->toBe('PP')
        ->and($timeline->at($case['home'], 3470))->toBe('EV');
});

it('rejects incomplete or changed evidence for the ordinary empty net expiry', function (string $change): void {
    $case = $this->recorded['penalties'][2024020353];
    $plays = collect($case['events'])->map(function ($row) use ($change, $case) {
        if ((string) $row['nhl_event_id'] === '1126' && $change === 'unnamed penalty') {
            $row['committed_by_player_id'] = null;
        }
        if ((int) $row['id'] === $case['target']) {
            match ($change) {
                'goal at endpoint' => $row['type_desc_key'] = 'goal',
                'missing shooter' => $row['shooting_player_id'] = null,
                'late attempt' => $row['seconds_in_game'] = 3471,
                default => null,
            };
        }
        if ((string) $row['nhl_event_id'] === '1148') {
            match ($change) {
                'goalie returned' => $row['situation_code'] = '1551',
                'no returned skater' => $row['situation_code'] = '1460',
                default => null,
            };
        }

        return (object) $row;
    });
    if ($change === 'no next evidence') {
        $plays = $plays->filter(fn ($p) => $p->seconds_in_game <= 3470);
    }
    expect((new NhlPenaltyTimeline($plays, $case['home'], $case['away']))->forEvent($case['target']))->not->toHaveKey('expiry_endpoint');
})->with(['unnamed penalty', 'goal at endpoint', 'missing shooter', 'late attempt', 'goalie returned', 'no returned skater', 'no next evidence']);

it('retains Geekies independently witnessed faceoff shift', function (): void {
    ($this->assertRecordedShift)(2023020667);
});

it('retains Chiarots independently witnessed opening interval', function (): void {
    ($this->assertRecordedShift)(2025020287);
});

it('retains Zachas independently witnessed first shift', function (): void {
    ($this->assertRecordedShift)(2024021073);
});

it('selects Hellebuycks full final period from the corroborated goalie alternative', function (): void {
    ($this->assertRecordedShift)(2025021215);
});

it('selects Paraykos report-supported alternative without adding unreported ice time', function (): void {
    ($this->assertRecordedShift)(2025021042);
});

it('selects Namestnikovs report-supported interval before the late goal', function (): void {
    ($this->assertRecordedShift)(2025020594);
});

it('replays the BUF NJD major expiry without changing provider clocks', function (): void {
    ($this->assertRecordedPenalty)(2023020113);
});

it('replays the FLA COL double minor goal and continuing segment', function (): void {
    ($this->assertRecordedPenalty)(2023020606);
});

it('replays the OTT PIT coincidental minor expiry', function (): void {
    ($this->assertRecordedPenalty)(2024020671);
});

it('preserves the MIN DET contradictory history instead of inventing a minor termination', function (): void {
    $case = $this->recorded['penalties'][2024020894];
    $plays = collect($case['events'])->map(fn ($p) => (object) $p);
    $original = serialize($plays);
    $timeline = new NhlPenaltyTimeline($plays, $case['home'], $case['away']);
    expect($timeline->forEvent($case['target'])['quality'])->toBe('unknown')
        ->and($timeline->forEvent($case['target'])['issues'])->toContain('penalty_state_manpower_disagreement')
        ->and(serialize($plays))->toBe($original);
});

it('reconciles MIN DET only after independent player intervals confirm the penalty clock', function (): void {
    ($this->prepareManpower)();
    $timeline = NhlPenaltyTimeline::reconcileGame(2024020894);
    $event = DB::table('play_by_plays')->where('nhl_game_id', 2024020894)->where('nhl_event_id', 1071)->first();
    expect($timeline->forEvent((int) $event->id)['quality'])->toBe('pass')
        ->and($event->strength)->toBe('PP')->and($event->situation_code)->toBe('1551')
        ->and(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent((int) $event->id)['quality'])->toBe('pass');
});

it('does not reconcile the player count from stored shifts alone', function (): void {
    ($this->prepareManpower)();
    $this->manpowerReports = [];
    $timeline = NhlPenaltyTimeline::reconcileGame(2024020894);
    expect($timeline->forEvent(1071)['quality'])->toBe('unknown');
});

it('rejects a corroborating report with a missing participant', function (): void {
    ($this->prepareManpower)();
    $this->manpowerReports = array_values(array_filter($this->manpowerReports,
        fn ($row) => (int) $row['nhl_player_id'] !== 8481557));
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('rejects corroboration with shifted interval boundaries', function (): void {
    ($this->prepareManpower)();
    foreach ($this->manpowerReports as &$row) {
        if ((int) $row['nhl_player_id'] === 8481557) {
            $row['shift_start_seconds']++;
        }
    }
    unset($row);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('rejects stale corroboration after an actual raw shift changes', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    DB::table('nhl_shifts')->where('nhl_game_id', 2024020894)->where('nhl_player_id', 8481557)
        ->increment('shift_start_seconds');
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('rejects stale corroboration after the provider event changes', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    DB::table('play_by_plays')->where('id', 1071)->update(['sort_order' => 711]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('rejects corroboration whose independent report identity changed', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2024020894)->where('source', 'html-toi')
        ->update(['details' => json_encode(['manpower_reports' => []])]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('does not manufacture a goal termination while reconciling a later shot', function (): void {
    ($this->prepareManpower)();
    $timeline = NhlPenaltyTimeline::reconcileGame(2024020894);
    expect($timeline->forEvent(1052)['teams'][30])->toBe('EV')
        ->and($timeline->at(30, 3255))->toBe('PP')
        ->and($timeline->at(30, 3283))->toBe('EV');
});

it('keeps corroborated inspection free of report requests and database writes', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    $before = DB::table('play_by_plays')->where('id', 1071)->first();
    $this->mock(ImportNhlHtmlToiShifts::class)->shouldNotReceive('readReports');
    $timeline = NhlPenaltyTimeline::inspectGame(2024020894);
    expect($timeline->forEvent(1071)['quality'])->toBe('pass')
        ->and(DB::table('play_by_plays')->where('id', 1071)->first())->toEqual($before);
});

it('builds saved shot facts and native player counters from corroborated strength', function (): void {
    ($this->prepareManpower)();
    foreach ($this->recorded['manpower']['boxes'] as $box) {
        Player::withoutEvents(fn () => Player::create(['nhl_id' => $box['nhl_player_id'],
            'first_name' => 'Recorded', 'last_name' => (string) $box['nhl_player_id'],
            'position' => $box['position'], 'pos_type' => in_array($box['position'], ['G', 'D'], true) ? $box['position'] : 'F']));
    }
    $this->mock(App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->andReturn([]);
    app(App\Services\MakeNhlGameShiftUnits::class)->make(2024020894);
    app(App\Services\BuildNhlShotAttemptFacts::class)->buildForGame(2024020894, false);
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => 2024020894])->connect();
    app()->make(App\Services\SumNhlGameUnits::class, ['gameId' => 2024020894])->sum();
    $fact = DB::table('nhl_shot_attempts_facts')->where('play_by_play_id', 1071)->first();
    $row = DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', 2024020894)
        ->where('nhl_player_id', 8481557)->where('strength', 'PP')->first();
    // Frozen third-period evidence: SOG 907, 910, 913, 916, 1071; block 1074.
    expect($fact->strength)->toBe('PP')->and((int) $row->sf)->toBe(5)
        ->and((int) $row->satf)->toBe(6)
        ->and(DB::table('play_by_plays')->where('id', 1071)->value('situation_code'))->toBe('1551');
});

it('requires both game-owned independent report identities', function (string $case): void {
    ($this->prepareManpower)();
    if ($case === 'missing') {
        unset($this->recorded['manpower']['reports']['toiHome']);
    } elseif ($case === 'wrong game') {
        $this->recorded['manpower']['reports']['toiHome']['url'] = 'https://www.nhl.com/scores/htmlreports/20242025/TH020895.HTM';
    } else {
        $this->recorded['manpower']['reports']['toiHome']['sha256'] = 'invalid';
    }
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
})->with(['missing', 'wrong game', 'bad digest']);

it('rejects altered saved corroboration instead of trusting its pass annotation', function (string $field): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    $metadata = json_decode(DB::table('play_by_plays')->where('id', 1071)->value('metadata'), true);
    $metadata['penalty_state']['manpower_corroboration'][$field] = 'changed';
    DB::table('play_by_plays')->where('id', 1071)->update(['metadata' => json_encode($metadata)]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
})->with(['version', 'game_id', 'event_id', 'event_fingerprint', 'raw_shift_signature', 'roster_fingerprint', 'reports_signature', 'intervals']);

it('does not reconcile a contradictory shooter or goalie identity', function (string $field): void {
    ($this->prepareManpower)();
    DB::table('play_by_plays')->where('id', 1071)->update([$field => 8478136]);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
})->with(['shooting_player_id', 'goalie_in_net_player_id']);

it('does not apply interior population corroboration at a rounded player boundary', function (): void {
    ($this->prepareManpower)();
    DB::table('nhl_shifts')->where('nhl_game_id', 2024020894)->where('nhl_player_id', 8481557)
        ->where('shift_start_seconds', '<', 3255)->where('shift_end_seconds', '>', 3255)
        ->update(['shift_start_seconds' => 3255]);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('does not treat an absent goalkeeper as penalty-clock corroboration', function (): void {
    ($this->prepareManpower)();
    DB::table('play_by_plays')->where('id', 1071)->update(['situation_code' => '0551']);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('keeps source proof stable across observation timestamp changes', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    DB::table('nhl_shifts')->where('nhl_game_id', 2024020894)->update(['updated_at' => now()->addMinute()]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('pass');
});

it('reads corroboration independently of JSON object key order', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    $metadata = json_decode(DB::table('play_by_plays')->where('id', 1071)->value('metadata'), true);
    $proof = &$metadata['penalty_state']['manpower_corroboration'];
    $proof['intervals'] = array_map(fn ($row) => array_reverse($row, true), $proof['intervals']);
    DB::table('play_by_plays')->where('id', 1071)->update(['metadata' => json_encode($metadata)]);
    $details = json_decode(DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2024020894)
        ->where('source', 'html-toi')->value('details'), true);
    foreach ($details['manpower_reports'] as &$report) {
        $report = array_reverse($report, true);
    }
    unset($report);
    DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2024020894)->where('source', 'html-toi')
        ->update(['details' => json_encode($details)]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('pass');
});

it('does not clear an unsupported earlier penalty rule using player-count corroboration', function (): void {
    ($this->prepareManpower)();
    DB::table('play_by_plays')->where('id', 979)->update(['duration' => 3]);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('does not accept a saved interval whose numeric identity was changed to text', function (): void {
    ($this->prepareManpower)();
    NhlPenaltyTimeline::reconcileGame(2024020894);
    $metadata = json_decode(DB::table('play_by_plays')->where('id', 1071)->value('metadata'), true);
    $interval = &$metadata['penalty_state']['manpower_corroboration']['intervals'][0];
    $interval['nhl_player_id'] = (string) $interval['nhl_player_id'];
    DB::table('play_by_plays')->where('id', 1071)->update(['metadata' => json_encode($metadata)]);
    expect(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown');
});

it('uses the same reconciliation when shot facts are built without a unit rebuild', function (): void {
    ($this->prepareManpower)();
    app(App\Services\BuildNhlShotAttemptFacts::class)->buildForGame(2024020894, false);
    expect(DB::table('nhl_shot_attempts_facts')->where('play_by_play_id', 1071)->value('strength'))->toBe('PP')
        ->and(NhlPenaltyTimeline::inspectGame(2024020894)->forEvent(1071)['quality'])->toBe('pass');
});

it('rejects cross-game processing before acquiring report evidence', function (): void {
    ($this->prepareManpower)();
    $game = DB::table('nhl_games')->where('nhl_game_id', 2024020894)->first();
    $plays = DB::table('play_by_plays')->where('nhl_game_id', 2024020894)->get();
    $plays->first()->nhl_game_id = 2024020895;
    expect(fn () => NhlPenaltyTimeline::reconcilePlays($plays, $game))->toThrow(DomainException::class, 'own game');
});

it('does not publish corroboration when source data changes during report acquisition', function (string $change): void {
    ($this->prepareManpower)();
    $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(function () use ($change): array {
        if ($change === 'shift') {
            DB::table('nhl_shifts')->where('nhl_game_id', 2024020894)->where('nhl_player_id', 8481557)->increment('shift_start_seconds');
        } elseif ($change === 'event') {
            DB::table('play_by_plays')->where('id', 1071)->update(['sort_order' => 711]);
        } else {
            DB::table('play_by_plays')->where('id', 979)->update(['duration' => 3]);
        }

        return ['rows' => $this->manpowerReports, 'reports' => $this->recorded['manpower']['reports']];
    });
    expect(fn () => NhlPenaltyTimeline::reconcileGame(2024020894))->toThrow(DomainException::class, 'changed during manpower corroboration');
    expect(DB::table('nhl_game_source_statuses')->where('nhl_game_id', 2024020894)->where('source', 'html-toi')->exists())->toBeFalse();
})->with(['shift', 'event', 'penalty']);

it('rejects malformed independent intervals without replacing stored strength', function (): void {
    ($this->prepareManpower)();
    unset($this->manpowerReports[0]['shift_duration_seconds']);
    expect(NhlPenaltyTimeline::reconcileGame(2024020894)->forEvent(1071)['quality'])->toBe('unknown')
        ->and(DB::table('play_by_plays')->where('id', 1071)->value('strength'))->toBe('EV');
});

it('replays the WSH DET expiry immediately before the period boundary', function (): void {
    ($this->assertRecordedPenalty)(2025020846);
});

it('retains the witnessed power play attempt at a terminal game expiry with the attacking net empty', function (): void {
    ($this->assertRecordedPenalty)(2024020754);
    $c = $this->recorded['penalties'][2024020754];
    $timeline = new NhlPenaltyTimeline(collect($c['events'])->map(fn ($p) => (object) $p), $c['home'], $c['away']);
    expect($timeline->at($c['home'], 3598))->toBe('PP')
        ->and($timeline->at($c['home'], 3599))->toBe('EV')
        ->and($timeline->forEvent(1074)['expiry_endpoint']['confirmation_event_id'])->toBe(559);
});

it('requires both final markers to confirm an empty net expiry endpoint', function (string $type): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->reject(fn ($p) => $p['type_desc_key'] === $type)->map(fn ($p) => (object) $p);
    $timeline = new NhlPenaltyTimeline($plays, $c['home'], $c['away']);
    expect($timeline->forEvent(1074)['quality'])->toBe('unknown');
})->with(['period-end', 'game-end']);

it('rejects conflicting final evidence for the empty net expiry', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['type_desc_key'] === 'game-end') {
            $p['situation_code'] = '1460';
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(1074)['quality'])->toBe('unknown');
});

it('does not infer an expiry endpoint across a goalie substitution', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        if (in_array($p['type_desc_key'], ['period-end', 'game-end'], true)) {
            $p['situation_code'] = '1551';
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(1074)['quality'])->toBe('unknown');
});

it('does not infer an empty net endpoint without the named expiring penalty', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['nhl_event_id'] === 1056) {
            $p['committed_by_player_id'] = null;
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(1074)['quality'])->toBe('unknown');
});

it('does not reinterpret a terminal empty net goal using non-goal expiry evidence', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['nhl_event_id'] === 1074) {
            $p['type_desc_key'] = 'goal';
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(1074)['quality'])->toBe('unknown');
});

it('persists terminal expiry proof for the shared exposure reader', function (): void {
    ($this->persistRecordedPenalty)(2024020754);
    $event = DB::table('play_by_plays')->where('nhl_game_id', 2024020754)->where('nhl_event_id', 1074)->first();
    expect($event->strength)->toBe('PP')
        ->and(app(App\Services\NhlPbpEventNormalizer::class)->usesEndingExposure($event))->toBeTrue();
});

it('applies the same terminal expiry proof to the away attacking team', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        $p['situation_code'] = strrev($p['situation_code']);

        return (object) $p;
    });
    $timeline = new NhlPenaltyTimeline($plays, $c['away'], $c['home']);
    expect($timeline->forEvent(1074)['quality'])->toBe('pass')
        ->and($timeline->forEvent(1074)['teams'][$c['home']])->toBe('PP')
        ->and($timeline->at($c['home'], 3599))->toBe('EV');
});

it('does not skip an intervening play to find terminal expiry proof', function (): void {
    $c = $this->recorded['penalties'][2024020754];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['type_desc_key'] === 'period-end') {
            $p['type_desc_key'] = 'hit';
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(1074)['quality'])->toBe('unknown');
});

it('does not select a report with missing player exposure', function (): void {
    ($this->prepareShift)();
    $this->reportRows = [];
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['source' => 'html-toi', 'reason' => 'tv_th_reconciliation']);
});

it('rejects a report timeline with the wrong total ice time', function (): void {
    ($this->prepareShift)();
    array_pop($this->reportRows);
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('rejects a report timeline with a duplicate interval', function (): void {
    ($this->prepareShift)();
    $this->reportRows[1] = $this->reportRows[0];
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('rejects another games report evidence', function (): void {
    ($this->prepareShift)();
    $this->reportRows[0]['nhl_game_id'] = 2023021014;
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('rejects another teams report evidence', function (): void {
    ($this->prepareShift)();
    $this->reportRows[0]['team_abbrev'] = 'CGY';
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('does not manufacture an interval absent from the API candidates', function (): void {
    ($this->prepareShift)();
    $this->reportRows[0]['shift_start_seconds']++;
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('rejects report duration that disagrees with its interval', function (): void {
    ($this->prepareShift)();
    $this->reportRows[0]['shift_duration_seconds']++;
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('rejects a report period that disagrees with its game clock', function (): void {
    ($this->prepareShift)();
    $this->reportRows[0]['period'] = 3;
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseMissing('nhl_game_source_statuses', ['reason' => 'tv_th_reconciliation']);
});

it('publishes the same corrected exposure on repeated imports', function (): void {
    ($this->assertRecordedShift)(2023021013);
    $first = DB::table('nhl_shifts')->get(['nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds'])->toJson();
    app(ImportNhlShifts::class)->import('2023021013');
    expect(DB::table('nhl_shifts')->get(['nhl_player_id', 'period', 'shift_start_seconds', 'shift_end_seconds'])->toJson())->toBe($first);
});

it('reads report rows and content identities without publishing or importing', function (): void {
    $case = ($this->prepareShift)();
    app()->forgetInstance(ImportNhlHtmlToiShifts::class);
    $html = '<table><tr><td>19 TKACHUK, MATTHEW</td></tr><tr><td>1</td><td>1</td><td>0:34 / 19:26</td><td>1:34 / 18:26</td><td>01:00</td></tr></table>';
    Http::fake(['*TH021013.HTM' => Http::response($html), '*TV021013.HTM' => Http::response('')]);
    $before = DB::table('nhl_game_source_statuses')->count();
    $result = app(ImportNhlHtmlToiShifts::class)->readReports(App\Models\NhlGame::findOrFail(2023021013));
    expect($result['rows'][0]['nhl_player_id'])->toBe($case['player'])
        ->and($result['reports']['toiHome']['sha256'])->toBe(hash('sha256', $html))
        ->and(DB::table('nhl_shifts')->count())->toBe(0)
        ->and(DB::table('nhl_game_source_statuses')->count())->toBe($before);
});

it('uses the real report parser during a canonical shift import', function (): void {
    $case = ($this->prepareShift)();
    app()->forgetInstance(ImportNhlHtmlToiShifts::class);
    $html = '<table><tr><td>19 TKACHUK, MATTHEW</td></tr>';
    foreach ($case['reports'] as $r) {
        $html .= '<tr><td>'.$r['shift_number'].'</td><td>'.$r['period'].'</td><td>'.$r['start_time'].' / 0:00</td><td>'.$r['end_time'].' / 0:00</td><td>'.$r['duration'].'</td></tr>';
    }
    $html .= '</table>';
    Http::fake(['*shiftcharts*' => Http::response(['data' => $case['raw']]), '*TH021013.HTM' => Http::response($html), '*TV021013.HTM' => Http::response('')]);
    app(ImportNhlShifts::class)->import('2023021013');
    $this->assertDatabaseHas('nhl_shifts', ['nhl_game_id' => 2023021013, 'nhl_player_id' => 8479314,
        'period' => 3, 'shift_start_seconds' => 3299, 'shift_end_seconds' => 3332]);
    expect((int) DB::table('nhl_game_summaries')->value('toi'))->toBe(967);
});

it('keeps source uncertainty when the period-end marker is missing', function (): void {
    $c = $this->recorded['penalties'][2025020846];
    $plays = collect($c['events'])->reject(fn ($p) => $p['type_desc_key'] === 'period-end' && $p['period'] === 1)->map(fn ($p) => (object) $p);
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(355)['quality'])->toBe('unknown');
});

it('does not select a double-minor release without a named confirming faceoff', function (): void {
    $c = $this->recorded['penalties'][2023020606];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['id'] === 363) {
            $p['fo_winning_player_id'] = null;
        }

        return (object) $p;
    });
    $timeline = new NhlPenaltyTimeline($plays, $c['home'], $c['away']);
    expect($timeline->forEvent(909))->not->toHaveKey('goal_release')
        ->and($timeline->forEvent(931)['quality'])->toBe('unknown');
});

it('does not let an empty-net faceoff supply double-minor release proof', function (): void {
    $c = $this->recorded['penalties'][2023020606];
    $plays = collect($c['events'])->map(function ($p) {
        if ($p['id'] === 363) {
            $p['situation_code'] = '0541';
        }

        return (object) $p;
    });
    expect((new NhlPenaltyTimeline($plays, $c['home'], $c['away']))->forEvent(909))->not->toHaveKey('goal_release');
});

it('persists the witnessed goal release with source clocks and numerical fields intact', function (): void {
    ($this->persistRecordedPenalty)(2023020606);
    $goal = DB::table('play_by_plays')->find(909);
    $metadata = json_decode($goal->metadata, true);
    expect($metadata['penalty_state']['goal_release']['penalty_player_id'])->toBe(8481186)
        ->and($goal->situation_code)->toBe('1531')->and($goal->seconds_in_game)->toBe(2759)
        ->and(DB::table('play_by_plays')->find(931)->strength)->toBe('PP');
});

it('shares persisted major expiry proof with the existing event exposure reader', function (): void {
    ($this->persistRecordedPenalty)(2023020113);
    $event = DB::table('play_by_plays')->find(509);
    expect($event->strength)->toBe('PP')->and($event->seconds_in_game)->toBe(1260)
        ->and(app(App\Services\NhlPbpEventNormalizer::class)->usesEndingExposure($event))->toBeTrue();
});

beforeEach(function (): void {
    $this->prepareShiftRefresh = function (array $override = []): array {
        ($this->prepareShift)();
        $cache = Illuminate\Support\Facades\Cache::store('array');
        $one = $this->partialMock(App\Services\NhlTierOneHealth::class);
        $one->shouldReceive('cache')->andReturn($cache);
        $two = $this->partialMock(App\Services\NhlTierTwoFactHealth::class);
        $two->shouldReceive('cache')->andReturn($cache);
        $source = ['coverage' => 'complete', 'quality' => 'pass', 'checked_at' => now()->toIso8601String()];
        $cache->forever($one->key('20232024', 2), ['id' => 'shift-assessment', 'rows' => [2023021013 => ['sources' => ['shifts' => $source]]]]);
        $finding = ['coverage' => 'partial', 'quality' => 'fail', 'blocked' => false, 'repairable' => true,
            'checked_at' => now()->toIso8601String(), 'issues' => ['Player 8479314 in the NHL event roster lacks raw shift coverage for event 588.'], ...$override];
        $cache->forever($two->key('20232024', 2), ['rows' => [2023021013 => ['on_ice' => $finding]]]);

        return [$one, $two, $finding];
    };
});

it('admits a witnessed shift refresh without relabelling healthy Tier One evidence', function (): void {
    [$one] = ($this->prepareShiftRefresh)();
    $state = $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013);
    expect($state['status'])->toBe('queued')->and($state['reason'])->toBe('tier_two_shift_conflict')
        ->and($one->cache()->get($one->key('20232024', 2))['rows'][2023021013]['sources']['shifts']['quality'])->toBe('pass');
    Bus::assertDispatched(App\Jobs\RepairNhlTierOneSourceJob::class, fn ($job) => $job->gameId === 2023021013 && $job->source === 'shifts');
});

it('recognises the current saved source conflict wording without relabelling healthy Tier One evidence', function (string $issue): void {
    [$one] = ($this->prepareShiftRefresh)(['issues' => [$issue]]);
    $state = $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013);
    expect($state['status'])->toBe('queued')
        ->and($one->cache()->get($one->key('20232024', 2))['rows'][2023021013]['sources']['shifts']['quality'])->toBe('pass');
    Bus::assertDispatched(App\Jobs\RepairNhlTierOneSourceJob::class);
})->with([
    'Player 8479314: NHL event roster lists this player outside the raw shifts at event 588.',
    'Player 8479314: NHL event roster excludes this player despite positive raw exposure at event 588.',
]);

it('keeps ordinary healthy-source repair admission closed', function (): void {
    [$one] = ($this->prepareShiftRefresh)();
    expect(fn () => $one->repair('20232024', 2, 'shift-assessment', 2023021013, 'shifts'))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    Bus::assertNotDispatched(App\Jobs\RepairNhlTierOneSourceJob::class);
});

it('rejects a shift refresh with no current raw-interval conflict', function (array $change): void {
    [$one] = ($this->prepareShiftRefresh)($change);
    expect(fn () => $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    Bus::assertNotDispatched(App\Jobs\RepairNhlTierOneSourceJob::class);
})->with([
    'passed' => [['quality' => 'pass']],
    'unrelated counters' => [['issues' => ['Unit 123 has a counter disagreement.']]],
    'blocked prerequisites' => [['blocked' => true]],
    'stale' => [['checked_at' => '2026-12-31T02:00:00Z']],
    'future check' => [['checked_at' => '2026-12-31T05:00:00Z']],
]);

it('rejects the wrong season for an explicit shift refresh', function (): void {
    [$one] = ($this->prepareShiftRefresh)();
    expect(fn () => $one->refreshShiftConflict('20242025', 2, 'shift-assessment', 2023021013))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    Bus::assertNotDispatched(App\Jobs\RepairNhlTierOneSourceJob::class);
});

it('rejects a shift refresh while a canonical import owns the game', function (): void {
    [$one] = ($this->prepareShiftRefresh)();
    DB::table('nhl_import_progress')->insert(['season_id' => '20232024', 'game_date' => '2024-03-09', 'game_id' => '2023021013',
        'game_type' => 2, 'import_type' => 'shifts', 'status' => 'running']);
    expect(fn () => $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class);
    Bus::assertNotDispatched(App\Jobs\RepairNhlTierOneSourceJob::class);
});

it('coalesces duplicate explicit shift requests into one canonical job', function (): void {
    [$one] = ($this->prepareShiftRefresh)();
    $first = $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013);
    expect($one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013)['id'])->toBe($first['id']);
    Bus::assertDispatchedTimes(App\Jobs\RepairNhlTierOneSourceJob::class, 1);
});

it('rechecks facts after a shift refresh and admits the existing graph repair only if required', function (bool $passed): void {
    [$one, $two, $finding] = ($this->prepareShiftRefresh)();
    $state = $one->refreshShiftConflict('20232024', 2, 'shift-assessment', 2023021013);
    $this->mock(App\Services\NhlPregameDependencies::class)->shouldReceive('changed')->once()->with(2023021013);
    $this->mock(ImportNhlShifts::class)->shouldReceive('import')->once()->with('2023021013')->andReturn(19);
    $one->shouldReceive('assessGame')->once()->andReturn(['game_id' => 2023021013, 'sources' => []]);
    $one->shouldReceive('publishSources')->once();
    $fresh = [...$finding, 'coverage' => $passed ? 'complete' : 'partial', 'quality' => $passed ? 'pass' : 'fail'];
    $this->mock(App\Services\NhlTierTwoFactAudit::class)->shouldReceive('assess')->once()->with(2023021013, 'on_ice')->andReturn($fresh);
    $two->shouldReceive('publish')->once()->with('20232024', 2, 'on_ice', $fresh);
    $two->shouldReceive('admitRepair')->times($passed ? 0 : 1);
    $one->performRepair('20232024', 2, 2023021013, 'shifts', $state['id']);
    expect($one->cache()->get('nhl-tier-one-repair:2023021013')['status'])->toBe('completed');
})->with([true, false]);

it('excludes recorded unsupported event entries using both shift reports and all official ice time totals', function (string $key, array $expected): void {
    $case = $this->recorded[$key];
    $gameId = (int) $case['game']['nhl_game_id'];
    DB::table('nhl_games')->insert($case['game']);
    DB::table('nhl_boxscores')->insert($case['boxes']);
    foreach (array_chunk(array_map(fn ($row, $index) => [...$row, 'shift_number' => $index + 1,
        'start_time' => '00:00', 'end_time' => '00:00', 'team_name' => $row['team_abbrev'],
        'first_name' => 'Recorded', 'last_name' => 'Participant'], $case['raw'], array_keys($case['raw'])), 100) as $chunk) {
        DB::table('nhl_shifts')->insert($chunk);
    }
    DB::table('nhl_game_source_statuses')->insert($case['source']);
    $eventId = DB::table('play_by_plays')->insertGetId($case['event']);
    $event = DB::table('play_by_plays')->find($eventId);
    $metadata = json_decode($event->metadata, true);
    $metadata['html_on_ice']['event_id'] = $eventId;
    $metadata['html_on_ice']['fingerprint'] = App\Services\VerifyNhlHtmlPlayByPlay::participantFingerprint($event);
    DB::table('play_by_plays')->where('id', $eventId)->update(['metadata' => json_encode($metadata)]);
    $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->once()->andReturn($case['reports']);
    $raw = DB::table('nhl_shifts')->get()->toArray();
    $service = app(App\Services\NhlEventRosterAttribution::class);
    $service->captureExclusions($gameId);
    $saved = DB::table('play_by_plays')->find($eventId);
    $proof = json_decode($saved->metadata, true);
    $ids = $service->excludedPlayers($saved, array_fill_keys(array_column($metadata['html_on_ice']['players'], 'nhl_player_id'), true),
        DB::table('nhl_shifts')->get(), DB::table('nhl_boxscores')->get(),
        DB::table('nhl_games')->where('nhl_game_id', $gameId)->first(),
        DB::table('nhl_game_source_statuses')->where('source', 'html-toi')->first());
    expect($ids)->toBe(array_fill_keys($expected, true))
        ->and($proof['html_on_ice'])->toEqual($metadata['html_on_ice'])
        ->and($proof['html_roster_exclusions']['players'])->toBe($expected)
        ->and(DB::table('nhl_shifts')->get()->toArray())->toEqual($raw);
})->with([
    'OBrien ordinary shot' => ['roster_absence', [8477070]],
    'Morrissey and Johnston goal' => ['goal_roster_absence', [8477504, 8477527]],
]);


it('replays the full CBJ NJD game with its officially even strength rounded expiry goal', function (): void {
    ($this->assertRecordedPenalty)(2025020406);
    $case = $this->recorded['penalties'][2025020406];
    $timeline = new NhlPenaltyTimeline(collect($case['events'])->map(fn ($p) => (object) $p), 1, 29);
    foreach ($case['events'] as $row) {
        if (in_array($row['type_desc_key'], ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'faceoff'], true)) {
            expect($timeline->forEvent($row['id'])['quality'])->toBe('pass');
        }
    }
    expect($timeline->at(29, 1287))->toBe('EV')->and($timeline->at(29, 1288))->toBe('PK')
        ->and($timeline->at(29, 1381))->toBe('EV');
});


it('replays PIT CAR without releasing the remaining minor at its five on three expiry goal', function (): void {
    ($this->assertRecordedPenalty)(2025021018);
    $case = $this->recorded['penalties'][2025021018];
    $timeline = new NhlPenaltyTimeline(collect($case['events'])->map(fn ($p) => (object) $p), 12, 5);
    foreach ($case['events'] as $row) {
        if ($row['period_type'] !== 'SO' && in_array($row['type_desc_key'], ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'faceoff'], true)) {
            expect($timeline->forEvent($row['id'])['quality'])->toBe('pass');
        }
    }
    expect($timeline->at(12, 3081))->toBe('PP')->and($timeline->at(12, 3221))->toBe('PP')
        ->and($timeline->at(12, 3222))->toBe('EV');
});


it('replays MTL TBL with the exact five on three expiry goal and shorthanded empty net goal', function (): void {
    ($this->assertRecordedPenalty)(2025021180);
    $case = $this->recorded['penalties'][2025021180];
    $timeline = new NhlPenaltyTimeline(collect($case['events'])->map(fn ($p) => (object) $p), 14, 8);
    expect($timeline->forEvent(3546266)['quality'])->toBe('pass')
        ->and($timeline->forEvent(3546266)['teams'][8])->toBe('PK')
        ->and($timeline->at(8, 3473))->toBe('PK')->and($timeline->at(8, 3474))->toBe('EV');
    foreach ($case['events'] as $row) {
        if ($row['period_type'] !== 'SO' && in_array($row['type_desc_key'], ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'faceoff'], true)) {
            expect($timeline->forEvent($row['id'])['quality'])->toBe('pass');
        }
    }
});


it('replays MIN BUF with its overtime winner at the carryover minor expiry', function (): void {
    ($this->assertRecordedPenalty)(2025020754);
    $case = $this->recorded['penalties'][2025020754];
    $timeline = new NhlPenaltyTimeline(collect($case['events'])->map(fn ($p) => (object) $p), 7, 30);
    foreach ($case['events'] as $row) {
        if ($row['period_type'] !== 'SO' && in_array($row['type_desc_key'], ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'faceoff'], true)) {
            expect($timeline->forEvent($row['id'])['quality'])->toBe('pass');
        }
    }
    expect($timeline->at(30, 3705))->toBe('PP')->and($timeline->at(30, 3706))->toBe('EV');
});

it('replays every ordinary event through corroborated pulled goalie and bench minor boundaries', function (int $id): void {
    $case = $this->recorded['penalties'][$id];
    $plays = collect($case['events'])->map(fn ($p) => (object) $p);
    $timeline = new NhlPenaltyTimeline($plays, $case['home'], $case['away']);
    foreach ($plays as $event) {
        if (in_array($event->type_desc_key, ['goal', 'shot-on-goal', 'missed-shot', 'blocked-shot', 'faceoff'], true)
            && $event->period_type !== 'SO' && ! app(\App\Services\NhlPbpEventNormalizer::class)->isPenaltyShotAttempt($event)) {
            expect($timeline->forEvent($event->id)['quality'], 'NHL event '.$event->nhl_event_id)->toBe('pass');
        }
    }
    ($this->assertRecordedPenalty)($id);
})->with([2024021232, 2024020280, 2025020430, 2024020331, 2024021026, 2023020334, 2023020853, 2024020995, 2023020727]);


it('discards an unused goalie interval only when independent full game exposure and named actors exclude it', function (string $change): void {
    $case = $this->recorded['unused_goalie_shift'];
    $id = $case['game']['nhl_game_id'];
    $backup = $case['player'];
    DB::table('nhl_games')->insert($case['game']);
    foreach ($case['boxes'] as $box) {
        $identity = collect($case['raw'])->firstWhere('playerId', $box['nhl_player_id']);
        Player::withoutEvents(fn () => Player::create(['nhl_id' => $box['nhl_player_id'], 'first_name' => $identity['firstName'] ?? 'Unused',
            'last_name' => $identity['lastName'] ?? 'Goalie', 'position' => $box['position'],
            'pos_type' => in_array($box['position'], ['G', 'D'], true) ? $box['position'] : 'F']));
    }
    DB::table('nhl_boxscores')->insert($case['boxes']);
    foreach (array_chunk($case['events'], 30) as $page) {
        DB::table('play_by_plays')->insert($page);
    }
    $reports = $case['reports'];
    match ($change) {
        'none' => null,
        'missing reports' => $reports = ['reports' => [], 'rows' => []],
        'unknown report URL' => $reports['reports']['toiHome']['url'] = 'https://invalid.example/report',
        'named event actor' => DB::table('play_by_plays')->where('nhl_game_id', $id)->where('type_desc_key', 'shot-on-goal')
            ->limit(1)->update(['goalie_in_net_player_id' => $backup]),
        'official activity' => DB::table('nhl_boxscores')->where('nhl_game_id', $id)->where('nhl_player_id', $backup)->update(['shots_against' => 1]),
        'official exposure' => DB::table('nhl_boxscores')->where('nhl_game_id', $id)->where('nhl_player_id', $backup)->update(['toi_seconds' => 86]),
        'independent exposure' => $reports['rows'][] = [...$reports['rows'][0], 'nhl_player_id' => $backup],
        'missing positive goalie' => $reports['rows'] = array_values(array_filter($reports['rows'], fn ($r) => $r['nhl_player_id'] !== 8478470)),
    };
    Http::fake(['https://api.nhle.com/stats/rest/en/shiftcharts*' => Http::response(['data' => $case['raw']])]);
    $this->mock(ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturn($reports);
    app(ImportNhlShifts::class)->import((string) $id);
    if ($change === 'none') {
        foreach ($case['boxes'] as $box) {
            if ($box['nhl_player_id'] === $backup) {
                continue;
            }
            $actual = DB::table('nhl_shifts')->where('nhl_game_id', $id)->where('nhl_player_id', $box['nhl_player_id'])
                ->get()->map(fn ($r) => [(int) $r->period, (int) $r->shift_start_seconds, (int) $r->shift_end_seconds])->sort()->values()->all();
            $expected = collect($case['reports']['rows'])->where('nhl_player_id', $box['nhl_player_id'])
                ->map(fn ($r) => [(int) $r['period'], (int) $r['shift_start_seconds'], (int) $r['shift_end_seconds']])->sort()->values()->all();
            expect($actual, 'Preserved player '.$box['nhl_player_id'])->toBe($expected);
        }
    }
    expect(DB::table('nhl_shifts')->where('nhl_game_id', $id)->where('nhl_player_id', $backup)->exists())->toBe($change !== 'none');
    if ($change === 'none') {
        foreach ($case['boxes'] as $box) {
            expect((int) DB::table('nhl_shifts')->where('nhl_game_id', $id)->where('nhl_player_id', $box['nhl_player_id'])
                ->sum('shift_duration_seconds'))->toBe((int) $box['toi_seconds']);
        }
    }
})->with(['none', 'missing reports', 'unknown report URL', 'named event actor', 'official activity', 'official exposure',
    'independent exposure', 'missing positive goalie']);

/** Seed the frozen solo-goalie contradiction without any live provider calls. */
function prepareRecordedSoloGoalie(): array
{
    $case = json_decode(file_get_contents(__DIR__.'/../Fixtures/nhl-goalie-shot-reconciliation.json'), true, flags: JSON_THROW_ON_ERROR);
    DB::table('nhl_games')->insert($case['game']);
    DB::table('nhl_pbp_processing_states')->insert($case['state']);
    foreach (array_chunk($case['plays'], 20) as $page) {
        DB::table('play_by_plays')->insert($page);
    }
    DB::table('nhl_shifts')->insert($case['raw_goalie']);
    DB::table('nhl_boxscores')->insert($case['boxes']);
    foreach ($case['players'] as $player) {
        Player::withoutEvents(fn () => Player::create(array_intersect_key($player,
            array_flip(['nhl_id', 'first_name', 'last_name', 'full_name', 'position', 'pos_type', 'is_goalie']))));
    }

    return $case;
}

it('normalizes the recorded solo goalie SA from accepted whole game evidence while retaining raw counters', function (): void {
    $case = prepareRecordedSoloGoalie();
    $import = app(\App\Services\ImportNhlBoxscore::class);
    $result = (new ReflectionMethod($import, 'reconcileGoalieShotTotals'))->invoke($import, 2023020863, $case['provider']);
    $original = $case['provider']['playerByGameStats']['homeTeam']['goalies'][0];
    $goalie = $result['playerByGameStats']['homeTeam']['goalies'][0];
    expect($goalie['shotsAgainst'])->toBe(38)->and($goalie['evenStrengthShotsAgainst'])->toBe('21/24')
        ->and($goalie['saveShotsAgainst'])->toBe('32/38');
    foreach (['saves', 'goalsAgainst', 'toi', 'decision', 'starter', 'powerPlayShotsAgainst', 'shorthandedShotsAgainst'] as $field) {
        expect($goalie[$field])->toBe($original[$field]);
    }
    $proof = \App\Models\NhlGameSourceStatus::where('nhl_game_id', 2023020863)->where('source', 'boxscore')->first()->details;
    expect($proof['goalie_shot_totals']['goalies'][0]['provider']['shotsAgainst'])->toBe(37)
        ->and($proof['goalie_shot_totals']['goalies'][0]['normalized']['shotsAgainst'])->toBe(38)
        ->and(DB::table('nhl_shifts')->get()->map(fn ($r) => (array) $r)->all())->toBe($case['raw_goalie']);
});

it('persists the same corrected goalie SA through real boxscore and fantasy summary imports', function (): void {
    $case = prepareRecordedSoloGoalie();
    Http::fake(['https://api-web.nhle.com/v1/gamecenter/2023020863/boxscore' => Http::response($case['provider'])]);
    $this->mock(\App\Services\NhlRightRailService::class)->shouldReceive('payload')->andReturnNull();
    $import = app(\App\Services\ImportNhlBoxscore::class);
    $import->import(2023020863);
    $import->import(2023020863);
    $box = DB::table('nhl_boxscores')->where('nhl_game_id', 2023020863)->where('nhl_player_id', 8478009)->first();
    $summary = DB::table('nhl_game_summaries')->where('nhl_game_id', 2023020863)->where('nhl_player_id', 8478009)->first();
    expect((int) $box->shots_against)->toBe(38)->and((int) $box->ev_shots_against)->toBe(24)
        ->and((int) $box->saves)->toBe(32)->and((int) $box->goals_against)->toBe(6)
        ->and((int) $summary->sa)->toBe(38)->and((int) $summary->evsa)->toBe(24)
        ->and((int) $summary->sv)->toBe(32)->and((int) $summary->ga)->toBe(6)
        ->and((int) $summary->toi)->toBe(3610);
    $finding = app(\App\Services\NhlTierOneHealth::class)->assessGame(DB::table('nhl_games')->where('nhl_game_id', 2023020863)->first(), onlySource: 'boxscore');
    expect($finding['sources']['boxscore']['quality'])->toBe('pass');
});

it('declines solo goalie SA normalization when its independent proof is incomplete', function (string $change): void {
    $case = prepareRecordedSoloGoalie();
    $response = $case['provider'];
    switch ($change) {
        case 'wrong response game': $response['id']++; break;
        case 'live': $response['gameState'] = 'LIVE'; break;
        case 'shootout': $response['periodDescriptor']['periodType'] = 'SO'; break;
        case 'missing checkpoint': DB::table('nhl_pbp_processing_states')->delete(); break;
        case 'pending checkpoint': DB::table('nhl_pbp_processing_states')->update(['pending_version' => $case['state']['pending_version'] + 1]); break;
        case 'checkpoint error': DB::table('nhl_pbp_processing_states')->update(['last_error' => 'unsettled']); break;
        case 'pending removal': DB::table('nhl_pbp_processing_states')->update(['removal_candidate' => 'pending']); break;
        case 'missing event': DB::table('play_by_plays')->where('type_desc_key', 'game-end')->delete(); break;
        case 'withdrawn event': DB::table('play_by_plays')->where('type_desc_key', 'shot-on-goal')->limit(1)->update(['withdrawn_at' => now()]); break;
        case 'changed goalie identity': DB::table('play_by_plays')->where('goalie_in_net_player_id', 8478009)->update(['goalie_in_net_player_id' => 8473575]); break;
        case 'missing interval': DB::table('nhl_shifts')->where('period', 2)->delete(); break;
        case 'overlapping interval': DB::table('nhl_shifts')->where('period', 2)->update(['shift_start_seconds' => 1199, 'shift_duration_seconds' => 1201]); break;
        case 'wrong interval team': DB::table('nhl_shifts')->update(['team_abbrev' => 'NYR']); break;
        case 'second goalie': $response['playerByGameStats']['homeTeam']['goalies'][1]['toi'] = '00:01'; break;
        case 'unused goalie counters': $response['playerByGameStats']['homeTeam']['goalies'][1]['saves'] = 1; break;
        case 'wrong team SOG': $response['awayTeam']['sog'] = 37; break;
        case 'wrong team goals': $response['awayTeam']['score'] = 5; break;
        case 'wrong goalie saves': $response['playerByGameStats']['homeTeam']['goalies'][0]['saves'] = 33; break;
        case 'wrong split saves': $response['playerByGameStats']['homeTeam']['goalies'][0]['evenStrengthShotsAgainst'] = '20/23'; break;
        case 'wrong split GA': $response['playerByGameStats']['homeTeam']['goalies'][0]['evenStrengthGoalsAgainst'] = 2; break;
        case 'bad split alias': $response['playerByGameStats']['homeTeam']['goalies'][0]['evenStrengthShotsAgainst'] = 'unknown'; break;
        case 'partial goalie time': $response['playerByGameStats']['homeTeam']['goalies'][0]['toi'] = '60:09'; break;
        case 'already consistent': $response['playerByGameStats']['homeTeam']['goalies'][0]['shotsAgainst'] = 38; break;
    }
    $result = (new ReflectionMethod(\App\Services\ImportNhlBoxscore::class, 'reconcileGoalieShotTotals'))
        ->invoke(app(\App\Services\ImportNhlBoxscore::class), 2023020863, $response);
    expect($result)->toBe($response)->and(DB::table('nhl_game_source_statuses')->count())->toBe(0);
})->with(['wrong response game', 'live', 'shootout', 'missing checkpoint', 'pending checkpoint', 'checkpoint error',
    'pending removal', 'missing event', 'withdrawn event', 'changed goalie identity', 'missing interval', 'overlapping interval',
    'wrong interval team', 'second goalie', 'unused goalie counters', 'wrong team SOG', 'wrong team goals', 'wrong goalie saves',
    'wrong split saves', 'wrong split GA', 'bad split alias', 'partial goalie time', 'already consistent']);


it('assigns a named regulation horn hit to ending exposure without moving its source clock', function (): void {
    $event = (object) ['type_desc_key' => 'hit', 'period_type' => 'REG', 'period' => 3,
        'time_remaining' => '00:00', 'seconds_in_game' => 3600, 'hitting_player_id' => 8478366, 'hittee_player_id' => 8481581];
    $original = clone $event;
    $normalizer = app(\App\Services\NhlPbpEventNormalizer::class);
    $unit = (object) ['unit_type' => 'EV', 'start_game_seconds' => 3590, 'end_game_seconds' => 3600];
    expect($normalizer->usesEndingExposure($event))->toBeTrue()
        ->and($normalizer->exposureSecond($event, $unit, []))->toBe(3599)->and($event)->toEqual($original);
    $sql = $normalizer->exposureSecondSql();
    expect($sql)->toContain("p.type_desc_key = 'hit'", "p.period_type = 'REG'", 'p.hitting_player_id > 0', 'p.hittee_player_id > 0');
});

it('retains ordinary hit and restart boundary rules outside the witnessed horn', function (array $changes): void {
    $event = (object) array_replace(['type_desc_key' => 'hit', 'period_type' => 'REG', 'period' => 3,
        'time_remaining' => '00:00', 'seconds_in_game' => 3600, 'hitting_player_id' => 8478366, 'hittee_player_id' => 8481581], $changes);
    expect(app(\App\Services\NhlPbpEventNormalizer::class)->usesEndingExposure($event))->toBeFalse();
})->with(array_map(fn (array $change): array => [$change], [['seconds_in_game' => 3599], ['time_remaining' => '00:01'],
    ['period_type' => 'OT'], ['period_type' => 'SO'], ['period' => 4, 'seconds_in_game' => 4800],
    ['hitting_player_id' => null], ['hittee_player_id' => null], ['type_desc_key' => 'faceoff']]));


it('confirms recorded numerical manpower when equal single minors differ only in serving order', function (int $gameId): void {
    ($this->assertRecordedPenalty)($gameId);
    $case = $this->recorded['penalties'][$gameId];
    $plays = collect($case['events'])->map(fn ($p) => (object) $p);
    $original = serialize($plays);
    $timeline = new NhlPenaltyTimeline($plays, $case['home'], $case['away']);
    expect($plays->filter(fn ($p) => ($timeline->forEvent($p->id)['quality'] ?? null) !== 'pass')->count())->toBe(0)
        ->and(serialize($plays))->toBe($original);
})->with([2023020161, 2023020412]);

it('produces identical full game strengths under both equal minor serving orders', function (int $gameId): void {
    $case = $this->recorded['penalties'][$gameId];
    $plays = collect($case['events'])->map(fn ($p) => (object) $p);
    $a = new NhlPenaltyTimeline($plays, $case['home'], $case['away']);
    $second = $gameId === 2023020161 ? 3528 : 830;
    $minorTeam = $gameId === 2023020161 ? 6 : 9;
    $penalties = $plays->filter(fn ($p) => $p->type_desc_key === 'penalty' && $p->seconds_in_game === $second
        && $p->event_owner_team_id === $minorTeam)->values();
    expect($penalties)->toHaveCount(2);
    $permuted = $plays->map(function ($p) use ($penalties) {
        $copy = clone $p;
        if ($p->id === $penalties[0]->id) {
            $copy->sort_order = $penalties[1]->sort_order;
        } elseif ($p->id === $penalties[1]->id) {
            $copy->sort_order = $penalties[0]->sort_order;
        }

        return $copy;
    });
    $b = new NhlPenaltyTimeline($permuted, $case['home'], $case['away']);
    foreach ($plays as $p) {
        expect($b->forEvent($p->id))->toBe($a->forEvent($p->id));
    }
    foreach (range(0, 3600) as $clock) {
        expect($b->at($case['home'], $clock))->toBe($a->at($case['home'], $clock));
    }
})->with([2023020161, 2023020412]);

it('retains order uncertainty if player specific penalty segments can differ', function (string $change): void {
    $rows = [101 => collect([['seconds' => 120, 'minor' => true, 'coincidental' => false, 'player' => 101]]),
        102 => collect([['seconds' => 120, 'minor' => true, 'coincidental' => false, 'player' => 102]])];
    $plays = collect([(object) ['id' => 1, 'period' => 1, 'seconds_in_game' => 0, 'type_desc_key' => 'period-start']]);
    if (in_array($change, ['later named penalty', 'later unknown penalty', 'penalty at conservative boundary'], true)) {
        $plays->push((object) ['id' => 2, 'period' => 1, 'seconds_in_game' => $change === 'penalty at conservative boundary' ? 340 : 110,
            'type_desc_key' => 'penalty', 'event_owner_team_id' => 1, 'duration' => 2, 'penalty_type_code' => 'MIN',
            'committed_by_player_id' => $change === 'later unknown penalty' ? null : 101]);
    }
    $timeline = new NhlPenaltyTimeline($plays, 1, 2);
    if ($change === 'double minor') {
        $rows[101]->push($rows[101]->first());
    }
    if ($change === 'major') {
        $rows[101] = collect([['seconds' => 300, 'minor' => false, 'coincidental' => false, 'player' => 101]]);
    }
    if ($change === 'unequal duration') {
        $rows[101] = collect([['seconds' => 119, 'minor' => true, 'coincidental' => false, 'player' => 101]]);
    }
    if ($change === 'coincidental') {
        $rows[101] = collect([['seconds' => 120, 'minor' => true, 'coincidental' => true, 'player' => 101]]);
    }
    if ($change === 'unknown player') {
        $rows['event-2'] = $rows[102];
        unset($rows[102]);
    }
    if ($change === 'existing active player') {
        (new ReflectionProperty($timeline, 'active'))->setValue($timeline, [1 => [['player' => 101, 'end' => 150, 'remaining' => []]]]);
    }
    if ($change === 'existing waiting player') {
        (new ReflectionProperty($timeline, 'waiting'))->setValue($timeline, [1 => [['player' => 101, 'remaining' => []]]]);
    }
    expect((new ReflectionMethod($timeline, 'equivalentMinorOrder'))->invoke($timeline, 1, collect($rows), 100))->toBeFalse();
})->with(['double minor', 'major', 'unequal duration', 'coincidental', 'unknown player', 'existing active player',
    'existing waiting player', 'later named penalty', 'later unknown penalty', 'penalty at conservative boundary']);
