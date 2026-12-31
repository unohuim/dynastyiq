# Pregame source interpretation corrections

## Verified summary-only recovery

Live PostgreSQL observations showed repair transactions still regenerating unit
links after roughly three minutes for saved-total discrepancies. Fresh unit
audits pass for most of those games. The repair owner now has a narrow
summary-only branch: on_ice must be a real failure without unknown history, and
fresh units, shot facts and individual summaries must all be complete/pass with
no blocked, unknown or contradictory evidence. Units must contain real records.
The existing unit audit already performs the same physical graph and exposure
checks as on_ice before the latter compares saved totals; no message parsing
or weaker grade is introduced.

The existing summary calculator and canonical game-summary validation run in
one transaction, retaining game ownership, source notifications and all final
quality checks. Raw PBP/shifts, physical unit intervals and event links stay
untouched. Other findings retain full rebuilding. Processing version 9 reflects
the actual repair-path change, not documentation or a quality override.

Coverage matrix: confirmed admin repair POST -> real summary DB correction ->
authenticated health GET; unchanged native input/interval/link rows; ten
unsafe prerequisite cases retain full repair; validator failure rolls back the
real calculated total and cannot publish success. Endpoint/verb auth/scope
requirements retain existing guest/unauthorised/super-admin and shared-inventory tests on the same repair
and read endpoints; no new route, scope or frontend component is introduced.
Requirements: fresh structural proof, shared calculator, unchanged native
records, atomic validation, final independent grades and retained fallback.
The initial focused eleven-case run passes (59 assertions); the final
contradictory-proof guard adds one case. The reviewed health/monitor/priority
suites pass 313 cases and retain the same 25 previously established Tier Two
fixture failures, with no new failure. Tier Two health has 174 literal tests /
192 expanded cases. Actual live timing is checked after deployment.

## Known training-source backlog and further expiry endpoints

The broader saved assessment has 3,629 / 3,936 training games passing all four
fact checks. The other 307 include failed and unchecked findings. Under the
approved continuing repair plan, fresh audits precede bounded canonical repair
admissions; passing games, active repairs and unchanged current-version failed
attempts are skipped. No worker count, queue assignment or data flags are changed.
The first two waves yielded 13 games passing all four checks, with MTL/TBL
retaining its real endpoint conflict until the interpretation is corrected.

PIT/CAR `2025021018` exposed an exact (not one-second-late) five-on-three expiry
goal followed by another independently named minor. The goal and immediate
five-on-four faceoff identify the first expiry; the later minor, its named
five-on-three faceoff and normal play prove that the second clock continued.
MTL/TBL `2025021180` contains that exact-expiry pattern plus a named shorthanded
empty-net goal at another terminal minor expiry. Its immediate named five-on-five
faceoff confirms the ending event without extending exposure. Fresh NHL landing
responses confirm PP for goals 969 (PIT/CAR) and 416 (MTL/TBL), and SH for MTL/TBL
goal 1201. Original timestamps, durations, roster identities and shifts remain
unchanged; no player is manufactured or removed. Repair processing version 8
allows canonical reassessment after the interpreter change.

Coverage: both home/away cases, 22 unsupported intervening-assessment variants,
12 unsupported shorthanded goal variants, unchanged input objects and subsequent
expiry boundaries, and frozen full-game replays of every non-shootout attempt,
goal and faceoff. No endpoint or frontend changes: auth/scope and frontend
matrices are inapplicable. The focused source/timeline run passes 333 cases.
The wider ten-suite run passes 1,288 cases with the same six previously
established game-validation/on-ice fixture failures. Requirements to preserve
clocks, preserve remaining minors, require bounded named evidence and reject
unsupported sequences are satisfied by these regressions. Per-file counts:
source interpretation 76 literal / 109 expanded; penalty timeline 82 literal /
224 expanded. Both exceed the required twenty tests; no new test file is added.

## Final CBJ/NJD source boundary

At 15:00 UTC, all 3,936 collected training contributions were retained and
source verification had cleared 3,935 games. The remaining game, CBJ/NJD
`2025020406`, has a P2 01:28 goal officially marked EV by the NHL landing,
PL and GS reports. All three retain the preceding NJD minor at P1 19:27.
The same-clock four-on-four faceoff and next five-on-four shot identify the
one-second rounded boundary. The canonical timeline now records a bounded
derived expiry adjustment, retaining raw timestamps, player intervals and
total ice time. Only the derived strength boundary moves one second; the
EV goal never releases the later CBJ minor. Repair processing version 7 lets
a previously stopped repair reassess the changed interpreter normally.

Regression coverage: frozen full-game replay (every attempt, goal and faceoff),
both home/away orientations, unchanged source objects and later minor expiry,
and 25 missing/conflicting evidence variants. Existing penalty interpretations
remain exercised. The reviewed ten-suite run has 1,248 passing cases and the
same six previously established fixture failures (four game-validation and two
on-ice-stat tests). The focused frozen-source/timeline pair passes all 293 cases.
Per-file test counts: source interpretation 74 literal / 107 expanded; penalty
timeline 78 literal / 186 expanded; Tier Two health 171 literal / 180 expanded.
No HTTP endpoint or frontend changes; auth/scope and frontend
matrices are inapplicable to this timeline change.

The Tier Two health test fixture now wraps its configured database manager
just as Tier One does. It exposes 155 passing and 25 failing existing cases;
comparison with the prior production class yields the same 25 failures.
These are not represented as passing checks or new timeline regressions.

## Source-verification delivery handoff

The user approved a continuing bounded production repair plan, then explicitly
authorised all required work to bring Pregame current and accurate. This includes
new verified historical blockers, canonical source/fact recovery and existing
Pregame preparation requests, while preserving retained work, saved predictions
and actual source/quality evidence. It does not require prediction-engine runs,
manual statistical-row edits, migrations, queue moves or worker changes.

At 14:31:58 UTC the seven approved shift refreshes were queued using existing
source admissions. SJS/STL `2024020312` then exposed the same misplaced-shift
pattern for Kostin: 39 seconds at the wrong point in P3, with matching official
total. Its frozen replay passes the existing corrected importer; its canonical
source refresh was admitted at 14:36:59 UTC under the continuing approval.
By 14:43:30 UTC, all 11 listed historical games pass their saved fact checks.
The retained build still has all 3,936 collected contributions.

