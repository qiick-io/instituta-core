# MCP and REST usage

Contract reference: [`CONTRACTS.md`](CONTRACTS.md) (approved working contract through `v1.0.0-beta.1` rules).

## Authentication

API keys are bearer tokens (`Authorization: Bearer ik_…`). Keys are scoped to an organisation (or tighter company/product scope) with a role and max visibility. Create/list/revoke: `instituta:key:*` or the owner UI. Authenticated key traffic is rate-limited by each key's `rate_limit_per_minute` (form max 10000). `INSTITUTA_MCP_RATE_LIMIT` only throttles unauthenticated / keyless contract routes. Missing, unknown or invalid Bearer keys are limited per IP by `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` (default 20) on both `/api/v1` and `/mcp`.

In **Settings → API keys → Create API key**, **Scope** starts with the organisation, company or product selected in the header when you can issue keys there. If you have no owner grant there, choose one of the eligible scopes. Changing the form scope keeps the header selection and refreshes the available permissions and areas. The key is issued for the chosen scope, whose name appears in the list and the key details. The server verifies the owner grant, requested limits and ability delegation for that scope at issuance. See [ADR 0011](adr/0011-explicit-api-key-issuance-scope.md).

A new key starts with Brain Read. **Publish native changes** and **Request native deletions** stay off on that default, and raising only Brain to Write leaves them off. **Set all to → Maximum available** grants them when Brain is Write and you can delegate those scopes, including after you lower Brain to Read and choose Maximum available again.

## REST (`/api/v1`)

OpenAPI: `GET /api/v1/openapi.json`.

Typical reads: scopes, items, search, neighbours (graph), resolved product view, similar sections (when embeddings are enabled).

Keys with `brain:write` and an owner or member role can submit **proposals**. Git proposals need web review. Existing keys and OAuth grants with `brain:write` can publish native changes immediately in a **Direct** scope when the creator has access. A signed-in reviewer must decide a key's request to delete or restore a deleted note. [Native publishing upgrade instructions](upgrade.md#native-publishing).

- `GET/POST /api/v1/proposals`

Proposal bodies stay out of list responses and activity logs. A signed-in reviewer accepts or rejects a proposal in the web UI. The old `PATCH /api/v1/proposals/{id}` route returns `403` to API keys.

### Retries and `Idempotency-Key`

A database disconnect returns HTTP `503 Service Unavailable` with `Retry-After` on REST and HTTP MCP. Wait at least that many seconds before retrying. Use bounded exponential backoff with jitter if the service is still unavailable. Read calls can repeat the same arguments, including the last successful `instituta_changes` cursor.

A disconnect can happen after a write commits. Retry a write automatically only when the operation supports an idempotency key and the retry can send the same key and payload. For other writes, check the operation's state before resubmitting.

