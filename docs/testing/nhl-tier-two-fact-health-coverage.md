# Tier 2 summarized-fact health coverage

## Files changed or created

- `database/migrations/2026_12_03_000001_create_nhl_tier_two_fact_monitors_table.php`
- `app/Models/NhlTierTwoFactMonitor.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `app/Services/NhlTierTwoFactHealth.php`
- `app/Jobs/CheckNhlTierTwoFactsJob.php`
- `app/Jobs/RepairNhlTierTwoFactsJob.php`
- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `app/Providers/AppServiceProvider.php`
- `routes/web.php`, `routes/console.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/components/TierOneSourceAccordion.vue`
- `resources/js/components/TierOneSourceAccordion.test.js`
- `resources/js/components/TierTwoFactFindings.vue`
- `resources/js/components/TierTwoFactFindings.test.js`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/architecture/admin/NhlSatWorkspace.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`, `docs/ENUMS.md`, `docs/UI_DESIGN.md`, `docs/DB_SCHEMA.md`
- This coverage report.

The complete test files are the review artifacts. COVERED below means authored
coverage, not an executed or passing result. Tests, lint, build, migrations,
imports, jobs, schedulers and production operations were not run.

## Finalized minimum coverage matrix

| Category | Coverage | Status |
| --- | --- | --- |
| A — request validation and authorization | Guest/non-admin denial for GET, PUT and POST; allowed admin writes; registry/season/boolean/confirmation/game/finding validation | COVERED |
| B — normalization and lifecycle | Paused defaults, explicit Play/Pause, one-game continuation, healthy waiting, incomplete continuation, failure backoff and stale delivery fences | COVERED |
| C — persistence | Admin PUT → monitor row assertions → worker publication → GET facts; confirmed POST → canonical builder mock writes facts → GET verified repair | COVERED |
| D — response contract | Full population counts, distinct completeness/quality, blocked/repairable findings, private token exclusion, saved repair state and unknown unassessed values | COVERED |
| E — read contract | Action-driven HTTP checks and repairs; GET has no dispatch or settings creation | COVERED |
| F — asynchronous work | Fake queue assertions, games-processing routing, coalesced Play/changes, pause-aware repair, active-import exclusion and immutable repair replay | COVERED |
| G — frontend | Shared-card Tier 2 configuration; real findings renderer actions, disclosure compatibility, confirmation, blocked-source guidance, quiet refresh, initial errors/loading and pagination | COVERED |
| Shot facts | Missing/withdrawn/obsolete events; source strength and geometry mismatches; matching facts and legitimate verified zero-attempt population | COVERED |
| Unit graph | Raw participant omissions, invalid durations, out-of-shift membership, matching graph and event/strength disagreement | COVERED |
| On-ice summaries | Matching player/unit counts; missing player and unit summaries; bad SAT, stored IPP and unit goals; positive goal participation/IPP and goalie manpower split requirements | COVERED |
| Individual summaries | Official participant presence, individual PBP scoring discrepancy, read-only comparator and zero-exposure backup exclusion | COVERED |

The audit verifies the defined event, participant, exposure and comparison fields;
it does not certify every enrichment column, provider truth, model xG rating or
downstream pregame/prediction. Ambiguous shift-boundary evidence remains unchecked.
An existing builder completing without eliminating a finding does not certify it.

## Numbered requirements checklist

1. SATISFIED in authored code — a peer Tier 2 box immediately follows Tier 1; the other pregame layers remain separate.
2. SATISFIED in authored code — four datasets use the compact shared cards, collapsed by default, with the established mobile and newest-season design.
3. SATISFIED in authored code — Complete, Confirmed, Errors and game counts retain full inventory denominators and unavailable values.
4. SATISFIED in authored code — IPP stays stored in its existing summary table and its value is independently checked against distinct participation/goals.
5. SATISFIED in authored code — persistent controls and claims use a new global operational table; statistics are not copied into it.
6. SATISFIED in authored code — one-game checks run independently of canonical targeted repairs, using game/dataset locks, fences and cooldown.
7. SATISFIED in authored code — source prerequisites block unsafe derived recovery; the inspector explains causes and links to Tier 1.
8. SATISFIED in authored code — GET uses saved findings only; quiet page refresh retains user context; no provider/import/build occurs on navigation.
9. SATISFIED in authored code — source notifications coalesce after commit and cannot fail an otherwise successful import; periodic scans recover missed notices.
10. SATISFIED in authored code — the migration is explicitly identified; all execution remains human-owned.

