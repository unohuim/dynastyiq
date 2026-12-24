# Community recruiting review

## Files changed / created

- `app/Http/Controllers/Api/CommunityRecruitingBotController.php`
- `app/Http/Controllers/Auth/SocialiteCallbackController.php`
- `app/Http/Controllers/CommunitiesController.php`
- `app/Http/Controllers/CommunityLeagues.php`
- `app/Http/Controllers/CommunityRecruitingController.php`
- `app/Http/Controllers/PlatformTeamRosterShareLinkController.php`
- `app/Jobs/RunCommunityRecruitingAction.php`
- `app/Models/CommunityRecruitingAction.php`
- `app/Models/CommunityWaitlistEntry.php`
- `app/Models/CommunityWaitlistLink.php`
- `app/Services/CommunityRecruiting.php`
- `app/Services/CommunityRecruitingDiscord.php`
- `app/Services/LeagueGmInterestService.php`
- `database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php`
- `diq-bot/bot.js`
- `diq-bot/features/recruiting.js`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/DB_SCHEMA.md`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/architecture/application/DiscordBotRuntime.yaml`
- `docs/architecture/auth/SocialAccountIdentity.yaml`
- `docs/architecture/community/CommunityHubLayout.yaml`
- `docs/architecture/community/CommunityRecruiting.yaml`
- `docs/architecture/community/LeagueGmInterests.yaml`
- `docs/architecture/community/PlatformTeamRosterShareLinks.yaml`
- `docs/architecture/integrations/DiscordBotBridge.yaml`
- `docs/architecture/integrations/DiscordServerConnection.yaml`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- `resources/js/components/community-state.js`
- `resources/js/components/recruiting-bot.test.js`
- `resources/js/pages/Communities/CommunityGmProspects.test.js`
- `resources/js/pages/Communities/CommunityGmProspects.vue`
- `resources/js/pages/Communities/CommunityLeaguePanel.vue`
- `resources/js/pages/Communities/CommunityVacancies.vue`
- `resources/js/pages/Communities/CommunityWorkspace.test.js`
- `resources/js/pages/Communities/CommunityWorkspace.vue`
- `resources/js/pages/Communities/JoinWaitlist.vue`
- `resources/js/pages/Leagues/SharedRoster.test.js`
- `routes/api.php`
- `routes/web.php`
- `tests/Feature/CommunityRecruitingTest.php`
- `tests/Feature/LeaguesAccessTest.php`
- `docs/testing/community-recruiting-review.md`

## Finalized minimum coverage matrix

COVERED below means regression assertions authored and exercised by the local
checks recorded below. Both PHP suites and the targeted frontend suites pass.
This is not production acceptance.

| Category | Authored coverage | Status |
| --- | --- | --- |
| A Request validation | Permissions, foreign IDs, invalid sort, typed removal, missing bot secret, nonmember command | COVERED |
| B Normalization/defaults | Default Taken, independent pool membership, actual-role command toggle | COVERED |
| C Persistence | Pool identity, private tracking, manual vacancy, request UUID, preserved team requests | COVERED |
| D API contract | Safe candidate/action payloads, bot identity polling, invitation response | COVERED |
| E HTTP read after write | Tracking save → DB → inventory; vacancy save → DB → read; Claim → pool → manager read | COVERED |
| F Async effects | Explicit queued actions, role-only changes, superseded intent, DM confirmation/failure, page continuation | COVERED |
| G Frontend | Members subtab, vacancy controls, invitation, sorting, dialog confirmation, CSRF, failure and cleanup | COVERED |

## Numbered requirements checklist

1. SATISFIED in code: community Members / Tiers / Waitlist replaces league-level Prospective GMs UI; legacy routes remain.
2. SATISFIED in code: general public invitation and Discord OAuth, no required team selection or server join; current GMs may join.
3. SATISFIED in code: private sorted/paginated candidate status, notes, team interests and action status.
4. SATISFIED in code: existing Claim/Requested behavior joins the shared pool; leaving preserves specific team requests.
5. SATISFIED in code: explicit Taken/Vacant controls and larger Share icon; community-wide availability.
6. SATISFIED in code: `/waitlist` actual-role toggle, stable command deduplication and private reply.
7. SATISFIED in code: `/vacancy` sends the full available-team list in bounded DM pages; only existing public links are used.
8. SATISFIED in code: explicit selected-server manual DMs; typed-confirmation kicks remain separate from pool removal.
9. SATISFIED in code: no team transfer, GM role or app authorization grant; foreign-community records rejected.
10. SATISFIED in code: persisted action progress, bounded worker steps, safe unknown outcomes and no automatic ambiguous DM resend.
11. SATISFIED in code: migration preserves source team requests and backfills only unambiguous source communities.
12. SATISFIED in docs: canonical architecture, UI, enums, schema and internal bot API usage updated. Local checks pass; production migration and command registration were verified as recorded below.

