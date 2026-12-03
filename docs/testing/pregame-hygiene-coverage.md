# Tier 3 — Pregame Hygiene

## Files changed

Production: `app/Services/NhlPregameHygiene.php`,
`app/Services/NhlSatPregameWorkspace.php`, `app/Services/NhlPregameWorkstreams.php`,
`app/Services/NhlPregameContextOrchestrator.php`,
`app/Http/Controllers/Admin/NhlSatWorkspaceController.php`,
`resources/js/components/TierThreePregameHygiene.vue`,
`resources/js/components/TierOneSourceAccordion.vue`,
`resources/js/components/TierOneMonitorControl.vue`,
`resources/js/pages/Admin/SatModels/Index.vue`.

Tests: the six files in the count report below. Canonical documentation:
`docs/architecture/stats/NhlPregameHygiene.yaml`,
`docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`,
`docs/architecture/admin/NhlSatWorkspace.yaml`, `docs/ENUMS.md`,
`docs/UI_DESIGN.md`, and derived `docs/ARCHITECTURE_INVENTORY.md`.

## Minimum coverage matrix

| ID | Category | Authored coverage |
| --- | --- | --- |
| A | Validation | Existing allocation bounds; malformed hygiene flag; stale timestamp; mixed repair scopes; supplemental candidate rejection |
| B | Defaults | Unknown/unassessed health; unsupported dimensions; legitimate empty history and zero exposure; twelve-slot explicit Play all; normal allocations stay outside hygiene |
| C | Persistence | Opt-in and limits in existing tables/config; paused allocations; unchanged statistical model timestamp; exact-game repair flags and retained source ownership |
| D | Payload | Six areas; family/window/strength counts; unsupported values; original source/game IDs; partial assessment and unchanged stored headline |
| E | HTTP read | Allocation action → DB assertions → activity GET; scoped repair action → saved run → activity GET; worker-prepared metric evidence → health GET |
| F | Async | Existing coordinator/health jobs; no synchronous calculation in controls; bounded newest-first repair admission, cooldown and three-attempt cap; zero allocations admit no repair |
| G | Frontend | Three tier layout; mobile collapse persistence; local family disclosures/filters; explicit allocation and confirmed repair events; source blockers; lazy details; actual/unknown activity; shared control semantics |

## Requirements checklist

1. Replace three visible boxes with Tier 3 while retaining internal compatibility:
   `replaces the three old boxes with one hygiene tier while retaining the stored headline`.
2. Expose metric families/window/strength dimensions:
   `publishes prepared hygiene metric families with windows and strengths` and
   `shows metric window and strength cells`.
3. Verify supported stored-value arithmetic without rewriting statistics:
   `detects incorrect stored pregame rate arithmetic without rewriting the value`
   and the unit arithmetic/bounds cases.
4. Preserve unknown/unsupported values and valid zero exposure:
   unit `allows an explicitly empty historical window`, `allows a null shooting rate with zero shots`,
   `marks unsupported builder values unavailable without creating repair candidates`,
   `withholds global coverage when expected participants are unverified`.
5. Persist explicit Play/Pause and read live status:
   `persists hygiene opt in and reads its allocations through the activity endpoint`,
   `pauses every hygiene area by assigning zero while retaining enrollment`,
   `does not create a new statistical model revision for hygiene allocation`.
6. Prioritize recent eligible work and bound repair admission:
   `claims newest completed dates first only for hygiene runs`,
   `selects at most ten newest pilot hygiene repairs from prepared evidence`,
   `does not repeat a hygiene repair within its cooldown`,
   `caps repeated automatic hygiene repairs at three for one source generation`.
7. Preserve pilot ownership, assessment identity and explicit game scope:
   `accepts a game bound hygiene repair only from the matching published assessment`,
   `rejects stale hygiene repair evidence`,
   `rejects a supplemental model candidate from pilot hygiene repair`.
8. Read prepared health without repeating source work or replacing the screen:
   `reuses prepared source evidence rather than raw integrity audits in hygiene mode`,
   `serves a newer partial hygiene assessment without replacing the saved headline`,
   `does not render detailed cells until a family is expanded`.

## Endpoint × verb auth/scope matrix

| Endpoint | Guest denied | Ordinary member denied | Authorized / scope |
| --- | --- | --- | --- |
| PUT `/admin/nhl-sat-models/pregame/goals` | `blocks unauthenticated area allocations` | `blocks ordinary members from area allocation` | `persists hygiene opt in and reads its allocations through the activity endpoint`; `does not enroll a production model through hygiene controls` |
| POST `/admin/nhl-sat-models/pregame/repair` | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | `accepts a game bound hygiene repair only from the matching published assessment`; stale/mixed/supplemental rejection cases |
| GET `/admin/nhl-sat-models/pregame/health` | Same workspace guest matrix | Same workspace member matrix | `serves a newer partial hygiene assessment without replacing the saved headline` |
| GET `/admin/nhl-sat-models/pregame/activity` | Same workspace guest matrix | Same workspace member matrix | Allocation/repair action → DB → activity-read cases above |

These remain shared super-admin maintenance routes, with no new tenant surface.
No partner API, production model, prediction equation, physical worker provisioning,
or raw-import permission is changed.

## Frontend contract checklist

- Local Vue state; no global JavaScript store, timers or network in the new component.
- Retained disclosure/filter choices; accessible controls, inert closed regions and reduced-motion classes.
- Detailed cells mount only after explicit family expansion; reserved worker/error regions avoid feed-driven layout growth.
- Missing proof stays distinct from errors; unsupported metrics cannot offer a rebuild; supplemental findings identify their owner.
- Explicit action events cover Play/Pause, allocations, assessment, fact inspection and repair confirmation.
- Existing shared accordion/control defaults remain compatible; hygiene counters explicitly use checks.

## Per-file explicit test counts

| File | `it(...)` cases |
| --- | ---: |
| `tests/Unit/NhlPregameHygieneTest.php` | 28 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 116 |
| `tests/Feature/NhlSatWorkspaceTest.php` | 153 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 32 |
| `resources/js/components/TierOneSourceAccordion.test.js` | 54 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 188 |

Tests/build/CI were not run under repository execution policy. Coverage above
describes authored assertions, not passing executions. Human validation remains
outstanding. PHP fixtures retain controlled clocks, fake queues and blocked external
HTTP. New unit checks use fixed data; Vue tests use isolated roots and mocked transport.

Suggested human checks:

```bash
php artisan test --filter='NhlPregameHygieneTest|NhlPregameWorkstreamGoalsTest|NhlSatWorkspaceTest'
npm run test -- --run resources/js/components/TierThreePregameHygiene.test.js resources/js/components/TierOneSourceAccordion.test.js resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No new migration. After deployment, open Tier 3 and use Refresh assessment to
prepare detail, or Play all to explicitly opt into persistent maintenance. Existing
goal/task tables and the configured projections workers are reused. Source blockers
and unsupported builder metrics remain visible and do not disappear after a repair.
