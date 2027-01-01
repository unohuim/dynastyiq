# Existing pregame records compatibility read

Authored for human review. MIN @ PIT 2026020654 had a saved successful pregame
prediction and completed optional trends, but no newly introduced combined public
page snapshot. Requiring that wrapper hid existing saved evidence. The reader now
prefers a matching wrapper and otherwise reads eligible existing pregame records.

## Files changed

- app/Services/NhlPublicGamePage.php
- resources/js/pages/Games/Show.vue
- resources/js/pages/Games/LineupTeam.vue
- resources/js/pages/Games/game-panels.js
- tests/Feature/NhlPublicGamePageTest.php
- resources/js/pages/games.test.js
- docs/architecture/ui/NhlPublicGamePage.yaml
- docs/architecture/stats/NhlPlayerPregameTrends.yaml
- docs/UI_DESIGN.md
- docs/ENUMS.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/integrations/DIQ-API-Usage-Doc.md
- docs/planning/diq-props.md
- docs/testing/existing-pregame-records-compatibility-review.md

## Minimum coverage matrix

COVERED means authored regression coverage, not executed success.

| Category | State | Evidence |
| --- | --- | --- |
| A · Selection | COVERED | Same-game successful canonical revision before start; exact explicit revision; postgame revision rejected |
| B · Compatibility | COVERED | Valid existing player analysis/trends without wrapper; original wrapper retains priority; missing fields stay unknown |
| C · Storage | COVERED | Compatibility GET performs no writes, creates no wrapper and dispatches no work |
| D · Public data | COVERED | Existing projected roster; source metadata; unknown historical injuries; canonical public values retained |
| E · HTTP | COVERED | Existing fixture inputs/publication plus trend persistence → live details GET; saved forecast identity and eligible comparison values checked |
| F · Operations | COVERED | No jobs or Pregame rebuilds on the compatibility path; past trend completion/correction timestamps enforced |
| G · Frontend | COVERED | Separate saved-record caption; no qualifying-difference claim for missing insights; historical injuries explicitly unavailable |

## Numbered requirements

1. SATISFIED in code: a missing combined snapshot does not hide eligible saved pregame data.
2. SATISFIED in code: a matching combined snapshot remains the first choice.
3. SATISFIED in code: canonical revision, game and deadline filters prevent cross-game/post-start substitutions.
4. SATISFIED in code: optional trends require pre-start cutoff, completion and last update with passing family evidence.
5. SATISFIED in code: current lineups, injuries and contexts are not used to fabricate historical sections.
6. SATISFIED in code: saved projections/analysis and stored Matchup fields are served independently; missing fields remain unavailable.
7. SATISFIED in code: no record writes, new migration, rebuild, provider call or prediction execution.
8. SATISFIED in code: source and unavailable messages distinguish legacy saved records from a page snapshot and empty results.
9. UNSATISFIED runtime validation: executable test suites, production build and deployed-code verification remain unrun.

## Endpoint × verb × auth/scope

No endpoint or authorization rule changes. NHL evidence remains global.

| Surface | Scope / result | Test |
| --- | --- | --- |
| GET /games/{id}/details?section=factors · guest | Same-game saved analysis/trends | shows saved player analysis and trends for a live game without a combined snapshot |
| Same GET with explicit invalid revision | Unavailable, no silent revision change | does not substitute another revision for an explicit invalid compatibility request |
| Same GET after newer postgame revision | Earlier eligible prediction retained | selects the saved pregame revision instead of a later postgame prediction |
| Same GET with real wrapper | Wrapper wins | keeps a real public snapshot ahead of the compatibility records |
| Same GET with missing prediction evidence | Unavailable | keeps genuinely absent saved prediction evidence unavailable |
| GET details?section=lineups · guest | Forecast roster, unknown injuries | reads only the saved forecast roster and marks historical injuries unknown |
| GET details?section=meetings · guest | Missing section distinguished from saved forecast | marks absent legacy section details unavailable while retaining the saved forecast |
| Existing ordinary-member access | Existing public boundary unchanged | Existing guest/member archived-section tests retained |
| Existing admin lineup/starter mutations | Existing permission gates unchanged | Existing controller authorization tests retained |

## Frontend checklist

- [x] Separate saved-record caption; no claim that a combined snapshot was captured.
- [x] Missing historical insight context does not claim no qualifying differences.
- [x] Missing historical injuries do not claim no current injuries.
- [x] Existing forecast summary, compact trends, tab controls and current live scoreboard remain unchanged.
- [x] No new state, network calls or loading behavior in the browser.

## Per-file test counts

Literal it(...) declarations, excluding existing it.each definitions consistently.

| File | Before | After | Added |
| --- | ---: | ---: | ---: |
| tests/Feature/NhlPublicGamePageTest.php |163|173|10|
| resources/js/pages/games.test.js |186|189|3|

13 new declarations. Both suites exceed 20. The previous test requiring a blank
response without the new wrapper now checks saved records without wrapper creation.

## Evidence and checks actually obtained

The read-only production audit for 2026020654 confirmed revision 5002, published
before its scheduled start, and eligible pre-start usage, shots and deployment
records for all nine displayed contributors. These were existing database reads,
not execution of the new reader, a rebuild or production writes.

PHP syntax checks passed for the service and PHP test suite. Node syntax checks
passed for both touched Vue scripts, the panel helper and JS suite. Diff whitespace
checks passed. No tests, build, migration, queue or deployment commands were run.

**INCOMPLETE: runtime validation remains outstanding.** Human-run checks:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlPublicGamePageTest.php
npx vitest run resources/js/pages/games.test.js
npm run build
```

No new migration is required. The compatibility path performs no retrospective
snapshot creation. Rows modified after puck drop remain unavailable rather than
being presented as their earlier versions. This does not change canonical source
facts, prediction scores, existing archived wrappers or API-client permissions.
