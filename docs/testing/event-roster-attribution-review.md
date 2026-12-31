# Verified event-roster attribution review

Approved scope: use existing independent NHL event rosters for statistical
attribution while retaining interval-based TOI, then push the scoped changes.
This extends existing evidence consumption. It adds no table, migration, provider
request, queue, permission, prediction coefficient or lineup-precedence change.
The unrelated active PR18 plan and unrelated working-tree changes are retained.

## Files

- `app/Services/NhlEventRosterAttribution.php`: shared read-only proof validation,
  game-local participant/group selection and canonical event counters. Only the
  explicit summarization path resolves missing canonical combinations.
- `app/Services/SumNhlGameStrengthUnits.php`: replaces overridden event
  contributions once, retains physical exposure, shares the same goal population
  for GF and participation, and aligns retained legacy summaries.
- `app/Services/SumNhlGameUnits.php`: publishes both populations atomically and
  removes obsolete event-only legacy rows.
- `app/Services/NhlTierTwoFactAudit.php`: independently reconstructs witnessed
  counters while retaining structural and raw-exposure checks.
- `app/Services/NhlStrengthStatsQuery.php`: unavailable per-sixty event rates when
  counted events have no measured exposure; totals/per-game counts remain usable.
- `tests/Feature/NhlEventRosterAttributionTest.php`: deterministic producer,
  persistence, read-contract, rejection and integrity coverage.
- `docs/architecture/stats/NhlEventRosterAttribution.yaml`: canonical consumption
  rules. Existing strength/import/Tier Two YAML, ENUMS and inventory link this
  authority without introducing a new evidence shape or lifecycle.

A verified combination can have event counts and zero shared TOI/shifts in the
existing summary tables. No zero-duration shift is created. Existing actual
intervals retain their durations and membership. Invalid/missing proof retains
ordinary attribution and existing source-quality findings. Interior raw conflicts,
unknown penalty histories and unsupported participant exposure are not waived.
Official individual scoring and plus/minus retain their existing reconciliation.

## Finalized minimum coverage matrix

| Category / behavior | Coverage | Test evidence |
| --- | --- | --- |
| A: HTTP input validation | N/A | No new/modified request endpoint or input |
| B: Valid roster selection and conservative rejection | COVERED | Mixed incoming/outgoing, stale version/report/URL/event/game/jersey mapping, duplicate/wrong-team/missing identities, missing raw exposure, interior conflict, invalid owner, neutral/withdrawn/shootout/PS cases |
| C: Count/exposure persistence | COVERED | Outgoing/incoming credit; complete unchanged TOI; opponent SA; zero-TOI combination without a new shift; legacy parity; obsolete cleanup; idempotence; cross-game legacy payload rejection |
| C: Atomic persistence | COVERED | Rolls back both populations and newly resolved combinations after a shared update failure |
| C: EV/PP/PK and goal participation | COVERED | Verified extra attacker EV; whole PP and PK units; GF/participation/IPP same population; official individual scoring preserved |
| D/E: Existing persisted stats read | COVERED | Actual canonical sum, DB assertions, authenticated `stats.units.index` read of calculated combination and counts |
| F: Asynchronous contract | N/A | No dispatch, queue or event contract changed; tests fake unrelated background work |
| G: Frontend component contract | N/A | No frontend code changed |
| Independent verification | COVERED | Tier Two passes witnessed event-only combinations; still detects corrupt counters and cross-period graph links |
| Source/metadata preservation | COVERED | Raw rows, physical unit shifts and provider metadata unchanged; read-only loader creates no combination |
| Undefined rate denominator | COVERED | Event-only per-sixty SF/GF unavailable; TOI zero and per-game count remain truthful |

## Requirements checklist

