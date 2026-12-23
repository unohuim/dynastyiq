# League GM interest review

Approved scope: public Claim/Requested toggle using Discord authentication and a
commissioner-only Prospective GMs inventory in the selected community league.
No ownership changes, notifications or provider imports are part of this feature.

## Changed files

- `database/migrations/2026_12_23_000002_create_league_gm_interests_table.php`
- `app/Models/LeagueGmInterest.php`
- `app/Services/LeagueGmInterestService.php`
- `app/Http/Controllers/LeagueGmInterestController.php`
- `app/Http/Controllers/LeagueController.php`
- `app/Http/Controllers/CommunitiesController.php`
- `app/Http/Controllers/Auth/SocialiteCallbackController.php`
- `routes/web.php`
- `resources/js/pages/Leagues/SharedRoster.vue` and `SharedRoster.test.js`
- `resources/js/pages/Communities/CommunityGmProspects.vue` and `.test.js`
- `resources/js/pages/Communities/CommunityWorkspace.vue` and `.test.js`
- `resources/js/components/community-state.js`
- `docs/architecture/community/LeagueGmInterests.yaml`
- `docs/architecture/community/CommunityHubLayout.yaml`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
- `docs/architecture/auth/SocialAccountIdentity.yaml`
- `docs/ENUMS.md`, `docs/DB_SCHEMA.md`, `docs/UI_DESIGN.md`, `docs/ARCHITECTURE_INVENTORY.md`
- `tests/Feature/LeaguesAccessTest.php`
- This review

## Minimum coverage matrix

COVERED below means authored regression coverage, not executed or certified.

| Requirement | Coverage | Test names |
| --- | --- | --- |
| Explicit action -> persistence -> public Requested read | COVERED | records authenticated Discord interest and reads Requested on the public page |
| Withdrawal and renewal, no duplicate candidates | COVERED | withdraws interest without deleting commissioner notes or assigning a team; restores a withdrawn request without creating duplicate candidates |
| Idempotence, legacy/short aliases and separate share records | COVERED | treats duplicate desired-state submissions as idempotent; shares interest state across legacy and shortcode links for the same team; deduplicates separate share links for the same applicant league and team |
| Guest and non-Discord login flow | COVERED | stores a guest Claim intent and returns the existing Discord sign-in URL; continues guest Claim from the legacy share URL through Discord sign-in; requires Discord authentication even for an existing non-Discord account |
| Full OAuth callback -> request -> DB -> public read | COVERED | finishes the original Claim after Discord OAuth without requiring another click |
| Expired/revoked pending consent, unknown shares | COVERED | consumes pending OAuth intent once and rechecks share validity; ignores expired OAuth intent and consumes it without creating interest; blocks unknown share tokens before saving OAuth intent |
| Invalid action data and private-field injection | COVERED | rejects invalid requested state and ignores attempted private-field writes |
| Public privacy and no caching of applicant state | COVERED | keeps another applicants public request state private; marks applicant-specific public pages private and noncacheable |
| Manager write -> DB -> private HTTP read, public intent retained | COVERED | allows commissioner status and notes changes without altering applicant intent |
| Tracking validation and bounded inventory | COVERED | rejects unsupported commissioner statuses and oversized notes; paginates prospective GMs and rejects unknown filter statuses |
| Withdrawal inventory | COVERED | filters withdrawn requests separately without losing their tracking history |
| Frontend Claim location, state, CSRF, busy/failure/cancellation | COVERED | SharedRoster tests listed in frontend checklist below |
| Private inventory lifecycle and scoped navigation | COVERED | CommunityGmProspects suite; opens commissioner prospects within the selected league without leaving the workspace; does not expose prospect navigation when commissioner access is absent |

## Requirements checklist

1. SATISFIED in code: Claim is the far-right item in the existing team header above Stats/Cap, without a dedicated row; Requested survives reads and can be withdrawn.
2. SATISFIED in code: Discord identity required; no server membership or Fantrax connection required to request interest.
3. SATISFIED in code: original explicit Claim continues once through OAuth; provider scopes and existing account identity rules are unchanged.
4. SATISFIED in code: one interest per internal league/team/user; request intent and commissioner tracking remain distinct.
5. SATISFIED in code: league-scoped candidate list with Discord identity, requested team/date, notes, tracking status, withdrawn view and pagination.
6. SATISFIED in code: no ownership, roster, role, membership or notification writes from interest actions.
7. SATISFIED in code: applicant state remains private; manager notes and other candidates are not public.
8. SATISFIED in authored coverage: deterministic frozen time, fake HTTP/queues/OAuth and aborted frontend requests; no live providers or sleeps.

