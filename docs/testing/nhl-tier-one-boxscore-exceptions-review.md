# Tier One boxscore exception coverage

## Files changed

- `app/Services/NhlTierOneHealth.php`
- `tests/Feature/NhlTierOneHealthTest.php`
- `docs/architecture/imports/NhlTierOneSourceHealth.yaml`
- `docs/ARCHITECTURE_INVENTORY.md` (derived summary)
- `docs/testing/nhl-tier-one-boxscore-exceptions-review.md`

## Finalized minimum coverage matrix

COVERED means regression assertions authored, not tests executed.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Quick: 26 skater SOG + 1 goalie SOG = 27 | COVERED | `accepts the Quick and Stalock goalie shots in published team totals`, Quick dataset |
| Stalock: 27 skater SOG + 1 goalie SOG = 28 | COVERED | Same test, Stalock dataset |
| Hill: 38 saves + 1 shot-goal = 39 SA, plus 1 awarded non-shot goal = 2 GA | COVERED | `accepts Hills awarded non-shot goal without rewriting his official goalie totals` |
| Source-specific and whole-game checks agree | COVERED | `applies boxscore exceptions during a source-specific check as well as a full assessment` |
| Do not double-count supplied goalie SOG | COVERED | `does not count goalie SOG twice when already supplied in the boxscore` |
| Genuine team discrepancies still fail | COVERED | `retains a genuine team shot discrepancy after including a verified goalie shot` |
| Genuine goalie arithmetic discrepancies still fail | COVERED | `retains a genuine goalie arithmetic discrepancy after excluding an awarded non-shot goal`; existing `detects invalid goalie save arithmetic while retaining record coverage` |
| Settled same-game accepted proof required | COVERED | `does not use unsettled or wrong-game accepted snapshots to excuse either discrepancy`, missing/pending/removal/error/wrong-game/duplicate/missing-event datasets |
| Exact role, team, period, type, shot-type and active identity | COVERED | `does not excuse a goalie shot when its stored evidence disagrees with the accepted event`, six datasets |
| Non-shot goal must face the specific goalie from the opposing team | COVERED | `does not use another goalies or the wrong teams non-shot goal to repair save arithmetic` |
| Shootouts cannot excuse ordinary totals | COVERED | `does not use a shootout event as a goalie shot or an awarded normal-game goal` |
| Ordinary shot goals do not qualify | COVERED | `does not treat an ordinary shot goal as an awarded-goal exception` |
| Saved HTTP contract and unchanged raw stats | COVERED | First two regressions flow authorized POST assessment → worker-produced saved result → DB assertions → GET assertions; no provider/import dispatch |

## Numbered requirements checklist

1. Include verified goalie offensive shots in team reconciliation — SATISFIED in code and authored coverage.
2. Use existing canonical shot semantics for goals awarded without a shot — SATISFIED; normalizer unchanged.
3. Preserve unknown/conflicting proof and genuine validation failures — SATISFIED by negative regression cases.
4. Preserve official source rows, player identity and team ownership — SATISFIED; assessment remains read-only.
5. Keep existing source-specific checks compatible — SATISFIED by regression assertions.
6. Scope excludes migrations, prediction changes and production operations — SATISFIED by diff review. No migration required.
7. No test/CI/build execution — SATISFIED; execution remains with the human.

## Endpoint × verb authorization/scope matrix

No new endpoint, permission, scope or response field. NHL facts remain global
super-admin data, so organization/owner tenancy is not applicable.

| Endpoint | Guest | Ordinary member | Authorized/scope |
| --- | --- | --- | --- |
| GET `/admin/nhl-game-imports/sources` | `blocks guests from each source health endpoint` | `blocks ordinary members from each source health endpoint` | `accepts the Quick and Stalock goalie shots in published team totals`; `accepts Hills awarded non-shot goal without rewriting his official goalie totals` |
| POST `/admin/nhl-game-imports/sources/assess` | Same parameterized guest matrix | Same parameterized ordinary-member matrix | Same regression request → saved result → HTTP flows; `assesses only completed games in the selected season and game type` |
| POST `/admin/nhl-game-imports/sources/repair` (unchanged) | Same parameterized guest matrix | Same parameterized ordinary-member matrix | Existing explicit-confirmation and matching-assessment admission coverage retained; no new repair behavior |

Frontend component checklist: not applicable; no frontend files changed.

## Per-file count

`tests/Feature/NhlTierOneHealthTest.php`: 73 direct `it(...)` declarations, including
parameterized declarations which expand into additional cases. Exceeds 20.

## Checks actually run

Static source/diff inspection and `git diff --check` only. No tests, PHP lint,
build, migration, queue job, import or production data/cache write executed.

Human command, not executed by Codex:

```sh
php artisan test tests/Feature/NhlTierOneHealthTest.php
```

After deployment, the existing Repair action must be requested again for these
previously stopped repairs. A successful Tier One recheck permits the existing
summary/on-ice repair sequence; deployment alone does not rerun terminal repairs.
