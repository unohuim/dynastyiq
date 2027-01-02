# DynastyIQ API Usage Guide

## Pregame-owned prediction inputs

Operational predictions read finished Pregame inputs maintained under
`docs/architecture/stats/NhlPreparedPredictionInputs.yaml`. It introduces no new
partner request parameters, permissions or response fields. Existing successful
saved predictions still return immediately, with their original revision ID,
prediction timestamp, public confidence and frozen analysis. Preparation controls,
build IDs and research comparison evidence are admin-only. Missing inputs request
urgent Pregame work and expose the existing queued/pregame status while waiting;
the prediction engine does not aggregate historical inputs. Publication resumes the
game independently. This does not rewrite saved predictions or activate Props detectors.


## Gner8 Props project status

The [Gner8 Props living blueprint](../planning/diq-props.md) records the DIQ
capability audit, shared PROP-001–PROP-010 identifiers and proposed D0–D5 work.
Its shared draft fixtures are distinct from the implemented D1 SOG history
contract below. That endpoint does not add player prop probabilities. Deployment
and consumer acceptance are tracked separately in the blueprint.

### SOG requested-line history · PROP-002 / PROP-009

**GET `/api/nhl-prop-history`** · Bearer token with `nhl-stats:read` ·
Response contract `nhl-prop-history.v1`.

Use this for individual official results and line comparisons. The existing
`/api/nhl-season-stats` provides aggregate statistics; `/api/nhl-game-predictions`
provides saved forecasts. This research endpoint also attaches a separately
labelled saved SOG estimate when available; it does not calculate forecasts or
return a model probability. Historical hit rate is not a forecast probability.

Pass the following structure as query parameters (arrays use the usual bracket
notation). This is an illustrative request, not a production game/player claim:

```json
{
  "nhl_game_id": 2026020900,
  "as_of": "2026-12-10T12:00:00Z",
  "windows": [5],
  "selections": [{
    "selection_id": "s1",
    "subject_type": "player",
    "nhl_player_id": 8499999,
    "market_key": "player_shots_on_goal",
    "unit": "shots_on_goal",
    "selection_key": "over",
    "line": 3.5,
    "period_key": "full_game",
    "includes_overtime": true,
    "includes_shootout": false,
    "participation_rule": "played"
  }]
}
```

Laravel consumers may pass this array to
`Http::withToken($token)->get($baseUrl.'/api/nhl-prop-history', $parameters)`.
Do not put the bearer token in the query string. Every selection must provide
its complete supported terms. The selection ID correlates one request row with
its response and must be unique within the batch. Multiple lines for the same
player reuse the same stored history.

| Input | Supported behavior |
| --- | --- |
| `nhl_game_id` | Required positive NHL ID for a stored regular-season target game. |
| `as_of` | Optional timestamp with explicit timezone, no later than the request clock; default now. Clamped to target start when known. |
| `windows` | Optional distinct subset of 5, 10, 20; defaults to all three; returned in ascending window order. |
| `selections` | 1–20 selections for the one target game. |
| `selection_id` | Unique 1–64 character ID using letters, digits, period, underscore, colon or hyphen. |
| `nhl_player_id` | Canonical positive NHL player ID; unknown players return per-selection unavailability. |
| `subject_type` / `unit` | Required `player` / `shots_on_goal`; no implicit conversion from attempts or another subject type. |
| `line` | Numeric 0–1000, at most two decimal places; scientific notation is rejected. |
| Market and scope | Skater SOG only, over/under, full game including overtime and excluding shootouts, conditional on playing. Unsupported terms return 422. |

History uses current stored official boxscores across regular seasons, in prior
final games only. Both the target calendar day and the effective cutoff's
calendar day are excluded in `America/New_York`; this conservatively avoids
using same-day results whose completion-at-cutoff cannot be proven. A future
target cannot admit future results. Postponed, cancelled, live, preseason and
playoff games are outside this initial history scope.

`as_of` restricts eligible game dates. It **does not reconstruct facts as they
were known historically**: later official corrections are reflected, and the
response explicitly identifies its current-stored-facts source policy. This is
not a frozen prediction revision or an archival backtest input snapshot.

History portion of a response with only two stored eligible appearances
(fictional values; the additive `projection` block is documented below):

```json
{
  "contract_version": "nhl-prop-history.v1",
  "nhl_game_id": 2026020900,
  "generated_at": "2026-12-10T12:00:00+00:00",
  "as_of": "2026-12-10T12:00:00+00:00",
  "history_cutoff_date_exclusive": "2026-12-10",
  "history_timezone": "America/New_York",
  "history_scope": "cross_season_regular_season",
  "source_policy": "current_stored_facts_with_saved_quality_checks",
  "latest_included_game_date": "2026-12-09",
  "results": [{
    "selection": {
      "selection_id": "s1", "subject_type": "player", "nhl_player_id": 8499999,
      "market_key": "player_shots_on_goal", "unit": "shots_on_goal", "selection_key": "over", "line": 3.5,
      "period_key": "full_game", "includes_overtime": true,
      "includes_shootout": false, "participation_rule": "played"
    },
    "player_name": "Example Skater",
    "status": "available",
    "reason": null,
    "history_basis": "requested_line",
    "windows": [{
      "window": 5, "eligible_games": 2, "window_shortfall": 3,
      "games": [{
        "nhl_game_id": 2026020801, "game_date": "2026-12-07", "season_id": "20262027",
        "nhl_team_id": 2, "opponent_nhl_team_id": 1, "venue": "away",
        "value": 2, "unit": "shots_on_goal", "grade": "miss", "reason": null,
        "source_updated_at": "2026-12-08T03:00:00+00:00",
        "source_checked_at": "2026-12-08T04:00:00+00:00"
      }, {
        "nhl_game_id": 2026020802, "game_date": "2026-12-09", "season_id": "20262027",
        "nhl_team_id": 2, "opponent_nhl_team_id": 1, "venue": "away",
        "value": 4, "unit": "shots_on_goal", "grade": "hit", "reason": null,
        "source_updated_at": "2026-12-10T03:00:00+00:00",
        "source_checked_at": "2026-12-10T04:00:00+00:00"
      }],
      "hits": 1, "misses": 1, "pushes": 0, "unavailable": 0, "voids": 0,
      "graded": 2, "hit_rate": 0.5
    }],
    "streak": {"grade": "hit", "length": 1, "complete": true, "end_reason": "miss"},
    "non_appearances_skipped": 0,
    "history_truncated": false
  }]
}
```

Important interpretation:

- `games` is oldest first within each recent window. Historical team/opponent
  and venue belong to that game, not the player's current team.
- A complete, passing prepared Tier 1 boxscore check must be at least as recent
  as the stored official player row before its value is graded. Missing, failed,
  unchecked or stale checks yield `value=null`, `grade=unavailable` and a reason.
  This read does not run checkers or repairs. A correction awaits renewed source
  confirmation rather than being silently treated as a verified zero.
- Confirmed zero-TOI non-appearances are skipped, counted separately and do not
  occupy windows or end streaks. Unknown exposure is unavailable. A known game
  summary with a missing official row retains an unavailable slot. A completely
  absent participant record cannot establish participation or a DNP; the API
  does not certify missing historical participant coverage.
- `eligible_games` counts selected appearance-evidence slots, including
  unavailable slots; `window_shortfall` is the difference from the requested
  count, not proof of missing ingestion. Inspect `graded` and `unavailable`.
- Equality on a whole-number line is a push on either side. Hit rate is
  `hits / (hits + misses)`; no graded results means null. Pushes and unknowns
  stay distinct from misses. `voids=0` in this historical played-only scope;
  personal wager settlement belongs to Gner8.
- `streak` scans beyond L20. Pushes/unavailable appearances end the current
  confirmed run. If every stored preceding result matches, `complete=false`
  marks a lower bound at `stored_history_boundary`, not a certified career start.
- The shared scan is capped at 10,000 participant rows per batch before DNP
  exclusion. `history_truncated=true` signals this conservatively for the batch.
  Split a batch if necessary; no response claims an exact streak beyond the cap.
- `latest_included_game_date` is only the newest stored candidate date, including
  potentially unavailable rows. It is not a complete-results-through certificate.
- Result `status` describes the requested recent windows: available, partial or
  unavailable. No history and unsupported subjects return empty windows with
  reasons; they do not fail the otherwise valid batch. Missing history never
  becomes a zero hit rate or a model probability.
- HTTP 401/403 enforce the existing partner scope. Unknown target game is 404;
  invalid terms/limits or unsupported target competition are 422. A successful
  partial batch is 200. HTTP responses are private/no-store. Existing API-client
  last-use telemetry remains in place; no research/prediction/source records
  are written and no provider requests or jobs are dispatched.

Other statistics, goalies, closing-line history, period/regulation-only scopes,
player probabilities, discovery feeds and fact-change delivery remain separate
work in the [living blueprint](../planning/diq-props.md). Do not assume the shared
draft's broader D1–D5 checklist is delivered by this first SOG vertical.

### Saved SOG projections attached to research · PROP-006 / D4

Each history result now includes `projection`, independently of its history
status. The request and `nhl-prop-history.v1` contract version are unchanged.
Clients may use available history without a projection, or an available saved
projection without historical windows. This is an additive read of existing
published forecasts, not a new model or a probability calculation.

One successful saved revision is selected for the entire batch: latest revision
ID for the target game with `predicted_at` at or before the effective `as_of`.
This matches the prediction API's latest-successful ordering, including saved
variants; it does not splice players from different runs. If target start is
unknown, selection is further limited to before the target's NHL calendar day.
Newer unavailable attempts do not hide an eligible prior successful revision.
No revision after the cutoff is returned, and a missing player in the selected
revision is not filled from another revision.

Available example (fictional IDs and values):

```json
{
  "projection": {
    "available": true,
    "reason": null,
    "prediction_revision_id": 42,
    "predicted_at": "2026-12-10T11:00:00+00:00",
    "model": {"sat_model_run_id": 7, "algorithm_version": "custom_ev_pp_pk_v6"},
    "expected_count": 3.2,
    "unit": "shots_on_goal",
    "period_key": "regulation",
    "includes_overtime": false,
    "includes_shootout": false,
    "matches_requested_scope": false,
    "scope_reason": "regulation_projection_for_full_game_request",
    "probability": null,
    "probability_reason": "not_modeled",
    "lineup_context": {
      "side": "away", "team_abbrev": "BUF",
      "source": "saved_lineup", "lineup_source": "manual_submission",
      "nhl_player_ids": [8499999], "line_key": "F1", "pp_unit": 1, "pk_unit": null
    },
    "context": {
      "prediction_cutoff_at": "2026-12-10T10:00:00Z",
      "context_cutoff_at": "2026-12-09T22:00:00Z",
      "context_version": "example-context",
      "context_source_date": "2026-12-09"
    }
  }
}
```

Only the saved `custom_ev_pp_pk_v6` SOG scope is audited here. Its mean is
**regulation only**, while the requested history terms include overtime.
`available=true` means that estimate can be displayed with its scope, not that
it matches the offered full-game market. `matches_requested_scope=false` and
null probability prevent treating the count as an exact-term probability.
Do not convert it using a hit rate or an assumed count distribution. Earlier or
unknown algorithms remain unavailable until their scope is explicitly audited.

The saved projection roster proves player identity. If a saved lineup is present,
the player must occur exactly once in it and its game identity must agree. All
line assignments, model identity, context dates and team labels come from that
revision; current lineups and current team membership are not fetched or applied.
`nhl_player_ids` is the saved lineup's membership, not a fresh authoritative
roster. This read does not claim that old lineup assumptions are still current.

An older revision with no saved lineup assignments may retain a valid mean,
using `lineup_context.source=saved_projection_roster`; missing line and unit
assignments remain null. Missing historical context remains null. If a saved
player-context block explicitly identifies another game or revision, its cutoff
dates are withheld. History continues to use current corrected official facts,
with its own source timestamps; it is not relabelled as the forecast's snapshot.

When no eligible saved prediction exists, the projection is unavailable with
`reason=saved_prediction_not_found`, null estimate, revision and model. Missing
player means, contradictory identities, unaudited scope and malformed optional
payloads produce their documented per-result reasons instead of blocking history.
Scope fields remain null when no usable audited estimate exists. Numeric zero
is preserved as a valid estimate. Full reason values are canonical in
[ENUMS](../ENUMS.md#saved-sog-projection-attachment).

This read selects raw published evidence once and whitelists public fields.
It does not call prediction restoration/preparation, import a source, refresh a
lineup, backfill context or write a revision. Private coefficients, confidence
breakdowns and bucket evidence are omitted. Missing data does not queue work.

### Optional player opportunity and shot trends · PROP-003

Use the existing authenticated facts endpoint:

```http
GET /api/nhl-research-facts?nhl_game_id=2026020800&producer=player_trends
Authorization: Bearer <nhl-stats:read token>
```

Version `player_trends_v1` publishes stable keys `player:{nhl_id}:usage`,
`player:{nhl_id}:shots`, and `player:{nhl_id}:deployment`; kinds are
`player_usage_trend`, `player_shots_trend`, and `player_deployment_trend`.
Facts identify the player, actual team, source cutoff, baseline components and
recent sample. Only source-confirmed families publish. A partial assessment is
not proof that omitted players or families have no trend. Use the existing
change feed for corrections and withdrawals.

Comparisons use recent 5/10/20 **team-game** windows. Baselines use the previous
three seasons through team GP21, an equal historical/first-21 blend through
GP42, first42 through GP63, and first63 afterward. Historical rates pool counts
and exposure; the second-quarter blend combines component rates. Missing
required components yield null rather than a substitute baseline.

EV/PP TOI per appearance uses `seconds_per_game`; shares use `percent` on a
0–100 scale. SAT/60 uses `shot_attempts_per_60`; SOG/60 uses
`shots_on_goal_per_60`. Signed relative changes are percentages; share changes
also include percentage-point differences. Zero baseline gives no relative
percentage. Samples include appearances, counts and exposure seconds. Deployment
reports played partners and native units; it does not claim better linemates,
a confirmed future lineup, or adjusted player strength.

Each family adds `findings_version: "player_trend_findings_v1"` and a
`findings` array. Findings describe direction only; there is no materiality,
hot/cold, significance or predictive threshold. Equal values are explicitly
`unchanged`. Missing required values, appearances or source proof produce no
finding for that comparison, not an inferred decrease.

Example fields inside a `player_usage_trend` fact's `data`:

```json
{
  "findings_version": "player_trend_findings_v1",
  "findings": [{
    "key": "last_5:EV_share_pct",
    "direction": "increased",
    "text": "EV ice-time share increased from 30% to 40% (+10 percentage points).",
    "evidence": {"window": "last_5", "metric": "EV_share_pct"}
  }],
  "comparisons": [{
    "window": "last_5", "metric": "EV_share_pct", "unit": "percent",
    "recent": 40, "baseline": 30, "signed_change": 10,
    "percentage_change": 33.3333, "percentage_point_change": 10,
    "sample": {"games": 4, "toi_seconds": 2400, "team_seconds": 6000, "missing_games": 0, "value": 40},
    "historical_sample": {"games": 200, "toi_seconds": 120000, "team_seconds": 400000, "missing_games": 0, "value": 30},
    "season_sample": {"games": 18, "toi_seconds": 10800, "team_seconds": 36000, "missing_games": 0, "value": 30}
  }]
}
```

The example shows the relevant fields, not a complete envelope. Match evidence
by metric and window, never array index. Recent windows count **team games**;
sample `games` counts actual player appearances in that window. Historical and
season components are selected by the fact's outer baseline weights. Text uses
rounded display values; the numeric comparison retains canonical precision.

Deployment evidence references `window`, `strength`, and `field` in the existing
`deployment.recent` object. Partner findings describe additions/removals among
leading partners; unit findings compare canonical membership/type against every
required baseline component. Matching either group in a blended baseline is not
called a new group. Names and shared seconds remain in the referenced played
evidence, with historical/season components alongside it. These findings do not
claim official PP1 or stronger linemates.

A background preparation/repair or publication can add descriptions to existing
saved comparisons without rebuilding history. HTTP reads never create them.
Stable family fact IDs remain unchanged; changed evidence or description rules
arrive as revisions through `/changes`. Findings have their own rule version and
require no additional migration beyond the existing trend/registry tables.

The DIQ website displays these descriptive comparisons under Game → Factors →
Players. Its saved public pregame view freezes before puck drop and remains
available during live/final stages. This is a separate display archive, not a new
field in the prediction API. The current research-facts feed can contain later
corrections; compare cutoff, recorded time and revision before treating it as the
same historical observation. Older website games without a combined page snapshot
can show independently saved pre-start prediction records and eligible completed
trends. That read does not create a snapshot or trigger calculations. Existing saved prediction player_pregame fields
and revision matching remain unchanged.

This model-independent extension is prepared by optional background work.
Missing storage or incomplete trends never block game predictions. Earlier
completed results must precede the cutoff; corrected stored facts do not claim
to recreate what was known historically. Historical Pregame population is not
required. Inspect and target repairs in SAT HQ → Pregame → Player trends.

**Migration required for optional trend storage:**

```sh
php artisan migrate --path=database/migrations/2027_01_01_000002_create_nhl_player_game_pregame_trends.php
```

The research registry migration below is also required for partner publication.
Neither migration authorizes historical rebuilding or changes prediction math.

### Research facts and corrections · PROP-010

### Saved production, goalie and story observations · PROP-003 / D2

Use the same authenticated current/changes routes with `producer=pregame_stories`.
The `nhl-stats:read` scope, watermark pagination, corrections and withdrawal
rules are unchanged. This producer is separate from `player_trends`; continue
reading that producer for EV/PP usage, strength SAT/SOG rates and played partners.
Neither GET runs a detector, imports source data or requests predictions.

```http
GET /api/nhl-research-facts?nhl_game_id=2026020800&producer=pregame_stories
Authorization: Bearer YOUR_API_TOKEN
```

An illustrative **item within `items`** (values are examples, not a live result):

```json
{
  "fact_id": "opaque-stable-fact-id",
  "revision": 1,
  "kind": "pregame_production",
  "subject_type": "player",
  "nhl_subject_id": 8470001,
  "state": "confirmed",
  "data_cutoff_at": "2027-01-01T11:00:00+00:00",
  "rule_version": "pregame_stories_v1",
  "data": {
    "category": "production",
    "game_date": "2027-01-01",
    "team_id": 1,
    "player_name": "Example Player",
    "cutoff_at": "2027-01-01T11:00:00+00:00",
    "confirmed": true,
    "baseline_definition": {
      "quarter": 2,
      "historical_weight": 0.5,
      "season_weight": 0.5,
      "season_through_gp": 21,
      "historical_season_ids": ["20232024", "20242025", "20252026"]
    },
    "comparisons": [{
      "metric": "g",
      "window": "last_5",
      "unit": "per_appearance",
      "recent": 0.6,
      "baseline": 0.3,
      "signed_change": 0.3,
      "percentage_change": 100,
      "percentage_point_change": null,
      "sample": {"games": 5, "numerator": 3, "denominator": 5, "missing_games": 0, "value": 0.6},
      "historical_sample": {"games": 200, "numerator": 60, "denominator": 200, "missing_games": 0, "value": 0.3},
      "season_sample": {"games": 20, "numerator": 6, "denominator": 20, "missing_games": 0, "value": 0.3},
      "reason": null
    }],
    "reason": null
  }
}
```

The publication scope supplies the game ID; every category supplies its date,
team and canonical subject identifiers. Production contains independent
G/A/PTS/PPP/hits/blocks comparisons over L5/L10/L20 team-game windows. Actual
player appearances are the denominator. The baseline is the same approved
21-team-game quarter reference used by `player_trends`, with both component
samples retained. A zero baseline has no relative percentage change.

`pregame_shot_volume` contains **canonical saved** `l3/l5/l10/l20` full-game SOG
counts, actual appearance samples and SOG/GP. These are appearance windows,
not the team-game periods above. Matching team/player/cutoff/version and
read-only canonical dependency proof are required. Missing matching context
is explicitly unavailable in SAT HQ; the registry does not publish an
unproven numeric category.

`pregame_streaks` evaluates three strictly-above-baseline appearances separately
for SOG and each production count, freezing the selected reference before those
three results. Equality or an unknown result stops qualification. Multi-point
requires three games with at least two points. First/last scorer requires two
consecutive appearances as the game's first/last official scorer (including OT,
excluding shootout). Scoreless games stop the run; non-appearances are skipped.
Each run includes evidence, sample requirement and `length_at_least`; this is
an evaluated lower bound rather than a claim about the entire career streak.
There is no statistical-significance or betting-value claim.

`pregame_goalies` pools saves/shots for SV% and GA/seconds for GAA. Percentages
are **0–100**, not fractions. Wins include regulation, OT and shootout decisions;
nondecision appearances remain in the appearance denominator. `gsax` is
separate, tied to its published score-model ID and canonical scoring/sample-mode
rules. Missing models, incomplete scoring or unconfirmed shot sources yield
empty scored comparisons and a reason, while basic goalie comparisons remain
available. No goalie edge, game prediction or calibration is changed.

`pregame_special_teams` uses the last three team games versus the disjoint
earlier season (minimum ten earlier games). Hot PP: at least +5 percentage
points, six opportunities and PP goals in two recent games. Cold PK: at least
−5 points and six recent SH opportunities. Penalty pressure: at least four SH
opportunities/game or at least one more than the earlier average.
`special_teams_matchup` combines a hot PP against an opponent with both cold PK
and penalty pressure. Counts, samples and failed/insufficient conditions remain
explicit; a later `qualifies=false` revises the existing observation.

