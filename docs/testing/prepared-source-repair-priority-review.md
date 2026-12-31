# Prepared source repair priority review

## Files changed

- `app/Services/NhlPregameDependencies.php`: exact source waits from an active urgent
  prepared build enter existing enabled monitor demand queues. Validate ownership,
  statistical definition, source period/type/state and cutoff; rotate ten source
  games per notification and preserve existing dirty tokens and scan fairness.
- `app/Services/NhlPreparedPredictionInputs.php`: publish priority requests after
  worker admission of an urgent draft or a committed source wait, retaining source IDs on rollback. Changed verification proof requests remaining checks for waiting urgent consumers without another prediction request.
- `app/Services/NhlTierTwoFactHealth.php`: retain automatic attempt evidence by game
  and operation in the existing shared cache, separately from public repair status.
- `tests/Feature/NhlPreparedSourceRepairPriorityTest.php`: deterministic regression,
  persistence, worker-notification and existing repair authorization coverage.
- Canonical docs: `docs/architecture/stats/NhlPregameDependencies.yaml`,
  `docs/architecture/stats/NhlPreparedPredictionInputs.yaml`,
  `docs/architecture/imports/NhlTierTwoFactHealth.yaml`, `docs/ENUMS.md`.
- `docs/ARCHITECTURE_INVENTORY.md`: derived bootstrap summary.

No migration, new table, queue, dependency, worker capacity, public API parameter,
statistical formula, source-interpretation rule or lineup change is included.

## Minimum coverage matrix

| ID | Requirement | Status | Evidence |
| --- | --- | --- | --- |
| A | Scope and source prerequisites remain mandatory | COVERED | Paused/incompatible/stale/foreign target and out-of-cutoff datasets; manual source-blocker and stale-finding rejection |
| B | Request only unverified exact historical dependencies | COVERED | `prioritizes the exact failed historical dataset rather than the prediction game`; verified/stale-source cases |
| C | Persist priority without replacing builds or in-flight versions | COVERED | Existing waiting admission retains identity; dirty-token preservation; durable pending state survives queue notification failure |
| D | Manual override retains existing public status contract | COVERED | Authorized POST repair -> persisted repair cache + unchanged monitor DB assertion -> GET queued repair status; private signatures absent |
| E | HTTP reads do not become maintenance/calculation entry points | COVERED | Existing inspector GET in the POST/read test; priority hooks are worker-only, existing protected read/control suites included |
| F | Existing scheduler and workers retain ownership and fairness | COVERED | Paused monitor/build tests; rotation across 13 games; every-fifth normal scan; actual fake-bus check dispatch |
| G | Unchanged failed automatic repair does not loop | COVERED | Completed failed attempt suppressed after cooldown and public-record expiry; replacement pending token does not count as changed evidence |
| H | Changed input/output/processing permits another attempt | COVERED | Actual PBP, HTML report, derived row and processing-version change cases; canonical nested IDs remain significant |
| I | Volatile clocks and derived penalty markers do not manufacture new evidence | COVERED | Timestamp and penalty-state annotation cases; canonical source/result hashes exclude surrogate row identities |
| J | Transient failure recovery remains bounded | COVERED | Failed job can retry; three unchanged failures stop; late old callback cannot overwrite newer proof |
| K | Related operations cannot alternate to bypass suppression | COVERED | Units/on-ice share proof; individual-summary operation keeps its own latest proof |
| L | Execution result never certifies a failed check | COVERED | Real performRepair boundary with isolated builder/audit collaborators leaves failed quality visible; changed-during-execution source keeps starting identity |

Signatures are internal operational evidence, not quality certificates. The latest
entry per game/operation remains in the existing shared database cache. A changed
source during execution retains the starting signature, so it stays eligible for a
new calculation. A completed job with failed checks stops automatic identical
rebuilds; transient failed jobs allow three attempts. Explicit confirmed repair
still obeys source readiness, finding timestamp, import exclusion and cooldown.

## Numbered requirements checklist