Final source verification exposed a separate checker lifecycle bug. Both Tier
One and Tier Two could complete a delivery without running its callback when a
source/dataset execution lock was busy, leaving the current lease unserved until
expiry. Both now distinguish whether the callback executed: contention retains
the delivery for ordinary one-second queue release, while an executed callback
still terminates paused, superseded or completed work normally. No new lock,
status, job, queue, data assertion or repair-version bump is introduced.

The Tier One monitoring test fixture also needed to wrap its already configured
database manager instead of constructing a partial mock with no application.
That fixture correction lets the real lock test execute; it does not alter
production database behavior.

Coverage matrix: source contention -> unchanged queued claim/no false checked
state -> queue release(1) -> lock release -> real check -> authenticated health
read; Tier Two contention -> queue release(1) with unchanged claim and no false
check; existing monitoring controls, stale-token fencing, source priorities,
authorisation, pause/resume and repair-attempt contracts remain exercised.
No frontend component or public API changes. Auth/scope is retained through
existing GET/PUT monitoring tests; the new positive health read is in `retains
the current delivery and claim when the source execution lock is busy`.

Requirements: retain busy deliveries, preserve claims/cursors, make no false
quality/worker claims, retain actual stop conditions, keep normal queue routing,
and document the lifecycle contract. All are covered. Production readiness is
measured independently after deployment.

The two Tier One contention cases fail against the pre-change production class
(false continuation and absent queue release), then pass with the fix. Combined
Tier One monitoring and prepared source priority suites pass **146 cases / 397
assertions**. `NhlTierOneMonitoringTest.php` has 72 literal tests;
`NhlPreparedSourceRepairPriorityTest.php` has 64 literal tests. Both exceed the
minimum test count. The additional
Kostin source case also passes; its eight-case importer selection passes all
cases. No full CI, frontend build or migration was run.

Commands use the same isolated Pest environment recorded below:
`tests/Feature/NhlTierOneMonitoringTest.php tests/Feature/NhlPreparedSourceRepairPriorityTest.php
--log-junit=/tmp/diq-source-lock-checked.xml --compact`; the pre-change bootstrap
run uses `/tmp/diq-source-lock-baseline-bootstrap.php` and the contention filter.
Tier Two's pre-change checker is independently replayed with
`/tmp/diq-tier-two-lock-baseline-bootstrap.php` and its new contention test.

Current pregame requests include the five tracked December 30 games and all eight
December 31 games via existing coalesced urgent preparation. Saved predictions
were not rerun. Exact incomplete source checks were prioritised with the existing
`requestPreparedSources(5369)` entrypoint; no passing flags or pending tokens
were manually changed.

## Ten remaining historical source blockers

The user authorised investigation, scoped code fixes/tests/pushes and monitoring
until Pregame is ready. Separately, the user approved seven concrete production
shift-source repairs after passing code checks/deployment: `2023020132`,
`2025020751`, `2025021003`, `2025021163`, `2025021200`, `2025021206`,
`2025021280`. Use existing source repair admissions/imports and workers, skip
passing or active games, preserve retained build 5369 and let existing checks,
affected fact recovery and Pregame continuations advance. No manual shift-row
editing, run reset, queue relocation or worker change is authorised.

Fresh read-only snapshots and official TV/TH reports distinguish these causes:

- Seven games have stale or incorrectly selected source intervals. Matching game
  TOI does not imply correct period placement. All independently reported target
  intervals exist in fresh NHL API candidates. Canonical replay corrects the
  seven affected player timelines; full CHI/EDM replay also matches every player
  interval and all 40 official totals. Jarry’s extra late goalie interval exposed
  a missing report-consultation condition when no alternative was filtered but
  the remaining total still disagreed with the boxscore. Fresh CHI/EDM source
  data already contains its corrected timeline and needs no invented report
  reconciliation status.
- CAR/BOS has two different same-clock attempts and differing report rosters.
  Consumed source-row order cannot prove which shot belongs to which roster.
  Linking now declines that selection, matching existing verification policy,
  and retains native intervals. Identical complete rosters still support both
  events. No event is deleted or duplicate-collapsed.
- ANA/WPG has unsupported non-actor players listed on a goal. Existing whole-shift
  absence proof can exclude them while preserving original report, scorer,
  assists, goalies, all exposure and native accounting. Named actors remain
  protected; no replacement roster is fabricated.
- BOS/NYI’s ordinary empty-net attempt falls at one named minor’s exact expiry.
  Stable empty-net evidence and the first following ordinary goal prove the
  returned opposing skater. Only that event retains preceding PP/PK; timed
  exposure becomes EV at the unchanged expiry second.

Production files: `ConnectEventsToUnitShifts.php`, `ImportNhlShifts.php`,
`NhlEventRosterAttribution.php`, `NhlPenaltyTimeline.php`, `NhlTierOneHealth.php`,
`NhlTierTwoFactHealth.php`. Existing explicit source admission recognises both
legacy and current finding wording without relabelling healthy Tier One evidence.
Processing version 6 permits existing enabled derived repair reconsideration.
No schema, dependency, route, permission, queue, UI or prediction formula change.
Canonical source/import/penalty/attribution YAML, enums and derived inventory
are updated.

| Coverage | Status | Evidence |
| --- | --- | --- |
| Normalization and persistence | COVERED | Seven frozen official-source importer replays -> DB intervals -> summary TOI; full CHI/EDM matches every independent interval and official total. |
| Event attribution/read | COVERED | Two source-shaped repeated shots -> canonical linking/verification -> saved summaries -> independent player-counter and fact-audit readers; identical and differing rosters covered. Existing authenticated HTTP finding test retained. |
| Goal absence | COVERED | Frozen ANA/WPG goal, raw intervals, official totals and reports -> capture -> independent saved exclusion reader; scorer and assists cannot be excluded. Original report/shift rows asserted unchanged. |
| Penalty expiry | COVERED | Recorded complete timeline preserves attempt PP and original source; exposure before/after boundary asserted. Missing name, shooter, confirmation, returned skater, changed goalie mask, late attempt and goal-at-endpoint reject proof. Existing timeline/strength/roster suites retain other interpretations. |
| Source admission | COVERED | Both current saved finding phrasings -> existing canonical repair job; old scope, staleness, prerequisite and active-game guards remain exercised. |
| Queue lifecycle | COVERED for retained contract | Prepared source repair/attempt and prepared-input suites; no new job class or queue operation. |
| Request/auth | Not changed | No new HTTP endpoint/verb. Existing admission scope/identity guards and direct method tests retained; no permission bypass introduced. |
| Frontend checklist | Not applicable | No component, state, motion or DOM change. |

