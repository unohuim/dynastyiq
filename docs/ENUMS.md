# ENUMS - Canonical Enum Authority

## Saved public pregame view

`nhl_games.public_pregame_snapshot` is nullable JSON for the global public view.
Version is `public_pregame_v1`; keys are `version`, `captured_at`, `revision_id`,
`prediction`, `start_time_utc`, `sections`. Sections are `matchup`, `lineups`,
`meetings`, `factors`. Capture timestamps are UTC with microseconds. This is not
an engine context version, provider field or new game status.

Deferred pregame responses in live/final stages add `pregame_snapshot` metadata:
`available`, `frozen`, nullable `captured_at`, nullable `revision_id`, nullable
public `prediction`, nullable `source`, nullable `message`. Sources are
`public_snapshot` and `saved_pregame_records`. The latter identifies existing
pre-start prediction/trend evidence, not a newly captured or rebuilt archive.
Historical lineup responses may set `injuries_available=false`; an empty injury
array then means the historical report is unavailable, not that no one was injured. Mode continues to describe the current game. The additive public
contributor block is `opportunity_trends`: `available`, `cutoff_at`, confirmed
`comparisons`, `baseline`, `findings`, `deployment`; vocabulary for its saved
metrics/windows remains in Optional player Pregame trends below.

The existing RefreshNhlPublicGamePageJob adds default-false `pregameOnly`.
Its unique suffix is `:pregame`; it uses the existing default queue. Existing
ordinary/source-bound job identities are unchanged. It is not a new queue or
prediction mode. Browser selected window starts at `last_10`, with `last_5` and
`last_20` alternatives; selection never requests new statistics.

## Optional player Pregame trends

`nhl_player_game_pregame_trends.version` currently uses `player_trends_v1`.
Statuses are `queued`, `running`, `complete`, `partial`, `failed`. Completion
describes the optional calculation and saved source checks, not prediction readiness.
Cutoffs, admission, queue, dispatch, lease and completion timestamps are UTC.
`generation` fences replaced jobs; `recoveries` counts abandoned deliveries.
`cohort_hash` and `cohort_size` describe the authoritative skater selection.

The independent registry producer is `player_trends`. Stable keys are
`player:{nhl_player_id}:{usage|shots|deployment}`; kinds are `player_usage_trend`,
`player_shots_trend`, `player_deployment_trend`. Existing registry states apply.
Windows are `last_5`, `last_10`, `last_20` team games. Metrics are
`EV_toi_per_game`, `PP_toi_per_game`, `EV_share_pct`, `PP_share_pct`, plus
`EV|PP|PK_sat_per_60` and `EV|PP|PK_sog_per_60`. Units are `seconds_per_game`,
`percent` (0–100), and `shot_attempts_per_60` (SAT), and `shots_on_goal_per_60` (SOG).
Comparison payloads include both sample components, absolute signed and relative
change, with percentage-point change for shares.

Unavailability reasons are `missing_source_inputs`, `no_recent_appearance`,
`zero_strength_exposure`, `baseline_component_unavailable`; source issue reasons
are `awaiting_source_verification`, `source_checks_unavailable`,
`source_quality_failed`, `source_checks_incomplete_or_stale`. Missing values are
null; known zeros retain their numeric value. No stronger/weaker or hot/cold label
is assigned. The minute recovery key is `nhl-optional-player-trend-recovery`.

Findings use independent `findings_version=player_trend_findings_v1` inside the
existing optional payload, leaving the numeric trend version unchanged. `findings`
is an object of `usage`, `shots`, `deployment` lists in saved player payloads;
each published family exposes only its own list. Direction is `increased`,
`decreased`, `unchanged` or `changed` (deployment). Stable finding keys are
`{window}:{metric}`, `{window}:{strength}:leading_partners` or
`{window}:{strength}:most_used_group`. Evidence references use `window` plus
`metric`, or `window`, `strength`, `field` (`partner_changes`, `most_used_groups`).
These references select the original numeric samples or played groups; list
positions are not identities. Registry rule version combines the numeric and
findings versions with a colon. No new statuses or hot/cold thresholds are added.

## Optional Pregame stories · PROP-003

The existing optional table additionally accepts `version=pregame_stories_v1`.
It reuses the existing status, generation, cutoff and lease vocabulary; it has
no model owner or new prediction-readiness state. Its registry producer is
`pregame_stories`. Stable keys are `player:{nhl_id}:{category}` and
`team:{nhl_id}:special_teams` / `team:{nhl_id}:special_teams_matchup`.
Player categories are `production`, `shot_volume`, `streaks`, `goalies`,
`availability`, `calendar`; kinds prefix these with `pregame_`.
Team kinds are `pregame_special_teams` and `special_teams_matchup`.

Production metrics are `g`, `a`, `pts`, `ppp`, `h`, `b` in `per_appearance`.
Goalie metrics are `sv`, `sa`, `ga` (per appearance), `save_pct`, `win_pct`
(`percent_0_100`), `gaa` (`goals_per_60_minutes`), and separately nullable
`gsax` (`goals_saved_above_expected_per_appearance`) with its score model ID.
Comparison windows retain `last_5`, `last_10`, `last_20` team games. Canonical
SOG windows are `l3`, `l5`, `l10`, `l20` appearances, with games/count/rate.
Streak keys are `above_baseline_{sog|g|a|pts|ppp|h|b}`, `multi_point`,
`first_scorer`, `last_scorer`; `length_at_least` is a confirmed lower bound.

Category `confirmed` means the stored category assessment has supporting proof;
individual no-opportunity, insufficient-sample or unsupported editorial fields
can remain null with a reason. SAT HQ calls this category state **Assessed**.
An unknown value never becomes zero. Registry states remain unchanged;
availability observations use `evidence_state=projected|confirmed`, independently
of an injury return's `return_status=unknown|not_returning|expected|confirmed|withdrawn|unavailable`.
`withdrawn` here supersedes an expected return in the same availability fact;
it does not delete the availability observation or bypass registry withdrawal fences.
Selection uses the existing lineup roles plus `not_selected` and `unknown`.
Admission retains existing `F|D|G` roles and uses the internal `absent` marker
for a previously selected subject who must receive a superseding observation.

Additional unavailability reasons are `zero_exposure`, `insufficient_sample`,
`goal_population_incomplete`, `matching_saved_context_unavailable`,
`conflicting_saved_context`, `no_prior_appearance`, `scored_goal_model_unavailable`,
`incomplete_scored_history`, `lineup_evidence_unavailable`,
`verified_birthdate_unavailable`, `verified_hometown_unavailable`,
`verified_country_unavailable`, `verified_anniversary_unavailable`,
`verified_venue_location_unavailable`. Existing source-check and baseline reasons
remain shared. Read-only canonical dependency inspection reports `unconfirmed`
for an unmet prerequisite without admitting a new demand.

## Pregame build timing

`nhl_pregame_context_runs.pregame_timing_scope` is `context` for historical
context maintenance or `full_inputs` for daily/prediction context admissions.
Null indicates an older uninstrumented run. These are timing scopes, not new
statistical ownership or calculation modes. Existing run/game statuses remain
unchanged. The read-only `build_timings.selected.status` additionally uses
`preparing` when scalar work has completed but full inputs have not, and
`unavailable` for uninstrumented timing. Game presentation maps pending/ready
to `queued`, processing to `running`, and scalar-complete/full-unpublished to
`waiting`; saved full completion displays `completed`.

The protected activity GET accepts optional positive integer `timing_run_id`
within the shared workspace sources and `timing_page` (1–100000). Timing history
offers the latest 20 run identities; a selected older admitted-source run can
still be read by ID. Game pages contain at most 50 rows. Numeric elapsed and
effective-average values are seconds; unavailable values remain null. The
average uses full elapsed build time divided by fully completed games and is
provisional until full completion. Original requests survive retries; independent
build requests have separate run identities. No partner API fields change.

## Durable prediction preparation

Authority: `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`.
`nhl_model_runs.run_config.prepared_prediction_inputs` contains `build_enabled`
(boolean; absent enables the configured production model only), `mode` (`legacy`, `shadow`, `prepared`; absent
means `legacy`), persistent `prepare_test` (boolean; an explicit historical request survives replacement builds), and `changed_at` (UTC microsecond ISO timestamp). These are
maintenance and research controls, not scoring settings. `legacy` retains the
historical research oracle, `shadow` compares research readers, and `prepared`
selects the parity-gated research reader. Operational predictions always read finished
Pregame inputs, regardless of this research mode.

Prepared build `kind` is `reference`, `pregame` or `engine`. The engine build references its chronological population; that population references its frozen Train build. Persisted `status` is `queued`,
`running`, `waiting`, `paused`, `prepared`, `failed` or `superseded`. A separate `stale` boolean
invalidates statistical compatibility; `superseded` identifies replaced evidence and is presented as `Outdated`. Older stale records also display as outdated. `running` records resumable progress, not an OS worker claim.
`waiting` children resume on reference publication rather than polling forever.
Phase labels are `queued`, `reference`, `collect`, `reduce`, `fit`, `history`, `targets`,
`complete`, `confidence`, `goalies`, `matchup`, `sources`, `engine_inputs` and `pregame`. Progress is local to the phase;
unknown totals remain null. Published data may remain usable while an explicit
Test-cutoff admission cursor queues its historical targets.

Source `pending_token` identifies an unverified repair; null means no repair is pending,
not a full quality certificate. `content_hash` and `fit_hash` are semantic SHA-256
identities. The all-zero UUID revision represents an initial, uncorrected baseline
and has the same admission meaning as an absent source row. Real verified changes
publish a new revision. Build metadata may retain `waiting_source_game_ids`,
`fit_complete`, `fit_signature`, `reused_fit_id` and the historical `test_admission`
request. Reusing a fit does not permit reusing corrected chronological history.

`history_snapshot` stores immutable source/game identities and `facts` requests in
existing component storage. Its build metadata contains `captured_at` and `games`;
the component also retains its source `signature` for a full Train reference, or
the initial `membership` for an incrementally pinned population. Later historical
updates are recorded in `deferred_source_game_ids`; these are follow-up work, not
unfinished calculations in the current snapshot. `allow_historical_refresh=true`
is internal explicit correction-pass metadata, set before that pass starts;
ordinary maintenance must not enable it on a frozen build.
`reused_population_id` records the finished population selected when an empty
duplicate and its waiting final-input children are superseded. Their saved data
is retained; this pointer is operational recovery provenance, not a source
freshness certificate or a new model/statistical definition.
`deferred_source_game_ids` is eventually updated by
`RecordNhlPreparedSourceChangeJob` after source publication commits. The unique
job identity is `{build_id}:{nhl_game_id}` on the existing `games-processing`
queue. A busy build row causes a five-second release, not a failed repair.
PostgreSQL `40P01` (deadlock) and `40001` (serialization conflict) similarly
release the existing preparation delivery for five seconds after transaction
rollback; they do not create a new build or reset its recorded progress.
`retained_history_recovery` records `through_game`, `restored` and `completed_at`
only after an atomic, validated recovery. Admin build summaries expose
`history_snapshot` and `deferred_source_game_ids`; their existing changes-pending
counter includes deferred corrections. These fields do not certify latest-source
freshness and do not change partner prediction payloads.

Draft metadata `source_reconciliation_pending` contains unique canonical game IDs awaiting reconciliation. Checkpoint `forecastWork.reconciliation_version=1` uses `collected_train` and `fit_sources` maps of game IDs to semantic fit identities, plus `history_sources` identities for consumed history. `train_contribution` stores the fit identity, published revision and canonical home/away fit records under `train:{game_id}`. `history_seed` stores compact reference state or `base_build_id` pointing to an immutable prepared parent. These internal identities do not certify source quality. `history_checkpoint` retains a `history_checkpoint_v1` manifest binding a definition, fitted-source hash, full historical-prefix hash/count, UTC boundary with game-ID tie-break and field-version restore map. `history_state` links immutable field versions to existing payloads. These are internal draft recovery records, not published input certificates. `forecastWork.history_rewind` and optional progress `history_rewind` record `source_game_ids`, `resume_boundary` and `fit_changed` after reconciliation.

Admin build `progress` optionally exposes integer `collected_games`, `history_games`, `pending_games`, `changed_games`, `fit_rebuilds` and `history_replays`. Collection and history counters describe retained work, not additional verified games. `reduce` means assembling the existing fit from retained contributions in canonical order. No partner payload fields change.

Component link `role` is `checkpoint`, `game_facts`, `appearance`, `player_history`,
`global_part`, `history_global`, `history_checkpoint`, `history_state`, `history_snapshot`, `game_allowance`, `team_form`, `goalies`, `train_contribution`, `history_seed` or
`game_manifest`, `engine_template` or `engine_player`. Final-input metadata records
`engine_input_version`, `lineup_identity`, `context_stamp`, per-player `context_evidence`,
`record`, `boxscore`, `overrides` and `urgent`. `verified` on game manifests means required prepared team forms
are present, not that every upstream source passed its quality audit. Cutoffs
and component boundaries are UTC timestamps; entity/source game IDs are canonical
NHL IDs. `bytes` counts encoded ASCII JSON bytes, not disk allocation.

The protected control accepts `build_enabled`, `mode` and optional boolean
`retry`/`prepare_test`. Retry resumes current failed work explicitly;
`prepare_test` queues historical admission on a worker and requires an enabled
model with a Test season. Build/component/reference IDs are internal evidence,
not replacements for public prediction revision IDs. Private engine input keys
`prepared_reference_id` and `prepared_population_id` stay inside archived input
evidence. `pregame-urgent` is the reserved missing-input queue; targeted scalar runs
carry `options.urgent`. Research-source fingerprints may use `prepared_publications_v1`; they never appear as new partner prediction fields.


## Shared roster player groups

The public roster page and `shared.rosters.players-payload` expose
`rosterStats.groups[].key` values `skater`, `goalie`, `minor`, and `minor_goalie`,
in that order. The first two use configured league scoring plus current-season
Cap Hit; `minor` and `minor_goalie` use their respective basic current-season
regular-season stat columns. Pro `players[].stats.cap_hit` values are nullable
numeric dollars; `players[].cap_hit_label` is the existing compact money label.
Each group's `players[].age` is nullable integer years from the existing player
accessor, separate from statistical values. Pro `headings` put `cap_hit` before
the configured scoring categories; Age is a fixed identity column in the view.
`rosterStats.groups[].players[].source` is
`provider` for saved league-earned totals, `nhl_season` for NHL scouting totals,
`stats` for a recorded minor-roster stat row, or null for absent history.
These response labels do not change canonical roster membership values.

Saved `platform_leagues.settings.future_draft_assets` uses `provider: fantrax`,
`checked_at` (ISO-8601) and `rows` containing integer `year`/`round` and string
`provider_current_owner_team_id`/`provider_original_owner_team_id`. This is the
latest future asset inventory, independent of draft-event status. Public
`ownedDraftPicks[].id` remains numeric for canonical draft slots and is an opaque
`future:<hash>` string for future assets. Future rows have null `pick` and
`overall_pick`; clients must not interpret the ID as a draft-event ID.

Shared-page local sort directions are `asc` and `desc`. The default/reset key is
`roster`; identity keys are `name`, `position` and `age`, followed by the group's supplied
heading keys (including pro `cap_hit`). Cap seasons use `season:<season-key>`.
The renderer maps its `player` identity event to the page's `name` sort key.
Sort keys are retained across Stats/Cap changes, including currently hidden columns. These are page-local presentation state,
not persisted roster ordering or API query values.

Shared-page roster disclosure keys are `pro` (pro skater/goalie tables),
`minors` (minor skater/goalie tables) and `picks` (owned draft picks). They are
page-local state, defaulting to expanded, collapsed and collapsed respectively.
Both public tabs retain these choices; API groups are unchanged.

Public roster sheet modes are `stats` and `cap`. The existing `players` public
tab key is labelled Stats; the `cap` key is labelled Cap. Rendering cell types are
`stat`, `contract`, `projection`, `expiry` and `missing`. These describe local
presentation, not stored financial states or partner API values.

## Public roster shortcodes

Preferred roster URLs use `/public/r/{shortcode}` (`public.rosters.show`) and
`/public/r/{shortcode}/players-payload` (`public.rosters.players-payload`).
Shortcodes are case-sensitive, exactly twelve ASCII alphanumeric characters.
Legacy `shared.rosters.show` and `shared.rosters.players-payload` routes retain
`/shared/rosters/{token}` and its saved long token unchanged.

Both aliases resolve to the same `platform_team_roster_share_links` row and
existing validity state. `shortcode_hash` is the unique lookup digest;
`encrypted_shortcode` is encrypted at rest and used for Copy Link. Alias
assignment does not renew, publish or revoke the record. These are credentials
and route shapes, not new permission or lifecycle values.

## Public statistics preparation

- Queue `leaderboard` is reserved for public stats-dashboard refresh listeners, publishers and preparation batches. Model calculations, season aggregation and SAT goalie preparation retain `projections`.
- An automatic season sync requiring no new public-cache work records `stats_cache.status=ready` and `stats_cache.reason=no_new_completed_games`. This does not override an independent goalie preparation failure or finish an existing cache batch.

## Tier 3 Pregame Hygiene

- Focused prerequisite evidence adds `evidence_token` (prepared source/check/owner fingerprint) and nullable `pregame` calculation metadata. Its `status` is `ready`, `queued`, `running`, `failed`, `completed`, `paused` or `unavailable`; `can_recalculate`, `phase`, `run_id`, `completed_tasks`, `total_tasks`, `workers`, nullable reference `progress`, `last_activity_at` and `reason` describe only that game and its relevant date prerequisite. `running` workers require `working` tasks with live leases; claimed deliveries remain queued. `completed` requires saved snapshots and comparisons newer than the input mutation boundary. This is operational progress, not completeness or blocker certification.
- Existing pilot-run options may retain `requested_game_repairs`, keyed by NHL game ID, with `status` (`queued`, `failed`), `requested_at`, `requested_by` and optional bounded `error`. Consuming the selected request enters the canonical source-recovery checkpoint and removes that entry. A failed entry requires explicit retry or independently changed source evidence; it cannot fabricate a completed context. GET requests never create these records.

- Derived PBP `metadata.penalty_state` uses `version=penalty_state_v1`, `quality` (`pass`, `unknown`) and `issues`. Stable issue keys are `missing_event_clock`, `unsupported_penalty_assessment`, `complex_coincidental_penalties`, `penalty_start_order_unconfirmed`, `penalty_state_manpower_disagreement`, and `penalty_history_unconfirmed`. These qualify reconstructed strength, not source-wide confirmation. Known reconstruction updates the existing derived `strength`; unknown reconstruction retains its previous value. Raw metadata and `situation_code` remain intact. Shot `facts_payload.penalty_state` retains that evidence alongside independent empty-net fields.
- Corroborated numerical-population corrections add optional `manpower_corroboration` under that existing penalty-state object. Its `version` is `raw_manpower_v1`; `game_id` and `event_id` are integer NHL-game and internal PBP identities. `event_fingerprint`, `raw_shift_signature`, `roster_fingerprint` and `reports_signature` are SHA-256 identities. Ordered `intervals` retain integer `nhl_player_id`, `team_id`, `period`, elapsed-game-second `start`/`end`, and boolean `goalie`. Existing `html-toi` source details retain `manpower_reports` with `toiAway`/`toiHome` URL and SHA-256 pairs. A newly available source uses reason `tv_th_corroboration`; an existing available source retains its prior reason/details. Missing proof is omitted. These are internal evidence fields, not new partner payload fields or quality statuses.
- Optional PBP metadata `html_roster_exclusions` records independently supported skater absence. `version` is `shift_supported_absence_v1`; integer `game_id`/`event_id` identify the NHL game/internal event. `event_fingerprint`, `input_signature` and `reports_signature` are SHA-256 identities; `players` is a list of canonical integer NHL player IDs excluded from that event attribution. Existing `html-toi` source details store `roster_exclusion_reports` with canonical `toiAway`/`toiHome` URL and SHA-256 pairs. Original `html_on_ice.players` and all raw shifts remain intact. Missing or invalid evidence grants no exclusion. These are internal fields, not partner payload fields or new quality statuses.
- Internal event evidence adds nullable `penalty_state` with team-ID-keyed `teams` (`EV`, `PP`, `PK`), `quality` and `issues`. It describes current read-only reconstruction; displayed recorded event strength and skater/goalie counts remain separate. No public partner API, schema or prediction status changes.
- A supported exact terminal-penalty expiry endpoint adds optional `expiry_endpoint` to derived `metadata.penalty_state` and internal event evidence. Integer fields are `team_id`, `scheduled_expiry_second` (elapsed game seconds), `event_id` and `confirmation_event_id` (internal `play_by_plays.id` values). It classifies that single source-confirmed event using preceding strength without moving the penalty's exposure boundary. Missing endpoint is omitted; no lifecycle or issue enum is added.

- A source-confirmed five-on-three goal exactly at or one rounded second after a minor-expiry boundary adds optional `goal_expiry_endpoint` to derived `metadata.penalty_state` and current internal reconstruction evidence. Integer fields are `team_id`, `penalty_player_id` (the just-expired minor's canonical NHL identity), `scheduled_expiry_second`, `goal_event_id`, `faceoff_event_id`, `confirmation_event_id`, `continuing_penalty_player_id` and `continuing_expiry_second`. Event IDs are internal `play_by_plays.id`; clock fields are elapsed game seconds. When a bounded new minor provides the continuation proof, optional integer `confirmation_penalty_event_id` and `confirmation_faceoff_event_id` identify that assessment and its immediate faceoff. This records why the later minor remains running; neither duration nor source clocks are extended. Missing proof is omitted; no new status or issue value.
- A source-confirmed five-on-three goal release may add optional `goal_release` to derived `metadata.penalty_state`. Integer fields are `penalty_player_id` (canonical NHL identity), `goal_event_id`, `faceoff_event_id` and `confirmation_event_id` (internal PBP identities). It records the uniquely supported terminal-minor release while a double-minor continues; no clocks or source fields change. Missing proof is omitted.
- A supported opposing-assessment / terminal-minor-expiry sequence adds optional `assessment_expiry_endpoint` to the assessment and faceoff's derived `metadata.penalty_state` and current internal reconstruction evidence. Integer fields are `scheduled_expiry_second` (elapsed game seconds), `expiring_team_id`, `expiring_player_id`, `assessed_team_id`, `assessed_player_id` (canonical NHL identities), and `assessment_event_id`, `faceoff_event_id`, `confirmation_event_id` (internal `play_by_plays.id`). It proves event-only states without moving timed exposure. Omitted when evidence is incomplete; no new lifecycle or issue value.
- A supported one-second minor expiry adjustment adds optional `expiry_adjustment` to that faceoff's (or supported four-on-four goal and following faceoff's) derived `metadata.penalty_state` and internal reconstruction evidence. Integer fields are `team_id`, `penalty_player_id` (canonical NHL ID), `scheduled_expiry_second`, `effective_expiry_second` (elapsed game seconds), `faceoff_event_id` and `confirmation_event_id` (internal `play_by_plays.id` values). The supported goal case also includes integer `goal_event_id`; it moves only the derived expiry one second later and never releases the opposing remaining minor. Missing adjustment is omitted. This records the narrowly source-supported derived correction without changing raw event clocks or adding a new issue/status value.
- Source strength diagnoses add `penalty_strength` for the reconstructed reference while retaining `stored_strength` and separate numerical `manpower_strength` evidence. Unconfirmed penalty history reports its issue keys instead of claiming a skater-count-derived correction.

- Focused exposure inspection additionally accepts optional `player_id`, `event_id` (NHL provider number), `play_by_play_id` (internal primary key) and `exposure_strength` (`EV`, `PP`, `PK`). These filters intersect within the already validated game inventory. `focus.exposure_scope` echoes the selected identities/strength; `affected_players[].attempts` contains `fact_id`, NHL `event_id`, internal `play_by_play_id`, normalized stored `strength` and `clock`. Missing relationships yield an empty list. Source diagnostic `evidence[].event_id` keeps its legacy internal meaning and adds distinct `nhl_event_id`; navigation converts the former to `play_by_play_id` rather than relabelling it as a provider number. Findings for different players/events/strengths are not collapsed to one game.
- The event inspector accepts optional `player_id`, requiring a matching same-game shot fact for that player/event. It returns nullable `player` with canonical identity/name, `attempt_strength`, `event_strength`, `matching_exposure_seconds`, `exposure` (`strength`, `seconds`) and raw `shifts`. Its unit list is then limited to the player's linked units. Independent player exposure and raw shifts remain available when there are no links. No partner API or stored status fields change.

- Focused internal fact GET accepts optional boolean `include_exposure_players` (default false), requiring `game_id`. When explicitly requested for a legacy exposure finding, `focus.affected_players` lists deduplicated `{nhl_player_id, name}` from current same-game shot facts without positive matching strength exposure, restricted to active non-shootout attempts with recorded positive participant TOI and excluding penalty shots. Empty results mean no currently unmatched qualifying shooter, not an invented player or a changed cached finding. Ordinary summary/list reads omit the lookup. Event evidence context uses linked non-goalie intervals or the event clock; no new stored states are introduced.

- Focused internal fact inspection accepts optional canonical NHL `player_id` and adds `focus` with `game_id`, `date`, `away`, `home`, `player_id` and nullable `player_name`. Identity comes from canonical players, never current-team membership or guessed names.
- `GET /admin/nhl-game-imports/facts/event` requires the existing `season` and `fact_type` scope plus inventory `game_id` and nonnegative NHL `event_id` (not the internal PBP row ID). It returns current stored `game`, `read_at`, `event`, `units`, and chronological `timeline`. Event evidence contains `clock` (`period`, `seconds_in_game`, `elapsed`, `remaining`), recorded strength, situation code, nullable decoded manpower, named participant roles, description, duration, penalty type, order and withdrawal time. Units expose identity, team, type, members/raw shifts, start/end clocks, duration, event offset, interval membership, comparison second, prior-second flag, expected event strength for that team, unit strength, nullable `strength_agrees`, duplicate `link_count`, and goalie team `strength_intervals` used for classification. Missing units have `available=false`; missing identity/clock evidence remains null. Penalty timeline entries add nullable `nominal_penalty_end_seconds` and `nominal_penalty_end`; these are scheduled-duration calculations, not authoritative penalty termination or active-penalty assertions. Evidence is a read-only current snapshot, not a re-audit or rewrite of cached findings. Existing route authorization and shared scope apply; duplicate NHL event identities return 409 rather than choosing one.

- Hygiene samples expose additive `quality` (`pass`, `fail`, `unknown`) for error-list filtering. Workstream `blockers` retain task identity/date/message and add `state` plus `diagnoses` from the same run/game's saved `readiness.source_diagnostics`; no raw audit runs during this read. Header blocker counts describe known unresolved tasks/source findings rather than the metric-check population; Errors retains its existing percentage and failed-check count.
- Internal source/fact GET inspectors accept optional positive integer `game_id` and return `focused_game_id` (integer or null). Validate season/type and shared-inventory membership before serving focused cached rows. Season summary denominators remain unchanged; a valid unassessed game returns an empty list with its requested identity. Invalid identity/scope is rejected rather than replaced with a different game. No new partner prediction fields or routes are introduced.
- Tier Two saved findings add `prerequisites`, an array of `{tier: 1, dataset, game_id, detail}`. `dataset` uses the existing Tier One source keys. Older findings with the canonical `Tier 1 {source}: ...` prefix can expose the same links on read; unrelated prose never assigns ownership. Navigation targets retain originating game/entity/window/strength context locally; repairs still require their existing explicit confirmation and saved evidence identity.

