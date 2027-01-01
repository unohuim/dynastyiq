# Targeted Pregame completion and publication

## Files changed

- `app/Services/NhlCustomGamePredictionInputs.php`
- `app/Services/NhlPregameContextBuilder.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `app/Services/NhlPregameEngineInputs.php`
- `tests/Feature/NhlGamePredictionAutomationTest.php`
- `tests/Feature/NhlPregameEngineInputsTest.php`
- `tests/Feature/NhlPregameParticipantRepairTest.php`
- `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`
- `docs/architecture/stats/NhlPregameContextEvidence.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/targeted-pregame-completion-review.md`

## Scope and acknowledgment

Retain the repository acknowledgment gate already satisfied in this working
conversation. Authoritative docs were read before test authoring. Test changes
remain scoped to deterministic Pest with strict types and PSR-12, fake queues,
fixed clocks, no external calls and no global state. Existing cohesive files
retain their full contents and exceed twenty literal tests. The tests-only rule
applies to test authoring; the separately approved production-code fix is listed
above. Frontend determinism and endpoint authorization/scope matrices remain
mandatory when those surfaces change; neither surface changes here.

## Minimum coverage matrix

These labels describe authored coverage, not a successful test execution.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Clear stale date and refresh flag from reused templates | COVERED | replaces stale freshness labels using the entire repaired roster while reusing unchanged parts |
| Preserve unchanged numeric player components | COVERED | Same publication test and invalidates a player addition when its own comparisons commit without replaying other players |
| Track added players' own comparison commits | COVERED | invalidates a player addition when its own comparisons commit without replaying other players |
| Share exact/fallback selection with numeric assembly | COVERED | reads exact committed freshness from every selected player and starter; keeps fallback freshness until a separately repaired player has committed comparisons |
| Keep missing starting goalie context unavailable | COVERED | does not certify exact context when the displayed starting goalie is missing |
| Block omitted requested completed participants before writes | COVERED | blocks a completed game whose summaries omit a requested participant before changing saved context |
| Preserve team membership when validating participants | COVERED | does not accept a requested completed participant summary belonging to the opposing team |
| Recover after missing summaries arrive | COVERED | builds a completed games missing participant once its matching summary is available |
| Republish earlier-date repairs after midnight | COVERED | republishes a requested context repair after midnight without admitting historical predictions |
| Do not publish before comparisons commit | COVERED | does not republish an earlier requested repair until its comparisons have committed |
| Keep outcome calculations in the prediction engine | COVERED | Existing final-input assembly and operational payload regressions in NhlPregameEngineInputsTest.php |

## Requirements checklist

1. SATISFIED in authored code: request participants must be represented by matching completed summaries before snapshot writes.
2. SATISFIED in authored code: final publication refreshes full-roster provenance using canonical context selection.
3. SATISFIED in authored code: separately repaired players retain their own comparison-commit identity.
4. SATISFIED in authored code: earlier-date completion admits input publication without historical prediction admission.
5. SATISFIED in authored code: unchanged player components and finished historical populations retain their existing reuse pathway.
6. SATISFIED: later approved execution passed all six relevant suites, including this change's regressions (754 tests, 2,623 assertions). See pregame-delivery-recovery-review.md.
7. Pending operational verification: the completion/freshness code was deployed; final three-game input publication is assessed alongside delivery recovery.

## Endpoint and frontend checklist

Endpoint × verb × authorization/scope: not applicable. No routes, permissions,
organization scope, authentication or partner payload fields change. Existing
HTTP authorization tests remain unchanged in the automation suite. Worker
publication is exercised through admission, stored components and their normal
reader. Frontend component checklist: not applicable; no frontend files change.

## Per-file test counts

| File | Literal `it(...)` tests |
| --- | ---: |
| `tests/Feature/NhlPregameEngineInputsTest.php` | 39 |
| `tests/Feature/NhlPregameParticipantRepairTest.php` | 33 |
| `tests/Feature/NhlGamePredictionAutomationTest.php` | 75 |

## Checks actually run

`git diff --check` passed for the scoped files. The initial handoff had no test
execution approval. Later approved execution passed all six relevant suites;
the detailed report is pregame-delivery-recovery-review.md. No full CI or
frontend build was run. No migration is required.

Original targeted command (now included in the executed six-suite regression):

```sh
php -d memory_limit=1024M vendor/bin/pest --compact tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlPregameParticipantRepairTest.php tests/Feature/NhlGamePredictionAutomationTest.php tests/Feature/NhlCustomGamePredictionTest.php
```

Production source refreshes and context publication are operational evidence,
not automated test results. They are tracked independently from this code review.

Pending: deployed final-input verification remains.