1. SATISFIED — active prediction blockers reach existing upstream priorities.
2. SATISFIED — bounded rotation and routine scan fairness remain intact.
3. SATISFIED — paused controls, model/target ownership and cutoffs are preserved.
4. SATISFIED — unchanged failed attempts are suppressed without a quality waiver.
5. SATISFIED — genuine changed evidence/version and explicit manual retry remain usable.
6. SATISFIED — stale callbacks, operation coalescing and transient retry limits are tested.
7. SATISFIED — no preparation calculation is added inside predictions or GET requests.
8. SATISFIED — scoped checks pass and broader baseline failures are compared exactly.

## Endpoint × verb authorization/scope checklist

No route or permission changed. Existing endpoint behavior is exercised as follows:

| Endpoint / verb | Scope | Test |
| --- | --- | --- |
| POST `/admin/nhl-game-imports/facts/repair` | Guest blocked | `blocks guests from manual repair submission` |
| POST same | Authenticated without permission blocked | `blocks authenticated users without admin permission from manual repair submission` |
| POST same | Super-admin allowed | `allows authorized manual override of the automatic guard and exposes queued status on GET` |
| POST same | Outside server-selected game inventory rejected | `rejects manual repair requests outside the shared game inventory` |
| POST same | Stale finding rejected | `still rejects stale manual findings even when an operator may override automatic suppression` |
| Worker request | Wrong target/model/cutoff rejected | `rejects source priority for a different target game`; incompatible-model and frozen-boundary datasets |
| GET `/admin/nhl-game-imports/facts` | Same authorized inventory/read contract | Authorized POST/read case above; private attempt hashes are absent |

Organization/member ownership is not applicable: these are existing global
super-admin source-maintenance routes. GET guest/permission behavior and the other
unchanged route matrices remain in the existing Tier Two suite; that suite is not
claimed green as described below.

## Frontend checklist

Not applicable. No frontend component, DOM, motion, shared state or public field
contract changed. No production frontend build was run for this backend change.

## Test counts and execution

New file: **44 literal it(...) declarations**, **49 expanded cases**. It exceeds the
20-test minimum. Frozen clock, deterministic UUID sequence, fake bus, isolated array
cache, local in-memory SQLite and stray-HTTP prevention are used.

- Focused preparation/prediction run before the final pending-token regression:
  **469 passed, 1,669 assertions**. That added case is also included in the final
  combined run below.
- Final combined run of the new file, dependency, Tier Two, prepared-input,
  engine-input and calculator suites: **554 passed, 149 failed, 1,844 assertions**. The exact 149 failing names match the unchanged baseline; no additional failing cases. All 472 focused prediction/preparation/new-priority cases pass in this run.
- Before this change, the four existing source/dependency/prepared suites produced
  **274 passed, 149 failed**. Exact JUnit failing names are compared with the final
  combined run. The separate 29 prediction-test repairs remain passing; those are
  not this wider source-health baseline.
