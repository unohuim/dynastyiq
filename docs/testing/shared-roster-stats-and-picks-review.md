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
| Explicit Cap loading | Authored | accessible aligned skeletons, timed saved-value reveal with retained roster/disclosures, cancellation on Stats/team changes, repeated-click guard, reduced-motion classes and unmount cleanup |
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
19. Implemented, awaiting checks: explicit Stats-to-Cap navigation provides a 200 ms row-aligned skeleton and fade, aria-busy and a polite status. It preserves identities, dimensions and roster state, respects reduced motion and cancels timers on Stats/team changes or unmount. Regression timing uses fake timers and performs no requests.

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
- Lifecycle: local Vue state, no polling, provider calls, local-storage initialization or new global state; shell lifecycle remains existing behavior. The explicit Cap-loading timer cancels on return to Stats, shared-team change and unmount; repeated active-tab clicks do not restart it.
- Existing public token/auth/scoring cases retained in Pest; mounted component behavior authored in Vitest. Browser/mobile visual checks and executable test suites were not run.

## Per-file test count

`tests/Feature/LeaguesAccessTest.php`: **126 `it(...)` declarations**. The latest follow-up adds seven cases for future inventory, including a four-case invalid-response dataset. Import action uses fake Fantrax responses, persists normalized settings and then reads via guest HTTP. Existing authorization/scoring coverage remains; time and queues are controlled and stray requests prevented.

`resources/js/pages/Leagues/SharedRoster.test.js`: **66 `it(...)` declarations**. The actual public page and real cap helpers are mounted. Regression cases cover identical Stats/Cap identity with plain-text Stats values and boxed Cap cells, group and player-order retention in both directions, cap-season sorting/reset, absence of the summary strip, readonly saved contracts/projections and expiry badges, independent/inert Pro/Minor/Picks accordions, no-fetch tab changes, scoped-team resets, preserved minor league/team rows and goalie decimal rates. Time is frozen, accidental requests fail, and Vue mounts/timers/globals are cleaned up after each case. No snapshots, sleeps or provider access are used.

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


## API-first shared entry follow-up

Files additionally changed: `routes/web.php`, `LeagueController.php`,
`SyncFantraxLeague.php`, `SyncFantraxDraftState.php`, `SharedRoster.vue`, the two
existing regression suites, and their canonical integration/UI documentation.
The Fantrax API-key change is included in the same delivery; its caller inventory
and tests are recorded in `fantrax-api-key-review.md`.

The previously documented no-request behavior still applies to hydrated tab,
sort and accordion actions. It no longer describes initial Fantrax page entry:
that entry now requires a token-bound POST refresh before any roster/picks are
rendered. The initial Inertia props remain compatible, but saved rows are hidden
behind the fresh-load gate. Non-Fantrax pages retain their existing saved reads.

### Minimum coverage matrix

| Contract | Coverage | Case |
| --- | --- | --- |
| Page supplies refresh action without executing provider work in GET | COVERED | offers a fresh Fantrax refresh URL on the shared page without running an import in the initial GET |
| Guest POST → API → DB → saved GET, token scope | COVERED | refreshes a guest shared roster and future picks then reads the saved team-scoped result |
| Unknown/private/revoked/expired token rejection | COVERED | does not refresh provider data for invalid or inaccessible shared tokens (four-case dataset) |
| Required API failure has no successful cached response | COVERED | does not expose a saved roster as success when a shared provider refresh fails |
| Atomic roster/pick validation | COVERED | rolls back the shared refresh if future-pick data is absent or malformed |
| Exact provider team identity | COVERED | requires Fantrax to return the token-bound team before saving a public refresh |
| Existing league-sync concurrency protection | COVERED | respects the existing league-sync execution lock during a public refresh |
| Shared JSON adjustment isolation | COVERED | scopes cap adjustment JSON to the shared team as well as its page |
| Error releases lock; valid empty inventory | COVERED | releases the shared refresh lock after failure and accepts an explicit fresh empty pick list on retry |
| Skeleton instead of old rows; POST transport | COVERED | hides saved roster and picks while fetching fresh Fantrax data on entry |
| Fresh response gate and default disclosures | COVERED | renders the refreshed roster and picks only after both arrive successfully |
| Failure without stale fallback | COVERED | shows an error and Retry instead of falling back to the saved roster |
| Retry success | COVERED | retries a failed fresh roster request and reveals the successful result |
| Foreign/incomplete response rejection | COVERED | rejects a refreshed response for another team before displaying any roster; does not accept an incomplete refresh response as a ready roster |
| Reduced motion and navigation cancellation | COVERED | keeps the loading skeleton reduced-motion aware and aborts its request on navigation |

