### Fixed

- **MCP context.** A fresh `instituta_context` call no longer fails client output schema validation with "session must be string" when the session could not be stored: the answer leaves `session` out instead of sending null (#358).
