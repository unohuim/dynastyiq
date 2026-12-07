# Generic pregame blocker resolution

## Exact changed files

- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `resources/js/admin/pregame-findings.js`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `resources/js/admin/pregame-findings.test.js`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-prerequisite-resolution-review.md`

## Minimum coverage matrix

These are authored assertions, not passed test results. No tests, builds, lint,
CI, migration or production write commands were executed for this change.

| Category | Status | Authored evidence |
| --- | --- | --- |
| A — validation/auth/scope | COVERED | Guest/member rejection, game outside shared inventory, boolean validation, ordinary fact_type requirement retained; client rejects mismatched games and unknown dataset keys. |
| B — normalization/defaulting | COVERED | Generic cause → actual game failure → prepared failures; original resolved state, unknown proof, verified-current/stale distinction, all-ten verification and duplicate-check handling. |
| C — persistence | COVERED | Read does not alter game/task checkpoints; stored recovery original cause remains readable after last_error clears; private readiness tokens are withheld. |
| D — payload | COVERED | Focused mode returns exact game/run/cause and ten bounded checks with verification, stale flags and saved issues. |
| E — action → DB → HTTP | COVERED | `reads a generic blockers original game failure and all prepared prerequisite checks without a dataset guess`: approved repair POST fixture → persisted game failure/cache fixtures → facts GET original cause and passing/failing dataset assertions. |
| F — queue/repair discipline | COVERED | Prerequisite GET dispatches nothing. Opening/resolving emits no POST; existing Repair confirmation still sends the same canonical auto-repair request. |
| G — frontend | COVERED | Automatic on-ice/Tier One navigation, multiple findings, resolved-old-cause explanation, all-pass heading, unknown/error retry states and cancelled response guards. |

## Requirements checklist

1. SATISFIED in authored code — Generic task text no longer forces a dataset quiz; explicit inspection reads only saved records for the validated game.
2. SATISFIED in authored code — The original game failure is preserved separately from current prepared findings; a verified passing old dataset is labelled resolved.
3. SATISFIED in authored code — Relevant recorded failures open automatically. All related failing datasets remain navigable, with raw source failures before derived facts at equal evidence freshness and on-ice before related units.
4. SATISFIED in authored code — Unknown proof stays unknown; stale findings are labelled, another game's data is rejected and duplicate checks cannot manufacture all-verified status.
5. SATISFIED in authored code — Player/game origin and finding trail remain intact; no automatic repair, import, calculation, provider fetch or background assessment is introduced.
6. SATISFIED in authored code — Existing explicit repair confirmation and canonical auto-repair request remain available in the selected inspector.
7. SATISFIED in authored code — Failed reads can retry; responses arriving after drawer close are ignored. Other explicit dataset inspection remains unchanged.
8. SATISFIED — No schema, migration, dependency, queue configuration, prediction or partner API changes.

## Endpoint × verb authorization/scope

The existing super-admin facts route and shared season inventory remain the boundary;
organization and row-owner membership are not applicable.

| Request | Guest | Ordinary member | Authorized/scope coverage |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts?resolve_prerequisite=1` | `requires authentication for prerequisite evidence resolution` | `blocks ordinary members from prerequisite evidence resolution` | `reads a generic blockers original game failure and all prepared prerequisite checks without a dataset guess`; `rejects prerequisite evidence for a game outside the shared season inventory`. |
| Ordinary GET `/admin/nhl-game-imports/facts` | Existing fact-route auth coverage | Existing fact-route auth coverage | `retains normal fact dataset validation when prerequisite resolution is off`; existing focused fact and exposure tests. |
| Existing POST `.../facts/auto-repair` | Existing repair route auth coverage | Existing repair route auth coverage | New UI `keeps source repair confirmation and canonical automatic repair admission after prerequisite resolution`; backend admission unchanged. |

## Frontend checklist

- COVERED — Generic blocker resolves to on-ice findings and related unit links without a dataset quiz.
- COVERED — Recorded raw-source failures open the existing Tier One inspector.
- COVERED — Old passing cause is separated from current failures; all-passing checks replace the obsolete error heading.
- COVERED — Unknown/failed reads retain an explicit explanation and read-only refresh.
- COVERED — Existing Repair confirmation is required; inspection itself never posts.
- COVERED — Closed-drawer late replies cannot navigate or fetch another dataset.
- Source review only; no browser visual validation was performed.

## Per-file test count report

- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **166 `it(...)` declarations**; 10 added focused backend cases.
- `resources/js/admin/pregame-findings.test.js`: **40 `it(...)` declarations**; 12 added resolution cases.
- `resources/js/pages/Admin/SatModels/Index.test.js`: **209 `it(...)` declarations**; 8 added UI cases.

All three exceed the 20-declaration minimum. Tests retain frozen time, fake dispatch,
blocked HTTP, deterministic cache/DB fixtures and mocked browser requests. They
were authored but not executed under AGENTS.md.

Suggested commands for the human:

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php tests/Feature/NhlTierTwoFactHealthTest.php
npx vitest run resources/js/admin/pregame-findings.test.js resources/js/pages/Admin/SatModels/Index.test.js
```
