# Architecture Inventory

## Preserved public pregame view

`ui/NhlPublicGamePage.yaml` owns a nullable public snapshot on the global NHL
game record. Existing background public preparation captures curated pregame
sections before start; live/final reads retain them independently of disposable
cache and current availability. Tabs are additive and keep user selection.
Without that wrapper, the page reads eligible existing pre-start prediction and
trend records with an explicit compatibility source. It does not hide valid saved
evidence, build missing history or substitute current injuries/lineups.
Factors player rows show saved, source-confirmed opportunity trends with L5/L10/L20
controls and samples. Optional publication notifies only a presentation-only
variant of the existing job. Prediction storage and scoring are unchanged.

## Optional player Pregame trends

`stats/NhlPregameStoryFacts.yaml` owns the optional PROP-003 production, goalie, streak, role, special-team and verified calendar categories, prepared in background and published through `pregame_stories` without prediction dependencies.

`stats/NhlPlayerPregameTrends.yaml` owns the model-independent optional extension
for EV/PP opportunity, individual strength SAT/SOG rates and actual played
partners/units. It uses team-GP quarter baselines and the existing summarized
facts, with two routine calculation slots and a separate versioned table.
Tier Three exposes independent progress, inspection and game-specific repair.
Verified descriptive families use the existing `player_trends` research producer.
Versioned descriptions attach measured changes and played deployment findings to
saved evidence, with stable fact identities. Background annotation upgrades old
saved results without recomputing their history; inspectors and API reads stay
read-only.
Missing extension storage or work never changes prediction readiness or core
context identities. No historical Pregame backfill is required.

## Durable prediction preparation

Pregame run/game records separately retain original request and full-publication
timing. SAT HQ's existing activity read exposes bounded per-game duration,
whole-build wall time and effective time/game, including waits and retries.
Historical context-only scopes and unavailable legacy timings stay explicit.
Authority and completion rules remain in `stats/NhlPreparedPredictionInputs.yaml`.

Authority: `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`.
`NhlPreparedPredictionInputs` and `NhlPregameEngineInputs` use existing integrity-checked
component storage for Train references, chronological evidence, goalie diagnostics,
Matchup forms and finished game/player engine inputs. Daily production preparation
is enabled by default. Operational predictions read finished inputs and calculate
outcomes only. Missing inputs request reserved urgent Pregame work; unchanged
players retain their saved parts. Tier 3 exposes controls, published input counts
and observed workers. Research comparison modes cannot restore runtime preparation.
Targeted player additions retain their own comparison-commit identities. Final-input
publication refreshes full-roster context provenance while reusing unchanged player
parts; historical-date repair completion also publishes inputs after midnight.
Completed-game repairs cannot silently omit requested participants absent from summaries.
Preparation delivery generations are recorded before checkpoint loading. Bounded
scheduled recovery resumes abandoned queued/running work under execution and database
fences without editing old reservations, discarding checkpoints or changing global
queue retries. Late superseded deliveries cannot publish. Repeated failures at an
unchanged checkpoint remain visible. Checkpoint restore uses bounded decode pages.
Daily continuations inherit the compatible finished prefix's frozen source evidence
before reconciliation, so older live corrections cannot restart completed history.
Source repair notifications wait for semantic-content verification before replacing prepared evidence; unchanged repairs retain checkpoints. Active unpublished drafts also retain versioned per-game Train contributions across real corrections, reduce them in canonical order, and replay dependent history only when necessary; published evidence remains immutable. Urgent source waits feed bounded existing Tier One/Two priority queues. Exact urgent verification checks may use reserved Pregame capacity while routine checking and full rebuilds retain game-processing workers. Strictly verified totals-only on-ice failures reuse the existing summary calculator without rebuilding valid native unit/link inputs; source, graph and exposure faults retain full repair. Automatic Tier Two repairs retain source/output/version proof to stop unchanged failed rebuilds while preserving explicit manual retry and all quality gates. Explicit Test admission survives replacement and prioritizes Test comparisons over unrelated Train backlog. Scoring, lineup authority and saved partner responses are unchanged.


## Verified event participation

Authority: `docs/architecture/stats/NhlEventRosterAttribution.yaml`.
Existing independent event rosters can own counters at rounded line changes;
positive-duration intervals retain TOI and shift ownership. Existing summaries
may contain event-only combinations with zero shared TOI, without synthetic shifts.
Tier Two verifies source membership and event counters independently of exposure.
Canonical verification can exclude an unsupported non-actor skater report entry
when complete raw shifts match every official ice-time total and that skater’s
whole TV/TH timeline. Existing source-bound metadata preserves the original
report and all exposure. Audits read validated proof; no replacement player,
quality waiver for other findings, new table or request-time provider call is introduced.

Tier One and Tier Two checker deliveries survive execution-lock contention:
they retry the same claim rather than leaving a queued lease without a delivery.
Verification, pause and supersession rules remain authoritative.

Repeated same-clock attempts retain native interval attribution when original
report rosters disagree; identical complete rosters keep shared proof. Explicit
source recovery recognises current as well as legacy conflict wording. Canonical
shift normalization consults independent intervals for remaining official TOI
mismatches, preserving full API-candidate and official-total guards.

## Penalty-based strength

Canonical authority: `docs/architecture/imports/NhlPenaltyTimeline.yaml`.
Ordinary regulation attempts with conflicting numerical fields can use known
penalty clocks only when both independent TV/TH populations exactly corroborate
unambiguous interior raw intervals. Canonical processing captures source-bound
proof; shared read-only construction rejects altered or stale proof without
fetching reports. Goals, goalie pulls and unsupported rules retain their guards.
Native boundary selection can preserve a separately supported team while the
opposing report remains explicitly conflicted; no opposing roster is invented.
A named terminal minor can also have an ordinary exact-expiry attempt with the
attacking net empty, when the first nearby ordinary play proves the returned
opponent and unchanged goalie mask. Event proof never extends timed exposure.
Stoppage participation retains verified ending exposure across same-clock penalty
changes. Same-period horn attempts retain the ending goalie in both PHP audits
and SQL strength summaries; provider clocks and penalty-state rules are preserved.
Coincidental minors are excluded from PP-goal termination; supported opposing minor/major clocks follow NHL timing rules.
Canonical shift imports can select API candidate intervals independently corroborated
by the complete TV/TH player timeline and official totals; report identities remain
in the existing source status. Derived-only repairs do not refresh raw shifts. Active urgent prepared source games admit independent Tier Two repairs without
replacing routine dataset capacity; per-game locks and quality gates remain.
Explicit internal shift-conflict
refresh uses the existing source job with a recent saved Tier Two conflict,
then rechecks and requests the existing derived repair without falsifying Tier One
quality. Authority: `imports/NhlTierOneSourceHealth.yaml`.
Source-confirmed exact terminal-penalty expiry attempts and faceoffs retain event-only ending strength;
exposure still expires normally. Bounded evidence can cover a terminal named major,
a delayed-call confirmation or paired regulation-period markers. A final-second
ordinary attempt with the attacking net empty requires adjacent matching
period-end and game-end proof; its timed exposure is never extended. A witnessed
five-on-three goal release can retain the continuing double-minor.
Penalty HTML rosters require the complete positive preceding
raw roster, including outgoing participants; mixed incoming rosters cannot certify it.
Internal-boundary goalie shots share PHP/SQL preceding-skater consensus guards.
Strength summarization prepares team/clock consensus and original event/shift
exposure once per invocation, reusing compact bound relations for unit and player
totals without new tables or cross-run caches.
Linked attempts at a mid-period goalie endpoint also retain ending exposure when
the event confirms that team's goalie presence; the next empty-net faceoff does not.
`app/Services/NhlPenaltyTimeline.php` reconstructs one game's penalty clocks and
separates EV/PP/PK from physical manpower and goalie pulls. Imports, shot facts,
units, HTML corrections and summaries share it; audits/inspection use read-only
construction. Public methods include `forEvent`, `at`, `boundaries`, `inspectGame`
and processing-only `reconcileGame`/`persist`. Existing derived strength/metadata
fields carry versioned evidence; there is no new statistical table or scheduler.
Example: a penalized team pulling its goalie retains PK at five skaters versus five.
A narrowly proven four-on-four goal boundary may reconcile one rounded derived
expiry second while preserving original clocks, shifts and total ice time.
Exact-expiry five-on-three and shorthanded empty-net goals retain their independently
confirmed transitions without releasing a second minor or extending exposure.

## Pregame Hygiene

Canonical authority: `docs/architecture/stats/NhlPregameHygiene.yaml`.
Rolling player SOG rates and L3 use the canonical pregame builder and the existing
Shots on goal family. Scheduled updates prepare only their frozen Toronto date;
admin maintenance retains historical coverage. See the context-evidence and
scheduled-process authorities for source scope and admission rules.
Tier 3 unites prepared metric/window/strength health and explicit Sep2026 goal
controls using existing context, goal and task storage. It exposes bounded error
examples, unsupported dimensions, newest-first admission and protected retries.
Shared health reads remain prepared-only; production prediction sources retain
their ownership. Existing input/calculated/stored diagnostic keys remain compatible.
Saved blockers/errors can now be followed through focused Tier Two and Tier One
inspectors to the owning game/source, retaining the finding trail and existing
explicit repair controls without triggering jobs during navigation.
Generic prerequisite inspection reads the exact game's saved cause and prepared
Tier One/Two checks, opens known failures and retains related findings. Resolved,
stale and unassessed evidence remain distinct; no dataset guess or audit runs on read.
Expanded Tier 3 blockers show bounded current-run repair workers before metric
controls, matching only the selected games and recorded upstream dependencies.
Quiet activity updates retain repair identity through completion and distinguish
queued tasks, executing workers and unavailable observations.
Event findings open an on-demand, read-only comparison inside the same drawer:
event clocks/manpower, linked units and raw shifts, plus surrounding penalties and
plays. The original issue stays prominent; current evidence is timestamped and
scheduled penalty expiry is explicitly calculated. The existing fact controller
and auditor own `/admin/nhl-game-imports/facts/event` under shared-inventory scope.
Inspection leads with named disagreements and a conditional boundary explanation;
raw evidence and full nearby plays are collapsed. Skater/event timing bounds the
timeline. Explicit legacy exposure inspection can resolve same-game affected
players without changing cached findings or checker calculations.
Player-exposure findings now retain player/event/strength identity through Tier 2
inspection, defaulting to the exact unmatched attempts with a separate All game
issues action. `NhlPbpEventNormalizer` owns shared goalie boundary decisions used
by strength-summary persistence, Tier 2 audits and read-only inspection. Goal/penalty
and subsequent faceoff events can use different team states at one clock while
continuous goalie shifts and total exposure time remain intact. Authority remains
`imports/NhlGameDataImportServices.yaml` and `imports/NhlTierTwoFactHealth.yaml`.

Tier 2 Summarized Facts is a separate global health/maintenance layer for shot
facts, individual game summaries, strength/on-ice summaries and unit/event graphs.
Read-only audits use one game per games-processing delivery, prepared shared-cache
findings and durable paused-by-default controls in `nhl_tier_two_fact_monitors`.
Enabled targeted recovery reuses existing builders with per-game admission and
execution exclusion, source prerequisites, retry cooldown and post-repair
verification. Different games can repair concurrently; automatic admission
retains its per-dataset capacity limit. Its compact
workspace card follows Tier One; the pregame calculation/storage boxes retain
their meaning. Authority: `imports/NhlTierTwoFactHealth.yaml`. Public interface:
`/admin/nhl-game-imports/facts`, `/monitor`, `/repair`. Example: enable on-ice
monitoring, inspect a failed game and rebuild its derived graph after its raw
sources pass. This introduces no new statistical tables or prediction rules.

Game Imports now has a Vue Sources section for model-independent Tier 1 health.
It assesses stored game schedule/results, PBP, boxscores, shifts, player identities
and effective arena references in bounded background pages. Stable prepared
summaries separate source coverage, quality failures and unchecked proof, retain
previous figures and expose scoped confirmed recovery. Existing importer behavior
is preserved; no derived-fact, pregame or prediction readiness is certified.
Authority: `imports/NhlTierOneSourceHealth.yaml`.

`app/Services/NhlGameVerificationSchedules.php` retains per-game verification
for both tiers. Its `due` query selects outstanding work and `dispatchCorrections`
admits one seven-day provider follow-up on existing workers. For example, an
adjusted assist reopens its game while other verified games remain idle.
See `imports/NhlGameVerificationSchedules.yaml`.

Each Tier 1 source also supports persistent Play/Pause monitoring. Operational
rows keep source/season checkpoints and leases; statistical findings remain in
the shared source cache. Existing ingestion workers check independent bounded
pages and recover abandoned deliveries. Import notifications request exact-game
rechecks. Verified games stay idle while other games retry.
Enabled monitors admit bounded source-only repair jobs for schedule/PBP/boxscores/shifts,
with source concurrency guards, per-game cooldown and pause-aware admission.
Canonical player/arena reference maintenance remains separate.
The Pregame sources use reference-driven command cards, expanded status hubs and
read-only season health rows. Quality-confirmed and record-complete percentages
are distinct, alongside failed-quality percentages and actual checker/repair activity.
Visual authority is recorded in `docs/UI_DESIGN.md`.
Authority: `imports/NhlTierOneSourceMonitoring.yaml`.

The Pregame grid's first card embeds that same Tier 1 evidence across its exact
shared game inventory, with six item rows and scoped inspection in the existing
drawer. Weighted game counts and explicit unassessed evidence replace the old
mixed source percentage in that card only; header/other layers and the published
health cache identity are retained. Authority: `admin/NhlSatWorkspace.yaml`.

Pregame health reports four independent layers: imported sources, recorded historical
inputs, calculated values, and stored snapshot/metric rows. Stored rows supply the
headline percentage; unknown participant/reference proof remains explicit. Bounded
background audits reuse source integrity checks without provider calls. Each layer
has counts, dates, findings and scoped actions. Confirmed source repairs use canonical
single-game Full imports; context repairs retain source-owned admission. Actual source
and context execution observations remain separate from worker capacity, with shared
jobs labelled. Latest context freshness includes all stored game statuses,
including upcoming games, independently of the completed-game completeness denominator. Authority: `admin/NhlSatWorkspace.yaml` and
`stats/NhlPregameContextEvidence.yaml`.

Shared Pregame now reads Sep2026 base facts plus explicitly named sat_v2
supplemental facts by entity/game/cutoff. Health spans source seasons rather than
Train/Test roles; inspection retains original parent/source IDs and historical
season definitions. Source maintenance and production prediction consumers remain
unchanged. Authority: `admin/NhlSatWorkspace.yaml`.

SAT Pregame health is a worker-published summary in shared database cache;
initial and polling reads never audit historical metrics. Bounded audit deliveries
resume from cache checkpoints, retain previous published evidence on failure,
and refresh from scheduled/maintenance/explicit admin triggers. Worker telemetry
is read separately. Authority: `docs/architecture/admin/NhlSatWorkspace.yaml`.

The leagues landing and direct league routes use the Vue/Inertia Leagues workspace
inside AppLayout, with responsive reference-led navigation and lazy roster/report
requests. Legacy community/shared roster consumers retain their existing routes.
Authority: `docs/architecture/ui/LeaguesHubLayout.yaml` and
`docs/architecture/ui/InertiaAppShell.yaml`.

Leagues Teams retains the existing statistics endpoint's category schema and
values, reusing the legacy pure rate/ranking/formatting helpers in Vue. Visual
references do not define statistical columns or replace report data.

The SAT model landing page is Vue/Inertia-owned under the shared application shell.
Its peer Pregame view monitors the Sep2026 historical pilot through existing
model-owned records. Scoped area task allocation, health, coverage,
inspection and maintenance controls do not switch production prediction sources.
Authority: `docs/architecture/admin/NhlSatWorkspace.yaml`.

The historical pilot's explicit missing-context repair covers Train and Test gaps,
with source preflight and bounded per-game blocker reporting. Normal incremental
updates remain Test/prediction-only; complete games outside selection remain
untouched. Source-blocked dates skip calculations without hiding health gaps.
Coverage warnings identify factual seasons, maintenance source and missing counts;
repair labels summarize these gaps while keeping complete Test coverage distinct.
Authority: `docs/architecture/stats/NhlPregameContextEvidence.yaml`.

Pregame maintenance shows processed selection progress separately from successful
updates and data coverage. Best-effort queue lifecycle observations supply actual
delivery identity, task, host/PID and elapsed time, separately from durable claims.
Telemetry failure does not interrupt jobs or change prediction authority.
Legacy workers are grouped once by league/context pool with optional date checkpoints;
coordination remains visible separately. Completed maintenance does not imply
active work. View issues offers one scoped repair action; general maintenance
options remain separate.
Authority: `docs/architecture/admin/NhlPregameWorkerActivity.yaml`.

Explicit pilot enrolment adds six durable maintenance goals with live allocations
and bounded, independently claimed game/date tasks on the existing projections
queue. Team, player, goalie, travel, league and ranking writers retain canonical
calculations and existing statistical tables. Task leases fence commits, preserve
checkpoints and recover lost deliveries. Area blockers remain visible; source
events invalidate later historical cutoffs only for enrolled pilot goals. Legacy
runs retain their workflow and production models remain independent. Two empty
operational tables require migrations before area controls can be used.
Verified source repairs can release a blocked game in the current running pilot
without restarting history. Isolated exact-cutoff reference tasks preserve the
original date checkpoint; blockers clear only after context and comparisons save.
Inventory validation counts actual persisted run days. An intact latest pilot run
falsely failed by inventory counting can recover without resetting checkpoints;
genuine failures and paused/stopped work retain their existing controls.
Authority: `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`.

View issues can replace an obsolete authored pilot repair through one confirmed
action. It targets the displayed run, preserves saved snapshots/history, commits
Stop before admission and rechecks the predecessor under shared admission. Accepted
duplicates reuse the replacement; stale/current-capability requests are rejected.
The UI explains disabled active-repair actions and invalidates stale confirmation.
Authorities: `docs/architecture/admin/NhlSatWorkspace.yaml` and
`docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`.

Explicit pilot source repair links each affected game to a targeted automatic Full
discovery/import, then admits bounded context tasks after the historical sources
settle. Pregame investigation retains per-game stages, errors and retry controls;
parent controls propagate only to owned imports. Recent Orchestrations hides
single-game selections by default in Vue with a server-paginated visibility flag.
No statistical or operational table migration is required for these metadata links.
Authorities: `NhlPregameWorkstreamGoals.yaml`, `NhlDiscoveryPipeline.yaml` and
`NhlImportOrchestrator.yaml` in their canonical architecture directories.

Pilot area snapshots preserve usable Train samples even when some historical
appearances are missing. Recent unavailable metrics remain null while other
metrics are saved; bounded game/player quality warnings support inspection.
Explicit source audits target the actual historical games with missing facts or
strength exposure, not each later dependent matchup. Header rebuilt progress is
separate from assessed, blocked and unfinished counts. No migration is required.
Authority: `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`.


Operational predictions read available context before considering build work.
Exact snapshots are preferred; latest usable snapshots preserve model/cutoff
boundaries. days_away counts uncovered completed games using the freshest shared
team/teammate source cutoff; an old returning-player record does not inflate it. A committed prediction may queue a
unique, scoped pregame repair on projections afterward; old failed run IDs never
veto usable data. Authority: `docs/architecture/stats/NhlCustomGamePrediction.yaml`.

Pregame participant-repair comparisons commit bounded metric pages and game-owned
progress together in existing readiness metadata. Claim/stop checks fence pages
rather than every metric, and retries resume committed progress. Authority:
`docs/architecture/stats/NhlPregameContextEvidence.yaml`.

Eval SAT/SOG rebuild combined and independent strength probability rows under the
same model and shot-context keys. Each partition uses its own baseline/shrinkage;
scoring and profile readers select one matching-strength row before combined
fallback. Legacy combined models remain readable until explicitly reevaluated.
Authority: `docs/architecture/stats/NhlExpectedGoalsModel.yaml`.

Partner lineup reads prefer complete eligible current lineups; saved prediction
participants are a team-specific fallback. Preparation publishes honest internal
projected rosters without replacing valid manual/reported evidence or suppressing
discovery. Changed submissions refresh after commit; identical saves and internal
publication do not. Saved forecast API reads remain immediate, with current
anticipated_lineups, frozen prediction_lineups and refresh-pending metadata.
Authority: `docs/architecture/imports/NhlAnticipatedLineups.yaml`.

Superadmins manage global API-client webhook subscription inventory at
`/admin/webhooks` through Vue/Inertia. Desktop tables and mobile cards expose
configuration CRUD and filters, with encrypted secrets revealed only by a
privileged no-store request. Webhooks follows Admin Faceoffs in both account
menus. Inventory mutations do not send notifications. New canonical successful
operational revisions independently stage encrypted-destination outbox records;
projections workers deliver signed JSON or native Discord embeds with bounded
retries and recovery. Inventory shows safe latest delivery results.
Delivery authority: `docs/architecture/integrations/PredictionWebhookDelivery.yaml`.
Authority: `docs/architecture/integrations/WebhookSubscriptions.yaml`.

Operational default-stack predictions retain immutable revisions through
`NhlGamePredictionHistory` at the response-cache publication boundary. The admin
Game Predictions tab runs date ranges with `RunNhlGamePredictionJob`, displays
latest successful results, and exposes saved revision evidence. Authority:
`docs/architecture/stats/NhlGamePredictionHistory.yaml`. Custom-engine and private
workspace snapshots remain separate.

The public root and authenticated dashboard share the Vue NHL dashboard defined
by `docs/designs/diq-dashboard-desktop-design.png`, using the complete DynastyIQ
logo. `NhlDashboardController`, `NhlDashboardPayload`, and `NhlDashboardNews`
supply cached official NHL news, Top Players (original Last Night performers; Tonight/Trending per-stat cards with skater/goalie views and session-restored Top 10 tabs; nonblocking saved snapshots prepared per game on leaderboard), strict 5v5 forward-line results, transactions,
injuries and recent team/player form. Featured stories are excluded from Around
the NHL. `/games` remains the separate game index. Authority:
`docs/architecture/ui/NhlDashboard.yaml`.

Inertia pages use a dedicated `resources/js/inertia.js` entry and Vue `AppLayout`
for navigation, account controls, mobile drawers and toast feedback. Safe shared
shell props come from `HandleInertiaRequests`; account writes retain existing
endpoints. The root Blade file is only an HTML/asset/mount document. Legacy page
layouts and their Alpine bootstrap remain separate. Authority:
`docs/architecture/ui/InertiaAppShell.yaml`.

Tools → Schedule exposes a public Monday–Sunday team grid at `/tools/schedule`,
reading stored season participants and game metadata without importing data or
running predictions. Week navigation uses the Eastern calendar; each team retains
its zero-game row and weekly GP total. Weekly is the default tab; Off Nights lists
each current-season team’s abbreviation and remaining off-night counts for this week,
next two weeks, this month and season from today,
independently of the browsed week, using an inclusive
50%-of-season-teams-playing cutoff rather than fixed weekdays. Authority: `docs/architecture/ui/InertiaAppShell.yaml`.

Tools → Lines at `/tools/lines` lists current-season teams as accordions with
their own latest completed game's EV, PP and PK combinations. It reads prepared
strength summaries and memberships, ranking shared TOI and skipping groups that
reuse selected players within a strength. EV shows up to four forward trios and
three defensive pairs; PP and PK show up to two complete units each (five PP
skaters, three or four PK skaters). Display positions prioritize the game's busiest
faceoff taker at center, listed wings, and defensemen in back spots; extra forwards
fill remaining back spots. Names use first initial and surname with full-name
hover titles. Missing latest-game data remains unavailable.
Authority: `docs/architecture/stats/NhlStrengthOnIceStats.yaml` and
`docs/architecture/ui/InertiaAppShell.yaml`.

The shared Inertia mobile and desktop layout includes a compact dark scoreboard with date
controls and a Games link with a right chevron above a full-width strip. Horizontal browsing
updates the selected date and link, loading weeks with directional feedback and
retaining fetched dates locally for return navigation. Empty dates do not block
calendar browsing beyond stored schedule bounds. Its default date
rolls from yesterday to today at 11 a.m. America/Toronto. The browser-only
`games.scoreboard` route returns bounded compact facts without assembling lineups
or predictions. Completed header games use stored final scores without player-import
requirements; missing historical finals use a cached NHL fallback that persists
validated final scores. Authority: `docs/architecture/ui/InertiaAppShell.yaml`.

Desktop navigation sits above the scoreboard with the full home-linked DynastyIQ
logo at the left, eligible menu links in the middle and the account avatar at the right.

Private admin engine game prediction snapshots preserve diagnostic workspaces
with four rotating autosaves and fifty named copies per user. Controller/model:
`AdminEngineGamePredictionController`, `AdminEngineGamePrediction`; UI: SAT stack
detail. Interface: `/admin/admin-engine-game-predictions`. Example: restore a named
Production/Test comparison without recalculating. Authority:
`docs/architecture/admin/AdminEngineGamePredictions.yaml`.

Game prediction builds reuse copied input snapshots across stack engines and clear
them after each outer build. Different models and input arguments remain isolated;
engine simulations and qualification are not cached. Authority:
`docs/architecture/stats/NhlPredictionInputContext.yaml`.

Admin SAT Models includes a chronological next-game shot-bucket evaluation.
Its index manages named evaluation containers; new evaluations require saved
SAT/60 and TOI projections plus completed model-scoped pregame context and prepare strength-specific initial quarter/season
outlooks through bounded player jobs, stopping at Ready without game simulation.
Open leads to a Vue Outlook detail page with metric/strength filters, paginated
saved initial estimates, and a separate League Average row. History and comparison
columns remain unavailable until their evidence is saved; the page never dispatches work.
Existing historical results remain accessible separately.
The Games tab saves quarter-reference SAT/60 direction and L20/model-fallback TOI
forecasts for an explicit historical lineup, then automatically compares actuals
in a separate player-by-player phase before Predict Day advances to another game.
One resumable player checkpoint runs per projections job; saved forecasts are
immutable and quarter outlooks stay unchanged. Teams are sums of lineup players.
Predict Day persists the selected day's work in evaluation inputs and admits games
sequentially through the same prediction path, continuing independently of the browser.
Game reads publish compact selected-player display fields and server-aggregated
league rows; other games' raw player context never enters the browser payload.
Game inspection separates visiting/home skaters by position and goalies below,
with pregame team records and Train, LSeason, recent, and opponent-specific context.
Game Evaluation shot evidence uses the model's frozen Train buckets with confidence
at least 50% across history, quarters, Previous and Actuals; full strength-specific
ice time remains the denominator. Opening an older save refreshes its context and
comparisons through bounded jobs without replacing predictions. Simulate also includes
stale saved games, then skips them once their evidence refresh finishes.
Frozen baselines are compared with prior appearances by strength using durable,
single-player checkpoints, paged game preparation, stale-job fencing, and lightweight
progress polling. This does not change live predictions. Authority:
`docs/architecture/stats/NhlNextGameEvaluation.yaml`.

Game Prediction Rule 1 is agreed but not implemented: for each team's first
three regular-season games, blend lineup LSeason SAT/60 equally with the league
LSeason reference at the same strength and lineup-total scale. TOI/GP and live
predictions are unchanged. The canonical rule and league-cohort qualification
are recorded in `docs/architecture/stats/NhlNextGameEvaluation.yaml`.

The same authority records the agreed, unimplemented B2B classification: fourth
game in seven days has a separate combined effect, third-game B2Bs receive no
B2B-specific adjustment, and remaining B2Bs require separate calibration rather
than stacked penalties. It also records analysis-backed TOI Share guidance
(opening L20/LSeason, then L10 or equal L5/L10 shares) and SAT/60 guidance
(retain L20/LSeason stability), with cohort definitions and evidence. Adjustment
magnitudes and deployment remain undecided; existing prediction behavior is unchanged.

That authority also tracks three expected-goal research views: team xGF/xGA,
shooter xGF, and individual on-ice xGA. It records the retained SAT-bucket/SOG
probability definition, distinct exposure denominators, matched-history coverage,
L20/LSeason window findings, and schedule, venue, road-duration and opponent
associations. These are analysis candidates, not deployed xG forecasts or weights.


Game and goalie prediction inputs use separate SAT-model and historical services.
Model rates and TOI are paired per player; compatible model buckets reach the
defense/goalie calculation before totals are assembled. Missing individual defensive
inputs use F3/D3 peer rates and opportunity. Historical reports reuse the payload's
shared prediction entry point with a per-call model selection and selected-run
confidence evidence. No historical report supplies its own prediction formulas. See
`docs/architecture/stats/NhlPredictionInputServices.yaml` for authority.

Ambiguous lineup names use team context, then `pos_type`, with explicit `position`
only breaking remaining ties. Forward slot order does not imply position.
Authority: `docs/architecture/imports/NhlAnticipatedLineups.yaml`.

Public games pages poll asynchronously and replace pregame lineup/goalie display
with NHL live boxscore rosters and explicit starter flags. `BoxscoreRoster.vue`
renders provider player lists without inventing line combinations or changing
stored observations. Canonical behavior is in `NhlAnticipatedLineups.yaml`.

Started-game predictions read the cached NHL boxscore's designated starter before
pregame goalie choices and align dressed-roster G1 without rewriting observations.
See `docs/architecture/imports/NhlPlayerAvailability.yaml`.

The shared lineup text parser supports explicitly sectioned mixed-team roster
tables, filtering to the target team and inferring lines/pairs and goalie order
from the retained printed order. Ordinary line-combination validation is unchanged.

Lineup verification treats reported forward/defense deployment independently of
usual skater position. New evidence outside preseason rejects known different-team assignments but
allows unassigned players and prospects; reads do not apply this rule retroactively. See
`docs/architecture/imports/NhlAnticipatedLineups.yaml`.

Manual partner lineup submissions also accept X post URLs through the existing
X discovery service's targeted lookup, retaining manual attribution and reusing
bounded photo OCR. See `ServerToServerApiClients.yaml` and the official API guide.

