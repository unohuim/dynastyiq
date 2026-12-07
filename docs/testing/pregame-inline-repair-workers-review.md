# Inline repair workers beneath Tier 3 blockers

## Files changed

- `app/Services/NhlPregameWorkstreams.php`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `resources/js/components/TierThreePregameHygiene.test.js`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-inline-repair-workers-review.md`

## Minimum coverage matrix

Coverage below describes authored assertions. Tests, builds, lint and CI were not
executed. No production writes, operational commands or migrations were performed.

| Category | Authored coverage | Evidence |
| --- | --- | --- |
| A — validation/scope | COVERED | Other context runs, unrelated games/dates, replaced run, unavailable/missing/bounded evidence, exact historical source linkage. |
| B — normalization/defaults | COVERED | Queued versus executing, pause/stop states, allocation zero, actual failure reason, unknown activity, host/PID deduplication. |
| C — persistence contract | COVERED | Existing task/state metadata is read without changing checkpoints; claimed tokens are withheld, recovered completion requires both saved timestamp boundaries. |
| D — payload | COVERED | Current-run repair games/tasks, status, bounded scope, no claim tokens/private recovery metadata. |
| E — action → DB → HTTP | COVERED | `exposes scoped repair task evidence through the read only activity endpoint after a repair action`: authorized repair POST fixture → blocked game DB assertion → activity GET exact run/game/task metadata. |
| F — queue/read discipline | COVERED | `does not admit queue work or alter repair task checkpoints when reading worker activity`; frontend opening/polling emits no repair/navigation actions. |
| G — frontend | COVERED | Placement, scoped workers/progress, prerequisites/source workers, lifecycle states, live update retention, completion, close behavior and unknown evidence. |

## Requirements checklist

1. SATISFIED in authored code — Panel follows expanded blockers and precedes metric/window/strength controls; no relocation of unrelated dashboard sections.
2. SATISFIED in authored code — Current context run and selected games constrain calculation workers; date prerequisites are shared only for matching dates; recorded upstream source identities constrain source workers.
3. SATISFIED in authored code — Workers show task, game/date, host/PID and available progress. Queued claims never masquerade as execution; repeated telemetry counts one process once.
4. SATISFIED in authored code — Idle status explains queued, blocked, paused, pausing, stopped, failed or unavailable evidence. Finished requires saved pregame context/comparison evidence rather than a successful source import alone.
5. SATISFIED in authored code — Quiet activity refresh reuses existing polling and retains selected repair scope after findings clear. A changed run is explicit; no loading banner, automatic navigation or global state is added.
6. SATISFIED in authored code — Payload reads are bounded and read-only; authorization, model ownership, calculations, queue scheduling and existing controls are unchanged. No migration.

## Endpoint × verb authorization/scope

These remain super-admin pilot operations, not organization/owner-scoped routes.

| Endpoint | Guest blocked | Ordinary member blocked | Allowed/action/scope |
| --- | --- | --- | --- |
| GET `/admin/nhl-sat-models/pregame/activity` | Existing `blocks guests from every workspace endpoint` dataset | Existing `blocks ordinary members from every workspace endpoint` dataset | New `exposes scoped repair task evidence through the read only activity endpoint after a repair action`; `does not mix another runs game evidence into the repair worker payload`. |
| POST `/admin/nhl-sat-models/pregame/repair` (unchanged) | Same existing guest dataset | Same existing member dataset | Existing authorized repair fixture drives the new action → DB → activity GET assertion. No new write input or permission. |
| GET `/admin/nhl-sat-models` (unchanged) | Same existing guest dataset | Same existing member dataset | Existing authorized workspace reads and pilot-versus-production scope tests; live activity remains the source of repair worker updates. |

## Frontend contract checklist

- COVERED — Explicit blocker-count action opens the panel in the requested position; closing findings closes it without removing filters.
- COVERED — The panel labels its existing tracking ID `Worker #253`; placement and changed-run retention assertions use that approved display wording.
- COVERED — Matching context workers, date prerequisites and recorded source workers are included; other games/runs/dates are excluded.
- COVERED — Progress values/labels and executing counts respond to reactive activity changes without replacing the open panel.
- COVERED — Queue, allocation, run lifecycle, failure and unavailable states remain distinct.
- COVERED — Cleared blockers retain their selected repair and can show Finished; partial/missing evidence cannot manufacture completion.
- COVERED — No repair/navigation event is emitted by observing activity; tests use local reactive fixtures without network access or wall-clock timing.
- Manual browser visual review was not performed; compact sizing and placement were reviewed in source only.

## Per-file test counts

- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **156 `it(...)` declarations**, including 6 new backend cases.
- `resources/js/components/TierThreePregameHygiene.test.js`: **67 direct `it(...)` declarations plus one parameterized `it.each(...)` declaration** (68 declarations; 70 cases after its lifecycle dataset expands). This change adds 19 direct declarations and one three-case lifecycle declaration.

Both files exceed the 20-test minimum. PHP tests retain strict types, frozen time,
Pest, fake dispatch and blocked HTTP. Frontend tests mount Vue in jsdom and use
deterministic props/`nextTick`; no real service or timer is involved.

Suggested human-run checks, not executed by Codex:

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlSatWorkspaceTest.php
npx vitest run resources/js/components/TierThreePregameHygiene.test.js
```
