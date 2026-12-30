### Fixed

- **MCP audit history.** A contended read audit retries and can be saved as an encrypted database job. The read returns an error if its audit cannot be saved or queued durably.
- **Usage rollups.** MySQL and MariaDB use read-committed transactions for rollup batches so locking reads leave room for new audit entries.
