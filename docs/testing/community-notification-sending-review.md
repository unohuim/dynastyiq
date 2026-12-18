# Community manual send review

Scope: icon-only Gear/Edit, Copy/Duplicate, Trash/Delete and Play/Send now actions
on desktop and mobile notification rows, with hover/focus helpers. Play stays visible; Gear, Copy and Trash are in the row-local More actions disclosure. Play is the
only entrypoint that admits a report attempt. Saved schedules remain inactive.

## Migration required

Apply `2026_12_18_000003_create_community_notification_deliveries_table.php`:

```sh
php artisan migrate
```

Codex did not run migrations, tests, builds, operational scripts or send messages.

## Requirements and coverage

| Requirement | Authored coverage |
| --- | --- |
| Icon-only actions and hover helpers | Vue icon-only/tooltip case and Gear/Copy SVG case; existing edit/duplicate/delete cases |
| Manager-only explicit send and status | Pest guest/member/outsider cases for both endpoints |
| Durable admission and refresh recovery | Manager admission, encrypted snapshot and latest-attempt inventory cases; Vue recovery case |
| Duplicate prevention | Request-ID deduplication, one active attempt per notification, completed-attempt claim guard; Vue pending-click guard |
| Exact saved filters and source facts | Configuration snapshot case; real boxscore ranking, position, team GP, last-five appearance, average and per-60 cases |
| Expected-goal evidence | GSAx coverage/count comparison cases; source reuses existing scoring methods, never predictions |
| Homepage performer selection | Existing selector called for the explicit last-night population; homepage/dashboard suites remain applicable |
| Remote confirmation | End-to-end real stored report → transport acceptance → saved sent → status HTTP read case |
| Endpoint validation | Shared public-HTTPS resolver rejection test, generic-webhook acceptance/rejection and bot-guild ownership cases |
| Safe failure | Worker failure removes exception text, deleted-config cancellation, expired-lease and missing-facts cases |
| No background schedule admission | Inventory read does not enqueue delivery; Vue idle case does not poll |
| Quiet active tracking | Vue only polls pending attempts, waits for confirmed Sent, retains inventory on failure and recovers after refresh |

## Endpoint / verb / authorization matrix

All routes remain authenticated session routes under the selected organization.

| Endpoint | Guest | Member without management | Authorized manager | Foreign scope |
| --- | --- | --- | --- | --- |
| notifications/{notification}/send · POST | denies guest manual sends | denies manual sends by ordinary community members | admits a manager request without contacting its receiving URL on the web request | denies sends from outside the community; rejects a foreign notification ID even through a managed community route |
| notifications/deliveries/{delivery} · GET | denies guest delivery status reads | denies status reads by ordinary members | encrypts the destination snapshot and hides it from delivery responses; latest attempt after inventory refresh | denies delivery status reads outside the community; rejects a foreign delivery ID even through a managed community route |

Existing CRUD, channel and inline-webhook authorization/scoping coverage remains
in `CommunityNotificationsTest.php`; no permission is weakened by Play.

## Frontend checklist

- [x] Gear, Copy, Trash and Play icons, with accessible labels and hover/focus helpers.
- [x] Shared action component for desktop and mobile; distinct helper IDs.
- [x] Fixed-size spinner and pending-action guard; no added status rows or banners.
- [x] Only active deliveries poll; timers and in-flight requests stop on unmount.
- [x] Positive Sent feedback requires confirmed worker status, not HTTP queue acceptance.
- [x] Specific safe failures use the shared toast and retain existing inventory.
- [x] Configuration editing, duplication and delete confirmation remain functional.
- [ ] Human mobile/desktop, keyboard and end-to-end delivery review.

## Per-file test count

| Changed/new suite | Authored `it` cases |
| --- | ---: |
| tests/Feature/CommunityNotificationSendingTest.php | 42 |
| resources/js/pages/Communities/CommunityNotifications.test.js | 48 |

Tests use fixed clocks, seeded fixtures, fake buses and blocked/mocked HTTP/DNS.
They have not been executed. Only source review, case counting and
`git diff --check` were performed.

Human validation commands:

```sh
php artisan test tests/Feature/CommunityNotificationSendingTest.php tests/Feature/CommunityNotificationsTest.php tests/Feature/NhlDashboardTest.php tests/Feature/PredictionWebhookDeliveryTest.php
npx vitest run resources/js/pages/Communities/CommunityNotifications.test.js resources/js/pages/Communities/CommunityWorkspace.test.js
npm run build
```

Manual sends use existing projections workers. They never import, run a
prediction, change game outcomes or activate saved schedule frequencies. Remote
acceptance and database acknowledgement cannot be one atomic operation; uncertain
outcomes are not automatically replayed, and their error asks the manager to
inspect the destination before another explicit send.

Reports use the current stored regular season. Counts use official boxscores;
SAT, shutouts and goalie decisions require their stored summaries. Penalties
mean recorded penalties committed, not PIM. Player/team possession uses EV;
line metrics use persisted forward-unit facts. Per-60 denominators are actual
exposure, and team exposure follows the public statistics game-duration rule.
Current Injuries is explicitly a current snapshot; Returns from Injury requires
an observed provider unavailable→available transition within the selected window.
Leader output is capped at ten rows; incomplete derived values are withheld and
their excluded population is noted. Missing source facts on a completed slate
produce a preparation failure rather than a false empty leaderboard.
