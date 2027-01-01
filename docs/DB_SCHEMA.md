# Database Schema Inventory (DB_SCHEMA)

## Retained public pregame snapshot

Migration `2027_01_01_000004_add_public_pregame_snapshot_to_nhl_games.php` adds
nullable JSON `nhl_games.public_pregame_snapshot`. It stores one bounded curated
public view per global NHL game, including captured sections, revision identity
and capture/start times. Existing schedule, canonical Pregame and prediction
columns are unchanged. No rows are backfilled; rollback drops only this field.
Canonical vocabulary remains in ENUMS and preservation rules in
`ui/NhlPublicGamePage.yaml`.

## NHL game verification schedules

Migration `2027_01_01_000003_create_nhl_game_verification_schedules_table.php`
creates global `nhl_game_verification_schedules` keyed by NHL game and dataset.
The game foreign key cascades on deletion. Rows retain validation version,
check and invalidation times, the latest finding, retry timing and independent
provider deadlines, success timestamps, claims, expiry and failure details.
Indexes support dataset eligibility and correction dispatch. Existing monitor
controls and statistical tables are unchanged. Adoption is lazy. Rollback drops
only these scheduling records. See `imports/NhlGameVerificationSchedules.yaml`.

## Optional player Pregame trends

Migration `2027_01_01_000002_create_nhl_player_game_pregame_trends.php` creates
global `nhl_player_game_pregame_trends`, unique on NHL game/player, cutoff and
rule version. It retains actual team/name, cohort identity/size/admission time,
generation, optional status, payload/source hash, queued/dispatched/start/end
timestamps, worker host/PID, fenced lease, recovery count and error details.
The NHL game foreign key cascades on deletion; no SAT model, core context,
prepared build or tenant foreign key is introduced. Read/work indexes support
bounded cohort and abandoned-delivery metadata queries. Existing context tables
are unchanged and no historical data is populated by migration. Rollback drops
only the extension. Canonical vocabulary remains in ENUMS and domain invariants
in `stats/NhlPlayerPregameTrends.yaml`.

## Pregame end-to-end build timing

Migration `2027_01_01_000001_add_full_build_timing_to_nhl_pregame_runs.php`
adds nullable `pregame_timing_scope`, UTC-aware `pregame_requested_at` and
`pregame_completed_at` to the existing global `nhl_pregame_context_runs` table.
The existing global `nhl_pregame_context_run_games` receives the two timestamps
and nullable indexed `prepared_input_build_id`, referencing
`nhl_prepared_prediction_builds.id` with null-on-delete semantics. Original
scalar timestamps and statistical rows are retained. Older rows remain null;
there is no historical timing backfill. Rollback removes only these timing fields.
Canonical scope and payload semantics live in ENUMS and the preparation architecture.

## Tier 2 summarized-fact monitoring controls

Migration `2026_12_03_000001_create_nhl_tier_two_fact_monitors_table.php` adds
`nhl_tier_two_fact_monitors`, a global NHL operational table unique on fact type,
season ID and game type. It stores paused-by-default enabled/status controls,
scan cursor/upper bound, processed/total counts, pending game change versions,
check/due timestamps, fenced execution lease, worker host/PID, current game/date,
heartbeat and retry/error metadata. Due-time and fact/lease indexes support bounded
admission. There is no model/tenant owner or copy of statistical facts. Existing
game and strength summaries remain authoritative statistical storage; prepared
Tier 2 findings live in shared database cache. Rollback removes only the new
operational table and leaves source, summarized and pregame data intact.

## Tier 1 source monitoring controls

Migration `2026_12_02_000001_create_nhl_tier_one_source_monitors_table.php` adds
`nhl_tier_one_source_monitors`, uniquely keyed by source, season ID and game type.
It stores enabled/status controls, bounded scan cursor and upper game identity,
processed/total counts, pending game change tokens, last check/full-sweep dates,
next due time, execution lease identity/expiry, worker host/PID, current game/date,
heartbeat and retry/error metadata. Due-time and source-lease indexes support
bounded admission. These are operational settings and progress, with no SAT-model
foreign key or duplicate statistical facts. Existing shared database-cache keys
continue to hold source assessment findings. New controls default disabled.
Migration rollback removes only the monitor settings/progress table.

## NHL game import cleanup reference indexes

Migration `2026_10_27_000001_add_nhl_import_cleanup_reference_indexes.php` adds
non-unique lookup indexes on the previously uncovered referencing columns:

- `event_unit_shifts.unit_shift_id`
- `nhl_faceoff_facts.next_play_by_play_id`
- `nhl_pbp_source_mismatches.play_by_play_id`
- `nhl_shot_attempt_model_scores.play_by_play_id`
- `nhl_shot_attempt_predictions.play_by_play_id`
- `nhl_shot_attempts_facts.previous_play_by_play_id`
- `nhl_shot_attempts_facts.rush_sequence_origin_play_by_play_id`

PostgreSQL builds these concurrently, outside a migration transaction, and retries
interrupted invalid builds. Foreign keys, row identities and source data remain
unchanged. These indexes support game-scoped deletions and foreign-key actions.

The production catalog audit on 2026-11-11 found no valid leading-column coverage
for these seven references. The existing event/unit unique index starts with
`event_id`, so it does not replace the new `unit_shift_id` lookup. The migration
was already recorded locally and is preserved unchanged; production had not yet
applied it. Its retry checks use the dedicated names above. Recheck for manually
added equivalent indexes before deployment; the audit is not a runtime
any-name equivalent-index detection feature. Query-plan and verification notes
are in `docs/analysis/nhl-import-cleanup-index-review.md`.

## Operational game prediction runs and revisions

Migration `2026_10_22_000001_create_nhl_game_prediction_history_tables.php` defines:

- `nhl_game_prediction_runs`: inclusive dates, requested-stack snapshot, requester, lifecycle and timestamps.
- `nhl_game_prediction_run_games`: one game per run, status, error and completed revision reference.
- `nhl_game_prediction_revisions`: append-only calculation time, game/run/source, canonical/available flags, fingerprint, request inputs, frozen evidence, full response and compact summary. Nullable run/game uniqueness makes manual retries idempotent while allowing repeated API revisions.

Migration `2026_11_11_000001_add_forecast_horizon_to_nhl_game_prediction_revisions.php`
adds nullable signed integer `days_away` and nullable decimal(5,2)
`public_confidence_score` to `nhl_game_prediction_revisions`. Days away is frozen
at calculation publication using Toronto calendar dates. Public confidence is
calculated using the approved probability/internal-confidence/horizon rating and
frozen per revision; existing internal confidence remains in the payload/summary. No historical backfill is performed.

Migration `2026_11_25_000003_add_activity_tracking_to_nhl_game_prediction_runs.php`
adds `trigger_source` to runs and nullable `request_inputs`, `phase`,
`progress_current`, nullable `progress_total`, `generation`, `attempts`, `failures`,
`recoveries`, nullable `claim_token`/`claim_expires_at`, `dispatched_at`, `heartbeat_at` and
`last_progress_at` to game work items. Status/heartbeat and game/status indexes
support scoped activity reads and abandoned-delivery recovery. No data backfill
or historical-input duplication is performed. Existing runs default to the
admin trigger; old work retains its lifecycle and timestamps.

These global operational records are separate from custom-engine forecasts and private admin workspace saves. Latest successful canonical revisions use the indexed game/flags/id lookup. Migration definitions remain authoritative.

## Scheduled processes

Migration: `2026_10_10_000001_create_scheduled_processes_table.php`.
Global operational table `scheduled_processes` stores a unique allowlisted key,
enabled flag, local start time, timezone, integer frequency hours, process settings
JSON, last dispatch, indexed next-due timestamp, bounded last-error text and
timestamps. The migration seeds enabled NHL game discovery at 03:50 Toronto,
24 hours, three previous dates excluding today. No game-processing schedule row
is needed: processing is triggered by discovery readiness. Existing provider
import schedules and historical game-import runs are not rewritten.
Model-specific pregame auto-sync uses additional allowlisted keys in this same
table and stores task qualification in `settings.include_update_pregame`; no new
schedule table or migration is required. Each scheduled run is recorded in
`nhl_pregame_context_runs` and refreshes that model's snapshot rows through
model/game/entity/context-version unique keys.

## Private admin engine prediction saves

Migration: `2026_10_08_000001_create_admin_engine_game_predictions.php`.
`admin_engine_game_predictions` is global application storage scoped privately by
`user_id`, not tenant data. It stores a name, nullable autosave slot/session token,
snapshot JSON and timestamps. Owner/name and owner/autosave-slot pairs are unique.
User deletion cascades. Engine and stack identities are captured inside JSON, not
foreign keys, so deleting a definition does not delete saved diagnostic results.
Snapshot JSON supports legacy version 1 single-engine results and version 2
multi-engine accordion workspaces. Rows may capture the earlier picking Engine's
name in optional `pickedBy` metadata; canonical row statuses are in `docs/ENUMS.md`.
These JSON-format additions require no migration.

## NHL next-game evaluations

Migration required for saved game forecasts:
`2026_10_11_000001_create_nhl_evaluation_game_forecasts.php`.
`nhl_evaluation_game_forecasts` stores evaluation/game/strength/quarter identity,
work status and phase, rotating token, player cursor/count, frozen lineup/context JSON,
pregame cutoff, forecast/comparison timestamps, and last error. That identity is unique.
`nhl_evaluation_game_player_forecasts` stores one row per forecast/player with team/name,
frozen input JSON, nullable SAT/60 and TOI/game seconds, direction and later comparison JSON.
Comparisons contain measured values and signed errors without replacing forecasts.
Player inputs may include versioned display context, normalized position, role, Train/last-season/
recent/opponent windows, and historical team records. Goalie context rows leave skater forecast
columns null. Existing lineup JSON retains shared team records and context-phase return state.
These JSON additions require no additional migration and do not replace saved forecasts.
Evaluation deletion cascades through these two tables; no source statistics are removed.

Migration required for named initial outlooks:
`2026_10_10_000002_add_initial_outlooks_to_nhl_evaluations.php`.
Adds nullable `name` to existing evaluations (unnamed legacy rows display their ID).
New evaluations inherit the model's projection season; no separate live/Test flag.
`nhl_evaluation_player_outlooks` stores evaluation/player references, player name,
explicit strength and period, revision, nullable decimal SAT/60 and TOI/game in seconds,
provenance JSON and timestamps. Evaluation/player/strength/period/revision is unique.
Evaluation deletion cascades; model projection rows are not modified. Initial quarter
and season values are equal copies of the stored model outputs. Inputs JSON records
model/source fingerprints and a player preparation cursor/counts.

Migration: `2026_10_07_000002_create_nhl_next_game_evaluations.php`.
Global admin experiment tables, separate from live prediction storage:

- `nhl_next_game_evaluations`: model and creator references, test season, version,
  status, frozen input JSON, total/completed/excluded game counts, last error, timestamps.
  Input JSON also holds `_work` stage, rotating checkpoint token, baseline/game/player
  cursors, preparation counts, activity timestamps and committed-checkpoint count.
  Source signatures record count/max-ID/max-update metadata for the baseline freeze.
  These checkpoints use the existing JSON column; no additional migration is required.
  Model deletion cascades; creator deletion nulls attribution.
- `nhl_next_game_evaluation_games`: evaluation reference, NHL game ID, start time,
  state, exclusion reason and timestamps. Evaluation/game is unique; pending work is indexed.
- `nhl_next_game_evaluation_baselines`: evaluation/player/strength unique key and
  frozen rate JSON containing baseline, last-season rates and source label.
- `nhl_next_game_evaluation_results`: evaluation/game/player/strength unique key,
  team, player name, observed TOI, prior appearance count, baseline source,
  bucket rates/actuals/window JSON and method error JSON. Player/strength and team filters are indexed.
  All child tables cascade with evaluation deletion. NHL IDs retain source provenance.


## SAT engine management

Migrations: `2026_10_01_000001_create_nhl_sat_engines.php` through
`2026_10_01_000003_add_test_model_to_nhl_sat_engines.php`, plus
`2026_10_02_000001_add_pause_state_to_nhl_sat_engine_runs.php` and
`2026_10_02_000002_add_discovery_run_to_nhl_sat_engines.php`, and
`2026_10_03_000001_create_nhl_sat_engine_stacks.php`,
`2026_10_04_000001_widen_nhl_sat_engine_stack_member_priorities.php`,
`2026_10_04_000002_add_default_to_nhl_sat_engine_stacks.php`, and
`2026_10_04_000003_retire_nhl_sat_engine_defaults.php`. These are global NHL
administrative records; they have no tenant or organization ownership.

- `nhl_sat_engines`: `id`, `name`, `test_model_run_id`, nullable `discovery_run_id`, nullable `discovery_candidate_id`, nullable frozen decimal `discovery_win_pct` and `discovery_coverage_pct`, `model_run_id` (Production Model), JSON `settings`, nullable `notes`, timestamps. Engines are selected only through saved stack membership.
  `discovery_run_id` and `discovery_candidate_id` preserve the candidate source when settings were applied; candidate deletion nulls only the candidate reference while frozen observed metrics remain. Manual engines leave all discovery fields null. Model deletion is restricted while referenced.
- `nhl_sat_engine_runs`: `id`, nullable `engine_id`, `model_run_id`, `kind`, indexed
  `status`, nullable `paused_status`, `work_generation`, JSON `definition`, `game_count`, `prediction_count`,
  `predictions_completed`, `candidate_count`, `candidates_completed`, nullable
  bounded `error`, nullable `completed_at`, timestamps. `paused_status` preserves the resumable phase and
  `work_generation` rejects pre-pause queue work. Definition snapshots the
  model timestamp, test season, selection IDs, scope, weight pairs, targets and
  confidence-search mode. Scope includes first/last/random selection and, for
  random runs, a server-generated selection seed; the resolved game IDs remain
  the worker's authoritative sample. `automatic_search` records strategy, current stage,
  stage split bounds and queue lanes. New definitions also snapshot optional `constraints`,
  the result `gap_unit`, and the weight-search pass within the final stage. Candidate and
  Engine settings preserve spread units and comparison direction; see `docs/ENUMS.md`.
  These additions use existing JSON columns and require no schema migration.
  New automatic-discovery counters track evaluated
  weight pairs; each can persist multiple retained gap/confidence candidates. Totals grow
  atomically when refinement appends work. Legacy runs count weight/gap searches.
  Engine deletion nulls the reference; model deletion is restricted.
- `nhl_sat_engine_candidates`: `id`, `run_id`, `split_index`, JSON `settings`,
  nullable JSON `metrics`, nullable decimal `win_pct` and `coverage_pct`, boolean
  `meets_targets`, timestamps. Indexed by run and weight-pair index.
- `nhl_sat_engine_results`: `id`, `run_id`, `split_index`, `nhl_game_id`, `status`,
  nullable bounded `reason`, JSON `game`, nullable `confidence`, decimal `gap`,
  nullable boolean `correct`, nullable decimal `pred_sat`, `pred_sog`, `pred_goals`,
  nullable integer `actual_sat`, `actual_sog`, `actual_goals`, nullable JSON
  `prediction`, timestamps. A run/weight-pair/game tuple is unique. The stored NHL
  game ID is historical provenance, not a cascading game FK. Run deletion cascades
  its candidates and results; no public run-deletion action is introduced.
- `nhl_sat_engine_stacks`: `id`, bounded `name`, nullable `notes`, boolean `is_default`, timestamps. A partial unique index permits at most one default stack. A stack owns only its memberships, never its engines.
- `nhl_sat_engine_stack_members`: `id`, cascading `stack_id`, restricted `engine_id`, unsigned integer `priority`, timestamps. Engine and priority are each unique within a stack; membership has no fixed count cap.


Starter locks (`2026_09_26_000001_add_locked_starters_to_nhl_games`):
- `nhl_games.away_starter_lock` and `home_starter_lock`: nullable JSON snapshots containing `nhl_player_id`, provider `name`, and `locked_at`. The selector writes each once, only after an explicit unique NHL starter is observed after puck drop. No migration backfill.

Game synchronization additions (`2026_09_21_000001_add_game_sync_timing`):
- `admin_import_schedules.game_sync_timing`: nullable JSON for the game-sync start window in minutes and pregame/live intervals in seconds. Existing `within_one_hour_seconds` values are accepted as a fallback for `pregame_seconds`; `interval_seconds` is no longer used for game-sync cadence.
- `nhl_games.boxscore_synced_at`: nullable timestamp of the last successful scheduled boxscore refresh, used for per-game cadence.

This document inventories **all database tables and columns** as defined by migrations.
It exists to bootstrap **accurate, lossless context** for humans and AI.

This file is **descriptive only**.
Migrations remain the **sole source of truth**.

---

## Global Conventions

- **DDL Authority:** `database/migrations/`
- **Enum Values:** Defined inline in migrations; if `docs/ENUMS.md` is added later, enum documentation should move there.
- **Tenant Scoping:** This codebase is organization/user scoped, not tenant scoped. Tables with `organization_id` are community-owned; user-owned tables use `user_id`.
- **Indexes:**
  - _Explicit_ -> declared with `->index()` / `->unique()` / `->primary()`
  - _Implicit (FK index)_ -> created automatically with foreign keys
- **External IDs:** NHL, Fantrax, Discord, Patreon, and other platform identifiers are often stored as source-system IDs and are not always declared as foreign keys.

---

## Table Index

- analytics_events
- analytics_identity_links
- analytics_sessions
- analytics_visitors
- api_clients
- cache
- cache_locks
- cap_contract_projections
- capwages_players
- contract_seasons
- contracts
- discord_commands
- discord_organizations
- discord_servers
- draft_queue_items
- event_unit_shifts
- failed_jobs
- fantrax_draft_picks
- fantrax_draft_states
- fantrax_players
- fantasy_scoring_category_mappings
- import_runs
- integration_secrets
- job_batches
- jobs
- league_platform_league
- league_user_teams
- leagues
- member_profiles
- membership_events
- membership_tiers
- memberships
- nhl_boxscores
- nhl_expected_goals_model_buckets
- nhl_expected_goals_models
- nhl_game_import_runs
- nhl_model_runs
- nhl_sat_model_entity_profile_buckets
- nhl_sat_model_entity_test_profile_buckets
- nhl_sat_model_entity_rate_projection_buckets
- nhl_sat_model_entity_rate_projection_splits
- nhl_sat_model_entity_rate_comparison_buckets
- nhl_sat_model_entity_rate_comparison_aggregates
- nhl_sat_model_entity_rate_comparison_splits
- nhl_sat_model_entity_toi_projections
- nhl_game_officials
- nhl_goalie_chance_profile_buckets
- nhl_game_source_statuses
- nhl_game_summaries
- nhl_game_team_staff
- nhl_games
- nhl_import_progress
- nhl_official_sat_aggregate_profile_buckets
- nhl_official_sat_profile_buckets
- nhl_officials
- nhle_league_factors
- nhl_play_by_play_dedupe_repairs
- nhl_player_transactions
- nhl_season_stats
- nhl_shifts
- nhl_shot_attempt_model_scores
- nhl_shot_attempt_predictions
- nhl_shot_attempts_facts
- nhl_skater_defensive_chance_profile_buckets
- nhl_staff_sat_aggregate_profile_buckets
- nhl_staff_sat_profile_buckets
- nhl_staff
- nhl_teams
- nhl_unit_game_summaries
- nhl_unit_players
- nhl_unit_shifts
- nhl_units
- organization_leagues
- organization_user
- organizations
- password_reset_tokens
- personal_access_tokens
- perspectives
- platform_leagues
- platform_league_roster_slots
- platform_league_user_settings
- platform_player_ids
- platform_roster_memberships
- platform_teams
- platform_transaction_entries
- platform_transactions
- player_external_identities
- player_imports
- player_rankings
- players
- play_by_plays
- provider_accounts
- ranking_profiles
- role_user
- roles
- season_stats
- sessions
- social_accounts
- stats
- user_preferences
- users
- yahoo_fantasy_connections
- yahoo_players

---

## api_clients

**Organization-owned:** No
**Purpose:** Scoped server-to-server API clients for partner ingestion endpoints.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | Human-readable client name |
| slug | string | No | Unique stable client slug |
| token_prefix | string(32) | No | Non-secret token prefix for identification |
| token_hash | string(64) | No | SHA-256 hash of the bearer token |
| scopes | json | No | Allowed API scopes |
| last_used_at | timestamp | Yes | Last successful authentication |
| revoked_at | timestamp | Yes | Revoked clients cannot authenticate |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `slug`
- Unique: `token_hash`
- Index: `token_prefix`
- Index: `revoked_at`

---

## cache

**Organization-owned:** No
**Purpose:** Laravel application cache store.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| key | string | No | Primary key |
| value | mediumText | No | Serialized cache value |
| expiration | integer | No | Expiration timestamp |

### Keys & Indexes

- PK: `key`

---

## cache_locks

**Organization-owned:** No
**Purpose:** Laravel distributed cache locks.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| key | string | No | Primary key |
| owner | string | No | Lock owner token |
| expiration | integer | No | Expiration timestamp |

### Keys & Indexes

- PK: `key`

---

## analytics_visitors

**Organization-owned:** No
**Purpose:** First-party anonymous browser visitor record that may later be linked to an authenticated user.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| anonymous_id | uuid | No | Unique app-owned anonymous visitor identifier |
| user_id | bigint | Yes | FK -> users.id (SET NULL) |
| first_seen_at | timestamp | Yes | First observed analytics request |
| last_seen_at | timestamp | Yes | Most recent analytics request |
| first_path | string(2048) | Yes | First observed page path |
| last_path | string(2048) | Yes | Most recent observed page path |
| ip_hash | string(64) | Yes | HMAC hash of request IP |
| user_agent_hash | string(64) | Yes | HMAC hash of request user agent |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `anonymous_id`
- Index: `ix_analytics_visitors_user_seen` on `(user_id, last_seen_at)`

---

## analytics_sessions

**Organization-owned:** No
**Purpose:** First-party analytics session scoped to a visitor cookie.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| analytics_visitor_id | bigint | No | FK -> analytics_visitors.id (CASCADE) |
| user_id | bigint | Yes | FK -> users.id (SET NULL) |
| session_uuid | uuid | No | Unique app-owned session identifier |
| started_at | timestamp | No | Session start timestamp |
| last_seen_at | timestamp | Yes | Most recent event timestamp |
| ended_at | timestamp | Yes | Session close timestamp when known |
| engaged_seconds | unsignedInteger | No | Visible-tab heartbeat total |
| landing_path | string(2048) | Yes | First page path in session |
| last_path | string(2048) | Yes | Most recent page path in session |
| referrer | string(2048) | Yes | Session referrer |
| ip_hash | string(64) | Yes | HMAC hash of request IP |
| user_agent_hash | string(64) | Yes | HMAC hash of request user agent |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `session_uuid`
- Index: `ix_analytics_sessions_user_seen` on `(user_id, last_seen_at)`
- Index: `ix_analytics_sessions_visitor_seen` on `(analytics_visitor_id, last_seen_at)`

---

## analytics_events

**Organization-owned:** No
**Purpose:** First-party browser analytics events emitted by Vite-managed UI tracking.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| analytics_visitor_id | bigint | No | FK -> analytics_visitors.id (CASCADE) |
| analytics_session_id | bigint | Yes | FK -> analytics_sessions.id (SET NULL) |
| user_id | bigint | Yes | FK -> users.id (SET NULL) |
| event_name | string(120) | No | Event key emitted by browser tracking |
| path | string(2048) | Yes | Page path for the event |
| referrer | string(2048) | Yes | Browser referrer when provided |
| properties | json | Yes | Small event metadata payload |
| occurred_at | timestamp | No | Browser-supplied or server fallback event time |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `ix_analytics_events_name_time` on `(event_name, occurred_at)`
- Index: `ix_analytics_events_user_time` on `(user_id, occurred_at)`
- Index: `ix_analytics_events_visitor_time` on `(analytics_visitor_id, occurred_at)`

---

## analytics_identity_links

**Organization-owned:** No
**Purpose:** Audit table recording anonymous visitor to authenticated user linking.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| analytics_visitor_id | bigint | No | FK -> analytics_visitors.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| method | string(32) | No | Link method; see `docs/ENUMS.md` |
| linked_at | timestamp | No | Time the identity link was observed |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `uq_analytics_identity_link_user` on `(analytics_visitor_id, user_id)`

---

## cap_contract_projections

**Organization-owned:** No; user-owned planning data
**Purpose:** User-owned projected cap assumptions for rostered players with expired real contracts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| platform_team_id | bigint | No | FK -> platform_teams.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| season_key | unsigned integer | No | NHL season key, e.g. `20262027` |
| projected_aav | unsigned bigint | No | Projected cap value in whole dollars |
| source | string(24) | No | Projection source; see docs/ENUMS.md |
| basis | string(48) | No | Projection basis; see docs/ENUMS.md |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, platform_team_id, user_id, player_id, season_key)`
- Index: `(platform_league_id, user_id, platform_team_id)`
- Implicit (FK index): `platform_league_id`
- Implicit (FK index): `platform_team_id`
- Implicit (FK index): `user_id`
- Implicit (FK index): `player_id`

---

## capwages_players

**Organization-owned:** No
**Purpose:** CapWages-owned player profile data linked to provider identity records.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_external_identity_id | bigint | Yes | FK -> player_external_identities.id (SET NULL) |
| player_id | bigint | Yes | FK -> players.id (SET NULL) |
| slug | string | No | Unique CapWages player slug |
| name | string | Yes | CapWages display name |
| team | string | Yes | CapWages team name |
| position | string(20) | Yes | CapWages position |
| league_status | string(40) | Yes | CapWages league status |
| nhl_id | unsignedBigInteger | Yes | NHL player id from CapWages |
| jersey_number | unsignedSmallInteger | Yes | Jersey number |
| birth_date | date | Yes | Birth date |
| birth_place | string | Yes | Birth place |
| nationality | string(40) | Yes | Nationality |
| hand | string(40) | Yes | Shoots/catches hand |
| height_imperial | string(40) | Yes | Height label |
| height_cm | unsignedSmallInteger | Yes | Height in centimeters |
| weight_imperial | string(40) | Yes | Weight label |
| weight_kg | unsignedSmallInteger | Yes | Weight in kilograms |
| acquisition_method | string(80) | Yes | Acquisition method |
| acquisition_details | text | Yes | Acquisition details |
| acquisition_year | unsignedSmallInteger | Yes | Acquisition year |
| acquisition_round | unsignedTinyInteger | Yes | Acquisition round |
| acquisition_overall_pick | unsignedSmallInteger | Yes | Acquisition overall pick |
| acquisition_draft_team | string(40) | Yes | Draft team abbreviation |
| elc_signing_age | unsignedTinyInteger | Yes | Entry-level contract signing age |
| waivers_eligibility_age | unsignedTinyInteger | Yes | Waivers eligibility age |
| api_last_updated | timestamp | Yes | CapWages API last-updated timestamp |
| raw_payload | json | Yes | Raw CapWages detail payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `slug`
- Index: `nhl_id`
- Index: `player_external_identity_id`
- Index: `player_id`
- Index: `(league_status, team, position)`
- Implicit (FK index): `player_external_identity_id`
- Implicit (FK index): `player_id`

---

## contract_seasons

**Organization-owned:** No
**Purpose:** Season-by-season salary and cap details for player contracts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| contract_id | bigint | No | FK -> contracts.id (CASCADE) |
| season_key | unsignedInteger | No | Raw season code, e.g. `20252026` |
| label | string(7) | Yes | Human-readable label, e.g. `2025-26` |
| clause | string | Yes | Contract clause |
| cap_hit | unsignedBigInteger | Yes | Cap hit in source units |
| aav | unsignedBigInteger | Yes | Average annual value |
| performance_bonuses | unsignedBigInteger | Yes | Performance bonuses |
| signing_bonuses | unsignedBigInteger | Yes | Signing bonuses |
| base_salary | unsignedBigInteger | Yes | Base salary |
| total_salary | unsignedBigInteger | Yes | Total salary |
| minors_salary | unsignedBigInteger | Yes | Minors salary |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(contract_id, season_key)`
- Implicit (FK index): `contract_id`

---

## contracts