Partner date lineup reads use `GET /api/nhl/lineups` and
`NhlAnticipatedLineupPayload::schedule` to expose both scheduled teams, verified
lineups, and the shared starting-goalie selection without imports or predictions.
The contract is documented in `docs/integrations/DIQ-API-Usage-Doc.md`; authority
remains `docs/architecture/integrations/ServerToServerApiClients.yaml`.

This document tracks **reusable abstractions, components, and architectural patterns**
used throughout the project.

Its purpose is to:

- Prevent duplicate abstractions
- Make intent explicit for future contributors, human or AI
- Serve as the architectural source of truth

This is an **index**, not a tutorial.

---

## Authority & References

- **Database schema** is inventoried in `docs/DB_SCHEMA.md`.
- **Enum-like values** are defined canonically in `docs/ENUMS.md`.
- **Development conventions** are defined in `docs/CONVENTIONS.md`.
- **New and materially touched UI** must follow `docs/UI_DESIGN.md`.
- This document must not duplicate enum values or table definitions except where needed to identify an interface.

---

## Entry Requirements

Each entry includes:

- **Name**
- **Type**
- **Location**
- **Purpose**
- **When to Use**
- **When Not to Use**
- **Public Interface**
- **Example Usage**

---

## Application Structure

### Highlightly NHL Client

**Purpose:** Fetch external hockey resources while retaining payloads and quota headers.

**Location:** `app/Services/HighlightlyNhlClient.php`, `config/apiurls.php`, `config/services.php`.

**Public Interface:** Eighteen resource methods returning Laravel HTTP responses; method mapping and setup are in `docs/integrations/HIGHLIGHTLY_NHL_API.md`.

**Example Usage:** `app(HighlightlyNhlClient::class)->teams(['league' => 'NHL'])->json()`.

**Authority:** `docs/architecture/integrations/HighlightlyNhlClient.yaml`.

The public `/lineups-test` Blade page uses the regular application layout and a
page-local Alpine module to browse Highlightly NHL games by Toronto date and
fetch both team lineups on selection. It defaults to September 29, 2026, retains
provider player lists, and does not create line combinations or import records.

### CapWages Team Lineups

**Purpose:** Display current CapWages lineups for both teams in a stored NHL matchup.

**Location:** `app/Services/CapWagesLineups.php`, `app/Http/Controllers/HighlightlyLineupsTestController.php`, `config/apiurls.php`.

**Public Interface:** `CapWagesLineups::forGame(NhlGame)` and the `/lineups-test` payload routes with `source=capwages`.

**Example Usage:** `app(CapWagesLineups::class)->forGame($game)`.

**Authority:** `docs/architecture/integrations/CapWagesTeamLineups.yaml`.

### Server To Server API Clients

**Name:** Server To Server API Clients
**Type:** Partner API Authentication Pattern
**Location:**
- `app/Models/ApiClient.php`
- `app/Console/Commands/CreateApiClientCommand.php`
- `app/Http/Middleware/AuthenticateApiClient.php`
- `app/Http/Controllers/Api/NhlReferenceController.php`
- `app/Http/Controllers/Api/NhlSeasonStatsController.php`
- `app/Http/Controllers/Api/NhlGamePredictionsController.php`
- `app/Services/NhlSeasonStatsPayload.php`
- `app/Services/NhlGamePredictionPayload.php`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `database/migrations/2026_07_27_000002_create_api_clients_table.php`
- `routes/api.php`

**Purpose:**
Authenticate scoped server-to-server API clients for partner-owned ingestion workflows without using human user sessions.

The canonical consumer-facing contract for all partner API usage is `docs/integrations/DIQ-API-Usage-Doc.md`.

**When to Use:**
Creating revocable API tokens, protecting partner API endpoints, or exposing scoped DynastyIQ reference/stat data to another server.

**When Not to Use:**
Browser sessions, user OAuth credentials, public unauthenticated APIs, or Discord bot runtime commands.

**Public Interface:**
- `api-client:create`
- `api.client`
- `api_clients`
- `/api/nhl-teams`
- `/api/nhl-players`
- `/api/nhl-season-stats`
- `/api/nhl-game-predictions`
- `/api/nhl-starting-goalies`
- `/api/nhl-injuries`
- `/api/nhl-anticipated-lineups`
- `docs/integrations/DIQ-API-Usage-Doc.md`

NHL season stats supports `stat_group` and `window_key` request slicing for bounded partner imports, including goalie-specific rows when qualifying goalie data exists. NHL game predictions resolve `nhl_game_id` to scheduled teams and require resolved starting goalies.

**Example Usage:**
```bash
php artisan api-client:create partner-app --scope=nhl-reference:read --scope=nhl-stats:read
```

---

### Scheduled Process Manager

Game Import rows support run-scoped Pause, Resume and Cancel for discovery,
Full and scoped processing. Admission stops during Pause; cancellation fences
uncommitted database work and leaves workers alive. Durable checkpoints and
generations prevent stale jobs from reviving a restarted run. Authority:
`docs/architecture/imports/NhlGameImportRunControl.yaml`.
Parent locks remain compatible with progress foreign-key locks. Cancel/Resume
separate lifecycle fences from progress cleanup, and stage successors wait for
source writes to commit.

Failed on-ice process rows also offer Resume once live claims drain. Recovery
retains completed games and source exclusions, starts a fresh games-processing
batch for unfinished games, and fences old jobs/callbacks with a new generation.
Normal paused batches keep their existing behavior. Queue-admission failure stays
retryable; normal exactly-once season-sync finalization is retained.

Scheduled process timing is incrementally centralized in `ScheduledProcessManager`
and `scheduled_processes`, covering NHL game discovery and model-specific pregame
context updates. The Games Import Pipeline and SAT Model rows expose their own
toggle and settings drawer. Pregame updates create durable context runs and use the
existing bounded orchestrator; `GamesDiscovered` starts opted-in scheduled game
processing after commit. Manual UI and CLI discoveries remain Ready for an
explicit processing selection; their payload disables automatic Full processing.
Canonical authority:
`docs/architecture/application/ScheduledProcessManager.yaml` and
`docs/architecture/imports/NhlDiscoveryPipeline.yaml`.

### Laravel Application Shell

**Name:** Laravel Application Shell
**Type:** Framework Pattern
**Location:**
- `routes/web.php`
- `routes/api.php`
- `app/Http/Controllers/`
- `resources/views/`
- `resources/js/app.js`
- `app/Http/Middleware/HandleInertiaRequests.php`

**Purpose:**
Provide the primary authenticated and public web application using Laravel, Jetstream/Fortify, Blade, Alpine, staged Inertia/Vue pages, Tailwind, Livewire, queues, and Vite.
Horizon isolates twenty-five `projections` workers for model builds and evaluations, five `default` workers for ordinary work, five `fantrax` workers, and two time-sensitive `lineups` workers per instance. Public stats preparation has two additional dedicated `leaderboard` workers. Model coordinators and child batches use `projections`; existing queued work retains its original routing.
Dashboard authorization is owned by `app/Providers/HorizonServiceProvider.php` and restricted to the dedicated production host behind Nginx Basic Authentication. See `docs/architecture/application/LaravelApplicationShell.yaml` and `docs/operations/horizon-dashboard.md`.

**When to Use:**
Adding first-party HTTP routes, controllers, views, approved Inertia pages, request validation, policies, jobs, and application JavaScript.

**When Not to Use:**
Discord bot runtime code, which lives under `diq-bot/`, or external scripts that should remain outside Laravel.

**Public Interface:**
- Laravel route definitions
- Blade views and components
- Inertia page components
- Vite-managed JavaScript entrypoints
- Laravel queues and jobs

**Example Usage:**
```php
Route::get('/stats', [StatsController::class, 'index'])->name('stats.index');
```

---

### Product Analytics

**Name:** Product Analytics
**Type:** First-Party Analytics Pattern
**Location:**
- `app/Http/Controllers/AnalyticsController.php`
- `app/Services/AnalyticsTracker.php`
- `resources/js/analytics-tracker.js`
- `database/migrations/*_create_analytics_tables.php`

**Purpose:**
Capture first-party page view and engagement events for anonymous and authenticated users while preserving later identity linking.

**When to Use:**
Recording product usage, visible-tab engagement, explicitly tagged UI actions, and linking anonymous visitor history after authentication.

**When Not to Use:**
Import/sync auditing, billing events, authorization/security audit logs, raw form contents, private content, third-party presence, or external analytics payloads.

**Public Interface:**
- `analytics.events.store`
- `AnalyticsTracker::track()`
- `data-track` browser attributes

**Example Usage:**
```js
enqueue('page_view', { title: document.title });
```

---

### Yahoo Fantasy Player Import

**Name:** Yahoo Fantasy Player Import
**Type:** External Platform Import Pattern
**Location:**
- `app/Models/YahooFantasyConnection.php`
- `app/Models/YahooPlayer.php`
- `app/Services/YahooFantasyClient.php`
- `app/Services/YahooFantasyPlayerImporter.php`
- `app/Jobs/ImportYahooPlayersPageJob.php`
- `app/Http/Controllers/Admin/YahooOAuthProbeController.php`
- `app/Http/Controllers/Admin/YahooPlayerImportController.php`
- `database/migrations/*_create_yahoo_fantasy_connections_table.php`
- `database/migrations/*_create_yahoo_players_table.php`

**Purpose:**
Persist user-owned Yahoo Fantasy OAuth access and stage Yahoo Fantasy hockey player records before matching them to canonical DynastyIQ players.

**When to Use:**
Connecting a user's Yahoo Fantasy Sports OAuth grant, importing Yahoo Fantasy hockey player collection pages, and preserving Yahoo player resource keys and raw payloads for later identity matching.

**When Not to Use:**
Yahoo league, team, roster, standings, scoring settings, transaction sync, or canonical player creation.

**Public Interface:**
- `integrations.yahoo.redirect`
- `integrations.yahoo.callback`
- `admin.yahoo.oauth.redirect`
- `admin.yahoo.oauth.callback`
- `admin.yahoo.players.import`
- `ImportYahooPlayersPageJob`
- `YahooFantasyConnection`
- `YahooFantasyClient::fantasyXmlForConnection()`
- `YahooPlayer`
- `YahooFantasyPlayerImporter::importPage()`
- `YahooFantasyPlayerImporter::import()`

**Example Usage:**
```php
ImportYahooPlayersPageJob::dispatch($connection->id, $importRun->id, 0, 25);
```

---

### Discord Bot Runtime

**Name:** Discord Bot Runtime
**Type:** External Node Service
**Location:**
- `diq-bot/bot.js`
- `diq-bot/features/connect.js`
- `diq-bot/features/user-teams.js`
- `diq-bot/features/assign-fantrax-roles.js`

**Purpose:**
Run Discord-specific behavior outside Laravel while consuming Laravel HTTP APIs and broadcast events.

**When to Use:**
Discord slash/context commands, guild-member event handling, Discord role assignment, and bot-side realtime reactions.

**When Not to Use:**
Laravel web routes, domain persistence, or app authorization rules.

**Public Interface:**
- Discord bot process
- Laravel API endpoints under `/api/discord/*`
- `/diq connect`
- Reverb/Pusher channel events emitted by Laravel

**Example Usage:**
```js
// Bot feature code calls Laravel API endpoints to resolve Discord user team data.
```

### Sortable List

**Name:** Sortable List
**Type:** Frontend Component
**Location:**
- `resources/js/components/SortableList/sortable-list.js`

**Purpose:**
Provide reusable native drag-and-drop row reordering for page-local lists that persist ordered item identifiers through page-owned endpoints.

**When to Use:**
Settings, navigation, or option lists where the current user can manually reorder rows and the page owns the persistence contract.

**When Not to Use:**
Cross-list dragging, rich board interactions, or server-ranked lists where manual row order is not a user preference.

**Public Interface:**
- `mountSortableList()`
- `mountSortableLists()`
- `data-sortable-list`
- `data-sortable-row`
- `data-sortable-id`
- `data-sortable-handle`
- `sortable-list:changed`
- `sortable-list:saved`
- `sortable-list:failed`

**Example Usage:**
```html
<div data-sortable-list data-sortable-url="/leagues/order" data-sortable-payload-key="league_ids">
    <div data-sortable-row data-sortable-id="1">
        <button type="button" draggable="true" data-sortable-handle>Move</button>
    </div>
</div>
```

---

### NHL HTML PBP Verification

**Name:** NHL HTML PBP Verification
**Type:** NHL Import Enrichment Pattern
**Location:**
- `app/Services/NhlHtmlPbpReportLocator.php`
- `app/Services/NhlHtmlPbpReportParser.php`
- `app/Services/VerifyNhlHtmlPlayByPlay.php`
- `app/Jobs/VerifyHtmlPbpNhlJob.php`

**Purpose:**
Compare imported API play-by-play against the official NHL HTML play-by-play report, persist reviewable source mismatches, and enrich linked unit shifts with contextual player positions. Penalty-shot attempts are skipped for normal on-ice mismatch reporting because the HTML report exposes shooter-goalie participants while shiftcharts expose normal shift-window skaters. Right-rail payload availability and HTML play-by-play report availability are stored as separate source status rows.

Verification reads game-local jersey, membership, event-link and boundary evidence
in batches and resolves comparisons in memory. Deduplicated position updates use
bounded natural-key upserts, preserving row IDs and creation timestamps under
the existing game transaction/cancellation fence. This applies to subsequent
verification calls without relocating queued jobs or changing their timeouts.
Authority: `docs/architecture/imports/NhlGameDataImportServices.yaml`.

**When to Use:**
After API PBP rows are imported and linked to unit shifts, when source verification or shift-level position enrichment is needed.

**When Not to Use:**
Replacing API PBP as the canonical event source, replacing stats REST shiftcharts when they are available, treating penalty-shot shooter-goalie participants as a normal on-ice unit, or blocking the core game import pipeline.

**Public Interface:**
- `VerifyHtmlPbpNhlJob`
- `VerifyNhlHtmlPlayByPlay::verify()`
- `NhlHtmlPbpReportLocator::playByPlayUrl()`
- `NhlHtmlPbpReportParser::parse()`

**Example Usage:**
```php
app(VerifyNhlHtmlPlayByPlay::class)->verify($gameId);
```

---

### Fantrax Draft State Sync

**Name:** Fantrax Draft State Sync
**Type:** External Platform Sync Pattern
**Location:**
- `app/Services/SyncFantraxDraftState.php`
- `app/Jobs/SyncFantraxDraftStateJob.php`
- `app/Console/Commands/FantraxDraftsPollCommand.php`
- `app/Events/DraftPickMade.php`

**Purpose:**
Fetch Fantrax draft payloads and mirror them into canonical Draft Central tables.
Division-scoped draft rows include provider division context in their provider pick key, and pending rows without a provider player id do not emit pick-made events.
User-facing division-scoped Draft Central reads in the /leagues experience default users to their own Fantrax division or pool, including commissioner users.
DraftPickMade may open a minimal current platform roster membership for the drafting team before the next full Fantrax roster refresh.

**When to Use:**
Polling Fantrax draft payloads, comparing latest provider draft rows against canonical draft picks, and emitting events when a previously unmade canonical pick receives a Fantrax player id.
Discord draft announcement cards use skater columns GP/G/A/PTS and goalie columns GP/W/SV/SV% based on canonical or provider position.

**When Not to Use:**
Rendering the draft window directly from Fantrax cache tables, storing every raw polling snapshot, or rebuilding full Fantrax rosters.

**Public Interface:**
- `SyncFantraxDraftState::sync`
- `SyncFantraxDraftState::syncPayloads`
- `SyncFantraxDraftStateJob`
- `fantrax:drafts:poll`
- `DraftPickMade`

**Example Usage:**
```php
SyncFantraxDraftStateJob::dispatch($platformLeague->id);
```

---

### League Provider Binding

**Name:** League Provider Binding
**Type:** Domain Binding Pattern
**Location:**
- `app/Models/League.php`
- `app/Models/LeaguePlatformLeague.php`
- `app/Models/PlatformLeague.php`
- `app/Services/LeagueProviderBindingService.php`
- `app/Http/Controllers/LeaguesController.php`
- `docs/architecture/community/LeagueProviderBinding.yaml`

**Purpose:**
Preserve durable community-facing league identity while allowing provider league bindings to be scoped, archived, and migrated over time.

**When to Use:**
Attaching, re-adding, or preparing migration for provider-backed community league wrappers.

**When Not to Use:**
Duplicating provider-owned `platform_leagues` rows or silently repointing a league wrapper to a different provider source.

**Public Interface:**
- `LeagueProviderBindingService::scopeOptions()`
- `LeagueProviderBindingService::attach()`
- `LeagueProviderBindingService::attachAllScopes()`
- `LeagueProviderBindingService::migrate()`
- `League::activePlatformBinding()`
- `League::activePlatformLeague()`
- `League::activePlatformScope()`
- `PlatformLeague::activeLeagueForScope()`
- `LeaguePlatformLeague`
- `organizations.leagues.provider-binding.update`
- `league_platform_league`

**Example Usage:**
```php
$league = $platformLeague->activeLeagueForScope('division', 'east');
```

---

### Platform League Settings Resolution

**Name:** Platform League Settings Resolution
**Type:** External Platform Settings Pattern
**Location:**
- `app/Services/PlatformLeagueSettingsResolver.php`
- `app/Models/PlatformLeagueUserSetting.php`
- `database/migrations/*_create_platform_league_user_settings_table.php`

**Purpose:**
Resolve league settings from shared commissioner/league-admin authority, manager-local fallback settings before a league admin is connected, and approved manager-planning overlays such as team buyout/retention adjustments.

**When to Use:**
Reading or saving fantasy platform league settings that managers may need before commissioner authority exists, or resolving Cap tab planning settings that may be shared by league authority while preserving manager-local planning overlays.

**When Not to Use:**
Provider raw payload sync, NHL imports, or scoring category row persistence.

**Public Interface:**
- `PlatformLeagueSettingsResolver::resolve`
- `PlatformLeagueSettingsResolver::save`
- `PlatformLeagueSettingsResolver::canManage`
- `platform_league_user_settings`

**Example Usage:**
```php
$resolved = app(PlatformLeagueSettingsResolver::class)->resolve($platformLeague, $user);
```

---

### Stats Payload Pipeline

**Name:** Stats Payload Pipeline
**Type:** Backend Read Model Pattern
**Location:**
- `app/Support/Stats/StatsQueryContext.php`
- `app/Support/Stats/StatsFilterSet.php`
- `app/Support/Stats/SeasonStatsPayloadRequest.php`
- `app/Support/Stats/RangeStatsPayloadRequest.php`
- `app/Support/Stats/StatsQueryFilterApplier.php`
- `app/Support/Stats/StatsFilterSchemaProvider.php`
- `app/Support/Stats/StatsDerivedFilterApplier.php`
- `app/Support/Stats/StatsPayloadAssembler.php`
- `app/Support/Stats/StatsPayloadBuilder.php`
- `app/Support/Stats/LeagueStatsOwnershipHydrator.php`
- `app/Support/Stats/LeagueStatsPerspectiveFactory.php`
- `app/Support/Stats/LeagueStatsPlayerUniverseFilter.php`
- `app/Support/FantraxViewerScope.php`
- `app/Http/Controllers/StatsController.php`
- `resources/js/pages/stats-payload-client.js`
- `resources/js/pages/stats-filter-state.js`
- `resources/js/pages/stats-schema-adapter.js`
- `resources/js/pages/stats-column-group-adapter.js`
- `resources/js/pages/stats-page.js`
- `resources/js/pages/Stats/Index.vue`
- `resources/js/pages/Stats/Mobile/PlayerCardList.vue`
- `resources/js/pages/Stats/Mobile/PlayerCard.vue`
- `resources/js/pages/Stats/Desktop/PlayerRows.vue`
- `resources/js/pages/Stats/Desktop/PlayerRow.vue`
- `resources/js/pages/Stats/Desktop/PlayerAvatar.vue`
- `resources/js/pages/Stats/Desktop/LeagueOwnerRows.vue`
- `resources/js/pages/Stats/Desktop/StatCellsRow.vue`
- `resources/js/pages/Stats/Desktop/OwnerRow.vue`

**Purpose:**
Build stats payloads through explicit request context, parsed filters, schema metadata, row assembly, and frontend payload consumption boundaries.
Stats report UIs should consume server JSON payloads and apply sort, display-mode, and filter interactions without full page refreshes.
The `/stats` Inertia page receives initial stats payload props from `StatsController` and continues refreshing filter-driven data through the stats payload JSON endpoint.
The `/stats` frontend may switch Total, P/GP, and Per 60 presentation locally from backend-provided `__slice_totals`, GP, and total TOI source fields without issuing a new payload query.
League stats ownership hydration uses the shared Fantrax viewer scope resolver so division-scoped Fantrax league reads expose ownership only from the viewer's own division or pool.

**When to Use:**
League stats payloads, perspective-driven player stats payloads, JSON-fed stats report views including stats unit reports, prospects and draft-player stats payloads, and stats query/schema/row assembly refactors.

**When Not to Use:**
NHL import aggregation pipelines, Discord bot runtime, or one-off admin reports that do not expose the stats payload contract.

**Public Interface:**
- `StatsQueryContext`
- `StatsFilterSet`
- `SeasonStatsPayloadRequest`
- `RangeStatsPayloadRequest`
- `StatsQueryFilterApplier`
- `StatsFilterSchemaProvider`
- `StatsDerivedFilterApplier`
- `StatsPayloadAssembler`
- `StatsPayloadBuilder`
- `LeagueStatsOwnershipHydrator`
- `LeagueStatsPerspectiveFactory`
- `LeagueStatsPlayerUniverseFilter`
- `FantraxViewerScope`
- `StatsController::leaguePayload()`
- `StatsPayloadClient`
- `StatsFilterState`
- `StatsSchemaAdapter`
- `StatsColumnGroupAdapter`
- `StatsController::index()`
- Stats payload JSON contract
- `window.DIQ.mountStatsPage`

**Example Usage:**
```php
$context = StatsQueryContext::fromRequest($request, $league, null, $defaultPerspectiveSlug);
$filterSet = StatsFilterSet::fromRequest($request);
$payload = app(LeagueStatsPlayerUniverseFilter::class)->filter($payload, $league);
```

---

### NHLe League Factors

**Name:** NHLe League Factors
**Type:** Versioned Reference Data
**Location:**
- `app/Models/NhleLeagueFactor.php`
- `app/Support/Stats/NhleLeagueFactorResolver.php`
- `app/Support/Stats/NhleProspectLens.php`
- `app/Console/Commands/AuditNhleLeagueMappingsCommand.php`
- `database/migrations/*_create_nhle_league_factors_table.php`
- `database/seeders/NhleLeagueFactorSeeder.php`
- `docs/import-templates/nhle-league-factors-2026.md`

**Purpose:**
Store source-versioned league translation factors used to present non-NHL prospect production through an explicit NHLe lens.

**When to Use:**
Seeding annual NHLe league factor reference data, mapping imported prospect league codes to source NHLe league rows, or adding read-time prospect projections that explicitly request NHLe-adjusted output.

**When Not to Use:**
Replacing raw imported player statistics, deriving NHL game/event totals, or applying fantasy league scoring rules.

**Public Interface:**
- `NhleLeagueFactor`
- `NhleLeagueFactorResolver`
- `NhleProspectLens`
- `stats:nhle-audit`
- `NhleLeagueFactorSeeder`
- `nhle_league_factors`
- `docs/import-templates/nhle-league-factors-2026.md`

**Example Usage:**
```php
$factor = NhleLeagueFactor::query()
    ->where('source', 'nl_ice_data')
    ->where('source_version', '2026')
    ->whereJsonContains('mapped_league_codes', 'USHL')
    ->first();
```

---

### Prospect Eligibility

**Name:** Prospect Eligibility
**Type:** Domain Service
**Location:**
- `app/Services/ProspectEligibilityService.php`
- `app/Services/ImportNHLPlayer.php`
- `app/Console/Commands/RefreshNhlProspectFlagsCommand.php`

**Purpose:**
Determine and persist DynastyIQ prospect flags from local draft evidence and imported legacy stats instead of provider caller context.
Prospects must be NHL-drafted, younger than 26 on the September 15 evaluation cutoff, under the NHL regular-season games-played limit, and active in current non-NHL legacy stats.
The default drafting mode retains that activity requirement. Reporting passes
`for_drafting: false` to accept NHL activity in the same evaluation window too.
Rookie Leaders uses the separate season-rookie bulk method, counting NHL GP only
before the displayed season and using that season's age cutoff. Current games
cannot remove a rookie; stored drafting flags remain unchanged. Authority: `docs/architecture/imports/ProspectEligibility.yaml`.

**When to Use:**
Recomputing `players.is_prospect`, recomputing `stats.is_prospect` after NHL landing stats imports, or building future prospect-label audits.
Use `nhl:isprospects` for operator-triggered backfills after imported stats or identity links change.

**When Not to Use:**
Award-specific Calder eligibility modeling, stats row import replacement, or NHL player identity matching.

**Public Interface:**
- `ProspectEligibilityService::isProspect()`
- `ProspectEligibilityService::evaluationSeasonIds()`
- `ProspectEligibilityService::eligibleNhlPlayerIds()`
- `ProspectEligibilityService::eligibleSeasonRookieNhlPlayerIds()`
- `nhl:isprospects`

**Example Usage:**
```php
$isProspect = app(ProspectEligibilityService::class)->isProspect($nhlPlayerId);
```

---

## Authorization & Identity

### Role and Organization Authorization

**Name:** Role and Organization Authorization
**Type:** Authorization Pattern
**Location:**
- `app/Models/User.php`
- `app/Models/Role.php`
- `app/Models/RoleUser.php`
- `app/Http/Middleware/SuperAdminMiddleware.php`
- `app/Http/Middleware/AdminLifecycleMiddleware.php`
- `database/seeders/RoleSeeder.php`

**Purpose:**
Authorize users through global roles and organization-scoped role assignments.

**When to Use:**
Admin route protection, community administration, organization settings, and role-aware UI visibility.

**When Not to Use:**
Replacing backend policies, bypassing route middleware, or encoding one-off UI-only access rules.

**Public Interface:**
- `User::roles()`
- `User::organizations()`
- `admin.super` middleware
- `admin.lifecycle` middleware

**Example Usage:**
```php
Route::middleware(['admin.super', 'admin.lifecycle'])->group(function () {
    Route::get('/admin/imports', [ImportsController::class, 'index']);
});
```

---

### Perspective Policy

**Name:** Perspective Policy
**Type:** Authorization Policy
**Location:**
- `app/Policies/PerspectivePolicy.php`
- `app/Models/Perspective.php`
- `app/Http/Controllers/PerspectiveController.php`

**Purpose:**
Control who can create, update, delete, and view user or organization-owned stats perspectives.

**When to Use:**
Any mutation or non-public access check for saved perspective records.

**When Not to Use:**
General route authorization outside the perspective domain.

**Public Interface:**
- `PerspectivePolicy`
- `Perspective::forUser()`

**Example Usage:**
```php
$this->authorize('update', $perspective);
```

---

### Social Account Identity

**Name:** Social Account Identity
**Type:** OAuth Identity Pattern
**Location:**
- `app/Models/SocialAccount.php`
- `app/Http/Controllers/Auth/SocialiteCallbackController.php`
- `routes/web.php`

**Purpose:**
Link external OAuth identities, currently Discord, to application users.

**When to Use:**
Discord login, external identity lookup, and future first-party OAuth provider account linkage that authenticates users.

**When Not to Use:**
Provider integrations that are organization-owned service connections, such as Patreon provider accounts.

**Public Interface:**
- `/auth/discord/redirect`
- `/auth/discord/callback`
- `SocialAccount`

**Example Usage:**
```php
return Socialite::driver('discord')
    ->scopes(['identify', 'email'])
    ->redirect();
```

---

## Community & Membership

### Community Notification Configuration

Explicit Play/Send now actions use the separate community manual-report outbox:
`docs/architecture/community/CommunityNotificationDelivery.yaml`. It snapshots
configuration, builds stored-fact reports on projections workers and records
remote confirmation. Saved schedules remain inactive.

Community-owned report configurations and encrypted webhook destinations are
managed through the Vue Notifications tab. The report catalog supplies compatible
filters and saved daily/weekly schedule intent. CRUD never generates reports,
contacts a receiving URL or dispatches delivery work. The global partner webhook
inventory remains separate. Canonical authority:
`docs/architecture/community/CommunityNotificationConfiguration.yaml`.

### Organization Community Model

**Name:** Organization Community Model
**Type:** Domain Pattern
**Location:**
- `app/Models/Organization.php`
- `app/Models/OrganizationLeague.php`
- `app/Models/Membership.php`
- `app/Models/MembershipTier.php`
- `app/Models/MemberProfile.php`
- `app/Http/Controllers/CommunitiesController.php`
- `app/Http/Controllers/CommunityMemberController.php`
- `app/Http/Controllers/CommunityTierController.php`

**Purpose:**
Represent communities as organizations with leagues, members, member profiles, membership tiers, and provider-backed memberships.

**When to Use:**
Community hub pages, organization-level league linkage, member management, and tier management.

**When Not to Use:**
User authentication identity, raw Discord guild state, or provider-specific sync internals.

**Public Interface:**
- `communities.index`
- `communities.members.*`
- `communities.tiers.*`
- Organization and membership Eloquent relationships

**Example Usage:**
```php
$memberships = $organization->memberships()->with(['user', 'tier'])->get();
```

---

### Community Hub Layout

The `/communities` index uses `Communities/Index.vue` and `CommunityWorkspace.vue`
within the standard Inertia AppLayout. The approved community notification
reference defines the default dark/cyan treatment, sidebar, arena identity banner
and compact report inventory. Gear, Copy, Trash and Play remain directly visible.
Tabs precede identity; mobile uses a small name/settings row and actionable totals.
Home reuses the inventory's three-row overview beside linked services; the full
Notifications tab retains its search and configuration tools. The desktop sidebar
selects communities without duplicating the Leagues tab.
League panels consume normalized draft JSON;
the legacy Blade hub remains available for unmigrated detail routes. Shared state
factories live in `resources/js/components/community-state.js`. See the canonical
community YAML files for navigation, authorization and lifecycle requirements.

