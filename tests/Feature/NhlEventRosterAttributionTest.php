<?php

declare(strict_types=1);

use App\Models\Player;
use App\Models\User;
use App\Services\NhlEventRosterAttribution;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactAudit;
use App\Services\ResolveNhlUnit;
use App\Services\SumNhlGameStrengthUnits;
use App\Services\SumNhlGameUnits;
use App\Services\VerifyNhlHtmlPlayByPlay;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-30T12:00:00Z'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    $this->gameId = 2026020001;
    DB::table('nhl_games')->insert(['nhl_game_id' => $this->gameId, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2026-12-29', 'game_dow' => 'Tue', 'game_month' => 'Dec', 'game_state' => 'FINAL',
        'home_team_id' => 1, 'away_team_id' => 2, 'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'MTL']);
    $this->players = [];
    foreach ([101, 102, 103, 104, 105, 106, 107, 108, 201, 202, 203, 204, 205, 206] as $id) {
        $home = $id < 200;
        $position = in_array($id, [108, 206], true) ? 'G' : (in_array($id, [106, 107, 204, 205], true) ? 'D' : 'C');
        $this->players[$id] = Player::withoutEvents(fn () => Player::create(['nhl_id' => $id,
            'full_name' => 'Test Player'.$id, 'first_name' => 'Test', 'last_name' => 'Player'.$id,
            'position' => $position, 'pos_type' => $position === 'C' ? 'F' : $position, 'nhl_team_id' => $home ? 1 : 2]));
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => $id,
            'nhl_team_id' => $home ? 1 : 2, 'sweater_number' => $id % 100, 'position' => $position]);
        [$from, $to] = in_array($id, [101, 103], true) ? [0, 90] : (in_array($id, [104, 105], true) ? [90, 120] : [0, 120]);
        DB::table('nhl_shifts')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => $id,
            'shift_number' => 1, 'period' => 1, 'shift_start_seconds' => $from, 'shift_end_seconds' => $to,
            'shift_duration_seconds' => $to - $from, 'start_time' => '00:00', 'end_time' => '02:00',
            'team_abbrev' => $home ? 'TOR' : 'MTL', 'team_name' => $home ? 'Toronto' : 'Montreal',
            'first_name' => 'Test', 'last_name' => 'Player'.$id]);
    }
    $this->shift = function (string $type, array $ids, int $from, int $to, string $team): int {
        $unit = app(ResolveNhlUnit::class)->resolve($type, $ids, $team);

        return DB::table('nhl_unit_shifts')->insertGetId(['nhl_game_id' => $this->gameId, 'unit_id' => $unit->id,
            'team_id' => $team === 'TOR' ? 1 : 2, 'team_abbrev' => $team, 'period' => 1,
            'start_time' => '00:00', 'end_time' => '02:00', 'start_game_seconds' => $from,
            'end_game_seconds' => $to, 'seconds' => $to - $from]);
    };
    $this->before = ($this->shift)('F', [101, 102, 103], 0, 90, 'TOR');
    $this->after = ($this->shift)('F', [102, 104, 105], 90, 120, 'TOR');
    $this->otherShifts = [($this->shift)('D', [106, 107], 0, 120, 'TOR'), ($this->shift)('G', [108], 0, 120, 'TOR'),
        ($this->shift)('F', [201, 202, 203], 0, 120, 'MTL'), ($this->shift)('D', [204, 205], 0, 120, 'MTL'),
        ($this->shift)('G', [206], 0, 120, 'MTL')];
    DB::table('play_by_plays')->insert(['nhl_game_id' => $this->gameId, 'nhl_event_id' => '0', 'period' => 1,
        'period_type' => 'REG', 'seconds_in_game' => 0, 'sort_order' => 0, 'type_desc_key' => 'period-start']);
    $this->eventId = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $this->gameId, 'nhl_event_id' => '1',
        'period' => 1, 'period_type' => 'REG', 'seconds_in_game' => 90, 'time_in_period' => '01:30', 'sort_order' => 1,
        'type_desc_key' => 'shot-on-goal', 'strength' => 'EV', 'situation_code' => '1551', 'event_owner_team_id' => 1,
        'shooting_player_id' => 104, 'goalie_in_net_player_id' => 206]);
    foreach ([$this->after, ...$this->otherShifts] as $shift) {
        DB::table('event_unit_shifts')->insert(['event_id' => $this->eventId, 'unit_shift_id' => $shift]);
    }
    $this->reportUrl = 'https://example.test/PL020001.HTM';
    $this->reportHash = str_repeat('a', 64);
    DB::table('nhl_game_source_statuses')->insert(['nhl_game_id' => $this->gameId, 'source' => 'html-pbp',
        'status' => 'available', 'url' => $this->reportUrl, 'details' => json_encode(['report_sha256' => $this->reportHash])]);
    $this->proof = function (array $changes = []): void {
        if ($changes !== []) {
            DB::table('play_by_plays')->where('id', $this->eventId)->update($changes);
        }
        $event = DB::table('play_by_plays')->find($this->eventId);
        $roster = array_map(fn ($id) => ['nhl_player_id' => $id, 'team_id' => $id < 200 ? 1 : 2],
            [101, 102, 104, 106, 107, 108, 201, 202, 203, 204, 205, 206]);
        $metadata = ['provider_marker' => 'preserved', 'html_on_ice' => [
            'version' => VerifyNhlHtmlPlayByPlay::PARTICIPANT_EVIDENCE_VERSION, 'game_id' => $this->gameId,
            'event_id' => $this->eventId, 'fingerprint' => VerifyNhlHtmlPlayByPlay::participantFingerprint($event),
            'source_url' => $this->reportUrl, 'report_sha256' => $this->reportHash,
            'roster_fingerprint' => VerifyNhlHtmlPlayByPlay::participantRosterFingerprint(
                DB::table('nhl_boxscores')->where('nhl_game_id', $this->gameId)->get()),
            'players' => $roster, 'checked_at' => now()->toIso8601String(),
        ]];
        DB::table('play_by_plays')->where('id', $this->eventId)->update(['metadata' => json_encode($metadata)]);
    };
    ($this->proof)();
    $this->load = fn () => app(NhlEventRosterAttribution::class)->load($this->gameId,
        DB::table('play_by_plays')->where('nhl_game_id', $this->gameId)->get());
    $this->sum = fn () => app()->make(SumNhlGameUnits::class, ['gameId' => $this->gameId])->sum();
    $this->row = fn ($id, $strength = 'EV') => DB::table('nhl_player_game_strength_summaries')
        ->where('nhl_game_id', $this->gameId)->where('nhl_player_id', $id)->where('strength', $strength)->first();
    $this->changeProof = function (Closure $change): void {
        $metadata = json_decode(DB::table('play_by_plays')->where('id', $this->eventId)->value('metadata'), true);
        $change($metadata['html_on_ice']);
        DB::table('play_by_plays')->where('id', $this->eventId)->update(['metadata' => json_encode($metadata)]);
    };
    $this->partialConflict = function (): void {
        Player::withoutEvents(fn () => Player::create(['nhl_id' => 209, 'full_name' => 'Report Conflict',
            'first_name' => 'Report', 'last_name' => 'Conflict', 'position' => 'C', 'pos_type' => 'F']));
        DB::table('nhl_boxscores')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => 209,
            'nhl_team_id' => 2, 'sweater_number' => 9, 'position' => 'C']);
        ($this->proof)(['shooting_player_id' => 101]);
        ($this->changeProof)(function (&$proof): void {
            $proof['players'][2]['nhl_player_id'] = 103;
            $proof['players'][8]['nhl_player_id'] = 209;
        });
        $event = DB::table('play_by_plays')->find($this->eventId);
        $proof = json_decode($event->metadata, true)['html_on_ice'];
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $this->gameId)->get()->keyBy('nhl_player_id');
        $htmlPlayers = array_map(function ($p) use ($boxes): array {
            $box = $boxes[$p['nhl_player_id']];

            return ['nhl_player_id' => $p['nhl_player_id'], 'sweater_number' => $box->sweater_number,
                'position_code' => $box->position, 'team_abbrev' => $p['team_id'] === 1 ? 'TOR' : 'MTL'];
        }, $proof['players']);
        $this->mock(App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')
            ->andReturn(['playByPlay' => $this->reportUrl]);
        Http::fake([$this->reportUrl => Http::response('fixture')]);
        $this->mock(App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturn([
            ['period' => 1, 'time_in_period' => '01:30', 'type' => 'shot-on-goal', 'team' => 'TOR',
                'description' => 'TOR ONGOAL', 'on_ice_players' => $htmlPlayers],
        ]);
    };
    $this->prepareAbsence = function (): void {
        ($this->partialConflict)();
        DB::table('nhl_shifts')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => 209,
            'shift_number' => 1, 'start_time' => '02:30', 'end_time' => '03:00',
            'period' => 1, 'shift_start_seconds' => 150, 'shift_end_seconds' => 180, 'shift_duration_seconds' => 30,
            'team_abbrev' => 'MTL', 'team_name' => 'Montreal', 'first_name' => 'Report', 'last_name' => 'Conflict']);
        ($this->shift)('F', [209], 150, 180, 'MTL');
        $edge = (array) DB::table('nhl_shifts')->where('nhl_player_id', 203)->first();
        DB::table('nhl_shifts')->where('id', $edge['id'])->update(['shift_end_seconds' => 90, 'shift_duration_seconds' => 90]);
        unset($edge['id']);
        DB::table('nhl_shifts')->insert([...$edge, 'shift_number' => 2, 'shift_start_seconds' => 90,
            'shift_end_seconds' => 120, 'shift_duration_seconds' => 30]);
        foreach (DB::table('nhl_boxscores')->where('nhl_game_id', $this->gameId)->get() as $box) {
            DB::table('nhl_boxscores')->where('id', $box->id)->update(['toi_seconds' => (int) DB::table('nhl_shifts')
                ->where('nhl_game_id', $this->gameId)->where('nhl_player_id', $box->nhl_player_id)->sum('shift_duration_seconds')]);
        }
        $this->independentAbsence = DB::table('nhl_shifts')->where('nhl_game_id', $this->gameId)->get()->map(fn ($r) => (array) $r)->all();
        $this->absenceReports = ['toiAway' => ['url' => 'https://www.nhl.com/scores/htmlreports/20262027/TV020001.HTM', 'sha256' => str_repeat('b', 64)],
            'toiHome' => ['url' => 'https://www.nhl.com/scores/htmlreports/20262027/TH020001.HTM', 'sha256' => str_repeat('c', 64)]];
        $this->onAbsenceRead = null;
        $this->mock(App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(function (): array {
            if ($this->onAbsenceRead !== null) {
                ($this->onAbsenceRead)();
            }

            return ['rows' => $this->independentAbsence, 'reports' => $this->absenceReports];
        });
    };
    $this->readExclusions = function (): array {
        $event = DB::table('play_by_plays')->find($this->eventId);
        $metadata = json_decode($event->metadata, true);

        return app(NhlEventRosterAttribution::class)->excludedPlayers($event,
            array_fill_keys(array_column($metadata['html_on_ice']['players'], 'nhl_player_id'), true),
            DB::table('nhl_shifts')->where('nhl_game_id', $this->gameId)->get(),
            DB::table('nhl_boxscores')->where('nhl_game_id', $this->gameId)->get(),
            DB::table('nhl_games')->where('nhl_game_id', $this->gameId)->first(),
            DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->gameId)->where('source', 'html-toi')->first());
    };
});