**Organization-owned:** No
**Purpose:** Top-level NHL contract records imported for players.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| contract_type | string | No | Source contract type |
| contract_length | string | Yes | Contract length |
| contract_value | unsignedBigInteger | Yes | Total contract value |
| expiry_status | string | Yes | Expiry status |
| signing_team | string | Yes | Signing team |
| signing_date | date | Yes | Signing date |
| signed_by | string | Yes | Signing authority/source |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Implicit (FK index): `player_id`

---

## discord_commands

**Organization-owned:** No
**Purpose:** Registry of Discord bot commands, handlers, defaults, and command metadata.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| command_slug | string(120) | No | Primary key |
| name | string(80) | No | Display/command name |
| parent_slug | string(120) | Yes | FK -> discord_commands.command_slug (SET NULL) |
| description | text | Yes | Command description |
| handler_kind | enum | No | `route`, `service`, `job` |
| handler_ref | string | No | Handler reference |
| http_method | enum | Yes | `GET`, `POST` |
| usage | text | Yes | Usage text |
| link_path | string(255) | Yes | Related app path |
| brand_hint | text | Yes | Display hint |
| param_keys | json | Yes | Parameter keys |
| enum_options | json | Yes | Option metadata |
| has_defaults | boolean | No | Defaults to `false` |
| defaults | json | Yes | Default payload |
| allowed_overrides | json | Yes | Override metadata |
| max_sorts | unsignedSmallInteger | No | Defaults to `1` |
| auth_scope | string(32) | No | Defaults to `user` |
| enabled | boolean | No | Defaults to `true` |
| version | unsignedSmallInteger | No | Defaults to `1` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `command_slug`
- Index: `(parent_slug, name)`
- Implicit (FK index): `parent_slug`

---

## discord_organizations

**Organization-owned:** Yes
**Purpose:** Legacy/auxiliary mapping between organizations and connected Discord servers.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| discord_server_id | bigint | No | FK -> discord_servers.id (CASCADE) |
| linked_at | timestamp | Yes | Link timestamp |
| meta | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `discord_server_id`
- Index: `(organization_id, discord_server_id)`
- Implicit (FK index): `organization_id`
- Implicit (FK index): `discord_server_id`

---

## discord_servers

**Organization-owned:** Yes
**Purpose:** Discord guilds attached to organizations for community/bot workflows.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| discord_guild_id | string(32) | No | Discord guild ID |
| discord_guild_name | string | Yes | Discord guild name |
| installed_by_discord_user_id | string(32) | Yes | Discord installer user ID |
| access_token | text | Yes | OAuth token |
| refresh_token | text | Yes | OAuth refresh token |
| token_expires_at | timestamp | Yes | Token expiry |
| granted_permissions | string | Yes | Discord permission grant |
| meta | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `discord_guild_id`
- Unique: `(organization_id, discord_guild_id)`
- Index: `installed_by_discord_user_id`
- Implicit (FK index): `organization_id`

---

## event_unit_shifts

**Organization-owned:** No
**Purpose:** Join table connecting play-by-play events to NHL unit shifts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| event_id | bigint | No | FK -> play_by_plays.id (CASCADE) |
| unit_shift_id | bigint | No | FK -> nhl_unit_shifts.id (CASCADE) |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(event_id, unit_shift_id)`
- Implicit (FK index): `event_id`
- Implicit (FK index): `unit_shift_id`

---

## failed_jobs

**Organization-owned:** No
**Purpose:** Laravel failed queue job records.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| uuid | string | No | Unique job UUID |
| connection | text | No | Queue connection |
| queue | text | No | Queue name |
| payload | longText | No | Serialized payload |
| exception | longText | No | Exception text |
| failed_at | timestamp | No | Defaults to current timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `uuid`

---

## fantrax_players

**Organization-owned:** No
**Purpose:** Fantrax player identity records linked to canonical DynastyIQ players.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | Yes | FK -> players.id (SET NULL), unique |
| fantrax_id | string | No | Unique Fantrax player ID |
| statsinc_id | unsignedInteger | Yes | Stats Inc ID |
| rotowire_id | unsignedInteger | Yes | Rotowire ID |
| sport_radar_id | string(255) | Yes | Sportradar ID |
| team | string | Yes | Team from Fantrax payload |
| name | string | Yes | Player name from Fantrax payload |
| position | string | Yes | Position from Fantrax payload |
| raw_meta | json | Yes | Raw source metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `player_id`
- Unique: `fantrax_id`
- Implicit (FK index): `player_id`

---

## fantasy_scoring_category_mappings

**Organization-owned:** No
**Purpose:** Platform-neutral scoring category dictionary rows that map provider category labels to DynastyIQ stat columns, formulas, or supportability statuses.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform | string(32) | No | Fantasy platform, e.g. `fantrax` |
| provider_label | string | No | Provider-facing category label |
| definition | text | Yes | Provider category definition |
| alignment_status | string(32) | No | Mapping support status |
| formula | text | Yes | DynastyIQ formula or stat key expression |
| required_schema_columns | json | Yes | DynastyIQ schema/stat columns needed for the mapping |
| unavailable_reason | text | Yes | Reason the category cannot currently be supported |
| notes | text | Yes | Import or product notes |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform, provider_label)` (`uq_fantasy_category_mapping_provider_label`)
- Index: `(platform, alignment_status)` (`ix_fantasy_category_mapping_status`)

---

## draft_queue_items

**Organization-owned:** No; draft/user scoped
**Purpose:** Private ordered manager queue entries for a canonical draft.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| draft_id | bigint | No | FK -> drafts.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| rank | unsignedInteger | No | User-specific queue order within the draft |
| notes | text | Yes | Optional manager notes |
| locked_until | timestamp | Yes | Optional temporary lock window for future auto-pick behavior |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(draft_id, user_id, player_id)` (`uq_draft_queue_items_player`)
- Unique: `(draft_id, user_id, rank)` (`uq_draft_queue_items_rank`)
- Index: `(draft_id, user_id, rank)` (`idx_draft_queue_items_user_rank`)
- Implicit (FK index): `draft_id`
- Implicit (FK index): `user_id`
- Implicit (FK index): `player_id`

---

## fantrax_draft_states

**Organization-owned:** No; platform-league owned
**Purpose:** Current persisted Fantrax draft payload state used to determine polling cadence and pick deltas.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE), unique |
| draft_at | timestamp | Yes | Provider draft datetime when known |
| status | string(32) | No | Current normalized draft status |
| current_draft_pick_count | unsignedInteger | No | Count from Fantrax currentDraftPicks |
| poll_interval_minutes | unsignedSmallInteger | No | Per-league poll interval |
| draft_results_hash | string(64) | Yes | Latest draft results payload hash |
| draft_picks_hash | string(64) | Yes | Latest draft pick info payload hash |
| raw_draft_results | json | Yes | Latest raw draft results payload |
| raw_draft_pick_info | json | Yes | Latest raw draft pick info payload |
| last_checked_at | timestamp | Yes | Last poll/persist time |
| last_detected_pick_at | timestamp | Yes | Last time a new made-pick delta was detected |
| meta | json | Yes | Optional diagnostics |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `platform_league_id` (`uq_fantrax_draft_state_league`)
- Index: `(status, last_checked_at)` (`idx_fantrax_draft_state_status_checked`)
- Implicit (FK index): `platform_league_id`

---

## fantrax_draft_picks

**Organization-owned:** No; platform-league owned
**Purpose:** Current persisted Fantrax draft pick rows used to detect when an unmade pick receives a player id.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| provider_pick_key | string(120) | No | Stable provider-derived pick key |
| overall_pick | unsignedInteger | Yes | Overall pick number when known |
| round | unsignedInteger | Yes | Draft round |
| pick | unsignedInteger | Yes | Provider pick value |
| pick_in_round | unsignedInteger | Yes | Pick number within round |
| fantrax_team_id | string | Yes | Fantrax drafting team id |
| fantrax_player_id | string | Yes | Fantrax player id; null means unmade pick |
| drafted_at | timestamp | Yes | Provider pick timestamp when known |
| detected_at | timestamp | Yes | First local detection time for a made pick |
| announced_at | timestamp | Yes | First local announcement side-effect time for toast/Discord idempotency |
| payload_hash | string(64) | No | Row payload hash |
| raw_payload | json | Yes | Raw provider pick row |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, provider_pick_key)` (`uq_fantrax_draft_pick_provider`)
- Index: `(platform_league_id, overall_pick)` (`idx_fantrax_draft_pick_overall`)
- Index: `(platform_league_id, fantrax_player_id)` (`idx_fantrax_draft_pick_player`)
- Implicit (FK index): `platform_league_id`

---

## yahoo_fantasy_connections

**Organization-owned:** No
**Purpose:** Durable Yahoo Fantasy OAuth grants used by admin-triggered Yahoo Fantasy imports.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| external_id | string | Yes | Yahoo account or proof metadata identifier when available |
| display_name | string | Yes | Display label for the connected Yahoo grant |
| email | string | Yes | Yahoo email when available |
| status | string | No | Connection status, defaults to `connected` |
| access_token | text | No | Encrypted OAuth access token |
| refresh_token | text | Yes | Encrypted OAuth refresh token |
| token_expires_at | timestamp | Yes | OAuth access token expiry |
| scopes | json | Yes | Granted OAuth scopes |
| connected_at | timestamp | Yes | Initial or most recent connection timestamp |
| last_used_at | timestamp | Yes | Most recent API call timestamp |
| last_error | text | Yes | Most recent token/API error text |
| meta | json | Yes | Yahoo proof or provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `user_id`
- Index: `status`
- Index: `external_id`
- Index: `token_expires_at`
- Implicit (FK index): `user_id`

---

## yahoo_players

**Organization-owned:** No
**Purpose:** Yahoo Fantasy hockey player records staged before provider identity matching.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_external_identity_id | bigint | Yes | FK -> player_external_identities.id (SET NULL) |
| player_id | bigint | Yes | FK -> players.id (SET NULL) |
| game_key | string(40) | No | Yahoo Fantasy game key, such as `465` |
| player_key | string(120) | No | Unique Yahoo player resource key, such as `465.p.5980` |
| yahoo_player_id | string(80) | No | Yahoo player id within the game |
| full_name | string | Yes | Yahoo full player name |
| first_name | string | Yes | Yahoo first name |
| last_name | string | Yes | Yahoo last name |
| editorial_team_abbr | string(40) | Yes | Yahoo editorial NHL team abbreviation |
| display_position | string(40) | Yes | Yahoo display position string |
| eligible_positions | json | Yes | Yahoo eligible positions |
| raw_payload | json | Yes | Raw Yahoo player XML converted to an auditable payload |
| imported_at | timestamp | Yes | Most recent Yahoo import timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `player_key`
- Unique: `(game_key, yahoo_player_id)`
- Index: `game_key`
- Index: `player_external_identity_id`
- Index: `player_id`
- Index: `(editorial_team_abbr, display_position)`
- Implicit (FK index): `player_external_identity_id`
- Implicit (FK index): `player_id`

---

## import_runs

**Organization-owned:** No
**Purpose:** Lifecycle tracking for admin-triggered import runs by source.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source | string | No | Import source key |
| status | string | No | Import lifecycle status: `working`, `completed`, or `failed` |
| command | string | Yes | Artisan command name |
| options | json | Yes | Command options payload |
| ran_at | timestamp | No | Legacy run timestamp; initialized at start and updated to terminal timestamp |
| batch_id | string | Yes | Optional batch identifier |
| started_at | timestamp | Yes | Import start timestamp |
| finished_at | timestamp | Yes | Import finish timestamp |
| duration_seconds | integer | Yes | Total runtime in seconds |
| total_records | integer | Yes | Estimated total records for progress UI |
| processed_records | integer | No | Records attempted or processed by the import |
| successful_records | integer | No | Records processed without provider/job exception |
| failed_records | integer | No | Records skipped due to provider or connection failures |
| skipped_records | integer | No | Records skipped due to local import conditions |
| progress_label | string | Yes | User-facing label for the progress unit |
| error_message | text | Yes | Failure message when status is failed |
| estimated_cost_usd | decimal(12,6) | No | Persisted estimated provider cost accumulated during the import run |
| meta | json | Yes | Additional import metadata, including `work_batch_id` for child import batches, run-scoped X resource counts and rates, `lineup_review` activity/post reviews for targeted lineup refreshes, and `fantrax_players` containing durable player `entries` and the next `offset` until import completion (retained on failure) |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `source`

---

## integration_secrets

**Organization-owned:** No; user-owned
**Purpose:** Per-user integration secret storage, currently used for Fantrax connection state.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| provider | enum | No | `fantrax`, `yahoo`, `espn`, `rotowire`, `discord` |
| secret | text | Yes | Stored integration secret |
| status | enum | No | `connected`, `needs_setup`, `error`; defaults to `needs_setup` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(user_id, provider)`
- Implicit (FK index): `user_id`

---

## job_batches

**Organization-owned:** No
**Purpose:** Laravel queue batch tracking.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | string | No | Primary key |
| name | string | No | Batch name |
| total_jobs | integer | No | Total job count |
| pending_jobs | integer | No | Pending job count |
| failed_jobs | integer | No | Failed job count |
| failed_job_ids | longText | No | Failed job IDs |
| options | mediumText | Yes | Serialized batch options |
| cancelled_at | integer | Yes | Cancellation timestamp |
| created_at | integer | No | Creation timestamp |
| finished_at | integer | Yes | Finish timestamp |

### Keys & Indexes

- PK: `id`

---

## jobs

**Organization-owned:** No
**Purpose:** Laravel queue jobs.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| queue | string | No | Queue name |
| payload | longText | No | Serialized payload |
| attempts | unsignedTinyInteger | No | Attempt count |
| reserved_at | unsignedInteger | Yes | Reservation timestamp |
| available_at | unsignedInteger | No | Availability timestamp |
| created_at | unsignedInteger | No | Creation timestamp |

### Keys & Indexes

- PK: `id`
- Index: `queue`

---

## league_platform_league

**Organization-owned:** Indirectly via `leagues`
**Purpose:** Links internal community leagues to external platform leagues.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| league_id | bigint | No | FK -> leagues.id (CASCADE) |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| linked_at | timestamp | Yes | Link timestamp |
| archived_at | timestamp | Yes | Binding archive timestamp |
| status | string | Yes | Link status, e.g. `active`, `pending`, `unlinked` |
| meta | json | Yes | Link metadata, including community league draft notification settings and transaction output channel settings |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `(league_id, status, linked_at)` (`ix_league_status_linked`)
- Index: `(platform_league_id, linked_at)` (`ix_pl_linked`)
- Index: `(league_id, platform_league_id, status)` (`ix_lpl_league_platform_status`)
- Index: `(platform_league_id, status)` (`ix_lpl_platform_status`)
- Implicit (FK index): `league_id`
- Implicit (FK index): `platform_league_id`

### Notes

- Active binding uniqueness is enforced by application service logic so provider scope and binding history can be represented without duplicating `platform_leagues`.
- Provider scope metadata, when present, is stored in `meta` with `scope_type`, `scope_key`, and `scope_label`.

---

## league_user_teams

**Organization-owned:** No; user/platform-league owned
**Purpose:** Maps users to their active teams in external platform leagues.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| team_id | bigint | No | FK -> platform_teams.id (CASCADE) |
| is_active | boolean | No | Defaults to `true` |
| is_visible | boolean | No | Defaults to `true`; user-specific Leagues list visibility |
| sort_order | unsigned integer | No | Defaults to `0`; user-specific Leagues list ordering |
| extras | json | Yes | Platform metadata |
| synced_at | timestamp | Yes | Last sync timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(user_id, platform_league_id)` (`uq_user_league`)
- Unique: `(user_id, team_id)` (`uq_user_team`)
- Index: `(platform_league_id, team_id)` (`idx_league_team_lookup`)
- Implicit (FK index): `user_id`
- Implicit (FK index): `platform_league_id`
- Implicit (FK index): `team_id`

---

## leagues

**Organization-owned:** Indirectly through `organization_leagues`
**Purpose:** Internal DynastyIQ league records that may link to one or more external platform leagues.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | League name; not globally unique |
| sport | string | Yes | Sport key |
| synced_at | timestamp | Yes | Last sync timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `name`

---

## member_profiles

**Organization-owned:** Yes
**Purpose:** Canonical member identities within an organization, populated from provider data such as Patreon.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| email | string | Yes | Member email |
| display_name | string | Yes | Member display name |
| avatar_url | string | Yes | Avatar URL |
| external_ids | json | Yes | Provider IDs |
| metadata | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(organization_id, email)`
- Implicit (FK index): `organization_id`

---

## membership_events

**Organization-owned:** Indirectly through provider account or membership
**Purpose:** Audit/event log for membership changes and Patreon webhook processing.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| membership_id | bigint | Yes | FK -> memberships.id (SET NULL) |
| provider_account_id | bigint | Yes | FK -> provider_accounts.id (SET NULL) |
| event_type | string | No | Event type |
| payload | json | Yes | Event payload |
| occurred_at | timestamp | Yes | Event occurrence timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Implicit (FK index): `membership_id`
- Implicit (FK index): `provider_account_id`

---

## membership_tiers

**Organization-owned:** Yes
**Purpose:** Membership tier records synced from provider accounts such as Patreon.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| provider_account_id | bigint | Yes | FK -> provider_accounts.id (CASCADE) |
| provider | string | Yes | Provider key |
| external_id | string | Yes | Provider tier ID |
| name | string | No | Tier name |
| amount_cents | unsignedBigInteger | Yes | Pledge amount in cents |
| currency | string(3) | Yes | Currency code |
| description | text | Yes | Tier description |
| is_active | boolean | No | Defaults to `true` |
| synced_at | timestamp | Yes | Last sync timestamp |
| metadata | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(provider_account_id, external_id)`
- Implicit (FK index): `organization_id`
- Implicit (FK index): `provider_account_id`

---

## memberships

**Organization-owned:** Yes
**Purpose:** Provider-backed memberships for organization/community members.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| provider_account_id | bigint | Yes | FK -> provider_accounts.id (CASCADE) |
| member_profile_id | bigint | No | FK -> member_profiles.id (CASCADE) |
| membership_tier_id | bigint | Yes | FK -> membership_tiers.id (SET NULL) |
| provider | string | Yes | Provider key |
| provider_member_id | string | Yes | Provider member ID |
| status | string | No | Defaults to `active` |
| pledge_amount_cents | unsignedBigInteger | Yes | Pledge amount in cents |
| currency | string(3) | Yes | Currency code |
| started_at | timestamp | Yes | Membership start |
| ended_at | timestamp | Yes | Membership end |
| synced_at | timestamp | Yes | Last sync timestamp |
| metadata | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(provider_account_id, provider_member_id)`
- Implicit (FK index): `organization_id`
- Implicit (FK index): `provider_account_id`
- Implicit (FK index): `member_profile_id`
- Implicit (FK index): `membership_tier_id`

---

## nhl_boxscores

**Organization-owned:** No
**Purpose:** Per-game NHL boxscore stat lines imported from NHL data.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | unsignedBigInteger | No | NHL game ID; indexed |
| nhl_player_id | unsignedBigInteger | Yes | NHL player ID; indexed |
| nhl_team_id | unsignedBigInteger | No | NHL team ID; indexed |
| sweater_number | integer | No | Defaults to `0` |
| goals | integer | No | Defaults to `0` |
| assists | integer | No | Defaults to `0` |
| points | integer | No | Defaults to `0` |
| plus_minus | integer | No | Defaults to `0` |
| penalty_minutes | integer | No | Defaults to `0` |
| toi | string | Yes | Raw time on ice |
| toi_seconds | integer | Yes | Time on ice in seconds |
| shifts | unsignedSmallInteger | No | Shift count; default `0` |
| sog | integer | No | Shots on goal; defaults to `0` |
| hits | integer | No | Defaults to `0` |
| blocks | integer | No | Defaults to `0` |
| faceoffs_won | integer | No | Defaults to `0` |
| faceoffs_lost | integer | No | Defaults to `0` |
| faceoff_win_percentage | float | No | Defaults to `0` |
| power_play_goals | integer | No | Defaults to `0` |
| power_play_assists | integer | No | Defaults to `0` |
| short_handed_goals | integer | No | Defaults to `0` |
| short_handed_assists | integer | No | Defaults to `0` |
| giveaways | integer | No | Defaults to `0` |
| takeaways | integer | No | Defaults to `0` |
| goals_against | integer | No | Defaults to `0` |
| saves | integer | No | Defaults to `0` |
| shots_against | integer | No | Defaults to `0` |
| ev_saves | integer | No | Defaults to `0` |
| ev_shots_against | integer | No | Defaults to `0` |
| ev_goals_against | unsignedSmallInteger | No | Even-strength goals against; default `0` |
| pp_saves | integer | No | Defaults to `0` |
| pp_shots_against | integer | No | Defaults to `0` |
| pp_goals_against | unsignedSmallInteger | No | Power-play goals against; default `0` |
| pk_saves | integer | No | Defaults to `0` |
| pk_shots_against | integer | No | Defaults to `0` |
| pk_goals_against | unsignedSmallInteger | No | Penalty-kill goals against; default `0` |
| position | string | Yes | Position |
| player_name | string | Yes | Player name |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, nhl_player_id)`
- Index: `nhl_game_id`
- Index: `nhl_player_id`
- Index: `nhl_team_id`

---

## nhl_game_summaries