## Endpoint × verb × auth/scope matrix

Both interest aliases use the existing web/CSRF middleware and explicit desired
state. Public POST routes are rate-limited. Manager routes require auth and
server-side community/league authorization. CSRF is provided by Laravel's normal
web middleware; framework feature tests do not execute real browser CSRF checks.

| Endpoint / verb | Access case | Test name |
| --- | --- | --- |
| public.rosters.interest / POST | Discord applicant allowed | records authenticated Discord interest and reads Requested on the public page |
| shared.rosters.interest / POST | Same applicant and state across alias | shares interest state across legacy and shortcode links for the same team |
| Public interest / POST | Guest/non-Discord gets login intent, no interest row | stores a guest Claim intent and returns the existing Discord sign-in URL; continues guest Claim from the legacy share URL through Discord sign-in; requires Discord authentication even for an existing non-Discord account |
| Public interest / POST | Invalid or inactive shares denied | blocks claim writes on expired revoked and private shares; blocks unknown share tokens before saving OAuth intent |
| Public interest / POST | Actor cannot be chosen through payload | rejects invalid requested state and ignores attempted private-field writes |
| gm-interests.index / GET | Commissioner allowed | lists Discord candidates and private tracking for an authorized commissioner |
| gm-interests.update / PUT | Commissioner allowed | allows commissioner status and notes changes without altering applicant intent |
| Manager GET + PUT | Guest denied | denies guest access to commissioner inventory and updates |
| Manager GET + PUT | Applicant outside organization denied | denies nonmember applicants access to commissioner inventory and updates |
| Manager GET + PUT | Organization member lacking league permission denied | denies community members without commissioner rights |
| Manager GET + PUT | Other community commissioner denied | does not allow another community commissioner to view or update these candidates |
| Manager PUT + GET | Cross-league record denied and excluded | blocks updating an interest from a different league even for a valid commissioner |
| OAuth GET callback | Only prior explicit POST intent is consumed | finishes the original Claim after Discord OAuth without requiring another click |

## Frontend component checklist

SharedRoster covers Claim placement, saved Requested state, explicit request and
withdrawal payloads, CSRF, duplicate-submit prevention, failed withdrawal state,
unmount abortion and shared-team state reset. Existing tab overlay and accordion
coverage remains in the same suite. No external network is allowed.

CommunityGmProspects has twenty direct component cases: scoped GET, identity/team,
avatar, empty state, pending loading, retry, status/withdrawal filtering,
pagination, refresh failure with retained content, explicit row-specific save,
CSRF, reused toast, validation failure, duplicate save, unmount cleanup, obsolete
response cancellation, URL/league change and no auto-save for draft edits.

CommunityWorkspace covers authorization-based navigation visibility and opening
the real inventory within the selected league without navigating away.

## Per-file test counts

- `tests/Feature/LeaguesAccessTest.php`: 168 `it(...)` declarations.
- `resources/js/pages/Leagues/SharedRoster.test.js`: 75.
- `resources/js/pages/Communities/CommunityWorkspace.test.js`: 40.
- `resources/js/pages/Communities/CommunityGmProspects.test.js`: 20.

## Checks actually run

Static PHP syntax checks on the migration, model, service, controllers, routes and
modified PHP test file; JavaScript syntax checks on community state and changed
JS test files; extracted Vue-script syntax checks; `git diff --check`.

Tests, CI, Vue template builds, browser flows, migrations and production operations
were not run, per repository execution policy. Counts are source declaration
counts, not passing test results.

**Migration required:** `2026_12_23_000002_create_league_gm_interests_table.php`.
Before using this feature, the human must run:

```bash
php artisan migrate --force
```


## Claim placement correction

Approved layout-only correction: move the existing Claim button into the existing
team identity header as its final, nonshrinking, right-aligned child. Remove the
dedicated action row. Keep acknowledgement accessible without adding visible
height; errors remain within the identity block. No request, authentication,
withdrawal, commissioner, migration, loading or accordion behavior changes.

Authored coverage: `places Claim at the far right of the existing team header
without a dedicated row` asserts the real page's header parent, final-child
placement, right alignment and absence of wrapping. Existing interaction cases
remain unchanged. SharedRoster.test.js remains 75 it declarations. Static script
syntax and whitespace checks only; tests, build and browser checks not run.
