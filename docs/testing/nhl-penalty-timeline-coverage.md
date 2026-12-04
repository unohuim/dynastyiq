# Penalty strength independent of goalie substitutions

## Files changed/created

- `app/Services/NhlPenaltyTimeline.php`
- `app/Services/NhlPbpEventNormalizer.php`
- `app/Services/ImportNHLPlayByPlay.php`
- `app/Services/BuildNhlShotAttemptFacts.php`
- `app/Services/MakeNhlGameShiftUnits.php`
- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/SumNHLPlayByPlay.php`
- `app/Services/NhlGameImportRebuilder.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `app/Services/NhlPregameSourceRepairs.php`
- `resources/js/components/TierTwoFactFindings.vue`
- `tests/Unit/NhlPenaltyTimelineTest.php`
- `tests/Unit/NhlEventExposureClockTest.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `tests/Feature/NhlStrengthOnIceStatsTest.php`
- `resources/js/components/TierTwoFactFindings.test.js`
- `docs/architecture/imports/NhlPenaltyTimeline.yaml`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/testing/nhl-penalty-timeline-coverage.md`
- `docs/testing/pregame-event-evidence-coverage.md`
- `docs/testing/pregame-finding-navigation-coverage.md`

## Minimum coverage matrix

All coverage statuses below describe authored cases, not successful execution.

| ID | Category | Coverage | Status |
| --- | --- | --- | --- |
| A | Validation | Invalid game teams, unsupported duration, contradictory numerical evidence, missing history and complex coincidental/queue ordering remain unconfirmed | COVERED |
| B | Normalization | Delayed-call 6v5 EV; active-penalty 5v5 with goalie pulled PK; individual numeric fallback uses goalie presence separately | COVERED |
| C | Persistence | `reconciles a penalized extra attacker attempt into PK shot facts while preserving raw manpower`; no-op second reconciliation timestamps; unchanged uncertain strength | COVERED |
| D/E | Payload/read | Processing action → PBP/fact DB assertions → authenticated event HTTP read with penalty team state and player identity | COVERED |
| F | Async/side effects | Read-only timeline inspection asserts no dispatch; canonical shot-fact builder retains its existing SAT-import event and scoped rebuild calls it | COVERED |
| G | Frontend | Separate penalty strength versus raw skaters/empty net; unconfirmed evidence review label | COVERED |

## Requirements checklist

1. Active penalties determine strength separately from goalie substitutions: SATISFIED — pure timeline, shot-fact and unit-segmentation cases.
2. Delayed penalty without an existing advantage remains EV: SATISFIED — `keeps a six on five delayed penalty attack at even strength` and waived-zero-minute case.
3. Goal and subsequent faceoff can differ at one clock: SATISFIED — `classifies the goal before releasing a minor and the next faceoff after release`; existing SQL-backed goalie-boundary coverage remains in `NhlStrengthOnIceStatsTest.php`.
4. Minors, double minors, majors, simple coincidentals and queued third clocks: SATISFIED — individually authored pure cases, including goal termination and cross-period carryover. Unsupported mixed minor/major and simultaneous queued start ordering remain explicitly unknown, not invented rule outcomes.
5. Source corrections/withdrawals and shootouts remain separated: SATISFIED — withdrawn/shootout exclusions and separate penalty-shot assessment/goal cases.
6. Canonical processing paths share the authority: SATISFIED — import, summarization, shot facts, physical units, HTML correction and existing on-ice rebuild wiring; integration cases exercise facts and units.
7. Unknown source evidence is not silently replaced with EV: SATISFIED — missing history, source disagreement, later matching-faceoff recovery and persistent unsupported cases; DB marker test retains saved PP.
8. Reads remain read-only and raw source data stays intact: SATISFIED — `keeps timeline inspection read only even when it finds an incorrect stored strength`; PBP situation-code DB assertions; existing focused event auth/scope checks remain unchanged.
9. UI keeps penalty state distinct from physical manpower: SATISFIED — two direct component tests with mocked responses.

## Endpoint × verb authorization/scope

No endpoint, route, authorization rule, queue configuration or public partner API
is added or changed. Existing internal GET event evidence gains additive current
penalty-state data under the same super-admin and shared-inventory checks.

| Endpoint/verb | Guest denied | Member denied | Authorized/read | Scope |
| --- | --- | --- | --- | --- |
| `GET /admin/nhl-game-imports/facts/event` | `blocks guest event evidence reads` | `blocks ordinary members from event evidence` | `reconciles a penalized extra attacker attempt into PK shot facts while preserving raw manpower` | `rejects event evidence outside the shared game inventory`; `rejects a player event pairing with no matching stored attempt` |

Organization ownership is inapplicable to global NHL facts. Processing persistence
has an explicit same-game guard; read-only construction and inspection never call
that persistence path.

## Frontend component checklist

- Existing selection/back/loading/late-response behavior remains unchanged: COVERED by the retained component suite.
- Recorded strength and numerical counts remain visible alongside penalty state: COVERED by `shows penalty strength separately from equal skater counts after a goalie pull`.
- Unconfirmed reconstruction does not display as verified: COVERED by `does not present unconfirmed penalty reconstruction as verified strength`.
- Tests use fixed fixture times and mocked network responses; no global application state: COVERED.

## Per-file test count report

| Changed/created test file | `it(...)` declarations |
| --- | ---: |
| `tests/Unit/NhlPenaltyTimelineTest.php` | 39 |
| `tests/Unit/NhlEventExposureClockTest.php` | 24 |
| `tests/Feature/NhlTierTwoFactHealthTest.php` | 117 |
| `tests/Feature/NhlStrengthOnIceStatsTest.php` | 87 |
| `resources/js/components/TierTwoFactFindings.test.js` | 80 |

Tests, CI, builds, imports, workers, migrations and production operations were
not run. The permitted whitespace check is `git diff --check`.

Human-run verification:

```bash
php artisan test tests/Unit/NhlPenaltyTimelineTest.php tests/Unit/NhlEventExposureClockTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlStrengthOnIceStatsTest.php
npx vitest run resources/js/components/TierTwoFactFindings.test.js
```

No migration is required. Existing records change only when their canonical
processing/rebuild path runs. Scoped on-ice rebuilding refreshes shot facts too;
ordinary import/summarization and subsequent season preparation remain responsible
for the remaining persisted aggregates and caches. Existing uncertainty is not
cleared merely by deploying the code.