**Organization-owned:** No
**Purpose:** Derived per-player per-game NHL stat summaries from play-by-play.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | FK -> nhl_games.nhl_game_id (CASCADE) |
| nhl_player_id | bigint | No | FK -> players.nhl_id (CASCADE) |
| nhl_team_id | unsignedInteger | No | NHL team ID |
| g | unsignedSmallInteger | No | Goals; default `0` |
| evg | unsignedSmallInteger | No | Even-strength goals; default `0` |
| a | unsignedSmallInteger | No | Assists; default `0` |
| eva | unsignedSmallInteger | No | Even-strength assists; default `0` |
| a1 | unsignedSmallInteger | No | Primary assists; default `0` |
| eva1 | unsignedSmallInteger | No | Even-strength primary assists; default `0` |
| a2 | unsignedSmallInteger | No | Secondary assists; default `0` |
| eva2 | unsignedSmallInteger | No | Even-strength secondary assists; default `0` |
| pts | unsignedSmallInteger | No | Points; default `0` |
| evpts | unsignedSmallInteger | No | Even-strength points; default `0` |
| gwg | unsignedTinyInteger | No | Game-winning goals; default `0` |
| otg | unsignedTinyInteger | No | Overtime goals; default `0` |
| ota | unsignedTinyInteger | No | Overtime assists; default `0` |
| shog | unsignedSmallInteger | No | Shootout goals; default `0` |
| shogwg | unsignedTinyInteger | No | Shootout game-winning goals; default `0` |
| ps | unsignedSmallInteger | No | Penalty shots; default `0` |
| psg | unsignedSmallInteger | No | Penalty shot goals; default `0` |
| ens | unsignedSmallInteger | No | Empty-net shots/events; default `0` |
| eng | unsignedSmallInteger | No | Empty-net goals; default `0` |
| fg | unsignedTinyInteger | No | First goals; default `0` |
| htk | unsignedTinyInteger | No | Hat trick flag/count; default `0` |
| plus_minus | smallInteger | No | Plus/minus; default `0` |
| pim | unsignedSmallInteger | No | Penalty minutes; default `0` |
| f | unsignedSmallInteger | No | Faceoffs/events; default `0` |
| toi | unsignedInteger | Yes | Time on ice in seconds |
| shifts | unsignedSmallInteger | No | Shift count; default `0` |
| ppg | unsignedSmallInteger | No | Power-play goals; default `0` |
| ppa | unsignedSmallInteger | No | Power-play assists; default `0` |
| ppa1 | unsignedSmallInteger | No | Power-play primary assists; default `0` |
| ppa2 | unsignedSmallInteger | No | Power-play secondary assists; default `0` |
| ppp | unsignedSmallInteger | No | Power-play points; default `0` |
| pkg | unsignedSmallInteger | No | Penalty-kill goals; default `0` |
| pka | unsignedSmallInteger | No | Penalty-kill assists; default `0` |
| pkp | unsignedSmallInteger | No | Penalty-kill points; default `0` |
| b | unsignedSmallInteger | No | Blocks; default `0` |
| b_teammate | unsignedSmallInteger | No | Teammate blocks; default `0` |
| h | unsignedSmallInteger | No | Hits; default `0` |
| th | unsignedSmallInteger | No | Hits taken; default `0` |
| gv | unsignedSmallInteger | No | Giveaways; default `0` |
| tk | unsignedSmallInteger | No | Takeaways; default `0` |
| tkvgv | smallInteger | No | Takeaway minus giveaway; default `0` |
| fow | unsignedSmallInteger | No | Faceoffs won; default `0` |
| fol | unsignedSmallInteger | No | Faceoffs lost; default `0` |
| fot | unsignedSmallInteger | No | Faceoffs total; default `0` |
| fow_percentage | decimal(5,2) | No | Faceoff win percentage; default `0` |
| sog | unsignedSmallInteger | No | Shots on goal; default `0` |
| ppsog | unsignedSmallInteger | No | Power-play shots on goal; default `0` |
| evsog | unsignedSmallInteger | No | Even-strength shots on goal; default `0` |
| pksog | unsignedSmallInteger | No | Penalty-kill shots on goal; default `0` |
| sm | unsignedSmallInteger | No | Shot misses; default `0` |
| ppsm | unsignedSmallInteger | No | Power-play shot misses; default `0` |
| evsm | unsignedSmallInteger | No | Even-strength shot misses; default `0` |
| pksm | unsignedSmallInteger | No | Penalty-kill shot misses; default `0` |
| sb | unsignedSmallInteger | No | Shots blocked; default `0` |
| ppsb | unsignedSmallInteger | No | Power-play shots blocked; default `0` |
| evsb | unsignedSmallInteger | No | Even-strength shots blocked; default `0` |
| pksb | unsignedSmallInteger | No | Penalty-kill shots blocked; default `0` |
| sat | unsignedSmallInteger | No | Shot attempts; default `0` |
| ppsat | unsignedSmallInteger | No | Power-play shot attempts; default `0` |
| evsat | unsignedSmallInteger | No | Even-strength shot attempts; default `0` |
| pksat | unsignedSmallInteger | No | Penalty-kill shot attempts; default `0` |
| hdsat | unsignedSmallInteger | No | High-danger shot attempts from latest goal-model bucket probability >= 0.10; default `0` |
| evhdsat | unsignedSmallInteger | No | Even-strength high-danger shot attempts from latest goal-model bucket probability >= 0.10; default `0` |
| pphdsat | unsignedSmallInteger | No | Power-play high-danger shot attempts from latest goal-model bucket probability >= 0.10; default `0` |
| pkhdsat | unsignedSmallInteger | No | Penalty-kill high-danger shot attempts from latest goal-model bucket probability >= 0.10; default `0` |
| sa | unsignedSmallInteger | No | Shots against; default `0` |
| evsa | unsignedSmallInteger | No | Even-strength shots against; default `0` |
| ppsa | unsignedSmallInteger | No | Power-play shots against; default `0` |
| pksa | unsignedSmallInteger | No | Penalty-kill shots against; default `0` |
| sv | unsignedSmallInteger | No | Saves; default `0` |
| evsv | unsignedSmallInteger | No | Even-strength saves; default `0` |
| ppsv | unsignedSmallInteger | No | Power-play saves; default `0` |
| pksv | unsignedSmallInteger | No | Penalty-kill saves; default `0` |
| shosv | unsignedSmallInteger | No | Shootout saves; default `0` |
| so | unsignedSmallInteger | No | Shutouts; default `0` |
| ga | unsignedSmallInteger | No | Goals against; default `0` |
| evga | unsignedSmallInteger | No | Even-strength goals against; default `0` |
| ppga | unsignedSmallInteger | No | Power-play goals against; default `0` |
| pkga | unsignedSmallInteger | No | Penalty-kill goals against; default `0` |
| sog_p | decimal(6,3) | No | Shot percentage metric; default `0` |
| ppsog_p | decimal(6,3) | No | Power-play shot percentage metric; default `0` |
| evsog_p | decimal(6,3) | No | Even-strength shot percentage metric; default `0` |
| pksog_p | decimal(6,3) | No | Penalty-kill shot percentage metric; default `0` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, nhl_player_id)`
- Index: `(nhl_player_id, nhl_team_id)`
- Implicit (FK index): `nhl_game_id`
- Implicit (FK index): `nhl_player_id`

---

## nhl_games

**Organization-owned:** No
**Purpose:** NHL schedule/game metadata imported from NHL APIs.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| nhl_game_id | unsignedBigInteger | No | Primary key; source NHL game ID |
| home_pp_goals | unsignedSmallInteger | Yes | Actual home PP goals from right-rail teamGameStats.powerPlay numerator |
| home_pp_opportunities | unsignedSmallInteger | Yes | Actual home PP opportunities from the same goals/opportunities pair |
| away_pp_goals | unsignedSmallInteger | Yes | Actual away PP goals from right-rail teamGameStats.powerPlay numerator |
| away_pp_opportunities | unsignedSmallInteger | Yes | Actual away PP opportunities from the same pair; missing coverage stays NULL |
| season_id | string | No | NHL season ID |
| game_type | integer | No | NHL game type |
| game_date | date | No | Game date |
| game_dow | string | No | Day of week |
| game_month | string | No | Month label |
| venue | string | Yes | Venue name |
| venue_location | string | Yes | Venue location |
| start_time_utc | timestamp | Yes | UTC start time |
| eastern_utc_offset | string(6) | Yes | Eastern UTC offset |
| venue_utc_offset | string(6) | Yes | Venue UTC offset |
| shootout_in_use | boolean | No | Defaults to `false` |
| ot_in_use | boolean | No | Defaults to `false` |
| game_state | string(20) | Yes | NHL game state |
| game_schedule_state | string(20) | Yes | NHL schedule state |
| current_period | integer | Yes | Current period |
| period_type | string(10) | Yes | Period type |
| max_regulation_periods | integer | Yes | Max regulation periods |
| clock_time_remaining | string(20) | Yes | Clock text |
| clock_seconds_remaining | string(20) | Yes | Clock seconds text |
| clock_running | string(20) | Yes | Clock running flag text |
| clock_in_intermission | string(20) | Yes | Intermission flag text |
| clock_display_period | string(20) | Yes | Display period |
| clock_max_periods | string(20) | Yes | Clock max periods |
| tv_broadcasts | json | Yes | Broadcast metadata |
| game_outcome | json | Yes | Outcome metadata |
| home_team_id | bigint | Yes | Home NHL team ID |
| home_team_common_name | string | Yes | Home team common name |
| home_team_abbrev | string(10) | Yes | Home team abbreviation |
| home_team_score | integer | Yes | Home score |
| home_team_sog | integer | Yes | Home shots on goal |
| home_team_logo | string | Yes | Home logo |
| home_team_dark_logo | string | Yes | Home dark logo |
| home_team_place_name | string | Yes | Home place name |
| away_team_id | bigint | Yes | Away NHL team ID |
| away_team_common_name | string | Yes | Away team common name |
| away_team_abbrev | string(10) | Yes | Away team abbreviation |
| away_team_score | integer | Yes | Away score |
| away_team_sog | integer | Yes | Away shots on goal |
| away_team_logo | string | Yes | Away logo |
| away_team_dark_logo | string | Yes | Away dark logo |
| away_team_place_name | string | Yes | Away place name |
| limited_scoring | boolean | No | Defaults to `false` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `nhl_game_id`
- Index: `season_id`
- Index: `game_date`
- Index: `home_team_id`
- Index: `away_team_id`

---

## nhl_officials

**Organization-owned:** No
**Purpose:** Normalized NHL official identities observed from game context payloads.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| display_name | string(120) | No | Provider display name |
| normalized_name | string(120) | No | ASCII/lowercase normalized identity key |
| metadata | json | Yes | Optional provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `normalized_name`

---

## nhl_staff

**Organization-owned:** No
**Purpose:** Normalized NHL team staff identities observed from game context payloads.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| display_name | string(120) | No | Provider display name |
| normalized_name | string(120) | No | ASCII/lowercase normalized identity key |
| metadata | json | Yes | Optional provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `normalized_name`

---

## nhl_game_officials

**Organization-owned:** No
**Purpose:** Game-scoped NHL referee and linesman assignments.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | unsignedBigInteger | No | FK -> `nhl_games.nhl_game_id` |
| nhl_official_id | foreignId | No | FK -> `nhl_officials.id` |
| role | string(32) | No | `referee` or `linesman` |
| sequence | unsignedSmallInteger | No | Role-local provider order; defaults to `1` |
| provider_name | string(120) | No | Provider display name snapshot |
| source | string(32) | No | `right-rail` |
| raw_payload | json | Yes | Raw provider row for audit |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `nhl_game_id` -> `nhl_games.nhl_game_id` (`cascadeOnDelete`)
- FK: `nhl_official_id` -> `nhl_officials.id` (`cascadeOnDelete`)
- Unique: `(nhl_game_id, role, sequence)`
- Index: `(nhl_game_id, role)`
- Index: `(nhl_official_id, role)`

---

## nhl_game_team_staff

**Organization-owned:** No
**Purpose:** Game-scoped NHL team staff assignments such as head coaches.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | unsignedBigInteger | No | FK -> `nhl_games.nhl_game_id` |
| nhl_staff_id | foreignId | No | FK -> `nhl_staff.id` |
| nhl_team_id | unsignedBigInteger | Yes | NHL team ID snapshot from `nhl_games` |
| team_side | string(16) | No | `away` or `home` |
| role | string(32) | No | `head_coach` |
| provider_name | string(120) | No | Provider display name snapshot |
| source | string(32) | No | `right-rail` |
| raw_payload | json | Yes | Raw provider row for audit |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `nhl_game_id` -> `nhl_games.nhl_game_id` (`cascadeOnDelete`)
- FK: `nhl_staff_id` -> `nhl_staff.id` (`cascadeOnDelete`)
- Unique: `(nhl_game_id, team_side, role)`
- Index: `(nhl_game_id, team_side)`
- Index: `(nhl_staff_id, role)`

---

## nhl_import_progress

**Organization-owned:** No
**Purpose:** Import pipeline state for each NHL game and import stage.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| run_id | foreignId | Yes | Admin-visible NHL game import run that seeded or owns this stage row |
| season_id | string(8) | No | NHL season ID |
| game_date | date | No | Game date |
| game_id | string(10) | No | NHL game ID as string |
| game_type | unsignedTinyInteger | Yes | NHL game type |
| import_type | enum | No | `pbp`, `summary`, `boxscore`, `shifts`, `shift-units`, `connect-events`, `html-pbp-verify`, `sum-game-units`, `validate-summary` |
| items_count | unsignedInteger | No | Defaults to `0` |
| status | enum | No | `scheduled`, `running`, `error`, `completed`, `skipped`; defaults to `scheduled` |
| discovered_at | timestamp | Yes | Discovery timestamp |
| last_error | text | Yes | Last import error |
| sentry_event_id | string(64) | Yes | Sentry event id captured for the latest stage failure |
| failure_category | string(32) | Yes | Failure category such as `infra`, `provider`, `data_integrity`, or `code` |
| retryable | boolean | Yes | Whether the captured failure category is safe to retry operationally |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique partial index: `(game_id, import_type)` where `run_id IS NULL`
- Unique partial index: `(run_id, game_id, import_type)` where `run_id IS NOT NULL`
- FK: `run_id` -> `nhl_game_import_runs.id` (`nullOnDelete`)
- Index: `(run_id, status)`
- Index: `(run_id, game_date)`
- Index: `(season_id, game_date)`
- Index: `failure_category`
- Index: `retryable`
- Index: `status`
- Index: `game_type`
- Index: `(season_id, game_type)`

### Behavioral Notes

- `NhlImportOrchestrator` advances game imports in order: play-by-play -> summary -> boxscore -> shifts -> shift units -> event connections -> HTML PBP verification -> game unit summaries -> validation.
- New scheduled rows created by admin or CLI discovery are linked to `nhl_game_import_runs` through `run_id`; null `run_id` rows remain legacy-compatible and are read by date range.
- Run-scoped rows are unique per run/game/stage so separate admin runs can track the same NHL game stage without colliding with earlier runs.

---

## nhle_league_factors

**Organization-owned:** No
**Purpose:** Versioned NHLe translation factors for external league scoring equivalency.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source | string(64) | No | Source slug, e.g. `nl_ice_data` |
| source_version | string(16) | No | Source version year, e.g. `2026` |
| model_name | string(120) | No | Source model name |
| model_window | string(120) | No | Seasons included in source model |
| source_league_name | string(120) | No | League name exactly as used by the source |
| mapped_league_codes | json | Yes | DynastyIQ/import league code mappings |
| points_factor | decimal(5,2) | No | Points NHLe factor |
| win_shares_factor | decimal(5,2) | No | Win Shares NHLe factor |
| source_url | string(500) | No | Source article/data URL |
| notes | text | Yes | Source or mapping notes |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(source, source_version, source_league_name)`
- Index: `(source, source_version)`

---

## nhl_game_source_statuses

**Organization-owned:** No
**Purpose:** Provider source availability status for NHL game import preflight checks.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | unsignedBigInteger | No | NHL game ID |
| source | string(32) | No | `pbp`, `boxscore`, `shifts`, `right-rail`, `html-pbp`, or `html-toi` |
| status | string(32) | No | `available`, `empty`, or `unavailable` |
| reason | string(120) | Yes | Source-specific block reason |
| url | text | No | Exact provider URL checked |
| details | json | Yes | Source-specific counts or error metadata |
| checked_at | timestamp | Yes | Last source check time |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, source)`
- Index: `(status, source)`
- Index: `(nhl_game_id, status)`

### Behavioral Notes

- PBP, boxscore, and shiftchart source rows are refreshed before the PBP stage is claimed.
- Right-rail payload availability and HTML play-by-play report availability are separate source rows. A right-rail payload with no context uses `right-rail` plus `right_rail_missing_context`; a missing play-by-play report URL uses `html-pbp` plus `missing_play_by_play_report`.
- PBP or boxscore rows that are not `available` skip all scheduled/running pipeline stages for that game.
- Shiftchart rows that are not `available` skip only shift-derived on-ice stages.
- Rows intentionally do not foreign-key to `nhl_games` because PBP may not have imported the game row yet.

---

## nhl_game_import_runs

**Organization-owned:** No
**Purpose:** Admin-visible NHL game import orchestration requests.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| action | string(24) | No | `discover`, `process` |
| mode | string(24) | No | Date selection mode |
| status | string(24) | No | `queued`, `running`, `completed`, `failed`; defaults to `queued` |
| start_date | date | No | Later inclusive date boundary |
| end_date | date | No | Earlier inclusive date boundary |
| date_count | unsignedInteger | No | Count of inclusive selected dates |
| queued_jobs | unsignedInteger | No | Count of jobs queued directly by the admin request |
| payload | json | Yes | Validated admin request options |
| last_error | text | Yes | Last run-level error, when recorded |
| created_by | bigint | Yes | FK to `users.id` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `created_by` -> `users.id` (NULL on delete)
- Index: `(action, status)`
- Index: `(start_date, end_date)`
- Index: `created_at`

### Behavioral Notes

- Run rows describe admin-dispatched discovery or processing requests.
- Pipeline stage progress remains sourced from `nhl_import_progress`.

---

## nhl_game_validations

**Organization-owned:** No
**Purpose:** Persist validation state for computed NHL game artifacts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | FK to `nhl_games.nhl_game_id` |
| validation_type | string | No | `summary_boxscore` or `pbp_html_report` |
| status | enum | No | `approved`, `failed`, `accepted_exception`, `incomplete`, `invalidated`, `shiftchart-mismatch` |
| mismatch_count | unsignedInteger | No | Count of persisted blocking deltas |
| checked_at | timestamp | Yes | Validation execution timestamp |
| approved_at | timestamp | Yes | Approval or exception timestamp |
| approved_by | bigint | Yes | FK to `users.id` |
| resolution | string(64) | Yes | Admin resolution for reviewable validation records |
| resolution_note | text | Yes | Optional admin resolution note |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, validation_type)`
- Index: `(status, checked_at)`

---

## nhl_game_validation_deltas

**Organization-owned:** No
**Purpose:** Persist player and field-level deltas for failed NHL game validations.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| validation_id | bigint | No | FK to `nhl_game_validations.id` |
| nhl_player_id | bigint | Yes | NHL provider player ID |
| field | string | No | Compared boxscore-side field name |
| boxscore_value | string | Yes | Official value snapshot |
| summary_value | string | Yes | Computed value snapshot |
| delta | decimal(12,3) | Yes | Computed minus official value |
| severity | enum | No | `error`, `warning`; defaults to `error` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `nhl_player_id`
- Index: `(validation_id, nhl_player_id)`

---

## nhl_pbp_source_mismatches

**Organization-owned:** No
**Purpose:** Persist event-level differences between imported API PBP and official NHL HTML PBP report rows.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| validation_id | bigint | No | FK to `nhl_game_validations.id` |
| play_by_play_id | bigint | Yes | FK to `play_by_plays.id` |
| nhl_event_id | string | Yes | NHL event identifier from API or HTML row |
| mismatch_type | string(64) | No | Event count, event field, on-ice, parser, or source availability mismatch type |
| severity | string(16) | No | `high`, `medium`, `low`, or `info` |
| period | unsignedTinyInteger | Yes | Event period when known |
| time_in_period | string(16) | Yes | Event clock when known |
| source_url | string(500) | Yes | Official HTML source URL |
| api_event | json | Yes | Comparable API PBP snapshot |
| html_event | json | Yes | Parsed HTML PBP snapshot |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `validation_id` -> `nhl_game_validations.id` (`cascadeOnDelete`)
- FK: `play_by_play_id` -> `play_by_plays.id` (`nullOnDelete`)
- Index: `nhl_event_id`
- Index: `mismatch_type`
- Index: `severity`
- Index: `(validation_id, severity)`

---

## nhl_season_stats

**Organization-owned:** No
**Purpose:** Aggregated per-player NHL season statistics by season and game type.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| season_id | string(9) | No | NHL season ID |
| nhl_player_id | bigint | No | FK -> players.nhl_id (CASCADE) |
| nhl_team_id | unsignedInteger | No | NHL team ID |
| gp | unsignedSmallInteger | No | Games played; default `0` |
| game_type | unsignedSmallInteger | No | Game type; default `0` |
| g | unsignedSmallInteger | No | Goals; default `0` |
| evg | unsignedSmallInteger | No | Even-strength goals; default `0` |
| a | unsignedSmallInteger | No | Assists; default `0` |
| eva | unsignedSmallInteger | No | Even-strength assists; default `0` |
| a1 | unsignedSmallInteger | No | Primary assists; default `0` |
| eva1 | unsignedSmallInteger | No | Even-strength primary assists; default `0` |
| a2 | unsignedSmallInteger | No | Secondary assists; default `0` |
| eva2 | unsignedSmallInteger | No | Even-strength secondary assists; default `0` |
| pts | unsignedSmallInteger | No | Points; default `0` |
| evpts | unsignedSmallInteger | No | Even-strength points; default `0` |
| plus_minus | smallInteger | No | Plus/minus; default `0` |
| gwg | unsignedTinyInteger | No | Game-winning goals; default `0` |
| otg | unsignedTinyInteger | No | Overtime goals; default `0` |
| ota | unsignedTinyInteger | No | Overtime assists; default `0` |
| shog | unsignedSmallInteger | No | Shootout goals; default `0` |
| shogwg | unsignedTinyInteger | No | Shootout game-winning goals; default `0` |
| ps | unsignedSmallInteger | No | Penalty shots; default `0` |
| psg | unsignedSmallInteger | No | Penalty shot goals; default `0` |
| f | unsignedSmallInteger | No | Faceoffs/events; default `0` |
| pim | unsignedSmallInteger | No | Penalty minutes; default `0` |
| ens | unsignedSmallInteger | No | Empty-net shots/events; default `0` |
| eng | unsignedSmallInteger | No | Empty-net goals; default `0` |
| fg | unsignedTinyInteger | No | First goals; default `0` |
| htk | unsignedTinyInteger | No | Hat trick flag/count; default `0` |
| toi | unsignedInteger | Yes | Time on ice in seconds |
| shifts | unsignedSmallInteger | No | Shift count; default `0` |
| ppg | unsignedSmallInteger | No | Power-play goals; default `0` |
| ppa | unsignedSmallInteger | No | Power-play assists; default `0` |
| ppa1 | unsignedSmallInteger | No | Power-play primary assists; default `0` |
| ppa2 | unsignedSmallInteger | No | Power-play secondary assists; default `0` |
| ppp | unsignedSmallInteger | No | Power-play points; default `0` |
| pkg | unsignedSmallInteger | No | Penalty-kill goals; default `0` |
| pka | unsignedSmallInteger | No | Penalty-kill assists; default `0` |
| pkp | unsignedSmallInteger | No | Penalty-kill points; default `0` |
| b | unsignedSmallInteger | No | Blocks; default `0` |
| b_teammate | unsignedSmallInteger | No | Teammate blocks; default `0` |
| h | unsignedSmallInteger | No | Hits; default `0` |
| th | unsignedSmallInteger | No | Hits taken; default `0` |
| gv | unsignedSmallInteger | No | Giveaways; default `0` |
| tk | unsignedSmallInteger | No | Takeaways; default `0` |
| tkvgv | smallInteger | No | Takeaway minus giveaway; default `0` |
| fow | unsignedSmallInteger | No | Faceoffs won; default `0` |
| fol | unsignedSmallInteger | No | Faceoffs lost; default `0` |
| fot | unsignedSmallInteger | No | Faceoffs total; default `0` |
| fow_percentage | decimal(5,2) | No | Faceoff win percentage; default `0` |
| sog | unsignedSmallInteger | No | Shots on goal; default `0` |
| ppsog | unsignedSmallInteger | No | Power-play shots on goal; default `0` |
| evsog | unsignedSmallInteger | No | Even-strength shots on goal; default `0` |
| pksog | unsignedSmallInteger | No | Penalty-kill shots on goal; default `0` |
| sm | unsignedSmallInteger | No | Shot misses; default `0` |
| ppsm | unsignedSmallInteger | No | Power-play shot misses; default `0` |
| evsm | unsignedSmallInteger | No | Even-strength shot misses; default `0` |
| pksm | unsignedSmallInteger | No | Penalty-kill shot misses; default `0` |
| sb | unsignedSmallInteger | No | Shots blocked; default `0` |
| ppsb | unsignedSmallInteger | No | Power-play shots blocked; default `0` |
| evsb | unsignedSmallInteger | No | Even-strength shots blocked; default `0` |
| pksb | unsignedSmallInteger | No | Penalty-kill shots blocked; default `0` |
| sat | unsignedSmallInteger | No | Shot attempts; default `0` |
| ppsat | unsignedSmallInteger | No | Power-play shot attempts; default `0` |
| evsat | unsignedSmallInteger | No | Even-strength shot attempts; default `0` |
| pksat | unsignedSmallInteger | No | Penalty-kill shot attempts; default `0` |
| hdsat | unsignedSmallInteger | No | High-danger shot attempts aggregated from `nhl_game_summaries.hdsat`; default `0` |
| evhdsat | unsignedSmallInteger | No | Even-strength high-danger shot attempts aggregated from `nhl_game_summaries.evhdsat`; default `0` |
| pphdsat | unsignedSmallInteger | No | Power-play high-danger shot attempts aggregated from `nhl_game_summaries.pphdsat`; default `0` |
| pkhdsat | unsignedSmallInteger | No | Penalty-kill high-danger shot attempts aggregated from `nhl_game_summaries.pkhdsat`; default `0` |
| sa | unsignedSmallInteger | No | Shots against; default `0` |
| evsa | unsignedSmallInteger | No | Even-strength shots against; default `0` |
| ppsa | unsignedSmallInteger | No | Power-play shots against; default `0` |
| pksa | unsignedSmallInteger | No | Penalty-kill shots against; default `0` |
| sv | unsignedSmallInteger | No | Saves; default `0` |
| evsv | unsignedSmallInteger | No | Even-strength saves; default `0` |
| ppsv | unsignedSmallInteger | No | Power-play saves; default `0` |
| pksv | unsignedSmallInteger | No | Penalty-kill saves; default `0` |
| ga | unsignedSmallInteger | No | Goals against; default `0` |
| evga | unsignedSmallInteger | No | Even-strength goals against; default `0` |
| ppga | unsignedSmallInteger | No | Power-play goals against; default `0` |
| pkga | unsignedSmallInteger | No | Penalty-kill goals against; default `0` |
| shosv | unsignedSmallInteger | No | Shootout saves; default `0` |
| so | unsignedSmallInteger | No | Shutouts; default `0` |
| wins | unsignedSmallInteger | No | Total goalie wins; default `0` |
| losses | unsignedSmallInteger | No | Regulation goalie losses; default `0` |
| ot_losses | unsignedSmallInteger | No | Overtime goalie losses; default `0` |
| overtime_wins | unsignedSmallInteger | No | Overtime goalie wins; default `0` |
| shootout_wins | unsignedSmallInteger | No | Shootout goalie wins; default `0` |
| shootout_losses | unsignedSmallInteger | No | Shootout goalie losses; default `0` |
| starts | unsignedSmallInteger | No | Goalie starts; default `0` |
| relief_appearances | unsignedSmallInteger | No | Goalie relief appearances; default `0` |
| quality_starts | unsignedSmallInteger | No | Quality starts; default `0` |
| really_bad_starts | unsignedSmallInteger | No | Really bad starts; default `0` |
| quality_start_percentage | decimal(6,3) | No | Quality-start percentage; default `0` |
| sv_pct | decimal(6,3) | No | Save percentage; default `0` |
| gaa | decimal(6,3) | No | Goals-against average; default `0` |
| ev_sv_pct | decimal(6,3) | No | Even-strength save percentage; default `0` |
| pp_sv_pct | decimal(6,3) | No | Power-play save percentage; default `0` |
| pk_sv_pct | decimal(6,3) | No | Penalty-kill save percentage; default `0` |
| sog_p | decimal(6,3) | No | Shot percentage metric; default `0` |
| ppsog_p | decimal(6,3) | No | Power-play shot percentage metric; default `0` |
| evsog_p | decimal(6,3) | No | Even-strength shot percentage metric; default `0` |
| pksog_p | decimal(6,3) | No | Penalty-kill shot percentage metric; default `0` |
| sat_p | decimal(6,3) | No | Shot-attempt percentage metric; default `0` |
| ppsat_p | decimal(6,3) | No | Power-play shot-attempt percentage metric; default `0` |
| evsat_p | decimal(6,3) | No | Even-strength shot-attempt percentage metric; default `0` |
| pksat_p | decimal(6,3) | No | Penalty-kill shot-attempt percentage metric; default `0` |
| g_pg | decimal(6,3) | No | Goals per game; default `0` |
| a_pg | decimal(6,3) | No | Assists per game; default `0` |
| pts_pg | decimal(6,3) | No | Points per game; default `0` |
| b_pg | decimal(6,3) | No | Blocks per game; default `0` |
| h_pg | decimal(6,3) | No | Hits per game; default `0` |
| th_pg | decimal(6,3) | No | Hits taken per game; default `0` |
| g_p60 | decimal(6,3) | No | Goals per 60; default `0` |
| a_p60 | decimal(6,3) | No | Assists per 60; default `0` |
| pts_p60 | decimal(6,3) | No | Points per 60; default `0` |
| sog_p60 | decimal(6,3) | No | Shots on goal per 60; default `0` |
| sat_p60 | decimal(6,3) | No | Shot attempts per 60; default `0` |
| hdsat_p60 | decimal(6,3) | No | High-danger shot attempts per 60; default `0` |
| evhdsat_p60 | decimal(6,3) | No | Even-strength high-danger shot attempts per 60; default `0` |
| pphdsat_p60 | decimal(6,3) | No | Power-play high-danger shot attempts per 60; default `0` |
| pkhdsat_p60 | decimal(6,3) | No | Penalty-kill high-danger shot attempts per 60; default `0` |
| hits_p60 | decimal(6,3) | No | Hits per 60; default `0` |
| blocks_p60 | decimal(6,3) | No | Blocks per 60; default `0` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(season_id, nhl_player_id, game_type)`
- Index: `(season_id, nhl_player_id)`
- Index: `(nhl_player_id, season_id)`
- Index: `(season_id, game_type)`
- Implicit (FK index): `nhl_player_id`

---

## nhl_shifts

**Organization-owned:** No
**Purpose:** Raw per-player NHL shift records imported for each game.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | unsignedBigInteger | No | FK -> nhl_games.nhl_game_id (CASCADE) |
| nhl_player_id | unsignedBigInteger | Yes | NHL player ID |
| shift_number | integer | No | Shift number |
| period | integer | No | Period |
| start_time | string | No | Raw start time |
| end_time | string | No | Raw end time |
| duration | string | Yes | Raw duration string |
| shift_start_seconds | integer | No | Start time in game seconds |
| shift_end_seconds | integer | No | End time in game seconds |
| shift_duration_seconds | integer | Yes | Shift duration in seconds |
| pos_type | string | Yes | Position type |
| position | string | Yes | Position |
| team_abbrev | string | No | Team abbreviation |
| team_name | string | No | Team name |
| first_name | string | No | Player first name |
| last_name | string | No | Player last name |
| detail_code | string | Yes | Source detail code |
| event_description | string | Yes | Event description |
| event_details | string | Yes | Event details |
| event_number | string | Yes | Event number |
| type_code | integer | Yes | Source type code |
| hex_value | string | Yes | Source hex value |
| unit_id | bigint | Yes | FK -> nhl_units.id (SET NULL) |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `nhl_game_id`
- Index: `nhl_player_id`
- Index: `unit_id`
- Implicit (FK index): `unit_id`

### Notes

- The down migration currently calls `Schema::dropIfExists('shifts')`; migrations remain the source of truth, but the created table is `nhl_shifts`.

---

## nhl_teams

**Organization-owned:** No
**Purpose:** NHL-owned team reference data used to normalize provider team strings to NHL abbreviations.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_id | unsignedInteger | No | Unique NHL team id |
| abbrev | string(10) | No | Unique NHL team abbreviation |
| full_name | string | Yes | NHL full team name |
| common_name | string | Yes | NHL common/team name |
| place_name | string | Yes | NHL place/city name |
| raw_payload | json | Yes | Raw NHL team reference payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `nhl_id`
- Unique: `abbrev`
- Index: `full_name`
- Index: `common_name`
- Index: `place_name`

---

## nhl_player_transactions

**Organization-owned:** No
**Purpose:** Real hockey player movement history sourced from NHL-domain providers.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | Yes | FK -> players.id (SET NULL) |
| player_external_identity_id | bigint | Yes | FK -> player_external_identities.id (SET NULL) |
| source | string(40) | No | Provider source key |
| source_key | string | No | Unique deterministic source key |
| source_transaction_id | string | Yes | Provider transaction id when available |
| transaction_date | date | Yes | Transaction date when available |
| transaction_type | string(80) | Yes | Provider transaction type |
| description | text | Yes | Transaction description |
| from_team | string | Yes | Origin team when cleanly available |
| to_team | string | Yes | Destination team when cleanly available |
| raw_payload | json | Yes | Raw provider transaction payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `source_key`
- Index: `player_id`
- Index: `player_external_identity_id`
- Index: `(source, transaction_date)`
- Index: `(source, transaction_type)`
- Implicit (FK index): `player_id`
- Implicit (FK index): `player_external_identity_id`

---

## nhl_unit_game_summaries

**Organization-owned:** No
**Purpose:** Per-game summary metrics for NHL player units/lines.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | FK -> nhl_games.nhl_game_id (CASCADE) |
| unit_id | bigint | No | FK -> nhl_units.id (CASCADE) |
| team_id | unsignedBigInteger | Yes | NHL team ID |
| team_abbrev | string | Yes | Team abbreviation |
| toi | unsignedInteger | No | Time on ice; default `0` |
| shifts | unsignedSmallInteger | No | Shift count; default `0` |
| ozs | unsignedSmallInteger | No | Offensive-zone starts; default `0` |
| nzs | unsignedSmallInteger | No | Neutral-zone starts; default `0` |
| dzs | unsignedSmallInteger | No | Defensive-zone starts; default `0` |
| gf | unsignedSmallInteger | No | Goals for; default `0` |
| ga | unsignedSmallInteger | No | Goals against; default `0` |
| ev_gf | unsignedSmallInteger | No | Even-strength goals for; default `0` |
| pp_gf | unsignedSmallInteger | No | Power-play goals for; default `0` |
| pk_gf | unsignedSmallInteger | No | Penalty-kill goals for; default `0` |
| ev_ga | unsignedSmallInteger | No | Even-strength goals against; default `0` |
| pp_ga | unsignedSmallInteger | No | Power-play goals against; default `0` |
| pk_ga | unsignedSmallInteger | No | Penalty-kill goals against; default `0` |
| sf | unsignedSmallInteger | No | Shots for; default `0` |
| sa | unsignedSmallInteger | No | Shots against; default `0` |
| ev_sf | unsignedSmallInteger | No | Even-strength shots for; default `0` |
| pp_sf | unsignedSmallInteger | No | Power-play shots for; default `0` |
| pk_sf | unsignedSmallInteger | No | Penalty-kill shots for; default `0` |
| ev_sa | unsignedSmallInteger | No | Even-strength shots against; default `0` |
| pp_sa | unsignedSmallInteger | No | Power-play shots against; default `0` |
| pk_sa | unsignedSmallInteger | No | Penalty-kill shots against; default `0` |
| satf | unsignedSmallInteger | No | Shot attempts for; default `0` |
| sata | unsignedSmallInteger | No | Shot attempts against; default `0` |
| ff | unsignedSmallInteger | No | Fenwick for; default `0` |
| fa | unsignedSmallInteger | No | Fenwick against; default `0` |
| bf | unsignedSmallInteger | No | Blocks for; default `0` |
| ba | unsignedSmallInteger | No | Blocks against; default `0` |
| hf | unsignedSmallInteger | No | Hits for; default `0` |
| ha | unsignedSmallInteger | No | Hits against; default `0` |
| fow | unsignedSmallInteger | No | Faceoffs won; default `0` |
| fol | unsignedSmallInteger | No | Faceoffs lost; default `0` |
| fot | unsignedSmallInteger | No | Faceoffs total; default `0` |
| f | unsignedSmallInteger | No | Faceoffs/events; default `0` |
| pim_f | unsignedSmallInteger | No | Penalty minutes for; default `0` |
| pim_a | unsignedSmallInteger | No | Penalty minutes against; default `0` |
| penalties_f | unsignedSmallInteger | No | Penalties for; default `0` |
| penalties_a | unsignedSmallInteger | No | Penalties against; default `0` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, unit_id)`
- Index: `nhl_game_id`

