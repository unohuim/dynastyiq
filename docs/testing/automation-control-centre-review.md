# PR22 automation control centre review

Human completion approval and visual review remain outstanding. Implementation,
local checks and Git push were explicitly approved. No production writes,
configuration edits, migrations, worker provisioning or bot restarts were done.
Canonical contract: `../architecture/application/AutomationControlCentre.yaml`.

## Files changed or created

Exact scoped paths (generated build assets and pre-existing unrelated changes
are excluded; only the appended operational section of DB_SCHEMA is included):

- `app/Console/Commands/WorkAutomations.php`
- `app/Http/Controllers/Admin/AutomationCommandController.php`
- `app/Http/Controllers/Admin/DiqBotController.php`
- `app/Http/Controllers/Api/AutomationBotController.php`
- `app/Jobs/RunAutomationExecution.php`
- `app/Models/AutomationBinding.php`
- `app/Models/AutomationCommand.php`
- `app/Models/AutomationCommandVersion.php`
- `app/Models/AutomationExecution.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/AutomationControlCentre.php`
- `app/Services/AutomationDiscordAccess.php`
- `config/automations.php`
- `config/queue.php`
- `database/migrations/2026_12_28_000001_create_automation_control_centre_tables.php`
- `diq-bot/bot.js`
- `diq-bot/features/automations.js`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/DB_SCHEMA.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/architecture/application/AutomationControlCentre.yaml`
- `docs/architecture/application/DiqBotManagement.yaml`
- `docs/architecture/application/DiscordBotRuntime.yaml`
- `docs/architecture/application/LaravelApplicationShell.yaml`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/operations/automation-control-centre.md`
- `docs/operations/diq-bot-management.md`
- `docs/pr-plans/backlog/2026-12-23-pr22-automation-control-centre.md`
- `docs/testing/automation-control-centre-review.md`
- `resources/js/components/automation-discord.test.js`
- `resources/js/pages/Admin/AutomationCommands.test.js`
- `resources/js/pages/Admin/AutomationCommands.vue`
- `resources/js/pages/Admin/Automations.test.js`
- `resources/js/pages/Admin/Automations.vue`
- `routes/api.php`
- `routes/web.php`
- `tests/Feature/AutomationControlCentreTest.php`

## Finalized minimum coverage matrix

All named PHP cases below are in `tests/Feature/AutomationControlCentreTest.php`.
Frontend and bot tests are in the complete files listed below; no fragment-only
test deliverables are used.

| Category | Status | Concrete evidence |
| --- | --- | --- |
| A — validation | COVERED | `validates all definition boundaries without writing invalid versions`; `rejects unknown invocation fields and incorrectly typed values`; `requires explicit confirmation and a current version before admission` |
| B — normalization/defaults | COVERED | `defaults configured values before freezing and reading execution inputs`; `normalizes numeric input representations into the same resource identity` |
| C — persistence | COVERED | `creates encrypted command versions and reads safe inventory through HTTP`; `appends versions and retains the code and inputs attached to an earlier execution`; `requires inspection evidence before releasing an unconfirmed resource claim` |
| D — response contracts | COVERED | `filters command execution history and keeps output off the index`; `creates a Discord binding without network writes and serves a terminal-free manifest`; `exposes separate terminal and output permissions instead of leaking code through the index` |
| E — HTTP readback | COVERED | Store → DB assertion → index/show; update → frozen execution read; registration write → manifest read; resolution → saved controls read |
| F — asynchronous boundaries | COVERED | `queues ordinary invocations on the selected dedicated server connection` asserts the actual queued job/server; pending production approval asserts no dispatch; host/process, duplicate delivery, uncertain start, output budget, cancellation and explicit retry cases |
| G — frontend | COVERED | Editor/run/control requests and CSRF, immutable preview, action errors, independent abilities, quiet polls, stale display, pagination/filtering, cleanup and parent DIQ mounting; bot registration/admission is independently faked |

