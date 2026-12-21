# Dynasty league constitution template

- [Editable Word template](dynasty-league-constitution-template.docx)
- [Readable source](dynasty-league-constitution-template.md)

The editable template is available from Tools → Commish → Constitution Template
on desktop and mobile, including the existing legacy navigation. The public
`GET /tools/commish/constitution-template` route downloads the fixed Word file;
no league, community or Discord connection is required. The existing application
installation-readiness guard still applies. No builder or extra landing page is
introduced.

The commissioner guide explains the starting rules, editing workflow, mutually
exclusive scoring/pickup options and supporting defaults. It should be removed
from a league's adopted constitution. Identity/contact fields are placeholders;
the rules themselves are populated rather than left as empty prompts.

The document was drafted from the four user-supplied examples and the subsequent
interview: PGHL Dynasty, League Settings and Rules v5 (Super Duper), CLH
Constitution, and P2P Constitution 26–27. Their names, manager rosters, private
contact details, branding and payment addresses are not copied into the template.

The Super Duper lottery retains its eight weights and two draws. Its 24-team
standings and pick numbers are adapted explicitly for this 16-team template;
remaining picks are fully specified even when an upper-group team wins a draw.
Other supporting choices that were not individually selected in the interview
are identified in the guide for review rather than represented as interview answers.

## Maintaining the source and Word document

Keep both copies aligned when making edits. The Word file uses standard editable
paragraphs, heading styles and tables, without macros, external document loading,
locked fields or document protection. The supplied cover includes an embedded
DynastyIQ logo and a fixed https://dynastyiq.com website hyperlink. Its Office Open XML parts are stored
uncompressed inside the DOCX ZIP package, keeping the artifact inspectable with
the standard library and by the dependency-free content regression checks.

Before publication, review both scoring tables, both acquisition alternatives,
the calendar and lottery ordering, and the supporting defaults in the guide.
Open the Word file in Word or LibreOffice to review pagination and table layout.
The browser download serves this same Word artifact with an attachment disposition; changing the Markdown source alone does not update the downloadable Word copy.

## Coverage matrix

Coverage below means authored assertions and inspected content, not passing tests.

| Requirement | Coverage |
| --- | --- |
| Editable Word package without macros or external document loading | COVERED: static-package case; native text-reader inspection |
| All source content represented in the Word copy | COVERED: source-to-Word paragraph/cell parity case |
| Fourteen navigable rule sections | COVERED: heading-style/number sequence case |
| Intro explains defaults and deletion of alternatives | COVERED: guide and mutual-alternative case |
| Roster, daily locks, minor limits and graduation | COVERED: roster sum, game-lock, minor system and threshold cases |
| Actual NHL contract and cap conventions | COVERED: cap-source/term case |
| Seven IR places, cap exclusion and immediate activation | COVERED: IR case |
| PGHL points and agreed categories | COVERED: separate skater, goalie and category cases |
| Two acquisition systems and weekly/offseason limits | COVERED: acquisition-alternative case |
| Playoffs end two full weeks before NHL season end | COVERED: playoff size/length/reseed/buffer case |
| Private trade concerns, deadline and future-season payment | COVERED: transaction safeguards case |
| Independent three-slot retention/buyout limits | COVERED: slot/rate case |
| Buyout arithmetic and retained-share accounting | COVERED: buyout example case |
| Startup, annual draft, clock and lottery | COVERED: startup, annual eligibility, odds sum and two-draw/placement cases |
| Entry fee and separation of current/future/platform funds | COVERED: financial pool case |
| Approved payout shares sum to the entire pool | COVERED: percentage and dollar arithmetic case |
| Two-thirds voting and commissioner removal discretion | COVERED: governance case |

## Requirements checklist

1. SATISFIED in the draft: dynasty-only editable template with introductory guidance.
2. SATISFIED in the draft: actual NHL contract defaults and all agreed roster/IR choices.
3. SATISFIED in the draft: both scoring and pickup alternatives with removal instructions.
4. SATISFIED in the draft: agreed draft, playoff, fee, prize, trade and conduct choices.
5. SATISFIED in the draft: salary retention and buyouts occupy separate three-slot limits.
6. SATISFIED in the draft: guide distinguishes supporting defaults and the lottery adaptation.
7. SATISFIED for document creation: no API, integration or production-data changes. The subsequent public website download is documented below.

## Endpoint and frontend checklists

