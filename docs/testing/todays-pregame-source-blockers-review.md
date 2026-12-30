# December 30 Pregame source blockers — review

## Scope and observed state

The human authorized fixing the blockers that prevent today's full Pregame inputs,
while preserving existing source interpretations. Changes are local to DynastyIQ.
The sections below record the pre-deployment review; approved production follow-up is recorded at the end.
No migration is required. The unrelated active PR18 plan and existing dirty files
are retained.

Today's target NHL game IDs are 2026020637 (WSH–NYI), 2026020638 (BUF–FLA),
2026020639 (EDM–BOS), 2026020640 (SEA–VAN) and 2026020641 (TOR–LAK).
Their scalar context exists; finished engine input readiness is a separate check.
At 18:46 UTC, latest shared reference #708 was waiting at 75 / 3,936 Train
games on 2023020090. Earlier #276 was superseded. Background repairs changed
historical statistical evidence, replacing dependent input builds; this patch
does not change that invalidation policy or pretend it is repaired.

A subsequent read of pending sources listed 45 historical/current games. That
inventory is live, not a frozen count or a claim that all 45 are fixed. All read-only
remote probes used PostgreSQL default_transaction_read_only=on and a statement
timeout; candidate code was evaluated in an ephemeral process without writing
server files or publishing audit results.

## Corrections

- Penalty HTML participant proof must have positive preceding, same-period raw
  exposure for every participant. Mixed incoming/outgoing post-whistle rosters
  cannot demand incoming players on an ending penalty event. Linking, verification
  and saved-proof auditing apply one shared admission rule. Ordinary event HTML/TOI
  arbitration, source fingerprints and player/team identity checks are preserved.
- At an internal strength boundary, a linked goalie shot may use the preceding
  second only when confirmed event strength agrees with unique same-team skater
  exposure there. Keep the following shot in its already matching current state.
  SQL aggregation and PHP audit decisions use equivalent guards.
- A tightly proved exact terminal-minor expiry can retain its preceding strength
  for a single faceoff/attempt. Exposure still expires normally. Confirmation is
  bounded, same-period and nonterminal; neutral whistles can be skipped, but goals,
  assessments and period boundaries cannot. Missing/ambiguous proof stays unknown.
- Recognize the existing ps-* penalty-assessment descriptor as a penalty shot
  assessment rather than starting a normal manpower clock. This corrects a
  pre-existing failing test; penalty shots remain separate from ordinary attempts.

No prediction formula, coefficient, model, lineup precedence or public payload
changed. No existing failed source is marked passed by this patch's deployment.

## Coverage matrix and requirements

| Requirement | Evidence |
| --- | --- |
| Accept verified ending penalty participants | NhlPenaltyRosterExposureTest ending/interior/continuous fixtures |
| Reject mixed/incoming, zero exposure, wrong period and missing raw evidence | Same suite, including independently bound saved-audit proof |
| Preserve ordinary shot/goal/faceoff arbitration | Same suite non-penalty cases plus existing HTML batching tests |
| Preserve goalie boundaries, replacements and consensus | NhlEventExposureClockTest and existing strength tests |
| Match PHP/SQL decisions | Twelve parameterized internal-boundary cases in NhlStrengthOnIceStatsTest |
| Exact minor endpoint, exposure unchanged, next play unchanged | NhlPenaltyTimelineTest endpoint and same-clock continuation cases |
| Refuse unsupported endpoint inference | Major, successive/multiple penalties, absent/late/conflicting confirmation, empty net, wrong period, penalty shot, intervening state changes and bounded-lookahead tests |
| Preserve existing penalty interpretations | Read-only old/new comparison: 63 games, 20,217 events, zero previously confirmed events changed strength or became unknown |
| Real first source blocker | Candidate read-only audit of 2023020090: units, on_ice and shot_facts all complete/pass against unchanged production rows |
| All remaining source blockers and today's final inputs | NOT CERTIFIED; pending production repairs and further evidence review |

All fixtures are fixed and local; tests do not call providers or dispatch real
background jobs. No endpoint, permission, membership, tenant or UI change:
endpoint/auth/scope matrix and frontend checklist are not applicable. Existing
identity, game and period restrictions remain in the production services.