Requirements: (1) preserve original source clocks and identities; (2) select only
source-supported real intervals; (3) retain normal source/derived ownership and
quality gates; (4) protect scoring actors and actual exposure; (5) preserve
unknown rule/source semantics outside bounded evidence; (6) preserve retained
Pregame work; (7) document and test the changes. All seven are satisfied by the
code/replays. Production readiness is measured separately, not inferred from
these tests or a completed job.

Per-file counts: `NhlSourceInterpretationRegressionTest.php` has 73 literal tests /
105 expanded cases; `NhlEventRosterAttributionTest.php` has 62 literal tests /
81 expanded cases. Both exceed the minimum. The 10-suite command recorded in
the prior section, with `--log-junit=/tmp/diq-ten-reviewed.xml --compact`, has
**1,218 passing cases, the identical six pre-existing failures and 3,510
assertions**. Both modified suites pass all 186 cases. Separate
`NhlTierOneHealthTest.php` has 134 passes, the same two existing unused-goalie
fixture failures and 433 assertions. The known failures are not claimed green.

Initial seven-player replay setup accidentally included all game API players
beside only one seeded identity and was corrected to isolate that player's
provider rows. Initial Jarry replay exposed the real missing total-mismatch
report-consultation condition; the fixed canonical importer passes. The fresh
CHI/EDM API already matches its report, so its test correctly expects no
unnecessary reconciliation-status row. A separate whole-game replay checks
all players and independent intervals rather than relying on that isolated case.

PHP syntax, fixture JSON, canonical YAML and Git whitespace checks pass.
No full CI, frontend build or migration is run. Production admissions follow
only the separately approved seven-game plan and are recorded after execution.

## Approved unsupported-player exclusion follow-up

The user approved excluding O’Brien’s unsupported event entry after verifying
that no participant is missing total ice time. This supersedes the earlier
ARI/NSH unresolved outcome below, only for this bounded source condition.

Files: `NhlEventRosterAttribution.php` captures and validates absence proof;
`VerifyNhlHtmlPlayByPlay.php` invokes it during canonical processing;
`NhlTierTwoFactAudit.php` suppresses only the proven unsupported-entry finding;
`NhlTierTwoFactHealth.php` advances processing version to 5. Canonical import,
attribution and health YAML, internal metadata enums and the derived inventory
are updated. No migration, dependency, queue, prediction formula, route, UI or
public API contract change.

The original NHL report, all raw shifts and every player’s ice time are retained.
The native interval path continues attributing the unsupported team’s events;
the shortened source roster is not certified as a counted override. No replacement
player, extra seconds or synthetic unit is created. The original source mismatch
remains available for review independently of derived quality.

| Coverage category | Status | Evidence |
| --- | --- | --- |
| A: validation/scope | COVERED | Foreign-game report/timeline rejection; actor and boundary rejection; all-participant official-total gate. Existing endpoint permissions are unchanged. |
| B: normalization | COVERED | Canonical verification captures whole-timeline absence; same-duration shifted intervals cannot prove it. |
| C: persistence | COVERED | Original metadata, raw shifts and timestamps preserved; saved proof read independently; changed raw/official/event/report evidence invalidates proof; unchanged capture avoids event writes despite object-key order. |
| D/E: read contract | COVERED | Canonical verification -> summation -> independent audit -> saved publication -> authenticated admin facts GET returns pass and no issues. |
| F: lifecycle | COVERED for retained contract | Existing prepared source repair/attempt suites; only processing-version change, no new queue or worker operation. |
| G: frontend | Not applicable | No frontend production or component change. |
| Recorded source | COVERED | Frozen actual ARI/NSH event, 40 boxscore identities/totals and 786 raw/independent intervals produce exclusion only for NHL ID 8477070. Tests make no live provider requests. |
| Retained blockers | COVERED | A conflicting interior participant still fails; unsupported event links remain checked; named actors and goalies cannot be excluded. |
| Concurrency | COVERED | Raw, boxscore or report-source changes during capture throw before publishing proof. |

Requirements checklist:
1. SATISFIED — disregard only a source-supported absent skater entry.
2. SATISFIED — every recorded participant’s official ice time must match nonoverlapping raw intervals; the excluded skater’s whole independent timeline must also match.
3. SATISFIED — preserve original sources, exposure, normal identities and native attribution; invent no replacement.
4. SATISFIED — exclude no event actor, goalie, touching-boundary participant, goal/penalty participant, shootout or penalty-shot participant.
5. SATISFIED — retain all other structural, counter, interior and exposure checks.
6. SATISFIED — audit reads never fetch reports or publish proof; stale evidence grants no exclusion.
7. SATISFIED — canonical documentation and regression coverage reflect the approved rule.

Auth/scope matrix: no endpoint/verb permissions changed. The authenticated
super-admin GET is exercised by `canonical verification excludes the unsupported
report entry and the independent fact check passes`; existing guest/non-admin
and foreign-inventory rules remain in `NhlTierTwoFactHealthTest.php`. No new
admission route exists. Frontend component checklist: not applicable.

Per-file test counts: `NhlEventRosterAttributionTest.php` has 60 literal tests /
75 expanded cases; `NhlSourceInterpretationRegressionTest.php` has 68 literal
tests / 86 expanded cases. Both exceed the minimum. The final ten-suite run
has **1,193 passing cases, six failures and 3,408 assertions**. Exact failing
class/name pairs match the previous six-failure baseline. The two modified
suites pass all 161 cases. PHP syntax, fixture JSON, canonical YAML and Git
whitespace checks pass.

Commands actually run use `APP_ENV=testing DB_CONNECTION=sqlite
DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d
memory_limit=768M vendor/bin/pest`:

- Both modified feature suites, timeline and penalty-roster unit suites,
  `NhlGameValidationTest`, `NhlStrengthOnIceStatsTest`,
  `NhlPreparedSourceRepairPriorityTest`, `NhlPreparedPredictionInputsTest`,
  `NhlPregameEngineInputsTest`, `NhlCustomGamePredictionTest` with
  `--log-junit=/tmp/diq-absence-final-wide.xml --compact`.
