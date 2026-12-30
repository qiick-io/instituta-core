### Added

- **MCP reads.** Tool-only clients can call `instituta_identity` and open outlines through `instituta_read`. Single-section and batch reads now support compact Markdown. The maintainer approved these MCP improvements for 1.0 on 30 December 2026 (item 358).

### Changed

- **MCP product selection.** Search, action checks and exact reads now inherit the product that opened a pinned session. Organisation and client credentials can send `all_products: true` to use their full readable perimeter at the same snapshot.

### Fixed

- **MCP policy authority.** Exact reads with product-scoped credentials use their own product without a session. Initial context citations include the published revision, and exact section citations include the anchor.
- **MCP audit.** `instituta_identity` calls use their own audit name.
