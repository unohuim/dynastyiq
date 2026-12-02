# Tier 1 source health manager

## Files changed or created

- app/Services/NhlTierOneHealth.php
- app/Jobs/AssessNhlTierOneSourcesJob.php
- app/Jobs/RepairNhlTierOneSourceJob.php
- app/Http/Controllers/Admin/NhlSourceHealthController.php
- routes/web.php
- resources/js/pages/Admin/Dashboard.vue
- resources/js/pages/Admin/SourceHealth.vue
- resources/js/pages/Admin/SourceHealth.test.js
- tests/Feature/NhlTierOneHealthTest.php
- docs/architecture/imports/NhlTierOneSourceHealth.yaml
- docs/ARCHITECTURE_INVENTORY.md
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/testing/tier-one-source-health-review.md

## Minimum coverage matrix

COVERED refers to authored regression assertions and source review, not an executed
passing suite. No tests, build, lint, migrations, imports, queues or production
operations were run. `git diff --check` is the whitespace check used for handoff.

| Category | Status | Authored evidence |
| --- | --- | --- |
| A — request validation / authorization | COVERED | Guest and ordinary-member matrices for all three endpoints; invalid season/type, missing confirmation, stale identity, unrelated game and unrepairable reference scopes rejected. |
| B — normalization / defaults | COVERED | Default current season/regular game type in UI; six source groups; zero official totals; shootout credit; missing versus unchecked; failed/stalled resume and explicit restart. |
| C — persistence | COVERED | Frozen cached selection/cursor/state; retained published summary; exact per-game repair identity/source; repaired source updates cached game evidence and totals. |
| D — response contract | COVERED | Independent coverage/quality counts, per-source findings, distinct dates, stable assessment identity, provider availability separately and paginated totals. |
| E — HTTP read | COVERED | Assessment POST → committed cache state/summary assertions → HTTP GET; repair POST → stored repair identity assertions → HTTP GET; mocked source repair writes boxscore DB rows then GET observes corrected coverage and quality. |
| F — asynchronous behavior | COVERED | Assessment and repair job dispatch assertions, duplicate coalescing, ten-game pages, late-delivery fences, active canonical-stage rejection and queue/shared-lock contract. No Full discovery dispatch. |
| G — frontend | COVERED | Sources component DOM/read contracts, assessment progress/retained figures, filtered pagination, confirmation/restart, exact POST scope, provider-independent findings, reference guidance, quiet errors and single-flight polling lifecycle. |

## Numbered requirements checklist

1. SATISFIED in source — Sources is an additive section within existing Vue Game Imports; legacy import controls and routes remain present.
2. SATISFIED in source — assessment is independent of SAT models, pregame and predictions; no shot-fact, unit or on-ice tables are read for source health.
3. SATISFIED in source — scope explicitly covers completed stored games in one season/game type; does not claim to detect undiscovered NHL games or certify all provider feeds.
4. SATISFIED in source — missing/partial source coverage is separated from failed or unchecked quality, with specific games, source causes, timestamps and distinct dates.
5. SATISFIED in source — PBP uses active events, canonical SOG/shootout semantics, accepted-snapshot identities and pending correction state. Boxscore participant checks use the accepted roster manifest when present; absent verification proof remains unchecked. Shifts and shared references have their own checks.
6. SATISFIED in source — prepared summaries retain previous evidence through a ten-game-page background assessment; failures preserve resumable checkpoints. Explicit restart preserves the published summary and refuses fresh active replacement.
7. SATISFIED in source — confirmed per-source repairs reuse canonical import services and shared game exclusion, reject active canonical stages and preserve existing importer side effects. Source mutation during assessment leaves quality provisional. No new Full orchestration or model/prediction run is introduced.
8. SATISFIED in source — corrected evidence is rechecked; remaining findings stay visible even after successful import. Player and arena references identify their actual maintenance path.
9. SATISFIED in source — deterministic fixtures use frozen time, isolated database/cache, queue/network fakes and controlled browser visibility. No external provider data or worker execution is needed by the authored suite.

## Endpoint × verb auth/scope matrix

Organization scope is N/A: these are existing globally restricted super-admin
administration routes. Game/season/type/assessment scope is independently enforced.

| Endpoint / verb | Guest blocked | Ordinary member blocked | Super-admin allowed | Scope checks |
| --- | --- | --- | --- | --- |
| GET /admin/nhl-game-imports/sources | `blocks guests from each source health endpoint` dataset | `blocks ordinary members from each source health endpoint` dataset | `publishes all six source categories through action checkpoint and HTTP read` | `assesses only completed games in the selected season and game type`; `filters findings by the selected source and issue class` |
| POST /admin/nhl-game-imports/sources/assess | Same named guest dataset | Same named member dataset | `publishes all six source categories through action checkpoint and HTTP read` | `rejects invalid or nonconsecutive season and game type scope`; `coalesces duplicate active assessment requests`; `refuses restart while an assessment is freshly active` |
| POST /admin/nhl-game-imports/sources/repair | Same named guest dataset | Same named member dataset | `queues an explicitly confirmed source repair and exposes its stored status via HTTP` | `requires explicit source repair confirmation`; `rejects stale assessment identities and unrelated games`; `prevents source repair admission during an active canonical import stage` |

## Frontend component checklist

- COVERED — default scope, selected source, filter and page are sent through actual read requests.
- COVERED — source rows distinguish coverage from quality counts and link to matching game findings.
- COVERED — cold, queued, running, stalled, failed, retained-summary and empty states have distinct DOM assertions.
- COVERED — repair and restart confirmation require a second explicit action and send exact assessment/scope.
- COVERED — reference problems show maintenance guidance rather than misleading source reimport controls.
- COVERED — quiet failure retains existing evidence without a banner; slow reads are single-flight, old requests are cancelled, timers are disposed on unmount.
- COVERED — frontend clock, visibility and HTTP are deterministic mocks restored per test.
- Source-reviewed only — Dashboard wrapper registers Sources alongside Imports and mounts it only when selected; existing main import UI remains in its own wrapper. No browser rendering or build was run.

## Per-file test counts

Literal `it(...)` declaration counts; datasets expand into additional cases.

| File | Count |
| --- | ---: |
| tests/Feature/NhlTierOneHealthTest.php | 45 |
| resources/js/pages/Admin/SourceHealth.test.js | 29 |

## Human-run validation

```sh
php artisan test tests/Feature/NhlTierOneHealthTest.php
npx vitest run resources/js/pages/Admin/SourceHealth.test.js
npm run build
```

No migration is required. After deployment, open Game Imports → Sources, select a
season/game type and press Assess sources. The existing games-processing workers
execute it. This handoff does not assert any production completeness percentage.
Arena reference editing remains a reviewed reference-data task; the manager names
the missing team/date and seeder path rather than inventing coordinates or running
a seeder. Canonical PBP reimport retains its existing accepted-revision and derived
fact side effects; assessment itself is Tier 1 only.
