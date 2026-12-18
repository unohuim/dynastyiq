# Community notification configuration review

This feature creates, reads, edits, duplicates and deletes community report
configurations. It saves bot/webhook destinations and local daily/weekly schedule
intent. Configuration CRUD does not produce reports, schedule delivery jobs,
create remote Discord webhooks or contact receiving URLs. Explicit Play/Send now
is covered separately in `community-notification-sending-review.md`; saved
daily/weekly schedules remain inactive. Existing partner webhooks remain unchanged.

## Migration required

Apply `2026_12_18_000001_create_community_notification_configuration_tables.php`
and `2026_12_18_000002_make_community_webhook_channels_nullable.php`
before using Notifications:

```sh
php artisan migrate
```

No migration or production operation was executed by Codex.

## Requirements and coverage matrix

| Requirement | Tests / inspection |
| --- | --- |
| Community-owned inventory with desktop rows/mobile cards | PHP inventory scoping; Vue configured report/destination and local filters |
| Manager-only mutations and channel reads | Guest/member/foreign-community matrix below |
| Report catalog and compatible filter choices | PHP report/entity/position/rookie/aggregation validation; Vue compatible choices |
| Windows and local recurrence | PHP rolling-day bounds, weekday/time/timezone tests; Vue window controls and weekly summary |
| Create/update/read persistence | `round trips a manager configuration through persistence and inventory`; manager update case |
| Duplicate without overwriting | Vue duplication uses POST with copied filters |
| Bot-only server/channel selection | PHP current text-channel evidence, foreign-server rejection and required bot destination; Vue lazy loading and hiding fields in webhook mode |
| Inline webhook creation | PHP encrypted URL and hostname-only response; Vue saves then selects new destination |
| URL privacy and ownership | No raw URL in inventory or report payload; owned webhook selection, clearing legacy Discord fields and URL-only creation cases |
| Configuration only | Bus fake asserts no dispatch; Http assertions allow only channel GET; Vue no polling |
| Layout/theme preservation and cleanup | Existing workspace suite; new theme and request-abort cases |

## Endpoint / verb / authorization and scope matrix

All route names below have prefix `communities.notifications.`.

| Endpoint | Guest | Authenticated without permission | Authorized | Foreign scope |
| --- | --- | --- | --- | --- |
| index · GET | blocks guest inventory reads | unrelated communities denied; own members read-only | round trips a manager configuration through persistence and inventory | keeps unrelated configurations out of inventory |
| store · POST | blocks guest configuration creation | blocks member configuration creation | round trips a manager configuration through persistence and inventory | rejects a cross-community server in a configuration |
| update · PUT | blocks guest configuration updates | blocks member configuration updates | updates manager configurations without changing their community | does not update another communitys configuration |
| destroy · DELETE | blocks guest configuration deletion | blocks member configuration deletion | deletes only the selected owned configuration | does not delete another communitys configuration |
| webhooks.store · POST | blocks guest inline webhook creation | blocks member inline webhook creation | creates inline webhooks with name and URL alone | ignores Discord metadata when creating a URL only webhook; route membership remains enforced |
| channels · GET | blocks guest channel lookups | blocks member channel lookups | returns only existing text channels for an authorized server | rejects channel discovery for a different communitys server |

## Frontend checklist

- [x] Inventory fetch occurs only in the mounted Home overview or Notifications tab; no idle polling.
- [x] Search and method filtering do not request data or change page position.
- [x] Create/Edit right slide-over, mobile sizing, accessible dialog primitives,
  retained fields/errors, focus management and reduced-motion transitions.
- [x] Compatible report/entity/position/rookie/aggregation options.
- [x] Last night/season/month/week/rolling days/rolling seven/5/10/20 game choices.
- [x] Daily time/timezone and weekly weekday selection, with readable schedule summary.
- [x] DIQ Bot/Webhook choice, bot-only server/channel, inline name/URL-only creation.
- [x] Save Webhook is enabled without a server/channel when name and URL are entered.
- [x] Success toasts and failure retention; no hidden delivery side effects.
- [x] Pending-write guards, stale-channel-response protection and unmount aborts.
- [ ] Human mobile/desktop browser review and keyboard review.

## Per-file test count

| Authored/modified suite | `it` cases |
| --- | ---: |
| tests/Feature/CommunityNotificationsTest.php | 46 |
| resources/js/pages/Communities/CommunityNotifications.test.js | 48 |
| resources/js/pages/Communities/CommunityWorkspace.test.js | 31 |

Fixed clocks, seeded fixtures, blocked/mocked external requests and fake buses
keep the authored tests deterministic. They have **not been executed**. Source
review, test-case counts and `git diff --check` are the only checks performed.
No CI, lint, build, migration or operational scripts were run.

Human validation after applying the migration:

```sh
php artisan test tests/Feature/CommunityNotificationsTest.php tests/Feature/CommunityMembersUiTest.php
npx vitest run resources/js/pages/Communities/CommunityNotifications.test.js resources/js/pages/Communities/CommunityWorkspace.test.js
npm run build
```

The report catalog defines saved intent. Explicit manual report generation,
delivery permissions and network checks now follow the manual-send review.
Automatic schedule admission remains outside this feature.
Receiving URLs define webhook destinations without requiring a Discord
connection. Server/channel discovery and validation apply only to bot delivery.
