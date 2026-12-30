# Prepared prediction inputs: review evidence

Authored assertions are **not executed results**. No CI, tests, production build,
PHP lint, migrations, imports, queue/scheduler commands, bot commands, worker
operations or production writes were run. Commit/push authorization is separate
from operational or test execution authorization.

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

**COVERED** below means source assertions authored, never a passing result.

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
13. UNSATISFIED: executed tests/build, real reader-to-reader full-season parity and production-specific parity.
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
- NOT EXECUTED: browser/mobile visual inspection and production asset build.

## Per-file test counts

Literal `it(...)` declarations counted with read-only `rg`:

| File | Count |
| --- | ---: |
| `tests/Feature/NhlPreparedPredictionInputsTest.php` | 76 |
| `resources/js/components/PreparedPredictionInputs.test.js` | 35 |
| `tests/Feature/NhlPregameShotVolumeTest.php` | 41 |
| `tests/Feature/NhlModelPregameBuildTest.php` | 107 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 252 |

The new backend suite freezes time, fakes dispatch, prevents external HTTP and
uses isolated database fixtures. Its stubbed reader tests validate publication
and parity bookkeeping; they do not replace a real historical reader integration
run. The calculator round trip uses the actual adopted calculator.

## Checks actually run

- Read-only code/migration/document inspection.
- Read-only literal test counts.
- `git diff --check`: no whitespace errors at the inspection point.

Suggested human verification, **not executed**:

```sh
php artisan test tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameShotVolumeTest.php tests/Feature/NhlModelPregameBuildTest.php tests/Feature/NhlCustomGamePredictionTest.php tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameParticipantRepairTest.php tests/Feature/NhlPregameComparisonPagesTest.php
npx vitest run resources/js/components/PreparedPredictionInputs.test.js resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
npm run build
```

**Migration required:**

```sh
php artisan migrate --path=database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php
```

INCOMPLETE: runtime validation, full Test-season parity, production-specific
parity and capacity verification remain outstanding. Run the listed tests/build,
then follow the explicitly gated rollout in the planning document. No default
reader cutover, production action or completion certification is implied.
