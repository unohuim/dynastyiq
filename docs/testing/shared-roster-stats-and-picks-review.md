# Shared roster stats and owned draft picks

## Files changed

- `app/Http/Controllers/LeagueController.php`
- `resources/views/leagues/public-roster.blade.php`
- `resources/views/leagues/_panel.blade.php`
- `resources/views/leagues/_shared-roster-stats.blade.php`
- `resources/views/leagues/_shared-roster-picks.blade.php`
- `resources/views/leagues/_shared-roster-value.blade.php`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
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
| Shared mobile source/context/grid | COVERED | renders mobile player context before labelled stat grids |
| Minor mobile context | COVERED | keeps the mobile minor layout free of cap while showing age and basic stats |

## Requirements checklist

1. SATISFIED in implementation: category leagues show configured category headings and separate skater/goalie values; points leagues show FPts using the existing assembler and configured weights.
2. SATISFIED in implementation: regular-season stats use the current fantasy season and selected roster only. Existing season/on-ice/expected-value assembly is reused; no prediction, import or provider request runs.
3. SATISFIED in implementation: provider data is labelled and is not silently completed with unrelated NHL scouting totals. Unavailable values stay null/em dash.
4. SATISFIED in implementation: unspent canonical picks are limited to the shared team and platform league, including supported unresolved-provider ownership. Original team/year are shown only when recorded.
5. SATISFIED in implementation: public roster and JSON reads retain token expiry/revocation/public checks. Owned Draft Picks appears above players; the public draft tab and board are omitted. Management and team-selection controls remain hidden.
6. SATISFIED in implementation: the server-rendered public roster is already hydrated, preventing an immediate duplicate roster/stats fetch. Existing cap access remains available.
7. SATISFIED in documentation: canonical sharing rules, UI guidance and the inventory describe the data and scope.
8. SATISFIED in implementation: Minor League follows Goalies in separate skater and goalie tables containing only normalized minor-roster members. Skaters read GP/G/A/PTS/PIM; goalies read W/L/SV/GP/GAA/SV% from current-season regular-season `stats` rows, preserving league/team identity, decimal rates and missing values independently of fantasy scoring. Neither includes SOG or cap hit.
9. SATISFIED in implementation: ordering derives from the existing Teams roster payload. No new player ranking or hardcoded public position order is introduced; configured utility/bench slots and existing minor position ordering are retained.
10. SATISFIED in implementation: both pro tables include nullable current-season cap hit in numeric dollars and the existing compact label, using the league's established cap basis. Cap Hit does not contribute to fantasy scoring and remains available independently of missing player stats.
11. SATISFIED in implementation: age uses the existing player accessor in all four groups and stays null without a date of birth. Desktop identity columns precede scoring categories; pro Cap Hit is the first statistical heading. Existing numeric scoring values and roster order are unchanged.
12. SATISFIED in implementation: public-only graphite styling replaces its duplicated hero, and mobile rows use identity/context before labelled stat grids. Pick chips wrap. Desktop and mobile reuse a value-only partial; no new interactive runtime, polling, global state or provider request is introduced.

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
| Share-link create/update (unchanged authorization) | POST/PUT | Commissioner allowed | roster share copy becomes available only after the link is public; new shared-stat suite setup also performs these requests |
| Share-link create (unchanged authorization) | POST | Non-commissioner denied | non commissioners cannot manage roster share links |

## Frontend component checklist

No Vue/JavaScript component files change. The existing unmigrated public Blade shell retains its navigation with public-only styling; stat/pick content remains server-rendered. HTTP assertions cover desktop heading order, mobile identity-before-grid markup, names, missing-data content, picks and exclusion of other-team content. Existing scoring and scope cases remain. Desktop/mobile variants share rows and value formatting; CSS hides the inactive variant. Responsive grid widths, wrapping and table overflow are defined with Tailwind. Browser/mobile visual checks and interactive tab checks were not run. No new global state or executable script blocks are introduced.

## Per-file test count

`tests/Feature/LeaguesAccessTest.php`: **108 `it(...)` declarations**. The initial shared-stats change added 21; minor-roster/order added 12; goalie/cap added eight; this responsive-age/order follow-up adds five and updates affected assertions (the link-denial case expands into three cases). The additions freeze time, prevent stray HTTP, fake queues and exercise the actual scoring assembler and saved model reads.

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