Per-file literal it declarations: NhlPenaltyRosterExposureTest 20;
NhlEventExposureClockTest 28; NhlPenaltyTimelineTest 53;
NhlStrengthOnIceStatsTest 87. Each touched test file meets the required minimum.

## Checks actually executed

- Focused three unit files: 127 passed, 188 assertions.
- New PHP/SQL comparison cases alone: 12 passed, 24 assertions.
- Those unit files plus NhlStrengthOnIceStatsTest and NhlHtmlPbpBatchingTest:
  267 passed, 4 failed, 575 assertions. The four failures also occur against
  unmodified HEAD service implementations: final-class mock at strength test
  line 2157, missing game FK in a goalie fixture, cached provider-failure result,
  and unexpected RefreshNhlPlayerLandingJob in the HTML batching suite.
- Same feature files against HEAD services: 137 passed, 7 failed, 384 assertions.
  Three failures are the new boundary regression cases (expected red against the
  old implementation); the other four match the final current failures above.
- Initial broader Tier Two health baseline: fixture setup fails because its
  DB::partialMock leaves the database manager application uninitialized. These
  failures predate this patch and were not presented as successful audit coverage.
- Production read-only comparison resolved several expiry disagreements but
  deliberately left other missing/conflicting penalty or roster evidence unknown.
  A second real-game audit still requires canonical derived-fact rebuilding;
  passing a pure timeline probe does not certify its stored summaries.
- No frontend build was needed or run for this PHP-only patch. No production tests,
  imports, rebuilds or cache publications were run.

## Proposed production actions — separate approval required

1. Review and authorize committing/pushing this scoped patch through the normal
   deployment path to app and Horizon. Verify both revisions before any repair.
2. Temporarily pause routine historical Tier One/Two monitor admissions, allowing
   already claimed work to finish, so unrelated historical repairs stop repeatedly
   replacing the shared reference. Leave live imports and today's urgent queue
   enabled. Record existing monitor settings for restoration; cancel no jobs.
3. Recheck the first blocker 2023020090 through canonical Tier One/Two publishers.
   The candidate passes without changing raw records, so do not reimport it just
   to remove an obsolete saved finding. Canonical verification owns pending-source
   publication; never clear tokens or mark checks passed manually.
4. For the remaining pending sources required by today's reference/populations,
   admit bounded game-specific repairs through the existing repair controller/
   service and games-processing jobs. Recheck after each repair. Use source refresh
   only when its evidence requires it; otherwise rebuild derived facts. Retain
   stopped/error details and do not retry unchanged failures indefinitely. Any
   newly discovered interpretation correction needs its own fixture and review.
5. Submit coalesced urgent requests via NhlPregameEngineInputs.requestUrgent for
   the five listed games using sat_v2. Preserve manual lineups, completed work and
   saved prediction revisions. Do not rebuild an entire season or run calculations
   inside prediction workers. Follow the canonical replacement/checkpoint path.
6. Verify each game's final engine input is prepared, non-stale, tied to the
   authoritative lineup/current cutoff and has no unresolved prerequisite. Check
   scalar participant coverage, bucket/fit inputs and context lag separately;
   days_away=0 must follow actual included results, never a forced override.
7. Restore the recorded monitor settings and report readiness per game plus any
   remaining genuine blocker. Do not claim fully built based on scalar snapshots,
   job completion or a passing subset of source checks.

This is a staged repair plan, not evidence that today's five games are fully built.


## Approved production follow-up

The human approved the proposed production actions and push on December 30.
Commit d6c72abd was pushed to main and the scoped branch; both app and Horizon
were observed on that revision. No migration or direct server-file edit occurred.

- Reassessed and canonically published all ten checks for 2023020090. Every
  source/fact passed and its pending source marker cleared without reimport.
- Recorded and temporarily paused 50 enabled routine Tier One/Two regular-season
  monitors; live imports and urgent preparation remained enabled. Claimed work
  was allowed to finish; no jobs were cancelled.
- Admitted 47 remaining pending games through NhlPregameSourceRepairs and sent
  coalesced urgent requests for today's five games using sat_v2. The runs are
  684–730, visible in Game Repairs.
