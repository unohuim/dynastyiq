# Season Rookie Leaders correction

Authored for human review. The prior production investigation found Cole Hutson
with 14 NHL games in 2025–26 and 38 in 2026–27, with 36 current points. The prospect filter
counted 52 career games and excluded him. Rookie Leaders now assesses the same
simplified DIQ threshold before the displayed season. Playing more games during
that season does not consume eligibility.

## Files changed

- app/Services/ProspectEligibilityService.php
- app/Services/NhlStatsDashboardPayload.php
- tests/Feature/ProspectEligibilityServiceTest.php
- tests/Feature/NhlStatsDashboardTest.php
- docs/architecture/imports/ProspectEligibility.yaml
- docs/architecture/stats/NhlStatsDashboard.yaml
- docs/architecture/stats/NhlStatsCacheRefresh.yaml
- docs/ARCHITECTURE_INVENTORY.md
- docs/ENUMS.md
- docs/testing/season-rookie-leaders-review.md

## Minimum coverage matrix

COVERED means authored regression coverage, not passing execution.

| Category | Coverage | Evidence |
| --- | --- | --- |
| A · Validation | COVERED | Invalid/nonconsecutive season inputs rejected; empty candidate set supported |
| B · Selection | COVERED | Prior 14/current 38, exact 25 vs 26 prior games, multi-season sum, future/non-NHL/playoff exclusion, displayed-season age, draft/DOB gates |
| C · Storage and flags | COVERED | Prospect flag unchanged; old cached list bypassed; Teams/player keys retained; old refresh keeps calculated facts |
| D · Payload | COVERED | Rookie identity and actual current GP/points retained; old prospect reporting still excludes 52 career games |
| E · HTTP | COVERED | Fixture inputs → stored season totals → prepared facts → public deferred GET asserts Cole and 38 GP/36 points |
| F · Background | COVERED | Paged and cold populations match; old publish checkpoint reruns eligibility only; existing 25-player page test retained |
| G · Frontend | N/A | No Vue, layout, interaction or client contract changes |

## Requirements

1. SATISFIED in code: season-report rookie selection is separate from drafting/prospect modes.
2. SATISFIED in code: career threshold uses only regular NHL games in earlier seasons.
3. SATISFIED in code: existing draft and age gates remain, anchored to the selected season year.
4. SATISFIED in code: positive-GP dashboard candidates establish current-season activity; legacy current-window activity is not required.
5. SATISFIED in code: both cold and paged Leaders use the same bulk method.
6. SATISFIED in code: version only Leaders cache; keep other caches and completed fact-page progress.
7. SATISFIED in code: existing prospect modes, flags and non-dashboard consumers remain unchanged.
8. SATISFIED in code: no schema, API permissions, UI design, prediction or production-data modifications.
9. UNSATISFIED execution: regressions and build have not been run; post-deployment displayed results remain unverified.

This preserves the existing simplified DIQ draft/age/GP policy. It does not claim
to implement every NHL Calder award condition or alter other prospect reports.

## Endpoint × verb × auth/scope

There are no new endpoints or authorization changes.

| Surface | Scope | Coverage |
| --- | --- | --- |
| GET /stats + stats-leaders deferred props | Public global NHL statistics | serves season rookie eligibility and actual totals through public deferred HTTP reads |
| Existing protected/private stats perspectives | Existing permissions retained | Existing NhlStatsDashboardTest permission/perspective tests unchanged |
| Eligibility service | Canonical candidate NHL IDs, selected season | Service regressions; no HTTP write or tenant-owned data introduced |

## Frontend checklist

Not applicable: existing Rookie Leaders tabs, rankings, fields and rendering are
unchanged. Only eligible player membership and internal cache compatibility change.

## Test count report

| File | Before | After | Added |
| --- | ---: | ---: | ---: |
| tests/Feature/ProspectEligibilityServiceTest.php |28|41|13|
| tests/Feature/NhlStatsDashboardTest.php |182|190|8|

21 new literal `it(...)` declarations; parameterized cases can expand at execution.
Both modified files exceed the minimum 20. The retained-rookie test was renamed to
reflect season eligibility; cache assertions now use the production cache-key method.

## Checks actually run

- PHP syntax checks passed for both services and both test files.
- `git diff --check` passed.
- No Pest, CI, build, migration, queue, import, scheduler, cache clearing or production write was run.

**INCOMPLETE: executable validation remains outstanding.** Human-run regressions:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/ProspectEligibilityServiceTest.php tests/Feature/NhlStatsDashboardTest.php
```

No migration is required. The normal source-triggered Leaders preparation writes
the versioned cache; a cold visit uses existing cache-miss behavior. For deliberate
prewarming, the existing operator command is available, but was not executed:

```sh
php artisan nhl:stats-cache --season=20262027
```

Web and long-lived workers must use the same release under existing deployment
rules. No worker restart or other production operation is authorized by this report.
