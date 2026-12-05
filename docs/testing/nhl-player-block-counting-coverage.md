# NHL player block counting

Changed files:

- `app/Services/SumNHLPlayByPlay.php`
- `tests/Feature/NhlGameValidationTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- This coverage report.

The captured regression is NHL game `2022020120`, Event `602`, P3 at 14:57
elapsed / 05:03 remaining: Adam Lowry (`8476392`) blocks Sean Durzi's shot.
The provider identifies `blocked-shot` and `blockingPlayerId`, without `reason`.
The imported event must contribute one block to Lowry's summary. Rebuilding
the existing summary through Repair applies this rule; no new provider fetch
is necessary when the event is already stored.

## Minimum coverage matrix

Coverage means authored cases, not executed results.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Request validation | N/A | No endpoint or request validation changed |
| B: Provider normalization | COVERED | Captured reason-less Event 602; legacy explicit reason; wrong event type; teammate distinction |
| C: Persistence | COVERED | Correct blocker credit, shooter's unchanged SAT, withdrawn/SO exclusions, repeat upserts |
| D/E: Processing action → DB → HTTP read | COVERED | `counts Lowry event 602 without a reason and exposes no block mismatch in validation`: import snapshot, summarize, assert DB value, compare official totals, read saved validation via HTTP |
| F: Queues/events | N/A | No routing, dispatch or event changes |
| G: Frontend | N/A | No UI changes |

## Requirements checklist

1. Count a reason-less blocked-shot by its identified blocker: SATISFIED.
2. Preserve legacy blocked reasons and explicit teammate-block separation: SATISFIED.
3. Require a blocked-shot event rather than unrelated reason text: SATISFIED.
4. Exclude withdrawn and shootout events from normal block totals: SATISFIED.
5. Preserve the shooter's offensive blocked attempt and SAT: SATISFIED.
6. Correct existing summaries by upsert without inflating repeated counts: SATISFIED.
7. Retain independent official-boxscore validation: SATISFIED.
8. No schema, prediction formula, queue or production-data changes: SATISFIED.

## Authorization and scope

No endpoints, verbs, permissions or organization/owner scopes changed. NHL facts
remain game/player scoped. The regression's existing validation GET uses a
super-admin through `admin.nhl-validations.show`; existing validation-triage auth
coverage remains in the same suite. No new mutation endpoint is introduced.

Frontend checklist: N/A.

## Per-file test count

`tests/Feature/NhlGameValidationTest.php`: **143** `it(...)` declarations
(eight new regression cases; existing file already exceeds the twenty-test gate).

Actually performed: read-only provider/code review and `git diff --check`.
Tests, builds, CI, imports, queues, migrations and production operations were not
run. No migration is required.

Human-run check:

```bash
php artisan test tests/Feature/NhlGameValidationTest.php
```
