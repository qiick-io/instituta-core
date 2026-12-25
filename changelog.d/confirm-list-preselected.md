### Changed

- **Faster confirmation of prepared decisions.** Every entry on the confirmation page starts selected, with one control to select all or none. Lessons are compact cards that show what agents would receive and open for the rest. You say once for all lessons whether they remove a check, and can answer differently for one. Unticked entries stay open. One passkey, or password and authenticator code, still confirms the list.
- **Lessons that remove a check.** An agent can mark such a lesson with `removes_check` in `instituta_review_prepare`. It is open on the page and needs an answer of its own. The reason stored with an approved lesson is now only what the person wrote, never the agent's note.
- **A button for the confirmation link.** `instituta_review_prepare` asks MCP clients that support URL mode elicitation to open the confirmation page. Other clients get the link in the result, as before. Opening the page confirms nothing. [Contract](docs/CONTRACTS.md#3135-instituta_reviews-and-instituta_review_prepare)

### Upgrade notes

- Run `php artisan migrate`. It adds one column to `review_decision_entries`.
