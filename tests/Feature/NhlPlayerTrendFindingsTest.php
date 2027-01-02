<?php

declare(strict_types=1);

use App\Models\ApiClient;
use App\Services\NhlCustomGamePredictionInputs;
use App\Services\NhlPlayerPregameTrends;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2027-01-01 11:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    config(['cache.default' => 'array']);
    DB::table('nhl_games')->insert(['nhl_game_id' => 2026020800, 'season_id' => '20262027', 'game_type' => 2,
        'game_state' => 'FUT', 'game_date' => '2027-01-01', 'game_dow' => 'Friday', 'game_month' => 'January',
        'start_time_utc' => '2027-01-01 19:00:00', 'home_team_id' => 1, 'away_team_id' => 2]);
    DB::table('players')->insert(['nhl_id' => 101, 'first_name' => 'Test', 'last_name' => 'Skater', 'full_name' => 'Test Skater']);
    $this->mock(NhlCustomGamePredictionInputs::class)->shouldReceive('anticipatedParticipants')->andReturn([
        'players' => [101 => ['team' => 1, 'role' => 'F', 'name' => 'Test Skater']],
    ]);
    $this->service = app(NhlPlayerPregameTrends::class);
    $this->comparison = fn (array $extra = []): array => array_replace([
        'window' => 'last_5', 'metric' => 'EV_share_pct', 'unit' => 'percent', 'recent' => 40.0, 'baseline' => 30.0,
        'sample' => ['games' => 4, 'toi_seconds' => 2400, 'missing_games' => 0],
        'historical_sample' => ['games' => 200, 'toi_seconds' => 120000, 'missing_games' => 0],
        'season_sample' => ['games' => 18, 'toi_seconds' => 10800, 'missing_games' => 0],
    ], $extra);
    $this->payload = fn (array $extra = []): array => array_replace([
        'complete' => true, 'team_game_number' => 22, 'baseline' => $this->service->baseline(22),
        'proof' => ['usage' => true, 'shots' => true, 'deployment' => true],
        'limits' => ['player_strength_ratings' => false], 'comparisons' => [($this->comparison)()], 'deployment' => [],
    ], $extra);
    $this->group = fn (array $ids): array => ['group_type' => 'PP', 'shared_seconds' => 180,
        'other_members' => array_map(fn ($id): array => ['player_id' => $id, 'name' => 'Player '.$id], $ids)];
    $this->deployment = function (array $recent, ?array $history, ?array $season): array {
        return ['recent' => ['last_5' => ['most_used_groups' => ['PP' => [$recent]]]],
            'historical' => ['most_used_groups' => ['PP' => $history === null ? [] : [$history]]],
            'season' => ['most_used_groups' => ['PP' => $season === null ? [] : [$season]]]];
    };
    $this->admit = fn (): int => $this->service->requestGame(2026020800, '2027-01-01T11:00:00Z')[0];
    $this->publishSaved = function (array $payload): int {
        $id = ($this->admit)();
        DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update([
            'status' => 'complete', 'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'source_hash' => str_repeat('a', 64), 'completed_at' => now(),
        ]);
        $this->service->publishGameFor($id);

        return $id;
    };
    $this->token = 'trend-findings-token';
    ApiClient::query()->create(['name' => 'Trend consumer', 'slug' => 'trend-consumer',
        'token_prefix' => substr($this->token, 0, 12), 'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->read = fn () => $this->withToken($this->token)->getJson('/api/nhl-research-facts?nhl_game_id=2026020800&producer=player_trends');
});

it('describes increased share in percentage points', function (): void {
    $finding = $this->service->findings(($this->payload)())['usage'][0];
    expect($finding['direction'])->toBe('increased')->and($finding['text'])->toContain('30% to 40% (+10 percentage points)');
});

it('describes a decrease without calling it worse performance', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['recent' => 20])]]);
    expect($this->service->findings($p)['usage'][0]['text'])->toBe('EV ice-time share decreased from 30% to 20% (-10 percentage points).');
});

