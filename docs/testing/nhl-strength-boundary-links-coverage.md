# NHL strength-boundary event links

Files changed:

- `app/Services/ConnectEventsToUnitShifts.php`
- `tests/Feature/NhlGameValidationTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- This report.

Event 32 in game 2022020120 is an EV shot at 1,195 elapsed seconds, exactly
when a WPG minor assessed at 1,075 seconds expires. HTML-assisted inclusive
endpoint selection attached the ending LAK PP unit alongside starting EV units
because the combined unique player roster still matched. Selection now uses
confirmed event-specific penalty history at endpoints; it does not rewrite
provider plays or alter goalie strength-fragment rules.

## Minimum coverage matrix

Coverage is authored, not executed.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Request validation | N/A | No endpoint or request changes |
| B: Boundary selection | COVERED | Expiry shot with and without HTML; terminating PP goal with and without HTML; subsequent same-clock EV faceoff |
| C: Persistence | COVERED | Exact persisted shift IDs; stale link replacement; repeated-connect idempotence; source rows unchanged |
| D/E: HTTP read contract | N/A | No payload or inspector changes; existing period-link action-to-DB-to-HTTP regression remains in NhlTierTwoFactHealthTest |
| F: Queue/events | N/A | Existing game rebuild invokes the linker; no routing or event changes |
| G: Frontend | N/A | No frontend changes |
| Unknown evidence | COVERED | Unconfirmed penalty history retains candidates rather than silently certifying a strength |
| Goalie boundary scope | COVERED | Both long goalie spans remain linked during expiry, goal and same-clock faceoff cases |

## Requirements checklist

1. Confirmed opposite-strength boundary skater candidates excluded in HTML and core selection: SATISFIED.
2. Ordinary shots can use starting EV units when HTML is unavailable: SATISFIED.
3. Goal termination keeps its pre-termination PP/PK units: SATISFIED.
4. Subsequent faceoff uses its own post-goal EV state: SATISFIED.
5. Unconfirmed evidence is preserved for inspection: SATISFIED.
6. Reconnecting replaces stale links idempotently: SATISFIED.
7. Source plays, goalie exposure, schema, API and predictions remain unchanged: SATISFIED.

## Authorization and scope

Endpoint × verb authorization/scope matrix: N/A; no HTTP, permission or ownership
changes. All fixture writes and link assertions are scoped to one NHL game.
Existing super-admin repair authorization remains unchanged.

Frontend component checklist: N/A.

## Per-file test count

`tests/Feature/NhlGameValidationTest.php`: 160 `it(...)` declarations, including
eight new boundary regressions. Fixed test clock, mocked provider reports and
no external network calls. No tests, lint, CI or production repair were run.

Suggested human-run check:

```sh
php artisan test tests/Feature/NhlGameValidationTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Unit/NhlEventExposureClockTest.php tests/Unit/NhlPenaltyTimelineTest.php
```

After deployment, the existing Repair action can regenerate this game's derived
facts. Arena reference failures are a separate issue. No migration required.
