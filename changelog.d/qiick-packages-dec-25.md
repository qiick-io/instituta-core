### Security

- **Outbound requests.** `qiick/laravel-outbound` 1.0.0-rc.5 fixes GHSA-47xv-f877-7fwf: the start of a large error response from another server no longer reaches the application log.

### Changed

- **Activity log on MySQL and MariaDB.** `activity_log.description` becomes `MEDIUMTEXT`, so a description longer than 65,535 bytes is stored. Requires `qiick/laravel-audit` 1.0.0-rc.11.

### Upgrade notes

- **MySQL and MariaDB:** the migration copies `activity_log` and blocks writes to it until it ends. Deploy in a quiet period if the log is large. See the [upgrade guide](docs/upgrade.md#qiick-package-release-candidates).
