# Tier 1 continuous source monitoring coverage

## Files changed or created

- `database/migrations/2026_12_02_000001_create_nhl_tier_one_source_monitors_table.php`
- `app/Models/NhlTierOneSourceMonitor.php`
- `app/Services/NhlTierOneMonitoring.php`
- `app/Jobs/MonitorNhlTierOneSourceJob.php`
- `app/Services/NhlTierOneHealth.php`
- `app/Http/Controllers/Admin/NhlSourceHealthController.php`
- `app/Providers/AppServiceProvider.php`
- `routes/web.php`
- `routes/console.php`
- `resources/js/admin/tier-one-monitor.js`
- `resources/js/components/TierOneMonitorControl.vue`
- `resources/js/components/TierOneMonitorControl.test.js`
- `resources/js/components/TierOneSourceAccordion.vue`
- `resources/js/components/TierOneSourceAccordion.test.js`
- `resources/js/components/TierOneSourceIcon.vue`
- `resources/js/pages/Admin/SourceHealth.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlTierOneMonitoringTest.php`
- `vitest.config.js` (reuse the installed Vue plugin for component tests; no dependency changes)
- `docs/architecture/imports/NhlTierOneSourceMonitoring.yaml`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/DB_SCHEMA.md` (only the new monitor inventory section)
- This coverage report.

## Finalized minimum coverage matrix

**COVERED means authored coverage, not an executed or passing test result.**
No tests, CI, lint, build, migration, imports, queues, scheduler or production operations were run.

| Category | Status | Authored coverage |
| --- | --- | --- |
| A: Validation/authorization | COVERED | Guest/non-admin denial; source, season, type and enabled validation; workspace scope and migration requirement |
| B: Normalization/state | COVERED | Persistent Play/Pause, bounded initial scan, resumable cursors, independent sources, enabled idle and actual execution |
| C: Persistence | COVERED | HTTP control → settings row → HTTP status read; no settings created by GET; retained cursor and evidence on error |
| D: Payload contract | COVERED | Monitor metadata, per-source assessed/unassessed counts, full denominator and source timestamps |
| E: HTTP read contract | COVERED | `lets a super admin persist Play and read its queued source state through HTTP` and subsequent work → HTTP findings checks |
| F: Queue/event work | COVERED | Explicit Bus assertions; one source lease across seasons; independent source admission; dirty game versions; stale delivery/failure rejection; recovery/backoff |
| G: Frontend | COVERED | Mounted Vue component tests for actions, labels, disabled states, progress, real execution, retained DOM and page-local request scope |

## Numbered requirements checklist

1. SATISFIED in authored code: six independently controlled source items.
2. SATISFIED in authored code: Play remains enabled until Pause; new monitors default paused.
3. SATISFIED in authored code: mini health shows coverage, missing/partial findings, quality, dates and checking progress.
4. SATISFIED in authored code: queued, checking, monitoring, pausing, paused and error states distinguish enabled settings from actual executing claims.
5. SATISFIED in authored code: Pause completes the claimed ten-game page, preserves progress and prevents further work.
6. SATISFIED in authored code: one admitted monitor per source across seasons, using existing games-processing workers.
7. SATISFIED in authored code: source/import changes request exact-game rechecks; bounded periodic sweeps cover other changes.
8. SATISFIED in authored code: checks preserve quality rules and do not import, repair, build pregame or change predictions.
9. SATISFIED in authored code: shared cache publication preserves other sources and newer findings, with no false all-source completion.
10. SATISFIED in authored code: durable migration, canonical schema/enum/architecture/UI documentation and explicit migration requirement.
11. SATISFIED in authored code: no new dependencies, global JavaScript state or worker provisioning.

## Endpoint × verb auth/scope matrix

| Endpoint / verb | Cell | Test |
| --- | --- | --- |
| PUT `/admin/nhl-game-imports/sources/monitor` | Guest blocked | `blocks guest control requests` |
| PUT same | Authenticated without permission blocked | `blocks authenticated users without super admin permission` |
| PUT same | Super admin allowed | `lets a super admin persist Play and read its queued source state through HTTP` |
| PUT same | Workspace validation | `retains current workspace scope validation before allowing controls` |
| PUT same | Server-controlled seasons | `applies the shared card control only to server-validated inventory seasons` |
| PUT same | No standalone scope escalation | `does not allow a standalone request to broaden itself to all seasons` |
| PUT same | Selected drawer scope | `keeps the shared drawer control limited to its selected season` |
| GET `/admin/nhl-game-imports/sources` | Guest blocked | `blocks guest health reads` |
| GET same | Authenticated without permission blocked | `blocks health reads by users without super admin permission` |
| GET same | Super admin allowed; action-driven read | `lets a super admin persist Play and read its queued source state through HTTP` |

Organization/owner cells are N/A for existing global super-admin operational routes.
The existing authorization and lifecycle middleware are retained.

## Frontend component checklist

- COVERED: actions emit only the requested Play/Pause boolean for their own component.
- COVERED: page-local payload identifies the source and exact season/workspace scope.
- COVERED: disabled, queued, checking, monitoring, pausing, paused, error and unavailable-schema states.
- COVERED: reactive state transitions preserve controls and do not trigger writes during polling.
- COVERED: accessible labels, pressed state and progress semantics.
- COVERED: reserved activity region and reduced-motion progress styling.
- COVERED: external calls and real-time dependencies are absent from component tests.
- Authored integration: both screens reuse the component and existing toasts, preserving scroll/selection during quiet refresh.

## Per-file test count report

| File | Explicit `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlTierOneMonitoringTest.php` | 70 |
| `resources/js/components/TierOneMonitorControl.test.js` | 35 |
| `resources/js/components/TierOneSourceAccordion.test.js` | 52 |

## Accordion follow-up

This follow-up adds no migration, new endpoint or worker behavior. Its changed
files are the two source services, the existing compact control and its tests,
the new accordion and its tests, the SAT Models page, the existing backend test
file, and the canonical enum/UI/architecture documents plus this report.

### Coverage matrix

| Requirement | Authored coverage |
| --- | --- |
| Collapsed initially; all requested header elements remain visible | COVERED: accordion defaults, header name/status, health bar, two percentages, total games and exactly one pair of source controls |
| Expand/collapse without remounting or losing state during refresh | COVERED: disclosure, retained nodes, open/closed reactive refresh tests |
| Season-by-season health | COVERED: chronology, labels, game counts, per-season percentages and absence of worker counters; backend `by_season` cases retain the prepared metadata contract |
| No season-level controls | COVERED: season articles contain no buttons, inputs or selects |
| Confirmation separate from completeness | COVERED: real PBP records with and without accepted verification; 50% confirmed vs 100% complete; full-population and per-season denominator tests |
| Unknown separate from known zero | COVERED: empty/unassessed backend cases and null/zero UI percentages |
| Existing control behavior and authorization | COVERED: compact-control cases and existing action-driven HTTP/auth/scope matrix above |
| Quiet rendering, accessibility and motion | COVERED: disclosure ARIA, reserved activity region, reduced-motion classes and no writes on prop refresh |

### Requirements checklist

1. SATISFIED in authored code: independent source accordions start collapsed.
2. SATISFIED in authored code: headers show name, status, source Play/Pause, quality-confirmed and record-complete percentages, health bar and game count.
3. SATISFIED in authored code: expanded season rows show their own details and no controls.
4. SATISFIED in authored code: both percentages use the full respective population, with missing verification and unassessed data preserved.
5. SATISFIED in authored code: existing source-wide control scope, checking jobs and read authorization remain in place.
6. SATISFIED in authored code: disclosure state survives quiet refresh; disclosure and controls are separate interactions.
7. SATISFIED in authored code: additive season metadata exposes no internal lease tokens.

The existing GET/PUT authorization and scope matrix above remains applicable;
there is no new endpoint, permission or tenant boundary. The component coverage
now additionally verifies disclosure ARIA, independent button behavior, read-only
season rows, reduced motion and retained DOM. Counts above refer to explicit
authored cases, not executed tests.

## Reference-design follow-up

The approved visual references are retained at:

- `docs/designs/tier-one-command-cards-mobile-reference.png` — source list.
- `docs/designs/tier-one-source-status-reference.png` — expanded source details.

This presentation-only follow-up changes the two source UI components, adds a
decorative source icon component, adapts the SAT Models health-grid placement,
updates the two Vue suites and promotes the visual authority into UI and
architecture docs. No backend calculations, monitoring controls, queue routing,
API requests or migrations change.

| Requirement | Authored coverage |
| --- | --- |
| Command card uses live name/status and one Play/Pause pair | COVERED: existing disclosure/control cases and command-mode admission/event cases |
| Metric strip uses actual confirmed, complete and game-count values | COVERED: dedicated data metric assertions, zero/null cases and total-game check |
| Health bar represents record coverage and confirmed subset | COVERED: record-completeness ARIA value and distinct cyan/lime bar widths, independently of monitor progress |
| Expanded ring represents the complete percentage | COVERED: accessible ring label and ring offset at known completeness |
| Expanded metadata retains game and date context | COVERED: metadata group and actual complete/total values |
| Season rows prioritize the two health values | COVERED: season values/counts, no buttons or worker counters, retained sorted rows |
| Controls-only styling preserves existing behavior | COVERED: no duplicate status/scan bar, unchanged disabled states and action events |
| Quiet updates retain disclosure state and reserved feedback | COVERED: existing reactive-state/disclosure cases and reserved source feedback area |

Numbered requirements above remain satisfied in authored code with the health
bar replacing operational scan progress in this display. Authorization/scope
matrix is unchanged because no endpoints or permission boundaries change. Vue
coverage verifies the exposed DOM/payload contracts; no visual browser comparison,
test execution or build was run. No new migration is required for this follow-up.

## Mobile edge and disclosure-scroll follow-up

Files changed: `resources/js/components/TierOneSourceAccordion.vue`,
`resources/js/components/TierOneSourceAccordion.test.js`,
`resources/js/pages/Admin/SatModels/Index.vue`, `docs/UI_DESIGN.md`,
and this coverage report. The complete component test file is the review artifact.

| Minimum coverage | Authored case | Status |
| --- | --- | --- |
| Mobile header alignment after opening | aligns an expanded mobile header after its disclosure finishes | COVERED |
| Restore original position after closing | restores the original mobile scroll position when collapsed | COVERED |
| Reduced motion without animation events | uses immediate mobile scrolling for reduced motion without a transition event | COVERED |
| Desktop retains its viewport | does not move the desktop viewport on expansion or collapse | COVERED |
| Ignore bubbled, unrelated and repeated animation events | ignores child transitions and unrelated transition properties | COVERED |
| Background refresh does not scroll | does not scroll again when open source health refreshes | COVERED |
| Monitoring controls do not scroll | does not scroll when mobile monitoring is paused | COVERED |
| Reopening uses a fresh return position | captures a fresh return position for each mobile opening | COVERED |

Requirements checklist:

1. SATISFIED in authored code: zero mobile horizontal panel/item padding and no item side borders; existing vertical spacing retained.
2. SATISFIED in authored code: explicitly opening aligns the header after disclosure motion; closing restores the saved viewport.
3. SATISFIED in authored code: reduced-motion users scroll immediately; desktop and background refreshes retain their viewport.
4. SATISFIED in authored code: existing metric, disclosure, scope and monitoring behavior retained.

Endpoint × verb authorization/scope: not applicable to this follow-up; no HTTP,
database, permission or backend behavior changes. The existing matrix remains
unchanged. Frontend checklist: state transitions and DOM effects asserted;
geometry, media preferences and scroll positions explicitly stubbed; no clocks,
external calls or new application-global state. Mocks are removed after each case.
The modified suite has 42 `it(...)` cases. Tests/builds were not executed;
only diff checks and source review were performed. No new migration is required.

## Newest-season-first ordering

Files changed: `resources/js/components/TierOneSourceAccordion.vue`,
`resources/js/components/TierOneSourceAccordion.test.js`, `docs/UI_DESIGN.md`
and this report. The complete test file remains the review artifact.

| Minimum coverage | Authored case | Status |
| --- | --- | --- |
| Every source displays the newest season first | orders the displayed seasons newest first | COVERED |

1. SATISFIED in authored code: descending season order is applied by the shared component.
2. SATISFIED in authored code: existing values, controls and disclosure behavior remain unchanged.

Endpoint × verb auth/scope: not applicable; no endpoint or permission changes.
Frontend checklist: deterministic DOM order asserted, no network/clock dependencies,
no new global state. The modified suite retains 42 `it(...)` cases. Tests/builds
were not run. No migration is required.

## Continuous recovery and visible errors

Files changed in this follow-up:

- `app/Services/NhlTierOneMonitoring.php`
- `app/Services/NhlTierOneHealth.php`
- `app/Jobs/RepairNhlTierOneSourceJob.php`
- `resources/js/admin/tier-one-monitor.js`
- `resources/js/components/TierOneSourceAccordion.vue`
- `resources/js/components/TierOneSourceAccordion.test.js`
- `resources/js/components/TierOneMonitorControl.test.js`
- `resources/js/components/TierOneMonitorControl.vue` (Play/Pause descriptions disclose recovery behavior)
- `tests/Feature/NhlTierOneMonitoringTest.php`
- `docs/architecture/imports/NhlTierOneSourceMonitoring.yaml`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/ENUMS.md`, `docs/UI_DESIGN.md`, `docs/ARCHITECTURE_INVENTORY.md`, this report.

