# Optional player Pregame trends review

Authored implementation for human review. No production execution or population
is asserted. PROP-003 remains the shared feature identifier.

## Scope and acknowledgment

Authoritative repository context, architecture, UI/motion and testing rules were
read before authoring. The test-authoring acknowledgment gate was supplied in
chat. Test changes use deterministic frozen dates, fake dispatch/network and
isolated fixtures; executable suites have not been run. This implementation task
also includes the separately approved application, migration, UI and docs work.

## Requirements and coverage

| Requirement | Coverage |
| --- | --- |
| Independent model-free storage | Dedicated migration/service; no model or prepared-build FK |
| Prediction independence, including rolling deployment | Engine-input suite asserts identical finished inputs/fingerprint for queued/running/partial/failed trends, absent table and unchanged mandatory shape/version |
| Daily upcoming participants without historical rebuild | Existing daily coordinator sends separate after-commit optional admission; canonical participant resolver; bounded two-slot dispatch |
| Team-GP baseline boundaries | Service suite covers GP21/22/42/43/63/64, equal second-quarter blend and missing required component |
| Strictly prior and bounded history | Target/future and older-career exclusion, prior-three-season selection, actual team after trade, injury appearance denominator |
| Canonical individual counts and strength exposure | SAT/SOG rates, missing summaries/facts, zero opportunity, pooled rates and team clock guards |
| Played deployment | Native line/pair/special-team groups and partner changes; adjusted strength ratings explicitly deferred |
| Evidence integrity | Saved source proof/freshness and canonical revision identity; unconfirmed families not published |
| Retained progress and retries | Idempotent admission, roster addition, completed-row retention, generation fencing, lease expiry, recovery limit and queue evidence protection |
| Partner serving | Existing fact registry producer, three stable families, idempotent replay, partial assessment and no unconfirmed publication |
| Admin inspection and targeted repair | Existing authorized inspector and new optional-only POST; no mandatory context admission |
| UI clarity | Separate collapsed optional area, counts, unavailable storage, worker uncertainty, inspect/repair actions; mandatory percentages unchanged |

## Authorization and endpoint matrix

| Endpoint / actor | Expected | Test |
| --- | --- | --- |
| Optional repair POST / guest | Existing auth denial | denies guests access to the optional trend repair action |
| Optional repair POST / ordinary member | Existing admin denial | denies ordinary members access to the optional trend repair action |
| Optional repair POST / admin, invalid game | 422 | validates the optional trend repair game identity |
| Optional repair POST / admin, valid game | 202; optional coordinator only | queues only an optional game job for administrator trend repair |
| Optional repair POST / admin, missing table | 409 | rejects optional repair before its storage is installed |
| Existing inspect GET / admin, trends metric | Saved optional rows; no core input consultation | lets administrators inspect optional trends without consulting model context |
| Existing inspect GET / guest or member | Unchanged existing admin route guards | Existing workspace endpoint authorization suite |
| Existing research-facts GET / API token | Unchanged nhl-stats:read permission | Existing NhlResearchFactsApiTest suite; publisher regression coverage in new trend suite |

No tenant ownership abstraction is introduced: NHL context is global. The
existing admin boundary controls repair; API permissions control partner reads.

## Frontend component checklist

- [x] Independent collapsed disclosure with ARIA state and existing motion rules.
- [x] Optional counts do not replace mandatory health percentages.
- [x] No observed worker is inferred from allocation or a saved lease alone.
- [x] Inspector reuses the current drawer and labels retained previous payloads.
- [x] Source issues link to the existing game/dataset inspection path.
- [x] Repair uses the existing mutation/toast flow and only the selected game.
- [x] Missing storage and registry publication are separate visible conditions.
- [x] No global JS state or network-dependent test fixtures.

## Per-file test declaration counts

Counts are literal `it(...)` declarations; parameterized cases can expand them.

| File | Before | After | Added |
| --- | ---: | ---: | ---: |
| tests/Feature/NhlPlayerPregameTrendsTest.php | 0 | 45 | 45 |
| tests/Feature/NhlPregameEngineInputsTest.php | 39 | 42 | 3 |
| tests/Feature/NhlSatWorkspaceTest.php | 195 | 201 | 6 |
| resources/js/pages/Admin/SatModels/Index.test.js | 264 | 271 | 7 |

61 declarations added. Each touched suite exceeds the repository's minimum20.
These counts establish authored coverage, not passing execution.

## Checks actually run

- PHP syntax checks passed for all14 touched/new PHP files.
- Node syntax checks passed for both changed Vue script blocks and the JS test file.
- `git diff --check` passed.
- No Pest, Vitest, production build, migration, import, queue, scheduler or bot
  execution was performed. No production data or configuration was changed.
- SQL execution, complete Vue compilation and runtime performance remain
  unverified until the human runs the following checks.

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlPlayerPregameTrendsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlResearchFactsApiTest.php tests/Feature/NhlPregameWorkerActivityTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

## Deployment prerequisite

**Migration required:**
`2027_01_01_000002_create_nhl_player_game_pregame_trends.php`.
The human must run this before using the optional feature:

```sh
php artisan migrate --path=database/migrations/2027_01_01_000002_create_nhl_player_game_pregame_trends.php
```

For partner fact publication, the existing registry migration must also already
be applied; if it is not:

```sh
php artisan migrate --path=database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php
```

After deployment and migration, the existing scheduled upcoming-game preparation
admits optional work. No historical Pregame rerun or mandatory input-version
change is required. Historical targeted repairs are deliberate. The two-slot
optional admission limit does not add Horizon processes or use urgent capacity.
Calculation exceptions fail visibly and require targeted repair; abandoned
deliveries have bounded generation recovery. Ready/delayed queue evidence and
unavailable Redis observations do not count as abandoned work.

A newly traded player without appearances for the current team's recent window
has an unavailable recent comparison. Missing baseline history and zero strength
exposure return null values with sample/reason, not manufactured rates. A complete
optional assessment can therefore contain legitimate unavailable comparisons.
