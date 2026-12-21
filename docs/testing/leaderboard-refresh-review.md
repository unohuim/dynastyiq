# Completed-game leaderboard refresh review

## Files changed

- `app/Console/Commands/RefreshNhlStatsCacheCommand.php`
- `app/Events/NhlSeasonStatsSynced.php`
- `app/Jobs/RefreshNhlStatsDashboardJob.php`
- `app/Listeners/QueueNhlStatsDashboardRefresh.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/SumNhlSeasonStats.php`
- `config/horizon.php`
- `tests/Feature/NhlStatsDashboardTest.php`
- `docs/architecture/stats/NhlStatsCacheRefresh.yaml`
- `docs/architecture/application/LaravelApplicationShell.yaml`
- `docs/architecture/imports/NhlPredictionSeasonSatScoring.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- This review.

## Minimum coverage matrix

Coverage below means assertions are authored, not that tests have passed. Tests and
CI were not executed because AGENTS.md reserves execution for the human.

| Requirement | Coverage | Regression cases |
| --- | --- | --- |
| Stop individual source-change refreshes | COVERED | `does not queue dashboard preparation when ratings or imported player histories change`; `ignores already serialized generic source-change deliveries` |
| Require finished games with both teams summarized | COVERED | `does not admit automatic refreshes before player summaries exist`; `requires summaries for both participating teams`; `does not admit a game that has not finished`; `admits completed game states with rolled-up summaries` |
| One automatic admission per game across repeated rollups | COVERED | `coalesces repeated queued refreshes for the same public season and view`; `retains admission receipts after the former uniqueness expiry`; `keeps admission receipts scoped to the source season` |
| Combine games arriving in one rollup | COVERED | `combines newly completed games from one rollup into one publication set` |
| Preserve later games while an earlier refresh is pending | COVERED | `admits a later game while preserving the earlier game receipt`; `allows a later completed game its own queued publisher identity` |
| Honor the rollup's recorded completion boundary | COVERED | `does not admit newer games outside a delayed rollup boundary`; `does not replace an explicitly empty completed-game boundary with current games`; `preserves rollup boundaries through queued event serialization` |
| Retain uniqueness through all continuation pages | COVERED | `retains duplicate protection until the complete publisher finishes`; existing resumable Leaders preparation tests |
| Keep explicit corrections/manual preparation available | COVERED | `leaves explicit refreshes available after a game has already been admitted`; existing tracked batch, command and following-season cases |
| Do not acknowledge failed admission | COVERED | `does not record a receipt when preparation dispatch fails` |
| Preserve automatic sync/goalie completion and errors | COVERED | `finishes automatic repeated-rollup bookkeeping without new publishers`; `keeps repeated automatic rollups waiting for independent goalie preparation`; `preserves failed automatic rollups instead of reporting them successful` |
| Isolate listener, jobs and batch routing | COVERED | Updated season-event, per-view, public-report, tracked batch, serialization and command cases; `provides two dedicated leaderboard workers without reducing prediction capacity` |
| Preserve prepared data and public HTTP reads | COVERED | Existing `publishes fresh public facts under the existing season and view key`; `publishes complete report slices and serves the prepared table through HTTP`; retained-cache failure tests |

## Requirements checklist

1. SATISFIED in code: generic stats/SAT/player-history updates no longer dispatch
   dashboard refreshes. Existing non-dashboard listeners remain registered.
2. SATISFIED in code: automatic completed-game rollups use retained, season-scoped
   game receipts. Several new games in one rollup share a publication set.
3. SATISFIED in code: later game identities permit a follow-up publication, while
   the same game's unbatched publisher retains uniqueness across continuations.
4. SATISFIED in code: listeners, publishers and explicit refresh batches use
   `leaderboard`; Horizon config adds two workers and retains 25 for projections.
5. SATISFIED in code: explicit administrative and command refreshes remain
   available; automatic no-change rollups do not create empty batches.
6. SATISFIED in scope: no prediction formula, API payload, database schema,
   dependencies, external data or production queue contents were changed.
7. SATISFIED for authoring: fixed clock, local array cache, existing Bus/Queue
   fakes and blocked external HTTP. No new global helpers or frontend state.
8. NOT EXECUTED: runtime regression suite, worker startup, queue draining and
   production deployment verification remain for human execution/review.

## Endpoint × verb authorization/scope checklist

Not applicable: no endpoint, verb, authorization rule, organization scope or
partner payload changed. Existing public stats HTTP publication/read assertions
remain in the modified suite.

## Frontend component checklist

Not applicable: no frontend files or interactive behavior changed.

## Per-file test count

`tests/Feature/NhlStatsDashboardTest.php`: 182 `it(...)` declarations, including
21 new declarations. Dataset expansion produces additional executed cases.
The file exceeds the required minimum of 20 declarations.

## Checks and operational boundary

PHP syntax checks and `git diff --check` were run. Pest, CI, build, imports,
scheduler, queue, migration and worker commands were not run.

Suggested human regression command:

```sh
php artisan test tests/Feature/NhlStatsDashboardTest.php
```

No migration is required. Use the normal deployment/configuration and graceful
Horizon replacement workflow on the worker server for the new supervisor to be
loaded. No worker operations were performed in this change.

Previously serialized dashboard jobs remain on their original queue. Their
removal or relocation requires a separate production-specific plan and approval;
this code change does not drain or cancel them. Completed-game receipts are
retained shared-cache data, so clearing shared cache permits a replacement
publication set for existing completed games. Source corrections and model
re-evaluation without newly completed games require an explicit stats refresh.