### Requirements checklist

1. SATISFIED in code: no saved roster/pick rows are visible before Fantrax refresh success.
2. SATISFIED in code: three required API reads precede transactional reuse of existing roster/asset persistence; current draft polling and pick notifications are omitted.
3. SATISFIED in code: POST validates the active public token, ignores client league/team selectors and returns only the shared team. CSRF and throttling remain server-owned.
4. SATISFIED in code: existing league-sync lock prevents competing public/background snapshots; failures release it and offer Retry.
5. SATISFIED in code: error, malformed or mismatched source data cannot become a successful old-roster response; invalid future picks roll back roster/settings changes.
6. SATISFIED in code: identity, cap/financial rules, scoring, minor data, tab order, sort state and accordion defaults remain existing behavior after hydration.
7. SATISFIED in authored tests: frozen clocks and mocked provider/network paths preserve determinism. No new frontend test suite was created.

### Endpoint × verb authorization/scope matrix

| Route | Verb | Scope | Mapped coverage |
| --- | --- | --- | --- |
| shared.rosters.refresh | POST | Guest with active public token allowed | refreshes a guest shared roster and future picks then reads the saved team-scoped result |
| shared.rosters.refresh | POST | Unknown, private, revoked, expired denied before API | does not refresh provider data for invalid or inaccessible shared tokens |
| shared.rosters.refresh | POST | Client team override ignored; no foreign roster/picks | refreshes a guest shared roster and future picks then reads the saved team-scoped result |
| shared.rosters.refresh | POST | Existing league sync owns lock → 409 | respects the existing league-sync execution lock during a public refresh |
| shared.rosters.players-payload | GET | Fresh saved result and adjustments remain one-team scoped | refreshes a guest shared roster and future picks then reads the saved team-scoped result; scopes cap adjustment JSON to the shared team as well as its page |

CSRF rejection and rate-limit behavior use existing Laravel web/throttle
middleware; dedicated middleware execution tests were not added. Public token
permission intentionally does not depend on authenticated membership.

### Frontend component checklist

- Mount: loading is true on the first render whenever refreshUrl is present;
  saved rows and tabs stay outside the rendered tree until success.
- Request: same-origin POST, JSON headers, existing CSRF meta token and abort
  signal; no caller-controlled league/team IDs.
- Success: exactly one matching team plus roster groups and pick list is required;
  refreshed props hydrate both existing tables without a second provider call.
- Failure: inline alert/Retry, no stale roster fallback, no raw backend error.
- Lifecycle: abort on navigation or scope change, discard aborted results, and
  preserve existing Cap-loading/disclosure behavior after the fresh load.
- Motion: compact graphite skeleton, polite status/aria-busy and reduced-motion
  placeholders. Browser layout, animation and focus behavior remain unexecuted.

### Checks and counts

- `LeaguesAccessTest.php`: 126 `it(...)` declarations.
- `SharedRoster.test.js`: 66 `it(...)` declarations.
- PHP syntax checks, JavaScript syntax checks and whitespace checks passed.
- Executable tests, builds, browser checks, migrations and production writes were
  not run. No migration is required.