## Endpoint × verb auth/scope matrix

All routes retain the existing global super-admin/lifecycle middleware.
Organization/owner scoping is N/A for global NHL facts. Scope is nevertheless
server-owned shared regular-season inventory; arbitrary season/game escalation
is rejected.

| Route and verb | Cell | Authored test |
| --- | --- | --- |
| GET `/admin/nhl-game-imports/facts` | Guest denied | blocks guest fact reads |
| GET same | Authenticated without permission denied | blocks non-admin fact reads |
| GET same | Super-admin, action-driven read | persists an admin Play request and exposes the resulting checked facts through HTTP |
| GET same | No write/dispatch on read | does not dispatch or create monitor settings from a read |
| PUT `.../monitor` | Guest denied | blocks guest monitor writes |
| PUT same | Authenticated without permission denied | blocks non-admin monitor writes |
| PUT same | Super-admin allowed; persistence asserted | persists an admin Play request and exposes the resulting checked facts through HTTP |
| PUT same | Scope and input validation | rejects datasets outside the Tier 2 registry; rejects a season outside the shared inventory; requires the enabled boolean |
| POST `.../repair` | Guest denied | blocks guest fact repairs |
| POST same | Authenticated without permission denied | blocks non-admin fact repairs |
| POST same | Super-admin, action-driven repair/read | admits an explicitly confirmed admin repair and exposes it on a later read; executes an admitted shot repair once and publishes its verified result through HTTP |
| POST same | Confirmation, scope and stale evidence | rejects unconfirmed manual repair requests; rejects repair games outside the shared inventory; rejects a stale finding instead of repairing a different revision of the evidence |

## Frontend component checklist

- Shared card keeps the existing disclosure, scroll restoration and source controls;
  one additional case verifies dataset description, icon/season configuration and action label.
- Findings component is presentation-only and emits selected season/filter/page,
  repair, confirmation-cancel, retry and source-inspection actions. Parent request
  identities and component lifecycle guard late responses.
- Cases assert actual DOM values and state transitions, including existing content
  during quiet refresh and no false counts on an initial empty load.
- Source blockers have an actionable Tier 1 link; unsupported ambiguous evidence
  offers no misleading rebuild; active repair/busy states disable duplicate actions.
- No network, wall-clock or random dependencies are used in component tests.
  Backend tests freeze time/UUIDs, block stray HTTP and fake queued work.
- No application-global JavaScript state or dependency changes are introduced.

## Per-file test count report

| File | Explicit `it(...)` cases |
| --- | ---: |
| `tests/Feature/NhlTierTwoFactHealthTest.php` | 58 |
| `resources/js/components/TierTwoFactFindings.test.js` | 25 |
| `resources/js/components/TierOneSourceAccordion.test.js` | 53 |

These counts meet the per-file minimum of 20. They are not execution results.
Static diff review does not replace human-run PHP/Vue checks or a browser review.

## Human-run checks and first use

**Migration required:**
`2026_12_03_000001_create_nhl_tier_two_fact_monitors_table.php`.
Run before using Tier 2 controls:

```sh
php artisan migrate
```

Suggested checks, not executed by Codex:

```sh
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php
npm run test -- --run resources/js/components/TierTwoFactFindings.test.js resources/js/components/TierOneSourceAccordion.test.js
npm run build
```

Use the existing scheduler and games-processing workers. New dataset controls
default paused. After migration, open Pregame and explicitly press Play on the
desired Tier 2 items. The first checks populate prepared findings; no season
reimport or pregame rebuild is required to start assessment. Human validation,
migration execution and review remain outstanding.
