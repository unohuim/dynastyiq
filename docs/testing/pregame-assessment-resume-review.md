# Resumable Pregame health assessment

## Files changed

- `app/Services/NhlPregameDependencies.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `config/nhl-pregame.php`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/components/TierThreePregameHygiene.test.js`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlPregameDependenciesTest.php`
- `tests/Feature/NhlSatWorkspaceTest.php`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/architecture/stats/NhlPregameDependencies.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ENUMS.md`
- This review.

## Minimum coverage matrix

COVERED denotes authored assertions, not executed test results.

| Requirement | Coverage | Evidence |
| --- | --- | --- |
| Batch and reuse repair status reads across overlapping history windows | COVERED | `batches and reuses repair status reads across history windows within one assessment delivery` |
| Checkpoint independent team/player results before whole-game completion | COVERED | `checkpoints individual entities before a game assessment has finished` |
| Keep committed parent checks after failure, expose failure on HTTP read, resume to publication | COVERED | `retains saved entity checks and exposes the failure through the health read` |
| A game change invalidates its partial parent proof | COVERED | `rejects partial entity checks when that game changes before resuming`; retained generation-race coverage |
| Unchanged completed observations survive another game's repair | COVERED | Retained `rechecks a repaired game without losing an unrelated completed observation` |
| An unrelated dirty game cannot erase current assessed-scope confirmation | COVERED | `preserves confirmation for the assessed scope while an unrelated game is rechecked` |
| Assessment labels distinguish partial scope from the full denominator | COVERED | `labels partial percentages as applying only to assessed games` |
| Retry status preserves failure/entity progress and keeps worker counts independent | COVERED | `shows saved assessment failure and partial entity progress without changing worker counts` |
| Full assessment still publishes its original coverage/result contracts | COVERED | Existing fixture publisher and workspace evidence tests retained; lifecycle-fingerprint case now permits bounded continuation |

## Numbered requirements checklist

1. SATISFIED: No per-metric repeated repair-state reads; missing keys are memoized within a delivery.
2. SATISFIED: Existing health cache stores bounded parent checkpoints; no new tables or migrations.
3. SATISFIED: Parent checkpoints are token-bound and discarded on source/generation races.
4. SATISFIED: Default sixteen new parents per delivery, clamped to 1–32; yield between parents after fifteen seconds, using the test-controlled application clock.
5. SATISFIED: Preserve existing queue, claim, source ownership and quality semantics; no weaker confirmation rule.
6. SATISFIED: Partial area percentages explicitly refer to assessed games; whole-inventory headline percentages remain unavailable until finished.
7. SATISFIED: Failed assessments retain current entity progress and a last-failure timestamp through retries.
8. SATISFIED: Fixed-height status row; no new timers, global state or shifting feed messages.
9. SATISFIED: No prediction-formula, partner API, dependency or production-data change.
10. SATISFIED: Tests, lint, builds, imports, queues, scripts and migrations were not run.

## Endpoint × verb authorization/scope

No route, request contract or authorization branch changes.

| Surface | Guest | Ordinary member | Authorized super-admin | Scope |
| --- | --- | --- | --- | --- |
| Existing Pregame health GET | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | `retains saved entity checks and exposes the failure through the health read` | `retains older published Pregame evidence while resolving the Tier 1 scope through metadata` |
| Existing explicit health refresh POST | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | `accepts an explicit super admin health refresh without building context` | `refuses to refresh health for a missing pilot`; `refuses to refresh health when the pilot selector is ambiguous` |

No organization/owner scope applies to this global super-admin workspace. No partner API endpoint is modified.

## Frontend component checklist

- Partial and unavailable assessments remain distinct.
- Failure-to-queued transition preserves the failure timestamp.
- Entity progress does not add an executing worker.
- Existing refresh emits its existing action; no additional timer or mutation.
- Assessment status has fixed height and clipped/truncated text rather than changing layout height.
- Index forwards the existing health snapshot to the component.
- Component fixtures remain deterministic; supplied timestamps require no real clock or network.

## Per-file test count

Counts are `it(...)` declarations before dataset expansion:

- `tests/Feature/NhlSatWorkspaceTest.php`: 165.
- `tests/Feature/NhlPregameDependenciesTest.php`: 51.
- `resources/js/components/TierThreePregameHygiene.test.js`: 97.

## Verification

`git diff --check` passed. No test, lint, build or operational command was executed. Suggested human-run backend check:

```sh
php artisan test tests/Feature/NhlPregameDependenciesTest.php tests/Feature/NhlSatWorkspaceTest.php
```

Frontend coverage is in the existing TierThreePregameHygiene component suite. No production cache purge, repair restart or worker operation was performed. Actual production assessment throughput remains unmeasured by this change's static verification.