it('retains unchanged numeric comparisons explicitly', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['recent' => 30])]]);
    expect($this->service->findings($p)['usage'][0]['direction'])->toBe('unchanged');
});

it('describes PP ice time in seconds per actual appearance', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['metric' => 'PP_toi_per_game', 'recent' => 120, 'baseline' => 60])]]);
    expect($this->service->findings($p)['usage'][0]['text'])->toBe('PP ice time per appearance increased from 60s to 120s (+100%).');
});

it('keeps SAT and SOG descriptions in the shots family', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['metric' => 'PK_sat_per_60', 'recent' => 6, 'baseline' => 4]),
        ($this->comparison)(['metric' => 'PP_sog_per_60', 'recent' => 3, 'baseline' => 4])]]);
    $out = $this->service->findings($p);
    expect($out['usage'])->toBe([])->and($out['shots'][0]['text'])->toContain('PK SAT/60 increased')
        ->and($out['shots'][1]['text'])->toContain('PP SOG/60 decreased');
});

it('does not invent a relative percentage for a zero baseline', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['metric' => 'EV_sog_per_60', 'baseline' => 0, 'recent' => 4])]]);
    expect($this->service->findings($p)['shots'][0]['text'])->toContain('relative change unavailable');
});

it('does not turn an unavailable recent value into a decrease', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['recent' => null])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('requires both baseline components when the blend uses both', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['season_sample' => ['games' => 0, 'missing_games' => 0]])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('ignores the unused historical component in the third quarter', function (): void {
    $p = ($this->payload)(['baseline' => $this->service->baseline(43), 'comparisons' => [($this->comparison)(['historical_sample' => []])]]);
    expect($this->service->findings($p)['usage'])->toHaveCount(1);
});

it('requires actual recent appearances', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['sample' => ['games' => 0, 'missing_games' => 0]])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('suppresses findings for missing source inputs', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['sample' => ['games' => 4, 'missing_games' => 1]])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('requires family-specific saved source confirmation', function (): void {
    $p = ($this->payload)(['proof' => ['usage' => false, 'shots' => true, 'deployment' => false]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('links evidence by stable metric and team-game window', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['window' => 'last_20'])]]);
    expect($this->service->findings($p)['usage'][0])->toMatchArray([
        'key' => 'last_20:EV_share_pct', 'evidence' => ['window' => 'last_20', 'metric' => 'EV_share_pct'],
    ]);
});

it('keeps small measured changes visible', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['recent' => 0.000002, 'baseline' => 0.000001])]]);
    expect($this->service->findings($p)['usage'][0]['text'])->toContain('0.000001% to 0.000002%');
});

it('rejects nonfinite values rather than producing invalid public text', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['recent' => INF])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('ignores unsupported metrics and windows', function (): void {
    $p = ($this->payload)(['comparisons' => [($this->comparison)(['metric' => 'predicted_win_probability']),
        ($this->comparison)(['window' => 'last_99'])]]);
    expect($this->service->findings($p)['usage'])->toBe([]);
});

it('describes partner changes with exact observed counts', function (): void {
    $p = ($this->payload)(['deployment' => ['recent' => ['last_10' => ['partner_changes' => ['EV' => [
        'available' => true, 'new_leading_partners' => [['player_id' => 102]], 'previous_leading_partners' => [['player_id' => 103]],
    ]]]]]]);
    expect($this->service->findings($p)['deployment'][0]['text'])->toBe('EV leading partners changed (1 new, 1 no longer leading).');
});

it('does not claim partner changes when the reference is unavailable', function (): void {
    $p = ($this->payload)(['deployment' => ['recent' => ['last_5' => ['partner_changes' => ['PP' => [
        'available' => false, 'new_leading_partners' => [['player_id' => 102]],
    ]]]]]]);
    expect($this->service->findings($p)['deployment'])->toBe([]);
});