1. SATISFIED — Existing verified event rosters own counted participation.
2. SATISFIED — Physical interval TOI and shift counts remain unchanged.
3. SATISFIED — No fabricated timed unit or invented second of exposure.
4. SATISFIED — Current source/event/identity/manpower guards are retained.
5. SATISFIED — Unknown history/interior conflicts are not silently certified.
6. SATISFIED — EV, whole PP/PK, goalie presence and penalty-shot separation remain.
7. SATISFIED — Legacy and strength counters agree; individual GF and IPP share one population.
8. SATISFIED — Audit is read-only and retains graph/raw-integrity failures.
9. SATISFIED — Repeated builds and invalidated proof cannot leave obsolete counters.
10. SATISFIED — Production migrations, dependency changes and frontend changes are unnecessary.

## Endpoint × verb authorization/scope matrix

Only the existing GET `stats.units.index` is exercised as a read contract:

| Scope | Test |
| --- | --- |
| Guest remains blocked | `retains guest authentication on the existing stats read` |
| Authenticated ordinary user retains access | `reads the calculated event combination through the existing authenticated stats page` |
| Specialized permission | N/A — no new permission; existing authenticated stats policy remains |
| Organization/owner scope | N/A — global NHL facts; no tenant-owned endpoint changed |
| Internal cross-game scope | `rejects legacy payloads belonging to another game`; `rejects evidence for another NHL game` |

There is no new HTTP write action. The changed producer is the existing internal
canonical summary service. The read test executes that real action before DB and
HTTP assertions rather than seeding calculated output for GET to echo.

## Frontend checklist

Not applicable: no Vue, JavaScript, Blade, CSS, navigation, animation or component
contract was changed. No frontend build was needed or executed.

## Checks actually run

- Focused new feature suite plus three source unit suites: **208 passed, 347
  assertions**. New feature file contains **42 literal `it(...)` declarations /
  43 executed cases**, meeting the minimum 20. It uses a fixed clock, local
  fixtures, fake background dispatch and denied stray HTTP requests.
- Current new feature + strength + three source unit regression: **339 passed,
  2 failed, 742 assertions**. The two failures are the previously recorded final
  class mock and missing game foreign-key fixtures in the strength suite.
- Broader run additionally including game validation, before the last one-case
  cross-game guard: **522 passed, 6 failed, 1,348 assertions**.
- The two affected existing feature files were independently rerun with their
  unchanged HEAD service implementations loaded from a temporary bootstrap:
  **315 passed, the same 6 failed, 1,003 assertions**. This confirms the broader
  failures also occur without this change. They include the two strength fixtures,
  three game-import exception fixtures and an unsupported-type request fixture.
- PHP syntax checks, YAML parsing of the touched architecture files and
  `git diff --check` were run. No full CI script or production tests were run.

Production source repair/publication and today's finished Pregame bundles require
separate operational verification; passing these local tests does not certify
production readiness or rewrite already saved predictions.

## Same-clock opposing assessment and expiry follow-up

The production SEA/TBL source evidence for game 2025021076 records one named
terminal minor expiring at elapsed second 995, an opposing named minor assessed
at that second, a named four-on-four faceoff at the same clock, then a normal
play confirming the new advantage. The bounded reconstruction now preserves
the pre-assessment event state and the faceoff's event-only EV state while
keeping physical exposure PK at 994 and PP at 995. It does not create EV ice
time, alter raw clocks, or change prediction formulas. Current inspection
includes the same identity-bound evidence as canonical persistence.

Additional requirements and coverage:

| Requirement | Deterministic coverage |
| --- | --- |
| Event classification stays distinct from timed exposure | `keeps a same clock assessment expiry faceoff separate from positive duration exposure` |
| Reject incomplete, conflicting, unsupported or ambiguous evidence | `does not infer a same clock assessment expiry sequence without its complete evidence` with 28 adverse mutations |
| Preserve other source interpretations | Offline comparison of 53 saved source games / 17,113 events against 1e619dd3; 16,708 previously passing events, exactly one changed: the evidenced penalty assessment in 2025021076. Five previously unconfirmed events become confirmed. All other previously passing strengths remain unchanged. |

The follow-up has no endpoint, authorization, tenant, frontend, dependency or
database-schema change. Those matrices remain as documented above. Tests use
local fixtures only. The touched unit file retains more than 20 literal test
declarations; two added declarations execute 29 new cases. The focused feature
and three source-unit files pass **237 cases / 384 assertions**. PHP syntax,
architecture YAML parsing and whitespace checks were also run. No production
test suite, migration or frontend build was run. Production input readiness
is verified separately, never inferred from the test result.

