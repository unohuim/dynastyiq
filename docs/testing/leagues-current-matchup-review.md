# Leagues current-period Matchup tab

## Files changed

- `app/Http/Controllers/LeagueController.php`
- `app/Services/FantraxLeagueService.php`
- `routes/web.php`
- `resources/js/pages/Leagues/Index.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/league-state.js`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `tests/Feature/LeagueMatchupTest.php`
- `docs/architecture/integrations/FantraxLeagueSync.yaml`
- `docs/architecture/ui/LeaguesHubLayout.yaml`
- `docs/integrations/fantrax-responses/get-league-info.md`
- `docs/integrations/fantrax-responses/source-map.md`
- `docs/ENUMS.md`, `docs/UI_DESIGN.md`, `docs/ARCHITECTURE_INVENTORY.md`
- This review.

## Finalized minimum coverage matrix

Coverage means authored assertions, not executed results.

| Requirement | Status | Test names |
| --- | --- | --- |
| Matchup follows Overview; initial render makes no provider request | COVERED | `places Matchup immediately right of Overview in shared league navigation`; `does not request Fantrax matchups until the tab is clicked` |
| Inertia prop survives page wrapper | COVERED | `passes the matchup endpoint through the Inertia page props` |
| Provider response → authorized HTTP response, current scoring period, names and ownership | COVERED | `returns the assigned team matchup and scores from configured provider endpoints` |
| Scoring versus roster periods, offsets, inclusive bounds, out-of-season | COVERED | `uses scoring periods rather than daily roster periods`; `honors provider timezone offsets and the inclusive start`; `honors the inclusive scoring period end`; `returns no current period outside the provider calendar` |
| Current period only, home/away, multiple pairings and explicit TBD/empty | COVERED | `returns only the current period pairing`; `supports a home team matchup`; `returns multiple current pairings for the owned team`; `keeps TBD opponents explicit without inventing a team`; `returns an empty current period without inventing a bye or score` |
| Existing canonical avatars and responsive content | COVERED | `renders current period dates and both teams with existing owner avatars`; `shows TBD without inventing a team or avatar`; `renders all current matchups rather than assuming one opponent` |
| No league sync, persistence or public caching | COVERED | `does not persist league settings schedule rows or queue a league sync`; `returns a private no store response with retrieval time`; `fetches a fresh provider response on each tab request` |
| Provider failure or malformed period/pairing stays retryable | COVERED | `returns a retryable failure when Fantrax fails`; `rejects missing scoring period dates instead of guessing from roster periods`; `rejects overlapping current periods`; `rejects a period without a timezone offset`; `rejects reversed scoring period dates`; `rejects a malformed current matchup instead of returning partial invented sides`; `does not return invalid JSON as an empty matchup` |
| Loading, retry, duplicate-click protection and stale/unmounted request safety | COVERED | `shows a loading state immediately and coalesces repeated clicks in flight`; `offers retry after a failed matchup fetch`; `handles an HTML response without printing a JSON parsing error`; `aborts the matchup request when the league workspace unmounts`; `rejects stale results from a previously selected league` |
| Repeat selection fetches again | COVERED | `retrieves fresh matchup data when the tab is selected again` |

## Requirements checklist

1. Add Matchup immediately after Overview on desktop/mobile — SATISFIED.
2. Fetch one configured Fantrax league-info response on selection, with server-owned membership and division scope — SATISFIED.
3. Identify the current scoring period using explicit provider timestamps — SATISFIED.
4. Show viewer-owned pairings, opponent identity, period and canonical avatars — SATISFIED.
5. Preserve multiple matchups, TBD, unsupported-provider and empty states — SATISFIED.
6. Add loading/retry behavior without a full league sync or background polling — SATISFIED.
7. No schema, migrations, persisted schedules/raw snapshots or cache build — SATISFIED. No migration required.
8. Keep shared navigation, app chrome, authorization and existing league features — SATISFIED by targeted diff review and authored coverage.
9. Update canonical domain/UI/enum/provider docs — SATISFIED.
10. Leave execution of tests and production operations to the human — SATISFIED.

## Endpoint × verb authorization/scope

Endpoint: GET `/leagues/{league}/matchup-payload`, `leagues.matchup.payload`.

| Scope | Expected | Test |
| --- | --- | --- |
| Guest | 401, no provider request | `blocks guests before contacting Fantrax` |
| Disconnected viewer | 409, no provider request | `requires a ready fantasy connection` |
| No assignment | 404 | `hides leagues not assigned to the viewer` |
| Inactive assignment | 404 | `hides inactive assignments` |
| Other connected user | 404 | `does not let another connected user read this league` |
| Active assigned team | 200 | `returns the assigned team matchup and scores from configured provider endpoints` |
| Team from another league | Not exposed | `does not borrow team identities from another league` |
| Opponent outside viewer division | Not exposed | `does not expose opponents outside the viewers division` |
| Unowned pairing | Not exposed | `uses the current viewer team even when other teams have pairings` |
| Unsupported provider without readiness | 404, no provider request | `does not fetch unsupported providers` |
| Authorized unsupported provider | 422, no provider request | `returns explicit unsupported status for an authorized non Fantrax league` |
| Raw payload/owner identifiers | Not exposed | `does not expose provider raw payload or owner identifiers` |

Organization roles grant no additional league access here. Existing active user
provider membership is the boundary; no commissioner bypass is introduced.

## Frontend component checklist

- COVERED: navigation order and page-local tab validation.
- COVERED: Inertia wrapper prop forwarding and lazy request URL.
- COVERED: accessible busy/loading, empty/TBD and retry states.
- COVERED: multiple matchup cards and established avatar helpers.
- COVERED: one in-flight request, fresh re-selection, abort and stale-response fencing.
- COVERED: unsupported-provider and invalid-JSON responses.
- Deterministic fixtures, mocked HTTP, controlled clock and fake timers retained.
- No new global state, dependency, Blade or Livewire runtime introduced.

## Per-file test count report

- `tests/Feature/LeagueMatchupTest.php`: 37 direct `it(...)` declarations.
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`: 107 direct `it(...)` declarations.

## Checks actually performed

Manual source/diff review and `git diff --check`.
Tests, CI, lint, builds, imports, syncs, migrations and production operations were
not run. No live Fantrax response was fetched during this implementation;
consumption follows the repository's recorded provider response contract.

Human verification commands:

```sh
php artisan test tests/Feature/LeagueMatchupTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js
```