- `data_health.hygiene.version=2` adds dependency-aware metric confirmation without removing the legacy `layers.inputs`, `layers.calculated`, `layers.stored` or stored-coverage headline. It contains `total`, `present`, `pass`, `fail`, `unknown`, `blocked`, `calculation_checked`, `complete_pct`, `confirmed_pct`, `error_pct`, `areas`, bounded per-cell samples, source-owned `repairs`, `quality_scope`, `assessed_games`, `eligible_games`, `assessment_complete`, `population_unknown_games`, and `checked_at`. Percentages use required checks, rounded down to one decimal. Global percentages are null during partial assessment or unknown participant coverage; area/family values explicitly describe assessed checks. `calculation_checked` counts supported local checks; `pass` additionally requires matching verified dependencies. Legacy summaries retain completeness, move prior passes into unconfirmed checks and set `dependency_upgrade_pending=true` until reassessed. Unknown or unsupported quality proof is not an error; a known missing required metric row or invalid supported calculation is an error.
- Partial hygiene `assessed_games` counts completed games represented in the current aggregate, excluding priority observations not yet merged. `health_snapshot` retains its existing status vocabulary and adds nullable `last_failure_at`, `current_game_id` and `checked_entities` for bounded assessment progress. A retry preserves the last failure timestamp and parent checkpoints; a successfully published assessment clears them. These fields are not context-build worker counts or a claim of inventory-wide verification.
- Hygiene samples may contain `dependency` with `state` (`pass`, `blocked`, `unknown`, `recalculate`), `reason`, and at most three `sources`. Each source identifies `tier`, `dataset`, historical `game_id`, `quality` and request `state` (`queued`, `paused`, `unavailable`, `repairing`, `awaiting_verification`). These are evidence/coordination states, not prediction status. `recalculate` means upstream proof is available but matching calculation evidence is not. Internal manifests, pending tokens, peer lists and lease identities are never exposed.
- Existing Tier One/Two `pending_games` entries retain legacy UUID values or additive demand metadata (`token`, `requested_at`, `requested_for`, `blocked_windows`). Requests preserve an existing version while it is in flight. Monitor execution and repair lifecycle labels remain unchanged. Every fifth admission/page reserves ordinary scope/cursor work.
- Area keys reuse existing `players`, `teams`, `goalies`, `league`, `rankings`, `travel`. UI calls `players` Skaters. Family keys are `attempts`, `shots`, `scoring`, `conversion`, `possession`, `participation`, `usage`, `record`, `schedule`, `averages`, `comparisons`. Each family has counts and `cells` keyed by canonical builder `window` and `strength`. Cell samples identify game/date, original source model, team/player, window, strength, metric and cause. `unsupported=true` marks a discussed dimension absent from builder support; it is unconfirmed and cannot trigger repair. `not_captured` identifies those missing builder capabilities.
- `PUT /admin/nhl-sat-models/pregame/goals` accepts optional booleans `hygiene` and `hygiene_start` alongside the existing complete six-area allocation map. `hygiene=true` explicitly enrolls persistent hygiene using existing goal/task tables. `hygiene_start=true` represents explicit Play/resume intent. Zero assignments pause subsequent claims; existing pages may finish. `workstream_goals.hygiene_enabled` reports opt-in. Pilot `run_config.pregame_hygiene` stores `enabled`, `version`, and optional `restart_after_run_id` / `restart_after_run_updated_at` binding explicit restart to the exact stopped predecessor and update version. A later Stop/update revokes that permission. Operational configuration preserves the model revision timestamp.
- Hygiene run option `hygiene_pipeline=true` enables selected-game correction and newest-date priority on the existing projections queue. Nonempty explicit `game_ids` bypass only-missing context filtering; unscoped dirty-source maintenance retains normal missing/dirty selection. Hygiene never initiates a raw source import. Explicit opt-in also prioritizes remaining ready area tasks in an existing workstream run without resetting claims or checkpoints. Legacy date-pipeline runs retain their own scheduling.
- `POST /admin/nhl-sat-models/pregame/repair` accepts mutually exclusive `hygiene_game_id` and matching `hygiene_checked_at`, both required together, for an eligible primary-source candidate from the published or newer partial assessment. Reject stale, unrelated and mixed scopes. Existing super-admin authorization and active-run admission remain in force.
- Automatic selections contain at most ten newest primary-source games, with a fifteen-minute admission cooldown and at most three attempts per game/source-generation signature; broad dirty-source follow-up has the same bounded protection. Shared cache retains admission metadata for thirty days. Unsupported values never enter selections. Exhausted errors remain visible and permit explicit supported repair. HTTP reads never scan history or enqueue work; partial hygiene publication uses the existing bounded background health job.

## NHL game verification schedules

- Internal dataset keys use the Tier 1 source and Tier 2 fact names below. The four provider checkpoints use `day7:schedule`, `day7:pbp`, `day7:boxscore` and `day7:shifts`.
- A verified dataset has complete coverage and passing quality under the current rule version. A null next check only retires a dataset with recorded evidence. Provider success is tracked separately from local verification.
- `RefreshNhlGameCorrectionsJob` uses `games-processing`. The scheduler name is `nhl-game-day-seven-corrections`. The correction job carries the game ID and a private claim token.

## Tier 2 NHL summarized-fact health

- Internal automatic-repair ledger keys extend the existing game/family repair key with `:attempt:{operation}`. Operation keys are `shot_facts`, `game_summaries` and `on_ice` (`units` shares `on_ice`). Each latest record has `repair_id`, integer `processing_version` (currently `NhlTierTwoFactHealth::REPAIR_PROCESSING_VERSION = 6`), `source_signature`, `result_signature`, integer `attempt_count`, existing lifecycle `status` (`queued`, `running`, `completed`, `failed`) and optional boolean `checks_passed`. These private proofs are separate from public repair state and are not returned by admin or partner payloads. They remain bounded to one latest entry per game/operation in the existing shared cache.
- Worker-only prepared dependency priority reuses existing `requested_for`, `blocked_windows` and dirty-token metadata. `pregame-prepared-demand-turn:{build_id}` rotates ten source-game requests per notification. It does not introduce a statistical window, build phase, quality result or permission. All source and repair timestamps/cutoffs retain existing meanings.


- Dataset keys are `shot_facts`, `game_summaries`, `on_ice`, `units`. They refer to existing game-derived datasets, not SAT models. The operational table is global and unique on `fact_type`, `season_id`, `game_type`; new controls default paused. Shared workspace writes accept only its server-selected regular-season inventory.
- Monitor statuses are `queued`, `checking`, `monitoring`, `pausing`, `paused`, `error`. `monitoring` means waiting for due work and does not certify correctness. One game is checked per delivery on `games-processing`. Execution counts require an unexpired checking/pausing lease. Source-change versions and internal lease identities are never returned publicly.
- Findings use `coverage` values `complete`, `partial`, `missing` and `quality` values `pass`, `fail`, `unchecked`. Each finding includes `game_id`, `date`, `home`, `away`, `checked_at`, `records`, `issue_count`, bounded `issues`/`unchecked` explanations, `blocked`, `repairable` and `check_version=1`. Blocked identifies missing/unverified Tier One prerequisites, not a failed processing job. Zero expected exposure/attempts can be legitimate. Unassessed games have no finding and never imply missing source rows or zero errors.
- Shared Pregame adds `tier_two` with `available`, safe `message`, `total`, `complete_games`, `latest_assessed_at`, four keyed `facts`, per-season `facts`, and keyed `monitors`. Fact summaries include `assessed`, `unassessed`, `complete`, `pass`, `fail`, `missing`, `partial`, `unchecked`, `coverage_pct`, `confirmed_pct`, `latest_date`, `last_checked_at`. Both percentages use the full eligible inventory, rounded down to one decimal; unavailable/empty/unassessed populations remain null. UI Errors % is `fail / total * 100`, not the complement of confirmation.
- `GET /admin/nhl-game-imports/facts` accepts required `season` and `fact_type`, optional `filter` (`all`, `issues`, `missing`, `partial`, `quality`, `unchecked`) and positive `page`. It returns saved `games`, `page`, `last_page`, matching `total` and selected-dataset `summary`; pages hold 20 games. Reads never dispatch or rebuild. `PUT .../monitor` requires `enabled` and applies the selected dataset to the validated inventory seasons. `POST .../repair` additionally requires `game_id`, matching `checked_at` and accepted `confirmed`.
- Focused prerequisite mode on that GET uses boolean `resolve_prerequisite=true`, required `season` and inventory-scoped `game_id`; no `fact_type` is needed in this mode. Response: `game_id`, nullable pilot `run_id`, nullable `original_error`, and ten `checks` with `tier`, `dataset`, `game_id`, nullable `coverage`, nullable `quality`, nullable `checked_at`, `verified`, `stale`, and at most five saved `issues`. No private readiness/claim data is returned. The UI resolution status is `attention`, `ready` or `unknown`; these are display-only classifications, not persisted task states. False/absent mode preserves normal `fact_type` requirements.
- Repairs use `queued`, `running`, `completed`, `failed`, `cancelled` states and retain game/dataset, immutable repair ID, safe messages/errors and update timestamp. Pause cancels an automatic repair before it invokes builders; claimed work can finish. Related on-ice/units/individual-summary repairs coalesce per game. Failed or unchanged repairs retain a fifteen-minute cooldown. Internal monitor IDs stay out of summaries and inspector payloads. Job completion does not certify quality and does not trigger a pregame rebuild.

## Tier 1 NHL source health

- Continuous source monitoring persists in `nhl_tier_one_source_monitors`, uniquely keyed by `source`, `season_id`, `game_type`. `is_enabled` remains true until paused. `status` values: `queued`, `checking`, `monitoring`, `pausing`, `paused`, `error`. Checking/pausing count an executing worker only with an unexpired execution lease. Monitoring means enabled and waiting for its next bounded check, not a quality pass. Errors retain findings and retry with bounded backoff while enabled.
- `PUT /admin/nhl-game-imports/sources/monitor` accepts the existing `season`, `game_type`, `source`, required boolean `enabled`, and optional `workspace` / `all_seasons` booleans. `all_seasons=true` requires validated workspace scope; standalone and drawer controls otherwise affect only the selected season. Returns `message` and six keyed `monitors`. GET source health and shared `tier_one` include the same monitor summary for their respective scopes. Absent schema returns `available=false` summaries; control writes return 409 with a migration instruction.
- Each monitor summary includes `available`, `enabled` (any selected scope), `all_enabled`, `status`, `workers`, `processed`/`total` (games outside the immediately due set and full eligible inventory), `last_checked_at`, `last_full_checked_at`, `current_game_id`, `current_game_date`, `worker_host`, `worker_pid`, `heartbeat_at`, and `error`. `by_season` maps each requested season ID to read-only `available`, `enabled`, `status`, `workers`, `processed`, `total`, check dates, current game/date, worker host/PID and error. Missing settings yield paused defaults without creating rows. Only checking execution exposes worker ownership. Failed or abandoned delivery recovery preserves progress. `pending_games` maps game IDs to change tokens; leases and tokens are internal and never exposed.
- `MonitorNhlTierOneSourceJob` uses `games-processing`; the existing minute scheduler dispatches due monitors. At most one admitted checker per source spans all seasons. Ten-game pages yield between deliveries. Verified games wait for targeted work or their single seven-day follow-up. Monitoring is independent of model-specific pregame worker allocations.
- Enabled monitors continue due pages promptly. Failed or incomplete games retry independently after fifteen minutes. The `monitoring` UI label is `Monitoring — waiting`, never a claim of quality. Checks stay provider-free; enabled monitors can separately admit the canonical source repair jobs for schedule/PBP/boxscore/shifts. Source-scoped automatic admission/execution guards limit concurrency, and each game cools down for fifteen minutes before another attempt. Reference repairs remain in their existing maintenance workflows.
- Source monitor summaries add nullable `automatic_repair` with `game_id`, `source`, `status`, `updated_at`, optional `message` and `error`, limited to the requested source/season monitor scope. The internal `monitor_id` is retained only in repair state and jobs. Automatic repairs cancelled before import by Pause use repair status `cancelled`; manual repair requests retain existing behavior. Existing jobs without a monitor ID remain compatible. No new database field is introduced.
- Source findings now retain their own `checked_at`; source summaries add `assessed`, `unassessed`, `last_checked_at`. Single-source publication does not create findings for other sources. `complete_games` and fully assessed game counts require all six source findings; percentage denominators retain the full selected population. Last one-off full-assessment `checked_at` remains distinct from individual source and monitor timestamps. Legacy full publication and source pages merge newest source evidence under the same stable key.

- Shared Pregame adds `tier_one`: `total`, `assessed`, `unassessed`, `complete_games`, `coverage_pct`, oldest full-assessment `checked_at`, `latest_assessed_at`, six `sources`, and per-season evidence summaries. Each source adds full inventory `total`, `assessed`, `unassessed` while retaining coverage and quality counts. `coverage_pct` remains known-complete source records divided by the full shared population and is displayed as percent complete. Source `confirmed_pct` is quality-pass games divided by that same full population, not the assessed subset; both are rounded down to one decimal. A complete source can be failed or unchecked and therefore not quality-confirmed. Per-season source summaries use their own season denominator. No assessed games or unavailable/empty scope yields null, never invented zero or full coverage. Missing cache rows are unassessed rather than missing sources. The parent `tier_one.coverage_pct` remains all-required-source completeness. Unavailable Tier One reads may return `available=false` and a safe `message` without failing the shared header.
- Source GET/assess requests accept optional `workspace` boolean. When true, the selected season must belong to the published shared regular-season inventory and game type must be 2; unavailable or changed scope returns 409. Scoped GET adds `inventory_total`, `assessed_games` and filters findings plus their aggregates to that inventory. Assessment still prepares the reusable full season source evidence. Default standalone behavior is unchanged. The private Pregame `tier_one_inventory` manifest is not exposed in the HTTP payload. Existing v5 health cache identity is retained.

- Scope request fields are `season` (consecutive eight-digit season ID), `game_type` (1, 2, 3), optional `source`, `filter`, `page`. Source keys are `schedule`, `pbp`, `boxscore`, `shifts`, `players`, `arenas`. Findings filters are `all`, `issues`, `missing`, `partial`, `quality`, `unchecked`; page size is 20. This is an admin-only contract, not the partner prediction API.
- Shift-source `details.unused_goalie_appearances` is keyed by NHL player ID. Entries retain `nhl_player_id`, `report_url`, `boxscore_toi_seconds`, `report_toi_seconds`, `checked_at` and reason `unused_goalie_one_second_boxscore`. `details.unused_goalie_evidence` binds those entries to current saved source values. Tier 1 shift results expose valid entries as `reconciliations`; stale evidence exposes none and restores the missing-interval finding. This is corroborated provider disagreement, not replacement boxscore or shift data.
- Assessment uses stable shared database-cache keys `nhl-tier-one-health:{season}:{game_type}`. Published fields are `id`, `checked_at`, `summary`, and compact game `rows`. Separate `:checkpoint` stores frozen IDs, committed cursor and provisional rows; `:state` stores operational progress. New versions must retain compatible published evidence instead of blanking the view by changing cache-key identity. Source statuses and import stage records retain their existing meanings.
- Source `coverage` states are `complete` (required structural evidence exists), `partial` (some structural evidence is missing/invalid), `missing` (no records observed). Quality states are `pass`, `fail`, `unchecked`. No source records or no accepted PBP verification proof is unchecked; known consistency failures are fail. Coverage and quality are separate axes. A completed import attempt does not imply either one passed. Source completeness is relative to stored games and cannot certify undiscovered schedule dates.
- Each source summary exposes `total`, `complete`, `coverage_pct`, `confirmed_pct`, `partial`, `missing`, `pass`, `fail`, `unchecked`, `partial_days`, `missing_days`, `latest_date`, `last_record_update`. Record completeness uses complete/total and quality confirmation uses pass/total, rounded down to one decimal; no assessed or eligible games yields null. Distinct date counts may overlap. Game rows include game/date/team identity, `checked_at`, per-source record counts, findings, unchecked explanations and stored provider-check evidence. Provider outages do not erase usable source records.
- Assessment states are `queued`, `running`, `completed`, `failed`. Responses expose `assessment_id`, last full `checked_at`, `summary`, operational `assessment`, paginated `games`, `page`, `last_page`, `total`, and available `seasons`. Assessment progress is `processed` of frozen `total`; absence is unassessed. After five minutes without progress, `stalled=true` permits explicit resume. Failed/abandoned checkpoints resume by default; `restart=true` explicitly starts a fresh selection while retaining the last published assessment and rejects replacement of fresh active work.
- Confirmed repair request requires scope, `assessment_id`, `game_id`, `source`, `confirmed=true`. Repairable keys are `schedule`, `pbp`, `boxscore`, `shifts`; reference gaps retain their maintenance guidance. Immutable repair state is stored under `nhl-tier-one-repair:{game_id}`, with `id`, `source`, game identity, `status`, `updated_at` and optional safe `error`/`message`. States are queued/running/completed/failed; after fifteen minutes without a state update, stalled work may be explicitly retried. Stale assessment identity returns 409; invalid game/source finding returns 422; active canonical import stage returns 409.
- Both assessment and source repair deliveries run on `games-processing`. An assessment delivery checks at most ten games; no OS worker count is inferred from progress. Repair middleware shares `nhl-game-import:{game_id}` with existing imports/live PBP. No new Full run, model build, pregame build or prediction is dispatched by this manager. Existing importer side effects remain authoritative, including ordinary PBP reconciliation's shot-fact work.

## Pregame health summaries

- `pregameActivity.worker_fleet` exposes `available`, nullable `capacity`, `busy`, `idle`, `unknown`, `paused`, optional `reconciling`, bounded `workers`, `queues`, `truncated` and ISO `observed_at`. Capacity is live Horizon process count; busy and idle are observations, unknown is unmatched capacity. Paused counts do not grant available capacity. Reconciling means observed process counts exceed the latest supervisor count. Unavailable reads do not mean zero workers.
- Fleet process `state` is `busy` or `idle`; a retained frontend row becomes presentation-only Last observed during an outage. Records contain host/PID identity, connection, assigned queue list, current job class/UUID, allowlisted workstream task identity and observation/start/expiry timestamps. Scoped enrichment may add task, game/date, tier, pool and progress. Idle records expire after 45 seconds; busy records use bounded job timeout plus grace. Fleet reads are capped at 300 processes and 200 supervisors, retaining unobserved capacity when truncated.
- Fleet queue groups expose connection/queue identity, reported process capacity, paused count, observed busy/idle and unknown counts plus nullable `ready`, `delayed` and `reserved` job counts. Ready counts read list length; delayed/reserved counts read sorted-set cardinality. Reserved is not executing. Multi-queue groups share their process pool; overlapping queue depths must not be added as independent global backlog totals. Task allocations and waiting dependency inventory remain their existing workstream contract.

- `health_snapshot.available` describes a published full audit, independently of maintenance and actual completeness. `status` values are `pending`, `queued`, `building`, `available`, `failed`. A retained available summary can coexist with a queued/building/failed replacement. `checked_at` is the published assessment time; refresh reads never advance it. `message` is a safe initial-preparation failure explanation and `refresh_url` is an explicit super-admin action.
- `pregameActivity.source_id` binds live `run`, worker, task, automation and allocation metadata to the same historical pilot as the cached summary. It never replaces statistical health. Live-only unavailable detail counts remain null rather than triggering a historical/source-repair scan.
- Health summary cache identity version `v5` includes both explicit source IDs and season definitions, context version and source-audit version. Internal checkpoints use `observation_version=1`, the hygiene version, ordered game IDs, scan offset, observed game identities, accumulated layer evidence and an input epoch; they are not public completeness percentages. Partial audits never replace published health. The next background assessment populates the new layer contract; GET never starts it.

- Per-game health observations use `:observation-v1:{game_id}` on the existing summary cache key, with a fingerprint and compact additive contribution, retained for 14 days. Each delivery audits at most one uncached game or reuses up to 25 unchanged observations. Dirty game identities and input tokens are coalesced for 14 days; an input epoch fences reconciliation and final publication. Diagnostic samples are capped at 12 in each of hygiene, global reasons and layer reasons per game; full numeric counts remain intact.
- Game-repair responses add nullable `pregame`: `run_id`, `state`, `run_status`, `recovering`, `references_ready`, `progress`. `awaiting_assessment` is a presentation state for a nominally complete record without current saved completion evidence; it is not a persisted task state. Source-only repairs return null. Recovery `league.progress` has `stage` (`histories`, `finalizing`), `entity` (`team`, `player`), `updated_at`, optional `after_id`, and finalization-only `completed`/`total` group counts. These are phase counts, not full-repair percentages. Safe repair activity also exposes `last_activity` and an exact prerequisite `reason`; private recovery and claim tokens remain excluded.
- Bounded `workstream_goals.repair_activity.tasks` adds `prerequisite_task_ids` (unfinished recorded date prerequisites for pending repaired-game reference tasks), nullable ISO UTC `last_activity_at` from the stored task update and nullable `progress_label` describing a date task's saved comparison population cursor without a fabricated denominator. Date prerequisites already `complete` or `blocked` do not prevent canonical reference admission and are omitted. Game activity adds `recovering` from saved source-recovery evidence. Task allocation, completed/total counters and observed worker identity remain distinct; task update time is not a claim of new statistical progress.

- Game Repairs presentation treats saved `status=passed` as completed source/fact verification, independently of `pregame.state`. It leaves the open source-repair count and appears in collapsed history as Source & fact checks passed. Pending context stays with its Tier 3 blocker; the UI does not clear it. Stopped source/fact attempts display a failed-check count and an inspection action. These labels do not introduce persisted lifecycle states or change retry admission.

## Vue leagues workspace

- Page-local section keys: `overview`, `matchup`, `draft`, `players`, `teams`, `cap`, `standings`, `activity`. The initial section is `teams`; these are navigation keys, not database lifecycle states. Matchup player read status values are `available`, `unavailable`; they are response states, not persisted records. Optional `source` is `fantrax` for provider period totals or `diq_calculated` for a read-only local comparison. Matchup roster tabs are `production` (default) and `projection`. The additive `projection` block uses `status` values `available`/`unavailable` and method `saved_game_predictions`. Each skater has actual/future/projected `g` and `sog`, nullable `remaining_games`, and per-game `forecasts` evidence with `nhl_game_id`, `revision_id`, ISO UTC `predicted_at`, frozen `days_away`, `g` and `sog`. `forecast_games` counts fully available game metrics; `missing_games` identifies absent/incomplete forecasts. Forecast status values are `ready`, `not_in_predicted_lineup`, `missing_prediction`, `missing_player_projection`, `invalid_prediction`; these are response-only states and add no persisted lifecycle values. Local player `points_complete` indicates supported scoring inputs and weights; null points are unavailable, not zero. `points_based` distinguishes provider points leagues from category leagues for FPts display.
- Internal request header `X-DIQ-Leagues-Workspace: 1` selects structured `drafting` responses from existing draft creation/settings endpoints. Callers without this header retain legacy `html`. Authorization and canonical draft identities are unchanged.

## Pregame workstream goals and tasks

- Workspace progress `replaceable_outdated_repair` is true only for an authored manual area repair in queued/running/pausing/paused/failed state whose source-repair/audit capability is obsolete. Current autonomous maintenance is not obsolete merely because source imports are disabled. This is an action eligibility flag, not a run lifecycle status.
- POST `/admin/nhl-sat-models/pregame/replace` requires positive integer `run_id` and accepted `confirmed`. Successful replacement stores `options.replaces_run_id` before dispatch and returns it in progress. A repeated accepted predecessor request returns its existing latest replacement; a different current run or current-capability predecessor returns conflict. Stored run lifecycle vocabulary is unchanged.

- `options.source_audit_version=2` enables evidence-bearing actual-game source coverage checks for new explicit pilot repairs; Version 1 and null/absent retain older-run behavior; existing authored repairs require explicit confirmed replacement to adopt version 2. Scope is model Train/Test regular-season completed games, narrowed by explicit game IDs/date bounds when present. This operational audit does not change statistical formulas or production model selection.
- Run-game `readiness.source_diagnostics` is an array of `{code, detail, affected_records, evidence}`. Codes: `boxscore_participants`, `shot_facts`, `shot_strength`, `goalie_strength`, `strength_exposure`, `missing_shifts`, `strength_mismatch`, `source_assessment`. `source_assessment` also labels older blocked rows without persisted diagnostic evidence. Evidence holds source game player/event/team identities and observed values; each cause retains the first five record samples per game and its full record count.
- `readiness.source_repair.original_diagnostics` preserves pre-repair findings; `verified` and `verified_at` record the post-import source audit. Full import completion is not source verification or context completion. Failed provider/source verification retains a blocked game and its current findings.
- Workspace `diagnoses` groups these findings by code with affected source game IDs, evidence, canonical repair explanation and current run identity. POST repair accepts `issue_code` and required `run_id`, derives the exact game scope from persisted findings and rejects stale, active or mixed scopes. `options.diagnosis_run_id` retains the assessed predecessor and is rechecked under the shared admission lock. Read requests never audit raw events, import or repair data. Actions use the existing per-source-game Full import, followed by verification and context maintenance; they are not a new importer.
- Run-game `readiness.incomplete_player_ids` contains unique NHL player identities whose saved recent strength windows have missing evidence. Train/venue Train/opponent Train use canonical complete-appearance samples and do not create this recent-window warning. Existing `usable_games` and `individual_missing_games` remain the statistical sample evidence.
- Workspace `data_health` describes saved current-version shared source regular-season completed-game data, independently of any maintenance selection. `eligible_games`, `complete_games`, `incomplete_games` and `unverified_games` partition that population. `fully_complete_pct` is unavailable when any game is unverified or the population is empty; `confirmed_complete_pct` is the proven-complete fraction of all eligible games, with unknown games explicitly retained outside its numerator.
- `data_health.complete_through` is the last consecutive game date before any incomplete or unverified date. `latest_context_date` is the newest scheduled game date with both actual-team identities represented by current-version snapshots at a matching cutoff across the shared sources, regardless of game status, game type, date or configured season. It can include upcoming games and lie after gaps. Completeness denominators remain completed regular-season games. `incomplete_days` counts distinct dates with known incomplete games; `unverified_days` counts other dates containing unverified games. Days with no eligible games are excluded. `latest_results_included` stays null until stored evidence records that boundary; source cutoffs and write timestamps are not substitutes.
- Saved-data confirmation requires actual team coverage, positive-TOI participants' player snapshots, normalized metric presence, and matching snapshot-owner complete comparison checkpoints from the current source audit. Recorded incomplete windows/source diagnostics disqualify confirmation. Source-invalidated dates remain unverified until refreshed. A new empty or unrelated maintenance run never erases a snapshot owner's quality warnings or certifies older unassessed data.
- Workspace progress `rebuilt_pct` measures completed snapshots divided by selected games; completed empty selections are 100 with zero rebuilt. `blocked` aliases current terminal source exclusions, `unfinished` is selected minus assessed terminal outcomes, and `incomplete_games` counts run-game rows with recent-window quality warnings. Existing `progress_pct` remains terminal assessment percentage for compatibility and is labelled assessed in Vue. Neither percentage certifies every metric.
- Workspace `incomplete_contexts` returns up to 50 affected game IDs, dates and player ID lists; `incomplete_contexts_truncated` discloses additional rows. The existing inspector provides actual windows, nulls and sample counts; reads cannot dispatch repairs.

- Explicit admin repairs set `options.repair_sources=true`; automatic source invalidation repairs leave it false. `options.source_repairs_complete=true` closes the source-import phase before task seeding. This is operational control metadata, not a statistical definition.
- `nhl_pregame_context_run_games.readiness.source_repair.import_run_id` links the game's independently owned discovery/Full run; `dispatched_at` records successful queue publication and optional `error` records a source-completion disagreement. An interrupted publication can replay the same child before this timestamp exists. Child import payload stores `pregame_repair_run_id`, `pregame_repair_game_id`, and canonical `auto_process=true`.
- Workspace `source_repairs` rows expose `game_id`, `date`, `matchup`, `import_run_id`, `state`, `imported`, `error`, `completed_stages`, `total_stages`, and `current_stage`. States are `queued`, `discovering`, `importing`, `building_context`, `repaired`, `failed`, `paused`. Imported means Full post-processing completed, not that context is complete. Historical prerequisites may delay context admission. A failed retry submits `game_id` to the existing pilot repair endpoint and is accepted only after the latest repair settles.
- Explicit shared Game Repairs persist `nhl_game_import_runs.payload.game_repair`: `status` (`waiting_import`, `queued`, `checking`, `passed`, `attention`, `failed`), integer next-check `cursor`, bounded `requests` (dataset, optional canonical player/name, NHL event and reason), `checks` (tier, dataset, pass boolean, check timestamp and bounded issues), optional `current_dataset`, `dispatched_at`, `checked_at`, and safe `error`. These operational fields are independent of the import lifecycle and do not certify pregame snapshots.
- `GET /admin/nhl-game-imports/facts/game-repairs` returns `games`: latest repair per game, bounded to fifty, with game/season/date/matchup, import ID, stage counts/current stage, imported flag and the saved requests/checks/error. Before Full completion, `status` uses the existing import lifecycle; discovery-only completion maps to `attention`. After Full completion, it uses the verification status above. UI labels `passed` as Checks passed and `attention`/`failed` as Needs attention. Tier One/Tier Two passing counts remain distinct from import-stage completion.
- For a stopped verification with newer passing evidence, this read can return `status=passed`, the current `checks`, their latest `checked_at` and `error=null`. The saved repair retains its original findings. Execution errors remain visible.
- `POST /admin/nhl-game-imports/facts/reimport` accepts `season`, `fact_type`, `game_id`, explicit `confirmed`, optional canonical `player_id`, same-game NHL `event_id` and bounded display-only `reason`. Response includes `import_run_id` and a toast message. It coalesces an active game repair; terminal verification permits another explicit import. It does not accept arbitrary source URLs, table names, models or prediction settings.
- `POST /admin/nhl-game-imports/facts/auto-repair` accepts the same validated identity/confirmation fields, without a caller-selected repair pathway. New requests persist `action=repair` and `payload.game_repair.automatic=true`; existing active game repairs are reused. Workers assess first and select existing source-specific or derived-only repairs. Legacy `/reimport` and `/repair` retain their explicit operation contracts.
- Automatic Game Repairs add `phase` (`assessment`, `deciding`, `source_repair`, `fact_repair`), `status=waiting`, integer `check_cycle` (default zero), ordered `actions` (`tier`, `dataset`, native repair `id`), bounded per-request `attempted` keys and optional `pending_repair`. Related game-summary/on-ice/unit repairs share an attempt key. A new assessment cycle clears the prior round's checks and advances `check_cycle`; it never reuses those checks as new verification. Individual check results retain native `repairable` evidence; unrelated reference failures cannot authorize a blocked fact rebuild. `admission_rechecks` permits at most two fresh assessments for concurrent admission conflicts, retaining the native guards. `waiting` means an admitted native repair is queued/running; it does not assert an executing OS worker. The saved repair status remains independent of the native import lifecycle.
- Shared repair rows add `automatic`, `phase` and `actions`. Automatic rows show Repair plus the chosen work rather than a fictitious Full import or stage count. `passed` requires all fresh Tier One/Tier Two checks; reference-data blockers, unchanged findings, missing native checkpoints and failed child work retain `attention`. The existing shared list remains bounded to fifty latest games, independent of the open drawer.
- Game-import status query `show_single_games` accepts boolean values. Its unspecified API default is true for compatibility; the Vue Recent Orchestrations checkbox defaults unchecked and explicitly sends false. A known one-game selection is hidden regardless of date count; unknown counts remain visible. Filtering precedes pagination and does not alter `has_active_runs`.