`pregame_availability` records old/new lineup roles, exact-slot displacement,
PP/PK assignments, source, observation time, projected/confirmed evidence,
trade evidence where available and injury-return state. Projected selection is
not confirmed NHL participation. A return requires a prior supported injury
and no intervening appearance. A scratch/removal supersedes an expected return
in the same stable fact (`return_status=withdrawn`); do not confuse this with
a registry fact being withdrawn.

`pregame_calendar` uses canonical NHL landing metadata known by the cutoff.
Birthday/age, hometown, birth country and a supported debut anniversary may be
available. Unknown evidence stays null with a field-specific reason. Birthplace
is not national affiliation; missing venue evidence never becomes a hometown
or home-country game claim. A first locally stored game is never a career debut.

Background daily admission and explicit per-game optional repairs own this
preparation. The existing optional table's second version stores these results;
no new migration is introduced by this increment. Existing optional-trend,
registry and dependency-manifest storage must already be installed. Missing
optional facts never block predictions or trigger an all-history rebuild.
A partial cohort may add/revise proven categories but cannot withdraw omitted
categories. Consumers must retain assessment status and source/cutoff provenance.
No producer assessment means **not assessed**, rather than no trends.

### Saved season milestones · PROP-004 / D3

Read `producer=player_milestones` through the existing current and changes
endpoints. Authentication remains `nhl-stats:read`; the surrounding response,
pagination and game-scoped registry contract remain `nhl-research-facts.v1`.
Milestone rules use `player_milestones_v1`. GET never builds totals or dispatches
Pregame/prediction work.

```http
GET /api/nhl-research-facts?nhl_game_id=2026020800&producer=player_milestones
Authorization: Bearer YOUR_API_TOKEN
```

Illustrative item, not a live player/result (additional comparison metrics omitted):

```json
{
  "fact_id": "opaque-game-scoped-fact-id",
  "revision": 1,
  "kind": "player_milestones",
  "subject_type": "player",
  "nhl_subject_id": 8470001,
  "state": "confirmed",
  "data_cutoff_at": "2027-01-02T11:00:00+00:00",
  "rule_version": "player_milestones_v1",
  "data": {
    "player_name": "Example Player",
    "team_id": 1,
    "season_id": "20262027",
    "position": "C", "position_group": "F",
    "cutoff_at": "2027-01-02T11:00:00+00:00",
    "freshness": "prepared",
    "complete": true,
    "comparisons": {
      "g": {
        "current": {"confirmed": true, "total": 28, "previous_total": 27, "games": 40, "latest_game_id": 2026020700, "reason": null},
        "last_season": {"season_id": "20252026", "confirmed": true, "total": 30, "games": 80, "reason": null},
        "best_verified": {"total": 40, "season_ids": ["20242025", "20252026"], "best_season_ids": ["20242025"], "unverified_season_ids": [], "scope": "verified_stored_seasons_not_career"}
      }
    },
    "milestones": [{
      "milestone_id": "nhl:8470001:2:20262027:g:season_total:round::30",
      "metric": "g", "scope": "season_total", "reference_season_ids": [], "action": null,
      "target": 30, "current_total": 28, "previous_total": 27,
      "distance": 2, "status": "approaching", "trigger_game_id": null
    }],
    "source_game_count": 200,
    "source_issue_count": 0,
    "limits": {"game_type": 2, "model_independent": true, "prediction_dependency": false,
      "history_scope": "verified_stored_seasons_not_career", "participant_coverage_scope": "stored_season_schedule",
      "historical_knowledge": "corrected_stored_history", "history_truncated": false,
      "achievement_window": "latest_completed_appearance"}
  }
}
```

Canonical `position` and `position_group` (F/D/G) accompany each bundle for
consumer position filtering; unknown position remains null. Skater metrics are `g`, `a`, `pts`, `h`, `b`, `ppp`; season targets are positive
multiples of ten within two. Goalie round targets are `wins` and `so` (shutouts),
multiples of five within one. Prior-season comparisons also support goalie
`gp` and `sv`; skater comparisons approach within three and goalie comparisons
within one. These are actual counts, not per-game rates or probabilities.
Regular-season overtime statistics and native overtime/shootout wins count;
individual shootout attempts and team shootout-credit goals do not. Trades retain
production from every actual team. Wins use saved native decisions; shutouts use
saved individual credit, never simply zero goals against.

`last_season` is the immediately preceding NHL season. `best_verified` is the
highest total across the explicitly listed, finished, confirmed stored seasons,
not a career personal best. Missing last-season coverage cannot be silently
replaced with a different reference. A rookie/no verified prior appearance has
no benchmark. Source depth is capped at 25 stored seasons and truncation is
explicit. `games` means positive-TOI appearances, including a goalie's nondecision
appearances. Complete participant coverage is checked over the represented
stored-season schedule so omitted appearances cannot be mistaken for zeros.
Only relevant per-player counting checks are required, not shifts or SAT buckets.

A player fact is an **assessment bundle**. `state=confirmed` does not certify
all its metrics: read `comparisons[metric].current.confirmed` before using a
statistic. Missing/conflicting evidence has `confirmed=false`, `total=null`,
`reason=counting_evidence_incomplete`; other metrics may still be confirmed.
That metric creates no milestone entry. Extraordinary evidence exceeding the
public item size budget has `milestones_available=false`,
`reason=public_evidence_limit` and no public targets; this is not an evaluated
no-target result. Full saved details remain in the administrator inspector. `data.complete=false` and a partial
producer assessment distinguish incomplete evidence from an evaluated no-target
result. A confirmed zero is numeric zero. `source_issue_count` exposes the issue
count; detailed repair/worker evidence stays in the authorized admin inspector.

`status` is `approaching`, `reached` or `passed`. Distance is positive while
approaching and zero after reaching or passing the target. Achievements refer to the latest
completed appearance, using `previous_total`, `current_total` and
`trigger_game_id`. A multi-goal update from 29 to 31 passes 30; crossing several
round targets preserves each. Last-season/high comparisons distinguish `match`
from `pass` (high plus one). This is not live achievement delivery.

**Identity and recovery:** keep the returned game-scoped `fact_id`/revision and
apply current/changes pagination normally. Each nested `milestone_id` describes
one logical target across upcoming games. Use it to recognize repeated targets;
it is not a global changes cursor. Verified-best reference coverage changing
without a different target does not manufacture another milestone identity.
Each changed player bundle replaces the previous bundle for that game; reconcile
its entries by logical milestone ID and metric confirmation, including removals
and corrections. Complete-cohort player removals use normal fact withdrawals.
No new target or achievement is implied by a higher parent fact revision alone.

During queued/running/failed replacement, an existing payload is labelled
`freshness=replacement_pending`, with its original `cutoff_at` and
`complete=false`. Retain it as prior evidence; do not announce its entries as
new achievements. `freshness=prepared` means prepared at the stated cutoff,
not a guarantee that no newer game has since finished. Preserve cutoff and
latest-result identity when deciding freshness. An absent producer assessment
remains `unassessed`, not a successful empty result.

Existing optional-trend and fact-registry storage is reused. No new migration,
model ownership, mandatory prediction dependency or historical rebuild is
introduced. Ordinary daily optional Pregame admission includes this independent
version. SAT HQ offers milestone-only inspection/repair; no partner write or
notification endpoint is added.

**GET `/api/nhl-research-facts`** · current facts at a stable watermark.

**GET `/api/nhl-research-facts/changes`** · ordered immutable changes.

Both require a bearer token with `nhl-stats:read`. Contract version:
`nhl-research-facts.v1`. These endpoints read a separate fact registry; they do
not create trends from predictions or run detectors. The optional `player_trends`
producer publishes saved descriptive player context when its preparation and
source checks succeed; deployment and population are separate from code publication. An existing
game with no published assessment returns `assessment.status=unassessed` and an
empty list; it is not a queued job or a successfully evaluated empty result.

**Migration required before using these endpoints:**

```sh
php artisan migrate --path=database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php
```

This migration creates only the research registry. Applying it, activating
detectors and production operations are separate from publishing code. Missing
storage returns HTTP 503 rather than an empty success. Existing history and
prediction endpoints retain their behavior.

| Parameter | Meaning |
| --- | --- |
| `nhl_game_id` | Required positive stored NHL game ID. Unknown game returns 404. |
| `producer` | Required detector identifier, at most 64 lowercase letters/digits/periods/underscores/hyphens, beginning with a letter. Identifies the detector's entire declared scope within that game. |
| `limit` | Optional 1–200, default 100. |
| `cursor` | Opaque continuation/checkpoint returned by the same endpoint for the same game and producer, maximum 2,048 characters. Invalid, mismatched or future cursors return 422; they never silently reset. |

Producer and kind catalogs are documented with each separately approved
detector. The following `shot_volume` example is illustrative, not an active
feed promise. Do not use one detector's cursor or an incomplete subset as proof
of another detector's completeness.

Illustrative current-facts response after a future detector publishes:

```json
{
  "contract_version": "nhl-research-facts.v1",
  "nhl_game_id": 2026020900,
  "producer": "shot_volume",
  "generated_at": "2026-12-10T12:00:00+00:00",
  "through_sequence": 1,
  "assessment": {
    "status": "complete", "generation": 1,
    "last_assessed_at": "2026-12-10T11:00:00+00:00",
    "last_complete_at": "2026-12-10T11:00:00+00:00",
    "error_code": null,
    "data_cutoff_at": "2026-12-10T10:00:00+00:00",
    "source_version": "source-v1", "rule_version": "rule-v1"
  },
  "items": [{
    "fact_id": "rf_example_do_not_construct",
    "revision": 1, "change_sequence": 1,
    "kind": "shot_volume", "subject_type": "player", "nhl_subject_id": 8499999,
    "state": "confirmed", "change_type": "created", "reason": null,
    "data": {"recent": 3.2, "baseline": 2.5},
    "data_cutoff_at": "2026-12-10T10:00:00+00:00",
    "source_version": "source-v1", "rule_version": "rule-v1",
    "recorded_at": "2026-12-10T11:00:00+00:00"
  }],
  "has_more": false,
  "next_cursor": null,
  "changes_cursor": "opaque_checkpoint_from_actual_response"
}
```

The example fact ID/cursor are placeholders. Detector-specific `data` is a public
evidence contract, not a forecast input or probability. No sportsbook price,
personal tracker, raw provider payload or private engine coefficient belongs
in that data. Fact IDs are opaque and stable across corrections/restoration;
do not construct them or use revision numbers from other facts as a global order.

Gner8 reconciliation:

1. Request the current-facts endpoint for the game and producer without a cursor.
   Build a replacement local snapshot. Follow `next_cursor` while `has_more=true`.
2. All pages share `through_sequence`: a fixed view even if newer corrections
   commit during pagination. A fact withdrawn after that watermark can still
   appear in this older snapshot; its withdrawal will be in the changes feed.
3. Only after successfully applying the final snapshot page, save its
   `changes_cursor` and reconcile the complete local snapshot. Intermediate
   pages do not provide a changes checkpoint.
4. Poll `/changes` with that cursor. Apply every item in sequence, deduplicating
   by `fact_id` plus `revision`. Higher revisions replace earlier versions of
   that fact; withdrawn state removes its active display but retains history.
5. Follow `next_cursor` until `has_more=false`. Persist the final returned
   `next_cursor` only after applying that page, and use it on the next poll.
   A fresh poll captures a new watermark. Changes inside a page chain remain
   bounded to the original watermark, so later updates arrive on the next poll.

Alternatively, read `/changes` without a cursor to replay all retained revisions
from the beginning of this one game/producer stream. The changes response has
the same envelope, `next_cursor` always present and `changes_cursor=null`.
There is no cross-game global cursor. Pagination tokens are public position
state, not signed data or authorization credentials; clients must treat them
as opaque. No pruning/reset policy is introduced, and invalid positions require
an explicit fresh snapshot rather than an implicit restart.

`assessment` reports the latest committed scope observation when each page was
read. It may be newer than that page's fixed fact watermark. `complete` means
the producer successfully evaluated its entire declared scope; an empty list can
then be a valid result. `partial` retains omitted facts, and `failed` adds no
facts and preserves last usable source provenance. Inspect `error_code`,
`last_complete_at` and the evidence cutoff; a recent failed attempt is not fresh
confirmed data. An unchanged poll has no items and still reports assessment
status, so it is distinguishable from failed or incomplete evaluation.