This follow-up supersedes the original checks-only behavior: Play now authorizes
bounded source repair admission as well as continuous checks. Actual provider work
still runs in the existing repair job under game/source locks. Player/arena
references remain in their canonical maintenance pathways. No new migration,
worker configuration, production operation or partner API change is included.
The complete test files are the review artifacts.

| Minimum coverage | Authored tests | Status |
| --- | --- | --- |
| Continuous unfinished work and prompt later pages | immediately admits another check when a full pass still has gaps; continues later scan pages promptly even after an earlier full scan | COVERED |
| Healthy scope waits; failed references remain visible | keeps healthy sources waiting without automatically repairing them; does not automatically import canonical player or arena references | COVERED |
| Canonical repair and read contract | admits a canonical repair after publishing missing source evidence; rechecks repaired evidence without shrinking the full season denominator | COVERED |
| Duplicate, source concurrency and cooldown | coalesces repeated automatic repair admissions for the same source; limits automatic repairs to one active game per source; serializes automatic repairs by source as well as by game; respects the cooldown before repairing the same failed game again | COVERED |
| Pause, active imports and seasonal fairness | skips automatic admission when an existing import owns the game; cancels queued automatic repair before importing when monitoring is paused; does not queue repair when Pause arrives during a checking page; rotates unfinished work across seasons instead of monopolizing the first season | COVERED |
| Private metadata and scope | does not expose internal automatic repair monitor identity in HTTP; does not show another seasons automatic repair outside its requested scope | COVERED |
| Errors separated from unknown/unconfirmed | shows failed-game percentage separately from unconfirmed games; shows errors as unknown for an unassessed source; shows zero errors when checked games have no failures; uses each seasons own denominator for its error percentage | COVERED |
| Actionable failures and truthful activity | opens the source findings when its failure percentage is pressed; shows the executing worker and current game in reserved activity space; does not claim an executing worker when work is queued; shows automatic repair status and game independently of the checker; identifies reference findings that need their maintenance pathway | COVERED |

