# WCAG 2.2 AA verification

Instituta targets [WCAG 2.2 AA](https://www.w3.org/TR/WCAG22/). Browser axe smoke runs in the `ui-quality / accessibility` CI job via `tests/Browser/A11ySmokeBrowserTest.php` (login in light, dark and high contrast; main authenticated routes in light and dark), plus assistant coverage in `tests/Browser/AssistantBrowserTest.php`.

Formal procurement report: [Accessibility Conformance Report (VPAT® 2.5 INT)](./accessibility/acr-vpat-int.md) and [known issues](./accessibility/known-issues.md) (audit of 4 December 2026 on `develop` at `d0955dbe`).

| Criterion | Evidence and follow-up |
| ----------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 2.5.8 Target Size (Minimum) | Shared control scale (default 32px). Review dense `sm` icon rows and untested overlays in context; bring in the shared `ui-quality` target-size script when wiring the full WCAG 2.2 browser pack from app-ui. |
| 2.4.11 Focus Not Obscured (Minimum) | Sticky save bars and drawers follow the shell pattern. Focus-after-navigation is not yet wired ([KI-07](./accessibility/known-issues.md)); re-check Appearance and mobile widths after that lands. |
| 2.5.7 Dragging Movements | Brain graph exposes keyboard handling, labelled zoom controls, and a list alternative (`brain-graph-canvas.tsx`). |
| 3.3.8 Accessible Authentication (Minimum) | Password fields allow paste; passkeys and 2FA are available. Review password managers and hosted identity providers in their environment. |
| 3.3.7 Redundant Entry | Auth and settings flows avoid re-asking data already established in the same process beyond platform norms. |
| 3.2.6 Consistent Help | Keyboard shortcuts help opens from the shared shortcuts provider on authenticated layouts. |

Run the existing smoke from an app checkout with its test dependencies installed and assets built:

```sh
vendor/bin/pest tests/Browser/A11ySmokeBrowserTest.php tests/Browser/AssistantBrowserTest.php
```

When adopting the shared WCAG 2.2 scripts from app-ui (as in other qiick products), point `QIICK_WCAG22_*` at the app-ui checkout used by the [`ui-quality` workflow](../.github/workflows/ci.yml) and follow the [manual review template](https://github.com/qiick-io/app-ui/blob/develop/docs/accessibility.md#manual-review-template).
