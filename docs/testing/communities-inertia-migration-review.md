# Communities Inertia migration review

Scope: `/communities` uses the standard app layout, Vue, Inertia and Tailwind.
Home remains default; Notifications was initially a blank fifth tab and now
delegates to the configuration inventory covered in `community-notification-configurations-review.md`. Existing routes and
backend authorization remain unchanged for the original migration. The later
notification feature requires the migration documented in its separate review.
No production data operation was executed.

## Requirements and coverage

| Requirement | Coverage |
| --- | --- |
| Standard app shell; no legacy interactive HTML in migrated panels | Inertia response component assertion; source review of Vue panels |
| Community isolation and active selection | Membership, disabled community, unauthorized selection and session-selection Pest cases |
| Member counts, pagination and tiers | Pest full-count/scoped props cases; Vue pagination and tier cases |
| Existing scoped write/read behavior | Tier POST → database assertion → Inertia GET; Vue scoped settings PUT |
| Privileged controls | Pest edit-gate cases; Vue non-editor case |
| League draft, teams, transactions, players, testing, options and roster sharing | Existing shared factory behavior retained; existing community-members-store suite remains applicable; new teams/draft Vue cases |
| Structured draft response; legacy compatibility | Pest structured/legacy and foreign organization/league cases |
| Connections and removal | Vue provider links, bot check, unlink confirmation; existing backend endpoints unchanged |
| Notifications mounting and default tab | Vue default, query and lazy inventory delegation cases |
| Unmount and scoped state | Vue abort, timer, listener and separate-factory cases |

## Endpoint, verb, authorization and scope matrix

| Endpoint | Verb | Guest | Without access | Authorized/scoped |
| --- | --- | --- | --- | --- |
| communities.index | GET | redirects guests away from the workspace | denies users without community navigation access | renders the standard Inertia communities page for a member; lists only communities belonging to the signed in user |
| community.leagues.draft-summary | GET | existing auth middleware retained | denies structured drafts for an unrelated organization; denies structured drafts for a league not attached to the community | serves structured draft rows without a Blade live panel; retains the legacy draft HTML for unmigrated consumers |
| communities.members.index | GET | existing auth middleware retained | rejects another organization on the existing member read endpoint | paginated member read contracts retained; initial workspace scoped member cases |
| communities.tiers.store | POST | existing auth middleware retained | existing controller authorization unchanged | round trips a saved tier through the Inertia workspace |
| Existing members/tiers/settings/league/provider actions | Existing methods | Existing middleware retained | No authorization changes | Vue invokes existing routes; migration does not add backend write endpoints |

## Frontend checklist

- [x] Default and URL-selected tabs, lazy Notifications inventory, community selection.
- [x] Left community/league selector, original Home panel groups, light default and consistent theme switching.
- [x] Page-local state with injected requests and shared shell toasts.
- [x] Member pagination, tier display, member editing and settings save.
- [x] League navigation, structured draft rows, disconnection confirmation.
- [x] Provider links and server bot-status request.
- [x] Dialog Escape handling, request abort, timers/listeners removed on unmount.
- [x] Reduced-motion treatment and native dialog focus handling.
- [ ] Human browser review at mobile and desktop widths.

## Test inventory and execution

| File | Authored cases |
| --- | ---: |
| tests/Feature/CommunityMembersUiTest.php | 24 Pest `it` cases |
| resources/js/pages/Communities/CommunityWorkspace.test.js | 31 Vitest `it` cases |

Cases use a fixed clock, seeded fixtures and mocked/blocked external requests.
The existing community-members-store suite remains unchanged and continues to
exercise the shared factories through the legacy compatibility exports.

Tests, CI, lint and builds were **not run**, per AGENTS.md execution policy.
Only source review and `git diff --check` were performed. These tests have not
been verified by execution.

Human validation commands:

```sh
php artisan test tests/Feature/CommunityMembersUiTest.php tests/Feature/CommunityTierValidationTest.php tests/Feature/FantraxDraftingWindowTest.php
npx vitest run resources/js/pages/Communities/CommunityWorkspace.test.js resources/js/components/__tests__/community-members-store.test.js
npm run build
```
