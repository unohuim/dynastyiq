<?php

declare(strict_types=1);

use App\Jobs\RefreshNhlGameCorrectionsJob;
use App\Services\ImportNhlBoxscore;
use App\Services\ImportNHLPlayByPlay;
use App\Services\ImportNhlShifts;
use App\Services\NhlGameVerificationSchedules;
use App\Services\NhlPregameDependencies;
use App\Services\NhlScheduleRefresh;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01T03:00:00Z'));
    Bus::fake();
    Http::preventStrayRequests();
    $sequence = 0;
    Str::createUuidsUsing(function () use (&$sequence) {
        return \Ramsey\Uuid\Uuid::fromString(sprintf('33333333-3333-4333-8333-%012d', ++$sequence));
    });
    $this->schedules = app(NhlGameVerificationSchedules::class);
    $this->id = 2026020001;
    DB::table('nhl_games')->insert([
        'nhl_game_id' => $this->id, 'season_id' => '20262027', 'game_type' => 2, 'game_state' => 'FINAL',
        'game_date' => '2026-12-31', 'start_time_utc' => '2027-01-01 00:00:00',
        'game_dow' => 'Thursday', 'game_month' => 'December', 'home_team_id' => 1, 'away_team_id' => 2,
        'home_team_score' => 2, 'away_team_score' => 1, 'home_team_sog' => 20, 'away_team_sog' => 18,
    ]);
    $this->enable = fn (string $source) => DB::table('nhl_tier_one_source_monitors')->insert([
        'source' => $source, 'season_id' => '20262027', 'game_type' => 2, 'is_enabled' => true, 'status' => 'monitoring',
    ]);
    $this->slot = fn (string $dataset = 'day7:schedule') => DB::table(NhlGameVerificationSchedules::TABLE)
        ->where('nhl_game_id', $this->id)->where('dataset', $dataset)->firstOrFail();
    $this->claim = function (): RefreshNhlGameCorrectionsJob {
        ($this->enable)('schedule');
        $this->schedules->dispatchCorrections();
        $this->travel(7)->days();
        $this->schedules->dispatchCorrections();

        return Bus::dispatched(RefreshNhlGameCorrectionsJob::class)->sole();
    };
    $this->pass = fn (): array => ['checked_at' => now()->format('Y-m-d\TH:i:s.vP'),
        'coverage' => 'complete', 'quality' => 'pass'];
    $this->due = fn (string $dataset): bool => $this->schedules->due(DB::table('nhl_games'), $dataset)->exists();
});

afterEach(function (): void {
    Str::createUuidsNormally();
    $this->travelBack();
});

it('waits seven full days from observing a newly finished game', function (): void {
    ($this->enable)('schedule');
    $this->schedules->dispatchCorrections();
    expect(($this->slot)()->refresh_due_at)->toBe(now()->addDays(7)->toDateTimeString());
    $this->travel(7 * 86400 - 1)->seconds();
    $this->schedules->dispatchCorrections();
    Bus::assertNothingDispatched();
});

it('uses the existing ingestion queue and shared import lock at the deadline', function (): void {
    $job = ($this->claim)();
    expect($job->gameId)->toBe($this->id)->and($job->queue)->toBe('games-processing')
        ->and($job->middleware()[0]->key)->toBe('nhl-game-import:'.$this->id)
        ->and($job->middleware()[0]->shareKey)->toBeTrue();
});

it('never books a retroactive provider run for the historical backlog', function (): void {
    DB::table('nhl_games')->update(['game_date' => '2022-10-15', 'start_time_utc' => '2022-10-15 22:00:00']);
    ($this->enable)('schedule');
    $this->schedules->dispatchCorrections();
    $this->assertDatabaseCount(NhlGameVerificationSchedules::TABLE, 0);
    Bus::assertNothingDispatched();
});

it('uses the game date for a recently completed game already present at rollout', function (): void {
    DB::table('nhl_games')->update(['game_date' => '2026-12-28', 'start_time_utc' => '2026-12-28 21:00:00']);
    $this->schedules->dispatchCorrections();
    expect(($this->slot)()->refresh_due_at)->toBe('2027-01-04 23:59:59');
});