## Additional source-supported endpoint cases

The next bounded correction extends the existing expiry proof to giveaways,
takeaways and hits, and to multiple ordinary plays sharing the expiry second.
Every skipped same-second play must independently confirm the preceding strength;
a conflict or state-changing event stops the look-ahead. Existing exposure
boundaries, penalty durations and provider clocks are retained.

A simple opposing minor/major pair can now coexist with an earlier independently
named clock before the final-five-minute rule, provided the immediate named
faceoff confirms both resulting skater populations. Existing queued/successive
clocks, shared player identities, missing names and population disagreements
remain unconfirmed. This follows the existing separate-clock interpretation of
NHL Rule 19 rather than changing the offset or late-game differential rules.

| Requirement | Test |
| --- | --- |
| Nonterminal exact-expiry attribution | `supports ordinary nonterminal plays at an exact minor expiry without moving exposure` (three event types) |
| Same-second source agreement | `confirms a same second chain of ordinary plays at a minor expiry` (three attempt types) |
| Conflicting source evidence remains blocked | `does not skip a conflicting same second play to prove an expiry endpoint` |
| Independent earlier clock survives mixed assessments | `serves a named minor and opposing major alongside a separate earlier minor` |
| Unsupported mixed assessments remain blocked | `keeps mixed assessments beside an existing clock unconfirmed without independent proof` (six adverse mutations) |

All matrices remain unchanged: no new endpoint, permission, UI, schema or
dependency. The touched Pest unit file retains more than 20 literal declarations;
these five declarations add 14 executed cases. The focused feature and three
source-unit files pass **251 cases / 418 assertions**. Offline comparisons against
0deb599f found **zero changed previously passing strengths**, across the original
53-game / 17,113-event corpus and the current pending 28-game / 8,668-event corpus
(the corpora overlap). They resolve 13 and 180 previously unconfirmed events
respectively. PHP syntax, architecture YAML parsing and whitespace were checked.
No full CI, frontend build, migration or production test suite was run.

## Quiet-interval confirmation follow-up

Game 2024020707 contains two source-confirmed four-on-four attempts at the exact
expiry of one opposing minor. The other independently named minor expires during
the subsequent quiet interval before the next recorded hit. Endpoint proof now
checks that later play against the deterministic remaining-clock state at its own
time, instead of incorrectly requiring no other terminal clock to expire during
that quiet interval. No event clocks or interval boundaries move. Queued,
successive, unnamed and conflicting clocks remain unconfirmed.

| Requirement | Test |
| --- | --- |
| Use independently known later expiry when checking the next recorded play | `confirms an exact expiry event after another independently known terminal clock expires` |
| Reject unsupported evidence | `does not use a subsequent expiry to confirm an endpoint with successive unknown or conflicting evidence` (four mutations) |

Two declarations add five cases; the touched unit file remains above the
20-declaration minimum. The same focused feature and three source-unit files
pass **256 cases / 428 assertions**. Comparing against 77915aee changes zero
previously passing event strengths in both source corpora: 16,726 previously
passing events in the original corpus and 8,632 in the overlapping current
corpus. Eleven previously unconfirmed current-corpus events become confirmed.
PHP syntax, architecture YAML parsing and whitespace checks passed. Endpoint,
authorization, tenant and frontend matrices are unchanged; no schema change,
migration, frontend build or production test suite is involved.

## Same-clock hit identity follow-up

Current official sources for COL/FLA game 2025020659 contain two distinct hits at
P2 03:22: Greer hitting Colton and Nelson hitting Ekblad, separated in report order
by a penalty and faceoff. The report rosters differ. Temporal row-order matching
could attach a roster to the wrong hit, while independent verification correctly
refused to prove identical rosters. The shared parser now identifies hits through
both actors' game-time team/sweater identities, with one-to-one uniqueness in both
original populations. Linking and verification use the same rule. Non-repeated
hits and other ordinary-event matching remain unchanged.

