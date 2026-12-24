### Changed

- **Context budget.** `budget` in `instituta_context`, `GET /context` and the assistant now covers the whole answer. Citations, omissions and the task briefing count too, and `response_token_estimate` stays within it. Before, an answer could be half as large again. Relevant `must` rules, one section, one listed omission and the task briefing always stay, so a very small budget can still be exceeded.

### Fixed

- **Lessons in a full pack.** In a product with many resolved rules and decisions, those entries used the whole budget and approved lessons did not reach the agent. The pack now keeps room for lessons.