it('describes changed most-used special-teams units', function (): void {
    $p = ($this->payload)(['deployment' => ($this->deployment)(($this->group)([102, 103]), ($this->group)([104]), ($this->group)([104]))]);
    expect($this->service->findings($p)['deployment'][0]['text'])->toBe('Most-used PP unit differs from baseline groups.');
});

it('does not treat member order as a unit change', function (): void {
    $p = ($this->payload)(['deployment' => ($this->deployment)(($this->group)([103, 102]), ($this->group)([102, 103]), ($this->group)([102, 103]))]);
    expect($this->service->findings($p)['deployment'])->toBe([]);
});

it('does not call a blended baseline group new if either component already contains it', function (): void {
    $p = ($this->payload)(['deployment' => ($this->deployment)(($this->group)([102]), ($this->group)([102]), ($this->group)([103]))]);
    expect($this->service->findings($p)['deployment'])->toBe([]);
});

it('requires every selected baseline group for a unit finding', function (): void {
    $p = ($this->payload)(['deployment' => ($this->deployment)(($this->group)([102]), ($this->group)([103]), null)]);
    expect($this->service->findings($p)['deployment'])->toBe([]);
});

it('adds findings to retained saved comparisons without recalculating history', function (): void {
    $payload = ($this->payload)();
    $this->service = $this->partialMock(NhlPlayerPregameTrends::class);
    $this->service->shouldNotReceive('calculate');
    $id = ($this->publishSaved)($payload);
    $saved = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    expect($saved['comparisons'])->toEqual($payload['comparisons'])->and($saved['findings_version'])->toBe(NhlPlayerPregameTrends::FINDINGS_VERSION)
        ->and($saved['findings']['usage'])->toHaveCount(1);
});

it('publishes stored findings and samples through authenticated HTTP after background build', function (): void {
    $id = ($this->admit)();
    $service = $this->partialMock(NhlPlayerPregameTrends::class);
    $service->shouldReceive('calculate')->once()->andReturn(($this->payload)(['source_game_ids' => [], 'source_identity' => []]));
    $service->build($id, 1);
    $service->publishGameFor($id);
    $this->assertDatabaseHas(NhlPlayerPregameTrends::TABLE, ['id' => $id, 'status' => 'complete']);
    $response = ($this->read)()->assertOk();
    $usage = collect($response->json('items'))->firstWhere('kind', 'player_usage_trend');
    expect($usage['data']['findings_version'])->toBe(NhlPlayerPregameTrends::FINDINGS_VERSION)
        ->and($usage['data']['findings'][0]['text'])->toContain('30% to 40%')
        ->and($usage['data']['comparisons'][0]['sample']['games'])->toBe(4);
});

it('does not duplicate fact revisions when descriptions are replayed', function (): void {
    $id = ($this->publishSaved)(($this->payload)());
    $count = DB::table('nhl_research_fact_revisions')->count();
    $this->service->publishGameFor($id);
    expect(DB::table('nhl_research_fact_revisions')->count())->toBe($count);
});

it('revises the same fact identity when a corrected comparison changes direction', function (): void {
    $id = ($this->publishSaved)(($this->payload)());
    $first = collect(($this->read)()->assertOk()->json('items'))->firstWhere('kind', 'player_usage_trend');
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode(
        ($this->payload)(['comparisons' => [($this->comparison)(['recent' => 20])]]), JSON_THROW_ON_ERROR), 'source_hash' => str_repeat('b', 64)]);
    $this->service->publishGameFor($id);
    $next = collect(($this->read)()->assertOk()->json('items'))->firstWhere('kind', 'player_usage_trend');
    expect($next['fact_id'])->toBe($first['fact_id'])->and($next['revision'])->toBe($first['revision'] + 1)
        ->and($next['data']['findings'][0]['direction'])->toBe('decreased');
});

