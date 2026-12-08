# Matchup Projection and remaining-week automation review

Historical review for `a02f3671`. The season-rate Projection implementation and
its source-selection tests are superseded by
[Saved game forecasts and Sunday previews](matchup-saved-game-forecasts-review.md).

## Files changed

- `app/Services/FantraxLeagueService.php`
- `app/Services/ScheduledProcessManager.php`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `resources/js/pages/Admin/GamePredictions.vue`
- `resources/js/pages/Admin/game-predictions.test.js`
- `tests/Feature/LeagueMatchupPerformanceTest.php`
- `tests/Feature/NhlGamePredictionAutomationTest.php`
- `docs/architecture/application/ScheduledProcessManager.yaml`
- `docs/architecture/integrations/FantraxLeagueSync.yaml`
- `docs/architecture/stats/NhlPlayerSeasonProjections.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- This review document.

## Minimum coverage matrix

COVERED means authored assertions, not a test pass.

| Behavior | Coverage | Representative tests |
| --- | --- | --- |
| Actual plus future totals | COVERED | adds actual production to lightweight remaining game goals and shots; keeps production totals unchanged when adding period projections |
| Zero-production roster inclusion | COVERED | includes rostered players with no production yet in the projection |
| Canonical identity and NHL team | COVERED | identifies stored projection players by NHL ID rather than local player ID; uses the canonical players current NHL team for the remaining schedule |
| Missing/invalid denominators and independent metrics | COVERED | preserves missing projection rates as unavailable instead of zero; does not divide a season projection by zero projected games; keeps missing goals independent from an available shots rate |
| Source publication authority | COVERED | does not publish draft season projections through the matchup tab; does not use archived season projections as current estimates; uses one newest stored projection version for the target season |
| Future eligibility and double counting | COVERED | does not count live games as full future appearances; does not count an already started game with a stale upcoming status as future; does not double count a recorded production game with a stale future status |
| Period and membership boundaries | COVERED | does not count future games beyond a split scoring period; excludes future contributions after a fantasy membership ends; deduplicates scheduled games across overlapping roster intervals |
| Read-only behavior | COVERED | does not run the prediction engine or queue work when reading period projections |
| Timer range and nightly refresh | COVERED | records today through Sunday as the time based automation range; refreshes upcoming games on the next nightly occurrence while preserving earlier run history |
| Sunday/Monday rollover | COVERED | does not include next Monday in this weeks automatic run; runs only Sunday games when the due occurrence falls on Sunday; starts a fresh seven day range on Monday |
| Future-only days and overlap guards | COVERED | still predicts the remaining week on a day without an upcoming game; preserves the due occurrence when a future game in this week has an active run |
| Existing scheduler action/DB/HTTP path | COVERED | queues the current engine on projections and exposes its automatic run through HTTP |
| Tab selection and no additional reads | COVERED | defaults matchup rosters to Production with actual performance visible; shows full period goal and shot estimates without fetching again when switching tabs |
| Unavailable/mismatched projection presentation | COVERED | shows unavailable projections without losing usable actual production; rejects mismatched projected team IDs without discarding production tables |
| Keyboard and selected matchup state | COVERED | supports keyboard navigation across the roster tabs with matching panel labels; resets the roster view when a different matchup is loaded |
| Scheduler copy | COVERED | explains that time based automation covers today through Sunday; keeps context event automation described as current day only |

## Requirements checklist

1. SATISFIED in code: Production defaults to existing actual tables; Projection is a compact peer tab.
2. SATISFIED in code: full-period skater G/SOG is actual plus stored per-game projection times remaining eligible scheduled games.
3. SATISFIED in code: use only published target-season projection rows; preserve unavailable inputs and retain source evidence.
4. SATISFIED in code: exact provider periods, recorded fantasy membership intervals, canonical current NHL team, no game counted twice.
5. SATISFIED in code: no prediction or profile builds on matchup reads; actual performance survives unavailable projection data.
6. SATISFIED in code: enabled time-based occurrences cover local today through Sunday on the existing projections pathway; context events remain current-day-only.
7. SATISFIED in scope: preserve configured timing, enabled state, default engine, per-game jobs, history and overlap guards.
8. SATISFIED in scope: no migration, dependency, production data, worker, queue configuration or operational settings changes.

## Endpoint × verb auth/scope matrix

| Endpoint / verb | Scope | Existing or added test |
| --- | --- | --- |
| GET matchup-players-payload | Guest denied | requires authentication for player performance |
| GET matchup-players-payload | No ready connection denied | requires a ready provider connection for player performance |
| GET matchup-players-payload | Unassigned viewer denied | hides player performance from an unassigned viewer |
| GET matchup-players-payload | Inactive assignment denied | rejects inactive player performance memberships |
| GET matchup-players-payload | Other connected user denied | does not expose local rows to an unassigned connected viewer |
| GET matchup-players-payload | Viewer division enforced | applies the existing division scope before the player request |
| GET matchup-players-payload | Authorized member allowed | adds actual production to lightweight remaining game goals and shots |
| GET matchup-players-payload | Cross-league rows excluded | does not borrow roster memberships from another league with the same provider team ID |
| GET/PUT prediction automation | Guest denied | denies guests each automation endpoint |
| GET/PUT prediction automation | Non-admin denied | denies ordinary members each automation endpoint |
| GET/PUT prediction automation | Super-admin allowed | reads disabled six AM daily defaults without creating a schedule; saves timing through HTTP and reads the same persisted settings without starting work |

The new response shares the existing selected-pair admission checks. No new endpoint or authorization rule was added.

## Frontend checklist

- Production/Projection selection, reset, empty and unavailable states have assertions.
- Visible totals, missing values, team matching and source labeling are covered.
- Arrow/Home/End keyboard navigation, roving tab focus and labelled panels are implemented; arrow navigation is asserted.
- Existing fixed clocks, fake timers, provider/network mocks and disposal guards remain.
- No global application state or tab-triggered request added.
- Shared navigation, compact table sizes and reduced-motion color transitions retained.

## Per-file test counts

| File | Direct it declarations | Added |
| --- | ---: | ---: |
| `tests/Feature/LeagueMatchupPerformanceTest.php` | 94 | 23 |
| `tests/Feature/NhlGamePredictionAutomationTest.php` | 43 | 7 |
| `resources/js/pages/Leagues/LeagueWorkspace.test.js` | 122 | 9 |
| `resources/js/pages/Admin/game-predictions.test.js` | 72 | 2 |

## Checks actually performed

Manual source/diff review and `git diff --check`. No tests, lint, builds, CI or operational commands were run. No migration required.

Human validation commands:

```sh
php artisan test tests/Feature/LeagueMatchupPerformanceTest.php tests/Feature/NhlGamePredictionAutomationTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js resources/js/pages/Admin/game-predictions.test.js
```

Projection requires published stored player-season rates for future estimates. It is a lightweight schedule-based estimate, not an opponent/lineup-specific engine forecast. Live games are not treated as full future appearances. Reads do not publish draft models or automatically enable prediction automation; choose the desired daily time in the existing admin gear.
