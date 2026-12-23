# Shared roster stats and owned draft picks

## Files changed

- `app/Http/Controllers/LeagueController.php`
- `app/Services/SyncFantraxDraftState.php`
- `resources/js/layouts/AppLayout.vue`
- `resources/js/layouts/tools-sheet.test.js`
- `resources/views/leagues/_panel.blade.php`
- `resources/js/pages/Leagues/SharedRoster.vue`
- `resources/js/pages/Leagues/SharedRosterCap.vue`
- `resources/js/pages/Leagues/RosterSheet.vue`
- `resources/js/pages/Leagues/shared-roster.js`
- `resources/js/pages/Leagues/SharedRoster.test.js`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
- `docs/architecture/ui/InertiaAppShell.yaml`
- `docs/architecture/integrations/FantraxDraftStateSync.yaml`
- `docs/integrations/fantrax-responses/get-draft-picks.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/testing/shared-roster-stats-and-picks-review.md`

## Minimum coverage matrix

Coverage means regression cases authored, not tests executed or passing.

| Contract | Coverage | Test name in `LeaguesAccessTest.php` |
| --- | --- | --- |
| Commissioner publishes link → persisted public flag → guest page/JSON stats | COVERED | serves league category values to guests after commissioner link publication |
| Skater and goalie categories | COVERED | keeps goalie scoring categories separate from skater categories |
| Weighted points-only display | COVERED | shows only weighted fantasy point columns for points leagues |
| Missing history | COVERED | returns null rather than zero for a roster player without season stats |
| Supported measured zeros | COVERED | preserves genuine zero category totals |
| Current-season boundary | COVERED | does not substitute an older season when current season stats are absent |
| Missing scoring configuration | COVERED | retains the roster and marks unconfigured scoring unavailable |
| Unmapped category remains visible | COVERED | retains an unmapped league category heading with unavailable values |
| Provider provenance | COVERED | prefers explicitly labelled saved provider values over scouting season totals |
| Provider points and incomplete data | COVERED | calculates points from provider totals without borrowing missing categories from NHL totals |
| Roster and pick team scope | COVERED | limits public stats and picks to the shared team |
| Draft year/round/original owner | COVERED | shows owned future picks with their draft year round and original team when recorded |
| Acquired picks | COVERED | includes picks acquired from another team according to current canonical ownership |
| Transferred-away picks | COVERED | does not return transferred away picks even when the provider id names the shared team |
| Unresolved canonical ownership | COVERED | uses a provider team id only when a canonical pick owner has not been resolved |
| Spent/skipped/completed picks | COVERED | excludes spent picks and completed drafts from owned assets |
| Cross-league isolation | COVERED | does not return picks from another league with a matching provider team id |
| Empty assets | COVERED | renders an explicit empty saved-picks state |
| Year/round order | COVERED | sorts owned picks by draft year then round |
| Unknown tokens | COVERED | does not admit unknown public share tokens |
| Expired/revoked/private links | COVERED | blocks both shared reads after link expiry revocation or disabling (three dataset cases) |
| Picks above players, no public draft tab | COVERED | places owned picks above player sections without a public draft tab |
| Minor membership and current basic totals | COVERED | separates minor roster players after goalies without duplicating them in skaters |
| Minor points-league columns | COVERED | uses basic minor league stats even in points only leagues |
| Season/game-type boundary and no NHL substitution | COVERED | does not substitute NHL totals when current minor stats are absent |
| Minor nulls versus measured zeros | COVERED | keeps missing minor stat values null while preserving measured zeros |
| Different league/team samples | COVERED | keeps different current league and team totals distinct for a minor player |
| Roster rather than prospect classification | COVERED | uses minor roster membership rather than the player prospect flag |
| Minor goalie placement | COVERED | places minor roster goalies in the minor section instead of the active goalie table |
| Independent of scoring configuration | COVERED | keeps minor stats available when league scoring is unconfigured |
| Minor team isolation | COVERED | does not include another teams minor players or their stats |
| Utility, bench and configured slot order | COVERED | preserves league roster slot ordering including utility and bench players |
| Normal minor position order | COVERED | preserves the normal minor roster position order rather than sorting by points |
| Minor goalie columns and decimal rates | COVERED | shows minor goalie columns with decimal rates preserved and no skater stats |
| Missing/zero minor goalie stats | COVERED | keeps missing minor goalie rates unknown and recorded zero wins at zero |
| No pro substitution for missing minor goalie data | COVERED | does not use pro goalie totals for a minor goalie without current stats |
| Both pro cap columns and correct contract year | COVERED | uses current season NHL cap hits for both pro tables |
| Custom salary basis | COVERED | uses saved fantasy salary for custom cap leagues without changing scoring |
| No other-season cap substitution | COVERED | does not substitute another contract season for a missing current cap hit |
| Cap independent of stat/scoring readiness | COVERED | shows cap hit independently of missing season stats and league scoring |
| No cap or SOG in minor tables | COVERED | keeps cap hit out of both minor tables |
| Pro identity and cap before categories | COVERED | places age and pro cap hit before category columns on desktop |
| Minor age without cap or altered stats | COVERED | includes minor player ages without adding cap or changing minor stat columns |
| Missing date of birth | COVERED | keeps age unknown when a player has no date of birth |
| Shared app shell and guest props | COVERED | renders the public roster through the standard Inertia app shell |
| Minor identity and basic data | COVERED | supplies minor identity and basic stats to the shared Vue page |
| Safe public page props | COVERED | does not serialize private model settings or mutation endpoints on the shared Vue page |
| Existing link access bookkeeping | COVERED | retains share access tracking after migrating the page to Inertia |
| Future assets imported, saved and returned on both reads | COVERED | imports future pick ownership and serves it without requiring an unfinished draft |
| Traded-in and traded-away future picks | COVERED | shows acquired future assets by current ownership with the original team label |
| Inventory ownership changes and slot deduplication | COVERED | uses the latest future inventory to remove transferred assets and duplicate draft slots |
| Explicit empty inventory | COVERED | clears saved future assets only for an explicitly empty provider inventory |
| Absent/malformed/conflicting responses | COVERED | retains the last good future inventory on absent malformed or conflicting observations (four dataset cases) |
| Setting preservation, exact duplicate observations, unknown origins | COVERED | preserves unrelated settings while deduplicating repeated future asset observations |
| League isolation for future inventory | COVERED | does not expose another leagues saved future inventory |

