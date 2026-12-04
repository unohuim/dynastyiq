# Pregame finding navigation

## Files changed

Production:

- `app/Http/Controllers/Admin/NhlSourceHealthController.php`
- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Services/NhlPregameHygiene.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlTierOneHealth.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `app/Services/NhlTierTwoFactHealth.php`
- `resources/js/admin/pregame-findings.js`
- `resources/js/components/TierOneSourceAccordion.vue`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/components/TierTwoFactFindings.vue`
- `resources/js/pages/Admin/SourceHealth.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`

Tests are listed in the count report below. Durable documentation updates are in
`docs/UI_DESIGN.md`, `docs/ENUMS.md`, the existing hygiene and Tier One/Two health
architecture YAML files, and the derived architecture inventory. No migration,
dependencies, queues, prediction formulas or production data change.

## Minimum coverage matrix

| ID | Category | Authored coverage | Status |
| --- | --- | --- | --- |
| A | Request validation | Malformed game IDs, wrong season, same-season out-of-inventory games | COVERED |
| B | Defaults | No focus retains ordinary inspector; unknown owner offers dataset selection; absent finding remains unassessed | COVERED |
| C | Persistence | Play action persists existing control; blocked task reads matching saved diagnosis; no statistical writes on navigation | COVERED |
| D | Payload | Exact focused identity; original season denominators; structured prerequisites and canonical legacy prefix support | COVERED |
| E | HTTP read | Admin Play → control DB assertion → checker cache publication → focused HTTP GET | COVERED |
| F | Async | Inspection dispatches no work; existing import/repair confirmation stays separate; guarded late responses retained | COVERED |
| G | Frontend | Separate blocker/error selection, explicit finding navigation, focused game, destination expansion/highlight, raw-source step, return trail | COVERED |

## Requirements checklist

1. Replace value-check population with blockers: SATISFIED —
   `replaces the value check population with an actionable blocker count`.
2. Blockers remain visible when error percentage is zero: SATISFIED —
   `shows operational blockers even when the calculated value error percentage is zero`.
3. Counts open findings before cross-tier navigation: SATISFIED —
   `shows individual blockers only after their count is selected` and
   `opens error findings without navigating to another tier when its error percentage is pressed`.
4. Exact historical source-game ownership is preserved: SATISFIED —
   `preserves the exact historical source game from a dependency`.
5. Full cross-tier flow and original finding return: SATISFIED —
   `follows a blocker to its exact fact card and raw source while preserving the historical game trail`.
6. Unknown diagnoses do not select an arbitrary dataset: SATISFIED —
   `asks the operator to choose a dataset when the saved blocker has no diagnosis`.
7. Missing focused evidence does not substitute another game: SATISFIED —
   `returns an empty focused result rather than substituting a different game` and
   `does not substitute another source game when a focused finding has not been assessed`.
8. Source-root repair controls retain explicit confirmation: SATISFIED — existing
   source/fact component and feature repair-confirmation suites remain in place.
9. Scope changes do not retain an incorrect game filter: SATISFIED —
   `clears the focused game when the operator chooses another season`.
10. Read-only drill-down retains authorization and inventory boundaries:
    SATISFIED — the matrix below and focused GET cases cover these paths.

## Endpoint × verb authorization/scope matrix

| Endpoint / verb | Guest blocked | Ordinary member blocked | Super-admin allowed | Scope |
| --- | --- | --- | --- | --- |
| Sources GET with game_id | `does not allow guests to read focused source game findings` | `does not allow ordinary members to read focused source game findings` | `focuses saved source findings on the requested game without reducing the season summary` | `rejects a same season focused source game outside the shared workspace inventory` |
| Facts GET with game_id | `does not allow guests to read focused fact findings` | `does not allow ordinary members to read focused fact findings` | `retains a focused game after an authorized checker action without changing the season denominator` | `rejects same season focused fact games outside the shared inventory` |

Organization ownership is inapplicable to shared NHL facts. Existing lifecycle and
super-admin route middleware remain unchanged. No new write endpoint is added.

## Frontend component checklist

- Count click shows the matching saved list, not immediate navigation: COVERED.
- Error count and percentage share the inspection action: COVERED.
- Selecting a finding supplies its real dataset and game: COVERED.
- Destination cards expand and remain highlighted: COVERED.
- Tier Two prerequisite selection carries source/game to Tier One: COVERED.
- The finding trail returns to the original area without a mutation: COVERED.
- Unknown ownership and missing cache evidence remain explicit: COVERED.
- Existing quiet updates, mobile disclosure behavior, pause/repair controls and
  reduced-motion handling are retained.
- All authored tests use controlled data, mocked networking and fixed clocks
  where needed; no new global mutable application state is introduced.

## Per-file test count report

| File | `it(...)` declarations |
| --- | ---: |
| `resources/js/admin/pregame-findings.test.js` | 24 |
| `resources/js/components/TierOneSourceAccordion.test.js` | 57 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 48 |
| `resources/js/components/TierTwoFactFindings.test.js` | 71 |
| `resources/js/pages/Admin/SourceHealth.test.js` | 34 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 193 |
| `tests/Feature/NhlTierOneHealthTest.php` | 62 |
| `tests/Feature/NhlTierTwoFactHealthTest.php` | 102 |
| `tests/Feature/NhlPregameWorkstreamGoalsTest.php` | 117 |

These are authored cases, not execution results. Tests, CI, builds, imports,
queues, migrations and production operations were not run. `git diff --check`
is the permitted whitespace check. All changed test files exceed twenty cases.

Suggested human-run checks:

```bash
php artisan test tests/Feature/NhlTierOneHealthTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php
npx vitest run resources/js/admin/pregame-findings.test.js resources/js/components/TierOneSourceAccordion.test.js resources/js/components/TierThreePregameHygiene.test.js resources/js/components/TierTwoFactFindings.test.js resources/js/pages/Admin/SourceHealth.test.js resources/js/pages/Admin/SatModels/Index.test.js
```
