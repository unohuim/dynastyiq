# Prediction contract test repair review

## Files changed

- `tests/Feature/NhlCustomGamePredictionTest.php`: corrected fixtures and assertions,
  tested the current operational Pregame boundary, retained historical research
  checkpoint coverage and added a material-contribution confidence control.
- `docs/testing/prediction-contract-test-repair-review.md`: this review.
- `docs/testing/retained-pregame-reference-review.md`: link from the historical
  29-failure result to this follow-up.

Approved scope is tests and review documentation only. No scoring formula,
application service, route, dependency, schema, worker setting or production data
changed. No migration required.

## Minimum coverage matrix

| ID | Contract | Status | Test evidence |
| --- | --- | --- | --- |
| A1 | Reject invalid bucket probability inside the retained bucket | COVERED | `rejects impossible bucket probabilities` changes `EV.B.sog_probability`, preserving the expected probability exception |
| B1 | Keep confidence insensitive below its 99% contribution boundary | COVERED | `retains the existing ninety nine percent goal contribution weighting` asserts both unchanged confidence and actual contribution below 1% |
| B2 | Material low-confidence contribution affects confidence | COVERED | `includes low confidence when a player supplies a material share of projected goals` asserts contribution above 1% and decreased confidence |
| C1 | Committed context is reusable; missing participants alone are built | COVERED | All eight `lineup independent context reuse` cases; unique run/game row and required normalized shot metric rows are represented |
| C2 | Earlier snapshots preserve parent identity and temporal validity | COVERED | `uses latest earlier snapshots when todays context has not been built` creates the parent before reassigning children; Nov 2 snapshot follows the Nov 1 historical result |
| C3 | Compare numerical accuracy values independently of PHP integer division representation | COVERED | Pooled error, zero-actual comparison and official OT/SO winner tests retain exact numeric expectations after float normalization |
| D1 | Registered replay command returns real structured summary | COVERED | `exposes the actual custom replay summary through the registered command` decodes JSON and checks selected/predicted games and p20 presence |
| D2 | Date command traverses real cache/revision persistence | COVERED | `prints requested-date predictions through the shared operational command pathway` normalizes the SQLite date, mocks only payload generation, preserves real confidence/days helpers, checks recommendation and one saved revision |
| F1 | Missing inputs request urgent game-owned Pregame work | COVERED | `reads each game independently and requests only its missing Pregame inputs`; future and same-day missing-input tests assert urgent job identity and coalescing |
| F2 | Predictions never advance historical preparation | COVERED | Operational fixture rejects prepare/begin/advance/restore calls; same-day and independent-game tests become ready only after persisted engine parts publish |
| F3 | Old compatibility delivery never polls historical work | COVERED | `notifies Pregame once without releasing the old preparation polling job` forbids release, preparationDelay and legacy preparation |
| F4 | Old caches and failed run IDs do not veto finished saved inputs | COVERED | `ignores legacy cached preparation and reads the published Pregame inputs`; `ignores an obsolete failed run when compatible finished Pregame inputs exist` retains the complete old checkpoint unchanged |
| F5 | Historical oracle checkpoint safeguards remain covered | COVERED | Six checkpoint/roster cases in `research oracle roster preparation reuse` call explicit `advanceLegacyPreparation`; fit retention, source/model invalidation, expiry and private variants keep their existing assertions |
| B3 | PK conversion test exercises supported reader entry | COVERED | `uses model Train PK conversions and preserves PP source selection in the real reader` calls `forecasts(model, date, lineups)` and retains numerical/source assertions |

The original 29 failing cases are repaired without skipping or deleting cases.
Six old operational preparation expectations now exercise the adopted read-only
boundary; six historical checkpoint tests retain their original behavior through
the explicitly separate research oracle. One additional confidence control was
added. Fixture corrections uncovered missing normalized metric rows and a snapshot
claiming history after its own cutoff; those fixtures were corrected rather than
loosening the production prerequisites.

## Numbered requirements checklist

1. SATISFIED — fix duplicate/foreign-key fixtures without disabling constraints.
2. SATISFIED — repair incorrect bucket/method/mock/date fixtures and numeric comparisons.
3. SATISFIED — keep operational Pregame preparation outside prediction workers.
4. SATISFIED — retain historical oracle regression assertions on the explicit research entry.
5. SATISFIED — cover both sides of the confidence contribution boundary.
6. SATISFIED — run the focused and wider affected suites; all pass.
7. SATISFIED — leave application/scoring code and unrelated local files untouched.

## Endpoint × verb authorization and scope checklist

Not applicable to changed behavior: no HTTP route, verb, authorization, organization
scope, partner payload or UI contract changed. This file's command checks invoke
registered Artisan commands; they do not create a new public entry point.
Operational game isolation maps to `reads each game independently and requests
only its missing Pregame inputs`. Existing protected control/health authorization
tests remain in the unmodified prepared-input suite and were included in the passing
combined run. No HTTP coverage is inferred from a command or fixture-only test.

## Frontend component contract checklist

Not applicable: no resources/js, DOM, animation, global browser state or component
contract changes. No frontend build was run for this tests-only repair.

## Per-file test count and checks actually run

Modified test file `tests/Feature/NhlCustomGamePredictionTest.php` has **187 literal
it(...) declarations**, expanded by datasets to **231 cases**. Unmodified companion
suites contribute **158 prepared-input cases** and **34 engine-input cases**.

Final affected-suite run: **423 passed, 1,588 assertions, zero failures**, using
local in-memory SQLite, array cache, frozen clocks, HTTP stray-request prevention
and a fake bus. Targeted intermediate runs were used to diagnose fixture issues.
PHP syntax and Git whitespace checks also pass. No full CI, production suite,
provider calls, imports, migrations, bot commands or worker operations were run.

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlCustomGamePredictionTest.php tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php --compact
php -l tests/Feature/NhlCustomGamePredictionTest.php
git diff --check
```

These fixture results do not establish full-season numerical parity or certify
current production preparation readiness.
