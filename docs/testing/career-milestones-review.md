# Supported career milestones review

Human review pending. Approved scope: audit upcoming players, implement supported
career counts through existing optional milestones and expose them through the
existing API/inspector/game display. No new schema, ingestion, queue, prediction
rule, ranking engine or historical Pregame rebuild.

## Files changed

- `app/Services/NhlPlayerCareerMilestones.php` — saved NHL identity reconciliation
  and career target assembly within the existing milestone architecture.
- `app/Services/NhlPlayerPregameMilestones.php` — career source identity, extra
  current GP/SOG checks, saved nested assessment and existing producer publication.
- `app/Services/NhlPublicGamePlayerContext.php` — career-specific confirmation and
  coverage separate from season assessment; existing snapshot preservation.
- `resources/js/components/PlayerMilestones.vue` — career count/source/split and
  unavailable reasons inside the existing admin inspector.
- `resources/js/pages/Games/GamePlayerContext.vue` — career target wording and
  separate missing-career evidence handling.
- Tests in `NhlPlayerCareerMilestonesTest.php`, `NhlPlayerPregameMilestonesTest.php`,
  `NhlPublicGamePlayerContextTest.php`, `PlayerMilestones.test.js` and
  `GamePlayerContext.test.js`.
- Canonical milestone/public-page architecture, enums, UI, API usage, inventory,
  living DIQ props plan and `docs/analysis/career-milestone-readiness.md`.

## Minimum coverage matrix

| Category | Requirement | Status / evidence |
| --- | --- | --- |
| A | Retained partner authorization/validation | COVERED: existing research API guest, invalid/revoked/reference-only token, producer/game/cursor validation matrices |
| B | Explicit count presence, season/game scope, units and boundaries | COVERED: new career suite, including source-zero/null, unsupported fields, missing seasons, duplicate/split rows, saves and current snapshot conflicts |
| C | Save optional career assessment without changing core context | COVERED: `publishes a reconciled career target through the existing milestone API without historical game rebuilding`; `invalidates only the optional milestone record when imported career support changes` |
| D | Additive API data, target identity and missing reasons | COVERED: producer build → saved row → authenticated HTTP assertion, plus existing current/changes lifecycle tests |
| E | Public game and inspector consume saved evidence | COVERED: `uses independent career confirmation to show a career target in public Factors`, season-only rejection, existing archived page tests |
| F | Existing job leases/generations/corrections remain authoritative | COVERED: original optional milestone/trend suites plus changed career-support invalidation and unchanged-import identity tests |
| G | Career labels, source split and missing evidence | COVERED: admin/game component suites and local browser viewport fixtures |

## Requirements

1. Audit existing evidence for upcoming candidate participants — SATISFIED by a
   production READ ONLY transaction; 646 subjects, no provider calls/writes.
2. Define supported statistics per source evidence — SATISFIED; reconciled source
   counts are documented, separately from current-season publication readiness.
3. Do not add the current season twice — SATISFIED; only closed imported seasons
   plus strictly pre-cutoff verified game counts enter returned career totals.
4. Do not infer missing seasons from local history — SATISFIED; official whole-
   career GP and every requested metric reconcile against provider season rows.
5. Handle trades, aggregate conflicts, source corrections and missing fields —
   SATISFIED with stable support identities and independent metric confirmation.
6. Existing targets/API/storage/worker pathway — SATISFIED; no new endpoint,
   migration, historical replay, worker allocation or prediction dependency.
7. Separate approaching totals from a game-specific achievement — SATISFIED;
   reached/passed requires a verified latest-appearance increase and game ID.
8. Lifetime milestone identity across target seasons — SATISFIED; season and
   prior-season milestone identities remain unchanged.
9. Missing career evidence does not erase valid season milestones — SATISFIED;
   season `complete` and career `complete`/browser `career_status` are separate.
10. Historical rankings/career hits/blocks remain outside scope — SATISFIED;
    unsupported fields stay null with a reason, not recent-history career claims.

## Endpoint × verb × authorization/scope

No new endpoint or permission. Both fact GETs retain `nhl-stats:read` and global
sports scope. Existing API tests executed in this change:

| Cell | Mapped test |
| --- | --- |
| Guest denied, both reads | `requires a bearer token on both fact reads` |
| Invalid credential denied | `denies invalid partner tokens on both fact reads` |
| Revoked credential denied | `denies revoked clients on both fact reads` |
| Wrong scope denied | `denies reference only clients on both fact reads` |
| Correct scope allowed without community ownership | `allows scoped partners to read global facts without community ownership` |
| Game/detector isolation | `keeps independent games and detectors isolated` |
| Read-only API behavior | `does not create scopes revisions jobs or provider requests on reads` |

The new producer end-to-end test builds the optional record, asserts saved state,
then reads its career count/target through HTTP. Public Factors still allows
ordinary guests/members through the existing page contract. No tenant mutation or
new admin permission was introduced.

## Frontend checklist

- COVERED: career versus season target labels and career SOG wording.
- COVERED: separate career unavailability despite completed season assessment.
- COVERED: current count, closed-season subtotal, current-season subtotal and
  actual saved source time in the inspector.
- COVERED: unsupported career statistics do not hide confirmed season evidence.
- COVERED: retained disclosures, observed-worker rules, repair controls, focus
  affordances and reduced-motion behavior through existing component tests.
- COVERED: existing saved snapshot behavior through PHP regressions; old archives
  without career metadata are not retroactively rewritten.

## Per-file test declarations

| Changed test file | Literal `it(...)` |
| --- | ---: |
| `tests/Feature/NhlPlayerCareerMilestonesTest.php` | 41 |
| `tests/Feature/NhlPlayerPregameMilestonesTest.php` | 60 |
| `tests/Feature/NhlPublicGamePlayerContextTest.php` | 44 |
| `resources/js/components/PlayerMilestones.test.js` | 29 |
| `resources/js/pages/Games/GamePlayerContext.test.js` | 36 |

All exceed twenty. PHP uses Pest, strict types and scoped PSR-12 formatting;
clocks are fixed, HTTP is prevented and dispatch is faked. No global PHP helpers.

## Executed checks and limits

- Eight scoped PHP suites: **552 passed / 1,960 assertions**. Career, season
  milestones, public context/page, original trends, stories, dashboard saved
  trends and research fact API, using SQLite in memory and array cache.
- Two Vue suites: **65 passed** (29 inspector, 36 public player context).
- Production build passed to `/tmp/diq-career-milestones-build`.
- Local Chromium Factors fixture at 350, 420 and 1440px: displays “400 career
  goals · 397 now · 3 away”, with no horizontal overflow or page errors.
- Scoped formatter, canonical YAML parser and diff whitespace checks used.
- Implemented pure reconciliation reproduced the production audit's source
  counts from the local saved sample. No new provider data was fetched.

No full CI or full frontend regression claim. Previously documented unrelated
broad game-page UI failures were not changed. No production migration, queue
operation, cache write, import, backfill, bot operation or manual deployment ran.
Routine optional Pregame admission will prepare upcoming cohorts using the new
support identity; production execution and human acceptance are separate from
code publication. Existing records with no career block remain explicitly unknown.