it('waits for a game to become final before starting the timer', function (): void {
    DB::table('nhl_games')->update(['game_state' => 'LIVE']);
    $this->schedules->dispatchCorrections();
    $this->assertDatabaseCount(NhlGameVerificationSchedules::TABLE, 0);
    DB::table('nhl_games')->update(['game_state' => 'OFF']);
    $this->schedules->dispatchCorrections();
    $this->assertDatabaseCount(NhlGameVerificationSchedules::TABLE, 4);
});

it('does not restart the deadline when FINAL changes to OFF', function (): void {
    $this->schedules->dispatchCorrections();
    $first = ($this->slot)()->refresh_due_at;
    $this->travel(1)->hour();
    DB::table('nhl_games')->update(['game_state' => 'OFF']);
    $this->schedules->dispatchCorrections();
    expect(($this->slot)()->refresh_due_at)->toBe($first);
});

it('does not start a paused provider even when its deadline passes', function (): void {
    $this->schedules->dispatchCorrections();
    $this->travel(9)->days();
    $this->schedules->dispatchCorrections();
    Bus::assertNothingDispatched();
    ($this->enable)('boxscore');
    $this->schedules->dispatchCorrections();
    Bus::assertDispatchedTimes(RefreshNhlGameCorrectionsJob::class, 1);
    expect(($this->slot)('day7:boxscore')->refresh_token)->not->toBeNull()
        ->and(($this->slot)()->refresh_token)->toBeNull();
});

it('coalesces all enabled sources into one game delivery', function (): void {
    foreach (['pbp', 'boxscore', 'shifts'] as $source) {
        ($this->enable)($source);
    }
    $job = ($this->claim)();
    $this->schedules->dispatchCorrections();
    expect(DB::table(NhlGameVerificationSchedules::TABLE)->where('refresh_token', $job->token)->count())->toBe(4);
    Bus::assertDispatchedTimes(RefreshNhlGameCorrectionsJob::class, 1);
});

it('honors a pause after dispatch and before provider access', function (): void {
    $job = ($this->claim)();
    DB::table('nhl_tier_one_source_monitors')->update(['is_enabled' => false]);
    $job->handle($this->schedules);
    expect(($this->slot)()->refresh_token)->toBeNull()->and(($this->slot)()->refreshed_at)->toBeNull();
    Http::assertNothingSent();
});

it('defers a game that is currently being imported', function (): void {
    $job = ($this->claim)();
    DB::table('nhl_import_progress')->insert(['game_id' => (string) $this->id, 'import_type' => 'pbp',
        'season_id' => '20262027', 'game_type' => 2, 'game_date' => '2026-12-31', 'status' => 'running']);
    $job->handle($this->schedules);
    expect(($this->slot)()->refresh_due_at)->not->toBeNull()->and(($this->slot)()->refresh_token)->toBeNull();
    Http::assertNothingSent();
});

it('recovers an abandoned lease without giving the old worker permission to write', function (): void {
    $old = ($this->claim)();
    $this->travel(16)->minutes();
    $this->schedules->dispatchCorrections();
    $new = ($this->slot)()->refresh_token;
    $old->handle($this->schedules);
    $old->failed(new RuntimeException('stale worker'));
    expect($new)->not->toBe($old->token)->and(($this->slot)()->refresh_token)->toBe($new)
        ->and((int) ($this->slot)()->failures)->toBe(0);
    Http::assertNothingSent();
});

it('never repeats a successful correction on delivery replay or later scheduler ticks', function (): void {
    $job = ($this->claim)();
    $this->mock(NhlScheduleRefresh::class)->shouldReceive('refreshCompletedGame')->once()->andReturn(false);
    $job->handle($this->schedules);
    $job->handle($this->schedules);
    $this->travel(30)->days();
    $this->schedules->dispatchCorrections();
    expect(($this->slot)()->refreshed_at)->not->toBeNull()->and(($this->slot)()->refresh_due_at)->toBeNull();
    Bus::assertDispatchedTimes(RefreshNhlGameCorrectionsJob::class, 1);
});