---

## nhl_unit_game_strength_summaries

**Organization-owned:** No
**Purpose:** Strength-specific per-game on-ice totals for NHL units.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | FK -> nhl_games.nhl_game_id |
| unit_id | bigint | No | FK -> nhl_units.id |
| team_id | unsignedBigInteger | Yes | NHL team ID |
| team_abbrev | string(10) | Yes | Team abbreviation |
| strength | enum | No | `EV`, `PP`, `PK` |
| toi | unsignedInteger | No | Time on ice |
| shifts | unsignedSmallInteger | No | Shift count |
| ozs | unsignedSmallInteger | No | Offensive-zone starts |
| nzs | unsignedSmallInteger | No | Neutral-zone starts |
| dzs | unsignedSmallInteger | No | Defensive-zone starts |
| gf | unsignedSmallInteger | No | Goals for |
| ga | unsignedSmallInteger | No | Goals against |
| sf | unsignedSmallInteger | No | Shots for |
| sa | unsignedSmallInteger | No | Shots against |
| satf | unsignedSmallInteger | No | Shot attempts for |
| sata | unsignedSmallInteger | No | Shot attempts against |
| ff | unsignedSmallInteger | No | Fenwick for |
| fa | unsignedSmallInteger | No | Fenwick against |
| bf | unsignedSmallInteger | No | Blocks for |
| ba | unsignedSmallInteger | No | Blocks against |
| hf | unsignedSmallInteger | No | Hits for |
| ha | unsignedSmallInteger | No | Hits against |
| fow | unsignedSmallInteger | No | Faceoffs won |
| fol | unsignedSmallInteger | No | Faceoffs lost |
| fot | unsignedSmallInteger | No | Faceoffs total |
| pim_f | unsignedSmallInteger | No | Penalty minutes for |
| pim_a | unsignedSmallInteger | No | Penalty minutes against |
| penalties_f | unsignedSmallInteger | No | Penalties for |
| penalties_a | unsignedSmallInteger | No | Penalties against |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, unit_id, strength)`
- Index: `(nhl_game_id, strength)`
- Index: `(unit_id, strength)`

---

## nhl_player_game_strength_summaries

**Organization-owned:** No
**Purpose:** Strength-specific per-game on-ice totals for NHL players.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | FK -> nhl_games.nhl_game_id |
| player_id | bigint | No | FK -> players.id |
| nhl_player_id | bigint | No | NHL provider player ID |
| team_id | unsignedBigInteger | Yes | NHL team ID |
| team_abbrev | string(10) | Yes | Team abbreviation |
| strength | enum | No | `EV`, `PP`, `PK` |
| toi | unsignedInteger | No | Time on ice |
| shifts | unsignedSmallInteger | No | Shift count |
| gf | unsignedSmallInteger | No | Goals for |
| ga | unsignedSmallInteger | No | Goals against |
| sf | unsignedSmallInteger | No | Shots for |
| sa | unsignedSmallInteger | No | Shots against |
| satf | unsignedSmallInteger | No | Shot attempts for |
| sata | unsignedSmallInteger | No | Shot attempts against |
| ff | unsignedSmallInteger | No | Fenwick for |
| fa | unsignedSmallInteger | No | Fenwick against |
| bf | unsignedSmallInteger | No | Blocks for |
| ba | unsignedSmallInteger | No | Blocks against |
| hf | unsignedSmallInteger | No | Hits for |
| ha | unsignedSmallInteger | No | Hits against |
| fow | unsignedSmallInteger | No | Faceoffs won |
| fol | unsignedSmallInteger | No | Faceoffs lost |
| fot | unsignedSmallInteger | No | Faceoffs total |
| pim_f | unsignedSmallInteger | No | Penalty minutes for |
| pim_a | unsignedSmallInteger | No | Penalty minutes against |
| penalties_f | unsignedSmallInteger | No | Penalties for |
| penalties_a | unsignedSmallInteger | No | Penalties against |
| individual_g | unsignedSmallInteger | No | Goals credited on distinct linked on-ice team-goal events at this strength |
| individual_a | unsignedSmallInteger | No | Assists credited on the same linked on-ice goal population; official scoring is stored separately |
| individual_pts | unsignedSmallInteger | No | On-ice goal participation, at most one point per distinct player/goal/strength |
| ipp | decimal(7,4) | No | Stored participation ratio (0–1); legacy zero-denominator value is 0, while derived API IPP is unavailable without goals |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(nhl_game_id, player_id, strength)`
- Index: `(nhl_player_id, strength)`
- Index: `(nhl_game_id, strength)`
- Index: `team_id`
- Index: `team_abbrev`
- Implicit (FK index): `player_id`

---

## nhl_unit_players

**Organization-owned:** No
**Purpose:** Join table between NHL units and players.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| unit_id | bigint | No | FK -> nhl_units.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(unit_id, player_id)`
- Implicit (FK index): `unit_id`
- Implicit (FK index): `player_id`

---

## nhl_unit_shift_players

**Organization-owned:** No
**Purpose:** Contextual player-position rows for a specific NHL unit shift.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| unit_shift_id | bigint | No | FK -> nhl_unit_shifts.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| position_code | string | Yes | Contextual unit-shift position code from imported/enriched source; see `docs/ENUMS.md` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(unit_shift_id, player_id)`
- Index: `position_code`
- Implicit (FK index): `unit_shift_id`
- Implicit (FK index): `player_id`

---

## nhl_unit_shifts

**Organization-owned:** No
**Purpose:** Aggregated shift windows for NHL units/lines during games.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| team_id | unsignedBigInteger | Yes | NHL team ID |
| team_abbrev | string | Yes | Team abbreviation |
| unit_id | bigint | No | FK -> nhl_units.id (CASCADE) |
| nhl_game_id | unsignedBigInteger | No | FK -> nhl_games.nhl_game_id (CASCADE) |
| period | integer | No | Period |
| start_time | string | No | Raw start time |
| end_time | string | Yes | Raw end time |
| start_game_seconds | integer | No | Start time in game seconds |
| end_game_seconds | integer | No | End time in game seconds |
| seconds | integer | No | Duration seconds; default `0` |
| starting_zone | enum | Yes | `O`, `N`, `D` |
| ending_zone | enum | Yes | `O`, `N`, `D` |
| is_faceoff | boolean | Yes | Faceoff flag |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(unit_id, nhl_game_id, start_game_seconds)`
- Index: `team_id`
- Index: `team_abbrev`
- Index: `unit_id`
- Index: `nhl_game_id`
- Implicit (FK index): `unit_id`

---

## nhl_units

**Organization-owned:** No
**Purpose:** NHL player groupings/units, such as forward lines, defensive pairs, goalies, power play, and penalty kill units.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| team_abbrev | string(10) | Yes | Team abbreviation |
| unit_type | enum | No | `F`, `D`, `G`, `PP`, `PK` |
| composition_hash | string(64) | Yes | Deterministic hash of unit type and sorted player composition |
| composition_player_ids | json | Yes | Sorted NHL player ids used for the composition hash |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(team_abbrev, unit_type, composition_hash)` for new resolved units
- Index: `team_abbrev`
- Index: `unit_type`

---

## organization_leagues

**Organization-owned:** Yes
**Purpose:** Links internal leagues to organizations and optional Discord servers.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| league_id | bigint | No | FK -> leagues.id (CASCADE) |
| discord_server_id | bigint | Yes | FK -> discord_servers.id (SET NULL) |
| linked_at | timestamp | Yes | Link timestamp |
| meta | json | Yes | Link metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `league_id` (`uq_league_single_org`)
- Index: `(organization_id, league_id)` (`idx_org_league_lookup`)
- Implicit (FK index): `organization_id`
- Implicit (FK index): `league_id`
- Implicit (FK index): `discord_server_id`

---

## organization_user

**Organization-owned:** Yes
**Purpose:** Organization membership pivot for users.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| settings | json | Yes | Per-membership settings |
| deleted_at | timestamp | Yes | Soft delete timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(organization_id, user_id)`
- Index: `(user_id, organization_id)`
- Implicit (FK index): `organization_id`
- Implicit (FK index): `user_id`

---

## organizations

**Organization-owned:** No
**Purpose:** Fantasy communities/organizations that own community settings, leagues, Discord servers, and provider accounts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | Organization name |
| short_name | string | Yes | Short display name |
| slug | string | No | Unique URL-safe slug |
| owner_user_id | bigint | Yes | FK -> users.id (SET NULL), unique |
| settings | json | Yes | Organization feature/settings payload |
| deleted_at | timestamp | Yes | Soft delete timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `slug`
- Unique: `owner_user_id`
- Index: `name`
- Implicit (FK index): `owner_user_id`

---

## password_reset_tokens

**Organization-owned:** No
**Purpose:** Laravel password reset tokens.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| email | string | No | Primary key |
| token | string | No | Reset token |
| created_at | timestamp | Yes | Token creation timestamp |

### Keys & Indexes

- PK: `email`

---

## personal_access_tokens

**Organization-owned:** No
**Purpose:** Laravel Sanctum API tokens.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| tokenable_type | string | No | Polymorphic owner type from `morphs('tokenable')` |
| tokenable_id | bigint | No | Polymorphic owner ID from `morphs('tokenable')` |
| name | string | No | Token name |
| token | string(64) | No | Unique token hash |
| abilities | text | Yes | Serialized abilities |
| last_used_at | timestamp | Yes | Last use timestamp |
| expires_at | timestamp | Yes | Expiration timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `token`
- Index: `(tokenable_type, tokenable_id)`

---

## perspectives

**Organization-owned:** Optional
**Purpose:** User/organization-defined stat table perspectives, filters, columns, and sorting settings.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | Perspective name |
| slug | string | No | Unique slug |
| author_id | bigint | Yes | FK -> users.id (SET NULL) |
| organization_id | bigint | Yes | FK -> organizations.id (SET NULL) |
| visibility | enum | No | `private`, `public_authenticated`, `public_guest`; defaults to `private` |
| sport | enum | No | `hockey`, `football`, `basketball`; defaults to `hockey` |
| is_slicable | boolean | No | Defaults to `true`; controls stat slice UI |
| settings | json | Yes | Perspective configuration |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `slug`
- Implicit (FK index): `author_id`
- Implicit (FK index): `organization_id`

---

## platform_leagues

**Organization-owned:** No; linked to organizations through league records
**Purpose:** External fantasy platform leagues, currently Fantrax/Yahoo/ESPN shaped.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform | enum | No | `fantrax`, `yahoo`, `espn` |
| platform_league_id | string | No | External league ID |
| name | string | No | League name |
| sport | string | Yes | Sport key |
| logo_url | string | Yes | Provider league logo URL when exposed |
| settings | json | Yes | Shared platform league settings managed by commissioner or league admin authority, including `custom_cap`, legacy `salary_cap`, `cap_limits_by_season`, `cap_adjustments_by_team`, active buyout/retention limits, and league-scoped Fantrax contract code definitions for custom salary leagues |
| scoring_settings | json | Yes | Provider scoring metadata, including normalized scoring type, category rows/manual mappings fallback, and raw provider scoring payload |
| synced_at | timestamp | Yes | Last sync timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform, platform_league_id)` (`uq_platform_league`)
- Index: `platform`

---

## platform_league_roster_slots

**Organization-owned:** No; platform-league owned
**Purpose:** Provider-neutral roster slot settings for external fantasy platform leagues.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| slot | string | No | Provider roster slot label |
| slot_type | string | Yes | Normalized slot display group |
| position_type | string | Yes | Normalized hockey position type |
| count | unsignedSmallInteger | No | Number of configured slots |
| sort_order | unsignedSmallInteger | No | Provider roster display order |
| raw_payload | json | Yes | Raw provider roster slot payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, slot)` (`uq_platform_league_roster_slot`)
- Index: `(platform_league_id, sort_order)` (`idx_platform_league_roster_order`)
- Implicit (FK index): `platform_league_id`

---

## platform_league_scoring_categories

**Organization-owned:** No; platform-league owned
**Purpose:** First-class provider scoring category rows for external fantasy platform leagues, including dictionary alignment, manual mapping, supportability, and raw provider audit context.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| platform | string(32) | No | Fantasy platform, e.g. `fantrax` or `yahoo` |
| provider_identity_key | string | No | Stable normalized provider category identity within the league |
| provider_category_id | string | Yes | Provider category id when available |
| provider_group | string | Yes | Provider category group |
| provider_code | string | Yes | Provider category code |
| provider_short_label | string | Yes | Provider short label |
| provider_label | string | Yes | Provider display label |
| normalized_group | string | Yes | Normalized group used for comparison |
| normalized_short_label | string | Yes | Normalized short label |
| normalized_label | string | Yes | Normalized display label |
| value | decimal(10,4) | Yes | Scoring value or points modifier |
| position_values | json | Yes | Per-position scoring values when provider exposes them |
| dictionary_mapping_id | bigint | Yes | FK -> fantasy_scoring_category_mappings.id (SET NULL) |
| auto_mapping_key | string | Yes | Auto-selected `stat:` or `dictionary:` mapping key |
| manual_mapping_key | string | Yes | User/admin-selected mapping key |
| selected_mapping_key | string | Yes | Selected manual mapping key for UI compatibility |
| stat_key | string | Yes | Resolved DynastyIQ stat key when direct |
| auto_stat_key | string | Yes | Auto-resolved stat key before manual override |
| mapping_source | string(32) | Yes | `auto`, `dictionary`, or `manual` |
| alignment_status | string(32) | Yes | Dictionary support status |
| formula | text | Yes | Formula or direct stat expression |
| required_schema_columns | json | Yes | DynastyIQ schema/stat columns needed for the mapping |
| is_supported | boolean | No | Whether the category can be supported by current DynastyIQ data |
| support_message | text | Yes | User-facing support warning |
| raw_payload | json | Yes | Raw provider category payload |
| sort_order | unsignedInteger | No | Provider/UI display order |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, provider_identity_key)` (`uq_platform_league_scoring_category_identity`)
- Index: `(platform, normalized_group)` (`ix_platform_league_scoring_category_group`)
- Index: `(platform_league_id, sort_order)` (`ix_platform_league_scoring_category_order`)
- Index: `dictionary_mapping_id` (`ix_platform_league_scoring_category_dictionary`)
- Implicit (FK index): `platform_league_id`

---

## platform_league_player_stats

**Organization-owned:** No; platform-league owned
**Purpose:** Provider-earned fantasy player stat totals for external fantasy leagues, preserving league-specific scoring and lineup decisions separately from DynastyIQ NHL source-of-truth stats.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| platform_team_id | bigint | Yes | FK -> platform_teams.id (SET NULL); fantasy team credited by provider when available |
| player_id | bigint | Yes | FK -> players.id (SET NULL); canonical player match when known |
| platform | string(32) | No | Fantasy platform, e.g. `fantrax` |
| provider_identity_key | string | No | Stable provider stat row identity within the league for deterministic upserts |
| platform_player_id | string | Yes | External provider player ID |
| season | string(16) | No | Provider fantasy season key |
| scoring_period | string(64) | Yes | Provider scoring period/week when scoped below season |
| scope | string(32) | No | Provider stat scope, e.g. `season`, `period`, or `active_lineup` |
| stats | json | No | Provider category/stat totals keyed by provider category or normalized mapping key |
| raw_payload | json | Yes | Raw provider stat row payload for audit/debug context |
| synced_at | timestamp | Yes | Last provider sync timestamp for this row |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, provider_identity_key)` (`uq_platform_league_player_stat_identity`)
- Index: `(platform_league_id, season, scope)` (`ix_platform_league_player_stat_scope`)
- Index: `(platform_team_id, season)` (`ix_platform_league_player_stat_team`)
- Index: `(player_id, season)` (`ix_platform_league_player_stat_player`)
- Index: `(platform, platform_player_id)` (`ix_platform_league_player_stat_provider`)
- Implicit (FK index): `platform_league_id`

---

## platform_league_user_settings

**Organization-owned:** No; user-owned fallback settings for platform leagues
**Purpose:** Per-user league settings used when a platform league has no connected commissioner or league admin authority.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| settings | json | Yes | Manager-local league settings fallback |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, user_id)` (`uq_platform_league_user_settings`)
- Implicit (FK index): `platform_league_id`
- Implicit (FK index): `user_id`

---

## platform_transaction_entries

**Organization-owned:** No; platform-transaction owned
**Purpose:** Normalized asset movements within external fantasy platform transactions, preserving direction, player/pick identity, and raw provider row evidence.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_transaction_id | bigint | No | FK -> platform_transactions.id (CASCADE) |
| entry_index | unsignedInteger | No | Stable row order inside the provider transaction group |
| asset_type | string(40) | No | Normalized asset type; see Platform Transaction Entry Asset Type |
| action | string(40) | No | Normalized movement action; see Platform Transaction Entry Action |
| from_platform_team_id | bigint | Yes | FK -> platform_teams.id (SET NULL); team the asset moved from |
| to_platform_team_id | bigint | Yes | FK -> platform_teams.id (SET NULL); team the asset moved to |
| platform_team_id | bigint | Yes | FK -> platform_teams.id (SET NULL); provider-perspective team for claim/drop or lineup entries |
| player_id | bigint | Yes | FK -> players.id (SET NULL); canonical player match when known |
| platform_player_identity_id | bigint | Yes | FK -> platform_player_ids.id (SET NULL); matched provider player identity row when known |
| provider_player_id | string | Yes | Raw provider player id, such as Fantrax scorer id |
| raw_name | string | Yes | Provider display name when unresolved or non-player |
| from_slot | string | Yes | Source lineup/roster slot when applicable |
| to_slot | string | Yes | Destination lineup/roster slot when applicable |
| draft_year | unsignedSmallInteger | Yes | Draft pick year when parsed |
| draft_round | unsignedTinyInteger | Yes | Draft pick round when parsed |
| draft_pick | unsignedSmallInteger | Yes | Draft pick number when parsed |
| draft_original_team_name | string | Yes | Provider display name for original pick owner when present |
| draft_original_team_provider_id | string | Yes | Provider team id for original pick owner when known |
| raw_payload | json | Yes | Raw provider transaction row payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_transaction_id, entry_index)` (`uq_platform_transaction_entry_order`)
- Index: `from_platform_team_id` (`ix_platform_transaction_entry_from_team`)
- Index: `to_platform_team_id` (`ix_platform_transaction_entry_to_team`)
- Index: `platform_team_id` (`ix_platform_transaction_entry_team`)
- Index: `player_id` (`ix_platform_transaction_entry_player`)
- Index: `platform_player_identity_id` (`ix_platform_transaction_entry_platform_player`)
- Index: `(asset_type, action)` (`ix_platform_transaction_entry_asset_action`)
- Implicit (FK index): `platform_transaction_id`

---

## platform_transactions

**Organization-owned:** No; platform-league owned
**Purpose:** External fantasy platform transaction events grouped by provider identity, preserving raw provider evidence separately from current roster state.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| platform | string(32) | No | Fantasy platform, e.g. `fantrax` |
| provider_transaction_id | string | Yes | Provider transaction id when available, such as Fantrax `txSetId` |
| source_key | string | No | Deterministic provider-scope idempotency key |
| source_view | string(40) | No | Provider source view; see Platform Transaction Source View |
| transaction_type | string(80) | No | Normalized transaction type; see Platform Transaction Type |
| occurred_at | timestamp | Yes | Provider processed timestamp when parsed |
| period | string(64) | Yes | Provider fantasy period/week when available |
| executed | boolean | Yes | Provider execution state when available |
| deleted | boolean | No | Provider deleted flag; default `false` |
| status | string(80) | Yes | Provider status/result code or label |
| summary | text | Yes | Human-readable normalized transaction summary |
| raw_payload | json | Yes | Raw provider transaction group payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, source_key)` (`uq_platform_transaction_source`)
- Index: `(platform_league_id, source_view, occurred_at)` (`ix_platform_transaction_view_time`)
- Index: `(platform_league_id, transaction_type, occurred_at)` (`ix_platform_transaction_type_time`)
- Index: `provider_transaction_id` (`ix_platform_transaction_provider_id`)
- Implicit (FK index): `platform_league_id`

---

## platform_player_ids

**Organization-owned:** No
**Purpose:** Maps canonical players to external platform player IDs.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| platform | enum | No | `fantrax`, `yahoo`, `espn` |
| platform_player_id | string | No | External player ID |
| extras | json | Yes | Platform metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform, platform_player_id)` (`uq_platform_player_external`)
- Unique: `(platform, player_id)` (`uq_platform_player_link`)
- Index: `platform`
- Implicit (FK index): `player_id`

---

## platform_roster_memberships

**Organization-owned:** No; platform-team owned
**Purpose:** Historical/current player roster memberships for external fantasy teams.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_team_id | bigint | No | FK -> platform_teams.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| platform | enum | No | `fantrax`, `yahoo`, `espn` |
| platform_player_id | string | Yes | External player ID |
| slot | string | Yes | Roster slot |
| status | enum | Yes | `active`, `bench`, `ir`, `na`, `taxi` |
| eligibility | json | Yes | Position/slot eligibility |
| metadata | json | Yes | Provider roster metadata such as Fantrax custom salary and contract labels |
| starts_at | timestamp | No | Roster period start |
| ends_at | timestamp | Yes | Roster period end; null means current |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_team_id, player_id, starts_at)` (`uq_roster_period_start`)
- Index: `platform`
- Index: `platform_player_id`
- Index: `(platform_team_id, ends_at)` (`idx_team_current`)
- Index: `(player_id, ends_at)` (`idx_player_current`)
- Index: `(platform, platform_player_id)` (`idx_platform_external`)
- Implicit (FK index): `platform_team_id`
- Implicit (FK index): `player_id`

---

## platform_teams

**Organization-owned:** No; platform-league owned
**Purpose:** External fantasy platform teams in platform leagues.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| platform_league_id | bigint | No | FK -> platform_leagues.id (CASCADE) |
| platform_team_id | string | No | External team ID |
| name | string | No | Team name |
| short_name | string | Yes | Short team name |
| logo_url | string | Yes | Provider team logo URL when exposed |
| extras | json | Yes | Platform metadata |
| synced_at | timestamp | Yes | Last sync timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(platform_league_id, platform_team_id)` (`uq_league_platform_team`)
- Index: `platform_league_id` (`idx_team_league`)

---

## player_imports

**Organization-owned:** No
**Purpose:** Minimal timestamped marker table for player imports.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`

---

## player_external_identities

**Organization-owned:** No
**Purpose:** Provider-sourced player identity records used to match external APIs to canonical DynastyIQ players.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | Yes | FK -> players.id (SET NULL) |
| provider | string | No | External provider key |
| provider_player_id | string | No | Durable provider player ID |
| provider_slug | string | Yes | Provider slug or URL-safe identifier |
| display_name | string | Yes | Provider display name |
| normalized_name | string | Yes | Normalized matching name |
| first_name | string | Yes | Provider first name |
| last_name | string | Yes | Provider last name |
| birthdate | date | Yes | Provider date of birth |
| position | string | Yes | Provider position |
| team | string | Yes | Provider team abbreviation or label |
| raw_payload | json | Yes | Raw provider payload used for audit/rematching |
| match_status | string | No | Defaults to `unmatched` |
| match_confidence | unsignedTinyInteger | Yes | Resolver confidence from 0 to 100 |
| unmatched_reason | string | Yes | Reason an identity is not matched |
| first_seen_at | timestamp | Yes | First observed timestamp |
| last_seen_at | timestamp | Yes | Most recent observed timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(provider, provider_player_id)`
- Index: `player_id`
- Index: `normalized_name`
- Index: `(provider, match_status)`
- Implicit (FK index): `player_id`

---

## provider_accounts

**Organization-owned:** Yes
**Purpose:** External provider account connections for organizations, including Patreon OAuth/sync state.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| organization_id | bigint | No | FK -> organizations.id (CASCADE) |
| provider | string | No | Provider key |
| external_id | string | Yes | Provider account/campaign ID |
| display_name | string | Yes | Provider display name |
| status | string | No | Defaults to `disconnected` |
| access_token | text | Yes | OAuth access token |
| refresh_token | text | Yes | OAuth refresh token |
| token_expires_at | timestamp | Yes | Token expiry |
| scopes | json | Yes | Granted scopes |
| webhook_secret | string | Yes | Provider webhook secret |
| connected_at | timestamp | Yes | Connection timestamp |
| last_synced_at | timestamp | Yes | Last sync timestamp |
| last_webhook_at | timestamp | Yes | Last webhook timestamp |
| last_sync_error | text | Yes | Last sync error text |
| meta | json | Yes | Provider metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(organization_id, provider)`
- Implicit (FK index): `organization_id`

---

## player_rankings

