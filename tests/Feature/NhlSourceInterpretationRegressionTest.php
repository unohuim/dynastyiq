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
        $this->assertDatabaseHas('nhl_game_source_statuses', ['nhl_game_id' => $id, 'source' => 'html-toi', 'reason' => 'tv_th_reconciliation']);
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
});

it('retains Tkachuks independently witnessed shift instead of a same-duration alternative', function (): void {
    ($this->assertRecordedShift)(2023021013);
});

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
