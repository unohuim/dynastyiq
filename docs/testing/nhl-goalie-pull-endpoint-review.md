# Goalie pull endpoint exposure

## Files changed

- `app/Services/NhlPbpEventNormalizer.php`
- `tests/Feature/NhlStrengthOnIceStatsTest.php`
- `docs/architecture/imports/NhlPbpEventNormalizer.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- This review.

## Minimum coverage matrix

Coverage denotes authored assertions, not executed test results.

| Requirement | Status | Test |
| --- | --- | --- |
| FLA–VGK-style shot before goalie pull retained in all-strength, unit-strength and player-strength summaries | COVERED | `retains the shot before a midperiod goalie pull in all strength and PK summaries` |
| Repeat calculations retain one shot and unchanged goalie TOI | COVERED | Same test |
| Defending goalie shot and following empty-net faceoff remain distinct | COVERED | `also retains a shot against an ending goalie while excluding the subsequent faceoff` |
| PHP audit normalizer mirrors SQL, for either home/away team independent of strength | COVERED | `uses source goalie presence at pull boundaries independently of team strength` (two cases) |
| Empty net, invalid/missing evidence, cross-period, wrong team, faceoff, shootout, zero exposure guards | COVERED | `does not extend a goalie endpoint without matching source presence` (nine cases) |

## Requirements checklist

1. Keep a linked attempt in its ending positive same-period goalie interval when provider situation code confirms that team's goalie presence — SATISFIED by code and authored assertions.
2. Preserve the distinct later empty-net event at the same clock — SATISFIED.
3. Keep PHP and SQL behavior aligned — SATISFIED.
4. Do not extend TOI, invent links, change penalty strength, rewrite provider evidence, or alter predictions — SATISFIED.
5. Preserve existing period-horn and stoppage rules — SATISFIED by targeted changes; existing regressions retained.
6. No migration, new endpoint, queue, dependency or production operation — SATISFIED.

## Endpoint × verb authorization/scope

No HTTP interfaces, permissions or tenancy changes. The existing game-scoped
normalizer affects stored derived facts and their audit; the previously authored
service → DB → HTTP event-inspector test remains in
`tests/Feature/NhlTierTwoFactHealthTest.php`. Existing endpoint authorization
coverage is unchanged. No new endpoint matrix applies.

## Frontend contract

Not applicable; no UI files changed.

## Per-file test count

`tests/Feature/NhlStrengthOnIceStatsTest.php`: 95 direct `it(...)` declarations.
Four added declarations include two parameterized tests (two and nine cases).
The suite retains its deterministic clock and existing service fixtures.

## Actual checks and human execution

Performed: source/diff review and `git diff --check`.
Not run: tests, lint, builds, CI, imports, production repairs or worker operations.

Human regression commands:

```sh
php artisan test tests/Feature/NhlStrengthOnIceStatsTest.php
php artisan test tests/Feature/NhlTierTwoFactHealthTest.php
```

After deployment, use the FLA–VGK card's confirmed **Repair** action to rebuild
the affected derived facts and refresh checks. This code change does not retry
the stopped repair or modify production data itself.
