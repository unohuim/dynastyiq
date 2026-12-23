# Fantrax API Reference

Version: v1.8 (Beta); authentication and endpoint documentation rechecked December 22, 2026.

Primary source: [Fantrax developer documentation](https://www.fantrax.com/developer).
The current JavaScript-rendered page was reviewed directly; search-indexed copies
may still show the earlier examples without API keys.

## Introduction

The Fantrax REST API provides access to data for fantasy leagues on Fantrax.

The API is draft/beta documentation. Fantrax notes that the API has been built, and will continue to be built, based on user needs. A more complete document is expected in the future.

Response semantics that affect DynastyIQ league setup, roster sync, draft sync, availability, community workflows, or UI behavior are documented under `docs/integrations/fantrax-responses/`. Before adding or changing Fantrax API consumption, consult `docs/integrations/fantrax-responses/source-map.md` so the code reads from the correct authoritative provider payload. When DynastyIQ consumes a Fantrax endpoint and a new meaningful response data point is discovered, the matching response semantics file and source map must be updated.

## API Usage

### General

The Fantrax API is a REST API. Requests are made with HTTP requests, and responses are returned in JSON format.

### API key and user secret ID

Every external API request requires a Fantrax-issued **API key**. Supply it as
the `apiKey` query parameter for GET, or as `apiKey` in the JSON body for POST.
The current documentation does not specify a Bearer token or API-key header.
Also send an identifying `User-Agent`, such as `DynastyIQ/1.0`; missing user
agents can be rejected at the edge with HTTP 403 / error 1010 before API handling.

The API key and the user's **User Secret ID** are different credentials:

| Credential | Purpose | Required where |
| --- | --- | --- |
| Fantrax-issued API key (`apiKey`) | Authorizes the API consumer and its permitted league/IP scope. | Every external API call. |
| User Secret ID (`userSecretId`) | Identifies whose owned leagues/teams to discover. | `getLeagues`, in addition to a multiple-league API key. |

Adding `userSecretId` to a roster or draft-pick request does not replace `apiKey`.
The existing DIQ user secret remains encrypted in `IntegrationSecret`; it is not
the developer API key and is not a Fantrax website session.

Request a key using the form on the developer page. Fantrax reviews requests and
emails approved keys. The two options have different scopes:

| Key type | Scope and acquisition | Endpoint implications |
| --- | --- | --- |
| Single-league · My own league | Select or supply the league; the key remains usable when that league renews. | Its own League Info, League Seasons, Draft Picks, Draft Results, Team Rosters, Standings and Matchup Scores; also Player IDs and Player Info/ADP. It cannot support `getLeagues`. |
| Multiple-league · Site/app/service | Supply company/site details, server IP addresses, intended use and contact email. Requests must originate from registered IPs. | Required for `getLeagues` and for a service reading multiple leagues. |

DynastyIQ's existing user-secret league-discovery flow needs a multiple-league
key alongside each connected user's secret ID. Register the outbound public IPs
of every server that will actually call Fantrax, including application and queue
servers as applicable. Do not assume a successful request from one host proves
another host is authorized.

For a single-league key, omitting `leagueId` selects that league's newest season.
Except for `getLeagueSeasons`, Fantrax returns HTTP 307 to the URL containing the
season's league ID; the client must follow redirects. Explicit season IDs are
preferable for historical reads.

Keys are issued for personal non-commercial use or tools supporting leagues
hosted on Fantrax. The developer page also imposes restrictions on league/data
migration to competing league-hosting services and on competing products, and
reserves the right to limit or withdraw access. Review the linked Terms of Service
(including section 8.12) and obtain approval for DynastyIQ's stated use; this is a
provider requirement, not a claim that DIQ's use has been approved.

### DIQ runtime authentication

`config/apiurls.php` reads the application-wide developer key from
`FANTRAX_API_KEY` and sets `auth.in=query`, `auth.name=apiKey` and the identifying
`DynastyIQ/1.0` User-Agent. It is separate from each user's encrypted
`IntegrationSecret`. Never place the developer key in source, browser props,
public payloads or per-user credentials.

`HasAPITrait.getAPIData` routes Fantrax through a provider-scoped request path.
Both that path and `getApiUrl` refuse a missing/blank configured key before a
request. The configured key overrides caller-supplied query credentials.
Matchup league-info and score requests use the same path with their existing
20-second timeout; general Fantrax requests retain a 30-second timeout.

Public shared-roster visits do not call this API or dispatch updates. They read
the selected team's saved roster and future assets immediately. Existing
scheduled/queued league and draft updates maintain those saved sources; source
age does not cause the public page to perform acquisition.

This covers manual account connection and refresh, Discord connection through
the shared connector, manual/scheduled/identity-triggered league refreshes,
roster/scoring reads, community league/draft reads, draft polling and mirrors,
player-import preparation and legacy player import, and the API logo-inspection
command. Payload-backed draft jobs make no extra request, but reject saved
provider error envelopes before persistence.

Missing keys, denied key/IP access, request limits, transport/HTTP failures,
non-JSON data and top-level `error`/`pageError` envelopes are explicit failures.
HTTP 200 is not sufficient evidence of success. Failure messages never echo
provider bodies or chain credential-bearing transport exceptions. Invalid
league-list shapes have a separate connection error instead of being labelled
an invalid user secret. Existing valid-empty league-list behavior is unchanged.

League-info and roster requests finish before league-settings mutations. A
rejected response must not clear saved rosters, scoring settings or future picks,
or broadcast a successful queued league sync. Optional draft/player-stat
refreshes retain their existing non-blocking semantics and preserve saved data
on failure. Other providers keep their existing request behavior.

The website `/fxpa/req` player-performance read and authenticated browser logo or
transaction workflows are separate interfaces. Do not attach the developer key
to them or assume it supplies a website login. The official API still does not
have a documented individual fantasy-player stat endpoint.

Configure the key on every application/worker host that calls Fantrax and have
Fantrax approve each outbound server IP. After deploying configuration/code,
refresh Laravel's cached configuration and gracefully reload long-running
Horizon workers through the normal deployment process. Adding a value to an
environment file alone does not update an already cached configuration or worker.
No production configuration, provider request or worker restart was performed
for this code change; successful authenticated access still requires an approved
host and a real runtime check.

Extra request data can be sent either as query string parameters or as JSON in the body of a POST request.
Endpoint parameter lists below omit the shared `apiKey` requirement; a list saying
"None" never means the endpoint is unauthenticated.

Equivalent request examples:

```text
https://www.fantrax.com/fxea/general/getAdp?sport=MLB&apiKey=[API_KEY]
```

```http
POST https://www.fantrax.com/fxea/general/getAdp
Content-Type: application/json

{"sport":"NFL","apiKey":"[API_KEY]"}
```

## Endpoints

### Retrieve Player IDs

Retrieves the Fantrax IDs that identify every player. Other Fantrax API calls use these IDs to refer to players.

URL:

```text
https://www.fantrax.com/fxea/general/getPlayerIds?sport=NFL&apiKey=[API_KEY]
```

Request parameters:

None documented.

DynastyIQ usage:

- Config key: `fantrax.players`.
- Current role: source list for the Fantrax player import.
- Evaluation focus: verify whether IDs include inactive/minor/free-agent pool players and whether IDs are stable across leagues.
- Not enough by itself for roster display because it returns identifiers, not league-specific eligibility or ownership context.

### Retrieve Player Info / ADP

Retrieves ADP (Average Draft Pick) information for all players in the specified sport, with optional filters.

URL:

```text
https://www.fantrax.com/fxea/general/getAdp
```

Request parameters:

| Parameter | Required | Description |
| --- | --- | --- |
| `sport` | Yes | One of `NFL`, `MLB`, `NHL`, `NBA`, `NCAAF`, `NCAAB`, `PGA`, `NASCAR`, `EPL`. |
| `position` | No | Standard position abbreviations, such as `QB` or `WR` for football. |
| `showAllPositions` | No | Whether to show the default position or all Fantrax positions for the player. Can be `true` or `false`. |
| `start` | No | Start offset. |
| `limit` | No | Result limit. |
| `order` | No | Player order. Can be `Name` or `ADP`; defaults to `ADP`. |

Request body examples:

```json
{"sport":"NFL","apiKey":"[API_KEY]"}
```

```json
{"sport":"NFL","position":"QB","start":1,"limit":5,"order":"NAME","apiKey":"[API_KEY]"}
```

Query string example:

```text
https://www.fantrax.com/fxea/general/getAdp?sport=NFL&apiKey=[API_KEY]
```

DynastyIQ usage:

- Config key: `fantrax.adp`.
- Candidate role: supplement Fantrax player import with broad player-pool information and optional all-position data.
- Evaluation focus: call with `sport=NHL&showAllPositions=true&limit=10` and inspect whether returned player IDs match `getPlayerIds` IDs, whether position eligibility is league-neutral or league-specific, and whether inactive/minor players appear.
- Do not use ADP as roster membership truth; it is player-pool/draft-market context.

### Retrieve League List

Retrieves the list of leagues, including the name and ID of each league, and the name(s) and ID(s) that the user owns in each league.

URL:

```text
https://www.fantrax.com/fxea/general/getLeagues
```

Request parameters:

| Parameter | Required | Description |
| --- | --- | --- |
| `userSecretId` | Yes | Secret ID shown on the Fantrax user profile screen. |

This call requires a **multiple-league** API key as well as `userSecretId`.

Request body example:

```json
{"userSecretId":"[USER_SECRET_ID]","apiKey":"[API_KEY]"}
```

Query string example:

```text
https://www.fantrax.com/fxea/general/getLeagues?userSecretId=[USER_SECRET_ID]&apiKey=[API_KEY]
```

DynastyIQ usage:

- Config key: `fantrax.user_leagues`.
- Current role: user Fantrax connection bootstrap.
- Evaluation focus: confirm league IDs, owned team IDs, team names, and whether leagues that are inactive, archived, or non-hockey appear.
- This endpoint should remain the source for discovering a user's Fantrax leagues from their secret ID.

### Retrieve League Info

Retrieves information about a specific league. This includes team names and IDs, matchups, players in the pool with info, and many league configuration settings.

URL:

```text
https://www.fantrax.com/fxea/general/getLeagueInfo?leagueId=[League ID]&apiKey=[API_KEY]
```

Request parameters:

None documented.

DynastyIQ usage:

- Config key: `fantrax.league_info`.
- Current role: league-specific enrichment for Fantrax sync.
- Useful payload areas observed so far:
  - `playerInfo`: keyed by Fantrax player ID, includes `eligiblePos` and ownership-style `status`.
  - `rosterInfo`: candidate source for roster slot settings, display order, and league-specific roster constraints.
- Evaluation focus:
  - Confirm whether every rostered player ID from `getTeamRosters.rosters.*.rosterItems.*.id` exists in `playerInfo`.
  - Confirm whether `playerInfo.*.eligiblePos` is league-specific and more complete than roster item `position`.
  - Confirm whether `playerInfo.*.status` uses `T` for taken and `FA` for free agent; do not treat it as active/bench/minors roster status.
  - Inspect `rosterInfo` for slot names, counts, minimums/maximums, position limits, and ordering.
- Current app behavior should prefer `playerInfo.*.eligiblePos` for `platform_roster_memberships.eligibility` when syncing rostered players.
- Free-agent storage is intentionally deferred until the app has a dedicated model for league-specific player pool state.

### Retrieve League Seasons

Lists the readable seasons of a league, newest first. Renewing a league produces
a different league ID for each season; pass the desired season's ID to historical
league, roster and draft reads.

```text
https://www.fantrax.com/fxea/general/getLeagueSeasons?leagueId=[LEAGUE_ID]&apiKey=[API_KEY]
```

`leagueId` is optional with a single-league key. With a multiple-league key, supply
the ID of any season belonging to the league. Documented response shape:

```json
{"seasons":[{"year":2026,"leagueId":"[CURRENT_SEASON_LEAGUE_ID]"},{"year":2025,"leagueId":"[PRIOR_SEASON_LEAGUE_ID]"}]}
```

This is a provider capability; DIQ does not yet configure this endpoint or import
league-season relationships. Do not infer those relationships from names alone.

### Retrieve Draft Pick Info

Retrieves future and current draft picks in a specific league.

URL:

```text
https://www.fantrax.com/fxea/general/getDraftPicks?leagueId=[League ID]&apiKey=[API_KEY]
```

Request parameters:

None documented.

DynastyIQ usage:

- Config key: `fantrax.draft_picks`.
- Candidate role: future draft asset tracking for dynasty leagues.
- Evaluation focus: inspect owner team IDs, original team IDs, season/year fields, round fields, pick numbers, conditions, and whether traded future picks are represented.
- Do not map this into roster tables; it likely needs a dedicated draft asset model if adopted.

### Retrieve Draft Results

Retrieves draft results for a specific league. Results can be retrieved live during a draft.

URL:

```text
https://www.fantrax.com/fxea/general/getDraftResults?leagueId=[League ID]&apiKey=[API_KEY]
```

Request parameters:

None documented.

DynastyIQ usage:

- Config key: `fantrax.draft_results`.
- Candidate role: historical draft context and player acquisition source.
- Evaluation focus: inspect whether the payload includes Fantrax player IDs, pick number, round, team ID, timestamp, auction value, keeper flags, and live draft status.
- If adopted, store as league draft history rather than mutating current roster membership directly.

### Retrieve Team Rosters

Retrieves roster data for all teams, including salary and contract data if the league uses it, plus rostered players, statuses, and positions.

By default, rosters are retrieved for the upcoming/current period. The current period changes once the last game of the period starts. A specific period can also be requested.

URL:

```text
https://www.fantrax.com/fxea/general/getTeamRosters?leagueId=[League ID]&period=6&apiKey=[API_KEY]
```

Request parameters:

| Parameter | Required | Description |
| --- | --- | --- |
| `period` | No | Lineup period for which rosters are returned. |

DynastyIQ usage:

- Config key: `fantrax.team_rosters`.
- Current role: authoritative source for current team roster membership.
- Useful payload areas observed so far:
  - `rosters`: keyed by Fantrax team ID.
  - `rosterItems`: includes player `id`, lineup `position`, salary, and roster `status`.
  - `rosterItems.*.status`: observed values include `ACTIVE`, `RESERVE`, and `MINORS`.
- Evaluation focus:
  - Confirm that all league teams are returned, not only the authenticated user's teams.
  - Confirm `status` semantics across leagues with minors, reserve, injured reserve, and custom bench slots.
  - Confirm whether `position` is assigned lineup slot or base position, and prefer `getLeagueInfo.playerInfo.*.eligiblePos` for eligibility when available.
- This endpoint should remain the source of truth for who is rostered on each team and whether they are active, reserve/bench, or minors.

### Retrieve League Standings

Retrieves the current league standings. This includes basic standings data such as rank, points, W-L-T, games back, and win percentage.

Individual stats are not yet included, but Fantrax expects to include them in a future release.

URL:

```text
https://www.fantrax.com/fxea/general/getStandings?leagueId=[League ID]&apiKey=[API_KEY]
```

Request parameters:

None documented.

DynastyIQ usage:

- Config key: `fantrax.standings`.
- Candidate role: league context for team ordering, playoff race context, and commissioner/team overview surfaces.
- Evaluation focus: inspect team IDs, rank, points, record fields, win percentage, games back, division support, playoff seed, and whether standings match Fantrax UI ordering.
- Do not use standings to infer roster membership or user ownership.

### Retrieve Matchup Scores

Verified source: [Fantrax developer documentation](https://www.fantrax.com/developer).

`GET /fxea/general/getMatchupScores?leagueId=...&period=N&apiKey=...` returns the head-to-head
scoring-period scores. Send `User-Agent: DynastyIQ/1.0`. Always pass the explicit
scoring period selected from `getLeagueInfo.scoringPeriods`, since the provider's
default period may advance before its calendar window closes.

Observed SDL and CLH responses contain top-level `period` and `matchups`, with
`away`/`home` fields `teamId`, `teamName`, `score`, `gamesPlayed`. Category leagues
also expose `categoryWins`, `categoryLosses`, `categoryTies` (potentially fractional).
`categories[]` contains `name`, `shortName`, `group` and side-specific `value`,
`display`, `points` or `outcome`. Omitted fields are unknown, not implicit zero.
Count-best-players leagues can omit category breakdowns. Do not reconstruct or
replace the provider's score from category or player totals.

### Current-period player performance (website RPC)

The external API's matchup scores and rosters do not include individual period
performance. A separately verified read-only website request uses:

```json
{"msgs":[{"method":"getLiveScoringStats","data":{"leagueId":"LEAGUE_ID","period":"11","viewType":"2","playerViewType":"2","sppId":"-1","newView":"True","date":"2026-12-08","matchupId":"AWAY_HOME"}}]}
```

POST to `https://www.fantrax.com/fxpa/req?leagueId=LEAGUE_ID`. This POST reads data;
it does not save a lineup. Verify `responses[0].data.displayedSelections.period`
and `viewTypeId` (`2`, Period) before interpreting any totals. `period=1` returns
the first scoring period, not today's data. `viewType=1` is Day, not Period.

Observed SDL period 11 player ACTIVE totals reconciled to its external matchup
score. CLH returned `WARNING_NOT_LOGGED_IN` for the website RPC while its external
matchup scores remained available. Authentication requirements are per league;
a connected API secret is not a website session.

`statsPerTeam.allTeamsStats[teamId].ACTIVE.statsMap[playerId]` gives earned period
performance: `object1` is fantasy points, `object2[]` has `scipId`, numeric `av`,
formatted `sv`, and contributed `fpts`. Synthetic `_...` rows are not players.
Resolve player identities across `scorerMap` status/team groups (a player may
now be benched or on another roster while retaining earlier ACTIVE credits), and use
`scoringCategoriesPerGroup` for column keys/names. Group 2010 is skaters; 2020
is goalies. Do not use BENCH totals or current roster membership to invent earned
performance. Never substitute NHL season totals for provider period results.

Matchup retrieval is API-only: no signed-in browser, stored session cookies, or
configured browser profile is used. Provider sign-in/membership errors return
`status: unavailable` with an API-availability message. Scores and pairing
selection remain usable. An existing browser profile does not change this result.
This read path stores no provider payloads or player stats and queues no imports.

## Local Payload Evaluation

Codex sessions must not read `.env*` files or commit real Fantrax secrets. Use these commands locally with your own values, then paste sanitized payload excerpts back into the chat when deeper evaluation is needed.

Set shell variables:

These are local diagnostic placeholders, not implemented DIQ deployment settings.
Use a key authorized for the requested league and your outbound IP.

```bash
export FANTRAX_SECRET_ID='your-secret-id'
export FANTRAX_API_KEY='your-approved-api-key'
export FANTRAX_LEAGUE_ID='your-league-id'
export FANTRAX_PLAYER_ID='player-id-from-roster-or-player-list'
```

Fetch payloads:

```bash
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getLeagues?userSecretId=${FANTRAX_SECRET_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getLeagueInfo?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getTeamRosters?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getPlayerIds?sport=NHL&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getAdp?sport=NHL&showAllPositions=true&limit=10&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getDraftPicks?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getDraftResults?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getStandings?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getLeagueSeasons?leagueId=${FANTRAX_LEAGUE_ID}&apiKey=${FANTRAX_API_KEY}" | jq .
curl -sS -L -A 'DynastyIQ/1.0' "https://www.fantrax.com/fxea/general/getMatchupScores?leagueId=${FANTRAX_LEAGUE_ID}&period=5&apiKey=${FANTRAX_API_KEY}" | jq .
```

These examples describe the external API, not the authenticated website RPC.
Do not print real keys, full credential-bearing URLs, request bodies or user secret
IDs in logs, screenshots or shared diagnostic output. Check for an `error` object
before interpreting the payload; piping JSON to `jq` does not validate success.
The legacy `player_data` / `getPlayerProfile` configuration is not listed on the
current developer page and should not be presented as a newly verified endpoint.

Fantrax logo work is currently tabled. Do not wire new Fantrax logo persistence or UI from these payloads without reopening the feature and adding fresh tests.

The legacy diagnostic command remains available for manual investigation only:

```bash
php artisan fantrax:inspect-logos "${FANTRAX_LEAGUE_ID}" --platform-id --json
```

The command checks `getLeagueInfo`, `getTeamRosters`, and `getStandings`, then prints only logo-like keys or image URLs with their JSON paths. It is not part of active Fantrax logo support.

Inspect browser network responses for the authenticated Fantrax web app:

```bash
node scripts/inspect-fantrax-network.mjs
```

The script uses `FANTRAX_BROWSER_PROFILE_PATH` for its persistent Chromium profile,
falling back to `/tmp/dynastyiq-fantrax-profile` when the variable is not set. If the
Fantrax page requires login, use the opened browser window to log in, then reload
the page. It prints matching XHR/fetch/document excerpts and `fantraximg.com` image
requests. For matched POST/PUT/PATCH browser requests, it
also writes the request body so authenticated `fxpa/req` payload names can be
identified without logging cookies or authorization headers. Inspection dumps are
written under `docs/inspection` as you browse, using the current league and page route, such as
`league_uf1sdl47mo6nzpr6_home_reload_1.txt` or
`league_uf1sdl47mo6nzpr6_standings.txt`.

The league-scoped Fantrax team logo sync backend remains hibernated. The shared server Chromium profile model does not scale across commissioners because the configured profile must be authenticated as a Fantrax account that can access the target league. Future commissioner-facing Fantrax logo collection should use a per-commissioner approach instead of depending on one shared production browser profile.

Pass a URL only when a specific starting page is needed:

```bash
node scripts/inspect-fantrax-network.mjs "https://www.fantrax.com/fantasy/league/${FANTRAX_LEAGUE_ID}/standings"
```

Observed Fantrax web team logo format:

```text
https://fantraximg.com/logos/{bucket}/tmLogo_{logoId}_128.webp
```

Example:

```text
https://fantraximg.com/logos/yyu/tmLogo_yyu4dyusmora3ff8_128.webp
```

The `logoId` is not the Fantrax team ID. Authenticated web payloads observed via
`fxpa/req` can include direct mappings such as `fantasyTeams.*.id` to
`fantasyTeams.*.logoUrl128` and user league-list `teamId` to `teamLogo`.

Minimum inspection checklist:

- `getLeagueInfo.playerInfo`: count records, sample rostered IDs, compare `eligiblePos` against Fantrax UI.
- `getLeagueInfo.rosterInfo`: identify slot names, counts, ordering, reserve/minor/injured settings.
- `getTeamRosters.rosters.*.rosterItems`: sample `id`, `position`, `status`, salary fields, and whether every team appears.
- `getAdp`: compare player IDs and all-position data against league-specific `playerInfo`.
- `getDraftPicks`: confirm future pick shape and whether original/current owner team IDs are present.
- `getDraftResults`: confirm player IDs, team IDs, pick order, and whether auction/keeper metadata exists.
- `getStandings`: confirm team IDs and ordering fields match Fantrax UI.


### Public shared roster with missing picks

For a valid `/public/r/{shortcode}` or legacy `/shared/rosters/{token}` page,
zero owned picks triggers direct app-server reads of `getTeamRosters` and
`getDraftPicks`, using the configured developer key. Fantrax returns league-wide
payloads; DIQ filters roster persistence to the authorized shared team and merges
only that team's future assets. Existing canonical identity/metadata rules apply.
No league-info call, draft-history mirror, queue dispatch or other-team sync is
performed. Each request has an eight-second timeout. A database-backed team lock
coalesces concurrent refreshes. Both responses must be usable before transactional
persistence; failures retain saved data and produce a generic page error.

Full scheduled draft observations retain `future_draft_assets.checked_at`.
Team-only observations record `future_draft_assets.team_checked_at[providerTeamId]`
without claiming other teams were refreshed or replacing their saved inventories.
A newly acquired asset replaces an old owner entry for that same year/round/origin.
Nonzero saved inventories and standalone public `players-payload` reads remain
saved-only. Legitimately zero-pick teams retry on subsequent page visits; this
change does not repair Horizon's unapproved outbound IP.
