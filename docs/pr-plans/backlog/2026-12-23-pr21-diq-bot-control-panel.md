---
pr_id: 21
pr_name: pr21
status: Backlog
created: 2026-12-23
last_updated: 2026-12-24
---

# PR21 — DIQ bot management

## Approved scope and review status

The human approved implementation, relevant local tests/builds and pushing.
Code has been implemented; human completion review and production activation
remain outstanding. This snapshot does not replace the unrelated active PR.
Follows [PR20](2026-12-23-pr20-community-recruiting-verification.md).

The approved navigation correction places DIQ in `/admin` at
`/admin?tab=diq`, using the existing Vue/Inertia/Tailwind app shell.
All five sections are inside that tab. `/admin/automations` remains compatible. DIQ is initially the only bot. Global super-admins alone
use this panel; community managers keep their existing Communities controls.

| Section | Implemented responsibility |
| --- | --- |
| Overview | Stored runtime health, heartbeat/uptime, interactions/messages/failures, credential presence by app/bot/probed worker, explicit fixed PM2 controls. |
| Servers | Installation and permission observations, community association, feature switches, Pause/Resume, existing Install link and separately confirmed Remove bot. |
| Conversations | Encrypted/redacted future exchanges, grouped threads, identity/server/channel/date filters and pagination. |
| Activity | Recorded exchange/control and supported role/report/recruiting outcomes; domain delivery tables remain authoritative. |
| Commands | Existing definitions, observed global registration and usage; no editor or generic runner. |

Pause retains installation/configuration and is checked at execution for the
selected guild. Existing in-flight requests may finish; suppressed work does
not replay on resume. Remove bot retains local community links, settings and
history. Reinstallation still requires authorized Discord access.

PM2 controls target only the existing `diq-bot` registration, run outside the bot
and remain disabled until explicitly bound to its app host. Browser input cannot
supply executable text, paths, arguments or environment values. Stored control
intent and parameter-bound UUID deduplication prevent duplicate remote actions.

Capture is future-only, scoped to DIQ exchanges, with no unrelated chat archive
or historical backfill. Modal values are redacted. Observation buffering is
bounded and non-durable; pending/dropped counts disclose outage limits. No
automated retention deletion is enabled. The fixed controller is independent of
[PR22](2026-12-23-pr22-automation-control-centre.md)'s future command editor.

The shared panel mounts and loads saved overview only when DIQ is selected;
leaving the tab disposes its requests and polls. Navigation changes require no
additional migration or production operations.

Canonical contract: `docs/architecture/application/DiqBotManagement.yaml`.
Review, matrices, executed results and limitations:
[PR21 review](../../testing/diq-bot-management-review.md).

## Production activation remains separate

**Migration required:**
`2026_12_24_000001_add_diq_bot_management_tables.php`.

```sh
php artisan migrate --path=database/migrations/2026_12_24_000001_add_diq_bot_management_tables.php --force
```

Exact operator prerequisites, host binding and bot/worker activation steps:
[DIQ bot management activation](../../operations/diq-bot-management.md).
No production migration, environment change, bot restart or worker reload was
performed in this implementation. Extra bots, autonomous agents, command
creation and generic command execution remain excluded.