New frontend coverage in `SharedRoster.test.js`:

| Contract | Coverage | Cases |
| --- | --- | --- |
| Standard layout, Players/Cap tabs, picks above tables | Authored | layout identity, default panel, navigation/order |
| Column sorting on desktop and mobile | Authored | name, age, numeric categories/cap/rates, heading direction toggle, aria-sort, group isolation, text reset, retained tab state |
| Numeric correctness | Authored | null last in both directions, zeros/negatives, stable ties, source immutability |
| Responsive table | Authored | one visible sortable table for both viewports, keyboard-focusable scroll region, compact identity/age/cap/stat order, minor cap omission, goalie decimals |
| Minimal sort controls | Authored | no dropdowns or standalone direction buttons, no inactive icons, one unstyled active heading arrow, arrow follows changed column |
| Hydrated Cap regression | Authored | selected team rendered immediately, no refetch, no foreign-team fallback, explicit empty state |
| Existing read-only financial values | Authored | canonical totals, saved projections with labels, no mutation inputs or requests |
| Keyboard navigation | Authored | arrow selection and focus movement |
| Explicit Cap loading | Authored | accessible aligned skeletons on either tab, timed saved-value reveal, Pro reopening with other choices retained, fresh interval on rapid/active clicks, team reset, reduced-motion classes and unmount cleanup |
| Future asset presentation | Authored | renders future pick years rounds and origins without inventing slot numbers |
| Full shell canvas and navigation | Authored in tools-sheet.test.js | keeps the full shared roster canvas graphite and restores other page backgrounds on navigation |
| Accordion defaults and group membership | Authored | starts with Pro Roster expanded and Minor League collapsed; keeps skaters and goalies within their matching pro or minor accordion |
| Independent disclosure and accessible closed state | Authored | toggles roster sections independently without fetching data; links disclosure buttons to named regions and makes closed contents inert |
| Preserved sorting and tab choices | Authored | preserves table sorting when a roster accordion closes and reopens; retains accordion choices after visiting Cap and returning to Players |
| Scope reset and native controls | Authored | resets accordion defaults and sorting when the shared team scope changes; uses native disclosure buttons with reduced-motion-aware rotating carets |
| Public summary removal and unified modes | Authored | omits the cap space summary and limits strip from the public roster; keeps Stats as plain text and Cap boxed while sharing compact identity; preserves every group and player order when switching between Stats and Cap; retains a cap-season sort and reset when returning to Stats |
| Compact cap identity and financial presentation | Authored | restores compact cap identity cells and boxed contract amounts; restores custom contract type columns while retaining the saved salary basis |
| RFA/UFA precedence and missing status | Authored | uses the former indigo RFA and green UFA boxes only in the first expiry column; restores the free agent status box beside an already expired player; keeps unknown expiry unknown instead of inventing a free agent box |

## Requirements checklist

