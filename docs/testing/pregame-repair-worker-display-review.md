# Pregame repair worker display review

## Files changed

- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/components/TierThreePregameHygiene.test.js`
- `docs/architecture/admin/NhlPregameWorkerActivity.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- This review document.

## Minimum coverage matrix

Coverage below means regression assertions authored, not executed.

| Requirement | Coverage | Test names |
| --- | --- | --- |
| Header includes repair executions | COVERED | counts a live repair task in the shared pregame header without legacy job observations |
| Base source owns its repair workers | COVERED | counts the repair task in its owning base source card |
| Deduplicate overlapping observations and combine distinct processes | COVERED | counts one process once when both execution sources observe it; combines distinct legacy and repair processes in the shared header |
| Between-page execution becomes zero | COVERED | returns the header to zero when repair execution ends between pages; does not count claimed repair tasks as executing workers |
| Unknown observations stay unknown | COVERED | retains unknown shared totals when supplemental execution evidence is unavailable; keeps unknown worker observations explicit on a source passed finding |
| Running requires matching execution | COVERED | labels a source passed finding Running only while its repair worker is observed; does not use another games worker to label a finding Running; does not use another runs worker to label a finding Running; recognizes a same date prerequisite worker for the finding |
| Retain saved checkpoint while queued | COVERED | changes a finding from Running to Queued between pages without losing its checkpoint |
| Saving context describes execution accurately | COVERED | describes context saving as current only when an actual worker is executing |

## Requirements checklist

1. SATISFIED in code: merge existing observation sources without new queries or requests.
2. SATISFIED in code: count each running server/PID once.
3. SATISFIED in code: preserve supplemental provenance and unavailable observations.
4. SATISFIED in code: show Queued between pages while retaining saved progress.
5. SATISFIED in code: require matching run/game or same-date prerequisite execution for Running.
6. SATISFIED in scope: no queue, prediction, repair admission, schema or production changes.

## Endpoint × verb authorization and scope

Not applicable: no endpoint, verb, permission or scope contract changed. Existing admin authorization remains unchanged. These component tests consume the existing authorized payload; they do not assert server authorization.

## Frontend component checklist

- Authored assertions cover Running → Queued and active count → zero transitions.
- Authored assertions cover visible header, source counter, finding and checkpoint DOM contracts.
- Existing fake timers and fixed dates remain in use.
- Existing network mocks remain in use; no external calls added.
- No application global state or new event side effects added.

## Per-file test counts

| File | Direct `it(...)` declarations | Parameterized declarations |
| --- | ---: | ---: |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 228 | 1 |
| `resources/js/components/TierThreePregameHygiene.test.js` | 84 | 2 |

Seven direct cases added per file; three existing Tier 3 assertions updated. Both files exceed the 20-test minimum.

## Validation

Tests, builds and CI were not run under the repository execution policy. Human command:

```sh
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
```

Review scope: manually inspect the diff and run `git diff --check`. No migration required.
