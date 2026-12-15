# Goalie goals and same-clock penalty matching

This change corrects false source failures for goalie-scored goals and prevents
same-clock penalty rows from assigning another event's on-ice lineup. It does
not change prediction math, imported player totals, queue routing or schemas.

## Files changed

- `app/Services/NhlTierOneHealth.php`
- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/NhlHtmlPbpReportParser.php`
- `app/Services/VerifyNhlHtmlPlayByPlay.php`
- `tests/Feature/NhlTierOneHealthTest.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- This review document.

## Minimum coverage matrix

Coverage below means assertions authored, not passing test execution.

| Behavior | Coverage | Test names |
| --- | --- | --- |
| Goalie offensive goals supplement omitted goalie totals on either team | COVERED | includes a verified goalie goal when the official goalie row omits offensive goals |
| Saved source health reflects assessment without rewriting boxscores | COVERED | publishes the goalie goal assessment through the saved source inspector without changing player totals |
| Supplied goalie goals are not doubled | COVERED | counts an explicitly supplied goalie goal once rather than supplementing it twice |
| Genuine goal discrepancies remain failures | COVERED | keeps an unexplained goal difference after including the verified goalie goal |
| Shootout attempts and winner credit retain separate semantics | COVERED | does not count a shootout goalie attempt as a normal offensive goal; preserves the shootout winner credit exclusion alongside an offensive goalie goal |
| Pending, withdrawn, wrong-team and wrong-scorer proof cannot excuse goals | COVERED | rejects unverified goalie scoring evidence instead of hiding the team goal mismatch |
| Same-clock penalties use actor/team identity regardless of insertion/report order | COVERED | links the outgoing penalized player rather than the replacement from another same-clock penalty |
| Linking, independent confirmation and audit agree on each event's roster | COVERED | saves independent roster evidence for each uniquely identified fighting penalty |
| Duplicate HTML/API matches and unknown jersey identities remain unconfirmed | COVERED | retains ending-shift links and withholds confirmation for unresolved penalty identity |
| Conflicting period, clock, event type, team and actor cannot match | COVERED | rejects a penalty report row with a conflicting event or actor identity |
| Bench penalties cannot borrow a named-player penalty | COVERED | matches a bench penalty only to its own team without borrowing a named player |
| Penalized-player changes invalidate retained roster proof | COVERED | invalidates independent penalty roster proof when the penalized player changes |
| Processing action persists links which the authorized HTTP inspector reads | COVERED | shows the repaired penalty participants through the authorized event inspector |

## Requirements checklist

1. SATISFIED in code: add verified offensive goalie goals to team goal reconciliation.
2. SATISFIED in code: retain official supplied totals, accepted-snapshot guards,
   active-event manifest checks and shootout exclusions.
3. SATISFIED in code: match penalty report rows using period, normalized clock,
   type, team and game-time penalized-player jersey identity.
4. SATISFIED in code: both original populations must provide a unique match;
   consuming a row cannot make an ambiguous match appear unique.
5. SATISFIED in code: the linker and verifier use the same parser comparison;
   independent proof retains existing roster/manpower/source guards and binds
   the penalized-player identity in its fingerprint.
6. SATISFIED in scope: no production data, predictions, migrations, dependencies,
   worker allocations or job routing changed.

## Endpoint × verb authorization/scope matrix

No endpoint, authorization or scope rules changed. Existing tests are retained.

| Read/action | Guest | Ordinary member | Super-admin | Scope |
| --- | --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/sources` | blocks guests from each source health endpoint | blocks ordinary members from each source health endpoint | publishes the goalie goal assessment through the saved source inspector without changing player totals | rejects a same season focused source game outside the shared workspace inventory |
| POST `/admin/nhl-game-imports/sources/assess` | blocks guests from each source health endpoint | blocks ordinary members from each source health endpoint | publishes the goalie goal assessment through the saved source inspector without changing player totals | rejects invalid or nonconsecutive season and game type scope |
| GET `/admin/nhl-game-imports/facts/event` | blocks guest event evidence reads | blocks ordinary members from event evidence | shows the repaired penalty participants through the authorized event inspector | rejects event evidence outside the shared game inventory; rejects event evidence from a season outside the shared inventory |

These NHL facts are global operational data; tenant/owner scopes and partner API
authentication are not applicable. Existing repair authorization remains unchanged.

## Frontend component checklist

Not applicable: no JavaScript, Vue, CSS, layout or interactive UI changes.

## Per-file test counts

- `tests/Feature/NhlTierOneHealthTest.php`: 80 direct `it(...)` declarations;
  seven added declarations, including datasets for both teams and rejected proof.
- `tests/Feature/NhlTierTwoFactHealthTest.php`: 166 direct `it(...)` declarations;
  seven added declarations, including datasets for ambiguous identities.

## Verification actually performed

- Read-only comparison of the two reported games against stored production
  evidence and official NHL boxscore, play-by-play and HTML event rows.
- Manual review of the matching rules, reciprocal uniqueness, accepted goal
  evidence, retained official totals and existing HTTP response shapes.
- `git diff --check` and direct declaration counts using `rg`.

No tests, lint, builds, imports, queue actions, migrations or production writes
were run. Human verification commands:

```sh
php artisan test tests/Feature/NhlTierOneHealthTest.php
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php
php artisan test tests/Feature/NhlGameValidationTest.php
```

After deployment, use the existing Repair action for MIN–STL (2024020052) and
STL–SJS (2023021221) to refresh their checks and rebuild their affected facts.
This code change does not itself rerun either repair. No migration is required.
