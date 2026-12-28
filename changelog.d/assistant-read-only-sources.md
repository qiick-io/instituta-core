### Changed

- **Assistant sources.** The sources under an assistant answer now come from the citations its brain tools returned, with path, section and revision, and link to the item in the brain. A path the model only writes in its text is not listed.

### Removed

- **AI draft and AI explanation.** The **Draft with AI** field in the propose drawer and **Explain with AI** on a proposal are removed, with `POST /ai/drafts`, `POST /ai/proposals/{proposal}/explanation` and `AI_DRAFTS_MAX_TOKENS`. The in-app assistant only reads the brain and stays off until an administrator turns it on.

### Upgrade notes

- Remove `AI_DRAFTS_MAX_TOKENS` from `.env` if you set it. See [UPGRADING.md](UPGRADING.md#ai-draft-and-ai-explanation-removed).
