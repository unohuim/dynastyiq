# Two-goalie lineup regression coverage

## Files changed

- `app/Services/NhlStartingGoalieSelector.php`
- `app/Services/NhlAnticipatedLineupPayload.php`
- `app/Services/NhlAnticipatedLineupImporter.php`
- `app/Services/NhlCustomGamePredictionInputs.php`
- `app/Services/NhlGamePredictionPayload.php`
- `app/Http/Controllers/NhlGamesController.php`
- `tests/Feature/NhlLineupGoaliePairTest.php`
- `tests/Feature/NhlPredictionLineupReadTest.php`
- `docs/architecture/imports/NhlAnticipatedLineups.yaml`
- `docs/integrations/DIQ-API-Usage-Doc.md`
- This coverage report.

## Minimum coverage matrix

Coverage below means test code is authored, not that execution has passed.
Tests, CI, linting and operational commands were not run. No migration is required.

| Category | Coverage | Evidence |
| --- | --- | --- |
| A: Validation | COVERED | `rejects an upcoming lineup when no second eligible goalie exists`; injured starter, team and authorization cases |
| B: Normalization | COVERED | `moves the old starter to backup when the listed backup starts`; replacement, GP, duplicate, scratch and extra-slot cases |
| C: Persistence | COVERED | `rejects a manual starter change with no eligible backup before saving a report`; original observation assertions in starter-change test |
| D: API contract | COVERED | `persists a partner submission and reads the same two goalies through HTTP` |
| E: HTTP reads | COVERED | `swaps the effective HTTP lineup after a manual starter update without rewriting evidence`; newer-provider-report test |
| F: Work admission | COVERED | `keeps active prediction protection on manual starter changes`; queue dispatch remains unchanged and is faked |
| G: Frontend | N/A | No frontend changes |

## Requirements checklist

1. SATISFIED in authored code: upcoming effective lineups resolve two distinct goalies or return a specific validation error.
2. SATISFIED in authored code: selected G2 becomes G1 and the former starter becomes backup.
3. SATISFIED in authored code: retain eligible explicitly supplied backup evidence before choosing another candidate.
4. SATISFIED in authored code: fallback GP uses strictly prior regular-season appearances with positive TOI; current season, previous season, then deterministic NHL ID ordering.
5. SATISFIED in authored code: canonical team membership, injury and scratch exclusions remain enforced.
6. SATISFIED in authored code: original observations and started/completed game participants are preserved.
7. SATISFIED in authored code: current lineup reads, manual responses, prediction participant snapshots and dressed rosters share pair resolution.
8. SATISFIED in authored code: rules and public API behavior are documented in their canonical locations.
9. SATISFIED in authored code: deterministic Pest regression coverage; external HTTP is prohibited, clock is fixed and queues are faked.

## Endpoint × verb authorization and scope

| Endpoint | Case | Test name |
| --- | --- | --- |
| POST `/games/{id}/starting-goalie` | Guest blocked | `blocks unauthenticated starter updates` |
| POST `/games/{id}/starting-goalie` | Non-admin blocked | `blocks starter updates by users without super admin permission` |
| POST `/games/{id}/starting-goalie` | Super admin allowed | `swaps the effective HTTP lineup after a manual starter update without rewriting evidence` |
| POST `/games/{id}/starting-goalie` | Team membership enforced | `rejects a super admin starter choice from another team` |
| POST `/api/nhl-lineups` | Guest blocked | `blocks unauthenticated partner lineup submissions` |
| POST `/api/nhl-lineups` | Missing write scope blocked | `blocks partner submissions without lineup write scope` |
| POST `/api/nhl-lineups` | Scoped partner allowed | `persists a partner submission and reads the same two goalies through HTTP` |
| POST `/api/nhl-lineups` | Game/team scope enforced | `rejects a partner lineup for a team not participating in this game` |
| GET `/api/nhl/lineups/{id}` | Guest blocked | `blocks unauthenticated partner lineup reads` |
| GET `/api/nhl/lineups/{id}` | Missing read scope blocked | `blocks partner lineup reads without stats read scope` |
| GET `/api/nhl/lineups/{id}` | Scoped partner allowed | `persists a partner submission and reads the same two goalies through HTTP` |

Organization/owner scoping is not applicable to these existing game-global routes.
No routes, permission requirements or organization boundaries are changed.
Frontend component checklist is not applicable.

## Per-file test counts

| File | Explicit `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlLineupGoaliePairTest.php` | 39 |
| `tests/Feature/NhlPredictionLineupReadTest.php` | 54 |

The existing read suite now supplies both goalies in its fixture and expects twenty
participants rather than nineteen. Test execution and human review remain outstanding.

Suggested human-run check:

```sh
php artisan test tests/Feature/NhlLineupGoaliePairTest.php tests/Feature/NhlPredictionLineupReadTest.php tests/Feature/NhlLineupSubmissionsApiTest.php tests/Feature/NhlManualLineupPredictionRefreshTest.php tests/Feature/NhlLineupInjurySafetyTest.php
```
