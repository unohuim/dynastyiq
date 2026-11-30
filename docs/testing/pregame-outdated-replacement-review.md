# Confirmed outdated Pregame repair replacement

Authored for human review. Tests, builds, migrations, queues and production
operations were not executed. Code changes do not replace a run automatically;
replacement requires the user's explicit UI confirmation.

## Files changed or created

- `app/Http/Controllers/Admin/NhlSatWorkspaceController.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `routes/web.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/testing/pregame-outdated-replacement-review.md`

## Minimum coverage matrix

COVERED means test assertions were authored, not that execution passed.

| Category | Evidence | Status |
| --- | --- | --- |
| A: validation/auth | Guest/member denial, explicit accepted confirmation, stale/current-capability rejection | COVERED |
| B: defaults/normalization | Outdated authored repair eligibility; autonomous maintenance excluded; exact predecessor ID | COVERED |
| C: persistence | Old run stopped, snapshots retained, corrected options and predecessor link stored before dispatch | COVERED |
| D: payload | New run identity, predecessor identity and replacement eligibility returned | COVERED |
| E: HTTP read | Confirmed request → old/new DB assertions → authorized workspace GET | COVERED |
| F: asynchronous work | Correct new Prepare job identity; duplicate reuse; shared admission predecessor check | COVERED |
| G: frontend | No request before confirmation, cancellation, quiet-refresh invalidation, disabled-button explanation and error recovery | COVERED |

Queue dispatch is faked and the feature fixtures use a fixed clock with stray
HTTP requests prohibited. The test does not execute provider imports or a full
context repair. PostgreSQL concurrent lock behavior and browser rendering remain
unexecuted runtime checks.

## Requirements checklist

1. SATISFIED in authored code: one primary Replace outdated repair action inside
   View issues for eligible older authored pilot area repairs.
2. SATISFIED in authored code: confirmation names the exact predecessor and
   explains that saved snapshots and history remain. Cancel changes no jobs.
3. SATISFIED in authored code: quiet refresh invalidates confirmation when the
   current run ID or its eligibility changes.
4. SATISFIED in authored code: existing Stop fencing commits before child cleanup
   and new repair admission. Completed snapshots are preserved.
5. SATISFIED in authored code: current-capability, other-model and stale-predecessor
   requests are rejected. Shared admission rechecks predecessor identity, including
   a newer completed run which would not trip an active-run check.
6. SATISFIED in authored code: accepted duplicates return the same latest replacement.
   Enqueue failure leaves the old run safely stopped; UI refresh exposes current
   state so normal repair can be requested separately.
7. SATISFIED in authored code: current active repairs explain why another repair
   waits; reads and polling never start replacement or imply a new request.
8. SATISFIED: no migration, physical worker operation, production data modification,
   tests or build execution performed by Codex.

## Endpoint × verb authorization and scope

| Endpoint / verb | Guest denied | Ordinary user denied | Authorized / scoped |
| --- | --- | --- | --- |
| POST `/admin/nhl-sat-models/pregame/replace` | `blocks guests from replacing a pilot repair` | `blocks ordinary members from replacing a pilot repair` | `replaces the exact outdated run and reads the new repair identity through HTTP while preserving snapshots`; `cannot stop another models run through the pilot replacement endpoint` |
| GET `/admin/nhl-sat-models` | Existing `blocks guests from every workspace endpoint` | Existing `blocks ordinary members from every workspace endpoint` | Replacement request → DB → HTTP progress assertions; existing production-model separation |

These are global super-admin pilot controls. Organization/row-owner permission
dimensions are not applicable. The unique configured pilot and its exact current
run identity define the data boundary. No partner API changes.

## Frontend component checklist

- COVERED: first press reveals confirmation and sends no request.
- COVERED: confirmation sends one request with the displayed ID and accepted boolean.
- COVERED: cancel leaves jobs untouched and resets the primary label.
- COVERED: changing current run invalidates old confirmation.
- COVERED: active current-capability run shows explanation beside disabled repair.
- COVERED: rejected replacement retains drawer and refreshes authoritative status.
- COVERED: accepted replacement returns to normal queued/in-progress presentation.
- COVERED: existing fixed clocks, mocked requests and timer cleanup retained.

## Per-file declaration counts

| File | `it(...)` declarations | Execution |
| --- | ---: | --- |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 76 | Not run |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 94 | Not run |

## Human verification

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlSatWorkspaceTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration is required. After deployment, open Pregame → View issues → Replace
outdated repair → Confirm replacement. Current-capability or settled runs retain
their appropriate existing repair actions. No production request was made as
part of implementation.
