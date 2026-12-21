# Dynasty league constitution template

- [Editable Word template](dynasty-league-constitution-template.docx)
- [Readable source](dynasty-league-constitution-template.md)

This is the document-review stage. It does not add a website route, navigation
item, download endpoint or constitution builder. The proposed future entry is
Tools → Commish → Constitution Template, after the document is approved.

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
paragraphs, heading styles and tables, without macros, external document links,
locked fields or document protection. Its Office Open XML parts are stored
uncompressed inside the DOCX ZIP package, keeping the artifact inspectable with
the standard library and by the dependency-free content regression checks.

Before publication, review both scoring tables, both acquisition alternatives,
the calendar and lottery ordering, and the supporting defaults in the guide.
Open the Word file in Word or LibreOffice to review pagination and table layout.
No browser/public download has been implemented at this stage.

## Coverage matrix

Coverage below means authored assertions and inspected content, not passing tests.

| Requirement | Coverage |
| --- | --- |
| Editable Word package without macros or external document relationships | COVERED: static-package case; native text-reader inspection |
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
7. SATISFIED in scope: no website, API, authorization, integration or production-data changes.

## Endpoint and frontend checklists

Endpoint × verb × authorization/scope: not applicable; no endpoint is introduced
or modified, and the static files do not create a public download route.

Frontend component contract: not applicable; no Vue, Inertia, Blade, Alpine or
JavaScript behavior changes. The Word template is independently editable.

## Test count and checks actually performed

`tests/Unit/DynastyConstitutionTemplateTest.php` contains 26 literal `it(...)`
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
