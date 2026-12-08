# Current matchup scores and selected player performance

## Files changed

- `app/Services/FantraxLeagueService.php`
- `app/Services/FantraxTransactionHistoryBrowserRpc.php`
- `app/Http/Controllers/LeagueController.php`
- `config/apiurls.php`, `routes/web.php`
- `scripts/fetch-fantrax-matchup-rpc.mjs`
- `resources/js/pages/Leagues/Index.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.vue`
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`
- `tests/Feature/LeagueMatchupTest.php`
- `tests/Feature/LeagueMatchupPerformanceTest.php`
- Canonical Fantrax league-sync, transaction-browser and leagues-layout YAML;
  provider API/source-map/league-info docs; ENUMS, UI_DESIGN and derived inventory.
- This review and the updated preceding current-Matchup review references/counts.

## Finalized minimum coverage matrix

Coverage below means authored assertions, not executed results.

| Requirement | Status | Test names |
| --- | --- | --- |
| Exact period/team matching, live scores, zeroes, games played, categories | COVERED | `preserves live zero scores games played and scoring category totals`; `does not attach scores from another scoring period`; `does not attach another teams scores to a scheduled matchup`; `preserves category based matchup records without calculating a replacement score` |
| Score failures retain pairings; identified client | COVERED | `keeps the scheduled matchup when the score request fails`; `identifies Fantrax matchup requests with the application User Agent` |
| Default first selection automatically shows earned player stats | COVERED | `renders live zero scores and selects the first matchup with player performance automatically`; `requests the selected matchup identity and current period in player performance calls`; `forwards the player performance URL through the Inertia page wrapper` |
| Independent score/player loading and sign-in state | COVERED | `keeps score cards visible while player performance is loading`; `keeps matchup scores visible when private player details need a signed in session` |
| Player rows and league columns, skaters/goalies, no invented zero | COVERED | `returns period earned skater and goalie performance for both selected teams`; `keeps a numeric zero distinct from missing player statistics`; `returns league provided category labels and keys`; `separates skaters and goalies using provider supplied metric columns` |
| Period view rather than day/season | COVERED | `requests period totals rather than daily or season totals`; `rejects a returned daily period even when the team IDs match`; `rejects a returned different scoring period` |
| Credited ACTIVE rows independent of current roster status | COVERED | `excludes bench and synthetic team total rows from earned player results`; `retains points earned while active even if the player is now listed on the bench`; `does not present a complete player result when credited participant identities are missing` |
| Category leagues do not present FPts as their scoring model | COVERED | `does not relabel category leagues as fantasy points leagues`; `hides fantasy points columns in category based leagues` |
| Private profile fallback, no arbitrary RPC, no secret/path disclosure | COVERED | `does not call browser support when public period stats are available`; `shows sign in required without an available private profile`; `reuses the configured browser profile for the same authorized period`; `does not expose browser errors or profile paths to the viewer`; `does not let browser support execute an arbitrary RPC method`; `does not let browser support use another league identity` |
| No stat persistence, raw payload or other-team disclosure | COVERED | `does not persist or queue player performance results`; `does not expose raw RPC responses or other teams`; `returns private no store player results` |
| Selection, cancellation, stale results and retry | COVERED | `changes player tables when another matchup is selected`; `does not refetch the already selected matchup while its performance is available`; `retries player failures without refetching or removing the score cards`; `rejects returned player details for another period or matchup`; `aborts selected player requests when leaving the league workspace`; `aborts and ignores the previous matchups player response after changing selection` |
| TBD matchup avoids invalid player request | COVERED | `does not request player performance for a TBD opponent` |

## Requirements checklist

1. Show current provider scores with missing values distinct from explicit zero — SATISFIED.
2. Choose the first matchup automatically and load its player performance — SATISFIED.
3. Clicking another matchup changes both selected-team performance tables — SATISFIED.
4. Use earned scoring-period stats and provider categories, not inferred NHL totals — SATISFIED.
5. Keep scores available independently of player errors or authentication — SATISFIED.
6. Reuse the existing configured profile without initializing it or collecting credentials — SATISFIED.
7. Maintain membership, division and exact current-pair authorization on the new read — SATISFIED.
8. No new DB tables, imports, stat persistence, cache population, notifications, automatic polling or queue changes — SATISFIED. No migration required.
9. Update canonical/provider/UI docs and response-state enums — SATISFIED.
10. Author deterministic tests and leave their execution to the human — SATISFIED.

## Endpoint × verb authorization/scope

Existing GET `/leagues/{league}/matchup-payload` retains the full matrix in
`leagues-current-matchup-review.md`. Added GET
`/leagues/{league}/matchup-players-payload` uses the same active provider membership.

| Scope | Expected | Test |
| --- | --- | --- |
| Guest | 401; no provider/browser | `requires authentication for player performance` |
| Disconnected | 409; no provider | `requires a ready provider connection for player performance` |
| Missing membership | 404 | `hides player performance from an unassigned viewer` |
| Inactive membership | 404 | `rejects inactive player performance memberships` |
| Other connected user | 404 | `denies another connected users player performance request` |
| Unsupported authorized provider | 422; no provider/browser | `does not offer player reads for an authorized unsupported provider` |
| Invalid period/team selector | 422 | `validates the selected scoring period`; `rejects arbitrary team selectors before contacting the provider` |
| Foreign/unowned pairing | 404 before RPC/browser | `does not request arbitrary teams outside the current matchup` |
| Wrong scoring period | 404 before RPC | `does not request another scoring period with current team IDs` |
| Opponent outside viewer division | 404 before RPC | `applies the existing division scope before the player request` |
| Authorized current pairing | 200, selected sides only | `returns period earned skater and goalie performance for both selected teams` |

Organization roles provide no separate bypass. The fixed browser method is not
an HTTP endpoint; it accepts no arbitrary RPC body or write method. It executes
only after the selected pair has been authorized, with an existing profile.

## Frontend component checklist

- COVERED: current score DOM, automatic first selection and pressed-state changes.
- COVERED: separately loading player region while cards remain visible.
- COVERED: provider columns and values, Skaters/Goalies, category-league FPts suppression.
- COVERED: explicit sign-in/unavailable/retry and TBD states.
- COVERED: duplicate-selection coalescing, request abortion and stale-response fencing.
- COVERED: Inertia endpoint forwarding and league/period/selected-team response checks.
- Existing fake timers, fixed clock and mocked network/router remain; no new global state.

## Per-file test count report

- `tests/Feature/LeagueMatchupTest.php`: 37 direct `it(...)` declarations.
- `tests/Feature/LeagueMatchupPerformanceTest.php`: 32 direct `it(...)` declarations.
- `resources/js/pages/Leagues/LeagueWorkspace.test.js`: 107 direct `it(...)` declarations.

## Actual checks and execution limits

Performed: manual source/diff review and `git diff --check`.
Tests, lint, builds, CI, browser scripts, imports, migrations, syncs and production
worker/data operations were not run. Private authenticated browser retrieval was
not executed or certified during implementation. Prior approved read-only
provider inspection verified external scores for SDL/CLH and public SDL Period
view data matching its score; CLH player reads required sign-in.

Private player access depends on an already configured, usable Fantrax browser
profile whose account has access to that league. The feature does not provision
or sign in that profile. Browser startup/contention failures are unavailable;
missing/expired authentication is sign_in_required.

Human verification commands:

```sh
php artisan test tests/Feature/LeagueMatchupTest.php tests/Feature/LeagueMatchupPerformanceTest.php
npx vitest run resources/js/pages/Leagues/LeagueWorkspace.test.js
```
