# Shared roster stats and owned draft picks

## Files changed

- `app/Http/Controllers/LeagueController.php`
- `resources/views/leagues/public-roster.blade.php`
- `resources/views/leagues/_panel.blade.php`
- `resources/views/leagues/_shared-roster-stats.blade.php`
- `resources/views/leagues/_shared-roster-picks.blade.php`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/UI_DESIGN.md`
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

## Requirements checklist

1. SATISFIED in implementation: category leagues show configured category headings and separate skater/goalie values; points leagues show FPts using the existing assembler and configured weights.
2. SATISFIED in implementation: regular-season stats use the current fantasy season and selected roster only. Existing season/on-ice/expected-value assembly is reused; no prediction, import or provider request runs.
3. SATISFIED in implementation: provider data is labelled and is not silently completed with unrelated NHL scouting totals. Unavailable values stay null/em dash.
4. SATISFIED in implementation: unspent canonical picks are limited to the shared team and platform league, including supported unresolved-provider ownership. Original team/year are shown only when recorded.
5. SATISFIED in implementation: public roster and JSON reads retain token expiry/revocation/public checks. The public Draft Picks view replaces the league-wide draft board; management and team-selection controls remain hidden.
6. SATISFIED in implementation: the server-rendered public roster is already hydrated, preventing an immediate duplicate roster/stats fetch. Existing cap access remains available.
7. SATISFIED in documentation: canonical sharing rules, UI guidance and the inventory describe the data and scope.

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
| Share-link create/update (unchanged authorization) | POST/PUT | Commissioner allowed | roster share copy becomes available only after the link is public; new shared-stat suite setup also performs these requests |
| Share-link create (unchanged authorization) | POST | Non-commissioner denied | non commissioners cannot manage roster share links |

## Frontend component checklist

No Vue/JavaScript component files change. The existing unmigrated public Blade shell retains its navigation; new stat/pick content is server-rendered. HTTP assertions cover rendered headings, values, names, missing-data content, picks and exclusion of other-team content. Container overflow is constrained with Tailwind; browser/mobile visual checks were not run. No new global state or executable script blocks are introduced.

## Per-file test count

`tests/Feature/LeaguesAccessTest.php`: **83 `it(...)` declarations**, including **21 added declarations** (the link-denial case expands into three cases). The additions freeze time, prevent stray HTTP, fake queues and exercise the actual scoring assembler and saved model reads.

## Checks actually run

- `php -l app/Http/Controllers/LeagueController.php`: passed.
- `php -l tests/Feature/LeaguesAccessTest.php`: passed.
- `git diff --check`: passed.
- Tests, CI, frontend builds and browser checks: not run, per repository execution policy.
- Imports, migrations, provider calls and production operations: not run.

Human-run regression command:

```sh
php artisan test tests/Feature/LeaguesAccessTest.php
```

No migration is required. Pick availability is limited to saved canonical draft records; this change does not import additional future-pick inventories. NHL values describe current-season scouting totals, not retroactively earned fantasy production.
