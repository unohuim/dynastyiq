---
pr_id: 22
pr_name: pr22
status: Backlog
created: 2026-12-23
last_updated: 2026-12-28
---

# PR22 — Automation control centre

## Approval and review status

The human approved the implementation plan, relevant local tests/build and Git
push. Code is prepared on `feature/pr22-automation-control-centre` for human
review. Production migrations, runner provisioning, environment configuration and
bot activation remain separately authorized operations. This scoped working
snapshot does not replace the unrelated active `current_pr.md` plan.

Follows [PR21](2026-12-23-pr21-diq-bot-control-panel.md). Canonical rules:
[AutomationControlCentre.yaml](../../architecture/application/AutomationControlCentre.yaml).
Exact files, executed checks and coverage:
[PR22 review](../../testing/automation-control-centre-review.md).

## Approved first phase

- Extend Admin → DIQ → Commands while preserving registered-command observations.
- Privileged command inventory/editor, immutable encrypted versions, typed/default
  inputs, enablement, destination/environment, resource scope and concurrency.
- Existing Linux DynastyIQ and Horizon hosts as separate explicitly bound runners,
  using dedicated database-backed queues and provisioned host-local consumers.
- Explicit preview and admission, exact-version production approval, bounded
  process execution, quiet live history, redacted output and observable heartbeats.
- Separate view/edit/run/approve/cancel/output Gates, initially global-admin only;
  authenticated Discord identities do not inherit those rights from guild roles.
- Optional slash-name bindings restricted by guild/channel/role. The bot registers
  only owned remote identities and Laravel rechecks live authorization before
  admission and execution. Existing native commands remain independent.
- Queue-before-launch cancellation, running termination requests, safe explicit
  retries and uncertain-outcome inspection/resolution with retained actor evidence.
- Existing Vue/Inertia/Tailwind layout, compact mobile/desktop rows, shared dialogs,
  explicit controls and quiet observation polling.

## Minimal new abstraction

Existing `DiscordCommand` records and fixed bot PM2 controls cannot retain
versioned shell definitions, host capabilities and immutable execution outcomes.
Use five operational tables: commands, versions, Discord bindings, runner
observations and executions. Existing domain jobs and delivery records remain
in their own pathways; ordinary Laravel jobs are not converted into catalogue
entries. Durable authority lives in the architecture YAML, not this plan.

## Database and activation

**Migration required:**
`2026_12_28_000001_create_automation_control_centre_tables.php`.

```sh
php artisan migrate --path=database/migrations/2026_12_28_000001_create_automation_control_centre_tables.php --force
```

Apply once to the shared database after deployment and explicit production
approval. Configure host identities and provision `automation:work app` and
`automation:work horizon` independently; no page visit starts them. The updated
bot also needs its separately approved restart for dynamic registrations.
[Operator instructions](../../operations/automation-control-centre.md) contain
limits, prerequisites, environment names and recovery semantics.

## Deferred work

- Windows/macOS/Git runners and interpretation of Git as an execution adapter.
- Scheduled invocations, agent/MCP callers and additional bot runtimes.
- A delegated nonadmin or per-user command-grant editor.
- Automated transcript/output retention deletion and historical backfill.
- CPU/RAM graphs or numeric progress without an actual measuring adapter.
- Automatic checkpoints for arbitrary shell programs. Broad domain tasks should
  dispatch their existing bounded processing jobs.

## Validation

Regression coverage includes HTTP create/update → persisted versions → readback,
all endpoint/verb guest/member/global-admin boundaries, separate abilities,
Discord guild/channel/role/current-user checks, normalized inputs, scoped
concurrency/idempotency, wrong/stale hosts, approval, cancellation, uncertainty,
explicit recovery, output redaction/bounds and retained existing bot workflows.
Vue tests cover component mounting, editing, preview/control, filtering, errors,
quiet polling and cleanup. Bot-module tests fake registration and API boundaries.
No live bot registration, process-manager operation or production task execution
belongs to those local checks. Human visual review and activation remain pending.
