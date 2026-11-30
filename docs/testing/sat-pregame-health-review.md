# Pregame health request-path review

## Changed and created files

- `app/Jobs/RefreshNhlSatPregameHealthJob.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Http/Controllers/Admin/NhlModelRunController.php`
- `app/Http/Controllers/Admin/NhlSatWorkspaceController.php`
- `config/nhl-pregame.php`
- `routes/web.php`
- `routes/console.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `tests/Feature/NhlSatWorkspaceTest.php`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `tests/Feature/NhlPregameWorkerActivityTest.php`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/sat-pregame-health-review.md`

## Minimum coverage matrix

Coverage describes authored tests and source review, not execution.

| Category | Coverage | Evidence |
| --- | --- | --- |
| A — validation and authorization | COVERED | Guest/member endpoint datasets extended to both GETs and explicit refresh POST; missing/ambiguous pilot POST conflicts |
| B — normalization/defaulting | COVERED | Cold snapshot pending state; model/season key isolation; freshness/coalescing checks; population changes reset partial audit |
| C — persistence | COVERED | Worker publication to configured cache; no partial publication; cache checkpoint offset and failure retention assertions |
| D — API contract | COVERED | Read-only health metadata, live activity/source identity, explicit POST 202, queue/model assertions |
| E — HTTP read | COVERED | Worker fixture preparation precedes old evidence-read tests; new cold/warm GET tests verify no metric/source-repair queries or queued work |
| F — event/queue | COVERED | Explicit/maintenance admission, production rejection, release for unfinished page and no release after final publication; scheduler wiring source-reviewed |
| G — frontend | COVERED | Independent requests, initial failure/retry, quiet retention, pilot matching, scoped polling and unmount cancellation |

## Requirements

1. SATISFIED — HTTP reads never perform a full historical health audit, even on cold cache.
2. SATISFIED — successful summaries survive cache freshness intervals, replacement audits and failure.
3. SATISFIED — existing completeness classifications and source-owner/comparison requirements remain in worker audit pages.
4. SATISFIED — at most 100 games are audited per delivery, with resumable cache checkpoints; changed populations/generations restart the checkpoint.
5. SATISFIED — repeated run options are replaced with projected verification fields read once per source run in a page.
6. SATISFIED — live worker/task metadata is read separately without historical audits or full source-repair hydration.
7. SATISFIED — scheduler, terminal maintenance and an explicit admin action can request coalesced audits on `projections`.
8. SATISFIED — initial load failure has retry; a cold summary is unassessed; automatic refresh keeps existing content mounted without banners.
9. SATISFIED — historical pilot isolation, super-admin access and existing source/context data remain unchanged.
10. SATISFIED — use the existing shared database cache; no schema migration, worker provisioning or production operations.

## Endpoint × verb auth/scope matrix

The new routes inherit the same authenticated, verified super-admin group as the
existing workspace. They accept no caller-selected model or organization; the
configured unique historical pilot remains the only scope. Production is never
substituted. Dataset test names refer to `NhlSatWorkspaceTest.php`.

| Endpoint / verb | Guest | Ordinary member | Authorized | Scope/error |
| --- | --- | --- | --- | --- |
| `/admin/nhl-sat-models/pregame/health` GET | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | `returns a cold health state immediately without dispatching an audit from GET`; `publishes the original health evidence through the worker before HTTP reads` | `keeps audit cache identities isolated from a changed Train season definition`; existing missing/ambiguous pilot reads retained |
| `/admin/nhl-sat-models/pregame/activity` GET | same guest dataset | same member dataset | `keeps the live activity read independent of a missing summary` | `does not read normalized statistics or source repairs while polling activity` |
| `/admin/nhl-sat-models/pregame/health/refresh` POST | same guest dataset | same member dataset | `accepts an explicit super admin health refresh without building context` | `refuses to refresh health for a missing pilot`; `refuses to refresh health when the pilot selector is ambiguous`; `coalesces duplicate explicit health refresh requests` |

## Frontend checklist

- Independent requests: `loads the saved summary and live activity through independent requests`.
- Initial failure: `offers a retry when the initial summary request fails`; `recovers from an initial load failure through a bounded summary read`.
- Cold snapshot: `describes a cold health cache without leaving an endless loading indicator`; `queues a health audit only after the explicit preparation action`; `offers a worker retry for a failed first summary audit`.
- Retained state: `keeps an available summary mounted while a replacement audit runs`; `does not add automatic failure messaging when an older summary remains available`; `does not discard the saved summary when a partial refresh omits it`.
- Source identity: `merges live activity only for the matching historical pilot`; `updates execution telemetry independently of saved data health`.
- Telemetry failure: `keeps health visible and marks old executions uncertain after a telemetry request fails`.
- Request scope/lifecycle: `does not fetch health or telemetry while only the model registry is open`; `polls only the bounded health and activity endpoints on the Pregame tab`; `cancels pending initial health reads when the workspace unmounts`.
- Tests retain fixed clocks, fake timers and mocked HTTP. No external network is used by authored tests.

## Per-file counts and execution

| Modified test file | `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlSatWorkspaceTest.php` | 89 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 100 |
| `tests/Feature/NhlPregameWorkerActivityTest.php` | 39 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 126 |

No tests, CI, lint, builds, migrations, imports, scheduler execution, queue workers
or production commands were run. Performed checks are source review and
`git diff --check`; no runtime performance claim is made. Browser layout and real
cross-server cache/queue delivery need human verification.

Human verification commands:

```sh
php artisan test tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlPregameWorkerActivityTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration required. After deployment, the existing scheduler requests the
first health audit within its next minute tick, and existing `projections`
workers process its bounded deliveries. The explicit Prepare health summary
button can request that same job. The database cache connection/table and cache
prefix must be shared by app and queue servers. This does not authorize direct
production commands or configuration changes.
