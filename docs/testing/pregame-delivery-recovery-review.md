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
| Matchup finalization avoids unrelated history loads | COVERED — finishes matchup summaries without restoring or rewriting completed player checkpoints |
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
8. VERIFIED operationally: both servers deployed the implementation; selected tasks 12925 and 13075 published, and all five Jan 1 game inputs passed the canonical read-only consumer check.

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
| NhlPreparedPredictionInputsTest.php | 222 | 294 |
| NhlPregameEngineInputsTest.php | 39 | 39 |
| NhlPregameParticipantRepairTest.php | 33 | 33 |
| NhlGamePredictionAutomationTest.php | 75 | 89 |
| NhlCustomGamePredictionTest.php (unchanged) | 187 | 231 |
| NhlPreparedSourceRepairPriorityTest.php (unchanged) | 64 | 74 |

## Checks actually run

- PHP syntax checks passed for the four modified PHP job/service files.
- Scoped `git diff --check` passed.
- Initial six-suite run: **754 passed, 2,623 assertions**.
- Follow-up continuation/recovery run: **759 passed, 2,640 assertions**.
- Matchup finalization run: **760 passed, 2,646 assertions**.
- Final JUnit: `/tmp/diq-light-matchup-final.xml`.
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
newer boundary. The subsequent live checks below established the exit cause.

## Live follow-up and frozen-prefix regression

Both servers deployed generation recovery. The minute-level watchdog admitted
both selected replacements automatically. Their recorded generations/starts
were visible while the original fitted reference and six finished population
checkpoints/source identities remained unchanged. The worker daemon then
confirmed PHP's 512 MB memory exhaustion in component decoding; the processes
exited before their page committed.

A read-only comparison found 4,577 retained games versus 4,585 current source
games, with eleven mismatching hashes inside the retained non-Train prefix.
The new population had retained accumulated history without inheriting that
population's frozen source snapshot. Reconciliation consequently attempted a
rewind and another fitted-state load. Continuations now copy the compatible
predecessor's source snapshot through the existing integrity-checked component
store before source reconciliation. Published data is unchanged; explicit
correction passes remain separate. Default durable history pages consume one
complete game boundary to bound decoded game facts without changing arithmetic
or preparation identity.

Added regressions cover a later cutoff after an older live correction (no
history replay or raw reread), explicit historical-refresh exclusion, explicit
stopped-build retry with preserved cursor, required retry IDs, and exclusion of
unrelated failures. All six suites pass after these changes. Live publication
was verified as recorded below.

Both selected tasks subsequently committed all 4,585 historical games, with zero
history replays, fit rebuilds or pending sources. The original fitted reference
and all six finished population checkpoints remained unchanged. Matchup pages
now read the saved completion marker and existing team facts without decoding
or rewriting unrelated player checkpoint components. Source, definition and
delivery-generation publication checks remain enforced. The canonical team-form
calculator and the waiting-child publication pathway are unchanged.

## Final production verification

At Jan 1, 2027, 10:00 a.m. America/Toronto, both selected tasks were prepared
with all 32 team summaries published and no pending sources or errors. Both
servers had deployed implementation commit `0fd51d4a`. Read-only comparison
against the pre-recovery baseline confirmed the original fitted reference and
six completed historical populations retained their identities and checkpoint
hashes.

The canonical `NhlPregameEngineInputs::read` call, with notifications disabled,
succeeded for games 2026020650 through 2026020654. Each returned Jan 1 context,
`context_refresh_needed = false`, `days_away = 0`, population 13075, and 18
skaters per side. This verifies usable saved engine inputs, not a claim that a
new prediction was manually requested or that all historical hygiene findings
are resolved. Recovery left old reservations and uniqueness keys untouched.
