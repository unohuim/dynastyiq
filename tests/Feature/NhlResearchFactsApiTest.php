<?php

declare(strict_types=1);

use App\Models\ApiClient;
use App\Services\NhlResearchFacts;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-10 12:00:00 UTC'));
    Bus::fake();
    Http::preventStrayRequests();
    $this->gameId = 2026020900;
    $this->makeGame = function (int $id): void {
        DB::table('nhl_games')->insert(['nhl_game_id' => $id, 'season_id' => '20262027', 'game_type' => 2,
            'game_date' => '2026-12-10', 'game_dow' => 'Thursday', 'game_month' => 'December',
            'start_time_utc' => '2026-12-10 23:00:00', 'game_state' => 'FUT', 'created_at' => now(), 'updated_at' => now()]);
    };
    ($this->makeGame)($this->gameId);
    DB::table('players')->insert(['nhl_id' => 8470001, 'first_name' => 'Research', 'last_name' => 'Fixture',
        'full_name' => 'Research Fixture', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('nhl_teams')->insert(['nhl_id' => 1, 'abbrev' => 'BOS', 'created_at' => now(), 'updated_at' => now()]);
    $this->token = 'research-facts-fixture';
    $this->client = ApiClient::query()->create(['name' => 'Research', 'slug' => 'research',
        'token_prefix' => substr($this->token, 0, 12), 'token_hash' => ApiClient::hashToken($this->token), 'scopes' => ['nhl-stats:read']]);
    $this->registry = app(NhlResearchFacts::class);
    $this->fact = ['fact_key' => 'player:8470001:last_5', 'kind' => 'shot_volume', 'subject_type' => 'player',
        'nhl_subject_id' => 8470001, 'state' => 'confirmed', 'data' => ['recent' => 3.2, 'baseline' => 2.5]];
    $this->publish = function (
        ?array $facts = null,
        array $extra = [],
        ?int $generation = null,
        string $producer = 'shot_volume',
        ?int $gameId = null
    ): array {
        $id = $gameId ?? $this->gameId;
        $current = (int) (DB::table('nhl_research_fact_scopes')->where('nhl_game_id', $id)->where('producer', $producer)->value('generation') ?? 0);

        return $this->registry->publish($id, $producer, $generation ?? $current, array_replace([
            'status' => 'complete', 'source_version' => 'source-v1', 'rule_version' => 'rule-v1',
            'data_cutoff_at' => '2026-12-10T10:00:00Z', 'facts' => $facts ?? [$this->fact],
        ], $extra));
    };
    $this->readFacts = fn (array $extra = [], bool $changes = false) => $this->withToken($this->token)
        ->getJson('/api/nhl-research-facts'.($changes ? '/changes' : '').'?'.http_build_query(array_replace([
            'nhl_game_id' => $this->gameId, 'producer' => 'shot_volume',
        ], $extra)));
    $this->anotherFact = fn (string $key, float $value = 4.0): array => array_replace($this->fact,
        ['fact_key' => $key, 'data' => ['recent' => $value, 'baseline' => 2.5]]);
});

it('requires a bearer token on both fact reads', function (string $path): void {
    $this->getJson($path.'?nhl_game_id='.$this->gameId.'&producer=shot_volume')->assertUnauthorized();
})->with(['/api/nhl-research-facts', '/api/nhl-research-facts/changes']);

it('denies invalid partner tokens on both fact reads', function (bool $changes): void {
    $this->token = 'invalid';
    ($this->readFacts)([], $changes)->assertForbidden();
})->with([false, true]);

it('denies revoked clients on both fact reads', function (bool $changes): void {
    $this->client->update(['revoked_at' => now()]);
    ($this->readFacts)([], $changes)->assertForbidden();
})->with([false, true]);

it('denies reference only clients on both fact reads', function (bool $changes): void {
    $this->client->update(['scopes' => ['nhl-reference:read']]);
    ($this->readFacts)([], $changes)->assertForbidden();
})->with([false, true]);

it('allows scoped partners to read global facts without community ownership', function (bool $changes): void {
    ($this->publish)();
    ($this->readFacts)([], $changes)->assertOk()->assertJsonPath('items.0.subject_type', 'player');
})->with([false, true]);

it('validates game producer limit and cursor shape on both reads', function (bool $changes): void {
    ($this->readFacts)(['nhl_game_id' => 0, 'producer' => '../wrong', 'limit' => 201, 'cursor' => ['bad']], $changes)
        ->assertUnprocessable()->assertJsonValidationErrors(['nhl_game_id', 'producer', 'limit', 'cursor']);
})->with([false, true]);

