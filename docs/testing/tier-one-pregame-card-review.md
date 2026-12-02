# Tier 1 item health inside the existing Pregame card

## Files changed

- app/Services/NhlTierOneHealth.php
- app/Services/NhlSatPregameWorkspace.php
- app/Http/Controllers/Admin/NhlSourceHealthController.php
- resources/js/pages/Admin/SatModels/Index.vue
- resources/js/pages/Admin/SourceHealth.vue
- resources/js/pages/Admin/SatModels/Index.test.js
- resources/js/pages/Admin/SourceHealth.test.js
- tests/Feature/NhlTierOneHealthTest.php
- tests/Feature/NhlSatWorkspaceTest.php
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/architecture/imports/NhlTierOneSourceHealth.yaml
- docs/ARCHITECTURE_INVENTORY.md
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/testing/tier-one-pregame-card-review.md

## Minimum coverage matrix

COVERED means authored assertions and source review, not a passed execution.
No tests, builds, lint, migrations, imports, queue or production commands ran.
Whitespace review uses `git diff --check`.

| Category | Status | Evidence |
| --- | --- | --- |
| A — request / authorization | COVERED | Existing guest/member datasets cover the reused source GET/POST and workspace health routes. Workspace seasons/types outside the displayed scope return conflict. |
| B — normalization / defaults | COVERED | Six item rows, explicit unassessed counts, unavailable versus empty scope, count-weighted percentages, affected-season/source selection and unchanged standalone defaults. |
| C — persistence | COVERED | Private game manifest stored with future health publications; legacy scope resolved from indexed metadata without cache invalidation; published header/counts retained. |
| D — response | COVERED | Additive `tier_one` combines exact prepared game evidence; per-season filtered GET adds inventory and assessment counts; private game manifest is not exposed. |
| E — HTTP read | COVERED | Existing source assessment action → committed snapshots → source HTTP read remains; new shared health GET consumes cached evidence with explicit inventory and retains stored-header denominator. Scoped source GET excludes another prepared game's facts. |
| F — asynchronous | COVERED | Existing coalesced source assessment and repair dispatch cases retained. New summary/read adapters assert no dispatch. No new jobs or queues introduced. |
| G — frontend | COVERED | Existing card gets six item rows; header/other cards retained; source detail component receives requested scope/source; historical and known-problem preference; unchecked/unassessed distinction; derived workers excluded; embedded component sends workspace scope and emits changed evidence. |

## Requirements checklist

1. SATISFIED in source — only the first card is renamed Tier 1 – External Ingestion, with six source items inside it.
2. SATISFIED in source — confirmed percentage/counts, quality failures and unchecked/unassessed evidence are distinct. The mixed source/derived layer percentage is not relabelled as Tier 1.
3. SATISFIED in source — aggregation filters exact game IDs and combines counts across seasons, including different season sample sizes. Prepared games outside the scope cannot affect the card.
4. SATISFIED in source — clicking an item uses the existing source manager and drawer, selects its source and an affected season, restricts scope choices and preserves independent ingestion assessment ownership.
5. SATISFIED in source — header and other three cards retain existing calculations and positions; cache identity remains v5. Cold/missing Tier 1 evidence does not overwrite existing Pregame evidence.
6. SATISFIED in source — normal reads use prepared Tier 1 results and metadata only. No provider calls, raw event audits, imports or prediction/context jobs are initiated by the new reads.
7. SATISFIED in source — existing authorization, confirmation, source-repair semantics, standalone Sources behavior and queue routing remain in place.

## Endpoint × verb auth/scope matrix

No new endpoints or public partner payloads. These are global super-admin routes;
organization/member ownership is N/A. Scope matching remains independent of that
authorization.

| Endpoint / verb | Guest / ordinary member | Super-admin allowed / scope |
| --- | --- | --- |
| GET /admin/nhl-sat-models/pregame/health | `blocks guests from every workspace endpoint`; `blocks ordinary members from every workspace endpoint` | `preserves the shared header when adding prepared Tier 1 evidence through HTTP`; `retains older published Pregame evidence while resolving the Tier 1 scope through metadata` |
| GET /admin/nhl-game-imports/sources | `blocks guests from each source health endpoint`; `blocks ordinary members from each source health endpoint` | `serves filtered workspace game findings and counts through the existing source endpoint`; `rejects workspace seasons and game types outside the published scope` |
| POST /admin/nhl-game-imports/sources/assess | Same source guest/member datasets | `admits reusable season assessment while filtering its published workspace findings`; `rejects workspace assessment admission outside the displayed season scope` |
| POST /admin/nhl-game-imports/sources/repair | Same source guest/member datasets | Existing `queues an explicitly confirmed source repair and exposes its stored status via HTTP`; stale and unrelated findings remain rejected |

## Frontend component contract

- COVERED — all six item names stay inside the original first card.
- COVERED — no borrowing of the legacy percentage when Tier 1 is unassessed.
- COVERED — header, input/calculated/stored cards and layer ordering retained.
- COVERED — per-item source and affected historical season passed to the existing component; known failures precede unrelated unassessed seasons.
- COVERED — embedded selector/filter requests carry the restricted workspace scope and regular game type; standalone tests retain their request contract.
- COVERED — child publication changes emit a parent refresh; quiet updates retain the open source detail.
- COVERED — ingestion card excludes derived processing observations.
- COVERED — controlled timers, visibility, HTTP and child-component mocks prevent external work.
- No browser rendering, screenshot comparison, build or test execution was performed.

## Per-file test counts

Literal `it(...)` declarations; datasets produce additional execution cases.

| File | Count |
| --- | ---: |
| tests/Feature/NhlTierOneHealthTest.php | 55 |
| tests/Feature/NhlSatWorkspaceTest.php | 147 |
| resources/js/pages/Admin/SatModels/Index.test.js | 171 |
| resources/js/pages/Admin/SourceHealth.test.js | 32 |

Suggested human-run checks:

```sh
php artisan test tests/Feature/NhlTierOneHealthTest.php tests/Feature/NhlSatWorkspaceTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js resources/js/pages/Admin/SourceHealth.test.js
npm run build
```

No migration is required. The adapter consumes existing published source checks;
unassessed seasons remain explicit and can be assessed through the embedded
manager. A whole-season ingestion assessment is reusable across consumers, while
the drawer filters its results to the parent panel's selected games. No production
numbers or source completeness were verified during this code change.
