<?php

declare(strict_types=1);

use App\Models\Player;
use App\Services\NhlPlayerCareerMilestones;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    Http::preventStrayRequests();
    $this->reader = app(NhlPlayerCareerMilestones::class);
    $this->row = fn (array $extra = []): array => [...['season' => 20252026, 'leagueAbbrev' => 'NHL', 'gameTypeId' => 2,
        'sequence' => 1, 'teamName' => ['default' => 'Toronto Maple Leafs'], 'gamesPlayed' => 800,
        'goals' => 390, 'assists' => 510, 'points' => 900, 'shots' => 2990, 'powerPlayPoints' => 298,
        'wins' => 290, 'shutouts' => 49, 'shotsAgainst' => 10100, 'goalsAgainst' => 200], ...$extra];
    $this->rows = [($this->row)(), ($this->row)(['season' => 20262027, 'gamesPlayed' => 1, 'goals' => 2, 'assists' => 1, 'points' => 3,
        'shots' => 5, 'powerPlayPoints' => 1, 'wins' => 1, 'shutouts' => 0, 'shotsAgainst' => 30, 'goalsAgainst' => 2])];
    $this->career = [];
    foreach (['gamesPlayed', 'goals', 'assists', 'points', 'shots', 'powerPlayPoints', 'wins', 'shutouts', 'shotsAgainst', 'goalsAgainst'] as $field) {
        $this->career[$field] = array_sum(array_column($this->rows, $field));
    }
    $this->evidence = function (bool $goalie = false): array {
        return [...$this->reader->reconcile($this->career, $this->rows, '20262027', $goalie),
            'source' => 'nhl_player_landing', 'source_identity_id' => 1, 'source_observed_at' => '2027-01-01 09:00:00'];
    };
    $this->current = ['metrics' => []];
    foreach (['gp' => 2, 'g' => 7, 'a' => 4, 'pts' => 11, 'sog' => 9, 'ppp' => 2, 'wins' => 2, 'so' => 0, 'sv' => 50] as $metric => $total) {
        $this->current['metrics'][$metric] = ['confirmed' => true, 'total' => $total, 'previous_total' => max(0, $total - 1), 'latest_game_id' => 2026020701];
    }
    $this->combine = fn (bool $goalie = false): array => $this->reader->combine(($this->evidence)($goalie), $this->current, 101, '20262027', $goalie, '2027-01-02T11:00:00Z');
    $this->target = fn (array $result, string $metric): array => array_values(array_filter($result['milestones'], fn ($m): bool => $m['metric'] === $metric));
    $this->identity = function (array $extra = []): void {
        $player = Player::create(['nhl_id' => 101, 'first_name' => 'Career', 'last_name' => 'Player']);
        DB::table('player_external_identities')->insert([...['player_id' => $player->id, 'provider' => 'nhl', 'provider_player_id' => '101',
            'last_seen_at' => '2027-01-01 09:00:00', 'raw_payload' => json_encode(['playerId' => 101, 'careerTotals' => ['regularSeason' => $this->career], 'seasonTotals' => $this->rows])], ...$extra]);
    };
});
afterEach(function (): void { $this->travelBack(); });

