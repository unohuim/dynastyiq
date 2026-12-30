# Prepared prediction inputs: review evidence

The human subsequently approved relevant local tests/builds and fixes within
this PR. The execution results below supersede the original unrun status.
Tests used forced in-memory SQLite, array cache/session and fake queues/providers.
Production assets were built into temporary directories, preserving the existing
`public/build` changes. No production writes, deployment migrations, real imports,
worker/scheduler/bot operations, commit or push occurred during this validation.

## Local validation findings

- **142 focused PHP tests passed, 422 assertions:** prepared inputs (77), shot
  volume (41) and comparison pages (24).
- **140 focused Vue tests passed:** prepared inputs (35) and Tier 3 hygiene (105).
- **SAT workspace Vue: 235 passed, 26 failed.** Every remaining failed test also
  fails against the previous application view; no current-only failure remains.
  Nine existing null/missing-data failures were fixed, and the two new SOG
  inspector filter cases pass against the current implementation.
- **Broader PHP regression comparison: 901 tests, 524 passed and 377 failed.**
  The failed-test identity set exactly matches the pre-PR application baseline.
  These older suites are not green and their failures are not waived. Examples
  include fixtures omitting required player names/model versions, duplicate
  checkpoint inserts, stale view/response expectations and outdated confidence
  assertions. Repairing that wider test backlog remains separate work.
- The current-version health-confirmation fixture passes its targeted rerun.
- Production Vite build passed after the fixes; output stayed under `/tmp`.
- All 27 PHP implementation/test/migration files in the original change set
  passed syntax checks. Whitespace checks passed.

The baseline used application sources from `fbdbc3a1`, loaded through a temporary
autoload bootstrap, and the previous workspace view through a temporary Vite
loader. The same isolated database and tests were used. No repository checkout
was changed to perform that comparison. The focused suites and broader comparison
overlap; their counts must not be added together as distinct tests.

Broader PHP execution by suite (failed identities match the baseline):

| Suite under `tests/Feature/` | Passed | Failed |
| --- | ---: | ---: |
| `NhlModelPregameBuildTest.php` | 122 | 50 |
| `NhlCustomGamePredictionTest.php` | 211 | 19 |
| `NhlSatWorkspaceTest.php` | 102 | 95 |
| `NhlPregameParticipantRepairTest.php` | 0 | 30 |
| `NhlPregameComparisonPagesTest.php` | 24 | 0 |
| `NhlPregameDependenciesTest.php` | 50 | 1 |
| `NhlPregameWorkerActivityTest.php` | 0 | 69 |
| `NhlSeasonGameEvaluationTest.php` | 0 | 81 |
| `NhlPregameStrengthMetricsTest.php` | 15 | 32 |

## Fixes made during authorized validation

1. Normalize the shared-prefix timestamp comparison without a redundant zero
   fractional suffix. This preserves strict source-game ordering in SQLite and
   PostgreSQL rather than admitting later same-timestamp appearances in SQLite.
2. Preserve the SAT page when activity is absent, ignore absent worker entries,
   provide safe structural defaults for partially observed areas, and reject
   malformed inspector responses before rendering nonexistent arrays.
3. Wait for Vue's render tick before test clicks and reset pending mock behavior
   between cases. Keep form selection and existing visual design unchanged.
4. Supply the established lineup source in calculator fixtures; bind the health
   checkpoint fixture to the current hygiene version rather than a stale literal.
5. Add an integration case that runs the real fitting/window/checkpoint machinery
   across fresh reader instances, clears cache and matches the legacy calculation.
   It asserts zero source-history reads during prediction, no new source read for
   an unchanged later target, the same frozen Train reference, and exactly one
   new source read after a late historical game is imported. Source record
   aggregation and descriptive Matchup forms are deterministic fixtures, so this
   is not a PostgreSQL raw-query benchmark or a full Test-season parity result.

## Files changed/created

Core implementation:

