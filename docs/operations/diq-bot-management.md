# DIQ bot management activation

Open `/admin` and choose the DIQ tab, or visit `/admin?tab=diq` directly.
The account menu DIQ link opens the same tab. `/admin/automations` remains a
compatible standalone entry. Only a global super-admin can open the panel. Community managers continue using Communities. The
existing DIQ process is shared by all connected Discord servers.

## Separate production approval required

Code/test/build/push approval does not authorize the operations below. No
production migrations, environment edits, process configuration or bot/worker
restarts were performed as part of this implementation.

**Migration required** before using the panel:

```sh
php artisan migrate --path=database/migrations/2026_12_24_000001_add_diq_bot_management_tables.php --force
```

Run from the deployed Laravel app after taking the normal deployment precautions.
This creates operational records and copies existing guild identities without
contacting Discord. It does not change memberships or send messages. If workers
share this database, apply the migration once, not independently per host.

The updated Node runtime must then be restarted through its existing PM2
registration after separate approval. Until that happens there is no new
heartbeat or future exchange capture. Existing Laravel queue workers likewise
need the normal separately approved reload to execute newly deployed policy code.
The app and bot must share the existing internal bridge secret; worker and app
bot credentials must be configured as before. Do not print credential values.

## Enable fixed process controls only after an operator review

Defaults leave Start/Stop/Restart disabled. On the app host running the existing
PM2 `diq-bot` process, an operator must verify:

- PHP's service user can access that same PM2 instance; do not grant generic sudo.
- `DIQ_BOT_CONTROL_HOST` equals that host's actual hostname.
- `DIQ_BOT_PM2_BINARY` is the existing absolute PM2 executable path.
- `DIQ_BOT_PM2_HOME` is that existing process owner's PM2 directory.
- `DIQ_BOT_CONTROL_ENABLED=true` is set only on the intended app host.

Use the normal approved configuration reload workflow after changes. No values
are accepted from the browser. Start resumes an existing PM2 registration through
restart; it does not install another bot. Controls invoke only that fixed target.
A stopped bot can be started because Laravel, rather than the bot itself, runs
the bounded adapter. Unknown outcomes require Check process before another action.
Do not enable these controls on Horizon or a host with a different PM2 instance.

## Use the panel

- Opening the DIQ tab loads its saved overview; other admin tabs do not load
  DIQ health. Leaving DIQ disposes its polls and requests. Initial failures
  stay inside that tab with Retry.
- Overview reads saved heartbeat and activity immediately. Unknown means no fresh
  runtime evidence. A process check is explicit, not automatic on page load.
- Check worker sends one bounded job to the existing default queue. It reports
  that actual worker's loaded token/secret presence and host, never the values.
  One probe observes one worker; it does not certify every Horizon worker.
- Servers shows observed installation, permissions, community and waitlist role
  presence. Settings enable/disable the supported feature groups. Pause affects
  that guild; another guild keeps operating. Requests already sending may finish.
- Remove bot requires REMOVE and makes DIQ leave Discord. Local configuration,
  community ownership and history remain. Reinstall still requires Discord's
  authorized administrator. Resume verifies installation; it does not reinstall.
- Conversations groups by guild/channel and opens a chronological thread.
  Activity shows individual exchanges and recorded outcomes. Search uses safe
  person/command metadata, not encrypted message-body scanning.
- Commands retains stored definitions, observed global Discord registration and
  usage. Guild-only registration may differ. Its separate administrative task
  editor and execution history require PR22's migration and runner setup; see
  [automation control centre](automation-control-centre.md).

## Capture boundaries

New capture starts with the updated bot runtime, not from historical chat.
Supported sources are slash/context/button interactions and replies (including
private replies), DMs, addressed mentions, the bot's own outgoing Gateway
messages and observed recruiting/report/Fantrax-role outcomes. Unrelated server
chat is ignored. Message edits, attachment bodies, voice and pre-deployment
history are not imported. Modal field values are always redacted, including
credential forms. Transcript content is encrypted with the existing app key;
normal key backup/rotation requirements therefore apply. Global admins can read
these private exchanges; community managers cannot use this global panel.

The standard GuildMessages and DirectMessages intents and Channel partials are
used without enabling the privileged MessageContent intent. Discord documents
content exceptions for DMs, bot messages and messages mentioning the app:
https://github.com/discord/discord-api-docs/blob/main/developers/gateway/you-might-not-need-a-privileged-intent.mdx

The 500-entry Node observation buffer is in memory and drains up to 25 entries per
heartbeat. An outage or process restart can lose observations. Pending/dropped
counts are shown in Overview; do not claim guaranteed archival. Required command
admission fails closed when policy or initial transcript persistence is
unavailable. Observation waits are bounded below Discord's initial interaction
response deadline. Logging failure after an external send never resends it.
Domain action/delivery tables remain the delivery authority. No automated
transcript deletion or historical reconstruction is included; choose a retention
policy before enabling broader collection.

Pauses are rechecked on current Node paths and at Laravel's Discord HTTP boundary.
Laravel channel writes require an additional bounded channel lookup to determine
the destination guild. A failed lookup suppresses the write. Explicit bot removal
is permitted while paused. Native separately configured webhooks are independent.
No queued work is silently accumulated for replay on resume.
