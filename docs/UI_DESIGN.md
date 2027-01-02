Public Factors keeps preparation state separate from statistical evidence.
Queued/running preparation appears as one compact inline status; retain existing
content. Explicit Retry begins observation of the saved result without repeated
job admission. Observe only while Factors is selected, stop after the bounded
observation window, and explain that background work was not cancelled. Deferred
work states its saved-section/source-change reason. Frozen views have no retry.

Within existing Trending and Milestones, compact evidence counts and collapsed
caret disclosures identify affected player/team, statistic and human-readable
missing-evidence reason. Season and career evidence remain separate. Valid rows
stay visible alongside missing evidence. Comparison coverage counts unchanged
confirmed values without calling them trends or certifying other metrics.
No new layout, tabs or global overlay. A missing historical prediction context
explicitly belongs to that saved revision and cannot be filled by refreshing its
public view.

Public Factors distinguishes a failed saved-view preparation from data that has
not been prepared. Show a compact inline amber error, safe reason, failure time
and Retry saved view using the existing refresh action. Keep previous valid
trends/targets visible with their original prepared time when replacement fails.
Do not show a contradictory never-prepared message alongside an error. Successful
replacement clears the error. Frozen views have no operational retry controls.
No global overlay, new navigation or statistics recalculation on a page read.

Career milestones reuse the existing game-page target rows and explicitly say
career goals, appearances, shots or other supported count. Keep career availability
separate from completed season assessment; missing career evidence is not a
confirmed absence of targets. The existing admin milestone inspector shows the
saved official source time and prior-seasons + verified-current-season split,
with per-statistic unavailable reasons. Career hits/blocks are unavailable rather
than partial-history totals presented as complete careers. No new page or controls.

Factors keeps the saved expected score and contributor projections prominent. Add compact
revision-saved personal Last 10 G/GP, A/GP, PTS/GP, SOG/GP and PP time, with actual
GP. Preserve unknown values and place advanced comparisons in a default-collapsed
caret disclosure. Label descriptive history separately from model inputs.

Inside Factors, Trending and conditional Milestones are separate sections. Trending
uses the full validated game lineup including goalies, not only featured scorers.
Default to Last 10 team games, with Last 5/20 controls. Show a balanced compact
summary and Show all by category. Rows identify player/team, metric, baseline →
recent, signed change and actual GP. Evidence disclosures show the quarter baseline,
component samples, exposure, context cutoff and saved fact revision. Distinguish
numeric changes from improvement claims. Use percentage points for percentage
metrics. Missing comparisons do not mean unchanged performance.

Milestones lists nearby confirmed approaching targets with current total, target,
distance and source cutoff. Clearly distinguish last-season matching/passing from
best verified stored seasons. Hide assessed empty results; explicitly label absent
or incomplete preparation. New context has its own timestamp and does not explain
an older forecast. Preserve both sections in the saved pregame view after puck drop.
Keep rows compact at 350px and 420px; reuse the graphite game panel and calm,
reduced-motion caret disclosures without a new page layout or navigation tabs.

# UI_DESIGN.md - Canonical UI Direction & Constraints

Game-detail tabs accumulate by stage. Matchup, Lineups, Head-to-head and Factors
remain available during live/final stages; add the existing Summary, Boxscore,
Play-by-play, Game map and Game flow tabs when play begins. Preserve the selected
tab at transitions; new live/final visits still default to Summary. Pregame body
content stays separate from live statistics and identifies its saved capture time.
Show saved pregame probabilities/score inside these panels without changing the
live score header.
When the combined archive is missing, show independently saved pregame records
with that source label; only genuinely absent section details are unavailable.
Do not label missing historical injuries as no current injuries, or missing insight
context as no qualifying differences. Live-feed failure cannot hide
pregame navigation, and a frozen lineup has no management controls.

Factors → Players adds compact Opportunity trends beneath existing player rows,
without replacing the saved forecast's personal comparisons. Shared L5/L10/L20
controls default to L10 team games. Show baseline → recent EV share, PP time per
appearance and EV SOG/60; format time as minutes:seconds, shares as percentages
and their changes as percentage points. Positive/negative numeric direction uses
green/red with arrows and text, never a claim of betting value. Details use the
existing reduced-motion caret disclosure pattern and display quarter baseline,
actual appearance/exposure samples, strength SAT/SOG rates and named played
partners/groups with shared time. Missing source families stay unavailable. Keep
mobile rows compact, wrap values and avoid document-level horizontal scrolling.


Tier Three includes a compact default-collapsed optional player-trend disclosure,
separate from mandatory hygiene percentages and full-prediction-input timing.
Show upcoming game coverage, queued/partial/failed records and only matching
observed worker identities. Unknown telemetry remains unknown. Explicit Inspect
opens the existing context inspector on saved trend data; explicit per-game repair
queues only the extension. Show recent/baseline values, samples, percentage-point
changes and source-verification reasons with links to the relevant Tier Two game.
Played partners/units and leading-partner changes must not imply stronger players
or official PP1 assignments. Retained older payloads during replacement are labelled
as previous saved results. Reuse existing polling, accessible disclosures and toasts;
never add a prediction-blocking overlay or visit-triggered calculation.

The optional trend inspector places saved Player findings before the comparison
table. Identify the recent team-game window, display the saved description and
show actual recent/baseline appearances and exposure. Deployment findings point
to the existing played-partner and shared-time evidence below. Empty confirmed
findings and legacy descriptions not yet prepared have different messages.
Never calculate findings in the browser or imply significance, improved player
quality or betting likelihood from descriptive changes.

The same optional disclosure also shows separate story coverage for production,
goalies, streaks, availability, special teams and calendar evidence. Keep the
original usage coverage separate and match observed workers by record/generation.
The existing inspector adds compact per-player story categories with accessible
caret disclosures and reduced motion. Show samples, units, old/new roles and
explicit unknown calendar/scoring fields; source issues link to their actual
Tier 1 or Tier 2 game. A retained payload during replacement is labelled as
previous. Category **Assessed** does not imply every optional editorial field is
known. Do not add these percentages to mandatory Pregame completeness.

Pregame build timing stays inside the existing Pregame data card at SAT HQ,
with compact Build duration, Games complete and Time/game figures. A small
build selector offers recent shared-source runs; a default-collapsed Game
durations disclosure shows each matchup, stage, requested/completed times and
elapsed duration, with bounded pagination. Explicitly label historical context
only versus full pregame inputs. Explain included waits and the effective-average
denominator beside the figures. Provisional averages remain labelled; missing
older timing stays unavailable. Reuse quiet activity polling, preserve the
selected run and page, reject late responses after selection changes, and retain
last observations with an unavailable-update indication on network failure.
No page overhaul, new global state, loading overlay or visit-triggered rebuild.

Tier 3's Prediction inputs disclosure remains inside the existing Pregame card
and mobile accordion. Use compact model rows, explicit play/pause/retry/Test
actions, the shared toast provider and quiet existing polling. Reader mode
changes are deliberate controls, never automatic effects of loading or completing
work. Show unknown counts as unavailable; distinguish prepared presence, source
gaps and parity. Display executing workers only when Horizon observes the same
prepared build identity. Details use the existing reduced-motion disclosure
pattern and navigate source findings into the corresponding Tier 2 game.


The shared-roster page renders the selected team's saved roster and draft picks
immediately when owned picks exist. Normal visits do not call Fantrax or dispatch
refresh jobs; automated queue workers maintain the saved data. Keep
all roster/stat/contract-code reads bounded to the shared team and preserve the
existing table, tab, sort and accordion presentation. Source age or missing data
must not introduce a league-wide visit-triggered sync or a full-page loading gate.
The approved exception is a zero-pick Fantrax page entry: the app server refreshes
only the shared team roster and future picks before preparing the page. If that
refresh fails, keep saved content and show its generic inline error.

The public shared-roster page uses Vue/Inertia AppLayout with its standard desktop
header, scoreboard and mobile bottom navigation. It keeps locked-team read-only scope and
uses the Leagues graphite/navy palette with cyan accents, subtle borders and thin
divided rows. The whole shared-page shell canvas is graphite, including gutters
and navigation clearance; never leave the default light background behind dark cards.
Show one compact team/league identity header; omit the duplicate
legacy league hero on this public surface. Retain the existing avatar selection
and Stats/Cap navigation, with narrow focus-visible segmented controls. Scope
these changes to the shared page; authenticated league shells remain unchanged.
Both Stats and Cap views group tables into two independent accordions: Pro Roster
contains pro Skaters/Goalies and opens by default; Minor League contains minor
Skaters/Goalies and starts collapsed. Use native header buttons with named panels,
aria-expanded/aria-controls, a rotating plain caret and reduced-motion-aware
height/opacity transitions under UI_MOTION.md. Collapsed content is inert and
hidden after its close animation. Preserve sorts when switching tabs; every tab selection opens Pro Roster and
closes Minor League and Owned Draft Picks. Reset sorting for a different shared team.
Within those accordions, show separate Skaters and Goalies tables with the
league's configured category headings; points-only leagues show FPts. Desktop
identity columns include Player, status, Pos and Age (and Type for custom cap);
pro Cap Hit precedes categories. Minor tables omit Cap Hit and keep their basic stats. Age comes from the existing player accessor and stays
unavailable without a date of birth; it is identity context, not a scoring category.
Both pro tables show Cap Hit using the existing compact money presentation.
Use the saved fantasy salary for custom-cap leagues and the current-season NHL
contract cap hit otherwise; missing values stay unavailable.
Identify the season, regular-season totals, saved provider totals when present,
and NHL scouting totals distinctly. Missing values remain em dashes, including
players without current-season history. Owned Draft Picks is a section above
Players, with no public Draft Picks tab; use wrapping compact pick chips grouped
by recorded year/draft and round,
with original team only when recorded. Fantrax future inventory shows saved year,
round and original team without made-up slot numbers, independently of a finished
draft event. Minor League follows Goalies with separate
Skaters and Goalies tables. Minor skaters show GP, G, A, PTS and PIM; minor goalies
show W, L, SV, GP, GAA and SV% in that order. Preserve decimal goalie rates, showing
two decimals for GAA and three for SV%. Neither minor table includes SOG or Cap Hit.
These basic columns apply regardless of fantasy scoring format, alongside the
recorded league/team. Minor-roster players appear only in their minor table; keep
separate league/team stat rows rather than mixing their totals. Preserve the same
slot, position, utility and bench ordering as the ordinary Teams roster within
each section. Use one compact sortable table on mobile and desktop, with smaller
type and cell spacing below md. Keep the player column sticky and wrap identity
and team labels within it. Any horizontal overflow stays inside the table's
keyboard-focusable scroll region, never the page. Age and pro Cap Hit precede
categories on both viewports; minor tables omit Cap Hit.
Desktop and mobile share the same source rows and value formatting, including
unknown values, money and goalie decimals. Keep cap access and existing token access
rules; expose neither other-team navigation nor editing or draft actions.
Initialize Cap with the supplied shared team so opening an already hydrated page
shows its contracts immediately. Reuse existing cap calculations in a read-only
sheet. Preserve the earlier compact Cap design: avatar/initials and NHL team,
free-agent status, position, age, optional custom contract type, and small boxed
yearly cap amounts. Stats retain plain-text values in their previous colours: cyan for the pro Cap Hit
context column and slate for statistics, without white backgrounds, rings or
badges. Boxed contract/projection/expiry values belong only to Cap.
Stats and Cap use the same compact table layout, under identical Pro Roster and Minor
League accordions with separate skater/goalie groups. Only the data columns change.
Retain avatar/initials, team and source labels, status, position, age and optional
custom contract type in both modes. Preserve the current per-group player order across tabs; reset disclosures to
Pro Roster open and Minor League and Owned Draft Picks closed. Use existing expiry helpers: RFA boxes use
indigo-50/indigo-700/indigo-200; UFA boxes use emerald-50/emerald-700/emerald-200.
Paid seasons and saved projections take priority; unknown status stays blank.
Omit the entire Cap space/summary/limit strip in this public view. Existing
financial calculations, authenticated cap preferences and management controls
remain unchanged. Public saved projections are labelled and read-only.
Owned Draft Picks stays above the players as an initially collapsed accordion,
available in both modes. Pro Roster opens initially and Minor League starts closed.
Preferred share links use `/public/r/{shortcode}`; existing
`/shared/rosters/{token}` links keep working. Both render the same saved roster
through the same AppLayout. Commissioner Copy Link prefers the short alias
without changing private/public controls, expiry, revocation or `/leagues`.
Column headings are the sort controls on both viewports. Show a plain ↑
or ↓ only beside the active column heading, without a badge, background or
unsorted-direction icon. Do not add sort dropdowns or separate direction buttons.
Default to Roster order, with a small text reset action after sorting. Sorting is local, independent per section,
stable on ties, and keeps unavailable numeric values last in either direction.
Stats/Cap tabs support keyboard arrows, Home and End. No extra roster request,
provider call or editing control is required to open Cap or sort.
Every explicit Stats or Cap click, including the active tab, starts or restarts a
render-driven AppLoadingOverlay. The reusable Vue component teleports to body, dims the
entire app with a slate backdrop and blur, and centers a cyan animated spinner
and polite loading label above the header, content and bottom navigation.
Reduced motion disables spinner rotation. Do not add a second header spinner or
cell skeletons. Keep the roster rendered underneath and expose aria-busy on the
panel. On every selection, open Pro Roster and close Minor League and Owned Draft
Picks; retain sorting. Show and paint the overlay before updating the roster, then wait for Vue rendering
and a browser paint opportunity before dismissing it. Never use a fixed timeout
as a readiness signal. Cancel pending animation frames and obsolete selections
on shared-team change or unmount. Initial saved rendering remains immediate. This explicit-action
feedback never fetches data or applies to background updates. Other pages may
reuse AppLoadingOverlay with controlled active and label props, without global
state or work initiated by the component.

