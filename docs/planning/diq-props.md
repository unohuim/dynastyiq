# DynastyIQ | Gner8 Props living blueprint

**Updated 2027-01-02 · Bounded consumer acceptance under review · Shared blueprint draft 0.1**

## Document ownership and current scope

The approved durable prediction-input foundation is tracked in
[prepared-prediction-inputs.md](prepared-prediction-inputs.md). Pregame owns historical
preparation and finished engine inputs; operational engines read them before
calculating outcomes. Daily production maintenance is enabled by default, with
reserved urgent Pregame work for missing game inputs. Research comparisons remain
separate. Migration deployment, full Test parity, storage and performance validation
remain separately tracked. It preserves PROP-001–PROP-010
identifiers and does not activate D2 detectors or change the partner contract.

This is DynastyIQ's maintained project document for the sports intelligence behind
Gner8 Props. It incorporates the shared DIQ handoff dated 2026-12-29 from
`/Users/robc/code/gner8/docs/planning/diq-props.md`. Consumer context was reviewed
in `/Users/robc/code/gner8/docs/planning/gner8-props.md`. Gner8 remains read-only;
all DIQ implementation belongs in this repository.

Preserve PROP-001 through PROP-010 and D0 through D5 when dividing work into PRs.
These identifiers describe scope, not completion or implementation order. The
shared requirements and illustrative fixtures below are retained. The DIQ audit,
sequence decisions and verification record follow them in this document.

The human approved adopting this document and the proposed sequencing changes,
then approved implementation and push of the first D1 SOG history vertical and
the D4 existing-projection attachment. Both are authored for review; see the delivery record below.
The human subsequently approved implementation/push of the PROP-010 fact
registry and changes feed, including its three-table migration. Other endpoint,
schema, calculation, worker and production changes require their own approval.
Deployment, migrations and consumer acceptance remain separate human operations.

This document records plans and evidence; it does not supersede architecture
YAML, migrations, enum definitions or the
[official partner API guide](../integrations/DIQ-API-Usage-Doc.md). Proposed
contracts become consumer commitments only when approved and documented there.
The unrelated active PR plan is not replaced or promoted by this project.

This brief is self-contained. It can be copied into the DynastyIQ repository. Gner8 is building mobile prop discovery, research and personal tracking. DynastyIQ (DIQ) supplies sports analysis, historical performance, trend and milestone detection, projections and validated probabilities. Gner8 combines those results with licensed sportsbook quotes, official game updates and each user's choices.

## Start here for DIQ Codex

1. **Begin with D0, a read-only inventory.** Inspect DIQ’s own API usage guide, implemented endpoints, services, jobs, tests and roadmap. Identify existing outputs before proposing new work. Follow DIQ's repository and approval rules. This handoff does not authorize edits, deployments or data changes.
2. **Return the coverage table below** with actual routes, fields, versions, a sanitized example for the first SOG use case, gaps and the smallest proposed changes. Mark each capability Available, Partial, Planned, Missing or Unknown. Cite code or API documentation. Distinguish computed internally from exposed to consumers.
3. **Confirm a contract with Gner8.** Prefer existing endpoints and compatible additions. All names and JSON shapes below are proposals unless explicitly identified as existing Gner8 calls. Agree on a version, fixtures, scope and update policy before either side relies on them.

### First handoff to Gner8

| Feature | DIQ capability to inspect | Coverage | Route, field or evidence | Gap and next action |
| --- | --- | --- | --- | --- |
| PROP-001 | NHL identities, market definitions, time windows, eligibility | Partial | GET `/api/nhl-teams`, `/api/nhl-players`; existing game-market definitions | D0 · define exact player-market scope and eligibility |
| PROP-002 | Game logs and exact-line history for skaters and goalies | Partial | GET `/api/nhl-prop-history`, contract `nhl-prop-history.v1`, first SOG vertical authored; existing season aggregates | D1 · bounded SOG history verified locally; other statistics, goalies and downstream acceptance remain |
| PROP-003 | Form, special teams, role changes and calendar stories | Partial | Saved `player_trends` / `pregame_stories` producers and existing prediction analysis | D2 · bounded consumer journey verified locally; production evidence remains partial; adjusted ratings/editorial gaps remain |
| PROP-004 | Season, career and ranked milestones | Partial | Saved `player_milestones` producer: season, prior-stored-season and supported reconciled career targets | D3 · bounded local consumer journey verified; production source coverage and all-time/franchise/country rankings remain open |
| PROP-005 | Supplemental live stats and revisions | Partial | GET `/api/nhl-game-live`: team and participating-goalie stats, sequence and timestamps | D5 · skater live coverage and post-final correction contract |
| PROP-006 | Player projections, matchup features and line probabilities | Partial | Existing prediction API; research response now attaches saved `custom_ev_pp_pk_v6` SOG means, revision and frozen context with regulation scope | D4 attachment verified locally; new individual probabilities and broader matchup/projection scope remain open |
| PROP-007 | Team and head-to-head results by window | Partial | Prediction matchup context and moneyline/puckline/total markets | D4 · general team-prop logs and exact period/interval support |
| PROP-008 | Quote history and book comparison | Gner8 only | — | No pricing feed required |
| PROP-009 | Data for albums and player detail | Partial | First SOG history read supports a bounded selection batch; existing reference, season, prediction and live routes | D0/D1 · bounded history/fact reads verified locally; broader discovery coverage and consumer acceptance remain open |
| PROP-010 | Fact IDs, revisions, correction and withdrawal signals | Partial | Game/producer fact registry, current-facts and changes APIs authored; existing prediction webhooks unchanged | Local registry/producer reconciliation verified; production storage observed read-only; downstream acceptance and notification delivery remain separate |

Coverage is assessed against the complete shared requirement, not merely the
presence of a table or similarly named output. Partial means reusable evidence
exists but the full capability is not supplied. Internal sources are identified
explicitly; they are not new partner endpoints. Available, Partial, Planned,
Missing and Unknown remain inventory labels, not proposed runtime API enums.
Detailed evidence and unresolved limits appear in the DIQ audit below.

Gner8 currently calls DIQ for NHL teams, players, season stats, game predictions,
game live stats, injuries, starting goalies and lineups. In particular, Gner8 uses
`GET /api/nhl-game-predictions` and `GET /api/nhl-game-live` with `nhl_game_id`.
Its current game probability importer accepts full-game moneyline, puckline and
total rows. Preserve those consumers when extending the API. The original
prediction/reference routes have no Props contract version. `draft-0.1` in the
shared fixtures remains proposed; the authored D1 history contract is separately
documented as `nhl-prop-history.v1` in the API guide.

