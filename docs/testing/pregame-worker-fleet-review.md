# Pregame Workers panel

## Files changed

- `app/Providers/AppServiceProvider.php`
- `app/Services/NhlPregameWorkerActivity.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `tests/Feature/NhlPregameWorkerActivityTest.php`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php` (existing telemetry mock extended)
- `tests/Feature/NhlSatWorkspaceTest.php` (existing telemetry mock extended)
- `docs/architecture/admin/NhlPregameWorkerActivity.yaml`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-worker-fleet-review.md`

The Pregame tab now includes a shared Workers panel. Live Horizon process counts
are separate from observed busy/idle processes, unobserved capacity and paused
supervisors. It lists process identity, assigned queues and active work, with
existing scoped task/game/progress details when the current execution matches.
Queue ready/delayed/reserved counts and a bounded waiting repair task sample expose
backlog without treating reservations or task allocations as executing workers.

Queue lifecycle observers maintain separate expiring process telemetry. Read-side
metadata uses bounded Redis records and Horizon's public SupervisorRepository.
Nothing pops jobs, changes allocations, restarts workers or admits calculations.
There are no new database tables or migrations. Updated workers begin reporting
as they reach queue lifecycle events after the normal deployment; unreported
processes remain unknown. No manual production worker operation was performed.

## Minimum coverage matrix

Labels describe authored coverage, not executed results.

| Requirement | Coverage | Test name |
| --- | --- | --- |
| Live capacity rather than configured maximum | COVERED | uses live Horizon process counts rather than configured maximums for fleet capacity |
| Busy and idle distinct from task slots | COVERED | records an idle process independently of task allocation; shows Horizon capacity separately from busy idle and unobserved workers |
| Shared non-Pregame work visible, arbitrary commands stay inert | COVERED | shows other feature jobs occupying a shared queue without restoring their commands |
| Matching completion changes one worker to idle | COVERED | changes the same process from busy to idle when its own job finishes |
| Late/foreign callbacks cannot invent idle workers | COVERED | does not create idle capacity from a failure callback outside a registered worker; does not mark a different current job idle when an older failure callback arrives |
| Stale observations expire into unknown capacity | COVERED | expires an idle observation rather than assuming a dead process is free; retains a busy observation for its job timeout rather than the idle heartbeat duration |
| Stop only removes its own observation | COVERED | removes only the stopping process from fleet observations |
| Multi-queue assignment retained | COVERED | preserves multi queue process assignment across busy and idle transitions |
| Paused counts remain explicit | COVERED | keeps paused supervisor capacity separate from observed idle process counts; makes paused supervisor capacity explicit instead of implying idle workers are available |
| Reservations never become busy counts | COVERED | never counts reserved queue jobs as executing processes; shows ready delayed and reserved jobs without treating reservations as busy workers |
| Current job/task matching for scoped progress | COVERED | attaches only matching execution progress to a busy fleet process; withholds progress belonging to a previous job on the same process; matches workstream task identity without exposing its execution claim |
| Failure-safe telemetry and nullable depth | COVERED | retains capacity and execution when queue depth is unavailable; keeps fleet counts unknown when shared process telemetry cannot be read; keeps fleet writes best effort when shared telemetry is unavailable |
| Bounded process details retain unknown capacity | COVERED | bounds fleet process details without treating omitted processes as idle |
| Supervisor truncation does not invent a global total | COVERED | withholds global capacity rather than presenting a truncated supervisor subset as all workers |
| Synchronous work excluded | COVERED | does not register synchronous executions as queue worker capacity |
| Capacity reconciliation differences explicit | COVERED | marks supervisor and process count disagreement explicitly during reconciliation; warns when worker observations and Horizon process counts are reconciling |
| Lifecycle action → observation storage → authorized HTTP read | COVERED | publishes fleet metadata through the authorized activity read without dispatching work |
| Busy worker task/tier/game/progress/time | COVERED | shows each busy workers tier task game progress and elapsed time |
| Local filters and quiet mounted updates | COVERED | filters worker observations without requesting or changing queue work; retains the worker panel and rows during quiet process updates |
| Unavailable telemetry retains last observations | COVERED | shows unobserved fleet metadata as unavailable instead of zero available workers; retains prior worker rows as last observed when telemetry becomes unavailable |
| Other workspace source cannot replace this fleet | COVERED | does not attach another workspace sources worker snapshot to this panel |
| Pending prerequisites and paused allocations visible | COVERED | shows the exact pending prerequisite and zero allocation in the repair task sample |

## Requirements checklist

1. SATISFIED in code: responsive Workers panel is inside Pregame, above data health.
2. SATISFIED in code: reported capacity, observed busy/idle, unobserved and paused counts are separate.
3. SATISFIED in code: per-process task metadata includes shared queue work and scoped game/progress when available.
4. SATISFIED in code: queued work exposes queue depth and a bounded repair task sample with existing Inspect navigation.
5. SATISFIED in code: live activity reuses existing quiet polling; filters do not trigger requests or operational work.
6. SATISFIED in code: observer failures cannot fail business jobs; expired or unavailable evidence cannot certify idle capacity.
7. SATISFIED in scope: no prediction math, scheduling, migrations, dependencies, worker provisioning or production operations changed.

## Endpoint × verb authorization/scope matrix

No routes or permissions change. Existing super-admin workspace boundaries apply
to all fleet data; no public or partner payload is extended.

| Endpoint / verb | Guest | Ordinary member | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/nhl-sat-models` including activity partial | blocks guests from every workspace endpoint | blocks ordinary members from every workspace endpoint | serves committed date progress for an observed execution through authorized HTTP |
| GET `/admin/nhl-sat-models/pregame/activity` | blocks guests from every workspace endpoint | blocks ordinary members from every workspace endpoint | publishes fleet metadata through the authorized activity read without dispatching work |

