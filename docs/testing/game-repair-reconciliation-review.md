# Game Repairs and later verification

## Files changed

- `app/Services/NhlGameVerificationSchedules.php`
- `app/Services/NhlPregameSourceRepairs.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlPregameGameRepairsTest.php`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/testing/game-repair-reconciliation-review.md`

## Minimum coverage matrix

Coverage describes authored assertions. Tests have not been run.

| Behavior | Coverage | Test |
| --- | --- | --- |
| Automatic request, persisted stop, later cached passes and read without work | COVERED | resolves a stopped automatic repair from later publications without rewriting its history |
| Full import, missing, failed and invalidated durable findings | COVERED | requires current evidence for every dataset after a failed full import check |
| Timestamp and source mutation boundaries | COVERED | keeps stale findings open until the failed dataset passes after the repair and latest change |
| A targeted correction after other checks retire | COVERED | accepts a later pass for the only failed check while verified siblings stay retired |
| Execution errors survive newer checks | COVERED | retains actionable findings when a selected repair job fails |
| Panel disappears on refresh | COVERED | shows fresh verification results without a page reload |
| Empty inventory | COVERED | hides the entire repair panel when there are no repair records |
| Mixed results | COVERED | counts only unresolved games and keeps later passes behind the history control |

## Requirements

1. SATISFIED — Require current passing evidence for all six sources and four facts.
2. SATISFIED — Keep the original request and stop in the database. Leave real failures visible.
3. SATISFIED — Exclude resolved games from open counts and hide the empty panel.
4. SATISFIED — Retain collapsed history and independent Tier 3 progress.
5. SATISFIED — Read published findings without triggering jobs or external requests.

## Endpoint authorization and scope

Only the GET presentation changes. Both POST routes drive the existing request and persistence paths in the tests. NHL game data is global. Organization and owner scope do not apply.

| Verb and endpoint | Guest blocked | Member blocked | Super-admin allowed |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts/game-repairs` | requires authentication to read game repairs | denies ordinary users access to the repair list | resolves a stopped automatic repair from later publications without rewriting its history |
| POST `/admin/nhl-game-imports/facts/auto-repair` | requires authentication for automatic repair | denies ordinary members automatic repair | resolves a stopped automatic repair from later publications without rewriting its history |
| POST `/admin/nhl-game-imports/facts/reimport` | requires authentication to reimport a game | denies ordinary users reimport admission | requires current evidence for every dataset after a failed full import check |

## Frontend component checklist

- COVERED — Assert open counts and panel visibility across refreshed, empty and mixed responses.
- COVERED — Assert the collapsed disclosure, expansion and retained history during quiet refreshes.
- COVERED — Preserve pending Tier 3 navigation and refresh errors. Use mocked HTTP and controlled component state.

## Per-file test counts

| File | Direct `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlPregameGameRepairsTest.php` | 63 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 273 |
