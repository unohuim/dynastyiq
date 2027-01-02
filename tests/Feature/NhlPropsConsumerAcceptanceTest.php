<?php

declare(strict_types=1);

use App\Jobs\BuildNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPlayerPregameTrendsJob;
use App\Jobs\QueueNhlPreparedPredictionInputsJob;
use App\Models\ApiClient;
use App\Models\NhlModelRun;
use App\Models\ScheduledProcess;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlGamePredictionHistory;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlPregameContextOrchestrator;
use App\Services\NhlPreparedPredictionInputs;
use App\Services\NhlResearchFacts;
use App\Services\NhlTierOneHealth;
use App\Services\NhlTierTwoFactHealth;
use App\Services\ScheduledProcessManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    config(['cache.default' => 'array', 'cache.stores.redis.driver' => 'array']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    foreach ([NhlTierOneHealth::class, NhlTierTwoFactHealth::class] as $type) {
        $this->partialMock($type)->shouldReceive('cache')->andReturn(Cache::store('array'));
    }
    $this->gameId = 2026020800;
    $this->cutoff = '2027-01-02T10:00:00Z';
    $this->trends = app(NhlPlayerPregameTrends::class);
    $this->registry = app(NhlResearchFacts::class);
    $this->playerId = DB::table('players')->insertGetId(['nhl_id' => 101, 'nhl_team_id' => 1,
        'first_name' => 'Consumer', 'last_name' => 'Fixture', 'full_name' => 'Consumer Fixture', 'position' => 'C', 'pos_type' => 'F']);
    DB::table('players')->insert(['nhl_id' => 202, 'nhl_team_id' => 2, 'first_name' => 'Opponent', 'last_name' => 'Fixture', 'full_name' => 'Opponent Fixture', 'position' => 'C', 'pos_type' => 'F']);
    foreach ([1 => 'TOR', 2 => 'BOS'] as $team => $abbrev) {
        DB::table('nhl_teams')->insert(['nhl_id' => $team, 'abbrev' => $abbrev]);
    }
    $this->game = function (int $id, string $date, string $season, string $state = 'OFF', int $goals = 0): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'game_date' => $date, 'season_id' => $season,
            'game_type' => 2, 'game_state' => $state, 'start_time_utc' => $date.' 19:00:00',
            'game_dow' => 'Sat', 'game_month' => 'Jan', 'home_team_id' => 1, 'away_team_id' => 2,
            'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS', 'home_team_score' => $goals, 'away_team_score' => 0,
            'updated_at' => '2027-01-02 08:00:00']);
    };
    ($this->game)($this->gameId, '2027-01-02', '20262027', 'FUT');
    $this->confirm = function (int $id): void {
        $season = DB::table('nhl_games')->where('nhl_game_id', $id)->value('season_id');
        foreach ([NhlTierOneHealth::class => ['boxscore', 'pbp', 'schedule'], NhlTierTwoFactHealth::class => ['game_summaries', 'shot_facts', 'on_ice', 'units']] as $type => $datasets) {
            $owner = app($type);
            $key = $owner->key($season, 2);
            $saved = $owner->cache()->get($key, ['rows' => []]);
            foreach ($datasets as $dataset) {
                $check = ['coverage' => 'complete', 'quality' => 'pass', 'unchecked' => [], 'checked_at' => '2027-01-02T09:00:00Z'];
                if ($dataset === 'boxscore') {
                    $check['records'] = DB::table('nhl_boxscores')->where('nhl_game_id', $id)->count();
                }
                if ($type === NhlTierOneHealth::class) {
                    $saved['rows'][$id]['sources'][$dataset] = $check;
                } else {
                    $saved['rows'][$id][$dataset] = $check;
                }
            }
            $owner->cache()->forever($key, $saved);
        }
    };
    $this->unitId = DB::table('nhl_units')->insertGetId(['team_abbrev' => 'TOR', 'unit_type' => 'F']);
    DB::table('nhl_unit_players')->insert(['unit_id' => $this->unitId, 'player_id' => $this->playerId]);
    $this->appearance = function (int $id, string $date, string $season, int $goals, int $shots): void {
        ($this->game)($id, $date, $season, 'OFF', $goals);
        foreach ([101 => 1, 202 => 2] as $player => $team) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => $id, 'nhl_player_id' => $player, 'nhl_team_id' => $team,
                'position' => 'C', 'toi_seconds' => 600, 'goals' => $player === 101 ? $goals : 0, 'assists' => 0,
                'points' => $player === 101 ? $goals : 0, 'sog' => $player === 101 ? $shots : 0,
                'hits' => 0, 'blocks' => 0, 'power_play_goals' => 0, 'power_play_assists' => 0, 'updated_at' => '2027-01-02 08:00:00']);
            DB::table('nhl_game_summaries')->insert(['nhl_game_id' => $id, 'nhl_player_id' => $player, 'nhl_team_id' => $team,
                'toi' => 600, 'g' => $player === 101 ? $goals : 0, 'a' => 0, 'pts' => $player === 101 ? $goals : 0,
                'sog' => $player === 101 ? $shots : 0, 'sat' => $player === 101 ? $shots : 0,
                'h' => 0, 'b' => 0, 'ppp' => 0, 'updated_at' => '2027-01-02 08:00:00']);
        }
        DB::table('nhl_player_game_strength_summaries')->insert(['nhl_game_id' => $id, 'player_id' => $this->playerId,
            'nhl_player_id' => 101, 'team_id' => 1, 'strength' => 'EV', 'toi' => 600, 'updated_at' => '2027-01-02 08:00:00']);
        DB::table('nhl_unit_shifts')->insert(['nhl_game_id' => $id, 'unit_id' => $this->unitId, 'team_id' => 1,
            'period' => 1, 'start_time' => '00:00', 'end_time' => '10:00', 'start_game_seconds' => 0, 'end_game_seconds' => 600,
            'seconds' => 600, 'updated_at' => '2027-01-02 08:00:00']);
        DB::table('nhl_unit_game_strength_summaries')->insert(['nhl_game_id' => $id, 'unit_id' => $this->unitId,
            'team_id' => 1, 'strength' => 'EV', 'toi' => 600, 'updated_at' => '2027-01-02 08:00:00']);
        for ($n = 0; $n < $shots; $n++) {
            $event = DB::table('play_by_plays')->insertGetId(['nhl_game_id' => $id, 'nhl_event_id' => $n + 1,
                'period' => 1, 'type_desc_key' => $n < $goals ? 'goal' : 'shot-on-goal', 'event_owner_team_id' => 1,
                'updated_at' => '2027-01-02 08:00:00']);
            DB::table('nhl_shot_attempts_facts')->insert(['nhl_game_id' => $id, 'play_by_play_id' => $event,
                'shooter_player_id' => 101, 'attempt_result' => $n < $goals ? 'goal' : 'shot', 'is_shot_attempt' => true,
                'is_shot_on_goal' => true, 'is_goal' => $n < $goals, 'strength' => 'EV', 'strength_bucket' => 'ev',
                'period_type' => 'REG', 'updated_at' => '2027-01-02 08:00:00']);
        }
        ($this->confirm)($id);
    };
    foreach ([[2025020700, '2026-01-01', '20252026', 1, 2], [2026020700, '2026-12-29', '20262027', 3, 5],
        [2026020701, '2026-12-30', '20262027', 3, 4], [2026020702, '2027-01-01', '20262027', 2, 3]] as $row) {
        ($this->appearance)(...$row);
    }
    DB::table('player_external_identities')->insert(['player_id' => $this->playerId, 'provider' => 'nhl', 'provider_player_id' => '101',
        'last_seen_at' => '2027-01-02 09:00:00', 'raw_payload' => json_encode(['playerId' => 101,
            'careerTotals' => ['regularSeason' => ['gamesPlayed' => 803, 'goals' => 398, 'assists' => 0, 'points' => 398, 'shots' => 2012, 'powerPlayPoints' => 50]],
            'seasonTotals' => [...array_map(fn ($year): array => ['season' => $year * 10000 + $year + 1,
                'leagueAbbrev' => 'NHL', 'gameTypeId' => 2, 'gamesPlayed' => 80, 'goals' => 39,
                'assists' => 0, 'points' => 39, 'shots' => 200, 'powerPlayPoints' => 5], range(2016, 2025)),
                ['season' => 20262027, 'leagueAbbrev' => 'NHL', 'gameTypeId' => 2, 'gamesPlayed' => 3, 'goals' => 8, 'assists' => 0, 'points' => 8, 'shots' => 12, 'powerPlayPoints' => 0],
            ]], JSON_THROW_ON_ERROR)]);
    $this->record = ['players' => [101 => ['team' => 1, 'role' => 'F', 'name' => 'Consumer Fixture']], 'starters' => [],
        'lineups' => [1 => ['prediction_source' => 'manual_submission', 'evidence_status' => 'reported', 'last_observed_at' => '2027-01-02 09:00:00',
            'players' => [['nhl_player_id' => 101, 'player_name' => 'Consumer Fixture', 'lineup_role' => 'forward', 'line_key' => 'F1', 'slot_index' => 1]]]]];
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldReceive('anticipatedParticipants')->andReturnUsing(fn () => $this->record);
    $this->token = 'consumer-acceptance-fixture';
    $this->client = ApiClient::create(['name' => 'Consumer acceptance', 'slug' => 'consumer-acceptance', 'token_prefix' => 'consumer',
        'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->selection = ['selection_id' => 's1', 'subject_type' => 'player', 'nhl_player_id' => 101,
        'market_key' => 'player_shots_on_goal', 'unit' => 'shots_on_goal', 'selection_key' => 'over', 'line' => 3.5,
        'period_key' => 'full_game', 'includes_overtime' => true, 'includes_shootout' => false, 'participation_rule' => 'played'];
    $this->history = fn (array $extra = []) => $this->withToken($this->token)->getJson('/api/nhl-prop-history?'.http_build_query([
        'nhl_game_id' => $this->gameId, 'windows' => [5, 10, 20], 'selections' => [$this->selection], ...$extra]));
    $this->facts = fn (string $producer = 'player_trends', array $extra = [], bool $changes = false) => $this->withToken($this->token)
        ->getJson('/api/nhl-research-facts'.($changes ? '/changes' : '').'?'.http_build_query([
            'nhl_game_id' => $this->gameId, 'producer' => $producer, ...$extra]));
    $this->prepare = function (): void {
        (new QueueNhlPlayerPregameTrendsJob($this->gameId, $this->cutoff))->handle($this->trends);
        $rows = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $this->gameId)->where('status', 'queued')->orderBy('id')->get();
        foreach ($rows as $row) {
            (new BuildNhlPlayerPregameTrendsJob((int) $row->id, (int) $row->generation))->handle($this->trends);
        }
    };
    $this->saveProjection = function (): int {
        $payload = app(NhlGamePredictionHistory::class)->record($this->gameId, ['nhl_game_id' => $this->gameId], 'consumer-fixture', [], [
            'prediction_available' => true, 'game' => ['nhl_game_id' => $this->gameId],
            'inputs' => ['sat_model_run_id' => 7, 'algorithm_version' => 'custom_ev_pp_pk_v6', 'training_season_ids' => ['20252026']],
            'prediction' => ['days_away' => 0], 'teams' => [
                'home' => ['team_abbrev' => 'TOR', 'roster' => [['nhl_player_id' => 101, 'player_name' => 'Consumer Fixture', 'projected_sog' => 3.2, 'projected_goals' => .3]], 'summary' => []],
                'away' => ['team_abbrev' => 'BOS', 'roster' => [], 'summary' => []]],
            'anticipated_lineups' => ['home' => $this->record['lineups'][1]],
        ]);
        return $payload['meta']['prediction_revision_id'];
    };
    $this->publish = function (array $facts, string $status = 'complete', ?int $generation = null): array {
        $current = (int) DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $this->gameId)->where('producer', 'consumer_acceptance')->value('generation');
        return $this->registry->publish($this->gameId, 'consumer_acceptance', $generation ?? $current, [
            'status' => $status, 'source_version' => 'fixture-source', 'rule_version' => 'fixture-rule', 'data_cutoff_at' => $this->cutoff, 'facts' => $facts]);
    };
    $this->fact = fn (string $key, int $value): array => ['fact_key' => 'player:101:'.$key, 'kind' => 'consumer_fixture',
        'subject_type' => 'player', 'nhl_subject_id' => 101, 'state' => 'confirmed', 'data' => ['team_id' => 1, 'value' => $value]];
});
afterEach(function (): void { $this->travelBack(); });

