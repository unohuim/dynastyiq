# Career milestone source readiness — January 2, 2027

Read-only production observation: **2027-01-02 17:24:14 UTC**. Scope: distinct
players listed as forwards, defense or goalies in saved current-lineup observations
for upcoming FUT/PRE games January 2–8. These are candidate participants; this
query does not certify every lineup's eligibility. No provider calls or production
writes were performed. The database transaction was explicitly READ ONLY with a
12-second statement timeout. Credential values were never printed.

## Existing evidence

`PlayerIdentityResolver::upsertNhlIdentity` already preserves the full imported
NHL landing payload in `player_external_identities.raw_payload`. All 646 candidates
had a linked NHL identity; 644 had career totals. Official regular-season career
counts and NHL season/team rows can be reconciled without importing earlier games.
The `stats` table is not the career authority: its importer defaults some absent
fields to zero and current-team metadata does not define historical team stints.
The raw source retains presence and the provider's actual season/team breakdown.

| Candidate group | Statistic | Reconciled source | Missing evidence |
| --- | --- | ---: | --- |
| 580 skaters | GP, goals, assists, points, SOG, PP points | 579 each | One missing career population |
| 580 skaters | Hits, blocks | 0 | Absent from this source for 579; one missing population |
| 66 goalies | GP, shutouts, saves | 65 each | One missing career population |
| 66 goalies | Wins | 61 | Four omit a required win field; one missing population |

197 candidates had multiple NHL team rows in at least one season. Summing their
actual stints reconciled with official career GP; these must not be confused with
an aggregate plus its components. Missing win fields are not inferred as zero.
Saves reconcile from shots faced minus goals against, independently per source row.
The implemented reconciler reproduced these counts against the saved audit sample.

## Precise first-release scope

Implement the supported career statistics above through the existing optional
milestone producer, storage, API, game-page target list and SAT HQ inspector.
Do not implement hits/blocks from partial recent history, all-time rankings,
franchise/country rankings or new provider ingestion. Those require their own
source contract and coverage work.

Source reconciliation is **not** a claim that every current Pregame career result
is publishable. The background producer must also establish a verified current-
season participant population and requested metric before cutoff. Imported
current-season aggregates are never added to independently counted current games.
Conflicting current populations/values stay unavailable; other valid statistics
and season milestones survive. The current-season boundary and relevant source
identity are retained in the saved assessment.

## Remaining data work

- Candidates missing official population evidence need a normal successful NHL
  player landing refresh; no special historical Pregame rebuild is needed.
- Four goalie win cases require explicit source values. The code does not fill
  them from another statistic or zero.
- Career hits/blocks require another authoritative historical source and explicit
  coverage design; deferred.
- Current-season source/fact verification uses the existing Tier 1/2 checks.
  Missing sources remain visible through existing milestone inspection.
- Existing scheduled Pregame admission prepares new upcoming cohorts. This change
  does not manually rerun production, backfill every historical target or certify
  that the new producer has already executed in production.
