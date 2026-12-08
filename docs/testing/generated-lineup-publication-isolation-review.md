# Generated lineup publication isolation

## Files changed

- `app/Services/NhlAnticipatedLineupImporter.php`
- `tests/Feature/NhlPredictionLineupReadTest.php`
- `docs/architecture/imports/NhlAnticipatedLineups.yaml`
- `docs/architecture/integrations/PublicEvidenceSources.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/generated-lineup-publication-isolation-review.md`

Shared generated publisher metadata commits before the game-specific write transaction.
The game row still protects observation creation, player slots and current-lineup
promotion. Generated slots use one insert per team. Manual and provider writes,
eligibility rules, prediction calculation, worker configuration and timeouts retain
their existing behavior. Publisher metadata can survive a declined or failed lineup
write; it is attribution, not an accepted lineup. No migration is required.

## Minimum coverage matrix

Statuses describe authored coverage, not execution results.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Shared metadata transaction ends before game observation write | COVERED | commits shared generated publisher bookkeeping before inserting game observations |
| One player batch per generated team | COVERED | inserts generated players in one statement per team |
| Canonical IDs, slots, special teams and timestamps retained | COVERED | preserves canonical identities slot assignments special teams and timestamps in generated batches |
| Failed game write rolls back observation, players and current promotion | COVERED | rolls back a failed generated game write while retaining separate publisher metadata |
| Game-state admission rechecked after metadata preparation | COVERED | rechecks puck drop after preparing the generated publisher |
| Manual authority accepted during preparation retained | COVERED | retains a manual lineup accepted between publisher preparation and game publication |
| Games sharing a publisher retain independent current observations | COVERED | keeps generated current lineups separate for games sharing the same publisher |
| Existing complete-roster validation | COVERED | rejects generated participants that fail the same complete roster validation |
| Injury eligibility | COVERED | rejects injured participants in generated rosters |
| No prediction feedback loop | COVERED | does not trigger another prediction when publishing the participants already being predicted |
| Unchanged generated lineup deduplication | COVERED | deduplicates unchanged generated rosters without changing their observation timestamp |
| Action → persisted slots → authorized HTTP read | COVERED | inserts generated players in one statement per team |

## Requirements checklist

1. SATISFIED in code: shared publisher/scope locks are released before the game write transaction in the prediction worker pathway.
2. SATISFIED in code: valid manual evidence and per-game persistence protection remain authoritative.
3. SATISFIED in code: generated normalized slots are batched without changing identity resolution or eligibility validation.
4. SATISFIED in scope: no schema, scoring, timeout, worker-count or production-data changes.
5. SATISFIED in authored coverage: deterministic Pest cases use frozen time, fake dispatch and blocked HTTP; no external services are exercised.

The transaction-order assertion uses Laravel commit events, including savepoint
commits under RefreshDatabase. It checks production transaction boundaries without
committing the test fixture transaction. These are deterministic contract tests;
they are not a multi-process PostgreSQL concurrency or load benchmark.

## Endpoint × verb authorization/scope matrix

No route or authorization policy changes. Existing coverage retained:

| Endpoint / verb | Guest | Missing scope | Authorized |
| --- | --- | --- | --- |
| GET `/api/nhl/lineups/{game}` | requires authentication on every partner lineup read shape | requires stats read scope on every partner lineup read shape | inserts generated players in one statement per team |
| GET `/api/nhl/lineups?date=…` | requires authentication on every partner lineup read shape | requires stats read scope on every partner lineup read shape | provides the same saved participants on the date schedule endpoint |
| GET `/api/nhl-anticipated-lineups?nhl_game_id=…` | requires authentication on every partner lineup read shape | requires stats read scope on every partner lineup read shape | provides the same saved participants on the anticipated lineup endpoint |
| GET `/api/nhl-game-predictions?nhl_game_id=…` | requires authentication when returning a saved forecast with current lineups | requires stats read scope when returning a saved forecast with current lineups | preserves the prediction snapshot separately from current API lineups |

Owner/organization scoping: not applicable to these NHL public-data read scopes.
Manual POST admission is unchanged; the new interleaving case uses the existing
authorized submission endpoint rather than inserting a fabricated manual observation.

## Frontend checklist

Not applicable: no frontend files changed.

## Per-file test count

`tests/Feature/NhlPredictionLineupReadTest.php`: **61** direct `it(...)` declarations,
including seven new cases. Existing dataset expansions are not counted separately.

## Checks actually performed

- Manual review of service, model, migration and calling-path contracts.
- `git diff --check`.
- Direct `it(...)` declaration count with `rg`.

No tests, lint, builds, migrations, imports, worker operations or production retries
were run. Human verification command:

```sh
php artisan test tests/Feature/NhlPredictionLineupReadTest.php
```

Deploying the code does not retry existing failed prediction attempts.
