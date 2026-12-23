# Unified league roster view review

## Files changed

- `app/Http/Controllers/LeagueController.php`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/LeagueRoster.vue`
- `resources/js/pages/Leagues/RosterSheet.vue`
- `resources/js/pages/Leagues/RosterSections.vue`
- `resources/js/pages/Leagues/LeagueCap.vue`
- `resources/js/pages/Leagues/SharedRoster.vue`
- `resources/js/pages/Leagues/SharedRosterCap.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `resources/js/pages/Leagues/SharedRoster.test.js`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/architecture/ui/LeagueRosterSheet.yaml`
- `docs/architecture/ui/LeaguesHubLayout.yaml`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/shared-roster-stats-and-picks-review.md`
- `docs/testing/unified-league-roster-review.md`

## Minimum coverage matrix

Coverage below means authored cases, not executed or passing tests.

| Behavior | Coverage | Test |
| --- | --- | --- |
| Same compact sheet in both main modes | COVERED | uses the same compact identity and boxed value cells for Stats and Cap |
| No main summary bar | COVERED | omits the cap space and expandable summary area from both main roster modes |
| Disclosure defaults | COVERED | starts main roster accordions with pro open and minors and draft picks closed |
| Shared order across data modes | COVERED | preserves statistics sorting when switching to Cap instead of reordering players |
| Shared selection | COVERED | keeps the selected roster team across Stats and Cap |
| Search and disclosure retention | COVERED | retains search and independently expanded sections when switching modes |
| Canonical reset | COVERED | returns to canonical roster order in either mode with the shared reset action |
| Saved pick reads/no expansion request | COVERED | uses saved owned picks for the selected team without a provider request on expansion |
| Identity/zero correctness | COVERED | matches statistical values by canonical identity and preserves measured zero |
| Aggregate views | COVERED | retains all-player selection rather than replacing it with an owned Cap team |
| Deferred selector identity | COVERED | keeps a unique roster selector after deferred synthetic teams are inserted |
| Free Agents | COVERED | retains the Free Agents view and its values when switching to Cap |
| Existing management and editing | COVERED | retains the existing cap limit management form outside the roster sheet; keeps authenticated projection editing on the existing scoped endpoint |
| Authenticated source → DB → HTTP | COVERED | returns scoped saved draft assets with authenticated roster teams |
| Public read-only Cap and existing financial behavior | COVERED | existing SharedRoster.test.js cases for read-only controls, projections, cap-space values, RFA/UFA timing and custom salary basis |
| Public Draft Picks collapsed | COVERED | starts owned draft picks collapsed and opens saved contents without fetching; resets the public draft pick accordion for a changed team scope |

## Requirements checklist

1. Implemented, awaiting checks: one renderer supplies compact identity/age/type,
   boxed values, sticky identity and scroll-contained tables for Stats and Cap.
2. Implemented, awaiting checks: one mounted LeagueRoster retains selected team,
   search, sort/order and disclosure choices across mode changes. Statistics-only
   and season-only sorts retain their ordering while their column is hidden.
3. Implemented, awaiting checks: Pro opens initially; Minors and Draft Picks start
   closed. Native disclosure buttons expose named regions, aria state and inert
   closed contents, with reduced-motion-aware transitions.
4. Implemented, awaiting checks: existing reports, rate controls and canonical
   roster membership remain the sources. Values join by canonical/NHL ID, never
   player name, and unknowns remain unavailable. Cap helpers and expiry treatments
   are reused without changing formulas.
5. Implemented, awaiting checks: main sheets omit Cap space and the summary strip.
   Projection editing and existing adjustment/limit management remain scoped to a
   selected real team; aggregate/free-agent views do not borrow an owned team's
   projections. Public shares explicitly retain read-only rendering and their
   existing summary display.
6. Implemented, awaiting checks: authenticated roster reads include saved owned
   picks only for already-visible teams. They reuse public inventory/ownership
   selection; no imports, Fantrax calls, new queues or schema changes occur.

## Endpoint × verb authorization/scope matrix

| Endpoint | Verb | Scope | Test |
| --- | --- | --- | --- |
| leagues.players.payload | GET | Connected, assigned user allowed | returns scoped saved draft assets with authenticated roster teams |
| leagues.players.payload | GET | Guest denied | blocks guests from the authenticated roster asset payload |
| leagues.players.payload | GET | Connected user outside league denied | does not expose roster assets from another users unassigned league |
| shared.rosters.show / shared.rosters.players-payload | GET | Existing active-token team scope retained | limits public stats and picks to the shared team; blocks both shared reads after link expiry revocation or disabling |
| Existing cap mutations | Existing verbs | Authorization unchanged; renderer opt-in for selected real team only | Existing feature authorization and league-state mutation cases remain; no mutation route changed |

## Frontend checklist

- Workspace labels `players` as Stats without changing the stored navigation key.
- Real scoped roster rows supply identity and default ordering in both modes.
- Shared sheet receives mode-specific columns/cells and controlled sorting; public
  wrapper opts into its existing summaries with editing disabled.
- Main accordion controls and sort state are retained in one mounted component.
- Column arrows remain plain; absent values sort last and ties retain source order.
- Team, All Players, Free Agents, search, report and rate controls remain available.
- Expanding saved pick disclosures does not fetch or mutate data.
- Cap management remains separate from the summary-free main roster sheet.
- Network, time, global mocks and component cleanup follow existing test fixtures.
- Browser interaction, visual checks, tests and builds have not been run.

## Per-file test counts

- `resources/js/pages/Leagues/LeagueWorkspace.test.js`: 138 `it(...)` declarations.
- `resources/js/pages/Leagues/SharedRoster.test.js`: 53 `it(...)` declarations.
- `tests/Feature/LeaguesAccessTest.php`: 120 `it(...)` declarations.

## Verification

PHP syntax checks passed for the controller and Pest file. Node syntax checks
passed for the two modified frontend test files and the extracted script blocks
of all seven touched/new Vue components. `git diff --check` passed. These checks
do not compile Vue templates or validate browser behavior.
No CI, test suites, frontend builds, imports, migrations or production operations
were run. No migration is required.

Human-run regression commands:

```sh
php artisan test tests/Feature/LeaguesAccessTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js resources/js/pages/Leagues/SharedRoster.test.js
npm run build
```