1. SATISFIED in implementation: category leagues show configured category headings and separate skater/goalie values; points leagues show FPts using the existing assembler and configured weights.
2. SATISFIED in implementation: regular-season stats use the current fantasy season and selected roster only. Existing season/on-ice/expected-value assembly is reused; no prediction, import or provider request runs.
3. SATISFIED in implementation: provider data is labelled and is not silently completed with unrelated NHL scouting totals. Unavailable values stay null/em dash.
4. Implemented, awaiting checks: saved future inventory uses current Fantrax ownership and same-league original-owner names, independently of completed drafts. Future-covered years replace duplicate/stale canonical slots; other years retain the existing unfinished canonical-slot contract. Unknown pick numbers remain null. Existing sync maintains one normalized snapshot in league settings without roster, draft-event or notification side effects.
5. SATISFIED in implementation: public roster and JSON reads retain token expiry/revocation/public checks. Owned Draft Picks appears above players; the public draft tab and board are omitted. Management and team-selection controls remain hidden.
6. Implemented, awaiting checks: the public Inertia page receives its roster and selects its locked Cap team immediately, preventing a skipped fetch from leaving Cap blank. Existing cap math is reused, including labelled saved projections and expiry helpers.
7. SATISFIED in documentation: canonical sharing rules, UI guidance and the inventory describe the data and scope.
8. SATISFIED in implementation: Minor League follows Goalies in separate skater and goalie tables containing only normalized minor-roster members. Skaters read GP/G/A/PTS/PIM; goalies read W/L/SV/GP/GAA/SV% from current-season regular-season `stats` rows, preserving league/team identity, decimal rates and missing values independently of fantasy scoring. Neither includes SOG or cap hit.
9. SATISFIED in implementation: ordering derives from the existing Teams roster payload. No new player ranking or hardcoded public position order is introduced; configured utility/bench slots and existing minor position ordering are retained.
10. SATISFIED in implementation: both pro tables include nullable current-season cap hit in numeric dollars and the existing compact label, using the league's established cap basis. Cap Hit does not contribute to fantasy scoring and remains available independently of missing player stats.
11. SATISFIED in implementation: age uses the existing player accessor in all four groups and stays null without a date of birth. Desktop identity columns precede scoring categories; pro Cap Hit is the first statistical heading. Existing numeric scoring values and roster order are unchanged.
12. Implemented, awaiting checks: Vue/Inertia AppLayout supplies the standard header, scoreboard and mobile navigation. Public-only graphite styling and pick chips remain. Mobile and desktop share one compact sortable table with sticky identity, age/cap before categories, and table-contained scrolling. Sorting is page-local, stable and reversible without provider requests or global state. Legacy Blade is not mounted by this public route.
13. Implemented, awaiting checks: graphite applies to the full shared shell, including page gutters and mobile navigation clearance, while navigation back to other pages restores their existing backgrounds.
14. Implemented, awaiting checks: future inventory persists even without draft results. Explicit empty lists clear it; missing, malformed or conflicting responses preserve the last good snapshot. Per-league locked settings merge retains unrelated configuration. Existing leagues populate this inventory on their next league/draft sync; no backfill, external call or production operation was executed here.
15. Implemented, awaiting checks: sorting is controlled by column headings on both viewports; dropdowns and standalone direction buttons are removed. Only the active column displays a plain arrow. A text reset restores canonical roster order. The matching existing regression cases are updated without adding a second responsive renderer.
16. Implemented, awaiting checks: Pro Roster defaults open and Minor League closed, each containing its matching skater/goalie tables. Disclosure buttons support native keyboard activation and expose linked region state; closed regions are inert and v-show applies display:none after the animated close. Page-local state preserves independent choices and sorts across toggles/tab changes, and resets for a new shared team. No requests or membership changes occur on toggle.
17. Implemented, awaiting checks: the public `/shared/rosters/{token}` Stats and Cap tabs share compact identity/status/position/age/custom-type columns. Stats retain plain-text values and their prior colours; Cap retains boxed values. Both show the same Pro/Minor skater/goalie groups, retaining local sorting and disclosure state across tabs. Only statistical versus season columns change. Existing indigo RFA/emerald UFA helpers and saved projection precedence remain; the cap summary/space/limit strip is removed from this public view. Authenticated `/leagues` changes from the preceding mistaken commit are reverted; no financial calculations or permissions change.
18. Implemented, awaiting checks: Owned Draft Picks is initially collapsed, available above players on both tabs, independent of Pro/Minor disclosure state, and resets for a new shared team. Expanding it reads saved data without a fetch.
19. Implemented, awaiting checks: every Stats/Cap selection provides a 400 ms row-aligned skeleton, a visible polite status and aria-busy. Each selection reopens Pro Roster, preserving sorting and other accordions. It respects reduced motion and cancels timers on shared-team changes or unmount. Regression timing uses fake timers and performs no requests.

## Endpoint × verb authorization/scope matrix

Public-token reads intentionally permit guests and do not require league membership or commissioner status. The bearer token grants access to one team, not the league.

