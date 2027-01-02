# PROP-003 / D2 implementation review

Human approved implementation and push, including relevant local tests and a
production build. Completion remains subject to human review. No production
writes, migrations, imports, worker operations or Gner8 edits were performed.

## Files changed or created

- `app/Jobs/QueueNhlPlayerPregameTrendsJob.php`
- `app/Services/NhlPlayerPregameTrends.php`
- `app/Services/NhlPregameStoryFacts.php` (new)
- `app/Services/NhlPregameContextBuilder.php`
- `app/Services/NhlPregameDependencies.php`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `docs/architecture/stats/NhlPregameStoryFacts.yaml` (new)
- `docs/architecture/stats/NhlPlayerPregameTrends.yaml`
- `docs/architecture/stats/NhlPregameDependencies.yaml`
- `docs/architecture/stats/NhlResearchFacts.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/planning/diq-props.md`
- This review record and the test files listed in the count report below.

## Minimum coverage matrix

Coverage here means executed passing scope-specific cases unless a limitation
is explicitly stated. The broader SAT HQ test failures below are retained,
not hidden by the targeted passing run.

| Category | Status | Evidence |
| --- | --- | --- |
| A · Validation | COVERED | Existing registry bounded-input, malformed-cursor, subject, generation, withdrawal and cohort tests; admin repair invalid-game and unavailable-storage tests |
| B · Normalization/defaulting | COVERED | Quarter boundaries and team-game windows, actual appearances, missing versus zero, percentage units, goalie pooling/nondecision, equality and unknown streak interruption |
| C · Persistence | COVERED | Independent versions, combined two-slot cap, fenced generations/recovery, retained payloads, supporting-context retry and stable registry corrections/partial omissions |
| D · API contract | COVERED | Background build → stored production → scoped HTTP read; projected availability; stable fact IDs/revisions; current/changes and all existing history contracts |
| E · Read contract | COVERED | Missing scope returns unassessed without scheduling; saved-context lineage, source ownership, read-only proof and source-check freshness; global producer isolation |
| F · Queue contract | COVERED | Ordinary admission queues both versions; two combined optional slots; no prediction/core-context job; targeted repair and recovery tests |
| G · Frontend | COVERED | Separate story progress, actual observed worker identity, inspector disclosures, numeric zero/sample, calendar unknowns, return withdrawal, GSAx unavailability and duplicate repair guard |

## Requirements checklist

1. SATISFIED · Original usage/shots/deployment storage and producer retained;
   existing SOG history, saved prediction/page context and fact registry tests run.
2. SATISFIED · Independent G/A/PTS/PPP/hits/blocks comparisons share canonical
   extraction and quarter membership; rolling SOG reads exact saved context.
3. SATISFIED · Above-baseline/multi-point/scorer runs include evidence, actual
   samples and lower bounds; unknown/equal/scoreless cases are explicit.
4. SATISFIED · Goalies use pooled SV% and GAA, wins/appearances, and separately
   conditional GSAx with canonical current-score precedence/sample-mode rules.
5. SATISFIED · Team PP/PK/pressure, combined matchup evaluations, captured role
   changes/removal, exact-slot displacement, trade and supported return evidence.
6. SATISFIED · Verified calendar metadata or explicit null/reason. Unsupported
   venue connections and absent debut evidence are not inferred.
7. SATISFIED · Existing background admission/recovery and independent progress;
   per-game optional repair; no prediction dependency or historical rebuild.
8. SATISFIED · API/architecture/enums/planner updated, scoped tests/build executed
   and bounded production reads recorded. Live new-producer population and
   consumer acceptance remain operational follow-up, not asserted by local tests.

## Endpoint × verb authorization/scope matrix

No new endpoint or authorization rule was introduced.

| Endpoint/verb | Guest | Missing permission / revoked | Authorized / ownership |
| --- | --- | --- | --- |
| GET `/api/nhl-research-facts`, `producer=pregame_stories` | `denies guest access to both story feeds` | `denies unscoped partners on both story feeds`; `denies revoked partners on both story feeds` | `builds publishes and serves saved production through the partner API`; global sports data has no community owner |
| GET `/api/nhl-research-facts/changes`, same producer | Same parametrized guest case | Same parametrized scope/revocation cases | Existing `allows scoped partners to read global facts without community ownership` and ordered transition/cursor cases in `NhlResearchFactsApiTest` apply to this unchanged route/registry |
| GET `/admin/nhl-sat-models/pregame/inspect?metric=trends` | `denies guests access to optional trend and story inspection` | `denies ordinary members access to optional trend and story inspection` | `lets administrators inspect optional trends without consulting model context`; `returns saved story coverage in the administrator trend inspection without scheduling work` |
| POST `/admin/nhl-sat-models/pregame/trends/repair` | `denies guests access to the optional trend repair action` | `denies ordinary members access to the optional trend repair action` | `queues only an optional game job for administrator trend repair`; game/storage validation cases |

Existing invalid-token and cross-game/producer cursor rejection tests are in
`NhlResearchFactsApiTest`. No tenant-scoped sports data or new HTTP write API
exists in this stage.

## Frontend component contract

