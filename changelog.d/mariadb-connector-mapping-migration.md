### Fixed

- **MariaDB installation.** The migrations now complete on MariaDB 11.4. They stopped with error 1901 on the `connector_principal_mappings` table. Databases on MySQL, PostgreSQL and SQLite do not change.
