# Prepared-source coordination review

Scope: the approved December 30 pilot coordination correction. Scoring equations,
production model settings, source monitor enablement and partner payloads are unchanged.
This document reports authored coverage separately from executed verification.

## Files changed

- `app/Exceptions/NhlPreparedSourcePending.php`
- `app/Jobs/QueueNhlPreparedPredictionInputsJob.php`
- `app/Jobs/BuildNhlPreparedPredictionInputsJob.php`
- `app/Services/NhlCustomGamePredictionInputs.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlTierTwoFactHealth.php`
- `app/Services/NhlPreparedPredictionInputs.php`
- `app/Services/NhlPreparedPredictionStorage.php`
- `database/migrations/2026_12_30_000001_add_prepared_source_publication_state.php`
- `resources/js/components/PreparedPredictionInputs.vue`
- `resources/js/components/PreparedPredictionInputs.test.js`
- `tests/Feature/NhlPreparedPredictionInputsTest.php`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `docs/ENUMS.md`
- `docs/DB_SCHEMA.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`
- `docs/architecture/stats/NhlPregameDependencies.yaml`
- `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`
- `docs/planning/prepared-prediction-inputs.md`
- `docs/testing/prepared-source-coordination-review.md`

## Minimum coverage matrix

COVERED means a deterministic regression is authored, not that it was executed.

| Requirement | Authored coverage | Execution |
| --- | --- | --- |
| Repair notifications retain revision and valid checkpoints | `records a pending repair without invalidating a usable build`; `preserves source revision when rebuilt facts are unchanged` | Not run |
| Ignore regenerated IDs/timestamps; retain genuine changes | `ignores regenerated previous-play pointers in otherwise identical shot facts`; `ignores audit timestamps when deciding if source content changed`; `changes fitting identity when a shot changes strength` | Not run |
| Exposure identity follows canonical union semantics | `retains content identity when identical exposure is split into rebuilt shift rows` | Not run |
| Initial baseline does not invalidate admission | `does not replace an admission when its initial source baseline is materialized` | Not run |
| Verified changes supersede only affected cutoffs | `marks genuinely invalidated builds superseded instead of running`; `preserves completed populations before a corrected game`; existing Train/Test correction cases | Not run |
| Waiting source pages retain checkpoints and resume safely | `waits on a relevant pending source without reading historical data`; `retains checkpoint identities while waiting for source verification`; `resumes the same waiting build after an unchanged repair`; `keeps a waiting build asleep until every relevant source is verified` | Not run |
| Preserve immutable parts and independent fitting state | `keeps shared canonical game facts after source supersession`; `retains fitting identity when only final results are corrected`; `removes corrected accumulated history when retaining only a matching fitted defense` | Not run |
| Replacement preserves full-Test intent, including legacy requests | `preserves Test admission intent after a build is superseded`; `persists explicit Test preparation through later mode changes`; `restores legacy explicit Test requests during verified source wakeups` | Not run |
| Comparison admission honors requested Test priority and existing checkpoints | `prioritizes requested Test comparisons over unrelated unfinished Train dates`; `keeps ordinary chronological date admission without an explicit Test request`; existing repaired-reference priority case | Not run |
| No duplicate verified wakeups or production control changes | `does not admit another build for repeated identical verification`; `leaves production model controls untouched by pilot configuration` | Not run |
| Protected control writes and response diagnostics | `returns superseded diagnostics through the existing protected configuration response`; `identifies the replacement for an outdated build in its saved health response`; existing write-to-health-read case | Not run |
| Compact UI shows actual waiting cause and retained counts | Three new deterministic component cases listed below | Not run |

## Numbered requirements

1. SATISFIED in code/authored coverage: distinguish pending notification from verified semantic change.
2. SATISFIED in code/authored coverage: retain unchanged components/checkpoints and separate fitting identity from accumulated history.
3. SATISFIED in code/authored coverage: preserve original Test admission across replacement.
4. SATISFIED in code/authored coverage: prioritize ready Test comparisons without changing allocations or completed snapshots.
5. SATISFIED in code/authored coverage: source waits and superseded builds expose cause and existing replacement.
6. SATISFIED in authored scope: regression coverage and durable documentation updated.
7. UNSATISFIED execution gate: focused tests/build, PostgreSQL concurrency verification and real full-season parity have not been run for this correction.

## Endpoint × verb × authorization/scope

Existing interfaces and policies remain unchanged.

| Interface | Guest | Ordinary user | Authorized administrator | Scope |
| --- | --- | --- | --- | --- |
| PUT `/admin/nhl-sat-models/{model}/prepared-inputs` | `blocks guests from prepared input controls` | `blocks ordinary users from prepared input controls` | `persists admin controls and exposes them through the health read without starting work on GET`; new superseded response cases | `rejects a missing model without changing another model`; `rejects controls for another model family`; new production-control isolation case |
| GET `/admin/nhl-sat-models/pregame/health` | `blocks guests from the prepared health read` | `blocks ordinary users from the prepared health read` | Existing write-to-health-read case above | Shared global super-admin workspace; no tenant/member scope introduced |

Organization/member authorization is not applicable to these existing global
super-admin operations. Source verification cannot bypass source-monitor pause,
failed checks, active task leases, model boundaries or reader cutover gates.

## Frontend contract checklist

- COVERED: `names source verification rather than a missing reference during repair waits`.
- COVERED: `shows superseded builds as outdated even when historical status was running`.
- COVERED: `keeps the retained phase count and source game visible while verification waits`.
- Existing deterministic play/pause/mode, disclosure, errors, no-write-on-mount,
  unmount and observed-worker cases remain in the same component file.
- No new layout, global state, motion or external network behavior introduced.

## Per-file test count

| File | `it(...)` cases | Change |
| --- | ---: | ---: |
| `tests/Feature/NhlPreparedPredictionInputsTest.php` | 109 | +32 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 181 | +2 |
| `resources/js/components/PreparedPredictionInputs.test.js` | 38 | +3 |

All touched test files exceed twenty cases. No new test globals or network access.
The existing frozen clock and mocked queue/provider boundaries remain in force.

## Actual checks and remaining validation

Executed: PHP syntax checks for the eleven touched/new PHP files JavaScript syntax inspection, and scoped Git
whitespace checks. These checks do not establish runtime correctness.

Not executed: Pest, Vitest, production build, migrations, production pilot restart,
full-Test replay, true simultaneous PostgreSQL publication/preparation transactions,
or performance/storage measurement. The Tier 2 builder also marks preparation pending before writing derived facts; a failed builder leaves verification pending. No worker settings or production data changed
while implementing this correction. Production migration/deployment/restart needs
its own approval.

Suggested commands for separately authorized execution:

```sh
php artisan test tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php
npx vitest run resources/js/components/PreparedPredictionInputs.test.js
npm run build
```

**Migration required:**
`2026_12_30_000001_add_prepared_source_publication_state.php`.
During approved deployment run `php artisan migrate --force` before preparation.
Nullable metadata is not a historical backfill or a verification certificate.

INCOMPLETE validation: tests/build and PostgreSQL concurrency/full-season parity
remain to be executed before operational reader cutover. The existing reader is
retained throughout the pilot; no accuracy or speed improvement is claimed yet.