- Separate `NhlTierTwoFactHealthTest.php` with
  `--log-junit=/tmp/diq-absence-health-alone.xml --compact`; repeated against
  the pre-change service bootstrap with `--bootstrap=/tmp/diq-absence-baseline-bootstrap.php`
  and `--log-junit=/tmp/diq-absence-health-baseline.xml --compact`.


Initial new fixture runs exposed missing required shift fields and an eager
callable-dataset mistake; both test setup problems were corrected. The positive
audit also caught a fixture’s independent interior-participant conflict; that
fixture was corrected to represent a boundary, and a separate negative test
preserves rejection of a real interior conflict. No production rule was relaxed
to make those fixtures pass.

The additional unchanged Tier Two health suite has 180 cases: 32 pass and 148
fail with an existing database-manager fixture error. An isolated bootstrap
loading the pre-change versions of all four touched production services produces
exactly the same 148 failing class/name pairs. These are not claimed passing.

No full CI, frontend build, migration, manual production repair, source edit,
cache change or worker operation was run. Existing enabled automatic repairs
handle processing version 5 after normal deployment.

Read-only production verification at 2026-12-31 07:23:58 UTC, after normal
deployment of `d5e7e608` and the existing automatic repair: event 176 has exclusion
`8477070`, its original report still lists O’Brien, and the independent on-ice
audit returns complete/pass with no issues. The stored unit check also passes.
Other games retain their own findings; this does not certify overall Pregame
readiness or waive their source conflicts.

## Corroborated manpower and team-isolated roster follow-up

This approved follow-up supersedes the earlier MIN/DET unresolved outcome below.
Fresh read-only NHL evidence confirms MIN/DET `2024020894` has five Minnesota
skaters versus four Detroit skaters at attempts 1071 and 1074, with both goalies.
The numerical situation remains `1551`; the named penalty runs 13:51–14:43.
Both independent TV/TH reports and stored raw intervals support PP. No goal
termination or extra ice time is invented.

ARI/NSH `2023020218` remains a failed source-roster check: the NHL event report
places Liam O’Brien on ice outside his raw and independently reported shifts.
Nashville’s supported ending units can now be selected independently; an invalid
Arizona roster no longer discards valid Nashville evidence. The whole counted
roster override still requires both teams. Unknown-strength boundary evidence
retains its previous conservative candidate set.

Processing captures optional `raw_manpower_v1` evidence through the existing
canonical penalty timeline. Independent shot-fact rebuilding uses that same
entrypoint. Read-only inspection validates saved proof without provider calls or
writes. Processing version 4 permits existing enabled monitors to reconsider
failed repairs. No manual production repair was admitted for either game.

Read-only production verification at 2026-12-31 06:56 UTC, after normal deployment
of `67176db3` and existing automatic repairs: MIN/DET passes all four saved Tier
Two datasets; attempts 1071 and 1074 persist PP/pass with corroboration while
original situation `1551` is retained. ARI/NSH has only the unsupported O’Brien
report entry remaining; Nashville’s previous missing-link findings are gone.
The retained Pregame reference build still waits on source verification and
other source conflicts. Overall Pregame readiness is not certified.

| Requirement | Coverage and result |
| --- | --- |
| Supported PP correction | Frozen provider-shaped PBP, raw intervals, both reports and game-time identities -> canonical processing -> saved proof -> independently loaded timeline. |
| Actual saved facts | Unit building, shot facts, links, summaries and independent player-counter reader retain PP attribution; original situation field unchanged. Independent shot-fact-only path covered. |
| Incomplete or stale evidence | Missing/wrong report identity, digest, game, actor, raw interval, source fingerprint, empty net and touching boundary reject correction. |
| Concurrent source change | Raw shifts, actor identity and penalty changes during acquisition throw before proof publication. |
| Storage representation | JSON object key order and observation clocks are irrelevant; scalar type and participant interval changes remain invalid. |
| Valid team isolation | Native ending units and player counters survive an unsupported opposing roster; explicit source-conflict finding remains failed. |
| Existing interpretations | Delayed penalties, expiry, goals, empty nets, penalty shots, goalie and cross-period behavior exercised by retained suites. Unknown boundary regression detected and corrected before final run. |
| Auth/scope matrix | No routes, permissions or public API changed. Foreign-game processing/proof/report inputs rejected. |
| Frontend checklist | Not applicable: no UI or frontend state changes. |

Requirements checklist: supported source correction, raw-field preservation,
canonical processing reuse, read-only inspection, stale-proof rejection,
team-isolated evidence, retained unknown-strength behavior and canonical
contract documentation are covered. Arizona’s contradictory roster remains
unresolved; this is not a certificate of game quality or overall Pregame readiness.
No migration, table, dependency, queue, prediction formula or public API change.

Per-file counts: `NhlSourceInterpretationRegressionTest.php` has 67 literal tests
and 85 expanded cases; `NhlEventRosterAttributionTest.php` has 47 literal tests
and 48 expanded cases. Both exceed the minimum test-file count. Frozen fixtures,
isolated SQLite/cache and fake provider readers avoid live test dependencies.

The final combined ten-suite run has **1,165 passing cases, six failing cases and
3,355 assertions**. Exact failing class/name pairs match the previous baseline:
four existing PBP import fixtures in `NhlGameValidationTest` and two existing
mock/foreign-key fixtures in `NhlStrengthOnIceStatsTest`. They are not claimed
passing. The four changed/timeline/roster suites account for 342 passing cases.
An earlier wider run caught one extra unknown-boundary regression; the corrected
rerun returns to exactly the baseline six failures.