it('rechecks both tiers without invalidating predictions for unchanged provider evidence', function (): void {
    $job = ($this->claim)();
    $this->schedules->record($this->id, 'schedule', ($this->pass)());
    $this->schedules->record($this->id, 'units', ($this->pass)());
    $this->mock(NhlPregameDependencies::class)->shouldNotReceive('changed');
    $this->mock(NhlScheduleRefresh::class)->shouldReceive('refreshCompletedGame')->once()->andReturn(false);
    $job->handle($this->schedules);
    expect(($this->due)('schedule'))->toBeTrue()->and(($this->due)('units'))->toBeTrue();
});

it('commits a fresh provider correction and requests the affected game again', function (): void {
    $job = ($this->claim)();
    Http::fake(['*' => Http::response(['games' => [[
        'id' => $this->id, 'season' => 20262027, 'gameType' => 2, 'gameDate' => '2026-12-31', 'gameState' => 'OFF',
        'homeTeam' => ['id' => 1, 'score' => 2, 'sog' => 21], 'awayTeam' => ['id' => 2, 'score' => 1, 'sog' => 18],
    ]]])]);
    $job->handle($this->schedules);
    $this->assertDatabaseHas('nhl_games', ['nhl_game_id' => $this->id, 'home_team_sog' => 21]);
    expect(($this->slot)()->refreshed_at)->not->toBeNull()->and(($this->due)('game_summaries'))->toBeTrue();
    Http::assertSentCount(1);
});

it('rejects a provider response without the requested final game', function (): void {
    $job = ($this->claim)();
    Http::fake(['*' => Http::response(['games' => []])]);
    expect(fn () => $job->handle($this->schedules))->toThrow(RuntimeException::class);
    expect(($this->slot)()->refreshed_at)->toBeNull();
    $this->assertDatabaseHas('nhl_games', ['nhl_game_id' => $this->id, 'home_team_sog' => 20]);
});

it('backs off a failed feed without downloading successful sources again', function (): void {
    ($this->enable)('pbp');
    $job = ($this->claim)();
    $this->mock(NhlScheduleRefresh::class)->shouldReceive('refreshCompletedGame')->once()->andReturn(false);
    $this->mock(ImportNHLPlayByPlay::class)->shouldReceive('refreshCompletedGame')->once()->andThrow(new RuntimeException('offline'));
    expect(fn () => $job->handle($this->schedules))->toThrow(RuntimeException::class);
    $job->failed(new RuntimeException('offline'));
    expect(($this->slot)()->refreshed_at)->not->toBeNull()->and(($this->slot)('day7:pbp')->refreshed_at)->toBeNull();
    $this->travel(14)->minutes();
    $this->schedules->dispatchCorrections();
    Bus::assertDispatchedTimes(RefreshNhlGameCorrectionsJob::class, 1);
    $this->travel(1)->minute();
    $this->schedules->dispatchCorrections();
    Bus::assertDispatchedTimes(RefreshNhlGameCorrectionsJob::class, 2);
    expect(($this->slot)()->refresh_token)->toBeNull();
});

it('uses the canonical providers in dependency order', function (): void {
    foreach (['pbp', 'boxscore', 'shifts'] as $source) {
        ($this->enable)($source);
    }
    $job = ($this->claim)();
    foreach ([NhlScheduleRefresh::class, ImportNHLPlayByPlay::class, ImportNhlBoxscore::class, ImportNhlShifts::class] as $service) {
        $this->mock($service)->shouldReceive('refreshCompletedGame')->once()->globally()->ordered()->andReturn(false);
    }
    $job->handle($this->schedules);
    expect(DB::table(NhlGameVerificationSchedules::TABLE)->whereNotNull('refreshed_at')->count())->toBe(4);
});

it('retires a complete passing dataset independently of its siblings', function (): void {
    $this->schedules->record($this->id, 'pbp', ($this->pass)());
    expect(($this->due)('pbp'))->toBeFalse()->and(($this->due)('shifts'))->toBeTrue();
});

