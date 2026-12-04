# Pregame event evidence inspection

## Files changed

- `app/Http/Controllers/Admin/NhlTierTwoFactHealthController.php`
- `app/Services/NhlTierTwoFactAudit.php`
- `app/Services/NhlPbpEventNormalizer.php`
- `app/Services/SumNhlGameStrengthUnits.php`
- `app/Services/NhlPregameSourceRepairs.php`
- `routes/web.php`
- `resources/js/components/TierThreePregameHygiene.vue`
- `resources/js/admin/pregame-findings.js`
- `resources/js/components/TierTwoFactFindings.vue`
- `resources/js/pages/Admin/SatModels/Index.vue`
- `tests/Feature/NhlTierTwoFactHealthTest.php`
- `tests/Feature/NhlStrengthOnIceStatsTest.php`
- `tests/Unit/NhlEventExposureClockTest.php`
- `resources/js/admin/pregame-findings.test.js`
- `resources/js/components/TierTwoFactFindings.test.js`
- `resources/js/pages/Admin/SatModels/Index.test.js`
- `docs/UI_DESIGN.md`
- `docs/ENUMS.md`
- `docs/architecture/imports/NhlTierTwoFactHealth.yaml`
- `docs/architecture/imports/NhlGameDataImportServices.yaml`
- `docs/architecture/stats/NhlPregameHygiene.yaml`
- `docs/ARCHITECTURE_INVENTORY.md`
- `docs/testing/pregame-finding-navigation-coverage.md`
- `docs/testing/pregame-event-evidence-coverage.md`

## Minimum coverage matrix

These statuses describe authored coverage, not successful test execution.

| ID | Category | Test evidence | Status |
| --- | --- | --- | --- |
| A | Validation/auth/scope | `validates event evidence identities and dataset keys`; guest/member/out-of-scope tests below | COVERED |
| B | Interpretation | `compares event strength from each linked unit teams perspective`; `explains the preceding second used at an exact shift end`; `derives regular season overtime clocks using a five minute period` | COVERED |
| C | Persistence boundary | `reads exact event unit and raw shift evidence after a checker action without dispatching repairs` performs admin monitor action, asserts the stored control, runs the bounded checker and reads event evidence via HTTP without admitting repair | COVERED |
| D/E | Payload/HTTP read | Exact NHL event identity, game identity, event/unit clocks, canonical names, raw shifts, supporting goalie intervals, penalty timing, provider ordering, withdrawal and missing evidence | COVERED |
| F | Side effects | `shows that a corrected unit now agrees without rewriting the saved finding`; checker-action HTTP test asserts no dispatch during inspection | COVERED |
| G | Frontend state/DOM | Event click, pending state, exact scoped request, comparative evidence, original heading, return/focus, failed request/retry and late-response guards | COVERED |

### Compact diagnosis follow-up

| Behavior | Authored regression | Status |
| --- | --- | --- |
| Name older generic exposure findings without a broad audit | `names unmatched players for a legacy generic exposure blocker on explicit inspection`; `does not run legacy exposure lookup for ordinary focused findings` | COVERED |
| Preserve lookup scope and unknown/legitimate cases | `rejects exposure name lookups for games outside the shared inventory`; `requires a focused game for explicit exposure name lookup`; matching-exposure and penalty-shot exclusions | COVERED |
| Prevent full-period goalie shifts from expanding context | `does not expand event context to the full period of a linked goalie shift`; `uses a short event centered context when only goalies are linked` | COVERED |
| Explain a probable boundary cause only from matching stored timing | Same-team, exact endpoint, preceding-second and missing-clock frontend cases | COVERED |
| Compact named diagnosis and accessible optional evidence | `leads with affected player names and expected versus classified strength`; raw/full-timeline initial collapsed state and explicit disclosure cases | COVERED |
| Filter compact context without losing raw plays | `omits routine plays with unchanged manpower from compact context`; `includes recorded manpower changes in compact context` | COVERED |
| Keep drawer/event/back context coherent | `names legacy exposure findings and mirrors the selected event diagnosis in the drawer heading`; `supplies the named event diagnosis to the enclosing drawer` | COVERED |

### Exact player findings and shared goalie boundary decisions

| Behavior | Authored regression | Status |
| --- | --- | --- |
| Preserve scoped player/event/strength identity | `preserves selected player internal event NHL event and strength through blocker navigation`; individual diagnostic-example and legacy-ID helper cases | COVERED |
| Default to the actual player's unmatched attempts | `shows only the attempts related to the selected player exposure finding by default`; `requires an explicit all game issues action before showing unrelated events` | COVERED |
| Validate exact attempt relationships through HTTP | `returns the actual NHL event identity and strength behind an exposure finding`; explicit player/strength/internal-event scope cases; `records both event identities in newly prepared source diagnostics` | COVERED |
| Personal evidence without unit links | `retains the selected players raw evidence when their unit link is missing`; `restricts player event evidence to that players units and exposure` | COVERED |
| Shared temporal interpretation without changing event times | 24 deterministic cases in `NhlEventExposureClockTest.php`, plus inspector and persisted-summary cases | COVERED |
| Goal before penalty end versus subsequent same-clock faceoff | `keeps a penalty ending goal and the next same clock faceoff in their separate goalie strengths` | COVERED |
| No duplicate event counts or lost TOI | `counts a goalie goal once at an internal same strength fragment boundary`; existing continuous goalie EV/PP/PK exposure test; penalty-boundary persistence case | COVERED |
| No majority vote or silent source contradiction | Pure-helper contradictory-skater and recorded-manpower cases; audit confirmation remains unavailable without unique skater strength | COVERED |

