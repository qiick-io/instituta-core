### Fixed

- **Failed jobs.** Encrypted contract-audit replay payloads no longer stay in `failed_jobs` forever. The scheduler runs `queue:prune-failed --hours=168` daily.
- **Docker quick start.** Compose publishes the plain-HTTP port on `127.0.0.1` only.

### Changed

- **Incident runbook.** After an `APP_KEY` rotation without `APP_PREVIOUS_KEYS`, encrypted replay jobs cannot be decrypted, `failed()` does not run, and the health failed-jobs count still shows them. Recovery is to restore the previous key or forget the undecryptable rows.
- **MySQL.** Usage rollups need `binlog_format` `ROW` or `MIXED`. `STATEMENT` makes the rollup `UPDATE` fail under `READ COMMITTED`.
