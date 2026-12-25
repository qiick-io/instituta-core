### Changed

- **Agent lessons over MCP.** `instituta_reviews` with `type: "lesson"` also returns `undecidable`: open drafts whose text is hidden, for example because their task record was deleted, with the reason and a link. Before, they were counted but not listed.

### Fixed

- **Review many at once.** A selected proposal or lesson that cannot be decided in a list no longer stops the others. The list is created without it, and the page names the entry, says why and links to its own page. A lesson with hidden text is marked in the list.
