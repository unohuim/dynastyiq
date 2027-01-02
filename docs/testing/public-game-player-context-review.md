# Public game Factors, Trending and Milestones review

Human review pending. Scope: the existing public game page and its saved
presentation preparation. No new migration, engine equation, partner field,
worker allocation, provider request, historical rebuild or production operation.

## Files

- `app/Services/NhlPublicGamePage.php` — revision-saved production fields,
  presentation reads, cold saved-lineup capture and independent capture fence.
- `app/Services/NhlPublicGamePlayerContext.php` — background-only projection
  under the existing Public Game Page architecture; no new domain abstraction.
- `app/Services/NhlPlayerPregameTrends.php`, `NhlPregameStoryFacts.php`,
  `NhlPlayerPregameMilestones.php` — committed optional publication refresh hooks.
- `resources/js/pages/Games/Show.vue`, `PlayerFactorDetails.vue`,
  `GamePlayerContext.vue`, `game-panels.js` — existing Factors layout,
  disclosures, local window controls, balanced summary, milestones and allowlist.
- `tests/Feature/NhlPublicGamePlayerContextTest.php`,
  `tests/Feature/NhlPublicGamePageTest.php`,
  `resources/js/pages/Games/GamePlayerContext.test.js`,
  `resources/js/pages/games.test.js` — regression coverage.
- Canonical UI architecture, UI design, enums, API usage, architecture inventory
  and living DIQ props planner document the resulting boundaries.

## Saved-data contract

| Display | Saved source | Window and availability |
| --- | --- | --- |
| Factors G/GP, A/GP, PTS/GP, SOG/GP | Existing matching personal all-strength context totals / GP captured by `capturePlayerAnalysis` | Personal Last 10 appearances; same lineage/cutoff as existing contributor analysis. Missing fields stay null. |
| Factors PP time | Existing saved personal PP seconds / PP GP | Personal Last 10, actual PP sample retained. |
| Factors advanced comparisons | Existing frozen contributor comparisons and optional Opportunity component | Existing Train comparisons retain their policy and samples; optional quarter baseline stays separately labelled. |
| Trending opportunity | Registered `player_trends` usage comparisons | Last 5/10/20 **team** games, actual player appearances/exposure. |
| Trending shooting | Registered individual EV SOG/60 and EV SAT/60 | Same team-game windows; never label individual SAT as on-ice SATF. |
| Trending production | Registered `pregame_stories` g/a/pts/ppp/h/b per-appearance comparisons | Same team-game windows and approved quarter baseline. |
| Trending goalies | Registered SV%, GAA, conditional GSAx, wins, saves, SA, GA comparisons | Same saved windows/samples; GSAx requires its separately confirmed model evidence. |
| Milestones | Registered `player_milestones` bundles | Only prepared, approaching, positive-distance, current-statistic-confirmed targets. Existing detector owns proximity rules. |

Appearance-based canonical rolling SOG windows are not relabelled as team-game
windows or recalculated here. Unsupported comparisons are omitted. Old forecast
revisions cannot acquire missing production fields from current context; new
revisions capture those fields. The partner `player_pregame` mapper and contributor
selection are unchanged. New page context has independent timestamps and may be
newer than its displayed forecast.

## Minimum coverage matrix

| Category | Requirement | Status / evidence |
| --- | --- | --- |
| A | Unknown game and invalid section preserve 404/422 | COVERED: `returns a missing game response without preparing any context`; `rejects invalid detail sections through the retained public validation` |
| B | Units, null/zero and window definitions | COVERED: helper normalizer/zero/window tests, frozen production zero test and Vue time/percentage-point tests |
| C | Registry action → saved public snapshot | COVERED: `publishes facts then captures and serves their numeric values through the public HTTP panel` asserts registry generation, captures via existing worker owner and reads HTTP |
| D | Same game/team/player/cohort/cutoff, no private details | COVERED: wrong team, future/start cutoff, queued replacement, mismatched cutoff, private-field and withdrawal tests |
| E | Public saved reads and post-start preservation | COVERED: guest/member reads, live/final/cache-expiry, missing archive, cold read, prepared read and source-query boundary tests |
| F | Optional producer refresh and capture races | COVERED: direct story/milestone publication refreshes, independent presentation fence, no post-start dispatch, cold capture without prediction and existing public-job regressions |
| G | Component state and parent integration | COVERED: window changes, disclosure state, availability, milestone target selection, parent production rendering and full-lineup context independent of forecast contributors |

## Requirements checklist

1. SAT is no longer the sole prominent player statistic — SATISFIED in new
   revision captures; older absent fields remain explicitly unavailable.
