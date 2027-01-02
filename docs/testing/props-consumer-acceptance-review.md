# Props bounded consumer acceptance

Human completion review pending. Local acceptance, production evidence coverage
and downstream Gner8 acceptance are distinct results. This PR adds verification,
consumer guidance and a deterministic browser-test timing correction; no sports
calculation, ingestion rule, API contract version or prediction formula changes.

## Files changed or created

- `tests/Feature/NhlPropsConsumerAcceptanceTest.php` — new bounded consumer journey.
- `resources/js/pages/Games/GamePreparation.test.js` — wait for the existing tab
  transition before immediate DOM assertions, using the controlled clock.
- `docs/integrations/DIQ-API-Usage-Doc.md` — combined consumer journey and verified
  synthetic excerpts, distinct clocks/scopes and cursor reconciliation guidance.
- `docs/planning/diq-props.md` — current stage state and acceptance record;
  PROP-001–PROP-010 and D0–D5 identifiers remain intact.
- `docs/testing/public-pregame-feedback-review.md` — resolve the earlier local
  execution gap through this explicitly approved follow-up.
- `docs/testing/props-consumer-acceptance-review.md` — this evidence and scope report.

## Minimum coverage matrix

| Category | Requirement | Status and test mapping |
| --- | --- | --- |
| A | Existing request bounds, terms and scope validation | COVERED: executed `NhlPropHistoryApiTest` validation datasets and `NhlResearchFactsApiTest` game/producer/limit/cursor validation; no new request field |
| B | Exact requested-line grades, sample sizes and projection scope | COVERED: `grades the requested line against actual official history with the real sample size`; `separates full game historical hit rate from regulation estimates and unmodeled probabilities` |
| C | Scheduled entry → admission → real workers → DB → authenticated HTTP | COVERED: `dispatches daily optional admission without a public visit or prediction run`; `builds all optional versions then serves source backed trends and season and career milestones` |
| D | Combined identity, distinct clocks, availability and stable revisions | COVERED: canonical identity/cutoff tests; missing official row, independent blocks/goals, absent career source, count correction and role-revision cases |
| E | Actual authenticated read contract and read-only behavior | COVERED: all three read surfaces through HTTP; `keeps consumer reads free of calculation dispatch and sports fact writes`; existing frozen public-view regressions |
| F | Replay, targeted replacement, stale worker and change-feed reconciliation | COVERED: repeated admission; added subject; changed role; obsolete generation; paginated snapshot/corrections/withdrawals; terminal-cursor repeat and overlapping packet replay |
| G | Public preparation observation and retained content | COVERED: executed 23-case `GamePreparation.test.js` and 51-case `GamePlayerContext.test.js`; controlled transition wait fixes two false immediate-DOM failures |

## Numbered requirements checklist

1. SATISFIED: one bounded consumer journey combines official SOG history, a
   frozen saved mean, trend/story facts and supported season/career milestones.
2. SATISFIED: the actual scheduled manager and per-game preparation admission
   reach all three optional versions without a public visit or prediction run.
3. SATISFIED: real optional calculators, claims, persistence, publishers and
   authenticated HTTP execute against a deterministic four-game fixture.
4. SATISFIED: identity, team ownership, source clocks, window samples and
   regulation/full-game mismatch remain explicit. No hit rate becomes a model
   probability, and no current fact rewrites a saved forecast.
5. SATISFIED: repeated work preserves completed records; added subjects do not
   restart unchanged subjects; corrections revise stable fact identities;
   outdated generations cannot replace current work.
6. SATISFIED: partial/empty/unassessed cases remain distinct, partial publication
   retains independently valid omitted facts, and source gaps remain explicit.
7. SATISFIED: snapshot paging plus changes reaches the expected final consumer
   state, including withdrawals. Final cursor repeats return no new changes. Replayed older packets cannot resurrect withdrawn facts when the consumer retains its revision watermark.
8. SATISFIED: fixture query and response budgets are pinned and verified for one
   selection, twenty repeated-player selections and twenty distinct players.
9. SATISFIED locally: scoped PHP/Vue checks and production build passed.
10. SATISFIED: bounded production inspection was read-only and recorded the app
    checkout commit. Production partner HTTP, complete production source quality
    and Gner8 adoption are not claimed or silently substituted for local tests.

## Endpoint × verb × authorization/scope

