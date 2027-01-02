# Top Players sparse cursor repair

## Files changed

- app/Services/NhlDashboardPayload.php
- tests/Feature/NhlDashboardTest.php
- docs/architecture/ui/NhlDashboard.yaml
- docs/testing/top-player-sparse-cursor-review.md

## Minimum coverage matrix

COVERED means authored regression tests, not executed success.

| Category | Status | Evidence |
| --- | --- | --- |
| A: Validation | Unchanged | Existing date/window validation retained |
| B: Normalization | COVERED | Multi-player/multi-game fixture now asserts a dense deduplicated game list; sparse legacy cache normalized in place |
| C: Progress/storage | COVERED | Completed cursor, existing per-game cache and model identity retained; next page saved without reading completed source work; final-stage sparse checkpoint publishes |
| D/E: Read/payload | COVERED | Source fixture → repaired preparation checkpoint → HTTP ready status and actual sample GP |
| F: Queue | Unchanged | Existing unique asynchronous job admission and failure cooldown remain; no retry, cache reset or cancellation is manually performed |
| G: Frontend | Not applicable | No browser behavior or markup changes |

## Requirements checklist

1. SATISFIED in code: newly deduplicated game lists are dense positional arrays.
2. SATISFIED in code: legacy sparse work lists are normalized without changing their order, completed cursor or selected model.
3. SATISFIED in code: committed game-keyed pages remain intact and processing resumes at the next unfinished ordinal.
4. SATISFIED in code: sparse checkpoints already at final assembly publish their retained pages without restarting.
5. SATISFIED in code: cache version remains unchanged, so existing retained progress is reused; homepage reads still do no source preparation.
6. UNSATISFIED runtime validation: test suites, build and deployed recovery remain unverified. Only PHP syntax and diff whitespace checks were run.

## Endpoint × verb × auth/scope

No endpoint, permission or scope changes. GET / remains public global NHL facts; GET /dashboard retains authentication. Existing guest/authenticated/no-admin coverage is retained. The new sparse-checkpoint test reads repaired output via the public homepage. No tenant/private data is introduced.

## Frontend component checklist

Not applicable; no frontend files changed. Existing failed-build cooldown remains up to five minutes; a later ordinary request re-admits the retained build after cooldown. No operational cache clearing or forced queue retry is part of this change.

## Per-file test counts

- tests/Feature/NhlDashboardTest.php: 58 literal it declarations. Two new regressions cover legacy resume and final publication; the existing bounded-step test now includes two players per game, reproducing the deduplication gaps.
- Exceeds the required minimum of 20.

## Checks actually run

php -l app/Services/NhlDashboardPayload.php
php -l tests/Feature/NhlDashboardTest.php
git diff --check

No test suite, CI, build, migration, import, queue command, restart or production write was run.

Read-only diagnosis found a failed leaderboard job with Undefined array key 1 at the ordinal game lookup. unique() retained collection keys after duplicate player-game rows; the completed-game cursor assumed dense indexes. This is a deterministic list-shape bug, not missing NHL source evidence.

Human-run validation:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlDashboardTest.php
```

INCOMPLETE: executable and deployed verification remain unrun. No migration required.