| Requirement | Coverage |
| --- | --- |
| Two-sided actor identity | `matches a hit by both game time sweater identities instead of same clock row order` |
| Reject incomplete/conflicting identities | `rejects hit identity matches with incomplete or conflicting source evidence` (10 mutations) |
| Linker uses original populations; ambiguity is retained | `uses the same actor identity rule in the event linker for reversed same clock hit rows` (two cases) |
| Real verification saves the correct independent roster despite report order | `binds repeated same clock hits to unique actors before saving independent rosters` (unique and ambiguous cases) |

Both touched test files already exceed 20 literal test declarations. Three unit
declarations add 13 cases; one feature declaration adds two. Endpoint, auth/scope
and frontend matrices are unchanged: no new endpoint, policy, UI or schema.
The existing focused feature and three source-unit suites pass **269 cases /
441 assertions**; the two new verifier feature cases pass **2 cases / 6 assertions**.
The full verifier feature file initially reported two existing failures plus
the new test's missing-boundary fixture failure. After correcting that new
fixture, its two cases pass. The two existing failures (HTTP fake replacement
and player-observer job dispatch) were separately reproduced with unchanged
37d52a8c implementations loaded from a temporary bootstrap. The full verifier
file is therefore not claimed to pass. PHP syntax, architecture YAML parsing
and whitespace checks passed. No frontend build, migration or production test
suite was run.

The final full verifier file reports **24 passed / 2 existing failures /
55 assertions**. Its touched file contains **24 literal declarations**; the
touched source-roster unit file contains **28 literal declarations**.

## Five-on-three goal release at a rounded expiry boundary

The current NHL API for BUF/CGY game 2025020463 still records a five-on-three
goal at second 802, a same-clock five-on-four faceoff and a following five-on-four
play. One opposing named terminal minor's scheduled expiry is 801; another ends
at 890. Blindly releasing the later minor on the goal produced EV and six
unconfirmed following events, contradicting those recorded plays.

The bounded correction identifies the just-expired minor through the complete
source transition and leaves the later minor running. It retains provider
clocks and durations and does not extend the expired penalty. Its invocation-
local expiry history is pruned to the preceding second; no shared cache or new
statistical storage is introduced. Persisted and read-only inspection evidence
use the documented identity-bound marker.

| Requirement | Coverage |
| --- | --- |
| Correct release while retaining later minor; home and away perspectives | `does not release the later minor when the goal and faceoff confirm a just expired five on three clock` (two cases) |
| Refuse missing or conflicting evidence, majors, successive segments, ordinary five-on-four goals and penalty shots | `does not infer a just expired goal release without all five on three transition evidence` (19 mutations) |

The touched timeline file has 76 literal test declarations. Two additions
execute 21 cases. The focused feature and three source-unit suites pass
**290 cases / 474 assertions**. Comparisons against e70a6b58 change zero
previously passing strengths in both source corpora: 16,726 previously passing
events in the original corpus and 8,643 in the overlapping current corpus. Six
previously unconfirmed events in the current corpus become confirmed.
Endpoint, auth/scope and frontend matrices remain unchanged. PHP syntax,
architecture YAML parsing and whitespace checks passed. No schema change,
migration, frontend build or production test suite is involved. The two
previously reproduced verifier-fixture failures remain separately documented.

## Scope pending derived facts to the reader's declared history

Production sat_v2 reads statistical history beginning with its earliest Train
season, 2023–24. Pregame population waits incorrectly included older derived-
fact repairs even though that statistical reader never consumes those facts.
The wait now applies the same earliest-Train boundary for every build kind.
The older source remains pending and its quality finding remains visible.
Descriptive Matchup source identity still includes older game results, and
changing those results still changes that identity. No source is forced passed.

| Requirement | Test |
| --- | --- |
| Exclude unconsumed older derived facts without clearing their pending status | `does not block a statistical population on pending derived facts before its declared history` (reference, population and engine) |
| Keep relevant verification mandatory | `retains source verification for both the earliest declared history and prediction season` (six combinations) |
| Preserve historical Matchup range and source invalidation | `keeps older results in descriptive matchup identity without requiring their unrelated derived facts` |

