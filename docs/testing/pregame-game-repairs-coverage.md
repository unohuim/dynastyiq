# Shared Pregame Game Repairs

Execution status: coverage authored, not executed. No tests, builds, imports,
queues, schedulers, migrations or production operations were run. No migration
is required; repair checkpoints use the existing import-run payload.

## Files changed or created

- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Jobs/VerifyNhlPregameGameRepairJob.php`
- `app/Jobs/AdvanceNhlAutomaticGameRepairJob.php`
- `app/Services/NhlPregameSourceRepairs.php`
- `app/Services/NhlTierTwoFactHealth.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `app/Services/NhlImportOrchestrator.php`
- `app/Services/NhlGameImportRunControl.php`
- `routes/web.php`
- `routes/console.php`
- `resources/js/components/TierTwoFactFindings.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlPregameGameRepairsTest.php`
- `resources/js/components/TierTwoFactFindings.test.js`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/architecture/imports/NhlImportOrchestrator.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- This coverage report.

## Minimum coverage matrix

These statuses describe authored coverage, not passing test results.

| Requirement | Coverage | Evidence |
| --- | --- | --- |
| A: Authorization and inventory/confirmation/identity validation | COVERED | Guest/member deny cases; confirmation, season, completed-state, dataset, player and event rejection tests |
| B: Exact game scope and Full processing opt-in | COVERED | `persists explicit full import scope and exposes it through the shared list` |
| C: Durable correlation, deduplication and checkpoint fencing | COVERED | Active import and queued-check coalescing; duplicate delivery, old failure, interrupted handoff and retry tests |
| D/E: Action → DB → HTTP read | COVERED | Persisted Full scope; canonical player/event identity; terminal pass/failure and retained discrepancy tests |
| F: Existing discovery and games-processing verification handoffs | COVERED | Discovery dispatch, enrichment admission, repeated notification and scheduled recovery assertions |
| G: Confirmation, shared-list progress, navigation and failure state | COVERED | Vue component and workspace tests listed below |
| Automatic pathway selection | COVERED | Fresh assessment before admission; source-first selection; verified-source fact rebuild; healthy no-op; unsupported references; unrelated arena finding cases |
| Child completion and recovery | COVERED | Source and fact rechecks; unchanged and failed repair findings; interrupted automatic assessment; generation and cycle fencing |

## Requirements checklist

1. SAT Pregame has a shared repair list independent of the open drawer: SATISFIED.
2. Explicit re-import uses the existing exact-game discovery/Full pathway: SATISFIED.
3. Requests retain canonical player/event provenance and coalesce by game: SATISFIED.
4. Import completion is separate from fresh source and summarized-fact checks: SATISFIED.
5. Every required check must pass before displaying Checks passed: SATISFIED.
6. Checks publish through the existing health services; paused monitors remain paused: SATISFIED.
7. Requests/readers do not run audits, modify production data or rebuild predictions: SATISFIED.
8. Lost handoff recovery retains checkpoints and never overwrites newer results: SATISFIED.
9. Readonly/manual review performed; execution remains human-owned: SATISFIED.
10. One Repair action delegates pathway selection to existing native admission/jobs: SATISFIED.
11. Source refresh precedes dependent fact repair; unrelated references do not bypass native prerequisite checks: SATISFIED.
12. Completion starts a fresh verification cycle; unchanged repair attempts are bounded: SATISFIED.

## Endpoint × verb × authorization/scope

NHL repair facts are global; organization and owner scope do not apply.
Existing super-admin and lifecycle middleware remain in place.

| Endpoint | Guest | Member | Super-admin | Scope |
| --- | --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts/game-repairs` | `requires authentication to read game repairs` | `denies ordinary users access to the repair list` | `persists explicit full import scope and exposes it through the shared list` | Bounded latest tracked repairs; no arbitrary inventory input |
| POST `/admin/nhl-game-imports/facts/reimport` | `requires authentication to reimport a game` | `denies ordinary users reimport admission` | `retains canonical player and same-game event identities in a requested repair` | `rejects a game outside shared inventory`, `rejects an unavailable inventory season`, `rejects unfinished games`, `rejects event identities from another game` |
| POST `/admin/nhl-game-imports/facts/auto-repair` | `requires authentication for automatic repair` | `denies ordinary members automatic repair` | `persists automatic assessment before choosing any import or rebuild` | `requires confirmation for automatic repair`, `rejects automatic repair outside the shared game inventory`, `rejects automatic repair for unavailable seasons`, `rejects automatic repair for games that are no longer completed` |

## Frontend component checklist

- Confirmation, cancellation, busy controls and scope-change reset: COVERED.
- Repair from an event retains the current event view: COVERED.
- Failed admission is visible without dropping event evidence: COVERED.
- Shared list loads independently of a findings drawer: COVERED.
- Imported versus queued verification and completed checks: COVERED.
- Refresh failures retain the existing progress list: COVERED.
- New verification data appears without a page reload: COVERED.
- Reopening a row uses the exact game, dataset and player: COVERED.
- Confirmed action sends scoped POST, shows existing toast and retains drawer/list: COVERED.
- Mocked requests, fixed test time and no added global application state: COVERED.
- One Repair action for both source-blocked and fact-only findings: COVERED.
- Automatic selected work is shown without fabricated Full-import stage counts: COVERED.

## Per-file test counts

| Test file | `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlPregameGameRepairsTest.php` | 56 |
| `resources/js/components/TierTwoFactFindings.test.js` | 88 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 201 |

Whitespace check performed: `git diff --check`.

Human-run checks:

```bash
php artisan test tests/Feature/NhlPregameGameRepairsTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php
npx vitest run resources/js/components/TierTwoFactFindings.test.js resources/js/pages/Admin/SatModels/Index.test.js
```