**Organization-owned:** Optional through ranking profile
**Purpose:** Player ranking entries within ranking profiles.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| ranking_profile_id | bigint | No | FK -> ranking_profiles.id (CASCADE) |
| player_id | bigint | No | FK -> players.id (CASCADE) |
| score | string | No | Ranking score; indexed |
| description | text | Yes | Ranking note/description |
| visibility | enum | No | `private`, `public_authenticated`, `public_guest`; defaults to `private` |
| sport | enum | No | `hockey`, `football`, `basketball`; defaults to `hockey` |
| settings | json | Yes | Ranking settings |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(ranking_profile_id, player_id)`
- Index: `score`
- Implicit (FK index): `ranking_profile_id`
- Implicit (FK index): `player_id`

---

## players

**Organization-owned:** No
**Purpose:** Canonical hockey player registry used by NHL, Fantrax, contract, ranking, and stats features.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_id | unsignedBigInteger | Yes | Unique NHL player ID |
| nhl_team_id | unsignedBigInteger | Yes | NHL team ID |
| full_name | string | Yes | Full name |
| first_name | string | No | First name |
| last_name | string | No | Last name |
| dob | date | Yes | Date of birth |
| country_code | string | Yes | Country code |
| is_prospect | boolean | No | Defaults to `false` |
| is_goalie | boolean | No | Defaults to `false` |
| position | string | Yes | Position, e.g. `C`, `RW`, `G` |
| pos_type | string | Yes | Position type, e.g. `F`, `D`, `G` |
| team_abbrev | string | Yes | NHL team abbreviation |
| current_league_abbrev | string | Yes | Current league abbreviation |
| draft_year | unsignedSmallInteger | Yes | NHL entry draft year |
| draft_round | unsignedSmallInteger | Yes | NHL entry draft round |
| draft_round_pick | unsignedSmallInteger | Yes | Pick number within NHL entry draft round |
| draft_oa | unsignedSmallInteger | Yes | Overall NHL entry draft pick |
| shoots | enum | Yes | `R`, `L` |
| height | string | Yes | Height string |
| weight | unsignedSmallInteger | Yes | Weight in pounds |
| head_shot_url | text | Yes | Headshot URL |
| hero_image_url | text | Yes | Hero image URL |
| status | string | No | Defaults to `active` |
| meta | json | Yes | External metadata |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `nhl_id`
- Index: `nhl_id`
- Index: `nhl_team_id`
- Index: `draft_year`

---

## play_by_plays

**Organization-owned:** No
**Purpose:** Raw NHL play-by-play events with normalized event actor fields and shot geometry.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | NHL game ID; indexed |
| nhl_player_id | unsignedBigInteger | Yes | Primary NHL player ID; indexed |
| event_owner_team_id | integer | Yes | Event owner team ID; indexed |
| period | integer | Yes | Period; indexed |
| time_in_period | string | Yes | Time in period |
| time_remaining | string | Yes | Time remaining |
| seconds_in_period | integer | Yes | Seconds into period |
| seconds_in_game | integer | Yes | Seconds into game |
| seconds_remaining | integer | Yes | Seconds remaining |
| seconds_since_last_event | integer | Yes | Delta from prior event |
| type_desc_key | string | Yes | NHL event type key |
| desc_key | string | Yes | Description key |
| strength | string | Yes | Strength state |
| nhl_event_id | string | Yes | NHL event ID |
| period_type | string | Yes | Period type |
| situation_code | string | Yes | Situation code |
| type_code | integer | Yes | NHL event type code |
| duration | integer | Yes | Event duration |
| penalty_type_code | string | Yes | Penalty type code |
| sort_order | integer | Yes | Event ordering |
| fo_winning_player_id | integer | Yes | Faceoff winner ID; indexed |
| fo_losing_player_id | integer | Yes | Faceoff loser ID; indexed |
| x_coord | integer | Yes | Rink X coordinate |
| y_coord | integer | Yes | Rink Y coordinate |
| home_team_defending_side | string | Yes | Home defending side |
| shot_distance | decimal(8,2) | Yes | Shot distance |
| shot_angle | decimal(7,3) | Yes | Shot angle |
| zone_code | string | Yes | Zone code |
| code_type | string | Yes | Code type |
| scoring_player_id | integer | Yes | Scorer ID; indexed |
| scoring_player_total | integer | No | Defaults to `0` |
| assist1_player_id | integer | Yes | Primary assist ID; indexed |
| assist1_player_total | integer | No | Defaults to `0` |
| assist2_player_id | integer | Yes | Secondary assist ID; indexed |
| assist2_player_total | integer | No | Defaults to `0` |
| committed_by_player_id | integer | Yes | Penalty committed by; indexed |
| drawn_by_player_id | integer | Yes | Penalty drawn by; indexed |
| shot_type | string | Yes | Shot type |
| shooting_player_id | integer | Yes | Shooter ID; indexed |
| goalie_in_net_player_id | integer | Yes | Goalie ID; indexed |
| blocking_player_id | integer | Yes | Blocking player ID; indexed |
| reason | string | Yes | Event reason |
| secondary_reason | string | Yes | Secondary reason |
| hitting_player_id | integer | Yes | Hitter ID; indexed |
| hittee_player_id | integer | Yes | Hittee ID; indexed |
| highlight_clip_sharing_url | string | Yes | Highlight URL |
| highlight_clip_id | unsignedBigInteger | Yes | Highlight clip ID |
| away_score | integer | Yes | Defaults to `0` |
| home_score | integer | Yes | Defaults to `0` |
| metadata | json | Yes | Raw provider metadata; NHL imports preserve the source `event` and `details` payloads for audit/debug context |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Index: `nhl_game_id`
- Index: `nhl_player_id`
- Index: `event_owner_team_id`
- Index: `period`
- Index: `fo_winning_player_id`
- Index: `fo_losing_player_id`
- Index: `scoring_player_id`
- Index: `assist1_player_id`
- Index: `assist2_player_id`
- Index: `committed_by_player_id`
- Index: `drawn_by_player_id`
- Index: `shooting_player_id`
- Index: `goalie_in_net_player_id`
- Index: `blocking_player_id`
- Index: `hitting_player_id`
- Index: `hittee_player_id`
- Unique partial index: `play_by_plays_nhl_game_event_unique` on `nhl_game_id`, `nhl_event_id` where `nhl_event_id IS NOT NULL`

---

## nhl_play_by_play_dedupe_repairs

**Organization-owned:** No
**Purpose:** Tracks NHL games whose duplicate play-by-play rows were removed by the PBP natural-key repair migration and still need derived data rebuilt.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| nhl_game_id | bigint | No | NHL game id affected by duplicate PBP repair |
| duplicate_rows_deleted | integer | No | Number of duplicate PBP rows deleted for the game |
| rebuild_queued_at | timestamp | Yes | Set when the repair rebuild command queues the game |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `nhl_game_id`

---

## nhl_model_runs

**Organization-owned:** No
**Purpose:** Registry of versioned SAT models with explicit training seasons, optional stored test season, configuration, status, and metrics.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| run_key | string(160) | No | Unique stable model identifier |
| name | string(160) | No | Human-readable model name |
| model_family | string(64) | No | Model family; currently emitted as `sat` |
| workflow_stage | string(32) | No | Workflow stage; currently emitted as `training` |
| model_version | string(80) | No | Modeling version/config label |
| train_start_season_id | string(8) | Yes | Earliest training season helper |
| train_end_season_id | string(8) | Yes | Latest training season helper |
| train_season_ids | json | No | Complete ordered training season list |
| season_weights | json | Yes | Optional per-season training weights |
| target_season_id | string(8) | Yes | Stored test season for later scoring/evaluation |
| status | string(32) | No | Model status; defaults to `draft` |
| run_config | json | Yes | Model configuration metadata, including optional `projection_season_id` independent of the stored test season |
| metrics | json | Yes | Model training/evaluation metrics |
| notes | text | Yes | Operator notes |
| started_at | timestamp | Yes | Execution start timestamp |
| completed_at | timestamp | Yes | Execution completion timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `run_key`
- Index: `(model_family, workflow_stage)` (`ix_nhl_model_runs_family_stage`)
- Index: `(target_season_id, status)` (`ix_nhl_model_runs_target_status`)
- Index: `(train_start_season_id, train_end_season_id)` (`ix_nhl_model_runs_train_window`)

---

## nhl_expected_goals_models

**Organization-owned:** No
**Purpose:** Versioned expected-goals or expected-shots-on-goal model definitions used to score shot-attempt facts.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | Yes | FK -> `nhl_model_runs.id`; set null on delete |
| name | string(80) | No | Model name |
| version | string(80) | No | Model version |
| model_type | string(80) | No | Model family; defaults to `bucket_smoothed` |
| prediction_target | string(32) | No | Prediction target; defaults to `goal` |
| training_season_id | string(8) | Yes | Season used for training |
| minimum_bucket_attempts | unsignedInteger | No | Legacy/explicit backfill minimum; SAT Models Train emits `0` and uses shrinkage confidence instead |
| smoothing_prior_attempts | unsignedInteger | No | Prior attempt weight used for bucket shrinkage |
| training_filters | json | Yes | Training filter metadata |
| feature_config | json | Yes | Feature configuration |
| calibration_config | json | Yes | Calibration configuration |
| metrics | json | Yes | Model metrics |
| status | string(32) | No | Model status; defaults to `draft` |
| trained_at | timestamp | Yes | Training timestamp |
| published_at | timestamp | Yes | Publication timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with null on delete
- Unique: `(name, version, prediction_target)` (`uq_nhl_xg_models_name_version_target`)
- Index: `model_run_id` (`ix_nhl_xg_models_model_run`)
- Index: `(training_season_id, status)` (`ix_nhl_xg_models_training_status`)

---

## nhl_expected_goals_model_buckets

**Organization-owned:** No
**Purpose:** Stores observed and smoothed probability buckets for a versioned expected-goals model.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | Yes | FK -> `nhl_model_runs.id`; set null on delete |
| expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| bucket_key | string(600) | No | Stable bucket identity |
| strength | enum | No | Defaults to combined samples; canonical values in `docs/ENUMS.md`. Added by `2026_11_25_000002_add_strength_to_nhl_expected_goals_model_buckets.php`; existing rows retain combined probabilities. |
| fallback_level | unsignedTinyInteger | No | Bucket fallback depth used by the model |
| bucket_dimensions | json | No | Bucket dimensions |
| attempts | unsignedInteger | No | Training attempts in bucket |
| goals | unsignedInteger | No | Training goals in bucket |
| raw_goal_rate | decimal(9,6) | No | Raw observed target rate |
| smoothed_goal_probability | decimal(9,6) | No | Smoothed target probability |
| confidence_score | decimal(5,4) | Yes | Direct-evidence share after shrinkage |
| confidence_bucket | string(24) | Yes | Confidence bucket: `low`, `medium`, or `high` |
| shrinkage_weight | decimal(5,4) | No | Prior-borrowed share after shrinkage |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with null on delete
- FK: `expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- Unique: `(expected_goals_model_id, bucket_key, strength)` (`uq_nhl_xg_buckets_model_key_strength`)
- Index: `(expected_goals_model_id, fallback_level)` (`ix_nhl_xg_buckets_level`)
- Index: `(expected_goals_model_id, confidence_bucket)` (`ix_nhl_xg_buckets_confidence`)

---

## nhl_sat_model_entity_profile_buckets

**Organization-owned:** No
**Purpose:** Stores model-run scoped entity SAT profile rows after Eval SAT, with optional Eval SOG expected-goal columns and historical goalie GSAx evidence for `goalie_faced` rows.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| sat_expected_goals_model_id | bigint | No | FK -> SAT-to-SOG Eval SAT model |
| sog_expected_goals_model_id | bigint | Yes | FK -> SOG-to-goal Eval SOG model |
| source_season_ids | json | No | Training seasons used by the SAT model |
| game_type | unsignedTinyInteger | No | NHL game type, regular season by default |
| profile_type | string(40) | No | Entity profile type |
| strength | string(8) | No | `all` for every profile; goalie-facing rows also use `ev`, `pp`, and `pk` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater, goalie, team, staff role, or official role |
| team_context | string(20) | Yes | Offense, defense, faced, or game context |
| matched_bucket_key | string(600) | No | Matched Eval SAT probability bucket |
| fallback_level | unsignedTinyInteger | No | Matched bucket fallback level |
| bucket_dimensions | json | No | Matched bucket dimensions |
| source_sat | unsignedInteger | No | Observed SAT in entity/profile bucket |
| source_sog | unsignedInteger | No | Observed SOG in entity/profile bucket |
| source_goals | unsignedInteger | No | Observed goals in entity/profile bucket |
| source_profile_share | decimal(9,6) | No | Bucket SAT share within the entity profile |
| source_toi_seconds | unsignedInteger | Yes | Historical exposure denominator used for profile /60 rates |
| source_xsat_per_60 | decimal(12,4) | Yes | Historical source SAT per 60 exposure minutes |
| source_xsog_per_60 | decimal(12,4) | Yes | Historical expected SOG per 60 exposure minutes |
| source_xg_per_60 | decimal(12,4) | Yes | Historical expected goals per 60 exposure minutes |
| expected_sog | decimal(12,4) | No | Sum of Eval SAT SOG probabilities |
| expected_goals | decimal(12,4) | No | Sum of Eval SOG goal probabilities for observed SOG |
| sog_above_expected | decimal(12,4) | No | Observed SOG minus expected SOG |
| goals_above_expected | decimal(12,4) | No | Observed goals minus expected goals |
| source_gsax | decimal(12,4) | Yes | Expected goals against minus goals allowed for goalie-facing rows |
| source_gsax_per_60 | decimal(12,4) | Yes | Historical GSAx per 60; descriptive exposure-normalized value |
| source_gsax_per_100_xga | decimal(12,4) | Yes | Historical GSAx per 100 expected goals against; primary goalie comparison rate |
| source_save_percentage | decimal(9,4) | Yes | Historical save percentage (0–100) for goalie-facing rows |
| sat_probability | decimal(9,6) | No | Average SAT-to-SOG probability |
| goal_probability | decimal(9,6) | No | Average SOG-to-goal probability when available |
| confidence_score | decimal(9,4) | No | Average matched bucket confidence |
| shrinkage_weight | decimal(9,4) | No | Average matched bucket prior-borrowed share after shrinkage |
| confidence_bucket | string(20) | Yes | Confidence label |
| flags | json | Yes | Reserved profile flags |
| metadata | json | Yes | Build metadata |
| profiled_at | timestamp | Yes | Build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- FK: `sat_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `sog_expected_goals_model_id` references `nhl_expected_goals_models.id` with null on delete
- Unique: `(model_run_id, profile_type, strength, entity_key, matched_bucket_key)` (`uq_nhl_sat_model_entity_profile_strength`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_entity_profiles_type`)
- Index: `(model_run_id, matched_bucket_key)` (`ix_nhl_sat_model_entity_profiles_bucket`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_entity_profiles_entity`)

---

## nhl_sat_model_entity_test_profile_buckets

**Organization-owned:** No
**Purpose:** Stores single-season entity SAT profile snapshot rows for training seasons and the held-out target season using the same grain and bucket matching as aggregate training entity profiles.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| sat_expected_goals_model_id | bigint | No | FK -> SAT-to-SOG Eval SAT model |
| sog_expected_goals_model_id | bigint | Yes | FK -> SOG-to-goal Eval SOG model |
| source_season_ids | json | No | Profiled season as a one-item array |
| test_season_id | string(8) | No | Single profiled season id; includes training-season snapshots and held-out target-season snapshots |
| game_type | unsignedTinyInteger | No | NHL game type, regular season by default |
| profile_type | string(40) | No | Entity profile type |
| strength | string(8) | No | `all` for every profile; goalie-facing rows also use `ev`, `pp`, and `pk` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater, goalie, team, staff role, or official role |
| team_context | string(20) | Yes | Offense, defense, faced, or game context |
| matched_bucket_key | string(600) | No | Matched Eval SAT probability bucket |
| fallback_level | unsignedTinyInteger | No | Matched bucket fallback level |
| bucket_dimensions | json | No | Matched bucket dimensions |
| source_sat | unsignedInteger | No | Actual SAT in the single-season entity/profile bucket |
| source_sog | unsignedInteger | No | Actual SOG in the single-season entity/profile bucket |
| source_goals | unsignedInteger | No | Actual goals in the single-season entity/profile bucket |
| source_profile_share | decimal(9,6) | No | Bucket SAT share within the single-season entity profile |
| source_toi_seconds | unsignedInteger | Yes | Single-season exposure denominator used for /60 actuals |
| source_xsat_per_60 | decimal(12,4) | Yes | Single-season actual SAT per 60 exposure minutes |
| source_xsog_per_60 | decimal(12,4) | Yes | Single-season expected SOG per 60 exposure minutes |
| source_xg_per_60 | decimal(12,4) | Yes | Single-season expected goals per 60 exposure minutes |
| expected_sog | decimal(12,4) | No | Sum of Eval SAT SOG probabilities over single-season SAT |
| expected_goals | decimal(12,4) | No | Sum of Eval SOG goal probabilities over single-season SOG |
| sog_above_expected | decimal(12,4) | No | Single-season observed SOG minus expected SOG |
| goals_above_expected | decimal(12,4) | No | Single-season observed goals minus expected goals |
| source_gsax | decimal(12,4) | Yes | Single-season expected goals against minus goals allowed for goalie-facing rows |
| source_gsax_per_60 | decimal(12,4) | Yes | Single-season descriptive GSAx per 60 |
| source_gsax_per_100_xga | decimal(12,4) | Yes | Single-season GSAx per 100 expected goals against |
| source_save_percentage | decimal(9,4) | Yes | Single-season save percentage (0–100) for goalie-facing rows |
| sat_probability | decimal(9,6) | No | Average SAT-to-SOG probability |
| goal_probability | decimal(9,6) | No | Average SOG-to-goal probability when available |
| confidence_score | decimal(9,4) | No | Average matched bucket confidence |
| shrinkage_weight | decimal(9,4) | No | Average matched bucket prior-borrowed share after shrinkage |
| confidence_bucket | string(20) | Yes | Confidence label |
| flags | json | Yes | Reserved profile flags |
| metadata | json | Yes | Build metadata |
| profiled_at | timestamp | Yes | Build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- FK: `sat_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `sog_expected_goals_model_id` references `nhl_expected_goals_models.id` with null on delete
- Unique: `(model_run_id, test_season_id, profile_type, strength, entity_key, matched_bucket_key)` (`uq_nhl_sat_model_entity_test_profile_strength`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_entity_test_profiles_type`)
- Index: `(model_run_id, matched_bucket_key)` (`ix_nhl_sat_model_entity_test_profiles_bucket`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_entity_test_profiles_entity`)

---

## nhl_sat_model_entity_rate_projection_buckets

**Organization-owned:** No
**Purpose:** Stores model-run scoped entity bucket /60 projections derived from built SAT profiles.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| source_season_ids | json | No | Training seasons used by the SAT model |
| game_type | unsignedTinyInteger | No | NHL game type, regular season by default |
| profile_type | string(40) | No | Entity profile type |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater, goalie, team, staff role, or official role |
| team_context | string(20) | Yes | Offense, defense, faced, or game context |
| matched_bucket_key | string(600) | No | Core profile bucket or explicit Other bucket |
| bucket_dimensions | json | Yes | Bucket dimensions or Other marker |
| is_other_bucket | boolean | No | True when low-volume buckets were rolled together |
| source_sat | unsignedInteger | No | Historical SAT behind the projection row |
| source_sog | unsignedInteger | No | Historical SOG behind the projection row |
| source_goals | unsignedInteger | No | Historical goals behind the projection row |
| source_profile_share | decimal(9,6) | No | Historical SAT share within the entity profile |
| source_xsat_per_60 | decimal(12,4) | Yes | Historical source SAT per 60 exposure minutes |
| source_xsog_per_60 | decimal(12,4) | Yes | Historical expected SOG per 60 exposure minutes |
| source_xg_per_60 | decimal(12,4) | Yes | Historical expected goals per 60 exposure minutes |
| peer_xsat_per_60 | decimal(12,4) | Yes | Peer bucket xSAT/60 baseline |
| peer_profile_share | decimal(9,6) | Yes | Peer bucket profile-share baseline |
| entity_xsat_per_60 | decimal(12,4) | Yes | Entity overall historical xSAT/60 |
| peer_entity_xsat_per_60 | decimal(12,4) | Yes | Peer overall xSAT/60 baseline |
| overall_rate_multiplier | decimal(12,6) | Yes | Entity overall xSAT/60 divided by peer overall xSAT/60 |
| raw_tendency_multiplier | decimal(12,6) | Yes | Entity bucket share divided by peer bucket share |
| shrunk_tendency_multiplier | decimal(12,6) | Yes | Bucket tendency multiplier shrunk toward peer average |
| projected_xsat_per_60 | decimal(12,4) | Yes | Projected SAT rate per 60 |
| projected_xsog_per_60 | decimal(12,4) | Yes | Projected SOG rate per 60 |
| projected_xg_per_60 | decimal(12,4) | Yes | Projected goal rate per 60 |
| sat_probability | decimal(9,6) | No | SAT-to-SOG probability applied to projected xSAT/60 |
| goal_probability | decimal(9,6) | No | SOG-to-goal probability applied to projected xSOG/60 |
| confidence_score | decimal(9,4) | No | Average matched profile confidence |
| shrinkage_weight | decimal(9,4) | No | Average matched profile shrinkage weight |
| confidence_bucket | string(20) | Yes | Confidence label |
| metadata | json | Yes | Build metadata and formula notes |
| projected_at | timestamp | Yes | Build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, profile_type, entity_key, matched_bucket_key)` (`uq_nhl_sat_model_rate_projection`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_rate_projection_type`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_rate_projection_entity`)
- Index: `(model_run_id, matched_bucket_key)` (`ix_nhl_sat_model_rate_projection_bucket`)

---

## nhl_sat_model_entity_rate_projection_splits

**Organization-owned:** No
**Purpose:** Stores model-run scoped skater-offense strength-split SAT/HDSAT rate and opportunity projections derived only from training seasons.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| profile_type | string(40) | No | Entity profile type; first pass writes `skater_offense` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source player id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater role from the entity profile |
| team_context | string(20) | Yes | Offense context |
| situation | string(12) | No | `all`, `ev`, `pp`, or `pk` |
| age_group | string(12) | Yes | Formula age bucket |
| sat_momentum_bucket / hdsat_momentum_bucket / toi_momentum_bucket / sh_regression_bucket | string(32) | Yes | Formula diagnostic buckets |
| s1_gp / s2_gp / train_gp_per_season / projected_gp | decimal(12,4) | Yes | Games context and projected games |
| s1_toi_seconds / s2_toi_seconds / train_toi_seconds | unsignedInteger | Yes | Training-season TOI context |
| s1_toi_per_gp / s2_toi_per_gp / train_toi_per_gp / projected_toi_per_gp | decimal(12,4) | Yes | TOI per game in seconds |
| s1_sat / s2_sat / train_sat | unsignedInteger | Yes | SAT source counts |
| s1_sat_per_gp / s2_sat_per_gp / train_sat_per_gp / projected_sat_per_gp | decimal(12,4) | Yes | SAT per-game rates |
| s1_sat_per_60 / s2_sat_per_60 / train_sat_per_60 / projected_sat_per_60 | decimal(12,4) | Yes | SAT per-60 rates |
| projected_sat_season | decimal(12,4) | Yes | Projected season SAT from projected rate, TOI/GP, and GP |
| s1_hdsat / s2_hdsat / train_hdsat | unsignedInteger | Yes | HDSAT source counts |
| s1_hdsat_per_gp / s2_hdsat_per_gp / train_hdsat_per_gp / projected_hdsat_per_gp | decimal(12,4) | Yes | HDSAT per-game rates |
| s1_hdsat_per_60 / s2_hdsat_per_60 / train_hdsat_per_60 / projected_hdsat_per_60 | decimal(12,4) | Yes | HDSAT per-60 rates |
| s1_hdsat_sat_rate / s2_hdsat_sat_rate / train_hdsat_sat_rate / projected_hdsat_sat_rate | decimal(12,6) | Yes | HDSAT share of SAT |
| projected_hdsat_season | decimal(12,4) | Yes | Projected season HDSAT from projected rate, TOI/GP, and GP |
| s1_sog / s2_sog / train_sog | unsignedInteger | Yes | SOG source counts for SH% context |
| s1_goals / s2_goals / train_goals | unsignedInteger | Yes | Goal source counts for SH% context |
| s1_sh_pct / s2_sh_pct / train_sh_pct | decimal(12,6) | Yes | Goals divided by SOG |
| formula_version | string(80) | No | Projection formula version |
| formula_segment | string(120) | No | Formula diagnostic segment |
| metadata | json | Yes | Formula inputs and diagnostics |
| projected_at | timestamp | Yes | Build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, profile_type, entity_key, situation)` (`uq_nhl_sat_model_rate_projection_split`)
- Index: `(model_run_id, profile_type, situation)` (`ix_nhl_sat_model_rate_projection_split_type`)
- Index: `(profile_type, entity_id, situation)` (`ix_nhl_sat_model_rate_projection_split_entity`)

---

## nhl_sat_model_entity_toi_projections

**Organization-owned:** No
**Purpose:** Stores SAT-model scoped skater opportunity projections derived from model training-season TOI history.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| source_season_ids | json | No | Training seasons used by the SAT model |
| prior_training_season_id | string(8) | Yes | First training season used for S1 context |
| latest_training_season_id | string(8) | Yes | Latest training season used for S2 context |
| target_season_id | string(8) | Yes | Resolved SAT forecast season for newly built TOI projections; older rows may retain the model's test season |
| game_type | unsignedTinyInteger | No | NHL game type, regular season by default |
| profile_type | string(40) | No | Entity profile type |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source player id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater role from the entity profile |
| team_context | string(20) | Yes | Offense or defense context |
| position | string(12) | Yes | Player position |
| age_years | decimal(5,2) | Yes | Age at the target season anchor date |
| source_team_id / target_team_id | integer | Yes | Prior/latest training-season team ids |
| source_team_abbrev / target_team_abbrev | string(12) | Yes | Prior/latest training-season team labels |
| prior_games / latest_games / train_games | decimal | Yes | Prior, latest, and aggregate training games |
| prior_toi_seconds / latest_toi_seconds / train_toi_seconds | unsignedInteger | No | Prior, latest, and aggregate training TOI seconds |
| prior_toi_per_game_seconds / latest_toi_per_game_seconds / train_toi_per_game_seconds | decimal(10,2) | Yes | Prior, latest, and aggregate training TOI per game |
| source_role_bucket / target_role_bucket | string(32) | Yes | Training-season role buckets |
| projected_games | decimal(8,2) | Yes | Projected games normalized toward the 84-game cap |
| projected_toi_seconds | unsignedInteger | No | Projected season TOI seconds |
| projected_toi_per_game_seconds | decimal(10,2) | Yes | Projected TOI per game |
| projected_toi_hours | decimal(10,4) | Yes | Projected season TOI hours |
| age_adjustment_seconds_per_game | decimal(10,2) | Yes | Age adjustment applied to training TOI/GP baseline |
| role_adjustment_seconds_per_game | decimal(10,2) | Yes | Role-bucket adjustment applied to training TOI/GP baseline |
| team_change_adjustment_seconds_per_game | decimal(10,2) | Yes | Reserved team-change adjustment |
| confidence_score | decimal(5,4) | Yes | Opportunity projection confidence |
| confidence_bucket | string(24) | Yes | Confidence bucket |
| projection_inputs | json | Yes | Reviewable projection inputs |
| flags | json | Yes | Projection caveat flags |
| metadata | json | Yes | Build metadata |
| projected_at | timestamp | Yes | Build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, profile_type, entity_key)` (`uq_nhl_sat_model_entity_toi_projection`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_entity_toi_type`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_entity_toi_entity`)
- Index: `(target_season_id, position)` (`ix_nhl_sat_model_entity_toi_target_pos`)

---

## nhl_sat_model_entity_rate_comparison_buckets

**Organization-owned:** No
**Purpose:** Stores model-run scoped raw bucket comparisons between training profiles and test profiles; skater rows include /60 projection comparisons, while goalie rows compare strength-partitioned historical GSAx per 100 xGA and save percentage directly.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| test_season_id | string(8) | No | Held-out test season |
| profile_type | string(40) | No | Entity profile type |
| strength | string(8) | No | `all` for every comparison; goalie-facing rows also use `ev`, `pp`, and `pk` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater, goalie, team, staff role, or official role |
| team_context | string(20) | Yes | Offense, defense, faced, or game context |
| matched_bucket_key | string(600) | No | Projected bucket key, including explicit Other when applicable |
| bucket_dimensions | json | Yes | Bucket dimensions or Other marker |
| is_other_bucket | boolean | No | True when the projection row is the low-volume Other bucket |
| train_sat / train_sog / train_goals | unsignedInteger | No | Training profile observed counts |
| test_sat / test_sog / test_goals | unsignedInteger | No | Held-out test profile observed counts |
| train_profile_share | decimal(9,6) | No | Training SAT share within the entity profile |
| test_profile_share | decimal(9,6) | Yes | Held-out SAT share within the entity profile |
| share_drift / share_drift_rate | decimal | Yes | Held-out share minus training share, absolute and relative |
| train_xsat_per_60 / train_xsog_per_60 / train_xg_per_60 | decimal(12,4) | Yes | Training profile /60 rates |
| projected_xsat_per_60 / projected_xsog_per_60 / projected_xg_per_60 | decimal(12,4) | Yes | Projection /60 rates |
| test_xsat_per_60 / test_xsog_per_60 / test_xg_per_60 | decimal(12,4) | Yes | Held-out actual /60 rates |
| xsat_drift / xsog_drift / xg_drift | decimal(12,4) | Yes | Held-out actual /60 minus training actual /60 |
| xsat_drift_rate / xsog_drift_rate / xg_drift_rate | decimal(12,6) | Yes | Relative drift versus training actual /60 |
| xsat_error / xsog_error / xg_error | decimal(12,4) | Yes | Held-out actual /60 minus projected /60 |
| xsat_error_rate / xsog_error_rate / xg_error_rate | decimal(12,6) | Yes | Relative error versus projected /60 |
| train_save_percentage / test_save_percentage / save_percentage_drift | decimal(9,4) | Yes | Goalie save percentage (0–100) and test-minus-train percentage-point drift |
| confidence_score | decimal(9,4) | No | Projection confidence copied from the projection row |
| shrinkage_weight | decimal(9,4) | No | Projection shrinkage copied from the projection row |
| metadata | json | Yes | Build metadata |
| compared_at | timestamp | Yes | Comparison build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, test_season_id, profile_type, strength, entity_key, matched_bucket_key)` (`uq_nhl_sat_model_rate_compare_bucket_strength`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_rate_compare_bucket_type`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_rate_compare_bucket_entity`)

