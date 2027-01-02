<?php

declare(strict_types=1);

use App\Jobs\RefreshNhlPublicGamePageJob;
use App\Models\NhlGame;
use App\Models\User;
use App\Services\NhlAnticipatedLineupPayload;
use App\Services\NhlGameLiveContext;
use App\Services\NhlPlayerPregameTrends;
use App\Services\NhlPublicGamePage;
use App\Services\NhlPublicGamePlayerContext;
use App\Services\NhlResearchFacts;
use App\Services\NhlStartingGoalieSelector;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    config(['cache.default' => 'array']);
    Cache::flush();
    Bus::fake();
    Http::preventStrayRequests();
    $this->mock(\App\Services\PlatformState::class)->shouldReceive('seeded')->andReturn(true);
    $this->mock(NhlGameLiveContext::class)->shouldReceive('publicDetail')->andReturnNull();
    $this->mock(NhlStartingGoalieSelector::class)->shouldReceive('select')->andReturnNull();
    $this->target = NhlGame::create(['nhl_game_id' => 2026020800, 'season_id' => '20262027', 'game_type' => 2,
        'game_date' => '2027-01-02', 'game_dow' => 'Sat', 'game_month' => 'Jan', 'game_state' => 'FUT',
        'start_time_utc' => '2027-01-02 19:00:00', 'home_team_id' => 1, 'away_team_id' => 2,
        'home_team_abbrev' => 'TOR', 'away_team_abbrev' => 'BOS']);
    $this->lineupRows = [];
    foreach (['home' => [1, 'TOR'], 'away' => [2, 'BOS']] as $side => [$team, $abbrev]) {
        DB::table('nhl_teams')->insert(['nhl_id' => $team, 'abbrev' => $abbrev]);
        foreach ([1, 2, 3] as $n) {
            DB::table('players')->insert(['nhl_id' => $team * 100 + $n, 'full_name' => $abbrev.' Player '.$n, 'first_name' => $abbrev, 'last_name' => 'Player', 'nhl_team_id' => $team, 'position' => $n === 2 ? 'G' : 'C']);
        }
        $this->lineupRows[$side] = ['nhl_game_id' => 2026020800, 'team_id' => $team, 'team_abbrev' => $abbrev,
            'last_observed_at' => '2027-01-02T10:00:00Z', 'players' => [
                ['nhl_player_id' => $team * 100 + 1, 'player_name' => $abbrev.' Forward', 'lineup_role' => 'forward'],
                ['nhl_player_id' => $team * 100 + 2, 'player_name' => $abbrev.' Goalie', 'lineup_role' => 'goalie'],
                ['nhl_player_id' => $team * 100 + 3, 'player_name' => $abbrev.' Scratch', 'lineup_role' => 'scratch'],
            ]];
    }
    $this->mock(NhlAnticipatedLineupPayload::class)->shouldReceive('build')->andReturnUsing(fn () => ['anticipated_lineups' => $this->lineupRows])
        ->getMock()->shouldReceive('gamePage')->andReturn(['game' => ['home' => [], 'away' => []]]);
    $this->baseline = ['quarter' => 1, 'historical_weight' => 1, 'season_weight' => 0, 'season_through_gp' => 0, 'historical_season_ids' => ['20232024', '20242025', '20252026']];
    $this->comparison = fn (array $extra = []): array => [...['metric' => 'EV_sog_per_60', 'window' => 'last_10',
        'unit' => 'shots_on_goal_per_60', 'recent' => 12, 'baseline' => 8, 'signed_change' => 4,
        'sample' => ['games' => 8, 'missing_games' => 0, 'toi_seconds' => 7200],
        'historical_sample' => ['games' => 150, 'missing_games' => 0, 'toi_seconds' => 150000],
        'season_sample' => ['games' => 0, 'missing_games' => 0]], ...$extra];
    $this->publish = function (array $options = []): void {
        $id = $options['id'] ?? 101;
        $producer = $options['producer'] ?? 'player_trends';
        $version = match ($producer) {
            'player_trends' => NhlPlayerPregameTrends::VERSION, 'pregame_stories' => NhlPlayerPregameTrends::STORY_VERSION, default => NhlPlayerPregameTrends::MILESTONE_VERSION
        };
        $cutoff = $options['cutoff'] ?? '2027-01-02T10:00:00Z';
        $family = $options['family'] ?? 'shots';
        $scope = DB::table('nhl_research_fact_scopes')->where('nhl_game_id', 2026020800)->where('producer', $producer)->first();
        DB::table(NhlPlayerPregameTrends::TABLE)->updateOrInsert(
            ['nhl_game_id' => 2026020800, 'version' => $version, 'nhl_player_id' => $id, 'source_cutoff_at' => $cutoff],
            ['team_id' => $options['team'] ?? intdiv($id, 100), 'player_name' => 'Fixture', 'status' => $options['status'] ?? 'complete',
                'cohort_hash' => str_repeat('a', 64), 'cohort_size' => 4, 'admitted_at' => now(), 'queued_at' => now(), 'completed_at' => now(), 'updated_at' => now()]
        );
        $data = ['team_id' => $options['team'] ?? intdiv($id, 100), 'baseline' => $this->baseline,
            'comparisons' => $options['comparisons'] ?? [($this->comparison)()]];
        app(NhlResearchFacts::class)->publish(2026020800, $producer, (int) ($scope?->generation ?? 0), [
            'status' => ($options['state'] ?? '') === 'withdrawn' ? 'complete' : 'partial', 'source_version' => 'fixture:'.(($scope?->generation ?? 0) + 1), 'rule_version' => 'fixture_v1',
            'data_cutoff_at' => $cutoff, 'facts' => [['fact_key' => 'player:'.$id.':'.$family, 'kind' => 'player_'.$family.'_trend',
                'subject_type' => 'player', 'nhl_subject_id' => $id, 'state' => $options['state'] ?? 'confirmed', 'reason' => ($options['state'] ?? '') === 'withdrawn' ? 'no_longer_qualifies' : null, 'data' => [...$data, ...($options['data'] ?? [])]]]]);
    };
    $this->context = fn (): array => app(NhlPublicGamePlayerContext::class)->prepare($this->target->fresh());
    $this->capture = function (): array {
        app(NhlPublicGamePage::class)->payload(2026020800);
        app(NhlPublicGamePage::class)->capturePregame(2026020800);
        return $this->target->fresh()->public_pregame_snapshot['sections']['factors']['player_context'];
    };
    $this->milestone = ['milestone_id' => 'player:101:g:20', 'metric' => 'g', 'scope' => 'season_total', 'action' => null,
        'target' => 20, 'current_total' => 18, 'distance' => 2, 'status' => 'approaching', 'reference_season_ids' => []];
    $this->publishMilestone = function (array $extra = []): void {
        ($this->publish)(['producer' => 'player_milestones', 'family' => 'milestones', 'data' => [
            'freshness' => 'prepared', 'complete' => true, 'comparisons' => ['g' => ['current' => ['confirmed' => true]]],
            'milestones' => [$this->milestone], ...$extra]]);
    };
});
afterEach(function (): void { $this->travelBack(); });

