# Pregame delivery recovery

Changed implementation: `app/Jobs/BuildNhlPreparedPredictionInputsJob.php`,
`app/Services/NhlPreparedPredictionInputs.php`,
`app/Services/NhlPregameEngineInputs.php`,
`app/Services/NhlPreparedPredictionStorage.php`, and `routes/console.php`.
Canonical invariants are in `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`;
delivery values belong to `docs/ENUMS.md`. The architecture inventory is derived.
No migration, engine equation, source interpretation or global queue retry change.

## Testing acknowledgment

The acknowledgment was given before test edits: authoritative docs read first;
test-authoring scope remains separate from the approved implementation; Pest,
strict types and PSR-12; deterministic clocks/fake dispatch; no external test
calls or global state; complete cohesive files retained; all changed files exceed
twenty literal tests. Frontend determinism and per-endpoint authorization/scope
matrices apply when those surfaces change. The required matrices follow.

## Coverage matrix

| Requirement | Coverage and representative test |
| --- | --- |
| Record ownership before initialization | COVERED — records delivery ownership before loading saved history |
| Recover abandoned queued delivery | COVERED — recovers an abandoned queued delivery without deleting its old unique lock |
| Preserve saved history/components | COVERED — preserves committed history and component links during delivery recovery |
| Exclude live execution | COVERED — leaves an executing build alone even when its observation is old |
| Exclude live database claim | COVERED — retains a live database claim even after the execution cache lock disappeared |
| Reject obsolete deliveries | COVERED — rejects obsolete delivery generations before any calculation; never enters historical calculation from an obsolete queued job |
| Reject obsolete completion/failure | COVERED — makes late old delivery completion harmless to the replacement; makes a late old worker failure harmless to the replacement |
| Respect paused/terminal/waiting/disabled scopes | COVERED — inactive-state matrix, stale/definition matrix, disabled ordinary maintenance and paused-completion cases |
| Protect genuine queue backlog | COVERED — retains ready deliveries rather than replacing jobs merely waiting for capacity |
| Unavailable queue proof is unknown | COVERED — does not infer a missing delivery when queue inspection is unavailable |
| Bound repeated failures | COVERED — stops repeated stopped deliveries at the same checkpoint with an actionable failure |
| Reset budget after progress | COVERED — resets the recovery budget after genuine committed progress |
| Coalesce recovery | COVERED — does not replace a recovered delivery again during the admission grace period |
| Dispatch current generation | COVERED — dispatches the persisted generation for ordinary wakeups |
| Bounded restore with identical values | COVERED — restores a many player checkpoint in bounded decode pages without changing values |
| Read recorded state through health | COVERED — exposes recorded delivery state through health without dispatching from the read |
| Preserve final-input and scalar publication behavior | COVERED — NhlPregameEngineInputsTest and NhlPregameParticipantRepairTest |
| Preserve daily/event/weekly scheduling | COVERED — NhlGamePredictionAutomationTest |

## Requirements checklist

1. SATISFIED in code/tests: record execution independently of the calculation transaction.
2. SATISFIED in code/tests: generation recovery retains existing checkpoints and components.
3. SATISFIED in code/tests: active ownership, pauses and source waits remain authoritative.
4. SATISFIED in code/tests: older deliveries cannot overwrite replacements or clear their uniqueness.
5. SATISFIED in code/tests: scheduled recovery needs no API retry and does not edit reservations.
6. SATISFIED in code/tests: bounded restore and shorter temporary-state lifetimes preserve values.
7. SATISFIED: targeted and six-suite tests executed locally with isolated SQLite/fake queues.
8. Pending operational verification: deployment, recovery of selected production tasks and final game-input publication.

## Endpoint × verb × authorization/scope

No route, permission, tenant or partner interface changes. The existing health
read receives additive, bounded delivery details without arbitrary metadata.
GET `/admin/nhl-sat-models/pregame/health`: guests are covered by `blocks guests
from the prepared health read`; ordinary users by `blocks ordinary users from
the prepared health read`; admin access by `exposes recorded delivery state through
health without dispatching from the read`. Existing PUT controls retain their
guest/member/admin coverage in NhlPreparedPredictionInputsTest. Organization
scope is not applicable to this existing global administrator endpoint.
Frontend checklist: not applicable; no frontend component changes.

## Per-file test count report

| File | Literal tests | Expanded cases |
| --- | ---: | ---: |
| NhlPreparedPredictionInputsTest.php | 216 | 288 |
| NhlPregameEngineInputsTest.php | 39 | 39 |
| NhlPregameParticipantRepairTest.php | 33 | 33 |
| NhlGamePredictionAutomationTest.php | 75 | 89 |
| NhlCustomGamePredictionTest.php (unchanged) | 187 | 231 |
| NhlPreparedSourceRepairPriorityTest.php (unchanged) | 64 | 74 |

## Checks actually run

- PHP syntax checks passed for the four modified PHP job/service files.
- Scoped `git diff --check` passed.
- Final six-suite run: **754 passed, 2,623 assertions**.
- JUnit: `/tmp/diq-preparation-delivery-recovery-final.xml`.
- No full CI or frontend build; no frontend files changed.

Command:

```sh
php -d memory_limit=1024M vendor/bin/pest --compact tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlPregameParticipantRepairTest.php tests/Feature/NhlGamePredictionAutomationTest.php tests/Feature/NhlCustomGamePredictionTest.php tests/Feature/NhlPreparedSourceRepairPriorityTest.php --log-junit=/tmp/diq-preparation-delivery-recovery-final.xml
```

Initial broader execution exposed invalid older fixtures: required player names
and participant-source fields, a nonexistent model column, incomplete metric
rows, date/datetime mismatch, and an expectation of final readiness without
published engine inputs. Fixtures now represent the existing schema and final
input boundary. Composite context foreign keys remain enabled. The listener
deduplication test exercises its admission gate directly inside the transactional
test, without claiming an after-commit event has already dispatched. SQLite's
unrounded floating point storage uses the declared six-decimal tolerance.

## Operational evidence before deployment

The two selected tasks had Redis reservations while all urgent workers were idle.
Their job timeout is 120 seconds, but the shared queue reservation is 3,900
seconds. Existing uniqueness locks prevented replacement dispatch and the legacy
admission recovery excluded queued builds. No failed-job error identified the
earlier process exit. A read-only profile restored the saved population in 2.57
seconds with a 358 MB peak; initialization took 2.66 seconds total. The worker's
PHP memory ceiling is 512 MB. A second measured shared-boundary lookup found no
newer boundary. These observations do not establish the exact prior exit cause;
live resumed execution must validate the initialization changes.
