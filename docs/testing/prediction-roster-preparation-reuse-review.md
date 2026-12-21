# Prediction preparation reuse after roster changes

## Files changed

- `app/Services/NhlCustomGameForecast.php`
- `app/Services/NhlCustomGamePredictionInputs.php`
- `tests/Feature/NhlCustomGamePredictionTest.php`
- `docs/architecture/stats/NhlCustomGamePrediction.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/testing/prediction-roster-preparation-reuse-review.md`

## Minimum coverage matrix

Coverage below means authored regression coverage, not executed or passing tests.

| Requirement | Coverage | Test name in `NhlCustomGamePredictionTest.php` |
| --- | --- | --- |
| Read only added players | COVERED | reads only newly selected players and retains unchanged personal histories |
| Preserve fit and team/league totals | COVERED | does not refit defense or double count team and league evidence for an addition |
| Preserve existing saved pregame data | COVERED | preserves saved contexts and does not build pregame again for unchanged players |
| Same calculation after addition | COVERED | matches a fresh preparation for a roster with an added player |
| Same calculation after replacement | COVERED | matches a fresh preparation when an existing player is replaced |
| Return to a previously prepared player | COVERED | retains prepared players when a lineup returns to an earlier roster |
| Goalie change without skater replay | COVERED | recalculates a goalie-only change without reading skater history |
| Ordering changes without history reads | COVERED | reuses history when only skater ordering changes |
| Player without appearances | COVERED | supports an added player without appearances using the established league fallback |
| Resume added-player cursor | COVERED | resumes an added-player page without repeating completed history |
| Expired defensive reference recovery | COVERED | recovers expired opponent references without changing retained player or fitted evidence |
| Disallow reuse before history finishes | COVERED | rejects target refresh before historical preparation has finished |
| Retain completed checkpoints | COVERED | retains completed historical checkpoints after publishing ready inputs |
| Target invalidation retains history | COVERED | returns roster-only invalidation to target preparation without erasing fitted history |
| Private roster variant reuse | COVERED | adopts retained history for another private roster variant of the same game |
| Ready-input expiry | COVERED | rebuilds only the target input when ready inputs expire before retained history |
| Genuine result correction | COVERED | invalidates retained history for a genuine historical result correction |
| Model configuration change | COVERED | invalidates retained history when the fitted model configuration changes |

## Requirements checklist

1. SATISFIED in implementation: target-only identity changes refresh targets rather than discard completed historical preparation.
2. SATISFIED in implementation: existing personal histories and saved contexts remain; added-player counts cannot merge into global aggregates again.
3. SATISFIED in implementation: unchanged Train collection, defense fitting and historical team/league accumulation remain reusable.
4. SATISFIED in implementation: genuine source corrections and model/configuration changes retain conservative invalidation.
5. SATISFIED in implementation: chronological cutoffs, source identities, existing roster validation and scoring equations remain enforced.
6. SATISFIED in documentation: the retention invariant is recorded in canonical architecture and summarized in the inventory; internal phase values are documented in ENUMS.
7. SATISFIED in scope: no database schema, production data, dependency, public payload or prediction coefficient changes.

## Endpoint × verb authorization/scope checklist

Not applicable: this change adds no endpoint, changes no permission or request validation, and does not alter partner response fields. Existing participant resolution remains the validation boundary. Regression cases exercise preparation and cached publication, rather than claim new HTTP authorization coverage.

## Frontend component contract checklist

Not applicable: no frontend components change. Existing preparation progress can expose the documented added-player phases.

## Per-file test count

| File | `it(...)` declarations | Added |
| --- | ---: | ---: |
| `tests/Feature/NhlCustomGamePredictionTest.php` | 183 | 18 |

The existing suite freezes time, prevents stray HTTP, fakes queued dispatch and uses an isolated array cache. Added-player numerical comparisons use deterministic historical fixtures and the real accumulator, fit, input and prediction methods. Fixture source-reader overrides deliberately avoid database-specific raw clock SQL; these comparisons do not certify PostgreSQL query execution or production runtime.

## Checks actually run

- `php -l app/Services/NhlCustomGameForecast.php`: passed.
- `php -l app/Services/NhlCustomGamePredictionInputs.php`: passed.
- `php -l tests/Feature/NhlCustomGamePredictionTest.php`: passed.
- `git diff --check`: passed.
- Tests, CI, imports, migrations, queue commands and production operations: not run.

Human-run regression command:

```sh
php artisan test tests/Feature/NhlCustomGamePredictionTest.php
```

## Operational limits

No migration is required. Retention uses the existing expiring cache lifetime; it is not permanent storage. Work created before separated historical fingerprints existed cannot be certified retroactively and retains conservative invalidation. A cold or expired historical cache still needs initial preparation. This change prevents roster-driven repetition of matching work; no new runtime guarantee or prediction-accuracy improvement has been measured.
