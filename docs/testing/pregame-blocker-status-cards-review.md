# Tier 3 blocker repair-status cards

## Files changed

- `app/Services/NhlPregameWorkstreams.php`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/components/TierThreePregameHygiene.test.js`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-blocker-status-cards-review.md`

Each expanded Tier 3 blocker has a graphite status card. It names the recorded
prerequisite, its task/date/state, observed worker or explicitly absent/unknown
execution, allocation, scoped progress, last update and next action. It uses
existing bounded task/worker payloads and polling, with additive prerequisite IDs
and nullable task update timestamps. Allocated capacity is distinct from execution.
Source success does not clear a Tier 3 blocker. Progress may have no known total;
no percentage or overall repair ETA is invented.

No schema, scheduling, calculation, source import, allocation or production-data
changes. No migration is required.

## Minimum coverage matrix

Coverage labels describe authored coverage, not execution results.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Structured status card with labelled details | COVERED | renders each waiting repair as a labelled card with its own status fields |
| Specific prerequisite task, date and state | COVERED | names the precise prerequisite task rather than substituting game checkpoint progress |
| Allocation does not imply execution | COVERED | distinguishes an allocated slot from an executing repair worker |
| Matching task worker identity | COVERED | shows the actual prerequisite worker identity and execution status |
| Different task excluded despite matching run/date | COVERED | excludes workers for a different task even when run and date match |
| Zero allocation explains operator action | COVERED | explains the required action when the prerequisite has zero allocated slots |
| Telemetry unavailable remains unknown | COVERED | retains explicit unknown worker telemetry without claiming zero workers |
| Missing totals and timestamps remain unknown | COVERED | does not invent a progress denominator or last update for an unchecked task |
| Mounted card updates without actions | COVERED | updates the existing repair card quietly as the prerequisite advances |
| Date calculation checkpoint retained between worker pages without a false percentage | COVERED | retains saved date calculation progress between workers without inventing a denominator; retains the prerequisite saved calculation phase between worker executions |
| Truncated prerequisite evidence not substituted | COVERED | keeps an omitted prerequisite explicit rather than borrowing another task progress |
| Backend prerequisite metadata tied to its recorded date task | COVERED | identifies an unfinished date prerequisite in repair activity without claiming an executing worker |
| Allocation, progress, UTC timestamp, secret omission and read-only contract | COVERED | exposes prerequisite task allocation progress and timestamp without exposing claim secrets |
| Completed dates stop blocking references | COVERED | does not keep a completed date as an unfinished reference prerequisite |
| Existing blocked-date admission retained | COVERED | retains the canonical blocked date admission rule in reference diagnostics |
| Missing stored timestamp stays null | COVERED | keeps absent repair activity timestamps unknown instead of inventing a current update |
| Repair action → task persistence → authorized HTTP evidence | COVERED | exposes prerequisite task allocation progress and timestamp without exposing claim secrets (existing recovery fixture invokes the authorized repair action before preparation and read) |

## Requirements checklist

1. SATISFIED in code: visible repair cards replace the previous small, internally scrolling status text.
2. SATISFIED in code: cards identify their recorded waiting task and observed execution separately from capacity.
3. SATISFIED in code: prerequisite progress is isolated from downstream game progress.
4. SATISFIED in code: missing, truncated, paused, failed and changed-run evidence remains explicit.
5. SATISFIED in code: quiet refresh retains mounted cards; rendering does not enqueue tasks or clear blockers.
6. SATISFIED in scope: existing maintenance scheduling and calculation behavior remain unchanged.

## Endpoint × verb authorization/scope matrix

Only the existing super-admin activity read adds diagnostic fields. Route and
authorization policies remain unchanged.

| Endpoint / verb | Guest | Non-admin | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/nhl-sat-models/pregame/activity` | requires authentication to read repair task and prerequisite activity | requires super admin permission to read repair task and prerequisite activity | exposes prerequisite task allocation progress and timestamp without exposing claim secrets |

Partner token scopes and owner/organization scoping are not applicable to this
existing super-admin NHL workspace read. No public API fields change.

## Frontend component checklist

- Labelled semantic section, definition list and accessible native progress bar.
- Stable mounted status card during reactive updates; progress-bar space reserved.
- Correct game, run and explicit task matching; unrelated workers excluded.
- No card-local scrolling or hidden clipped task details.
- Existing finding navigation and repair confirmations preserved.
- No new timers, background dispatch, dependency or global application state.
- Existing motion, mobile layout and quiet polling reused.

## Per-file test count

- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **175** direct `it(...)` declarations; seven new cases and one existing prerequisite case extended.
- `resources/js/components/TierThreePregameHygiene.test.js`: **95** direct `it(...)` declarations; eleven new cases and existing card assertions updated. Dataset expansions are not counted separately.

## Checks actually performed

- Read-only production inspection of the three highlighted repairs, their date
  prerequisites, allocation and running/claimed league tasks.
- Manual review of canonical task readiness and bounded diagnostic payloads.
- `git diff --check` and direct test declaration counts using `rg`.

No tests, lint, build, browser automation, imports, migrations or worker operations
were run. Human verification commands:

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php
npm test -- --run resources/js/components/TierThreePregameHygiene.test.js resources/js/pages/Admin/SatModels/Index.test.js
```

The card reports recorded worker execution, not independently verified OS process
liveness. Missing metadata cannot establish why a shared queue has not claimed a
task and remains explicitly unavailable rather than inventing a queue position.