afterEach(function (): void {
    $this->travelBack();
});

it('accepts independently verified mixed incoming and outgoing participants', function (): void {
    $row = ($this->load)()[$this->eventId];
    expect(array_keys($row['players']))->toContain(101, 104)->not->toContain(103, 105);
});

it('keeps roster inspection read only when its combination does not exist', function (): void {
    $before = DB::table('nhl_units')->count();
    $row = ($this->load)()[$this->eventId];
    expect($row['groups'][0]['unit_id'])->toBeNull()->and(DB::table('nhl_units')->count())->toBe($before);
});

it('credits the outgoing participant instead of the linked incoming replacement', function (): void {
    ($this->sum)();
    expect(($this->row)(101)->sf)->toBe(1)->and(($this->row)(105)->sf)->toBe(0)->and(($this->row)(104)->sf)->toBe(1);
});

it('keeps all physical player ice time unchanged', function (): void {
    ($this->sum)();
    expect(($this->row)(101)->toi)->toBe(90)->and(($this->row)(103)->toi)->toBe(90)
        ->and(($this->row)(104)->toi)->toBe(30)->and(($this->row)(105)->toi)->toBe(30)
        ->and(($this->row)(102)->toi)->toBe(120);
});

it('persists an event combination with zero shared time without creating a shift', function (): void {
    $before = DB::table('nhl_unit_shifts')->get()->toArray();
    ($this->sum)();
    $unit = app(ResolveNhlUnit::class)->resolve('F', [101, 102, 104], 'TOR');
    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'toi' => 0, 'shifts' => 0, 'sf' => 1]);
    expect(DB::table('nhl_unit_shifts')->get()->toArray())->toEqual($before);
});

it('keeps legacy combination totals aligned with strength totals', function (): void {
    ($this->sum)();
    $unit = app(ResolveNhlUnit::class)->resolve('F', [101, 102, 104], 'TOR');
    $this->assertDatabaseHas('nhl_unit_game_summaries', ['unit_id' => $unit->id, 'toi' => 0, 'sf' => 1, 'ev_sf' => 1]);
});

it('counts opponent shots against once for every verified opponent', function (): void {
    ($this->sum)();
    expect(($this->row)(201)->sa)->toBe(1)->and(($this->row)(206)->sa)->toBe(1);
});

it('keeps goal participation and its IPP denominator on the same roster', function (): void {
    ($this->proof)(['type_desc_key' => 'goal', 'scoring_player_id' => 104, 'assist1_player_id' => 101, 'assist2_player_id' => 105]);
    ($this->sum)();
    expect(($this->row)(101)->gf)->toBe(1)->and(($this->row)(101)->individual_a)->toBe(1)
        ->and((float) ($this->row)(101)->ipp)->toBe(1.0)->and(($this->row)(105)->gf)->toBe(0)
        ->and(($this->row)(105)->individual_a)->toBe(0)->and(($this->row)(104)->individual_g)->toBe(1);
});

it('keeps official individual scoring separate from on ice participation', function (): void {
    DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => 105,
        'nhl_team_id' => 1, 'g' => 2, 'a' => 1, 'pts' => 3]);
    ($this->proof)(['type_desc_key' => 'goal', 'scoring_player_id' => 104, 'assist1_player_id' => 105]);
    ($this->sum)();
    $this->assertDatabaseHas('nhl_game_summaries', ['nhl_game_id' => $this->gameId,
        'nhl_player_id' => 105, 'g' => 2, 'a' => 1, 'pts' => 3]);
    expect(($this->row)(105)->individual_pts)->toBe(0);
});

it('retains the existing linked attribution when independent evidence is absent', function (): void {
    DB::table('play_by_plays')->where('id', $this->eventId)->update(['metadata' => null]);
    ($this->sum)();
    expect(($this->row)(101)->sf)->toBe(0)->and(($this->row)(105)->sf)->toBe(1);
});

it('rejects an obsolete evidence version', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['version'] = 'old');
    expect(($this->load)())->toBeEmpty();
});

it('rejects a report digest changed since verification', function (): void {
    DB::table('nhl_game_source_statuses')->update(['details' => json_encode(['report_sha256' => str_repeat('b', 64)])]);
    expect(($this->load)())->toBeEmpty();
});

it('rejects evidence from another source url', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['source_url'] = 'https://example.test/other');
    expect(($this->load)())->toBeEmpty();
});

it('rejects evidence for another NHL game', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['game_id'] = 2026020002);
    expect(($this->load)())->toBeEmpty();
});

it('rejects evidence for another internal event', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['event_id'] = 99999);
    expect(($this->load)())->toBeEmpty();
});

it('rejects provider identity changed after verification', function (): void {
    DB::table('play_by_plays')->where('id', $this->eventId)->update(['sort_order' => 99]);
    expect(($this->load)())->toBeEmpty();
});

it('rejects game jersey mapping changed after verification', function (): void {
    DB::table('nhl_boxscores')->where('nhl_player_id', 101)->update(['sweater_number' => 99]);
    expect(($this->load)())->toBeEmpty();
});

it('rejects duplicate roster identities', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['players'][0] = $proof['players'][1]);
    expect(($this->load)())->toBeEmpty();
});

it('rejects players assigned to the wrong game team', function (): void {
    ($this->changeProof)(fn (&$proof) => $proof['players'][0]['team_id'] = 2);
    expect(($this->load)())->toBeEmpty();
});

it('rejects a roster lacking a required participant', function (): void {
    ($this->changeProof)(fn (&$proof) => array_pop($proof['players']));
    expect(($this->load)())->toBeEmpty();
});

it('rejects source participants without touching raw exposure', function (): void {
    DB::table('nhl_shifts')->where('nhl_player_id', 101)->update(['shift_end_seconds' => 89]);
    expect(($this->load)())->toBeEmpty();
});

it('does not hide a conflicting interior raw participant', function (): void {
    DB::table('nhl_shifts')->where('nhl_player_id', 103)->update(['shift_end_seconds' => 91]);
    expect(($this->load)())->toBeEmpty();
});

it('does not override penalty shot participation', function (): void {
    $metadata = json_decode(DB::table('play_by_plays')->where('id', $this->eventId)->value('metadata'), true);
    $metadata['is_penalty_shot_attempt'] = true;
    DB::table('play_by_plays')->where('id', $this->eventId)->update(['metadata' => json_encode($metadata)]);
    expect(($this->load)())->toBeEmpty();
});

it('excludes withdrawn source events', function (): void {
    DB::table('play_by_plays')->where('id', $this->eventId)->update(['withdrawn_at' => now()]);
    expect(($this->load)())->toBeEmpty();
});

it('is idempotent across repeated canonical sums', function (): void {
    ($this->sum)();
    $before = DB::table('nhl_player_game_strength_summaries')->orderBy('id')->get()->toArray();
    ($this->sum)();
    expect(DB::table('nhl_player_game_strength_summaries')->orderBy('id')->get()->toArray())->toEqual($before);
});

