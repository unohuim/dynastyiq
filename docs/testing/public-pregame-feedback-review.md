# Public Pregame preparation feedback and evidence coverage

Human review pending. This change stays within the existing public-page,
optional saved-fact presentation and background preparation owners. There is no
migration, dependency change, statistics calculation, prediction rerun or
historical backfill.

## Files changed or created

- `app/Http/Controllers/NhlGamesController.php`
- `app/Jobs/RefreshNhlPublicGamePageJob.php`
- `app/Services/NhlPublicGamePage.php`
- `app/Services/NhlPublicGamePlayerContext.php`
- `resources/js/pages/Games/Show.vue`
- `resources/js/pages/Games/GamePlayerContext.vue`
- `resources/js/pages/Games/game-panels.js`
- `tests/Feature/NhlPublicGamePresentationTest.php`
- `tests/Feature/NhlPublicGamePlayerContextTest.php`
- `resources/js/pages/Games/GamePlayerContext.test.js`
- `resources/js/pages/Games/GamePreparation.test.js`
- `docs/architecture/ui/NhlPublicGamePage.yaml`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `docs/planning/diq-props.md`
- `docs/testing/public-pregame-feedback-review.md`

## Discovery evidence and scope

Read-only production queries on January 2, 2027 confirmed that game 2026020655
now has the previously blocked public snapshot. All forty current milestone
bundles have source issues and lack a career assessment. A representative bundle
has thirteen saved source issues and explicitly unconfirmed current-season
counting statistics. These are genuine evidence limitations, not another public
payload-size exception. Its saved prediction revision 5011 has no historical
comparison context; public refresh must not substitute newer data into it.

The implementation therefore adds truthful diagnostics and observes presentation
completion. It does not certify incomplete counts or silently rebuild statistics.
Existing optional Pregame calculation/repair remains the owner of missing facts.
No production jobs, repairs, caches or rows were changed during discovery.

## Minimum coverage matrix

COVERED below means regression cases are authored, not that execution has passed.

| Category | Requirement | Status / evidence |
| --- | --- | --- |
| A | Boolean flags validated before admission | COVERED: `validates observation and refresh flags before public preparation admission` |
| B | Matching requests coalesce; changed source replaces identity | COVERED: `coalesces repeated requests before a presentation worker claims the game`; obsolete worker and distinct replacement identity cases |
| C | Admission → worker → persisted snapshot → HTTP | COVERED: `records queued presentation then worker action persists a view served over observation HTTP` |
| D | Named player/metric evidence, independent season/career and windows | COVERED: eight additional public-context cases, including saved diagnostic HTTP |
| E | Public guest/member reads, retained prior view, frozen history | COVERED: public observation, ordinary member, legacy upgrade, failed replacement and frozen refresh cases |
| F | Observation cannot dispatch; queued/running require actual admission/claim | COVERED: observation and refresh conflict, explicit claim, expiry, coalescing, source replacement and job failure cases |
| G | DOM state transitions, automatic completion, cancellation and limits | COVERED: full Show component preparation suite and extended context suite |

## Numbered requirements

1. SATISFIED in code: preserve existing routes, authorization, prediction numbers,
   source/cutoff fences, archive size guard and atomic archive.
2. SATISFIED in code: separate queued/running/saved/deferred/failed work from
   saved evidence coverage; stale observations never cancel jobs.
3. SATISFIED in code: public observation cannot submit work, including when a
   caller also supplies an explicit refresh flag.
4. SATISFIED in code: retain confirmed targets and comparisons while identifying
   other named players/statistics with missing evidence; confirmed zero changes
   count as evidence without becoming trending rows.
5. SATISFIED in code: replacement failure preserves the previous archive; older
   v1 context remains displayed while upcoming presentation upgrades to v2.
6. SATISFIED in code: browser observation is bounded and stops on publication,
   failure, navigation, stage transition or unmount. It never reloads the app.
   Failed observation preserves already loaded Factors content.
7. SATISFIED in code: historical insight gaps remain revision-bound. No current
   context join, prediction rerun or mutation of a frozen archive was added.
8. SATISFIED locally in the explicitly approved consumer-acceptance follow-up:
   scoped PHP/Vue suites and production build passed. Deployed browser and
   downstream consumer acceptance remain separate. See
   `docs/testing/props-consumer-acceptance-review.md` for exact execution evidence.

## Endpoint × verb × authorization/scope

| Endpoint / verb | Applicable scope | Test mapping |
| --- | --- | --- |
| GET `/games/{id}/details`, Factors | Guest allowed | `records queued presentation then worker action persists a view served over observation HTTP`; observation-only case |
| Same GET | Ordinary authenticated visitor allowed | `allows ordinary members to observe public presentation state` |
| Same GET | Game/source/request isolation | `ignores an obsolete presentation worker request after source replacement`; distinct replacement identity case |
| Same GET | Frozen game | `never replaces frozen context or starts a refresh after puck drop` |
| Same GET | Invalid flags | `validates observation and refresh flags before public preparation admission` |
| Permission denial / tenant mutation | Not applicable | Existing public route; no permission or tenant write introduced |
| Partner APIs | Unchanged | No partner payload, endpoint, scope or producer change |

## Frontend component contract checklist

- COVERED: queued versus actual execution and saved/failed/deferred transitions.
- COVERED: explicit retry submits once, then uses observation-only requests.
- COVERED: publication replaces content without a second manual refresh.
- COVERED: prior values survive queue waits and failed observations.
- COVERED: bounded observation never cancels background work.
- COVERED: source game/section mismatches, navigation, stage transition and
  unmount stop or reject obsolete observation responses.
- COVERED: frozen views cannot expose retry controls.
- COVERED: named evidence uses compact counts and accessible collapsed caret
  disclosures; unchanged preparation timestamps preserve disclosure state.
- COVERED: no whole-app reload, new layout, global state or external network
  calls in tests; clocks, timers and fetches are controlled.

## Per-file test count

| File | Literal `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlPublicGamePresentationTest.php` | 42 |
| `tests/Feature/NhlPublicGamePlayerContextTest.php` | 52 |
| `resources/js/pages/Games/GamePlayerContext.test.js` | 51 |
| `resources/js/pages/Games/GamePreparation.test.js` | 23 |

All exceed twenty. PHP suites retain Pest, strict types, fixed clocks, prevented
provider requests, faked dispatch and no global helpers. All changed test files
were written as whole files. Frontend tests use controlled local state.

## Checks actually performed

- Read-only production evidence queries described above.
- Code/diff inspection, declaration counts and `git diff --check`.
- At the original commit, tests/build were not run. The later explicitly
  approved consumer-acceptance follow-up passed 683 scoped PHP tests, 74 Vue
  tests and the production build; its report records fixture limits and commands.
- Production deployment/runtime validation: not performed by this change.

Original focused commands (the acceptance report records the executed follow-up):

```sh
php artisan test tests/Feature/NhlPublicGamePresentationTest.php tests/Feature/NhlPublicGamePlayerContextTest.php tests/Feature/NhlPublicGamePageTest.php
npx vitest run resources/js/pages/Games/GamePlayerContext.test.js resources/js/pages/Games/GamePreparation.test.js
npm run build -- --outDir /tmp/diq-public-pregame-feedback-build
```

Local validation is recorded in the consumer-acceptance follow-up. Remaining
deployment-dependent browser/partner acceptance must check
actual displayed content and specific missing-evidence explanations, not only
whether a snapshot exists. Production writes remain separately authorized.
