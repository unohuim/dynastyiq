# Prepared prediction inputs

Approved scope: one DynastyIQ change set moving historical preparation into
durable model/Pregame work, preserving the adopted calculator. This supports
the existing Gner8 Props blueprint without changing its shared feature IDs.
It does not supersede the unrelated PR18 plan in `docs/pr-plans/current_pr.md`.

Architecture authority: `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`.
Status: local focused PHP/Vue checks and production build passed during approved
validation. A real resumable-reader fixture matches the legacy calculator after
cache loss and confirms incremental source reads. Broader suites retain their
pre-PR failures. Full-season parity and capacity measurements remain outstanding;
see the testing report for exact results. No reader cutover occurred.

## What the previous approach missed

Expiring per-game preparation checkpoints still repeat expensive work after
expiry. Moving a call into another job does not make its output reusable.
Duplicating a multi-season reader for every game would also turn a speed fix
into another disk-space problem. A finished preparation job cannot prove that
source data, saved values and prediction parity all pass.

The approved replacement separates canonical source-game facts, frozen model
references, chronological player/team history, target lineup selection and
the final calculator. Published data has a durable identity and cutoff; its
availability does not depend on whether an old queue job is still running.

## Implemented ownership

| Data/work | Owner and reuse boundary |
| --- | --- |
| Retained source-game attempts and unioned strength clocks | Worker materialization from the existing canonical derived facts; reusable by vocabulary and source-game revision |
| Train collection and defensive fit | Frozen model reference; fit reuse additionally checks source signature and fitting definition |
| Train team/league conversions and player confidence | The matching reference; preserve existing profile/raw fallback math |
| Goalie diagnostic ratings | Reference publication using the existing rating builder; no goalie score multiplier change |
| Personal recent bucket counts and exposures | Immutable appearance components plus compact chronological player windows |
| Opponent references | Shared per-game allowance components and chronological team state |
| Team special teams and recent defense | Shared team parts, never copied as a complete league history per target |
| Matchup forms, xGF/xGA and comparison memberships | Pregame worker pages using the public-page rules and a frozen set of eligible games |
| Lineup/injury/starter selection and target schedule | Existing authoritative resolver and bounded target-specific reads |
| Player/team totals, Poisson, travel adjustment, confidence, markets | Existing calculator and payload presentation; formulas unchanged |

Source corrections publish a durable revision, mark affected data stale and
admit replacements after verified source publication. New model/profile/rate
publication requests compatible preparation. Existing participant and source
ownership is retained; this is not the full model-independent Pregame migration.

## Installation and deliberate rollout

**Migration required:**
`database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php`.
The human must run:

```sh
php artisan migrate --path=database/migrations/2026_12_29_000002_add_prepared_prediction_inputs.php
```

The migration creates empty tables. It does not run a backfill, queue work or
switch a reader. Existing modes default to the established reader. No production
operations or migration execution were authorized or performed in this work.

1. Review the code and run the targeted tests/build listed in the test report.
2. In SAT Models → Pregame → Tier 3 → Prediction inputs, expand Sep2026.
   Keep **Reader: Existing** and explicitly choose **Prepare Test season inputs**.
   This turns preparation on and queues worker admission. It prepares a reusable
   chronological prefix, then admits Test-game cutoffs in pages. These are input
   builds, not saved prediction runs or an accuracy experiment.
3. Play/Pause controls admission and resumable computation, not Horizon worker
   process counts. A claimed page finishes before pause takes effect. Retry is
   explicit for current failed builds; outdated builds cannot become current
   merely by retrying them. The existing model deletion path detaches evidence.
4. Inspect prepared game counts, source gaps, Matchup failures, build phases and
   actual observed workers. Source quality and numerical equivalence remain
   separate from presence/readiness. New dates are subsequently admitted by
   the existing daily Pregame scope and source/model publications.
5. Once preparation has published, select **Compare both** and use the existing
   Sep2026 **Run Season Games** action. Its established replay remains the
   result oracle. Shadow comparison returns it unchanged and records matching
   inputs and outcomes, or bounded mismatch examples. Full Test parity is not
   yet measured and is not claimed by this PR.
6. Investigate every discrepancy, including chronology, raw-vs-saved aggregate
   semantics, missing evidence, historical lineup identities and denominators.
   Do not adjust scoring coefficients to conceal a reader discrepancy.
7. Measure fresh/cache-cleared query counts, query plans, peak memory, worker
   page duration, independent-game concurrency and stored/shared byte counts.
   Content sharing reduces duplication by design; actual capacity is unmeasured.
8. The administrator must explicitly select **Prepared** after the gate passes.
   A research model needs all completed Test games with matching current proof;
   every other model also waits for Sep2026 validation. Production-only models
   need their own twenty distinct matching games. No setting is switched by
   deployment, a completed build or shadow comparison.
9. Returning to **Existing** is an explicit rollback of the reader only. Retain
   published components and historical evidence. The existing path remains
   available as an oracle until a separately approved removal.

## Boundaries and practical limits

- Prepared prediction fingerprints use published identities, not repeated
  multi-season summary hashing. Selected-player component reads are batched.