it('reads the calculated event combination through the existing authenticated stats page', function (): void {
    ($this->sum)();
    $unit = app(ResolveNhlUnit::class)->resolve('F', [101, 102, 104], 'TOR');
    $this->actingAs(User::factory()->create())->get(route('stats.units.index', ['season' => '20262027', 'game_type' => 2,
        'nhl_game_id' => $this->gameId, 'gp_min' => 0, 'toi_min' => 0, 'shifts_min' => 0, 'pos' => ['F']]))
        ->assertOk()->assertViewHas('units', fn ($rows) => $rows->getCollection()->contains(
            fn ($row) => (int) $row->unit_id === $unit->id && (int) $row->sf === 1 && (int) $row->toi === 0));
});

it('retains guest authentication on the existing stats read', function (): void {
    $this->get(route('stats.units.index'))->assertRedirect();
});

it('verifies event only combinations against the independent roster without requiring fake shift links', function (): void {
    ($this->sum)();
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    foreach (['units', 'on_ice'] as $type) {
        $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, $type);
        expect($finding['quality'])->toBe('pass')->and($finding['coverage'])->toBe('complete')->and($finding['issues'])->toBeEmpty();
    }
});

it('still detects corrupted event counters in a summary after roster attribution', function (): void {
    ($this->sum)();
    DB::table('nhl_player_game_strength_summaries')->where('nhl_player_id', 101)->update(['sf' => 7]);
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'on_ice');
    expect($finding['quality'])->toBe('fail')
        ->and(collect($finding['issues'])->contains(fn ($issue) => str_contains($issue, 'sf stored 7')))->toBeTrue();
});

it('keeps cross period graph links as findings even when event participants are verified', function (): void {
    ($this->sum)();
    $foreignPeriod = ($this->shift)('F', [101, 102, 104], 90, 120, 'TOR');
    DB::table('nhl_unit_shifts')->where('id', $foreignPeriod)->update(['period' => 2]);
    DB::table('event_unit_shifts')->insert(['event_id' => $this->eventId, 'unit_shift_id' => $foreignPeriod]);
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'units');
    expect($finding['quality'])->toBe('fail')
        ->and(collect($finding['issues'])->contains(fn ($issue) => str_contains($issue, 'from period 2')))->toBeTrue();
});

it('removes obsolete event only summaries when their evidence becomes invalid', function (): void {
    ($this->sum)();
    $unit = app(ResolveNhlUnit::class)->resolve('F', [101, 102, 104], 'TOR');
    ($this->changeProof)(fn (&$proof) => $proof['version'] = 'old');
    ($this->sum)();
    $this->assertDatabaseMissing('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'nhl_game_id' => $this->gameId]);
    $this->assertDatabaseMissing('nhl_unit_game_summaries', ['unit_id' => $unit->id, 'nhl_game_id' => $this->gameId]);
    expect(($this->row)(101)->sf)->toBe(0)->and(($this->row)(105)->sf)->toBe(1);
});

it('uses historical game membership when a canonical player has since moved teams', function (): void {
    DB::table('players')->where('nhl_id', 101)->update(['nhl_team_id' => 99]);
    expect(($this->load)()[$this->eventId]['players'][101]['team_id'])->toBe(1);
});

it('does not change raw provider metadata or stored exposure while summing', function (): void {
    $event = DB::table('play_by_plays')->find($this->eventId);
    $raw = DB::table('nhl_shifts')->orderBy('id')->get()->toArray();
    ($this->sum)();
    expect(DB::table('play_by_plays')->find($this->eventId)->metadata)->toBe($event->metadata)
        ->and(DB::table('nhl_shifts')->orderBy('id')->get()->toArray())->toEqual($raw);
});

it('retains the EV interpretation of a verified extra attacker roster', function (): void {
    ($this->proof)(['situation_code' => '1560', 'goalie_in_net_player_id' => 206]);
    ($this->changeProof)(function (&$proof): void {
        $proof['players'] = array_values(array_filter($proof['players'], fn ($player) => $player['nhl_player_id'] !== 108));
        $proof['players'][] = ['nhl_player_id' => 105, 'team_id' => 1];
    });
    DB::table('nhl_shifts')->where('nhl_player_id', 108)->update(['shift_end_seconds' => 90, 'shift_duration_seconds' => 90]);
    $goalie = app(ResolveNhlUnit::class)->resolve('G', [108], 'TOR');
    DB::table('nhl_unit_shifts')->where('unit_id', $goalie->id)->update(['end_game_seconds' => 90, 'seconds' => 90]);
    ($this->sum)();
    expect(($this->row)(101)->sf)->toBe(1)->and(($this->row)(105)->sf)->toBe(1)
        ->and(($this->row)(108)->sf)->toBe(0)->and(($this->row)(108)->toi)->toBe(90);
});

it('keeps an unknown penalty history unconfirmed instead of using a roster as a strength override', function (): void {
    ($this->proof)(['situation_code' => '1451', 'strength' => 'PP']);
    ($this->changeProof)(fn (&$proof) => $proof['players'] = array_values(array_filter($proof['players'], fn ($player) => $player['nhl_player_id'] !== 201)));
    expect(($this->load)())->toBeEmpty();
});

it('excludes shootout events even when their saved identity matches', function (): void {
    ($this->proof)(['period_type' => 'SO']);
    expect(($this->load)())->toBeEmpty();
});

it('attributes special team events to the verified whole unit while retaining real strength exposure', function (bool $homePenalty): void {
    $penalized = $homePenalty ? 102 : 201;
    $strength = $homePenalty ? 'PK' : 'PP';
    DB::table('nhl_shifts')->where('nhl_player_id', $penalized)->update(['shift_end_seconds' => 60, 'shift_duration_seconds' => 60]);
    DB::table('play_by_plays')->insert(['nhl_game_id' => $this->gameId, 'nhl_event_id' => '2', 'period' => 1,
        'period_type' => 'REG', 'seconds_in_game' => 60, 'time_in_period' => '01:00', 'sort_order' => 1,
        'type_desc_key' => 'penalty', 'strength' => 'EV', 'event_owner_team_id' => $homePenalty ? 1 : 2,
        'committed_by_player_id' => $penalized, 'duration' => 2, 'penalty_type_code' => 'MIN']);
    ($this->proof)(['situation_code' => $homePenalty ? '1541' : '1451', 'strength' => $strength]);
    ($this->changeProof)(fn (&$proof) => $proof['players'] = array_values(array_filter($proof['players'], fn ($player) => $player['nhl_player_id'] !== $penalized)));
    DB::table('event_unit_shifts')->delete();
    DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->gameId)->delete();
    app(\App\Services\MakeNhlGameShiftUnits::class)->make($this->gameId);
    foreach (DB::table('play_by_plays')->where('nhl_game_id', $this->gameId)->get() as $event) {
        $ending = app(\App\Services\NhlPbpEventNormalizer::class)->usesEndingExposure($event);
        $shifts = DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->gameId)
            ->where('start_game_seconds', $ending ? '<' : '<=', $event->seconds_in_game)
            ->where('end_game_seconds', $ending ? '>=' : '>', $event->seconds_in_game)->pluck('id');
        foreach ($shifts as $id) {
            DB::table('event_unit_shifts')->insert(['event_id' => $event->id, 'unit_shift_id' => $id]);
        }
    }
    ($this->sum)();
    expect(($this->row)(101, $strength)->sf)->toBe(1)->and(($this->row)(101, $strength)->toi)->toBe(30)
        ->and(($this->row)(104, $strength)->sf)->toBe(1)->and(($this->row)(105, $strength)->sf)->toBe(0);
    $members = $homePenalty ? [101, 104, 106, 107] : [101, 102, 104, 106, 107];
    $unit = app(ResolveNhlUnit::class)->resolve($strength, $members, 'TOR');
    $this->assertDatabaseHas('nhl_unit_game_strength_summaries', ['unit_id' => $unit->id, 'strength' => $strength, 'toi' => 0, 'sf' => 1]);
})->with(['power play' => false, 'penalty kill' => true]);

it('returns unavailable per sixty rates for event combinations without measured exposure', function (): void {
    ($this->sum)();
    $unit = app(ResolveNhlUnit::class)->resolve('F', [101, 102, 104], 'TOR');
    $rates = app(\App\Services\NhlStrengthStatsQuery::class)->units(['strength' => 'EV'], 'p60')->firstWhere('unit_id', $unit->id);
    $averages = app(\App\Services\NhlStrengthStatsQuery::class)->units(['strength' => 'EV'], 'pgp')->firstWhere('unit_id', $unit->id);
    expect($rates->sf)->toBeNull()->and($rates->gf)->toBeNull()->and($rates->toi)->toBe(0)
        ->and($averages->sf)->toBe(1.0);
});

it('does not turn a neutral stoppage roster into a counted combination', function (): void {
    ($this->proof)(['type_desc_key' => 'stoppage', 'event_owner_team_id' => null]);
    expect(($this->load)())->toBeEmpty();
});

it('refuses counter attribution when event ownership is not one of the game teams', function (): void {
    ($this->proof)(['event_owner_team_id' => 99]);
    expect(($this->load)())->toBeEmpty();
});

