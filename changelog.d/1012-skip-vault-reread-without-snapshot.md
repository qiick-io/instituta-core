### Fixed

- **MCP context.** Requests without a vault snapshot skip the extra vault read for lesson recall, reducing database work after a MySQL reconnect.
