### Changed

- **Smaller MCP reads.** `instituta_read` now returns each section once, as Markdown, by default. Send `format: "full"` for the plain-text `body` and typed `blocks` as well. Hashes, authority and citations are unchanged. `format: "markdown"` still works.
- **Grouped MCP search.** `instituta_search` returns one result per item, with its metadata once and its matching sections in `hits`. The answer reports the applied `limit`, and `requested_limit` when a larger value was clamped to 50. REST search is unchanged.
- **Shorter MCP server instructions.** The instructions are the same for every credential and hold only guidance shared by all tools, because some clients copy them into every tool. Tools that a person must request now say "when asked" in their own description. With every scope, the instructions shrink from 1,651 to 828 characters.
