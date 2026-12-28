### Fixed

- **First-run setup.** Upgrades convert the legacy closure marker so setup remains closed and the setting passes verification and backup validation.

### Upgrade notes

- Restore a pre-upgrade version-2 settings archive with `php artisan instituta:settings-import <file>`. See the [first-owner upgrade and rollback notes](docs/upgrade.md#first-owner-settings).