**Name:** Community Hub Layout
**Type:** UI Layout Pattern
**Location:**
- `app/View/Components/CommunityHubLayout.php`
- `resources/views/components/community-hub-layout.blade.php`
- `resources/views/layouts/community-hub.blade.php`
- `resources/js/components/CommunityHubLayout.js`
- `resources/js/community-hub.js`

**Purpose:**
Provide the shared community hub shell, layout, and progressive enhancement behavior.

**When to Use:**
Community pages that share hub navigation, organization context, and common page chrome.

**When Not to Use:**
Global app navigation, standalone admin pages, or non-community public pages.

**Public Interface:**
- `<x-community-hub-layout>`
- `resources/js/community-hub.js`

**Example Usage:**
```blade
<x-community-hub-layout :organization="$organization">
    ...
</x-community-hub-layout>
```

---

### Community Members Store

**Name:** Community Members Store
**Type:** Frontend State Module
**Location:**
- `resources/js/components/community-members-store.js`
- `resources/js/components/__tests__/community-members-store.test.js`
- `resources/views/communities/_desktop-memberships.blade.php`

**Purpose:**
Manage page-local member and tier UI state for community membership screens.

**When to Use:**
Interactive community membership/tier CRUD behavior on the community hub.

**When Not to Use:**
Global app state, backend authorization, or unrelated page modules.

**Public Interface:**
- Community member store factory exported from `community-members-store.js`

**Example Usage:**
```js
// Mounted from community hub JavaScript for membership UI behavior.
```

---

### League Show View Model

**Name:** League Show View Model
**Type:** View Model / DTO Pattern
**Location:**
- `app/ViewModels/LeagueShowViewModel.php`
- `app/DTO/LeagueShowDto.php`
- `app/Http/Controllers/LeagueController.php`
- `app/Http/Controllers/CommunityLeagues.php`

**Purpose:**
Prepare league detail data for Blade without spreading query and transformation logic through views.

**When to Use:**
League detail pages that need organization, platform league, teams, roster, drafting, and availability context.

**When Not to Use:**
Raw API endpoints, import services, or low-level model relationships.

**Public Interface:**
- `LeagueShowViewModel`
- `LeagueShowDto`

**Example Usage:**
```php
$dto = $leagueShowViewModel->toDto();
```

---

### Shared Roster Sheets

**Authority:** `docs/architecture/ui/LeagueRosterSheet.yaml`

Shared-page entry renders saved roster and pick data without a provider call,
freshness gate or dispatched job. Token-bound team scope is applied before roster,
provider-stat and contract-code queries; scoring dictionary relations are loaded
in batches. Existing automated league/draft workers own updates.

The public `/shared/rosters/{token}` Stats and Cap tabs share `RosterSheet.vue`.
They preserve source roster order and group/disclosure state, using the compact
Cap-style identity and compact rows; Stats values stay plain text and Cap values stay boxed. Pro opens; Minors and Owned Draft Picks start
collapsed. The public cap-summary strip is omitted; authenticated `/leagues`,
financial calculations and token access are unchanged.

### Platform Team Roster Share Links

Preferred public URLs use `/public/r/{shortcode}` and its `players-payload`
subpath. Existing long-token routes remain valid aliases of the same share row.
Random twelve-character aliases are encrypted with a unique hashed lookup;
new model creations assign them, and the additive migration backfills older rows
without changing original tokens or validity. Copy Link prefers the short URL.


**Name:** Platform Team Roster Share Links
**Type:** Public Token Sharing Contract
**Location:**
- `app/Models/PlatformTeamRosterShareLink.php`
- `app/Http/Controllers/PlatformTeamRosterShareLinkController.php`
- `app/Http/Controllers/LeagueController.php`
- `resources/views/communities/leagues/show.blade.php`
- `resources/js/pages/Leagues/SharedRoster.vue`
- `resources/js/pages/Leagues/SharedRosterCap.vue`
- `resources/js/pages/Leagues/shared-roster.js`

**Purpose:**
Allow league commissioners to create revocable public roster URLs for a single platform team without requiring the future roster viewer to have an account.
Public roster reads show that team's current-season league category stats or
weighted fantasy points, with separate skater/goalie tables and explicit missing
values. Owned future assets from saved Fantrax inventory and remaining unspent
canonical slots appear by saved draft/year and round;
other teams' draft boards remain private. Scoring and provider-vs-NHL provenance
follow `community/PlatformTeamRosterShareLinks.yaml`.
Owned picks precede Players without a public draft tab. Minor-roster players
follow pro Goalies in separate skater/goalie tables using current-season
regular-season `stats` rows with basic totals and actual league/team context.
Pro rows include current-season Cap Hit using the existing custom-salary/NHL
contract basis. All roster sections retain the Teams view's existing position/slot
ordering, including utility and bench players.
The shared view uses a compact graphite header, wrapping pick chips and one
responsive sortable table per section with the same value formatter. Age and pro Cap Hit
precede statistics; responsive markup retains source order and token scope.
The public route renders Vue/Inertia AppLayout with standard navigation and
scoreboard. Cap initializes the locked team from the supplied data and reuses
existing cap math without writes. Local column sorting is shared by desktop and
mobile, independent per group, with plain active-heading arrows and a text
roster-order reset. There are no sort dropdowns or separate direction buttons. Legacy Blade
templates remain available to legacy consumers but are not this route's renderer.
Pro skater/goalie tables share a Pro Roster accordion, open by default. Minor
tables share an initially collapsed Minor League accordion. Both operate locally
and independently with accessible, reduced-motion-aware disclosure controls.
The shared Cap sheet restores compact identity columns and boxed season values,
with existing indigo RFA/green UFA expiry treatments. Stats uses the same compact
renderer and section/order state. The public cap-space/summary/limit strip is
omitted; existing financial helpers and read-only scope remain authoritative.
The complete shared shell canvas is graphite. Existing draft sync saves the
validated latest future asset inventory in league settings, even without draft
results; reads use current ownership and original-team labels without provider
calls. Future-covered years replace draft-event slots in this display. Existing
leagues require their next league/draft refresh to populate the inventory.

**When to Use:**
Commissioner-facing workflows that need a temporary public roster view for one orphan team.

**When Not to Use:**
Authenticated manager league access, league-wide public exports, or permanent public league pages.

**Public Interface:**
- `community.leagues.teams.roster-share-links.*`
- `shared.rosters.show`
- `shared.rosters.players-payload`

**Example Usage:**
```php
$token = PlatformTeamRosterShareLink::newPlainToken();
```

---

## Stats & Player Data

### NHL SAT Engines

Stack-level Predict today shares ordinary priority delegation for the explicitly viewed stack. Individual Engine actions remain independent diagnostics; see `docs/architecture/stats/NhlSatEngineStacks.yaml`.
Every Engine accordion lists all games, showing actual attempts or the earlier picking Engine's name without recalculation.

New discoveries use optional fixed weights, independent confidence bounds and percentage-spread constraints. Confidence/spread search precedes variable weight search; existing runs retain legacy semantics. See `docs/architecture/stats/NhlSatEngines.yaml`.

Discovery submission queues one background dispatcher; durable pages of 100 feed Horizon without holding the web request open. Dispatch retries preserve the cursor and saved results; exhausted retries pause with a Resume action.
Evaluation and ranking retries restore interrupted downstream handoffs even after results were committed, retaining the worker connection and existing stage cursor without recounting saved work. See the canonical engine architecture for recovery boundaries.
Paged discoveries publish each completed weight pair's candidates on its finishing worker while other pairs are still evaluating; stage advancement still waits for all predictions and rankings.

**Purpose:** Save prediction settings and run model-dependent historical build/discovery evaluations.

**Location:** `app/Services/NhlSatEngineEvaluator.php`, `app/Services/NhlSatEngineSettings.php`,
`app/Models/NhlSatEngine.php`, `app/Models/NhlSatEngineCandidate.php`, `app/Models/NhlSatEngineRun.php`,
`app/Http/Controllers/Admin/NhlSatEngineController.php`,
`app/Jobs/EvaluateNhlSatEngineGameJob.php`, `app/Jobs/DispatchNhlSatEngineGamesJob.php`, `app/Jobs/RankNhlSatEngineCandidatesJob.php`,
and `resources/js/pages/Admin/SatEngines/`.

**Interface:** `/admin/nhl-sat-engines` for CRUD and engine builds; `/discover` for
model-dependent game/team scope and automatic discovery; `/runs/{run}` for
progress, ranked candidates, actual totals and candidate adoption.

**Example:** Discover settings for the first five game days of Sep2026's test
season, automatically refining offense/defense weights and searching score gaps and confidence intervals, filtering the complete candidate set, then create an engine directly from an evaluated result row, including while discovery continues. Engines are selected for ordinary prediction only through the default saved stack. Canonical invariants: `docs/architecture/stats/NhlSatEngines.yaml`.

### NHL SAT Engine Stack Analysis

**Purpose:** Recommend analysis-only, ordered discovery candidate stacks by repeatedly adding the highest-win positive contributor on previously uncovered games.

**Canonical invariants:** `docs/architecture/stats/NhlSatEngineStackAnalysis.yaml`.

### NHL SAT Engine Stacks

**Purpose:** Persist reviewed candidate recommendations as named, ordered saved engines and select the default stack for live prediction delegation.

**Canonical invariants:** `docs/architecture/stats/NhlSatEngineStacks.yaml`.

### NHL SAT Models

**Name:** NHL SAT Models
**Type:** Versioned SAT Model Registry
**Location:**
- `app/Http/Controllers/Admin/NhlModelRunController.php`
- `app/Events/NhlSatModelUpdated.php`
- `app/Jobs/BuildNhlSatModelEntityProfileForEntityJob.php`
- `app/Jobs/BuildNhlSatModelEntityProfilesJob.php`
- `app/Jobs/LoadNhlSatModelProfileBatchJob.php`
- `app/Jobs/BuildNhlSatModelEntityRateComparisonForEntityJob.php`
- `app/Jobs/BuildNhlSatModelEntityRateComparisonsJob.php`
- `app/Jobs/BuildNhlSatModelEntityRateProjectionForEntityJob.php`
- `app/Jobs/BuildNhlSatModelEntityRateProjectionsJob.php`
- `app/Jobs/BuildNhlSatModelEntityToiProjectionForEntityJob.php`
- `app/Jobs/BuildNhlSatModelEntityToiProjectionsJob.php`
- `app/Jobs/BackfillNhlExpectedGoalsJob.php`
- `app/Models/NhlModelRun.php`
- `app/Services/NhlSatModelEntityProfileBuilder.php`
- `app/Services/NhlSatModelGenericBucketStabilityBuilder.php`
- `app/Services/NhlSatModelEntityRateComparisonBuilder.php`
- `app/Services/NhlSatModelEntityRateProjectionBuilder.php`
- `app/Services/NhlSatModelEntityToiProjectionBuilder.php`
- `database/migrations/2026_08_19_000001_create_nhl_model_runs_table.php`
- `database/migrations/2026_08_19_000002_add_model_run_id_to_nhl_expected_goals_tables.php`
- `database/migrations/2026_08_19_000003_add_confidence_to_nhl_expected_goals_model_buckets.php`
- `database/migrations/2026_08_20_000004_create_nhl_sat_model_entity_profile_buckets_table.php`
- `database/migrations/2026_08_21_000001_add_per_60_fields_to_nhl_sat_model_entity_profile_buckets.php`
- `database/migrations/2026_08_21_000002_create_nhl_sat_model_entity_rate_projection_buckets_table.php`
- `database/migrations/2026_08_21_000003_create_nhl_sat_model_entity_test_profile_buckets_table.php`
- `database/migrations/2026_08_21_000004_create_nhl_sat_model_entity_rate_comparison_tables.php`
- `database/migrations/2026_08_21_000005_add_game_counts_to_nhl_sat_model_entity_rate_comparison_aggregates.php`
- `database/migrations/2026_08_21_000007_create_nhl_sat_model_generic_bucket_stabilities_table.php`
- `database/migrations/2026_08_23_000001_create_nhl_sat_model_entity_toi_projections_table.php`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/views/admin/nhl-sat-models/_model-row.blade.php`
- `resources/views/admin/nhl-sat-models/buckets.blade.php`
- `resources/views/admin/nhl-sat-models/profiles.blade.php`
- `resources/views/admin/nhl-sat-models/bucket-stability.blade.php`
- `resources/views/admin/nhl-sat-models/training-drift.blade.php`
- `resources/views/admin/nhl-sat-models/rate-projection-aggregate-comparison.blade.php`
- `resources/views/admin/nhl-sat-models/rate-projection-comparison.blade.php`
- `resources/views/admin/nhl-sat-models/rate-projections.blade.php`
- `resources/views/admin/nhl-sat-models/toi-projections.blade.php`
- `resources/js/admin/nhl-sat-models.js`
- `docs/architecture/stats/StatModelLifecycle.yaml`
- `docs/architecture/stats/NhlModelRuns.yaml`
- `docs/architecture/stats/NhlSatEntityRateProjection.yaml`
- `docs/architecture/stats/NhlGoalieEvSkillProjection.yaml`
- `docs/architecture/stats/NhlSatModelEntityToiProjection.yaml`

**Purpose:**
Register SAT models with explicit training seasons, optional test season, configuration, status, shrinkage confidence, aggregate training profiles, single-season profile snapshots, generic bucket stability diagnostics, and metrics.

Forecast season is separately configurable in run_config. Projection builders use
the explicit forecast season, otherwise the test season, otherwise the next season
after training. Comparisons still require a held-out test season.
Skater-offense SAT /60 projection strategy is documented separately in `docs/architecture/stats/NhlSatEntityRateProjection.yaml`; the current `skater_offense_segmented_xsat_v2` strategy uses training-season profiles, true training-season snapshots, training-season production tiers from `nhl_game_summaries`, latest active bucket count, position type, goal-per-game tier, and S2-vs-S1 direction without using the held-out test season as input. Aggregate /60 comparison reports may expose player-level train/test HDSAT counts, HDSAT/GP, HDSAT/60, and HDSAT drift from `nhl_game_summaries.hdsat`; EV/PP/PK split reports read persisted `evhdsat`, `pphdsat`, and `pkhdsat` summary columns.
Build /60 also persists `skater_offense_strength_rate_v15` entity-level projection split rows in `nhl_sat_model_entity_rate_projection_splits` for `all`, `ev`, `pp`, and `pk`. Those rows use a latest-training-season D1 all-situation SAT/60 formula for defense ranked first on their team by points per game among qualifying defense with at least 25 games, refine EV and PP SAT/60 calibration for D1/D2/D3 same-team defense points-per-game ranks, define D4-plus as the remaining league-wide top-200 qualifying defense after removing D1/D2/D3, define F1-3/F4-6/F7-9 as same-team forward points-per-game rank buckets among qualifying forwards and F10-plus as the remaining league-wide top-400 qualifying forward points-per-game group after removing F1-9, suppress F10-plus all/EV SAT/60 calibration and F7-9/F10-plus PP TOI/GP, otherwise anchor all-situation SAT/60 to the validated bucket-level `skater_offense_segmented_xsat_v2` projection, keep EV SAT/60 S2-heavy with light weak-offense regression, make PP SAT/60 train-heavy except elite/top-scoring cohorts, segment PK SAT/60 by latest-training-season PK TOI rank bands for top PK forwards and defense while keeping lower-confidence rows conservative, use train-heavy PK TOI/GP with capped defense blocks context, enhance forward PP TOI/GP from latest-training-season top-400 forward cohorts and latest-team forward ranks, enhance defense PP TOI/GP from latest-training-season top-200 defense and latest-team defense PP role rank, derive HDSAT from projected SAT multiplied by training-only HDSAT/SAT share, and project SAT/GP, HDSAT/GP, SAT/season, and HDSAT/season without using held-out S3 data.
The SAT model action menu also offers Build Predictions: Profiles → /60 → TOI/GP on the same model, with batch-success gating, exclusive run reservation, and live stage/progress/failure display. See `docs/architecture/stats/NhlModelRuns.yaml`.
Run-aware SAT/SOG smoothing borrows contextual parent evidence within each strength. Profile builds retain evaluation provenance; reevaluation marks existing profile types outdated until a verified rebuild. See `docs/architecture/stats/NhlExpectedGoalsModel.yaml` and `docs/architecture/stats/NhlModelRuns.yaml`.
SAT workflows retain unknown shot types through evaluation, scoring, profiles, projections, and comparisons. Outcome flags remain authoritative; unknown does not mean blocked. Existing stored results require explicit evaluation and downstream rebuilds. See `docs/architecture/stats/NhlExpectedGoalsModel.yaml`.
Profile batches build offensive skaters only, including required season snapshots, using paginated loaders (100 identifiers per page). Discovery runs outside the progress lock and continuations precede their children; PostgreSQL progress locks allow concurrent foreign-key checks. Standalone and combined profiles share build identity guards, once-only initialization and transactional entity completion receipts. Full discovery and matching training/snapshot completion counts gate success and subsequent /60 builds; stale rows alone do not qualify. Queue reservation expiry exceeds supported job timeouts. See `NhlModelRuns.yaml` for authority and `docs/testing/build-predictions-review.md` for deployment/recovery instructions.
Build /60 and Compare /60 currently queue only skater-offense entities. Skater-offense Build /60 now retains every usable historical bucket identity without minimum-attempt or cumulative-share grouping; rare buckets remain separate instead of becoming Other. Existing runs require an explicit rebuild. Canonical authority: `docs/architecture/stats/NhlSatEntityRateProjection.yaml`. Aggregate /60 comparison rows also persist summary-derived train/test SAT, HDSAT, SOG, goals, TOI/GP, GP/season, HDSAT/SAT rate, and per-GP/per-60 eval fields so reports and CSV exports can compare train signals against held-out test results across player cohorts. Compare /60 additionally writes normalized `all`, `ev`, `pp`, and `pk` rows to `nhl_sat_model_entity_rate_comparison_splits`; EV/PP/PK TOI comes from player-game strength summaries, and split HDSAT comes from persisted game-summary split HDSAT columns.
Build /60 skater-offense entity jobs may refresh player-game `nhl_game_summaries.hdsat`, `evhdsat`, `pphdsat`, and `pkhdsat` for the model run training seasons by matching shot-attempt facts to latest draft goal-model buckets and counting SAT with smoothed goal probability of at least 0.10; existing `nhl_season_stats` HDSAT totals, split totals, and HDSAT/60 fields may be refreshed from those player-game rows in the same pass.
Aggregate Compare /60 exports may derive split SH%, Goal/SAT%, and S1/S2/S3 strength metrics at read time from comparison splits and latest-training-season game summaries, so CSV analysis can compare S1-to-S2 movement against held-out S3 results without persisting another table.
Aggregate Compare /60 exports may join split projection rows to expose projected SAT/HDSAT split rates, projected opportunity, projected season totals, projection errors, and formula diagnostic buckets for S3 evaluation.
SAT-model scoped TOI projection strategy is documented separately in `docs/architecture/stats/NhlSatModelEntityToiProjection.yaml`; it uses training-season nhl_game_summaries TOI and role ranks as the primary opportunity input, falls back to nhl_season_stats only when summaries are unavailable, and does not consume the held-out test season.
Aggregate Compare /60 rows and exports may display SAT-model TOI projections beside S1/S2/S3 TOI context when the projection rows have been built; S1 is derived from aggregate training minus latest training-season TOI for two-season training windows.

**When to Use:**
SAT-to-SOG and SOG-to-goal danger evaluation workflows that must be compared without overwriting prior model outputs.

**When Not to Use:**
Raw NHL imports, shot-attempt fact storage, non-SAT model families, or directly launching long-running model jobs as a hidden side effect.

**Public Interface:**
- `admin.nhl-sat-models.index`
- `admin.nhl-sat-models.store`
- `admin.nhl-sat-models.buckets`
- `admin.nhl-sat-models.train`
- `admin.nhl-sat-models.profiles`
- `admin.nhl-sat-models.profiles.build`
- `admin.nhl-sat-models.profiles.bucket-stability`
- `admin.nhl-sat-models.profiles.bucket-stability.export`
- `admin.nhl-sat-models.profiles.training-drift`
- `admin.nhl-sat-models.rate-projections`
- `admin.nhl-sat-models.rate-projections.build`
- `admin.nhl-sat-models.rate-projections.compare.aggregates`
- `admin.nhl-sat-models.rate-projections.compare.build`
- `admin.nhl-sat-models.rate-projections.compare.raw`
- `admin.nhl-sat-models.toi-projections`
- `admin.nhl-sat-models.toi-projections.build`
- `admin.sat-models`
- `NhlSatModelUpdated`
- `nhl_model_runs`
- `nhl_sat_model_entity_profile_buckets`
- `nhl_sat_model_entity_test_profile_buckets`
- `nhl_sat_model_generic_bucket_stabilities`
- `nhl_sat_model_entity_rate_projection_buckets`
- `nhl_sat_model_entity_rate_comparison_buckets`
- `nhl_sat_model_entity_rate_comparison_aggregates`
- `nhl_sat_model_entity_toi_projections`
- `NhlModelRun`

**Example Usage:**
```php
NhlModelRun::query()->where('model_family', 'sat')->latest()->get();
```

---

### Stat Model Lifecycle

**Name:** Stat Model Lifecycle
**Type:** Modeling Workflow Invariant
**Location:**
- `docs/architecture/stats/StatModelLifecycle.yaml`
- `docs/architecture/stats/NhlModelRuns.yaml`
- `docs/architecture/stats/NhlExpectedGoalsModel.yaml`

**Purpose:**
Define the required order for measured facts, data quality, probability training, entity profiles, evaluation, and projection.

**When to Use:**
Designing SAT or future stat modeling actions, especially deciding whether an action trains, scores, profiles, evaluates, or projects.

**When Not to Use:**
Raw imports, fact table construction, or treating per-event scoring as the same step as probability training.

**Public Interface:**
- `docs/architecture/stats/StatModelLifecycle.yaml`
- `admin.nhl-sat-models.train`
- `nhl_model_runs`
- `nhl_expected_goals_models`
- `nhl_expected_goals_model_buckets`

**Example Usage:**
```text
Measured facts -> Eval SAT -> SAT-to-SOG probabilities; Eval SOG -> SOG-to-goal probabilities; later Score Events -> Entity Profiles -> Evaluate -> Project.
```

---

### Perspective-Driven Stats Payload

**Name:** Perspective-Driven Stats Payload
**Type:** Read Model / UI Contract
**Location:**
- `app/Models/Perspective.php`
- `app/Http/Controllers/StatsController.php`
- `app/Http/Controllers/PlayerStatsController.php`
- `app/Http/Controllers/PerspectiveController.php`
- `resources/views/stats-view.blade.php`
- `resources/views/player-stats-view.blade.php`
- `resources/js/components/StatsPage/`
- `resources/js/components/PlayerStatsPage/`

**Purpose:**
Drive stats tables and cards from saved perspective settings, including visible columns, filters, sort state, and display mode.

**When to Use:**
Stats pages, player stats pages, saved custom views, and API payloads that represent user-selected stat views.

**When Not to Use:**
One-off admin reports, import pipelines, or persistence that should be normalized into first-class tables.

**Public Interface:**
- `Perspective::forUser()`
- `stats.payload`
- `api.stats`
- `api.player-stats`
- Perspective CRUD endpoints

**Example Usage:**
```php
$perspectives = Perspective::query()
    ->forUser($request->user())
    ->orderBy('name')
    ->get();