| Surface | Guest | Reference-only token | Revoked token | Statistics token |
| --- | --- | --- | --- | --- |
| GET `/api/nhl-prop-history` | 401: `requires authentication across all three consumer read surfaces` | 403: `denies insufficient scope across all three consumer read surfaces` | 403: `denies revoked credentials across all three consumer read surfaces` | 200: canonical consumer/history cases |
| GET `/api/nhl-research-facts` | Same named dataset | Same named dataset | Same named dataset | 200: real-producer milestone/trend and daily-path cases |
| GET `/api/nhl-research-facts/changes` | Same named dataset | Same named dataset | Same named dataset | 200: paginated snapshot/correction reconciliation and read-only cases |

Invalid credentials, malformed/cross-game/cross-producer cursors and game
isolation also remain covered by the executed existing API suites. NHL facts
are global sports data; no organization ownership or user membership applies.
No mutation endpoint, permission, token provisioning or tenant rule was added.

## Frontend component contract checklist

- COVERED: queued, executing, saved, failed and deferred responses.
- COVERED: one explicit retry followed by observation-only requests.
- COVERED: automatic publication display and preserved previously rendered data.
- COVERED: observation bounds, navigation/unmount/stage cancellation and stale
  response rejection; a browser limit never cancels the background worker.
- COVERED: named missing evidence, independent career/season availability and
  controlled accessible disclosures, with no external network or uncontrolled time.
- COVERED: frozen views retain their existing controls and evidence rules.
- TEST FIX: Vue uses an out/in tab transition. Two new immediate assertions ran
  while the old panel was leaving. Advancing fake time by 200 ms allows the
  existing transition to finish; application motion and timing were not changed.

## Per-file test count report

| Modified/new test file | Literal `it(...)` declarations | Executed cases |
| --- | ---: | ---: |
| `tests/Feature/NhlPropsConsumerAcceptanceTest.php` | 27 | 33, including auth datasets |
| `resources/js/pages/Games/GamePreparation.test.js` | 23 | 23 |

Both exceed twenty. New PHP tests use Pest, strict types, PSR-12, fixed clocks,
faked dispatch, prevented provider requests and fixture-local closures. Frontend
fetches, timers and dates are controlled. Test files are written in full.

## Fixture and interpretation boundaries

The fixture has one target research subject, one opposing historical participant,
one prior-season game and three current-season games. Tier 1/Tier 2 confirmation
records are supplied as saved fixture evidence; this does not test the ingestion
checkers themselves. The authoritative participant reader is controlled. The
scheduled test stubs the unrelated mandatory scalar-context orchestration
boundary while exercising the real scheduled manager, per-game admission job,
optional admission, bounded workers, storage, registry and HTTP.

Career evidence contains ten reconciled official closed seasons of 80 games each,
plus three verified current appearances. It proves that supported career totals
can be served without reconstructing all historical Pregame. It does not certify
any real player's complete career. Story categories requiring absent canonical
SOG context remain unavailable while independent production/role facts publish.

The consumer example uses four official SOG values `2, 5, 4, 3`, Over 3.5:
2 hits / 4 graded, `hit_rate=0.5`, and L5 shortfall 1. Separately, the frozen SOG
mean is 3.2 for regulation only, with a full-game mismatch and null probability.
Research facts use a 10:00 UTC cutoff; the saved forecast is published at 11:00.
Season goals total 8, approaching 10; verified career goals total 398, approaching
400. A later correction changes the saved count under the same fact ID/revision
stream. A role change updates F1 → F2 without altering the saved forecast's F1.

Automatic detector replacements use the existing `updated` change type, including
recalculated corrected counts. `corrected` is reserved for a publisher explicitly
flagging a correction. Consumers reconcile both by identity and revision; the
existing explicit-correction registry tests also passed. No new classification
rule was introduced merely to satisfy an incorrect initial test expectation.

## Read footprint

Local calibration: one history selection used six SQL queries; twenty selections
for that same player used five after metadata warmed, with a 98,931-byte response.
Regression limits now require no more than eight queries, at most one additional
query relative to the single-selection request, and at most 110,000 response
bytes for this fixture. Twenty distinct players with four confirmed appearances
each also pass the eight-query / 110,000-byte bounds.

These are deterministic fixture regression limits, not production latency SLAs,
maximum-size response promises or a PostgreSQL load test. The API's existing
bounded batch/history/window rules remain unchanged.