---

## nhl_sat_model_entity_rate_comparison_aggregates

**Organization-owned:** No
**Purpose:** Stores one entity/profile aggregate comparison row summed from raw comparison buckets, including direct goalie training-versus-test GSAx/60 comparisons.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| test_season_id | string(8) | No | Held-out test season |
| profile_type | string(40) | No | Entity profile type |
| strength | string(8) | No | `all` for every comparison; goalie-facing rows also use `ev`, `pp`, and `pk` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater, goalie, team, staff role, or official role |
| team_context | string(20) | Yes | Offense, defense, faced, or game context |
| bucket_rows | unsignedInteger | No | Raw comparison rows included |
| matched_bucket_rows | unsignedInteger | No | Raw comparison rows with held-out test SAT |
| train_games / test_games | unsignedInteger | No | Entity/profile game denominators used for per-game train/test totals |
| train_sat / train_hdsat / train_sog / train_goals | unsignedInteger | No | Summed training profile counts; HDSAT is populated for skater-offense player entities from `nhl_game_summaries.hdsat` |
| test_sat / test_hdsat / test_sog / test_goals | unsignedInteger | No | Summed held-out test profile counts; HDSAT is populated for skater-offense player entities from `nhl_game_summaries.hdsat` |
| train_save_percentage / test_save_percentage / save_percentage_drift | decimal(9,4) | Yes | Goalie save percentage (0–100) and test-minus-train percentage-point drift |
| train_eval_gp_per_season / test_eval_gp_per_season | decimal(12,4) | Yes | Summary-derived player games per season for train/test signal analysis |
| train_eval_toi_seconds / test_eval_toi_seconds | unsignedInteger | Yes | Summary-derived total TOI seconds for skater-offense comparison entities |
| train_eval_toi_per_gp / test_eval_toi_per_gp | decimal(12,4) | Yes | Summary-derived TOI seconds per game |
| train_eval_sat / test_eval_sat | unsignedInteger | Yes | Summary-derived SAT totals from `nhl_game_summaries` |
| train_eval_sat_per_gp / test_eval_sat_per_gp | decimal(12,4) | Yes | Summary-derived SAT per game |
| train_eval_sat_per_60 / test_eval_sat_per_60 | decimal(12,4) | Yes | Summary-derived SAT per 60 |
| train_eval_hdsat / test_eval_hdsat | unsignedInteger | Yes | Summary-derived HDSAT totals from `nhl_game_summaries.hdsat` |
| train_eval_hdsat_per_gp / test_eval_hdsat_per_gp | decimal(12,4) | Yes | Summary-derived HDSAT per game |
| train_eval_hdsat_per_60 / test_eval_hdsat_per_60 | decimal(12,4) | Yes | Summary-derived HDSAT per 60 |
| train_eval_hdsat_sat_rate / test_eval_hdsat_sat_rate | decimal(12,6) | Yes | Summary-derived HDSAT divided by SAT |
| train_eval_sog / test_eval_sog | unsignedInteger | Yes | Summary-derived SOG totals from `nhl_game_summaries` |
| train_eval_sog_per_gp / test_eval_sog_per_gp | decimal(12,4) | Yes | Summary-derived SOG per game |
| train_eval_sog_per_60 / test_eval_sog_per_60 | decimal(12,4) | Yes | Summary-derived SOG per 60 |
| train_eval_goals / test_eval_goals | unsignedInteger | Yes | Summary-derived goal totals from `nhl_game_summaries` |
| train_eval_goals_per_gp / test_eval_goals_per_gp | decimal(12,4) | Yes | Summary-derived goals per game |
| train_eval_goals_per_60 / test_eval_goals_per_60 | decimal(12,4) | Yes | Summary-derived goals per 60 |
| train_profile_share | decimal(9,6) | No | Summed training bucket share |
| test_profile_share | decimal(9,6) | Yes | Summed held-out bucket share |
| share_drift / share_drift_rate | decimal | Yes | Held-out share minus training share, absolute and relative |
| train_hdsat_per_60 / test_hdsat_per_60 | decimal(12,4) | Yes | Skater-offense HDSAT per 60 from aggregate player-game HDSAT and TOI |
| hdsat_drift / hdsat_drift_rate | decimal | Yes | Held-out HDSAT/60 minus training HDSAT/60, absolute and relative |
| train_xsat_per_60 / train_xsog_per_60 / train_xg_per_60 | decimal(12,4) | Yes | Summed training /60 rates |
| projected_xsat_per_60 / projected_xsog_per_60 / projected_xg_per_60 | decimal(12,4) | Yes | Summed projected /60 rates |
| test_xsat_per_60 / test_xsog_per_60 / test_xg_per_60 | decimal(12,4) | Yes | Summed held-out actual /60 rates |
| xsat_drift / xsog_drift / xg_drift | decimal(12,4) | Yes | Held-out actual /60 minus training actual /60 |
| xsat_drift_rate / xsog_drift_rate / xg_drift_rate | decimal(12,6) | Yes | Relative drift versus training actual /60 |
| xsat_error / xsog_error / xg_error | decimal(12,4) | Yes | Held-out actual /60 minus projected /60 |
| xsat_error_rate / xsog_error_rate / xg_error_rate | decimal(12,6) | Yes | Relative error versus projected /60 |
| metadata | json | Yes | Build metadata |
| compared_at | timestamp | Yes | Comparison build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, test_season_id, profile_type, strength, entity_key)` (`uq_nhl_sat_model_rate_compare_aggregate_strength`)
- Index: `(model_run_id, profile_type)` (`ix_nhl_sat_model_rate_compare_agg_type`)
- Index: `(profile_type, entity_id)` (`ix_nhl_sat_model_rate_compare_agg_entity`)

---

## nhl_sat_model_entity_rate_comparison_splits

**Organization-owned:** No
**Purpose:** Stores situation-specific skater-offense aggregate comparison metrics for train/test signal analysis.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | No | FK -> `nhl_model_runs.id`; cascade delete |
| test_season_id | string(8) | No | Held-out test season |
| profile_type | string(40) | No | Entity profile type; currently `skater_offense` |
| entity_key | string(120) | No | Stable entity/context key |
| entity_id | integer | Yes | Source entity id when available |
| entity_name | string | Yes | Display label fallback |
| entity_role | string(40) | Yes | Skater role |
| team_context | string(20) | Yes | Offense context |
| situation | string(12) | No | `all`, `ev`, `pp`, or `pk` |
| train_gp_per_season / test_gp_per_season | decimal(12,4) | Yes | Situation games per season for train/test analysis |
| train_toi_seconds / test_toi_seconds | unsignedInteger | Yes | Situation TOI seconds; EV/PP/PK come from player-game strength summaries |
| train_toi_per_gp / test_toi_per_gp | decimal(12,4) | Yes | Situation TOI seconds per game |
| train_sat / test_sat | unsignedInteger | Yes | Situation SAT totals |
| train_sat_per_gp / test_sat_per_gp | decimal(12,4) | Yes | Situation SAT per game |
| train_sat_per_60 / test_sat_per_60 | decimal(12,4) | Yes | Situation SAT per 60 |
| train_hdsat / test_hdsat | unsignedInteger | Yes | Situation HDSAT totals from persisted `nhl_game_summaries` HDSAT split columns |
| train_hdsat_per_gp / test_hdsat_per_gp | decimal(12,4) | Yes | Situation HDSAT per game |
| train_hdsat_per_60 / test_hdsat_per_60 | decimal(12,4) | Yes | Situation HDSAT per 60 |
| train_hdsat_sat_rate / test_hdsat_sat_rate | decimal(12,6) | Yes | Situation HDSAT divided by SAT |
| train_sog / test_sog | unsignedInteger | Yes | Situation SOG totals |
| train_sog_per_gp / test_sog_per_gp | decimal(12,4) | Yes | Situation SOG per game |
| train_sog_per_60 / test_sog_per_60 | decimal(12,4) | Yes | Situation SOG per 60 |
| train_goals / test_goals | unsignedInteger | Yes | Situation goal totals |
| train_goals_per_gp / test_goals_per_gp | decimal(12,4) | Yes | Situation goals per game |
| train_goals_per_60 / test_goals_per_60 | decimal(12,4) | Yes | Situation goals per 60 |
| metadata | json | Yes | Build metadata |
| compared_at | timestamp | Yes | Comparison build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with cascade delete
- Unique: `(model_run_id, test_season_id, profile_type, entity_key, situation)` (`uq_nhl_sat_model_rate_compare_split`)
- Index: `(model_run_id, profile_type, situation)` (`ix_nhl_sat_model_rate_compare_split_type`)
- Index: `(profile_type, entity_id, situation)` (`ix_nhl_sat_model_rate_compare_split_entity`)

---

## nhl_goalie_chance_profile_buckets

**Organization-owned:** No
**Purpose:** Historical goalie-facing chance profile buckets with xGA, xSOGA, and performance over expected.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| goalie_player_id | integer | No | NHL goalie id |
| team_id | integer | Yes | NHL team id for the goalie context |
| team_abbrev | string(12) | Yes | NHL team abbreviation |
| position | string(12) | Yes | Position label |
| matched_bucket_key | string(600) | No | Resolved goalie-facing chance bucket key |
| fallback_level | unsigned tiny integer | No | Resolved fallback level |
| bucket_dimensions | json | No | Resolved bucket dimensions |
| shot_type_group | string(32) | Yes | Resolved shot type group |
| distance_group | string(32) | Yes | Resolved distance group |
| angle_group | string(32) | Yes | Resolved angle group |
| sequence_group | string(32) | Yes | Resolved rush/rebound/settled group |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_toi_seconds | unsigned integer | Yes | Source goalie TOI seconds |
| source_sat_against | unsigned integer | No | Source SAT faced in resolved bucket |
| source_sog_against | unsigned integer | No | Source SOG faced in resolved bucket |
| source_goals_against | unsigned integer | No | Source goals against in resolved bucket |
| source_xga | decimal(10,4) | Yes | Source expected goals against |
| source_xsoga | decimal(10,4) | Yes | Source expected shots on goal against |
| source_gsax | decimal(10,4) | Yes | `source_xga - source_goals_against`; positive is better |
| source_gsax_per_100_sat_against | decimal(10,4) | Yes | Performance over expected normalized by SAT against |
| source_profile_share | decimal(9,6) | Yes | Bucket share of total source SAT against |
| goal_probability_against | decimal(9,6) | Yes | Average goal probability against in bucket |
| shot_on_goal_probability_against | decimal(9,6) | Yes | Average shot-on-goal probability against in bucket |
| confidence_score | decimal(5,4) | Yes | Profile confidence score |
| confidence_bucket | string(24) | Yes | Profile confidence bucket |
| profile_inputs | json | Yes | Builder input metadata |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, goalie_player_id, matched_bucket_key)` (`uq_nhl_goalie_chance_profile_bucket`)
- Index: `(source_season_id, goalie_player_id)` (`ix_nhl_gcpb_season_goalie`)
- Index: `(source_season_id, team_abbrev)` (`ix_nhl_gcpb_season_team`)
- Index: `(source_season_id, fallback_level)` (`ix_nhl_gcpb_season_fallback`)

---

## nhl_official_sat_aggregate_profile_buckets

**Organization-owned:** No
**Purpose:** Readable aggregate official-assigned SAT profile buckets merged from granular exact buckets.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| nhl_official_id | foreignId | No | FK -> `nhl_officials.id` |
| role | string(32) | No | Official assignment role |
| aggregate_bucket_key | string(600) | No | Readable aggregate bucket key |
| aggregate_level | unsigned tiny integer | No | Aggregate specificity level |
| aggregate_label | string(160) | No | Human-readable bucket label |
| aggregate_dimensions | json | No | Aggregate dimensions |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_sat / source_unblocked_sat / source_sog / source_goals | unsigned integer | No | Aggregate event counts |
| source_xg / source_xsog | decimal(10,4) | Yes | Aggregate expected goal and SOG totals |
| source_profile_share | decimal(9,6) | Yes | Aggregate share of total source SAT |
| goal_probability / shot_on_goal_probability | decimal(9,6) | Yes | SAT-weighted shrunk probabilities from included exact buckets |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | SAT-weighted confidence |
| shrinkage_weight | decimal(5,4) | No | SAT-weighted borrowed probability share |
| included_bucket_count | unsigned small integer | No | Count of exact buckets merged into this aggregate |
| included_bucket_keys | json | No | Exact bucket keys included in the aggregate |
| profile_inputs / flags / metadata | json | Yes | Builder and audit metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, nhl_official_id, role, aggregate_bucket_key)` (`uq_nhl_official_sat_aggregate_profile_bucket`)
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `nhl_official_id` references `nhl_officials.id` with cascade delete
- Index: `(source_season_id, role)` (`ix_nhl_off_sat_agg_role`)
- Index: `(source_season_id, aggregate_level)` (`ix_nhl_off_sat_agg_level`)
- Index: `(source_season_id, source_sat)` (`ix_nhl_off_sat_agg_source_sat`)

---

## nhl_official_sat_profile_buckets

**Organization-owned:** No
**Purpose:** Historical official-assigned SAT chance profile buckets with empirical-Bayes shrunk goal and SOG probabilities.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| nhl_official_id | foreignId | No | FK -> `nhl_officials.id` |
| role | string(32) | No | Official assignment role |
| matched_bucket_key | string(600) | No | Granular SAT chance bucket key |
| fallback_level | unsigned tiny integer | No | Bucket specificity level |
| bucket_dimensions | json | No | Bucket dimensions |
| shot_type_group / distance_group / angle_group / sequence_group | string(32) | Yes | Bucket labels |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_sat | unsigned integer | No | Source SAT in bucket |
| source_unblocked_sat | unsigned integer | No | Source unblocked SAT in bucket |
| source_sog | unsigned integer | No | Source SOG in bucket |
| source_goals | unsigned integer | No | Source goals in bucket |
| source_xg | decimal(10,4) | Yes | Source xG in bucket |
| source_xsog | decimal(10,4) | Yes | Source xSOG in bucket |
| source_profile_share | decimal(9,6) | Yes | Bucket share of total source SAT |
| goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk goal probability |
| shot_on_goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk shot-on-goal probability |
| prior_bucket_key | string(600) | Yes | Selected broader parent/prior bucket key used for shrinkage |
| prior_fallback_level | unsigned tiny integer | Yes | Parent/prior bucket fallback level |
| prior_sat | unsigned integer | No | Parent/prior bucket SAT sample |
| prior_weight_sat | unsigned integer | No | Parent/prior SAT weight blended into stored probabilities |
| shrinkage_weight | decimal(5,4) | No | Share of stored probability borrowed from parent/prior evidence |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Shrinkage confidence |
| profile_inputs | json | Yes | Builder input metadata |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Shrinkage and builder metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, nhl_official_id, role, matched_bucket_key)` (`uq_nhl_official_sat_profile_bucket`)
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `nhl_official_id` references `nhl_officials.id` with cascade delete
- Index: `(source_season_id, role)` (`ix_nhl_official_sat_profile_role`)
- Index: `(source_season_id, fallback_level)` (`ix_nhl_official_sat_profile_level`)
- Index: `(source_season_id, shrinkage_weight)` (`ix_nhl_official_sat_profile_shrinkage`)

---

## nhl_staff_sat_aggregate_profile_buckets

**Organization-owned:** No
**Purpose:** Readable aggregate head-coach offense-side and defense-side SAT profile buckets merged from granular exact buckets.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| nhl_staff_id | foreignId | No | FK -> `nhl_staff.id` |
| role | string(32) | No | Staff assignment role |
| team_context | string(16) | No | `offense` or `defense` context |
| aggregate_bucket_key | string(600) | No | Readable aggregate bucket key |
| aggregate_level | unsigned tiny integer | No | Aggregate specificity level |
| aggregate_label | string(160) | No | Human-readable bucket label |
| aggregate_dimensions | json | No | Aggregate dimensions |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_sat / source_unblocked_sat / source_sog / source_goals | unsigned integer | No | Aggregate event counts |
| source_xg / source_xsog | decimal(10,4) | Yes | Aggregate expected goal and SOG totals |
| source_profile_share | decimal(9,6) | Yes | Aggregate share of total source SAT |
| goal_probability / shot_on_goal_probability | decimal(9,6) | Yes | SAT-weighted shrunk probabilities from included exact buckets |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | SAT-weighted confidence |
| shrinkage_weight | decimal(5,4) | No | SAT-weighted borrowed probability share |
| included_bucket_count | unsigned small integer | No | Count of exact buckets merged into this aggregate |
| included_bucket_keys | json | No | Exact bucket keys included in the aggregate |
| profile_inputs / flags / metadata | json | Yes | Builder and audit metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, nhl_staff_id, role, team_context, aggregate_bucket_key)` (`uq_nhl_staff_sat_aggregate_profile_bucket`)
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `nhl_staff_id` references `nhl_staff.id` with cascade delete
- Index: `(source_season_id, role, team_context)` (`ix_nhl_staff_sat_agg_role_context`)
- Index: `(source_season_id, aggregate_level)` (`ix_nhl_staff_sat_agg_level`)
- Index: `(source_season_id, source_sat)` (`ix_nhl_staff_sat_agg_source_sat`)

---

## nhl_staff_sat_profile_buckets

**Organization-owned:** No
**Purpose:** Historical head-coach offense-side and defense-side SAT chance profile buckets with empirical-Bayes shrunk goal and SOG probabilities.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| nhl_staff_id | foreignId | No | FK -> `nhl_staff.id` |
| role | string(32) | No | Staff assignment role |
| team_context | string(16) | No | `offense` or `defense` context |
| matched_bucket_key | string(600) | No | Granular SAT chance bucket key |
| fallback_level | unsigned tiny integer | No | Bucket specificity level |
| bucket_dimensions | json | No | Bucket dimensions |
| shot_type_group / distance_group / angle_group / sequence_group | string(32) | Yes | Bucket labels |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_sat | unsigned integer | No | Source SAT in bucket |
| source_unblocked_sat | unsigned integer | No | Source unblocked SAT in bucket |
| source_sog | unsigned integer | No | Source SOG in bucket |
| source_goals | unsigned integer | No | Source goals in bucket |
| source_xg | decimal(10,4) | Yes | Source xG in bucket |
| source_xsog | decimal(10,4) | Yes | Source xSOG in bucket |
| source_profile_share | decimal(9,6) | Yes | Bucket share of total source SAT |
| goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk goal probability |
| shot_on_goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk shot-on-goal probability |
| prior_bucket_key | string(600) | Yes | Selected broader parent/prior bucket key used for shrinkage |
| prior_fallback_level | unsigned tiny integer | Yes | Parent/prior bucket fallback level |
| prior_sat | unsigned integer | No | Parent/prior bucket SAT sample |
| prior_weight_sat | unsigned integer | No | Parent/prior SAT weight blended into stored probabilities |
| shrinkage_weight | decimal(5,4) | No | Share of stored probability borrowed from parent/prior evidence |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Shrinkage confidence |
| profile_inputs | json | Yes | Builder input metadata |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Shrinkage and builder metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, nhl_staff_id, role, team_context, matched_bucket_key)` (`uq_nhl_staff_sat_profile_bucket`)
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `nhl_staff_id` references `nhl_staff.id` with cascade delete
- Index: `(source_season_id, role, team_context)` (`ix_nhl_staff_sat_profile_role_context`)
- Index: `(source_season_id, fallback_level)` (`ix_nhl_staff_sat_profile_level`)
- Index: `(source_season_id, shrinkage_weight)` (`ix_nhl_staff_sat_profile_shrinkage`)

---

## nhl_skater_defensive_chance_profile_buckets