## Numbered requirements checklist

1. SATISFIED — Separate catalogue with immutable encrypted versions; existing Discord inventory retained.
2. SATISFIED — Both approved Linux destinations, dedicated queues and exact enabled host binding; no HTTP process execution.
3. SATISFIED — Strict normalized typed/default inputs; environment-only transport; reject known credential values and shell templates.
4. SATISFIED — Exact-version production approval, current runtime authority/target checks and durable approver evidence.
5. SATISFIED — Separate endpoint abilities and global administrator restriction; no guild-role privilege escalation.
6. SATISFIED — Identity-bound admission deduplication, per-resource overlap prevention and per-command concurrency.
7. SATISFIED — Bounded process/runtime/output, matching-host successful execution and wrong-host rejection for app/Horizon.
8. SATISFIED — Confirmed exit versus uncertainty; no replay of running/unknown deliveries.
9. SATISFIED — Prelaunch cancellation and requested running termination; safe explicit retries; inspect/resolve unknown with retained controls.
10. SATISFIED — Live Discord membership/role/guild/channel/linked-user checks, rechecked at execution with pause/binding revocation.
11. SATISFIED — Owned registration cleanup, unrelated-name collision protection and redacted registration errors.
12. SATISFIED — Existing Vue shell, compact responsive rows, shared dialogs/toasts and controlled action states.
13. SATISFIED — Bounded saved-only history/polling, inline initial errors and disposal on tab exit.
14. SATISFIED — Canonical architecture, enum, schema, API, UI and activation documentation updated.
15. SATISFIED — Production migration/activation remain explicitly separate; no generic OS/Git/agent/scheduler support claimed.

## Endpoint × verb authorization/scope matrix

Browser matrix guest/member cells map to parameterized cases `denies guests
every browser endpoint` and `denies ordinary members every browser endpoint`.
They exercise each listed method/path with existing target rows where applicable.
All approved browser routes also retain the existing global-admin/lifecycle middleware.

| Method/path | Guest | Ordinary member | Authorized global admin | Scoped positive evidence |
| --- | --- | --- | --- | --- |
| GET `/admin/automations/tasks` | 401 — guest matrix | 403 — member matrix | 200 — view Gate | `creates encrypted command versions and reads safe inventory through HTTP`; filtered history case |
| POST `/admin/automations/tasks` | 401 — guest matrix | 403 — member matrix | 201 — edit Gate | same create/readback case; definition validation matrix |
| GET `/admin/automations/tasks/{id}` | 401 — guest matrix | 403 — member matrix | 200 — edit Gate | create/readback; `exposes separate terminal and output permissions instead of leaking code through the index` denies absent edit ability |
| PUT `/admin/automations/tasks/{id}` | 401 — guest matrix | 403 — member matrix | 200 — edit Gate | immutable-version case; `rejects stale edits rather than overwriting another version` |
| POST `/admin/automations/tasks/{id}/run` | 401 — guest matrix | 403 — member matrix | 202 — run Gate | queue, approval, deduplication and concurrency cases; `rechecks run permission after admission and before any process launch` |
| GET `/admin/automations/tasks/executions/{id}` | 401 — guest matrix | 403 — member matrix | 200 — output Gate | frozen version/output cases; absent output ability denial |
| POST `/admin/automations/tasks/executions/{id}/control` | 401 — guest matrix | 403 — member matrix | action-specific permission | `records explicit approver and queues only the frozen approved execution`; `separates approval from run permission`; cancellation/retry/inspection-resolution cases |

These operational records are globally administered; community membership is
never used as ownership or access. Selected IDs use implicit record binding.
Ordinary users with a linked Discord role remain denied.