it('rolls back both summary populations and new combinations if the shared update fails', function (): void {
    $unitsBefore = DB::table('nhl_units')->count();
    $strength = Mockery::mock(SumNhlGameStrengthUnits::class, [$this->gameId])->makePartial();
    $strength->shouldReceive('legacyRows')->once()->andThrow(new \DomainException('Fixture write failure'));
    $sum = new SumNhlGameUnits($this->gameId, $strength);
    expect(fn () => $sum->sum())->toThrow(\DomainException::class, 'Fixture write failure');
    expect(DB::table('nhl_unit_game_strength_summaries')->count())->toBe(0)
        ->and(DB::table('nhl_player_game_strength_summaries')->count())->toBe(0)
        ->and(DB::table('nhl_unit_game_summaries')->count())->toBe(0)
        ->and(DB::table('nhl_units')->count())->toBe($unitsBefore);
});

it('rejects legacy payloads belonging to another game', function (): void {
    $sum = app()->make(SumNhlGameStrengthUnits::class, ['gameId' => $this->gameId]);
    expect(fn () => $sum->legacyRows(collect([['nhl_game_id' => 2026020002, 'unit_id' => 1]])))
        ->toThrow(\InvalidArgumentException::class, 'attribution game');
});

it('retains a valid teams ending unit when the opposing report has an unsupported player', function (): void {
    ($this->partialConflict)();
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    expect(DB::table('event_unit_shifts')->where('event_id', $this->eventId)->pluck('unit_shift_id')->all())
        ->toContain($this->before)->not->toContain($this->after);
});

it('does not create ice time or a participant link for the unsupported report player', function (): void {
    ($this->partialConflict)();
    $before = DB::table('nhl_shifts')->get()->toArray();
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    expect(DB::table('nhl_shifts')->get()->toArray())->toEqual($before)
        ->and(DB::table('event_unit_shifts as l')->join('nhl_unit_shifts as s', 's.id', '=', 'l.unit_shift_id')
            ->join('nhl_unit_players as u', 'u.unit_id', '=', 's.unit_id')->join('players as p', 'p.id', '=', 'u.player_id')
            ->where('l.event_id', $this->eventId)->where('p.nhl_id', 209)->exists())->toBeFalse();
});

it('reports the source roster conflict without inventing a missing link on the valid team', function (): void {
    ($this->partialConflict)();
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    ($this->sum)();
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'on_ice');
    expect($finding['quality'])->toBe('fail')
        ->and($finding['issues'])->toContain('Player 209: NHL event roster lists this player outside the raw shifts at event 1.')
        ->and(collect($finding['issues'])->contains(fn ($issue) => str_contains($issue, 'Player 101 is missing')))->toBeFalse();
});

it('counts the verified teams outgoing skaters through the normal saved-summary reader', function (): void {
    ($this->partialConflict)();
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    ($this->sum)();
    expect(($this->row)(101)->sf)->toBe(1)->and(($this->row)(103)->sf)->toBe(1)
        ->and(($this->row)(104)->sf)->toBe(0);
});

it('continues rejecting a full counted-roster override when either team is unsupported', function (): void {
    ($this->partialConflict)();
    expect(($this->load)())->toBeEmpty();
});

it('captures a supported absence without deleting provider evidence or altering ice time', function (): void {
    ($this->prepareAbsence)();
    $event = DB::table('play_by_plays')->find($this->eventId);
    $original = json_decode($event->metadata, true);
    $shifts = DB::table('nhl_shifts')->get()->toArray();
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    $saved = DB::table('play_by_plays')->find($this->eventId);
    $metadata = json_decode($saved->metadata, true);
    expect($metadata['html_roster_exclusions']['players'])->toBe([209])
        ->and($metadata['html_on_ice'])->toEqual($original['html_on_ice'])
        ->and($metadata['provider_marker'])->toBe('preserved')
        ->and($saved->updated_at)->toBe($event->updated_at)
        ->and(DB::table('nhl_shifts')->get()->toArray())->toEqual($shifts)
        ->and(($this->readExclusions)())->toBe([209 => true])
        ->and(($this->load)())->toBeEmpty();
});

it('canonical verification excludes the unsupported report entry and the independent fact check passes', function (): void {
    ($this->prepareAbsence)();
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    app(VerifyNhlHtmlPlayByPlay::class)->verify($this->gameId);
    ($this->sum)();
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'on_ice');
    $this->assertSame('pass', $finding['quality'], json_encode($finding));
    expect(($this->readExclusions)())->toBe([209 => true])
        ->and(collect($finding['issues'])->contains(fn ($issue) => str_contains($issue, 'Player 209: NHL event roster')))->toBeFalse()
        ->and(DB::table('event_unit_shifts as l')->join('nhl_unit_shifts as s', 's.id', '=', 'l.unit_shift_id')
            ->join('nhl_unit_players as u', 'u.unit_id', '=', 's.unit_id')->join('players as p', 'p.id', '=', 'u.player_id')
            ->where('l.event_id', $this->eventId)->where('p.nhl_id', 209)->exists())->toBeFalse();
    app(App\Services\NhlTierTwoFactHealth::class)->publish('20262027', 2, 'on_ice', $finding);
    $this->mock(App\Services\NhlSatPregameWorkspace::class)->shouldReceive('tierOneInventory')->andReturn(['20262027' => [$this->gameId]]);
    $admin = User::factory()->create();
    $role = App\Models\Role::firstOrCreate(['slug' => 'super-admin'], ['name' => 'Super Admin', 'level' => 99]);
    $admin->roles()->attach($role->id, ['organization_id' => null]);
    $this->actingAs($admin)->getJson('/admin/nhl-game-imports/facts?season=20262027&fact_type=on_ice&filter=all&game_id='.$this->gameId)
        ->assertOk()->assertJsonPath('games.0.quality', 'pass')->assertJsonPath('games.0.issues', []);
});

it('rejects exclusion when any participants official ice time is missing or does not match', function ($value): void {
    ($this->prepareAbsence)();
    DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['toi_seconds' => $value]);
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
})->with([null, 119, 121]);

it('requires the whole independent player timeline rather than matching total seconds alone', function (): void {
    ($this->prepareAbsence)();
    foreach ($this->independentAbsence as &$row) {
        if ($row['nhl_player_id'] === 209) {
            $row['shift_start_seconds'] = 160;
            $row['shift_end_seconds'] = 190;
        }
    }
    unset($row);
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
});

it('rejects missing wrong game and malformed independent report identities', function ($change): void {
    ($this->prepareAbsence)();
    match ($change) {
        'missing home' => $this->absenceReports = array_diff_key($this->absenceReports, ['toiHome' => true]),
        'foreign URL' => $this->absenceReports['toiAway']['url'] = 'https://www.nhl.com/scores/htmlreports/20262027/TV020002.HTM',
        'bad digest' => $this->absenceReports['toiHome']['sha256'] = 'invalid',
    };
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
})->with(['missing home', 'foreign URL', 'bad digest']);

it('never excludes a named event actor', function ($field): void {
    ($this->prepareAbsence)();
    DB::table('play_by_plays')->where('id', $this->eventId)->update([$field => 209]);
    ($this->changeProof)(function (&$proof): void {
        $proof['fingerprint'] = VerifyNhlHtmlPlayByPlay::participantFingerprint(DB::table('play_by_plays')->find($this->eventId));
    });
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
})->with(['shooting_player_id', 'blocking_player_id', 'hitting_player_id', 'hittee_player_id', 'fo_winning_player_id', 'fo_losing_player_id']);

it('does not exclude a player whose shift touches the event boundary', function (): void {
    ($this->prepareAbsence)();
    DB::table('nhl_shifts')->where('nhl_player_id', 209)->update(['shift_start_seconds' => 60, 'shift_end_seconds' => 90]);
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
});

it('invalidates saved exclusions after source or official evidence changes', function ($change): void {
    ($this->prepareAbsence)();
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBe([209 => true]);
    match ($change) {
        'shift' => DB::table('nhl_shifts')->where('nhl_player_id', 209)->update(['shift_start_seconds' => 151]),
        'official total' => DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['toi_seconds' => 119]),
        'event clock' => DB::table('play_by_plays')->where('id', $this->eventId)->update(['seconds_in_game' => 91]),
        'report identity' => DB::table('nhl_game_source_statuses')->where('source', 'html-toi')->update(['details' => '{}']),
    };
    expect(($this->readExclusions)())->toBeEmpty();
})->with(['shift', 'official total', 'event clock', 'report identity']);

it('keeps exclusion inspection read only and deterministic', function (): void {
    ($this->prepareAbsence)();
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void { $queries[] = $query->sql; });
    expect(($this->readExclusions)())->toBe([209 => true]);
    expect(collect($queries)->contains(fn ($q) => preg_match('/^\s*(insert|update|delete)/i', $q)))->toBeFalse();
});

it('rejects a foreign game independent player timeline', function (): void {
    ($this->prepareAbsence)();
    foreach ($this->independentAbsence as &$row) {
        $row['nhl_game_id'] = 2026020002;
    }
    unset($row);
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBeEmpty();
});

