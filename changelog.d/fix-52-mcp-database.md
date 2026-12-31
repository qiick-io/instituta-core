### Fixed

- **MCP read audit.** A database lock timeout while admitting a queued audit now returns a retryable database timeout even when Laravel wraps the original error.
