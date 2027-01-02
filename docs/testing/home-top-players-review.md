# Homepage Top Players

Historical implementation review: Last Night presentation and xG selection are superseded by home-top-player-history-and-tabs-review.md. Canonical architecture/UI docs describe the current behavior.

Implementation authored for human review. No test suite, build or production operation was executed.

## Files changed

- app/Http/Controllers/NhlDashboardController.php
- app/Services/NhlDashboardPayload.php
- resources/js/pages/Dashboard/Index.vue
- resources/js/pages/dashboard.test.js
- tests/Feature/NhlDashboardTest.php
- docs/architecture/ui/NhlDashboard.yaml
- docs/UI_DESIGN.md
- docs/ENUMS.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/home-top-players-review.md

## Minimum coverage matrix

COVERED means authored regression coverage, not executed success.

| Category | Status | Evidence |
| --- | --- | --- |
| A: Validation | COVERED | rejects invalid Top Players controls before provider work: unsupported GP, missing dates, reverse range, future range and bounded history |
| B: Selection/defaults | COVERED | Eastern clock datasets, current membership/injuries, independent leaders, window/date selection and fixed Tonight window |
| C: Source contract | COVERED | Tests write boxscores, native decisions, strength summaries and scored/event/unit evidence; DB assertions precede HTTP card assertions |
| D: Data payload | COVERED | Every stat key/order, null unavailable values, native decisions, pooled goalie rates, on-ice rather than individual attempts |
| E: HTTP reads | COVERED | Source writes → DB assertion → public Inertia read; existing guest/authenticated dashboard tests retained |
| F: Dispatch | COVERED | does not dispatch pregame or prediction jobs while reading Top Players |
| G: UI | COVERED | Three periods, position switch, per-stat cards/order, actual samples, rate/time formatting, controls/Apply pending/error state and keyboard/carousel behavior |

## Requirements

1. SATISFIED in authored code: Top Players replaces the homepage section title and has Last Night, Tonight, Trending.
2. SATISFIED in authored code: Last Night defaults from 03:00 until 11:00 Eastern; Tonight otherwise. Three am rolls the Top Players slate; a manual tab selection persists within the page.
3. SATISFIED in authored code: Last Night uses actual completed results; Tonight is a fixed-ten descriptive historical view for tonight's teams/current players, omitting supported-out injuries. This is not a confirmed lineup or starter claim.
4. SATISFIED in authored code: Trending defaults to five appearances, allows ten/twenty and paired inclusive dates within the retained 120-day source population. Actual GP is explicit; missing appearances are not invented.
5. SATISFIED in authored code: one independent leader per metric; repeated players allowed. Skater stat order includes Hits and Blocks immediately after SOG. Goalie filter exposes the requested nine metrics.
6. SATISFIED in authored code: SATF/SATA are saved on-ice team totals; xGF/xGA use distinct saved event/player/team links, one scored goal model and per-appearance scored/count coverage. Goalie SV%/GAA pool denominators; wins use native decisions; GSAx requires official SOG/GA coverage.
7. SATISFIED in authored code: existing portrait/carousel style, proportional scrollbar, keyboard controls, motion conventions and external-link safety remain.
8. SATISFIED in authored code: filter-aware five-minute cache, bounded source reads, no imports/jobs/engines, no new schema/dependency/global state. Existing report performer qualification remains unchanged.
9. UNSATISFIED runtime validation: regression suites, production build, visual rendering and deployed runtime remain unverified.

## Endpoint × verb × auth/scope

| Existing endpoint | Auth/scope | Coverage |
| --- | --- | --- |
| GET / | Guest allowed, global NHL data | serves the public dashboard to guests at the root URI; all new HTTP tests |
| GET / | Authenticated allowed | serves the same dashboard to authenticated root visitors |
| GET /dashboard | Guest blocked | preserves authentication on the dashboard URI |
| GET /dashboard | Authenticated allowed | serves the shared dashboard at the authenticated dashboard URI |
| Both | No admin/community permission required | does not require admin permissions or community membership to read the homepage |
| Both | No organization-owned data | Existing global NHL scope retained; no tenant input or private records |

No write endpoint or partner API contract changes. Existing GET receives optional validated top_games/top_start/top_end.

## Frontend component checklist

- Authored: server default and manual selection retention, tab focus, Skaters/Goalies changes.
- Authored: one ordered card per metric, same player on multiple cards, unavailable card without fabricated player.
- Authored: goalie rate/time formatting and GP labels.
- Authored: Trending-only controls, explicit Apply preserving old cards, pending state and inline validation error.
- Retained: safe links, native scrolling, directional controls, proportional scrollbar, drag and keyboard contracts.
- Controlled fixture data; no real clock, random values, provider calls or global application state.

## Per-file test counts

- tests/Feature/NhlDashboardTest.php: 48 literal it declarations (9 added; clock/validation/scoring include datasets).
- resources/js/pages/dashboard.test.js: 65 literal it declarations plus one it.each declaration. Eight obsolete performer-card presentation tests were replaced by nine stat-card/tab/filter tests. Existing carousel and unrelated dashboard coverage remain.
- Both exceed the required minimum of 20.

## Checks actually run

PHP syntax: changed controller, service and feature tests. Node syntax: changed JS tests and extracted Vue script. git diff --check. No tests, CI, build, migration, import, scheduler, queue or production action was run.

Human-run commands:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlDashboardTest.php
npx vitest run resources/js/pages/dashboard.test.js
npm run build
```

INCOMPLETE: executable and visual verification remain unrun. No migration required.
