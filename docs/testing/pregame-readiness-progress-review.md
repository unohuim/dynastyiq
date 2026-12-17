# Shared unused-goalie readiness and repair calculation progress

## Files changed

- `app/Models/NhlPregameContextRunDay.php`
- `app/Services/ImportNhlShifts.php`
- `app/Services/NhlTierOneHealth.php`
- `app/Services/NhlPregameSourceRepairs.php`
- `app/Services/NhlPregameLeagueResults.php`
- `app/Services/NhlPregameWorkstreams.php`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`
- `tests/Feature/NhlTierOneHealthTest.php`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- This review.

## Minimum coverage matrix

COVERED means authored assertions; tests have not been executed.

| Contract | Coverage | Test |
| --- | --- | --- |
| Tier 1 and Tier 3 share current source-bound unused-goalie identities | COVERED | Existing source reconciliation import → persistence → assessment → HTTP inspector test, plus `uses the same verified unused goalie evidence in Tier 3 source exposure auditing` |
| Raw boxscore and one-second summary remain; no invented strength row | COVERED | Same Tier 3 source exposure test and existing original import test |
| Stale proof cannot bypass Tier 3 | COVERED | `does not let stale unused goalie evidence bypass Tier 3 missing exposure` |
| A longer summary appearance remains blocked | COVERED | `does not exempt a longer derived appearance using a one second unused goalie proof` |
| Version-one maintenance gap check recognizes valid proof and rejects changed proof | COVERED | `honors current unused goalie proof in the older maintenance source gap check` |
| Real bounded calculation produces correct finalized-group counts | COVERED | `calculates finalized group counts from the actual bounded league population` |
| Counts commit with the owning task checkpoint | COVERED | `commits date group progress alongside its bounded worker page` |
| Saved group counts are visible on the authorized activity HTTP read between workers | COVERED | `shows committed comparison group progress between date calculation workers` |
| Unknown denominators stay unknown | COVERED | Retained `retains saved date calculation progress between workers without inventing a denominator` |
| A different population cannot inherit the prior group's denominator | COVERED | `clears a previous population denominator when a date worker returns to reading history` |

## Numbered requirements

1. SATISFIED: Reuse the existing verified exception rather than fabricate goalie exposure.
2. SATISFIED: Apply it only to the retained one-second appearance; other missing players and expired evidence remain failures.
3. SATISFIED: Preserve older maintenance-run compatibility.
4. SATISFIED: Persist current-population progress in existing task fields, atomically with the bounded page.
5. SATISFIED: Serve saved progress without historical aggregation or provider calls from activity GET.
6. SATISFIED: Preserve the distinction between pending/claimed work and an executing worker.
7. SATISFIED: Use a declared transient model property, which cannot be written as an accidental database column.
8. SATISFIED: No migration, queue, worker allocation, prediction formula or partner API change.
9. SATISFIED: No tests, lint, builds, migrations, import/queue commands or production writes performed.

## Endpoint × verb authorization/scope matrix

Existing routes and authorization remain unchanged.

| Surface | Guest | Ordinary member | Super-admin | Scope |
| --- | --- | --- | --- | --- |
| Pregame activity GET | `requires authentication to read repair task and prerequisite activity` | `requires super admin permission to read repair task and prerequisite activity` | New committed-group activity test | Existing pilot model ownership retained; no new game/scope request parameter |
| Source health GET / assessment POST | `blocks guests from each source health endpoint` | `blocks ordinary members from each source health endpoint` | Existing reconciliation import → saved inspector test | Existing `rejects a source focus outside the selected season` and `rejects a same season focused source game outside the shared workspace inventory` |

Organization/owner scoping is not applicable to these global super-admin surfaces.

## Frontend component checklist

Not applicable: no frontend files changed. The existing repair card renders the updated saved `progress_label` and task counts through its existing refresh path. No DOM elements, timers or global state were added.

## Per-file test count

`it(...)` declarations before dataset expansion:

- `tests/Feature/NhlTierOneHealthTest.php`: 105.
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: 200.

## Verification

`git diff --check` passed. No test/CI, lint or build commands were run. Human-run regression command:

```sh
php artisan test tests/Feature/NhlTierOneHealthTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php
```

The existing coordinator can reconsider verified blocked games after deployment. No repair was restarted, source record changed or worker operated directly by the agent.