The `/communities` index uses the standard Vue/Inertia AppLayout, including its
existing desktop and mobile navigation. Community controls and league panels are
Vue components, retaining existing scoped actions and permissions. Home is the
default tab; Notifications follows Connections and manages saved report configurations.
Do not embed legacy Blade/Alpine panels or executable HTML responses
inside the migrated workspace. Use the app shell's shared toast provider.
Use `docs/designs/communities-notifications-reference.png` as the visual authority
for the Communities workspace: near-black navy background, cyan accents, a 300px
desktop community selector, thin sidebar divider, shield-framed initials,
arena identity banner, outlined Settings and underlined tabs. Do not duplicate
league navigation in the sidebar; the Leagues tab supplies it. The default is dark;
the retained local theme toggle changes workspace, panels, controls and dialogs
together. Preserve the real community identity, counts, Home as the default tab,
and Home panel groups: Members, Drafting, Syncs, League Overview and Integrations.
Use only the arena region of the reference as decorative banner artwork; sample
names, records, menus and numbers in the image must never become live data.
Keep the existing AppLayout navigation and scoreboard. The five community tabs
come first below the scoreboard, before the community selector and identity
header. All five fit together on mobile, retaining the Notifications label.
Use `docs/designs/communities-mobile-reference.png` as additional mobile inspiration:
a compact name/shield/settings row, no large mobile arena banner or description,
and one narrow Members / Leagues / Connections count strip. For multiple
communities, the name becomes a thin native selector using supplied community
URLs. The desktop community selector remains available. Home first shows linked
services and up to three real saved notification configurations with direct
actions and access to the full Notifications tab. Linked services are not a
certification that the remote provider is healthy. Show draft activity when
available; preserve the existing detailed overview panels on desktop. Home and
Notifications reuse one mounted inventory component and the existing authorized
endpoint; neither loading nor changing tabs admits delivery work.
Notifications uses compact divided mobile rows with wrapped details and no
horizontal page scrolling.
Notifications uses a flat, thin-row desktop inventory with report-category icons,
Report / Window and Filters / Schedule / Destination columns, a search icon,
delivery-method filter and cyan Create notification action. Create/Edit
opens an accessible right-side slide-over with a fixed header/footer and a
scrolling form; transitions respect reduced motion. Report-compatible filters,
local time, timezone and delivery method stay visible in summaries. Discord
server/channel controls and summaries apply only to DIQ Bot. Webhook mode hides
those fields and selects a saved receiving URL destination. Webhook creation is
inline, and Save Webhook enables when name and receiving URL are entered;
only pending writes disable an otherwise populated form. It uses the same named HTTPS receiving
URL pattern as /admin/webhooks, with community ownership. Show a concise notice
that Play sends now while scheduled delivery remains inactive. Row actions are
icon-only: Gear for Edit, overlapping Copy for Duplicate, Trash for Delete and
Play for Send now. All four action icons remain directly visible on desktop,
mobile and the Home overview; do not put them in an overflow menu. Provide
hover/focus helpers and accessible labels, with distinct helper IDs per view. Active sends replace Play with a fixed-size spinner, without
moving rows; success requires remote confirmation and errors use existing toasts.
Explicit saves
reuse shell toasts, retain values on errors, and never replace the surrounding
community layout or refresh it in the background.

Game and event findings offer one confirmed Repair action. The system checks
prerequisites and chooses source refresh or derived-fact rebuilding; do not ask
the operator to choose between Re-import and Rebuild. Keep progress in the shared
Game Repairs section while the operator investigates other findings. Each unresolved
Game Repairs card also offers a compact Repair button beside its failed-check
links, with a second-click confirmation. Disable it while that game has active
repair work; passed history has no Repair button. Use that card's game and season,
without borrowing another drawer's player, event or finding context. Show the
selected source/fact actions and their separate verification results. Unsupported
or unchanged problems retain actionable findings and cannot display success.

The Pregame grid has exactly three normal-width peers: Tier 1 – External Ingestion,
Tier 2 – Summarized Facts, and Tier 3 – Pregame Hygiene. Tier 3 replaces the three
visible Calculation inputs, Calculated values and Stored pregame boxes while
preserving the existing stored-data headline and compatible diagnostic layers.
Above the data-health header, show a compact graphite Workers panel for shared
queue capacity. Distinguish Horizon-reported total processes, observed Busy and
Idle processes, Unobserved capacity and paused supervisors. List actual host/PID,
assigned queues, job/task, tier when known, game/date, saved progress and elapsed
execution time. Offer local All/Busy/Idle filtering. Queue cards show their own
capacity and ready/delayed/reserved counts; no implied capacity transfer between
queues and no reserved-job execution claim. An explicitly bounded Pregame repair
task sample names waiting prerequisites and zero allocations and opens the existing
task inspector. Keep actual workers separate from configured task slots. Unknown
telemetry displays unavailable metrics and retains prior rows as Last observed.
Reuse quiet polling, preserve mounted rows and mobile/desktop layout, and add no
worker operations or automatic repair actions to this read-only panel.
When a finding's drawer reports that saved source checks pass, keep a compact
Tier 3 calculation card in that same drawer. Show Ready, Queued, Running, Failed,
Completed, Paused or Unavailable, the actual working count, task counts and saved
reference progress when known. Offer Recalculate pregame only when eligible;
disable it during admission and show user-action errors inline. Retain this card
and its last checkpoint during quiet polling failures. Never equate passed
prerequisites with finished calculations or remove the drawer during refresh.

Inside Tier 3, use compact collapsed Skaters, Teams, Goalies, League averages,
Rankings & comparisons and Travel & rest cards. Reuse Tier 1's density, Play/Pause,
health strip, quiet updates and mobile square/flush disclosure treatment. Label
the third header metric Blockers instead of the statistical value-check population.
Blockers and Errors are separate clickable counts: the first click opens the
matching saved findings inside the area, without navigating or dumping all task
messages by default. Error percentages retain their metric-check denominator.
The blocker count is the larger known unresolved-task total or deduplicated saved
source-blocker sample count; bounded examples must not imply an exhaustive list.
Keep all activity inside expanded details.
Expanded areas show editable allocations, actual started worker identity, metric
families, window and strength filters, error/unconfirmed/source-blocked counts and
bounded specific game/player samples. Family disclosures use standard accessible
motion. Preserve filters and expansion during refresh. Show incomplete assessment
population explicitly; global percentages stay unavailable until its full pass,
while metric cards describe assessed checks. Unsupported values say builder support
is required and offer no misleading rebuild. Pilot repairs require a second explicit
confirmation and the published timestamp; supplemental data identifies its source
maintenance owner. Play all uses a twelve-slot starting allocation across existing
workers; it does not provision workers. Pause all sets allocations to zero. Keep
the legacy-maintenance state as a compact Waiting indicator and all underlying
source/prediction paths. The Tier 3 overview shows Complete %, Confirmed %,
Errors %, checked/eligible games, worker count and an actionable participant-issue
count. Use the individual rows' small typography and colours. Remove explanatory
paragraphs and the Tier 3 subtitle; retain unknown numbers as em dashes instead of
inventing percentages during assessment. Detailed findings remain inside rows.

Selecting an individual finding expands and highlights its owning Tier 2 dataset
and opens that game's saved findings. Use the actual historical source game when
recorded. Tier 2 prerequisite findings link to their exact Tier 1 source and game.
Preserve a clickable finding trail back to the original Tier 3 area; opening or
returning through that trail performs no imports or repairs. Unknown ownership
offers dataset selection rather than guessing. Plain calculation errors retain
their existing Tier 3 repair action. Unknown/unassessed target games stay explicit,
never silently replaced with another game or season. Operator scope changes clear
the old trail. Existing repair confirmations and authorization remain mandatory.

