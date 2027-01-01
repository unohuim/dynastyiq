# Reuse finished frozen populations at admission

The reproduced regression returned a new population ID after a historical source
correction even though the original frozen population was still prepared. The
existing assertion checked the Train reference, but did not require admission
to return the original population. The strengthened assertion failed before the
fix and passes with the fix.

Routine admission now selects the exact finished frozen population as well as
its reference. Scope retains model definition, fitted reference, season, game
type and cutoff. SAT buckets and their trained references remain model-owned;
shared factual Pregame storage and prediction equations are unchanged. No
schema migration is required.

Recovery uses the normal build execution fence and row lock. Only an empty,
unclaimed queued duplicate with a compatible current definition can retire.
Paused work, actual checkpoints/cursors, active children and explicit correction
passes retain their existing state. All components and finished rows remain.
Waiting engine children are readmitted directly into final-input assembly with
current authoritative participants and their original cutoff and options. This
does not queue scalar context rebuilding or replay historical preparation.
Superseded drafts retain the reused population ID as provenance.

## Testing acknowledgment

The repository acknowledgment gate was satisfied before authoring. Authoritative
docs were read first; test authoring remains scoped to deterministic Pest PHP
with strict types, PSR-12, fake dispatch, no external calls and no global state.
The existing cohesive test file exceeds the 20-literal-test requirement and its
full contents remain in the repository. Frontend determinism, endpoint/verb and
permission/scope matrices apply when those surfaces change; none change here.
Required coverage and reporting are retained below.

## Coverage matrix and requirements checklist

| Requirement | Test coverage |
| --- | --- |
| Reuse exact finished history after source correction | Strengthened published-reference/population regression requires the same population ID and unchanged build count/state |
| Reuse while a live historical repair is pending | Retains original component links and raw-read count |
| Preserve cutoff boundaries | Earlier and later cutoffs remain separate |
| Preserve model bucket definitions | Changed model version creates distinct preparation |
| Preserve explicit controls | Paused and correction-pass admission retains its draft |
| Prefer finished evidence over an empty duplicate | Normal admission returns the completed population |
| Recover waiting consumers | New final-input task retains cutoff, urgency, boxscore intent and overrides; no context/coordinator builder dispatch |
| Preserve saved data | Published row, links and raw-read count unchanged |
| Recover through normal delivery | Empty duplicate exits before historical calculation |
| Exclude unsafe recovery | Checkpoint, progressed cursor, paused/running/failed/stale status, active claim, correction flag, execution fence and active child |
| Idempotence | Second recovery does not dispatch another task |
| Retain integrity failures | Corrupt retained manifest raises instead of starting again |

All matrix requirements are covered. Authorization/scope matrix: not applicable,
no routes, verbs, permissions, tenants or public API changes. Frontend component
checklist: not applicable, no UI changes.

## Checks actually run

The initial regression failed before implementation: 1 failed test, 7 assertions.
The focused final admission/recovery cases passed: 21 tests, 72 assertions.
The final four-suite regression run passed: **598 tests, 2,102 assertions**.
Artifact: `/tmp/diq-frozen-population-reuse-suite.xml`.

| File | Literal tests | Expanded cases |
| --- | ---: | ---: |
| NhlPreparedPredictionInputsTest.php (changed) | 192 | 259 |
| NhlPregameEngineInputsTest.php | 34 | 34 |
| NhlPreparedSourceRepairPriorityTest.php | 64 | 74 |
| NhlCustomGamePredictionTest.php | 138 | 231 |

Command: `php -d memory_limit=1024M vendor/bin/pest --compact` with the four files
above and `--log-junit=/tmp/diq-frozen-population-reuse-suite.xml`.
Production recovery and publication are verified separately after deployment.