it('builds all optional versions then serves source backed trends and season and career milestones', function (): void {
    ($this->prepare)();
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->count())->toBe(3);
    ($this->facts)()->assertOk()->assertJsonPath('items.0.nhl_subject_id', 101);
    $milestones = ($this->facts)('player_milestones')->assertOk()->json('items.0.data.milestones');
    expect(collect($milestones)->contains(fn ($m): bool => $m['scope'] === 'season_total' && $m['metric'] === 'g' && $m['target'] === 10))->toBeTrue()
        ->and(collect($milestones)->contains(fn ($m): bool => $m['scope'] === 'career_total' && $m['metric'] === 'g' && $m['target'] === 400))->toBeTrue();
});
it('keeps the same canonical game player and team identity across consumer responses', function (): void {
    ($this->prepare)();
    ($this->saveProjection)();
    $history = ($this->history)()->assertOk();
    $facts = ($this->facts)()->assertOk();
    expect($history->json('nhl_game_id'))->toBe($facts->json('nhl_game_id'))
        ->and($history->json('results.0.selection.nhl_player_id'))->toBe($facts->json('items.0.nhl_subject_id'))
        ->and($history->json('results.0.projection.lineup_context.team_abbrev'))->toBe('TOR')
        ->and($facts->json('items.0.data.team_id'))->toBe(1);
});
it('separates full game historical hit rate from regulation estimates and unmodeled probabilities', function (): void {
    ($this->saveProjection)();
    ($this->history)()->assertOk()->assertJsonPath('results.0.selection.includes_overtime', true)
        ->assertJsonPath('results.0.projection.period_key', 'regulation')->assertJsonPath('results.0.projection.expected_count', 3.2)
        ->assertJsonPath('results.0.projection.matches_requested_scope', false)->assertJsonPath('results.0.projection.probability', null)
        ->assertJsonPath('results.0.projection.probability_reason', 'not_modeled');
});
it('grades the requested line against actual official history with the real sample size', function (): void {
    $window = ($this->history)()->assertOk()->json('results.0.windows.0');
    expect($window['eligible_games'])->toBe(4)->and($window['hits'])->toBe(2)->and($window['misses'])->toBe(2);
});
it('retains separate optional fact cutoff and saved prediction revision identity', function (): void {
    ($this->prepare)();
    $revision = ($this->saveProjection)();
    expect(($this->history)()->json('results.0.projection.prediction_revision_id'))->toBe($revision)
        ->and(($this->facts)()->json('items.0.data_cutoff_at'))->toBe('2027-01-02T10:00:00+00:00');
});
it('makes missing official history unavailable without inventing a nonappearance', function (): void {
    DB::table('nhl_boxscores')->where('nhl_game_id', 2026020702)->where('nhl_player_id', 101)->delete();
    ($this->prepare)();
    ($this->history)()->assertOk()->assertJsonPath('results.0.status', 'partial');
    ($this->facts)('player_milestones')->assertOk()->assertJsonPath('items.0.data.comparisons.g.current.confirmed', false);
});
it('keeps milestone goals independently confirmed when only blocks disagree', function (): void {
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020702)->where('nhl_player_id', 101)->update(['b' => 1]);
    ($this->prepare)();
    ($this->facts)('player_milestones')->assertOk()->assertJsonPath('items.0.data.comparisons.g.current.confirmed', true)
        ->assertJsonPath('items.0.data.comparisons.b.current.confirmed', false);
});
it('keeps career unavailability independent of valid season targets', function (): void {
    DB::table('player_external_identities')->delete();
    ($this->prepare)();
    ($this->facts)('player_milestones')->assertOk()->assertJsonPath('items.0.data.comparisons.g.current.total', 8)
        ->assertJsonPath('items.0.data.career.metrics.g.confirmed', false);
});
it('preserves completed optional calculations during repeated ordinary admission', function (): void {
    ($this->prepare)();
    $before = DB::table(NhlPlayerPregameTrends::TABLE)->get(['id', 'generation', 'status', 'source_hash', 'completed_at'])->all();
    (new QueueNhlPlayerPregameTrendsJob($this->gameId, $this->cutoff))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->get(['id', 'generation', 'status', 'source_hash', 'completed_at'])->all())->toEqual($before);
});
it('adds a new subject without recalculating completed existing subjects', function (): void {
    ($this->prepare)();
    $before = DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_player_id', 101)->get(['id', 'generation', 'source_hash'])->all();
    $this->record['players'][202] = ['team' => 2, 'role' => 'F', 'name' => 'Opponent Fixture'];
    (new QueueNhlPlayerPregameTrendsJob($this->gameId, $this->cutoff))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_player_id', 101)->get(['id', 'generation', 'source_hash'])->all())->toEqual($before)
        ->and(DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_player_id', 202)->count())->toBe(3);
});
it('replaces role evidence without restarting unchanged usage calculations', function (): void {
    ($this->prepare)();
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    (new QueueNhlPlayerPregameTrendsJob($this->gameId, $this->cutoff))->handle($this->trends);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameTrends::VERSION)->value('generation'))->toBe(1)
        ->and(DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameTrends::STORY_VERSION)->value('generation'))->toBe(2);
});
it('recalculates corrected milestone counts while preserving unrelated usage data', function (): void {
    ($this->prepare)();
    $before = ($this->facts)('player_milestones')->json('items.0');
    $usage = DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameTrends::VERSION)->value('source_hash');
    DB::table('nhl_game_summaries')->where('nhl_game_id', 2026020702)->where('nhl_player_id', 101)->update(['g' => 1, 'pts' => 1]);
    DB::table('nhl_boxscores')->where('nhl_game_id', 2026020702)->where('nhl_player_id', 101)->update(['goals' => 1, 'points' => 1]);
    DB::table('nhl_games')->where('nhl_game_id', 2026020702)->update(['home_team_score' => 1]);
    ($this->prepare)();
    $after = ($this->facts)('player_milestones')->assertOk()->assertJsonPath('items.0.data.comparisons.g.current.total', 7)->json('items.0');
    expect($after['fact_id'])->toBe($before['fact_id'])->and($after['revision'])->toBeGreaterThan($before['revision'])
        ->and($after['change_type'])->toBe('updated');
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameTrends::VERSION)->value('source_hash'))->toBe($usage);
});
it('rejects late optional workers after a role generation was replaced', function (): void {
    ($this->prepare)();
    $old = DB::table(NhlPlayerPregameTrends::TABLE)->where('version', NhlPlayerPregameTrends::STORY_VERSION)->first();
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    (new QueueNhlPlayerPregameTrendsJob($this->gameId, $this->cutoff))->handle($this->trends);
    $this->trends->build((int) $old->id, (int) $old->generation);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $old->id)->value('status'))->toBe('queued');
});
it('distinguishes an assessed empty producer from an unassessed one', function (): void {
    ($this->facts)('consumer_acceptance')->assertOk()->assertJsonPath('assessment.status', 'unassessed');
    ($this->publish)([]);
    ($this->facts)('consumer_acceptance')->assertOk()->assertJsonPath('assessment.status', 'complete')->assertJsonCount(0, 'items');
});
it('preserves omitted valid facts when another fact has incomplete evidence', function (): void {
    ($this->publish)([($this->fact)('a', 1), ($this->fact)('b', 2)]);
    ($this->publish)([($this->fact)('a', 3)], 'partial');
    ($this->facts)('consumer_acceptance')->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.1.data.value', 2);
});
it('reconciles a paginated snapshot and corrections without skipping withdrawals', function (): void {
    ($this->publish)([($this->fact)('a', 1), ($this->fact)('b', 2)]);
    $page = ($this->facts)('consumer_acceptance', ['limit' => 1])->assertOk()->json();
    $state = array_column($page['items'], null, 'fact_id');
    ($this->publish)([($this->fact)('a', 3), ($this->fact)('c', 4)]);
    $last = ($this->facts)('consumer_acceptance', ['limit' => 1, 'cursor' => $page['next_cursor']])->assertOk()->json();
    $state += array_column($last['items'], null, 'fact_id');
    $cursor = $last['changes_cursor'];
    for ($i = 0; $i < 10; $i++) {
        $changes = ($this->facts)('consumer_acceptance', ['limit' => 1, 'cursor' => $cursor], true)->assertOk()->json();
        foreach ($changes['items'] as $fact) {
            if ($fact['state'] === 'withdrawn') {
                unset($state[$fact['fact_id']]);
            } else {
                $state[$fact['fact_id']] = $fact;
            }
        }
        $cursor = $changes['next_cursor'];
        if (! $changes['has_more']) {
            break;
        }
    }
    $current = ($this->facts)('consumer_acceptance')->assertOk()->json('items');
    expect(array_keys($state))->toEqual(array_column($current, 'fact_id'))
        ->and(array_column(array_values($state), 'revision'))->toEqual(array_column($current, 'revision'));
    ($this->facts)('consumer_acceptance', ['cursor' => $cursor], true)->assertOk()->assertJsonCount(0, 'items');
});
it('fences an obsolete publisher generation without changing consumer data', function (): void {
    ($this->publish)([($this->fact)('a', 1)]);
    expect(fn () => ($this->publish)([($this->fact)('a', 9)], 'complete', 0))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    ($this->facts)('consumer_acceptance')->assertJsonPath('items.0.data.value', 1);
});
it('requires authentication across all three consumer read surfaces', function (string $url): void {
    $this->getJson($url)->assertUnauthorized();
})->with(['/api/nhl-prop-history', '/api/nhl-research-facts', '/api/nhl-research-facts/changes']);
it('denies insufficient scope across all three consumer read surfaces', function (string $url): void {
    $this->client->update(['scopes' => ['nhl-reference:read']]);
    $this->withToken($this->token)->getJson($url)->assertForbidden();
})->with(['/api/nhl-prop-history', '/api/nhl-research-facts', '/api/nhl-research-facts/changes']);
it('denies revoked credentials across all three consumer read surfaces', function (string $url): void {
    $this->client->update(['revoked_at' => now()]);
    $this->withToken($this->token)->getJson($url)->assertForbidden();
})->with(['/api/nhl-prop-history', '/api/nhl-research-facts', '/api/nhl-research-facts/changes']);
it('keeps consumer reads free of calculation dispatch and sports fact writes', function (): void {
    ($this->prepare)();
    Bus::fake();
    $tables = [NhlPlayerPregameTrends::TABLE, 'nhl_research_fact_scopes', 'nhl_research_facts', 'nhl_research_fact_revisions', 'nhl_game_prediction_revisions', 'nhl_boxscores', 'nhl_game_summaries'];
    $before = collect($tables)->mapWithKeys(fn ($table): array => [$table => DB::table($table)->get()->all()])->all();
    ($this->history)()->assertOk();
    ($this->facts)()->assertOk();
    ($this->facts)('player_milestones', [], true)->assertOk();
    Bus::assertNothingDispatched();
    foreach ($tables as $table) {
        expect(DB::table($table)->get()->all())->toEqual($before[$table]);
    }
});
it('bounds batched history queries independently of the number of repeated player selections', function (): void {
    DB::enableQueryLog();
    DB::flushQueryLog();
    ($this->history)()->assertOk();
    $single = count(DB::getQueryLog());
    DB::flushQueryLog();
    $selections = array_map(fn ($n): array => [...$this->selection, 'selection_id' => 's'.$n, 'line' => $n / 2], range(1, 20));
    $response = ($this->history)(['selections' => $selections])->assertOk();
    $batch = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($single)->toBeLessThanOrEqual(8)->and($batch)->toBeLessThanOrEqual(8)->and($batch)->toBeLessThanOrEqual($single + 1)
        ->and(strlen($response->getContent()))->toBeLessThanOrEqual(110000);
});
it('prevents a future result from contaminating any supported consumer history', function (): void {
    ($this->appearance)(2026020900, '2027-01-03', '20262027', 10, 20);
    ($this->prepare)();
    expect(($this->history)()->json('results.0.windows.0.eligible_games'))->toBe(4)
        ->and(($this->facts)('player_milestones')->json('items.0.data.comparisons.g.current.total'))->toBe(8);
});
it('dispatches daily optional admission without a public visit or prediction run', function (): void {
    ScheduledProcess::query()->update(['enabled' => false]);
    $model = NhlModelRun::create(['run_key' => 'consumer-acceptance', 'name' => 'Consumer acceptance',
        'model_family' => NhlModelRun::FAMILY_SAT, 'workflow_stage' => NhlModelRun::STAGE_TRAINING, 'model_version' => 'fixture',
        'train_season_ids' => ['20252026'], 'target_season_id' => '20262027', 'status' => 'complete']);
    ScheduledProcess::create(['key' => ScheduledProcessManager::pregameContextKey($model->id), 'enabled' => true,
        'timezone' => 'America/Toronto', 'start_time' => '03:00', 'frequency_hours' => 24, 'settings' => ['include_update_pregame' => true]]);
    $this->partialMock(NhlPregameContextOrchestrator::class)->shouldReceive('queuePredictionContexts')->andReturnNull();
    app(ScheduledProcessManager::class)->tick();
    $job = Bus::dispatched(QueueNhlPreparedPredictionInputsJob::class)->first();
    expect($job)->not->toBeNull();
    DB::transaction(fn () => $job->handle(app(NhlPreparedPredictionInputs::class)));
    $optional = Bus::dispatched(QueueNhlPlayerPregameTrendsJob::class)->first();
    expect($optional)->not->toBeNull();
    $optional->handle($this->trends);
    foreach (DB::table(NhlPlayerPregameTrends::TABLE)->where('status', 'queued')->get() as $row) {
        (new BuildNhlPlayerPregameTrendsJob((int) $row->id, (int) $row->generation))->handle($this->trends);
    }
    ($this->facts)('player_milestones')->assertOk()->assertJsonPath('items.0.data.comparisons.g.current.total', 8);
    ($this->facts)()->assertOk()->assertJsonPath('items.0.nhl_subject_id', 101);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->where('nhl_game_id', $this->gameId)->count())->toBe(3)
        ->and(DB::table('nhl_game_prediction_revisions')->count())->toBe(0);
});