**Organization-owned:** No
**Purpose:** Historical skater on-ice defensive chance profile buckets with on-ice SATA, xGA, and xSOGA allowed.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Source NHL season key |
| game_type | unsigned tiny integer | No | NHL game type; defaults to regular season |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| player_id | integer | No | NHL skater id |
| team_id | integer | Yes | NHL team id for the skater context |
| team_abbrev | string(12) | Yes | NHL team abbreviation |
| position | string(12) | Yes | Position label |
| matched_bucket_key | string(600) | No | Resolved on-ice defensive chance bucket key |
| fallback_level | unsigned tiny integer | No | Resolved fallback level |
| bucket_dimensions | json | No | Resolved bucket dimensions |
| shot_type_group | string(32) | Yes | Resolved shot type group |
| distance_group | string(32) | Yes | Resolved distance group |
| angle_group | string(32) | Yes | Resolved angle group |
| sequence_group | string(32) | Yes | Resolved rush/rebound/settled group |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_toi_seconds | unsigned integer | Yes | Source skater TOI seconds from player strength summaries |
| source_sat_against_on_ice | unsigned integer | No | Source SAT against while skater was on ice in resolved bucket |
| source_sog_against_on_ice | unsigned integer | No | Source SOG against while skater was on ice in resolved bucket |
| source_goals_against_on_ice | unsigned integer | No | Source goals against while skater was on ice in resolved bucket |
| source_xga_on_ice | decimal(10,4) | Yes | Source xGA while skater was on ice |
| source_xsoga_on_ice | decimal(10,4) | Yes | Source xSOGA while skater was on ice |
| source_xga_per_60 | decimal(10,4) | Yes | Source xGA per 60 skater TOI |
| source_xsoga_per_60 | decimal(10,4) | Yes | Source xSOGA per 60 skater TOI |
| source_profile_share_against | decimal(9,6) | Yes | Bucket share of total source on-ice SAT against |
| goal_probability_against | decimal(9,6) | Yes | Empirical-Bayes shrunk expected goal probability against in bucket |
| shot_on_goal_probability_against | decimal(9,6) | Yes | Empirical-Bayes shrunk expected shot-on-goal probability against in bucket |
| confidence_score | decimal(5,4) | Yes | Profile confidence score |
| confidence_bucket | string(24) | Yes | Profile confidence bucket |
| profile_inputs | json | Yes | Builder input metadata |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_on_goal_expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, player_id, matched_bucket_key)` (`uq_nhl_skater_def_chance_profile_bucket`)
- Index: `(source_season_id, player_id)` (`ix_nhl_sdc_season_player`)
- Index: `(source_season_id, team_abbrev)` (`ix_nhl_sdc_season_team`)
- Index: `(source_season_id, fallback_level)` (`ix_nhl_sdc_season_fallback`)

---

## nhl_shot_attempts_facts

**Organization-owned:** No
**Purpose:** Deterministic NHL shot-attempt facts derived from `play_by_plays` for shot-quality exploration and future expected-goals models.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| play_by_play_id | bigint | No | Source PBP row |
| previous_play_by_play_id | bigint | Yes | Prior event row used for context derivation |
| nhl_game_id | bigint | No | NHL game ID |
| nhl_event_id | string | Yes | Provider event ID snapshot |
| season_id | string(8) | Yes | NHL season ID |
| game_date | date | Yes | Game date |
| fact_version | string(40) | No | Deterministic fact derivation version |
| event_type | string | Yes | Source event type |
| attempt_result | string(32) | No | Canonical result; see `docs/ENUMS.md` |
| is_shot_attempt | boolean | No | Defaults to `true` |
| is_unblocked_attempt | boolean | No | Goal/shot-on-goal/missed attempt surface |
| is_shot_on_goal | boolean | No | Boxscore-comparable shot-on-goal surface |
| is_goal | boolean | No | Goal result flag |
| team_id | integer | Yes | Shooting/event-owner team |
| opponent_team_id | integer | Yes | Opposing team |
| shooter_player_id | integer | Yes | Shooter |
| shooter_shoots | string(1) | Yes | Shooter handedness snapshot from `players.shoots` |
| shooter_height_inches | integer | Yes | Shooter height snapshot parsed from `players.height` |
| shooter_weight_lbs | integer | Yes | Shooter weight snapshot from `players.weight` |
| shooter_age_years | decimal(5,2) | Yes | Shooter age at `game_date` from `players.dob` |
| goalie_player_id | integer | Yes | Goalie in net |
| goalie_catches | string(1) | Yes | Goalie catches snapshot from `players.shoots` |
| goalie_height_inches | integer | Yes | Goalie height snapshot parsed from `players.height` |
| goalie_weight_lbs | integer | Yes | Goalie weight snapshot from `players.weight` |
| goalie_age_years | decimal(5,2) | Yes | Goalie age at `game_date` from `players.dob` |
| blocking_player_id | integer | Yes | Shot blocker |
| period | integer | Yes | Period |
| period_type | string(12) | Yes | Provider period type |
| period_bucket | string(32) | Yes | Deterministic period bucket |
| seconds_in_game | integer | Yes | Elapsed game seconds |
| seconds_since_last_event | integer | Yes | Source PBP event delta |
| time_bucket | string(32) | Yes | Deterministic time bucket |
| situation_code | string | Yes | Provider situation code |
| strength | string(12) | Yes | Derived strength |
| strength_bucket | string(32) | Yes | Deterministic strength bucket |
| home_score | integer | Yes | Pre-event home score snapshot |
| away_score | integer | Yes | Pre-event away score snapshot |
| score_differential | integer | Yes | Shooting-team perspective score differential |
| score_state_bucket | string(32) | Yes | Deterministic pre-event score-state bucket |
| x_coord | integer | Yes | Rink X coordinate |
| y_coord | integer | Yes | Rink Y coordinate |
| shot_distance | decimal(8,2) | Yes | Shot distance from target net |
| shot_angle | decimal(7,3) | Yes | Signed shot angle |
| abs_shot_angle | decimal(7,3) | Yes | Absolute shot angle used by buckets |
| shot_side | string(16) | Yes | Signed-angle side bucket: `left`, `right`, `center`, or `unknown` |
| is_off_wing_attempt | boolean | Yes | Reserved for shooter hand vs shot-side classification after signed-angle convention validation |
| goalie_hand_matchup_bucket | string(32) | Yes | Shooter-vs-goalie handedness bucket |
| distance_bucket | string(32) | Yes | Deterministic distance bucket |
| angle_bucket | string(32) | Yes | Deterministic angle bucket |
| zone_code | string(12) | Yes | Provider zone code |
| zone_bucket | string(32) | Yes | Deterministic zone bucket |
| shot_type | string | Yes | Provider shot type |
| shot_type_bucket | string(32) | Yes | Normalized shot type bucket |
| is_rebound | boolean | Yes | Rebound heuristic result |
| rebound_window_seconds | unsignedSmallInteger | Yes | Rebound detection window |
| rebound_bucket | string(32) | Yes | Deterministic rebound bucket |
| is_rush | boolean | Yes | Rush heuristic result |
| is_rush_attempt | boolean | Yes | Direct rush-attempt heuristic result |
| is_rush_sequence | boolean | Yes | Rush sequence membership including inherited rush rebounds |
| rush_sequence_origin_play_by_play_id | bigint | Yes | Source rush attempt for rush sequence rows |
| rush_bucket | string(32) | Yes | Deterministic rush bucket |
| is_empty_net | boolean | Yes | Empty-net context |
| net_state_bucket | string(32) | Yes | Deterministic net-state bucket |
| previous_event_type | string | Yes | Prior event type snapshot |
| previous_event_team_id | integer | Yes | Prior event owner team |
| previous_event_seconds_delta | integer | Yes | Seconds between previous event and shot attempt |
| facts_payload | json | Yes | Derivation/debug payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `play_by_play_id` references `play_by_plays.id`
- FK: `previous_play_by_play_id` references `play_by_plays.id`
- FK: `rush_sequence_origin_play_by_play_id` references `play_by_plays.id`
- FK: `nhl_game_id` references `nhl_games.nhl_game_id`
- Unique: `play_by_play_id` (`uq_nhl_shot_attempt_facts_pbp`)
- Index: `(season_id, game_date)` (`ix_nhl_saf_season_date`)
- Index: `(nhl_game_id, team_id)` (`ix_nhl_saf_game_team`)
- Index: `(nhl_game_id, shooter_player_id)` (`ix_nhl_saf_game_shooter`)
- Index: `(nhl_game_id, goalie_player_id)` (`ix_nhl_saf_game_goalie`)
- Index: `(distance_bucket, angle_bucket, strength_bucket, shot_type_bucket)` (`ix_nhl_saf_bucket_inputs`)
- Index: `(attempt_result, is_unblocked_attempt, is_shot_on_goal)` (`ix_nhl_saf_attempt_surface`)

---

## nhl_faceoff_facts

**Organization-owned:** No
**Purpose:** Deterministic NHL faceoff facts derived from `play_by_plays` and event-to-unit links for zone, team, player, unit, and advancement analysis.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| play_by_play_id | bigint | No | Source PBP faceoff row |
| next_play_by_play_id | bigint | Yes | Next meaningful event row used for advancement context |
| nhl_game_id | bigint | No | NHL game ID |
| nhl_event_id | string | Yes | Provider event ID snapshot |
| season_id | string(8) | Yes | NHL season ID |
| game_date | date | Yes | Game date |
| fact_version | string(40) | No | Deterministic fact derivation version |
| period | integer | Yes | Period |
| period_type | string(12) | Yes | Provider period type |
| seconds_in_game | integer | Yes | Elapsed game seconds |
| seconds_since_last_event | integer | Yes | Source PBP event delta |
| situation_code | string | Yes | Provider situation code |
| strength | string(12) | Yes | Derived strength |
| strength_bucket | string(32) | Yes | Deterministic strength bucket |
| winning_team_id | integer | Yes | Faceoff-winning team from event owner |
| winning_team_abbrev | string(16) | Yes | Winning team abbreviation snapshot |
| losing_team_id | integer | Yes | Opposing team |
| losing_team_abbrev | string(16) | Yes | Losing team abbreviation snapshot |
| winning_player_id | integer | Yes | Faceoff winner NHL player ID |
| losing_player_id | integer | Yes | Faceoff loser NHL player ID |
| zone_code | string(12) | Yes | Provider zone code |
| winning_team_zone | string(12) | Yes | O/N/D zone from winning team perspective |
| losing_team_zone | string(12) | Yes | O/N/D zone from losing team perspective |
| zone_bucket | string(32) | Yes | Winning-team zone bucket |
| winning_team_zone_bucket | string(32) | Yes | Winning-team zone bucket |
| losing_team_zone_bucket | string(32) | Yes | Losing-team zone bucket |
| winning_unit_id | bigint | Yes | Winning team unit ID when linked |
| losing_unit_id | bigint | Yes | Losing team unit ID when linked |
| winning_on_ice_player_ids | json | Yes | Winning team on-ice canonical player IDs from linked unit shift |
| losing_on_ice_player_ids | json | Yes | Losing team on-ice canonical player IDs from linked unit shift |
| next_event_type | string | Yes | Next meaningful event type |
| next_event_team_id | integer | Yes | Next meaningful event owner team |
| next_event_zone | string(12) | Yes | Next meaningful event zone from winning team perspective |
| next_event_zone_bucket | string(32) | Yes | Next meaningful event zone bucket |
| next_event_seconds_delta | integer | Yes | Seconds between faceoff and next meaningful event |
| advancement_bucket | string(32) | Yes | `advanced`, `held`, `retreated`, or `unknown` |
| advancement_value | integer | Yes | Zone-rank delta from winning team perspective |
| facts_payload | json | Yes | Derivation/debug payload |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `play_by_play_id` references `play_by_plays.id`
- FK: `next_play_by_play_id` references `play_by_plays.id`
- FK: `nhl_game_id` references `nhl_games.nhl_game_id`
- FK: `winning_unit_id` references `nhl_units.id`
- FK: `losing_unit_id` references `nhl_units.id`
- Unique: `play_by_play_id` (`uq_nhl_faceoff_facts_pbp`)
- Index: `(season_id, game_date)` (`ix_nhl_fof_season_date`)
- Index: `(nhl_game_id, winning_team_id)` (`ix_nhl_fof_game_winning_team`)
- Index: `(nhl_game_id, losing_team_id)` (`ix_nhl_fof_game_losing_team`)
- Index: `(winning_team_id, winning_team_zone_bucket)` (`ix_nhl_fof_team_zone`)
- Index: `(winning_player_id, winning_team_zone_bucket)` (`ix_nhl_fof_winner_zone`)
- Index: `(winning_unit_id, winning_team_zone_bucket)` (`ix_nhl_fof_unit_zone`)
- Index: `(advancement_bucket, winning_team_zone_bucket)` (`ix_nhl_fof_advancement`)

---

## nhl_shot_attempt_predictions

**Organization-owned:** No
**Purpose:** Stores per-shot prediction outputs for versioned expected-goals and expected-shots-on-goal models.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| prediction_target | string(32) | No | Prediction target; defaults to `goal` |
| shot_attempt_fact_id | bigint | No | FK -> `nhl_shot_attempts_facts.id` |
| play_by_play_id | bigint | No | FK -> `play_by_plays.id` |
| nhl_game_id | bigint | No | FK -> `nhl_games.nhl_game_id` |
| season_id | string(8) | Yes | NHL season id |
| game_date | date | Yes | Game date |
| team_id | integer | Yes | Shooting/event-owner team |
| opponent_team_id | integer | Yes | Opposing team |
| shooter_player_id | integer | Yes | Shooter NHL id |
| goalie_player_id | integer | Yes | Goalie NHL id |
| is_scored | boolean | No | Whether the shot fact received a model score |
| exclusion_reason | string(80) | Yes | Why the row was excluded from scoring |
| raw_xg | decimal(9,6) | Yes | Raw model probability |
| calibrated_xg | decimal(9,6) | Yes | Calibrated probability |
| xg | decimal(9,6) | Yes | Active probability value used by summaries |
| matched_bucket_key | string(600) | Yes | Bucket key used for scoring |
| fallback_level | unsignedTinyInteger | Yes | Fallback depth used for scoring |
| matched_bucket_payload | json | Yes | Matched bucket details |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_attempt_fact_id` references `nhl_shot_attempts_facts.id` with cascade delete
- FK: `play_by_play_id` references `play_by_plays.id` with cascade delete
- FK: `nhl_game_id` references `nhl_games.nhl_game_id` with cascade delete
- Unique: `(expected_goals_model_id, shot_attempt_fact_id)` (`uq_nhl_xg_predictions_model_fact`)
- Index: `(model_run_id, season_id)` (`ix_nhl_xg_predictions_model_run_season`)
- Index: `(expected_goals_model_id, season_id, game_date)` (`ix_nhl_xg_predictions_model_date`)
- Index: `(expected_goals_model_id, nhl_game_id, team_id)` (`ix_nhl_xg_predictions_game_team`)
- Index: `(expected_goals_model_id, team_id, game_date)` (`ix_nhl_xg_predictions_team_date`)
- Index: `(expected_goals_model_id, opponent_team_id, game_date)` (`ix_nhl_xg_predictions_opp_date`)
- Index: `(prediction_target, season_id, game_date)` (`ix_nhl_xg_predictions_target_date`)

---

## nhl_shot_attempt_model_scores

**Organization-owned:** No
**Purpose:** Stores one versioned model score per NHL shot-attempt fact and expected-goals model, including the matched bucket probability used by HDSAT/HDSOG aggregate reporting.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| model_run_id | bigint | Yes | FK -> `nhl_model_runs.id`; set null on delete |
| expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| prediction_target | string(32) | No | Model target, such as `goal` or `shot_on_goal` |
| shot_attempt_fact_id | bigint | No | FK -> `nhl_shot_attempts_facts.id` |
| play_by_play_id | bigint | No | FK -> `play_by_plays.id` |
| nhl_game_id | bigint | No | FK -> `nhl_games.nhl_game_id` |
| season_id | string(8) | Yes | NHL season id |
| game_type | unsignedTinyInteger | Yes | NHL game type |
| game_date | date | Yes | Game date |
| team_id | integer | Yes | Shooting/event-owner team |
| opponent_team_id | integer | Yes | Opposing team |
| shooter_player_id | integer | Yes | Shooter NHL id |
| goalie_player_id | integer | Yes | Goalie NHL id |
| is_scored | boolean | No | Whether the shot fact received a matched model score |
| exclusion_reason | string(80) | Yes | Why the fact was not scored |
| probability | decimal(9,6) | Yes | Matched model probability for this shot-attempt fact |
| is_high_danger | boolean | No | Whether `probability` met the stored high-danger threshold |
| high_danger_threshold | decimal(9,6) | Yes | Threshold applied to set `is_high_danger` |
| matched_bucket_key | string(600) | Yes | Bucket key selected through model fallback matching |
| fallback_level | unsignedTinyInteger | Yes | Fallback depth used for scoring |
| matched_bucket_payload | json | Yes | Matched bucket audit payload |
| scored_at | timestamp | Yes | Scoring timestamp |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- FK: `model_run_id` references `nhl_model_runs.id` with null on delete
- FK: `expected_goals_model_id` references `nhl_expected_goals_models.id` with cascade delete
- FK: `shot_attempt_fact_id` references `nhl_shot_attempts_facts.id` with cascade delete
- FK: `play_by_play_id` references `play_by_plays.id` with cascade delete
- FK: `nhl_game_id` references `nhl_games.nhl_game_id` with cascade delete
- Unique: `(expected_goals_model_id, shot_attempt_fact_id)` (`uq_nhl_sat_scores_model_fact`)
- Index: `(model_run_id, season_id)` (`ix_nhl_sat_scores_run_season`)
- Index: `(expected_goals_model_id, season_id, game_type)` (`ix_nhl_sat_scores_model_season_type`)
- Index: `(expected_goals_model_id, nhl_game_id, shooter_player_id)` (`ix_nhl_sat_scores_model_game_shooter`)
- Index: `(expected_goals_model_id, season_id, is_high_danger)` (`ix_nhl_sat_scores_model_season_hd`)

---

## ranking_profiles

**Organization-owned:** Optional
**Purpose:** Ranking sets/profiles owned by users or organizations.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | Profile name |
| description | text | Yes | Profile description |
| author_id | bigint | Yes | FK -> users.id (SET NULL) |
| organization_id | bigint | Yes | FK -> organizations.id (SET NULL) |
| visibility | enum | No | `private`, `public_authenticated`, `public_guest`; defaults to `private` |
| sport | enum | No | `hockey`, `football`, `basketball`; defaults to `hockey` |
| settings | json | Yes | Profile settings |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Implicit (FK index): `author_id`
- Implicit (FK index): `organization_id`

---

## role_user

**Organization-owned:** Optional
**Purpose:** Assigns global or organization-scoped roles to users.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| role_id | bigint | No | FK -> roles.id (CASCADE) |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| organization_id | bigint | Yes | FK -> organizations.id (CASCADE); null for global roles |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(role_id, user_id, organization_id)`
- Index: `(user_id, organization_id)`
- Implicit (FK index): `role_id`
- Implicit (FK index): `user_id`
- Implicit (FK index): `organization_id`

---

## roles

**Organization-owned:** No
**Purpose:** Global and organization-scoped role definitions.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | Unique display name |
| slug | string | No | Unique role slug |
| level | unsignedInteger | No | Permission/role level |
| scope | enum | No | `global`, `organization`; defaults to `organization` |
| is_active | boolean | No | Defaults to `true` |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `name`
- Unique: `slug`

---

## season_stats

**Organization-owned:** No
**Purpose:** Legacy/alternate season stat aggregate table.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | No | ForeignId declared without constraint |
| nhl_player_id | integer | Yes | NHL player ID |
| season_id | bigint | No | ForeignId declared without constraint |
| nhl_team_id | bigint | No | ForeignId declared without constraint |
| GP | integer | No | Games played; default `0` |
| G | integer | No | Goals |
| EVG | integer | No | Even-strength goals |
| A | integer | No | Assists |
| EVA | integer | No | Even-strength assists |
| A1 | integer | No | Primary assists |
| EVA1 | integer | No | Even-strength primary assists |
| A2 | integer | No | Secondary assists |
| EVA2 | integer | No | Even-strength secondary assists |
| PTS | integer | No | Points |
| EVPTS | integer | No | Even-strength points |
| PIM | integer | No | Penalty minutes |
| TOI | integer | No | Time on ice |
| SHIFTS | integer | No | Shifts |
| PPG | integer | No | Power-play goals |
| PPA | integer | No | Power-play assists |
| PPA1 | integer | No | Power-play primary assists |
| PPA2 | integer | No | Power-play secondary assists |
| PPP | integer | No | Power-play points |
| SHG | integer | No | Short-handed goals |
| SHA | integer | No | Short-handed assists |
| SHP | integer | No | Short-handed points |
| B | integer | No | Blocks |
| H | integer | No | Hits |
| TH | integer | No | Hits taken |
| GV | integer | No | Giveaways |
| TK | integer | No | Takeaways |
| TKvGV | integer | No | Takeaway minus giveaway |
| FOW | integer | No | Faceoffs won; default `0` |
| FOL | integer | No | Faceoffs lost; default `0` |
| FOT | integer | No | Faceoffs total; default `0` |
| FOW_percentage | float | No | Faceoff win percentage; default `0` |
| SOG | integer | No | Shots on goal |
| PPSOG | integer | No | Power-play shots on goal |
| EVSOG | integer | No | Even-strength shots on goal |
| SM | integer | No | Shot misses |
| PPSM | integer | No | Power-play shot misses |
| EVSM | integer | No | Even-strength shot misses |
| SB | integer | No | Shots blocked |
| PPSB | integer | No | Power-play shots blocked |
| EVSB | integer | No | Even-strength shots blocked |
| SA | integer | No | Shots against |
| PPSA | integer | No | Power-play shots against |
| EVSA | integer | No | Even-strength shots against |
| SOGvSA_p | float | No | Shots on goal vs shots against percentage |
| SOG_p | float | No | Shots on goal percentage |
| PPSOG_p | float | No | Power-play shots percentage |
| EVSOG_p | float | No | Even-strength shots percentage |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`

---

## sessions

**Organization-owned:** No
**Purpose:** Laravel session storage.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | string | No | Primary key |
| user_id | bigint | Yes | Indexed user ID |
| ip_address | string(45) | Yes | IP address |
| user_agent | text | Yes | User agent |
| payload | longText | No | Serialized session payload |
| last_activity | integer | No | Last activity timestamp |

### Keys & Indexes

- PK: `id`
- Index: `user_id`
- Index: `last_activity`

---

## social_accounts

**Organization-owned:** No; user-owned
**Purpose:** OAuth/social provider identities, primarily Discord login/linkage.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| provider | string | No | Provider key |
| provider_user_id | string | No | Provider user ID |
| email | string | Yes | Provider email |
| nickname | string | Yes | Provider nickname |
| name | string | Yes | Provider display name |
| avatar | string | Yes | Avatar URL |
| access_token | text | Yes | OAuth token |
| refresh_token | text | Yes | OAuth refresh token |
| expires_at | timestamp | Yes | Token expiry |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(provider, provider_user_id)`
- Implicit (FK index): `user_id`

---

## stats

**Organization-owned:** No
**Purpose:** Imported player season/stat lines used by the player stats UI.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| player_id | bigint | No | ForeignId declared without constraint |
| is_prospect | boolean | No | Defaults to `false` |
| nhl_team_id | unsignedBigInteger | Yes | NHL team ID |
| nhl_team_abbrev | string | Yes | NHL team abbreviation |
| player_name | string | Yes | Player name snapshot |
| season_id | string | No | Season ID |
| league_abbrev | string | No | League abbreviation |
| team_name | string | No | Team name |
| sequence | integer | Yes | Source sequence |
| game_type_id | integer | Yes | Game type |
| gp | integer | No | Games played; default `0` |
| g | integer | No | Goals; default `0` |
| a | integer | No | Assists; default `0` |
| pts | integer | No | Points; default `0` |
| gwg | integer | Yes | Game-winning goals |
| ppg | integer | Yes | Power-play goals |
| ppp | integer | Yes | Power-play points |
| shg | integer | Yes | Short-handed goals |
| ot_goals | integer | Yes | Overtime goals |
| pim | integer | Yes | Penalty minutes |
| plus_minus | integer | Yes | Plus/minus |
| sog | integer | Yes | Shots on goal |
| shooting_percentage | float | Yes | Shooting percentage |
| avg_toi | string | Yes | Average TOI |
| total_toi | string | Yes | Total TOI |
| toi_minutes | float | Yes | Parsed total TOI minutes |
| g_per_gp | float | No | Goals per game; default `0` |
| a_per_gp | float | No | Assists per game; default `0` |
| pts_per_gp | float | No | Points per game; default `0` |
| sog_per_gp | float | No | Shots per game; default `0` |
| g_per_60 | float | No | Goals per 60; default `0` |
| a_per_60 | float | No | Assists per 60; default `0` |
| pts_per_60 | float | No | Points per 60; default `0` |
| sog_per_60 | float | No | Shots per 60; default `0` |
| wins | integer | Yes | Goalie wins |
| losses | integer | Yes | Goalie losses |
| ot_losses | integer | Yes | Goalie overtime losses |
| shutouts | integer | Yes | Shutouts |
| gaa | float | Yes | Goals against average |
| sv_pct | float | Yes | Save percentage |
| saves | integer | Yes | Saves |
| shots_against | integer | Yes | Shots against |
| goals_against | integer | Yes | Goals against |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`

---

## user_preferences

**Organization-owned:** No; user-owned
**Purpose:** Per-user JSON preferences keyed by preference name.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| user_id | bigint | No | FK -> users.id (CASCADE) |
| key | string(128) | No | Preference key |
| value | json | Yes | Preference value |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `(user_id, key)`
- Index: `(user_id, key)`
- Implicit (FK index): `user_id`

---

## users

**Organization-owned:** No
**Purpose:** Authentication identities for the application.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| name | string | No | User name |
| email | string | No | Unique email |
| email_verified_at | timestamp | Yes | Email verification timestamp |
| password | string | No | Password hash |
| two_factor_secret | text | Yes | Jetstream/Fortify 2FA secret |
| two_factor_recovery_codes | text | Yes | Jetstream/Fortify recovery codes |
| two_factor_confirmed_at | timestamp | Yes | 2FA confirmation timestamp |
| remember_token | string | Yes | Laravel remember token |
| current_team_id | bigint | Yes | Current team ID; foreignId without constraint |
| profile_photo_path | string(2048) | Yes | Jetstream profile photo path |
| created_at | timestamp | Yes | Laravel timestamp |
| updated_at | timestamp | Yes | Laravel timestamp |

### Keys & Indexes

- PK: `id`
- Unique: `email`

---

## nhl_skater_offensive_chance_profile_buckets

**Organization-owned:** No
**Purpose:** Historical skater offensive SATF chance profile buckets with empirical-Bayes shrunk goal and SOG probabilities.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| source_season_id | string(8) | No | Historical source season |
| game_type | unsigned tiny integer | No | NHL game type |
| goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| shot_on_goal_expected_goals_model_id | bigint | No | FK -> `nhl_expected_goals_models.id` |
| player_id | integer | No | NHL skater id |
| team_id / team_abbrev / position | mixed | Yes | Source context |
| matched_bucket_key | string(600) | No | Granular offensive chance bucket key |
| fallback_level | unsigned tiny integer | No | Bucket specificity level |
| bucket_dimensions | json | No | Bucket dimensions |
| shot_type_group / distance_group / angle_group / sequence_group | string(32) | Yes | Bucket labels |
| source_games | decimal(8,2) | Yes | Source games represented |
| source_toi_seconds | unsigned integer | Yes | Source player TOI |
| source_sat_for | unsigned integer | No | Source SAT for in bucket |
| source_sog_for | unsigned integer | No | Source SOG for in bucket |
| source_goals_for | unsigned integer | No | Source goals for in bucket |
| source_xgf | decimal(10,4) | Yes | Source xGF in bucket |
| source_xsog | decimal(10,4) | Yes | Source xSOG in bucket |
| source_xgf_per_60 / source_xsog_per_60 | decimal(10,4) | Yes | Per-60 rates using source TOI |
| source_profile_share | decimal(9,6) | Yes | Bucket share of total source SATF |
| goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk goal probability |
| shot_on_goal_probability | decimal(9,6) | Yes | Empirical-Bayes shrunk shot-on-goal probability |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Shrinkage confidence |
| profile_inputs | json | Yes | Builder input metadata |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Shrinkage and builder metadata |
| profiled_at | timestamp | Yes | Profile build timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(source_season_id, game_type, goal_expected_goals_model_id, shot_on_goal_expected_goals_model_id, player_id, matched_bucket_key)`
- FK: `goal_expected_goals_model_id`
- FK: `shot_on_goal_expected_goals_model_id`
- Index: `(source_season_id, player_id)`
- Index: `(source_season_id, team_abbrev)`
- Index: `(source_season_id, fallback_level)`

---

## nhl_skater_defensive_chance_projections

**Organization-owned:** No
**Purpose:** Versioned skater defensive projection rollups derived from TOI projections and historical skater defensive chance profiles.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| projection_version | string(80) | No | Projection version |
| source_season_id | string(8) | No | Historical source season |
| target_season_id | string(8) | No | Projection target season |
| player_id | integer | No | NHL skater id |
| source_team_id / source_team_abbrev | integer / string(12) | Yes | Source team context |
| target_team_id / target_team_abbrev | integer / string(12) | Yes | Target projected team context |
| position | string(12) | Yes | Position label |
| toi_projection_id | bigint | Yes | FK -> `nhl_player_toi_projections.id` |
| toi_projection_version | string(80) | Yes | TOI projection version consumed |
| source_* | mixed | Yes | Historical games, TOI, SATA, SOGA, GA, xGA, xSOGA rollup |
| projected_* | mixed | Yes | Projected games, TOI hours, SATA, SOGA, xGA, xSOGA rollup |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Projection confidence |
| status | string(32) | No | Projection status; default `draft` |
| projection_inputs | json | Yes | Builder inputs |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| projected_at | timestamp | Yes | Projection timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(projection_version, target_season_id, player_id)`
- FK: `toi_projection_id`
- Index: `(target_season_id, target_team_abbrev, position)`
- Index: `(source_season_id, target_season_id)`

---

## nhl_skater_defensive_chance_projection_buckets

**Organization-owned:** No
**Purpose:** Bucket-level skater defensive projection contributions, including retained named buckets and an optional Other tail bucket.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| skater_defensive_chance_projection_id | bigint | No | FK -> `nhl_skater_defensive_chance_projections.id` |
| source_profile_bucket_id | bigint | Yes | FK -> `nhl_skater_defensive_chance_profile_buckets.id` |
| projection_version / source_season_id / target_season_id | string | No | Version and season identifiers |
| player_id | integer | No | NHL skater id |
| source_team_* / target_team_* / position | mixed | Yes | Team and position context |
| matched_bucket_key | string(600) | No | Bucket key or Other tail key |
| fallback_level | unsigned small integer | No | Bucket specificity level; `100` is projection Other tail |
| bucket_dimensions | json | No | Bucket dimensions |
| shot_type_group / distance_group / angle_group / sequence_group | string(32) | Yes | Bucket labels |
| source_* | mixed | Yes | Historical bucket SATA, SOGA, GA, xGA, xSOGA, share |
| projected_* | mixed | Yes | Projected bucket SATA, SOGA, xGA, xSOGA, share |
| goal_probability_against | decimal(9,6) | Yes | Shrunk goal probability used for projection |
| shot_on_goal_probability_against | decimal(9,6) | Yes | Shrunk shot-on-goal probability used for projection |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Source profile confidence |
| projection_inputs | json | Yes | Builder inputs |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Retention and builder metadata |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(projection_version, target_season_id, player_id, matched_bucket_key)`
- FK: `skater_defensive_chance_projection_id`
- FK: `source_profile_bucket_id`
- Index: `(target_season_id, player_id, fallback_level)`
- Index: `(target_season_id, shot_type_group, distance_group, angle_group)`

---

## nhl_goalie_season_projections

**Organization-owned:** No
**Purpose:** Versioned goalie season performance projection rollups for future xGA, GA, GSAx, and xSOGA.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| projection_version / source_season_id / target_season_id | string | No | Version and season identifiers |
| goalie_workload_projection_version / toi_projection_version | string(80) | Yes | Input projection versions used to build goalie output |
| goalie_player_id | integer | No | NHL goalie id |
| source_team_* / target_team_* / position | mixed | Yes | Team and position context |
| source_* | mixed | Yes | Historical games, TOI, SATA, SOGA, GA, xGA, xSOGA, GSAx |
| projected_games / projected_starts / projected_relief_games | decimal(8,2) | Yes | Workload inputs carried into goalie performance projection |
| projected_toi_seconds / projected_toi_hours | unsigned integer / decimal(10,4) | Yes | Projected goalie TOI |
| projected_sata / projected_soga / projected_xga / projected_ga / projected_gsax / projected_xsoga | mixed | Yes | Projected chance/performance outputs from team defensive buckets and goalie skill |
| projected_ev_sata / projected_ev_soga / projected_ev_xga / projected_ev_ga / projected_ev_gsax / projected_ev_xsoga | mixed | Yes | EV split of projected chance/performance outputs |
| projected_pk_sata / projected_pk_soga / projected_pk_xga / projected_pk_ga / projected_pk_gsax / projected_pk_xsoga | mixed | Yes | PK split of projected chance/performance outputs |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Projection confidence |
| status | string(32) | No | Projection status; default `draft` |
| projection_inputs | json | Yes | Builder inputs |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| projected_at | timestamp | Yes | Projection timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(projection_version, target_season_id, goalie_player_id)`
- Index: `(target_season_id, target_team_abbrev)`
- Index: `(source_season_id, target_season_id)`

---

## nhl_goalie_workload_projections

