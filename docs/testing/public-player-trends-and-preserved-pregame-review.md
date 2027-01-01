# Public player trends and preserved Pregame tabs · PROP-003

Authored for human review. This increment adds saved opportunity trends beneath
Factors → Players and retains the pregame view when a game becomes live/final.
No production data, migration, scheduler, queue, bot or deployment was executed.

## Files changed / created

- app/Models/NhlGame.php
- app/Jobs/RefreshNhlPublicGamePageJob.php
- app/Services/NhlPublicGamePage.php
- app/Services/NhlPlayerPregameTrends.php
- database/migrations/2027_01_01_000004_add_public_pregame_snapshot_to_nhl_games.php
- resources/js/pages/Games/Show.vue
- resources/js/pages/Games/PlayerOpportunityTrends.vue
- resources/js/pages/Games/game-panels.js
- resources/js/pages/games.test.js
- tests/Feature/NhlPublicGamePageTest.php
- docs/architecture/ui/NhlPublicGamePage.yaml
- docs/architecture/stats/NhlPlayerPregameTrends.yaml
- docs/ARCHITECTURE_INVENTORY.md
- docs/DB_SCHEMA.md
- docs/ENUMS.md
- docs/UI_DESIGN.md
- docs/integrations/DIQ-API-Usage-Doc.md
- docs/planning/diq-props.md
- docs/testing/public-player-trends-and-preserved-pregame-review.md

## Minimum coverage matrix

COVERED means authored regression coverage; it does not claim passing execution.

| Category | State | Evidence |
| --- | --- | --- |
| A · Validation/scope | COVERED | Same game, canonical contributor and actual team; future/unfinished optional rows excluded; pinned archive revision mismatch stays unavailable |
| B · Normalization | COVERED | Existing saved metrics/quarter baselines; formatting seconds/percentages, zero versus missing, local team-game window selection |
| C · Persistence | COVERED | Four sections captured on the game; frozen after deadline/state transition; cache invalidation preserves saved values; generic game serialization excludes archive |
| D · Public payload | COVERED | Curated optional subset excludes source/worker/private fields; archived probabilities do not change actual scoreboard |
| E · HTTP reads | COVERED | Fixture source inputs → capture → game DB archive → live/final guest/member details GET; snapshot reads are write-free and never reconstruct absent history |
| F · Background | COVERED | Existing public preparation owns capture; optional completion queues presentation-only default variant; job uniqueness/queue identity checked; canonical prediction payload unchanged |
| G · Vue | COVERED | Additive tabs and retained selection, missing archive/feed states, window/detail controls, measured values and sample/deployment presentation |

## Requirements checklist

1. SATISFIED in authored code: add compact EV share, PP time/appearance and EV SOG/60 under existing player rows.
2. SATISFIED in authored code: default L10 with L5/L20 controls using saved data only.
3. SATISFIED in authored code: expandable baseline, exposure, actual appearance samples, strength rates and played partners/groups.
4. SATISFIED in authored code: keep forecast Train comparisons separate from descriptive opportunity baselines.
5. SATISFIED in authored code: retain Matchup, Lineups, Head-to-head and Factors during live/final; preserve selected tab.
6. SATISFIED in authored code: freeze public pregame sections independently of current live data, injuries, corrections and later predictions.
7. SATISFIED in authored code: no HTTP-triggered optional calculation or historical reconstruction; absence remains explicit.
8. SATISFIED in authored code: preserve numeric forecast scoring, mandatory Pregame ownership and partner prediction API behavior.
9. SATISFIED in authored code: existing background public worker captures before start with source/start/capture-order guards; optional completion never invokes expected-rate preparation.
10. UNSATISFIED runtime validation: Pest/Vitest, Vue compilation, migration execution and live verification remain unrun under repository execution rules.

## Endpoint × verb × authorization/scope

No new route, permission or HTTP mutation is introduced.