```

---

### Stats Page Renderer

**Name:** Stats Page Renderer
**Type:** Frontend UI Pattern
**Location:**
- `resources/js/pages/Stats/Index.vue`
- `resources/js/pages/Stats/Mobile/PlayerCardList.vue`
- `resources/js/pages/Stats/Mobile/PlayerCard.vue`
- `resources/js/pages/Stats/Desktop/PlayerRows.vue`
- `resources/js/pages/Stats/Desktop/PlayerRow.vue`
- `resources/js/pages/Stats/Desktop/PlayerAvatar.vue`
- `resources/js/pages/Stats/Desktop/LeagueOwnerRows.vue`
- `resources/js/pages/Stats/Desktop/StatCellsRow.vue`
- `resources/js/pages/Stats/Desktop/OwnerRow.vue`
- `resources/js/pages/stats-page.js`
- `resources/js/components/StatsPage/stats-page.js`
- `resources/js/components/StatsPage/stats-desktop.js`
- `resources/js/components/StatsPage/stats-mobile.js`
- `resources/js/components/StatsPage/stats-utils.js`
- `resources/js/components/StatsPage/ui/`

**Purpose:**
Render desktop and mobile stats experiences from the stats payload while sharing utilities and UI primitives. The first Inertia migration pass uses `Stats/Index.vue` as a compatibility shell around the existing StatsPage renderer, with Vue mobile card components taking over mobile player-card list rendering and Vue desktop row components taking over desktop player-row rendering during the staged migration.

Public mobile category reports opt into compact dark ranked tables through
`dashboardTable`, with pinned identity, horizontally accessible report metrics,
local search, position controls and the existing sort/filter callbacks. The
mobile category dropdown excludes Leaders, which retains its current navigation.
Other mobile consumers retain their cards. Canonical behavior:
`docs/architecture/stats/StatsPageRenderer.yaml`; visual authority:
`docs/UI_DESIGN.md` and `docs/designs/stats-compact.png`.

**When to Use:**
Stats table/card rendering on `/stats`.

**When Not to Use:**
Player-only stats pages, which have a parallel `PlayerStatsPage` module, or admin import UI.

**Public Interface:**
- `Stats/Index.vue` Inertia page
- `Stats/Mobile/PlayerCardList.vue`
- `Stats/Mobile/PlayerCard.vue`
- `Stats/Desktop/PlayerRows.vue`
- `Stats/Desktop/PlayerRow.vue`
- `Stats/Desktop/PlayerAvatar.vue`
- `Stats/Desktop/LeagueOwnerRows.vue`
- `Stats/Desktop/StatCellsRow.vue`
- `Stats/Desktop/OwnerRow.vue`
- `StatsPage` JavaScript module
- Stats payload JSON from `StatsController::payload()`

**Example Usage:**
```js
// Initialized by the stats page entrypoint with server-provided payload data.
```

---

### Player Stats Page Renderer

**Name:** Player Stats Page Renderer
**Type:** Frontend UI Pattern
**Location:**
- `resources/js/components/PlayerStatsPage/player-stats-page.js`
- `resources/js/components/PlayerStatsPage/player-stats-desktop.js`
- `resources/js/components/PlayerStatsPage/player-stats-mobile.js`
- `resources/js/components/PlayerStatsPage/player-stats-utils.js`
- `resources/js/components/PlayerStatsPage/ui/`

**Purpose:**
Render player-centered stats views with the same desktop/mobile split used by the main stats page.

**When to Use:**
Player stats and public player table surfaces.

**When Not to Use:**
General stats pages that should use the `StatsPage` module.

**Public Interface:**
- `PlayerStatsPage` JavaScript module
- `api.player-stats`

**Example Usage:**
```js
// Initialized by the player stats page entrypoint with API-backed rows.
```

---

### Player Ranking Profiles

**Name:** Player Ranking Profiles
**Type:** Domain Pattern
**Location:**
- `app/Models/RankingProfile.php`
- `app/Models/PlayerRanking.php`
- `app/Http/Controllers/PlayerRankingController.php`
- `app/Http/Controllers/PlayerRankingSetController.php`
- `app/Livewire/PlayerRankingsTable.php`
- `resources/views/player/rankings.blade.php`

**Purpose:**
Store and render player ranking sets independent from raw NHL stats imports.

**When to Use:**
Manual ranking creation, ranking upload, and user-facing ranking views.

**When Not to Use:**
Replacing source player identity, NHL stats, or Fantrax roster data.

**Public Interface:**
- `player.rankings.index`
- `player.rankings.upload`
- `player.rankings.manual`
- `RankingProfile`
- `PlayerRanking`

**Example Usage:**
```php
$profile->rankings()->create([
    'player_id' => $player->id,
    'rank' => 1,
]);
```

---

### Shot Geometry Service

**Name:** Shot Geometry Service
**Type:** Domain Service
**Location:**
- `app/Services/ShotGeometryService.php`
- `app/Console/Commands/BackfillShotGeometryCommand.php`
- `docs/shot_geometry_options.md`

**Purpose:**
Centralize shot-location and geometry calculations for imported NHL play-by-play data.

**When to Use:**
Calculating or backfilling shot geometry fields derived from NHL event data.

**When Not to Use:**
Presentation-only stat formatting or unrelated player metadata imports.

**Public Interface:**
- `ShotGeometryService`
- `BackfillShotGeometryCommand`

**Example Usage:**
```php
app(ShotGeometryService::class)->computeFromPlay($playByPlay, $game);
```

---

### NHL Shot Attempt Facts

**Name:** NHL Shot Attempt Facts
**Type:** Derived Analytics Fact Layer
**Location:**
- `app/Http/Controllers/Admin/NhlGameImportController.php`
- `app/Jobs/BuildNhlShotAttemptFactsJob.php`
- `app/Services/NhlShotAttemptAnalysisBuckets.php`
- `app/Services/BuildNhlShotAttemptFacts.php`
- `database/migrations/2026_07_27_000000_create_nhl_shot_attempts_facts_table.php`
- `database/migrations/2026_07_30_000001_add_biometric_snapshot_fields_to_nhl_shot_attempts_facts_table.php`
- `docs/architecture/stats/NhlShotAttemptFacts.yaml`

**Purpose:**
Store deterministic, rebuildable NHL shot-attempt facts derived from imported play-by-play before any expected-goals probability model is applied.

**When to Use:**
Building the cleaned shot-attempt facts layer, deriving stable raw feature buckets from pre-event game context, resolving sparse analysis buckets through approved fallback levels, snapshotting shooter/goalie handedness and biometric context, preparing sanitized aggregate extracts for statistical and AI-assisted shot-quality exploration, or queueing shots-only fact collection from a Game Imports run range with explicit selected/processable/no-eligible game counts.

**When Not to Use:**
Storing expected-goals probabilities, danger labels, model thresholds, or trained model outputs.

**Public Interface:**
- `nhl_shot_attempts_facts`
- `play_by_plays.id`
- `admin.nhl-game-imports.process-shots`
- `BuildNhlShotAttemptFacts`
- `BuildNhlShotAttemptFactsJob`
- `NhlShotAttemptAnalysisBuckets`
- `ShotGeometryService`
- `NhlPbpEventNormalizer`

**Example Usage:**
```sql
SELECT distance_bucket, angle_bucket, COUNT(*) AS attempts
FROM nhl_shot_attempts_facts
GROUP BY distance_bucket, angle_bucket;
```

Analysis/model bucket views must roll sparse raw combinations into broader buckets through `NhlShotAttemptAnalysisBuckets` and exclude rows below the approved sample floor.

---

### NHL Faceoff Facts

**Name:** NHL Faceoff Facts
**Type:** Derived Analytics Fact Layer
**Location:**
- `app/Http/Controllers/Admin/NhlGameImportController.php`
- `app/Http/Controllers/Admin/NhlFaceoffController.php`
- `app/Jobs/BuildNhlFaceoffFactsJob.php`
- `app/Services/BuildNhlFaceoffFacts.php`
- `database/migrations/2026_07_31_000001_create_nhl_faceoff_facts_table.php`
- `docs/architecture/stats/NhlFaceoffFacts.yaml`

**Purpose:**
Store deterministic, rebuildable NHL faceoff facts derived from imported play-by-play and event-to-unit links.

**When to Use:**
Building faceoff-zone reports by team, unit, or player, measuring whether faceoff wins are followed by zone advancement, held territory, or retreat, or queueing faceoffs-only fact collection from a Game Imports run range.

**When Not to Use:**
Replacing raw play-by-play provider faceoff rows, changing official faceoff validation, or inferring possession quality beyond the next meaningful play without a documented model.

**Public Interface:**
- `nhl_faceoff_facts`
- `play_by_plays.id`
- `event_unit_shifts`
- `admin.nhl-game-imports.process-faceoffs`
- `admin.nhl-faceoffs.index`
- `BuildNhlFaceoffFacts`
- `BuildNhlFaceoffFactsJob`

**Example Usage:**
```sql
SELECT winning_team_abbrev, winning_team_zone_bucket, COUNT(*) AS faceoffs
FROM nhl_faceoff_facts
GROUP BY winning_team_abbrev, winning_team_zone_bucket;
```

---

### NHL Expected Goals Model

**Name:** NHL Expected Goals Model
**Type:** Versioned Probability Model Pattern
**Location:**
- `app/Console/Commands/BackfillNhlExpectedGoalsCommand.php`
- `app/Models/NhlExpectedGoalsModel.php`
- `app/Models/NhlExpectedGoalsModelBucket.php`
- `app/Models/NhlShotAttemptPrediction.php`
- `app/Services/NhlExpectedGoalsBackfiller.php`
- `database/migrations/2026_07_29_000003_create_nhl_expected_goals_tables.php`
- `database/migrations/2026_07_29_000004_add_prediction_target_to_nhl_expected_goals_tables.php`
- `database/migrations/2026_08_19_000002_add_model_run_id_to_nhl_expected_goals_tables.php`
- `docs/architecture/stats/NhlExpectedGoalsModel.yaml`
- `data/shot_attempts_model_analysis_20252026.md`
- `data/shot_attempts_model_input_20252026.csv`

**Purpose:**
Define the invariant rules and first-pass backfill path for deriving expected-goals probabilities from validated NHL shot-attempt facts.

**When to Use:**
Designing xG models, comparing observed goal rates with controlled model weights, documenting feature assumptions, or backfilling draft historical xG/xGA predictions.

**When Not to Use:**
Importing play-by-play, changing shot-fact construction, storing xG on shot facts, or treating draft model outputs as published production signals before calibration is approved.

**Public Interface:**
- `nhl:xg:backfill`
- `admin.nhl-sat-models.train`
- `nhl_expected_goals_models`
- `nhl_expected_goals_model_buckets`
- `nhl_shot_attempt_predictions`
- `nhl_shot_attempts_facts`
- `NhlExpectedGoalsBackfiller`
- `docs/architecture/stats/NhlExpectedGoalsModel.yaml`
- `data/shot_attempts_model_input_20252026.csv`
- `data/shot_attempts_model_analysis_20252026.md`

**Example Usage:**
```text
Train on eligible non-empty-net shot facts including unknown shot types, validate on held-out games, calibrate predicted probability bands, then store versioned predictions only after approval.
```

---

### NHL Player Season Projections

**Name:** NHL Player Season Projections
**Type:** Versioned Player Projection Layer
**Location:**
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Jobs/BuildNhlPlayerProjectionForPlayerJob.php`
- `app/Jobs/BuildNhlPlayerProjectionsJob.php`
- `app/Models/NhlPlayerProjectionProfileBucket.php`
- `app/Models/NhlPlayerSeasonProjection.php`
- `app/Services/NhlPlayerProjectionBuilder.php`
- `database/migrations/2026_08_03_000002_create_nhl_player_projection_tables.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `docs/architecture/stats/NhlPlayerSeasonProjections.yaml`

**Purpose:**
Store explainable first-pass NHL skater projections by player season and resolved shot profile bucket.

**When to Use:**
Persisting upcoming-season skater projection outputs, scaling shot-profile volume by projected TOI opportunity, explaining projected xSAT, xSOG, and xGF through resolved model bucket contributions, or comparing projection versions.

**When Not to Use:**
Replacing historical stat imports, storing shot probability model buckets, projecting goalie/team outcomes, or publishing betting-grade projections before validation and approval.

**Public Interface:**
- `nhl_player_season_projections`
- `nhl_player_projection_profile_buckets`
- `NhlPlayerSeasonProjection`
- `NhlPlayerProjectionProfileBucket`
- `NhlPlayerProjectionBuilder`
- `BuildNhlPlayerProjectionForPlayerJob`
- `BuildNhlPlayerProjectionsJob`
- `admin.nhl-shot-attempts.index`
- `admin.nhl-shot-attempts.projections.build`

**Example Usage:**
```sql
SELECT player_id, projected_xsat, projected_xsog, projected_xgf
FROM nhl_player_season_projections
WHERE target_season_id = '20262027';
```

### NHL Goalie Chance Profiles

**Name:** NHL Goalie Chance Profiles
**Type:** Historical Goalie Chance Profile Layer
**Location:**
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Console/Commands/BuildNhlGoalieChanceProfilesCommand.php`
- `app/Jobs/BuildNhlGoalieChanceProfileForGoalieJob.php`
- `app/Jobs/BuildNhlGoalieChanceProfilesJob.php`
- `app/Models/NhlGoalieChanceProfileBucket.php`
- `app/Services/NhlGoalieChanceProfileBuilder.php`
- `database/migrations/2026_08_03_000006_create_nhl_goalie_chance_profile_buckets_table.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`
- `docs/architecture/stats/NhlGoalieChanceProfiles.yaml`

**Purpose:**
Store historical goalie-facing chance mix and performance-over-expected profile buckets.

**When to Use:**
Explaining what kinds of shot attempts a goalie faced, comparing source xGA to actual goals against by adaptive resolved chance bucket, or separating chance environment from goalie performance before projection work.

**When Not to Use:**
Projecting future goalie workload, xGA, saves, wins, goals against, or replacing historical shot-attempt facts and season stats.

**Public Interface:**
- `nhl:goalie-chance-profiles`
- `nhl_goalie_chance_profile_buckets`
- `NhlGoalieChanceProfileBucket`
- `NhlGoalieChanceProfileBuilder`
- `BuildNhlGoalieChanceProfilesJob`
- `BuildNhlGoalieChanceProfileForGoalieJob`
- `admin.nhl-shot-attempts.goalie-chance-profiles.build`
- `admin.nhl-shot-attempts.index`

**Example Usage:**
```text
php artisan nhl:goalie-chance-profiles --season=20252026 --game-type=2
```

### NHL Skater Offensive Chance Profiles

**Name:** NHL Skater Offensive Chance Profiles
**Type:** Historical Skater Offensive Chance Profile Layer
**Location:**
- `app/Console/Commands/BuildNhlSkaterOffensiveChanceProfilesCommand.php`
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Jobs/BuildNhlSkaterOffensiveChanceProfileForPlayerJob.php`
- `app/Jobs/BuildNhlSkaterOffensiveChanceProfilesJob.php`
- `app/Models/NhlSkaterOffensiveChanceProfileBucket.php`
- `app/Services/NhlSkaterOffensiveChanceProfileBuilder.php`
- `database/migrations/2026_08_03_000010_create_nhl_skater_offensive_chance_profile_buckets_table.php`
- `docs/architecture/stats/NhlSkaterOffensiveChanceProfiles.yaml`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`

**Purpose:**
Store historical skater offensive SATF chance profiles using granular bucket rows with empirical-Bayes shrinkage.

**When to Use:**
Explaining generated chance types, feeding offensive skater projections from persisted SATF profile inputs, or comparing offensive chance mix without re-querying raw shot-attempt facts.

**When Not to Use:**
Replacing xG/xSOG model training, treating one-season finishing over expected as durable talent without regression, or projecting future opportunity without TOI projection inputs.

**Public Interface:**
- `admin.nhl-shot-attempts.index`
- `admin.nhl-shot-attempts.skater-offensive-chance-profiles.build`
- `nhl:skater-offensive-chance-profiles`
- `nhl_skater_offensive_chance_profile_buckets`
- `NhlSkaterOffensiveChanceProfileBucket`
- `NhlSkaterOffensiveChanceProfileBuilder`
- `BuildNhlSkaterOffensiveChanceProfilesJob`
- `BuildNhlSkaterOffensiveChanceProfileForPlayerJob`

**Example Usage:**
```text
php artisan nhl:skater-offensive-chance-profiles --season=20252026 --game-type=2
```

### NHL Skater Defensive Chance Profiles

**Name:** NHL Skater Defensive Chance Profiles
**Type:** Historical Skater On-Ice Defensive Chance Profile Layer
**Location:**
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Console/Commands/BuildNhlSkaterDefensiveChanceProfilesCommand.php`
- `app/Jobs/BuildNhlSkaterDefensiveChanceProfileForPlayerJob.php`
- `app/Jobs/BuildNhlSkaterDefensiveChanceProfilesJob.php`
- `app/Models/NhlSkaterDefensiveChanceProfileBucket.php`
- `app/Services/NhlSkaterDefensiveChanceProfileBuilder.php`
- `database/migrations/2026_08_03_000007_create_nhl_skater_defensive_chance_profile_buckets_table.php`
- `docs/architecture/stats/NhlSkaterDefensiveChanceProfiles.yaml`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`

**Purpose:**
Store historical skater on-ice defensive chance profiles showing what SAT chance types happened against a skater's team while he was on ice.

**When to Use:**
Explaining what chance types a skater was on ice against, building future roster-composed goalie environments from projected skaters, or separating actual allowed chance mix from later suppression modeling.

**When Not to Use:**
Inferring chances a skater prevented relative to opponent tendencies, projecting goalie environment before roster composition is approved, or replacing historical shot-attempt facts and expected-goals predictions.

**Public Interface:**
- `admin.nhl-shot-attempts.index`
- `admin.nhl-shot-attempts.skater-defensive-chance-profiles.build`
- `nhl:skater-defensive-chance-profiles`
- `nhl_skater_defensive_chance_profile_buckets`
- `NhlSkaterDefensiveChanceProfileBucket`
- `NhlSkaterDefensiveChanceProfileBuilder`
- `BuildNhlSkaterDefensiveChanceProfilesJob`
- `BuildNhlSkaterDefensiveChanceProfileForPlayerJob`

**Example Usage:**
```text
php artisan nhl:skater-defensive-chance-profiles --season=20252026 --game-type=2
```

### NHL Game Context SAT Profiles

**Name:** NHL Game Context SAT Profiles
**Type:** Historical Game Context SAT Profile Layer
**Location:**
- `app/Console/Commands/BuildNhlGameContextSatProfilesCommand.php`
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Jobs/BuildNhlOfficialSatProfileForOfficialJob.php`
- `app/Jobs/BuildNhlOfficialSatProfilesJob.php`
- `app/Jobs/BuildNhlStaffSatProfileForStaffJob.php`
- `app/Jobs/BuildNhlStaffSatProfilesJob.php`
- `app/Models/NhlOfficialSatProfileBucket.php`
- `app/Models/NhlOfficialSatAggregateProfileBucket.php`
- `app/Models/NhlStaffSatProfileBucket.php`
- `app/Models/NhlStaffSatAggregateProfileBucket.php`
- `app/Services/NhlGameContextSatProfileBuilder.php`
- `database/migrations/2026_08_17_000001_create_nhl_game_context_sat_profile_tables.php`
- `database/migrations/2026_08_17_000002_add_fallback_provenance_to_nhl_game_context_sat_profiles.php`
- `database/migrations/2026_08_17_000003_create_nhl_game_context_sat_aggregate_profile_tables.php`
- `docs/architecture/stats/NhlGameContextSatProfiles.yaml`
- `resources/views/admin/nhl-shot-attempts/_context-sat-profiles.blade.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`

**Purpose:**
Store historical official and head-coach SAT chance profiles using granular bucket rows with empirical-Bayes shrinkage.
Readable aggregate profile rows are also persisted separately from the exact buckets. Canonical comparison buckets are persisted for every eligible entity at one-trait and two-trait levels when bucket SAT is sufficient, while selected summary buckets still merge exact SAT buckets into a small useful profile set.

**When to Use:**
Exploring whether referees, linesmen, or head coaches have interesting historical SAT chance-shape context; comparing official-assigned games; or comparing coach offense-side and defense-side SAT environments from right-rail game context.

**When Not to Use:**
Replacing shot-attempt facts, expected-goals model training, game-context imports, causal official/coach modeling, or unapproved future projection outputs.

**Required Fallback Transparency:**
Sparse bucket probabilities must expose exact bucket SAT, selected parent/prior bucket key, parent/prior SAT, prior weight SAT, shrinkage weight, confidence score, and confidence bucket as first-class row fields. Admin and API surfaces that display profile probabilities must make clear when a displayed rate is mostly borrowed from broader parent-bucket evidence.
Admin inspection should include rankable context helpers such as SAT per game, same-bucket peer average share, share delta, persisted aggregate bucket labels, and included exact bucket counts so raw bucket probabilities are not mistaken for coach/ref rankings.
Profile row inspection sections are lazy-loaded behind collapsed accordions; exact bucket detail is audit/debug content and must not run during the initial tab render. Bucket comparison inspection groups persisted comparison-purpose aggregate bucket rows by aggregate bucket key, renders each group as a collapsed nested lazy accordion, shows SAT-weighted average shot distance and average absolute shot angle when aggregate metadata is available, and loads matching officials and staff contexts only when that bucket is expanded. Expanded bucket peer tables support AJAX header sorting with a visible active-direction arrow and default to SAT per game descending.
Admin useful-row filters may combine direct SAT, shrinkage weight, and confidence thresholds for inspection, but those filters are presentation aids and must not replace persisted fallback provenance.

**Public Interface:**
- `admin.nhl-shot-attempts.game-context-sat-profiles.build`
- `admin.nhl-shot-attempts.context-sat-profiles.aggregate`
- `admin.nhl-shot-attempts.context-sat-profiles.bucket-comparisons`
- `admin.nhl-shot-attempts.context-sat-profiles.bucket-comparison-rows`
- `admin.nhl-shot-attempts.context-sat-profiles.exact`
- `admin.nhl-shot-attempts.index`
- `nhl:game-context-sat-profiles`
- `nhl_official_sat_profile_buckets`
- `nhl_staff_sat_profile_buckets`
- `nhl_official_sat_aggregate_profile_buckets`
- `nhl_staff_sat_aggregate_profile_buckets`
- `NhlOfficialSatProfileBucket`
- `NhlOfficialSatAggregateProfileBucket`
- `NhlStaffSatProfileBucket`
- `NhlStaffSatAggregateProfileBucket`
- `NhlGameContextSatProfileBuilder`
- `BuildNhlOfficialSatProfilesJob`
- `BuildNhlOfficialSatProfileForOfficialJob`
- `BuildNhlStaffSatProfilesJob`
- `BuildNhlStaffSatProfileForStaffJob`

**Example Usage:**
```text
php artisan nhl:game-context-sat-profiles --season=20252026 --game-type=2
php artisan nhl:game-context-sat-profiles --season=20252026 --game-type=2 --only=officials
```

### NHL Player TOI Projections

**Name:** NHL Player TOI Projections
**Type:** Versioned Player Opportunity Projection Layer
**Location:**
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Jobs/BuildNhlPlayerToiProjectionForPlayerJob.php`
- `app/Jobs/BuildNhlPlayerToiProjectionsJob.php`
- `app/Models/NhlPlayerToiProjection.php`
- `app/Services/NhlPlayerToiProjectionBuilder.php`
- `database/migrations/2026_08_03_000005_create_nhl_player_toi_projections_table.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`
- `docs/architecture/stats/NhlPlayerToiProjections.yaml`

**Purpose:**
Store explainable player time-on-ice projections before converting shot-rate projections into season-volume projections.

**When to Use:**
 Persisting projected player opportunity, reviewing role/depth/age assumptions, normalizing projected games toward the current 84-game NHL season, or feeding projected TOI into skater performance projections.

**When Not to Use:**
Replacing historical NHL season stats, storing shot attempt probabilities, projecting goalie/team outcomes, or publishing unreviewed projections.

**Public Interface:**
- `nhl_player_toi_projections`
- `NhlPlayerToiProjection`
- `NhlPlayerToiProjectionBuilder`
- `BuildNhlPlayerToiProjectionForPlayerJob`
- `BuildNhlPlayerToiProjectionsJob`
- `admin.nhl-shot-attempts.toi-projections.build`
- `admin.nhl-shot-attempts.index`

**Example Usage:**
```sql
SELECT player_id, projected_toi_per_game_seconds, confidence_bucket
FROM nhl_player_toi_projections
WHERE target_season_id = '20262027';
```

---

### NHL Pregame Context Evidence

**Name:** NHL Pregame Context Evidence
**Type:** Versioned Pregame Snapshot And Bounded Backfill Workflow

**Purpose:** Preserve only the evidence known before each game so context factors can be tested without changing predictions.

Context runs and snapshots are model-scoped. Normalized team/player metric rows
retain metric windows, strengths, sample counts, and available comparison fields;
player rows link to their same-model team context for that game.

Model actions expose **Analysis > Build Pregame**, using the model's Train and optional Test seasons. The model row shows independent context progress without changing model training state.

Active builds can be paused after already-claimed work finishes, resumed from their durable game rows, or stopped with run-scoped cancellation. Stop marks unfinished run-game rows stopped, retains completed snapshots, and permits a fresh Build Pregame run.

Evaluation Train and Train H/A strength windows retain complete appearances instead of rejecting the entire history for a missing game. Saved display context upgrades through the existing bounded enrichment workflow without replacing predictions.

**Public interface:** `GET /admin/nhl-sat-models/context/effects` groups actual next-game EV outcomes by pregame-only context factors and compares each group to its selected-season baseline.

**Public Interface:**
- `admin.nhl-sat-models.context.build`
- `admin.nhl-sat-models.context.pause`
- `admin.nhl-sat-models.context.resume`
- `admin.nhl-sat-models.context.stop`
- `admin.nhl-sat-models.context.effects` (View Pregame Impacts; All seasons by default)
- `nhl_pregame_context_runs`
- `nhl_pregame_context_run_games`
- `nhl_pregame_context_run_days`
- `nhl_pregame_context_league_averages`
- `nhl_team_game_pregame_contexts`
- `nhl_player_game_pregame_contexts`
- `nhl_team_game_pregame_context_metrics`
- `nhl_player_game_pregame_context_metrics`
- `NhlPregameContextBuilder`
- `NhlPregameContextOrchestrator`

New model-initiated runs checkpoint raw-result league populations first and save
indexed peer references alongside their averages. Ranking finalization processes
bounded metric groups. Context commits a snapshot or its comparisons per delivery,
then deletes transient peers in bounded pages outside the shared run lock.
Execution renews valid delivery leases; bounded automatic timeout recovery retains
committed checkpoints and Pause/Stop intent without rebuilding saved games.

A single-server minute recovery check independently wakes active checkpointed
builds after interrupted queue chains. Bounded league continuations can commit
several short pages; player snapshots use grouped upserts and shared appearance
window selection. Existing tables, pipeline versions and saved checkpoints remain
compatible. Canonical rules: `docs/architecture/stats/NhlPregameContextEvidence.yaml`.
Both stages have configurable bounded concurrency and visible day progress. Fully
paused batched runs upgrade on resume while retaining completed snapshots.
Resume can cancel Pausing; delivery leases and a bounded watchdog recover abandoned
checkpoint claims without resetting completed dates. League entity pages reuse
unchanged player values between cutoffs, and PostgreSQL attaches comparisons in bulk.
`NhlPregameLeagueResults` shares result calculations with the builder and keeps
league peer staging in temporary SQL tables rather than PHP memory or JSON.
Prediction participant repairs identify missing players separately, retain existing
snapshots and reuse matching completed league populations. Finalized ranking peers
have bounded cache retention before SQL cleanup; expiry or absent older references
uses normal preparation. Canonical reuse and cutoff rules remain in
`NhlPregameContextEvidence.yaml`.

**Authority:** `docs/architecture/stats/NhlPregameContextEvidence.yaml`

---

## NHL Imports

### NHL Import Orchestrator

**Name:** NHL Import Orchestrator
**Type:** Queue Orchestration Pattern
**Location:**
- `app/Services/NhlImportOrchestrator.php`
- `app/Repositories/NhlImportProgressRepo.php`
- `app/Jobs/NhlOrchestratorJob.php`
- `app/Jobs/ImportPbpNhlJob.php`
- `app/Jobs/SummarizePbpNhlJob.php`
- `app/Jobs/ImportShiftsNhlJob.php`
- `app/Jobs/ImportBoxscoreNhlJob.php`
- `app/Jobs/MakeShiftUnitsNhlJob.php`
- `app/Jobs/ConnectEventsShiftUnitsNhlJob.php`
- `app/Jobs/SumNhlGameUnitsJob.php`

**Purpose:**
Move NHL game imports through explicit progress stages while tracking status, dependencies, failures, and stale running jobs.
Discovery runs may explicitly reprocess existing game/stage rows by reattaching matching progress rows to the selected run and resetting them to scheduled before normal slot-based processing resumes. Explicit reprocess runs true-sync game-scoped source and derived stage rows by clearing stage-owned rows before current provider data is read or recalculated.
Full run-scoped processing remains active after canonical import stages close until per-game post-process enrichment has upserted shot-attempt facts, faceoff facts, and right-rail refs/staff context. Each successful Full run then queues independently tracked season-stat syncs once per affected season, without waiting for validation stages in other runs; Pause/Cancel fences and explicit-rerun checkpoints remain enforced.

**When to Use:**
Scheduling or executing game-level NHL imports that must run in dependency order.

**When Not to Use:**
One-off admin imports that do not use `nhl_import_progress`, or synchronous request-time imports.

**Public Interface:**
- `NhlImportOrchestrator::processScheduled()`
- `NhlImportOrchestrator::claim()`
- `NhlImportOrchestrator::onSuccess()`
- `NhlImportOrchestrator::onFailure()`
- `NhlImportOrchestrator::sweepStale()`

**Example Usage:**
```php
app(NhlImportOrchestrator::class)->processScheduled('2026-01-15');
```

---

### NHL Discovery Pipeline

**Name:** NHL Discovery Pipeline
**Type:** Import Discovery Pattern
**Location:**
- `app/Services/NhlDiscoverGames.php`
- `app/Services/NhlDiscovery.php`
- `app/Console/Commands/NhlDiscoverCommand.php`
- `app/Jobs/NhlDiscoveryJob.php`
- `app/Jobs/NhlDiscoverDayJob.php`

**Purpose:**
Discover NHL games for a date or season and seed downstream import progress rows. Admin READY and processing eligibility follow persisted completion, not the appearance of stage rows; on-ice submission retains the terminal-source admission rules.

**When to Use:**
Finding NHL games before running the staged import pipeline.

**When Not to Use:**
Importing play-by-play, shifts, boxscores, or summarizing already discovered games.

**Public Interface:**
- `NhlDiscoverCommand`
- `NhlDiscoveryJob`
- `NhlDiscoverGames`

**Example Usage:**
```bash
php artisan nhl:discover --date=2026-01-15
```

---

### NHL Schedule Refresh

**Name:** NHL Schedule Refresh
**Type:** Schedule Metadata Import Pattern
**Location:**
- `app/Services/NhlScheduleRefresh.php`
- `app/Console/Commands/ImportNhlScheduleCommand.php`
- `app/Jobs/RefreshNhlScheduleDateJob.php`
- `app/Http/Controllers/Admin/NhlGameImportController.php`
- `resources/js/pages/Admin/Dashboard.vue`
- `resources/js/admin/admin-hub.js`
- `database/migrations/2025_03_18_145954_create_nhl_games_table.php`

**Purpose:**
Refresh future NHL schedule metadata in `nhl_games` for scheduled-game prediction workflows without seeding or running the full NHL game import pipeline.

**When to Use:**
Loading or refreshing future NHL schedule rows before generating game-based predictions.

**When Not to Use:**
Discovering completed games for staged imports, reprocessing imported games, or deleting played/in-progress game rows.

**Public Interface:**
- `NhlScheduleRefresh::refreshDate()`
- `NhlScheduleRefresh::refreshRange()`
- `RefreshNhlScheduleDateJob`
- `admin.nhl-game-imports.schedule-refresh`
- `php artisan nhl:schedule-import`

**Example Usage:**
```bash
php artisan nhl:schedule-import
php artisan nhl:schedule-import --from=2026-10-01 --to=2026-10-07
```

---

### NHL Game Data Import Services