Three declarations add 10 cases to a file already above the 20-declaration
minimum. The full prepared-input feature suite passes **119 cases / 260
assertions**. Before the implementation, the new regression reproduced the
incorrect population wait while the existing reference/engine scope cases
passed. Auth/scope matrices remain the existing feature suite's matrices; no
endpoint, authorization, UI or schema changes. PHP syntax, architecture YAML
parsing and whitespace checks were run. No migration or frontend build.

## Bound source-score hashing with the existing index

A read-only production query-plan comparison identified an expensive score lookup
in first-time source hashing. The existing index begins with expected-goals model
identity, followed by game identity. The lookup now includes all registered model
identities in the same SQL statement so PostgreSQL can bound that index by both
columns. The existing non-null foreign key guarantees identical score membership;
there is no active-model, production-model, target or scoring-status restriction.
No index or database setting was changed.

| Requirement | Coverage |
| --- | --- |
| Include other model ownership, targets and unscored records | `includes every registered scoring model in source identity regardless of target or scoring status` (three cases) |
| Unused registry rows do not affect game identity | `does not change source content when an unused scoring model is registered` |
| Other games do not affect source identity | `keeps another games model scores outside the source identity` |

Three declarations add five cases; the prepared-input feature file now contains
115 literal declarations. The prepared-input and engine-input feature suites
pass **158 cases / 394 assertions**. Existing auth/scope matrices are unchanged;
there is no endpoint, schema, source-policy or UI change. PHP syntax, architecture
YAML parsing and whitespace checks were run. No migration or frontend build.

The bounded production diagnostic used a read-only repeatable-read transaction
and one historical game, 2024020010. Both query variants returned identical full
rows: **194 scores across model IDs 3 and 6**, with equal complete-row hashes.
Counterbalanced warmed runs measured **145.453 / 170.915 ms** for the original
query and **1.286 / 1.156 ms** for the indexed variant. This measures that query,
not end-to-end build time. No production test suite was run.

## Final local regression after the indexed lookup

The seven relevant feature/unit files were rerun together after the final query
change: **472 passed, the same 2 existing verifier-fixture failures, 923 assertions**.
The two failures were separately reproduced against unchanged implementations as
documented above; this does not claim that full CI or the verifier file passes.

| File | Literal Pest declarations |
| --- | ---: |
| `tests/Feature/NhlEventRosterAttributionTest.php` | 42 |
| `tests/Feature/NhlPregameEngineInputsTest.php` | 34 |
| `tests/Feature/NhlPreparedPredictionInputsTest.php` | 115 |
| `tests/Feature/NhlHtmlPbpBatchingTest.php` | 24 |
| `tests/Unit/NhlPenaltyTimelineTest.php` | 76 |
| `tests/Unit/NhlPenaltyRosterExposureTest.php` | 28 |
| `tests/Unit/NhlEventExposureClockTest.php` | 31 |

Production readiness requires the actual saved-input reader to succeed for each
requested game. A running source repair, completed scalar context, passing local
test or an advancing training-reference cursor is not that readiness certificate.

## Bounded historical persistence and reverse ownership index

Approved follow-up scope: add the missing reverse ownership index, batch existing
component writes, and save bounded multi-game historical pages. This introduces
no new statistical abstraction, formula, source interpretation or public API.

### Files and coverage matrix

