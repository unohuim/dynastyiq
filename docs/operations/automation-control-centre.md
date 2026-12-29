# Automation control centre

Open **Admin → DIQ → Commands**. The command centre is global-super-admin only.
Existing Discord registration and usage observations remain below it. This phase
supports the existing Linux app and Horizon servers; it does not install runners
for other operating systems or implement schedules, Git adapters, MCP or agents.

## Deployment and separately approved activation

**Migration required:** `2026_12_28_000001_create_automation_control_centre_tables.php`.
After deploying the code, apply once against the shared application database:

```sh
php artisan migrate --path=database/migrations/2026_12_28_000001_create_automation_control_centre_tables.php --force
```

This creates an empty operational catalogue. It does not start a process, import
commands, send Discord messages or change existing automations. Without the
migration only the command centre reports its unavailable state; bot health and
the other DIQ sections retain their existing behavior.

Production operations require a concrete operator plan and separate approval.
The implementation did not apply production migrations, modify environment files,
provision consumers or restart the bot. The authorized Git push is separate from
approving these operations.

Before enabling either runner, verify its exact hostname, deployed application
path, PHP binary and least-privilege service account. Each process must have the
shared DB queue and application configuration, including the same application
encryption key for reading immutable definitions, and only the filesystem/network
access its approved tasks require. Do not grant generic sudo. Configure both
runner identities consistently in app/worker configuration:

- `AUTOMATION_APP_HOST`: exact app hostname.
- `AUTOMATION_HORIZON_HOST`: exact Horizon hostname.
- `AUTOMATION_APP_ENABLED` and `AUTOMATION_HORIZON_ENABLED`: explicitly enabled
  only after the corresponding operator setup is approved.

After a separately approved configuration reload, provision the host-local
consumer through the existing service manager, using the verified deployed path:

```sh
php artisan automation:work app
```

On Horizon instead:

```sh
php artisan automation:work horizon
```

Each command consumes only its own dedicated queue on the `automation` database
connection. Neither is started by a page visit or by existing Horizon supervisors.
Start with one process per host, retain normal process-manager shutdown grace
longer than the execution limit and review CPU/memory limits with the operator.
Tasks may run up to 1,800 seconds, the delivery timeout is 1,860 seconds and the
queue reservation is 3,900 seconds. No automatic execution retry is enabled. The launcher retains Laravel’s native
worker scope reset and graceful signal handling; it recycles after 100 deliveries
or an hour, so the approved process-manager configuration must restart normal
consumer exits.
Increasing concurrency needs additional explicitly provisioned consumers; the
command's configured limit alone does not create workers.

The runner heartbeat is refreshed between deliveries and during process
execution. Online means a matching host reported within the last 90 seconds;
it does not certify available capacity or successful commands. Configuring a
server in the UI is not host provisioning. A command's target environment must
match the receiving Laravel application's environment.

## Configure and run

1. Create a command with a name, terminal code, server, environment, enabled
   state and a bounded runtime. Definitions support at most eight typed inputs.
2. Terminal text is privileged code. Reference inputs as quoted environment
   variables, for example `"$DIQ_INPUT_GAME_ID"`. There is no shell-template
   interpolation. Do not paste credentials into code or input values.
3. Choose a scope input such as `game_id` to let different games run in parallel.
   Without a scope input, only one execution of that command may be active.
   A separate per-command concurrency limit bounds parallel scopes.
4. Enable the definition and verify the selected runner has a fresh heartbeat.
5. Run opens a version/input/server/target preview. Type RUN to admit an
   execution. All production-targeted executions wait for approval, even when
   the editor's optional approval switch is off.
6. Open its history row, inspect the immutable terminal preview and inputs,
   then type CONFIRM to approve. Editing the command later creates another
   version and does not rewrite this execution.

Short administrative tasks may execute directly. Broad NHL/Fantrax maintenance
should dispatch its existing bounded domain jobs, rather than hiding an entire
season build in one shell process. Completion of a dispatch command means that
process exited, not that its independently queued domain work has completed.
Arbitrary terminal programs do not acquire automatic checkpoints or percentages.

A running process that exceeds 1 MiB of observed output is stopped and marked
unconfirmed, rather than being allowed to grow its capture buffer indefinitely.
Output is a bounded rolling text buffer, with known configured/environment
credentials and common authorization/webhook/credential patterns redacted before
persistence. This is not permission to print arbitrary confidential data.
Unrecognized personal data is not automatically classified. No retention deletion
is scheduled in this phase. Review retention before high-volume use.

## Cancellation and recovery

Cancelling queued/pending work prevents it from launching. For running commands,
cancellation requests process termination only if the command supports it.
Descendants and external effects may survive; the result remains unconfirmed.
Do not use cancellation for programs whose side effects cannot be inspected.

A lost running heartbeat is shown as stale. **Mark unconfirmed** records this
explicitly; polling does not change status. Unknown executions retain their
resource claims and cannot be retried automatically. Inspect the host and external
effects, then **Resolve after inspection** with the observed outcome and a note.
The administrator and note remain in that execution's controls. This is a manual
observation, not a process result. Explicit retry requires a confirmed
failed/cancelled result, an unchanged definition, and the safe-to-repeat flag;
production retries need a new approval.

## Optional Discord invocation

Provide a unique slash name and allowlisted guild IDs, with optional channel and
role restrictions. Saving only persists configuration. After a separately
approved restart, the updated bot refreshes the catalogue every minute and
upserts its own global registrations without replacing existing commands.
Removed/renamed bindings retain their owned IDs until confirmed removal. A name
collision with an unrelated command is shown instead of being overwritten.

New registrations use server-only contexts and default-disabled Discord
permissions. A Discord server administrator must enable the configured command
for the intended users/roles through Discord's integration permissions. DIQ then
independently requires a linked global DIQ administrator, current live membership,
the configured guild/channel/roles and an unpaused bot connection. Discord
permissions alone never grant terminal access.

Optional input values use the command's `inputs` JSON-object argument. Laravel
owns type validation and admission; the bot immediately returns an execution ID
and status, never process output or terminal code. Production approval is done
in DIQ. Disabling or retiring a binding prevents new and not-yet-started
invocations even if Discord's registration is still propagating.

## Local verification and limits

See [PR22 review](../testing/automation-control-centre-review.md) for exact local
commands and results. Tests fake external Discord/process/queue boundaries.
No live runner or real Discord registration has been exercised by those tests.
Real-device visual review and production activation require human review.
