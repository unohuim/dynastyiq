# PROP-004 / D3 · Season milestones review

Human approved implementation and push after the revised plan. Completion
acceptance remains with the human. DynastyIQ only; no Gner8 changes. No new
migration, historical Pregame rebuild, production write, deployment or worker
operation was performed.

## Files changed or created

- `app/Services/NhlPlayerPregameMilestones.php` (new)
- `app/Services/NhlPlayerPregameTrends.php`
- `app/Services/NhlDashboardTrendCards.php`
- `app/Jobs/QueueNhlPlayerPregameTrendsJob.php`
- `app/Http/Controllers/Admin/NhlSatWorkspaceController.php`
- `resources/js/components/PlayerMilestones.vue` (new)
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- The seven test files listed in the count report below.
- `docs/architecture/stats/NhlPlayerPregameMilestones.yaml` (new)
- `docs/architecture/stats/NhlPlayerPregameTrends.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/planning/diq-props.md`
- This review record.

## Minimum coverage matrix

| Category | Status | Executed evidence |
| --- | --- | --- |
| A · Validation | COVERED | Version validation, regular-season eligibility, subject/source ownership, missing participant checks, stale receipts, null decisions, zero-time conflicts and bounded public evidence |
| B · Normalization | COVERED | Round thresholds, exact/multiple crossings, current versus prior/best references, trades, playoffs excluded, shootout-credit outcome aliases, recorded goalie decisions/shutouts, legitimate zeros and rookie nonparticipation |
| C · Persistence | COVERED | Admission → fenced build → durable milestone payload → registry publication; unchanged generation/idempotent revisions; source corrections invalidate only the independent version; old serialized jobs remain supported |
| D · API | COVERED | Build and assert saved rows, then partner HTTP read of totals/targets/distances/status/position; pending freshness, correction with stable fact identity, malformed partial preservation and size-limit unavailability |
| E · Read contract | COVERED | Saved API reads cannot invoke calculator/support reads or dispatch jobs; admin inspector reads saved optional rows; source scans exclude shifts, buckets, attempts and mandatory prediction inputs |
| F · Queue | COVERED | Ordinary daily optional admission includes all three versions, combined two-job cap, selected-version retry, distinct all/selected uniqueness and preservation of existing trend/story generations |
| G · Frontend | COVERED | Compact disclosures, unknown versus zero, comparison seasons, milestones/trigger game, previous failed/pending values, source navigation with player/stat/game, observed-worker matching and scoped parent repair POST |

## Requirements checklist

1. SATISFIED · Independent Pregame-owned service, version and producer reuse
   existing storage and optional workers. No model association or new mandatory
   readiness path. Latest cohort selection/claims/recovery remain shared.
2. SATISFIED · Per-statistic counting proof uses relevant canonical schedule,
   participant coverage, boxscore and summary evidence. Missing on-ice/shift/SAT
   facts cannot block milestones. An unrelated quality failure does not replace
   the relevant counting validation. Participant evidence must remain complete,
   known, fresh and consistent with saved row counts across the stored schedule.
3. SATISFIED · Source/cutoff-matching totals can be reused across upcoming games;
   relevant source changes invalidate the cached result and affected generation.
   No all-history Pregame or original trend recalculation is introduced.
4. SATISFIED · Current season round targets, explicit last-season and highest
   verified stored-season comparisons, regular-season/OT/decision semantics,
   actual historical teams and no career-best claim. Checked reference depth and
   truncation are explicit. Rookie/no prior appearance is not a zero benchmark.
5. SATISFIED · Nearby and latest-appearance crossed targets retain previous/current
   totals, semantic target identity and responsible game. Additional agreeing
   reference coverage does not manufacture a second target identity.
6. SATISFIED · Saved API bundles expose per-statistic confirmation, unavailable
   reasons, cutoff and replacement freshness alongside existing fact revisions.
   Unknown metrics cannot create milestone targets. Extreme public evidence
   limits are explicit rather than silently dropping targets or failing a page.
7. SATISFIED · Existing Pregame disclosure and inspector show independent counts,
   actual observed workers, source findings and milestone-only repair controls.
   Retained failed replacements are labelled previous, with retry still enabled.
8. SATISFIED · Canonical architecture, enums, UI guidance, API examples and shared
   PROP-004/D3 living planner updated. Frozen game-page archives, predictions and
   partner authentication/routes remain unchanged. No live notification or
   career/rank work was added.

## Endpoint × verb authorization/scope matrix

All data is shared NHL evidence, with no tenant owner or community membership.