## Endpoint × verb authorization / scope matrix

All test names below belong to `tests/Feature/CommunityRecruitingTest.php`
unless stated otherwise. All PHP matrix assertions passed in the local run.

The parameterized test **requires manager authentication and scope on every recruiting control endpoint**
(`M`) supplies a distinct row for each manager endpoint below and asserts guest
401, ordinary member 403, foreign manager 403, own manager success. Bound-resource
cross-community 404 is asserted by **does not expose another communitys entry action or server through bound IDs** (`B`).

| Endpoint / verb | Guest | Member without management | Authorized | Foreign scope |
| --- | --- | --- | --- | --- |
| community.waitlist.index GET | M:index | M:index | M:index; lists a community pool without making remote calls on read | M:index |
| community.waitlist.update PUT | M:update | M:update | M:update; saves manager tracking and reads it back without changing membership | M:update; B |
| community.waitlist.action POST | M:action | M:action | M:action; confirms a manual DM only after a remote message ID is returned | M:action; B; never admits a DM or server removal against another community server |
| community.waitlist.status GET | M:status | M:status | M:status | M:status; B |
| community.waitlist.link POST | M:link | M:link | M:link; publishes a shareable general waitlist invitation only on explicit manager request | M:link |
| community.waitlist.role POST | M:role | M:role | M:role; creates a dedicated zero-permission Waitlist role only after an explicit manager action | M:role; B |
| community.vacancies.update PUT | M:vacancy | M:vacancy | M:vacancy; stores manual vacancy choices and exposes them without reading Fantrax | M:vacancy; rejects vacancy writes for a team outside the selected league |
| community.vacancies.index GET | denies nonmanagers vacancy writes while allowing community members to read availability | Same test permits community member reads | stores manual vacancy choices and exposes them without reading Fantrax | denies nonmanagers vacancy writes while allowing community members to read availability |
| waitlist.show GET | publishes a shareable general waitlist invitation only on explicit manager request | Public invitation; no privileged data | Same test; disabled invitation test | keeps disabled public invitations inaccessible for both reads and writes |
| waitlist.join POST | ignores expired general-waitlist OAuth intent without inventing a team request; completes a valid general-waitlist OAuth intent once without adding access membership | No manager permission needed | joins the general community pool without selecting a team or joining a server | keeps disabled public invitations inaccessible for both reads and writes |
| discord.recruiting.command POST | rejects bot API requests without the existing internal secret | Not browser session auth | allows a Discord member with no DIQ account to join the same pool | rejects commands from unconnected guilds; rejects commands for users not in the connected server |
| discord.recruiting.status GET | scopes bot polling to the command user and guild | Not browser session auth | scopes bot polling to the command user and guild | Same test rejects wrong person and another connected guild |

Existing public Claim routes retain their guest/OAuth, viewer-only and league-bound
coverage in `tests/Feature/LeaguesAccessTest.php`. The new integration test
**adds a positive roster Claim to the community pool and preserves it after team withdrawal**
asserts the new write → DB → manager read contract.

## Frontend component contract checklist

- Authored: CommunityWorkspace exposes authorized Members/Waitlist navigation, community-wide Vacant Teams, larger Share and persisted vacancy toggle.
- Authored: CommunityGmProspects (legacy filename, now Waitlist) sorting/filtering, notes, explicit save/toast, selected-server dialogs, required REMOVE, no send on dialog open, unavailable messaging without server, aborts and stale reads.
- Authored: JoinWaitlist viewer state, explicit payload/CSRF, failed mutation preservation and changed invitation reset, inside SharedRoster.test.js.
- Authored: CommunityVacancies integration loads the explicit vacancy endpoint and existing roster link inside CommunityWorkspace.test.js.
- Authored: bot handler uses injected HTTP/sleep, private acknowledgement, stable actor/guild/request UUID, bounded polling and truthful delivery labels.
- No external providers, background processes or real waits are required by the new suites. Frontend clocks and interaction UUIDs used in action assertions are controlled.
- Executed: frontend regression suites and Vite production compilation. PHP integration checks also passed. Browser visual review and real Discord permissions/delivery remain unverified.

## Per-file test count report

Counts are `it(...)` declarations, not runtime parameter-expanded test totals.

- `tests/Feature/CommunityRecruitingTest.php`: 41
- `tests/Feature/LeaguesAccessTest.php`: 168
- `resources/js/pages/Communities/CommunityGmProspects.test.js`: 25
- `resources/js/pages/Communities/CommunityWorkspace.test.js`: 43
- `resources/js/pages/Leagues/SharedRoster.test.js`: 80
- `resources/js/components/recruiting-bot.test.js`: 20