it('does not waive a conflicting interior participant while excluding an absent report player', function (): void {
    ($this->prepareAbsence)();
    DB::table('nhl_shifts')->where('nhl_player_id', 203)->delete();
    DB::table('nhl_shifts')->insert(['nhl_game_id' => $this->gameId, 'nhl_player_id' => 203,
        'shift_number' => 1, 'period' => 1, 'start_time' => '00:00', 'end_time' => '02:00',
        'shift_start_seconds' => 0, 'shift_end_seconds' => 120, 'shift_duration_seconds' => 120,
        'team_abbrev' => 'MTL', 'team_name' => 'Montreal', 'first_name' => 'Test', 'last_name' => 'Player203']);
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    ($this->sum)();
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'on_ice');
    expect($finding['quality'])->toBe('fail')
        ->and($finding['issues'])->toContain('Player 203: NHL event roster excludes this player despite positive raw exposure at event 1.');
});

it('fences source changes during independent absence evidence acquisition', function ($change): void {
    ($this->prepareAbsence)();
    $this->onAbsenceRead = function () use ($change): void {
        match ($change) {
            'shift' => DB::table('nhl_shifts')->where('nhl_player_id', 209)->update(['shift_start_seconds' => 151]),
            'official total' => DB::table('nhl_boxscores')->where('nhl_player_id', 102)->update(['toi_seconds' => 119]),
            'source' => DB::table('nhl_game_source_statuses')->where('source', 'html-pbp')->update(['details' => '{}']),
        };
    };
    expect(fn () => app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId))->toThrow(DomainException::class);
    expect(json_decode(DB::table('play_by_plays')->find($this->eventId)->metadata, true))->not->toHaveKey('html_roster_exclusions');
})->with(['shift', 'official total', 'source']);

it('does not rewrite unchanged event metadata on repeated absence capture', function (): void {
    ($this->prepareAbsence)();
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    $metadata = json_decode(DB::table('play_by_plays')->find($this->eventId)->metadata, true);
    $metadata['html_roster_exclusions'] = array_reverse($metadata['html_roster_exclusions'], true);
    DB::table('play_by_plays')->where('id', $this->eventId)->update(['metadata' => json_encode($metadata)]);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void { $queries[] = $query->sql; });
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(collect($queries)->contains(fn ($q) => preg_match('/^update ["`]?play_by_plays/i', $q)))->toBeFalse();
});

it('uses native shot links when same clock report rosters disagree and keeps shared roster proof when they agree', function (bool $same): void {
    ($this->proof)(['shooting_player_id' => 102]);
    $event = (array) DB::table('play_by_plays')->find($this->eventId);
    unset($event['id']);
    $second = DB::table('play_by_plays')->insertGetId([...$event, 'nhl_event_id' => 2, 'sort_order' => 2, 'metadata' => '{}']);
    $boxes = DB::table('nhl_boxscores')->get()->keyBy('nhl_player_id');
    $rows = [];
    foreach ([[101, 102, 103], $same ? [101, 102, 103] : [102, 104, 105]] as $forwards) {
        $ids = [...$forwards, 106, 107, 108, 201, 202, 203, 204, 205, 206];
        $rows[] = ['period' => 1, 'time_in_period' => '01:30', 'type' => 'shot-on-goal', 'team' => 'TOR',
            'description' => 'TOR ONGOAL', 'on_ice_players' => array_map(fn ($id) => ['nhl_player_id' => $id,
                'sweater_number' => $boxes[$id]->sweater_number, 'position_code' => $boxes[$id]->position,
                'team_abbrev' => $id < 200 ? 'TOR' : 'MTL'], $ids)];
    }
    $this->mock(App\Services\NhlHtmlPbpReportLocator::class)->shouldReceive('reportUrls')->andReturn(['playByPlay' => $this->reportUrl]);
    Http::fake([$this->reportUrl => Http::response('repeated-roster-fixture')]);
    $this->mock(App\Services\NhlHtmlPbpReportParser::class)->shouldReceive('parse')->andReturn($rows);
    app()->make(App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->gameId])->connect();
    app(VerifyNhlHtmlPlayByPlay::class)->verify($this->gameId);
    ($this->sum)();
    $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
        ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
    $finding = app(NhlTierTwoFactAudit::class)->assess($this->gameId, 'on_ice');
    $this->assertSame('pass', $finding['quality'], json_encode($finding));
    expect(($this->row)(101)->sf)->toBe($same ? 2 : 0)
        ->and(($this->row)(105)->sf)->toBe($same ? 0 : 2);
    foreach ([$this->eventId, $second] as $id) {
        $links = DB::table('event_unit_shifts')->where('event_id', $id)->pluck('unit_shift_id')->all();
        expect($links)->toContain($same ? $this->before : $this->after)->not->toContain($same ? $this->after : $this->before);
    }
})->with([false, true]);

it('excludes an independently absent nonactor on a goal without excluding its named scorer or assists', function (string $role): void {
    ($this->prepareAbsence)();
    ($this->proof)(['type_desc_key' => 'goal', 'shooting_player_id' => null, 'scoring_player_id' => 102]);
    ($this->changeProof)(function (&$proof): void {
        $proof['players'][2]['nhl_player_id'] = 103;
        $proof['players'][8]['nhl_player_id'] = 209;
    });
    if ($role !== 'nonactor') {
        DB::table('play_by_plays')->where('id', $this->eventId)->update([$role => 209]);
        ($this->changeProof)(function (&$proof): void {
            $proof['fingerprint'] = VerifyNhlHtmlPlayByPlay::participantFingerprint(DB::table('play_by_plays')->find($this->eventId));
        });
    }
    app(NhlEventRosterAttribution::class)->captureExclusions($this->gameId);
    expect(($this->readExclusions)())->toBe($role === 'nonactor' ? [209 => true] : []);
})->with(['nonactor', 'scoring_player_id', 'assist1_player_id', 'assist2_player_id']);

