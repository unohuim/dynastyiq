# Pregame repair progress and resumable health review

Historical review of the initial implementation. The later source/fact versus
pregame UI split is documented in `pregame-repair-stage-clarity-review.md`; its
current requirements supersede the pending-context/open-list assertions below.

## Files changed

Services: `app/Services/NhlPregameDependencies.php`,
`app/Services/NhlPregameLeagueResults.php`, `app/Services/NhlPregameSourceRepairs.php`,
`app/Services/NhlPregameWorkstreams.php`, `app/Services/NhlSatPregameWorkspace.php`.
UI: `resources/js/admin/pregame-findings.js`,
`resources/js/components/TierThreePregameHygiene.vue`,
`resources/js/pages/Admin/SatModels/Index.vue`.

Canonical documentation: `docs/architecture/admin/NhlSatWorkspace.yaml`,
`docs/architecture/imports/NhlTierTwoFactHealth.yaml`,
`docs/architecture/stats/NhlPregameDependencies.yaml`,
`docs/architecture/stats/NhlPregameHygiene.yaml`,
`docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`, `docs/ENUMS.md`,
`docs/UI_DESIGN.md`; derived `docs/ARCHITECTURE_INVENTORY.md`.
Test files are listed with declaration counts below. This file records authored
coverage, not a claim that tests passed.

## Minimum coverage matrix

COVERED means authored assertions, not executed verification.

| Requirement | Coverage | Representative regression |
| --- | --- | --- |
| Source checks and context completion remain distinct | COVERED | `returns source verification and pregame completion as independent repair states` |
| Last source mutation fences context completion | COVERED | `does not call old context complete after a newer source correction` |
| Persist progress after a reference page | COVERED | `advances isolated recovery reference checkpoints without shifting the original date cursor` |
| Exact waiting date is visible | COVERED | `identifies an unfinished date prerequisite in repair activity without claiming an executing worker` |
| Prioritize prerequisites for recovered references | COVERED | `prioritizes the pending date needed by repaired references over ordinary earlier dates` |
| Bound uncached health work | COVERED | `audits only one uncached game per delivery and publishes no partial percentage` |
| Reuse unchanged game observations | COVERED | `reuses unchanged per-game observations during a later health refresh` |
| Targeted invalidation preserves unrelated checks | COVERED | `rechecks a repaired game without losing an unrelated completed observation` |
| Added games preserve completed prefix | COVERED | `preserves checked games when a new game enters the historical population` |
| Concurrent or failed audits retain published evidence | COVERED | `retains published health when a source changes during the audit page`; `preserves unrelated observation caches after a failed audit delivery` |
| Routine timestamps do not invalidate identical proof | COVERED | `does not invalidate identical passing proof merely because a routine check has a newer timestamp` |
| Completed repairs enter collapsed history | COVERED | `moves completed source and pregame repairs into collapsed history` |
| Pending context stays visible through quiet polling | COVERED | `keeps source-passed repairs visible until context and comparisons finish` |
| Progress remains distinct from executing workers | COVERED | `retains persisted reference progress between executions without inventing an active worker` |
| Telemetry failure retains progress | COVERED | `preserves the last reference checkpoint when repair worker telemetry becomes unavailable` |
| Missing context does not fabricate work | COVERED | `retains a source-only repair with no associated context as explicitly absent pregame metadata` |

## Requirements checklist

1. Existing compact Vue repair surfaces and shared shell retained — SATISFIED by scoped diff.
2. Source success alone never implies associated context completion — SATISFIED by authored regressions.
3. Completed history is collapsed but inspectable — SATISFIED by component assertions.
4. Phase progress and exact waiting prerequisites remain visible between deliveries — SATISFIED by service/component assertions.
5. Health resumes and retains unrelated observations — SATISFIED by feature assertions.
6. Source ownership, cutoffs, worker allocations and commit fences retained — SATISFIED by scoped implementation and existing/new regressions.
7. No prediction formula, schema, dependency or production data change — SATISFIED by diff review. No migration required.
8. Execution policy — SATISFIED: no tests, builds, CI, lint, migrations or production operations run. Human execution remains required.

## Endpoint × verb authorization and scope

No new routes, verbs or permissions. NHL facts are global administrative data;
organization/owner tenancy is not applicable. Existing super-admin checks remain.

| Endpoint | Guest test | Ordinary-member test | Allowed/read and scope test |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts/game-repairs` | `requires authentication to read game repairs` | `denies ordinary users access to the repair list` | `returns source verification and pregame completion as independent repair states`; `does not call old context complete after a newer source correction` |
| POST `/admin/nhl-game-imports/facts/auto-repair` | `requires authentication for automatic repair` | `denies ordinary members automatic repair` | `returns source verification and pregame completion as independent repair states`: request → persisted repair → verification → HTTP read |
| GET `/admin/nhl-sat-models/pregame/activity` | Parameterized `blocks guests from every workspace endpoint` | Parameterized `blocks ordinary members from every workspace endpoint` | `exposes scoped repair task evidence through the read only activity endpoint after a repair action`; `does not mix another runs game evidence into the repair worker payload` |
| GET `/admin/nhl-sat-models/pregame/health` | Parameterized `blocks guests from every workspace endpoint` | Parameterized `blocks ordinary members from every workspace endpoint` | `rechecks a repaired game without losing an unrelated completed observation`; `never queues a health audit for the production model` retains the pilot boundary |

## Frontend component checklist

- COVERED: updating → complete/history transition and rendered phase counts.
- COVERED: default collapsed history, retained disclosure during refresh.
- COVERED: actual zero executing versus unavailable telemetry and saved progress.
- COVERED: exact waiting date/task, history/finalization/empty-population formatter.
- COVERED: blocked context stays actionable after source pass.
- COVERED: existing navigation does not enqueue work; confirmation and scoped matching retained.
- Existing deterministic fake time, fake HTTP and fake bus remain; no provider calls or real workers.
- Existing fixed-height scrolling repair panel retained; new disclosure uses reduced-motion classes.

## Per-file test declaration counts

Counts are declarations; datasets expand at runtime.

| File | Direct `it(...)` | `it.each(...)` |
| --- | ---: | ---: |
| `tests/Feature/NhlSatWorkspaceTest.php` | 161 | 0 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 168 | 0 |
| `tests/Feature/NhlPregameGameRepairsTest.php` | 59 | 0 |
| `tests/Feature/NhlPregameDependenciesTest.php` | 50 | 0 |
| `resources/js/admin/pregame-findings.test.js` | 44 | 0 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 70 | 1 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 213 | 0 |

Every modified test file exceeds the required 20 direct declarations.

## Checks actually performed

Static source/diff inspection and `git diff --check` only. Tests were authored,
not run. No browser build, timing benchmark or production mutation performed.

Human commands (not executed by Codex):

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlPregameGameRepairsTest.php tests/Feature/NhlPregameDependenciesTest.php
npm test -- --run resources/js/admin/pregame-findings.test.js resources/js/components/TierThreePregameHygiene.test.js resources/js/pages/Admin/SatModels/Index.test.js
```