it('returns not found for unknown games without creating a publication scope', function (): void {
    ($this->readFacts)(['nhl_game_id' => 999])->assertNotFound();
    $this->assertDatabaseCount('nhl_research_fact_scopes', 0);
});

it('distinguishes an unassessed game from an evaluated empty result', function (): void {
    ($this->readFacts)()->assertOk()->assertJsonPath('assessment.status', 'unassessed')->assertJsonCount(0, 'items');
    ($this->publish)([]);
    $this->assertDatabaseHas('nhl_research_fact_scopes', ['nhl_game_id' => $this->gameId, 'assessment_status' => 'complete']);
    ($this->readFacts)()->assertOk()->assertJsonPath('assessment.status', 'complete')
        ->assertJsonPath('assessment.generation', 1)->assertJsonCount(0, 'items');
});

it('publishes source backed facts through an internal action then database and HTTP', function (): void {
    ($this->publish)();
    $this->assertDatabaseHas('nhl_research_facts', ['fact_key' => $this->fact['fact_key'], 'revision' => 1]);
    ($this->readFacts)()->assertOk()->assertJsonPath('items.0.data.recent', 3.2)
        ->assertJsonPath('items.0.revision', 1)->assertJsonPath('items.0.change_type', 'created')
        ->assertJsonPath('items.0.source_version', 'source-v1')->assertJsonPath('items.0.rule_version', 'rule-v1')
        ->assertJsonPath('items.0.data_cutoff_at', '2026-12-10T10:00:00+00:00');
});

it('keeps fact identity stable across evidence revisions', function (): void {
    ($this->publish)();
    $id = ($this->readFacts)()->json('items.0.fact_id');
    ($this->publish)([($this->anotherFact)($this->fact['fact_key'], 4.5)]);
    ($this->readFacts)()->assertOk()->assertJsonPath('items.0.fact_id', $id)->assertJsonPath('items.0.revision', 2);
    $this->assertDatabaseCount('nhl_research_facts', 1);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 2);
});

it('replays identical assessments without appending revisions or advancing generation', function (): void {
    ($this->publish)();
    $result = ($this->publish)(null, [], 0);
    expect($result)->toMatchArray(['generation' => 1, 'changed' => 0, 'replayed' => true]);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 1);
});

it('normalizes evidence object key order without creating false changes', function (): void {
    ($this->publish)();
    $fact = array_replace($this->fact, ['data' => ['baseline' => 2.5, 'recent' => 3.2]]);
    expect(($this->publish)([$fact])['replayed'])->toBeTrue();
    $this->assertDatabaseCount('nhl_research_fact_revisions', 1);
});

it('returns explicit corrected changes without rewriting prior evidence', function (): void {
    ($this->publish)();
    ($this->publish)([($this->anotherFact)($this->fact['fact_key'], 2.0)], ['is_correction' => true]);
    ($this->readFacts)([], true)->assertOk()->assertJsonPath('items.0.data.recent', 3.2)
        ->assertJsonPath('items.1.data.recent', 2)->assertJsonPath('items.1.change_type', 'corrected');
});

it('withdraws omitted facts only after a complete assessment', function (): void {
    ($this->publish)();
    ($this->publish)([]);
    ($this->readFacts)()->assertOk()->assertJsonCount(0, 'items');
    ($this->readFacts)([], true)->assertOk()->assertJsonPath('items.1.state', 'withdrawn')
        ->assertJsonPath('items.1.reason', 'not_returned_by_complete_assessment');
});

it('retains omitted facts after partial assessment', function (): void {
    ($this->publish)();
    ($this->publish)([], ['status' => 'partial', 'error_code' => 'missing_source']);
    ($this->readFacts)()->assertOk()->assertJsonPath('assessment.status', 'partial')->assertJsonCount(1, 'items');
    $this->assertDatabaseCount('nhl_research_fact_revisions', 1);
});

it('retains facts and last valid provenance after failed evaluation', function (): void {
    ($this->publish)();
    ($this->publish)([], ['status' => 'failed', 'error_code' => 'source_unavailable', 'source_version' => 'failed-source']);
    ($this->readFacts)()->assertOk()->assertJsonPath('assessment.status', 'failed')
        ->assertJsonPath('assessment.source_version', 'source-v1')->assertJsonCount(1, 'items');
});

it('restores a withdrawn fact under its original stable identity', function (): void {
    ($this->publish)();
    $id = ($this->readFacts)()->json('items.0.fact_id');
    ($this->publish)([]);
    ($this->publish)();
    ($this->readFacts)()->assertOk()->assertJsonPath('items.0.fact_id', $id)
        ->assertJsonPath('items.0.revision', 3)->assertJsonPath('items.0.change_type', 'restored');
});

