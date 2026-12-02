# Independent Pregame health layers

## Files changed

- app/Http/Controllers/Admin/NhlSatWorkspaceController.php
- app/Services/NhlPregameSourceRepairs.php
- app/Services/NhlPregameWorkerActivity.php
- app/Services/NhlSatPregameWorkspace.php
- resources/js/pages/Admin/SatModels/Index.vue
- resources/js/pages/Admin/SatModels/Index.test.js
- tests/Feature/NhlSatWorkspaceTest.php
- tests/Feature/NhlPregameWorkerActivityTest.php
- tests/Feature/NhlPregameWorkstreamGoalsTest.php
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/architecture/admin/NhlPregameWorkerActivity.yaml
- docs/architecture/stats/NhlPregameContextEvidence.yaml
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/pregame-layer-health-review.md

## Minimum coverage matrix

COVERED below means regression assertions were authored and reviewed in source.
It does not mean tests passed. No tests, builds, lint, imports, migrations or
production operations were executed. Source review and `git diff --check` are
the checks used for this handoff.

| Category | Coverage | Evidence |
| --- | --- | --- |
| A — validation and authorization | COVERED | Existing guest/member matrices cover health/activity/repair endpoints. Unknown, mixed, stale and incomplete scopes are rejected; storage findings cannot authorize source import. |
| B — normalization/defaults | COVERED | Four layer keys; default stored repair; absent input/reference proof stays unknown; empty history and zero-average percentage nulls stay legitimate. |
| C — persistence | COVERED | Confirmed source POST creates canonical single-game import metadata; duplicate POST reuses the active child, preserving an active context run. |
| D — response | COVERED | Separate layer counts and references; completeness aliases stored; missing sources do not lower stored coverage; recent import identity/status returned. |
| E — HTTP read | COVERED | Source POST → import DB assertions → activity GET; existing Build → metric DB assertions → health GET. Cold GET/no historical metric-read tests retained. |
| F — queue / events | COVERED | Source repair asserts discovery dispatch and no context dispatch; duplicate asserts once; source audit asserts no dispatch; source observations test lifecycle cleanup and failure isolation. Whole-season wrapper retains bounded source pages. |
| G — frontend | COVERED | Four cards, correct headline, scoped findings/actions, explicit confirmation, shared worker labels, unavailable telemetry, source progress and quiet retention. |

## Requirements checklist

1. SATISFIED in source — imported sources, recorded inputs, calculated values and stored records have separate health summaries. No prediction or statistical calculation formula changed.
2. SATISFIED in source — stored completeness checks expected snapshots and required rows; historical gaps and unavailable calculations do not lower that percentage.
3. SATISFIED in source — each layer reports game/day counts, latest evidence and complete-through boundaries. Missing evidence remains unknown. Latest saved context retains all-state freshness.
4. SATISFIED in source — explicit source repair uses existing single-game Full discovery; context repair retains source-defined scope and admission. Reads do not dispatch repairs.
5. SATISFIED in source — canonical source integrity checks run in background health pages; normal HTTP reads retain prepared-summary behavior. Existing whole-season repair audit remains chunked.
6. SATISFIED in source — worker observations include both explicit context sources plus allowlisted source-game jobs, with bounded expiry and fail-soft behavior. Shared context jobs are labelled; no worker configuration changes.
7. SATISFIED in source — regression fixtures use frozen time, fake queue/network/Redis, isolated database transactions and existing super-admin scope. No external data is required.

## Endpoint × verb authorization and scope

No new routes or public partner payloads. Organization ownership is not applicable:
these routes retain global super-admin authority. Explicit source/game/finding
scope is independently validated.

| Endpoint / verb | Guest / ordinary member | Super admin / action evidence | Source scope |
| --- | --- | --- | --- |
| GET /admin/nhl-sat-models | `blocks guests from every workspace endpoint`; `blocks ordinary members from every workspace endpoint` | `serves the shared Vue shell and structured model actions to super admins` | `does not modify any source snapshots metrics or models during shared reads` |
| GET /admin/nhl-sat-models/pregame/health | Same named guest/member datasets | `publishes the original health evidence through the worker before HTTP reads` | `publishes four independent health layers while keeping stored coverage independent of source imports` |
| GET /admin/nhl-sat-models/pregame/activity | Same named guest/member datasets | `keeps the live activity read independent of a missing summary` | `queues a confirmed source-layer repair through single-game Full discovery while preserving active pregame work` |
| POST /admin/nhl-sat-models/pregame/repair | Same named guest/member datasets | `queues a confirmed source-layer repair through single-game Full discovery while preserving active pregame work` | `rejects unknown stale or mixed completeness repair scope`; `does not allow a storage-only finding to authorize an unrelated source-layer repair`; `rejects unknown or incomplete layer repair requests` |
| POST /admin/nhl-sat-models/pregame/health/refresh | Same named guest/member datasets | `accepts an explicit super admin health refresh without building context` | Existing pilot resolution and cached-generation tests remain authoritative. |

## Frontend component contract

- Authored assertion: four independent cards and stored headline, even when a legacy combined value differs.
- Authored assertion: selected layer opens only its own findings with concrete source details.
- Authored assertion: confirmation posts exact game/source/assessment/layer scope, never on first click.
- Authored assertion: source import remains available independently from running context maintenance.
- Authored assertion: calculated unknown references stay separate from stored coverage.
- Authored assertion: worker count displays shared-job qualification; unavailable observation differs from zero.
- Authored assertion: recent source import status remains inside Pregame.
- Authored assertion: quiet activity refresh retains open layer and status filter.
- Existing deterministic DOM harness, mocked network, and controlled time remain in use. No global application state added.
- No browser/visual check was run.

## Per-file test counts

Counts are literal top-level `it(...)` declarations, not expanded dataset cases.

| File | Count |
| --- | ---: |
| tests/Feature/NhlSatWorkspaceTest.php | 145 |
| tests/Feature/NhlPregameWorkerActivityTest.php | 46 |
| tests/Feature/NhlPregameWorkstreamGoalsTest.php | 100 |
| resources/js/pages/Admin/SatModels/Index.test.js | 164 |

Execution remains for human review. Suggested focused commands:

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkerActivityTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js
```

No migration is required. The versioned health assessment must publish before new
layer figures appear; this handoff does not claim production data was assessed.
Input readiness uses recorded window evidence, not a newly reconstructed history
audit. A missing reference without proof remains unknown, not a certified failure.