**Organization-owned:** No
**Purpose:** Versioned goalie workload projection rows for starts, games played, relief appearances, TOI, and role.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| projection_version / source_season_id / target_season_id | string | No | Version and season identifiers |
| goalie_player_id | integer | No | NHL goalie id |
| source_team_* / target_team_* / position | mixed | Yes | Team and position context |
| source_role_bucket / target_role_bucket | string(32) | Yes | Workload role buckets |
| source_games / source_starts / source_relief_games | decimal(8,2) | Yes | Historical goalie workload split |
| source_toi_seconds | unsigned integer | Yes | Historical goalie TOI in seconds |
| source_sat_against / source_sog_against / source_goals_against | unsigned integer | No | Historical workload/performance context |
| source_xga / source_xsoga / source_gsax | decimal(10,4) | Yes | Historical expected-goalie context |
| projected_games / projected_starts / projected_relief_games | decimal(8,2) | Yes | Starts-first workload projection |
| projected_toi_seconds / projected_toi_hours | unsigned integer / decimal(10,4) | Yes | Projected goalie TOI |
| projected_sata / projected_soga / projected_xga / projected_ga / projected_gsax / projected_xsoga | mixed | Yes | Workload-scaled context retained for review, not full performance projection authority |
| age_adjustment_starts / role_adjustment_starts / contract_adjustment_starts / durability_adjustment_starts | decimal(8,2) | Yes | Workload adjustments in starts |
| contract_cap_hit / contract_aav | unsigned integer | Yes | Target-season contract commitment inputs |
| contract_years_remaining / team_contract_rank | unsigned small integer | Yes | Contract term and team-relative goalie rank |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Projection confidence |
| status | string(32) | No | Projection status; default `draft` |
| projection_inputs | json | Yes | Builder inputs |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| projected_at | timestamp | Yes | Projection timestamp |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(projection_version, target_season_id, goalie_player_id)`
- Index: `(target_season_id, target_team_abbrev)`
- Index: `(source_season_id, target_season_id)`

---

## nhl_goalie_projection_chance_buckets

**Organization-owned:** No
**Purpose:** Bucket-level goalie projection contributions and explanations.

### Columns

| Name | Type | Nullable | Notes |
| --- | --- | --- | --- |
| id | bigint | No | Primary key |
| goalie_season_projection_id | bigint | No | FK -> `nhl_goalie_season_projections.id` |
| source_profile_bucket_id | bigint | Yes | FK -> `nhl_goalie_chance_profile_buckets.id` |
| projection_version / source_season_id / target_season_id | string | No | Version and season identifiers |
| goalie_player_id | integer | No | NHL goalie id |
| source_team_* / target_team_* / position | mixed | Yes | Team and position context |
| projection_strength | string(8) | No | Projection split, currently `ev` or `pk` |
| matched_bucket_key | string(600) | No | Bucket key or Other tail key |
| fallback_level | unsigned small integer | No | Bucket specificity level |
| bucket_dimensions | json | No | Bucket dimensions |
| shot_type_group / distance_group / angle_group / sequence_group | string(32) | Yes | Bucket labels |
| source_* | mixed | Yes | Historical bucket SATA, SOGA, GA, xGA, xSOGA, GSAx, share |
| projected_* | mixed | Yes | Projected bucket SATA, SOGA, xGA, GA, GSAx, xSOGA, share |
| goal_probability_against | decimal(9,6) | Yes | Shrunk goal probability used for projection |
| shot_on_goal_probability_against | decimal(9,6) | Yes | Shrunk shot-on-goal probability used for projection |
| confidence_score / confidence_bucket | decimal(5,4) / string(24) | Yes | Source profile confidence |
| projection_inputs | json | Yes | Builder inputs |
| flags | json | Yes | Review flags |
| metadata | json | Yes | Builder metadata |
| created_at / updated_at | timestamp | Yes | Laravel timestamps |

### Keys & Indexes

- PK: `id`
- Unique: `(projection_version, target_season_id, goalie_player_id, projection_strength, matched_bucket_key)`
- FK: `goalie_season_projection_id`
- FK: `source_profile_bucket_id`
- Index: `(target_season_id, goalie_player_id, fallback_level)`
- Index: `(target_season_id, projection_strength, goalie_player_id)`
- Index: `(target_season_id, shot_type_group, distance_group, angle_group)`

---

## nhl_player_injury_observations

Append-only, provider-specific injury observations retained only when normalized meaning changes. Rows preserve player resolution, provider/fetch timestamps, availability, evidence, anticipated-return fields, source URL, and raw evidence.

## nhl_player_injuries

Current game-independent injury projection keyed by canonical player when resolved. Rows expose normalized availability/evidence, anticipated return, contributing sources, and first/last observation and seen timestamps.

## nhl_starting_goalie_observations

Append-only starting-goalie evidence keyed by game date, team, provider, and observation time. Rows may link an NHL game and canonical/NHL player while retaining unresolved provider names and raw evidence.

## admin_import_schedules

Opt-in scheduler settings keyed by `source_key + lane_key`. Each row stores global and lane enablement, the base-second interval, recurrence mode, optional local daily start time and IANA timezone, and last/next dispatch timestamps. Starting goalies use `today` and `future` lanes; injuries use `current`; anticipated lineups use `within_two_hours` and `outside_two_hours`.

## sources, source_scopes, source_metric_snapshots, source_engagement_snapshots

Cross-sport public publisher identities, provider account ids such as `sources.platform_user_id`, sport/league/team coverage, append-only mutable account metric snapshots, and append-only engagement snapshots for evidence URLs. `source_scopes.is_active` enables or disables discovery independently for each source-team relationship without deleting attribution or evidence history. These tables retain provenance and do not assign source trust.

## nhl_lineup_observations, nhl_lineup_observation_players

Immutable text-based anticipated-lineup evidence keyed by NHL game, canonical NHL team id, and post URL. Player rows repeat `team_id` and `team_abbrev` for direct inspection and retain normalized line slots, nullable reported `power_play_unit` and `penalty_kill_unit` values, and unresolved names alongside canonical player identifiers when resolution succeeds.

## nhl_current_lineups

Current game/team anticipated-lineup projection. Each row retains a representative observation for compatibility and records distinct-source corroboration and first/last observation times.

## nhl_current_lineup_components

Supporting observations for the current lineup's `forwards` and `defense` components. Multiple matching observations may support each component, while `is_representative` identifies the newest observation supplying the rendered group. This permits a complete current lineup to combine separately reported forward and defense groups without creating synthetic evidence.

## integration_api_usage_logs

Provider-neutral API usage ledger containing operation, request id, token counts, tool-call count, timestamp, and scoped metadata. NHL lineup discovery records stored-source timeline reads as `nhl_lineup_source_timeline` for operational and cost visibility, including returned posts and the related admin import run id when one exists. Historical rows may retain the retired `nhl_lineup_discovery` generic-search operation.

## Custom game predictions

Migration required:
`2026_10_19_000001_create_nhl_custom_game_prediction_tables.php`.
This is the separate game-level prediction pathway; it does not reuse SAT engine,
stack, or player-evaluation records.

- `nhl_custom_game_prediction_runs` freezes the run name, algorithm version,
  season, optional source model run, definition JSON, lifecycle status, progress
  counts, creator and terminal error.
- `nhl_custom_game_predictions` stores one game per run, the pregame cutoff and
  both team-context references, predicted home/away/total goals, both win
  probabilities, separate confidence and confidence-input JSON, recommendation,
  and later final goals/winner comparison. Run/game is unique.
- `nhl_custom_game_prediction_teams` stores one row per participating team with
  venue, lineup and goalie identity, frozen own-team and opponent-team Train,
  L5/L10/L20/LSeason inputs kept separately, EV/PP/PK goal
  projections, SAT/SOG/shooting, PP opportunities/success, EV/PP/PK TOI, and
  corresponding available actual team results including strength TOI. Prediction/team is unique.
- `nhl_custom_game_prediction_player_inputs` stores one row per selected player
  under that player's team prediction and links it to the opposing team's
  prediction row. Its `inputs` JSON freezes the player's
  individual Train/L5/L10/L20/LSeason metrics, opponent-facing metrics and
  bucket evidence with source counts, exposure, source cutoff and missingness.
  Separate `prediction` and `actual` JSON retain player bucket outputs and
  measured results. Both lineups are stored, so opponent players' own histories
  remain separate rows under the linked opposing team and are not confused with
  a player's history against that opponent.
- `nhl_pregame_context_runs.model_run_id` and the same key on team/player
  contexts scope each model's snapshots to its own Train and Test seasons.
  Model-owned unique keys include model, game, entity, and context version.
- Pregame run and run-game lifecycle values are stored in their existing string
  status/state fields. Pausing preserves the run for resumption; stopping marks
  unfinished game work stopped and leaves completed context rows intact.
- `nhl_team_game_pregame_contexts` keeps each team's metrics in `metrics`,
  schedule evidence in `schedule_metrics`, and head-to-head windows in
  `opponent_metrics`. Player rows keep their own and opponent-only windows
  separate and reference their same-model, same-game team context through
  `team_context_id`.
- `nhl_team_game_pregame_context_metrics` and
  `nhl_player_game_pregame_context_metrics` store explicit metric, window,
  strength, and measure rows, including sample games, exposure, league average,
  signed and absolute differences, percentage difference, and league rank and
  population. Results-based comparisons use freshly aggregated peer results strictly
  before the target cutoff; team and player populations remain separate. Missing source or comparison evidence remains
  null, not zero.
- `nhl_pregame_context_run_days` tracks per-date context and league-average
  states, counts, attempts, timestamps, and errors for bounded day batches.
  The older three-stage pipeline uses `comparison_state`, `comparison_started_at`, and
  `comparison_completed_at`. League-first builds use two stages: averages first,
  then context including rankings and deltas. Comparison columns remain for compatibility.
- `nhl_pregame_context_league_averages` stores each distinct run/date/cutoff,
  entity type, metric, window, and strength baseline with its population size.
  Team and player normalized metric rows reference the corresponding average
  through nullable `league_average_id`; existing inline comparison fields remain
  available for compatibility.
- `nhl_pregame_context_league_peers` stores transient numeric peer values and precomputed competition ranks keyed by
  league-average group and entity identity, with an index for greater-value rank
  lookups. The league stage writes these with the shared averages; context reads
  them without recomputing league histories. Values are removed after all games
  for the owning date commit comparisons; shared average rows remain.
- Run-day `league_cursor` checkpoints completed cutoff/entity populations and
  `league_entity_cursor` checkpoints entity pages within the current population.
  League/context claim tokens and expiry timestamps fence individual deliveries;
  abandoned claims can be reassigned without resetting committed game or league work.
  Run-game `snapshot_completed_at` and `comparisons_completed_at` separate durable
  snapshot and comparison completion. Day and game work durations retain context
  and comparison seconds; days also retain league seconds. New schema columns
  have empty/default values and the migration performs no historical aggregation.
- The PostgreSQL `ix_nhl_saf_pregame_shooter` partial covering index supports
  shooter/game historical shot reads. Its migration builds the index concurrently;
  it does not change source shot facts or rebuild context snapshots.
- Context windows include the model's Train seasons, last game, L5/L10/L20,
  LSeason, opponent L5/L10, and supported schedule/current-season windows.
  Team L5/L10/L20/LSeason and head-to-head windows include available goals,
  SAT/Corsi, SOG/SAT, shooting, saves, PDO, and win-rate measures. Schedule JSON
  distinguishes third/fourth-in-seven and B2B-fourth-in-seven from travel
  distance and days on the current road trip. Pregame schedule metrics include
  `days_rest` and `opponent_days_rest`: full calendar days between games, with
  zero for back-to-backs and null when prior completed-game history is missing.
- Rerunning Build Pregame for a model updates its existing model/game/entity/
  version rows and metric values in place. Bounded batch transactions keep
  context and normalized metric writes together; obsolete player rows for that
  same model/game/version are removed.
- New model-initiated builds use `results_league_v3`. League averages aggregate
  raw results without requiring context rows; each context job waits for its date’s
  averages and attaches ranks and deltas before completion. Existing batched runs
  upgrade only when fully paused and resumed, retaining completed snapshots and
  game rows while refreshing day progress and comparisons. Older unmarked runs
  keep their per-game pipeline. The v3 migration adds peer references and checkpoints without changing previously applied migrations.
- Deleting a custom run cascades only through its prediction, team, and player
  input rows. Shared NHL facts, pregame contexts, engines and evaluations remain.

**End of DB_SCHEMA**


## Live PBP reconciliation

Migration `2026_10_28_000001_create_nhl_pbp_reconciliation_records.php` adds nullable `play_by_plays.withdrawn_at`, game-keyed `nhl_pbp_processing_states` checkpoints (pending/processed versions, newest payload, model provenance, metrics and errors), and game/event/version-keyed `nhl_pbp_event_revisions` preserving correction evidence. There is no historical data backfill. Withdrawn events remain stored but are excluded from active analytical reads.


## nhl_schedule_snapshots

**Organization-owned:** No
**Purpose:** Durable prepared display data for Tools Schedule. Source games remain
in `nhl_games`; these rows can be rebuilt without reimporting source results.
**Migration:** `2026_11_16_210000_create_nhl_schedule_snapshots_table`.

| Column | Type | Nullable | Notes |
| --- | --- | --- | --- |
| snapshot_key | varchar(80) | No | Primary key; key formats are canonical in ENUMS.md |
| season_id | varchar(8) | No | Indexed season scope |
| payload | JSON | No | Pre-rendered week rows or team off-night counts; no player facts |
| built_at | timestamp with timezone | No | Last successful publication time |

Whole replacements publish in one transaction. Empty migration; no historical
copy or rebuild runs inside it. No source-game foreign keys are introduced.

## webhook_subscriptions

**Global:** Yes; partner API-client configuration, not organization/tenant data.
**Migration:** `2026_11_25_000001_create_webhook_subscriptions_table.php`.

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint | Primary key |
| api_client_id | bigint | Foreign key to api_clients; deleting the client cascades configuration deletion |
| name | varchar(120) | Human-readable subscription label |
| receiving_url | text | Validated HTTPS endpoint; saving does not contact it |
| events | JSON | Selected event vocabulary is defined in ENUMS.md |
| is_enabled | boolean | Indexed; false by default; configuration only |
| signing_secret | text | Server-generated secret encrypted by the model cast; excluded from ordinary serialization |
| created_at / updated_at | timestamp | Configuration timestamps |

This migration creates empty subscription storage. Revision notification history
is stored separately in `webhook_deliveries`.

## webhook_deliveries

**Global:** Yes; subscriber-owned operational prediction notifications.
**Migration:** `2026_11_26_000001_create_webhook_deliveries_table.php`.

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint | Primary key |
| event_id | uuid | Unique stable HTTP delivery identity across retries |
| webhook_subscription_id | bigint | Subscription FK; cascade delete |
| prediction_revision_id | bigint | Immutable prediction revision FK; cascade delete |
| event / transport / status | varchar | Canonical vocabulary in ENUMS.md |
| destination | text | Encrypted receiving URL snapshot, hidden from serialization |
| payload | JSON | Whitelisted public prediction event, hidden from model serialization |
| attempts | smallint | Attempt count, default zero |
| http_status | smallint nullable | Last HTTP response status |
| last_error | varchar(250) nullable | Safe fixed diagnostic, no provider exception or token |
| remote_message_id | varchar(40) nullable | Discord-confirmed message identity |
| claim_token | uuid nullable | Completion fencing token, hidden from serialization |
| claim_expires_at | timestamp nullable | Abandoned-claim recovery boundary |
| next_attempt_at / queued_at | timestamp nullable | Retry due time and queue handoff |
| last_attempt_at / delivered_at | timestamp nullable | Observed delivery lifecycle |
| created_at / updated_at | timestamp | Outbox timestamps |

Unique `(webhook_subscription_id, prediction_revision_id, event)` prevents duplicate
staging. `(status, next_attempt_at)` indexes due delivery selection. This migration
creates empty storage; it does not backfill historical notifications.

## nhl_pregame_workstream_goals

**Scope:** Explicitly enrolled historical SAT pilot maintenance; model-owned operational data.
**Migration:** `2026_11_26_000001_create_nhl_pregame_workstream_goals.php`.

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint | Primary key |
| model_run_id | bigint | Model FK; cascade delete |
| area | varchar(24) | Concern key; vocabulary in ENUMS.md |
| worker_limit | unsigned smallint | Live task allocation, default one |
| run_id | bigint nullable | Current maintenance run FK; null on run deletion |
| context_version | varchar(40) | Statistical definition version |
| scope_hash | varchar(64) nullable | Model Train/Test/version definition fingerprint |
| status | varchar(24) | Goal lifecycle; vocabulary in ENUMS.md |
| generation | unsigned bigint | Source invalidation counter, default zero |
| dirty_from | timestamp nullable | Earliest invalidated historical source cutoff |
| checked_at | timestamp nullable | Last task-based reconciliation |
| last_error | text nullable | Visible source or assessment failure |
| created_at / updated_at | timestamp | Operational timestamps |

Unique `(model_run_id, area)` prevents duplicate maintenance goals. Migration
creates empty storage; viewing the workspace does not enrol a model or dispatch
work. Statistical snapshots and production model ownership remain unchanged.

## nhl_pregame_workstream_tasks

**Scope:** Bounded game/date work for an enrolled goal and existing maintenance run.
**Migration:** `2026_11_26_000002_create_nhl_pregame_workstream_tasks.php`.

| Column | Type | Notes |
| --- | --- | --- |
| id | bigint | Primary key |
| goal_id / run_id / run_day_id | bigint | Goal/run/day FKs; cascade delete |
| nhl_game_id | unsigned integer nullable | NHL game identity for game tasks; date tasks leave null |
| unit_key | varchar(48) | Stable game/date/cleanup identity within the goal/run |
| kind / state | varchar(24) | Canonical task vocabulary in ENUMS.md |
| cursor | unsigned bigint | Committed player-page checkpoint, default zero |
| completed_units | unsigned integer | Committed entity count, default zero |
| total_units | unsigned integer nullable | Measured entity denominator when available |
| attempts | unsigned smallint | Delivery budget at the current checkpoint |
| claim_token | uuid nullable | Internal execution fence, never exposed to the UI |
| lease_expires_at | timestamp nullable | Queued or executing lease boundary |
| started_at / completed_at | timestamp nullable | Observed page start and terminal task completion |
| server | varchar nullable | Executing host identity |
| worker_pid | unsigned integer nullable | Executing process identity |
| last_error | text nullable | Specific source, dependency or execution error |
| created_at / updated_at | timestamp | Operational timestamps |

Unique `(run_id, goal_id, unit_key)` makes seeding replay-safe. Indexes support
goal/state claims, run/game dependency reads and expired-lease recovery.
League and comparison cursors remain in existing run-day/run-game storage;
this table does not duplicate statistical metrics or league peer values.

## Pregame dependency manifests

`nhl_pregame_dependency_manifests` is additive metadata owned by
`2026_12_03_000002_create_nhl_pregame_dependency_manifests_table.php`.
Each unique manifest identifies a context entity or league population, source
model/run, target game/date, statistical cutoff, Train-definition hash and
calculation signature. `source_game_ids` stores distinct historical game IDs;
`windows` stores positions into that dictionary, and `calculated_windows` retains
the calculation time for each independently written window. League population
manifests retain contributing `entity_ids`. `calculated_at`, `is_stale`
and timestamps describe evidence, not prediction status or new
statistical values. PostgreSQL indexes the source dictionary with GIN for exact
reverse dependency lookup. Existing context/result tables remain authoritative.

## Community notification configuration

Migration authority: `2026_12_18_000001_create_community_notification_configuration_tables.php`.

`community_webhook_destinations` stores a community-owned name, encrypted
`receiving_url`, connected `discord_server_id`, `channel_id`, `channel_name` and
timestamps. Organization deletion cascades; removing a connected Discord server
nulls its reference while retaining destination configuration. The receiving URL
is write-only in the management interface; inventory exposes its hostname only.
It is not a global `webhook_subscriptions` record and has no API-client association.

`community_notification_configs` stores organization ownership, name, `report_key`,
`time_window`, nullable `rolling_days`, `aggregation`, `entity`, `rookie_status`,
`position`, `frequency`, JSON `weekdays`, local `delivery_time`, IANA `timezone`,
`delivery_method`, server/channel identity and name, nullable
`webhook_destination_id`, and timestamps. Organization/name indexes support the
inventory. Webhook references restrict destination deletion; deleting a report
configuration retains the reusable destination. Removing a connected server
nulls the server reference. Enum-like values are defined in `docs/ENUMS.md`.

These tables store intent only. They contain no delivery claims, queued jobs,
execution history or generated statistical results.

Migration `2026_12_18_000002_make_community_webhook_channels_nullable.php` makes
`channel_id` and `channel_name` nullable in both tables without changing existing
rows. New webhook destinations need no Discord metadata; saving webhook report
configurations clears server/channel fields. Bot configurations still require
validated server/channel evidence. Rollback refuses to impose NOT NULL while
channel-free rows exist, preserving saved configurations without invented values.

## Community manual notification deliveries

Migration `2026_12_18_000003_create_community_notification_deliveries_table.php`
adds `community_notification_deliveries`: organization ownership, nullable
`notification_id` (retained history after configuration deletion), unique UUID
`request_id`, status, JSON configuration snapshot, encrypted destination,
nullable JSON report, HTTP status, remote message ID, safe last error, expiry,
sent-at and timestamps. `(notification_id,id)` supports latest-attempt reads.
Organizations cascade-delete their attempts. Status responses omit snapshots,
destination URLs, generated report bodies and remote message identities.
This is separate from partner prediction `webhook_deliveries`; saved community
configuration and schedule mutations do not create attempts.

## Public roster short aliases

Migration `2026_12_23_000001_add_shortcodes_to_platform_team_roster_share_links.php`
adds nullable `shortcode_hash` (64-character SHA-256 digest, unique index
`uq_roster_share_shortcode_hash`) and nullable encrypted `encrypted_shortcode`
text to `platform_team_roster_share_links`. Both identify an additional alias of
the existing record, rather than another share link or permission grant.

The migration backfills twelve-character random alphanumeric aliases in bounded
chunks, retaining all original long-token hashes/ciphertext, ownership, validity,
access counters and timestamps. New model creations assign aliases using the
same existing application encryption mechanism. Raw shortcodes are never stored
as plaintext. Rollback drops only the alias columns/index; long-token storage
and share records remain intact. Migrations remain the schema authority.


## League GM interests

Migration `2026_12_23_000002_create_league_gm_interests_table.php` creates
`league_gm_interests` with an ID, required league/team/user foreign keys,
nullable originating share-link reference, status, private notes, nullable
managing user reference, requested/withdrawn timestamps and ordinary timestamps.
The unique `(league_id, platform_team_id, user_id)` constraint prevents duplicate
interest records across share links. A league/withdrawal/request-date index
supports the private inventory. League, team and applicant deletion cascade;
originating share-link and managing-user deletion null their references.
Status semantics are canonical in ENUMS.md. No ownership or membership table is
changed. Migrations remain the schema authority.


## Community recruiting and manual vacancies (2026-12-23)

Source: `2026_12_23_000003_add_community_waitlists_and_team_vacancies.php`.
Migrations remain authoritative.

- `platform_team_roster_share_links.organization_id`: nullable source-community
  FK, null on community deletion. Historical links are backfilled only for
  unambiguous internal league ownership.
- `community_waitlist_links`: one published invitation per community, unique
  SHA-256 token hash, encrypted token and enabled flag.
- `community_waitlist_entries`: unique community/Discord identity, optional DIQ
  user FK, display identity/avatar, tracking status, private notes, joined and
  left timestamps. Indexed for community membership/date inventory.
- `community_team_vacancies`: unique community/internal-league/platform-team
  tuple, explicit is_vacant false by default and nullable manager updater FK.
- `community_recruiting_actions`: unique request UUID, owning community,
  optional candidate and actor FKs, target Discord identity, kind/status,
  JSON desired payload and confirmed progress/result, safe error, timestamps;
  indexed by community/candidate/id for latest status reads.

Community-owned rows cascade on deletion; optional user/actor/candidate
references null on deletion. Active historical team requests are copied into
community pools only where their source community and Discord identity can be
resolved; original request records remain intact. No Discord calls or queue
admission occur in this migration. Membership does not grant organization access.


## DIQ bot management operational records

Migration: `2026_12_24_000001_add_diq_bot_management_tables.php`.
Migrations remain the schema authority; these are global admin operational
records, not community membership or permission grants.

- `diq_bots`: unique runtime key, name/type, latest heartbeat/runtime JSON and
  actual worker configuration observation/time. Initially one DIQ identity.
- `diq_bot_connections`: unique bot/guild identity, saved state, nullable
  installation observation, observed permissions, feature configuration and
  checked timestamp. Existing connected guilds are copied without remote calls.
- `diq_bot_exchanges`: bot, unique source event identity, hashed conversation
  grouping, optional guild/channel/actor identities, kind/direction/status,
  encrypted transcript content, command, duration, source and timestamps.
  Indexed for bounded bot/date, guild, actor, command and conversation reads.
- `diq_bot_controls`: unique request UUID, bot/optional connection/actor,
  action, parameter hash, status, safe error/result and timestamps. Actor and
  connection deletion null their references; bot deletion cascades operational
  rows only. No cleanup job or retention deletion is introduced.


## Automation control centre operational records

Source of truth: `database/migrations/2026_12_28_000001_create_automation_control_centre_tables.php`.

- `automation_runners`: keyed app/Horizon host identity and latest observed heartbeat.
- `automation_commands`: stable owner/name/enabled catalogue identity and current version number.
- `automation_command_versions`: unique command/version pair, encrypted immutable definition and editing actor.
- `automation_bindings`: unique optional slash name, command relationship, guild/channel/role allowlists, enablement, owned Discord registration ID, registration error and retirement timestamp. Retired rows preserve remote cleanup ownership.
- `automation_executions`: unique request identity; frozen command/version/actor/server/target/entry point and Discord identity; normalized inputs and resource scope; status, approval actor/time, cancellation request, bounded redacted process output/error, exit code, progress timestamps and control actor/inspection history.

These tables do not change `discord_commands`, community memberships or domain
job tables. The dedicated `automation` queue connection uses the existing jobs
table with server-specific queues. Enum authority remains `docs/ENUMS.md`;
authorization and recovery rules remain in
`docs/architecture/application/AutomationControlCentre.yaml`.

## NHL research fact registry

Source of truth:
`database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php`.
These are global NHL sports tables, not tenant or partner-owned records.

- `nhl_research_fact_scopes`: unique NHL game/producer, generation fence,
  committed change sequence, latest assessment status/hash/time, last complete
  assessment time, last accepted evidence cutoff/source/rule version and safe
  error code. The game reference restricts deletion of a referenced game.
- `nhl_research_facts`: unique scope/logical key and globally unique opaque fact
  ID, immutable kind/canonical NHL subject identity and latest revision number.
  Source/rule versions and changing values do not form its logical identity.
- `nhl_research_fact_revisions`: append-only public evidence and provenance,
  state/transition/reason and recorded timestamp. Unique fact/revision and
  scope/change-sequence pairs support stable snapshots and ordered changes.
  Foreign keys restrict accidental deletion of referenced scope/fact records.

No existing prediction, pregame, webhook or user table is changed. There is no
backfill, pruning or producer activation in this migration. Lifecycle authority
is `docs/architecture/stats/NhlResearchFacts.yaml`; runtime vocabulary remains
in `docs/ENUMS.md`.

## Durable prediction inputs

Migration authority:
`database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php`.
These empty global NHL tables are additive; no backfill or reader cutover is
performed by migration.

- `nhl_prepared_prediction_sources`: canonical NHL game primary key, durable
  source revision and mutation timestamp. The additive migration
  `2026_12_30_000001_add_prepared_source_publication_state.php` adds nullable
  semantic `content_hash` and fitting-only `fit_hash`, indexed nullable
  `pending_token`, and `published_at`. Repair notifications retain the published
  revision; only verified changed content replaces it. No existing source rows
  are backfilled or certified by the migration.
- `nhl_prepared_prediction_builds`: nullable model reference (model deletion
  detaches it), optional target game/reference build, statistical/source identity,
  frozen cutoff/season, status/staleness, phase/cursor/optional total, transactional
  claim/lease fields, checkpoint path manifest, metadata/error and publication
  timestamps. Scope/source identity is unique. Self-reference restricts accidental
  deletion of a reference still used by another build. Finished `engine` builds reference
  their chronological population and store lineup/context identities in metadata;
  no additional table or column is required for final-input assembly.
- `nhl_prepared_prediction_components`: content hash primary key, JSON part,
  encoded byte count and creation timestamp. No TTL or cache dependency.
- `nhl_prepared_prediction_links`: build ownership, logical role/hashed slot,
  optional canonical entity and source-game IDs, historical boundary, ordered
  part number, readiness flag and restricted component reference. Build/role/
  slot/part is unique. Published manifests also retain immutable link identities;
  there is no general build/component retention or deletion job. The `engine_template`
  and per-player `engine_player` roles reuse this storage and content sharing.

Migration `2026_12_30_000002_add_prepared_prediction_component_hash_index.php`
adds `nhl_prepared_component_hash_lookup` on the links table's `component_hash`.
PostgreSQL builds this lookup concurrently; it accelerates reverse ownership and
foreign-key checks without rewriting component data or changing existing keys.

Checkpoint replacement may delete only obsolete unreferenced temporary parts.
Immutable source/history references survive cache clears and model detachment.
Architecture authority is `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`;
runtime vocabulary belongs in `docs/ENUMS.md`. Migration execution is required
before using the new controls; existing readers remain the default.
