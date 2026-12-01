# Scoreboard Games link removal

## Files changed

- resources/js/layouts/MobileScoreboard.vue
- resources/js/layouts/scoreboard.test.js
- docs/architecture/ui/InertiaAppShell.yaml
- docs/testing/scoreboard-navigation-review.md

## Coverage matrix

Coverage refers to authored assertions and source review, not executed tests.

| Category | Status | Evidence |
| --- | --- | --- |
| A — validation/auth | N/A | No endpoint, permission or validation changes. |
| B — normalization/defaults | N/A | No date or payload calculation changes. |
| C — persistence | N/A | No data writes. |
| D — API | N/A | No payload/interface changes; existing component prop retained. |
| E — HTTP | N/A | No backend changes. |
| F — async | N/A | Feed and request lifecycle unchanged. |
| G — frontend | COVERED | Desktop has no date-navigation anchor; mobile date navigation has no Games link; scrolling updates dates; game tile links remain available. |

## Requirements checklist

1. SATISFIED — remove the shared Games chevron link on desktop and mobile.
2. SATISFIED — remove its unused computed URL helper.
3. SATISFIED — retain date controls, full-width mobile strip, flexible desktop strip and individual game links.
4. SATISFIED — update canonical layout documentation and existing link assertions.

## Endpoint × verb auth/scope

N/A: no routes, HTTP handlers, authentication, authorization or source scope changed.

## Frontend component checklist

- `loads the same visible scoreboard on desktop`: tile link remains and date-nav link is absent.
- `keeps date navigation above the separate full-width game strip without a Games link`: mobile structure, absent anchor, selected-date label and next-date transition.
- `updates the date controls when scrolling into future and past days`: retained navigation state without a Games anchor.
- Existing fixed clocks, fake timers, mocked requests and cleanup retained; no global application state introduced.

## Per-file counts / actual checks

`resources/js/layouts/scoreboard.test.js`: 59 existing it declarations; no new suite.
Performed: source review and git diff --check.
Not run: tests, CI, lint, builds, browser checks or operational commands.
No migration required.

Human test command:

```sh
npm run test -- --run resources/js/layouts/scoreboard.test.js
```
