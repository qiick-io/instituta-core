# Settings API keys horizontal scroll (#511)

Before: the settings content pane scrolled sideways on API keys (PageHeader/FilterBar `-m-1` focus-ring inset under `overflow-y-auto`). After: the pane uses `overflow-x-hidden`; the keys table keeps horizontal scroll inside `TablePanel` with sticky Name/Actions.

| | Light | Dark | 390px |
| --- | --- | --- | --- |
| Before | `before/desktop-light.png` | `before/desktop-dark.png` | `before/390-light.png`, `before/390-dark.png` |
| After | `after/desktop-light.png` | `after/desktop-dark.png` | `after/390-light.png`, `after/390-dark.png` |