Finding inspection puts the clicked explanation first in the drawer heading,
with the identified player, historical matchup, date and NHL game ID immediately
below it. A legacy generic exposure finding can explicitly resolve its affected
players from that game's current stored shot/exposure records; show all resolved
names or the absence of a current unmatched exposure, not a guessed player.
Dataset labels and navigation are secondary.
Player-exposure navigation defaults to the selected player's conflicting attempts,
with name, period/clock, strength and specific event links. Preserve explicit event
and strength filters when recorded. Clicking one compares that player's stored
shot strength, strength exposure, raw shifts and relevant linked units; retain
personal evidence even when their unit links are missing. Other game-wide audit
findings appear only after an explicit Show all game issues action, clearly labelled
as including other players. Back restores the selected-player view and focus.
No current matching attempt is an explicit empty state, never a different player's
finding. Single-game repair remains separately confirmed and game-scoped.
For event findings, open an evidence view inside the same drawer and preserve a Back to findings action
with keyboard focus restoration. On event selection, lead the drawer with a short
current-disagreement title and the affected players by name, expected strength
and classified strength. A probable boundary explanation is allowed only when the
stored same-team skater interval agrees at the preceding second, ends exactly at
the event and the conflicting goalie classification uses that exact event second.
Label this explanation as likely. Inspection uses the shared canonical boundary
decision; it does not rewrite saved summaries or mark a stale finding repaired.
Show the recorded event clock, manpower and
participants beside every linked unit's players, team-perspective strength,
and the reconstructed penalty strength as a separately labelled value. Mark
uncertain penalty evidence as needing review; never imply that equal skater counts
or a completed build verify penalty strength. Retain
interval and individual raw shifts. Highlight disagreements, duplicate links,
outside-interval events and exact-end boundary interpretation. Include surrounding
plays and overlapping scheduled penalties with their clocks, participants and
durations. Default context shows penalties, goals and recorded manpower changes;
ordinary plays stay inside a collapsed All surrounding plays disclosure. Keep raw
IDs, timestamps, shifts and agreeing units inside a separate collapsed Raw evidence
disclosure. Both use accessible disclosure motion. Event context is bounded by
linked skater intervals or the event time; full-period goalie shifts never widen
the timeline to an entire period. Label scheduled penalty expiry as calculated, not confirmed active
manpower. Evidence is loaded only on selection, identifies its read timestamp,
and may show a correction newer than the saved finding. Missing evidence stays
explicit; selection never changes data or starts repair work. Late responses cannot
replace a different scope or a dismissed inspection.

The SAT Models registry keeps Predict → Run Season Games accessible without
performing a Test-season readiness scan while rendering or refreshing model rows.
The explicitly opened Season Games workflow displays prerequisites and retains
server-side run admission. A menu link does not certify that the model is ready.

On mobile (below 640px), every top-level Pregame health layer is an independent,
initially collapsed accordion. Its compact header retains the layer name, current
status, Complete %, Confirmed % and Errors %. Keep source/fact controls, individual
items, descriptions and detailed findings inside the disclosure. Completeness uses
the recorded game population; Tier 1/2 confirmation and error rates use all required
source/fact checks, including unchecked games in their denominator. Never invent
quality percentages for layers that do not record quality checks; show an em dash.
Preserve each disclosure through quiet refreshes. Use accessible controls, inert
collapsed content, standard height/opacity/caret motion and reduced-motion support.
Desktop keeps all layers expanded with the existing headings and contents; moving
between viewports preserves the user's mobile disclosure choices.

The Pregame health grid includes a new peer **Tier 2 – Summarized Facts** directly
after Tier 1, at the same normal card width. Tier 3 combines the downstream
pregame checks in one peer. Tier 2 lists Shot-attempt
facts, Game summaries, Strength / on-ice summaries, and Shift units & event links.
Reuse Tier 1's compact collapsed headers, metrics, icons, progress bar, independent
Play/Pause, mobile square/flush treatment, 6px season-label inset and disclosure
scroll restoration. Checking context stays under the title; nothing is inserted
below the progress bar in a collapsed item. Show Complete %, Confirmed %, Errors %
and game counts. Expanded seasons remain newest first, with no season controls.
Fact descriptions identify the stored dataset; IPP remains a stored on-ice statistic
whose value is verified, not a separate source or standalone health dataset.
Inspection uses the existing slide-over with season and findings filters, bounded
game evidence, clear Tier 1 blockers and a confirmed targeted rebuild action.
Explain what failed and which prerequisite/action addresses it. Keep ambiguous
evidence unconfirmed and avoid a rebuild button when no supported repair can
establish it. Missing schema shows a migration-required explanation and disables
controls. Existing content remains visible during quiet partial updates; active
Tier 2 work uses the existing five-second workspace polling cadence. The existing
desktop/mobile app shell and prediction/model workflows stay unchanged.

Game Imports includes peer Imports and Sources sections inside its existing Vue
admin shell. Sources is model-independent Tier 1 ingestion health. Keep existing
import controls in place. The compact graphite source table shows saved coverage
percentage and numerator/denominator, missing/partial games and dates, separate
quality pass/fail/unchecked counts, latest game and last-record update. Explain
that the population is completed stored games, not proof of schedule discovery.
The season and game-type selectors define the visible scope. Assessment progress
is distinct from data coverage; retain published figures and their actual date
while a replacement runs. Failed/stalled checks offer resume; restarting a failed
checkpoint requires explicit confirmation and retains published data. Bounded
paginated findings show exact game/source causes, provider availability separately,
and source-specific confirmed reimport actions. Explain date-wide schedule refresh
scope before confirmation. Reference gaps identify their real maintenance path.
Quiet polling retains content, selection and scroll without feed notifications;
initial/user-action failures use existing inline feedback and shared toast design.

Within the existing Pregame health grid, replace only the Source data card with
Tier 1 – External Ingestion. List schedule/results, PBP, official boxscores,
player shifts, player identities and arena references inside that same card.
Each row shows record completeness with numerator/denominator, assessment coverage
and separate quality-failure/unchecked counts. Keep unassessed games explicit;
partial evidence is a confirmed lower bound, not an estimate of the missing data.
Explain that these checks replace the former mixed source/processing percentage.
Display the assessment date and keep the stored-data header and Tier 2/3 peers
in place. Clicking an item opens the existing source manager in the existing
drawer, preselecting an affected historical season/source, with season choices
and findings filtered to the same shared inventory. Preserve those choices through
quiet refresh and refresh the summary after new source evidence publishes. No
page navigation or broad layout replacement is required.

Each Tier 1 item has separate accessible Play and Pause icon buttons alongside
its mini health summary. Play keeps monitoring enabled until paused. The shared
card controls that source across its displayed seasons; the drawer controls its
selected season. The findings manager retains coverage, missing/partial counts,
quality issues, check dates, scan progress and current execution. Distinguish
enabled monitoring from an executing checker and from a health pass. Paused,
queued, checking, monitoring, pausing and error presentations preserve existing
findings. Pause finishes the claimed batch; its explanatory tooltip must say so.
Retain the graphite styling, shared success/error toasts for control actions,
keyboard focus, reduced-motion handling and reserved activity space. Quiet
polling never inserts feed notifications, replaces the screen or resets filters.
Without the migration, show disabled controls and a migration-required label.

The Pregame Tier 1 source list uses
`docs/designs/tier-one-command-cards-mobile-reference.png` as visual authority.
Each source is a collapsed navy command card with a distinct outlined source icon,
monitoring status, cyan Play button, Pause button and separate disclosure chevron.
The four-column metric strip shows lime Confirmed %, white Complete %, the
actual total game count and Errors %. Errors are failed quality checks divided
by all games, with the failed-game count beneath; an unknown assessment remains
unknown. A nonzero error figure opens the existing source findings drawer.
Unconfirmed or unchecked games are not automatically errors. Season rows also
show their own Errors % and failed-game counts, using each season's denominator.
The thin health bar uses cyan for complete records and
lime for the confirmed subset; it never represents worker checking-sweep progress.
Confirmed means quality checks passed; complete means required source records
are present, using the full population for both. Keep unknown values distinct
from known zero. Keep one compact status line beneath the source title. While
checking, append the current game date and game ID to that same line; truncate
with full text in its tooltip so updates cannot make the header taller. Worker
host/PID may be inspected in that tooltip only during actual execution. The
collapsed header ends at the progress bar: never add activity rows below it.
Automatic repair game/status, last activity and reference-maintenance guidance
belong only inside the expanded content. Monitoring's waiting label
never says up to date. Reference gaps explain that their maintenance pathway is
required. Enabled scopes below either 100% continue checking and attempt supported
source repairs with bounded retries; healthy scopes wait for routine checks.
Use restrained cyan border/glow treatments scoped to these
reference-driven cards, preserving the app's existing navigation and logo.

Expanded source cards use
`docs/designs/tier-one-source-status-reference.png` as visual authority: cyan
completion ring, prominent lime confirmation value, game count / latest game /
last checked metadata, then season cards sorted newest first with a calendar icon,
season label, game count and the same two health percentages. Season rows have
no controls or technical assessed/checked/worker counters. Detailed diagnostics
remain available through the source-level findings action in the existing drawer.
Never copy the references' sample numbers, phone frame, app chrome or design titles.
Expanded content follows the same compact density as the headers at all viewport
sizes: an 80px completion ring, 8–10px supporting labels and metadata, 12px season
percentages, small icons and closely spaced season rows. Use 6px or less horizontal
padding inside expanded blocks on desktop, retaining every existing value and action.

The Tier 1 panel occupies one normal health-grid column, matching the width of
the other panels. Stack its six source cards vertically at every viewport size.
Keep collapsed cards roughly 65–75px high, with small type, icons, controls,
metric strips and gaps so all six items can be scanned together. Mobile panel
and item horizontal padding is zero, including expanded metadata and season lists;
remove mobile item side borders and rounding so each item fills its container.
Mobile overview, metric strips and expanded panels also have square corners.
Mobile season lists have no vertical gaps or enclosing border; each square season
row has only a bottom border, preventing doubled borders between adjacent seasons.
Inset each mobile season row's calendar and label content 6px from the left edge;
the row backgrounds and separators remain flush with their container.
Preserve vertical padding and desktop borders/spacing. On explicit mobile expansion,
scroll the source header to the viewport top after disclosure motion completes;
on collapse restore the pre-expansion scroll position after closing. Respect
reduced motion with immediate scrolling. Prop refreshes and monitoring controls
never trigger this scrolling. Retain
the reference colors and expanded details. The other health panels retain their
content and operations; the stored Pregame header is preserved. Keep accordion
state through quiet refreshes, accessible disclosure buttons, inert collapsed
content, standard height/opacity/caret motion and reserved source-feedback space.

This document defines the **authoritative UI design rules** for this repository.

## Leagues workspace

The approved `/leagues` and direct league workspace use
`docs/designs/leagues-mobile-reference.png` for mobile and
`docs/designs/leagues-desktop-reference.png` for desktop. Use their dark navy
surfaces, blue selection glow, compact team rows, dashboard hierarchy and diagonal
accent. Reuse the actual shared app scoreboard and top/bottom navigation.
Desktop retains a searchable league sidebar, summary cards and Teams & Standings;
mobile uses the compact Teams view and a searchable My Leagues drawer. Teams opens
by default. Keep permissions, league management, drafting, rosters and cap controls
available within the Vue workspace. Missing provider records, growth, parity and
activity must display honest unavailable states, never screenshot sample values.
Draft lists scroll inside the available viewport. Explicit operations use scoped
feedback; automatic data refresh retains existing content without layout shifts.

Team rows preserve the owner-avatar selection contract in
`docs/architecture/ui/LeaguesHubLayout.yaml`, including overlapping co-owner
images. League navigation logos have their own identity order; applying that
logo order to team rows is not permitted. Reference artwork does not override
the established avatar-selection behavior.

League reference images govern visual styling only. Statistical columns,
categories, labels, values and report controls must retain the former Teams
implementation's existing statistics payload contract. Do not substitute the
artwork's Record/Pts columns or a fixed category subset. Both viewport sizes
expose the same report-defined categories; horizontal table scrolling preserves
access on mobile. Keep the existing report, season, game-type and range controls,
rate slices, Ranks, Averages and Starters controls in the new visual style.