it('records projected to confirmed transitions without changing identity', function (): void {
    ($this->publish)([array_replace($this->fact, ['state' => 'projected'])]);
    ($this->publish)();
    ($this->readFacts)([], true)->assertOk()->assertJsonPath('items.0.state', 'projected')
        ->assertJsonPath('items.1.state', 'confirmed')->assertJsonPath('items.1.revision', 2);
});

it('fences delayed worker results using their original generation', function (): void {
    ($this->publish)();
    expect(fn () => ($this->publish)([($this->anotherFact)('stale')], [], 0))->toThrow(HttpException::class);
    ($this->readFacts)()->assertOk()->assertJsonPath('assessment.generation', 1)->assertJsonCount(1, 'items');
    $this->assertDatabaseCount('nhl_research_fact_revisions', 1);
});

it('rejects impossible future generation even for an identical replay', function (): void {
    ($this->publish)();
    expect(fn () => ($this->publish)(null, [], 100))->toThrow(HttpException::class);
});

it('keeps independent games and detectors isolated', function (): void {
    ($this->publish)();
    ($this->publish)(null, [], 0, 'another_detector');
    ($this->makeGame)(2026020901);
    ($this->publish)(null, [], 0, 'shot_volume', 2026020901);
    ($this->publish)([]);
    ($this->readFacts)()->assertOk()->assertJsonCount(0, 'items');
    ($this->readFacts)(['producer' => 'another_detector'])->assertOk()->assertJsonCount(1, 'items');
    ($this->readFacts)(['nhl_game_id' => 2026020901])->assertOk()->assertJsonCount(1, 'items');
});

it('rejects a logical fact key whose subject or kind changes', function (): void {
    ($this->publish)();
    expect(fn () => ($this->publish)([array_replace($this->fact, ['kind' => 'other_kind'])]))
        ->toThrow(ValidationException::class);
    ($this->readFacts)()->assertOk()->assertJsonPath('items.0.kind', 'shot_volume');
});

it('rolls back an entire publication when a later fact violates identity', function (): void {
    ($this->publish)();
    expect(fn () => ($this->publish)([($this->anotherFact)('a-new'), array_replace($this->fact, ['kind' => 'invalid'])]))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('nhl_research_facts', 1);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 1);
});

it('rejects evidence cutoffs older than the last accepted evidence', function (): void {
    ($this->publish)();
    expect(fn () => ($this->publish)(null, ['data_cutoff_at' => '2026-12-09T10:00:00Z']))
        ->toThrow(ValidationException::class);
});

it('requires known canonical player and team subjects', function (string $type): void {
    $fact = array_replace($this->fact, ['subject_type' => $type, 'nhl_subject_id' => 999]);
    expect(fn () => ($this->publish)([$fact]))->toThrow(ValidationException::class);
})->with(['player', 'team']);

it('accepts canonical team and matching game facts', function (): void {
    $team = array_replace($this->fact, ['fact_key' => 'team:1', 'subject_type' => 'team', 'nhl_subject_id' => 1]);
    $game = array_replace($this->fact, ['fact_key' => 'game', 'subject_type' => 'game', 'nhl_subject_id' => $this->gameId]);
    ($this->publish)([$team, $game]);
    ($this->readFacts)()->assertOk()->assertJsonCount(2, 'items');
});

it('does not allow game facts to name another game', function (): void {
    expect(fn () => ($this->publish)([array_replace($this->fact, ['subject_type' => 'game', 'nhl_subject_id' => 999])]))
        ->toThrow(ValidationException::class);
});

it('rejects failed evaluations with facts or without an error code', function (): void {
    expect(fn () => ($this->publish)(null, ['status' => 'failed', 'error_code' => 'missing_source']))->toThrow(ValidationException::class);
    expect(fn () => ($this->publish)([], ['status' => 'failed']))->toThrow(ValidationException::class);
});

it('rejects unsafe errors excessive evidence and nonfinite values', function (): void {
    expect(fn () => ($this->publish)([], ['status' => 'failed', 'error_code' => 'https://private/token']))->toThrow(ValidationException::class);
    expect(fn () => ($this->publish)([array_replace($this->fact, ['data' => ['huge' => str_repeat('a', 17000)]])]))->toThrow(ValidationException::class);
    expect(fn () => ($this->publish)([array_replace($this->fact, ['data' => ['invalid' => INF]])]))->toThrow(ValidationException::class);
});