Command actually run (also rerun after final guard edits):

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=768M vendor/bin/pest tests/Feature/NhlSourceInterpretationRegressionTest.php tests/Feature/NhlEventRosterAttributionTest.php tests/Unit/NhlPenaltyTimelineTest.php tests/Unit/NhlPenaltyRosterExposureTest.php tests/Feature/NhlGameValidationTest.php tests/Feature/NhlStrengthOnIceStatsTest.php tests/Feature/NhlPreparedSourceRepairPriorityTest.php tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlCustomGamePredictionTest.php --compact
```

PHP syntax, canonical YAML parsing, fixture JSON parsing and Git whitespace
validation are checked before push. No full CI, frontend build, migration,
production test execution, manual import/repair, worker operation or monitor
configuration change is included.

## Earlier recorded stages

The outcomes, requirements and counts below describe earlier commits, before
this follow-up supplied independent manpower evidence and per-team selection.

## Terminal regulation-game expiry follow-up

Fresh NHL PBP for WSH at EDM `2024020754` records Ekholm's ordinary missed
shot at 19:59 as six-on-four with Edmonton's net empty. Carlson's named minor
expires at that exact integer second. The immediately adjacent period-end and
game-end records both show six-on-five with the same empty net at 20:00.
The canonical timeline now accepts only that bounded endpoint proof. Timed
exposure still expires at 19:59; no goal release, source clock or goalie
substitution is inferred. Missing/conflicting markers, unnamed penalties,
intervening plays and goals remain unconfirmed. Existing `expiry_endpoint`
metadata and the shared exposure reader are reused. Processing version 3 lets
existing monitors reconsider prior failed repairs using the corrected code.

Coverage matrix: recorded source -> timeline -> unchanged source assertions;
canonical persistence -> independently loaded row -> shared exposure reader;
home/away symmetry; rejection of missing final markers, conflicting populations,
goalie substitution, unnamed penalty, intervening play and goal. The existing
timeline/roster/strength suites exercise delayed penalties, goalie pulls,
penalty shots, penalty expiry and event attribution. No route/auth/scope or
frontend changes; corresponding matrices and component checks are not applicable.
Requirements are satisfied for this endpoint and retained exposure boundary;
MIN/DET and ARI/NSH contradictions remain unresolved and visible.

The modified source regression file has **44 literal tests / 50 expanded cases**.
Before implementation the targeted selection had two failing regressions and
five passing rejection cases. After implementation four focused suites pass
**322 cases / 571 assertions**. Adding event-roster and strength integration
suites produces **496 passing cases and two failures / 1,060 assertions**;
the exact two failures match the previously recorded mock/foreign-key baseline
in `NhlStrengthOnIceStatsTest`. No new integration failure was introduced.
The initial test invocation exposed one incorrect test call to `at`; it was
corrected to its public two-argument contract before the passing rerun.

Local command: `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory:
CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=768M vendor/bin/pest
tests/Feature/NhlSourceInterpretationRegressionTest.php
tests/Unit/NhlPenaltyTimelineTest.php tests/Unit/NhlPenaltyRosterExposureTest.php
tests/Feature/NhlPreparedSourceRepairPriorityTest.php
tests/Feature/NhlEventRosterAttributionTest.php
tests/Feature/NhlStrengthOnIceStatsTest.php --compact`.
No migration or worker operation is required. No manual production repair was
admitted for this game; existing monitoring handles the updated implementation.

## Scope and files

- `app/Services/ImportNhlShifts.php`: choose a whole independently witnessed player timeline from existing API candidates instead of an arbitrary duration-matching alternative.
- `app/Services/ImportNhlHtmlToiShifts.php`: read existing TV/TH report format without importing or publishing; return content identities with parsed rows.
- `app/Services/NhlPenaltyTimeline.php`: bounded exact-expiry evidence for a named terminal major, a delayed-call confirmation and a paired regulation-period transition; independently witnessed terminal-minor release beside a continuing double-minor.
- `app/Services/NhlTierTwoFactHealth.php`: processing version 2 permits the existing automatic attempt guard to reconsider changed canonical processing.
- `tests/Feature/NhlSourceInterpretationRegressionTest.php`: recorded-source replays, canonical import/persistence, parser integration and rejection cases.
- `tests/Unit/NhlPenaltyTimelineTest.php`: exact terminal-major exclusion now tests missing identity; a supported named terminal major is covered by the recorded regression.
- `tests/Fixtures/nhl-source-reconciliation.json`: fixed factual NHL API and report evidence fetched read-only on December 31, 2026. Tests never request it remotely.
- Canonical authority updates: `docs/architecture/imports/NhlGameDataImportServices.yaml`, `docs/architecture/imports/NhlPenaltyTimeline.yaml`, `docs/ENUMS.md`; derived summary in `docs/ARCHITECTURE_INVENTORY.md`.

No migration, table, dependency, public API, queue, authorization, UI or prediction formula change.

## Recorded outcomes and limits

| Game | Correction or retained finding |
| --- | --- |
| 2023021013 CGY at FLA | Tkachuk: TV/TH identifies which same-duration shift to retain. |
| 2023020667 BOS at STL | Geekie: retain the witnessed faceoff shift. |
| 2025020287 BUF at DET | Chiarot: retain the witnessed interval beginning at 08:22. |
| 2024021073 BUF at BOS | Zacha: retain the witnessed first interval. |
| 2025021215 WPG at CBJ | Hellebuyck: choose the full final-period API alternative matching the report and official total. |
| 2025021042 EDM at STL | Parayko: choose the report-supported later interval, avoiding unreported participation. |
| 2025020594 MIN at WPG | Namestnikov: choose the report-supported interval ending before the late goal. |
| 2023020113 BUF at NJD | Event 509: source-supported terminal-major expiry; exposure still ends at its integer boundary. |
| 2023020606 FLA at COL | Goal 909: immediate faceoff and next play uniquely support terminal-minor release; the double-minor continues. |
| 2024020671 OTT at PIT | Event 551: a delayed-call signal confirms the post-expiry state without assessing that pending penalty. |
| 2025020846 WSH at DET | Event 355: paired period markers and the next named opening faceoff confirm the expiry state. |
| 2024020894 MIN at DET | UNRESOLVED: recorded assessments imply PP where the event report says EV. Keep unknown quality; do not invent a goal termination. |

ARI at NSH `2023020218` remains a separate unresolved NHL event-roster versus shift-report conflict. No rule is added to waive it. BUF at DAL `2025020628` needs its previously identified source refresh; no manual production operation was performed. VGK at NYR `2025020458` was waiting on fresh source verification rather than a failed Tier Two check at investigation time.

These are local replay outcomes, not certificates that production games have been repaired. Shift-selection corrections require the existing canonical shift import (then dependent facts). An on-ice-only rebuild cannot recover intervals already removed from stored shifts. Existing automation retains its control, import ownership and quality gates. This code approval does not authorize manual production imports or repairs.

## Minimum coverage matrix

| Category | Status | Evidence |
| --- | --- | --- |
| A — request validation/auth | Not applicable | No endpoint, permission or admission change. Existing route contracts remain under their existing suites. |
| B — normalization | COVERED | Seven named recorded shift tests; foreign game/team, interval, duration, duplicate and incomplete report rejection. |
| C — persistence | COVERED | Canonical shift import asserts exact saved intervals and official totals; repeated import; persisted goal release; persisted major-expiry evidence read by the existing exposure reader. |
| D/E — public API / HTTP reads | Not applicable | No response fields or HTTP read implementation changed. Provider-shaped input -> canonical service -> DB -> independent saved-row reader is exercised. |
| F — queue lifecycle | COVERED for retained contract | Existing 49-case prepared source priority/attempt-guard suite; no queue implementation change beyond processing version. |
| G — frontend | Not applicable | No frontend files, state, motion or DOM change. |
| Penalty rule preservation | COVERED | Existing timeline, penalty-roster, event-roster, strength and validation suites; unknown MIN/DET remains unknown. |
| Incomplete evidence | COVERED | Missing next-period marker, missing faceoff identity, empty-net confirmation and malformed report rejection. |
| Prediction boundary | COVERED | Existing prepared-input, engine-input and adopted calculator suites. No input calculation moved into prediction requests. |

## Requirements checklist

1. SATISFIED — seven supported shift alternatives use independent interval evidence plus official totals; no synthetic exposure.
2. SATISFIED — four supported penalty corrections require bounded identity/clock/numerical proof.
3. SATISFIED — preserve delayed-call EV, empty-net, goal release, goalie and cross-period protections outside supported evidence.
4. SATISFIED — keep unresolved source contradictions visible; preserve original provider clocks and numerical fields.
5. SATISFIED — document optional internal evidence and processing version in canonical authority.
6. SATISFIED — source imports, derived rebuilding, checks and prediction calculation retain their separate responsibilities.
7. UNSATISFIED — a justified reconciliation for MIN/DET remains outstanding. The replay explicitly asserts unknown quality rather than manufacturing a pass. This change does not resolve all historical blockers.

## Authorization and frontend checklists

Endpoint × verb auth/scope: not applicable; no route/controller/policy or scope is changed. Source scope is exercised by `rejects another games report evidence`, `rejects another teams report evidence`, and `does not manufacture an interval absent from the API candidates`.

Frontend component checklist: not applicable. No frontend production build was necessary or run.

## Test counts and execution

- New feature file: **28 literal tests / 28 cases**.
- Modified timeline file: **76 literal tests / 159 expanded cases**.
- Both meet the minimum file count. Frozen time, isolated SQLite/cache, fake bus and fake provider input prevent live dependencies; there are no global test helpers.
- The seven shift regressions all fail against the original importer loaded through an isolated temporary PHPUnit bootstrap; all pass with this change.
- Initial recorded penalty replays exposed all five disagreements. Four now pass; MIN/DET remains explicitly unknown.
- Before changes: relevant import/strength/penalty/event-roster suites had **579 passing cases and six failures**.
- Final combined ten-suite run: **1,079 passing cases, six failures, 3,192 assertions**. Exact failing class/name pairs match the baseline; no additional failures.
- The new source tests plus timeline suite pass **187 cases / 344 assertions** independently.
- Baseline failures: four existing incomplete PBP import fixtures in `NhlGameValidationTest`; two existing mock/foreign-key fixture failures in `NhlStrengthOnIceStatsTest`. These are not waived or claimed green.
- PHP syntax, canonical YAML parsing, fixture JSON parsing and Git whitespace validation were run.
- No full CI, frontend build, migration, production test execution, manual import/repair, source flag clearing or worker operation was run.

Combined local command:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=768M vendor/bin/pest tests/Feature/NhlSourceInterpretationRegressionTest.php tests/Unit/NhlPenaltyTimelineTest.php tests/Unit/NhlPenaltyRosterExposureTest.php tests/Feature/NhlGameValidationTest.php tests/Feature/NhlEventRosterAttributionTest.php tests/Feature/NhlStrengthOnIceStatsTest.php tests/Feature/NhlPreparedSourceRepairPriorityTest.php tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlCustomGamePredictionTest.php --compact
```