it('reconciles official regular season career totals with their complete season breakdown', function (): void {
    $e = ($this->evidence)();
    expect($e['metrics']['g']['confirmed'])->toBeTrue()->and($e['metrics']['g']['prior_seasons_total'])->toBe(390);
});
it('excludes the imported current season aggregate from the baseline', function (): void {
    expect(($this->evidence)()['metrics']['g']['source_current_season_total'])->toBe(2)
        ->and(($this->combine)()['metrics']['g']['total'])->toBe(397);
});
it('describes 397 goals as three away from 400', function (): void {
    $m = ($this->target)(($this->combine)(), 'g')[0];
    expect($m['target'])->toBe(400)->and($m['distance'])->toBe(3)->and($m['scope'])->toBe('career_total');
});
it('keeps targets outside the approved career distance unavailable', function (): void {
    $this->current['metrics']['g']['total'] = 6;
    expect(($this->target)(($this->combine)(), 'g'))->toBe([]);
});
it('recognizes a multiple goal game passing 400 and records its game identity', function (): void {
    $this->current['metrics']['g'] = ['confirmed' => true, 'total' => 11, 'previous_total' => 9, 'latest_game_id' => 2026020701];
    $m = ($this->target)(($this->combine)(), 'g')[0];
    expect($m['status'])->toBe('passed')->and($m['previous_total'])->toBe(399)->and($m['trigger_game_id'])->toBe(2026020701);
});
it('does not claim an achievement from an unchanged current total', function (): void {
    $this->current['metrics']['g']['total'] = $this->current['metrics']['g']['previous_total'] = 10;
    expect(($this->target)(($this->combine)(), 'g'))->toBe([]);
});
it('recognizes a target reached exactly in a verified game', function (): void {
    $this->current['metrics']['g']['total'] = 10;
    $this->current['metrics']['g']['previous_total'] = 9;
    expect(($this->target)(($this->combine)(), 'g')[0]['status'])->toBe('reached');
});
it('uses lifetime semantic identifiers without a changing target season', function (): void {
    $a = ($this->combine)();
    $b = $this->reader->combine(($this->evidence)(), $this->current, 101, '20272028', false, '2027-01-02T11:00:00Z');
    expect(($this->target)($a, 'g')[0]['milestone_id'])->toBe(($this->target)($b, 'g')[0]['milestone_id']);
});
it('does not mistake a missing official career total for zero', function (): void {
    unset($this->career['goals']);
    $e = ($this->evidence)();
    expect($e['metrics']['g']['confirmed'])->toBeFalse()->and($e['metrics']['g']['prior_seasons_total'])->toBeNull();
});
it('does not default an absent season statistic to zero', function (): void {
    unset($this->rows[0]['powerPlayPoints']);
    expect(($this->evidence)()['metrics']['ppp']['reason'])->toBe('career_statistic_missing');
});
it('leaves career hits and blocks explicitly unsupported by this source', function (): void {
    $e = ($this->evidence)();
    expect($e['metrics']['h']['reason'])->toBe('career_statistic_not_in_source')->and($e['metrics']['b']['confirmed'])->toBeFalse();
});
it('rejects a missing season detected by the career appearance total', function (): void {
    array_shift($this->rows);
    expect(($this->evidence)()['metrics']['g']['reason'])->toBe('career_games_do_not_reconcile');
});
it('accepts a legitimate multi-team season by summing its separate team stints once', function (): void {
    $r = $this->rows[0];
    $first = $second = $r;
    foreach (['gamesPlayed', 'goals', 'assists', 'points', 'shots', 'powerPlayPoints'] as $field) {
        $first[$field] = intdiv($r[$field], 2);
        $second[$field] = $r[$field] - $first[$field];
    }
    $second['sequence'] = 2;
    $second['teamName']['default'] = 'New York Rangers';
    $this->rows = [$first, $second, $this->rows[1]];
    expect(($this->evidence)()['metrics']['g']['prior_seasons_total'])->toBe(390);
});
it('rejects an aggregate plus its team splits instead of counting all three', function (): void {
    $extra = $this->rows[0];
    $extra['teamName']['default'] = 'Two teams';
    $extra['sequence'] = 0;
    $this->rows[] = $extra;
    expect(($this->evidence)()['metrics']['gp']['reason'])->toBe('career_games_do_not_reconcile');
});
it('deduplicates an exact repeated source identity without doubling totals', function (): void {
    $this->rows[] = $this->rows[0];
    expect(($this->evidence)()['metrics']['gp']['confirmed'])->toBeTrue();
});
it('rejects conflicting repetitions of the same season team and sequence', function (): void {
    $extra = $this->rows[0];
    $extra['goals']++;
    $this->rows[] = $extra;
    expect(($this->evidence)()['metrics']['g']['reason'])->toBe('career_split_identity_conflict');
});
it('rejects a statistic mismatch while retaining independently matching statistics', function (): void {
    $this->career['shots']++;
    $e = ($this->evidence)();
    expect($e['metrics']['sog']['confirmed'])->toBeFalse()->and($e['metrics']['g']['confirmed'])->toBeTrue();
});
it('does not turn malformed scoring identities into career milestones', function (): void {
    $this->career['points']++;
    expect(($this->evidence)()['metrics']['g']['reason'])->toBe('career_scoring_identity_conflict');
});
it('rejects fractional counts rather than rounding them', function (): void {
    $this->career['shots'] = 2995.5;
    expect(($this->evidence)()['metrics']['sog']['confirmed'])->toBeFalse();
});
it('rejects negative official counts', function (): void {
    $this->rows[0]['shots'] = -1;
    expect(($this->evidence)()['metrics']['sog']['confirmed'])->toBeFalse();
});
it('excludes non-NHL league rows from career reconciliation', function (): void {
    $this->rows[] = ($this->row)(['leagueAbbrev' => 'AHL', 'gamesPlayed' => 90]);
    expect(($this->evidence)()['metrics']['gp']['confirmed'])->toBeTrue();
});
it('excludes playoff rows from career reconciliation', function (): void {
    $this->rows[] = ($this->row)(['gameTypeId' => 3]);
    expect(($this->evidence)()['metrics']['gp']['confirmed'])->toBeTrue();
});
it('does not use future season evidence to establish a historical target', function (): void {
    $this->rows[1]['season'] = 20272028;
    expect(($this->evidence)()['metrics']['gp']['reason'])->toBe('career_population_unverified');
});
it('allows a genuine non-playing season gap when official career GP reconciles', function (): void {
    $this->rows[0]['season'] = 20232024;
    expect(($this->evidence)()['history_season_ids'])->toBe(['20232024']);
});
it('rejects invalid season identifiers', function (): void {
    $this->rows[0]['season'] = 20232025;
    expect(($this->evidence)()['metrics']['gp']['confirmed'])->toBeFalse();
});
it('does not infer goalie wins from games played or missing fields', function (): void {
    unset($this->rows[0]['wins']);
    $e = ($this->evidence)(true);
    expect($e['metrics']['wins']['confirmed'])->toBeFalse()->and($e['metrics']['so']['confirmed'])->toBeTrue();
});
it('derives goalie saves from explicit official shots against minus goals against', function (): void {
    expect(($this->evidence)(true)['metrics']['sv']['prior_seasons_total'])->toBe(9900);
});
it('reports 9950 career saves as fifty away from 10000', function (): void {
    expect(($this->target)(($this->combine)(true), 'sv')[0]['distance'])->toBe(50);
});
it('does not accept goalie saves when goals against exceed shots faced', function (): void {
    $this->rows[0]['goalsAgainst'] = 12000;
    expect(($this->evidence)(true)['metrics']['sv']['confirmed'])->toBeFalse();
});
it('uses career goalie win steps of ten', function (): void {
    $this->current['metrics']['wins']['total'] = 9;
    expect(($this->target)(($this->combine)(true), 'wins')[0]['target'])->toBe(300);
});
it('requires verified target-season facts even with a complete career source', function (): void {
    $this->current['metrics']['g']['confirmed'] = false;
    expect(($this->combine)()['metrics']['g']['reason'])->toBe('career_current_season_unverified');
});
it('requires a verified current appearance population for every career statistic', function (): void {
    $this->current['metrics']['gp']['confirmed'] = false;
    expect(($this->combine)()['metrics']['g']['confirmed'])->toBeFalse();
});
it('detects a saved source appearance count exceeding verified games at the same cutoff', function (): void {
    $this->current['metrics']['gp']['total'] = 0;
    expect(($this->combine)()['metrics']['g']['reason'])->toBe('career_current_season_conflict');
});
it('detects conflicting current counts when both sources cover the same appearances', function (): void {
    $this->current['metrics']['gp']['total'] = 1;
    expect(($this->combine)()['metrics']['g']['reason'])->toBe('career_current_season_conflict');
});
it('keeps explicitly recorded source zeros intact', function (): void {
    foreach ($this->rows as &$r) {
        $r['powerPlayPoints'] = 0;
    }
    $this->career['powerPlayPoints'] = 0;
    expect(($this->evidence)()['metrics']['ppp']['prior_seasons_total'])->toBe(0);
});
it('reads the saved canonical NHL identity without fetching a provider', function (): void {
    ($this->identity)();
    $e = $this->reader->evidence(101, '20262027', false);
    expect($e['metrics']['g']['prior_seasons_total'])->toBe(390)->and($e['source_identity_id'])->not->toBeNull();
    Http::assertNothingSent();
});
it('requires source player identity to match the canonical NHL player', function (): void {
    ($this->identity)(['raw_payload' => json_encode(['playerId' => 999, 'careerTotals' => ['regularSeason' => $this->career], 'seasonTotals' => $this->rows])]);
    expect($this->reader->evidence(101, '20262027', false)['metrics']['g']['reason'])->toBe('career_identity_unverified');
});
it('does not authorize career evidence from another provider', function (): void {
    ($this->identity)(['provider' => 'fantrax']);
    expect($this->reader->evidence(101, '20262027', false)['metrics']['g']['confirmed'])->toBeFalse();
});
it('does not invalidate unchanged counts merely because the identity was observed again', function (): void {
    ($this->identity)();
    $a = $this->reader->evidence(101, '20262027', false)['identity'];
    DB::table('player_external_identities')->update(['last_seen_at' => now()]);
    expect($this->reader->evidence(101, '20262027', false)['identity'])->toBe($a);
});
it('invalidates career support when an official counting correction changes the source', function (): void {
    ($this->identity)();
    $a = $this->reader->evidence(101, '20262027', false)['identity'];
    $this->rows[0]['goals']++;
    $this->rows[0]['points']++;
    $this->career['goals']++;
    $this->career['points']++;
    DB::table('player_external_identities')->update(['raw_payload' => json_encode(['playerId' => 101, 'careerTotals' => ['regularSeason' => $this->career], 'seasonTotals' => $this->rows])]);
    expect($this->reader->evidence(101, '20262027', false)['identity'])->not->toBe($a);
});

it('keeps a malformed saved career payload unavailable instead of failing season preparation', function (): void {
    ($this->identity)(['raw_payload' => json_encode(['playerId' => 101, 'careerTotals' => ['regularSeason' => 'unreadable'], 'seasonTotals' => $this->rows])]);
    expect($this->reader->evidence(101, '20262027', false)['metrics']['g']['reason'])->toBe('career_payload_unreadable');
});