| Endpoint / verb | Guest | Ordinary / unscoped / revoked | Authorized |
| --- | --- | --- | --- |
| GET `/api/nhl-research-facts?producer=player_milestones` | `denies guests access to the milestone API` | `denies unscoped API clients access to milestones`; `denies revoked API clients access to milestones` | `builds saves and serves a confirmed approaching season milestone through HTTP`; saved-read and correction cases |
| GET `/api/nhl-research-facts/changes`, same producer | `denies guests access to the milestone changes feed` | Existing shared current/changes token/scope/revocation cases in `NhlResearchFactsApiTest` apply unchanged | Existing scoped current/changes transition and cursor tests plus independent milestone publication/correction cases |
| GET `/admin/nhl-sat-models/pregame/inspect?metric=trends` | Existing `denies guests access to optional trend and story inspection` | `denies ordinary members access to saved milestone inspection` | `returns independently saved milestone progress through the administrator inspector` |
| POST `/admin/nhl-sat-models/pregame/trends/repair` with milestone version | `denies guests access to milestone preparation controls` | `denies ordinary users access to milestone preparation controls` | `allows administrators to queue only milestone repair through HTTP`; `rejects an unknown milestone preparation version` |

No new public write API, permission or notification transport is introduced.

## Frontend component checklist

- SATISFIED · Controlled, local accordion state with explicit aria controls,
  inert collapsed content and reduced-motion transitions.
- SATISFIED · Confirmed zero, missing benchmark, incomplete statistic and no
  qualifying targets are distinct DOM states.
- SATISFIED · Separate milestone progress and matched observed worker identity;
  row status/lease alone does not imply execution. Unknown telemetry is labelled.
- SATISFIED · Source events retain player, metric and source game and use the
  existing findings navigation. Version-scoped repair uses existing toasts.
- SATISFIED · The actual SAT HQ parent integration posts the selected milestone
  version, not a full optional/core rebuild.
- SATISFIED · Tests use fake clocks/network/queues where relevant. Component
  fixtures do not contact providers or introduce application global state.
- Local Chromium fixture review at 350px, 420px and 1440px passed: document width
  equals viewport width, expansion works, and the source event retains game
  2026020700/player 101. No browser page errors. The temporary local test server
  was stopped afterward. This is component fixture review, not production QA.

## Per-file test count report

Literal `it(...)` declarations; parameterized execution can produce more cases.
Every changed/created test file exceeds the required twenty declarations.

| File | Declarations |
| --- | ---: |
| `tests/Feature/NhlPlayerPregameMilestonesTest.php` | 57 |
| `tests/Feature/NhlPregameStoryFactsTest.php` | 58 |
| `tests/Feature/NhlPlayerPregameTrendsTest.php` | 45 |
| `tests/Feature/NhlDashboardTrendCardsTest.php` | 42 |
| `resources/js/components/PlayerMilestones.test.js` | 27 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 103 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 287 |

## Checks actually run

PHP prefix:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=null \
php -d memory_limit=1024M vendor/bin/pest
```

**681 cases / 2,447 assertions passed**:

```text
tests/Feature/NhlPlayerPregameMilestonesTest.php
tests/Feature/NhlPregameStoryFactsTest.php
tests/Feature/NhlPlayerPregameTrendsTest.php
tests/Feature/NhlDashboardTrendCardsTest.php
tests/Feature/NhlPlayerTrendFindingsTest.php
tests/Feature/NhlResearchFactsApiTest.php
tests/Feature/NhlPropHistoryApiTest.php
tests/Feature/NhlPregameShotVolumeTest.php
tests/Feature/NhlPregameDependenciesTest.php
tests/Feature/NhlPublicGamePageTest.php
--do-not-cache-result --compact
```

**Nine existing admin cases / 39 assertions passed**:

```text
tests/Feature/NhlSatWorkspaceTest.php
--filter='optional.*(trend|repair)|administrator trend repair|saved story coverage'
--do-not-cache-result --compact
```

**226 frontend cases passed**:

```sh
npm run test -- --run resources/js/components/PlayerMilestones.test.js resources/js/components/TierThreePregameHygiene.test.js resources/js/pages/dashboard.test.js
```

**One parent integration case passed; 294 unrelated expanded cases skipped**:

```sh
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js -t 'milestone inspector'
```

Production build passed:

```sh
npm run build -- --outDir /tmp/diq-milestones-production-build
```

Scoped PSR-12 Pint formatting, changed architecture YAML parsing and
`git diff --check` passed. Build artifacts were kept outside the application
build directory and are not committed. No full CI command was run. Previously
recorded broader SAT HQ/homepage baseline failures were not reclassified as
passing by these scoped runs; see the earlier D2 and homepage review records.

## Production read-only preflight

At **2027-01-02 06:01:25 UTC**, direct PostgreSQL SELECTs ran inside a read-only
transaction with an eight-second statement limit, rolled back afterward. No
Laravel scheduler, worker, cache mutation or job operation ran.

For game dates Jan 1–9, existing optional records included 1,341 complete and
141 partial original-trend records, with 324 queued; story records included 106
complete, 28 partial, 385 queued and one running. These are records across saved
cohorts, not a latest-cohort completeness percentage. Both producers had committed
partial game scopes (23 original-trend scopes and 13 story scopes), with recent
publications at approximately 06:00–06:01 UTC. This establishes that existing D2
preparation/publication is active; it does **not** establish full daily coverage.
Milestone production population and performance remain deployment/runtime
follow-up. No production milestone jobs were manually admitted or started.