| Endpoint | Verb | Allow/deny/scope | Mapped coverage |
| --- | --- | --- | --- |
| `shared.rosters.show` | GET | Guest with active published token allowed | serves league category values to guests after commissioner link publication |
| `shared.rosters.players-payload` | GET | Guest with active published token allowed | serves league category values to guests after commissioner link publication |
| Both public reads | GET | Unknown token denied | does not admit unknown public share tokens |
| Both public reads | GET | Expired/revoked/private token denied | blocks both shared reads after link expiry revocation or disabling |
| Both public reads | GET | Another team's roster/board excluded | limits public stats and picks to the shared team |
| Both public reads | GET | Another league's picks excluded | does not return picks from another league with a matching provider team id |
| Both public reads | GET | Another team's minor players excluded | does not include another teams minor players or their stats |
| Both public reads | GET | Future assets follow current owner; other leagues excluded | shows acquired future assets by current ownership with the original team label; does not expose another leagues saved future inventory |
| Share-link create/update (unchanged authorization) | POST/PUT | Commissioner allowed | roster share copy becomes available only after the link is public; new shared-stat suite setup also performs these requests |
| Share-link create (unchanged authorization) | POST | Non-commissioner denied | non commissioners cannot manage roster share links |

## Frontend component checklist

- Page: standard AppLayout, safe public identity props, one locked team, default Stats and keyboard-operable Stats/Cap tabs (existing players/cap internal keys).
- Player sections: canonical default order, per-section sorting on both viewports, missing numeric values last, stable ties and reset. Values remain source-bound; age/cap precede categories.
- Sort controls: one responsive table, keyboard-focusable scroll region, no dropdowns/direction buttons, active arrow rendered as unstyled text only; changing columns removes the prior arrow. Default order has no arrow and text reset is available only after sorting.
- Accordions: pro open/minors closed defaults; native header buttons, named regions and inert closed contents; independent state, preserved sorts, Cap round-trip retention and shared-team reset. Caret/grid/opacity transitions respect reduced motion; v-show hides contents after leave. Browser-level keyboard activation, animation timing and visual checks have not been run.
- Cap: locked-team initialization independent of fetching, compact avatar/team/status/position/age/type layout, boxed contracts and labelled projections, indigo RFA/emerald UFA using existing expiry helpers. The public summary/space/limit strip is absent. No checkboxes, mutations or other-team selection. Missing values remain explicit. Existing financial math is reused.
- States: explicit absent scoring, empty groups/picks and absent contract data. Source labels and decimal formatting retained.
- Shell canvas: whole-page graphite on SharedRoster only, ordinary scrolling, and original background restored on navigation. Future asset chips display year/round/origin and no fabricated pick numbers.
- Lifecycle: local Vue state, no polling, provider calls, local-storage initialization or new global state; shell lifecycle remains existing behavior. Every explicit Stats/Cap click restarts the local timer; shared-team change and unmount cancel it. Pro Roster reopens while sorting and other accordion choices persist.
- Existing public token/auth/scoring cases retained in Pest; mounted component behavior authored in Vitest. Browser/mobile visual checks and executable test suites were not run.

## Per-file test count

`tests/Feature/LeaguesAccessTest.php`: **131 `it(...)` declarations**. The latest follow-up adds seven cases for future inventory, including a four-case invalid-response dataset. Import action uses fake Fantrax responses, persists normalized settings and then reads via guest HTTP. Existing authorization/scoring coverage remains; time and queues are controlled and stray requests prevented.

`resources/js/pages/Leagues/SharedRoster.test.js`: **62 `it(...)` declarations**. The actual public page and real cap helpers are mounted. Regression cases cover identical Stats/Cap identity with plain-text Stats values and boxed Cap cells, group and player-order retention in both directions, cap-season sorting/reset, absence of the summary strip, readonly saved contracts/projections and expiry badges, independent/inert Pro/Minor/Picks accordions, no-fetch tab changes, scoped-team resets, preserved minor league/team rows and goalie decimal rates. Time is frozen, accidental requests fail, and Vue mounts/timers/globals are cleaned up after each case. No snapshots, sleeps or provider access are used.

`resources/js/layouts/tools-sheet.test.js`: **30 `it(...)` declarations**. One additional case mounts the actual AppLayout for SharedRoster and navigates to Dashboard to assert route-scoped canvas state. Existing shell network mocks, frozen time and cleanup are reused.

## Checks actually run

- `php -l app/Http/Controllers/LeagueController.php`: passed.
- `php -l tests/Feature/LeaguesAccessTest.php`: passed.
- `php -l app/Services/SyncFantraxDraftState.php`: static syntax check only.
- `node --check resources/js/pages/Leagues/shared-roster.js`: static syntax check only.
- `node --check resources/js/pages/Leagues/SharedRoster.test.js`: passed, static syntax only.
- Extracted `SharedRoster.vue`, `RosterSheet.vue` and `SharedRosterCap.vue` scripts checked with `node --input-type=module --check`: passed; this does not compile or validate the Vue template.
- `node --check resources/js/layouts/tools-sheet.test.js`: static syntax check only.
- `git diff --check`: passed.
- Tests, CI, frontend builds and browser checks: not run, per repository execution policy.
- Imports, migrations, provider calls and production operations: not run.

Human-run regression command:

```sh
php artisan test tests/Feature/LeaguesAccessTest.php
npx vitest run resources/js/pages/Leagues/SharedRoster.test.js
npx vitest run resources/js/layouts/tools-sheet.test.js
```