This migration is UI/UX-only: existing report defaults and explicit user sorting,
performance-rank behavior, filters, calculations and saved preferences are the
behavioral authority. Do not replace them with newly inferred standings rules or
new provider imports. A points report determines its own scoring key and default
order; the artwork and page code must not choose a different one.

## Silent background updates

The SAT Pregame workspace reads a prepared health summary separately from live
worker activity. Initial request failures replace the existing loading region
with an explicit retry control. A first, not-yet-prepared summary is labelled
Awaiting assessment and may offer an explicit preparation/retry action; do not
label the configured pilot missing or invent completeness percentages. Once a
summary exists, keep it mounted through refreshes/failures without banners or
loading replacements. Show its actual last-assessed timestamp as ordinary health
metadata. Models-only navigation must not wait for Pregame health preparation.

Automatic feed refreshes, polling, reconnections, retries and revalidation must
run silently. Never add banners, dropdowns, toasts, spinners, status messages or
screen-reader announcements merely to report that background work is updating,
delayed, interrupted, reconnecting or recovering. This applies across desktop
and mobile layouts and pages, including the shared scoreboard and game views.

Keep already-rendered content mounted, preserve interaction state, focus and
scroll position, and update data in its existing regions as new facts arrive.
Background progress or failure must not blank content, replace it with a loading
screen, add a row, move page controls, or alter container height. Keep connection
health and freshness evidence internal; continue automatic recovery without
asking viewers to retry it. Do not mark stale evidence as newly received.

Initial loads with no content and explicit user actions may show scoped loading
or failure feedback within their existing content region. Those cases must not
turn routine background refreshes into visible notifications or global overlays.


The admin Game Predictions header has a top-right gear opening a Vue-owned
slide-over for prediction automation. Show a master enabled switch and one trigger
selector: Time-based or Pregame context completed. Time mode always exposes start
time in Eastern time and frequency in hours, defaulting to 06:00 and 24 hours;
event mode replaces those controls with its completion explanation. Saving settings
never starts predictions. Keep the underlying table mounted and preserve its state.
Use independent overlay opacity and panel translation transitions, reduced-motion
support, modal focus trapping/restoration, Escape/overlay dismissal and scoped
loading, retry, validation and saved feedback. Disable repeated saves while saving.

The admin Game Predictions table shows Internal Conf, Public Conf and Days Away
for the saved revision. Public Conf replaces the Qualified column. Confidence
values are percentage ratings; Days Away is the stored integer horizon, including
zero. Show an unavailable marker for missing historical values and keep revision
history labels explicit about internal versus public confidence.

Game previews use Matchup, Lineups, Head-to-head and Factors tabs, defaulting to
Matchup. Matchup uses a centered shared metric column and adjacent away/home
value columns, including scoring, expected scoring, special teams, power-play
opportunities for/allowed and the last ten head-to-head meetings across seasons.
GF/GP, GA/GP, xGF/GP and xGA/GP show L5 averages with relative percentage changes in parentheses (up/down arrows). Upward changes are green, downward changes red, and zero changes muted; retain the arrows and accessible direction descriptions. Each team labels its norm: This season after at least 10 completed games, otherwise Last season, with GP. Other averages retain their existing periods. Never divide percentage change by a zero norm. Matchup shows overall Season, Last 10 Games and Last 5 Games records. Under each, show the matching home or away record in smaller label-sized text prefixed Home or Away; no dedicated venue rows or head-to-head sublabels. A compact What drives this prediction comparison uses the displayed forecast's saved L5 form effects, PP histories, projected components and applied schedule effects. Keep descriptive statistics distinct from saved prediction inputs; show values/effects without equations or weights. Factors contains Why this pick and Matchup insights. Match dark navy surfaces,
subtle borders, sky-blue team accents and compact typography. Team summaries
appear before separate compact player rows. Include goal contributors and L10
points-per-game leaders. Under Last 10 Games show EV SAT/60, EV SAT/GP, EV SH%
and PP G/GP with green up/red down relative percentages versus personal Train;
hide the historical baseline value and blend formulas. Name the actual training
horizon in the caption. Preview content does not disappear for periodic reloads.
Insights show both values, units, period, GP and direction,
naming the opponent explicitly. Keep descriptive insights distinct from the
prediction. Show timestamps and unavailable states. Tabs use accessible keyboard
navigation and calm opacity transitions that respect reduced motion. Keep the
overview visible while the active tab loads, with local Retry feedback.

For the public root and authenticated dashboard, the approved visual reference is
`docs/designs/diq-dashboard-desktop-design.png`. Its editorial grid, image overlays,
panel arrangement, dark chrome and blue actions are explicitly approved for those
surfaces. Use the complete DynastyIQ logo asset rather than recreating the textual
brand in the reference. Responsive layouts retain the same content and existing
mobile navigation. Behavior and data ownership are defined in
`docs/architecture/ui/NhlDashboard.yaml`.

The homepage Last Night’s Top Lines section follows
`docs/designs/5v5-lineups-design.png`: solid blue selected tabs, team logos and
trio names in ranked rows, a blue selected-metric badge and inline secondary
statistics separated by subtle dividers. Retain its dashboard position and wrap
secondary statistics within narrow panels.

On mobile, featured stories occupy one compact 160-pixel-high slot with native
horizontal swiping through all fetched stories and a subtle proportional
scrollbar beneath it when content overflows. Preserve full images and the existing
three-card tablet/desktop layout. On mobile, Last Night’s Top Lines appears
immediately below Last Night’s Top Performers; tablet and desktop retain their
existing panel order.

For the /stats Leaders landing, `docs/designs/stats-leaders-design.png` is the
authoritative visual reference: dark navy surface, large player hero, yellow
category-navigation underline, cyan links, compact leader cards and tables. Replace
its Top Performers area with the paired goal-rate panels from
`docs/designs/teams-by-goals-section.png`. This approved dark statistics design is
specific to /stats; it does not recolour the homepage or unrelated application
surfaces. Category tables retain their existing interactions. On mobile, stack
panels without horizontal document overflow. Use real stored images and statistics,
with honest empty states when the required imports or eligibility are unavailable.
In the Leaders view, replace the reference's Last Night's Top Lines panel with
Smash Potatoes, using the same reusable tabbed leaderboard format as Advanced
Leaders. Rank skaters by the selected season's SOG, Hits, Blocks or PIMs totals;
show rank, Player, GP and the selected stat, rather than last-night lines.

On mobile below 640px, /stats removes the hero header across category views and
keeps the existing category tabs on Leaders. For mobile Skaters, Goalies,
Prospects and Teams, `docs/designs/stats-compact.png` is the approved reference:
use a compact category dropdown, dark navy surfaces, 44px ranked rows,
small portraits/logos and aligned column headers. Pin player/team identity while
the remaining report columns scroll horizontally inside the table; never overflow
the document. Show abbreviated player names with the full name available, and
team/position metadata beneath. Prioritize PTS and GP for Skaters, GAA/SV%/W for
Goalies and available Age/Team/PTS fields for Prospects, retaining all other report
columns. Missing values display an em dash. Keep mobile search, sort and filters
compact, with quick position pills where applicable and the existing Report
selector accessible inside the filter drawer. Do not invent unsupported filters.
Do not add mobile rate bars. Prospects opens the existing Prospects report.
Desktop rows retain their graphite styling, controls and rate bars. Teams uses
the same compact dark presentation on mobile and retains its desktop table.
Horizontal
leader cards belong only to the Leaders tab. Leaders uses four compact horizontal
card rows headed All Skaters, All Goalies, All Teams and All Prospects. Exactly
three cards fit each row's visible width; remaining cards scroll horizontally
with native scrolling and a subtle scrollbar. Use one independently selected
metric leader per card, prominent 64px portraits or team logos, bold stat values,
coloured left-edge accents matching desktop Category Leaders, single-line truncated
names, and factual unavailable states. Mobile leader cards are 144px tall. The desktop hero and leader panels keep their existing design.
Metric definitions and the non-NHL Prospects population belong to
`docs/architecture/stats/NhlStatsDashboard.yaml`.

The Skaters and Goalies filter bar follows the updated
`docs/designs/filter-bar.png`: one compact desktop row of Season Mode,
Season/Dates, Drafted, Game Type, Team and Slice. Use a dark navy
surface, flat selectors, muted labels, vertical dividers and blue selected Slice
segments. Preserve filter behavior and the mobile filter drawer, adapting widths
without document overflow.
The bar spans its container without outer padding or a decorative blue icon;
use the existing graphite shell colour for the component's surrounding space.
Skaters and Goalies use an approximately half-height hero with a single row of
Goals, Assists and PPP category leaders for Skaters; Goalies instead shows Quality
Starts, GSAx and EVSV%, ranked separately. Display GSAx with two decimals and EVSV%
as a percentage. Keep the full hero on the Leaders view.
The Goalies hero features the season Quality Starts leader with their own photo,
name, team, sweater number and QS%, GSAx, EVSV% and Saves. QS% is quality starts
divided by starts. Fill the goalie hero's width with its photo backdrop and frame
the clear goalie image at a suitable zoom level with the helmet and head visible
near the top; preserve image proportions. Rankings compare goalies
only; keep unavailable values honest and never fall back to a skater hero.
Their filter bar uses 9–10px text, tight vertical spacing and compact 20-pixel
controls.
On desktop, default to Search, Position and Report, with a right-aligned Filters
toggle and a filter icon before its label. Position exists only beside Search:
Skaters offers SKT, F, W, C and D; Goalies omits Position entirely. Report is visible
in the default row rather than duplicated among expanded filters.
Report options follow the active tab: Skaters excludes goalie reports and Goalies
includes only goalie reports, including their advanced and prospect variants.
The full filter row replaces that quick row with a 500ms right-to-left sliding
transition; keep the toggle visible and blue while expanded. Toggling back restores
the quick row and retains all selections. Hidden panels are inert and excluded
from accessibility navigation; reduced-motion preferences remove the animation.
Stats category navigation shows immediate graphite loading feedback on selection.
Keep category navigation usable while leader facts are loading, and load the
player table independently of hero/dashboard calculations. Use accessible dark
skeleton rows and explicit error messages with Retry for failed data groups.
When GSAx is missing, show the actual availability reason rather than a bare dash;
the goalie category card uses a compact reason with full detail on hover.

Stats player lists take visual inspiration from `docs/designs/players-list-dark.png`:
graphite rows, subtle alternating shades and separators, clear light text, larger
portraits and a blue hover highlight. Omit stars. Preserve existing columns and
sorting while adding a skater PTS/GP column. Place official team logos to the left
of abbreviations inside stats-table team badges, using 20px logos beside the 12px
abbreviation text. Omit the goalie position badge and its column/spacing beside
the avatar; retain Skaters' position badges. Show rate bars beneath goalie SV% and
GAA and skater PTS/GP, including compact equivalents in the mobile cards. SV% uses
the full 0–100% scale; PTS/GP uses the report's highest rate; GAA is inverted relative
to the report's highest GAA so longer means better. Keep actual numbers visible,
explain the scale on hover, and never fabricate a bar for missing data.

The default desktop dashboard overview should fit above the fold, with a compact
performers/signings/injuries row. Shorter viewports may scroll panel contents;
explicitly expanded content remains accessible through normal page scrolling.