describe('independently corroborated even strength goal rosters', function (): void {
    beforeEach(function (): void {
        $this->goalCase = json_decode(file_get_contents(__DIR__.'/../Fixtures/nhl-goal-roster-corroboration.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->goalGameId = 2025020982;
        $this->goalEventId = 3254285;
        $game = array_intersect_key($this->goalCase['game'], array_flip(['nhl_game_id', 'season_id', 'game_type', 'game_date',
            'game_dow', 'game_month', 'game_state', 'home_team_id', 'away_team_id', 'home_team_abbrev', 'away_team_abbrev',
            'home_team_score', 'away_team_score', 'home_team_sog', 'away_team_sog', 'start_time_utc']));
        DB::table('nhl_games')->insert($game);
        foreach ($this->goalCase['players'] as $player) {
            Player::withoutEvents(fn () => Player::create($player));
        }
        foreach (['boxes' => 'nhl_boxscores', 'plays' => 'play_by_plays', 'raw' => 'nhl_shifts'] as $key => $table) {
            foreach (array_chunk($this->goalCase[$key], 30) as $page) {
                DB::table($table)->insert(array_map(function ($row) use ($key): array {
                    if ($key !== 'plays') {
                        unset($row['id']);
                    }

                    return $row;
                }, $page));
            }
        }
        $source = $this->goalCase['source'];
        unset($source['id']);
        DB::table('nhl_game_source_statuses')->insert($source);
        $mapping = [];
        foreach ($this->goalCase['graph']['units'] as $unit) {
            $mapping[$unit['id']] = app(ResolveNhlUnit::class)->resolve($unit['unit_type'],
                json_decode($unit['composition_player_ids'], true), $unit['team_abbrev'])->id;
        }
        foreach (array_chunk($this->goalCase['graph']['shifts'], 30) as $page) {
            DB::table('nhl_unit_shifts')->insert(array_map(function ($row) use ($mapping): array {
                $row['unit_id'] = $mapping[$row['unit_id']];

                return $row;
            }, $page));
        }
        foreach (array_chunk($this->goalCase['graph']['links'], 50) as $page) {
            DB::table('event_unit_shifts')->insert(array_map(function ($row): array {
                unset($row['id']);

                return $row;
            }, $page));
        }
        $this->goalHtml = $this->goalCase['gs_html'];
        $this->goalHttpStatus = 200;
        Http::fake(['https://www.nhl.com/scores/htmlreports/20252026/GS020982.HTM' =>
            fn () => Http::response($this->goalHtml, $this->goalHttpStatus)]);
        $this->mock(\App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturn($this->goalCase['toi']);
        $this->goalCapture = fn () => app(NhlEventRosterAttribution::class)->captureExclusions($this->goalGameId);
        $this->goalLoad = fn () => app(NhlEventRosterAttribution::class)->load($this->goalGameId,
            DB::table('play_by_plays')->where('nhl_game_id', $this->goalGameId)->get());
        $this->goalMetadata = fn () => json_decode(DB::table('play_by_plays')->find($this->goalEventId)->metadata, true);
        $this->changeGoalSummary = function (int $column, string $text): void {
            $document = new \DOMDocument();
            @$document->loadHTML($this->goalHtml);
            foreach ((new \DOMXPath($document))->query('//tr') as $row) {
                $cells = [];
                foreach ($row->childNodes as $cell) {
                    if ($cell->nodeType === XML_ELEMENT_NODE && strtolower($cell->nodeName) === 'td') {
                        $cells[] = $cell;
                    }
                }
                if (count($cells) === 10 && trim($cells[0]->textContent) === '4' && trim($cells[2]->textContent) === '19:59') {
                    $cells[$column]->nodeValue = $text;
                }
            }
            $this->goalHtml = $document->saveHTML();
        };

    });

    it('captures official goal corroboration without editing the reported roster or raw ice time', function (): void {
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray();
        $original = ($this->goalMetadata)()['html_on_ice'];
        ($this->goalCapture)();
        expect(($this->goalMetadata)())->toHaveKey('html_goal_roster')
            ->and(($this->goalMetadata)()['html_on_ice'])->toBe($original)
            ->and(DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray())->toEqual($raw);
        $rosters = ($this->goalLoad)();
        expect($rosters)->toHaveKey($this->goalEventId)
            ->and(array_keys($rosters[$this->goalEventId]['players']))->toContain(8477500, 8476419)
            ->and(array_keys($rosters[$this->goalEventId]['players']))->not->toContain(8475231, 8477960);
    });

    it('recalculates the frozen whole game from corroborated goal counts while retaining physical evidence', function (): void {
        ($this->goalCapture)();
        $native = [DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray(),
            DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray(),
            DB::table('event_unit_shifts')->whereIn('unit_shift_id', DB::table('nhl_unit_shifts')
                ->where('nhl_game_id', $this->goalGameId)->select('id'))->get()->toArray()];
        app()->make(SumNhlGameUnits::class, ['gameId' => $this->goalGameId])->sum();
        $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
            ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
        foreach (['units', 'on_ice'] as $type) {
            $finding = app(NhlTierTwoFactAudit::class)->assess($this->goalGameId, $type);
            expect($finding['issues'])->toBe([])->and($finding['unchecked'])->toBe([])
                ->and($finding['coverage'])->toBe('complete')->and($finding['quality'])->toBe('pass');
        }
        $totals = DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $this->goalGameId)
            ->orderBy('nhl_player_id')->orderBy('strength')->get()->toArray();
        app()->make(SumNhlGameUnits::class, ['gameId' => $this->goalGameId])->sum();
        expect(DB::table('nhl_player_game_strength_summaries')->where('nhl_game_id', $this->goalGameId)
            ->orderBy('nhl_player_id')->orderBy('strength')->get()->toArray())->toEqual($totals)
            ->and([DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray(),
                DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->goalGameId)->get()->toArray(),
                DB::table('event_unit_shifts')->whereIn('unit_shift_id', DB::table('nhl_unit_shifts')
                    ->where('nhl_game_id', $this->goalGameId)->select('id'))->get()->toArray()])->toEqual($native);
        Http::assertSentCount(1);
    });

    it('declines incomplete or contradictory independent goal evidence', function (string $case): void {
        match ($case) {
            'missing report' => $this->goalHttpStatus = 404,
            'error document' => $this->goalHtml = '<html>Unavailable</html>',
            'missing goal row' => ($this->changeGoalSummary)(3, 'SO'),
            'wrong goal clock' => ($this->changeGoalSummary)(2, '00:01'),
            'wrong goal owner' => ($this->changeGoalSummary)(4, 'BOS'),
            'wrong scorer' => ($this->changeGoalSummary)(5, '44 J.PAGEAU(1)'),
            'wrong assist' => ($this->changeGoalSummary)(6, '14 B.HORVAT(1)'),
            'missing roster member' => ($this->changeGoalSummary)(8, '3, 6, 14, 27, 30'),
            'duplicate roster member' => ($this->changeGoalSummary)(8, '3, 6, 14, 27, 30, 30'),
            'unknown roster member' => ($this->changeGoalSummary)(8, '3, 6, 14, 27, 30, 99'),
            'official plus minus differs' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8475231)->increment('plus_minus'),
            'official goals differ' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8477500)->increment('goals'),
            'official assists differ' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8476419)->increment('assists'),
            'official points differ' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8477500)->increment('points'),
            'official ice time differs' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8477500)->increment('toi_seconds'),
            'official participant missing' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8475231)->delete(),
            'independent shift differs' => $this->goalCase['toi']['rows'][0]['shift_start_seconds']++,
            'scorer changed without provider metadata' => DB::table('play_by_plays')->where('id', $this->goalEventId)->update(['scoring_player_id' => 8475231]),
            'goal withdrawn' => DB::table('play_by_plays')->where('id', $this->goalEventId)->update(['withdrawn_at' => now()]),
        };
        if ($case === 'independent shift differs') {
            $this->mock(\App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturn($this->goalCase['toi']);
        }
        ($this->goalCapture)();
        expect(($this->goalMetadata)())->not->toHaveKey('html_goal_roster')
            ->and(($this->goalLoad)())->not->toHaveKey($this->goalEventId);
    })->with(['missing report', 'error document', 'missing goal row', 'wrong goal clock', 'wrong goal owner', 'wrong scorer',
        'wrong assist', 'missing roster member', 'duplicate roster member', 'unknown roster member', 'official plus minus differs',
        'official goals differ', 'official assists differ', 'official points differ', 'official ice time differs',
        'official participant missing', 'independent shift differs', 'scorer changed without provider metadata', 'goal withdrawn']);


    it('invalidates saved goal corroboration when bound sources change without fetching or rewriting evidence', function (string $case): void {
        ($this->goalCapture)();
        $changeProof = function (Closure $change): void {
            $metadata = ($this->goalMetadata)();
            $change($metadata['html_goal_roster']);
            DB::table('play_by_plays')->where('id', $this->goalEventId)->update(['metadata' => json_encode($metadata)]);
        };
        $changeSource = function (Closure $change): void {
            $row = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->goalGameId)->where('source', 'html-pbp')->first();
            $details = json_decode($row->details, true);
            $change($details);
            DB::table('nhl_game_source_statuses')->where('id', $row->id)->update(['details' => json_encode($details)]);
        };
        match ($case) {
            'proof version' => $changeProof(function (&$p): void { $p['version'] = 'unsupported'; }),
            'proof game' => $changeProof(function (&$p): void { $p['game_id']++; }),
            'proof event' => $changeProof(function (&$p): void { $p['event_id']++; }),
            'proof event signature' => $changeProof(function (&$p): void { $p['event_fingerprint'] = str_repeat('0', 64); }),
            'proof input signature' => $changeProof(function (&$p): void { $p['input_signature'] = str_repeat('0', 64); }),
            'foreign summary URL' => $changeSource(function (&$d): void { $d['goal_summary_report']['url'] = 'https://example.test/GS.HTM'; }),
            'summary digest changed' => $changeSource(function (&$d): void { $d['goal_summary_report']['sha256'] = str_repeat('c', 64); }),
            'summary player changed' => $changeSource(function (&$d): void { $d['goal_summary_report']['goals'][0]['players'][0] = 8475231; }),
            'summary actor changed' => $changeSource(function (&$d): void { $d['goal_summary_report']['goals'][0]['scorer'] = 8475231; }),
            'summary artifact missing' => $changeSource(function (&$d): void { unset($d['goal_summary_report']); }),
            'PBP digest changed' => $changeSource(function (&$d): void { $d['report_sha256'] = str_repeat('c', 64); }),
            'TOI unavailable' => DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->goalGameId)
                ->where('source', 'html-toi')->update(['status' => 'unavailable']),
            'official statistic changed' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->goalGameId)
                ->where('nhl_player_id', 8475231)->increment('plus_minus'),
            'raw interval changed' => DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->where('nhl_player_id', 8477500)
                ->where('period', 1)->limit(1)->update(['shift_start_seconds' => DB::raw('shift_start_seconds + 1'), 'shift_end_seconds' => DB::raw('shift_end_seconds + 1')]),
            'scorer changed' => DB::table('play_by_plays')->where('id', $this->goalEventId)->update(['scoring_player_id' => 8475231]),
        };
        $metadata = DB::table('play_by_plays')->find($this->goalEventId)->metadata;
        Bus::fake();
        expect(($this->goalLoad)())->not->toHaveKey($this->goalEventId)
            ->and(DB::table('play_by_plays')->find($this->goalEventId)->metadata)->toBe($metadata);
        Http::assertSentCount(1);
        Bus::assertNothingDispatched();
    })->with(['proof version', 'proof game', 'proof event', 'proof event signature', 'proof input signature', 'foreign summary URL',
        'summary digest changed', 'summary player changed', 'summary actor changed', 'summary artifact missing', 'PBP digest changed',
        'TOI unavailable', 'official statistic changed', 'raw interval changed', 'scorer changed']);

    it('retains valid goal corroboration across observation clocks and JSON object key order', function (): void {
        ($this->goalCapture)();
        $metadata = ($this->goalMetadata)();
        $metadata['html_goal_roster'] = array_reverse($metadata['html_goal_roster'], true);
        DB::table('play_by_plays')->where('id', $this->goalEventId)->update(['metadata' => json_encode($metadata)]);
        $row = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->goalGameId)->where('source', 'html-pbp')->first();
        $details = json_decode($row->details, true);
        $details['goal_summary_report'] = array_reverse($details['goal_summary_report'], true);
        foreach ($details['goal_summary_report']['goals'] as &$goal) {
            $goal = array_reverse($goal, true);
        }
        unset($goal);
        DB::table('nhl_game_source_statuses')->where('id', $row->id)->update(['details' => json_encode($details), 'checked_at' => now()->addHour()]);
        DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->update(['updated_at' => now()->addHour()]);
        expect(($this->goalLoad)())->toHaveKey($this->goalEventId);
        $before = DB::table('play_by_plays')->find($this->goalEventId)->metadata;
        ($this->goalCapture)();
        expect(DB::table('play_by_plays')->find($this->goalEventId)->metadata)->toBe($before)
            ->and(($this->goalLoad)())->toHaveKey($this->goalEventId);
        Http::assertSentCount(2);
    });

    it('fences actual source changes during independent goal report acquisition', function (): void {
        Http::fake(['https://www.nhl.com/scores/htmlreports/20252026/GS020982.HTM' => function () {
            DB::table('nhl_shifts')->where('nhl_game_id', $this->goalGameId)->where('nhl_player_id', 8477500)->where('period', 1)->limit(1)
                ->update(['shift_start_seconds' => DB::raw('shift_start_seconds + 1'), 'shift_end_seconds' => DB::raw('shift_end_seconds + 1')]);

            return Http::response($this->goalHtml);
        }]);
        expect(fn () => ($this->goalCapture)())->toThrow(\DomainException::class, 'sources changed during goal-roster corroboration');
        expect(($this->goalMetadata)())->not->toHaveKey('html_goal_roster');
        $details = json_decode(DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->goalGameId)
            ->where('source', 'html-pbp')->value('details'), true);
        expect($details)->not->toHaveKey('goal_summary_report');
    });

});

