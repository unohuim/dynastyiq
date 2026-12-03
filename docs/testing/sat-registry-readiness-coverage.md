# SAT registry: explicit season readiness

## Files changed

- `app/Services/NhlSatModelPresentation.php`: return the Season Games link without calling readiness.
- `resources/views/admin/nhl-sat-models/_model-row.blade.php`: same contract for legacy row responses.
- `tests/Feature/NhlSatWorkspaceTest.php`: forbid readiness throughout registry tests; add initial-load and partial-refresh coverage.
- `tests/Feature/NhlSeasonGameEvaluationTest.php`: update the legacy-menu assertion for draft and complete models.
- `docs/architecture/admin/NhlSatWorkspace.yaml`, `docs/architecture/stats/NhlSeasonGameEvaluations.yaml`, and `docs/UI_DESIGN.md`: document the approved admission boundary.

## Minimum coverage matrix

| Category | Authored coverage |
| --- | --- |
| A: request validation | Existing authorization matrices retained; validation unchanged |
| B: normalization/defaults | No new normalization; menu navigation is enabled for draft and complete models |
| C: persistence | No production persistence changes; existing run-admission DB assertions retained |
| D: payload | Initial registry asserts accessible links, enabled flags and null unverified reasons |
| E: HTTP reads | Initial and partial model GETs forbid readiness; explicitly opened season page retains readiness |
| F: async work | Both registry regression cases assert no jobs dispatched |
| G: UI contract | Legacy row exposes an anchor for both model states; Vue consumes the unchanged action schema |

## Requirements checklist

1. Registry load does not invoke readiness: covered by `opens the model registry with accessible season links without checking season readiness`.
2. Quiet model refresh does not invoke readiness: covered by `refreshes model rows without inspecting historical season readiness`.
3. Legacy row responses do not invoke readiness: covered by `keeps legacy season links accessible without automatically checking readiness` (draft and complete).
4. Explicit season workflow and admission remain protected: existing `admits a run freezes its definition and reads it through the new page`, `blocks a draft model with an actionable reason`, and `blocks a model without an explicit Test season` retained.
5. No hidden job dispatch from registry reads: assertions in requirements 1 and 2.

## Endpoint × verb authorization/scope

| Endpoint | Guest | Ordinary member | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/nhl-sat-models` (initial/partial) | `blocks guests from every workspace endpoint` | `blocks ordinary members from every workspace endpoint` | Requirements 1 and 2 above |
| GET `/admin/nhl-sat-models/{model}/season-games` (unchanged) | `denies guests all season evaluation endpoints` | `denies non-admins all season evaluation endpoints` | `admits a run freezes its definition and reads it through the new page` |
| POST `/admin/nhl-sat-models/{model}/season-games/runs` (unchanged) | `denies guests all season evaluation endpoints` | `denies non-admins all season evaluation endpoints` | Same admission → DB → HTTP-read test |

Shared super-admin model administration has no new tenant or ownership surface.
Other existing season endpoints and their authorization matrices are unchanged.

Frontend checklist: no JavaScript, Vue state or transitions changed; the existing
menu action shape, route, authorization, and explicit season-page UI remain intact.
Legacy rendering changes only the eligibility gate around an existing link.

## Per-file test counts and execution

- `tests/Feature/NhlSatWorkspaceTest.php`: 149 explicit `it(...)` cases.
- `tests/Feature/NhlSeasonGameEvaluationTest.php`: 55 explicit `it(...)` cases.

Tests are deterministic with the existing fixed clock, mocked transport, fake bus,
and isolated cache. Tests, builds and CI were not run under repository policy.
Coverage above describes authored assertions, not successful executions.

Human check: `php artisan test --filter='NhlSatWorkspaceTest|NhlSeasonGameEvaluationTest'`.
No migration, operational job or production data change is required.