No migration is required. Future asset availability requires the next normal
league/draft sync to save Fantrax's future inventory; public reads do not trigger
that work. NHL values describe current-season scouting totals, not retroactively
earned fantasy production.


## Saved-data-only entry and bounded read follow-up

The visit-triggered Fantrax refresh, its POST route, loading gate and strict
shared-refresh service helpers were removed. The page and saved JSON route now
read the token-bound team's existing data. No visit, source-age condition,
missing field, tab action or accordion action calls Fantrax or dispatches work.
Existing automated queue updates, configured API authentication and ordinary
account/league/draft refresh jobs are unchanged. Access bookkeeping is retained.

### Files changed

- `app/Http/Controllers/LeagueController.php`
- `app/Services/PlatformLeaguePlayerStatService.php`
- `app/Services/PlatformLeagueScoringCategoryService.php`
- `app/Services/SyncFantraxLeague.php`
- `app/Services/SyncFantraxDraftState.php`
- `routes/web.php`
- `resources/js/pages/Leagues/SharedRoster.vue`
- `resources/js/pages/Leagues/SharedRoster.test.js`
- `tests/Feature/LeaguesAccessTest.php`
- Canonical sharing, UI, Fantrax integration, enum and inventory documentation.

### Minimum coverage matrix

| Contract | Coverage | Mapped regression |
| --- | --- | --- |
| Saved data rendered immediately; no request/loading gate | COVERED | renders saved roster and picks immediately without a request or loading gate |
| Legacy refresh URL cannot reactivate refresh | COVERED | does not invoke a legacy refresh URL supplied with saved page data |
| Public GET page/JSON have no provider/queue work | COVERED | renders saved roster and picks without a refresh URL or provider and queue work |
| Restrict roster query before eager loading | COVERED | restricts the roster query to the shared team before loading any players |
| Bounded provider-stat reads, unchanged unbounded default, empty scope | COVERED | can bound provider-stat reads to supplied canonical player IDs |
| Scoring dictionary eager loading | COVERED | loads scoring dictionary mappings once for a category collection |
| JSON cap adjustment isolation | COVERED | scopes cap adjustment JSON to the shared team as well as its page |
| Existing source identity and presentation | COVERED | Existing public season/category/points/minor/cap/sorting/disclosure cases retained |
| Existing token authorization | COVERED | does not admit unknown public share tokens; blocks both shared reads after link expiry revocation or disabling; limits public stats and picks to the shared team |

### Requirements checklist

1. SATISFIED in code: saved roster/picks render immediately; initial loading and Retry gates are removed.
2. SATISFIED in code: no public refresh endpoint, Fantrax call or dispatched job remains on this path.
3. SATISFIED in code: roster SQL filters the token-bound team before eager loading; provider season stats and observed contract codes use the selected team/player scope. No team is chosen from request input.
4. SATISFIED in code: eligibility still uses the existing cross-membership resolver for those selected players. Normal authenticated league-wide callers retain their default query scope.
5. SATISFIED in code: dictionary relations are eager-loaded rather than queried once per scoring category. Scoring fields, formulas and values remain unchanged.
6. SATISFIED in code: existing automated queues, API key handling, roster ownership, cap math and token validity are preserved.
7. SATISFIED in authored tests: frozen time and HTTP/queue fakes cover saved-only entry; no new test suite or dependency was added.

### Endpoint × verb authorization/scope matrix

| Route | Verb | Scope | Coverage |
| --- | --- | --- | --- |
| shared.rosters.show | GET | Active public token, guest permitted | Existing commissioner publish → saved HTTP read cases; renders saved roster and picks without a refresh URL or provider and queue work |
| shared.rosters.players-payload | GET | Same active public token and single-team scope | limits public stats and picks to the shared team; restricts the roster query to the shared team before loading any players |
| Both reads | GET | Unknown, private, revoked, expired denied | does not admit unknown public share tokens; blocks both shared reads after link expiry revocation or disabling |
| Saved JSON | GET | Other teams' cap adjustments excluded | scopes cap adjustment JSON to the shared team as well as its page |

### Frontend component checklist

- Initial render uses supplied saved rows and picks, including missing-data states.
- The page has no fetch, refresh URL binding, mount refresh, source-age check,
  freshness retry, or queue-dispatch control.
- Existing Cap cell loading transition remains an explicit local tab animation;
  it never fetches or saves provider data.
- Stats text, Cap badges, shared layout, grouping, ordering, default disclosures,
  source labels, keyboard navigation and reduced motion remain existing behavior.

### Counts and checks

- `LeaguesAccessTest.php`: 131 `it(...)` declarations.
- `SharedRoster.test.js`: 62 `it(...)` declarations.
- PHP syntax, JavaScript syntax and whitespace checks passed.
- Tests, builds, browser checks, migrations, deployments and production operations
  were not run. No migration is required.