describe('uniquely corroborated nonactor roster replacements', function (): void {
    beforeEach(function (): void {
        $this->replacementCase = json_decode(file_get_contents(__DIR__.'/../Fixtures/nhl-roster-replacement.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->replacementGame = 2023020302;
        $case = $this->replacementCase;
        DB::table('nhl_games')->insert($case['game']);
        foreach ($case['players'] as $player) {
            Player::withoutEvents(fn () => Player::create($player));
        }
        foreach (['boxes' => 'nhl_boxscores', 'plays' => 'play_by_plays', 'raw' => 'nhl_shifts'] as $key => $table) {
            foreach (array_chunk($case[$key], 30) as $page) {
                DB::table($table)->insert(array_map(function ($row) use ($key): array {
                    if ($key !== 'plays') {
                        unset($row['id']);
                    }
                    return $row;
                }, $page));
            }
        }
        $source = $case['source'];
        unset($source['id']);
        DB::table('nhl_game_source_statuses')->insert($source);
        $mapping = [];
        foreach ($case['graph']['units'] as $unit) {
            $mapping[$unit['id']] = app(ResolveNhlUnit::class)->resolve($unit['unit_type'],
                json_decode($unit['composition_player_ids'], true), $unit['team_abbrev'])->id;
        }
        foreach (array_chunk($case['graph']['shifts'], 30) as $page) {
            DB::table('nhl_unit_shifts')->insert(array_map(function ($row) use ($mapping): array {
                $row['unit_id'] = $mapping[$row['unit_id']];
                return $row;
            }, $page));
        }
        foreach (array_chunk($case['graph']['links'], 50) as $page) {
            DB::table('event_unit_shifts')->insert(array_map(function ($row): array {
                unset($row['id']);
                return $row;
            }, $page));
        }
        $this->replacementEvent = (int) DB::table('play_by_plays')->where('nhl_game_id', $this->replacementGame)->where('nhl_event_id', '208')->value('id');
        $this->replacementReports = $case['toi'];
        $this->mock(\App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(fn () => $this->replacementReports);
        Http::fake(['*GS*.HTM' => Http::response('', 503)]);
        $this->replacementCapture = fn () => app(NhlEventRosterAttribution::class)->captureExclusions($this->replacementGame);
        $this->replacementMetadata = fn () => json_decode(DB::table('play_by_plays')->find($this->replacementEvent)->metadata, true);
        $this->replacementLoad = fn () => app(NhlEventRosterAttribution::class)->load($this->replacementGame,
            DB::table('play_by_plays')->where('nhl_game_id', $this->replacementGame)->get());
    });

    it('corrects the unique independently witnessed Hamonic Sanderson swap without rewriting the report or raw intervals', function (): void {
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson();
        $original = ($this->replacementMetadata)()['html_on_ice'];
        ($this->replacementCapture)();
        $metadata = ($this->replacementMetadata)();
        expect($metadata)->toHaveKey('html_roster_replacement')->and($metadata['html_on_ice'])->toBe($original)
            ->and($metadata['html_roster_replacement']['removed_player_id'])->toBe(8482105)
            ->and($metadata['html_roster_replacement']['added_player_id'])->toBe(8474612);
        $event = DB::table('play_by_plays')->find($this->replacementEvent);
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $this->replacementGame)->get();
        $source = DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->replacementGame)->where('source', 'html-pbp')->first();
        $reported = app(NhlEventRosterAttribution::class)->confirmed($event, $source,
            VerifyNhlHtmlPlayByPlay::participantRosterFingerprint($boxes),
            $boxes->mapWithKeys(fn ($b) => [(int) $b->nhl_player_id => (int) $b->nhl_team_id])->all(),
            DB::table('nhl_games')->where('nhl_game_id', $this->replacementGame)->first(),
            DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->get());
        expect($reported)->toHaveKey(8482105)->not->toHaveKey(8474612);
        $roster = ($this->replacementLoad)()[$this->replacementEvent]['players'];
        expect($roster)->toHaveKey(8474612)->not->toHaveKey(8482105)
            ->and(DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson())->toBe($raw);
    });

    it('recalculates both counter populations and passes independent graph and on ice checks with the unique replacement', function (): void {
        ($this->replacementCapture)();
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson();
        $shifts = DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson();
        $links = DB::table('event_unit_shifts')->whereIn('unit_shift_id', DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->replacementGame)->select('id'))->orderBy('id')->get()->toJson();
        $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
            ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
        foreach ([1, 2] as $iteration) {
            app()->make(SumNhlGameUnits::class, ['gameId' => $this->replacementGame])->sum();
            foreach (['units', 'on_ice'] as $type) {
                $audit = app(NhlTierTwoFactAudit::class)->assess($this->replacementGame, $type);
                expect($audit['quality'])->toBe('pass')->and($audit['coverage'])->toBe('complete')
                    ->and($audit['issues'])->toBe([])->and($audit['unchecked'])->toBe([]);
            }
        }
        expect(DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson())->toBe($raw)
            ->and(DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson())->toBe($shifts)
            ->and(DB::table('event_unit_shifts')->whereIn('unit_shift_id', DB::table('nhl_unit_shifts')->where('nhl_game_id', $this->replacementGame)->select('id'))->orderBy('id')->get()->toJson())->toBe($links);
    });

    it('retains the original roster conflict when a unique nonactor replacement is not fully corroborated', function (string $case): void {
        $event = DB::table('play_by_plays')->find($this->replacementEvent);
        $metadata = json_decode($event->metadata, true);
        $eventChanges = [];
        match ($case) {
            'missing reports' => $this->replacementReports = ['reports' => [], 'rows' => []],
            'wrong report URL' => $this->replacementReports['reports']['toiHome']['url'] = 'https://invalid.example/TH.HTM',
            'bad report digest' => $this->replacementReports['reports']['toiAway']['sha256'] = 'unknown',
            'independent interval changed' => $this->replacementReports['rows'][0]['shift_end_seconds']++,
            'official total changed' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8474612)->increment('toi_seconds'),
            'removed player is shooter' => $eventChanges = ['shooting_player_id' => 8482105],
            'added player is shooter' => $eventChanges = ['shooting_player_id' => 8474612],
            'wrong position group' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8482105)->update(['position' => 'C']),
            'goalie replacement' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8482105)->update(['position' => 'G']),
            'not even strength' => $eventChanges = ['strength' => 'PP'],
            'no named shooter' => $eventChanges = ['shooting_player_id' => null],
            'no opposing goalie' => $eventChanges = ['goalie_in_net_player_id' => null],
            'penalty shot' => $metadata['is_penalty_shot_attempt'] = true,
            'wrong population' => $eventChanges = ['situation_code' => '1451'],
            'shootout' => $eventChanges = ['period_type' => 'SO'],
            'withdrawn' => $eventChanges = ['withdrawn_at' => now()],
        };
        if ($eventChanges !== []) {
            DB::table('play_by_plays')->where('id', $this->replacementEvent)->update($eventChanges);
            $metadata['html_on_ice']['fingerprint'] = VerifyNhlHtmlPlayByPlay::participantFingerprint(DB::table('play_by_plays')->find($this->replacementEvent));
        }
        DB::table('play_by_plays')->where('id', $this->replacementEvent)->update(['metadata' => json_encode($metadata)]);
        ($this->replacementCapture)();
        expect(($this->replacementMetadata)())->not->toHaveKey('html_roster_replacement');
    })->with(['missing reports', 'wrong report URL', 'bad report digest', 'independent interval changed', 'official total changed',
        'removed player is shooter', 'added player is shooter', 'wrong position group', 'goalie replacement', 'not even strength',
        'no named shooter', 'no opposing goalie', 'penalty shot', 'wrong population', 'shootout', 'withdrawn']);

    it('invalidates a saved replacement after a proof source or history change without fetching or repairing', function (string $case): void {
        ($this->replacementCapture)();
        expect(($this->replacementMetadata)())->toHaveKey('html_roster_replacement');
        $metadata = ($this->replacementMetadata)();
        match ($case) {
            'version' => $metadata['html_roster_replacement']['version'] = 'unknown',
            'game' => $metadata['html_roster_replacement']['game_id']++,
            'event' => $metadata['html_roster_replacement']['event_id']++,
            'event fingerprint' => $metadata['html_roster_replacement']['event_fingerprint'] = str_repeat('0', 64),
            'source signature' => $metadata['html_roster_replacement']['input_signature'] = str_repeat('0', 64),
            'roster signature' => $metadata['html_roster_replacement']['roster_signature'] = str_repeat('0', 64),
            'added identity' => $metadata['html_roster_replacement']['added_player_id'] = 8474613,
            'removed identity type' => $metadata['html_roster_replacement']['removed_player_id'] = '8482105',
            'missing reports' => DB::table('nhl_game_source_statuses')->where('nhl_game_id', $this->replacementGame)->where('source', 'html-toi')->delete(),
            'official exposure' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8474612)->increment('toi_seconds'),
            'raw exposure' => DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8474612)->limit(1)->increment('shift_start_seconds'),
            'new penalty history' => DB::table('play_by_plays')->insert(['nhl_game_id' => $this->replacementGame, 'nhl_event_id' => 'new',
                'period' => 2, 'period_type' => 'REG', 'seconds_in_game' => 1540, 'type_desc_key' => 'penalty', 'duration' => 2,
                'penalty_type_code' => 'MIN', 'event_owner_team_id' => 9, 'committed_by_player_id' => 8480801]),
        };
        DB::table('play_by_plays')->where('id', $this->replacementEvent)->update(['metadata' => json_encode($metadata)]);
        $before = DB::table('play_by_plays')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson();
        expect(($this->replacementLoad)())->not->toHaveKey($this->replacementEvent)
            ->and(DB::table('play_by_plays')->where('nhl_game_id', $this->replacementGame)->orderBy('id')->get()->toJson())->toBe($before);
        Http::assertNothingSent();
        Bus::assertNothingDispatched();
    })->with(['version', 'game', 'event', 'event fingerprint', 'source signature', 'roster signature', 'added identity',
        'removed identity type', 'missing reports', 'official exposure', 'raw exposure', 'new penalty history']);

    it('keeps a replacement stable across observation clocks JSON ordering and duplicate capture', function (): void {
        ($this->replacementCapture)();
        $metadata = ($this->replacementMetadata)();
        $metadata['html_roster_replacement'] = array_reverse($metadata['html_roster_replacement'], true);
        DB::table('play_by_plays')->where('id', $this->replacementEvent)->update(['metadata' => json_encode($metadata)]);
        DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->update(['updated_at' => now()->addMinute()]);
        $before = ($this->replacementMetadata)();
        ($this->replacementCapture)();
        expect(($this->replacementMetadata)())->toBe($before)
            ->and(($this->replacementLoad)())->toHaveKey($this->replacementEvent);
        Http::assertNothingSent();
    });

    it('rejects a concurrent raw source change before publishing a replacement', function (): void {
        $reports = $this->replacementReports;
        $this->mock(\App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturnUsing(function () use ($reports): array {
            DB::table('nhl_shifts')->where('nhl_game_id', $this->replacementGame)->where('nhl_player_id', 8474612)->limit(1)->increment('shift_start_seconds');
            return $reports;
        });
        expect(fn () => ($this->replacementCapture)())->toThrow(\DomainException::class, 'sources changed during roster exclusion verification');
        expect(($this->replacementMetadata)())->not->toHaveKey('html_roster_replacement');
    });

});