## Explicit shift-conflict refresh follow-up

The user authorized ongoing investigation, supported code changes/checks/pushes
and the previously proposed eight-game source refresh plan. Manual production
admissions remain limited to those eight games; already-passing games are skipped.
The active five-game target remains December 30 even though the clock crossed
Toronto midnight. No unrelated prediction run, migration, worker operation or
monitor-setting change is included.

`NhlTierOneHealth.refreshShiftConflict` reuses the existing source repair job and
its game lock. Only an exact completed regular-season scope with recent failed
Tier Two raw-shift evidence qualifies. The new entrypoint is internal: no HTTP
parameter or permission changes. Ordinary healthy-source repair remains rejected,
and passing Tier One evidence is retained. Duplicate requests coalesce; stale or
future evidence, unrelated counters, blocked prerequisites and active imports are
rejected. Worker execution marks source dependencies changed, imports shifts,
rechecks sources and asks existing Tier Two admission for a graph rebuild only if
its fresh finding needs one. No fabricated source finding is published.

Coverage: direct admission -> existing queued job assertion -> retained prepared
source read; worker source-import dispatch -> fresh fact audit -> conditional
canonical graph admission. Existing route auth/scope is unchanged; frontend N/A.
The new test file now has 35 literal tests / 40 expanded cases. Both changed test
files remain above the minimum test count. This follow-up's Tier One baseline had
134 passing cases and two existing failures; the source-regression plus Tier One
run has 174 passing cases and exactly the same two failures (536 assertions).
PHP syntax and YAML/whitespace checks were run before push.

## Full-game goal corroboration and terminal overtime expiry

The NYI/LAK `2025020982` official GS and PL goal rosters agree with all skater
scoring and plus/minus totals, while raw shifts and independent TV/TH reports
agree on measured intervals and every participant TOI total. The conflict is
counted goal participation versus rounded shift clocks. Canonical capture now
binds this complete evidence before accepting a disputed ordinary 5v5 EV goal
roster. Real same-period exposure, named scorer/opposing goalie and known
penalty history remain required. Raw shifts, native links, TOI and original PL
rosters remain unchanged. Recalculation and independent Tier Two audits are
exercised on the frozen full-game graph, twice, with no second fetch or write.
Missing, contradictory, stale or concurrently changed evidence cannot qualify.
This extends the existing event-count attribution abstraction only.

