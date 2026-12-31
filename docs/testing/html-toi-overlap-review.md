# HTML/TOI correction overlap review

Approved scope: prevent overlapping corrected skater exposure, preserve existing
source interpretations, add regression coverage, deploy, then rebuild and verify
LAK at SEA (`2023020473`) through the canonical one-game Tier 2 repair pathway.

## Evidence and behavior

The saved API shifts give Jacob Moverare exposure from P3 17:32 to 18:12. A
read-only preview of the current importer retains that row: his 17 shifts total
899 seconds, matching the official boxscore target. The official TV report instead
ends his preceding shift at 17:31 and omits that later interval. Neither raw source
was changed or declared universally correct by this fix.

The HTML/TV correction expanded a Doughty/Anderson defensive unit from P3 17:31 to
18:12 while another Doughty/Anderson/Moverare unit already covered 17:32–18:12.
That duplicated 40 seconds for Doughty and Anderson and excluded Moverare from
hit event 1629 at 18:07, contrary to the primary saved shift evidence.

`ConnectEventsToUnitShifts::hasConflictingCorrectionExposure()` now checks any
positive skater overlap, including matching-strength overlaps. A correction may
reuse its own natural key (same complete roster, type, start, game and team).
Another start/type/membership declines the entire correction before any group
writes. Touching endpoints and unrelated games/teams/players remain independent.
Original units and links remain when correction preflight fails. Existing source
review continues to expose report disagreements; no raw API event, shift, scoring
formula, quality predicate, timeout or queue routing is modified.

## Coverage matrix and requirements

| Requirement | Status | Test evidence |
| --- | --- | --- |
| Safe correction accepted; overlapping correction rejected | COVERED | `uses HTML TOI corrections only when they do not duplicate existing player exposure`, both datasets |
| No duplicated player TOI; repeated linking stays idempotent | COVERED | Overlapping dataset above runs the real strength summarizer and repeats public linking |
| Same-strength different starts/memberships/types; opposite strength | COVERED | `declines an HTML correction that would duplicate skater exposure`, six datasets |
| Validate every group before any correction writes | COVERED | Second-group conflict datasets compare all persisted units before/after |
| Exact natural-key replacement remains allowed | COVERED | `allows an HTML correction to replace its own natural key without duplicating time` |
| Touching endpoints / game and team isolation | COVERED | `ignores disjoint scope and touching endpoints when checking correction overlaps`, four datasets |
| Provider event preservation | COVERED | Rejected-correction datasets compare complete saved PBP rows; existing provider-preservation test retained |
| Penalty boundaries / unknown strength / repeated safe corrections | COVERED | Existing HTML exposure-correction cases remain green |
| Operational predictions remain saved-input readers | COVERED | Existing prepared-input and engine-input suites rerun |

Checklist: deterministic Pest/PSR-12/strict-types test file; fake provider HTTP;
no new shared state; public linking -> persisted units/links -> strength summary
checks. Existing positive TV fixture now has both a disjoint-player safe case and
an overlapping unsafe case; its former expectation allowed duplicate exposure.
No new HTTP endpoints, verbs, permissions or UI components: auth/scope matrix and
frontend checklist are not applicable to this change.

Modified test file: `tests/Feature/NhlGameValidationTest.php`, **173 literal
`it(...)` declarations** (dataset cases counted separately by Pest).

## Checks actually run

- Focused HTML correction/report regression: **30 passed, 82 assertions**.
- Saved prepared-input and engine-input suites: **171 passed, 510 assertions**.
- Wider game validation, strength and Tier 2 suites: **359 passed, 154 failed,
  1,070 assertions**. Unchanged connector loaded from `3aef3844` reproduces the
  **identical 154 failing test names**, with the changed/new cases excluded:
  **346 passed, 154 failed, 1,046 assertions**. JUnit names compared exactly.
  This wider suite is not claimed green. Isolated file runs also confirmed the
  same four validation, two strength and 148 Tier 2 failures. No unrelated test
  fixes were included.
- The first broad runner exceeded its default 128 MB reporting limit. It was
  rerun locally with a 512 MB process limit; no application memory setting changed.
- PHP syntax and Git whitespace checks pass; canonical architecture YAML parses.
- No full CI, frontend build or production test suite was run. No migration required.

Production repair and readiness observations are recorded below after deployment.