The prior saved JSON read was measured read-only at 2.753 seconds and 98 queries,
before these selected-team and dictionary-loading changes. That is baseline
evidence, not a performance claim for the new implementation. End-to-end timing
requires verification after normal deployment.


## Short public URL aliases

### Files changed

- `database/migrations/2026_12_23_000001_add_shortcodes_to_platform_team_roster_share_links.php`
- `app/Models/PlatformTeamRosterShareLink.php`
- `app/Http/Controllers/PlatformTeamRosterShareLinkController.php`
- `app/Http/Controllers/LeagueController.php`
- `routes/web.php`
- `tests/Feature/LeaguesAccessTest.php`
- Canonical sharing, UI, enum, schema and inventory docs; this review.

### Minimum coverage matrix

| Contract | Coverage | Mapped case |
| --- | --- | --- |
| New short alias, hashed/encrypted storage, Copy Link and stable inventory URL | COVERED | creates encrypted short aliases and returns the compact URL from commissioner inventory |
| Both page/JSON paths retain saved team scope and no acquisition | COVERED | serves the same saved roster and picks through short and existing long URLs |
| Private/revoked/expired applies to both aliases | COVERED | keeps the same validity rules for both roster URL formats (three-state dataset) |
| Unknown, malformed and case-sensitive code rejection | COVERED | does not resolve unknown malformed or differently cased shortcodes |
| Migration backfill preserves original token and metadata | COVERED | retains legacy tokens when assigning aliases to existing links in the migration |
| Collision handling and bounded attempts | COVERED | retries shortcode allocation when an existing alias is generated; bounds repeated shortcode collisions instead of looping indefinitely |
| Same record and access count | COVERED | shares access counters across short and long aliases without creating a second share record |
| Legacy-only row URL fallback without rotation | COVERED | can still copy a legacy link without regenerating its token when no alias exists |

### Requirements checklist

1. SATISFIED in code: preferred public URLs are `/public/r/{shortcode}` with a random twelve-character case-sensitive alphanumeric alias.
2. SATISFIED in code: original long-token page and JSON routes, values and access semantics remain intact.
3. SATISFIED in code: both aliases use one record, team, expiry, private/public state, revocation and counters; no redirect or new permission grant is required.
4. SATISFIED in code: Copy Link/inventory use the short alias when available. Reads do not allocate aliases or write new share records.
5. SATISFIED in code: new aliases are encrypted with a unique hashed lookup. Generation is bounded; plaintext is not persisted.
6. SATISFIED in authored migration/tests: existing records receive aliases without token rotation or validity changes; rollback retains old token storage. New migration is additive and was not run here.
7. SATISFIED in scope: saved roster data, cap/scoring values, UI layout and automated updates are unchanged; no frontend files or provider calls are involved.

### Endpoint × verb auth/scope matrix

| Endpoint | Verb | Scope | Mapped coverage |
| --- | --- | --- | --- |
| public.rosters.show + public.rosters.players-payload | GET | Guest with active public shortcode allowed, existing single-team data only | serves the same saved roster and picks through short and existing long URLs |
| Both short reads | GET | Private/revoked/expired denied | keeps the same validity rules for both roster URL formats |
| Both short reads | GET | Unknown/malformed/wrong-case denied | does not resolve unknown malformed or differently cased shortcodes |
| Legacy page/JSON routes | GET | Existing long tokens remain valid and subject to the same checks | serves the same saved roster and picks through short and existing long URLs; keeps the same validity rules for both roster URL formats |
| Commissioner inventory | GET | Existing authorized manager may retrieve compact Copy Link URL | creates encrypted short aliases and returns the compact URL from commissioner inventory |
| Existing management routes | POST/PUT/DELETE | Existing commissioner/team scope and denial checks unchanged | roster share copy becomes available only after the link is public; non commissioners cannot manage roster share links |

### Frontend component checklist

Not applicable to implementation: no Vue/Blade component changed. Existing link
inventory consumes the same `url` and `copy_enabled` fields. Both public routes
render `Leagues/SharedRoster`, retaining the standard graphite AppLayout.

### Counts and checks

`LeaguesAccessTest.php`: 131 `it(...)` declarations. New migration/collision tests
use deterministic generated aliases with generators restored in finally blocks.
Existing frozen time and HTTP/queue fakes remain in place.

PHP syntax and whitespace checks passed. Tests, builds, migrations and production
writes were not run. The explicit migration up/down calls are authored test
cases only, not operations executed during this task.

**Migration required:**

```sh
php artisan migrate --path=database/migrations/2026_12_23_000001_add_shortcodes_to_platform_team_roster_share_links.php
```

Run the migration before creating or copying short links. Legacy long URLs keep
working with their original values and validity. Human-run regression command:

```sh
php artisan test tests/Feature/LeaguesAccessTest.php
```


## Every-tab loading follow-up · December 23, 2026

Approved scope: every Stats/Cap click (including the active tab) shows local
loading feedback and reopens Pro Roster. No acquisition, requests or jobs added.