## Production read-only observations

At approximately 2027-01-02 20:58 UTC, the app checkout was `36fab6fd`.
Explicit read-only PostgreSQL transactions with statement timeouts inspected
three games; latest cohorts were selected by version, cutoff and cohort hash.
Counts below are not totals accumulated across older cutoffs.

| Game | Stage | Latest original trends | Latest stories | Latest milestones | Career payloads present |
| --- | --- | --- | --- | --- | --- |
| 2026020655 EDM @ DET | Live | 7 complete / 29 partial | 7 complete / 33 partial | 40 partial | 0 / 40 |
| 2026020656 MTL @ FLA | Final | 7 complete / 29 partial | 8 complete / 32 partial | 40 partial | 40 / 40 |
| 2026020657 BUF @ TBL | Upcoming | 6 complete / 30 partial | 7 complete / 33 partial | 40 partial | 14 / 40 |

Payload presence does not mean a career statistic is confirmed. Saved milestone
issues cite Tier 1 `boxscore` / `participant_coverage_unverified` (example game
2026020648) and Tier 2 `game_summaries` /
`counting_stat_missing_or_conflicting` (examples 2022020065 and 2022020003).
Newer career payloads also record `career_current_season_unverified`. These are
saved diagnostics; this inspection did not independently rerun those checks or
prove that every cited source issue remains unresolved now.

The enabled model-2 Pregame schedule is configured for 06:00 America/Toronto.
Its last recorded dispatch was Jan 2 11:31:04 UTC, next due Jan 3 11:00 UTC,
with no saved dispatch error. Dispatch is admission, not proof of completion.
All three selected saved forecasts use the audited `custom_ev_pp_pk_v6` algorithm.
No production partner HTTP or queue-host release verification is claimed.

### Specific remaining source work

1. In SAT HQ → Pregame → Tier 1, inspect/refresh boxscore confirmation for the
   actual source-game IDs listed by affected milestone records, starting with
   the cited example. Assess before deciding whether import is necessary.
2. Inspect Tier 2 game-summary findings for the player/statistic conflicts;
   repair those particular source games through the existing repair pathway.
3. For an upcoming target, retry only its optional milestone version at its
   saved cutoff after prerequisite evidence is repaired. The ordinary daily
   admission remains responsible for upcoming preparation.
4. Preserve archived live/final public views. Do not rebuild historical Pregame
   or rerun forecasts just to populate optional Props evidence.

These are next operational actions, not operations authorized or executed by
this code/test approval. Production readiness remains partial; downstream Gner8
acceptance remains separate. Gner8 files were not modified.

## Checks actually run

- Ten scoped PHP suites: **683 passed, 2,457 assertions**.
- Two Vue suites: **74 passed** (51 context + 23 preparation observation).
- Production Vite build: passed to `/tmp/diq-props-consumer-acceptance-build`.
- Scoped Pint PSR-12 and `git diff --check`: passed.
- Bounded production database and app commit reads described above.

The initial combined PHP run exceeded the local CLI's 128-MiB limit while
loading large existing presentation fixtures. The final runner used a local
512-MiB command-line limit; no PHP configuration or production memory setting
was modified. Initial test expectation errors (array versus count, ordinary
`updated` versus explicitly flagged `corrected`) were fixed without changing
application semantics. No full-repository CI claim is made.

Final scoped PHP command:

```sh
php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlPropsConsumerAcceptanceTest.php tests/Feature/NhlPropHistoryApiTest.php tests/Feature/NhlResearchFactsApiTest.php tests/Feature/NhlPlayerPregameTrendsTest.php tests/Feature/NhlPregameStoryFactsTest.php tests/Feature/NhlPlayerPregameMilestonesTest.php tests/Feature/NhlPlayerCareerMilestonesTest.php tests/Feature/NhlPublicGamePresentationTest.php tests/Feature/NhlPublicGamePlayerContextTest.php tests/Feature/NhlPublicGamePageTest.php --compact --do-not-cache-result
npm test -- --run resources/js/pages/Games/GamePlayerContext.test.js resources/js/pages/Games/GamePreparation.test.js
npm run build -- --outDir /tmp/diq-props-consumer-acceptance-build
```

No migration required. No production imports, scheduler/queue operations,
migrations, source checks, repairs or credential provisioning were performed.
Gner8 files were not changed.