it('keeps complete but unchecked evidence eligible after cooldown', function (): void {
    $this->schedules->record($this->id, 'pbp', [...($this->pass)(), 'quality' => 'unchecked']);
    expect(($this->due)('pbp'))->toBeFalse();
    $this->travel(15)->minutes();
    expect(($this->due)('pbp'))->toBeTrue();
});

it('does not retire incomplete evidence even with a passing quality flag', function (): void {
    $this->schedules->record($this->id, 'units', [...($this->pass)(), 'coverage' => 'partial']);
    $this->travel(16)->minutes();
    expect(($this->due)('units'))->toBeTrue();
});

it('ignores a stale worker result arriving after a source mutation', function (): void {
    $old = ($this->pass)();
    $this->travel(1)->minute();
    $this->schedules->invalidate($this->id, ['pbp']);
    $this->schedules->record($this->id, 'pbp', $old);
    expect(($this->due)('pbp'))->toBeTrue();
});

it('allows a newer manual assessment to retire a previously failed dataset', function (): void {
    $this->schedules->record($this->id, 'shifts', [...($this->pass)(), 'quality' => 'fail']);
    $this->travel(1)->minute();
    $this->schedules->record($this->id, 'shifts', ($this->pass)());
    $this->travel(30)->days();
    expect(($this->due)('shifts'))->toBeFalse();
});

it('rejects an incomplete final boxscore without altering saved evidence', function (): void {
    Http::fake(['*' => Http::response(['id' => $this->id, 'gameState' => 'FINAL',
        'awayTeam' => ['id' => 2], 'homeTeam' => ['id' => 1], 'playerByGameStats' => []])]);
    expect(fn () => app(ImportNhlBoxscore::class)->refreshCompletedGame($this->id))
        ->toThrow(RuntimeException::class, 'Incomplete final player boxscore.');
    $this->assertDatabaseCount('nhl_boxscores', 0);
});

it('does not replace shifts with a truncated chart', function (): void {
    Http::fake(['*' => Http::response(['data' => [['gameId' => $this->id]], 'total' => 20])]);
    expect(fn () => app(ImportNhlShifts::class)->refreshCompletedGame($this->id))
        ->toThrow(RuntimeException::class, 'Incomplete or mismatched final shift chart.');
    $this->assertDatabaseCount('nhl_game_source_statuses', 0);
});

it('does not replay settled play by play when the NHL snapshot matches', function (): void {
    $plays = [['eventId' => 1, 'typeDescKey' => 'game-end', 'periodDescriptor' => ['number' => 3]]];
    $snapshot = ['id' => $this->id, 'gameType' => 2, 'gameState' => 'OFF', 'plays' => $plays,
        'homeTeam' => ['id' => 1, 'score' => 0], 'awayTeam' => ['id' => 2, 'score' => 0]];
    DB::table('nhl_pbp_processing_states')->insert([
        'nhl_game_id' => $this->id, 'pending_version' => 1, 'processed_version' => 1,
        'fingerprint' => hash('sha256', json_encode($plays, JSON_THROW_ON_ERROR)),
        'pending_payload' => json_encode($snapshot, JSON_THROW_ON_ERROR),
    ]);
    Http::fake(['*' => Http::response($snapshot)]);
    expect(app(ImportNHLPlayByPlay::class)->refreshCompletedGame($this->id))->toBeFalse();
    $this->assertDatabaseHas('nhl_pbp_processing_states', ['nhl_game_id' => $this->id, 'processed_version' => 1]);
    Http::assertSentCount(1);
});

it('does not audit an intermediate snapshot while the correction still owns its game', function (): void {
    $job = ($this->claim)();
    expect(($this->due)('schedule'))->toBeFalse();
    $this->mock(NhlScheduleRefresh::class)->shouldReceive('refreshCompletedGame')->once()->andReturn(false);
    $job->handle($this->schedules);
    expect(($this->due)('schedule'))->toBeTrue();
});
