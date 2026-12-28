### Security

- **Packages.** Updated Audit to 1.0.0-rc.15, which includes the rc.14 fix for GHSA-c6mc-4387-6jgj.

### Changed

- **Activity purge.** A purge that skipped a damaged audit chain is shown as failed in Settings and names the chain in the application log. Healthy chains are still purged.

### Upgrade notes

- Audit adds a column and a table through an additive migration, which `instituta:upgrade` runs. See [the upgrade guide](docs/upgrade.md#audit-100-rc15).