## Checks actually performed and deployment requirements

The implementation pass performed static PHP/JavaScript syntax checks,
architecture YAML parsing and Git whitespace checks. The later PR20 local
verification pass was explicitly authorized to run relevant tests/build and fix
in-scope failures, without production operations, application database migrations,
bot restart or push. The human separately approved automatic schema migrations
inside a disposable SQLite in-memory test database.

| Local check | Actual result |
| --- | --- |
| recruiting-bot.test.js | 20 passed |
| CommunityGmProspects.test.js | 25 passed |
| CommunityWorkspace.test.js | Initially 2 failures; 43 passed after test-harness corrections |
| SharedRoster.test.js | Initially 20 failures; 80 passed after test-harness correction |
| npm run build | Passed; Vue templates compiled |
| PHP syntax on recruiting controllers/services/job and both feature suites | Passed |
| CommunityRecruitingTest.php | 48 passed (parameter-expanded); 175 assertions |
| LeaguesAccessTest.php | 177 passed (parameter-expanded); 1,374 assertions |

The 22 frontend failures were test-only issues: fake timers overwrote the
controlled animation-frame implementation, a mocked Boolean prop lost Vue's
Boolean casting, and a title assertion ran before the mounted-state DOM update.
Fixes retain all assertions and change no application behavior. All 168 targeted
JavaScript tests passed across the final file-level runs. The build reported an
outdated Browserslist dataset; no dependency update was made. An intentional
legacy-refresh-prop test emits a Vue warning but passes.

The first PHP run exposed fixture failures. Corrections explicitly log out the
web guard and clear cached guards, supply a required share label/import, refresh
a model after publication so disabling it performs a real write, and normalize
raw SQLite boolean assertions. Existing broader league fixtures now fake queued
work and provider reads and prevent stray HTTP requests; queue assertions reset
after fixture creation so they measure the request rather than player-observer
setup. No production behavior or assertions were removed.

The final combined PHP run passed **225 tests / 1,549 assertions** in 4.18s.
It used `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, an empty
`DB_URL` and a separate unused config-cache path. Only disposable test schema
setup was authorized and run during local verification. Local build output was
generated; unrelated local edits remain outside the change. The human then
separately approved committing/pushing PR20 fixes, checking deployment, applying
only the recruiting migration if needed, restarting only the DIQ bot if needed
and verifying health/command registration. Production results follow.

## Approved production verification

Observed on 2026-12-24 UTC (2026-12-23 Eastern):

- Production checkout contained implementation commit `2f468a7f`.
- `migrate:status --path=database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php`
  reported **Ran, batch 84**. The migration was already applied; it was not rerun.
- Existing PM2 process `diq-bot` was online but Discord's global command inventory
  lacked `waitlist` and `vacancy`.
- The approved targeted operation `pm2 restart diq-bot` succeeded. PM2 reported
  online after restart; no other service was restarted or reconfigured.
- Discord's API confirmed both new global commands at
  `2026-12-24T03:41:13.944Z`, preserving `diq` and `DIQ: User Teams`.
- Credentials were consumed server-side and not printed or added to files.
- No live DMs, role changes, kicks or test notifications were sent. Registration
  and process health are verified; recipient-specific live permissions/delivery
  and manual visual review remain unverified.

The verification changes are test-only plus this review and PR20's map. Generated
build output, other future plans and unrelated working-tree edits are excluded
from the PR20 verification commit.

**Migration required:**
`database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php`.
Already confirmed applied in this production installation. For an installation
where it is still pending, the scoped command is:

```sh
php artisan migrate --path=database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php --force
```

The approved existing DIQ bot restart registered `/waitlist` and `/vacancy`. The existing default queue workers execute explicit recruiting
steps; no new queue or worker process configuration is introduced. Configure the
dedicated Waitlist role in the UI and ensure the bot is above it with Manage
Roles. Server removal separately requires Kick Members. Discord may reject DMs
because of recipient settings. Joining outside a connected server saves the
pool entry; it does not join the server or grant its role later automatically.

Validation commands (all executed locally; PHP uses forced disposable settings):

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= APP_CONFIG_CACHE=/tmp/diq-pr20-unused-config-cache.php CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan test tests/Feature/CommunityRecruitingTest.php tests/Feature/LeaguesAccessTest.php
npx vitest run resources/js/pages/Communities/CommunityGmProspects.test.js resources/js/pages/Communities/CommunityWorkspace.test.js resources/js/pages/Leagues/SharedRoster.test.js resources/js/components/recruiting-bot.test.js
npm run build
```

Awaiting human review.
