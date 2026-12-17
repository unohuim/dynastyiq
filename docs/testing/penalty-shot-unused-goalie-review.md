# Penalty-shot assessment and unused-goalie source reconciliation

## Files changed

- `app/Services/NhlPbpEventNormalizer.php`
- `app/Services/BuildNhlShotAttemptFacts.php` (follow-up: use the shared classifier).
- `app/Services/ImportNhlShifts.php`
- `app/Services/NhlTierOneHealth.php`
- `tests/Unit/NhlImportPipelineFoundationTest.php`
- `tests/Feature/NhlTierOneHealthTest.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/architecture/stats/NhlShotAttemptFacts.yaml` (follow-up builder contract).
- `docs/ENUMS.md`
- This review.

## Minimum coverage matrix

Coverage below means authored assertions, not executed/passing tests.

| Requirement | Coverage | Evidence |
| --- | --- | --- |
| PS foul remains an ordinary linked penalty | COVERED | `keeps a PS foul distinct from the penalty shot it awards`; `audits ordinary unit links and penalty counts for the foul awarding a penalty shot` |
| Actual saved, scored and missed penalty-shot attempts remain recognized | COVERED | `retains marked penalty-shot attempts for each supported shot outcome`; `retains penalty-shot description evidence on actual attempts` |
| Non-attempt text/metadata cannot create an attempt | COVERED | `never treats non-attempt events as penalty shots even with misleading text or metadata` |
| Actual attempts still cannot have normal unit links | COVERED | `still rejects ordinary unit links on the actual penalty-shot attempt` |
| Explicit import → source evidence persistence → assessment action → saved HTTP read | COVERED | `imports report evidence and exposes the reconciliation through the saved health inspector` |
| Original one-second boxscore retained; no invented shift | COVERED | Same end-to-end test asserts both database contracts |
| Report unavailable, wrong name/sweater, actual report TOI or mismatching teammate TOI | COVERED | Named negative cases in `corroborated unused goalie appearances` |
| Skaters, longer appearances and goalies facing shots remain blocked | COVERED | Named negative cases in the same suite |
| Stored/raw PBP involvement, unsettled revision or incomplete manifest prevents reconciliation | COVERED | Named negative cases in the same suite |
| Real one-second intervals remain usable; malformed raw intervals remain failures | COVERED | `retains a genuine one-second goalie shift without applying the unused exception`; `does not excuse a goalie whose raw shift exists but is unusable` |
| Corrected sources and a correction during report retrieval invalidate proof | COVERED | Boxscore, PBP, interval and concurrent-report correction tests |
| Derived enrichment does not invalidate unchanged source evidence | COVERED | `preserves reconciliation through derived enrichment without source changes` |
| Later import cannot retain an earlier uncorroborated report | COVERED | `replaces old reconciliation evidence when a later report no longer corroborates it` |

## Requirements checklist

1. SATISFIED: Gate penalty-shot classification on actual shot outcome type.
2. SATISFIED: Preserve ordinary PS foul links and penalty counting.
3. SATISFIED: Corroborate the narrow unused-goalie contradiction with the official GS report and current saved sources.
4. SATISFIED: Preserve raw boxscores and never synthesize a shift interval.
5. SATISFIED: Health reads use saved evidence only; source changes invalidate it.
6. SATISFIED: Report/state/network uncertainty retains the existing source failure.
7. SATISFIED: Canonical rules and the admin evidence fields are documented.
8. SATISFIED: No migrations, new routes, authorization changes, partner payload changes or prediction-formula changes.
9. SATISFIED: No test, lint, build, import, queue, migration or worker commands executed by the agent.

## Endpoint × verb authorization and scope

No endpoints or authorization branches are added or changed.

| Existing endpoint/verb | Guest | Ordinary member | Super-admin | Scope |
| --- | --- | --- | --- | --- |
| `/admin/nhl-game-imports/sources` GET | `blocks guests from each source health endpoint` | `blocks ordinary members from each source health endpoint` | New saved-inspector end-to-end case above | `rejects a source focus outside the selected season`; `rejects a same season focused source game outside the shared workspace inventory` |
| `/admin/nhl-game-imports/sources/assess` POST | Same existing parameterized guest test | Same existing parameterized member test | New saved-inspector end-to-end case above | `rejects invalid or nonconsecutive season and game type scope`; `rejects workspace assessment admission outside the displayed season scope` |
| `/admin/nhl-game-imports/sources/repair` POST | Same existing parameterized guest test | Same existing parameterized member test | Existing repair suite retained | `rejects stale assessment identities and unrelated games` |

Organization/owner scope: not applicable to this existing global super-admin workspace.

## Frontend component checklist

Not applicable: no frontend files changed.

## Per-file test count

Counts are `it(...)` declarations, before dataset expansion.

- `tests/Unit/NhlImportPipelineFoundationTest.php`: 78.
- `tests/Feature/NhlTierOneHealthTest.php`: 101.
- `tests/Feature/NhlTierTwoFactHealthTest.php`: 171.

## Verification and next operational step

`git diff --check` passed. Tests, lint and builds were not run, as required by repository policy. Suggested human-run checks:

```sh
php artisan test tests/Unit/NhlImportPipelineFoundationTest.php tests/Feature/NhlTierOneHealthTest.php tests/Feature/NhlTierTwoFactHealthTest.php
```

No production writes were performed. After deployment, the existing Repair action can recheck/rebuild the two affected games. This push does not restart repairs, alter source data on production or certify that all remaining game findings pass.

## Follow-up: repair 654 recreating the PS assessment as a shot fact

The shot-fact builder retained a separate copy of the old classifier. It now
delegates to NhlPbpEventNormalizer, so the existing transactional replacement
removes the obsolete assessment fact rather than recreating it.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Remove stale assessment fact; preserve real saved/scored/missed attempt and raw foul; repeated rebuild stays stable | COVERED | `removes an obsolete PS foul fact while retaining the actual same-clock attempt` (three outcome cases) |
| Misleading attempt metadata cannot turn a foul into a shot | COVERED | `does not recreate a foul fact even when stale metadata labels it an attempt` |
| Ordinary shots retain their normal classification | COVERED | `retains ordinary shots alongside the genuine penalty-shot attempt` |
| Rebuilding one game cannot remove another game's facts | COVERED | `limits obsolete fact removal to the game being rebuilt` |

Follow-up requirements: SATISFIED in authored code/coverage. Endpoint × verb
authorization/scope and frontend checklists: not applicable to this follow-up;
no endpoint, permission or frontend changes. No schema or enum changes.
The test file still exceeds twenty it declarations. Tests remain unexecuted;
the only executed verification is `git diff --check`.