Document content has no authorization behavior. The subsequent GET/HEAD download and native navigation contracts are covered in the download section below.

Frontend component contract: not applicable; no Vue, Inertia, Blade, Alpine or
JavaScript behavior changes. The Word template is independently editable.

## Test count and checks actually performed

`tests/Unit/DynastyConstitutionTemplateTest.php` contains 31 literal `it(...)`
cases. It reads static files only, uses no database or network, and introduces
no document-library dependency.

Checks performed: source/content review, DOCX package/XML inspection during
document authoring, native `textutil` reading of the Word file, literal test-case
counting, and `git diff --check`. No automated tests, CI, migrations or operational
commands were run. Word/LibreOffice visual pagination review remains for the human.

Human validation command:

```sh
php artisan test tests/Unit/DynastyConstitutionTemplateTest.php
```


## Website download coverage

Files: `app/Http/Controllers/ConstitutionTemplateController.php`,
`app/Http/Middleware/HandleInertiaRequests.php`, `routes/web.php`,
`resources/js/layouts/AppLayout.vue`, and `resources/views/nav/main.blade.php`.

| Requirement | Authored coverage / inspection |
| --- | --- |
| Public GET, no connected league or Discord account | COVERED: `lets guests download the constitution without signing in`; `lets ordinary members download without a community league or Discord connection` |
| Standard Word attachment and exact artifact | COVERED: MIME, attachment filename, fixed-path, package identity and content-length cases |
| No arbitrary source-file disclosure | COVERED: file/path/filename/format query cases and trailing-segment rejection |
| Read-only method contract | COVERED: HEAD metadata plus POST/PUT/DELETE rejection cases |
| No report generation or queue/provider work | COVERED: no-background-work case |
| Backend-owned menu destination and filename | COVERED: shared shell metadata case |
| Desktop, mobile and member-drawer links | COVERED: Tools component cases for all three surfaces; legacy markup inspected |
| Native browser download, not Inertia | COVERED: browser-default and pending-tool independence cases |

Endpoint × verb × scope: GET is public for guests and ordinary members; HEAD is
public; POST, PUT and DELETE are method-not-allowed for everyone. No tenant
selection or tenant-owned record is accepted, so foreign-organization scope is
not applicable. Installation readiness remains governed by the existing global
middleware; the feature tests isolate that unchanged prerequisite.

Frontend checklist: scoped metadata, Commish label, native download attribute,
no Inertia request/default prevention for downloads, no loading state for file
responses, retained Schedule/Lines loading and retry behavior, and no new global
state or dependencies. No browser automation or builds were run.

Per-file counts:
- `tests/Feature/ConstitutionTemplateDownloadTest.php`: 22 cases.
- `resources/js/layouts/tools-sheet.test.js`: 29 cases (existing coverage retained).
- `tests/Unit/DynastyConstitutionTemplateTest.php`: 31 cases; cover regression cases were added after website integration.

The download requires no migration. Checks actually run for website integration:
source/diff review, literal test counts and `git diff --check`. Tests/builds remain
unrun under AGENTS.md.

Human validation commands:

```sh
php artisan test tests/Feature/ConstitutionTemplateDownloadTest.php tests/Unit/DynastyConstitutionTemplateTest.php
npx vitest run resources/js/layouts/tools-sheet.test.js
npm run build
```


## Approved cover update

The first page uses the supplied `League-Constitution.docx` cover: embedded logo,
gold/navy typography, league name and editable league details. Only the cover's
native Word content, image and fixed website hyperlink were imported; unrelated
custom XML, document metadata and styles were not imported. The existing body
styles and rule text are retained. A separate cover section preserves its page
margins; the guide has an explicit new-page setting and the body retains its own
margins and repeating header/footer.

Additional coverage: five cases assert cover ordering/identity, editable fields,
local logo embedding, separate section margins and the guide's page boundary.
The package-safety case permits only the fixed DynastyIQ website hyperlink as an
external relationship; it still rejects macros, document protection and any other
external relationship target/type. Source/Word parity and all rule/financial
checks remain in the same 31-case suite.

Cover review checks actually performed: native Quick Look cover rendering,
native Word-text extraction, source/diff review, package/XML inspection while
merging, literal case counting and `git diff --check`. Full Word/LibreOffice
pagination and the automated tests were not executed. No download route,
filename, menu, controller, financial rule or database behavior changed.
