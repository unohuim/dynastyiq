# Source repair versus pregame progress: UI review

## Files changed

- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/components/TierThreePregameHygiene.test.js`
- `docs/UI_DESIGN.md`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md` (derived summary)
- `docs/testing/pregame-repair-progress-review.md` (supersession notice)
- `docs/testing/pregame-repair-stage-clarity-review.md`

## Minimum coverage matrix

COVERED denotes authored assertions, not executed results.

| Behavior | Coverage | Test |
| --- | --- | --- |
| Source/fact success leaves open repairs before context completion | COVERED | `moves source-passed repairs out of open repairs before pregame finishes` |
| History is collapsed by default and remains inspectable | COVERED | `moves completed source and pregame repairs into collapsed history`; `retains completed-history disclosure during quiet repair refreshes` |
| Pending/blocked context does not keep a source repair open | COVERED | `keeps a blocked pregame separate from completed source repair history` |
| History opens matching Tier 3 progress without starting work | COVERED | `moves source-passed repairs out of open repairs before pregame finishes` |
| Current failed check replaces stale original problem | COVERED | `shows a stopped repairs current failed check and opens that dataset directly` |
| Actual Tier 1 blocker opens instead of original Tier 2 request | COVERED | `opens the actual stopped source check rather than the original on-ice request` |
| Real execution error retained | COVERED | `retains a real repair execution error instead of replacing it with generic guidance` |
| Progress appears beside the exact Tier 3 blocker | COVERED | `shows pending pregame progress beside the blocker after source checks pass` |
| Reference completion transitions to context saving | COVERED | `shows the context saving step after repaired references are ready` |
| Source success never removes a blocker or changes its count | COVERED | `retains the saved blocker while pregame completion awaits its assessment` |
| Different game/run evidence excluded | COVERED | `does not attach another games repair progress to a blocker`; `withholds another runs pregame phase from the current blocker worker` |
| Incomplete source checks never labelled passed | COVERED | `does not describe source checks as passed while their repair still needs attention` |
| Explicit navigation preserves area and selected worker scope | COVERED | `opens a requested game within its existing blocker area without starting work` |
| Paused/blocked/unavailable context stays explicit | COVERED | Parameterized `keeps paused blocked and unavailable pregame status explicit beside source success` |

## Requirements checklist

1. Open Game Repairs means unfinished source/fact repair only — SATISFIED by implementation and component assertions.
2. Successful source/fact work enters collapsed history independently of Tier 3 — SATISFIED.
3. Remaining context progress is shown with its blocker and reachable from history — SATISFIED.
4. Stopped repairs show current cause, failed-check count and inspection action — SATISFIED.
5. Preserve actual execution errors and avoid progress bars on stopped checks — SATISFIED.
6. Keep game/run identity, unknown evidence and authoritative blocker clearance — SATISFIED.
7. Preserve compact layout, reserved status height, quiet polling and reduced-motion navigation — SATISFIED by diff review and component contracts.
8. No new backend endpoint, schema, queue, retry or prediction behavior — SATISFIED. No migration required.
9. Test execution remains with the human — SATISFIED; tests/builds/lint not run.

## Endpoint × verb authorization/scope

No endpoint or authorization changes. New controls perform existing read-only
navigation. Confirmed Repair remains a separate existing action. NHL facts are
global super-admin data; organization/owner tenancy is not applicable.

| Existing read | Guest | Ordinary member | Allowed/scoped |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts/game-repairs` | `requires authentication to read game repairs` | `denies ordinary users access to the repair list` | Existing request→DB→HTTP regression `returns source verification and pregame completion as independent repair states`; new component history transition assertion |
| GET `/admin/nhl-game-imports/facts` | `does not allow guests to read focused fact findings` | `does not allow ordinary members to read focused fact findings` | `retains a focused game after an authorized checker action without changing the season denominator`; new stopped-check navigation asserts game/dataset and absence of unrelated original player/event filters |
| GET `/admin/nhl-game-imports/sources` | `blocks guests from each source health endpoint` | `blocks ordinary members from each source health endpoint` | Existing `focuses saved source findings on the requested game without reducing the season summary`; new source-check navigation asserts exact game/source |

Existing database/request/read contracts remain unchanged. No backend test files
changed; the new requirements are frontend state, rendered text and navigation.

## Frontend component checklist

- COVERED: active source repair → collapsed completed source history, while context remains pending.
- COVERED: history → exact Tier 3 blocker disclosure, with no POST or work dispatch.
- COVERED: failed check → correct source/fact inspector; original unrelated player/event filters omitted.
- COVERED: context phases, saved timestamps, unknown/paused/blocked and changed-worker states.
- COVERED: completion never mutates saved blocker counts or hides unresolved value findings.
- Existing fake timers, mocked HTTP/Inertia and per-test DOM cleanup retained.
- Reserved inline progress height and existing reduced-motion/quiet-refresh behavior retained.

## Per-file test declaration counts

- `resources/js/pages/Admin/SatModels/Index.test.js`: 216 direct `it(...)` declarations.
- `resources/js/components/TierThreePregameHygiene.test.js`: 77 direct `it(...)` declarations plus 2 `it.each(...)` declarations.

Both exceed the minimum 20. Datasets expand at execution time.

## Checks actually performed

Static source/diff review and `git diff --check` only. No tests, builds, lint,
imports, queue operations or production writes performed.

Human command, not executed by Codex:

```sh
npm test -- --run resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
```
