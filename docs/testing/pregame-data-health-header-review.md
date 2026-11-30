# Pregame data health header review

## Files changed

- app/Services/NhlSatPregameWorkspace.php
- resources/js/pages/Admin/SatModels/Index.vue
- resources/js/pages/Admin/SatModels/Index.test.js
- tests/Feature/NhlSatWorkspaceTest.php
- docs/ENUMS.md
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/testing/pregame-data-health-header-review.md

## Coverage matrix

COVERED means assertions authored, not execution passed.

| Category | Status | Evidence |
| --- | --- | --- |
| A validation/auth | COVERED | Existing workspace guest/member GET denial retained; no new mutation route |
| B defaults | COVERED | Empty population and older quality evidence remain unknown |
| C persistence contract | COVERED | Snapshot-owner checkpoints, missing metric/player rows and retained old warnings |
| D payload | COVERED | Dedicated data_health fields; operational run counters unchanged |
| E HTTP read | COVERED | Build request → saved checkpoint assertions → data_health read |
| F queues | COVERED | Existing faked jobs; empty health read asserts no dispatch |
| G frontend | COVERED | Data-first header, separate dates, unknown states, animated disclosure and quiet-refresh state |

## Requirements

1. SATISFIED in authored code: header describes stored data instead of maintenance
   selection; run counters remain available in the collapsed Maintenance activity.
2. SATISFIED in authored code: latest context date and consecutive complete-through
   date are separate; a newer saved date does not conceal an older gap.
3. SATISFIED in authored code: full percentage is null if any eligible game lacks
   sufficient quality proof. Confirmed percentage retains the full eligible-game
   denominator and separately labels unknown games and dates.
4. SATISFIED in authored code: missing actual team/player/metric rows and recorded
   incomplete windows are not counted complete. Checkpoints are matched to the
   run that owns the snapshots, not an unrelated newer empty run.
5. SATISFIED in authored code: incomplete days count distinct game dates, not
   missing games or calendar days without games. Unverified dates are separately
   counted without duplicating dates already known incomplete.
6. SATISFIED in authored code: latest results included remains unverified because
   historical snapshots lack an explicit results-through boundary. Neither max
   cutoff nor latest write time is fabricated into that field.
7. SATISFIED in authored code: summary reuses the bounded, sixty-second coverage
   cache; reads inspect metadata and indexed row presence, not event histories or
   statistical recalculation. A new cache namespace avoids old payload shapes.
8. SATISFIED: no migration, dependency, prediction formula, worker operation or
   production data change.

## Endpoint × verb auth and scope

| Endpoint / verb | Guest | Ordinary user | Authorized/scope |
| --- | --- | --- | --- |
| GET /admin/nhl-sat-models | blocks guests from every workspace endpoint | blocks ordinary members from every workspace endpoint | reads data health after a requested build independently of its running counters; existing keeps the selected pilot independent of the newest production model |

No organization ownership dimension applies to this existing global super-admin
pilot workspace. There is no new endpoint or authorization rule.

## Frontend checklist

- COVERED: saved health percentage is not taken from rebuilt progress.
- COVERED: complete-through and latest context dates are separate.
- COVERED: missing results-through evidence stays explicitly unverified.
- COVERED: confirmed fraction does not certify unknown games.
- COVERED: maintenance is collapsed, accessible, animated and reduced-motion aware.
- COVERED: toggling disclosure causes no request; quiet updates retain its state.
- COVERED: existing deterministic clocks and mocked requests are retained.

## Checks actually performed

Source review, declaration counts and git diff --check only. Tests, browser checks,
builds, migrations and production operations were not run. SQL runtime/performance
on the production-sized database remains unverified.

Human verification commands:

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration is required. Historical records without matching current-audit
quality checkpoints will display unverified; this header change does not trigger
reprocessing or manufacture a historical results boundary.

- `tests/Feature/NhlSatWorkspaceTest.php`: 69 `it(...)` declarations; not run.

- `resources/js/pages/Admin/SatModels/Index.test.js`: 111 `it(...)` declarations; not run.