| Requirement | Authored coverage |
| --- | --- |
| Both directions, fresh timer on rapid switching | starts a fresh Stats loading transition when returning immediately from Cap |
| Active Cap click restarts feedback | restarts loading when the active Cap tab is clicked again |
| Initial active Stats click, Pro reopening in either mode, sort and other disclosures retained | loads on the initially active Stats tab and reopens Pro without resetting other choices |
| Accessible skeleton and visible preparation status | accessible row-aligned loading case plus active Stats case |
| Reduced motion, shared-team reset, unmount cleanup | existing lifecycle cases updated to the 400 ms interval |

Requirements checklist: both tabs and repeated clicks covered; initial saved
rendering remains immediate; stats formatting and boxed cap values unchanged;
no provider calls or jobs; no authorization or scope changes. Existing public
short/long alias authorization and team-scope matrix above remains applicable.
Frontend checklist: page-local state; native keyboard tabs retained; aria-busy and
polite visible status; reserved status space avoids shifting content; reduced
motion; superseded timer cancellation and unmount cleanup.

Per-file count: SharedRoster.test.js now has 62 it declarations; backend suites
are unchanged. Tests, builds and browser checks were not run under repository
execution policy. Static JavaScript syntax and diff whitespace checks only.


## App-wide loading overlay · December 23, 2026

This approved follow-up replaces the previous header spinner and value-cell
skeletons with reusable AppLoadingOverlay. The prior skeleton expectations above
are historical; the following matrix describes the current implementation.

Files: resources/js/components/AppLoadingOverlay.vue;
resources/js/pages/Leagues/SharedRoster.vue and SharedRoster.test.js;
docs/architecture/ui/AppLoadingOverlay.yaml and LeagueRosterSheet.yaml;
docs/UI_DESIGN.md; docs/ARCHITECTURE_INVENTORY.md; this review.

| Requirement | Authored coverage (not executed) |
| --- | --- |
| Full-app teleport, accessible label, no cell skeleton | shows the app-wide loading overlay when switching Stats to Cap |
| Viewport backdrop and navigation stacking, mounted roster, no header spinner | covers the entire viewport above app navigation without moving roster content |
| Immediate saved rendering, expiry and subsequent Stats selection | keeps the app-wide overlay absent on initial saved rendering and after expiry |
| Rapid switches and active-tab clicks restart timer | starts a fresh Stats loading transition when returning immediately from Cap; restarts loading when the active Cap tab is clicked again |
| Pro reopening, other disclosures and sort retained | loads on the initially active Stats tab and reopens Pro without resetting other choices |
| Shared-team reset, reduced motion and unmount removal | resets pending cap loading for another shared team and respects reduced motion; cleans up the pending cap-loading timer when the public page unmounts |

1. SATISFIED in authored code: controlled reusable component with no requests,
   jobs, timers or global state of its own.
2. SATISFIED in authored code: entire-app dimming and centered animation on every
   roster tab click; underlying content remains mounted.
3. SATISFIED in authored code: old header spinner and cell skeletons removed from
   this page; sort, disclosure and saved-only behavior retained.

Endpoint/auth/scope matrix: no endpoint, permission or data-scope changes; existing
public alias and token-bound-team cases above remain applicable.
Frontend checklist: body teleport, polite atomic status, decorative spinner,
reduced motion, active/inactive transitions, timer replacement, shared-team reset,
unmount cleanup, no network requests and no global state are covered by the
page suite using the real reusable component and controlled fake timers.
Per-file count: SharedRoster.test.js has 64 it declarations. No new test file or
backend test modifications. Tests, builds and browser checks not run per execution
policy; only static JavaScript syntax and diff whitespace checks performed.


## Accordion reset correction · December 23, 2026

Every Stats/Cap selection (including active-tab selection and keyboard navigation)
opens Pro Roster and closes Minor League and Owned Draft Picks. Sorting and the
existing full-app loading overlay remain unchanged. This supersedes earlier
statements about retaining Minor/Picks disclosure choices across tabs.

Coverage matrix (authored, not executed):

| Requirement | Regression case |
| --- | --- |
| Cap to Stats closes both other sections | resets accordion defaults after visiting Cap and returning to Players |
| Stats to Cap closes both other sections without removing saved picks | closes other accordions while keeping saved draft picks available on Cap |
| Active Stats selection resets disclosures; sorting and overlay retained | loads on the initially active Stats tab and resets accordions while retaining sorting |
| Sorting survives timed overlay dismissal | removes the overlay after the tab transition while retaining sorting |

Requirements checklist: tab resets implemented; independent toggling within a tab
preserved; canonical sorting, saved data and full-app overlay unchanged.
Frontend checklist: local state only; native buttons, inert closed content and
existing motion retained; no requests or jobs introduced. No endpoint/auth/scope
changes; existing public-route coverage remains applicable.
Per-file count: SharedRoster.test.js remains 64 it declarations. Static syntax
and whitespace checks only; tests/builds were not run under execution policy.


