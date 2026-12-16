# Penalty roster admission and one-second expiry reconciliation

This change addresses repair #644 for STL–SJS (2023021221) and repair #646
for CBJ–VAN (2025020241). Coverage below describes authored assertions; no test
suite has been executed for this change.

## Files changed

- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/NhlHtmlPbpReportParser.php`
- `app/Services/NhlPenaltyTimeline.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `app/Services/VerifyNhlHtmlPlayByPlay.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `tests/Unit/NhlPenaltyTimelineTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/imports/NhlPenaltyTimeline.yaml`
- `docs/ENUMS.md`
- This review document.

## Minimum coverage matrix

| Behavior | Coverage | Test names |
| --- | --- | --- |
| Event 744 retains ending participants when API `1541` conflicts with the HTML replacement roster | COVERED | retains Kostin on event 744 when the NHL HTML replacement roster conflicts with API manpower |
| Duplicate report participants cannot override ending links or publish independent proof | COVERED | retains Kostin on event 744 when the NHL HTML replacement roster conflicts with API manpower (duplicate roster dataset) |
| Valid independently matched same-clock penalty rosters still work | COVERED, retained | links the outgoing penalized player rather than the replacement from another same-clock penalty; saves independent roster evidence for each uniquely identified fighting penalty |
| Corrected event links reach the authorized inspector | COVERED | shows the retained ending roster for event 744 through the authorized inspector |
| One-second terminal minor expiry supported by a faceoff and next play | COVERED | reconciles the CBJ VAN one second expiry using the settled faceoff and confirming play |
| Correction does not poison later PK attempts | COVERED | does not carry the rounded expiry disagreement into subsequent PK attempts |
| Missing or conflicting proof, larger gap, major, successive segment and unrelated confirmation team | COVERED | leaves insufficient or conflicting one second expiry evidence unconfirmed |
| Multiple near-expiry candidates remain unresolved | COVERED | does not choose between multiple near expiry penalty clocks |
| Unrelated uncertainty cannot be cleared by expiry tolerance | COVERED | preserves unrelated preexisting uncertainty rather than using expiry tolerance to clear it |
| Processing persists derived evidence and PK strength without rewriting provider data | COVERED | persists the supported CBJ VAN expiry adjustment and exposes its evidence through the game inspector |
| Unit building and linking use PK exposure despite equal skater counts and an empty net | COVERED | persists the supported CBJ VAN expiry adjustment and exposes its evidence through the game inspector |

## Requirements checklist

1. SATISFIED in code: linker penalty overrides require distinct, resolved game-time
   participants and the same roster-count policy as independent verification and auditing.
2. SATISFIED in code: inconsistent penalty HTML evidence retains ending-shift
   links and remains unavailable as independent confirmation.
3. SATISFIED in code: expiry reconciliation requires no earlier uncertainty,
   no queued penalties, one named terminal minor ending exactly one second later,
   both goalies present at the faceoff, distinct named faceoff participants, and
   valid event team identities.
4. SATISFIED in code: the resulting strength must match the faceoff and the
   immediately following eligible play in the same period within sixty seconds,
   without another active penalty expiry in between. Intervening assessments,
   goals, missing proof and multiple candidates do not qualify.
5. SATISFIED in code: the faceoff retains derived adjustment evidence. Raw provider
   times, situation codes and metadata are preserved; normal timeline construction
   stays read-only until its existing explicit persistence pathway is called.
6. SATISFIED in scope: no migrations, dependencies, prediction formulas, queue
   routing, worker configuration or production data changes.

## Endpoint × verb authorization/scope matrix

No routes or permission rules change. These are global NHL operational facts,
so tenant and owner scopes are not applicable. Existing authorization and
inventory-boundary tests remain in the modified feature suite.

| Endpoint / verb | Guest | Ordinary member | Super-admin | Game/season scope |
| --- | --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts/event` | blocks guest event evidence reads | blocks ordinary members from event evidence | shows the retained ending roster for event 744 through the authorized inspector; persists the supported CBJ VAN expiry adjustment and exposes its evidence through the game inspector | rejects event evidence outside the shared game inventory; rejects event evidence from a season outside the shared inventory |

## Frontend component checklist

Not applicable: no frontend files or interactive behavior changes.

## Per-file test counts

- `tests/Feature/NhlTierTwoFactHealthTest.php`: **169** direct `it(...)` declarations;
  three added tests, with two roster-admission dataset cases.
- `tests/Unit/NhlPenaltyTimelineTest.php`: **44** direct `it(...)` declarations;
  five added tests, including fourteen rejected-proof dataset cases.

## Verification actually performed

- Read-only comparison of saved repair checks and event evidence with the NHL
  JSON play-by-play and official HTML reports for both reported games.
- Manual review of reciprocal event matching, roster admission parity, bounded
  expiry reconciliation, unit exposure selection, metadata preservation and
  existing HTTP response paths.
- `git diff --check` and declaration counts using `rg`.

No tests, lint, builds, imports, queue operations, migrations or production writes
were run. Suggested human verification:

```sh
php artisan test tests/Unit/NhlPenaltyTimelineTest.php
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php
php artisan test tests/Feature/NhlGameValidationTest.php
php artisan test tests/Feature/NhlStrengthOnIceStatsTest.php
```

After deployment, the existing Repair actions for both games can rebuild their
affected facts and refresh the saved checks. This change does not itself rerun
repairs. No migration is required.