it('keeps inspection read-only for legacy saved descriptions', function (): void {
    $id = ($this->admit)();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete', 'payload' => json_encode(($this->payload)())]);
    $this->service->inspect(2026020800);
    expect(json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true))->not->toHaveKey('findings');
});

it('does not repurpose unfinished saved payloads as current findings', function (): void {
    $id = ($this->admit)();
    $this->service->publishGameFor($id);
    expect(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload)->toBeNull()
        ->and(DB::table('nhl_research_facts')->count())->toBe(0);
});


it('denies unauthenticated reads of findings on both fact endpoints', function (string $suffix): void {
    $this->getJson('/api/nhl-research-facts'.$suffix.'?nhl_game_id=2026020800&producer=player_trends')->assertUnauthorized();
})->with(['', '/changes']);

it('denies a token without stats scope on both findings endpoints', function (string $suffix): void {
    ApiClient::query()->where('slug', 'trend-consumer')->firstOrFail()->update(['scopes' => ['nhl-reference:read']]);
    $this->withToken($this->token)->getJson('/api/nhl-research-facts'.$suffix.'?nhl_game_id=2026020800&producer=player_trends')->assertForbidden();
})->with(['', '/changes']);

it('exposes a corrected finding through the ordered changes endpoint', function (): void {
    $id = ($this->publishSaved)(($this->payload)());
    $first = ($this->read)()->assertOk()->json();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['payload' => json_encode(
        ($this->payload)(['comparisons' => [($this->comparison)(['recent' => 20])]]), JSON_THROW_ON_ERROR), 'source_hash' => str_repeat('c', 64)]);
    $this->service->publishGameFor($id);
    $response = $this->withToken($this->token)->getJson('/api/nhl-research-facts/changes?'.http_build_query([
        'nhl_game_id' => 2026020800, 'producer' => 'player_trends', 'cursor' => $first['changes_cursor'],
    ]))->assertOk();
    $usage = collect($response->json('items'))->firstWhere('kind', 'player_usage_trend');
    expect($usage['data']['findings'][0]['direction'])->toBe('decreased');
});

it('saves descriptions even when research registry storage is unavailable', function (): void {
    $this->mock(App\Services\NhlResearchFacts::class)->shouldReceive('available')->andReturnFalse();
    $id = ($this->publishSaved)(($this->payload)());
    $saved = json_decode(DB::table(NhlPlayerPregameTrends::TABLE)->find($id)->payload, true);
    expect($saved['findings']['usage'][0]['direction'])->toBe('increased');
});

it('preserves the saved calculation generation cutoff and completion time while annotating', function (): void {
    $id = ($this->admit)();
    $at = now()->subHour()->toDateTimeString();
    DB::table(NhlPlayerPregameTrends::TABLE)->where('id', $id)->update(['status' => 'complete',
        'payload' => json_encode(($this->payload)()), 'source_hash' => str_repeat('d', 64), 'completed_at' => $at]);
    $before = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    $this->service->publishGameFor($id);
    $after = DB::table(NhlPlayerPregameTrends::TABLE)->find($id);
    expect($after->generation)->toBe($before->generation)->and($after->source_cutoff_at)->toBe($before->source_cutoff_at)
        ->and($after->completed_at)->toBe($before->completed_at);
});

it('keeps the full shot finding family within the existing public evidence bound', function (): void {
    $comparisons = [];
    foreach (['last_5', 'last_10', 'last_20'] as $window) {
        foreach (['EV', 'PP', 'PK'] as $strength) {
            foreach (['sat', 'sog'] as $metric) {
                $comparisons[] = ($this->comparison)(['window' => $window, 'metric' => $strength.'_'.$metric.'_per_60']);
            }
        }
    }
    ($this->publishSaved)(($this->payload)(['comparisons' => $comparisons]));
    $shots = collect(($this->read)()->assertOk()->json('items'))->firstWhere('kind', 'player_shots_trend');
    expect($shots['data']['findings'])->toHaveCount(18)
        ->and(strlen(json_encode($shots['data'], JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(16384);
});
