# Leagues Vue workspace review

## Files changed or created

- `app/Http/Controllers/LeagueController.php`
- `resources/js/pages/Leagues/Index.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/LeagueList.vue`
- `resources/js/pages/Leagues/LeagueIcon.vue`
- `resources/js/pages/Leagues/LeagueDraft.vue`
- `resources/js/pages/Leagues/LeagueCap.vue`
- `resources/js/pages/Leagues/league-state.js`
- `resources/js/layouts/AppLayout.vue`
- `resources/js/layouts/shell-realtime.js`
- `tests/Feature/LeaguesAccessTest.php`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `docs/designs/leagues-mobile-reference.png`
- `docs/designs/leagues-desktop-reference.png`
- `docs/architecture/ui/LeaguesHubLayout.yaml`
- `docs/architecture/ui/InertiaAppShell.yaml`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/leagues-vue-workspace-review.md`

## Coverage matrix

Coverage below means authored assertions, not executed results.

| Area | Status | Evidence |
| --- | --- | --- |
| A — entry/read contract | COVERED | `defaults the Vue leagues landing page to the first visible authorized league`; `leagues page renders when yahoo connection and active league assignment exist` |
| B — persistence and read after action | COVERED | `persists Vue visibility changes and reads the updated Vue navigation payload`; `persists Vue league ordering and reads the reordered navigation payload`; structured draft creation/settings tests |
| C — authentication and authority | COVERED | Guest, ordinary member, manager and foreign-league cases below; existing order/visibility endpoint matrices retained |
| D — failure behavior | COVERED | `restores visibility when the server rejects the change`; `shows a recoverable report failure while preserving team metadata`; `presents a preparing report as retryable instead of treating it as empty statistics` |
| E — state and data contracts | COVERED | `keeps provider credentials and raw league settings out of Vue league identities`; `retains existing player-specific custom salary calculations`; cap limits body assertion |
| F — component lifecycle | COVERED | `aborts page requests when the selected league workspace is destroyed`; `clears transient sync feedback and timers after completion`; `preserves the old report until a replacement report succeeds` |
| G — deterministic isolation | COVERED | Vue uses mocked fetch, fixed time, fake timers and disposed mounts; PHP uses database fixtures, controlled draft time and existing integration fakes |

## Requirements

1. SATISFIED — `/leagues` and direct league navigation return the Vue page through AppLayout.
2. SATISFIED — desktop sidebar/cards/table and mobile compact Teams/drawer follow the two approved references; app navigation is reused.
3. SATISFIED — Teams is default; Draft, Players, Cap, Overview, Standings and Activity remain reachable.
4. SATISFIED — existing provider access, owner/manager checks, order and visibility routes remain authoritative.
5. SATISFIED — financial formulas remain in the migrated page-local adapter; unavailable dashboard evidence is not fabricated.
6. SATISFIED — draft writes can return structured canonical data without mounting Blade fragments; legacy response behavior is retained.
7. SATISFIED — request versions/cancellation and existing shell sync subscription keep mounted state scoped.

## Endpoint × verb authorization/scope

Names refer to `LeaguesAccessTest.php`. These endpoints have user/provider membership scope, not a newly introduced organization parameter.

| Endpoint / verb | Guest | Unqualified/member | Permitted | Foreign scope |
| --- | --- | --- | --- | --- |
| `/leagues` GET | `blocks a guest from the migrated leagues landing page` | `direct leagues access redirects when fantrax is not ready` | `defaults the Vue leagues landing page to the first visible authorized league` | Collection restricted by existing active assignment query |
| `/leagues/{league}` GET | `blocks a guest from a direct migrated league page` | `cannot open another users league through the migrated show route` | `keeps active hidden league direct access distinct from list visibility in Vue` | `cannot open another users league through the migrated show route` |
| `/leagues/{league}/drafts` POST | `requires authentication for Vue draft creation` | `does not grant draft manager authority to an ordinary connected team owner` | `returns structured draft data to the Vue workspace and persists its canonical draft` | `blocks Vue draft creation outside the current users league assignments` |
| `/leagues/{league}/drafts/{draft}/settings` PUT | `requires authentication for Vue draft settings` | `blocks Vue draft settings for an ordinary connected team owner` | `updates Vue draft settings and returns the same canonical draft identity` | `rejects another leagues draft even when the requester manages the route league` |
| `/leagues/order` PUT | `league order endpoint requires authentication` | `league order endpoint rejects users without a ready provider` | `persists Vue league ordering and reads the reordered navigation payload` | `league order endpoint rejects leagues outside the current user assignments` |
| `/leagues/{league}/visibility` PUT | `league visibility endpoint requires authentication` | `league visibility endpoint rejects users without a ready provider` | `persists Vue visibility changes and reads the updated Vue navigation payload` | `league visibility endpoint rejects leagues outside the current user assignments` |

Unchanged roster, report, salary, projection, scoring and watchlist endpoints keep their existing controllers and authorization. This change does not grant authority through client controls or the representation header.

## Frontend contract checklist

- Authored: default section, section switching, searchable league drawer, initials/logo precedence, selected league and provider identity.
- Authored: local team filtering, honest missing metrics, deferred reports/rosters, preparation/error/retry states.
- Authored: visibility rollback, saved order, manager-only controls, reactive salary drafts and limits request body.
- Authored: structured draft setup, canonical draft content and permission controls.
- Authored: mounted request cancellation, sync feedback timer cleanup and preservation of existing reports during refresh.
- No external network in the component suite; fake time is restored after each case.
- Browser sizing, focus-trap behavior, visual/pixel comparison, real-time server delivery and production behavior have **not been executed or validated**. Dialog components are stubbed in unit tests; these require human browser review.

## Test counts and execution

| File | Authored `it(...)` cases |
| --- | ---: |
| `tests/Feature/LeaguesAccessTest.php` | 62 |
| `resources/js/pages/Leagues/LeagueWorkspace.test.js` | 79 |

No tests, CI, lint, builds, migrations or operational commands were run. Source review and `git diff --check` are the checks performed. No migration is required.

Human verification commands:

```sh
php artisan test tests/Feature/LeaguesAccessTest.php
npm run test -- --run resources/js/pages/Leagues/LeagueWorkspace.test.js
npm run build
```

## Avatar restoration follow-up

Files: `LeagueWorkspace.vue`, `LeagueWorkspace.test.js`,
`docs/architecture/ui/LeaguesHubLayout.yaml`, `docs/UI_DESIGN.md`, and this report.
The Teams view now calls the existing owner-avatar helper, with no new resolver,
server mutation, import, or navigation-logo policy.

| Canonical coverage category | Follow-up coverage |
| --- | --- |
| A — request validation | N/A: no endpoint/request changes |
| B — normalization/defaulting | COVERED: singular/default avatar and legacy placeholder cases |
| C — persistence/database | N/A: no stored-data changes |
| D — API response | N/A: existing payload unchanged |
| E — HTTP reads | N/A: existing backend selection unchanged |
| F — events/queues | N/A: no asynchronous work added |
| G — frontend state/DOM | COVERED: owner precedence, up to three images, fallback, placeholder and metadata refresh tests |

Requirements: (1) SATISFIED — existing helper reused; (2) SATISFIED — co-owner
order and maximum preserved; (3) SATISFIED — supplied fallback/default precedes
placeholder; (4) SATISFIED — navigation logo behavior unchanged;
(5) SATISFIED — selection contract documented. These describe authored code and
coverage, not runtime verification.

Endpoint × verb auth/scope matrix: unchanged; no new endpoint behavior in this
follow-up. The matrix above remains applicable. Frontend checklist: deterministic
mocked-network suite, fixed clock, DOM assertions, and in-place metadata update
assertion retained. Six avatar cases added; component file now has 43 cases.
Tests/build/browser checks remain unrun under the execution policy. Source review
and whitespace diff checking are the performed checks. No migration required.

## Teams report compatibility follow-up

Files: `app/Http/Controllers/LeagueController.php`,
`resources/js/pages/Leagues/LeagueWorkspace.vue`,
`resources/js/pages/Leagues/LeagueWorkspace.test.js`,
`resources/js/components/StatsPage/stats-utils.js`,
`resources/js/components/StatsPage/stats-desktop.js`,
`resources/js/pages/stats-page.js`,
`docs/architecture/ui/LeaguesHubLayout.yaml`, `docs/UI_DESIGN.md`,
`docs/ARCHITECTURE_INVENTORY.md`, and this report.

The new table consumes the former Teams report's headings and values, including
both skater and goalie categories. Removed the unpopulated metadata-only
`record`/`standing_points` fields introduced with the redesign. The legacy rate
methods now delegate to the same extracted pure functions used by Vue; their
formulas and exclusions are unchanged. Existing pure desktop heading, formatter
and competition-rank helpers are exported for reuse without mounting its renderer.

| Canonical coverage category | Authored coverage |
| --- | --- |
| A — request validation | N/A: endpoint authorization/validation unchanged |
| B — normalization/defaults | COVERED: report season, game type, source team order and rate exclusions |
| C — persistence/database | N/A: no stored-data/schema change |
| D — response contract | Source-reviewed: the existing report endpoint is unchanged; unsupported metadata fields removed |
| E — HTTP read contract | Existing `LeaguesAccessTest.php` entry/read matrix remains; existing statistics endpoint is reused |
| F — events/queues | N/A: no new events or jobs |
| G — frontend state/DOM | COVERED: 22 new cases below; existing sync/identity/error cases retained |

Requirements: (1) SATISFIED — report headings determine categories, order and
labels; (2) SATISFIED — values use the existing report rather than standings
metadata; (3) SATISFIED — same categories on mobile/desktop;
(4) SATISFIED — report, season, game type and date range controls restored;
(5) SATISFIED — shared local rate, average and rank behavior preserved;
(6) SATISFIED — Starters uses the existing request flag;
(7) SATISFIED — source totals remain unchanged;
(8) SATISFIED — documentation distinguishes styling from data authority.
These describe authored code and source review, not executed test results.

Endpoint × verb matrix: unchanged authorized GET `leagues.stats.payload` supplies
the table; no new endpoint or permission bypass. Existing league-access/read tests
and the authorization matrix above remain applicable. The request parameter
assertions mock HTTP; they are not live server verification.

Frontend checklist and named assertions:

- Schema: `renders exactly the report-defined team categories in their supplied order`, `retains goalie categories alongside skater categories in a team report`, `replaces team categories with the returned report schema after a report change`.
- Values: `uses report points instead of unpopulated standings metadata`, `preserves zero-valued scoring categories`, `reads nested report statistic values through the existing value helper`, `uses the existing cap formatter for the supplied cap category`.
- Display: `keeps identical report columns available on mobile through horizontal table scrolling`, `preserves server report team order before the user sorts`, `shows only the returned report team rows rather than adding empty metadata rows`, `sorts by the actual points category when its header is selected`.
- Requests: `requests the chosen existing team perspective`, `requests the selected report season`, `requests the selected game type`, `submits an explicit date range through the existing report parameters`, `uses the existing starters flag when Starters is selected`.
- Calculations: `uses the former local per-game calculation without requesting a second aggregate`, `uses the former local per-sixty calculation`, `leaves save percentage and GAA unchanged by rate slicing`, `shows the payload team averages when Averages is selected`, `restores category competition ranks and the rank sum after cap`, `keeps source totals intact when reusing the legacy rate helper`.

The modified component suite has 65 `it(...)` cases; the untouched PHP suite
retains 62. No tests, builds, lint, browser or operational commands were run.
Only source review and whitespace diff checking were performed. Existing human
verification commands above still apply. No migration required.

## UI-only behavioral parity follow-up

Files: `resources/js/pages/Leagues/LeagueWorkspace.vue`,
`resources/js/pages/Leagues/league-state.js`,
`resources/js/pages/Leagues/LeagueWorkspace.test.js`,
`docs/architecture/ui/LeaguesHubLayout.yaml`, `docs/UI_DESIGN.md`, and this report.

Compared the former StatsPageShell payload application and team table sorting
against the Vue adapter. Restored configured report sort defaults, preservation
of explicit sorting, the first header-click rule, stable ties, underlying-value
category sorting while ranks display, and retaining performance-Sum ordering
when rank labels are hidden. Restored report-applied control defaults and the
existing cap-summary preference version migration. No provider sync, scoring
formula, server endpoint, data-source, schema or production-data changes.

| Coverage category | Authored evidence |
| --- | --- |
| A — validation | N/A: endpoint behavior unchanged |
| B — normalization/defaulting | COVERED: sortKey/defaultSort and direction precedence; report-applied controls; disabled slice; cap preference version |
| C — persistence | COVERED: existing local cap preference migration asserted; no database changes |
| D — API contract | N/A: existing response unchanged |
| E — HTTP read | N/A: existing authorized read path unchanged |
| F — async side effects | N/A: no jobs/events/provider calls added |
| G — frontend state/DOM | COVERED: refreshed report defaults, explicit sort preservation, category/rank toggles and stable ties |

Requirements: (1) SATISFIED — report-configured default ordering;
(2) SATISFIED — explicit user sorting survives refresh;
(3) SATISFIED — existing performance-rank toggle/sort behavior;
(4) SATISFIED — applied metadata reflected in controls;
(5) SATISFIED — versioned cap preference preserved;
(6) SATISFIED — no new standings import or scoring algorithm.

Endpoint × verb authorization/scope: no changed endpoints; prior matrix remains
applicable. Frontend checklist: 14 added deterministic cases cover the listed
state transitions and DOM order, using the existing fixed-time/mock-fetch setup.
The modified component file has 79 cases; other test files are untouched.
Tests/build/browser checks remain unrun. Source comparison and whitespace diff
checks are the performed checks. This is not an assertion that every legacy UI
flow has been exercised. No migration required.