| Surface / actor | Scope / expected result | Test name |
| --- | --- | --- |
| GET /games/{id}/details?section=factors · guest | Saved live snapshot, matching game | keeps archived Factors available after the game becomes live |
| GET details?section=lineups · guest | Final pregame lineup retained | retains archived pregame lineups through the final stage |
| GET details?section=matchup/meetings · guest | Both final archived panels retained | retains archived matchup and meetings through the final stage |
| GET details?section=factors · member | Same public evidence | lets ordinary members read the preserved pregame view |
| GET details?section=factors with wrong revision | Explicit unavailable; no substitution | does not mix an explicitly pinned revision with another saved snapshot |
| GET details with another game's optional data | No cross-game/player/team attachment | keeps unrelated optional games out of the displayed trend; does not attach a player trend belonging to the other team |
| GET details for a missing archive | No write, rebuild or fabricated history | does not fabricate a historical snapshot when none was saved |
| GET /games/{id} · guest | Final scoreboard still actual | preserves pregame probabilities without replacing the final scoreboard |
| Existing lineup/starter mutations | Existing admin authorization unchanged; controls hidden on frozen panels | Existing game/controller authorization tests retained |

Sources, game rows and public snapshots are global NHL data. No tenant-owned
record or partner write endpoint is introduced.

## Frontend checklist

- [x] Existing Vue application shell and stage defaults retained.
- [x] Pregame tabs remain visible; live/final tabs add to them.
- [x] Mode transitions preserve current tab and separate pregame state from live detail replacement.
- [x] Missing live detail does not hide pregame navigation.
- [x] L5/L10/L20 controls never fetch or calculate statistics.
- [x] Expanded details identify team-game windows versus actual appearances.
- [x] Share deltas use percentage points; PP time uses a valid minute:second clock.
- [x] Null remains unavailable; known zero remains zero.
- [x] Accessible caret/disclosure state, inert collapse and reduced-motion classes retained.
- [x] Named played partners and their time remain descriptive, without player-strength/PP1 claims.
- [x] No new global JS state or notification/loading overlay.

## Per-file test declaration counts

| File | Before | After | Added |
| --- | ---: | ---: | ---: |
| tests/Feature/NhlPublicGamePageTest.php |138|163|25|
| resources/js/pages/games.test.js |159|186|27|

52 new literal it(...) declarations. Existing parameterized it.each declarations
are excluded consistently from this count. Both suites exceed 20. One old test
expecting pregame content to disappear at live transition now asserts retention.
The backend fixture now derives its start timestamp from its chosen game date.

## Verification actually performed

- PHP syntax checks passed for six touched/new PHP files.
- Node syntax checks passed for both Vue script blocks, game-panels.js and games.test.js.
- Static diff review and git diff --check passed.
- No tests, CI, production build or operational commands were run.

**INCOMPLETE: runtime validation remains outstanding.** Human-run checks:

```sh
php -d memory_limit=1024M vendor/bin/pest tests/Feature/NhlPublicGamePageTest.php tests/Feature/NhlPlayerPregameTrendsTest.php tests/Feature/NhlPlayerTrendFindingsTest.php
npx vitest run resources/js/pages/games.test.js
npm run build
```

## Required migration and rollout limits

**Migration required:**
`2027_01_01_000004_add_public_pregame_snapshot_to_nhl_games.php`.
The human must apply this before retained pregame snapshots are available:

```sh
php artisan migrate --path=database/migrations/2027_01_01_000004_add_public_pregame_snapshot_to_nhl_games.php
```

It adds one nullable JSON field and performs no historical backfill. Existing
background public preparation captures upcoming games; optional trend publication
can queue its presentation-only variant. Missing storage skips archival and
cannot block prediction inputs. No full Pregame rebuild is necessary.

The last committed snapshot before the scheduled start/live transition is
retained. Older games with no captured view display unavailable; the rollout
does not invent what visitors could have seen historically. These snapshots
survive disposable cache expiry but are bounded to 512 KiB per game and are
excluded from generic model serialization. Current corrected research-fact API
results can differ from the frozen website view; cutoff/revision identity stays
explicit. No source, scoring or private engine record is changed.