it('bounds history queries for twenty distinct players with independently confirmed appearances', function (): void {
    $selections = [$this->selection];
    foreach (range(103, 121) as $id) {
        DB::table('players')->insert(['nhl_id' => $id, 'nhl_team_id' => 1, 'first_name' => 'Batch', 'last_name' => (string) $id, 'full_name' => 'Batch '.$id]);
        foreach ([2025020700, 2026020700, 2026020701, 2026020702] as $game) {
            DB::table('nhl_boxscores')->insert(['nhl_game_id' => $game, 'nhl_player_id' => $id, 'nhl_team_id' => 1,
                'position' => 'C', 'toi_seconds' => 600, 'goals' => 0, 'assists' => 0, 'points' => 0, 'sog' => 3, 'updated_at' => '2027-01-02 08:00:00']);
        }
        $selections[] = [...$this->selection, 'selection_id' => 'p'.$id, 'nhl_player_id' => $id];
    }
    foreach ([2025020700, 2026020700, 2026020701, 2026020702] as $game) {
        ($this->confirm)($game);
    }
    DB::enableQueryLog();
    DB::flushQueryLog();
    $response = ($this->history)(['selections' => $selections])->assertOk()->assertJsonCount(20, 'results');
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($queries)->toBeLessThanOrEqual(8)->and(strlen($response->getContent()))->toBeLessThanOrEqual(110000);
    foreach ($response->json('results') as $result) {
        expect($result['windows'][0]['eligible_games'])->toBe(4);
    }
});


