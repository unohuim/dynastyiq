# PR21 DIQ bot management review

Human completion approval is outstanding. Code/test/build/push authorization was
explicit; production mutation authorization was not. No production operation was
performed. The test acknowledgment gate was recorded in chat before authoring.
Canonical behavior: `architecture/application/DiqBotManagement.yaml`.

## Requirements and coverage

| Requirement | Regression evidence |
| --- | --- |
| Global admin boundary; community roles insufficient | PHP `denies guests on every admin read and control`, `denies nonadmin users on every read and control`, `does not grant global bot management to a community manager` |
| Saved-only page and quiet polling | PHP `serves the standard Vue page without starting jobs or external calls`; Vue initial-read, quiet-poll, error-preservation and cleanup tests |
| Separate app/bot/actual worker observations | PHP heartbeat roundtrip, explicit probe and worker-presence tests; Vue configuration health tests |
| Stale evidence stays unknown | PHP stale heartbeat and stale controls tests; Vue missing evidence tests |
| Per-guild Pause/Resume/Remove retain local ownership | PHP persistence/readback, installation recheck, typed removal and unrelated-guild tests; Vue confirmation/settings tests |
| Pause execution and independent feature switches | PHP direct guild/channel boundary, role/draft feature tests, terminal paused recruiting test; Node paused command/welcome/role tests |
| Fixed PM2 target, disabled absent host binding | PHP fixed argument/process fake, disabled configuration, wrong host, confirmation and arbitrary-command rejection; Vue disabled controls/unknown result tests |
| UUID binds actor, bot, connection, action and settings | PHP repeated request deduplication, changed settings and foreign bot identity tests |
| Encrypted/redacted future exchanges | PHP HTTP write → encrypted DB → authorized read; Node commands/messages/modal/private reply tests; Vue plain-text escaping |
| Safe bounded outage behavior | Node buffer/dropped counts, observation-only retry, bounded admission waits and provider-error redaction |
| Grouped threads, filters and pagination | PHP grouped thread and metadata filter tests; Vue threads, filtering and paging tests |
| Read-only command inventory | PHP observed registration/usage; Node registration refresh; Vue no editing controls |
| Preserve existing community workflow | CommunityRecruiting, LeaguesAccess and DiscordServerRoutes focused suites |

## Endpoint authorization and scope matrix

Every browser route additionally retains existing authenticated admin lifecycle
middleware; `manage-diq-bot` checks the global super-admin role. Numeric connection
IDs from other bot identities return 404. Bot bridge secrets never grant browser
access. No domain records are created by admin GETs.

| Endpoint/verb | Guest | Nonadmin | Global admin | Scope/test names |
| --- | --- | --- | --- | --- |
| GET `/admin/automations` | 401 | 403 | 200 | parameterized `denies guests...`, `denies nonadmin...`; `serves the standard Vue page...` |
| GET `/admin/automations/overview` | 401 | 403 | 200 | same matrices; `stores heartbeat then exposes the same observed health through the admin read` |
| GET `/admin/automations/servers` | 401 | 403 | 200 | same matrices; `persists pause without removing installation configuration or community ownership` |
| GET `/admin/automations/exchanges` | 401 | 403 | 200 | same matrices; `stores encrypted redacted messages then returns their safe content to the admin`; `groups conversations and opens the selected thread in chronological order` |
| GET `/admin/automations/commands` | 401 | 403 | 200 | same matrices; `provides registered command observations and counted usage without running commands` |
| POST `/admin/automations/process` | 401 | 403 | validated action | same matrices; `requires confirmation and refuses arbitrary process commands`; `runs only the fixed PM2 bot target and never returns environment credentials` |
| POST `/admin/automations/worker-check` | 401 | 403 | 202 | same matrices; `queues the explicit worker health probe without performing Discord work` |
| POST `/admin/automations/connections/{connection}` | 401 | 403 | validated action | same matrices; pause/resume/remove/features roundtrips; `rejects a connection belonging to another bot identity` |
| POST `/api/discord/bot/heartbeat` | 401 without secret | same | secret required | parameterized `accepts heartbeat only with the configured bridge secret`; latest snapshot/readback tests |
| GET `/api/discord/bot/policy` | 401 without secret | same | secret required | same bridge matrix; `returns authoritative paused policy without leaking transcripts or configuration` |
| POST `/api/discord/bot/exchanges` | 401 without secret | same | secret required | same bridge matrix; encrypted write/read and duplicate telemetry tests |

