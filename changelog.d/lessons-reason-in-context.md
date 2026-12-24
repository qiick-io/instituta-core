### Changed

- **Lessons in the context answer.** `instituta_context` over MCP always returns `lessons`. When the list is empty, `lessons_reason` says why: `none_matched`, `budget_used`, `product_required`, `recall_off` or `not_permitted`. Before, the field was missing in every one of these cases, so an agent could not tell them apart.
