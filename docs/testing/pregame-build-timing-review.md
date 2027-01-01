# Pregame build timing review

## Approved scope

Track individual game elapsed time, full requested build duration and effective
time/game in `/admin/nhl-sat-models?tab=pregame`. Include waits and retries, retain
history and keep historical context maintenance distinct from full daily inputs.
Existing calculation, source interpretation, queue allocation and partner
interfaces are unchanged.

## Test-authoring acknowledgment

- ACK authoritative repository documentation read first.
- ACK test-authoring scope remains within this approved change.
- ACK deterministic clocks, fake dispatch and no external calls.
- ACK Pest for PHP; strict types and PSR-12.
- ACK deterministic frontend component fixtures and controlled timers.
- ACK complete cohesive test files, with no global test state.
- ACK explicit authorization/scope coverage despite repetition.
- ACK each affected suite exceeds twenty literal tests.
- ACK endpoint and frontend contracts mapped below.
- ACK completion gates and unexecuted checks reported explicitly.

## Coverage matrix

These are authored regression cases, not claims of successful execution.

| Requirement | Authored coverage |
| --- | --- |
| Request boundary includes waiting | Workspace: includes queue and dependency waits in the full build duration; model build: starts end to end timing when a daily pregame build is requested |
| Parallel/shared work counted once | Workspace: uses whole build elapsed time rather than summing parallel game durations |
| Defined average and zero denominator | Workspace: keeps average time unavailable until a game has fully completed; labels an unfinished per game average provisional |
| Frozen completed duration | Workspace: freezes completed build durations across later observations |
| Legacy unknown timing | Workspace: does not infer full timing from legacy scalar completion; frontend: keeps legacy durations unavailable instead of inventing zero time |
| Full publication boundary | Workspace: continues full timing after the scalar run reports completed; does not finish a full build from saved scalar timestamps; does not finish a batch until every linked game has published |
| Historical requested scope | Workspace: keeps historical context timing separate from final engine inputs; does not finish historical timing before comparisons are saved |
| Retry/new request distinction | Workspace: retains the original request time when a paused build resumes; model build: starts a separately requested rebuild with its own timing boundary |
| Exact build/cutoff linkage | Workspace: binds full timing to a matching requested context cutoff; does not attach unrelated context cutoffs to unfinished full timing; ignores a late obsolete input publication after timing was rebound |
| Duplicate/reused publications | Workspace: records final publication once and retains it through duplicate notices; completes reused published inputs at the new request boundary |
| Failure/unknown handling | Workspace: preserves successful games while reporting an incomplete failed build; does not certify failed or stale prepared input publications; keeps timing unavailable before the additive timing migration is installed; model build: keeps existing pregame admission available before timing is installed |
| Bounded selection and pagination | Workspace: pages game durations in bounded sets without losing aggregate counts; clamps an out of range timing page to the last available page; validates timing selection and pagination parameters |
| Read-only inspection | Workspace: does not dispatch preparation while reading timing history; keeps recorded timing reads free of database mutations |
| Live UI and stale responses | Frontend: updates timing values from live activity without page navigation; ignores an old activity response after selecting a different timed build |
| Accessible disclosure | Frontend: expands game timing details with an accessible disclosure |

## Requirements checklist

1. SATISFIED in authored implementation: persist independent full timing on existing run/game records.
2. SATISFIED in authored implementation: bind final timing to its admitted published input identity.
3. SATISFIED in authored implementation: whole-build elapsed/finished-game denominator, not summed concurrent durations.
4. SATISFIED in authored implementation: current and recent builds visible through the existing shared-source activity read.
5. SATISFIED in authored implementation: quiet polling, bounded game pages, stable selection and late-response rejection.
6. SATISFIED in authored implementation: null legacy evidence and explicit context-only scope.
7. SATISFIED in authored implementation: migration and canonical documentation provided.
8. UNVERIFIED: automated test execution and rendered production UI. Current approval covers implementation/push; repository execution rules require explicit test/build instructions.
9. UNVERIFIED: production migration and observation of the next newly instrumented daily build.

## Endpoint × verb × authorization/scope

Existing route: GET `/admin/nhl-sat-models/pregame/activity`. No new route,
permission, organization ownership or partner endpoint is introduced.

| Case | Test |
| --- | --- |
| Guest denied | retains guest protection for per game timing reads |
| Authenticated ordinary user denied | retains ordinary member denial for per game timing reads |
| Administrator permitted | selects production build timings in the shared Pregame tab |
| Other source denied | rejects a timing selection outside the shared Pregame sources |
| Invalid parameters rejected | validates timing selection and pagination parameters |
| Historical/shared sources | existing admitted pilot/supplement source IDs; not tenant-owned data |

## Frontend component checklist

- DOM totals: shows full build duration completed games and effective time per game.
- Semantics: explains timing waits and the average denominator beside the numbers.
- Disclosure: expands game timing details with an accessible disclosure.
- Updates: updates timing values from live activity without page navigation.
- Legacy/missing: keeps legacy durations unavailable instead of inventing zero time.
- Historical scope: labels historical context only timing explicitly.
- Selection: selects build history using the existing read only activity endpoint.
- Pagination: pages per game timings without dispatching any repair work.
- Migration state: shows the migration prerequisite without fabricated timing data.
- Failure state: shows per game timing failures without marking the build completed.
- Late response: ignores an old activity response after selecting a different timed build.
- Network calls and clocks are mocked; no global application state or new overlays.

## Per-file counts

| File | Previous literal tests | New tests | Current literal tests |
| --- | ---: | ---: | ---: |
| tests/Feature/NhlSatWorkspaceTest.php | 165 | 30 | 195 |
| tests/Feature/NhlModelPregameBuildTest.php | 107 | 4 | 111 |
| resources/js/pages/Admin/SatModels/Index.test.js | 253 | 11 | 264 |

Dataset-expanded execution counts are unverified because these suites were not run.

## Checks actually performed

- PHP syntax checks on the controller, both models, all three changed services,
  migration and both changed PHP test files.
- JavaScript syntax check of the modified component test module.
- Scoped whitespace/diff checks.
- No automated tests, CI or production build executed. No production writes,
  migration, imports, queue operations or worker restarts performed.

Suggested focused commands for the human:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlModelPregameBuildTest.php tests/Feature/NhlPregameEngineInputsTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

## Required deployment step

**Migration required:** `2027_01_01_000001_add_full_build_timing_to_nhl_pregame_runs.php`.
Existing preparation retains its original behavior before installation; timing reads report the prerequisite. To enable newly instrumented build admission, the human must run:

```sh
php artisan migrate --path=database/migrations/2027_01_01_000001_add_full_build_timing_to_nhl_pregame_runs.php
```

Existing records stay uninstrumented. No historical timings are guessed or
backfilled, and no Pregame data needs rebuilding to enable future timing.