- At 19:07:50 UTC, four additional games had passed: 2023020166, 2023021303,
  2024020239 and 2025020902. Total pending sources fell to 43. Thirty-two parent
  repairs were waiting and eleven needed attention. Five admission-lock failures
  were separately readmitted once through the canonical manual admission path;
  these did not bypass checks or force pending markers clear.
- RepairNhlTierTwoFactsJob takes a dataset-wide nhl-tier-two-repair lock in addition
  to its game lock. Only one on-ice repair could run; 2022020088 had been running
  since 19:00:49 UTC. Other games' repairs were delayed despite available workers.
  Manual admission also uses a shared dataset lock, causing transient admission
  lock timeouts under the batch. Changing this coordination needs a scoped code
  correction and concurrency coverage, not additional workers or unchecked data.
- An independent existing pilot query references pilot_game.run_day_id, which is
  not a column of nhl_pregame_context_run_games. The failed jobs inspected were
  model 1 / run 253, not today's sat_v2 preparation. It is not presented as the
  cause of today's remaining readiness failures.
- Restored all 50 captured monitor settings at 19:08:10 UTC when leaving this
  repair phase. The targeted repair jobs are retained. Today's finished inputs are NOT certified;
  they still wait on historical source/fact verification.

Next proposed correction: retain the existing per-game import/repair exclusion,
remove cross-game serialization from manual repairs, preserve automatic admission
capacity, and add tests for independent games plus duplicate same-game attempts.
Continue targeted repairs after deployment; preserve all source verification gates.


## Per-game repair coordination — approved follow-up

The human approved and requested a push for this scoped coordination correction.
No source interpretation, statistical builder, prediction formula, timeout,
worker count, route, permission, schema or migration changes in this follow-up.

Files: app/Jobs/RepairNhlTierTwoFactsJob.php,
app/Services/NhlTierTwoFactHealth.php,
tests/Feature/NhlTierTwoRepairConcurrencyTest.php, the canonical
NhlTierTwoFactHealth YAML and derived architecture inventory.

| Minimum contract | Coverage |
| --- | --- |
| Different games execute concurrently | COVERED — nested real cache/middleware paths across games and seasons |
| Same game, related datasets and imports remain exclusive | COVERED — duplicate release, units/on-ice, shots/on-ice and independent import-class guard |
| Lock released on success and exception | COVERED — subsequent same-game execution and thrown builder callback |
| Manual admission independent across games | COVERED — held automatic gate, held other-game gate and distinct saved repair identities |
| Manual and automatic admission share same-game exclusion | COVERED — held game admission lock for both paths, followed by successful retry |
| Automatic capacity and paused controls unchanged | COVERED — active dataset slot across seasons and paused monitor refusal |
| Cooldown, duplicate coalescing and source finding guards | COVERED — same-game, related graph, failed cooldown, missing/stale/unrepairable findings |
| Actual production parallel throughput | NOT CERTIFIED by local tests; observe after deployment |

Requirements checklist: (1) per-game execution SATISFIED; (2) per-game admission
SATISFIED; (3) automatic capacity retained SATISFIED; (4) same-game import exclusion
SATISFIED; (5) no source/check bypass SATISFIED. No endpoint or surfaced field
changed, so endpoint × verb authorization/scope and frontend component checklists
are not applicable. Existing controller authorization and inventory validation
remain authoritative. No new abstraction or migration was introduced.

Per-file test count: NhlTierTwoRepairConcurrencyTest has 21 literal it declarations
(22 cases with the manual/automatic dataset). Fixtures freeze time and UUIDs,
block external HTTP and use local array cache. Admission lock contention uses a
single real acquisition attempt rather than waiting against a frozen clock.
The middleware tests use normal array-store ownership and release semantics.

Before implementation, the initial 20 cases produced 3 expected failures and
17 passes: independent same-dataset game execution and held automatic admission
blocked the old implementation. Final checks and production observations follow.

Final local follow-up checks: 149 tests passed, 236 assertions (22 coordination
cases plus the 127 prior strength/roster unit cases). PHP syntax passed for both
changed production files and the new test file; architecture YAML parsing and
scoped diff whitespace checks passed. No frontend build was required.


### Coordination deployment and remaining calculation bottleneck