- Goal areas: `players`, `teams`, `goalies`, `league`, `rankings`, `travel`. New area `worker_limit` values are integers 0–25, with a combined maximum 25 per pilot. Zero prevents new claims for that area; existing claimed pages finish.
- Goal statuses: `unassessed`, `assessing`, `queued`, `working`, `waiting`, `paused`, `blocked`, `complete`, `outdated`, `stopped`. The UI displays `complete` as Idle — goal satisfied. `waiting` identifies unmet dependencies; `unassessed` never implies verified health.
- Task states: `pending`, `claimed` (queued delivery), `working` (started execution with live lease), `complete`, `blocked` (source/dependency unavailable), `failed`, `stopped`. Task kinds: `game`, `date`, `cleanup`, `reference` (isolated league populations for one verified source-repaired game). Completed statistical pages remain separate from these operational states.
- Run-game `readiness.source_recovery` retains `token` (source-mutation retry identity), `pending`, `references_ready`, `excluded_at_seed` (permanent original date-population fence), `original_error`, `verified_at`, optional `completed_at`, and `league` (`cursor`, `entity_cursor`, `seconds`). Original source diagnostics and the excluded count remain until recovered context and comparisons commit; date-level population checkpoints are unchanged. This metadata uses existing operational storage and does not alter statistical windows or prediction inputs.
- Run `options.workstream_pipeline=true` opts a new repair into area scheduling. `workstream_seeded` certifies the idempotent task inventory. `workstream_inventory_failed` prevents blind resume of missing task records. The coordinator removes this flag only for the exact falsely reported inventory-count failure after revalidating five tasks per game, two per saved run-day and all admitted references, with no failed/stopped tasks or games. This does not resume paused/stopped work or clear genuine calculation failures. Existing `pipeline_version` and context version remain unchanged.
- `options.source_dirty_from` bounds source-invalidated target cutoffs. `goal_generations` freezes each area's source generation for that run; completion clears dirty markers only when generations still match. A goal's `scope_hash` identifies its model-defined Train/Test selection and context version, excluding allocation settings.
- Task delivery attempts allow up to three expired/timeout recoveries at the same committed checkpoint. Queued claims have a 30-minute lease; execution renews to 420 seconds for the existing 300-second bounded job. Explicit errors fail visibly. These limits do not authorize worker operations.
- Workspace `workstream_goals.available` indicates schema availability; `areas` has six entries. Each exposes goal, enrolment, limit, state, task counts, completed/remaining totals, current workers and bounded source/task blockers. `legacy_active` marks unchanged legacy work that currently owns admission. At most 25 started worker records and 50 blockers per area are returned; `blockers_truncated` marks omitted blockers. Claim tokens and serialized inputs are never exposed.
- Workspace `workstream_goals.repair_activity` is read-only current-run metadata: `available`, `run_id`, `run_status`, safe `run_reason`, `games`, `tasks`, and `truncated`. It includes at most 100 blocked/failed/recovered games and 1,000 related component/reference/date/cleanup task records. Games expose `game_id`, `game_date`, `state`, `reason`, and `context_saved` (both snapshot and comparison timestamps exist). Tasks expose `task_id`, `area`, `kind`, nullable `game_id`, `game_date`, `state`, `reason`, `worker_limit`, `completed`, nullable `total`; no lease tokens or raw readiness metadata. A selected repair remains visible through quiet refresh after its blocker clears. Display states are Running, Queued, Blocked, Paused, Pausing, Stopped, Finished, Waiting, or Unavailable; they do not add persisted states or grant queue authority. A saved checkpoint alone never grants Running; pending pages stay Queued until matching execution is observed.

## SAT Pregame shared workspace

- Pilot selector: `config/nhl-pregame.php` key `workspace_model_name`, initially `Sep2026`. Match normalized name and SAT training family/stage; exactly one base match is required, independent of Train/Test roles. `workspace_supplemental_model_name` is `sat_v2`; exactly one named match supplements the base, with no newest/default substitution.
- `nhl_model_runs.run_config.pregame_workspace`: integer `league` and `context` claim limits, each 1–25 with combined maximum 25. Configured limits apply only to the approved pilot. Active maintenance run `options.workspace_concurrency` marks that pilot run as opted in; it is not a physical worker count.
- Workspace `health`: `recorded` (eligible shared facts passed the persisted checks), `attention` (incomplete shared games), `incomplete` (unverified shared games or no team evidence), `unavailable` (base missing or ambiguous). These distinguish stored-data quality from source maintenance history; metric presence alone does not certify every value.
- Workspace claim `state`: `claimed` (queued or executing under a durable claim), `expired` (claim expired). Workstream `state` reuses context-run statuses, with `no_run` when no maintenance exists and `waiting` when context is waiting for league references. Finished stage counts remain completed even if another stage fails.
- Workstream keys: `players`, `teams`, `goalies`, `league`, `rankings`, `travel`. Legacy processing pools are `league` and `context`; the latter is shared across the other workstreams. Enrolled goal runs instead use the area task allocation defined above.
- Workspace run `processed`: successful `completed` plus `excluded` plus `failed` games. `progress_pct` is their share of selected `total` games, rounded to one decimal and capped at 100. It is null before a nonempty selection is known; a completed empty selection is 100 with zero updated games. This is processing progress, not data completeness or successful coverage.
- Workspace `worker_activity.available`: whether shared execution telemetry was read successfully. An available empty `workers` list means no executions were observed, not that no work is queued. `truncated` marks a list bounded to 200 observations; `observed_at` timestamps the read.
- Observed worker `state`: `running` (start observed, no finish observed, within the declared timeout plus grace); `unconfirmed` (deadline passed, awaiting bounded pruning). The frontend uses `unknown` for retained observations after telemetry read failure. These are presentation states, not persisted pregame run or queue reservation statuses.
- Pregame run `options.trigger`: `manual_repair` identifies the explicit pilot Train-and-Test missing-context repair. It uses `only_missing=true` and `source_preflight=true`; ordinary `manual_update` remains Test/prediction-season only.
- Repair `options.source_blocked_days`: nonnegative count of dates where every selected game failed source preflight. Their existing day stages are terminal `complete` for accounting, meaning skipped rather than calculated; the UI must disclose the count. Existing game rows remain `blocked`.
- Repair game `readiness.source_blockers`: array of source-presence failure descriptions; `last_error` provides the joined readable reason. It does not certify complete on-ice or shot data. Workspace `blocked_games` returns at most 100 latest-run game/date/reason rows; `blocked_games_truncated` labels additional rows.
- Workspace coverage `scope`: `Season`, independent of model Train/Test roles. `maintenance_model_id` identifies the existing source workflow for that season. `season_label` formats the season ID for display; `missing` is completed games minus games with both team snapshots, floored at zero. Overlapping membership retains one coverage row, not duplicate missing games.
- Worker activity `pool`: `league`, `context`, `coordination`, or `sources`, classified from the observed job. Optional `work_progress` is null without a matching live checkpoint. Context progress reports completed plus excluded games, total selected games on that date, percentage and a readable label. League progress reports `completed_populations`, opaque `entity_cursor`, `finalizing`, a readable label and null percentage; a finalization sentinel becomes null cursor, never a count. Source observations do not fabricate stage percentages.
- Frontend pool activity states: `idle`, `queued`, `working`, `blocked`, `paused`, `pausing`, `unknown`. Observed running execution takes precedence; claims alone do not imply working. Finished stage counters do not imply active work. These presentation states do not replace stored run/day lifecycle values.

### Shared Pregame inventory and inspection

- Health cache identity `sat-pregame-health:v5` includes both explicit source IDs, historical season definitions, source seasons, context version and source-audit version. Existing shared cache/checkpoint publication remains unchanged.
- `inventory`: `label` = `Shared Pregame facts`, `primary_source_id`, `read_only_union=true`, `latest_saved_date` and `sources`. Source `role` is `base` or `supplement`; `available` records resolution; `team_snapshots` and `player_snapshots` count contributed deduplicated snapshot identities, not individual supplemented metric fields. Unknown counts remain null.
- `inventory_activity` contains source ID/name plus the existing worker activity contract per source. Allocations, run controls, legacy claims and repairs remain Sep2026-owned unless an explicit source's existing model actions are selected.
- `data_health.scope` = `Shared Pregame facts · completed regular-season games`. `reasons` maps `team_context`, `player_context`, `metric_presence`, `source_warning`, `verification`, `source_outdated` to `games` and at most ten `samples` (`game_id`, `date`, `source_model_ids`). A game may have multiple reasons. Sample limits do not change total counts.
- Inspector `source_model_id` retains the base ID for compatibility; `source_models` lists explicit source identities; each returned context retains its original `model_run_id`. Each metric adds `source_model_id`, `source_cutoff_at`, `window_definition_key`, `window_season_ids` while retaining its actual parent foreign key. Historical window definition keys identify sorted season sets; rolling windows use `rolling` and null season IDs. Different cutoffs remain separate; null cutoffs never merge across sources.
- Inspector precedence is non-null base, then non-null supplement, then available null. Base zero is valid. Differently defined historical periods remain separate. An individual supplemented row does not certify full-window completeness.


### Layered Pregame health

- `data_health.layers` keys are `sources`, `inputs`, `calculated`, `stored`. `data_health.completeness` aliases `stored` for compatibility and the headline. Each layer reports `eligible_games`, `complete_games`, `partial_games`, `missing_games`, `unknown_games`, `complete_pct`, `incomplete_days`, `partial_days`, `missing_days`, `unknown_days`, `complete_through`, `latest_context_date` and `reasons`. The four game states partition the completed regular-season population. Complete means that layer's persisted checks passed; partial means known gaps; missing means no layer records were observed; unknown means required evidence cannot establish readiness. Input absence is unknown, not a fresh proof of missing raw history.
- `complete_pct` is complete divided by eligible, rounded down to one decimal; an empty population is null. Each status-day count counts distinct dates independently; a mixed date may appear in multiple counts. `incomplete_days` retains the partial/missing union. Unknown days also stop `complete_through`. Latest dates identify evidence presence across all statuses, not complete data through that date. Missing fields remain unknown rather than zero.
- Source reason `source_presence` contains absent `boxscores`, `play_by_play`, `shifts`, `shot_facts`, `on_ice`; canonical source integrity codes above remain unchanged. Input reasons are `history_sources`, `input_evidence`. Calculated reasons are `metric_rows`, `metric_values`, `comparisons`, `comparison_evidence`, `calculation_context`. Stored reasons are `team_context`, `player_context`, `goalie_context`, `metric_rows`, `participant_evidence`. Each has affected `games` and at most ten samples per state. Samples retain game/date/layer/source IDs and up to six evidence details. One game can have several causes.
- Required stored dimensions match `NhlPregameContextBuilder::storedMetricShape()`, including schedule rows. Row presence is independent of its value. A legitimate null from empty history or zero exposure is allowed. Recorded missing-history markers affect inputs and calculations, not stored coverage. Null otherwise calculable values affect calculations only. Numeric sampled metrics without recorded league reference proof are unknown; partly recorded invalid rank/reference/delta evidence is a calculated gap. A zero league average permits a null percentage difference. Legacy audit metadata remains separate.
- Health-summary audit deliveries assess at most ten games and keep both completeness and verification accumulators in their existing cache checkpoint. No partial summary is published.
- POST workspace repair accepts an exclusive scope: `data_game_id`, `data_source_id`, `health_checked_at`, optional `data_layer` (the four keys above, default `stored`). Admission validates the displayed layer finding, assessment timestamp and explicit source. For `sources`, an existing active single-game import is reused or a canonical discovery is queued with `auto_process=true`, `pregame_repair_game_id` and `pregame_health_source_model_id`; response includes `source_import_id`. This is an independent import, not a new parent context run. Other layers retain trigger `manual_completeness_repair`, selecting exactly that completed game's source-owned context with `only_missing=false` and its source Train definition. Existing fences remain unchanged; rebuilding target context alone does not import its missing historical sources.
- Live `layer_activity` reports `available`, `workers`, and `shared` for context-backed layers. `sources` uses its own bounded import observations with pool `sources`; inputs/calculated/stored can show the same context delivery and must not be summed. Source observations follow existing running/unconfirmed expiry semantics. `source_imports` exposes the latest 20 linked repairs among the latest 200 import records, with game/run identity, existing status, queued jobs, dates and safe error. The list is bounded recent history, not every historical repair.

## Pregame comparison progress

- `nhl_pregame_context_run_games.readiness.comparison_progress.version`: `1` identifies resumable comparison pages.
- `comparison_progress.completed_types`: unique list containing `team` and/or `player`, identifying fully committed comparison populations.
- `comparison_progress.after_metric_ids`: maps those same entity types to nonnegative integer metric-row cursors. A cursor is committed in the same transaction as its page's comparison values; missing progress starts at zero. Existing unrelated readiness keys remain unchanged.

## Webhook subscription inventory

- `webhook_subscriptions.events`: currently supports `prediction.available`,
  displayed as New Prediction Available. Successful canonical operational prediction publication emits this delivery event.
- `webhook_subscriptions.is_enabled`: boolean, default `false`. The UI labels
  values Enabled/Disabled; enabled subscriptions with an active NHL-read API client receive new prediction notifications.

## Prediction webhook delivery

- `webhook_deliveries.transport`: `json` for signed public event JSON; `discord` for native incoming Discord webhook embeds.
- `webhook_deliveries.status`: `pending` (staged), `delivering` (leased HTTP attempt), `retrying` (temporary failure or recovered abandoned claim), `delivered` (accepted; Discord confirms a message ID), `failed` (permanent rejection or exhausted attempts), `cancelled` (subscription disabled, changed or revoked).
- `webhook_deliveries.event` reuses `webhook_subscriptions.events`; `event_id` is the stable delivery identity across retries.

## Custom prediction defensive history

- Defensive allowance source: `team_recent`, `team_train`, `league_train`, in fallback order. The adopted PP defense period starts at `team_train`.
- Player bucket `defense_allowance_source` identifies the chosen opponent allowance. `defense_reference_sources` maps these same sources to their fractional contributions to the player's historical reference, weighted by exposure and offensive source rates. Missing provenance on externally prepared calculator inputs remains null/empty.
- Custom prediction input `context_source`: `saved_model_snapshot` for saved exact-game inputs and Test replay; `transient_prior_results` for requested-date contexts calculated without persistence; `latest_available_model_snapshot` for committed same-model latest-available fallback on any operational date; `prior_results_fallback` when usable personal saved evidence is absent. Operational metadata `context_mode` is `exact_game`, `latest_available` or `mixed` for a slate using both. Prepared input `context_source_date` is the oldest reused context date (or latest prior-result date when no snapshot is used); `context_refresh_needed` is a boolean requesting post-publication repair. These become `inputs.context.source_date` and `inputs.context.refresh_needed` in published payloads. Player `context_provenance.source` uses `saved_model_snapshot`, `latest_available_model_snapshot` or `prior_results_fallback`. `coefficients_transferred` records that the selected model's Train seasons differ from the frozen coefficient-reference seasons.

## Public NHL game detail

- Deferred `factors` section `preview_analysis` contains revision/context timestamps, curated team/contributor projections, historical value comparisons and descriptive insights. Its optional `prediction_revision_id` query selects only a successful canonical revision belonging to that game; overview `game.prediction.revision_id` identifies the displayed saved prediction.
- Public preview tab keys: `matchup` (default), `lineups`, `meetings`, `factors`; labels: Matchup, Lineups, Head-to-head, Factors. Matchup response `matchup_expected_pending` indicates background expected-rate preparation. Browser Matchup `prediction_drivers` is a curated nullable saved revision summary (`revision_id`, `predicted_at`, `teams.away/home`, `home_probability_schedule_change_points`); it cannot replace overview prediction fields. `form.scoring_trend` contains `games`, `season_games`, `norm_period` (`season_to_date` or `last_season`), `norm_games`, and `gf_gp`/`ga_gp`/`xgf_gp`/`xga_gp` objects with `value`, `norm`, `change_pct` (signed relative percent; null for missing/zero norm). Its values represent L5; legacy form rate fields remain season-scoped. `form.l5_gp/wins/losses/otl` represents the last five prior completed results; existing `l10_*` fields remain available. `form.pp_opps_allowed_gp` is season-to-date opponent PP opportunities divided by team GP; `form.h2h_*` covers the last ten completed cross-season meetings of the same game type. Prediction API `matchup` contains `through_date`, `head_to_head_limit`, `expected_pending`, and `away`/`home` identity plus `form`, using the same Matchup statistics. Factors contributor `points_per_game` is personal L10 PTS/GP; `PP G/GP` comparisons use personal PP goals divided by GP; comparison `recent` is L10 and `delta_pct` is the signed relative change from personal Train (null for unavailable/zero baseline).

- Public Matchup `form.l5_pp_pct`, `l5_pk_pct`, `l10_pp_pct` and `l10_pk_pct` are nullable 0–100 percentages over prior completed same-game-type windows, continuing into the immediately previous season. They are distinct from season `pp_pct`/`pk_pct` and current-season L5/L10 record fields.

