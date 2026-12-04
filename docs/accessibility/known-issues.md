# Accessibility audit findings

The VPAT® 2.5 INT audit on 4 December 2026 recorded these eight findings against `develop` at `d0955dbe`. Serious findings affected a common path, moderate findings had a workaround or a limited surface, and the low-severity finding concerned a preference. See the [full conformance report](./acr-vpat-int.md).

| ID | Severity | Where | Follow-up and evidence |
| -- | -------- | ----- | ---------------------- |
| KI-01 | Serious | Settings → Connected apps | Browser requests now open a localized settings page with a document title and heading. The named revocation control opens a confirmation, Escape returns focus, and confirmation removes the grant. Explicit JSON clients keep the package response. |
| KI-02 | Serious | Login and Explorer in dark Salvia | The contrast failures reported in the original environment could not be reproduced on the current default Salvia theme. The browser smoke asserts that axe actually evaluated `color-contrast` and found zero violations on Login and Explorer in light and dark. |
| KI-03 | Serious | Dashboard and proposal detail | Shared `PageLayout` makes overflowing `scrollContent` a named, focusable region. The browser test checks its exact name and verifies that Page Down moves the scroll position. |
| KI-04 | Moderate | Settings → Appearance | The visible Primary labels identify both editable hex fields. The colour pickers have their own distinct localized names, and keyboard edits target the named textbox. |
| KI-05 | Serious | Controlled overlays | The shared dialog, alert dialog, sheet and drawer restore their opener or the main landmark. Keyboard tests exercise help, palette, notifications, revocation, two-factor setup and the assistant drawer. The drawer focuses Close when its composer is disabled. The empty notifications drawer exposes its message outside the list. |
| KI-06 | Moderate | Assistant chat | A compact status announces thinking, completion or failure. The thread stays readable as text streams. Browser tests send controlled SSE frames and check that streamed fragments stay outside live regions. |
| KI-07 | Moderate | Inertia navigation | The shared shell restores focus to the main landmark if the previous element is gone. The browser test navigates from Profile to Connected apps with Enter and checks the destination focus. |
| KI-08 | Low | Settings → Appearance | Text size and Verdana are optional, device-local preferences. Browser tests visit the named controls by keyboard, check persistence and exercise Appearance at 320 CSS pixels. |

The reusable scroll, focus and reading-preference changes are maintained in [app-ui PR #359](https://github.com/qiick-io/app-ui/pull/359). Instituta adopts the shared return-focus and text preference APIs and verifies them in `tests/Browser/A11ySmokeBrowserTest.php`. The expanded smoke tests require zero serious or critical axe violations on the affected screens and overlay states in light and dark.

## Verification scope

- The original Chrome audit used seeded demo data and could not score Dashboard, Activity, Agent calls or Repositories because they returned HTTP 500. The current Pest browser smoke renders all four with isolated fixtures.
- The follow-up exercises computed names, keyboard operation and the live-region DOM. A full VoiceOver or NVDA pass and tenant-specific branding remain outside this verification.