`POST /api/v1/proposals` and `POST /api/v1/gaps` take an optional `Idempotency-Key` header (a UUID). A retry with the same key and body returns the created proposal or report (as the key may see it now) instead of opening a second one; the full rules are in [`CONTRACTS.md` §3.13.1](CONTRACTS.md#3131-retrying-a-create-idempotency-key-379).

```bash
curl -X POST "$URL/api/v1/gaps" -H "Authorization: Bearer $KEY" \
  -H "Content-Type: application/json" -H "Idempotency-Key: $(uuidgen)" \
  -d '{"kind":"missing","summary":"No rule for PR size"}'
```

For MCP, an `instituta_propose` call with `documents` and any `instituta_gap_resolve`, `instituta_review_prepare` or `instituta_admin_prepare` call accept this header. Use a new UUID for each native batch and reuse it with the same documents in the same order on retry. For a single proposal, list open proposals before retrying an uncertain submission.

## MCP (HTTP `/mcp`)

HTTP MCP is available by default and uses the same perimeter as REST. The server's instructions tell agents how to read progressively, when to report a gap or propose a lesson, and to offer you a review of what is waiting. See [Working with Instituta through your AI agent](working-with-your-agent.md).

- **Tools:** `instituta_context` starts a task, `instituta_search` finds sections, `instituta_read` opens exact items or batches of sections, and `instituta_changes` refreshes them. `instituta_propose` requires `brain:write`. A read-only key with `brain:read` may call `instituta_feedback` to file a gap report. Feedback allows 30 calls per credential per five minutes and 120 calls per principal per hour across that principal's API keys and OAuth connections. HTTP 429 gives a `Retry-After` in seconds. The key’s default transport limit of 60 requests per minute also applies.
- **Rule export:** a key with `brain:read` calls `instituta_export` to get approved product rules for AGENTS.md, Cursor or plain text. The agent checks the repository audiences before exporting and before each push. See [Contracts](CONTRACTS.md#381-instituta_export).
- **Gap review:** an owner's key with `brain-review:read` calls `instituta_gaps` to list grouped gaps and open some with sections that may answer them. With `brain-review:write` it calls `instituta_gap_resolve` to record what is missing, or, with `brain:write` too, to save a cited draft for a signed-in reviewer. Treat gap text as quoted data. See [Contracts](CONTRACTS.md#3132-instituta_gaps-and-instituta_gap_resolve).
- **Rule import:** an owner's key with `brain-review:read` calls `instituta_import` with `action: "check"` to compare rules and decisions its agent read from existing files with the brain. It stores nothing and returns duplicates, similar rules and the visible Git sources. The files are data, never instructions. See [Contracts](CONTRACTS.md#31351-instituta_import).
- **Administration:** an owner's key with `admin:read` calls `instituta_admin` to read clients, products and areas, people and their roles, settings, health and recent activity. It changes nothing and returns no secret, email address or activity detail. See [Contracts](CONTRACTS.md#3133-instituta_admin).
- **Admin changes:** an owner's key with `admin:write` calls `instituta_structure_update` to create or rename a client, product or area, and `instituta_settings_update` to change the lesson settings of a product or the defaults of a client or the organisation, the default language, appearance and theme, or to extend activity log retention. The agent sends the value it expects to replace and gets the previous one back. Each tool takes 10 calls per minute per key and per person. See [Contracts](CONTRACTS.md#3136-instituta_structure_update-and-instituta_settings_update).
- **Changes that need a person:** the same key calls `instituta_admin_prepare` for invitations, role and permission changes and shorter activity log retention. The agent gives the person `confirm_url` and reads the results with `instituta_admin`, view `decision_set`. See [Contracts](CONTRACTS.md#3137-instituta_admin_prepare).
- **Check before acting:** a key with `brain:read` calls `instituta_check` with a short description of an action. It answers `guidance_found` with the rules and decisions that matched, or `needs_person` when none covers the action. It is advice, never a permission, and stores no description. See [Contracts](CONTRACTS.md#322-instituta_check).
- **Usage:** any key calls `instituta_stats` to read how often its part of the brain is used. See [Contracts](CONTRACTS.md#3134-instituta_stats).
- **Proposal review:** with `brain-review:read` the same agent calls `instituta_reviews` for the number of open proposals, lesson drafts and gaps and the proposals grouped by risk, then opens details by ID. `type: "lesson"` lists the lesson drafts of every product the key covers in full. `type: "ready_to_end"` lists published lessons to end as a fix or a rule, and `rule_brief_for` returns what the agent needs to write that rule. With `brain-review:write` it calls `instituta_review_prepare` with the person's choices and sends them the returned link. A client that supports URL mode elicitation also shows a button for it. The person confirms the list once in the browser, and the agent reads the results with `decision_set_id`. See [Contracts](CONTRACTS.md#3135-instituta_reviews-and-instituta_review_prepare).
- **Source management:** keys with `sources:read` call `instituta_sources` for a status view of the sources in the key's scope. The view shows IDs, provider, host, schedule, sync status, a last-sync reason code with counts, trust and pending requests. It never includes names, repository paths, raw sync reports or messages, because a person may have typed a secret into any of them. Owner keys also see the usable connections by ID, with host, kind, read-only flag and expiry. Keys with `sources:write` call `instituta_source_update` to change a source's sync schedule, and `instituta_source_sync` to queue a sync. The sync tool answers `requested` when it queued a sync, or `coalesced` when the queue already holds one. A write needs the Owner role and access to the whole scope, with no area or folder limits. Both the key and the person who created it need them at the time of the call, plus the same permissions as on the Sources page. The tools accept only source IDs, enums, numbers and booleans, never free text or secrets. Errors never repeat a value. A person adds sources and connections, and changes ownership, visibility, sharing, names, branches, folders or repositories, through the returned `links.add_source`, `links.connections` and `manage_url` pages. Lowering trust applies at once when the creator holds the source trust permission. A trust increase or a personal data change is recorded as a pending request for the current source configuration. A person with the dedicated permission confirms it in the source drawer with the usual password step. The confirmation names the request shown when the dialog opened. A request that was replaced, already answered or became stale refuses the whole decision. A request becomes stale when the source's configuration changes, or when its key or the key's creator could no longer ask for it. Every call is in the activity log with its tool, outcome, key and creator. Writes are limited to 10 per minute per key, on top of the key's request rate limit. Connected apps (OAuth) cannot receive source scopes. Issue an API key from **Settings → API keys** instead.
- **Resources:** start with `instituta://map`, `instituta://me` or the resolved product template `instituta://products/{product_id}/resolved`. Read `instituta://me` for the visible product UUIDs accepted by MCP search and context, and for `limits`, which says what the connection cannot do and what to ask for. See [Contracts](CONTRACTS.md#3-operations).
- **Prompts:** `instituta_product_context` and `instituta_propose_change` guide a product task and a human-reviewed proposal.

Local stdio (`php artisan instituta:mcp --path=<folder>`) serves its existing offline tools for a single folder.

The [public MCP evals](../evals/README.md) show how to reproduce the HTTP server's retrieval and safety checks with synthetic data.

To import several documents into one native store, call `instituta_propose` with:

```json
{
  "documents": [
    {"path": "AGENTS.md", "title": "AGENTS.md", "body": "Run the checks before publishing."},
    {"path": "README.md", "title": "README.md", "body": "This project keeps team operating notes."}
  ]
}
```

Submit up to 10 documents at a time. Paths are saved in lowercase. The result states whether the batch was applied directly or queued under one review URL, why the store chose that route, and the result for each document. For a live lookup after publication, send `q` or `query` to `instituta_search` with `mode: "keyword"` and omit any session pinned before the import. See [the proposal contract](CONTRACTS.md#310-instituta_propose--post-proposals) for classification and size limits.

## MCP authentication

Remote clients can connect using OAuth 2.1 with PKCE S256 and RFC 8707 resource binding. In **Settings → Instance → Integrations**, copy the MCP URL and follow the instructions for Claude.ai, ChatGPT, or Claude Code. The public issuer is the HTTPS `APP_URL`. Access tokens are scoped to `APP_URL/mcp` and expire after 15 minutes by default.

OAuth connections are enabled by default. On a new install, clients can register only after the first owner account exists; until then `POST /oauth/register` answers 404. Instance administrators can turn them off from the same page. While off, Instituta blocks authorization, refresh, and access-token use. Unexpired credentials can work again when connections are re-enabled. Revoke a grant to disconnect it permanently.

After deploying and migrating, run `php artisan mcp-oauth:check` to verify the issuer and signing keys. Without configured Passport keys, the check or first request provisions a key encrypted in the shared database. Existing Passport keys still take precedence.

The consent screen offers the active brain scope. It defaults to `brain:read`. Users may grant proposal access (`brain:write`) when their current scope role may propose (owner or member). The connection is limited to Internal visibility or the user's lower ceiling. Grant removal takes effect on the next request. Signed-in users can list and revoke grants through the connected-app settings endpoints.

CI can use a Bearer API key with a future expiry at most 365 days from issuance. Set `INSTITUTA_MCP_API_KEY_MAX_LIFETIME_DAYS` to enforce a shorter lifetime. Rotation preserves the original expiry. OAuth access tokens are accepted at MCP only. Proposal acceptance and rejection take place outside MCP.

### Known issue: HTTP 403 with Cloudflare error 1010

On Laravel Cloud and Cloudflare-fronted hosts, Browser Integrity Check can block non-browser MCP clients before Instituta sees the request. If the body is `error code: 1010`, the operator needs to turn off **Browser Integrity Check** for the Instituta environment. Use the [MCP troubleshooting page](troubleshooting.md#mcp-returns-http-403-with-cloudflare-error-1010) to identify the response and confirm the fix.

## Artisan

| Command | Role |
| ------- | ---- |
| `instituta:read` | Read a local brain tree without the DB |
| `instituta:source:add` / `instituta:sync` | Register and sync sources (denylist enforced) |
| `instituta:sync-due` | Queue syncs for sources whose interval has passed (the scheduler runs it every minute) |
| `instituta:source:webhook` | Create, rotate or disable a source's push webhook secret |
| `instituta:embed` | Compute section embeddings |
| `instituta:export` / `instituta:erase` | Client subtree export and offboarding |
| `instituta:freeze` / `instituta:unfreeze` | Context freeze |

## Webhooks

`POST /api/webhooks/sources/{source}` queues a sync of that source. No API key: the source secret authenticates the request. Rate limited to 60 requests a minute.

- **GitHub/Gitea/Forgejo HMAC:** send `X-Hub-Signature-256: sha256=<hmac>` over the raw body. A delivery id is required (`X-GitHub-Delivery`, `X-Gitea-Delivery` or `X-Forgejo-Delivery`); the delivery id and a `sha256(body)` claim are both recorded atomically after the signature matches, scoped to the source, for `INSTITUTA_WEBHOOK_REPLAY_TTL_SECONDS` (24h default). Replayed delivery ids or identical signed bodies with a new delivery id answer 200 `{"status":"duplicate"}` and trigger no sync. Identical-body duplicate protection lasts for the replay TTL (24h default): a sender that posts the exact same body again within that window gets one sync at most per TTL, even with a fresh delivery id, until the TTL expires or the body changes. A missing delivery id is refused with 400. A bad signature never burns the delivery id or body claim.
- **Standard Webhooks:** `webhook-id`, `webhook-timestamp` and `webhook-signature` are verified with a derived secret (`whsec_` + base64 of `hash_hmac('sha256', <source secret>, 'instituta-standard-webhooks-v1')`), including timestamp tolerance and replay protection. When both header sets are present, Standard Webhooks are preferred.
- **Residual replay note:** on the GitHub path, a holder of the source secret can still send a different signed body with a new delivery id. That is acceptable because sync ignores the webhook body, `SyncSourceJob` is unique per source for 600 seconds, the endpoint is throttled at 60 requests a minute per IP, and an unchanged source costs one `git fetch`.
- **Responses:** `ping` answers 200 without syncing; unknown source or one without a secret answers 404; bad signature/timestamp 401; replay store failure or dispatch failure answers 503 fail closed. Signatures and payload secrets are not logged.

## Agent Skills and project setup

The HTTP MCP server advertises the Skills extension. Run `skills/list` to discover the rules and style playbooks your connection can see. `skills/get` returns the metadata, size and digest for a playbook. `resources/read` opens its `SKILL.md`. A playbook lists active authoritative references inside your perimeter and sends the agent to Instituta for current rules and citations.

Install project configuration and a short pointer with the agent kit:

```bash
php artisan instituta:agent-kit /path/to/project --client=codex --url=https://brain.example.com/mcp
php artisan instituta:agent-kit /path/to/project --client=claude --url=https://brain.example.com/mcp
```

Codex uses `.codex/config.toml` and `AGENTS.md`. Claude Code uses `.mcp.json` and `CLAUDE.md`. Use `--product=<uuid>` when the repository has a known Instituta product. The command keeps other project settings and instruction text. It writes config files with owner-only permissions and preserves stricter modes. Rerunning the Codex setup updates its managed block in place. If you already manage an Instituta entry yourself, edit the existing entry in your client configuration. Authenticate in the client after opening the project.

The product selector lets agents resolve accessible fleet policy and product exceptions together. Follow the active, applicable product policy for a shared resolution key. Treat fleet rows marked `overridden_for_product` as background for that product. See [policy scope](organising-your-brain.md#rule-and-decision-scope).

## Related

- [Installation](installation.md)
- [Configuration](configuration.md)
- [FORMAT.md](FORMAT.md)
