# Shared Pregame inventory review

The approved change presents Sep2026 base facts plus additional explicitly named
sat_v2 facts as one read view. Persisted context remains source-owned. No model,
prediction consumer, maintenance selection or production data is migrated.

## Files

- app/Services/NhlSatPregameWorkspace.php
- config/nhl-pregame.php
- resources/js/pages/Admin/SatModels/Index.vue
- tests/Feature/NhlSatWorkspaceTest.php
- resources/js/pages/Admin/SatModels/Index.test.js
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/shared-pregame-inventory-review.md

## Coverage matrix

Coverage below means authored assertions and source review, not executed tests.

| Category | Cases / evidence |
| --- | --- |
| A — authorization / validation | Existing guest/member endpoint datasets retained for every existing workspace verb, including health, activity, inspector and refresh. No new routes or caller-selected source IDs. Missing/ambiguous primary remains unavailable. |
| B — normalization / boundaries | Explicit normalized source names; absent/ambiguous supplement; cutoff mismatch; historical definition mismatch/equality; zero versus null; completed versus upcoming denominator; stored out-of-definition season. |
| C — persistence | Source snapshot/metric/model immutability assertion; original donor parent FK retained; combined audit cache identity invalidated by donor definition change. No source migration. |
| D — payload | Per-source roles/counts/provenance; shared season coverage and factual freshness; inspector source/cutoff/historical seasons; missing-metric reason samples; original top-level inspector source ID retained. |
| E — read path | Existing cold/warm bounded health GET tests retained. Combined inventory is audited on workers and published through the existing cache; inspector remains bounded to 200 metrics. |
| F — background | Supplemental maintenance requests the primary summary audit only; no context-build job. Existing bounded continuation, audit checkpoint, cache retention and owner-proof tests retained. |
| G — frontend | Source contribution cards; combined coverage; supplemental-only repair isolation; source action in place; actionable sampled findings; shared process deduplication/unknown state; truthful unknown freshness. |

## Requirements checklist

- Authored: matching source snapshot identities count once, preferring Sep2026.
- Authored: missing/null rolling metric values may use matching supplemental rows;
  valid base zero remains authoritative.
- Authored: different cutoffs remain separate; different historical season
  definitions are never treated as identical Train observations.
- Authored: missing same-cutoff player context can use a donor snapshot without
  reparenting its persisted team relationship.
- Authored: supplemental prediction-season completed games enter health coverage;
  upcoming stored snapshots do not enter the completed denominator.
- Authored: source-owner/comparison verification remains required; field-level
  supplementation does not falsely certify full combined metric windows.
- Authored: both source record graphs remain unchanged after audit and inspection.
- Authored: supplemental-only issues cannot enable the base repair as their solution.
- Source reviewed: existing source-model writes, prediction inputs and default model
  selection are unchanged. No raw results recalculation occurs in the inspector.
- Source reviewed: old maintenance exclusions are shown separately from shared data
  health; both sources' existing worker observations are visible.

## Endpoint × verb authorization / scope matrix

All endpoints inherit authenticated, verified super-admin authorization. Their
source scope is server-resolved, with no organization or partner scope introduced.

| Endpoint / verb | Guest test | Member test | Authorized / scope test |
| --- | --- | --- | --- |
| GET /admin/nhl-sat-models | blocks guests from every workspace endpoint | blocks ordinary members from every workspace endpoint | serves the shared Vue shell and structured model actions to super admins |
| GET /admin/nhl-sat-models/pregame/health | same guest dataset | same member dataset | existing cold-cache/no-dispatch tests; matching source snapshots once; supplemental prediction season facts |
| GET /admin/nhl-sat-models/pregame/activity | same guest dataset | same member dataset | existing independent activity read tests; source telemetry is separately identified |
| GET /admin/nhl-sat-models/pregame/inspect | same guest dataset | same member dataset | validates inspector inputs without starting maintenance; source precedence, cutoff, history definition and immutable parent tests |
| POST /admin/nhl-sat-models/pregame/health/refresh | same guest dataset | same member dataset | existing explicit refresh/missing/ambiguous primary/coalescing tests |
| PUT /admin/nhl-sat-models/pregame/workers | same guest dataset | same member dataset | existing limit validation/persistence and nonpilot isolation tests |
| POST /admin/nhl-sat-models/pregame/repair | same guest dataset | same member dataset | existing admission/source repair tests; controls remain base-owned |

Other unchanged replacement/goal/maintenance endpoints retain their existing
separate suites and authorization; this change adds no write surface.

## Frontend checklist

- Source cards show contributed snapshot counts and source-specific worker observations.
- Aggregate health spans all source seasons; role labels remain solely in Models.
- Base workstreams, claims, allocations and maintenance are explicitly Sep2026-labelled.
- Donor-only issue cannot enable the base repair button.
- Findings show cause, affected sample date/game and inspection/source maintenance actions.
- Inspector displays source/cutoff and explicit historical season definitions.
- Unknown complete-through and unavailable telemetry remain unknown.
- Existing quiet refresh, retained drawer/scroll and request cancellation tests remain.
- Fixed clocks, fake timers and HTTP mocks are retained; no external services needed.

## Test counts and actual checks

| Modified test file | it declarations | New declarations |
| --- | ---: | ---: |
| tests/Feature/NhlSatWorkspaceTest.php | 105 | 16 |
| resources/js/pages/Admin/SatModels/Index.test.js | 136 | 10 |

Dataset rows add cases beyond declaration counts. Both files exceed the repository
20-test minimum. Test files contain the full cohesive suites.

Performed: targeted source/schema review, test declaration counts and
`git diff --check`. Not performed: tests, CI, lint, frontend build, browser checks,
imports, queue workers, migrations or production operations. Runtime correctness
and performance remain for human verification.

Human verification commands:

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlPregameWorkerActivityTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration required. After deployment, the existing scheduler or explicit
Prepare health summary action requests the first v3 combined summary. Existing
projections workers perform the paged audit; opening the view does not start a
context build. Production prediction consumers retain their current source.
