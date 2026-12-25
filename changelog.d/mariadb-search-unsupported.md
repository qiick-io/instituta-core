### Changed

- **MariaDB.** Search and context are not supported on MariaDB until after 1.0, because it has no keyword search driver. Lessons can be approved there but do not arrive with the context. `instituta:check` now warns about it on a MariaDB connection. [Requirements](docs/installation.md#requirements)
