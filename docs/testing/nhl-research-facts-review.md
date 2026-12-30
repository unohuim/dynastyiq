# NHL research fact registry review · PROP-010

Date: 2026-12-29. Base commit `ae35e7c7`. Human approval covers the proposed
registry, internal publisher, two partner reads, migration authoring and push.
No production operations, test execution, detector activation or Gner8 edits are
included. This is authored coverage, not passing-test or deployment evidence.

## Files changed or created

- `database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php`
- `app/Services/NhlResearchFacts.php`
- `app/Http/Controllers/Api/NhlResearchFactsController.php`
- `routes/api.php`
- `tests/Feature/NhlResearchFactsApiTest.php`
- `docs/architecture/stats/NhlResearchFacts.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/DB_SCHEMA.md` (new registry section only; prior unrelated edit excluded)
- `docs/ENUMS.md`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/planning/diq-props.md`
- `docs/testing/nhl-research-facts-review.md`

## Minimum coverage matrix

| Category | Authored coverage | Evidence |
| --- | --- | --- |
| A · Validation | COVERED | Unknown game, invalid producer/limit/cursor, wrong scope/mode/future cursor, stale/future generation, malformed/oversized facts, canonical subjects, failed/partial withdrawal restrictions. |
| B · Normalization | COVERED | Canonical object ordering, stable logical IDs, zero/null evidence, bounded default page contract and safe error codes. |
| C · Persistence | COVERED | Publisher action to DB assertions to HTTP reads; immutable revision history, replay, corrected/restored states, rollback after a later identity error, known NHL identities and generation fencing. |
| D · API contract | COVERED | Unassessed versus complete empty, partial/failed provenance, snapshot versus change stream, tombstones, internal fields omitted. |
| E · Read behavior | COVERED | Snapshot and feed pages interleaved with later publication, complete-snapshot checkpoint, replay from zero and unchanged/failed-poll distinction. |
| F · Async/side effects | COVERED | GET creates no scopes/facts/revisions and sends no jobs or provider calls; no partner write endpoint. No detector or webhook integration is introduced. |
| G · Frontend | NOT APPLICABLE | No frontend changes. |

## Numbered requirements

1. SATISFIED in authored code/coverage: stable IDs and immutable per-fact
   revisions under a game/producer scope independent of models and user accounts.
2. SATISFIED in authored code/coverage: only complete evidence withdraws
   omissions; partial/failed assessments preserve existing facts. Restore under
   the same ID, retaining all original transitions.
3. SATISFIED in authored code/coverage: generation-fenced publication with
   identical replay protection and no backwards evidence cutoffs. Computation
   stays outside the scope lock; atomic rollback prevents half-publication.
4. SATISFIED in authored code/coverage: scoped commit sequence, fixed-watermark
   snapshots/change pages and scope/mode-bound checkpoints avoid pagination loss
   during later publication. No global publication lock is introduced.
5. SATISFIED in authored code/coverage: distinguish no assessment, evaluated empty,
   partial results, failed refresh and unchanged successful poll. Preserve last
   usable evidence provenance independently of latest failure time.
6. SATISFIED in authored code/coverage: global sports read authorization under
   existing statistics scope; no HTTP publication, account data or notification fanout.
7. SATISFIED in authored code/coverage: migration/storage absence is explicit;
   existing predictions/webhooks and history APIs are unchanged.
8. UNSATISFIED: actual tests/builds and multi-connection PostgreSQL lock behavior
   were not executed. Interleaving/fence tests describe deterministic scenarios;
   they are not a claim of a measured production concurrency/performance result.
9. SATISFIED in docs: producer activation, source-specific fact semantics,
   cross-game milestones, retention and webhook delivery remain separate work.

## Endpoint × verb × authorization/scope

Both GET surfaces are covered by the indicated two-endpoint datasets.

| Endpoints | Cell | Exact test name |
| --- | --- | --- |
| `/api/nhl-research-facts` GET and `/changes` GET | Guest denied | `requires a bearer token on both fact reads` |
| Same | Invalid client denied | `denies invalid partner tokens on both fact reads` |
| Same | Revoked client denied | `denies revoked clients on both fact reads` |
| Same | Without statistics permission denied | `denies reference only clients on both fact reads` |
| Same | With statistics permission allowed | `allows scoped partners to read global facts without community ownership` |
| Same | Organization/owner boundary | NOT APPLICABLE: global NHL facts, no tenant/user-owned state accepted. |
| `/api/nhl-research-facts` POST | No writer exposed | `offers no partner HTTP publication endpoint` |

The trusted internal publisher is not reachable through a new bot, admin or
partner action. It is exercised directly as the test's write action, with DB
assertions followed by partner HTTP reads. No test-only writer route is added.

## Frontend checklist

Not applicable; no Vue, JavaScript, Blade or browser state was changed.

## Per-file test count

| File | Literal `it(...)` declarations | Minimum |
| --- | ---: | ---: |
| `tests/Feature/NhlResearchFactsApiTest.php` | 48 | 20 |

Datasets do not inflate the declaration count. Tests freeze the clock, prevent
stray HTTP, fake jobs, derive deterministic identities and use no global helpers
or randomness. No CI/tests/builds were run under this approval.

## Actual checks and human commands

Source/documentation review and Git whitespace/diff checks only. No migrations,
imports, jobs, scheduler, bot, test suite or production commands were executed.

**Migration required:**
`2026_12_29_000001_create_nhl_research_fact_tables.php`.
After deployment, the human must run this before using the new registry APIs:

```sh
php artisan migrate --path=database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php
```

Suggested separately authorized local regression command:

```sh
php artisan test tests/Feature/NhlResearchFactsApiTest.php tests/Feature/NhlPropHistoryApiTest.php
```

INCOMPLETE: execution verification, actual concurrent PostgreSQL validation and
human acceptance remain outstanding. No producer data or detector delivery is
claimed by this foundation alone.
