# Pregame saved-data completeness

## Changed files

- app/Services/NhlPregameContextBuilder.php
- app/Services/NhlSatPregameWorkspace.php
- app/Http/Controllers/Admin/NhlSatWorkspaceController.php
- resources/js/pages/Admin/SatModels/Index.vue
- tests/Feature/NhlSatWorkspaceTest.php
- resources/js/pages/Admin/SatModels/Index.test.js
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/architecture/stats/NhlPregameContextEvidence.yaml
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/pregame-data-completeness-review.md

## Minimum coverage matrix

COVERED means authored coverage and source review; tests were not executed.

| Category | Status | Evidence |
| --- | --- | --- |
| A — request / authorization | COVERED | Existing guest/member endpoint datasets; stale, unknown and mixed completeness scopes rejected; active-source admission preserved. |
| B — normalization / defaults | COVERED | Required builder dimensions, unknown key substitution, missing windows/strengths, empty history, short samples, zero exposure, positive-exposure null rates and known-history travel gaps. |
| C — persistence | COVERED | Required normalized row fixture assertions; exact game_ids/only_missing/model/season/Train run options; compatible supplemental rows satisfy coverage without rewriting parents. |
| D — response | COVERED | Complete/partial/missing denominator partition; coverage percentage independent of legacy audit flags; source/cutoff separation retained. |
| E — HTTP read | COVERED | Requested Build -> context/metric DB assertions -> HTTP health completeness; targeted repair -> durable run assertions -> HTTP retained health. Existing cold GET/no-dispatch tests retained. |
| F — async | COVERED | Accepted targeted rebuild asserts Prepare job; invalid scopes assert none; paged audit tests updated to ten games and retain no partial publication. |
| G — frontend | COVERED | Actual data coverage, unknown state, status-filtered gap samples, explicit confirmation, stale assessment reset, active-run disablement and quiet retention. |

## Requirements checklist

1. SATISFIED — headline uses saved-data completeness, with complete/eligible games and partial/missing counts; legacy verified counts cannot supply this percentage.
2. SATISFIED — expected positive-TOI participants include both teams' goalies; extra unused anticipated rows do not reduce completed-game coverage. Required metric dimensions come from the builder's own normalization and empty-window formulas, not a manually guessed skater metric set.
3. SATISFIED — require every metric row across the builder's windows/strengths; an unrelated key cannot satisfy a missing required key.
4. SATISFIED — allow legitimate no-history and zero-denominator nulls, and short appearance windows. Recorded source-history gaps and null calculable values remain partial data.
5. SATISFIED — completeness statuses partition all eligible completed games; incomplete dates count once. Latest context date remains unchanged. Independent audit evidence remains available.
6. SATISFIED — incomplete controls open bounded matching samples and identify missing metric dimensions and source. Rebuild confirmation names the game/source and preserves active-source admission.
7. SATISFIED — targeted rebuild validates cached assessment/source/game scope, selects exactly that completed game, retains source Train and uses existing queues/fences. Missing raw-source imports are explicitly a prerequisite.
8. SATISFIED — no new tables, schema migration, prediction formula changes, dependencies, production operations or read-triggered rebuilds.

## Endpoint × verb authorization / scope checklist

The existing authenticated, verified super-admin route group is unchanged.
Global NHL facts are not organization-owned; no organization scope is introduced.

| Endpoint × verb | Guest | Ordinary member | Authorized / scope |
| --- | --- | --- | --- |
| GET /admin/nhl-sat-models | blocks guests from every workspace endpoint | blocks ordinary members from every workspace endpoint | existing Vue shell response test |
| GET /admin/nhl-sat-models/pregame/health | same guest dataset | same member dataset | measures saved data after a requested build without requiring legacy audit flags; partitions games into complete partial and missing without dropping any denominator |
| GET /admin/nhl-sat-models/pregame/activity | same guest dataset | same member dataset | existing independent activity/no metric-read tests retained |
| GET /admin/nhl-sat-models/pregame/inspect | same guest dataset | same member dataset | existing input validation, source precedence, cutoff and bounded read tests retained |
| POST /admin/nhl-sat-models/pregame/health/refresh | same guest dataset | same member dataset | existing explicit refresh, coalescing and missing/ambiguous source tests retained |
| POST /admin/nhl-sat-models/pregame/repair | same guest dataset | same member dataset | queues only the displayed incomplete game after explicit scoped repair and keeps other games untouched; rejects unknown stale or mixed completeness repair scope; keeps a confirmed supplemental game rebuild in that sources prediction season and Train definition; preserves active source admission and never cancels a run to perform a completeness repair |

