# Fantrax developer-key request wiring

Coverage below means authored regression coverage, not executed or passing tests.

## Files changed

- `config/apiurls.php`
- `app/Traits/HasAPITrait.php`
- `app/Services/ConnectFantraxUser.php`
- `app/Services/FantraxLeagueService.php`
- `app/Services/SyncFantraxLeague.php`
- `app/Services/SyncFantraxDraftState.php`
- `tests/Feature/SyncFantraxLeagueTest.php`
- `tests/Feature/LeagueMatchupTest.php`
- `tests/Feature/LeagueMatchupPerformanceTest.php`
- `tests/Feature/FantraxDraftingWindowTest.php`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/integrations/fantrax-api.md`
- `docs/architecture/integrations/FantraxUserConnection.yaml`
- `docs/architecture/integrations/FantraxLeagueSync.yaml`
- `docs/architecture/integrations/FantraxDraftStateSync.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/fantrax-api-key-review.md`

## Pathway inventory

| Pathway | Existing entry and shared request path |
| --- | --- |
| Manual account connection | FantraxUserController → ConnectFantraxUser → HasAPITrait |
| Discord account connection | Api/DiscordWebhookController → same ConnectFantraxUser |
| Manual league discovery and refresh | LeagueController / FantraxController → existing connector/import services and SyncFantraxLeagueJob |
| Scheduled account and league refresh | RefreshConnectedLeaguesCommand → ConnectFantraxUser → SyncFantraxLeagueJob → SyncFantraxLeague |
| Manual league sync command | FantraxSyncCommand → SyncFantraxLeagueJob |
| Identity/event-triggered roster sync | Existing Fantrax listeners → SyncFantraxLeagueJob |
| Community league and draft reads | CommunityLeagues → HasAPITrait |
| Scheduled live draft polling | FantraxDraftsPollCommand → SyncFantraxDraftStateJob → SyncFantraxDraftState |
| Draft mirrors during roster refresh | SyncFantraxLeague → SyncFantraxDraftState.syncIfAvailable |
| Supplied draft payload jobs | SyncFantraxDraftStateJob → syncPayloads; validate error envelopes without refetching |
| Current Matchup and scores | FantraxLeagueService.matchupApi → same provider-scoped request helper |
| Current player import | ImportFantraxPlayersJob → Services/ImportFantraxPlayers.prepare/fetchEntries → HasAPITrait |
| Legacy player import | Classes/ImportFantraxPlayers → HasAPITrait |
| API logo inspection | FantraxInspectLogosCommand → HasAPITrait |

The configured `player_data` and `adp` endpoints inherit the same authentication
when invoked. This change does not introduce new endpoint consumers. The
optional player-stats endpoint remains dormant unless separately configured.
Website `/fxpa/req` player-performance reads and browser-based logo/transaction
workflows remain separate interfaces; they do not receive the developer key or
gain a website session from it.

## Minimum coverage matrix

| Contract | Coverage | Test name in SyncFantraxLeagueTest.php unless noted |
| --- | --- | --- |
| Every configured official endpoint carries key and User-Agent | COVERED | configures the Fantrax key as a query credential for all configured official endpoints |
| Missing/blank key fails before request | COVERED | fails before requesting Fantrax when the configured API key is missing; rejects a whitespace-only API key before building a Fantrax request |
| Configured key wins; existing parameters survive | COVERED | uses the configured application key instead of caller-supplied query credentials; preserves the user secret and explicit roster period alongside the developer key |
| Raw-body consumers cannot bypass validation | COVERED | retains validated raw-response reads without bypassing authentication; rejects provider error envelopes even when a caller requests the raw body |
| HTTP 200 error/pageError and malformed JSON | COVERED | rejects HTTP 200 provider errors instead of interpreting them as empty rosters; rejects a top-level page error before returning provider data; rejects malformed JSON instead of returning an empty player import |
| HTTP/IP denial, limit, transport and server failures | COVERED | reports denied API or server-IP access without exposing the provider body; reports the provider request limit explicitly; sanitizes transport failures so credentialed URLs do not reach error messages; reports unsuccessful HTTP responses without exposing their credential-bearing content |
| Null error fields and measured zero | COVERED | does not mistake null provider error fields or measured zeros for a failed request |
| Non-Fantrax provider isolation | COVERED | does not add Fantrax authentication or envelope rules to other API providers |
| POST → persisted connection/team → scoped HTTP read | COVERED | connects through the manual HTTP pathway then reads persisted leagues with the same user scope |
| Existing connection and settings retained after failure | COVERED | preserves the saved connection when Fantrax rejects a refresh with HTTP 200; preserves existing league settings and roster memberships when the roster request is rejected |
| Correct connection error category | COVERED | reports a missing application key without claiming the submitted user secret is invalid; distinguishes malformed league discovery from a valid empty league list |
| Queued league credentials and failure status | COVERED | sends configured credentials from a queued league refresh; reports failed rather than completed status for a rejected queued league sync |
| Scheduled account refresh | COVERED | uses authenticated discovery and queues league work from the scheduled refresh command |
| Draft poll credentials and persisted-payload safety | COVERED | authenticates both draft endpoints in the automatic draft polling pathway; rejects error envelopes supplied to payload-backed draft jobs before persistence |
| Saved future picks preserved | COVERED | preserves saved future picks when authenticated draft refresh is denied |
| Current player-import credentials | COVERED | uses the key for current player imports without storing the developer credential in player rows |
| Existing identity reconciliation | COVERED | fantrax league sync resolves roster memberships from matched fantrax identities when mirror row is stale |
| Existing Matchup auth/scope and request semantics | COVERED | LeagueMatchupTest.php and LeagueMatchupPerformanceTest.php retain their existing cases with explicit fake developer configuration |
| Existing community drafting/public roster contracts | COVERED | FantraxDraftingWindowTest.php and LeaguesAccessTest.php retain their existing cases with explicit fake developer configuration |

## Requirements checklist

1. SATISFIED in code: application key comes from configuration, independently of encrypted user Secret IDs; environment files were not read or edited.
2. SATISFIED in code: all existing official external API callers use the shared query-key and User-Agent path, including the previously separate Matchup request.
3. SATISFIED in code: provider/application errors fail before being interpreted as missing data; failed required syncs cannot report completion.
4. SATISFIED in code: required league-info and roster reads precede settings mutations; saved connection, roster and draft data survive rejected requests.
5. SATISFIED in code: supplied draft payloads cannot bypass error-envelope checks; valid payload jobs still do not refetch.
6. SATISFIED in code: no raw provider error body or credential-bearing transport cause is attached to application failure messages.
7. SATISFIED in code: other providers retain their existing request handling. Routes, permissions, queues, cadences and browser-session workflows are unchanged.
8. SATISFIED in authored tests: local fake keys, prevented stray requests, mocked HTTP/buses/events and frozen time cover the new behavior without provider access.
9. SATISFIED in docs: canonical integration contracts, usage instructions, caller inventory and deployment prerequisites are updated.
10. SATISFIED in execution scope: no migrations, imports, scheduler commands, tests, queue operations, deployments, worker restarts or production writes were executed.

## Endpoint × verb auth/scope matrix

| Endpoint | Verb | Scope | Mapped test |
| --- | --- | --- | --- |
| integrations.fantrax.save | POST | Guest denied before provider request | blocks an unauthenticated connection before contacting Fantrax |
| integrations.fantrax.save | POST | Authenticated user may connect own account | connects through the manual HTTP pathway then reads persisted leagues with the same user scope |
| integrations.fantrax.save | POST | Another user's saved secret remains isolated | does not overwrite another users saved secret when connecting an account |
| leagues.index | GET | Connected user reads persisted owned league | connects through the manual HTTP pathway then reads persisted leagues with the same user scope |
| leagues.matchup.payload | GET | Guest denied; unassigned league hidden | LeagueMatchupTest: blocks guests before contacting Fantrax; hides leagues not assigned to the viewer |
| leagues.matchup-players.payload | GET | Guest denied; unassigned league hidden | LeagueMatchupPerformanceTest: requires authentication for player performance; hides player performance from an unassigned viewer |

No route, public payload field or authorization policy was added or changed.
The provider credential is application-wide, not user-selectable.

## Frontend component checklist

Not applicable: no Vue, Blade, JavaScript, CSS, frontend state or UI component changed.
Existing user interfaces receive their existing success/error contracts.

## Per-file test counts

- `tests/Feature/SyncFantraxLeagueTest.php`: 31 `it(...)` declarations.
- `tests/Feature/FantraxDraftingWindowTest.php`: 81 `it(...)` declarations.
- `tests/Feature/LeagueMatchupTest.php`: 37 `it(...)` declarations.
- `tests/Feature/LeagueMatchupPerformanceTest.php`: 105 `it(...)` declarations.
- `tests/Feature/LeaguesAccessTest.php`: 122 `it(...)` declarations.

All modified suites exceed the twenty-case threshold. New PHP cases use Pest,
strict types and isolated Laravel fixtures. Mocking uses only dummy credentials.

## Checks actually run

- `php -l` on all six changed runtime/config PHP files and five changed test files: passed.
- `git diff --check`: passed.
- Static call-site inspection: official API callers converge on HasAPITrait; the separate Matchup path was updated. The full-URL helper is used by NHL shifts, and the OAuth-token helper by Patreon, not by Fantrax.
- Test suites, CI, builds and live authenticated Fantrax checks: not run.
- Environment files, production configuration, data, queues and workers: untouched.

Human-run regression commands:

```sh
php artisan test tests/Feature/SyncFantraxLeagueTest.php tests/Feature/LeagueMatchupTest.php tests/Feature/LeagueMatchupPerformanceTest.php tests/Feature/FantraxDraftingWindowTest.php tests/Feature/LeaguesAccessTest.php
php artisan test tests/Feature/FantraxUserControllerTest.php tests/Feature/FantraxQueueSafetyTest.php
```

No migration is required. Deployment must load the configured FANTRAX_API_KEY
into cached configuration and new long-running workers. Each calling host still
needs an approved outbound IP. This review does not verify production readiness
or successful authenticated access.


Public shared-page reads use saved data only. They do not call Fantrax or
schedule refreshes; the provider-key changes continue to serve the existing
manual account/league tools and automated queue updates. See
`shared-roster-stats-and-picks-review.md` for bounded saved-data read coverage.