2. Trending uses the validated whole lineup, including goalies — SATISFIED.
3. Comparisons retain units, baseline and actual samples — SATISFIED.
4. Summary is bounded/balanced without comparing incompatible raw units —
   SATISFIED. Metric priority is fixed, then within-metric absolute delta,
   sample and identity; one observation per player/category. Expanded groups
   show remaining selected observations. It does not invent significance.
5. Milestones distinguish approaching targets, no targets and missing evidence —
   SATISFIED. Current unknown statistics do not suppress another valid target.
6. Public reads/window clicks do not calculate Pregame or run predictions —
   SATISFIED. Missing presentation may coalesce the existing presentation-only
   job; its explicit refresh is hidden on frozen views.
7. Optional publication cannot invalidate shared expected-rate preparation —
   SATISFIED through a separate player-context version checked at archive commit.
8. Live/final retain saved context without reconstructing current history —
   SATISFIED. Cold background capture can read validated saved lineups without
   generating a roster or requiring a forecast/player-page cache.
9. Existing forecast contributor selection, insight rules, routes and API remain
   intact — SATISFIED by existing public-page/API regression suite.
10. Existing mobile/desktop layout remains compact — SATISFIED in local Chromium
    fixtures at 350, 420 and 1440px; no document overflow or page errors.

## Endpoint × verb × authorization/scope

| Surface | Access | Test |
| --- | --- | --- |
| GET `/games/{id}/details?section=factors` | Guest allowed | `publishes facts then captures and serves their numeric values through the public HTTP panel` |
| Same GET | Ordinary authenticated visitor allowed | `serves the same public context to an ordinary signed-in visitor` |
| Same GET, historical | Guest allowed; archive frozen | `retains prepared context unchanged through the live stage`; `retains prepared context unchanged through the final stage and cache expiry` |
| Same GET, wrong identity | Missing game rejected; other-team facts excluded | `returns a missing game response without preparing any context`; `rejects facts for the wrong team` |
| Mutation / tenant scopes | Not applicable | No new browser mutation, permission, tenant or partner endpoint. Existing lineup mutation authorization is untouched. |

## Frontend checklist

- COVERED: Factors compact production values and collapsed advanced comparisons.
- COVERED: full-lineup Trending separate from featured prediction contributors.
- COVERED: actual GP, time formatting, percentage points and null relative change.
- COVERED: local Last 5/10/20 controls; deterministic category and evidence state.
- COVERED: evidence disclosure ARIA controls, inert closed content, reduced motion.
- COVERED: matching versus passing targets, stored-season scope and conditional
  empty/unavailable milestone messages.
- COVERED: context corrections reset disclosures; frozen views omit refresh action.
- COVERED: browser allowlist cannot replace forecast, identity or live overview.
- COVERED: local Chromium complete Factors fixture at 350/420/1440px, including
  an opened evidence disclosure; no external services or production writes.

## Per-file test counts

| Changed test file | Literal `it(...)` count |
| --- | ---: |
| `tests/Feature/NhlPublicGamePlayerContextTest.php` | 41 |
| `tests/Feature/NhlPublicGamePageTest.php` | 176 |
| `resources/js/pages/Games/GamePlayerContext.test.js` | 32 |
| `resources/js/pages/games.test.js` | 191 |

Dataset expansions increase executed counts. All changed test files exceed 20.
The existing page test fixture now stubs only Inertia Head, which otherwise
requires a full Inertia application provider in the installed release. The
existing Factors fixture supplies the baseline label returned by its real source.

## Checks actually run

- Six scoped PHP files: public player context/page, original player trends,
  story facts, milestones and dashboard saved trend cards: **450 passed,
  1,708 assertions** using SQLite in memory, array cache, fixed clocks,
  prevented HTTP and faked dispatch.
- New Vue component suite: **32 passed** in the combined frontend run.
- Combined new component + existing game-page suite: **226 passed, 11 failed**.
  The 11 failures are pre-existing sync-control/live-game expectations.
  A temporary copy of the prior committed Show component reproduced all 11;
  it also reproduced a twelfth old Factors fixture failure fixed by supplying
  the real baseline-label field. Temporary baseline fixture files were removed.
- Targeted Factors/comparison/window/milestone frontend run: **47 passed,
  190 skipped** before the final three PHP-only additions. No new feature
  failures remain; the full broader game suite is not claimed green.
- Production Vite build passed, output under `/tmp/diq-public-game-context-build`.
- Scoped PHP formatter, YAML parsing and `git diff --check` used for the changed
  files. Unrelated existing formatting outside edited behavior was retained.
- Local Chromium viewport checks: 350, 420, 1440px; no overflow or page errors.

No CI script, migration, import, scheduler, production cache write, worker
operation or manual deployment was run. No production population/visual
verification is claimed. Review of the human-facing design remains open.
