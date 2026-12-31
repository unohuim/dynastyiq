# Historical correction prefix recovery

Approved outcome: a correction to a historical game must preserve unaffected
committed history and rebuild the affected suffix. This extends existing
prepared component storage; no new tables, migrations, engine equations, API
contracts, worker settings, timeouts or dependency changes.

The old reset restored only the initial history seed and deleted all own player,
global and allowance links. The prior contribution/fit-preservation fix did not
cover chronological prefix recovery. This change retains sealed page checkpoints
and removes that blanket deletion for ordered history corrections. Legacy deleted links are recovered separately through an explicit guarded
reconstruction, never by setting a counter or trusting an unsealed cursor.

A checkpoint manifest binds the model definition, compatible Train fit, complete
source-prefix identity/count, UTC clock/game tie-break and complete field restore
map. Its immutable field versions alias existing content parts. Unchanged fields
share links; payloads are not copied once per game. Source corrections select the
nearest verified page boundary strictly before the earliest old/new affected
game position. A page can contain a few games, so at most the bounded gap from
that page checkpoint also needs replay; unaffected earlier database rows stay
intact. Operational inputs remain unavailable until verified publication.

Compatible existing running checkpoints are anchored without restarting their
recorded prefix. Missing legacy resume proof is not invented: the established
seed fallback can reconstruct counters while retaining unaffected earlier rows.
A genuine change to Train fit or membership invalidates mathematically dependent
history; old-fit checkpoints are rejected. This does not promise that every
possible model/source change has only local effects.

## Testing acknowledgment and requirements

The canonical testing standards and architecture were read before authoring.
Tests inherit a frozen clock, in-memory SQLite, blocked stray HTTP and fake jobs.

| Requirement | Evidence |
| --- | --- |
| Change first/middle/last processed game | Three real preparation runs resume at the correct prefix |
| Preserve unaffected stored work | Earlier player/global/allowance/checkpoint link rows compared exactly, including IDs and content hashes |
| Preserve predictions | Prepared values and calculator outcomes match an independent clean chronological oracle |
| No extra full payload snapshots | Resume aliases reuse components; only the small manifest creates new payload |
| Strict source identity | Changed, pending, removed and late-added prefix sources rejected |
| Strict ownership | Other builds, changed definitions, stale drafts and incompatible fitted references rejected |
| Preserve ordering | Old and new timestamps, same-clock ID ordering and earliest of multiple corrections |
| Distinguish global mathematical changes | Train membership changes require the established compatible refit |
| Survive normal checkpoint cleanup | Old immutable field versions remain readable after current checkpoint replacement |
| Adopt an existing running draft | Matching legacy checkpoint anchored without reset |
| Race safety | Source change during a real page rolls back newly written recovery links |
| No fabricated recovery | Corrupt payloads and missing field versions raise explicit integrity errors |
| No replay for unread correction | Future unread summary change preserves the committed prefix |

Authorization/scope matrix: no endpoint or authorization changes; all added
methods are internal preparation storage/worker operations. Same-build ownership
and source staleness are tested. Frontend component checklist: not applicable;
no frontend files changed. Public predictions still read only prepared inputs.

## Checks run

Four complete focused suites passed: 551 tests, 1,884 assertions. They cover
prepared inputs, final Pregame engine inputs, source repair priority and the
custom game calculator. Artifact: /tmp/diq-history-prefix-verified-final.xml.

The new first/middle/last correction regression was also run against the original
service implementations, reproducing the old behavior (three failures). The
modified implementations were restored and the complete focused suites rerun.
Baseline artifact: /tmp/diq-history-prefix-old-behavior.xml.

Per-file literal/expanded cases: prepared inputs 165/212; final engine inputs
34/34; source repair priority 64/74; custom game predictions 138/231.

## Frozen history and approved recovery

Fitted Train references freeze their verified source membership and immutable
game-fact requests before history advances. Population pages pin their consumed
facts. Later repairs accumulate deferred game IDs while the existing snapshot
continues. Explicit correction-pass fixtures opt into historical refresh and
continue exercising all prefix-reconciliation cases above.

An approved recovery restores the existing build from its committed prefix to
the requested retained boundary, using the same calculator helpers and stored
game facts. Expected player/global/allowance payloads must already exist byte for
byte. Recovery reattaches those parts in batches under the existing job execution
fence and row transaction. Missing or corrupt expected content rolls back the
operation; no import, invented statistic, queue cancellation or alternative engine
is used. Equivalent corrected facts require comparison of all canonical fields.

| Requirement | Evidence |
| --- | --- |
| Defer history-only and fit corrections | Committed rows, fit and history counters survive both changes |
| Preserve verified data during live repairs | Pending repairs cannot replace frozen facts |
| Recover links and later accumulators | Real fixture reconstructs all adopted state without new source reads |
| Reject missing/corrupt retained content | No fabricated replacement content or links |
| Exclude concurrent deliveries | Recovery respects the normal execution fence |
| Preserve published lineage | Later repairs retain the reference and population |
| Protect population progress | Consumed post-Train games cannot rewind a population |

All four focused suites pass: **562 tests, 1,981 assertions**. Artifact:
`/tmp/diq-retained-history-recovery-suite.xml`. Per-file literal/expanded counts:
prepared inputs **173/223**; final engine inputs **34/34**; source repair priority
**64/74**; custom game calculator **138/231**. Authorization/scope matrix and
frontend checklist remain not applicable: no endpoint authorization or frontend
behavior changes. Admin summary fields remain in the existing protected read
pathway. Production application is separately authorized; local tests do not
certify production readiness.

Recovery materializes only missing or changed **unread** game facts beyond the
requested recovery boundary before freezing the remaining source snapshot.
A deterministic regression verifies that committed history does not get read
again while the one changed unread game is prepared exactly once.

A publication race during unread-fact preparation rolls back all recovery writes
and retains the previously committed build and component links.
