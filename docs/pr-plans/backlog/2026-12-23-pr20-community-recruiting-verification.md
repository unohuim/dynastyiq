---
pr_id: 20
pr_name: pr20
status: Backlog
created: 2026-12-23
last_updated: 2026-12-23
---

# Temporary PR map — Community waitlist and vacancies verification

## Position in the map

1. **This plan:** review and verify the already-pushed recruiting feature.
2. [PR21: DIQ bot control panel](2026-12-23-pr21-diq-bot-control-panel.md).
3. [PR22: Automation control centre](2026-12-23-pr22-automation-control-centre.md).

These are repository planning records, not assertions that GitHub PRs exist.
They do not replace the current active PR or authorize production operations.

## Current state

Implementation commit `2f468a7f` was pushed to `develop` and `main`.
At the initial handoff, only static checks had run. Local test/build results
are now recorded below. Production migration status, targeted bot restart and
Discord command registration have also been verified.
Do not rebuild or duplicate the existing feature merely because this plan is
listed in the backlog. Track the outstanding review and validation here.

### Authorized local verification follow-up

The human subsequently authorized relevant local tests, production build,
in-scope fixes and reruns, then specifically approved disposable test-database
schema setup. A later explicit approval covered PR20 commit/push, deployment
checks, the recruiting migration only if pending and the DIQ bot restart only
if needed. The build passed. All 168 targeted
JavaScript tests passed after test-only corrections; details are in the review
document below. All 225 PHP tests / 1,549 assertions passed after fixture-only
corrections. PHP ran with SQLite :memory: forced explicitly; no application or
production database migration was run during these checks. No application-code
changes were needed. Only PR20 test fixes and documentation are included in the
verification commit; generated assets and future plans remain separate.

Existing implementation and regression inventory:
[community-recruiting-review.md](../../testing/community-recruiting-review.md).
Canonical domain rules:
[CommunityRecruiting.yaml](../../architecture/community/CommunityRecruiting.yaml).

## Implemented scope to verify

- Community → Members → Members | Tiers | Waitlist, replacing the league-level
  Prospective GMs UI while retaining compatible legacy endpoints.
- Public community waitlist invitation and Discord OAuth, including people with
  no team selection and existing GMs seeking another team.
- Sortable/paginated candidates, tracking status, private notes, team interests
  and action status. Preserve Claim/Requested and independent membership intent.
- Manual Taken/Vacant team controls, larger Share icon and community Vacant Teams.
- `/waitlist` toggles the dedicated role and pool membership; `/vacancy` requests
  available teams by DM, using existing valid published roster links.
- Explicit manager DMs and selected-server removal with confirmation.
- Scoped authorization, idempotent actions, recorded outcomes and no automatic
  resend after an ambiguous delivery. No ownership, GM role or app-access grant.

## Outstanding checks

- Local PHP, JavaScript and build checks have passed as recorded above.
  Verification-only fixture fixes and documentation were approved for commit/push.
- Automated checks passed for candidate isolation, private notes, positive
  Claim → waitlist, withdrawal and sorting. Manual mobile/desktop visual review
  remains outstanding.
- Provider-faked checks passed for role actions, successful/blocked DMs, status
  labels and removal confirmations. Actual Discord command registration and
  global registration was confirmed through Discord after the targeted bot
  restart. Recipient-specific live permissions/delivery remain unverified.
- Production migration is confirmed applied (batch 84), and the approved PM2
  restart of `diq-bot` succeeded. Both slash commands were confirmed registered
  at 2026-12-24T03:41:13.944Z. No unrelated service or server configuration changed.
- Mark acceptance only after human review; a pushed commit is not acceptance.

## Deployment requirement already introduced

**Migration required:**
`database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php`.
Confirmed already applied in production (batch 84); it was not rerun. On an
installation where it remains pending, the scoped command is:

```sh
php artisan migrate --path=database/migrations/2026_12_23_000003_add_community_waitlists_and_team_vacancies.php --force
```

The separately approved restart of the existing `diq-bot` process registered
`/waitlist` and `/vacancy`. No live messages, role changes or kicks were performed.
Creating this map does not grant ongoing operational authority.

## Boundary

No new bot management dashboard, generic terminal-command runner, conversation
archive or AI agent is included here. Those belong to PR21/PR22. Amend existing
implementation only for reviewed failures within this feature's scope.