Commit a28ed341 was pushed to main and the scoped branch; both app and Horizon
were observed on that revision. At 19:28:37 UTC, ten different games from the
requested repair set were running concurrently (previously one); nineteen more
were queued. Same-game guards were retained. No source verification was bypassed.

Routine source/fact monitors were captured and paused again during the targeted
observation, with restoration recorded in the local operation snapshot. Existing
queued repair work was retained; no jobs or queries were cancelled in production.

Read-only pg_stat_activity inspection showed no cross-job lock waits, but expensive
SumNhlGameStrengthUnits aggregation queries remained active. One observed query
had run for 202 seconds. The shared event-exposure expression contains correlated
same-game skater lookups and is evaluated against expanded goalie fragments.
This follow-up changed only coordination and did not optimize that calculation.

Read-only probes with an eight-second statement timeout did not establish a speed
fix: disabling JIT for one inspection session still timed out, as did adding an
explicit PBP game filter to a candidate SELECT. EXPLAIN without ANALYZE reduced
estimated cost from 29,834.67 to 14,779.97 for the filter, but that is an estimate,
not elapsed-time proof. No global PostgreSQL setting or stored statistic changed.

At 19:36:13 UTC, the original 47 repair parents showed 4 passed, 14 attention and
29 waiting; 46 sources were pending and none of today's five finished engine-input
bundles were published. This is not a claim that the original full daily build
objective has been achieved. The separately repaired COL–NYI game remains outside
those 47 parents.

Next proposed calculation change, requiring approval: compute each original
linked event/unit-shift exposure once before joining split strength intervals,
reuse that result for unit and player aggregation, and verify identical fixture
outputs and read-only PostgreSQL performance. Preserve source interpretation,
metrics, quality gates, game ownership and existing canonical repair paths.


## Reused event exposure — approved optimization

The human approved the calculation optimization and push. Changes are confined to
SumNhlGameStrengthUnits, the additive SQL consensus parameters on
NhlPbpEventNormalizer, the existing strength tests and canonical/derived docs.
No migration, dependency, global PostgreSQL setting, scoring rule or source gate
changed. Canonical defaults and public sum/constructor interfaces are preserved.

The summary service first prepares each relevant team/clock consensus from the
same raw shift population. The existing SQL exposure policy then evaluates each
original event/shift link once. A compact invocation-local bound JSON relation
is reused by unit aggregation and distinct player goal participation. Null clocks
stay null. Results are discarded/reset for every sum invocation, including reuse
of the same service instance after a correction. No persistent or temporary table
and no shared cache is introduced. PostgreSQL and SQLite paths were executed;
MySQL/MariaDB decoding is retained but was not exercised in this environment.

| Minimum contract | Coverage |
| --- | --- |
| Reuse policy preparation across unit and player aggregation | COVERED — prepares event exposure once for both unit totals and player scoring participation |
| Exact-boundary goalie attribution and split TOI preserved | COVERED — preserves the goalies split exposure and exact-boundary event populations |
| Distinct goal participation and IPP preserved | COVERED — preserves skater goals and IPP without counting a split goalie fragment twice |
| Fresh sources when one service instance is reused | COVERED — rebuilds invocation-local exposure after sources change on the same service instance |
| Idempotent unchanged summaries | COVERED — retains identical saved summaries across repeated unchanged invocations |
| Empty events retain exposure with zero counts | COVERED — retains exposure and zero event totals when the linked event population is empty |
| Withdrawn events excluded | COVERED — does not revive withdrawn goal participation through a reused exposure relation |
| Missing clock remains unavailable for goalie exposure | COVERED — keeps an unavailable event clock null rather than turning it into goalie exposure at zero |
| No durable exposure store or unrelated-game mutation | COVERED — does not store event exposure in a persistent table or another games summaries |
| Supplied consensus matches default SQL and PHP clocks | COVERED — twelve existing parameterized exposure cases now execute both SQL variants |
| Production metric preservation | COVERED for four verified source games, not a full-season certification |
| Production latency | MEASURED by read-only candidate evaluation; final worker throughput remains separately observed |