it('serves revised before and after lineup roles under the same story fact identity', function (): void {
    ($this->prepare)();
    $revision = ($this->saveProjection)();
    $savedPrediction = DB::table('nhl_game_prediction_revisions')->where('id', $revision)->value('payload');
    $before = collect(($this->facts)('pregame_stories')->json('items'))->firstWhere('kind', 'pregame_availability');
    $this->record['lineups'][1]['players'][0]['line_key'] = 'F2';
    ($this->prepare)();
    $after = collect(($this->facts)('pregame_stories')->assertOk()->json('items'))->firstWhere('kind', 'pregame_availability');
    expect($after['fact_id'])->toBe($before['fact_id'])->and($after['revision'])->toBeGreaterThan($before['revision'])
        ->and($after['data']['old_role']['line_key'])->toBe('F1')->and($after['data']['new_role']['line_key'])->toBe('F2')
        ->and($after['state'])->toBe('projected');
    ($this->history)()->assertOk()->assertJsonPath('results.0.projection.prediction_revision_id', $revision)
        ->assertJsonPath('results.0.projection.lineup_context.line_key', 'F1');
    expect(DB::table('nhl_game_prediction_revisions')->where('id', $revision)->value('payload'))->toBe($savedPrediction);
});

it('replays overlapping change packets without resurrecting a withdrawn consumer fact', function (): void {
    ($this->publish)([($this->fact)('a', 1)]);
    $created = ($this->facts)('consumer_acceptance', ['limit' => 1], true)->assertOk()->json();
    ($this->publish)([]);
    $withdrawn = ($this->facts)('consumer_acceptance', ['cursor' => $created['next_cursor']], true)->assertOk()->json();
    $display = $seen = [];
    $apply = function (array $items) use (&$display, &$seen): void {
        foreach ($items as $fact) {
            if (($seen[$fact['fact_id']] ?? 0) >= $fact['revision']) {
                continue;
            }
            $seen[$fact['fact_id']] = $fact['revision'];
            if ($fact['state'] === 'withdrawn') {
                unset($display[$fact['fact_id']]);
            } else {
                $display[$fact['fact_id']] = $fact;
            }
        }
    };
    $apply($created['items']);
    $apply($withdrawn['items']);
    $apply($created['items']);
    $apply($withdrawn['items']);
    expect($display)->toBe([])->and($seen[$created['items'][0]['fact_id']])->toBe(2);
    ($this->facts)('consumer_acceptance')->assertOk()->assertJsonCount(0, 'items');
});
