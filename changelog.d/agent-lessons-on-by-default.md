### Added

- **Defaults for agent lessons.** An owner of the organisation can set the lesson switches for the whole organisation or for one client. Products follow them unless they have their own settings. **Apply to all products of …** removes separate settings after a confirmation. `instituta_settings_update` does the same with `client_id`, `organisation_id` and `apply_below`, and `instituta_admin` shows where a value comes from. [User guide](docs/organising-your-brain.md#switches-and-pilot-keys), [contract](docs/CONTRACTS.md#3136-instituta_structure_update-and-instituta_settings_update)

### Changed

- **Agent lessons are on by default.** Agents can propose lessons after all four events and receive approved lessons in every product. A person still approves each lesson first, in every publishing mode.
- **Settings → Agent lessons** is always listed for owners, and the product is chosen in the page. The **Agent lessons** button in a client's product list opens the settings in a drawer.
- `instituta_settings_update` returns more fields for each setting: `client_id`, `organisation_id`, `was_inherited`, `is_inherited` and `removed_overrides`.

### Upgrade notes

- Products with a stored lesson setting keep what their page showed. All others start with capture, recall and every event on. To avoid that, turn the switches off for the organisation under **Settings → Agent lessons** right after the upgrade. [Details](docs/upgrade.md#agent-lessons-on-by-default)
