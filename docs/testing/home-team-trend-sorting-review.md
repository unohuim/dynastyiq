# Homepage Team Trends sorting

## Files changed

- app/Services/NhlDashboardPayload.php
- resources/js/pages/Dashboard/Index.vue
- resources/js/pages/dashboard.test.js
- tests/Feature/NhlDashboardTest.php
- docs/architecture/ui/NhlDashboard.yaml
- docs/UI_DESIGN.md
- docs/ENUMS.md
- docs/testing/home-team-trend-sorting-review.md

## Minimum coverage matrix

COVERED denotes authored coverage, not executed success.

| Category | Status | Evidence |
| --- | --- | --- |
| A: Request validation | Unchanged | Existing homepage search validation and auth tests retained |
| B: Defaults/calculation | COVERED | Six datasets in publishes true team percentage changes without replacing absolute deltas; zero baseline and missing history remain null |
| C: Stored input contract | COVERED | Same test creates completed games/boxscores and asserts DB count and PP evidence before HTTP read; no schema/persistence changes |
| D/E: Payload and HTTP | COVERED | Same test reads all three new percentage fields through public Inertia GET; existing absolute fields preserved |
| F: Events/queues | Not applicable | Browser sorting is local; no new jobs, events or operational calls |
| G: State/DOM | COVERED | Parameterized all-tab rate/change toggles, arrows/accessible direction, per-tab retention, null-last, stable ties and prop immutability |

## Requirements checklist

1. SATISFIED in authored code: all three tabs expose rate and percentage-change sorting.
2. SATISFIED in authored code: repeated header clicks reverse direction with a plain arrow and accessible label.
3. SATISFIED in authored code: missing values stay last in either direction; zero/missing previous rates do not become fabricated percentages.
4. SATISFIED in authored code: existing defaults, comparison windows, coloring, links and bounded scrolling are preserved.
5. SATISFIED in authored code: each tab remembers its own sort, with no server-prop mutation.
6. SATISFIED in authored code: percentage fields are additive; original absolute deltas remain unchanged. Homepage fact cache version advances to avoid serving an old payload shape.
7. UNSATISFIED runtime validation: test suites and production build were not run, per AGENTS.md execution policy. Syntax validation and diff whitespace checks passed.

## Endpoint × verb × auth/scope

No endpoint, authorization or tenant-scope changes; public NHL facts are global.

| Surface | Existing coverage |
| --- | --- |
| GET / guest | serves the public dashboard to guests at the root URI; new percentage tests read this route |
| GET / authenticated | serves the same dashboard to authenticated root visitors |
| GET /dashboard guest | preserves authentication on the dashboard URI |
| GET /dashboard authenticated | serves the shared dashboard at the authenticated dashboard URI |
| Admin/member permission | does not require admin permissions or community membership to read the homepage |
| Organization ownership | Not applicable: global NHL dashboard facts |

## Frontend contract checklist

- Authored: all tabs and both directions for both headers.
- Authored: selected-header arrow and accessible direction/action text.
- Authored: unavailable values retained last, unavailable percentage dash, deterministic team tie break.
- Authored: independent per-tab state and server props unchanged.
- Retained: native button keyboard behavior, metric tab navigation, list scrolling and team links.
- No clocks, random data, network calls or global state added to component tests.

## Per-file test counts

- tests/Feature/NhlDashboardTest.php: 39 literal it declarations (2 new; first new declaration has six datasets).
- resources/js/pages/dashboard.test.js: 64 literal it declarations plus 1 it.each declaration (2 new literal declarations, 1 new parameterized declaration with three tabs).
- Both exceed the minimum of 20. Existing stale special-team exclusion expectation now follows the documented retain-all-teams contract.

## Checks actually run

PHP syntax checks for changed service and PHP tests; Node syntax checks for changed JS tests and extracted Vue script; git diff --check. No test suite, CI, production build or production operation was executed. No migration required.

Human-run validation commands:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlDashboardTest.php
npx vitest run resources/js/pages/dashboard.test.js
npm run build
```

INCOMPLETE: executable validation remains unrun; the commands above validate the changed behaviors and build.
