# Communities reference design review

## Scope and files

Approved reference: `docs/designs/communities-notifications-reference.png`.

UI files:
- `resources/js/pages/Communities/Index.vue`
- `resources/js/pages/Communities/CommunityWorkspace.vue`
- `resources/js/pages/Communities/CommunityNotifications.vue`
- `resources/js/pages/Communities/NotificationActions.vue`

Existing shared desktop/mobile navigation, data endpoints, authorizations,
configuration forms, manual delivery admission and saved schedule behavior are
retained. No backend, schema, dependency or production-data changes.

The reference is an imported image asset; an SVG viewport displays only its arena
region, excluding sample text and controls. Counts, initials, community names,
report filters, schedules and destinations continue to use real supplied data.

## Minimum coverage matrix

| Requirement | Coverage |
| --- | --- |
| Dark default with retained local theme toggle | COVERED: `defaults to the reference dark community theme`; `switches the workspace and dialogs together using the retained theme toggle` |
| Community/league selection and Home content remain functional | COVERED: existing sidebar selection, Home group, section navigation and scoped endpoint cases in CommunityWorkspace.test.js |
| Real header identity and counts | COVERED: `uses community identity and live totals in the reference header`; `retains the supplied community initials inside the shield treatment` |
| Thin desktop inventory / responsive mobile rows | COVERED by source inspection of separate responsive views; browser appearance not executed |
| Visible Play; collapsed Gear/Copy/Trash | COVERED: `keeps Play visible and management actions inside a collapsed disclosure`; existing icon/helper and Gear/Copy cases |
| Disclosure selection, Escape and outside dismissal | COVERED: `closes the action disclosure after selecting Edit`; `dismisses the action disclosure with Escape and restores summary focus`; `dismisses the action disclosure on an outside pointer press` |
| Correct row scope, read-only state and unique IDs | COVERED: `keeps overflow actions scoped to the selected notification`; `does not expose a manager overflow control to read only members`; `uses separate disclosure target IDs in desktop and mobile rows` |
| Lifecycle cleanup | COVERED: `removes action disclosure listeners when leaving Notifications`; existing request/timer cleanup cases |
| Existing creation/edit/copy/delete and send flows | COVERED: retained inventory regression cases now open the disclosure before invoking management actions |
| No delivery without storage, no implicit scheduled sends | COVERED: `keeps Play disabled until delivery storage is available`; existing idle and explicit-send cases |

Coverage describes authored cases and inspected contracts, not passing execution.

## Numbered requirements

1. SATISFIED in source: use reference dark/cyan styling, sidebar, arena header and underlined tabs.
2. SATISFIED in source: notification report icons, thin rows, search/filter controls and cyan Create action.
3. SATISFIED in source: keep Play visible and icon-only management actions inside More actions.
4. SATISFIED in source: preserve existing real data, management permissions, forms and sends.
5. SATISFIED in source: keep mobile layout local and responsive; floating actions reserve no new rows.
6. SATISFIED in source: canonical UI docs and existing regression coverage updated.

## Endpoint / verb authorization and scope

No endpoint, verb, controller, policy or permission changed. The existing matrices
in `community-notification-configurations-review.md` and
`community-notification-sending-review.md` remain applicable. UI allow/deny is
covered by `hides create and edit controls from non managers`,
`does not expose a manager overflow control to read only members`, and the
workspace non-editor case. Row identity is covered by
`keeps overflow actions scoped to the selected notification`.

## Frontend component checklist

- [x] Dark/light transition and matching dialog state.
- [x] Native disclosure keyboard toggle; Escape closes and restores summary focus.
- [x] Outside pointer dismissal and listener removal on unmount.
- [x] Distinct disclosure/tooltip IDs for desktop and mobile instances.
- [x] Existing pending/sent/error states and disabled Play admission remain intact.
- [x] Filters and disclosures issue no network calls.
- [x] Fixed clocks, deterministic UUID stub, mocked fetch; no external calls.
- [x] Tailwind-only styling in materially touched workspace and notifications.
- [x] No application-global state, shell replacement or automatic schedule admission.
- [ ] Browser visual comparison and keyboard testing: not executed.

## Test counts and execution

| File | Literal it(...) cases |
| --- | ---: |
| resources/js/pages/Communities/CommunityWorkspace.test.js | 33 |
| resources/js/pages/Communities/CommunityNotifications.test.js | 48 |

Both files retain at least 20 cases. No PHP tests changed.

Checks actually run: source/diff review, literal test-case counts, image dimension
inspection, and `git diff --check`. No tests, builds, CI, migrations or operational
commands were executed, as required by AGENTS.md.

Human validation command:

```sh
npx vitest run resources/js/pages/Communities/CommunityWorkspace.test.js resources/js/pages/Communities/CommunityNotifications.test.js
npm run build
```

Visually compare the Notifications tab with the reference on desktop and at 350px
mobile width. Exercise all overflow actions, keyboard dismissal, theme switching,
configuration forms and manual-send feedback.
