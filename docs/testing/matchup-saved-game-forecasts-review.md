# Saved game forecasts and Sunday previews

## Files changed

- `app/Services/FantraxLeagueService.php`
- `app/Services/ScheduledProcessManager.php`
- `app/Http/Controllers/Admin/NhlGamePredictionController.php`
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
- `docs/testing/matchup-projection-weekly-automation-review.md`
- This review document.

## Minimum coverage matrix

COVERED means assertions authored, not passing execution evidence.

| Requirement | Coverage | Representative exact test names |
| --- | --- | --- |
| Actual plus saved per-game G/SOG | COVERED | adds actual production to saved remaining game goals and shots |
| Latest successful canonical revision | COVERED | uses the newest successful canonical game revision for each player; does not replace a saved forecast with a newer failed revision; does not use a noncanonical override as the normal game forecast |
| Running replacements retain saved values | COVERED | keeps existing forecasts while an updated prediction is running |
| Frozen timestamp/days-away evidence | COVERED | preserves the saved forecast timestamp and days away without recalculation |
| Missing/invalid forecast handling | COVERED | identifies missing game forecasts and withholds incomplete totals; keeps missing goals independent from available game shot forecasts; rejects malformed saved roster data while retaining actual production |
| Identity, team and lineup matching | COVERED | identifies game forecast players by NHL ID rather than local player ID; rejects mismatched saved game identity without affecting production; uses home side player forecasts when the canonical NHL team is at home |
| Exclusion versus unknown identity | COVERED | returns zero future contribution for a player absent from a complete predicted lineup; does not infer zero from an incomplete prediction roster; never guesses an NHL identity from an unresolved row local player ID |
| No season-rate substitution | COVERED | does not use published season projections when game predictions are missing |
| Existing actual/period/membership behavior | COVERED | does not include forecast games beyond a split scoring period; excludes future contributions after a fantasy membership ends; deduplicates saved forecasts across overlapping roster intervals |
| Read-only projection | COVERED | does not run the prediction engine or queue work when reading period forecasts |
| Weekly timing/default engine/queue | COVERED | waits until Sunday three AM Eastern for the weekly occurrence; predicts next Monday through Sunday through the existing projections pathway |
| Both schedules coexist | COVERED | runs the daily remaining week and next week schedules side by side on Sunday; does not treat the weekly occurrence as a nightly timing update |
| Duplicate/busy/calendar guards | COVERED | admits a weekly occurrence only once even after its jobs finish; retains a busy weekly occurrence for retry on the next scheduler tick; keeps the next weekly occurrence eligible after the calendar week changes |
| Enable switch/DST/failure behavior | COVERED | obeys the master enabled switch for weekly predictions; does not enable weekly predictions for an existing daily schedule implicitly; applies Toronto daylight saving time to the Sunday weekly start; exposes a weekly preparation failure without marking the occurrence dispatched |
| Save → DB → read without dispatch | COVERED | saves independent weekly settings through HTTP without dispatching work |
| Foreground missing-game presentation | COVERED | identifies the games with missing player forecasts without starting work |
| Independent actual and forecast UI | COVERED | can show saved game projections when provider production is unavailable |
| Weekly controls and submission | COVERED | shows a separate weekly switch with a three AM Sunday default; saves weekly timing alongside the existing daily settings without starting predictions; retains weekly controls when the daily trigger is changed to a context event |

## Requirements checklist

1. SATISFIED in code: Projection uses saved per-player game predictions, never season projection rates.
2. SATISFIED in code: use latest successful canonical revisions and preserve saved values while replacements run or fail.
3. SATISFIED in code: retain frozen revision/timestamp/days_away and validate game/team/player identity.
4. SATISFIED in code: missing forecasts stay unavailable and identify their games; complete predicted-lineup exclusions contribute explicit zero.
5. SATISFIED in code: nightly remaining-week coverage and normal per-game engine/admission/history pathway remain intact.
6. SATISFIED in code: Sunday weekly preview targets next Monday–Sunday, defaults to 03:00 Eastern and has independent once-per-week evidence.
7. SATISFIED in code: existing settings remain disabled for the new weekly option until a human enables it; settings saves never dispatch directly.
8. SATISFIED in scope: no prediction formulas, confidence calculations, days-away calculations, schema, dependencies or production operations changed.

## Endpoint × verb auth/scope matrix

| Endpoint / verb | Scope | Test name |
| --- | --- | --- |
| GET matchup-players-payload | Guest blocked | requires authentication for player performance |
| GET matchup-players-payload | Missing ready provider blocked | requires a ready provider connection for player performance |
| GET matchup-players-payload | Unassigned viewer blocked | hides player performance from an unassigned viewer |
| GET matchup-players-payload | Inactive assignment blocked | rejects inactive player performance memberships |
| GET matchup-players-payload | Other connected user blocked | does not expose local rows to an unassigned connected viewer |
| GET matchup-players-payload | Division boundary enforced | applies the existing division scope before the player request |
| GET matchup-players-payload | Authorized member allowed | adds actual production to saved remaining game goals and shots |
| GET matchup-players-payload | Cross-league data excluded | does not borrow roster memberships from another league with the same provider team ID |
| GET/PUT prediction automation | Guest blocked | denies guests each automation endpoint |
| GET/PUT prediction automation | Ordinary member blocked | denies ordinary members each automation endpoint |
| GET/PUT prediction automation | Super-admin allowed | saves independent weekly settings through HTTP without dispatching work |
| PUT prediction automation | Weekly validation enforced | rejects invalid weekly timing instead of accepting arbitrary scheduler instructions |

No new endpoints or authorization abstractions were added. The shared selected-pair admission checks precede all forecast reads.

## Frontend checklist

- Production/Projection defaults, tab switching, stale response protection and keyboard tests retained.
- Updated Projection source caption and response fixtures to saved game forecasts.
- Added missing-game details and independent Production/Projection availability assertions.
- Added weekly toggle, Sunday time and coexistence controls with mocked saves and no POST/run dispatch.
- Existing fake timers, fixed clocks, scoped request cancellation and network mocks remain.
- No global application state, background notice or tab-triggered prediction work introduced.

## Per-file test counts

| File | Direct it declarations |
| --- | ---: |
| `tests/Feature/LeagueMatchupPerformanceTest.php` | 105 |
| `tests/Feature/NhlGamePredictionAutomationTest.php` | 59 |
| `resources/js/pages/Leagues/LeagueWorkspace.test.js` | 124 |
| `resources/js/pages/Admin/game-predictions.test.js` | 75 |

Earlier season-rate tests were replaced with saved game revision tests; existing daily/event and actual-production coverage remains.

## Actual checks and human commands

Manual source/diff review and `git diff --check` only. No tests, lint, builds, CI, imports, scheduler or queue commands were run. No production settings or jobs were changed. No migration required; weekly options/evidence use the existing settings JSON.

Human validation commands:

```sh
php artisan test tests/Feature/LeagueMatchupPerformanceTest.php tests/Feature/NhlGamePredictionAutomationTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js resources/js/pages/Admin/game-predictions.test.js
```

After deployment, enable Weekly preview in the existing prediction automation gear with master automation enabled. The Sunday time defaults to 03:00 Eastern. The weekly occurrence checks only on Sunday after that time and admits at most once; daily refresh remains the existing time/event selection. Matchup reads use existing saved forecasts immediately, but do not generate missing ones or request refresh jobs.