it('publishes facts then captures and serves their numeric values through the public HTTP panel', function (): void {
    ($this->publish)();
    $this->assertDatabaseHas('nhl_research_fact_scopes', ['producer' => 'player_trends', 'generation' => 1]);
    ($this->capture)();
    $this->getJson('/games/2026020800/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context.windows.last_10.initial.0.value', 12)
        ->assertJsonPath('data.player_context.windows.last_10.initial.0.baseline_value', 8)
        ->assertJsonPath('data.player_context.windows.last_10.initial.0.sample.games', 8);
});
it('serves the same public context to an ordinary signed-in visitor', function (): void {
    ($this->publish)();
    ($this->capture)();
    $this->actingAs(User::factory()->create())->getJson('/games/2026020800/details?section=factors')->assertOk()
        ->assertJsonPath('data.player_context.lineups.home.player_ids', [101, 102]);
});
it('includes a lineup player who is absent from prediction contributors', function (): void {
    ($this->publish)();
    expect(($this->context)()['windows']['last_10']['initial'][0]['player_id'])->toBe(101);
});
it('excludes scratched players even when their facts are confirmed', function (): void {
    ($this->publish)(['id' => 103]);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('rejects facts for the wrong team', function (): void {
    ($this->publish)(['team' => 2]);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('rejects future context cutoffs', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 12:01:00 UTC'));
    ($this->publish)(['cutoff' => '2027-01-02T12:00:00Z']);
    $this->travelTo(CarbonImmutable::parse('2027-01-02 11:00:00 UTC'));
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('rejects context at puck drop', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 19:01:00 UTC'));
    ($this->publish)(['cutoff' => '2027-01-02T19:00:00Z']);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('does not resurrect old facts while their latest cohort is queued', function (): void {
    ($this->publish)();
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['status' => 'queued']);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('requires matching metadata and fact cutoff', function (): void {
    ($this->publish)();
    DB::table(NhlPlayerPregameTrends::TABLE)->update(['source_cutoff_at' => '2027-01-02T10:30:00Z']);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('does not publish a family with missing sample games', function (): void {
    ($this->publish)(['comparisons' => [($this->comparison)(['sample' => ['games' => 5, 'missing_games' => 1]])]]);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('preserves zero production and null relative change against a zero baseline', function (): void {
    ($this->publish)(['producer' => 'pregame_stories', 'family' => 'production', 'comparisons' => [($this->comparison)([
        'metric' => 'g', 'unit' => 'per_appearance', 'recent' => 1, 'baseline' => 0, 'signed_change' => 1])]]);
    $row = ($this->context)()['windows']['last_10']['initial'][0];
    expect($row['baseline_value'])->toBe(0.0)->and($row['percentage_change'])->toBeNull();
});
it('uses goalie comparisons for an authoritative goalie slot', function (): void {
    ($this->publish)(['id' => 102, 'producer' => 'pregame_stories', 'family' => 'goalies', 'comparisons' => [($this->comparison)([
        'metric' => 'save_pct', 'unit' => 'percent_0_100', 'recent' => 90, 'baseline' => 92, 'signed_change' => -2])]]);
    expect(($this->context)()['windows']['last_10']['groups']['goalies'][0]['delta'])->toBe(-2.0);
});
it('does not apply skater comparisons to a goalie', function (): void {
    ($this->publish)(['id' => 102]);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('keeps Last 5 Last 10 and Last 20 separate', function (): void {
    ($this->publish)(['comparisons' => [($this->comparison)(['window' => 'last_5'])]]);
    $context = ($this->context)();
    expect($context['windows']['last_5']['initial'])->toHaveCount(1)->and($context['windows']['last_10']['initial'])->toBe([]);
});
it('balances available team observations without duplicating a player in the summary', function (): void {
    ($this->publish)();
    ($this->publish)(['id' => 201]);
    $initial = ($this->context)()['windows']['last_10']['initial'];
    expect(array_column($initial, 'side'))->toBe(['away', 'home'])->and(array_column($initial, 'player_id'))->toBe([201, 101]);
});
it('keeps different units in distinct categories rather than sorting their raw values together', function (): void {
    ($this->publish)(['family' => 'usage', 'comparisons' => [($this->comparison)(['metric' => 'PP_toi_per_game', 'unit' => 'seconds_per_game', 'recent' => 180, 'baseline' => 100, 'signed_change' => 80])]]);
    expect(($this->context)()['windows']['last_10']['groups']['opportunity'][0]['label'])->toBe('PP TOI/GP');
});
it('shows only approaching confirmed milestone targets', function (): void {
    ($this->publishMilestone)();
    expect(($this->context)()['milestones'][0]['distance'])->toBe(2);
});
it('excludes already achieved milestones from upcoming targets', function (): void {
    ($this->publishMilestone)(['milestones' => [[...$this->milestone, 'status' => 'reached', 'distance' => 0]]]);
    expect(($this->context)()['milestones'])->toBe([]);
});
it('withholds milestones with unconfirmed current totals', function (): void {
    ($this->publishMilestone)(['comparisons' => ['g' => ['current' => ['confirmed' => false]]]]);
    expect(($this->context)()['milestones'])->toBe([]);
});
it('keeps pending milestone replacements distinct from a confirmed absence of targets', function (): void {
    ($this->publishMilestone)(['freshness' => 'replacement_pending']);
    $context = ($this->context)();
    expect($context['milestones'])->toBe([])->and($context['milestone_status'])->toBe('not_prepared');
});
it('does not advertise full milestone assessment when only one lineup player was prepared', function (): void {
    ($this->publishMilestone)();
    expect(($this->context)()['milestone_status'])->toBe('incomplete');
});
it('retains prepared context unchanged through the live stage', function (): void {
    ($this->publish)();
    $context = ($this->capture)();
    $this->target->update(['game_state' => 'LIVE']);
    DB::table(NhlPlayerPregameTrends::TABLE)->delete();
    $this->getJson('/games/2026020800/details?section=factors')->assertOk()->assertJsonPath('data.player_context', $context);
});
it('retains prepared context unchanged through the final stage and cache expiry', function (): void {
    ($this->publishMilestone)();
    $context = ($this->capture)();
    $this->target->update(['game_state' => 'OFF']);
    Cache::flush();
    $this->getJson('/games/2026020800/details?section=factors')->assertOk()->assertJsonPath('data.player_context', $context);
});
it('never prepares new context on a cold public read', function (): void {
    ($this->publish)();
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            throw new \RuntimeException('A GET must never call this.');
        }
    });
    $this->getJson('/games/2026020800/details?section=factors')->assertOk()->assertJsonPath('data.player_context', null);
    Bus::assertDispatched(RefreshNhlPublicGamePageJob::class, fn ($j): bool => $j->pregameOnly);
});
it('leaves optional context missing in an older archived view instead of inserting current facts', function (): void {
    ($this->publish)();
    $this->target->update(['game_state' => 'OFF']);
    $this->getJson('/games/2026020800/details?section=factors')->assertOk()->assertJsonMissingPath('data.player_context');
    Bus::assertNothingDispatched();
});
it('does not request public presentation after puck drop', function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-02 20:00:00 UTC'));
    app(NhlPublicGamePage::class)->requestPlayerContext(2026020800, true);
    Bus::assertNothingDispatched();
});
it('fences player-context captures without invalidating shared expectation preparation', function (): void {
    Cache::forever('nhl:public-game:version:2026020800', 'keep-expectations');
    Cache::forever('nhl:public-game:player-context-version:2026020800', 'old');
    app(NhlPublicGamePage::class)->requestPlayerContext(2026020800, true);
    expect(Cache::get('nhl:public-game:player-context-version:2026020800'))->not->toBe('old')
        ->and(Cache::get('nhl:public-game:version:2026020800'))->toBe('keep-expectations');
    Bus::assertDispatched(RefreshNhlPublicGamePageJob::class, fn ($j): bool => $j->pregameOnly && $j->queue === 'default' && $j->predictionFingerprint === null);
});
it('keeps private detector details out of curated public evidence', function (): void {
    ($this->publish)(['data' => ['private_coefficient' => 'NEVER_PUBLIC']]);
    expect(json_encode(($this->context)()))->not->toContain('NEVER_PUBLIC');
});
it('returns a missing game response without preparing any context', function (): void {
    $this->getJson('/games/2026020999/details?section=factors')->assertNotFound();
    Bus::assertNothingDispatched();
});
it('rejects invalid detail sections through the retained public validation', function (): void {
    $this->getJson('/games/2026020800/details?section=private')->assertUnprocessable();
});

it('retains successful public sections if optional player context preparation fails', function (): void {
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            throw new \RuntimeException('Fixture unavailable saved context');
        }
    });
    app(NhlPublicGamePage::class)->payload(2026020800);
    app(NhlPublicGamePage::class)->capturePregame(2026020800);
    expect($this->target->fresh()->public_pregame_snapshot['sections']['factors']['player_context'])->toBeNull();
    $this->getJson('/games/2026020800/details?section=factors')->assertOk();
});
it('refreshes public saved presentation after a story producer publication', function (): void {
    ($this->publish)(['producer' => 'pregame_stories', 'family' => 'production']);
    app(\App\Services\NhlPregameStoryFacts::class)->publish(2026020800);
    Bus::assertDispatched(RefreshNhlPublicGamePageJob::class, fn ($j): bool => $j->pregameOnly && $j->predictionFingerprint === null);
});
it('refreshes public saved presentation after a milestone producer publication', function (): void {
    ($this->publishMilestone)();
    app(\App\Services\NhlPlayerPregameMilestones::class)->publish(2026020800);
    Bus::assertDispatched(RefreshNhlPublicGamePageJob::class, fn ($j): bool => $j->pregameOnly && $j->predictionFingerprint === null);
});
it('removes a previously confirmed observation after its registry withdrawal', function (): void {
    ($this->publish)();
    ($this->publish)(['state' => 'withdrawn']);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('removes a traded or replaced player when absent from the current validated lineup', function (): void {
    ($this->publish)();
    $this->lineupRows['home']['players'] = array_filter($this->lineupRows['home']['players'], fn ($p): bool => $p['nhl_player_id'] !== 101);
    expect(($this->context)()['windows']['last_10']['initial'])->toBe([]);
});
it('breaks same-metric ties by actual sample and canonical player identity', function (): void {
    ($this->publish)(['id' => 201]);
    ($this->publish)();
    expect(array_column(($this->context)()['windows']['last_10']['groups']['shooting'], 'player_id'))->toBe([101, 201]);
});
it('hides assessed empty milestone results only after the entire eligible lineup was assessed', function (): void {
    foreach ([101, 102, 201, 202] as $id) {
        ($this->publish)(['id' => $id, 'producer' => 'player_milestones', 'family' => 'milestones',
            'data' => ['freshness' => 'prepared', 'complete' => true, 'milestones' => [],
                'comparisons' => array_fill_keys(in_array($id, [102, 202], true) ? ['wins', 'so', 'gp', 'sv'] : ['g', 'a', 'pts', 'h', 'b', 'ppp'], ['current' => ['confirmed' => true]])]]);
    }
    $context = ($this->context)();
    expect($context['milestones'])->toBe([])->and($context['milestone_status'])->toBe('assessed');
});

it('serves prepared Factors without dispatching replacement work on every visit', function (): void {
    ($this->publish)();
    ($this->capture)();
    $this->getJson('/games/2026020800/details?section=factors')->assertOk();
    Bus::assertNotDispatched(RefreshNhlPublicGamePageJob::class);
});
it('rejects an in-flight capture when an optional publication changes its presentation version', function (): void {
    app()->instance(NhlPublicGamePlayerContext::class, new class () {
        public function prepare(): array
        {
            Cache::forever('nhl:public-game:player-context-version:2026020800', 'changed-during-capture');
            return ['version' => NhlPublicGamePlayerContext::VERSION];
        }
    });
    app(NhlPublicGamePage::class)->payload(2026020800);
    app(NhlPublicGamePage::class)->capturePregame(2026020800);
    expect($this->target->fresh()->public_pregame_snapshot)->toBeNull();
});
it('reads only saved registry and cohort data when curating player context', function (): void {
    ($this->publish)();
    DB::enableQueryLog();
    ($this->context)();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect(implode(' ', $queries))->not->toContain('play_by_plays')->not->toContain('nhl_game_summaries')->not->toContain('nhl_shot_attempts_facts');
});

it('captures full-lineup trends without a forecast or previously prepared player page', function (): void {
    ($this->publish)();
    app(NhlPublicGamePage::class)->capturePregame(2026020800);
    $snapshot = $this->target->fresh()->public_pregame_snapshot;
    expect($snapshot['sections']['factors']['player_context']['windows']['last_10']['initial'][0]['player_id'])->toBe(101)
        ->and($snapshot['sections']['lineups']['home']['lineup']['players'][0]['nhl_player_id'])->toBe(101);
    Bus::assertNothingDispatched();
});

it('uses independent career confirmation to show a career target in public Factors', function (): void {
    ($this->publishMilestone)(['comparisons' => [], 'career' => ['metrics' => ['g' => ['confirmed' => true]]],
        'milestones' => [[...$this->milestone, 'scope' => 'career_total', 'target' => 400, 'current_total' => 397, 'distance' => 3]]]);
    expect(($this->context)()['milestones'][0]['scope'])->toBe('career_total');
});
it('does not authorize a career target from season-only confirmation', function (): void {
    ($this->publishMilestone)(['milestones' => [[...$this->milestone, 'scope' => 'career_total']]]);
    expect(($this->context)()['milestones'])->toBe([]);
});

it('keeps career coverage separate from completed season milestone coverage', function (): void {
    foreach ([101, 102, 201, 202] as $id) {
        ($this->publish)(['id' => $id, 'producer' => 'player_milestones', 'family' => 'milestones', 'data' => [
            'freshness' => 'prepared', 'complete' => true, 'milestones' => [],
                'comparisons' => array_fill_keys(in_array($id, [102, 202], true) ? ['wins', 'so', 'gp', 'sv'] : ['g', 'a', 'pts', 'h', 'b', 'ppp'], ['current' => ['confirmed' => true]])]]);
    }
    $context = ($this->context)();
    expect($context['milestone_status'])->toBe('assessed')->and($context['career_status'])->toBe('not_prepared');
});


it('names lineup players lacking a matching saved milestone assessment', function (): void {
    $issues = ($this->context)()['availability']['season_milestones']['issues'];
    expect($issues[0])->toMatchArray(['player_id' => 101, 'name' => 'TOR Forward', 'team' => 'TOR']);
    expect($issues[0]['metrics'][0])->toBe(['metric' => 'g', 'reason' => 'saved_player_assessment_missing']);
});
it('preserves a confirmed target when other metrics for the same player lack evidence', function (): void {
    ($this->publishMilestone)(['complete' => false]);
    $context = ($this->context)();
    expect($context['milestones'][0]['target'])->toBe(20)
        ->and($context['availability']['season_milestones']['issues'][0]['metrics'][0])->toBe(['metric' => 'a', 'reason' => 'metric_assessment_missing']);
});
it('distinguishes legacy career preparation from a completed season assessment', function (): void {
    ($this->publishMilestone)();
    $issues = ($this->context)()['availability']['career_milestones']['issues'];
    expect($issues[0]['metrics'][0]['reason'])->toBe('saved_career_assessment_missing');
});
it('retains the saved metric reason and source issue count for incomplete milestones', function (): void {
    ($this->publishMilestone)(['complete' => false, 'source_issue_count' => 13,
        'comparisons' => ['g' => ['current' => ['confirmed' => false, 'reason' => 'counting_evidence_incomplete']]]]);
    $issue = ($this->context)()['availability']['season_milestones']['issues'][0];
    expect($issue['metrics'][0])->toBe(['metric' => 'g', 'reason' => 'counting_evidence_incomplete'])
        ->and($issue['source_issue_count'])->toBe(13);
});
it('counts confirmed unchanged comparisons without manufacturing a trending row', function (): void {
    ($this->publish)(['comparisons' => [($this->comparison)(['recent' => 8, 'baseline' => 8, 'signed_change' => 0])]]);
    $context = ($this->context)();
    expect($context['availability']['trending']['last_10']['confirmed_players'])->toBe(1)
        ->and($context['availability']['trending']['last_10']['comparison_count'])->toBe(1)
        ->and($context['windows']['last_10']['initial'])->toBe([]);
});
it('does not count cross-team evidence as a confirmed comparison', function (): void {
    ($this->publish)(['team' => 2]);
    expect(($this->context)()['availability']['trending']['last_10']['confirmed_players'])->toBe(0);
});
it('records coverage independently for each recent window', function (): void {
    ($this->publish)();
    $availability = ($this->context)()['availability']['trending'];
    expect($availability['last_10']['comparison_count'])->toBe(1)
        ->and($availability['last_5']['comparison_count'])->toBe(0);
});
it('publishes and stores evidence diagnostics before serving them over public HTTP', function (): void {
    ($this->publishMilestone)(['complete' => false]);
    ($this->capture)();
    expect($this->target->fresh()->public_pregame_snapshot['sections']['factors']['player_context']['availability']['season_milestones']['expected_players'])->toBe(4);
    $this->getJson('/games/2026020800/details?section=factors&observe=1')->assertOk()
        ->assertJsonPath('data.player_context.availability.season_milestones.issues.0.name', 'TOR Forward')
        ->assertJsonPath('data.player_context.availability.career_milestones.issues.0.metrics.0.reason', 'saved_career_assessment_missing');
});