| Bot method/path | No/wrong credential | Credential plus permitted context | Scope/test evidence |
| --- | --- | --- | --- |
| GET `/api/discord/automations` | 401 — `requires bridge credentials for every automation bot endpoint` | 200 — terminal-free manifest | `creates a Discord binding without network writes and serves a terminal-free manifest` |
| POST `/api/discord/automations/run` | 401 — same matrix | 202 only after live user/context admission | `checks linked administrator identity and live roles before Discord admission`; no linked user, ordinary linked user, wrong guild/channel, missing role and paused-guild negative cases |
| POST `/api/discord/automations/bindings/{id}/registration` | 401 — same matrix | 200 metadata-only | `persists registration ownership without exposing a mutation to terminal code`; retired-ID and bot owned-registration tests |

## Frontend component checklist

- COVERED — Parent mounts the task workspace only in Commands, keeps existing registered observations and uses the existing app shell.
- COVERED — Initial pending/error/Retry, empty states and saved runner observations.
- COVERED — Create/edit inputs, server/target, production approval, optional Discord fields and optimistic version save.
- COVERED — Explicit run preview, fixed request ID, typed/default inputs, CSRF and no execution on open.
- COVERED — Pending approval is not success; exact terminal preview appears before approval.
- COVERED — Control confirmation, errors, unknown display and explicit inspection evidence.
- COVERED — Separate edit/run/output controls, offline/disabled run prevention and redacted plain-text output.
- COVERED — Independent bounded history paging/filtering and control actor display.
- COVERED — Quiet polling keeps content; failed background polling adds no banner; unmount aborts requests and timers.
- COVERED — Node tests fake Discord registration and API calls, protect unrelated commands and assert actor/context/request identity.
- Human review pending — Real-device visual/accessibility review and live runner/Discord activation. No live visual or end-to-end production claim is made.

## Per-file test count report

| Changed test file (full file) | Explicit `it(...)` declarations | Executed cases |
| --- | ---: | ---: |
| `tests/Feature/AutomationControlCentreTest.php` | 59 | 80 |
| `resources/js/pages/Admin/AutomationCommands.test.js` | 36 | 36 |
| `resources/js/pages/Admin/Automations.test.js` | 42 | 42 |
| `resources/js/components/automation-discord.test.js` | 25 | 25 |

Every changed test file exceeds the required 20 declarations. PHP is strict-types
Pest. Clocks and fixtures are fixed; provider/process/queue boundaries are faked.
The actual host-consumer rejection test fails closed before starting a worker.
No test contacts Discord or runs a real administrative terminal task.

## Checks actually run

Disposable local PHP environment:
`APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`
`APP_CONFIG_CACHE=/tmp/diq-pr22-no-config-cache.php CACHE_STORE=array`
`SESSION_DRIVER=array QUEUE_CONNECTION=sync`.

```sh
php artisan test tests/Feature/AutomationControlCentreTest.php tests/Feature/DiqBotManagementTest.php tests/Feature/CommunityRecruitingTest.php tests/Feature/LeaguesAccessTest.php tests/Feature/DiscordServerRoutesTest.php --compact
npm run test -- run resources/js/pages/Admin/AutomationCommands.test.js resources/js/pages/Admin/Automations.test.js resources/js/components/automation-discord.test.js resources/js/components/diq-bot-management.test.js
npm run build
```

- Final combined focused PHP: **410 passed, 2,106 assertions**, including the explicit queue-dispatch assertion.
- Focused JavaScript: **135 passed** across four files.
- Production Vite build: passed, **1,353 modules**. Existing stale Browserslist and jsdom localStorage warnings remain; no dependency updates were made.
- Targeted PSR-12 check passed for all 13 new PHP files. PHP syntax passed for 18 affected PHP files, Node syntax passed for the bot/runtime module, all four changed architecture YAML files parsed with Ruby YAML, and scoped whitespace checks passed.
- No `ci.sh`, full repository suite, production migration, live server task or bot restart was run. Unrelated known baseline suites were not reclassified as green.

**Migration required:** `2026_12_28_000001_create_automation_control_centre_tables.php`.
The exact command and separate app/Horizon activation steps are in
[the operator guide](../operations/automation-control-centre.md).
