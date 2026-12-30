# Pregame engine-input ownership review

Human-approved scope: move operational historical preparation and final-input
assembly into Pregame, retain prediction mathematics, give missing-input work
priority, update daily/admin integration, validate locally, merge and push.
Production writes, migrations and manual worker operations are outside this work.

## Changed test files

- `tests/Feature/NhlPregameEngineInputsTest.php` — 34 `it` declarations.
- `tests/Feature/NhlIndependentGamePredictionActivityTest.php` — 51 `it` declarations; four obsolete cache-preparation expectations now exercise the saved-input boundary.
- `resources/js/components/PreparedPredictionInputs.test.js` — 41 `it` declarations.

Implementation is centered on `app/Services/NhlPregameEngineInputs.php`, the
existing prepared storage/worker services, `NhlCustomGameForecast`, the operational
payload/history, targeted context orchestration, scheduled preparation and
`config/horizon.php`. No scoring engine, coefficient, dependency, table or
migration was added or altered.

## Minimum coverage matrix

| Contract | Coverage |
| --- | --- |
| Production default / explicit research maintenance / paused routine reads | COVERED — configured production default, deliberate research and paused-maintenance cases |
| Finished inputs, lineup/starter matching, stale lineage and cutoff safety | COVERED — saved-read, lineup-change, population/reference invalidation and future-cutoff cases |
| Urgent demand, coalescing, game independence, queue capacity and promotion | COVERED — independent game/override requests, bounded duplicate requests and reserved-pool cases |
| Pregame assembly / unchanged-player reuse / goalie-only changes | COVERED — worker integration publishes parts/Matchup, new-player subset assertion and unchanged-skater case |
| Prediction calculation ownership and numerical outcome preservation | COVERED — saved-read forecast matches the same calculator outcome; readiness never invokes prediction calculation |
| Parent waits, supersession, visible failure and lost-wakeup recovery | COVERED — parked prerequisite, superseded source, actionable failure and preserved-generation recovery cases |
| Admin persistence → DB → health HTTP read | COVERED — admin configuration action, database assertion and final engine coverage GET; no jobs on the GET |
| Existing control and health authorization | COVERED — existing prepared-input suite guest/ordinary-user/admin cases |
| Compact UI, accurate final-input counts, worker observation and research labels | COVERED — prepared-input component suite |
| Actual production throughput, full-season parity and PostgreSQL concurrency | NOT MEASURED — local tests do not certify these operational properties |

## Requirements checklist

1. SAT production predictions use saved final inputs even with legacy research mode — SATISFIED in code and focused tests.
2. History, fitting, per-strength rates, team inputs, goalie diagnostics, context lag and Matchup assembly belong to Pregame — SATISFIED; prediction still calculates goals, probabilities, markets and confidence.
3. Missing inputs delegate urgent game-owned work without performing history work in a prediction delivery — SATISFIED.
4. Daily Toronto-day preparation admits finished inputs even when scalar snapshots exist — SATISFIED; scalar-only completion cannot announce full daily readiness.
5. Unchanged players are retained when one participant or a goalie changes — SATISFIED by worker integration tests.
6. Reserve urgent capacity within the existing total and preserve independent games — SATISFIED in configuration; no live process-count change executed.
7. Retain API interfaces, successful saved responses, immutable revisions and authoritative lineups — SATISFIED within this change; unrelated existing compatibility test failures remain below.
8. No new schema or direct production operation — SATISFIED.

## Endpoint × verb / authorization and scope

No endpoint, permission or tenant scope is introduced.

| Endpoint | Guest | Ordinary user | Super admin / scope |
| --- | --- | --- | --- |
| `PUT /admin/nhl-sat-models/{model}/prepared-inputs` | `blocks guests from prepared input controls` | `blocks ordinary users from prepared input controls` | `persists admin controls and exposes them through the health read without starting work on GET`; unknown/non-SAT model and validation cases remain in `NhlPreparedPredictionInputsTest.php` |
| `GET /admin/nhl-sat-models/pregame/health` | `blocks guests from the prepared health read` | `blocks ordinary users from the prepared health read` | `exposes finished engine coverage after an admin configuration action without work on health GET` plus the existing persisted-control read test |

The existing partner authentication and saved-response path are unchanged. New
preparation identities remain private. Missing operational input uses the existing
preparing/queued stage instead of a new API contract.

## Frontend component checklist

- Deterministic Vue tests, mocked HTTP and no external network — covered.
- Accessible collapsed disclosures, busy/error feedback, disabled controls and cleanup — existing component tests retained.
- Published engine-input count rather than historical population count — covered.
- Operational saved-input statement distinct from research comparison selector — covered.
- Engine-input build label and assembly phase — covered.
- Actual observed workers, unknown activity and source-wait information — existing cases retained.
- No page-global JavaScript state or new dependencies.

## Checks actually executed

- Focused PHP: **208 passed, 600 assertions** — new ownership (34), existing prepared inputs (109), comparison pages (24), shot volume (41).
- Vue: **146 passed** — prepared inputs (41) and Tier 3 hygiene (105).
- Production Vite build: **passed**, output under `/tmp/diq-pregame-owner-build`; the existing local build manifest was not overwritten.
- PHP syntax: **27 touched/new files passed**. Architecture YAML: **6 touched files parsed**. Whitespace inspection passed. PHP formatting applied only to dirty PHP files in this scope.
- Compatibility PHP: **79 passed, 15 failed** across goalie refresh and independent prediction activity. Three goalie fixtures omit required player name columns; twelve existing admin-response/admission expectations fail. These suites are not green.
- Wider exploratory run also hit **87** old automation fixtures using a removed `nhl_model_runs.usage` column and **69** worker-activity fixtures omitting required `model_version`. No unrelated fixture/schema changes were made to hide those failures.
- Previous-commit application comparison of automation/activity/worker suites: **41 passed, 168 failed**. The initial current run added four failures expecting prediction-owned expiring preparation; those four tests were updated to the approved saved-input behavior and now pass. The pre-existing twelve independent-activity failures remain.

Tests use SQLite in memory with an explicit environment override, array cache,
fake queues/events and blocked provider requests. No production database, import,
migration, scheduler, bot, worker restart or historical season replay was run.
Full-season numerical parity, real resource consumption and production completion
time remain unmeasured; no accuracy or twenty-minute completion claim is made.

Awaiting human review
