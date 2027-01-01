# Urgent Pregame source verification

This change fixes whole-game goal-report parsing, not prediction mathematics.
NHL GS rows labelled EV-EN, PP-EN and SH-EN retain their underlying EV, PP and
PK strength. An empty-net suffix also requires the stored goal to have no
opposing goalie according to both the event actor and physical situation code.
All existing whole-game scoring, plus/minus, roster and independent measured
ice-time requirements remain mandatory. No raw shift or unit exposure is moved.

The Tier Two processing version advances to 17 so the normal unchanged-evidence
guard recognizes the corrected verification code. No schema migration is needed.

CGY at VGK (2026020118) requires the existing explicit shift-conflict refresh:
current NHL shiftcharts and independent TV/TH reports agree on two seven-second
intervals that differ from the saved intervals. This does not require a new
normalization rule. The approved operation uses the existing per-game source
repair, followed by canonical derived rebuilding and independent checks.

## Testing acknowledgment

The repository testing acknowledgment was met before authoring: authoritative
docs first; deterministic Pest, strict types and PSR-12; no global state or live
provider calls; full changed test file retained in the repository; at least 20
literal tests per changed test file; endpoint/authorization matrices when
applicable; complete required coverage without partial test authoring. The
production source comparison is separate from deterministic automated tests.

## Coverage and requirements

| Requirement | Test coverage |
| --- | --- |
| Include the empty-net goal in whole-game evidence | Real saved TBL/COL source fixture verifies all nine goals and captures the disputed goal proof |
| Preserve measured ice time | Raw intervals identical before/after capture and canonical rebuilding |
| Preserve strength semantics | Recognized EV-EN, PP-EN, SH-EN labels normalize to EV, PP, PK |
| Reject unsupported evidence | Unknown label, missing goal, named goalie present, opposing goalie code present, wrong net empty |
| Preserve official arithmetic | Changed official goal and plus/minus totals prevent corroboration |
| Verify resulting output independently | Canonical unit construction, linking, capture and summation pass units and on-ice audits |
| Preserve earlier boundary corrections | Existing roster, penalty, endpoint and concurrent-repair suites exercised |

Requirements checklist: each row covered. No route, HTTP verb, tenant or
permission changes: authorization/scope matrix is not applicable. No frontend
changes: frontend component checklist is not applicable.

Changed test file: `tests/Feature/NhlEventRosterAttributionTest.php`, 78 literal
`it(...)` tests. The replay fixture retains saved source evidence; provider calls
are faked or mocked. Full test contents are in that file rather than snippets.

## Checks actually run

The initial seven-file run reported 923 passes and 27 failures. Repeating the
same existing tests against unchanged HEAD, excluding the newly added group,
reported 913 passes and the identical 27 failing test names and exception types.
Those failures include existing fixture constraints, final-class mocking and
older assertion expectations; they are not changed or hidden in this patch.
Baseline evidence: `/tmp/diq-urgent-source-baseline.xml`.
Patched comparison: `/tmp/diq-urgent-source-regressions.xml`.

The final focused run passed **623 tests, 1,182 assertions** across roster
attribution, repair concurrency, event exposure clocks, penalty timeline and
penalty roster exposure. The changed file contains **163 expanded cases**.
Artifact: `/tmp/diq-urgent-source-focused.xml`. PHP syntax checks passed for the
modified service and test file.

The first combined attempt hit the local default 128 MB PHP memory limit; the
recorded runs used `php -d memory_limit=1024M vendor/bin/pest --compact` with
the listed suites. No application or production memory setting was changed.
Production repair/publication must be verified independently after deployment.

The separate source-interpretation preservation suite also passed **175 tests,
10,726 assertions** (`/tmp/diq-source-interpretation-preservation.xml`). Together
with the final focused run, this is **798 passing tests, 11,908 assertions**.
