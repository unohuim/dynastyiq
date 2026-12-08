# Queued prediction recovery review

## Files changed

- `app/Services/NhlGamePredictionHistory.php`
- `tests/Feature/NhlIndependentGamePredictionActivityTest.php`
- `docs/architecture/stats/NhlGamePredictionHistory.yaml`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/prediction-queued-recovery-review.md`

Recovery now requires running status, a recorded ownership token, an expired claim
and the existing five-minute stale heartbeat. Queue waits consume no recovery
budget, including continuations and later requests waiting behind the same game.
Already committed same-run revisions still reconcile before recovery decisions.
The existing three-recovery limit remains for genuinely abandoned executions.

## Minimum coverage matrix

Coverage labels refer to authored tests, not executed results.

| Requirement | Coverage | Test name |
| --- | --- | --- |
| Never-started queued work survives repeated scans | COVERED | leaves never started work queued through repeated stale recovery scans |
| Released checkpoint continuation survives queue wait | COVERED | preserves a released checkpoint while its continuation waits for a worker |
| Queued replacement does not exhaust recovery budget | COVERED | does not exhaust a recovered item while its replacement is still queued |
| Unexpired ownership is not recovered | COVERED | does not replace an unexpired worker claim even with a stale heartbeat |
| Recorded ownership required | COVERED | does not invent worker recovery for running work without a recorded claim |
| Recorded claim expiry required | COVERED | requires a recorded claim expiry before treating running work as abandoned |
| Overlapping manual HTTP admissions remain queued then publish separate revisions | COVERED | keeps a later manual request queued behind its game then allows it to publish |
| Expired worker is fenced and redispatched once | COVERED | recovers an abandoned item with a new fenced generation; does not repeat recovery admission for the same stale observation |
| Actual exhausted recovery releases lineup protection | COVERED | finishes exhausted abandoned work and unlocks its lineup |
| Existing checkpoint survives recovery | COVERED | preserves the checkpoint when recovery fences its worker delivery |
| Committed revision reconciles before recovery limit, including queued work | COVERED | recovers a committed revision before applying the abandoned recovery limit |
| Obsolete workers cannot publish or terminate replacement | COVERED | rejects publication from a replaced claim without archiving a prediction; refuses terminal updates carrying an obsolete generation or ownership token |

Three existing abandonment cases now claim a worker before simulating its death;
they no longer model an unstarted queue wait as a failed execution.

## Requirements checklist

1. SATISFIED in code: only expired, stale running claims consume recovery budget.
2. SATISFIED in code: queued attempts retain generation, status, counters and checkpoint.
3. SATISFIED in code: saved-revision reconciliation and actual abandoned-worker fencing remain intact.
4. SATISFIED in authored coverage: overlapping request admission → database state → admin HTTP read → separate later publication is exercised with frozen time and fake dispatch.
5. SATISFIED in scope: no prediction math, timeout, queue configuration or database schema changes.
6. SATISFIED in operational scope: no production writes, retries, cancellations or worker operations performed. Historical failed records are not rewritten.

## Endpoint × verb authorization/scope matrix

Routes and permissions are unchanged. Retained tests cover the affected admin read
and manual admission; recovery uses the existing internal scheduled pathway.

| Endpoint / verb | Guest | Non-admin | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/game-predictions` | blocks guest reads of prediction activity | blocks non-admin reads of prediction activity | keeps a later manual request queued behind its game then allows it to publish |
| POST `/admin/game-predictions/runs` | blocks guest prediction admission | blocks non-admin prediction admission | keeps a later manual request queued behind its game then allows it to publish |

Partner token scopes and organization ownership: not applicable to these unchanged
super-admin operational routes. No partner endpoint changes.

## Frontend component checklist

Not applicable: no frontend files changed. Existing admin HTTP payload tests assert
queued/completed status, counters, revision identity and lineup protection.

## Per-file test count

`tests/Feature/NhlIndependentGamePredictionActivityTest.php`: **51** direct `it(...)`
declarations, including seven new regression cases. Three existing cases updated.
Dataset expansions are not counted separately.

## Verification performed

- Manual review of recovery, claim, progress, publication and admin read paths.
- `git diff --check`.
- Direct Pest declaration count with `rg`.

No tests, lint, builds, scripts, migrations or operational commands were run.
Human verification command:

```sh
php artisan test tests/Feature/NhlIndependentGamePredictionActivityTest.php
```

No migration is required. Deploying the code does not retry or relabel the attempts
already failed by the previous recovery behavior.