## Render-driven overlay correction · December 23, 2026

The fixed-duration transition is removed. Overlay display precedes roster updates;
dismissal waits for Vue DOM rendering and a browser paint opportunity. Page-local
selection versions cancel obsolete work; shared-team changes and unmount cancel
pending animation frames. No new requests, jobs, global state or API changes.

| Requirement | Authored regression coverage |
| --- | --- |
| Overlay paints before expensive content changes | paints the loading overlay before changing tab content |
| Elapsed time cannot dismiss an unfinished render | keeps loading until the latest tab has rendered and painted |
| Obsolete selection cannot update roster or dismiss latest overlay | cancels an obsolete selection before it changes the roster |
| Active-tab feedback and lifecycle cancellation | restarts rendering feedback when the active Cap tab is clicked again; existing team reset and unmount cases |

Requirements checklist: no fixed timeout; overlay before work; dismissal after
render/paint; Pro open and others closed; sorting and saved-only reads preserved.
Frontend checklist: real overlay component, explicit controlled animation-frame
queue, frozen clock, no network, keyboard selection, cancellation and cleanup.
Endpoint/auth/scope checklist: unchanged, existing public-route matrix applies.
Per-file count: SharedRoster.test.js has 66 it declarations. Previous timed-loading
statements and test names above are historical and superseded by this section.
Static syntax and whitespace checks passed. Tests, build and browser checks were
not run under repository execution policy.


## Zero-pick app-server refresh · December 23, 2026

Approved: a valid public shared-page visit with zero owned picks reads Fantrax
rosters and picks directly on the app server, then updates only the shared team.
This supersedes earlier unconditional saved-only statements for page entry.
Standalone JSON reads, existing nonzero inventories and client tabs remain
saved-only. This is a code change; no live sync or production data write was run.

Changed implementation: LeagueController.php, SyncFantraxLeague.php,
SyncFantraxDraftState.php and SharedRoster.vue. Tests: LeaguesAccessTest.php and
SharedRoster.test.js. Canonical contracts updated under architecture/community,
architecture/integrations and architecture/ui, plus UI_DESIGN.md, fantrax-api.md
and the derived ARCHITECTURE_INVENTORY.md. Existing JSON settings hold team
observation timestamps; no migration or new endpoint.

| Requirement | Authored coverage (not executed) |
| --- | --- |
| Page visit -> provider requests -> DB -> HTTP page/JSON | refreshes a zero-pick shared team before rendering and persists its current roster and picks |
| Both public aliases; subsequent saved read avoids repeated acquisition | refreshes missing picks through the shortcode page as well as the legacy route |
| Other-team isolation and retained pick ownership | preserves other teams roster and picks when a missing shared inventory is refreshed |
| Failed provider responses preserve data and surface generic error | keeps saved roster data and reports an error if the picks response is rejected |
| Reject malformed inventory before roster mutation | rejects malformed future inventories without partially updating the selected roster |
| Reject missing selected team without substituting a foreign roster | does not use a foreign team when the shared team is absent from Fantrax |
| Legitimate zero result still records observation and refreshes roster | records a valid zero-pick observation and still refreshes roster metadata |
| No acquisition on standalone JSON reads | keeps standalone shared JSON reads saved-only when no picks are present |
| Concurrent visits coalesced | does not duplicate a shared refresh while another visitor holds the team lock |
| Failed-refresh UI retains content | shows a failed provider refresh without hiding the saved roster |

Requirements checklist: selected-team persistence; two authenticated reads only;
no league-info/history sync or jobs; transactional preservation on malformed or
rejected responses; team-only timestamps; existing canonical identity and metadata
resolution; no layout/tab/sort changes apart from generic refresh error.

Endpoint/verb/auth/scope checklist:

| Endpoint | Verb / scope | Existing or added coverage |
| --- | --- | --- |
| shared.rosters.show and public.rosters.show | GET, guest with valid published token | zero-pick refresh and both-alias cases above |
| Both public page/JSON aliases | GET, expired/revoked/private blocked before refresh | keeps the same validity rules for both roster URL formats |
| Shortcode aliases | GET, unknown/malformed/case mismatch blocked | does not resolve unknown malformed or differently cased shortcodes |
| Shared refresh | token-bound team only; league response cannot change other teams | preserves other teams roster and picks when a missing shared inventory is refreshed |
| Shared JSON aliases | GET, saved-only token-bound data | standalone JSON and existing short/long parity cases |

Frontend checklist: generic role=alert only on failure, saved content retained,
no credential leakage, client requests or jobs. Existing full-screen tab loading,
Pro-only accordion defaults and sorting remain unchanged.
Per-file counts: LeaguesAccessTest.php 140 it declarations; SharedRoster.test.js
67 it declarations. Tests, CI, builds and live imports were not run. Static PHP
lint, JavaScript script syntax and whitespace checks only.
