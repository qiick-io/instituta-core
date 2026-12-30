### Security

- **Packages.** Updated Audit to 1.0.0-rc.16, which includes the rc.14 fix for GHSA-c6mc-4387-6jgj.

### Changed

- **Activity purge.** A purge that skipped a damaged audit chain is shown as failed in Settings and names the chain in the application log. Healthy chains are still purged.
- **Upgrade.** `instituta:upgrade` verifies the audit chains. It stops on a break. For historical gaps awaiting attribution and review, it finishes and prints the review step, also after continuing in a fresh process from a cached configuration.

### Upgrade notes

- Audit adds a column and a table through an additive migration, which `instituta:upgrade` runs. Historical gaps awaiting attribution need a recorded review with a reason and a reviewer. See [the upgrade guide](docs/upgrade.md#audit-100-rc16).
