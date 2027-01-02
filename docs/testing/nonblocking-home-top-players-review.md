# Nonblocking homepage Top Players

Authored for human review. No test suite or production build was run.

## Files changed

- app/Jobs/RefreshNhlDashboardTopPlayersJob.php
- app/Jobs/RefreshNhlStatsDashboardJob.php
- app/Services/NhlDashboardPayload.php
- resources/js/pages/Dashboard/Index.vue
- resources/js/pages/dashboard.test.js
- tests/Feature/NhlDashboardTest.php
- docs/architecture/ui/NhlDashboard.yaml
- docs/architecture/stats/NhlStatsCacheRefresh.yaml
- docs/architecture/stats/NhlStatsDashboard.yaml
- docs/UI_DESIGN.md
- docs/ENUMS.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/nonblocking-home-top-players-review.md

## Coverage matrix

COVERED means authored tests, not executed success.

| Category | Status | Evidence |
| --- | --- | --- |
| A: Validation | COVERED | Existing public date/window validation retained |
| B: Defaults/preparation | COVERED | Cold/warm/stale/failure paths, default tab tests and prepared-data fixtures |
| C: Persistence/progress | COVERED | One-game saved cursor steps, no partial publication, atomic completed bundle and source-written DB fixtures |
| D/E: Payload and HTTP | COVERED | Cold homepage returns original panels and preparation status without scored-table queries; prepared-source fixtures exercise existing top-card contracts |
| F: Queue | COVERED | Repeated reads coalesce to one refresh; asynchronous redis/leaderboard routing; no prediction dispatch; cooldown suppresses admission |
| G: Frontend | COVERED | Initial empty local preparation state, retained cards during refresh, nonoverlapping quiet reloads and cleanup on unmount |

## Requirements

1. SATISFIED in code: HTTP Top Players reads saved cache values only; no top-player source query, xG aggregation or blocking build lock occurs on a visit.
2. SATISFIED in code: Previously published cards remain visible during refresh/failure. A cold section is local to Top Players; the remaining homepage and original Last Night body render normally.
3. SATISFIED in code: One asynchronous redis/leaderboard publisher per date/filter, protected by an atomic request marker, ShouldBeUnique across releases and nonoverlapping delivery middleware. Existing worker counts are retained.
4. SATISFIED in code: Background deliveries prepare at most one completed game's expectation data per step. Saved game pages/cursors retain one day; retry resumes the recorded page rather than restarting the season. Final assembly alone publishes the complete card bundle.
5. SATISFIED in code: Current/legacy score precedence, current exclusions, SOG-trained sample interpretation, on-ice deduplication and completeness checks remain. Direct indexed per-game joins replace the expensive broad UNION. A bounded SQL guard isolates exceptional source reads in the worker.
6. SATISFIED in code: Existing source-driven highlights publication admits default Top Players preparation independently. Reads recover absent or five-minute-stale snapshots, retain successful snapshots for one day, and cool down failure admission.
7. SATISFIED in code: Existing dashboard-only reload recovers pending cards every five seconds without overlapping requests, hidden-document work, global overlays or notices on retained cards. Polling stops at terminal status/unmount.
8. UNSATISFIED executable/visual validation: test suites, build, deployed fix and browser rendering remain unverified. No production queries were cancelled, no cache/data manually changed, and no services/workers restarted.

## Endpoint × verb × auth/scope

| Existing surface | Contract | Coverage |
| --- | --- | --- |
| GET / guest | Allowed; global NHL facts | Existing public dashboard test; new cold/stale/failure HTTP tests |
| GET / authenticated | Allowed | serves the same dashboard to authenticated root visitors |
| GET /dashboard guest | Blocked | preserves authentication on the dashboard URI |
| GET /dashboard authenticated | Allowed | serves the shared dashboard at the authenticated dashboard URI |
| Permission/scope | No admin/community role or tenant data added | Existing no-admin/community-permission test; global source contract retained |

The only new queued work is optional card preparation, not pregame/prediction work. No routes or partner API contracts change.

## Frontend checklist

- Authored: other homepage sections render while Top Players is initially preparing.
- Authored: retained card grid remains visible without a preparation notice during refresh.
- Authored: quiet reload has one request in flight and interval cleanup on unmount.
- Retained: original Last Night cards, stat cards, session tabs, explicit filters, scrolling and link safety.
- Deterministic fake-timer navigation tests; real timers restored after each test. No external calls or global application state.

## Test counts

- tests/Feature/NhlDashboardTest.php: 56 literal it declarations (five new). Source-oriented tests explicitly advance background preparation before reading snapshots; immediate GET no longer performs that work.
- resources/js/pages/dashboard.test.js: 76 literal it declarations plus one it.each declaration (two new).
- Both exceed the minimum of twenty.

## Checks actually run

PHP syntax for the service, new job, existing publisher job and feature tests; Node syntax for changed JS tests and extracted Vue script; git diff --check. No tests, CI, build, migrations or operational commands were executed.

The prior read-only investigation confirmed the latest deployed homepage xG query was running repeatedly for over 100 seconds while database CPU was saturated; a public HEAD request received no bytes within 15 seconds. This documents the incident source, not post-fix runtime success.

Human-run validation:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlDashboardTest.php
npx vitest run resources/js/pages/dashboard.test.js
npm run build
```

Deploy the matching release to web and Horizon so existing leaderboard workers can load the new job class. No migration or worker allocation change is required.

INCOMPLETE: executable and deployed verification remain unrun.
