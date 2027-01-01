# Player trend findings · PROP-003

Authored for human review. This increment adds saved descriptive findings to
existing optional player trends. It does not assert runtime or production
verification and introduces no new migration, endpoint, worker or dependency.

## Files changed / created

- app/Services/NhlPlayerPregameTrends.php
- resources/js/pages/Admin/SatModels/Index.vue
- tests/Feature/NhlPlayerTrendFindingsTest.php
- tests/Feature/NhlPlayerPregameTrendsTest.php
- resources/js/pages/Admin/SatModels/Index.test.js
- docs/architecture/stats/NhlPlayerPregameTrends.yaml
- docs/ARCHITECTURE_INVENTORY.md
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/integrations/DIQ-API-Usage-Doc.md
- docs/planning/diq-props.md
- docs/testing/player-trend-findings-review.md

## Minimum coverage matrix

COVERED below means authored deterministic regression coverage, not passing
execution. Syntax validation alone does not establish functional correctness.

| Category | State | Evidence |
| --- | --- | --- |
| A · Authorization | COVERED | Both existing fact GETs deny guest and wrong-scope token for player_trends; existing registry suite retains revoked/invalid-token and request validation coverage |
| B · Normalization | COVERED | Increased/decreased/equal deltas, percentage points, zero baseline, tiny changes, selected quarter components and unsupported input |
| C · Persistence | COVERED | Background build saves findings; legacy annotation preserves numeric values, generation, cutoff and completion; unfinished payloads retained |
| D · API contract | COVERED | Actual build/publication then authenticated HTTP current read with findings, evidence and samples; existing size limit retained |
| E · Read contract | COVERED | Legacy inspection remains read-only; missing and empty descriptions differ |
| F · Background/corrections | COVERED | Existing publisher annotates saved evidence without history calculation; idempotent replay, stable fact identity and ordered changes; missing registry does not block annotation |
| G · Frontend | COVERED | Window/description display, required sample components, deployment references and legacy/empty states |

## Numbered requirements

1. SATISFIED in authored code: describe measured EV/PP usage and EV/PP/PK individual SAT/SOG changes using existing values.
2. SATISFIED in authored code: retain 5/10/20 team-game windows and selected quarter baseline samples.
3. SATISFIED in authored code: require passing family evidence, actual recent appearances and all selected baseline samples before a numeric finding.
4. SATISFIED in authored code: describe changed leading partners and most-used native groups without stronger-player or promotion claims.
5. SATISFIED in authored code: save versioned descriptions in optional JSON; reads perform no description calculation or writes.
6. SATISFIED in authored code: annotate existing saved values without historical recalculation, generation reset or new migration; compare-and-swap rejects replaced rows.
7. SATISFIED in authored code: preserve family fact IDs and expose corrections through existing registry revisions and change cursors.
8. SATISFIED in authored code: no changes to engine scoring, mandatory Pregame shape/readiness, historical builder ownership or Gner8 repository.
9. SATISFIED in authored code: existing inspector displays findings and samples before the raw comparison table.
10. UNSATISFIED operational validation: executable tests, full Vue build and live output verification remain unrun under AGENTS.md execution policy. Commands below identify the outstanding validation.

## Endpoint × verb × authorization/scope

Both endpoints remain global NHL evidence, not community-owned data. Their
middleware, scopes and controllers are unchanged.

| Endpoint / verb | Actor or scope | Test name |
| --- | --- | --- |
| /api/nhl-research-facts · GET | Guest denied | denies unauthenticated reads of findings on both fact endpoints |
| /api/nhl-research-facts/changes · GET | Guest denied | denies unauthenticated reads of findings on both fact endpoints |
| /api/nhl-research-facts · GET | Wrong scope denied | denies a token without stats scope on both findings endpoints |
| /api/nhl-research-facts/changes · GET | Wrong scope denied | denies a token without stats scope on both findings endpoints |
| /api/nhl-research-facts · GET | nhl-stats:read allowed | publishes stored findings and samples through authenticated HTTP after background build |
| /api/nhl-research-facts/changes · GET | nhl-stats:read allowed | exposes a corrected finding through the ordered changes endpoint |
| Existing admin inspector · GET | Existing admin boundary unchanged | Existing NhlSatWorkspaceTest guest/member/administrator coverage; keeps inspection read-only for legacy saved descriptions covers no annotation-on-read |
| Existing optional repair · POST | Existing admin boundary unchanged | Existing NhlSatWorkspaceTest optional repair guest/member/administrator/validation/storage coverage |

## Frontend component checklist

- [x] Saved findings displayed without new browser-side statistical logic.
- [x] Team-game window differs visibly from actual appearance samples.
- [x] Historical/season sample rows follow selected baseline weights.
- [x] Deployment findings point to existing named partners/groups/shared time.
- [x] Empty confirmed comparisons and legacy findings awaiting preparation differ.
- [x] Existing drawer, quiet polling, toast and authorization boundaries retained.
- [x] Deterministic Vue tests use existing frozen clock and fake HTTP responses.
- [x] No new global state, animation, page layout or production operation.

## Per-file test count report

Literal `it(...)` declarations; parameterized tests expand at execution.

| File | Before | After | Added |
| --- | ---: | ---: | ---: |
| tests/Feature/NhlPlayerTrendFindingsTest.php | 0 | 34 | 34 |
| tests/Feature/NhlPlayerPregameTrendsTest.php | 45 | 45 | 0; retained-progress expectation updated for additive metadata |
| resources/js/pages/Admin/SatModels/Index.test.js | 273 | 279 | 6 |

All touched suites meet the minimum20 declarations. The acknowledgment checklist
was supplied before edits: authoritative docs, deterministic Pest/Vue, PSR-12,
strict types, no global state/network, full-file edits, authorization matrix and
coverage/count report. No test execution was requested or performed.

## Actual verification and outstanding execution

PHP syntax checks passed for the service and both changed PHP test suites.
Node syntax checks passed for the Vue script and JS suite. `git diff --check`
passed. These do not execute SQL, compile the Vue template or run regressions.

**INCOMPLETE: runtime validation remains outstanding.** The human can run:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlPlayerTrendFindingsTest.php tests/Feature/NhlPlayerPregameTrendsTest.php tests/Feature/NhlResearchFactsApiTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlSatWorkspaceTest.php
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No additional migration is required. The previous optional trend and research
registry migrations remain prerequisites. On ordinary background preparation or
a targeted optional repair, existing saved comparisons can receive descriptions
without recalculation. No historical Pregame rerun is necessary. No production
migration, rebuild, queue move, deployment or live verification was performed.
