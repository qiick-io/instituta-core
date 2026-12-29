### Fixed

- **Failed jobs.** Encrypted contract-audit replay payloads no longer stay in `failed_jobs` forever. The scheduler runs `queue:prune-failed --hours=168` daily.
- **Docker quick start.** Compose publishes the plain-HTTP port on `127.0.0.1` only.

### Changed

- **Incident runbook.** After an `APP_KEY` rotation without `APP_PREVIOUS_KEYS`, encrypted replay jobs cannot be decrypted, `failed()` does not run, and the health failed-jobs count still shows them. Recovery puts the old key in `APP_PREVIOUS_KEYS` without replacing the active `APP_KEY`, reloads configuration, and retries only the identified job IDs.
- **MySQL.** When binary logging is enabled, usage rollups need `binlog_format` `ROW` or `MIXED`. With binary logging on, `STATEMENT` makes the rollup `UPDATE` fail under `READ COMMITTED`.
