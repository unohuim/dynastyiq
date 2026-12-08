# Direct Game Repairs card action

Files: `resources/js/pages/Admin/SatModels/Index.vue`, its adjacent
`Index.test.js`, `docs/UI_DESIGN.md`, and this review.

Coverage means authored assertions; tests were not executed.

| Minimum coverage | Status | Test |
| --- | --- | --- |
| Same-card button, second-click confirmation, canonical POST, toast, no drawer navigation | COVERED | `offers confirmed repair directly beside the stopped card findings` |
| Eight active/paused repair states cannot submit another repair | COVERED | Parameterized `disables direct card repair during %s work` |
| Passed history has no repair button | COVERED | `does not offer another repair on a passed card` |
| Confirmation and request scope follow the selected game/season, not saved player/event | COVERED | `requires a separate confirmation after selecting another game card` |
| Refresh invalidates confirmation when work starts | COVERED | `clears direct repair confirmation when refreshed work becomes active` |
| Request failure retains card and restores controls | COVERED | `shows a failed direct repair request as a toast without losing its card` |
| Existing drawer confirmation still uses its own action | COVERED | Updated `queues a confirmed game repair with a toast and retains the findings drawer` |

Requirements:

1. Compact Repair button beside unresolved card findings — SATISFIED.
2. Existing confirmed automatic repair pathway, no new endpoint — SATISFIED.
3. Disable while active or submitting; hide in passed history — SATISFIED.
4. Preserve exact card scope and existing drawer behavior — SATISFIED.
5. Document UI contract and deterministic component coverage — SATISFIED.
6. No migrations or production operations — SATISFIED.

Endpoint × verb auth/scope: no changes to the existing super-admin POST
`/admin/nhl-game-imports/facts/auto-repair` or its authorization. The component
asserts its existing confirmed request contract; server permission coverage is
unchanged. Organization tenancy is not applicable to global NHL facts.

Frontend checklist: confirmation transitions, disabled states, DOM placement,
POST payload, success/error toasts and refresh behavior are covered in authored
tests. Fake timers, fixed clock, mocked HTTP/router and existing isolated mounts
remain in use. No external network or new global state.

Per-file count: `resources/js/pages/Admin/SatModels/Index.test.js` has 221 direct
`it(...)` declarations plus one eight-case `it.each(...)` declaration.

Checks actually performed: source/diff review and `git diff --check`.
Tests, lint, builds, CI and production repair execution were not run.

Human test command:

```sh
npx vitest run resources/js/pages/Admin/SatModels/Index.test.js
```