it('bounds the publication batch and rejects duplicate keys', function (): void {
    expect(fn () => ($this->publish)(array_fill(0, 501, $this->fact)))->toThrow(ValidationException::class);
    expect(fn () => ($this->publish)([$this->fact, $this->fact]))->toThrow(ValidationException::class);
    $large = array_map(fn ($id): array => array_replace($this->fact,
        ['fact_key' => 'large-'.$id, 'data' => ['text' => str_repeat('a', 12000)]]), range(1, 100));
    expect(fn () => ($this->publish)($large))->toThrow(ValidationException::class);
    ($this->publish)([($this->anotherFact)('a'), ($this->anotherFact)('b')]);
    $additional = array_map(fn ($id): array => ($this->anotherFact)('many-'.$id), range(1, 499));
    expect(fn () => ($this->publish)($additional, ['status' => 'partial']))->toThrow(ValidationException::class);
    $this->assertDatabaseCount('nhl_research_facts', 2);
});

it('requires complete evidence and a reason for explicit withdrawal', function (): void {
    ($this->publish)();
    $withdrawn = array_replace($this->fact, ['state' => 'withdrawn']);
    expect(fn () => ($this->publish)([$withdrawn]))->toThrow(ValidationException::class);
    expect(fn () => ($this->publish)([array_replace($withdrawn, ['reason' => 'invalidated'])], ['status' => 'partial']))
        ->toThrow(ValidationException::class);
});

it('does not invent withdrawal events for unpublished facts', function (): void {
    expect(fn () => ($this->publish)([array_replace($this->fact, ['state' => 'withdrawn', 'reason' => 'invalidated'])]))
        ->toThrow(ValidationException::class);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 0);
});

it('holds snapshot membership at its watermark during concurrent later publications', function (): void {
    ($this->publish)([($this->anotherFact)('a'), ($this->anotherFact)('b')]);
    $first = ($this->readFacts)(['limit' => 1])->assertOk();
    ($this->publish)([($this->anotherFact)('a', 5.0)]);
    $last = ($this->readFacts)(['limit' => 1, 'cursor' => $first->json('next_cursor')])->assertOk();
    $last->assertJsonPath('through_sequence', 2)->assertJsonPath('items.0.data.recent', 4)
        ->assertJsonPath('items.0.state', 'confirmed')->assertJsonPath('has_more', false);
    ($this->readFacts)(['cursor' => $last->json('changes_cursor')], true)->assertOk()->assertJsonCount(2, 'items');
});

it('holds a changes page through its original watermark then resumes new changes', function (): void {
    ($this->publish)([($this->anotherFact)('a'), ($this->anotherFact)('b')]);
    $first = ($this->readFacts)(['limit' => 1], true)->assertOk();
    ($this->publish)([($this->anotherFact)('a', 5.0), ($this->anotherFact)('b', 5.0)]);
    $last = ($this->readFacts)(['limit' => 1, 'cursor' => $first->json('next_cursor')], true)->assertOk();
    $last->assertJsonPath('through_sequence', 2)->assertJsonPath('items.0.change_sequence', 2)->assertJsonPath('has_more', false);
    ($this->readFacts)(['cursor' => $last->json('next_cursor')], true)->assertOk()->assertJsonCount(2, 'items');
});

it('keeps an unchanged poll distinguishable from a failed evaluation', function (): void {
    ($this->publish)();
    $cursor = ($this->readFacts)([], true)->json('next_cursor');
    ($this->readFacts)(['cursor' => $cursor], true)->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('assessment.status', 'complete');
    ($this->publish)([], ['status' => 'failed', 'error_code' => 'unavailable']);
    ($this->readFacts)(['cursor' => $cursor], true)->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('assessment.status', 'failed');
});

it('rejects cursors reused for another producer game or endpoint mode', function (): void {
    ($this->publish)([($this->anotherFact)('a'), ($this->anotherFact)('b')]);
    $page = ($this->readFacts)(['limit' => 1])->assertOk();
    $cursor = $page->json('next_cursor');
    ($this->readFacts)(['producer' => 'another', 'cursor' => $cursor])->assertUnprocessable();
    ($this->makeGame)(2026020901);
    ($this->readFacts)(['nhl_game_id' => 2026020901, 'cursor' => $cursor])->assertUnprocessable();
    ($this->readFacts)(['cursor' => $cursor], true)->assertUnprocessable();
});