- `app/Services/NhlPreparedPredictionStorage.php`
- `app/Services/NhlPreparedPredictionInputs.php`
- `app/Services/NhlPreparedPredictionContract.php`
- `app/Jobs/BuildNhlPreparedPredictionInputsJob.php`
- `app/Jobs/QueueNhlPreparedPredictionInputsJob.php`
- `database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php`
- `app/Services/NhlCustomGamePredictionInputs.php`
- `app/Services/NhlCustomGameForecast.php`
- `app/Services/NhlGoalieProjectionRefresh.php`
- `app/Services/NhlPublicGamePage.php`
- `app/Services/NhlGamePredictionPayload.php`
- `app/Services/NhlSeasonGameEvaluation.php`
- `app/Services/NhlPregameDependencies.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlPregameWorkerActivity.php`
- `app/Providers/AppServiceProvider.php`
- `app/Http/Controllers/Admin/NhlSatWorkspaceController.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `routes/web.php`
- `resources/js/components/PreparedPredictionInputs.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`

Tests:

- `tests/Feature/NhlPreparedPredictionInputsTest.php`
- `resources/js/components/PreparedPredictionInputs.test.js`
- `tests/Feature/NhlSatWorkspaceTest.php` (current-version confirmation fixture)

The same approved change set includes the earlier SOG Pregame work. Its exact
file/coverage list is `docs/testing/pregame-shot-volume-review.md`; it also changes
`NhlPregameContextBuilder`, `NhlPregameContextOrchestrator`, `NhlPregameHygiene`,
`NhlPregameLeagueResults`, `ScheduledProcessManager` and the three tests counted
below. Both scopes share canonical builder/workspace integration.

Durable architecture is documented in
`docs/architecture/stats/NhlPreparedPredictionInputs.yaml` with focused references
in the custom calculator, input-services, goalie-ratings, response-cache,
season-evaluation, context-evidence, dependency, workstream and SAT workspace
YAML files. ENUMS, DB_SCHEMA, UI_DESIGN, API usage, architecture inventory and
the living Props blueprint are updated. Operational rollout is recorded in
`docs/planning/prepared-prediction-inputs.md`.

## Minimum coverage matrix

**COVERED** describes assertions present. Executed passing coverage and baseline
failures are distinguished in the results above; full historical validation is
still outstanding.

| Category | Contract | Authored coverage |
| --- | --- | --- |
| A | Explicit admin authorization, model family and request validation | COVERED: guest/ordinary-user controls; missing/unknown modes, absent model, wrong family, Test action validation |
| B | Legacy default, explicit modes and source/definition identity | COVERED: default/shadow behavior, control identity stability, Train definition changes, duplicate admission, future coalescing and historical cutoff isolation |
| C | Durable content integrity, partitioning and shared history | COVERED: cache-cleared reads, multi-part values, corruption/missing parts, deduplication, selected-player state, replaced checkpoint cleanup, shared appearances/team parts |
| D | No new partner fields or scoring changes | COVERED in scoped engine serialization/parity assertions; existing partner contract suites remain required integration checks |
| E | Write → DB → HTTP health | COVERED: `persists admin controls and exposes them through the health read without starting work on GET` |
| F | Jobs, source correction and explicit controls | COVERED: stale delivery, waiting/failed reference transitions, independent build lock identities, verified-source admission, pause/resume/retry and historical admission action |
| G | Preparation component behavior | COVERED: 35 deterministic DOM/action assertions, actual-worker matching, errors/toasts, stale polls, source navigation and late response safety |
| Chronology | Published compatible personal evidence strictly before cutoff | COVERED: unpublished/stale/other-model rejection, strict target cutoff and same-timestamp source-game tie handling |
| Numerical gate | Unique, source-bound comparisons and incomplete proof rejection | COVERED: real calculator round trip, matched/changed input comparisons, repeated game proof, stale proof, partial/full fixture Test gate |
| Historical scale | Whole Sep2026 Test, production model parity and source corrections | NOT COVERED by execution; required before cutover. Fixture tests do not establish real season parity. |
| Capacity | PostgreSQL query plans, page durations, memory and physical storage | NOT COVERED by execution; no benchmark or concurrency result is claimed. |

## Numbered requirements

1. SATISFIED in source: additive empty storage, no deployment backfill or automatic reader switch.
2. SATISFIED in source: same input/calculator equations, retained vocabulary, strength lanes and confidence fallbacks.
3. SATISFIED in source: explicit model/source/cutoff identity and build-local atomic publication.
4. SATISFIED in source: durable component reads survive cache loss; unchanged Train fits and source facts are reusable.
5. SATISFIED in source: windows reference shared appearances; global boundaries reference shared team parts. No full reader blob per archived target.
6. SATISFIED in source: prepared operational fingerprinting does not rehash multi-season summaries; prepared misses do not replay raw history.
7. SATISFIED in source: current lineup authority, saved revision/API precedence and scoring configuration are preserved.
8. SATISFIED in source: participant/cutoff selection, source staleness and explicit reference compatibility prevent cross-model reuse.
9. SATISFIED in source: opted-in daily/context/source/model publications admit worker work; historical Test preparation is explicit.
10. SATISFIED in source: waiting reference work stops delivering and wakes after publication; errors and actual observations remain distinct.
11. SATISFIED in source: shadow comparison cannot replace the authoritative forecast; full current Test proof gates cutover.
12. SATISFIED in authored component coverage: no work on mount, compact disclosure, deliberate controls, feedback, read-only source inspection and stale-poll safety.
13. SATISFIED for focused local execution: PHP/Vue checks, real resumable reader fixture parity and production build. UNSATISFIED: green broader suites, real full-season parity and production-specific parity.
14. UNSATISFIED: measured resource limits, real PostgreSQL race/correction checks and confirmed deployment readiness.

## Endpoint × verb authorization/scope matrix

These are global NHL admin controls. Organization/team ownership is N/A; a
community manager role does not substitute for super-admin authority. Existing
route middleware remains the permission owner.

| Endpoint/verb | Guest | Ordinary authenticated user | Super-admin | Model scope |
| --- | --- | --- | --- | --- |
| PUT `/admin/nhl-sat-models/{model}/prepared-inputs` | `blocks guests from prepared input controls` | `blocks ordinary users from prepared input controls` | `persists admin controls and exposes them through the health read without starting work on GET`; `queues explicit full Test preparation through a worker rather than doing it in HTTP` | `rejects a missing model without changing another model`; `rejects controls for another model family` |
| GET `/admin/nhl-sat-models/pregame/health` | `blocks guests from the prepared health read` | `blocks ordinary users from the prepared health read` | action-driven control persistence/read test above | Shared source selection remains the existing Sep2026/sat_v2 workspace scope |

Existing worker-activity GET authorization is unchanged; retain the SAT workspace
suite for that existing route. The earlier focused metric inspector matrix is
documented in the shot-volume review.

## Frontend component checklist

- COVERED: disclosure open/collapse, accessible labels and controlled reader actions.
- COVERED: no mount writes, explicit play/pause/Test/retry payloads and duplicate-save prevention.
- COVERED: server validation/network errors and existing success/error toast interface.
- COVERED: current acknowledged settings survive older polls; newer settings are accepted.
- COVERED: unavailable worker telemetry, unrelated/idle workers and actual build identity.
- COVERED: source findings emit exact dataset/game; xG findings remain visible.
- COVERED: unmounted components ignore late responses; no remote calls or elapsed-time assertions.
- EXISTING: outer Tier 3/mobile layout, quiet polling and reduced-motion disclosure classes reused.
- PASSED: local production asset build. NOT EXECUTED: browser/mobile visual inspection.

## Per-file test counts

Literal `it(...)` declarations counted with read-only `rg`:

| File | Count |
| --- | ---: |
| `tests/Feature/NhlPreparedPredictionInputsTest.php` | 77 |
| `resources/js/components/PreparedPredictionInputs.test.js` | 35 |
| `tests/Feature/NhlPregameShotVolumeTest.php` | 41 |
| `tests/Feature/NhlModelPregameBuildTest.php` | 107 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 253 |
| `tests/Feature/NhlSatWorkspaceTest.php` | 165 |

The new backend suite freezes time, fakes dispatch, prevents external HTTP and
uses isolated database fixtures. Stubbed-reader tests validate publication and
parity bookkeeping. The additional resumable-reader integration exercises the
real reader and calculator with fixed historical records and Matchup forms.
Neither establishes real-season parity; that remains an explicit rollout gate.

## Checks actually run

- Focused and broader PHP tests with in-memory SQLite and isolated fake services.
- Focused Vue suites and SAT workspace suite with no external HTTP.
- Prior-application baseline comparisons of the broader PHP suites and workspace Vue.
- Vite production build redirected to a fresh temporary output directory.
- PHP syntax checks, literal test counts and scoped `git diff --check`.

Reproduction commands (use an isolated local test configuration):

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array LOG_CHANNEL=stderr php -d memory_limit=512M ./vendor/bin/pest tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameShotVolumeTest.php tests/Feature/NhlPregameComparisonPagesTest.php --do-not-cache-result
npx vitest run resources/js/components/PreparedPredictionInputs.test.js resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
diq_build_dir=$(mktemp -d /tmp/diq-prepared-inputs-build.XXXXXX)
npm run build -- --outDir "$diq_build_dir" --emptyOutDir
```

The first combined Artisan test attempt hit the local child process's default
128 MB limit. The comparison reruns invoked Pest directly with a 1 GB local
test-process limit; this changes no application or production worker setting.
Standalone focused runs passed with their smaller memory budget. Vite reported
the existing old Browserslist database notice; no dependency update was made.

**Migration required:**

```sh
php artisan migrate --path=database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php
```

INCOMPLETE: the broader baseline test backlog, full Test-season parity,
production-specific parity, PostgreSQL concurrency/capacity verification and
browser review remain outstanding. The reader remains gated and unchanged by
these local checks; no production action or completion certification is implied.