## Requirements checklist

1. Clicked finding is the primary heading: SATISFIED — existing cross-tier flow test now asserts the heading before and after following a Tier One prerequisite.
2. Player name/game/date are prominent: SATISFIED — `puts the identified player and historical matchup immediately under the clicked blocker` exercises a canonical legacy player-ID message and authoritative focused identity lookup.
3. Individual events open their evidence: SATISFIED — `requests the exact NHL event and game inside the selected season`.
4. Compare event and linked unit strength/clock/participants: SATISFIED — backend perspective and boundary cases plus frontend adjacent strength/shift/raw-evidence tests.
5. Penalty evidence is understandable without inventing active status: SATISFIED — duration/expiry, earlier penalty/intervening goal, same-clock order and untimed-penalty tests. UI labels scheduled expiry as calculated.
6. Original finding and navigation survive inspection: SATISFIED — Back restores findings/focus; original issue persists even when current evidence now agrees.
7. Inspection remains read-only and scoped: SATISFIED — HTTP auth/scope matrix, no dispatch, no imports, no audit publication during event reads.
8. Missing or stale evidence is explicit: SATISFIED — unknown player/manpower/time, absent links/shifts, withdrawn event, current read timestamp and guarded late responses.
9. Compact view leads with affected names and expected/classified strength: SATISFIED — named-unit diagnosis, conditional boundary explanation and parent drawer-header coverage.
10. Raw evidence and ordinary plays are optional: SATISFIED — two collapsed accessible disclosures retain all current detail; context does not span full-period goalie shifts.
11. Selected player blockers stay isolated until Show all game issues: SATISFIED — exact-attempt HTTP/UI tests and explicit all-issues toggle.
12. Goalie summary building, checking and inspection share boundary semantics: SATISFIED — PHP helper, SQL-backed persisted-strength cases and inspector regression; no provider times or exposure durations change.

## Endpoint × verb authorization and scope

| Endpoint/verb | Guest denied | Ordinary member denied | Super-admin allowed | Inventory scope |
| --- | --- | --- | --- | --- |
| `GET /admin/nhl-game-imports/facts/event` | `blocks guest event evidence reads` | `blocks ordinary members from event evidence` | `reads exact event unit and raw shift evidence after a checker action without dispatching repairs` | `rejects event evidence outside the shared game inventory`; `rejects event evidence from a season outside the shared inventory`; `does not fetch a matching event id from a different game` |
| Focused facts GET with optional player identity | Existing `does not allow guests to read focused fact findings` | Existing `does not allow ordinary members to read focused fact findings` | `supplies canonical player identity and matchup above focused findings` | Existing `rejects same season focused fact games outside the shared inventory` |

Optional player/event/strength filters remain under those same route boundaries.
`rejects a player event pairing with no matching stored attempt` covers a false
player/event association; `resolves a legacy internal play id without treating it
as an NHL event number` intersects both identities without substituting an event.

NHL facts are global, not organization-owned. Existing super-admin, authentication
and lifecycle middleware are retained. No write endpoint or partner API changes.

## Frontend component checklist

- Exact game/season/event request only after clicking: COVERED.
- Pending state and scoped retry: COVERED.
- Recorded event clock/manpower and adjacent unit comparison: COVERED.
- Unit members/raw shifts and boundary/missing evidence: COVERED.
- Penalty timing/participants and calculated expiry label: COVERED.
- Current correction distinguished from original finding: COVERED.
- Return to findings with keyboard focus: COVERED.
- Late response ignored after return or scope change: COVERED.
- No repairs or other mutations on navigation: COVERED.
- Mocked networking, fixed fixture times and no added global application state: COVERED.
- Both detail disclosures have explicit expanded/controlled state, reduced-motion transitions and reset on a new event: COVERED.
- Boundary inference requires matching same-team timing evidence; unavailable comparison is distinct from agreement: COVERED.
- Exact-player view, explicit all-issues opt-in, scoped retry/back/focus and structured diagnostic identity propagation: COVERED.

## Per-file test count report

| Changed test file | `it(...)` declarations |
| --- | ---: |
| `tests/Feature/NhlTierTwoFactHealthTest.php` | 111 |
| `tests/Feature/NhlStrengthOnIceStatsTest.php` | 87 |
| `tests/Unit/NhlEventExposureClockTest.php` | 24 |
| `resources/js/admin/pregame-findings.test.js` | 28 |
| `resources/js/components/TierTwoFactFindings.test.js` | 78 |
| `resources/js/pages/Admin/SatModels/Index.test.js` | 194 |

No tests, CI, builds, migrations, queues, imports or production operations were
run. Whitespace was checked with `git diff --check`. No migration is required.

Human-run checks:

```bash
php artisan test tests/Unit/NhlEventExposureClockTest.php tests/Feature/NhlStrengthOnIceStatsTest.php tests/Feature/NhlTierTwoFactHealthTest.php
npx vitest run resources/js/admin/pregame-findings.test.js resources/js/components/TierTwoFactFindings.test.js resources/js/pages/Admin/SatModels/Index.test.js resources/js/components/TierThreePregameHygiene.test.js
```
