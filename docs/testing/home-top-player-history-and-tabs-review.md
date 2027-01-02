# Top Players history restoration, saved xG and stat tabs

Authored for human review. Tests, build and deployed UI were not executed.

## Files changed

- app/Services/NhlDashboardPayload.php
- app/Services/NhlStatsDashboardPayload.php
- resources/js/pages/Dashboard/Index.vue
- resources/js/pages/dashboard.test.js
- tests/Feature/NhlDashboardTest.php
- docs/architecture/ui/NhlDashboard.yaml
- docs/architecture/stats/NhlStatsDashboard.yaml
- docs/UI_DESIGN.md
- docs/ENUMS.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/testing/home-top-players-review.md (historical review supersession note)
- docs/testing/home-top-player-history-and-tabs-review.md

## Minimum coverage matrix

COVERED means authored coverage, not executed test success.

| Category | Status | Evidence |
| --- | --- | --- |
| A: Validation | COVERED | Existing bounded Trending GET validation; client cookie parsing validates known sources/positions/metrics/windows and date shapes; malformed cookie regression |
| B: Defaults and normalization | COVERED | Original Last Night cards/ranking retained; current/legacy scoring precedence and SOG-trained sample datasets; per-game divisor from actual GP |
| C: Source and persistence | COVERED | Source-writing DB assertions before Inertia GET; browser mount/action/cookie/remount tests for session persistence; no schema changes |
| D: Payload | COVERED | Independent top-ten leaders per stat, selected total, per_game, truthful short/missing lists |
| E: HTTP read | COVERED | New score and ranking source fixtures → DB assertions → public root GET; original performer and auth tests retained |
| F: Dispatch | COVERED | Existing no-pregame/prediction-dispatch read test retained; tab actions reuse the same validated GET, never send engine/build actions |
| G: Frontend state/DOM | COVERED | Last Night restoration, clean dates/window, footer layout, Top 10 tab ordering, multiple contexts, close/focus, duplicate context focus, cookies/remount and wrong-window exclusion |

## Requirements checklist

1. SATISFIED in code: Last Night uses original dashboard.performers and performance_date, same order, portraits, G/A/PTS or goalie statistics and badge; no position selector, stat leaders or Top 10 actions on that tab.
2. SATISFIED in code: Tonight/Trending remain per-stat cards; headings and View Top 10 occupy opposite ends of the top row; total and per-game rate occupy opposite ends of the footer.
3. SATISFIED in code: Tonight date is human readable, its window reads Last 10 and the unwanted implementation caption is removed. Its history excludes same-slate outcomes.
4. SATISFIED in code: Current SAT model scores are read through the existing Leaders score-precedence query and sample interpretation. Legacy is used only where no current row exists. An excluded current row cannot fall back to an old score. Attempt count/scoring completeness is retained, including a positive event population disagreeing with a zero summary.
5. SATISFIED in code: View Top 10 displays up to ten real stat-specific cards in a closable metric-named tab between Tonight and Trending. Source/position/filters are pinned; exact duplicate contexts focus an existing tab. Closing a selected detail returns to its source and position and restores focus.
6. SATISFIED in code: Page-local session cookies store compact definitions/selection, not player data; definitions are chunked below individual-cookie size limits, with no app tab-count cap. Browser cookie capacity remains finite. Cookies use Path=/, SameSite=Lax, Secure over HTTPS, no persistent expiry. Malformed metadata falls back to main tabs. The server does not trust or deserialize these cookies.
7. SATISFIED in code: Restored Trending tabs load the originating validated window before displaying players; they cannot display an unrelated currently loaded window. Normal source-window tab navigation uses saved response data.
8. SATISFIED in code: No migrations, dependencies, global JS state, production writes or engine changes. Existing Leaders calculations are unchanged; its two pure score-read helpers are public for exact reuse.
9. UNSATISFIED runtime verification: executable suites, production build and visual rendering remain unrun under AGENTS.md execution policy.

## Endpoint × verb × auth/scope

| Surface | Scope | Existing test coverage |
| --- | --- | --- |
| GET / | Guest allowed, global NHL data | serves the public dashboard to guests at the root URI; new top-ten/current-score HTTP tests |
| GET / | Authenticated allowed | serves the same dashboard to authenticated root visitors |
| GET /dashboard | Guest blocked | preserves authentication on the dashboard URI |
| GET /dashboard | Authenticated allowed | serves the shared dashboard at the authenticated dashboard URI |
| Both | No admin/community permission requirement | does not require admin permissions or community membership to read the homepage |
| Both | Tenant data not applicable | Existing global NHL source scope; no ownership/private payload additions |

No endpoint, authorization, partner payload or server cookie middleware changes.

## Frontend contract checklist

- Authored: original Last Night content and original order without per-stat presentation.
- Authored: stat footer alignment, cleaned human-readable context and preexisting goalie rate units retained.
- Authored: top-ten tabs after Tonight, ten unique player cards, multiple tabs, duplicate context focus, selected close/focus and source return.
- Authored: session-cookie mount/action/remount preservation, malformed cookie recovery and restored-window load isolation.
- Retained: keyboard tab focus, horizontal carousel controls/drag, reduced motion, safe external links and ordinary filter pending/error behavior.
- Deterministic fixtures, cookie cleanup between tests, no live provider/clock/randomness and no global application state.

## Per-file counts

- tests/Feature/NhlDashboardTest.php: 51 literal it declarations. Three added declarations cover ranked top ten, per-game values and same-slate history exclusion; existing scoring declaration now has seven current/legacy/sample/completeness datasets.
- resources/js/pages/dashboard.test.js: 74 literal it declarations plus one it.each declaration. Nine added declarations cover restoration, footer/context, drilldown lifecycle and session retention.
- Both exceed the minimum 20.

## Checks actually run

PHP syntax checks: two changed services and feature tests. Node syntax checks: changed component test and extracted Vue script. git diff --check. No tests, CI, build, migration, imports, queue operations or production writes.

Read-only production source diagnosis: the older nhl_shot_attempt_predictions table has no December goal scores, while a Dec 31 game has 102 current saved SAT goal scores. For one checked player in that game, distinct saved on-ice event links and summaries both contain 13 attempts for and 18 against, with all 31 links scored. This verifies source availability, not execution of the new local reader or a deployed UI. An unrelated latest-revision SELECT hit its bounded statement timeout and was rolled back; no operational changes were made.

Human-run validation:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlDashboardTest.php
npx vitest run resources/js/pages/dashboard.test.js
npm run build
```

INCOMPLETE: executable and visual verification remain unrun. No migration required.
