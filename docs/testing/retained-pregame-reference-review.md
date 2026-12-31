# Retained Pregame reference review

Approved scope: retain active preparation across verified source corrections instead
of repeatedly recollecting every Train game. Existing component/build tables are
used; no migration, scoring equation, dependency, queue capacity or lineup change.
Published references remain immutable. Operational predictions still read inputs.

## Requirements and coverage matrix

| Requirement | Evidence |
| --- | --- |
| Retain the first 325 games when game 326 changes | `preserves 325 collected games when the next training source changes` checks identity, manifest size and provider read counts |
| Replace only corrected contributions | Collected correction and coalesced notification tests retain other game reads |
| Collect verified games past a pending Train game | Pending-source test commits independent games, resumes same draft |
| Preserve chronological fit mathematics | Out-of-order collection reduces in original order; clean calculator comparison covers fit and history-only corrections |
| Reconcile corrections during calculation | Dataset cases cover reduce, fit and history phases; final state matches clean fit |
| Retain compatible fit, replay dependent history | History-only correction, compatible legacy fit adoption, compact parent replay seed tests |
| Upgrade partial checkpoints safely | Legacy cached source-fact adoption materializes contribution proof without provider recollection |
| Reject corrupt/mixed evidence | Contribution manifest mismatch; source-race rollback preserves preceding committed checkpoint |
| Preserve pause and model/game scope | Existing scope isolation tests; paused draft notification test forbids waking paused work |
| Never publish incomplete operational inputs | Draft unavailability and existing pending/stale/reference-lineage engine tests |
| Show meaningful retained progress | Configuration action through saved database state to admin health GET; mounted Vue progress and reactive update tests |

Requirements checklist: retained active identity; independent collection; versioned
contributions; canonical reduction; bounded reconciliation; immutable publication;
legacy checkpoint compatibility; unchanged calculations; admin-only progress;
no production mutation for testing. All have authored coverage above.

## Authorization and scope matrix

No endpoint or permission changes. Existing controls remain
`PUT /admin/nhl-sat-models/{model}/prepared-inputs` and the existing admin health GET.
Tests retain guest rejection for both, non-admin rejection, super-admin success,
missing/non-SAT model rejection and invalid control validation. Configuration writes
are explicit; GET/mount do not dispatch. Model/game/source/reference ownership
checks remain mandatory; counts do not certify quality or execution.

## Frontend component checklist

The real component is mounted in jsdom. Tests cover reduction label and retained
collection/history/wait/change/refit counters, reactive updates without losing the
open inspection, absence of fabricated counters, existing controls, validation,
worker observations and no write on mount. No global state or timers added.

## Per-file test report and executed checks

- `tests/Feature/NhlPreparedPredictionInputsTest.php`: 145 literal test declarations;
  158 expanded cases.
- `resources/js/components/PreparedPredictionInputs.test.js`: 44 declarations/cases.
- Unmodified `tests/Feature/NhlPregameEngineInputsTest.php`: 34 cases.
- Focused PHP run: **192 passed, 601 assertions**.
- Component run: **44 passed**.
- Wider PHP run including `NhlCustomGamePredictionTest.php`: **393 passed,
  29 failed**. The exact 29 failing names match the unchanged engine baseline
  loaded from `37908a32` (201 passed, 29 failed). This wider suite is not green;
  no unrelated failure repairs are included.
- PHP syntax checks and Git whitespace checks passed.
- No full CI, production test suite, frontend production build, import, migration,
  worker operation or deliberately changed production source was run for this PR.

Commands actually run (local SQLite, array cache, synchronous queue):

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php --compact
npm run test -- --run resources/js/components/PreparedPredictionInputs.test.js
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlCustomGamePredictionTest.php --compact
```

Normal deployment and read-only production observations are recorded separately
below when observed. Authored or passing fixture tests do not prove today's five
games have published inputs or establish full-season parity/performance.

## Follow-up test repair

The historical 29 failures reported above are addressed by the
[prediction contract test repair review](prediction-contract-test-repair-review.md).
Its affected-suite run passes 423 cases; the earlier baseline observation is
retained here as historical evidence.

## Read-only production observation

Normal push deployed code `cfde7037` to both app and Horizon. Horizon's replacement
supervisors started at **2026-12-31 01:58:10 UTC**; no manual restart, queue move,
source mutation or repair admission was performed for this verification.

Existing draft **5369** initially retained its legacy collection checkpoint at
600, waiting on source game **2023020606**. A normal source publication woke that
same ID at 01:58:56. The worker adopted checkpoint reconciliation version 1 and
materialized per-game contribution evidence: 150 at 01:59:37, 325 at 02:00:17,
450 at 02:00:54, 575 at 02:01:35 and **750 at 02:02:14**. The initial counter change
reflects one-time legacy contribution-ledger materialization, not publication or
a claim that all old cached game facts were refetched. At 02:02:14, the original
source remained pending and the draft had passed its former stop without replacement.
Background source activity continued; a corrected-source publication after ledger
adoption has not yet been observed, so production correction-retention proof remains
limited to this observation rather than a manufactured correction.

The five Dec 30 Toronto target games were **0/5 ready at 01:58:08 UTC**. Collection
progress is not final readiness, fitting completion or full numerical parity.
