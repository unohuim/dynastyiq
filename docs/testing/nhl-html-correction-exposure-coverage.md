# HTML correction exposure bounds

Files changed:

- `app/Services/ConnectEventsToUnitShifts.php`
- `tests/Feature/NhlGameValidationTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- This report.

Read-only production evidence for game 2022020120 showed Blake Wheeler in
an EV unit through 905 elapsed seconds and a later HTML-created PP unit
from 900 to 905. Event 162 is the stoppage after LAK's penalty assessment
at 905. Its event-specific state is post-assessment, while the proposed
TV/TH common window belongs before that penalty. Assigning the event state
to that whole window created five seconds of overlapping EV and PP exposure.

Corrections now select the contiguous confirmed strength interval containing
the event, or ending at a legitimate stoppage. A window containing no positive
exposure of the proposed strength is declined. Opposite-strength saved player
exposure also prevents publication. All groups are validated before writes.
The original evidence and inspector findings remain available when a correction
is declined; this does not certify conflicting data as correct.

## Minimum coverage matrix

Coverage is authored, not executed.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Request validation | N/A | No request changes |
| B: Normalization | COVERED | Post-penalty stoppage; penalty start; expiry; goal-terminated minor |
| C: Persistence | COVERED | Exact interval bounds and linked shift; opposite-strength rejection; all-groups preflight; repeated-connect idempotence; source rows unchanged |
| D/E: HTTP contracts | N/A | No endpoint or payload changes; existing checker/action/HTTP coverage remains unchanged |
| F: Events/queue | N/A | Existing game repair pathway; no job or queue changes |
| G: Frontend | N/A | No frontend changes |
| Unknown evidence | COVERED | Unconfirmed penalty history cannot create corrected strength exposure |

## Requirements checklist

1. Prevent post-penalty classification reaching backward into EV exposure: SATISFIED.
2. Bound corrected intervals to penalty starts and expirations: SATISFIED.
3. Preserve pre-goal PP exposure and stop at the goal release: SATISFIED.
4. Reject conflicting positive player exposure: SATISFIED.
5. Validate all groups before publishing any proposed correction: SATISFIED.
6. Preserve provider events and existing goalie exposure policy: SATISFIED.
7. Repeated linking does not multiply or extend corrected intervals: SATISFIED.

## Authorization and scope

Endpoint × verb authorization/scope matrix: N/A. No new endpoints, verbs,
permissions, ownership rules or UI. Corrections and conflict checks remain
scoped to the selected game and team; existing repair authorization is unchanged.

Frontend component checklist: N/A.

## Per-file test count

`tests/Feature/NhlGameValidationTest.php`: 169 `it(...)` declarations,
including nine new correction regressions. Fixed clock and mocked reports;
no external network calls. No tests, CI, lint or production repairs were run.

Suggested human-run check:

```sh
php artisan test tests/Feature/NhlGameValidationTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Unit/NhlEventExposureClockTest.php tests/Unit/NhlPenaltyTimelineTest.php
```

No migration required. The existing game Repair action regenerates derived
facts after deployment; the arena reference issue remains separately actionable.
