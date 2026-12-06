# Independent HTML boundary roster evidence

Files changed:

- `app/Services/VerifyNhlHtmlPlayByPlay.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/ENUMS.md`
- This report.

Read-only investigation of WPG–LAK (2022020120) established two legitimate
exact-second cases. Event 153 includes incoming Nate Schmidt (#88); Event 91
uses LAK's outgoing PK unit before incoming Sean Durzi (#50). The NHL HTML
event roster resolves this ordering; the shift clock alone cannot do so.

The existing HTML verifier now saves compact event metadata only for boundary
events. Canonical IDs resolve from the game's boxscore jerseys, independently
of saved links. Unique matching, full resolution, two-team membership and
recorded on-ice counts gate publication. Identity fingerprints bind the evidence
to the provider event, HTML report and jersey mapping. Bounded locked merges
preserve unrelated metadata and provider timestamps. Unmatched/ambiguous rows
lose prior confirmation; unavailable sources cannot support saved evidence.

The auditor uses valid stored evidence only at same-period raw-shift boundaries.
Interior conflicts, missing links and absent raw coverage still fail. Ordinary
health reads and audits make no provider calls. Neither statistical exposure
nor prediction formulas change. Existing Repair already invokes the verifier.

## Minimum coverage matrix

Coverage below is authored, not executed.

| Area | Status | Evidence |
| --- | --- | --- |
| A: Eligibility/validation | COVERED | Incomplete numerical roster, duplicate source/API matches, unresolved players and wrong team evidence are rejected |
| B: Normalization | COVERED | Independent canonical roster; outgoing-unit and incoming-unit selection |
| C: Persistence | COVERED | Version/digest/IDs; old confirmation cleared; provider metadata/timestamps retained |
| D/E: Action → DB → HTTP | COVERED | `publishes a source-confirmed boundary result through the checker action and saved HTTP inspector`: real verifier → authorized monitor PUT → worker → DB processed assertion → saved GET pass/no findings |
| F: Existing publication | COVERED | Existing monitor worker and prepared findings are used; no new routing |
| G: Frontend | N/A | No UI changes |
| Stale/foreign evidence | COVERED | Changed clock/provider/report/jersey mapping; unavailable source; foreign game/event; duplicate IDs |
| Real discrepancies | COVERED | Missing provider-selected link, extra contradictory link and interior raw disagreement still fail |
| On-ice summaries | COVERED | Existing summary builder followed by source verification and on-ice audit |
| Read-only audit | COVERED | HTTP request count cannot increase during audit |

## Requirements checklist

1. Retain source evidence independently of derived unit links: SATISFIED.
2. Admit only uniquely matched, complete, resolved two-team rosters: SATISFIED.
3. Reject stale or foreign event, source and identity evidence: SATISFIED.
4. Support both incoming and outgoing boundary participants: SATISFIED.
5. Preserve raw coverage, interior, missing-link, period and strength findings: SATISFIED.
6. Preserve provider data and statistical exposure: SATISFIED.
7. Publish via the existing authorized checker/read workflow: SATISFIED.
8. Keep audits/read endpoints free of provider calls and writes: SATISFIED.
9. Reuse existing metadata and source tables; no migration or queue changes: SATISFIED.

## Endpoint × verb authorization/scope

No routes, permissions or tenant rules change. Existing matrix cases retained:

| Endpoint | Guest | Ordinary member | Super-admin |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/facts` | `blocks guest fact reads` | `blocks non-admin fact reads` | `publishes a source-confirmed boundary result through the checker action and saved HTTP inspector` |
| PUT `/admin/nhl-game-imports/facts/monitor` | `blocks guest monitor writes` | `blocks non-admin monitor writes` | Same action-to-read case |

Global NHL facts have no organization ownership. Inventory isolation remains
covered by `rejects a season outside the shared inventory` and focused-game
inventory cases; new foreign game/event evidence cases exercise confirmation
scope. Existing cross-period and unknown-period tests remain unchanged.

Frontend component checklist: N/A.

## Per-file test count

`tests/Feature/NhlTierTwoFactHealthTest.php`: 153 `it(...)` declarations,
including 23 new regressions. Fixed time, fake queues and mocked NHL reports;
no external network calls or new global test helpers.

Actually performed: read-only review, test declaration counting and
`git diff --check`. Tests, lint, CI, migrations and production repair were
not run. No migration required.

Human-run checks:

```sh
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php tests/Feature/NhlGameValidationTest.php
```

After deployment, use the existing game Repair to capture the new event evidence
and publish fresh checks. Older evidence-free snapshots retain conservative
clock checks until processing captures the independent source roster.
