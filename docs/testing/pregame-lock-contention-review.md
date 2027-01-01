# Prepared-input publication lock contention

The approved change preserves completed Train history, fitted references and
current-season checkpoints while removing historical publication contention.
No schema, prediction equation, lineup rule, worker capacity or timeout changes.

Source hashing now runs before preparation write locks, using a repeatable-read
snapshot on an owned PostgreSQL transaction. Publication rechecks the captured
revision and pending token before clearing verification. Legacy mutable consumers
are filtered before their short lock set; frozen owners are excluded and receive
coalesced per-build/game notices after commit. Frozen-only corrections do not
launch another model-wide admission. Notices use games-processing and skip locked rows. Metadata is eventually updated without blocking calculations.

Build writes use FOR NO KEY UPDATE, preserving serialization of same-row writes
while permitting the foreign-key parent reads seen in the production deadlocks.
Preparation deliveries catch only 40P01/40001, release for five seconds and retry
the same committed checkpoint. Other database errors still fail visibly.
Explicit deadlock recovery verifies the existing definition/claim/parent/scope
and reuses an active replacement rather than dispatching duplicate work.

## Test acknowledgment

The repository testing acknowledgment was completed before authoring. PHP tests
use Pest, strict types, frozen time, fake dispatch and blocked external HTTP.
Only existing cohesive test files were extended; no global test state or
frontend behavior was introduced. The full changed test file is available in
`tests/Feature/NhlPreparedPredictionInputsTest.php`.

## Coverage matrix

| Requirement | Coverage |
| --- | --- |
| Historical publication leaves frozen build unchanged | Source publication action, unchanged DB row, queued notice, idempotent notice consumption |
| Preserve a newer repair token | A deterministic intervening repair prevents obsolete publication |
| Deadlock and serialization recovery | Both reference pages and final-input deliveries release without checkpoint changes |
| Preserve nonretryable failures | Other SQLSTATE exceptions propagate |
| Resume an explicitly selected failure | Existing cursor, checkpoint and component links remain unchanged |
| Do not revive incompatible work | Non-deadlock, paused, active, published, stale, claimed and changed-definition cases |
| Avoid duplicate replacement work | Active same-scope replacement prevents a second dispatch |
| PostgreSQL FK compatibility | Local concurrent database probe reproduces old deadlock and commits both new transactions |
| Skip a busy notification target | Local PostgreSQL SKIP LOCKED probe claims zero rows without waiting |

Requirements checklist: all nine matrix rows covered. Authorization/scope matrix:
not applicable; no route, verb, permission or tenant changes. Notices identify
only an existing build/game and recheck frozen ownership. Frontend checklist:
not applicable; no frontend files changed.

## Checks actually run

Four focused suites passed: **578 tests, 2,038 assertions**.
Artifact: `/tmp/diq-pregame-deadlock-suite.xml`.

| File | Literal tests | Expanded cases |
| --- | ---: | ---: |
| NhlPreparedPredictionInputsTest.php | 180 | 239 |
| NhlPregameEngineInputsTest.php | 34 | 34 |
| NhlPreparedSourceRepairPriorityTest.php | 64 | 74 |
| NhlCustomGamePredictionTest.php | 138 | 231 |

A separate local PostgreSQL 17.10 concurrency probe used an isolated fixture
schema, then removed that schema. It reproduced SQLSTATE 40P01 under the old
FOR UPDATE pattern; the FOR NO KEY UPDATE version committed both transactions.
The busy-row notification query returned zero rows with SKIP LOCKED.
Harness: `/tmp/diq-pregame-lock-regression.py`. This verifies the locking pattern;
it is not a claim of full production concurrency certification.

No migration is required. Production recovery is separately approved and must
preserve all completed reference data and every current build checkpoint.