Public numeric live-game detail uses `docs/designs/live-nhl-game-dashboard.png` as its visual authority: compact full-width score header, large team logos, centered green clock, cyan active tabs, a large dark rink on the left and linescore/team stats on the right. Scoring summary and recent plays sit side by side below the rink; goalie SV, SA and SV% with rate bars occupy the lower right. Use legible team-colored accents (contrasting alternate accents when both match), outlined goal markers and thin split stat bars. Separate Team Stats rows with an 8px vertical gap. Render power-play, even-strength and shorthanded goal badges as lowercase pp, ev and pk in both scoring summaries and selected-shot details, including their tooltip descriptions; stored event strength values remain unchanged. Summary, Boxscore, Play-by-play, Shot map and Game flow tabs retain local state; Game flow shows cumulative recorded shot attempts. Desktop game detail fills the viewport space remaining below the shared navigation and scoreboard. Keep the score header and tabs compact; constrain the rink to its grid row and scroll long scoring, recent-play and goalie lists inside their cards. Mobile keeps normal vertical page scrolling without document overflow. The header scoreboard retains its selected-game blue underline. The rink footer reserves a fixed-height three-column row for legend, selected-shot details and shot metadata; selection never inserts another row. Truncate long selected-shot text with the complete description available as its title and live announcement. Background connection/retry health follows Silent background updates; no notice is rendered. Preview behavior and the shared live-update pipeline remain unchanged.

Its purpose is to:

- Prevent UI drift across many PRs
- Constrain AI and human contributions
- Preserve a **minimal, modern, operational UI**
- Enable consistent, reusable UI components

This is **not a full design system**.
It is a **set of hard constraints and allowed patterns**.

If a UI decision is not allowed here, it must be explicitly approved.

---

## Authority

This document is authoritative for UI work.

In the event of conflict:

1. `docs/CONVENTIONS.md`
2. `docs/UI_DESIGN.md`
3. `docs/UI_MOTION.md`
4. PR-specific notes

### Enforcement Scope

- New UI surfaces must comply with this document.
- Materially touched UI must not introduce new violations.
- Existing non-compliant UI may remain during the staged migration.
- Existing deviations are tracked in `docs/ui_backlog.md`.
- A PR is not required to fix unrelated legacy UI debt unless the PR explicitly takes on that migration.

This policy belongs here because it defines how this UI authority is applied. If another document references UI rules, it should link back to this section rather than restating it.

---

## Core UI Philosophy

### Design Ethos

- **Minimalist**
- **Content-first**
- **Low visual noise**
- **Calm by default**
- **Progressive disclosure**

The UI should feel:

- Professional
- Quiet
- Modern
- Unopinionated
- Operational

It should not feel:

- Flashy
- Decorative
- Dashboard-heavy
- Marketing-heavy, except for approved public marketing pages
- Experimental

---

## Layout Rules

### Global Layout

- New and migrated Inertia pages use the shared Vue application layout. Legacy Blade layouts remain for unmigrated pages.
- Prefer white or light neutral backgrounds for authenticated application surfaces.
- Use generous whitespace.
- Avoid card-heavy dashboards unless the card model directly improves task completion.
- Avoid persistent sidebars for primary app navigation unless explicitly approved.
- Page sections should be flat and scannable.

### Navigation

- Top horizontal navigation is the preferred primary navigation model.
- App identity should be left-aligned.
- Top-level navigation should represent product workflows, not database tables.
- Active state must be subtle, such as underline, tone shift, or restrained background.
- No nested mega-menus initially.
- Desktop dropdowns may use floating panels.
- Mobile nested navigation should use accordion-style groups or simple panels, not desktop flyout behavior.
- Styling must remain calm, operational, and restrained.
- Navigation refactors must preserve route names, gates, `@can` checks, active states, and existing behavior.

### DynastyIQ Navigation Model

Top-level areas should reflect DynastyIQ product workflows. Current or target domains include:

- Stats
- Leagues
- Communities
- Rankings
- Admin

Authenticated user/account controls and integration controls should live in account/profile surfaces unless a page-specific workflow requires otherwise.

Navigation eligibility is backend-owned. Client-side updates may patch stale local navigation state after a successful AJAX mutation, but they must not become authorization authority.

### Toggles

- Binary toggle controls must persist immediately when changed.
- Toggles must not require a separate Save button for the toggled value.
- Failed toggle saves must restore the previous visual state and show a toast or inline error.

### Toasts

- Toast notifications must render above drawers, slide-overs, modals, dropdowns, and fixed app chrome.

---

## Technology Constraints

### Allowed

- Vue/Inertia for new interactive pages and the shared application shell
- Blade
- Alpine.js
- Native JavaScript
- Tailwind CSS utilities
- AJAX / fetch-based interactions

### Disallowed Without Approval

- Other SPA frameworks such as React
- Client-side routing
- Global JavaScript state for page logic
- Native CSS files for new UI
- Inline styles for new UI
- UI libraries such as Flowbite or Headless UI

### Page Module Contract

- New Vue/Inertia pages use `resources/js/inertia.js` and `resources/js/layouts/AppLayout.vue`; their Blade root contains only document metadata, assets and the Inertia mount, never navigation or interactive UI.
- The remaining Blade/Alpine page-module rules apply to maintenance of unmigrated pages, not new Vue/Inertia surfaces.
- Blade templates must not include executable `<script>` tags.
- Blade templates may include a single JSON payload script when needed.
- New interactive pages use Vue/Inertia; unmigrated pages retain their page modules.
- During the staged migration, existing Alpine directives in Blade may remain.
- Executable inline scripts in existing Blade files are legacy debt and should not be copied into new work.

---

## Interaction Patterns

### CRUD Philosophy

- AJAX-first for create, update, and delete interactions.
- Server remains source of truth.
- Optimistic UI is allowed but must reconcile errors.
- Full page reloads to reflect successful mutations are forbidden for new interactive UI.

### Modals & Panels

- Slide-overs are preferred for longer create/edit forms.
- Vue slide-overs must provide focus trapping/restoration, Escape dismissal and separately animated panel/overlay transitions. Legacy Blade slide-overs use `x-ui.slide-over`.
- Modals are appropriate for confirmations and short forms.
- Never stack modals.
- Forms must preserve entered values after validation errors.

### Date Inputs

- Reusable native date inputs should use the `x-ui.date-field` Blade component.
- Date fields should preserve browser-native calendar behavior instead of introducing custom calendar widgets by default.

### Tables & Lists

- Use clean, flat lists.
- Avoid heavy borders.
- Use subtle dividers only when necessary.
- Data tables created or materially touched must expose sortable headers for every presented column unless a column is explicitly non-data or sorting would mislead the user.
- Row click must not mean edit; use explicit actions.
- Row action menus should use a vertical `...` pattern on the far right unless there is only one obvious action.
- Menus must not be clipped by parent section/card shells.
- Long secondary values may truncate on small screens when needed to preserve layout stability.

### Motion

Interactive state changes, including accordions, inline drawers, caret rotations,
slide-overs, dropdowns, and async loading reveals, must follow `docs/UI_MOTION.md`.

---

## Empty States

Empty states are required for new index/list surfaces.

They must include:

- Clear statement of absence
- One primary next action when the user is allowed to act
- Calm tone
- No illustrations unless extremely subtle

---

## Feedback & Status

### Required Patterns

- Loading states for asynchronous actions
- Short-lived success toasts
- Inline validation errors
- Non-blocking error messages
- Tailwind motion for visible state changes must follow `docs/UI_MOTION.md`

### Disallowed

- Alert spam
- Blocking full-page loaders for passive initialization
- Silent failures

---

## Reusable Components Policy

Reusable UI components:

- Must be explicitly created, not copy-pasted ad hoc
- Must have a single clear responsibility
- Must be briefly documented in `docs/ARCHITECTURE_INVENTORY.md`

Expected shared components include:

- Dropdown action menu
- Modal
- Slide-over
- Toast
- Empty state
- Confirm dialog
- Loading overlay

---

## Visual Constraints

### Color

- Prefer the default Tailwind palette.
- Use color sparingly and semantically:
  - Red = destructive
  - Yellow = warning
  - Green = success
  - Blue/indigo = primary action
- Avoid arbitrary hex colors in new UI unless explicitly approved.
- Avoid decorative gradients in authenticated application UI.

### Typography

- Use default application typography.
- No custom fonts for new UI without approval.
- No decorative text.
- Text should be direct, short, and task-oriented.

### Shape & Elevation

- Keep border radii restrained.
- Use shadows sparingly.
- Avoid nested cards.
- Avoid decorative blobs, glows, and ornamental backgrounds in app surfaces.

---

## Icons

- Heroicons are preferred for new UI.
- Outline style is preferred.
- Icons must aid clarity, not decoration.
- Inline SVG is acceptable only when no suitable shared icon/component exists.

---

## Marketing Content Conventions

- Approved public marketing pages may live under `/learn/{slug}`.
- Public marketing pages should be repo-managed markdown files with YAML front matter when practical.
- Marketing page slugs must be lowercase kebab-case and must match front matter `slug`.
- Marketing pages are public content and must not require authentication.
- Marketing pages are not a CMS and must not introduce database-backed content editing without explicit approval.

---

## UI Quoting & Alpine Safety Rules

These rules prevent silent Alpine parsing failures and Blade-rendered JavaScript leakage into the UI.

### HTML Attribute Quoting

- All HTML attributes must use double quotes (`"`).
- Single-quoted HTML attributes are forbidden in new or touched UI.

Correct:

```html
<div x-data="{}"></div>
```

Incorrect:

```html
<div x-data='{}'></div>
```

### Alpine JavaScript String Quoting

Inside Alpine directives such as `x-data`, `x-init`, `x-on`, and `@click`:

- JavaScript string literals should use single quotes (`'`).
- Avoid double-quoted JavaScript strings inside HTML attributes.

### Blade + Alpine Interop

Blade helpers inside Alpine expressions must not introduce double quotes into the Alpine JavaScript context.

---

## UI Execution & Page Module Rules

Every new interactive page should follow this contract.

### Page Contract

Each interactive page should have:

- A single root element with:
  - `data-page="page-slug"`
  - `data-payload="payload-script-id"`
- A single `<script type="application/json">` payload block when initial data is required
- No executable `<script>` blocks in Blade templates

All page-specific UI logic should live in:

```text
resources/js/pages/**
```

### Page Module Contract

Each page module should:

- Export a `mount(rootEl, payload)` function
- Register any Alpine component inside `mount`
- Never assume Alpine has already started

### Alpine Boot Order

Alpine must not start until after page modules are registered.

Required guarantees:

- Page module is resolved
- `Alpine.data(...)` is registered
- `Alpine.start()` runs exactly once afterward

### Production-Safe Module Loading

Dynamic string imports are forbidden for page modules.

The page loader should use:

```js
import.meta.glob("./pages/**/*.js");
```

This ensures Vite production builds include all page modules.

---

## Alpine Safety Rules

### Optional-Chaining Assignment Is Forbidden

This is invalid JavaScript and will break builds:

```js
el?.textContent = value
```

Required pattern:

```js
const el = getElement()
if (el) {
  el.textContent = value
}
```

### Stable Error Object Shapes

Any error object referenced in Blade or Alpine like:

```html
x-text="errors.name[0]"
```

must always exist as an array, even when empty.

Forbidden:

```js
errors = {}
```

Required:

```js
errors = { name: [] }
```

For page-module and page-module-compatible interactive screens, 422 responses must be normalized into this shape.

### Defensive Alpine Expressions

Alpine expressions must be safe during:

- Initial render
- Empty payloads
- Validation failures
- Post-submit updates

If an expression can throw, it is invalid.

---

## Page-Local Reactivity Rules

- UI must update immediately after create/edit/delete.
- Page refreshes to reflect state are forbidden for new interactive UI.
- Server is source of truth; UI reconciles response data.
- State must be page-scoped.
- `window.Alpine` is permitted only as a compatibility bridge during migration.
- No page logic may depend on arbitrary globals.

---

## Non-Goals

This UI is not:

- A data visualization playground
- A design experiment
- A SPA
- A mobile-first app
- A marketing site except for approved public marketing pages such as `/learn/{slug}`

---

## Migration Status

The current implementation is in a staged migration state.

- Existing Breeze, Jetstream, Livewire, Blade/Alpine, inline scripts, and legacy layouts may remain until intentionally migrated.
- New or migrated interactive pages use Vue/Inertia and the shared Vue shell; legacy page modules remain supported for unmigrated pages.
- Existing deviations are tracked in `docs/ui_backlog.md`.
- PRs should shrink the backlog when practical, but unrelated UI debt should not block unrelated work.

---

## Change Discipline

Any new deviation from this document requires:

- Explicit PR note
- Clear justification
- Approval before implementation

If a UI element feels "cool", "flashy", or "impressive", it is probably wrong for this system.

Clarity, calmness, and restraint win.


Public season statistics reuse prepared snapshots. On a cache miss, calculate,
cache and display the missing data during the same visit. While that deferred
request is calculating, display exactly: "the previous user didn't rewind, so
that's what we're doing now. Stand by." Warm reads retain normal loading feedback.
The admin season-sync progress distinguishes source rollup from report-cache
preparation and failures. Visitors use /stats without supplying a season parameter;
missing default-season metadata is repaired automatically.

Once prepared leader cards are available, suppress the season-leaders loading
placeholder. Do not show a season-not-prepared message alongside visible cards.

### Teams statistics dashboard

- Teams uses a compact desktop header with three category leaders: W%, GAA and Corsi%. Mobile retains category navigation without the hero.
- Teams rows show GP, W, PTS, GF, GA, W%, GAA, Corsi%, Hits, Blocks, SAT, HDSAT, Saves, SOG, PIM, PP% and PK%. GAA is per 60 actual game minutes. Percent labels display percent values; missing coverage displays an em dash.
- The graphite filter bar defaults to Search and All Teams. Its blue Filters toggle replaces quick controls with season, period/date range, game type, team and counting-stat slice controls using a 500ms horizontal transition, suppressed for reduced motion. No player position or goalie reports appear in Teams.
- Desktop team-abbreviation badges use 28px player-row team logos; Teams badges use 32px logos. Mobile Teams follows stats-compact.png with dark ranked rows, 24px logos and a pinned team column; all requested metrics remain available through horizontal table scrolling.

### Individual points percentage

The ordinary stats IPP column represents even-strength on-ice point participation. It uses the same percentage formatting on desktop and mobile. Missing denominators or inconsistent source counts display an em dash; genuine zero participation with positive on-ice goals displays 0.00%. Switching counting-stat slices must not change IPP.

### Game Imports on-ice rebuild

The discovery Process menu includes Rebuild On-Ice Stats alongside fact-processing actions. Queue acceptance displays its response message immediately, then refreshes records in the background. Busy state belongs to the selected run/action. A scoped rebuild row shows rebuilt/selected games, ineligible or missing-source games skipped, and that follow-up Season Sync runs were queued separately. Existing Pause, Resume and Cancel buttons apply to the scoped rebuild.

### Advanced report columns and category loading

- Goalies Adv includes GSAx and omits the redundant GA/GP column; the existing slice control remains available. Skaters Adv includes G−xG (individual goals above expected) and HDSAT.
- GSAx and G−xG display signed goal values to two decimals, with an em dash for unavailable scoring coverage. HDSAT remains a counting stat and follows the selected slice.
- Skaters, Goalies, Prospects and Teams navigation must show visible loading feedback immediately. Preserved player-report transitions use the compact status/spinner while retaining their existing content; full category transitions and deferred initial loads retain existing skeletons. Page busy state is exposed accessibly and motion respects reduced-motion settings.

### Commissioner template download

Tools includes a Commish section with Constitution Template in desktop dropdowns,
the mobile Tools sheet and member navigation. This is a direct editable Word
download, not a builder or landing page. Use backend-owned href, group and download
filename metadata. Download anchors retain native browser behavior and never
enter Inertia loading/retry state; an unrelated pending tool-page visit must not
block them. Legacy Tools navigation exposes the same download without adding
executable Blade scripts. Preserve existing Schedule and Lines behavior.

### Mobile Tools bottom sheet

On mobile, the bottom navigation's Tools button opens a graphite bottom sheet
occupying half the dynamic viewport height. Use rounded top corners, a subtle
highlighted border/ring, shadow and a small handle so the sheet's boundary remains
visible even with no options. Schedule and Lines use generous icon-led tap targets,
short secondary descriptions and chevrons. Keep safe-area spacing and scroll long
content inside the fixed-height sheet. Desktop Tools retains its dropdown; account
and member navigation retain their existing side-drawer presentation.

Use the existing accessible dialog, including modal focus handling, Escape,
outside-tap dismissal and opener focus restoration. Animate its vertical translation
separately from overlay opacity and honor reduced motion. An explicit Schedule or
Lines tap immediately highlights that option, replaces its secondary description
with Opening Schedule… or Opening Lines…, and shows a reduced-motion-aware spinner
without changing the sheet height. Keep the sheet and underlying page mounted until
navigation succeeds; suppress duplicate taps. Navigation errors remain inside the
sheet with Retry and preserved links. Closing or unmounting cancels that attempt;
late callbacks cannot change a later attempt. Preserve native modified-link behavior.
These are user-initiated navigation states; automatic feed updates remain silent.


## SAT model season game evaluations

Predict → Run Season Games opens a fresh Vue/Inertia administrative evaluation
page using graphite surfaces, compact typography, subtle borders and sky-blue
primary actions. The model menu disables Run Season Games with an actionable
prerequisite explanation; Season Game Results remains accessible for readiness
inspection and saved history. Starting is an explicit button action on that page.

Place run history beside the selected run on desktop and above it on mobile.
Above game rows show win%, correct/picked games, predicted/selected games,
excluded/no-pick counts, progress/phase and the familiar err%, p10, p20 for team
and game goals. Label official final scores separately from retained regulation
EV+PP accuracy, and expose the zero/zero omission counts. A partial run must look
partial. Show scoped admission/resume errors and loading feedback for explicit
requests, following Silent background updates for automatic polling.

Game rows show date/teams, predicted score, saved final score, both probabilities,
pick and WIN/LOSS/no-pick/excluded result. A caret-controlled disclosure loads
saved team, EV/PP player and selected-goalie details on demand. Unknown historical
values use an unavailable marker. Keep EV/PP selection local; changing it does
not request another prediction. Label goalie baseline and actual measurement
scope explicitly. Comparison controls choose another run for the same model/Test
season and show matched win percentages, unmatched counts and corrected/spoiled
games. Preserve table content, scrolling and expanded detail during progress reads.


## SAT Models HQ and shared Pregame

The `/admin/nhl-sat-models` landing page is Vue/Inertia-owned and uses the existing
shared desktop header, scoreboard and mobile navigation. PG-D04 in the supplied
DynastyIQ Pregame design PDF is the visual authority. The later explicit request
to copy it overrides the earlier simplified header direction: preserve its bold
italic SAT Models Mission Control title, white/gold lettering, gold HQ kicker,
extracted rink illustration, five compact summary tiles, outlined icons, dark
navy panel gradients, gold active-tab underline and dense workstream arrangement.
These treatments are an approved exception to generic decorative-gradient, hero
and colour restrictions, confined to this workspace. The artwork lives at
`public/images/sat-models-rink.png` and is extracted from the reference PDF.

Models is first and default. Preserve the reference tab order: Models, Research,
Discovery, Evaluations, Projections, Pregame, Predictions, Production. Reuse existing
routes where available; Research remains visibly unavailable until implemented.
Pregame is one peer tab. Keep the title/header and global navigation separate.
Summary numbers use actual registry counts, with unavailable comparable correlation
and lift metrics shown as em dashes rather than copying mockup values. Research
and Production tiles explicitly distinguish models with/without Test seasons;
their tooltips explain the current registry-filter scope.

Preserve existing model actions in accessible Vue panels, with clear prerequisites,
confirmation for broad recalculation and immediate toast acknowledgement. Keep the
refresh switch left of the model action menu and automation gear right of it. Link
to unmigrated reports using ordinary navigation. Those reports retain their existing
layouts until separately migrated.

Pregame presents one shared facts view with Sep2026 as the base and additional matching sat_v2 records. Source cards show provenance, contributed snapshot counts and observed source workers; no stored context is moved. Train/Test roles do not partition health. The compact health
strip and workstream/active-worker list sit beside the control/attention/automation
rail. Queue claims/history, allocation and coverage occupy a three-panel footer. Show at
most three attention items in the overview; View all opens the full scoped list.
The Overall Health badge, Outstanding count and visible View issues link are
keyboard-accessible dialog triggers for that same complete list and repair
panel. Opening it is read-only and remains available when the pilot source is
missing; processing controls keep their separate eligibility checks. Show an
explicit empty state when no tracked issues exist.
The primary Sep2026 repair action covers that source’s existing historical gaps. View issues shows only recorded causes, source blockers and one
repair action. Resume paused or retryable maintenance through that same action;
disable it while work is already running or no actionable issue is recorded.
Keep Test-only updates, retries and confirmed full rebuild/stop controls in separate
Maintenance options. List source-blocked
games with dates, NHL game IDs and specific missing-source reasons in a bounded
scroll region; label truncation. Explain terminally skipped dates rather than
presenting them as calculated league or context data. Health continues to show
missing coverage even when processing is complete.
For an obsolete authored pilot repair, the one primary action inside View issues
is Replace outdated repair. The first press reveals confirmation naming the exact
run and explaining that saved context/history remain; Confirm replacement submits
one request. Cancel replacement leaves jobs untouched. Quiet refresh invalidates
confirmation when the current run or its replacement eligibility changes. Keep
the drawer open through acknowledgement/errors and refresh authoritative status
after an error so a safely stopped predecessor does not remain falsely Running.
A disabled normal repair action explains which existing run is active and why a
new repair waits; its status label must not imply another request was started.
Name each coverage gap directly beside Overall Health and in issue titles, using
season and missing-game count. Show covered seasons alongside gaps, across both sources.
Use Sep2026 captions on its controls and offer supplemental maintenance through that source’s existing actions in place. All-season coverage
remains available outside View issues. Repair captions
use the affected source and total observed missing games, with a source-specific caption
when there are no observed team gaps. Retain the existing repair process and its
broader player/metric completeness checks.
Shared Pregame health keeps data findings separate from source maintenance history.
The main action opens Review data gaps when actual incomplete data is detected; it must not blindly submit the older presence-only repair for new metric gaps. The header totals all source seasons and leads with Data complete: saved-data percentage and complete/eligible game counts. Show partial and missing game counts as controls opening their matching gap samples. Replace the combined Incomplete days display with Days with missing games and Days with partial games; each opens only its matching game samples. Explain that a date can appear in both counts, preserve unknown counts as em dashes, and disable zero/unknown count links. Latest context date shows the newest stored paired-team game date across all game statuses, including upcoming games; label this scope beside the value. Completeness retains its completed-game scope. Saved-data complete-through, explicit results-through evidence and audit verification remain distinct. An unknown complete-through boundary must not claim earlier dates have no gaps. Missing source results-through markers remain unknown.
View issues explains each shared-data reason with counts and bounded actual-game
samples, Inspect facts and source-specific maintenance actions. Inspect facts
retains source/cutoff and explicit historical season definitions. A supplemental
season's issue must not enable a misleading Sep2026 repair action. Source actions reuse existing model controls without navigating away or modifying prediction selection. A targeted context rebuild requires confirmation naming the game and source, shows missing window/strength/metric dimensions and explains raw historical sources must be repaired first. It submits only the displayed game/source and assessment identity; it never schedules the whole season. Shared worker totals deduplicate observed processes across sources;
source allocations and claims remain labelled Sep2026.