No route or permission changes. Other existing worker/goal/replace operations keep
separate scope and tests. The new repair body cannot choose arbitrary models,
unknown games, complete games absent from findings, future games or another scope.

## Frontend component checklist

- `shows populated data coverage even when no audit checkpoint is verified`.
- `does not invent a completeness percentage from legacy verified counts`.
- `opens only partial game samples from the partial count`.
- `opens only missing game samples from the missing count`.
- `opens missing game samples from the missing days count`.
- `restores all gap samples from a filtered drawer without requesting the server`.
- `shows the specific missing metric window and strength`.
- `requires confirmation before rebuilding a single sampled game`.
- `drops single game rebuild confirmation when the saved assessment changes`.
- `does not permit a single game context rebuild while the base run is active`.
- `retains the displayed data coverage through quiet activity updates`.
- Audit verification disclosure stays collapsed initially and preserves its open state through quiet data refreshes.
- Existing fixed clocks, fake timers, HTTP mocks and unmount/request tests retained.

## Per-file counts / execution

| Modified test file | it declarations | New declarations |
| --- | ---: | ---: |
| tests/Feature/NhlSatWorkspaceTest.php | 130 | 25 |
| resources/js/pages/Admin/SatModels/Index.test.js | 153 | 17 |

Both cohesive suites exceed the 20-test minimum. Datasets add cases beyond these
counts. Full test files remain in the repository.

Actually performed: source/schema review, test declaration counts and
`git diff --check`. Not run: automated tests, CI, lint, builds, browser checks,
imports, migrations, queue workers, scheduler commands or production operations.
Runtime accuracy/performance requires human verification.

Human verification commands:

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlPregameWorkerActivityTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration required. The v4 summary key requires a new background health
assessment after deployment; existing scheduler/explicit Prepare health summary
uses projections. This assesses saved data and does not rebuild all context.
Prior audit jobs with older keys cannot publish into the new summary.

## Follow-up: separate missing and partial days

- Backend coverage: mixed dates count once in both categories; multiple same-status
  games count once per date; complete populations expose zeros. Existing HTTP
  completeness assertions cover both additive fields after worker publication.
- Frontend coverage: each day control opens its matching game samples; overlap is
  explained; old cached summaries show unknown counts; zero/unknown links disable;
  quiet health replacement updates counts without closing the maintenance drawer.
- Requirements: distinct counts, matching filters, overlap semantics and retained
  legacy aggregate are SATISFIED in authored coverage. No endpoint, permission,
  repair or worker admission changes; the existing auth/scope matrix applies.
- Two backend and four frontend declarations added in this follow-up. Current
  complete-file counts are shown above. No tests, builds or operational work run;
  source review and git diff --check only. No migration required.
- Keep the existing cache key and published health values. New fields appear after
  the normal background assessment; opening the page neither recalculates history
  nor starts a context rebuild.

## Follow-up: absolute latest context date

Latest context reuses the shared paired-team query across all game states, dates,
game types and stored source seasons. It requires both actual team identities at
one cutoff; a newer single side or mismatched cutoffs cannot advance the date.
This query runs only while publishing the worker summary. HTTP reads, completed
regular-season completeness denominators and source ownership remain unchanged.

Authored coverage maps to `publishes the absolute latest paired context date across
game states` (FUT/PRE/LIVE/CRIT/FINAL/OFF), `keeps newer one team context from
replacing the latest paired date`, `does not pair newer team contexts with different
statistical cutoffs`, and `includes supplemental upcoming context outside the base
source seasons in the latest date`. Existing upcoming-snapshot coverage also asserts
the newest date while the completed denominator stays zero. Request/write/read
coverage and unchanged endpoint authorization remain covered by the matrix above.
The component changes its explanatory copy only; existing rendering coverage remains.
Four PHP declarations added; current full-suite counts are above. Source review and
git diff --check performed; tests/builds/operations not run. No migration required.
The date refreshes through the existing background summary assessment.