Changes include creation, ordinary updates, corrections, withdrawal and
restoration. Projected-to-confirmed is an update of the same fact. Partial or
failed evaluations never withdraw omissions. Only an explicit successful full
assessment can do that. Rules and enum values are canonical in
[NhlResearchFacts.yaml](../architecture/stats/NhlResearchFacts.yaml) and
[ENUMS](../ENUMS.md#nhl-research-fact-registry).

No partner HTTP write route, webhook event, notification fanout, scheduler,
backfill or detector activation is introduced. Existing prediction webhooks stay
unchanged. All reads are private/no-store and make no research writes, provider
requests or jobs; existing API-client last-use telemetry remains in effect.

For future DIQ detector integration, the internal publisher accepts at most 500
facts, 16 KiB public evidence per fact and 1 MiB for the complete fact list.
Each game/producer scope also has at most 500 lifetime logical fact identities,
including withdrawn ones; stable keys must not embed refresh times or values.
Compute outside the publication transaction with the observed scope generation.
Use stable source-content versions and evidence cutoffs, not refresh clocks.
Replaying identical evidence is idempotent; a stale non-identical generation
returns a conflict. The detector must then re-read evidence and recompute against
a fresh generation, not simply retag its stale output. Internal publication does
not grant a partner write capability.

## Admin engine evaluations

All new game forecasts use the shared pregame EV/PP/PK engine, including the API,
manual admin runs, refreshes, saved-engine/stack previews and evaluations.
SAT_V2 is the preferred default model. For a past season the default must use
a complete eligible model trained strictly before that season; explicit model
overrides must satisfy the same boundary.

Saved legacy engines and stacks retain their definitions and historical records.
Their percentages, confidence boosts, gap gates and priority delegation do not
change new forecasts. A stack is not required to request predictions.

The completion target is **100% after fallback**. Missing player or team history
is filled from the agreed personal/team Train and league references. Observed
zeros remain zeros. Observed coverage is diagnostic and does not reject a game.
Game state does not prevent an explicitly requested prediction.

Partner prediction responses expose public confidence in both
`prediction.confidence_score` and `prediction.public_confidence_score`.
Every market's `confidence_score` uses that same public rating. This rating is
separate from win probability and is not outcome-calibrated. Internal game/team
confidence breakdowns are omitted from the partner response; they remain stored
for engine and super-admin diagnostics. Player/goalie evidence-quality fields
retain their own documented meanings. Older revisions without a public score
return null rather than substituting internal confidence. Moneyline probabilities
come directly from the shared calculator, including its equal regulation-tie
resolution and approved schedule adjustment. Scores are already final EV+PP+PK
team estimates; do not divide them by legacy offensive/defensive weights.

The current scoring version includes the adopted L5 team-record adjustment to
EV bucket production in every quarter. It reads saved pregame team records;
PP and player minutes retain their calculations, and missing either L5 sample
keeps both teams neutral. The weight is recorded in
`inputs.algorithm_definition.team_l5_win_pct_weight`. Consumers should use the
returned scores and probabilities directly rather than applying this factor
again. Exact rules remain in
[NhlCustomGamePrediction.yaml](../architecture/stats/NhlCustomGamePrediction.yaml).

The current `custom_ev_pp_pk_v6` version retains the adopted EV Train
bucket-volume conversion rule. Its settings are recorded under
`inputs.algorithm_definition.ev_goal_conversion`. SOG and PP team-goal
allocation retain their existing calculations; consumers should use the returned
scores/probabilities without adding the conversion again. Per-player bucket
component rates, sample counts and weights remain private revision evidence.
Committed strength-specific Train offensive profiles now supply smoothed league
references inside the existing fallback/blend rules. Personal supported rates,
EV reliability weights and final PP team-goal allocation remain unchanged.
Unavailable or stale profiles retain raw Train references. Detailed profile
source counts and freshness evidence remain private; no new consumer fields
are required. This integration has not established a new measured win rate.
Earlier revisions retain their original algorithm and are not rewritten.

New calculations also include short-handed (PK) goals. PK time equals the other
team's PP time; the player time budget uses four skaters and their recent PK
usage. Train PK bucket conversion and same-strength fallbacks supply shots and
goals. Goalie scoring remains neutral. The final PP allocation is unchanged.
`teams.{away|home}.summary.pk_xgf_per_game` and
`pk_goalie_adjusted_xgf_per_game` contain the PK estimate;
`teams.{away|home}.roster[].strengths.PK` contains player bucket/time components.
Team/player total goals and returned moneyline, puckline and total probabilities
include PK. Do not add these components again. Saved older responses retain
their original version and may not contain PK production.

Read `inputs.algorithm_version`, `inputs.sat_model_run_id`,
`inputs.training_season_ids`, `inputs.algorithm_definition`,
`prediction.public_confidence_score`, and `prediction.days_away`. Legacy engine/stack IDs may be null even for a
successful qualified prediction. A non-tied available prediction is qualified
without a confidence/probability cutoff; an exactly equal-probability result
has no clear winner.

New calculations append immutable revisions. Full source inputs are archived
privately and are not exposed in the API response. Earlier revisions retain
their original algorithms and confidence semantics. Older numeric examples
below illustrate payload shape, not a current calculation or measured accuracy.

### Context availability and prediction horizon

New predictions use usable exact-game context first. If it is missing, they use
the latest committed same-model context before the game/request cutoff and retain
the existing statistical fallback rules. A failed pregame build does not block the
prediction. The original context date is returned as `inputs.context.source_date`.
New revisions define `days_away` as **completed-game context lag**, not calendar age.
For each team, DIQ finds the newest same-model, same-season team or teammate
context source cutoff available before the prediction/game cutoff. It counts
completed regular-season games not covered by that cutoff and uses the larger
team gap. Current coverage means `0`, including future games. An injured player's
older personal snapshot does not inflate it when shared context is current.
`inputs.context.source_date` remains descriptive evidence, not the lag calculation.
Rebuilding an old snapshot today does not advance its statistical cutoff. Missing
game/model identity yields null. Existing saved revisions keep their original values;
no automatic historical backfill occurs. The public confidence formula is unchanged.

`inputs.context.refresh_needed` means exact context was missing at calculation.
After the prediction revision is saved, a deduplicated background job requests
that game's context through the existing builder. Future-game updates wait until
the game day. An active/paused builder is respected. This repair never delays or
rewrites the published prediction, and failures do not remove its saved result.

Example: November 24 shared context covers both teams’ latest completed games,
so a November 25 publication has zero lag:

```json
{
  "inputs": {
    "context": {
      "context_mode": "latest_available",
      "source_date": "2026-11-24",
      "refresh_needed": true
    }
  },
  "prediction": { "days_away": 0 }
}
```

### Matchup home/away scenario records

New predictions include `matchup.away.form.venue_records` and
`matchup.home.form.venue_records`, shared with the browser Matchup comparison.
`venue` is `away` for the visiting team and `home` for the host. The nested
`season_to_date`, `last_10` and `last_5` objects each contain `gp`, `wins`,
`losses` and `otl`, displayed as W–L–OTL. Losses exclude recorded OT/SO losses.

These windows use only this season's completed games before the matchup date,
at the matching home/away role. For Buffalo hosting Tampa, Buffalo's `last_5`
means its last five home games, and Tampa's means its last five away games.
Other opponents and arenas are included. Filter by role before taking five or
ten; do not interpret these as home/away subsets of the overall recent windows.
Short histories retain their actual GP; empty histories have GP and counts zero.
Existing overall records, scoring rates, head-to-head records and prediction
calculations retain their existing meanings. Older immutable revisions may lack
`venue_records`; consumers must treat an absent object as unavailable.

## Prediction roster player identifiers

Every row in `teams.away.roster`, `teams.home.roster`, and both `dressed_roster`
lists includes `nhl_player_id` (integer or explicit null for unresolved players).
Use this field exclusively for NHL identity, including legacy model, reported,
official, NHLe, replacement-level and evidence-only roster paths.
`player_id` is retained for compatibility but is not a reliable partner identifier:
legacy simulator rows use NHL IDs there; lineup-derived rows use DIQ internal IDs.
An explicit null NHL ID is never replaced with an internal ID. Null-ID players
retain their names and eligible fallback projections.

## The lineup used by a prediction

`prediction_lineups.away` and `prediction_lineups.home` identify the frozen
participants used by the returned saved prediction. Match them by `nhl_player_id`
against `teams.{side}.roster`; G1 matches the calculated `inputs.{side}_goalie_id`.
Prediction scores, projections, Matchup, player context and revision timestamps
remain tied to that calculation.

Before puck drop, `anticipated_lineups.away` and `.home` independently expose the
current complete, injury-eligible lineup. The shared `/api/nhl/lineups`,
`/api/nhl/lineups/{nhl_game_id}` and `/api/nhl-anticipated-lineups` readers use the
same priority: valid manual, official, reported, then DynastyIQ-generated current
lineup. A healthy saved prediction snapshot is a fallback only when current
lineup evidence is absent or invalid. Its `prediction_revision_id` and
`predicted_at` identify that fallback; ordinary current evidence has its own
`last_observed_at`. No read generates replacement players or writes report rows.
If neither source is usable, that team's prediction-response lineup is null and
its schedule players list is empty; the other team and saved forecast still return.

Preparation publishes its generated roster into the existing current lineup store
with `evidence_status: projected`, `source_count: 0` and source platform
`dynastyiq`. This does not replace valid manual/official/reported evidence, assert
an external report, suppress provider discovery, or trigger its own new prediction.

`meta.lineup_changed` reports an effective current assignment difference from the
saved participants; an omitted manual goalie is not a request to remove the
calculated starter. `meta.refresh_pending` is true when the saved forecast needs a
lineup/injury refresh. The API returns it immediately with HTTP 200 and queues
refresh work after responding. Consumers can display current selectable players
while retaining the saved forecast's original timestamp. Started/final games keep
their frozen prediction lineups and historical read behavior.

```json
{
  "meta": {
    "prediction_revision_id": 955,
    "predicted_at": "2026-11-25T15:24:49+00:00",
    "lineup_changed": true,
    "refresh_pending": true
  },
  "anticipated_lineups": {
    "away": { "team_abbrev": "VAN", "evidence_status": "projected", "players": [] },
    "home": { "team_abbrev": "DET", "manual_override": true, "players": [] }
  },
  "prediction_lineups": {
    "away": { "team_abbrev": "VAN", "players": [] },
    "home": { "team_abbrev": "DET", "players": [] }
  }
}
```

The arrays above are abbreviated; a usable lineup retains twelve forwards, six
defensemen and any selected goalie context. Existing identity, slot, unknown-player
and injury validation remains in force.

## Starter identity after puck drop

The first unique NHL `starter: true` observed after the game leaves FUT/PRE is
saved separately for each team. Predictions, lineup starter selection and the
starting-goalies API retain that identity despite later NHL flag changes, relief
appearances, cache expiry or manual/request overrides. No pregame guess is locked;
a known live game without an identified starter waits for NHL confirmation.
The starter selector's source remains `nhl_boxscore`, status `confirmed`. The
prediction diagnostic payload labels its reuse of that selected identity as
`prediction_starter`; missing personal SAT history remains unavailable as described
below. Live participation and save/GA statistics update independently of identity.

## Selected starters without goalie history

The current engine retains its forecast's selected starter even without usable
personal SAT-model history. `goalies.away` / `goalies.home` then expose
`projection_source: unavailable`, `projection_fallback_reason: missing_sat_goalie_profile`
and null personal rate values. The NHL identity remains unchanged; the overall
diagnostic edge is unavailable when either selected goalie lacks evidence.
An observed personal GSAx of zero remains valid evidence. Modeled starters return
`projection_source: goalie_model`, with `sat_model_run_id` identifying the same
SAT model used by the forecast. This diagnostic availability does not block or
alter game predictions. Legacy projection helpers retain their separately labelled
league-average fallback; the current custom-engine edge does not consume it.

This is the official and canonical API usage guide for every DynastyIQ partner
and API consumer. It covers authentication, reference dependencies, NHL season
stats, availability data, anticipated lineups, and game predictions. Consumer-
specific implementation notes are subordinate to this contract.

## Authentication And Scopes

Every request must include the configured DynastyIQ API token.

```http
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

Endpoint scopes:

| Endpoint | Scope |
| --- | --- |
| `GET /api/nhl-teams` | `nhl-reference:read` |
| `GET /api/nhl-players` | `nhl-reference:read` |
| `GET /api/nhl-season-stats` | `nhl-stats:read` |
| `GET /api/nhl-starting-goalies` | `nhl-stats:read` |
| `GET /api/nhl-anticipated-lineups` | `nhl-stats:read` |
| `GET /api/nhl/lineups` | `nhl-stats:read` |
| `GET /api/nhl/lineups/{nhl_game_id}` | `nhl-stats:read` |
| `GET /api/nhl-game-predictions` | `nhl-stats:read` |
| `GET /api/nhl-game-live` | `nhl-stats:read` |
| `POST /api/nhl-lineups` | `nhl-lineups:write` |

Most partner applications need a token with both `nhl-reference:read` and
`nhl-stats:read` so they can resolve teams, players, stats, and predictions
with one configured client.

Writes require a separate, explicitly issued key. Existing read tokens are not
upgraded and the write scope does not grant read access.

## Read Game Lineups By Date

### Read one game instead

`GET /api/nhl/lineups/2026010088`

Use the same read key. No date parameter is needed. The response is
`{"game": {...}, "meta": {"date": "2026-09-23", "count": 1, "generated_at": "..."}}`.
`game` has the same fields as one entry in the date endpoint's `games` array:
both teams, lineup statuses, players, sources and starting goalies, including
durable live starter locks. Without eligible reported or saved-prediction evidence,
missing lineups have `players: []` and
`lineup_status: not_reported`; a missing starter is null. Unknown or nonnumeric
game IDs return 404. Missing credentials return 401 and wrong-scope keys 403.

This is a database read, not a refresh/import or prediction request. Lineup work
is restricted to the requested game. Same-team same-day RotoWire evidence may
still be checked to avoid conflicting split-squad goalie assignments. No NHL/X
calls are made. The date endpoint remains unchanged.

### Pregame, live and final: the lineup API keeps the same shape

Live starter resolution prefers NHL's explicit starter flag. If that flag is
absent, the only goalie with recorded nonzero ice time can establish the starter.
When multiple goalies have played, the earliest NHL play identifying a team
goalie is used. Unresolved evidence stays unavailable, and an existing starter
lock is never replaced by a relief goalie. This resolution occurs in prediction
and live-context processing; the lineup API only reads persisted selections and
does not fetch game events itself. Response fields remain unchanged.

`GET /api/nhl/lineups/{nhl_game_id}` does **not** switch to a different payload
when a game goes live or finishes. Consumers must continue reading:

| Single-game response path | Contract in every game state |
| --- | --- |
| `game.game_state` | Stored NHL game state; its value can change without changing the response structure. |
| `game.teams.away.players` / `game.teams.home.players` | Before puck drop, eligible players from the latest saved prediction when available; otherwise accepted evidence or the existing healthy replacement. Truly missing report and prediction evidence remains `[]`. |
| `game.teams.away.lineup_status` / `game.teams.home.lineup_status` | Preserved source status; `projected` for saved projected rosters or an injury-corrected fallback, `manual` for saved manual lineups, `not_reported` when unavailable. |
| `game.teams.{away,home}.prediction_revision_id` / `predicted_at` | Saved lineup's revision ID and original calculation timestamp; null for ordinary current evidence. |
| `game.teams.away.starting_goalie` / `game.teams.home.starting_goalie` | Independently selected starter, or `null`. |

The date endpoint uses those same game fields under `games[]` instead of `game`.
Updated imports or manual selections can change the values, but starting a game
does not remove `teams`, move `players`, or introduce a `live_mode` branch here.

Do not confuse this API with DynastyIQ's separate game-page presentation. That
presentation can switch to `live_mode: true`, with NHL boxscore data under
`away` and `home`, roster players under `lineup.players`, live scores and goalie
statistics, and without pregame projection/injury enrichment. Its NHL boxscore
fetch is cached for 15 seconds. **That live presentation is not the response of
either `/api/nhl/lineups` endpoint**, and its cache does not describe lineup API
freshness.

The single-game route calls `NhlLineupsController::show()` →
`NhlAnticipatedLineupPayload::schedule()`, not `gamePage()`. If a consumer sees
missing `game.teams` or a `live_mode` payload from this route, capture the exact
requested URL and response body: that is not the current route's response
contract. An empty `players` array, however, is valid and means no eligible
stored lineup was returned; it does not mean the API switched to live mode.

### Read all games on a date

`GET /api/nhl/lineups?date=2026-09-24`

Use the existing **read key** (`nhl-stats:read`), not the separate write-only key.
`date` is required in `YYYY-MM-DD` format and selects the stored NHL schedule
calendar date, without conversion to the caller's timezone. Missing or invalid
dates return `422`. A date with no games returns `games: []` and `meta.count: 0`.
Missing credentials return `401`; invalid, revoked, or wrong-scope keys return `403`.

Every scheduled game is returned, ordered by start time and then NHL game ID.
Both teams are present even if neither lineup has been reported. Split-squad
games retain separate `nhl_game_id` values; do not key records by team/date alone.
`team_id` is the NHL team identifier, not the consumer's local team ID.

```json
{
  "games": [
    {
      "nhl_game_id": 2026010088,
      "game_date": "2026-09-24",
      "start_time_utc": "2026-09-24T23:00:00+00:00",
      "game_state": "FUT",
      "teams": {
        "away": {
          "team_id": 8,
          "team_abbrev": "MTL",
          "lineup_status": "not_reported",
          "evidence_status": null,
          "updated_at": null,
          "players": [],
          "sources": [],
          "starting_goalie": null
        },
        "home": {
          "team_id": 10,
          "team_abbrev": "TOR",
          "lineup_status": "not_reported",
          "evidence_status": null,
          "updated_at": null,
          "players": [],
          "sources": [],
          "starting_goalie": null
        }
      }
    }
  ],
  "meta": {
    "date": "2026-09-24",
    "count": 1,
    "generated_at": "2026-09-24T12:00:00+00:00"
  }
}
```

`lineup_status` distinguishes unreported, reported, manual, and official lineups
(canonical values are listed in `docs/ENUMS.md`). Corroborated evidence displays
as reported; `evidence_status` retains the original confidence distinction.
Manual means the currently selected eligible manual override, including partner
submissions. Ineligible or incomplete stored observations remain not reported.

For accepted lineups, `players` uses the existing anticipated-lineup player schema:
`player_id`, `nhl_player_id`, `player_name`, `lineup_role`, `line_key`, `slot_index`,
`power_play_unit`, `penalty_kill_unit`, and `resolution_status`. It includes listed
goalies/scratches when present; permitted unresolved peers retain null IDs. Sources
use the existing lineup source schema. `updated_at` is the accepted lineup's
`last_observed_at`, not the request time. Unreported teams always return empty
`players` and `sources`, never a guessed skater lineup.

`starting_goalie` is selected independently through the same selector used by
predictions, even for unreported teams. It is `null` when no selection is available;
otherwise it includes `nhl_player_id`, `name`, `avatar_url`, `status`, and
`selection_source`, plus `provider`/`observed_at` for observed evidence when available.
Display the supplied status (expected, confirmed, or projected); a projected goalie
does not make the team's lineup reported. Listed G2 remains in `players` as backup
context and is not a second starter. Game-specific manual starter decisions apply.

This is a persisted-data read: it does not import boxscores, contact X, or calculate
predictions. Scores/live play are outside this endpoint. Data freshness depends
on the existing import/sync processes. Existing read and write routes are unchanged.

## Prediction webhooks

Superadmins manage subscriptions at `/admin/webhooks`: API client, HTTPS receiving
URL, event selection and enabled setting. Partner API tokens cannot administer
these session routes. Saving/enabling configuration itself sends nothing.

After migration, a new successful canonical operational prediction revision
stages `prediction.available` for enabled subscriptions whose API client is active
and has `nhl-stats:read`. A committed outbox record is dispatched on `projections`.
Saved prediction reads, unavailable forecasts, overrides and research replays do
not notify. Existing predictions are not automatically backfilled. The inventory
shows latest delivery status, attempts, safe error and revision timestamps.

Native incoming Discord webhook URLs receive an embed containing matchup, pick,
win probability, public confidence, predicted score and revision. Mentions are
disabled. Other public HTTPS URLs receive signed JSON, for example:

```json
{
  "id": "f750305a-f82d-41af-a3db-98843ab95203",
  "event": "prediction.available",
  "occurred_at": "2026-11-26T16:00:00+00:00",
  "data": {
    "nhl_game_id": 2026020428,
    "prediction_revision_id": 1009,
    "game_date": "2026-11-29",
    "away_team": "MIN",
    "home_team": "CHI",
    "predicted_at": "2026-11-26 16:00:00",
    "winner": { "side": "away", "team_abbrev": "MIN" },
    "predicted_score": { "away": 3.1, "home": 2.6 },
    "away_win_probability": 0.6,
    "home_win_probability": 0.4,
    "public_confidence_score": 61.0,
    "days_away": 0,
    "game_url": "https://dynastyiq.com/games/2026020428"
  }
}
```

JSON headers: `X-DIQ-Event`, `X-DIQ-Delivery-Id` (same as body `id`),
`X-DIQ-Timestamp` (Unix seconds), and `X-DIQ-Signature`. Verify the latter as
`sha256=` followed by the hexadecimal HMAC-SHA256 of
`timestamp + "." + raw_request_body`, using the subscription signing secret.
Use a constant-time comparison and a reasonable timestamp tolerance. Respond
quickly with a 2xx after durably accepting the event, then retrieve predictions
through the existing authenticated API. Do not use internal confidence.

Delivery is at least once: consumers must deduplicate the stable event ID. Staging
is unique per subscription/revision/event, but a lost response can cause a repeated
HTTP request. Temporary network failures, 408, 429 and server errors retry up to
five attempts; rate-limit delays are respected. Other HTTP rejections are terminal.
A minute scheduler recovers abandoned delivery claims without rerunning predictions.
Disabled/revoked/changed subscriptions cancel pending delivery. HTTPS port 443,
public DNS addresses, pinned resolution and no redirects constrain destinations.
Signing secrets, Discord tokens and raw provider errors are not exposed in delivery
status. Notification failure leaves the saved prediction available.

## Submit A Lineup (Authoritative Manual Override)

`POST https://dynastyiq.com/api/nhl-lineups` accepts a full team lineup through
the same text parser, player resolver, OCR, and validation used by the DynastyIQ
manual lineup modal. This is currently an authoritative submission, not a proposal
awaiting moderation. The latest **valid saved** manual submission wins for that
game/team, whether submitted through DynastyIQ or any authorized partner key.
Save order is server-controlled (observation id breaks timestamp ties); supplied
publication timestamps or claimed submitter identities cannot change it.

After a valid submission changes the selected players or their assignments and
commits, DIQ queues a background prediction refresh for that game through the same pathway used by its game-page manual lineup form.
The submission response remains the accepted lineup and starter; it does not wait
for prediction calculation. The submission itself sends no webhook; a later new
successful prediction revision can notify enabled subscribers. Retrieve
the latest successful revision through `GET /api/nhl-game-predictions`; while work
is pending, that endpoint retains the existing saved-success response behavior.
The refresh worker uses current inputs and the normal preparation, deduplication
and revision-publication rules. Invalid and identical submissions do not trigger
refreshes; identical submissions still preserve their immutable source evidence.

An upcoming-game submission containing a dressed player or goalie reported **out**
with supported reported/corroborated/confirmed-unavailable evidence returns
**HTTP 422**, with named reasons in `errors.text`, before saving observations or
changing the current lineup. This applies to DynastyIQ users and all partner
clients. Questionable, unknown and suspected-only cases remain eligible. Scratches
are not dressed participants. Existing identity, membership, exact roster counts,
duplicates, goalie-slot and unknown-player rules still apply. Previously accepted
upcoming lineups are checked again on reads/prediction. When existing evidence
becomes injury-incompatible, return a healthy replacement through DIQ's prediction
roster pathway, rather than omitting the team. A rejected new submission does not
erase the previous roster. Projected replacements have no claimed manual source
and leave the original evidence unchanged. Actual NHL participants remain
authoritative for started/finished games.

Validated manual submissions may target any existing scheduled game, including
games weeks or a year ahead. Their submission timestamps do not need to fall
within the automated reports’ day-before-game freshness window. The same rule
applies to DynastyIQ manual submissions and authorized partner text, image and
post-URL submissions. Stored timestamps retain the actual submission time; the
latest valid manual submission still replaces the earlier lineup for that game/team.

While predictions for that game are queued, preparing or running, lineup
submissions and pregame starter updates return **HTTP 409** with
`Predictions are in progress for this game. Try again after they finish.`
No submitted lineup or goalie observation is accepted on that conflict. Retry
after the prediction finishes; other games remain editable. This applies to
partner submissions, DynastyIQ edits and automated lineup/goalie updates.

### Separate Write Key And Environment

In DynastyIQ **Admin → API Keys**, create a key named `gner8 Lineups Write` with
**only NHL Lineups Write** (`nhl-lineups:write`) selected. Leave the existing read
key untouched. Copy the new token when shown; only its hash is stored afterward.
Issue a different key for each additional submitting integration/person so
attribution and revocation remain independent.

Recommended entry on the **submitting server (gner8)**:

```dotenv
DYNASTYIQ_LINEUPS_WRITE_TOKEN=<new-write-key-from-DynastyIQ>
```

The submitting application must read this variable and use its value as the
Bearer token for lineup POSTs. This is the integration configuration contract,
not an environment variable read by DynastyIQ. DynastyIQ needs **no new `.env`
entry**: it authenticates `api_clients` token hashes. Keep the token server-side,
out of browser bundles, logs, and source control. Do not use a `VITE_` variable.

### Input

| Field | Required | Meaning |
| --- | --- | --- |
| `nhl_game_id` | Yes | Exact scheduled NHL game ID; required to distinguish split squads. |
| `team_abbrev` | Yes | Participating team, such as `TOR`; normalized to uppercase. |
| `text` | Unless providing an image or post URL | Full lineup text, maximum 20,000 characters. |
| `image` | Unless providing text or a post URL | Multipart JPEG/PNG upload, maximum 10 MiB. Image URLs, base64 strings, PDFs and arbitrary files are not accepted. |
| `post_url` | Unless providing text or an image | HTTPS X/Twitter status URL. Fetches that exact post through DynastyIQ's configured X API token. |
| `image_reviewed` | No | Send `true`/`1` with reviewed text to validate that text without substituting OCR output. Text is then required. |

Send JSON for text only, or `multipart/form-data` for uploads (let the HTTP client
generate the multipart boundary). Include `Accept: application/json` and
`Authorization: Bearer <write-key>`. No browser session or CSRF token is needed.

```bash
curl -X POST 'https://dynastyiq.com/api/nhl-lineups' \
  -H "Authorization: Bearer $DYNASTYIQ_LINEUPS_WRITE_TOKEN" \
  -H 'Accept: application/json' \
  -F 'nhl_game_id=2026010036' \
  -F 'team_abbrev=TOR' \
  -F 'text=<lineup.txt'

curl -X POST 'https://dynastyiq.com/api/nhl-lineups' \
  -H "Authorization: Bearer $DYNASTYIQ_LINEUPS_WRITE_TOKEN" \
  -H 'Accept: application/json' \
  -F 'nhl_game_id=2026010036' \
  -F 'team_abbrev=TOR' \
  -F 'image=@lineup.png'
```

The roster still needs twelve forward slots and six defense slots under the
existing identity/peer-fallback rules. A skater's usual database position does not
restrict their reported F/D slot, but goalies cannot occupy skater slots. Resolved
players with a nonempty canonical team assignment must match the submitted team
for regular-season and playoff games, including listed goalies; blank/null assignments are allowed.
For preseason games (`game_type = 1`), recognized players may belong to another
canonical team, without rewriting their team assignment. NHL/AHL/prospect league assignment is not a restriction.
Outside preseason, a known wrong-team player is rejected, not treated as an unresolved peer fallback.
The `422 errors.text` response names offending players and their recorded teams.
This check applies only to new submissions. Previously accepted lineups remain
eligible without retroactive team-membership checks, including prediction reads.
An explicit sectioned roster table is the exception for mixed-team content:
Goaltenders/Goalies, Defensemen/Defencemen, and Forwards headings with stat-column
labels (such as GP/PTS/GAA/SV) may appear in any order. Known opponent players are ignored,
while recognized players with blank team assignments are allowed,
and the selected team must resolve to exactly 12 forwards and 6 defensemen, with
up to two goalies and no duplicates. Jersey numbers and stats are not player slots.
Selected forwards form F1-F4 in listed groups of three; defensemen form D1-D3 in
pairs. First goalie is G1, second G2. These groups are inferred from roster order,
not proof of actual line combinations. Unrecognized names cannot fill missing
slots in this table format. Mixed-team table filtering remains active in preseason
so opponent columns are not combined; ordinary preseason line submissions permit cross-team players.
This endpoint does not accept a
goalie-only submission. Goalies are optional additions: G1 becomes the expected
manual starter, G2 remains the dressed backup. The latest valid goalie report
by server observation time wins across manual decisions and provider expectations
or confirmations; observation ID breaks time ties. A newer RotoWire report can
replace a submitted G1, and a newer manual decision can replace RotoWire.
Explicit prediction request goalie overrides remain first before puck drop;
the locked NHL starter is authoritative afterward. Submitted lineup history and
live NHL boxscore presentation stay unchanged.

### Submit An X Post URL

```json
{
  "nhl_game_id": 2026010036,
  "team_abbrev": "TOR",
  "post_url": "https://x.com/reporter/status/1234567890123456789"
}
```

`post_url` is optional; at least one of text, image, or post URL is required.
Only HTTPS X/Twitter status links are accepted (including `i/status` and
`i/web/status` forms). Profile/search links and shortened URLs are not followed.
The service extracts the numeric post ID and calls the fixed X API host once,
without timeline searches, redirects, or automatic retries. This can incur an X
Post Read charge using the existing DynastyIQ `X_BEARER_TOKEN`; the partner still
sends its DynastyIQ write key, never the X token.

When a URL is supplied it is always fetched. Explicit nonempty `text` remains
the preferred lineup input; otherwise the full fetched post text is used.
An uploaded image takes priority over post attachments. If no upload is supplied
and the text lacks a valid full roster, attached photos use the existing bounded
OCR path (up to four photos). `image_reviewed=1` with explicit text suppresses
automatic OCR substitution. Low-confidence OCR is returned for correction but
cannot bypass player/roster validation. Videos and linked articles are not read.

Accepted URL submissions remain **manual overrides attributed to the API client**,
not automatically trusted X-source discoveries. The explicit game/team is the
manual target; automated discovery's date/context restrictions are not applied.
Server save time determines manual ordering, not the X publication timestamp.
The original post, author ID, publication time, metrics, media, and URL remain in
raw evidence. Source links point to the fetched post with a unique submission
fragment, so submitting the same URL again creates a fresh manual observation.

Invalid URLs, missing X configuration, unavailable/private/deleted posts, provider
access/credit errors, rate limits, and network failures return `422` with
`errors.post_url`; the existing lineup is unchanged. OCR/roster validation still
returns `errors.image` or `errors.text`. Usage is recorded separately as
`nhl_lineup_post_lookup`, not attributed to an admin import run.

### Responses

`201 Created` means validation and persistence succeeded:

```json
{
  "success": true,
  "message": "Lineup accepted as the current manual override.",
  "submission_id": 1234,
  "nhl_game_id": 2026010036,
  "team_abbrev": "TOR",
  "lineup": { "manual_override": true, "team_abbrev": "TOR", "players": [] },
  "starting_goalie": null
}
```

The example abbreviates `lineup`; the actual response includes the accepted
players, slots, source attribution, and evidence status using the existing lineup
read schema. `starting_goalie` contains the shared selection object when one is
available. Every accepted resubmission creates a new immutable observation;
retries are new manual submissions, not idempotent replays.

`422 Unprocessable Entity` leaves the previous lineup and goalies unchanged:

```json
{
  "success": false,
  "message": "Select a known NHL team participating in this game.",
  "errors": { "team_abbrev": ["Select a known NHL team participating in this game."] },
  "interpreted_text": ""
}
```

For parsing/OCR failures, `errors.text` or `errors.image` explains the rejection;
`interpreted_text` provides submitted/extracted text where available so the caller
can offer correction and resubmission. Low-confidence images do not bypass roster
validation. Other errors use standard JSON `message` responses: `401` missing
Bearer token, `403` invalid/revoked/wrong-scope token, `404` unknown game. Uploads
rejected by the web server before Laravel may return `413`. Text/upload-only
submissions make no X requests; `post_url` submissions fetch that specific post.
No OpenAI requests are made.

## NHL Season Stats Endpoint

Call the season stats endpoint once per stat group and window.

A full regular-season import is 12 requests:

```text
basic   + season
basic   + last_5
basic   + last_10
basic   + last_20
on_ice  + season
on_ice  + last_5
on_ice  + last_10
on_ice  + last_20
expected + season
expected + last_5
expected + last_10
expected + last_20
```

```http
GET /api/nhl-season-stats?season=20252026&game_type=2&stat_group=basic&window_key=season
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

Production URL:

```http
https://dynastyiq.com/api/nhl-season-stats?season=20252026&game_type=2&stat_group=basic&window_key=season
```

Local URL:

```http
http://dynastyiq.test/api/nhl-season-stats?season=20252026&game_type=2&stat_group=basic&window_key=season
```

Required scope:

```text
nhl-stats:read
```

### Query Parameters

| Parameter | Required | Example | Meaning |
| --- | --- | --- | --- |
| `season` | No | `20252026` | NHL season key. Defaults to DynastyIQ's current NHL season. |
| `game_type` | No | `2` | NHL game type. Use `2` for regular season. |
| `stat_group` | No | `basic` | Limits response to `basic`, `on_ice`, or `expected`. Required for full imports. |
| `window_key` | No | `season` | Limits response to `season`, `last_5`, `last_10`, or `last_20`. Required for full imports. |

The unfiltered endpoint remains available for diagnostics, but consumers should use chunked pulls for season imports so DynastyIQ does not build one large JSON response.

### Payload Fields

Top-level payload:

| Field | Type | Meaning |
| --- | --- | --- |
| `league_abbrev` | string | Always `NHL`. The consumer maps this to its local league identity. |
| `season` | object | Requested season metadata. |
| `stat_types` | array | All stat definitions currently emitted by DynastyIQ. |
| `player_stats` | array | Skater and goalie stat values by stat type and window. |
| `player_stat_features` | array | Derived comparison features, currently recent expected-rate vs season baseline. |
| `meta` | object | Source and request metadata. |

`season` object:

| Field | Type | Meaning |
| --- | --- | --- |
| `league_abbrev` | string | Always `NHL`. |
| `season_key` | string | Season key, for example `20252026`. |
| `label` | string | Human label, for example `2025-26`. |
| `starts_on` | string|null | First game date found for the requested season/game type. |
| `ends_on` | string|null | Last game date found for the requested season/game type. |
| `current` | boolean | Whether DynastyIQ considers this the current NHL season. |

`stat_types[]` object:

| Field | Type | Meaning |
| --- | --- | --- |
| `league_abbrev` | string | Always `NHL`. |
| `slug` | string | Stable stat identifier used by `player_stats[].stat_slug`. |
| `name` | string | Display name. |
| `stat_group` | string | `basic`, `on_ice`, or `expected`. |
| `value_type` | string | `integer`, `decimal`, or `percentage`. |
| `unit` | string|null | Value unit, such as `goals`, `shots`, `attempts`, `seconds`, or `percent`. |
| `supports_per_game` | boolean | Whether the consumer may derive per-game values. |
| `supports_per_60` | boolean | Whether the consumer may derive per-60 values. |
| `higher_is_better` | boolean|null | Sort/evaluation hint. |
| `active` | boolean | Whether the stat type is active. |
| `metadata` | object | Reserved extension field. |

`player_stats[]` object:

| Field | Type | Meaning |
| --- | --- | --- |
| `league_abbrev` | string | Always `NHL`. |
| `season_key` | string | Season key for this stat row. |
| `nhl_player_id` | integer | NHL player id. Consumers map this to their local player identity. |
| `stat_slug` | string | Joins to `stat_types[].slug`. |
| `stat_group` | string | `basic`, `on_ice`, or `expected`. |
| `window_key` | string | `season`, `last_5`, `last_10`, or `last_20`. |
| `window_games` | integer|null | Actual qualifying games represented by the row. |
| `start_date` | string|null | First game date in the row window when available. |
| `end_date` | string|null | Last game date in the row window when available. |
| `value` | number|null | Stat value. |
| `source_system` | string | Always `dynastyiq`. |
| `source_fetched_at` | string | Timestamp when DynastyIQ built the payload. |
| `metadata` | object | Extra row metadata, such as `nhl_team_id` where available. |

`player_stats[].value` is JSON numeric. Consumers must use the matching
`stat_types[].value_type` row for semantic typing. Whole-number decimal or
percentage values may decode as integers in PHP JSON clients, so `2` and `2.0`
must be treated as the same numeric value when the stat type is `decimal` or
`percentage`.

`player_stat_features[]` object:

| Field | Type | Meaning |
| --- | --- | --- |
| `league_abbrev` | string | Always `NHL`. |
| `season_key` | string | Season key for this feature row. |
| `nhl_player_id` | integer | NHL player id. |
| `stat_slug` | string | Stat being compared. |
| `stat_group` | string | Currently `expected`. |
| `window_key` | string | Current comparison window, currently `last_10`. |
| `baseline_window_key` | string | Baseline window, currently `season`. |
| `raw_value` | number|null | Recent-window value. |
| `per_game` | number|null | Reserved; currently null. |
| `per_60` | number|null | Reserved; currently null. |
| `baseline_value` | number|null | Season baseline value. |
| `baseline_per_game` | number|null | Reserved; currently null. |
| `baseline_per_60` | number|null | Reserved; currently null. |
| `deviation_absolute` | number|null | `raw_value - baseline_value`. |
| `deviation_percent` | number|null | Relative deviation from baseline. |
| `sample_games` | integer | Games in the recent sample. |
| `reliable_games_required` | integer | Games required for high confidence. |
| `coverage_ratio` | number | `sample_games / reliable_games_required`, capped at `1`. |
| `confidence_label` | string | `low`, `medium`, or `high`. |
| `confidence_score` | number | Confidence score from `0` to `1`. |
| `generated_at` | string | Feature generation timestamp. |
| `metadata` | object | Reserved extension field. |

`meta` object:

| Field | Type | Meaning |
| --- | --- | --- |
| `source_system` | string | Always `dynastyiq`. |
| `source_fetched_at` | string | Payload generation timestamp. |
| `season_key` | string | Requested season key. |
| `game_type` | integer | Requested NHL game type. |
| `stat_group` | string|null | Requested stat-group filter, if provided. |
| `window_key` | string|null | Requested window filter, if provided. |

## Stat Groups

| Group | Meaning |
| --- | --- |
| `basic` | Player boxscore and season-summary totals. |
| `on_ice` | Player on-ice counts while the player was on the ice. |
| `expected` | Shot-attempt probability outputs and derived xG/xSOG metrics. |

## Windows

DynastyIQ emits the same supported windows for `basic`, `on_ice`, and `expected` player stat rows when the player has qualifying data for that window. Goalie rows use the same endpoint, same `player_stats[]` shape, and distinct goalie stat slugs.

Consumers should ingest goalie rows exactly like skater rows. The row identity is
still `nhl_player_id + stat_slug + window_key` after resolving
`league_abbrev` and `season_key`; goalie rows are distinguished only by
`goalie_`-prefixed stat slugs and the referenced player.

| Window | Meaning |
| --- | --- |
| `season` | Full requested season and game type. |
| `last_5` | Most recent 5 qualifying player games in the requested season and game type. |
| `last_10` | Most recent 10 qualifying player games in the requested season and game type. |
| `last_20` | Most recent 20 qualifying player games in the requested season and game type. |

## Stat Slugs

| Slug | Group | Unit | Meaning |
| --- | --- | --- | --- |
| `games_played` | `basic` | `games` | Games played. |
| `goals` | `basic` | `goals` | Goals. |
| `assists` | `basic` | `assists` | Assists. |
| `points` | `basic` | `points` | Points. |
| `shots_on_goal` | `basic` | `shots` | Shots on goal. |
| `sat` | `basic` | `attempts` | Shot attempts. |
| `toi_seconds` | `basic` | `seconds` | Total time on ice in seconds. |
| `goalie_starts` | `basic` | `games` | Goalie starts. |
| `goalie_relief_appearances` | `basic` | `games` | Goalie relief appearances. |
| `goalie_wins` | `basic` | `wins` | Goalie wins, including overtime and shootout wins. |
| `goalie_losses` | `basic` | `losses` | Regulation goalie losses. |
| `goalie_ot_losses` | `basic` | `losses` | Overtime goalie losses. |
| `goalie_overtime_wins` | `basic` | `wins` | Overtime goalie wins. |
| `goalie_shootout_wins` | `basic` | `wins` | Shootout goalie wins. |
| `goalie_shootout_losses` | `basic` | `losses` | Shootout goalie losses. |
| `goalie_shots_against` | `basic` | `shots` | Goalie shots against. |
| `goalie_saves` | `basic` | `saves` | Goalie saves. |
| `goalie_goals_against` | `basic` | `goals` | Goalie goals against. |
| `goalie_save_percentage` | `basic` | `percent` | Saves divided by shots against. |
| `goalie_goals_against_average` | `basic` | `goals` | Goals against per 60 goalie TOI minutes. |
| `goalie_shutouts` | `basic` | `shutouts` | Goalie shutouts. |
| `goalie_quality_starts` | `basic` | `starts` | Goalie quality starts. |
| `goalie_really_bad_starts` | `basic` | `starts` | Goalie really bad starts. |
| `goalie_quality_start_percentage` | `basic` | `percent` | Quality starts divided by starts. |
| `on_ice_toi_seconds` | `on_ice` | `seconds` | On-ice time in seconds. |
| `on_ice_gf` | `on_ice` | `goals` | Goals for while on ice. |
| `on_ice_ga` | `on_ice` | `goals` | Goals against while on ice. |
| `on_ice_sf` | `on_ice` | `shots` | Shots for while on ice. |
| `on_ice_sa` | `on_ice` | `shots` | Shots against while on ice. |
| `on_ice_satf` | `on_ice` | `attempts` | Shot attempts for while on ice. |
| `on_ice_sata` | `on_ice` | `attempts` | Shot attempts against while on ice. |
| `ixg` | `expected` | `goals` | Individual expected goals. |
| `xsog` | `expected` | `shots` | Expected shots on goal. |
| `xg_per_sat` | `expected` | `percent` | Expected goals per shot attempt. |
| `xsog_per_sat` | `expected` | `percent` | Expected shots on goal per shot attempt. |
| `sog_minus_xsog` | `expected` | `shots` | Actual shots on goal above expected shots on goal. |
| `goals_minus_ixg` | `expected` | `goals` | Actual goals above individual expected goals. |
| `ixg_share` | `expected` | `percent` | Player share of team individual xG. |
| `on_ice_xgf` | `expected` | `goals` | Expected goals for while on ice. |
| `on_ice_xga` | `expected` | `goals` | Expected goals against while on ice. |
| `on_ice_xg_pct` | `expected` | `percent` | On-ice xG share: xGF / (xGF + xGA). |
| `on_ice_xg_diff` | `expected` | `goals` | On-ice xGF minus xGA. |
| `goalie_sata` | `expected` | `attempts` | Shot attempts against assigned to the goalie in net. |
| `goalie_xga` | `expected` | `goals` | Expected goals against assigned to the goalie in net. |
| `goalie_xsoga` | `expected` | `shots` | Expected shots on goal against assigned to the goalie in net. |
| `goalie_xsaves` | `expected` | `saves` | Expected saves: `goalie_xsoga - goalie_xga`. |
| `goalie_gsax` | `expected` | `goals` | Goals saved above expected: `goalie_xga - actual goals against`. |
| `goalie_xsave_percentage` | `expected` | `percent` | Expected save percentage: `goalie_xsaves / goalie_xsoga`. |

## Ingestion Order

1. Resolve `league_abbrev` to the consumer's local league identity.
2. Upsert `season` by `league_id + season_key`.
3. Upsert `stat_types` by `league_id + slug`.
4. Resolve each `player_stats[].nhl_player_id` to the consumer's local player identity.
5. Resolve each `player_stats[].stat_slug` to the consumer's local stat-type identity.
6. Upsert `player_stats`; goalie rows follow the same path as skater rows and should not use a separate goalie table.
7. Resolve and upsert `player_stat_features`.

Rows with unknown `nhl_player_id` should be skipped or quarantined until the consumer imports the missing player reference row.

## Upsert Keys

| Target table | Upsert identity |
| --- | --- |
| `seasons` | `league_id + season_key` |
| `nhl_stat_types` | `league_id + slug` |
| `nhl_player_stats` | `league_id + season_id + player_id + nhl_stat_type_id + window_key` |
| `nhl_player_stat_features` | `league_id + season_id + player_id + nhl_stat_type_id + window_key + baseline_window_key` |

## Consumption Example

Pseudo-code:

```php
$statGroups = ['basic', 'on_ice', 'expected'];
$windowKeys = ['season', 'last_5', 'last_10', 'last_20'];

foreach ($statGroups as $statGroup) {
    foreach ($windowKeys as $windowKey) {
        $payload = $client->get('/api/nhl-season-stats', [
            'season' => '20252026',
            'game_type' => 2,
            'stat_group' => $statGroup,
            'window_key' => $windowKey,
        ]);

        ingestDynastyIqSeasonStatsPayload($payload);
    }
}
```

## Notes

- DynastyIQ intentionally sends `league_abbrev`, not `league_id`. Each consumer owns its local league identifiers.
- Expected stats require DynastyIQ xG and xSOG predictions for the requested season.
- On-ice expected stats require DynastyIQ event-to-shift links.
- A row is emitted only when the player has qualifying data for that stat/window.
- Goalie expected stats require shot-attempt facts with `goalie_player_id` and scored xG/xSOG predictions.
- Feature rows currently compare recent `last_10` expected-rate values against the season baseline.
- Consumers should normalize received numeric values according to `stat_types[].value_type`; JSON decoding may not preserve a float type for whole-number decimal values.

## NHL Starting Goalies Endpoint

This endpoint returns the latest projected or confirmed starting-goalie
observation for each team and game on the requested date. It exposes both flat
goalie rows and matchup-grouped game rows from the same underlying observations.

Selection preserves confirmed-over-expected priority. Official confirmed starters
rank first; within expected reports, game-specific lineup G1 evidence takes
precedence over RotoWire expectations, even if RotoWire was fetched more recently.
Within the same priority, the most recently fetched observation wins, with its
record id breaking timestamp ties.

For split-squad dates, RotoWire observations assigning the same goalie to more
than one game for that team are withheld as ambiguous. This check also applies
when requesting a single `nhl_game_id`. Raw observations remain stored, but an
ambiguous row is not returned as an expected or confirmed starter. A missing row
means no eligible observation, not that the team has no goalie. Predictions and
game cards use the same evidence rules and do not use team-level workload guesses
to fill missing starters when the team plays multiple games on the date.

```http
GET /api/nhl-starting-goalies?date=2026-09-19
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

Production URL:

```http
https://dynastyiq.com/api/nhl-starting-goalies?date=2026-09-19
```

Local URL:

```http
http://dynastyiq.test/api/nhl-starting-goalies?date=2026-09-19
```

Required scope:

```text
nhl-stats:read
```

### Query Parameters

| Parameter | Required | Example | Meaning |
| --- | --- | --- | --- |
| `date` | No | `2026-09-19` | NHL game date in `YYYY-MM-DD` format. Defaults to today when neither filter is supplied. |
| `nhl_game_id` | No | `2026020001` | Return observations for one DynastyIQ NHL game and derive the date from that game. |

`date` and `nhl_game_id` are mutually exclusive. Supplying both returns a
validation error.

### Response Shape

```json
{
  "starting_goalies": [
    {
      "nhl_game_id": 2026020001,
      "game_date": "2026-09-19",
      "start_time_utc": "2026-09-19T23:00:00+00:00",
      "team_abbrev": "MTL",
      "opponent_abbrev": "TOR",
      "is_home": false,
      "nhl_player_id": 8484170,
      "player_name": "Jacob Fowler",
      "status": "expected",
      "provider": "rotowire",
      "observed_at": "2026-09-18T20:29:00+00:00",
      "season_stats": {
        "season_key": "20252026",
        "games_played": 30,
        "goals_against_average": 3.01,
        "save_percentage": 0.901
      }
    },
    {
      "nhl_game_id": 2026020001,
      "game_date": "2026-09-19",
      "start_time_utc": "2026-09-19T23:00:00+00:00",
      "team_abbrev": "TOR",
      "opponent_abbrev": "MTL",
      "is_home": true,
      "nhl_player_id": 8475683,
      "player_name": "Sergei Bobrovsky",
      "status": "confirmed",
      "provider": "rotowire",
      "observed_at": "2026-09-18T20:29:00+00:00",
      "season_stats": {
        "season_key": "20252026",
        "games_played": 54,
        "goals_against_average": 2.77,
        "save_percentage": 0.912
      }
    }
  ],
  "games": [
    {
      "nhl_game_id": 2026020001,
      "game_date": "2026-09-19",
      "start_time_utc": "2026-09-19T23:00:00+00:00",
      "away_team_abbrev": "MTL",
      "home_team_abbrev": "TOR",
      "away_team_logo": "https://assets.nhle.com/logos/nhl/svg/MTL_light.svg",
      "home_team_logo": "https://assets.nhle.com/logos/nhl/svg/TOR_light.svg",
      "away_goalie": {
        "nhl_game_id": 2026020001,
        "game_date": "2026-09-19",
        "start_time_utc": "2026-09-19T23:00:00+00:00",
        "team_abbrev": "MTL",
        "opponent_abbrev": "TOR",
        "is_home": false,
        "nhl_player_id": 8484170,
        "player_name": "Jacob Fowler",
        "status": "expected",
        "provider": "rotowire",
        "observed_at": "2026-09-18T20:29:00+00:00",
        "season_stats": {
          "season_key": "20252026",
          "games_played": 30,
          "goals_against_average": 3.01,
          "save_percentage": 0.901
        }
      },
      "home_goalie": {
        "nhl_game_id": 2026020001,
        "game_date": "2026-09-19",
        "start_time_utc": "2026-09-19T23:00:00+00:00",
        "team_abbrev": "TOR",
        "opponent_abbrev": "MTL",
        "is_home": true,
        "nhl_player_id": 8475683,
        "player_name": "Sergei Bobrovsky",
        "status": "confirmed",
        "provider": "rotowire",
        "observed_at": "2026-09-18T20:29:00+00:00",
        "season_stats": {
          "season_key": "20252026",
          "games_played": 54,
          "goals_against_average": 2.77,
          "save_percentage": 0.912
        }
      }
    }
  ],
  "meta": {
    "date": "2026-09-19",
    "count": 2,
    "generated_at": "2026-09-18T20:30:00+00:00"
  }
}
```

`games[].away_goalie` and `games[].home_goalie` contain the complete
corresponding object from `starting_goalies[]`. Either goalie may be `null`
when no observation is available for that side.

### Goalie Fields

| Field | Type | Meaning |
| --- | --- | --- |
| `nhl_game_id` | integer|null | Canonical NHL game identifier when the observation resolved to a scheduled game. |
| `game_date` | string | NHL schedule date in `YYYY-MM-DD` format. |
| `start_time_utc` | string|null | Canonical game start as an ISO 8601 UTC timestamp. |
| `team_abbrev` | string | NHL team abbreviation represented by this goalie row. |
| `opponent_abbrev` | string|null | Opposing NHL team abbreviation. |
| `is_home` | boolean|null | Whether this goalie belongs to the scheduled home team. |
| `nhl_player_id` | integer|null | Canonical NHL player identifier; null when player identity is unresolved. |
| `player_name` | string | Provider-reported goalie name retained even when identity resolution fails. |
| `status` | string | Current observation status: `confirmed`, `expected`, or `unknown`. |
| `provider` | string | Source provider for the observation. |
| `observed_at` | string|null | ISO 8601 timestamp when DynastyIQ fetched the observation. |
| `season_stats` | object|null | Regular-season goalie baseline selected for the game context; null when qualifying summaries are unavailable. |

`season_stats` contains `season_key`, `games_played`,
`goals_against_average`, and `save_percentage`. Preseason games use the prior
season's regular-season results. Regular-season and playoff games use the
game's current season regular-season results.

### Consumption Guidance

- Use `games[]` when processing a scheduled matchup or preparing a prediction.
- Use `starting_goalies[]` when performing team-oriented or row-oriented upserts.
- Resolve goalies by `nhl_player_id`; do not use `player_name` as a durable identity key.
- A resolved goalie may currently be assigned outside the NHL, particularly during preseason; the canonical `nhl_player_id` remains authoritative.
- Treat `expected` as projected evidence and `confirmed` as stronger third-party evidence.
- Treat a null goalie or null `nhl_player_id` as unresolved rather than guessing an identity.
- Store and compare `observed_at` so older observations do not overwrite newer state.
- All timestamps are ISO 8601. `start_time_utc` is canonical UTC; timezone localization is presentation-only.
- An empty response for a date means DynastyIQ has no imported goalie observations for that date. It does not prove that no NHL games are scheduled.

Example game-specific request before generating a prediction:

```http
GET /api/nhl-starting-goalies?nhl_game_id=2026020001
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

## NHL Anticipated Lineups Endpoint

Returns the latest source-consensus lineup for each team. With no parameters it defaults to today. Supply either `date=YYYY-MM-DD` or `nhl_game_id`, never both.

```http
GET /api/nhl-anticipated-lineups?nhl_game_id=2026020001
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

```json
{
  "anticipated_lineups": [
    {
      "nhl_game_id": 2026020001,
      "team_id": 10,
      "team_abbrev": "TOR",
      "evidence_status": "corroborated",
      "source_count": 2,
      "first_observed_at": "2026-09-19T13:10:00+00:00",
      "last_observed_at": "2026-09-19T13:22:00+00:00",
      "players": [
        {
          "player_id": 123,
          "nhl_player_id": 8470001,
          "player_name": "Example Player",
          "lineup_role": "forward",
          "line_key": "F1",
          "slot_index": 1,
          "power_play_unit": 1,
          "penalty_kill_unit": null,
          "resolution_status": "resolved"
        }
      ],
      "sources": [
        {
          "source_id": 4,
          "name": "Example Reporter",
          "handle": "example",
          "platform": "x",
          "post_url": "https://x.com/example/status/1",
          "published_at": "2026-09-19T13:05:00+00:00",
          "observed_at": "2026-09-19T13:10:00+00:00",
          "engagement": { "likes": 25, "replies": 2, "reposts": 4, "views": 3200 }
        }
      ]
    }
  ],
  "meta": {
    "date": "2026-09-19",
    "nhl_game_id": 2026020001,
    "count": 2,
    "generated_at": "2026-09-19T13:25:00+00:00"
  }
}
```

`team_id` is the canonical `nhl_teams.nhl_id`. Use `nhl_game_id + team_id` as the current-lineup upsert key and `nhl_player_id` as the durable player identity. `official` means the NHL gamecenter boxscore supplied a complete game roster, `reported` means one public source, `corroborated` means two distinct public sources, and `strongly_corroborated` means at least three. Unresolved names remain in the payload and must not be silently substituted.

Before searching X, DynastyIQ checks `GET https://api-web.nhle.com/v1/gamecenter/{game-id}/boxscore` for each queued team. A complete official roster of twelve forwards and six defensemen is persisted as `official` and suppresses X discovery for that game/team. A goalie carrying the NHL `starter: true` flag is recorded as confirmed starting-goalie evidence. The X fallback runs only when that official roster is absent or incomplete.

For preseason games, newly evaluated X lineup posts must identify game context:
“tonight” or a matching explicit game date and opponent somewhere in the full
caption or extracted text, before or after the roster. Game-specific morning-skate
reports qualify; generic practice groups do not. Manual submissions and official
NHL rosters are exempt; regular-season and playoff discovery are unchanged.
This discovery filter does not retroactively rewrite existing observations.

The prediction endpoint accepts an `official`, `reported`, `corroborated`, or `strongly_corroborated` lineup when all eighteen skaters resolve uniquely. Otherwise DynastyIQ uses its existing projected-roster fallback. Explicitly reported PP/PK units are returned as `power_play_unit` and `penalty_kill_unit`; null means the source did not report the unit.

## NHL Game Predictions Endpoint

This endpoint returns a compact projected matchup prediction for one scheduled
NHL game.

```http
GET /api/nhl-game-predictions?nhl_game_id=2026020001
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

Required scope:

```text
nhl-stats:read
```

Every successful prediction payload includes `prediction_available`. Consumers
must check this field before reading prediction or market output.

**Saved predictions are returned first for every game date.** The API reads the
latest successful saved prediction for that game (highest revision ID), whether
published by the API or an admin run, and returns it immediately with HTTP 200.
`meta.predicted_at` is the saved calculation timestamp in ISO 8601 format, not the
request time. `meta.prediction_revision_id` identifies that calculation. Consumers
can use this timestamp to decide when to request the payload again; a later request
returns a newer revision if a separate prediction run has published one.

This saved read does not consult response-cache freshness, prepare dependencies,
rebuild Matchup or recalculate the forecast. Lineup/injury differences may queue
a separate refresh after the response, as described below. Changed
model/lineup evidence and `force_refresh=1` do not delay or replace the saved
response. Model and goalie parameters do not recalculate saved predictions.
Explicit market selectors and line parameters price the requested markets from
the saved forecast as described below. Prior failed
or unavailable attempts do not hide the latest successful revision. Saved scores,
probabilities, Matchup, `days_away` and public confidence remain frozen; the usual
public-confidence response mapping still applies. No `is_override` bypass exists.

**Requested markets on saved predictions:** `markets[]`, `puckline`,
`puckline_spreads[]`, `total` and `total_lines[]` are honored even when the saved
prediction originally contains only moneyline rows. This is response-only
pricing from the same saved scores, not another prediction run. Existing
moneyline probabilities and odds remain unchanged; newly requested market rows
use the saved forecast's algorithm provenance and public confidence. Scores,
Matchup, frozen `prediction_lineups`, `days_away`, `meta.prediction_revision_id` and `meta.predicted_at`
retain their original values. No new revision, cache refresh or preparation job
is created. The same behavior applies to historical saved games.

Use saved unrounded selection goals when present, retaining older forecasts'
existing total normalization. Older payloads without unrounded values use their
saved displayed scores. If a requested market cannot be priced because the saved
forecast lacks usable scoring/team evidence, return HTTP 422 with `errors.markets`
rather than manufacturing values or starting another forecast. With no market
selectors or line parameters, return the saved publication's market list unchanged.

**Upcoming lineup/injury refresh:** a saved forecast containing a now-unavailable
participant/starter still returns HTTP 200 with its original timestamp and
`meta.refresh_pending: true`. Current lineup fields omit invalid rosters; the
frozen prediction participants remain under `prediction_lineups`. A deduplicated
refresh is requested after the response, and completed injury imports also queue
updates for affected existing upcoming forecasts. No historical game is recalculated.
An incomplete or injury-incompatible roster is never accepted for a new forecast.

**When no saved prediction exists:** today/future games retain the existing
calculation/preparation process below. For dates before today in
`America/Toronto`, HTTP 200 returns `prediction_available: false`,
`reason: historical_prediction_not_found`, `prediction: null`, and empty
`market_probabilities` and `reasons`, with no preparation or continuation.
Authentication and request validation still apply. Independent admin/worker
prediction runs remain available and publish new immutable revisions; these runs
do not block API reads of an already saved prediction.

New calculations are durably archived before publication. Each gets a new revision
ID and calculation timestamp. Saved reads retain both. No migration is required.

For the calculation path used only when no successful saved prediction exists,
`meta.cache` is `fresh` for a current cached or synchronous response and `stale`
for an eligible response with a queued refresh. This cache field is not supplied
by the saved-revision read; use `meta.predicted_at` to assess the saved output's age.
The underlying shared calculation cache retains its one-minute fresh and
three-hour stale windows, source fingerprints and independent worker behavior.

`force_refresh` remains an optional validated boolean (`1`/`0`, default false).
It bypasses response-cache reuse only when the API has no saved prediction and
is eligible to calculate. It never forces replacement of an existing saved
prediction. Request a separate prediction run to publish newer results.

Only one build per game runs under the shared 180-second build-lock lease.
When no saved prediction exists and pregame context or prepared inputs are missing, another build owns the lock,
or source inputs change during calculation, DynastyIQ queues the required work
and returns HTTP `202` with `Retry-After: 15`:

```json
{
  "status": "preparing",
  "prediction_available": false,
  "nhl_game_id": 2026020001,
  "message": "Pregame context and prediction inputs are being prepared.",
  "retry_after": 15
}
```

### Live prediction status for partner progress bars

Every HTTP 200 prediction response and HTTP 202 preparing response includes an
additive `prediction_status` object. It reads the latest tracked attempt for this
game, across admin, API, automatic, lineup and injury triggers. It does not scan
historical inputs, open checkpoints, run predictions, or admit additional work.
Existing calculation admission and retry behavior is unchanged.

A saved forecast remains HTTP 200 and retains all of its existing fields even
when a replacement is queued, running, failed or unavailable. Read
`prediction_available` to know whether this response contains a usable forecast;
read `prediction_status.status` for the latest attempt. An active replacement's
completion timestamp is null; the previous forecast's timestamp remains in
`meta.predicted_at` and `prediction_status.prediction_completed_at`.

| Status field | Type / units | Meaning |
|---|---|---|
| `nhl_game_id` | integer | Requested game; activity from other games is excluded. |
| `attempt_id`, `run_id` | integer or null | Latest tracked attempt and parent run. Legacy saved publications may have neither. |
| `status` | string | Existing queued/running/completed/unavailable/failed lifecycle; display these as Queued, Running, Completed, Unavailable, Failed. |
| `stage` | string | Current preparation/calculation stage; terminal attempts use their terminal status. Stage keys follow the operational activity enum in `docs/ENUMS.md`. |
| `trigger_source` | string or null | Existing trigger enum; null when no tracked attempt exists. |
| `processed_count`, `total_count` | integer; total nullable | Work processed in the current stage and that stage's known denominator. These are not deliveries or an overall game-completion count. |
| `progress_scope` | string | Always `stage`. |
| `stage_progress_percent` | number or null; 0–100 | Active stage's processed count divided by its positive known total, multiplied by 100 and rounded to two decimals. Clamped for visual display; original counts remain intact. Null for unknown/zero totals and terminal stages. |
| `progress_indeterminate` | boolean | True for queued/running work without a usable stage total. Show an animated waiting bar. |
| `deliveries` | integer | Worker pickups, including successful checkpoint continuations. |
| `retries` | integer | Recorded retryable exceptions, independent from normal deliveries. |
| `recoveries` | integer | Recorded abandoned-worker replacements. |
| `elapsed_seconds` | integer or null | Wall time since admission, including queue/preparation/retries. Frozen at the attempt's recorded finish; null when timing is unknown. |
| `queued_at`, `started_at`, `last_activity_at` | ISO 8601 UTC or null | Attempt admission, first worker start and most recent heartbeat. |
| `finished_at` | ISO 8601 UTC or null | Latest attempt's terminal finish, including failures/unavailable attempts. |
| `completed_at` | ISO 8601 UTC or null | Successful attempt completion only. For a legacy saved publication without a tracker, use its original prediction timestamp. |
| `prediction_revision_id` | integer or null | Saved forecast accompanying HTTP 200; null when there is no saved forecast. Bound to the returned revision even if another publication occurs during the request. |
| `prediction_completed_at` | ISO 8601 UTC or null | Original publication timestamp of that saved forecast, identical to `meta.predicted_at`. |

Example HTTP 202 response during historical-input processing:

```json
{
  "status": "preparing",
  "prediction_available": false,
  "nhl_game_id": 2026020394,
  "message": "Pregame context and prediction inputs are being prepared.",
  "retry_after": 15,
  "prediction_status": {
    "nhl_game_id": 2026020394,
    "attempt_id": 402,
    "run_id": 91,
    "status": "running",
    "stage": "history",
    "trigger_source": "api",
    "processed_count": 1725,
    "total_count": 3000,
    "progress_scope": "stage",
    "stage_progress_percent": 57.5,
    "progress_indeterminate": false,
    "deliveries": 257,
    "retries": 0,
    "recoveries": 0,
    "elapsed_seconds": 730,
    "queued_at": "2026-11-25T13:00:00+00:00",
    "started_at": "2026-11-25T13:00:02+00:00",
    "last_activity_at": "2026-11-25T13:12:10+00:00",
    "finished_at": null,
    "completed_at": null,
    "prediction_revision_id": null,
    "prediction_completed_at": null
  }
}
```

On completion, the existing full HTTP 200 forecast/market/lineup payload gains
this block (the forecast itself is unchanged):

```json
{
  "prediction_status": {
    "nhl_game_id": 2026020394,
    "attempt_id": 402,
    "run_id": 91,
    "status": "completed",
    "stage": "completed",
    "trigger_source": "api",
    "processed_count": 0,
    "total_count": null,
    "progress_scope": "stage",
    "stage_progress_percent": null,
    "progress_indeterminate": false,
    "deliveries": 345,
    "retries": 0,
    "recoveries": 0,
    "elapsed_seconds": 900,
    "queued_at": "2026-11-25T13:00:00+00:00",
    "started_at": "2026-11-25T13:00:02+00:00",
    "last_activity_at": "2026-11-25T13:15:00+00:00",
    "finished_at": "2026-11-25T13:15:00+00:00",
    "completed_at": "2026-11-25T13:15:00+00:00",
    "prediction_revision_id": 1001,
    "prediction_completed_at": "2026-11-25T13:14:59+00:00"
  }
}
```

Gner8 should display `status` and `stage`, use a determinate bar only for a known
`stage_progress_percent`, and otherwise animate while
`progress_indeterminate` is true. A stage transition can reset that percentage;
it never represents progress through the whole prediction. Completed status can
render a completed bar independently of the stage percentage. Poll the existing
endpoint; 202 keeps `Retry-After: 15`. With a saved prediction, HTTP 200 still
returns the forecast immediately and carries live replacement activity.

For a legacy saved prediction without a tracker, status is completed and unknown
activity/counters/timing remain null or zero. An existing game with neither a
saved forecast nor an attempt is presented as queued, without inventing an
attempt ID or timestamps. Past-date reads with no forecast and no attempt retain
`historical_prediction_not_found` and report unavailable; they enqueue nothing.
A publication appearing just after a 202 was generated may already be reflected
in its live status; request the endpoint again to retrieve that completed
forecast. Raw errors, request inputs, worker ownership tokens and internal
confidence are not exposed. Status is response-only and is never written into
an immutable forecast or its response cache. No new migration is required.

Successful game predictions additionally expose:

| Field | Meaning |
| --- | --- |
| `prediction.days_away` | Stored completed-game context lag: maximum of the two teams’ uncovered completed regular-season games since their newest eligible shared same-model context source cutoff. Current coverage is `0`, even for future games or an older returning-player snapshot. Existing saved revisions retain their original values; missing game/model identity is null. |
| `prediction.public_confidence_score` | Public confidence rating: `50 + 1.1 × (P − 50) + 0.2 × (I − 55) − 2 × max(0, days_away)`, where P is the selected team’s win probability expressed from 0–100 and I is internal confidence. Rounded to two decimals, with no artificial ceiling or floor. Older revisions or missing required inputs may be null. |
| `prediction.confidence_score` | Public confidence, identical to `prediction.public_confidence_score` on the partner API. Internal confidence remains in stored revisions and admin views; it is not returned in this API field. |
| `inputs.context.context_mode` | `exact_game` for today/past-date preparation; `latest_available` for future dates. |

API serialization replaces only the outward game/market confidence values. It does
not change calculations, cached revision contents, probabilities or qualification.
`prediction.confidence_inputs`, `teams.*.input_confidence_score` and private
confidence-component envelopes are omitted. Game-level public confidence is not
a player or goalie evidence-quality score.

For today, missing exact-game context follows the normal queued build. For tomorrow
and later, predictions skip target-context building and reuse the latest committed
context available now within the selected SAT model. The upcoming anticipated
lineup, starters, opponent and scheduled rest/density remain game-specific. Missing
personal snapshots retain the existing personal-history/Train/league fallback.
Future prepared inputs refresh when committed context changes or the Toronto date
changes. An explicit later recalculation appends a new revision; prior calculations
and their stored horizons are preserved. This does not schedule automatic daily
prediction recalculations. Public confidence deducts two points per day away; historical negative horizons receive no timing bonus. It is a presentation rating, separate from the probability of winning, and does not affect picks or scores.

Prediction continues automatically after the dependencies finish. Poll the same
endpoint after the indicated delay, using bounded retries. HTTP `202` is pending
work, not an unqualified pick; it contains no new prediction revision. HTTP `200`
with `prediction_available: true` contains the published prediction and revision.
`force_refresh=1` uses this same preparation flow when dependencies are missing.
An existing healthy successful saved prediction is returned immediately, even if current inputs would need preparation for a separate recalculation. Upcoming injury conflicts follow the injury-safety exception above.
Queue admission failures remain service errors. This does not create a G8 UI
control automatically.

During preseason (`game_type: 1`), DynastyIQ publishes a prediction only when
both teams have a complete official NHL roster or a complete reported lineup
whose 18 skaters resolve canonically. A missing lineup does not turn the request
into an API error. Before withholding the prediction, DynastyIQ checks the live
NHL gamecenter boxscore for every missing team, persists any complete official
roster, and reevaluates both sides. If either side remains unresolved, the
endpoint returns HTTP `200` with
`prediction_available: false`, `reason: preseason_lineup_unresolved`, and the
affected abbreviations in `missing_lineups`.

That evidence-only response preserves any available reported lineup and goalie
evidence. For each missing side, `teams.*.roster` contains the ordinary fallback
roster only as a preview and `teams.*.lineup_source` is `projected_roster`.
`prediction` is null and `market_probabilities` and `reasons` are empty, so a
consumer must not publish a predicted score, probability, bet, or value index.
Regular-season roster fallback behavior is unchanged.

```json
{
  "prediction_available": false,
  "reason": "preseason_lineup_unresolved",
  "missing_lineups": ["NYI"],
  "game": {
    "nhl_game_id": 2026010001,
    "game_type": 1,
    "away_team_abbrev": "NYI",
    "home_team_abbrev": "NJD"
  },
  "inputs": {
    "away_lineup_source": "projected_roster",
    "home_lineup_source": "anticipated_lineup"
  },
  "prediction": null,
  "market_probabilities": [],
  "goalies": {
    "away": null,
    "home": { "nhl_player_id": 8476433 }
  },
  "anticipated_lineups": {
    "away": null,
    "home": { "players": [] }
  },
  "teams": {
    "away": {
      "team_abbrev": "NYI",
      "lineup_source": "projected_roster",
      "roster": []
    },
    "home": {
      "team_abbrev": "NJD",
      "lineup_source": "anticipated_lineup",
      "roster": []
    }
  },
  "reasons": []
}
```

### Matchup statistics

Every HTTP 200 prediction response includes a top-level `matchup` block, including
fresh or stale cached predictions and responses without an available pick. This
is the same descriptive statistics reader as the game page's Matchup tab; it does
not adjust scores, probabilities, qualification or confidence. Existing immutable
prediction revisions are unchanged: the API attaches this block when responding.
The HTTP 202 preparing response retains its existing envelope and adds the live `prediction_status` block described below.

```json
{
  "matchup": {
    "through_date": "2026-11-04",
    "head_to_head_limit": 10,
    "expected_pending": false,
    "away": {
      "team_id": 1,
      "team_abbrev": "BUF",
      "form": {
        "gp": 12, "wins": 7, "losses": 4, "otl": 1,
        "l5_gp": 5, "l5_wins": 3, "l5_losses": 1, "l5_otl": 1,
        "l10_gp": 10, "l10_wins": 6, "l10_losses": 3, "l10_otl": 1,
        "h2h_gp": 10, "h2h_wins": 4, "h2h_losses": 5, "h2h_otl": 1,
        "gf_gp": 3.25, "ga_gp": 2.75,
        "xgf_gp": 3.14, "xga_gp": 2.78,
        "pp_pct": 25.0, "pk_pct": 80.0,
        "l5_pp_pct": 30.0, "l5_pk_pct": 85.0,
        "l10_pp_pct": 27.5, "l10_pk_pct": 82.5,
        "pp_opps_gp": 3.0, "pp_opps_allowed_gp": 3.25
      }
    },
    "home": { "team_id": 21, "team_abbrev": "COL", "form": {} }
  }
}
```

The shortened home example has the same form keys as away in actual responses.
`team_id` is the NHL team ID. Both sides are always present. Percentage fields use
0–100; per-game fields are numeric averages. Missing rates remain `null`, and true
zeros remain zero. Records use separate W/L/OTL counts with the actual recorded
REG/OT/SO ending; rule-enabled schedule flags do not classify overtime losses.

- Season form includes only completed results in the target season and game type,
  strictly before the requested game's calendar date. `through_date` is the day
  before that date, not the timestamp of the forecast calculation.
- L5 records (`l5_gp`, `l5_wins`, `l5_losses`, `l5_otl`) use the team's last five
  such games and correspond to the Matchup screen. L10 fields remain available
  for compatibility.
- L10 records use the team's last ten such games; `l10_gp` reports the actual
  available count.
- H2H records use at most ten prior completed meetings between these two teams,
  across seasons of the same game type. `h2h_gp` reports the actual available count.
- PP% divides summed PP goals by summed own opportunities. PK% is one minus
  summed opponent PP goals divided by summed opponent opportunities. PP opportunities
  for/allowed per game divide those respective opportunity totals by team GP.
- `form.l5_pp_pct`, `l5_pk_pct`, `l10_pp_pct`, and `l10_pk_pct` add the team's
  Last 5/Last 10 PP success and PK success percentages on the 0–100 scale. Sum PP
  goals and own opportunities before dividing for PP%; PK% is 100 times one minus
  summed opponent PP goals divided by opponent opportunities. These windows use
  completed prior games of the same game type, continuing into the immediately
  previous season when fewer than 5/10 current-season games exist. If fewer games
  exist across those seasons, use the available sample. Missing required fields
  anywhere in a window or zero total opportunities leave that percentage null;
  retain observed zero PP success and 100% PK success. Existing season `pp_pct` and
  `pk_pct`, current-season record windows and opportunity averages are unchanged.
  New prediction revisions freeze these four fields in Matchup; older revisions
  are not backfilled. API consumers obtain them on the next calculation.
- `form.gf_gp`, `ga_gp`, `xgf_gp` and `xga_gp` retain their season scope for compatibility.
  The Matchup screen now reads `form.scoring_trend` for these four rows. It includes
  `games` (L5 sample size), `season_games`, `norm_period` (`season_to_date` at 10+
  completed games, otherwise `last_season`), and `norm_games`. Each rate key contains
  `{ "value": 4.2, "norm": 3.5, "change_pct": 20.0 }`. L5 continues into the prior
  season when needed. Percentage changes are relative, not percentage-point gaps;
  missing or zero norms have null change. GF/GA reuse committed matching context
  where present, otherwise completed stored scores.
- xGF/GP and xGA/GP read prepared statistics only. Matchup sums available scored xG
  and divides by the full window GP, ignoring missing ratings rather than hiding
  a partially rated average. This can understate xG; entirely unrated windows
  remain unavailable. Existing statistics dashboard coverage policies are unchanged.
  New completed predictions require numeric season and L5 xGF/xGA for both teams.
  When historical expected values need preparation, the prediction endpoint returns
  HTTP `202` preparing and publishes no revision until its existing background worker
  finishes. This requirement applies to requested predictions in every game state;
  it does not fetch live target statistics or use target outcomes. Entirely unrated
  required windows return HTTP `422` with an actionable `errors.matchup` explanation,
  rather than a completed prediction with blanks. Public browser Matchup requests
  retain their independent bounded background-preparation behavior.

For new completed predictions, `matchup.expected_pending` is `false`. Matchup is
frozen with the prediction in the revision's existing payload and bounded by
`through_date`. Cache hits and later API reads return that same snapshot, even
after public-page cache expiry or invalidation. A new calculation refreshes both
prediction and Matchup together; earlier revisions are never rewritten. The
prediction's identity and calculation time remain in `meta`. Evidence-only
responses may still include current descriptive Matchup with unavailable values.

### Query Parameters

| Parameter | Required | Meaning |
| --- | --- | --- |
| `nhl_game_id` | Yes | NHL game id from DynastyIQ `nhl_games`. |
| `source_season_id` | No | Override source season for projections. |
| `target_season_id` | No | Override target projection season. |
| `projection_version` | No | Override skater projection version. |
| `toi_projection_version` | No | Override skater TOI projection version. |
| `goalie_projection_version` | No | Override goalie performance projection version. |
| `away_goalie_id` | No | Override away starting goalie NHL player id. |
| `home_goalie_id` | No | Override home starting goalie NHL player id. |
| `markets[]` | No | Optional market filter. Supported values are `moneyline`, `puckline`, and `total`. |
| `puckline` | No | Single puckline spread to price. Must be nonzero. DynastyIQ normalizes sign from the projected favorite. |
| `puckline_spreads[]` | No | Multiple puckline spreads to price. Each value must be nonzero. |
| `total` | No | Single full-game total line to price. Must be greater than `0`. |
| `total_lines[]` | No | Multiple full-game total lines to price. Each value must be greater than `0`. |

If goalie ids are omitted, DynastyIQ derives starters from projected goalie
starts. If either starter cannot be resolved to a usable goalie performance
projection, the endpoint returns a validation error and does not emit a
prediction.

For a new calculation with no market parameters, DynastyIQ emits full-game moneyline rows
only. Saved reads without market parameters retain their original market list.
If `puckline`, `puckline_spreads[]`, `total`, or `total_lines[]` are
provided without `markets[]`, moneyline remains included and the requested
line-based markets are added. If `markets[]` is provided, only those requested
markets are emitted.

Default line values are used only when the market is requested without an
explicit line:

| Market | Default |
| --- | --- |
| `puckline` | `1.5` goals |
| `total` | `6.0` goals |

### Headline Payload

Every successful response includes a top-level `pick_qualified` boolean.
It is `true` only when a production prediction is available and an Engine in the
Default stack qualifies the game using its Production Model's internal confidence
against the Engine's inclusive
confidence range and saved spread rule. Legacy Engines compare an absolute goal
difference; Engines from new discoveries compare percentage spread:
`100 × abs(home goals − away goals) / (home goals + away goals)`, at six-decimal
precision. The saved rule may require strictly greater or strictly less than its
threshold. Equality never qualifies. No API field names change; `goal_differential`
still reports goals, not a percentage.
Either an away or home lead qualifies. Exact ties and confidence outside that
range return `false`; when no Engine in the Default stack qualifies, the response
also has `pick_qualified: false` and `inputs.engine_id: null`. Its broader matchup
payload may still be available. Evidence-only responses with
`prediction_available: false` also return `pick_qualified: false`. Existing error
responses are unchanged.

This flag does not suppress predictions, scores or market probabilities, or
override the winner. A pair of displayed scores
can look tied while `pick_qualified` is true because qualification uses the
unrounded Production score gap rather than rounded display values.
It describes selection criteria, not a guaranteed win rate. Consumers use
`prediction.winner` for the selected side.

The `prediction` block contains the display headline:

| Field | Meaning |
| --- | --- |
| `predicted_score.away` | Away goals after normalizing each bucket by its participating offense/defense multipliers. |
| `predicted_score.home` | Home goals after the same normalization. |
| `predicted_total_goals` | Combined normalized game goals, summed before rounding. |
| `selection_score` | Original unrounded away/home weighted goals used for winner selection and moneyline/puckline probabilities. |
| `selection_goal_differential` | Original weighted home-minus-away gap used for selection. |
| `totals_normalization` | Configured offense/defense percentages and configured_divisor; away/home unrounded goals_per_game, effective divisor and bucket_divisors; a shared divisor only when both sides agree; and whether both normalized scores are available. |
| `winner` | Side selected using the original weighted scores before final goal normalization. |
| `goal_differential` | Home projected goals minus away projected goals. |
| `confidence_score` | Public confidence rating using the approved probability/internal-confidence/horizon formula above; identical to `public_confidence_score`, with no artificial ceiling or floor. |
| `goalie_edge` | Selected-starter goalie edge in goals saved per game. |

Final goal normalization leaves winner, win probability, confidence and qualification unchanged. For example, 150% offense plus 50% defense divides a matching bucket by 2. If its defensive match is missing, only 150% offense participated, so that bucket is divided by 1.5. Over/under uses the unrounded normalized team goals without dividing again. Empty bucket evidence or zero participating weights makes that side’s normalized score and the combined total unavailable, and total markets are omitted. Existing saved revisions retain their original outputs.

`goalie_edge.score` scale:

| Range | Meaning |
| --- | --- |
| `-0.05` to `+0.05` | Essentially even. |
| `-0.40` to `+0.40` | Normal practical range. |
| Positive | Home goalie edge. |
| Negative | Away goalie edge. |

The response also includes `goalies.away` and `goalies.home` with the forecast's
exact selected starters and SAT model. `projection_basis: sat_model_training_per_60`
and `comparison_minutes: 60` identify a standard full-game comparison, calculated
from stored training bucket totals divided by one shared exposure, times 3,600.
The existing `projected_xga_per_game`, `projected_ga_per_game` and
`projected_gsax_per_game` fields carry these sixty-minute equivalents. They are
diagnostic rates, not next-game GA or season workload forecasts. Season workload
and unavailable EV/PK projection fields remain null. Current venue team labels
come from the matchup rather than a historical profile's old team.

Newly calculated predictions also expose each selected goalie's existing weighted
contribution under `prediction.goalie_edge.components`:

| Field | Meaning |
| --- | --- |
| `away_value_per_game` | Away goalie's contribution, in goals saved per game. |
| `home_value_per_game` | Home goalie's contribution, in goals saved per game. |

Each value uses the unchanged edge formula: `0.70 * projected_gsax_per_game +
0.30 * matchup_value_per_game`. Missing terms contribute zero, exactly as they
already do in the overall edge. The current engine leaves matchup fit null, so
each contribution is `0.70 * projected_gsax_per_game`. These values are not win
probabilities or confidence percentages. Positive means a beneficial contribution;
negative means an adverse contribution. Home minus away equals `goalie_edge.score`
before independent four-decimal rounding. For example, away GSAx/G of `0.25` and
home GSAx/G of `-0.10` produce contributions of `0.1750` and `-0.0700`, and an
overall edge of `-0.2450` (away advantage).

Consumers can use these fields for individual goalie ratings instead of requiring
the separate `goalies.*.matchup_value_per_game`, which remains null when no matchup
fit is applied. Retain the existing `goalie_edge.available` and goalie projection
source checks: zero from missing evidence is not proof of a league-average goalie.
Scores, probabilities, confidence and edge weights are unchanged. Edge values
now reflect the selected SAT model's history. Existing saved
revisions retain their original payload and may lack these additive fields; API
reads do not rerun or rewrite them.

Successful season-stat syncs prepare the named production SAT model's goalie
rating snapshot on the projections queue. This reads stored goalie profiles and
does not rebuild legacy workload, season projections or G SAT Profiles. Automatic
refreshes do not substitute the September testing model. Ratings use only the same
retained Train-confidence >=50% buckets as predictions and all-strength profiles;
EV/PP/PK copies are not added again. Snapshots publish atomically and invalidate
after profile rebuild completion. Missing individual history remains unavailable
without failing preparation for other modeled goalies.

`prediction.goalie_edge.sat_model_run_id` and `comparison_minutes` also identify
the source and sixty-minute comparison. Legacy `goalie_projection_version` requests
remain accepted, but the custom-engine diagnostic edge always follows the forecast's
SAT model. A new prediction calculation is required to capture refreshed values;
saved API reads retain the original revision, edge and timestamp.

`teams.away.dressed_roster[]` and `teams.home.dressed_roster[]` add the listed
goalies to each team's skater roster. `teams.*.roster[]` remains skater-only for
backward compatibility. Listed goalies have `lineup_role: goalie`, `line_key: G`,
`slot_index: 1` (G1) or `2` (G2), `player_name`, `nhl_player_id`, `position: G`,
and `is_starter`. Both listed goalies are included even if G2 has no performance
projection. Only the selected starter affects goalie simulation; G2 is not a
second starter. Upcoming effective lineups require two distinct, resolved,
eligible goalies from the canonical team roster. If no backup is supplied, DIQ
retains the other listed goalie or chooses an eligible team goalie by prior
current-season regular-season GP (positive TOI only), then last-season GP and
NHL ID. Target-day and future results are excluded. Injured or scratched goalies
are excluded; an unavailable pair produces a `goalies` validation error.
Inferred backups do not rewrite the submitted observation or require a goalie model.
Historical participants and frozen prediction snapshots retain their original evidence.
Evidence-only responses also return this field; projected roster previews remain
previews, not confirmed dressed participants.

For started-game **prediction requests**, the designated NHL boxscore starter takes
precedence over all pregame choices, including manual and request overrides.
The read uses the shared 15-second gamecenter cache, so provider changes may take
up to that cache interval to appear. A matching game/team, nonempty state other
than FUT/PRE, and a unique goalie with `starter: true` are required. Relief-goalie
ice time and array order do not establish who started. The response identifies
`goalies.*.selection_source: nhl_boxscore`, updates `inputs.*_goalie_id`, and aligns
the dressed roster's G1 with the simulation goalie. No stored manual evidence is
rewritten. If a provider read fails or identifies no starter, stored official
starter data and then existing fallbacks apply. An official starter missing a
usable goalie projection still produces a prerequisite error, not a substitute.

Otherwise, starter selection precedence is request override, newest eligible
confirmed/expected observation, stored official NHL starter when no eligible
observation exists, goalie season projection, then workload projection.
Observation recency uses server-recorded `fetched_at`, then observation ID,
descending. Neither manual origin nor confirmed status outranks a newer valid
report. Unknown reports cannot suppress earlier valid starter evidence.

An explicit super-admin goalie-picker selection joins that same recency order.
When selected, it is returned with
`selection_source: manual_starter_override` (and `provider: manual` in availability
responses). It applies only to the selected game/team and can be superseded by
a newer eligible provider or manual report. It does not change live NHL-owned presentation.
Validated UI and partner API lineup G1 submissions have the same recency rules;
the original submitted lineup and goalie observations remain immutable.
If the chosen player lacks an NHL ID or usable goalie model, predictions report
the missing prerequisite rather than silently selecting another goalie.
The prediction dressed roster uses the selected current starter as G1; selecting the listed G2
swaps the two goalie slots. Other changes preserve an eligible supplied backup,
then resolve a replacement using the same two-goalie rule. Current lineup API
reads, manual responses and prediction inputs use this shared rule; a new starter
report does not leave the former starter and new starter in the same G1/G2 slot.

The picker uses session-authenticated, super-admin-only browser endpoints (not
partner API endpoints): `GET /games/{nhlGameId}/goalies?team_abbrev=TOR` lists
`player_id`, nullable `nhl_player_id`, name, avatar, and league;
`POST /games/{nhlGameId}/starting-goalie` accepts `team_abbrev` and the canonical
local `player_id`, requires CSRF protection, and returns the updated
`starting_goalie` plus game/team identity. It includes prospects regardless of
league assignment and preserves an attributed, append-only selection history.

A validated manual lineup's G1 is authoritative for that specific game/team,
including split-squad games, even when its evidence status is `expected`.
It outranks provider evidence; explicit prediction-request goalie overrides retain precedence.
Superseded or wrong-date lineup-derived observations cannot select a starter.
Live game presentation remains sourced from the NHL boxscore.

When a complete official or reported lineup is used, `teams.away.roster[]` and
`teams.home.roster[]` contain all 18 skaters actually used. Each row includes
the reported line and PP/PK units, `game_projected_toi_seconds`, a readable
`game_projected_toi`, `projection_source`, `confidence`, `nhl_games_played`,
and nullable `nhle_factor`. Players below 25 career NHL regular-season games
use their previous-season non-NHL production when available. G, A, and SOG are
translated with the versioned league factor, SOG is marked low confidence, and
all rates are scaled to that game's lineup-aware TOI. These values are
read-time inputs and do not overwrite raw statistics or season projections.
If neither a projection nor translatable history exists, the player remains in
the roster with `projection_source: replacement_level` and low confidence.

### Roster and Goalie Resolution Order

DynastyIQ resolves each team independently. Consumers must inspect both
`inputs.away_lineup_source` and `inputs.home_lineup_source`; the two teams in
one game may use different source levels.

Skater roster precedence:

0. A validated super-admin manual override, when present (`anticipated_lineups.*.manual_override = true`). This is authoritative for prediction roster selection, retains manual source attribution, and is not overwritten by automated imports.
1. A complete official NHL boxscore roster.
2. A complete reported anticipated lineup whose 18 skaters resolve to 18
   unique NHL player ids.
3. The existing projected-roster process after excluding current injuries.

A complete official or reported game roster is newer, game-specific evidence
than the injury table. A player explicitly present in that roster is retained
even if the current injury table still lists the player as unavailable. An
accepted reported roster must come from one post containing twelve forwards
followed by six defensemen. Separate forward/defense posts are not combined.
Headings may separate the groups; goalies and scratches are supplemental.
Grouped posts use the first four forward lines and first three defense pairs;
extra lines, extra pairs, and standalone extras are ignored rather than used to
fill missing required slots. The selected eighteen still require validation.
Player identities and slots are verified after the complete roster block is
identified or covered by the documented game-type-specific peer fallback. Historical combined-post
lineups no longer qualify as reported or suppress further discovery.

| `inputs.*_lineup_source` | Meaning |
| --- | --- |
| `nhl_boxscore` | A complete official NHL game roster supplied the skaters. |
| `anticipated_lineup` | A complete, canonically resolved reported lineup supplied the skaters. |
| `projected_roster` | No usable game-specific lineup existed, so DynastyIQ selected current team members using personal opportunity projections and injury exclusions. |

Goalie precedence:

1. `away_goalie_id` or `home_goalie_id` request override.
2. Explicit super-admin goalie-picker selection for this game/team.
3. Official NHL starter evidence.
4. Imported starting-goalie observation, preferring `confirmed` over
   `expected`, then preferring the newest observation within that status.
5. Highest-start goalie from the selected goalie season projection.
6. Highest-start goalie from the workload projection.

Read `goalies.away.selection_source` and `goalies.home.selection_source` rather
than inferring how the goalie was selected. Current values are `provided`,
`nhl_boxscore`, `starting_goalie_observation`, `goalie_projection`, and
`workload_projection`.

### Revision-bound player pregame details

Successful `GET /api/nhl-game-predictions` responses add `player_pregame`, including
on the normal saved-prediction path. No new request parameter or scope is needed.
This block shares the public game page's **Why this pick → Players · Last 10
Games** and **Matchup insights** selection and comparison code.

New publications freeze these details in the revision's existing JSON. Repeated
requests, changed lineups, rebuilt context, puck drop and completed games do not
replace them with current statistics. `prediction_revision_id` and `predicted_at`
match `meta`; they identify the actual returned revision, including a saved request
variant. They do not identify a different, newer canonical page revision.

`baseline` identifies the actual Train window from that revision's SAT model,
including its frozen season IDs and human label. `prediction_cutoff_at` is the
earlier of publication, scheduled start and the archived engine source cutoff
when supplied. `context_cutoff_at` is the latest source cutoff among matching
committed team contexts used for this snapshot, never later than the prediction
cutoff; it is null if no matching context was captured. These are source-data
cutoffs, not HTTP request or cache-refresh timestamps.

For each away/home team, `contributors` is the union of the top three known L10
PTS/GP players and the top three positive projected-goal players, deduplicated.
Recent scoring leaders appear first, descending PTS/GP with canonical NHL ID ties.
Only the returned revision's calculated roster is eligible. Points/GP uses personal
L10 points divided by personal L10 GP, not team GP. EV and PP projected goals are
copied from the same revision, not estimated again.

Every contributor has four comparison slots:

| `metric_key` | `unit` | Meaning |
| --- | --- | --- |
| `ev_sat_per_60` | `attempts_per_60` | Attempts per 60 EV minutes. |
| `ev_sat_per_game` | `attempts_per_game` | EV attempts per player appearance. |
| `ev_shooting_pct` | `percent` | EV goals / EV SOG × 100: **12.0 means 12%, not 0.12**. |
| `pp_goals_per_game` | `goals_per_game` | PP goals per player appearance. |

`recent_value` is personal L10; `baseline_value` is personal Train. Rates divide
window totals by their matching exposure before comparison. `recent_games` and
`baseline_games` are the corresponding sample sizes when known. `delta_pct` is
signed relative change, `100 × (recent − baseline) / baseline`: 10% to 12% shooting
is +20%, not +2 percentage points. A missing or zero baseline leaves change null;
real recent zeros remain numeric. Missing context never prevents a valid prediction.

`matchup_insights` contains only the **player** facts selected for the page's
combined team/player insight list; it does not independently rerank player facts.
They are descriptive observations, **not model inputs or claims of causal impact**.
Each identifies the player/team, stable metric and window keys, strength, values,
samples and signed change. Existing five-game minimums, 25% relative-departure
threshold, deduplication and per-side/entity limits remain unchanged. Opponent
windows mean this scheduled opponent. Non-PP insight metrics use `strength: all`;
PP facts use `strength: PP`. Insight `per_game` units denote the named metric per
appearance; `percent` and `attempts_per_60` retain the meanings above.

Older revisions without a frozen snapshot expose available projections and rates
from their own archived history. Unknown comparisons and PTS/GP stay null and
insights stay empty; current upserted context is not substituted. An unavailable
archived source cutoff remains null instead of using a changed current schedule. No historical
revision is rewritten and no preparation or prediction job is triggered for this
block. The existing injury-safety exception still applies to upcoming predictions.

Example fragment (other prediction fields remain unchanged):

```json
{
  "meta": {
    "prediction_revision_id": 418,
    "predicted_at": "2026-11-18T11:00:00+00:00"
  },
  "player_pregame": {
    "nhl_game_id": 2026020001,
    "prediction_revision_id": 418,
    "predicted_at": "2026-11-18T11:00:00+00:00",
    "prediction_cutoff_at": "2026-11-18T11:00:00+00:00",
    "context_cutoff_at": "2026-11-18T10:00:00+00:00",
    "baseline": {
      "window": "train",
      "label": "Last 3 Seasons",
      "season_ids": ["20232024", "20242025", "20252026"]
    },
    "teams": {
      "away": {
        "team_abbrev": "EDM",
        "contributors": [{
          "nhl_player_id": 8478402,
          "display_name": "Connor McDavid",
          "last_10_games_played": 10,
          "last_10_points_per_game": 1.7,
          "projected_goals": 0.55,
          "projected_ev_goals": 0.35,
          "projected_pp_goals": 0.20,
          "comparisons": [
            {"metric_key": "ev_sat_per_60", "unit": "attempts_per_60", "recent_window": "last_10", "baseline_window": "train", "recent_value": 24.0, "baseline_value": 20.0, "recent_games": 10, "baseline_games": 220, "delta_pct": 20.0},
            {"metric_key": "ev_sat_per_game", "unit": "attempts_per_game", "recent_window": "last_10", "baseline_window": "train", "recent_value": 6.0, "baseline_value": 5.0, "recent_games": 10, "baseline_games": 220, "delta_pct": 20.0},
            {"metric_key": "ev_shooting_pct", "unit": "percent", "recent_window": "last_10", "baseline_window": "train", "recent_value": 12.0, "baseline_value": 10.0, "recent_games": 10, "baseline_games": 220, "delta_pct": 20.0},
            {"metric_key": "pp_goals_per_game", "unit": "goals_per_game", "recent_window": "last_10", "baseline_window": "train", "recent_value": 0.2, "baseline_value": 0.15, "recent_games": 10, "baseline_games": 220, "delta_pct": 33.33333333333334}
          ]
        }]
      },
      "home": {"team_abbrev": "PHI", "contributors": []}
    },
    "matchup_insights": [{
      "team_abbrev": "EDM",
      "nhl_player_id": 8478402,
      "display_name": "Connor McDavid",
      "metric_key": "points_per_game",
      "metric_label": "PTS/GP",
      "strength": "all",
      "unit": "per_game",
      "recent_window": "last_10",
      "baseline_window": "train",
      "recent_value": 1.7,
      "baseline_value": 1.3,
      "recent_games": 10,
      "baseline_games": 220,
      "delta_pct": 30.769230769230766
    }]
  }
}
```

The example abbreviates contributor lists. Consumers should accept empty lists
and nullable numbers, keep IDs canonical, and use the returned revision identity
when comparing these details with DIQ's page.

### Game-Specific Lineup TOI and Production Inputs

The shared engine selects the game's anticipated skaters, then uses projected
or last-known prior roster identities when necessary. Missing statistical inputs
are filled to the completion target, with selected sources retained in private
revision evidence. A current-input forecast for an old date is not a historical
point-in-time lineup backtest.

The selected SAT model owns the Train seasons and retained buckets. Player
recent windows cross seasons and trades. Statistics stop before the earlier of
request time and scheduled game start. If the scheduled time is unknown, the
forecast uses request time without inventing a scheduled timestamp.

Team PP/PK/EV clocks, player usage, bucket attempts, defensive context,
player-specific conversion, neutral goalie scoring and final PP allocation
follow [the engine rules](../architecture/stats/NhlCustomGamePrediction.yaml).
Annual projected TOI and the old offensive/defensive weight blends no longer
supply these game scores.

Roster `projection_source` identifies current pregame output. `strengths`
contains EV/PP/PK player components in new revisions. `projected_sat`, `projected_sog`,
`projected_goals` and adjusted summary totals come from the new calculation.
`baseline_*` values are the offensive bucket estimates before defensive,
schedule and final PP reconciliation. Current confidence fields may be null.
Unsupported legacy annual/assist fields are optional and must not be treated
as zero or used as evidence of a second prediction algorithm.

The goalie section retains selected identities, available season evidence,
and `matchup_sog_against_per_game` / `matchup_predicted_ga_per_game` from the
opposing new forecast. `goal_adjustment_applied` identifies the current neutral
stage. Goalie Edge remains separate diagnostic information; missing components
are explicitly unavailable and do not block the game forecast.

### Expanded Team Roster Fields

`teams.away.roster[]` and `teams.home.roster[]` describe the skaters actually
used by the prediction. When the lineup source is `nhl_boxscore` or
`anticipated_lineup`, each row has the expanded shape below.

| Field | Type | Meaning |
| --- | --- | --- |
| `player_id` | integer/null | Internal DynastyIQ player id. |
| `nhl_player_id` | integer/null | Canonical NHL player id; null for an eligible peer-average row (any preseason line/pair, otherwise F4/D3 only). |
| `player_name` | string | Display name captured with the reported lineup. |
| `position` | string | Normalized lineup group: `forward` or `defense`. |
| `line_key` | string | Reported line or pair: `F1`-`F4` or `D1`-`D3`. |
| `slot_index` | integer | Position within the reported line or pair. |
| `power_play_unit` | integer/null | Explicitly reported PP unit, `1` or `2`; null means unreported. |
| `penalty_kill_unit` | integer/null | Explicitly reported PK unit, `1` or `2`; null means unreported. |
| `nhl_games_played` | integer | Career NHL regular-season GP used for the 25-game experience threshold. |
| `projection_source` | string | Player-rate source: `sat_model`, `nhl_projection`, `nhle_non_nhl_history`, `replacement_level`, or `line_peer_average`. |
| `model_run_id` | integer | Applied SAT model id; present on model-backed rows. |
| `model_projected_toi_per_game_seconds` | number/null | Selected model's TOI/GP; null when unavailable. |
| `toi_source` | string | Chosen TOI source: `sat_model`, `previous_season`, `linemate_average`, or `line_estimate`. |
| `projected_sat_per_60` | number | Sum of model bucket SAT/60; model-backed rows only. |
| `projected_sog_per_60` | number | Bucket SAT/60 weighted by attempt-to-SOG probability; model-backed rows only. |
| `projected_goals_per_60` | number | Bucket SAT/60 weighted by attempt-to-SOG and SOG-to-goal probabilities; model-backed rows only. |
| `projected_sat` | number | Expected game shot attempts at the applied game TOI, including historical bucket fallbacks when available. |
| `nhle_factor` | number/null | Applied versioned league factor; null when NHLe was not used. |
| `confidence` | string/null | Human-readable projection confidence bucket. NHLe and replacement rows are `low`. |
| `confidence_score` | number/null | Player input-evidence confidence on a 0–1 scale when available; this is distinct from the game-level public confidence rating. |
| `baseline_toi_seconds` | number | Existing season TOI projection before applying tonight's role. |
| `game_projected_toi_seconds` | integer | Game-specific projected TOI used to scale the player's rates. |
| `game_projected_toi` | string | Display form of game TOI in `M:SS` format. |
| `projected_goals` | number | Game-specific projected goals after role and TOI scaling. |
| `adjusted_xgf_per_game` | number | Goal input consumed by the matchup confidence calculation; currently matches `projected_goals` for expanded lineup rows. |
| `projected_assists` | number/null | Optional historical field; the current EV/PP goal engine does not independently forecast assists. |
| `projected_sog` | number | Game-specific projected shots on goal after role and TOI scaling. |

Projected-roster rows continue to use the established simulator roster shape
and may not contain the lineup-specific, NHLe, or game-TOI fields above.
Consumers must branch on `inputs.*_lineup_source` and treat absent optional
fields as unavailable, not as zero.

### Expanded Prediction Example

The following excerpt focuses on the new lineup-aware fields. Other response
blocks, including `market_probabilities` and `reasons`, remain unchanged.

```json
{
  "inputs": {
    "source_season_id": "20252026",
    "target_season_id": "20262027",
    "projection_version": "skater-2026-09-20",
    "toi_projection_version": "toi-2026-09-20",
    "goalie_projection_version": "goalie-2026-09-20",
    "away_goalie_id": 8478406,
    "home_goalie_id": 8478492,
    "away_lineup_source": "anticipated_lineup",
    "home_lineup_source": "projected_roster"
  },
  "goalies": {
    "away": {
      "nhl_player_id": 8478406,
      "name": "Example Away Goalie",
      "team_abbrev": "AWY",
      "selection_source": "starting_goalie_observation"
    },
    "home": {
      "nhl_player_id": 8478492,
      "name": "Example Home Goalie",
      "team_abbrev": "HOM",
      "selection_source": "goalie_projection"
    }
  },
  "anticipated_lineups": {
    "away": {
      "nhl_game_id": 2026020001,
      "team_abbrev": "AWY",
      "evidence_status": "reported",
      "source_count": 1,
      "players": [
        {
          "nhl_player_id": 8480001,
          "player_name": "Example Rookie",
          "lineup_role": "forward",
          "line_key": "F3",
          "slot_index": 2,
          "power_play_unit": null,
          "penalty_kill_unit": 2,
          "resolution_status": "resolved"
        }
      ]
    },
    "home": null
  },
  "teams": {
    "away": {
      "team_abbrev": "AWY",
      "opponent_team_abbrev": "HOM",
      "summary": {
        "adjusted_xsog_per_game": 27.84,
        "total_goalie_adjusted_xgf_per_game": 2.7134
      },
      "roster": [
        {
          "player_id": 1234,
          "nhl_player_id": 8480001,
          "player_name": "Example Rookie",
          "position": "forward",
          "line_key": "F3",
          "slot_index": 2,
          "power_play_unit": null,
          "penalty_kill_unit": 2,
          "nhl_games_played": 8,
          "projection_source": "nhle_non_nhl_history",
          "nhle_factor": 0.45,
          "confidence": "low",
          "confidence_score": 0.25,
          "baseline_toi_seconds": 1020,
          "game_projected_toi_seconds": 884,
          "game_projected_toi": "14:44",
          "projected_goals": 0.1172,
          "adjusted_xgf_per_game": 0.1172,
          "projected_assists": 0.1847,
          "projected_sog": 1.843
        }
      ]
    },
    "home": {
      "team_abbrev": "HOM",
      "opponent_team_abbrev": "AWY",
      "summary": {
        "adjusted_xsog_per_game": 31.18,
        "total_goalie_adjusted_xgf_per_game": 3.0261
      },
      "roster": [
        {
          "player_id": 8479001,
          "player_name": "Projected Veteran",
          "position": "C",
          "adjusted_xgf_per_game": 0.2141,
          "confidence_score": 0.82
        }
      ]
    }
  }
}
```

`anticipated_lineups.*.players` is the current source-evidence view: it explains what
was reported, by whom, and with which lineup slots. `teams.*.roster` is the
prediction-input view: it identifies the skaters and rates actually used by the
model. Consumers should use the latter for prediction audit and player-level event
inputs, while retaining the former for evidence provenance.

### Lineup-Aware Consumption Guidance

- Lineup evidence may have `sources[].platform: manual`: a super admin submitted it in DynastyIQ or an explicitly authorized partner submitted it through `POST /api/nhl-lineups`. Both use the same validator, retain server-owned user/API-client attribution, and are temporarily equally authoritative manual overrides—not X posts or official NHL evidence.
- X posts saying “tonight” or “today” apply to their publication date; “tomorrow” applies to the next day, using America/Toronto calendar dates. They must match the target game date, including when reading older stored observations. Yesterday's explicitly dated report for today's opponent remains eligible. Relative wording without a publication timestamp is rejected; manual and official evidence are exempt.
- A `reported` lineup has valid slots and verified identities or eligible peer fallbacks, not merely eighteen parsed names. Duplicate identities and goalies in skater slots remain invalid. Unknown F1–F3/D1–D2 players are eligible only in preseason with a verified same-group peer. Invalid legacy lineups are omitted too.
- Eligible unidentified players remain `resolution_status: unresolved` with null identity fields. They do not block reporting or predictions when a verified player in that same line/pair supplies the peer-average fallback; they are never presented as identified players.
- A shared slot such as `Lemire/Kumpulainen` retains both names in `player_name` with null identity and `resolution_status: unresolved`, even when both alternatives can be matched individually. It represents one slot, not two selected players, and follows the same season-specific peer-average eligibility. Consumers must not select an alternative by name.
- Persist `nhl_player_id`; do not join prediction players by name.
- Record `inputs.*_lineup_source` with every imported prediction snapshot.
- Use `teams.*.roster` to audit which players contributed to that prediction.
- Treat `anticipated_lineups` as current selectable lineup evidence. Audit the
  returned forecast with `prediction_lineups` and `teams.*.roster`, which remain
  tied to its revision; current lineups can be newer than that forecast.
- Do not reject a lineup solely because `evidence_status` is `reported`; one
  complete source is accepted by DynastyIQ.
- Treat null PP/PK units as unknown, not as evidence that the player is off the
  unit.
- Treat `nhle_non_nhl_history` and `replacement_level` as lower-confidence
  inputs, but retain those players in event construction.
- Do not convert missing optional fields to zero when the lineup source is
  `nhl_boxscore` or `projected_roster`.
- Use the prediction and market rows returned in the same response. Do not
  combine a newer lineup payload with an older prediction snapshot.

Projected goalie xGA/G is the selected goalie's projected season xGA divided by
projected games. It is not current-season GAA, historical on-ice xGA, or a
single-game observed value.

### Market Probabilities

Requested markets are available from both newly calculated and already saved
predictions. For example, a saved moneyline-only forecast can be read again with
`puckline_spreads[]=1.5&total_lines[]=5.5&total_lines[]=6.0` to receive moneyline,
puckline and over/under probabilities immediately, retaining the same prediction
revision and calculation timestamp. An explicit `markets[]` filter restricts the
returned rows; requesting line markets without that filter keeps moneyline included.

The `market_probabilities[]` block contains model-owned betting market
probabilities. Each row is one market selection for one full-game market.
Supported market keys are `moneyline`, `puckline`, and `total`.

Consumers should read market probabilities from:

```text
market_probabilities[]
  and period_key = full_game
```

Selection keys:

| Market | Selection keys |
| --- | --- |
| `moneyline` | `away`, `home` |
| `puckline` | `away`, `home` |
| `total` | `over`, `under` |

Common row shape:

| Field | Meaning |
| --- | --- |
| `market_key` | `moneyline`, `puckline`, or `total`. |
| `period_key` | `full_game`. |
| `selection_key` | Market selection: `away`, `home`, `over`, or `under`. |
| `team_abbrev` | Team represented by the selection. Present for `moneyline` and `puckline`; omitted for `total`. |
| `line` | Priced line. Present for `puckline` and `total`; omitted for `moneyline`. |
| `line_unit` | `goals`. Present for `puckline` and `total`; omitted for `moneyline`. |
| `probability` | DynastyIQ fair win probability from `0` to `1`. Same as `win_probability`. |
| `win_probability` | Probability the selection wins. |
| `push_probability` | Probability the selection pushes. Always `0` for moneyline. Usually `0` for half-goal lines. |
| `loss_probability` | Probability the selection loses. |
| `fair_odds_american` | American fair odds derived from probability, or `null` when probability is exactly `0` or `1` because fair odds are infinite. |
| `fair_odds_decimal` | Decimal fair odds derived from probability, or `null` when probability is exactly `0` or `1` because fair odds are infinite. |
| `confidence_score` | The game’s public confidence rating, identical to `prediction.public_confidence_score`; null if unavailable. It is distinct from this market’s win probability and does not expose internal game confidence. |
| `model.method` | Probability method. See method values below. |
| `model.source` | `prediction.selection_score` for moneyline/puckline; `prediction.predicted_score` for totals. |
| `model.includes_overtime` | Whether the probability includes overtime resolution in the score distribution. |
| `model.max_score` | Highest score included in the finite Poisson score grid. |

Method values:

| Market | `model.method` |
| --- | --- |
| `moneyline` | `poisson_projected_score_moneyline` |
| `puckline` | `projected_margin_distribution` |
| `total` | `projected_total_distribution` |

Moneyline rows resolve tied score states into away/home winners according to
projected goal share. Line markets evaluate the projected score distribution
against the requested spread or total; whole-number lines can produce nonzero
`push_probability`.

### Market Request Examples

Default moneyline request:

```http
GET /api/nhl-game-predictions?nhl_game_id=2026020001
```

Moneyline plus one puckline:

```http
GET /api/nhl-game-predictions?nhl_game_id=2026020001&puckline=1.5
```

Only puckline and total rows, using default lines:

```http
GET /api/nhl-game-predictions?nhl_game_id=2026020001&markets[]=puckline&markets[]=total
```

Multiple pucklines and totals:

```text
GET /api/nhl-game-predictions
  ?nhl_game_id=2026020001
  &markets[]=moneyline
  &markets[]=puckline
  &markets[]=total
  &puckline_spreads[]=1.5
  &puckline_spreads[]=2.5
  &total_lines[]=5.5
  &total_lines[]=6.0
```

Puckline signs are assigned from the projected favorite. The projected favorite
receives the negative spread and the projected underdog receives the positive
spread, regardless of whether the request used a positive or negative input
value.

Example:

```json
{
  "market_probabilities": [
    {
      "market_key": "moneyline",
      "period_key": "full_game",
      "selection_key": "away",
      "team_abbrev": "FLA",
      "probability": 0.4218,
      "win_probability": 0.4218,
      "push_probability": 0.0,
      "loss_probability": 0.5782,
      "fair_odds_american": 137,
      "fair_odds_decimal": 2.371,
      "confidence_score": 62,
      "model": {
        "method": "poisson_projected_score_moneyline",
        "source": "prediction.selection_score",
        "includes_overtime": true,
        "tie_resolution": "projected_goal_share",
        "max_score": 15
      }
    },
    {
      "market_key": "puckline",
      "period_key": "full_game",
      "selection_key": "away",
      "line": 1.5,
      "line_unit": "goals",
      "probability": 0.6421,
      "win_probability": 0.6421,
      "push_probability": 0.0,
      "loss_probability": 0.3579,
      "fair_odds_american": -179,
      "fair_odds_decimal": 1.557,
      "confidence_score": 62,
      "model": {
        "method": "projected_margin_distribution",
        "source": "prediction.selection_score",
        "includes_overtime": true,
        "max_score": 15
      },
      "team_abbrev": "FLA"
    },
    {
      "market_key": "total",
      "period_key": "full_game",
      "selection_key": "over",
      "line": 6.0,
      "line_unit": "goals",
      "probability": 0.3854,
      "win_probability": 0.3854,
      "push_probability": 0.1602,
      "loss_probability": 0.4544,
      "fair_odds_american": 159,
      "fair_odds_decimal": 2.595,
      "confidence_score": 62,
      "model": {
        "method": "projected_total_distribution",
        "source": "prediction.predicted_score",
        "includes_overtime": true,
        "max_score": 15
      }
    }
  ]
}
```


## Live team and goalie statistics endpoint

```http
GET /api/nhl-game-live?nhl_game_id=2026020001
Accept: application/json
Authorization: Bearer <DYNASTYIQ_API_TOKEN>
```

Requires `nhl-stats:read`. `nhl_game_id` is required and must be a positive integer.
Missing/invalid input returns 422; an unknown stored game returns 404. Missing
credentials return 401, and invalid/revoked/wrong-scope tokens return 403.

This endpoint returns compact **observed game statistics**, independently of
prediction endpoints. It reads the same shared live snapshot used by the game
page and the latest committed live-statistics result. It never contacts NHL,
starts polling, imports play-by-play, scores shots, calculates predictions or
queues preparation during a request. Existing shared polling remains every five
seconds, independently of viewer/API-client count. Responses use `Cache-Control:
no-store`; that prevents response reuse, not reuse of the shared producer's data.

Example (illustrative values):

```json
{
  "nhl_game_id": 2026020001,
  "available": true,
  "game": {
    "game_date": "2026-10-27",
    "game_state": "LIVE",
    "mode": "live",
    "status": "Live",
    "period_number": 2,
    "period_type": "REG",
    "time_remaining": "12:34",
    "in_intermission": false
  },
  "teams": {
    "away": {"nhl_team_id": 6, "team_abbrev": "BOS", "score": 2, "sog": 25, "sat": 44, "hits": 15, "blocks": 8, "pim": 4, "xg": 2.75},
    "home": {"nhl_team_id": 10, "team_abbrev": "TOR", "score": 1, "sog": 20, "sat": 39, "hits": 11, "blocks": 10, "pim": 6, "xg": 1.25}
  },
  "goalies": [
    {"nhl_player_id": 100, "name": "Example away goalie", "nhl_team_id": 6, "team_abbrev": "BOS", "side": "away", "saves": 19, "shots_against": 20, "save_pct": 95.0, "gsax": 0.25},
    {"nhl_player_id": 200, "name": "Example home goalie", "nhl_team_id": 10, "team_abbrev": "TOR", "side": "home", "saves": 23, "shots_against": 25, "save_pct": 92.0, "gsax": 0.75}
  ],
  "meta": {
    "sequence": 100,
    "observed_at": "2026-10-27T23:00:00+00:00",
    "stale": false,
    "advanced_stats": {
      "available": true,
      "pending": false,
      "version": 7,
      "processed_at": "2026-10-27T22:59:58+00:00",
      "model_ids": {"goal": 11, "shot_on_goal": 12}
    }
  }
}
```

| Field | Meaning / units |
| --- | --- |
| `teams.away/home.sog` | Actual shots on goal, including goals. |
| `teams.away/home.sat` | Actual shot attempts: SOG plus misses and blocked attempts; excludes shootouts. |
| `teams.away/home.hits`, `blocks` | Recorded hit and defensive blocked-shot counts. |
| `teams.away/home.pim` | Penalty minutes, not penalty count or elapsed shorthanded time. |
| `teams.away/home.xg` | Current model-scored expected goals for that team; null without a usable committed result. |
| `goalies[].saves`, `shots_against` | Recorded saves (SV) and shots faced (SA). |
| `goalies[].save_pct` | `100 × saves / shots_against`, rounded to two decimals: `95.0` means 95%. Null for zero/missing SA, missing saves or saves exceeding SA. |
| `goalies[].gsax` | Model-scored goals saved above expected. Positive and negative values are retained; null when unavailable. |
| `meta.observed_at` | Provider snapshot observation time, not the request time. |
| `meta.stale` | Live snapshot older than twenty seconds; final recap snapshots are terminal and not stale. Null without a snapshot. |
| `meta.advanced_stats.processed_at` | Independent timestamp for the committed xG/GSAx calculation, in ISO 8601 UTC. |
| `meta.advanced_stats.version`, `pending` | Published processing version and whether newer event processing is pending. Pending can be true before the first result; version zero and null expectations remain explicit. Pending is null when no processing evidence exists. |
| `meta.advanced_stats.model_ids` | Existing pinned model IDs supplying expectations. Missing provenance is an empty array. |

`game` also retains the shared snapshot's `start_time_utc` when present.
All counts are for this game, not per-game or per-60 rates. Missing values stay
null; measured zeros remain zero. Goalies includes every identifiable goalie who
played, including replacements; unused bench goalies and skaters are excluded.
Zero-shots goalies with recorded ice time remain listed with null SV%.

Basic statistics and advanced expectations have separate processing timestamps.
While newer advanced processing is pending, retain the previous committed values
with `pending: true`; these are not advertised as freshly recalculated against
newer live counts. Missing or partially unscored expectations stay null. Expectations retain the
existing live scorer's exclusion of empty-net attempts and its trained target
semantics; this endpoint does not recalculate or redefine xG/GSAx.

For a known game without a usable shared snapshot, HTTP 200 returns
`available: false`, `game: null`, `teams: null`, `goalies: []` and null observation/
sequence/stale metadata. `meta.advanced_stats.available` is false. No missing-data
preparation is started. Retained final snapshots can be read through this endpoint;
it does not reconstruct expired historical snapshots from stored results.

Poll this endpoint at the desired cadence or use the existing public Reverb event
below as a signal to fetch it. Reverb's compact event is unchanged and does not
contain all of these statistics. No webhook is added.

## Public live game updates

Public live scores are distributed separately from authenticated prediction calculations.
Subscribe to public Reverb channel `nhl.games` and event `.nhl.game.updated` using the configured public Reverb application key and host. The application secret must never be exposed. Browser clients must use a host permitted by the existing Reverb allowed-origins configuration; this change does not broaden those origins.

Each message contains `sequence`, `observed_at`, `changed` and `game` (game ID, state, date, clock, period, and each team's public identity, score and SOG). This same event is available to internal Laravel listeners. It contains no private prediction evidence. No webhook delivery or replay guarantee is provided by this stream.

Read `GET /games/live` for recent compact snapshots, or `GET /games/live?game_id={nhl_game_id}` for one full public game snapshot. The response is `{ "snapshots": [...] }`; each snapshot includes `sequence`, `observed_at`, `game` and `stale`. These public reads require no partner credential and never calculate predictions or contact NHL. Existing partner authentication and prediction endpoints are unchanged.

Subscribe before requesting the initial snapshot, then apply updates by increasing per-game sequence. Re-read on reconnect to recover missed changes. Live snapshots older than twenty seconds are explicitly stale; terminal results remain final. A five-second shared producer polls NHL independently of viewer count. PBP and boxscore are separate shared source requests, and provider/network latency still affects freshness.


### Browser game overview and deferred details

`GET /games/{nhl_game_id}` returns the Inertia game overview immediately from schedule facts, saved public probabilities and the shared live snapshot. Player projections, lineup panels, matchup form, previous meetings and recap details load separately through `GET /games/{nhl_game_id}/details?section={section}`. The section vocabulary is canonical in `docs/ENUMS.md`.

A ready section returns `{ "nhl_game_id": 123, "mode": "preview", "section": "lineups", "data": { ... } }`. A cold prepared-payload miss returns HTTP 202 with `{ "status": "preparing" }` and queues background preparation. These responses use `Cache-Control: no-store`. Invalid section names return 422; missing games return 404. Guests and authenticated users share the same public read contract; lineup mutation authorization remains unchanged.

Browser Matchup and Factors requests may pin `prediction_revision_id` to the
displayed same-game successful canonical prediction. Matchup additionally exposes
`prediction_drivers`: a curated saved-input/effect comparison for L5 form, EV goals,
PP histories and projections, and any applied schedule effects. It contains no
raw evidence or blend equations and is separate from the partner API's descriptive
`matchup` statistics. Missing or invalid pinned revisions return no driver summary.

Section data contains only that panel's fields. Clients must not replace game identity, score, clock, mode or odds with section responses. Ignore obsolete responses after navigation or a mode change, and keep live updates independent of section loading. Existing partner prediction payloads are unchanged.

### Live advanced game statistics

The full `/games/live?game_id={id}` snapshot may include `game.advanced_stats` with `available`, pinned `model_ids`, `teams` keyed by NHL team ID, `goalies` keyed by NHL player ID, processing `version`, `processed_at`, and `pending`. Team values include xGF/xGA and EV/PP/PK splits. Goalie values include xGA and GSAx. These are observed-event expectations, not forecasts. Null expectations mean incomplete scoring coverage; missing models are explicitly unavailable. A pending result describes the previous completed processing version. The compact Reverb envelope remains unchanged; clients fetch full details after its changed notification.

### Prediction processing activity

Saved successful predictions still return immediately with their original
`meta.prediction_revision_id` and `meta.predicted_at`. Background replacements
use DIQ's per-game activity tracker and projections queue. An unrelated game's
preparation cannot hold this game's worker. This operational change adds no
partner payload fields and does not change forecast formulas, confidence,
lineup authority or requested-market pricing. The internal admin activity
channel and worker claim tokens are not partner interfaces.

### Community report webhooks (manual Send now)

Community managers can explicitly send a configured report to a community-owned
receiving URL. This is separate from global partner prediction subscriptions and
does not change the prediction API or its signed webhook contract. Community
report schedules remain configuration only; only Send now admits an attempt.

Native incoming Discord webhook URLs receive an embed with mention parsing
disabled and confirmed-message delivery. Other public HTTPS destinations receive
JSON with `X-DIQ-Event: community.report` and `X-DIQ-Delivery-Id` equal to the
explicit action's UUID. This community report transport does not add a partner
HMAC signature. Receiving URLs should carry their own access identity when needed.

```json
{
  "event": "community.report",
  "id": "d79ad8f2-6010-470b-9acc-000000000001",
  "data": {
    "title": "Morning goals",
    "report": "Top Goals · Totals",
    "period": "Last night only · 2026-12-17 → 2026-12-17",
    "season_id": "20262027",
    "timezone": "America/Toronto",
    "generated_at": "2026-12-18T10:00:00+00:00",
    "rows": [{ "id": "8470001", "name": "Player One", "value": 2, "detail": "2", "games": 1 }],
    "note": "Completed regular-season games · stored DIQ facts"
  }
}
```

Reports contain at most ten ranked entities. Empty windows are explicit; missing
derived evidence is withheld and noted rather than converted to zero. A saved
schedule is not a promise that a report has been sent. Transport failures are not
automatically replayed; an uncertain outcome requires checking the destination
before another explicit Send now action.


## Internal Discord recruiting bridge

This is a first-party bot contract, not a partner prediction endpoint. Canonical
behavior: `docs/architecture/community/CommunityRecruiting.yaml`. No changes to
existing partner keys or prediction payloads are required.

`POST /api/discord/recruiting` requires `X-DIQ-Bot-Secret`, matching the existing
`services.discord.bot_api_secret` configuration (`DIQ_BOT_API_SECRET`, existing
`DISCORD_WEBHOOK_SECRET` fallback). Never send this credential to browsers.
The bot must supply verified interaction guild/user IDs and a stable UUID derived
from that interaction; repeated admission is deduplicated.

```json
{
  "guild_id": "123456789012345678",
  "discord_user_id": "234567890123456789",
  "command": "waitlist",
  "request_id": "11111111-1111-4111-8111-111111111111"
}
```

Commands are `waitlist` (toggle actual dedicated role and shared pool membership)
and `vacancy` (DM all manually vacant teams for the invoking community). Guilds
must resolve to exactly one connected community; live server membership is
verified. A vacancy response includes only already-published valid roster links;
no published link means explicit unavailable link text, not automatic publication.

```json
{
  "id": 42,
  "kind": "role",
  "status": "queued",
  "error": null,
  "superseded": false,
  "role_not_in_server": false,
  "status_url": "https://dynastyiq.com/communities/7/recruiting-actions/42"
}
```

Admission generally returns 202; a deduplicated existing command returns 200.
The bot polls `GET /api/discord/recruiting/42?guild_id=...&discord_user_id=...`
with the same secret, not the manager-only browser `status_url`. Polling is
restricted to the invoking guild/community and person. Missing credentials fail
401; invalid scope/membership fails closed. Action statuses and result flags
are defined in ENUMS.md. Only succeeded means confirmed; queued is not sent and
unknown must not trigger an automatic resend. Message bodies and credentials are
never returned in status payloads. Browser manager routes require normal session
authentication, community permission and CSRF on writes.

After deploying, run the recruiting migration and restart the existing DIQ bot
process to register `/waitlist` and `/vacancy`. The bot needs Manage Roles above
the dedicated Waitlist role; kicking requires Kick Members. DMs require a shared
connected server and the recipient's Discord settings may block them. No new
OAuth DM scope or mandatory DIQ-server join is introduced.


## Internal DIQ bot management bridge (PR21)

These are **internal bot interfaces**, not partner API endpoints. Use the existing
`X-DIQ-Bot-Secret` matching `services.discord.bot_api_secret`. A partner bearer
token or Discord role grants no access. They require the bot-management migration;
missing/mismatched secret returns 401, absent schema 503, invalid data 422.
The browser DIQ panel lives at `/admin?tab=diq`; its retained
`/admin/automations` routes require a global super-admin session
and CSRF for writes. The bridge cannot invoke browser controls.

`POST /api/discord/bot/heartbeat` stores one latest runtime observation, not an
append-only heartbeat history. Send at most 100 guilds per request (page larger
inventories), with nonnegative uptime/latency and credential-presence booleans:

```json
{
  "ready": true,
  "uptime_seconds": 3600,
  "latency_ms": 20,
  "bot_token_present": true,
  "guilds": [{
    "id": "123456789012345678",
    "name": "Example server",
    "permissions": {"manage_roles": true, "send_messages": true, "view_channel": true, "kick_members": false}
  }],
  "commands": ["waitlist", "vacancy"],
  "pending_exchanges": 0,
  "dropped_exchanges": 0
}
```

An empty guild array is valid. Heartbeats never undo saved pauses/removals.
`GET /api/discord/bot/policy?guild_id=123456789012345678&feature=commands`
returns only `{"allowed":true}` or `{"allowed":false}`. Feature keys are in
ENUMS.md. Bot clients fail closed on unavailable policy and recheck before
executing commands, welcome messages and role mutations.

`POST /api/discord/bot/exchanges` records a future observation once per event ID:

```json
{
  "event_id": "interaction:123456789012345679:reply:1",
  "guild_id": "123456789012345678",
  "channel_id": "234567890123456789",
  "actor_id": "345678901234567890",
  "actor_name": "Example GM",
  "kind": "reply",
  "direction": "out",
  "status": "sent",
  "content": "You joined the waitlist.",
  "command": "waitlist",
  "duration_ms": 420,
  "source": "discord_interaction"
}
```

Returns `{"accepted":true,"id":42}`. Guild/channel/actor may be null for
appropriate DM/system observations. Content is capped at 12,000 characters,
redacted and encrypted. Modal values are never submitted. Conversation grouping
uses guild plus channel (or source event for channel-less actions); an outgoing
interaction retains the requesting actor for correlation. This is future
capture only: unrelated chat and historical backfill are excluded. Credentials,
webhook URLs and raw provider errors must never be submitted.

Runtime heartbeats age to Unknown after 90 seconds. A bounded in-memory buffer
retries at most 25 observations per heartbeat; its 500-entry capacity and
process restart can lose observations. Pending/dropped counts disclose this;
these retries never replay Discord actions. Domain delivery records remain the
authority for confirmed sends. No retention deletion is enabled yet.


## Internal automation command bridge (not a partner prediction endpoint)

Canonical authority: `../architecture/application/AutomationControlCentre.yaml`.
These endpoints are for the DIQ bot runtime only. They do not change NHL partner
payloads, keys, prediction calculations or public API authorization.

The internal `X-DIQ-Bot-Secret` header is required on each request. It never grants
browser or terminal-edit access. Run admission additionally requires a linked DIQ
administrator with the run permission, verified live Discord membership/roles,
configured guild/channel scope and active bot guild policy. The trusted bot
asserts the originating Gateway interaction's identity; keep this bridge secret
confidential and never expose these requests in browser code.

| Method and path | Purpose |
| --- | --- |
| GET `/api/discord/automations` | Bounded catalogue registration manifest with owned remote IDs and active flags; no terminal definitions or output. |
| POST `/api/discord/automations/run` | Validate inputs and admit one immutable invocation, returning HTTP 202 with execution ID and actual status. |
| POST `/api/discord/automations/bindings/{id}/registration` | Record remote registration ownership/error only; cannot edit command code, allowlists or permissions. |

Run example (identifiers are illustrative):

```json
{
  "name": "refresh-game",
  "guild_id": "123456789012345678",
  "channel_id": "234567890123456789",
  "discord_user_id": "345678901234567890",
  "inputs": { "game_id": 2026020606 },
  "request_id": "11111111-1111-4111-8111-111111111111"
}
```

```json
{ "id": 42, "status": "pending_approval" }
```

The request ID is stable per interaction. Reusing it with a different actor,
command, entry point, identity or normalized inputs returns 409. Production
requests wait for explicit approval in DIQ; the bot never approves or executes
them. Disabled, revoked or paused scope is rejected before process launch.
Registration is server-only and restricted by default; Discord integration
permission changes still require an authorized Discord server administrator.

### Browser Factors: saved player presentation

The public browser Factors section additionally returns `data.player_context`
when its background presentation has been prepared. This is separate from the
partner prediction endpoint's revision-pinned `player_pregame` contract, which
retains its selection and fields. Browser Factors production rates are captured
with new prediction revisions; older revisions keep missing fields unavailable.

The browser context uses the full validated game lineup, confirmed registered
comparisons and approaching milestones. It reports preparation time and per-item
cutoffs/revisions; its descriptive facts may be newer than the forecast and do
not assert model influence. Window keys `last_5`, `last_10`, `last_20` mean team
games, with actual player GP. It does not use appearance-based rolling SOG as an
equivalent window or create a competing SOG calculator. Missing baseline evidence
remains unavailable. The existing pregame snapshot freezes these sections after
puck drop; missing older archives are not reconstructed from current facts.

### Supported career milestones · PROP-004 / D3

The existing `player_milestones` producer adds optional `data.career` and targets
with `scope=career_total`. Continue using the same current/changes endpoints and
`nhl-stats:read`; GET does not fetch NHL, build counts or queue prediction work.
Older saved bundles may have `career=null` or no career field.

Supported skater career counts are GP, goals, assists, points, shots on goal and
PP points. Goalie counts are GP, wins, shutouts and saves. Career hits/blocks are
unavailable from this source, not zero or a sum of only recent tracked years.
NHL/franchise/country ranks remain unsupported. Season comparison behavior stays
unchanged; its existing `limits.history_scope` describes that comparison scope,
not the independently declared career scope.

Illustrative excerpt from a player assessment (other metrics omitted):

```json
{
  "career": {
    "version": "career_milestones_v1",
    "history_scope": "official_regular_season_career",
    "counting_method": "closed_seasons_plus_verified_target_season",
    "target_season_id": "20262027",
    "cutoff_at": "2027-01-02T11:00:00+00:00",
    "source": "nhl_player_landing",
    "source_observed_at": "2027-01-01T09:00:00+00:00",
    "complete": false,
    "supported_metrics": ["gp", "g", "a", "pts", "sog", "ppp"],
    "metrics": {
      "g": {
        "confirmed": true,
        "prior_seasons_total": 390,
        "source_career_total": 392,
        "source_current_season_total": 2,
        "season_total": 7,
        "total": 397,
        "previous_total": 396,
        "latest_game_id": 2026020701,
        "reason": null
      },
      "h": {"confirmed": false, "total": null, "reason": "career_statistic_not_in_source"}
    }
  },
  "milestones": [{
    "milestone_id": "nhl:8470001:2:career:g:career_total:round::400",
    "metric": "g", "scope": "career_total", "action": null,
    "reference_season_ids": ["20092010", "20102011", "20252026"],
    "target": 400, "current_total": 397, "previous_total": 396,
    "distance": 3, "status": "approaching", "trigger_game_id": null
  }]
}
```

`source_*` totals describe the imported official snapshot. They are reconciliation
proof, not another amount to add. The authoritative returned count is completed
prior-season totals plus independently verified target-season appearances strictly
before cutoff. Snapshot appearance counts exceeding that population, or conflicting
counts for identical appearances, remain unavailable. Team stint rows must
reconcile with official whole-career GP and each requested metric; aggregate-plus-
split conflicts are withheld rather than guessed. Goalie saves use explicit
shots against minus goals against; wins/shutouts retain official recorded credit.

Targets: skaters every 100, within one for GP and three for other supported stats;
goalies every 50 GP, 10 wins, 5 shutouts (within one), and 1,000 saves (within 50).
Reached/passed targets require verified consecutive counts and identify the latest
completed appearance. Lifetime milestone IDs do not change with the target season.
Cross-game registry IDs remain game-scoped; no global notification cursor is added.

The outer `data.complete` retains season-assessment semantics. Inspect
`career.complete` for supported career coverage and each metric's `confirmed` and
`reason` before using it. Unsupported hits/blocks do not prevent completeness of
the explicitly supported metric set. Pending replacement freshness and existing
correction/withdrawal rules still apply. Browser Factors additionally distinguishes
`career_status` from season `milestone_status`; frozen older views are preserved.

### Browser-only public preparation errors

Browser Factors may additionally return `data.player_context_preparation`:

```json
{
  "status": "failed",
  "code": "snapshot_too_large",
  "message": "Saved game details exceeded the display size limit.",
  "failed_at": "2027-01-02T18:15:47+00:00"
}
```

Null means no matching-source saved-view failure is currently recorded, not a
statement that all underlying statistical data is complete. This metadata is
separate from partner prediction job states. Reads retain previous saved context
when replacement fails; the browser's existing refresh action can retry the
coalesced presentation-only job. No new partner write endpoint or engine call.

Public game response/cache/archive boundaries now allowlist displayed player
projection fields and compact strength totals, preserving values and nulls while
excluding bucket trees and unused histories. Stored prediction records and the
partner prediction/research payload contracts remain unchanged. Existing frozen
snapshots receive the same output filtering without rewriting their stored facts.
Historical insight context is never synthesized to compensate for its absence.


### Public game saved-view feedback

The public website's Factors details can expose separate presentation preparation
and per-player evidence coverage. These are browser fields, not changes to the
partner prediction/research responses. Public Retry only curates already-saved
facts. It cannot repair a saved prediction's absent historical analysis or trigger
an engine. Original revision/cutoff requirements and partner permissions remain
unchanged. Canonical browser vocabulary is in `docs/ENUMS.md`.


## Combining Props history, projections and research facts

This is the bounded consumer journey exercised in
[`NhlPropsConsumerAcceptanceTest.php`](../../tests/Feature/NhlPropsConsumerAcceptanceTest.php).
It does not expand supported markets or introduce individual probabilities.

1. Request `/api/nhl-prop-history` with exact SOG terms and a statistics-scoped
   bearer token. Read `eligible_games`, `graded`, `hit_rate` and the actual game
   entries separately. `games` is an array; a short L5 window can contain four
   eligible appearances. Pushes and unavailable entries do not enter `graded`.
2. Read the attached saved `projection` with its own revision, timestamp, scope
   and lineup/context metadata. A regulation mean of 3.2 is neither a full-game
   mean nor the chance of going over 3.5. Respect `matches_requested_scope=false`,
   its reason and `probability=null` / `probability_reason=not_modeled`.
3. Request `/api/nhl-research-facts` separately for `player_trends`,
   `pregame_stories` and `player_milestones`. Match canonical NHL game and subject
   identity; check team identity where supplied. Assess each producer and each
   statistic independently. Partial assessment can retain valid earlier facts;
   it does not certify every player, metric or current selection.
4. Retain the distinct clocks: history has an effective cutoff/date exclusion;
   a forecast belongs to its saved revision; research facts have their own
   `data_cutoff_at` and publication revision. These timestamps need not match.
   A newer role fact does not rewrite an older saved prediction. Use the
   documented authoritative lineup API for current selection, rather than
   treating retained historical research evidence as proof the player is playing.
5. Finish every snapshot page before saving its `changes_cursor`. Consume
   `/api/nhl-research-facts/changes` for that exact game/producer through all
   pages. Reconcile by `fact_id` and increasing `revision`; withdrawn facts leave
   the current display. Ordinary detector replacements, including recalculated
   corrected counts, can use `change_type=updated`; `corrected` identifies an
   explicitly flagged correction publication. Reconcile either by fact identity
   and revision. Retain the highest seen revision even for withdrawn facts so
   an older replay cannot resurrect them. Preserve the returned terminal cursor. Repeated delivery
   of the same revision should be harmless. Snapshot pages keep their original
   watermark even if publication changes while the consumer is paging.

### Verified local fixture excerpt

These are synthetic test identities and an abbreviated result, not a production
slate or bookmaker probability. The same player has four official SOG results
`2, 5, 4, 3` in chronological order, with requested **Over 3.5**:

```json
{
  "window": 5,
  "eligible_games": 4,
  "window_shortfall": 1,
  "hits": 2,
  "misses": 2,
  "graded": 4,
  "hit_rate": 0.5
}
```

The forecast attachment independently contains:

```json
{
  "available": true,
  "expected_count": 3.2,
  "unit": "shots_on_goal",
  "period_key": "regulation",
  "includes_overtime": false,
  "matches_requested_scope": false,
  "scope_reason": "regulation_projection_for_full_game_request",
  "probability": null,
  "probability_reason": "not_modeled"
}
```

For that fixture, facts prepared with a 10:00 UTC cutoff coexist with a forecast
saved at 11:00 UTC. The milestone bundle independently confirms eight season
goals (two away from ten) and 398 career goals (two away from 400), using 390
reconciled prior-season goals plus eight verified current-season goals. A later
count correction revises the same fact identity, while the saved forecast stays
unchanged. Missing career evidence leaves confirmed season targets available.

The endpoints read saved data and never dispatch optional calculations, imports
or predictions. Missing evidence is maintained by the existing Pregame owners.
See the [acceptance report](../testing/props-consumer-acceptance-review.md) for
local verification and separate production/consumer limitations.
