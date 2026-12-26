# Prediction preparation Cache facade regression

## Files changed

- `app/Services/NhlCustomGamePredictionInputs.php`
- `tests/Feature/NhlCustomGamePredictionTest.php`
- `docs/testing/prediction-cache-facade-review.md`

The input reader called `Cache::putMany` and `Cache::get` without importing
Laravel's Cache facade, resolving instead to nonexistent `App\Services\Cache`.
The production correction adds only the missing import. Historical references,
cache lifetime, source identities, scoring formulas and coefficients are unchanged.

The shared test fixture now writes its game dates explicitly as date-only values.
PostgreSQL DATE columns already normalize the model cast; SQLite otherwise keeps
the midnight timestamp and fails to find requested-date fixture games. This is a
test fixture correction, not a production query or schema change.

## Finalized minimum coverage matrix

| Requirement | Status | Test evidence |
| --- | --- | --- |
| Queued history publishes real values/provenance through Laravel Cache | COVERED | `saves calculated historical references through the Laravel cache during queued preparation` |
| Added-player preparation reads the cached historical references | COVERED | `restores cached historical values and provenance when a new player joins the lineup` |
| Failed writes retain their explicit preparation error | COVERED | `keeps an unsuccessful historical reference cache write as an explicit preparation error` |
| Existing roster reuse and fitted evidence remain intact | COVERED | All 18 existing `operational roster preparation reuse` cases |
| Strength-specific profile selection remains intact | COVERED | All 28 `NhlPredictionStrengthProfileReferencesTest` cases |

## Numbered requirements checklist

1. SATISFIED: reproduce the reported missing-class error through real queued
   preparation before adding the import; no class-resolution mocks hide it.
2. SATISFIED: one production import resolves both cache read and write calls.
3. SATISFIED: new checks exercise real queued preparation, inspect actual array
   cache contents, refresh the lineup and verify unchanged restored provenance.
4. SATISFIED: cache-write failure remains an explicit error, not a fabricated
   successful prediction. No provider calls or queue dispatch occur in fixtures.
5. SATISFIED: existing prediction formulas, stored revisions, route contracts,
   configuration, queue assignments and production data remain unchanged.
6. SATISFIED: deterministic Pest tests use frozen time, existing isolated database
   and array cache, strict PHP types, and closure fixtures rather than global
   helper functions. The test acknowledgment gate was recorded before editing.

## Endpoint × verb authorization/scope checklist

Not applicable: no endpoint, permissions, request validation or public field
contract changes. The existing independent-game activity suite was included in
broader checks, with its pre-existing failures reported below. New regressions
exercise the service preparation/cache boundary; they do not claim HTTP
end-to-end or live-production validation.

## Frontend component contract checklist

Not applicable: no frontend files or behavior changes. A frontend build was not
necessary for this PHP-only correction.

## Per-file test count

`tests/Feature/NhlCustomGamePredictionTest.php`: **186** explicit `it(...)`
declarations, including three new cache regressions. Dataset expansion executes
230 cases in the entire file. The changed file exceeds the required minimum.

## Checks actually run

All PHP commands used disposable SQLite memory storage, array cache, fake
queue/provider boundaries and an uncached testing configuration:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= APP_CONFIG_CACHE=/tmp/diq-cache-import-no-config.php CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan test tests/Feature/NhlCustomGamePredictionTest.php --filter='historical defensive reference cache|operational roster preparation reuse'
```

- Before the import, all three new cases reproduced the missing-class failure
  at historical reference publication, including the guarded write-failure case.
- After the import, the cache/roster subset passed: **21 tests, 130 assertions**.
- The broader command included all of `NhlCustomGamePredictionTest`,
  `NhlPredictionStrengthProfileReferencesTest` and
  `NhlIndependentGamePredictionActivityTest`: **280 passed, 31 failed**.
  All 28 strength-profile cases passed. The expanded suite is not green.
- The same three original files were run in an isolated baseline worktree at
  `826caacb`; git comparison verified their original contents match current HEAD
  `2f9ee2ad`. Baseline: **224 passed, 84 failed**. Every remaining failure name
  from the corrected run is present in that baseline; no new failure names.
  Existing context, scoring expectation and operational-date fixture failures
  remain outside this narrow import repair.
- PHP syntax checks for the service and changed test file passed.
- Scoped `git diff --check` passed.
- No CI script, imports, live predictions, migrations, production writes or
  worker operations were run. No database migration is required. Existing failed
  prediction attempts are not reset by pushing this source fix.

Human completion review remains outstanding.
