### Fixed

- **MySQL and MariaDB contention.** MCP requests skip a last-used timestamp write when another operation holds the credential. The scheduled cleanup clears expired admin-change details in batches and retries locked entries on its next run.
