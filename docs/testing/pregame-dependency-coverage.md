# Pregame dependency confirmation and repair feedback

## Files changed

Production: `app/Services/NhlPregameDependencies.php`,
`app/Services/NhlPregameContextBuilder.php`, `app/Services/NhlPregameHygiene.php`,
`app/Services/NhlPregameLeagueResults.php`, `app/Services/NhlPregameWorkstreams.php`,
`app/Services/NhlSatPregameWorkspace.php`, `app/Services/NhlTierOneHealth.php`,
`app/Services/NhlTierOneMonitoring.php`, `app/Services/NhlTierTwoFactHealth.php`,
`resources/js/components/TierThreePregameHygiene.vue`,
`database/migrations/2026_12_03_000002_create_nhl_pregame_dependency_manifests_table.php`.

The compact-summary follow-up changes only `TierThreePregameHygiene.vue`,
`resources/js/pages/Admin/SatModels/Index.vue`, their component tests and UI
documentation. It replaces overview prose with percentages, checked games,
worker count and an actionable participant-issue count. No backend calculations,
payloads, worker controls or schema change in that follow-up.

Tests: the files in the count report below. Canonical contract:
`docs/architecture/stats/NhlPregameDependencies.yaml`, with updates to the hygiene
and Tier One/Two architecture files, `docs/ENUMS.md`, `docs/DB_SCHEMA.md` and the
derived architecture inventory. This document records authored coverage; it does
not claim that tests executed or passed.

## Minimum coverage matrix

| ID | Category | Authored coverage | Status |
| --- | --- | --- | --- |
| A | Validation | Existing guarded area action, complete six-area allocations, paused sources | COVERED |
| B | Defaults | Unknown lineage, old summaries, empty captured histories, unsupported arithmetic | COVERED |
| C | Persistence | Compact dictionary/windows; idempotent upserts; owner/cutoff signatures; partial writes; source invalidation; pending-token preservation | COVERED |
| D | Payload | Calculation-checked versus confirmed; exact tier/source/game; legacy confirmation withdrawal; unknown league peers | COVERED |
| E | HTTP read | Explicit hygiene action → persisted opt-in → background lineage → authorized health GET | COVERED |
| F | Async | Coalesced exact-game requests; Pause; priority/fairness; mutation/check fencing; verified-source recalculation eligibility | COVERED |
| G | Frontend | Expanded dependencies, priority and paused explanations; unchanged confirmation header; no repair action for unknown/blocked proof | COVERED |

## Requirements checklist

1. SAT confirmation requires relevant strength facts, without unrelated arenas:
   SATISFIED — `requires strength summaries for strength specific player rates`,
   `does not require arenas to verify shot attempts`.
2. Arithmetic proof remains distinct from source proof: SATISFIED —
   `reports arithmetic checks separately from dependency confirmation`.
3. Legacy values survive with confirmation pending: SATISFIED —
   `keeps reconstructed lineage pending instead of certifying old values`,
   `retains stored completeness while withdrawing legacy confirmation claims`.
4. Source changes and stale checks cannot certify prior calculations: SATISFIED —
   `rejects a source check older than a known mutation`,
   `requires recalculation after a source change even when repaired sources pass`.
5. Repeated requests preserve in-flight versions: SATISFIED —
   `does not regenerate a pending token for repeated findings`,
   `does not clear a new source change arriving during a priority check`.
6. Recent/high-impact requests retain regular checking turns: SATISFIED —
   `prioritizes demands for more recent target windows`,
   `uses blocked window counts to break equal recency priorities`,
   `reserves every fifth page for the ordinary sweep`.
7. Paused sources stay paused and failed sources stay blocked: SATISFIED —
   `does not silently enable a paused source to satisfy a dependency`,
   `keeps failed upstream checks blocked`.
8. League values require actual peer lineage: SATISFIED —
   `does not certify league references from the target player proof alone`,
   `retains the original calculation time when unchanged league peers are reused`,
   `does not invent lineage for reused peers absent from the original capture`.
9. Statistical values and supplemental ownership are preserved: SATISFIED —
   `stores only metadata without creating canonical statistical rows`,
   `does not enroll a production model through hygiene controls`.
10. Health reads expose the action's prepared evidence: SATISFIED —
    `exposes dependency confirmation after an explicit hygiene action and background assessment`.

## Endpoint × verb authorization/scope matrix

No routes, permissions, partner endpoints or tenant boundaries are added.
Dependency processing runs inside the existing super-admin workspace workflow.

| Endpoint / verb | Guest | Ordinary member | Super-admin / pilot | Other model / tenant |
| --- | --- | --- | --- | --- |
| Pregame goals PUT | `blocks unauthenticated area allocations` | `blocks ordinary members from area allocation` | `exposes dependency confirmation after an explicit hygiene action and background assessment` | `does not enroll a production model through hygiene controls`; organization scope is inapplicable to shared NHL facts |
| Pregame health GET / workspace GET | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | `publishes prepared hygiene metric families with windows and strengths` | `preserves production model state when pilot allocation is changed`; shared inventory ownership retained |

## Frontend component checklist

- State changes and expanded DOM are asserted: COVERED.
- Exact source/game and paused-source action are visible: COVERED.
- Blocked or unknown dependencies do not offer a misleading value repair: COVERED.
- Existing headers and disclosure state survive quiet updates: retained component coverage.
- External network, uncontrolled time and randomness: none used by new tests.
- No global application state, overlays or below-progress-bar status rows added.
- Compact summary percentages, genuine zero versus unknown, partial assessment,
  checked counts, active/unknown workers, participant inspection, Waiting status
  and removal of operational paragraphs: COVERED in the two Vue test files.

## Per-file test count report

| File | `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlPregameDependenciesTest.php` | 47 |
| `tests/Feature/NhlSatWorkspaceTest.php` | 155 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 116 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 44 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 189 |

All changed test files exceed twenty declarations. These are authored coverage
counts, not execution results. Tests, lint/build, migrations and production
operations were not run. `git diff --check` is the permitted whitespace check.

## Operator commands

Migration required before dependency persistence can operate:

```bash
php artisan migrate
```

Suggested checks for the human to run:

```bash
php artisan test tests/Feature/NhlPregameDependenciesTest.php tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Unit/NhlPregameHygieneTest.php
npx vitest run resources/js/components/TierThreePregameHygiene.test.js
```

After migration, Refresh assessment prepares bounded dependency metadata through
existing background health jobs. Existing snapshots, legacy run checkpoints and
paused controls remain. Missing historical or reused-peer proof remains visibly
unconfirmed until matching canonical calculation evidence is available.