## Shared feature map

| ID | Feature | Gner8 responsibility | DynastyIQ responsibility |
| --- | --- | --- | --- |
| PROP-001 | Market definitions | Map offered selections, subjects, lines and rules | Confirm statistical definitions and supported scopes |
| PROP-002 | Historical performance | Request exact lines, display results and preserve closing quotes | Supply eligible game logs, threshold results, samples and streaks |
| PROP-003 | Player trends | Surface and explain changes, route alerts | Detect form, role changes, special teams and storylines |
| PROP-004 | Milestones | Present approaching, matched, achieved and passed records | Maintain benchmarks, rankings and transitions |
| PROP-005 | Live tracking | Save personal targets, follow official updates, grade, notify and reconcile | Confirm supplemental stat coverage and corrections where needed |
| PROP-006 | Projections and matchup context | Match predictions to offered terms, enforce access | Supply projections, matchup evidence and validated probabilities |
| PROP-007 | Team props | Normalize team markets and show comparisons | Supply team and head-to-head history and projections |
| PROP-008 | Price intelligence | Compare quotes, line changes, price history and book rankings | No sportsbook pricing work |
| PROP-009 | Discovery and research | Build the mobile Props dashboard, albums and detail views | Provide the relevant data from PROP-002 through PROP-007 |
| PROP-010 | Personalization and delivery | Apply follows, permissions, Feed, notifications and preferences | Provide stable fact IDs, revisions and withdrawals |

Use these identifiers in both repositories. They describe engineering responsibilities. No commercial rights or ownership transfers are proposed. Gner8 handles the sportsbook provider, prices, normal-price calculation, closing quotes, user identities, permissions, saved targets, presentation, Feed, push delivery and final grading of personal selections. DIQ needs no user, payment or sportsbook account data.

## First end-to-end case

A user opens one NHL skater's **Over 3.5 shots on goal**. Gner8 has the current book prices. DIQ should identify the skater and game, supply recent SOG results against 3.5, explain qualifying trends and return any supported projection and probability for those exact terms. Gner8 attaches prices and follows official SOG as the game progresses.

**Pass condition** — A user can distinguish 3.2 projected shots, a line of 3.5, three recorded shots and a probability of recording at least four. Each may have a different source time. Missing projections or probabilities leave the historical facts usable. Do not derive probability from a mean or hit rate.

## Proposed exchange contract

| Operation | Gner8 input | DIQ response |
| --- | --- | --- |
| Coverage | League, season, requested statistics | Supported subjects, markets, scopes, history depth, model coverage and known gaps. An API documentation matrix is sufficient initially. |
| Game research | NHL game ID, subject IDs, unique market terms, windows | Results per subject and exact line, eligible logs, samples, projections, matchup context and optional probabilities |
| Slate discovery | Game IDs or an agreed slate date and time zone, optional category, page cursor | Compact facts for those games with evidence, reasons and links by ID to richer detail |
| Changes and reconciliation | Agreed update cursor or game ID and revision | New or revised facts, withdrawals, source timestamps and next cursor or a documented full refresh policy |

Prefer one prepared game or batch response serving many users. Deduplicate identical terms across sportsbooks. Agree on batch limits, pagination order, rate limits, cache validity, preparation states and retry timing. No synchronous model run on a Gner8 page request.

### Required semantics

- **Identity** — Use stable NHL game, player and team IDs. Preserve the subject’s team at the event and the opponent. A game-wide market such as both teams to score refers to the game, not a single player. Use stable franchise and country identifiers for historical rankings. Names and abbreviations are display values.
- **Selection** — Identify subject type, statistic, market type, period or bounded time interval, side, exact line where applicable, unit, overtime, shootout and participation rules. Define interval boundaries and no-score outcomes. Keep yes/no separate from over/under, full game separate from regulation and team totals separate from combined totals.
- **Naming** — Agree on unambiguous keys for SOG, attempts, goals, assists, combined points and power-play points. Gner8 translates SportsGameOdds `shots_onGoal` to SOG, `shots` to attempts, hockey `points` to goals and `goals+assists` to combined points. No vendor-specific naming is required inside DIQ.
- **Time and history** — Use ISO 8601 UTC timestamps for generated time, underlying data cutoff and last revision. Include season, competition type, evaluated window and sample size. Pregame history excludes the target game and all later results. Keep revisions reproducible. Local dates such as birthdays should retain their calendar meaning.
- **Model output** — Identify model, version, prediction ID, projection timestamp, unit, expected value of the statistic and exact supported outcome terms. Probabilities are fractions in [0,1]. State how pushes and voids are treated. Supply push mass for whole-number lines where modeled. Report an unsupported probability as unavailable. Separate actuals, estimates, historical hit rates and forecasts.
- **Availability** — Distinguish missing data, insufficient history, unsupported scope, pending preparation, stale, confirmed and corrected results. Allow partial success by subject or field. Preserve valid previous output during refresh and label its age. A null with a reason must not turn into zero.
- **Revisions** — Give each fact a stable ID and monotonic revision or equivalent ordering. Return changed, confirmed and withdrawn states. Distinguish an evaluated empty collection from a missing page. Replays must not create a second occurrence. Gner8 applies its own delivery preferences.

### Illustrative JSON fixtures

All IDs, results and probabilities here are fictional. These are logical request and response examples, not live routes or verified DIQ field names. Use the existing DIQ representation where equivalent.

**A · Exact-line request for one game**

```json
{
  "nhl_game_id": 2026020999,
  "as_of": "2026-12-29T18:00:00Z",
  "windows": [5, 10, 20],
  "selections": [
    {
      "selection_id": "s1",
      "subject_type": "player",
      "nhl_player_id": 8499999,
      "nhl_team_id": 10,
      "market_key": "player_shots_on_goal",
      "unit": "shots_on_goal",
      "bet_type": "over_under",
      "selection_key": "over",
      "line": 3.5,
      "period_key": "full_game",
      "includes_overtime": true,
      "includes_shootout": false,
      "participation_rule": "played"
    }
  ]
}
```

**B · Response excerpt for the five-game window** — The selection ID correlates to the immutable request terms. Standalone responses must include those terms or a stable reference that resolves to them. The five results below are oldest first.

