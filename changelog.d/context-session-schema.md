### Fixed

- **MCP context.** A fresh `instituta_context` call no longer fails client output schema validation with "session must be string" when the session could not be stored: the answer leaves `session` out instead of sending null. A lesson that matched but could not be delivered without a session now reports `lessons_reason: unavailable` instead of `none_matched`, and the instructions tell agents to call again with `q` and no `session`.
