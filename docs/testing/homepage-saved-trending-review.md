# Homepage saved Trending · review record

Human approved implementation and push. This record reports executed checks;
completion acceptance remains with the human. No migration, production data/cache
write, deployment, queue operation or Gner8 edit is part of this change.

## Files changed or created

- `app/Services/NhlDashboardTrendCards.php` (new)
- `app/Jobs/RefreshNhlDashboardTrendsJob.php` (new)
- `app/Services/NhlDashboardPayload.php`
- `app/Services/NhlPlayerPregameTrends.php`
- `app/Services/NhlPregameStoryFacts.php`
- `app/Services/NhlResearchFacts.php`
- `resources/js/pages/Dashboard/Index.vue`
- `resources/js/pages/dashboard.test.js`
- `tests/Feature/NhlDashboardTrendCardsTest.php` (new)
- `tests/Feature/NhlDashboardTest.php`
- `docs/architecture/ui/NhlDashboard.yaml`
- `docs/architecture/stats/NhlResearchFacts.yaml`
- `docs/architecture/stats/NhlStatsCacheRefresh.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/planning/diq-props.md`
- This review record.

## Minimum coverage matrix

| Category | Status | Executed evidence |
| --- | --- | --- |
| A · Validation | COVERED | Unit/strength mismatch, missing samples/exposure, blended-reference missing component, impossible percentage, incorrect signed delta and textual false confirmation |
| B · Normalization | COVERED | Saved natural-unit values, percentage points versus relative change, zero baseline, negative GSAx, independent 5/10/20 team windows |
| C · Persistence/cache | COVERED | Registry publication → stored generation → worker projection → HTTP read; immutable fact identity/revision; withdrawn cohort member; committed page recovery; current boundaries rechecked before publication |
| D · Public contract | COVERED | Saved comparison catalog, candidate/order references, canonical player/sample/context, separate preparation state; existing props history/current/changes regressions |
| E · Read contract | COVERED | Zero SQL on published presentation read; no shot/shift/summary/model scans during projection; latest team result and current membership; nearest equal-cutoff target; no old-game resurrection |
| F · Queue | COVERED | Coalesced asynchronous redis/leaderboard job, stable scope, overlap lease, independent windows and cooldown; switching saved windows does not admit raw Tonight preparation |
| G · Frontend | COVERED | Direction, exact Top 10 order, persisted context, evidence drawer, withdrawals, zero baseline, independent polling, closing detail restores originating direction; retained Last Night/Tonight DOM checks |

## Requirements checklist

1. SATISFIED · Saved production, EV individual SOG/SAT rates, EV/PP usage and
   goalie form retain explicit units and actual samples. No replacement trend,
   source, xG or prediction calculation was added.
2. SATISFIED · Quarter baseline and actual historical season IDs remain attached;
   the drawer exposes recent/reference appearances and available exposure.
3. SATISFIED · All/Up/Down use natural-unit delta magnitude, then actual sample
   and NHL ID. Top 10 uses the same order. Positive GAA is not labelled improved.
4. SATISFIED · Current completed-team-game counts, matching team/cutoff/category
   and latest cohort confirmation govern eligibility. A preparation timestamp
   alone is insufficient. Withdrawals persist even after roster-cohort removal.
5. SATISFIED · Proven same-cutoff roles/PP changes, returns and streaks are
   attached explanations, retaining projected versus confirmed state.
6. SATISFIED · Portrait cards, scrolling, local/session tabs and independent
   loading/polling retained. Trending offers team-game windows, not arbitrary
   dates; obsolete raw-total Trending cookies are rejected, Tonight cookies kept.
7. SATISFIED · Existing background capacity projects saved facts one game at a
   time with committed page progress and atomic replacement. Public reads do
   not build Pregame, score models or predict. Last Night/Tonight selection and
   raw metric definitions remain unchanged.
8. SATISFIED · Canonical dashboard/registry/cache docs, enums, UI guidance and
   the DIQ living PROP-003/D2 planner updated. Partner endpoints/payloads and
   Gner8 repository are unchanged. Production population is not asserted here.

## Endpoint × verb authorization/scope checklist

No HTTP write route, permission, tenant data or partner API contract changes.