```json
{
  "contract_version": "draft-0.1",
  "nhl_game_id": 2026020999,
  "generated_at": "2026-12-29T18:00:00Z",
  "data_through": "2026-12-29T17:55:00Z",
  "results": [
    {
      "selection_id": "s1",
      "nhl_player_id": 8499999,
      "history": {
        "basis": "requested_line",
        "window": 5,
        "games": [
          {"nhl_game_id": 2026020901, "value": 2, "grade": "miss"},
          {"nhl_game_id": 2026020915, "value": 4, "grade": "hit"},
          {"nhl_game_id": 2026020927, "value": 5, "grade": "hit"},
          {"nhl_game_id": 2026020952, "value": 4, "grade": "hit"},
          {"nhl_game_id": 2026020978, "value": 6, "grade": "hit"}
        ],
        "hits": 4, "misses": 1, "pushes": 0, "graded": 5,
        "hit_rate": 0.8, "streak": {"grade": "hit", "length": 4}
      },
      "projection": {
        "prediction_id": "demo-42",
        "model": "example-sog",
        "version": "example-1",
        "projected_at": "2026-12-29T17:58:00Z",
        "expected_count": 3.2,
        "probability": 0.41,
        "push_probability": 0,
        "basis": "conditional_on_participation"
      }
    }
  ]
}
```

**C · A role change and its later withdrawal** — Two successive deliveries for the same fact. The original promotion was projected. A revision should update the existing story.

```json
[
  {
    "fact_id": "demo-role-17", "revision": 1, "status": "projected",
    "nhl_game_id": 2026020999, "nhl_player_id": 8499999, "nhl_team_id": 10,
    "kind": "power_play_role", "from": "PP2", "to": "PP1",
    "affected_markets": ["player_power_play_points"],
    "source": "projected_lineup", "observed_at": "2026-12-29T17:45:00Z"
  },
  {
    "fact_id": "demo-role-17", "revision": 2, "status": "withdrawn",
    "nhl_game_id": 2026020999, "nhl_player_id": 8499999, "nhl_team_id": 10,
    "reason": "confirmed_lineup_retains_previous_role",
    "source": "confirmed_lineup", "observed_at": "2026-12-29T22:30:00Z"
  }
]
```

**D · A usable projection with an unsupported probability**

```json
{
  "selection_id": "s1",
  "expected_count": 3.2,
  "probability": null,
  "probability_status": "unsupported_line",
  "projected_at": "2026-12-29T17:58:00Z"
}
```

## Delivery checklist

Each milestone can reuse an existing service or response. Record deviations from the proposed defaults in the decision log. Mark work verified only after recording evidence from the DIQ repository and a consumer-readable example.

### D0 · Contract inventory | PROP-001, PROP-009, PROP-010

- [ ] Complete the coverage table and distinguish current API fields from internal-only analysis and planned capabilities.
- [ ] Agree on identifiers, market keys, eligibility rules, periods, revisions, refresh behavior and backward compatibility. Identify existing equivalents of A–D.
- [ ] Return one sanitized SOG response and one unavailable case. If unavailable today, label examples as proposed and identify the missing source.

### D1 · Performance history | PROP-002

- [ ] Support recent skater and goalie results for SOG, goals, assists, points, PP points, saves and available additional markets such as blocks, hits, TOI, plus/minus, faceoffs, goals against, wins and shutouts. Confirm which support first/last scorer, alternates and period splits.
- [ ] Return eligible game IDs, dates, actuals, units and grades for L5, L10 and L20 when available. Distinguish hit, miss, push, void, unavailable and did not play. Omit non-appearances from eligible slots. Break confirmed streaks on a push or ungraded appearance. Calculate hit rate as hits divided by hits plus misses, null for zero graded.
- [ ] Return full streak length beyond the visible window. Gner8 alerts at four hits and highlights five or more. It flags three or four misses and highlights five or more. Keep streaks against a user-selected line separate from historical closing-line comparisons. Gner8 supplies closing terms if needed.
- [ ] Verify Over 3.5 with four SOG is a hit. Exactly three on Under 3.0 is a push. Two hits, one miss, one push and one unavailable produce 2/3 graded.

### D2 · Trends, roles and stories | PROP-003

Optional player opportunity, shot generation and played deployment extension is
now authored for review (`player_trends_v1`), with its own migration and canonical
[NhlPlayerPregameTrends architecture](../architecture/stats/NhlPlayerPregameTrends.yaml).
Existing daily preparation admits upcoming skaters independently of mandatory
prediction inputs. Historical facts are read directly; no historical Pregame
rebuild or SAT model association is required. Recent 5/10/20 team-game windows
use the approved 21-game baseline segments. SAT HQ has separate optional
inspection and targeted repairs. Confirmed families publish through
`player_trends` in the existing fact registry. Missing extension data never
changes prediction readiness, input versions or engine calculations. Adjusted
linemate/opponent ratings remain deferred. The approved story increment below
adds the remaining D2 categories. Population and production execution are
separate from code publication.
A subsequent PROP-003 increment adds versioned, saved descriptions for measured
usage/shot changes and played partner/unit changes, with evidence references and
samples in the same API family. Existing numeric results can be annotated by
background publication without historical recalculation. Current/changes feed
identities are preserved. This remains descriptive evidence, without significance
thresholds or betting probabilities; validation execution is still outstanding.
The public game page now has authored L5/L10/L20 opportunity summaries under
Factors → Players and sample/deployment disclosures. A separately nullable public
pregame snapshot preserves all four pregame tabs through live and final stages;
new stages add tabs without removing prior ones. Background capture is fenced at
puck drop. Without that combined wrapper, existing pre-start canonical forecasts
and eligible saved trends remain available through a labelled compatibility read.
Only genuinely missing fields are unavailable; there is no rebuild or new
historical snapshot on read.
Migration `2027_01_01_000004_add_public_pregame_snapshot_to_nhl_games.php` is
required for retention; no historical backfill or scoring change is included.
Tests/build and live deployment validation remain unexecuted.


**Approved D2 story increment · 2027-01-01, authored for human review.**

`pregame_stories_v1` reuses the existing optional versioned table and bounded
admission/build/recovery jobs. It admits goalies alongside resolved skaters,
captures role changes and explicit removal, and publishes the independent
`pregame_stories` producer. Existing three-family trend identities and all
prediction scoring/readiness remain unchanged. No new migration or all-history
Pregame rebuild is required.

Implemented categories: independent G/A/PTS/PPP/hits/blocks comparisons; canonical
saved L3/L5/L10/L20 SOG; three-appearance above-baseline and multi-point runs;
verified first/last scorers; pooled goalie form with separately nullable,
model-identified GSAx; team PP/PK and penalty-pressure matchup observations;
authoritative role/selection/return and trade evidence; verified birthday,
hometown/birth-country and supported anniversary metadata. Missing editorial
or score-model evidence is explicit. Hometown/home-country game connections
remain unavailable without verified venue location. Adjusted linemate/opponent
quality, historical story population, full careers and D3 milestone/rank work
are not asserted by this increment.