describe('whole game verification with an empty net goal report', function (): void {
    beforeEach(function (): void {
        $this->emptyNetCase = json_decode(file_get_contents(__DIR__.'/../Fixtures/nhl-empty-net-goal-report.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->emptyNetGame = 2026020167;
        DB::table('nhl_games')->insert($this->emptyNetCase['game']);
        foreach ($this->emptyNetCase['players'] as $player) {
            Player::withoutEvents(fn () => Player::create($player));
        }
        foreach (['boxes' => 'nhl_boxscores', 'events' => 'play_by_plays', 'raw' => 'nhl_shifts', 'sources' => 'nhl_game_source_statuses'] as $key => $table) {
            foreach (array_chunk($this->emptyNetCase[$key], 20) as $page) {
                DB::table($table)->insert($page);
            }
        }
        $this->emptyNetHtml = $this->emptyNetCase['gs_html'];
        Http::fake(['https://www.nhl.com/scores/htmlreports/20262027/GS020167.HTM' =>
            fn () => Http::response($this->emptyNetHtml), '*' => Http::response('', 404)]);
        $this->mock(\App\Services\ImportNhlHtmlToiShifts::class)->shouldReceive('readReports')->andReturn($this->emptyNetCase['independent']);
        $this->emptyNetCapture = fn () => app(NhlEventRosterAttribution::class)->captureExclusions($this->emptyNetGame);
        $this->emptyNetLoad = fn () => app(NhlEventRosterAttribution::class)->load($this->emptyNetGame,
            DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->get());
    });

    it('verifies all nine goals including EV EN before accepting the disputed even strength goal', function (): void {
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $this->emptyNetGame)->get()->toArray();
        ($this->emptyNetCapture)();
        $goal = DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '815')->first();
        expect(json_decode($goal->metadata, true))->toHaveKey('html_goal_roster')
            ->and(($this->emptyNetLoad)())->toHaveKey($goal->id)
            ->and(($this->emptyNetLoad)()[$goal->id]['players'])->toHaveKeys([8470613, 8475754, 8476312, 8477476])
            ->and(DB::table('nhl_shifts')->where('nhl_game_id', $this->emptyNetGame)->get()->toArray())->toEqual($raw);
    });

    it('normalizes recognized empty net report labels without changing the report roster', function (string $label, string $strength): void {
        $html = str_replace('EV-EN', $label, $this->emptyNetHtml);
        $game = DB::table('nhl_games')->where('nhl_game_id', $this->emptyNetGame)->first();
        $boxes = DB::table('nhl_boxscores')->where('nhl_game_id', $this->emptyNetGame)->get();
        $goals = (new ReflectionMethod(NhlEventRosterAttribution::class, 'parseGoalSummary'))
            ->invoke(app(NhlEventRosterAttribution::class), $html, $boxes, $game);
        expect($goals)->toHaveCount(9)->and($goals[8]['strength'])->toBe($strength)
            ->and($goals[8]['empty_net'])->toBeTrue()->and($goals[8]['scorer'])->toBe(8480039)
            ->and($goals[8]['players'])->toHaveCount(12);
    })->with(['even strength' => ['EV-EN', 'EV'], 'power play' => ['PP-EN', 'PP'], 'short handed' => ['SH-EN', 'PK']]);

    it('retains all independent quality guards when the empty net goal evidence contradicts saved sources', function (string $change): void {
        match ($change) {
            'unknown strength label' => $this->emptyNetHtml = str_replace('EV-EN', 'UNKNOWN-EN', $this->emptyNetHtml),
            'missing goal' => DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '1125')->delete(),
            'goalie present' => DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '1125')
                ->update(['goalie_in_net_player_id' => 8476883, 'situation_code' => '1551']),
            'opposing goalie code present' => DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '1125')
                ->update(['situation_code' => '1551']),
            'wrong net empty' => DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '1125')
                ->update(['situation_code' => '1560']),
            'official scoring differs' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_player_id', 8480039)->increment('goals'),
            'official plus minus differs' => DB::table('nhl_boxscores')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_player_id', 8476312)->increment('plus_minus'),
        };
        ($this->emptyNetCapture)();
        $goal = DB::table('play_by_plays')->where('nhl_game_id', $this->emptyNetGame)->where('nhl_event_id', '815')->first();
        expect(json_decode($goal->metadata, true))->not->toHaveKey('html_goal_roster')
            ->and(($this->emptyNetLoad)())->not->toHaveKey($goal->id);
    })->with(['unknown strength label', 'missing goal', 'goalie present', 'opposing goalie code present', 'wrong net empty',
        'official scoring differs', 'official plus minus differs']);

    it('keeps measured exposure while the canonical rebuild verifies the corrected event counts', function (): void {
        $this->mock(NhlTierOneHealth::class)->shouldReceive('assessGame')->andReturnUsing(fn ($game, $ignoreRepairId = null, $onlySource = null) =>
            ['sources' => [$onlySource => ['coverage' => 'complete', 'quality' => 'pass', 'issues' => [], 'unchecked' => []]]]);
        $raw = DB::table('nhl_shifts')->where('nhl_game_id', $this->emptyNetGame)->get()->toArray();
        app(\App\Services\MakeNhlGameShiftUnits::class)->make($this->emptyNetGame);
        app()->make(\App\Services\ConnectEventsToUnitShifts::class, ['gameId' => $this->emptyNetGame])->connect();
        ($this->emptyNetCapture)();
        app()->make(SumNhlGameUnits::class, ['gameId' => $this->emptyNetGame])->sum();
        foreach (['units', 'on_ice'] as $dataset) {
            $finding = app(NhlTierTwoFactAudit::class)->assess($this->emptyNetGame, $dataset);
            expect($finding['issues'])->toBe([])->and($finding['unchecked'])->toBe([])
                ->and($finding['coverage'])->toBe('complete')->and($finding['quality'])->toBe('pass');
        }
        expect(DB::table('nhl_shifts')->where('nhl_game_id', $this->emptyNetGame)->get()->toArray())->toEqual($raw);
    });
})->group('empty-net-goal-report');
