### Changed

- **Assistant sources.** The sources under an assistant answer now come from the citations its brain tools returned, with path, section and revision, and link to the item in the brain. A path the model only writes in its text is not listed. A source shows only while the reader may read the cited revision at the cited path. A reopened answer that used content the reader can no longer read is hidden, and such a conversation cannot be continued.
- **Assistant availability.** The assistant is available only when `AI_ASSISTANT_PROVIDER` names a provider with its URL or key and the switch in **Settings → AI → Models** is on. `AI_ASSISTANT_PROVIDER` no longer defaults to `openai-compatible`.

### Removed

- **AI draft and AI explanation.** The **Draft with AI** field in the propose drawer and **Explain with AI** on a proposal are removed, with `POST /ai/drafts`, `POST /ai/proposals/{proposal}/explanation` and `AI_DRAFTS_MAX_TOKENS`. The in-app assistant only reads the brain.

### Upgrade notes

- Set `AI_ASSISTANT_PROVIDER` explicitly if you use the assistant, for example `openai-compatible` for the local endpoint. Remove `AI_DRAFTS_MAX_TOKENS` from `.env` if you set it. See [UPGRADING.md](UPGRADING.md#ai-draft-and-ai-explanation-removed).