it('rejects malformed and future cursors instead of silently resetting them', function (): void {
    ($this->readFacts)(['cursor' => 'broken'])->assertUnprocessable();
    $token = 'rf1.'.rtrim(strtr(base64_encode(json_encode([$this->gameId, 'shot_volume', 'changes', 100, 0])), '+/', '-_'), '=');
    ($this->readFacts)(['cursor' => $token], true)->assertUnprocessable();
});

it('does not create scopes revisions jobs or provider requests on reads', function (): void {
    ($this->readFacts)()->assertOk();
    ($this->readFacts)([], true)->assertOk();
    $this->assertDatabaseCount('nhl_research_fact_scopes', 0);
    $this->assertDatabaseCount('nhl_research_facts', 0);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 0);
    Bus::assertNothingDispatched();
    Http::assertNothingSent();
});

it('offers no partner HTTP publication endpoint', function (): void {
    $this->withToken($this->token)->postJson('/api/nhl-research-facts', [])->assertStatus(405);
    $this->assertDatabaseCount('nhl_research_fact_scopes', 0);
});

it('reports unavailable storage rather than falsely claiming an empty assessment', function (): void {
    $mock = Mockery::mock(NhlResearchFacts::class)->makePartial();
    $mock->shouldReceive('available')->andReturnFalse();
    app()->instance(NhlResearchFacts::class, $mock);
    ($this->readFacts)()->assertStatus(503);
});

it('preserves measured zero and null evidence without substituting either', function (): void {
    ($this->publish)([array_replace($this->fact, ['data' => ['value' => 0, 'baseline' => null]])]);
    ($this->readFacts)()->assertOk()->assertJsonPath('items.0.data.value', 0)->assertJsonPath('items.0.data.baseline', null);
});

it('accepts an explicit evidenced withdrawal of a previously published fact', function (): void {
    ($this->publish)();
    ($this->publish)([array_replace($this->fact, ['state' => 'withdrawn', 'reason' => 'confirmed_scratch'])]);
    ($this->readFacts)([], true)->assertOk()->assertJsonPath('items.1.change_type', 'withdrawn')
        ->assertJsonPath('items.1.reason', 'confirmed_scratch');
});

it('validates fact states independently of change types', function (): void {
    expect(fn () => ($this->publish)([array_replace($this->fact, ['state' => 'corrected'])]))
        ->toThrow(ValidationException::class);
});

it('resumes a checkpoint captured before the first producer publication', function (): void {
    $cursor = ($this->readFacts)([], true)->assertOk()->json('next_cursor');
    ($this->publish)();
    ($this->readFacts)(['cursor' => $cursor], true)->assertOk()->assertJsonCount(1, 'items')
        ->assertJsonPath('items.0.change_sequence', 1);
});

it('does not permit assessment metadata to override the explicit scope arguments', function (): void {
    ($this->publish)(null, ['nhl_game_id' => 999, 'producer' => 'other', 'expected_generation' => 100]);
    ($this->readFacts)()->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('producer', 'shot_volume');
    $this->assertDatabaseCount('nhl_research_fact_scopes', 1);
});

it('does not expose internal database keys or replay hashes', function (): void {
    ($this->publish)();
    $response = ($this->readFacts)()->assertOk();
    expect($response->getContent())->not->toContain('assessment_hash')->not->toContain('content_hash')
        ->not->toContain('fact_record_id')->not->toContain('fact_key');
});

it('does not mistake internal database IDs for canonical NHL subject IDs', function (): void {
    $playerId = (int) DB::table('players')->where('nhl_id', 8470001)->value('id');
    expect(fn () => ($this->publish)([array_replace($this->fact, ['nhl_subject_id' => $playerId])]))
        ->toThrow(ValidationException::class);
    $teamId = DB::table('nhl_teams')->insertGetId(['nhl_id' => 17, 'abbrev' => 'DET', 'created_at' => now(), 'updated_at' => now()]);
    expect(fn () => ($this->publish)([array_replace($this->fact, ['subject_type' => 'team', 'nhl_subject_id' => $teamId])]))
        ->toThrow(ValidationException::class);
});

it('allows proven partial updates while retaining other omitted facts', function (): void {
    ($this->publish)([($this->anotherFact)('a'), ($this->anotherFact)('b')]);
    ($this->publish)([($this->anotherFact)('a', 5.0)], ['status' => 'partial', 'error_code' => 'missing_source']);
    ($this->readFacts)()->assertOk()->assertJsonCount(2, 'items')
        ->assertJsonPath('items.0.data.recent', 5)->assertJsonPath('items.1.data.recent', 4);
    $this->assertDatabaseCount('nhl_research_fact_revisions', 3);
});