| Requirement | Coverage | Evidence |
| --- | --- | --- |
| Exact JSON, floating zeros, nulls, provenance | COVERED | `batch writes preserve exact JSON content identities and link provenance` |
| Multipart replacement and cross-build isolation | COVERED | `batch replacement removes trailing parts without changing another slot or build` |
| Duplicate-slot / invalid-JSON rejection | COVERED | `rejects repeated batch slots before changing any saved content`; `rejects invalid JSON anywhere in a batch before persistence` |
| Later-page failure rolls back earlier writes | COVERED | `rolls back every batch page if a later link violates its database contract` (deterministic SQLite trigger) |
| Shared content retention / verified links | COVERED | `checkpoint batch cleanup retains content referenced by another build or history`; `keeps verified links and distinct roles intact during batch updates` |
| Bounded database round trips | COVERED | `writes a forty player boundary in bounded database statements` (at most eight statements, no elapsed-time assertion) |
| Empty batch | COVERED | `does not write or delete anything for an empty component batch` |
| Index schema / repeated migration / rollback | COVERED on SQLite | `indexes reverse component ownership on the complete preparation schema`; `can safely repeat and reverse the additive lookup migration without changing saved components` |
| Retain existing checkpoint statistical identity | COVERED | `retains preparation identity when only historical page limits change` |
| Every historical boundary and unchanged calculator | COVERED | Existing real-reader oracle test expanded to three Train games, with page sizes one and five; inspects player histories, game allowances and global cursors at every boundary, then compares complete inputs and calculator outcomes |
| PostgreSQL concurrent DDL and two-host deployment | NOT locally executed | Advisory lock serializes this migration across hosts; interrupted invalid index is removed before retry. Requires deployment verification |
| Whole-build speed / full-season parity / today's readiness | NOT certified by local tests | Requires actual production saved-input reads; query-count coverage is not an elapsed-time guarantee |

Requirements checklist: exact component bytes/hashes preserved; build/role/slot
scope retained; all new page writes and the checkpoint remain under the existing
build transaction; no player/game history is skipped; existing source-pending
fences and strict cutoff tests remain green; page-size/budget controls are
excluded from statistical identity; checkpoint references are retained.
Elapsed budget is checked between games after prefetch, not a hard interruption
inside a game or a guarantee that a delivery takes at most ten seconds.

Auth/scope matrix: no new or modified HTTP endpoint, verb, permission, or scope.
Existing prepared-input and health endpoint authorization coverage remains in the
171-test targeted pass. Frontend component checklist: not applicable; no UI or
JavaScript changes. Pest declaration counts: prepared-input feature file **127**;
engine-input feature file **34**; broader existing calculator feature file **137**
(the latter two files are exercised but not edited).

Checks actually run locally with SQLite in memory, array cache and sync queue:

- Prepared-input and engine-input suites: **171 passed, 510 assertions**.
- Adding the broader existing calculator suite: **372 passed, 29 failed,
  1,408 assertions**. Unchanged implementations from commit `21e0021c`, loaded
  through an isolated bootstrap, reproduce **the identical 29 failing test names**
  (**201 passed, 29 failed, 898 assertions**). JUnit names were compared exactly;
  none of the broader failures is newly introduced by this change. They include
  existing fixture uniqueness, lineup/prior-path expectation and mock failures;
  they are not hidden by changing those tests.
- PHP syntax checks on the three changed services and additive migration pass.
- No full CI, frontend production build, production test suite or manual
  production migration command was executed for this follow-up.

**Migration required:**
`database/migrations/2026_12_30_000002_add_prepared_prediction_component_hash_index.php`.
Apply through the approved deployment process before relying on indexed cleanup:

```bash
php artisan migrate --path=database/migrations/2026_12_30_000002_add_prepared_prediction_component_hash_index.php --force
```

This migration does not change saved statistical records. PostgreSQL creates the
index concurrently outside a migration transaction. SQLite uses a normal index;
its rollback/retry coverage does not claim PostgreSQL concurrency validation.
Routine monitoring controls previously paused during source repair were all
restored (50/50) at 2026-12-30 23:33:12 UTC. Existing production preparation was
left running; no checkpoints, jobs or source errors were forcibly cleared.

Deployment observation at **2026-12-31 00:09:33 UTC**: both application and Horizon
checkouts contain `5c1c7c98`; the normal deployment recorded the new migration,
and PostgreSQL reports `nhl_prepared_component_hash_lookup` valid. No manual
migration command was issued. Today's last saved-input probe remained **0/5
ready**. Current reference `3815` retains cursor **450 / 3,936**, waiting for
source verification of game `2023020473` (pending since 00:05:23 UTC). This is an
observed source wait, not proof that the new historical write path has stalled
or that today's preparation is ready. No elapsed-time improvement is certified
while that source wait remains active.