MIN/BUF `2025020754` ends with an overtime PP goal at the exact terminal minor
expiry. Strict same-clock terminal markers corroborate event-only ending
strength; measured exposure still ends at the original expiry. Both owners and
unsupported actors, clock histories, populations and ending markers are tested.
A complete full-game replay protects all other ordinary event strengths.

Derived-only unknown unit classifications can now offer canonical recovery when
source checks and penalty history are known; quality remains unchecked until
fresh final checks pass. The regression exercises the real audit, persisted
finding, authorized repair POST, dispatch and subsequent saved GET. Existing
auth/scope and source-blocker suites are retained. Repair processing version 10
permits an evidence-guarded retry after these implementation changes.

Coverage matrix: goal attribution (valid whole-game proof, 19 rejected capture
variants, 15 invalidated saved proofs, concurrent source fence, JSON key order,
idempotent real summation and independent audits); OT boundary (two owners,
20 unsupported variants, frozen game replay); derived repair eligibility
(unknown quality retained through audit/publication/POST/GET). No routes or
authorization changes; no frontend components. Existing endpoint authorization
coverage remains applicable. Requirements: preserve raw evidence, reject weak
proof, separate event counts from measured exposure, no prediction runs, and
use canonical repairs only.

Executed ten source/engine suites: **1,349 passed, six unchanged baseline fixture
failures** (`/tmp/diq-source-recovery-v10.xml`). Executed health/monitor/priority
suites: **314 passed, 25 unchanged baseline fixture failures**
(`/tmp/diq-health-recovery-v10.xml`). Failed test-name sets match the previously
recorded baselines; no new regression fails. Per-file literal/expanded counts:
- `tests/Feature/NhlEventRosterAttributionTest.php`: 68 / 119.
- `tests/Feature/NhlSourceInterpretationRegressionTest.php`: 77 / 110.
- `tests/Unit/NhlPenaltyTimelineTest.php`: 84 / 246.
- `tests/Feature/NhlTierTwoFactHealthTest.php`: 175 / 193.

## Pulled-goalie populations and named bench-minor clocks

Fresh NHL landing and GS reports confirm OTT/CAR `2024020280` goals 784 and
800 are PP and COL/NYI `2025020430` goal 1116 is EV. EDM/ANA `2024021232`
revealed a unique stacked minor at a named faceoff with the opposing net empty;
complete numerical populations now select the same unique clock as ordinary
5v4. OTT/CAR has an explicit provider servedByPlayerId on its bench minor, which
can identify the continuing clock without inventing a committing player.
COL/NYI's named giveaway is at exact minor expiry, followed three seconds later
by the opposing named EV empty-net goal. BUF/SJS `2024020331` retains five
skaters and an empty net on its final-second restart; both final markers confirm
that population. Bounded event proofs preserve original exposure boundaries.

Coverage matrix: four frozen whole-game replays of every ordinary event; both
home/away stacked-minor, bench-server, turnover-expiry and final-restart cases;
six invalid bench identities, ten invalid turnover proofs and 19 invalid final
restart cases. Existing unknown assessments and actual outstanding minors remain
protected. No endpoints, authorization or frontend behavior changed. Local
focused run: **403 passed / 2,274 assertions**. Wider ten-suite run: **1,396
passed, the same six baseline fixture failures** (`/tmp/diq-source-recovery-v11.xml`).
Changed test files contain 91 literal / 289 expanded timeline cases and 78 literal
/ 114 expanded source-regression cases. Repair processing version 11 permits
canonical reassessment with corrected interpretation.

Operational observation: readings during in-flight repairs are provisional;
only final independent checks certify a repair. New admissions pause locally
during deployment until the normal deployment restarts Horizon, so an older
in-flight worker does not consume a newly admitted implementation version.
No production worker operation or configuration change is performed.

## Unused-goalie artifacts and zero-counter terminal annotations

MTL/VAN `2023021106` contains an 86-second shift for the backup despite official
zero TOI/shifts/saves/SA/GA and no independent TV/TH interval. The active same-team
goalie independently occupies that entire interval; every other participant's
whole normalized timeline and TOI matches independent reports and official totals.
Canonical shift import can discard only this independently unsupported artifact
when all those conditions hold and no accepted named event involves the backup.
No minutes are transferred or invented. The official boxscore stays unchanged.
The full-game regression verifies every other player's intervals and every
participant total; seven missing/conflicting evidence variants retain the row.

WSH/WPG `2024021135` has a delayed-penalty annotation at the overtime-winning
goal's final boundary. It contributes no counter. Structural checks still apply,
but that administrative link does not assert post-game goalie exposure. The real
units audit regression retains the link and confirms the game; the existing
counted-shot/no-consensus regression remains unchecked and repairable.
CBJ/NJD `2024021026` adds a named exact-expiry turnover followed by a named
ordinary attempt two seconds later, with the penalized goalie pulled. The event
endpoint retains ending strength while the original expiry and exposure stay put.
Both owners and six invalid corroboration cases are covered alongside five full
game replays of every ordinary event.

Requirements/coverage matrix: preserve all supported measured exposure and
official totals (full-game import regression); retain uncertain source rows
(seven rejected proof variants); keep counted-event exposure checks (existing
regression); inspect terminal administrative graph without inventing exposure
(real units audit); bounded turnover proof (both owners, six invalid variants,
full-game replay). No endpoint, auth/scope or frontend changes. Existing
controller/dispatch/publication regressions continue to apply.

Executed ten-suite source/engine regression: **1,413 passed, six unchanged
baseline failures** (`/tmp/diq-source-recovery-v12-final.xml`). Executed
health/monitor/priority suites: **315 passed, the same 25 baseline failures**.
Tier One health additionally passes 134 tests with two existing fixture failures;
running the same suite against the pre-change shift importer reproduces those
exact two failures. New regressions pass. Per-file literal/expanded counts:
source regression 79/123; penalty timeline 93/297; Tier Two health 176/194.
Repair processing version 12 allows canonical reassessment. No migrations,
source-statistic overrides, prediction reruns or worker changes are involved.

## Source-confirmed empty-net expiry and minor continuation

TBL/ARI `2023020334` has a named faceoff at exact expiry followed by a settled
empty-net ordinary attempt. LAK/BOS `2023020853` has a named attacking-empty-net
PP goal at exact expiry followed by an immediate named settled draw. MTL/EDM
`2024020995` has a stale administrative period-start population, settled by its
immediate same-clock named 5v5 draw after the minor expired. Bounded endpoint
proof preserves every provider clock/code and actual exposure boundary.