- Public and newly frozen prediction Matchup `form.venue_records` contains `venue`
  (`home` or `away`, matching that team's scheduled role), `season_to_date`,
  `last_10`, and `last_5`. Each window contains integer `gp`, `wins`, `losses`
  (regulation/standard losses), and `otl` (recorded OT/SO losses). Select current-season
  prior completed games of the same game type and matching home/away role before
  limiting the window. Empty windows contain zeros with `gp=0`; browser records
  display unavailable. These additive fields do not replace overall or head-to-head records.

- Public game details `section`: `matchup`, `lineups`, `meetings`, `factors`, `summary`, `goals`, `boxscore`. Browser section `status`: `loading`, `ready`, `error`; a pending preparation response uses HTTP 202 with `status=preparing`.
- Public game detail `section`: `matchup`, `lineups`, `meetings`, `factors`, `summary`, `goals`, `boxscore`, `play_by_play`. These identify allowlisted deferred sections; `play_by_play` carries public plays and rink shot locations.
- Public game local tab: `summary`, `boxscore`, `play_by_play`, `shot_map`, `game_flow`. Shot map and game flow reuse the play-by-play detail; they are not new HTTP sections.
- Public game `mode`: `preview`, `live`, `recap`. These are presentation modes, not stored schedule states.
- Public Reverb channel: `nhl.games`; event: `nhl.game.updated`. Snapshot `changed` and `stale` are booleans; `sequence` increases per game.

## Operational game prediction history

- Admin tab key: `game-predictions`.
- Run status: `queued`, `running`, `completed`, `completed_with_errors`.
- Run-game status: `queued`, `running`, `completed`, `unavailable`, `failed`.
- Revision source: `api`, `admin`.
- Revision `is_canonical` distinguishes default matchup inputs from explicit source/model/goalie overrides. Market-only selections remain canonical.

## NHL dashboard editorial feeds

- Dashboard 5v5 line metric tab keys: `gf`, `corsi`, `cf_pct`, `shifts`, `toi_seconds`; labels: G, Corsi, CF%, Shifts, TOI.

- `NhlDashboardNews::feed` accepts `stories` or `videos`; the default is `stories`.
- Dashboard tabs are page-local display state and do not configure prediction engines.

## Admin engine game prediction snapshots

- Snapshot `version`: `1` (legacy single Engine), `2` (multi-Engine accordion workspace).
- Version 2 section `status`: `Waiting`, `Predicting`, `Calculated`, `Failed`, `Stopped`.
- `autosave_slot`: `1`, `2`, `3`, `4`; null denotes a named copy.
- Snapshot row `source`: `production`, `test`.
- Snapshot row `status`: `Waiting`, `Predicting`, `Calculated`, `Unavailable`, `Failed`, `Stopped`, `Skipped`.
- Snapshot row `pickedBy`: optional captured Engine name; required and nonempty for `Skipped` rows.
  A skipped row means an earlier Engine picked the game; it is not another prediction or a rejected pick.
- Snapshot sort `direction`: `1` ascending, `-1` descending.
- Snapshot sort `key`: `game`, `model`, `score`, `spread`, `skater`, `goalie`, `internal`, `presentation`, `qualified`.

## NHL next-game evaluation

- `inputs.predict_day.status`: `running`, `completed`, `failed`. The day selection stores date, strength, period, ordered game IDs, completed cursor, heartbeat, last error, and a rotating queue token. It does not change evaluation readiness or existing game forecast states.
- `inputs.predict_day.mode`: `day`, `simulation` (absent on older records means `day`). Simulation stores an inclusive end date in `date` and the earliest selected game's date in `start_date`; it reuses the same sequential coordinator and progress states.
- Run `status`: `queued`, `preparing`, `running`, `completed`, `failed`, `building`, `ready`.
  New outlook preparation uses `building` then `ready`; legacy comparisons retain their lifecycle.
- Run `inputs._work.stage`: `initialize`, `baselines`, `games`, `evaluate`, `outlook`.
  `_work.token` is an opaque rotating checkpoint token, not a queue job ID.
  `Stalled` is a UI label for active work with no recent activity, not a stored status.
- Work `state`: `pending`, `completed`, `excluded`.
- `version`: `next_game_buckets_v1` (legacy comparisons), `next_game_outlook_v1` (initial outlooks).
- Outlook `period`: `q1`, `q2`, `q3`, `q4`, `season`. Initial revision is `1`.
- Outlook provenance `method`: `model_projection_initial_v1`. Null metrics denote unavailable projections, not zero.
- `strength`: `all`, `ev`, `pp`, `pk`.
- Saved game forecast `status`: `queued`, `running`, `ready`, `comparing`, `compared`, `failed`.
  Active game work is queued/running/comparing; Ready means forecasts are frozen, not actuals scored.
- Game work `phase`: `forecast`, `compare`, `context`. Its opaque rotating `work_token` fences stale deliveries.
  Context enrichment proceeds to comparison for saved forecasts without recalculating projection values.
- Game inputs `context.version`: `1`–`5` (legacy), `6` (consistent reliable-bucket evidence); `context.role`: `skater`, `goalie`.
- Game lineup first entry `bucket_filter.version`: `1` (Train confidence >=0.50, inclusive, model-specific level-one keys). New prediction inputs record `bucket_filter_version = 1`; older original inputs are preserved.
- Game lineup first entry `evidence_version` and player `comparison.evidence_version`: `6` after refresh. An absent/older value requires refresh before Simulate may skip that game. Filtered Previous is stored under `inputs.context.previous`, separately from original prediction inputs.
- Game context `position`: `C`, `LW`, `RW`, `D`, `G`, `Unknown`. Source L/R normalize to LW/RW.
- Context windows: `train`, `venue_train`, `last_5`, `last_10`, `last_20`, `last_season`, `venue_last_season`, `opponent_last_10`, `current_quarter`.
  Team records also use `season` for the target season's completed games before the cutoff.
- Game forecast `period`: `q1`, `q2`, `q3`, `q4`, explicitly selected as the reference outlook.
- Game inputs `method`: `quarter_direction_l20_toi_v1`.
- Game inputs `toi_source`: `last_20`, `model_projection`, `unavailable`.
- Game `sat_direction`: `higher`, `lower`, `unchanged`, or null when comparison evidence is missing.
  Direction compares the forecast with the previous appearance's same-strength rate.
- `baseline_source`: `static_projection`, `training_history`, `unavailable`.
- Method: `baseline`, `last_season`, `recent_5`, `recent_10`, `recent_20`,
  `blend_5`, `blend_10`, `blend_20`. Blends are fixed equal-weight experiments.
- Frozen `participant_source`: `completed_game_summary`; identifies an observed-participant
  evaluation, not an advance lineup forecast.


## NHL SAT engine evaluation

- Stack `is_default`: the sole active stack for ordinary game predictions. `true` is unique;
  a default stack must contain at least one Engine.

- Run `kind`: `build` evaluates saved engine settings (displayed as **Test** in the engine UI); `discovery` automatically searches settings.
- Run `definition.automatic_search.strategy`: `coarse_to_fine_v1` uses a broad independent
  weight search and two bounded refinements. `stage` is 0 (broad), 1 (five-point refinement),
  or 2 (one-point refinement). Absent/null preserves legacy manual weight/gap behavior.
- New discoveries use `qualification_first_v1`: stage 0 predicts the fixed starting pair,
  stage 1 ranks its confidence/spread candidates, and stage 2 varies unspecified weights.
  `weight_stage` is -1 before weight search, then 0, 1, 2 for broad, five-point and one-point passes.
- Run `definition.constraints` stores optional `offense`, `defense`, `confidence_min`,
  `confidence_max`, `gap` and `gap_operator`. Null/absent numeric values are unrestricted;
  zero is an explicit constraint. Confidence bounds independently constrain searched intervals.
- Run `definition.gap_unit` and settings `gap_unit`: `goals` or `percent`; absent means `goals`.
  New discoveries use `percent`: absolute predicted goal difference / combined predicted goals * 100,
  stored at six decimal places; a zero combined score yields zero.
- Settings `gap_operator`: `>` or `<`; absent means `>`. Equality never qualifies.
  A supplied discovery spread is a fixed whole percentage; blank searches greater-than thresholds.
- Run `definition.confidence_search`: `automatic` searches all confidence intervals for discovery;
  `configured` uses the saved engine interval. An absent marker denotes legacy explicit-range search.
- Run `status`: `queued`, `running`, `ranking`, `paused`, `complete`, `failed`, `cancelled`.
  `paused` retains partial evidence and its prior active phase for explicit resumption; it is neither terminal nor worker-writable. Only the first three are active. Terminal runs reject further worker writes.
- Game-result `status`: `complete` for an eligible prediction with actuals; `excluded` for missing required evidence.
- Scope `mode`: `season` (all matching completed regular-season games), `games` (N matching games),
  `days` (N distinct matching game dates), `selected` (explicit NHL game IDs).
- Scope `selection`: `first` (default, earliest matching games/dates), `last` (latest),
  `random` (sample without replacement). Applies to `games` and `days`; other modes
  normalize to `first`. Random runs store a server-generated `selection_seed` and selected IDs.
- Settings keys: `offense`, `defense` (independent percentages), `confidence_min`,
  `confidence_max` (inclusive game-confidence bounds), `gap` (threshold in `gap_unit`, compared using `gap_operator`).
- `scope.teams`: an empty array means the entire league; otherwise match either team's abbreviation.


## Game prediction goalie projection provenance

Request-time `goalies.*.projection_source`: `goalie_model` for usable personal
model evidence; `league_average` for legacy unmodelled season projections;
`unavailable` for a current-engine starter without usable SAT-model evidence.
`goalies.*.projection_fallback_reason`: `missing_goalie_projection` for the legacy
fallback; `missing_sat_goalie_profile` for unavailable SAT-model evidence; otherwise
null. `goalies.*.projection_basis: sat_model_training_per_60` identifies the current
diagnostic sixty-minute comparison. These values do not change prediction inputs.

This document defines the canonical, normative enum-like values used throughout the system.
It is the source of truth for all domain-level enum-like values referenced in database schemas, models, services, controllers, seeders, and tests.

Do not introduce new enum values without updating this document.

---

## Change Discipline

- New enum values MUST be added here before use.
- Database enum constraints and request validation rules MUST match this document.
- Tests MUST only use values defined here.
- Removing or renaming a value requires:
    - Migration
    - Backfill or data safety plan
    - Update to this document

---

## Notes

- Some values are enforced by database `enum` columns.
- Some values are string-backed and enforced only by validation, service logic, seeders, or conventions.
- String-backed values documented here are still canonical.
- Migrations remain the schema source of truth; this file is the domain-value source of truth.

---

## Queue Names

### Lineup OCR extraction status

Storage: `nhl_lineup_observations.raw_evidence.ocr[].status` and local post audits.

- `ok`: Text extracted; lineup acceptance still requires player/slot verification.
- `empty`: No text recognized.
- `uncertain`: Low-confidence text withheld; original OCR rows retained.
- `error`: Disabled extraction, invalid image URL, exceeded limit, download failure, or runtime failure.


**Storage location(s):** Laravel queued-job payloads and `config/horizon.php`

- `default`: General application work and ordinary public game-page refreshes; previously serialized game-import jobs and batches may still drain here.
- `games-processing`: NHL schedule discovery/refresh, canonical game imports, PBP/shift processing, scoped facts/on-ice rebuilds and game-data repair/backfills, including their coordinators and new child batches. Ten dedicated Horizon workers per instance.
- `projections`: Model builds, profiles, projections, comparisons, SAT Engine discovery/ranking, next-game evaluations, historical pregame-context builds, season-stat rollups, required stats-cache/goalie-rating preparation and prediction-required Matchup preparation (including coordinators, loaders, continuations, and child batches).
- `fantrax`: Fantrax import, league-sync, and draft-sync work.
- `lineups`: Time-sensitive anticipated NHL lineup work and live game-prediction cache refreshes.
- `nhl-live`: Shared five-second NHL live-source polls; four to eight dedicated Horizon workers.

Horizon retains the existing queue allocations and adds four to eight dedicated `nhl-live` workers, as governed by `docs/architecture/application/LaravelApplicationShell.yaml`.

### Leaders preparation phases

**Storage location(s):** shared cache `nhl:stats:leaders-preparation:v1:*`;
tracked page diagnostics under `nhl_game_import_runs.payload.stats_cache.leaders_preparation`.

- `on_ice`: Merge EV on-ice Corsi counts from completed-game pages.
- `xgf`: Merge deduplicated scored on-ice expected goals, retaining incomplete coverage.
- `xga`: Merge goalie-facing expected goals and coverage counts.
- `teams`: Merge offensive/defensive team shot populations and scored coverage.
- `rookies`: Evaluate bounded candidate groups using the displayed season’s separate rookie eligibility rules.
- `publish`: Assemble the unchanged Leaders response and publish its complete replacement.
- `complete`: Retain a compact delivery marker; no further calculation or publication.

`rookie_rule_version=season_start_v1` versions season-rookie selection in retained
preparation work. Leaders public keys use
`nhl:stats:leaders:v12:leaders:season_start_v1:{season}`. Teams and player-table
keys and default-season metadata are unchanged. This is cache compatibility
metadata, not a persisted player flag or a new preparation phase.

Page diagnostics identify the last admitted stage and its start/end timing;
`complete` is an internal checkpoint state, not a new import-run status.

## Scheduled process keys and discovery work scheduling

- `nhl_game_import_runs.payload.auto_process`: boolean; true opts a discovery into automatic Full processing. Manual UI and CLI discovery writes false. With the field absent, only the existing `scheduled_process: nhl-game-discovery` marker qualifies as a legacy scheduled opt-in.
- `scheduled_processes.key`: `nhl-game-discovery` and
  `nhl-pregame-context-model-{model_run_id}` identify supported scheduled work.
- `nhl_pregame_context_runs.options.trigger`: `auto_sync` identifies a scheduled
  model pregame-context update.
  Other scheduler entries have not migrated; no user-supplied command is executable.
- `nhl_team_game_pregame_context_metrics.window_key` and
  `nhl_player_game_pregame_context_metrics.window_key`: `last_game`, `l5`, `l10`,
  `l20`, `lseason`, `season_to_date`, `train`, `opponent_l5`, `opponent_l10`, and
  `pregame`; existing derived context windows may also use `venue_*`, other
  `opponent_*`, or `q1_to_date` through `q4_to_date`.
- `nhl_*_game_pregame_context_metrics.strength`: `ALL`, `EV`, `PP`, or `PK`.
- `nhl_*_game_pregame_context_metrics.measure_key`: `value` identifies the
  stored metric value; league comparisons and rank are separate columns.
- `scheduled_processes.settings.days_back`: positive integer prior calendar-date count;
  excludes today, defaults to 3, currently accepts 1–31.
- `frequency_hours`: integer 1–168, default 24. Timezone is fixed to `America/Toronto`.
- `NhlSatEngineRun.definition.automatic_search.work_scheduling`: `stage_games_v1`

## NHL Pregame Context Runs

- Run `status`: `queued`, `running`, `pausing`, `paused`, `stopped`, `completed`, or `failed`.
  `pausing` stops new page claims while already-claimed games finish. `paused` is
  resumable. `stopped` is terminal; completed snapshots remain, unfinished game
  work is marked `stopped`, and a new Build Pregame action creates a fresh run.
- Run-game `state`: `pending`, `ready`, `processing`, `complete`, `blocked`,
  `failed`, or `stopped`. Stopping a run marks every unfinished game `stopped`.
- `nhl_pregame_context_runs.options.pipeline_version`: `results_league_v3` selects checkpointed league entity pages with persisted ranking references, followed by one-game context phases and bounded peer cleanup. Run-day claim tokens identify delivery ownership; they are opaque UUIDs rather than lifecycle values. Resume may cancel a pending Pause without changing this pipeline.
  `results_league_v2` retains the earlier league-first, whole-day context jobs until an explicit paused/failed-run upgrade.
  `results_league_v1` retains the previous independent context, league, and comparison jobs until paused-run upgrade.
  `game_day_batch_v1` retains the earlier context-dependent league stage; absent values retain the legacy per-game loader.
- Pregame run-day `context_state`, `league_state`, and `comparison_state`: `pending`, `processing`,
  `complete`, `failed`, or `stopped`. In `results_league_v2` and `results_league_v3`, league dates need only prior raw results;
  each context date waits for its averages and finishes only after attaching rankings and deltas.
  `comparison_state` is used only by the older three-stage pipeline; v2/v3 completion uses context and league states. In v3, each continuation returns its unfinished day to pending; snapshot/comparison timestamps distinguish committed progress from claimed work.
- Run-day `league_entity_cursor`: `0` begins collection, a positive entity ID resumes collection, and `PHP_INT_MAX` (`9223372036854775807` on the supported 64-bit runtime) identifies bounded finalization of the current population. While finalization is pending, average groups with `rank_population = 0` are unpublished; context waits for the whole league stage.
- Run `options.timeout_retries`: temporary map keyed by `league:{day_id}` or `context:{day_id}`, with `checkpoint` and `attempts`. Context checkpoint suffixes are `snapshot`, `comparisons`, or `cleanup`; league checkpoints encode population cursor, entity cursor, and committed work time. Successful progress clears the budget. Only genuine queue timeouts receive bounded automatic retries; exhaustion or other errors fail visibly.
  queues every missing game/split coordinate in the current stage immediately;
  Horizon controls execution concurrency. `game_lanes_v1` retains legacy fixed
  game chains; missing values retain legacy split chains. Pause/resume upgrades
  scheduling without changing prediction math or committed results. Ranking
  remains bounded to independent split lanes.

## API Clients

### NHL Prop History API

**Storage location(s):** GET `/api/nhl-prop-history` request and response. These
values describe the D1 research read model, not prediction-market values or
persisted wagers.

- `contract_version`: `nhl-prop-history.v1`.
- `subject_type`: `player`.
- `market_key`: `player_shots_on_goal`.
- `selection_key`: `over`, `under`.
- `period_key`: `full_game`; overtime must be included and shootouts excluded.
- `participation_rule`: `played`.
- `unit`: `shots_on_goal`.
- Requested `windows[]`: `5`, `10`, `20`.
- `history_basis`: `requested_line`.
- `history_scope`: `cross_season_regular_season`.
- `source_policy`: `current_stored_facts_with_saved_quality_checks`.
- Result `status`: `available`, `partial`, `unavailable`. Partial means at least
  one of the selected recent slots is ungraded. Fewer stored appearances are
  separately reported through `window_shortfall`.
- Appearance `grade`: `hit`, `miss`, `push`, `unavailable`, `did_not_play`.
  Confirmed non-appearances are skipped and counted separately, not returned as
  misses. Cancelled/non-final games are outside this history. `voids` is zero
  for this supported historical appearance scope; no personal wager is graded.
- Result `reason`: null, `player_not_found`, `goalie_not_supported`,
  `no_eligible_history`, `history_scan_limit`.
- Appearance `reason`: null, `missing_boxscore`, `participation_unknown`,
  `invalid_source`, `source_unconfirmed`, `source_check_stale`.
- Streak `end_reason`: `hit`, `miss`, `push`, `unavailable`,
  `no_eligible_history`, `scan_limit`, `stored_history_boundary`.
- Historical `venue`: `home`, `away`, or null when historical team evidence is invalid.

The effective cutoff excludes its calendar day in `America/New_York` and is
clamped to the target game start when available. It limits result membership,
not the observation date of subsequent official corrections. History is current
stored evidence, not a frozen historical forecast. A streak reaching an unknown
storage boundary is a lower bound (`complete=false`).

#### Saved SOG projection attachment

`results[].projection` is additive to `nhl-prop-history.v1`. Its availability is
independent of historical-result availability.

- `available`: boolean.
- `reason`: null, `player_not_found`, `goalie_not_supported`,
  `saved_prediction_not_found`, `saved_prediction_invalid`,
  `projection_scope_unknown`, `player_projection_missing`,
  `player_not_in_saved_lineup`.
- `period_key`: `regulation` for an available audited estimate; otherwise null.
- `unit`: `shots_on_goal`.
- Available `includes_overtime`: false; `includes_shootout`: false. Unknown
  forecast scope leaves both null.
- `matches_requested_scope`: false in this vertical because the request includes
  overtime but the available forecast does not.
- `scope_reason`: null or `regulation_projection_for_full_game_request`.
- `probability`: null; `probability_reason`: `not_modeled`.
- `lineup_context.source`: `saved_lineup` or `saved_projection_roster`.
- `lineup_context.side`: `away` or `home`.

Only saved `custom_ev_pp_pk_v6` is currently audited for the regulation SOG
scope. Do not assign its scope to another algorithm version from current config.
Model identity and line/context metadata come from the selected revision.

### NHL Research Fact Registry

**Storage location(s):** `nhl_research_fact_scopes`, `nhl_research_facts`,
`nhl_research_fact_revisions`; GET `/api/nhl-research-facts` and `/changes`.

- `contract_version`: `nhl-research-facts.v1`.
- Assessment `status`: `unassessed`, `complete`, `partial`, `failed`.
- Fact `state`: `projected`, `confirmed`, `withdrawn`.
- Revision `change_type`: `created`, `updated`, `corrected`, `withdrawn`, `restored`.
- `subject_type`: `game`, `team`, `player`; `nhl_subject_id` is the canonical
  external NHL ID, not an internal player/team primary key.
- Cursor mode: `snapshot`, `changes`; modes and game/producer scope must match.
- Registry-generated withdrawal `reason`: `not_returned_by_complete_assessment`.

`producer`, `kind`, logical `fact_key`, source/rule versions and detector reason
codes are bounded identifier namespaces, not arbitrary human error messages.
Each detector must document its public kind, evidence, logical key and reason
codes before activation. The registry introduces no active detector names.
Its internal publisher accepts approved detector facts; partner APIs cannot write.

`complete` attests that the producer evaluated its entire declared game scope;
only then may omitted facts be withdrawn. `partial` retains omissions, and
`failed` publishes no facts and preserves last usable provenance. A repeated
identical assessment creates no new revision or misleading fresh check time.
`corrected` identifies an evidence correction; `updated` includes ordinary
projected-to-confirmed transitions. Restoration retains the fact's stable ID.

### NHL Game Prediction Market Probability Values

**Name:** NHL game prediction market probability values
**Storage location(s):** `/api/nhl-game-predictions` response `market_probabilities[]`; request `markets[]`
**Allowed market_key values currently emitted:**

- `moneyline`
- `puckline`
- `total`

**Allowed period_key values currently emitted:**

- `full_game`

**Allowed selection_key values currently emitted:**

- `away`
- `home`
- `over`
- `under`

**Semantic meaning:**

- `moneyline`: Full-game away/home win probability from DynastyIQ projected score distribution.
- `puckline`: Full-game away/home spread cover probability tied to a specific goal line.
- `total`: Full-game over/under probability tied to a specific total goal line.

### NHL Game Prediction Availability Reason Values

**Name:** NHL game prediction availability reason values
**Storage location(s):** `/api/nhl-game-predictions` response `reason`
**Allowed values currently emitted:**

- `preseason_lineup_unresolved`
- `historical_prediction_not_found`

**Semantic meaning:**

- `historical_prediction_not_found`: A past-date API read has no successful saved prediction; return unavailable without preparing or calculating anything.
- `preseason_lineup_unresolved`: DynastyIQ intentionally withheld a preseason prediction because at least one team lacked a complete official or canonically resolved reported lineup.

### API Client Scopes

**Name:** API client scopes
**Storage location(s):** `api_clients.scopes` (JSON array)
**Allowed values currently emitted:**

- `nhl-reference:read`
- `nhl-stats:read`
- `nhl-lineups:write`

**Semantic meaning:**

- `nhl-reference:read`: Allows a server-to-server API client to read NHL team and player reference endpoints.
- `nhl-stats:read`: Allows reads of NHL statistics, availability, anticipated lineups, and predictions.
- `nhl-lineups:write`: Allows validated text/image lineup submissions as authoritative manual overrides; does not grant read scopes or other writes.

**Notes:**

- API client scopes are string-backed and enforced by middleware.

---

## Analytics

### Analytics Identity Link Method

**Name:** Analytics identity link method
**Storage location(s):** `analytics_identity_links.method` (string column)
**Allowed values currently emitted:**

- `authenticated_request`

**Semantic meaning:**

- `authenticated_request`: An app-owned anonymous visitor cookie was observed on a request made by an authenticated user, allowing prior anonymous analytics rows to be linked to that user.

---

## Authorization

### Role Scope

**Name:** Role scope
**Storage location(s):** `roles.scope` (enum column)
**Allowed values:**

- `global`
- `organization`

**Semantic meaning:**

- `global`: Role applies platform-wide and is not scoped to a specific organization.
- `organization`: Role applies within one organization through `role_user.organization_id`.

**Notes:**

- Default value is `organization`.
- Global assignments use `role_user.organization_id = NULL`.

### Seeded Role Slug

**Name:** Seeded role slug
**Storage location(s):** `roles.slug` (unique string column, seeded by `RoleSeeder`)
**Allowed values:**

- `super-admin`
- `admin`
- `manager`
- `scout`
- `commissioner`
- `creator`

**Semantic meaning:**

- `super-admin`: Global platform administrator.
- `admin`: Organization administrator.
- `manager`: Organization manager.
- `scout`: Organization scout.
- `commissioner`: Fantasy league/community commissioner.
- `creator`: Creator/community operator role.

**Notes:**

- `roles.slug` is not a database enum, but seeded slugs are canonical.
- `super-admin` is the only seeded global role.

---

### League User Role

**Name:** League user role
**Storage location(s):** `league_user_roles.role` (string column)
**Allowed values currently emitted:**

- `commissioner`
- `co_commissioner`

**Semantic meaning:**

- `commissioner`: User can manage the specific league.
- `co_commissioner`: User can manage the specific league as a delegated commissioner.

**Notes:**

- The column is string-backed and not database constrained.
- Organization-scoped `commissioner` roles do not imply league-scoped commissioner rights.

---

## Hockey Domain

### NHL Current Lineup Component Type

**Storage location(s):** `nhl_current_lineup_components.component_type`

- `forwards`: Complete twelve-forward component.
- `defense`: Complete six-defense component.

### NHL SAT Model Family

**Name:** NHL SAT model family
**Storage location(s):** `nhl_model_runs.model_family` (string column)
**Allowed values currently emitted:**

- `sat`

**Semantic meaning:**

- `sat`: SAT modeling workflow that starts from shot-attempt facts and supports SAT-to-SOG evaluation plus SOG-to-goal evaluation.

### NHL Model Run Workflow Stage

**Name:** NHL model run workflow stage
**Storage location(s):** `nhl_model_runs.workflow_stage` (string column)
**Allowed values currently emitted:**

- `training`

**Semantic meaning:**

- `training`: A SAT model setup that learns from historical shot-attempt fact seasons without scoring the optional test season.

### NHL Model Run Status

**Name:** NHL model run status
**Storage location(s):** `nhl_model_runs.status` (string column)
**Allowed values currently emitted:**

- `draft`
- `running`
- `complete`
- `failed`
- `archived`

**Semantic meaning:**

- `draft`: Run metadata exists but execution has not started.
- `running`: Run execution has started.
- `complete`: Run execution completed.
- `failed`: Run execution failed.
- `archived`: Run is retained for history but hidden from normal active workflows.

### NHL SAT Entity Rate Projection Formula Version

**Name:** NHL SAT entity rate projection formula version
**Storage location(s):** `nhl_sat_model_entity_rate_projection_buckets.metadata`, `nhl_sat_model_entity_rate_projection_splits.formula_version`
**Allowed values currently emitted:**

- `skater_offense_segmented_xsat_v2`
- `skater_offense_strength_rate_v3`
- `skater_offense_strength_rate_v4`
- `skater_offense_strength_rate_v5`
- `skater_offense_strength_rate_v6`
- `skater_offense_strength_rate_v7`
- `skater_offense_strength_rate_v8`
- `skater_offense_strength_rate_v9`
- `skater_offense_strength_rate_v10`
- `skater_offense_strength_rate_v11`
- `skater_offense_strength_rate_v12`
- `skater_offense_strength_rate_v13`
- `skater_offense_strength_rate_v14`
- `skater_offense_strength_rate_v15`

**Semantic meaning:**

- `skater_offense_segmented_xsat_v2`: Bucket-level skater-offense SAT /60 projection strategy using latest-training-season bucket shape and entity-level target scaling.
- `skater_offense_strength_rate_v3`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy for `all`, `ev`, `pp`, and `pk`.
- `skater_offense_strength_rate_v4`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that anchors all-situation SAT/60 to the bucket-level `skater_offense_segmented_xsat_v2` projection, scales EV/PP/PK SAT rates from training-season split shape, and derives HDSAT from projected SAT multiplied by training-only HDSAT/SAT share.
- `skater_offense_strength_rate_v5`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that keeps the v4 anchor and split-shape approach, then applies explicit situation-level calibration multipliers to SAT/60, HDSAT/SAT share, TOI/GP, and GP before deriving per-game and season totals.
- `skater_offense_strength_rate_v6`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves all-situation and EV TOI/GP and GP, then applies targeted PP/PK calibration from training-only usage tiers and player projection cohorts.
- `skater_offense_strength_rate_v7`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v6 behavior except for a capped PK TOI/GP event modifier from training-only game-summary blocks and TK+GV context.
- `skater_offense_strength_rate_v8`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v7 behavior except for forward PP TOI/GP enhancements from latest-training-season top-400 forward cohorts, latest-team forward ranks, and outside-top-400 age/rank suppression.
- `skater_offense_strength_rate_v9`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v8 behavior except for defense PP TOI/GP enhancements from latest-training-season top-200 defense cohorts and latest-team defense PP role rank.
- `skater_offense_strength_rate_v10`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v9 PP TOI role behavior while making EV SAT/60 lightly regress weak offensive cohorts, PP SAT/60 train-heavy except elite/top scoring cohorts, PK SAT/60 low-confidence train-heavy, and PK TOI/GP train-heavy with capped defense blocks context.
- `skater_offense_strength_rate_v11`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v10 except PK SAT/60 uses latest-training-season PK TOI rank bands for forwards and defense, applies researched direct formulas for forward ranks 1-100 and 101-200 plus defense ranks 1-50, caps defense ranks 51-100 as experimental, and suppresses lower-confidence fallback rows.
- `skater_offense_strength_rate_v12`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v11 except all-situation SAT/60 for latest-training-season top-200 defense ranked first on their team by points per game uses a direct S2/train blend.
- `skater_offense_strength_rate_v13`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v12 except EV and PP SAT/60 calibration uses latest-training-season top-200 defense team points-per-game rank for D1/D2/D3, with PP changes gated by latest-training-season PP TOI/GP.
- `skater_offense_strength_rate_v14`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v13 except D SAT role cohorts define D1/D2/D3 as same-team latest-training-season defense points-per-game ranks among defense with at least 25 games, and D4-plus as the remaining league-wide top-200 qualifying defense after removing D1/D2/D3.
- `skater_offense_strength_rate_v15`: Entity-level skater-offense strength-split SAT/HDSAT projection strategy that preserves v14 except forward role cohorts define F1-3, F4-6, and F7-9 as same-team latest-training-season forward points-per-game rank buckets among forwards with at least 25 games, define F10-plus as the remaining league-wide top-400 qualifying forward points-per-game group, suppress F10-plus all/EV SAT/60 calibration, and suppress/cap F7-9 and F10-plus PP TOI/GP.

### NHL SAT Entity Rate Projection Situation

**Name:** NHL SAT entity rate projection situation
**Storage location(s):** `nhl_sat_model_entity_rate_projection_splits.situation`, `nhl_sat_model_entity_rate_comparison_splits.situation`
**Allowed values currently emitted:**

- `all`
- `ev`
- `pp`
- `pk`

**Semantic meaning:**

- `all`: All non-shootout skater offense situations.
- `ev`: Even-strength skater offense.
- `pp`: Power-play skater offense.
- `pk`: Penalty-kill skater offense.

### NHL SAT Entity Projection Diagnostic Buckets

**Name:** NHL SAT entity projection diagnostic buckets
**Storage location(s):** `nhl_sat_model_entity_rate_projection_splits.sat_momentum_bucket`, `hdsat_momentum_bucket`, `toi_momentum_bucket`, `sh_regression_bucket`, `age_group`, `metadata->usage_tier`, `metadata->player_projection_cohort`, `metadata->pp_forward_projection_cohort`, `metadata->f_sat_role_cohort`, `metadata->d_sat_role_cohort`, `metadata->d_pp_role_cohort`, `metadata->f_pk_sat_role_cohort`, `metadata->d_pk_sat_role_cohort`
**Allowed values currently emitted:**

- `25u`
- `26_29`
- `30_33`
- `34_plus`
- `unknown`
- `sat_momentum_unknown`
- `sat_spike`
- `sat_drop`
- `sat_stable`
- `hdsat_momentum_unknown`
- `hdsat_spike`
- `hdsat_drop`
- `hdsat_stable`
- `toi_momentum_unknown`
- `toi_gain`
- `toi_drop`
- `toi_stable`
- `sh_regression_unknown`
- `sh_spike`
- `sh_drop`
- `sh_stable`
- `primary_usage`
- `secondary_usage`
- `fringe_usage`
- `no_or_low_usage`
- `low_volume`
- `top_forward_points`
- `top_forward_goals`
- `top_forward_sat`
- `high_toi_defense`
- `defense`
- `forward`
- `skater`
- `not_forward`
- `latest_top400_f_both`
- `latest_top400_f_points_per_gp_only`
- `latest_top400_f_total_points_only`
- `outside_latest_top400_f`
- `latest_team_f_points_rank_1_3`
- `latest_team_f_points_rank_4_6`
- `latest_team_f_points_rank_7_9`
- `latest_top400_f_points_rank_10_plus`
- `not_defense`
- `outside_latest_top200_d`
- `latest_top200_d_team_pp_rank_1`
- `latest_top200_d_team_pp_rank_2`
- `latest_top200_d_team_pp_rank_3`
- `latest_top200_d_team_pp_rank_4_plus`

**Semantic meaning:**

These values describe training-only age, S1-to-S2 rate movement, S1-to-S2 opportunity movement, SH% regression context, special-teams usage tier, player projection cohort, latest-training-season forward PP cohort, and latest-training-season defense PP role cohort used for projection split diagnostics.

### Player Shoots

**Name:** Player handedness / shoots
**Storage location(s):** `players.shoots` (nullable enum column)
**Allowed values:**

- `R`
- `L`

**Semantic meaning:**

- `R`: Right shot.
- `L`: Left shot.

### Player Status

**Name:** Player status
**Storage location(s):** `players.status` (string column)
**Allowed values currently used:**

- `active`

**Semantic meaning:**

- `active`: Player is active in the application player pool.

**Notes:**

- Migration comments mention possible values such as `free_agent` and `retired`, but the column is not constrained and code currently defaults to `active`.
- Add any additional player lifecycle values here before using them.

### NHL Unit Type

**Name:** NHL unit type
**Storage location(s):** `nhl_units.unit_type` (enum column)
**Allowed values:**

- `F`
- `D`
- `G`
- `PP`
- `PK`

**Semantic meaning:**

- `F`: Forward unit/line.
- `D`: Defense unit/pair.
- `G`: Goalie unit.
- `PP`: Power-play unit.
- `PK`: Penalty-kill unit.

### Tools Lines Display Spot

**Location:** `/tools/lines` page payload, `players.*.slot` (derived, not stored).

**Allowed values:** `LW`, `C`, `RW`, `LD`, `RD`.

These are inferred visual spots, not verified shift positions. `C` prioritizes
the unit member with the most faceoffs taken in that game. Listed wing eligibility
guides `LW` and `RW`. `LD` and `RD` are back-row spots, preferring defensemen;
forwards can occupy them on special teams. PP/PK payloads contain complete units
under `strengths.PP.units` and `strengths.PK.units`; EV retains `F` and `D` groups.

### NHL Zone Code

**Name:** NHL shift zone code
**Storage location(s):** `nhl_unit_shifts.starting_zone`, `nhl_unit_shifts.ending_zone` (nullable enum columns)
**Allowed values:**

- `O`
- `N`
- `D`

**Semantic meaning:**

- `O`: Offensive zone.
- `N`: Neutral zone.
- `D`: Defensive zone.

### NHL Unit Player Position Code

**Name:** NHL unit player position code
**Storage location(s):** `nhl_unit_shift_players.position_code` (nullable string column)
**Allowed values:**

- `LW`
- `C`
- `RW`
- `D`
- `LD`
- `RD`
- `G`

**Semantic meaning:**

- `LW`: Left wing contextual assignment within the imported/enriched unit source.
- `C`: Center contextual assignment within the imported/enriched unit source.
- `RW`: Right wing contextual assignment within the imported/enriched unit source.
- `D`: Defense contextual assignment when the source identifies defense but does not distinguish left/right.
- `LD`: Left defense contextual assignment within the imported/enriched unit source.
- `RD`: Right defense contextual assignment within the imported/enriched unit source.
- `G`: Goalie contextual assignment within the imported/enriched unit source.

**Notes:**

- This is not the canonical player position or fantasy eligibility.
- This value is scoped to a specific unit shift, so the same unit composition can store different player-position assignments on different shifts.
- Null means the source did not provide a contextual unit-shift position or enrichment has not run.

### NHL Strength State

**Name:** NHL strength state
**Storage location(s):** `play_by_plays.strength`, `nhl_unit_game_strength_summaries.strength`, `nhl_player_game_strength_summaries.strength`, stats filters
**Allowed values:**

- `EV`
- `PP`
- `PK`

**Semantic meaning:**

- `EV`: Even-strength context, including current empty-net 6v5 or 5v6 contexts.
- `PP`: Power-play context for the advantaged team.
- `PK`: Penalty-kill context for the shorthanded team.

**Notes:**

- Empty-net context is not a separate strength value in the current model.
- Add a separate context flag before splitting 6v5 or 5v6 away from `EV`.

### NHL Penalty Type Code

**Name:** NHL penalty type code
**Storage location(s):** `play_by_plays.penalty_type_code`
**Allowed values currently handled by domain logic:**

- `MAT`

**Semantic meaning:**

- `MAT`: Match penalty. NHL play-by-play stores `duration` as `5`; summary and unit PIM calculations add the automatic 10-minute misconduct for 15 total penalty minutes.

**Notes:**

- Other provider penalty type codes may be stored, but only `MAT` has special calculation behavior documented here.
- `play_by_plays.desc_key = penalty-shot-attempt` is an internal marker for same-clock penalty-shot attempt rows. It preserves the attempt for penalty-shot tracking and excludes the row from normal event-unit calculations. Regulation and overtime penalty-shot attempts remain boxscore-comparable for game shot totals; saved attempts count as normal SOG, goalie shots against, and goalie saves. Shootout attempts remain excluded from normal game SOG, goals, saves, shots against, and event-unit calculations.

### NHL Game Type

**Name:** NHL game type
**Storage location(s):** `nhl_games.game_type`, `nhl_import_progress.game_type`, `nhl_season_stats.game_type`, stats request validation
**Allowed values in UI/API filters:**

- `1`
- `2`
- `3`

**Semantic meaning:**

- `1`: Preseason.
- `2`: Regular season.
- `3`: Playoffs.

**Notes:**

- `nhl_games.game_type` is an integer and is not database constrained.
- Stats controllers validate `game_type` as `1`, `2`, or `3`.
- `2` is the default regular-season value in stats views.

### NHL Goalie Decision

**Name:** NHL goalie decision
**Storage location(s):** `nhl_game_summaries.goalie_decision`
**Allowed values:**

- `W`
- `OTW`
- `SOW`
- `L`
- `OTL`
- `SOL`
- `ND`

**Semantic meaning:**

- `W`: Goalie credited with a regulation win by DynastyIQ native goalie summary logic.
- `OTW`: Goalie credited with an overtime win by DynastyIQ native goalie summary logic.
- `SOW`: Goalie credited with a shootout win by DynastyIQ native goalie summary logic.
- `L`: Goalie credited with a regulation loss by DynastyIQ native goalie summary logic.
- `OTL`: Goalie credited with an overtime loss by DynastyIQ native goalie summary logic.
- `SOL`: Goalie credited with a shootout loss by DynastyIQ native goalie summary logic.
- `ND`: Goalie appeared without receiving the game decision.

**Notes:**

- The value is derived from imported NHL game and boxscore context for native fantasy summaries.
- External provider goalie-decision values must not be stored here unless they are explicitly mapped to this enum.

---

## NHL Import Pipeline

### NHL Import Type

**Name:** NHL import type
**Storage location(s):** `nhl_import_progress.import_type` (enum column)
**Allowed values:**

- `pbp`
- `summary`
- `boxscore`
- `shifts`
- `shift-units`
- `connect-events`
- `html-pbp-verify`
- `sum-game-units`
- `validate-summary`

**Semantic meaning:**

- `pbp`: Import play-by-play events.
- `summary`: Summarize play-by-play into per-player game summaries.
- `boxscore`: Import NHL boxscore data.
- `shifts`: Import raw NHL shift data after boxscore targets are available.
- `shift-units`: Build NHL unit shift windows.
- `connect-events`: Link play-by-play events to unit shifts.
- `html-pbp-verify`: Compare imported API PBP against the official HTML PBP report and enrich linked unit shifts with contextual player positions when available.
- `sum-game-units`: Aggregate per-game unit summaries.
- `validate-summary`: Compare computed game summaries to official boxscore totals.

**Notes:**

- `NhlImportStages` defines the canonical stage order, dependencies, job mappings, and stale-timeout config keys.
- `NhlImportOrchestrator` advances stages using `NhlImportStages`.

### NHL Import Status

**Name:** NHL import status
**Storage location(s):** `nhl_import_progress.status` (enum column)
**Allowed values:**

- `scheduled`
- `running`
- `error`
- `completed`
- `skipped`

**Semantic meaning:**

- `scheduled`: Import stage is queued for future work.
- `running`: Import stage has been claimed by a worker.
- `error`: Import stage failed and records `last_error`.
- `completed`: Import stage completed successfully.
- `skipped`: Import stage was intentionally not run because a required provider source for that stage is unavailable.

**Notes:**

- Default value is `scheduled`.

### NHL Game Source Status

**Name:** NHL game source status
**Storage location(s):** `nhl_game_source_statuses.status`
**Allowed values:**

- `available`
- `empty`
- `unavailable`

**Semantic meaning:**

- `available`: Required provider response exists and contains the minimum expected payload.
- `empty`: Provider response succeeded but lacks required records for that source.
- `unavailable`: Provider response failed or is unsupported for this import pipeline.

**Notes:**

- Explicit internal source repair state may carry `reason=tier_two_shift_conflict`; it identifies a saved Tier Two raw-shift conflict requiring source refresh despite passing Tier One coverage. Existing source repair lifecycle values and public admission parameters are unchanged.
- Source names are `pbp`, `boxscore`, `shifts`, `right-rail`, `html-pbp`, and `html-toi`.
- Empty or unavailable PBP or boxscore source statuses skip the core game import pipeline before PBP dispatch.
- Empty or unavailable shifts source statuses remain visible as source gaps, but shift-derived on-ice stages may continue and use `html-toi` fallback coverage when official TV/TH reports are parseable.
- Empty or unavailable right-rail or HTML PBP statuses create non-fatal validation review context and do not skip the core game import pipeline.
- An available `html-toi` status with `reason=tv_th_reconciliation` records verified alternative selection during shift import. Details retain `reports` keyed by `toiAway`/`toiHome` with URL and SHA-256, plus sorted canonical `selected_player_ids`. It does not certify the entire game or clear quality findings.
- Empty or unavailable `html-toi` statuses mean no TV/TH fallback shift windows were available; shift-dependent validation may remain incomplete when shiftcharts are also unavailable.
- Right-rail payload availability and HTML play-by-play report availability are distinct source rows. `right_rail_missing_context` belongs to `right-rail`; `missing_play_by_play_report` belongs to `html-pbp`.

### NHL Game Official Role

**Name:** NHL game official role
**Storage location(s):** `nhl_game_officials.role`
**Allowed values:**

- `referee`
- `linesman`

**Semantic meaning:**

- `referee`: Referee assigned to the game by the NHL right-rail payload.
- `linesman`: Linesman assigned to the game by the NHL right-rail payload.

### NHL Game Staff Role

**Name:** NHL game staff role
**Storage location(s):** `nhl_game_team_staff.role`
**Allowed values:**

- `head_coach`

**Semantic meaning:**

- `head_coach`: Team head coach listed in the NHL right-rail payload for that game.

### NHL Game Team Staff Side

**Name:** NHL game team staff side
**Storage location(s):** `nhl_game_team_staff.team_side`
**Allowed values:**

- `away`
- `home`

**Semantic meaning:**

- `away`: Staff assignment belongs to the away team for that game.
- `home`: Staff assignment belongs to the home team for that game.

### NHL Game Context Source

**Name:** NHL game context source
**Storage location(s):** `nhl_game_officials.source`, `nhl_game_team_staff.source`
**Allowed values:**

- `right-rail`

**Semantic meaning:**

- `right-rail`: Assignment was captured from the NHL `/v1/gamecenter/{gameId}/right-rail` response.

### NHL Game Import Run Action

**Name:** NHL game import run action
**Storage location(s):** `nhl_game_import_runs.action`
**Allowed values:**

- `discover`
- `process`
- `repair`
- `schedule-refresh`
- `season-sync`

**Semantic meaning:**

- `discover`: Admin queued NHL game discovery for a date selection.
- `process`: Admin queued NHL game processing orchestrator jobs for a date selection.
- `repair`: Admin queued operational repair work that is shown in the Game Imports progress card surface.
- `schedule-refresh`: Admin queued future NHL schedule metadata refresh work without seeding the game import pipeline.
- `season-sync`: Admin queued a season-level rollup from game summaries into season stats.

### NHL Game Import Run Mode

**Name:** NHL game import run mode
**Storage location(s):** `nhl_game_import_runs.mode`
**Allowed values:**

- `date`
- `season`
- `newdays`
- `range`
- `days`
- `default`

**Semantic meaning:**

- `date`: Single-date selection.
- `season`: Season-id date window.
- `newdays`: Window based on the oldest existing NHL import progress date.
- `range`: Explicit date range or single boundary date.
- `days`: Date window derived from a days count.
- `default`: Controller default selection, currently today for processing requests.

### NHL Game Import Run Status

**Name:** NHL game import run status
**Storage location(s):** `nhl_game_import_runs.status`, admin status payload
**Allowed values:**

- `queued`
- `running`
- `completed`
- `failed`
- `pausing`
- `paused`
- `cancelling`
- `cancelled`

**Semantic meaning:**

- `queued`: Admin request has been accepted and jobs have been queued.
- `running`: Related NHL import progress rows are scheduled, running, or partially completed, or a season sync job is actively rolling up stats.
- `completed`: Related NHL import progress rows are all completed, or a season sync job completed successfully.
- `failed`: At least one related NHL import progress row is in error, or a season sync job failed.
- `pausing`: Admission is stopped while already-claimed discovery/import work finishes.
- `paused`: No live claims remain; unfinished work can be resumed from checkpoints.
- `cancelling`: Cancellation is fenced while unfinished progress rows are cleaned up. Admission, Resume, rerun and deletion are blocked; Cancel may be retried if cleanup fails.
- `cancelled`: Operator-cancelled terminal run. Pending/running stage rows use existing `skipped` status with a cancellation reason. Completed results remain available; restart is an explicit rerun.

`nhl_game_import_runs.payload.run_control` stores a generation, expiring active
claims and completed-work keys. A temporary `resume_pending` flag keeps a run
paused while abandoned progress is reset, preventing concurrent Resume requests.
Resume and explicit reruns rotate the generation;
worker updates must not revive a cancelled run or cross generations. These controls
apply to discovery and game-processing runs, not unrelated orchestration actions.

Failed `process` runs scoped to `on_ice` can explicitly Resume after live claims
drain, unless on-ice completion has already been recorded. Recovery rotates the
generation, retains completed checkpoints, replaces the failed batch with only
unfinished games, and clears current error indicators after queue admission.
Other failed scopes and explicitly Cancelled runs retain their existing rerun
rules; no additional lifecycle value is introduced.

`nhl_game_import_runs.payload.overlap_excluded_games` maps a game ID to its
owning Full run ID when discovery or stage admission excludes duplicate work.
Existing duplicate pending stages use `skipped`; completed stages remain intact.
Exclusions survive Resume and are cleared by an explicit fresh rerun. Scoped
processing does not acquire Full ownership. Full post-processing excludes these
games even when historical completed stages remain in the duplicate run.
An explicit Full recovery of absent or excluded work clears exclusions before
seeding replacement stages. Completed discoveries do not reserve games. Empty or
fully blocked Full preparation uses existing `failed` status with an explanation;
zero-game enrichment and a historical processing timestamp are not completion evidence.

---

### NHL Game Validation Type

**Name:** NHL game validation type
**Storage location(s):** `nhl_game_validations.validation_type`
**Allowed values:**

- `summary_boxscore`
- `pbp_html_report`

**Semantic meaning:**

- `summary_boxscore`: Computed `nhl_game_summaries` rows compared against official `nhl_boxscores` rows.
- `pbp_html_report`: Imported API play-by-play rows compared against the NHL official HTML play-by-play report.

**Notes:**

- Validation type values identify the artifact and source being compared.

### NHL Game Validation Status

**Name:** NHL game validation status
**Storage location(s):** `nhl_game_validations.status` (enum column)
**Allowed values:**

- `approved`
- `failed`
- `accepted_exception`
- `incomplete`
- `invalidated`
- `shiftchart-mismatch`

**Semantic meaning:**

- `approved`: Exact comparable totals matched, or source-backed reconciliation updated summaries to trusted provider values, and the validation can be trusted by downstream work.
- `failed`: Validation could not execute successfully because processing failed outside normal source-comparison disagreement.
- `accepted_exception`: An admin reviewed and accepted the failed validation as a known exception.
- `incomplete`: Comparable core totals passed, but at least one source-dependent field group could not be validated.
- `invalidated`: Validation produced deltas and trusted sources are missing, contradictory, or insufficient to determine the correct value; deltas remain auditable, but the game may continue through import flow.
- `shiftchart-mismatch`: Current unresolved validation deltas are limited to shiftchart-derived time on ice or shift count after all documented reconciliation attempts; official boxscore time on ice and shifts are used in summaries while the unresolved deltas remain auditable. Once source-backed reconciliation or HTML TOI fallback makes summaries match official boxscore values, the validation should approve instead.

**Notes:**

- `failed` validation status blocks downstream import stages until rerun approval or accepted exception.
- `incomplete` does not mean parser failure; it indicates provider source coverage is incomplete.
- Game type must not decide whether validation deltas are failed or invalidated.

### NHL Game Validation Delta Severity

**Name:** NHL game validation delta severity
**Storage location(s):** `nhl_game_validation_deltas.severity` (enum column)
**Allowed values:**

- `error`
- `warning`

**Semantic meaning:**

- `error`: Delta blocks automatic validation approval.
- `warning`: Delta is informational and does not block automatic validation approval.

**Notes:**

- Current summary-boxscore validation persists blocking deltas as `error`.

### NHL PBP Source Mismatch Severity

**Name:** NHL PBP source mismatch severity
**Storage location(s):** `nhl_pbp_source_mismatches.severity`
**Allowed values:**

- `high`
- `medium`
- `low`
- `info`

**Semantic meaning:**

- `high`: Source mismatch may affect scoring, penalties, player attribution, or broad event alignment.
- `medium`: Source mismatch may affect on-ice unit attribution or plus/minus confidence.
- `low`: Source mismatch is limited to contextual position data or another non-stat field.
- `info`: Source availability or parser coverage note that does not indicate a source disagreement.

### NHL Game Validation Resolution

**Name:** NHL game validation resolution
**Storage location(s):** `nhl_game_validations.resolution`
**Allowed values currently emitted:**

- `accepted_exception`
- `accepted_api`
- `accepted_positions_only`
- `acknowledged`

**Semantic meaning:**

- `accepted_exception`: Existing summary validation exception accepted by an admin.
- `accepted_api`: Admin accepted API PBP as canonical for an HTML/API mismatch.
- `accepted_positions_only`: Admin accepted HTML position enrichment without treating HTML event data as canonical.
- `acknowledged`: Admin acknowledged a known HTML/API source mismatch.

---

### Admin Import Run Status

**Name:** Admin import run status
**Storage location(s):** `import_runs.status` (string column)
**Allowed values:**

- `working`
- `completed`
- `failed`

**Semantic meaning:**

- `working`: Admin-triggered import has started and has not reached a terminal state.
- `completed`: Admin-triggered import work finished successfully.
- `failed`: Admin-triggered import work failed and records `error_message`.

**Notes:**

- Existing import run rows default to `completed` when the lifecycle migration is applied.

### Admin Import Source

**Name:** Admin import source
**Storage location(s):** `import_runs.source` (string column)
**Allowed values currently used by the admin import registry:**

- `nhl`
- `nhl-resolve-players`
- `fantrax`
- `fantrax-category-definitions`
- `fantrax-league-category-backfill`
- `nhl-empty-games`
- `yahoo`
- `contracts`
- `nhl-starting-goalies`
- `nhl-injuries`
- `nhl-anticipated-lineups`
- `nhl-game-boxscores`
- `nhl-schedule-snapshots`

**Semantic meaning:**

- `nhl`: NHL player discovery import.
- `nhl-resolve-players`: NHL identity reconciliation for existing canonical players with no NHL id.
- `fantrax`: Fantrax player import.
- `fantrax-category-definitions`: Fantrax scoring category definition and DynastyIQ stat alignment dictionary import.
- `fantrax-league-category-backfill`: Fantrax league scoring category row backfill from legacy league scoring JSON.
- `nhl-empty-games`: NHL game-derived import reset queued from the admin game import UI.
- `yahoo`: Yahoo fantasy hockey player import.
- `contracts`: CapWages contract import.
- `nhl-starting-goalies`: RotoWire starting-goalie observation import.
- `nhl-injuries`: CBS/RotoWire current injury import.
- `nhl-anticipated-lineups`: Stored-source X timeline discovery of text-based anticipated NHL lineups.
- `nhl-schedule-snapshots`: Prepare durable weekly schedule views and current remaining-season Off Nights totals from stored games.
- `nhl-game-boxscores`: UTC-today NHL game-state and available boxscore refresh for non-final games.

### Admin Import Schedule Lane

**Storage location(s):** `admin_import_schedules.lane_key`

- `today`
- `future`
- `current`
- `within_two_hours`
- `outside_two_hours`

`today` applies to starting goalies and today-game boxscore refreshes; `future` applies to starting goalies. `current` applies to game-independent injuries, contracts, and Fantrax Players. `within_two_hours` and `outside_two_hours` apply to today's anticipated lineups relative to puck drop.

### Admin Import Schedule Recurrence Mode

**Storage location(s):** `admin_import_schedules.recurrence_mode`

- `once`
- `recurring`

`once` limits the anticipated-lineup outside-two-hours lane to one dispatch per configured local day. `recurring` repeats from the configured daily start anchor using `interval_seconds`. Other import lanes remain recurring.

### Anticipated NHL Lineup Values

- `sources.platform` additionally supports `manual` for super-admin pasted lineup evidence. Handles use `user-{id}`; the original submitting id is retained as `raw_evidence.submitted_by_user_id`.
- `nhl_lineup_observations.completeness`: `full`, `forwards`, `defense`, `partial`.
  Only `full` observations are newly accepted as lineup evidence. `forwards`, `defense`, and `partial` remain historical values and cannot establish current reported lineups.
- `nhl_lineup_observation_players.lineup_role`: `forward`, `defense`, `goalie`, `scratch`.
- `nhl_lineup_observation_players.line_key`: `F1`, `F2`, `F3`, `F4`, `D1`, `D2`, `D3`, `G`, `SCR`.
- `nhl_lineup_observation_players.resolution_status`: `resolved`, `unresolved`.
- `nhl_lineup_observation_players.power_play_unit`: nullable `1`, `2`.
- `nhl_lineup_observation_players.penalty_kill_unit`: nullable `1`, `2`.
- `nhl_current_lineups.evidence_status`: `official`, `reported`, `corroborated`, `strongly_corroborated`, `projected`. Internally generated projected rows have source platform `dynastyiq`, `raw_evidence.system_generated: true`, target `raw_evidence.game_date` and zero external source count. They cannot satisfy report discovery or override eligible manual/official/reported observations.
- Date lineup API `teams.*.lineup_status`: `not_reported`, `reported`, `manual`, `official`, `projected`. This read-only display classification never changes stored evidence status. Valid manual overrides take precedence; corroborated evidence is displayed as reported while retaining its separate evidence status. `projected` identifies a healthy prediction-path replacement for previously accepted injury-incompatible evidence; `prediction_source` retains the projected/prior-lineup provenance in the anticipated-lineup payload.
- Public game detail `display_lineup.evidence_status` may additionally be `projected` for a read-only roster preview. Internal preparation may persist this status to `nhl_current_lineups`; it never qualifies as reported evidence.
- Saved prediction API `prediction_lineups` retains the revision roster; `anticipated_lineups` selects current rosters first. `meta.lineup_changed` and `meta.refresh_pending` are booleans indicating an assignment difference and pending lineup/injury replacement, respectively. They do not change saved goals, probabilities or confidence.
- Game skater `toi_source`: `sat_model`, `previous_season`, `linemate_average`, `line_estimate`. These identify the request-time TOI fallback chosen for all game types.
- Current evidence statuses require verified core skaters and unique identities/slots. Reported slots determine forward/defense roles; goalies cannot occupy skater slots. Unresolved peer exceptions remain game-type-dependent under the canonical lineup architecture rules. Team membership is a new-evidence admission check only: blank assignment is allowed, a known different team is rejected outside preseason, and existing accepted evidence is not rechecked for membership. Preseason allows recognized cross-team players; mixed-team table filtering is unchanged.
- `integration_api_usage_logs.operation` for X lineup work: `nhl_lineup_source_timeline`; historical rows may contain the retired `nhl_lineup_discovery` value.

**Notes:**

- The column is not database constrained.
- Add admin import registry keys here before using new `import_runs.source` values.

---

### Fantasy Scoring Category Alignment Status

**Name:** Fantasy scoring category alignment status
**Storage location(s):** `fantasy_scoring_category_mappings.alignment_status`
**Allowed values:**

- `direct`
- `formula`
- `planned_derivation`
- `unsupported`
- `ignored_deprecated`

**Semantic meaning:**

- `direct`: Provider category maps to one stored DynastyIQ stat key.
- `formula`: Provider category can be computed from stored DynastyIQ stat keys.
- `planned_derivation`: Provider category has source data available, but a durable derived stat or alias is not implemented yet.
- `unsupported`: Provider category cannot currently be matched or computed.
- `ignored_deprecated`: Provider category is intentionally ignored because it is obsolete or not useful for supported workflows.

**Notes:**

- Unsupported and planned-derivation categories should be visible when a connected league uses them.

---

### Fantasy Scoring Category Mapping Source

**Name:** Fantasy scoring category mapping source
**Storage location(s):** `platform_league_scoring_categories.mapping_source`, legacy fallback `platform_leagues.scoring_settings.categories[].mapping_source`
**Allowed values:**

- `auto`
- `dictionary`
- `manual`

**Semantic meaning:**

- `auto`: The league category was mapped by a small provider-specific fallback matcher.
- `dictionary`: The league category was mapped from `fantasy_scoring_category_mappings`.
- `manual`: A user/admin manual league mapping overrides automatic mapping.

**Notes:**

- Manual mappings override dictionary and auto mappings, but dictionary support metadata may remain on the category row for warnings.

---

### Fantasy Scoring Manual Mapping Key

**Name:** Fantasy scoring manual mapping key
**Storage location(s):** `platform_league_scoring_categories.manual_mapping_key`, legacy fallback `platform_leagues.scoring_settings.manual_mappings`
**Allowed value prefixes:**

- `stat:`
- `dictionary:`
- `custom:`

**Semantic meaning:**

- `stat:`: Maps a provider category to a native DynastyIQ stat field, such as `stat:g`.
- `dictionary:`: Maps a provider category to an imported platform category formula, such as `dictionary:fantrax:Big Points 3`.
- `custom:`: Reserved for future custom user-defined formula mappings.

**Notes:**

- Older raw stat-key values are normalized to `stat:<key>` when scoring alignment is saved.

---

### Fantrax Scoring System Type

**Name:** Fantrax scoring system type
**Storage location(s):** `platform_leagues.scoring_settings.type`, fallback `platform_leagues.scoring_settings.raw_payload.scoringSystem.type`
**Allowed values currently emitted:**

- `points`
- `rotisserie`

**Semantic meaning:**

- `points`: Category weights are arithmetic rules that can produce read-time computed `Fantasy Pts` and `Fantasy Pts/G` when every active category has a supported DynastyIQ stat or formula mapping.
- `rotisserie`: Category values describe category participation/weighting and must not be summed into one player fantasy-point total.

**Notes:**

- The value is provider-sourced and string-backed. Add newly observed Fantrax scoring system types here before using them in branching logic.

### Fantrax Duplicate Player Type

**Name:** Fantrax duplicate player type
**Storage location(s):** `platform_leagues.settings.league_shape.duplicate_player_type`, raw provider fallback `getLeagueInfo.poolSettings.duplicatePlayerType`
**Allowed values currently observed:**

- `NONE`
- `ACROSS_DIVISIONS`

**Semantic meaning:**

- `NONE`: Fantrax players are unique across the whole league player universe.
- `ACROSS_DIVISIONS`: Fantrax players may be duplicated across division-scoped player pools.

**Notes:**

- The value is provider-sourced and string-backed. Unknown values must be retained for diagnostics but must not silently enable division-scoped availability.

### Fantrax Player Pool Scope

**Name:** Fantrax player pool scope
**Storage location(s):** `platform_leagues.settings.league_shape.player_pool_scope`
**Allowed values currently emitted:**

- `league`
- `division`
- `unknown`

**Semantic meaning:**

- `league`: Player availability is league-wide.
- `division`: Player availability is scoped by Fantrax division/pool labels.
- `unknown`: Fantrax did not expose enough setup data to derive player-pool scope safely.

### Fantrax Draft Shape

**Name:** Fantrax draft shape
**Storage location(s):** `platform_leagues.settings.league_shape.draft_shape`, `drafts.settings.draft_shape`
**Allowed values currently emitted:**

- `flat`
- `division_scoped`
- `unknown`

**Semantic meaning:**

- `flat`: Draft pick rows are league-wide and provider pick numbers may be treated as global within the draft.
- `division_scoped`: Draft rows include division/pool context and provider pick numbers may repeat across divisions.
- `unknown`: Draft shape could not be derived from the observed provider payload.

---

### Platform League Player Stat Scope

**Name:** Platform league player stat scope
**Storage location(s):** `platform_league_player_stats.scope`
**Allowed values:**

- `season`
- `period`
- `active_lineup`

**Semantic meaning:**

- `season`: Provider-earned player totals for a fantasy season.
- `period`: Provider-earned player totals for one provider scoring period.
- `active_lineup`: Provider-earned totals that count only active lineup usage when the provider exposes that scope separately.

**Notes:**

- Provider fantasy stat scopes represent what the fantasy platform counted, not raw NHL source-of-truth stats.

---

### NHL Player Transaction Source

**Name:** NHL player transaction source
**Storage location(s):** `nhl_player_transactions.source` (string column)
**Allowed values:**

- `capwages`

**Semantic meaning:**

- `capwages`: Real hockey player acquisition and contract-signing history sourced from CapWages player detail payloads.

**Notes:**

- Fantasy roster transaction sources do not belong in this enum.

---

## Fantasy Platforms

### Platform

**Name:** Fantasy platform
**Storage location(s):** `platform_leagues.platform`, `platform_player_ids.platform`, `platform_roster_memberships.platform`, `integration_secrets.provider`, league creation validation
**Allowed values:**

- `fantrax`
- `yahoo`
- `espn`

**Semantic meaning:**

- `fantrax`: Fantrax fantasy platform.
- `yahoo`: Yahoo fantasy platform.
- `espn`: ESPN fantasy platform.

**Notes:**

- `integration_secrets.provider` allows additional non-league providers; see Integration Secret Provider.

### Integration Secret Provider

**Name:** Integration secret provider
**Storage location(s):** `integration_secrets.provider` (enum column)
**Allowed values:**

- `fantrax`
- `yahoo`
- `espn`
- `rotowire`
- `discord`

**Semantic meaning:**

- `fantrax`: Fantrax user secret.
- `yahoo`: Yahoo user integration secret.
- `espn`: ESPN user integration secret.
- `rotowire`: Rotowire user integration secret.
- `discord`: Discord user integration secret.

### Integration Secret Status

**Name:** Integration secret status
**Storage location(s):** `integration_secrets.status` (enum column)
**Allowed values:**

- `connected`
- `needs_setup`
- `error`

**Semantic meaning:**

- `connected`: Integration is configured and usable.
- `needs_setup`: Integration exists but is not fully configured.
- `error`: Integration is configured but currently failing.

**Notes:**

- Default value is `needs_setup`.
- Fantrax connect flow writes `connected` after validating a secret and importing leagues.

### Fantasy Integration Readiness Status

**Name:** Fantasy integration readiness status
**Storage location(s):** `FantasyIntegrationState` response payload (derived, not stored)
**Allowed values:**

- `disconnected`
- `connected`
- `ready`

**Semantic meaning:**

- `disconnected`: No active provider credential or grant exists for the user.
- `connected`: A valid provider credential or grant exists, but active league ownership has not been materialized.
- `ready`: A valid provider credential or grant exists and the user has at least one active league assignment for that provider.

**Notes:**

- Leagues navigation visibility is driven by the derived `show_leagues` flag, not by provider credential storage alone.
- Fantrax and Yahoo expose this common state shape even though Fantrax uses `integration_secrets` and Yahoo uses `yahoo_fantasy_connections`.

### Platform Transaction Source View

**Name:** Platform transaction source view
**Storage location(s):** `platform_transactions.source_view` (string column)
**Allowed values currently emitted:**

- `TRADE`
- `CLAIM_DROP`
- `LINEUP_CHANGE`

**Semantic meaning:**

- `TRADE`: Provider trade history view.
- `CLAIM_DROP`: Provider claim/drop history view.
- `LINEUP_CHANGE`: Provider lineup movement history view.

**Notes:**

- The column is string-backed and not database constrained.
- Unknown provider views must be preserved in raw payloads until explicitly supported.

### Platform Transaction Type

**Name:** Platform transaction type
**Storage location(s):** `platform_transactions.transaction_type` (string column)
**Allowed values currently emitted:**

- `trade`
- `claim_drop`
- `lineup_change`
- `unknown`

**Semantic meaning:**

- `trade`: Fantasy assets moved between teams.
- `claim_drop`: Fantasy team claim/drop transaction group.
- `lineup_change`: Fantasy roster slot movement within a team.
- `unknown`: Provider transaction group could not be safely normalized.

**Notes:**

- The column is string-backed and not database constrained.

### Platform Transaction Entry Asset Type

**Name:** Platform transaction entry asset type
**Storage location(s):** `platform_transaction_entries.asset_type` (string column)
**Allowed values currently emitted:**

- `player`
- `draft_pick`
- `unknown`

**Semantic meaning:**

- `player`: Entry represents a player asset.
- `draft_pick`: Entry represents a fantasy draft pick asset.
- `unknown`: Entry could not be classified but raw provider evidence is retained.

**Notes:**

- The column is string-backed and not database constrained.

### Platform Transaction Entry Action

**Name:** Platform transaction entry action
**Storage location(s):** `platform_transaction_entries.action` (string column)
**Allowed values currently emitted:**

- `claim`
- `drop`
- `trade`
- `lineup_move`
- `unknown`

**Semantic meaning:**

- `claim`: Asset was added by a fantasy team from the claim/drop view.
- `drop`: Asset was removed by a fantasy team from the claim/drop view.
- `trade`: Asset moved between fantasy teams through a trade.
- `lineup_move`: Asset moved between roster slots for the same fantasy team.
- `unknown`: Entry action could not be safely normalized.

**Notes:**

- The column is string-backed and not database constrained.

### Platform Roster Membership Status

**Name:** Platform roster membership status
**Storage location(s):** `platform_roster_memberships.status` (nullable enum column)
**Allowed values:**

- `active`
- `bench`
- `ir`
- `na`
- `taxi`

**Semantic meaning:**

- `active`: Player is active on a roster.
- `bench`: Player is on bench.
- `ir`: Player is in an injured-reserve slot.
- `na`: Player is in a not-active/not-available slot.
- `taxi`: Player is on taxi squad.

### League Sync Broadcast Status

**Name:** League sync broadcast status
**Storage location(s):** `LeagueSyncStatusUpdated.status` broadcast payload
**Allowed values:**

- `processing`
- `completed`
- `failed`

**Semantic meaning:**

- `processing`: A user-visible league sync job has started processing.
- `completed`: A user-visible league sync job completed successfully.
- `failed`: A user-visible league sync job failed.

**Notes:**

- These values are not persisted; they are broadcast to the private user channel for Leagues UI feedback.

### Platform League Roster Slot Type

**Name:** Platform league roster slot type
**Storage location(s):** `platform_league_roster_slots.slot_type` (nullable string column)
**Allowed values:**

- `starter`
- `bench`
- `injured`
- `minor`
- `utility`

**Semantic meaning:**

- `starter`: Normal active lineup slot.
- `bench`: Bench slot.
- `injured`: Injured-reserve slot.
- `minor`: Minor/not-active style slot.
- `utility`: Flexible lineup slot.

**Notes:**

- The column is not database constrained.
- Provider-specific roster position labels are stored in `platform_league_roster_slots.slot`.

### League Platform Link Status

**Name:** League platform link status
**Storage location(s):** `league_platform_league.status` (nullable string column)
**Allowed values currently documented by migration comments/code:**

- `active`
- `pending`
- `unlinked`

**Semantic meaning:**

- `active`: Platform league link is the active link for the internal league.
- `pending`: Link is staged or awaiting confirmation.
- `unlinked`: Link has been detached/inactivated.

**Notes:**

- The column is not database constrained.
- `League::activePlatformLeague()` filters for pivot status `active`.
- Historical provider bindings should use `unlinked` with `league_platform_league.archived_at` populated.

---

## Player Identity Resolution

### Player External Identity Provider

**Name:** External player identity provider
**Storage location(s):** `player_external_identities.provider` (string column)
**Allowed values:**

- `nhl`
- `nhl_draft`
- `fantrax`
- `yahoo`
- `capwages`
- `eliteprospects`

**Semantic meaning:**

- `nhl`: NHL API player identity.
- `nhl_draft`: NHL draft-pick identity for drafted players that do not yet have an NHL player id.
- `fantrax`: Fantrax API player identity.
- `yahoo`: Yahoo Fantasy Sports API player identity.
- `capwages`: CapWages API player identity.
- `eliteprospects`: EliteProspects API player identity.

**Notes:**

- The column is not database constrained.
- NHL is the initial authority provider allowed to create canonical `players` rows during import.
- NHL draft identities may create minimal canonical prospect `players` rows with `nhl_id = NULL` only after checking existing canonical players by normalized name and compatible position type.

### Player External Identity Match Status

**Name:** External player identity match status
**Storage location(s):** `player_external_identities.match_status` (string column)
**Allowed values:**

- `matched`
- `candidate`
- `unmatched`
- `ignored`
- `conflict`

**Semantic meaning:**

- `matched`: Identity is linked to one canonical player.
- `candidate`: Identity has one or more possible canonical player matches that require review or a later resolver pass.
- `unmatched`: Identity has no canonical player match yet.
- `ignored`: Identity should not participate in matching.
- `conflict`: Identity matched ambiguously or disagrees with an existing link.

**Notes:**

- The column is not database constrained.
- Default value is `unmatched`.
- `matched` identities must have a `player_id`.

### Player External Identity Unmatched Reason

**Name:** External player identity unmatched reason
**Storage location(s):** `player_external_identities.unmatched_reason` (nullable string column)
**Allowed values currently used by code:**

- `no_canonical_player`
- `missing_provider_player_id`
- `insufficient_identity_data`
- `multiple_candidates`
- `provider_payload_missing_name`

**Semantic meaning:**

- `no_canonical_player`: No canonical player exists for a non-authority provider identity.
- `missing_provider_player_id`: Provider payload did not include a durable player ID.
- `insufficient_identity_data`: Provider payload lacks enough matching fields.
- `multiple_candidates`: More than one plausible canonical player exists.
- `provider_payload_missing_name`: Provider payload lacks usable name fields.

**Notes:**

- The column is not database constrained.
- The value is nullable for matched and ignored identities.

---

## Stats & Rankings

### Line Combination Sum Selection

**Location:** `/stats/units` query parameter `sum`.

- `1`: Combine each unit across the selected games (default when omitted or empty).
- `0`: Show each unit separately per game, combining its shifts within that game.

This boolean grouping choice is independent of the existing `display` values
`counts` and `share`, which control statistics presentation.

### Visibility

**Name:** Content visibility
**Storage location(s):** `perspectives.visibility`, `ranking_profiles.visibility`, `player_rankings.visibility` (enum columns)
**Allowed values:**

- `private`
- `public_authenticated`
- `public_guest`

**Semantic meaning:**

- `private`: Visible only to the owner/scope allowed by the app.
- `public_authenticated`: Visible to authenticated users.
- `public_guest`: Publicly visible, including guests.

**Notes:**

- Default value is `private`.
- Seeded perspectives use `public_guest`.

### Sport

**Name:** Sport
**Storage location(s):** `perspectives.sport`, `ranking_profiles.sport`, `player_rankings.sport` (enum columns), `leagues.sport` and `platform_leagues.sport` (string columns)
**Allowed values in enum-backed ranking/perspective tables:**

- `hockey`
- `football`
- `basketball`

**Semantic meaning:**

- `hockey`: Hockey/NHL domain.
- `football`: Football domain.
- `basketball`: Basketball domain.

**Notes:**

- Default value is `hockey`.
- League sport columns are strings, but current code defaults new internal/platform leagues to `hockey`.

### Stats Slice

**Name:** Stats slice
**Storage location(s):** Stats controller request validation; Discord command `enum_options.slice`
**Allowed values:**

- `total`
- `pgp`
- `p60`

**Semantic meaning:**

- `total`: Raw total stats.
- `pgp`: Per-game-played rate.
- `p60`: Per-60-minute rate.

Teams uses the same slice values for GF, GA, Hits, Blocks, SAT, HDSAT, Saves, SOG and PIM. GP, W, standings PTS, GAA and percentages retain their unsliced meanings. Its period selector supports the existing `season` and `range` values only.

### Stats Resource

**Name:** Stats resource
**Storage location(s):** Stats controller request validation; Discord command `enum_options.resource`
**Allowed values in StatsController:**

- `players`
- `units`

**Allowed values in seeded Discord command options:**

- `player`
- `unit`
- `team`

**Semantic meaning:**

- `players` / `player`: Player stats resource.
- `units` / `unit`: Unit stats resource.
- `team`: Team stats resource exposed in Discord command metadata.

**Notes:**

- There is a naming mismatch between HTTP stats validation (`players`, `units`) and seeded Discord command options (`player`, `unit`, `team`).
- Treat this as an integration boundary difference until unified by a code change and this document update.

### Stats Period

**Name:** Stats period
**Storage location(s):** Stats controller request validation; Discord command `enum_options.period`
**Allowed values in current `StatsController`:**

- `season`
- `range`
- `lastWeek`
- `thisWeek`
- `past30days`

**Allowed values in legacy/alternate `StatsController_org` and Discord command options:**

- `season`
- `range`
- `lastweek`
- `thisweek`
- `last30`

**Semantic meaning:**

- `season`: Full selected season.
- `range`: Explicit date range.
- `lastWeek` / `lastweek`: Previous week window.
- `thisWeek` / `thisweek`: Current week window.
- `past30days` / `last30`: Recent 30-day window.

**Notes:**

- Casing and naming differ between current controller validation and Discord/legacy metadata.
- New code should prefer the current `StatsController` values unless explicitly working on Discord command parsing.

---

## Discord

### Discord Command Handler Kind

**Name:** Discord command handler kind
**Storage location(s):** `discord_commands.handler_kind` (enum column)
**Allowed values:**

- `route`
- `service`
- `job`

**Semantic meaning:**

- `route`: Command dispatches to an application route.
- `service`: Command dispatches to a service handler.
- `job`: Command dispatches a queued job.

### Discord Command HTTP Method

**Name:** Discord command HTTP method
**Storage location(s):** `discord_commands.http_method` (nullable enum column)
**Allowed values:**

- `GET`
- `POST`

**Semantic meaning:**

- `GET`: Command route uses GET.
- `POST`: Command route uses POST.

**Notes:**

- May be `NULL` for service/job handlers.

### Discord Command Auth Scope

**Name:** Discord command auth scope
**Storage location(s):** `discord_commands.auth_scope` (string column)
**Allowed values currently seeded:**

- `user`

**Semantic meaning:**

- `user`: Command runs in the context of an authenticated/linked user.

**Notes:**

- The column is not database constrained.
- Add additional auth scopes here before seeding or using them.

---

## Community workspace tabs

**Storage:** Page-local Vue state; optional `/communities?tab=` query. No database enum.

Values: `home` (default), `members`, `leagues`, `connections`, `notifications`.
Unknown values resolve to `home`. Notifications manages saved report configuration.
League sections remain `home`, `draft`, `teams`, `transactions`, `setup`.

### Community report configuration vocabulary

Storage: `community_notification_configs`; validated by `CommunityNotificationCatalog`.
These values select future report intent; no report generation or delivery is active.

- `report_key`: `top_performers` (homepage Last Night's Top Performers report family);
  `leaders.goals`, `leaders.assists`, `leaders.sog`, `leaders.sat`, `leaders.ppp`,
  `leaders.ppg`, `leaders.pkg`, `leaders.hits`, `leaders.blocks`, `leaders.penalties`;
  `lines.goals`, `lines.corsi`, `lines.corsi_pct`, `lines.shifts`, `lines.toi`;
  `injuries.current`, `injuries.returned` (returns from injury);
  `goalies.gaa`, `goalies.sv_pct`, `goalies.shutouts`, `goalies.wins`, `goalies.gsax`;
  `rookies.goals`, `rookies.assists`, `rookies.points`, `rookies.sog`, `rookies.sat`;
  `advanced.points_per_game`, `advanced.xgf`, `advanced.corsi`, `advanced.cf_pct`, `advanced.toi`.
- `time_window`: `last_night`, `season`, `month`, `rolling_days`, `week`,
  `rolling_7_days`, `last_5_games`, `last_10_games`, `last_20_games`.
  `week` means Monday–Sunday; rolling days is 1–365. These are saved window choices,
  not a claim that an existing report provider supports every window yet.
- `aggregation`: `totals`, `averages`, `per_60`. Native percentage/rate reports
  permit averages only; performer and injury lists permit totals only.
- `entity`: `player`, `team`, `line`. Report catalog restricts eligible entities.
- `rookie_status`: `all`, `rookie`, `non_rookie`. Rookie reports require `rookie`;
  non-player entities require `all`.
- `position`: `all`, `F`, `D`, `G`, `skater`, `winger`, `C`. Goalies require `G`;
  non-player entities require `all`; skater-only reports exclude `G`.
- `frequency`: `daily`, `weekly`; `weekdays` uses 0=Sunday through 6=Saturday,
  distinct and sorted. Daily rows store an empty array. `delivery_time` is HH:mm
  in the saved IANA `timezone`; default editor values are 05:00 America/Toronto.
- `delivery_method`: `bot`, `webhook`. Bot delivery requires a connected server
  and available text channel. Webhook delivery references an owned
  `community_webhook_destinations` row and stores null Discord server/channel
  fields. Webhook destinations require only a name and HTTPS receiving URL.

No enabled flag or next-run admission is implied by a configuration row. These community destinations are separate from global
partner subscriptions and do not require an API client.

### Community manual notification delivery

Storage: `community_notification_deliveries.status`.

- `queued`: an explicit Send now request was admitted; its worker has not claimed it.
- `building`: the worker is preparing the saved report from stored facts.
- `sending`: the report is prepared and delivery is being attempted.
- `sent`: a webhook accepted the request, or Discord confirmed a message ID.
- `failed`: preparation, transport, worker execution or lease expiry prevented confirmation.

The event name is `community.report`, separate from `prediction.available`.
Client UUID `request_id` identifies one explicit action and deduplicates repeats.
Active states are queued/building/sending; they never imply completed delivery.
Saved schedules do not trigger these records. There is one delivery POST per
claimed attempt and no automatic HTTP replay; managers explicitly retry with a
new action after checking uncertain outcomes. Queue admission expires after an
hour; a claimed worker has five minutes, beyond the job's four-minute bound.

## Provider Accounts & Memberships

### Provider Account Provider

**Name:** Provider account provider
**Storage location(s):** `provider_accounts.provider`, `membership_tiers.provider`, `memberships.provider` (string columns)
**Allowed values currently used:**

- `patreon`

**Semantic meaning:**

- `patreon`: Patreon creator/campaign provider.

**Notes:**

- Provider account columns are string-backed, not database enums.
- Patreon OAuth, nightly sync, webhook handling, tier sync, and member sync all use `patreon`.

### Yahoo Fantasy Connection Status

**Name:** Yahoo Fantasy connection status
**Storage location(s):** `yahoo_fantasy_connections.status` (string column)
**Allowed values currently used:**

- `connected`
- `offline`

**Semantic meaning:**

- `connected`: Yahoo OAuth grant exists and token/API handling is expected to work.
- `offline`: Yahoo OAuth grant exists but token/API handling failed.

**Notes:**

- The column is not database constrained.
- `connected` is the database default for new Yahoo OAuth callbacks.

### Provider Account Status

**Name:** Provider account status
**Storage location(s):** `provider_accounts.status` (string column)
**Allowed values:**

- `disconnected`
- `connected`
- `offline`

**Semantic meaning:**

- `disconnected`: No active provider connection exists. This is the database default.
- `connected`: Provider account is connected and last sync/token flow succeeded.
- `offline`: Provider account exists but sync/token handling failed.

**Notes:**

- The column is not database constrained.
- Patreon connection writes `connected`; failed Patreon sync writes `offline`.

### Membership Status

**Name:** Membership status
**Storage location(s):** `memberships.status` (string column), `CommunityMemberRequest`, Patreon member status mapper
**Allowed values:**

- `active`
- `declined`
- `former_member`
- `deleted`

**Semantic meaning:**

- `active`: Member is currently active.
- `declined`: Provider reports a declined patron/member.
- `former_member`: Provider reports a former patron/member.
- `deleted`: Provider reports the member was deleted.

**Notes:**

- Database default is `active`.
- Manual community-member validation allows these four values.
- Patreon maps `declined_patron` -> `declined`, `former_patron` -> `former_member`, `deleted` -> `deleted`, and all other provider statuses -> `active`.

### Patreon Patron Status (External)

**Name:** Patreon patron status
**Storage location(s):** Incoming Patreon payload `attributes.patron_status`; not persisted directly
**Mapped external values:**

- `declined_patron`
- `former_patron`
- `deleted`

**Semantic meaning:**

- `declined_patron`: Maps to local membership status `declined`.
- `former_patron`: Maps to local membership status `former_member`.
- `deleted`: Maps to local membership status `deleted`.

**Notes:**

- Unknown or empty external status maps to local `active`.

### Membership Event Type

**Name:** Membership event type
**Storage location(s):** `membership_events.event_type` (string column)
**Allowed values currently emitted:**

- `tier.changed`
- `pledge.changed`
- `status.changed`
- `patreon.webhook`

**Semantic meaning:**

- `tier.changed`: Membership tier changed during sync.
- `pledge.changed`: Membership pledge amount changed during sync.
- `status.changed`: Membership status changed during sync.
- `patreon.webhook`: Patreon webhook was processed.

**Notes:**

- The column is not database constrained.

---

## User Preferences

### User Preference Key

**Name:** User preference key
**Storage location(s):** `user_preferences.key` (string column), `UserPreferencesController` validation
**Allowed values:**

- `notifications.discord.dm`
- `notifications.discord.channel`
- `notifications.discord.channel-name`

**Semantic meaning:**

- `notifications.discord.dm`: User preference for Discord direct-message notifications.
- `notifications.discord.channel`: User preference for Discord channel notifications.
- `notifications.discord.channel-name`: User preference for Discord channel name.

**Notes:**

- The column is string-backed but controller validation restricts writes to these keys.

---

## Fantrax Drafts

### Draft Source Type

**Name:** Draft source type
**Storage location(s):** `drafts.source_type` (string column)
**Allowed values currently emitted:**

- `platform_mirror`
- `dynastyiq_managed`
- `hybrid`

**Semantic meaning:**

- `platform_mirror`: Draft state is mirrored from an external platform draft.
- `dynastyiq_managed`: Draft picks are managed directly inside DynastyIQ.
- `hybrid`: Draft is managed in DynastyIQ for a connected platform league and may be exported or reconciled later.

**Notes:**

- The column is string-backed and not database constrained.

---

### Draft Status

**Name:** Draft status
**Storage location(s):** `drafts.status` (string column)
**Allowed values currently emitted:**

- `unknown`
- `scheduled`
- `live`
- `paused`
- `complete`

**Semantic meaning:**

- `unknown`: Draft status could not be determined.
- `scheduled`: Draft has not started.
- `live`: Draft is actively running.
- `paused`: Draft is temporarily stopped by a commissioner or system rule.
- `complete`: Draft has ended.

**Notes:**

- The column is string-backed and not database constrained.

---

### Draft Pick Status

**Name:** Draft pick status
**Storage location(s):** `draft_picks.status` (string column)
**Allowed values currently emitted:**

- `pending`
- `on_clock`
- `picked`
- `skipped`
- `expired`

**Semantic meaning:**

- `pending`: Pick is not yet active and no player has been selected.
- `on_clock`: Pick is the current active pick.
- `picked`: Pick has a selected player.
- `skipped`: Pick was intentionally skipped.
- `expired`: Pick clock elapsed without a selection.

**Notes:**

- The column is string-backed and not database constrained.

---

### Fantrax Draft State Status

**Name:** Fantrax draft state status
**Storage location(s):** `fantrax_draft_states.status` (string column)
**Allowed values currently emitted:**

- `unknown`
- `scheduled`
- `live`
- `complete`

**Semantic meaning:**

- `unknown`: Draft date/status could not be determined from the provider payload.
- `scheduled`: Draft date is in the future.
- `live`: Draft date has passed and Fantrax reports current draft picks.
- `complete`: Draft date has passed and Fantrax reports no current draft picks.

**Notes:**

- The column is string-backed and not database constrained.

---

### Cap Contract Projection Source

**Name:** Cap contract projection source
**Storage location(s):** `cap_contract_projections.source` (string column)
**Allowed values currently emitted:**

- `system`
- `user`

**Semantic meaning:**

- `system`: Projection is based on an application-generated planning default.
- `user`: Projection was edited and persisted by the current user.

**Notes:**

- The column is string-backed and not database constrained.

---

### Cap Contract Projection Basis

**Name:** Cap contract projection basis
**Storage location(s):** `cap_contract_projections.basis` (string column)
**Allowed values currently emitted:**

- `last_cap_hit`
- `manual`

**Semantic meaning:**

- `last_cap_hit`: Projection default was derived from the player's last expired cap hit.
- `manual`: Projection value was directly entered by the user.

**Notes:**

- The column is string-backed and not database constrained.

---

### NHLe League Factor Source

**Name:** NHLe league factor source
**Storage location(s):** `nhle_league_factors.source` (string column)
**Allowed values currently seeded:**

- `nl_ice_data`

**Semantic meaning:**

- `nl_ice_data`: NHLe league translation factors from NL Ice Data / Thibaud Chatel.

**Notes:**

- The column is string-backed and not database constrained.
- Source rows are versioned by `nhle_league_factors.source_version`.

---

### NHL Shot Attempt Result

**Name:** NHL shot attempt result
**Storage location(s):** `nhl_shot_attempts_facts.attempt_result` (string column)
**Allowed values currently emitted:**

- `goal`
- `saved_shot`
- `missed_shot`
- `blocked_shot`
- `penalty_shot`
- `unknown`

**Semantic meaning:**

- `goal`: Attempt resulted in a goal.
- `saved_shot`: Attempt reached the goalie or net context and did not score.
- `missed_shot`: Attempt was unblocked and missed the net.
- `blocked_shot`: Attempt was blocked before reaching the goalie or net context.
- `penalty_shot`: Regulation or overtime penalty-shot attempt tracked apart from normal in-play attempts.
- `unknown`: Source event qualifies as a shot attempt but does not map cleanly to a result.

**Notes:**

- The column is string-backed and not database constrained.
- Shootout attempts must not be mixed into normal game shot-attempt probability analysis.

---

### NHL Shot Attempt Fact Buckets

**Name:** NHL shot attempt fact buckets
**Storage location(s):** `nhl_shot_attempts_facts.*_bucket` (string columns)
**Allowed values currently emitted:**

- Distance buckets use `d_000_005`, `d_005_010`, continuing in five-foot ranges, plus `d_060_plus` and `unknown`.
- Angle buckets use folded absolute-angle ranges from `a_000_010` through `a_080_090`, plus `unknown`; folded angle treats `0` as straight-on through the net center and `90` as goal-line/sharp angle.
- Strength buckets: `ev`, `pp`, `pk`, `en`, `ps`, `unknown`.
- Shot type buckets: `wrist`, `snap`, `slap`, `backhand`, `tip`, `deflection`, `wrap`, `poke`, `other`, `unknown`.
- Rebound buckets: `rebound`, `not_rebound`, `unknown`.
- Rush buckets: `rush_attempt`, `rush_rebound`, `not_rush`, `unknown`.
- Net state buckets: `goalie_in_net`, `empty_net`, `unknown`.
- Score state buckets: `leading_by_2_plus`, `leading_by_1`, `tied`, `trailing_by_1`, `trailing_by_2_plus`, `unknown`.
- Period buckets: `p1`, `p2`, `p3`, `ot`, `other`, `unknown`.
- Time buckets: `early_period`, `middle_period`, `late_period`, `final_5`, `unknown`.
- Zone buckets: `offensive`, `neutral`, `defensive`, `unknown`.
- Shot side values: `left`, `right`, `center`, `unknown`; side is from the goalie perspective for the attacking net.
- Goalie hand matchup buckets: `shooter_l_vs_goalie_l`, `shooter_l_vs_goalie_r`, `shooter_r_vs_goalie_l`, `shooter_r_vs_goalie_r`, `unknown`.

**Semantic meaning:**

- Buckets are deterministic feature labels used for exploratory goal-rate analysis and future expected-goals models.
- Buckets do not imply high, medium, or low danger by themselves.
- Rush buckets distinguish direct transition attempts from rebounds that inherit rush context inside the rebound window.
- Shooter and goalie handedness, height, weight, and age-at-game snapshots are context features; `is_off_wing_attempt` is nullable when goalie-perspective side, shooter handedness, or classified shot type is unavailable.
- Unknown shot type rows remain valid raw facts and participate in predictive analysis and SAT model workflows. Null and blank shot types normalize to `unknown` in bucket keys; the label does not imply a blocked outcome.
- Model `training_filters.shot_type_bucket` records `include_unknown` for SAT samples or `exclude_other` for SOG samples. SOG samples still require `is_shot_on_goal = true`. Legacy `exclude_unknown` and `exclude_unknown_and_other` describe stored pre-change models until evaluation is rebuilt.
- Probability-derived danger labels must not be stored on `nhl_shot_attempts_facts`; HDSAT is stored only as an aggregate summary count after a shot attempt is matched to a latest goal-model bucket.

**Notes:**

- Bucket columns are string-backed and not database constrained.
- Sparse bucket combinations must be widened or backed off before they are used as probability estimates.

---

### NHL Faceoff Fact Buckets

**Name:** NHL faceoff fact buckets
**Storage location(s):** `nhl_faceoff_facts.*_bucket`, `nhl_faceoff_facts.winning_team_zone`, `nhl_faceoff_facts.losing_team_zone` (string columns)
**Allowed values currently emitted:**

- Zone values: `O`, `N`, `D`, `NULL`.
- Zone buckets: `offensive`, `neutral`, `defensive`, `unknown`.
- Strength buckets: `ev`, `pp`, `pk`, `so`, `unknown`.
- Advancement buckets: `advanced`, `held`, `retreated`, `unknown`.

**Semantic meaning:**

- Zone values are stored from the named team's perspective.
- `advanced` means the next meaningful event after the faceoff occurred in a more advanced zone from the winning team's perspective.
- `held` means the next meaningful event occurred in the same zone from the winning team's perspective.
- `retreated` means the next meaningful event occurred in a worse zone from the winning team's perspective.
- `unknown` means the source zone or next meaningful event zone was unavailable.

**Notes:**

- Faceoff fact buckets are descriptive analytics labels, not possession probability outputs.
- The columns are string-backed and not database constrained.

---

### NHL Shot Attempt Predictive Group

**Name:** NHL shot attempt predictive group
**Storage location(s):** `admin.nhl-shot-attempts.index` query parameter `predictive_group`
**Allowed values currently emitted:**

- `distance_shot_type`
- `distance_rebound`
- `distance_rush`
- `distance_strength_shot_type`
- `previous_event_timing`
- `shot_type_offwing_strength`

**Semantic meaning:**

- Predictive groups define fixed admin-only analysis cuts for inspecting observed goal rates from classified, non-empty-net, non-shootout shot-attempt facts.

**Notes:**

- Predictive groups are report modes, not stored model outputs.

---

### NHL Expected Goals Model Type

**Name:** NHL expected-goals model type
**Storage location(s):** `nhl_expected_goals_models.model_type` (string column)
**Allowed values currently emitted:**

- `bucket_smoothed`

**Semantic meaning:**

- `bucket_smoothed`: Explainable bucket fallback model that smooths observed goal rates toward the league baseline.

**Notes:**

- Future logistic or machine-learning model types must be added here before use.

---

### NHL Expected Goals Model Status

**Name:** NHL expected-goals model status
**Storage location(s):** `nhl_expected_goals_models.status` (string column)
**Allowed values currently emitted:**

- `queued`
- `running`
- `draft`
- `failed`

**Semantic meaning:**

- `queued`: Model build has been requested and is waiting for a queue worker.
- `running`: Model buckets or shot predictions are currently being generated.
- `draft`: Model output is available for admin review and historical analysis but is not approved for public/product use.
- `failed`: Model build failed before producing reviewable output.

---

### NHL Shot Attempt Prediction Target

**Name:** NHL shot attempt prediction target
**Storage location(s):** `nhl_expected_goals_models.prediction_target`, `nhl_shot_attempt_predictions.prediction_target`, `nhl_shot_attempt_model_scores.prediction_target` (string columns)
**Allowed values currently emitted:**

- `goal`
- `shot_on_goal`

**Semantic meaning:**

- `goal`: Probability that a shot-attempt sample reaches the configured goal target. In Eval SOG, this is P(goal | shot_on_goal, selected context).
- `shot_on_goal`: Probability that a SAT attempt becomes a shot on goal. In Eval SAT, this is P(shot_on_goal | SAT, selected context). Summed as xSOG in legacy scoring paths.

**Notes:**

- Run-aware Eval SOG queues the `goal` target on SOG rows.
- Run-aware Eval SAT queues the `shot_on_goal` target on SAT rows.
- `attempt_result` must not be used as a model input because it leaks the target outcome.

---

### NHL Shot Attempt Prediction Exclusion Reason

**Name:** NHL shot attempt prediction exclusion reason
**Storage location(s):** `nhl_shot_attempt_predictions.exclusion_reason` (nullable string column)
**Allowed values currently emitted:**

- `empty_net`
- `shootout`

**Semantic meaning:**

- `unknown_shot_type`: Legacy stored exclusion reason; new scoring no longer emits it. Rebuild scores to replace old exclusions.
- `empty_net`: Shot fact is excluded because normal goalie-facing xG does not apply.
- `shootout`: Shot fact is excluded because shootout attempts are not normal game-state attempts.

**Notes:**

- `NULL` means the shot attempt was scored by the model.

---

### NHL Player Projection Status

**Name:** NHL player projection status
**Storage location(s):** `nhl_player_season_projections.status`, `nhl_player_toi_projections.status`, `nhl_goalie_season_projections.status`, `nhl_goalie_workload_projections.status` (string columns)
**Allowed values:**

- `draft`
- `published`
- `archived`

**Semantic meaning:**

- `draft`: Projection output is available for admin review but is not approved for downstream product use.
- `published`: Projection output is approved for product/API consumption.
- `archived`: Projection output is retained for audit/history but should not be used as current output.

---

### NHL Automatic Goalie Refresh State

**Storage location:** `nhl_game_import_runs.payload.goalie_refresh.status`.

- `queued`: SAT goalie rating preparation is waiting for a worker or model build.
- `building`: A snapshot of stored SAT goalie training rates is being prepared.
- `ready`: A complete usable rating snapshot published successfully.
- `failed`: Rating preparation or publication failed.
- `skipped`: No named production SAT model has eligible Train seasons for this sync.

`RefreshNhlGoalieProjectionsJob.stage` uses `ratings`. Serialized `workload` and
`performance` values remain accepted for deployment compatibility and redirect
to rating preparation without building legacy season projections.

---

### NHL Player Projection Confidence Bucket

**Name:** NHL player projection confidence bucket
**Storage location(s):** `nhl_player_season_projections.confidence_bucket`, `nhl_player_toi_projections.confidence_bucket`, `nhl_goalie_season_projections.confidence_bucket`, `nhl_goalie_workload_projections.confidence_bucket` (nullable string columns)
**Allowed values:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Projection is based on limited or unstable source volume, missing context, or role uncertainty.
- `medium`: Projection has enough source volume for review but still carries meaningful uncertainty.
- `high`: Projection has strong source volume and stable inputs for the current first-pass model.

---

### NHL Goalie Workload Role Bucket

**Name:** NHL goalie workload role bucket
**Storage location(s):** `nhl_goalie_workload_projections.source_role_bucket`, `nhl_goalie_workload_projections.target_role_bucket` (nullable string columns)
**Allowed values currently emitted:**

- `workhorse_starter`
- `starter`
- `tandem_1a`
- `tandem_1b`
- `backup`
- `third_goalie`

**Semantic meaning:**

- `workhorse_starter`: Goalie workload projects at or above 55 starts.
- `starter`: Goalie workload projects from 45 to 54 starts.
- `tandem_1a`: Goalie workload projects from 38 to 44 starts.
- `tandem_1b`: Goalie workload projects from 30 to 37 starts.
- `backup`: Goalie workload projects from 15 to 29 starts.
- `third_goalie`: Goalie workload projects below 15 starts.

---

### NHL Goalie Workload Projection Flag

**Name:** NHL goalie workload projection flag
**Storage location(s):** `nhl_goalie_workload_projections.flags` (JSON arrays)
**Allowed values currently emitted:**

- `young_goalie_contract_discounted`
- `veteran_backup_behind_committed_starter`
- `source_workload_may_be_injury_inflated`
- `high_commitment_starter_rebound`
- `missing_source_usage`
- `missing_target_contract`
- `team_changed`

**Semantic meaning:**

- `young_goalie_contract_discounted`: Low contract value was discounted as a negative signal because the goalie is young or early in his NHL career.
- `veteran_backup_behind_committed_starter`: A veteran goalie is suppressed behind a teammate with a materially larger starter-level contract.
- `source_workload_may_be_injury_inflated`: Source starts were high despite backup-like contract/team context, suggesting prior workload may not be the planned target role.
- `high_commitment_starter_rebound`: Source starts were suppressed but team-relative cap share, career workload, age, and recent workload ceiling indicate intended starter usage.
- `missing_source_usage`: Source-season games/starts were unavailable.
- `missing_target_contract`: Target-season contract context was unavailable.
- `team_changed`: Source team and current target team differ.

---

### NHL Player Projection Flag

**Name:** NHL player projection flag
**Storage location(s):** `nhl_player_season_projections.flags`, `nhl_player_projection_profile_buckets.flags`, `nhl_goalie_projection_chance_buckets.flags` (JSON arrays)
**Allowed values currently emitted:**

- `limited_source_sat`
- `missing_toi_projection`
- `missing_source_toi`
- `projection_profile_tail_other`
- `missing_goalie_bucket_skill`
- `goalie_skill_matched_to_resolved_profile_bucket`

**Semantic meaning:**

- `limited_source_sat`: Source shot-attempt volume is below the first-pass confidence threshold.
- `missing_toi_projection`: No matching TOI projection row was available, so projected shot volume fell back to source opportunity.
- `missing_source_toi`: Source TOI was unavailable or zero, so projected shot volume fell back to unscaled source volume.
- `projection_profile_tail_other`: Projection bucket row is an aggregate Other tail for low-contribution profile buckets.
- `missing_goalie_bucket_skill`: Projection Other tail bucket did not have matching persisted goalie profile skill, so neutral goalie skill was used only for that retained tail.
- `goalie_skill_matched_to_resolved_profile_bucket`: Projected team defensive bucket used a compatible persisted goalie profile parent or Other bucket instead of an exact bucket-key match.

---

### NHL Expected Goals Bucket Strength

**Name:** NHL expected goals bucket strength
**Storage location(s):** `nhl_expected_goals_model_buckets.strength` (non-null enum column)
**Allowed values:**

- `all`: Combined-strength training sample; default for existing rows and existing writers.
- `ev`: Even-strength training sample.
- `pp`: Power-play training sample.
- `pk`: Penalty-kill training sample.

Eval SAT and Eval SOG rebuild the combined sample and each observed strength
partition under the same shot-context bucket keys. Probability lookup prefers the
attempt's strength and uses combined rows as fallback. Unknown strength uses the
combined rows. The unique identity includes strength; `bucket_key` continues to
identify the shot-context shape.

`nhl_expected_goals_models.feature_config.strength_probabilities` uses
`strength_bucket_v1` for this explicit strength-partition training and matching
contract. Missing metadata denotes a legacy combined model. Score/prediction
`matched_bucket_payload.strength` records the selected bucket's strength using
the values above, including combined fallback when used.

---

### NHL Expected Goals Bucket Confidence Bucket

**Name:** NHL expected goals bucket confidence bucket
**Storage location(s):** `nhl_expected_goals_model_buckets.confidence_bucket` (nullable string column)
**Allowed values currently emitted:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Trained probability bucket is mostly prior because direct attempts are small relative to the smoothing prior.
- `medium`: Trained probability bucket blends meaningful direct attempts with meaningful prior shrinkage.
- `high`: Trained probability bucket is mostly direct evidence and uses little prior shrinkage.

---

### NHL Goalie Chance Profile Confidence Bucket

**Name:** NHL goalie chance profile confidence bucket
**Storage location(s):** `nhl_goalie_chance_profile_buckets.confidence_bucket` (nullable string column)
**Allowed values:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Historical goalie chance bucket required substantial empirical-Bayes shrinkage toward a parent bucket.
- `medium`: Historical goalie chance bucket required moderate empirical-Bayes shrinkage toward a parent bucket.
- `high`: Historical goalie chance bucket is mostly driven by its direct bucket sample.

---

### NHL Goalie Chance Profile Flag

**Name:** NHL goalie chance profile flag
**Storage location(s):** `nhl_goalie_chance_profile_buckets.flags` (JSON arrays)
**Allowed values currently emitted:**

- `limited_goalie_bucket_sat_against`
- `goalie_bucket_league_baseline`
- `goalie_bucket_shrunk_to_parent`
- `goalie_profile_low_sample_neutral_fallback`
- `goalie_profile_no_source_sample`

**Semantic meaning:**

- `limited_goalie_bucket_sat_against`: Goalie-facing bucket required substantial parent shrinkage and has low direct-sample confidence.
- `goalie_bucket_league_baseline`: Goalie-facing chance profile used the final league-baseline bucket as its prior source.
- `goalie_bucket_shrunk_to_parent`: Stored probability rates were blended with a broader parent bucket prior.
- `goalie_profile_low_sample_neutral_fallback`: Active goalie did not meet the source-season sample threshold, so a persisted neutral fallback profile row was written.
- `goalie_profile_no_source_sample`: Active goalie had no usable source-season goalie shot-attempt sample for the selected model/game type.

---

### NHL Skater Defensive Chance Profile Flag

**Name:** NHL skater defensive chance profile flag
**Storage location(s):** `nhl_skater_defensive_chance_profile_buckets.flags` (JSON arrays)
**Allowed values currently emitted:**

- `limited_skater_defensive_bucket_sat_against`
- `skater_defensive_bucket_league_baseline`
- `skater_defensive_bucket_shrunk_to_parent`
- `missing_skater_defensive_source_toi`

**Semantic meaning:**

- `limited_skater_defensive_bucket_sat_against`: Skater on-ice defensive bucket required substantial parent shrinkage and has low direct-sample confidence.
- `skater_defensive_bucket_league_baseline`: Skater on-ice defensive chance profile used the final league-baseline bucket as its prior source.
- `skater_defensive_bucket_shrunk_to_parent`: Stored probability rates were blended with a broader parent bucket prior.
- `missing_skater_defensive_source_toi`: Source TOI was unavailable or zero, so per-60 defensive profile rates could not be calculated.

---

### NHL Skater Defensive Chance Profile Confidence Bucket

**Name:** NHL skater defensive chance profile confidence bucket
**Storage location(s):** `nhl_skater_defensive_chance_profile_buckets.confidence_bucket` (nullable string column)
**Allowed values:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Historical skater on-ice defensive chance bucket required substantial empirical-Bayes shrinkage toward a parent bucket.
- `medium`: Historical skater on-ice defensive chance bucket required moderate empirical-Bayes shrinkage toward a parent bucket.
- `high`: Historical skater on-ice defensive chance bucket is mostly driven by its direct bucket sample.

---

### NHL Skater Offensive Chance Profile Flag

**Name:** NHL skater offensive chance profile flag
**Storage location(s):** `nhl_skater_offensive_chance_profile_buckets.flags` (JSON arrays)
**Allowed values currently emitted:**

- `limited_skater_offensive_bucket_sat_for`
- `skater_offensive_bucket_league_baseline`
- `skater_offensive_bucket_shrunk_to_parent`
- `missing_skater_offensive_source_toi`

**Semantic meaning:**

- `limited_skater_offensive_bucket_sat_for`: Skater offensive bucket required substantial parent shrinkage and has low direct-sample confidence.
- `skater_offensive_bucket_league_baseline`: Skater offensive chance profile used the final league-baseline bucket as its prior source.
- `skater_offensive_bucket_shrunk_to_parent`: Stored probability rates were blended with a broader parent bucket prior.
- `missing_skater_offensive_source_toi`: Source TOI was unavailable or zero, so per-60 offensive profile rates could not be calculated.

---

### NHL Skater Offensive Chance Profile Confidence Bucket

**Name:** NHL skater offensive chance profile confidence bucket
**Storage location(s):** `nhl_skater_offensive_chance_profile_buckets.confidence_bucket` (nullable string column)
**Allowed values:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Historical skater offensive chance bucket required substantial empirical-Bayes shrinkage toward a parent bucket.
- `medium`: Historical skater offensive chance bucket required moderate empirical-Bayes shrinkage toward a parent bucket.
- `high`: Historical skater offensive chance bucket is mostly driven by its direct bucket sample.

---

### NHL Game Context SAT Profile Confidence Bucket

**Name:** NHL game context SAT profile confidence bucket
**Storage location(s):** `nhl_official_sat_profile_buckets.confidence_bucket`, `nhl_staff_sat_profile_buckets.confidence_bucket`, `nhl_official_sat_aggregate_profile_buckets.confidence_bucket`, `nhl_staff_sat_aggregate_profile_buckets.confidence_bucket` (nullable string columns)
**Allowed values:**

- `low`
- `medium`
- `high`

**Semantic meaning:**

- `low`: Historical game-context SAT bucket required substantial empirical-Bayes shrinkage toward a parent bucket.
- `medium`: Historical game-context SAT bucket required moderate empirical-Bayes shrinkage toward a parent bucket.
- `high`: Historical game-context SAT bucket is mostly driven by its direct bucket sample.

---

### NHL SAT Model Entity Profile Type

**Name:** NHL SAT model entity profile type
**Storage location(s):** `nhl_sat_model_entity_profile_buckets.profile_type`, `nhl_sat_model_entity_test_profile_buckets.profile_type`, `nhl_sat_model_entity_rate_projection_buckets.profile_type`, `nhl_sat_model_entity_rate_comparison_buckets.profile_type`, `nhl_sat_model_entity_rate_comparison_aggregates.profile_type`, `nhl_sat_model_entity_toi_projections.profile_type` (string columns)
**Allowed values:**

- `skater_offense`
- `skater_defense`
- `goalie_faced`
- `team_offense`
- `team_defense`
- `staff_offense`
- `staff_defense`
- `official`

**Semantic meaning:**

- `skater_offense`: Shot attempts taken by a skater.
- `skater_defense`: Shot attempts taken against a skater while on ice.
- `goalie_faced`: Shot attempts faced by a goalie.
- `team_offense`: Shot attempts taken by a team.
- `team_defense`: Shot attempts taken by opponents against a team.
- `staff_offense`: Shot attempts taken by the staff member's assigned team.
- `staff_defense`: Shot attempts taken by opponents against the staff member's assigned team.
- `official`: Shot attempts associated with an official assignment context.

---

### NHL SAT Model Profile Strength

**Storage location(s):** `nhl_sat_model_entity_profile_buckets.strength`, `nhl_sat_model_entity_test_profile_buckets.strength` (string columns)

**Allowed values:**

- `all`
- `ev`
- `pp`
- `pk`

**Semantic meaning:** Historical player bucket evidence partitioned by all situations, even strength, power play, or penalty kill. Existing rate projections consume only `all` until strength-specific bucket forecasting is approved.

---

### NHL Game Context SAT Profile Flag

**Name:** NHL game context SAT profile flag
**Storage location(s):** `nhl_official_sat_profile_buckets.flags`, `nhl_staff_sat_profile_buckets.flags`, `nhl_official_sat_aggregate_profile_buckets.flags`, `nhl_staff_sat_aggregate_profile_buckets.flags` (JSON arrays)
**Allowed values currently emitted:**

- `limited_context_bucket_sat`
- `high_context_bucket_shrinkage`
- `merged_context_sat_buckets`
- `aggregate_contains_shrunk_bucket_rates`

**Semantic meaning:**

- `limited_context_bucket_sat`: Official or staff SAT bucket required substantial parent shrinkage and has low direct-sample confidence.
- `high_context_bucket_shrinkage`: Stored probability rates were heavily blended with a broader parent bucket prior.
- `merged_context_sat_buckets`: Readable aggregate profile bucket combines more than one exact SAT profile bucket.
- `aggregate_contains_shrunk_bucket_rates`: Aggregate profile probability rate contains exact buckets whose rates still include material shrinkage.

---

### NHL Staff SAT Profile Team Context

**Name:** NHL staff SAT profile team context
**Storage location(s):** `nhl_staff_sat_profile_buckets.team_context` (string column)
**Allowed values:**

- `offense`
- `defense`

**Semantic meaning:**

- `offense`: Shot attempts were taken by the staff member's assigned team.
- `defense`: Shot attempts were taken by the opponent against the staff member's assigned team.

---

### NHL Player TOI Projection Role Bucket

**Name:** NHL player TOI projection role bucket
**Storage location(s):** `nhl_player_toi_projections.source_role_bucket`, `nhl_player_toi_projections.target_role_bucket`, `nhl_sat_model_entity_toi_projections.source_role_bucket`, `nhl_sat_model_entity_toi_projections.target_role_bucket` (nullable string columns)
**Allowed values currently emitted:**

- `top6_f`
- `middle6_f`
- `bottom6_f`
- `depth_f`
- `top4_d`
- `third_pair_d`
- `depth_d`

**Semantic meaning:**

- `top6_f`: Forward ranked as a top-six current team forward by prior-season production context.
- `middle6_f`: Forward ranked in the next usage tier by prior-season production context.
- `bottom6_f`: Forward ranked in a lower regular lineup tier by prior-season production context.
- `depth_f`: Forward outside the projected regular lineup tier.
- `top4_d`: Defenseman ranked as a top-four current team defenseman by prior-season production context.
- `third_pair_d`: Defenseman ranked in a third-pair tier by prior-season production context.
- `depth_d`: Defenseman outside the projected regular lineup tier.

---

### NHL Season Stats API Stat Group

**Name:** NHL season stats API stat group
**Storage location(s):** `GET /api/nhl-season-stats` query parameter `stat_group`, payload `stat_types[].stat_group`, `player_stats[].stat_group`, `player_stat_features[].stat_group`
**Allowed values currently emitted:**

- `basic`
- `on_ice`
- `expected`

**Semantic meaning:**

- `basic`: Player boxscore and season-summary totals.
- `on_ice`: Player on-ice event counts while the player was on the ice.
- `expected`: Shot-attempt probability outputs and derived xG/xSOG metrics.

---

### NHL Season Stats API Window Key

**Name:** NHL season stats API window key
**Storage location(s):** `GET /api/nhl-season-stats` query parameter `window_key`, payload `player_stats[].window_key`, `player_stat_features[].window_key`, `player_stat_features[].baseline_window_key`
**Allowed values currently emitted:**

- `season`
- `last_5`
- `last_10`
- `last_20`

**Semantic meaning:**

- `season`: Full requested season and game type.
- `last_5`: Most recent 5 qualifying player games in the requested season and game type.
- `last_10`: Most recent 10 qualifying player games in the requested season and game type.
- `last_20`: Most recent 20 qualifying player games in the requested season and game type.

---

### NHL Season Stats API Stat Slug

**Name:** NHL season stats API stat slug
**Storage location(s):** `GET /api/nhl-season-stats` payload `stat_types[].slug`, `player_stats[].stat_slug`, `player_stat_features[].stat_slug`
**Allowed values currently emitted:**

- `games_played`
- `goals`
- `assists`
- `points`
- `shots_on_goal`
- `sat`
- `toi_seconds`
- `goalie_starts`
- `goalie_relief_appearances`
- `goalie_wins`
- `goalie_losses`
- `goalie_ot_losses`
- `goalie_overtime_wins`
- `goalie_shootout_wins`
- `goalie_shootout_losses`
- `goalie_shots_against`
- `goalie_saves`
- `goalie_goals_against`
- `goalie_save_percentage`
- `goalie_goals_against_average`
- `goalie_shutouts`
- `goalie_quality_starts`
- `goalie_really_bad_starts`
- `goalie_quality_start_percentage`
- `on_ice_toi_seconds`
- `on_ice_gf`
- `on_ice_ga`
- `on_ice_sf`
- `on_ice_sa`
- `on_ice_satf`
- `on_ice_sata`
- `ixg`
- `xsog`
- `xg_per_sat`
- `xsog_per_sat`
- `sog_minus_xsog`
- `goals_minus_ixg`
- `ixg_share`
- `on_ice_xgf`
- `on_ice_xga`
- `on_ice_xg_pct`
- `on_ice_xg_diff`
- `goalie_sata`
- `goalie_xga`
- `goalie_xsoga`
- `goalie_xsaves`
- `goalie_gsax`
- `goalie_xsave_percentage`

**Notes:**

- The payload sends `league_abbrev` instead of a consumer-owned `league_id`.
- gner8 resolves `league_abbrev`, `season_key`, `nhl_player_id`, and `stat_slug` to its local database ids.
- Goalie-specific stats use `goalie_`-prefixed slugs and the same `player_stats[]` row shape as skater stats.

---

### NHL Game Import Process Scope

**Name:** NHL game import process scope
**Storage location(s):** `nhl_game_import_runs.payload.process_scope` (JSON string value)
**Allowed values currently emitted:**

- `faceoffs`
- `refs_staff`
- `on_ice`
- `shots`

**Semantic meaning:**

- `faceoffs`: Process run was queued from Game Imports to upsert `nhl_faceoff_facts` from already imported play-by-play and event-to-unit links without running provider fetches or the full NHL import pipeline.
- `refs_staff`: Process run was queued from Game Imports to refresh right-rail referees, linesmen, and head coaches for already discovered games without running the full NHL import pipeline.
- `shots`: Process run was queued from Game Imports to upsert `nhl_shot_attempts_facts` from already imported play-by-play without running provider fetches or the full NHL import pipeline.

- `on_ice`: Explicit derived on-ice rebuild from stored PBP, boxscores and raw shifts. Runs shift units, event linking, HTML verification, on-ice summaries and validation, then queues separately tracked season sync/cache preparation. It does not rebuild SAT facts or train SAT models.

**Notes:**

- Missing `process_scope` means the run follows the standard Game Imports behavior for its action and payload.
- The value is payload-backed and not database constrained.

---

### NHL Game Import Repair Type

**Name:** NHL game import repair type
**Storage location(s):** `nhl_game_import_runs.payload.repair` (JSON string value)
**Allowed values currently emitted:**

- `duplicate_pbp`
- `duplicate_pbp_rebuild`

**Semantic meaning:**

- `duplicate_pbp`: Scan for and remove duplicate `play_by_plays` rows for the same NHL game/event natural key.
- `duplicate_pbp_rebuild`: Explicitly rebuild games affected by a completed duplicate-PBP repair.

**Notes:**

- Duplicate-PBP row removal must not automatically queue affected-game rebuilds.
- Rebuild progress belongs to `duplicate_pbp_rebuild` runs.

---

### NHL Game Prediction Player Projection Source

**Name:** NHL game prediction player projection source
**Storage location(s):** Request-time `teams.*.roster[].projection_source`
**Allowed values:**

- `nhl_projection`
- `sat_model`: Same-run predicted SAT/60 buckets with TOI/GP. SOG and goal outcomes use personal historical bucket conversion, then bucket-average fallback; valid observed zeros do not trigger fallback.
- `nhle_non_nhl_history`
- `replacement_level`
- `line_peer_average`

`line_peer_average` is restricted to unresolved F4 or D3 lineup rows with at
least one resolved peer in the same line or pair.

---

## Conflicts / Ambiguities Report

### NHL Player Availability

- `nhl_player_injuries.availability` and `nhl_player_injury_observations.availability`: `available`, `out`, `questionable`, `unknown`.
- Injury evidence levels: `suspected`, `reported`, `corroborated`, `confirmed_unavailable`, `confirmed_available`.
- Anticipated-return precision: `exact_date`, `not_before`, `season_start`, `indefinite`, `unknown`.
- Starting-goalie observation status: `confirmed`, `expected`, `unknown`.
- Starting-goalie observation provider: `rotowire`, `public_lineup`, `nhl_boxscore`, `manual` (super-admin game-specific selection or validated UI/API lineup G1).
- Starting-goalie selection source: `provided`, `manual_starter_override`, `nhl_boxscore`, `starting_goalie_observation`, `goalie_projection`, `workload_projection`, `prediction_starter`.
  `manual_starter_override` records selected manual attribution, not permanent priority over newer eligible provider reports.
  `prediction_starter` means the diagnostic payload reuses the forecast's already-selected goalie identity without independently resolving a starter.

The following enum-like areas are intentionally documented because they are not fully constrained in the database or are inconsistent across code paths:

- `players.status` is a string with default `active`; migration comments mention possible future values but no code-level validation currently canonicalizes them.
- `provider_accounts.status` is a string with default `disconnected`; code also writes `connected` and `offline`.
- `league_platform_league.status` is a string; active binding reads filter for `active`.
- Stats resource values differ between HTTP validation (`players`, `units`) and Discord command metadata (`player`, `unit`, `team`).
- Stats period values differ in casing/naming between current stats validation (`lastWeek`, `thisWeek`, `past30days`) and legacy/Discord metadata (`lastweek`, `thisweek`, `last30`).

## Lineups Test Sources

The optional `source` query parameter on `/lineups-test` and its game/lineup payload routes accepts:

- `highlightly` (default): Highlightly games and match lineups.
- `capwages`: DIQ's stored game schedule and current CapWages team lineups.

These values select the test-page data source only; they do not add canonical lineup evidence providers.

## Custom NHL game-prediction records

`nhl_custom_game_prediction_runs.algorithm_version` uses `custom_ev_pp_v1` for
the first executable isolated EV/PP replay. `custom_ev_pp_v2` identifies the
shared default calculator with fallback-filled inputs for all requested games.
`custom_ev_pp_v3` adds the all-quarter L5 team-win-percentage EV production
adjustment at weight 0.50. `custom_ev_pp_v4` adds the adopted EV Train
bucket-volume reliability conversion. `custom_ev_pp_pk_v5` adds the PK scoring lane with a neutral goalie stage; `saved_pregame_checkpointed_v13` invalidates prepared inputs without PK history. `custom_ev_pp_pk_v6` connects committed strength-specific smoothed Train profile references to existing league conversion components; `saved_pregame_checkpointed_v14` isolates inputs prepared before that integration. Earlier revisions retain their original algorithm.

Private conversion-profile provenance uses `smoothed_train_profiles` or
`raw_train_fallback`. Unavailable-profile reasons are
`missing_or_stale_skater_profiles`, `skater_profile_build_not_complete`,
`missing_evaluated_models`, `evaluation_revision_mismatch`,
`profile_row_provenance_or_counts_mismatch`, `missing_strength_profile_rows`,
and `profile_sources_changed_during_load`. Per-bucket smoothed league sources
are `smoothed_train_league_bucket` and `smoothed_train_league_strength`;
existing personal, raw-league and EV blend labels remain valid.

The frozen run definition records
its schedule mode and coefficient horizon; changing those inputs creates a new
run rather than rewriting earlier predictions.

`nhl_custom_game_prediction_runs.status` accepts `queued`, `running`, `complete`,
and `failed`. A run is distinct from SAT engine, stack, and next-game evaluation
statuses.

The season checkpoint's additive presentation `stage` accepts `collect`, `fit`,
`history`, `predictions`, and `complete`. This does not replace its internal
replay `phase` or run status. Stage `unit` is `games` or `buckets`; `processed`
and nullable `total` describe only that stage. Historical preparation counts
are separate from completed Test predictions. Missing legacy totals stay null.


`nhl_custom_game_predictions.status` accepts `pending`, `complete`, `excluded`,
and `failed`.

`nhl_custom_game_predictions.recommendation` stores either the selected NHL team
abbreviation or `OT`. `OT` means the custom model did not identify a clear
winner; it is not a tie result. `actual_winner` stores `home` or `away` after a
final game.

`nhl_custom_game_prediction_teams.venue` stores `home` or `away`.
`player_role` stores `skater` or `goalie`.

The v1 command's `lineup_source` is `historical_participants`. Its internal
skater `role` is `F` or `D` for the schedule adjustment; these do not replace
the relational `player_role`. Report variants are `with_schedule` and
`without_schedule`. Confidence calibration is `unavailable` until agreed.

Current API/admin forecasts use `custom_pregame` for roster projection source.
Requested-date lineup sources include `anticipated_lineup`, `projected_roster`,
`last_known_lineup` and `provided_roster`; historical replay retains
`historical_participants`. Observed input completeness remains diagnostic;
effective completion is one hundred percent after matching-source fallbacks.
Confidence remains nullable and separate from completion and win probability.
The shared calculator supplies new partner/admin predictions through existing
response envelopes; prior algorithm records retain their historical meaning.

Prediction payload `anticipated_lineups.{side}.prediction_source` reuses these
same source values and describes the calculated roster, not a later live lookup.
This adds no new source or injury-status vocabulary.

### Partner X post lookup usage

- `integration_api_usage_logs.operation`: `nhl_lineup_post_lookup` records a targeted X post retrieval for a manual partner lineup submission, distinct from timeline discovery usage.
# Prediction input service values

- `bucket_projection_source`: `sat_model`, `historical_fallback`, or `bucket_average` (pooled training profiles when personal volume is unavailable).
- Defensive bucket `projection_source` additionally supports `third_line_average`: missing personal history or usable opportunity uses F3/D3 peer rates and TOI. Cohort selection and empty-pool behavior are governed by `NhlPredictionInputServices.yaml`. `defensive_toi_seconds` records the opportunity used before five-skater normalization.
- `on_target_sources` and `finishing_sources`: lists of `historical_fallback` or `bucket_average` identifying the selected historical SOG/SAT and goals/SOG sources. Empty lists indicate provenance is carried by the volume fallback. `sat_model` remains a legacy outcome-source value in saved prediction-first experiment payloads but is no longer emitted for these conversion lists; attempt `bucket_projection_source` may still be `sat_model`.
- Goalie `projection_strength`: existing `ev` and `pk`, plus `all` for SAT-model full-game buckets.
- Goalie payload `projection_source` supports `sat_model` when the selected SAT run supplies the bucket response and confidence; this does not claim a dedicated goalie forecast model exists. Historical-only payloads retain `goalie_model` and `league_average`.
- Model goalie skill provenance: `model_history` (exact bucket) or `neutral_missing_bucket` (no exact-bucket history; neutral league-average skill). Existing persisted `model_history_fallback` denotes the older same-run goalie aggregate fallback and is no longer emitted by the static prediction service.
- `volume_basis` in storage and `projection_volume_basis` in goalie payloads: `all` identifies full-game volume that must not receive an additional historical PK contribution. Legacy EV/PK goalie payload splits are null for this basis.


## SAT combined prediction build state

Storage: `nhl_model_runs.metrics.prediction_build`.

- `stage`: `profiles`, `rates`, `toi` (Profiles, /60, TOI/GP respectively).
- `status`: `running`, `complete`, `failed`.
- `id`: unique build identifier; callbacks must match both identifier and active stage.
- `started_at`, `completed_at`: ISO timestamps; completion is set only on final success or failure.
- `error`: bounded failure explanation; the failed stage remains recorded.

The model run itself remains `running` between successful stages. Existing per-stage entity counters and timestamps are reused. Broadcast reasons `predictions-updated`, `predictions-progress`, and `predictions-failed` refresh the existing admin row; they do not authorize another build.

## SAT profile build state

Storage: `nhl_model_runs.metrics.profile_build`, shared by standalone Profiles and the profiles stage of Build Predictions.

- `id`: owning profile build identifier; matches `prediction_build.id` for a combined build.
- `status`: `running`, `complete`, `failed`.
- `dispatched`, `initialized`, `loading_complete`: boolean checkpoints for parent dispatch, output initialization, and completed entity discovery.
- `partitions`: profile-type/season descriptors; a null `season_id` means the aggregate training profile.
- `loaded_pages`: page receipt map keyed by deterministic partition/cursor hashes; values are `true`.
- `completed_pages`: completion strings keyed by page receipt hash. Each string has 100 positions (`0` pending, `1` committed), one per entity slot. These suppress duplicate entity progress, including entities that produce zero output rows, without storing one hash per entity.
- `error`: bounded standalone failure explanation. Combined failures also use the existing `prediction_build.error` field.

Profile queued counters count discovered entities, not loaders, and grow during discovery. `profiles_completed_at` is cleared on a fresh build and remains null on failure. A historical timestamp without a successful identified build does not qualify profiles for a new /60 build.

**End of ENUMS**


## Statistics dashboard views and metrics

`/stats?view=` accepts `leaders` (default), `skaters`, `goalies`, and `teams`.
Existing explicit `perspective` links retain the matching table view.

Dashboard metric keys: `points`, `goals`, `assists`, `ppg` (player points/game),
`pts_pg` (the stats table's player points/game, derived from unsliced totals),
`sog`, `hits`, `ppp` (power-play points), `blocks`, `pim` (penalty minutes), `toi` (seconds/game), `gaa`, `sv_pct`, `quality_starts`, `quality_start_pct` (quality starts/starts, percentage), `saves` (total), `gsax` (goals saved above expected), `ev_sv_pct` (EV saves/shots faced, percentage), `shutouts`, `wins`, `xgf`,
`corsi`, `cf_pct`, `gf_pg`, `ga_pg`, `ppg_pg` (team PP goals/game), `up`, `down`,
`breakout`, `gf`, `shifts`, and `toi_seconds`. These are browser read-model keys,
not new persisted stat types or prediction-engine settings.


Public statistics preparation cache states are `missing` and `ready` on public
snapshot reads. Season-sync `payload.stats_cache.status` is `queued`, `building`,
`ready`, or `failed`; its batch identity is stored alongside that status. These
are preparation metadata, separate from canonical import-run statuses.
RefreshNhlStatsDashboardJob targets include existing dashboard views plus internal
`highlights` and `table` tasks; `table` carries a guest-visible perspective ID and
game type. They do not add public `/stats?view=` values.

### NHL PBP revision actions

`nhl_pbp_event_revisions.action`: `added`, `changed`, `withdrawn`. Restoring a withdrawn event records `changed` with its restored payload.

### NHL live statistics queue

`nhl-live-stats` processes changed game snapshots independently of the bounded `nhl-live` provider polling queue.

### Public game goal-strength badges

`goal_strength` on public goal events is nullable: `PPG` (power play), `SHG` (shorthanded), `EVG` (even strength), or `ENG` (empty net). Missing or invalid manpower evidence leaves the badge unavailable.


### Incremental NHL pregame updates

Canonical player history additionally supports `last_3` in snapshot JSON and `l3`
in normalized metric rows and dependency windows. It follows the same strictly
prior appearance rules as `last_5` / `l5`, `last_10` / `l10` and `last_20` / `l20`.
`sog_per_game` is numeric shots divided by actual appearance games, rounded to four
decimal places, or null for empty/unavailable history. It is a rate, not a
probability. `ALL` uses unfiltered full-game summary SOG; `EV`, `PP` and `PK` use
their matching shot facts and exposure. Filtered evaluation totals retain their
evaluation scope. Hygiene groups this metric under existing `shots`.
Scheduled `auto_sync` options now carry `target_date`, the frozen Toronto calendar
date being prepared; this is independent of the run's historical Train inputs.
The admin Pregame inspector's optional `metric` filter accepts `sog`,
`sog_per_game`, or `sog_per_60`; absent/null preserves its all-metrics read.

Existing `nhl_pregame_context_runs.options.trigger` additionally accepts
`manual_update` for the model-row Update Pregame action; `auto_sync` retains its
scheduled meaning. Both use `only_missing=true`. `options.up_to_date=true`
identifies a completed empty missing-work selection. Updates keep the existing
`backfill` action and run statuses; no new schema or action enum is introduced.


## Operational prediction preparation

- Internal prediction preparation `checkpoint_format`: `1` denotes partitioned, checksummed cache state with a commit-last progress manifest. An absent field denotes the legacy reader-object format, converted at its current cursor when the source fingerprint matches. Other format values fail explicitly. This storage format does not change the algorithm or `input_pipeline_version` and is not a public API field.
- Internal game preparation additionally uses `refresh_lineups` and `refresh_targets` to re-resolve target inputs while retaining matching completed history, and `prepared` for retained historical state after input publication. Reader phases `player_history` and `player_references` page only added-player appearances and their historical defensive references. These phases may appear in existing preparation progress metadata; they do not change prediction/revision statuses. Historical fingerprints exclude target-only lineup, starter and context changes, while the complete ready-input fingerprint continues to include them.
- `nhl-custom-prediction.input_pipeline_version`: `saved_pregame_checkpointed_v12`
  identifies data-first operational context selection, source-age-adjusted
  `days_away` and post-publication scoped context repair. It supersedes v11 and additionally identifies independent per-game,
  bounded preparation and source-evidence pages. Prepared cache namespace
  `game-v6` isolates old date-wide checkpoints. That activity change retained `custom_ev_pp_v4`; current scoring versions are listed under Custom NHL game-prediction records.
- Calculator `goal_sources.EV`: `train_bucket_reliability`; PP remains `season_to_date`.
  Prepared bucket `goal_source` adds `train_player_bucket` and
  `train_player_team_league_blend`, with existing `train_league_bucket` and
  `train_league_strength` values retained for fallback. Private EV bucket
  `goal_conversion` records `train_sat`, `minimum_train_sat`, `weights` and
  `probabilities`; component keys are `player`, `team`, `league`. Existing
  `personal_goal_sample` is the selected goal source's SOG denominator, now
  personal Train for EV. These are audit inputs, not public confidence fields.
- `nhl_pregame_context_runs.options.trigger`: `prediction` identifies an explicit
  prediction dependency. Existing `manual_update` and `auto_sync` keep their meaning.
- Prediction run options `game_ids`, `prediction_evidence` and
  `prediction_participants` scope selected games and freeze source fingerprints,
  cutoffs and anticipated identities. They use existing options storage.
- Additional anticipated `participant_source` values are `anticipated_lineup`,
  `projected_roster`, `last_known_lineup`, `provided_roster`, `historical_participants` and
  `anticipated_goalie`; completed imports retain `completed_game_summary`.
- HTTP prediction `status: preparing` is a transient HTTP 202 response with
  `prediction_available: false` and `Retry-After: 15`, not a database run status.
  Pending manual game work retains the existing `queued` state.
- Context prediction evidence additionally stores `history_fingerprint` separately from the complete participant fingerprint; private run evidence retains `history_identity` to verify older snapshots without a blanket rebuild.
- Private context-run option `prediction_context_gaps.{nhl_game_id}` stores
  `ready`, `teams_ready` and `missing_players` (NHL player/team ID pairs) at admission.
  It is diagnostic coverage, not a new lifecycle state or participant authority.
- Private context-run option `prediction_league_references.{cutoff}.{entity_type}`
  binds the source `run_id`, `run_day_id`, `source` fingerprint and `average_ids`.
  Existing `team`/`player` entity types and completion states retain their meaning.
  It references retained completed populations without duplicating saved averages.

- Private result-evidence version `result_values_v1` fingerprints selected completed-game
  statistical fields and summary values. Polling/creation/update timestamps are
  excluded from those value fingerprints; completed import publication and processed PBP revisions remain
  separate invalidators for derived shot/strength facts.


### Prepared prediction delivery metadata

Existing preparation-build `metadata.delivery` may contain `generation` (nonnegative
integer), `state` (`queued`, `running`, `waiting`, `prepared`, `failed`), `phase`
(bounded execution description), `started_at`, `deadline_at`, `finished_at`,
`recoveries`, `recovered_at`, `recovery_reason`, `recovery_checkpoint` and `error`.
Times are ISO-8601 UTC; unfinished/cleared deadlines may be null. The checkpoint
fingerprint binds the recovery budget to phase, cursor and saved checkpoint.
Generation zero includes older serialized deliveries with no generation property.
Build metadata may also contain `inherited_history_build_id`, the compatible
published population whose frozen source snapshot initializes a daily continuation.
Generation-aware uniqueness adds `:generation:<integer>` after the existing
build/urgency identity. Execution exclusion remains build-wide across generations
and urgency. The health read exposes only the bounded delivery display fields,
not arbitrary metadata or recovery fingerprints. These fields do not introduce
new prediction statuses or alter stored statistical values.

### Prepared schedule snapshot keys

`nhl_schedule_snapshots.snapshot_key` uses `week:YYYY-MM-DD` for a Monday-based
weekly display and `off:YYYYYYYY:YYYY-MM-DD` for one season's remaining off-night
totals as of an Eastern calendar date. These are replaceable derived displays;
`nhl_games` remains the schedule source.

## Game prediction automation trigger mode

Persisted under `scheduled_processes.settings.trigger_mode` for the allowlisted
`nhl-game-predictions` process:

- `time`: the configured Eastern start time and frequency determine admission of upcoming games from local today through Sunday inclusive.
- `event`: committed current-day pregame completion determines admission.

Exactly one mode is selected. The existing `enabled` boolean governs both modes.
The default configuration is disabled, `time`, 06:00 America/Toronto, every 24 hours.
Internal `last_context_date` and `last_context_run_id` settings record the last
handled completion notification, either newly admitted or covered by durable
queued/running game items. A covered notification does not change
`last_dispatched_at`. These are internal automation evidence, not new lifecycle states.

Independent weekly options in the same settings JSON are `weekly_enabled` (default
false) and `weekly_start_time` (default `03:00`, Sunday in America/Toronto).
`weekly_last_week` records the admitted next Monday; `weekly_last_dispatched_at`
is ISO UTC evidence; `weekly_last_error` is bounded failure text. Weekly admission
records `requested_stack.automation.schedule = weekly` with the existing time
trigger. These do not change the chosen daily time/event mode or nightly due time.
Both schedules obey the existing master enabled flag.


## Player pregame API keys

`player_pregame` is additive revision-bound presentation, not a prediction input.
Comparison `metric_key` values are `ev_sat_per_60`, `ev_sat_per_game`,
`ev_shooting_pct`, and `pp_goals_per_game`. Comparison units are
`attempts_per_60`, `attempts_per_game`, `percent`, and `goals_per_game`, respectively.
`percent` uses 0–100, while `delta_pct` always denotes signed relative percent.

Player insight metric keys are `sat_per_game`, `sog_per_game`, `goals_per_game`,
`points_per_game`, `sat_per_60`, `shooting_pct`, `pp_goals_per_game`, and
`pp_sog_per_game`. Units are `per_game`, `attempts_per_60`, or `percent` as
appropriate. Insight strength is `all` or `PP`; these are contextual totals,
independent of the EV-specific contributor comparisons.

Recent comparison window is `last_10`; baseline is `train`. Insight recent windows
are `last_5`, `last_10`, `last_20`, `last_season`, `opponent_train`,
`opponent_last_5`, `opponent_last_10`, `opponent_last_20`, and
`opponent_last_season`. Opponent windows refer to the scheduled opponent.
These reuse existing pregame window semantics; no new stored lifecycle state.


## Season-game evaluation execution metadata

The existing custom prediction run definition may identify the administrative
entrypoint as `season_games`. Existing lifecycle and relational player-role values
remain defined under Custom NHL game-prediction records; no new database states.
Transient run checkpoint phases are `collect`, `fit`, `replay` and `complete`;
`season` identifies their outer checkpoint scope. These do not change the
operational forecast preparation phases.

New saved player actual JSON may include `_measured` (known source coverage) and
`_toi_seconds` (imported strength TOI keyed by EV/PP/PK). Existing lane/bucket
actual counts remain in their original positions. Descriptive goalie snapshots
use `goalie_adjustment: neutral`; official appearance actuals identify their basis
as `official_full_appearance`. These labels do not enable a goalie scoring layer.

### Operational prediction activity

- `nhl_game_prediction_runs.trigger_source`: `admin`, `automation`, `api`, `lineup`, `injury`.
- `nhl_game_prediction_run_games.phase`: `queued`, `preparing`, `evidence`, `lineups`, `context`, `collect`, `reduce`, `fit`, `history`, `player_history`, `player_references`, `refresh_lineups`, `refresh_targets`, `targets`, `matchup`, `calculating`, `retrying`, `completed`, `unavailable`, `failed`.
- Item lifecycle `status` remains `queued`, `running`, `completed`, `unavailable`, `failed`; phase describes the bounded operation, not a separate lifecycle.
- `generation` starts at one and increases on abandoned-delivery recovery. `attempts` counts claimed deliveries including successful checkpoint continuations; `failures` counts retryable exceptions; `recoveries` counts abandoned-delivery replacements. Queue waits never increment `recoveries` or `generation`; recovery requires running work with a recorded expired worker claim and stale heartbeat. These are operational counters, not model-confidence metrics.

- Partner `prediction_status.status` uses the existing operational item lifecycle above; `prediction_status.stage` uses the existing phase enum. `prediction_status.progress_scope` is `stage` and never implies an overall prediction-completion percentage. Historic requests with no saved prediction or attempt report `unavailable` without admission; other existing games without an attempt use the approved `queued` presentation.


### Probability smoothing provenance

`nhl_expected_goals_models.feature_config.probability_smoothing.policy` identifies
`same_strength_context_parent_v1` for run-aware evaluations and
`league_baseline_v1` for legacy non-run baseline smoothing. `parent_factor` uses
existing selected factor keys (`shot_type_group` for SAT, `distance_group` for
SOG), or null for legacy training. These labels do not change strength enums.

Profile `metadata.probability_sources` and run `metrics.profile_build.evaluation_sources`
identify `sat` and optional `sog` sources. Per-type
`metrics.profile_freshness.{profile_type}.outdated` is a boolean, not a new model
lifecycle status. Existing profile types remain authoritative.


PK-enabled replay evidence uses accuracy target
`actual_ev_goals_plus_actual_pp_goals_plus_actual_pk_goals`; earlier
`actual_ev_goals_plus_actual_pp_goals` records keep their original scope.
Existing `PK`, `train_player_bucket`, `train_league_bucket` and
`train_league_strength` source labels retain their meanings. PK `usage_fallback`
is a boolean identifying whole-lineup league usage imputation.


### HTML event-roster evidence

- `play_by_plays.metadata.html_on_ice.version`: `html_on_ice_v1`.
- The optional block is processing evidence for exact-boundary participants,
  independent of derived event links. It contains `game_id`, internal `event_id`,
  event/provider `fingerprint`, `source_url`, `report_sha256`,
  `roster_fingerprint`, `checked_at`, and canonical `players` entries with
  `nhl_player_id` and game-time `team_id`.
- The same existing block can authorize counted participation under `stats/NhlEventRosterAttribution.yaml`; no new evidence version, source lifecycle or field shape is added. Existing unit/player strength summaries may retain source-witnessed event counts with `toi=0` and `shifts=0` when that combination has no measured shared interval. Those values do not imply fabricated exposure. Per-sixty event rates are null when event counts lack exposure; totals and per-game counts remain numeric.
- The matching `nhl_game_source_statuses.details.report_sha256` is the digest of
  the fetched HTML report. It adds no source lifecycle state.
- Only fully resolved, unique event matches are captured. Stale report, event
  or jersey mapping evidence is unusable. Absence means no independent boundary
  confirmation, rather than an empty on-ice roster. Penalty-stoppage proof also
  requires positive same-period raw exposure immediately before and through its
  clock for every participant; post-whistle substitutions cannot certify ending
  participation. Ordinary-event arbitration is unchanged. Existing source-status and
  quality enums remain unchanged.

### Profile snapshot retry metadata

`nhl_model_runs.metrics.profile_build.snapshot_reuse` is nullable evidence for
retaining completed snapshots on a failed-build retry. Its fields are
`from_build_id`, `since`, `evaluation_sources`, `profile_types`, `season_ids`,
and `entities`. These reuse existing IDs, source descriptors and profile types;
they introduce no new lifecycle statuses. `since` remains the original build's
source cutoff for retry validation, not the latest retry timestamp.


Profile queue recovery uses `metrics.profile_build.delivery_generations`, keyed by
the existing receipt page and chunk index. Missing generation means 1 for
previously queued payloads; a replacement carries the prepared higher generation.
`reservation_recoveries` counts prepared replacement fences, not completed
players or exception attempts. Existing model/build lifecycle states are unchanged.


## League GM interest tracking

`league_gm_interests.status` accepts:

- `requested`: new or renewed interest awaiting commissioner follow-up.
- `contacted`: commissioner has contacted the candidate.
- `waitlisted`: commissioner has put the candidate on the waitlist.
- `closed`: commissioner has closed this candidate's tracking entry.

These are private tracking states, not ownership or authorization states.
Applicant intent is active while `withdrawn_at` is null. The public button reads
Requested for an active request irrespective of tracking status. Clicking it
sets `withdrawn_at`; Claim restores the same record and resets tracking to
`requested`, retaining private notes. `withdrawn` is an inventory filter derived
from `withdrawn_at`, not an additional stored status. The former `prospects` league
tab is replaced by the community Members subtab `waitlist`; legacy league
inventory routes remain available. Community tab `vacancies` is labelled
Vacant Teams.


## Community recruiting

`community_waitlist_entries.status` uses the same private tracking states as
League GM interest tracking above. Active membership means `left_at` is null;
`left` is an inventory filter, not a stored tracking status. Membership changes
do not withdraw specific team requests. `community_team_vacancies.is_vacant`
uses false = Taken (default), true = Vacant.

Manager action inputs: `join`, `leave`, `message`, `kick`. Stored recruiting
`kind`: `role` (desired membership synchronization), `message` (manual DM),
`vacancies` (requested vacancy-list DM), `kick` (selected-server removal).
Stored action `status`: `queued`, `running`, `succeeded`, `failed`, `unknown`.
Unknown means delivery was not confirmed; it must never be displayed as sent.
Status reads also show stale running actions as unknown after two minutes.

Role result steps: `synced`, `already_synced`, `not_in_server`,
`server_disconnected`. A `superseded` result flag means newer membership intent
replaced the role action. Kick result step: `removed_from_selected_server`.
Message result steps contain confirmed Discord message IDs, not state labels.
Discord command names: `waitlist`, `vacancy`. The dedicated role name is
`Waitlist`; its selected ID is stored in connected-server meta as
`waitlist_role_id`.


## DIQ bot management

`diq_bots.key` initially `diq`, `type` initially `discord`. These are operational
identities, not a new executable catalogue. Connection `state`: `active`,
`paused`, `removed`; `installed` is a separate nullable observation.
Feature keys: `commands`, `welcome`, `roles`, `recruiting`, `reports`, `drafts`.
Missing feature entries preserve enabled behavior.

Exchange `kind`: `command`, `message`, `reply`, `role`, `report`, `control`.
Exchange `direction`: `in`, `out`, `system`.
Exchange `status`: `received`, `sent`, `succeeded`, `failed`, `paused`, `unknown`.
Sources currently emitted: `discord_interaction`, `discord_message`,
`fantrax_roles`, `recruiting`, `community_report`, `admin`.

Control `action`: process `status`, `start`, `stop`, `restart`; connection
`pause`, `resume`, `remove`, `refresh`, `features`.
Control `status`: `running`, `succeeded`, `unknown`. A running observation older
than two minutes serializes as unknown without rewriting the saved record.
Typed confirmations: `CONFIRM` for process changes; `REMOVE` for bot removal.
Observed runtime display: `online`, `connecting`, `unknown`; a fresh explicit
process check may additionally support `stopped`. Raw PM2 process observations
are provider evidence, not connection or application authorization states.

Admin dashboard tab key `diq` selects the global-admin bot management panel.
Its internal sections retain `overview`, `servers`, `conversations`, `activity`
and `commands`; it does not replace the admin hub’s separate Activity tab.


## Automation control centre

Owner: `docs/architecture/application/AutomationControlCentre.yaml`. These values
are separate from ordinary Laravel job and DIQ bot-control statuses.

| Field | Values | Meaning |
| --- | --- | --- |
| Runner key | `app`, `horizon` | Explicitly configured existing Linux host and its dedicated queue. |
| Entry point | `admin`, `discord` | Originating authenticated invocation surface. |
| Target | `local`, `testing`, `staging`, `production` | Must match the runner application's environment at execution. |
| Input type | `string`, `integer`, `boolean` | Strict allowed input representation, normalized before resource identity. |
| Execution status | `pending_approval`, `queued`, `running`, `succeeded`, `failed`, `cancelled`, `unknown` | Exact saved invocation approval/delivery/process outcome. |
| Control action | `approve`, `cancel`, `retry`, `reconcile`, `resolve` | Explicit separately authorized operation. |
| Registration error | `collision`, `registration_failed` | Catalogue ownership conflict or unconfirmed remote registration. |

`unknown` means external effects or child-process completion are not confirmed;
it holds the resource claim. `cancelled` before launch certifies no launch.
Running termination stays unknown until explicit host inspection. `resolve`
records a manually verified final outcome and inspection evidence. `failed`
means either rejection before launch or a confirmed nonzero process exit.
`stale` is a read-only heartbeat flag, not an automatic saved status transition.
Permission Gates are `automation-commands-view`, `automation-commands-edit`,
`automation-commands-run`, `automation-commands-approve`,
`automation-commands-cancel` and `automation-commands-output`; each currently
requires the global super-admin role. Discord roles never grant these abilities.

### Corroborated ordinary EV goal roster proof

`play_by_plays.metadata.html_goal_roster` uses version `goal_summary_roster_v1` and fields `game_id`, internal `event_id`, `event_fingerprint`, and `input_signature`. The signature binds actual source content, whole-game scoring evidence and independent shift-report identities, excluding observation clocks and JSON key order. Existing `html-pbp.details.goal_summary_report` retains canonical `url`, `sha256`, and bounded `goals` (period, period-relative second, team ID, strength, scorer, two nullable assists and sorted NHL player IDs); `html-toi.details.goal_roster_reports` retains canonical TV/TH report identities. These are verification evidence, not new statistical tables or partner fields. Rules belong to `NhlEventRosterAttribution.yaml`.

Bench-minor clock identity may use the provider `details.servedByPlayerId` (strict positive integer) for a two-minute `BEN` with no `committed_by_player_id`. This identifies the server, not an invented committing player. Existing endpoint proof `penalty_player_id`/`continuing_penalty_player_id` can refer to that recorded server. Penalty source rows and PIM remain unchanged.

`penalty_state_v1.minor_continuation` is derived proof for an equal-skater empty-net goal followed by a confirmed new opposing minor and continuing 4v4 play. Fields are `penalty_player_id`, `expiry_second`, `goal_event_id`, `assessment_event_id`, `faceoff_event_id`, and `confirmation_event_id`. It preserves the existing minor clock; it does not reclassify the goal or create a source assessment. Canonical rules belong to `NhlPenaltyTimeline.yaml`.

`play_by_plays.metadata.html_roster_replacement` uses `version=shift_supported_replacement_v1`, `game_id`, internal `event_id`, `event_fingerprint`, full raw/boxscore `input_signature`, canonical TV/TH `reports_signature`, original PL `roster_signature`, `removed_player_id` and `added_player_id`. The last two are strict integer NHL identities for one uniquely verified same-team nonactor replacement. It reuses `html-toi.details.roster_exclusion_reports`; the original `html_on_ice` payload is retained. This is counted-participant proof, not a source roster edit, a statistical table or an API field. Rules belong to `NhlEventRosterAttribution.yaml`.

The existing boxscore source details may contain `goalie_shot_totals.version = accepted_solo_goalie_sa_v1`: bounded original/normalized goalie counters plus accepted processing version and fingerprint. This is importer evidence, not a source status, validation exemption or runtime override.


## Homepage Team Trends sorting

Page-local sort columns are `rate` and `change`; directions are `asc` and `desc`.
Each existing team tab (`offense`, `defense`, `special_teams`) retains its own sort.
Additive numeric payload fields `offense_delta_pct`, `defense_delta_pct` and
`special_teams_delta_pct` contain percentage changes (50 means +50%), or null
when coverage or a positive prior rate is unavailable. Existing absolute delta
fields retain their original units and meaning.


## Homepage Top Players

- Tabs: `last_night`, `tonight`, `trending`.
- Position groups: `skaters`, `goalies`.
- Tonight skater card keys: `goals`, `assists`, `points`, `sog`, `hits`, `blocks`, `satf`, `sata`, `xgf`, `xga`.
- Tonight goalie card keys: `wins`, `gp`, `saves`, `sa`, `ga`, `toi`, `gaa`, `sv_pct`, `gsax`.
- Tonight card direction: `highest`, `lowest`. Missing evidence has null `value` and `player`.
- GET filters: `top_games` is 5 (default), 10 or 20; optional paired `top_start`/`top_end` are inclusive Y-m-d dates within the last 120 days, ending no later than the Eastern current date.
- Tonight cards report totals over actual positive-TOI appearances, except GAA (GA per 60 minutes) and SV% (fraction, e.g. 0.925). TOI is seconds. xGF/xGA are on-ice expected goals; GSAx is expected GA minus actual GA. Actual sample GP accompanies each leader.


Top Players detailed tabs use a derived `detail-...` identity keyed by source
(`tonight` or `trending`), position, metric and the originating games/start/end
filters. Session cookie chunks are `diq_tp_tabs_0`, `diq_tp_tabs_1`, etc.;
`diq_tp_active` stores selected tab, position and Trending direction. Definitions contain no player
records. Per-stat payloads add `leaders` (up to ten ranked value/player/per_game
entries) and `per_game` alongside the existing winning value/player. `per_game`
is null for GP, GAA and SV%; time uses seconds/game and other additive totals
use their original units/game. Last Night uses the existing `performers` payload.


Homepage Top Players `preparation_status` is `preparing` (no snapshot yet),
`refreshing` (retained cards), `ready` (fresh published cards), or `failed`
(preparation failure/cooldown, with prior cards retained when available).
`prepared_at` is the completed publication timestamp; `prepared_epoch` is the
server freshness stamp. `RefreshNhlDashboardTopPlayersJob` uses existing
`redis` / `leaderboard` capacity; it never uses the synchronous connection.


### Homepage saved Trending presentation

- Presentation version `saved_trends_v1`; independent `trends.status` uses the
  existing `preparing`, `refreshing`, `ready`, `failed` vocabulary.
- Availability: `partial` (presentation pages still pending), `assessed`
  (current bounded scope inspected, not a claim every player has every metric),
  `storage_unavailable` (optional registry/extension unavailable).
- Direction: `all`, `up`, `down`; order is absolute natural-unit delta, actual
  appearances descending, then canonical NHL player ID ascending.
- Skater keys: `production_g`, `production_a`, `production_pts`, `production_ppp`,
  `production_h`, `production_b`; `trend_EV_sog_per_60`, `trend_EV_sat_per_60`,
  `trend_EV_share_pct`, `trend_PP_share_pct`, `trend_EV_toi_per_game`,
  `trend_PP_toi_per_game`.
- Goalie keys: `goalie_sv`, `goalie_sa`, `goalie_ga`, `goalie_save_pct`,
  `goalie_gaa`, `goalie_win_pct`, `goalie_gsax`.
- Each comparison group has `kind=comparison`, `unit`, a bounded `candidates`
  map by NHL player ID and `orders.all/up/down` references. Candidates retain
  value/baseline_value/delta, sample components, fact_id/revision, game_id,
  cutoff_at, saved quarter baseline and related observations.
- Units retain the source contract: `per_appearance`, `shots_on_goal_per_60`,
  `shot_attempts_per_60`, `percent`, `seconds_per_game`, `percent_0_100`,
  `goals_per_60_minutes`, `goals_saved_above_expected_per_appearance`.
  Percentage-point deltas are distinct from relative percentage change.
- Trending window is 5/10/20 **team games**, with actual player appearances.
  Arbitrary date controls and old raw-total Trending cookie definitions are
  omitted; legacy paired date URL parameters remain accepted/validated but do
  not constrain saved comparisons. Tonight's raw-stat payload is unchanged.
- Cache identity: `nhl:dashboard:saved-trends:v1:{EasternSlateDate}`; asynchronous
  owner `RefreshNhlDashboardTrendsJob` uses redis/leaderboard, independent of
  `RefreshNhlDashboardTopPlayersJob` and all pregame/prediction calculation jobs.


## Optional Pregame milestones · PROP-004 / D3

- Existing optional table version: `player_milestones_v1`; producer:
  `player_milestones`; kind: `player_milestones`; stable player-bundle fact key:
  `player:{nhl_player_id}:milestones`. Existing queue/generation/status vocabulary
  applies; no mandatory readiness state is added.
- Bundles retain canonical `position` and `position_group` (`F`, `D`, `G`).
- Metrics: skaters `g`, `a`, `pts`, `h`, `b`, `ppp`; goalies `wins`, `so`, `gp`,
  `sv`. Values and distances are counts; GP is positive-TOI appearances.
- Target status: `approaching`, `reached`, `passed`. Scope: `season_total`,
  `last_season`, `best_verified_seasons`; high actions `match`, `pass`, otherwise
  null. `milestone_id` includes NHL player, game type, target season, metric,
  scope, action, fixed last-season reference where applicable and target.
  Verified-best coverage changes are provenance, not a new target identity. It is not a registry fact
  ID or a global change cursor.
- Player bundles expose `comparisons.{metric}.current`, `last_season` and
  `best_verified`, with explicit `confirmed`, nullable total, actual GP and
  reference coverage. Only confirmed current metrics create milestone entries.
  Confirmed bundle state describes the saved assessment, not a promise that
  every metric is available. Consumers must inspect metric confirmation.
- Freshness: `prepared`, `replacement_pending`. Pending includes queued,
  running and failed replacement work with retained prior payloads. Current
  source cutoff remains explicit. `complete` is false during replacement.
- Reasons: `season_schedule_unavailable`, `no_prior_appearances`,
  `completed_schedule_unverified`, `participant_coverage_unverified`,
  `prior_season_not_finished`, `participant_boxscore_missing`,
  `participant_time_conflicting`,
  `counting_stat_missing_or_conflicting`, `counting_evidence_incomplete`,
  `public_evidence_limit`.
- Limits: regular season only; `history_scope=verified_stored_seasons_not_career`,
  `participant_coverage_scope=stored_season_schedule`,
  `historical_knowledge=corrected_stored_history`,
  `achievement_window=latest_completed_appearance`; explicit `history_truncated`.
- Optional repair POST accepts `version` from the canonical supported optional
  versions. Omission retains ordinary all-version admission; an explicit
  milestone version retries only that version at its saved cutoff.

## Public game player context

New browser Factors views use `player_context.version = public_player_context_v2`.
Existing frozen v1 archives remain readable and unchanged.
Its `windows` keys are `last_5`, `last_10`, `last_20` (team games, with actual
player appearances). Display group keys are `opportunity`, `shooting`,
`production`, `goalies`. `milestone_status` is `not_prepared`, `incomplete`,
or `assessed`; only assessed with an empty target list means no qualifying
upcoming milestones. These are public presentation values, not prediction or
Pregame task states. Milestone target vocabulary remains owned by the existing
Player Pregame Milestones contract.

## Career milestone extension

- Additive assessment rule `career_milestones_v1` reuses producer and storage
  version `player_milestones` / `player_milestones_v1`.
- Nested `career.history_scope` is `official_regular_season_career` and
  `career.counting_method` is `closed_seasons_plus_verified_target_season`.
- Target scope `career_total` uses lifetime milestone IDs
  `nhl:{player}:2:career:{metric}:career_total:round::{target}`.
- Supported skater metric keys: `gp`, `g`, `a`, `pts`, `sog`, `ppp`.
  Goalie keys: `gp`, `wins`, `so`, `sv`. `h` and `b` remain unavailable here.
- Career availability reasons: `career_identity_unverified`,
  `career_payload_unreadable`, `career_population_unverified`,
  `career_split_identity_conflict`, `career_games_do_not_reconcile`,
  `career_statistic_not_in_source`, `career_statistic_missing`,
  `career_statistic_does_not_reconcile`, `career_scoring_identity_conflict`,
  `career_current_season_unverified`, `career_current_season_conflict`.
- Public player context adds `career_status`, using the existing
  `not_prepared`, `incomplete`, `assessed` availability vocabulary. It is
  independent of season `milestone_status` and is absent from older archives.

## Public pregame presentation failure

Browser Factors may return `player_context_preparation` as null or an object
with `status=failed`, `code=snapshot_too_large|preparation_failed`, a safe fixed
`message` and UTC `failed_at`. This is public-page presentation state, separate
from prediction and Pregame calculation states. The source-bound error record
retains server-only per-section byte counts; these are not browser fields.


## Public saved-view preparation and evidence coverage

`GET /games/{nhlGameId}/details?section=factors` accepts optional boolean
`observe` and `refresh_saved`. `observe=1` always prevents presentation admission,
even with `refresh_saved=1`. Explicit refresh requests presentation only; neither
flag starts statistics, imports or predictions. Other section contracts stay unchanged.

`player_context_preparation.status` additionally uses `queued`, `running`, `saved`
and `deferred`. Only a recorded matching request/claim establishes queued/running.
The latest per-game cache record is source- and request-fenced and replaced in
place, not an execution history. Its public fields are `status`, safe `message`,
UTC `requested_at`/`updated_at` and optional existing safe failure fields.
The opaque request identity remains internal. No source fingerprint, worker credentials or private errors are exposed.
Activity older than 120 seconds is reported as deferred/unobserved; it does not
cancel the queued job. Observations never renew that activity timestamp.

Public context `availability` separates `season_milestones`, `career_milestones`
and `trending`. Milestone coverage has `expected_players`, `assessed_players`
and bounded named-player `issues`. Trending is keyed by the existing recent
windows and reports `expected_players`, `confirmed_players`, `comparison_count`
and `issues`; one confirmed comparison does not certify every metric. Issues
identify canonical player/name/team and metric/reason, with optional display
label and saved `source_issue_count`. No raw sources or history arrays are included.

Presentation-only unavailable reasons include `saved_player_assessment_missing`,
`saved_career_assessment_missing`, `metric_assessment_missing`,
`no_confirmed_comparisons`, `comparison_evidence_incomplete`, and
`historical_evidence_incomplete`. Existing producer reasons, freshness and
publication-limit reasons retain their existing meanings. Confirmed unchanged
comparisons contribute to evidence coverage but are not trending rows.