**Name:** NHL Game Data Import Services
**Type:** Domain Import Services
**Location:**
- `app/Console/Commands/EmptyNhlCommand.php`
- `app/Console/Commands/SyncTodayNhlBoxscoresCommand.php`
- `app/Services/ImportNHLPlayByPlay.php`
- `app/Services/NhlPbpEventNormalizer.php`
- `app/Services/SumNHLPlayByPlay.php`
- `app/Services/ImportNhlShifts.php`
- `app/Services/ImportNhlBoxscore.php`
- `app/Services/MakeNhlGameShiftUnits.php`
- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/SumNhlGameUnits.php`
- `app/Services/SumNhlSeasonStats.php`

**Purpose:**
Own the actual NHL data transformations used by queued import jobs and admin commands, including boxscore-guided reconciliation of provider shiftchart artifacts when official shift and TOI targets are already available. The persisted today-game schedule refreshes every non-final UTC-today game, including FUT and PRE, and excludes games after FINAL is stored. Explicit reprocess runs delete game-scoped stage-owned rows before importing or recalculating so provider removals do not leave stale play-by-play, boxscore, shift, summary, unit, or event-link data. Goalie-facing game-summary totals reconcile to official boxscore rows when PBP goal events omit goalie identity, goalie decisions preserve regulation, overtime, and shootout splits before season aggregation, and goalie season GP excludes dressed-backup rows with zero time on ice.
Play-by-play imports use `nhl_game_id` plus `nhl_event_id` as the provider natural identity, and that identity is database-enforced for non-null NHL event ids. Duplicate PBP repair stores affected game ids in `nhl_play_by_play_dedupe_repairs` so derived summaries, validations, unit links, and shot facts can be rebuilt after dedupe.
Shiftchart requests use bounded transient retries before attempting the existing HTML TV/TH fallback. Source gaps remain auditable; exhausted requests without usable fallback shifts remain failures, with Laravel and Guzzle provider exceptions classified consistently.

**When to Use:**
Implementing or changing a single NHL import stage.

**When Not to Use:**
Coordinating stage order; use `NhlImportOrchestrator` for orchestration.

**Public Interface:**
- `EmptyNhlCommand`
- Stage-specific service classes
- Stage-specific queued jobs

**Example Usage:**
```php
app(ImportNHLPlayByPlay::class)->import($gameId);
```

```bash
php artisan nhl:empty --games
php artisan nhl:empty --players
```

---

### NHL PBP Event Normalizer

**Name:** NHL PBP Event Normalizer
**Type:** Domain Rule Service
**Location:**
- `app/Services/NhlPbpEventNormalizer.php`
- `docs/architecture/imports/NhlPbpEventNormalizer.yaml`

**Purpose:**
Centralize NHL play-by-play event classification used by player summaries, unit summaries, validation triage, and import debugging. Regulation and overtime penalty-shot attempts remain boxscore-comparable for game shot totals, while shootout attempts remain excluded.

**When to Use:**
Classifying PBP events as boxscore-comparable shots, attempts, shootout-only events, or normalized penalty-minute contributors.

**When Not to Use:**
Fetching provider payloads, replacing official boxscore validation, or coordinating import stages.

**Public Interface:**
- `NhlPbpEventNormalizer`

**Example Usage:**
```php
$normalizer->isShotOnGoal($play);
```

---

### NHL Game Import Eligibility

**Name:** NHL Game Import Eligibility
**Type:** Domain Rule Service
**Location:**
- `app/Services/NhlGameImportEligibility.php`
- `docs/architecture/imports/NhlGameImportEligibility.yaml`

**Purpose:**
Centralize which NHL provider game types can be discovered, imported, and advanced through the game pipeline.

**When to Use:**
Filtering discovered games, validating PBP provider payloads, or guarding later import stages.

**When Not to Use:**
Defining game type meanings or deciding stage dependency order.

**Public Interface:**
- `NhlGameImportEligibility`

**Example Usage:**
```php
$eligibility->allowsStoredGame($gameId);
```

---

### NHL Game Import Rebuilder

**Name:** NHL Game Import Rebuilder
**Type:** Operational Import Repair Service
**Location:**
- `app/Services/NhlGameImportRebuilder.php`
- `docs/architecture/imports/NhlGameImportRebuilder.yaml`

**Purpose:**
Clear game-scoped NHL raw and derived import artifacts and requeue the canonical pipeline from PBP when parser changes make normal upserts insufficient.
Targeted on-ice replacements retain whole-game rollback and cancellation. Unit-shift
writes use the existing natural-key constraint through `NhlUnitShift::upsertForImport`
to avoid one nested transaction savepoint per new shift; no schema change is needed.

**When to Use:**
Repairing validation failures caused by stale game-scoped records or rerunning a game after parser semantics change.

**When Not to Use:**
Routine provider refreshes where natural-key upserts are sufficient.

**Public Interface:**
- `NhlGameImportRebuilder::rebuild()`
- `admin.nhl-validations.rebuild-game`

**Example Usage:**
```php
app(NhlGameImportRebuilder::class)->rebuild($gameId);
```

---

### NHL Plus Minus Calculator

**Name:** NHL Plus Minus Calculator
**Type:** Domain Rule Service
**Location:**
- `app/Services/NhlPlusMinusCalculator.php`
- `docs/architecture/imports/NhlPlusMinusCalculator.yaml`

**Purpose:**
Calculate skater plus/minus from eligible linked goal events and reconcile persisted player-game totals to official boxscore values when available.

**When to Use:**
After shift units and event-unit links exist for a game.

**When Not to Use:**
Before event links exist, or for individual scoring and goalie stats.

**Public Interface:**
- `NhlPlusMinusCalculator::calculate()`

**Example Usage:**
```php
app(NhlPlusMinusCalculator::class)->calculate($gameId);
```

---

### NHL Import Stages

**Name:** NHL Import Stages
**Type:** Domain Metadata Contract
**Location:**
- `app/Support/NhlImportStages.php`

**Purpose:**
Define the canonical NHL import stage order, dependencies, queue job mappings, and stale-timeout config keys, including boxscore before shifts so official targets are available for shift reconciliation.

**When to Use:**
Seeding import progress rows, checking stage dependencies, dispatching stage jobs, or sweeping stale running rows.

**When Not to Use:**
Performing stage transformations or persisting progress state.

**Public Interface:**
- `NhlImportStages::ordered()`
- `NhlImportStages::dependenciesFor()`
- `NhlImportStages::nextAfter()`
- `NhlImportStages::jobClassFor()`
- `NhlImportStages::timeoutConfigKeyFor()`

**Example Usage:**
```php
foreach (NhlImportStages::ordered() as $stage) {
    // process stage metadata
}
```

---

### NHL Game Source Preflight

**Name:** NHL Game Source Preflight
**Type:** Import Availability Gate
**Location:**
- `app/Services/NhlGameSourcePreflight.php`
- `app/Models/NhlGameSourceStatus.php`
- `app/Http/Controllers/Admin/NhlGameImportController.php`
- `database/migrations/2026_06_30_000003_create_nhl_game_source_statuses_table.php`

**Purpose:**
Verify PBP, boxscore, and shiftcharts source feeds before a game enters source-dependent NHL import stages, and persist blocked-source context for admin review.

**When to Use:**
Before claiming the PBP stage, when explaining why a discovered game is blocked from processing, or when an admin retries missing provider sources.

**When Not to Use:**
For boxscore stat validation after imports complete.

**Public Interface:**
- `NhlGameSourcePreflight::check()`
- `NhlGameSourcePreflight::storedOrCheck()`
- `NhlGameSourcePreflight::storedShiftsAvailable()`
- `NhlGameSourcePreflight::shiftsUrl()`
- `admin.nhl-game-imports.source-gaps`
- `admin.nhl-game-imports.source-gaps.rerun`

**Example Usage:**
```php
$result = app(NhlGameSourcePreflight::class)->check($gameId);
```

---

### NHL Game Context Import

**Name:** NHL Game Context Import
**Type:** Game Context Enrichment
**Location:**
- `app/Console/Commands/RefreshNhlGameContextCommand.php`
- `app/Jobs/RefreshNhlGameContextJob.php`
- `app/Services/NhlRightRailService.php`
- `app/Services/NhlGameContextImporter.php`
- `docs/architecture/imports/NhlGameContextImport.yaml`

**Purpose:**
Persist NHL right-rail referees, linesmen, and head coaches as non-blocking game context assignments.

**When to Use:**
Capturing or backfilling NHL game officials and team head coaches.

**When Not to Use:**
Replacing PBP, boxscore, shiftchart, schedule, roster, or player identity imports.

**Public Interface:**
- `RefreshNhlGameContextCommand`
- `RefreshNhlGameContextJob`
- `NhlRightRailService::payload()`
- `NhlGameContextImporter::import()`

**Example Usage:**
```php
app(NhlGameContextImporter::class)->import($gameId);
```

---

### NHL Game Summary Validation

**Name:** NHL Game Summary Validation
**Type:** Domain Validation Gate
**Location:**
- `app/Services/CompareNhlPbPBoxscore.php`
- `app/Services/ValidateNhlGameSummary.php`
- `app/Jobs/ValidateNhlGameSummaryJob.php`
- `app/Models/NhlGameValidation.php`
- `app/Models/NhlGameValidationDelta.php`
- `database/migrations/2026_06_29_010000_create_nhl_game_validations_table.php`

**Purpose:**
Persist an auditable validation result comparing computed NHL player game summaries against official NHL boxscore totals. Goalie offensive fields are not blocking validation fields because NHL boxscore goalie rows do not consistently provide goals, assists, points, or shots on goal.
Penalty-minute validation tolerates the NHL boxscore gap for match penalties only when a player's computed summary exceeds the official boxscore by exactly ten minutes per committed match-penalty event in imported play-by-play.

**When to Use:**
Validating completed NHL game summaries, persisting field-level deltas, or accepting reviewed exceptions.

**When Not to Use:**
Comparing unsupported provider fields, replacing import services, or presenting trusted public stats without approved validation state.

**Public Interface:**
- `CompareNhlPbPBoxscore::compare()`
- `ValidateNhlGameSummary::validate()`
- `ValidateNhlGameSummaryJob`
- `NhlGameValidation`
- `NhlGameValidationDelta`

**Example Usage:**
```php
$validation = app(ValidateNhlGameSummary::class)->validate($gameId);
```

---

### NHL Validation Troubleshooting Exporter

**Name:** NHL Validation Troubleshooting Exporter
**Type:** Import Debugging Artifact
**Location:**
- `app/Services/NhlValidationTroubleshootingExporter.php`
- `docs/architecture/imports/NhlValidationTroubleshootingExporter.yaml`

**Purpose:**
Write compact per-game markdown snapshots and raw provider payload text artifacts for failed NHL summary validations so standalone delta, boxscore, play-by-play, and shift context can be reviewed together.

**When to Use:**
Failed summary-boxscore validations that need durable local troubleshooting evidence.

**When Not to Use:**
Replacing persisted validation deltas or exporting public user-facing stats.

**Public Interface:**
- `NhlValidationTroubleshootingExporter::export()`

**Example Usage:**
```php
app(NhlValidationTroubleshootingExporter::class)->export($validation);
```

---

### NHL Strength On-Ice Stats

The `/stats/units` report supports summed combinations or combinations per game,
with date, game, and participating-player filters. Both modes read persisted
game-strength summaries; see `docs/architecture/stats/NhlStrengthOnIceStats.yaml`.

**Name:** NHL Strength On-Ice Stats
**Type:** Stats Aggregation Pattern
**Location:**
- `app/Services/SumNhlGameStrengthUnits.php`
- `app/Services/NhlStrengthStatsQuery.php`
- `app/Services/NhlTeamLines.php`
- `app/Http/Controllers/NhlLinesController.php`
- `resources/js/pages/Tools/Lines.vue`
- `app/Models/NhlUnitGameStrengthSummary.php`
- `app/Models/NhlPlayerGameStrengthSummary.php`
- `database/migrations/2026_06_29_020001_create_nhl_strength_summaries_table.php`

**Purpose:**
Persist strength-aware on-ice totals by game so stats requests can aggregate summaries instead of scanning raw play-by-play events.

**When to Use:**
Building unit or player on-ice stats by season, range, game type, or strength.

**When Not to Use:**
Importing raw play-by-play events, replacing validation, or storing cheap rate variants.

**Public Interface:**
- `SumNhlGameStrengthUnits::sum()`
- `NhlStrengthStatsQuery::players()`
- `NhlStrengthStatsQuery::units()`
- `NhlTeamLines::read()`
- `GET /tools/lines` named `tools.lines`
- `NhlUnitGameStrengthSummary`
- `NhlPlayerGameStrengthSummary`

**Example Usage:**
```php
app()->make(SumNhlGameStrengthUnits::class, ['gameId' => $gameId])->sum();
```

---

### Import Progress Repository

The existing run payload stores a versioned progress-summary projection refreshed
from committed import status events. Prepared admin polls read saved counts; older
visible runs initialize once. Source progress, admission and rollback remain canonical.
Authority: `docs/architecture/imports/ImportProgressRepository.yaml`.

**Name:** Import Progress Repository
**Type:** Persistence Abstraction
**Location:**
- `app/Repositories/NhlImportProgressRepo.php`
- `database/migrations/2025_08_13_155830_nhl_import_progress.php`
- `database/migrations/2026_07_29_000001_make_nhl_import_progress_unique_per_run.php`
- `database/migrations/2026_08_03_000001_add_sentry_failure_metadata_to_nhl_import_progress.php`

**Purpose:**
Centralize reads and writes to `nhl_import_progress` for import claim, status, dependency, stale-job behavior, run-aware game/stage uniqueness, rerun row seeding without historical run reassignment, and persisted failure diagnostics.
Full discovery and claims share atomic per-game admission across manual and scheduled runs. Overlapping games retain their active owner while other games continue; excluded games stay outside duplicate enrichment. Completed stage history remains intact, and scoped processing retains its separate lifecycle.
Completed discoveries do not reserve games. Full retries recover absent or excluded work after clearing stale generation checkpoints, and empty Full work reports an error rather than successful completion.
Game cleanup references have dedicated leading-column lookup indexes added concurrently by migration; migration definitions and `docs/DB_SCHEMA.md` enumerate their scope. Production catalog/query-plan evidence and human-run verification are recorded in `docs/analysis/nhl-import-cleanup-index-review.md`. Completed import checkpoints remain usable after indexing.

**When to Use:**
Any code that mutates or checks NHL import progress state.

**When Not to Use:**
Generic import runs, admin batch history, or non-NHL queue status.

**Public Interface:**
- `claim()`
- `isRunning()`
- `markCompleted()`
- `reschedule()`
- `rescheduleExistingRowsForRun()`
- `rescheduleExistingGameRowsForRun()`
- `markError()`
- `scheduledExists()`
- `completedDepsCount()`

**Example Usage:**
```php
if ($repo->claim($gameId, 'pbp')) {
    dispatch(new ImportPbpNhlJob($gameId));
}
```

---

### Player Identity Resolution

**Name:** Player Identity Resolution
**Type:** Import Identity Pattern
**Location:**
- `app/Models/PlayerExternalIdentity.php`
- `app/Events/PlayerExternalIdentityLinked.php`
- `app/Console/Commands/ResolveNhlCommand.php`
- `app/Console/Commands/RefreshNhlPlayerMetadataCommand.php`
- `app/Jobs/RefreshNhlPlayerMetadataChunkJob.php`
- `app/Jobs/ImportPlayersJob.php`
- `app/Jobs/ImportNhlDraftPicksJob.php`
- `app/Jobs/ResolveCanonicalPlayerNhlIdentityJob.php`
- `app/Jobs/RefreshNhlPlayerLandingJob.php`
- `app/Observers/PlayerNhlIdentityObserver.php`
- `app/Listeners/QueueNhlIdentityResolution.php`
- `app/Jobs/RefreshCapWagesContractsForIdentityJob.php`
- `app/Listeners/QueueCapWagesContractRefresh.php`
- `app/Services/NhlPlayerIdentityLookup.php`
- `app/Services/NhlLineupPlayerResolver.php`
- `app/Services/PlayerIdentityNormalizer.php`
- `app/Services/PlayerIdentityResolver.php`
- `database/migrations/*_create_player_external_identities_table.php`

**Purpose:**
Preserve provider-sourced hockey player identities separately from canonical players so imports can be idempotent, auditable, and expandable across NHL, Fantrax, CapWages, and future providers.

**When to Use:**
Importing provider player records or resolving provider IDs to canonical DynastyIQ players.

The shared name dictionary distinguishes spelling aliases from exact reviewed
lineup references. Exact references do not generate surname or initial variants;
canonical names and ambiguity safeguards remain unchanged.

**When Not to Use:**
Storing canonical player attributes, fantasy roster membership, or provider-only import payload semantics owned by another table.

**Rules:**
NHL draft identities check existing canonical players by normalized name and compatible position type before creating minimal prospect rows with `nhl_id = NULL`.
NHL draft imports resolve or create the canonical prospect before landing refresh, then use a draft payload NHL player id, an existing canonical `nhl_id`, or the NHL Stats cayenne lookup to refresh NHL landing metadata and upsert stats when an NHL id can be found.
NHL roster and prospect landing imports retry transient provider failures for the individual NHL player id and record persistent transient failures without aborting the whole team import.
NHL roster, prospect, and draft per-player landing failures are recorded and skipped without aborting the broader import run.
NHL player landing imports persist canonical player birth date, handedness, height, and weight when the landing payload provides those fields.
Non-NHL provider identity links may queue asynchronous NHL identity enrichment for canonical players without `nhl_id`; enrichment only updates the canonical player after exactly one NHL Stats player candidate is validated through the NHL player landing endpoint.
Canonical player creates and identity-evidence updates may queue the same asynchronous NHL identity enrichment when `nhl_id` is null and first-name, last-name, and position-type evidence is usable.
`NhlPlayerIdentityLookup` is the shared NHL Stats name-search and landing-validation abstraction for resolving an NHL player id from either a canonical player or first-name, last-name, and position-type evidence.
`NhlLineupPlayerResolver` is the shared local resolver for lineup names, abbreviations, aliases, and sweater references; lineup parsers and importers must not implement independent matching.
When an NHL id is newly assigned to a canonical player, the assignment must queue `RefreshNhlPlayerLandingJob` so the canonical NHL landing import refreshes player metadata and upserts legacy `stats` rows from `seasonTotals`.
NHL identity enrichment links the validated NHL identity to the existing canonical player before running the canonical NHL landing import so the refresh updates that player instead of creating a duplicate NHL row.
NHL identity enrichment rejects NHL Stats last-name spillover by exact normalized name and may reduce same-name ambiguity to a single current-team candidate.
NHL identity enrichment must merge a null-`nhl_id` duplicate into an existing NHL-owned player when validated NHL lookup resolves to an already-owned NHL id, then refresh NHL landing stats for the retained player.
NHL player resolution can queue `nhl:resolve --players` for background reconciliation, while the admin import registry uses `nhl:resolve --players --inline` so progress reflects actual resolver outcomes instead of unique job dispatch attempts.

**Public Interface:**
- `PlayerExternalIdentity`
- `Player::externalIdentities()`
- `PlayerIdentityNormalizer::normalizeName()`
- `PlayerIdentityResolver::upsertNhlIdentity()`
- `PlayerIdentityResolver::upsertNhlDraftIdentity()`
- `ResolveNhlCommand`
- `ImportPlayersJob`
- `ImportNhlDraftPicksJob`
- `ResolveCanonicalPlayerNhlIdentityJob`
- `RefreshNhlPlayerLandingJob`
- `PlayerNhlIdentityObserver`
- `QueueNhlIdentityResolution`
- `NhlPlayerIdentityLookup::resolveForPlayer()`
- `NhlPlayerIdentityLookup::resolveForName()`
- `NhlPlayerIdentityLookup::hasLookupEvidence()`
- `NhlLineupPlayerResolver::resolve()`
- `NhlLineupPlayerResolver::mentions()`
- `PlayerIdentityResolver::upsertFantraxIdentity()`
- `PlayerIdentityResolver::upsertYahooIdentity()`
- `PlayerIdentityResolver::upsertCapWagesIdentity()`
- `PlayerIdentityResolver::resolveNonAuthorityIdentity()`
- `PlayerIdentityResolver::linkIdentityToPlayer()`
- `PlayerExternalIdentityLinked`
- `RefreshCapWagesContractsForIdentityJob`
- `PlayerIdentityResolver::statusCountsByProvider()`

**Example Usage:**
```php
$identity = app(PlayerIdentityResolver::class)->upsertNhlIdentity($payload);
$player = Player::firstOrNew(['nhl_id' => $payload['playerId']]);
app(PlayerIdentityResolver::class)->linkIdentityToPlayer($identity, $player);
```

---

### CapWages Player Profiles

**Name:** CapWages Player Profiles
**Type:** Provider Detail Import Pattern
**Location:**
- `app/Models/CapWagesPlayer.php`
- `app/Console/Commands/EmptyCapWagesCommand.php`
- `app/Services/ImportCapWagesPlayer.php`
- `database/migrations/*_create_capwages_players_table.php`

**Purpose:**
Store CapWages-owned player profile details separately from provider identity matching and canonical player contracts.

**When to Use:**
Persisting or refreshing CapWages player detail payload fields before or after canonical player linkage.

**When Not to Use:**
Storing canonical player attributes, identity match state, or materialized contract rows before a player link exists.

**Rules:**
CapWages identity/profile import eligibility requires a payable non-buyout contract season at least as recent as the current calendar-year season key; buyout or dead-cap-only rows do not qualify retired/inactive players.
CapWages payloads with durable `nhlId` must link by `players.nhl_id` or remain unresolved; they must not create provisional canonical players with `nhl_id = NULL`.
CapWages list imports crawl pages sequentially with no fixed delay after successful pages; 403 responses trigger backoff.
CapWages player detail imports reuse cached raw payload only when `capwages_players.api_last_updated` is from the current day; older or missing provider freshness metadata requires a live detail request.
CapWages contract entries with signing dates are materialized into signed NHL player transactions, and CapWages import completion reconciles missing contract-signing transactions.
CapWages player detail 5xx responses and connection failures are recorded and skipped so one provider-side player failure does not fail the whole page import.
Admin import progress bars read processed/total counters from `import_runs` instead of parsing terminal output.

**Public Interface:**
- `CapWagesPlayer`
- `cap:empty`
- `ImportCapWagesPlayer::syncBySlug()`
- `ImportCapWagesPlayer::refreshContractsForLinkedIdentity()`

**Example Usage:**
```php
app(ImportCapWagesPlayer::class)->syncBySlug($slug, false);
```

---

### NHL Team Reference Data

**Name:** NHL Team Reference Data
**Type:** Import Reference Data Pattern
**Location:**
- `app/Models/NhlTeam.php`
- `app/Services/ImportNhlTeams.php`
- `app/Services/NhlTeamReference.php`
- `database/migrations/*_create_nhl_teams_table.php`

**Purpose:**
Store NHL-owned team identifiers and names so provider imports can normalize team evidence to NHL abbreviations.

**When to Use:**
Importing NHL team reference data or comparing provider team strings to canonical player team abbreviations.

**When Not to Use:**
Roster membership, standings, franchise history, or season-specific team state.

**Public Interface:**
- `NhlTeam`
- `ImportNhlTeams::sync()`
- `NhlTeamReference::normalizeToAbbrev()`
- `NhlTeamReference::idForAbbrev()`

**Example Usage:**
```php
$abbrev = app(NhlTeamReference::class)->normalizeToAbbrev('Toronto Maple Leafs');
```

---

### NHL Player Transactions

**Name:** NHL Player Transactions
**Type:** Import History Pattern
**Location:**
- `app/Models/NhlPlayerTransaction.php`
- `app/Services/ImportCapWagesPlayer.php`
- `database/migrations/*_create_nhl_player_transactions_table.php`

**Purpose:**
Store real hockey player movement history separately from fantasy roster transactions.

**When to Use:**
Persisting provider-sourced NHL-domain player acquisition, contract-signing, or movement events.

**When Not to Use:**
Fantasy roster adds, drops, trades, waivers, or league-specific transactions.

**Public Interface:**
- `NhlPlayerTransaction`
- `ImportCapWagesPlayer::syncBySlug()`

**Example Usage:**
```php
NhlPlayerTransaction::query()->where('player_id', $player->id)->get();
```

---

## Platform Integrations

### Fantasy Provider League Access

**Name:** Fantasy Provider League Access
**Type:** External Platform Integration Pattern
**Location:**
- `app/Support/FantasyProvider.php`
- `app/Services/FantasyIntegrationState.php`
- `app/Services/FantasyLeagueAccess.php`
- `app/Http/Controllers/LeagueController.php`

**Purpose:**
Expose provider-neutral fantasy readiness and active league access for navigation and direct Leagues route access.

**When to Use:**
Determining whether a user can access the Leagues experience, returning a fantasy provider state payload, or querying active leagues across ready providers.

**When Not to Use:**
Storing provider credentials, importing provider-specific payloads, or replacing Fantrax/Yahoo sync jobs.

**Public Interface:**
- `FantasyProvider::leagueProviders()`
- `FantasyIntegrationState::forProvider()`
- `FantasyIntegrationState::forUser()`
- `FantasyLeagueAccess::canViewLeagues()`
- `FantasyLeagueAccess::activeLeaguesForUser()`

**Example Usage:**
```php
$leagues = app(FantasyLeagueAccess::class)->activeLeaguesForUser($user)->get();
```

---

### Fantrax User Connection

Official Fantrax API consumers share configured `FANTRAX_API_KEY` query
authentication and `DynastyIQ/1.0` identification through `HasAPITrait`, including
manual/queued/scheduled league, draft, import and Matchup reads. Provider error
envelopes fail before persistence; approved outbound IPs remain required. User
Secret IDs remain independent encrypted credentials. Website RPC/browser access
is separate. See `integrations/FantraxUserConnection.yaml`,
`integrations/FantraxLeagueSync.yaml` and `docs/integrations/fantrax-api.md`.


**Name:** Fantrax User Connection
**Type:** External Platform Integration Pattern
**Location:**
- `app/Http/Controllers/FantraxUserController.php`
- `app/Models/IntegrationSecret.php`
- `app/Services/ConnectFantraxUser.php`
- `app/Services/FantasyIntegrationState.php`
- `app/Services/ImportUserFantraxLeagues.php`
- `app/Events/FantraxUserConnected.php`
- `app/Listeners/HandleFantraxUserConnected.php`

**Purpose:**
Store a user's Fantrax integration secret, trigger Fantrax league/team imports, deactivate user league assignments on disconnect, and derive user-facing Fantrax readiness state for navigation and route access.

**When to Use:**
Connecting, disconnecting, or refreshing a user's Fantrax account.

**When Not to Use:**
Provider accounts owned by an organization, Patreon sync, or Discord OAuth login.

**Public Interface:**
- `integrations.fantrax.save`
- `integrations.fantrax.disconnect`
- `ConnectFantraxUser`
- `IntegrationSecret`
- `FantasyIntegrationState`
- `FantraxUserConnected`

**Example Usage:**
```php
$state = app(FantasyIntegrationState::class)->forProvider($user, FantasyProvider::FANTRAX);
```

---

### Fantrax League Sync

Pending background syncs coalesce by league through shared database-cache locks;
draft polls coalesce without discarding distinct supplied draft payloads.

**Name:** Fantrax League Sync
**Type:** External Platform Sync Pattern
**Location:**
- `app/Services/FantraxLeagueService.php`
- `app/Console/Commands/FantraxInspectLogosCommand.php`
- `app/Services/SyncFantraxLeague.php`
- `app/Services/FantraxScoringCategoryMapper.php`
- `app/Services/PlatformLeagueScoringCategoryService.php`
- `app/Services/PlatformLeaguePlayerStatService.php`
- `app/Services/FantraxLogoSyncService.php`
- `app/Support/FantraxViewerScope.php`
- `app/Support/FantraxLogoBrowserProfile.php`
- `app/Services/ImportFantraxLeagues.php`
- `app/Services/ImportFantraxPlayers.php`
- `app/Jobs/SyncFantraxLeagueJob.php`
- `app/Jobs/SyncFantraxTeamJob.php`
- `app/Events/TeamLogosSynced.php`
- `app/Listeners/SyncFantraxRosterMembershipsForLinkedIdentity.php`
- `app/Models/PlatformLeague.php`
- `app/Models/PlatformLeaguePlayerStat.php`
- `app/Models/PlatformLeagueScoringCategory.php`
- `app/Models/PlatformTeam.php`
- `app/Models/PlatformRosterMembership.php`
- `app/Models/PlatformPlayerId.php`

**Purpose:**
Map Fantrax leagues, teams, rosters, and player identities into platform-neutral tables.
Fantrax import, league-sync, and draft-sync jobs use the dedicated one-worker `fantrax` queue so provider backlogs cannot starve other work.
Provider league and team logo URLs may be stored on the platform-neutral league and team rows when Fantrax exposes them. Fantrax team logos must come from explicit provider payload fields, not derived team-id paths.
Fantrax logo candidates resolve local teams by provider team ID first, then normalized provider team name, and sync responses distinguish no candidates, unmatched candidates, and persisted updates.
Selected Fantrax logo sync inspects every configured source URL before deciding no league logos were found, and it ignores candidates that explicitly belong to another Fantrax league.
Authenticated browser logo extraction backend code is league-scoped and persists only explicit provider logo URLs when the browser profile is ready, and commissioner-facing setup surfaces may expose the guarded sync entry point.
Completed browser logo extraction may broadcast a user-scoped logo update event so the league list can update without a page refresh.
Fantrax league scoring categories are enriched from the platform category mapping dictionary during league sync, with manual mappings overriding dictionary auto mappings while preserving support metadata.
Provider scoring categories that power league UI persist to platform_league_scoring_categories; platform_leagues.scoring_settings may retain raw provider scoring payload for fallback and audit context.
Fantrax scoring system type is retained on league scoring settings; points leagues can compute read-time Fantasy Pts from persisted scoring weights, while rotisserie/category leagues remain category-column views.
Provider-earned fantasy player stats that power league fantasy results persist to platform_league_player_stats and remain distinct from DynastyIQ NHL source-of-truth season stats.
Fantrax public API does not currently expose individual fantasy stat totals, so provider stat sync remains dormant unless a verified provider payload is configured.
Fantrax player stat sync is non-blocking, and league stats views may display provider scoring categories that DynastyIQ cannot locally derive only when provider-earned stat rows supply those values.
Provider scoring category sync normalizes shorthand group names, upserts current rows, and deletes stale rows no longer present in the provider payload.
Scheduled league refresh uses the same league sync path as the user-triggered top-level Leagues refresh action and runs on a four-hour cadence.
Fantrax league shape metadata is persisted under platform league settings, including duplicate-player behavior, player-pool scope, team division labels, period counts, draft shape, and salary/contract detection.
Team division or pool labels are preserved on platform team extras when Fantrax exposes them through either `teamInfo` or top-level team map entries.
Division-scoped Fantrax league reads in the /leagues experience default users to their own Fantrax division or pool, including commissioner users.
Fantrax viewer division scope is resolved through `FantraxViewerScope` when league-facing read payloads need to filter teams, ownership, draft rows, or roster context.

**When to Use:**
Syncing Fantrax leagues, updating rosters, resolving Fantrax player identity, or rendering league availability.

**When Not to Use:**
NHL source-of-truth stats imports or Patreon membership syncing.

**Public Interface:**
- `SyncFantraxLeagueJob`
- `SyncFantraxTeamJob`
- `SyncFantraxRosterMembershipsForLinkedIdentity`
- `FantraxLeagueService`
- `FantraxScoringCategoryMapper`
- `PlatformLeagueScoringCategoryService`
- `PlatformLeaguePlayerStatService`
- `FantraxLogoSyncService`
- `FantraxViewerScope`
- `leagues.team-logos.sync`
- `community.leagues.team-logos.sync`
- `TeamLogosSynced`
- `fantrax:inspect-logos`
- `FantraxLogoBrowserProfile`
- Platform league/team/roster models
- Platform league player stat rows
- Platform league scoring category rows

**Example Usage:**
```php
dispatch(new SyncFantraxLeagueJob($platformLeague->id));
```

---

### Platform Transaction Ingestion

**Name:** Platform Transaction Ingestion
**Type:** External Platform Import Pattern
**Location:**
- `database/migrations/*_create_platform_transactions_tables.php`
- `app/Models/PlatformTransaction.php`
- `app/Models/PlatformTransactionEntry.php`
- `app/Services/FantraxTransactionHistoryBrowserRpc.php`
- `app/Services/TradeTransactionCardRenderer.php`
- `app/Services/ClaimDropTransactionCardRenderer.php`
- `scripts/fetch-fantrax-transaction-history-rpc.mjs`
- `app/Http/Controllers/CommunityLeagues.php`

**Purpose:**
Store fantasy platform transaction history separately from NHL player movement and current roster state.

**When to Use:**
Importing fantasy platform trades, claims, drops, lineup movements, raw provider transaction evidence, and manual-refresh transaction announcements.

**When Not to Use:**
Storing real NHL player movement, deriving current roster state, persisting AI trade analysis, or sending scheduled/bot-driven Discord transaction announcements.

**Public Interface:**
- `PlatformTransaction`
- `PlatformTransactionEntry`
- `FantraxTransactionHistoryBrowserRpc`
- `TradeTransactionCardRenderer`
- `ClaimDropTransactionCardRenderer`
- `community.leagues.options`
- `community.leagues.options.update`
- `community.leagues.transactions.browser-rpc`

**Example Usage:**
```php
$transaction = PlatformTransaction::query()
    ->where('platform_league_id', $platformLeague->id)
    ->where('source_key', $sourceKey)
    ->first();
```

---

### Platform Category Mapping Import

**Name:** Platform Category Mapping Import
**Type:** Admin Import Dictionary
**Location:**
- `app/Services/ImportPlatformCategoryMappings.php`
- `app/Console/Commands/ImportFantraxCategoryDefinitionsCommand.php`
- `app/Console/Commands/BackfillPlatformLeagueScoringCategoriesCommand.php`
- `app/Models/FantasyScoringCategoryMapping.php`
- `app/Models/PlatformLeagueScoringCategory.php`
- `database/migrations/2026_07_09_000000_create_fantasy_scoring_category_mappings_table.php`
- `database/migrations/2026_07_10_000000_create_platform_league_scoring_categories_table.php`

**Purpose:**
Import provider scoring category definitions and DynastyIQ stat alignment metadata into a platform-neutral dictionary table.
Existing platform_leagues.scoring_settings category JSON may be backfilled into platform_league_scoring_categories before JSON fallback is retired.

**When to Use:**
Importing Fantrax category definition templates, preparing provider scoring settings for supportability checks, or adding category dictionaries for future fantasy platforms.

**When Not to Use:**
Syncing league rosters, importing player stats, or running NHL game and season stat pipelines.

**Public Interface:**
- `AdminImports::sources()`
- `fantrax:import-category-definitions`
- `platform-leagues:backfill-scoring-categories`
- `ImportPlatformCategoryMappings::import()`

**Example Usage:**
```bash
php artisan fantrax:import-category-definitions --path=docs/import-templates/fantrax_category_alignment.csv
```

---

### Fantrax Drafting Window

**Name:** Fantrax Drafting Window
**Type:** External Platform View Payload
**Location:**
- `app/Services/FantraxDraftingWindow.php`
- `app/Http/Controllers/CommunityLeagues.php`
- `app/ViewModels/LeagueShowViewModel.php`
- `app/DTO/LeagueShowDto.php`
- `resources/views/communities/leagues/show.blade.php`

**Purpose:**
Normalize Fantrax draft payloads into a stable community league show drafting view contract.

**When to Use:**
Rendering Fantrax draft results on community league detail pages or enriching drafted Fantrax player ids for display.

**When Not to Use:**
Persisting Fantrax draft history, syncing Fantrax rosters, or importing canonical NHL source data.

**Public Interface:**
- `FantraxDraftingWindow`
- `CommunityLeagues::show`
- `LeagueShowViewModel`
- `LeagueShowDto`

**Example Usage:**
```php
$drafting = app(FantraxDraftingWindow::class)->normalize($leagueInfo, $draftResults);
```

---

### Draft Central Draft Model

**Name:** Draft Central Draft Model
**Type:** First-Party Domain Model
**Location:**
- `app/Models/Draft.php`
- `app/Models/DraftPick.php`
- `app/Models/DraftNotificationSetting.php`
- `app/Events/DraftPickMade.php`
- `database/migrations/*_create_drafts_tables.php`

**Purpose:**
Store platform-neutral draft configuration, pick order, pick selections, and notification settings for Draft Central.
Provider draft order shape is retained in draft settings, and division-scoped mirrored drafts may leave overall pick empty because provider pick numbers can repeat by division.
DraftPickMade may trigger a minimal current roster membership update, while full roster slot/status metadata remains owned by provider roster sync.

**When to Use:**
Building Draft Central UI/API payloads, mirroring provider draft data, or running DynastyIQ-managed drafts.

**When Not to Use:**
Raw provider polling snapshots or full current platform roster sync from provider roster payloads.

**Public Interface:**
- `Draft`
- `DraftPick`
- `DraftNotificationSetting`
- `DraftPickMade`
- `drafts`
- `draft_picks`
- `draft_notification_settings`

**Example Usage:**
```php
$draft = Draft::query()->with(['picks', 'currentPick'])->findOrFail($draftId);
```

---

### League Commissioner Role

**Name:** League Commissioner Role
**Type:** Authorization Pattern
**Location:**
- `app/Models/LeagueUserRole.php`
- `database/migrations/*_create_league_user_roles_table.php`
- `app/Console/Commands/BackfillLeagueCommissionersCommand.php`
- `app/Http/Controllers/LeaguesController.php`
- `app/Http/Controllers/LeagueController.php`

**Purpose:**
Assign users commissioner authority for one specific internal league.

**When to Use:**
League-level management controls, default commissioner assignment during community league creation, and backfilling existing community leagues from organization ownership.

**When Not to Use:**
Organization-wide roles, provider roster ownership, or team membership.

**Public Interface:**
- `LeagueUserRole`
- `league_user_roles`
- `User::isCommissionerForLeague`
- `leagues:backfill-commissioners`

**Example Usage:**
```php
$canManage = $user->isCommissionerForLeague($league->id);
```

---

### Platform State Service

**Name:** Platform State Service
**Type:** Support Service
**Location:**
- `app/Services/PlatformState.php`
- `app/Models/PlatformLeague.php`
- `app/Models/PlatformTeam.php`

**Purpose:**
Provide reusable platform integration state checks and display helpers.

**When to Use:**
Rendering connection state or choosing behavior based on an external platform link.

**When Not to Use:**
Executing sync jobs or storing provider credentials.

**Public Interface:**
- `PlatformState`

**Example Usage:**
```php
$state = app(PlatformState::class);
```

---

### Platform League Roster Slots

**Name:** Platform League Roster Slots
**Type:** External Platform Integration Pattern
**Location:**
- `app/Models/PlatformLeagueRosterSlot.php`
- `app/Models/PlatformLeague.php`
- `app/Http/Controllers/LeagueController.php`
- `app/Services/YahooFantasyLeagueService.php`
- `database/migrations/*_create_platform_league_roster_slots_table.php`

**Purpose:**
Store provider-neutral roster slot order and counts for platform leagues so roster displays can follow league settings.
Fantrax league sync upserts these rows from `getLeagueInfo.rosterInfo.positionConstraints` and stores the raw provider constraint payload on each slot row.
Fantrax roster slot sort order is normalized to DynastyIQ hockey display order rather than raw provider map order.

**When to Use:**
Importing league roster position settings from external fantasy providers or sorting platform roster memberships for display.

**When Not to Use:**
Current roster membership storage, scoring categories, standings, or provider setting guesses without source payloads.

**Public Interface:**
- `PlatformLeagueRosterSlot`
- `PlatformLeague::rosterSlots()`
- `platform_league_roster_slots`

**Example Usage:**
```php
$slotOrder = $league->rosterSlots()->pluck('sort_order', 'slot');
```

---

### Yahoo Fantasy League Sync

**Name:** Yahoo Fantasy League Sync
**Type:** External Platform Sync Pattern
**Location:**
- `app/Jobs/SyncYahooTeamRosterJob.php`
- `app/Services/YahooFantasyLeagueService.php`
- `app/Services/YahooFantasyClient.php`
- `app/Models/YahooFantasyConnection.php`
- `app/Models/PlatformLeague.php`
- `app/Models/PlatformLeagueRosterSlot.php`
- `app/Models/PlatformTeam.php`
- `app/Http/Controllers/LeagueController.php`
- `app/Http/Controllers/Admin/YahooOAuthProbeController.php`

**Purpose:**
Map a connected Yahoo Fantasy user's hockey leagues, league settings, scoring categories, roster settings, and teams into platform-neutral league tables.

**When to Use:**
Syncing Yahoo leagues after OAuth connection, refreshing Yahoo league assignments, importing Yahoo league settings, scoring categories, roster position settings, or making Yahoo leagues available through the shared Leagues experience.

**When Not to Use:**
Yahoo player imports, standings, scoreboard data, or transactions.

**Public Interface:**
- `SyncYahooTeamRosterJob`
- `PlatformLeague::rosterSlots()`
- `YahooFantasyLeagueService::syncForConnection()`
- `YahooFantasyClient::fantasyXmlForConnection()`
- `integrations.yahoo.callback`
- `admin.yahoo.oauth.callback`
- `leagues.yahoo.resync`

**Example Usage:**
```php
$summary = app(YahooFantasyLeagueService::class)->syncForConnection($connection);
```

---

### Yahoo Fantasy Roster Sync

**Name:** Yahoo Fantasy Roster Sync
**Type:** External Platform Sync Pattern
**Location:**
- `app/Jobs/SyncYahooTeamRosterJob.php`
- `app/Services/YahooFantasyRosterService.php`
- `app/Services/YahooFantasyClient.php`
- `app/Services/PlayerIdentityResolver.php`
- `app/Models/YahooPlayer.php`
- `app/Models/PlatformTeam.php`

**Purpose:**
Map Yahoo Fantasy team rosters through Yahoo player staging and canonical identities into platform roster memberships.

**When to Use:**
Syncing current Yahoo rosters for owned Yahoo teams or updating Yahoo platform roster memberships.

**When Not to Use:**
Yahoo league discovery, all-player collection imports, or rendering league rosters directly from provider XML.

**Notes:**
Roster sync reports payload, identity resolution, membership insert/update, and stale-close counts, and may persist the latest summary on `platform_teams.extras` for diagnostics.

**Public Interface:**
- `SyncYahooTeamRosterJob`
- `YahooFantasyRosterService::syncTeam()`

**Example Usage:**
```php
SyncYahooTeamRosterJob::dispatch($platformTeam->id);
```

---

### Patreon Provider Sync

**Name:** Patreon Provider Sync
**Type:** External Provider Sync Pattern
**Location:**
- `app/Http/Controllers/PatreonConnectController.php`
- `app/Http/Controllers/PatreonSyncController.php`
- `app/Http/Controllers/PatreonWebhookController.php`
- `app/Services/Patreon/PatreonClient.php`
- `app/Services/Patreon/PatreonSyncService.php`
- `app/Services/Patreon/MembershipSyncService.php`
- `app/Services/Patreon/TierMapper.php`
- `app/Console/Commands/PatreonNightlySync.php`
- `app/Models/ProviderAccount.php`
- `app/Models/MembershipEvent.php`

**Purpose:**
Connect organization-owned Patreon accounts, sync campaign tiers and memberships, and process Patreon webhooks.

**When to Use:**
Patreon OAuth, manual sync, nightly sync, webhook handling, tier mapping, and provider membership updates.

**When Not to Use:**
User login OAuth, Fantrax imports, or manual community membership changes unrelated to provider sync.

**Public Interface:**
- `patreon.redirect`
- `patreon.callback`
- `patreon.sync`
- `patreon.webhook`
- `PatreonSyncService`
- `MembershipSyncService`

**Example Usage:**
```php
app(PatreonSyncService::class)->syncProviderAccount($providerAccount);
```

---

### Discord Server Connection

**Name:** Discord Server Connection
**Type:** External Platform Connection Pattern
**Location:**
- `app/Models/DiscordServer.php`
- `app/Http/Controllers/Auth/DiscordServerCallbackController.php`
- `app/Http/Controllers/DiscordCommunityMemberRefreshController.php`
- `app/Http/Controllers/Api/DiscordWebhookController.php`
- `app/Services/DiscordCommunityMemberSyncService.php`
- `app/Events/DiscordMemberConnected.php`
- `app/Listeners/MarkDiscordConnected.php`

**Purpose:**
Attach Discord guilds to organizations and connect Discord member events to users, memberships, and bot behavior.

**When to Use:**
Guild connection OAuth, Discord member join webhooks, manual Discord member refresh, and server-aware community features.

**When Not to Use:**
General OAuth login, Fantrax role sync internals, or non-Discord provider data.

**Public Interface:**
- `discord-server.redirect`
- `discord-server.callback`
- `organizations.discord-servers.members.refresh`
- `discord.webhooks.memberJoined`
- `DiscordServer`
- `DiscordCommunityMemberSyncService`

**Example Usage:**
```php
event(new DiscordMemberConnected($user, $discordServer));
```

---

### Discord Bot Bridge

**Name:** Discord Bot Bridge
**Type:** Cross-Runtime Integration Pattern
**Location:**
- `app/Events/BotFantraxLinked.php`
- `app/Http/Controllers/Api/DiscordWebhookController.php`
- `resources/js/echo.js`
- `diq-bot/bot.js`
- `diq-bot/features/connect.js`
- `diq-bot/features/user-teams.js`
- `diq-bot/features/assign-fantrax-roles.js`

**Purpose:**
Bridge Laravel domain events and HTTP APIs to the Discord bot process.

**When to Use:**
Bot-facing user team lookup, Fantrax linked status checks, bot-originated Fantrax connection, and bot role assignment events.

**When Not to Use:**
Browser-only realtime UI or backend-only sync logic.

**Public Interface:**
- `/api/discord/users/{discord_id}`
- `/api/discord/fantrax/connect`
- `/api/diq/is-fantrax`
- `BotFantraxLinked`
- `/diq connect`

**Example Usage:**
```php
event(new BotFantraxLinked($user));
```

---

## Admin & Imports

### Admin Import Registry

Fantrax player imports share bounded admission and sequential chunks across all
entrypoints. Inputs/checkpoints persist in import-run metadata rather than an
expiring cache; only the persisted admin schedule triggers automatic player imports.

**Name:** Admin Import Registry
**Type:** Admin Service Pattern
**Location:**
- `app/Services/AdminImports.php`
- `app/Http/Controllers/Admin/ImportsController.php`
- `app/Jobs/RunImportCommandJob.php`
- `app/Console/Commands/RefreshNhlPlayerMetadataCommand.php`
- `app/Jobs/RefreshNhlPlayerMetadataChunkJob.php`
- `bootstrap/app.php`
- `resources/views/admin/imports.blade.php`
- `resources/js/admin/admin-hub.js`

**Purpose:**
Define manually runnable import sources and dispatch them as queue batches from the admin UI.

**When to Use:**
Adding or running an admin-triggered import command.

**When Not to Use:**
NHL stage orchestration, which is handled by the NHL import pipeline.

**Public Interface:**
- `AdminImports::sources()`
- `AdminImports::dispatch()`
- `nhl:refresh-player-metadata`
- `admin.imports`
- `admin.imports.run`
- `admin.imports.retry`

**Example Usage:**
```php
$batch = app(AdminImports::class)->dispatch('fantrax');
```

---

### Admin Import Schedule

Game boxscore scheduling uses a per-game successful-refresh timestamp and persisted pregame and live intervals. The Vue Games drawer autosaves these settings and the start-before-puck-drop cutoff. Canonical rules: `docs/architecture/admin/AdminImportRegistry.yaml`.

**Name:** Admin Import Schedule
**Type:** Persisted Scheduler Dispatch Pattern
**Location:** `app/Services/AdminImportSchedules.php`, `app/Console/Commands/DispatchScheduledAdminImportsCommand.php`, `routes/console.php`

**Purpose:** Persist opt-in intervals in seconds and queue due admin imports through the existing registry without running provider work in the scheduler. Anticipated lineups support a timezone-aware daily anchor, once-or-recurring outside-window execution, and an optional recurring two-hour pregame window. The `nhl-game-boxscores` source runs only while UTC today contains a game not stored as FINAL.

**Public Interface:** `PUT /admin/imports/{key}/schedule`, `admin:dispatch-scheduled-imports`, `admin_import_schedules`.

### Vue Toggle Switch

**Type:** Reusable UI Component

**Location:** `resources/js/components/ToggleSwitch.vue`

**Purpose:** Provide an accessible Tailwind-styled binary switch with `v-model` compatibility, disabled state, and motion-compliant visual feedback.

**Public Interface:** `modelValue`, `disabled`, `label`, `describedBy`, and the `update:modelValue` event.

**Example Usage:** `<ToggleSwitch v-model="enabled" label="Enable synchronization" />`

---

### Import Broadcast Stream

**Name:** Import Broadcast Stream
**Type:** Realtime Feedback Pattern
**Location:**
- `app/Support/ImportBroadcast.php`
- `app/Events/ImportStreamEvent.php`
- `app/Models/ImportRun.php`
- `resources/js/admin/admin-hub.js`

**Purpose:**
Publish import progress and operational messages to admin UI consumers, and persist admin import lifecycle timing through ImportRun.

**When to Use:**
Long-running import workflows that should surface progress without requiring a manual refresh.

**When Not to Use:**
Domain events that should not be displayed as import-stream UI messages.

**Public Interface:**
- `ImportBroadcast`
- `ImportStreamEvent`
- `ImportRun`

**Example Usage:**
```php
$broadcast = new ImportBroadcast('fantrax', $batchId);
$broadcast->started();
```

---

### Admin Player Triage

**Name:** Admin Player Triage
**Type:** Admin Workflow Pattern
**Location:**
- `app/Http/Controllers/Admin/PlayerTriageController.php`
- `app/Models/Player.php`
- `app/Models/PlayerExternalIdentity.php`
- `resources/views/admin/player-triage.blade.php`
- `resources/js/admin/player-triage.js`
- `resources/js/admin/player-triage-inbox.js`
- `resources/js/admin/player-triage-detail.js`

**Purpose:**
Resolve imported provider player identities against canonical application players through a manual admin inbox.

**When to Use:**
Reviewing low-confidence unmatched, candidate, or conflicting provider identities by default; filtering external identities by source provider for missing canonical links or source-to-source coverage through canonical player links; switching between unmatched, matched, and all triage states; displaying or applying current resolver recommendations; linking matching-source identities to covered canonical players; manually linking an identity to a canonical player; or ignoring/deferring an identity that should not be linked yet.

The browser-side inbox owns the currently loaded identity JSON and filters that loaded payload locally for player search input while preserving SearchField focus. Its count display distinguishes total matching identities from the browser-loaded slice when server payloads are capped. It also owns inbox loading, loaded, empty, and error rendering from page-level events. The browser-side detail panel owns selected identity detail JSON and renders loading, loaded, empty, and error states from page-level events; it may show an immediate selected-identity preview header before full detail JSON resolves and receives full detail data from a dedicated web-authenticated admin JSON route.
Embedded player triage JSON requests should return inbox/detail payloads without re-rendering the full Blade fragment after the initial fragment load, and resolver recommendation previews must bound canonical player candidates by identity name evidence before applying PHP scoring.

**When Not to Use:**
Normal player display, legacy platform identity workflows, bulk triage, or automated NHL stat imports that do not require manual identity triage.

**Public Interface:**
- `admin.player-triage`
- `admin.player-triage.detail`
- `admin.player-triage.link`
- `admin.player-triage.link-matching-source`
- `admin.player-triage.link-external-source`
- `admin.player-triage.create-canonical`
- `admin.player-triage.resolve`
- `admin.player-triage.ignore`
- `admin.player-triage.defer`

**Example Usage:**
```php
Route::post('/player-triage/identities/{identity}/link', [PlayerTriageController::class, 'link']);
```

---

### Admin NHL Game Imports

Status polling reads saved summaries and avoids per-run source recounts. Run game
diagnostics load from an authorized per-run endpoint when expanded; explicit inline
details remain available for compatibility. Browser requests coalesce and retain
existing rows during refresh. Authority: `docs/architecture/admin/AdminNhlGameImports.yaml`.

**Name:** Admin NHL Game Imports
**Type:** Admin Queue Orchestration UI
**Location:**
- `app/Http/Controllers/Admin/NhlGameImportController.php`
- `app/Jobs/SeasonSumJob.php`
- `app/Models/NhlGameImportRun.php`
- `app/Events/NhlGameImportStatusUpdated.php`
- `resources/js/pages/Admin/Dashboard.vue`
- `resources/js/admin/admin-hub.js`
- `docs/architecture/admin/AdminNhlGameImports.yaml`

**Purpose:**
Dispatch and monitor NHL game discovery, processing, shots-only fact collection, duplicate play-by-play repair, season stat rollup, and queued game-data reset jobs from the admin control panel. Every run row exposes a Re Run action, Process/Re Run actions update through AJAX without leaving the current tab, shots-only completed rows summarize processed versus processable games, and import broadcasts refresh loaded validation panels so resolved validation rows disappear without a page refresh.

**When to Use:**
Admin-triggered NHL game discovery, discovery-row processing actions, shots-only fact collection from imported play-by-play, full run replays, duplicate play-by-play repair setup and execution, season stat rollups, queued nhl:empty --games resets, recent orchestration progress display, and live validation-panel refreshes.

**When Not to Use:**
Synchronous web-request imports, NHL stage transformation ownership, or replacing `nhl_import_progress`.

**Public Interface:**
- `admin.nhl-game-imports.status`
- `admin.nhl-game-imports.source-gaps`
- `admin.nhl-game-imports.source-gaps.rerun`
- `admin.nhl-game-imports.games.rerun`
- `admin.nhl-game-imports.duplicate-pbp.scan`
- `admin.nhl-game-imports.duplicate-pbp.dedupe`
- `admin.nhl-game-imports.discover`
- `admin.nhl-game-imports.process`
- `admin.nhl-game-imports.process-shots`
- `admin.nhl-game-imports.season-sync`
- `admin.nhl-game-imports.empty-games`
- `NhlGameImportRun`
- `NhlGameImportStatusUpdated`

**Example Usage:**
```php
NhlOrchestratorJob::dispatch($gameDate);
SeasonSumJob::dispatch($seasonId, $runId);
```

---

### Admin NHL Shot Attempts

**Name:** Admin NHL Shot Attempts
**Type:** Admin Analytics Review UI
**Location:**
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `routes/web.php`
- `docs/architecture/admin/AdminNhlShotAttempts.yaml`

**Purpose:**
Provide a super-admin review panel for raw NHL shot-attempt facts, single-factor rates, grouped rates, biometric and bio-context impact cuts, QA coverage, expected-goals model review, offensive projection review, and projected matchup simulation.

**When to Use:**
Inspecting `nhl_shot_attempts_facts`, reviewing grouped shot rates, comparing individual factors before SAT modeling, reviewing observed biometric impacts with minimum-attempt thresholds, comparing objective height and weight ranges against shot context, reviewing TOI/offensive skater projection outputs, simulating projected team matchups, and auditing missing or suspicious shot-fact fields.

**When Not to Use:**
Running imports, mutating shot facts, replacing Game Imports, or adding biometric fields into model training without separate approval.

**Public Interface:**
- `admin.nhl-shot-attempts.index`
- `admin.nhl-shot-attempts.projections.build`
- `admin.nhl-shot-attempts.toi-projections.build`
- `admin.nhl-shot-attempts.xg.build`
- `NhlProjectedTeamMatchupSimulator`
- `NhlShotAttemptController::buildProjections()`
- `NhlShotAttemptController::buildToiProjections()`
- `NhlShotAttemptController::buildXg()`
- `NhlShotAttemptController::index()`

**Example Usage:**
```php
Route::get('/admin/nhl-shot-attempts', [NhlShotAttemptController::class, 'index']);
```

---

### Admin NHL Faceoffs

**Name:** Admin NHL Faceoffs
**Type:** Admin Analytics Review UI
**Location:**
- `app/Http/Controllers/Admin/NhlFaceoffController.php`
- `resources/views/admin/nhl-faceoffs/index.blade.php`
- `docs/architecture/admin/AdminNhlFaceoffs.yaml`

**Purpose:**
Provide a super-admin review panel for NHL faceoff territory-movement aggregates by team, player, unit, and game.

**When to Use:**
Inspecting faceoff volume, zone distribution, advanced percentage, held percentage, retreated percentage, low-sample-filtered aggregate rows, and game-level missing next-event context.

**When Not to Use:**
Running imports, mutating faceoff facts, replacing Game Imports, or building public stats pages for non-admin users.

**Public Interface:**
- `admin.nhl-faceoffs.index`
- `NhlFaceoffController::index()`

**Example Usage:**
```php
Route::get('/admin/nhl-faceoffs', [NhlFaceoffController::class, 'index']);
```

---

## UI Architecture

### UI Design Authority

**Name:** UI Design Authority
**Type:** UI Governance Rule
**Location:**
- `docs/UI_DESIGN.md`
- `docs/ui_backlog.md`

**Purpose:**
Define the required UI direction for new and materially touched UI while tracking existing deviations separately.

**When to Use:**
Any UI change, page migration, Blade component update, or frontend JavaScript work.

**When Not to Use:**
Backend-only changes with no user-facing UI impact.

**Public Interface:**
- `docs/UI_DESIGN.md`
- `docs/ui_backlog.md`

**Example Usage:**
```text
New interactive pages must use the page module contract unless an approved exception is documented.
```

---

### Slide-Over Drawer

**Name:** Slide-Over Drawer
**Type:** Reusable Blade UI Component
**Location:**
- `resources/views/components/ui/slide-over.blade.php`
- `docs/architecture/ui/SlideOverDrawer.yaml`

**Purpose:**
Provide the canonical right-side slide-over shell for Blade and Alpine workflows.

**When to Use:**
Long create or configuration forms that should open in a right-side panel while preserving page context.

**When Not to Use:**
Short confirmation prompts, dropdown menus, small popovers, or global application state.

**Public Interface:**
- `x-ui.slide-over`
- `show`
- `close-action`
- `title-id`
- `max-width`

**Example Usage:**
```blade
<x-ui.slide-over show="drawerOpen" close-action="drawerOpen = false" title-id="example-drawer-title">
    <h3 id="example-drawer-title">Configure</h3>
</x-ui.slide-over>
```

---

### Date Field

**Name:** Date Field
**Type:** Reusable Blade UI Component
**Location:**
- `resources/views/components/ui/date-field.blade.php`
- `docs/architecture/ui/DateField.yaml`

**Purpose:**
Provide a native browser date input with a full-field click target that opens the calendar picker where supported.

**When to Use:**
Blade and Alpine forms that need a single native date input with normal form styling.

**When Not to Use:**
Custom range selectors, date-time inputs, or custom calendar widgets.

**Public Interface:**
- `x-ui.date-field`
- `id`
- `label`
- `model`
- standard Blade attribute passthrough

**Example Usage:**
```blade
<x-ui.date-field id="starts-at" label="Start date" model="form.start" />
```

---

### Search Field

**Name:** Search Field
**Type:** Frontend Component
**Location:**
- `resources/js/components/SearchField/search-field.js`

**Purpose:**
Provide a reusable Tailwind-styled search input enhancement for page-local modules.

**When to Use:**
Debounced search inputs that should emit page-local JavaScript events with clear, loading, disabled, and error states.

**When Not to Use:**
Domain-specific API calls, URL state, rendering, or app-wide frontend state.

**Public Interface:**
- `SearchField`
- `mountSearchFields()`
- `search-field:change`

**Example Usage:**
```blade
<div data-search-field data-search-field-name="search">
    <input name="search" />
</div>
```

---

### Select Field

**Name:** Select Field
**Type:** Frontend Component
**Location:**
- `resources/js/components/SelectField/select-field.js`

**Purpose:**
Provide a reusable Tailwind-styled native select enhancement for page-local modules.

**When to Use:**
Native select controls that should emit page-local JavaScript events with `name`, `value`, `label`, `scope`, and `id` metadata.

**When Not to Use:**
Searchable option pickers, custom menu behavior, domain-specific filtering, API calls, URL state, or app-wide frontend state.

**Public Interface:**
- `SelectField`
- `mountSelectFields()`
- `select-field:change`

**Example Usage:**
```blade
<div data-select-field data-select-field-name="source">
    <select name="source"></select>
</div>
```

---

### Toast Stack

**Name:** Toast Stack
**Type:** UI Feedback Component
**Location:**
- `resources/js/components/toast-stack.js`
- `resources/js/components/toast-stack.test.js`
- `resources/views/partials/toast-container.blade.php`

**Purpose:**
Provide non-blocking page feedback for success, warning, and error messages.

**When to Use:**
AJAX actions, community mutations, admin actions, and other UI flows that need transient feedback.

**When Not to Use:**
Blocking confirmations, form validation summaries, or persistent status panels.

**Public Interface:**
- `toast-stack.js`
- `toast-container.blade.php`

Toasts must render above drawers, slide-overs, modals, dropdowns, and fixed app chrome.

**Example Usage:**
```js
window.dispatchEvent(new CustomEvent('toast', {
    detail: { type: 'success', message: 'Saved.' },
}));
```

---

### Card Section Component

**Name:** Card Section Component
**Type:** Blade Component
**Location:**
- `app/View/Components/CardSection.php`
- `resources/views/components/card-section.blade.php`

**Purpose:**
Render reusable collapsible or grouped card-like page sections.

**When to Use:**
Existing views that need consistent section framing while they await alignment with the new UI standards.

**When Not to Use:**
New card-heavy dashboard layouts that conflict with `docs/UI_DESIGN.md`.

**Public Interface:**
- `<x-card-section>`

**Example Usage:**
```blade
<x-card-section title="Members">
    ...
</x-card-section>
```

---

### New League Modal

**Name:** New League Modal
**Type:** Blade / Alpine Component
**Location:**
- `resources/views/components/new-league-modal.blade.php`
- `resources/views/leagues.blade.php`
- `resources/views/communities/leagues/show.blade.php`

**Purpose:**
Provide a reusable modal for creating league records from league-oriented pages.

**When to Use:**
League creation flows that reuse the same form and server route.

**When Not to Use:**
Non-league creation flows or new multi-field create flows that should use a page-module pattern.

**Public Interface:**
- `<x-new-league-modal>`
- `organizations.leagues.store`

**Example Usage:**
```blade
<x-new-league-modal :organization="$organization" />
```

---

### Leagues Hub Layout

**Name:** Leagues Hub Layout
**Type:** UI Layout Pattern
**Location:**
- `app/View/Components/LeaguesHubLayout.php`
- `resources/views/components/leagues-hub-layout.blade.php`
- `resources/js/components/LeaguesHubLayout.js`
- `resources/js/leagues-hub.js`

**Purpose:**
Provide a reusable shell for league hub pages and progressive enhancement behavior, including viewport-constrained Draft Central tab panels.

**When to Use:**
League hub views that need shared page chrome, JavaScript behavior, or Draft Central tab content that must scroll internally without making the whole page scroll.

**When Not to Use:**
Community-only pages or generic stats pages.

**Public Interface:**
- `<x-leagues-hub-layout>`
- `resources/js/components/LeaguesHubLayout.js`

**Example Usage:**
```blade
<x-leagues-hub-layout>
    ...
</x-leagues-hub-layout>
```

---

### Range Slider

**Name:** Range Slider
**Type:** Frontend Component
**Location:**
- `resources/js/components/RangeSlider/range-slider.js`
- `resources/js/components/RangeSlider/range-slider.css`

**Purpose:**
Provide a reusable range slider interaction for filter-style UI.

**When to Use:**
Range-based inputs where the existing component behavior and visual treatment are appropriate.

**When Not to Use:**
Simple numeric inputs, hidden filters, or new UI that can use native controls under `docs/UI_DESIGN.md`.

**Public Interface:**
- Range slider JavaScript module
- Range slider CSS module

**Example Usage:**
```js
// Imported by page code that mounts range-filter controls.
```

---

### Livewire Stats Tables

**Name:** Livewire Stats Tables
**Type:** Legacy / Active UI Pattern
**Location:**
- `app/Livewire/PlayerStatsPage.php`
- `app/Livewire/PlayerStatsTable.php`
- `app/Livewire/PlayerRankingsTable.php`
- `resources/views/livewire/`

**Purpose:**
Render selected stats and ranking UI through Livewire components.

**When to Use:**
Maintaining existing Livewire surfaces.

**When Not to Use:**
New interactive pages unless a deliberate exception to `docs/UI_DESIGN.md` is approved.

**Public Interface:**
- Livewire components under `app/Livewire`
- Blade partials under `resources/views/livewire`

**Example Usage:**
```blade
<livewire:player-stats-table />
```

---

## Preferences & Personalization

### User Preferences

**Name:** User Preferences
**Type:** User Settings Pattern
**Location:**
- `app/Http/Controllers/UserPreferencesController.php`
- `database/migrations/2025_09_07_222339_create_user_preferences.php`
- `resources/views/nav/partials/_right-account-drawer-notifications.blade.php`

**Purpose:**
Persist user-level UI and notification preferences separately from core identity fields.

**When to Use:**
User-specific settings that should survive sessions and do not belong on `users`.

**When Not to Use:**
Organization settings, provider connection state, or authorization data.

**Public Interface:**
- `user.preferences.update`
- `user_preferences`

**Example Usage:**
```php
return redirect()->route('user.preferences.update');
```

---

## Public Content

### Static Markdown Content

**Name:** Static Markdown Content
**Type:** Public Content Pattern
**Location:**
- `resources/markdown/policy.md`
- `resources/markdown/terms.md`
- `resources/markdown/discord-join-welcome.md`
- `resources/markdown/discord-user-teams.md`
- `resources/views/policy.blade.php`
- `resources/views/terms.blade.php`

**Purpose:**
Keep static public or Discord-facing copy in repository-managed markdown files.

**When to Use:**
Terms, policy, Discord help, and similar repo-owned static content.

**When Not to Use:**
Authenticated app pages, provider-synced content, or future `/learn/{slug}` marketing pages until that route/content system exists.

**Public Interface:**
- Markdown files in `resources/markdown/`
- Blade views that render or include their content

**Example Usage:**
```text
resources/markdown/terms.md
```

---

### Future Marketing Pages

**Name:** Future Marketing Pages
**Type:** Reserved Public Page Pattern
**Location:**
- `docs/UI_DESIGN.md`
- Future `resources/content/marketing/`

**Purpose:**
Reserve a repo-managed markdown content model for public marketing pages under `/learn/{slug}`.

**When to Use:**
Future SEO or education pages that should be versioned with the app and not database-managed.

**When Not to Use:**
Current static policy/terms markdown, authenticated app content, or a CMS.

**Public Interface:**
- Future `GET /learn/{slug}`
- Future `resources/content/marketing/{slug}.md`

**Example Usage:**
```markdown
---
title: "Fantasy Hockey Draft Strategy"
slug: "fantasy-hockey-draft-strategy"
---
```

---

### Cap Contract Projections

**Name:** Cap Contract Projections
**Type:** Cap Planning Persistence Pattern
**Location:**
- `docs/architecture/integrations/CapContractProjections.yaml`
- `app/Models/CapContractProjection.php`
- `database/migrations/*_create_cap_contract_projections_table.php`

**Purpose:**
Store user-owned projected cap assumptions for rostered players whose real contracts have expired.

**Public Interface:**
- `CapContractProjection`
- `cap_contract_projections`
- `leagues.cap-projections.update`

---

### NHL Skater Defensive Chance Projections

**Name:** NHL Skater Defensive Chance Projections
**Type:** Versioned Skater Defensive Chance Projection Layer
**Location:**
- `app/Models/NhlSkaterDefensiveChanceProjection.php`
- `app/Models/NhlSkaterDefensiveChanceProjectionBucket.php`
- `app/Services/NhlSkaterDefensiveChanceProjectionBuilder.php`
- `database/migrations/2026_08_03_000008_create_nhl_skater_defensive_chance_projection_tables.php`
- `docs/architecture/stats/NhlSkaterDefensiveChanceProjections.yaml`

**Purpose:**
Project each skater's on-ice defensive chance volume and chance mix from historical defensive profiles scaled by versioned TOI projections.

**When to Use:**
Producing target-season skater defensive SATA, xGA, and xSOGA projections, explaining those projections through retained bucket rows plus an Other tail, or feeding later team defensive environment projections.

**When Not to Use:**
Inferring suppression talent versus opponent tendencies, replacing historical skater defensive chance profiles, or projecting full team/goalie outcomes before those abstractions are approved.

**Public Interface:**
- `nhl_skater_defensive_chance_projections`
- `nhl_skater_defensive_chance_projection_buckets`
- `NhlSkaterDefensiveChanceProjection`
- `NhlSkaterDefensiveChanceProjectionBucket`
- `NhlSkaterDefensiveChanceProjectionBuilder`

**Example Usage:**
```text
SELECT *
FROM nhl_skater_defensive_chance_projections
WHERE target_season_id = '20262027';
```

### NHL Projected Team Matchups

**Name:** NHL Projected Team Matchups
**Type:** Projected Team Matchup Simulator And Partner Prediction Assembly
**Location:**
- `app/Services/NhlProjectedTeamMatchupSimulator.php`
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `app/Http/Controllers/Api/NhlGamePredictionsController.php`
- `app/Services/NhlGamePredictionPayload.php`
- `app/Services/NhlGameLineupProjectionBuilder.php`
- `docs/architecture/stats/NhlProjectedTeamMatchups.yaml`
- `docs/architecture/imports/NhlPlayerAvailability.yaml` — Normalizes manual CBS/RotoWire injury imports and RotoWire starting-goalie observations for public, API, and prediction consumers, including matchup-grouped goalie presentation with browser-local game times.
- `docs/architecture/imports/NhlPublicGameLiveContext.yaml` — Enriches UTC-today public game cards with cached NHL state, live or final scores, and the same starting-goalie selection priority used by predictions.
- `resources/views/admin/nhl-shot-attempts/index.blade.php`

**Purpose:**
Simulate team-vs-team projected skater offense and assemble partner predictions. Missing preseason roster evidence triggers a bounded NHL gamecenter lookup through the existing official-lineup importer so complete official rosters are persisted and reused before prediction availability is decided.

Explicit game rosters can use the newest usable SAT model's
bucket SAT/60 regardless of its evaluation season. TOI uses that model, previous-season
average, independent linemate averages, then line estimates; missing model TOI does
not discard rates. Trained bucket probabilities convert
attempts to SOG and goals; API rows expose the applied model and rates. Rookie
NHLe, depth-player averages, and missing-model fallbacks remain available. See
`docs/architecture/stats/NhlProjectedTeamMatchups.yaml` for the governing rules.

Projected roster membership follows current canonical player team assignments;
saved statistical projection team fields do not assign current rosters. See
`docs/architecture/stats/NhlPredictionInputServices.yaml` for the governing rule.

The non-live game-detail Vue team component exposes independent Lineup and
Prediction tabs. Missing reports use the shared injury-filtered projected roster
preview without creating evidence. Per-player /60 and /GP previews do not depend
on full-game prediction eligibility; injuries are listed below each lineup.

Lineup SAT inputs are scoped to resolved NHL player identities. Model-wide historical fallback pools aggregate counts and once-per-entity exposure in SQL, returning only bucket totals to PHP while retaining latest-training-snapshot precedence. See `NhlPredictionInputServices.yaml` for the input and fallback rules.

**When to Use:**
 Comparing projected NHL teams by evaluating default-stack Engines in priority order and selecting at most the first internal qualifier, with independent offensive/defensive weights, same-run TOI, personal historical SOG/SAT and goals/SOG conversion then bucket-average fallback, and a single goalie adjustment. Defense-only buckets are excluded. Current-season observations are excluded. Historical evaluations use explicit pinned inputs. Responses are not filtered; top-level `pick_qualified` marks whether a stack Engine was selected using its internal confidence range and strictly exceeded score gap before display rounding. It is false, and `inputs.engine_id` is null, when no stack Engine qualifies even if a broader matchup payload is available. The partner-facing confidence score is the documented presentation blend of internal confidence and frozen discovery evidence. The simulator exposes roster provenance, projected totals, goalie reasons, and partner outcome probabilities; canonical rules live in NhlProjectedTeamMatchups.yaml and NhlPredictionInputServices.yaml.

**When Not to Use:**
Persisting team projection snapshots, claiming the temporary defensive blend measures causal defensive talent, or incorporating current-season updates before separately approved models exist.

**Public Interface:**
- `admin.nhl-shot-attempts.index`
- `api.nhl-game-predictions.show`
- `NhlProjectedTeamMatchupSimulator`
- `NhlGamePredictionPayload`
- `NhlGameLineupProjectionBuilder`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`

**Example Usage:**
```text
GET /admin/nhl-shot-attempts?tab=matchup&matchup_team_a=TOR&matchup_team_b=BOS
```

### NHL Goalie Season Projections

**Name:** NHL Goalie Season Projections
**Type:** Versioned Goalie Projection Storage Layer
**Location:**
- `app/Models/NhlGoalieProjectionChanceBucket.php`
- `app/Models/NhlGoalieSeasonProjection.php`
- `app/Services/NhlGoalieProjectionBuilder.php`
- `app/Jobs/BuildNhlGoalieProjectionsJob.php`
- `app/Jobs/BuildNhlGoalieProjectionForGoalieJob.php`
- `app/Console/Commands/BuildNhlGoalieProjectionsCommand.php`
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `database/migrations/2026_08_03_000009_create_nhl_goalie_projection_tables.php`
- `database/migrations/2026_08_04_000003_add_workload_context_to_nhl_goalie_season_projections.php`
- `database/migrations/2026_08_04_000004_add_strength_splits_to_nhl_goalie_projections.php`
- `docs/architecture/stats/NhlGoalieSeasonProjections.yaml`

**Purpose:**
Build and store versioned goalie season performance projections from goalie workload projections, EV top-roster team defensive chance buckets, prior-season team PK chance buckets, goalie workload share, and persisted goalie chance profile bucket skill.

**When to Use:**
Persisting combined and EV/PK split xGA, GA, GSAx, xSOGA, saves, broad actual-vs-expected goalie adjustments, and other goalie season performance projection outputs after goalie workload, skater TOI, shot-attempt fact, expected-goal prediction, and goalie SAT profile inputs are built.

Goalie projection builds depend on persisted G SAT profile rows for every workload goalie with projected games above zero and must not recompute goalie bucket skill from shot-attempt facts during projection builds. Active current goalies without enough source-season sample receive explicit neutral low/no-sample fallback G SAT profile rows.

These remain manual legacy tools. Season sync and the current prediction API
edge instead use the selected SAT model's stored goalie profiles under
`stats/NhlSatGoalieRatings.yaml`; they do not rebuild these season projections.

**When Not to Use:**
Replacing historical goalie chance profiles, storing starts-only goalie workload projections, evaluating offensive chance creation, or building projected faced chance buckets directly from historical goalie rows without projected team defensive environment context.

**Public Interface:**
- `nhl_goalie_season_projections`
- `nhl_goalie_projection_chance_buckets`
- `NhlGoalieSeasonProjection`
- `NhlGoalieProjectionChanceBucket`
- `NhlGoalieProjectionBuilder`
- `nhl:goalie-projections`
- `admin.nhl-shot-attempts.goalie-projections.build`

**Example Usage:**
```sql
SELECT goalie_player_id, projected_xga, projected_ga, projected_gsax
FROM nhl_goalie_season_projections
WHERE target_season_id = '20262027';
```

### SAT Model Goalie Ratings

**Name:** SAT Model Goalie Ratings
**Type:** Model-Owned Diagnostic Goalie Rating Snapshot
**Location:** `app/Services/NhlGoalieProjectionRefresh.php`,
`app/Jobs/RefreshNhlGoalieProjectionsJob.php`,
`app/Listeners/QueueNhlGoalieProjectionRefresh.php`,
`docs/architecture/stats/NhlSatGoalieRatings.yaml`.

The custom API edge uses each forecast's selected model and starter identities.
Stored retained Train goalie buckets become sixty-minute xGA, GA and GSAx
comparisons. Season sync prepares the production model's snapshot in shared cache;
experimental models and legacy goalie projections are not automatic substitutes.
Predicted outcomes and edge weights remain unchanged, while diagnostic values
reflect the selected SAT model. Missing personal evidence remains unavailable.

### NHL Goalie Workload Projections

**Name:** NHL Goalie Workload Projections
**Type:** Versioned Goalie Workload Projection Storage Layer
**Location:**
- `app/Models/NhlGoalieWorkloadProjection.php`
- `app/Services/NhlGoalieWorkloadProjectionBuilder.php`
- `app/Jobs/BuildNhlGoalieWorkloadProjectionsJob.php`
- `app/Jobs/BuildNhlGoalieWorkloadProjectionForGoalieJob.php`
- `app/Console/Commands/BuildNhlGoalieWorkloadProjectionsCommand.php`
- `app/Http/Controllers/Admin/NhlShotAttemptController.php`
- `resources/views/admin/nhl-shot-attempts/index.blade.php`
- `database/migrations/2026_08_04_000002_create_nhl_goalie_workload_projections_table.php`
- `docs/architecture/stats/NhlGoalieWorkloadProjections.yaml`

**Purpose:**
Store versioned goalie workload projections for starts, games played, relief appearances, TOI, and role.

**When to Use:**
 Persisting goalie starts, games played, relief appearances, and TOI workload projections; reconciling team-level goalie starts to the current 84-game NHL season; explaining goalie workload role through usage, team-relative contract share, recent workload ceilings, goalie-specific age/durability curves, career stage, and current team context; reviewing workload projections in the admin projections tab; or defaulting matchup goalie selectors.

**When Not to Use:**
Storing full goalie performance/stat projections such as projected saves, GA, xGA, GSAx, or wins.

**Public Interface:**
- `nhl_goalie_workload_projections`
- `NhlGoalieWorkloadProjection`
- `NhlGoalieWorkloadProjectionBuilder`
- `nhl:goalie-workload-projections`
- `admin.nhl-shot-attempts.goalie-workload-projections.build`
- `admin.nhl-shot-attempts.index?tab=projections`

**Example Usage:**
```sql
SELECT goalie_player_id, target_team_abbrev, projected_starts, projected_games, target_role_bucket
FROM nhl_goalie_workload_projections
WHERE target_season_id = '20262027';
```

## Testing

### Frontend Component Tests

**Name:** Frontend Component Tests
**Type:** JavaScript Test Pattern
**Location:**
- `resources/js/pages/**/*.vue`
- `resources/js/components/toast-stack.test.js`
- `resources/js/components/__tests__/community-members-store.test.js`
- `resources/js/admin/admin-hub.test.js`

**Purpose:**
Test reusable frontend modules independently from Blade rendering.

**When to Use:**
New Vue/Inertia page components with reusable state or exposed DOM/payload contracts, new reusable JavaScript modules, or changes to existing page-state helpers.

**When Not to Use:**
Backend domain behavior or browser-level end-to-end assertions.

**Public Interface:**
- Existing JavaScript test files
- Project npm test script, when configured

**Example Usage:**
```js
expect(store.members.length).toBe(1);
```

---

### Laravel Feature and Unit Tests

**Name:** Laravel Feature and Unit Tests
**Type:** Backend Test Pattern
**Location:**
- `tests/`
- `tests/Pest.php`
- `docs/CONVENTIONS.md`

**Purpose:**
Validate backend behavior, routes, models, services, policies, and domain workflows.

**When to Use:**
All new backend behavior and bug fixes.

**When Not to Use:**
New PHPUnit-style test classes; new tests must use Pest per `docs/CONVENTIONS.md`.

**Public Interface:**
- Pest `it()`
- Pest `expect()`
- Laravel test helpers

**Example Usage:**
```php
it('returns stats payload rows', function () {
    $this->getJson(route('api.stats'))->assertOk();
});
```

---

## Public Evidence Sources

Reusable cross-sport publisher identity, per-team active scope, and time-varying metrics without implicit trust. The admin lineup-source API manages X identities and their many-to-many NHL team coverage without deleting evidence history. Multiple posts from one account remain one corroborating source. Authority: `docs/architecture/integrations/PublicEvidenceSources.yaml`.

## NHL Anticipated Lineups

Prediction roster identity is always `nhl_player_id`, including the legacy
simulator path and dressed rosters. Legacy `player_id` fields remain compatible
but have path-dependent semantics and must not be used as partner NHL identity.
Authority: `NhlProjectedTeamMatchups.yaml` and `DIQ-API-Usage-Doc.md`.

Partners can read one game's teams, lineup status, players and starting goalies
through `GET /api/nhl/lineups/{nhlGameId}` with `nhl-stats:read`, without scanning
other games' lineups or requesting providers. The date-list endpoint is unchanged.
Contract: `docs/integrations/DIQ-API-Usage-Doc.md`.

NHL starter identity is locked independently per side on `nhl_games` after the
first unique explicit live boxscore starter is observed. Shared selection and
starter APIs prefer these durable, atomic first-write snapshots over all later
choices; relief statistics continue updating. See `NhlPlayerAvailability.yaml`.

Selected starters without personal goalie projections do not block partner game
predictions. The existing simulator supplies a transient, labelled league-average
EV/PK baseline while retaining starter identity; no synthetic projection records
are saved. Authority: `docs/architecture/stats/NhlProjectedTeamMatchups.yaml`.

Authorized partner text/image submissions use `POST /api/nhl-lineups` with the
separate `nhl-lineups:write` scope. UI and API manual submissions share validation
and temporary authority: latest accepted record wins, retaining user or API-client
attribution. Key setup and examples belong in `DIQ-API-Usage-Doc.md`.

`Games/GoaliePicker.vue` provides super-admin-only, immediate AJAX starter
selection from all team-associated goalies, including prospects. Append-only
manual observations compete with provider reports by server observation time
and id in the shared starter selector for that game; NHL starter locks remain first;
live NHL presentation is unchanged. Authority: `NhlPlayerAvailability.yaml`.

Relative X dates are anchored to publication in America/Toronto, including reads
of already-stored observations. Wrong-date evidence cannot suppress discovery or
provide lineup-derived goalies. Manual G1 supplies game-specific expected starter
evidence; prediction `teams.*.dressed_roster` includes listed G1/G2 separately from
the skater-only `roster`. See the lineup, availability, and matchup architecture.

The text parser accepts varied roster separators and preserves slash alternatives
as one unresolved slot, without selecting either player. Existing same-group peer
eligibility still governs reporting and predictions. See `NhlAnticipatedLineups.yaml`.

Preseason exception: unresolved skaters on any line/pair can use resolved
same-group peers' average projections; at least one peer must be resolved.
The prior F4/D3-only restriction still applies to regular-season and playoff games.
The shared resolver applies this season-aware rule to imports, reporting, queue
skip checks and predictions; names and null NHL ids remain explicit.
Authority: `docs/architecture/imports/NhlAnticipatedLineups.yaml`.

Targeted `/games` refreshes open `LineupRefreshModal.vue`, an incrementally updated
post-review accordion. ImportRun metadata retains activity and accepted/rejected
post evidence for the existing super-admin-only status endpoint. Closing the modal
does not cancel work. See `NhlAnticipatedLineups.yaml` and `ImportBroadcastStream.yaml`.

Super admins can refresh a Not Reported game/team from `/games` with a green icon.
The existing team job runs on `lineups` with a one-record ImportRun; authenticated
status polling updates the card without navigation. Duplicate pending targeted
attempts are reused. See `NhlAnticipatedLineups.yaml` for the endpoint contract.

Automated preseason X discovery requires game context: “tonight” or a matching
date and opponent in the full caption or extracted text, before or after the
roster. Game-specific morning-skate reports qualify. Manual submissions and
official NHL rosters are exempt. Authority:
`docs/architecture/imports/NhlAnticipatedLineups.yaml`.

Starting-goalie public/API reads and prediction selection share
`NhlStartingGoalieSelector` evidence ranking. Conflicting RotoWire assignments of
one goalie to multiple same-day games are withheld without deleting observations;
game-specific expected G1 reports outrank RotoWire expectations. Split-squad games
without eligible starter evidence do not fall back to team-level workload guesses.
Authority: `docs/architecture/imports/NhlPlayerAvailability.yaml`.

X photo attachments can provide text through `NhlLineupImageOcr` and the bounded
Node `scripts/lineup-ocr.mjs` runner using npm-installed Tesseract.js and English language data. Extraction is cached and feeds the existing
parser/resolver; original captions, image URLs, confidence and extracted text
remain auditable. See `docs/integrations/LINEUP_OCR.md` for runtime details
and `docs/architecture/imports/NhlAnticipatedLineups.yaml` for authority.

Live `/games` presentation is separate from anticipated lineups: NHL boxscore JSON supplies all displayed game data and participating goalies, with database goalie avatars as the only enrichment. Missing provider data must not fall back to projected goalies or stored scores. See `docs/architecture/imports/NhlPublicGameLiveContext.yaml`.

Super admins can paste lineup text or a clipboard image, or upload a JPEG/PNG, through either team lineup badge on `/games`. The Vue modal posts to `POST /games/{nhlGameId}/lineup`, reusing OCR when an image is supplied, text parsing, verified identity checks, and observation/current-lineup persistence without X requests. Evidence is attributed to a per-user manual source; invalid submissions are rejected without replacing existing evidence. Valid submissions replace reported lineups with an attributed manual override, retained over subsequent automated evidence and used for prediction rosters without X searches. Cards update via AJAX.
Newly accepted manual observations from either the game page or partner API queue
the existing prediction refresh on `lineups` after commit. Submission performs no
prediction calculation and adds no outbound partner delivery. Saved prediction
reads and immutable revisions retain their existing behavior.

The parent import dispatches only today's game/team jobs (America/Toronto) without inspecting lineup coverage. Admin and targeted refresh X timeline requests retrieve only today's posts; previously saved observations keep their existing eligibility. Each job evaluates its timing window and coverage before provider calls. X timeline scanning is capped at six five-post pages per account per discovery attempt, continuing round-robin through other sources until complete coverage or exhaustion. Retries restart attempt-local pagination.

NHL gamecenter boxscore rosters are checked only for game/teams without complete current lineup coverage; anticipated-lineup jobs use a dedicated one-worker `lineups` queue, and only paid X requests share the overlap lock so NHL checks may proceed concurrently. Only date-eligible current lineups passing NhlLineupPlayerResolver identity-and-slot verification suppress further discovery; unknown core players, duplicate identities, and incompatible positions remain unreported and eligible for correction, while unresolved F4/D3 players retain their explicit unresolved status and same-group peer fallback, while a complete official roster remains authoritative when no current lineup exists. Queue-level timeouts and exhausted attempts record terminal failures against the parent import so progress cannot remain working indefinitely. Otherwise, X discovery uses only stored team-scoped source timelines and never generic keyword search. It reads five posts per source in round-robin order and follows pagination until it finds a verified full single-post roster or exhausts the day-before-game boundary. All twelve forwards followed by six defensemen must appear in one roster-shaped block in the same post before player resolution begins. Partial posts remain audit-only; current truth never combines different observations for its forward and defense groups. Historical combined-post lineups cannot be reported or suppress discovery. Lineup extraction and persistence both use `NhlLineupPlayerResolver`; independent name matching is prohibited. The resolver uses canonical normalization, team context, unambiguous acronyms and surname prefixes, and recent team sweater evidence, and reprocessing may enrich unresolved identity fields without changing reported evidence. Same-team surname collisions use reported first initials and do not fall back across conflicting initials. Live terminal and Admin output contains only team, source handle, and five-post range; detailed decisions remain in local troubleshooting Markdown. Each local import removes prior generated lineup-audit Markdown while preserving its README and directories, then writes a new timestamped manifest, fresh team search files, complete timeline results, and per-post decisions. Official starter flags and ordered public G1 reports contribute starting-goalie evidence. Public `/games` pages show every scheduled matchup with independent team evidence statuses and current lineup detail while providing the route foundation for broader game information. Stored scores appear only after both participating teams have boxscore rows and the boxscore import stage is completed. Predictions may use an official or single-post reported lineup with all core skaters resolved; unresolved F4/D3 players may use the average of resolved peers in their exact group. Every resolved skater receives the same NHL, NHLe, or replacement-level game projection ladder regardless of lineup authority. Otherwise existing roster projection remains authoritative. Authority: `docs/architecture/imports/NhlAnticipatedLineups.yaml`.

## NHL Custom Game Prediction Evidence

**Name:** NHL Custom Game Prediction Evidence
**Type:** Default Pregame Game Calculator And Immutable Prediction Evidence

`NhlCustomGameForecast` supplies the shared `custom_ev_pp_pk_v6` calculator to API,
manual admin runs, engine/stack previews, evaluation, simulator and command
callers. Every requested scheduled state is admitted. The 100% completion target
uses matching retained Train fallbacks, preserving measured zeros and observed
coverage diagnostics; the old 90% observed gate is removed. No legacy stack
weights, dilution or qualification filter changes new outcomes. Default model
selection prefers eligible SAT_V2. Frozen coefficient provenance remains
explicit. PK contributes short-handed goals using neutral goalie scoring. Internal confidence uses the restored
existing input-quality helper with real same-model skater and goalie evidence;
it remains distinct from win probability and completed-input coverage.
EV finishing uses the adopted Train bucket reliability rule, with frozen
player/team/league bucket rates and checkpointed all-skater team Train counts.
Committed strength-specific offensive profiles now supply the existing league
conversion components, with source validation and raw fallback under the
canonical prediction architecture.
Prepared-date inputs are cached with source/configuration fingerprints and a
preparation lock. Existing response-cache/history paths archive private inputs
and immutable revisions. Standalone replay can still save separate custom runs.
No target results are used as requested-date forecast inputs.
Unchanged context history is reused across lineup changes; only missing selected
participants need added context. Completed per-game preparation is retained for
the existing cache lifetime across roster variants with matching historical
source identity. Target-only changes recalculate target inputs; only newly added
players receive historical reads, preserving existing player snapshots and fitted,
team and league state. Historical defensive references are reused or recovered in
bounded prior-team pages. Genuine historical corrections still invalidate history;
this does not remove initial historical preparation or change scoring equations.
Active manual/API predictions exclude lineup and
starter writes through shared game-row admission, under `NhlGamePredictionHistory.yaml`.
Matching response-cache entries remain fresh for one minute and may be served
stale with a queued refresh for up to three hours. Changed evidence and forced
refresh retain their existing invalidation behavior.
The adopted L5 team-win% gap scales EV bucket volume at weight 0.50 in every
quarter. It reads saved team metrics, leaves PP and minutes unchanged, and is
neutral for both teams when either sample is unavailable. Revision evidence
records the rates, samples and multipliers; older algorithm revisions remain.

The custom game predictor persists its own versioned runs, per-game winner
probabilities, confidence, recommendations, and final outcomes. Each prediction
keeps separate home and away team components and snapshots every selected player
from both lineups. Each player input links to the opposing team's prediction row.
Player inputs distinguish the player's own Train/L5/L10/L20/LSeason history,
history against the opponent, and the opposing lineup players' own histories.
Opponent-team aggregates remain distinct from player sums.

**Public interface:**
- `NhlCustomGameForecast::predict()`
- `NhlCustomGamePredictionEngine::predict()`
- `NhlCustomGamePredictionReplay::run()`
- `NhlCustomGamePredictionInputs::forecasts()`
- `NhlPregameContextBuilder::predictionTeamEvidence()`
- `php artisan nhl:custom-predict --model=1 --compare-schedule`
- `php artisan nhl:custom-predict --model=2 --date=2026-11-05 --json`
- `nhl_custom_game_prediction_runs`
- `nhl_custom_game_predictions`
- `nhl_custom_game_prediction_teams`
- `nhl_custom_game_prediction_player_inputs`
- `NhlPregameContextBuilder`

**Authority:** `docs/architecture/stats/NhlCustomGamePrediction.yaml`

**End of ARCHITECTURE_INVENTORY**


## NHL Public Stats Cache Refresh

`NhlSeasonStatsSynced` is emitted after committed aggregation from every season
sync entrypoint. Its queued listener prepares bounded public season/view cache
refreshes on the dedicated leaderboard queue, including following-season comparisons where needed.
Automatic preparation admits newly completed, summarized games once using retained
shared-cache receipts; repeated rollups and individual SAT/player-history changes
do not launch additional dashboard work. Explicit administrative and command refreshes
remain available. Successful publication replaces a complete value
and retains it until the next source refresh. Guest-visible season reports are
included; private and custom-range payloads retain their separate pipeline.

Public season dashboards, retained highlights and guest-visible table bundles now
prepare together. Cold public visits build and retain missing snapshots immediately; admin
season sync tracks preparation, including independent Player Trends publication. `nhl:stats-cache --all` queues deployment
preparation for stored seasons.

**Authority:** `docs/architecture/stats/NhlStatsCacheRefresh.yaml`.

## NHL Statistics Leaders Dashboard

The public /stats landing presents real season leaders, team goal rates and
completed-night comparisons in the approved dark design. Stats/LeaderList.vue
provides local metric tabs and sortable factual rows. Stats/Table.vue preserves
the existing Skaters/Goalies renderer; Teams has a sortable results table.
The shell loads first, with independent rescued deferred groups for leader facts
and player tables, local navigation skeletons and retry states. GSAx chooses a
model actually scoring the displayed season and exposes missing-data reasons.
Mobile uses Stats/LeaderCardRow.vue for three-visible-card horizontal rows headed
All Skaters, All Goalies, All Teams and All Prospects, retaining tabs without a
hero. Its prepared cache includes matched team GAx/GSAx and non-NHL Prospects
report leaders; desktop panels retain their existing presentation.
Authority: `docs/architecture/stats/NhlStatsDashboard.yaml`.

## NHL Prediction Season SAT Scoring

Committed Shots fact imports emit SatImported. Matching prediction-season SAT
models independently queue per-game ratings using existing trained SAT and SOG
buckets on projections. Ratings remain model-specific and repeatable without
retraining or replacing Train/Test workflows. Public stats read current ratings
with legacy backfill compatibility. Authority:
`docs/architecture/imports/NhlPredictionSeasonSatScoring.yaml`.

- Teams stats: `Stats/Teams.vue` renders the compact team dashboard from retained per-game facts in `NhlStatsDashboardPayload`; Boxscore processing supplements its player imports with actual team PP goals/opportunities from right-rail data, while Teams cache preparation automatically fills only missing completed-game totals through the same parser; Refs and Staff remains scoped to officials/coaches context. See `architecture/stats/NhlStatsDashboard.yaml`, `architecture/stats/StatsPageRenderer.yaml` and `architecture/imports/NhlGameDataImportServices.yaml`.

- IPP uses EV-only on-ice participation in ordinary stats reports. Strength-summary aggregation de-duplicates linked player/goal events for both participation and GF; rates derive before slicing. Inconsistent legacy counts remain unavailable. See `architecture/stats/NhlStrengthOnIceStats.yaml` and `architecture/stats/StatsPayloadPipeline.yaml`.

- Game Imports targeted on-ice rebuilds: the discovery Process menu queues `RebuildNhlOnIceStatsJob` on games-processing with the existing control fence and shared game lock. Failed scoped runs can resume unfinished games in a fresh batch without clearing successful checkpoints. `NhlGameImportRebuilder` replaces only the derived on-ice graph in canonical order and queues separately tracked season/cache preparation after successful game completion. See `architecture/imports/NhlGameImportRebuilder.yaml`, `architecture/imports/NhlGameImportRunControl.yaml` and `architecture/admin/AdminNhlGameImports.yaml`.

- Advanced stats reports add cached GSAx and individual G−xG using the existing scored SAT expectation rules, plus stored HDSAT for skaters. Saved default report columns migrate without reseeding; tab navigation uses visible loading feedback even while preserving existing content. See `architecture/stats/StatsPayloadPipeline.yaml` and `architecture/stats/StatsPageRenderer.yaml`.


### NHL Public Game Page

**Purpose:** Lightweight first-paint previews/live overviews/recaps, followed by independent deferred sections with cached detail, saved public prediction outputs and preserved lineup controls.
Matchup is the default preview tab with adjacent team values, season/L5 records, L5 scoring rates with changes versus the season norm at 10+ GP or last season otherwise, a revision-pinned summary of saved scoring drivers, season scoring, opportunities for/allowed and the last ten cross-season head-to-head meetings. Deferred Factors separates team summaries from compact L10 player rates/deltas, includes points leaders alongside goal contributors, and preserves revision pinning and descriptive insights. New prediction revisions freeze the shared player comparisons and selected insights; the saved API path exposes the same curated player_pregame snapshot with revision/cutoff/Train provenance. Legacy reads use archived history without substituting current context. Previews no longer periodically reload the page. The same prior-date Matchup reader decorates prediction API responses; compact player PP comparisons use goals/GP from existing strength history. Expected team rates reuse the statistics reader in background preparation; public reads do not recalculate forecasts.
Background feed recovery remains silent across the scoreboard, games list and detail, following the canonical UI design rule.
**Location:** `app/Services/NhlPublicGamePage.php`, `app/Jobs/RefreshNhlPublicGamePageJob.php`, `resources/js/pages/Games/Show.vue`.
**Public interface:** `GET /games/{nhlGameId}`, `NhlPublicGamePage::payload()`, `NhlPublicGamePage::forget()`.
**Authority:** `docs/architecture/ui/NhlPublicGamePage.yaml`.
**Example:** `$pages->payload($gameId)` reads or prepares one public game without calculating predictions.


### NHL Shared Live Game Feed

**Purpose:** One bounded shared producer per live game, with public Reverb updates and snapshot-based recovery independent of viewer count.
**Location:** `app/Services/NhlLiveGameFeed.php`, `app/Jobs/PollNhlLiveGameJob.php`, `resources/js/layouts/live-game-feed.js`.
**Public interface:** `GET /games/live`, `NhlLiveGameUpdated`, `NhlLiveGameFeed::dispatchDue()`.
**Authority:** `docs/architecture/imports/NhlLiveGameFeed.yaml`.
**Example:** One producer fetches each live game; all browser surfaces receive its updates through the layout's Echo connection.

- Live PBP reconciliation: `docs/architecture/imports/NhlLivePbpReconciliation.yaml` defines event revisions, withdrawals, durable game checkpoints and isolated live shot scoring.


### Incremental model pregame updates

Analysis > Update Pregame and model auto-sync share
`NhlPregameContextOrchestrator::queueModelUpdate()`. They select the model's Test
season, or its own prediction season when Test is unset, and queue missing or
unfinished completed-game context plus today's unfinished games (Toronto date). Existing Train snapshots are not update
work. Build Pregame retains its separate full-build scope. Updates retain the
existing projections queue, two stages, model-scoped upserts and run controls.
A completed empty selection reports Pregame is up to date.
Finished games use actual participants; upcoming/live context uses anticipated
lineups. Updates replace earlier anticipated context after completion, while all
statistical windows remain strictly before the target game.
Authority: `docs/architecture/stats/NhlPregameContextEvidence.yaml`.


### Prediction-triggered pregame readiness

`NhlCustomGameForecast` checks saved same-model context for both teams, selected
players and starters. Missing evidence queues the existing pregame orchestrator;
`PrepareNhlGamePredictionJob` checkpoints date inputs on projections. API clients
receive HTTP 202 preparing, and prediction continuation automatically publishes
an immutable revision when ready. No new table or scoring equation is introduced.
Tomorrow-and-later requests skip target-context work and reuse the latest committed
same-model context available now, retaining source cutoffs and personal bucket alignment.
Upcoming lineups/opponents and schedule classifications remain target-specific.
Operational revisions store completed-game context lag in `days_away` and a separately calculated
`public_confidence_score` using probability, internal confidence and the forecast
lag; no artificial score cap applies. Internal confidence remains unchanged.
Matchup form also includes pooled Last 5 and Last 10 PP/PK percentages, continuing
into the previous season for short samples. Existing season special-team rates
and current-season record windows remain unchanged; new revisions retain the fields.
New completed predictions also freeze numeric season/L5 xGF/xGA for both teams
in their saved Matchup payload. Source-bound background preparation must finish
before revision publication; later API reads retain the saved values independently
of public-page cache invalidation. Entirely unrated required windows report an error.
Operational player game counts, exposure and overall shot/goal totals come from
saved strength-window context. Additional bucket/defensive and unavailable team
special-teams references still use bounded historical preparation; this change
does not remove that historical pass.
Authority: `docs/architecture/stats/NhlCustomGamePrediction.yaml` and
`docs/architecture/stats/NhlGamePredictionResponseCache.yaml`.


### Pregame freshness and completed-game polling

Routine boxscore scheduling excludes FINAL and OFF. Goalie refreshes persist
changed shutout/decision values only. `NhlCustomGameForecast::resultEvidence()`
provides shared statistical-content fingerprints for context, prepared inputs and
public response caching; polling timestamps alone do not invalidate them. Small,
expiring per-game summary digests reuse the existing cache. Actual corrections
and completed derived-fact publication continue to invalidate affected evidence.
Authority: `docs/architecture/stats/NhlCustomGamePrediction.yaml` and
`docs/architecture/imports/NhlGameDataImportServices.yaml`.


### Public confidence presentation

Admin Game Predictions shows Internal Conf, Public Conf and the stored Days Away
horizon, replacing the former Qualified display. Partner serialization maps game
and market confidence_score to the saved public rating and omits internal game/team
confidence breakdowns. Stored engine/admin evidence remains unchanged.
Authority: `docs/architecture/stats/NhlGamePredictionHistory.yaml` and
`docs/architecture/stats/NhlGamePredictionResponseCache.yaml`.


### Admin prediction elapsed time

Game Predictions displays Engine Time for each selected-run game, measured from
run admission through terminal work completion. Queue, pregame preparation and
retry waits are included. The admin response derives seconds from existing run
and work timestamps; the Vue table formats seconds/minutes and reuses its polling.
First worker starts survive retries. Missing timing remains unavailable.
Authority: `docs/architecture/stats/NhlGamePredictionHistory.yaml`.

Partner prediction reads for every date return the latest successful stored
revision immediately with its original calculation timestamp and revision ID,
without rebuilding context, Matchup or forecasts. Explicit requested markets
are priced on a response copy from the saved scoring estimates through
`NhlGamePredictionPayload::withRequestedMarkets`; existing moneyline rows and
stored revisions remain unchanged. No selector retains the published market list.
Only today/future
requests without saved success enter preparation; past dates without success
return unavailable. Independent prediction runs remain separate. Authority:
`docs/architecture/stats/NhlGamePredictionResponseCache.yaml` and
`docs/architecture/stats/NhlGamePredictionHistory.yaml`.

Prediction preparation retains its existing model/date/variant key and equations,
but stores bounded checksummed cache parts with a commit-last progress manifest.
Matching legacy state converts without replaying completed history. Only the
current target's saved context is loaded at target time. Stage/cursor/size/peak
memory diagnostics remain internal. No migration or queue recovery change.
Authority: `docs/architecture/stats/NhlCustomGamePrediction.yaml`.

Partner live statistics: authenticated `GET /api/nhl-game-live?nhl_game_id=...`
curates the existing shared game snapshot into team SOG/SAT/hits/blocks/PIM/xG
and participating-goalie SV/SA/SV%/GSAx, with independent observation/advanced
processing timestamps and availability. No request-triggered provider fetch,
scoring or prediction work. Authority: `imports/NhlLiveGameFeed.yaml`; partner
contract: `docs/integrations/DIQ-API-Usage-Doc.md`.


### Prepared NHL schedule displays

Public Tools Schedule reads durable `nhl_schedule_snapshots` rows rather than
aggregating source games during navigation. A registered **Prepare NHL Schedule**
admin process publishes weeks and off-night window totals atomically,
including inclusive Sunday and calendar-month cutoffs. All five Off Nights columns
sort locally, defaulting to Season descending, with regular-weight compact rows.
Preparation retains ordinary import progress and opt-in daily-default scheduling. A green recycle
toggle enables refresh; its gear supports an Eastern start time at every frequency and the card
shows the next scheduled run. Source schedule
refreshes, final-game updates and season rollups queue worker refreshes. Warm
navigation requests schedule props only; loaded weeks have a short mounted-only
browser cache. Missing known views queue preparation and retain previous totals.
Authority: `docs/architecture/ui/NhlScheduleSnapshots.yaml`.

### Game Predictions automation

The existing Scheduled Process Manager now owns optional current-day prediction
automation. A top-right gear in Game Predictions opens a Vue slide-over with a
master toggle and mutually exclusive time/event trigger. Defaults are disabled,
daily at 06:00 Eastern. Existing scheduled-process settings store configuration;
no new table is required. Committed pregame-day notifications can admit the same
default-engine run jobs as manual requests. Repeated model/build/date notices
coalesce before queueing. Requests covered by existing queued/running game items
finish without another run or retry; uncovered busy work retains one guarded
listener. Readiness checks run outside the brief scheduling row-lock transaction.
Canonical policy: `architecture/application/ScheduledProcessManager.yaml`;
revision ownership: `architecture/stats/NhlGamePredictionHistory.yaml`.

### Commissioner constitution download

`ConstitutionTemplateController` serves the fixed repo-owned editable Word template
at `GET /tools/commish/constitution-template`. Shared Tools metadata groups it under
Commish; Vue and legacy desktop/mobile navigation provide native download anchors.
It requires no league/community/Discord connection and initiates no background work.
The readable source and review notes live in `docs/commissioner/`; canonical rules
are in `content/StaticMarkdownContent.yaml` and `ui/InertiaAppShell.yaml`.

### Mobile Tools navigation

`resources/js/layouts/AppLayout.vue` retains the shared accessible dialog while
presenting mobile Tools as a half-height bottom sheet. Its Schedule and Lines
links use local Inertia visit feedback, duplicate protection, retry and cancellation.
Desktop Tools remains a dropdown. Visual authority lives in `UI_DESIGN.md`;
behavior belongs to `architecture/ui/InertiaAppShell.yaml`.

### Injury-safe prediction participants

`NhlLineupAvailability` extends the existing player-availability domain with one
shared game-date eligibility boundary for submissions, current lineup reads,
projected/prior roster fallback, starter selection and saved forecast safety.
Meaningful injury reconciliation queues existing affected-forecast refreshes;
heartbeat changes do not. Prepared/response/public caches include eligibility.
New predictions archive their exact selected lineup and starter, and API/public
Lineups and Factors use that revision's calculated participants. Current partner
lineup reads replace injury-incompatible accepted rosters through the same
team-scoped healthy participant resolver, labelling the fallback as projected
without modifying submitted evidence. New injured submissions still fail validation.
Canonical policy:
`architecture/imports/NhlPlayerAvailability.yaml`, `architecture/stats/NhlCustomGamePrediction.yaml`
and `architecture/stats/NhlGamePredictionResponseCache.yaml`. Partner contract:
`integrations/DIQ-API-Usage-Doc.md`. No migration is required.


### SAT Model Season Game Evaluations

**Purpose:** Durable model-owned Test-season baselines and matched-run comparisons
through the current custom calculator, separate from operational/API revisions.
The Predict menu checks prerequisites; a fresh Vue page provides run history,
win% and goal errors, saved per-game outcomes and on-demand team/player/goalie
details. Bounded projections jobs reuse existing custom tables and typed cache
checkpoints, preserve committed outputs on retry and prevent mixed-version runs.
Legacy evaluation history remains accessible.
**Location:** `app/Services/NhlSeasonGameEvaluation.php`,
`app/Jobs/RunNhlSeasonGameEvaluationJob.php`,
`app/Http/Controllers/Admin/NhlSeasonGameEvaluationController.php`,
`resources/js/pages/Admin/Evaluations/SeasonGames.vue`.
**Authority:** `docs/architecture/stats/NhlSeasonGameEvaluations.yaml`.

Operational prediction activity uses the existing run/game history tables for all
triggers, independent game-owned preparation, fenced worker recovery, and private
admin Reverb invalidations. Canonical rules: `stats/NhlGamePredictionHistory.yaml`
and `stats/NhlCustomGamePrediction.yaml`.


The shared game calculator now includes a separate PK scoring lane using existing
PK exposure/history and matching-strength conversion. Player/team/game totals,
API summaries and new saved season comparisons include PK; goalie scoring stays
neutral and PP reconciliation remains separate. Existing PK prediction/actual
columns and versioned preparation state are reused. Authority:
`docs/architecture/stats/NhlCustomGamePrediction.yaml` and
`docs/architecture/stats/NhlSeasonGameEvaluations.yaml`.


Profile loaders now submit at most 15 entities per child job. Construction and
strength validation use numeric player predicates with existing fact indexes.
A failed-build retry can retain complete season snapshots after evaluation,
source freshness and scope checks; combined Train profiles rebuild under a fresh
build identity. Canonical authority: `docs/architecture/stats/NhlModelRuns.yaml`.


Profile reservations now have bounded once-per-minute recovery through the
existing profile builder and scheduler. Stale five-minute deliveries wait an
additional two-minute lock grace and thirty-second margin, then retain queue identity/attempts while a
model-metadata generation fence prevents an abandoned worker from committing.
Shared long-job reservation settings remain unchanged. Authority:
`docs/architecture/stats/NhlModelRuns.yaml`.

Pregame source diagnosis and repair remains part of the existing pilot workstream
coordinator (`stats/NhlPregameWorkstreamGoals.yaml`) and SAT workspace
(`admin/NhlSatWorkspace.yaml`). The maintenance audit stores source evidence,
the drawer groups causes and scopes repairs, and source verification remains
separate from Full import and context completion. Canonical strength semantics
are defined in `imports/NhlGameDataImportServices.yaml`.

## Pregame dependency evidence

The Pregame tab's shared Game Repairs list retains confirmed automatic repair
requests, legacy Full imports and independent Tier 1/2 verification on the existing import ledger.
The Repair action checks prerequisites and selects native source-specific or
derived-only maintenance, then verifies a fresh cycle without changing monitor controls.
It remains available while other findings are inspected. Authority:
`docs/architecture/imports/NhlTierTwoFactHealth.yaml`; no new statistical table.

`docs/architecture/stats/NhlPregameDependencies.yaml` owns compact historical
source-game lineage, dependency-based confirmation and upstream priority feedback.
Tier One/Two retain checking and repair ownership; pilot hygiene reuses existing
area tasks after verified upstream evidence. Statistical values and prediction
formulas remain in their existing owners.


Pregame repair observability: source-check completion remains distinct from saved
context/comparison completion. Completed repair history is collapsed; recovery
checkpoints remain visible between executions. Shared health observations are
cached per game with targeted dependency invalidation and bounded reconciliation.
Canonical contracts: `admin/NhlSatWorkspace.yaml`,
`stats/NhlPregameHygiene.yaml`, `stats/NhlPregameWorkstreamGoals.yaml`,
`stats/NhlPregameDependencies.yaml` and `imports/NhlTierTwoFactHealth.yaml`.


Tier One boxscore verification includes source-backed goalie offensive SOG and
canonical goals awarded without a shot. Exceptions require a settled same-game
accepted PBP manifest and exact matching active events; official boxscore rows
remain unchanged. Authority: `imports/NhlTierOneSourceHealth.yaml`.


SAT HQ open Game Repairs counts source/fact work only; passing repairs enter
collapsed history immediately. Pending pregame progress stays beside its Tier 3
blocker, with exact game/run scope and read-only navigation from repair history.
Source success does not clear calculated-value blockers.

### Leagues current Matchup read

Canonical authority: `architecture/integrations/FantraxLeagueSync.yaml` and
`architecture/ui/LeaguesHubLayout.yaml`. The Vue Matchup tab follows Overview,
using an authorized `leagues.matchup.payload` read and
`FantraxLeagueService::currentMatchup()` to select the current provider scoring
period and viewer-owned pairings. Existing division and avatar rules apply.
This phase performs no schedule persistence, cache build or league-sync job.

Current Matchup scores use configured `getMatchupScores`; separately selected
player performance uses website Period-view `getLiveScoringStats` with exact
viewer/period/pair validation. Matchup reads use only unauthenticated APIs, with
no signed-in browser, saved cookies or browser profile. Provider access rejection
makes player performance unavailable while scores remain visible. No lineup
mutation or stat persistence occurs.

Pregame worker headers now merge reported workstream repair executions with the
existing source observation list and deduplicate server/PID. Base-source cards
include their own repair workers. Saved repair progress remains visible between
pages as Queued; Running requires matching game/run or date execution evidence.
Canonical rules: `architecture/admin/NhlPregameWorkerActivity.yaml` and
`architecture/stats/NhlPregameHygiene.yaml`. No queue or processing behavior changes.


### Leagues Matchup local comparison

The current Matchup player read retains public provider performance when available.
Otherwise it calculates supported league categories from NHL game summaries within
the scoring period and recorded roster membership intervals, independently of
bench status. Compact tables label this as DIQ calculated and do not replace the
provider's matchup score. Strict scoring reuses StatsPayloadAssembler. Canonical
rules remain in `architecture/integrations/FantraxLeagueSync.yaml` and
`architecture/stats/StatsPayloadPipeline.yaml`; no schema or sync changes.


### Matchup period estimates and remaining-week prediction automation

League Matchup rosters now have Production and Projection views. The latter reads
latest successful canonical saved per-game player G/SOG forecasts and adds actual
period production without invoking the prediction engine. It preserves revision
and days-away evidence and identifies missing forecasts; season-rate estimates
are not used. Canonical rules
remain in `architecture/integrations/FantraxLeagueSync.yaml` and
`architecture/stats/NhlPlayerSeasonProjections.yaml`. Time-based automation now
queues upcoming games from local today through Sunday through the existing
per-game prediction pathway; event mode remains day-specific. A separate optional Sunday 03:00 Eastern preview queues next Monday–Sunday
through that same pathway without moving the nightly due time. Existing enabled
settings remain unchanged; weekly options live in the existing settings JSON. Authority is `architecture/application/ScheduledProcessManager.yaml`.

### Generated lineup publication isolation

Generated lineup publication commits shared publisher and scope bookkeeping before
locking the target game. Observation creation, batched player slots and current
promotion remain atomic under that game's lock, with manual authority and game
state rechecked there. Publisher identity remains shared across games. Canonical
rules are in `architecture/imports/NhlAnticipatedLineups.yaml` and
`architecture/integrations/PublicEvidenceSources.yaml`. No schema or prediction
math changes.

Prediction recovery distinguishes expired, stale running claims from queue waits.
Waiting first deliveries, same-game requests, continuations and recovered
replacements retain their generation and recovery budget. Reconciliation of an
already committed same-run revision still precedes recovery decisions. Authority
is `architecture/stats/NhlGamePredictionHistory.yaml`; operational counter meanings
remain in `ENUMS.md`. No migration, timeout or prediction calculation changes.

Tier 3 blockers now show an inline repair-status card with the exact waiting
task/date, observed worker identity, allocation, scoped progress, last update and
next action. Bounded activity adds prerequisite task IDs and stored update times;
the UI never infers execution from allocation or borrowed downstream progress.
Canonical rules remain in `architecture/stats/NhlPregameHygiene.yaml` and
`UI_DESIGN.md`; this is read-only visibility, not a maintenance pipeline change.

The Pregame Workers panel reads live Horizon capacity plus separate expiring
process observations from queue lifecycle events. It shows busy and idle workers,
unobserved capacity, queue depths and scoped progress without inferring execution
from allocations or reserved jobs. Generic shared-queue work is visible separately
from model-owned context. Canonical rules are
`architecture/admin/NhlPregameWorkerActivity.yaml` and
`architecture/admin/NhlSatWorkspace.yaml`. No worker provisioning or business-job
admission is added.


### App Loading Overlay

Canonical authority: `docs/architecture/ui/AppLoadingOverlay.yaml`.
`AppLoadingOverlay.vue` accepts controlled active/label props and teleports a
full-screen dimmed backdrop, reduced-motion-aware spinner and polite status to
body. It owns no global state, requests or timers. Public roster Stats/Cap clicks
use it while keeping the underlying roster and existing sort choices mounted.


### Shared roster zero-pick refresh

Authority: `docs/architecture/community/PlatformTeamRosterShareLinks.yaml` and
`docs/architecture/integrations/FantraxLeagueSync.yaml`. Valid zero-pick public
page visits make two authenticated Fantrax reads on the app server and reuse
existing roster persistence with a team scope. A per-team lock coalesces visits;
transactional team-only future-asset merging preserves other saved inventories.
Normal nonzero pages, standalone JSON reads and tab transitions stay saved-only.


### League GM interests

Authority: `docs/architecture/community/LeagueGmInterests.yaml`.
An authenticated Discord applicant can request/withdraw interest from either
public roster alias. The existing OAuth callback consumes an explicit pending
Claim action and returns to the roster. A unique league/team/user record retains
withdrawn history and private commissioner tracking without granting membership
or ownership. Community Members > Waitlist provides scoped pagination,
filters, notes, statuses and associated team interests under CommunityRecruiting.yaml. Public pages expose only the viewer's request flag.


### Community waitlist and vacancies

Authority: `architecture/community/CommunityRecruiting.yaml`. Community managers
maintain a Discord-identity candidate pool under Members > Waitlist and explicit
team availability across linked leagues. Public invitations and positive Claims
join the same pool; leaving it preserves team requests. `/waitlist` toggles the
dedicated role; `/vacancy` requests all manually vacant teams by DM. Explicit
manager DMs and confirmed selected-server kicks use persisted, bounded actions
with safe delivery status. They never transfer teams or grant app permissions.


### DIQ bot management

Authority: `architecture/application/DiqBotManagement.yaml`. Global
administrators use the DIQ tab at `/admin?tab=diq` for stored health, explicit worker probes,
guild policy and fixed host-bound PM2 controls. Separate global operational
records retain encrypted/redacted future exchanges and control outcomes.
Pause/remove never delete community links; Laravel deliveries and bot actions
recheck guild policy. Existing registered-command observations remain inventory
only; the separate PR22 task catalogue follows `application/AutomationControlCentre.yaml`.

The admin hub mounts the shared DIQ Vue panel only while its tab is selected.
The retained `/admin/automations` entry uses that same panel and endpoints.


### Automation control centre (PR22)

Canonical authority: `architecture/application/AutomationControlCentre.yaml`.
Admin → DIQ → Commands now includes a separate versioned privileged task
catalogue, immutable execution history and explicit approval/control actions.
Host-bound Linux consumers use dedicated app/Horizon queues through the
`automation` database connection. Optional Discord bindings reuse the same
Laravel admission and current actor/guild permissions; the bot never runs code.
Existing bot controls and registered-command observations retain their ownership.
Production migration and runner/bot activation are separate operations.

### NHL Props research history

Canonical authority: `architecture/stats/NhlPropsResearch.yaml`.
`NhlPropHistory::build` serves the statistics-scoped
`GET /api/nhl-prop-history` endpoint for bounded exact-line SOG history batches.
It reuses official boxscores, participant summaries and prepared Tier 1 quality
evidence for recent windows, hit rates and confirmed streaks. Reads do not
dispatch imports or predictions. The same response attaches the selected saved
revision's audited regulation SOG estimate and frozen lineup/context metadata;
missing estimates do not block history or trigger preparation. The living delivery plan is
`planning/diq-props.md`; unsupported player probabilities remain separate work.

### NHL research fact lifecycle

Canonical authority: `architecture/stats/NhlResearchFacts.yaml`.
`NhlResearchFacts::publish` commits an approved detector's game/producer scope
with stable IDs, immutable revisions, generation fencing and ordered changes.
Statistics-scoped partners read `/api/nhl-research-facts` and its `/changes`
endpoint using fixed-watermark cursors. Reads never publish or calculate facts.
The foundation requires its migration; no detectors, webhook notifications,
backfill or production activation are included. Partial/failed evaluations cannot
withdraw omitted facts. Full delivery scope remains in `planning/diq-props.md`.

Pregame source repair retains measured intervals while independently corroborated full-game GS/PL scoring evidence can resolve ordinary EV goal counting conflicts. Canonical Tier Two recovery also exposes derived-only unknown unit classifications without certifying them; penalty-timeline rules cover bounded terminal overtime goal expiry. See the event-roster, penalty timeline and Tier Two architecture YAML authorities.

Canonical shift imports independently exclude unsupported zero-TOI goalie artifacts only with full-game source agreement and covering same-team goalie exposure. Tier Two retains graph checks for zero-counter final annotations without inventing post-game exposure; counted events still require consensus. See NHL game import and Tier Two YAML authorities.

Event-count attribution can also consume a unique same-team nonactor replacement backed by complete raw/TV/TH/official-TOI agreement. Original report accessors and physical native graphs remain unchanged. The bounded proof and invalidation authority is stats/NhlEventRosterAttribution.yaml.

- Canonical NHL boxscore import retains source-backed solo-goalie SA correction evidence; shared PHP/SQL exposure handling assigns named regulation-horn hits to ending shifts. See `imports/NhlGameDataImportServices.yaml`.

- Durable Pregame preparation omits duplicated historical allowance maps from checkpoint loading/export; saved per-game allowance components remain authoritative. See `stats/NhlPreparedPredictionInputs.yaml`.

- Prepared-history correction recovery retains immutable field versions and sealed page resume manifests in existing storage. It validates and reuses an unaffected prefix, preserving earlier rows while rebuilding the affected suffix. See `stats/NhlPreparedPredictionInputs.yaml`.
- Routine admission reuses exact completed frozen population scopes. Fenced recovery retires only empty duplicate work and readmits final-input assembly from saved history, preserving shared Pregame facts and model-owned buckets. See `stats/NhlPreparedPredictionInputs.yaml`.
- Completed fitted references and consumed population pages pin retained source/fact identities. Later historical changes are deferred without rewinding active progress or invalidating that snapshot's descendants. Approved legacy recovery reconstructs counts and reattaches byte-identical retained boundary components under the existing execution fence. See `stats/NhlPreparedPredictionInputs.yaml`.
- Prepared-input publication hashes source snapshots before short legacy-consumer write locks. Frozen corrections use separate skip-locked per-build notices; build row locks permit parent FK reads. Deadlock/serialization retries preserve checkpoints, and explicit failure recovery coalesces existing replacements. See `stats/NhlPreparedPredictionInputs.yaml`.


Homepage saved Trending presentation reuses the NHL Home Dashboard contract:
`NhlDashboardTrendCards` and `RefreshNhlDashboardTrendsJob` project confirmed
registry comparisons independently of raw-stat preparation. See
`docs/architecture/ui/NhlDashboard.yaml`; no new prediction or Pregame owner.


Optional Pregame milestones (PROP-004) are owned by
`docs/architecture/stats/NhlPlayerPregameMilestones.yaml`. The independent
calculator/version/producer reuses optional claims, storage and two calculation
slots, with per-statistic counting proof, saved API facts and SAT HQ inspection.
No new mandatory prediction input, model owner or migration is introduced.

Public game Factors also owns a background-only saved player-context projection
(`NhlPublicGamePlayerContext`), compact production fields, Trending and approaching
Milestones. It reuses registered facts, validated game lineups and the existing
public pregame archive; canonical rules remain in `ui/NhlPublicGamePage.yaml`.

The existing optional milestone producer also reuses saved official NHL career
and season totals through `NhlPlayerCareerMilestones`, reconciles the career
appearance population and combines only closed seasons with verified current
counts. Scope and unavailable reasons remain canonical in
`stats/NhlPlayerPregameMilestones.yaml`; no extra schema or ingestion exists.

Public game snapshot preparation uses `NhlPublicGamePresentation` as a shared
browser-only allowlist, excluding private prediction trees while preserving
rendered projections and trend evidence. Its existing 512-KiB archive ceiling,
source-bound failure display and retained previous view remain owned by
`ui/NhlPublicGamePage.yaml`; stored prediction/partner evidence is unchanged.

Public saved-view preparation now records source/request-fenced execution state
and supports observation-only Factors reads. Named per-player evidence coverage
is separate from work status; bounded tab observation updates the existing view
without repeated dispatch. Canonical ownership remains ui/NhlPublicGamePage.yaml.
Existing snapshots, prediction analysis and Pregame calculation owners are preserved.
