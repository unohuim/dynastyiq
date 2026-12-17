# Focused Pregame calculation control and progress

The passed-prerequisites drawer now exposes the selected game's Tier 3 calculation
and an explicit action when calculation is eligible. It reuses canonical pilot
workstream/source-recovery jobs, task fences and saved health publication.
Coverage below describes assertions authored; suites have not been executed.

## Files changed

- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Services/NhlPregameWorkstreams.php`
- `app/Services/NhlSatPregameWorkspace.php`
- `routes/web.php`
- `resources/js/admin/pregame-findings.js`
- `resources/js/admin/pregame-findings.test.js`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`
- `docs/ENUMS.md`
- `docs/UI_DESIGN.md`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/architecture/stats/NhlPregameWorkstreamGoals.yaml`
- This review document.

## Minimum coverage matrix

| Behavior | Coverage | Tests |
| --- | --- | --- |
| Prepared source success exposes a distinct calculation action/status without GET mutation | COVERED | offers recalculation after all saved prerequisites pass without running calculations on GET; offers a Tier 3 calculation action beside the passed source finding |
| Explicit action → persisted game request → fresh HTTP status | COVERED | queues the selected game on its existing owner and exposes queued progress after a new read |
| Duplicate requests and clicks coalesce | COVERED | coalesces repeated recalculation requests without resetting game checkpoints; prevents repeated clicks while calculation admission is pending |
| Stale proof, failed prerequisites and missing confirmation are rejected | COVERED | rejects stale prerequisite proof before queuing any calculation; rejects current proof when a required source is no longer verified; requires explicit confirmation for recalculation |
| Historical source ownership and game inventory are retained | COVERED | rejects recalculation outside the shared inventory; keeps supplemental seasons outside this historical calculation pathway |
| Paused work requires operator action | COVERED | keeps paused maintenance paused and explains the required action; explains paused calculation ownership without resuming maintenance automatically |
| Explicit recent requests bypass only the automatic stale-scan delay | COVERED | admits an explicit recent request without waiting for the automatic stale scan |
| Claimed deliveries differ from live executing tasks | COVERED | shows claimed delivery as queued and a live working lease as running |
| Failed recovery is visible and manually retryable on the same owner | COVERED | exposes failed recovery and accepts an explicit retry on the same owner; shows a failed calculation and lets the user explicitly retry it |
| Changed prerequisites after admission produce a durable failure | COVERED | reports admission failure when prerequisites change after the click without retrying it indefinitely |
| Completion requires committed context/comparisons newer than changed input | COVERED | reports completed only after snapshots and comparisons commit after the source change |
| Terminal maintenance starts only the selected game's canonical hygiene run | COVERED | creates a game restricted hygiene run when the old maintenance has ended |
| Zero allocation and pending-admission progress are explicit | COVERED | reports zero allocation for queued calculation work; does not display old task completion as progress for a newly requested recalculation |
| Concurrently completed context is not restarted | COVERED | consumes a request without restarting context that completed while admission was waiting |
| Waiting requests prevent premature parent completion | COVERED | keeps accepted calculation requests alive while an import temporarily prevents admission |
| Same-drawer task/reference progress and completed state | COVERED | shows running workers task counts and saved reference progress without offering a duplicate action; shows a completed calculation without another start button |
| Polling preserves the mounted card and retains last data silently on failure | COVERED | updates calculation progress quietly in the mounted drawer without a page refresh; retains the previous calculation checkpoint silently when background refresh fails |
| User-action errors remain inline; closed drawers ignore late responses | COVERED | retains an actionable admission error in the same calculation card; ignores a calculation admission response after its drawer is closed |
| Original finding identity and game-specific proof survive updates | COVERED | retains same-game pregame status and proof without converting source success into calculation completion; does not attach another games calculation or admission proof; preserves the original blocker during calculation status polling after source checks pass |

## Requirements checklist

1. SATISFIED in code: calculation control and status stay beside the passed
   prerequisites in the existing drawer, with current phase, task counts,
   working count, reference checkpoint and last progress when available.
2. SATISFIED in code: the existing super-admin boundary protects the new POST;
   game/season/completed-state scope, confirmation and current proof are checked.
3. SATISFIED in code: active pilot maintenance records a selected-game request,
   and the existing coordinator processes it within its four-game verification
   bound. No source audits or expensive context calculations run in the request.
4. SATISFIED in code: pending requests coalesce; live same-date task claims are
   respected; paused/stopped owner fences and supplemental ownership remain intact.
5. SATISFIED in code: worker-side source checks and readiness audit remain
   authoritative. Admission failures persist instead of spinning; a user can
   explicitly retry eligible failures. Pending requests cannot be lost to a
   simultaneous parent-completion transition.
6. SATISFIED in code: canonical context/comparison completion and health refresh
   own blocker clearance. Source success and frontend state never clear blockers.
7. SATISFIED in code: polling uses the existing page lifecycle with identity
   fencing, no navigation, no new timer and no background notifications or banners.
8. SATISFIED in scope: no schema, dependencies, prediction math, queue routing,
   worker provisioning or direct production operations changed.

## Endpoint × verb authorization/scope matrix

These are global NHL administrative facts; tenant/owner scope is not applicable.

| Endpoint / verb | Guest | Ordinary member | Super-admin | Scope and evidence |
| --- | --- | --- | --- | --- |
| POST `/admin/nhl-game-imports/facts/pregame` | blocks guests from recalculation | blocks ordinary members from recalculation | queues the selected game on its existing owner and exposes queued progress after a new read | rejects recalculation outside the shared inventory; rejects stale prerequisite proof before queuing any calculation; requires explicit confirmation for recalculation; keeps supplemental seasons outside this historical calculation pathway |
| GET `/admin/nhl-game-imports/facts?resolve_prerequisite=1` | requires authentication for prerequisite evidence resolution | requires super admin permission for prerequisite evidence resolution | offers recalculation after all saved prerequisites pass without running calculations on GET; shows claimed delivery as queued and a live working lease as running | rejects prerequisite evidence for a game outside the shared season inventory (retained existing scoped-read coverage) |

No public partner API response or authentication rule changes.

## Frontend component checklist

- Same accessible dialog, finding trail and game identity retained.
- Compact Tailwind card with readable status, task progress and saved checkpoint.
- Focus-visible explicit action, admission disabled state and inline user error.
- Queued/Running suppress duplicate actions; Failed can expose explicit retry;
  Completed has no new start action; Paused explains the required maintenance action.
- Polling retains the mounted card, uses existing lifecycle cleanup and ignores
  late responses after navigation or close.
- Silent background failure retains the last checkpoint without notifications.
- No application-global state, new timers, external test network or clock randomness.

## Per-file test counts

- `tests/Feature/NhlPregameWorkstreamGoalsTest.php`: **196** direct `it(...)`
  declarations, 21 added.
- `resources/js/pages/Admin/SatModels/Index.test.js`: **250** declarations,
  11 added.
- `resources/js/admin/pregame-findings.test.js`: **47** declarations, three added.

## Verification actually performed

- Manual tracing of source verification, explicit recovery admission, shared-date
  claim fences, task checkpoint persistence and canonical health refresh.
- Manual diff review of authorization, scope, SQL qualification, duplicate
  admission, quiet polling and late-response handling.
- `git diff --check` and direct test-declaration counts using `rg`.

No tests, lint, builds, browser automation, imports, jobs, migrations or production
operations were run. Suggested human verification commands:

```sh
php artisan test tests/Feature/NhlPregameWorkstreamGoalsTest.php
php artisan test tests/Feature/NhlSatWorkspaceTest.php
npm test -- --run resources/js/admin/pregame-findings.test.js resources/js/pages/Admin/SatModels/Index.test.js
```

No migration is required. After deployment, open the resolved source finding:
use Recalculate pregame when Ready, or follow its current calculation in the same
drawer. No existing production calculation was started by this code change.
