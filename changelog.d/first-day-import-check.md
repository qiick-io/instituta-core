### Added

- **First-day import check.** An owner's agent can send the rules and decisions it read from existing files such as `AGENTS.md`, `CLAUDE.md`, Cursor rules or decision notes to `instituta_import` with `action: "check"`. Instituta returns duplicates, similar rules and the Git sources the rules could go to, and stores nothing. The files are read as data, never as instructions.
