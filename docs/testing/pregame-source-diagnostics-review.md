# Pregame source diagnosis and repair review

Authored for human review. Tests, builds, migrations, imports and production
operations were not executed. No migration or dependency change is required.

## Files changed

- app/Http/Controllers/Admin/NhlSatWorkspaceController.php
- app/Services/ImportNHLPlayByPlay.php
- app/Services/SumNhlGameStrengthUnits.php
- app/Services/NhlPregameSourceRepairs.php
- app/Services/NhlPregameContextOrchestrator.php
- app/Services/NhlPregameWorkstreams.php
- app/Services/NhlSatPregameWorkspace.php
- resources/js/pages/Admin/SatModels/Index.vue
- resources/js/pages/Admin/SatModels/Index.test.js
- tests/Feature/NhlPregameWorkstreamGoalsTest.php
- tests/Feature/NhlStrengthOnIceStatsTest.php
- docs/ENUMS.md
- docs/ARCHITECTURE_INVENTORY.md
- docs/architecture/admin/NhlSatWorkspace.yaml
- docs/architecture/stats/NhlPregameWorkstreamGoals.yaml
- docs/architecture/imports/NhlGameDataImportServices.yaml
- docs/testing/pregame-source-diagnostics-review.md

## Minimum coverage matrix

COVERED means assertions authored, not executed or proven passing.

| Category | Evidence | Status |
| --- | --- | --- |
| A: validation and authorization | Guest/member denial, required run, unknown cause, mixed scope and active/stale rejection | COVERED |
| B: normalization | Skater-only strength, source diagnosis codes, conservative legacy reassessment | COVERED |
| C: persistence | Evidence saved at preparation, exact selected source IDs, verified source outcome, obsolete strength keys | COVERED |
| D: payload | Grouped causes, game/player evidence, verification and separate context state | COVERED |
| E: HTTP read | Repair request → stored evidence/options → authorized workspace read | COVERED |
| F: asynchronous work | Scoped Prepare dispatch, existing linked discovery, post-Full source verification | COVERED |
| G: frontend | Evidence, matching repair request, active-run explanation/Stop confirmation, error and quiet refresh | COVERED |

## Requirements checklist

1. SATISFIED in authored code: shot strength uses skater counts and agrees with
   existing unit classification, including empty-net situations. Existing penalty
   shot situation resolution remains ahead of this classification.
2. SATISFIED in authored code: goalie unit exposure is divided at actual team
   PP/PK interval boundaries. Linked events use the same intervals and total
   time is conserved. Obsolete selected-game strength keys are removed atomically.
3. SATISFIED in authored code: completed source readiness checks actual boxscore
   participants and positive goalie TOI for both teams. Very short appearances
   without shifts stay explicit; no fabricated interval or waived validation.
4. SATISFIED in authored code: persisted findings distinguish wrong manpower,
   missing goalie/player exposure, missing shifts, missing facts and participants.
   Unconfirmed timing discrepancies and older generic errors are described honestly.
5. SATISFIED in authored code: View issues groups source causes, exposes each
   affected game and bounded record samples, describes the canonical sequence and
   provides targeted actions. Full import is reused for selected source games;
   this change does not create a stage-specific importer or run production repairs.
6. SATISFIED in authored code: repaired sources are audited after Full completion;
   failed verification stays blocked, while source verification and subsequent
   context completion remain visibly distinct. Original findings are retained.
7. SATISFIED in authored code: repair actions bind to the exact latest pilot run,
   reject stale/active/mixed scopes and recheck predecessor identity inside shared
   admission. Older source-audit runs require explicit replacement confirmation.
8. SATISFIED: no schema change, dependency update, prediction algorithm change,
   production operation or test execution was performed.

## Endpoint × verb authorization and scope

| Endpoint / verb | Guest denied | Member denied | Authorized and scoped |
| --- | --- | --- | --- |
| POST /admin/nhl-sat-models/pregame/repair | requires authentication for a diagnosis repair | requires super admin permission for a diagnosis repair | queues only the selected diagnosed source games and exposes their new run; rejects a stale diagnostic repair after a newer run is created; rechecks the diagnostic predecessor under shared repair admission |
| GET /admin/nhl-sat-models | Existing blocks guests from every workspace endpoint | Existing blocks ordinary members from every workspace endpoint | persists an actionable source diagnosis through repair preparation and HTTP read; queues only the selected diagnosed source games and exposes their new run |

Organization/ownership dimensions do not apply to these global super-admin
controls. The unique configured historical pilot and exact current run form the
scope boundary. Existing replacement and Stop authorization paths are retained.

## Frontend checklist

- COVERED: grouped diagnosis and matching sequence are visible in View issues.
- COVERED: player ID, official TOI and imported shift seconds can be inspected.
- COVERED: action sends cause and expected run; the server derives game IDs.
- COVERED: active maintenance hides conflicting repair and explains how to stop.
- COVERED: Stop still requires the established confirmation.
- COVERED: completed import with failed verification is not labelled repaired.
- COVERED: verified sources and pending context are separate.
- COVERED: errors preserve the issue drawer; quiet refresh removes resolved causes.
- COVERED: record truncation labels retain full affected record counts.
- COVERED: existing deterministic clocks, fake requests and timer cleanup retained.

## Execution limits and human checks

Only source review, test declaration counting and `git diff --check` were run.
PostgreSQL execution of the new interval query, browser rendering and the
end-to-end repair pipeline remain unverified until the human runs the checks.
No claim is made that existing production data has already been repaired.

```sh
php artisan test tests/Feature/NhlStrengthOnIceStatsTest.php tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlSatWorkspaceTest.php tests/Feature/NhlGameValidationTest.php
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

## Using View issues

1. Open SAT Models → Pregame → View issues.
2. Each source cause shows its affected game count, observed evidence and repair
   sequence. Expand Affected games and evidence to inspect IDs, names and values.
3. On a settled run, Repair affected games starts that exact source selection.
   Repairs use the existing Full importer so prerequisites are refreshed in order.
4. If an old audit is still active, Replace outdated repair names the run and
   requires confirmation. A current active run can finish or be explicitly stopped;
   the same confirmation controls still apply. Paused work can be continued.
5. Stay in the drawer to watch linked source imports, source verification and
   context rebuilding. An unresolved provider gap stays visible with evidence.
   An imported game alone does not mean context is rebuilt or every metric is valid.

The source diagnosis audit and its repairs are limited to the Sep2026 pilot.
Canonical source transformation corrections also apply to later imports and
recalculations; saved historical rows are changed only when processing is run.

## Per-file test declarations

| File | `it(...)` declarations | Execution |
| --- | ---: | --- |
| tests/Feature/NhlPregameWorkstreamGoalsTest.php | 100 | Not run |
| tests/Feature/NhlStrengthOnIceStatsTest.php | 75 | Not run |
| resources/js/pages/Admin/SatModels/Index.test.js | 104 | Not run |