Requirements checklist:

1. SATISFIED in authored code: Errors % and failed-game counts are independently visible and source failures open findings.
2. SATISFIED in authored code: enabled incomplete/unconfirmed scopes keep checking; known healthy/empty scopes retain routine monitoring.
3. SATISFIED in authored code: supported source recovery reuses canonical jobs, with deduplication, source/game locks and per-game cooldown.
4. SATISFIED in authored code: Pause prevents queued automatic imports from starting; current claimed work retains its existing finish semantics.
5. SATISFIED in authored code: actual checker, waiting, repair status and reference-maintenance needs remain distinct; percentages retain full population counts.
6. SATISFIED in authored code: no production operations or tests/builds were run and no new migration is required.

Endpoint × verb authorization/scope: the existing PUT/GET super-admin matrix above
remains applicable, with its action → persisted monitor → GET tests retained.
Manual POST repair retains explicit confirmation; its existing feature coverage
in `tests/Feature/NhlTierOneHealthTest.php` remains unchanged. Automatic admission
has no new HTTP endpoint and requires an enabled, matching source/season/type
monitor at admission and execution. Frontend state/DOM coverage is deterministic,
uses no remote calls and adds no application-global state. Backend tests freeze
time, block stray HTTP and assert fake queue dispatch; provider effects are mocked.
Current per-file counts: backend 70, accordion 51, controls 35. All exceed 20.
These are authored cases, not passing results. Only source review and diff checks
were performed; no tests, build, lint or operational commands were executed.

