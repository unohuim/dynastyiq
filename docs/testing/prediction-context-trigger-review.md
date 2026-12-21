# Pregame readiness trigger coordination review

## Files changed

- `app/Events/NhlPregameContextDayCompleted.php`
- `app/Listeners/QueueNhlGamePredictions.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `app/Services/ScheduledProcessManager.php`
- `tests/Feature/NhlGamePredictionAutomationTest.php`
- `docs/architecture/application/ScheduledProcessManager.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- This review.

## Minimum coverage matrix

Authored coverage is not an execution result. No tests or CI were run.

| Requirement | Coverage | Regression cases |
| --- | --- | --- |
| Coalesce before queue publication | COVERED | `coalesces repeated readiness notices before they enter the queue`; `keeps the pending trigger guard longer than one retry interval` |
| Preserve model/build identity | COVERED | `scopes readiness admission separately for later builds and other models`; existing current-model/date rejection cases |
| Respect disabled mode and durable deduplication | COVERED | `does not reserve a trigger while automation is disabled`; `uses durable handled evidence even if the queue guard is absent`; existing disabled/time-mode cases |
| Consume fully covered queued/running requests | COVERED | `treats existing durable predictions as covering the readiness request`; `finishes a covered listener without releasing it for another retry` |
| Avoid expensive reads for covered requests | COVERED | `acknowledges covered requests without reading expensive readiness tables` |
| Do not mistake partial or terminal work for active coverage | COVERED | `does not consider a partial active slate fully covered`; `does not use completed or failed attempts as active prediction coverage` |
| Check readiness outside the scheduling transaction | COVERED | `performs context readiness checks outside the scheduling transaction` |
| Yield competing admission without row-lock waiting | COVERED | `yields competing event admission without waiting on the scheduling row` |
| Permit later valid readiness after an early incomplete notice | COVERED | `permits a later readiness notice after an early one lacked current snapshots` |
| Release a failed queue-publication reservation | COVERED | `releases readiness admission when queue publication throws` |
| Retain one genuine uncovered retry and existing admission protections | COVERED | Existing `retries busy event work without marking its context event consumed`; `releases a busy event listener and stops retrying when its date expires`; manual/API overlap cases |
| Retain operational writes and public reads | COVERED | Existing `queues the current engine on projections and exposes its automatic run through HTTP`; settings PUT/DB/GET cases |

## Requirements checklist

1. SATISFIED in code: queue admission uses an atomic model/build/date guard and
   retained handled markers. The guard expires at the local game day's end.
2. SATISFIED in code: a fully covered request finishes without requeuing or
   creating another run. Coverage requires an active durable item for every
   upcoming game, not an active parent status alone.
3. SATISFIED in code: covered acknowledgements do not invent a dispatch timestamp.
4. SATISFIED in code: expensive readiness/history queries execute before the
   scheduling row is locked. A nonblocking shared-cache lease serializes only
   competing event admission; real game calculations retain their own workers.
5. SATISFIED in code: incomplete readiness, mode changes, current-version checks,
   API writer leases, stable game-lock ordering and publication error recovery
   retain their existing protections. One uncovered pending request may retry.
6. SATISFIED in scope: no formula, model selection, confidence calculation, API
   payload, database schema, dependency or worker allocation changes.
7. SATISFIED for authoring: deterministic Pest, fixed time, array cache, queue/bus
   fakes and blocked external HTTP. No new global helpers or frontend state.
8. NOT EXECUTED: runtime test and CI validation. The human retains execution.

## Endpoint × verb authorization/scope checklist

No endpoint, permission or organization-scope behavior changed. Existing coverage:

| Endpoint | Verb | Guest | Ordinary member | Super admin |
| --- | --- | --- | --- | --- |
| `/admin/game-predictions/automation` | GET | `denies guests each automation endpoint` | `denies ordinary members each automation endpoint` | `reads disabled six AM daily defaults without creating a schedule` |
| `/admin/game-predictions/automation` | PUT | `denies guests each automation endpoint` | `denies ordinary members each automation endpoint` | `saves timing through HTTP and reads the same persisted settings without starting work` |

Organization/owner scope is not applicable to this global super-admin automation.

## Frontend checklist

Not applicable: no frontend files or component state changed.

## Per-file test counts

`tests/Feature/NhlGamePredictionAutomationTest.php`: 73 `it(...)` declarations,
including 14 new declarations. Dataset expansion adds executed cases. The file
exceeds the required minimum of 20 declarations. Existing unrelated weekly tests
and their existing helper remain unchanged.

## Checks and production scope

PHP syntax and `git diff --check` are the only code checks run. No tests, CI,
builds, imports, schedulers, migrations or worker commands were run.

Suggested human test command:

```sh
php artisan test tests/Feature/NhlGamePredictionAutomationTest.php
```

No migration is required. Production cleanup was separately approved for waiting
and delayed `QueueNhlGamePredictions` listeners matching pregame build 516, model
2 and game date 2026-12-21. Actual prediction jobs, other event identities and all
reserved/executing jobs are excluded. Cleanup must validate the exact class and
serialized event identifiers before removing each queue entry, then verify
prediction progress read-only. It does not cancel database sessions, restart
workers, rewrite run status, or trigger new predictions.
