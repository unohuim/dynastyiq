# Pregame checkpoint memory recovery

Approved scope: continue the authorized Pregame repair, preserving build 5369 and
all completed historical boundaries. No migration, engine formula, source rule,
queue configuration, dependency version, timeout or worker-memory changes.

The stored reference stopped at 865 historical games. Its full checkpoint load
peaked at 488 MiB under production PHP's 512 MiB limit; duplicated allowance
values and provenance comprise approximately 67 MB of serialized state. Those
865 game allowances and global boundaries already exist independently. A
read-only filtered restoration retained all history and player state at 194 MiB.
The queue delivery remained reserved without an executing observed worker; no
claim that its exact fatal exit was recorded is made.

Testing acknowledgment: canonical testing standards and architecture were read.
Frozen clock, in-memory SQLite, fake queue and blocked stray HTTP are inherited
from the existing cohesive suite. Production profiling only selected existing
components under a read-only database connection.

| Requirement | Coverage |
| --- | --- |
| Resume old checkpoint without decoding duplicate allowance fields | Actual component read; SQL bindings omit both excluded slots |
| Preserve ordinary callers | Default full restoration remains exact |
| Preserve saved game allowances | Compact checkpoint and read independently persisted allowance |
| Preparation export only | Five durable/ordinary/target/uninitialized variants |
| Release transient maps after saved pages | Real prune call retains recent players and cursor |
| Retain ordinary rolling references | Existing recent game retained; older reference removed |
| Preserve calculated prediction results | Existing real prepared/legacy round trips in complete focused suites |

Authorization/scope matrix: no public endpoint or authorization changes; tests
exercise internal storage and worker preparation only. Frontend checklist: not
applicable, no frontend changes. No ignored files are inspected or manually
edited.

Executed: 507 tests passed, 1,754 assertions, covering prepared inputs, game-owned
engine inputs, source repair priority and custom game predictions. JUnit artifact:
/tmp/diq-checkpoint-memory-recovery.xml. Production recovery uses canonical
urgent admission after normal deployment and retains the same reference build.

Per-file literal / expanded cases: prepared inputs 151 / 168; engine inputs 34 / 34; source repair priority 64 / 74; custom game predictions 138 / 231.

## Guarded abandoned-admission recovery

The existing reservation retained its uniqueness owner after execution stopped.
Normal admission now recovers only a running build with no claim and over three
minutes without committed progress, under the exact normal build execution lock
and a fresh locked database-row check. It retains all work, queues the same
build and releases only its obsolete uniqueness owner through Laravel before
normal dispatch. Redis reservations are neither removed nor edited.

Coverage: actual uniqueness lock release plus exact saved-work retention; active
execution-lock owner preserved; nine healthy/intentional-state variants; five
changed-row race variants. Combined focused checks: 523 passed, 1,793 assertions
(/tmp/diq-checkpoint-recovery-admission-final.xml). Prepared-input file now has
155 literal / 184 expanded cases; other per-file counts above are unchanged.
No telemetry dependency, public authorization change, schema or queue-config
change. This is recovery within the existing preparation abstraction.
