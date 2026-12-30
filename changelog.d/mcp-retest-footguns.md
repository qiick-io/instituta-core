### Fixed

- **MCP search.** `instituta_search` with `mode: semantic` falls back to keyword when embeddings are off and reports the executed mode and a short message instead of `embeddings_disabled`.
- **Lesson recall.** A `lesson_focus` with one distinctive term can match an approved lesson when a second generic word would have blocked recall; identity sources list each native store’s `scope_name`.
- **MCP read.** `instituta_read` with `view: outline` accepts `product_id` and `all_products` like other reads; server instructions say to omit `q` on lesson-only context follow-ups.