Partner API scopes and tenant ownership are not applicable to these existing
super-admin NHL operational reads. Existing repair/worker control authorization
is preserved; this panel adds no operational action endpoint.

## Frontend component checklist

- Accessible Workers region, labelled All/Busy/Idle select and definition-list totals.
- Responsive queue cards and process rows with bounded scrolling.
- Mounted panel/worker identity preserved during updates; no navigation or mutation on filtering.
- Fresh metrics withheld and prior rows labelled Last observed on outages.
- Source identity fencing prevents cross-workspace snapshot substitution.
- Existing inspector, polling cadence, lifecycle cleanup and navigation reused.
- No application-global JavaScript state, new timer or external network dependency.

## Per-file test counts

- `tests/Feature/NhlPregameWorkerActivityTest.php`: **69** direct `it(...)` declarations; 23 new fleet cases, fake Redis extended for deterministic process storage.
- `tests/Feature/NhlSatWorkspaceTest.php`: **161** declarations; existing telemetry mock updated for the additive fleet read.
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **175** declarations; existing telemetry mock updated for the additive fleet read.
- `resources/js/pages/Admin/SatModels/Index.test.js`: **239** declarations; 11 new panel cases. Dataset expansions are not counted separately.

## Verification performed

- Manual review of observer failure isolation, bounded reads and existing activity authorization/polling.
- Dependency compatibility checked against pinned Horizon v5.33.1's
  [SupervisorRepository](https://github.com/laravel/horizon/blob/v5.33.1/src/Contracts/SupervisorRepository.php)
  and [Redis supervisor implementation](https://github.com/laravel/horizon/blob/v5.33.1/src/Repositories/RedisSupervisorRepository.php).
- `git diff --check` and direct test declaration counts using `rg`.

No tests, lint, builds, browser automation, queue commands, migrations or production
operations were run. Human verification commands:

```sh
php artisan test tests/Feature/NhlPregameWorkerActivityTest.php
php artisan test tests/Feature/NhlSatWorkspaceTest.php
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php
npm test -- --run resources/js/pages/Admin/SatModels/Index.test.js
```

Process state remains recent queue-event evidence, not independent OS liveness.
Reported capacity and observations may temporarily disagree during deployment;
the panel labels reconciliation and never calls missing workers idle. Workers
cannot serve another queue simply because that queue has pending tasks.
