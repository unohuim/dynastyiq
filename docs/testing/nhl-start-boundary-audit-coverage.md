# Start-boundary participant audit

Files changed:

- `app/Services/NhlTierTwoFactAudit.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- This report.

Production read-only evidence for Event 153 in game 2022020120 identifies
Nate Schmidt (8477220), WPG #88, at a hit at 340 elapsed seconds. His raw
shift starts at 340 and the linked defense unit starts at 340. NHL HTML PBP
also lists #88 on the ice. The linker accepts ordinary-event starting shifts,
but the audit used a strict interior interval, producing an unnecessary
unconfirmed finding. The audit now uses start-inclusive/end-exclusive ordinary
event participation. Goals and penalties retain their pre-stoppage rule.

## Minimum coverage matrix

Coverage is authored, not executed.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Request validation | Unchanged | Existing dataset/season validation and auth coverage retained |
| B: Boundary behavior | COVERED | Starting shot and hit participants pass; goal/faceoff endpoint rules retained; ending-only ordinary participants remain unchecked |
| C: Persistence | COVERED | Checker action persists monitor processed count; missing starting-player link still fails |
| D/E: Saved HTTP read | COVERED | `publishes confirmed starting participants through the checker action and saved HTTP findings`: authorized PUT → checker work → DB assertion → saved GET complete/pass/empty unchecked |
| F: Publication | COVERED | Existing health checker publishes through its existing workflow; no queue routing changes |
| G: Frontend | N/A | No frontend changes |
| On-ice values | COVERED | Matching player and unit summaries pass at a shot's starting boundary |
| Invalid period/conflicting evidence | COVERED | Existing `flags cross-period unit links even when their elapsed-time intervals contain the event`, `keeps event links with an unknown period unconfirmed`, and strength/exposure discrepancy cases retained |

## Requirements checklist

1. Align ordinary-event participant checks with the linker's starting boundary: SATISFIED.
2. Preserve pre-goal/pre-penalty and faceoff endpoint rules: SATISFIED.
3. Ending-only ordinary participants remain unconfirmed: SATISFIED.
4. Missing starting-player links remain failures: SATISFIED.
5. Both units and on-ice audits share the corrected rule: SATISFIED.
6. Saved findings reflect the checker result through the authorized action pathway: SATISFIED.
7. Source rows, summaries, prediction formulas and repair controls remain unchanged: SATISFIED.

## Endpoint × verb authorization/scope

Routes and permissions are unchanged. Existing tests cover the boundary publication:

| Endpoint | Guest | Ordinary member | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts` | `blocks guest fact reads` | `blocks non-admin fact reads` | `publishes confirmed starting participants through the checker action and saved HTTP findings` |
| PUT `/admin/nhl-game-imports/facts/monitor` | `blocks guest monitor writes` | `blocks non-admin monitor writes` | Same action-to-read regression |

Organization ownership is N/A for global NHL facts. Existing inventory scope
tests (`rejects a season outside the shared inventory` and focused-game inventory
validation) remain unchanged. The boundary fixtures use a single inventory game.

Frontend component checklist: N/A.

## Per-file test count

`tests/Feature/NhlTierTwoFactHealthTest.php`: 130 `it(...)` declarations,
including ten new regressions. Fixed clock, fake jobs and blocked external
network; no new global test state.

Actually run: `git diff --check` and declaration count inspection. Tests, lint,
CI, migrations and production repairs were not run. No migration required.

Human-run checks:

```sh
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlGameValidationTest.php
```

After deployment, rerun the existing game Repair to publish fresh checks.
This change does not remove independent arena or other game findings.