| Endpoint/verb | Guest | Ordinary authenticated | Organization / owner scope |
| --- | --- | --- | --- |
| GET `/` (`welcome`) | Allowed: `publishes comparisons through the registry then exposes the published cards through HTTP` | Allowed without admin permission: `serves the same saved comparisons to an ordinary authenticated visitor` | N/A: shared public NHL facts |
| GET `/dashboard` | Redirect: `retains authentication on the dashboard alias` | Existing `serves the shared dashboard at the authenticated dashboard URI` | N/A: no private community facts |
| Partner fact GETs | Existing guest-denial cases in `NhlResearchFactsApiTest` / story suite | Existing scoped, invalid, revoked and cross-game/producer cursor cases | Unchanged global sports evidence; no tenant owner |

## Frontend component checklist

- SATISFIED · Assertions cover local state changes and rendered numeric values.
- SATISFIED · Direction and originating stat/window survive session remount.
- SATISFIED · Temporary-tab close restores originating position/direction.
- SATISFIED · Accessible dialog title/description, close control, focus handling
  via existing Reka primitives; overlay/slide transitions honor reduced motion.
- SATISFIED · Corrections update open details; withdrawals close them.
- SATISFIED · Local preparation polling is independent and nonoverlapping; no
  new global state, app-wide loading gate or network call in component tests.
- SATISFIED · Local Chromium fixture checks at 350px, 420px and 1440px: document
  scroll width equals viewport width; drawer widths 350/420/448px; Top 10 returns
  ten cards; no browser page errors. Real provider images were not loaded.
  Screenshots inspected locally; this is a fixture review, not production QA.

## Per-file test count report

Literal `it(...)` declarations, not expanded parameterized cases:

| Changed test file | Declarations |
| --- | ---: |
| `tests/Feature/NhlDashboardTrendCardsTest.php` | 41 |
| `tests/Feature/NhlDashboardTest.php` | 58 |
| `resources/js/pages/dashboard.test.js` | 85 |

## Checks actually run

Prefix for PHP commands below:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= \
CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=null \
php -d memory_limit=1024M vendor/bin/pest
```

1. **623 passing cases, 2,340 assertions** across the new saved-Trending suite
   and these existing regressions:

   ```text
   tests/Feature/NhlDashboardTrendCardsTest.php
   tests/Feature/NhlPregameStoryFactsTest.php
   tests/Feature/NhlPlayerPregameTrendsTest.php
   tests/Feature/NhlPlayerTrendFindingsTest.php
   tests/Feature/NhlResearchFactsApiTest.php
   tests/Feature/NhlPropHistoryApiTest.php
   tests/Feature/NhlPregameShotVolumeTest.php
   tests/Feature/NhlPregameDependenciesTest.php
   tests/Feature/NhlPublicGamePageTest.php
   --do-not-cache-result --compact
   ```

2. **32 passing existing Top Players cases, 330 assertions**:

   ```text
   tests/Feature/NhlDashboardTest.php
   --filter='Top Players|Tonight|Trending|one card|on-ice xG|actual sample|ranked players|cold homepage|stale cards|source game|published cards|sparse'
   --do-not-cache-result --compact
   ```

   A combined new + selected existing run also passed (72 cases before adding
   the final textual-boolean regression; that additional case passed in #1).

3. `npm run test -- --run resources/js/pages/dashboard.test.js`: **88 passing
   cases** after the final close-direction and open-correction regressions.
4. `npm run build -- --outDir /tmp/diq-home-trends-production-build`: **passed**.
   No generated application assets staged or committed.
5. Scoped PSR-12 Pint formatting and `git diff --check`: passed.
6. Local Chromium/Vite fixture exercise described above: passed, isolated from
   app data and external providers. The temporary server was stopped afterward.

### Broader dashboard limitations

The full existing `NhlDashboardTest.php` run is **not green**: 61 pass, 29 fail.
Those remaining failures are in unchanged older performer/team/player-trend and
line-summary tests before the Top Players cases. The unchanged baseline
`NhlDashboardPayload.php` loaded with PHP `auto_prepend_file` against the original
test file reproduced 41 failures before the new-contract assertions and required
player-name/slate fixtures were corrected. The 29 remaining failures also occur
on that baseline: they are not suppressed or resolved by this PR. No production
selection or metric rules were changed to satisfy those cases.

Live population, production queue latency and consumer acceptance were not
verified. Missing confirmed comparisons retain an unavailable card until the
existing optional Pregame producers publish appropriate facts. No backfill or
new prediction dependency is required by this presentation change.
