# NHL stoppage and period-horn exposure repair

## Files changed

- `app/Services/ConnectEventsToUnitShifts.php`
- `app/Services/NhlPbpEventNormalizer.php`
- `app/Services/SumNhlGameStrengthUnits.php`
- `tests/Feature/NhlStrengthOnIceStatsTest.php`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `docs/architecture/imports/NhlPenaltyTimeline.yaml`
- `docs/architecture/imports/NhlPbpEventNormalizer.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- This review.

## Minimum coverage matrix

Coverage below means authored assertions, not executed results.

| Requirement | Coverage | Test |
| --- | --- | --- |
| Horn shot retained by all-strength and strength-specific goalie summaries, with unchanged TOI | COVERED | `counts a linked second period horn shot in both goalie summary paths` |
| Strength fragment allocation and repeat-run stability | COVERED | `keeps a horn shot in the outgoing strength fragment without double counting on repeat` |
| PHP inspector/audit uses the same ending second as SQL | COVERED | `uses the same period ending second in the PHP audit normalizer` |
| Ordinary shots, cross-period evidence, shootouts and faceoffs retain existing rules | COVERED | Parameterized `does not move ordinary nonhorn shots or cross period attempts into prior goalie exposure` |
| CHI–CBJ-style expiry and new assessment at one timestamp retain ending participants | COVERED | `retains both ending teams at the CHI CBJ penalty expiry timestamp` |
| WSH–PHI-style goal then assessment retain participants, while event penalty state remains EV | COVERED | `retains ending players after the WSH PHI same clock power play goal` |
| Link action → database → authorized HTTP inspector shows ending participants, not replacements | COVERED | Same WSH–PHI test |
| Repeated linking does not duplicate records | COVERED | `does not add duplicate stoppage links when the connector is repeated` |
| Cross-period and incorrect preceding-strength guards remain | COVERED | `still rejects ending units from another period`; `still rejects an ending unit inconsistent with the prior penalty exposure` |
| Subsequent faceoffs use incoming exposure | COVERED | `keeps faceoffs on incoming rather than ending units` |

## Requirements checklist

1. Preserve a source-linked shot at the period horn without reducing official goalie totals — SATISFIED in code and authored regression assertions.
2. Preserve ending stoppage participation across same-clock goal termination or expiry — SATISFIED.
3. Keep penalty-state calculation, provider clocks, raw shifts and prediction formulas unchanged — SATISFIED.
4. Preserve duplicate, positive-interval and same-period guards — SATISFIED.
5. Share PHP and SQL period-horn handling — SATISFIED; strength fragments now expose their existing period field.
6. Keep changes game-local; no schema, dependency, queue or endpoint changes — SATISFIED. No migration required.
7. Deterministic Pest coverage with controlled clocks, fake bus and no live HTTP — SATISFIED in the authored suites.
8. Leave test execution and production repair execution to the human — SATISFIED.

## Endpoint × verb authorization/scope

No route, authorization, tenancy or request-contract changes. The existing
super-admin GET event inspector is exercised after linking in the WSH–PHI test;
its existing guest/permission coverage remains in `NhlTierTwoFactHealthTest.php`.
The changed services operate on a single supplied NHL game, not an organization.
No new endpoint matrix applies.

## Frontend component contract

Not applicable: no frontend files or UI behavior changed.

## Per-file test counts

- `tests/Feature/NhlStrengthOnIceStatsTest.php`: 91 direct `it(...)` declarations; four added, including a five-case dataset.
- `tests/Feature/NhlTierTwoFactHealthTest.php`: 159 direct `it(...)` declarations; six added.

## Checks and human commands

Performed: manual source/diff review and `git diff --check`.
Not performed: tests, lint, builds, CI, imports or production repairs.

Human test commands:

```sh
php artisan test tests/Feature/NhlStrengthOnIceStatsTest.php
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php
```

After deployment, the affected games still need their existing **Repair** action
to rebuild derived on-ice links/summaries and recheck saved findings. Pushing code
does not itself retry their stopped repairs or certify that the games now pass.
