# Public Pregame payload-size repair

Human review pending. Scope: shared public data filtering and truthful saved-view
failure handling. Prediction equations, stored engine evidence, partner API data,
source/Pregame builders and historical insight generation are unchanged.

## Confirmed production cause

Read-only production inspection on January 2, 2027 found EDM–DET game 2026020655
had prepared/published trend and milestone records but no public page archive.
The existing default-queue preparation job repeatedly failed with
`Public pregame snapshot exceeds its bounded display size.` Both regular and
presentation-only preparation reached the same 512-KiB guard.

Revision 5011's selected lineup/projection data measured **1,103,733 compact JSON
bytes**, mostly nested strength bucket trees. Applying the implemented curator
locally to that same read-only input produced **35,007 bytes**, retaining all
18 projected skaters per side and exact identity/name/SAT/SOG/goal values. The
source revision was only read; no operational retry or production write occurred.

This size measurement covers that selected lineup portion, not an assertion that
a new full production snapshot has already been captured. A separate production
observation showed the revision's historical insight context was absent; this fix
does not manufacture it.

## Files

- `app/Services/NhlPublicGamePresentation.php` — shared public projection,
  assignment, sample, finding and played-partner allowlists.
- `app/Services/NhlPublicGamePage.php` — apply filtering to cache writes/reads,
  deferred sections, archive capture/read and compatibility reads; retain size
  guard, section byte diagnostics, prior valid archive and source-bound errors.
- `resources/js/pages/Games/GamePlayerContext.vue`, `Show.vue`, `game-panels.js`
  — allowlist safe preparation metadata and show error/time/Retry with prior data.
- `tests/Feature/NhlPublicGamePresentationTest.php` and
  `resources/js/pages/Games/GamePlayerContext.test.js` — regression coverage.
- Public-page architecture, enums, UI design, API usage, inventory and living
  props plan document authority and contract boundaries.

## Minimum coverage matrix

| Category | Requirement | Status / test evidence |
| --- | --- | --- |
| A | Retain existing route/auth/validation | COVERED: original public-page/context and research API suites; no new route/permission/input |
| B | Preserve visible numeric values, nulls and strengths | COVERED: projection-column, provenance, EV/PP/PK and zero/null tests |
| C | Worker action → DB snapshot → HTTP | COVERED: `curates a realistic megabyte prediction through worker persistence and public HTTP without changing engine records` |
| D | Shared public field contract, no private evidence | COVERED: cached, deferred, archive and compatibility tests; samples, partner names, source links, descriptions retained |
| E | Truthful error, retained/frozen reads | COVERED: size failure HTTP, retained previous view, successful clearing, source isolation and frozen response tests |
| F | Existing presentation-only retry | COVERED: `requests only the existing presentation retry when a failed saved view is read`; no engine/provider dispatch introduced |
| G | Error/retry/retained-content UI | COVERED: six added frontend cases plus existing context suite; local Chromium viewport review |

## Requirements checklist

1. Define fields actually consumed by LineupTeam and Opportunity displays —
   SATISFIED. Identity, assignments, source links, provenance, projected rates/
   totals/TOI, compact EV/PP/PK totals, baseline/samples, saved descriptions and
   named played-partner/group shared time are retained.
2. One public-data filter across all applicable boundaries — SATISFIED.
   New and old cache data, deferred lineups/Factors, newly saved and existing
   archives, and saved-record compatibility pass through the same curator.
3. Existing engine records remain intact — SATISFIED; the regression compares
   the stored prediction payload before/after worker capture.
4. Keep the overall size limit, measure sections and do not drop useful panels —
   SATISFIED. Each section is measured after filtering; an over-limit replacement
   fails explicitly with server-only diagnostics instead of truncating sections.
5. Preserve previous valid content on failure and clear error after success —
   SATISFIED. One latest failure cache record per game is source-fingerprinted;
   obsolete sources are ignored. Safe code/message/time only reach the browser.
   An optional-context failure may retain other sections, but cannot clear its
   failed-context signal merely because those other sections saved.
6. Preserve live/final snapshots and actual score authority — SATISFIED.
   Output filtering does not rewrite an existing archive or attach current
   operational errors to a frozen view.
7. Keep missing historical Matchup insights separate — SATISFIED; no current
   context is substituted into the older forecast.
8. Production verification — the original failure and actual input reduction
   were verified read-only. Full new snapshot capture remains dependent on
   deployment and the existing refresh/normal preparation action; no manual
   production job was run under code-change approval.

## Endpoint × verb × authorization/scope

| Surface | Scope | Evidence |
| --- | --- | --- |
| GET game details, lineups/Factors | Guest allowed | Megabyte worker→HTTP test and truthful size-failure HTTP test |
| Same public GET | Ordinary member allowed | `serves filtered lineups to ordinary authenticated visitors` |
| Saved historical details | Same game/revision; guest allowed | Compatibility, old archive, cache-expiry and existing pinned revision tests |
| Partner prediction/research GETs | Existing token/scope rules unchanged | Existing prediction-page API and research fact suites executed |
| Mutation / tenant scope | Not applicable | No route, permission, tenant mutation or partner write added |

## Frontend checklist

- COVERED: safe specific failure replaces the contradictory never-prepared text.
- COVERED: Retry emits the existing saved-view action without new calculation.
- COVERED: previous trend values remain visible during replacement failure.
- COVERED: successful response removes the error; frozen views hide Retry.
- COVERED: preparation fields only enter Factors, never odds or game identity.
- COVERED: local Chromium 350/420/1440px fixture, error + previous trends visible,
  no document overflow or page errors. Existing layout/disclosures retained.

## Per-file test declarations

| Changed test file | Literal `it(...)` |
| --- | ---: |
| `tests/Feature/NhlPublicGamePresentationTest.php` | 26 |
| `resources/js/pages/Games/GamePlayerContext.test.js` | 42 |

Both exceed twenty. New PHP tests use Pest, strict types, fixed clocks, prevented
HTTP, faked dispatch and no global helpers. Frontend tests use controlled local
state with deterministic dates and no external requests.

## Checks actually run

- Nine scoped PHP suites: **578 passed / 2,055 assertions**. Public presentation,
  page/context, career/season milestones, original trends/stories, dashboard
  comparisons and research API; SQLite in memory and array cache.
- Two Vue suites: **71 passed** (42 public context, 29 milestone inspector).
- Production build passed to `/tmp/diq-pregame-payload-fix-build`.
- Shared curator applied locally to selected real production revision 5011 data:
  **1,103,733 → 35,007 bytes**, 18 projected players per side, tested visible
  projection fields unchanged. No source or job executed in production.
- Canonical YAML parsing, scoped formatting and diff whitespace checks.
- Local Chromium error/retained-content viewport checks at 350, 420, 1440px.

No migration, dependency update, provider request, historical rebuild, operational
queue action or manual deployment. No full CI/full frontend claim; previously
documented unrelated game-page UI failures remain outside scope.