Requirements checklist: (1) one invocation-local preparation SATISFIED;
(2) reuse in both aggregates SATISFIED; (3) boundary/null/source/IPP preservation
SATISFIED in fixtures and sampled verified data; (4) same-game atomic persistence
retained SATISFIED; (5) no migration/shared state/source waiver SATISFIED.
No endpoint, permission or surfaced response fields changed. Endpoint × verb
authorization/scope and frontend component checklists are not applicable.
Per-file test count: NhlStrengthOnIceStatsTest has 105 literal it declarations.

Checks actually run:
- Initial eight optimization cases against the old implementation: 5 passed,
  3 expected preparation-reuse failures.
- Final combined strength, coordination and prior strength/roster unit suites:
  278 passed, 2 pre-existing failures, 625 assertions. Existing final-class mock
  and missing-game FK fixture failures are unchanged from earlier baselines.
- The first SQL-only candidate still exceeded the eight-second read-only probe
  limit. It was replaced locally before deployment, rather than presented as a fix.
- Final read-only candidate on four verified production games compared every
  returned metric with saved, verified unit/player summaries under a repeatable-read
  read-only snapshot. Row counts and all metric values matched: 965 unit rows and
  371 player rows, 1,336 total, no differing fields.
- Those four unit/player calculations took 1.920s (2023020090), 1.765s
  (2023020166), 2.039s (2025020902), and 2.006s (2024020239). An earlier probe
  also completed 2023020135 unit totals and player participation in 1.910s.
- Prior production summary queries were observed active for over 202 seconds;
  bounded original probes timed out. These are measured observations, not a
  claim of a controlled full-season benchmark or total game-rebuild duration.
- No production summary was persisted during candidate evaluation.


### Optimization deployment and targeted repair outcomes

Commit a2ab80ce was pushed to main and the scoped branch and observed on both app
and Horizon. Routine monitor settings were captured and paused during this
repair phase, with no cancellation of existing source/fact jobs.

Following deployment, the original 47 repair runs advanced to 17 passed and
30 attention. Ten additional targeted verification/recovery runs, 731–740,
covered newly pending sources and five interrupted admission cases. At 19:58:18
UTC, the combined 57 parent runs showed 21 passed, 34 attention and 2 waiting;
passed parents represented 22 distinct source games including the separately
verified COL–NYI game. Thirty-one source publications remained pending and none
of today's five finished engine-input bundles was yet published.

The matching Train reference #1253 advanced to 150 / 3,936 games and then waited
on 2023020152. Its current finding is a missing player/event link. Remaining
findings include penalty-clock versus recorded-manpower conflicts, HTML/raw-shift
participant conflicts, missing links and a few reconstructed-summary discrepancies.
The optimization deliberately does not certify these as passing or alter their
interpretation. No failed source marker or prediction status was manually cleared.

All 50 captured routine monitor settings were restored after this observation.
Queued targeted repairs remain available through their canonical jobs. The full
objective of today's finished Pregame inputs is still outstanding.

Proposed remaining source-correctness pass, subject to approval: trace all
remaining blocked games against stored NHL PBP, shifts and independent official
HTML/TOI evidence; correct proven penalty-clock, participant/link and derived
summary discrepancies with regression fixtures; preserve already verified
interpretations and statistical formulas. Also repair the known historical
maintenance date lookup against the actual run-day/game-date schema. Recheck only
affected sources/facts and submit today's five urgent input builds through the
existing pathways. No data may be declared complete merely because its job ran;
unresolvable provider conflicts stay explicit. Any schema expansion would require
a separate migration plan and approval; existing evidence fields are the default.


## Remaining source correctness pass — clock and maintenance checkpoint

Approved as one remaining correctness pass. This checkpoint fixes the historical
maintenance priority query to join tasks through run days and game dates; game
rows do not have a run_day_id column. Existing Train/Test admission rules remain.

