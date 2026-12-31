### Fixed

- **MCP search.** `instituta_search` with `mode: semantic` falls back to keyword when embeddings are off and reports the executed mode and a short message instead of `embeddings_disabled`.
- **Lesson recall.** Approved phrases such as `migration lock` and `PHPStan error` match on their distinctive stem only; identity sources list each native store’s `scope_name`.
- **MCP read.** `instituta_read` with `view: outline` accepts `product_id` and `all_products` like other reads; server instructions say to omit `q` on lesson-only context follow-ups.