PIT/ARI `2023020727` contains the documented equal-skater own-goal on a delayed
penalty: the goal remains PP, but the existing minor continues. NHL Rule 16.2
requires numerical weakness for minor termination. Confirm continuation only
with the same-clock new named minor, named 4v4 draw and named ordinary 4v4 play
before the old expiry. Do not infer continuation from an empty net alone.
Primary rule reference: https://media.nhl.com/site/asset/public/ext/2025-26/2025-26Rules.pdf#page=39

Coverage/requirements matrix: all nine frozen ordinary-event game replays; both
owners for each goal/draw boundary and minor continuation; 22 unsupported
continuation variants; nine unsupported scoring expiry variants; eight unsupported
draw expiry variants; seven unsupported period-start variants. Source clocks,
provider codes, remaining penalties and raw intervals stay unchanged. Existing
missing-source, unknown-history and other boundary regressions retain coverage.
A real repair-dispatch/publication test also proves that a worker records its
actual loaded processing version when the admitted version is newer, so an older
in-flight delivery cannot suppress a later corrected attempt after deployment.
No endpoint/auth-scope or frontend changes.

Executed ten source/engine suites: **1,470 passed, six unchanged baseline fixture
failures** (`/tmp/diq-source-recovery-v13.xml`). Health/monitor/priority suites:
**316 passed, 25 unchanged baseline fixture failures**
(`/tmp/diq-health-recovery-v13-final.xml`). Per-file literal/expanded counts:
source regression 79/127; timeline 101/350; Tier Two health 177/195. Focused
source/timeline run passes all 477 cases. Processing version 13 permits canonical
reassessment; no source-statistic overrides, migrations or worker operations.

## Unique independently supported nonactor replacement

NYI/OTT `2023020302` event 208 reports Sanderson instead of Hamonic. Hamonic
has strict interior exposure at the shot; Sanderson has no touching exposure
and his next interval starts 33 seconds later. All 814 stored intervals match
independent TV/TH reports and every official participant TOI total agrees. The
other reported participants are valid, including the named shooter and goalie.
A bounded one-for-one same-team, same-position-group nonactor correction now
requires that complete evidence. The original report roster remains accessible
through confirmed and unchanged in metadata. Only counted attribution through
load consumes the proof; no native event link, interval, player TOI, source actor
or original roster is rewritten. This extends the existing abstraction.

Coverage/requirements matrix: frozen whole-game capture and counted-roster read;
original source accessor preserved; real combined summation repeated twice;
independent units and on_ice audits pass with original graph/TOI unchanged;
16 invalid capture variants; 12 stale/malformed/history-changed read variants;
concurrent source fencing; JSON-key-order/observation-clock stability and duplicate
capture. Invalid evidence retains the source conflict. Reads fetch nothing,
create no units and dispatch no work. No endpoints, auth/scope or frontend changes.

Executed ten-suite source/engine checks: **1,502 passed, the same six baseline
fixture failures** (`/tmp/diq-source-recovery-v14-final.xml`). Health/monitor/priority:
**316 passed, the same 25 baseline fixture failures**. Failure-name sets were
compared against the prior runs. The event-roster file has 74 literal / 151 expanded
cases, all passing. No migrations or prediction runs; processing version 14
permits canonical reassessment after this counted-attribution correction.

## Solo-goalie SA evidence and regulation-horn hits

NYR/NYI 2023020863 has 32 saves, six GA and 38 opponent SOG, but the
provider goalie aliases report 37 SA. Settled accepted PBP independently
counts 24 EV and 14 PP shots against; every saved/GA split agrees, and
continuous raw goalie exposure covers the whole game. Canonical import
normalizes SA aliases only, retaining bounded original fields and accepted
checkpoint evidence in boxscore source details. Both real boxscore and fantasy
summary imports use the same normalized response. Strict source audits remain.
ANA/DAL 2023020751 also has a named hit exactly at the final regulation horn;
shared PHP/SQL timing selects ending exposure without changing clocks or TOI.

Coverage/requirements: real frozen whole-game contradiction; real repeated
import and strict Tier One audit; 23 rejected missing/contradictory evidence
variants; unchanged raw intervals and non-SA goalie fields; horn-hit ending
selection plus eight unsupported variants; actual SQL/PHP parity at the horn.
No endpoint, authorization, UI, prediction, migration or worker-config changes.

Executed source suite: 161 passed. Remaining nine source/engine suites:
1,376 passed, the same six baseline failures. Health/monitor/priority suites:
316 passed, the same 25 baseline failures. Exact failure-name sets compared
against v14. Artifacts: /tmp/diq-source-v15-final.xml,
/tmp/diq-engine-recovery-v15-final.xml, /tmp/diq-health-recovery-v15.xml.
The initial combined ten-suite run exceeded its local 768 MiB PHP budget;
source and engine groups were then run separately successfully within their
respective process budgets. Processing version 15 permits canonical repair.

## Numerically equivalent named minor queues

BOS/DET 2023020161 and OTT/DET 2023020412 have two simultaneously
assessed, distinct named single 120-second minors. Their serving order cannot
change numerical manpower when neither player has existing or later segments
within a conservative full-clearance horizon. Mixed opposing-major handling
still requires independently named same-clock faceoff counts. Source order,
assessments, penalty minutes and player identities remain untouched.

Coverage/requirements: both full recorded games pass every event; swapping
the two source penalty orders produces identical event states and every second
of numerical strength; ten rejection variants preserve player-dependent
uncertainty. Existing uncorroborated mixed-major cases remain unknown.
No endpoint, authorization, UI or schema changes. Source/timeline suite:
525 passed; remaining eight engine/source suites retain the six baseline
failures. Processing version 16 allows canonical repairs after deployment.

Executed v16 evidence: /tmp/diq-equal-minors-regression-final.xml
(525 passed), /tmp/diq-engine-recovery-v16.xml (1,026 passed, six baseline
failures), /tmp/diq-health-recovery-v16.xml (316 passed, 25 baseline failures).
Exact failure-name sets match v14/v15. Source regression file has 87 literal
cases / 175 expanded; timeline remains 101 / 350. Frontend and auth/scope
matrices are unchanged and not applicable to these importer-only changes.
