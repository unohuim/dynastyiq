# Compact matchup cards and local period performance

## Files changed

- `app/Services/FantraxLeagueService.php`
- `app/Support/Stats/StatsPayloadAssembler.php`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `tests/Feature/LeagueMatchupPerformanceTest.php`
- `docs/architecture/integrations/FantraxLeagueSync.yaml`
- `docs/architecture/stats/StatsPayloadPipeline.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- This review document.

## Minimum coverage matrix

COVERED below means assertions authored, not a passing test execution.

| Behavior | Coverage | Representative test names |
| --- | --- | --- |
| Request validation and current-pair authority | COVERED | validates the selected scoring period; does not request arbitrary teams outside the current matchup; does not request another scoring period with current team IDs |
| Provider first, labelled local fallback | COVERED | prefers successful provider performance over local calculation; calculates locally after a provider server failure; calculates locally after a malformed provider period response |
| Stored league scoring and source facts | COVERED | calculates period points from persisted league rules and game facts through HTTP |
| Action → database → HTTP read | COVERED | uses an updated scoring alignment in the next matchup read |
| Period boundaries and timezone | COVERED | uses Mon through Thu boundaries rather than the full week; uses Fri through Sun boundaries rather than the full week; includes the exact inclusive period start timestamp with its timezone; excludes the instant before the period start on the same calendar date; includes the exact inclusive period end timestamp |
| Historical team ownership | COVERED | does not credit performance before the recorded roster membership began; credits a departed player only for games within the closed membership; does not credit a game at the exclusive membership end timestamp; credits games to the correct team when a player changes fantasy teams mid period |
| No bench/IR exclusion; non-zero contributions | COVERED | includes a rostered scorer even when the saved status is bench; includes a rostered scorer even when the saved status is injured reserve; excludes a known zero point player from local results; retains negative fantasy point contributions |
| Weights, formulas and missing evidence | COVERED | applies defense specific weights before the default league weight; evaluates stored arithmetic scoring formulas; keeps unsupported scoring inputs and totals unavailable; does not invent a scoring weight when none is stored; keeps invalid formula arithmetic unavailable instead of assigning zero |
| Goalie rate aggregation and appearances | COVERED | does not sum goalie percentage fields across games; does not include a backup goalie who recorded no appearance; preserves three decimal places when displaying a locally calculated save percentage |
| Identity/scope and duplicate protection | COVERED | deduplicates overlapping recorded memberships for a players game; does not borrow roster memberships from another league with the same provider team ID |
| Category leagues and read-only behavior | COVERED | shows category league performance without manufacturing fantasy points; keeps local calculation read only with no sync jobs or browser operations |
| Visible local result / unavailable value | COVERED | labels locally calculated period performance beside the player heading; does not show an unavailable provider notice when local performance is available; retains an unavailable local points value as a dash while showing known stats |

## Requirements checklist

1. SATISFIED in code: compact cards, horizontal rows, smaller avatars/type/padding and thinner player rows.
2. SATISFIED in code: public provider performance remains preferred; provider failure uses local period performance.
3. SATISFIED in code: use recorded roster intervals and exact provider period bounds, not today's roster or whole-season stats.
4. SATISFIED in code: apply stored category/position weights and arithmetic formulas using existing scoring logic.
5. SATISFIED in code: omit known zero totals, retain negative contributions; no dressed/bench/IR filtering of local results.
6. SATISFIED in code: unsupported inputs and weights retain nulls, with a DIQ calculated label; official matchup scores remain provider-sourced.
7. SATISFIED in scope: no migration, provider login, data sync, worker, cache or production change.

## Endpoint × verb authorization and scope

Changed behavior is confined to existing GET `/leagues/{league_id}/matchup-players-payload`.

| Scope | Test name |
| --- | --- |
| Guest denied | requires authentication for player performance |
| Missing ready connection denied | requires a ready provider connection for player performance |
| Unassigned viewer denied | hides player performance from an unassigned viewer |
| Inactive assignment denied | rejects inactive player performance memberships |
| Other connected user denied | does not expose local rows to an unassigned connected viewer |
| Division boundary denied | applies the existing division scope before the player request |
| Authorized owning member allowed | calculates period points from persisted league rules and game facts through HTTP |
| Cross-league data excluded | does not borrow roster memberships from another league with the same provider team ID |

PUT scoring-settings is unchanged; its existing action is exercised by the action/database/read regression. No new authorization behavior is introduced.

## Frontend component checklist

- Existing request/loading/error/selection/stale-response tests retained.
- Added local source label, provider notice suppression, missing-value display, local empty-state copy and category-column assertions.
- Existing fake timers, fixed system time and network mocks retained.
- No page-global state or new requests introduced.
- Pure card size changes reviewed in source; no browser or visual checks executed.

## Per-file test count report

| File | Direct it declarations | Added |
| --- | ---: | ---: |
| `tests/Feature/LeagueMatchupPerformanceTest.php` | 71 | 39 |
| `resources/js/pages/Leagues/LeagueWorkspace.test.js` | 113 | 6 |

## Actual checks and human commands

Manually reviewed the scoped diff. `git diff --check` passed. No tests, lint, builds or CI executed under AGENTS.md execution policy. No migration required.

Human validation commands:

```sh
php artisan test tests/Feature/LeagueMatchupPerformanceTest.php tests/Feature/LeagueMatchupTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js
```

Local results depend on imported game summaries, recorded roster membership dates and supported scoring mappings. They do not certify Fantrax active-lineup credits and are not substituted into official matchup scores.