- SATISFIED · Local disclosure state, `aria-expanded`/`aria-controls`, inert
  collapsed content, explicit caret/reduced-motion transitions.
- SATISFIED · Independent story completion and matching observed workers;
  allocated/leased work alone does not imply execution.
- SATISFIED · Zero values stay numeric; unknown biography/model evidence remains
  explicit; source issues navigate to the relevant existing Tier 1/2 manager.
- SATISFIED · Inspector reads do not post or predict; running optional work
  disables duplicate repair. No new global state or page-loading side effects.
- SATISFIED · Deterministic local mocks and controlled clocks; no provider calls.
- Browser visual review was not performed; responsive behavior retains the
  existing compact card, table overflow and inspector shell.

## Per-file test count report

Counts are literal `it(...)` declarations, including nested describe blocks;
parameterized execution produces more test cases. Every changed file exceeds 20.

| Changed test file | Declarations |
| --- | ---: |
| `tests/Feature/NhlPregameStoryFactsTest.php` | 58 |
| `tests/Feature/NhlPlayerPregameTrendsTest.php` | 45 |
| `tests/Feature/NhlPlayerTrendFindingsTest.php` | 34 |
| `tests/Feature/NhlResearchFactsApiTest.php` | 48 |
| `tests/Feature/NhlPropHistoryApiTest.php` | 72 |
| `tests/Feature/NhlPregameDependenciesTest.php` | 53 |
| `tests/Feature/NhlPublicGamePageTest.php` | 173 |
| `tests/Feature/NhlSatWorkspaceTest.php` | 204 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 100 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 286 |

Existing fixtures were corrected to include the required API token prefix,
serialize a nonempty invalid cursor, proxy the real database manager rather
than construct one without its application, and isolate selected public-page
insight behavior from unrelated stronger candidates/current-lineup mocks.
No prediction or insight-selection production rules changed to satisfy tests.

## Checks actually run

PHP suites use an isolated SQLite in-memory database, array cache/session and
fake queues/network. Prefix for the commands below:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=null \
php -d memory_limit=1024M vendor/bin/pest
```

**Executed result: 582 passing PHP cases (2,238 assertions), plus nine passing admin cases.**
The two targeted frontend commands passed 108 and 19 cases respectively.
The production build passed (1,355 modules); no generated assets are committed.

Passing suite command arguments:

```text
tests/Feature/NhlPregameStoryFactsTest.php
tests/Feature/NhlPlayerPregameTrendsTest.php
tests/Feature/NhlPlayerTrendFindingsTest.php
tests/Feature/NhlResearchFactsApiTest.php
tests/Feature/NhlPropHistoryApiTest.php
tests/Feature/NhlPregameShotVolumeTest.php
tests/Feature/NhlPregameDependenciesTest.php
tests/Feature/NhlPublicGamePageTest.php
--do-not-cache-result --compact --log-junit=/tmp/diq-props-d2-php.xml
```

Separate admin regression command arguments:

```text
tests/Feature/NhlSatWorkspaceTest.php
--filter='optional.*(trend|repair)|administrator trend repair|saved story coverage'
--do-not-cache-result --compact
```

Frontend/build commands:

```sh
npm test -- --run resources/js/components/TierThreePregameHygiene.test.js
npm test -- --run resources/js/pages/Admin/SatModels/Index.test.js -t 'optional|trend|story|production values|calendar evidence|lineup return|goalie scoring'
npm run build -- --outDir /tmp/diq-props-d2-production-build
```

The output directory avoids modifying the already-dirty ignored production
assets. Vite reports an outdated Browserslist dataset; no dependencies changed.
The new PHP service/suite were formatted and checked with the existing Pint
PSR-12 preset. `git diff --check` also ran.

### Broader SAT HQ suite limitation

The full two-file frontend run had **376 passing / 26 failing** cases, all 26
outside this stage's optional-trend/story behavior. An unchanged-HEAD run of
`Index.vue`, its test and the hygiene component had **255 passing / 32 failing**
cases. Failure-name comparison found **zero new failures**; six stale optional
trend inspector fixtures now pass. The remaining failures concern prior repair
labels/controls, allocation/automation fixtures, desktop tier state and unrelated
source-detail behavior. They were not suppressed or repaired through unrelated
production UI changes. One existing exposed-method error also occurs in that
broader repair test. Full SAT HQ suite health is not certified by this stage.

### Production read-only observations

At 2027-01-02 04:17 UTC (Jan 1 local), explicit read-only transactions with a
five-second statement timeout observed:

- Optional trend storage exists. Recent `player_trends_v1` rows: 1,160 complete,
  106 partial; no story-version records yet.
- Registry scopes: 3 complete and 20 partial `player_trends` scopes.
- Two recent saved examples for game 2026020668 contain 30 comparisons and the
  expected Q2 50/50 reference through team GP21, with three historical seasons.

These are bounded observations, not a completeness audit. A follow-up SELECT
initially used `status` rather than the documented `assessment_status`; it failed
inside the read-only transaction and was corrected. No source, cache, job or
prediction record was changed. The new producer has not been populated or
verified through a live partner HTTP request; that requires deployment and
ordinary background preparation or a separately authorized operational action.