- No compatible model reference produces an explicit error. Required missing
  Matchup xG also produces an explicit error. Neither starts raw historical
  replay inside a prediction. Ordinary missing personal/exact context retains
  the existing statistical fallback and post-publication targeted repair.
- The prepared payload still requires valid authoritative lineups. Manual
  precedence, current team membership, injuries, goalie selection and active-run
  lineup exclusion are unchanged.
- Existing successful partner API reads still return immediately. New private
  preparation IDs do not become partner API fields or replace revision IDs.
- Historical model-specific bucket definitions remain distinct. Shared content
  cannot make mismatched Train/profile definitions interchangeable.
- Archived manifests reference immutable component links. No general deletion
  or retention job is introduced; deleting referenced builds/links requires a
  separately reviewed reference-aware retention design.
- One worker page can still be expensive, particularly canonical Matchup xG
  and goalie rating construction. Time, RAM and disk improvements require
  measurement. No twenty-minute completion promise is supported yet.
- This change does not activate Props detectors or publish new research facts.
  D2 remains separate from this foundational Pregame preparation work.

See `docs/testing/prepared-prediction-inputs-review.md` for authored coverage and
the precise distinction between inspected code and executed checks.


## Pilot coordination correction — December 30, 2026

The first production pilot exposed repair notifications invalidating in-progress
Train collection before any comparison of usable facts. Replacements also lost
full-Test admission intent. The existing single League allocation was processing
an older Train date, leaving Test comparisons behind its backlog; it was not
proof of a deadlocked worker.

This correction records repair-pending state separately from verified content.
Unchanged repairs resume existing checkpoints. Actual changes supersede affected
builds, reuse unchanged source-game components, and reuse a fitted defense only
when its separate fitting identity still matches. Changed accumulated histories
are rebuilt from retained canonical components; they cannot borrow stale lineage.
Older sources without a content baseline cannot be assumed unchanged.

Complete-Test intent survives replacement, including older explicit admission
metadata. Its ready Test comparison dates take priority after repaired-reference
work, without increasing allocations or resetting any completed snapshots.
Source waits name the game and preserve counts; outdated builds name their cause
and an existing replacement when one is available. Reads do not dispatch work.

**Migration required:**
`database/migrations/2026_12_30_000001_add_prepared_source_publication_state.php`.
Run during the separately authorized deployment before using preparation:

```sh
php artisan migrate --force
```

The migration adds nullable metadata only. It does not restart maintenance,
backfill fingerprints, switch readers or start a season replay. Versioned
preparation identities prevent old checkpoint definitions from being published
by the corrected reader. Production operations are a separate approval.

Focused regression coverage was authored, and PHP syntax/whitespace inspection
was performed. Tests and the production build were not executed for this change;
see `docs/testing/prepared-source-coordination-review.md`. After human review,
deploy both servers, apply the migration and explicitly resume Sep2026 preparation
with the existing reader. Only after preparation and committed comparisons finish
should Compare both and the Test replay be started. No full-season parity or
performance improvement is claimed here.


## Approved ownership correction — December 30, 2026

This amendment replaces the earlier optional operational cutover design. The
production prediction path always reads finished Pregame inputs. Research reader
modes and their parity requirements continue to govern research comparisons only.

Daily Pregame and targeted hygiene own historical collection, frozen Train fits,
per-strength conversions, player rates/usage, opponent references, team inputs,
goalie diagnostic snapshots, context lag and complete Matchup snapshots. Finished
inputs reuse the existing component/build tables; there is no new schema migration.
The existing prepared-input migrations must already be installed.

Predictions resolve authoritative participants, read their matching published
inputs, then calculate projections, scores, probabilities, markets and confidence.
They do not collect history, refit defense, aggregate windows, or construct goalie
ratings/Matchup evidence. A missing final input requests coalesced urgent Pregame
work and releases the prediction claim. Publication resumes that game; a bounded
watchdog wake covers lost queue notifications without consuming recoveries.
Failures remain actionable in the Pregame build list rather than a hidden loop.

The production model maintains finished inputs by default. The scheduled daily
path requests every selected game for that Toronto day, including games whose
scalar context is already present. Scalar/comparison completion re-admits final
assembly at its committed boundary. Daily readiness waits for finished inputs,
not merely scalar rows. Future games use the existing compatible prior-context
fallback; existing completed-game lag semantics and statistical equations remain.

A lineup change reuses unchanged player components. Newly selected players alone
receive missing rate assembly; a starter change reuses skaters and reads the
frozen goalie confidence/rating snapshot. Independent games have independent
admission and final-input locks. Targeted scalar context work inherits urgency.

Code reserves four of the existing twenty-five projection slots for
`pregame-urgent`, leaving twenty-one routine slots. No live worker operation is
included. Deployment must load the updated Horizon configuration through the
normal approved deployment process on the worker host. Existing queued jobs are
not manually moved or cancelled by this change. Initial population preparation
can still take substantial time; neither a twenty-minute completion guarantee nor
full-season parity/accuracy improvement has been measured.

The compact Pregame input panel distinguishes published engine-input counts from
historical populations, names final assembly, observes actual workers and labels
research controls separately. Existing saved partner predictions remain immediate
and immutable. D2 Props detectors remain separate.

Validation and remaining test-backlog limits are recorded in
[the ownership review](../testing/pregame-engine-ownership-review.md).