Scope is global operational access, not arbitrary cross-community membership.
Existing Discord install routes retain organization/server relationship validation;
the global manager may open the existing install flow but Discord still controls
external installation authority. Existing DiscordServerRoutes tests remain green.
Browser mutations use normal session/CSRF; telemetry uses only its internal secret.

## Frontend checklist

- Existing Vue/Inertia/Tailwind AppLayout; no new Blade scripts or global state.
- Overview plus four compact, horizontally navigable sections on mobile.
- Existing WorkspaceDialog, focus/escape handling and injected toast feedback.
- Disabled unconfigured controls, typed destructive confirmations and visible
  unknown/error outcomes; no success toast for an uncertain operation.
- Native labelled controls and explicit loading/error/empty states.
- Bounded server/exchange pages, grouped conversations and plain-text rendering.
- Background polling preserves content and introduces no banner/layout shift.
- Abort obsolete requests; dispose requests/timers on unmount; no hidden writes
  from page load, polling, filtering or switching sections.
- Component tests verify behavior in jsdom; a real browser/mobile visual and
  assistive-technology review has not been performed.

## Per-file test count report

| New or modified test file | Explicit `it` declarations | Executed cases |
| --- | ---: | ---: |
| `tests/Feature/DiqBotManagementTest.php` | 47 | 63 |
| `tests/Feature/CommunityRecruitingTest.php` | 41 | 48 |
| `resources/js/components/diq-bot-management.test.js` | 32 | 32 |
| `resources/js/pages/Admin/Automations.test.js` | 41 | 41 |

The existing recruiting fixture now answers the new last-mile channel lookup
with a real DM channel shape. New PHP suites are Pest with strict types; clocks
and data are fixed. Discord/process/queue boundaries are faked; tests contact no
live service. No global fixture helpers were introduced. No dependencies changed.

## Checks actually run

Focused PHP environment:
`APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL=`
`APP_CONFIG_CACHE=/tmp/diq-pr21-unused-config-cache.php CACHE_STORE=array`
`SESSION_DRIVER=array QUEUE_CONNECTION=sync`.

```sh
php artisan test tests/Feature/DiqBotManagementTest.php tests/Feature/CommunityRecruitingTest.php tests/Feature/LeaguesAccessTest.php tests/Feature/DiscordServerRoutesTest.php
npm run test -- run resources/js/components/diq-bot-management.test.js resources/js/pages/Admin/Automations.test.js resources/js/pages/Communities/CommunityGmProspects.test.js resources/js/pages/Communities/CommunityWorkspace.test.js
npm run build
```

- Focused PHP: **324 passed, 1,841 assertions** across the four listed files.
- Focused JavaScript: **130 passed** across the four listed files.
- Production Vite build: passed, 1,352 modules. Existing stale Browserslist warning
  remains; no dependency updates were attempted.
- Broader notification suites were also executed: 26 PHP failures (11 manual
  report, 15 notification configuration) and one JavaScript failure. All 26 PHP
  failure names and the JS failure reproduced on untouched baseline `826caacb`
  in an isolated detached worktree. They include duplicate-guild fixtures,
  source-window/report fixture expectations, HTTP fake behavior and a numeric
  webhook ID expected as a string. These are documented, not silently repaired
  outside PR21. Therefore the full expanded check is **not green**.
- PHP syntax, Node syntax, YAML parsing and scoped whitespace checks are recorded
  with the final local validation; no `./ci.sh`, production checks or live bot
  operations were run.

