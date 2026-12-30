# NHL Props history · D1 SOG and D4 saved projection review

Date: 2026-12-29. Shared features PROP-001, PROP-002, PROP-006 and PROP-009;
D0 blueprint, first D1 vertical and D4 existing-SOG projection attachment.
Human approval: implement and push each scoped step. D1 base code identity:
`628e47b8`; D4 base: `701046ce`. This record describes authored coverage, not test
execution, deployment or human acceptance. Gner8 was not modified.

## Files changed or created

- `app/Http/Controllers/Api/NhlPropHistoryController.php`
- `app/Services/NhlPropHistory.php`
- `routes/api.php`
- `tests/Feature/NhlPropHistoryApiTest.php`
- `docs/architecture/stats/NhlPropsResearch.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/planning/diq-props.md`
- `docs/testing/nhl-prop-history-review.md`

The blueprint adoption and API-guide planning link were previously authored and
are included with this scoped change. Pre-existing dirty files are excluded.

## Minimum coverage matrix

Coverage means a deterministic regression case was authored. None is reported
passing without execution.

| Category | Authored coverage | Cases/evidence |
| --- | --- | --- |
| A · Request validation | COVERED | Required identifiers, unknown game, competition, market/scope, malformed lines, duplicate selection IDs, batch/window limits and timestamp timezone/future rejection. |
| B · Normalization/defaults | COVERED | Default and selected windows, ascending window order, oldest-first game display, normalized terms and conservative cutoff dates. |
| C · Database/source contract | COVERED | Official import correction persisted and read through HTTP; historical team identity, summary-only missing boxscore, deduplication across source tables, source confirmation/freshness. |
| D · API data contract | COVERED | Hit/miss/push, zero results, null denominators, unavailable slots, DNP skipping, sample shortfall, streaks beyond L20 and unknown history boundary. |
| E · HTTP reads | COVERED | All behavior exercised through the authenticated endpoint; corrected import checked through DB assertions followed by HTTP read. |
| F · Asynchronous behavior | COVERED | Repeated reads assert no provider calls, jobs or prediction revisions; absent source confirmation does not start a checker. |
| G · Frontend | NOT APPLICABLE | No frontend component changed. |

The D4 increment changes only the existing history service, its test file and
the listed canonical/project/API/review documentation. It adds no route, schema
or separate forecast engine.

| D4 category | Authored coverage | Cases/evidence |
| --- | --- | --- |
| B/C · Saved membership | COVERED | One latest successful eligible revision, cutoff/future/post-start exclusion, unknown-start boundary, same-game and NHL identity, no cross-revision player fallback. |
| D/E · Additive response | COVERED | Saved mean including zero, regulation/OT mismatch, unavailable probability, frozen model/time/lineup/context, home player, missing context, unknown algorithm and malformed optional evidence. |
| C/F · Isolation | COVERED | Immutable stored payload after repeated reads, no jobs/HTTP, private evidence omitted, missing forecast preserves verified history. |

## Numbered requirements

1. SATISFIED in authored code/coverage: preserve existing partner authentication,
   routes and game-prediction behavior; use an additive endpoint.
2. SATISFIED in authored code/coverage: first vertical is regular-season skater
   SOG with complete explicit scope; reject other terms instead of substitution.
3. SATISFIED in authored code/coverage: L5/L10/L20 appearance evidence, exact-line
   grading, hit-rate denominator and source-backed zeros.
4. SATISFIED in authored code/coverage: confirmed DNP skipped; missing/unknown
   evidence retained as unavailable and excluded from graded denominators.
5. SATISFIED in authored code/coverage: full confirmed streak beyond L20; pushes
   and ungraded appearances end confirmation; storage boundaries are lower bounds.
6. SATISFIED in authored code/coverage: target/cutoff-day, future, live and
   non-regular-season outcomes are excluded; historical membership is retained.
7. SATISFIED in authored code/coverage: current stored-fact policy is explicit;
   the endpoint does not claim archival knowledge or individual probabilities.
8. SATISFIED in authored code/coverage: no new schema, imports, model runs, jobs
   or domain writes on history reads. Existing token-use telemetry remains.
9. SATISFIED in authored code/coverage: immutable exact selection terms and
   partial batch success with current source timestamps and reason values.
10. SATISFIED in code review: shared appearance query caps at 10,000 + one
    lookahead and reads each represented season assessment once. Truncation is
    reported conservatively for the batch; it is not a full-career certificate.
11. UNSATISFIED: execution verification. Tests/builds require separate explicit
    authorization under AGENTS.md and were not run. Performance/production
    behavior and consumer integration are not verified by source inspection.
12. SATISFIED in authored code/coverage: saved projections are additive and use
    only the selected revision's exact NHL player identity, saved value and
    audited regulation scope. No distribution or full-game estimate is inferred.
13. SATISFIED in authored code/coverage: one cutoff-eligible successful revision
    is selected per batch. Failed/newer attempts do not replace it, and missing
    players do not borrow values from another revision.
14. SATISFIED in authored code/coverage: frozen lineup membership/game identity
    must agree; absent older assignments use explicit projection-roster provenance.
    Missing or mismatched historical context remains unknown.
15. SATISFIED in authored code/coverage: public metadata is whitelisted, current
    rosters are not applied, and private configuration/confidence/buckets stay out.

## Endpoint × verb × authorization/scope

| Endpoint / verb | Cell | Exact test name |
| --- | --- | --- |
| `/api/nhl-prop-history` GET | Guest denied | `requires a partner bearer token` |
| Same | Invalid token denied | `rejects an invalid partner token` |
| Same | Revoked token denied | `rejects revoked partner credentials` |
| Same | Authenticated without permission denied | `denies clients that only have reference scope` |
| Same | Statistics scope allowed | `allows statistics clients without a user or community membership` |
| Same | Organization scope | NOT APPLICABLE: global NHL sports evidence, no organization-owned data or request identity. |
| Same | User ownership/member scope | NOT APPLICABLE: partner-scoped global sports read, no personal selections or wager data. |

## Frontend component checklist

Not applicable: no JavaScript, Vue, Blade or browser-state changes.

## Per-file test count

| File | Literal `it(...)` declarations | Minimum |
| --- | ---: | --- |
| `tests/Feature/NhlPropHistoryApiTest.php` | 72 (43 D1 + 29 D4) | 20 |

Datasets expand several cases but are not used to inflate this declaration count.
Fixtures use a frozen clock, fake HTTP, fake jobs and a controlled prepared
source-check cache. No global helper functions are declared. Existing importer
side effects are isolated through the narrow goalie/right-rail collaborators.

## Actual checks and handoff

Source and documentation inspection only, plus Git whitespace/diff checks when
recorded in the handoff. No PHPUnit/Pest, CI, formatter, production build,
migration, importer, scheduler or worker command was executed. The canonical
import action exists inside an unexecuted regression test with fake HTTP; it
was not invoked operationally.

Suggested human-run focused regression command:

```sh
php artisan test tests/Feature/NhlPropHistoryApiTest.php tests/Feature/NhlSeasonStatsApiTest.php tests/Feature/NhlGamePredictionsMarketProbabilityApiTest.php
```

No migration is required. Deployment, Gner8 contract acceptance, additional
statistics, probability models, prepared discovery feeds and source-health
storage redesign are outside this first vertical.

INCOMPLETE: execution verification and human acceptance remain outstanding.
