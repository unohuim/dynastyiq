# NHL event and unit-shift period matching

Changed files:

- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `tests/Feature/NhlGameValidationTest.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- This coverage report.

The read-only production investigation found Event 33 in game `2022020120`
at the first-period end, 1,200 elapsed seconds, linked to first- and second-period
shifts for Jonathan Quick and the Morrissey/Pionk defense unit. HTML-assisted
selection compared the inclusive clock interval and player roster without
restricting the candidate period. A repeated roster made both periods match.

## Minimum coverage matrix

Coverage below is authored, not executed.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Request validation | N/A | No new endpoint, request fields or permission changes |
| B: Boundary normalization | COVERED | Period end, goal at period end, period start, first faceoff, second/third boundary and regulation/OT boundary |
| C: Persistence | COVERED | Exact linked-shift IDs, stale cross-period replacement and repeated-connect idempotence |
| D/E: Checker action → DB → HTTP read | COVERED | `publishes the explicit cross-period finding through checker progress and the saved HTTP inspector`: Play/check action, persisted monitor progress, saved finding GET |
| F: Existing checker publication | COVERED | Existing health-service action publishes the period finding through its normal saved-results pathway |
| G: Frontend | N/A | No UI code changes |
| Missing/incorrect period | COVERED | Both unit/on-ice datasets reject known different periods; missing periods remain unconfirmed |
| HTML boundary fallback | COVERED | Missing HTML retains correct-period links; terminal HTML listing next-period players cannot replace the ending-period links |

## Requirements checklist

1. All event-to-shift selection paths require matching periods: SATISFIED.
2. Final locked publication revalidates known same-game/same-period identities: SATISFIED.
3. HTML/TOI corrections retain the recorded event period: SATISFIED.
4. Unit and on-ice audits explicitly describe cross-period links: SATISFIED.
5. Unknown periods cannot certify a link: SATISFIED.
6. Existing within-period boundary and goalie rules stay in place: SATISFIED.
7. Reconnecting replaces stale links without multiplying them: SATISFIED.
8. No schema, queue, prediction-formula or production-data changes: SATISFIED.

## Authorization and scope

No new HTTP endpoints, verbs or authorization changes. Existing global NHL facts
remain game-scoped. The action-to-read regression uses the existing super-admin
Tier Two monitor PUT and findings GET. Existing guest/member deny cases in
`NhlTierTwoFactHealthTest.php` remain unchanged. Organization ownership does not
apply to global NHL facts. The linker asserts exact same-game shift identities.

Frontend component checklist: N/A.

## Per-file test counts

| Test file | `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlGameValidationTest.php` | 152 |
| `tests/Feature/NhlTierTwoFactHealthTest.php` | 120 |

Both files exceed the twenty-test gate. Added nine linker regressions and three
audit/publication regressions. Providers are mocked, clocks are fixed by the
existing suites, and no global test helpers are introduced.

Actually performed: read-only code/data inspection and `git diff --check`.
Tests, builds, CI, imports, queue/scheduler commands, migrations and production
writes were not run. No migration is required.

Human-run checks:

```bash
php artisan test tests/Feature/NhlGameValidationTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Unit/NhlEventExposureClockTest.php
```