## Compact checking-status placement

Files changed: `resources/js/components/TierOneSourceAccordion.vue`,
`resources/js/components/TierOneSourceAccordion.test.js`, `docs/UI_DESIGN.md`
and this report. The complete suite remains the test review artifact.

| Minimum coverage | Authored case | Status |
| --- | --- | --- |
| Checking details share the existing status under the title | shows checking context in the existing status beneath the title | COVERED |
| Queued work does not claim execution | does not claim an executing worker when work is queued | COVERED |
| Repair and reference detail stays inside the disclosure | keeps repair details in the expanded content instead of the header; identifies reference findings that need their maintenance pathway | COVERED |
| No activity area follows the progress bar | ends the compact header at the progress bar even when repair has completed | COVERED |

1. SATISFIED in authored code: checking date/game are appended to the existing single-line status, with overflow available through its tooltip.
2. SATISFIED in authored code: the collapsed header ends at the progress bar, restoring the compact height.
3. SATISFIED in authored code: repair status, last activity and reference-maintenance guidance stay in the expanded area.

Endpoint × verb authorization/scope: not applicable; backend behavior, routes and
permissions are unchanged. Frontend checklist: status/DOM placement and disclosure
states asserted; existing deterministic mount and cleanup retained; no network,
clock, global state or queue behavior added. The modified suite has 52 `it(...)`
cases. Tests/builds were not run; only source review and diff checks were performed.
No migration is required.

## Human-run checks

**Migration required** before using the controls:

`2026_12_02_000001_create_nhl_tier_one_source_monitors_table.php`

```sh
php artisan migrate
php artisan test tests/Feature/NhlTierOneMonitoringTest.php tests/Feature/NhlTierOneHealthTest.php
npm run test -- --run resources/js/components/TierOneMonitorControl.test.js resources/js/components/TierOneSourceAccordion.test.js
npm run build
```

Use the existing scheduler and games-processing queue deployments; this change
does not provision or operate production workers. Migration/test execution and
human review remain outstanding.
