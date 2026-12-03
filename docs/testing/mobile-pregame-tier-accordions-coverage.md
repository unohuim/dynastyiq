# Mobile Pregame tier disclosures

Changed production files: `resources/js/pages/Admin/SatModels/Index.vue` and
`docs/UI_DESIGN.md`. Test file: `resources/js/pages/Admin/SatModels/Index.test.js`.

## Minimum coverage matrix

| Category | Coverage |
| --- | --- |
| A–F: validation, normalization, storage, API, HTTP reads, async emissions | Not applicable: no backend contracts changed |
| G: frontend state and DOM | Authored: mobile defaults, independent expansion, collapse, multiple open tiers, desktop, responsive changes, prop refresh, unknown values, check denominators, Tier 2 isolation, queued/executing status, listener cleanup, accessible motion |

## Requirements checklist

1. All five existing layers default collapsed on mobile: covered by
   `starts all five mobile tier disclosures collapsed and inert`.
2. Each layer opens and closes independently: covered by
   `opens a mobile tier without opening its siblings`,
   `collapses a mobile tier after a second explicit press`, and
   `allows multiple mobile tiers to remain expanded`.
3. Desktop stays expanded and mobile choices survive viewport changes: covered by
   `keeps all desktop tier contents expanded and interactive` and
   `restores mobile disclosure choices after switching to desktop and back`.
4. Quiet prop updates preserve choices: covered by
   `retains mobile disclosure state when new health props arrive`.
5. Header percentages preserve unknowns and use full check populations: covered by
   `shows unknown quality as unavailable instead of inventing calculated-layer percentages`,
   `uses every required source check as the confirmation and error denominator`,
   `shows missing Tier 2 assessments as unknown while retaining its header`, and
   `summarizes all four Tier 2 checks independently of Tier 1`.
6. Status distinguishes queued from executing: covered by
   `distinguishes an executing source checker from queued source work`.
7. Accessibility and lifecycle cleanup: covered by
   `associates each mobile tier control with its own accessible animated region`
   and `removes the responsive tier listener when leaving the workspace`.

Endpoint × verb authorization/scope matrix: not applicable; existing routes,
authorization, data fetching and operational controls are unchanged.

Frontend checklist: local reactive disclosure state; deterministic media-query
events; DOM/ARIA/inert assertions; reduced-motion classes; listener cleanup;
mocked transport; fixed clock; no real jobs or providers. Existing tests remain
in the same cohesive file. Earlier four-layer expectations now include Tier 2.

## Test count and execution

`resources/js/pages/Admin/SatModels/Index.test.js`: 185 explicit `it(...)` cases,
including 14 new disclosure/summary cases. Tests and build were not run, per the
repository execution policy. These are authored assertions, not execution results.
Human validation remains outstanding.

Suggested human checks:

```bash
npm run test -- --run resources/js/pages/Admin/SatModels/Index.test.js
npm run build
```

No migration or data maintenance is required for this change.
