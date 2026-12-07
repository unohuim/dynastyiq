# Verified source repair → active pregame recovery

## Files changed

- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlPregameLeagueResults.php`
- `app/Services/NhlPregameDependencies.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`
- `docs/architecture/stats/NhlPregameDependencies.yaml`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-repaired-blocker-recovery-review.md`

## Minimum coverage matrix

These are authored assertions, not execution results. No tests, lint, CI,
migrations or operational commands were run for this change.

| Category | Status | Evidence |
| --- | --- | --- |
| A — validation | COVERED | Missing/failed/stale upstream checks, actual missing exposure, active repair, date claim, inactive/superseded run and production-source rejection. Added inventory correction cases retain actual missing-task and calculation failures. |
| B — normalization | COVERED | Source mutation determines retry identity; newer routine check timestamps do not reset an unchanged failed recovery. Legacy missing mutation stamps retain one stable identity. |
| C — persistence | COVERED | Exact game reference task, retained source diagnostics/count, independent population cursor, reset comparison cursor, unaffected other-game checkpoint, actual average/rank population assertions. Inventory correction additionally covers one/multiple actual saved days, admitted references, removal of the false-failure flag and unchanged completed task/date checkpoints. |
| D — payload | COVERED | Reference task worker caption and isolated population progress use the recovered game rather than the original date cursor. |
| E — action → DB → HTTP | COVERED | `clears recovered blockers only after canonical area work and comparisons succeed`: repair POST fixture → coordinator/area execution → context/run DB assertions → workspace GET completion state. `automatically recovers an intact latest pilot falsely failed by inventory counting`: repair POST → false-failure fixture → coordinator → DB assertions → activity GET `run.status`. |
| F — asynchronous | COVERED | Publication wakes legacy manifest-free blockers, references precede components, zero allocation prevents delivery, failed references retain component blockers, completion releases cleanup. |
| G — frontend | Not applicable | No Vue/JS/CSS components or browser interactions changed. Existing activity payload shape is preserved. |

## Requirements

1. SATISFIED in authored code — Reconsider only bounded blocked games from the latest running Sep2026 workstream run, including legacy manifest-free exclusions without Hygiene opt-in.
2. SATISFIED in authored code — Require all prepared Tier 1/2 checks beyond the mutation boundary, no active source repair/import, and fresh canonical readiness before admission.
3. SATISFIED in authored code — Preserve original date-population cursors and exclusion identity; checkpoint recovered exact-cutoff team/player references separately.
4. SATISFIED in authored code — Hold component tasks until references finish; hold rankings until required components/references finish; retain peers until rankings succeed.
5. SATISFIED in authored code — Preserve source blockers/counts until context and comparisons commit; reset this game's obsolete comparison/quality cursors and refresh health after success.
6. SATISFIED in authored code — Honor pause/stop, source ownership, allocation and lease fences; do not restart unrelated games or change prediction formulas.
7. SATISFIED in authored code — Unchanged evidence cannot loop indefinitely; a real correction with newer checks permits one subsequent recovery.
8. SATISFIED — No migration, new queue, production data operation or dependency change.
9. SATISFIED in authored code — Use the actual run-day relationship count rather than a nonexistent `total_days` attribute. Recover only the exact falsely reported inventory failure after validating the current latest run, task count and absence of failed/stopped game/task records. Preserve all calculation checkpoints, intentional pause/stop and genuine failures.
10. SATISFIED in authored code — Claim eligible repaired-game references ahead of ordinary historical league backlog within the existing allocation and prerequisite fences.

## Endpoint × verb authorization/scope

No routes or authorization rules changed. These remain super-admin pilot operations;
organization/owner membership is not their scope boundary.

| Endpoint | Guest | Ordinary user | Authorized/scope evidence |
| --- | --- | --- | --- |
| POST `/admin/nhl-sat-models/pregame/repair` | Existing `blocks guests from every workspace endpoint` | Existing `blocks ordinary members from every workspace endpoint` | Existing `admits missing Train and Test repair through HTTP and reads its scoped run`; new `clears recovered blockers only after canonical area work and comparisons succeed`. |
| GET `/admin/nhl-sat-models` | Same existing endpoint matrix | Same existing endpoint matrix | New action-driven recovery completion GET; existing pilot/production identity tests. |
| GET `/admin/nhl-sat-models/pregame/activity` | Existing workspace endpoint authorization coverage | Existing workspace endpoint authorization coverage | New `reports the repaired games reference progress instead of the unrelated original date cursor`. |
| PUT `/admin/nhl-sat-models/pregame/goals` | Existing `blocks unauthenticated area allocations` | Existing `blocks ordinary members from area allocation` | Existing `persists six area allocations and exposes them through authorized HTTP`; new zero-league-allocation recovery assertion. |

Worker scope is additionally covered by `does not readmit source blockers from a
superseded pilot run`, `does not enroll supplemental production models in source
recovery`, and the inactive-run lifecycle dataset.

## Frontend checklist

Not applicable: no frontend component edits. Worker activity payload assertions
cover the existing UI contract; no new global state or DOM movement.

## Per-file test count

`tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **150 `it(...)` declarations**,
including **24 original recovery declarations and 9 inventory-correction declarations**;
parameterized lifecycle and saved-day cases expand further.
Counts are static declarations, not passed tests. Frozen time, array cache stores,
fake dispatch and blocked external HTTP keep these cases deterministic.

## Human verification

Tests were not run, as required by AGENTS.md. Suggested command for the human:

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php
```

After deployment, the existing minute coordinator can reconsider already-verified
blocked games in the active pilot run. A repaired game's exclusion disappears only
after its reference, context and comparison work succeeds; other unresolved games
remain visible. This code change does not manually resume or requeue production.
The coordinator first recovers the narrowly identified false inventory failure
when the actual task inventory is intact. A completed source repair still cannot
clear the pregame blocker until the recovered calculations succeed.