Penalty reconstruction now excludes coincidental minors from PP-goal release,
retains exact-expiry proof across neutral same-clock whistles, accepts bounded
same-period confirmation by a normal goal or a named minor before assessment,
and does not reject evidence solely because no play occurred for sixty seconds.
State-changing plays are never skipped. Supported opposing single-player
minor/major cases follow NHL Rule 19; multi-player or otherwise unsupported cases
remain unknown. A settled faceoff can identify a unique stacked-minor offset
choice; absent or ambiguous evidence cannot choose one. Official authority:
[NHL 2024–25 rules, Rules 16 and 19](https://media.nhl.com/site/asset/public/ext/2024-25/2024-25Rules.pdf).

One shared endpoint guard now serves linker, PHP audit and both default/prepared
SQL exposure paths. Saved proof must match the current version, event ID and
clock and contain a positive integer confirmation ID. Fresh audit reconstruction
retains its endpoint evidence. Ordinary incoming faceoffs remain start-inclusive;
proved expiry endpoints use ending exposure without adding ice time.

Coverage matrix additions:

| Requirement | Regression evidence |
| --- | --- |
| Eligible minor released, coincidental minor retained | Four-on-three goal fixture |
| Offset selection requires source support | Unique stacked-minor faceoff and absent-faceoff controls |
| NHL minor/major timing | Early opposing clocks, late minor/double-minor differential, goal immunity, complex rejection |
| Endpoint proof carried/cleared correctly | Neutral whistle, following normal goal/minor, quiet interval, penalty-shot rejection and existing boundary controls |
| Endpoint identity and PHP/SQL consistency | Positive and foreign-ID SQL cases; stale version, wrong clock and malformed proof unit cases |
| Actual maintenance schema | Existing explicit Test priority and ordinary chronology feature tests |

Actual checks: five-file source regression run: 300 passed, 2 failed, 677
assertions. The failures are the previously recorded final-class mock and missing
game FK fixtures. Focused maintenance date tests: 2 passed, 7 assertions. The full
workstream suite was also attempted: 30 failed, 298 passed, 1,122 assertions
(including unrelated fixture/request failures); it is not claimed as passing.
Pure old/new reconstruction of the saved 53-game corpus: 17,113 events examined,
16,422 previously passing decisions unchanged, 286 previously uncertain events
resolved, zero previously passing decisions changed or became unknown.

Per-file literal it counts: penalty timeline 65; event exposure 30; strength stats
105. Existing workstream file has 202; its tests were executed without edits.
Auth/scope and frontend matrices remain not applicable. No migration or frontend
build. These figures certify the specified checks, not all remaining production
sources or today's final Pregame inputs. Participant/TOI conflicts remain under
investigation within the approved pass.


### Identical same-clock report rosters

Read-only inspection of DAL at EDM (2023020152), API attempts 168 and 169,
found two NHL HTML report shots at 19:36 of period 2 with the identical outgoing
Dallas roster; the following faceoff reports the incoming roster. Linking already
used the official shot roster. Verification withheld independent roster proof
solely because there were two same-clock shots, causing the raw-shift checker to
expect the incoming cohort instead. The verifier now accepts shared participant
proof only when the original API and report group counts match and every report
roster independently resolves, satisfies the existing guards and contains the
same canonical players. Event IDs, reports, fingerprints and jersey mappings
remain individually bound. Penalties, missing or conflicting rows, unknown
identities, duplicate players and mismatched manpower cannot use this proof.
No linker priority, shift interval or predicted value changes.

Actual tests: unit participant-evidence suite 35 passed / 37 assertions; new real
verification persistence cases 2 passed / 8 assertions. The latter checks both
saved per-event proof and refusal for a conflicting report roster. Literal it
counts: participant unit file 23, HTML batching feature file 23. Both exceed 20.
Auth/scope and frontend are not applicable. No migration. Production verification
and resulting fact checks are separate from these local regression results.


### Shift alternative selection verified independently

For EDM at BOS (2024020641), player 8477934, the current NHL shiftcharts contain
23 rows: two overlapping versions of shift 19 plus a legitimate 36-second shift
17. The old exact-total subset selected shift 17 for removal because it also
lasts 36 seconds, leaving the overlapping alternate and no raw exposure at two
PBP attempts. NHL TV TOI independently lists shift 17 and only the later version
of shift 19. The revised existing importer prefers a uniquely identifiable
same-number overlapping alternate only when removing it exactly reconciles the
one-row official excess and leaves every retained interval non-overlapping.
The otherwise unchanged reconciliation rules still handle other cases.

A pure local probe using the actual provider rows produced 22 intervals, 1,207
seconds, all interval tuples exactly equal to the independent TV report. The
Tier One checker now reports same-player/same-period overlaps instead of treating
matching totals as sufficient source quality. This routes recovery to the source
importer, without weakening Tier Two raw coverage or changing provider clocks.

Coverage additions: real importer regression preserves the unrelated equal-length
interval and official totals; focused existing shiftchart/duplicate/reused-number
regression set: 20 passed, 88 assertions. Source overlap, touching interval and
cross-period controls plus existing missing/nonpositive tests: 5 passed, 16
assertions. Full Tier One, game validation and HTML batching suites were also run:
340 passed, 8 failed, 1,090 assertions; these broader fixture/request failures are
recorded rather than represented as passing. New cases pass in that run. Literal
it declarations: game validation 170, Tier One health 81. No route, permission,
UI, schema or dependency change. No frontend build or migration is required.


### Complete preceding penalty roster

Four pending games (2022020192, 2022020531, 2022020617, 2022020362)
had a saved penalty HTML roster omitting a player with positive exposure through
the whistle. The report's post-assessment team size admitted an incomplete
pre-whistle roster. The shared penalty admission guard now requires equality
with the complete preceding raw roster, retaining its earlier incoming-player
rejection. This affects penalty evidence only. It neither invents new participants
nor rewrites saved intervals, events or counts. Linker, verifier and auditor share
the same guard, so obsolete proof cannot continue to demand a post-whistle roster.

Pure candidate audits of all four current production games returned complete/pass
with zero issues and zero unknowns against unchanged rows. No findings were
published during those read-only probes. Participant unit suite: 37 passed, 40
assertions, including missing-outgoing and incoming-only controls. The suite has
25 literal it declarations and a fixed clock. No schema, prediction or API change.


### Current verification checkpoint

The final combined penalty/exposure/participant unit run passed 165 cases with
253 assertions. YAML parsing and PHP syntax checks passed for the touched source
rules and services. The linker also refuses a stale saved endpoint when the
current timeline has no confirmed event state. Event-exposure file: 31 literal
it declarations.

Following the four stricter penalty-roster checks, canonical publication confirmed
all six Tier One and all four Tier Two checks for each of 2022020192,
2022020531, 2022020617 and 2022020362. DAL–EDM repair #752 passed after independent
same-clock roster evidence was retained. At the subsequent observation, pending
source publications were down to 20 and reference #1647 was collecting at
250 / 3,936 historical games. Today's finished bundles were still waiting; these
are intermediate operational observations, not a claim of full readiness.


### Operational handoff and remaining representation findings

The later bounded publication pass assessed current Tier One and all four fact
checks for each pending source. Sixteen games still had unresolved on-ice/unit
findings in that snapshot; all had passing Tier One checks. The source-corrected
EDM–BOS game was among them because its previous derived graph still reflected
the old intervals. Its canonical RebuildNhlOnIceStatsJob was admitted at 20:43 UTC
and observed executing at 20:45; source intervals were already corrected. Passing
of its final graph has not been asserted.

The remaining population includes same-clock events whose independent NHL roster
mixes starting and ending players without a matching complete positive-duration
unit. Example: 2026020377 event 1006 reports one player whose raw shift ends at
3560 and another whose shift starts at 3560, while other members end at 3561.
Linking an entire before/after unit cannot reproduce that event roster. Do not
manufacture one second of shared TOI or waive the roster check. Event-specific
participation and interval exposure need distinct representation/consumption.
Separately, 2025021076 has a same-clock terminal minor expiry, new opposing minor
and transient four-on-four faceoff before the next recorded advantage. Its
uncertainty remains explicit; a generic skater-count override is not approved.
These findings identify required further design; they do not certify all remaining
failures as having a single cause or authorize a new abstraction/schema.

All 50 temporarily paused routine monitor settings captured for this pass were
restored through their canonical services at 20:45:41 UTC. Live imports, saved
predictions and unrelated settings were not cancelled or rewritten. Today's five
urgent requests were re-admitted through NhlPregameEngineInputs; no final bundle
was claimed as published. Existing source and build statuses were never manually
forced to passing/ready and no pending source token was manually cleared.
