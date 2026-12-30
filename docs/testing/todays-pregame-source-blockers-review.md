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