Quarter/window membership and result extraction are shared with existing
Pregame code. Saved SOG serving reuses exact canonical context/lineage and a
read-only proof mode. Prevalidated upcoming lineups supply target participant
evidence; the system does not demand a future final boxscore. Default historical
Hygiene proof/repair behavior is unchanged. Supporting evidence changes wake
only the affected optional player; unchanged completed usage records survive.
SAT HQ displays separate story counts, observed workers, saved category details
and existing per-game repair controls. GETs never calculate or enqueue work.

See [architecture](../architecture/stats/NhlPregameStoryFacts.yaml),
[partner contract](../integrations/DIQ-API-Usage-Doc.md#saved-production-goalie-and-story-observations--prop-003--d2)
and [actual validation record](../testing/props-d2-stage-review.md).

| Signal | Proposed rule and required evidence |
| --- | --- |
| Above-baseline runs | Approved comparison: three consecutive appearances strictly above the selected 21-team-game-quarter reference, excluding these appearances from its components. Equality or an unknown result ends confirmation. Return values, component samples and a length lower bound. No career-baseline substitution, significance or predictive label. |
| Shot volume and production | Show last 3/5/10 SOG rates. Evaluate goals, assists, points, PP points, hits and blocks independently. Report consecutive multi-point games at two or more points per game, suggested trigger three straight. |
| Goalies | Where meaningful compare saves, wins and save percentage. Use total saves divided by total shots faced for the percentage baseline. Exclude zero-shot games from that measure. |
| Special teams | Aggregate the last three games against the earlier season, proposed minimum 10 earlier games. Hot PP requires at least +5 percentage points, six opportunities and PP goals in two games. Cold PK requires at least −5 points and six shorthanded situations. |
| Penalty pressure | Four or more shorthanded situations per game over three games or at least one above the earlier average. Show actual counts. Combine a hot PP facing both a cold PK and frequent penalties into a single matchup story. |
| First and last scorer | Track separately after two consecutive appearances. Use the entire game's first or last official goal including OT and excluding shootout attempts. A scoreless game cannot qualify. Keep this trend separate from book-specific grading. |
| Role and availability | Capture line, pairing, PP/PK unit, linemates, TOI, scratches, trades, injury returns and corresponding displaced players. Include old/new role, evidence, affected stats, source and confidence of the report. A role change alone does not establish improved production. |
| Calendar and returns | Identify available verified birthday, anniversary, injury return, hometown and home-country data. Distinguish scheduled, expected, confirmed, withdrawn and corrected. Flag editorial gaps such as legends and verified hometown connections. Gner8 schedules local day-before and day-of reminders. |

- [x] Code provides identifiers for game, team, subject, category and date; runtime population/consumer acceptance remain separate. Include evidence and time for every fact. Missing results interrupt a confirmed run. A non-appearance is skipped.
- [ ] D2 shot-volume serving consumes the canonical saved pregame SOG count, actual appearance sample and per-game rate for L3/L5/L10 (L20 also retained). Builder and Tier 3 Shots on goal support is authored for review; execution and historical population are not verified. Do not create a second rolling-history calculator or treat filtered evaluation SOG as official full-game results. Require matching cutoff, participant/source ownership and relevant dependency confirmation before publishing verified research facts. The approved story increment now authors detector thresholds, saved registry publication and partner serving; runtime population remains separate.
- [ ] Daily scheduled pregame maintenance owns full current-day preparation through that same builder, including non-final anticipated participants. SAT HQ Pregame maintenance owns historical gaps and rebuilding; a daily job does not scan or repair the entire database.
- [ ] Verify a career SOG average of 2.8 qualifies with 4, 3, 5 and fails with 4, 2, 5. Verify withdrawal of an expected return after a scratch. Identify how authorized lineup corrections supersede projected information.

### D3 · Milestones | PROP-004

| Scope | Targets and proposed alert distance |
| --- | --- |
| Season skaters | Goals, assists, points, hits, blocks and PP points every 10, within two |
| Season goalies | Wins and shutouts every five, within one |
| Prior season best | Freeze the best completed prior season. Skater categories within three. Goalie wins, shutouts, games and saves within one. No prior benchmark for a rookie. |
| Career skaters | Games every 100 within one. Goals, assists, points, shots, blocks, hits and PP points every 100 within three. |
| Career goalies | Games every 50, shutouts every five, wins every 10, all within one. Saves every 1,000 within 50. |
| All-time ranks | NHL top 50, current franchise top five and country top five. Use franchise-only production for franchise ranks. Compare historical and active players in the same scope. |

- [ ] Return subject, stat, position filter, scope, current value, target, distance, state and comparator names/IDs and ranks where applicable. Support skaters, forwards, defensemen, LW, C, RW and goalies separately.
- [ ] For a pass, distance equals comparator total + 1 − current total. Apply career distance windows. Include eligible players outside the cut, skip self and combine tied comparators. Distinguish ties, passes, matched highs and new highs. Detect crossing a target in a multi-unit update.
- [ ] Verify 397 career goals is three from 400. A goalie at 9,950 saves is 50 from 10,000. A player tied at 20 shutouts is one from passing 20. Do not treat absent historical records as zero.

### D4 · Projections, matchup context and teams | PROP-006, PROP-007

- [ ] Identify validated player and goalie projections and line-specific probabilities. Provide the model version, prediction time, supported scope, lineup context and missing-field reasons. Preserve prior usable results during replacement and distinguish stale lineup assumptions.
- [ ] Supply matchup evidence where available for opponent, home/away, former team, rest, pace, recent form and special teams. Return relevant counts and sample dates. Mark factual context separately from actual model inputs.
- [ ] For first and last scoring team, both teams to score and individual team totals, provide each team's last 1/5/10 eligible games and separate last 1/5/10 head-to-head results. Include hit counts, graded denominator, totals and missing-history flags.
- [ ] Return predicted team scores and supported period or interval totals with validated probabilities for matching terms. Define treatment of scoreless games, OT, shootouts and pushes. A full-game probability cannot fill a missing period value.

### D5 · Live coverage and revisions | PROP-005, PROP-010

- [ ] Identify stats already available from DIQ live data, timestamps, expected delay, finality and correction process. Gner8 has official NHL boxscore and play-by-play updates. Document any complementary fields needed to follow a player without a score change.
- [ ] Verify that late, duplicate and out-of-order deliveries can be reconciled. Provide an example for a corrected statistic, withdrawn story and a repeated unchanged response. Identify how missed updates are recovered.
- [ ] Specify how Gner8 can tell an unchanged snapshot from a failed refresh. Agree on post-final corrections and stable change identity. No personal tracker, grading of a user's saved target or notification fanout is requested from DIQ.

## Coordination and decision log

**Open decisions** — Regular season versus playoffs, multi-position classification, franchise lineage, country assignment, short careers, cold streak rules, editorial sources, interval boundaries, line eligibility, response sizing and update frequency. The thresholds in D1–D4 reflect product proposals. Report any differences from existing DIQ calculations before changing them.

**Handoff format** — For each feature, report ID, DIQ state, route and version, example or fixture, data limits, checks actually run, commit or release evidence, Gner8 integration impact and remaining blocker. Update the table and log when a feature changes. Keep provider readiness separate from Gner8 deployment. Send contract changes with an updated example so both repositories can track the same revision.

| Date | Feature | Decision or evidence | Next action |
| --- | --- | --- | --- |
| 2026-12-29 | All | Gner8 prepared draft 0.1 from the five Props specifications. No DIQ repository review or changes claimed. | DIQ to perform D0 and return the capability map. |
| 2026-12-29 | D0/D1 | DIQ adopted the blueprint and authored the first SOG history vertical after human implementation/push approval. Shared draft fixtures are distinct from the actual history API contract. | Human review and authorized execution checks; other D1 statistics remain open. |

**Source specifications** — Gner8 Prop Analytics, Gner8 Prop Trends, Gner8 Milestone Tracker And Prop Ui Dashboard, Gner8 Prop Tracker and Gner8 Props Addition Team Props. This brief includes the required rules so the source PDFs and Gner8 repository are optional for D0.

## DIQ audit · 2026-12-29

### Implemented interfaces and reusable engines

| Evidence | Current capability | Boundary for Props |
| --- | --- | --- |
| [Routes](../../routes/api.php), [reference controller](../../app/Http/Controllers/Api/NhlReferenceController.php) | NHL game/player/team identities and scoped partner routes | Preserve canonical NHL IDs. Current team metadata does not establish historical franchise membership. |
| [Season statistics](../../app/Services/NhlSeasonStatsPayload.php) | Season and L5/L10/L20 aggregate basic, on-ice and expected statistics | No requested-line grades or arbitrary pregame `as_of` logs. `source_fetched_at` is response generation time, not a verified results-through boundary. |
| [Shared calculator](../../app/Services/NhlCustomGamePredictionEngine.php), [configuration](../../config/nhl-custom-prediction.php) | Strength-specific SAT, SOG, goals and TOI; team score probabilities | `custom_ev_pp_pk_v6` allocates regulation time. Team score probabilities and public confidence are not individual prop probabilities. |
| [Prediction payload](../../app/Services/NhlGamePredictionPayload.php), [public game analysis](../../app/Services/NhlPublicGamePage.php) | Saved projections, revision-bound context, recent/baseline comparisons and selected insights | `player_pregame` selects recent scoring leaders and high projected goal scorers; it is not comprehensive player coverage. Current assists/PTS/PPP forecasting is not established. |
| [Community report calculations](../../app/Services/CommunityNotificationReport.php) | Leaders, calendar/recent windows, skater/goalie/line statistics, rookie and position filters | Reuse statistical helpers where compatible; top-ten presentation and notification delivery are not the research contract. |
| [Live API](../../app/Http/Controllers/Api/NhlGameLiveController.php), [shared live feed](../../app/Services/NhlLiveGameFeed.php) | Team SOG/SAT/hits/blocks/PIM/xG and participating-goalie saves/SA/SV%/GSAx | No general skater-stat collection in this partner endpoint. Terminal snapshot capture is not an indefinite post-final correction feed. |
| [Player import](../../app/Services/ImportNHLPlayer.php) | Historical season totals in `stats`, birth date and country code | Earlier seasonal evidence is useful but does not certify complete careers, national affiliation for rankings, or franchise-only production. |
| [Season-game evaluations](../architecture/stats/NhlSeasonGameEvaluations.yaml) | Frozen Train/Test membership, chronological replay, saved player/team evidence and version comparisons | Reuse orchestration where appropriate; player count-distribution calibration and prop-specific validation still need development. |
| [Prediction webhooks](../architecture/integrations/PredictionWebhookDelivery.yaml) | Durable outbox, revision identity, delivery retries, destination protection and reconciliation | Reuse the delivery pattern. Existing prediction events do not constitute a trend/milestone change feed or skater live subscription. |

Historical hit rates, descriptive stories, forecasts and evidence confidence must
remain distinguishable. Existing UI comparison thresholds must not silently
replace the D2 product rules. Proposed story thresholds do not establish a
predictive advantage.

### Database architecture and source quality

| Layer | Existing records | Reuse and limits |
| --- | --- | --- |
| Tier 1 · External ingestion | Official boxscores, play-by-play, shifts, identities, schedules/results and references | Verify presence and quality independently. Default-zero columns do not prove verified zero performance. |
| Tier 2 · Summarized facts | `nhl_game_summaries`, `nhl_shot_attempts_facts`, strength summaries, shift units/event links and faceoff facts | Normalize eligible game statistics and strength exposure using their source checks. Canonical event identity must exclude withdrawn/duplicate/shootout events as appropriate to the statistic. |
| Tier 3 · Pregame | Player/team pregame contexts, metric rows, league references and comparisons | Reuse strictly prior context with its actual cutoff and source/model ownership. Shared pregame is not yet fully independent of model ownership. |
| Published forecasts | `nhl_game_prediction_revisions` and associated runs, evidence and payloads | Reuse immutable revision identity, prediction time, model/algorithm and frozen lineup/context. Do not rewrite an old revision with today's context. |
| Historical aggregates | `stats`, `nhl_season_stats` and legacy `season_stats` | Select the appropriate source explicitly. Season aggregates do not substitute for per-game team membership, career completeness or accepted event-level history. |
| Proposed research serving layer | No dedicated Props storage or endpoint currently identified | Prepare shared histories/facts once per relevant source change. Exact-line evaluation should not duplicate whole pregame histories per book, user or line. |

Migrations remain schema authority. Relevant starting points include the
[boxscore migration](../../database/migrations/2025_08_04_200847_create_nhl_boxscores_table.php)
and [prediction revision migration](../../database/migrations/2026_10_22_000001_create_nhl_game_prediction_history_tables.php).

Source quality is a dependency, not a reason to withhold unrelated usable fields.
Official SOG history need not wait for all advanced shot or pregame metrics to
be repaired. A graded result requires evidence sufficient for that statistic and
scope. Preserve uncertainty when its dependencies are not established.

### Observed production example · SOG

This is a sanitized, rounded extraction from stored records read during D0, not
an HTTP response or a newly implemented research response. The read used a
read-only database transaction. It did not invoke forecast preparation or call
a partner endpoint that could enqueue work.

```json
{
  "prediction_revision_id": 4759,
  "nhl_game_id": 2026020628,
  "predicted_at": "2026-12-29T23:50:07Z",
  "algorithm_version": "custom_ev_pp_pk_v6",
  "player": {
    "nhl_player_id": 8474600,
    "player_name": "Roman Josi",
    "projected_sat": 8.1340,
    "projected_sog": 3.9465,
    "projected_goals": 0.2902
  },
  "strength_sog": {"EV": 2.7593, "PP": 1.0530, "PK": 0.1341},
  "prior_boxscore_sog_newest_first": [6, 5, 4, 3, 3]
}
```

The stored prior game IDs are `2026020621`, `2026020607`, `2026020596`,
`2026020581` and `2026020561`, dated December 28, 26, 22, 20 and 18 respectively.
These are raw stored examples, not a certified D1 eligibility, historical
availability or grading response. An arithmetic threshold comparison is not a
forecast probability. Do not infer completion-at-cutoff merely from game start
time and today's final status.

**Unavailable case, proposed representation only:** the observed player row has
no individual probability field. For the requested full-game Over 3.5 SOG,
including OT, a future response must express both the missing exact-term model
and the regulation scope of the available forecast. For example:

```json
{
  "contract_version": "draft-0.1",
  "selection": {
    "nhl_game_id": 2026020628,
    "nhl_player_id": 8474600,
    "market_key": "player_shots_on_goal",
    "selection_key": "over",
    "line": 3.5,
    "period_key": "full_game",
    "includes_overtime": true,
    "includes_shootout": false,
    "participation_rule": "played"
  },
  "available_projection": {
    "prediction_revision_id": 4759,
    "expected_count": 3.9465,
    "period_key": "regulation",
    "includes_overtime": false
  },
  "matching_probability": null,
  "reason": "No validated individual SOG probability model for these terms"
}
```

This illustrates the distinction to agree with Gner8; it does not add these keys
or a new runtime reason enum to the existing prediction API. Unsupported
probability must not hide usable history or a separately labelled projection.

The production `stats` sample contained 16,492 NHL seasonal rows with season
keys spanning `20022003` to `20262027`. This is aggregate depth evidence only;
it does not certify complete years, careers, every milestone statistic or
all-time rankings.

### Technical decisions and outstanding design questions

- Preserve the current winner engine. A player mean is not a distribution; do
  not publish a Poisson conversion or a historical hit rate as a validated
  individual prop probability without an approved model and held-out evaluation.
- Match regulation/OT, shootout, empty-net, period, participation and grading
  scope explicitly. Current regulation EV/PP/PK forecasts cannot silently fill
  full-game or period player markets.
- Keep historical fact correction separate from what was known before a past
  prediction. Freeze eligible source cutoffs, lineup assumptions and rule/model
  versions. Use conservative chronology when source completion time is absent.
- Preserve manual-lineup authority and existing eligibility/injury validation.
  Current authoritative lineups and a saved forecast's frozen lineup are separate
  evidence; report mismatches instead of silently relabelling old projections.
- Build histories and source-neutral facts on existing ingestion/summaries.
  Completing the broad shared-pregame migration is not a prerequisite to D1 SOG.
- Prepare shared data in bounded background work. Page reads must not launch a
  model or repeat league-wide preparation. Exact-line requests should reuse
  histories across books, with agreed batch limits, freshness and retry rules.
- Existing percentage statistics commonly use 0–100; probabilities use 0–1.
  Relative percentage changes and percentage-point differences need explicit units.
- Finalize supported regular-season/playoff scope, cross-season appearance
  windows, participant eligibility, cold-form rules, missing-history behavior,
  franchise/country identity and retention during each relevant contract review.

Additional reusable intelligence includes shot volume/quality, strength-specific
usage, IPP/on-ice contribution, defensive shot buckets, rest/congestion, line
combinations, rookie status and goalie expected-save/GSAx evidence. Some is
internal-only. Availability and forecast relevance must be verified independently;
goalie-neutral team scoring must not be described as applying a goalie adjustment.

## DIQ delivery sequence and approval boundaries

The approved sequencing recommendation preserves every shared feature and D0–D5
identifier. Moving a usable part of D4 earlier does not claim the whole D4
milestone is delivered.

| Order | Shared milestone | Observable scope | Current evidence/state |
| --- | --- | --- | --- |
| 1 | D0 · PROP-001/009/010 | Adopt this blueprint, record coverage and fixtures, then agree exact supported terms and update policy | Documentation authored for human review; draft contract is not consumer-accepted |
| 2 | D1 · PROP-002 | First SOG exact-line history with eligible logs, L5/L10/L20, full streaks and explicit missing data | Implemented at GET `/api/nhl-prop-history`; bounded authenticated history/projection journey and regression suites executed locally. Broader D1 and downstream acceptance remain open |
| 3 | D4, existing-output portion · PROP-006 | Attach correctly scoped saved projections and matchup context, tied to revision/lineup/cutoff | Saved regulation SOG means and frozen revision/lineup/context exercised locally; full-game scope mismatch and unmodeled probability remain explicit. Broader D4 remains open |
| 4 | D0/D5 lifecycle foundation, then D2 · PROP-003/010 | Stable fact identity, corrections/withdrawals, followed by descriptive trend and role facts | Registry/feed, optional producers and bounded consumer reconciliation verified locally; production evidence coverage and downstream acceptance remain open |
| 5 | D3 · PROP-004 | Verified season/prior-season milestones first, then career/rank scopes after depth checks | Season, prior-stored-season and supported career targets implemented and exercised through real producers and authenticated HTTP. Production evidence remains partial; ranking scopes remain deferred |
| 6 | D5 · PROP-005/010 | Complementary live stats and agreed sequence/finality/recovery/correction behavior | Proposed implementation; extend shared ingestion only for demonstrated gaps |
| 7 | D4, new-model/team coverage · PROP-006/007 | Validated individual exact-term probabilities and additional supported team markets | Separate research and implementation approvals; existing means do not satisfy this milestone |

No new PR ID is assigned here. Use the repository
[PR workflow](../pr-plans/pr-workflow.yaml) when opening implementation plans.
Do not overwrite the active Fantrax PR or mark a DIQ feature delivered from
Gner8-only work. Subsequent D1 expansion requires its own scoped approval.

### First implemented abstraction · human review pending

A Props research service owns the initial requested-line SOG evaluation and
research response assembly. Existing forecast, report and health abstractions
do not define that grading contract. The first vertical reuses their source
evidence instead of introducing a parallel prediction engine. Persistent
descriptive fact lifecycle remains future work.

The first surface is GET `/api/nhl-prop-history` using `nhl-stats:read`, explicit
supported terms, current prepared source-quality checks and existing NHL IDs.
It also selects one eligible successful saved revision for the batch and returns
each requested skater's existing SOG mean without blending revisions. Regulation
scope is explicit, and its mismatch with overtime-inclusive terms is flagged.
Legacy/unknown scope, missing players and inconsistent saved lineups retain
usable history with unavailable projection reasons. Current lineups, model
configuration, private coefficients and missing context are not reconstructed.
It accepts at most 20 selections and scans at most 10,000 participant rows per
batch, with explicit truncation. No schema, new queue or model calculation is
added. Canonical invariants are in
[NhlPropsResearch.yaml](../architecture/stats/NhlPropsResearch.yaml); the
[API guide](../integrations/DIQ-API-Usage-Doc.md) contains the request and response.
A separately approved fact ledger now has canonical rules in
[NhlResearchFacts.yaml](../architecture/stats/NhlResearchFacts.yaml). It stores
small public facts/provenance and immutable transitions, not copies of whole
pregame histories. The current scope is one game and detector, so producer
omissions cannot withdraw another detector's findings. Cross-game milestone
identity/season scopes remain D3 design work, not a claim of this first registry.

The optional `player_trends` producer is now authored for D2 publication. Reads
remain unassessed until a background producer has actually published for the
requested game. Deployment and population are not established by code publication. GET `/api/nhl-research-facts` provides a
fixed-watermark snapshot; `/changes` provides scoped ordered transitions.
Generation fencing rejects stale workers; complete empty results, partial
results and failed assessments are distinct. Existing prediction delivery is
not generalized or activated by this phase.

**Migration required before using the registry:**

```sh
php artisan migrate --path=database/migrations/2026_12_29_000001_create_nhl_research_fact_tables.php
```

This is a human-run command after deployment, not authorization for the agent
to apply a production migration. See the [registry review](../testing/nhl-research-facts-review.md).

The initial documentation and SOG history phases require no migration. Any later schema change must
name its migration and required human-run command in its own approved plan and
handoff. No migrations, queue operations, deployments or production writes are
authorized by this document.

### Validation scope for future implementation

Plan deterministic coverage before test authoring under the repository testing
standards. Include exact-line hit/miss/push/void, DNP versus unknown results,
zero-denominator hit rates, streaks longer than visible windows, scope mismatch,
strict cutoff and correction behavior, stable IDs, duplicate/out-of-order
revisions, batch limits, authorization and saved-response compatibility.

Model validation must measure player count error and calibrated probabilities
at supported lines on held-out games, with reliability/Brier or log-loss results
and relevant sample splits. Team winner accuracy alone is insufficient. Keep
test outcomes out of fitting/threshold selection and compare fixed cohorts.

Existing regression foundations were inspected in
[season stats](../../tests/Feature/NhlSeasonStatsApiTest.php),
[saved player context](../../tests/Feature/NhlPublicGamePageTest.php),
[game-market probabilities](../../tests/Feature/NhlGamePredictionsMarketProbabilityApiTest.php),
[live stats](../../tests/Feature/NhlGameLiveApiTest.php) and
[prediction webhooks](../../tests/Feature/PredictionWebhookDeliveryTest.php).
No test result is inferred from test existence. The first SOG vertical adds
`tests/Feature/NhlPropHistoryApiTest.php`; its coverage and execution limitations
are recorded in [the review](../testing/nhl-prop-history-review.md). No tests or
builds were executed under the current approval.

### Maintenance and verification record

Update the coverage table and the affected D0–D5 checklists with each approved
change. Record source/code version, environment, actual checks, consumer-readable
fixture, limitations and deployment separately. Promote implemented durable rules
to their canonical architecture/API/enum/schema documents instead of treating
this plan as architecture authority.

| Date | Scope | Evidence or decision | Remaining review |
| --- | --- | --- | --- |
| 2026-12-29 | D0 discovery | Read both Gner8 blueprints and DIQ code, migrations, architecture, API docs, test definitions and roadmap. Bounded production SELECTs used read-only transactions. Observed revision 4759 and historical aggregate span above. | Capability-wide production quality, actual partner HTTP behavior and full career coverage were not verified. No tests/builds/imports/queues or production writes were run. |
| 2026-12-29 | Sequencing | Human approved proceeding after the D4/lifecycle sequencing changes were explained. Shared feature scope and identifiers retained. | Individual implementation, consumer contract acceptance and deployment remain separate. |
| 2026-12-29 | Documentation | Incorporated draft 0.1 and added DIQ coverage, sample/unavailable case, source limits and phased delivery plan. | Awaiting human review; D0 checklists remain unchecked until their stated acceptance is established. |
| 2026-12-29 | D1 SOG implementation | Added a scoped history read with exact terms, recent windows, source-confirmed grades, full confirmed streak scanning and lower-bound flags. Added deterministic Pest coverage, canonical architecture, enums and consumer examples. | Tests/builds not run; no production mutation, deployment or Gner8 edits. Broader D1 and all new player probabilities remain open. |
| 2026-12-29 | D4 saved SOG attachment | Human approved implementation/push. Added frozen saved SOG estimate, revision/time/model, lineup/context metadata, scope mismatch and unavailable probability. Selected revisions respect the effective cutoff; reads do not prepare work or mix revisions. | 72 total authored history/projection test declarations, not executed. No migration, Gner8 edits, engine changes or production operations. Broader D4 remains open. |
| 2026-12-29 | PROP-010 lifecycle | Human approved implementation/push after read-only inspection. Three-table game/producer registry, internal bounded publisher, generation fencing, stable fact revisions/withdrawals and watermark-based read APIs authored. | Migration not run; no detectors activated, webhook changes or Gner8 edits. Tests/builds and production concurrency remain unverified. D2 is next after review. |

| 2027-01-01 | PROP-003 / D2 story increment | Approved implementation and push. Added optional production, canonical saved-SOG, streak, goalie, special-team, role/availability and verified calendar categories, sharing existing background capacity/storage. API current/changes serving and SAT HQ inspection extended. | Local validation and bounded production read-only observations are recorded in `docs/testing/props-d2-stage-review.md`. No production writes, queue operations, historical backfill or Gner8 changes. Human completion review remains pending. |


### PROP-003 / D2 · Homepage Trending presentation · 2027-01-02

Human approved implementation and push of the saved-comparison homepage view.
Trending uses saved production, individual EV shots/attempt rates, EV/PP usage
and goalie form, with exact quarter baselines and actual team-window samples.
All/Up/Down and Top 10 share deterministic comparison orders. Evidence drawers
retain cutoff, sample, revisions and projected/confirmed related observations.
A separate resumable presentation job reads current registry facts; it does not
calculate pregame or change engines. Daily optional Pregame ownership is unchanged.
Last Night and Tonight retain their existing selections. No arbitrary Trending
date range is offered until comparable saved facts exist for that range.

No new migration, production write, historical backfill or Gner8 change is part
of this increment. Runtime population and human acceptance are separate. Local
checks and baseline limitations: `docs/testing/homepage-saved-trending-review.md`.


### PROP-004 / D3 · First season milestone increment · 2027-01-02

Human approved implementation and push after two plan critiques. Scope is
regular-season round targets, last-season comparisons and the highest verified
stored prior-season totals. Career totals, all-time/franchise/country ranks,
live achievement processing, notifications and homepage redesign remain deferred.
The exact comparison scope is explicit rather than claiming a career personal
best from incomplete history. Goalies retain native decisions and shutout credit.

`NhlPlayerPregameMilestones` owns these rules under the canonical milestone YAML.
The independent version/producer reuses optional storage, admission/recovery,
shared two-calculation capacity and existing authenticated inspector/repair
routes. Same-source player totals are cached across upcoming targets; corrections
replace only affected optional records. No historical Pregame rebuild, migration
or prediction-engine change is required. Partner current/changes reads return
saved per-statistic confirmation and semantic milestone identifiers alongside
existing game-scoped fact revisions.

SAT HQ exposes independent progress, executing workers, saved comparisons and
source issue links. The API usage guide documents sample and incomplete/pending
handling. Production execution is separate from code publication; the existing
D2 read-only check and actual local validation results are recorded in
`docs/testing/pregame-milestones-review.md`. Human completion review remains open.

### First-party public game presentation · PROP-003 / PROP-004 · 2027-01-02

Factors gains revision-saved compact production rates and expandable existing
comparisons. A separate background player-context presentation uses confirmed
registry comparisons for the authoritative full game lineup, including goalies,
and approaching D3 milestone targets. Trending retains team-game windows,
quarter baselines, actual samples and individual evidence times. The existing
public snapshot preserves these sections through live/final stages. This does
not extend the partner prediction contract, change forecast formulas or certify
career/franchise depth. Human review remains open; see
`docs/testing/public-game-player-context-review.md` for checks and limitations.

### PROP-004 / D3 · Supported career increment · 2027-01-02

Approved audit and supported implementation/push. A read-only production audit of
646 upcoming-lineup candidate players found saved NHL career/season evidence
reconciling six skater statistics for 579 of 580 skaters, goalie GP/shutouts/saves
for 65 of 66 goalies and wins for 61. These counts certify source reconciliation,
not current-game publication readiness. See `docs/analysis/career-milestone-readiness.md`.

The existing optional milestone producer now combines reconciled closed-season
counts with verified pre-cutoff target-season facts, excluding the imported
current-season aggregate from addition. Supported career milestones use lifetime
IDs, per-statistic confirmation, correction/generation fences and existing
current/changes APIs. Game Factors and the SAT HQ inspector expose the counts;
missing career evidence cannot hide valid season targets or block predictions.
Career hits/blocks and all-time/franchise/country ranks remain unsupported/deferred.
No migration, provider fetch, historical Pregame rebuild, production write or
Gner8 change. Validation and human review state are recorded in
`docs/testing/career-milestones-review.md`.

### Public presentation size repair · 2027-01-02

Production read-only inspection found EDM–DET game 2026020655 had saved trend and
milestone records but no public snapshot. The existing capture job failed its
512-KiB archive limit because lineup prediction rows included full bucket trees.
The selected revision's two roster/lineup sections measured 1,103,733 compact JSON
bytes. Applying the approved public filter locally reduced that input to 35,007
bytes while preserving both eighteen-player projection lists and visible values.

The shared browser allowlist now covers cache, deferred, archive and compatibility
paths and compacts unused opportunity evidence. The worker keeps the overall size
limit and records source-bound safe errors without erasing a prior valid view.
Historical Matchup insight absence remains outside this repair. No production
job, cache write, prediction rebuild or Gner8 change was performed. Human review
and execution evidence: `docs/testing/public-pregame-size-repair-review.md`.


#### Public saved-view feedback follow-up · PROP-004 / PROP-009

Human review pending. Existing public Factors now separates presentation work
from saved trend/season/career evidence, names missing player/statistic evidence,
and observes explicit retry completion without repeated dispatch. Valid partial
results remain visible; archived predictions/context remain immutable. Legacy
career evidence still requires its existing optional Pregame producer; public
refresh does not calculate missing statistics. No new ingestion, schema,
historical rebuild or partner contract is introduced. Execution/consumer
acceptance is recorded in `docs/testing/public-pregame-feedback-review.md`.


### Bounded consumer acceptance · PROP-002/003/004/006/009/010 · 2027-01-02

Human completion review remains open. The acceptance PR exercises one consumer
journey through official SOG history, a saved regulation SOG estimate, original
trends, story publication, season milestones and supported career targets.
Actual calculators and registry run against a four-game deterministic fixture;
only authoritative participant selection and the unrelated mandatory scalar
orchestration boundary are controlled. The daily schedule entry point is
exercised through admission, workers, database results and authenticated HTTP,
without a page visit or forecast run. This is not a full season simulation or
an ingestion checker audit.

The new suite verifies identity and distinct evidence clocks, partial/null and
empty-assessment behavior, correction revisions, late-worker fences, repeated
admission, independent added subjects, role revisions, snapshot/change pagination
and read-only endpoints. Existing frozen-public-view tests are included in the
scoped verification. Local measurements pin fixture query/response regression
limits; they are not a production latency guarantee.

Read-only deployment observations found the app at `36fab6fd` at 2027-01-02
20:58 UTC. Latest cohorts for games 2026020655/656/657 have 40 partial milestone
records each; saved diagnostics cite Tier 1 boxscore participant coverage and
Tier 2 counting-stat conflicts. Career payload presence differs by cohort, so
absence is not interpreted as a confirmed lack of milestones. The enabled daily
Pregame schedule has no saved dispatch error. No source checks, jobs or stored
sports facts were changed by this PR.

Local consumer acceptance, production data completeness and Gner8 integration
acceptance are separate results. Production partner HTTP and Gner8 behavior are
not certified by a local test or a database SELECT. See
[the acceptance report](../testing/props-consumer-acceptance-review.md) for the
commands, exact outcomes, sanitized contract examples, fixture boundaries and
specific next source-repair actions. The implementation remains DIQ-only.
