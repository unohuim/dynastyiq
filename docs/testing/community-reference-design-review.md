# Communities responsive design review

## Scope and changed files

References:
- `docs/designs/communities-notifications-reference.png` (desktop)
- `docs/designs/communities-mobile-reference.png` (mobile inspiration)

UI files:
- `resources/js/pages/Communities/CommunityWorkspace.vue`
- `resources/js/pages/Communities/CommunityNotifications.vue`
- `resources/js/pages/Communities/NotificationActions.vue`

Regression files:
- `resources/js/pages/Communities/CommunityWorkspace.test.js`
- `resources/js/pages/Communities/CommunityNotifications.test.js`

Shared app navigation and scoreboard, data endpoints, permissions, configuration
forms and manual delivery services remain in place. No database, dependency,
production-data or automatic-scheduling changes.

## Minimum coverage matrix

| Requirement | Coverage |
| --- | --- |
| Tabs before the community identity and selectors | COVERED: `places the five tabs before the community identity and selectors` |
| Compact mobile identity and actual totals | COVERED by responsive source inspection and `uses community identity and live totals in the reference header`; browser visual checks not executed |
| No duplicate league sidebar navigation | COVERED: `keeps the community selector without a duplicated league sidebar list` |
| Thin mobile community selection uses authorized supplied URLs | COVERED: `switches communities through the thin mobile selector using the supplied URL`; `ignores an unknown community selector value` |
| Actionable counts and linked-service overview | COVERED: `uses the compact totals as direct links to their sections`; `opens a linked league from the Home overview` |
| Dark default and retained desktop theme toggle | COVERED: existing default-dark and synchronized-theme cases |
| All four action icons directly visible | COVERED: `keeps all four actions visible without an overflow disclosure`; existing Gear/Copy and helper tests |
| Active send guards do not disable unrelated row actions | COVERED: `disables only Play while a saved send is active`; existing deduplicated-send tests |
| Home overview uses three real report configurations without inventory filters | COVERED: `limits the Home notification overview to three real configurations without filters`; `shows an honest empty state in the Home overview` |
| Home preview supports existing send and create pathways | COVERED: `sends a saved report directly from the Home overview`; `uses the existing creation form from the Home overview` |
| Full inventory remains accessible | COVERED: `opens the full Notifications tab through the Home overview callback`; existing tab and inventory cases |
| Read-only users do not gain mutation controls | COVERED: `keeps the Home notification overview read only for non managers`; existing workspace and inventory non-manager cases |
| Unique accessible helper IDs across view instances | COVERED: `uses unique helper IDs for desktop and mobile actions` |
| Existing CRUD, validation, filters, scope and lifecycle behavior | COVERED: retained workspace and inventory regression cases |

Coverage means authored cases or identified source contracts, not passing tests.

## Numbered requirements

1. SATISFIED in source: Gear, Copy, Trash and Play stay directly visible without a dropdown.
2. SATISFIED in source: tabs appear before the community selector and identity.
3. SATISFIED in source: mobile has a compact name/settings row and narrow actionable totals, without a large banner or description.
4. SATISFIED in source: remove the duplicated sidebar league list while preserving the Leagues tab and existing league routes.
5. SATISFIED in source: Home surfaces linked services, real notification actions and available draft activity; detailed desktop Home panels remain.
6. SATISFIED in source: reuse existing authorized configuration/read/send pathways, without automatic delivery.
7. SATISFIED in source: canonical UI/architecture docs and affected regression coverage reflect the mobile reference and direct-action design.

## Endpoint / verb authorization and scope

No endpoint, controller, policy, verb or permission changed. Existing matrices in
`community-notification-configurations-review.md` and
`community-notification-sending-review.md` remain applicable.

UI scope mappings:
- Non-manager: `hides create and edit controls from non managers` and
  `keeps the Home notification overview read only for non managers`.
- Permitted manager: existing create/update/copy/delete/manual-send cases and
  `sends a saved report directly from the Home overview`.
- Supplied community identity: mobile selector URL and unknown-value cases.
- Guest and foreign-organization enforcement: existing unchanged backend matrices.

## Frontend component checklist

- [x] All five tabs remain available, retaining Home as the default.
- [x] Home mounts the compact notification overview; Notifications mounts the full inventory.
- [x] Community selection uses provided URLs and ignores unknown values.
- [x] Totals navigate to the relevant existing section.
- [x] Row actions use explicit labels and hover/focus helpers; no overflow disclosure.
- [x] Pending/sent/error feedback and duplicate-send protection remain intact.
- [x] Read-only users receive report information without mutation actions.
- [x] Filters and navigation callbacks do not send reports.
- [x] Existing request/timer cleanup is retained across tab changes.
- [x] Fixed clocks, deterministic UUIDs and mocked network calls.
- [x] Tailwind utilities, component-local state, no new dependencies.
- [ ] Browser visual/keyboard comparison: not executed.

## Test counts and execution

| File | Literal it(...) cases |
| --- | ---: |
| resources/js/pages/Communities/CommunityWorkspace.test.js | 38 |
| resources/js/pages/Communities/CommunityNotifications.test.js | 48 |

Both modified files have at least 20 cases. No PHP tests changed.

Checks actually run: source/diff review, literal test-case counts and
`git diff --check`. No tests, builds, CI, migrations or operational commands run.

Human validation:

```sh
npx vitest run resources/js/pages/Communities/CommunityWorkspace.test.js resources/js/pages/Communities/CommunityNotifications.test.js
npm run build
```

Compare Home and Notifications at 350px, 420px and desktop widths. Exercise all
four icons, community selection, totals navigation, create/edit/delete forms and
manual send feedback. Home source links indicate stored linkage, not a newly
performed provider-health check. Scheduled delivery remains inactive.