Use real date coverage cells and a claim-capacity ring. An unmeasured freshness
strip stays muted/unavailable rather than inventing current freshness. Actual
states, snapshots and claims replace illustrative data without claiming complete
player or metric verification. Throughput and ETA stay unavailable when unmeasured.

Health and activity have separate meanings; historical coverage must not imply
today's production games are ready. Label shared claim counts so users do not add
them across workstreams. Allocation adjusts real task or legacy claim limits,
not physical Horizon provisioning.

Place a compact current/last-maintenance summary above the Pregame workstreams.
Show rebuilt percentage/counts prominently and assessed percentage separately;
list blocked, unfinished, failed and incomplete-recent-window counts, elapsed wall time
and executing process count. Put active stage progress in the relevant pool row;
never show a full-width activity bar or filled completed-run bars. Unknown
selection stays unavailable; assessed work never implies rebuilt snapshots or complete data coverage.
Preserve the historical status and counts after work finishes.

Workstreams & active workers lists six independently managed areas after the
goal/task migrations: Players, Teams, Goalies, League averages, Rankings and
Travel. Each row states its goal, health, completed/remaining task counts, editable
assigned-worker limit and an Investigate action. Zero pauses subsequent claims;
current pages finish. Apply changed limits on the fly and acknowledge writes
with the existing toast. Explain unmet prerequisites and source errors rather
than showing healthy green bars for incomplete work. A satisfied goal says
Idle — goal satisfied; an unassessed goal explicitly asks for assessment.
Area investigation shows bounded date/game/task-specific blockers and one repair
action. Distinguish an area repair from global maintenance. Retain completed
checkpoints and make required source imports explicit when repair cannot proceed.
Clicking a generic prerequisite blocker reads that game's saved cause and latest
prepared source/fact checks, then opens the relevant inspector automatically.
Show additional failing datasets as related findings, distinguish a resolved old
cause from the current saved failures, and label stale checks awaiting recheck.
Do not ask the operator to guess a dataset. Unknown evidence stays explicit with
a read-only Refresh saved checks action; navigation never starts a repair.
Reuse the existing confirmed repair action once a relevant finding is open.
Within an expanded Tier 3 blocker list, place a compact Repair workers panel
immediately after the findings and before worker allocation and metric/window/
strength controls. Label the tracking identifier **Worker #<run_id>** in this panel,
using the existing run ID without changing its stored meaning. Show observed workers, current task,
game/date, host/PID and available progress. Match only the selected games and
their recorded prerequisites; exclude unrelated work and other context runs.
Show queued/blocked/paused/stopped/finished states with their reason when idle.
Queued deliveries are not executing workers, and unknown telemetry is not zero.
Keep the selected repair scope through quiet updates so completion remains visible
after its finding clears; a replacement run requires reopening the findings.
Use compact graphite styling, a reserved scrollable activity region, accessible
progress values and reduced-motion transitions; no new refresh banner or loader.
For explicit source repairs, keep per-game discovery/import/context progress inside
each area's Investigate drawer. Show overall repaired/total, imported, remaining
and failed counts; compact date/matchup rows, current step, canonical import-stage
counts and errors. A failed row offers Retry, disabled until the current parent
repair settles. Updates retain the open drawer and require no navigation to Game
Imports. Explain historical-source prerequisites while context awaits admission.
Queued source imports do not count as completed exclusions or repaired games.
When recent player windows remain incomplete, keep other metrics available and
show bounded affected game/player identities in the area drawer. An Inspect
player windows action opens the existing inspector for that game; preserve its
explicit nulls and sample sizes. Usable Train samples do not block every later
matchup. Full imports target actual source games with missing evidence.

Executing workers appear beneath their own area; several may work in one area.
Reserve list height during quiet updates. Before migrations, show the legacy
two-pool view and an explicit migration requirement with new repair disabled.
Keep an active legacy run separately visible; independent area scheduling waits
for it to become idle. New assignments use existing Horizon capacity.
Show Idle, Queued, Working, Blocked, Paused, Pausing or Unknown from current
evidence. Running workers appear once under their actual area or legacy pool, with observed task,
server/PID, queue, owning run, game/date, elapsed time and measured checkpoints.
Coordination workers have their own row while present. Count unique host/PIDs
separately from configured claim capacity. League checkpoints without a measured
denominator use phase text. Keep durable date claims separate. Reserve the list's
height during quiet refresh; retain old observations as Unknown on telemetry failure.
Do not announce an unavailable read as zero workers. Tracking starts when queued
workers load the deployment; previous executions cannot be reconstructed from
claims. Poll active work quietly without removing the screen or shifting it for
background loading messages.

Use responsive arrangements with animated disclosures and accessible right-side
panels. Quiet updates retain content, scroll and local forms; initial Pregame
loading is bounded to its section. Inspector rows retain explicit units, strengths,
periods, sample sizes and missing-value markers. Label bounded results.

Recent Orchestrations in Game Imports has an unchecked Show single-game discoveries
checkbox beside the section heading. Changes request page one and filtering is
server-side before pagination. One game means one NHL game, not one date containing
several games. Unknown discoveries remain visible until counts resolve. Hiding a
run does not pause, cancel or delete it; active hidden work keeps status polling on.

Pregame health displays the three tier cards specified above. Compatible internal
input, calculated and stored diagnostics retain completeness, game counts,
partial/missing/unknown dates, latest evidence, complete-through dates and scoped
findings actions. The headline measures stored snapshots and
required rows only. Explain recorded input readiness separately from raw sources;
unknown proof must stay visible rather than appearing as missing data or zero.
Source findings offer a confirmed single-game Full import; other findings use the
existing scoped context repair and explain source prerequisites. Recent source
import status remains visible in this workspace. Layer execution lists reserve
space during quiet refresh, distinguish unavailable telemetry from zero, and label
context workers shared across layers so users do not count them multiple times.

Saved-data completeness and audit verification use separate displays. Legacy audit
flags must never supply or suppress the headline data percentage. Keep verification
in a compact accessible disclosure with the standard caret, calm transition and
reduced-motion support. Unassessed coverage stays unavailable. Explain legitimate
empty history and zero exposure without treating them as missing games. Preserve
rendered values, filter selection and disclosure state through quiet refresh.


### Pregame repair completion and between-page progress

Game Repairs lists unfinished source/fact repairs only. Once all Tier 1/2 checks
pass, move that repair into **Completed repairs · N**, collapsed by default, even
if pregame calculation is unfinished. Label its result **Source & fact checks
passed** so history does not imply completed pregame context. Preserve the history
disclosure during quiet refreshes; its records stay inspectable. A pending context
offers **View Tier 3 pregame progress** to expand and focus the matching blocker
area without starting work. Keep open counts independent of pregame completion.
Hide the Game Repairs panel when the open count reaches zero. Keep a compact
history disclosure when records exist. Refresh errors remain visible with a retry
action even when no records have loaded.

Stopped repairs show the failed-check count, the current failed finding and
**Next: inspect remaining issue**. Open the actual failing dataset rather than
the original repair request's dataset. Retain genuine execution errors; replace
generic stopped-loop guidance with the actionable finding. A stopped check does
not show a running progress bar. This UI does not authorize automatic retries.

Beneath each affected Tier 3 blocker, use a compact graphite repair-status card
with a subtle cyan border, readable labels and restrained rounded corners. Show
source/fact success separately from the pregame phase. Include Waiting on (the
specific Tier 3 task, date, identifier and state), Worker (observed host/PID or
explicitly no execution/unavailable telemetry), allocated slots, scoped progress,
last recorded update and the next automatic step or required operator action.
Resolve prerequisite task identities from recorded task metadata rather than
interpreting a generic waiting sentence. An allocated slot is not an executing
worker. Use the prerequisite's own progress when waiting on it; never substitute
the downstream game's checkpoint. Missing timestamps, totals and task details
remain explicit. Paused, blocked and changed-worker evidence stays explicit.
Match exact game, context run and task identity. Source success must not remove a
blocker or change its count; canonical context/comparison completion and assessment
own clearance. If context is saved but the finding remains, label it awaiting
assessment. Keep cards mounted during quiet refresh, reserve progress-bar space,
and avoid a separate scrolling region inside each card.

Inside the existing Tier 3 blocker repair-worker region, retain the last saved
reference phase, team/player group counts and timestamp between worker pages.
Show the exact date/task prerequisite when waiting. Display **Running** only
with a matching observed worker; display **Queued** between pages with
**0 executing**. Saved checkpoints describe prior progress, not current execution.
The shared header and base-source worker counter combine workstream repair
workers with existing source observations, deduplicated by server/PID; preserve
unknown totals when observations are unavailable. Do not invent overall repair percentages from phase groups.
When references finish, describe saving context and comparisons instead of
continuing to display reference finalization as the current step. Reuse the
existing compact, fixed-height scrolling activity region and reduced-motion
support; do not add status banners or shift the page during polling.

The Leagues workspace places Matchup immediately after Overview. Fetch the
current Fantrax scoring-period pairings and scores only when selected, with no initial-page
provider request or full league sync. Reuse teamOwnerAvatarUrls and
hasTeamOwnerAvatars for both sides. Keep the compact dark responsive layout and
shared app chrome; show period dates, multiple owned-team matchups, explicit TBD
and empty states, reserved loading and a Retry action. Select the first matchup
automatically, with both teams’ earned period player tables beneath the cards;
clicking another matchup changes those tables. Separate Skaters and Goalies,
reuse provider metric columns and show FPts only in points leagues. Keep scores
visible while player details load or are unavailable through the API. Matchup
retrieval uses no signed-in browser or saved session. Abort
stale selections and display provider scores directly without inventing totals.


### Compact Leagues matchup performance

Matchup selection cards use horizontal team rows, 28px owner avatars, compact
11px team names and 8px vertical padding. Preserve the established owner-avatar
resolution, full-name titles and visible official scores on mobile and desktop.
Player tables use compact 11px type and 4px vertical cell padding.

When public Fantrax player performance is unavailable, display the backend local
comparison in the same player tables with the small **DIQ calculated** label.
Do not show the provider-unavailable notice alongside successful local results.
Local performance covers the exact scoring period and recorded team membership
intervals regardless of bench/IR status; it is not a claim about credited active
lineups. Omit known zero-point players, retain negative totals, and show a dash
for unavailable scoring inputs or totals. Category leagues have no FPts column.
Official matchup scores remain provider values. No signed-in provider access,
background polling or page reload is introduced.