## Limits and activation

**Migration required:**
`2026_12_24_000001_add_diq_bot_management_tables.php`. Run the exact scoped command
in [activation instructions](../operations/diq-bot-management.md) before opening
the panel. New bot capture needs the separately approved runtime restart; queued
execution checks need the normal separately approved worker reload. Process
controls remain disabled until the existing PM2 instance/user/path and app host
binding are explicitly configured. No production configuration was changed.

One worker probe observes one worker, not the full worker fleet. Registration is
the observed global Discord inventory. Content search uses safe metadata, not
encrypted body scans. Attachments, edits, voice and historical exchanges are not
archived. The Node observation buffer is bounded and non-durable; no retention
deletion is enabled. PR22's command editor/runner and multiple bot runtimes are
excluded. Domain delivery records remain the authority when operational
observation capture is unavailable.


## Approved follow-up: place DIQ inside `/admin`

The shared Vue panel now mounts under the authorized DIQ tab at
`/admin?tab=diq`. Both desktop/mobile account links target that tab. The retained
standalone route uses the same renderer and endpoint configuration. No additional
migration, bot restart or production configuration change belongs to this UI fix.

| Requirement | Test evidence |
| --- | --- |
| Admin page supplies endpoint URLs without reading DIQ health | PHP `supplies DIQ tab endpoints without reading bot observations on the admin page`; asserts no bot-table queries, jobs, HTTP or processes |
| Existing admin access boundary | PHP `denies guests the admin DIQ tab entry`, `denies ordinary members the admin DIQ tab entry` |
| Organization admin cannot access global bot data | PHP `omits DIQ configuration for an organization scoped administrator`; hub keeps unauthorized query/programmatic selections on existing tabs |
| Correct navigation and retained entry | PHP `points DIQ navigation at the embedded admin tab`, `shares the same endpoints between the retained standalone page and admin tab` |
| Mounted content contains all five sections without nested shell | Vue `embeds every DIQ section without a second app layout or main element`; dashboard template compiles with conditional shared-panel mounting and no iframe |
| Initial request, inline failure/Retry, no polling a failed initial load | Vue `loads the embedded DIQ overview only when the panel mounts`, `keeps a failed initial DIQ load local and offers Retry`, `does not repeatedly poll an initial overview that failed to load` |
| Leaving tab cancels in-flight work | Vue `aborts initial DIQ loading when its admin tab is left`; existing unmount/poll disposal tests retained |
| Existing actions still work inside tab | Vue `uses the same server controls inside the embedded admin panel` |

Endpoint/verb matrix additions: GET `/admin?tab=diq` returns 401 for JSON guests,
403 for ordinary members and 200 for an authorized global admin with safe endpoint
props. An organization-scoped admin may enter the existing admin shell but receives
null DIQ endpoint configuration; DIQ API reads remain 403. The prior browser/bot
endpoint matrices remain unchanged. No new public API or mutation is introduced.

Follow-up checklist: authorized tab/deep-link state, mount-only data acquisition,
all five sections, standalone compatibility, inline loading/error/Retry, cleanup,
existing shared shell once, direct account-menu link, safe endpoint props and
unchanged action authorization are covered. Real-device visual review is pending.

Follow-up execution uses the same disposable local PHP environment documented
above. Focused PHP suites, focused JavaScript suites and production build were
rerun. The older unchanged `admin-hub.test.js` was also run separately: 111 pass,
54 fail, with the exact same failing test names on baseline `826caacb`. Its
existing browser-fixture/asset-URL issues were not changed as part of this fix.
New DIQ hub behavior is covered in the cohesive Automations component suite.
The expanded legacy suite therefore remains non-green, independently of DIQ.

Follow-up focused result: **330 PHP tests / 1,889 assertions passed**,
**141 JavaScript tests passed**, and the production build passed (1,352 modules).
PHP/Node syntax, YAML parsing and scoped whitespace checks passed.
