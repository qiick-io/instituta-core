### Changed

- **MCP context.** Reuse a session with `lesson_focus` for newly matched lessons, and add `q` for new governing guidance. Omitted governing rules appear first and can be paged. The first briefing is shorter, with detailed lesson guidance on request and a shorter review offer for eligible connections.
- **MCP discovery.** Common guidance appears in server instructions, with admin guidance for connections that can use it.

### Fixed

- **MCP recovery.** Tool errors include machine-readable recovery hints, database disconnects include a retry delay, and a lesson recall failure preserves available context.