### Matchup Production and Projection tabs

Within each selected matchup's existing compact roster section, default to
Production. Projection is a peer tab with a roving keyboard focus, arrow/Home/End
navigation and a labelled tab panel. Tabs use the existing cyan selected indicator
and reduced-motion-aware color transition, preserving shared desktop/mobile chrome.
Switching views reads the already loaded payload and does not request or build data.
Changing matchup resets to Production.

Projection shows rostered skaters even when their actual production is zero, with
remaining scheduled GP, full-period G and SOG to one decimal. The period projection
combines actual production with saved per-game player predictions for remaining
games; cell titles expose actual and future components. Missing game forecasts
remain dashes, with a compact expandable list naming affected games. Retain saved
successful values during replacement runs. Do not substitute season-rate estimates.
Keep the Production source label on that tab only; the Projection view is labelled
as actual production plus saved game predictions.
Projection availability does not suppress actual production or official scores.

The prediction automation gear explains that time-based runs cover local today
through Sunday inclusive. Event mode continues to describe today's completed
pregame-context trigger. Keep the existing enabled state, start time, frequency
and default settings. Add an independent Weekly preview switch and always-visible
Sunday start time (03:00 Eastern by default) in the same drawer. Explain that it
predicts next Monday–Sunday and requires master automation enabled. Loading or
saving settings does not run predictions or enable weekly previews implicitly.


### Shared roster interest and commissioner prospects

Place Claim as the last item at the far right of the existing team identity
header, above Stats/Cap, on mobile and desktop. Do not create a dedicated row or
full-width container for the action. Keep the button from shrinking and let the
existing identity text use the remaining width. Requested itself provides visible
confirmation; additional acknowledgement is screen-reader-only.
The accessible native button reads Requested when the current viewer has an
active request, including after reloads or visiting a different link for the
same team. Clicking Requested withdraws interest; Claim restores it. Explain
withdrawal in the button title and expose pressed/busy state. Disable duplicate
submissions while saving, show explicit failure without changing saved state,
and acknowledge a saved request through the Requested label. Reuse the existing
Discord sign-in; return to the shared roster with the original request recorded.
Claim does not award or reserve ownership. Tab loading and Pro-only accordion
reset behavior are unchanged.

Use Community → Members → Members | Tiers | Waitlist for the manager-only
candidate inventory. It replaces the league-level Prospective GMs tab. Display
Discord identity, joined date, individual team interests, private notes and
tracking status in compact stacked mobile rows and desktop columns. Provide
status filtering, a Left waitlist view, sortable name/joined/status, bounded
pagination, explicit Save, loading/error/Retry states and Refresh. Draft edits
must not auto-save; successful saves reuse the existing toast. Abort pending
requests and bounded status polls on navigation and ignore obsolete responses.
Candidate inventories and private notes never belong on public pages.

Offer an explicit shareable Join Waitlist link and per-server dedicated Waitlist
role setup. General joining does not require selecting a team. Reuse the app
layout and Discord OAuth for the public invitation. Existing GMs may join.
Separate Remove from Waitlist, Message and Remove from Discord actions. Reuse
WorkspaceDialog for composition and confirmation; kicking requires selected
server, a clear warning and typed REMOVE. Show queued/running/confirmed/failed
or unconfirmed outcomes without describing admission as delivery. Leaving the
pool preserves team requests and existing teams.

Community Vacant Teams lists manual availability across linked leagues. League
Teams places a Taken/Vacant control beside Share. Keep Share's icon 24px with
a 44px touch target, compact mobile rows and existing identity information.
Never infer availability from provider ownership; never create public roster
links merely by viewing vacancies. Show existing published links when available.


## Admin → DIQ

Place DIQ in the existing `/admin` tab row, deep-linked by `/admin?tab=diq`.
The account menu DIQ link opens that tab on desktop and mobile. Only global
administrators see the tab or receive its endpoint configuration. Mount the same
Vue panel only while DIQ is selected, loading its saved overview on entry and
disposing polls/requests on exit. Keep the existing AppLayout once; do not use an
iframe or nested app shell. The embedded panel retains its dark workspace styling.
`/admin/automations` remains a compatible standalone entry using the same panel.
DIQ is initially the sole bot. Sections are Overview, Servers, Conversations,
Activity and Commands. Existing Discord observations remain read-only; the
separate administrative task editor and executions follow the DIQ command centre
contract below and `architecture/application/AutomationControlCentre.yaml`.

Separate observed runtime status, saved guild pause state, installation evidence
and credential presence for the app, bot and the actual probed queue worker.
Show observation timestamps and Unknown for unavailable/stale evidence. Never
render credential values or raw PM2 output. Process controls remain disabled
until explicitly bound to the app host. Explain their all-server impact.

Use existing WorkspaceDialog and injected toast feedback for explicit controls.
Pause retains configuration; Remove bot is distinct and requires typed REMOVE.
Process mutations require typed CONFIRM. Keep uncertain results visible and
never toast success for an unknown outcome. In-flight actions can finish;
resuming does not replay suppressed work.

Quiet overview polling retains existing content without layout-shifting banners.
Initial tab loads and explicit actions have loading/error states. Paginate
servers and exchanges, group conversations, offer identity/server/channel/date
filters and abort requests/timers on navigation. Render transcript text as text,
never HTML. Capture begins with the updated bot runtime, not historical chat.


### DIQ command centre

Inside Admin → DIQ → Commands, retain existing registered-command observations
and add the task catalogue and bounded execution history. Reuse the existing
AppLayout, WorkspaceDialog and injected toasts; no second shell or new global
state. Use compact divided rows on mobile with labelled icon-only Gear/Edit and
Play/Preview controls, a New command action and two compact runner observations.

Editing is an explicit save of a new version. The editor separates trusted
terminal text from typed invocation inputs, selected server/environment, approval,
concurrency/resource scope and optional Discord binding controls. Opening a run
previews the name/version/server/target/inputs before its RUN confirmation.
Approval details expose the frozen terminal version and inputs to authorized
approvers. Never label admission, approval or termination requests as completed
processes. Unconfirmed work exposes an explicit host-inspection resolution with
a required note.

History rows retain status, originating surface, server/target, timestamps and
measured elapsed time. Detail shows bounded plain-text redacted output and
control actors/evidence. No fabricated percent, CPU or memory indicators. Poll
saved observations quietly every five seconds, retain filters and content, abort
requests on navigation and keep initial/action errors local with Retry. Existing
DIQ sections continue to load independently. Canonical behavior is owned by
`architecture/application/AutomationControlCentre.yaml`.


Homepage Team Trends uses compact clickable G/GP, GA/GP or PPG/GP and
% Change column headings in all three tabs. Show a plain up/down arrow only on
the selected sort; expose direction and the next action to assistive technology.
Keep headers aligned with their numeric columns on mobile and desktop, retain
per-tab sorting and bounded list scrolling, and show unavailable percentages as
an em dash. Defense retains green for decreasing goals against and red for increases.


Homepage Top Players retains the existing portrait-card style, horizontal swipe,
keyboard navigation, previous/next controls and proportional draggable scrollbar.
Place Last Night, Tonight and Trending tabs beside a compact Skaters/Goalies
selector above the strip. Tonight and Trending use one card per stat, with its leader, value,
team/position and actual sample GP. Last Night retains the original performer
cards, mixed qualified population, ranking, scoring rows and badge. Repeated leaders are allowed. For Tonight, show the ordered
skater headings G, A, PTS, SOG, Hits, Blocks, SATF, SATA, xGF, xGA; goalie headings
W, GP, Saves, SA, GA, TOI, GAA, SV%, GSAx. On-ice team metrics must not be labelled
individual attempts/expected goals. Retain a lowest-total accessible hint on ascending against metrics;
missing evidence has an Unavailable card rather than a fake zero or player.
Tonight has a Last 10 label and no date/window controls. Trending defaults to
Last 5 team games with Last 10/Last 20 and an explicit Apply; do not offer arbitrary
date controls for saved comparisons. All/Up/Down direction switching is local.
Keep cards rendered while Apply is pending; show its button pending state and
inline validation failure. Period/position changes reset carousel scroll only,
retain user selection and have accessible focus/tab semantics. Allow the compact
supporting row enough height for Trending controls without clipping portraits.


Tonight stat cards place `{stat} Leader` top-left and a small View Top 10
action top-right. Anchor the total at bottom-left and its per-game rate at
bottom-right; show actual GP and avoid dividing GP/GAA/SV% again. Tonight uses a
human-readable date and Last 10; remove the tonight's teams / actual stats caption.
Opening View Top 10 creates a stat-named temporary tab immediately after Tonight,
before Trending. Its ten-player card strip retains the originating position/window
and direction. Show fewer real players when evidence is sparse. Multiple stat
contexts may coexist; a small sibling × button closes a tab with an accessible
name and restores focus. Do not nest close buttons inside tab buttons. Keep header
overflow horizontal, with roving keyboard focus including temporary tabs. Preserve
open definitions and the active tab in session cookies across refreshes; restore
matching data before showing a pinned window. Show local loading or validation
failure for a missing requested context, never unrelated player data. Last Night
has neither per-stat cards nor the new footer/actions or position selector.


Top Players preparation never blocks the homepage. Render the last successful
cards during background refresh without a loading notice, overlay or layout shift.
On the initial empty Tonight/Trending view, show a small local Preparing player
leaders message while the other homepage sections remain available. Background
recovery polls only existing dashboard props every five seconds, with one request
in flight, skips hidden documents, and stops at ready/failure or unmount. Existing
filter actions, temporary tabs, session cookies and Last Night cards remain intact.


Trending saved-comparison cards retain the existing compact portraits and carousel.
Use an explicit strength/rate heading, e.g. EV SOG/60, and a View Top 10 action.
The footer shows baseline → recent and a signed natural-unit change. Share/SV%
changes use percentage points, with relative percent secondary and absent at a
zero baseline. Show actual GP and Last N **team games**. Repeated players across
metrics are intentional. Blue/violet direction styling does not imply improvement.
An information button opens an accessible right drawer with baseline periods,
samples, matching exposure, cutoff and fact revision. Related role/return badges
retain Projected versus Confirmed. Animate overlay and drawer with explicit
reduced-motion support. Corrections update details; withdrawals close them.
Trending preparation and empty states are independent of Tonight. Unavailable
comparisons retain a card without inventing a leader. Historical date-range
cookies from the old raw-stat Trending view are discarded; Tonight tabs survive.


SAT HQ's existing optional Pregame disclosure adds a separate Milestones line,
with complete/queued/partial/failed counts and actual matched worker identity.
Do not add milestone percentages to mandatory Pregame health. A milestone-only
prepare/repair control uses existing mutation feedback and is disabled while
that version has queued or executing work. The existing inspector contains
compact default-collapsed player milestone accordions. Show current totals and
actual appearances, last-season totals, named verified/unverified comparison
seasons, targets, distances, achieved-game identity and the evidence cutoff.
Unknown totals are Incomplete, confirmed zeros remain zero, and retained payloads
are labelled previous while replacement is pending. Source issue controls identify
the statistic and actual source game and navigate existing Tier 1/2 findings.
Reuse existing grid/caret transitions, inert collapsed content, keyboard focus
and reduced-motion support. No new page or homepage card layout is introduced.
