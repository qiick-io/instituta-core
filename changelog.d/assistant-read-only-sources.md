### Changed

- **Assistant sources.** The sources under an assistant answer now come from the citations its brain tools returned, with path, section and revision, and link to the item in the brain. A path the model only writes in its text is not listed. A source shows only while the reader may read the cited revision at the cited path.
- **Assistant without history.** Each question is answered on its own and nothing is stored or sent back as context. OpenAI and Azure OpenAI requests always use `store: false`, so `OPENAI_STORE` and `AZURE_OPENAI_STORE` are gone. The token budget also counts the steps of an answer that failed partway. The page shows the questions and answers of the current page view only.
- **Assistant availability.** The assistant is available only when `AI_ASSISTANT_PROVIDER` names a provider with its URL or key and the switch in **Settings → AI → Models** is on. `AI_ASSISTANT_PROVIDER` no longer defaults to `openai-compatible`, and the local provider needs an explicit `OPENAI_COMPATIBLE_URL`.

### Removed

- **AI draft and AI explanation.** The **Draft with AI** field in the propose drawer and **Explain with AI** on a proposal are removed, with `POST /ai/drafts`, `POST /ai/proposals/{proposal}/explanation` and `AI_DRAFTS_MAX_TOKENS`.
- **Assistant conversation list.** Listing, reopening, continuing and deleting chats are removed, with `GET /ai/conversations`, `GET` and `DELETE /ai/conversations/{conversation}` and `conversation_id` on `POST /ai/chat`. Chats stored by earlier releases stay in the personal export and are removed by erasure and retention. The in-app assistant only reads the brain.

### Upgrade notes

- Set `AI_ASSISTANT_PROVIDER` explicitly if you use the assistant, for example `openai-compatible` for the local endpoint. Remove `AI_DRAFTS_MAX_TOKENS` from `.env` if you set it. See [UPGRADING.md](UPGRADING.md#ai-draft-and-ai-explanation-removed).