- PHP syntax, architecture YAML parsing and Git whitespace checks pass.
- No full CI, production test suite, worker moves/restarts, migration, broad import
  or source-interpretation changes were run as verification.

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlPreparedSourceRepairPriorityTest.php tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlCustomGamePredictionTest.php --compact
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array QUEUE_CONNECTION=sync php -d memory_limit=512M vendor/bin/pest tests/Feature/NhlPreparedSourceRepairPriorityTest.php tests/Feature/NhlPregameDependenciesTest.php tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlPreparedPredictionInputsTest.php tests/Feature/NhlPregameEngineInputsTest.php tests/Feature/NhlCustomGamePredictionTest.php --compact
```

## Approved production scope

After normal push/deployment verification, use fresh canonical checks and the
existing confirmed/manual repair admission for only:

- `2025020782` — OTT at CBJ, January 20, 2026.
- `2024020184` — VAN at SJS, November 2, 2024.
- `2024020913` — DAL at NYI, February 23, 2025.

Skip already-passing games; preserve active-import ownership and source
prerequisites. Recheck the affected datasets and observe normal publication and
prepared-reference progress. No direct source flag clearing, forced readiness,
other manual repair admission, queue cancellation, monitor toggle, prediction
execution or worker operation is authorized by this scope.

## Production verification observed

The three explicitly approved canonical repairs completed after deployment of
`0d48014a`. Fresh checks on December 31, 2026 at 03:50 UTC found all six Tier One
and all four Tier Two checks passing for each game. Normal source publication
cleared each pending token; no flags were cleared directly.

The follow-up covers routine re-admission retaining an existing urgent draft's
priority and changed verified proof requesting remaining checks without another
prediction request. The final combined run has exactly the same 149 failing
class/name pairs as the pre-change baseline, with no additional failures.

## Changed-source cooldown follow-up

A recent completed repair no longer delays a genuinely changed source or changed
processing version for fifteen minutes. Retained source proof is required. Active
queued/running work still coalesces; unchanged sources, result-only changes and
missing legacy proof retain cooldown protection. The existing import, monitor,
finding identity and unchanged-attempt gates remain in force. Six new tests cover
these cases. The file now has 50 literal tests / 55 expanded cases. Together with
the 40-case source interpretation suite, the focused run has 95 passing cases.
No route, authorization, frontend, migration or worker capacity change.

## Independent urgent source repairs

A routine dataset repair no longer serializes unrelated source games explicitly
listed by active, nonstale urgent prepared builds. The internal build manifest is
the authority; no public flag grants this admission. Existing enabled-monitor,
source/finding, game ownership and retry guards remain. Urgent repairs do not
replace the routine slot, alter worker capacity or cancel running work. Tests
cover urgent admission, retained routine limits, unrelated games, inactive builds,
paused monitoring and same-game coalescing. The file now has 56 literal tests /
63 expanded cases. With the 40-case source suite, the focused run has 103 cases.
Auth/API/frontend/migration contracts remain unchanged.

## Urgent verification queue routing

Active prediction dependencies were waiting for fresh Tier One checks after their
fact rebuilds passed. Those checker admissions now reuse existing `pregame-urgent`
capacity when a server-owned active nonstale urgent reference/population explicitly
lists a pending source game. The shared dependency service owns the selector.
Routine admissions and full rebuilds retain `games-processing`. No worker count,
lease, queue deployment, source control, quality gate or mathematical definition
changes; existing queued deliveries are not manually moved or cancelled.

Coverage matrix: urgent Tier One and Tier Two demand -> real dispatcher -> captured
job/queue; unrelated routine admission; stale/paused/prepared/routine builds;
duplicate live lease; paused monitor; full fact-repair queue preservation.
Existing source admission, dependency publication and independent-repair tests
remain exercised. Auth/scope and frontend matrices are not applicable because no
HTTP or UI contract changes. Requirements satisfied: exact server-owned priority,
existing capacity, retained controls/coalescing, and unchanged rebuild placement.

`NhlPreparedSourceRepairPriorityTest.php` has **63 literal tests / 73 cases**.
With the 50-case source regression suite, **123 cases / 251 assertions pass**.
Adding existing Tier One monitoring and Tier Two concurrency suites yields
**105 passing cases and 60 failures / 266 assertions**. An isolated bootstrap
loading the three unchanged production service files from Git HEAD gives the
same exact 60 failing class/name pairs (32 passing cases / 136 assertions).
Most monitor failures arise from legacy mocked database-manager/schema fixtures;
they are retained as baseline failures, not called passing.

Commands actually run: the focused two-suite Pest command, the three-suite
monitor/concurrency command, and the two unchanged monitor suites with
`--bootstrap=/tmp/diq-check-routing-baseline/bootstrap.php`, all using isolated
SQLite, array cache, sync queue configuration, fake bus and blocked provider
requests. PHP syntax, canonical YAML parsing and whitespace validation accompany
the push. No frontend build, migration, manual source/fact admission, production
test run or worker operation is included.
