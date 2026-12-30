# Pregame shot volume review

Status: the later authorized local validation passed all 41 shot-volume tests
and the production build. The broader model/workspace suites retain existing
baseline failures, documented in `prepared-prediction-inputs-review.md`.
No production operations or deployment migrations were run. This work is included
in the approved durable prediction-input change set. The shot metrics themselves use
the existing generic metric tables; the accompanying durable store has a
separate required migration documented in its planning and review files.

## Files changed

- `app/Services/NhlPregameContextBuilder.php`
- `app/Services/NhlPregameContextOrchestrator.php`
- `app/Services/NhlPregameHygiene.php`
- `app/Services/NhlPregameLeagueResults.php`
- `app/Services/ScheduledProcessManager.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `app/Http/Controllers/Admin/NhlSatWorkspaceController.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `tests/Feature/NhlPregameShotVolumeTest.php`
- `tests/Feature/NhlModelPregameBuildTest.php`
- `docs/architecture/stats/NhlPregameContextEvidence.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/architecture/application/ScheduledProcessManager.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/planning/diq-props.md`
- `docs/testing/pregame-shot-volume-review.md`

## Minimum coverage matrix

“Covered” below means assertions authored or retained, not executed or passing.

| Category | Contract | Coverage |
| --- | --- | --- |
| A | Optional focused metric is allowlisted; existing authorization retained | COVERED: new guest, ordinary-user and invalid-filter tests |
| B | L3/L5/L10/L20 actual appearance denominators, zeros and strict chronology | COVERED in new shot-volume suite |
| C | Canonical builder writes JSON, normalized count/rate/sample and cutoff | COVERED: `stores rolling shot metrics in the existing normalized table`, `preserves the cutoff and matching L3 JSON representation` |
| D | No partner response or probability changes | N/A; no API code changed |
| E | Store action → canonical builder → normalized DB rows → filtered HTTP read | COVERED: `exposes canonically built rates through the focused authenticated inspector` |
| F | Daily admission, date scope, disabled control and current-day snapshot upgrades | COVERED in new suite; existing scheduled-overlap assertions retained in model-build suite |
| G | Tier 3 family and quality; inspector filter request and default | COVERED: new family/quality tests and two Vue inspector tests; Tier 3 renderer unchanged |

## Requirements checklist

1. SATISFIED in source: one canonical rolling pregame calculation, no second Props calculator.
2. SATISFIED in source: L3 plus SOG/GP retained beside existing counts and actual samples.
3. SATISFIED in source: strictly prior regular-season appearances; zero-shot games count; no-history rate is null.
4. SATISFIED in source: ALL unfiltered summaries remain separate from strength-specific and retained-bucket evaluation metrics.
5. SATISFIED in source: Tier 3 discovers new dimensions from builder shape, verifies rate arithmetic and treats supported missing rows as repair candidates. Unknown upstream evidence cannot confirm a metric.
6. SATISFIED in source: daily schedule freezes today's Toronto date and uses the existing anticipated/actual participant rules. Historical admin maintenance retains its existing scope.
7. SATISFIED in source: required SOG rows participate in incremental admission and reusable-participant filtering; completed participant context is preserved.
8. SATISFIED in source: comparison reference fingerprints include the additive definition version; no context/model/prediction version reset or historical rebuild is launched.
9. SATISFIED: no new migrations, Gner8 edits, production writes or operational commands.
10. UNSATISFIED: execution verification. Human must run the relevant suites; no passing results are claimed.
11. SATISFIED in authored coverage: direct rate-specific action → DB → HTTP read regression. An optional metric filter runs before the existing 200-row limit; the original unfiltered sample stays bounded and can remain truncated.

## Endpoint × verb authorization/scope checklist

No route, permission, tenant scope or partner payload changes are introduced.
The existing inspector accepts one additive optional metric filter. Shared NHL
facts remain protected by existing super-admin routes. New tests in
`tests/Feature/NhlPregameShotVolumeTest.php` and retained workspace tests cover:

| Endpoint | Guest | Authenticated non-admin | Authorized super-admin | Organization scope |
| --- | --- | --- | --- | --- |
| GET `/admin/nhl-sat-models/pregame/inspect` | `blocks guests from focused metric inspection` | `blocks ordinary users from focused metric inspection` | `exposes canonically built rates through the focused authenticated inspector`; `rejects unrecognized metric filters rather than changing the query scope` | N/A: global super-admin NHL facts |
| POST `/admin/nhl-sat-models/{run}/context/update` | `denies dashboard actions to guests` | `denies dashboard actions to non super admins` | `exposes canonically built rates through the focused authenticated inspector` drives the existing action | N/A: global super-admin NHL facts |

Existing matrix assertions and new focused tests were not run.

## Frontend component checklist

- COVERED in authored Vue tests: optional SOG metric selection changes the read
  parameters; selecting all metrics preserves the previous request contract.
- Existing request busy/error handling, DOM rendering and reduced-motion rules
  are reused. No new animation, polling or global state is added.
- Existing TierThreePregameHygiene renderer consumes family cells and window
  choices from the prepared backend payload, including the new `l3` cells.
- Existing Play/Pause, allocations, blocker navigation and repair controls remain
  the maintenance entry points. Missing fields are repaired through those controls.

## Per-file test counts

| File | Literal `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlPregameShotVolumeTest.php` | 41 |
| `tests/Feature/NhlModelPregameBuildTest.php` | 107 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 253 |

The existing healthy-context fixture now supplies all required rolling shot
dimensions. The new suite freezes time, fakes queues, blocks external HTTP and
uses local isolated database fixtures. Later execution results are recorded in
`prepared-prediction-inputs-review.md`.

## Checks actually performed

- Read-only code and migration inspection.
- `git diff --check` (passed).
- Literal test-declaration counts shown above.

Suggested human command, not executed:

```sh
php artisan test tests/Feature/NhlPregameShotVolumeTest.php tests/Feature/NhlModelPregameBuildTest.php tests/Feature/NhlPregameStrengthMetricsTest.php tests/Unit/NhlPregameHygieneTest.php tests/Feature/NhlPregameParticipantRepairTest.php tests/Feature/NhlPregameComparisonPagesTest.php tests/Feature/NhlSatWorkspaceTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
```

D2 detector publication, research registry activation, partner serving of rolling
facts and actual historical population remain subsequent work. Existing
requested-line SOG game logs keep their separate serving responsibility.
